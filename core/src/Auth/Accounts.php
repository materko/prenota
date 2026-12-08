<?php

/**
 * - Účty firmy v samostatnej app (tabuľka app_users): prihlásenie e-mailom a heslom, roly a obnova hesla.
 * - Roly: manager (správca), settings (správca s nastaveniami firmy) a worker (pracovník).
 * - Pracovník je účet s rolou worker, ktorý je vybraný pri aktívnom pracovníkovi (workers.user_id = ID účtu).
 * - Pracovník bez prepojenia a vypnutý účet sú pre jadro hosť.
 * - Heslá sú len ako password_hash; overenie neznámeho e-mailu trvá rovnako dlho ako známeho.
 * - Obnova hesla: náhodný token platí hodinu a jeden raz; v databáze je len jeho SHA-256.
 * - Pozvánka nového účtu je odkaz na nastavenie hesla s dlhšou platnosťou (INVITE_TTL).
 * - Vypnutý účet sa neprihlási a jeho token obnovy prestane platiť.
 */

declare(strict_types=1);

namespace Prenota\Core\Auth;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\AppUserRepository;
use Prenota\Core\Storage\Repository\WorkerRepository;

use function Prenota\Core\__;

final class Accounts
{
    public const MANAGER  = 'manager';
    public const SETTINGS = 'settings';
    public const WORKER   = 'worker';

    /**
     * Najmenšia dĺžka hesla.
     */
    public const MIN_PASSWORD = 10;

    /**
     * Platnosť odkazu na obnovu hesla v sekundách.
     */
    public const RESET_TTL = 3600;

    /**
     * Platnosť odkazu pozvánky (nastavenie hesla nového účtu) v sekundách.
     */
    public const INVITE_TTL = 259200;

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Roly účtov.
     *
     * @return list<string>
     */
    public static function roles(): array
    {
        return [self::MANAGER, self::SETTINGS, self::WORKER];
    }

