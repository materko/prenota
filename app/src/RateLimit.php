<?php

/**
 * - Obmedzenie pokusov z jednej adresy IP za hodinu pre stránky platformy (registrácia, prihlásenie správcu).
 * - Počítadlo je v krátkodobej pamäti platformy (FileCache v data/platform/cache) pod kľúčom s md5 adresy.
 * - Stránky firiem používajú Api\Throttle jadra nad pamäťou firmy.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Port\Cache;

final class RateLimit
{
    public function __construct(private Cache $cache)
    {
    }

    /**
     * Započíta pokus; vráti false, ak je limit za hodinu vyčerpaný (pokus sa nezapočíta).
     */
    public function hit(string $action, string $ip, int $perHour): bool
    {
        $key = self::key($action, $ip);
        $n   = (int) $this->cache->get($key);
        if ($n >= $perHour) {
            return false;
        }
        $this->cache->set($key, $n + 1, 3600);
        return true;
    }

    /**
     * Či je limit vyčerpaný, bez započítania pokusu.
     */
    public function blocked(string $action, string $ip, int $perHour): bool
    {
        return (int) $this->cache->get(self::key($action, $ip)) >= $perHour;
    }

    public function clear(string $action, string $ip): void
    {
        $this->cache->delete(self::key($action, $ip));
    }

    private static function key(string $action, string $ip): string
    {
        return 'prenota_rl_' . $action . '_' . md5($ip);
    }
}
