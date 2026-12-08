<?php

/**
 * - Test častí app bez servera: slug a predpona MySQL, konfigurácia (zápis s právami 600), firma podľa hlavičky Host.
 * - Test adries firmy (TenantUrls), návratu po prihlásení (AuthPages::back) a povolených súborov (Assets).
 */

declare(strict_types=1);

namespace Prenota\App\Tests;

use PHPUnit\Framework\TestCase;
use Prenota\App\App;
use Prenota\App\Assets;
use Prenota\App\AuthPages;
use Prenota\App\Config;
use Prenota\App\Slug;
use Prenota\App\TenantUrls;
use Prenota\Core\Storage\Schema;

final class AppTest extends TestCase
{
    /**
     * @return array<string,mixed>
     */
    private static function values(string $dir): array
    {
        return [
            'storage'     => ['mode' => 'sqlite'],
            'base_domain' => 'prenota.localhost',
            'scheme'      => 'http',
            'port'        => 8095,
            'data_dir'    => $dir . '/data',
            'secret'      => str_repeat('ab', 32),
            'locale'      => 'sk_SK',
            'timezone'    => 'Europe/Bratislava',
            'smtp'        => ['host' => '127.0.0.1', 'port' => 2525, 'from' => 'noreply@prenota.localhost'],
        ];
    }

    public function testSlug(): void
    {
        foreach (['ab', 'salon-1', 'a' . str_repeat('b', 30)] as $ok) {
            self::assertTrue(Slug::valid($ok), $ok);
        }
        $wrong = ['a', '-ab', 'Ab', 'a_b', 'a.b', '../x', 'a/b', 'a' . str_repeat('b', 31), 'www', '', "ab\n"];
        foreach ($wrong as $bad) {
            self::assertFalse(Slug::valid($bad), $bad);
        }
        self::assertSame('t_moj_salon_rzv_', Slug::mysqlPrefix('moj-salon'));
        $longest = 0;
        foreach (array_merge(Schema::tables(), ['app_users', 'app_options']) as $t) {
            $longest = max($longest, strlen(Slug::mysqlPrefix('a' . str_repeat('b', 30)) . $t));
        }
        self::assertLessThanOrEqual(64, $longest, 'názov tabuľky MySQL má najviac 64 znakov');
        $this->expectException(\InvalidArgumentException::class);
        Slug::mysqlPrefix('../etc');
    }

    public function testConfigWriteLoadAndUrls(): void
    {
        $dir  = sys_get_temp_dir() . '/prenota-app-' . bin2hex(random_bytes(4));
        $file = $dir . '/config/app.php';
        Config::write($file, self::values($dir));
        self::assertSame(0600, fileperms($file) & 0777);
        $cfg = Config::load($file);
        self::assertNotNull($cfg);
        self::assertSame('sqlite', $cfg->mode());
        self::assertSame('http://salon.prenota.localhost:8095', $cfg->tenantUrl('salon'));
        self::assertFalse($cfg->secureCookies());
        self::assertSame('', $cfg->charset());
        self::assertNull(Config::load($dir . '/missing.php'));
        $https = new Config(['scheme' => 'https', 'port' => 443] + self::values($dir));
        self::assertSame('https://salon.prenota.localhost', $https->tenantUrl('salon'));
        self::assertTrue($https->secureCookies());
        $mysql = new Config(['storage' => ['mode' => 'mysql', 'dsn' => 'mysql:host=x', 'collation' => 'x; DROP']]
            + self::values($dir));
        self::assertSame('DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $mysql->charset());
        foreach (
            [
                ['storage' => ['mode' => 'pgsql']],
                ['storage' => ['mode' => 'mysql']],
                ['base_domain' => 'bad domain'],
                ['secret' => 'short'],
                ['scheme' => 'ftp'],
            ] as $bad
        ) {
            try {
                (new Config($bad + self::values($dir)))->validate();
                self::fail((string) json_encode($bad));
            } catch (\RuntimeException $e) {
                self::assertStringStartsWith('Config: ', $e->getMessage());
            }
        }
        unlink($file);
        rmdir(dirname($file));
        rmdir($dir);
    }

    public function testTenantFromHost(): void
    {
        $app = App::create(new Config(self::values(sys_get_temp_dir())));
        self::assertSame('salon', $app->slugFromHost('salon.prenota.localhost'));
        self::assertSame('salon', $app->slugFromHost('Salon.Prenota.Localhost:8095'));
        self::assertNull($app->slugFromHost('prenota.localhost'));
        self::assertNull($app->slugFromHost('evil.com'));
        self::assertNull($app->slugFromHost('salon.prenota.localhost.evil.com'));
        self::assertNull($app->slugFromHost('a.b.prenota.localhost'));
        self::assertNull($app->slugFromHost('www.prenota.localhost'));
        self::assertNull($app->slugFromHost('..%2f.prenota.localhost'));
        self::assertNull($app->slugFromHost(''));
    }

    public function testTenantUrls(): void
    {
        $u = new TenantUrls('https://salon.prenota.sk/');
        self::assertSame('https://salon.prenota.sk/', $u->home());
        self::assertSame('https://salon.prenota.sk/?rzv_manage=abc', $u->booking(['rzv_manage' => 'abc']));
        self::assertSame('https://salon.prenota.sk/api/rzv/v1/pay/5', $u->rest('pay/5'));
        self::assertSame('https://salon.prenota.sk/admin', $u->admin('rzv-calendar'));
        $edit = 'https://salon.prenota.sk/admin/rzv-bookings?edit=5';
        self::assertSame($edit, $u->admin('rzv-bookings', ['edit' => 5]));
        self::assertSame('https://salon.prenota.sk/assets/vendor/qrcode.js', $u->asset('assets/vendor/qrcode.js'));
    }

    public function testLoginRedirectAndAssets(): void
    {
        self::assertSame('/admin/rzv-bookings', AuthPages::back('/admin/rzv-bookings'));
        self::assertSame('/admin/rzv-bookings?edit=5', AuthPages::back('/admin/rzv-bookings?edit=5'));
        foreach (['https://evil.com', '//evil.com/admin', '/admin/../x', '/login', '', "/admin\r\nX: y"] as $bad) {
            self::assertSame('/admin', AuthPages::back($bad), $bad);
        }
        $js = Assets::serve('/admin-ui/calendar.js');
        self::assertNotNull($js);
        self::assertSame(200, $js->status());
        self::assertStringStartsWith('application/javascript', $js->headers()['Content-Type']);
        self::assertSame(200, Assets::serve('/assets/vendor/qrcode.js')?->status());
        self::assertSame(404, Assets::serve('/admin-ui/../core/src/Kernel.php')?->status());
        self::assertSame(404, Assets::serve('/assets/admin.js')?->status(), 'len zoznam povolených súborov');
        self::assertNull(Assets::serve('/'));
        self::assertNull(Assets::serve('/admin'));
    }
}
