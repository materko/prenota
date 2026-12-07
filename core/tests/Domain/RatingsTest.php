<?php

/**
 * - Testy hodnotení po návšteve: URL, uloženie, súhrn, žiadosť e-mailom a cron.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Mailer;
use Prenota\Core\Domain\Ratings;
use Prenota\Core\DomainError;
use Prenota\Core\Tests\TestKernel;

final class RatingsTest extends DomainTestCase
{
    public function testStatuses(): void
    {
        $r = (new TestKernel())->kernel->get(Ratings::class);
        self::assertSame(['pending', 'published', 'hidden'], array_keys($r->statuses()));
        self::assertSame('Awaiting approval', $r->statuses()['pending']);
    }

    public function testUrl(): void
    {
        $r = (new TestKernel())->kernel->get(Ratings::class);
        self::assertSame('https://firma.example/?rzv_rate=tok123', $r->url(['token' => 'tok123']));
    }

    /**
     * @dataProvider databases
     */
    public function testForBookingAndSave(string $driver): void
    {
        $t = $this->kernel($driver, [
            'notify_admin'        => true,
            'business_email'      => 'admin@example.com',
            'ratings_threshold'   => 4,
            'ratings_autopublish' => true,
        ]);
        $r = $t->kernel->get(Ratings::class);
        self::assertNull($r->forBooking(1));

        $dispatched = [];
        $t->kernel->events()->listen('rezervacie_rating_saved', function ($rating, $booking) use (&$dispatched) {
            $dispatched[] = [$rating, $booking];
        });

        $b    = $this->booking();
        $saved = $r->save($b, 5, 'Výborná skúsenosť');
        self::assertNotNull($saved);
        self::assertSame(1, (int) $saved['booking_id']);
        self::assertSame(5, (int) $saved['stars']);
        self::assertSame('published', $saved['status']);
        self::assertSame($saved, $r->forBooking(1));
        self::assertCount(1, $dispatched);
        self::assertSame($b, $dispatched[0][1]);

        self::assertCount(1, $t->mails);
        self::assertStringContainsString('New rating', $t->mails[0]['subject']);
    }

    /**
     * @dataProvider databases
     */
    public function testSavePendingWhenBelowThreshold(string $driver): void
    {
        $t = $this->kernel($driver, ['ratings_threshold' => 4, 'ratings_autopublish' => true]);
        $r = $t->kernel->get(Ratings::class);
        $saved = $r->save($this->booking(), 3, '');
        self::assertNotNull($saved);
        self::assertSame('pending', $saved['status']);
    }

    /**
     * @dataProvider databases
     */
    public function testSaveRejectsInvalidStars(string $driver): void
    {
        $t = $this->kernel($driver);
        $r = $t->kernel->get(Ratings::class);
        $this->expectException(DomainError::class);
        $this->expectExceptionMessage('Please select a star rating.');
        $r->save($this->booking(), 6, '');
    }

    /**
     * @dataProvider databases
     */
    public function testSaveRejectsWhenAlreadyRated(string $driver): void
    {
        $t = $this->kernel($driver);
        $r = $t->kernel->get(Ratings::class);
        $r->save($this->booking(), 5, '');
        $this->expectException(DomainError::class);
        $this->expectExceptionMessage('You have already rated this visit. Thank you!');
        $r->save($this->booking(), 4, '');
    }

    /**
     * @dataProvider databases
     */
    public function testSaveRejectsBeforeVisit(string $driver): void
    {
        $t = $this->kernel($driver);
        $r = $t->kernel->get(Ratings::class);
        $this->expectException(DomainError::class);
        $this->expectExceptionMessage('You can only rate after the visit.');
        $r->save($this->booking(['start_at' => '2027-04-01 10:00:00']), 5, '');
    }

    /**
     * @dataProvider databases
     */
    public function testSummary(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $db->insert('ratings', [
            'booking_id' => 1, 'customer_id' => 1, 'stars' => 4,
            'status' => 'published', 'created_at' => '2027-01-01 00:00:00',
        ]);
        $db->insert('ratings', [
            'booking_id' => 2, 'customer_id' => 1, 'stars' => 5,
            'status' => 'published', 'created_at' => '2027-01-02 00:00:00',
        ]);
        $db->insert('ratings', [
            'booking_id' => 3, 'customer_id' => 1, 'stars' => 1,
            'status' => 'pending', 'created_at' => '2027-01-03 00:00:00',
        ]);
        $r = $t->kernel->get(Ratings::class);
        self::assertSame(['count' => 2, 'avg' => 4.5], $r->summary());
    }

    /**
     * @dataProvider databases
     */
    public function testSummaryWithoutRatings(string $driver): void
    {
        $t = $this->kernel($driver);
        $r = $t->kernel->get(Ratings::class);
        self::assertSame(['count' => 0, 'avg' => 0.0], $r->summary());
    }

    /**
     * @dataProvider databases
     */
    public function testSendRequestInternal(string $driver): void
    {
        $t = $this->kernel($driver, [
            'tpl_rating_subject' => 'Ohodnotte {sluzba}',
            'tpl_rating_body'    => 'Odkaz: {hodnotenie}',
            'ratings_mode'       => 'internal',
            'qr_enabled'         => false,
        ]);
        $r = $t->kernel->get(Ratings::class);
        $r->sendRequest($this->booking());
        self::assertCount(1, $t->mails);
        self::assertSame('Ohodnotte Strihanie', $t->mails[0]['subject']);
        self::assertStringContainsString('Odkaz: https://firma.example/?rzv_rate=tok123', $t->mails[0]['body']);
    }

    /**
     * @dataProvider databases
     */
    public function testSendRequestExternal(string $driver): void
    {
        $t = $this->kernel($driver, [
            'tpl_rating_subject'    => 'S',
            'tpl_rating_body'       => '{hodnotenie}',
            'ratings_mode'          => 'external',
            'ratings_external_url'  => 'https://maps.example/review',
            'qr_enabled'             => false,
        ]);
        $r = $t->kernel->get(Ratings::class);
        $r->sendRequest($this->booking());
        self::assertSame('https://maps.example/review', $t->mails[0]['body']);
    }

    /**
     * @dataProvider databases
     */
    public function testCronRunsWithoutErrorsWhenDisabled(string $driver): void
    {
        $t = $this->kernel($driver, ['auto_complete' => false, 'ratings_enabled' => false]);
        $r = $t->kernel->get(Ratings::class);
        $r->cron();
        self::assertSame([], $t->mails);
    }

    /**
     * @dataProvider databases
     */
    public function testCronCompletesOverdueBookings(string $driver): void
    {
        $t  = $this->kernel($driver, ['auto_complete' => true, 'ratings_enabled' => false]);
        $db = $t->kernel->db();
        \Prenota\Core\Tests\Storage\Fixtures::insert($db, 'bookings', [
            'status'   => 'confirmed',
            'start_at' => '2027-03-01 09:00:00',
            'end_at'   => '2027-03-01 09:30:00',
        ]);
        $r = $t->kernel->get(Ratings::class);
        $r->cron();
        $row = $t->kernel->repo(\Prenota\Core\Storage\Repository\Tables::class)->row('bookings', 1);
        self::assertNotNull($row);
        self::assertSame('completed', $row['status']);
    }

    /**
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function booking(array $override = []): array
    {
        return $override + [
            'id'             => 1,
            'token'          => 'tok123',
            'email'          => 'zuzana@example.com',
            'locale'         => '',
            'status'         => 'confirmed',
            'first_name'     => 'Zuzana',
            'last_name'      => 'Nová',
            'service_name'   => 'Strihanie',
            'worker_name'    => 'Jana',
            'worker_id'      => 0,
            'customer_id'    => 1,
            'service_id'     => 1,
            'start_at'       => '2027-03-01 09:00:00',
            'end_at'         => '2027-03-01 09:30:00',
            'created_at'     => '2027-02-01 00:00:00',
            'customer_name'  => 'Zuzana Nová',
            'phone'          => '0900123456',
            'note'           => '',
            'price'          => 0,
            'discount'       => 0,
            'paid'           => 0,
            'voucher_amount' => 0,
            'coupon_code'    => '',
            'loyalty_level'  => '',
            'addons_list'    => [],
            'answers_list'   => [],
            'reminder_sent'  => 0,
        ];
    }
}
