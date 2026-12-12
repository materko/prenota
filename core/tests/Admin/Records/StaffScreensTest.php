<?php

/**
 * - Test obrazoviek pracovníkov a blokovaných časov: bunky, pravidlá po uložení, filter zoznamu a kontrola času.
 * - Bunky a správy sú rovnaké ako v Admin::cruds pluginu (overuje aj f-test f17-cruds).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Admin\Records;

use Prenota\Core\Admin\Crud\Engine;
use Prenota\Core\Admin\Crud\Screen;
use Prenota\Core\Admin\Records\RecordExtras;
use Prenota\Core\Admin\Records\StaffScreens;
use Prenota\Core\Domain\Skills;
use Prenota\Core\DomainError;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class StaffScreensTest extends DomainTestCase
{
    /**
     * Riadky zoznamu obrazovky: id => bunky.
     *
     * @return array<int,list<string>>
     */
    private static function cells(TestKernel $t, Screen $s): array
    {
        $out = [];
        foreach ($t->kernel->get(Engine::class)->list($s, '', 1)['rows'] as $r) {
            $out[$r['id']] = $r['cells'];
        }
        return $out;
    }

    /**
     * @dataProvider databases
     */
    public function testWorkers(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $s1 = Fixtures::insert($db, 'services', ['name' => 'Strih']);
        $s2 = Fixtures::insert($db, 'services', ['name' => 'Farba']);
        Fixtures::insert($db, 'services', ['name' => 'Bicykel', 'kind' => 'rental']);
        $w1 = Fixtures::insert($db, 'workers', [
            'name' => 'Anna & Co', 'email' => 'a@x.sk', 'skill_mode' => 'manual', 'hours' => '{"custom":1}',
        ]);
        $w2 = Fixtures::insert($db, 'workers', ['name' => 'Bea', 'skill_mode' => 'all', 'hours' => 'x', 'active' => 0]);
        Fixtures::insert($db, 'service_worker', ['service_id' => $s1, 'worker_id' => $w1]);
        $s     = $t->kernel->get(StaffScreens::class)->workers();
        $cells = self::cells($t, $s);
        self::assertSame(['Anna &amp; Co', 'a@x.sk', '', 'manual (1)', 'custom', '✓'], $cells[$w1]);
        self::assertSame(['everything (0)', 'business', '—'], [$cells[$w2][3], $cells[$w2][4], $cells[$w2][5]]);
        self::assertSame(
            ['name', 'email', 'phone', 'description', 'photo', 'user_id', 'skill_mode', 'rules', 'services', 'hours',
                'color', 'notify', 'priority', 'visible', 'active'],
            array_column($s->fields, 'key')
        );
        self::assertSame([], ($s->fields[5]['options'])());
        self::assertSame([$s2 => 'Farba', $s1 => 'Strih'], ($s->fields[8]['options'])());
        self::assertSame('WordPress user', $s->fields[5]['label'], 'predvolený popis poľa je text WordPressu');
        $t->kernel->bind(RecordExtras::class, new class extends RecordExtras {
            public function users(): array
            {
                return [7 => 'Jana (jana)'];
            }

            public function userLabel(): string
            {
                return 'Account';
            }
        });
        $users = $t->kernel->get(StaffScreens::class)->workers()->fields[5]['options'];
        self::assertSame([7 => 'Jana (jana)'], $users());
        self::assertSame('Account', $t->kernel->get(StaffScreens::class)->workers()->fields[5]['label']);
        $form = $t->kernel->get(Engine::class)->form($s, $w1);
        self::assertStringStartsWith('<div class="rzv-skills" data-mode="#rzv-f-skill_mode">', $form['html']['rules']);

        $id = $t->kernel->get(Engine::class)->save($s, 0, [
            'name'       => 'Cyril',
            'skill_mode' => 'allow',
            'rules'      => ['cat' => [], 'svc' => [(string) $s2]],
            'services'   => [(string) $s1],
        ]);
        self::assertSame(['cat' => [], 'svc' => [$s2]], $t->kernel->get(Skills::class)->rules($id));
        self::assertSame(
            [$s2],
            $t->kernel->repo(Tables::class)->pivot('service_worker', 'worker_id', $id, 'service_id'),
            'pravidlá prepíšu ručný výber'
        );
        self::assertSame([$s1, $s2], $t->kernel->repo(Tables::class)->pivot(
            'service_worker',
            'worker_id',
            $w2,
            'service_id'
        ), 'prepočet aj pre neaktívneho pracovníka');
    }

    /**
     * @dataProvider databases
     */
    public function testBlocked(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $day = fn (int $d): string => gmdate('Y-m-d H:i:00', time() + $d * 86400);
        $w   = Fixtures::insert($db, 'workers', ['name' => 'Anna']);
        $res = Fixtures::insert($db, 'resources', ['name' => 'Laser']);
        $old = Fixtures::insert($db, 'blocked', ['start_at' => $day(-41), 'end_at' => $day(-40)]);
        $wk  = Fixtures::insert($db, 'blocked', [
            'start_at' => '2020-01-06 12:00:00', 'end_at' => '2020-01-06 13:00:00', 'repeat_weekly' => 1,
            'repeat_until' => '2030-01-01', 'worker_id' => $w, 'note' => 'Obed',
        ]);
        $new = Fixtures::insert($db, 'blocked', [
            'start_at' => $day(-11), 'end_at' => $day(-10), 'worker_id' => 999, 'resource_id' => $res,
        ]);
        $s     = $t->kernel->get(StaffScreens::class)->blocked();
        $cells = self::cells($t, $s);
        self::assertSame([$new, $wk], array_keys($cells), 'skončené pred viac ako 30 dňami chýbajú');
        self::assertArrayNotHasKey($old, $cells);
        self::assertSame(
            ['1/6/2020 12:00', '1/6/2020 13:00', 'Anna', '—', 'every week until 2030-01-01', 'Obed'],
            $cells[$wk]
        );
        self::assertSame(['?', 'Laser', '—'], [$cells[$new][2], $cells[$new][3], $cells[$new][4]]);
        Fixtures::insert($db, 'blocked', ['start_at' => $day(1), 'end_at' => $day(2), 'repeat_weekly' => 1]);
        self::assertSame('every week', array_values(self::cells($t, $s))[0][4]);
        self::assertSame('Whole business', array_values(self::cells($t, $s))[0][2]);

        $e = $t->kernel->get(Engine::class);
        foreach (
            [
            ['start_at' => 'x', 'end_at' => '2027-03-10T10:00'],
            ['start_at' => '2027-03-10T10:00', 'end_at' => '2027-03-10T10:00'],
            ['start_at' => '2027-03-10T10:00'],
            ] as $in
        ) {
            try {
                $e->save($s, 0, $in);
                self::fail('čaká sa chyba');
            } catch (DomainError $err) {
                self::assertSame(['rzv_input', 400, 'The end must be after the start.'], [
                    $err->errorCode(), $err->status(), $err->getMessage(),
                ]);
            }
        }
        $id = $e->save($s, 0, [
            'start_at' => '2027-03-10T09:00:45', 'end_at' => '2027-03-10T10:30', 'worker_id' => '', 'resource_id' => '',
        ]);
        $r  = (array) $t->kernel->repo(Tables::class)->row('blocked', $id);
        self::assertSame(['2027-03-10 09:00:00', '2027-03-10 10:30:00', null, null], [
            $r['start_at'], $r['end_at'], $r['worker_id'], $r['resource_id'],
        ]);
        self::assertSame([null, null], [$r['buffer_before'], $r['buffer_after']], 'bez rezervy = podľa nastavení');
    }

    /**
     * @dataProvider databases
     */
    public function testBlockedBufferSavedEmptyAsNullAndClamped(string $driver): void
    {
        $t  = $this->kernel($driver);
        $s  = $t->kernel->get(StaffScreens::class)->blocked();
        $e  = $t->kernel->get(Engine::class);
        $in = ['start_at' => '2027-03-10T09:00', 'end_at' => '2027-03-10T10:00'];

        $id = $e->save($s, 0, $in + ['buffer_before' => '45', 'buffer_after' => '0']);
        $r  = (array) $t->kernel->repo(Tables::class)->row('blocked', $id);
        self::assertSame([45, 0], [(int) $r['buffer_before'], (int) $r['buffer_after']], '0 je vlastná hodnota');
        self::assertNotNull($r['buffer_after']);

        $e->save($s, $id, $in + ['buffer_before' => '', 'buffer_after' => '5000']);
        $r = (array) $t->kernel->repo(Tables::class)->row('blocked', $id);
        self::assertNull($r['buffer_before'], 'prázdne = podľa nastavení');
        self::assertSame(720, (int) $r['buffer_after'], 'najviac 12 hodín');

        $e->save($s, $id, $in + ['buffer_before' => '-10', 'buffer_after' => '']);
        $r = (array) $t->kernel->repo(Tables::class)->row('blocked', $id);
        self::assertSame(0, (int) $r['buffer_before'], 'záporná rezerva = 0');
        self::assertNull($r['buffer_after']);
    }
}
