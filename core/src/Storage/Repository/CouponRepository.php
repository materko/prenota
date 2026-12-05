<?php

/**
 * - SQL zľavových kódov (tabuľka coupons, použitia v bookings a vouchers).
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class CouponRepository extends Repository
{
    /**
     * Kupón podľa normalizovaného kódu.
     *
     * @return array<string,mixed>|null
     */
    public function findByCode(string $code): ?array
    {
        return $this->db->row('SELECT * FROM ' . $this->t('coupons') . ' WHERE code = ?', [$code]);
    }

    /**
     * Koľkokrát zákazník s e-mailom použil kód (nezrušené rezervácie a poukážky).
     */
    public function customerUses(string $code, string $email): int
    {
        $bookings = (int) $this->db->value(
            'SELECT COUNT(*) FROM ' . $this->t('bookings') . ' b JOIN ' . $this->t('customers') . ' c'
            . " ON c.id = b.customer_id WHERE b.coupon_code = ? AND c.email = ? AND b.status <> 'cancelled'",
            [$code, $email]
        );
        $vouchers = (int) $this->db->value(
            'SELECT COUNT(*) FROM ' . $this->t('vouchers')
            . " WHERE coupon_code = ? AND buyer_email = ? AND status <> 'cancelled'",
            [$code, $email]
        );
        return $bookings + $vouchers;
    }

    /**
     * Zistí, či existuje aktívny kód s iným rozsahom ako $excludedScope (all vyhovuje vždy).
     */
    public function hasActiveExcluding(string $excludedScope): bool
    {
        $sql = 'SELECT 1 FROM ' . $this->t('coupons') . ' WHERE active = 1 AND scope <> ? LIMIT 1';
        return null !== $this->db->value($sql, [$excludedScope]);
    }

    /**
     * Zmení počet použití kódu o $delta, nikdy pod nulu.
     */
    public function addUses(string $code, int $delta): void
    {
        $this->db->execute(
            'UPDATE ' . $this->t('coupons') . ' SET uses = ' . $this->dialect()->greatest('0', 'uses + ?')
            . ' WHERE code = ?',
            [$delta, $code]
        );
    }
}
