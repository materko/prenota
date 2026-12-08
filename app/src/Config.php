<?php

/**
 * - Konfigurácia inštalácie app v súbore PHP mimo webového koreňa (predvolene app/config/app.php).
 * - Súbor zapíše príkaz setup s právami 600; obsahuje heslá a kľúč inštalácie, preto sa nikdy nevypisuje.
 * - Cestu k súboru môže zmeniť premenná prostredia PRENOTA_APP_CONFIG.
 * - Režim úložiska platí pre celú inštaláciu: sqlite (súbor pre každú firmu) alebo mysql (predpona pre každú firmu).
 * - Adresa firmy je <scheme>://<slug>.<base_domain>[:<port>].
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
        $port = $this->port();
        $std  = ('https' === $this->scheme() && 443 === $port) || ('http' === $this->scheme() && 80 === $port);
        return $this->scheme() . '://' . $slug . '.' . $this->baseDomain() . ($port > 0 && !$std ? ':' . $port : '');
    }

    /**
     * Či cookies relácie musia mať príznak Secure (adresa firmy je https).
     */
    public function secureCookies(): bool
    {
        return 'https' === $this->scheme();
    }
}
