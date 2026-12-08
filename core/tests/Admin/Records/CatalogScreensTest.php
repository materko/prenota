<?php

/**
 * - Test obrazoviek služieb, prenájmov, kategórií, doplnkov, miestností a otázok formulára.
 * - Bunky, správy a úpravy pred uložením sú rovnaké ako v Admin::cruds pluginu (overuje aj f-test f17-cruds).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Records;

use Prenota\Core\Admin\Crud\Engine;
use Prenota\Core\Admin\Crud\Screen;
use Prenota\Core\Admin\Records\CatalogScreens;
use Prenota\Core\DomainError;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class CatalogScreensTest extends DomainTestCase
{
    /**
     * Riadky zoznamu obrazovky: id => bunky.
     *
     * @return array<int,list<string>>
     */
    private static function cells(TestKernel $t, Screen $s): array
    {
        $out = [];
        foreach ($t->kernel->get(Engine::class)->list($s, '', 1)['rows'] as $r) {
            $out[$r['id']] = $r['cells'];
        }
        return $out;
    }

    /**
     * Riadok tabuľky.
     *
     * @return array<string,mixed>
     */
    private static function row(TestKernel $t, string $table, int $id): array
    {
        return (array) $t->kernel->repo(Tables::class)->row($table, $id);
    }

    public function testScreens(): void
    {
        $c = (new TestKernel())->kernel->get(CatalogScreens::class);
        $s = $c->services();
        self::assertSame(['rzv-services', 'services', 'Services', "kind = 'service'", ['name']], [
            $s->slug, $s->table, $s->title, $s->where, $s->search,
        ]);
        self::assertSame(
            ['cennik_info', 'name', 'category_id', 'description', 'duration', 'buffer_before', 'buffer_after', 'price',
                'price_from', 'deposit', 'capacity', 'workers', 'addons', 'resources', 'fields', 'auto_confirm',
                'color', 'priority', 'visible', 'active'],
            array_column($s->fields, 'key')
        );
        self::assertStringStartsWith(
            'Quick entry and ordering: <a href="admin.php?page=rzv-catalog">Services & categories</a>.',
            $s->intro
        );
        $r = $c->rentals();
        self::assertSame(['rzv-rentals', 'services', "kind = 'rental'"], [$r->slug, $r->table, $r->where]);
        self::assertSame(['Name', 'Duration', 'Price', 'Items', 'Auto-confirm', 'Active'], array_map(
            fn ($col): string => is_array($col) ? $col[0] : $col,
            array_values($r->columns)
        ));
        self::assertSame(['rzv-categories', 'categories', []], [
            $c->categories()->slug, $c->categories()->table, $c->categories()->search,
        ]);
        self::assertSame(['rzv-addons', 'addons'], [$c->addons()->slug, $c->addons()->table]);
        self::assertSame(['rzv-resources', 'resources', 'name ASC'], [
            $c->resources()->slug, $c->resources()->table, $c->resources()->order,
        ]);
        $f = $c->fields();
        self::assertSame(['rzv-fields', 'fields', 'priority DESC, id ASC'], [$f->slug, $f->table, $f->order]);
        self::assertSame(
            'Optional, for choice / radio / yes-no types. Enter exactly one of the options (e.g. <code>No</code>). '
            . 'A different answer stops the online booking.',
            $f->fields[5]['help']
        );
    }

    /**
     * @dataProvider databases
     */
    public function testServices(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $cat = Fixtures::insert($db, 'categories', ['name' => 'Vlasy & co']);
        $w1  = Fixtures::insert($db, 'workers', ['name' => 'Zuza', 'skill_mode' => 'manual']);
        $w2  = Fixtures::insert($db, 'workers', ['name' => 'Anna', 'skill_mode' => 'manual']);
        $s1  = Fixtures::insert($db, 'services', [
            'name' => 'Strih', 'category_id' => $cat, 'duration' => 30, 'price' => 12.5, 'price_from' => 1,
            'capacity' => 1, 'auto_confirm' => 1, 'cennik_id' => 3, 'priority' => 2,
        ]);
        $s2  = Fixtures::insert($db, 'services', ['name' => 'Bez <času>', 'category_id' => 99, 'duration' => 0]);
        Fixtures::insert($db, 'services', ['name' => 'Bicykel', 'kind' => 'rental']);
        Fixtures::insert($db, 'service_worker', ['service_id' => $s1, 'worker_id' => $w1]);
        Fixtures::insert($db, 'service_worker', ['service_id' => $s1, 'worker_id' => $w2]);
        $s     = $t->kernel->get(CatalogScreens::class)->services();
        $cells = self::cells($t, $s);
        self::assertSame([$s1, $s2], array_keys($cells));
        self::assertSame([
            'Strih <span class="rzv-src" title="Linked to price list, row 3">price list</span>', 'Vlasy &amp; co',
            '30 min', 'from 12,50 €', '1', 'Anna, Zuza', '✓', '✓',
        ], $cells[$s1]);
        self::assertSame([
            'Bez &lt;času&gt;', '—', '<span style="color:#b32d2e">missing</span>', '0,00 €', '1',
            '<span style="color:#b32d2e">none – cannot be booked</span>', '✓', '✓',
        ], $cells[$s2]);

        $e  = $t->kernel->get(Engine::class);
        $id = $e->save($s, 0, ['name' => 'Nová', 'price' => '12,345', 'workers' => [(string) $w1]]);
        $r  = self::row($t, 'services', $id);
        self::assertSame(['service', 0, 12.35, null], [$r['kind'], (int) $r['duration'], (float) $r['price'],
            $r['category_id']]);
        $tables = $t->kernel->repo(Tables::class);
        self::assertSame([$w1], $tables->pivot('service_worker', 'service_id', $id, 'worker_id'));
        $rental = (int) $db->value("SELECT id FROM {$db->table('services')} WHERE kind = 'rental'");
        $e->save($s, $rental, ['name' => 'Cez služby']);
        self::assertSame('service', self::row($t, 'services', $rental)['kind'], 'úprava ignoruje where obrazovky');
    }

    /**
     * @dataProvider databases
     */
    public function testRentals(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $res = Fixtures::insert($db, 'resources', ['name' => 'Bicykel']);
        $r2  = Fixtures::insert($db, 'resources', ['name' => 'Auto']);
        $id  = Fixtures::insert($db, 'services', [
            'name' => 'Požičanie', 'kind' => 'rental', 'duration' => 60, 'buffer_before' => 10, 'buffer_after' => 5,
            'price' => 9,
        ]);
        $bare = Fixtures::insert($db, 'services', ['name' => 'Holé', 'kind' => 'rental', 'duration' => 30]);
        Fixtures::insert($db, 'service_resource', ['service_id' => $id, 'resource_id' => $res]);
        Fixtures::insert($db, 'service_resource', ['service_id' => $id, 'resource_id' => $r2]);
        $s     = $t->kernel->get(CatalogScreens::class)->rentals();
        $cells = self::cells($t, $s);
        self::assertSame(['Požičanie', '10 + 60 + 5 min', '9,00 €', 'Auto, Bicykel', '✓', '✓'], $cells[$id]);
        self::assertSame(['30 min', '<span style="color:#b32d2e">none – cannot be booked</span>'], [
            $cells[$bare][1], $cells[$bare][3],
        ]);
        $e = $t->kernel->get(Engine::class);
        foreach ([[], ['resources' => ['0', '']]] as $in) {
            try {
                $e->save($s, 0, ['name' => 'x'] + $in);
                self::fail('čaká sa chyba');
            } catch (DomainError $err) {
                self::assertSame(
                    ['rzv_input', 400, 'Select at least one rental item (add it first in Rooms, equipment and items).'],
                    [$err->errorCode(), $err->status(), $err->getMessage()]
                );
            }
        }
        $new = $e->save($s, 0, ['name' => 'x', 'capacity' => '5', 'resources' => [(string) $res]]);
        $row = self::row($t, 'services', $new);
        self::assertSame(['rental', 1], [$row['kind'], (int) $row['capacity']]);
    }

    /**
     * @dataProvider databases
     */
    public function testCategoriesAddonsResourcesFields(string $driver): void
    {
        $t    = $this->kernel($driver);
        $db   = $t->kernel->db();
        $c    = $t->kernel->get(CatalogScreens::class);
        $e    = $t->kernel->get(Engine::class);
        $top  = Fixtures::insert($db, 'categories', ['name' => 'Hlavná', 'priority' => 5, 'cennik_ref' => 'x']);
        $sub  = Fixtures::insert($db, 'categories', ['name' => 'Pod', 'parent_id' => $top]);
        $lost = Fixtures::insert($db, 'categories', ['name' => 'Stratená', 'parent_id' => 999]);
        $svc  = Fixtures::insert($db, 'services', ['name' => 'Strih', 'category_id' => $top]);
        Fixtures::insert($db, 'services', ['name' => 'Bicykel', 'kind' => 'rental', 'category_id' => $top]);
        $cells = self::cells($t, $c->categories());
        self::assertSame([
            'Hlavná <span class="rzv-src" title="Linked to the price list">price list</span>', '—', '5', '✓',
            'Strih, Bicykel',
        ], $cells[$top]);
        self::assertSame(['— Pod', 'Hlavná'], [$cells[$sub][0], $cells[$sub][1]]);
        self::assertSame('?', $cells[$lost][1]);
        self::assertSame([$top => 'Hlavná'], ($c->categories()->fields[1]['options'])());
        $e->save($c->categories(), $sub, ['name' => 'Pod', 'parent_id' => (string) $sub]);
        self::assertNull(self::row($t, 'categories', $sub)['parent_id'], 'vlastný rodič');
        $e->save($c->categories(), $sub, ['name' => 'Pod', 'parent_id' => '777']);
        self::assertSame(777, (int) self::row($t, 'categories', $sub)['parent_id'], 'neexistujúci rodič ostane');

        $a1 = Fixtures::insert($db, 'addons', ['name' => 'Masť', 'duration' => 5, 'price' => 2, 'applies' => 'all']);
        $a2 = Fixtures::insert($db, 'addons', ['name' => 'Nikde', 'applies' => 'selected']);
        $a3 = Fixtures::insert($db, 'addons', ['name' => 'Vybrané', 'applies' => 'selected', 'active' => 0]);
        $a4 = Fixtures::insert($db, 'addons', ['name' => 'Iné', 'applies' => 'iné']);
        Fixtures::insert($db, 'service_addon', ['service_id' => $svc, 'addon_id' => $a3]);
        $cells = self::cells($t, $c->addons());
        self::assertSame(['Masť', '+5 min', '2,00 €', 'For everything (services and rentals)', '✓'], $cells[$a1]);
        self::assertSame(['— nowhere —', 'Strih', 'iné'], [$cells[$a2][3], $cells[$a3][3], $cells[$a4][3]]);
        self::assertSame('—', $cells[$a3][4]);

        $res = Fixtures::insert($db, 'resources', ['name' => 'Laser', 'quantity' => 2]);
        Fixtures::insert($db, 'service_resource', ['service_id' => $svc, 'resource_id' => $res]);
        self::assertSame(['Laser', '2', 'Strih', '✓'], self::cells($t, $c->resources())[$res]);

        $f  = $c->fields();
        $f1 = Fixtures::insert($db, 'fields', ['label' => 'Tehotná?', 'type' => 'yesno', 'expect' => 'Nie']);
        $f2 = Fixtures::insert($db, 'fields', ['label' => 'Súhlas', 'type' => 'confirm', 'applies' => 'rental']);
        $f3 = Fixtures::insert($db, 'fields', ['label' => 'Iné', 'type' => 'zzz', 'applies' => 'zzz', 'required' => 1]);
        $cells = self::cells($t, $f);
        self::assertSame(
            ['Tehotná?', 'Yes / No <span class="rzv-src rzv-src--verify">verification</span>', '—',
                'For everything (services and rentals)', '✓'],
            $cells[$f1]
        );
        self::assertSame(['✓', 'For all rentals'], [$cells[$f2][2], $cells[$f2][3]]);
        self::assertSame(['zzz', '✓', 'zzz'], [$cells[$f3][1], $cells[$f3][2], $cells[$f3][3]]);
        $id = $e->save($f, 0, ['label' => 'a', 'applies' => 'selected']);
        self::assertSame(0, (int) self::row($t, 'fields', $id)['all_services']);
        $e->save($f, $id, ['label' => 'a', 'applies' => 'rental']);
        self::assertSame(1, (int) self::row($t, 'fields', $id)['all_services']);
    }
}
