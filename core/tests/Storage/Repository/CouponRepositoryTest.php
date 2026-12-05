<?php

/**
 * - Test SQL zľavových kódov.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\CouponRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class CouponRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testFindAndUses(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new CouponRepository($db);
        Fixtures::insert($db, 'coupons', ['code' => 'LETO', 'uses' => 1]);
        self::assertSame('LETO', $r->findByCode('LETO')['code'] ?? null);
        self::assertNull($r->findByCode('ZIMA'));

        $r->addUses('LETO', 2);
        self::assertSame('3', $r->findByCode('LETO')['uses'] ?? null);
        $r->addUses('LETO', -10);
        self::assertSame('0', $r->findByCode('LETO')['uses'] ?? null, 'nikdy pod nulu');
    }

    /**
     * @dataProvider databases
     */
    public function testCustomerUses(string $driver): void
    {
        $db   = $this->connect($driver);
        $r    = new CouponRepository($db);
        $jana = Fixtures::insert($db, 'customers', ['email' => 'jana@example.test']);
        $iny  = Fixtures::insert($db, 'customers', ['email' => 'iny@example.test']);
        $book = fn (int $c, string $status, string $code) => Fixtures::insert($db, 'bookings', [
            'customer_id' => $c, 'status' => $status, 'coupon_code' => $code,
        ]);
        $book($jana, 'confirmed', 'LETO');
        $book($jana, 'cancelled', 'LETO');
        $book($jana, 'pending', 'ZIMA');
        $book($iny, 'confirmed', 'LETO');
        $voucher = ['buyer_email' => 'jana@example.test', 'coupon_code' => 'LETO', 'status' => 'active'];
        Fixtures::insert($db, 'vouchers', $voucher);
        Fixtures::insert($db, 'vouchers', ['status' => 'cancelled'] + $voucher);
        self::assertSame(2, $r->customerUses('LETO', 'jana@example.test'), '1 rezervácia + 1 poukážka, bez zrušených');
        self::assertSame(1, $r->customerUses('LETO', 'iny@example.test'));
        self::assertSame(0, $r->customerUses('LETO', 'nikto@example.test'));
    }

    /**
     * @dataProvider databases
     */
    public function testHasActiveExcluding(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new CouponRepository($db);
        self::assertFalse($r->hasActiveExcluding('vouchers'));

        Fixtures::insert($db, 'coupons', ['code' => 'LEN-POUKAZKY', 'active' => 1, 'scope' => 'vouchers']);
        self::assertFalse($r->hasActiveExcluding('vouchers'), 'kód platí len na poukážky');
        self::assertTrue($r->hasActiveExcluding('bookings'));

        Fixtures::insert($db, 'coupons', ['code' => 'VSADE', 'active' => 1, 'scope' => 'all']);
        self::assertTrue($r->hasActiveExcluding('vouchers'));

        Fixtures::insert($db, 'coupons', ['code' => 'NEAKTIVNY', 'active' => 0, 'scope' => 'bookings']);
        self::assertTrue($r->hasActiveExcluding('vouchers'), 'neaktívny kód nepočítame, VSADE je aktívny');
    }
}
