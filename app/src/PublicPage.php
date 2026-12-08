<?php

/**
 * - Verejné stránky firmy: / je formulár rezervácie, /vouchers predaj poukážok (ako stránky WordPressu).
 * - Formulár zostaví jadro (Page\Widget) s rovnakým data-config ako shortcode; skripty sú widget.js a qrcode.js.
 * - Parametre rzv_manage, rzv_paid a rzv_pay z adresy idú do formulára (správa rezervácie, návrat z platby).
 * - Vlastné CSS z nastavení (look_css) sa pridá za widget.css.
 * - Prihlásený účet dostane v data-config token relácie (nonce), ako formulár vo WordPresse.
 * - Firma v skúšobnej dobe a firma bez prevádzky majú noindex (TenantPolicy::noindex).
 * - Firma bez práva zápisu ukáže namiesto formulára text o nedostupnej rezervácii; správa rezervácie funguje.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Api\Reply;
use Prenota\Core\Page\Widget;
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;

final class PublicPage
{
    public const VOUCHERS = '/vouchers';

    public function __construct(private TenantKernel $tk, private TenantPolicy $policy)
    {
    }

    /**
     * Stránka formulára.
     *
     * @param array<string,mixed> $query Parametre adresy.
     */
    public function render(string $path, array $query): Reply
    {
        $k      = $this->tk->kernel;
        $urls   = $k->urls();
        $widget = $k->get(Widget::class);
        $mode   = self::VOUCHERS === $path ? 'vouchers' : 'booking';
        $params = array_intersect_key($query, array_flip(['rzv_manage', 'rzv_paid', 'rzv_pay']));
        $cfg    = $widget->config([], $mode, $params, $urls->rest(), $this->tk->token());
        $form   = $widget->markup($cfg, $widget->look([]), 'vouchers' === $mode ? '' : 'rzv-booking');
        // Firma bez práva zápisu: bez nových rezervácií a poukážok, odkaz na správu rezervácie ostáva.
        $open = $this->policy->writable($this->tk->tenant) || ('booking' === $mode && isset($params['rzv_manage']));
        if (!$open) {
            $form = '<p class="rzv-unavailable" role="status">' . Html::esc($this->policy->unavailableText()) . '</p>';
        }
        $noindex = $this->policy->noindex($this->tk->tenant);
        $site   = (string) $k->config()->get('business_name');
        $title  = 'vouchers' === $mode ? __('Gift vouchers', 'rezervacie') : __('Booking', 'rezervacie');
        $ver    = static fn (string $rel): string => $urls->asset($rel) . '?ver='
            . (@filemtime(App::file($rel)) ?: '0');
        $css    = Sanitize::stripTags((string) $k->config()->get('look_css'));
        $html   = '<!doctype html><html lang="' . Html::attr(str_replace('_', '-', $k->translator()->locale()))
            . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . ($noindex ? '<meta name="robots" content="noindex">' : '')
            . '<title>' . Html::esc($title . ' – ' . $site) . '</title>'
            . '<link rel="stylesheet" id="rzv-widget-css" href="' . Html::attr($ver('assets/widget.css')) . '">'
            . ('' !== $css ? '<style id="rzv-widget-inline-css">' . $css . '</style>' : '')
            . '<style>body{margin:0;font-family:system-ui,sans-serif}.rzv-page{max-width:960px;margin:0 auto;'
            . 'padding:16px}.rzv-page__nav a{margin-right:16px}</style></head><body><div class="rzv-page">'
            . '<header><h1>' . Html::esc($site) . '</h1><p class="rzv-page__nav"><a href="'
            . Html::attr($urls->booking()) . '">' . Html::esc(__('Booking', 'rezervacie')) . '</a><a href="'
            . Html::attr($urls->home(self::VOUCHERS)) . '">' . Html::esc(__('Gift vouchers', 'rezervacie'))
            . '</a></p></header><main>' . $form . '</main></div>'
            . '<script src="' . Html::attr($urls->asset('assets/vendor/qrcode.js') . '?ver=1.4.4') . '"></script>'
            . '<script src="' . Html::attr($ver('assets/widget.js')) . '"></script></body></html>';
        return new Reply(200, [
            'Content-Type'  => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-cache, must-revalidate, max-age=0, no-store, private',
        ] + ($noindex ? ['X-Robots-Tag' => 'noindex'] : []), $html);
    }
}
