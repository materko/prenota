<?php

/**
 * - SQL importu a exportu katalógu (kategórie, služby, doplnky a väzobné tabuľky).
 * - columns() číta mená stĺpcov tabuľky; MySQL a SQLite majú na to iný príkaz (SHOW COLUMNS vs. PRAGMA).
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class CatalogAdminRepository extends Repository
{
    /**
     * Všetky riadky tabuľky (export).
     *
     * @return list<array<string,mixed>>
     */
    public function exportRows(string $table): array
    {
        return $this->db->select('SELECT * FROM ' . $this->t($table));
    }

    /**
     * Mená stĺpcov tabuľky (na obmedzenie importovaného riadku na existujúce stĺpce).
     *
     * @return list<string>
     */
    public function columns(string $table): array
    {
        $full = $this->t($table);
        // SQLite nemá SHOW COLUMNS; PRAGMA vracia riadky so stĺpcom "name".
        // Názov tabuľky je z kódu (Schema), nie od používateľa.
        if ('sqlite' === $this->dialect()->name()) {
            $rows = $this->db->select('PRAGMA table_info(' . $this->dialect()->quote($full) . ')');
            return array_map(static fn (array $r): string => (string) $r['name'], $rows);
        }
        $names = $this->db->column('SHOW COLUMNS FROM ' . $this->dialect()->quote($full));
        return array_map(static fn (?string $n): string => (string) $n, $names);
    }

    /**
     * Vloží riadok, alebo ho prepíše, ak už existuje rovnaký primárny kľúč (REPLACE INTO, funguje v MySQL aj SQLite).
     *
     * @param array<string,scalar|null> $row Stĺpec => hodnota, stĺpce už obmedzené na existujúce v tabuľke.
     */
    public function replaceRow(string $table, array $row): void
    {
        $d            = $this->dialect();
        $cols         = implode(', ', array_map(static fn (string $c): string => $d->quote($c), array_keys($row)));
        $placeholders = implode(', ', array_fill(0, count($row), '?'));
        $this->db->execute(
            'REPLACE INTO ' . $this->t($table) . ' (' . $cols . ') VALUES (' . $placeholders . ')',
            array_values($row)
        );
    }

    /**
     * Zmení režim schopností pracovníka (skill_mode) pri importe.
     */
    public function setWorkerSkillMode(int $id, string $mode): void
    {
        $this->db->update('workers', ['skill_mode' => $mode], ['id' => $id]);
    }
}
