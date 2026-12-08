<?php

/**
 * - Preklad textov jadra zo súborov <doména>-<jazyk>.l10n.php (formát WordPressu 6.5, obyčajné pole PHP).
 * - Kľúč s kontextom je „kontext\x04text“; tvary množného čísla sú v hodnote oddelené znakom \0.
 * - Jazyk en_US sú texty v kóde. Jazyk bez súboru platí ako en_US.
 * - Jazyk z požiadavky sa overí ako vo WordPresse (I18n::sanitize): „cs“ a „cs-CZ“ dajú cs_CZ.
 * - Súbor sa načíta až pri prvom použití jazyka.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Translator;

final class L10nTranslator implements Translator
{
    /**
     * @var array<string,array<string,string>> Jazyk => preklady.
     */
    private array $messages = [];

    /**
     * @var array<string,PluralForms>
     */
    private array $plurals = [];

    /**
     * @var list<string>|null
     */
    private ?array $locales = null;

    private string $locale;

    private string $site;

    /**
     * @param string $dir    Priečinok so súbormi .l10n.php.
     * @param string $locale Jazyk textov (napr. sk, sk_SK alebo sk-SK).
     * @param string $site   Jazyk webu; prázdny = $locale.
     * @param string $domain Doména prekladu.
     */
    public function __construct(
        private string $dir,
        string $locale = 'en_US',
        string $site = '',
        private string $domain = 'rezervacie'
    ) {
        $this->locale = $this->sanitize($locale) ?: 'en_US';
        $this->site   = '' !== $site ? ($this->sanitize($site) ?: 'en_US') : $this->locale;
    }

    public function translate(string $text, string $context = ''): string
    {
        $value = $this->lookup($context, $text);
        if (null === $value) {
            return $text;
        }
        $pos = strpos($value, "\0");
        return false === $pos ? $value : substr($value, 0, $pos);
    }

    public function plural(string $single, string $plural, int $number, string $context = ''): string
    {
        $value = $this->lookup($context, $single);
        if (null === $value) {
            return 1 === $number ? $single : $plural;
        }
        $forms = explode("\0", $value);
        $index = ($this->plurals[$this->locale] ?? new PluralForms(''))->index($number);
        return $forms[$index] ?? (1 === $number ? $single : $plural);
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function siteLocale(): string
    {
        return $this->site;
    }

    public function withLocale(string $locale, callable $callback): mixed
    {
        $locale = $this->sanitize($locale);
        if ('' === $locale || $locale === $this->locale) {
            return $callback();
        }
        $before       = $this->locale;
        $this->locale = $locale;
        try {
            return $callback();
        } finally {
            $this->locale = $before;
        }
    }

    /**
     * Jazyky s prekladom; en_US sú texty v kóde.
     *
     * @return list<string>
     */
    public function locales(): array
    {
        if (null === $this->locales) {
            $this->locales = ['en_US'];
            $files         = glob($this->dir . '/' . $this->domain . '-*.l10n.php') ?: [];
            sort($files);
            foreach ($files as $file) {
                $re = '/' . preg_quote($this->domain, '/') . '-([a-z]{2,3}(?:_[A-Z]{2})?(?:_[a-z0-9]+)?)\.l10n\.php$/';
                if (preg_match($re, $file, $m)) {
                    $this->locales[] = $m[1];
                }
            }
            $this->locales = array_values(array_unique($this->locales));
        }
        return $this->locales;
    }

    /**
     * Platný jazyk alebo ''. Jazyk bez prekladu skúsi podľa prvých dvoch písmen (cs → cs_CZ).
     */
    public function sanitize(string $locale): string
    {
        $locale = str_replace('-', '_', trim($locale));
        if ('' === $locale || !preg_match('/^[A-Za-z0-9_]+$/', $locale)) {
            return '';
        }
        $all = $this->locales();
        if (in_array($locale, $all, true)) {
            return $locale;
        }
        $lang = strtolower(substr($locale, 0, 2));
        foreach ($all as $l) {
            if (str_starts_with($l, $lang)) {
                return $l;
            }
        }
        return '';
    }

    /**
     * Preklad z aktuálneho jazyka alebo null.
     */
    private function lookup(string $context, string $text): ?string
    {
        $messages = $this->load($this->locale);
        $value    = $messages['' !== $context ? $context . "\x04" . $text : $text] ?? null;
        return null === $value || '' === $value ? null : $value;
    }

    /**
     * @return array<string,string>
     */
    private function load(string $locale): array
    {
        if (!isset($this->messages[$locale])) {
            $data = [];
            $file = $this->dir . '/' . $this->domain . '-' . $locale . '.l10n.php';
            if ('en_US' !== $locale && is_file($file)) {
                $loaded = include $file;
                $data   = is_array($loaded) ? $loaded : [];
            }
            $this->messages[$locale] = isset($data['messages']) && is_array($data['messages']) ? $data['messages'] : [];
            $this->plurals[$locale]  = new PluralForms((string) ($data['plural-forms'] ?? ''));
        }
        return $this->messages[$locale];
    }
}
