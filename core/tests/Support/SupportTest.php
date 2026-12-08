<?php

/**
 * - Test jednoduchých implementácií portov v Support a hodnotových objektov Actor a HttpResponse.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Support;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Auth\Actor;
use Prenota\Core\Http\HttpError;
use Prenota\Core\Http\HttpResponse;
use Prenota\Core\Support\ArrayCache;
use Prenota\Core\Support\ArrayConfig;
use Prenota\Core\Support\FixedClock;
use Prenota\Core\Support\ListenerEvents;
use Prenota\Core\Support\NullTranslator;
use Prenota\Core\Support\StaticActor;
use Prenota\Core\Support\StaticUrls;
use Prenota\Core\Support\SystemClock;
use Prenota\Core\Tests\TestKernel;

final class SupportTest extends TestCase
{
    public function testClocks(): void
    {
        $tz  = new \DateTimeZone('Europe/Prague');
        $sys = new SystemClock($tz);
        self::assertSame($tz, $sys->timezone());
        self::assertEqualsWithDelta(time(), $sys->now(), 2);

        $c = FixedClock::at('2027-01-01 00:00:00', 'Europe/Bratislava');
        self::assertSame(1798758000, $c->now());
        $c->advance(90);
        self::assertSame(1798758090, $c->now());
        self::assertSame('Europe/Bratislava', $c->timezone()->getName());
    }

    public function testArrayConfig(): void
    {
        $c = new ArrayConfig(['a' => 1, 'n' => null]);
        self::assertSame(1, $c->get('a'));
        self::assertSame('x', $c->get('chyba', 'x'));
        self::assertSame('x', $c->get('n', 'x'), 'null ako chýbajúci kľúč (rovnako ako Settings::get)');
        self::assertSame(['a' => 1, 'n' => null], $c->all());
        $c->save(['b' => 2]);
        self::assertSame(['b' => 2], $c->all(), 'save nahradí všetky nastavenia');
        self::assertNull($c->get('a'));
    }

    public function testNullTranslator(): void
    {
        $t = new NullTranslator();
        self::assertSame('Hello', $t->translate('Hello', 'ctx'));
        self::assertSame('one', $t->plural('one', 'many', 1));
        self::assertSame('many', $t->plural('one', 'many', 0));
        $inside = $t->withLocale('cs_CZ', fn (): string => $t->locale());
        self::assertSame('cs_CZ', $inside);
        self::assertSame('en_US', $t->locale(), 'jazyk sa vráti');
        self::assertSame('en_US', $t->siteLocale(), 'jazyk webu = jazyk textov');
        self::assertSame('sk_SK', (new NullTranslator('cs_CZ', 'sk_SK'))->siteLocale());
        self::assertSame('en_US', $t->withLocale('', fn (): string => $t->locale()));
        try {
            $t->withLocale('sk_SK', function (): void {
                throw new \RuntimeException('x');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('en_US', $t->locale(), 'jazyk sa vráti aj po výnimke');
        }
    }

    public function testArrayCacheExpires(): void
    {
        $clock = FixedClock::at('2027-01-01 12:00:00', 'UTC');
        $c     = new ArrayCache($clock);
        self::assertNull($c->get('k'));
        $c->set('k', ['v'], 60);
        self::assertSame(['v'], $c->get('k'));
        $clock->advance(59);
        self::assertSame(['v'], $c->get('k'));
        $clock->advance(1);
        self::assertNull($c->get('k'), 'po 60 s neplatné');
        $c->set('k', 1, 60);
        $c->delete('k');
        self::assertNull($c->get('k'));
    }

    public function testListenerEventsOrderAndFilter(): void
    {
        $e   = new ListenerEvents();
        $log = [];
        $e->listen('a', function (string $s) use (&$log): void {
            $log[] = 'p10-1:' . $s;
        });
        $e->listen('a', function (string $s) use (&$log): void {
            $log[] = 'p5:' . $s;
        }, 5);
        $e->listen('a', function (string $s) use (&$log): void {
            $log[] = 'p10-2:' . $s;
        });
        $e->dispatch('a', 'x');
        self::assertSame(['p5:x', 'p10-1:x', 'p10-2:x'], $log);
        $e->dispatch('bez-poslucháča');

        self::assertSame(3, $e->filter('f', 3));
        $e->listen('f', fn (int $v, int $add): int => $v + $add);
        $e->listen('f', fn (int $v, int $add): int => $v * 2, 20);
        self::assertSame(10, $e->filter('f', 3, 2));
    }

    public function testStaticUrls(): void
    {
        $u = new StaticUrls('https://firma.example/', '/rezervacia/');
        self::assertSame('https://firma.example/', $u->home());
        self::assertSame('https://firma.example/a/b', $u->home('a/b'));
        self::assertSame('https://firma.example/rezervacia/', $u->booking());
        self::assertSame('https://firma.example/rezervacia/?rzv_manage=t%26k', $u->booking(['rzv_manage' => 't&k']));
        self::assertSame('https://firma.example/api/rzv/v1', $u->rest());
        self::assertSame('https://firma.example/api/rzv/v1/pay/5', $u->rest('/pay/5'));
        self::assertSame('https://firma.example/assets/vendor/qrcode.js', $u->asset('assets/vendor/qrcode.js'));
        $admin = $u->admin('rzv-bookings', ['edit' => 5]);
        self::assertSame('https://firma.example/admin/?page=rzv-bookings&edit=5', $admin);
        $q = new StaticUrls('https://firma.example', '/?page=7');
        self::assertSame('https://firma.example/?page=7&a=1', $q->booking(['a' => '1']));
    }

    public function testListScheduler(): void
    {
        $s = new \Prenota\Core\Support\ListScheduler();
        $s->once('rezervacie_x');
        $s->once('rezervacie_x', 99);
        $s->once('rezervacie_y', 50);
        self::assertSame(['rezervacie_x' => 0, 'rezervacie_y' => 50], $s->queued, 'druhé naplánovanie sa ignoruje');
        $e   = new ListenerEvents();
        $ran = [];
        $e->listen('rezervacie_x', function () use (&$ran): void {
            $ran[] = 'x';
        });
        $s->run($e);
        self::assertSame(['x'], $ran);
        self::assertSame([], $s->queued);
    }

    public function testActor(): void
    {
        $m = Actor::manager();
        self::assertTrue($m->isManager());
        self::assertSame(0, $m->workerId());
        self::assertTrue($m->calendar());
        $w = Actor::worker(7);
        self::assertTrue($w->isWorker());
        self::assertFalse($w->isManager());
        self::assertSame(7, $w->workerId());
        self::assertTrue($w->calendar());
        $g = Actor::guest();
        self::assertSame('guest', $g->role());
        self::assertSame(-1, $g->workerId());
        self::assertFalse($g->calendar());
        self::assertSame(0, $g->userId());
        self::assertSame(12, Actor::guest(12)->userId());
        self::assertSame(3, Actor::manager(3)->userId());
        self::assertSame(4, Actor::worker(7, 4)->userId());
        self::assertTrue($m->settings(), 'správca smie meniť nastavenia');
        self::assertFalse($w->settings());
        self::assertFalse($g->settings());
        $m2 = $m->withSettings(false);
        self::assertFalse($m2->settings());
        self::assertTrue($m->settings(), 'withSettings vráti kópiu');
        self::assertTrue($m2->isManager());
        self::assertTrue(Actor::worker(7, 4)->withSettings(true)->settings());
        self::assertSame(4, Actor::worker(7, 4)->withSettings(true)->userId());
        $p = new StaticActor($g);
        $p->set($w);
        self::assertSame($w, $p->current());
        $this->expectException(\InvalidArgumentException::class);
        Actor::worker(0);
    }

    public function testHttpResponse(): void
    {
        $r = new HttpResponse(201, '{"id":5}', ['Content-Type' => 'application/json', 'ETag' => '"x"']);
        self::assertTrue($r->ok());
        self::assertSame(['id' => 5], $r->json());
        self::assertSame('"x"', $r->header('etag'));
        self::assertSame('application/json', $r->header('CONTENT-TYPE'));
        self::assertSame('', $r->header('chyba'));
        self::assertSame(['content-type' => 'application/json', 'etag' => '"x"'], $r->headers);
        self::assertFalse((new HttpResponse(404, 'x'))->ok());
        self::assertNull((new HttpResponse(200, 'nie json'))->json());
    }

    public function testTestKernelHttpQueue(): void
    {
        $t              = new TestKernel();
        $t->responses[] = new HttpError('timeout');
        try {
            $t->kernel->http()->request('GET', 'https://a.example');
            self::fail('čaká sa HttpError');
        } catch (HttpError $e) {
            self::assertSame('timeout', $e->getMessage());
        }
        self::assertSame(200, $t->kernel->http()->request('POST', 'https://b.example', ['body' => 'x'])->status);
        $expected = [['GET', 'https://a.example', []], ['POST', 'https://b.example', ['body' => 'x']]];
        self::assertSame($expected, $t->requests);
        self::assertTrue($t->kernel->mail()->send('a@b.example', 'S', 'B'));
        self::assertSame('S', $t->mails[0]['subject']);
    }
}
