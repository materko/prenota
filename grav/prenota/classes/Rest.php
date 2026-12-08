<?php

/**
 * - REST API jadra v Grave: požiadavka pod rest_prefix ide do Api\Dispatcher jadra a Grav ju hneď ukončí.
 * - Cesta sa berie z REQUEST_URI bez základu webu (inštalácia v podpriečinku) a bez jazyka Grav.
 * - Adresa klienta je REMOTE_ADDR ako vo WordPresse (obmedzenie pokusov v jadre).
 * - Odpoveď sa neukladá do vyrovnávacej pamäte. Neočakávaná chyba dá 500 v tvare chyby REST WordPressu a zápis do logu.
 * - Prihlásený účet Grav posiela token relácie v hlavičke X-WP-Nonce (Security\SessionToken), ako nonce wp_rest.
 * - Bez platného tokenu je prihlásený účet pre jadro hosť; trasy administrácie vrátia 403 rest_cookie_invalid_nonce.
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Grav\Framework\Psr7\Response;
use Prenota\Core\Api\Dispatcher;
use Prenota\Core\Api\Reply;
use Prenota\Core\Security\SessionToken;

final class Rest
{
    /**
     * Trasa jadra (napr. /days), ak požiadavka patrí REST API, inak null.
     */
    public static function route(Grav $grav): ?string
    {
        $path   = self::path($grav);
        $prefix = Layer::restPrefix($grav);
        if ($path === $prefix) {
            return '/';
        }
        return str_starts_with($path, $prefix . '/') ? substr($path, strlen($prefix)) : null;
    }

    /**
     * Cesta požiadavky bez základu webu (inštalácia v podpriečinku), napr. /api/rzv/v1/days.
     */
    public static function path(Grav $grav): string
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $root = rtrim((string) $grav['uri']->rootUrl(false), '/');
        return '' !== $root && str_starts_with($path, $root . '/') ? substr($path, strlen($root)) : $path;
    }

    /**
     * Odpoveď na požiadavku REST.
     */
    public static function handle(Grav $grav, string $route): Response
    {
        try {
            $kernel  = Layer::kernel($grav);
            $headers = self::headers($_SERVER);
            $actors  = Layer::actors();
            $token   = Dispatcher::TOKEN_NONE;
            if ($actors->loggedIn()) {
                $token = $kernel->get(SessionToken::class)->state(
                    SessionToken::sent($headers, $_GET, $_POST),
                    Layer::sessionId($grav),
                    $actors->username()
                );
                $actors->trust(Dispatcher::TOKEN_VALID === $token);
            }
            $reply = $kernel->get(Dispatcher::class)->dispatch(
                (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
                $route,
                $_GET,
                $_POST,
                (string) file_get_contents('php://input'),
                $headers,
                (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                $actors->loggedIn(),
                $token
            );
        } catch (\Throwable $e) {
            if (isset($grav['log'])) {
                $where = $e->getFile() . ':' . $e->getLine();
                $grav['log']->error('Prenota REST ' . $route . ': ' . $e->getMessage() . ' in ' . $where);
            }
            $msg   = 'There has been a critical error on this website.';
            $reply = Dispatcher::error('internal_server_error', $msg, 500);
        }
        return self::response($reply);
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
     * Odpoveď PSR-7 pre Grav::close().
     */
    private static function response(Reply $reply): Response
    {
        $headers = $reply->headers() + [
            'Cache-Control'          => 'no-cache, must-revalidate, max-age=0, no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag'           => 'noindex',
        ];
        return new Response($reply->status(), $headers, $reply->body());
    }
}
