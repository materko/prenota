<?php
/**
 * Test F4 – vykreslenie stránky „Synchronizácia kalendárov“ (zoznam aj formuláre) bez chýb.
 * Spustenie: docker compose run --rm cli wp eval-file /dev-scripts/tests/f4-admin.php
 */
use Rezervacie\Sync\Manager;

wp_set_current_user(1);
require_once ABSPATH . 'wp-admin/includes/template.php';
$id    = Manager::save(0, ['name' => 'Render <test>', 'provider' => 'caldav', 'worker_id' => 1, 'active' => 0, 'config' => ['url' => 'https://example.test/dav/', 'user' => 'u', 'choices' => [['url' => 'https://example.test/dav/a/', 'name' => 'A']]]]);
$views = [
    'zoznam + odbery'   => [[], 'rzv_ical=0-'],
    'formulár caldav'   => [['edit' => '0', 'provider' => 'caldav'], 'rezervacie_sync_save'],
    'formulár ics'      => [['edit' => '0', 'provider' => 'ics'], 'rezervacie_sync_save'],
    'úprava pripojenia' => [['edit' => (string) $id], 'url_choice'],
];
foreach ($views as $name => [$get, $needle]) {
    $_GET = $get;
    ob_start();
    Rezervacie\Admin\Calendars::render();
    $html = ob_get_clean();
    $good = strpos($html, $needle) !== false && strpos($html, '<test>') === false;
    echo ($good ? '  OK   ' : '  FAIL ') . $name . ' (' . strlen($html) . " B)\n";
}
Manager::remove($id);
