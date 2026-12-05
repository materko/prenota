<?php

/**
 * - Test SQL administrácie hodnotení: stav, odpoveď, zmazanie, zoznam s filtrom a priemery.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\RatingsAdminRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class RatingsAdminRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testStatusReplyAndDelete(string $driver): void
    {
        $db       = $this->connect($driver);
        $r        = new RatingsAdminRepository($db);
        $customer = Fixtures::insert($db, 'customers', []);
        $id       = Fixtures::insert($db, 'ratings', [
            'customer_id' => $customer, 'booking_id' => 1, 'stars' => 4, 'status' => 'pending',
        ]);

        $r->setStatus($id, 'published');
        $r->setReply($id, 'Ďakujeme');
        $row = $r->list('', 0)[0];
        self::assertSame('published', $row['status']);
        self::assertSame('Ďakujeme', $row['reply']);

        $r->delete($id);
        self::assertSame([], $r->list('', 0));
    }

    /**
     * @dataProvider databases
     */
    public function testListFilterAndAverages(string $driver): void
    {
        $db       = $this->connect($driver);
        $r        = new RatingsAdminRepository($db);
        $eva      = Fixtures::insert($db, 'workers', ['name' => 'Eva']);
        $peter    = Fixtures::insert($db, 'workers', ['name' => 'Peter']);
        $customer = Fixtures::insert($db, 'customers', []);
        Fixtures::insert($db, 'ratings', [
            'customer_id' => $customer, 'worker_id' => $eva, 'booking_id' => 1, 'stars' => 5, 'status' => 'published',
        ]);
        Fixtures::insert($db, 'ratings', [
            'customer_id' => $customer, 'worker_id' => $peter, 'booking_id' => 2, 'stars' => 3, 'status' => 'hidden',
        ]);

        self::assertCount(1, $r->list('published', 0));
        self::assertCount(1, $r->list('', $eva));
        self::assertSame(2, (int) $r->summary()['n']);

        $per = $r->perWorker();
        self::assertSame('Eva', $per[0]['name'], 'najlepší priemer prvý');
    }
}
