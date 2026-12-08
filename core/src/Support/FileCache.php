<?php

/**
 * - Krátkodobá pamäť jadra v súboroch jedného priečinka (samostatná app): obmedzenie pokusov a krátke zámky.
 * - Každý kľúč je jeden súbor JSON s časom platnosti; meno súboru je md5 kľúča.
 * - Zápis ide cez dočasný súbor, preto iný proces nikdy nečíta polovičný súbor.
 * - Súbor po platnosti zmaže get() alebo prune().
 * - Priečinok vznikne pri prvom zápise s právami 0700.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Cache;
use Prenota\Core\Port\Clock;

final class FileCache implements Cache
{
    public function __construct(private string $dir, private Clock $clock)
    {
        $this->dir = rtrim($dir, '/\\');
    }

    public function get(string $key): mixed
    {
        $file = $this->file($key);
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !isset($data['until']) || (int) $data['until'] <= $this->clock->now()) {
            @unlink($file);
            return null;
        }
        return $data['value'] ?? null;
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create the cache directory.');
        }
        $json = json_encode(['until' => $this->clock->now() + max(1, $ttl), 'value' => $value]);
        $file = $this->file($key);
        $tmp  = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (false === $json || false === @file_put_contents($tmp, $json) || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('Cannot write the cache.');
        }
    }

    public function delete(string $key): void
    {
        @unlink($this->file($key));
    }

    /**
     * Zmaže súbory po platnosti.
     *
     * @return int Počet zmazaných súborov.
     */
    public function prune(): int
    {
        $n = 0;
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            $data = json_decode((string) @file_get_contents($file), true);
            if (!is_array($data) || (int) ($data['until'] ?? 0) <= $this->clock->now()) {
                $n += @unlink($file) ? 1 : 0;
            }
        }
        return $n;
    }

    private function file(string $key): string
    {
        return $this->dir . '/' . md5($key) . '.json';
    }
}
