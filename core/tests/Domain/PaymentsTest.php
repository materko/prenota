<?php

/**
 * - Test evidencie platieb, pokynov na úhradu a následkov po zaplatení.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Payments;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class PaymentsTest extends DomainTestCase
{
    public function testMethodsAndStatuses(): void
    {
        $p = (new TestKernel())->kernel->get(Payments::class);
        $expected = ['pending', 'stripe', 'transfer', 'cash', 'card', 'voucher', 'other'];
        self::assertSame($expected, array_keys($p->methods()));
        self::assertSame('Unpaid', $p->methods()['pending']);
        self::assertSame(['pending', 'paid', 'cancelled', 'refunded'], array_keys($p->statuses()));
        self::assertSame('Paid', $p->statuses()['paid']);
    }

    /**
     * @dataProvider databases
     */
    public function testCreateFillsReferenceAndUnknownMethodFallsBackToOther(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 42, 'method' => 'does-not-exist', 'amount' => '10.666']);
        $row = $p->get($id);
        self::assertNotNull($row);
        self::assertSame('other', $row['method']);
        self::assertSame('10.67', $row['amount']);
        self::assertSame('42', $row['reference'], 'VS pre rezerváciu = ID rezervácie');
        self::assertSame('pending', $row['status']);
        self::assertNull($row['paid_at']);
    }

    /**
     * @dataProvider databases
     */
    public function testCreateVoucherReferenceIsOffsetByNineMillion(string $driver): void
    {
        $t  = $this->kernel($driver);
        $p  = $t->kernel->get(Payments::class);
        $id = $p->create(['voucher_id' => 7, 'method' => 'pending', 'amount' => 5]);
        self::assertSame('9000007', ((array) $p->get($id))['reference']);
    }

    /**
     * @dataProvider databases
     */
    public function testVsForBookingAndVoucher(string $driver): void
    {
        $p = $this->kernel($driver)->kernel->get(Payments::class);
        self::assertSame('3', $p->vsFor(['booking_id' => 3, 'voucher_id' => null]));
        self::assertSame('9000003', $p->vsFor(['booking_id' => null, 'voucher_id' => 3]));
    }

    /**
     * @dataProvider databases
     */
    public function testForBookingAndForVoucherOrderedById(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Payments::class);
        $a = $p->create(['booking_id' => 1, 'method' => 'cash', 'amount' => 1]);
        $b = $p->create(['booking_id' => 1, 'method' => 'cash', 'amount' => 2]);
        self::assertSame([(string) $a, (string) $b], array_column($p->forBooking(1), 'id'));
        self::assertSame([], $p->forBooking(999));
        $c = $p->create(['voucher_id' => 5, 'method' => 'cash', 'amount' => 1]);
        self::assertSame([(string) $c], array_column($p->forVoucher(5), 'id'));
    }

    /**
     * @dataProvider databases
     */
    public function testMarkPaidIsIdempotentAndUpdatesMethodAndReference(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);
        $row = (array) $p->markPaid($id, 'stripe', 'pi_123');
        self::assertSame('paid', $row['status']);
        self::assertSame('stripe', $row['method']);
        self::assertSame('pi_123', $row['provider_ref']);
        self::assertNotNull($row['paid_at']);

        // Druhé volanie nezmení paid_at ani referenciu (platba je už uhradená).
        $again = $p->markPaid($id, 'cash', 'other-ref');
        self::assertSame($row, $again);
    }

    /**
     * @dataProvider databases
     */
    public function testMarkPaidUnknownIdReturnsNull(string $driver): void
    {
        $p = $this->kernel($driver)->kernel->get(Payments::class);
        self::assertNull($p->markPaid(999));
    }

    /**
     * @dataProvider databases
     */
    public function testCreatePaidBookingUpdatesPaidSumAndConfirmsAutoConfirmBooking(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $sid = Fixtures::insert($db, 'services', ['name' => 'Masáž', 'auto_confirm' => 1]);
        $cid = Fixtures::insert($db, 'customers', ['email' => 'jana@example.com']);
        $bid = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cid, 'service_id' => $sid, 'status' => 'awaiting_payment', 'price' => 20, 'paid' => 0,
        ]);
        $events = [];
        $t->kernel->events()->listen('rezervacie_booking_paid', function ($b, $paidRow) use (&$events) {
            $events[] = [$b, $paidRow];
        });

        $p = $t->kernel->get(Payments::class);
        $p->create(['booking_id' => $bid, 'method' => 'cash', 'status' => 'paid', 'amount' => 20]);

        $b = (array) $t->kernel->get(Booking::class)->get($bid);
        self::assertEqualsWithDelta(20.0, (float) $b['paid'], 0.001);
        self::assertSame('confirmed', $b['status'], 'auto_confirm = 1 potvrdí rezerváciu');
        self::assertCount(1, $events);
        self::assertSame('confirmed', $events[0][0]['status']);
        self::assertEqualsWithDelta(20.0, (float) $events[0][1]['amount'], 0.001);
    }

    /**
     * @dataProvider databases
     */
    public function testCreatePaidBookingWithoutAutoConfirmGoesToPending(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $sid = Fixtures::insert($db, 'services', ['name' => 'Masáž', 'auto_confirm' => 0]);
        $cid = Fixtures::insert($db, 'customers', ['email' => 'jana@example.com']);
        $bid = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cid, 'service_id' => $sid, 'status' => 'awaiting_payment', 'price' => 20, 'paid' => 0,
        ]);
        $p = $t->kernel->get(Payments::class);
        $p->create(['booking_id' => $bid, 'method' => 'cash', 'status' => 'paid', 'amount' => 20]);
        $after = (array) $t->kernel->get(Booking::class)->get($bid);
        self::assertSame('pending', $after['status']);
    }

    /**
     * @dataProvider databases
     */
    public function testAfterPaidActivatesUnpaidVoucher(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $vid = Fixtures::insert($db, 'vouchers', ['status' => 'unpaid', 'kind' => 'value', 'balance' => 30]);
        $p   = $t->kernel->get(Payments::class);
        $p->create(['voucher_id' => $vid, 'method' => 'cash', 'status' => 'paid', 'amount' => 30]);
        $row = (array) $t->kernel->repo(\Prenota\Core\Storage\Repository\Tables::class)->row('vouchers', $vid);
        self::assertSame('active', $row['status']);
    }

    /**
     * @dataProvider databases
     */
    public function testPendingForVoucherReturnsInstructionsForFirstPendingPayment(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $vid = Fixtures::insert($db, 'vouchers', ['code' => 'DAR-AAAA-BBBB']);
        $p   = $t->kernel->get(Payments::class);
        self::assertNull($p->pendingForVoucher($vid));
        $p->create(['voucher_id' => $vid, 'method' => 'pending', 'amount' => 15]);
        $ins = $p->pendingForVoucher($vid);
        self::assertNotNull($ins);
        self::assertSame(15.0, $ins['amount']);
    }

    /**
     * @dataProvider databases
     */
    public function testInstructionsWithoutQrOrOnlinePayment(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);
        $row = (array) $p->get($id);
        $out = $p->instructions($row, 'Poznámka', null);
        self::assertSame(['amount', 'vs', 'payment_id'], array_keys($out));
        self::assertSame(10.0, $out['amount']);
    }

    /**
     * @dataProvider databases
     */
    public function testInstructionsWithQrAndOnlinePayment(string $driver): void
    {
        $t = $this->kernel($driver, [
            'qr_enabled'      => true,
            'iban'            => 'SK8975000000000012345671',
            'bic'             => 'CEKOSKBX',
            'beneficiary'     => 'Firma s.r.o.',
            'online_enabled'  => true,
            'stripe_secret'   => 'sk_test_abc123',
        ]);
        $p   = $t->kernel->get(Payments::class);
        $id  = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);
        $row = (array) $p->get($id);
        $out = $p->instructions($row, 'Poznámka', '2027-04-01');
        self::assertSame('SK89 7500 0000 0000 1234 5671', $out['iban']);
        self::assertSame('Firma s.r.o.', $out['beneficiary']);
        self::assertNotEmpty($out['qr']);
        self::assertStringContainsString('?k=' . $p->sign((int) $row['id']), $out['online_url']);
    }

    /**
     * @dataProvider databases
     */
    public function testForBookingDueCreatesPendingPaymentAndReturnsNullWhenNothingDue(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Payments::class);
        $due = [
            'id' => 1, 'status' => 'confirmed', 'price' => 50, 'discount' => 0, 'voucher_amount' => 0, 'paid' => 0,
            'pay_online' => 0, 'start_at' => '2027-04-01 10:00:00', 'service_name' => 'Masáž',
        ];
        $out = $p->forBookingDue($due);
        self::assertNotNull($out);
        self::assertSame(50.0, $out['amount']);
        self::assertCount(1, $p->forBooking(1));

        $cancelled = array_merge($due, ['status' => 'cancelled']);
        self::assertNull($p->forBookingDue($cancelled));

        $nothingDue = array_merge($due, ['paid' => 50]);
        self::assertNull($p->forBookingDue($nothingDue));
    }

    /**
     * @dataProvider databases
     */
    public function testForBookingDueUpdatesAmountOfExistingPendingPayment(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Payments::class);
        $b = [
            'id' => 1, 'status' => 'confirmed', 'price' => 50, 'discount' => 0, 'voucher_amount' => 0, 'paid' => 0,
            'pay_online' => 0, 'start_at' => '2027-04-01 10:00:00', 'service_name' => 'Masáž',
        ];
        $p->forBookingDue($b);
        $b['discount'] = 10;
        $out = (array) $p->forBookingDue($b);
        self::assertSame(40.0, $out['amount']);
        self::assertCount(1, $p->forBooking(1), 'existujúca čakajúca platba sa upraví, nie vytvorí nová');
    }

    public function testSignReturnsTwentyCharHmac(): void
    {
        $p = (new TestKernel())->kernel->get(Payments::class);
        $expected = substr(hash_hmac('sha256', 'rzv-pay-5', 'test-secret'), 0, 20);
        self::assertSame($expected, $p->sign(5));
        self::assertSame(20, strlen($p->sign(5)));
    }

    /**
     * @dataProvider databases
     */
    public function testSetProviderRefAndCancelPending(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => 1, 'method' => 'stripe', 'amount' => 10]);
        $p->setProviderRef($id, 'cs_test_1');
        self::assertSame('cs_test_1', ((array) $p->get($id))['provider_ref']);

        $p->cancelPendingForBooking(1);
        self::assertSame('cancelled', ((array) $p->get($id))['status']);

        $vid = $p->create(['voucher_id' => 9, 'method' => 'pending', 'amount' => 1]);
        $p->cancelPendingForVoucher(9);
        self::assertSame('cancelled', ((array) $p->get($vid))['status']);
    }

    /**
     * @dataProvider databases
     */
    public function testCronCancelsExpiredAwaitingBookingsAndTheirPendingPayments(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $sid = Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        $cid = Fixtures::insert($db, 'customers', ['email' => 'jana@example.com']);
        $bid = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cid, 'service_id' => $sid, 'status' => 'awaiting_payment',
            'expires_at' => '2020-01-01 00:00:00',
        ]);
        $p  = $t->kernel->get(Payments::class);
        $id = $p->create(['booking_id' => $bid, 'method' => 'pending', 'amount' => 10]);

        $p->cron();

        self::assertSame('cancelled', ((array) $t->kernel->get(Booking::class)->get($bid))['status']);
        self::assertSame('cancelled', ((array) $p->get($id))['status']);
    }

    public function testEmailTextEmptyWhenNoInstructions(): void
    {
        $p = (new TestKernel())->kernel->get(Payments::class);
        self::assertSame('', $p->emailText(null));
    }

    /**
     * @dataProvider databases
     */
    public function testEmailTextWithIbanAndOnlineLink(string $driver): void
    {
        $t = $this->kernel($driver, [
            'qr_enabled' => true, 'iban' => 'SK8975000000000012345671', 'online_enabled' => true,
            'stripe_secret' => 'sk_test_abc123', 'tpl_payment_text' => 'IBAN {iban} VS {vs}',
        ]);
        $p   = $t->kernel->get(Payments::class);
        $id  = $p->create(['booking_id' => 1, 'method' => 'pending', 'amount' => 10]);
        $row = (array) $p->get($id);
        $ins = $p->instructions($row, 'Poznámka', null);
        $txt = $p->emailText($ins);
        self::assertStringContainsString('IBAN SK89 7500 0000 0000 1234 5671', $txt);
        self::assertStringContainsString('Pay by card online:', $txt);
    }
}
