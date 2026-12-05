<?php

/**
 * - SQL rezervácií: vloženie, úprava, nájdenie podľa ID alebo tokenu, zoznam s filtrami, počet.
 * - search() a count() poskladajú podmienku WHERE z poľa filtrov
 *   (from, to, status, worker_id, service_id, customer_id, q).
 * - Hraničné časy (from/to) a preklad stavov dopočíta trieda pluginu, repozitár berie hotové hodnoty.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

use Prenota\Core\Storage\Sql;

final class BookingRepository extends Repository
{
    /**
     * Vloží rezerváciu a vráti jej ID.
     *
     * @param array<string,scalar|null> $data Stĺpce rezervácie.
     */
    public function insert(array $data): int
    {
        return $this->db->insert('bookings', $data);
    }

    /**
     * Upraví stĺpce rezervácie podľa ID.
     *
     * @param array<string,scalar|null> $data Nové hodnoty.
     */
    public function update(int $id, array $data): void
    {
        $this->db->update('bookings', $data, ['id' => $id]);
    }

    /**
     * Rezervácia podľa ID s údajmi zákazníka, služby a pracovníka.
     *
     * @return array<string,mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->row($this->selectSql() . ' WHERE b.id = ?', [$id]);
    }

    /**
     * Rezervácia podľa verejného tokenu.
     *
     * @return array<string,mixed>|null
     */
    public function findByToken(string $token): ?array
    {
        return $this->db->row($this->selectSql() . ' WHERE b.token = ?', [$token]);
    }

    /**
     * Zoznam rezervácií podľa filtrov, zoradený podľa start_at.
     *
     * @param array<string,mixed> $f Filtre: from, to, status, worker_id, service_id,
     *                                 customer_id, q, order, limit, offset.
     * @return list<array<string,mixed>>
     */
    public function search(array $f): array
    {
        [$where, $params] = $this->where($f);
        $sql = $this->selectSql() . " WHERE $where ORDER BY b.start_at "
            . ('DESC' === ($f['order'] ?? 'ASC') ? 'DESC' : 'ASC');
        if (!empty($f['limit'])) {
            $sql     .= ' LIMIT ? OFFSET ?';
            $params[] = (int) $f['limit'];
            $params[] = (int) ($f['offset'] ?? 0);
        }
        return $this->db->select($sql, $params);
    }

    /**
     * Počet rezervácií podľa rovnakých filtrov ako search().
     *
     * @param array<string,mixed> $f Filtre.
     */
    public function count(array $f): int
    {
        [$where, $params] = $this->where($f);
        $sql = 'SELECT COUNT(*) FROM ' . $this->t('bookings') . ' b LEFT JOIN ' . $this->t('customers')
            . ' c ON c.id = b.customer_id WHERE ' . $where;
        return (int) $this->db->value($sql, $params);
    }

    /**
     * Zruší nevybavené platby rezervácie (pri jej zrušení).
     */
    public function cancelPendingPayments(int $bookingId): void
    {
        $this->db->update('payments', ['status' => 'cancelled'], ['booking_id' => $bookingId, 'status' => 'pending']);
    }

    /**
     * Rezervácie čakajúce na pripomienku v danom okne, zoradené podľa začiatku.
     *
     * @return list<array<string,mixed>>
     */
    public function dueForReminder(string $after, string $until, int $limit = 200): array
    {
        return $this->db->select(
            'SELECT id, start_at, created_at, reminder_sent FROM ' . $this->t('bookings')
            . " WHERE status IN ('confirmed','pending') AND reminder_sent < 2 AND start_at > ? AND start_at <= ?"
            . ' ORDER BY start_at ASC LIMIT ?',
            [$after, $until, $limit]
        );
    }

    /**
     * Základný SELECT rezervácie s JOIN na zákazníka, službu a pracovníka.
     */
    private function selectSql(): string
    {
        return 'SELECT b.*, c.first_name, c.last_name, c.email, c.phone, c.locale,'
            . ' s.name AS service_name, s.color AS service_color,'
            . ' w.name AS worker_name, w.color AS worker_color'
            . ' FROM ' . $this->t('bookings') . ' b'
            . ' LEFT JOIN ' . $this->t('customers') . ' c ON c.id = b.customer_id'
            . ' LEFT JOIN ' . $this->t('services') . ' s ON s.id = b.service_id'
            . ' LEFT JOIN ' . $this->t('workers') . ' w ON w.id = b.worker_id';
    }

    /**
     * Poskladá podmienku WHERE a hodnoty pre „?“ z filtrov zoznamu.
     *
     * @param array<string,mixed> $f Filtre.
     * @return array{0:string,1:list<scalar|null>}
     */
    private function where(array $f): array
    {
        $w = ['1=1'];
        $a = [];
        if (!empty($f['from'])) {
            $w[] = 'b.start_at >= ?';
            $a[] = (string) $f['from'];
        }
        if (!empty($f['to'])) {
            $w[] = 'b.start_at < ?';
            $a[] = (string) $f['to'];
        }
        if (!empty($f['status'])) {
            $st  = array_values((array) $f['status']);
            $w[] = 'b.status IN (' . Sql::in($st) . ')';
            array_push($a, ...$st);
        }
        foreach (['worker_id', 'service_id', 'customer_id'] as $k) {
            if (!empty($f[$k])) {
                $w[] = "b.$k = ?";
                $a[] = (int) $f[$k];
            }
        }
        if (!empty($f['q'])) {
            $like = Sql::like((string) $f['q']);
            $esc  = $this->dialect()->likeEscape();
            $name = $this->dialect()->concat('c.first_name', "' '", 'c.last_name');
            $w[]  = "(c.first_name LIKE ? $esc OR c.last_name LIKE ? $esc OR c.email LIKE ? $esc"
                . " OR c.phone LIKE ? $esc OR $name LIKE ? $esc)";
            array_push($a, $like, $like, $like, $like, $like);
        }
        return [implode(' AND ', $w), $a];
    }
}
