<?php

/**
 * - Test SQL kategórií a služieb (editor „Služby a kategórie“).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\CatalogRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class CatalogRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testCategoryCrud(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new CatalogRepository($db);

        $sql = 'SELECT name FROM ' . $db->table('categories') . ' WHERE id = ?';

        $a = Fixtures::insert($db, 'categories', ['name' => 'Vlasy']);
        $b = Fixtures::insert($db, 'categories', ['name' => 'Nechty']);
        self::assertEqualsCanonicalizing([$a, $b], $r->categoryIds());

        $c = $r->insertCategory(['name' => 'Masáže', 'priority' => 5]);
        self::assertEqualsCanonicalizing([$a, $b, $c], $r->categoryIds());
        self::assertSame('Masáže', $db->value($sql, [$c]));

        $r->updateCategory($c, ['name' => 'Wellness']);
        self::assertSame('Wellness', $db->value($sql, [$c]));

        $r->deleteCategory($c);
        self::assertEqualsCanonicalizing([$a, $b], $r->categoryIds());
    }

    /**
     * @dataProvider databases
     */
    public function testServiceCrud(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new CatalogRepository($db);

        $t = $db->table('services');

        $id = $r->insertService(['name' => 'Strihanie', 'price' => 10, 'active' => 1]);
        self::assertSame('Strihanie', $db->value("SELECT name FROM $t WHERE id = ?", [$id]));
        self::assertSame(10.0, (float) $db->value("SELECT price FROM $t WHERE id = ?", [$id]));

        $r->updateService($id, ['active' => 0]);
        self::assertSame('0', $db->value("SELECT active FROM $t WHERE id = ?", [$id]));

        $r->deleteService($id);
        self::assertNull($db->value("SELECT name FROM $t WHERE id = ?", [$id]));
    }

    /**
     * @dataProvider databases
     */
    public function testCountBookingsForService(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new CatalogRepository($db);
        $sid = Fixtures::insert($db, 'services', ['name' => 'Strihanie']);
        $oid = Fixtures::insert($db, 'services', ['name' => 'Farbenie']);
        self::assertSame(0, $r->countBookingsForService($sid));

        Fixtures::insert($db, 'bookings', ['service_id' => $sid]);
        Fixtures::insert($db, 'bookings', ['service_id' => $sid]);
        Fixtures::insert($db, 'bookings', ['service_id' => $oid]);
        self::assertSame(2, $r->countBookingsForService($sid));
        self::assertSame(1, $r->countBookingsForService($oid));
    }

    /**
     * @dataProvider databases
     */
    public function testDeleteServicePivots(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new CatalogRepository($db);
        $sid = Fixtures::insert($db, 'services', ['name' => 'Strihanie']);
        $db->insert('service_worker', ['service_id' => $sid, 'worker_id' => 1]);
        $db->insert('service_addon', ['service_id' => $sid, 'addon_id' => 1]);
        $db->insert('service_resource', ['service_id' => $sid, 'resource_id' => 1]);
        $db->insert('service_field', ['service_id' => $sid, 'field_id' => 1]);

        $r->deleteServicePivots($sid);

        foreach (['service_worker', 'service_addon', 'service_resource', 'service_field'] as $table) {
            self::assertSame(
                [],
                $db->select('SELECT * FROM ' . $db->table($table) . ' WHERE service_id = ?', [$sid]),
                $table
            );
        }
    }
}
