<?php

/**
 * - Test spoločných častí obrazoviek číselníkov: voľby, mená z väzieb, bunky, cenník a strom pravidiel pracovníka.
 * - Test overuje aj predvolené hodnoty RecordExtras (bez vrstvy WordPressu).
 * - Očakávané HTML je rovnaké ako HTML funkcií Catalog::source_badge, linked_notice a skills_tree pluginu.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Records;

use Prenota\Core\Admin\Records\RecordExtras;
use Prenota\Core\Admin\Records\Support;
use Prenota\Core\Catalog\CatalogExtras;
use Prenota\Core\Domain\Skills;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class SupportTest extends DomainTestCase
{
    /** @var list<array{0:string,1:int}> */
    private array $pushed = [];

    /**
     * Cenník zapnutý (jednosmerne alebo obojsmerne) a zápis do neho do $this->pushed.
     */
    private function priceList(TestKernel $t, bool $twoWay): void
    {
        $self = $this;
        $t->kernel->bind(CatalogExtras::class, new class ($self, $twoWay) extends CatalogExtras {
            public function __construct(private SupportTest $test, private bool $twoWay)
            {
            }

            public function priceList(): array
            {
                return ['enabled' => true, 'two_way' => $this->twoWay, 'url' => '', 'settings' => ''];
            }

            public function push(array $refs): int
            {
                $this->test->pushedRefs($refs);
                return count($refs);
            }
        });
    }

    /**
     * Zapíše dvojice odoslané do cenníka.
     *
     * @param list<array{0:string,1:int}> $refs
     */
    public function pushedRefs(array $refs): void
    {
        $this->pushed = array_merge($this->pushed, $refs);
    }

    public function testDefaultsAndStatics(): void
    {
        $x = new RecordExtras();
        self::assertSame([[], '', false, ''], [$x->users(), $x->unlinkUrl('services', 1), $x->priceListDuration(1),
            $x->customersExportUrl()]);
        self::assertSame('B, A', Support::names([2 => 'B', 1 => 'A', 3 => 'C'], [1, 2, 9]));
        self::assertSame('', Support::names([1 => 'A'], []));
        $yes = Support::yes('active');
        self::assertSame(['✓', '—', '—'], [$yes(['active' => '1']), $yes(['active' => '0']), $yes([])]);
        self::assertSame(['5', '', '1', ''], [Support::s(5), Support::s(null), Support::s(true), Support::s([1])]);
        self::assertSame([12, 0, 3, 0], [Support::i('12abc'), Support::i(null), Support::i(3.9), Support::i([5])]);
        self::assertSame('', Support::sourceBadge(['cennik_id' => null]));
        self::assertSame(
            ' <span class="rzv-src" title="Linked to price list, row 7">price list</span>',
            Support::sourceBadge(['cennik_id' => '7'])
        );
    }

    /**
     * @dataProvider databases
     */
    public function testOptsAndCategories(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $sup = $t->kernel->get(Support::class);
        $b   = Fixtures::insert($db, 'categories', ['name' => 'B', 'priority' => 5]);
        $a   = Fixtures::insert($db, 'categories', ['name' => 'A']);
        $a2  = Fixtures::insert($db, 'categories', ['name' => 'A']);
        $sub = Fixtures::insert($db, 'categories', ['name' => 'Pod & B', 'parent_id' => $b]);
        $lost = Fixtures::insert($db, 'categories', ['name' => 'Stratená', 'parent_id' => 999]);
        self::assertSame(
            [$a => 'A', $a2 => 'A', $b => 'B', $sub => 'Pod & B', $lost => 'Stratená'],
            $sup->opts('categories')
        );
        self::assertSame([$b => 'B'], $sup->opts('categories', 'name', 'priority > 0'));
        self::assertSame([$b, $sub, $a, $a2, $lost], array_keys($sup->categoryOptions()));
        self::assertSame('— Pod & B', $sup->categoryOptions()[$sub]);
        self::assertSame('Stratená', $sup->categoryOptions()[$lost], 'neznámy rodič ide na koniec bez odsadenia');
        self::assertSame('5,00 €', ($sup->money('price'))(['price' => '5']));
        $svc = Fixtures::insert($db, 'services', ['name' => 'S']);
        $w   = Fixtures::insert($db, 'workers', ['name' => 'W']);
        Fixtures::insert($db, 'service_worker', ['service_id' => $svc, 'worker_id' => $w]);
        self::assertSame([$w], $sup->pivot('service_worker', 'service_id', $svc, 'worker_id'));
    }

    /**
     * @dataProvider databases
     */
    public function testGuardLinkedNoticeAndSaved(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $sup = $t->kernel->get(Support::class);
        $id  = Fixtures::insert($db, 'services', [
            'name' => 'Orig', 'price' => 10, 'price_from' => 1, 'duration' => 30, 'cennik_id' => 4,
            'price_text' => 'od <10>',
        ]);
        $own  = Fixtures::insert($db, 'services', ['name' => 'Vlastná']);
        $data = ['name' => 'Nové', 'price' => 20.0, 'price_from' => 0, 'duration' => 45, 'capacity' => 2];
        self::assertSame($data, $sup->guardLinked('services', $data, $id), 'cenník vypnutý');
        self::assertSame('', $sup->linkedNotice('services', ['id' => $own, 'cennik_id' => null]));
        self::assertStringContainsString(
            'The connection to the price list is off.',
            $sup->linkedNotice('services', (array) $t->kernel->repo(\Prenota\Core\Storage\Repository\Tables::class)
                ->row('services', $id))
        );

        $this->priceList($t, true);
        self::assertSame($data, $sup->guardLinked('services', $data, $id), 'obojsmerne');
        $this->priceList($t, false);
        self::assertSame($data, $sup->guardLinked('services', $data, $own), 'bez prepojenia');
        self::assertSame($data, $sup->guardLinked('services', $data, 0), 'nový záznam');
        $kept = $sup->guardLinked('services', $data, $id);
        self::assertSame(['Orig', 10, 1, 45, 2], [
            $kept['name'], (int) $kept['price'], (int) $kept['price_from'], $kept['duration'], $kept['capacity'],
        ]);
        self::assertSame(['name' => 'Orig'], $sup->guardLinked('services', ['name' => 'X'], $id));

        $t->kernel->bind(RecordExtras::class, new class extends RecordExtras {
            public function unlinkUrl(string $table, int $id): string
            {
                return 'https://firma.example/admin-post.php?action=rzv_unlink&table=' . $table . '&id=' . $id;
            }

            public function priceListDuration(int $cennikId): bool
            {
                return 4 === $cennikId;
            }
        });
        self::assertSame(30, (int) $sup->guardLinked('services', $data, $id)['duration']);
        $row = ['id' => $id, 'cennik_id' => 4, 'price_text' => 'od <10>'];
        self::assertSame(
            '<div class="notice notice-info inline"><p><strong>Linked to price list</strong> (row 4, price in price '
            . 'list: "od &lt;10&gt;"). The name and price come from the price list. Change them there. Add the '
            . 'duration here while it is missing from the price list. <a href="https://firma.example/admin-post.php'
            . '?action=rzv_unlink&#038;table=services&#038;id=' . $id . '" onclick="return confirm(\'Unlink from the '
            . 'price list? The record stays as its own and stops updating.\')">Unlink</a></p></div>',
            $sup->linkedNotice('services', $row)
        );
        $this->priceList($t, true);
        self::assertStringContainsString(
            '(row 4). A change to the name, price, or duration also writes to the price list on the site.',
            $sup->linkedNotice('addons', ['id' => 1, 'cennik_id' => 4])
        );

        $rev = $t->kernel->options()->get('rzv_tree_rev', 1);
        $sup->saved('services', $id);
        $sup->saved('addons', 0);
        $sup->saved('workers', 3);
        self::assertSame([['services', $id]], $this->pushed);
        self::assertSame((int) $rev + 3, (int) $t->kernel->options()->get('rzv_tree_rev', 1));
    }

    /**
     * @dataProvider databases
     */
    public function testSkillsTree(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $sup = $t->kernel->get(Support::class);
        self::assertSame(
            '<div class="rzv-skills" data-mode="#rzv-f-skill_mode"><p class="rzv-skills__legend"></p><ul></ul></div>',
            $sup->skillsTree([])
        );
        $c   = Fixtures::insert($db, 'categories', ['name' => 'Vlasy']);
        $sub = Fixtures::insert($db, 'categories', ['name' => 'Farby', 'parent_id' => $c]);
        $s1  = Fixtures::insert($db, 'services', ['name' => 'Strih', 'category_id' => $c]);
        $s2  = Fixtures::insert($db, 'services', ['name' => 'Melír', 'category_id' => $sub, 'active' => 0]);
        Fixtures::insert($db, 'services', ['name' => 'Bicykel', 'category_id' => $c, 'kind' => 'rental']);
        $s3  = Fixtures::insert($db, 'services', ['name' => 'A&B']);
        $w   = Fixtures::insert($db, 'workers', ['name' => 'W']);
        $t->kernel->get(Skills::class)->setRules($w, [$sub], [$s3]);
        $box = fn (string $name, int $id, bool $on, string $cls = ''): string => '<input type="checkbox"' . $cls
            . ' name="f[rules][' . $name . '][]" value="' . $id . '"' . ($on ? " checked='checked'" : '') . '>';
        self::assertSame(
            '<div class="rzv-skills" data-mode="#rzv-f-skill_mode"><p class="rzv-skills__legend"></p><ul>'
            . '<li class="rzv-skills__cat"><label>' . $box('cat', $c, false, ' class="rzv-skills__catbox"')
            . ' <strong>Vlasy</strong> <span class="rzv-muted">– whole category</span></label><ul>'
            . '<li><label>' . $box('svc', $s1, false) . ' Strih</label></li>'
            . '<li class="rzv-skills__cat"><label>' . $box('cat', $sub, true, ' class="rzv-skills__catbox"')
            . ' <strong>Farby</strong> <span class="rzv-muted">– whole category</span></label><ul>'
            . '<li><label>' . $box('svc', $s2, false) . ' Melír <em>(inactive)</em></label></li></ul></li>'
            . '</ul></li>'
            . '<li class="rzv-skills__cat"><strong>No category</strong><ul>'
            . '<li><label>' . $box('svc', $s3, true) . ' A&amp;B</label></li></ul></li>'
            . '</ul></div>',
            $sup->skillsTree(['id' => $w])
        );
    }
}
