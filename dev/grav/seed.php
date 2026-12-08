<?php

/**
 * - Ukážkové dáta pre Prenota v testovacom Grave (dev/standalone/seed.php).
 * - Dáta sú pracovníci, služby, doplnok, zákazníci a rezervácie.
 * - Beží v kontajneri Gravu cez PHP CLI: php seed.php <plugin> <údaje> <standalone-seed.php>.
 * - Zostaví malé jadro nad tou istou databázou SQLite a options.json ako plugin; schému založí Migrator, ak chýba.
 * - Dáta pridá len do prázdnej databázy (bez pracovníkov), inak len vypíše počty.
 */

declare(strict_types=1);

use Prenota\Core\Auth\Actor;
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
use Prenota\Core\Support\FileOptions;
use Prenota\Core\Support\ListenerEvents;
use Prenota\Core\Support\ListScheduler;
use Prenota\Core\Support\NullTranslator;
use Prenota\Core\Support\PlainFormatter;
use Prenota\Core\Support\StaticActor;
use Prenota\Core\Support\StaticUrls;
use Prenota\Core\Support\SystemClock;

$plugin = $argv[1] ?? '/config/www/user/plugins/prenota';
$data   = $argv[2] ?? '/config/www/user/data/prenota';
$seed   = $argv[3] ?? __DIR__ . '/standalone-seed.php';

spl_autoload_register(static function (string $class) use ($plugin): void {
    if (str_starts_with($class, 'Prenota\\Core\\')) {
        $file = $plugin . '/core/' . str_replace('\\', '/', substr($class, 13)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
require $plugin . '/core/functions.php';
require $seed;

if (!is_dir($data)) {
    mkdir($data, 0775, true);
}
$none = new class implements MailTransport, HttpClient {
    public function send(
        string|array $to,
        string $subject,
        string $body,
        array $headers = [],
        array $attachments = []
    ): bool {
        return true;
    }

    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        throw new HttpError('Network is disabled in the seed script.');
    }
};
$clock  = new SystemClock(new DateTimeZone('Europe/Bratislava'));
$kernel = new Kernel(
    $clock,
    new ArrayConfig([]),
    new NullTranslator('en_US'),
    $none,
    $none,
    new ListenerEvents(),
    new StaticUrls('http://localhost'),
    new StaticActor(Actor::manager(1)),
    new ArrayCache($clock),
    PdoConnection::sqlite($data . '/prenota.sqlite'),
    new FileLock($data),
    new PlainFormatter($clock),
    new FileOptions($data . '/options.json'),
    new ListScheduler(),
    'seed'
);
$kernel->get(Migrator::class)->run();
$db = $kernel->db();
if (0 === (int) $db->value('SELECT COUNT(*) FROM ' . $db->table('workers'))) {
    prenota_dev_seed($kernel);
    echo "seeded\n";
}
foreach (['workers', 'services', 'customers', 'bookings'] as $t) {
    echo $t, ': ', $db->value('SELECT COUNT(*) FROM ' . $db->table($t)), "\n";
}
