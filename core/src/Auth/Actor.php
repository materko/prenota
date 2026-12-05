<?php

/**
 * - Kto volá jadro: správca, pracovník s ID alebo hosť.
 * - Hosť je verejnosť aj prihlásený používateľ bez prístupu k rezerváciám.
 * - workerId() vracia rovnaké hodnoty ako Access::worker_id() pluginu: 0 správca, kladné ID pracovník, -1 hosť.
 */

declare(strict_types=1);

namespace Prenota\Core\Auth;

final class Actor
{
    public const MANAGER = 'manager';
    public const WORKER  = 'worker';
    public const GUEST   = 'guest';

    private function __construct(private string $role, private int $worker)
    {
    }

    public static function manager(): self
    {
        return new self(self::MANAGER, 0);
    }

    public static function worker(int $workerId): self
    {
        if ($workerId <= 0) {
            throw new \InvalidArgumentException('Worker ID must be positive.');
        }
        return new self(self::WORKER, $workerId);
    }

    public static function guest(): self
    {
        return new self(self::GUEST, -1);
    }

    public function role(): string
    {
        return $this->role;
    }

    public function isManager(): bool
    {
        return self::MANAGER === $this->role;
    }

    public function isWorker(): bool
    {
        return self::WORKER === $this->role;
    }

    /**
     * 0 správca, kladné ID pracovník, -1 hosť.
     */
    public function workerId(): int
    {
        return $this->worker;
    }

    /**
     * Či smie otvoriť kalendár (správca alebo pracovník).
     */
    public function calendar(): bool
    {
        return $this->worker >= 0;
    }
}
