<?php

/**
 * - Test SQL vernostného programu (priebeh zákazníka).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\LoyaltyRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class LoyaltyRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testProgress(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new LoyaltyRepository($db);
        $cid = Fixtures::insert($db, 'customers', []);
        $book = fn (string $status, float $price, float $discount, string $end) => Fixtures::insert($db, 'bookings', [
            'customer_id' => $cid, 'status' => $status, 'price' => $price, 'discount' => $discount, 'end_at' => $end,
        ]);
        $book('completed', 50, 10, '2027-01-10 11:00:00'); // ráta sa, bez ohľadu na čas.
        $book('confirmed', 30, 0, '2027-01-05 11:00:00');  // termín skončil pred „teraz“ -> ráta sa.
        $book('confirmed', 20, 0, '2027-02-01 11:00:00');  // termín ešte nie, nepočíta sa.
        $book('cancelled', 100, 0, '2027-01-01 11:00:00'); // zrušená, nepočíta sa.

        $p = $r->progress($cid, '2027-01-20 00:00:00');
        self::assertSame(2, (int) $p['visits']);
        self::assertEqualsWithDelta(70.0, (float) $p['spend'], 0.001);

        $empty = $r->progress($cid + 1000, '2027-01-20 00:00:00');
        self::assertSame(0, (int) $empty['visits']);
        self::assertEqualsWithDelta(0.0, (float) $empty['spend'], 0.001);
    }
}
