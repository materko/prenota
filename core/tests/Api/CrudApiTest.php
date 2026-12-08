<?php

/**
 * - Test trás obrazoviek CRUD jadra /admin/crud/{slug} a stránky Platby GET /admin/payments cez smerovač jadra.
 * - Trasy smie volať len správca (Route::MANAGER).
 * - Neznámy slug vráti chybu rzv_404, chyba kontroly pred uložením chybu rzv_input so stavom 400.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Api;

use Prenota\Core\Api\Request;
use Prenota\Core\Api\Response;
use Prenota\Core\Api\Route;
use Prenota\Core\Api\Router;
use Prenota\Core\Auth\Actor;
use Prenota\Core\DomainError;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class CrudApiTest extends DomainTestCase
{
    public function testAccess(): void
    {
        $router = (new TestKernel())->kernel->get(Router::class);
        $paths  = [
            ['GET', '/admin/crud/rzv-coupons', 'list'],
            ['GET', '/admin/crud/rzv-coupons/form', 'form'],
            ['POST', '/admin/crud/rzv-coupons/save', 'save'],
            ['POST', '/admin/crud/rzv-voucher-types/delete', 'delete'],
            ['POST', '/admin/crud/rzv-vouchers/action', 'action'],
            ['GET', '/admin/payments', 'payments'],
        ];
        foreach ($paths as [$method, $path, $action]) {
            $found = $router->find($method, $path);
            self::assertNotNull($found, $method . ' ' . $path);
            self::assertSame($action, $found[0]->action());
            self::assertSame(Route::MANAGER, $found[0]->access());
            self::assertTrue($found[0]->allows(Actor::manager()));
            self::assertFalse($found[0]->allows(Actor::worker(1)));
            self::assertFalse($found[0]->allows(Actor::guest()));
        }
        self::assertSame(['slug' => 'rzv-vouchers'], $router->find('GET', '/admin/crud/rzv-vouchers')[1] ?? null);
        self::assertNull($router->find('GET', '/admin/crud/Zlý_slug'));
        $paid = $router->find('POST', '/admin/payments/5/paid');
        self::assertSame('adminPaymentPaid', $paid ? $paid[0]->action() : null, 'trasa z PaymentApi ostala');
    }

    /**
     * @dataProvider databases
     */
    public function testRoutes(string $driver): void
    {
        $t = $this->kernel($driver);
        $t->actor->set(Actor::manager());
        $db = $t->kernel->db();
        Fixtures::insert($db, 'coupons', ['code' => 'AAA']);
        Fixtures::insert($db, 'coupons', ['code' => 'BBB', 'note' => 'b']);

        $list = $this->call($t, 'GET', '/admin/crud/rzv-coupons', ['s' => ' <b>B</b> ', 'paged' => '1'])->data();
        self::assertSame(['rzv-coupons', 'Discount codes', 'B', 1, 1], [
            $list['slug'], $list['title'], $list['q'], $list['total'], $list['page'],
        ]);
        self::assertSame('<code>BBB</code><br><small>b</small>', $list['rows'][0]['cells'][0]);
        $bad = $this->call($t, 'GET', '/admin/crud/rzv-coupons', ['s' => ['x'], 'paged' => 'x'])->data();
        self::assertSame([2, '', 1], [$bad['total'], $bad['q'], $bad['page']]);

        $form = $this->call($t, 'GET', '/admin/crud/rzv-coupons/form', ['id' => '0'])->data();
        self::assertSame(
            ['Add: discount code', false, 1],
            [$form['title'], $form['not_found'], $form['values']['active']]
        );
        self::assertTrue($this->call($t, 'GET', '/admin/crud/rzv-coupons/form', ['id' => '999'])->data()['not_found']);

        $res = $this->call($t, 'POST', '/admin/crud/rzv-coupons/save', [], [
            'id'     => 0,
            'values' => ['code' => 'novy', 'type' => 'fixed', 'value' => '5', 'active' => '1'],
            'stay'   => true,
        ]);
        self::assertSame(200, $res->status());
        $id = $res->data()['id'];
        self::assertSame('NOVY', $t->kernel->repo(Tables::class)->row('coupons', $id)['code'] ?? null);
        self::assertSame(['id' => $id], $this->call($t, 'POST', '/admin/crud/rzv-coupons/save', [], [
            'id' => (string) $id, 'values' => ['code' => 'NOVY', 'type' => 'percent', 'value' => '50'],
        ])->data());
        self::assertSame(50.0, (float) ($t->kernel->repo(Tables::class)->row('coupons', $id)['value'] ?? 0));
        try {
            $this->call($t, 'POST', '/admin/crud/rzv-coupons/save', [], ['id' => $id, 'values' => 'nie pole']);
            self::fail('values bez poľa = prázdne údaje');
        } catch (DomainError $e) {
            self::assertSame('Enter a code.', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testErrors(string $driver): void
    {
        $t = $this->kernel($driver);
        $t->actor->set(Actor::manager());
        $db  = $t->kernel->db();
        $vid = Fixtures::insert($db, 'vouchers', ['code' => 'V1', 'status' => 'active']);
        $cid = Fixtures::insert($db, 'coupons', ['code' => 'C1']);
        $cases = [
            ['POST', '/admin/crud/rzv-coupons/save', ['id' => 0, 'values' => ['code' => '']], 'rzv_input', 400,
                'Enter a code.'],
            ['GET', '/admin/crud/rzv-services', [], 'rzv_404', 404, 'Does not exist.'],
            ['POST', '/admin/crud/rzv-vouchers/action', ['id' => $vid, 'op' => 'nie'], 'rzv_input', 400,
                'Invalid request.'],
            ['POST', '/admin/crud/rzv-vouchers/action', ['id' => 999, 'op' => 'send'], 'rzv_404', 404,
                'Does not exist.'],
        ];
        foreach ($cases as [$method, $path, $body, $code, $status, $message]) {
            try {
                $this->call($t, $method, $path, [], $body ?: null);
                self::fail($path . ' musí zlyhať');
            } catch (DomainError $e) {
                self::assertSame([$code, $status, $message], [$e->errorCode(), $e->status(), $e->getMessage()]);
            }
        }
        self::assertSame(['done' => true], $this->call($t, 'POST', '/admin/crud/rzv-vouchers/action', [], [
            'id' => $vid, 'op' => 'send',
        ])->data());
        self::assertSame(['deleted' => true], $this->call($t, 'POST', '/admin/crud/rzv-coupons/delete', [], [
            'id' => $cid,
        ])->data());
        self::assertNull($t->kernel->repo(Tables::class)->row('coupons', $cid));
    }

    /**
     * @dataProvider databases
     */
    public function testPayments(string $driver): void
    {
        $t = $this->kernel($driver);
        $t->actor->set(Actor::manager());
        $vid = Fixtures::insert($t->kernel->db(), 'vouchers', ['code' => 'V1']);
        Fixtures::insert($t->kernel->db(), 'payments', ['voucher_id' => $vid, 'status' => 'pending', 'amount' => 5]);
        $data = $this->call($t, 'GET', '/admin/payments', ['status' => 'pending'])->data();
        self::assertSame(['pending', '0,00 €', 1, true], [
            $data['status'], $data['sum'], count($data['rows']), $data['rows'][0]['pending'],
        ]);
        self::assertSame('', $this->call($t, 'GET', '/admin/payments', ['status' => ['x']])->data()['status']);
    }

    /**
     * Zavolá trasu cez smerovač jadra a vráti odpoveď.
     *
     * @param array<string,mixed>      $params Parametre dotazu.
     * @param array<string,mixed>|null $json   Telo JSON.
     */
    private function call(
        TestKernel $t,
        string $method,
        string $path,
        array $params = [],
        ?array $json = null
    ): Response {
        $router = $t->kernel->get(Router::class);
        $found  = $router->find($method, $path);
        self::assertNotNull($found, $method . ' ' . $path . ' nemá trasu');
        [$route, $args] = $found;
        self::assertTrue($route->allows($t->kernel->actor()));
        return $router->handle($route, (new Request($method, $path, $params, $json))->withParams($args));
    }
}
