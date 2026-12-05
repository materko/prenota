<?php

/**
 * - SQL pre administračné stránky, ktoré nepatria do inej oblasti (napr. čakacia listina).
 * - Dátum „od“ počíta plugin a odovzdáva ako hotový reťazec.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class AdminRepository extends Repository
{
    /**
     * Záznamy čakacej listiny od daného dňa (vrátane) s menom zákazníka, služby a pracovníka.
     *
     * @return list<array<string,mixed>>
     */
    public function waitlistSince(string $since): array
    {
        return $this->db->select(
            'SELECT w.*, c.first_name, c.last_name, c.email, c.phone, s.name AS service_name, k.name AS worker_name'
            . ' FROM ' . $this->t('waitlist') . ' w'
            . ' LEFT JOIN ' . $this->t('customers') . ' c ON c.id = w.customer_id'
            . ' LEFT JOIN ' . $this->t('services') . ' s ON s.id = w.service_id'
            . ' LEFT JOIN ' . $this->t('workers') . ' k ON k.id = w.worker_id'
            . ' WHERE w.date >= ? ORDER BY w.date ASC, w.id ASC',
            [$since]
        );
    }

    /**
     * Zmaže záznam čakacej listiny.
     */
    public function deleteWaitlistEntry(int $id): void
    {
        $this->db->delete('waitlist', ['id' => $id]);
    }
}
