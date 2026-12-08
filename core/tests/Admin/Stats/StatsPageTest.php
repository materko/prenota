<?php

/**
 * - Test stránky Štatistiky: obdobie z parametrov, KPI, graf po dňoch, pracovníci, služby, heatmapa, stavy a zákazníci.
 * - Hodnoty sú rovnaké ako v Stats::render pluginu pred F8e (HTML porovnáva aj f-test f16-stats).
 * - Dnešný deň je streda 10. 3. 2027 (TestKernel).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Stats;

use Prenota\Core\Admin\Stats\StatsPage;
use Prenota\Core\Port\Connection;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class StatsPageTest extends DomainTestCase
{
    public function testRange(): void
    {
        $page  = (new TestKernel())->kernel->get(StatsPage::class);
        $cases = [
            'predvolene'        => [['', '', ''], ['2027-03-01', '2027-03-31', 'month', false]],
            'mesiac'            => [['month', '', ''], ['2027-03-01', '2027-03-31', 'month', false]],
            'minulý mesiac'     => [['last_month', '', ''], ['2027-02-01', '2027-02-28', 'last_month', false]],
            '30 dní'            => [['30', '', ''], ['2027-02-09', '2027-03-10', '30', false]],
            'ďalších 30 dní'    => [['next30', '', ''], ['2027-03-10', '2027-04-08', 'next30', false]],
            'rok ako sanitize'  => [[' Ye<a>r!', '', ''], ['2027-01-01', '2027-12-31', 'year', false]],
            'vlastný'           => [['year', '2027-01-05', '2027-01-20'], ['2027-01-05', '2027-01-20', 'year', true]],
            'opačné poradie'    => [['', '2027-01-20', '2027-01-05'], ['2027-01-05', '2027-01-20', '', true]],
            'medzery'           => [['', ' 2027-01-05 ', '2027-01-06'], ['2027-01-05', '2027-01-06', '', true]],
            'neplatný dátum'    => [['xyz', '2027-13', ''], ['2027-03-01', '2027-03-31', 'month', true]],
            'chýba do'          => [['last_month', '2027-01-05', ''], ['2027-02-01', '2027-02-28', 'last_month', true]],
            'from 0 ako empty'  => [['year', '0', '2027-01-01'], ['2027-01-01', '2027-12-31', 'year', false]],
            'zlý formát'        => [['', '2027-1-05', '2027-01-06'], ['2027-03-01', '2027-03-31', 'month', true]],
        ];
        foreach ($cases as $name => [$in, $want]) {
            $r = $page->range(...$in);
            self::assertSame($want, [$r['from'], $r['to'], $r['preset'], $r['custom']], $name);
        }
        $presets = $page->range('', '', '')['presets'];
        self::assertSame(['month', 'last_month', 30, 'next30', 'year'], array_keys($presets));
        self::assertSame(
            ['This month', 'Last month', 'Last 30 days', 'Next 30 days', 'This year'],
            array_column($presets, 0)
        );
    }

    /**
     * @dataProvider databases
     */
    public function testData(string $driver): void
    {
        $t   = $this->kernel($driver, [
            'hours' => [1 => ['open' => true, 'intervals' => [['08:00', '12:00']]], 2 => ['open' => false]],
        ]);
        $db  = $t->kernel->db();
        $ids = $this->seed($db);
        $d   = $t->kernel->get(StatsPage::class)->data('', '', '');

        self::assertSame(
            ['title', 'page', 'presets', 'from', 'to', 'labels', 'kpis', 'bars', 'staff', 'services', 'heat',
                'statuses', 'customers'],
            array_keys($d)
        );
        self::assertSame(['Statistics', 'rzv-stats', '2027-03-01', '2027-03-31'], [
            $d['title'], $d['page'], $d['from'], $d['to'],
        ]);
        self::assertSame(['from' => 'From', 'to' => 'To', 'show' => 'Show'], $d['labels']);
        self::assertSame(
            ['key' => 'month', 'label' => 'This month', 'query' => ['preset' => 'month'], 'primary' => true],
            $d['presets'][0]
        );
        self::assertSame(['month', 'last_month', '30', 'next30', 'year'], array_column($d['presets'], 'key'));
        self::assertSame([true, false, false, false, false], array_column($d['presets'], 'primary'));

        self::assertSame([
            ['Bookings', '3', '5 including cancelled'],
            ['Revenue (after discounts)', '95,00 €', 'average 31,67 €'],
            ['Payments received', '40,00 €', 'online, by transfer and on site'],
            ['Customers', '2', '1 new, 1 returning'],
            ['Cancelled', '20,0 %', '1 booking'],
            ['No-shows', '33,3 %', '1 booking'],
            ['Online', '67 %', 'bookings via the web'],
            ['Vouchers', '40,00 €', '1 sold'],
            ['Discount codes', '1', 'used in bookings'],
            ['Rating', '4,5 ★', '2 ratings'],
        ], $d['kpis']);

        $bars = $d['bars'];
        self::assertSame(['Bookings by day', 'Number of bookings by day'], [$bars['title'], $bars['aria']]);
        self::assertCount(31, $bars['items']);
        self::assertSame(
            ['title' => 'Mon 3/1: 0 bookings, 0,00 €', 'height' => 0, 'label' => '1.', 'weekend' => false],
            $bars['items'][0]
        );
        self::assertSame(
            ['title' => 'Mon 3/8: 2 bookings, 75,00 €', 'height' => 100, 'label' => '8.', 'weekend' => false],
            $bars['items'][7]
        );
        self::assertSame(
            ['title' => 'Sat 3/13: 1 bookings, 20,00 €', 'height' => 50, 'label' => '13.', 'weekend' => true],
            $bars['items'][12]
        );
        self::assertTrue($bars['items'][13]['weekend'], 'nedeľa');

        self::assertSame('Staff', $d['staff']['title']);
        self::assertSame(
            ['Staff member', 'Bookings', 'Revenue', 'Utilization', 'Rating'],
            $d['staff']['columns']
        );
        self::assertSame([
            [
                'name' => 'Anna', 'bookings' => 2, 'revenue' => '75,00 €', 'util' => 1, 'worked' => '2,5',
                'available' => '184', 'rating' => '3,3 ★',
            ],
            [
                'name' => 'Boris', 'bookings' => 1, 'revenue' => '20,00 €', 'util' => 3, 'worked' => '0,5',
                'available' => '20', 'rating' => '—',
            ],
        ], $d['staff']['rows']);

        self::assertSame(
            ['Services and rentals', ['Service', 'Count', 'Revenue', 'Average'], 'rental'],
            [$d['services']['title'], $d['services']['columns'], $d['services']['rental']]
        );
        self::assertSame([
            ['name' => 'Strih', 'rental' => false, 'count' => 2, 'revenue' => '50,00 €', 'average' => '25,00 €'],
            ['name' => 'Bicykel', 'rental' => true, 'count' => 1, 'revenue' => '45,00 €', 'average' => '45,00 €'],
        ], $d['services']['rows']);

        $heat = $d['heat'];
        self::assertSame('When customers book', $heat['title']);
        self::assertSame(range(7, 20), $heat['hours']);
        self::assertSame(
            ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
            array_column($heat['rows'], 'label')
        );
        self::assertCount(14, $heat['rows'][0]['cells']);
        self::assertSame(
            ['alpha' => '0.00', 'title' => 'Mon 7:00 – 0 bookings', 'text' => ''],
            $heat['rows'][0]['cells'][0]
        );
        self::assertSame(
            ['alpha' => '1.00', 'title' => 'Mon 10:00 – 2 bookings', 'text' => '2'],
            $heat['rows'][0]['cells'][3]
        );
        self::assertSame(
            ['alpha' => '0.50', 'title' => 'Sat 9:00 – 1 bookings', 'text' => '1'],
            $heat['rows'][5]['cells'][2]
        );

        self::assertSame('Booking status', $d['statuses']['title']);
        self::assertSame([
            ['key' => 'awaiting_payment', 'label' => 'Awaiting payment', 'count' => 0],
            ['key' => 'pending', 'label' => 'Awaiting confirmation', 'count' => 1],
            ['key' => 'confirmed', 'label' => 'Confirmed', 'count' => 1],
            ['key' => 'completed', 'label' => 'Completed', 'count' => 1],
            ['key' => 'no_show', 'label' => 'No-show', 'count' => 1],
            ['key' => 'cancelled', 'label' => 'Cancelled', 'count' => 1],
        ], $d['statuses']['rows']);

        self::assertSame('Top customers', $d['customers']['title']);
        self::assertSame([
            [
                'href' => 'https://firma.example/admin/?page=rzv-customers&edit=' . $ids['c1'],
                'name' => 'Jana Nová', 'count' => 2, 'revenue' => '50,00 €',
            ],
            [
                'href' => 'https://firma.example/admin/?page=rzv-customers&edit=' . $ids['c2'],
                'name' => 'Peter', 'count' => 1, 'revenue' => '45,00 €',
            ],
        ], $d['customers']['rows']);

        $custom = $t->kernel->get(StatsPage::class)->data('month', '2027-03-01', '2027-03-31');
        self::assertSame([false, false, false, false, false], array_column($custom['presets'], 'primary'));
        self::assertSame($d['kpis'], $custom['kpis'], 'rovnaké obdobie ako vlastný rozsah');
        self::assertSame(
            [false, false, false, true, false],
            array_column($t->kernel->get(StatsPage::class)->data('next30', '', '')['presets'], 'primary')
        );
        self::assertSame(
            [false, false, false, false, false],
            array_column($t->kernel->get(StatsPage::class)->data('30', '', '')['presets'], 'primary'),
            'kľúč 30 nie je zvýraznený (ako pred F8e)'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testEmptyAndLong(string $driver): void
    {
        $t = $this->kernel($driver);
        $d = $t->kernel->get(StatsPage::class)->data('', '2026-01-01', '2027-12-31');
        self::assertSame(['2026-01-01', '2027-12-31'], [$d['from'], $d['to']]);
        self::assertCount(400, $d['bars']['items'], 'najviac 400 dní');
        self::assertSame(
            ['title' => 'Thu 1/1: 0 bookings, 0,00 €', 'height' => 0, 'label' => '', 'weekend' => false],
            $d['bars']['items'][0]
        );
        self::assertSame('Thu 2/4: 0 bookings, 0,00 €', $d['bars']['items'][399]['title']);
        self::assertSame([
            ['Bookings', '0', '0 including cancelled'],
            ['Revenue (after discounts)', '0,00 €', 'average 0,00 €'],
            ['Payments received', '0,00 €', 'online, by transfer and on site'],
            ['Customers', '0', '0 new, 0 returning'],
            ['Cancelled', '0,0 %', '0 bookings'],
            ['No-shows', '0,0 %', '0 bookings'],
            ['Online', '0 %', 'bookings via the web'],
            ['Vouchers', '0,00 €', '0 sold'],
            ['Discount codes', '0', 'used in bookings'],
            ['Rating', '—', '0 ratings'],
        ], $d['kpis']);
        self::assertSame([[], [], []], [$d['staff']['rows'], $d['services']['rows'], $d['customers']['rows']]);
        self::assertSame([0, 0, 0, 0, 0, 0], array_column($d['statuses']['rows'], 'count'));
        $sun = $d['heat']['rows'][6]['cells'][13];
        self::assertSame(['0.00', '', 'Sun 20:00 – 0 bookings'], [$sun['alpha'], $sun['text'], $sun['title']]);

        $euro  = $this->kernel($driver, ['currency' => '&euro;&nbsp;'])->kernel;
        $plain = $euro->get(StatsPage::class)->data('', '', '');
        self::assertSame("0,00 €\u{a0}", $plain['kpis'][1][1], 'entity HTML z formátu sa dekódujú');

        $days = $t->kernel->get(StatsPage::class)->data('', '2027-03-01', '2027-04-14')['bars']['items'];
        self::assertSame([45, '14.'], [count($days), $days[44]['label']], '45 dní má popisy');
        $days = $t->kernel->get(StatsPage::class)->data('', '2027-03-01', '2027-04-15')['bars']['items'];
        self::assertSame([46, ''], [count($days), $days[0]['label']], '46 dní je bez popisov');
    }

    /**
     * @dataProvider databases
     */
    public function testAvailableMinutes(string $driver): void
    {
        $t   = $this->kernel($driver, [
            'hours' => [1 => ['open' => true, 'intervals' => [['08:00', '12:00'], ['13:00', '15:30']]]],
        ]);
        $db  = $t->kernel->db();
        $own = Fixtures::insert($db, 'workers', ['name' => 'A', 'hours' => json_encode([
            'custom' => true,
            'days'   => [
                '3' => ['open' => true, 'intervals' => [['09:00', '10:15'], ['12:00', '11:00'], 'zlé', ['7']]],
                '4' => ['open' => false, 'intervals' => [['09:00', '17:00']]],
            ],
        ])]);
        $def = Fixtures::insert($db, 'workers', ['name' => 'B', 'hours' => null]);
        $off = Fixtures::insert($db, 'workers', ['name' => 'C', 'hours' => json_encode(['custom' => false])]);
        $page = $t->kernel->get(StatsPage::class);
        self::assertSame(75, $page->availableMinutes($own, '2027-03-10', '2027-03-11'), 'len streda, zlé intervaly 0');
        self::assertSame(150, $page->availableMinutes($own, '2027-03-01', '2027-03-14'), 'dve stredy');
        self::assertSame(390, $page->availableMinutes($def, '2027-03-08', '2027-03-14'), 'čas prevádzky');
        self::assertSame(390, $page->availableMinutes($off, '2027-03-08', '2027-03-08'));
        self::assertSame(0, $page->availableMinutes($def, '2027-03-09', '2027-03-14'), 'bez pondelka');
        self::assertSame(0, $page->availableMinutes($def, '2027-03-14', '2027-03-08'), 'opačné poradie');
        self::assertSame(0, $page->availableMinutes(999, '2027-03-01', '2027-03-31'), 'neznámy pracovník');
    }

    /**
     * Ukážkové dáta za marec 2027 (a staršie rezervácie a hodnotenia mimo obdobia).
     *
     * @return array<string,int>
     */
    private function seed(Connection $db): array
    {
        $anna  = Fixtures::insert($db, 'workers', ['name' => 'Anna', 'hours' => json_encode([
            'custom' => true,
            'days'   => array_fill_keys(
                ['1', '2', '3', '4', '5'],
                ['open' => true, 'intervals' => [['09:00', '17:00']]]
            ),
        ])]);
        $boris = Fixtures::insert($db, 'workers', ['name' => 'Boris']);
        $cut   = Fixtures::insert($db, 'services', ['name' => 'Strih']);
        $bike  = Fixtures::insert($db, 'services', ['name' => 'Bicykel', 'kind' => 'rental']);
        $c1    = Fixtures::insert($db, 'customers', ['first_name' => 'Jana', 'last_name' => 'Nová']);
        $c2    = Fixtures::insert($db, 'customers', [
            'first_name' => 'Peter', 'last_name' => '', 'created_at' => '2027-03-02 08:00:00',
        ]);
        /** @param array<string,scalar|null> $more */
        $b = function (int $w, int $s, int $c, string $from, string $to, string $status, array $more = []) use ($db) {
            return Fixtures::insert($db, 'bookings', $more + [
                'worker_id' => $w, 'service_id' => $s, 'customer_id' => $c, 'start_at' => $from, 'end_at' => $to,
                'status' => $status,
            ]);
        };
        $b1 = $b($anna, $cut, $c1, '2027-03-08 10:00:00', '2027-03-08 11:00:00', 'confirmed', ['price' => 30]);
        $b2 = $b($anna, $bike, $c2, '2027-03-08 10:30:00', '2027-03-08 12:00:00', 'completed', [
            'price' => 50, 'discount' => 5, 'source' => 'admin',
        ]);
        $b($boris, $cut, $c1, '2027-03-13 09:00:00', '2027-03-13 09:30:00', 'pending', [
            'price' => 20, 'coupon_code' => 'JAR',
        ]);
        $b($anna, $cut, $c2, '2027-03-15 10:00:00', '2027-03-15 11:00:00', 'cancelled', [
            'price' => 99, 'coupon_code' => 'JAR',
        ]);
        $b($boris, $cut, $c2, '2027-03-16 10:00:00', '2027-03-16 11:00:00', 'no_show', ['price' => 10]);
        $b6 = $b($anna, $cut, $c1, '2027-02-10 10:00:00', '2027-02-10 11:00:00', 'confirmed', ['price' => 500]);
        $b($anna, $cut, $c1, '2027-04-01 10:00:00', '2027-04-01 11:00:00', 'confirmed', ['price' => 500]);
        Fixtures::insert($db, 'payments', [
            'method' => 'cash', 'amount' => 40, 'status' => 'paid', 'paid_at' => '2027-03-05 09:00:00',
        ]);
        Fixtures::insert($db, 'payments', [
            'method' => 'cash', 'amount' => 70, 'status' => 'paid', 'paid_at' => '2027-04-01 00:00:00',
        ]);
        Fixtures::insert($db, 'vouchers', ['price' => 50, 'discount' => 10, 'activated_at' => '2027-03-03 10:00:00']);
        Fixtures::insert($db, 'vouchers', ['price' => 80, 'activated_at' => null]);
        Fixtures::insert($db, 'ratings', [
            'booking_id' => $b1, 'worker_id' => $anna, 'stars' => 4, 'created_at' => '2027-03-09 10:00:00',
        ]);
        Fixtures::insert($db, 'ratings', [
            'booking_id' => $b2, 'worker_id' => $anna, 'stars' => 5, 'created_at' => '2027-03-09 11:00:00',
        ]);
        Fixtures::insert($db, 'ratings', [
            'booking_id' => $b6, 'worker_id' => $anna, 'stars' => 1, 'created_at' => '2027-01-09 11:00:00',
        ]);
        return ['anna' => $anna, 'boris' => $boris, 'c1' => $c1, 'c2' => $c2];
    }
}
