<?php

/**
 * - Port pre udalosti a filtre (vo WordPresse do_action a apply_filters s rovnakým menom).
 * - Mená udalostí (rezervacie_*) sa nemenia.
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

interface Events
{
    /**
     * Vyšle udalosť všetkým poslucháčom.
     *
     * @param mixed ...$args Argumenty pre poslucháčov.
     */
    public function dispatch(string $name, mixed ...$args): void;

    /**
     * Pošle hodnotu cez všetky filtre a vráti výsledok.
     *
     * @param mixed $value   Pôvodná hodnota.
     * @param mixed ...$args Ďalšie argumenty pre filtre.
     * @return mixed Upravená hodnota.
     */
    public function filter(string $name, mixed $value, mixed ...$args): mixed;

    /**
     * Pridá poslucháča udalosti alebo filter. Nižšia priorita beží skôr.
     */
    public function listen(string $name, callable $listener, int $priority = 10): void;
}
