<?php

/**
 * - Test SQL čakacej listiny.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\WaitlistRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class WaitlistRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testInsertAndWaitingOn(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new WaitlistRepository($db);
        $cid = Fixtures::insert($db, 'customers', []);
        $sid = Fixtures::insert($db, 'services', []);

        $id = $r->insert([
            'customer_id' => $cid, 'service_id' => $sid, 'worker_id' => null,
            'date' => '2027-02-10', 'time_from' => null, 'time_to' => null,
            'status' => 'waiting', 'created_at' => Fixtures::TIME,
        ]);
        self::assertGreaterThan(0, $id);

        Fixtures::insert($db, 'waitlist', [
            'customer_id' => $cid, 'service_id' => $sid, 'date' => '2027-02-10', 'status' => 'notified',
        ]);
        Fixtures::insert($db, 'waitlist', [
            'customer_id' => $cid, 'service_id' => $sid, 'date' => '2027-03-01', 'status' => 'waiting',
        ]);

        $rows = $r->waitingOn('2027-02-10');
        self::assertCount(1, $rows, 'len status waiting a zhodný dátum');
        self::assertSame($id, (int) $rows[0]['id']);
    }

    /**
     * @dataProvider databases
     */
    public function testMarkNotified(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new WaitlistRepository($db);
        $id = Fixtures::insert($db, 'waitlist', ['status' => 'waiting']);

        $r->markNotified($id, '2027-01-02 09:00:00');
        $row = $r->waitingOn('2027-01-01');
        self::assertSame([], $row, 'po upozornení už nie je medzi čakajúcimi');
    }

    /**
     * @dataProvider databases
     */
    public function testExpireBefore(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new WaitlistRepository($db);
        Fixtures::insert($db, 'waitlist', ['status' => 'waiting', 'date' => '2027-01-01']);
        Fixtures::insert($db, 'waitlist', ['status' => 'waiting', 'date' => '2027-03-01']);

        $n = $r->expireBefore('2027-02-01');
        self::assertSame(1, $n);
        self::assertCount(0, $r->waitingOn('2027-01-01'));
        self::assertCount(1, $r->waitingOn('2027-03-01'));
    }
}
