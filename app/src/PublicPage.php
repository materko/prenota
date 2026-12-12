<?php

/**
 * - Verejné stránky firmy: / je formulár rezervácie, /vouchers predaj poukážok (ako stránky WordPressu).
 * - Formulár zostaví jadro (Page\Widget) s rovnakým data-config ako shortcode; skripty sú widget.js a qrcode.js.
 * - Parametre rzv_manage, rzv_paid a rzv_pay z adresy idú do formulára (správa rezervácie, návrat z platby).
 * - Vlastné CSS z nastavení (look_css) sa pridá za widget.css; obal stránky (hlavička, záložky, karta) je page.css.
 * - Prihlásený účet dostane v data-config token relácie (nonce), ako formulár vo WordPresse.
 * - Firma v skúšobnej dobe a firma bez prevádzky majú noindex (TenantPolicy::noindex).
 * - Firma bez práva zápisu ukáže namiesto formulára text o nedostupnej rezervácii; správa rezervácie funguje.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Api\Reply;
use Prenota\Core\Page\Widget;
use Prenota\Core\Settings\Sanitizer;
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Initials;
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
        $accent = $k->get(Sanitizer::class)->hexColor((string) $k->config()->get('color_primary'));
        $tab    = static fn (string $url, string $text, string $tab): string => '<a href="' . Html::attr($url) . '"'
            . ($tab === $mode ? ' aria-current="page"' : '') . '>' . Html::esc($text) . '</a>';
        $html   = '<!doctype html><html lang="' . Html::attr(str_replace('_', '-', $k->translator()->locale()))
            . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . ($noindex ? '<meta name="robots" content="noindex">' : '')
            . '<title>' . Html::esc($title . ' – ' . $site) . '</title>'
            . '<link rel="stylesheet" id="rzv-widget-css" href="' . Html::attr($ver('assets/widget.css')) . '">'
            . '<link rel="stylesheet" id="rzv-page-css" href="' . Html::attr($ver('assets/page.css')) . '">'
            . ('' !== $css ? '<style id="rzv-widget-inline-css">' . $css . '</style>' : '')
            . '</head><body' . ('' !== $accent ? ' style="--rzv-page-accent:' . Html::attr($accent) . '"' : '')
            . '><div class="rzv-page"><header class="rzv-page__head"><span class="rzv-page__logo" aria-hidden="true">'
            . Html::esc(Initials::of($site)) . '</span><h1 class="rzv-page__title">' . Html::esc($site) . '</h1>'
            . '</header><nav class="rzv-page__nav">' . $tab($urls->booking(), __('Booking', 'rezervacie'), 'booking')
            . $tab($urls->home(self::VOUCHERS), __('Gift vouchers', 'rezervacie'), 'vouchers')
            . '</nav><main class="rzv-page__card">' . $form . '</main></div>'
            . '<script src="' . Html::attr($urls->asset('assets/vendor/qrcode.js') . '?ver=1.4.4') . '"></script>'
            . '<script src="' . Html::attr($ver('assets/widget.js')) . '"></script></body></html>';
        return new Reply(200, [
            'Content-Type'  => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-cache, must-revalidate, max-age=0, no-store, private',
        ] + ($noindex ? ['X-Robots-Tag' => 'noindex'] : []), $html);
    }
}
