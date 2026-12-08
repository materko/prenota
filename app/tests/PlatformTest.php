<?php

/**
 * - Test častí platformy bez servera: overenie polí registrácie (SignupPages::validate) a konfigurácia lifecycle.
 * - Test hostiteľov platformy (základná doména, admin.<base_domain>), obmedzenia pokusov, záznamu Audit a I18n.
 * - Test e-mailov platformy (PlatformMailer) so zachytávačom: odosielateľ platformy, odkaz a dátum v jazyku firmy.
 */

declare(strict_types=1);

namespace Prenota\App\Tests;

use PHPUnit\Framework\TestCase;
use Prenota\App\App;
use Prenota\App\Audit;
use Prenota\App\Config;
use Prenota\App\I18n;
use Prenota\App\PlatformMailer;
use Prenota\App\RateLimit;
use Prenota\App\SignupPages;
use Prenota\App\Tenant;
use Prenota\Core\Support\ArrayCache;
use Prenota\Core\Support\FixedClock;
use Prenota\Core\Support\NullTranslator;

final class PlatformTest extends TestCase
{
    public function testSignupValidation(): void
    {
        $app = TestApp::sqlite(FixedClock::at('2027-03-10 10:00:00', 'UTC'));
        $app->registry()->create('taken', 'Taken', 't@x.test');
        $ok = [
            'business' => ' Salón Eva ', 'slug' => 'Salon-Eva', 'owner' => 'Eva', 'email' => 'Eva@X.test',
            'password' => 'owner password 1', 'terms' => '1',
        ];
        [$values, $errors] = SignupPages::validate($app, $ok);
        self::assertSame([], $errors);
        $got = [$values['business'], $values['slug'], $values['email']];
        self::assertSame(['Salón Eva', 'salon-eva', 'eva@x.test'], $got);
        $cases = [
            'business' => ['business' => ''],
            'slug'     => ['slug' => 'a'],
            'owner'    => ['owner' => ' '],
            'email'    => ['email' => 'not-mail'],
            'password' => ['password' => 'short'],
            'terms'    => ['terms' => ''],
        ];
        foreach ($cases as $field => $bad) {
            [, $errors] = SignupPages::validate($app, $bad + $ok);
            self::assertSame([$field], array_keys($errors), $field);
        }
        $slugs = ['www' => 'reserved', 'admin' => 'reserved', 'signup' => 'reserved', 'taken' => 'taken'];
        foreach ($slugs as $slug => $why) {
            [, $errors] = SignupPages::validate($app, ['slug' => $slug] + $ok);
            self::assertStringContainsString($why, $errors['slug'] ?? '', $slug);
        }
        [, $errors] = SignupPages::validate($app, ['slug' => ['x'], 'password' => ['x']] + $ok);
        self::assertSame(['slug', 'password'], array_keys($errors), 'pole namiesto textu');
        TestApp::remove(dirname($app->config()->dataDir()));
    }

    public function testConfigAndHosts(): void
    {
        $dir = sys_get_temp_dir();
        $cfg = new Config(TestApp::values($dir));
        self::assertSame(30, $cfg->lifecycle('trial_days'));
        self::assertSame(50, $cfg->lifecycle('trial_mail_limit'));
        self::assertSame([7, 1, 0], $cfg->trialWarnDays());
        self::assertSame(0, $cfg->lifecycle('unknown'));
        self::assertTrue((bool) $cfg->signup('enabled'));
        self::assertSame(24, $cfg->signupInt('token_hours'));
        self::assertSame('http://prenota.localhost:8095', $cfg->baseUrl());
        self::assertSame('http://admin.prenota.localhost:8095', $cfg->baseUrl(Config::PLATFORM_SUB));
        self::assertSame('admin.prenota.localhost', $cfg->platformHost());
        self::assertSame('', $cfg->termsUrl());
        self::assertSame('', $cfg->payUrl());
        $own = new Config(TestApp::values($dir, [
            'lifecycle' => ['trial_days' => '14', 'trial_warn_days' => [1, 3, 'x', -1, 3], 'retention_days' => 90],
            'signup'    => ['enabled' => false, 'terms_url' => 'https://prenota.test/terms', 'per_ip_hour' => 2],
            'platform'  => ['pay_url' => 'javascript:alert(1)'],
        ]));
        self::assertSame([14, 90, 7], [
            $own->lifecycle('trial_days'), $own->lifecycle('retention_days'), $own->lifecycle('delete_warn_days'),
        ]);
        self::assertSame([3, 1], $own->trialWarnDays());
        self::assertFalse($own->signup('enabled'));
        self::assertSame(2, $own->signupInt('per_ip_hour'));
        self::assertSame('https://prenota.test/terms', $own->termsUrl());
        self::assertSame('', $own->payUrl(), 'len http(s) alebo mailto');
        self::assertSame('mailto:pay@prenota.test', (new Config(TestApp::values($dir, [
            'platform' => ['pay_url' => 'mailto:pay@prenota.test'],
        ])))->payUrl());

        $app = App::create($cfg);
        self::assertTrue($app->isBaseHost('Prenota.Localhost:8095'));
        self::assertFalse($app->isBaseHost('www.prenota.localhost'));
        self::assertTrue($app->isPlatformHost('admin.prenota.localhost'));
        self::assertFalse($app->isPlatformHost('admin.prenota.localhost.evil.com'));
        self::assertFalse($app->isBaseHost('evilprenota.localhost'));
        self::assertNull($app->slugFromHost('admin.prenota.localhost'), 'admin nie je firma');
    }

