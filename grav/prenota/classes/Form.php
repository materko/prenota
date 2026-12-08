<?php

/**
 * - Formulár Prenota na stránke Grav: shortcode [prenota] a funkcia Twig prenota().
 * - Miestny režim: shortcode vloží zástupný prvok; onOutputGenerated ho pri každej požiadavke nahradí formulárom jadra.
 * - Zástupný prvok preto funguje aj v obsahu stránky z cache (data-config má odkaz na správu rezervácie a jazyk).
 * - Štýly a skripty formulára (widget.css, qrcode.js, widget.js) sa pridajú raz na stránku, len ak je na nej formulár.
 * - Vlastné CSS z nastavení (look_css) a súbor prenota/widget.css v téme sa pridajú za widget.css.
 * - Režim remote (nastavenie mode: remote alebo parameter site=) vloží formulár z WordPressu cez embed.js.
 * - Prihlásený účet Grav dostane v data-config token relácie (nonce), ako formulár vo WordPresse.
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Prenota\Core\Page\Widget;
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Sanitize;

final class Form
{
    private const ATTR = 'data-prenota-local';

    /**
     * Parametre shortcodu pre vzhľad a výber (color je to isté ako accent).
     */
    private const KEYS = [
        'category', 'service', 'worker', 'mode', 'preset', 'accent', 'color', 'radius', 'buttons', 'class',
    ];

    /**
     * HTML za shortcode alebo funkciu Twig.
     *
     * @param array<string,mixed> $params Parametre shortcodu.
     */
    public static function shortcode(Grav $grav, array $params): string
    {
        $site = (string) ($params['site'] ?? '');
        if ('' !== $site || 'remote' === $grav['config']->get('plugins.prenota.mode')) {
            return RemoteEmbed::render($grav, $params);
        }
        $atts = [];
        foreach (self::KEYS as $k) {
            if (isset($params[$k]) && is_scalar($params[$k]) && '' !== (string) $params[$k]) {
                $atts[$k] = (string) $params[$k];
            }
        }
        return '<div ' . self::ATTR . '="' . Html::attr((string) json_encode($atts)) . '"></div>';
    }

    /**
     * Nahradí zástupné prvky formulárom a pridá štýly a skripty.
     */
    public static function render(Grav $grav, string $html): string
    {
        if (!str_contains($html, self::ATTR . '="')) {
            return $html;
        }
        $kernel = Layer::kernel($grav);
        $widget = $kernel->get(Widget::class);
        $api    = $kernel->urls()->rest();
        $nonce  = Layer::token($grav);
        $html   = (string) preg_replace_callback(
            '/<div ' . self::ATTR . '="([^"]*)"><\/div>/',
            static function (array $m) use ($widget, $api, $nonce): string {
                $atts = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);
                return self::widget($widget, is_array($atts) ? $atts : [], $api, $nonce);
            },
            $html
        );
        return self::assets($grav, $kernel->urls()->asset(''), $html);
    }

    /**
     * Formulár jadra pre jeden shortcode.
     *
     * @param array<string,mixed> $atts  Parametre zo shortcodu.
     * @param string              $nonce Token relácie prihláseného účtu, inak ''.
     */
    private static function widget(Widget $widget, array $atts, string $api, string $nonce): string
    {
        $mode = 'vouchers' === ($atts['mode'] ?? '') ? 'vouchers' : 'booking';
        $sel  = ['category' => '', 'service' => '', 'worker' => ''];
        foreach (array_keys($sel) as $k) {
            $sel[$k] = isset($atts[$k]) ? (string) max(0, (int) $atts[$k]) : '';
        }
        $look = $sel + [
            'preset'  => Sanitize::key((string) ($atts['preset'] ?? '')),
            'buttons' => Sanitize::key((string) ($atts['buttons'] ?? '')),
            'accent'  => (string) ($atts['accent'] ?? $atts['color'] ?? ''),
            'radius'  => isset($atts['radius']) ? (string) max(0, (int) $atts['radius']) : '',
            'class'   => (string) ($atts['class'] ?? ''),
        ];
        $cfg = $widget->config($sel, $mode, self::query(), $api, $nonce);
        $id  = 'vouchers' === $mode ? '' : 'rzv-' . bin2hex(random_bytes(3));
        return $widget->markup($cfg, $widget->look($look), $id);
    }

    /**
     * Parametre adresy pre data-config (správa rezervácie, návrat z platby).
     *
     * @return array<string,mixed>
     */
    private static function query(): array
    {
        return array_intersect_key($_GET, array_flip(['rzv_manage', 'rzv_paid', 'rzv_pay']));
    }

    /**
     * Pridá štýly do hlavičky a skripty na koniec stránky.
     */
    private static function assets(Grav $grav, string $base, string $html): string
    {
        $dir  = dirname(__DIR__) . '/assets/';
        $ver  = static fn (string $file): string => (string) (@filemtime($dir . $file) ?: '0');
        $css  = $base . 'assets/widget.css?ver=' . $ver('widget.css');
        $head = '<link rel="stylesheet" id="rzv-widget-css" href="' . Html::attr($css) . '">';
        $css  = Sanitize::stripTags((string) Layer::kernel($grav)->config()->get('look_css'));
        if ('' !== $css) {
            $head .= '<style id="rzv-widget-inline-css">' . $css . '</style>';
        }
        $theme = (string) $grav['locator']->findResource('theme://prenota/widget.css', false);
        if ('' !== $theme) {
            $head .= '<link rel="stylesheet" id="rzv-widget-theme-css" href="'
                . Html::attr(rtrim((string) $grav['uri']->rootUrl(false), '/') . '/' . ltrim($theme, '/')) . '">';
        }
        $foot = '<script src="' . Html::attr($base . 'assets/vendor/qrcode.js?ver=1.4.4') . '"></script>'
            . '<script src="' . Html::attr($base . 'assets/widget.js?ver=' . $ver('widget.js')) . '"></script>';
        $html = self::insert($html, '</head>', $head, true);
        return self::insert($html, '</body>', $foot, false);
    }

    /**
     * Vloží kúsok HTML pred značku (alebo na začiatok či koniec, ak značka chýba).
     */
    private static function insert(string $html, string $tag, string $piece, bool $start): string
    {
        $pos = $start ? stripos($html, $tag) : strripos($html, $tag);
        if (false === $pos) {
            return $start ? $piece . $html : $html . $piece;
        }
        return substr($html, 0, $pos) . $piece . substr($html, $pos);
    }
}
