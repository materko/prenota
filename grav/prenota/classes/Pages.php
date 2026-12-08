<?php

/**
 * - Samostatné stránky jadra v Grave na rovnakých adresách ako vo WordPresse (odkazy v e-mailoch).
 * - ?rzv_ical=<pracovník>-<token> je odber rezervácií .ics; zlý tvar alebo token dá prázdnu stránku 404.
 * - ?rzv_voucher=<token> je poukážka na tlač, ?rzv_rate=<token> je formulár hodnotenia (GET aj POST).
 * - Neznámy token poukážky alebo hodnotenia nič nepošle a Grav zobrazí bežnú stránku, ako WordPress.
 * - Poradie je ako vo WordPresse: odber .ics (init), potom poukážka a hodnotenie (template_redirect).
 * - Hlavičky sú ako vo WordPresse: stav a hlavičky jadra a k nim nocache_headers().
 * - QR platba (/qr/{id}) a návrat zo Stripe (/stripe/return) sú trasy REST, obslúži ich Rest.
 * - V režime remote stránky neobsluhuje, lebo údaje sú vo WordPresse.
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Grav\Framework\Psr7\Response;
use Prenota\Core\Api\Request;
use Prenota\Core\Api\Response as CoreResponse;
use Prenota\Core\Calendar\Sync\Manager;
use Prenota\Core\Page\RatingPage;
use Prenota\Core\Page\VoucherPage;
use Prenota\Core\Text\Sanitize;

final class Pages
{
    /**
     * Hlavičky nocache_headers() WordPressu.
     */
    public const NOCACHE = [
        'Expires'       => 'Wed, 11 Jan 1984 05:00:00 GMT',
        'Cache-Control' => 'no-cache, must-revalidate, max-age=0, no-store, private',
    ];

    /**
     * Stránka pre požiadavku, alebo null, ak požiadavka žiadnej stránke nepatrí.
     *
     * @param array<string,mixed> $get  Parametre adresy ($_GET).
     * @param array<string,mixed> $post Parametre formulára ($_POST).
     */
    public static function handle(Grav $grav, string $method, array $get, array $post): ?Response
    {
        if ('remote' === $grav['config']->get('plugins.prenota.mode')) {
            return null;
        }
        $ical = self::param($get, 'rzv_ical');
        if ('' !== $ical) {
            return self::response(Layer::kernel($grav)->get(Manager::class)->feedPage($ical));
        }
        $voucher = self::param($get, 'rzv_voucher');
        if ('' !== $voucher && '0' !== $voucher) {
            $res = Layer::kernel($grav)->get(VoucherPage::class)->render($voucher);
            if (null !== $res) {
                return self::response($res);
            }
        }
        if (!array_key_exists('rzv_rate', $get)) {
            return null;
        }
        $method = strtoupper($method);
        $params = ['rzv_rate' => self::param($get, 'rzv_rate')];
        if ('POST' === $method) {
            $stars             = $post['stars'] ?? 0;
            $params['stars']   = is_scalar($stars) ? (int) $stars : 0;
            $comment           = $post['comment'] ?? '';
            $params['comment'] = is_string($comment) ? Sanitize::textarea($comment) : '';
        }
        $res = Layer::kernel($grav)->get(RatingPage::class)->render(new Request($method, '', $params));
        return null === $res ? null : self::response($res);
    }

    /**
     * Odpoveď PSR-7 pre Grav::close(): stav, hlavičky jadra a nocache_headers().
     */
    public static function response(CoreResponse $res): Response
    {
        // Hlavičky jadra prepíšu nocache_headers() ako header() vo WordPresse.
        return new Response($res->status(), $res->headers() + self::NOCACHE, $res->body());
    }

    /**
     * Textový parameter (sanitize_text_field), prázdny reťazec pri chýbajúcom alebo inom ako texte.
     *
     * @param array<string,mixed> $from
     */
    private static function param(array $from, string $name): string
    {
        $value = $from[$name] ?? '';
        return is_string($value) ? Sanitize::text($value) : '';
    }
}
