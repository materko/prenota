<?php

/**
 * - Test spojenia PDO, dialektov a schémy nad SQLite aj MySQL.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage;

use Prenota\Core\Storage\DbError;
use Prenota\Core\Storage\FileLock;
use Prenota\Core\Storage\MysqlLock;
use Prenota\Core\Storage\Schema;
use Prenota\Core\Storage\Sql;
use Prenota\Core\Storage\WriteSql;
use Prenota\Core\Storage\MysqlDialect;

final class ConnectionTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testCrud(string $driver): void
    {
        $db = $this->connect($driver);
        $id = $db->insert('tags', ['name' => 'VIP', 'color' => '#f00', 'priority' => 5]);
        self::assertGreaterThan(0, $id);
        $id2 = $db->insert('tags', ['name' => 'Nový', 'color' => null, 'priority' => 1]);
        self::assertSame($id + 1, $id2);

        $row = $db->row('SELECT * FROM ' . $db->table('tags') . ' WHERE id = ?', [$id]);
        self::assertNotNull($row);
        self::assertSame('VIP', $row['name']);
        self::assertSame((string) $id, $row['id'], 'hodnoty sú reťazce ako vo $wpdb');
        self::assertSame('5', $row['priority']);
        self::assertNull($db->row('SELECT * FROM ' . $db->table('tags') . ' WHERE id = ?', [999]));

        $t = $db->table('tags');
        self::assertSame('2', $db->value("SELECT COUNT(*) FROM $t"));
        self::assertNull($db->value("SELECT name FROM $t WHERE id = ?", [999]));
        self::assertSame(['Nový', 'VIP'], $db->column("SELECT name FROM $t ORDER BY priority"));
        self::assertCount(2, $db->select("SELECT * FROM $t WHERE id IN (" . Sql::in([$id, $id2]) . ')', [$id, $id2]));
        self::assertSame([], $db->select("SELECT * FROM $t WHERE id IN (" . Sql::in([]) . ')'));

        self::assertSame(1, $db->update('tags', ['color' => '#0f0'], ['color' => null]), 'null v podmienke = IS NULL');
        self::assertSame('#0f0', $db->value("SELECT color FROM $t WHERE id = ?", [$id2]));
        self::assertSame(1, $db->execute("UPDATE $t SET priority = priority + ? WHERE name = ?", [10, 'VIP']));
        self::assertSame('15', $db->value("SELECT priority FROM $t WHERE id = ?", [$id]));
        self::assertSame(1, $db->delete('tags', ['id' => $id]));
        self::assertSame('1', $db->value("SELECT COUNT(*) FROM $t"));
    }

    /**
     * @dataProvider databases
     */
    public function testQuestionMarkInsideStringAndPercent(string $driver): void
    {
        $db = $this->connect($driver);
        $t  = $db->table('tags');
        $db->insert('tags', ['name' => '100 % ? áno', 'priority' => 0]);
        self::assertSame('100 % ? áno', $db->value("SELECT name FROM $t WHERE name LIKE '%?%' AND priority = ?", [0]));
    }

    /**
     * @dataProvider databases
     */
    public function testTransaction(string $driver): void
    {
        $db = $this->connect($driver);
        $t  = $db->table('tags');
        $db->transaction(function () use ($db): void {
            $db->insert('tags', ['name' => 'a', 'priority' => 0]);
            $db->transaction(fn () => $db->insert('tags', ['name' => 'b', 'priority' => 0]));
        });
        self::assertSame('2', $db->value("SELECT COUNT(*) FROM $t"));
        try {
            $db->transaction(function () use ($db): void {
                $db->insert('tags', ['name' => 'c', 'priority' => 0]);
                throw new \RuntimeException('stop');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('stop', $e->getMessage());
        }
        self::assertSame('2', $db->value("SELECT COUNT(*) FROM $t"), 'ROLLBACK zrušil vloženie');
        self::assertSame(5, $db->transaction(fn () => 5));
    }

    /**
     * @dataProvider databases
     */
    public function testErrorsThrow(string $driver): void
    {
        $db = $this->connect($driver);
        $this->expectException(\PDOException::class);
        $db->select('SELECT nie_je_stlpec FROM ' . $db->table('tags'));
    }

    /**
     * @dataProvider databases
     */
    public function testDialect(string $driver): void
    {
        $db = $this->connect($driver);
        $d  = $db->dialect();
        self::assertSame($driver, $d->name());
        self::assertSame('7', $db->value('SELECT ' . $d->greatest('?', '?', '?'), [3, 7, 5]));
        self::assertSame('0', $db->value('SELECT ' . $d->greatest('0', '? - ?'), [2, 5]));
        self::assertSame('3', $db->value('SELECT ' . $d->least('?', '?'), [3, 7]));
        self::assertSame('Ján Novák', $db->value('SELECT ' . $d->concat('?', "' '", '?'), ['Ján', 'Novák']));
        $span = ['2027-03-10 09:00:00', '2027-03-10 10:35:00'];
        self::assertSame('95', $db->value('SELECT ' . $d->minutesBetween('?', '?'), $span));
        $ago = 'SELECT ' . $d->minutesBetween($d->daysAgo(30), $d->daysAgo(0));
        self::assertContains($db->value($ago), ['43200', '43201']);
        self::assertSame('1', $db->value('SELECT ? < ' . $d->daysAgo(30), ['2000-01-01 00:00:00']));
        self::assertSame('0', $db->value('SELECT ? < ' . $d->daysAgo(30), ['2999-01-01 00:00:00']));
        // 10. 3. 2027 je streda (2), 14. 3. 2027 nedeľa (6), 8. 3. 2027 pondelok (0).
        self::assertSame('2', $db->value('SELECT ' . $d->weekday('?'), ['2027-03-10 09:00:00']));
        self::assertSame('6', $db->value('SELECT ' . $d->weekday('?'), ['2027-03-14 23:59:00']));
        self::assertSame('0', $db->value('SELECT ' . $d->weekday('?'), ['2027-03-08 00:00:00']));
        self::assertSame('9', $db->value('SELECT ' . $d->hour('?'), ['2027-03-10 09:45:00']));
        self::assertSame('2027-03-10', $db->value('SELECT DATE(?)', ['2027-03-10 09:45:00']));

        $t = $db->table('tags');
        $db->insert('tags', ['name' => 'a_b%c', 'priority' => 0]);
        $db->insert('tags', ['name' => 'aXbYc', 'priority' => 0]);
        $like = "SELECT name FROM $t WHERE name LIKE ? " . $d->likeEscape();
        self::assertSame(['a_b%c'], $db->column($like, [Sql::like('_b%')]));
        // Radenie textu sa líši (SQLite triedi podľa bajtov), preto sa porovná zoradené v PHP.
        $all = $db->column($like, ['a%']);
        sort($all);
        self::assertSame(['aXbYc', 'a_b%c'], $all);
    }

    /**
     * @dataProvider databases
     */
    public function testInsertIgnore(string $driver): void
    {
        $db  = $this->connect($driver);
        $d   = $db->dialect();
        $t   = $db->table('calendar_events');
        $sql = $d->insertIgnore() . " $t (calendar_id, booking_id, dirty) VALUES (?, ?, 1)";
        self::assertSame(1, $db->execute($sql, [1, 5]));
        self::assertSame(0, $db->execute($sql, [1, 5]), 'duplicitný kľúč preskočený');
        self::assertSame('1', $db->value("SELECT COUNT(*) FROM $t"));
    }

    /**
     * @dataProvider databases
     */
    public function testUniqueKeyAndDefaults(string $driver): void
    {
        $db = $this->connect($driver);
        $db->insert('coupons', ['code' => 'LETO', 'created_at' => '2027-01-01 00:00:00']);
        $row = $db->row('SELECT * FROM ' . $db->table('coupons') . ' WHERE code = ?', ['LETO']);
        self::assertNotNull($row);
        self::assertSame('0', (string) $row['uses'], 'predvolená hodnota zo schémy');
        $this->expectException(\PDOException::class);
        $db->insert('coupons', ['code' => 'LETO', 'created_at' => '2027-01-01 00:00:00']);
    }

    public function testSchema(): void
    {
        $tables = Schema::tables();
        self::assertCount(26, $tables);
        self::assertContains('bookings', $tables);
        $mysql = Schema::mysql('wp_rzv_', 'X');
        self::assertCount(26, $mysql);
        self::assertStringStartsWith('CREATE TABLE wp_rzv_categories (', $mysql[0]);
        self::assertStringEndsWith(') X;', $mysql[0]);
        self::assertStringContainsString('PRIMARY KEY  (id)', $mysql[0], 'dbDelta potrebuje dve medzery');
        $sqlite = implode("\n", Schema::sqlite('rzv_'));
        self::assertStringContainsString('id INTEGER PRIMARY KEY AUTOINCREMENT', $sqlite);
        self::assertStringContainsString('CREATE UNIQUE INDEX rzv_coupons_code ON rzv_coupons (code)', $sqlite);
        self::assertStringContainsString('ON rzv_payments (provider_ref)', $sqlite, 'bez dĺžky kľúča');
        self::assertStringNotContainsString('AUTO_INCREMENT', $sqlite);
    }

    public function testWriteSqlNeedsValues(): void
    {
        $d = new MysqlDialect();
        self::assertSame(
            ['UPDATE `t` SET `a` = ? WHERE `b` IS NULL AND `c` = ?', [1, 2]],
            WriteSql::update($d, 't', ['a' => 1], ['b' => null, 'c' => 2])
        );
        $this->expectException(\InvalidArgumentException::class);
        WriteSql::delete($d, 't', []);
    }

    public function testFileLock(): void
    {
        $dir = sys_get_temp_dir();
        $a   = new FileLock($dir);
        $b   = new FileLock($dir);
        self::assertTrue($a->acquire('rzv_test_lock', 0));
        self::assertTrue($a->acquire('rzv_test_lock', 0), 'ten istý držiteľ');
        self::assertFalse($b->acquire('rzv_test_lock', 0), 'iný držiteľ nečaká');
        $a->release('rzv_test_lock');
        self::assertTrue($b->acquire('rzv_test_lock', 0));
        $b->release('rzv_test_lock');
    }

    public function testMysqlLock(): void
    {
        $a = new MysqlLock(self::mysql());
        $b = new MysqlLock(self::mysql());
        self::assertTrue($a->acquire('rzv_test_lock', 0));
        self::assertFalse($b->acquire('rzv_test_lock', 0));
        $a->release('rzv_test_lock');
        self::assertTrue($b->acquire('rzv_test_lock', 0));
        $b->release('rzv_test_lock');
    }

    public function testDbErrorType(): void
    {
        self::assertInstanceOf(\RuntimeException::class, new DbError('x'));
    }
}
