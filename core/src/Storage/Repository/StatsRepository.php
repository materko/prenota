<?php

/**
 * - SQL pre administračné štatistiky (rezervácie, tržby, pracovníci, služby, zákazníci, vyťaženosť).
 * - Obdobie (od, do) počíta plugin a odovzdáva ako hotové reťazce dátumu a času.
 * - Platné stavy rezervácie pre tržby sú pevné: confirmed, completed, pending (rovnako ako pred presunom).
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class StatsRepository extends Repository
{
    private const ACTIVE_STATUSES = "'confirmed','completed','pending'";

    /**
     * Počet rezervácií podľa stavu v období.
     *
     * @return list<array<string,mixed>>
     */
    public function statusCounts(string $start, string $end): array
    {
        return $this->db->select(
            'SELECT status, COUNT(*) n FROM ' . $this->t('bookings')
            . ' WHERE start_at >= ? AND start_at < ? GROUP BY status',
            [$start, $end]
        );
    }

    /**
     * Súhrnné KPI za obdobie: počet, tržba, minúty, počet zákazníkov, počet webových rezervácií.
     *
     * @return array<string,mixed>|null
     */
    public function kpi(string $start, string $end): ?array
    {
        $mins = $this->dialect()->minutesBetween('start_at', 'end_at');
        return $this->db->row(
            'SELECT COUNT(*) n, COALESCE(SUM(price - discount),0) rev, COALESCE(SUM(' . $mins . "),0) mins,"
            . " COUNT(DISTINCT customer_id) cust, SUM(source = 'web') web FROM " . $this->t('bookings')
            . ' WHERE start_at >= ? AND start_at < ? AND status IN (' . self::ACTIVE_STATUSES . ')',
            [$start, $end]
        );
    }

    /**
     * Súčet prijatých platieb v období.
     */
    public function paymentsTotal(string $start, string $end): ?string
    {
        return $this->db->value(
            "SELECT COALESCE(SUM(amount),0) FROM " . $this->t('payments')
            . " WHERE status = 'paid' AND paid_at >= ? AND paid_at < ?",
            [$start, $end]
        );
    }

    /**
     * Počet nových zákazníkov v období.
     */
    public function newCustomers(string $start, string $end): ?string
    {
        return $this->db->value(
            'SELECT COUNT(*) FROM ' . $this->t('customers') . ' WHERE created_at >= ? AND created_at < ?',
            [$start, $end]
        );
    }

    /**
     * Počet zákazníkov s rezerváciou v období, ktorí mali skôr inú potvrdenú alebo dokončenú rezerváciu.
     */
    public function returningCustomers(string $start, string $end): ?string
    {
        $b = $this->t('bookings');
        return $this->db->value(
            'SELECT COUNT(DISTINCT x.customer_id) FROM ' . $b . ' x'
            . " WHERE x.start_at >= ? AND x.start_at < ? AND x.status IN ('confirmed','completed')"
            . ' AND EXISTS (SELECT 1 FROM ' . $b . ' y WHERE y.customer_id = x.customer_id'
            . " AND y.start_at < x.start_at AND y.status IN ('confirmed','completed'))",
            [$start, $end]
        );
    }

    /**
     * Počet a suma poukážok aktivovaných v období.
     *
     * @return array<string,mixed>|null
     */
    public function vouchers(string $start, string $end): ?array
    {
        return $this->db->row(
            'SELECT COUNT(*) n, COALESCE(SUM(price - discount),0) s FROM ' . $this->t('vouchers')
            . ' WHERE activated_at >= ? AND activated_at < ?',
            [$start, $end]
        );
    }

    /**
     * Počet nezrušených rezervácií so zľavovým kódom v období.
     */
    public function couponsUsed(string $start, string $end): ?string
    {
        return $this->db->value(
            "SELECT COUNT(*) FROM " . $this->t('bookings')
            . " WHERE start_at >= ? AND start_at < ? AND coupon_code IS NOT NULL AND status <> 'cancelled'",
            [$start, $end]
        );
    }

    /**
     * Počet hodnotení a ich priemer v období.
     *
     * @return array<string,mixed>|null
     */
    public function ratings(string $start, string $end): ?array
    {
        return $this->db->row(
            'SELECT COUNT(*) n, AVG(stars) a FROM ' . $this->t('ratings') . ' WHERE created_at >= ? AND created_at < ?',
            [$start, $end]
        );
    }

    /**
     * Pracovníci s počtom, tržbou a minútami rezervácií v období (aj bez rezervácie).
     *
     * @return list<array<string,mixed>>
     */
    public function workerStats(string $start, string $end): array
    {
        $mins = $this->dialect()->minutesBetween('b.start_at', 'b.end_at');
        return $this->db->select(
            'SELECT w.id, w.name, COUNT(b.id) n, COALESCE(SUM(b.price - b.discount),0) rev,'
            . ' COALESCE(SUM(' . $mins . '),0) mins'
            . ' FROM ' . $this->t('workers') . ' w LEFT JOIN ' . $this->t('bookings') . ' b'
            . ' ON b.worker_id = w.id AND b.start_at >= ? AND b.start_at < ?'
            . ' AND b.status IN (' . self::ACTIVE_STATUSES . ')'
            . ' GROUP BY w.id ORDER BY rev DESC',
            [$start, $end]
        );
    }

    /**
     * Priemerné hodnotenie pracovníka (všetky hodnotenia, bez obmedzenia obdobím).
     */
    public function workerRating(int $workerId): ?string
    {
        return $this->db->value(
            'SELECT AVG(stars) FROM ' . $this->t('ratings') . ' WHERE worker_id = ?',
            [$workerId]
        );
    }

    /**
     * Služby a prenájmy s počtom, tržbou a priemerom v období.
     *
     * @return list<array<string,mixed>>
     */
    public function serviceStats(string $start, string $end): array
    {
        return $this->db->select(
            'SELECT s.name, s.kind, COUNT(b.id) n, COALESCE(SUM(b.price - b.discount),0) rev,'
            . ' COALESCE(AVG(b.price - b.discount),0) avg'
            . ' FROM ' . $this->t('bookings') . ' b JOIN ' . $this->t('services') . ' s ON s.id = b.service_id'
            . ' WHERE b.start_at >= ? AND b.start_at < ? AND b.status IN (' . self::ACTIVE_STATUSES . ')'
            . ' GROUP BY s.id ORDER BY rev DESC',
            [$start, $end]
        );
    }

    /**
     * Rezervácie po dňoch v období (počet a tržba).
     *
     * @return list<array<string,mixed>>
     */
    public function perDay(string $start, string $end): array
    {
        return $this->db->select(
            'SELECT DATE(start_at) d, COUNT(*) n, COALESCE(SUM(price - discount),0) rev FROM ' . $this->t('bookings')
            . ' WHERE start_at >= ? AND start_at < ? AND status IN (' . self::ACTIVE_STATUSES . ')'
            . ' GROUP BY DATE(start_at)',
            [$start, $end]
        );
    }

    /**
     * Počet rezervácií podľa dňa v týždni a hodiny v období (heatmapa).
     *
     * @return list<array<string,mixed>>
     */
    public function heatmap(string $start, string $end): array
    {
        $wd = $this->dialect()->weekday('start_at');
        $hh = $this->dialect()->hour('start_at');
        return $this->db->select(
            'SELECT ' . $wd . ' wd, ' . $hh . ' h, COUNT(*) n FROM ' . $this->t('bookings')
            . ' WHERE start_at >= ? AND start_at < ? AND status IN (' . self::ACTIVE_STATUSES . ')'
            . ' GROUP BY ' . $wd . ', ' . $hh,
            [$start, $end]
        );
    }

    /**
     * 10 zákazníkov s najvyššou tržbou v období.
     *
     * @return list<array<string,mixed>>
     */
    public function topCustomers(string $start, string $end): array
    {
        return $this->db->select(
            'SELECT c.id, c.first_name, c.last_name, COUNT(*) n, COALESCE(SUM(b.price - b.discount),0) rev'
            . ' FROM ' . $this->t('bookings') . ' b JOIN ' . $this->t('customers') . ' c ON c.id = b.customer_id'
            . ' WHERE b.start_at >= ? AND b.start_at < ? AND b.status IN (' . self::ACTIVE_STATUSES . ')'
            . ' GROUP BY c.id ORDER BY rev DESC LIMIT 10',
            [$start, $end]
        );
    }
}
