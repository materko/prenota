<?php

/**
 * - Test SQL poukážok a ich čerpania.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Port\Connection;
use Prenota\Core\Storage\Repository\VoucherRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class VoucherRepositoryTest extends StorageTestCase
{
    /**
     * @return array<string,mixed>|null
     */
    private function voucherRow(Connection $db, int $id): ?array
    {
        return $db->row('SELECT * FROM ' . $db->table('vouchers') . ' WHERE id = ?', [$id]);
    }

    /**
     * @dataProvider databases
     */
    public function testFindByCodeAndToken(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new VoucherRepository($db);
        Fixtures::insert($db, 'vouchers', ['code' => 'DAR-0001', 'token' => 'tok-abc-0001']);

        self::assertSame('DAR-0001', $r->findByCode('DAR-0001')['code'] ?? null);
        self::assertNull($r->findByCode('DAR-0002'));
        self::assertSame('DAR-0001', $r->findByToken('tok-abc-0001')['code'] ?? null);
        self::assertNull($r->findByToken('neznámy'));
    }

    /**
     * @dataProvider databases
     */
    public function testInsertAndUpdate(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new VoucherRepository($db);

        $id = $r->insert([
            'code'       => 'DAR-0002',
            'token'      => 'tok-abc-0002',
            'status'     => 'unpaid',
            'created_at' => Fixtures::TIME,
        ]);
        self::assertSame('unpaid', $this->voucherRow($db, $id)['status'] ?? null);

        $r->update($id, ['status' => 'active', 'activated_at' => '2027-01-05 08:00:00']);
        $row = $this->voucherRow($db, $id);
        self::assertSame('active', $row['status'] ?? null);
        self::assertSame('2027-01-05 08:00:00', $row['activated_at']);
    }

    /**
     * @dataProvider databases
     */
    public function testHasActive(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new VoucherRepository($db);
        self::assertFalse($r->hasActive());

        Fixtures::insert($db, 'vouchers', ['status' => 'unpaid']);
        self::assertFalse($r->hasActive());

        Fixtures::insert($db, 'vouchers', ['status' => 'active']);
        self::assertTrue($r->hasActive());
    }

    /**
     * @dataProvider databases
     */
    public function testStaleUnpaidAndExpireOld(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new VoucherRepository($db);
        $old = Fixtures::insert($db, 'vouchers', [
            'status' => 'unpaid', 'source' => 'web', 'created_at' => '2027-01-01 00:00:00', 'coupon_code' => 'LETO',
        ]);
        Fixtures::insert($db, 'vouchers', [
            'status' => 'unpaid', 'source' => 'web', 'created_at' => '2027-03-01 00:00:00',
        ]);
        Fixtures::insert($db, 'vouchers', [
            'status' => 'unpaid', 'source' => 'admin', 'created_at' => '2027-01-01 00:00:00',
        ]);
        Fixtures::insert($db, 'vouchers', ['status' => 'active', 'created_at' => '2027-01-01 00:00:00']);

        self::assertSame([['id' => $old, 'coupon_code' => 'LETO']], $r->staleUnpaid('2027-02-01 00:00:00'));

        $active   = Fixtures::insert($db, 'vouchers', ['status' => 'active', 'valid_to' => '2027-01-01']);
        $notYet   = Fixtures::insert($db, 'vouchers', ['status' => 'active', 'valid_to' => '2027-06-01']);
        $noExpiry = Fixtures::insert($db, 'vouchers', ['status' => 'active', 'valid_to' => null]);
        $r->expireOld('2027-02-01');
        self::assertSame('expired', $this->voucherRow($db, $active)['status'] ?? null);
        self::assertSame('active', $this->voucherRow($db, $notYet)['status'] ?? null);
        self::assertSame('active', $this->voucherRow($db, $noExpiry)['status'] ?? null);
    }

    /**
     * @dataProvider databases
     */
    public function testUseLifecycle(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new VoucherRepository($db);
        $v  = Fixtures::insert($db, 'vouchers', [
            'kind' => 'value', 'balance' => 20, 'entries_left' => 0, 'status' => 'active',
        ]);

        $use = $r->insertUse([
            'voucher_id' => $v, 'booking_id' => 7, 'amount' => 8, 'entries' => 0, 'created_at' => Fixtures::TIME,
        ]);
        $r->reduceBalance($v, 8, 0);
        self::assertSame(12.0, (float) ($this->voucherRow($db, $v)['balance'] ?? null));

        $uses = $r->usesForBooking(7);
        self::assertCount(1, $uses);
        self::assertSame($use, (int) $uses[0]['id']);

        $r->reduceBalance($v, 100, 0); // viac než zostatok -> nikdy pod nulu
        self::assertSame(0.0, (float) ($this->voucherRow($db, $v)['balance'] ?? null));
        $r->markUsedIfDepleted($v);
        self::assertSame('used', $this->voucherRow($db, $v)['status'] ?? null);

        $r->refundUse($v, 8, 0);
        $row = $this->voucherRow($db, $v);
        self::assertSame(8.0, (float) ($row['balance'] ?? null));
        self::assertSame('active', $row['status'] ?? null, 'vrátenie čerpania obnoví aktívny stav');

        $r->deleteUse($use);
        self::assertSame([], $r->usesForBooking(7));
    }
}
