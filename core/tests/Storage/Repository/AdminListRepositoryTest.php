<?php

/**
 * - Test generického CRUD admin obrazoviek: zoznam, hľadanie, stránkovanie, uloženie, zmazanie.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\AdminListRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class AdminListRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testSaveUpdateAndDelete(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new AdminListRepository($db);

        $byId = fn (int $i): array => $r->rows('services', 'id = ?', [$i], 'id ASC', [], '', 10, 0);

        $id  = $r->save('services', ['name' => 'Masáž'], 0);
        $row = $byId($id)[0];
        self::assertSame('Masáž', $row['name']);

        $backId = $r->save('services', ['name' => 'Masáž chrbta'], $id);
        self::assertSame($id, $backId, 'update vráti pôvodné ID');
        $row = $byId($id)[0];
        self::assertSame('Masáž chrbta', $row['name']);

        $r->delete('services', ['id' => $id]);
        self::assertSame([], $byId($id));
    }

    /**
     * Zoznam obrazovky CRUD triedi mená s diakritikou na oboch databázach rovnako (aj so stránkovaním).
     *
     * @dataProvider databases
     */
    public function testRowsSortNamesLikeMysql(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new AdminListRepository($db);
        foreach (['Žehlenie', 'Strih', 'Šampón', 'Čistenie pleti', 'chémia', 'Depilácia', 'Ceruzka'] as $n) {
            Fixtures::insert($db, 'services', ['name' => $n]);
        }
        $all = array_column($r->rows('services', '1=1', [], 'priority DESC, name ASC', [], '', 10, 0), 'name');
        self::assertSame(['Ceruzka', 'chémia', 'Čistenie pleti', 'Depilácia', 'Šampón', 'Strih', 'Žehlenie'], $all);
        $page = array_column($r->rows('services', '1=1', [], 'priority DESC, name ASC', [], '', 3, 3), 'name');
        self::assertSame(['Depilácia', 'Šampón', 'Strih'], $page);
    }

    /**
     * @dataProvider databases
     */
    public function testSearchAcrossColumnsWithEscape(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new AdminListRepository($db);
        Fixtures::insert($db, 'services', ['name' => 'Manikúra']);
        Fixtures::insert($db, 'services', ['name' => 'Pedikúra']);
        Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        Fixtures::insert($db, 'services', ['name' => '50% zľava']);

        $rows = $r->rows('services', '1=1', [], 'name ASC', ['name'], 'kúra', 10, 0);
        self::assertSame(['Manikúra', 'Pedikúra'], array_column($rows, 'name'));
        self::assertSame(2, $r->count('services', '1=1', [], ['name'], 'kúra'));

        // Znak „%“ v hľadanom texte je doslovný, nie zástupný (Sql::like + likeEscape).
        $percent = $r->rows('services', '1=1', [], 'name ASC', ['name'], '50%', 10, 0);
        self::assertSame(['50% zľava'], array_column($percent, 'name'));

        self::assertSame(1, $r->count('services', "name = 'Masáž'", [], [], ''), 'bez hľadania sa použije len $where');
    }

    /**
     * @dataProvider databases
     */
    public function testPagination(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new AdminListRepository($db);
        foreach (range(1, 3) as $n) {
            Fixtures::insert($db, 'services', ['name' => "S$n"]);
        }

        $page1 = $r->rows('services', '1=1', [], 'name ASC', [], '', 2, 0);
        $page2 = $r->rows('services', '1=1', [], 'name ASC', [], '', 2, 2);
        self::assertSame(['S1', 'S2'], array_column($page1, 'name'));
        self::assertSame(['S3'], array_column($page2, 'name'));
    }
}
