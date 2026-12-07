<?php

/**
 * - Test úrovní, priebehu zákazníka a slovného popisu vernostného programu.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Loyalty;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class LoyaltyTest extends DomainTestCase
{
    private const LEVELS = [
        ['name' => 'Bronze', 'min' => 3, 'discount' => 5],
        ['name' => 'Silver', 'min' => 10, 'discount' => 10],
    ];

    public function testEnabledRequiresFlagAndAtLeastOneLevel(): void
    {
        self::assertFalse($this->loyalty(['loyalty_enabled' => false])->enabled());
        self::assertFalse($this->loyalty(['loyalty_enabled' => true])->enabled(), 'bez úrovní je program vypnutý');
        self::assertTrue($this->loyalty(['loyalty_enabled' => true, 'loyalty_levels' => self::LEVELS])->enabled());
    }

    public function testLevelsFiltersInvalidAndSortsByMin(): void
    {
        $levels = [
            ['name' => 'Silver', 'min' => 10, 'discount' => 10],
            ['name' => '', 'min' => 1, 'discount' => 1],
            ['name' => 'Bez minima', 'min' => 0, 'discount' => 1],
            ['name' => 'Bronze', 'min' => 3, 'discount' => 5],
        ];
        $l = $this->loyalty(['loyalty_levels' => $levels])->levels();
        self::assertSame(['Bronze', 'Silver'], array_column($l, 'name'));
    }

    /**
     * @dataProvider databases
     */
    public function testProgressDelegatesToRepository(string $driver): void
    {
        $t   = $this->kernel($driver, ['loyalty_enabled' => true, 'loyalty_levels' => self::LEVELS]);
        $db  = $t->kernel->db();
        $cid = Fixtures::insert($db, 'customers');
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $cid, 'status' => 'completed', 'price' => 50, 'discount' => 10,
            'end_at' => '2027-01-10 11:00:00',
        ]);
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $cid, 'status' => 'confirmed', 'price' => 20, 'discount' => 0,
            'end_at' => '2027-04-01 11:00:00',
        ]);
        $l = $t->kernel->get(Loyalty::class);
        $p = $l->progress($cid);
        self::assertSame(1, $p['visits'], 'potvrdená rezervácia s termínom po "teraz" sa ešte nepočíta');
        self::assertEqualsWithDelta(40.0, $p['spend'], 0.001);
    }

    public function testForCustomerNullWhenDisabledOrMissingId(): void
    {
        self::assertNull($this->loyalty(['loyalty_enabled' => false])->forCustomer(1));
        self::assertNull(
            $this->loyalty(['loyalty_enabled' => true, 'loyalty_levels' => self::LEVELS])->forCustomer(0)
        );
    }

    /**
     * @dataProvider databases
     */
    public function testForCustomerCurrentAndNextLevelByVisits(string $driver): void
    {
        $t   = $this->kernel($driver, ['loyalty_enabled' => true, 'loyalty_levels' => self::LEVELS]);
        $db  = $t->kernel->db();
        $cid = Fixtures::insert($db, 'customers');
        for ($i = 0; $i < 4; ++$i) {
            Fixtures::insert($db, 'bookings', [
                'customer_id' => $cid, 'status' => 'completed', 'price' => 10, 'discount' => 0,
                'end_at' => '2027-01-0' . ($i + 1) . ' 10:00:00',
            ]);
        }
        $l = $t->kernel->get(Loyalty::class)->forCustomer($cid);
        self::assertNotNull($l);
        self::assertSame('Bronze', $l['name']);
        self::assertSame(5.0, $l['discount']);
        self::assertSame(4, $l['value']);
        self::assertSame(['name' => 'Silver', 'min' => 10.0, 'missing' => 6.0], $l['next']);
    }

    /**
     * @dataProvider databases
     */
    public function testForCustomerUsesSpendBasisAndNoNextAtTopLevel(string $driver): void
    {
        $t   = $this->kernel($driver, [
            'loyalty_enabled' => true,
            'loyalty_basis'   => 'spend',
            'loyalty_levels'  => self::LEVELS,
        ]);
        $db  = $t->kernel->db();
        $cid = Fixtures::insert($db, 'customers');
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $cid, 'status' => 'completed', 'price' => 50, 'discount' => 5,
            'end_at' => '2027-01-10 10:00:00',
        ]);
        $l = $t->kernel->get(Loyalty::class)->forCustomer($cid);
        self::assertNotNull($l);
        self::assertSame('Silver', $l['name'], '45 EUR útraty je nad hranicou Silver (10)');
        self::assertNull($l['next']);
    }

    public function testForEmailNullWhenDisabledOrInvalidEmail(): void
    {
        self::assertNull($this->loyalty(['loyalty_enabled' => false])->forEmail('jana@example.com'));
        self::assertNull(
            $this->loyalty(['loyalty_enabled' => true, 'loyalty_levels' => self::LEVELS])->forEmail('not-an-email')
        );
    }

    /**
     * @dataProvider databases
     */
    public function testForEmailDelegatesToCoreCustomers(string $driver): void
    {
        $t   = $this->kernel($driver, ['loyalty_enabled' => true, 'loyalty_levels' => self::LEVELS]);
        $db  = $t->kernel->db();
        $cid = Fixtures::insert($db, 'customers', ['email' => 'jana@example.com']);
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $cid, 'status' => 'completed', 'price' => 10, 'discount' => 0,
            'end_at' => '2027-01-10 10:00:00',
        ]);
        $l = $t->kernel->get(Loyalty::class);
        self::assertNull($l->forEmail('nikto@example.com'));
        self::assertSame($l->forCustomer($cid), $l->forEmail('jana@example.com'));
    }

    public function testDescribeEmptyWhenNull(): void
    {
        self::assertSame('', $this->loyalty([])->describe(null));
    }

    public function testDescribeVisitsBasisWithNextLevel(): void
    {
        $l = $this->loyalty(['loyalty_basis' => 'visits'])->describe([
            'name' => 'Bronze', 'discount' => 5, 'value' => 4, 'visits' => 4, 'spend' => 40.0,
            'next' => ['name' => 'Silver', 'min' => 10, 'missing' => 6],
        ]);
        self::assertSame(
            'Loyalty level Bronze - 5% discount (4 visits). You need 6 visits more to reach level Silver.',
            $l
        );
    }

    public function testDescribeSpendBasisWithoutCurrentLevel(): void
    {
        $l = $this->loyalty(['loyalty_basis' => 'spend'])->describe([
            'name' => '', 'discount' => 0, 'value' => 40.5, 'visits' => 2, 'spend' => 40.5, 'next' => null,
        ]);
        self::assertSame('So far you have 40,50 €.', $l);
    }

    public function testNum(): void
    {
        $l = $this->loyalty([]);
        self::assertSame('5', $l->num(5.0));
        self::assertSame('12,5', $l->num(12.5));
        self::assertSame('0', $l->num(0));
    }

    /**
     * @param array<string,mixed> $config
     */
    private function loyalty(array $config): Loyalty
    {
        return (new TestKernel($config))->kernel->get(Loyalty::class);
    }
}
