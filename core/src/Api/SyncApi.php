<?php

/**
 * - Synchronizácia kalendárov pre admin-ui: zoznam, formulár a akcie formulárov.
 * - Akcia vráti hlášku notice [typ, text] a cieľ edit a provider namiesto presmerovania so správou.
 * - Pripojenie Google vráti adresu súhlasu redirect; návrat z Google obsluhuje vrstva (koncový bod WordPressu).
 * - Heslo CalDAV a Client Secret sa nikdy nevracajú.
 * - Prístup (nastavenia, Route::SETTINGS) kontroluje Route::allows.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\Admin\Sync\SyncActions;
use Prenota\Core\Admin\Sync\SyncPage;
use Prenota\Core\Kernel;

final class SyncApi
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Zoznam pripojení, aplikácia Google a odbery .ics.
     *
     * @return array<string,mixed>
     */
    public function list(Request $r): array
    {
        return $this->k->get(SyncPage::class)->data(null, '');
    }

    /**
     * Formulár pripojenia pre parametre id a provider (bez pripojenia a typu caldav/ics vráti zoznam).
     *
     * @return array<string,mixed>
     */
    public function form(Request $r): array
    {
        $id = abs((int) self::str($r->param('id')));
        return $this->k->get(SyncPage::class)->data($id, self::str($r->param('provider')));
    }

    /**
     * Uloží pripojenie z polí formulára.
     *
     * @return array<string,mixed>
     */
    public function save(Request $r): array
    {
        return $this->k->get(SyncActions::class)->save($r->input());
    }

    /**
     * Zmaže pripojenie.
     *
     * @return array<string,mixed>
     */
    public function delete(Request $r): array
    {
        return $this->k->get(SyncActions::class)->delete(self::id($r));
    }

    /**
     * Synchronizuje pripojenie teraz.
     *
     * @return array<string,mixed>
     */
    public function now(Request $r): array
    {
        return $this->k->get(SyncActions::class)->now(self::id($r));
    }

    /**
     * Uloží údaje aplikácie Google.
     *
     * @return array<string,mixed>
     */
    public function googleApp(Request $r): array
    {
        return $this->k->get(SyncActions::class)->googleApp($r->input());
    }

    /**
     * Adresa súhlasu Google alebo hláška o chýbajúcich údajoch aplikácie.
     *
     * @return array<string,mixed>
     */
    public function googleConnect(Request $r): array
    {
        return $this->k->get(SyncActions::class)->googleConnect();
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
