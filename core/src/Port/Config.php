<?php

/**
 * - Port pre nastavenia firmy (vo WordPresse voľba rzv_settings).
 * - Hodnoty už obsahujú predvolené hodnoty.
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
}
