<?php

/**
 * - SQL pre REST API pluginu: blokované časy a vyhľadávanie zákazníkov.
 * - Dynamické podmienky (vyhľadávanie) poskladá metóda z hodnôt filtra.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

use Prenota\Core\Storage\Sql;

final class RestRepository extends Repository
{
    /**
     * Blokované časy prekrývajúce rozsah (od $from do $to) a všetky s týždenným opakovaním.
     *
     * @return list<array<string,mixed>>
     */
    public function blockedInRange(string $to, string $from): array
    {
        return $this->db->select(
            'SELECT * FROM ' . $this->t('blocked') . ' WHERE (start_at < ? AND end_at > ?) OR repeat_weekly = 1',
            [$to, $from]
        );
    }

    /**
     * Zákazníci podľa mena, e-mailu alebo telefónu (aj v druhom tvare telefónu).
     *
     * @return list<array<string,mixed>>
     */
    public function searchCustomers(string $query, string $phone, string $phoneAlt): array
    {
        $d    = $this->dialect();
        $esc  = $d->likeEscape();
        $name = $d->concat('first_name', "' '", 'last_name');
        $sql  = 'SELECT id, first_name, last_name, email, phone FROM ' . $this->t('customers')
            . ' WHERE ' . $name . ' LIKE ? ' . $esc
            . ' OR email LIKE ? ' . $esc
            . ' OR phone LIKE ? ' . $esc
            . ' OR phone LIKE ? ' . $esc
            . ' ORDER BY ' . $d->orderBy('last_name') . ' LIMIT 20';
        $like = Sql::like($query);
        return $this->db->select($sql, [$like, $like, Sql::like($phone), Sql::like($phoneAlt)]);
    }

    /**
     * Vloží blokovaný čas a vráti jeho ID.
     */
    public function addBlocked(?int $workerId, string $start, string $end, string $note): int
    {
        return $this->db->insert('blocked', [
            'worker_id' => $workerId,
            'start_at'  => $start,
            'end_at'    => $end,
            'note'      => $note,
        ]);
    }

    /**
     * ID pracovníka blokovaného času (0, ak riadok neexistuje).
     */
    public function blockedOwner(int $id): int
    {
        return (int) $this->db->value('SELECT worker_id FROM ' . $this->t('blocked') . ' WHERE id = ?', [$id]);
    }

    /**
     * Zmaže blokovaný čas podľa ID.
     */
    public function removeBlocked(int $id): int
    {
        return $this->db->delete('blocked', ['id' => $id]);
    }

    /**
     * Upraví jeden číselný stĺpec riadku tabuľky (krátky názov tabuľky, napr. „services“).
     */
    public function updateField(string $table, int $id, string $field, int|float $value): int
    {
        return $this->db->update($table, [$field => $value], ['id' => $id]);
    }
}
