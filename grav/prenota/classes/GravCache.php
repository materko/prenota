<?php

/**
 * - Krátkodobá pamäť jadra (obmedzenie pokusov, krátke zámky) v cache Grav.
 * - Používa úložisko cache Grav s menným priestorom prenota (getCacheAdapter).
 * - Toto úložisko funguje aj pri vypnutej cache stránok.
 * - Starší Grav bez getCacheAdapter použije fetch, save a delete (pri vypnutej cache sa nič neuloží).
 * - Kľúče jadra sa upravia na znaky povolené v PSR-6.
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Prenota\Core\Port\Cache;

final class GravCache implements Cache
{
    private mixed $pool = null;

    private bool $ready = false;

    public function __construct(private Grav $grav)
    {
    }

    public function get(string $key): mixed
    {
        $pool = $this->pool();
        if (null !== $pool) {
            $item = $pool->getItem(self::key($key));
            return $item->isHit() ? $item->get() : null;
        }
        $value = $this->grav['cache']->fetch('prenota.' . self::key($key));
        return false === $value ? null : $value;
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        $pool = $this->pool();
        if (null !== $pool) {
            $item = $pool->getItem(self::key($key));
            $item->set($value);
            $item->expiresAfter(max(1, $ttl));
            $pool->save($item);
            return;
        }
        $this->grav['cache']->save('prenota.' . self::key($key), $value, max(1, $ttl));
    }

    public function delete(string $key): void
    {
        $pool = $this->pool();
        if (null !== $pool) {
            $pool->deleteItem(self::key($key));
            return;
        }
        $this->grav['cache']->delete('prenota.' . self::key($key));
    }

    /**
     * Kľúč bez znakov {}()/\@: a najviac 64 znakov.
     */
    public static function key(string $key): string
    {
        $safe = (string) preg_replace('/[^A-Za-z0-9_.-]/', '_', $key);
        return strlen($safe) > 64 || $safe !== $key ? substr($safe, 0, 31) . '.' . md5($key) : $safe;
    }

    /**
     * Úložisko PSR-6 alebo null (starší Grav).
     */
    private function pool(): mixed
    {
        if (!$this->ready) {
            $this->ready = true;
            $cache       = $this->grav['cache'];
            if (is_object($cache) && method_exists($cache, 'getCacheAdapter')) {
                try {
                    $this->pool = $cache->getCacheAdapter('prenota', 3600);
                } catch (\Throwable $e) {
                    $this->pool = null;
                }
            }
        }
        return $this->pool;
    }
}
