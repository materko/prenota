<?php

/**
 * - Účty správcov platformy v tabuľke prenota_platform_users (v databáze registra), oddelené od účtov firiem.
 * - Účet vytvorí len príkaz platform:user-create; heslo je len ako password_hash (najmenej 10 znakov).
 * - Overenie neznámeho e-mailu trvá rovnako dlho ako známeho (náhradný hash).
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Auth\Accounts;
use Prenota\Core\Port\Clock;
use Prenota\Core\Port\Connection;

final class PlatformUsers
{
    public const TABLE = 'platform_users';

    public function __construct(private Connection $db, private Clock $clock)
    {
    }

    public function install(string $charset = ''): void
    {
        $t      = $this->db->table(self::TABLE);
        $sqlite = 'sqlite' === $this->db->dialect()->name();
        $id     = $sqlite
            ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS ' . $t . ' (' . $id . ',
            email VARCHAR(190) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            last_login_at DATETIME NULL'
            . ($sqlite ? '' : ', UNIQUE KEY email (email)') . ')' . ($sqlite ? '' : ' ' . $charset)
        );
        if ($sqlite) {
            $this->db->execute('CREATE UNIQUE INDEX IF NOT EXISTS ' . $t . '_email ON ' . $t . ' (email)');
        }
    }

    /**
     * Vytvorí účet správcu platformy a vráti jeho ID.
     *
     * @throws \InvalidArgumentException Pri zlom alebo existujúcom e-maile.
     * @throws \Prenota\Core\DomainError Pri krátkom hesle.
     */
    public function create(string $email, string $password): int
    {
        $email = Accounts::normalize($email);
        if ('' === $email) {
            throw new \InvalidArgumentException('Invalid e-mail address.');
        }
        Accounts::checkPassword($password);
        if (null !== $this->byEmail($email)) {
            throw new \InvalidArgumentException('A platform account with this e-mail already exists.');
        }
        return $this->db->insert(self::TABLE, [
            'email'         => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'active'        => 1,
            'created_at'    => Tenant::utc($this->clock->now()),
        ]);
    }

    /**
     * Aktívny účet pre e-mail a heslo, alebo null.
     *
     * @return array<string,mixed>|null
     */
    public function verify(string $email, string $password): ?array
    {
        $user = $this->byEmail(Accounts::normalize($email));
        $hash = null !== $user ? (string) $user['password_hash'] : '';
        $ok   = password_verify($password, '' !== $hash ? $hash : self::dummyHash());
        if (null === $user || !$ok || !(int) $user['active']) {
            return null;
        }
        $this->db->update(self::TABLE, ['last_login_at' => Tenant::utc($this->clock->now())], [
            'id' => (int) $user['id'],
        ]);
        return $user;
    }

    /**
     * Aktívny účet podľa ID, alebo null.
     *
     * @return array<string,mixed>|null
     */
    public function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = $this->db->row('SELECT * FROM ' . $this->db->table(self::TABLE) . ' WHERE id = ?', [$id]);
        return null !== $row && (int) $row['active'] ? $row : null;
    }

    /**
     * Účty bez hesiel.
     *
     * @return list<array<string,mixed>>
     */
    public function all(): array
    {
        return $this->db->select(
            'SELECT id, email, active, created_at, last_login_at FROM ' . $this->db->table(self::TABLE) . ' ORDER BY id'
        );
    }

    /**
     * @return array<string,mixed>|null
     */
    private function byEmail(string $email): ?array
    {
        if ('' === $email) {
            return null;
        }
        return $this->db->row('SELECT * FROM ' . $this->db->table(self::TABLE) . ' WHERE email = ?', [$email]);
    }

    private static function dummyHash(): string
    {
        static $hash = null;
        return $hash ??= password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
    }
}
