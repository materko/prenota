<?php

/**
 * - Triedenie textu v SQLite podľa jazyka, podobne ako MySQL s utf8mb4 (SQLite inak triedi podľa bajtov).
 * - register() pridá spojeniu PDO SQLite triedenie PRENOTA; SqliteDialect::orderBy() ho pripíše k stĺpcom mien.
 * - Porovnanie nerozlišuje veľké a malé písmená ani diakritiku, ako MySQL *_ci.
 * - Výnimkou sú písmená, ktoré jazyk triedi samostatne: v slovenčine ä, č, ch, ô, š, ž, v češtine č, ch, ř, š, ž.
 * - Prázdny jazyk triedi ako utf8mb4_unicode_ci (Č hneď pri C), slovenčina ako utf8mb4_slovak_ci (Č za C).
 * - Rozšírenie intl (Collator) sa použije, ak pozná pravidlá jazyka webu; inak platí vlastná tabuľka písmen.
 * - Rovnaké texty vráti ako zhodné, preto o ich poradí rozhodne ďalší stĺpec radenia (napr. id).
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

use Prenota\Core\Text\Ascii;

final class Collation
{
    /**
     * Meno triedenia v SQL (… ORDER BY name COLLATE PRENOTA).
     */
    public const NAME = 'PRENOTA';

    /**
     * Písmená, ktoré jazyk triedi za základným písmenom (značka \x7f je za všetkými písmenami ASCII).
     */
    private const TAILORING = [
        'sk' => ['ch' => "h\x7f", 'č' => "c\x7f", 'ä' => "a\x7f", 'ô' => "o\x7f", 'š' => "s\x7f", 'ž' => "z\x7f"],
        'cs' => ['ch' => "h\x7f", 'č' => "c\x7f", 'ř' => "r\x7f", 'š' => "s\x7f", 'ž' => "z\x7f"],
    ];

    private ?\Collator $collator = null;

    /**
     * @var array<string,string>
     */
    private array $letters;

    /**
     * @param string $locale Jazyk webu, napr. sk_SK; prázdny = všeobecné pravidlá.
     * @param bool   $intl   Použiť rozšírenie intl, ak je k dispozícii (false = vždy vlastná tabuľka).
     */
    public function __construct(string $locale = '', bool $intl = true)
    {
        $lang          = self::language($locale);
        $this->letters = self::TAILORING[$lang] ?? [];
        if (!$intl || '' === $lang || !class_exists(\Collator::class)) {
            return;
        }
        try {
            $collator = new \Collator($locale);
        } catch (\Throwable $e) {
            return;
        }
        $valid = self::language((string) $collator->getLocale(\Locale::VALID_LOCALE));
        // Bez dát jazyka vráti intl všeobecné pravidlá (root); jazyk s vlastnými písmenami potom triedi tabuľka.
        if ($valid === $lang || [] === $this->letters) {
            $collator->setStrength(\Collator::PRIMARY);
            $this->collator = $collator;
        }
    }

    /**
     * Pridá triedenie PRENOTA spojeniu SQLite.
     */
    public function register(\PDO $pdo): void
    {
        $fn = fn ($a, $b): int => $this->compare((string) $a, (string) $b);
        if (method_exists($pdo, 'createCollation')) {
            $pdo->createCollation(self::NAME, $fn); // PHP 8.4+: Pdo\Sqlite.
        } else {
            $pdo->sqliteCreateCollation(self::NAME, $fn);
        }
    }

    /**
     * Porovnanie dvoch textov: záporné, nula alebo kladné číslo.
     */
    public function compare(string $a, string $b): int
    {
        if (null !== $this->collator) {
            $r = $this->collator->compare($a, $b);
            return false === $r ? strcmp($a, $b) <=> 0 : $r <=> 0;
        }
        return strcmp($this->key($a), $this->key($b)) <=> 0;
    }

    /**
     * Či porovnáva rozšírenie intl.
     */
    public function usesIntl(): bool
    {
        return null !== $this->collator;
    }

    /**
     * Kľúč triedenia bez intl: malé písmená, písmená jazyka so značkou, ostatné bez diakritiky.
     */
    public function key(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        return Ascii::fold([] === $this->letters ? $lower : strtr($lower, $this->letters));
    }

    /**
     * Jazyk z označenia, napr. sk_SK → sk.
     */
    private static function language(string $locale): string
    {
        return strtolower((string) preg_replace('/[_\-.@].*$/', '', trim($locale)));
    }
}
