<?php

/**
 * - SQL pre SQLite 3.
 * - Časy sú text „Y-m-d H:i:s“, preto funkcie času používajú strftime.
 * - orderBy() pripíše triedenie PRENOTA (Collation) k stĺpcom mien, ako keby triedila MySQL s utf8mb4.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

final class SqliteDialect implements Dialect
{
    /**
     * Stĺpce s textom pre ľudí, ktoré radenie triedi podľa jazyka.
     */
    private const TEXT_COLUMNS = ['name', 'first_name', 'last_name', 'label', 'title'];

    public function name(): string
    {
        return 'sqlite';
    }

    public function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function greatest(string ...$exprs): string
    {
        return 'MAX(' . implode(', ', $exprs) . ')';
    }

    public function least(string ...$exprs): string
    {
        return 'MIN(' . implode(', ', $exprs) . ')';
    }

    public function concat(string ...$parts): string
    {
        return '(' . implode(' || ', $parts) . ')';
    }

    public function minutesBetween(string $start, string $end): string
    {
        // Začiatok je v SQL prvý, aby „?“ sedeli s poradím argumentov.
        return "((0 - CAST(strftime('%s', " . $start . ') AS INTEGER)'
            . " + CAST(strftime('%s', " . $end . ') AS INTEGER)) / 60)';
    }

    public function daysAgo(int $days): string
    {
        return "datetime('now', '-" . $days . " days')";
    }

    public function weekday(string $expr): string
    {
        return "((CAST(strftime('%w', " . $expr . ') AS INTEGER) + 6) % 7)';
    }

    public function hour(string $expr): string
    {
        return "CAST(strftime('%H', " . $expr . ') AS INTEGER)';
    }

    public function insertIgnore(): string
    {
        return 'INSERT OR IGNORE INTO';
    }

    public function likeEscape(): string
    {
        return "ESCAPE '\\'";
    }

    public function orderBy(string $order): string
    {
        $terms = [];
        foreach (explode(',', $order) as $term) {
            $term = trim($term);
            if (
                preg_match('/^((?:\w+\.)?(\w+))(\s+(?:ASC|DESC))?$/i', $term, $m)
                && in_array(strtolower($m[2]), self::TEXT_COLUMNS, true)
            ) {
                $term = $m[1] . ' COLLATE ' . Collation::NAME . ($m[3] ?? '');
            }
            $terms[] = $term;
        }
        return implode(', ', $terms);
    }
}
