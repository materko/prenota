<?php

/**
 * - SQL pravidiel pracovníka (tabuľka worker_rules): kategórie a služby, ktoré pracovník robí.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class SkillRepository extends Repository
{
    /**
     * Surové pravidlá pracovníka (kind, ref_id).
     *
     * @return list<array<string,mixed>>
     */
    public function rulesFor(int $workerId): array
    {
        return $this->db->select(
            'SELECT kind, ref_id FROM ' . $this->t('worker_rules') . ' WHERE worker_id = ?',
            [$workerId]
        );
    }

    /**
     * Nahradí pravidlá pracovníka novým zoznamom ID kategórií a služieb (bez núl a duplicít).
     *
     * @param array<mixed> $catIds ID kategórií.
     * @param array<mixed> $svcIds ID služieb.
     */
    public function setRules(int $workerId, array $catIds, array $svcIds): void
    {
        $this->db->delete('worker_rules', ['worker_id' => $workerId]);
        foreach (['cat' => $catIds, 'svc' => $svcIds] as $kind => $ids) {
            foreach (array_unique(array_filter(array_map('intval', $ids))) as $id) {
                $this->db->insert('worker_rules', ['worker_id' => $workerId, 'kind' => $kind, 'ref_id' => $id]);
            }
        }
    }
}
