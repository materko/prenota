<?php

/**
 * - Zoznamy administrácie pre admin-ui: rezervácie, export CSV, čakacia listina a hodnotenia.
 * - Zoznam je jeden dokument s textami, bunkami a akciami; akcia vráti výsledok a admin-ui zoznam načíta znova.
 * - Zmena stavu rezervácie ignoruje chybu domény rovnako ako stará akcia admin-post rzv_status.
 * - Odpoveď na hodnotenie vráti msg=saved, admin-ui ho pridá do adresy ako staré presmerovanie.
 * - Prístup (správca, Route::MANAGER) kontroluje Route::allows.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\Admin\Lists\BookingsExport;
use Prenota\Core\Admin\Lists\BookingsPage;
use Prenota\Core\Admin\Lists\RatingsPage;
use Prenota\Core\Admin\Lists\WaitlistPage;
use Prenota\Core\Kernel;

final class ListsApi
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Strana zoznamu rezervácií pre filtre a paged.
     *
     * @return array<string,mixed>
     */
    public function bookings(Request $r): array
    {
        return $this->k->get(BookingsPage::class)->data($r->params());
    }

    /**
     * Zmení stav rezervácie z tela {status, notify}.
     *
     * @return array{done:bool}
     */
    public function status(Request $r): array
    {
        $in = $r->input();
        $this->k->get(BookingsPage::class)->setStatus(
            self::id($r),
            self::str($in['status'] ?? null),
            !empty($in['notify'])
        );
        return ['done' => true];
    }

    /**
     * CSV rezervácií alebo zákazníkov: {filename, content_type, csv}.
     *
     * @return array{filename:string,content_type:string,csv:string}
     */
    public function export(Request $r): array
    {
        return $this->k->get(BookingsExport::class)->csv($r->params());
    }

    /**
     * Čakacia listina od dňa pred týždňom.
     *
     * @return array<string,mixed>
     */
    public function waitlist(Request $r): array
    {
        return $this->k->get(WaitlistPage::class)->data();
    }

    /**
     * Zmaže záznam čakacej listiny.
     *
     * @return array{done:bool}
     */
    public function waitlistDelete(Request $r): array
    {
        $this->k->get(WaitlistPage::class)->delete(self::id($r));
        return ['done' => true];
    }

    /**
     * Hodnotenia pre filtre status, worker_id a hlášku msg.
     *
     * @return array<string,mixed>
     */
    public function ratings(Request $r): array
    {
        return $this->k->get(RatingsPage::class)->data($r->params());
    }

    /**
     * Nový stav hodnotenia z tela {status}; neznámy stav nič nezmení.
     *
     * @return array{done:bool}
     */
    public function ratingStatus(Request $r): array
    {
        $this->k->get(RatingsPage::class)->apply(self::id($r), self::str($r->input()['status'] ?? null));
        return ['done' => true];
    }

    /**
     * Zmaže hodnotenie.
     *
     * @return array{done:bool}
     */
    public function ratingDelete(Request $r): array
    {
        $this->k->get(RatingsPage::class)->apply(self::id($r), 'delete');
        return ['done' => true];
    }

    /**
     * Uloží odpoveď z tela {reply}; chýbajúca odpoveď ju zmaže.
     *
     * @return array{done:bool,msg:string}
     */
    public function ratingReply(Request $r): array
    {
        $this->k->get(RatingsPage::class)->reply(self::id($r), self::str($r->input()['reply'] ?? null));
        return ['done' => true, 'msg' => 'saved'];
    }

    /**
     * ID z cesty.
     */
    private static function id(Request $r): int
    {
        return abs((int) self::str($r->param('id')));
    }

    /**
     * Hodnota ako reťazec; pole alebo chýbajúca hodnota je prázdny reťazec.
     */
    private static function str(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }
}
