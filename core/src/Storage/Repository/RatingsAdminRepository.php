<?php

/**
 * - SQL administrácie hodnotení: zoznam s filtrom, priemery, zmena stavu a odpoveď.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class RatingsAdminRepository extends Repository
{
    /**
     * Zmaže hodnotenie.
     */
    public function delete(int $id): void
    {
        $this->db->delete('ratings', ['id' => $id]);
    }

    /**
     * Zmení stav hodnotenia (napr. published, hidden).
     */
    public function setStatus(int $id, string $status): void
    {
        $this->db->update('ratings', ['status' => $status], ['id' => $id]);
    }

    /**
     * Uloží odpoveď na hodnotenie.
     */
    public function setReply(int $id, string $reply): void
    {
        $this->db->update('ratings', ['reply' => $reply], ['id' => $id]);
    }

    /**
     * Hodnotenia (max. 200) s údajmi o zákazníkovi, službe, pracovníkovi a termíne návštevy.
     * $statusFilter prázdny reťazec = všetky stavy. $workerId 0 = všetci pracovníci.
     *
     * @return list<array<string,mixed>>
     */
    public function list(string $statusFilter, int $workerId): array
    {
        $sql = 'SELECT r.*, c.first_name, c.last_name, c.email, s.name AS service_name, w.name AS worker_name,'
            . ' b.start_at'
            . ' FROM ' . $this->t('ratings') . ' r'
            . ' LEFT JOIN ' . $this->t('customers') . ' c ON c.id = r.customer_id'
            . ' LEFT JOIN ' . $this->t('services') . ' s ON s.id = r.service_id'
            . ' LEFT JOIN ' . $this->t('workers') . ' w ON w.id = r.worker_id'
            . ' LEFT JOIN ' . $this->t('bookings') . ' b ON b.id = r.booking_id'
            . " WHERE ( ? = '' OR r.status = ? ) AND ( ? = 0 OR r.worker_id = ? )"
            . ' ORDER BY r.id DESC LIMIT 200';
        return $this->db->select($sql, [$statusFilter, $statusFilter, $workerId, $workerId]);
    }

    /**
     * Celkový počet hodnotení a priemer hviezdičiek.
     *
     * @return array<string,mixed>
     */
    public function summary(): array
    {
        $sql = 'SELECT COUNT(*) AS n, AVG(stars) AS a FROM ' . $this->t('ratings');
        return $this->db->row($sql) ?? ['n' => '0', 'a' => null];
    }

    /**
     * Počet a priemer hviezdičiek za každého pracovníka, od najlepšieho.
     *
     * @return list<array<string,mixed>>
     */
    public function perWorker(): array
    {
        $sql = 'SELECT w.name, COUNT(*) AS n, AVG(r.stars) AS a FROM ' . $this->t('ratings') . ' r'
            . ' JOIN ' . $this->t('workers') . ' w ON w.id = r.worker_id GROUP BY r.worker_id ORDER BY a DESC';
        return $this->db->select($sql);
    }
}
