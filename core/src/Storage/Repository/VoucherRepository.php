<?php

/**
 * - SQL poukážok (tabuľka vouchers) a ich čerpania (tabuľka voucher_uses).
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class VoucherRepository extends Repository
{
    /**
     * Poukážka podľa kódu.
     *
     * @return array<string,mixed>|null
     */
    public function findByCode(string $code): ?array
    {
        return $this->db->row('SELECT * FROM ' . $this->t('vouchers') . ' WHERE code = ?', [$code]);
    }

    /**
     * Poukážka podľa verejného tokenu.
     *
     * @return array<string,mixed>|null
     */
    public function findByToken(string $token): ?array
    {
        return $this->db->row('SELECT * FROM ' . $this->t('vouchers') . ' WHERE token = ?', [$token]);
    }

    /**
     * Vloží novú poukážku a vráti jej ID.
     *
     * @param array<string,scalar|null> $data Stĺpec => hodnota.
     */
    public function insert(array $data): int
    {
        return $this->db->insert('vouchers', $data);
    }

    /**
     * Upraví vybrané stĺpce poukážky podľa ID.
     *
     * @param array<string,scalar|null> $data Stĺpec => nová hodnota.
     */
    public function update(int $id, array $data): void
    {
        $this->db->update('vouchers', $data, ['id' => $id]);
    }

    /**
     * Zistí, či existuje aspoň jedna aktívna poukážka.
     */
    public function hasActive(): bool
    {
        $sql = 'SELECT 1 FROM ' . $this->t('vouchers') . " WHERE status = 'active' LIMIT 1";
        return null !== $this->db->value($sql);
    }

    /**
     * Nezaplatené objednávky z webu staršie ako $before (na zrušenie v cron úlohe).
     *
     * @return list<array{id:int,coupon_code:?string}>
     */
    public function staleUnpaid(string $before): array
    {
        $sql = 'SELECT id, coupon_code FROM ' . $this->t('vouchers')
            . " WHERE status = 'unpaid' AND source = 'web' AND created_at < ?";
        $out = [];
        foreach ($this->db->select($sql, [$before]) as $r) {
            $out[] = ['id' => (int) $r['id'], 'coupon_code' => $r['coupon_code']];
        }
        return $out;
    }

    /**
     * Prepne platnosť skončené aktívne poukážky na „expired“.
     */
    public function expireOld(string $today): void
    {
        $sql = 'UPDATE ' . $this->t('vouchers') . " SET status = 'expired'"
            . ' WHERE status = \'active\' AND valid_to IS NOT NULL AND valid_to < ?';
        $this->db->execute($sql, [$today]);
    }

    /**
     * Zaznamená čerpanie poukážky a vráti ID záznamu.
     *
     * @param array<string,scalar|null> $data Stĺpec => hodnota.
     */
    public function insertUse(array $data): int
    {
        return $this->db->insert('voucher_uses', $data);
    }

    /**
     * Čerpania poukážok danej rezervácie.
     *
     * @return list<array<string,mixed>>
     */
    public function usesForBooking(int $bookingId): array
    {
        return $this->db->select('SELECT * FROM ' . $this->t('voucher_uses') . ' WHERE booking_id = ?', [$bookingId]);
    }

    /**
     * Zmaže záznam o čerpaní poukážky.
     */
    public function deleteUse(int $id): void
    {
        $this->db->delete('voucher_uses', ['id' => $id]);
    }

    /**
     * Zníži zostatok a počet vstupov poukážky, nikdy pod nulu.
     */
    public function reduceBalance(int $id, float $amount, int $entries): void
    {
        $sql = 'UPDATE ' . $this->t('vouchers') . ' SET balance = ' . $this->dialect()->greatest('0', 'balance - ?')
            . ', entries_left = ' . $this->dialect()->greatest('0', 'entries_left - ?') . ' WHERE id = ?';
        $this->db->execute($sql, [$amount, $entries, $id]);
    }

    /**
     * Prepne vyčerpanú aktívnu poukážku na stav „used“.
     */
    public function markUsedIfDepleted(int $id): void
    {
        $sql = 'UPDATE ' . $this->t('vouchers') . " SET status = 'used' WHERE id = ? AND status = 'active'"
            . " AND ((kind = 'value' AND balance <= 0) OR (kind <> 'value' AND entries_left <= 0))";
        $this->db->execute($sql, [$id]);
    }

    /**
     * Vráti čerpanie poukážke (zrušená rezervácia): zvýši zostatok a vstupy, prípadne vráti do stavu „active“.
     */
    public function refundUse(int $id, float $amount, int $entries): void
    {
        $sql = 'UPDATE ' . $this->t('vouchers') . ' SET balance = balance + ?, entries_left = entries_left + ?, '
            . "status = CASE WHEN status = 'used' THEN 'active' ELSE status END WHERE id = ?";
        $this->db->execute($sql, [$amount, $entries, $id]);
    }
}
