<?php

/**
 * - Pracovný čas z editora hodín: dni 1 (pondelok) až 7 (nedeľa) s príznakom open a textom intervalov.
 * - parseDays() robí to isté ako Crud::parse_days pluginu.
 * - Intervaly sú oddelené čiarkou alebo bodkočiarkou a majú tvar H:MM-H:MM.
 * - Interval, ktorý nekončí neskôr, ako začína, vypadne.
 * - Deň bez platného intervalu je zatvorený.
 */

declare(strict_types=1);

namespace Prenota\Core\Settings;

final class Hours
{
    /**
     * Prevedie odoslané dni na pole dní s intervalmi.
     *
     * @param array<int|string,mixed> $days Odoslané dni (1–7) s kľúčmi open a intervals.
     * @return array<int,array{open:bool,intervals:list<array{0:string,1:string}>}>
     */
    public static function parseDays(array $days): array
    {
        $out = [];
        for ($n = 1; $n <= 7; $n++) {
            $d         = is_array($days[$n] ?? null) ? $days[$n] : [];
            $text      = is_scalar($d['intervals'] ?? null) ? (string) $d['intervals'] : '';
            $intervals = [];
            foreach (preg_split('/[,;]+/', $text) ?: [] as $part) {
                if (preg_match('/(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})/', $part, $m)) {
                    $a = sprintf('%02d:%s', $m[1], $m[2]);
                    $b = sprintf('%02d:%s', $m[3], $m[4]);
                    if ($b > $a) {
                        $intervals[] = [$a, $b];
                    }
                }
            }
            $out[$n] = [
                'open'      => !empty($d['open']) && $intervals,
                'intervals' => $intervals,
            ];
        }
        return $out;
    }
}
