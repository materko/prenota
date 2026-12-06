<?php

/**
 * - Chyba domény: kód, preložená správa pre používateľa, stav HTTP a doplnkové údaje.
 * - Stav null znamená, že chyba stav nemá (WordPress REST potom vráti 500, rovnako ako predtým).
 * - Vrstva ju prevedie na svoj typ chyby (napr. chyba REST s rovnakým kódom a stavom).
 */

declare(strict_types=1);

namespace Prenota\Core;

final class DomainError extends \RuntimeException
{
    /**
     * @param array<string,mixed> $data Doplnkové údaje (napr. pole formulára).
     */
    public function __construct(
        private string $errorCode,
        string $message,
        private ?int $status = null,
        private array $data = []
    ) {
        parent::__construct($message);
    }

    /**
     * Kód chyby, napr. rzv_coupon.
     */
    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function status(): ?int
    {
        return $this->status;
    }

    /**
     * @return array<string,mixed>
     */
    public function data(): array
    {
        return $this->data;
    }
}
