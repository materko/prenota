<?php

/**
 * - Test SQL pre výpočet voľných termínov: blokované časy a aktívne rezervácie v rozsahu.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\SlotRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class SlotRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testBlockedBetween(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new SlotRepository($db);

        $inside = Fixtures::insert($db, 'blocked', [
            'start_at' => '2027-01-04 09:00:00', 'end_at' => '2027-01-04 10:00:00',
        ]);
        $before = Fixtures::insert($db, 'blocked', [
            'start_at' => '2027-01-01 09:00:00', 'end_at' => '2027-01-01 10:00:00',
        ]);
        $weeklyOpen = Fixtures::insert($db, 'blocked', [
            'start_at' => '2026-12-07 09:00:00', 'end_at' => '2026-12-07 10:00:00', 'repeat_weekly' => 1,
        ]);
        $weeklyExpired = Fixtures::insert($db, 'blocked', [
            'start_at' => '2026-12-07 09:00:00', 'end_at' => '2026-12-07 10:00:00', 'repeat_weekly' => 1,
            'repeat_until' => '2026-12-31',
        ]);

        $ids = array_map(
            fn ($x) => (int) $x['id'],
            $r->blockedBetween('2027-01-04 00:00:00', '2027-01-05 00:00:00', '2027-01-04')
        );

        self::assertContains($inside, $ids);
        self::assertContains($weeklyOpen, $ids);
        self::assertNotContains($before, $ids);
        self::assertNotContains($weeklyExpired, $ids);
    }

    /**
     * @dataProvider databases
     */
    public function testActiveBookingsBetween(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new SlotRepository($db);

        $svc = Fixtures::insert($db, 'services', [
            'name' => 'Masáž', 'buffer_before' => 5, 'buffer_after' => 10, 'capacity' => 2,
        ]);

        $confirmed = Fixtures::insert($db, 'bookings', [
            'service_id' => $svc, 'worker_id' => 1, 'status' => 'confirmed',
            'start_at' => '2027-01-04 09:00:00', 'end_at' => '2027-01-04 10:00:00',
        ]);
        $cancelled = Fixtures::insert($db, 'bookings', [
            'service_id' => $svc, 'worker_id' => 1, 'status' => 'cancelled',
            'start_at' => '2027-01-04 09:00:00', 'end_at' => '2027-01-04 10:00:00',
        ]);
        $outside = Fixtures::insert($db, 'bookings', [
            'service_id' => $svc, 'worker_id' => 1, 'status' => 'confirmed',
            'start_at' => '2027-01-01 09:00:00', 'end_at' => '2027-01-01 10:00:00',
        ]);
        $excluded = Fixtures::insert($db, 'bookings', [
            'service_id' => $svc, 'worker_id' => 1, 'status' => 'pending',
            'start_at' => '2027-01-04 09:00:00', 'end_at' => '2027-01-04 10:00:00',
        ]);

        $rows = $r->activeBookingsBetween('2027-01-04 00:00:00', '2027-01-05 00:00:00', $excluded);
        $ids  = array_map(fn ($x) => (int) $x['id'], $rows);

        self::assertSame([$confirmed], $ids);
        self::assertNotContains($cancelled, $ids);
        self::assertNotContains($outside, $ids);
        self::assertNotContains($excluded, $ids);

        $row = $rows[0];
        self::assertSame('5', $row['buffer_before']);
        self::assertSame('10', $row['buffer_after']);
        self::assertSame('2', $row['capacity']);
    }
}
