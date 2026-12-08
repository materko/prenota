<?php

/**
 * - Test portov pre samostatnú app: FileCache, OptionsConfig, mená zámkov MysqlLock a Defaults::callbacks.
 * - Test obmedzenia pokusov bez započítania (Throttle::blocked, clear) a hlavičiek z $_SERVER (Dispatcher::headers).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Support;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Api\Dispatcher;
use Prenota\Core\Api\Request;
use Prenota\Core\Api\Throttle;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Settings\Defaults;
use Prenota\Core\Storage\MysqlLock;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Support\ArrayOptions;
use Prenota\Core\Support\FileCache;
use Prenota\Core\Support\FixedClock;
use Prenota\Core\Support\L10nTranslator;
use Prenota\Core\Support\OptionsConfig;
use Prenota\Core\Tests\TestKernel;

final class AppSupportTest extends TestCase
{
    public function testFileCache(): void
    {
        $dir   = sys_get_temp_dir() . '/prenota-cache-' . bin2hex(random_bytes(4)) . '/sub';
        $clock = FixedClock::at('2027-03-10 14:00:00', 'Europe/Bratislava');
        $a     = new FileCache($dir, $clock);
        self::assertNull($a->get('rzv_thr_x'));
        $a->set('rzv_thr_x', 3, 60);
        $a->set('state{1}/@', ['a' => 'ž'], 10);
        self::assertSame(0700, fileperms($dir) & 0777);
        $b = new FileCache($dir, $clock);
        self::assertSame(3, $b->get('rzv_thr_x'), 'iný objekt (iná požiadavka) vidí hodnotu');
        self::assertSame(['a' => 'ž'], $b->get('state{1}/@'));
        $b->delete('rzv_thr_x');
        self::assertNull($a->get('rzv_thr_x'));
        $clock->advance(11);
        self::assertNull($a->get('state{1}/@'), 'po platnosti');
        $a->set('k1', 1, 5);
        $a->set('k2', 2, 100);
        $clock->advance(6);
        self::assertSame(1, $a->prune());
        self::assertSame(2, $a->get('k2'));
        foreach (glob($dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($dir);
        rmdir(dirname($dir));
    }

    public function testOptionsConfig(): void
    {
        $opts  = new ArrayOptions();
        $calls = 0;
        $lang  = 'en';
        $cfg   = new OptionsConfig(
            $opts,
            static function () use (&$calls, &$lang): array {
                $calls++;
                return ['business_name' => 'Firma', 'title' => 'Title ' . $lang, 'n' => 1];
            },
            static fn (array $all): array => array_diff_key($all, ['skip' => 1]),
            static function () use (&$lang): string {
                return $lang;
            }
        );
        self::assertSame('Firma', $cfg->get('business_name'));
        self::assertSame('d', $cfg->get('missing', 'd'));
        $cfg->save(['business_name' => 'Salón', 'skip' => 'x']);
        self::assertSame(['business_name' => 'Salón'], $opts->get(OptionsConfig::OPTION));
        self::assertSame(['business_name' => 'Salón', 'title' => 'Title en', 'n' => 1], $cfg->all());
        self::assertSame(1, $calls, 'predvolené sa pamätajú');
        $lang = 'sk';
        self::assertSame('Title sk', $cfg->get('title'));
        self::assertSame(2, $calls);
        $opts->set(OptionsConfig::OPTION, 'poškodené');
        self::assertSame('Firma', $cfg->get('business_name'), 'zlá hodnota voľby = predvolené');
    }

    public function testMysqlLockNames(): void
    {
        $db = PdoConnection::sqlite(':memory:');
        self::assertSame('t_salon_rzv_prenota-migrate', (new MysqlLock($db, 't_salon_rzv_'))->name('prenota-migrate'));
        self::assertSame('x', (new MysqlLock($db))->name('x'));
        $long = (new MysqlLock($db, str_repeat('p', 40)))->name(str_repeat('n', 40));
        self::assertSame(64, strlen($long));
        self::assertSame(str_repeat('p', 31) . '.' . md5(str_repeat('p', 40) . str_repeat('n', 40)), $long);
    }

    public function testDefaultsCallbacks(): void
    {
        $t = new TestKernel();
        $l = new L10nTranslator(dirname(__DIR__, 3) . '/rezervacie/languages', 'en_US');
        [$defaults, $strip] = Defaults::callbacks(static fn (): Kernel => $t->kernel, $l, 'Salón', 'a@example.test');
        $all = $defaults();
        self::assertSame('Salón', $all['business_name']);
        self::assertSame('a@example.test', $all['business_email']);
        $saved = $strip(['business_name' => 'X', 'tpl_confirmed_subject' => $all['tpl_confirmed_subject']]);
        self::assertSame(['business_name' => 'X'], $saved, 'predvolený text sa neukladá');
    }

    public function testThrottleBlockedAndClear(): void
    {
        $t   = new TestKernel();
        $thr = $t->kernel->get(Throttle::class);
        $req = new Request('POST', '/login', [], null, [], '', '10.0.0.1');
        self::assertFalse($thr->blocked($req, 'login', 2));
        $thr->hit($req, 'login', 2);
        self::assertFalse($thr->blocked($req, 'login', 2));
        $thr->hit($req, 'login', 2);
        self::assertTrue($thr->blocked($req, 'login', 2));
        self::assertTrue($thr->blocked($req, 'login', 2), 'blocked() nezapočíta pokus');
        self::assertFalse($thr->blocked(new Request('POST', '/login', [], null, [], '', '10.0.0.2'), 'login', 2));
        try {
            $thr->hit($req, 'login', 2);
            self::fail('limit');
        } catch (DomainError $e) {
            self::assertSame('rzv_throttle', $e->errorCode());
            self::assertSame(429, $e->status());
        }
        $thr->clear($req, 'login');
        self::assertFalse($thr->blocked($req, 'login', 2));
        self::assertSame('rzv_throttle', Throttle::error()->errorCode());
    }

    public function testDispatcherHeaders(): void
    {
        $h = Dispatcher::headers([
            'HTTP_X_WP_NONCE' => 'abc', 'CONTENT_TYPE' => 'application/json', 'HTTP_HOST' => 'a.prenota.test',
            'REMOTE_ADDR' => '1.2.3.4', 'HTTP_X_NUM' => 5, 'CONTENT_LENGTH' => '10',
        ]);
        self::assertSame([
            'x-wp-nonce' => 'abc', 'content-type' => 'application/json', 'host' => 'a.prenota.test',
            'content-length' => '10',
        ], $h);
    }
}
