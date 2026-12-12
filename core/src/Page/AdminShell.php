<?php

/**
 * - Stránka administrácie s admin-ui pre vrstvy bez WordPressu (Grav, app): menu, obrazovka a skripty.
 * - Adresa stránky obsahuje slug stránky z WordPressu (rzv-bookings, rzv-services…); kalendár je rzv-calendar.
 * - Menu má texty menu WordPressu a skupiny GROUPS; pracovník vidí len Môj kalendár.
 * - Položka vypnutej funkcie (čakacia listina, hodnotenia, platby) je sivá a má odkaz na kartu nastavení.
 * - Nad menu je meno webu s iniciálami; položky majú data-slug, podľa ktorého shell.css kreslí ikony.
 * - Nastavenia a synchronizáciu kalendárov vidí len rola nastavení.
 * - Stránky Prepojenie s cenníkom a Import a export sú len vo WordPresse (plugin Listino, súbory katalógu).
 * - Texty skriptov dodá admin-ui/i18n.js so súbormi JED JSON z languages/ pre jazyk jadra.
 * - Objekt hostiteľa má token relácie (nonce), ktorý REST overí ako X-WP-Nonce.
 * - Návrat z prihlásenia Google (rzv-google-oauth) a export CSV (rzv-export) robia to isté ako admin-post.
 * - Relatívny odkaz WordPressu admin.php?page=<slug> z HTML jadra (úvod obrazovky CRUD) prepíše skript stránky.
 * - Vrstva dodá cesty k súborom (assets/, admin-ui/, languages/), meno webu, účet a odkaz na odhlásenie.
 */

declare(strict_types=1);

namespace Prenota\Core\Page;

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
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Initials;

use function Prenota\Core\__;

final class AdminShell
{
    /**
     * Slug kalendára (titulná stránka administrácie).
     */
    public const CALENDAR = 'rzv-calendar';

    /**
     * Stránka návratu z prihlásenia Google.
     */
    public const OAUTH = 'rzv-google-oauth';

    /**
     * Stránka exportu CSV (zákazníci z obrazovky Zákazníci).
     */
    public const EXPORT = 'rzv-export';

    /**
     * Hlavičky stránky administrácie.
     */
    public const HEADERS = [
        'Content-Type'           => 'text/html; charset=utf-8',
        'Cache-Control'          => 'no-cache, must-revalidate, max-age=0, no-store, private',
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag'           => 'noindex',
        'X-Frame-Options'        => 'SAMEORIGIN',
    ];

    /**
     * Skupiny menu: kľúč => slugy v poradí; WordPress berie z nich len poradie (order()).
     */
    public const GROUPS = [
        'bookings'  => [self::CALENDAR, 'rzv-bookings', 'rzv-waitlist'],
        'offer'     => ['rzv-catalog', 'rzv-services', 'rzv-categories', 'rzv-addons', 'rzv-fields', 'rzv-rentals'],
        'team'      => ['rzv-workers', 'rzv-blocked', 'rzv-resources'],
        'customers' => ['rzv-customers', 'rzv-tags', 'rzv-ratings'],
        'sales'     => ['rzv-payments', 'rzv-coupons', 'rzv-voucher-types', 'rzv-vouchers'],
        'reports'   => ['rzv-stats', 'rzv-health'],
        'settings'  => ['rzv-sync', 'rzv-settings', 'rzv-users'],
    ];

    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP;

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Slug stránky z časti cesty za základom administrácie ('' pri neplatnom slugu).
     */
    public static function slug(string $rest): string
    {
        $page = trim($rest, '/');
        if ('' === $page) {
            return self::CALENDAR;
        }
        return 1 === preg_match('/^[a-z0-9-]{1,64}$/', $page) ? $page : '';
    }

