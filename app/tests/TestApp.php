<?php

/**
 * - Pomocné funkcie testov app: inštalácia v dočasnom priečinku (SQLite) s pevným časom a spojenie MySQL z premenných.
 */

declare(strict_types=1);

namespace Prenota\App\Tests;

use Prenota\App\App;
use Prenota\App\Config;
use Prenota\App\Storage;
use Prenota\Core\Port\Clock;
use Prenota\Core\Storage\PdoConnection;

final class TestApp
{
    /**
     * Konfigurácia pre priečinok.
     *
     * @param array<string,mixed> $over
     * @return array<string,mixed>
     */
    public static function values(string $dir, array $over = []): array
    {
        return array_replace([
            'storage'     => ['mode' => 'sqlite'],
            'base_domain' => 'prenota.localhost',
            'scheme'      => 'http',
            'port'        => 8095,
            'data_dir'    => $dir . '/data',
            'secret'      => str_repeat('ab', 32),
            'locale'      => 'en_US',
            'timezone'    => 'Europe/Bratislava',
            'smtp'        => ['host' => '127.0.0.1', 'port' => 2525, 'from' => 'noreply@prenota.localhost'],
        ], $over);
    }

    /**
     * App nad SQLite v novom dočasnom priečinku s nainštalovanými tabuľkami platformy.
     *
     * @param array<string,mixed> $over
     */
    public static function sqlite(Clock $clock, array $over = []): App
    {
        $dir = sys_get_temp_dir() . '/prenota-app-' . bin2hex(random_bytes(5));
        mkdir($dir . '/data', 0700, true);
        $cfg = new Config(self::values($dir, $over));
        $app = new App($cfg, new Storage($cfg), $clock);
        $app->install();
        return $app;
    }

    /**
     * Spojenie MySQL s predponou (PRENOTA_TEST_MYSQL_PREFIX + $suffix), alebo null bez PRENOTA_TEST_MYSQL_DSN.
     */
    public static function mysql(string $suffix): ?PdoConnection
    {
        $dsn = (string) getenv('PRENOTA_TEST_MYSQL_DSN');
        if ('' === $dsn) {
            return null;
        }
        $prefix = (string) (getenv('PRENOTA_TEST_MYSQL_PREFIX') ?: 't_') . $suffix;
        return PdoConnection::mysql(
            $dsn,
            (string) getenv('PRENOTA_TEST_MYSQL_USER'),
            (string) getenv('PRENOTA_TEST_MYSQL_PASSWORD'),
            $prefix
        );
    }

    /**
     * Zmaže dočasný priečinok testu.
     */
    public static function remove(string $dir): void
    {
        if (!is_dir($dir) || !str_starts_with($dir, sys_get_temp_dir())) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
