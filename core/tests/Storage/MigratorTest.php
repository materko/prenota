<?php

/**
 * - Test migrácie: nová inštalácia, aktualizácia starej tabuľky, chyba príkazu a dátová migrácia v5.
 * - Beží nad SQLite v pamäti aj nad MySQL s predponou <predpona>m_.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage;

use Prenota\Core\Port\Connection;
use Prenota\Core\Storage\Migrator;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Storage\Schema;
use Prenota\Core\Tests\TestKernel;

final class MigratorTest extends StorageTestCase
{
    /**
     * Prázdna databáza s vlastnou predponou.
     */
    private function empty(string $driver): PdoConnection
    {
        if ('sqlite' === $driver) {
            return PdoConnection::sqlite(':memory:', 'm_');
        }
        $prefix = self::prefix() . 'm_';
        $db     = PdoConnection::mysql(
            (string) getenv('PRENOTA_TEST_MYSQL_DSN'),
            (string) getenv('PRENOTA_TEST_MYSQL_USER'),
            (string) getenv('PRENOTA_TEST_MYSQL_PASSWORD'),
            $prefix
        );
        foreach ($db->column('SHOW TABLES LIKE ?', [addcslashes($prefix, '_') . '%']) as $t) {
            $db->execute('DROP TABLE `' . $t . '`');
        }
        return $db;
    }

    private function migrator(Connection $db): Migrator
    {
        return (new TestKernel([], null, $db))->kernel->get(Migrator::class);
    }

    /**
     * @return list<string>
     */
    private function columns(Connection $db, string $table, string $driver): array
    {
        $t   = $db->table($table);
        $sql = 'sqlite' === $driver
            ? 'SELECT name FROM pragma_table_info(?)'
            : 'SELECT COLUMN_NAME FROM information_schema.COLUMNS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION';
        return array_map('strval', $db->column($sql, [$t]));
    }

    /**
     * @return list<string>
     */
    private function indexes(Connection $db, string $table, string $driver): array
    {
        $t   = $db->table($table);
        $sql = 'sqlite' === $driver
            ? 'SELECT name FROM pragma_index_list(?)'
            : 'SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?';
        return array_values(array_unique(array_map('strval', $db->column($sql, [$t]))));
    }

    /**
     * @dataProvider databases
     */
    public function testFreshInstallAndRepeat(string $driver): void
    {
        if ('mysql' === $driver) {
            self::mysql();
        }
        $db = $this->empty($driver);
        $m  = $this->migrator($db);
        $done = $m->schema();
        self::assertSame([], $m->errors());
        self::assertCount(26, array_filter($done, fn(string $s): bool => str_starts_with($s, 'CREATE TABLE')));
        foreach (Schema::tables() as $t) {
            self::assertNotSame([], $this->columns($db, $t, $driver), $t);
        }
        $again = $m->schema();
        self::assertSame([], $m->errors());
        foreach ($again as $sql) {
            $int = '/^ALTER TABLE \w+ CHANGE COLUMN `\w+` \w+ (TINYINT|SMALLINT|INT|BIGINT)\b/';
            self::assertMatchesRegularExpression($int, $sql, 'druhý beh len prepíše šírku celých čísel (MariaDB)');
        }
        if ('sqlite' === $driver) {
            self::assertSame([], $again);
        }
    }

    /**
     * @dataProvider databases
     */
    public function testUpgradeOldTable(string $driver): void
    {
        if ('mysql' === $driver) {
            self::mysql();
        }
        $db = $this->empty($driver);
        $t  = $db->table('services');
        $id = 'sqlite' === $driver
            ? 'id INTEGER PRIMARY KEY AUTOINCREMENT'
            : 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY (id)';
        $old = "name VARCHAR(100) NOT NULL, kind VARCHAR(10) NOT NULL DEFAULT 'x', legacy TEXT NULL";
        $db->execute("CREATE TABLE $t ($id, $old)");
        $db->insert('services', ['name' => 'Strih', 'kind' => 'service']);
        $m    = $this->migrator($db);
        $done = implode("\n", $m->schema());
        self::assertSame([], $m->errors());
        $cols = $this->columns($db, 'services', $driver);
        self::assertContains('price_text', $cols);
        self::assertContains('legacy', $cols, 'starý stĺpec ostane');
        self::assertSame('price_from', end($cols), 'nový stĺpec na koniec, v poradí schémy');
        $names = array_map(
            fn(string $i): string => 'sqlite' === $driver ? $i : $t . '_' . $i,
            $this->indexes($db, 'services', $driver)
        );
        self::assertContains($t . '_category_id', $names);
        self::assertSame('Strih', $db->value('SELECT name FROM ' . $t));
        if ('mysql' === $driver) {
            self::assertStringContainsString("CHANGE COLUMN `name` name VARCHAR(190) NOT NULL", $done);
            self::assertStringContainsString("ALTER COLUMN `kind` SET DEFAULT 'service'", $done);
            $sql  = 'SELECT COLUMN_TYPE FROM information_schema.COLUMNS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?';
            $type = $db->value($sql, [$t, 'name']);
            self::assertSame('varchar(190)', $type);
        }
        $db->execute('DROP TABLE ' . $t);
    }

    /**
     * @dataProvider databases
     */
    public function testFailedStatementIsCollected(string $driver): void
    {
        if ('mysql' === $driver) {
            self::mysql();
        }
        $db = $this->empty($driver);
        $t  = $db->table('categories');
        $id = 'sqlite' === $driver
            ? 'id INTEGER PRIMARY KEY AUTOINCREMENT'
            : 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, PRIMARY KEY (id)';
        $db->execute("CREATE TABLE $t ($id, name VARCHAR(190) NOT NULL)");
        $ix = 'sqlite' === $driver ? $t . '_cennik_ref' : 'cennik_ref';
        $db->execute("CREATE INDEX $ix ON $t (name)");
        $m = $this->migrator($db);
        $m->schema();
        $errors = $m->errors();
        if ('mysql' === $driver) {
            self::assertCount(1, $errors, 'index s rovnakým menom a iným stĺpcom (ako dbDelta)');
            self::assertStringContainsString('ADD KEY cennik_ref', $errors[0]);
        } else {
            self::assertSame([], $errors, 'SQLite index s existujúcim menom nemení');
        }
        self::assertContains('cennik_ref', $this->columns($db, 'categories', $driver));
        self::assertNotSame([], $this->columns($db, 'bookings', $driver), 'ostatné tabuľky vzniknú');
    }

    /**
     * @dataProvider databases
     */
    public function testRunAndMigrateV5(string $driver): void
    {
        if ('mysql' === $driver) {
            self::mysql();
        }
        $db     = $this->empty($driver);
        $kernel = (new TestKernel([], null, $db))->kernel;
        $m      = $kernel->get(Migrator::class);
        $m->schema();
        $customer = ['first_name' => 'Eva', 'tags' => 'VIP; Nový ,', 'created_at' => '2027-01-01 00:00:00'];
        $db->insert('customers', $customer);
        $db->insert('fields', ['label' => 'Otázka', 'all_services' => 0, 'applies' => 'all']);
        self::assertTrue($m->run());
        self::assertSame(Migrator::VERSION, $kernel->options()->get(Migrator::OPTION));
        self::assertSame(1, $kernel->options()->get('rzv_migrated_v5'));
        $tags = $this->sorted($db->column('SELECT name FROM ' . $db->table('tags')));
        self::assertSame(['Allergy', 'Forgetful', 'Nový', 'VIP'], $tags);
        self::assertSame('2', $db->value('SELECT COUNT(*) FROM ' . $db->table('customer_tag')));
        self::assertSame('selected', $db->value('SELECT applies FROM ' . $db->table('fields')));
        self::assertFalse($m->run(), 'aktuálna verzia → nič');
        $kernel->options()->set(Migrator::OPTION, 6);
        $db->execute('DELETE FROM ' . $db->table('tags'));
        self::assertTrue($m->run());
        $count = 'SELECT COUNT(*) FROM ' . $db->table('tags');
        self::assertSame('0', $db->value($count), 'v5 beží len z verzie pod 5');
        $m->migrateV5();
        self::assertSame('0', $db->value($count), 'v5 beží raz');
    }

    /**
     * @param list<mixed> $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        $out = array_map('strval', $values);
        sort($out);
        return $out;
    }
}
