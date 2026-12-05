<?php

/**
 * - Port, ktorý zistí, kto volá jadro (správca, pracovník alebo hosť).
 */

declare(strict_types=1);

namespace Prenota\Core\Port;

use Prenota\Core\Auth\Actor;

interface ActorProvider
{
    /**
     * Aktuálny používateľ.
     */
    public function current(): Actor;
}
