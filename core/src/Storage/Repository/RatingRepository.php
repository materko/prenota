<?php

/**
 * - SQL hodnotení (tabuľka ratings) a súvisiace kroky cronu nad tabuľkou bookings
 *   (dokončenie prebehnutých rezervácií, príznak rating_sent).
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class RatingRepository extends Repository
{
    /**
     * Dokončí potvrdené rezervácie, ktorých termín už skončil pred $before.
     */
    public function completeOverdue(string $now, string $before): int
    {
        return $this->db->execute(
            'UPDATE ' . $this->t('bookings')
            . " SET status = 'completed', updated_at = ? WHERE status = 'confirmed' AND end_at < ?",
            [$now, $before]
        );
    }

    /**
     * ID rezervácií v danom rozsahu konca termínu, ktorým ešte nebola poslaná žiadosť o hodnotenie.
     *
     * @return list<int>
     */
    public function pendingRatingRequests(string $from, string $to, int $limit): array
    {
        $sql = 'SELECT b.id FROM ' . $this->t('bookings') . " b WHERE b.rating_sent = 0"
            . " AND b.status IN ('completed','confirmed') AND b.end_at <= ? AND b.end_at >= ?"
            . ' ORDER BY b.end_at LIMIT ?';
        return array_map('intval', $this->db->column($sql, [$from, $to, $limit]));
    }

    /**
     * Nastaví príznak rating_sent rezervácie (0 nič, 1 dokončené, 2 e-mail odoslaný).
     */
    public function markRatingSent(int $bookingId, int $value): int
    {
        return $this->db->update('bookings', ['rating_sent' => $value], ['id' => $bookingId]);
    }

    /**
     * Počet žiadostí o hodnotenie poslaných zákazníkovi, ktorých termín skončil po $since.
     */
    public function recentRequestCount(int $customerId, string $since): int
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM ' . $this->t('bookings')
            . ' WHERE customer_id = ? AND rating_sent = 2 AND end_at > ?',
            [$customerId, $since]
        );
    }

    /**
     * Hodnotenie rezervácie.
     *
     * @return array<string,mixed>|null
     */
    public function findByBooking(int $bookingId): ?array
    {
        return $this->db->row('SELECT * FROM ' . $this->t('ratings') . ' WHERE booking_id = ?', [$bookingId]);
    }

    /**
     * Vloží hodnotenie, vráti ID.
     *
     * @param array<string,scalar|null> $data Stĺpce hodnotenia.
     */
    public function insert(array $data): int
    {
        return $this->db->insert('ratings', $data);
    }

    /**
     * Počet a priemer zverejnených hodnotení podľa voliteľného filtra.
     *
     * @param array{worker_id?:int,service_id?:int} $filters Voliteľný filter.
     * @return array<string,mixed>
     */
    public function summary(array $filters): array
    {
        $sql    = 'SELECT COUNT(*) AS n, AVG(stars) AS avg FROM ' . $this->t('ratings') . " WHERE status = 'published'";
        $params = [];
        if (!empty($filters['worker_id'])) {
            $sql     .= ' AND worker_id = ?';
            $params[] = $filters['worker_id'];
        }
        if (!empty($filters['service_id'])) {
            $sql     .= ' AND service_id = ?';
            $params[] = $filters['service_id'];
        }
        return $this->db->row($sql, $params) ?: [];
    }

    /**
     * Zverejnené hodnotenia (s menom zákazníka a názvom služby) podľa filtra, najnovšie prvé.
     *
     * @param array{worker_id?:int,service_id?:int} $filters Voliteľný filter.
     * @return list<array<string,mixed>>
     */
    public function publishedList(int $minStars, array $filters, int $limit): array
    {
        $sql = 'SELECT r.*, c.first_name, c.last_name, s.name AS service_name FROM ' . $this->t('ratings') . ' r'
            . ' LEFT JOIN ' . $this->t('customers') . ' c ON c.id = r.customer_id'
            . ' LEFT JOIN ' . $this->t('services') . ' s ON s.id = r.service_id'
            . " WHERE r.status = 'published' AND r.stars >= ?";
        $params = [$minStars];
        if (!empty($filters['worker_id'])) {
            $sql      .= ' AND r.worker_id = ?';
            $params[]  = $filters['worker_id'];
        }
        if (!empty($filters['service_id'])) {
            $sql      .= ' AND r.service_id = ?';
            $params[]  = $filters['service_id'];
        }
        $sql     .= ' ORDER BY r.created_at DESC LIMIT ?';
        $params[] = $limit;
        return $this->db->select($sql, $params);
    }
}
