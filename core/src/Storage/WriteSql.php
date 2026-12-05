<?php

/**
 * - Zostaví príkazy INSERT, UPDATE a DELETE z polí „stĺpec => hodnota“.
 * - Mená stĺpcov sú z kódu. Hodnoty idú cez „?“.
 * - Podmienka s hodnotou null dá „IS NULL“ (rovnako ako update vo wpdb).
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

final class WriteSql
{
    /**
     * @param array<string,scalar|null> $data Stĺpec => hodnota.
     * @return array{0:string,1:list<scalar|null>}
     */
    public static function insert(Dialect $d, string $table, array $data): array
    {
        if (!$data) {
            throw new \InvalidArgumentException('Insert needs at least one column.');
        }
        $cols = implode(', ', array_map([$d, 'quote'], array_keys($data)));
        $sql  = 'INSERT INTO ' . $d->quote($table) . ' (' . $cols . ') VALUES (' . Sql::in($data) . ')';
        return [$sql, array_values($data)];
    }

    /**
     * @param array<string,scalar|null> $data  Stĺpec => nová hodnota.
     * @param array<string,scalar|null> $where Stĺpec => hodnota.
     * @return array{0:string,1:list<scalar|null>}
     */
    public static function update(Dialect $d, string $table, array $data, array $where): array
    {
        if (!$data || !$where) {
            throw new \InvalidArgumentException('Update needs columns and a condition.');
        }
        $set = [];
        foreach (array_keys($data) as $col) {
            $set[] = $d->quote($col) . ' = ?';
        }
        [$cond, $params] = self::where($d, $where);
        $sql = 'UPDATE ' . $d->quote($table) . ' SET ' . implode(', ', $set) . ' WHERE ' . $cond;
        return [$sql, array_merge(array_values($data), $params)];
    }

    /**
     * @param array<string,scalar|null> $where Stĺpec => hodnota.
     * @return array{0:string,1:list<scalar|null>}
     */
    public static function delete(Dialect $d, string $table, array $where): array
    {
        if (!$where) {
            throw new \InvalidArgumentException('Delete needs a condition.');
        }
        [$cond, $params] = self::where($d, $where);
        return ['DELETE FROM ' . $d->quote($table) . ' WHERE ' . $cond, $params];
    }

    /**
     * @param array<string,scalar|null> $where Stĺpec => hodnota.
     * @return array{0:string,1:list<scalar|null>}
     */
    private static function where(Dialect $d, array $where): array
    {
        $parts  = [];
        $params = [];
        foreach ($where as $col => $value) {
            if (null === $value) {
                $parts[] = $d->quote($col) . ' IS NULL';
                continue;
            }
            $parts[]  = $d->quote($col) . ' = ?';
            $params[] = $value;
        }
        return [implode(' AND ', $parts), $params];
    }
}
