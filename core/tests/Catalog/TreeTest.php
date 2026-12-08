<?php

/**
 * - Test stromu katalógu: tvar get(), uloženie stromu, revízia a chyby vstupu.
 * - Podtrieda CatalogExtras overí napojenie na cenník (zamknuté polia, spätný zápis, vynechané riadky).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Catalog;

use Prenota\Core\Catalog\CatalogExtras;
use Prenota\Core\Catalog\Tree;
use Prenota\Core\DomainError;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class TreeTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testGetNestsCategoriesSortsAndCollectsOrphans(string $driver): void
    {
        $t  = $this->kernel($driver, ['currency' => 'EUR']);
        $db = $t->kernel->db();

        $hair  = Fixtures::insert($db, 'categories', ['name' => 'Hair', 'priority' => 5, 'cennik_ref' => 'g1']);
        $nails = Fixtures::insert($db, 'categories', ['name' => 'Nails', 'priority' => 5]);
        $top   = Fixtures::insert($db, 'categories', ['name' => 'Zeta', 'priority' => 9, 'visible' => 0]);
        $child = Fixtures::insert($db, 'categories', ['name' => 'Cut', 'parent_id' => $hair]);
        $lost  = Fixtures::insert($db, 'categories', ['name' => 'Lost', 'parent_id' => 999]);

        $a = Fixtures::insert($db, 'services', ['name' => 'Same', 'category_id' => $hair, 'priority' => 1]);
        $b = Fixtures::insert($db, 'services', ['name' => 'Same', 'category_id' => $hair, 'priority' => 1]);
        $c = Fixtures::insert($db, 'services', ['name' => 'Alpha', 'category_id' => $hair, 'priority' => 1]);
        $d = Fixtures::insert($db, 'services', ['name' => 'First', 'category_id' => $hair, 'priority' => 7]);
        $e = Fixtures::insert($db, 'services', [
            'name' => 'Short', 'category_id' => $child, 'duration' => 30, 'buffer_after' => 10,
            'price' => '12.50', 'price_from' => 1, 'price_text' => 'od 12', 'cennik_id' => 4, 'kind' => 'rental',
        ]);
        $f = Fixtures::insert($db, 'services', ['name' => 'Free']);
        $g = Fixtures::insert($db, 'services', ['name' => 'Gone', 'category_id' => 999]);
        $w = Fixtures::insert($db, 'workers', ['name' => 'Jana']);
        $db->insert('service_worker', ['service_id' => $e, 'worker_id' => $w]);

        $tree = $t->kernel->get(Tree::class)->get();

        self::assertSame(
            ['rev', 'categories', 'uncategorized', 'cennik', 'counts', 'currency'],
            array_keys($tree)
        );
        self::assertSame(1, $tree['rev']);
        self::assertSame('EUR', $tree['currency']);
        self::assertSame(['enabled' => false, 'two_way' => false, 'url' => '', 'settings' => ''], $tree['cennik']);
        self::assertSame(['error' => 0, 'warn' => 0, 'info' => 0], $tree['counts']);

        $names = array_column($tree['categories'], 'name');
        self::assertSame(['Zeta', 'Hair', 'Nails', 'Lost'], $names, 'priority DESC, name ASC; neznámy rodič = hore');
        self::assertSame(
            ['id' => $top, 'name' => 'Zeta', 'visible' => 0, 'cennik_ref' => '', 'services' => [], 'children' => []],
            $tree['categories'][0]
        );
        $h = $tree['categories'][1];
        self::assertSame($hair, $h['id']);
        self::assertSame('g1', $h['cennik_ref']);
        self::assertSame([$d, $c, $a, $b], array_column($h['services'], 'id'), 'priority DESC, name ASC, id ASC');
        self::assertCount(1, $h['children']);
        self::assertSame($child, $h['children'][0]['id']);
        self::assertArrayNotHasKey('children', $h['children'][0]);
        self::assertSame([
            'id'         => $e,
            'name'       => 'Short',
            'duration'   => 30,
            'buffer'     => 10,
            'price'      => 12.5,
            'price_from' => 1,
            'price_text' => 'od 12',
            'active'     => 1,
            'visible'    => 1,
            'kind'       => 'rental',
            'cennik_id'  => 4,
            'workers'    => 1,
            'issues'     => [],
        ], $h['children'][0]['services'][0]);
        self::assertSame($nails, $tree['categories'][2]['id']);
        self::assertSame($lost, $tree['categories'][3]['id']);
        self::assertSame([$f, $g], array_column($tree['uncategorized'], 'id'), 'bez kategórie a s neznámou');
    }

    /**
     * @dataProvider databases
     */
    public function testSaveInsertsUpdatesDeletesAndDeactivatesWithBookings(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();

        $cat    = Fixtures::insert($db, 'categories', ['name' => 'Hair']);
        $drop   = Fixtures::insert($db, 'categories', ['name' => 'Drop']);
        $keep   = Fixtures::insert($db, 'services', ['name' => 'Cut', 'category_id' => $cat, 'buffer_after' => 5]);
        $gone   = Fixtures::insert($db, 'services', ['name' => 'Gone', 'category_id' => $cat]);
        $booked = Fixtures::insert($db, 'services', ['name' => 'Booked', 'category_id' => $drop]);
        $w      = Fixtures::insert($db, 'workers', ['name' => 'Jana']);
        $db->insert('service_worker', ['service_id' => $gone, 'worker_id' => $w]);
        $cust = Fixtures::insert($db, 'customers', ['first_name' => 'Eva']);
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $cust, 'service_id' => $booked, 'worker_id' => $w,
            'start_at'    => '2027-03-15 10:00:00', 'end_at' => '2027-03-15 11:00:00', 'status' => 'confirmed',
        ]);

        $out = $t->kernel->get(Tree::class)->save([
            'rev'           => 1,
            'categories'    => [
                [
                    'id'       => $cat,
                    'name'     => ' <b>Hair</b> salon ',
                    'visible'  => 0,
                    'services' => [
                        ['id' => 0, 'name' => '', 'duration' => 10],
                        ['id' => $keep, 'name' => 'Cut long', 'duration' => 2000, 'price' => '9,999', 'active' => 1],
                        ['id' => 0, 'name' => 'New', 'duration' => 45, 'buffer' => 900, 'price' => -3],
                    ],
                    'children' => [['id' => 0, 'name' => '', 'services' => [['name' => 'Kid', 'active' => 1]]]],
                ],
                ['id' => 0, 'name' => ''],
            ],
            'uncategorized' => [['id' => 0, 'name' => 'Loose', 'active' => 1]],
        ]);

        self::assertSame(2, $out['rev']);
        self::assertSame(['"Booked" was not deleted, only deactivated (has bookings).'], $out['notes']);
        self::assertSame(['Hair salon', 'New category'], array_column($out['categories'], 'name'));
        $h = $out['categories'][0];
        self::assertSame($cat, $h['id']);
        self::assertSame(0, $h['visible']);
        self::assertSame(['Cut long', 'New'], array_column($h['services'], 'name'));
        self::assertSame(['id' => $keep, 'duration' => 1440, 'price' => 10.0, 'active' => 1, 'buffer' => 5], [
            'id'       => $h['services'][0]['id'],
            'duration' => $h['services'][0]['duration'],
            'price'    => $h['services'][0]['price'],
            'active'   => $h['services'][0]['active'],
            'buffer'   => $h['services'][0]['buffer'],
        ]);
        $new = $h['services'][1];
        self::assertSame([45, 720, 0.0, 0, 1], [
            $new['duration'], $new['buffer'], $new['price'], $new['active'], $new['visible'],
        ]);
        self::assertSame('New subcategory', $h['children'][0]['name']);
        self::assertSame(['Kid'], array_column($h['children'][0]['services'], 'name'));
        self::assertSame(['Loose', 'Booked'], array_column($out['uncategorized'], 'name'));
        self::assertSame(0, $out['uncategorized'][1]['active'], 'služba s rezerváciou sa len deaktivuje');

        $tables = $t->kernel->repo(Tables::class);
        self::assertSame([], $tables->all('services', 'id = ' . $gone), 'služba bez rezervácií sa zmaže');
        self::assertSame([], $tables->pivot('service_worker', 'service_id', $gone, 'worker_id'));
        self::assertSame([], $tables->all('categories', 'id = ' . $drop), 'chýbajúca kategória sa zmaže');
        $row = $tables->all('services', 'id = ' . $booked)[0];
        self::assertNull($row['category_id'], 'kategória služby bola zmazaná');
        self::assertSame(999, (int) $tables->all('services', 'id = ' . $keep)[0]['priority'], 'priorita podľa poradia');
    }

    /**
     * @dataProvider databases
     */
    public function testSaveRejectsInvalidDataAndStaleRevision(string $driver): void
    {
        $t    = $this->kernel($driver);
        $tree = $t->kernel->get(Tree::class);
        foreach ([[], ['rev' => 1, 'categories' => 'x']] as $bad) {
            try {
                $tree->save($bad);
                self::fail('neplatné údaje musia zlyhať');
            } catch (DomainError $e) {
                self::assertSame(
                    ['rzv_input', 'Invalid data.', 400],
                    [$e->errorCode(), $e->getMessage(), $e->status()]
                );
            }
        }
        $tree->bump();
        try {
            $tree->save(['rev' => 1, 'categories' => []]);
            self::fail('zastaraná revízia musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_conflict', $e->errorCode());
            self::assertSame(409, $e->status());
            self::assertStringStartsWith('Services were changed in the meantime', $e->getMessage());
            self::assertStringEndsWith('Reload the page - your changes were not saved.', $e->getMessage());
        }
        self::assertSame(2, $tree->get()['rev'], 'revízia sa pri chybe nemení');
    }

    public function testBumpIncrementsStoredRevision(): void
    {
        $k    = (new TestKernel())->kernel;
        $tree = $k->get(Tree::class);
        $tree->bump();
        $tree->bump();
        self::assertSame(3, $k->options()->get('rzv_tree_rev'));
    }

    /**
     * @dataProvider databases
     */
    public function testPriceListLocksLinkedFieldsUnlessTwoWay(string $driver): void
    {
        foreach ([false, true] as $twoWay) {
            $t      = $this->kernel($driver);
            $db     = $t->kernel->db();
            $extras = new RecordingExtras(true, $twoWay);
            $t->kernel->bind(CatalogExtras::class, $extras);

            $linked = Fixtures::insert($db, 'services', [
                'name' => 'Linked', 'cennik_id' => 7, 'duration' => 30, 'price' => 10,
            ]);
            $same   = Fixtures::insert($db, 'services', [
                'name' => 'Same', 'cennik_id' => 8, 'duration' => 30, 'price' => 10,
            ]);
            $own    = Fixtures::insert($db, 'services', ['name' => 'Own']);
            $extras->issues = [$own => [['level' => 'warn', 'msg' => 'No price']]];
            $out    = $t->kernel->get(Tree::class)->save([
                'rev'           => 1,
                'categories'    => [],
                'uncategorized' => [
                    ['id' => $linked, 'name' => 'Renamed', 'duration' => 45, 'price' => 12, 'buffer' => 15],
                    ['id' => $same, 'name' => 'Same', 'duration' => 30, 'price' => '10.001'],
                    ['id' => $own, 'name' => 'Own new', 'duration' => 20],
                ],
            ]);

            $svc = array_column($out['uncategorized'], null, 'id');
            self::assertSame($twoWay ? 'Renamed' : 'Linked', $svc[$linked]['name']);
            self::assertSame($twoWay ? 45 : 30, $svc[$linked]['duration']);
            self::assertSame(15, $svc[$linked]['buffer'], 'rezerva po službe sa mení vždy');
            self::assertSame('Own new', $svc[$own]['name']);
            self::assertSame($twoWay ? [[['services', $linked]]] : [[]], $extras->pushed);
            self::assertSame(
                $twoWay ? ['Changes to 1 rows were written to the price list.'] : [],
                $out['notes']
            );
            self::assertSame(
                ['enabled' => true, 'two_way' => $twoWay, 'url' => 'u', 'settings' => 's'],
                $out['cennik']
            );
            self::assertSame(['error' => 1, 'warn' => 2, 'info' => 3], $out['counts']);
            self::assertSame([['level' => 'warn', 'msg' => 'No price']], $svc[$own]['issues']);
            self::assertSame([], $extras->skipped);
        }
    }

    /**
     * @dataProvider databases
     */
    public function testRemovedLinkedServiceIsSkippedOrDeactivated(string $driver): void
    {
        foreach ([true, false] as $enabled) {
            $t      = $this->kernel($driver);
            $db     = $t->kernel->db();
            $extras = new RecordingExtras($enabled, false);
            $t->kernel->bind(CatalogExtras::class, $extras);

            $linked = Fixtures::insert($db, 'services', ['name' => 'Linked', 'cennik_id' => 7]);
            Fixtures::insert($db, 'services', ['name' => 'Plain']);
            $out = $t->kernel->get(Tree::class)->save(['rev' => 1, 'categories' => []]);

            $rows = $t->kernel->repo(Tables::class)->all('services', 'id = ' . $linked);
            if ($enabled) {
                self::assertSame([[7]], $extras->skipped);
                self::assertSame([], $rows, 'bez rezervácií sa zmaže a riadok cenníka sa vynechá');
                self::assertSame([
                    '"Linked" is no longer synced from the price list (it stays in the price list).'
                    . ' You can restore it in Price List Link.',
                ], $out['notes']);
            } else {
                self::assertSame([], $extras->skipped);
                self::assertSame(0, (int) $rows[0]['active']);
                self::assertSame(
                    ['"Linked" was not deleted, only deactivated (is from the price list).'],
                    $out['notes']
                );
            }
            self::assertSame($enabled ? [] : [$linked], array_column($out['uncategorized'], 'id'));
        }
    }
}
