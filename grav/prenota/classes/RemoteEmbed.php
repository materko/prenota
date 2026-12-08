<?php

/**
 * - Režim remote: formulár z iného webu s pluginom Prenota pre WordPress cez embed.js (EMBED.md, spôsob A alebo B).
 * - Správanie je rovnaké ako v starom plugine integrations/grav/prenota (nastavenia site a frame).
 * - [prenota] celý formulár; service=, category=, worker= výber; color=, preset=, radius=, buttons= vzhľad.
 * - [prenota mode=vouchers] poukážky; [prenota frame=true height=900] iframe.
 * - [prenota site="https://iny-web.sk"] iný web (adresa v úvodzovkách, inak ju shortcode-core nerozpozná).
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;

final class RemoteEmbed
{
    private const KEYS = ['service', 'category', 'worker', 'mode', 'preset', 'radius', 'buttons'];

    /**
     * HTML vloženia z iného webu.
     *
     * @param array<string,mixed> $params Parametre shortcodu.
     */
    public static function render(Grav $grav, array $params): string
    {
        $config = $grav['config'];
        $site   = rtrim((string) (($params['site'] ?? '') ?: $config->get('plugins.prenota.site')), '/');
        if (!preg_match('#^https?://#', $site)) {
            return '<p>Prenota: v nastaveniach pluginu chýba adresa webu s rezerváciami.</p>';
        }
        $e      = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $script = $site . '/wp-content/plugins/rezervacie/assets/embed.js';
        $param  = static fn (string $k) => isset($params[$k]) && is_scalar($params[$k]) ? (string) $params[$k] : '';
        $frame  = filter_var(
            '' !== $param('frame') ? $param('frame') : $config->get('plugins.prenota.frame', false),
            FILTER_VALIDATE_BOOLEAN
        );
        if ($frame) {
            $q = ['prenota_frame' => 1];
            foreach (self::KEYS as $k) {
                if ($param($k)) {
                    $q[$k] = $param($k);
                }
            }
            if ($param('color')) {
                $q['accent'] = $param('color');
            }
            $h = (int) ($param('height') ?: 900);
            return '<iframe data-prenota-frame src="' . $e($site . '/?' . http_build_query($q)) . '" title="Rezervácia"'
                . ' style="width:100%;border:0;height:' . $h . 'px" loading="lazy"></iframe>'
                . '<script src="' . $e($script) . '" async></script>';
        }
        $attrs = '';
        foreach (array_merge(self::KEYS, ['color']) as $k) {
            if ($param($k)) {
                $attrs .= ' data-' . $k . '="' . $e($param($k)) . '"';
            }
        }
        return '<div data-prenota' . $attrs . '></div><script src="' . $e($script) . '" async></script>';
    }
}
