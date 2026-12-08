<?php

/**
 * - Vstup HTTP samostatnej app (app/public/index.php): firma podľa hlavičky Host a trasy firmy.
 * - Neznámy hostiteľ, samotná základná doména a neznáma firma dajú 404 bez prístupu k údajom.
 * - Trasy: / formulár rezervácie, /vouchers poukážky, /api/rzv/v1/… REST jadra, /admin/… administrácia.
 * - Trasy prihlásenia: /login, /logout a /password-reset (AuthPages).
 * - Samostatné stránky jadra (?rzv_voucher, ?rzv_rate, ?rzv_ical) fungujú na každej ceste mimo REST a administrácie.
 * - Súbory /admin-ui/… a /assets/… z repozitára (Assets), len zo zoznamu povolených mien.
 * - Neočakávaná chyba dá 500 a zápis do logu PHP bez údajov požiadavky.
 * - Samotná základná doména je registrácia (SignupPages), admin.<base_domain> správa platformy (PlatformPages).
 * - Stav firmy (TenantPolicy) uplatní pri REST (zápis 402 alebo 403), stránkach jadra a prihlásení z relácie.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Api\Dispatcher;
use Prenota\Core\Api\Reply;
use Prenota\Core\Auth\Accounts;
use Prenota\Core\Page\StandalonePages;
use Prenota\Core\Security\SessionToken;

final class Front
{
    /**
     * Hlavičky každej odpovede.
     */
    public const BASE_HEADERS = ['X-Content-Type-Options' => 'nosniff'];

    public function __construct(private App $app)
    {
    }

    /**
     * Odpoveď na požiadavku.
     */
    public function handle(HttpRequest $r): Reply
    {
        if ($this->app->isBaseHost($r->host) || $this->app->isPlatformHost($r->host)) {
            return $this->platform($r);
        }
        $tenant = $this->app->tenantFromHost($r->host);
        if (null === $tenant) {
            return self::text(404, 'Not Found');
        }
        $asset = Assets::serve($r->path);
        if (null !== $asset) {
            return $asset;
        }
        try {
            $tk = TenantKernel::open($this->app, $tenant);
            Session::start($this->app->config(), $this->app->storage()->dir('sessions'), $r->cookies, false);
            $uid = Session::userId($tenant->slug, time());
            // Pozastavená firma: účty firmy nie sú prihlásené ani s platnou reláciou.
            if ($uid > 0 && $this->app->policy()->loginAllowed($tenant)) {
                $tk->actors->signIn($tk->kernel->get(Accounts::class)->find($uid));
            }
            return $this->route($tk, $r);
        } catch (\Throwable $e) {
            error_log('[' . $tenant->slug . '] Prenota ' . $r->method . ' ' . $r->path . ': ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine());
            if (str_starts_with($r->path, TenantUrls::REST . '/') || TenantUrls::REST === $r->path) {
                $msg = 'There has been a critical error on this website.';
                return Dispatcher::error('internal_server_error', $msg, 500);
            }
            return self::text(500, 'There has been a critical error.');
        }
    }

    /**
     * Registrácia (základná doména) a správa platformy (admin.<base_domain>).
     */
    private function platform(HttpRequest $r): Reply
    {
        try {
            if ($this->app->isPlatformHost($r->host)) {
                return (new PlatformPages($this->app))->handle($r);
            }
            return (new SignupPages($this->app))->handle($r);
        } catch (\Throwable $e) {
            error_log('[platform] Prenota ' . $r->method . ' ' . $r->path . ': ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine());
            return self::text(500, 'There has been a critical error.');
        }
    }

    /**
     * Odošle odpoveď (stav, hlavičky, telo).
     */
    public static function send(Reply $reply): void
    {
        Session::close();
        http_response_code($reply->status());
        foreach ($reply->headers() + self::BASE_HEADERS as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $reply->body();
    }

    private function route(TenantKernel $tk, HttpRequest $r): Reply
    {
        $path = $r->path;
        if (TenantUrls::REST === $path || str_starts_with($path, TenantUrls::REST . '/')) {
            return $this->rest($tk, $r, substr($path, strlen(TenantUrls::REST)) ?: '/');
        }
        if (TenantUrls::ADMIN === $path || str_starts_with($path, TenantUrls::ADMIN . '/')) {
            return (new AdminPages($tk, $this->app->policy()))->handle($r, substr($path, strlen(TenantUrls::ADMIN)));
        }
        if (in_array($path, [AuthPages::LOGIN, AuthPages::LOGOUT, AuthPages::RESET, AuthPages::WELCOME], true)) {
            return (new AuthPages($this->app, $tk))->handle($r);
        }
        foreach (['rzv_ical', 'rzv_voucher', 'rzv_rate'] as $param) {
            if (array_key_exists($param, $r->query)) {
                $read = in_array($r->method, TenantPolicy::READ_METHODS, true);
                if (!$read && !$this->app->policy()->writable($tk->tenant)) {
                    return self::text(402, $this->app->policy()->readOnlyText());
                }
                $res = $tk->kernel->get(StandalonePages::class)->handle($r->method, $r->query, $r->post);
                if (null !== $res) {
                    return new Reply($res->status(), StandalonePages::headers($res), $res->body());
                }
                break;
            }
        }
        if ('/' === $path || PublicPage::VOUCHERS === $path) {
            return (new PublicPage($tk, $this->app->policy()))->render($path, $r->query);
        }
        return self::text(404, 'Not Found');
    }

    /**
     * REST API jadra: token relácie prihláseného účtu v X-WP-Nonce (ako Grav).
     */
    private function rest(TenantKernel $tk, HttpRequest $r, string $route): Reply
    {
        $denied = $this->app->policy()->restError($tk->tenant, $r->method);
        if (null !== $denied) {
            $reply = Dispatcher::error($denied['code'], $denied['message'], $denied['status']);
            return new Reply($reply->status(), $reply->headers() + ['X-Robots-Tag' => 'noindex'], $reply->body());
        }
        $actors = $tk->actors;
        $token  = Dispatcher::TOKEN_NONE;
        if ($actors->loggedIn()) {
            $token = $tk->kernel->get(SessionToken::class)->state(
                SessionToken::sent($r->headers, $r->query, $r->post),
                Session::id(),
                $actors->username()
            );
            $actors->trust(Dispatcher::TOKEN_VALID === $token);
        }
        $reply = $tk->kernel->get(Dispatcher::class)->dispatch(
            $r->method,
            $route,
            $r->query,
            $r->post,
            $r->body,
            $r->headers,
            $r->ip,
            $actors->loggedIn(),
            $token
        );
        return new Reply($reply->status(), $reply->headers() + [
            'Cache-Control' => 'no-cache, must-revalidate, max-age=0, no-store, private',
            'X-Robots-Tag'  => 'noindex',
        ], $reply->body());
    }

    /**
     * Krátka textová odpoveď.
     */
    public static function text(int $status, string $text): Reply
    {
        return new Reply($status, [
            'Content-Type'  => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ], $text . "\n");
    }

    /**
     * Presmerovanie (303 po formulári).
     */
    public static function redirect(string $url, int $status = 302): Reply
    {
        return new Reply($status, ['Location' => $url, 'Cache-Control' => 'no-store, private'], '');
    }
}
