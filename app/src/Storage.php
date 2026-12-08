<?php

/**
 * - Úložisko inštalácie podľa režimu z konfigurácie: register firiem a databáza každej firmy.
 * - Režim sqlite: register v data/registry.sqlite, firma v data/tenants/<slug>/prenota.sqlite s predponou rzv_.
 * - Režim mysql: jedna databáza; register prenota_tenants, firma s predponou t_<slug>_rzv_ (Slug::mysqlPrefix).
 * - Priečinok data/tenants/<slug>/ má firma v oboch režimoch (krátkodobá pamäť, zámky SQLite).
 * - Zámok: FileLock pre SQLite, GET_LOCK s predponou firmy pre MySQL.
 * - Spojenie MySQL je jedno na proces a zdieľajú ho všetky firmy (cron prejde firmy jedným spojením).
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Port\Connection;
use Prenota\Core\Port\Lock;
use Prenota\Core\Storage\FileLock;
use Prenota\Core\Storage\MysqlLock;
use Prenota\Core\Storage\PdoConnection;

final class Storage
{
    private ?\PDO $pdo = null;

    public function __construct(private Config $cfg)
    {
    }

    /**
     * Spojenie na register firiem (tabuľka prenota_tenants).
     */
    public function registryConnection(): PdoConnection
    {
        if ('mysql' === $this->cfg->mode()) {
            return new PdoConnection($this->pdo(), 'prenota_');
        }
        return PdoConnection::sqlite($this->dir('') . '/registry.sqlite', 'prenota_');
    }

    /**
     * Databáza firmy.
     *
     * @param string $locale Jazyk triedenia mien v SQLite (Storage\Collation).
     */
    public function connection(string $slug, string $locale = ''): PdoConnection
    {
        if ('mysql' === $this->cfg->mode()) {
            return new PdoConnection($this->pdo(), Slug::mysqlPrefix($slug));
        }
        return PdoConnection::sqlite($this->tenantDir($slug) . '/prenota.sqlite', 'rzv_', $locale);
    }

    /**
     * Zámok pre firmu.
     */
    public function lock(string $slug, Connection $db): Lock
    {
        if ('mysql' === $this->cfg->mode()) {
            return new MysqlLock($db, Slug::mysqlPrefix($slug));
        }
        return new FileLock($this->tenantDir($slug));
    }

    /**
     * Či už existujú údaje firmy (súbor SQLite alebo tabuľky MySQL s predponou firmy).
     */
    public function hasData(string $slug): bool
    {
        if ('mysql' === $this->cfg->mode()) {
            $like = addcslashes(Slug::mysqlPrefix($slug), '_%\\') . '%';
            return [] !== (new PdoConnection($this->pdo(), ''))->column('SHOW TABLES LIKE ?', [$like]);
        }
        return is_file($this->path('tenants/' . Slug::check($slug) . '/prenota.sqlite'));
    }

    /**
     * Priečinok firmy data/tenants/<slug> (vytvorí ho s právami 0700).
     */
    public function tenantDir(string $slug): string
    {
        return $this->dir('tenants/' . Slug::check($slug));
    }

    /**
     * Priečinok v data/ (vytvorí ho s právami 0700); '' = samotný data/.
     */
    public function dir(string $sub): string
    {
        $dir = $this->path($sub);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the data directory ' . ('' !== $sub ? $sub : '.') . '.');
        }
        return $dir;
    }

    private function path(string $sub): string
    {
        return $this->cfg->dataDir() . ('' !== $sub ? '/' . $sub : '');
    }

    private function pdo(): \PDO
    {
        if (null === $this->pdo) {
            $this->pdo = new \PDO(
                $this->cfg->storage('dsn'),
                $this->cfg->storage('user'),
                $this->cfg->storage('password'),
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        }
        return $this->pdo;
    }
}