    public function testRateLimitAuditAndI18n(): void
    {
        $clock = FixedClock::at('2027-03-10 10:00:00', 'UTC');
        $rl    = new RateLimit(new ArrayCache($clock));
        self::assertTrue($rl->hit('signup', '10.0.0.1', 2));
        self::assertTrue($rl->hit('signup', '10.0.0.1', 2));
        self::assertTrue($rl->blocked('signup', '10.0.0.1', 2));
        self::assertFalse($rl->hit('signup', '10.0.0.1', 2));
        self::assertTrue($rl->hit('signup', '10.0.0.2', 2), 'iná adresa');
        self::assertTrue($rl->hit('resend', '10.0.0.1', 2), 'iná akcia');
        $rl->clear('signup', '10.0.0.1');
        self::assertTrue($rl->hit('signup', '10.0.0.1', 2));

        $file  = sys_get_temp_dir() . '/prenota-audit-' . bin2hex(random_bytes(4)) . '.log';
        $audit = new Audit($file, $clock);
        $audit->log('cli', 'suspend', 'salon', ['from' => 'trial']);
        $audit->log('cron', 'delete', 'acme', ['tables' => ['t_acme_rzv_bookings']]);
        $rows = $audit->tail();
        self::assertSame(['suspend', 'delete'], array_column($rows, 'action'));
        self::assertSame('2027-03-10T10:00:00Z', $rows[0]['time']);
        self::assertSame(0600, fileperms($file) & 0777);
        unlink($file);
        self::assertSame([], $audit->tail());

        self::assertSame('3/10/2027', I18n::date($clock->now(), 'Europe/Bratislava'));
        self::assertSame('Trial', \Prenota\App\__('Trial'));
        self::assertSame('en_US', I18n::locale());
        $null = new NullTranslator('cs_CZ');
        self::assertSame('cs_CZ', I18n::with($null, static fn (): string => I18n::locale()));
        self::assertSame('en_US', I18n::locale(), 'with() vráti pôvodný prekladač');
    }

    public function testPlatformMails(): void
    {
        $cfg  = new Config(TestApp::values(sys_get_temp_dir(), ['locale' => 'sk_SK']));
        $fake = new FakeTransport();
        $m    = new PlatformMailer($cfg, $fake);
        self::assertTrue($m->verification('eva@x.test', 'http://prenota.localhost:8095/verify?token=abc', 'Salón', 24));
        self::assertSame('eva@x.test', $fake->sent[0]['to']);
        self::assertStringContainsString('http://prenota.localhost:8095/verify?token=abc', $fake->sent[0]['body']);
        self::assertStringContainsString('24', $fake->sent[0]['body']);
        $t = Tenant::fromRow([
            'slug' => 'salon', 'name' => 'Salón', 'owner_email' => 'o@x.test', 'status' => 'trial',
            'created_at' => '2027-01-01 00:00:00', 'updated_at' => '2027-01-01 00:00:00', 'locale' => 'en_US',
        ]);
        $end = (int) strtotime('2027-04-09 10:00:00 UTC');
        self::assertTrue($m->trialWarning($t, 7, $end, 'http://salon.prenota.localhost:8095/admin'));
        self::assertSame('The trial of Salón ends soon', $fake->sent[1]['subject']);
        self::assertStringContainsString('4/9/2027', $fake->sent[1]['body'], 'jazyk firmy en_US');
        self::assertStringContainsString('/admin', $fake->sent[1]['body']);
        $sk = Tenant::fromRow(['locale' => 'sk_SK'] + [
            'slug' => 'salon', 'name' => 'Salón', 'owner_email' => 'o@x.test', 'status' => 'trial',
            'created_at' => '2027-01-01 00:00:00', 'updated_at' => '2027-01-01 00:00:00',
        ]);
        $m->deleteWarning($sk, $end, 'http://salon.prenota.localhost:8095/admin');
        self::assertStringContainsString('9. 4. 2027', $fake->sent[2]['body'], 'slovenský tvar dátumu');
        $fake->ok = false;
        $log      = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');
        try {
            self::assertFalse($m->expired($t, $end, 'x'));
        } finally {
            ini_set('error_log', $log);
        }
    }
}
