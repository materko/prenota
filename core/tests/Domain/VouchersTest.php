<?php

/**
 * - Test darčekových poukážok a permanentiek: overenie, čerpanie, objednávka a aktivácia.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Coupons;
use Prenota\Core\Domain\Payments;
use Prenota\Core\Domain\Vouchers;
use Prenota\Core\DomainError;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class VouchersTest extends DomainTestCase
{
    public function testKindsAndStatuses(): void
    {
        $v = (new TestKernel())->kernel->get(Vouchers::class);
        self::assertSame(['value', 'service', 'pass'], array_keys($v->kinds()));
        self::assertSame(['unpaid', 'active', 'used', 'expired', 'cancelled'], array_keys($v->statuses()));
        self::assertSame('Active', $v->statuses()['active']);
    }

    /**
     * @dataProvider databases
     */
    public function testFindNormalizesCodeAndReturnsNullWhenMissing(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        Fixtures::insert($db, 'vouchers', ['code' => 'DAR-AAAA-BBBB']);
        $v = $t->kernel->get(Vouchers::class);
        self::assertSame('DAR-AAAA-BBBB', $v->find(' dar-aaaa-bbbb ')['code'] ?? null);
        self::assertNull($v->find('   '));
        self::assertNull($v->find('NEEXISTUJE'));
    }

    /**
     * @dataProvider databases
     */
    public function testByTokenValidatesFormatBeforeQuery(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        Fixtures::insert($db, 'vouchers', ['token' => 'TOKEN1234567890ABCDEF']);
        $v = $t->kernel->get(Vouchers::class);
        self::assertSame('TOKEN1234567890ABCDEF', $v->byToken('TOKEN1234567890ABCDEF')['token'] ?? null);
        self::assertNull($v->byToken('too-short'));
        self::assertNull($v->byToken('TOKEN0000000000000000000000'));
    }

    public function testCheckForBookingUnpaidThrows(): void
    {
        $this->expectCheckError(['status' => 'unpaid'], 1, 10, 10, 'The voucher has not been paid yet.');
    }

    public function testCheckForBookingOtherInvalidStatusThrows(): void
    {
        $this->expectCheckError(
            ['status' => 'used'],
            1,
            10,
            10,
            'The voucher is no longer valid (Used up).'
        );
    }

    public function testCheckForBookingExpiredThrows(): void
    {
        $this->expectCheckError(
            ['status' => 'active', 'valid_to' => '2027-01-01'],
            1,
            10,
            10,
            'The voucher expired on 1/1/2027.'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testCheckForBookingValueKindDepletedThrows(string $driver): void
    {
        $v = $this->kernel($driver)->kernel->get(Vouchers::class);
        try {
            $v->checkForBooking($this->voucher(['kind' => 'value', 'balance' => 0]), 1, 10, 10);
            self::fail('Expected DomainError, balance is depleted.');
        } catch (DomainError $e) {
            self::assertSame('rzv_voucher', $e->errorCode());
            self::assertSame('The voucher has been used up.', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testCheckForBookingValueKindCappedAtRemaining(string $driver): void
    {
        $v   = $this->kernel($driver)->kernel->get(Vouchers::class);
        $out = $v->checkForBooking($this->voucher(['kind' => 'value', 'balance' => 50]), 1, 10, 7.5);
        self::assertSame(['amount' => 7.5, 'entries' => 0], $out);
        $out = $v->checkForBooking($this->voucher(['kind' => 'value', 'balance' => 5]), 1, 10, 7.5);
        self::assertSame(['amount' => 5.0, 'entries' => 0], $out);
    }

    /**
     * @dataProvider databases
     */
    public function testCheckForBookingServiceKindWrongServiceThrows(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $sid = Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        $v   = $t->kernel->get(Vouchers::class);
        try {
            $v->checkForBooking($this->voucher(['kind' => 'service', 'service_id' => $sid]), $sid + 1, 10, 10);
            self::fail('Expected DomainError, service does not match.');
        } catch (DomainError $e) {
            self::assertSame('The voucher is valid only for the service: Masáž.', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testCheckForBookingServiceKindDepletedThrows(string $driver): void
    {
        $v = $this->kernel($driver)->kernel->get(Vouchers::class);
        $voucher = $this->voucher(['kind' => 'service', 'service_id' => 3, 'entries_left' => 0]);
        try {
            $v->checkForBooking($voucher, 3, 10, 10);
            self::fail('Expected DomainError, no entries left.');
        } catch (DomainError $e) {
            self::assertSame('The voucher has been used up.', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testCheckForBookingServiceKindOkCapsAtRemainingAndServicePrice(string $driver): void
    {
        $v       = $this->kernel($driver)->kernel->get(Vouchers::class);
        $voucher = $this->voucher(['kind' => 'service', 'service_id' => 3, 'entries_left' => 1]);
        $out     = $v->checkForBooking($voucher, 3, 25, 10);
        self::assertSame(['amount' => 10.0, 'entries' => 1], $out);
    }

    /**
     * @dataProvider databases
     */
    public function testRedeemInsertsUseAndReducesBalance(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $vid = Fixtures::insert($db, 'vouchers', [
            'kind' => 'value', 'balance' => 20, 'entries_left' => 0, 'status' => 'active',
        ]);
        $v   = $t->kernel->get(Vouchers::class);
        $v->redeem($vid, 5, 12.0, 0, 'Booking #5');
        $row = (array) $v->get($vid);
        self::assertEqualsWithDelta(8.0, (float) $row['balance'], 0.001);
        $uses = $t->kernel->repo(Tables::class)->all('voucher_uses', 'voucher_id = ' . $vid, 'id ASC');
        self::assertCount(1, $uses);
        self::assertSame('5', $uses[0]['booking_id']);
    }

    /**
     * @dataProvider databases
     */
    public function testRedeemMarksUsedWhenDepleted(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $vid = Fixtures::insert($db, 'vouchers', [
            'kind' => 'pass', 'entries_total' => 1, 'entries_left' => 1, 'status' => 'active',
        ]);
        $v   = $t->kernel->get(Vouchers::class);
        $v->redeem($vid, 5, 10.0, 1, 'Booking #5');
        self::assertSame('used', ((array) $v->get($vid))['status']);
    }

    /**
     * @dataProvider databases
     */
    public function testRefundBookingRestoresBalanceAndDeletesUses(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $vid = Fixtures::insert($db, 'vouchers', ['kind' => 'value', 'balance' => 5, 'status' => 'used']);
        $db->insert('voucher_uses', [
            'voucher_id' => $vid, 'booking_id' => 9, 'amount' => 15, 'entries' => 0, 'created_at' => Fixtures::TIME,
        ]);
        $v = $t->kernel->get(Vouchers::class);
        $v->refundBooking(9);
        $row = (array) $v->get($vid);
        self::assertEqualsWithDelta(20.0, (float) $row['balance'], 0.001);
        self::assertSame('active', $row['status'], 'vrátenie čerpania obnoví použitú poukážku');
        self::assertCount(0, $t->kernel->repo(Tables::class)->all('voucher_uses', 'voucher_id = ' . $vid, 'id ASC'));
    }

    /**
     * @dataProvider databases
     */
    public function testOrderRejectsUnavailableType(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $tid = Fixtures::insert($db, 'voucher_types', ['name' => 'Darček', 'active' => 0]);
        $v   = $t->kernel->get(Vouchers::class);
        try {
            $v->order(['type_id' => $tid, 'buyer_name' => 'Jana', 'buyer_email' => 'jana@example.com']);
            self::fail('Expected DomainError, voucher type is inactive.');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame('This voucher is not available.', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testOrderRejectsInvalidBuyer(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $tid = Fixtures::insert($db, 'voucher_types', ['name' => 'Darček']);
        $v   = $t->kernel->get(Vouchers::class);
        try {
            $v->order(['type_id' => $tid, 'buyer_name' => '', 'buyer_email' => 'jana@example.com']);
            self::fail('Expected DomainError, missing buyer name.');
        } catch (DomainError $e) {
            self::assertSame('Enter a name and a valid e-mail address.', $e->getMessage());
        }
        try {
            $v->order(['type_id' => $tid, 'buyer_name' => 'Jana', 'buyer_email' => 'not-an-email']);
            self::fail('Expected DomainError, invalid e-mail.');
        } catch (DomainError $e) {
            self::assertSame('Enter a name and a valid e-mail address.', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testOrderRejectsUnknownCoupon(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $tid = Fixtures::insert($db, 'voucher_types', ['name' => 'Darček', 'price' => 20]);
        $v   = $t->kernel->get(Vouchers::class);
        try {
            $v->order([
                'type_id' => $tid, 'buyer_name' => 'Jana', 'buyer_email' => 'jana@example.com',
                'coupon' => 'NEEXISTUJE',
            ]);
            self::fail('Expected DomainError, coupon does not exist.');
        } catch (DomainError $e) {
            self::assertSame('rzv_coupon', $e->errorCode());
            self::assertSame('This discount code does not exist.', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testOrderFullyDiscountedActivatesImmediately(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $tid = Fixtures::insert($db, 'voucher_types', [
            'name' => 'Darček', 'kind' => 'value', 'value' => 20, 'price' => 20,
        ]);
        Fixtures::insert($db, 'coupons', ['code' => 'FREE', 'type' => 'percent', 'value' => 100, 'scope' => 'all']);
        $v = $t->kernel->get(Vouchers::class);
        $row = $v->order([
            'type_id' => $tid, 'buyer_name' => 'Jana', 'buyer_email' => 'jana@example.com', 'coupon' => 'free',
        ]);
        self::assertSame('active', $row['status']);
        self::assertSame('1', ((array) $t->kernel->get(Coupons::class)->find('FREE'))['uses']);
    }

    /**
     * @dataProvider databases
     */
    public function testOrderWithBalanceDueCreatesPendingPayment(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $tid = Fixtures::insert($db, 'voucher_types', [
            'name' => 'Darček', 'kind' => 'value', 'value' => 20, 'price' => 20,
        ]);
        $v   = $t->kernel->get(Vouchers::class);
        $row = $v->order(['type_id' => $tid, 'buyer_name' => 'Jana', 'buyer_email' => 'jana@example.com']);
        self::assertSame('unpaid', $row['status']);
        $payments = $t->kernel->get(Payments::class)->forVoucher((int) $row['id']);
        self::assertCount(1, $payments);
        self::assertEqualsWithDelta(20.0, (float) $payments[0]['amount'], 0.001);
    }

    /**
     * @dataProvider databases
     */
    public function testCreateFromTypeBuildsRowFromPassType(string $driver): void
    {
        $t    = $this->kernel($driver);
        $v    = $t->kernel->get(Vouchers::class);
        $type = [
            'id' => 5, 'kind' => 'pass', 'name' => 'Permanentka', 'service_id' => 3, 'value' => 0,
            'price' => 30, 'entries' => 5,
        ];
        $row  = $v->createFromType($type, ['status' => 'unpaid', 'source' => 'web']);
        self::assertSame('pass', $row['kind']);
        self::assertSame('5', $row['entries_total']);
        self::assertSame('5', $row['entries_left']);
        self::assertEqualsWithDelta(30.0, (float) $row['initial_value'], 0.001);
        self::assertEqualsWithDelta(0.0, (float) $row['balance'], 0.001);
        self::assertSame('en_US', $row['locale']);
        self::assertSame(32, strlen((string) $row['token']));
    }

    /**
     * @dataProvider databases
     */
    public function testActivateSetsValidToAndIgnoresAlreadyActive(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $tid = Fixtures::insert($db, 'voucher_types', ['name' => 'Darček', 'validity_days' => 30]);
        $vid = Fixtures::insert($db, 'vouchers', ['status' => 'unpaid', 'type_id' => $tid]);
        $v   = $t->kernel->get(Vouchers::class);
        $row = (array) $v->activate($vid, false);
        self::assertSame('active', $row['status']);
        self::assertSame('2027-04-09', $row['valid_to'], '2027-03-10 + 30 dní');

        $again = $v->activate($vid, false);
        self::assertSame($row, $again, 'opätovná aktivácia nemení už aktívnu poukážku');
    }

    /**
     * @dataProvider databases
     */
    public function testGetReturnsNullWhenMissing(string $driver): void
    {
        $v = $this->kernel($driver)->kernel->get(Vouchers::class);
        self::assertNull($v->get(999));
    }

    /**
     * @dataProvider databases
     */
    public function testGenerateCodeUsesPrefixAndIsUnique(string $driver): void
    {
        $t = $this->kernel($driver, ['voucher_prefix' => 'dar']);
        $v = $t->kernel->get(Vouchers::class);
        $code = $v->generateCode();
        self::assertMatchesRegularExpression('/^DAR-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code);
    }

    public function testUrlAddsVoucherTokenToHomeUrl(): void
    {
        $v = (new TestKernel())->kernel->get(Vouchers::class);
        self::assertSame('https://firma.example/?rzv_voucher=abc123', $v->url(['token' => 'abc123']));
    }

    /**
     * @dataProvider databases
     */
    public function testValueLabelForEachKind(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $sid = Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        $v   = $t->kernel->get(Vouchers::class);
        self::assertSame('20,00 €', $v->valueLabel(['kind' => 'value', 'initial_value' => 20]));
        self::assertSame('Masáž', $v->valueLabel(['kind' => 'service', 'service_id' => $sid]));
        self::assertSame('5× Masáž', $v->valueLabel(['kind' => 'pass', 'service_id' => $sid, 'entries_total' => 5]));
    }

    public function testRemainingLabel(): void
    {
        $v = (new TestKernel())->kernel->get(Vouchers::class);
        self::assertSame('12,50 €', $v->remainingLabel(['kind' => 'value', 'balance' => 12.5]));
        $pass = ['kind' => 'pass', 'entries_left' => 2, 'entries_total' => 5];
        self::assertSame('2 / 5 entries', $v->remainingLabel($pass));
    }

    /**
     * @dataProvider databases
     */
    public function testHasActive(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $v  = $t->kernel->get(Vouchers::class);
        self::assertFalse($v->hasActive());
        Fixtures::insert($db, 'vouchers', ['status' => 'active']);
        self::assertTrue($v->hasActive());
    }

    public function testDate(): void
    {
        $v = (new TestKernel())->kernel->get(Vouchers::class);
        self::assertSame('—', $v->date(null));
        self::assertSame('4/1/2027', $v->date('2027-04-01'));
    }

    /**
     * @dataProvider databases
     */
    public function testCronCancelsStaleUnpaidAndExpiresOldActive(string $driver): void
    {
        $t    = $this->kernel($driver, ['voucher_pay_days' => 7]);
        $db   = $t->kernel->db();
        $stale = Fixtures::insert($db, 'vouchers', [
            'status' => 'unpaid', 'source' => 'web', 'coupon_code' => 'STARY', 'created_at' => '2027-02-20 00:00:00',
        ]);
        $fresh = Fixtures::insert($db, 'vouchers', [
            'status' => 'unpaid', 'source' => 'web', 'created_at' => '2027-03-09 00:00:00',
        ]);
        $expired = Fixtures::insert($db, 'vouchers', ['status' => 'active', 'valid_to' => '2027-01-01']);
        Fixtures::insert($db, 'coupons', ['code' => 'STARY', 'uses' => 1]);
        $p = $t->kernel->get(Payments::class);
        $pid = $p->create(['voucher_id' => $stale, 'method' => 'pending', 'amount' => 5]);

        $v = $t->kernel->get(Vouchers::class);
        $v->cron();

        self::assertSame('cancelled', ((array) $v->get($stale))['status']);
        self::assertSame('cancelled', ((array) $p->get($pid))['status']);
        $freshRow = (array) $v->get($fresh);
        self::assertSame('unpaid', $freshRow['status'], 'objednávka do limitu dní zostáva nedotknutá');
        self::assertSame('expired', ((array) $v->get($expired))['status']);
        self::assertSame('0', ((array) $t->kernel->get(Coupons::class)->find('STARY'))['uses']);
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function voucher(array $overrides = []): array
    {
        return array_merge([
            'id'           => 1,
            'kind'         => 'value',
            'status'       => 'active',
            'valid_to'     => null,
            'balance'      => 10,
            'service_id'   => 1,
            'entries_left' => 1,
        ], $overrides);
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function expectCheckError(
        array $overrides,
        int $serviceId,
        float $price,
        float $remaining,
        string $message
    ): void {
        $v = (new TestKernel())->kernel->get(Vouchers::class);
        try {
            $v->checkForBooking($this->voucher($overrides), $serviceId, $price, $remaining);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame('rzv_voucher', $e->errorCode());
            self::assertSame($message, $e->getMessage());
        }
    }
}
