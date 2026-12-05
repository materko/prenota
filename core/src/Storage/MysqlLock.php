<?php

/**
 * - Zámok cez GET_LOCK v MySQL (app s MySQL, testy). WordPress má vlastnú implementáciu nad wpdb.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

use Prenota\Core\Port\Connection;
use Prenota\Core\Port\Lock;

final class MysqlLock implements Lock
{
    public function __construct(private Connection $db)
    {
    }

    public function acquire(string $name, int $timeout = 10): bool
    {
        return '1' === $this->db->value('SELECT GET_LOCK(?, ?)', [$name, $timeout]);
    }

    public function release(string $name): void
    {
        $this->db->value('SELECT RELEASE_LOCK(?)', [$name]);
    }
}
