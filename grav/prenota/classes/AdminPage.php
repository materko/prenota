<?php

/**
 * - Administrácia Prenota v Grave: stránky admin-ui pod nastavením admin_route (predvolene /prenota-admin).
 * - Adresa stránky je admin_route/<slug> so slugom stránky z WordPressu (rzv-bookings, rzv-services…).
 * - Kalendár je samotná cesta admin_route.
 * - Stránka je samostatné HTML bez témy: menu vľavo, kontajner obrazovky, objekt hostiteľa a skripty admin-ui.
 * - Menu, obrazovky, HTML stránky, návrat z Google a export zostaví jadro (Page\AdminShell), spoločné s app.
 * - Neprihlásený návštevník ide na prihlásenie pluginu Login a po prihlásení sa vráti na tú istú stránku.
 * - Menu má poradie a texty menu WordPressu; pracovník vidí len Môj kalendár.
 * - Nastavenia a synchronizáciu kalendárov vidí len rola nastavení.
 * - Stránky Prepojenie s cenníkom a Import a export sú len vo WordPresse (plugin Listino, súbory katalógu).
 * - Texty skriptov dodá admin-ui/i18n.js so súbormi JED JSON z languages/ pre jazyk jadra.
 * - Objekt hostiteľa má token relácie (nonce), ktorý REST overí ako X-WP-Nonce.
 * - Návrat z prihlásenia Google je stránka admin_route/rzv-google-oauth, ako admin-post vo WordPresse.
 * - Export CSV zákazníkov je stránka admin_route/rzv-export s tokenom relácie v _wpnonce (admin-post rzv_export).
 * - Relatívny odkaz WordPressu admin.php?page=<slug> z HTML jadra (úvod obrazovky CRUD) prepíše skript stránky.
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Grav\Common\Uri;
use Grav\Framework\Psr7\Response;
use Prenota\Core\Auth\Actor;
use Prenota\Core\Kernel;
use Prenota\Core\Page\AdminShell;
use Prenota\Core\Security\SessionToken;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;

final class AdminPage
{
    /**
     * Predvolená cesta administrácie.
     */
    public const ROUTE = '/prenota-admin';

    /**
     * Stránka návratu z prihlásenia Google.
     */
    public const OAUTH = AdminShell::OAUTH;

    /**
     * Stránka exportu CSV (zákazníci z obrazovky Zákazníci).
     */
    public const EXPORT = AdminShell::EXPORT;

    /**
     * Cesta administrácie bez lomky na konci, napr. /prenota-admin.
     */
    public static function base(Grav $grav): string
    {
        $route = '/' . trim((string) ($grav['config']->get('plugins.prenota.admin_route') ?: self::ROUTE), '/');
        return '/' === $route || $route === Layer::restPrefix($grav) ? self::ROUTE : $route;
    }

    /**
     * Slug stránky administrácie, ak požiadavka patrí administrácii, inak null.
     */
    public static function route(Grav $grav): ?string
    {
        $path = Rest::path($grav);
        $base = self::base($grav);
        if ($path === $base || $path === $base . '/') {
            return AdminShell::CALENDAR;
        }
        if (!str_starts_with($path, $base . '/')) {
            return null;
        }
        return AdminShell::slug(substr($path, strlen($base) + 1));
    }

    /**
     * Odpoveď na stránku administrácie.
     */
    public static function handle(Grav $grav, string $page): Response
    {
        try {
            $kernel = Layer::kernel($grav);
            if (!Layer::actors()->loggedIn()) {
                return self::login($grav);
            }
            $actor = $kernel->actor();
            $shell = $kernel->get(AdminShell::class);
            if (self::OAUTH === $page) {
                $url = $shell->google($actor, $_GET);
                return null === $url ? self::forbidden() : self::redirect($url);
            }
            if (self::EXPORT === $page) {
                return self::export($grav, $kernel, $actor);
            }
            $menu = $shell->menu($actor);
            if (!isset($menu[$page])) {
                return self::html(403, self::document($grav, $kernel, $menu, '', $shell->forbidden()));
            }
            $screen = $shell->screen($page, Layer::token($grav));
            return self::html(200, self::document($grav, $kernel, $menu, $page, $screen));
        } catch (\Throwable $e) {
            if (isset($grav['log'])) {
                $where = $e->getFile() . ':' . $e->getLine();
                $grav['log']->error('Prenota admin ' . $page . ': ' . $e->getMessage() . ' in ' . $where);
            }
            return self::html(500, '<!doctype html><title>Error</title><p>There has been a critical error.</p>');
        }
    }

    /**
     * Celá stránka z AdminShell s menom webu, účtom a odhlásením pluginu Login.
     *
     * @param array<string,array{0:string,1:string}> $menu
     * @param array{title?:string,body:string,css?:list<string>,scripts?:list<array{0:string,1:string,2:mixed}>} $screen
     */
    private static function document(Grav $grav, Kernel $kernel, array $menu, string $page, array $screen): string
    {
        $dir   = dirname(__DIR__) . '/';
        $text  = $grav['language']->translate('PLUGIN_LOGIN.BTN_LOGOUT');
        $shell = [
            'site'       => (string) ($grav['config']->get('site.title') ?: 'Prenota'),
            'account'    => Layer::actors()->username(),
            'logout'     => self::logoutUrl($grav),
            'logoutText' => is_string($text) && 'PLUGIN_LOGIN.BTN_LOGOUT' !== $text ? $text : 'Logout',
        ];
        $file = static fn (string $rel): string => $dir . $rel;
        return $kernel->get(AdminShell::class)->document($menu, $page, $screen, $shell, $file);
    }

    /**
     * Odkaz na odhlásenie pluginu Login (úloha login.logout na stránke prihlásenia), alebo prázdny reťazec.
     */
    private static function logoutUrl(Grav $grav): string
    {
        if (!isset($grav['login'])) {
            return '';
        }
        $route = (string) ($grav['login']->getRoute('login') ?: '/login');
        $sep   = (string) $grav['config']->get('system.param_sep', ':');
        $root  = rtrim((string) $grav['uri']->rootUrl(false), '/');
        return (string) Uri::addNonce($root . $route . '/task' . $sep . 'login.logout', 'logout-form', 'logout-nonce');
    }

    /**
     * Presmerovanie na prihlásenie; plugin Login potom vráti používateľa na túto stránku.
     */
    private static function login(Grav $grav): Response
    {
        $back  = Rest::path($grav);
        $query = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY);
        if (isset($grav['session'])) {
            $grav['session']->redirect_after_login = $back . ('' !== $query ? '?' . $query : '');
        }
        $route = isset($grav['login']) ? (string) ($grav['login']->getRoute('login') ?: '/login') : '/login';
        return self::redirect(rtrim((string) $grav['uri']->rootUrl(false), '/') . $route);
    }

    /**
     * Súbor CSV z BookingsExport (what=customers alebo bookings) pre správcu s platným tokenom relácie.
     */
    private static function export(Grav $grav, Kernel $kernel, Actor $actor): Response
    {
        $sent  = SessionToken::sent([], $_GET, []);
        $valid = $kernel->get(SessionToken::class)->verify($sent, Layer::sessionId($grav), Layer::actors()->username());
        $file  = $kernel->get(AdminShell::class)->export($actor, $valid, $_GET);
        if (null === $file) {
            return self::forbidden();
        }
        return new Response(200, [
            'Content-Type'        => $file['content_type'],
            'Content-Disposition' => 'attachment; filename=' . $file['filename'],
            'Cache-Control'       => 'no-cache, must-revalidate, max-age=0, no-store, private',
        ], $file['csv']);
    }

    private static function forbidden(): Response
    {
        return self::html(403, Html::esc(__('You do not have permission.', 'rezervacie')));
    }

    private static function redirect(string $url): Response
    {
        return new Response(302, ['Location' => $url, 'Cache-Control' => 'no-store, private']);
    }

    private static function html(int $status, string $body): Response
    {
        return new Response($status, AdminShell::HEADERS, $body);
    }
}
