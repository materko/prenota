<?php

/**
 * - Register firiem inštalácie v tabuľke prenota_tenants: skratka, meno, vlastník, stav, plán a dátumy predplatného.
 * - Režim sqlite má register v data/registry.sqlite, režim mysql v tej istej databáze ako firmy.
 * - Tabuľky firiem v MySQL majú predponu t_, preto sa s registrom nebijú.
 * - Firma v stave trial dostane trial_ends_at = vytvorenie + počet dní skúšobnej doby (predvolene 30).
 * - Zmena stavu (napr. trial → active) mení len riadok registra; údaje firmy ostávajú na mieste.
 * - Dátumy sú v UTC; hodiny dodá volajúci (testy s pevným časom).
 * - Stĺpce status_since, delete_at a notices (F10b) doplní install() aj do staršej tabuľky.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Port\Clock;
use Prenota\Core\Port\Connection;

final class Registry
{
    public const TABLE = 'tenants';

    /**
     * Stĺpce pridané v F10b (doplnia sa do tabuľky z F10a).
     */
    private const ADDED = [
        'status_since' => 'DATETIME NULL',
        'delete_at'    => 'DATETIME NULL',
        'notices'      => "VARCHAR(190) NOT NULL DEFAULT ''",
    ];

    /**
     * Stĺpce, ktoré smie zmeniť update().
     */
    private const FIELDS = ['status', 'plan', 'trial_ends_at', 'paid_until', 'status_since', 'delete_at', 'notices'];

    public function __construct(private Connection $db, private Clock $clock)
    {
    }

    /**
     * Vytvorí tabuľku registra, ak ešte nie je.
     *
     * @param string $charset Znaková sada a triedenie MySQL.
     */
    public function install(string $charset = ''): void
    {
        $t      = $this->db->table(self::TABLE);
        $sqlite = 'sqlite' === $this->db->dialect()->name();
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS ' . $t . ' (
            slug VARCHAR(31) NOT NULL PRIMARY KEY,
            name VARCHAR(190) NOT NULL,
            owner_email VARCHAR(190) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT \'active\',
            plan VARCHAR(40) NOT NULL DEFAULT \'\',
            locale VARCHAR(20) NOT NULL DEFAULT \'\',
            timezone VARCHAR(64) NOT NULL DEFAULT \'\',
            trial_ends_at DATETIME NULL,
            paid_until DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            status_since DATETIME NULL,
            delete_at DATETIME NULL,
            notices VARCHAR(190) NOT NULL DEFAULT \'\''
            . ($sqlite ? '' : ', KEY status (status)') . ')' . ($sqlite ? '' : ' ' . $charset)
        );
        if ($sqlite) {
            $this->db->execute('CREATE INDEX IF NOT EXISTS ' . $t . '_status ON ' . $t . ' (status)');
        }
        $have = $sqlite
            ? array_map(static fn (array $c): string => (string) $c['name'], $this->db->select("PRAGMA table_info($t)"))
            : $this->db->column('SHOW COLUMNS FROM ' . $t);
        foreach (self::ADDED as $column => $ddl) {
            if (!in_array($column, $have, true)) {
                $this->db->execute('ALTER TABLE ' . $t . ' ADD COLUMN ' . $column . ' ' . $ddl);
            }
        }
    }

    /**
     * Zapíše novú firmu.
     *
     * @param int $trialDays Dĺžka skúšobnej doby pri stave trial.
     * @throws \InvalidArgumentException Pri zlom slugu, stave, e-maile alebo existujúcej firme.
     */
    public function create(
        string $slug,
        string $name,
        string $ownerEmail,
        string $status = Tenant::ACTIVE,
        int $trialDays = Tenant::TRIAL_DAYS,
        string $plan = '',
        string $locale = '',
        string $timezone = ''
    ): Tenant {
        Slug::check($slug);
        $this->checkStatus($status);
        $name = trim($name);
        if ('' === $name || strlen($name) > 190) {
            throw new \InvalidArgumentException('The business name is required (at most 190 bytes).');
        }
        if (false === filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Invalid owner e-mail address.');
        }
        if ($trialDays < 1 || $trialDays > 365) {
            throw new \InvalidArgumentException('Trial days must be 1-365.');
        }
        if (null !== $this->get($slug)) {
            throw new \InvalidArgumentException('The tenant "' . $slug . '" already exists.');
        }
        $now = $this->clock->now();
        $row = [
            'slug'          => $slug,
            'name'          => $name,
            'owner_email'   => strtolower(trim($ownerEmail)),
            'status'        => $status,
            'plan'          => substr(trim($plan), 0, 40),
            'locale'        => $locale,
            'timezone'      => $timezone,
            'trial_ends_at' => Tenant::TRIAL === $status ? self::utc($now + $trialDays * 86400) : null,
            'paid_until'    => null,
            'created_at'    => self::utc($now),
            'updated_at'    => self::utc($now),
            'status_since'  => self::utc($now),
            'delete_at'     => null,
            'notices'       => '',
        ];
        try {
            $this->db->insert(self::TABLE, $row);
        } catch (\RuntimeException $e) {
            // Súbežné vytvorenie tej istej firmy: kľúč slug vyhrá prvý zápis.
            throw new \InvalidArgumentException('The tenant "' . $slug . '" already exists.');
        }
        return Tenant::fromRow($row);
    }

    /**
     * Firma podľa skratky, alebo null (aj pri neplatnej skratke).
     */
    public function get(string $slug): ?Tenant
    {
        if (!Slug::valid($slug)) {
            return null;
        }
        $row = $this->db->row('SELECT * FROM ' . $this->db->table(self::TABLE) . ' WHERE slug = ?', [$slug]);
        return null === $row ? null : Tenant::fromRow($row);
    }

    /**
     * Firmy zoradené podľa skratky, voliteľne len v jednom stave.
     *
     * @return list<Tenant>
     * @throws \InvalidArgumentException Pri neznámom stave.
     */
    public function all(string $status = ''): array
    {
        $sql    = 'SELECT * FROM ' . $this->db->table(self::TABLE);
        $params = [];
        if ('' !== $status) {
            $this->checkStatus($status);
            $sql     .= ' WHERE status = ?';
            $params[] = $status;
        }
        return array_map([Tenant::class, 'fromRow'], $this->db->select($sql . ' ORDER BY slug', $params));
    }

    /**
     * Zmení stav firmy a voliteľne dátum zaplatenia a plán; pri zmene stavu zapíše status_since.
     *
     * @throws \InvalidArgumentException Pri neznámom stave alebo firme.
     */
    public function setStatus(string $slug, string $status, ?string $paidUntil = null, ?string $plan = null): Tenant
    {
        $row = ['status' => $status];
        if (null !== $paidUntil) {
            $row['paid_until'] = $paidUntil;
        }
        if (null !== $plan) {
            $row['plan'] = $plan;
        }
        return $this->update($slug, $row);
    }

    /**
     * Zmení stĺpce firmy (stav, plán, dátumy, upozornenia); pri zmene stavu zapíše status_since.
     *
     * @param array<string,string|list<string>|null> $changes Stĺpec => hodnota; notices ako zoznam kľúčov.
     * @throws \InvalidArgumentException Pri neznámom stĺpci, stave, dátume alebo firme.
     */
    public function update(string $slug, array $changes): Tenant
    {
        $old = $this->get($slug);
        if (null === $old) {
            throw new \InvalidArgumentException('Unknown tenant "' . $slug . '".');
        }
        $row = [];
        foreach ($changes as $col => $value) {
            if (!in_array($col, self::FIELDS, true)) {
                throw new \InvalidArgumentException('Unknown registry column ' . $col . '.');
            }
            if ('notices' === $col) {
                $keys  = is_array($value) ? $value : [];
                $value = substr(implode(',', array_values(array_unique(array_filter($keys)))), 0, 190);
            } elseif (is_array($value)) {
                throw new \InvalidArgumentException('Invalid value for ' . $col . '.');
            }
            if ('status' === $col) {
                $this->checkStatus((string) $value);
            } elseif ('plan' === $col) {
                $value = substr(trim((string) $value), 0, 40);
            } elseif ('notices' !== $col && null !== $value && null === Tenant::ts($value)) {
                throw new \InvalidArgumentException('Invalid date for ' . $col . ' (Y-m-d H:i:s UTC).');
            }
            $row[$col] = $value;
        }
        $now               = self::utc($this->clock->now());
        $row['updated_at'] = $now;
        if (isset($row['status']) && $row['status'] !== $old->status && !array_key_exists('status_since', $row)) {
            $row['status_since'] = $now;
        }
        $this->db->update(self::TABLE, $row, ['slug' => $slug]);
        $tenant = $this->get($slug);
        if (null === $tenant) {
            throw new \LogicException('Tenant disappeared.');
        }
        return $tenant;
    }

    /**
     * Odstráni firmu z registra (údaje firmy ostanú).
     */
    public function remove(string $slug): void
    {
        $this->db->delete(self::TABLE, ['slug' => $slug]);
    }

    private function checkStatus(string $status): void
    {
        if (!in_array($status, Tenant::STATUSES, true)) {
            throw new \InvalidArgumentException('Unknown status: use ' . implode(', ', Tenant::STATUSES) . '.');
        }
    }

    private static function utc(int $ts): string
    {
        return Tenant::utc($ts);
    }
}
