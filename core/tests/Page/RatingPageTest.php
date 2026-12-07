<?php

/**
 * - Testy stránky hodnotenia: formulár, uloženie, chybový stav, externý odkaz, escapovanie.
 * - Testy zoznamu zverejnených hodnotení a HTML hviezdičiek (shortcode bez atts a enqueue, tie ostávajú vo WP).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Page;

use Prenota\Core\Api\Request;
use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Ratings;
use Prenota\Core\Page\RatingPage;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class RatingPageTest extends DomainTestCase
{
    public function testRenderReturnsNullWithoutToken(): void
    {
        $p = (new TestKernel())->kernel->get(RatingPage::class);
        self::assertNull($p->render(new Request('GET', '', [])));
    }

    /**
     * @dataProvider databases
     */
    public function testRenderReturnsNullForUnknownToken(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(RatingPage::class);
        self::assertNull($p->render(new Request('GET', '', ['rzv_rate' => str_repeat('a', 32)])));
    }

    /**
     * @dataProvider databases
     */
    public function testRenderShowsFormOnGet(string $driver): void
    {
        $t       = $this->kernel($driver, $this->config(['business_name' => 'Salón Jana & syn']));
        $booking = $this->booking($t);
        $p       = $t->kernel->get(RatingPage::class);

        $res = $p->render(new Request('GET', '', ['rzv_rate' => $booking['token']]));

        self::assertNotNull($res);
        self::assertSame(200, $res->status());
        self::assertSame('text/html; charset=utf-8', $res->headers()['Content-Type']);
        self::assertSame('noindex', $res->headers()['X-Robots-Tag']);
        self::assertStringContainsString('Salón Jana &amp; syn', $res->body(), 'Html::esc má escapovať &.');
        self::assertStringContainsString('How satisfied were you?', $res->body());
        self::assertStringContainsString('<form method="post">', $res->body());
        self::assertStringContainsString('name="stars" value="5"', $res->body());
        self::assertStringContainsString('Strihanie', $res->body());
    }

    /**
     * @dataProvider databases
     */
    public function testRenderSavesOnPostAndShowsThankYou(string $driver): void
    {
        $t       = $this->kernel($driver, $this->config(['ratings_threshold' => 4, 'ratings_autopublish' => true]));
        $booking = $this->booking($t);
        $p       = $t->kernel->get(RatingPage::class);

        $res = $p->render(new Request('POST', '', [
            'rzv_rate' => $booking['token'],
            'stars'    => 5,
            'comment'  => 'Super zážitok!',
        ]));

        self::assertNotNull($res);
        self::assertStringContainsString('Thank you for your rating!', $res->body());
        self::assertStringContainsString('★★★★★', $res->body());
        self::assertNotNull($t->kernel->get(Ratings::class)->forBooking((int) $booking['id']));
    }

    /**
     * @dataProvider databases
     */
    public function testRenderShowsErrorOnInvalidStarsAndDoesNotSave(string $driver): void
    {
        $t       = $this->kernel($driver, $this->config());
        $booking = $this->booking($t);
        $p       = $t->kernel->get(RatingPage::class);

        $res = $p->render(new Request('POST', '', [
            'rzv_rate' => $booking['token'],
            'stars'    => 0,
            'comment'  => '',
        ]));

        self::assertNotNull($res);
        self::assertStringContainsString('<div class="err">Please select a star rating.</div>', $res->body());
        self::assertStringContainsString('How satisfied were you?', $res->body());
        self::assertNull($t->kernel->get(Ratings::class)->forBooking((int) $booking['id']));
    }

    /**
     * @dataProvider databases
     */
    public function testRenderShowsAlreadyRatedWithoutPostingAgain(string $driver): void
    {
        $t       = $this->kernel($driver, $this->config(['ratings_threshold' => 4, 'ratings_autopublish' => true]));
        $booking = $this->booking($t);
        $t->kernel->get(Ratings::class)->save($booking, 4, '');
        $p = $t->kernel->get(RatingPage::class);

        $res = $p->render(new Request('GET', '', ['rzv_rate' => $booking['token']]));

        self::assertNotNull($res);
        self::assertStringContainsString('You have already rated this visit. Thank you!', $res->body());
        self::assertStringNotContainsString('Thank you for your rating!', $res->body());
        self::assertStringNotContainsString('How satisfied were you?', $res->body());
    }

    /**
     * @dataProvider databases
     */
    public function testRenderShowsExternalLinkWhenAboveThreshold(string $driver): void
    {
        $t = $this->kernel($driver, $this->config([
            'ratings_threshold'     => 4,
            'ratings_autopublish'   => true,
            'ratings_mode'          => 'external',
            'ratings_external_url'  => 'https://maps.example/review?x=1&y=2',
            'ratings_external_name' => 'Google',
        ]));
        $booking = $this->booking($t);
        $t->kernel->get(Ratings::class)->save($booking, 5, '');
        $p = $t->kernel->get(RatingPage::class);

        $res = $p->render(new Request('GET', '', ['rzv_rate' => $booking['token']]));

        self::assertNotNull($res);
        self::assertStringContainsString('Rate us on Google', $res->body());
        self::assertStringContainsString('href="https://maps.example/review?x=1&#038;y=2"', $res->body());
        self::assertStringContainsString(
            'href="https://firma.example/"',
            $res->body(),
            'Nová rezervácia má odkaz na stránku rezervácie.'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testRenderOmitsExternalLinkWhenBelowThreshold(string $driver): void
    {
        $t = $this->kernel($driver, $this->config([
            'ratings_threshold'    => 4,
            'ratings_autopublish'  => true,
            'ratings_mode'         => 'external',
            'ratings_external_url' => 'https://maps.example/review',
        ]));
        $booking = $this->booking($t);
        $t->kernel->get(Ratings::class)->save($booking, 3, '');
        $p = $t->kernel->get(RatingPage::class);

        $res = $p->render(new Request('GET', '', ['rzv_rate' => $booking['token']]));

        self::assertNotNull($res);
        self::assertStringNotContainsString('maps.example', $res->body());
    }

    /**
     * @dataProvider databases
     */
    public function testListReturnsEmptyStringWhenNoRatings(string $driver): void
    {
        $t = $this->kernel($driver, $this->config());
        $p = $t->kernel->get(RatingPage::class);
        self::assertSame('', $p->list(10, 1, 0, 0));
    }

    /**
     * @dataProvider databases
     */
    public function testListReturnsSummaryAndRows(string $driver): void
    {
        $t  = $this->kernel($driver, $this->config(['business_name' => 'Salón Jana']));
        $db = $t->kernel->db();
        $c  = Fixtures::insert($db, 'customers', ['first_name' => 'Zuzana', 'last_name' => 'Nová']);
        $s  = Fixtures::insert($db, 'services', ['name' => 'Strihanie']);
        Fixtures::insert($db, 'ratings', [
            'booking_id'  => 1,
            'customer_id' => $c,
            'service_id'  => $s,
            'stars'       => 5,
            'comment'     => 'Výborne',
            'status'      => 'published',
            'created_at'  => '2027-01-02 00:00:00',
        ]);
        Fixtures::insert($db, 'ratings', [
            'booking_id'  => 2,
            'customer_id' => $c,
            'service_id'  => $s,
            'stars'       => 2,
            'status'      => 'pending',
            'created_at'  => '2027-01-03 00:00:00',
        ]);
        $p = $t->kernel->get(RatingPage::class);

        $html = $p->list(10, 1, 0, 0);

        self::assertStringContainsString('rzv-ratings__avg', $html);
        self::assertStringContainsString('Zuzana N.', $html);
        self::assertStringContainsString('Strihanie', $html);
        self::assertStringContainsString('Výborne', $html);
        self::assertStringContainsString('1 review', $html, 'Len zverejnené hodnotenie sa počíta.');
        self::assertStringContainsString('"ratingValue":5', $html);
        self::assertStringContainsString('"reviewCount":1', $html);
    }

    public function testStarsReturnsFullAndOffStars(): void
    {
        $p = (new TestKernel())->kernel->get(RatingPage::class);
        self::assertSame(
            '<span class="rzv-stars" aria-label="3 out of 5">★★★<span class="rzv-stars__off">★★</span></span>',
            $p->stars(3)
        );
    }

    /**
     * Nastavenia, ktoré RatingPage::render() vždy čaká v config()->all() (vo WordPresse ich dopĺňajú
     * predvolené hodnoty Settings::all(), ArrayConfig v testoch defaulty nedopĺňa).
     *
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function config(array $override = []): array
    {
        return $override + [
            'business_name'          => 'Salón Jana',
            'color_primary'          => '#ff0000',
            'ratings_mode'           => 'internal',
            'ratings_threshold'      => 4,
            'ratings_external_url'   => '',
            'ratings_external_name'  => '',
        ];
    }

    /**
     * Vloží zákazníka, službu a rezerváciu s platným tokenom (prebehnutý termín, potvrdená).
     *
     * @return array<string,mixed>
     */
    private function booking(TestKernel $t): array
    {
        $db = $t->kernel->db();
        $c  = Fixtures::insert($db, 'customers', ['first_name' => 'Zuzana', 'last_name' => 'Nová']);
        $s  = Fixtures::insert($db, 'services', ['name' => 'Strihanie']);
        $id = Fixtures::insert($db, 'bookings', [
            'token'       => bin2hex(random_bytes(16)),
            'customer_id' => $c,
            'service_id'  => $s,
            'worker_id'   => 0,
            'status'      => 'confirmed',
            'start_at'    => '2027-03-01 09:00:00',
            'end_at'      => '2027-03-01 09:30:00',
        ]);
        $b = $t->kernel->get(Booking::class)->get($id);
        self::assertNotNull($b);
        return $b;
    }
}
