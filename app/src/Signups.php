<?php

/**
 * - Čakajúce registrácie firiem v tabuľke prenota_signups (v databáze registra).
 * - Registrácia čaká na overenie e-mailu; firma vznikne až po otvorení odkazu (Provisioner).
 * - Odkaz má náhodný token; v databáze je len jeho SHA-256 a token platí 24 hodín (signup.token_hours) a raz.
 * - Heslo vlastníka je v tabuľke len ako password_hash a po overení sa zmaže.
 * - Po overení vznikne jednorazový token prihlásenia (2 minúty), ktorý prihlási vlastníka na subdoméne firmy.
 * - Opätovné poslanie odkazu je najviac MAX_SENDS krát a najskôr po RESEND_GAP sekundách.
 * - purge() zmaže neoverené registrácie po platnosti a overené po hodine.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Port\Clock;
use Prenota\Core\Port\Connection;

final class Signups
{
    public const TABLE = 'signups';

    /**
     * Najviac poslaných odkazov na jednu registráciu.
     */
    public const MAX_SENDS = 5;

    /**
     * Najkratší čas medzi dvoma odkazmi v sekundách.
     */
    public const RESEND_GAP = 60;

    /**
     * Platnosť tokenu prihlásenia po overení v sekundách.
     */
    public const LOGIN_TTL = 120;

    public function __construct(private Connection $db, private Clock $clock, private int $ttlHours = 24)
    {
    }

    /**
     * Vytvorí tabuľku, ak ešte nie je.
     */
    public function install(string $charset = ''): void
    {
        $t      = $this->db->table(self::TABLE);
        $sqlite = 'sqlite' === $this->db->dialect()->name();
        $id     = $sqlite
            ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS ' . $t . ' (' . $id . ',
            slug VARCHAR(31) NOT NULL,
            business_name VARCHAR(190) NOT NULL,
            owner_name VARCHAR(190) NOT NULL,
            email VARCHAR(190) NOT NULL,
            password_hash VARCHAR(255) NOT NULL DEFAULT \'\',
            locale VARCHAR(20) NOT NULL DEFAULT \'\',
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            sends INT NOT NULL DEFAULT 1,
            last_sent_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL,
            verified_at DATETIME NULL,
            login_hash CHAR(64) NULL,
            login_expires_at DATETIME NULL'
            . ($sqlite ? '' : ', UNIQUE KEY token_hash (token_hash), KEY email (email)') . ')'
            . ($sqlite ? '' : ' ' . $charset)
        );
        if ($sqlite) {
            $this->db->execute('CREATE UNIQUE INDEX IF NOT EXISTS ' . $t . '_token ON ' . $t . ' (token_hash)');
            $this->db->execute('CREATE INDEX IF NOT EXISTS ' . $t . '_email ON ' . $t . ' (email)');
        }
    }

    /**
     * Zapíše registráciu (alebo obnoví neoverenú registráciu toho istého e-mailu a slugu) a vráti token odkazu.
     *
     * @param string $passwordHash Výsledok password_hash().
     */
    public function start(
        string $slug,
        string $business,
        string $owner,
        string $email,
        string $passwordHash,
        string $locale = ''
    ): string {
        $token = bin2hex(random_bytes(32));
        $now   = $this->clock->now();
        $row   = [
            'slug'          => Slug::check($slug),
            'business_name' => $business,
            'owner_name'    => $owner,
            'email'         => strtolower(trim($email)),
            'password_hash' => $passwordHash,
            'locale'        => $locale,
            'token_hash'    => hash('sha256', $token),
            'expires_at'    => Tenant::utc($now + $this->ttlHours * 3600),
            'last_sent_at'  => Tenant::utc($now),
        ];
        $old = $this->db->row(
            'SELECT id FROM ' . $this->db->table(self::TABLE)
            . ' WHERE email = ? AND slug = ? AND verified_at IS NULL ORDER BY id DESC LIMIT 1',
            [$row['email'], $slug]
        );
        if (null !== $old) {
            $this->db->update(self::TABLE, $row + ['sends' => 1], ['id' => (int) $old['id']]);
        } else {
            $this->db->insert(self::TABLE, $row + ['sends' => 1, 'created_at' => Tenant::utc($now)]);
        }
        return $token;
    }

    /**
     * Nový token pre poslednú neoverenú platnú registráciu e-mailu, alebo null (žiadna alebo limit).
     *
     * @return array{token:string,row:array<string,mixed>}|null
     */
    public function resend(string $email): ?array
    {
        $now = $this->clock->now();
        $row = $this->db->row(
            'SELECT * FROM ' . $this->db->table(self::TABLE)
            . ' WHERE email = ? AND verified_at IS NULL AND expires_at > ? ORDER BY id DESC LIMIT 1',
            [strtolower(trim($email)), Tenant::utc($now)]
        );
        if (null === $row || (int) $row['sends'] >= self::MAX_SENDS) {
            return null;
        }
        if ((Tenant::ts((string) $row['last_sent_at']) ?? 0) > $now - self::RESEND_GAP) {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        $this->db->update(self::TABLE, [
            'token_hash'   => hash('sha256', $token),
            'sends'        => (int) $row['sends'] + 1,
            'last_sent_at' => Tenant::utc($now),
        ], ['id' => (int) $row['id']]);
        $fresh = $this->db->row('SELECT * FROM ' . $this->db->table(self::TABLE) . ' WHERE id = ?', [(int) $row['id']]);
        return null === $fresh ? null : ['token' => $token, 'row' => $fresh];
    }

    /**
     * Stav tokenu odkazu: 'valid' (s riadkom), 'used', 'expired' alebo 'invalid'.
     *
     * @return array{0:string,1:array<string,mixed>|null}
     */
    public function check(string $token): array
    {
        if (1 !== preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return ['invalid', null];
        }
        $hash = hash('sha256', $token);
        $row  = $this->db->row('SELECT * FROM ' . $this->db->table(self::TABLE) . ' WHERE token_hash = ?', [$hash]);
        if (null === $row || !hash_equals((string) $row['token_hash'], $hash)) {
            return ['invalid', null];
        }
        if (null !== $row['verified_at'] && '' !== (string) $row['verified_at']) {
            return ['used', $row];
        }
        if ((Tenant::ts((string) $row['expires_at']) ?? 0) <= $this->clock->now()) {
            return ['expired', $row];
        }
        return ['valid', $row];
    }

    /**
     * Označí registráciu za overenú (jeden raz) a vráti token prihlásenia, alebo null, ak ju už overil iný proces.
     */
    public function claim(int $id): ?string
    {
        $now   = $this->clock->now();
        $login = bin2hex(random_bytes(32));
        $n     = $this->db->execute(
            'UPDATE ' . $this->db->table(self::TABLE) . ' SET verified_at = ?, login_hash = ?, login_expires_at = ?'
            . ' WHERE id = ? AND verified_at IS NULL',
            [Tenant::utc($now), hash('sha256', $login), Tenant::utc($now + self::LOGIN_TTL), $id]
        );
        return 1 === $n ? $login : null;
    }

    /**
     * Po založení firmy zmaže hash hesla z registrácie.
     */
    public function forgetPassword(int $id): void
    {
        $this->db->update(self::TABLE, ['password_hash' => ''], ['id' => $id]);
    }

    /**
     * Vráti registráciu späť na neoverenú (založenie firmy zlyhalo), aby sa dala skúsiť znova.
     */
    public function release(int $id): void
    {
        $this->db->update(self::TABLE, ['verified_at' => null, 'login_hash' => null, 'login_expires_at' => null], [
            'id' => $id,
        ]);
    }

    /**
     * Použije token prihlásenia firmy (raz, do LOGIN_TTL) a vráti e-mail vlastníka, alebo null.
     */
    public function takeLogin(string $slug, string $token): ?string
    {
        if (1 !== preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $row  = $this->db->row(
            'SELECT * FROM ' . $this->db->table(self::TABLE) . ' WHERE login_hash = ? AND slug = ?',
            [$hash, $slug]
        );
        if (null === $row || !hash_equals((string) $row['login_hash'], $hash)) {
            return null;
        }
        $n = $this->db->execute(
            'UPDATE ' . $this->db->table(self::TABLE) . ' SET login_hash = NULL, login_expires_at = NULL'
            . ' WHERE id = ? AND login_hash = ?',
            [(int) $row['id'], $hash]
        );
        $valid = (Tenant::ts((string) $row['login_expires_at']) ?? 0) > $this->clock->now();
        return 1 === $n && $valid ? (string) $row['email'] : null;
    }

    /**
     * Zmaže neoverené registrácie po platnosti a overené registrácie staršie ako hodina; vráti počet.
     *
     * @param bool $dryRun Len spočítať.
     */
    public function purge(bool $dryRun = false): int
    {
        $now   = $this->clock->now();
        $t     = $this->db->table(self::TABLE);
        $where = ' WHERE (verified_at IS NULL AND expires_at <= ?) OR (verified_at IS NOT NULL AND verified_at <= ?)';
        $args  = [Tenant::utc($now), Tenant::utc($now - 3600)];
        if ($dryRun) {
            return (int) $this->db->value('SELECT COUNT(*) FROM ' . $t . $where, $args);
        }
        return $this->db->execute('DELETE FROM ' . $t . $where, $args);
    }
}
