<?php

/**
 * - Kto volá jadro v Grave.
 * - F9a: každý návštevník je hosť (Actor::guest), aj prihlásený účet Grav; trasy správy preto vrátia 401 alebo 403.
 * - Priradenie účtov Grav k rolám správca a pracovník príde v F9b (metóda account()).
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Prenota\Core\Auth\Actor;
use Prenota\Core\Port\ActorProvider;

final class GravActors implements ActorProvider
{
    public function __construct(private Grav $grav)
    {
    }

    public function current(): Actor
    {
        return $this->account() ?? Actor::guest();
    }

    /**
     * Či je prihlásený účet Grav (rozlíši odpoveď 401 a 403).
     */
    public function loggedIn(): bool
    {
        if (!isset($this->grav['user'])) {
            return false;
        }
        $user = $this->grav['user'];
        return is_object($user) && !empty($user->authenticated);
    }

    /**
     * Rola prihláseného účtu Grav; v F9a žiadna.
     */
    private function account(): ?Actor // @phpstan-ignore return.unusedType (F9b vráti rolu účtu.)
    {
        return null;
    }
}
