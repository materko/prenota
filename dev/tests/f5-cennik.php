<?php
/**
 * Test F5 – prepojenie s BS Cenník, kontrola úplnosti, pravidlá pracovníkov, štítky, overovacie otázky, strom.
 * Spustenie: docker compose run --rm cli wp eval-file /dev-scripts/tests/f5-cennik.php
 * Vyžaduje aktívny plugin bs-cennik (pripojený v docker-compose). Test si po sebe upratuje.
 */
use Rezervacie\Addons;
use Rezervacie\Cennik;
use Rezervacie\Db;
use Rezervacie\Fields;
use Rezervacie\Health;
use Rezervacie\Skills;
use Rezervacie\Tags;
use Rezervacie\Tree;

$fails = 0;
$ok    = function ($cond, $msg) use (&$fails) {
    $fails += $cond ? 0 : 1;
    echo ($cond ? '  OK   ' : '  FAIL ') . $msg . PHP_EOL;
};
global $wpdb;

if (! Cennik::available()) {
    echo "bs-cennik nie je aktívny\n";
    return;
}
wp_set_current_user(1);
$orig_cfg  = get_option(Cennik::OPTION);
$orig_tree = bs_cennik_get_tree();

try {
    echo "Parsovanie ceny\n";
    $ok(Cennik::parse_price('110 €') === [110.0, false], '110 €');
    $ok(Cennik::parse_price('od 50 €') === [50.0, true], 'od 50 €');
    $ok(Cennik::parse_price('1 200 €') === [1200.0, false], '1 200 €');
    $ok(Cennik::parse_price('50 – 80 €') === [50.0, true], '50 – 80 €');
    $ok(Cennik::parse_price('12,50 €') === [12.5, false], '12,50 €');
    $ok(Cennik::parse_price('dohodou') === [null, false], 'dohodou');
    $ok(Cennik::format_price(50, true) === 'od 50 €' && Cennik::format_price(12.5, false) === '12,50 €', 'format_price');

    echo "Cenník s trvaním\n";
    update_option(Cennik::OPTION, ['enabled' => 0]); // Počas prípravy cenníka nech sa nesynchronizuje sám.
    $t = bs_cennik_save_tree([
        'rev'       => $orig_tree['rev'],
        'kategorie' => [
            ['id' => 0, 'nazov' => 'TEST Ošetrenie pleti', 'polozky' => [
                ['nazov' => 'Dermabrázia', 'popis' => 's ultrazvukom', 'cena' => '110 €', 'trvanie' => 60],
                ['nazov' => 'Chemický píling', 'popis' => '', 'cena' => 'od 95 €', 'trvanie' => ''],
            ], 'podkategorie' => [
                ['id' => 0, 'nazov' => 'TEST Botulotoxín', 'polozky' => [
                    ['nazov' => 'Botulotoxín', 'popis' => '1 lokalita', 'cena' => '110 €', 'trvanie' => '30'],
                    ['nazov' => 'Konzultácia', 'popis' => '', 'cena' => 'dohodou', 'trvanie' => 15],
                ]],
            ]],
            ['id' => 0, 'nazov' => 'TEST Doplnkové služby', 'polozky' => [
                ['nazov' => 'Ampulka', 'popis' => '', 'cena' => '10 €', 'trvanie' => 10],
            ], 'podkategorie' => []],
            ['id' => 0, 'nazov' => 'TEST Poplatky', 'polozky' => [
                ['nazov' => 'Storno', 'popis' => '', 'cena' => '25 €'],
            ], 'podkategorie' => []],
        ],
    ], 'Test F5');
    $ok(! is_wp_error($t), 'cenník uložený');
    $find = function ($name) {
        foreach (Cennik::items() as $it) {
            if ($it['nazov'] === $name) {
                return $it;
            }
        }
        return null;
    };
    $ok($find('Dermabrázia')['trvanie'] === 60 && $find('Chemický píling')['trvanie'] === null, 'trvanie sa uložilo (60 / null)');
    $ok($find('Ampulka')['mode'] === 'addon' && $find('Storno')['mode'] === 'skip' && $find('Botulotoxín')['mode'] === 'service', 'odhad režimu skupín (doplnky / nepreberať / služby)');

    echo "Synchronizácia\n";
    update_option(Cennik::OPTION, ['enabled' => 1, 'direction' => 'both', 'auto_new' => 1, 'map' => []]);
    $st = Cennik::sync();
    $ok(! is_wp_error($st) && $st['created'] === 4 && $st['addons'] === 1 && $st['categories'] === 2, 'sync: 4 služby, 1 doplnok, 2 kategórie – ' . wp_json_encode($st));
    $svc = fn($cid) => $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE cennik_id = %d', Db::t('services'), $cid), ARRAY_A);
    $derm = $svc($find('Dermabrázia')['id']);
    $pil  = $svc($find('Chemický píling')['id']);
    $bot  = $svc($find('Botulotoxín')['id']);
    $kon  = $svc($find('Konzultácia')['id']);
    $ok($derm['name'] === 'Dermabrázia s ultrazvukom' && (float) $derm['price'] === 110.0 && (int) $derm['duration'] === 60, 'služba: názov, cena, trvanie');
    $ok((int) $pil['duration'] === 0 && (int) $pil['price_from'] === 1 && (float) $pil['price'] === 95.0, 'píling: bez trvania, cena od 95');
    $cat  = Db::row('categories', (int) $bot['category_id']);
    $ok($cat['name'] === 'TEST Botulotoxín' && (int) $cat['parent_id'] === (int) $derm['category_id'], 'podkategória s nadradenou kategóriou');
    $ok(! $svc($find('Storno')['id']), 'poplatky sa nepreberajú');
    $addon = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE cennik_id = %d', Db::t('addons'), $find('Ampulka')['id']), ARRAY_A);
    $ok($addon && $addon['applies'] === 'service' && (int) $addon['duration'] === 10, 'doplnok z cenníka pre všetky služby');
    $ok(in_array((int) $addon['id'], Addons::for_service((int) $derm['id']), true), 'doplnok sa ponúka pri službe bez priradenia');
    $st2 = Cennik::sync();
    $ok($st2['created'] === 0 && $st2['updated'] === 0, 'druhá synchronizácia nič nemení');

    echo "Kontrola úplnosti\n";
    $codes = fn($id) => array_column(array_filter(Health::issues(true), fn($i) => $i['type'] === 'service' && $i['id'] === (int) $id), 'code');
    $ok(in_array('no_duration', $codes($pil['id']), true), 'píling: chýba trvanie');
    $ok(in_array('no_worker', $codes($derm['id']), true), 'dermabrázia: nemá pracovníka');
    $ok(in_array('no_price', $codes($kon['id']), true), 'konzultácia: cena nie je číslo');
    $pub = fn() => array_column(rest_do_request(new WP_REST_Request('GET', '/rzv/v1/catalog'))->get_data()['services'], 'id');
    $ok(! in_array((int) $pil['id'], $pub(), true), 'služba bez trvania nie je vo verejnom katalógu');

    echo "Pravidlá pracovníka\n";
    $wpdb->insert(Db::t('workers'), ['name' => 'TEST Pravidlá', 'active' => 1, 'visible' => 1, 'skill_mode' => 'allow']);
    $wid = (int) $wpdb->insert_id;
    Skills::set_rules($wid, [(int) $derm['category_id']], []);
    Skills::rebuild();
    $mine = Db::pivot('service_worker', 'worker_id', $wid, 'service_id');
    $ok(in_array((int) $derm['id'], $mine, true) && in_array((int) $bot['id'], $mine, true), 'whitelist kategórie platí aj pre podkategóriu');
    $ok(count($mine) === 4, 'whitelist: len 4 služby z testovacej kategórie (' . count($mine) . ')');
    $wpdb->update(Db::t('workers'), ['skill_mode' => 'deny'], ['id' => $wid]);
    Skills::set_rules($wid, [], [(int) $bot['id']]);
    Skills::rebuild();
    $mine = Db::pivot('service_worker', 'worker_id', $wid, 'service_id');
    $ok(! in_array((int) $bot['id'], $mine, true) && in_array((int) $derm['id'], $mine, true) && in_array(1, $mine, true), 'blacklist: všetko okrem botulotoxínu');
    $ok(in_array((int) $derm['id'], $pub(), true), 'dermabrázia je už vo verejnom katalógu');

    echo "Spätný zápis do cenníka\n";
    $r = rest_do_request((function () use ($pil) {
        $q = new WP_REST_Request('POST', '/rzv/v1/admin/quickfix');
        $q->set_header('Content-Type', 'application/json');
        $q->set_body(wp_json_encode(['type' => 'service', 'id' => (int) $pil['id'], 'field' => 'duration', 'value' => 45]));
        return $q;
    })());
    $ok($r->get_status() === 200 && $find('Chemický píling')['trvanie'] === 45, 'rýchle doplnenie trvania sa zapísalo do cenníka (45)');
    $wpdb->update(Db::t('services'), ['price' => 120, 'name' => 'Dermabrázia s ultrazvukom a maskou'], ['id' => $derm['id']]);
    Cennik::push('services', (int) $derm['id']);
    $it = $find('Dermabrázia');
    $ok($it['cena'] === '120 €' && $it['popis'] === 's ultrazvukom a maskou', 'zmena ceny a názvu v cenníku: ' . $it['cena'] . ' / ' . $it['popis']);
    $cur = bs_cennik_get_tree();
    foreach ($cur['kategorie'] as &$k) {
        foreach ($k['polozky'] as &$p) {
            if ($p['nazov'] === 'Dermabrázia') {
                $p['cena'] = '130 €';
            }
        }
    }
    unset($k, $p);
    bs_cennik_save_tree($cur, 'Test F5 – zmena ceny');
    $ok((float) $svc($it['id'])['price'] === 130.0, 'zmena ceny v cenníku sa hneď prejaví v rezerváciách (130)');

    echo "Strom\n";
    $tree = Tree::get();
    $node = array_values(array_filter($tree['categories'], fn($c) => $c['name'] === 'TEST Ošetrenie pleti'))[0] ?? null;
    $ok($node && count($node['services']) === 2 && count($node['children']) === 1 && count($node['children'][0]['services']) === 2, 'strom: 2 služby + podkategória s 2 službami');
    $node['services'][] = ['id' => 0, 'name' => 'TEST Vlastná služba', 'duration' => 20, 'price' => 15, 'active' => 1];
    foreach ($tree['categories'] as &$c) {
        if ($c['id'] === $node['id']) {
            $c = $node;
        }
    }
    unset($c);
    $saved = Tree::save($tree);
    $own   = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE name = %s', Db::t('services'), 'TEST Vlastná služba'), ARRAY_A);
    $ok(! is_wp_error($saved) && $own && ! $own['cennik_id'] && (int) $own['category_id'] === $node['id'], 'hybrid: vlastná služba v kategórii z cenníka');
    $ok(in_array((int) $own['id'], Db::pivot('service_worker', 'worker_id', $wid, 'service_id'), true), 'nová služba automaticky pridelená pracovníkovi s pravidlom');
    $ok(is_wp_error(Tree::save($tree)), 'zastarané uloženie stromu sa odmietne');

    echo "Overovacie otázky\n";
    $wpdb->insert(Db::t('fields'), ['label' => 'TEST Ste tehotná?', 'type' => 'yesno', 'required' => 1, 'applies' => 'service', 'expect' => 'Nie', 'fail_message' => 'Zavolajte nám.', 'active' => 1, 'all_services' => 1]);
    $f1 = (int) $wpdb->insert_id;
    $wpdb->insert(Db::t('fields'), ['label' => 'TEST Súhlasím s poučením', 'type' => 'confirm', 'applies' => 'all', 'active' => 1, 'all_services' => 1]);
    $f2 = (int) $wpdb->insert_id;
    $v  = Fields::validate((int) $derm['id'], [$f1 => 'Áno', $f2 => '1'], false);
    $ok(is_wp_error($v) && $v->get_error_code() === 'rzv_verify' && str_contains($v->get_error_message(), 'Zavolajte'), 'nesprávna odpoveď zastaví rezerváciu');
    $v  = Fields::validate((int) $derm['id'], [$f1 => 'Nie'], false);
    $ok(is_wp_error($v) && str_contains($v->get_error_message(), 'potvrdiť'), 'nezaškrtnuté potvrdenie zastaví rezerváciu');
    $v  = Fields::validate((int) $derm['id'], [$f1 => 'Nie', $f2 => '1'], false);
    $ok(is_array($v) && count(array_filter($v, fn($a) => in_array($a['id'], [$f1, $f2], true))) === 2, 'správne odpovede prejdú');

    echo "Štítky\n";
    $wpdb->insert(Db::t('customers'), ['first_name' => 'TEST', 'last_name' => 'Štítky', 'created_at' => Db::now()]);
    $cid = (int) $wpdb->insert_id;
    Tags::set_names($cid, ['VIP', 'TEST nový štítok']);
    $ok(array_column(Tags::for_customer($cid), 'name') == ['VIP', 'TEST nový štítok'] || count(Tags::for_customer($cid)) === 2, 'štítky priradené, chýbajúci sa založil');
} finally {
    echo "Upratovanie\n";
    foreach (['services' => "name LIKE 'TEST %%' OR cennik_id IS NOT NULL", 'addons' => 'cennik_id IS NOT NULL', 'categories' => "name LIKE 'TEST %%'", 'fields' => "label LIKE 'TEST %%'", 'workers' => "name LIKE 'TEST %%'", 'tags' => "name LIKE 'TEST %%'", 'customers' => "first_name = 'TEST'"] as $tb => $w) {
        $ids = $wpdb->get_col('SELECT id FROM ' . Db::t($tb) . " WHERE $w");
        foreach ($ids as $id) {
            $wpdb->delete(Db::t($tb), ['id' => $id]);
            if ($tb === 'services') {
                foreach (['service_worker', 'service_addon', 'service_field', 'service_resource'] as $pt) {
                    $wpdb->delete(Db::t($pt), ['service_id' => $id]);
                }
            }
            if ($tb === 'workers') {
                $wpdb->delete(Db::t('worker_rules'), ['worker_id' => $id]);
                $wpdb->delete(Db::t('service_worker'), ['worker_id' => $id]);
            }
            if ($tb === 'customers') {
                $wpdb->delete(Db::t('customer_tag'), ['customer_id' => $id]);
            }
        }
    }
    false === $orig_cfg ? delete_option(Cennik::OPTION) : update_option(Cennik::OPTION, $orig_cfg);
    bs_cennik_replace_all($orig_tree);
}
echo $fails ? "ZLYHALO: $fails\n" : "VŠETKO OK\n";
