<?php
/**
 * Test jadra F3 – obrazovky administrácie sa vykreslia bez chyby databázy (SQL je v repozitároch jadra).
 * Spustenie: docker compose run --rm cli wp eval-file /dev-scripts/tests/f9-admin-pages.php
 * Potrebuje používateľa s rolou administrator.
 */
use Rezervacie\Admin\Admin;
use Rezervacie\Admin\Bookings;
use Rezervacie\Admin\Calendar;
use Rezervacie\Admin\Catalog;
use Rezervacie\Admin\Commerce;
use Rezervacie\Admin\Extras;
use Rezervacie\Admin\SettingsPage;
use Rezervacie\Admin\Stats;

require_once ABSPATH . 'wp-admin/includes/admin.php';

$fail = 0;
$ok   = function (string $name, bool $cond) use (&$fail) {
    echo ($cond ? '  OK   ' : '  FAIL ') . $name . "\n";
    if (! $cond) {
        $fail++;
    }
};

$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
if (! $admins) {
    echo "Chýba administrátor – test preskočený\n";
    return;
}
wp_set_current_user((int) $admins[0]);
\Rezervacie\Access::flush();
global $wpdb;
$wpdb->suppress_errors(true);

/**
 * Vykreslí obrazovku s parametrami $get a vráti [HTML, chyba].
 */
$render = function (callable $cb, array $get = []) use ($wpdb): array {
    $_GET     = $get;
    $_REQUEST = $get;
    $wpdb->last_error = '';
    $err = '';
    ob_start();
    try {
        $cb();
    } catch (\Throwable $e) {
        $err = get_class($e) . ': ' . $e->getMessage();
    }
    $html = (string) ob_get_clean();
    if ('' === $err && '' !== $wpdb->last_error) {
        $err = 'DB: ' . $wpdb->last_error;
    }
    if ('' === $err && false !== strpos($html, 'wpdberror')) {
        $err = 'wpdberror v HTML';
    }
    return [$html, $err];
};

$pages = [
    'Kalendár'          => [[Calendar::class, 'render'], []],
    'Všetky rezervácie' => [[Bookings::class, 'render'], []],
    'Rezervácie strana 2, filter' => [[Bookings::class, 'render'], ['paged' => '2', 'status' => 'confirmed', 's' => 'a']],
    'Čakacia listina'   => [[Bookings::class, 'render_waitlist'], []],
    'Platby'            => [[Commerce::class, 'render_payments'], []],
    'Platby: zaplatené' => [[Commerce::class, 'render_payments'], ['status' => 'paid']],
    'Hodnotenia'        => [[Extras::class, 'render_ratings'], []],
    'Hodnotenia: čakajúce' => [[Extras::class, 'render_ratings'], ['status' => 'pending', 'worker_id' => '1']],
    'Štatistiky'        => [[Stats::class, 'render'], []],
    'Štatistiky: rok'   => [[Stats::class, 'render'], ['preset' => 'year']],
    'Štatistiky: rozsah' => [[Stats::class, 'render'], ['from' => '2026-01-01', 'to' => '2027-12-31']],
    'Nastavenia'        => [[SettingsPage::class, 'render'], []],
    'Katalóg'           => [[Catalog::class, 'render_catalog'], []],
    'Kontrola katalógu' => [[Catalog::class, 'render_health'], []],
    'Nástroje'          => [[Catalog::class, 'render_tools'], []],
];
foreach (Admin::cruds() as $slug => $crud) {
    $pages["CRUD $slug"]           = [[$crud, 'render'], ['page' => $slug]];
    $pages["CRUD $slug hľadanie"] = [[$crud, 'render'], ['page' => $slug, 's' => 'a_%', 'paged' => '1']];
    $pages["CRUD $slug nový"]     = [[$crud, 'render'], ['page' => $slug, 'new' => '1']];
}

echo "Obrazovky administrácie\n";
foreach ($pages as $name => [$cb, $get]) {
    [$html, $err] = $render($cb, $get);
    // Obrazovka v JS vypíše len prázdny kontajner, ktorý môže mať menej ako 50 B.
    $host = (bool) preg_match('#^<div class="wrap[a-z -]*" id="rzv-[a-z-]+"></div>$#', $html);
    $ok($name . ('' !== $err ? " – $err" : ' (' . strlen($html) . ' B)'), '' === $err && (strlen($html) > 50 || $host));
}
$_GET = $_REQUEST = [];

echo $fail ? "\nZLYHALO: $fail\n" : "\nVšetko OK\n";
