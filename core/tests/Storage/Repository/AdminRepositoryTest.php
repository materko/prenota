<?php

/**
 * - Test SQL administrácie čakacej listiny: zoznam od dátumu a zmazanie záznamu.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\AdminRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class AdminRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testWaitlistSinceAndDelete(string $driver): void
    {
        $db       = $this->connect($driver);
        $repo     = new AdminRepository($db);
        $customer = Fixtures::insert($db, 'customers', ['first_name' => 'Jana', 'last_name' => 'Nová']);
        $service  = Fixtures::insert($db, 'services', ['name' => 'Masáž']);
        $worker   = Fixtures::insert($db, 'workers', ['name' => 'Eva']);

        $before = Fixtures::insert($db, 'waitlist', [
            'customer_id' => $customer, 'service_id' => $service, 'worker_id' => $worker, 'date' => '2027-03-07',
        ]);
        $onDate = Fixtures::insert($db, 'waitlist', [
            'customer_id' => $customer, 'service_id' => $service, 'worker_id' => $worker, 'date' => '2027-03-08',
        ]);
        $after = Fixtures::insert($db, 'waitlist', [
            'customer_id' => $customer, 'service_id' => $service, 'worker_id' => $worker, 'date' => '2027-03-10',
        ]);

        $rows = $repo->waitlistSince('2027-03-08');
        self::assertSame(
            [$onDate, $after],
            array_map('intval', array_column($rows, 'id')),
            'od dátumu vrátane, zoradené podľa dátumu a ID'
        );
        self::assertSame('Jana', $rows[0]['first_name']);
        self::assertSame('Nová', $rows[0]['last_name']);
        self::assertSame('Masáž', $rows[0]['service_name']);
        self::assertSame('Eva', $rows[0]['worker_name']);

        $repo->deleteWaitlistEntry($onDate);
        $rows = $repo->waitlistSince('2027-03-08');
        self::assertSame([$after], array_map('intval', array_column($rows, 'id')));

        $all = $repo->waitlistSince('2000-01-01');
        self::assertSame([$before, $after], array_map('intval', array_column($all, 'id')));
    }
}
