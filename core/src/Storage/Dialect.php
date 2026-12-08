<?php

/**
 * - Rozdiely SQL medzi MySQL a SQLite.
 * - Metódy vracajú kus SQL. Argumenty sú výrazy SQL z kódu, nikdy vstup používateľa.
 * - Argumenty sú vo výsledku v rovnakom poradí, preto zástupné znaky „?“ v nich sedia s poradím hodnôt.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

interface Dialect
{
    /**
     * Meno databázy: mysql alebo sqlite.
     */
    public function name(): string;

    /**
     * Názov stĺpca alebo tabuľky v úvodzovkách databázy.
     */
    public function quote(string $identifier): string;

    /**
     * Najväčšia z hodnôt (MySQL GREATEST).
     */
    public function greatest(string ...$exprs): string;

    /**
     * Najmenšia z hodnôt (MySQL LEAST).
     */
    public function least(string ...$exprs): string;

    /**
     * Spojenie textov.
     */
    public function concat(string ...$parts): string;

    /**
     * Počet celých minút medzi dvoma časmi.
     */
    public function minutesBetween(string $start, string $end): string;

    /**
     * Aktuálny čas databázy mínus $days dní (MySQL NOW() - INTERVAL n DAY, SQLite v UTC).
     */
    public function daysAgo(int $days): string;

    /**
     * Deň v týždni: 0 pondelok … 6 nedeľa (MySQL WEEKDAY).
     */
    public function weekday(string $expr): string;

    /**
     * Hodina 0–23 z času.
     */
    public function hour(string $expr): string;

    /**
     * Začiatok príkazu INSERT, ktorý preskočí duplicitný kľúč.
     */
    public function insertIgnore(): string;

    /**
     * Dodatok k LIKE pre hodnotu zo Sql::like() (spätná lomka ako únikový znak).
     */
    public function likeEscape(): string;

    /**
     * Radenie ORDER BY (bez slov ORDER BY) s triedením textu podľa jazyka; MySQL ho vráti bez zmeny.
     */
    public function orderBy(string $order): string;
}
