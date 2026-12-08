<?php

/**
 * - Test všeobecného CRUD obrazoviek: zoznam s hľadaním a stránkovaním, formulár, uloženie, zmazanie a akcie.
 * - Obrazovka testu je nad tabuľkou coupons s väzbou coupon_service.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Crud;

use Prenota\Core\Admin\Crud\Engine;
use Prenota\Core\Admin\Crud\Registry;
use Prenota\Core\Admin\Crud\Screen;
use Prenota\Core\DomainError;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class EngineTest extends DomainTestCase
{
    /** @var list<string> */
    private array $log = [];

    /**
     * @param array<string,mixed> $extra Pomenované argumenty Screen navyše.
     */
    private function screen(array $extra = []): Screen
    {
        $args = $extra + [
            'slug'     => 'test-coupons',
            'table'    => 'coupons',
            'title'    => 'Kódy',
            'singular' => 'kód',
            'columns'  => [
                'code'  => 'Kód',
                'value' => ['Hodnota', fn (array $r): string => '<b>' . $r['value'] . '</b>'],
            ],
            'fields'   => [
                ['key' => 'code', 'label' => 'Kód', 'required' => true],
                ['key' => 'value', 'label' => 'Hodnota', 'type' => 'decimal'],
                ['key' => 'active', 'label' => 'Aktívny', 'type' => 'checkbox', 'default' => 1],
                ['key' => 'max_uses', 'label' => 'Max', 'type' => 'number', 'nullable' => true],
                [
                    'key'     => 'services',
                    'label'   => 'Služby',
                    'type'    => 'multi',
                    'options' => fn (): array => [1 => 'A', 2 => 'B'],
                    'pivot'   => ['coupon_service', 'coupon_id', 'service_id'],
                ],
                ['key' => 'uses', 'label' => 'Použitia', 'type' => 'number', 'readonly' => true],
                ['key' => 'info', 'type' => 'html', 'html' => fn (array $row): string => 'id=' . ($row['id'] ?? '-')],
            ],
            'search'   => ['code', 'note'],
        ];
        return new Screen(...$args);
    }

    /**
     * @dataProvider databases
     */
    public function testList(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        foreach (['AAA', 'BBB', 'ABC'] as $i => $code) {
            Fixtures::insert($db, 'coupons', ['code' => $code, 'value' => $i + 1, 'note' => 'n<' . $code]);
        }
        $e = $t->kernel->get(Engine::class);
        $s = $this->screen([
            'intro'      => 'Úvod <code>x</code>',
            'headerHtml' => fn (): string => '<a>h</a>',
            'rowActions' => fn (array $r): array => [['label' => 'Op ' . $r['code'], 'op' => 'x']],
        ]);
        $l = $e->list($s, '', 1);
        self::assertSame(
            ['slug', 'title', 'singular', 'can_add', 'search', 'q', 'intro', 'header_html', 'columns', 'rows',
                'total', 'page', 'pages'],
            array_keys($l)
        );
        self::assertSame(
            ['Kódy', 'kód', true, true, ''],
            [$l['title'], $l['singular'], $l['can_add'], $l['search'], $l['q']]
        );
        self::assertSame(['Úvod <code>x</code>', '<a>h</a>'], [$l['intro'], $l['header_html']]);
        self::assertSame(['Kód', 'Hodnota'], $l['columns']);
        self::assertSame(['ABC', 'BBB', 'AAA'], array_map(fn ($r) => $r['cells'][0], $l['rows']), 'id DESC');
        self::assertMatchesRegularExpression('#^<b>3(\.00)?</b>$#', $l['rows'][0]['cells'][1]);
        self::assertSame([['label' => 'Op ABC', 'op' => 'x']], $l['rows'][0]['actions']);
        self::assertIsInt($l['rows'][0]['id']);
        self::assertSame([3, 1, 1], [$l['total'], $l['page'], $l['pages']]);

        $l = $e->list($s, 'A', 1);
        self::assertSame(['ABC', 'AAA'], array_map(fn ($r) => $r['cells'][0], $l['rows']), 'hľadanie v code');
        self::assertSame('A', $l['q']);
        $l = $e->list($s, 'n<B', 1);
        self::assertSame(['BBB'], array_map(fn ($r) => $r['cells'][0], $l['rows']), 'hľadanie v note');

        $paged = $this->screen(['perPage' => 2, 'order' => 'code ASC', 'search' => [], 'canAdd' => false]);
        $l     = $e->list($paged, 'nič', 2);
        self::assertSame(['BBB'], array_map(fn ($r) => $r['cells'][0], $l['rows']), 'bez hľadania sa q ignoruje');
        self::assertSame([3, 2, 2, false, false], [$l['total'], $l['page'], $l['pages'], $l['can_add'], $l['search']]);
        self::assertSame([], $l['rows'][0]['actions']);
        self::assertSame('', $l['header_html']);
        self::assertSame(1, $e->list($paged, '', 0)['page'], 'strana aspoň 1');

        Fixtures::insert($db, 'coupons', ['code' => 'X&<y>']);
        $cell = $e->list($s, 'X&', 1)['rows'][0]['cells'][0];
        self::assertSame('X&amp;&lt;y&gt;', $cell, 'stĺpec bez funkcie sa escapuje');
    }

    /**
     * @dataProvider databases
     */
    public function testForm(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $id = Fixtures::insert($db, 'coupons', ['code' => 'F1', 'value' => 5, 'active' => 0]);
        Fixtures::insert($db, 'coupon_service', ['coupon_id' => $id, 'service_id' => 2]);
        $e = $t->kernel->get(Engine::class);
        $s = $this->screen(['formAfter' => fn (array $row): string => 'po ' . ($row['code'] ?? 'novom')]);

        $new = $e->form($s, 0);
        self::assertSame(
            ['slug', 'title', 'not_found', 'fields', 'values', 'html', 'form_after'],
            array_keys($new)
        );
        self::assertSame('Add: kód', $new['title']);
        self::assertFalse($new['not_found']);
        self::assertSame(
            ['code', 'value', 'active', 'max_uses', 'services', 'uses', 'info'],
            array_column($new['fields'], 'key')
        );
        self::assertSame(['key' => 'info', 'label' => '', 'type' => 'html'], $new['fields'][6]);
        self::assertSame(
            ['code' => '', 'value' => '', 'active' => 1, 'max_uses' => '', 'services' => [], 'uses' => ''],
            $new['values']
        );
        self::assertSame(['info' => 'id=-'], $new['html']);
        self::assertSame('po novom', $new['form_after']);

        $edit = $e->form($s, $id);
        self::assertSame('Edit: kód', $edit['title']);
        self::assertSame('F1', $edit['values']['code']);
        self::assertSame([2], $edit['values']['services']);
        self::assertSame(0, (int) $edit['values']['active']);
        self::assertSame(['info' => 'id=' . $id], $edit['html']);
        self::assertSame('po F1', $edit['form_after']);

        $missing = $e->form($s, 999);
        self::assertTrue($missing['not_found']);
        self::assertSame([], $missing['fields']);
        self::assertEquals(new \stdClass(), $missing['values']);
        self::assertEquals(new \stdClass(), $missing['html']);

        $plain = new Screen('p', 'coupons', 'P', 'p', ['code' => 'Kód'], [['key' => 'info', 'type' => 'html']]);
        $form  = $e->form($plain, 0);
        self::assertEquals(new \stdClass(), $form['values'], 'bez polí prázdny objekt');
        self::assertSame(['info' => ''], $form['html'], 'pole html bez funkcie');
    }

    /**
     * @dataProvider databases
     */
    public function testSaveAndHooks(string $driver): void
    {
        $t = $this->kernel($driver);
        $e = $t->kernel->get(Engine::class);
        $s = $this->screen([
            'beforeSave' => function (array $data, int $id, array $in): array {
                $this->log[] = 'before ' . $id . ' ' . json_encode($data) . ' ' . ($in['extra'] ?? '');
                if ('ZLY' === $data['code']) {
                    throw new DomainError('rzv_input', 'Zlý kód.', 400);
                }
                $data['note'] = 'z before';
                return $data;
            },
            'afterSave'  => function (int $id, array $data, array $in): void {
                $this->log[] = 'after ' . $id . ' ' . $data['note'];
            },
        ]);
        $id = $e->save($s, 0, [
            'code'     => ' K1 ',
            'value'    => '2,5',
            'active'   => '1',
            'max_uses' => '',
            'services' => ['2', '1', '2'],
            'uses'     => '99',
            'info'     => 'x',
            'extra'    => 'e',
        ]);
        $row = (array) $t->kernel->repo(Tables::class)->row('coupons', $id);
        self::assertSame(['K1', 2.5, 1, null, 'z before', 0], [
            $row['code'], (float) $row['value'], (int) $row['active'], $row['max_uses'], $row['note'],
            (int) $row['uses'],
        ], 'readonly a html sa neukladajú');
        $ids = $t->kernel->repo(Tables::class)->pivot('coupon_service', 'coupon_id', $id, 'service_id');
        sort($ids);
        self::assertSame([1, 2], $ids);
        self::assertSame(
            ['before 0 {"code":"K1","value":2.5,"active":1,"max_uses":null} e', 'after ' . $id . ' z before'],
            $this->log
        );

        self::assertSame($id, $e->save($s, $id, ['code' => 'K2', 'value' => '1']));
        $row = (array) $t->kernel->repo(Tables::class)->row('coupons', $id);
        self::assertSame(['K2', 0], [$row['code'], (int) $row['active']], 'nezaškrtnuté = 0');
        self::assertSame([], $t->kernel->repo(Tables::class)->pivot('coupon_service', 'coupon_id', $id, 'service_id'));

        try {
            $e->save($s, $id, ['code' => 'ZLY']);
            self::fail('čaká sa chyba');
        } catch (DomainError $err) {
            self::assertSame(['rzv_input', 'Zlý kód.', 400], [$err->errorCode(), $err->getMessage(), $err->status()]);
        }
        self::assertSame('K2', $t->kernel->repo(Tables::class)->row('coupons', $id)['code'] ?? null);
    }

    /**
     * @dataProvider databases
     */
    public function testDeleteAndAction(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $id = Fixtures::insert($db, 'coupons', ['code' => 'D1']);
        $ot = Fixtures::insert($db, 'coupons', ['code' => 'D2']);
        Fixtures::insert($db, 'coupon_service', ['coupon_id' => $id, 'service_id' => 1]);
        Fixtures::insert($db, 'coupon_service', ['coupon_id' => $ot, 'service_id' => 1]);
        $e = $t->kernel->get(Engine::class);
        $s = $this->screen([
            'afterDelete' => function (int $id): void {
                $this->log[] = 'deleted ' . $id;
            },
            'actions'     => [
                'ping' => function (int $id): void {
                    $this->log[] = 'ping ' . $id;
                },
            ],
        ]);
        $e->action($s, $id, 'ping');
        self::assertSame(['ping ' . $id], $this->log);
        foreach ([[$id, 'nie', 400], [999, 'ping', 404], [0, 'ping', 404]] as [$rid, $op, $status]) {
            try {
                $e->action($s, $rid, $op);
                self::fail('čaká sa chyba');
            } catch (DomainError $err) {
                self::assertSame($status, $err->status());
            }
        }

        $e->delete($s, $id);
        self::assertNull($t->kernel->repo(Tables::class)->row('coupons', $id));
        self::assertSame([], $t->kernel->repo(Tables::class)->pivot('coupon_service', 'coupon_id', $id, 'service_id'));
        self::assertSame([1], $t->kernel->repo(Tables::class)->pivot('coupon_service', 'coupon_id', $ot, 'service_id'));
        self::assertSame(['ping ' . $id, 'deleted ' . $id], $this->log);
        $e->delete($this->screen(), $ot);
        self::assertNull($t->kernel->repo(Tables::class)->row('coupons', $ot), 'bez afterDelete');
    }

    public function testRegistry(): void
    {
        $r = (new TestKernel())->kernel->get(Registry::class);
        self::assertSame([
            'rzv-services', 'rzv-categories', 'rzv-workers', 'rzv-addons', 'rzv-resources', 'rzv-fields', 'rzv-blocked',
            'rzv-customers', 'rzv-tags', 'rzv-coupons', 'rzv-voucher-types', 'rzv-vouchers', 'rzv-rentals',
        ], array_keys($r->all()));
        self::assertSame('rzv-vouchers', $r->get('rzv-vouchers')->slug);
        self::assertSame('services', $r->get('rzv-rentals')->table);
        try {
            $r->get('rzv-ratings');
            self::fail('čaká sa chyba');
        } catch (DomainError $e) {
            self::assertSame(['rzv_404', 'Does not exist.', 404], [$e->errorCode(), $e->getMessage(), $e->status()]);
        }
    }
}
