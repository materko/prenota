<?php
/**
 * Test F4 – dáta stránky „Synchronizácia kalendárov“ (zoznam aj formuláre) cez REST bez chýb.
 * Spustenie: docker compose run --rm cli wp eval-file /dev-scripts/tests/f4-admin.php
 */
use Rezervacie\Sync\Manager;

wp_set_current_user(1);
$id    = Manager::save(0, ['name' => 'Render <test>', 'provider' => 'caldav', 'worker_id' => 1, 'active' => 0, 'config' => ['url' => 'https://example.test/dav/', 'user' => 'u', 'choices' => [['url' => 'https://example.test/dav/a/', 'name' => 'A']]]]);
$views = [
    'zoznam + odbery'   => [['/rzv/v1/admin/sync', []], 'rzv_ical=0-'],
    'formulár caldav'   => [['/rzv/v1/admin/sync/form', ['id' => '0', 'provider' => 'caldav']], 'rezervacie_sync_save'],
    'formulár ics'      => [['/rzv/v1/admin/sync/form', ['id' => '0', 'provider' => 'ics']], 'rezervacie_sync_save'],
    'úprava pripojenia' => [['/rzv/v1/admin/sync/form', ['id' => (string) $id]], 'url_choice'],
];
foreach ($views as $name => [[$route, $params], $needle]) {
    $req = new WP_REST_Request('GET', $route);
    $req->set_query_params($params);
    $res  = rest_do_request($req);
    $json = (string) wp_json_encode($res->get_data(), JSON_UNESCAPED_SLASHES);
    $good = 200 === $res->get_status() && strpos($json, $needle) !== false && strpos($json, '<test>') === false;
    echo ($good ? '  OK   ' : '  FAIL ') . $name . ' (' . strlen($json) . " B)\n";
}
Manager::remove($id);
