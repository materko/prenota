<?php

/**
 * - Test obsluhy HTTP bez frameworku (Api\Dispatcher): trasy, prístup, parametre, jazyk a tvar chýb REST WordPressu.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Api;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Api\Dispatcher;
use Prenota\Core\Api\Reply;
use Prenota\Core\Api\Route;
use Prenota\Core\Api\Router;
use Prenota\Core\Auth\Actor;
use Prenota\Core\Support\NullTranslator;
use Prenota\Core\Tests\TestKernel;

final class DispatcherTest extends TestCase
{
    private TestKernel $t;

    protected function setUp(): void
    {
        $this->t = new TestKernel([], new NullTranslator('sk_SK'));
        $router  = $this->t->kernel->get(Router::class);
        $router->add(new Route('/echo/(?P<id>\d+)', 'POST', DispatcherTestHandler::class, 'echo', Route::PUBLIC));
        $router->add(new Route('/echo/(?P<id>\d+)', 'GET', DispatcherTestHandler::class, 'echo', Route::PUBLIC));
        $router->add(new Route('/admin/echo', 'GET', DispatcherTestHandler::class, 'echo', Route::MANAGER));
        $router->add(new Route('/fail/(?P<kind>\w+)', 'GET', DispatcherTestHandler::class, 'fail', Route::PUBLIC));
        $router->add(new Route('/page', 'GET', DispatcherTestHandler::class, 'page', Route::PUBLIC));
        $router->add(new Route('/go', 'GET', DispatcherTestHandler::class, 'go', Route::PUBLIC));
    }

    /**
     * @param array<string,mixed>  $query
     * @param array<string,mixed>  $post
     * @param array<string,string> $headers
     */
    private function call(
        string $method,
        string $route,
        array $query = [],
        array $post = [],
        string $body = '',
        array $headers = [],
        bool $loggedIn = false
    ): Reply {
        return $this->t->kernel->get(Dispatcher::class)
            ->dispatch($method, $route, $query, $post, $body, $headers, '10.1.2.3', $loggedIn);
    }

    /**
     * @return array<string,mixed>
     */
    private static function json(Reply $r): array
    {
        $data = json_decode($r->body(), true);
        self::assertIsArray($data);
        return $data;
    }

    public function testParamsMergeLikeWordPress(): void
    {
        $r = $this->call(
            'post',
            '/echo/5/',
            ['id' => '7', 'a' => 'get', 'b' => 'get'],
            ['b' => 'post', 'c' => 'post'],
            '{"c":"json","d":[1]}',
            ['CONTENT_TYPE' => 'application/json; charset=utf-8', 'X-Test' => 'h']
        );
        self::assertSame(200, $r->status());
        self::assertSame('application/json; charset=UTF-8', $r->headers()['Content-Type']);
        $d = self::json($r);
        self::assertSame(['id' => '7', 'a' => 'get', 'b' => 'post', 'c' => 'json', 'd' => [1]], $d['params']);
        self::assertSame(['c' => 'json', 'd' => [1]], $d['json']);
        self::assertSame(
            ['POST', '/echo/5', 'h', '10.1.2.3', 'sk_SK'],
            [$d['method'], $d['route'], $d['header'], $d['ip'], $d['locale']]
        );
        $plain = self::json($this->call('POST', '/echo/5', [], [], '{"c":1}', ['Content-Type' => 'text/plain']));
        self::assertNull($plain['json'], 'JSON len pri Content-Type JSON');
        self::assertSame('{"c":1}', $plain['body']);
        self::assertSame(200, $this->call('HEAD', '/echo/1')->status(), 'HEAD ako GET');
    }

    public function testLocaleForPublicRoutesOnly(): void
    {
        self::assertSame('cs_CZ', self::json($this->call('GET', '/echo/1', ['lang' => 'cs_CZ']))['locale']);
        self::assertSame('sk_SK', $this->t->kernel->translator()->locale(), 'jazyk sa vráti');
        $this->t->actor->set(Actor::manager(1));
        self::assertSame('sk_SK', self::json($this->call('GET', '/admin/echo', ['lang' => 'cs_CZ']))['locale']);
        self::assertSame('sk_SK', self::json($this->call('GET', '/echo/1', ['lang' => ['x']]))['locale']);
    }

    public function testNoRouteAndForbidden(): void
    {
        $r = $this->call('GET', '/nope');
        self::assertSame(404, $r->status());
        self::assertSame(
            ['code' => 'rest_no_route', 'message' => 'No route was found matching the URL and request method.',
                'data' => ['status' => 404]],
            self::json($r)
        );
        self::assertSame(404, $this->call('DELETE', '/echo/1')->status(), 'iná metóda');
        $guest = $this->call('GET', '/admin/echo');
        self::assertSame(401, $guest->status());
        self::assertSame('rest_forbidden', self::json($guest)['code']);
        self::assertSame(403, $this->call('GET', '/admin/echo', [], [], '', [], true)->status());
        self::assertSame(401, $this->call('GET', '/admin/bootstrap')->status(), 'trasa jadra pre správcu');
        $this->t->actor->set(Actor::manager(1));
        self::assertSame(200, $this->call('GET', '/admin/echo')->status());
    }

    public function testSessionToken(): void
    {
        $call = fn (string $route, bool $in, string $token): Reply => $this->t->kernel->get(Dispatcher::class)
            ->dispatch('GET', $route, [], [], '', [], '10.1.2.3', $in, $token);
        $cookie = [
            'code' => 'rest_cookie_invalid_nonce', 'message' => 'Cookie check failed', 'data' => ['status' => 403],
        ];
        $this->t->actor->set(Actor::manager(1));
        self::assertSame(200, $call('/admin/echo', true, Dispatcher::TOKEN_VALID)->status());
        self::assertSame(200, $call('/admin/echo', true, Dispatcher::TOKEN_NONE)->status(), 'vrstva bez tokenu');
        $missing = $call('/admin/echo', true, Dispatcher::TOKEN_MISSING);
        self::assertSame(403, $missing->status());
        self::assertSame($cookie, self::json($missing));
        self::assertSame($cookie, self::json($call('/admin/echo', true, Dispatcher::TOKEN_INVALID)));
        self::assertSame(200, $call('/echo/1', true, Dispatcher::TOKEN_MISSING)->status(), 'verejná bez tokenu');
        self::assertSame(403, $call('/echo/1', true, Dispatcher::TOKEN_INVALID)->status(), 'zlý token ako WordPress');
        self::assertSame(403, $call('/nope', true, Dispatcher::TOKEN_INVALID)->status(), 'pred hľadaním trasy');
        $this->t->actor->set(Actor::guest());
        self::assertSame(401, $call('/admin/echo', false, Dispatcher::TOKEN_MISSING)->status(), 'neprihlásený');
        self::assertSame(200, $call('/echo/1', false, Dispatcher::TOKEN_INVALID)->status(), 'neprihlásený');
    }

    public function testDomainErrorShape(): void
    {
        $r = $this->call('GET', '/fail/status');
        self::assertSame(422, $r->status());
        self::assertSame(
            ['code' => 'rzv_x', 'message' => 'Zlé', 'data' => ['status' => 422, 'field' => 'email']],
            self::json($r)
        );
        $bare = $this->call('GET', '/fail/bare');
        self::assertSame(500, $bare->status(), 'bez stavu 500 ako vo WordPresse');
        self::assertSame(['code' => 'rzv_y', 'message' => 'Bez stavu', 'data' => null], self::json($bare));
    }

    public function testPageAndRedirect(): void
    {
        $p = $this->call('GET', '/page');
        self::assertSame(203, $p->status());
        self::assertSame('<p>ž</p>', $p->body());
        self::assertSame(['Content-Type' => 'text/html; charset=utf-8', 'X-Robots-Tag' => 'noindex'], $p->headers());
        $g = $this->call('GET', '/go');
        self::assertSame(303, $g->status());
        self::assertSame(['Location' => 'https://pay.example/x'], $g->headers());
        self::assertSame('', $g->body());
        $e = Dispatcher::error('c', 'm', 418);
        self::assertSame('{"code":"c","message":"m","data":{"status":418}}', $e->body());
        self::assertSame('"\u017e\/x"', Dispatcher::json('ž/x')->body(), 'kódovanie ako wp_json_encode');
    }
}
