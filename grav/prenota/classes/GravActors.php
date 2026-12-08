<?php

/**
 * - Kto volá jadro v Grave: prihlásený účet Grav podľa oprávnení prenota.* (permissions.yaml) alebo hosť.
 * - Správca je účet s oprávnením admin.super, api.super (správca admin2) alebo prenota.manage.
 * - Nastavenia firmy a synchronizáciu kalendárov smie meniť admin.super, api.super alebo prenota.settings.
 * - Pracovník je účet s prenota.calendar, ktorý je vo formulári pracovníka vybraný ako používateľ (workers.user_id).
 * - Číslo používateľa je ID účtu z GravAccounts; správca ho dostane pri prvom prihlásení.
 * - Pri požiadavke REST bez platného tokenu relácie je aj prihlásený účet hosť (ako vo WordPresse bez nonce).
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Prenota\Core\Auth\Actor;
use Prenota\Core\Kernel;
use Prenota\Core\Port\ActorProvider;
use Prenota\Core\Storage\Repository\WorkerRepository;

final class GravActors implements ActorProvider
{
    private ?Actor $actor = null;

    private bool $trusted = true;

    public function __construct(private Grav $grav, private GravAccounts $accounts)
    {
    }

    public function current(): Actor
    {
        if (!$this->trusted) {
            return Actor::guest();
        }
        return $this->actor ??= $this->account() ?? Actor::guest();
    }

    /**
     * Či platí rola účtu (false pri požiadavke REST bez platného tokenu relácie).
     */
    public function trust(bool $trusted): void
    {
        $this->trusted = $trusted;
    }

    /**
     * Či je prihlásený účet Grav (rozlíši odpoveď 401 a 403).
     */
    public function loggedIn(): bool
    {
        return null !== $this->user();
    }

    /**
     * Meno prihláseného účtu, alebo prázdny reťazec.
     */
    public function username(): string
    {
        $user = $this->user();
        return null === $user ? '' : (string) $user->get('username');
    }

    /**
     * Či má prihlásený účet oprávnenie (presne true, nie null ani false).
     */
    public function allows(string $action): bool
    {
        $user = $this->user();
        return null !== $user && true === $user->authorize($action);
    }

    /**
     * Rola prihláseného účtu Grav, alebo null.
     */
    private function account(): ?Actor
    {
        $name = $this->username();
        if ('' === $name) {
            return null;
        }
        $super    = $this->allows('admin.super') || $this->allows('api.super');
        $settings = $super || $this->allows('prenota.settings');
        if ($super || $this->allows('prenota.manage')) {
            return Actor::manager($this->accounts->id($name, true))->withSettings($settings);
        }
        $uid = $this->accounts->id($name);
        if ($uid > 0 && $this->allows('prenota.calendar')) {
            $worker = Kernel::instance()->repo(WorkerRepository::class)->activeIdByUserId($uid);
            if ($worker > 0) {
                return Actor::worker($worker, $uid)->withSettings($settings);
            }
        }
        return Actor::guest($uid)->withSettings($settings);
    }

    /**
     * Prihlásený účet Grav, alebo null.
     */
    private function user(): ?UserInterface
    {
        if (!isset($this->grav['user'])) {
            return null;
        }
        $user = $this->grav['user'];
        return $user instanceof UserInterface && !empty($user->authenticated) ? $user : null;
    }
}
