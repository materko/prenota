<?php

/**
 * - SQL vernostného programu: počet návštev a útrata zákazníka nad tabuľkou bookings.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class LoyaltyRepository extends Repository
{
    /**
     * Počet dokončených návštev a súčet útraty zákazníka do daného času.
     * Návšteva je dokončená rezervácia alebo potvrdená rezervácia, ktorej termín už skončil.
     *
     * @return array<string,mixed>
     */
    public function progress(int $customerId, string $now): array
    {
        $sql = 'SELECT COUNT(*) AS visits, COALESCE(SUM(price - discount), 0) AS spend FROM '
            . $this->t('bookings')
            . " WHERE customer_id = ? AND (status = 'completed' OR (status = 'confirmed' AND end_at < ?))";
        return $this->db->row($sql, [$customerId, $now]) ?: [];
    }
}
