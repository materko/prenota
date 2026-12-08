<?php

/**
 * - Zámok cez GET_LOCK v MySQL (app s MySQL, testy). WordPress má vlastnú implementáciu nad wpdb.
 * - GET_LOCK platí pre celý server MySQL, preto app dá každej firme vlastnú predponu mena zámku.
 * - Meno dlhšie ako 64 znakov (limit MySQL) sa skráti a doplní md5 celého mena.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

use Prenota\Core\Port\Connection;
use Prenota\Core\Port\Lock;

final class MysqlLock implements Lock
{
    /**
     * @param string $namespace Predpona mien zámkov (napr. predpona tabuliek firmy).
     */
    public function __construct(private Connection $db, private string $namespace = '')
    {
    }

    public function acquire(string $name, int $timeout = 10): bool
    {
        return '1' === $this->db->value('SELECT GET_LOCK(?, ?)', [$this->name($name), $timeout]);
    }

    public function release(string $name): void
    {
        $this->db->value('SELECT RELEASE_LOCK(?)', [$this->name($name)]);
    }

    /**
     * Meno zámku v MySQL: predpona a meno, najviac 64 znakov.
     */
    public function name(string $name): string
    {
        $full = $this->namespace . $name;
        return strlen($full) > 64 ? substr($full, 0, 31) . '.' . md5($full) : $full;
    }
}
