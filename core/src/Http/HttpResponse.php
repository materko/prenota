<?php

/**
 * - Odpoveď na požiadavku HTTP.
 * - Mená hlavičiek sú malými písmenami. Pri opakovanej hlavičke ostáva posledná hodnota.
 */

declare(strict_types=1);

namespace Prenota\Core\Http;

final class HttpResponse
{
    /**
     * @var array<string,string>
     */
    public array $headers = [];

    /**
     * @param array<string,string> $headers Hlavičky odpovede.
     */
    public function __construct(public int $status, public string $body, array $headers = [])
    {
        foreach ($headers as $name => $value) {
            $this->headers[strtolower($name)] = $value;
        }
    }

    /**
     * Hodnota hlavičky alebo prázdny reťazec.
     */
    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /**
     * Telo ako JSON; null, ak telo nie je platný JSON.
     *
     * @return mixed
     */
    public function json(): mixed
    {
        return json_decode($this->body, true);
    }

    /**
     * Či je stav 2xx.
     */
    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
