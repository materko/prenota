<?php

/**
 * - Vývojový hostiteľ admin-ui bez WordPressu: jadro, SQLite a REST API rzv/v1 pod /api/rzv/v1.
 * - Spustenie z koreňa repozitára: php -S 0.0.0.0:8090 dev/standalone/router.php (PHP 8.0+, pdo_sqlite).
 * - Databáza je v dev/_standalone/prenota.sqlite; pri prvom spustení vznikne s ukážkovými dátami.
 * - Prihlásenie nie je; každá požiadavka beží ako správca. Pracovníka vyberie parameter ?worker=ID na stránke.
 * - Stránky: / je kalendár, /catalog sú služby a kategórie.
 * - Nastavenia sú v dev/standalone/settings.json (predvolené hodnoty pluginu). E-maily sa nezasielajú.
 */

declare(strict_types=1);

use Prenota\Core\Api\Request;
use Prenota\Core\Api\Response;
use Prenota\Core\Api\Router;
use Prenota\Core\Auth\Actor;
use Prenota\Core\DomainError;
use Prenota\Core\Http\HttpError;
use Prenota\Core\Http\HttpResponse;
use Prenota\Core\Kernel;
use Prenota\Core\Port\HttpClient;
use Prenota\Core\Port\MailTransport;
use Prenota\Core\Storage\FileLock;
use Prenota\Core\Storage\Migrator;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Support\ArrayCache;
use Prenota\Core\Support\ArrayConfig;
use Prenota\Core\Support\ArrayOptions;
use Prenota\Core\Support\ListenerEvents;
use Prenota\Core\Support\ListScheduler;
use Prenota\Core\Support\NullTranslator;
use Prenota\Core\Support\PlainFormatter;
use Prenota\Core\Support\StaticActor;
use Prenota\Core\Support\StaticUrls;
use Prenota\Core\Support\SystemClock;

