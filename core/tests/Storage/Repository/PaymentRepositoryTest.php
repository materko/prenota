<?php

/**
 * - Test SQL platieb.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Port\Connection;
use Prenota\Core\Storage\Repository\PaymentRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class PaymentRepositoryTest extends StorageTestCase
{
    /**
     * @return array<string,mixed>|null
     */
    private function paymentRow(Connection $db, int $id): ?array
    {
        return $db->row('SELECT * FROM ' . $db->table('payments') . ' WHERE id = ?', [$id]);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function bookingRow(Connection $db, int $id): ?array
    {
        return $db->row('SELECT * FROM ' . $db->table('bookings') . ' WHERE id = ?', [$id]);
    }

    /**
     * @dataProvider databases
     */
    public function testInsertAndUpdate(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new PaymentRepository($db);

        $id = $r->insert([
            'method'     => 'pending',
            'amount'     => 25.5,
            'status'     => 'pending',
            'created_at' => Fixtures::TIME,
        ]);
        self::assertSame('pending', $this->paymentRow($db, $id)['status'] ?? null);

        $r->update($id, ['reference' => 'VS123', 'status' => 'cancelled']);
        $row = $this->paymentRow($db, $id);
        self::assertSame('VS123', $row['reference'] ?? null);
        self::assertSame('cancelled', $row['status']);
    }

    /**
     * @dataProvider databases
     */
    public function testMarkPaidIfPending(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new PaymentRepository($db);
        $id = Fixtures::insert($db, 'payments', ['status' => 'pending']);

        self::assertTrue($r->markPaidIfPending($id, '2027-01-02 10:00:00'));
        $row = $this->paymentRow($db, $id);
        self::assertSame('paid', $row['status'] ?? null);
        self::assertSame('2027-01-02 10:00:00', $row['paid_at'] ?? null);

        self::assertFalse($r->markPaidIfPending($id, '2027-01-03 10:00:00'), 'už zaplatená platba sa znova neprepíše');
    }

    /**
     * @dataProvider databases
     */
    public function testCancelPending(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new PaymentRepository($db);
        $b1 = Fixtures::insert($db, 'payments', ['booking_id' => 10, 'status' => 'pending']);
        $b2 = Fixtures::insert($db, 'payments', ['booking_id' => 10, 'status' => 'paid']);
        $v1 = Fixtures::insert($db, 'payments', ['voucher_id' => 20, 'status' => 'pending']);

        $r->cancelPendingForBooking(10);
        self::assertSame('cancelled', $this->paymentRow($db, $b1)['status'] ?? null);
        self::assertSame('paid', $this->paymentRow($db, $b2)['status'] ?? null, 'zaplatená platba sa nemení');

        $r->cancelPendingForVoucher(20);
        self::assertSame('cancelled', $this->paymentRow($db, $v1)['status'] ?? null);
    }

    /**
     * @dataProvider databases
     */
    public function testSumPaidForBooking(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new PaymentRepository($db);
        Fixtures::insert($db, 'payments', ['booking_id' => 5, 'amount' => 10, 'status' => 'paid']);
        Fixtures::insert($db, 'payments', ['booking_id' => 5, 'amount' => 7.5, 'status' => 'paid']);
        Fixtures::insert($db, 'payments', ['booking_id' => 5, 'amount' => 100, 'status' => 'pending']);
        Fixtures::insert($db, 'payments', ['booking_id' => 6, 'amount' => 100, 'status' => 'paid']);

        self::assertSame(17.5, $r->sumPaidForBooking(5));
        self::assertSame(0.0, $r->sumPaidForBooking(999), 'bez platieb vráti 0');
    }

    /**
     * @dataProvider databases
     */
    public function testUpdateBooking(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new PaymentRepository($db);
        $id = Fixtures::insert($db, 'bookings', [
            'status' => 'awaiting_payment', 'expires_at' => '2027-01-01 12:00:00',
        ]);

        $r->updateBookingPaid($id, 15.0, '2027-01-02 09:00:00');
        $row = $this->bookingRow($db, $id);
        self::assertSame(15.0, (float) ($row['paid'] ?? null));
        self::assertSame('2027-01-02 09:00:00', $row['updated_at'] ?? null);

        $r->updateBookingStatus($id, 'confirmed');
        $row = $this->bookingRow($db, $id);
        self::assertSame('confirmed', $row['status'] ?? null);
        self::assertNull($row['expires_at']);
    }

    /**
     * @dataProvider databases
     */
    public function testExpiredAwaitingBookingIds(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new PaymentRepository($db);
        $old = Fixtures::insert($db, 'bookings', [
            'status' => 'awaiting_payment', 'expires_at' => '2027-01-01 00:00:00',
        ]);
        Fixtures::insert($db, 'bookings', ['status' => 'awaiting_payment', 'expires_at' => '2027-03-01 00:00:00']);
        Fixtures::insert($db, 'bookings', ['status' => 'confirmed', 'expires_at' => '2027-01-01 00:00:00']);
        Fixtures::insert($db, 'bookings', ['status' => 'awaiting_payment', 'expires_at' => null]);

        self::assertSame([$old], $r->expiredAwaitingBookingIds('2027-02-01 00:00:00'));
    }
}
