<?php

/**
 * - Záznam deštruktívnych a správcovských akcií platformy do súboru data/audit.log (jeden riadok JSON na akciu).
 * - Riadok má čas v UTC, kto akciu spustil (cli, cron, e-mail správcu platformy), akciu, firmu a podrobnosti.
 * - Záznam nikdy neobsahuje heslá, tokeny ani kľúče; volajúci dáva len stav, dátumy a mená tabuliek.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Port\Clock;

final class Audit
{
    public function __construct(private string $file, private Clock $clock)
    {
    }

    /**
     * Zapíše akciu.
     *
     * @param array<string,mixed> $details
     */
    public function log(string $actor, string $action, string $slug, array $details = []): void
    {
        $line = json_encode([
            'time'    => gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()),
            'actor'   => $actor,
            'action'  => $action,
            'tenant'  => $slug,
            'details' => $details,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $old = umask(0077);
        try {
            if (false === @file_put_contents($this->file, $line . "\n", FILE_APPEND | LOCK_EX)) {
                error_log('Prenota audit: cannot write ' . basename($this->file) . ': ' . (string) $line);
            }
        } finally {
            umask($old);
        }
    }

    /**
     * Posledné riadky záznamu (najnovší posledný).
     *
     * @return list<array<string,mixed>>
     */
    public function tail(int $count = 50): array
    {
        $lines = is_file($this->file) ? (array) @file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        $out   = [];
        foreach (array_slice($lines, -$count) as $line) {
            $row = json_decode((string) $line, true);
            if (is_array($row)) {
                /** @var array<string,mixed> $row */
                $out[] = $row;
            }
        }
        return $out;
    }
}
