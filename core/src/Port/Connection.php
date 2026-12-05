<?php

/**
 * - Port pre databázu (vo WordPresse wpdb, inde PDO so SQLite alebo MySQL).
 * - SQL používa zástupné znaky „?“. Názov tabuľky dá table(), napr. table('bookings') = wp_rzv_bookings.
 * - Hodnoty v riadkoch sú reťazce alebo null (rovnako ako wpdb vo WordPresse). Volajúci ich pretypuje.
 * - insert(), update() a delete() berú krátky názov tabuľky bez predpony.
 * - update() vracia počet zmenených riadkov v MySQL a počet nájdených riadkov v SQLite.
 *   Úspech preto nezisťovať podľa počtu.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

use Prenota\Core\Storage\Dialect;

interface Connection
{
    /**
     * Celý názov tabuľky s predponou.
     */
    public function table(string $name): string;

    /**
     * Všetky riadky výsledku.
     *
     * @param list<scalar|null> $params Hodnoty pre „?“.
     * @return list<array<string,mixed>>
     */
    public function select(string $sql, array $params = []): array;

    /**
     * Prvý riadok výsledku alebo null.
     *
     * @param list<scalar|null> $params Hodnoty pre „?“.
     * @return array<string,mixed>|null
     */
    public function row(string $sql, array $params = []): ?array;

    /**
     * Prvá hodnota prvého riadku alebo null.
     *
     * @param list<scalar|null> $params Hodnoty pre „?“.
     */
    public function value(string $sql, array $params = []): ?string;

    /**
     * Prvý stĺpec všetkých riadkov.
     *
     * @param list<scalar|null> $params Hodnoty pre „?“.
     * @return list<string|null>
     */
    public function column(string $sql, array $params = []): array;

    /**
     * Spustí príkaz bez výsledku (UPDATE, DELETE…) a vráti počet riadkov.
     *
     * @param list<scalar|null> $params Hodnoty pre „?“.
     */
    public function execute(string $sql, array $params = []): int;

    /**
     * Vloží riadok a vráti jeho ID (0 pre tabuľku bez automatického ID).
     *
     * @param array<string,scalar|null> $data Stĺpec => hodnota.
     */
    public function insert(string $table, array $data): int;

    /**
     * Upraví riadky podľa podmienky „stĺpec = hodnota“ (null = IS NULL).
     *
     * @param array<string,scalar|null> $data  Stĺpec => nová hodnota.
     * @param array<string,scalar|null> $where Stĺpec => hodnota.
     */
    public function update(string $table, array $data, array $where): int;

    /**
     * Zmaže riadky podľa podmienky „stĺpec = hodnota“ (null = IS NULL).
     *
     * @param array<string,scalar|null> $where Stĺpec => hodnota.
     */
    public function delete(string $table, array $where): int;

    /**
     * Spustí $callback v transakcii. Vnorené volanie beží vo vonkajšej transakcii.
     *
     * @param callable $callback Funkcia bez argumentov.
     * @return mixed Výsledok $callback.
     */
    public function transaction(callable $callback): mixed;

    /**
     * Rozdiely SQL medzi databázami.
     */
    public function dialect(): Dialect;
}
