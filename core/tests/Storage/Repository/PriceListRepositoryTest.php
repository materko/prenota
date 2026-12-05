<?php

/**
 * - Test SQL synchronizácie s cenníkom (cennik_ref na kategóriách, cennik_id na službách a doplnkoch).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\PriceListRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class PriceListRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testCategoryCrud(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new PriceListRepository($db);

        $t = $db->table('categories');

        $id = $r->insertCategory(['name' => 'Manikúra', 'cennik_ref' => 'k:1']);
        self::assertSame('Manikúra', $db->value("SELECT name FROM $t WHERE id = ?", [$id]));
        self::assertSame('k:1', $db->value("SELECT cennik_ref FROM $t WHERE id = ?", [$id]));

        $r->updateCategory($id, ['name' => 'Manikúra a pedikúra']);
        self::assertSame('Manikúra a pedikúra', $db->value("SELECT name FROM $t WHERE id = ?", [$id]));
    }

    /**
     * @dataProvider databases
     */
    public function testServiceCrud(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new PriceListRepository($db);

        $t = $db->table('services');

        $id = $r->insertService(['name' => 'Gélové nechty', 'cennik_id' => 5]);
        self::assertSame('5', $db->value("SELECT cennik_id FROM $t WHERE id = ?", [$id]));

        $r->updateService($id, ['price' => 25]);
        self::assertSame(25.0, (float) $db->value("SELECT price FROM $t WHERE id = ?", [$id]));

        $r->deleteService($id);
        self::assertNull($db->value("SELECT name FROM $t WHERE id = ?", [$id]));
    }

    /**
     * @dataProvider databases
     */
    public function testAddonCrud(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new PriceListRepository($db);

        $t = $db->table('addons');

        $id = $r->insertAddon(['name' => 'Parafín', 'cennik_id' => 7]);
        self::assertSame('7', $db->value("SELECT cennik_id FROM $t WHERE id = ?", [$id]));

        $r->updateAddon($id, ['price' => 3]);
        self::assertSame(3.0, (float) $db->value("SELECT price FROM $t WHERE id = ?", [$id]));

        $r->deleteAddon($id);
        self::assertNull($db->value("SELECT name FROM $t WHERE id = ?", [$id]));
    }

    /**
     * @dataProvider databases
     */
    public function testCountBookingsForService(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new PriceListRepository($db);
        $sid = Fixtures::insert($db, 'services', ['name' => 'Manikúra']);
        self::assertSame(0, $r->countBookingsForService($sid));

        Fixtures::insert($db, 'bookings', ['service_id' => $sid]);
        self::assertSame(1, $r->countBookingsForService($sid));
    }

    /**
     * @dataProvider databases
     */
    public function testDeleteServicePivots(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new PriceListRepository($db);
        $sid = Fixtures::insert($db, 'services', ['name' => 'Manikúra']);
        $db->insert('service_worker', ['service_id' => $sid, 'worker_id' => 1]);
        $db->insert('service_addon', ['service_id' => $sid, 'addon_id' => 1]);

        $r->deleteServicePivots($sid);

        $tw = $db->table('service_worker');
        $ta = $db->table('service_addon');
        self::assertSame([], $db->select("SELECT * FROM $tw WHERE service_id = ?", [$sid]));
        self::assertSame([], $db->select("SELECT * FROM $ta WHERE service_id = ?", [$sid]));
    }

    /**
     * @dataProvider databases
     */
    public function testDeleteServiceAddonPivotsByAddon(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new PriceListRepository($db);
        $aid = Fixtures::insert($db, 'addons', ['name' => 'Parafín']);
        $db->insert('service_addon', ['service_id' => 1, 'addon_id' => $aid]);

        $r->deleteServiceAddonPivotsByAddon($aid);

        $t = $db->table('service_addon');
        self::assertSame([], $db->select("SELECT * FROM $t WHERE addon_id = ?", [$aid]));
    }
}