$root = dirname(__DIR__, 2);
spl_autoload_register(function (string $class) use ($root): void {
    if (str_starts_with($class, 'Prenota\\Core\\')) {
        $file = $root . '/core/src/' . str_replace('\\', '/', substr($class, 13)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
require $root . '/core/src/functions.php';

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// Súbory admin-ui (JS a CSS) a základné štýly hostiteľa.
if (str_starts_with($path, '/admin-ui/') || '/host.css' === $path) {
    $file = '/host.css' === $path ? __DIR__ . '/host.css' : $root . $path;
    if (!is_file($file) || str_contains($path, '..')) {
        http_response_code(404);
        return true;
    }
    header('Content-Type: ' . (str_ends_with($file, '.css') ? 'text/css' : 'application/javascript') . '; charset=utf-8');
    readfile($file);
    return true;
}

/** Pošta sa nezasiela, len zapíše do logu servera. */
final class LogMail implements MailTransport
{
    public function send(string|array $to, string $subject, string $body, array $headers = [], array $attachments = []): bool
    {
        error_log('mail: ' . implode(', ', (array) $to) . ' – ' . $subject);
        return true;
    }
}

/** Sieť nie je k dispozícii (Stripe, kalendáre Google a CalDAV). */
final class NoHttp implements HttpClient
{
    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        throw new HttpError('Network is disabled in the dev host.');
    }
}

$data   = $root . '/dev/_standalone';
$fresh  = !is_file($data . '/prenota.sqlite');
if (!is_dir($data)) {
    mkdir($data, 0777, true);
}
$clock  = new SystemClock(new \DateTimeZone('Europe/Bratislava'));
$worker = (int) ($_GET['worker'] ?? $_COOKIE['f8_worker'] ?? 0);
$actor  = new StaticActor($worker > 0 ? Actor::worker($worker) : Actor::manager(1));
$config = json_decode((string) file_get_contents(__DIR__ . '/settings.json'), true);
$kernel = new Kernel(
    $clock,
    new ArrayConfig(is_array($config) ? $config : []),
    new NullTranslator('en_US'),
    new LogMail(),
    new NoHttp(),
    new ListenerEvents(),
    new StaticUrls('http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost:8090')),
    $actor,
    new ArrayCache($clock),
    PdoConnection::sqlite($data . '/prenota.sqlite'),
    new FileLock($data),
    new PlainFormatter($clock),
    new ArrayOptions(),
    new ListScheduler(),
    'dev-standalone'
);
Kernel::boot($kernel);
if ($fresh) {
    $kernel->get(Migrator::class)->run();
    require __DIR__ . '/seed.php';
    prenota_dev_seed($kernel);
}

// REST API jadra.
if (str_starts_with($path, '/api/rzv/v1/')) {
    $route  = substr($path, strlen('/api/rzv/v1'));
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $body   = (string) file_get_contents('php://input');
    $json   = json_decode($body, true);
    $router = $kernel->get(Router::class);
    $found  = $router->find($method, $route);
    header('Content-Type: application/json; charset=utf-8');
    if (null === $found) {
        http_response_code(404);
        echo json_encode(['code' => 'rest_no_route', 'message' => 'No route.', 'data' => ['status' => 404]]);
        return true;
    }
    [$r, $args] = $found;
    if (!$r->allows($actor->current())) {
        http_response_code(403);
        echo json_encode(['code' => 'rest_forbidden', 'message' => 'Forbidden.', 'data' => ['status' => 403]]);
        return true;
    }
    $params = array_merge($_GET, $_POST, $args);
    $req    = new Request($method, $route, $params, is_array($json) ? $json : null, [], $body, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    try {
        $res = $router->handle($r, $req);
    } catch (DomainError $e) {
        http_response_code($e->status() ?? 400);
        $err = ['status' => $e->status() ?? 400] + $e->data();
        echo json_encode(['code' => $e->errorCode(), 'message' => $e->getMessage(), 'data' => $err], JSON_UNESCAPED_UNICODE);
        return true;
    }
    http_response_code($res->status());
    foreach ($res->headers() as $name => $value) {
        header($name . ': ' . $value);
    }
    echo $res->isPage() ? $res->body() : json_encode($res->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return true;
}

// Stránky administrácie z admin-ui: kalendár (/) a služby a kategórie (/catalog).
if ('/' !== $path && '/catalog' !== $path) {
    http_response_code(404);
    return true;
}
setcookie('f8_worker', (string) $worker);
$ver     = (string) max(filemtime($root . '/admin-ui/calendar.js'), filemtime($root . '/admin-ui/catalog.js'));
$catalog = '/catalog' === $path;
$workers = $kernel->repo(Prenota\Core\Storage\Repository\Tables::class)->all('workers');
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Prenota – admin-ui (dev)</title>
<link rel="stylesheet" href="/host.css?ver=<?= $ver ?>">
<link rel="stylesheet" href="/admin-ui/<?= $catalog ? 'catalog' : 'calendar' ?>.css?ver=<?= $ver ?>">
</head>
<body>
<p class="rzv-dev-note">Dev host without WordPress · <a href="/">Calendar</a> · <a href="/catalog">Services and categories</a> ·
  <?= $worker > 0 ? 'staff member #' . $worker : 'manager' ?> · <a href="?worker=0">manager</a><?php foreach ($workers as $w) : ?> · <a href="?worker=<?= (int) $w['id'] ?>"><?= htmlspecialchars((string) $w['name']) ?></a><?php endforeach; ?></p>
<?php if ($catalog) : ?>
<?php
    $tree = $kernel->get(Prenota\Core\Catalog\Tree::class)->get();
    $host = ['api' => '/api/rzv/v1', 'headers' => new \stdClass(), 'links' => new \stdClass()];
?>
<div class="wrap rzc-wrap"><div id="rzc-app"><p>Loading services…</p></div></div>
<script>window.rzvCatalog = <?= json_encode($tree, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
window.rzvCatalogHost = <?= json_encode($host, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;</script>
<script src="/admin-ui/catalog.js?ver=<?= $ver ?>"></script>
<?php else : ?>
<?php
    $boot = $kernel->get(Prenota\Core\Api\AdminApi::class)->bootstrap(new Request('GET', '/admin/bootstrap'));
    $rzv  = ['api' => '/api/rzv/v1', 'headers' => new \stdClass()] + $boot;
?>
<div class="rzv-admin">
  <h1>Calendar <a href="#" class="button" data-rzv-new>New booking</a></h1>
  <div id="rzv-calendar" class="rzv-cal-app"></div>
</div>
<script>window.RZV = <?= json_encode($rzv, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;</script>
<script src="/admin-ui/calendar.js?ver=<?= $ver ?>"></script>
<?php endif; ?>
</body>
</html>
<?php
return true;
