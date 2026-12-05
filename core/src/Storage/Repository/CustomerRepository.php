<?php

/**
 * - SQL zákazníkov (tabuľka customers) a vyhľadania štítkov (tabuľka tags).
 * - Väzba zákazník–štítok (customer_tag) ide cez Tables (pivot), tu nie je.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class CustomerRepository extends Repository
{
    /**
     * Zákazník podľa e-mailu, a ak e-mail chýba, podľa telefónu.
     *
     * @return array<string,mixed>|null
     */
    public function find(string $email, string $phone): ?array
    {
        if ('' !== $email) {
            $r = $this->db->row(
                'SELECT * FROM ' . $this->t('customers') . ' WHERE email = ? ORDER BY id LIMIT 1',
                [$email]
            );
            if ($r) {
                return $r;
            }
        }
        if ('' !== $phone && '' === $email) {
            $r = $this->db->row(
                'SELECT * FROM ' . $this->t('customers') . ' WHERE phone = ? ORDER BY id LIMIT 1',
                [$phone]
            );
            if ($r) {
                return $r;
            }
        }
        return null;
    }

    /**
     * Vloží nového zákazníka, vráti ID.
     *
     * @param array<string,scalar|null> $data Stĺpce zákazníka.
     */
    public function insert(array $data): int
    {
        return $this->db->insert('customers', $data);
    }

    /**
     * Upraví zákazníka podľa ID.
     *
     * @param array<string,scalar|null> $data Stĺpce na zmenu.
     */
    public function update(int $id, array $data): int
    {
        return $this->db->update('customers', $data, ['id' => $id]);
    }

    /**
     * Zapíše čas udelenia súhlasu s marketingom, len pri prvom udelení.
     */
    public function markMarketingConsent(int $id, string $now): int
    {
        return $this->db->execute(
            'UPDATE ' . $this->t('customers')
            . ' SET marketing_at = ? WHERE id = ? AND (marketing = 0 OR marketing_at IS NULL)',
            [$now, $id]
        );
    }

    /**
     * Štatistiky zákazníka: počet rezervácií podľa stavu, tržby a posledná návšteva.
     *
     * @return array<string,mixed>
     */
    public function stats(int $id): array
    {
        $sql = 'SELECT COUNT(*) AS total,'
            . " SUM(status = 'completed') AS completed,"
            . " SUM(status = 'no_show') AS no_show,"
            . " SUM(status = 'cancelled') AS cancelled,"
            . " SUM(CASE WHEN status IN ('completed','confirmed') THEN price - discount ELSE 0 END) AS revenue,"
            . ' MAX(start_at) AS last_visit'
            . ' FROM ' . $this->t('bookings') . ' WHERE customer_id = ?';
        return $this->db->row($sql, [$id]) ?: [];
    }

    /**
     * ID štítku podľa názvu alebo null, ak neexistuje.
     */
    public function findTagIdByName(string $name): ?int
    {
        $v = $this->db->value('SELECT id FROM ' . $this->t('tags') . ' WHERE name = ?', [$name]);
        return null !== $v ? (int) $v : null;
    }

    /**
     * Založí nový štítok, vráti ID.
     */
    public function insertTag(string $name, string $color): int
    {
        return $this->db->insert('tags', ['name' => $name, 'color' => $color]);
    }
}
