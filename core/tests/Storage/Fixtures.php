<?php

/**
 * - Vloženie testovacích riadkov: povinné stĺpce bez predvolenej hodnoty doplní podľa schémy.
 * - Stĺpce s jedinečným kľúčom (token, code) dostanú jedinečnú hodnotu.
 * - Test zadá len stĺpce, ktoré overuje.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage;

use Prenota\Core\Port\Connection;
use Prenota\Core\Storage\Schema;

final class Fixtures
{
    public const TIME = '2027-01-01 00:00:00';

    /**
     * @var array<string,array<string,string>>|null Tabuľka => [stĺpec => typ] pre povinné stĺpce.
     */
    private static ?array $required = null;

    /**
     * @var array<string,list<string>>|null Tabuľka => stĺpce s jedinečným kľúčom.
     */
    private static ?array $unique = null;

    private static int $seq = 0;

    /**
     * Vloží riadok a vráti ID.
     *
     * @param array<string,scalar|null> $data Zadané stĺpce.
     */
    public static function insert(Connection $db, string $table, array $data = []): int
    {
        self::parse();
        foreach (self::$required[$table] ?? [] as $col => $type) {
            if (array_key_exists($col, $data)) {
                continue;
            }
            $data[$col] = self::value($type, in_array($col, self::$unique[$table] ?? [], true));
        }
        return $db->insert($table, $data);
    }

    private static function value(string $type, bool $unique): string|int
    {
        $type = strtoupper($type);
        if ($unique) {
            return 'u' . (++self::$seq) . bin2hex(random_bytes(4));
        }
        if (str_starts_with($type, 'DATETIME')) {
            return self::TIME;
        }
        if (str_starts_with($type, 'DATE')) {
            return substr(self::TIME, 0, 10);
        }
        if (preg_match('/INT|DECIMAL/', $type)) {
            return 0;
        }
        return '';
    }

    private static function parse(): void
    {
        if (null !== self::$required) {
            return;
        }
        self::$required = [];
        self::$unique   = [];
        foreach (Schema::mysql('') as $ddl) {
            if (!preg_match('/CREATE TABLE (\w+) \((.*)\)/s', $ddl, $m)) {
                continue;
            }
            $table = $m[1];
            foreach (preg_split('/,\s*\n/', trim($m[2])) ?: [] as $line) {
                $line = trim($line);
                if (preg_match('/^UNIQUE KEY \w+ \((\w+)\)$/', $line, $k)) {
                    self::$unique[$table][] = $k[1];
                    continue;
                }
                if (!preg_match('/^(\w+) (\w+)/', $line, $c) || in_array($c[1], ['PRIMARY', 'KEY', 'UNIQUE'], true)) {
                    continue;
                }
                $required = str_contains($line, 'NOT NULL') && !str_contains($line, 'DEFAULT');
                if ($required && !str_contains($line, 'AUTO_INCREMENT')) {
                    self::$required[$table][$c[1]] = $c[2];
                }
            }
        }
    }
}
