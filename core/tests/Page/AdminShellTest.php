<?php

/**
 * - Test stránky administrácie mimo WordPressu (AdminShell): menu podľa roly, obrazovky, HTML stránky a export.
 * - Test samostatných stránok jadra (StandalonePages) a stránok prihlásenia app (LoginPage).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Page;

use Prenota\Core\Auth\Actor;
use Prenota\Core\Page\AdminShell;
use Prenota\Core\Page\LoginPage;
use Prenota\Core\Page\StandalonePages;
use Prenota\Core\Tests\Domain\DomainTestCase;

final class AdminShellTest extends DomainTestCase
{
    public function testSlug(): void
    {
        self::assertSame(AdminShell::CALENDAR, AdminShell::slug(''));
        self::assertSame(AdminShell::CALENDAR, AdminShell::slug('/'));
        self::assertSame('rzv-bookings', AdminShell::slug('rzv-bookings/'));
        self::assertSame('', AdminShell::slug('../etc'));
        self::assertSame('', AdminShell::slug('Rzv'));
    }

    /**
     * @dataProvider databases
     */
    public function testMenuByRole(string $driver): void
    {
        $t     = $this->kernel($driver);
        $shell = $t->kernel->get(AdminShell::class);
        self::assertSame([], $shell->menu(Actor::guest(5)));
        self::assertSame([AdminShell::CALENDAR], array_keys($shell->menu(Actor::worker(3, 5))));
        $manager = $shell->menu(Actor::manager(1)->withSettings(false));
        $keys    = array_keys($manager);
        self::assertSame(['rzv-calendar', 'rzv-bookings', 'rzv-waitlist', 'rzv-catalog'], array_slice($keys, 0, 4));
        self::assertSame(array_values(array_intersect(AdminShell::order(), $keys)), $keys);
        self::assertContains('rzv-services', $keys);
        self::assertContains('rzv-health', $keys);
        self::assertNotContains('rzv-settings', $keys);
        self::assertNotContains('rzv-sync', $keys);
        $owner = array_keys($shell->menu(Actor::manager(1)));
        self::assertSame(['rzv-sync', 'rzv-settings'], array_slice($owner, -2));
        self::assertSame('Customers', $manager['rzv-customers'][0]);
    }

    /**
     * @dataProvider databases
     */
    public function testScreenAndDocument(string $driver): void
    {
        $t     = $this->kernel($driver);
        $t->actor->set(Actor::manager(1));
        $shell = $t->kernel->get(AdminShell::class);
        $cal   = $shell->screen(AdminShell::CALENDAR, 'tok123');
        self::assertStringContainsString('id="rzv-calendar"', $cal['body']);
        $script = $cal['scripts'][0] ?? null;
        self::assertNotNull($script);
        self::assertSame(['calendar', 'RZV'], [$script[0], $script[1]]);
        self::assertIsArray($script[2]);
        self::assertSame('tok123', $script[2]['nonce']);
        $crud = $shell->screen('rzv-services', 'tok123');
        self::assertStringContainsString('data-slug="rzv-services"', $crud['body']);
        $menu = $shell->menu(Actor::manager(1));
        $html = $shell->document($menu, 'rzv-services', $crud, [
            'site' => 'Salón <A>', 'account' => 'owner@example.test', 'logout' => '/logout?_wpnonce=x',
            'logoutText' => 'Log out',
        ], static fn (string $rel): string => '/nonexistent/' . $rel);
        self::assertStringContainsString('<title>Services ‹ Salón &lt;A&gt;</title>', $html);
        self::assertStringContainsString('admin-ui/shell.css?ver=0', $html);
        self::assertStringContainsString('<li class="current" data-slug="rzv-services"><a href="', $html);
        self::assertStringContainsString('owner@example.test · <a href="/logout?_wpnonce=x">Log out</a>', $html);
        self::assertStringContainsString('<script>window.rzvCrudHost = ', $html);
        self::assertStringContainsString('admin-ui/i18n.js', $html);
        self::assertSame('', AdminShell::translations('/nonexistent', 'sk_SK', 'admin-ui/crud.js'));
        $forbidden = $shell->forbidden();
        self::assertStringContainsString('You do not have permission.', $forbidden['body']);
    }

    public function testOrderAndGroups(): void
    {
        $order = AdminShell::order();
        self::assertSame(AdminShell::CALENDAR, $order[0]);
        self::assertSame(count($order), count(array_unique($order)));
        self::assertSame(['x' => 3, 'a' => 1], AdminShell::ordered(['x' => 3, 'a' => 1]));
        $menu = ['zz-extra' => 1, 'rzv-stats' => 1, AdminShell::CALENDAR => 1, 'rzv-settings' => 1];
        $keys = array_keys(AdminShell::ordered($menu));
        self::assertSame([AdminShell::CALENDAR, 'rzv-stats', 'rzv-settings', 'zz-extra'], $keys);
        $groups = AdminShell::groups($menu);
        self::assertSame(['Bookings', 'Reports', 'Settings'], array_column($groups, 0));
        self::assertSame(['rzv-settings', 'zz-extra'], $groups[2][1]);
        self::assertSame([], AdminShell::groups([]));
    }

    /**
     * @dataProvider databases
     */
    public function testOffFollowsSettings(string $driver): void
    {
        $t     = $this->kernel($driver);
        $shell = $t->kernel->get(AdminShell::class);
        $c     = $t->kernel->config();
        $c->save(['waitlist' => 0, 'ratings_enabled' => 0, 'qr_enabled' => 0, 'online_enabled' => 0] + $c->all());
        $all = ['rzv-waitlist' => 'booking', 'rzv-ratings' => 'ratings', 'rzv-payments' => 'payments'];
        self::assertSame($all, $shell->off());
        $c->save(['waitlist' => 1, 'ratings_enabled' => 1, 'qr_enabled' => 1] + $c->all());
        self::assertSame([], $shell->off());
        $c->save(['qr_enabled' => 0, 'online_enabled' => 1] + $c->all());
        self::assertSame([], $shell->off());
    }

    /**
     * @dataProvider databases
     */
    public function testNavGroupsAndOffItems(string $driver): void
    {
        $t = $this->kernel($driver);
        $c = $t->kernel->config();
        $c->save(['waitlist' => 0, 'ratings_enabled' => 1, 'qr_enabled' => 1] + $c->all());
        $shell = $t->kernel->get(AdminShell::class);
        $doc   = static function (Actor $actor, string $page) use ($t, $shell): string {
            $t->actor->set($actor);
            return $shell->document($shell->menu($actor), $page, ['title' => 'T', 'body' => ''], [
                'site' => 'S', 'account' => 'a', 'logout' => '', 'logoutText' => '',
            ], static fn (string $rel): string => '/nonexistent/' . $rel);
        };
        $html = $doc(Actor::manager(1), 'rzv-services');
        self::assertStringContainsString('<span class="rzv-grav-menu__head">Bookings</span>', $html);
        self::assertStringContainsString('<span class="rzv-grav-menu__head">Staff and resources</span>', $html);
        self::assertSame(7, substr_count($html, 'class="rzv-grav-menu__group"'));
        $off = '#<li class="off" data-slug="rzv-waitlist" aria-disabled="true">'
            . '<span title="Turned off in Settings">Waitlist</span>'
            . '<a class="rzv-grav-menu__on" href="[^"]*rzv-settings[^"]*tab=booking">Turn on</a></li>#';
        self::assertMatchesRegularExpression($off, $html);
        self::assertDoesNotMatchRegularExpression('#<li[^>]*><a href="[^"]*rzv-waitlist"#', $html);
        $ratings = '#<li data-slug="rzv-ratings"><a href="[^"]*rzv-ratings">Ratings</a></li>#';
        self::assertMatchesRegularExpression($ratings, $html);
        // Bez roly nastavení: položka je sivá, ale bez odkazu na zapnutie.
        $html = $doc(Actor::manager(1)->withSettings(false), 'rzv-services');
        self::assertStringContainsString('<span title="Turned off in Settings">Waitlist</span></li>', $html);
        self::assertStringNotContainsString('rzv-grav-menu__on', $html);
        // Otvorená stránka vypnutej funkcie ostane bežnou položkou.
        $html = $doc(Actor::manager(1), 'rzv-waitlist');
        $cur = '#<li class="current" data-slug="rzv-waitlist"><a href="[^"]*rzv-waitlist">Waitlist</a></li>#';
        self::assertMatchesRegularExpression($cur, $html);
        // Pracovník: jedna položka bez skupín.
        $html = $doc(Actor::worker(3, 5), AdminShell::CALENDAR);
        self::assertStringNotContainsString('rzv-grav-menu__group', $html);
        self::assertStringContainsString('>My calendar</a></li>', $html);
    }

    /**
     * @dataProvider databases
     */
    public function testGoogleAndExportNeedRights(string $driver): void
    {
        $t     = $this->kernel($driver);
        $shell = $t->kernel->get(AdminShell::class);
        self::assertNull($shell->google(Actor::manager(1)->withSettings(false), []));
        $url = $shell->google(Actor::manager(1), ['state' => 'x', 'code' => 'y']);
        self::assertSame($t->kernel->urls()->admin('rzv-sync'), $url, 'neplatný state vráti na synchronizáciu');
        self::assertNull($shell->export(Actor::manager(1), false, ['what' => 'customers']));
        self::assertNull($shell->export(Actor::worker(2), true, ['what' => 'customers']));
        $file = $shell->export(Actor::manager(1), true, ['what' => 'customers']);
        self::assertNotNull($file);
        self::assertStringContainsString('csv', $file['content_type']);
    }

    /**
     * @dataProvider databases
     */
    public function testStandalonePages(string $driver): void
    {
        $t     = $this->kernel($driver);
        $pages = $t->kernel->get(StandalonePages::class);
        self::assertNull($pages->handle('GET', [], []));
        self::assertNull($pages->handle('GET', ['rzv_voucher' => 'unknown-token-xxxxxxxx'], []));
        self::assertNull($pages->handle('GET', ['rzv_rate' => 'unknown-token-xxxxxxxx'], []));
        $ics = $pages->handle('GET', ['rzv_ical' => '1-bad'], []);
        self::assertNotNull($ics);
        self::assertSame(404, $ics->status());
        $headers = StandalonePages::headers($ics);
        self::assertSame('Wed, 11 Jan 1984 05:00:00 GMT', $headers['Expires']);
    }

    /**
     * @dataProvider databases
     */
    public function testLoginPage(string $driver): void
    {
        $t    = $this->kernel($driver, ['business_name' => 'Salón']);
        $page = $t->kernel->get(LoginPage::class);
        $html = $page->login('/login', 'csrf"1', '/password-reset', 'a@b.test', $page->invalid());
        self::assertStringContainsString('<input type="hidden" name="_wpnonce" value="csrf&quot;1">', $html);
        self::assertStringContainsString('value="a@b.test"', $html);
        self::assertStringContainsString('Invalid email or password.', $html);
        self::assertStringContainsString('<title>Log in ‹ Salón</title>', $html);
        self::assertStringContainsString('href="/password-reset"', $html);
        $reset = $page->reset('/password-reset', 'c', 7, 'tok', '/login');
        self::assertStringContainsString('name="u" value="7"', $reset);
        self::assertStringContainsString('name="token" value="tok"', $reset);
        self::assertStringContainsString('at least 10 characters', $reset);
        self::assertStringContainsString('Reset password', $page->forgot('/password-reset', 'c', '/login'));
        $mail = $page->resetMail('https://a.prenota.test/password-reset?u=7&token=t', 'Salón');
        self::assertSame('Set a new password – Salón', $mail['subject']);
        self::assertStringContainsString("\nhttps://a.prenota.test/password-reset?u=7&token=t\n", $mail['body']);
        self::assertSame('Log out', $page->logout());
        self::assertSame("frame-ancestors 'self'", LoginPage::HEADERS['Content-Security-Policy']);
    }
}
