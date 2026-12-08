<?php

/**
 * - Test základu API: požiadavka, odpoveď, trasy, smerovač a obmedzenie pokusov.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Api;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Api\Request;
use Prenota\Core\Api\Response;
use Prenota\Core\Api\Route;
use Prenota\Core\Api\Router;
use Prenota\Core\Api\Routes;
use Prenota\Core\Api\Throttle;
use Prenota\Core\Auth\Actor;
use Prenota\Core\DomainError;
use Prenota\Core\Tests\TestKernel;

final class ApiTest extends TestCase
{
    public function testRequest(): void
    {
        $h = ['Stripe_Signature' => 'x'];
        $r = new Request('post', '/bookings', ['a' => '1'], ['b' => 2], $h, '{"b":2}', '10.0.0.1');
        self::assertSame('POST', $r->method());
        self::assertSame('/bookings', $r->route());
        self::assertSame('1', $r->param('a'));
        self::assertNull($r->param('z'));
        self::assertSame(['b' => 2], $r->input(), 'JSON má prednosť');
        self::assertSame('x', $r->header('stripe-signature'));
        self::assertSame('', $r->header('x-none'));
        self::assertSame('{"b":2}', $r->body());
        self::assertSame('10.0.0.1', $r->ip());
        $empty = new Request('GET', '/x', ['a' => '1'], []);
        self::assertSame(['a' => '1'], $empty->input(), 'prázdny JSON → parametre');
        $w = $r->withParams(['a' => '9', 'id' => '5']);
        self::assertSame('9', $w->param('a'));
        self::assertSame('1', $r->param('a'), 'pôvodná požiadavka sa nemení');
    }

    public function testResponse(): void
    {
        $j = Response::json(['ok' => true], 201, ['X-A' => '1']);
        self::assertSame(201, $j->status());
        self::assertSame(['ok' => true], $j->data());
        self::assertSame(['X-A' => '1'], $j->headers());
        self::assertSame('', $j->redirectUrl());
        self::assertFalse($j->isPage());
        self::assertSame('', $j->body());
        $p = Response::page('<p>x</p>', 'text/html; charset=utf-8', 404, ['X-Robots-Tag' => 'noindex']);
        self::assertTrue($p->isPage());
        self::assertSame('<p>x</p>', $p->body());
        self::assertSame(404, $p->status());
        self::assertSame(['Content-Type' => 'text/html; charset=utf-8', 'X-Robots-Tag' => 'noindex'], $p->headers());
        self::assertTrue(Response::page('')->isPage(), 'aj prázdna stránka je stránka');
        $r = Response::redirect('https://checkout.example/x');
        self::assertSame(303, $r->status());
        self::assertSame('https://checkout.example/x', $r->redirectUrl());
        self::assertSame('https://checkout.example/x', $r->headers()['Location']);
    }

    public function testRouteMatchAndAccess(): void
    {
        $route = new Route('/manage/(?P<token>[a-zA-Z0-9]+)/cancel', 'POST', Router::class, 'x', Route::PUBLIC);
        self::assertSame(['token' => 'abc9'], $route->match('post', '/manage/abc9/cancel'));
        self::assertNull($route->match('GET', '/manage/abc9/cancel'));
        self::assertNull($route->match('POST', '/manage/ab-c/cancel'));
        self::assertNull($route->match('POST', '/x/manage/abc/cancel'));
        $m = new Route('/a', 'GET', Router::class, 'x', Route::MANAGER);
        $c = new Route('/a', 'GET', Router::class, 'x', Route::CALENDAR);
        self::assertTrue($route->allows(Actor::guest()));
        self::assertTrue($m->allows(Actor::manager()));
        self::assertFalse($m->allows(Actor::worker(3)));
        self::assertTrue($c->allows(Actor::worker(3)));
        self::assertFalse($c->allows(Actor::guest()));
        $s = new Route('/a', 'GET', Router::class, 'x', Route::SETTINGS);
        self::assertTrue($s->allows(Actor::manager()));
        self::assertFalse($s->allows(Actor::manager()->withSettings(false)));
        self::assertFalse($s->allows(Actor::worker(3)));
        self::assertFalse((new Route('/a', 'GET', Router::class, 'x', 'iné'))->allows(Actor::manager()));
    }

    public function testRoutesHaveHandlers(): void
    {
        $seen = [];
        foreach (Routes::all() as $r) {
            self::assertTrue(method_exists($r->handlerClass(), $r->action()), $r->handlerClass() . '::' . $r->action());
            self::assertContains($r->access(), [Route::PUBLIC, Route::MANAGER, Route::CALENDAR, Route::SETTINGS]);
            $key = $r->method() . ' ' . $r->path();
            self::assertArrayNotHasKey($key, $seen, 'trasa dvakrát: ' . $key);
            $seen[$key] = true;
        }
        self::assertCount(37, $seen);
    }

    public function testRouterFindAndHandle(): void
    {
        $k = (new TestKernel())->kernel;
        $router = $k->get(Router::class);
        $found  = $router->find('GET', '/admin/bookings/12');
        self::assertNotNull($found);
        self::assertSame('get', $found[0]->action());
        self::assertSame(['id' => '12'], $found[1]);
        $post = $router->find('POST', '/admin/bookings/12');
        self::assertSame('update', $post ? $post[0]->action() : null);
        self::assertNull($router->find('GET', '/neexistuje'));

        $route = new Route('/x', 'GET', ApiTestHandler::class, 'ok', Route::PUBLIC);
        $res   = $router->handle($route, new Request('GET', '/x', ['n' => '3']));
        self::assertSame(200, $res->status());
        self::assertSame(['n' => '3'], $res->data());
        $created = new Route('/x', 'GET', ApiTestHandler::class, 'created', Route::PUBLIC);
        $res     = $router->handle($created, new Request('GET', '/x'));
        self::assertSame(201, $res->status());
        $this->expectException(DomainError::class);
        $router->handle(new Route('/x', 'GET', ApiTestHandler::class, 'fail', Route::PUBLIC), new Request('GET', '/x'));
    }

    public function testThrottle(): void
    {
        $t   = new TestKernel();
        $thr = $t->kernel->get(Throttle::class);
        $req = new Request('POST', '/bookings', [], null, [], '', '10.0.0.1');
        $thr->hit($req, 'book', 2);
        $thr->hit($req, 'book', 2);
        $thr->hit(new Request('POST', '/bookings', [], null, [], '', '10.0.0.2'), 'book', 2);
        $t->actor->set(Actor::manager());
        $thr->hit($req, 'book', 2);
        $t->actor->set(Actor::guest());
        try {
            $thr->hit($req, 'book', 2);
            self::fail('tretí pokus z rovnakej IP musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_throttle', $e->errorCode());
            self::assertSame(429, $e->status());
        }
    }
}
