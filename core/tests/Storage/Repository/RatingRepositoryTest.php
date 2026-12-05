<?php

/**
 * - Test SQL hodnotení a súvisiacich krokov cronu nad rezerváciami.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\RatingRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class RatingRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testCompleteOverdue(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new RatingRepository($db);
        $a  = Fixtures::insert($db, 'bookings', ['status' => 'confirmed', 'end_at' => '2027-01-10 10:00:00']);
        $b  = Fixtures::insert($db, 'bookings', ['status' => 'confirmed', 'end_at' => '2027-01-20 10:00:00']);

        $n     = $r->completeOverdue('2027-01-15 00:00:00', '2027-01-15 00:00:00');
        $sql   = 'SELECT * FROM ' . $db->table('bookings') . ' WHERE id = ?';
        $rowA  = $db->row($sql, [$a]);
        $rowB  = $db->row($sql, [$b]);
        self::assertSame(1, $n);
        self::assertNotNull($rowA);
        self::assertNotNull($rowB);
        self::assertSame('completed', $rowA['status']);
        self::assertSame('confirmed', $rowB['status']);
    }

    /**
     * @dataProvider databases
     */
    public function testPendingRatingRequestsAndMarkAndRecentCount(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new RatingRepository($db);
        $cid = Fixtures::insert($db, 'customers', []);
        $due = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cid, 'status' => 'completed', 'rating_sent' => 0, 'end_at' => '2027-01-10 10:00:00',
        ]);
        Fixtures::insert($db, 'bookings', [ // ešte nie v okne (príliš nedávne).
            'customer_id' => $cid, 'status' => 'completed', 'rating_sent' => 0, 'end_at' => '2027-01-19 10:00:00',
        ]);
        Fixtures::insert($db, 'bookings', [ // už poslané.
            'customer_id' => $cid, 'status' => 'completed', 'rating_sent' => 1, 'end_at' => '2027-01-10 10:00:00',
        ]);

        $ids = $r->pendingRatingRequests('2027-01-15 00:00:00', '2027-01-01 00:00:00', 30);
        self::assertSame([$due], $ids);

        $r->markRatingSent($due, 2);
        self::assertSame(0, $r->recentRequestCount($cid, '2027-01-20 00:00:00'), 'termín rezervácie je pred $since');
        self::assertSame(1, $r->recentRequestCount($cid, '2027-01-01 00:00:00'));
    }

    /**
     * @dataProvider databases
     */
    public function testFindInsertAndSummary(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new RatingRepository($db);
        $unrated = Fixtures::insert($db, 'bookings', []);
        self::assertNull($r->findByBooking($unrated));

        $booking = Fixtures::insert($db, 'bookings', []);
        $r->insert([
            'booking_id' => $booking, 'customer_id' => 1, 'service_id' => 1, 'worker_id' => null,
            'stars' => 5, 'comment' => 'Super', 'status' => 'published', 'created_at' => Fixtures::TIME,
        ]);
        $found = $r->findByBooking($booking);
        self::assertNotNull($found);
        self::assertSame(5, (int) $found['stars']);

        $sum = $r->summary([]);
        self::assertSame(1, (int) $sum['n']);
        self::assertEqualsWithDelta(5.0, (float) $sum['avg'], 0.001);

        self::assertSame(0, (int) $r->summary(['worker_id' => 999])['n']);
    }

    /**
     * @dataProvider databases
     */
    public function testPublishedList(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new RatingRepository($db);
        $c  = Fixtures::insert($db, 'customers', ['first_name' => 'Jana', 'last_name' => 'Nová']);
        $s  = Fixtures::insert($db, 'services', ['name' => 'Manikúra']);

        $pub = Fixtures::insert($db, 'bookings', []);
        Fixtures::insert($db, 'ratings', [
            'booking_id' => $pub, 'customer_id' => $c, 'service_id' => $s, 'worker_id' => 7,
            'stars' => 5, 'status' => 'published', 'created_at' => '2027-01-02 00:00:00',
        ]);
        $hid = Fixtures::insert($db, 'bookings', []);
        Fixtures::insert($db, 'ratings', [
            'booking_id' => $hid, 'customer_id' => $c, 'service_id' => $s, 'worker_id' => 7,
            'stars' => 2, 'status' => 'hidden', 'created_at' => '2027-01-01 00:00:00',
        ]);

        $rows = $r->publishedList(1, [], 10);
        self::assertCount(1, $rows);
        self::assertSame('Jana', $rows[0]['first_name']);
        self::assertSame('Manikúra', $rows[0]['service_name']);

        self::assertSame([], $r->publishedList(1, ['worker_id' => 1], 10), 'filter podľa iného pracovníka nič nevráti');
        self::assertCount(1, $r->publishedList(1, ['worker_id' => 7], 10));
        self::assertCount(1, $r->publishedList(5, [], 10), 'záznam má presne 5 hviezdičiek');
        self::assertSame([], $r->publishedList(6, [], 10), 'min hviezdičiek vyššie ako má záznam');
    }
}
