<?php

/**
 * - Test SQL importu a exportu katalógu: export riadkov, mená stĺpcov, REPLACE INTO, zmena skill_mode.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\CatalogAdminRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class CatalogAdminRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testExportRows(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new CatalogAdminRepository($db);
        Fixtures::insert($db, 'categories', ['name' => 'Masáže']);
        Fixtures::insert($db, 'categories', ['name' => 'Kozmetika']);

        self::assertSame(['Masáže', 'Kozmetika'], array_column($r->exportRows('categories'), 'name'));
    }

    /**
     * @dataProvider databases
     */
    public function testColumns(string $driver): void
    {
        $db   = $this->connect($driver);
        $r    = new CatalogAdminRepository($db);
        $cols = $r->columns('categories');
        self::assertContains('id', $cols);
        self::assertContains('name', $cols);
        self::assertContains('parent_id', $cols);
    }

    /**
     * @dataProvider databases
     */
    public function testReplaceRowInsertsAndOverwrites(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new CatalogAdminRepository($db);

        $r->replaceRow('categories', ['id' => 5, 'name' => 'Pôvodný názov', 'priority' => 0, 'visible' => 1]);
        self::assertSame(['Pôvodný názov'], array_column($r->exportRows('categories'), 'name'));

        $r->replaceRow('categories', ['id' => 5, 'name' => 'Nový názov', 'priority' => 0, 'visible' => 1]);
        $rows = $r->exportRows('categories');
        self::assertCount(1, $rows, 'REPLACE INTO prepíše riadok s rovnakým ID');
        self::assertSame('Nový názov', $rows[0]['name']);
    }

    /**
     * @dataProvider databases
     */
    public function testSetWorkerSkillMode(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new CatalogAdminRepository($db);
        $id = Fixtures::insert($db, 'workers', ['name' => 'Eva', 'skill_mode' => 'manual']);

        $r->setWorkerSkillMode($id, 'auto');
        $row = $db->row('SELECT * FROM ' . $db->table('workers') . ' WHERE id = ?', [$id]);
        self::assertSame('auto', $row['skill_mode'] ?? null);
    }
}
