<?php

/**
 * - SQL administrácie zľavových kódov, poukážok a platieb.
 * - Overenie jedinečnosti kódu, história čerpania poukážky, zoznam a súčet platieb.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class CommerceRepository extends Repository
{
    /**
     * Či kód existuje v tabuľke $table pod iným ID (0 = porovnaj so všetkými).
     */
    public function codeTaken(string $table, string $code, int $excludeId): bool
    {
        return null !== $this->db->value(
            'SELECT id FROM ' . $this->t($table) . ' WHERE code = ? AND id <> ?',
            [$code, $excludeId]
        );
    }

    /**
     * Či kód existuje v tabuľke $table (bez ohľadu na ID).
     */
    public function codeExistsIn(string $table, string $code): bool
    {
        return null !== $this->db->value('SELECT id FROM ' . $this->t($table) . ' WHERE code = ?', [$code]);
    }

    /**
     * Čerpania poukážky zoradené podľa ID.
     *
     * @return list<array<string,mixed>>
     */
    public function voucherUses(int $voucherId): array
    {
        return $this->db->select(
            'SELECT * FROM ' . $this->t('voucher_uses') . ' WHERE voucher_id = ? ORDER BY id',
            [$voucherId]
        );
    }

    /**
     * Platby (max. 200) s údajmi o rezervácii, zákazníkovi a poukážke.
     * $statusFilter = konkrétny stav, prázdny reťazec = všetky okrem zrušených.
     *
     * @return list<array<string,mixed>>
     */
    public function payments(string $statusFilter): array
    {
        $customer = $this->dialect()->concat('c.first_name', "' '", 'c.last_name');
        $sql      = 'SELECT p.*, b.start_at, s.name AS service_name, ' . $customer . ' AS customer,'
            . ' v.code AS voucher_code, v.buyer_name'
            . ' FROM ' . $this->t('payments') . ' p'
            . ' LEFT JOIN ' . $this->t('bookings') . ' b ON b.id = p.booking_id'
            . ' LEFT JOIN ' . $this->t('services') . ' s ON s.id = b.service_id'
            . ' LEFT JOIN ' . $this->t('customers') . ' c ON c.id = b.customer_id'
            . ' LEFT JOIN ' . $this->t('vouchers') . ' v ON v.id = p.voucher_id'
            . " WHERE ( ( ? <> '' AND p.status = ? ) OR ( ? = '' AND p.status <> 'cancelled' ) )"
            . ' ORDER BY p.id DESC LIMIT 200';
        return $this->db->select($sql, [$statusFilter, $statusFilter, $statusFilter]);
    }

    /**
     * Súčet prijatých platieb od dátumu $since (vrátane).
     */
    public function paymentsPaidSince(string $since): float
    {
        return (float) $this->db->value(
            'SELECT COALESCE(SUM(amount),0) FROM ' . $this->t('payments') . " WHERE status = 'paid' AND paid_at >= ?",
            [$since]
        );
    }
}
