<?php

/**
 * - Zostaví jadro Prenota pre jednu firmu s implementáciami portov pre app.
 * - Databáza a zámok podľa režimu inštalácie (Storage); voľby v tabuľke app_options (DbOptions).
 * - Nastavenia firmy sú vo voľbe rzv_settings (OptionsConfig) v databáze firmy, v oboch režimoch rovnako.
 * - Predvolené meno a e-mail firmy sú z registra; odosielateľ e-mailov je adresa SMTP inštalácie.
 * - Kľúč firmy (Secrets) je HMAC kľúča inštalácie a skratky firmy, preto sa kľúče firiem líšia.
 * - Krátkodobá pamäť je v data/tenants/<slug>/cache (FileCache), e-maily idú cez SMTP (SmtpTransport).
 * - E-maily firmy prechádzajú cez MailGuard (limit skúšobnej doby, žiadne e-maily firmy bez práva zápisu).
 * - Pri prvom použití a po zmene verzie schémy zavolá Migrator::app() a Migrator::run() pod zámkom.
 * - Údržba (Cron::tick) beží najviac raz za 15 minút; jednorazové udalosti pri každom behu cron.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Admin\Records\RecordExtras;
use Prenota\Core\Admin\Sync\SyncExtras;
use Prenota\Core\Auth\Accounts;
use Prenota\Core\Cron;
use Prenota\Core\Kernel;
use Prenota\Core\Security\SessionToken;
use Prenota\Core\Settings\Defaults;
use Prenota\Core\Storage\Migrator;
use Prenota\Core\Support\CurlHttpClient;
use Prenota\Core\Support\DbOptions;
use Prenota\Core\Support\FileCache;
use Prenota\Core\Support\L10nTranslator;
use Prenota\Core\Support\ListenerEvents;
use Prenota\Core\Support\OptionsConfig;
use Prenota\Core\Support\OptionsScheduler;
use Prenota\Core\Support\SmtpTransport;
use Prenota\Core\Support\SystemClock;
use Prenota\Core\Support\TranslatedFormatter;

final class TenantKernel
{
    /**
     * Voľba s časom posledného Cron::tick().
     */
    public const LAST_TICK = 'prenota_cron_last';

    private function __construct(
        public Tenant $tenant,
        public Kernel $kernel,
        public AppActors $actors,
        public DbOptions $options,
        public OptionsScheduler $queue,
        public MailGuard $mail,
        private App $app
    ) {
    }

    /**
     * Jadro firmy: zostaví ho, uloží ako aktuálne (Kernel::boot) a pri potrebe spustí migráciu.
     */
    public static function open(App $app, Tenant $tenant): self
    {
        $cfg    = $app->config();
        $tz     = in_array($tenant->timezone, \DateTimeZone::listIdentifiers(), true)
            ? $tenant->timezone : $cfg->timezone();
        $clock  = new SystemClock(new \DateTimeZone($tz));
        $site   = '' !== $tenant->locale ? $tenant->locale : $cfg->locale();
        $t      = new L10nTranslator(App::file('languages'), $site, $site);
        $db     = $app->storage()->connection($tenant->slug, $t->siteLocale());
        $opts   = new DbOptions($db);
        $actors = new AppActors();
        $queue  = new OptionsScheduler($opts, $clock);
        /** @var \ArrayObject<string,Kernel> $holder Jadro pre funkcie nastavení (zostaví sa až po nich). */
        $holder = new \ArrayObject();
        $smtp   = $cfg->smtp();
        $from   = (string) ($smtp['from'] ?? '');
        [$defaults, $strip] = Defaults::callbacks(
            static function () use ($holder): Kernel {
                $kernel = $holder['kernel'] ?? null;
                if (!$kernel instanceof Kernel) {
                    throw new \LogicException('Tenant kernel is not ready.');
                }
                return $kernel;
            },
            $t,
            $tenant->name,
            $tenant->ownerEmail
        );
        $log  = static function (string $message) use ($tenant): void {
            error_log('[' . $tenant->slug . '] ' . $message);
        };
        $mail = new MailGuard(
            new SmtpTransport(array_replace($smtp, ['from_name' => $tenant->name]), null, $log),
            $tenant,
            $app->policy(),
            $opts,
            \Closure::fromCallable($log)
        );
        // E-maily idú z adresy platformy (SPF, DKIM); odpovede na e-mail vlastníka (Reply-To z business_email).
        $withFrom = static fn (): array => array_replace($defaults(), '' !== $from ? ['email_from' => $from] : []);
        $kernel   = new Kernel(
            $clock,
            new OptionsConfig($opts, $withFrom, $strip, [$t, 'locale']),
            $t,
            $mail,
            new CurlHttpClient('Prenota-App'),
            new ListenerEvents(),
            new TenantUrls($cfg->tenantUrl($tenant->slug)),
            $actors,
            new FileCache($app->storage()->tenantDir($tenant->slug) . '/cache', $clock),
            $db,
            $app->storage()->lock($tenant->slug, $db),
            new TranslatedFormatter($clock, $t),
            $opts,
            $queue,
            hash_hmac('sha256', 'prenota-tenant|' . $tenant->slug, $cfg->secret())
        );
        $holder['kernel'] = $kernel;
        $actors->attach($kernel);
        $self = new self($tenant, $kernel, $actors, $opts, $queue, $mail, $app);
        $kernel->bind(RecordExtras::class, new AppExtras(
            $kernel->get(Accounts::class),
            static fn (): string => $kernel->urls()->admin(
                'rzv-export',
                ['what' => 'customers', '_wpnonce' => $self->token()]
            )
        ));
        $kernel->bind(SyncExtras::class, new AppSyncExtras($kernel->urls()));
        $kernel->get(Cron::class)->listen();
        // Texty predvolených nastavení a migrácie (štítky) idú cez jadro tejto firmy.
        Kernel::boot($kernel);
        $self->migrate();
        return $self;
    }

    /**
     * Uloží jadro ako aktuálne (funkcie prekladu a fasády jadra) a vráti ho.
     */
    public function boot(): Kernel
    {
        return Kernel::boot($this->kernel);
    }

    /**
     * Schéma firmy pri prvom spustení a po zmene verzie (jeden proces naraz).
     *
     * @param bool $force Spustiť aj bez zmeny verzie (príkaz tenant:migrate).
     * @return bool true, ak migrácia bežala.
     */
    public function migrate(bool $force = false): bool
    {
        $current = (int) $this->options->get(Migrator::OPTION, 0) >= Migrator::VERSION
            && (int) $this->options->get(Migrator::APP_OPTION, 0) >= Migrator::APP_VERSION;
        if ($current && !$force) {
            return false;
        }
        $lock = $this->kernel->lock();
        if (!$lock->acquire('prenota-migrate', 30)) {
            throw new \RuntimeException('Migration lock timeout.');
        }
        try {
            $this->options->refresh();
            $charset  = $this->app->config()->charset();
            $migrator = $this->kernel->get(Migrator::class);
            if (!$migrator->app($charset)) {
                throw new \RuntimeException('App tables failed: ' . implode('; ', $migrator->errors()));
            }
            $this->options->refresh();
            $migrator->run($charset);
            if ($force) {
                $migrator->schema($charset);
            }
            if ($migrator->errors()) {
                error_log('[' . $this->tenant->slug . '] Prenota migration: ' . implode('; ', $migrator->errors()));
            }
        } finally {
            $lock->release('prenota-migrate');
        }
        return true;
    }

    /**
     * Token relácie prihláseného účtu (X-WP-Nonce administrácie a formulára), inak prázdny reťazec.
     */
    public function token(): string
    {
        if (!$this->actors->loggedIn()) {
            return '';
        }
        return $this->kernel->get(SessionToken::class)->create(Session::id(), $this->actors->username());
    }

    /**
     * Jednorazové udalosti, ktorých čas nastal.
     *
     * @return list<string> Spustené udalosti.
     */
    public function runQueue(): array
    {
        return $this->queue->runDue($this->kernel->events());
    }

    /**
     * Údržba (Cron::tick), ak od posledného behu prešlo 15 minút alebo je $force; potom jednorazové udalosti.
     *
     * @return array{tick:bool,queue:list<string>}
     */
    public function cron(bool $force = false): array
    {
        $now  = $this->kernel->clock()->now();
        $last = (int) $this->options->get(self::LAST_TICK, 0);
        $tick = $force || $now - $last >= Cron::INTERVAL - 30;
        if ($tick) {
            $this->options->set(self::LAST_TICK, $now);
            $this->kernel->get(Cron::class)->tick();
            $cache = $this->kernel->cache();
            if ($cache instanceof FileCache) {
                $cache->prune();
            }
        }
        return ['tick' => $tick, 'queue' => $this->runQueue()];
    }
}
