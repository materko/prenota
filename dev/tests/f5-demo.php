<?php
/**
 * Demo dáta F5: naplní BS Cenník ukážkovým cenníkom (ak je prázdny), zapne prepojenie a synchronizuje.
 * Spustenie: sh dev/wp.sh eval-file /dev-scripts/tests/f5-demo.php
 */
use Rezervacie\Cennik;
use Rezervacie\Db;
use Rezervacie\Skills;

global $wpdb;
wp_set_current_user(1);
if (! Cennik::available()) {
    echo "Listino (bs-cennik) nie je aktívny – demo dáta preskočené\n";
    return;
}
$tree = bs_cennik_get_tree();
if (! $tree['kategorie']) {
    $i = fn($n, $p, $c, $t = '') => ['nazov' => $n, 'popis' => $p, 'cena' => $c, 'trvanie' => $t];
    bs_cennik_save_tree([
        'rev'       => $tree['rev'],
        'kategorie' => [
            ['nazov' => 'Ošetrenie pleti', 'polozky' => [
                $i('Mikrokryštalická dermabrázia REVIDERM s ultrazvukom', '/regenerácia a čistenie pleti v jednom/', '110 €', 75),
                $i('Mikrokryštalická dermabrázia REVIDERM s ultrazvukom + Maska + Hydrolage collagen', '', '130 €', 90),
                $i('Relaxačné ošetrenie pleti s masážou a ultrazvukom', '', '95 €', 60),
                $i('Chemický píling REVIDERM 30% + LED terapia', '', '95 €'),
            ], 'podkategorie' => []],
            ['nazov' => 'Estetické ošetrenie', 'polozky' => [], 'podkategorie' => [
                ['nazov' => 'Redukcia tuku podbradku – lipolýza', 'polozky' => [$i('Lipolýza PB sérum enzým', 'redukcia podbradku tukových vankúšikov', '140 €', 30)]],
                ['nazov' => 'Aplikácia botulotoxínu', 'polozky' => [
                    $i('Botulotoxín', '1 lokalita /čelo, fúzy, glabela/', '110 €', 30),
                    $i('Botulotoxín', '2 lokality', '210 €', 30),
                    $i('Botulotoxín', '3 lokality', '290 €', 45),
                    $i('Botulotoxín', '1 lokalita /kútiky úst, horná pera/', '60 €'),
                ]],
            ]],
            ['nazov' => 'Laserová epilácia Exilite II', 'polozky' => [
                $i('Horná pera', '', '25 €', 15),
                $i('Podpazušie', '', '45 €', 20),
                $i('Celé nohy', '', 'od 150 €', 60),
                $i('Konzultácia a test', '', 'zdarma', 15),
            ], 'podkategorie' => []],
            ['nazov' => 'Doplnkové služby – pri ošetrení', 'polozky' => [
                $i('Ampulka podľa typu pleti', '', '12 €', 5),
                $i('Alginátová maska', '', '15 €', 15),
                $i('Farbenie obočia', '', '8 €', 10),
            ], 'podkategorie' => []],
            ['nazov' => 'Poplatky', 'polozky' => [$i('Storno poplatok', 'pri nedostavení sa na termín', '25 €')], 'podkategorie' => []],
        ],
    ], 'Demo');
    echo "Cenník naplnený.\n";
}
update_option(Cennik::OPTION, ['enabled' => 1, 'direction' => 'both', 'auto_new' => 1, 'map' => []]);
$wpdb->update(Db::t('workers'), ['skill_mode' => 'all'], ['id' => 1]);
print_r(Cennik::sync(true));
Skills::rebuild();
if (! $wpdb->get_var('SELECT COUNT(*) FROM ' . Db::t('fields') . " WHERE type = 'confirm'")) {
    $wpdb->insert(Db::t('fields'), ['label' => 'Ste tehotná alebo dojčíte?', 'type' => 'yesno', 'required' => 1, 'applies' => 'service', 'all_services' => 1, 'expect' => 'Nie', 'fail_message' => 'Počas tehotenstva a dojčenia ošetrenie nevykonávame. Zavolajte nám, poradíme vhodnú procedúru.', 'active' => 1]);
    $wpdb->insert(Db::t('fields'), ['label' => 'Potvrdzujem, že som sa oboznámila s kontraindikáciami ošetrenia', 'type' => 'confirm', 'applies' => 'service', 'all_services' => 1, 'active' => 1]);
}
echo "Hotovo.\n";
