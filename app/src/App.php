<?php

/**
 * - Inštalácia samostatnej app: konfigurácia, úložisko, register firiem a cesty k súborom jadra.
 * - Firma sa určí podľa hlavičky Host: <slug>.<base_domain>, port sa ignoruje.
 * - Iná doména, samotná základná doména, neplatný slug a neznáma firma dajú null (odpoveď 404).
 * - Samotná základná doména je registrácia firiem, admin.<base_domain> správa platformy (Front).
 * - Register, registrácie a účty správcov platformy zdieľajú jedno spojenie na databázu registra.
 * - Súbory: admin-ui/ z koreňa repozitára, assets/ a languages/ z rezervacie/ (ako v zipe pluginu).
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Port\Clock;
use Prenota\Core\Port\Connection;
use Prenota\Core\Support\FileCache;
use Prenota\Core\Support\SystemClock;

final class App
{
    private ?Registry $registry = null;

    private ?Signups $signups = null;

    private ?PlatformUsers $platformUsers = null;

    private ?TenantPolicy $policy = null;

    private ?Connection $registryDb = null;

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
        return $this->registry ??= new Registry($this->registryDb(), $this->clock);
    }

    /**
     * Čakajúce registrácie (tabuľka prenota_signups v databáze registra).
     */
    public function signups(): Signups
    {
        return $this->signups ??= new Signups(
            $this->registryDb(),
            $this->clock,
            max(1, $this->config->signupInt('token_hours'))
        );
    }

    /**
     * Účty správcov platformy (tabuľka prenota_platform_users).
     */
    public function platformUsers(): PlatformUsers
    {
        return $this->platformUsers ??= new PlatformUsers($this->registryDb(), $this->clock);
    }

    /**
     * Pravidlá stavu firmy (TenantPolicy) s hodinami app.
     */
    public function policy(): TenantPolicy
    {
        return $this->policy ??= new TenantPolicy($this->config, $this->clock);
    }

    /**
     * Záznam správcovských akcií v data/audit.log.
     */
    public function audit(): Audit
    {
        return new Audit($this->storage->dir('') . '/audit.log', $this->clock);
    }

    /**
     * Obmedzenie pokusov stránok platformy (pamäť v data/platform/cache).
     */
    public function rateLimit(): RateLimit
    {
        return new RateLimit(new FileCache($this->storage->dir('platform') . '/cache', $this->clock));
    }

    /**
     * Vytvorí alebo doplní tabuľky platformy: register, registrácie a účty správcov.
     */
    public function install(): void
    {
        $charset = $this->config->charset();
        $this->registry()->install($charset);
        $this->signups()->install($charset);
        $this->platformUsers()->install($charset);
    }

    /**
     * Hostiteľ bez portu a malými písmenami.
     */
    public static function host(string $host): string
    {
        $host = strtolower(trim($host));
        return 1 === preg_match('/^(.+):\d{1,5}$/D', $host, $m) ? $m[1] : $host;
    }

    /**
     * Či hlavička Host je samotná základná doména (registrácia firiem).
     */
    public function isBaseHost(string $host): bool
    {
        return self::host($host) === $this->config->baseDomain();
    }

    /**
     * Či hlavička Host je správa platformy (admin.<base_domain>).
     */
    public function isPlatformHost(string $host): bool
    {
        return self::host($host) === $this->config->platformHost();
    }

    private function registryDb(): Connection
    {
        return $this->registryDb ??= $this->storage->registryConnection();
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
        $host = self::host($host);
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
