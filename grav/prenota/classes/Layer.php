<?php

/**
 * - Zostaví jadro Prenota pre Grav raz za požiadavku s implementáciami portov pre Grav.
 * - Údaje sú v user/data/prenota/: prenota.sqlite, settings.json, options.json, secret.key a súbory zámkov.
 * - Pri prvom spustení a po zmene verzie schémy zavolá Migrator::run() pod zámkom.
 * - Kľúč aplikácie (Secrets) vznikne pri prvom spustení v secret.key, ak ho nedá nastavenie secret.
 * - Jazyk textov: nastavenie locale, inak jazyk stránky Grav, inak predvolený jazyk Grav, inak en_US.
 * - Časové pásmo: system.timezone, inak pásmo PHP.
 * - Mená v zoznamoch triedi SQLite podľa jazyka webu (siteLocale, Storage\Collation), ako MySQL s utf8mb4.
 * - Účty Grav dodajú jadru používateľov pre formulár pracovníka (GravRecordExtras) a návrat z Google (GravSyncExtras).
 * - token() je token relácie pre prihlásený účet (administrácia a formulár), sessionId() ID relácie Grav.
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Prenota\Core\Admin\Records\RecordExtras;
use Prenota\Core\Admin\Sync\SyncExtras;
use Prenota\Core\Cron;
use Prenota\Core\Kernel;
use Prenota\Core\Security\SessionToken;
use Prenota\Core\Settings\Defaults;
use Prenota\Core\Storage\FileLock;
use Prenota\Core\Storage\Migrator;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Support\CurlHttpClient;
use Prenota\Core\Support\FileConfig;
use Prenota\Core\Support\FileOptions;
use Prenota\Core\Support\L10nTranslator;
use Prenota\Core\Support\OptionsScheduler;
use Prenota\Core\Support\SystemClock;
use Prenota\Core\Support\TranslatedFormatter;

final class Layer
{
    /**
     * Predvolená cesta REST API (základ trás rzv/v1).
     */
    public const REST_PREFIX = '/api/rzv/v1';

    private static ?GravActors $actors = null;

    private static ?OptionsScheduler $queue = null;

    /**
     * Jadro (pri prvom volaní ho zostaví).
     */
    public static function kernel(?Grav $grav = null): Kernel
    {
        if (Kernel::booted()) {
            return Kernel::instance();
        }
        $grav   = $grav ?? Grav::instance();
        $cfg    = $grav['config'];
        $dir    = self::dataDir($grav);
        $tz     = (string) ($cfg->get('system.timezone') ?: date_default_timezone_get());
        $clock  = new SystemClock(new \DateTimeZone($tz));
        $t      = new L10nTranslator(dirname(__DIR__) . '/languages', self::locale($grav), self::siteLocale($grav));
        $opts   = new FileOptions($dir . '/options.json');
        $site   = [
            (string) ($cfg->get('site.title') ?: 'Prenota'),
            (string) ($cfg->get('plugins.email.from') ?: $cfg->get('site.author.email') ?: ''),
        ];
        $defaults = static fn (): array => Kernel::instance()->get(Defaults::class)->all($site[0], $site[1], '');
        $strip    = static function (array $all) use ($t, $defaults): array {
            $known = [];
            foreach ($t->locales() as $locale) {
                $known[] = $t->withLocale($locale, $defaults);
            }
            return Kernel::instance()->get(Defaults::class)->strip($all, $known);
        };
        $accounts     = new GravAccounts($grav, $opts);
        self::$actors = new GravActors($grav, $accounts);
        self::$queue  = new OptionsScheduler($opts, $clock);
        $kernel       = Kernel::boot(
            new Kernel(
                $clock,
                new FileConfig($dir . '/settings.json', $defaults, $strip, [$t, 'locale']),
                $t,
                new GravMail($grav),
                new CurlHttpClient('Prenota-Grav'),
                new GravEvents($grav),
                new GravUrls($grav, self::baseUrl($grav, $opts), self::restPrefix($grav)),
                self::$actors,
                new GravCache($grav),
                PdoConnection::sqlite($dir . '/prenota.sqlite', 'rzv_', self::siteLocale($grav)),
                new FileLock($dir),
                new TranslatedFormatter($clock, $t),
                $opts,
                self::$queue,
                self::secret($grav, $dir)
            )
        );
        $export = static fn (): string => Kernel::instance()->urls()->admin(
            AdminPage::EXPORT,
            ['what' => 'customers', '_wpnonce' => self::token($grav)]
        );
        $kernel->bind(RecordExtras::class, new GravRecordExtras($accounts, $export));
        $kernel->bind(SyncExtras::class, new GravSyncExtras($kernel));
        $kernel->get(Cron::class)->listen();
        self::migrate($kernel, $opts);
        return $kernel;
    }

    /**
     * Účty Grav ako aktéri jadra (zostaví jadro, ak ešte nie je).
     */
    public static function actors(): GravActors
    {
        if (null === self::$actors) {
            self::kernel();
        }
        if (null === self::$actors) {
            throw new \RuntimeException('Prenota: actors are not ready.');
        }
        return self::$actors;
    }

    /**
     * ID relácie Grav, alebo prázdny reťazec bez relácie.
     */
    public static function sessionId(Grav $grav): string
    {
        if (!isset($grav['session'])) {
            return '';
        }
        $session = $grav['session'];
        $id      = is_object($session) && method_exists($session, 'getId') ? $session->getId() : '';
        return is_string($id) ? $id : '';
    }

    /**
     * Token relácie prihláseného účtu (X-WP-Nonce administrácie a formulára), inak prázdny reťazec.
     */
    public static function token(Grav $grav): string
    {
        $actors = self::actors();
        if (!$actors->loggedIn()) {
            return '';
        }
        return self::kernel($grav)->get(SessionToken::class)->create(self::sessionId($grav), $actors->username());
    }

    /**
     * Spustí naplánované jednorazové udalosti jadra, ktorých čas nastal.
     *
     * @return list<string> Spustené udalosti.
     */
    public static function runQueue(): array
    {
        $kernel = self::kernel();
        return null === self::$queue ? [] : self::$queue->runDue($kernel->events());
    }

    /**
     * Jedno spustenie údržby (úloha prenota-cron) a potom jednorazové udalosti.
     */
    public static function tick(): string
    {
        $kernel = self::kernel();
        $start  = microtime(true);
        $kernel->get(Cron::class)->tick();
        $ran = self::runQueue();
        $list = $ran ? ', ran ' . implode(', ', $ran) : '';
        return sprintf('Prenota tick done in %.2f s%s', microtime(true) - $start, $list);
    }

    /**
     * Cesta REST API bez lomky na konci, napr. /api/rzv/v1.
     */
    public static function restPrefix(Grav $grav): string
    {
        $prefix = '/' . trim((string) ($grav['config']->get('plugins.prenota.rest_prefix') ?: self::REST_PREFIX), '/');
        // Verzovaný základ pluginu API (Grav 2, napr. /api/v1) patrí jemu.
        $api = '/' . trim((string) $grav['config']->get('plugins.api.route'), '/') . '/'
            . trim((string) $grav['config']->get('plugins.api.version_prefix', 'v1'), '/');
        if ('/' !== $prefix && $api !== '//' && ($prefix === $api || str_starts_with($prefix . '/', $api . '/'))) {
            return self::REST_PREFIX;
        }
        return '/' === $prefix ? self::REST_PREFIX : $prefix;
    }

    /**
     * Priečinok údajov user/data/prenota (vytvorí ho).
     */
    public static function dataDir(Grav $grav): string
    {
        $base = (string) $grav['locator']->findResource('user-data://', true, true);
        $dir  = rtrim($base, '/\\') . '/prenota';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create user/data/prenota.');
        }
        return $dir;
    }

    /**
     * Jazyk textov pre túto požiadavku.
     */
    public static function locale(Grav $grav): string
    {
        $set = (string) $grav['config']->get('plugins.prenota.locale');
        if ('' !== $set) {
            return $set;
        }
        $lang = $grav['language']->getLanguage();
        return is_string($lang) && '' !== $lang ? $lang : self::siteLocale($grav);
    }

    /**
     * Jazyk webu (pre e-maily z cronu bez jazyka zákazníka).
     */
    public static function siteLocale(Grav $grav): string
    {
        $set  = (string) $grav['config']->get('plugins.prenota.locale');
        $lang = $grav['language']->getDefault();
        return '' !== $set ? $set : (is_string($lang) && '' !== $lang ? $lang : 'en_US');
    }

    /**
     * Základ adresy webu: nastavenie base_url, adresa požiadavky alebo posledná známa adresa (CLI).
     */
    private static function baseUrl(Grav $grav, FileOptions $opts): string
    {
        $set = rtrim((string) $grav['config']->get('plugins.prenota.base_url'), '/');
        if ('' !== $set) {
            return $set;
        }
        if (\PHP_SAPI === 'cli') {
            return (string) $opts->get('prenota_base_url', 'http://localhost');
        }
        $url = rtrim((string) $grav['uri']->rootUrl(true), '/');
        if ($url !== $opts->get('prenota_base_url')) {
            $opts->set('prenota_base_url', $url);
        }
        return $url;
    }

    /**
     * Kľúč aplikácie: nastavenie secret alebo náhodný kľúč v secret.key (vznikne raz, len na čítanie vlastníkom).
     */
    private static function secret(Grav $grav, string $dir): string
    {
        $set = (string) $grav['config']->get('plugins.prenota.secret');
        if ('' !== $set) {
            return $set;
        }
        $file = $dir . '/secret.key';
        if (!is_file($file)) {
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            file_put_contents($tmp, bin2hex(random_bytes(32)));
            @chmod($tmp, 0600);
            // Pri súbehu dvoch požiadaviek vyhrá prvý zápis (link zlyhá, ak súbor už existuje).
            if (!@link($tmp, $file) && !is_file($file)) {
                rename($tmp, $file);
            }
            @unlink($tmp);
        }
        $key = trim((string) file_get_contents($file));
        if (strlen($key) < 32) {
            throw new \RuntimeException('user/data/prenota/secret.key is invalid.');
        }
        return $key;
    }

    /**
     * Schéma databázy pri prvom spustení a po zmene verzie (jeden proces naraz).
     */
    private static function migrate(Kernel $kernel, FileOptions $opts): void
    {
        if ((int) $opts->get(Migrator::OPTION, 0) >= Migrator::VERSION) {
            return;
        }
        $kernel->lock()->acquire('prenota-migrate', 30);
        try {
            $opts->refresh();
            $kernel->get(Migrator::class)->run();
        } finally {
            $kernel->lock()->release('prenota-migrate');
        }
    }
}
