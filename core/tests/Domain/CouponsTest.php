<?php

/**
 * - Test overenia zľavového kódu, výpočtu zľavy a evidencie použitia.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\DomainError;
use Prenota\Core\Domain\Coupons;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class CouponsTest extends DomainTestCase
{
    public function testTypesAndScopes(): void
    {
        $c = (new TestKernel())->kernel->get(Coupons::class);
        self::assertSame(['percent', 'fixed'], array_keys($c->types()));
        self::assertSame('Percentage', $c->types()['percent']);
        self::assertSame(['all', 'bookings', 'vouchers'], array_keys($c->scopes()));
        self::assertSame('Bookings only', $c->scopes()['bookings']);
    }

    public function testNormalize(): void
    {
        $c = (new TestKernel())->kernel->get(Coupons::class);
        self::assertSame('LETO2027', $c->normalize(' leto 2027 '));
    }

    /**
     * @dataProvider databases
     */
    public function testFindNormalizesCodeAndReturnsNullWhenEmpty(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        Fixtures::insert($db, 'coupons', ['code' => 'LETO']);
        $c = $t->kernel->get(Coupons::class);
        self::assertSame('LETO', $c->find(' leto ')['code'] ?? null);
        self::assertNull($c->find('   '));
        self::assertNull($c->find('NEEXISTUJE'));
    }

    public function testDiscountInactiveThrows(): void
    {
        $this->expectDiscountError(['active' => 0], 'bookings', 10, 0, '', 'Discount code is not valid.');
    }

    public function testDiscountWrongScopeThrows(): void
    {
        $this->expectDiscountError(
            ['scope' => 'vouchers'],
            'bookings',
            10,
            0,
            '',
            'This code is valid only for buying vouchers.'
        );
        $this->expectDiscountError(
            ['scope' => 'bookings'],
            'vouchers',
            10,
            0,
            '',
            'This code is valid only for bookings.'
        );
    }

    public function testDiscountExpiredThrows(): void
    {
        $this->expectDiscountError(['valid_from' => '2027-04-01'], 'all', 10, 0, '', 'The discount code has expired.');
        $this->expectDiscountError(['valid_to' => '2027-01-01'], 'all', 10, 0, '', 'The discount code has expired.');
    }

    public function testDiscountMaxUsesReachedThrows(): void
    {
        $this->expectDiscountError(
            ['max_uses' => 5, 'uses' => 5],
            'all',
            10,
            0,
            '',
            'The discount code has already been used up.'
        );
    }

    public function testDiscountBelowMinAmountThrows(): void
    {
        $this->expectDiscountError(
            ['min_amount' => 100],
            'all',
            50,
            0,
            '',
            'The discount code is valid from an amount of 100,00 €.'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testDiscountServiceRestriction(string $driver): void
    {
        $t    = $this->kernel($driver);
        $db   = $t->kernel->db();
        $cid  = Fixtures::insert($db, 'coupons', ['code' => 'SLUZBA', 'scope' => 'all', 'value' => 50]);
        $db->insert('coupon_service', ['coupon_id' => $cid, 'service_id' => 1]);
        $c       = $t->kernel->get(Coupons::class);
        $coupon  = $this->coupon(['id' => $cid, 'scope' => 'all', 'value' => 50]);
        try {
            $c->discount($coupon, 'bookings', 10, 2);
            self::fail('Expected DomainError for a service outside the coupon restriction.');
        } catch (DomainError $e) {
            self::assertSame('rzv_coupon', $e->errorCode());
            self::assertSame('The discount code is not valid for the selected service.', $e->getMessage());
        }
        self::assertSame(5.0, $c->discount($coupon, 'bookings', 10, 1), 'service 1 is allowed');
    }

    /**
     * @dataProvider databases
     */
    public function testDiscountPerCustomerLimit(string $driver): void
    {
        $t    = $this->kernel($driver);
        $db   = $t->kernel->db();
        $cust = Fixtures::insert($db, 'customers', ['email' => 'jana@example.com']);
        Fixtures::insert($db, 'bookings', ['customer_id' => $cust, 'status' => 'confirmed', 'coupon_code' => 'RAZ']);
        $c      = $t->kernel->get(Coupons::class);
        $coupon = $this->coupon(['code' => 'RAZ', 'per_customer' => 1]);
        try {
            $c->discount($coupon, 'bookings', 10, 0, 'jana@example.com');
            self::fail('Expected DomainError, customer already used the code.');
        } catch (DomainError $e) {
            self::assertSame('You have already used this discount code.', $e->getMessage());
        }
        self::assertSame(1.0, $c->discount($coupon, 'bookings', 10, 0, 'iny@example.com'));
    }

    public function testDiscountPercentCalculationClampedToAmount(): void
    {
        $k = (new TestKernel())->kernel;
        $c = $k->get(Coupons::class);
        self::assertSame(5.0, $c->discount($this->coupon(['type' => 'percent', 'value' => 50]), 'all', 10));
        self::assertSame(
            10.0,
            $c->discount($this->coupon(['type' => 'fixed', 'value' => 1000]), 'all', 10),
            'clamped to the amount'
        );
        self::assertSame(
            0.0,
            $c->discount($this->coupon(['type' => 'fixed', 'value' => -5]), 'all', 10),
            'never negative'
        );
    }

    public function testCountUseIgnoresEmptyCodeAndDelegatesOtherwise(): void
    {
        // Prázdna databáza bez schémy: chýbajúca tabuľka by pri reálnom volaní vyhodila výnimku.
        $this->expectNotToPerformAssertions();
        $k = (new TestKernel())->kernel;
        $c = $k->get(Coupons::class);
        $c->countUse('');
    }

    /**
     * @dataProvider databases
     */
    public function testCountUseDelegatesToRepository(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        Fixtures::insert($db, 'coupons', ['code' => 'LETO', 'uses' => 1]);
        $c = $t->kernel->get(Coupons::class);
        $c->countUse('LETO', 2);
        self::assertSame('3', $c->find('LETO')['uses'] ?? null);
        $c->countUse('LETO', -10);
        self::assertSame('0', $c->find('LETO')['uses'] ?? null, 'nikdy pod nulu');
    }

    public function testLabelPercentAndFixed(): void
    {
        $c = (new TestKernel())->kernel->get(Coupons::class);
        self::assertSame('10 %', $c->label($this->coupon(['type' => 'percent', 'value' => 10])));
        self::assertSame('12,5 %', $c->label($this->coupon(['type' => 'percent', 'value' => 12.5])));
        self::assertSame('5,00 €', $c->label($this->coupon(['type' => 'fixed', 'value' => 5])));
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function expectDiscountError(
        array $overrides,
        string $scope,
        float $amount,
        int $serviceId,
        string $email,
        string $message
    ): void {
        $c = (new TestKernel())->kernel->get(Coupons::class);
        try {
            $c->discount($this->coupon($overrides), $scope, $amount, $serviceId, $email);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame('rzv_coupon', $e->errorCode());
            self::assertSame($message, $e->getMessage());
            self::assertNull($e->status());
        }
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function coupon(array $overrides = []): array
    {
        return array_merge([
            'id'           => 1,
            'code'         => 'TEST',
            'type'         => 'percent',
            'value'        => 10,
            'scope'        => 'all',
            'valid_from'   => null,
            'valid_to'     => null,
            'max_uses'     => null,
            'uses'         => 0,
            'per_customer' => null,
            'min_amount'   => 0,
            'active'       => 1,
        ], $overrides);
    }
}
