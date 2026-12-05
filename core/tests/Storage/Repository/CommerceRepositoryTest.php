<?php

/**
 * - Test SQL administrácie zľavových kódov, poukážok a platieb.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\CommerceRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class CommerceRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testCodeTakenAndExists(string $driver): void
    {
        $db       = $this->connect($driver);
        $r        = new CommerceRepository($db);
        $couponId = Fixtures::insert($db, 'coupons', ['code' => 'LETO']);
        Fixtures::insert($db, 'vouchers', ['code' => 'DAR10']);

        self::assertTrue($r->codeTaken('coupons', 'LETO', 0));
        self::assertFalse($r->codeTaken('coupons', 'LETO', $couponId), 'vlastné ID sa vylúči');
        self::assertTrue($r->codeExistsIn('vouchers', 'DAR10'));
        self::assertFalse($r->codeExistsIn('vouchers', 'ZIMA'));
    }

    /**
     * @dataProvider databases
     */
    public function testVoucherUses(string $driver): void
    {
        $db        = $this->connect($driver);
        $r         = new CommerceRepository($db);
        $voucherId = Fixtures::insert($db, 'vouchers', ['code' => 'DAR20']);
        Fixtures::insert($db, 'voucher_uses', ['voucher_id' => $voucherId, 'note' => 'prvé čerpanie']);
        Fixtures::insert($db, 'voucher_uses', ['voucher_id' => $voucherId, 'note' => 'druhé čerpanie']);
        Fixtures::insert($db, 'voucher_uses', ['voucher_id' => $voucherId + 1000, 'note' => 'iná poukážka']);

        self::assertSame(['prvé čerpanie', 'druhé čerpanie'], array_column($r->voucherUses($voucherId), 'note'));
    }

    /**
     * @dataProvider databases
     */
    public function testPaymentsListAndSum(string $driver): void
    {
        $db       = $this->connect($driver);
        $r        = new CommerceRepository($db);
        $customer = Fixtures::insert($db, 'customers', ['first_name' => 'Jana', 'last_name' => 'Nová']);
        $service  = Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        $booking  = Fixtures::insert($db, 'bookings', ['customer_id' => $customer, 'service_id' => $service]);
        Fixtures::insert($db, 'payments', [
            'booking_id' => $booking, 'method' => 'card', 'status' => 'paid',
            'amount' => 20, 'paid_at' => '2027-01-15 10:00:00',
        ]);
        Fixtures::insert($db, 'payments', [
            'booking_id' => $booking, 'method' => 'cash', 'status' => 'pending', 'amount' => 5,
        ]);
        Fixtures::insert($db, 'payments', [
            'booking_id' => $booking, 'method' => 'cash', 'status' => 'cancelled', 'amount' => 99,
        ]);

        self::assertCount(2, $r->payments(''), 'bez zrušenej platby');
        $paid = $r->payments('paid');
        self::assertCount(1, $paid);
        self::assertSame('Jana Nová', $paid[0]['customer'] ?? null);

        self::assertSame(20.0, $r->paymentsPaidSince('2027-01-01'));
        self::assertSame(0.0, $r->paymentsPaidSince('2027-02-01'));
    }
}
