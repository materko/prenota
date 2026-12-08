<?php

/**
 * - Funkcie prekladu app s rovnakým menom ako vo WordPresse (wp i18n make-pot ich nájde podľa mena).
 * - Súbor app ich musí importovať (use function Prenota\App\__;); prekladá trieda I18n.
 * - Druhý argument je vždy doména 'rezervacie'.
 */

declare(strict_types=1);

namespace Prenota\App;

/**
 * Preloží text.
 */
function __(string $text, string $domain = 'rezervacie'): string
{
    return I18n::translate($text);
}

/**
 * Preloží text s kontextom.
 */
function _x(string $text, string $context, string $domain = 'rezervacie'): string
{
    return I18n::translate($text, $context);
}
