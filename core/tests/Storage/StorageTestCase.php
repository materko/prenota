<?php

/**
 * - Základ testov úložiska: rovnaký test beží nad SQLite v pamäti aj nad MySQL.
 * - MySQL potrebuje premenné PRENOTA_TEST_MYSQL_DSN, _USER a _PASSWORD, inak sa test preskočí.
 * - Tabuľky MySQL majú predponu t_rzv_. Inú predponu dá premenná PRENOTA_TEST_MYSQL_PREFIX.
 * - Tabuľky sa vytvoria raz za beh. Pred každým testom sa vyprázdnia.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Storage\Schema;

abstract class StorageTestCase extends TestCase
{
    private static bool $mysqlReady = false;

    /**
     * @return array<string,array{0:string}>
     */
    public static function databases(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql']];
    }

    protected function connect(string $driver): PdoConnection
    {
        if ('sqlite' === $driver) {
            $db = PdoConnection::sqlite(':memory:');
            Schema::create($db, 'rzv_');
            return $db;
        }
        $db = self::mysql();
        if (!self::$mysqlReady) {
            foreach ($db->column('SHOW TABLES LIKE ?', [addcslashes(self::prefix(), '_') . '%']) as $t) {
                $db->execute('DROP TABLE `' . $t . '`');
            }
            Schema::create($db, self::prefix(), 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            self::$mysqlReady = true;
        }
        foreach (Schema::tables() as $t) {
            $db->execute('TRUNCATE TABLE `' . self::prefix() . $t . '`');
        }
        return $db;
    }

    /**
     * Predpona tabuliek MySQL pre tento beh.
     */
    protected static function prefix(): string
    {
        return (string) (getenv('PRENOTA_TEST_MYSQL_PREFIX') ?: 't_rzv_');
    }

    /**
     * Nové spojenie na testovaciu MySQL (alebo preskočenie testu).
     */
    protected static function mysql(): PdoConnection
    {
        $dsn = (string) getenv('PRENOTA_TEST_MYSQL_DSN');
        if ('' === $dsn) {
            self::markTestSkipped('MySQL: PRENOTA_TEST_MYSQL_DSN is not set.');
        }
        return PdoConnection::mysql(
            $dsn,
            (string) getenv('PRENOTA_TEST_MYSQL_USER'),
            (string) getenv('PRENOTA_TEST_MYSQL_PASSWORD'),
            self::prefix()
        );
    }
}
