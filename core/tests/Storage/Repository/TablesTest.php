<?php

/**
 * - Test spoločných dotazov nad tabuľkami (Db::row, Db::all, väzby pivot v plugine).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class TablesTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testRowAndAll(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new Tables($db);
        $a  = $db->insert('tags', ['name' => 'A', 'priority' => 1]);
        $b  = $db->insert('tags', ['name' => 'B', 'priority' => 5]);
        $c  = $db->insert('tags', ['name' => 'C', 'priority' => 5, 'alert' => 1]);
        self::assertSame('A', $r->row('tags', $a)['name'] ?? null);
        self::assertNull($r->row('tags', 999));
        self::assertSame(['B', 'C', 'A'], array_column($r->all('tags'), 'name'), 'predvolene priority DESC, id ASC');
        self::assertSame(['C'], array_column($r->all('tags', 'alert = 1'), 'name'));
        self::assertSame(['A', 'B'], array_column($r->all('tags', 'id <> ?', 'id', [$c]), 'name'));
        self::assertSame([$b], array_map('intval', array_column($r->all('tags', 'name = ?', 'id', ['B']), 'id')));
    }

    /**
     * Mená s diakritikou: SQLite (triedenie PRENOTA) dá rovnaké poradie ako MySQL s utf8mb4_unicode_ci.
     *
     * @dataProvider databases
     */
    public function testAllSortsNamesLikeMysql(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new Tables($db);
        foreach (['Žofia', 'zuzana', 'Šimon', 'Sára', 'Chlapec', 'Čaba', 'Caba', 'Cyril', 'Ábel', 'adam'] as $n) {
            $db->insert('tags', ['name' => $n, 'priority' => 0]);
        }
        $db->insert('tags', ['name' => 'Ďalší', 'priority' => 3]);
        self::assertSame(
            ['Ďalší', 'Ábel', 'adam', 'Čaba', 'Caba', 'Chlapec', 'Cyril', 'Sára', 'Šimon', 'Žofia', 'zuzana'],
            array_column($r->all('tags', '1=1', 'priority DESC, name ASC, id ASC'), 'name'),
            'Č = C a Ž = Z ako v utf8mb4_unicode_ci, zhoda rozhodne podľa id'
        );
        self::assertSame(
            ['zuzana', 'Žofia', 'Šimon', 'Sára', 'Ďalší', 'Cyril', 'Chlapec', 'Čaba', 'Caba', 'adam', 'Ábel'],
            array_column($r->all('tags', '1=1', 'name DESC, id ASC'), 'name')
        );
    }

    /**
     * @dataProvider databases
     */
    public function testPivot(string $driver): void
    {
        $r = new Tables($this->connect($driver));
        $r->setPivot('service_worker', 'service_id', 5, 'worker_id', [3, '4', 0, 3, 7]);
        $r->setPivot('service_worker', 'service_id', 6, 'worker_id', [3]);
        $ids = $r->pivot('service_worker', 'service_id', 5, 'worker_id');
        sort($ids);
        self::assertSame([3, 4, 7], $ids, 'bez nuly a duplicít');
        self::assertSame([5, 6], $this->sorted($r->pivot('service_worker', 'worker_id', 3, 'service_id')));
        $map = $r->pivotMap('service_worker', 'service_id', 'worker_id');
        ksort($map);
        self::assertSame([5, 6], array_keys($map));
        self::assertSame([3, 4, 7], $this->sorted($map[5]));
        $r->setPivot('service_worker', 'service_id', 5, 'worker_id', []);
        self::assertSame([], $r->pivot('service_worker', 'service_id', 5, 'worker_id'));
        self::assertSame([3], $r->pivot('service_worker', 'service_id', 6, 'worker_id'), 'iný kľúč ostal');
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private function sorted(array $ids): array
    {
        sort($ids);
        return $ids;
    }
}
