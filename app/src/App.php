<?php

/**
 * - Inštalácia samostatnej app: konfigurácia, úložisko, register firiem a cesty k súborom jadra.
 * - Firma sa určí podľa hlavičky Host: <slug>.<base_domain>, port sa ignoruje.
 * - Iná doména, samotná základná doména, neplatný slug a neznáma firma dajú null (odpoveď 404).
 * - Súbory: admin-ui/ z koreňa repozitára, assets/ a languages/ z rezervacie/ (ako v zipe pluginu).
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Port\Clock;
use Prenota\Core\Support\SystemClock;

final class App
{
    private ?Registry $registry = null;

    public function __construct(private Config $config, private Storage $storage, private Clock $clock)
    {
    }

    /**
     * App pre konfiguráciu (hodiny v UTC; pásmo firmy dodá TenantKernel).
     */
    public static function create(Config $config): self
    {
        return new self($config, new Storage($config), new SystemClock(new \DateTimeZone('UTC')));
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function storage(): Storage
    {
        return $this->storage;
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    public function registry(): Registry
    {
        return $this->registry ??= new Registry($this->storage->registryConnection(), $this->clock);
    }

    /**
     * Koreň repozitára (core/, admin-ui/, rezervacie/, app/).
     */
    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * Cesta k súboru podľa relatívnej cesty z adries: admin-ui/…, assets/… alebo languages.
     */
    public static function file(string $rel): string
    {
        $rel = ltrim($rel, '/');
        if (str_starts_with($rel, 'assets/') || 'languages' === $rel || str_starts_with($rel, 'languages/')) {
            return self::root() . '/rezervacie/' . $rel;
        }
        return self::root() . '/' . $rel;
    }

    /**
     * Skratka firmy z hlavičky Host, alebo null pri cudzej doméne.
     */
    public function slugFromHost(string $host): ?string
    {
        $host = strtolower(trim($host));
        if (preg_match('/^(.+):\d{1,5}$/D', $host, $m)) {
            $host = $m[1];
        }
        $base = '.' . $this->config->baseDomain();
        if (!str_ends_with($host, $base)) {
            return null;
        }
        $slug = substr($host, 0, -strlen($base));
        return Slug::valid($slug) ? $slug : null;
    }

    /**
     * Firma z hlavičky Host, alebo null.
     */
    public function tenantFromHost(string $host): ?Tenant
    {
        $slug = $this->slugFromHost($host);
        return null === $slug ? null : $this->registry()->get($slug);
    }
}
