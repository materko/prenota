<?php

/**
 * - Test stránky Platby: filter podľa stavu, riadky s odkazom na rezerváciu alebo poukážku a súčet za mesiac.
 * - Hodnoty sú rovnaké ako v Commerce::render_payments pluginu (overuje aj f-test f15-commerce).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Commerce;

use Prenota\Core\Admin\Commerce\CommerceExtras;
use Prenota\Core\Admin\Commerce\PaymentsPage;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class PaymentsPageTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testData(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        $cus = Fixtures::insert($db, 'customers', ['first_name' => 'Jana', 'last_name' => 'Nová']);
        $bid = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cus, 'service_id' => $svc, 'start_at' => '2027-03-12 10:00:00',
        ]);
        $vid = Fixtures::insert($db, 'vouchers', ['code' => 'DAR-<1>', 'buyer_name' => 'Peter']);
        $p1  = Fixtures::insert($db, 'payments', [
            'booking_id' => $bid, 'method' => 'cash', 'amount' => 30, 'status' => 'paid', 'reference' => 'VS1',
            'created_at' => '2027-03-01 09:00:00', 'paid_at' => '2027-03-01 09:05:00',
        ]);
        $p2  = Fixtures::insert($db, 'payments', [
            'voucher_id' => $vid, 'method' => 'nové', 'amount' => 50, 'status' => 'pending',
            'created_at' => '2027-03-02 10:00:00',
        ]);
        $p3  = Fixtures::insert($db, 'payments', [
            'booking_id' => $bid, 'method' => 'card', 'amount' => 15, 'status' => 'cancelled',
            'created_at' => '2027-03-03 10:00:00',
        ]);
        Fixtures::insert($db, 'payments', [
            'booking_id' => $bid, 'method' => 'cash', 'amount' => 99, 'status' => 'paid',
            'created_at' => '2027-02-01 09:00:00', 'paid_at' => '2027-02-28 23:59:00',
        ]);
        $page = $t->kernel->get(PaymentsPage::class);

        $all = $page->data('');
        self::assertSame(['status', 'sum', 'filters', 'rows'], array_keys($all));
        self::assertSame('', $all['status']);
        self::assertSame('30,00 €', $all['sum'], 'len platby od začiatku mesiaca');
        self::assertSame(
            [['', 'All'], ['pending', 'Pending'], ['paid', 'Paid'], ['cancelled', 'Cancelled']],
            $all['filters']
        );
        self::assertCount(3, $all['rows'], 'bez zrušených');
        self::assertSame([
            'id'           => $p2,
            'created'      => '3/2/2027 10:00',
            'what'         => '<a href="https://firma.example/admin/?page=rzv-vouchers&#038;edit=' . $vid
                . '">Voucher DAR-&lt;1&gt;</a><br><small>Peter</small>',
            'amount'       => '50,00 €',
            'reference'    => '',
            'method'       => 'nové',
            'status'       => 'pending',
            'status_label' => 'Pending',
            'paid_at'      => '—',
            'pending'      => true,
        ], $all['rows'][1]);
        $paid = $all['rows'][2];
        self::assertSame($p1, $paid['id']);
        self::assertSame(
            '<a href="https://firma.example/admin/?page=rzv-bookings&#038;edit=' . $bid . '">Booking #' . $bid
            . '</a><br><small>Jana Nová · Masáž · 3/12/2027 10:00</small>',
            $paid['what']
        );
        self::assertSame(['Cash', 'Paid', '3/1/2027 09:05', false, 'VS1'], [
            $paid['method'], $paid['status_label'], $paid['paid_at'], $paid['pending'], $paid['reference'],
        ]);

        self::assertSame([$p3], array_column($page->data('cancelled')['rows'], 'id'));
        self::assertSame([$p2], array_column($page->data(' Pend!ing')['rows'], 'id'), 'stav ako sanitize_key');
        self::assertSame('pending', $page->data('PENDING')['status']);
        $bad = $page->data('nie');
        self::assertSame('nie', $bad['status']);
        self::assertCount(3, $bad['rows'], 'neznámy stav = všetky okrem zrušených');
    }

    /**
     * @dataProvider databases
     */
    public function testEntitiesDecoded(string $driver): void
    {
        $t = $this->kernel($driver, ['currency' => '&euro;&nbsp;']);
        Fixtures::insert($t->kernel->db(), 'payments', [
            'method' => 'cash', 'amount' => 30, 'status' => 'pending', 'created_at' => '2027-03-01 09:00:00',
        ]);
        $data = $t->kernel->get(PaymentsPage::class)->data('');
        self::assertSame("30,00 €\u{a0}", $data['rows'][0]['amount'], 'entity HTML z formátu sa dekódujú');
        self::assertStringNotContainsString('&', $data['sum']);
    }

    public function testExtrasDefault(): void
    {
        self::assertSame('', (new TestKernel())->kernel->get(CommerceExtras::class)->voucherPageUrl());
    }
}
