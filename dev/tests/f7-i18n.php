<?php
/**
 * Test F7 – jazyky: preklady sk/cs/en, jazyk zákazníka v REST a v e-mailoch, neukladanie predvolených textov.
 * Spustenie: docker compose run --rm cli wp eval-file /dev-scripts/tests/f7-i18n.php
 * Potrebuje zostavené preklady (sh dev/i18n/build.sh) a aspoň jednu rezerváciu s e-mailom.
 */
use Rezervacie\Booking;
use Rezervacie\Customers;
use Rezervacie\Frontend;
use Rezervacie\I18n;
use Rezervacie\Mailer;
use Rezervacie\Settings;

global $wpdb;
$fail = 0;
$ok   = function (string $name, bool $cond) use (&$fail) {
    echo ($cond ? '  OK   ' : '  FAIL ') . $name . "\n";
    if (! $cond) {
        $fail++;
    }
};
$en = 'Booking confirmed – {sluzba} {datum} {cas}';

echo "Preklady\n";
$ok('jazyky pluginu obsahujú sk_SK a cs_CZ', ! array_diff(['sk_SK', 'cs_CZ'], I18n::locales()));
$ok('sanitize: cs → cs_CZ', 'cs_CZ' === I18n::sanitize('cs'));
$ok('sanitize: neznámy jazyk → prázdny', '' === I18n::sanitize('xx_YY'));
$ok('sanitize: en_US je vždy platný', 'en_US' === I18n::sanitize('en_US'));
$sk = I18n::with('sk_SK', fn() => __($en, 'rezervacie'));
$cs = I18n::with('cs_CZ', fn() => __($en, 'rezervacie'));
$us = I18n::with('en_US', fn() => __($en, 'rezervacie'));
$ok("sk: $sk", false !== mb_strpos($sk, 'potvrden'));
$ok("cs: $cs", false !== mb_strpos($cs, 'potvrzen'));
$ok("en: $us", $en === $us);
$before = I18n::current();
I18n::with('cs_CZ', fn() => null);
$ok('with() vráti pôvodný jazyk', I18n::current() === $before);
$p = I18n::with('cs_CZ', fn() => sprintf(_n('%d item', '%d items', 5, 'rezervacie'), 5));
$ok("cs množné číslo 5: $p", '5 položek' === $p);
$p = I18n::with('sk_SK', fn() => sprintf(_n('%d item', '%d items', 3, 'rezervacie'), 3));
$ok("sk množné číslo 3: $p", false !== mb_strpos($p, '3 polož'));

echo "Nastavenia\n";
$orig = get_option(Settings::OPTION);
$ok('šablóna v cs podľa jazyka', I18n::with('cs_CZ', fn() => Settings::get('tpl_confirmed_subject')) === $cs);
$ok('šablóna v en podľa jazyka', I18n::with('en_US', fn() => Settings::get('tpl_confirmed_subject')) === $en);
Settings::set('tpl_confirmed_subject', $sk);
$ok('slovenský predvolený text sa neuloží', ! array_key_exists('tpl_confirmed_subject', get_option(Settings::OPTION)));
Settings::set('tpl_confirmed_subject', $cs . "\r\n");
$ok('český predvolený text sa neuloží', ! array_key_exists('tpl_confirmed_subject', get_option(Settings::OPTION)));
Settings::set('tpl_confirmed_subject', 'Vlastný predmet {sluzba}');
$ok('vlastný text sa uloží', 'Vlastný predmet {sluzba}' === (get_option(Settings::OPTION)['tpl_confirmed_subject'] ?? ''));
$ok('vlastný text sa neprekladá', 'Vlastný predmet {sluzba}' === I18n::with('cs_CZ', fn() => Settings::get('tpl_confirmed_subject')));
update_option(Settings::OPTION, $orig, false);
Settings::flush();

echo "Formulár a REST\n";
// Texty formulára zostaví od F9a jadro (Page\Widget::i18n), Frontend ho len volá.
$fi = fn() => Rezervacie\Bridge\Wp::kernel()->get(Prenota\Core\Page\Widget::class)->i18n();
$t  = I18n::with('cs_CZ', $fi);
$t2 = I18n::with('en_US', $fi);
$ok('texty formulára v cs sa líšia od en', $t !== $t2 && count($t) === count($t2));
$call = function (string $lang) {
    $r = new WP_REST_Request('GET', '/rzv/v1/manage/neexistuje0');
    $r->set_query_params(['lang' => $lang]);
    $res  = rest_do_request($r);
    $data = $res->get_data();
    return (string) ($data['message'] ?? '');
};
$m_cs = $call('cs_CZ');
I18n::apply('en_US');
$m_en = $call('en_US');
$ok("REST chyba v cs: $m_cs", '' !== $m_cs && $m_cs !== $m_en);
I18n::apply($before);

echo "Zákazník a e-mail\n";
$cid = Customers::upsert(['first_name' => 'Test', 'last_name' => 'Jazyk', 'email' => 'f7-i18n@example.test', 'phone' => '']);
$wpdb->update(Rezervacie\Db::t('customers'), ['locale' => null], ['id' => $cid]);
I18n::apply('cs_CZ');
Customers::upsert(['id' => $cid, 'first_name' => 'Test', 'last_name' => 'Jazyk', 'email' => 'f7-i18n@example.test', 'phone' => '']);
I18n::apply($before);
$loc = $wpdb->get_var($wpdb->prepare('SELECT locale FROM %i WHERE id = %d', Rezervacie\Db::t('customers'), $cid));
$ok("verejný zápis uloží jazyk zákazníka ($loc)", 'cs_CZ' === $loc);
$wpdb->delete(Rezervacie\Db::t('customers'), ['id' => $cid]);

$bid = (int) $wpdb->get_var("SELECT b.id FROM {$wpdb->prefix}rzv_bookings b JOIN {$wpdb->prefix}rzv_customers c ON c.id = b.customer_id WHERE c.email <> '' ORDER BY b.id DESC LIMIT 1");
$b   = $bid ? Booking::get($bid) : null;
$ok('rezervácia na test e-mailu existuje', (bool) $b);
if ($b) {
    $sent = [];
    $grab = function ($ret, $atts) use (&$sent) {
        $sent[] = $atts;
        return true;
    };
    add_filter('pre_wp_mail', $grab, 10, 2);
    foreach (['cs_CZ' => 'potvrzen', 'sk_SK' => 'potvrden', 'en_US' => 'Booking confirmed'] as $l => $needle) {
        $sent      = [];
        $b['locale'] = $l;
        Mailer::booking($b, 'confirmed');
        $subj = (string) ($sent[0]['subject'] ?? '');
        $ok("e-mail zákazníkovi v $l: $subj", false !== mb_strpos($subj, $needle));
    }
    remove_filter('pre_wp_mail', $grab, 10);
    $ok('po e-maile ostal jazyk', I18n::current() === $before);
}

echo "Skripty\n";
foreach (['assets/admin.js', 'admin-ui/catalog.js', 'admin-ui/settings.js', 'admin-ui/crud.js', 'admin-ui/payments.js', 'admin-ui/stats.js'] as $js) {
    foreach (['sk_SK', 'cs_CZ'] as $l) {
        $f = REZERVACIE_DIR . 'languages/rezervacie-' . $l . '-' . md5($js) . '.json';
        $ok("preklad $js $l", is_readable($f));
    }
}

echo $fail ? "\nZLYHALO: $fail\n" : "\nVšetko OK\n";
