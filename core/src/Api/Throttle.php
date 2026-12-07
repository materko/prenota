<?php

/**
 * - Obmedzí počet pokusov z jednej adresy IP za hodinu (napr. verejná rezervácia).
 * - Správcu neobmedzuje. Počítadlo je v Cache pod kľúčom rzv_thr_<akcia>_<md5 IP>.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;

use function Prenota\Core\__;

final class Throttle
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Započíta pokus. Pri prekročení limitu hodí chybu so stavom 429.
     *
     * @throws DomainError Kód rzv_throttle.
     */
    public function hit(Request $request, string $key, int $perHour): void
    {
        if ($this->k->actor()->isManager()) {
            return;
        }
        $t = 'rzv_thr_' . $key . '_' . md5($request->ip());
        $c = $this->k->cache();
        $n = (int) $c->get($t);
        if ($n >= $perHour) {
            throw new DomainError('rzv_throttle', __('Too many attempts. Please try again later.', 'rezervacie'), 429);
        }
        $c->set($t, $n + 1, 3600);
    }
}
