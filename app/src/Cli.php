<?php

/**
 * - Príkazy app pre správcu inštalácie: php app/bin/prenota <príkaz> [voľby].
 * - setup zapíše konfiguráciu (úložisko, doména, SMTP, kľúč, jazyk a pásmo) s právami 600 a založí register.
 * - tenant:create, tenant:list a tenant:migrate spravujú firmy; user:create a user:list účty firmy.
 * - cron spustí údržbu a jednorazové udalosti všetkých firiem; systémový cron ho volá každú minútu.
 * - Heslá sa nečítajú z príkazového riadka: premenná prostredia alebo otázka bez zobrazenia vstupu.
 * - Výpis nikdy neobsahuje heslá ani kľúč inštalácie.
 * - tenant:activate, tenant:extend-trial, tenant:suspend, tenant:resume a tenant:delete menia stav firmy (TenantAdmin).
 * - platform:user-create a platform:user-list spravujú účty správy platformy (admin.<base_domain>).
 * - cron najprv spustí Lifecycle (stavy, upozornenia, zmazanie, čistenie registrácií); --dry-run nič nezmení.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Auth\Accounts;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;

final class Cli
{
    /**
     * @var resource
     */
    private $out;

    /**
     * @var resource
     */
    private $err;

    /**
     * @var resource
     */
    private $in;

    /**
     * @var array<string,string|true>
     */
    private array $opts = [];

    /**
     * @var list<string>
     */
    private array $args = [];

    /**
     * @param resource|null $in  Vstup (otázky).
     * @param resource|null $out Výstup.
     * @param resource|null $err Chyby.
     */
    public function __construct($in = null, $out = null, $err = null)
    {
        $this->in  = $in ?? STDIN;
        $this->out = $out ?? STDOUT;
        $this->err = $err ?? STDERR;
    }

    /**
     * Spustí príkaz a vráti kód ukončenia.
     *
     * @param list<string> $argv Argumenty bez mena skriptu.
     */
    public function run(array $argv): int
    {
        $command = (string) array_shift($argv);
        foreach ($argv as $a) {
            if (preg_match('/^--([a-z][a-z0-9-]*)(=(.*))?$/s', $a, $m)) {
                $this->opts[$m[1]] = isset($m[2]) && '' !== $m[2] ? (string) ($m[3] ?? '') : true;
            } else {
                $this->args[] = $a;
            }
        }
        try {
            switch ($command) {
                case 'setup':
                    return $this->setup();
                case 'tenant:create':
                    return $this->tenantCreate();
                case 'tenant:list':
                    return $this->tenantList();
                case 'tenant:migrate':
                    return $this->tenantMigrate();
                case 'tenant:activate':
                case 'tenant:extend-trial':
                case 'tenant:suspend':
                case 'tenant:resume':
                case 'tenant:delete':
                    return $this->tenantStatus(substr($command, 7));
                case 'platform:user-create':
                    return $this->platformUserCreate();
                case 'platform:user-list':
                    return $this->platformUserList();
                case 'user:create':
                    return $this->userCreate();
                case 'user:list':
                    return $this->userList();
                case 'cron':
                    return $this->cron();
                case '':
                case 'help':
                case '--help':
                    $this->line(self::help());
                    return 0;
            }
            $this->error('Unknown command "' . $command . '". Run: php app/bin/prenota help');
            return 2;
        } catch (\InvalidArgumentException | \RuntimeException | DomainError $e) {
            $this->error($e->getMessage());
            return 1;
        } finally {
            Kernel::reset();
        }
    }

    public static function help(): string
    {
        return <<<TXT
Prenota app – commands (php app/bin/prenota <command>):
  setup [--storage=sqlite|mysql] [--dsn=..] [--db-user=..] [--collation=..] [--base-domain=..] [--scheme=https]
        [--port=..] [--data-dir=..] [--locale=sk_SK] [--timezone=Europe/Bratislava] [--smtp-host=..]
        [--smtp-port=..] [--smtp-encryption=none|starttls|tls] [--smtp-user=..] [--smtp-from=..]
        [--smtp-from-name=..] [--smtp-verify=0|1] [--force] [--no-interaction]
        Passwords: PRENOTA_DB_PASSWORD, PRENOTA_SMTP_PASSWORD or a hidden prompt.
  tenant:create <slug> --name=.. --email=.. [--status=active|trial|past_due|expired|suspended]
        [--trial-days=30] [--plan=..] [--locale=..] [--timezone=..]
        Owner password: PRENOTA_OWNER_PASSWORD or a hidden prompt.
  tenant:list [--status=..]
  tenant:migrate
  tenant:activate <slug> --until=YYYY-MM-DD [--plan=..]   (paying tenant, e.g. expired -> active)
  tenant:extend-trial <slug> --days=N
  tenant:suspend <slug> | tenant:resume <slug>
  tenant:delete <slug> --confirm=<slug>   (schedules the deletion; cron deletes after lifecycle.delete_delay_hours)
  platform:user-create --email=..   (platform administration at admin.<base domain>)
        Password: PRENOTA_PLATFORM_PASSWORD or a hidden prompt.
  platform:user-list
  user:create <slug> --email=.. --role=manager|settings|worker [--name=..] [--worker=<worker id>]
        Password: PRENOTA_USER_PASSWORD or a hidden prompt.
  user:list <slug>
  cron [--force] [--tenant=<slug>] [--dry-run]   (system cron: * * * * * php /path/app/bin/prenota cron)
        Lifecycle first (status changes, owner warnings, data deletion, pending signups); --dry-run changes nothing.
TXT;
    }

    private function setup(): int
    {
        $file = Config::path();
        if (is_file($file) && !$this->flag('force')) {
            throw new \RuntimeException('The configuration exists (' . $file . '). Use --force to replace it.');
        }
        $mode    = $this->ask('storage', 'Storage (sqlite or mysql)', 'sqlite');
        $storage = ['mode' => $mode];
        if ('mysql' === $mode) {
            $dsn                  = 'mysql:host=127.0.0.1;dbname=prenota;charset=utf8mb4';
            $storage['dsn']       = $this->ask('dsn', 'MySQL DSN', $dsn);
            $storage['user']      = $this->ask('db-user', 'MySQL user', 'prenota');
            $storage['password']  = $this->secret('PRENOTA_DB_PASSWORD', 'MySQL password');
            $storage['collation'] = $this->ask('collation', 'MySQL collation', 'utf8mb4_unicode_ci');
        }
        $base   = strtolower($this->ask('base-domain', 'Base domain (<slug>.<domain>)', 'prenota.localhost'));
        $scheme = $this->ask('scheme', 'URL scheme (https or http)', 'https');
        $port   = (int) $this->ask('port', 'Public port (0 = default)', '0');
        $data   = $this->ask('data-dir', 'Data directory (outside the web root)', dirname(__DIR__) . '/data');
        $smtpPort = (int) $this->ask('smtp-port', 'SMTP port', '587');
        $enc    = $this->ask('smtp-encryption', 'SMTP encryption (none, starttls, tls)', 465 === $smtpPort
            ? 'tls' : (587 === $smtpPort ? 'starttls' : 'none'));
        $smtp   = [
            'host'       => $this->ask('smtp-host', 'SMTP host', '127.0.0.1'),
            'port'       => $smtpPort,
            'encryption' => $enc,
            'username'   => $this->ask('smtp-user', 'SMTP user (empty = no login)', ''),
            'from'       => $this->ask('smtp-from', 'Sender address', 'noreply@' . $base),
            'from_name'  => $this->ask('smtp-from-name', 'Sender name', 'Prenota'),
            'verify'     => '0' !== $this->ask('smtp-verify', 'Verify the SMTP certificate (1 or 0)', '1'),
            'timeout'    => 15,
        ];
        if (!in_array($enc, ['none', 'starttls', 'tls'], true)) {
            throw new \InvalidArgumentException('SMTP encryption must be none, starttls or tls.');
        }
        if (false === filter_var($smtp['from'], FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Invalid sender address.');
        }
        $smtp['password'] = '' !== $smtp['username'] ? $this->secret('PRENOTA_SMTP_PASSWORD', 'SMTP password') : '';
        $timezone         = $this->ask('timezone', 'Time zone', 'Europe/Bratislava');
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new \InvalidArgumentException('Unknown time zone.');
        }
        $values = [
            'version'     => 1,
            'storage'     => $storage,
            'base_domain' => $base,
            'scheme'      => $scheme,
            'port'        => $port,
            'data_dir'    => rtrim($data, '/\\'),
            'secret'      => bin2hex(random_bytes(32)),
            'locale'      => $this->ask('locale', 'Default language (en_US, sk_SK, cs_CZ)', 'sk_SK'),
            'timezone'    => $timezone,
            'smtp'        => $smtp,
            'lifecycle'   => Config::LIFECYCLE + ['trial_warn_days' => Config::TRIAL_WARN_DAYS],
            'signup'      => Config::SIGNUP,
            'platform'    => Config::PLATFORM,
        ];
        (new Config($values))->validate();
        if (!is_dir($values['data_dir']) && !@mkdir($values['data_dir'], 0700, true)) {
            throw new \RuntimeException('Cannot create the data directory.');
        }
        @chmod($values['data_dir'], 0700);
        $cfg = new Config($values, $file);
        $app = App::create($cfg);
        $app->install();
        Config::write($file, $values);
        $this->line('Configuration written: ' . $file . ' (mode 600, contains the generated secret key).');
        $this->line('Storage: ' . $mode . ', data: ' . $values['data_dir'] . ', tenants: '
            . $cfg->tenantUrl('<slug>'));
        $this->line('Next: php app/bin/prenota tenant:create <slug> --name="Business" --email=owner@example.com');
        return 0;
    }

    private function tenantCreate(): int
    {
        $slug   = (string) ($this->args[0] ?? '');
        $status = $this->opt('status', Tenant::ACTIVE);
        $tenant = (new Provisioner($this->app()))->create(
            $slug,
            $this->opt('name'),
            $this->opt('email'),
            $this->secret('PRENOTA_OWNER_PASSWORD', 'Owner password'),
            $status,
            (int) $this->opt('trial-days', (string) Tenant::TRIAL_DAYS),
            $this->opt('plan'),
            $this->opt('locale'),
            $this->opt('timezone')
        );
        $this->line('Tenant created: ' . $tenant->slug . ' (' . $tenant->status
            . (null !== $tenant->trialEndsAt ? ', trial until ' . $tenant->trialEndsAt . ' UTC' : '') . ')');
        $this->line('URL: ' . $this->app()->config()->tenantUrl($tenant->slug) . '/admin  login: '
            . $tenant->ownerEmail);
        return 0;
    }

    private function tenantList(): int
    {
        $app  = $this->app();
        $rows = [['SLUG', 'STATUS', 'PLAN', 'TRIAL_ENDS_AT', 'PAID_UNTIL', 'DELETE_AT', 'CREATED_AT', 'NAME', 'URL']];
        foreach ($app->registry()->all($this->opt('status')) as $t) {
            $eff    = $app->policy()->status($t);
            $rows[] = [$t->slug, $t->status . ($eff !== $t->status ? '->' . $eff : ''), $t->plan,
                $t->trialEndsAt ?? '-', $t->paidUntil ?? '-', $t->deleteAt ?? '-', $t->createdAt, $t->name,
                $app->config()->tenantUrl($t->slug)];
        }
        $width = [];
        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $width[$i] = max($width[$i] ?? 0, mb_strlen($cell));
            }
        }
        foreach ($rows as $row) {
            $cells = [];
            foreach ($row as $i => $cell) {
                $cells[] = $cell . str_repeat(' ', $width[$i] - mb_strlen($cell));
            }
            $this->line(rtrim(implode('  ', $cells)));
        }
        $this->line((count($rows) - 1) . ' tenant(s)');
        return 0;
    }

    private function tenantMigrate(): int
    {
        $app = $this->app();
        $app->install();
        foreach ($app->registry()->all() as $t) {
            $tk = TenantKernel::open($app, $t);
            $tk->migrate(true);
            $this->line($t->slug . ': migrated');
            Kernel::reset();
        }
        return 0;
    }

    /**
     * tenant:activate, tenant:extend-trial, tenant:suspend, tenant:resume a tenant:delete (TenantAdmin).
     */
    private function tenantStatus(string $action): int
    {
        $slug  = (string) ($this->args[0] ?? '');
        $admin = new TenantAdmin($this->app(), 'cli');
        switch ($action) {
            case 'activate':
                $plan = $this->opt('plan');
                $t    = $admin->activate($slug, $this->opt('until'), '' !== $plan ? $plan : null);
                break;
            case 'extend-trial':
                $t = $admin->extendTrial($slug, (int) $this->opt('days'));
                break;
            case 'suspend':
                $t = $admin->suspend($slug);
                break;
            case 'resume':
                $t = $admin->resume($slug);
                break;
            default:
                $t = $admin->scheduleDelete($slug, $this->opt('confirm'));
        }
        $this->line($t->slug . ': ' . $t->status
            . (null !== $t->trialEndsAt && Tenant::TRIAL === $t->status ? ', trial until ' . $t->trialEndsAt : '')
            . (null !== $t->paidUntil ? ', paid until ' . $t->paidUntil : '')
            . (null !== $t->deleteAt ? ', data deletion at ' . $t->deleteAt : '') . ' (UTC)');
        return 0;
    }

    private function platformUserCreate(): int
    {
        $app = $this->app();
        $app->install();
        $id = $app->platformUsers()->create(
            $this->opt('email'),
            $this->secret('PRENOTA_PLATFORM_PASSWORD', 'Password')
        );
        $app->audit()->log('cli', 'platform-user-create', '', ['id' => $id]);
        $this->line('Platform user ' . $id . ' created. Log in at ' . $app->config()->baseUrl(Config::PLATFORM_SUB)
            . PlatformPages::LOGIN);
        return 0;
    }

    private function platformUserList(): int
    {
        foreach ($this->app()->platformUsers()->all() as $u) {
            $this->line($u['id'] . '  ' . $u['email'] . ((int) $u['active'] ? '' : '  (inactive)'));
        }
        return 0;
    }

    private function userCreate(): int
    {
        $app    = $this->app();
        $tenant = $this->tenant();
        $tk     = TenantKernel::open($app, $tenant);
        $id     = $tk->kernel->get(Accounts::class)->create(
            $this->opt('email'),
            $this->secret('PRENOTA_USER_PASSWORD', 'Password'),
            $this->opt('role', Accounts::MANAGER),
            $this->opt('name')
        );
        $worker = (int) $this->opt('worker', '0');
        if ($worker > 0) {
            $tk->kernel->db()->update('workers', ['user_id' => $id], ['id' => $worker]);
        }
        $link = $worker > 0 ? ', linked to worker ' . $worker : '';
        $this->line('User ' . $id . ' created in ' . $tenant->slug . $link);
        return 0;
    }

    private function userList(): int
    {
        $tk = TenantKernel::open($this->app(), $this->tenant());
        foreach ($tk->kernel->get(Accounts::class)->all() as $u) {
            $this->line($u['id'] . '  ' . $u['role'] . '  ' . $u['email'] . ((int) $u['active'] ? '' : '  (inactive)'));
        }
        return 0;
    }

    private function cron(): int
    {
        $app     = $this->app();
        $only    = $this->opt('tenant');
        $failed  = 0;
        $dry     = $this->flag('dry-run');
        if ('' === $only) {
            $app->install();
            foreach ((new Lifecycle($app, new PlatformMailer($app->config())))->run($dry) as $line) {
                $this->line($line);
            }
        }
        if ($dry) {
            return 0;
        }
        $tenants = '' !== $only ? [$this->tenant($only)] : $app->registry()->all();
        foreach ($tenants as $t) {
            $start = microtime(true);
            if (!$app->policy()->writable($t)) {
                // Firma bez práva zápisu: bez pripomienok, synchronizácie a ďalšej údržby.
                $this->line($t->slug . ': skipped (' . $app->policy()->status($t) . ')');
                continue;
            }
            try {
                $res = TenantKernel::open($app, $t)->cron($this->flag('force'));
                $this->line(sprintf(
                    '%s: %s, queue: %s (%.2f s)',
                    $t->slug,
                    $res['tick'] ? 'tick' : 'no tick due',
                    $res['queue'] ? implode(', ', $res['queue']) : 'nothing due',
                    microtime(true) - $start
                ));
            } catch (\Throwable $e) {
                $failed++;
                $this->error($t->slug . ': ' . $e->getMessage());
            } finally {
                Kernel::reset();
            }
        }
        return $failed > 0 ? 1 : 0;
    }

    private function app(): App
    {
        $cfg = Config::load();
        if (null === $cfg) {
            throw new \RuntimeException('The app is not set up. Run: php app/bin/prenota setup');
        }
        return App::create($cfg);
    }

    private function tenant(string $slug = ''): Tenant
    {
        $slug   = '' !== $slug ? $slug : (string) ($this->args[0] ?? '');
        $tenant = $this->app()->registry()->get($slug);
        if (null === $tenant) {
            throw new \InvalidArgumentException('Unknown tenant "' . $slug . '".');
        }
        return $tenant;
    }

    private function opt(string $name, string $default = ''): string
    {
        $v = $this->opts[$name] ?? $default;
        return is_string($v) ? $v : $default;
    }

    private function flag(string $name): bool
    {
        $v = $this->opts[$name] ?? false;
        return true === $v || in_array($v, ['1', 'yes', 'true'], true);
    }

    /**
     * Voľba, inak otázka (pri --no-interaction alebo bez terminálu predvolená hodnota).
     */
    private function ask(string $opt, string $question, string $default): string
    {
        if (isset($this->opts[$opt])) {
            return $this->opt($opt, $default);
        }
        if ($this->flag('no-interaction') || !self::tty($this->in)) {
            return $default;
        }
        fwrite($this->out, $question . ('' !== $default ? ' [' . $default . ']' : '') . ': ');
        $answer = trim((string) fgets($this->in));
        return '' !== $answer ? $answer : $default;
    }

    /**
     * Heslo z premennej prostredia alebo zo vstupu bez zobrazenia.
     */
    private function secret(string $env, string $question): string
    {
        $value = getenv($env);
        if (is_string($value) && '' !== $value) {
            return $value;
        }
        if ($this->flag('no-interaction')) {
            throw new \InvalidArgumentException($question . ' is required: set ' . $env . '.');
        }
        $tty = self::tty($this->in);
        fwrite($this->out, $question . ': ');
        if ($tty && function_exists('shell_exec')) {
            @shell_exec('stty -echo 2>/dev/null');
        }
        $answer = rtrim((string) fgets($this->in), "\r\n");
        if ($tty && function_exists('shell_exec')) {
            @shell_exec('stty echo 2>/dev/null');
            fwrite($this->out, "\n");
        }
        if ('' === $answer) {
            throw new \InvalidArgumentException($question . ' is required.');
        }
        return $answer;
    }

    /**
     * @param resource $stream
     */
    private static function tty($stream): bool
    {
        return function_exists('stream_isatty') && @stream_isatty($stream);
    }

    private function line(string $text): void
    {
        fwrite($this->out, $text . "\n");
    }

    private function error(string $text): void
    {
        fwrite($this->err, 'Error: ' . $text . "\n");
    }
}
