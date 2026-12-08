<?php

/**
 * - Register firiem inštalácie v tabuľke prenota_tenants: skratka, meno, vlastník, stav, plán a dátumy predplatného.
 * - Režim sqlite má register v data/registry.sqlite, režim mysql v tej istej databáze ako firmy.
 * - Tabuľky firiem v MySQL majú predponu t_, preto sa s registrom nebijú.
 * - Firma v stave trial dostane trial_ends_at = vytvorenie + počet dní skúšobnej doby (predvolene 30).
 * - Zmena stavu (napr. trial → active) mení len riadok registra; údaje firmy ostávajú na mieste.
 * - Dátumy sú v UTC; hodiny dodá volajúci (testy s pevným časom).
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Port\Clock;
use Prenota\Core\Port\Connection;

final class Registry
{
    public const TABLE = 'tenants';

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
            updated_at DATETIME NOT NULL'
            . ($sqlite ? '' : ', KEY status (status)') . ')' . ($sqlite ? '' : ' ' . $charset)
        );
        if ($sqlite) {
            $this->db->execute('CREATE INDEX IF NOT EXISTS ' . $t . '_status ON ' . $t . ' (status)');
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
     * Zmení stav firmy a voliteľne dátum zaplatenia (F10b: koniec skúšobnej doby, platby).
     *
     * @throws \InvalidArgumentException Pri neznámom stave alebo firme.
     */
    public function setStatus(string $slug, string $status, ?string $paidUntil = null, ?string $plan = null): Tenant
    {
        $this->checkStatus($status);
        if (null === $this->get($slug)) {
            throw new \InvalidArgumentException('Unknown tenant "' . $slug . '".');
        }
        $row = ['status' => $status, 'updated_at' => self::utc($this->clock->now())];
        if (null !== $paidUntil) {
            $row['paid_until'] = $paidUntil;
        }
        if (null !== $plan) {
            $row['plan'] = substr(trim($plan), 0, 40);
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
        return gmdate('Y-m-d H:i:s', $ts);
    }
}
