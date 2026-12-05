<?php

/**
 * - Port pre pomenovaný zámok medzi procesmi (vytvorenie rezervácie bez dvojitého termínu).
 * - MySQL: GET_LOCK. SQLite: zámok súboru.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

interface Lock
{
    /**
     * Získa zámok. Čaká najviac $timeout sekúnd.
     *
     * @return bool True, ak zámok drží tento proces.
     */
    public function acquire(string $name, int $timeout = 10): bool;

    /**
     * Uvoľní zámok.
     */
    public function release(string $name): void;
}
