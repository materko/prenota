<?php

/**
 * - Pevný používateľ (testy, príkazy z CLI ako správca).
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Auth\Actor;
use Prenota\Core\Port\ActorProvider;

final class StaticActor implements ActorProvider
{
    public function __construct(private Actor $actor)
    {
    }

    public function current(): Actor
    {
        return $this->actor;
    }

    /**
     * Zmení používateľa.
     */
    public function set(Actor $actor): void
    {
        $this->actor = $actor;
    }
}
