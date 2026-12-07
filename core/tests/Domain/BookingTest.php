<?php

/**
 * - Test vytvorenia rezervácie s kontrolou termínu a zámkom, úpravy, zmeny stavu a dotazov.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Coupons;
use Prenota\Core\Domain\Mailer;
use Prenota\Core\DomainError;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class BookingTest extends DomainTestCase
{
    public function testStatuses(): void
    {
        $b = (new TestKernel())->kernel->get(Booking::class);
        self::assertSame(
            ['awaiting_payment', 'pending', 'confirmed', 'completed', 'no_show', 'cancelled'],
            array_keys($b->statuses())
        );
        self::assertSame('Confirmed', $b->statuses()['confirmed']);
        self::assertSame('Cancelled', $b->statuses()['cancelled']);
    }

    public function testCreateInvalidDateOrTimeThrows(): void
    {
        $b = (new TestKernel())->kernel->get(Booking::class);
        // Regex overuje len formát, nie platnosť kalendára, preto musí byť nesprávny samotný tvar.
        $this->expectCreateError(
            $b,
            ['service_id' => 1, 'date' => 'bad-date', 'time' => '10:00'],
            false,
            'rzv_input',
            'Invalid date or time.'
        );
        $this->expectCreateError(
            $b,
            ['service_id' => 1, 'date' => '2027-03-11', 'time' => '9:00'],
            false,
            'rzv_input',
            'Invalid date or time.'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testCreateRejectsBlockedCustomer(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        Fixtures::insert($db, 'customers', ['email' => 'blocked@example.com', 'blocked' => 1]);
        $b = $t->kernel->get(Booking::class);
        $this->expectCreateError(
            $b,
            [
                'service_id' => 1, 'date' => '2027-03-11', 'time' => '10:00',
                'first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'blocked@example.com',
            ],
            false,
            'rzv_blocked',
            'Online booking is not possible. Please contact us by phone.'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testCreateRejectsUnavailableService(string $driver): void
    {
        $t = $this->kernel($driver);
        $b = $t->kernel->get(Booking::class);
        $this->expectCreateError(
            $b,
            ['service_id' => 999, 'date' => '2027-03-11', 'time' => '10:00', 'first_name' => 'Admin'],
            true,
            'rzv_input',
            'This service is not available.'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testCreateRejectsRequiredFieldAnswerMissing(string $driver): void
    {
        // Povinnú otázku create() nevynucuje pre administrátora, preto tu ide o verejnú (neadmin) rezerváciu.
        [$t, $svc, $w] = $this->serviceWithWorker($driver);
        $db = $t->kernel->db();
        Fixtures::insert($db, 'fields', ['label' => 'Alergie', 'type' => 'text', 'required' => 1, 'applies' => 'all']);
        $b = $t->kernel->get(Booking::class);
        $this->expectCreateError(
            $b,
            [
                'service_id' => $svc, 'worker_id' => $w, 'date' => '2027-03-11', 'time' => '10:00',
                'first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'jana@example.com',
            ],
            false,
            'rzv_input',
            'Please fill in: Alergie'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testCreateRejectsTakenSlot(string $driver): void
    {
        [$t, $svc, $w] = $this->serviceWithWorker($driver);
        $b = $t->kernel->get(Booking::class);
        $this->bookAt($b, $svc, $w, '10:00');
        $this->expectCreateError(
            $b,
            [
                'service_id' => $svc, 'worker_id' => $w, 'date' => '2027-03-11', 'time' => '10:00',
                'first_name' => 'Kto Iny',
            ],
            true,
            'rzv_taken',
            'This time slot is no longer available. Please choose another time.'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testCreateInsertsBookingAsAdminWithoutNotifying(string $driver): void
    {
        [$t, $svc, $w] = $this->serviceWithWorker($driver, ['auto_confirm' => 1, 'price' => 20]);
        $b   = $t->kernel->get(Booking::class);
        $row = $this->bookAt($b, $svc, $w, '10:00');
        self::assertSame('confirmed', $row['status'], 'auto_confirm = 1');
        self::assertSame('2027-03-11 10:00:00', $row['start_at']);
        self::assertSame('2027-03-11 11:00:00', $row['end_at']);
        self::assertSame((string) $w, $row['worker_id']);
        self::assertSame('admin', $row['source']);
        self::assertSame(32, strlen($row['token']));
        self::assertSame([], $row['addons_list']);
        self::assertSame([], $row['answers_list']);
        self::assertSame([], $t->mails, 'Admin bez notify neposiela žiadny e-mail.');
    }

    /**
     * @dataProvider databases
     */
    public function testCreatePendingWhenNotAutoConfirmedAndNotifiesByMail(string $driver): void
    {
        if (!class_exists(Mailer::class)) {
            self::markTestIncomplete('Mailer ešte nie je v jadre – test doplniť po jeho prevode.');
        }
        [$t, $svc, $w] = $this->serviceWithWorker($driver, ['auto_confirm' => 0, 'price' => 20], true, [
            'tpl_pending_subject' => 'Nová rezervácia',
            'tpl_pending_body'    => 'Dobrý deň {meno}, čakáme na potvrdenie.',
        ]);
        $b   = $t->kernel->get(Booking::class);
        $row = $b->create([
            'service_id' => $svc, 'worker_id' => $w, 'date' => '2027-03-11', 'time' => '10:00',
            'first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'jana@example.com',
        ]);
        self::assertSame('pending', $row['status']);
        self::assertNotEmpty($t->mails, 'Zákazník má dostať e-mail podľa nastavenej šablóny.');
    }

    /**
     * @dataProvider databases
     */
    public function testUpdateMissingBookingThrows(string $driver): void
    {
        $t = $this->kernel($driver);
        $b = $t->kernel->get(Booking::class);
        try {
            $b->update(999, []);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame('rzv_404', $e->errorCode());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testUpdateMovesSlotAndDetectsCollision(string $driver): void
    {
        [$t, $svc, $w] = $this->serviceWithWorker($driver);
        $b     = $t->kernel->get(Booking::class);
        $row   = $this->bookAt($b, $svc, $w, '10:00');
        $other = $this->bookAt($b, $svc, $w, '12:00');

        $moved = $b->update((int) $row['id'], ['date' => '2027-03-11', 'time' => '14:00']);
        self::assertSame('2027-03-11 14:00:00', $moved['start_at']);
        self::assertSame(0, (int) $moved['reminder_sent']);

        try {
            $b->update((int) $moved['id'], ['date' => '2027-03-11', 'time' => '12:00']);
            self::fail('Expected DomainError, collides with the other booking.');
        } catch (DomainError $e) {
            self::assertSame('rzv_taken', $e->errorCode());
        }
        $otherRow = $b->get((int) $other['id']);
        self::assertNotNull($otherRow);
        self::assertSame('2027-03-11 12:00:00', $otherRow['start_at']);
    }

    /**
     * @dataProvider databases
     */
    public function testSetStatusInvalidThrowsAndNoopKeepsRowUnchanged(string $driver): void
    {
        [$t, $svc, $w] = $this->serviceWithWorker($driver);
        $b   = $t->kernel->get(Booking::class);
        $row = $this->bookAt($b, $svc, $w, '10:00');
        try {
            $b->setStatus((int) $row['id'], 'neplatny', false);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame('Invalid status.', $e->getMessage());
        }
        $same = $b->setStatus((int) $row['id'], $row['status'], false);
        self::assertSame($row, $same, 'Rovnaký stav sa vráti bez zmeny.');
    }

    /**
     * @dataProvider databases
     */
    public function testSetStatusCancelReleasesCouponAndRestoreRecountsIt(string $driver): void
    {
        [$t, $svc, $w] = $this->serviceWithWorker($driver);
        $db = $t->kernel->db();
        Fixtures::insert($db, 'coupons', ['code' => 'LETO', 'uses' => 1]);
        $coupons = $t->kernel->get(Coupons::class);

        $b   = $t->kernel->get(Booking::class);
        $row = $this->bookAt($b, $svc, $w, '10:00');
        // Nasimuluje rezerváciu so zľavovým kódom bez toho, aby test musel riešiť celú cenovú ponuku.
        $db->update('bookings', ['coupon_code' => 'LETO'], ['id' => (int) $row['id']]);

        $cancelled = $b->setStatus((int) $row['id'], 'cancelled', false);
        self::assertSame('cancelled', $cancelled['status']);
        self::assertSame('0', $coupons->find('LETO')['uses'] ?? null, 'Zrušenie vráti použitie kódu.');

        $restored = $b->setStatus((int) $row['id'], 'pending', false);
        self::assertSame('pending', $restored['status']);
        self::assertSame('1', $coupons->find('LETO')['uses'] ?? null, 'Obnovenie znovu započíta kód.');
    }

    /**
     * @dataProvider databases
     */
    public function testCancelByCustomer(string $driver): void
    {
        if (!class_exists(Mailer::class)) {
            self::markTestIncomplete('Mailer ešte nie je v jadre – test doplniť po jeho prevode.');
        }
        [$t, $svc, $w] = $this->serviceWithWorker($driver, [], false, [
            'cancel_allowed' => 1,
            'notify_admin'   => 1,
            'business_email' => 'admin@example.com',
        ]);
        $b   = $t->kernel->get(Booking::class);
        $row = $this->bookAt($b, $svc, $w, '10:00');
        $b->setStatus((int) $row['id'], 'confirmed', false);

        $cancelled = $b->cancelByCustomer($row['token']);
        self::assertSame('cancelled', $cancelled['status']);
        self::assertNotEmpty($t->mails, 'Administrátor má dostať upozornenie na zrušenie.');

        try {
            $b->cancelByCustomer(str_repeat('x', 32));
            self::fail('Expected DomainError, unknown token.');
        } catch (DomainError $e) {
            self::assertSame('rzv_404', $e->errorCode());
        }
    }

    public function testByTokenRejectsInvalidFormatWithoutQuery(): void
    {
        $b = (new TestKernel())->kernel->get(Booking::class);
        self::assertNull($b->byToken('kratky'));
    }

    /**
     * @dataProvider databases
     */
    public function testGetAndByTokenReturnNullWhenMissing(string $driver): void
    {
        $t = $this->kernel($driver);
        $b = $t->kernel->get(Booking::class);
        self::assertNull($b->get(999));
        self::assertNull($b->byToken(str_repeat('a', 32)));
    }

    public function testCanCustomerCancelRejectsNonCancellableStatus(): void
    {
        $b = (new TestKernel())->kernel->get(Booking::class);
        $this->expectCanCancelError(
            $b,
            ['status' => 'completed', 'start_at' => '2027-03-20 10:00:00'],
            'rzv_state',
            'This booking can no longer be cancelled.'
        );
    }

    public function testCanCustomerCancelRejectsWhenDisabledInSettings(): void
    {
        $b = (new TestKernel(['cancel_allowed' => 0]))->kernel->get(Booking::class);
        $this->expectCanCancelError(
            $b,
            ['status' => 'confirmed', 'start_at' => '2027-03-20 10:00:00'],
            'rzv_state',
            'Online cancellation is not allowed. Please contact us.'
        );
    }

    public function testCanCustomerCancelRejectsWhenTooLate(): void
    {
        // Pevné hodiny v TestKernel: 2027-03-10 14:00:00.
        $b = (new TestKernel(['cancel_allowed' => 1, 'cancel_hours_before' => 24]))->kernel->get(Booking::class);
        $this->expectCanCancelError(
            $b,
            ['status' => 'confirmed', 'start_at' => '2027-03-11 10:00:00'],
            'rzv_late',
            'You can cancel the booking at most 24 hours before the appointment. Please contact us.'
        );
    }

    public function testCanCustomerCancelAllowed(): void
    {
        $b = (new TestKernel(['cancel_allowed' => 1, 'cancel_hours_before' => 24]))->kernel->get(Booking::class);
        // Návratový typ je literál true (inak metóda vždy hodí DomainError) – overuje sa, že nenastane výnimka.
        $this->expectNotToPerformAssertions();
        $b->canCustomerCancel(['status' => 'confirmed', 'start_at' => '2027-03-20 10:00:00']);
    }

    /**
     * @dataProvider databases
     */
    public function testQueryAndCountFilterByStatusAndDateRange(string $driver): void
    {
        [$t, $svc, $w] = $this->serviceWithWorker($driver);
        $b      = $t->kernel->get(Booking::class);
        $first  = $this->bookAt($b, $svc, $w, '10:00', '2027-03-11');
        $second = $this->bookAt($b, $svc, $w, '10:00', '2027-03-12');
        $b->setStatus((int) $second['id'], 'cancelled', false);

        $onlyCancelled = 'Neznáme stavy vo filtri sa vynechajú, platné sa použijú.';
        $mixedStatuses = 'Neznámy stav vo filtri sa vynechá, platný ostáva.';
        $onlyUnknown   = 'Len neznáme stavy = žiadny filter podľa stavu (vráti všetko).';
        self::assertSame(2, $b->count([]));
        self::assertSame(1, $b->count(['status' => ['cancelled']]), $onlyCancelled);
        self::assertSame(1, $b->count(['status' => ['cancelled', 'neznamy']]), $mixedStatuses);
        self::assertSame(2, $b->count(['status' => ['neznamy']]), $onlyUnknown);

        $inRange = $b->query(['from' => '2027-03-11', 'to' => '2027-03-11']);
        self::assertCount(1, $inRange);
        self::assertSame((string) $first['id'], $inRange[0]['id']);
    }

    /**
     * @dataProvider databases
     */
    public function testAddonRowsOnlyAllowedActiveAddons(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'kind' => 'service']);
        $ok  = Fixtures::insert(
            $db,
            'addons',
            ['name' => 'Umytie', 'applies' => 'selected', 'active' => 1, 'price' => 3, 'duration' => 10]
        );
        $off = Fixtures::insert($db, 'addons', ['name' => 'Vypnute', 'applies' => 'all', 'active' => 0]);
        $db->insert('service_addon', ['service_id' => $svc, 'addon_id' => $ok]);

        $b    = $t->kernel->get(Booking::class);
        $rows = $b->addonRows($svc, [$ok, $off, 999]);
        self::assertCount(1, $rows);
        self::assertSame('Umytie', $rows[0]['name']);
        self::assertSame(3.0, $rows[0]['price']);
        self::assertSame(10, $rows[0]['duration']);
    }

    public function testTokenIsAlphanumericOfLength32(): void
    {
        $b = (new TestKernel())->kernel->get(Booking::class);
        $t = $b->token();
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9]{32}$/', $t);
    }

    public function testManageUrlUsesBookingUrlWithToken(): void
    {
        $b = (new TestKernel())->kernel->get(Booking::class);
        self::assertSame(
            'https://firma.example/?rzv_manage=abc123',
            $b->manageUrl(['token' => 'abc123'])
        );
    }

    /**
     * @param array<string,mixed> $d
     */
    private function expectCreateError(Booking $b, array $d, bool $admin, string $code, string $message): void
    {
        try {
            $b->create($d, $admin);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame($code, $e->errorCode());
            self::assertSame($message, $e->getMessage());
        }
    }

    /**
     * @param array<string,mixed> $b
     */
    private function expectCanCancelError(Booking $booking, array $b, string $code, string $message): void
    {
        try {
            $booking->canCustomerCancel($b);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame($code, $e->errorCode());
            self::assertSame($message, $e->getMessage());
        }
    }

    /**
     * Admin vytvorenie rezervácie na daný termín (bez notifikácií).
     *
     * @return array<string,mixed>
     */
    private function bookAt(Booking $b, int $svc, int $w, string $time, string $date = '2027-03-11'): array
    {
        return $b->create(
            ['service_id' => $svc, 'worker_id' => $w, 'date' => $date, 'time' => $time, 'first_name' => 'Admin'],
            true
        );
    }

    /**
     * Služba s jedným priradeným aktívnym pracovníkom.
     *
     * @param array<string,mixed> $serviceOverrides
     * @param array<string,mixed> $config Doplnkové nastavenia jadra (zlúčené s pracovným časom, ak $withHours).
     * @return array{0:TestKernel,1:int,2:int}
     */
    private function serviceWithWorker(
        string $driver,
        array $serviceOverrides = [],
        bool $withHours = false,
        array $config = []
    ): array {
        $t = $this->kernel($driver, $withHours ? $config + ['hours' => $this->hours()] : $config);
        $db = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', array_merge(
            ['name' => 'Strihanie', 'kind' => 'service', 'active' => 1, 'visible' => 1, 'duration' => 60],
            $serviceOverrides
        ));
        $w = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);
        return [$t, $svc, $w];
    }

    /**
     * Pracovný čas prevádzky: otvorené každý deň 09:00–17:00.
     *
     * @return array<int,array<string,mixed>>
     */
    private function hours(): array
    {
        $day = ['open' => true, 'intervals' => [['09:00', '17:00']]];
        return [1 => $day, 2 => $day, 3 => $day, 4 => $day, 5 => $day, 6 => $day, 7 => $day];
    }
}
