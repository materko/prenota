<?php

/**
 * - Test triedenia textu v SQLite (Collation) a radenia SqliteDialect::orderBy().
 * - Slovenské a české mená s Č, Š, Ž, Ä, Ô, Ř a ch triedi rovnako ako MySQL s utf8mb4_unicode_ci,
 *   utf8mb4_slovak_ci a utf8mb4_czech_ci.
 * - Porovnanie s MySQL beží len s premennými PRENOTA_TEST_MYSQL_*, inak sa preskočí.
 * - Cesta cez intl beží len s rozšírením intl, inak sa preskočí.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage;

use Prenota\Core\Storage\Collation;
use Prenota\Core\Storage\MysqlDialect;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Storage\SqliteDialect;

final class CollationTest extends StorageTestCase
{
    /**
     * Mená v poradí vloženia.
     */
    private const NAMES = [
        'Zuzana', 'Čaba', 'Cyril', 'Šimon', 'Sára', 'Hana', 'Chlapec', 'Ivan', 'Žofia', 'Ábel', 'adam',
        'Ôsmy', 'Osa', 'Ärger', 'Azúr', 'Ľubo', 'Lukáš', 'Ďuro', 'Dana', 'Řeka', 'Rudo',
    ];

    /**
     * Všeobecné pravidlá (utf8mb4_unicode_ci): diakritika ani veľkosť písmen nerozhodujú.
     */
    private const GENERAL = [
        'Ábel', 'adam', 'Ärger', 'Azúr', 'Čaba', 'Chlapec', 'Cyril', 'Dana', 'Ďuro', 'Hana', 'Ivan',
        'Ľubo', 'Lukáš', 'Osa', 'Ôsmy', 'Řeka', 'Rudo', 'Sára', 'Šimon', 'Žofia', 'Zuzana',
    ];

    /**
     * Slovenčina (utf8mb4_slovak_ci): ä za a, č za c, ch za h, ô za o, š za s, ž za z.
     */
    private const SLOVAK = [
        'Ábel', 'adam', 'Azúr', 'Ärger', 'Cyril', 'Čaba', 'Dana', 'Ďuro', 'Hana', 'Chlapec', 'Ivan',
        'Ľubo', 'Lukáš', 'Osa', 'Ôsmy', 'Řeka', 'Rudo', 'Sára', 'Šimon', 'Zuzana', 'Žofia',
    ];

    /**
     * Čeština (utf8mb4_czech_ci): č za c, ch za h, ř za r, š za s, ž za z.
     */
    private const CZECH = [
        'Ábel', 'adam', 'Ärger', 'Azúr', 'Cyril', 'Čaba', 'Dana', 'Ďuro', 'Hana', 'Chlapec', 'Ivan',
        'Ľubo', 'Lukáš', 'Osa', 'Ôsmy', 'Rudo', 'Řeka', 'Sára', 'Šimon', 'Zuzana', 'Žofia',
    ];

    /**
     * @return array<string,array{0:string,1:list<string>}>
     */
    public static function locales(): array
    {
        return [
            'všeobecné'  => ['', self::GENERAL],
            'angličtina' => ['en_US', self::GENERAL],
            'slovenčina' => ['sk_SK', self::SLOVAK],
            'čeština'    => ['cs_CZ', self::CZECH],
        ];
    }

    /**
     * @dataProvider locales
     * @param list<string> $expected
     */
    public function testTableWithoutIntl(string $locale, array $expected): void
    {
        $c = new Collation($locale, false);
        self::assertFalse($c->usesIntl());
        self::assertSame($expected, self::sorted($c));
    }

    /**
     * @dataProvider locales
     * @param list<string> $expected
     */
    public function testIntlGivesSameOrder(string $locale, array $expected): void
    {
        if (!class_exists(\Collator::class)) {
            self::markTestSkipped('intl is not loaded.');
        }
        self::assertSame($expected, self::sorted(new Collation($locale)));
    }

    public function testCaseAndAccentsAreEqualExceptLanguageLetters(): void
    {
        $general = new Collation('', false);
        self::assertSame(0, $general->compare('Anna', 'anna'));
        self::assertSame(0, $general->compare('Čaba', 'Caba'));
        self::assertSame(-1, $general->compare('Caba', 'Cyril'));
        $sk = new Collation('sk_SK', false);
        self::assertSame(0, $sk->compare('ANNA', 'Anna'));
        self::assertSame(0, $sk->compare('Ďuro', 'Duro'), 'ď je v slovenčine len d s diakritikou');
        self::assertSame(1, $sk->compare('Čaba', 'Cyril'));
        self::assertSame(1, $sk->compare('CHLAPEC', 'Hz'));
        self::assertSame(-1, $sk->compare('Chlapec', 'Ivan'));
        self::assertSame(-1, $sk->compare('', 'a'));
        self::assertSame("c\x7faba", $sk->key('ČABA'));
    }

    public function testSqliteConnectionSortsWithLocale(): void
    {
        foreach (['' => self::GENERAL, 'sk_SK' => self::SLOVAK] as $locale => $expected) {
            $db = PdoConnection::sqlite(':memory:', 'rzv_', (string) $locale);
            self::assertSame($expected, self::fromSql($db, 'name COLLATE ' . Collation::NAME . ', id'));
            self::assertSame(array_reverse($expected), self::fromSql($db, 'name COLLATE PRENOTA DESC, id'));
        }
        $bytes = self::fromSql(PdoConnection::sqlite(':memory:'), 'name');
        self::assertLessThan(
            array_search('Čaba', $bytes, true),
            array_search('Zuzana', $bytes, true),
            'bez COLLATE triedi SQLite podľa bajtov (Č za Z)'
        );
    }

    public function testSqliteConnectionWithoutDeprecation(): void
    {
        $notices = [];
        set_error_handler(static function (int $no, string $msg) use (&$notices): bool {
            $notices[] = $msg;
            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);
        try {
            $db = PdoConnection::sqlite(':memory:', 'rzv_', 'sk_SK');
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $notices, 'PHP 8.5: bez upozornenia o sqliteCreateCollation');
        if (PHP_VERSION_ID >= 80400) {
            self::assertSame('Pdo\\Sqlite', get_class($db->pdo()));
        }
        self::assertSame(self::SLOVAK, self::fromSql($db, 'name COLLATE ' . Collation::NAME . ', id'));
    }

    public function testSqliteNumbersAndNullsKeepTheirOrder(): void
    {
        $db = PdoConnection::sqlite(':memory:', 'rzv_', 'sk_SK');
        $db->execute('CREATE TABLE x (id INTEGER PRIMARY KEY, v)');
        foreach ([10, 9, null, 'b', 'Á'] as $v) {
            $db->execute('INSERT INTO x (v) VALUES (?)', [$v]);
        }
        self::assertSame(
            [null, '9', '10', 'Á', 'b'],
            $db->column('SELECT v FROM x ORDER BY v COLLATE PRENOTA, id'),
            'čísla podľa hodnoty, NULL prvé, text podľa jazyka'
        );
    }

    /**
     * @dataProvider mysqlCollations
     * @param list<string> $expected
     */
    public function testMysqlCollationsGiveTheSameOrder(string $collation, array $expected): void
    {
        $db = self::mysql();
        $db->execute('CREATE TEMPORARY TABLE t_collation (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50))'
            . ' DEFAULT CHARSET utf8mb4 COLLATE ' . $collation);
        foreach (self::NAMES as $n) {
            $db->execute('INSERT INTO t_collation (name) VALUES (?)', [$n]);
        }
        self::assertSame($expected, $db->column('SELECT name FROM t_collation ORDER BY name, id'));
        $db->execute('DROP TEMPORARY TABLE t_collation');
    }

    /**
     * @return array<string,array{0:string,1:list<string>}>
     */
    public static function mysqlCollations(): array
    {
        return [
            'unicode' => ['utf8mb4_unicode_ci', self::GENERAL],
            'slovak'  => ['utf8mb4_slovak_ci', self::SLOVAK],
            'czech'   => ['utf8mb4_czech_ci', self::CZECH],
        ];
    }

    public function testDialectOrderBy(): void
    {
        $sqlite = new SqliteDialect();
        self::assertSame(
            'priority DESC, name COLLATE PRENOTA ASC, id ASC',
            $sqlite->orderBy('priority DESC, name ASC, id ASC')
        );
        self::assertSame(
            'last_name COLLATE PRENOTA ASC, first_name COLLATE PRENOTA ASC',
            $sqlite->orderBy('last_name ASC, first_name ASC')
        );
        self::assertSame('s.name COLLATE PRENOTA desc', $sqlite->orderBy('s.name desc'));
        self::assertSame('label COLLATE PRENOTA', $sqlite->orderBy('label'));
        self::assertSame('start_at DESC, id', $sqlite->orderBy('start_at DESC, id'));
        self::assertSame('priority DESC, id ASC', $sqlite->orderBy('priority DESC,id ASC'));
        self::assertSame('LOWER(name) ASC', $sqlite->orderBy('LOWER(name) ASC'), 'výraz ostane bez zmeny');
        $mysql = new MysqlDialect();
        self::assertSame('priority DESC, name ASC, id ASC', $mysql->orderBy('priority DESC, name ASC, id ASC'));
        self::assertSame('last_name', $mysql->orderBy('last_name'));
    }

    /**
     * Mená zoradené porovnaním Collation.
     *
     * @return list<string>
     */
    private static function sorted(Collation $c): array
    {
        $names = self::NAMES;
        usort($names, [$c, 'compare']);
        return $names;
    }

    /**
     * Mená z tabuľky SQLite v poradí ORDER BY $order.
     *
     * @return list<string>
     */
    private static function fromSql(PdoConnection $db, string $order): array
    {
        $db->execute('CREATE TABLE IF NOT EXISTS t (id INTEGER PRIMARY KEY, name TEXT)');
        if ('0' === $db->value('SELECT COUNT(*) FROM t')) {
            foreach (self::NAMES as $n) {
                $db->execute('INSERT INTO t (name) VALUES (?)', [$n]);
            }
        }
        return array_map('strval', $db->column('SELECT name FROM t ORDER BY ' . $order));
    }
}
