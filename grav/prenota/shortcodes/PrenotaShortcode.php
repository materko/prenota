<?php

/**
 * - Shortcode [prenota] pre plugin shortcode-core.
 * - [prenota] celý formulár; [prenota service=3] (aj category=, worker=) len výber; [prenota mode=vouchers] poukážky.
 * - Vzhľad: color= alebo accent=, preset=theme|light|dark|custom, radius=, buttons=pill|round|square, class=.
 * - [prenota site="https://iny-web.sk"] alebo nastavenie mode: remote vloží formulár z webu s pluginom pre WordPress.
 */

declare(strict_types=1);

namespace Grav\Plugin\Shortcodes;

use Grav\Plugin\Prenota\Form;
use Thunder\Shortcode\Shortcode\ShortcodeInterface;

class PrenotaShortcode extends Shortcode
{
    public function init(): void
    {
        $this->shortcode->getHandlers()->add(
            'prenota',
            fn (ShortcodeInterface $sc): string => Form::shortcode($this->grav, $sc->getParameters())
        );
    }
}
