<?php

/**
 * - SQL čakacej listiny (tabuľka waitlist).
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class WaitlistRepository extends Repository
{
    /**
     * Vloží záznam na čakaciu listinu, vráti ID.
     *
     * @param array<string,scalar|null> $data Stĺpce záznamu.
     */
    public function insert(array $data): int
    {
        return $this->db->insert('waitlist', $data);
    }

    /**
     * Čakajúce záznamy na daný deň.
     *
     * @return list<array<string,mixed>>
     */
    public function waitingOn(string $date): array
    {
        return $this->db->select(
            'SELECT * FROM ' . $this->t('waitlist') . " WHERE date = ? AND status = 'waiting'",
            [$date]
        );
    }

    /**
     * Označí záznam ako upozornený.
     */
    public function markNotified(int $id, string $now): int
    {
        return $this->db->update('waitlist', ['status' => 'notified', 'notified_at' => $now], ['id' => $id]);
    }

    /**
     * Označí čakajúce záznamy s dátumom pred $today ako vypršané.
     */
    public function expireBefore(string $today): int
    {
        return $this->db->execute(
            'UPDATE ' . $this->t('waitlist') . " SET status = 'expired' WHERE status = 'waiting' AND date < ?",
            [$today]
        );
    }
}
