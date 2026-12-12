<?php

/**
 * - Test plánu voľných termínov (Schedule): voľné časy dňa, kapacita a zdroje, prestávky,
 *   blokácie, vylúčená rezervácia, obmedzenia hours_before/days_ahead a prechod letného času.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Slots;
use Prenota\Core\Tests\Storage\Fixtures;

final class ScheduleTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testDayListsFreeTimesWithinHoursSortedByPriority(string $driver): void
    {
        $t   = $this->kernel($driver, ['hours' => $this->hours(), 'interval' => 15]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'duration' => 60]);
        $w1  = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1, 'priority' => 0]);
        $w2  = Fixtures::insert($db, 'workers', ['name' => 'Peter', 'active' => 1, 'priority' => 5]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w2]);

        $schedule = $t->kernel->get(Slots::class)->make($svc, [], 0, 0, true);
        self::assertNotNull($schedule);
        $schedule->load('2027-03-15', '2027-03-15');
        $times = $schedule->day('2027-03-15');

        self::assertArrayHasKey('09:00', $times);
        self::assertArrayNotHasKey('08:45', $times, 'pred otvorením');
        self::assertArrayNotHasKey('16:15', $times, 'termín (60 min) by presiahol zatvorenie o 17:00');
        self::assertArrayHasKey('16:00', $times, 'posledný termín presne do zatvorenia');
        // Vyššia priorita (w2) je v zozname pred w1.
        self::assertSame([$w2, $w1], $times['09:00']);
    }

    /**
     * @dataProvider databases
     */
    public function testCapacityAndResourceAvailability(string $driver): void
    {
        $t    = $this->kernel($driver, ['hours' => $this->hours(), 'interval' => 15]);
        $db   = $t->kernel->db();
        $svc  = Fixtures::insert($db, 'services', ['name' => 'Jóga', 'duration' => 30, 'capacity' => 2]);
        $other = Fixtures::insert($db, 'services', ['name' => 'Iná', 'duration' => 30]);
        $w    = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);
        $res = Fixtures::insert($db, 'resources', ['name' => 'Sála', 'quantity' => 1, 'active' => 1]);
        $db->insert('service_resource', ['service_id' => $svc, 'resource_id' => $res]);
        $db->insert('service_resource', ['service_id' => $other, 'resource_id' => $res]);

        // 1. rezervácia v tej istej skupinovej hodine (zaberá 1 z kapacity 2).
        Fixtures::insert($db, 'bookings', [
            'service_id' => $svc, 'worker_id' => $w,
            'start_at'   => '2027-03-15 10:00:00', 'end_at' => '2027-03-15 10:30:00', 'status' => 'confirmed',
        ]);
        // Rezervácia inej služby v rovnakom čase zaberá jediný kus zdroja (Sála).
        $otherW = Fixtures::insert($db, 'workers', ['name' => 'Iny', 'active' => 1]);
        Fixtures::insert($db, 'bookings', [
            'service_id' => $other, 'worker_id' => $otherW,
            'start_at'   => '2027-03-15 11:00:00', 'end_at' => '2027-03-15 11:30:00', 'status' => 'confirmed',
        ]);

        $schedule = $t->kernel->get(Slots::class)->make($svc, [], 0, 0, true);
        self::assertNotNull($schedule);
        $schedule->load('2027-03-15', '2027-03-15');

        self::assertTrue($schedule->check($w, '2027-03-15 10:00:00', true), 'kapacita 2, obsadené len 1 miesto');
        self::assertFalse($schedule->check($w, '2027-03-15 11:00:00', true), 'zdroj Sála obsadený inou službou');
        self::assertTrue($schedule->check($w, '2027-03-15 12:00:00', true), 'voľný čas aj zdroj');

        // Druhá rezervácia v tej istej skupinovej hodine naplní kapacitu 2.
        Fixtures::insert($db, 'bookings', [
            'service_id' => $svc, 'worker_id' => $w,
            'start_at'   => '2027-03-15 10:00:00', 'end_at' => '2027-03-15 10:30:00', 'status' => 'confirmed',
        ]);
        $schedule->load('2027-03-15', '2027-03-15');
        self::assertFalse($schedule->check($w, '2027-03-15 10:00:00', true), 'kapacita 2 naplnená');
    }

    /**
     * @dataProvider databases
     */
    public function testBuffersBeforeAndAfterBlockAdjacentBookings(string $driver): void
    {
        $t   = $this->kernel($driver, ['hours' => $this->hours(), 'interval' => 15]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', [
            'name' => 'Masáž', 'duration' => 30, 'buffer_before' => 15, 'buffer_after' => 15,
        ]);
        $w = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);
        Fixtures::insert($db, 'bookings', [
            'service_id' => $svc, 'worker_id' => $w,
            'start_at'   => '2027-03-15 10:00:00', 'end_at' => '2027-03-15 10:30:00', 'status' => 'confirmed',
        ]);

        $schedule = $t->kernel->get(Slots::class)->make($svc, [], 0, 0, true);
        self::assertNotNull($schedule);
        $schedule->load('2027-03-15', '2027-03-15');

        self::assertFalse($schedule->check($w, '2027-03-15 09:05:00', true), 'prestávka pred rezerváciou');
        self::assertFalse($schedule->check($w, '2027-03-15 10:45:00', true), 'prestávka po rezervácii');
        self::assertTrue($schedule->check($w, '2027-03-15 12:00:00', true), 'dostatočný odstup');
    }

    /**
     * @dataProvider databases
     */
    public function testBlockedTimeAndRepeatWeekly(string $driver): void
    {
        $t   = $this->kernel($driver, ['hours' => $this->hours(), 'interval' => 15]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'duration' => 30]);
        $w   = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);
        $res = Fixtures::insert($db, 'resources', ['name' => 'Stolička', 'quantity' => 1, 'active' => 1]);
        $db->insert('service_resource', ['service_id' => $svc, 'resource_id' => $res]);

        // Priamy blok pre konkrétneho pracovníka.
        Fixtures::insert($db, 'blocked', [
            'worker_id' => $w, 'resource_id' => null,
            'start_at'  => '2027-03-15 09:00:00', 'end_at' => '2027-03-15 09:30:00', 'repeat_weekly' => 0,
        ]);
        // Blok zdroja bez ohľadu na pracovníka.
        Fixtures::insert($db, 'blocked', [
            'worker_id' => null, 'resource_id' => $res,
            'start_at'  => '2027-03-15 16:00:00', 'end_at' => '2027-03-15 16:30:00', 'repeat_weekly' => 0,
        ]);
        // Týždenne opakovaný blok, prvý výskyt o dva týždne skôr.
        Fixtures::insert($db, 'blocked', [
            'worker_id' => $w, 'resource_id' => null,
            'start_at'  => '2027-03-01 14:00:00', 'end_at' => '2027-03-01 14:30:00', 'repeat_weekly' => 1,
        ]);

        $schedule = $t->kernel->get(Slots::class)->make($svc, [], 0, 0, true);
        self::assertNotNull($schedule);
        $schedule->load('2027-03-15', '2027-03-15');

        self::assertFalse($schedule->check($w, '2027-03-15 09:15:00', true), 'priamy blok pracovníka');
        self::assertFalse($schedule->check($w, '2027-03-15 16:15:00', true), 'blok zdroja');
        self::assertFalse($schedule->check($w, '2027-03-15 14:15:00', true), 'týždenne opakovaný blok');
        self::assertTrue($schedule->check($w, '2027-03-15 11:00:00', true), 'voľný čas mimo blokov');
    }

    /**
     * @dataProvider databases
     */
    public function testCalendarBlockUsesBufferFromSettings(string $driver): void
    {
        $t   = $this->kernel($driver, [
            'hours'                  => $this->hours(),
            'interval'               => 15,
            'calendar_buffer_before' => 30,
            'calendar_buffer_after'  => 15,
        ]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'duration' => 60]);
        $w   = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);
        // Súkromná udalosť zo synchronizovaného kalendára 13:00–14:00.
        Fixtures::insert($db, 'blocked', [
            'worker_id'   => $w, 'start_at' => '2027-03-15 13:00:00', 'end_at' => '2027-03-15 14:00:00',
            'calendar_id' => 1, 'remote_id' => 'ev1',
        ]);

        $schedule = $t->kernel->get(Slots::class)->make($svc, [], 0, 0, true);
        self::assertNotNull($schedule);
        $schedule->load('2027-03-15', '2027-03-15');

        self::assertTrue($schedule->check($w, '2027-03-15 11:30:00', true), 'koniec 12:30 = 30 min pred udalosťou');
        self::assertFalse($schedule->check($w, '2027-03-15 11:45:00', true), 'koniec 12:45 je v rezerve pred');
        self::assertFalse($schedule->check($w, '2027-03-15 14:00:00', true), 'začiatok 14:00 je v rezerve po');
        self::assertTrue($schedule->check($w, '2027-03-15 14:15:00', true), 'začiatok 14:15 po rezerve');
    }

    /**
     * @dataProvider databases
     */
    public function testBlockOwnBufferOverridesSettingsAndManualBlockDefaultsToZero(string $driver): void
    {
        $t   = $this->kernel($driver, [
            'hours'                  => $this->hours(),
            'interval'               => 15,
            'calendar_buffer_before' => 30,
            'calendar_buffer_after'  => 30,
        ]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'duration' => 30]);
        $w   = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);
        // Udalosť z kalendára s vlastnou rezervou: 60 min pred, 0 po.
        Fixtures::insert($db, 'blocked', [
            'worker_id'     => $w, 'start_at' => '2027-03-15 13:00:00', 'end_at' => '2027-03-15 13:30:00',
            'calendar_id'   => 1, 'remote_id' => 'ev1', 'buffer_before' => 60, 'buffer_after' => 0,
        ]);
        // Ručný blok bez rezervy: nastavenie pre kalendár naň neplatí.
        Fixtures::insert($db, 'blocked', [
            'worker_id' => $w, 'start_at' => '2027-03-15 10:00:00', 'end_at' => '2027-03-15 10:30:00',
        ]);
        // Ručný blok s vlastnou rezervou po.
        Fixtures::insert($db, 'blocked', [
            'worker_id'    => $w, 'start_at' => '2027-03-15 15:00:00', 'end_at' => '2027-03-15 15:30:00',
            'buffer_after' => 20,
        ]);

        $schedule = $t->kernel->get(Slots::class)->make($svc, [], 0, 0, true);
        self::assertNotNull($schedule);
        $schedule->load('2027-03-15', '2027-03-15');

        self::assertFalse($schedule->check($w, '2027-03-15 11:45:00', true), 'vlastná rezerva 60 min pred');
        self::assertTrue($schedule->check($w, '2027-03-15 11:30:00', true), 'koniec 12:00 = 60 min pred');
        self::assertTrue($schedule->check($w, '2027-03-15 13:30:00', true), 'vlastná rezerva po = 0 prepíše 30');
        self::assertTrue($schedule->check($w, '2027-03-15 09:30:00', true), 'ručný blok: koniec presne na začiatku');
        self::assertTrue($schedule->check($w, '2027-03-15 10:30:00', true), 'ručný blok: začiatok presne na konci');
        self::assertFalse($schedule->check($w, '2027-03-15 15:45:00', true), 'ručný blok: vlastná rezerva po 20');
        self::assertTrue($schedule->check($w, '2027-03-15 16:00:00', true), 'ručný blok: po rezerve');
    }

    /**
     * @dataProvider databases
     */
    public function testBlockBufferReachesAcrossMidnightAndAppliesToWeeklyRepeat(string $driver): void
    {
        $open = ['open' => 1, 'intervals' => [['00:00', '24:00']]];
        $t    = $this->kernel($driver, [
            'hours'                 => array_fill(1, 7, $open),
            'interval'              => 15,
            'calendar_buffer_before' => 30,
        ]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'duration' => 15]);
        $w   = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);
        // Udalosť z kalendára nasledujúci deň o 00:15 – rezerva zasahuje do 15. 3. od 23:45.
        Fixtures::insert($db, 'blocked', [
            'worker_id'   => $w, 'start_at' => '2027-03-16 00:15:00', 'end_at' => '2027-03-16 01:00:00',
            'calendar_id' => 1, 'remote_id' => 'ev1',
        ]);
        // Týždenne opakovaný ručný blok s vlastnou rezervou pred (prvý výskyt o týždeň skôr).
        Fixtures::insert($db, 'blocked', [
            'worker_id'     => $w, 'start_at' => '2027-03-08 12:00:00', 'end_at' => '2027-03-08 12:30:00',
            'repeat_weekly' => 1, 'buffer_before' => 30,
        ]);

        $schedule = $t->kernel->get(Slots::class)->make($svc, [], 0, 0, true);
        self::assertNotNull($schedule);
        $schedule->load('2027-03-15', '2027-03-15');

        self::assertFalse($schedule->check($w, '2027-03-15 23:45:00', true), 'rezerva cez polnoc');
        self::assertTrue($schedule->check($w, '2027-03-15 23:30:00', true), 'pred rezervou');
        self::assertFalse($schedule->check($w, '2027-03-15 11:30:00', true), 'rezerva opakovaného bloku');
        self::assertTrue($schedule->check($w, '2027-03-15 11:15:00', true), 'pred rezervou opakovaného bloku');
    }

    /**
     * @dataProvider databases
     */
    public function testExcludedBookingIsIgnoredInCollisions(string $driver): void
    {
        $t   = $this->kernel($driver, ['hours' => $this->hours(), 'interval' => 15]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'duration' => 30]);
        $w   = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);
        $id = Fixtures::insert($db, 'bookings', [
            'service_id' => $svc, 'worker_id' => $w,
            'start_at'   => '2027-03-15 10:00:00', 'end_at' => '2027-03-15 10:30:00', 'status' => 'confirmed',
        ]);

        $slots = $t->kernel->get(Slots::class);

        $withBooking = $slots->make($svc, [], 0, 0, true);
        self::assertNotNull($withBooking);
        $withBooking->load('2027-03-15', '2027-03-15');
        self::assertFalse($withBooking->check($w, '2027-03-15 10:00:00', true), 'bez vylúčenia kolíduje');

        $excluding = $slots->make($svc, [], 0, $id, true);
        self::assertNotNull($excluding);
        $excluding->load('2027-03-15', '2027-03-15');
        self::assertTrue(
            $excluding->check($w, '2027-03-15 10:00:00', true),
            'vlastná rezervácia sa pri úprave ignoruje'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testHoursBeforeAndDaysAheadApplyOnlyWithoutAdmin(string $driver): void
    {
        $t   = $this->kernel(
            $driver,
            ['hours' => $this->hours(), 'interval' => 15, 'hours_before' => 2, 'days_ahead' => 1]
        );
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'duration' => 30]);
        $w   = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);

        $slots = $t->kernel->get(Slots::class);

        // Hodiny FixedClock: 2027-03-10 14:00. hours_before=2h → od 16:00, days_ahead=1 → po 2027-03-11.
        $schedule = $slots->make($svc);
        self::assertNotNull($schedule);
        $schedule->load('2027-03-10', '2027-03-12');
        $today = $schedule->day('2027-03-10');
        self::assertArrayNotHasKey('15:45', $today, 'menej ako hours_before hodín od teraz');
        self::assertArrayHasKey('16:00', $today);
        self::assertNotEmpty($schedule->day('2027-03-11'), 'presne v hranici days_ahead');
        self::assertSame([], $schedule->day('2027-03-12'), 'za hranicou days_ahead');

        $admin = $slots->make($svc, [], 0, 0, true);
        self::assertNotNull($admin);
        $admin->load('2027-03-12', '2027-03-12');
        self::assertNotEmpty($admin->day('2027-03-12'), 'admin obmedzenia neplatia');
    }

    /**
     * @dataProvider databases
     */
    public function testDaySpringForwardHasNoGapOrDuplicate(string $driver): void
    {
        $times = $this->buildDstSchedule($driver, '2027-03-28');

        self::assertArrayNotHasKey('02:00', $times, 'tento čas na jar neexistuje');
        self::assertArrayHasKey('01:45', $times);
        self::assertArrayHasKey('03:00', $times);
        $keys = array_keys($times);
        self::assertSame('03:00', $keys[array_search('01:45', $keys, true) + 1], 'plynulý prechod bez diery');
        self::assertCount(20, $times, '6 hodín minus 1 hodina posunu, krok 15 min');
    }

    /**
     * @dataProvider databases
     */
    public function testDayFallBackHasNoDuplicate(string $driver): void
    {
        $times = $this->buildDstSchedule($driver, '2027-10-31');

        self::assertCount(24, $times, '6 hodín, krok 15 min, bez duplicitných miestnych časov');
        foreach (['01:45', '02:00', '02:15', '02:30', '02:45', '03:00'] as $label) {
            self::assertArrayHasKey($label, $times);
            self::assertCount(1, $times[$label], "$label sa nemá zdvojiť pri posune času");
        }
    }

    /**
     * Pripraví jedného pracovníka s nedeľným pracovným časom 00:00–06:00 a vráti `day()` daného dňa.
     *
     * @return array<string,int[]>
     */
    private function buildDstSchedule(string $driver, string $date): array
    {
        $off  = ['open' => false, 'intervals' => []];
        $sun  = ['open' => true, 'intervals' => [['00:00', '06:00']]];
        $hours = [1 => $off, 2 => $off, 3 => $off, 4 => $off, 5 => $off, 6 => $off, 7 => $sun];

        $t   = $this->kernel($driver, ['hours' => $hours, 'interval' => 15]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Nočná', 'duration' => 15]);
        $w   = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);

        $schedule = $t->kernel->get(Slots::class)->make($svc, [], 0, 0, true);
        self::assertNotNull($schedule);
        $schedule->load($date, $date);
        return $schedule->day($date);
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