    /**
     * Položky menu pre rolu: slug => [text v menu, nadpis stránky], v poradí menu WordPressu.
     *
     * @return array<string,array{0:string,1:string}>
     */
    public function menu(Actor $actor): array
    {
        if ($actor->isWorker()) {
            return [self::CALENDAR => [__('My calendar', 'rezervacie'), __('Calendar', 'rezervacie')]];
        }
        if (!$actor->isManager()) {
            return [];
        }
        $item = static fn (string $label, string $title = ''): array => [$label, '' !== $title ? $title : $label];
        $menu = [
            self::CALENDAR => $item(__('Calendar', 'rezervacie')),
            'rzv-bookings' => $item(__('All bookings', 'rezervacie'), __('Bookings', 'rezervacie')),
            'rzv-catalog'  => $item(__('Services and categories', 'rezervacie')),
        ];
        $labels = self::labels();
        foreach ($this->k->get(Registry::class)->all() as $slug => $screen) {
            $menu[$slug] = $item($labels[$slug] ?? $screen->title, $screen->title);
        }
        $n      = $this->k->get(Health::class)->counts();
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
        return self::ordered($menu);
    }

    /**
     * Slugy menu v poradí skupín GROUPS.
     *
     * @return list<string>
     */
    public static function order(): array
    {
        return array_merge(...array_values(self::GROUPS));
    }

    /**
     * Položky v poradí order(); neznáme slugy (napr. z filtra vrstvy) ostanú za nimi v pôvodnom poradí.
     *
     * @template T
     * @param array<string,T> $menu
     * @return array<string,T>
     */
    public static function ordered(array $menu): array
    {
        $out = [];
        foreach (self::order() as $slug) {
            if (array_key_exists($slug, $menu)) {
                $out[$slug] = $menu[$slug];
            }
        }
        return $out + $menu;
    }

    /**
     * Vypnuté funkcie: slug položky menu => karta nastavení, kde sa funkcia zapína.
     *
     * @return array<string,string>
     */
    public function off(): array
    {
        $c   = $this->k->config();
        $off = [];
        if (!$c->get('waitlist')) {
            $off['rzv-waitlist'] = 'booking';
        }
        if (!$c->get('ratings_enabled')) {
            $off['rzv-ratings'] = 'ratings';
        }
        if (!$c->get('qr_enabled') && !$c->get('online_enabled')) {
            $off['rzv-payments'] = 'payments';
        }
        return $off;
    }

