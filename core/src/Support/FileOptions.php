<?php

/**
 * - Interné hodnoty pluginu v súbore JSON (Grav, app), vo WordPresse voľby get_option.
 * - set() pod zámkom súboru znova načíta súbor, zmení jeden kľúč a zapíše celý súbor cez dočasný súbor.
 * - Súbor sa vytvorí pri prvom zápise; priečinok musí existovať.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Options;

final class FileOptions implements Options
{
    /**
     * @var array<string,mixed>|null
     */
    private ?array $values = null;

    public function __construct(private string $file)
    {
    }

    public function get(string $name, mixed $default = null): mixed
    {
        $values = $this->values ??= self::read($this->file);
        return array_key_exists($name, $values) ? $values[$name] : $default;
    }

    /**
     * Zabudne načítané hodnoty; ďalšie get() prečíta súbor znova (napr. po získaní zámku).
     */
    public function refresh(): void
    {
        $this->values = null;
    }

    public function set(string $name, mixed $value): void
    {
        $lock = fopen($this->file . '.lock', 'c');
        if (false !== $lock) {
            flock($lock, LOCK_EX);
        }
        try {
            $values        = self::read($this->file);
            $values[$name] = $value;
            self::write($this->file, $values);
            $this->values = $values;
        } finally {
            if (false !== $lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Obsah súboru JSON ako pole (chýbajúci alebo poškodený súbor = prázdne pole).
     *
     * @return array<string,mixed>
     */
    public static function read(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    /**
     * Zapíše pole do súboru JSON cez dočasný súbor (iný proces nikdy nečíta polovičný súbor).
     *
     * @param array<string,mixed> $data Údaje.
     * @throws \RuntimeException Ak zápis zlyhá.
     */
    public static function write(string $file, array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tmp  = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (false === $json || false === @file_put_contents($tmp, $json . "\n") || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('Cannot write ' . basename($file) . '.');
        }
    }
}
