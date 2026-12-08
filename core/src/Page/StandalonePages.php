<?php

/**
 * - Samostatné stránky jadra na adresách WordPressu pre vrstvy bez WordPressu (Grav, app).
 * - ?rzv_ical=<pracovník>-<token> je odber rezervácií .ics; zlý tvar alebo token dá prázdnu stránku 404.
 * - ?rzv_voucher=<token> je poukážka na tlač, ?rzv_rate=<token> je formulár hodnotenia (GET aj POST).
 * - Neznámy token poukážky alebo hodnotenia vráti null; vrstva zobrazí bežnú stránku, ako WordPress.
 * - Poradie je ako vo WordPresse: odber .ics (init), potom poukážka a hodnotenie (template_redirect).
 * - Hlavičky odpovede doplní vrstva o NOCACHE (nocache_headers() WordPressu); hlavičky jadra majú prednosť.
 * - QR platba (/qr/{id}) a návrat zo Stripe (/stripe/return) sú trasy REST.
 */

declare(strict_types=1);

namespace Prenota\Core\Page;

use Prenota\Core\Api\Request;
use Prenota\Core\Api\Response;
use Prenota\Core\Calendar\Sync\Manager;
use Prenota\Core\Kernel;
use Prenota\Core\Text\Sanitize;

final class StandalonePages
{
    /**
     * Hlavičky nocache_headers() WordPressu.
     */
    public const NOCACHE = [
        'Expires'       => 'Wed, 11 Jan 1984 05:00:00 GMT',
        'Cache-Control' => 'no-cache, must-revalidate, max-age=0, no-store, private',
    ];

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Stránka pre požiadavku, alebo null, ak požiadavka žiadnej stránke nepatrí.
     *
     * @param array<string,mixed> $get  Parametre adresy ($_GET).
     * @param array<string,mixed> $post Parametre formulára ($_POST).
     */
    public function handle(string $method, array $get, array $post): ?Response
    {
        $ical = self::param($get, 'rzv_ical');
        if ('' !== $ical) {
            return $this->k->get(Manager::class)->feedPage($ical);
        }
        $voucher = self::param($get, 'rzv_voucher');
        if ('' !== $voucher && '0' !== $voucher) {
            $res = $this->k->get(VoucherPage::class)->render($voucher);
            if (null !== $res) {
                return $res;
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
        return $this->k->get(RatingPage::class)->render(new Request($method, '', $params));
    }

    /**
     * Hlavičky na odoslanie: hlavičky jadra a k nim nocache_headers() (jadro ich prepíše ako header() vo WordPresse).
     *
     * @return array<string,string>
     */
    public static function headers(Response $res): array
    {
        return $res->headers() + self::NOCACHE;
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
