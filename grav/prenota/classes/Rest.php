<?php

/**
 * - REST API jadra v Grave: požiadavka pod rest_prefix ide do Api\Dispatcher jadra a Grav ju hneď ukončí.
 * - Cesta sa berie z REQUEST_URI bez základu webu (inštalácia v podpriečinku) a bez jazyka Grav.
 * - Adresa klienta je REMOTE_ADDR ako vo WordPresse (obmedzenie pokusov v jadre).
 * - Odpoveď sa neukladá do vyrovnávacej pamäte. Neočakávaná chyba dá 500 v tvare chyby REST WordPressu a zápis do logu.
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Grav\Framework\Psr7\Response;
use Prenota\Core\Api\Dispatcher;
use Prenota\Core\Api\Reply;

final class Rest
{
    /**
     * Trasa jadra (napr. /days), ak požiadavka patrí REST API, inak null.
     */
    public static function route(Grav $grav): ?string
    {
        $path   = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $root   = rtrim((string) $grav['uri']->rootUrl(false), '/');
        $path   = '' !== $root && str_starts_with($path, $root . '/') ? substr($path, strlen($root)) : $path;
        $prefix = Layer::restPrefix($grav);
        if ($path === $prefix) {
            return '/';
        }
        return str_starts_with($path, $prefix . '/') ? substr($path, strlen($prefix)) : null;
    }

    /**
     * Odpoveď na požiadavku REST.
     */
    public static function handle(Grav $grav, string $route): Response
    {
        try {
            $kernel = Layer::kernel($grav);
            $reply  = $kernel->get(Dispatcher::class)->dispatch(
                (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
                $route,
                $_GET,
                $_POST,
                (string) file_get_contents('php://input'),
                self::headers($_SERVER),
                (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                Layer::loggedIn()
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
