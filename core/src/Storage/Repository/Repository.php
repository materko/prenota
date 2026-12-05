<?php

/**
 * - Základ repozitárov: spojenie a krátky prístup k názvom tabuliek.
 * - Repozitár obsahuje SQL jednej oblasti. Logika ostáva v triedach domény.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

use Prenota\Core\Port\Connection;
use Prenota\Core\Storage\Dialect;

abstract class Repository
{
    public function __construct(protected Connection $db)
    {
    }

    /**
     * Celý názov tabuľky.
     */
    protected function t(string $name): string
    {
        return $this->db->table($name);
    }

    protected function dialect(): Dialect
    {
        return $this->db->dialect();
    }
}
