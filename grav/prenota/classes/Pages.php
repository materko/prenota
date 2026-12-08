<?php

/**
 * - Samostatné stránky jadra v Grave na rovnakých adresách ako vo WordPresse (odkazy v e-mailoch).
 * - Stránky obslúži jadro (Page\StandalonePages), spoločné s app.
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
use Prenota\Core\Api\Response as CoreResponse;
use Prenota\Core\Page\StandalonePages;

final class Pages
{
    /**
     * Hlavičky nocache_headers() WordPressu.
     */
    public const NOCACHE = StandalonePages::NOCACHE;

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
        if (!array_key_exists('rzv_ical', $get) && !array_key_exists('rzv_voucher', $get)
            && !array_key_exists('rzv_rate', $get)) {
            return null;
        }
        $res = Layer::kernel($grav)->get(StandalonePages::class)->handle($method, $get, $post);
        return null === $res ? null : self::response($res);
    }

    /**
     * Odpoveď PSR-7 pre Grav::close(): stav, hlavičky jadra a nocache_headers().
     */
    public static function response(CoreResponse $res): Response
    {
        return new Response($res->status(), StandalonePages::headers($res), $res->body());
    }
}
