<?php

/**
 * - Test trás stromu katalógu /admin/tree (GET a POST) cez smerovač jadra.
 * - Trasy sú len pre správcu, chyby uloženia majú stav 400 a 409.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Api;

use Prenota\Core\Api\Request;
use Prenota\Core\Api\Response;
use Prenota\Core\Api\Route;
use Prenota\Core\Api\Router;
use Prenota\Core\Auth\Actor;
use Prenota\Core\DomainError;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class CatalogApiTest extends DomainTestCase
{
    public function testTreeRoutesAreForManagerOnly(): void
    {
        $router = (new TestKernel())->kernel->get(Router::class);
        foreach (['GET', 'POST'] as $method) {
            $found = $router->find($method, '/admin/tree');
            self::assertNotNull($found);
            self::assertSame(Route::MANAGER, $found[0]->access());
            self::assertTrue($found[0]->allows(Actor::manager()));
            self::assertFalse($found[0]->allows(Actor::worker(3)));
            self::assertFalse($found[0]->allows(Actor::guest()));
        }
    }

    /**
     * @dataProvider databases
     */
    public function testGetAndSaveTree(string $driver): void
    {
        $t  = $this->kernel($driver, ['currency' => 'CZK']);
        $t->actor->set(Actor::manager());
        $cat = Fixtures::insert($t->kernel->db(), 'categories', ['name' => 'Hair']);
        Fixtures::insert($t->kernel->db(), 'services', ['name' => 'Cut', 'category_id' => $cat]);

        $res = $this->call($t, 'GET', '/admin/tree');
        self::assertSame(200, $res->status());
        $tree = $res->data();
        self::assertSame(1, $tree['rev']);
        self::assertSame('CZK', $tree['currency']);
        self::assertSame(['Cut'], array_column($tree['categories'][0]['services'], 'name'));

        $tree['categories'][0]['services'][0]['name'] = 'Cut short';
        $res = $this->call($t, 'POST', '/admin/tree', ['_locale' => 'user'], $tree);
        self::assertSame(200, $res->status());
        self::assertSame(2, $res->data()['rev']);
        self::assertSame([], $res->data()['notes']);
        self::assertSame('Cut short', $res->data()['categories'][0]['services'][0]['name']);

        try {
            $this->call($t, 'POST', '/admin/tree', [], $tree);
            self::fail('zastaraná revízia musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame(['rzv_conflict', 409], [$e->errorCode(), $e->status()]);
        }
        try {
            $this->call($t, 'POST', '/admin/tree', ['rev' => 2]);
            self::fail('bez kategórií musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame(['rzv_input', 400], [$e->errorCode(), $e->status()]);
        }
    }

    /**
     * Zavolá trasu cez smerovač jadra (overí aj Routes.php) a vráti odpoveď.
     *
     * @param array<string,mixed>      $query Parametre z adresy.
     * @param array<string,mixed>|null $json  Telo JSON.
     */
    private function call(TestKernel $t, string $method, string $path, array $query = [], ?array $json = null): Response
    {
        $router = $t->kernel->get(Router::class);
        $found  = $router->find($method, $path);
        self::assertNotNull($found, $method . ' ' . $path . ' nemá trasu');
        [$route, $args] = $found;
        self::assertTrue($route->allows($t->kernel->actor()));
        $request = (new Request($method, $path, $query, $json))->withParams($args);
        return $router->handle($route, $request);
    }
}
