<?php

/**
 * - Vývojový hostiteľ admin-ui bez WordPressu: jadro, SQLite a REST API rzv/v1 pod /api/rzv/v1.
 * - Spustenie z koreňa repozitára: php -S 0.0.0.0:8090 dev/standalone/router.php (PHP 8.0+, pdo_sqlite).
 * - Databáza je v dev/_standalone/prenota.sqlite; pri prvom spustení vznikne s ukážkovými dátami.
 * - Prihlásenie nie je; každá požiadavka beží ako správca. Pracovníka vyberie parameter ?worker=ID na stránke.
 * - Stránky: / je kalendár, /catalog sú služby a kategórie, /settings sú nastavenia, /crud/<slug> sú zoznamy CRUD, /payments sú platby a /stats štatistiky.
 * - Zoznamy F8g: /bookings sú rezervácie, /waitlist čakacia listina, /ratings hodnotenia, /health kontrola a /sync synchronizácia kalendárov.
 * - Rýchla oprava v kontrole (/admin/quickfix) a návrat z Google sú trasy WordPressu, tu nefungujú.
 * - Štýly administrácie pluginu (rezervacie/assets/admin.css) sú na /assets/admin.css, ako ich WordPress načíta na stránkach pluginu.
 * - Základné štýly hostiteľa sú v admin-ui/host.css (rovnaké používa Grav).
 * - Jazyk vyberie parameter ?locale=sk_SK alebo cs_CZ (ostane v cookie); texty skriptov dodá admin-ui/i18n.js s JSON z rezervacie/languages.
 * - Predvolené nastavenia sú v dev/standalone/settings.json, uložené zmeny v dev/_standalone/settings.json. E-maily sa nezasielajú.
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
use Prenota\Core\Port\Config;
use Prenota\Core\Port\HttpClient;
use Prenota\Core\Port\MailTransport;
use Prenota\Core\Storage\FileLock;
use Prenota\Core\Storage\Migrator;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Support\ArrayCache;
use Prenota\Core\Support\ArrayOptions;
use Prenota\Core\Support\ListenerEvents;
use Prenota\Core\Support\ListScheduler;
use Prenota\Core\Support\L10nTranslator;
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

// Súbory admin-ui (JS a CSS) a štýly pluginu.
if (str_starts_with($path, '/admin-ui/') || '/assets/admin.css' === $path) {
    $file = '/assets/admin.css' === $path ? $root . '/rezervacie/assets/admin.css' : $root . $path;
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

/** Nastavenia: predvolené zo settings.json, uložené zmeny v dev/_standalone/settings.json. */
final class FileConfig implements Config
{
    /** @var array<string,mixed> */
    private array $values;

