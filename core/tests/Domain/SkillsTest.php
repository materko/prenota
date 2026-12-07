<?php

/**
 * - Test pravidiel pracovníka (všetko / len vybrané / všetko okrem) a prepočtu väzby služba–pracovník.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Skills;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class SkillsTest extends DomainTestCase
{
    public function testModes(): void
    {
        $s = (new TestKernel())->kernel->get(Skills::class);
        self::assertSame(['all', 'allow', 'deny', 'manual'], array_keys($s->modes()));
        self::assertSame('Does all services (including new ones)', $s->modes()['all']);
    }

    /**
     * @dataProvider databases
     */
    public function testRulesAndSetRulesFilterZerosAndDuplicates(string $driver): void
    {
        $t = $this->kernel($driver);
        $db = $t->kernel->db();
        $w  = Fixtures::insert($db, 'workers', ['name' => 'Jana']);

        $s = $t->kernel->get(Skills::class);
        $s->setRules($w, [1, 0, '2', '2'], [5, '5', 0]);
        self::assertSame(['cat' => [1, 2], 'svc' => [5]], $s->rules($w));
    }

    /**
     * @dataProvider databases
     */
    public function testRebuildAssignsByModeAndLeavesManualUntouched(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();

        $catParent = Fixtures::insert($db, 'categories', ['name' => 'Rodič']);
        $catChild  = Fixtures::insert($db, 'categories', ['name' => 'Dieťa', 'parent_id' => $catParent]);
        $catOther  = Fixtures::insert($db, 'categories', ['name' => 'Iné']);

        $s1 = Fixtures::insert($db, 'services', ['name' => 'S1', 'kind' => 'service', 'category_id' => $catChild]);
        $s2 = Fixtures::insert($db, 'services', ['name' => 'S2', 'kind' => 'service', 'category_id' => $catOther]);
        $s3 = Fixtures::insert($db, 'services', ['name' => 'S3', 'kind' => 'service']);
        Fixtures::insert($db, 'services', ['name' => 'Sála', 'kind' => 'rental']);

        $wAll    = Fixtures::insert($db, 'workers', ['name' => 'All', 'skill_mode' => 'all']);
        $wAllow  = Fixtures::insert($db, 'workers', ['name' => 'Allow', 'skill_mode' => 'allow']);
        $wDeny   = Fixtures::insert($db, 'workers', ['name' => 'Deny', 'skill_mode' => 'deny']);
        $wManual = Fixtures::insert($db, 'workers', ['name' => 'Manual', 'skill_mode' => 'manual']);
        $db->insert('service_worker', ['worker_id' => $wManual, 'service_id' => $s1]);

        $s = $t->kernel->get(Skills::class);
        $s->setRules($wAllow, [$catParent], [$s2]);
        $s->setRules($wDeny, [$catOther], []);
        $s->rebuild();

        $tables = $t->kernel->repo(Tables::class);
        $pivot  = static fn (int $w): array => $tables->pivot('service_worker', 'worker_id', $w, 'service_id');

        self::assertSame([$s1, $s2, $s3], $pivot($wAll));
        self::assertSame([$s1, $s2], $pivot($wAllow), 'allow: zhoda na kategórii rodiča alebo priamo na službe');
        self::assertSame([$s1, $s3], $pivot($wDeny), 'deny: všetko okrem priamo priradenej kategórie');
        self::assertSame([$s1], $pivot($wManual), 'manual sa pri rebuild nemení');
    }

    /**
     * @dataProvider databases
     */
    public function testDescribe(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $w  = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'skill_mode' => 'allow']);
        $s1 = Fixtures::insert($db, 'services', ['name' => 'S1']);
        $s2 = Fixtures::insert($db, 'services', ['name' => 'S2']);
        $db->insert('service_worker', ['worker_id' => $w, 'service_id' => $s1]);
        $db->insert('service_worker', ['worker_id' => $w, 'service_id' => $s2]);

        $s = $t->kernel->get(Skills::class);
        self::assertSame('only selected (2)', $s->describe(['id' => $w, 'skill_mode' => 'allow']));
        self::assertSame('everything (0)', $s->describe(['id' => $w + 1000, 'skill_mode' => 'all']));
        self::assertSame('manual (0)', $s->describe(['id' => $w + 1000]));
    }
}
