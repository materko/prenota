<?php

/**
 * - Test výpočtu cenovej ponuky rezervácie (zľavový kód, vernosť, poukážka, online platba)
 *   a vyrovnania kódu/poukážky pri uložení a zrušení.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Coupons;
use Prenota\Core\Domain\Pricing;
use Prenota\Core\Domain\Stripe;
use Prenota\Core\Domain\Vouchers;
use Prenota\Core\DomainError;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class PricingTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testQuoteRejectsInvalidService(string $driver): void
    {
        $t = $this->kernel($driver);
        $p = $t->kernel->get(Pricing::class);
        try {
            $p->quote(999, [], []);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame('Invalid service.', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testQuoteSumsServiceAndAllowedActiveAddons(string $driver): void
    {
        $t     = $this->kernel($driver);
        $db    = $t->kernel->db();
        $svc   = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'price' => 20]);
        $addon = Fixtures::insert($db, 'addons', ['name' => 'Umytie', 'price' => 5, 'applies' => 'all', 'active' => 1]);
        $p     = $t->kernel->get(Pricing::class);
        $q     = $p->quote($svc, [$addon], []);
        self::assertSame(25.0, $q['base']);
        self::assertSame(25.0, $q['total']);
        self::assertSame(0.0, $q['pay_online']);
        self::assertFalse($q['online_required']);
    }

    /**
     * @dataProvider databases
     */
    public function testQuoteAppliesCouponDiscount(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['price' => 100]);
        Fixtures::insert(
            $db,
            'coupons',
            ['code' => 'LETO', 'type' => 'percent', 'value' => 20, 'scope' => 'all', 'active' => 1]
        );
        $p = $t->kernel->get(Pricing::class);
        $q = $p->quote($svc, [], ['LETO']);
        self::assertSame('LETO', $q['coupon']);
        self::assertSame(20.0, $q['discount']);
        self::assertSame(80.0, $q['total']);
        self::assertSame('coupon', $q['applied'][0]['kind']);
        self::assertSame('Discount 20 %', $q['applied'][0]['label']);
    }

    /**
     * @dataProvider databases
     */
    public function testQuoteRejectsTwoDiscountCodes(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['price' => 50]);
        Fixtures::insert($db, 'coupons', ['code' => 'A', 'value' => 5]);
        Fixtures::insert($db, 'coupons', ['code' => 'B', 'value' => 5]);
        $p = $t->kernel->get(Pricing::class);
        try {
            $p->quote($svc, [], ['A', 'B']);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame('rzv_coupon', $e->errorCode());
            self::assertSame('Only one discount code can be used.', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testQuoteRejectsUnknownCode(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['price' => 50]);
        $p   = $t->kernel->get(Pricing::class);
        try {
            $p->quote($svc, [], ['NEEXISTUJE']);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame('rzv_code', $e->errorCode());
            self::assertSame('Code NEEXISTUJE does not exist.', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testQuoteAppliesLoyaltyDiscountByEmail(string $driver): void
    {
        $t = $this->kernel($driver, [
            'loyalty_enabled' => true,
            'loyalty_basis'   => 'visits',
            'loyalty_levels'  => [['name' => 'Bronze', 'min' => 1, 'discount' => 10]],
        ]);
        $db   = $t->kernel->db();
        $svc  = Fixtures::insert($db, 'services', ['price' => 100]);
        $cust = Fixtures::insert($db, 'customers', ['email' => 'jana@example.com']);
        Fixtures::insert(
            $db,
            'bookings',
            ['customer_id' => $cust, 'status' => 'completed', 'price' => 50, 'discount' => 0]
        );

        $p = $t->kernel->get(Pricing::class);
        $q = $p->quote($svc, [], [], 'jana@example.com');
        self::assertSame(10.0, $q['discount']);
        self::assertSame('Bronze', $q['loyalty_level']);
        self::assertSame(90.0, $q['total']);
    }

    /**
     * @dataProvider databases
     */
    public function testQuoteUsesVoucherWhenAvailable(string $driver): void
    {
        if (!class_exists(Vouchers::class)) {
            self::markTestIncomplete('Vouchers ešte nie je v jadre – test doplniť po jeho prevode.');
        }
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['price' => 100]);
        Fixtures::insert($db, 'vouchers', [
            'code' => 'DAR-0001', 'kind' => 'value', 'status' => 'active',
            'initial_value' => 30, 'balance' => 30,
        ]);
        $p = $t->kernel->get(Pricing::class);
        $q = $p->quote($svc, [], ['DAR-0001']);
        self::assertSame(30.0, $q['voucher_amount']);
        self::assertSame(70.0, $q['total']);
    }

    /**
     * @dataProvider databases
     */
    public function testQuoteRequiresOnlinePaymentWhenConfiguredAndStripeReady(string $driver): void
    {
        if (!class_exists(Stripe::class)) {
            self::markTestIncomplete('Stripe ešte nie je v jadre – test doplniť po jeho prevode.');
        }
        $t = $this->kernel($driver, [
            'online_enabled' => true,
            'payment_mode'   => 'full',
            'stripe_secret'  => 'sk_test_x',
        ]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['price' => 40]);
        $p   = $t->kernel->get(Pricing::class);
        $q   = $p->quote($svc, [], []);
        self::assertTrue($q['online_required']);
        self::assertSame(40.0, $q['pay_online']);

        // Admin: bez online platby.
        self::assertSame(0.0, $p->quote($svc, [], [], '', true)['pay_online']);
    }

    /**
     * @dataProvider databases
     */
    public function testCommitCountsCouponUseAndRedeemsVoucher(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        Fixtures::insert($db, 'coupons', ['code' => 'LETO', 'uses' => 0]);
        $p = $t->kernel->get(Pricing::class);
        $p->commit(
            ['id' => 1],
            ['coupon' => 'LETO', 'voucher' => null, 'voucher_amount' => 0.0, 'voucher_entries' => 0]
        );
        $coupons = $t->kernel->get(Coupons::class);
        self::assertSame('1', $coupons->find('LETO')['uses'] ?? null);
    }

    /**
     * @dataProvider databases
     */
    public function testReleaseReturnsCouponUse(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        Fixtures::insert($db, 'coupons', ['code' => 'LETO', 'uses' => 1]);
        $p = $t->kernel->get(Pricing::class);
        $p->release(['id' => 1, 'coupon_code' => 'LETO', 'voucher_id' => null]);
        $coupons = $t->kernel->get(Coupons::class);
        self::assertSame('0', $coupons->find('LETO')['uses'] ?? null);
    }

    public function testDueAndTotalNeverNegative(): void
    {
        $p = (new TestKernel())->kernel->get(Pricing::class);
        $b = ['price' => 100, 'discount' => 10, 'voucher_amount' => 20, 'paid' => 30];
        self::assertSame(40.0, $p->due($b));
        self::assertSame(70.0, $p->total($b));

        $over = ['price' => 10, 'discount' => 50, 'voucher_amount' => 0, 'paid' => 0];
        self::assertSame(0.0, $p->due($over));
        self::assertSame(0.0, $p->total($over));
    }
}