    public function __construct(string $defaults, private string $file)
    {
        $base         = json_decode((string) file_get_contents($defaults), true);
        $saved        = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $this->values = array_merge(is_array($base) ? $base : [], is_array($saved) ? $saved : []);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function all(): array
    {
        return $this->values;
    }

    /**
     * @param array<string,mixed> $all Všetky nastavenia.
     */
    public function save(array $all): void
    {
        $this->values = $all;
        file_put_contents($this->file, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}

$data   = $root . '/dev/_standalone';
$fresh  = !is_file($data . '/prenota.sqlite');
if (!is_dir($data)) {
    mkdir($data, 0777, true);
}
$clock  = new SystemClock(new \DateTimeZone('Europe/Bratislava'));
$worker = (int) ($_GET['worker'] ?? $_COOKIE['f8_worker'] ?? 0);
$locale = (string) preg_replace('/[^A-Za-z_]/', '', (string) ($_GET['locale'] ?? $_COOKIE['f8_locale'] ?? 'en_US'));
$t      = new L10nTranslator($root . '/rezervacie/languages', $locale);
$actor  = new StaticActor($worker > 0 ? Actor::worker($worker) : Actor::manager(1));
$kernel = new Kernel(
    $clock,
    new FileConfig(__DIR__ . '/settings.json', $data . '/settings.json'),
    $t,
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

// Stránky administrácie z admin-ui: kalendár (/), služby a kategórie (/catalog), nastavenia (/settings), CRUD (/crud/<slug>), platby (/payments) a štatistiky (/stats).
$crud = preg_match('#^/crud/(rzv-[a-z0-9-]+)$#', $path, $m) ? $m[1] : '';
$lists = ['/bookings' => 'rzv-bookings', '/waitlist' => 'rzv-waitlist', '/ratings' => 'rzv-ratings', '/health' => 'rzv-health', '/sync' => 'rzv-sync'];
if ('' === $crud && !isset($lists[$path]) && !in_array($path, ['/', '/catalog', '/settings', '/payments', '/stats'], true)) {
    http_response_code(404);
    return true;
}
setcookie('f8_worker', (string) $worker);
setcookie('f8_locale', $t->locale());
// Pred prvý skript admin-ui náhrada wp.i18n, pred každý skript jeho preklady (JED JSON ako vo WordPresse).
ob_start(static function (string $html) use ($root, $t): string {
    $first = true;
    return (string) preg_replace_callback('#<script src="/admin-ui/(\w+)\.js\?ver=\d+"></script>#', static function (array $m) use (&$first, $root, $t): string {
        $file = $root . '/rezervacie/languages/rezervacie-' . $t->locale() . '-' . md5('admin-ui/' . $m[1] . '.js') . '.json';
        $json = is_file($file) ? (string) file_get_contents($file) : '';
        $out  = $first ? '<script src="/admin-ui/i18n.js"></script>' : '';
        $first = false;
        if ('' !== $json) {
            $out .= '<script>( function( domain, translations ) { var localeData = translations.locale_data[ domain ] || translations.locale_data.messages; localeData[""].domain = domain; wp.i18n.setLocaleData( localeData, domain ); } )( "rezervacie", ' . $json . ' );</script>';
        }
        return $out . $m[0];
    }, $html);
});
$ver     = (string) max(array_map('filemtime', glob($root . '/admin-ui/*.{js,css}', GLOB_BRACE) ?: [__FILE__]));
$catalog = '/catalog' === $path;
$screen  = '/settings' === $path ? 'settings' : ($catalog ? 'catalog' : ('' !== $crud ? 'crud' : ('/payments' === $path ? 'payments' : ('/stats' === $path ? 'stats' : 'calendar'))));
$screen  = isset($lists[$path]) ? ('/sync' === $path ? 'sync' : 'lists') : $screen;
$workers = $kernel->repo(Prenota\Core\Storage\Repository\Tables::class)->all('workers');
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Prenota – admin-ui (dev)</title>
<link rel="stylesheet" href="/admin-ui/host.css?ver=<?= $ver ?>">
<?php if (in_array($screen, ['crud', 'payments', 'stats', 'lists', 'sync'], true)) : ?>
<link rel="stylesheet" href="/admin-ui/calendar.css?ver=<?= $ver ?>">
<link rel="stylesheet" href="/assets/admin.css?ver=<?= $ver ?>">
<?php else : ?>
<link rel="stylesheet" href="/admin-ui/<?= $screen ?>.css?ver=<?= $ver ?>">
<?php endif; ?>
</head>
<body>
<p class="rzv-dev-note">Dev host without WordPress · <a href="/">Calendar</a> · <a href="/catalog">Services and categories</a> · <a href="/settings">Settings</a> ·
  <a href="/crud/rzv-services">Services</a> · <a href="/crud/rzv-categories">Categories</a> · <a href="/crud/rzv-workers">Staff</a> · <a href="/crud/rzv-addons">Add-ons</a> · <a href="/crud/rzv-resources">Rooms and items</a> · <a href="/crud/rzv-fields">Form questions</a> · <a href="/crud/rzv-blocked">Blocked times</a> · <a href="/crud/rzv-customers">Customers</a> · <a href="/crud/rzv-tags">Customer tags</a> · <a href="/crud/rzv-rentals">Rentals</a> ·
  <a href="/crud/rzv-coupons">Discount codes</a> · <a href="/crud/rzv-voucher-types">Voucher offer</a> · <a href="/crud/rzv-vouchers">Sold vouchers</a> · <a href="/payments">Payments</a> · <a href="/stats">Statistics</a> ·
  <a href="/bookings">All bookings</a> · <a href="/waitlist">Waitlist</a> · <a href="/ratings">Ratings</a> · <a href="/health">Check</a> · <a href="/sync">Calendar sync</a> ·
  <a href="?locale=en_US">en</a> · <a href="?locale=sk_SK">sk</a> · <a href="?locale=cs_CZ">cs</a> ·
  <?= $worker > 0 ? 'staff member #' . $worker : 'manager' ?> · <a href="?worker=0">manager</a><?php foreach ($workers as $w) : ?> · <a href="?worker=<?= (int) $w['id'] ?>"><?= htmlspecialchars((string) $w['name']) ?></a><?php endforeach; ?></p>
<?php if ('crud' === $screen) : ?>
<?php $host = ['api' => '/api/rzv/v1', 'headers' => new \stdClass(), 'slug' => $crud, 'page' => '/crud/' . $crud]; ?>
<div class="wrap rzv-admin" id="rzv-crud" data-slug="<?= htmlspecialchars($crud) ?>"><p>Loading…</p></div>
<script>window.rzvCrudHost = <?= json_encode($host, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;</script>
<script src="/admin-ui/crud.js?ver=<?= $ver ?>"></script>
<?php elseif ('payments' === $screen) : ?>
<?php $host = ['api' => '/api/rzv/v1', 'headers' => new \stdClass(), 'page' => '/payments']; ?>
<div class="wrap rzv-admin" id="rzv-payments"><h1>Payments</h1><p>Loading…</p></div>
<script>window.rzvPaymentsHost = <?= json_encode($host, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;</script>
<script src="/admin-ui/payments.js?ver=<?= $ver ?>"></script>
<?php elseif ('lists' === $screen || 'sync' === $screen) : ?>
<?php $host = ['api' => '/api/rzv/v1', 'headers' => new \stdClass(), 'page' => $path, 'screen' => $lists[$path]]; ?>
<div class="<?= 'sync' === $screen ? 'wrap' : 'wrap rzv-admin' ?>" id="<?= $lists[$path] ?>"></div>
<?php if ('rzv-bookings' === $lists[$path]) : ?>
<?php $rzv = ['api' => '/api/rzv/v1', 'headers' => new \stdClass()] + $kernel->get(Prenota\Core\Api\AdminApi::class)->bootstrap(new Request('GET', '/admin/bootstrap')); ?>
<script>window.RZV = <?= json_encode($rzv, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;</script>
<script src="/admin-ui/calendar.js?ver=<?= $ver ?>"></script>
<?php endif; ?>
<script>window.<?= 'sync' === $screen ? 'rzvSyncHost' : 'rzvListsHost' ?> = <?= json_encode($host, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;</script>
<script src="/admin-ui/<?= $screen ?>.js?ver=<?= $ver ?>"></script>
<?php elseif ('stats' === $screen) : ?>
<?php $host = ['api' => '/api/rzv/v1', 'headers' => new \stdClass(), 'page' => '/stats']; ?>
<div class="wrap rzv-admin rzv-stats" id="rzv-stats"><h1>Statistics</h1><p>Loading…</p></div>
<script>window.rzvStatsHost = <?= json_encode($host, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;</script>
<script src="/admin-ui/stats.js?ver=<?= $ver ?>"></script>
<?php elseif ('settings' === $screen) : ?>
<?php $host = ['api' => '/api/rzv/v1', 'headers' => new \stdClass()]; ?>
<div class="wrap rzv-admin" id="rzv-settings"><h1>Booking settings</h1><p>Loading…</p></div>
<script>window.rzvSettingsHost = <?= json_encode($host, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;</script>
<script src="/admin-ui/settings.js?ver=<?= $ver ?>"></script>
<?php elseif ($catalog) : ?>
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
