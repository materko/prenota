<?php

/**
 * - Port pre aktuálny čas a časové pásmo webu.
 * - Časy v databáze sú v miestnom čase webu, preto jadro potrebuje aj pásmo.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

interface Clock
{
    /**
     * Aktuálny čas ako Unix timestamp.
     */
    public function now(): int;

    /**
     * Časové pásmo webu.
     */
    public function timezone(): \DateTimeZone;
}
