<?php

/**
 * - Konfigurácia inštalácie app v súbore PHP mimo webového koreňa (predvolene app/config/app.php).
 * - Súbor zapíše príkaz setup s právami 600; obsahuje heslá a kľúč inštalácie, preto sa nikdy nevypisuje.
 * - Cestu k súboru môže zmeniť premenná prostredia PRENOTA_APP_CONFIG.
 * - Režim úložiska platí pre celú inštaláciu: sqlite (súbor pre každú firmu) alebo mysql (predpona pre každú firmu).
 * - Adresa firmy je <scheme>://<slug>.<base_domain>[:<port>].
 * - Registrácia je na samotnej základnej doméne, správa platformy na admin.<base_domain>.
 * - Sekcie lifecycle, signup a platform menia lehoty a limity bez zmeny kódu; chýbajúca hodnota je predvolená.
 */

declare(strict_types=1);

namespace Prenota\App;

final class Config
{
    public const MODES = ['sqlite', 'mysql'];

    /**
     * Tvar základnej domény, napr. prenota.sk alebo prenota.localhost.
     */
    public const DOMAIN = '/^(?=.{3,190}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]*[a-z0-9])?$/D';

    /**
     * Subdoména správy platformy (rezervované meno v Slug::RESERVED).
     */
    public const PLATFORM_SUB = 'admin';

    /**
     * Predvolené lehoty v dňoch (sekcia lifecycle v konfigurácii).
     */
    public const LIFECYCLE = [
        'trial_days'          => 30,
        'trial_mail_limit'    => 50,
        'past_due_grace_days' => 14,
        'retention_days'      => 60,
        'delete_warn_days'    => 7,
        'delete_delay_hours'  => 24,
    ];

    /**
     * Predvolené dni upozornení pred koncom skúšobnej doby (0 = v deň konca).
     */
    public const TRIAL_WARN_DAYS = [7, 1, 0];

    /**
     * Predvolené hodnoty registrácie (sekcia signup v konfigurácii).
     */
    public const SIGNUP = [
        'enabled'            => true,
        'terms_url'          => '',
        'per_ip_hour'        => 5,
        'resend_per_ip_hour' => 3,
        'token_hours'        => 24,
    ];

    /**
     * Predvolené hodnoty správy platformy (sekcia platform v konfigurácii).
     */
    public const PLATFORM = [
        'pay_url'           => '',
        'login_per_ip_hour' => 10,
    ];

    /**
     * @param array<string,mixed> $values
     */
    public function __construct(private array $values, private string $file = '')
    {
    }

    /**
     * Predvolená cesta ku konfigurácii.
     */
    public static function path(): string
    {
        return (string) (getenv('PRENOTA_APP_CONFIG') ?: dirname(__DIR__) . '/config/app.php');
    }

    /**
     * Načíta konfiguráciu, alebo vráti null, ak súbor neexistuje.
     *
     * @throws \RuntimeException Pri poškodenom súbore.
     */
    public static function load(?string $file = null): ?self
    {
        $file = $file ?? self::path();
        if (!is_file($file)) {
            return null;
        }
        $values = require $file;
        if (!is_array($values)) {
            throw new \RuntimeException('The app configuration is invalid.');
        }
        /** @var array<string,mixed> $values */
        $cfg = new self($values, $file);
        $cfg->validate();
        return $cfg;
    }

