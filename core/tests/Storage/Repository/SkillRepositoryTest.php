<?php

/**
 * - Test SQL pravidiel pracovníka.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\SkillRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class SkillRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testRulesForEmpty(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new SkillRepository($db);
        self::assertSame([], $r->rulesFor(1));
    }

    /**
     * @dataProvider databases
     */
    public function testSetRulesAndRulesFor(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new SkillRepository($db);
        $wA = Fixtures::insert($db, 'workers', []);
        $wB = Fixtures::insert($db, 'workers', []);

        $r->setRules($wA, [1, 2, 2, 0], [5]);
        $rows = $r->rulesFor($wA);
        $cats = array_values(array_filter($rows, fn ($row) => 'cat' === $row['kind']));
        $svcs = array_values(array_filter($rows, fn ($row) => 'svc' === $row['kind']));
        self::assertSame([1, 2], array_map(fn ($row) => (int) $row['ref_id'], $cats), 'bez núl a duplicít');
        self::assertSame([5], array_map(fn ($row) => (int) $row['ref_id'], $svcs));
        self::assertSame([], $r->rulesFor($wB), 'iný pracovník nemá pravidlá');

        // Nahradenie: pôvodné pravidlá zmiznú.
        $r->setRules($wA, [9], []);
        $rows = $r->rulesFor($wA);
        self::assertCount(1, $rows);
        self::assertSame(9, (int) $rows[0]['ref_id']);
    }
}
