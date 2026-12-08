<?php

/**
 * - Úložisko inštalácie podľa režimu z konfigurácie: register firiem a databáza každej firmy.
 * - Režim sqlite: register v data/registry.sqlite, firma v data/tenants/<slug>/prenota.sqlite s predponou rzv_.
 * - Režim mysql: jedna databáza; register prenota_tenants, firma s predponou t_<slug>_rzv_ (Slug::mysqlPrefix).
 * - Priečinok data/tenants/<slug>/ má firma v oboch režimoch (krátkodobá pamäť, zámky SQLite).
 * - Zámok: FileLock pre SQLite, GET_LOCK s predponou firmy pre MySQL.
 * - Spojenie MySQL je jedno na proces a zdieľajú ho všetky firmy (cron prejde firmy jedným spojením).
 * - Zmazanie údajov firmy zmaže len tabuľky s presným menom predpona firmy + tabuľka schémy a priečinok firmy.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Port\Connection;
use Prenota\Core\Port\Lock;
use Prenota\Core\Storage\FileLock;
use Prenota\Core\Storage\MysqlLock;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Storage\Schema;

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
     * Či už existujú údaje firmy (súbor SQLite alebo tabuľky MySQL firmy).
     */
    public function hasData(string $slug): bool
    {
        if ('mysql' === $this->cfg->mode()) {
            return [] !== $this->tenantTables($slug);
        }
        return is_file($this->path('tenants/' . Slug::check($slug) . '/prenota.sqlite'));
    }

    /**
     * Existujúce tabuľky MySQL firmy: len presné mená predpona firmy + tabuľka schémy jadra alebo app.
     *
     * Tabuľky inej firmy sa nikdy nevrátia, aj keď ich meno začína predponou tejto firmy (napr. acme a acme-rzv).
     *
     * @return list<string>
     */
    public function tenantTables(string $slug): array
    {
        if ('mysql' !== $this->cfg->mode()) {
            return [];
        }
        $prefix = Slug::mysqlPrefix($slug);
        $like   = addcslashes($prefix, '_%\\') . '%';
        $exist  = (new PdoConnection($this->pdo(), ''))->column('SHOW TABLES LIKE ?', [$like]);
        $own    = array_map(static fn (string $t): string => $prefix . $t, self::schemaTables());
        return array_values(array_intersect($own, $exist));
    }

    /**
     * Mená tabuliek firmy bez predpony (schéma jadra a tabuľky app).
     *
     * @return list<string>
     */
    public static function schemaTables(): array
    {
        $names = Schema::tables();
        foreach (Schema::app('') as $ddl) {
            if (1 === preg_match('/CREATE TABLE (\w+)/', $ddl, $m)) {
                $names[] = $m[1];
            }
        }
        return $names;
    }

    /**
     * Zmaže údaje firmy: tabuľky MySQL firmy (tenantTables) a priečinok data/tenants/<slug>.
     *
     * @param bool $dryRun Len vráti, čo by sa zmazalo.
     * @return array{tables:list<string>,dir:string} Zmazané (alebo pri $dryRun plánované) tabuľky a priečinok.
     */
    public function deleteData(string $slug, bool $dryRun): array
    {
        Slug::check($slug);
        $tables = $this->tenantTables($slug);
        $dir    = $this->path('tenants/' . $slug);
        $base   = realpath($this->path('tenants'));
        $real   = is_dir($dir) ? realpath($dir) : false;
        // Priečinok musí byť priamo v data/tenants (žiadna cesta mimo, žiadny odkaz inam).
        $inside = false !== $real && false !== $base && dirname($real) === $base && basename($real) === $slug
            && !is_link($dir);
        $out = ['tables' => $tables, 'dir' => $inside ? $dir : ''];
        if ($dryRun) {
            return $out;
        }
        foreach ($tables as $t) {
            if (1 !== preg_match('/^[a-z0-9_]{1,64}$/D', $t)) {
                throw new \RuntimeException('Unexpected table name.');
            }
            $this->pdo()->exec('DROP TABLE IF EXISTS `' . $t . '`');
        }
        if ($inside) {
            self::removeDir($dir);
        }
        return $out;
    }

    private static function removeDir(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
        if (is_dir($dir)) {
            throw new \RuntimeException('Cannot remove the tenant data directory.');
        }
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
