<?php

/**
 * - Adresy webu Grav pre jadro: základ webu, stránka rezervácie (nastavenie booking_route) a základ REST.
 * - Verejné súbory pluginu sú v user/plugins/prenota/ (napr. assets/vendor/qrcode.js).
 * - admin() je stránka administrácie Grav (AdminPage) pod admin_route, napr. /prenota-admin/rzv-bookings?edit=5.
 * - Kalendár (rzv-calendar) je samotná cesta admin_route.
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Prenota\Core\Port\Urls;

final class GravUrls implements Urls
{
    private string $base;

    private string $plugin;

    /**
     * @param string $base Základ webu, napr. https://salon.sk (bez lomky na konci).
     * @param string $rest Cesta REST API, napr. /api/rzv/v1.
     */
    public function __construct(private Grav $grav, string $base, private string $rest)
    {
        $this->base   = rtrim($base, '/');
        $path         = (string) $grav['locator']->findResource('plugin://prenota', false);
        $this->plugin = '/' . trim('' !== $path ? $path : 'user/plugins/prenota', '/') . '/';
    }

    public function home(string $path = '/'): string
    {
        return $this->base . '/' . ltrim($path, '/');
    }

    public function booking(array $query = []): string
    {
        $route = (string) ($this->grav['config']->get('plugins.prenota.booking_route') ?: '/');
        $url   = $this->home($route);
        return $query ? $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query) : $url;
    }

    public function rest(string $path = ''): string
    {
        $url = $this->home($this->rest);
        return '' === $path ? $url : rtrim($url, '/') . '/' . ltrim($path, '/');
    }

    public function admin(string $page, array $query = []): string
    {
        $url = $this->home(AdminPage::base($this->grav) . ('rzv-calendar' === $page ? '' : '/' . $page));
        return $query ? $url . '?' . http_build_query($query) : $url;
    }

    public function asset(string $path): string
    {
        return $this->base . $this->plugin . ltrim($path, '/');
    }
}
