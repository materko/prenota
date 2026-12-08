<?php

/**
 * - Test obrazoviek zľavových kódov, ponuky poukážok a predaných poukážok: bunky, kontroly pred uložením a akcie.
 * - Bunky, správy a predvolené hodnoty sú rovnaké ako v Commerce::cruds pluginu (overuje aj f-test f15-commerce).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Commerce;

use Prenota\Core\Admin\Commerce\CommerceExtras;
use Prenota\Core\Admin\Commerce\CommerceScreens;
use Prenota\Core\Admin\Crud\Engine;
use Prenota\Core\Admin\Crud\Screen;
use Prenota\Core\DomainError;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class CommerceScreensTest extends DomainTestCase
{
    /**
     * Chybová správa uloženia alebo null pri úspechu.
     *
     * @param array<string,mixed> $in
     */
    private static function error(TestKernel $t, Screen $s, int $id, array $in): ?string
    {
        try {
            $t->kernel->get(Engine::class)->save($s, $id, $in);
            return null;
        } catch (DomainError $e) {
            self::assertSame([400, 'rzv_input'], [$e->status(), $e->errorCode()]);
            return $e->getMessage();
        }
    }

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

    public function testScreens(): void
    {
        $all = (new TestKernel())->kernel->get(CommerceScreens::class)->all();
        self::assertSame(['rzv-coupons', 'rzv-voucher-types', 'rzv-vouchers'], array_keys($all));
        $c = $all['rzv-coupons'];
        self::assertSame(['coupons', 'Discount codes', 'discount code', 'id DESC', ['code', 'note']], [
            $c->table, $c->title, $c->singular, $c->order, $c->search,
        ]);
        self::assertSame(
            ['code', 'note', 'type', 'value', 'scope', 'services', 'valid_from', 'valid_to', 'max_uses', 'per_customer',
                'min_amount', 'active'],
            array_column($c->fields, 'key')
        );
        $vt = $all['rzv-voucher-types'];
        self::assertSame(['voucher_types', 'Vouchers and passes – offer', 'priority DESC, name ASC', []], [
            $vt->table, $vt->title, $vt->order, $vt->search,
        ]);
        self::assertSame('What you are selling. Sales page: shortcode <code>[rezervacie_poukazky]</code>.', $vt->intro);
        $v = $all['rzv-vouchers'];
        self::assertSame(['vouchers', 'Sold vouchers', ['code', 'buyer_name', 'buyer_email', 'recipient']], [
            $v->table, $v->title, $v->search,
        ]);
        self::assertSame(['paid', 'send'], array_keys($v->actions));
        self::assertSame('history', $v->fields[17]['key']);
        self::assertStringEndsWith(
            'cancelled after 1 day.',
            (new TestKernel(['voucher_pay_days' => 1]))->kernel->get(CommerceScreens::class)->vouchers()->intro
        );
        self::assertStringEndsWith(
            'cancelled after 7 days.',
            (new TestKernel(['voucher_pay_days' => 7]))->kernel->get(CommerceScreens::class)->vouchers()->intro
        );
    }

    /**
     * @dataProvider databases
     */
    public function testCouponCellsAndSave(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $s  = $t->kernel->get(CommerceScreens::class)->coupons();
        $c1 = Fixtures::insert($db, 'coupons', [
            'code' => 'LETO', 'note' => 'Leto <b>', 'type' => 'percent', 'value' => 12.5, 'scope' => 'bookings',
            'valid_from' => '2026-06-01', 'uses' => 2, 'max_uses' => 10, 'per_customer' => 1, 'min_amount' => 15,
        ]);
        Fixtures::insert($db, 'coupon_service', ['coupon_id' => $c1, 'service_id' => 4]);
        $c2 = Fixtures::insert($db, 'coupons', [
            'code' => 'FIX', 'type' => 'fixed', 'value' => 5, 'scope' => 'x', 'active' => 0,
        ]);
        $cells = self::cells($t, $s);
        self::assertSame([
            '<code>LETO</code><br><small>Leto &lt;b&gt;</small>',
            '12,5 %',
            'Bookings only',
            '6/1/2026 – …',
            '2 / 10',
            '1× per customer, from 15,00 €, selected services',
            '✓',
        ], $cells[$c1]);
        self::assertSame(['<code>FIX</code>', '5,00 €', 'x', '… – …', '0', '—', '—'], $cells[$c2]);

        Fixtures::insert($db, 'vouchers', ['code' => 'DAR-1']);
        self::assertSame('Enter a code.', self::error($t, $s, 0, ['code' => ' ']));
        self::assertSame('Code already exists.', self::error($t, $s, 0, ['code' => 'leto']));
        self::assertSame('Code already exists.', self::error($t, $s, 0, ['code' => 'dar-1']));
        self::assertSame('Percentage discount can be at most 100%.', self::error($t, $s, 0, [
            'code' => 'X', 'type' => 'percent', 'value' => '100,01',
        ]));
        self::assertNull(self::error($t, $s, $c1, ['code' => 'leto', 'type' => 'percent', 'value' => '100']));
        $id  = $t->kernel->get(Engine::class)->save($s, 0, [
            'code' => 'novy 1', 'type' => 'fixed', 'value' => '150,555', 'max_uses' => '0', 'per_customer' => '3',
            'services' => ['4', '5'],
        ]);
        $row = (array) $t->kernel->repo(Tables::class)->row('coupons', $id);
        self::assertSame(['NOVY1', 150.56, null, 3, '2027-03-10 14:00:00'], [
            $row['code'], (float) $row['value'], $row['max_uses'], (int) $row['per_customer'], $row['created_at'],
        ]);
        $t->clock->advance(86400 * 20);
        $t->kernel->get(Engine::class)->save($s, $id, ['code' => 'NOVY1', 'type' => 'fixed', 'value' => '1']);
        $row = (array) $t->kernel->repo(Tables::class)->row('coupons', $id);
        self::assertSame('2027-03-10 14:00:00', $row['created_at'], 'úprava nemení čas vytvorenia');
    }

    /**
     * @dataProvider databases
     */
    public function testVoucherTypeCellsAndSave(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Masáž & spol.']);
        $s   = $t->kernel->get(CommerceScreens::class)->voucherTypes();
        self::assertNotNull($s->headerHtml);
        self::assertSame('', ($s->headerHtml)());
        $t->kernel->bind(CommerceExtras::class, new class extends CommerceExtras {
            public function voucherPageUrl(): string
            {
                return 'https://firma.example/poukazky/?a=1&b=2';
            }
        });
        $s = $t->kernel->get(CommerceScreens::class)->voucherTypes();
        self::assertNotNull($s->headerHtml);
        self::assertSame(
            ' <a class="page-title-action" target="_blank" href="https://firma.example/poukazky/?a=1&#038;b=2">'
            . 'Sales page</a>',
            ($s->headerHtml)()
        );
        $v1 = Fixtures::insert($db, 'voucher_types', [
            'name' => 'Hodnota', 'kind' => 'value', 'value' => 50, 'price' => 45, 'validity_days' => 1, 'priority' => 3,
        ]);
        $v2 = Fixtures::insert($db, 'voucher_types', [
            'name' => 'Perm', 'kind' => 'pass', 'service_id' => $svc, 'entries' => 10, 'validity_days' => 30,
            'sell_online' => 0,
        ]);
        $v3 = Fixtures::insert($db, 'voucher_types', ['name' => 'Služba', 'kind' => 'service', 'service_id' => 999]);
        $cells = self::cells($t, $s);
        self::assertSame([$v1, $v2, $v3], array_keys($cells), 'priority DESC, name ASC');
        self::assertSame(['Hodnota', 'Value (amount)', '50,00 €', '45,00 €', '1 day', '✓', '✓'], $cells[$v1]);
        self::assertSame('10× Masáž &amp; spol.', $cells[$v2][2]);
        self::assertSame(['30 days', '—'], [$cells[$v2][4], $cells[$v2][5]]);
        self::assertSame(['For a service', '?'], [$cells[$v3][1], $cells[$v3][2]]);

        self::assertSame('Select a service.', self::error($t, $s, 0, ['name' => 'a', 'kind' => 'pass']));
        self::assertSame('Enter the voucher value.', self::error($t, $s, 0, [
            'name' => 'a', 'kind' => 'value', 'value' => '0',
        ]));
        $e  = $t->kernel->get(Engine::class);
        $id = $e->save($s, 0, ['name' => 'a', 'kind' => 'value', 'value' => '20', 'service_id' => (string) $svc]);
        $r  = (array) $t->kernel->repo(Tables::class)->row('voucher_types', $id);
        self::assertSame([null, 20.0, 20.0], [$r['service_id'], (float) $r['value'], (float) $r['price']]);
        $id = $e->save($s, 0, ['name' => 'b', 'kind' => 'pass', 'value' => '9', 'service_id' => (string) $svc]);
        $r  = (array) $t->kernel->repo(Tables::class)->row('voucher_types', $id);
        self::assertSame([$svc, 9.0, 0.0], [(int) $r['service_id'], (float) $r['value'], (float) $r['price']]);
    }

    /**
     * @dataProvider databases
     */
    public function testVoucherCellsActionsAndHistory(string $driver): void
    {
        $t   = $this->kernel($driver, ['tpl_voucher_subject' => 'Poukážka {kod}']);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Pedikúra']);
        $s   = $t->kernel->get(CommerceScreens::class)->vouchers();
        $v1  = Fixtures::insert($db, 'vouchers', [
            'code' => 'A-1', 'token' => 'TOKENA', 'name' => 'Hodnota', 'kind' => 'value', 'initial_value' => 30,
            'balance' => 12.5, 'price' => 30, 'discount' => 5, 'coupon_code' => 'ZLAVA', 'buyer_name' => 'Ján',
            'buyer_email' => 'jan@example.com', 'recipient' => 'Mama', 'status' => 'active', 'valid_to' => '2027-06-30',
        ]);
        $v2 = Fixtures::insert($db, 'vouchers', [
            'code' => 'B-2', 'token' => 'TOKENB', 'name' => 'Perm', 'kind' => 'pass', 'service_id' => $svc,
            'entries_total' => 5, 'entries_left' => 2, 'status' => 'unpaid', 'buyer_email' => 'eva@example.com',
        ]);
        $v3 = Fixtures::insert($db, 'vouchers', ['code' => 'C-3', 'token' => 'TOKENC', 'status' => 'active']);
        $l  = $t->kernel->get(Engine::class)->list($s, '', 1);
        $by = array_column($l['rows'], null, 'id');
        self::assertSame([
            '<code>A-1</code><br><small>Hodnota</small>',
            '30,00 €',
            '12,50 €',
            'Ján<br><small>jan@example.com</small><br><small>for: Mama</small>',
            '25,00 €<br><small>ZLAVA</small>',
            '6/30/2027',
            '<span class="rzv-badge rzv-badge--v-active">Active</span>',
        ], $by[$v1]['cells']);
        self::assertSame(['5× Pedikúra', '2 / 5 entries', '<br><small>eva@example.com</small>', '—'], [
            $by[$v2]['cells'][1], $by[$v2]['cells'][2], $by[$v2]['cells'][3], $by[$v2]['cells'][5],
        ]);
        self::assertSame([
            ['label' => 'Send email', 'op' => 'send'],
            ['label' => 'View', 'href' => 'https://firma.example/?rzv_voucher=TOKENA', 'target' => '_blank'],
        ], $by[$v1]['actions']);
        self::assertSame(
            ['label' => 'Paid', 'op' => 'paid', 'confirm' => 'Mark as paid and send to the customer?'],
            $by[$v2]['actions'][0]
        );
        self::assertSame(['View'], array_column($by[$v3]['actions'], 'label'), 'aktívna bez e-mailu');

        $bid = Fixtures::insert($db, 'bookings', []);
        Fixtures::insert($db, 'voucher_uses', [
            'voucher_id' => $v1, 'booking_id' => $bid, 'amount' => 12.5, 'note' => 'Čerpanie <i>',
            'created_at' => '2027-03-01 10:00:00',
        ]);
        Fixtures::insert($db, 'voucher_uses', [
            'voucher_id' => $v1, 'amount' => 0, 'entries' => 1, 'created_at' => '2027-03-02 11:30:00',
        ]);
        Fixtures::insert($db, 'payments', [
            'voucher_id' => $v1, 'method' => 'cash', 'amount' => 30, 'status' => 'paid', 'reference' => 'R1',
            'created_at' => '2027-02-01 09:00:00',
        ]);
        $html = $t->kernel->get(Engine::class)->form($s, $v1)['html']['history'];
        self::assertSame(
            '<h3>Usage</h3><table class="widefat striped" style="max-width:640px"><tbody>'
            . '<tr><td>3/1/2027 10:00</td><td>Čerpanie &lt;i&gt; '
            . '<a href="https://firma.example/admin/?page=rzv-bookings&#038;edit='
            . $bid . '">#' . $bid . '</a></td><td>12,50 €</td></tr>'
            . '<tr><td>3/2/2027 11:30</td><td></td><td> 1 entry</td></tr></tbody></table>'
            . '<h3>Payments</h3><ul><li>2/1/2027 09:00 – 30,00 € – Cash – Paid (ref. R1)</li></ul>',
            $html
        );
        self::assertSame(
            '<h3>Usage</h3><p>Not used yet.</p>',
            $t->kernel->get(Engine::class)->form($s, $v3)['html']['history']
        );
        self::assertSame('', $t->kernel->get(Engine::class)->form($s, 0)['html']['history']);

        $e = $t->kernel->get(Engine::class);
        $p = Fixtures::insert($db, 'payments', [
            'voucher_id' => $v2, 'method' => 'pending', 'amount' => 50, 'status' => 'pending',
        ]);
        $e->action($s, $v2, 'paid');
        $pay = (array) $t->kernel->repo(Tables::class)->row('payments', $p);
        self::assertSame(['paid', 'transfer'], [$pay['status'], $pay['method']]);
        self::assertSame('active', $t->kernel->repo(Tables::class)->row('vouchers', $v2)['status'] ?? null);
        $sent = fn (): array => array_map(fn ($m) => [$m['to'], $m['subject']], $t->mails);
        self::assertSame([['eva@example.com', 'Poukážka B-2']], $sent());

        $v4 = Fixtures::insert($db, 'vouchers', [
            'code' => 'D-4', 'token' => 'TOKEND', 'status' => 'unpaid', 'buyer_email' => 'o@example.com',
        ]);
        $t->mails = [];
        $e->action($s, $v4, 'paid');
        $row = (array) $t->kernel->repo(Tables::class)->row('vouchers', $v4);
        self::assertSame(
            ['active', '2027-03-10 14:00:00', '2028-03-09'],
            [$row['status'], $row['activated_at'], $row['valid_to']]
        );
        self::assertSame(['o@example.com'], array_column($t->mails, 'to'));

        $t->mails = [];
        $e->action($s, $v1, 'send');
        $e->action($s, $v3, 'send');
        self::assertSame([['jan@example.com', 'Poukážka A-1']], $sent());
    }

    /**
     * @dataProvider databases
     */
    public function testVoucherSave(string $driver): void
    {
        $t   = $this->kernel($driver, ['voucher_prefix' => 'dar']);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        $s   = $t->kernel->get(CommerceScreens::class)->vouchers();
        $e   = $t->kernel->get(Engine::class);
        $row = fn (int $id): array => (array) $t->kernel->repo(Tables::class)->row('vouchers', $id);
        $tv  = Fixtures::insert($db, 'voucher_types', [
            'name' => 'Hodnota 50', 'kind' => 'value', 'value' => 50, 'price' => 45, 'validity_days' => 30,
        ]);
        $tp  = Fixtures::insert($db, 'voucher_types', [
            'name' => 'Perm', 'kind' => 'pass', 'service_id' => $svc, 'entries' => 10, 'price' => 90,
            'validity_days' => 365,
        ]);
        $ts  = Fixtures::insert($db, 'voucher_types', [
            'name' => 'Služba', 'kind' => 'service', 'service_id' => $svc, 'price' => 40, 'validity_days' => 60,
        ]);
        $base = ['kind' => 'value', 'status' => 'active'];

        $r = $row($e->save($s, 0, [
            'type_id' => (string) $tv, 'kind' => 'service', 'service_id' => (string) $svc,
        ] + $base));
        self::assertMatchesRegularExpression('/^DAR-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $r['code']);
        self::assertSame(32, strlen($r['token']));
        self::assertSame(
            ['value', 'Hodnota 50', null, 50.0, 50.0, 0, 0, 45.0, '2027-04-09', 'admin', '2027-03-10 14:00:00',
                '2027-03-10 14:00:00'],
            [$r['kind'], $r['name'], $r['service_id'], (float) $r['initial_value'], (float) $r['balance'],
                (int) $r['entries_total'], (int) $r['entries_left'], (float) $r['price'], $r['valid_to'], $r['source'],
                $r['created_at'], $r['activated_at']]
        );
        $r = $row($e->save($s, 0, [
            'type_id' => (string) $tp, 'code' => 'p 1', 'name' => 'Vlastná', 'status' => 'unpaid',
        ]));
        self::assertSame(
            ['P1', 'pass', 'Vlastná', $svc, 90.0, 10, 10, 90.0, '2028-03-09', null],
            [$r['code'], $r['kind'], $r['name'], (int) $r['service_id'], (float) $r['initial_value'],
                (int) $r['entries_total'], (int) $r['entries_left'], (float) $r['price'], $r['valid_to'],
                $r['activated_at']]
        );
        $r = $row($e->save($s, 0, [
            'type_id' => (string) $ts, 'initial_value' => '35', 'price' => '30', 'valid_to' => '2027-12-31',
        ] + $base));
        self::assertSame(['service', 35.0, 1, 1, 30.0, '2027-12-31'], [
            $r['kind'], (float) $r['initial_value'], (int) $r['entries_total'], (int) $r['entries_left'],
            (float) $r['price'], $r['valid_to'],
        ]);
        $r = $row($e->save($s, 0, ['code' => 'R-1', 'initial_value' => '25'] + $base));
        self::assertSame(['Gift voucher', null, 25.0, 25.0, null], [
            $r['name'], $r['type_id'], (float) $r['initial_value'], (float) $r['balance'], $r['valid_to'],
        ]);
        $r = $row($e->save($s, 0, [
            'code' => 'R-2', 'kind' => 'pass', 'service_id' => (string) $svc, 'entries_total' => '0', 'balance' => '0',
        ] + $base));
        self::assertSame([1, 1, 0.0], [(int) $r['entries_total'], (int) $r['entries_left'], (float) $r['balance']]);

        Fixtures::insert($db, 'coupons', ['code' => 'KUPON']);
        self::assertSame('Select a service.', self::error($t, $s, 0, ['code' => 'X', 'kind' => 'pass'] + $base));
        self::assertSame('Code already exists.', self::error($t, $s, 0, ['code' => 'r-1'] + $base));
        self::assertSame('Code already exists.', self::error($t, $s, 0, ['code' => 'kupon'] + $base));
        $id = (int) $db->value("SELECT id FROM {$db->table('vouchers')} WHERE code = 'R-1'");
        self::assertSame('Enter a code.', self::error($t, $s, $id, ['code' => ''] + $base));
        self::assertNull(self::error($t, $s, $id, ['code' => 'R-1', 'name' => 'Iná', 'balance' => '3'] + $base));
        $r = $row($id);
        self::assertSame(['Iná', 3.0, 'admin'], [$r['name'], (float) $r['balance'], $r['source']]);
    }
}
