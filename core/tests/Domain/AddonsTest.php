<?php

/**
 * - Test priradenia doplnkov k službám a prenájmom.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Addons;
use Prenota\Core\Tests\Storage\Fixtures;

final class AddonsTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testMapAndForService(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'kind' => 'service']);
        $ren = Fixtures::insert($db, 'services', ['name' => 'Sála', 'kind' => 'rental']);
        $sel = Fixtures::insert($db, 'addons', ['name' => 'Umytie', 'applies' => 'selected', 'active' => 1]);
        $all = Fixtures::insert($db, 'addons', ['name' => 'Káva', 'applies' => 'all', 'active' => 1]);
        $rnt = Fixtures::insert($db, 'addons', ['name' => 'Projektor', 'applies' => 'rental', 'active' => 1]);
        $off = Fixtures::insert($db, 'addons', ['name' => 'Staré', 'applies' => 'all', 'active' => 0]);
        $db->insert('service_addon', ['service_id' => $svc, 'addon_id' => $sel]);
        $db->insert('service_addon', ['service_id' => $svc, 'addon_id' => $off]);

        $a = $t->kernel->get(Addons::class);
        self::assertSame([$svc => [$sel, $all], $ren => [$all, $rnt]], $a->map());
        self::assertSame([$sel, $off, $all], $a->forService($svc), 'forService neberie ohľad na aktívnosť priradených');
        self::assertSame([$all, $rnt], $a->forService($ren));
        self::assertSame([], $a->forService(999));
    }

    public function testApplies(): void
    {
        $a = (new \Prenota\Core\Tests\TestKernel())->kernel->get(Addons::class);
        self::assertSame(['selected', 'service', 'rental', 'all'], array_keys($a->applies()));
        self::assertSame('For all services', $a->applies()['service']);
    }
}
