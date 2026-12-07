<?php

/**
 * - Odpoveď trasy API, keď nestačí vrátiť pole: iný stav HTTP, presmerovanie alebo hlavičky.
 * - Obsluha trasy vráti pole (JSON so stavom 200) alebo Response. Chybu hodí ako DomainError.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

final class Response
{
    /**
     * @param array<string,string> $headers Hlavičky.
     */
    private function __construct(
        private int $status,
        private mixed $data,
        private array $headers = [],
        private string $redirect = ''
    ) {
    }

    /**
     * Údaje ako JSON.
     *
     * @param array<string,string> $headers Hlavičky.
     */
    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        return new self($status, $data, $headers);
    }

    /**
     * Presmerovanie na adresu (predvolene 303, aj na cudzí web, napr. Stripe Checkout).
     */
    public static function redirect(string $url, int $status = 303): self
    {
        return new self($status, null, ['Location' => $url], $url);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function data(): mixed
    {
        return $this->data;
    }

    /**
     * @return array<string,string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * Cieľ presmerovania, prázdny reťazec, ak odpoveď nepresmeruje.
     */
    public function redirectUrl(): string
    {
        return $this->redirect;
    }
}
