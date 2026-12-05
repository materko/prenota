<?php

/**
 * - Test SQL vyhľadania pracovníka podľa prepojeného používateľa WordPressu.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\WorkerRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class WorkerRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testActiveIdByUserId(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new WorkerRepository($db);

        self::assertSame(0, $r->activeIdByUserId(42));

        $inactive = Fixtures::insert($db, 'workers', ['name' => 'Eva', 'user_id' => 42, 'active' => 0]);
        self::assertSame(0, $r->activeIdByUserId(42));

        $first  = Fixtures::insert($db, 'workers', ['name' => 'Mária', 'user_id' => 42, 'active' => 1]);
        $second = Fixtures::insert($db, 'workers', ['name' => 'Zuzana', 'user_id' => 42, 'active' => 1]);
        self::assertSame($first, $r->activeIdByUserId(42));
        self::assertLessThan($second, $first);

        self::assertSame(0, $r->activeIdByUserId(99));
        self::assertNotSame($inactive, $r->activeIdByUserId(42));
    }
}
