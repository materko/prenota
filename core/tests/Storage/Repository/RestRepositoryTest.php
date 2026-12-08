<?php

/**
 * - Test SQL REST API pluginu: blokované časy a vyhľadávanie zákazníkov.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\RestRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class RestRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testBlockedInRange(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new RestRepository($db);

        $in = Fixtures::insert($db, 'blocked', [
            'start_at' => '2027-01-10 08:00:00',
            'end_at'   => '2027-01-10 09:00:00',
        ]);
        Fixtures::insert($db, 'blocked', [
            'start_at' => '2027-02-10 08:00:00',
            'end_at'   => '2027-02-10 09:00:00',
        ]);
        $weekly = Fixtures::insert($db, 'blocked', [
            'start_at'      => '2020-01-01 08:00:00',
            'end_at'        => '2020-01-01 09:00:00',
            'repeat_weekly' => 1,
        ]);

        $rows = $r->blockedInRange('2027-01-20 00:00:00', '2027-01-01 00:00:00');
        $ids  = array_column($rows, 'id');

        self::assertCount(2, $rows, 'februárový termín je mimo rozsahu');
        self::assertContains((string) $in, $ids);
        self::assertContains((string) $weekly, $ids, 'opakovanie je vždy zahrnuté');
    }

    /**
     * @dataProvider databases
     */
    public function testSearchCustomers(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new RestRepository($db);

        Fixtures::insert($db, 'customers', [
            'first_name' => 'Jana',
            'last_name'  => 'Nova',
            'email'      => 'jana@example.test',
            'phone'      => '+421911111111',
        ]);
        Fixtures::insert($db, 'customers', [
            'first_name' => 'Peter',
            'last_name'  => 'Iny',
            'email'      => 'peter@example.test',
            'phone'      => '0911222222',
        ]);

        Fixtures::insert($db, 'customers', ['first_name' => 'Jana', 'last_name' => 'Čierna', 'email' => 'c@x.test']);
        Fixtures::insert($db, 'customers', ['first_name' => 'Jana', 'last_name' => 'Babková', 'email' => 'b@x.test']);
        $jany = $r->searchCustomers('Jana', 'ziadnyfon', 'ziadnyfon');
        self::assertSame(['Babková', 'Čierna', 'Nova'], array_column($jany, 'last_name'), 'Č pri C na oboch DB');

        $byName = $r->searchCustomers('Jana Nova', 'ziadnyfon', 'ziadnyfon');
        self::assertSame('jana@example.test', $byName[0]['email'] ?? null);

        $byEmail = $r->searchCustomers('peter@example.test', 'ziadnyfon', 'ziadnyfon');
        self::assertSame('Peter', $byEmail[0]['first_name'] ?? null);

        $byPhone = $r->searchCustomers('nic', '+421911111111', '+421911111111');
        self::assertSame('Jana', $byPhone[0]['first_name'] ?? null);

        $byAltPhone = $r->searchCustomers('nic', 'ziadnyfon', '0911222222');
        self::assertSame('Peter', $byAltPhone[0]['first_name'] ?? null);

        self::assertSame([], $r->searchCustomers('neexistuje-nikto', 'ziadnyfon', 'ziadnyfon'));
    }

    /**
     * @dataProvider databases
     */
    public function testAddBlockedOwnerRemove(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new RestRepository($db);

        $id = $r->addBlocked(5, '2027-03-01 08:00:00', '2027-03-01 09:00:00', 'poznamka');
        self::assertGreaterThan(0, $id);
        self::assertSame(5, $r->blockedOwner($id));
        self::assertSame(0, $r->blockedOwner(999999), 'neexistujúci riadok vráti 0');

        self::assertSame(1, $r->removeBlocked($id));
        self::assertNull($db->row('SELECT * FROM ' . $db->table('blocked') . ' WHERE id = ?', [$id]));
    }

    /**
     * @dataProvider databases
     */
    public function testUpdateField(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new RestRepository($db);
        $id = Fixtures::insert($db, 'services', ['duration' => 10, 'price' => 5]);

        self::assertSame(1, $r->updateField('services', $id, 'duration', 30));
        self::assertSame(1, $r->updateField('services', $id, 'price', 12.5));

        $row = $db->row('SELECT * FROM ' . $db->table('services') . ' WHERE id = ?', [$id]);
        self::assertSame(30, (int) ($row['duration'] ?? 0));
        self::assertEqualsWithDelta(12.5, (float) ($row['price'] ?? 0), 0.001);
    }
}
