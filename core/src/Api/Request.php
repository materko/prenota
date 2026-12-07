<?php

/**
 * - Požiadavka na trasu API nezávislá od servera (WordPress, Grav, samostatná app).
 * - params() sú všetky parametre spolu: z cesty, z adresy, z formulára a z JSON (ako WP_REST_Request::get_params).
 * - json() je telo JSON alebo null, ak telo nie je JSON objekt.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

final class Request
{
    /**
     * @var array<string,string>
     */
    private array $headers = [];

    /**
     * @param string                    $method  Metóda HTTP (GET, POST, DELETE).
     * @param string                    $route   Trasa bez základu API, napr. /manage/abc.
     * @param array<string,mixed>       $params  Všetky parametre.
     * @param array<string,mixed>|null  $json    Telo JSON.
     * @param array<string,string>      $headers Hlavičky (meno bez ohľadu na veľkosť písmen).
     * @param string                    $body    Surové telo.
     * @param string                    $ip      Adresa klienta.
     */
    public function __construct(
        private string $method,
        private string $route,
        private array $params = [],
        private ?array $json = null,
        array $headers = [],
        private string $body = '',
        private string $ip = ''
    ) {
        foreach ($headers as $name => $value) {
            $this->headers[strtolower(str_replace('_', '-', (string) $name))] = $value;
        }
    }

    public function method(): string
    {
        return strtoupper($this->method);
    }

    public function route(): string
    {
        return $this->route;
    }

    /**
     * Jeden parameter alebo null.
     */
    public function param(string $name): mixed
    {
        return $this->params[$name] ?? null;
    }

    /**
     * @return array<string,mixed>
     */
    public function params(): array
    {
        return $this->params;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function json(): ?array
    {
        return $this->json;
    }

    /**
     * Údaje formulára: telo JSON, ak nie je prázdne, inak všetky parametre (ako get_json_params() ?: get_params()).
     *
     * @return array<string,mixed>
     */
    public function input(): array
    {
        return $this->json ?: $this->params;
    }

    /**
     * Hlavička podľa mena (napr. stripe-signature), prázdny reťazec, ak chýba.
     */
    public function header(string $name): string
    {
        return $this->headers[strtolower(str_replace('_', '-', $name))] ?? '';
    }

    public function body(): string
    {
        return $this->body;
    }

    public function ip(): string
    {
        return $this->ip;
    }

    /**
     * Kópia s ďalšími parametrami (napr. z cesty po zhode trasy).
     *
     * @param array<string,mixed> $params Parametre, ktoré prepíšu existujúce.
     */
    public function withParams(array $params): self
    {
        $copy         = clone $this;
        $copy->params = $params + $this->params;
        return $copy;
    }
}
