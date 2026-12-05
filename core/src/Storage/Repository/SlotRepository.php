<?php

/**
 * - SQL pre výpočet voľných termínov: blokované časy a aktívne rezervácie v danom rozsahu.
 * - Hraničné časy (start, end) dopočíta trieda pluginu v časovej zóne stránky.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class SlotRepository extends Repository
{
    /**
     * Blokácie, ktoré zasahujú do rozsahu [$start, $end), vrátane týždenne opakovaných
     * so začiatkom pred $end a platnosťou aspoň do dňa $from.
     *
     * @return list<array<string,mixed>>
     */
    public function blockedBetween(string $start, string $end, string $from): array
    {
        return $this->db->select(
            'SELECT * FROM ' . $this->t('blocked')
            . ' WHERE (start_at < ? AND end_at > ?)'
            . ' OR (repeat_weekly = 1 AND start_at < ? AND (repeat_until IS NULL OR repeat_until >= ?))',
            [$end, $start, $end, $from]
        );
    }

    /**
     * Aktívne rezervácie (nie zrušené, dokončené ani „no_show“), ktoré zasahujú do rozsahu
     * [$start, $end), okrem rezervácie $excludeId, s údajmi služby potrebnými pre kontrolu kolízií.
     *
     * @return list<array<string,mixed>>
     */
    public function activeBookingsBetween(string $start, string $end, int $excludeId): array
    {
        return $this->db->select(
            'SELECT b.id, b.worker_id, b.service_id, b.start_at, b.end_at,'
            . ' s.buffer_before, s.buffer_after, s.capacity'
            . ' FROM ' . $this->t('bookings') . ' b JOIN ' . $this->t('services') . ' s ON s.id = b.service_id'
            . " WHERE b.status IN ('pending','confirmed','awaiting_payment')"
            . ' AND b.start_at < ? AND b.end_at > ? AND b.id <> ?',
            [$end, $start, $excludeId]
        );
    }
}
