<?php

/**
 * - Test SQL administračných štatistík: KPI, pracovníci, služby, dni, heatmapa, zákazníci.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Port\Connection;
use Prenota\Core\Storage\Repository\StatsRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class StatsRepositoryTest extends StorageTestCase
{
    private const START = '2027-03-08 00:00:00';
    private const END   = '2027-03-15 00:00:00';

    /**
     * Pripraví zákazníkov, pracovníkov, služby a rezervácie pre testy štatistík.
     *
     * @return array<string,int>
     */
    private function seed(Connection $db): array
    {
        $c1 = Fixtures::insert($db, 'customers', []);
        $c2 = Fixtures::insert($db, 'customers', []);
        $w1 = Fixtures::insert($db, 'workers', ['name' => 'Jana']);
        $w2 = Fixtures::insert($db, 'workers', ['name' => 'Peter']);
        $s1 = Fixtures::insert($db, 'services', ['name' => 'Masáž', 'kind' => 'service']);
        $s2 = Fixtures::insert($db, 'services', ['name' => 'Bicykel', 'kind' => 'rental']);

        // Skoršia rezervácia C1 (mimo obdobia) – kvôli testu „vracajúci sa zákazník“.
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $c1, 'worker_id' => $w1, 'service_id' => $s1,
            'start_at' => '2027-02-01 09:00:00', 'end_at' => '2027-02-01 09:30:00',
            'status' => 'completed', 'price' => 0, 'discount' => 0,
        ]);
        // b1: C1, w1, s1, potvrdená, streda 9:00–10:00 (60 min), tržba 90.
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $c1, 'worker_id' => $w1, 'service_id' => $s1,
            'start_at' => '2027-03-10 09:00:00', 'end_at' => '2027-03-10 10:00:00',
            'status' => 'confirmed', 'price' => 100, 'discount' => 10, 'source' => 'web',
        ]);
        // b2: C2, w2, s2, dokončená, štvrtok 9:00–9:30 (30 min), tržba 50.
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $c2, 'worker_id' => $w2, 'service_id' => $s2,
            'start_at' => '2027-03-11 09:00:00', 'end_at' => '2027-03-11 09:30:00',
            'status' => 'completed', 'price' => 50, 'discount' => 0, 'source' => 'admin',
        ]);
        // b3: C1, w1, s1, čakajúca so zľavovým kódom, piatok 9:00–9:15 (15 min), tržba 20.
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $c1, 'worker_id' => $w1, 'service_id' => $s1,
            'start_at' => '2027-03-12 09:00:00', 'end_at' => '2027-03-12 09:15:00',
            'status' => 'pending', 'price' => 20, 'discount' => 0, 'source' => 'web', 'coupon_code' => 'SUMMER',
        ]);
        // b4: C2, w2, s2, zrušená – nepočíta sa do KPI, ale do rozdelenia podľa stavu áno.
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $c2, 'worker_id' => $w2, 'service_id' => $s2,
            'start_at' => '2027-03-13 09:00:00', 'end_at' => '2027-03-13 09:10:00',
            'status' => 'cancelled', 'price' => 10, 'discount' => 0,
        ]);
        // b5: C1, w1, s1, potvrdená, nedeľa 23:30–23:45 (15 min), tržba 30.
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $c1, 'worker_id' => $w1, 'service_id' => $s1,
            'start_at' => '2027-03-14 23:30:00', 'end_at' => '2027-03-14 23:45:00',
            'status' => 'confirmed', 'price' => 30, 'discount' => 0, 'source' => 'web',
        ]);
        // Mimo obdobia – nesmie sa počítať do ničoho.
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $c1, 'worker_id' => $w1, 'service_id' => $s1,
            'start_at' => '2027-03-20 09:00:00', 'end_at' => '2027-03-20 10:00:00',
            'status' => 'confirmed', 'price' => 999, 'discount' => 0,
        ]);

        return ['c1' => $c1, 'c2' => $c2, 'w1' => $w1, 'w2' => $w2, 's1' => $s1, 's2' => $s2];
    }

    /**
     * @dataProvider databases
     */
    public function testStatusCountsAndKpi(string $driver): void
    {
        $db   = $this->connect($driver);
        $repo = new StatsRepository($db);
        $this->seed($db);

        $byStatus = [];
        foreach ($repo->statusCounts(self::START, self::END) as $r) {
            $byStatus[$r['status']] = (int) $r['n'];
        }
        ksort($byStatus);
        self::assertSame(['cancelled' => 1, 'completed' => 1, 'confirmed' => 2, 'pending' => 1], $byStatus);

        $kpi = $repo->kpi(self::START, self::END);
        self::assertNotNull($kpi);
        self::assertSame(4, (int) $kpi['n'], 'bez zrušenej rezervácie');
        self::assertSame(190.0, (float) $kpi['rev']);
        self::assertSame(120, (int) $kpi['mins']);
        self::assertSame(2, (int) $kpi['cust']);
        self::assertSame(3, (int) $kpi['web']);
    }

    /**
     * @dataProvider databases
     */
    public function testPaymentsNewAndReturningCustomers(string $driver): void
    {
        $db   = $this->connect($driver);
        $repo = new StatsRepository($db);
        $this->seed($db);

        Fixtures::insert($db, 'payments', [
            'method' => 'card', 'amount' => 75, 'status' => 'paid', 'paid_at' => '2027-03-10 12:00:00',
        ]);
        Fixtures::insert($db, 'payments', [
            'method' => 'card', 'amount' => 999, 'status' => 'paid', 'paid_at' => '2027-01-01 12:00:00',
        ]);
        Fixtures::insert($db, 'payments', [
            'method' => 'card', 'amount' => 999, 'status' => 'pending', 'paid_at' => '2027-03-10 12:00:00',
        ]);
        self::assertSame('75.00', number_format((float) $repo->paymentsTotal(self::START, self::END), 2, '.', ''));

        // Zákazníci zo seed() majú created_at mimo obdobia (Fixtures::TIME) – tu overíme len nových v období.
        Fixtures::insert($db, 'customers', ['created_at' => '2027-03-10 08:00:00']);
        Fixtures::insert($db, 'customers', ['created_at' => '2027-03-11 08:00:00']);
        Fixtures::insert($db, 'customers', ['created_at' => '2027-01-01 08:00:00']);
        self::assertSame(2, (int) $repo->newCustomers(self::START, self::END));

        self::assertSame(
            1,
            (int) $repo->returningCustomers(self::START, self::END),
            'len c1 má skoršiu potvrdenú/dokončenú rezerváciu'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testVouchersCouponsAndRatings(string $driver): void
    {
        $db   = $this->connect($driver);
        $repo = new StatsRepository($db);
        $seed = $this->seed($db);

        Fixtures::insert($db, 'vouchers', ['price' => 80, 'discount' => 5, 'activated_at' => '2027-03-10 12:00:00']);
        Fixtures::insert($db, 'vouchers', ['price' => 999, 'discount' => 0, 'activated_at' => '2027-01-01 12:00:00']);
        $vouchers = $repo->vouchers(self::START, self::END);
        self::assertNotNull($vouchers);
        self::assertSame(1, (int) $vouchers['n']);
        self::assertSame(75.0, (float) $vouchers['s']);

        self::assertSame(1, (int) $repo->couponsUsed(self::START, self::END), 'len b3 má kód a nie je zrušená');

        Fixtures::insert($db, 'ratings', [
            'customer_id' => $seed['c1'], 'worker_id' => $seed['w1'], 'booking_id' => 101, 'stars' => 5,
            'created_at' => '2027-03-10 10:00:00',
        ]);
        Fixtures::insert($db, 'ratings', [
            'customer_id' => $seed['c1'], 'worker_id' => $seed['w1'], 'booking_id' => 102, 'stars' => 3,
            'created_at' => '2027-03-11 09:00:00',
        ]);
        Fixtures::insert($db, 'ratings', [
            'customer_id' => $seed['c2'], 'worker_id' => $seed['w2'], 'booking_id' => 103, 'stars' => 1,
            'created_at' => '2027-01-01 00:00:00',
        ]);
        $ratings = $repo->ratings(self::START, self::END);
        self::assertNotNull($ratings);
        self::assertSame(2, (int) $ratings['n']);
        self::assertSame(4.0, (float) $ratings['a']);

        self::assertSame(
            4.0,
            (float) $repo->workerRating($seed['w1']),
            'priemer z oboch hodnotení w1, workerRating nefiltruje obdobím'
        );
        self::assertSame(
            1.0,
            (float) $repo->workerRating($seed['w2']),
            'hodnotenie w2 je mimo testovaného obdobia, ale workerRating ho stále počíta'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testWorkerAndServiceStats(string $driver): void
    {
        $db   = $this->connect($driver);
        $repo = new StatsRepository($db);
        $this->seed($db);

        $workers = $repo->workerStats(self::START, self::END);
        self::assertSame('Jana', $workers[0]['name'], 'najvyššia tržba prvá');
        self::assertSame(3, (int) $workers[0]['n']);
        self::assertSame(140.0, (float) $workers[0]['rev']);
        self::assertSame(90, (int) $workers[0]['mins']);
        self::assertSame('Peter', $workers[1]['name']);
        self::assertSame(1, (int) $workers[1]['n']);
        self::assertSame(50.0, (float) $workers[1]['rev']);
        self::assertSame(30, (int) $workers[1]['mins']);

        $services = $repo->serviceStats(self::START, self::END);
        self::assertSame('Masáž', $services[0]['name']);
        self::assertSame('service', $services[0]['kind']);
        self::assertSame(3, (int) $services[0]['n']);
        self::assertSame(140.0, (float) $services[0]['rev']);
        self::assertSame('Bicykel', $services[1]['name']);
        self::assertSame('rental', $services[1]['kind']);
        self::assertSame(1, (int) $services[1]['n']);
        self::assertSame(50.0, (float) $services[1]['rev']);
    }

    /**
     * @dataProvider databases
     */
    public function testPerDayHeatmapAndTopCustomers(string $driver): void
    {
        $db   = $this->connect($driver);
        $repo = new StatsRepository($db);
        $seed = $this->seed($db);

        $perDay = [];
        foreach ($repo->perDay(self::START, self::END) as $r) {
            $perDay[$r['d']] = ['n' => (int) $r['n'], 'rev' => (float) $r['rev']];
        }
        self::assertSame(['n' => 1, 'rev' => 90.0], $perDay['2027-03-10']);
        self::assertSame(['n' => 1, 'rev' => 50.0], $perDay['2027-03-11']);
        self::assertSame(['n' => 1, 'rev' => 20.0], $perDay['2027-03-12']);
        self::assertSame(['n' => 1, 'rev' => 30.0], $perDay['2027-03-14']);
        self::assertArrayNotHasKey('2027-03-13', $perDay, 'zrušená rezervácia sa do dní nepočíta');

        $heat = [];
        foreach ($repo->heatmap(self::START, self::END) as $r) {
            $heat[(int) $r['wd']][(int) $r['h']] = (int) $r['n'];
        }
        self::assertSame(1, $heat[2][9] ?? null, 'streda 9:00 (b1)');
        self::assertSame(1, $heat[3][9] ?? null, 'štvrtok 9:00 (b2)');
        self::assertSame(1, $heat[4][9] ?? null, 'piatok 9:00 (b3)');
        self::assertSame(1, $heat[6][23] ?? null, 'nedeľa 23:00 (b5)');

        $top = $repo->topCustomers(self::START, self::END);
        self::assertSame($seed['c1'], (int) $top[0]['id']);
        self::assertSame(3, (int) $top[0]['n']);
        self::assertSame(140.0, (float) $top[0]['rev']);
        self::assertSame($seed['c2'], (int) $top[1]['id']);
        self::assertSame(1, (int) $top[1]['n']);
        self::assertSame(50.0, (float) $top[1]['rev']);
    }
}
