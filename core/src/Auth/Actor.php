<?php

/**
 * - Kto volá jadro: správca, pracovník s ID alebo hosť.
 * - Hosť je verejnosť aj prihlásený používateľ bez prístupu k rezerváciám.
 * - userId() je ID prihláseného používateľa systému (0 = neprihlásený).
 * - workerId() vracia rovnaké hodnoty ako Access::worker_id() pluginu: 0 správca, kladné ID pracovník, -1 hosť.
 * - settings() hovorí, či smie meniť nastavenia firmy (predvolene len správca).
 * - Vrstva prístup k nastaveniam určí cez withSettings().
 */

declare(strict_types=1);

namespace Prenota\Core\Auth;

final class Actor
{
    public const MANAGER = 'manager';
    public const WORKER  = 'worker';
    public const GUEST   = 'guest';

    private ?bool $settings = null;

    private function __construct(private string $role, private int $worker, private int $user = 0)
    {
    }

    public static function manager(int $userId = 0): self
    {
        return new self(self::MANAGER, 0, $userId);
    }

    public static function worker(int $workerId, int $userId = 0): self
    {
        if ($workerId <= 0) {
            throw new \InvalidArgumentException('Worker ID must be positive.');
        }
        return new self(self::WORKER, $workerId, $userId);
    }

    public static function guest(int $userId = 0): self
    {
        return new self(self::GUEST, -1, $userId);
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
     * ID prihláseného používateľa systému, 0 = neprihlásený.
     */
    public function userId(): int
    {
        return $this->user;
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

    /**
     * Či smie meniť nastavenia firmy (vo WordPresse oprávnenie manage_options).
     */
    public function settings(): bool
    {
        return $this->settings ?? $this->isManager();
    }

    /**
     * Kópia s výslovne určeným prístupom k nastaveniam.
     */
    public function withSettings(bool $allowed): self
    {
        $copy           = clone $this;
        $copy->settings = $allowed;
        return $copy;
    }
}
