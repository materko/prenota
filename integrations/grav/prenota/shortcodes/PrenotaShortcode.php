<?php
namespace Grav\Plugin\Shortcodes;

use Thunder\Shortcode\Shortcode\ShortcodeInterface;

/**
 * [prenota]                          – celý rezervačný formulár
 * [prenota service=3]                – len jedna služba (aj category=, worker=)
 * [prenota color=#1d4ed8]           – iná farba (aj preset=theme|light|dark|custom, radius=, buttons=)
 * [prenota mode=vouchers]            – predaj darčekových poukážok
 * [prenota frame=true height=900]    – formulár v iframe
 * [prenota site=https://iny-web.sk]  – iný WordPress ako v nastaveniach pluginu
 */
class PrenotaShortcode extends Shortcode
{
    public function init()
    {
        $this->shortcode->getHandlers()->add('prenota', function (ShortcodeInterface $sc) {
            $site = rtrim((string) ($sc->getParameter('site') ?: $this->grav['config']->get('plugins.prenota.site')), '/');
            if (!preg_match('#^https?://#', $site)) {
                return '<p>Prenota: v nastaveniach pluginu chýba adresa webu s rezerváciami.</p>';
            }
            $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
            $script = $site . '/wp-content/plugins/rezervacie/assets/embed.js';

            $keys = ['service', 'category', 'worker', 'mode', 'preset', 'radius', 'buttons'];
            $frame = filter_var($sc->getParameter('frame', $this->grav['config']->get('plugins.prenota.frame', false)), FILTER_VALIDATE_BOOLEAN);

            if ($frame) {
                $q = ['prenota_frame' => 1];
                foreach ($keys as $k) {
                    if ($sc->getParameter($k)) {
                        $q[$k] = $sc->getParameter($k);
                    }
                }
                if ($sc->getParameter('color')) {
                    $q['accent'] = $sc->getParameter('color');
                }
                $h = (int) ($sc->getParameter('height') ?: 900);
                return '<iframe data-prenota-frame src="' . $e($site . '/?' . http_build_query($q)) . '" title="Rezervácia"'
                    . ' style="width:100%;border:0;height:' . $h . 'px" loading="lazy"></iframe>'
                    . '<script src="' . $e($script) . '" async></script>';
            }

            $attrs = '';
            foreach (array_merge($keys, ['color']) as $k) {
                if ($sc->getParameter($k)) {
                    $attrs .= ' data-' . $k . '="' . $e($sc->getParameter($k)) . '"';
                }
            }
            return '<div data-prenota' . $attrs . '></div><script src="' . $e($script) . '" async></script>';
        });
    }
}