    /**
     * Vytvorí účet a vráti jeho ID.
     *
     * @throws \InvalidArgumentException Pri zlom e-maile, role alebo existujúcom účte.
     * @throws DomainError              Pri krátkom hesle (rzv_password_short).
     */
    public function create(string $email, string $password, string $role, string $name = ''): int
    {
        $email = self::normalize($email);
        if ('' === $email) {
            throw new \InvalidArgumentException('Invalid e-mail address.');
        }
        if (!in_array($role, self::roles(), true)) {
            throw new \InvalidArgumentException('Unknown role.');
        }
        if (null !== $this->repo()->byEmail($email)) {
            throw new \InvalidArgumentException('An account with this e-mail already exists.');
        }
        self::checkPassword($password);
        $now = $this->k->localNow();
        return $this->repo()->insert([
            'email'         => $email,
            'name'          => trim($name),
            'role'          => $role,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'active'        => 1,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
    }

    /**
     * Účet podľa ID.
     *
     * @return array<string,mixed>|null
     */
    public function find(int $id): ?array
    {
        return $id > 0 ? $this->repo()->find($id) : null;
    }

    /**
     * Účet podľa e-mailu (bez ohľadu na veľkosť písmen), alebo null.
     *
     * @return array<string,mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        $email = self::normalize($email);
        return '' !== $email ? $this->repo()->byEmail($email) : null;
    }

    /**
     * Nastaví hotový hash hesla (registrácia firmy uloží len hash, nie heslo).
     *
     * @throws \InvalidArgumentException Ak reťazec nie je hash z password_hash().
     */
    public function setPasswordHash(int $id, string $hash): void
    {
        if (null === password_get_info($hash)['algo'] || null === $this->find($id)) {
            throw new \InvalidArgumentException('Invalid password hash or account.');
        }
        $this->repo()->update($id, [
            'password_hash' => $hash,
            'reset_hash'    => null,
            'reset_expires' => null,
            'updated_at'    => $this->k->localNow(),
        ]);
    }

    /**
     * Všetky účty bez hesiel.
     *
     * @return list<array<string,mixed>>
     */
    public function all(): array
    {
        return $this->repo()->all();
    }

    /**
     * Aktívny účet pre e-mail a heslo, alebo null.
     *
     * @return array<string,mixed>|null
     */
    public function verify(string $email, string $password): ?array
    {
        $user = $this->repo()->byEmail(self::normalize($email));
        $hash = null !== $user ? (string) $user['password_hash'] : '';
        // Neznámy e-mail overí náhradný hash, aby odpoveď netrvala kratšie.
        $ok = password_verify($password, '' !== $hash ? $hash : self::dummyHash());
        if (null === $user || '' === $hash || !$ok || !(int) $user['active']) {
            return null;
        }
        $row = ['last_login_at' => $this->k->localNow()];
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $row['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }
        $this->repo()->update((int) $user['id'], $row);
        return $user;
    }

    /**
     * Nové heslo účtu.
     *
     * @throws DomainError Pri krátkom hesle.
     */
    public function setPassword(int $id, string $password): void
    {
        self::checkPassword($password);
        $this->repo()->update($id, [
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'reset_hash'    => null,
            'reset_expires' => null,
            'updated_at'    => $this->k->localNow(),
        ]);
    }

    /**
     * Zapne alebo vypne účet; vypnutie zruší aj odkaz na obnovu hesla.
     *
     * @throws \InvalidArgumentException Pri neznámom účte.
     */
    public function setActive(int $id, bool $active): void
    {
        if (null === $this->find($id)) {
            throw new \InvalidArgumentException('Unknown account.');
        }
        $row = ['active' => $active ? 1 : 0, 'updated_at' => $this->k->localNow()];
        if (!$active) {
            $row['reset_hash']    = null;
            $row['reset_expires'] = null;
        }
        $this->repo()->update($id, $row);
    }

    /**
     * Začne obnovu hesla: vráti [ID účtu, token] pre aktívny účet, inak null.
     *
     * @param int $ttl Platnosť odkazu v sekundách (RESET_TTL, pri pozvánke INVITE_TTL).
     * @return array{0:int,1:string}|null
     */
    public function startReset(string $email, int $ttl = self::RESET_TTL): ?array
    {
        $user = $this->repo()->byEmail(self::normalize($email));
        if (null === $user || !(int) $user['active']) {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        $this->repo()->update((int) $user['id'], [
            'reset_hash'    => hash('sha256', $token),
            'reset_expires' => $this->k->localTime($this->k->clock()->now() + max(60, $ttl)),
        ]);
        return [(int) $user['id'], $token];
    }

    /**
     * Či token obnovy patrí účtu a ešte platí.
     */
    public function checkReset(int $id, string $token): bool
    {
        $user = $this->find($id);
        if (null === $user || '' === $token || empty($user['reset_hash']) || !(int) $user['active']) {
            return false;
        }
        $until = (string) $user['reset_expires'];
        return hash_equals((string) $user['reset_hash'], hash('sha256', $token))
            && '' !== $until && $until > $this->k->localNow();
    }

    /**
     * Dokončí obnovu: nastaví heslo a zruší token. Vráti false pri neplatnom tokene.
     *
     * @throws DomainError Pri krátkom hesle.
     */
    public function finishReset(int $id, string $token, string $password): bool
    {
        if (!$this->checkReset($id, $token)) {
            return false;
        }
        $this->setPassword($id, $password);
        return true;
    }

    /**
     * Rola účtu pre jadro.
     *
     * @param array<string,mixed>|null $user Riadok účtu.
     */
    public function actor(?array $user): Actor
    {
        if (null === $user || !(int) $user['active']) {
            return Actor::guest();
        }
        $id   = (int) $user['id'];
        $role = (string) $user['role'];
        if (self::SETTINGS === $role || self::MANAGER === $role) {
            return Actor::manager($id)->withSettings(self::SETTINGS === $role);
        }
        if (self::WORKER === $role) {
            $worker = $this->k->repo(WorkerRepository::class)->activeIdByUserId($id);
            if ($worker > 0) {
                return Actor::worker($worker, $id)->withSettings(false);
            }
        }
        return Actor::guest($id)->withSettings(false);
    }

    /**
     * Účty na priradenie k pracovníkovi: ID => „meno (e-mail)“.
     *
     * @return array<int,string>
     */
    public function options(): array
    {
        $out = [];
        foreach ($this->all() as $u) {
            $name                 = trim((string) $u['name']);
            $out[(int) $u['id']] = ('' !== $name ? $name : (string) $u['email']) . ' (' . $u['email'] . ')';
        }
        return $out;
    }

    /**
     * E-mail malými písmenami, alebo prázdny reťazec pri neplatnej adrese.
     */
    public static function normalize(string $email): string
    {
        $email = strtolower(trim($email));
        return false !== filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    }

    /**
     * @throws DomainError Kód rzv_password_short, ak je heslo kratšie ako MIN_PASSWORD.
     */
    public static function checkPassword(string $password): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            throw new DomainError(
                'rzv_password_short',
                /* translators: %d: minimal number of characters */
                sprintf(__('The password must have at least %d characters.', 'rezervacie'), self::MIN_PASSWORD),
                400
            );
        }
    }

    private static function dummyHash(): string
    {
        static $hash = null;
        return $hash ??= password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
    }

    private function repo(): AppUserRepository
    {
        return $this->k->repo(AppUserRepository::class);
    }
}
