<?php

/**
 * - Interné hodnoty firmy v tabuľke app_options databázy firmy (samostatná app), vo WordPresse voľby get_option.
 * - Hodnota je uložená ako JSON; get() vráti pole, číslo, text alebo bool ako pred uložením.
 * - Prvé get() načíta všetky voľby jedným dotazom; refresh() ich načíta znova (napr. po získaní zámku).
 * - set() zapíše jeden riadok; súbežné vloženie toho istého mena skončí úpravou riadka.
 * - Chýbajúca tabuľka (pred Migrator::app) sa správa ako prázdna a nič sa nezapamätá.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Connection;
use Prenota\Core\Port\Options;

final class DbOptions implements Options
{
    /**
     * Tabuľka bez predpony (Storage\Schema::app).
     */
    public const TABLE = 'app_options';

    /**
     * @var array<string,mixed>|null
     */
    private ?array $values = null;

    public function __construct(private Connection $db)
    {
    }

    public function get(string $name, mixed $default = null): mixed
    {
        $values = $this->load();
        return array_key_exists($name, $values) ? $values[$name] : $default;
    }

    /**
     * Zabudne načítané hodnoty; ďalšie get() ich prečíta z databázy.
     */
    public function refresh(): void
    {
        $this->values = null;
    }

    public function set(string $name, mixed $value): void
    {
        $json  = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $table = $this->db->table(self::TABLE);
        $found = null !== $this->db->value('SELECT name FROM ' . $table . ' WHERE name = ?', [$name]);
        if ($found) {
            $this->db->update(self::TABLE, ['value' => $json], ['name' => $name]);
        } else {
            try {
                $this->db->insert(self::TABLE, ['name' => $name, 'value' => $json]);
            } catch (\RuntimeException $e) {
                // Iný proces riadok práve vložil.
                $this->db->update(self::TABLE, ['value' => $json], ['name' => $name]);
            }
        }
        if (null !== $this->values) {
            $this->values[$name] = json_decode($json, true);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function load(): array
    {
        if (null !== $this->values) {
            return $this->values;
        }
        try {
            $rows = $this->db->select('SELECT name, value FROM ' . $this->db->table(self::TABLE));
        } catch (\RuntimeException $e) {
            return [];
        }
        $values = [];
        foreach ($rows as $row) {
            $values[(string) $row['name']] = null === $row['value'] ? null : json_decode((string) $row['value'], true);
        }
        return $this->values = $values;
    }
}
