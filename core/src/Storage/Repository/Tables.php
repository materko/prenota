<?php

/**
 * - Spoločné dotazy nad ľubovoľnou tabuľkou: riadok podľa ID, zoznam, väzobné tabuľky (pivot).
 * - Mená tabuliek, stĺpcov, podmienky $where a radenie $order sú doslovné fragmenty z kódu.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class Tables extends Repository
{
    /**
     * Riadok tabuľky podľa ID.
     *
     * @return array<string,mixed>|null
     */
    public function row(string $table, int $id): ?array
    {
        return $this->db->row('SELECT * FROM ' . $this->t($table) . ' WHERE id = ?', [$id]);
    }

    /**
     * Riadky s podmienkou a radením.
     *
     * @param list<scalar|null> $params Hodnoty pre „?“ v $where.
     * @return list<array<string,mixed>>
     */
    public function all(
        string $table,
        string $where = '1=1',
        string $order = 'priority DESC, id ASC',
        array $params = []
    ): array {
        return $this->db->select('SELECT * FROM ' . $this->t($table) . " WHERE $where ORDER BY "
            . $this->dialect()->orderBy($order), $params);
    }

    /**
     * ID druhej strany väzby, napr. pivot('service_worker', 'service_id', 5, 'worker_id').
     *
     * @return list<int>
     */
    public function pivot(string $table, string $key, int $id, string $other): array
    {
        $d    = $this->dialect();
        $sql  = 'SELECT ' . $d->quote($other) . ' FROM ' . $this->t($table) . ' WHERE ' . $d->quote($key) . ' = ?';
        return array_map('intval', $this->db->column($sql, [$id]));
    }

    /**
     * Nahradí väzby kľúča novým zoznamom ID (bez núl a duplicít).
     *
     * @param array<mixed> $ids Nové ID druhej strany.
     */
    public function setPivot(string $table, string $key, int $id, string $other, array $ids): void
    {
        $this->db->delete($table, [$key => $id]);
        foreach (array_unique(array_filter(array_map('intval', $ids))) as $o) {
            $this->db->insert($table, [$key => $id, $other => $o]);
        }
    }

    /**
     * Celá väzba: [ID kľúča => [ID druhej strany]].
     *
     * @return array<int,list<int>>
     */
    public function pivotMap(string $table, string $key, string $other): array
    {
        $d   = $this->dialect();
        $sql = 'SELECT ' . $d->quote($key) . ' AS k, ' . $d->quote($other) . ' AS o FROM ' . $this->t($table);
        $map = [];
        foreach ($this->db->select($sql) as $r) {
            $map[(int) $r['k']][] = (int) $r['o'];
        }
        return $map;
    }
}
