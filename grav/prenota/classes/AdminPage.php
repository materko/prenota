<?php

/**
 * - Administrácia Prenota v Grave: stránky admin-ui pod nastavením admin_route (predvolene /prenota-admin).
 * - Adresa stránky je admin_route/<slug> so slugom stránky z WordPressu (rzv-bookings, rzv-services…).
 * - Kalendár je samotná cesta admin_route.
 * - Stránka je samostatné HTML bez témy: menu vľavo, kontajner obrazovky, objekt hostiteľa a skripty admin-ui.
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
use Prenota\Core\Admin\Crud\Registry;
use Prenota\Core\Admin\Health\Health;
use Prenota\Core\Admin\Lists\BookingsExport;
use Prenota\Core\Admin\Sync\SyncActions;
use Prenota\Core\Admin\Sync\SyncPage;
use Prenota\Core\Api\AdminApi;
use Prenota\Core\Api\Request;
use Prenota\Core\Auth\Actor;
use Prenota\Core\Calendar\Sync\Google;
use Prenota\Core\Calendar\Sync\Manager;
use Prenota\Core\Catalog\Tree;
use Prenota\Core\Kernel;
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
    public const OAUTH = 'rzv-google-oauth';

    /**
     * Stránka exportu CSV (zákazníci z obrazovky Zákazníci).
     */
    public const EXPORT = 'rzv-export';

    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP;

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
            return 'rzv-calendar';
        }
        if (!str_starts_with($path, $base . '/')) {
            return null;
        }
        $page = trim(substr($path, strlen($base) + 1), '/');
        return 1 === preg_match('/^[a-z0-9-]{1,64}$/', $page) ? $page : '';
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
            if (self::OAUTH === $page) {
                return self::google($kernel, $actor);
            }
            if (self::EXPORT === $page) {
                return self::export($grav, $kernel, $actor);
            }
            $menu = self::menu($kernel, $actor);
            if (!isset($menu[$page])) {
                return self::html(403, self::document($grav, $kernel, $menu, '', [
                    'title' => __('You do not have permission.', 'rezervacie'),
                    'body'  => '<div class="wrap"><p>' . Html::esc(__('You do not have permission.', 'rezervacie'))
                        . '</p></div>',
                ]));
            }
            return self::html(200, self::document($grav, $kernel, $menu, $page, self::screen($grav, $kernel, $page)));
        } catch (\Throwable $e) {
            if (isset($grav['log'])) {
                $where = $e->getFile() . ':' . $e->getLine();
                $grav['log']->error('Prenota admin ' . $page . ': ' . $e->getMessage() . ' in ' . $where);
            }
            return self::html(500, '<!doctype html><title>Error</title><p>There has been a critical error.</p>');
        }
    }

    /**
     * Položky menu pre rolu: slug => [text v menu, nadpis stránky], v poradí menu WordPressu.
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function menu(Kernel $kernel, Actor $actor): array
    {
        if ($actor->isWorker()) {
            return ['rzv-calendar' => [__('My calendar', 'rezervacie'), __('Calendar', 'rezervacie')]];
        }
        if (!$actor->isManager()) {
            return [];
        }
        $item = static fn (string $label, string $title = ''): array => [$label, '' !== $title ? $title : $label];
        $menu = [
            'rzv-calendar' => $item(__('Calendar', 'rezervacie')),
            'rzv-bookings' => $item(__('All bookings', 'rezervacie'), __('Bookings', 'rezervacie')),
            'rzv-catalog'  => $item(__('Services and categories', 'rezervacie')),
        ];
        $labels = self::labels();
        foreach ($kernel->get(Registry::class)->all() as $slug => $screen) {
            $menu[$slug] = $item($labels[$slug] ?? $screen->title, $screen->title);
        }
        $n      = $kernel->get(Health::class)->counts();
        $issues = $n['error'] + $n['warn'];
        $bubble = $issues ? ' <span class="awaiting-mod">' . $issues . '</span>' : '';
        $menu  += [
            'rzv-waitlist' => $item(__('Waitlist', 'rezervacie')),
            'rzv-payments' => $item(__('Payments', 'rezervacie')),
            'rzv-ratings'  => $item(__('Ratings', 'rezervacie')),
            'rzv-stats'    => $item(__('Statistics', 'rezervacie')),
            'rzv-health'   => [
                Html::esc(__('Check', 'rezervacie')) . $bubble,
                __('Check – what is missing', 'rezervacie'),
            ],
        ];
        if ($actor->settings()) {
            $menu['rzv-sync']     = $item(__('Calendar sync', 'rezervacie'));
            $menu['rzv-settings'] = $item(__('Settings', 'rezervacie'));
        }
        foreach ($menu as $slug => $m) {
            // Texty sú obyčajný text okrem bubliny Kontroly, ktorá je už HTML.
            $menu[$slug][0] = 'rzv-health' === $slug ? $m[0] : Html::esc($m[0]);
        }
        return $menu;
    }

    /**
     * Texty položiek menu obrazoviek CRUD (ako Rezervacie\Admin\Commerce::labels()).
     *
     * @return array<string,string>
     */
    private static function labels(): array
    {
        return [
            'rzv-customers'     => __('Customers', 'rezervacie'),
            'rzv-tags'          => __('Customer tags', 'rezervacie'),
            'rzv-services'      => __('Services – details', 'rezervacie'),
            'rzv-categories'    => __('Categories – details', 'rezervacie'),
            'rzv-addons'        => __('Add-ons', 'rezervacie'),
            'rzv-workers'       => __('Staff', 'rezervacie'),
            'rzv-blocked'       => __('Blocked times', 'rezervacie'),
            'rzv-resources'     => __('Rooms, equipment, items', 'rezervacie'),
            'rzv-fields'        => __('Form questions', 'rezervacie'),
            'rzv-rentals'       => __('Rentals', 'rezervacie'),
            'rzv-coupons'       => __('Discount codes', 'rezervacie'),
            'rzv-voucher-types' => __('Vouchers – offering', 'rezervacie'),
            'rzv-vouchers'      => __('Sold vouchers', 'rezervacie'),
        ];
    }

    /**
     * Kontajner, štýly a skripty obrazovky.
     *
     * @return array{body:string,css?:list<string>,scripts?:list<array{0:string,1:string,2:mixed}>}
     */
    private static function screen(Grav $grav, Kernel $kernel, string $page): array
    {
        $urls  = $kernel->urls();
        $host  = ['api' => $urls->rest(), 'nonce' => Layer::token($grav), 'query' => ''];
        $paged = $host + ['page' => $urls->admin($page)];
        $rzv   = static fn (): array => ['api' => $host['api'], 'nonce' => $host['nonce']]
            + $kernel->get(AdminApi::class)->bootstrap(new Request('GET', '/admin/bootstrap'));
        $lists = ['rzv-bookings', 'rzv-waitlist', 'rzv-ratings', 'rzv-health'];
        if ('rzv-calendar' === $page) {
            return [
                'body'    => '<div class="wrap rzv-admin"><h1 class="wp-heading-inline">'
                    . Html::esc(__('Calendar', 'rezervacie'))
                    . '</h1> <a href="#" class="page-title-action" data-rzv-new>'
                    . Html::esc(__('New booking', 'rezervacie')) . '</a><hr class="wp-header-end">'
                    . '<div id="rzv-calendar" class="rzv-cal-app"></div><p class="description">'
                    . Html::esc(__(
                        'Click an empty slot to create a booking or blocked time; click a booking to edit it.',
                        'rezervacie'
                    )) . '</p></div>',
                'scripts' => [['calendar', 'RZV', $rzv()]],
            ];
        }
        if (in_array($page, $lists, true)) {
            $scripts = 'rzv-bookings' === $page ? [['calendar', 'RZV', $rzv()]] : [];
            return [
                'body'    => '<div class="wrap rzv-admin" id="' . $page . '"></div>',
                'scripts' => array_merge($scripts, [['lists', 'rzvListsHost', $paged + ['screen' => $page]]]),
            ];
        }
        if ('rzv-sync' === $page) {
            return [
                'body'    => '<div class="wrap" id="rzv-sync"></div>',
                'scripts' => [['sync', 'rzvSyncHost', $paged + ['screen' => $page]]],
            ];
        }
        if ('rzv-catalog' === $page) {
            $links = [
                'detail' => rtrim($urls->admin('rzv-calendar'), '/') . '/{page}?edit={id}',
                'health' => $urls->admin('rzv-health'),
            ];
            return [
                'body'    => '<div class="wrap rzc-wrap"><div id="rzc-app"><p>'
                    . Html::esc(__('Loading services…', 'rezervacie')) . '</p></div><noscript>'
                    . Html::esc(__('Editing services needs JavaScript.', 'rezervacie')) . '</noscript></div>',
                'css'     => ['admin-ui/catalog.css'],
                'scripts' => [
                    ['', 'rzvCatalog', $kernel->get(Tree::class)->get()],
                    ['catalog', 'rzvCatalogHost', $host + ['links' => $links]],
                ],
            ];
        }
        if ('rzv-settings' === $page) {
            return [
                'body'    => '<div class="wrap rzv-admin" id="rzv-settings"><h1>'
                    . Html::esc(__('Booking settings', 'rezervacie')) . '</h1><p>'
                    . Html::esc(__('Loading…', 'rezervacie')) . '</p></div>',
                'css'     => ['admin-ui/settings.css'],
                'scripts' => [['settings', 'rzvSettingsHost', $host]],
            ];
        }
        if ('rzv-payments' === $page) {
            return [
                'body'    => '<div class="wrap rzv-admin" id="rzv-payments"></div>',
                'scripts' => [['payments', 'rzvPaymentsHost', $paged]],
            ];
        }
        if ('rzv-stats' === $page) {
            return [
                'body'    => '<div class="wrap rzv-admin rzv-stats" id="rzv-stats"></div>',
                'scripts' => [['stats', 'rzvStatsHost', $paged]],
            ];
        }
        return [
            'body'    => '<div class="wrap rzv-admin" id="rzv-crud" data-slug="' . Html::attr($page) . '"></div>',
            'scripts' => [['crud', 'rzvCrudHost', $paged + ['slug' => $page]]],
        ];
    }

    /**
     * Celá stránka: hlavička so štýlmi, menu, obrazovka a skripty s prekladmi.
     *
     * @param array<string,array{0:string,1:string}> $menu
     * @param array{title?:string,body:string,css?:list<string>,scripts?:list<array{0:string,1:string,2:mixed}>} $screen
     */
    private static function document(Grav $grav, Kernel $kernel, array $menu, string $page, array $screen): string
    {
        $urls   = $kernel->urls();
        $locale = $kernel->translator()->locale();
        $dir    = dirname(__DIR__) . '/';
        $src    = static fn (string $file): string => $urls->asset($file) . '?ver=' . (@filemtime($dir . $file) ?: '0');
        $title  = $screen['title'] ?? ($menu[$page][1] ?? '');
        $site   = (string) ($grav['config']->get('site.title') ?: 'Prenota');
        $css    = array_merge(
            ['admin-ui/host.css', 'admin-ui/calendar.css', 'assets/admin.css'],
            $screen['css'] ?? [],
            ['assets/admin-shell.css']
        );
        $out = '<!doctype html><html lang="' . Html::attr(str_replace('_', '-', $locale)) . '"><head>'
            . '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . Html::esc($title . ' ‹ ' . $site) . '</title>';
        foreach ($css as $file) {
            $out .= '<link rel="stylesheet" href="' . Html::attr($src($file)) . '">';
        }
        $out .= '</head><body class="rzv-grav-admin">' . self::nav($grav, $kernel, $menu, $page)
            . '<main class="rzv-grav-main">' . $screen['body'] . '</main>';
        if (!empty($screen['scripts'])) {
            $out .= self::links($urls->admin('rzv-calendar'))
                . '<script src="' . Html::attr($src('admin-ui/i18n.js')) . '"></script>';
        }
        foreach ($screen['scripts'] ?? [] as [$script, $var, $data]) {
            $out .= '<script>window.' . $var . ' = ' . json_encode($data, self::JSON) . ';</script>';
            if ('' !== $script) {
                $out .= self::translations($locale, 'admin-ui/' . $script . '.js')
                    . '<script src="' . Html::attr($src('admin-ui/' . $script . '.js')) . '"></script>';
            }
        }
        return $out . '</body></html>';
    }

    /**
     * Skript, ktorý prepíše relatívne odkazy WordPressu admin.php?page=<slug>&… na stránky administrácie Gravu.
     */
    private static function links(string $base): string
    {
        return '<script>( function ( base ) { function fix() {'
            . ' document.querySelectorAll( \'a[href^="admin.php?page="]\' ).forEach( function ( a ) {'
            . ' var q = new URLSearchParams( a.getAttribute( \'href\' ).slice( 10 ) );'
            . ' var p = q.get( \'page\' ) || \'\'; q.delete( \'page\' ); var s = q.toString();'
            . ' a.setAttribute( \'href\', base + ( p && p !== \'rzv-calendar\' ? \'/\' + p : \'\' )'
            . ' + ( s ? \'?\' + s : \'\' ) ); } ); }'
            . ' new MutationObserver( fix ).observe( document.body, { childList: true, subtree: true } ); fix(); } )( '
            . json_encode(rtrim($base, '/'), self::JSON) . ' );</script>';
    }

    /**
     * Menu s nadpisom (Rezervácie alebo Môj kalendár), účtom a odhlásením.
     *
     * @param array<string,array{0:string,1:string}> $menu
     */
    private static function nav(Grav $grav, Kernel $kernel, array $menu, string $page): string
    {
        $urls  = $kernel->urls();
        $actor = $kernel->actor();
        $head  = $actor->isWorker() ? __('My calendar', 'rezervacie') : __('Bookings', 'rezervacie');
        $out   = '<nav class="rzv-grav-menu"><p class="rzv-grav-menu__title">' . Html::esc($head) . '</p><ul>';
        foreach ($menu as $slug => [$label]) {
            $out .= '<li' . ($slug === $page ? ' class="current"' : '') . '><a href="'
                . Html::attr($urls->admin($slug)) . '">' . $label . '</a></li>';
        }
        $out   .= '</ul><p class="rzv-grav-menu__account">' . Html::esc(Layer::actors()->username());
        $logout = self::logoutUrl($grav);
        if ('' !== $logout) {
            $text = $grav['language']->translate('PLUGIN_LOGIN.BTN_LOGOUT');
            $out .= ' · <a href="' . Html::attr($logout) . '">'
                . Html::esc(is_string($text) && 'PLUGIN_LOGIN.BTN_LOGOUT' !== $text ? $text : 'Logout') . '</a>';
        }
        return $out . '</p></nav>';
    }

    /**
     * Preklady skriptu pre wp.i18n zo súboru JED JSON (meno súboru má md5 cesty skriptu, ako vo WordPresse).
     */
    public static function translations(string $locale, string $script): string
    {
        $file = dirname(__DIR__) . '/languages/rezervacie-' . $locale . '-' . md5($script) . '.json';
        $json = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($json) || !isset($json['locale_data'])) {
            return '';
        }
        return '<script>( function( domain, translations ) { var localeData = translations.locale_data[ domain ]'
            . ' || translations.locale_data.messages; localeData[""].domain = domain;'
            . ' wp.i18n.setLocaleData( localeData, domain ); } )( "rezervacie", '
            . json_encode($json, self::JSON) . ' );</script>';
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
     * Návrat z prihlásenia Google: overí state, vymení kód za tokeny a vytvorí pripojenie (admin-post vo WordPresse).
     */
    private static function google(Kernel $kernel, Actor $actor): Response
    {
        if (!$actor->isManager() || !$actor->settings()) {
            return self::html(403, Html::esc(__('You do not have permission.', 'rezervacie')));
        }
        $get      = static fn (string $k): string => is_string($_GET[$k] ?? null) ? trim((string) $_GET[$k]) : '';
        $key      = SyncActions::stateKey($actor->userId());
        $expected = $kernel->cache()->get($key);
        $kernel->cache()->delete($key);
        $back = static function (string $type, string $text, int $edit = 0) use ($kernel, $actor): Response {
            $kernel->cache()->set(SyncPage::flashKey($actor->userId()), [$type, $text], 60);
            return self::redirect($kernel->urls()->admin('rzv-sync', $edit ? ['edit' => $edit, 'provider' => ''] : []));
        };
        if (!is_string($expected) || '' === $expected || !hash_equals($expected, $get('state'))) {
            return $back('error', __('The Google sign-in expired or is invalid – try again.', 'rezervacie'));
        }
        $error = $get('error');
        if ('' !== $error || '' === $get('code')) {
            return $back('error', '' !== $error
                ? sprintf(__('Google did not grant access (%s).', 'rezervacie'), $error)
                : __('Google did not grant access.', 'rezervacie'));
        }
        try {
            $config = (new Google($kernel, []))->exchange($get('code'), $kernel->urls()->admin(self::OAUTH));
        } catch (\RuntimeException $e) {
            return $back('error', $e->getMessage());
        }
        $id = $kernel->get(Manager::class)->save(0, [
            'name'         => __('Google Calendar', 'rezervacie'),
            'provider'     => 'google',
            'worker_id'    => 0,
            'do_push'      => true,
            'do_pull'      => true,
            'pull_changes' => true,
            'details'      => true,
            'active'       => false,
            'config'       => $config,
        ]);
        return $back('ok', __(
            'The Google account is connected. Choose a calendar, set the sync direction, and enable the connection.',
            'rezervacie'
        ), $id);
    }

    /**
     * Súbor CSV z BookingsExport (what=customers alebo bookings) pre správcu s platným tokenom relácie.
     */
    private static function export(Grav $grav, Kernel $kernel, Actor $actor): Response
    {
        $sent  = SessionToken::sent([], $_GET, []);
        $valid = $kernel->get(SessionToken::class)->verify($sent, Layer::sessionId($grav), Layer::actors()->username());
        if (!$valid || !$actor->isManager()) {
            return self::html(403, Html::esc(__('You do not have permission.', 'rezervacie')));
        }
        $file = $kernel->get(BookingsExport::class)->csv($_GET);
        return new Response(200, [
            'Content-Type'        => $file['content_type'],
            'Content-Disposition' => 'attachment; filename=' . $file['filename'],
            'Cache-Control'       => 'no-cache, must-revalidate, max-age=0, no-store, private',
        ], $file['csv']);
    }

    private static function redirect(string $url): Response
    {
        return new Response(302, ['Location' => $url, 'Cache-Control' => 'no-store, private']);
    }

    private static function html(int $status, string $body): Response
    {
        return new Response($status, [
            'Content-Type'           => 'text/html; charset=utf-8',
            'Cache-Control'          => 'no-cache, must-revalidate, max-age=0, no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag'           => 'noindex',
            'X-Frame-Options'        => 'SAMEORIGIN',
        ], $body);
    }
}
