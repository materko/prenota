<?php

/**
 * - Preklad bez slovníka: vráti anglický text (testy, jazyk en_US).
 * - withLocale() si jazyk pamätá, aby testy videli prepnutie.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Translator;

final class NullTranslator implements Translator
{
    public function __construct(private string $locale = 'en_US', private string $site = '')
    {
    }

    public function translate(string $text, string $context = ''): string
    {
        return $text;
    }

    public function plural(string $single, string $plural, int $number, string $context = ''): string
    {
        return 1 === $number ? $single : $plural;
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function siteLocale(): string
    {
        return '' !== $this->site ? $this->site : $this->locale;
    }

    public function withLocale(string $locale, callable $callback): mixed
    {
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
}
