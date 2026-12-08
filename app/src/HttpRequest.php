<?php

/**
 * - Požiadavka HTTP pre app: metóda, cesta, parametre, telo, hlavičky, cookies, adresa klienta a hostiteľ.
 * - fromGlobals() ju zostaví z $_SERVER, $_GET, $_POST a $_COOKIE; testy ju zostavia priamo.
 * - Adresa klienta je REMOTE_ADDR (obmedzenie pokusov), ako vo WordPresse.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Api\Dispatcher;
use Prenota\Core\Api\Request;

final class HttpRequest
{
    /**
     * @param array<string,mixed>  $query
     * @param array<string,mixed>  $post
     * @param array<string,string> $headers
     * @param array<string,mixed>  $cookies
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $post = [],
        public string $body = '',
        public array $headers = [],
        public array $cookies = [],
        public string $ip = '',
        public string $host = ''
    ) {
        $this->method = strtoupper($method);
    }

    public static function fromGlobals(): self
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        /** @var array<string,mixed> $get */
        $get = $_GET;
        /** @var array<string,mixed> $post */
        $post = $_POST;
        /** @var array<string,mixed> $cookies */
        $cookies = $_COOKIE;
        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            '' !== $path ? $path : '/',
            $get,
            $post,
            (string) file_get_contents('php://input'),
            Dispatcher::headers($_SERVER),
            $cookies,
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            (string) ($_SERVER['HTTP_HOST'] ?? '')
        );
    }

    /**
     * Textový parameter z formulára alebo adresy ('' pri chýbajúcom alebo inom ako texte).
     */
    public function param(string $name): string
    {
        $value = $this->post[$name] ?? $this->query[$name] ?? '';
        return is_string($value) ? $value : '';
    }

    /**
     * Požiadavka jadra (obmedzenie pokusov podľa adresy klienta).
     */
    public function core(): Request
    {
        return new Request($this->method, $this->path, [], null, $this->headers, '', $this->ip);
    }
}
