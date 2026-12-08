<?php

/**
 * - Adresy webu firmy pre jadro: https://<slug>.<base_domain> z konfigurácie, aj v cron bez požiadavky.
 * - Stránka rezervácie je titulná stránka /, poukážky /vouchers, REST /api/rzv/v1.
 * - admin() je stránka administrácie /admin/<slug>; kalendár (rzv-calendar) je /admin.
 * - Súbory: /admin-ui/… a /assets/… (formulár, štýly administrácie, qrcode.js).
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Page\AdminShell;
use Prenota\Core\Port\Urls;

final class TenantUrls implements Urls
{
    public const REST = '/api/rzv/v1';

    public const ADMIN = '/admin';

    private string $base;

    public function __construct(string $base)
    {
        $this->base = rtrim($base, '/');
    }

    public function home(string $path = '/'): string
    {
        return $this->base . '/' . ltrim($path, '/');
    }

    public function booking(array $query = []): string
    {
        $url = $this->home('/');
        return $query ? $url . '?' . http_build_query($query) : $url;
    }

    public function rest(string $path = ''): string
    {
        $url = $this->home(self::REST);
        return '' === $path ? $url : rtrim($url, '/') . '/' . ltrim($path, '/');
    }

    public function admin(string $page, array $query = []): string
    {
        $url = $this->home(self::ADMIN . (AdminShell::CALENDAR === $page ? '' : '/' . $page));
        return $query ? $url . '?' . http_build_query($query) : $url;
    }

    public function asset(string $path): string
    {
        return $this->home('/' . ltrim($path, '/'));
    }
}
