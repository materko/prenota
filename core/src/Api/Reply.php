<?php

/**
 * - Hotová odpoveď HTTP z Dispatcher: stav, hlavičky a telo na odoslanie.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

final class Reply
{
    /**
     * @param array<string,string> $headers Hlavičky.
     */
    public function __construct(private int $status, private array $headers, private string $body)
    {
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * @return array<string,string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function body(): string
    {
        return $this->body;
    }
}
