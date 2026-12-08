<?php

/**
 * - SQL pre jednoduchý CRUD admin obrazoviek nad ľubovoľnou tabuľkou (zoznam, hľadanie, uloženie, zmazanie).
 * - Názov tabuľky je parameter metódy (krátky názov bez predpony), rovnako ako pri Tables.
 * - $where a $order sú doslovné fragmenty SQL z definície obrazovky v kóde, nikdy vstup používateľa.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

use Prenota\Core\Storage\Sql;

final class AdminListRepository extends Repository
{
    /**
     * Riadky tabuľky s podmienkou, hľadaním vo viacerých stĺpcoch, radením a stránkovaním.
     *
     * @param list<scalar|null> $params     Hodnoty pre „?“ vo $where.
     * @param list<string>      $searchCols Stĺpce prehľadávané hľadaným textom (spojené OR).
     * @return list<array<string,mixed>>
     */
    public function rows(
        string $table,
        string $where,
        array $params,
        string $order,
        array $searchCols,
        string $search,
        int $limit,
        int $offset
    ): array {
        [$sqlWhere, $allParams] = $this->withSearch($where, $params, $searchCols, $search);
        $sql = 'SELECT * FROM ' . $this->t($table) . " WHERE $sqlWhere ORDER BY "
            . $this->dialect()->orderBy($order) . ' LIMIT ? OFFSET ?';
        return $this->db->select($sql, array_merge($allParams, [$limit, $offset]));
    }

    /**
     * Počet riadkov za rovnakých podmienok ako rows() (bez LIMIT a OFFSET).
     *
     * @param list<scalar|null> $params     Hodnoty pre „?“ vo $where.
     * @param list<string>      $searchCols Stĺpce prehľadávané hľadaným textom.
     */
    public function count(string $table, string $where, array $params, array $searchCols, string $search): int
    {
        [$sqlWhere, $allParams] = $this->withSearch($where, $params, $searchCols, $search);
        return (int) $this->db->value('SELECT COUNT(*) FROM ' . $this->t($table) . " WHERE $sqlWhere", $allParams);
    }

    /**
     * Uloží záznam: upraví existujúci podľa ID, alebo vloží nový a vráti jeho ID.
     *
     * @param array<string,scalar|null> $data Stĺpec => hodnota.
     */
    public function save(string $table, array $data, int $id): int
    {
        if ($id) {
            $this->db->update($table, $data, ['id' => $id]);
            return $id;
        }
        return $this->db->insert($table, $data);
    }

    /**
     * Zmaže riadky podľa podmienky „stĺpec = hodnota“ (hlavný záznam alebo riadok väzby).
     *
     * @param array<string,scalar|null> $where Stĺpec => hodnota.
     */
    public function delete(string $table, array $where): int
    {
        return $this->db->delete($table, $where);
    }

    /**
     * Doplní k $where podmienku hľadania (LIKE cez zoznam stĺpcov) a vráti ju spolu s hodnotami.
     *
     * @param list<scalar|null> $params     Pôvodné hodnoty pre „?“ vo $where.
     * @param list<string>      $searchCols Stĺpce prehľadávané hľadaným textom.
     * @return array{0:string,1:list<scalar|null>}
     */
    private function withSearch(string $where, array $params, array $searchCols, string $search): array
    {
        if ('' === $search || !$searchCols) {
            return [$where, $params];
        }
        $esc  = $this->dialect()->likeEscape();
        $cond = implode(' OR ', array_map(static fn (string $c): string => "$c LIKE ? $esc", $searchCols));
        $like = Sql::like($search);
        return [$where . ' AND (' . $cond . ')', array_merge($params, array_fill(0, count($searchCols), $like))];
    }
}
