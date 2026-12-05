<?php

/**
 * - Zámok cez flock na súbore v adresári (SQLite, Grav, app).
 * - Funguje medzi procesmi na jednom stroji.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

use Prenota\Core\Port\Lock;

final class FileLock implements Lock
{
    /**
     * @var array<string,resource>
     */
    private array $handles = [];

    public function __construct(private string $dir)
    {
    }

    public function acquire(string $name, int $timeout = 10): bool
    {
        if (isset($this->handles[$name])) {
            return true;
        }
        $handle = fopen($this->dir . '/prenota-' . md5($name) . '.lock', 'c');
        if (false === $handle) {
            return false;
        }
        $until = microtime(true) + max(0, $timeout);
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $until) {
                fclose($handle);
                return false;
            }
            usleep(50000);
        }
        $this->handles[$name] = $handle;
        return true;
    }

    public function release(string $name): void
    {
        if (!isset($this->handles[$name])) {
            return;
        }
        flock($this->handles[$name], LOCK_UN);
        fclose($this->handles[$name]);
        unset($this->handles[$name]);
    }
}
