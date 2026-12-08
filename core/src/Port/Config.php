<?php

/**
 * - Port pre nastavenia firmy (vo WordPresse voľba rzv_settings).
 * - Hodnoty už obsahujú predvolené hodnoty.
 * - save() zapíše všetky nastavenia naraz. Vrstva môže vynechať texty, ktoré sa rovnajú predvoleným.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

interface Config
{
    /**
     * Hodnota jedného nastavenia.
     *
     * @param mixed $default Hodnota, ak kľúč neexistuje.
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed;

    /**
     * Všetky nastavenia.
     *
     * @return array<string,mixed>
     */
    public function all(): array;

    /**
     * Uloží všetky nastavenia (po uložení all() vráti nové hodnoty s predvolenými).
     *
     * @param array<string,mixed> $all Kompletné nastavenia.
     */
    public function save(array $all): void;
}
