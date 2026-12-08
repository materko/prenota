<?php

/**
 * - Nastavenia firmy v súbore JSON (Grav, app), vo WordPresse voľba rzv_settings.
 * - Uložené hodnoty prekryjú predvolené. Predvolené dodá funkcia vrstvy v aktuálnom jazyku textov.
 * - Predvolené hodnoty sa pamätajú podľa kľúča (napr. jazyka), lebo ich zostavenie prekladá desiatky textov.
 * - Funkcia pred uložením môže vynechať texty, ktoré sa rovnajú predvoleným (Settings\Defaults::strip).
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Config;

final class FileConfig implements Config
{
    private \Closure $defaults;

    private ?\Closure $beforeSave;

    private ?\Closure $key;

    /**
     * @var array<string,mixed>|null
     */
    private ?array $saved = null;

    /**
     * @var array<string,array<string,mixed>> Kľúč => predvolené nastavenia.
     */
    private array $cache = [];

    /**
     * @param string        $file       Súbor JSON s uloženými nastaveniami.
     * @param callable      $defaults   Funkcia bez argumentov, vráti predvolené nastavenia.
     * @param callable|null $beforeSave Funkcia, ktorá dostane nastavenia na uloženie a vráti, čo sa zapíše.
     * @param callable|null $key        Funkcia bez argumentov, vráti kľúč pamäte predvolených (napr. jazyk).
     */
    public function __construct(
        private string $file,
        callable $defaults,
        ?callable $beforeSave = null,
        ?callable $key = null
    ) {
        $this->defaults   = \Closure::fromCallable($defaults);
        $this->beforeSave = null === $beforeSave ? null : \Closure::fromCallable($beforeSave);
        $this->key        = null === $key ? null : \Closure::fromCallable($key);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    public function all(): array
    {
        $this->saved ??= FileOptions::read($this->file);
        return array_replace($this->defaults(), $this->saved);
    }

    public function save(array $all): void
    {
        if (null !== $this->beforeSave) {
            $all = (array) ($this->beforeSave)($all);
        }
        /** @var array<string,mixed> $all */
        FileOptions::write($this->file, $all);
        $this->saved = $all;
    }

    /**
     * Predvolené nastavenia (z pamäte pre aktuálny kľúč).
     *
     * @return array<string,mixed>
     */
    public function defaults(): array
    {
        $key = null === $this->key ? '' : (string) ($this->key)();
        if (!isset($this->cache[$key])) {
            $this->cache[$key] = (array) ($this->defaults)();
        }
        return $this->cache[$key];
    }
}
