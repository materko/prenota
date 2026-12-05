<?php

/**
 * - SQL platieb (tabuľka payments).
 * - Niektoré metódy upravujú aj súvisiacu rezerváciu (tabuľka bookings) po zaplatení.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class PaymentRepository extends Repository
{
    /**
     * Vloží novú platbu a vráti jej ID.
     *
     * @param array<string,scalar|null> $data Stĺpec => hodnota.
     */
    public function insert(array $data): int
    {
        return $this->db->insert('payments', $data);
    }

    /**
     * Upraví vybrané stĺpce platby podľa ID.
     *
     * @param array<string,scalar|null> $data Stĺpec => nová hodnota.
     */
    public function update(int $id, array $data): void
    {
        $this->db->update('payments', $data, ['id' => $id]);
    }

    /**
     * Atomicky oznaci platbu ako zaplatenu, len ak este zaplatena nie je.
     *
     * @return bool True, ak tento vypocet platbu skutocne prepol na zaplatenu.
     */
    public function markPaidIfPending(int $id, string $paidAt): bool
    {
        $sql = 'UPDATE ' . $this->t('payments') . " SET status = 'paid', paid_at = ? WHERE id = ? AND status <> 'paid'";
        return $this->db->execute($sql, [$paidAt, $id]) > 0;
    }

    /**
     * Zruší čakajúce platby rezervácie (nahradené inou platbou alebo rezervácia zanikla).
     */
    public function cancelPendingForBooking(int $bookingId): void
    {
        $this->db->update('payments', ['status' => 'cancelled'], ['booking_id' => $bookingId, 'status' => 'pending']);
    }

    /**
     * Zruší čakajúce platby poukážky.
     */
    public function cancelPendingForVoucher(int $voucherId): void
    {
        $this->db->update('payments', ['status' => 'cancelled'], ['voucher_id' => $voucherId, 'status' => 'pending']);
    }

    /**
     * Súčet zaplatených platieb rezervácie.
     */
    public function sumPaidForBooking(int $bookingId): float
    {
        $sql = 'SELECT COALESCE(SUM(amount), 0) FROM ' . $this->t('payments')
            . " WHERE booking_id = ? AND status = 'paid'";
        return (float) $this->db->value($sql, [$bookingId]);
    }

    /**
     * Nastaví uhradenú sumu rezervácie po prijatí platby.
     */
    public function updateBookingPaid(int $bookingId, float $paid, string $updatedAt): void
    {
        $this->db->update('bookings', ['paid' => $paid, 'updated_at' => $updatedAt], ['id' => $bookingId]);
    }

    /**
     * Nastaví stav rezervácie a zruší jej lehotu na platbu.
     */
    public function updateBookingStatus(int $bookingId, string $status): void
    {
        $this->db->update('bookings', ['status' => $status, 'expires_at' => null], ['id' => $bookingId]);
    }

    /**
     * ID rezervácií, ktorým vypršala lehota na platbu (čakajú na platbu, lehota je v minulosti).
     *
     * @return list<int>
     */
    public function expiredAwaitingBookingIds(string $before, int $limit = 100): array
    {
        $sql = 'SELECT id FROM ' . $this->t('bookings')
            . " WHERE status = 'awaiting_payment' AND expires_at IS NOT NULL AND expires_at < ? LIMIT $limit";
        return array_map('intval', $this->db->column($sql, [$before]));
    }
}
