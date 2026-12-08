<?php

/**
 * - SQL účtov samostatnej app v tabuľke app_users databázy firmy (Storage\Schema::app).
 * - E-mail je uložený malými písmenami, preto hľadanie podľa e-mailu nezávisí od veľkosti písmen.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class AppUserRepository extends Repository
{
    /**
     * @return array<string,mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->row('SELECT * FROM ' . $this->t('app_users') . ' WHERE id = ?', [$id]);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function byEmail(string $email): ?array
    {
        return $this->db->row('SELECT * FROM ' . $this->t('app_users') . ' WHERE email = ?', [$email]);
    }

    /**
     * Všetky účty bez hesiel, zoradené podľa e-mailu.
     *
     * @return list<array<string,mixed>>
     */
    public function all(): array
    {
        return $this->db->select(
            'SELECT id, email, name, role, active, last_login_at, created_at FROM ' . $this->t('app_users')
            . ' ORDER BY email, id'
        );
    }

    /**
     * @param array<string,scalar|null> $row
     */
    public function insert(array $row): int
    {
        return $this->db->insert('app_users', $row);
    }

    /**
     * @param array<string,scalar|null> $row
     */
    public function update(int $id, array $row): void
    {
        $this->db->update('app_users', $row, ['id' => $id]);
    }
}
