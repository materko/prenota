<?php

/**
 * - SQL pre vyhľadanie pracovníka podľa prepojeného používateľa WordPressu.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class WorkerRepository extends Repository
{
    /**
     * ID najmenej očíslovaného aktívneho pracovníka prepojeného s daným používateľom.
     *
     * @return int ID pracovníka, alebo 0, ak taký neexistuje.
     */
    public function activeIdByUserId(int $userId): int
    {
        $v = $this->db->value(
            'SELECT id FROM ' . $this->t('workers') . ' WHERE user_id = ? AND active = 1 ORDER BY id LIMIT 1',
            [$userId]
        );
        return null !== $v ? (int) $v : 0;
    }
}
