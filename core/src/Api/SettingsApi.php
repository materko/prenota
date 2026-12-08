<?php

/**
 * - Administrácia nastavení firmy: záložky s poliami, aktuálne hodnoty a uloženie jednej záložky.
 * - Prístup k trasám (Route::SETTINGS, vo WordPresse manage_options) kontroluje Route::allows.
 * - GET vráti {tabs, values, placeholders, notes}.
 * - tabs je zoznam {key, label, fields}, možnosti výberu v poli sú zoznam dvojíc [hodnota, text].
 * - values sú všetky nastavenia s predvolenými hodnotami (objekt kľúč => hodnota).
 * - placeholders je zoznam dvojíc [premenná, popis] pre záložku emails.
 * - notes je objekt kľúč záložky => {title, html}: title je čistý text nadpisu, html je HTML pod ním.
 * - POST prijme {tab, values} v tvare formulára a vráti {values, error}.
 * - Chyba platieb má stav 200 a správu v error.
 * - Neznáma záložka vráti chybu rzv_input so stavom 400.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\Domain\Mailer;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Settings\Saver;
use Prenota\Core\Settings\SettingsExtras;
use Prenota\Core\Settings\Tabs;

final class SettingsApi
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Záložky, hodnoty, premenné šablón a poznámky pre obrazovku Nastavenia.
     *
     * @return array{tabs:list<array<string,mixed>>,values:array<string,mixed>|object,
     *     placeholders:list<array{0:string,1:string}>,notes:array<string,mixed>|object}
     */
    public function get(Request $r): array
    {
        $placeholders = [];
        foreach ($this->k->get(Mailer::class)->placeholders() as $key => $label) {
            $placeholders[] = [(string) $key, $label];
        }
        return [
            'tabs'         => $this->k->get(Tabs::class)->forApi(),
            'values'       => self::object($this->k->config()->all()),
            'placeholders' => $placeholders,
            'notes'        => self::object($this->k->get(SettingsExtras::class)->notes()),
        ];
    }

    /**
     * Uloží jednu záložku a vráti všetky nastavenia a chybu (alebo null).
     *
     * @return array{values:array<string,mixed>|object,error:string|null}
     * @throws DomainError Pri neznámej záložke (400).
     */
    public function save(Request $r): array
    {
        $in     = $r->input();
        $tab    = is_string($in['tab'] ?? null) ? $in['tab'] : '';
        $values = is_array($in['values'] ?? null) ? $in['values'] : [];
        /** @var array<string,mixed> $values */
        $res = $this->k->get(Saver::class)->save($tab, $values);
        return ['values' => self::object($res['values']), 'error' => $res['error']];
    }

    /**
     * Prázdne pole ako objekt, aby JSON mal vždy tvar {}.
     *
     * @param array<string,mixed> $a
     * @return array<string,mixed>|object
     */
    private static function object(array $a): array|object
    {
        return [] === $a ? new \stdClass() : $a;
    }
}
