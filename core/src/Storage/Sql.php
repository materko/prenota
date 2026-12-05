<?php

/**
 * - Pomocné funkcie na skladanie SQL so zástupnými znakmi „?“.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

final class Sql
{
    /**
     * Zástupné znaky pre IN (…): in([1, 2, 3]) = "?,?,?". Prázdny zoznam dá "NULL" (nič nevyhovie).
     *
     * @param array<mixed> $values Hodnoty.
     */
    public static function in(array $values): string
    {
        return $values ? implode(',', array_fill(0, count($values), '?')) : 'NULL';
    }

    /**
     * Hodnota pre LIKE, ktorá obsahuje $text (znaky % a _ v texte nie sú zástupné).
     * Za LIKE ? patrí Dialect::likeEscape().
     */
    public static function like(string $text): string
    {
        return '%' . addcslashes($text, '_%\\') . '%';
    }
}
