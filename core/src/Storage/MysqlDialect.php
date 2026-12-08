<?php

/**
 * - SQL pre MySQL a MariaDB.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

final class MysqlDialect implements Dialect
{
    public function name(): string
    {
        return 'mysql';
    }

    public function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    public function greatest(string ...$exprs): string
    {
        return 'GREATEST(' . implode(', ', $exprs) . ')';
    }

    public function least(string ...$exprs): string
    {
        return 'LEAST(' . implode(', ', $exprs) . ')';
    }

    public function concat(string ...$parts): string
    {
        return 'CONCAT(' . implode(', ', $parts) . ')';
    }

    public function minutesBetween(string $start, string $end): string
    {
        return 'TIMESTAMPDIFF(MINUTE, ' . $start . ', ' . $end . ')';
    }

    public function daysAgo(int $days): string
    {
        return '(NOW() - INTERVAL ' . $days . ' DAY)';
    }

    public function weekday(string $expr): string
    {
        return 'WEEKDAY(' . $expr . ')';
    }

    public function hour(string $expr): string
    {
        return 'HOUR(' . $expr . ')';
    }

    public function insertIgnore(): string
    {
        return 'INSERT IGNORE INTO';
    }

    public function likeEscape(): string
    {
        // V reťazci MySQL je '\\' jedna spätná lomka.
        return "ESCAPE '\\\\'";
    }

    public function orderBy(string $order): string
    {
        // Triedenie určí collation tabuľky (napr. utf8mb4_unicode_ci).
        return $order;
    }
}
