<?php

/**
 * - Test SQL rezervácií: vloženie, úprava, nájdenie, zoznam s filtrami, počet, platby, pripomienky.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\BookingRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class BookingRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testInsertFindUpdate(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new BookingRepository($db);

        $customer = Fixtures::insert($db, 'customers', [
            'first_name' => 'Jana', 'last_name' => 'Nová', 'email' => 'jana@example.test', 'phone' => '0900111222',
        ]);
        $service  = Fixtures::insert($db, 'services', ['name' => 'Masáž', 'color' => '#111']);
        $worker   = Fixtures::insert($db, 'workers', ['name' => 'Eva', 'color' => '#222']);

        $id = $r->insert([
            'token' => 'tok12345678901234567890',
            'customer_id' => $customer,
            'service_id' => $service,
            'worker_id' => $worker,
            'start_at' => '2027-02-01 10:00:00',
            'end_at' => '2027-02-01 11:00:00',
            'status' => 'confirmed',
            'created_at' => '2027-01-20 00:00:00',
            'updated_at' => '2027-01-20 00:00:00',
        ]);
        self::assertGreaterThan(0, $id);

        $row = $r->find($id);
        self::assertNotNull($row);
        self::assertSame('tok12345678901234567890', $row['token']);
        self::assertSame('Jana', $row['first_name']);
        self::assertSame('Masáž', $row['service_name']);
        self::assertSame('Eva', $row['worker_name']);
        self::assertSame('#222', $row['worker_color']);

        self::assertNull($r->find($id + 1000));

        $r->update($id, ['status' => 'cancelled']);
        self::assertSame('cancelled', $r->find($id)['status'] ?? null);
    }

    /**
     * @dataProvider databases
     */
    public function testFindByToken(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new BookingRepository($db);
        $id = Fixtures::insert($db, 'bookings', ['token' => 'abcdefghij1234567890']);

        $row = $r->findByToken('abcdefghij1234567890');
        self::assertNotNull($row);
        self::assertSame($id, (int) $row['id']);

        self::assertNull($r->findByToken('neexistuje'));
    }

    /**
     * @dataProvider databases
     */
    public function testSearchByDateAndStatus(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new BookingRepository($db);
        $b  = fn (string $start, string $status) => Fixtures::insert(
            $db,
            'bookings',
            ['start_at' => $start, 'status' => $status]
        );

        $jan = $b('2027-01-15 09:00:00', 'confirmed');
        $feb = $b('2027-02-15 09:00:00', 'confirmed');
        $mar = $b('2027-03-15 09:00:00', 'cancelled');

        $rows = $r->search(['from' => '2027-01-15 00:00:00', 'to' => '2027-02-16 00:00:00']);
        self::assertSame([$jan, $feb], array_map(fn ($x) => (int) $x['id'], $rows));

        $rows = $r->search(['status' => ['confirmed']]);
        self::assertSame([$jan, $feb], array_map(fn ($x) => (int) $x['id'], $rows));

        $rows = $r->search(['status' => ['cancelled']]);
        self::assertSame([$mar], array_map(fn ($x) => (int) $x['id'], $rows));
    }

    /**
     * @dataProvider databases
     */
    public function testSearchByForeignKeysAndQuery(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new BookingRepository($db);

        $jana = Fixtures::insert($db, 'customers', [
            'first_name' => 'Jana', 'last_name' => 'Nová', 'email' => 'jana@example.test', 'phone' => '0900111222',
        ]);
        $iny  = Fixtures::insert($db, 'customers', [
            'first_name' => 'Peter', 'last_name' => 'Iný', 'email' => 'peter@example.test', 'phone' => '0900333444',
        ]);

        $b1 = Fixtures::insert($db, 'bookings', [
            'customer_id' => $jana, 'service_id' => 5, 'worker_id' => 7, 'start_at' => '2027-01-10 09:00:00',
        ]);
        $b2 = Fixtures::insert($db, 'bookings', [
            'customer_id' => $iny, 'service_id' => 6, 'worker_id' => 8, 'start_at' => '2027-01-11 09:00:00',
        ]);

        self::assertSame([$b1], array_map(fn ($x) => (int) $x['id'], $r->search(['customer_id' => $jana])));
        self::assertSame([$b1], array_map(fn ($x) => (int) $x['id'], $r->search(['service_id' => 5])));
        self::assertSame([$b2], array_map(fn ($x) => (int) $x['id'], $r->search(['worker_id' => 8])));

        self::assertSame([$b1], array_map(fn ($x) => (int) $x['id'], $r->search(['q' => 'jana'])));
        self::assertSame([$b1], array_map(fn ($x) => (int) $x['id'], $r->search(['q' => '0900111222'])));
        self::assertSame([$b2], array_map(fn ($x) => (int) $x['id'], $r->search(['q' => 'peter@example.test'])));
        self::assertSame([$b1], array_map(fn ($x) => (int) $x['id'], $r->search(['q' => 'Jana Nová'])));
        self::assertSame([], $r->search(['q' => 'ziadny-zaznam']));
    }

    /**
     * @dataProvider databases
     */
    public function testSearchOrderLimitOffset(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new BookingRepository($db);
        $b  = fn (string $start) => Fixtures::insert($db, 'bookings', ['start_at' => $start]);

        $first  = $b('2027-01-01 09:00:00');
        $second = $b('2027-01-02 09:00:00');
        $third  = $b('2027-01-03 09:00:00');

        $asc = array_map(fn ($x) => (int) $x['id'], $r->search([]));
        self::assertSame([$first, $second, $third], $asc);

        $desc = array_map(fn ($x) => (int) $x['id'], $r->search(['order' => 'DESC']));
        self::assertSame([$third, $second, $first], $desc);

        $page = array_map(fn ($x) => (int) $x['id'], $r->search(['limit' => 1, 'offset' => 1]));
        self::assertSame([$second], $page);
    }

    /**
     * @dataProvider databases
     */
    public function testCount(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new BookingRepository($db);
        Fixtures::insert($db, 'bookings', ['status' => 'confirmed', 'start_at' => '2027-01-01 09:00:00']);
        Fixtures::insert($db, 'bookings', ['status' => 'confirmed', 'start_at' => '2027-01-02 09:00:00']);
        Fixtures::insert($db, 'bookings', ['status' => 'cancelled', 'start_at' => '2027-01-03 09:00:00']);

        self::assertSame(3, $r->count([]));
        self::assertSame(2, $r->count(['status' => ['confirmed']]));
        self::assertSame(1, $r->count(['status' => ['cancelled']]));
    }

    /**
     * @dataProvider databases
     */
    public function testCancelPendingPayments(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new BookingRepository($db);
        $id = Fixtures::insert($db, 'bookings', []);

        $pending = Fixtures::insert($db, 'payments', ['booking_id' => $id, 'method' => 'card', 'status' => 'pending']);
        $paid    = Fixtures::insert($db, 'payments', ['booking_id' => $id, 'method' => 'card', 'status' => 'paid']);
        $other   = Fixtures::insert($db, 'payments', [
            'booking_id' => $id + 1000, 'method' => 'card', 'status' => 'pending',
        ]);

        $r->cancelPendingPayments($id);

        $status = fn (int $paymentId) => $db->row(
            'SELECT * FROM ' . $db->table('payments') . ' WHERE id = ?',
            [$paymentId]
        )['status'] ?? null;
        self::assertSame('cancelled', $status($pending));
        self::assertSame('paid', $status($paid));
        self::assertSame('pending', $status($other));
    }

    /**
     * @dataProvider databases
     */
    public function testDueForReminder(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new BookingRepository($db);
        $b  = fn (string $start, string $status, int $sent) => Fixtures::insert($db, 'bookings', [
            'start_at' => $start, 'status' => $status, 'reminder_sent' => $sent,
        ]);

        $due      = $b('2027-01-02 10:00:00', 'confirmed', 0);
        $tooSoon  = $b('2027-01-01 09:00:00', 'confirmed', 0); // pred oknom (start_at <= from)
        $tooLate  = $b('2027-01-05 10:00:00', 'confirmed', 0); // za oknom
        $sent     = $b('2027-01-02 11:00:00', 'confirmed', 2); // už obe pripomienky
        $cancel   = $b('2027-01-02 12:00:00', 'cancelled', 0); // zrušená

        $ids = array_map(fn ($x) => (int) $x['id'], $r->dueForReminder('2027-01-01 10:00:00', '2027-01-03 00:00:00'));
        self::assertSame([$due], $ids);
        self::assertNotContains($tooSoon, $ids);
        self::assertNotContains($tooLate, $ids);
        self::assertNotContains($sent, $ids);
        self::assertNotContains($cancel, $ids);

        $limited = $r->dueForReminder('2027-01-01 10:00:00', '2027-01-03 00:00:00', 0);
        self::assertSame([], $limited);
    }
}
