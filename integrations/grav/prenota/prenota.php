<?php
namespace Grav\Plugin;

use Grav\Common\Plugin;

/**
 * Prenota – rezervačný formulár na stránke Grav cez shortcode [prenota].
 * Rezervácie, kalendár a administrácia bežia na WordPresse s pluginom Prenota (nastavenie „site“).
 * Vyžaduje plugin shortcode-core.
 */
class PrenotaPlugin extends Plugin
{
    public static function getSubscribedEvents(): array
    {
        return [
            'onShortcodeHandlers' => ['onShortcodeHandlers', 0],
        ];
    }

    public function onShortcodeHandlers(): void
    {
        $this->grav['shortcode']->registerAllShortcodes(__DIR__ . '/shortcodes');
    }
}