    /**
     * Zapíše konfiguráciu cez dočasný súbor s právami 600.
     *
     * @param array<string,mixed> $values
     * @throws \RuntimeException Ak zápis zlyhá.
     */
    public static function write(string $file, array $values): self
    {
        $cfg = new self($values, $file);
        $cfg->validate();
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the configuration directory.');
        }
        $php = "<?php\n\n// Konfigurácia Prenota app (php app/bin/prenota setup). Obsahuje heslá: práva 600.\n\nreturn "
            . var_export($values, true) . ";\n";
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $old = umask(0077);
        try {
            if (false === @file_put_contents($tmp, $php) || !@chmod($tmp, 0600) || !@rename($tmp, $file)) {
                @unlink($tmp);
                throw new \RuntimeException('Cannot write the configuration file.');
            }
        } finally {
            umask($old);
        }
        return $cfg;
    }

    /**
     * @throws \RuntimeException Pri chýbajúcej alebo zlej hodnote.
     */
    public function validate(): void
    {
        if (!in_array($this->mode(), self::MODES, true)) {
            throw new \RuntimeException('Config: storage.mode must be sqlite or mysql.');
        }
        if ('mysql' === $this->mode() && '' === $this->storage('dsn')) {
            throw new \RuntimeException('Config: storage.dsn is required for mysql.');
        }
        if (1 !== preg_match(self::DOMAIN, $this->baseDomain())) {
            throw new \RuntimeException('Config: base_domain is invalid.');
        }
        if (strlen($this->secret()) < 32) {
            throw new \RuntimeException('Config: secret is missing.');
        }
        if ('' === $this->dataDir()) {
            throw new \RuntimeException('Config: data_dir is missing.');
        }
        if (!in_array($this->scheme(), ['http', 'https'], true)) {
            throw new \RuntimeException('Config: scheme must be http or https.');
        }
    }

    public function file(): string
    {
        return $this->file;
    }

    /**
     * Režim úložiska: sqlite alebo mysql.
     */
    public function mode(): string
    {
        return $this->storage('mode');
    }

    /**
     * Hodnota zo sekcie storage (dsn, user, password, collation).
     */
    public function storage(string $key): string
    {
        $storage = $this->values['storage'] ?? [];
        return is_array($storage) ? (string) ($storage[$key] ?? '') : '';
    }

    public function baseDomain(): string
    {
        return strtolower((string) ($this->values['base_domain'] ?? ''));
    }

    public function scheme(): string
    {
        return (string) ($this->values['scheme'] ?? 'https');
    }

    /**
     * Port v adrese firmy (0 = predvolený port schémy).
     */
    public function port(): int
    {
        return (int) ($this->values['port'] ?? 0);
    }

    public function dataDir(): string
    {
        return rtrim((string) ($this->values['data_dir'] ?? ''), '/\\');
    }

    /**
     * Kľúč inštalácie (64 znakov hex); z neho sa odvodí kľúč každej firmy.
     */
    public function secret(): string
    {
        return (string) ($this->values['secret'] ?? '');
    }

    public function locale(): string
    {
        return (string) ($this->values['locale'] ?? 'en_US') ?: 'en_US';
    }

    public function timezone(): string
    {
        $tz = (string) ($this->values['timezone'] ?? '');
        return in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
    }

    /**
     * Nastavenia SMTP pre Support\SmtpTransport.
     *
     * @return array<string,mixed>
     */
    public function smtp(): array
    {
        $smtp = $this->values['smtp'] ?? [];
        return is_array($smtp) ? $smtp : [];
    }

    /**
     * Collation MySQL pre nové tabuľky firmy.
     */
    public function charset(): string
    {
        if ('mysql' !== $this->mode()) {
            return '';
        }
        $collation = $this->storage('collation') ?: 'utf8mb4_unicode_ci';
        $collation = 1 === preg_match('/^utf8mb4_[a-z0-9_]+$/', $collation) ? $collation : 'utf8mb4_unicode_ci';
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE ' . $collation;
    }

    /**
     * Adresa webu firmy bez lomky na konci, napr. https://salon.prenota.sk.
     */
    public function tenantUrl(string $slug): string
    {
        return $this->baseUrl($slug);
    }

    /**
     * Či cookies relácie musia mať príznak Secure (adresa firmy je https).
     */
    public function secureCookies(): bool
    {
        return 'https' === $this->scheme();
    }

    /**
     * Adresa platformy bez lomky na konci: '' = základná doména (registrácia), 'admin' = správa platformy.
     */
    public function baseUrl(string $sub = ''): string
    {
        $port = $this->port();
        $std  = ('https' === $this->scheme() && 443 === $port) || ('http' === $this->scheme() && 80 === $port);
        return $this->scheme() . '://' . ('' !== $sub ? $sub . '.' : '') . $this->baseDomain()
            . ($port > 0 && !$std ? ':' . $port : '');
    }

    /**
     * Hostiteľ správy platformy (admin.<base_domain>); admin je rezervované meno, nie firma.
     */
    public function platformHost(): string
    {
        return self::PLATFORM_SUB . '.' . $this->baseDomain();
    }

    /**
     * Celé číslo zo sekcie lifecycle (skúšobná doba, upozornenia, lehoty), alebo predvolená hodnota.
     */
    public function lifecycle(string $key): int
    {
        $section = $this->values['lifecycle'] ?? [];
        $value   = is_array($section) && isset($section[$key]) && is_numeric($section[$key])
            ? (int) $section[$key] : (int) (self::LIFECYCLE[$key] ?? 0);
        return max(0, $value);
    }

    /**
     * Dni pred koncom skúšobnej doby s upozornením vlastníkovi, zostupne (0 = v deň konca).
     *
     * @return list<int>
     */
    public function trialWarnDays(): array
    {
        $section = $this->values['lifecycle'] ?? [];
        $days    = is_array($section) && isset($section['trial_warn_days']) && is_array($section['trial_warn_days'])
            ? $section['trial_warn_days'] : self::TRIAL_WARN_DAYS;
        $out = [];
        foreach ($days as $d) {
            if (is_numeric($d) && (int) $d >= 0 && (int) $d <= 365) {
                $out[(int) $d] = (int) $d;
            }
        }
        rsort($out);
        return $out;
    }

    /**
     * Hodnota zo sekcie signup (registrácia) alebo predvolená hodnota.
     */
    public function signup(string $key): int|string|bool
    {
        $section = $this->values['signup'] ?? [];
        $value   = is_array($section) && array_key_exists($key, $section) ? $section[$key] : (self::SIGNUP[$key] ?? '');
        return is_int($value) || is_bool($value) ? $value : (is_numeric($value) ? (int) $value : (string) $value);
    }

    /**
     * Celé číslo zo sekcie signup (limity, platnosť odkazu).
     */
    public function signupInt(string $key): int
    {
        return max(0, (int) $this->signup($key));
    }

    /**
     * Odkaz na obchodné podmienky platformy (súhlas pri registrácii), alebo prázdny reťazec.
     */
    public function termsUrl(): string
    {
        $url = (string) $this->signup('terms_url');
        return 1 === preg_match('#^https?://[^\s"<>]+$#D', $url) ? $url : '';
    }

    /**
     * Hodnota zo sekcie platform (odkaz na platbu, limit prihlásení správcu platformy).
     */
    public function platform(string $key): string
    {
        $section = $this->values['platform'] ?? [];
        $value   = is_array($section) && array_key_exists($key, $section)
            ? $section[$key] : (self::PLATFORM[$key] ?? '');
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Odkaz na zaplatenie predplatného v administrácii firmy, alebo prázdny reťazec.
     */
    public function payUrl(): string
    {
        $url = $this->platform('pay_url');
        return 1 === preg_match('#^(https?://|mailto:)[^\s"<>]+$#D', $url) ? $url : '';
    }
}
