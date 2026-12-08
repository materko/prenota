<?php

/**
 * - Obslúži požiadavku HTTP na trasu API rzv/v1 bez frameworku (Grav, app, vývojový hostiteľ).
 * - Odpovede a chyby majú tvar REST API WordPressu: {code, message, data: {status}}.
 * - Neznáma trasa dá 404 rest_no_route. Trasa bez prístupu dá 401 (neprihlásený) alebo 403 rest_forbidden.
 * - Parametre sa zlúčia ako vo WP_REST_Request: z cesty, z adresy, z formulára a z JSON (neskorší prepíše skorší).
 * - Verejná trasa s parametrom lang beží v jazyku zákazníka (vo WordPresse RestLocal::request_locale).
 * - Výnimku inú ako DomainError dispatch() nezachytí; vrstva ju zapíše do logu a odpovie stavom 500.
 * - Vrstva s prihlásením cez cookie odovzdá stav tokenu relácie (Security\SessionToken), ako X-WP-Nonce vo WordPresse.
 * - Neplatný token prihláseného používateľa dá 403 rest_cookie_invalid_nonce pri každej trase.
 * - Chýbajúci token prihláseného používateľa dá 403 rest_cookie_invalid_nonce pri trase, ktorá nie je verejná.
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;

final class Dispatcher
{
    /**
     * Vrstva token relácie nepoužíva (WordPress, vývojový hostiteľ).
     */
    public const TOKEN_NONE = '';

    public const TOKEN_VALID   = 'valid';
    public const TOKEN_MISSING = 'missing';
    public const TOKEN_INVALID = 'invalid';

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Odpoveď na požiadavku.
     *
     * @param string               $method   Metóda HTTP.
     * @param string               $route    Trasa bez základu API, napr. /days.
     * @param array<string,mixed>  $query    Parametre adresy ($_GET).
     * @param array<string,mixed>  $post     Parametre formulára ($_POST).
     * @param string               $body     Surové telo.
     * @param array<string,string> $headers  Hlavičky (meno bez ohľadu na veľkosť písmen).
     * @param string               $ip       Adresa klienta (REMOTE_ADDR).
     * @param bool                 $loggedIn Či je používateľ prihlásený (401 alebo 403 pri zákaze).
     * @param string               $token    Stav tokenu relácie (TOKEN_*), len pri prihlásení cez cookie.
     */
    public function dispatch(
        string $method,
        string $route,
        array $query,
        array $post,
        string $body,
        array $headers,
        string $ip,
        bool $loggedIn,
        string $token = self::TOKEN_NONE
    ): Reply {
        if ($loggedIn && self::TOKEN_INVALID === $token) {
            return self::cookieError();
        }
        $method = strtoupper($method);
        $route  = '/' . trim($route, '/');
        $found  = $this->k->get(Router::class)->find('HEAD' === $method ? 'GET' : $method, $route);
        if (null === $found) {
            return self::error('rest_no_route', 'No route was found matching the URL and request method.', 404);
        }
        [$r, $args] = $found;
        if ($loggedIn && self::TOKEN_MISSING === $token && Route::PUBLIC !== $r->access()) {
            return self::cookieError();
        }
        if (!$r->allows($this->k->actor())) {
            return self::error('rest_forbidden', 'Sorry, you are not allowed to do that.', $loggedIn ? 403 : 401);
        }
        $json = null;
        $type = '';
        foreach ($headers as $name => $value) {
            if ('content-type' === strtolower(str_replace('_', '-', (string) $name))) {
                $type = strtolower($value);
            }
        }
        if (str_contains($type, 'json')) {
            $decoded = json_decode($body, true);
            $json    = is_array($decoded) ? $decoded : null;
        }
        /** @var array<string,mixed> $params */
        $params = array_replace($args, $query, $post, $json ?? []);
        $req    = new Request($method, $route, $params, $json, $headers, $body, $ip);
        $lang   = $params['lang'] ?? '';
        $locale = !str_starts_with($route, '/admin/') && is_string($lang) ? $lang : '';
        try {
            /** @var Response $res */
            $res = $this->k->translator()->withLocale(
                $locale,
                fn (): Response => $this->k->get(Router::class)->handle($r, $req)
            );
        } catch (DomainError $e) {
            $data   = $e->data();
            $status = $e->status() ?? 500;
            if (null !== $e->status()) {
                $data = ['status' => $e->status()] + $data;
            }
            $error = ['code' => $e->errorCode(), 'message' => $e->getMessage(), 'data' => $data ?: null];
            return self::json($error, $status);
        }
        if ($res->isPage()) {
            return new Reply($res->status(), $res->headers(), $res->body());
        }
        if ('' !== $res->redirectUrl()) {
            return new Reply($res->status(), $res->headers(), '');
        }
        return self::json($res->data(), $res->status(), $res->headers());
    }

    /**
     * Hlavičky požiadavky z $_SERVER (HTTP_X_FOO → x-foo, CONTENT_TYPE → content-type).
     *
     * @param array<string,mixed> $server
     * @return array<string,string>
     */
    public static function headers(array $server): array
    {
        $out = [];
        foreach ($server as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with((string) $key, 'HTTP_')) {
                $out[strtolower(str_replace('_', '-', substr((string) $key, 5)))] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $out[strtolower(str_replace('_', '-', (string) $key))] = $value;
            }
        }
        return $out;
    }

    /**
     * Chyba v tvare REST API WordPressu.
     */
    public static function error(string $code, string $message, int $status): Reply
    {
        return self::json(['code' => $code, 'message' => $message, 'data' => ['status' => $status]], $status);
    }

    /**
     * Chyba zlého alebo chýbajúceho tokenu relácie (vo WordPresse rest_cookie_check_errors).
     */
    private static function cookieError(): Reply
    {
        return self::error('rest_cookie_invalid_nonce', 'Cookie check failed', 403);
    }

    /**
     * Odpoveď JSON (kódovanie ako wp_json_encode).
     *
     * @param mixed                $data    Údaje.
     * @param array<string,string> $headers Ďalšie hlavičky.
     */
    public static function json(mixed $data, int $status = 200, array $headers = []): Reply
    {
        $headers = ['Content-Type' => 'application/json; charset=UTF-8'] + $headers;
        return new Reply($status, $headers, (string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
