<?php

/**
 * - Adresy odvodené od základnej adresy webu (Grav, app, testy).
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Urls;

final class StaticUrls implements Urls
{
    private string $base;

    /**
     * @param string $base        Základ webu, napr. https://firma.prenota.sk.
     * @param string $bookingPath Cesta k stránke rezervácie.
     * @param string $restPath    Cesta k API.
     */
    public function __construct(
        string $base,
        private string $bookingPath = '/',
        private string $restPath = '/api/rzv/v1'
    ) {
        $this->base = rtrim($base, '/');
    }

    public function home(string $path = '/'): string
    {
        return $this->base . '/' . ltrim($path, '/');
    }

    public function booking(array $query = []): string
    {
        $url = $this->home($this->bookingPath);
        return $query ? $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query) : $url;
    }

    public function asset(string $path): string
    {
        return $this->home('/' . ltrim($path, '/'));
    }

    public function admin(string $page, array $query = []): string
    {
        return $this->home('/admin/') . '?' . http_build_query(['page' => $page] + $query);
    }

    public function rest(string $path = ''): string
    {
        $url = $this->home($this->restPath);
        return '' === $path ? $url : rtrim($url, '/') . '/' . ltrim($path, '/');
    }
}
