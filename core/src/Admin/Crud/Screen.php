<?php

/**
 * - Definícia jednej obrazovky CRUD administrácie: tabuľka, stĺpce zoznamu, polia formulára a obsluhy.
 * - Predvolené hodnoty sú rovnaké ako v starom Crud pluginu: radenie id DESC, 50 riadkov na stranu, pridávanie zapnuté.
 * - Stĺpec je kľúč => text alebo kľúč => [text, bunka].
 * - Bunka je funkcia riadok => HTML s escapovanými časťami.
 * - Stĺpec bez funkcie vypíše escapovanú hodnotu stĺpca riadku.
 * - Pole je pole kľúčov: key, label, type, options (pole alebo funkcia), pivot [tabuľka, kľúč, druhý kľúč].
 * - Pole má ďalej kľúče default, help (HTML), required, nullable, readonly, rows, step, min, suffix, cb_label a html.
 * - beforeSave dostane očistené údaje, ID a surový vstup a vráti údaje na uloženie alebo vyhodí DomainError.
 * - afterSave dostane ID, údaje a vstup, afterDelete dostane ID.
 * - rowActions vráti akcie riadku ako dáta {label, op?, confirm?, href?, target?}.
 * - actions je mapa op => funkcia ID záznamu, ktorú spustí trasa POST /admin/crud/{slug}/action.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Crud;

final class Screen
{
    /**
     * @param array<string,string|array{0:string,1?:\Closure(array<string,mixed>):string}> $columns
     *        Stĺpce zoznamu v poradí.
     * @param list<array<string,mixed>> $fields Polia formulára v poradí.
     * @param list<string> $search Stĺpce prehľadávané hľadaným textom (prázdne = bez hľadania).
     * @param (\Closure():string)|null $headerHtml HTML za nadpisom zoznamu.
     * @param (\Closure(array<string,mixed>,int,array<string,mixed>):array<string,mixed>)|null $beforeSave
     * @param (\Closure(int,array<string,mixed>,array<string,mixed>):void)|null $afterSave
     * @param (\Closure(int):void)|null $afterDelete
     * @param (\Closure(array<string,mixed>):list<array<string,string>>)|null $rowActions
     * @param (\Closure(array<string,mixed>):string)|null $formAfter HTML pod polami formulára.
     * @param array<string,\Closure(int):void> $actions Akcie nad záznamom podľa op.
     */
    public function __construct(
        public string $slug,
        public string $table,
        public string $title,
        public string $singular,
        public array $columns,
        public array $fields,
        public string $order = 'id DESC',
        public string $where = '1=1',
        public array $search = [],
        public int $perPage = 50,
        public bool $canAdd = true,
        public string $intro = '',
        public ?\Closure $headerHtml = null,
        public ?\Closure $beforeSave = null,
        public ?\Closure $afterSave = null,
        public ?\Closure $afterDelete = null,
        public ?\Closure $rowActions = null,
        public ?\Closure $formAfter = null,
        public array $actions = []
    ) {
    }
}
