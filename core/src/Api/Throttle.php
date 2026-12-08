<?php

/**
 * - Obmedzí počet pokusov z jednej adresy IP za hodinu (napr. verejná rezervácia).
 * - Správcu neobmedzuje. Počítadlo je v Cache pod kľúčom rzv_thr_<akcia>_<md5 IP>.
 * - blocked() a clear() slúžia prihláseniu v app: počítajú sa len neúspešné pokusy.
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
        $t = self::key($request, $key);
        $c = $this->k->cache();
        $n = (int) $c->get($t);
        if ($n >= $perHour) {
            throw self::error();
        }
        $c->set($t, $n + 1, 3600);
    }

    /**
     * Či je limit pokusov vyčerpaný, bez započítania pokusu (napr. pred overením hesla).
     */
    public function blocked(Request $request, string $key, int $perHour): bool
    {
        return (int) $this->k->cache()->get(self::key($request, $key)) >= $perHour;
    }

    /**
     * Vynuluje počítadlo (napr. po úspešnom prihlásení).
     */
    public function clear(Request $request, string $key): void
    {
        $this->k->cache()->delete(self::key($request, $key));
    }

    /**
     * Chyba prekročeného limitu (kód rzv_throttle, stav 429).
     */
    public static function error(): DomainError
    {
        return new DomainError('rzv_throttle', __('Too many attempts. Please try again later.', 'rezervacie'), 429);
    }

    private static function key(Request $request, string $key): string
    {
        return 'rzv_thr_' . $key . '_' . md5($request->ip());
    }
}
