<?php

/**
 * - Test výberu pracovníkov a zdrojov pri príprave plánu (`Slots::make`) a pomocných metód.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Slots;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class SlotsTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testMakeReturnsNullForUnavailableService(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $off = Fixtures::insert($db, 'services', ['name' => 'Skryta', 'active' => 0, 'visible' => 1, 'duration' => 60]);
        $hid = Fixtures::insert(
            $db,
            'services',
            ['name' => 'Neviditelna', 'active' => 1, 'visible' => 0, 'duration' => 60]
        );
        $noD = Fixtures::insert(
            $db,
            'services',
            ['name' => 'Bez trvania', 'active' => 1, 'visible' => 1, 'duration' => 0]
        );

        $slots = $t->kernel->get(Slots::class);
        self::assertNull($slots->make($off));
        self::assertNull($slots->make($hid));
        self::assertNull($slots->make($noD));
        self::assertNull($slots->make(999));
        // Admin obchádza aktivitu/viditeľnosť, ale nie chýbajúce trvanie.
        self::assertNotNull($slots->make($off, [], 0, 0, true));
        self::assertNotNull($slots->make($hid, [], 0, 0, true));
        self::assertNull($slots->make($noD, [], 0, 0, true));
    }

    /**
     * @dataProvider databases
     */
    public function testMakeSelectsWorkersAndResources(string $driver): void
    {
        $t   = $this->kernel($driver, ['hours' => $this->hours()]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert(
            $db,
            'services',
            ['name' => 'Strihanie', 'active' => 1, 'visible' => 1, 'duration' => 60]
        );
        $w1  = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1, 'priority' => 0]);
        $w2  = Fixtures::insert($db, 'workers', ['name' => 'Peter', 'active' => 1, 'priority' => 5]);
        $w3  = Fixtures::insert($db, 'workers', ['name' => 'Neaktivny', 'active' => 0]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w2]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w3]);
        $res = Fixtures::insert($db, 'resources', ['name' => 'Sala', 'quantity' => 2, 'active' => 1]);
        $db->insert('service_resource', ['service_id' => $svc, 'resource_id' => $res]);

        $slots    = $t->kernel->get(Slots::class);
        $schedule = $slots->make($svc);
        self::assertNotNull($schedule);
        // Vyššia priorita prvá, neaktívny pracovník chýba.
        self::assertSame([$w2, $w1], $schedule->workerIds());

        // Výber konkrétneho pracovníka (musí byť priradený k službe a aktívny).
        $picked = $slots->make($svc, [], $w1);
        self::assertNotNull($picked);
        self::assertSame([$w1], $picked->workerIds());

        // Neaktívny pracovník bez admina sa nevyberie (plán existuje, ale bez pracovníkov).
        $inactive = $slots->make($svc, [], $w3);
        self::assertNotNull($inactive);
        self::assertSame([], $inactive->workerIds());

        // Admin môže vybrať aj neaktívneho pracovníka.
        $adminPick = $slots->make($svc, [], $w3, 0, true);
        self::assertNotNull($adminPick);
        self::assertSame([$w3], $adminPick->workerIds());
    }

    /**
     * @dataProvider databases
     */
    public function testMakeRentalUsesVirtualWorkerAndBusinessHours(string $driver): void
    {
        $t   = $this->kernel($driver, ['hours' => $this->hours()]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert(
            $db,
            'services',
            ['name' => 'Sala', 'kind' => 'rental', 'active' => 1, 'visible' => 1, 'duration' => 60]
        );
        $w1  = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w1]); // Pri prenájme sa ignoruje.

        $schedule = $t->kernel->get(Slots::class)->make($svc, [], $w1);
        self::assertNotNull($schedule);
        self::assertSame([0], $schedule->workerIds());
    }

    /**
     * @dataProvider databases
     */
    public function testAddonsDuration(string $driver): void
    {
        $t    = $this->kernel($driver);
        $db   = $t->kernel->db();
        $svc  = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'kind' => 'service']);
        $okA  = Fixtures::insert(
            $db,
            'addons',
            ['name' => 'Umytie', 'applies' => 'selected', 'active' => 1, 'duration' => 15]
        );
        $offA = Fixtures::insert(
            $db,
            'addons',
            ['name' => 'Vypnute', 'applies' => 'all', 'active' => 0, 'duration' => 30]
        );
        $notA = Fixtures::insert(
            $db,
            'addons',
            ['name' => 'Cudzie', 'applies' => 'selected', 'active' => 1, 'duration' => 20]
        );
        $db->insert('service_addon', ['service_id' => $svc, 'addon_id' => $okA]);

        $slots = $t->kernel->get(Slots::class);
        self::assertSame(0, $slots->addonsDuration($svc, []));
        self::assertSame(15, $slots->addonsDuration($svc, [$okA, $offA, $notA]));
    }

    public function testWorkerHoursFallsBackToBusinessHoursUnlessCustom(): void
    {
        $hours = $this->hours();
        $t     = new TestKernel(['hours' => $hours]);
        $slots = $t->kernel->get(Slots::class);

        self::assertSame($hours, $slots->workerHours(['hours' => null]));
        self::assertSame($hours, $slots->workerHours(['hours' => '']));
        self::assertSame($hours, $slots->workerHours(['hours' => json_encode(['custom' => false, 'days' => ['x']])]));

        $custom = [1 => ['open' => true, 'intervals' => [['08:00', '12:00']]]];
        self::assertSame($custom, $slots->workerHours(['hours' => json_encode(['custom' => true, 'days' => $custom])]));
    }

    /**
     * Pracovný čas prevádzky použitý v testoch: otvorené každý deň 09:00–17:00.
     *
     * @return array<int,array<string,mixed>>
     */
    private function hours(): array
    {
        $day = ['open' => true, 'intervals' => [['09:00', '17:00']]];
        return [1 => $day, 2 => $day, 3 => $day, 4 => $day, 5 => $day, 6 => $day, 7 => $day];
    }
}
