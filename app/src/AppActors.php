<?php

/**
 * - Kto volá jadro v app: prihlásený účet firmy (Auth\Accounts) podľa relácie, alebo hosť.
 * - Roly: settings a manager sú správca (settings smie meniť nastavenia), worker je pracovník s workers.user_id.
 * - Pri požiadavke REST bez platného tokenu relácie je aj prihlásený účet hosť (ako vo WordPresse bez nonce).
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Auth\Accounts;
use Prenota\Core\Auth\Actor;
use Prenota\Core\Kernel;
use Prenota\Core\Port\ActorProvider;

final class AppActors implements ActorProvider
{
    /**
     * @var array<string,mixed>|null
     */
    private ?array $user = null;

    private ?Actor $actor = null;

    private bool $trusted = true;

    private ?Kernel $kernel = null;

    public function attach(Kernel $kernel): void
    {
        $this->kernel = $kernel;
    }

    public function current(): Actor
    {
        if (!$this->trusted || null === $this->user || null === $this->kernel) {
            return Actor::guest();
        }
        return $this->actor ??= $this->kernel->get(Accounts::class)->actor($this->user);
    }

    /**
     * Prihlásený účet (riadok app_users) pre túto požiadavku, alebo null.
     *
     * @param array<string,mixed>|null $user
     */
    public function signIn(?array $user): void
    {
        $this->user  = null !== $user && (int) $user['active'] ? $user : null;
        $this->actor = null;
    }

    /**
     * Či platí rola účtu (false pri požiadavke REST bez platného tokenu relácie).
     */
    public function trust(bool $trusted): void
    {
        $this->trusted = $trusted;
    }

    public function loggedIn(): bool
    {
        return null !== $this->user;
    }

    /**
     * E-mail prihláseného účtu (meno účtu pre token relácie), alebo prázdny reťazec.
     */
    public function username(): string
    {
        return null === $this->user ? '' : (string) $this->user['email'];
    }

    public function userId(): int
    {
        return null === $this->user ? 0 : (int) $this->user['id'];
    }
}