    /**
     * Skupiny menu s nadpisom: [nadpis, slugy]; slug mimo GROUPS ide do poslednej skupiny, prázdne skupiny vypadnú.
     *
     * @param array<string,mixed> $menu
     * @return list<array{0:string,1:list<string>}>
     */
    public static function groups(array $menu): array
    {
        $titles = [
            'bookings'  => __('Bookings', 'rezervacie'),
            'offer'     => __('Offer', 'rezervacie'),
            'team'      => __('Staff and resources', 'rezervacie'),
            'customers' => __('Customers', 'rezervacie'),
            'sales'     => __('Sales', 'rezervacie'),
            'reports'   => __('Reports', 'rezervacie'),
            'settings'  => __('Settings', 'rezervacie'),
        ];
        $known = array_flip(self::order());
        $rest  = array_values(array_filter(array_keys($menu), static fn ($s): bool => !isset($known[$s])));
        $out   = [];
        $last  = array_key_last(self::GROUPS);
        foreach (self::GROUPS as $key => $slugs) {
            $in = [];
            foreach ($key === $last ? array_merge($slugs, $rest) : $slugs as $slug) {
                if (array_key_exists($slug, $menu)) {
                    $in[] = (string) $slug;
                }
            }
            if (count($in) > 0) {
                $out[] = [$titles[$key], $in];
            }
        }
        return $out;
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
     * Obsah stránky bez prístupu.
     *
     * @return array{title:string,body:string}
     */
    public function forbidden(): array
    {
        return [
            'title' => __('You do not have permission.', 'rezervacie'),
            'body'  => '<div class="wrap"><p>' . Html::esc(__('You do not have permission.', 'rezervacie'))
                . '</p></div>',
        ];
    }

    /**
     * Kontajner, štýly a skripty obrazovky.
     *
     * @param string $token Token relácie prihláseného účtu (nonce objektu hostiteľa).
     * @return array{body:string,css?:list<string>,scripts?:list<array{0:string,1:string,2:mixed}>}
     */
    public function screen(string $page, string $token): array
    {
        $kernel = $this->k;
        $urls   = $kernel->urls();
        $host   = ['api' => $urls->rest(), 'nonce' => $token, 'query' => ''];
        $paged  = $host + ['page' => $urls->admin($page)];
        $rzv    = static fn (): array => ['api' => $host['api'], 'nonce' => $host['nonce']]
            + $kernel->get(AdminApi::class)->bootstrap(new Request('GET', '/admin/bootstrap'));
        $lists  = ['rzv-bookings', 'rzv-waitlist', 'rzv-ratings', 'rzv-health'];
        if (self::CALENDAR === $page) {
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
                'detail' => rtrim($urls->admin(self::CALENDAR), '/') . '/{page}?edit={id}',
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
     * @param array{site:string,account:string,logout:string,logoutText:string} $shell Údaje vrstvy.
     * @param \Closure(string):string $file Cesta k súboru vrstvy podľa relatívnej cesty (napr. admin-ui/host.css).
     */
    public function document(array $menu, string $page, array $screen, array $shell, \Closure $file): string
    {
        $urls   = $this->k->urls();
        $locale = $this->k->translator()->locale();
        $src    = static fn (string $rel): string => $urls->asset($rel) . '?ver=' . (@filemtime($file($rel)) ?: '0');
        $title  = $screen['title'] ?? ($menu[$page][1] ?? '');
        $css    = array_merge(
            ['admin-ui/host.css', 'admin-ui/calendar.css', 'assets/admin.css'],
            $screen['css'] ?? [],
            ['admin-ui/shell.css']
        );
        $out = '<!doctype html><html lang="' . Html::attr(str_replace('_', '-', $locale)) . '"><head>'
            . '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . Html::esc($title . ' ‹ ' . $shell['site']) . '</title>';
        foreach ($css as $rel) {
            $out .= '<link rel="stylesheet" href="' . Html::attr($src($rel)) . '">';
        }
        $out .= '</head><body class="rzv-grav-admin">' . $this->nav($menu, $page, $shell)
            . '<main class="rzv-grav-main">' . $screen['body'] . '</main>';
        if (!empty($screen['scripts'])) {
            $out .= self::links($urls->admin(self::CALENDAR))
                . '<script src="' . Html::attr($src('admin-ui/i18n.js')) . '"></script>';
        }
        foreach ($screen['scripts'] ?? [] as [$script, $var, $data]) {
            $out .= '<script>window.' . $var . ' = ' . json_encode($data, self::JSON) . ';</script>';
            if ('' !== $script) {
                $out .= self::translations($file('languages'), $locale, 'admin-ui/' . $script . '.js')
                    . '<script src="' . Html::attr($src('admin-ui/' . $script . '.js')) . '"></script>';
            }
        }
        return $out . '</body></html>';
    }

    /**
     * Skript, ktorý prepíše relatívne odkazy WordPressu admin.php?page=<slug>&… na stránky administrácie vrstvy.
     */
    public static function links(string $base): string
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
     * @param array{site:string,account:string,logout:string,logoutText:string} $shell
     */
    private function nav(array $menu, string $page, array $shell): string
    {
        $urls = $this->k->urls();
        $head = $this->k->actor()->isWorker() ? __('My calendar', 'rezervacie') : __('Bookings', 'rezervacie');
        $site = '' !== $shell['site'] ? $shell['site'] : $head;
        $out  = '<nav class="rzv-grav-menu"><p class="rzv-grav-menu__title"><span class="rzv-grav-menu__logo"'
            . ' aria-hidden="true">' . Html::esc(Initials::of($site)) . '</span><span>' . Html::esc($site)
            . '<small>' . Html::esc($head) . '</small></span></p><ul>';
        $item = static fn (string $slug, string $label): string => '<li' . ($slug === $page ? ' class="current"' : '')
            . ' data-slug="' . Html::attr($slug) . '"><a href="' . Html::attr($urls->admin($slug)) . '">' . $label
            . '</a></li>';
        if (count($menu) < 2) {
            foreach ($menu as $slug => [$label]) {
                $out .= $item($slug, $label);
            }
        } else {
            $off = $this->off();
            $set = isset($menu['rzv-settings']);
            foreach (self::groups($menu) as [$title, $slugs]) {
                $out .= '<li class="rzv-grav-menu__group"><span class="rzv-grav-menu__head">' . Html::esc($title)
                    . '</span><ul>';
                foreach ($slugs as $slug) {
                    $label = $menu[$slug][0];
                    if (!isset($off[$slug]) || $slug === $page) {
                        $out .= $item($slug, $label);
                        continue;
                    }
                    // Vypnutá funkcia: bez odkazu na stránku, rola nastavení má odkaz na kartu, kde ju zapne.
                    $out .= '<li class="off" data-slug="' . Html::attr($slug) . '" aria-disabled="true"><span title="'
                        . Html::attr(__('Turned off in Settings', 'rezervacie')) . '">' . $label . '</span>';
                    if ($set) {
                        $out .= '<a class="rzv-grav-menu__on" href="'
                            . Html::attr($urls->admin('rzv-settings', ['tab' => $off[$slug]])) . '">'
                            . Html::esc(__('Turn on', 'rezervacie')) . '</a>';
                    }
                    $out .= '</li>';
                }
                $out .= '</ul></li>';
            }
        }
        $out .= '</ul><p class="rzv-grav-menu__account">' . Html::esc($shell['account']);
        if ('' !== $shell['logout']) {
            $out .= ' · <a href="' . Html::attr($shell['logout']) . '">' . Html::esc($shell['logoutText']) . '</a>';
        }
        return $out . '</p></nav>';
    }

    /**
     * Preklady skriptu pre wp.i18n zo súboru JED JSON (meno súboru má md5 cesty skriptu, ako vo WordPresse).
     *
     * @param string $dir Priečinok s prekladmi (languages).
     */
    public static function translations(string $dir, string $locale, string $script): string
    {
        $file = rtrim($dir, '/') . '/rezervacie-' . $locale . '-' . md5($script) . '.json';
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
     * Návrat z prihlásenia Google: overí state, vymení kód za tokeny a vytvorí pripojenie (admin-post vo WordPresse).
     *
     * @param array<string,mixed> $get Parametre adresy.
     * @return string|null Adresa presmerovania, alebo null bez oprávnenia.
     */
    public function google(Actor $actor, array $get): ?string
    {
        if (!$actor->isManager() || !$actor->settings()) {
            return null;
        }
        $kernel   = $this->k;
        $param    = static fn (string $k): string => is_string($get[$k] ?? null) ? trim((string) $get[$k]) : '';
        $key      = SyncActions::stateKey($actor->userId());
        $expected = $kernel->cache()->get($key);
        $kernel->cache()->delete($key);
        $back = static function (string $type, string $text, int $edit = 0) use ($kernel, $actor): string {
            $kernel->cache()->set(SyncPage::flashKey($actor->userId()), [$type, $text], 60);
            return $kernel->urls()->admin('rzv-sync', $edit ? ['edit' => $edit, 'provider' => ''] : []);
        };
        if (!is_string($expected) || '' === $expected || !hash_equals($expected, $param('state'))) {
            return $back('error', __('The Google sign-in expired or is invalid – try again.', 'rezervacie'));
        }
        $error = $param('error');
        if ('' !== $error || '' === $param('code')) {
            return $back('error', '' !== $error
                ? sprintf(__('Google did not grant access (%s).', 'rezervacie'), $error)
                : __('Google did not grant access.', 'rezervacie'));
        }
        try {
            $config = (new Google($kernel, []))->exchange($param('code'), $kernel->urls()->admin(self::OAUTH));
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
     *
     * @param array<string,mixed> $get Parametre adresy.
     * @return array{content_type:string,filename:string,csv:string}|null Súbor, alebo null bez oprávnenia.
     */
    public function export(Actor $actor, bool $tokenValid, array $get): ?array
    {
        if (!$tokenValid || !$actor->isManager()) {
            return null;
        }
        $file = $this->k->get(BookingsExport::class)->csv($get);
        return [
            'content_type' => (string) $file['content_type'],
            'filename'     => (string) $file['filename'],
            'csv'          => (string) $file['csv'],
        ];
    }
}
