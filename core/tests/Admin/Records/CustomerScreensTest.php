<?php

/**
 * - Test obrazoviek zákazníkov a štítkov: bunky, akcia História, export, štatistika a úpravy pri uložení a zmazaní.
 * - Bunky a správy sú rovnaké ako v Admin::cruds pluginu (overuje aj f-test f17-cruds).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Records;

use Prenota\Core\Admin\Crud\Engine;
use Prenota\Core\Admin\Records\CustomerScreens;
use Prenota\Core\Admin\Records\RecordExtras;
use Prenota\Core\Domain\Tags;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;

final class CustomerScreensTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testCustomers(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $c   = Fixtures::insert($db, 'customers', [
            'first_name' => 'Ján', 'last_name' => 'Malý & syn', 'email' => 'J@X.SK', 'blocked' => 1, 'marketing' => 1,
        ]);
        $c2  = Fixtures::insert($db, 'customers', ['first_name' => 'Eva', 'last_name' => '']);
        $tag = Fixtures::insert($db, 'tags', ['name' => 'VIP', 'color' => '#ff0000', 'alert' => 1, 'note' => 'n']);
        Fixtures::insert($db, 'customer_tag', ['customer_id' => $c, 'tag_id' => $tag]);
        foreach (
            [['completed', '2027-01-05 10:00:00', 20], ['no_show', '2027-02-01 10:00:00', 30],
            ['confirmed', '2027-04-01 10:00:00', 15], ['cancelled', '2027-05-01 09:00:00', 99]] as [$st, $at, $p]
        ) {
            Fixtures::insert($db, 'bookings', ['customer_id' => $c, 'status' => $st, 'start_at' => $at, 'price' => $p]);
        }
        $s   = $t->kernel->get(CustomerScreens::class)->customers();
        $e   = $t->kernel->get(Engine::class);
        $l   = $e->list($s, '', 1);
        self::assertSame([$c2, $c], array_column($l['rows'], 'id'), 'last_name ASC');
        self::assertSame([
            'Ján Malý &amp; syn <span class="rzv-badge rzv-badge--cancelled">blocked</span>', 'J@X.SK', '',
            '<span class="rzv-tag rzv-tag--alert" style="--tag:#ff0000" title="n">VIP</span> ',
            '4 <span class="rzv-badge rzv-badge--no_show">1× no-show</span>', '✓',
        ], $l['rows'][1]['cells']);
        self::assertSame(['Eva', '', '0', '—'], [
            $l['rows'][0]['cells'][0], $l['rows'][0]['cells'][3], $l['rows'][0]['cells'][4], $l['rows'][0]['cells'][5],
        ]);
        self::assertSame([[
            'label' => 'History',
            'href'  => 'https://firma.example/admin/?page=rzv-bookings&customer_id=' . $c . '&from=2000-01-01',
        ]], $l['rows'][1]['actions']);
        self::assertSame('', $l['header_html']);
        self::assertSame(
            'Manage the list of tags on <a href="admin.php?page=rzv-tags">Bookings → Customer tags</a>.',
            $s->fields[4]['help']
        );
        self::assertSame([$tag => 'VIP'], ($s->fields[4]['options'])());

        $form = $e->form($s, $c);
        self::assertSame(
            '<p><strong>Bookings:</strong> 4 · completed 1 · no-show 1 · cancelled 1 · revenue 35,00 € · last visit '
            . '5/1/2027 09:00</p>',
            $form['html']['stats']
        );
        self::assertStringContainsString('last visit —', $e->form($s, $c2)['html']['stats']);
        self::assertSame('', $e->form($s, 0)['html']['stats']);

        $id = $e->save($s, 0, ['first_name' => 'Nový', 'email' => 'Nový@X.sk', 'phone' => '0905 123 456']);
        $r  = (array) $t->kernel->repo(Tables::class)->row('customers', $id);
        self::assertSame(['+421905123456', '2027-03-10 14:00:00'], [$r['phone'], $r['created_at']]);
        $db->update('customers', ['created_at' => '2020-01-01 00:00:00'], ['id' => $id]);
        $e->save($s, $id, ['first_name' => 'Nový', 'phone' => '00421 905']);
        $r = (array) $t->kernel->repo(Tables::class)->row('customers', $id);
        self::assertSame(['+421905', '2020-01-01 00:00:00'], [$r['phone'], $r['created_at']]);

        $t->kernel->bind(RecordExtras::class, new class extends RecordExtras {
            public function customersExportUrl(): string
            {
                return 'https://firma.example/admin-post.php?action=rzv_export&what=customers';
            }
        });
        $s = $t->kernel->get(CustomerScreens::class)->customers();
        self::assertNotNull($s->headerHtml);
        self::assertSame(
            ' <a class="page-title-action" href="https://firma.example/admin-post.php?action=rzv_export&#038;'
            . 'what=customers">Export CSV</a>',
            ($s->headerHtml)()
        );
    }

    /**
     * @dataProvider databases
     */
    public function testTags(string $driver): void
    {
        $t    = $this->kernel($driver);
        $db   = $t->kernel->db();
        $tags = $t->kernel->get(Tags::class);
        $a    = Fixtures::insert($db, 'tags', ['name' => 'Alergia', 'alert' => 1, 'color' => '', 'note' => 'pozor']);
        $c1   = Fixtures::insert($db, 'customers', ['first_name' => 'A']);
        $c2   = Fixtures::insert($db, 'customers', ['first_name' => 'B']);
        Fixtures::insert($db, 'customer_tag', ['customer_id' => $c1, 'tag_id' => $a]);
        Fixtures::insert($db, 'customer_tag', ['customer_id' => $c2, 'tag_id' => $a]);
        $s = $t->kernel->get(CustomerScreens::class)->tags();
        $e = $t->kernel->get(Engine::class);
        self::assertSame([
            '<span class="rzv-tag rzv-tag--alert" style="--tag:#646970" title="pozor">Alergia</span> ', 'pozor', '✓',
            '2',
        ], $e->list($s, '', 1)['rows'][0]['cells']);
        self::assertSame([$a], array_keys($tags->all()));
        $id = $e->save($s, 0, ['name' => 'Nový', 'priority' => '3']);
        self::assertSame([$id, $a], array_keys($tags->all()), 'po uložení sa zoznam štítkov načíta znova');
        $e->delete($s, $a);
        self::assertSame([], $t->kernel->repo(Tables::class)->pivot('customer_tag', 'customer_id', $c1, 'tag_id'));
        self::assertSame([], $t->kernel->repo(Tables::class)->pivot('customer_tag', 'customer_id', $c2, 'tag_id'));
    }
}
