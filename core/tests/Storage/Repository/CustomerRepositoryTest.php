<?php

/**
 * - Test SQL zákazníkov a vyhľadania štítkov.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\CustomerRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class CustomerRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testFind(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new CustomerRepository($db);
        Fixtures::insert($db, 'customers', ['email' => 'jana@example.test', 'phone' => '+421900111222']);
        self::assertSame('jana@example.test', $r->find('jana@example.test', '')['email'] ?? null);
        self::assertNull($r->find('iny@example.test', ''));
        $byPhone = $r->find('', '+421900111222')['phone'] ?? null;
        self::assertSame('+421900111222', $byPhone, 'bez e-mailu sa hľadá podľa telefónu');
        $withEmail = $r->find('nejestvuje@example.test', '+421900111222');
        self::assertNull($withEmail, 'pri zadanom e-maile sa telefón neskúša');
    }

    /**
     * @dataProvider databases
     */
    public function testInsertUpdateAndMarketingConsent(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new CustomerRepository($db);
        $id = $r->insert([
            'first_name' => 'Jana', 'email' => 'jana@example.test', 'marketing' => 0, 'created_at' => Fixtures::TIME,
        ]);
        self::assertGreaterThan(0, $id);

        $r->update($id, ['last_name' => 'Nová']);
        self::assertSame('Nová', $r->find('jana@example.test', '')['last_name'] ?? null);

        $r->markMarketingConsent($id, '2027-02-01 10:00:00');
        $r->update($id, ['marketing' => 1]);
        $c = $r->find('jana@example.test', '');
        self::assertSame('2027-02-01 10:00:00', $c['marketing_at'] ?? null);

        // Druhé volanie už dátum neprepíše (marketing je 1 a marketing_at je vyplnené).
        $r->markMarketingConsent($id, '2027-03-01 10:00:00');
        $c = $r->find('jana@example.test', '');
        self::assertSame('2027-02-01 10:00:00', $c['marketing_at'] ?? null, 'dátum súhlasu sa zapíše len raz');
    }

    /**
     * @dataProvider databases
     */
    public function testStats(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new CustomerRepository($db);
        $cid = Fixtures::insert($db, 'customers', []);
        $book = function (string $status, float $price, float $discount, string $start) use ($db, $cid) {
            return Fixtures::insert($db, 'bookings', [
                'customer_id' => $cid, 'status' => $status, 'price' => $price,
                'discount' => $discount, 'start_at' => $start,
            ]);
        };
        $book('completed', 50, 5, '2027-01-10 10:00:00');
        $book('confirmed', 30, 0, '2027-01-15 10:00:00');
        $book('no_show', 0, 0, '2027-01-05 10:00:00');
        $book('cancelled', 0, 0, '2027-01-01 10:00:00');

        $s = $r->stats($cid);
        self::assertSame(4, (int) $s['total']);
        self::assertSame(1, (int) $s['completed']);
        self::assertSame(1, (int) $s['no_show']);
        self::assertSame(1, (int) $s['cancelled']);
        self::assertEqualsWithDelta(75.0, (float) $s['revenue'], 0.001);
        self::assertSame('2027-01-15 10:00:00', $s['last_visit']);

        self::assertSame(0, (int) $r->stats($cid + 1000)['total'], 'zákazník bez rezervácií má nulové súčty');
    }

    /**
     * @dataProvider databases
     */
    public function testTagLookupAndInsert(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new CustomerRepository($db);
        self::assertNull($r->findTagIdByName('VIP'));

        $id = $r->insertTag('VIP', '#ff0000');
        self::assertGreaterThan(0, $id);
        self::assertSame($id, $r->findTagIdByName('VIP'));
    }
}
