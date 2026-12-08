<?php

/**
 * - Test trás nastavení /admin/settings (GET a POST) cez smerovač jadra.
 * - Prístup settings má aktér s Actor::settings(): predvolene správca, vrstva ho môže zmeniť cez withSettings().
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Api;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Api\Request;
use Prenota\Core\Api\Response;
use Prenota\Core\Api\Route;
use Prenota\Core\Api\Router;
use Prenota\Core\Auth\Actor;
use Prenota\Core\DomainError;
use Prenota\Core\Settings\SettingsExtras;
use Prenota\Core\Tests\TestKernel;

final class SettingsApiTest extends TestCase
{
    public function testAccess(): void
    {
        $router = (new TestKernel())->kernel->get(Router::class);
        foreach (['GET', 'POST'] as $method) {
            $found = $router->find($method, '/admin/settings');
            self::assertNotNull($found);
            $route = $found[0];
            self::assertSame(Route::SETTINGS, $route->access());
            self::assertTrue($route->allows(Actor::manager()));
            self::assertFalse($route->allows(Actor::manager()->withSettings(false)));
            self::assertFalse($route->allows(Actor::worker(3)));
            self::assertTrue($route->allows(Actor::worker(3)->withSettings(true)));
            self::assertFalse($route->allows(Actor::guest()));
        }
    }

    public function testGet(): void
    {
        $t = new TestKernel(['business_name' => 'Salón']);
        $t->actor->set(Actor::manager());
        $data = $this->call($t, 'GET', '/admin/settings')->data();
        self::assertSame(['tabs', 'values', 'placeholders', 'notes'], array_keys($data));
        self::assertSame('general', $data['tabs'][0]['key']);
        self::assertSame(['business_name' => 'Salón'], $data['values']);
        self::assertSame(['{meno}', 'Customer\'s first name'], $data['placeholders'][0]);
        self::assertEquals(new \stdClass(), $data['notes'], 'bez poznámok prázdny objekt');

        $t = new TestKernel();
        $t->actor->set(Actor::manager());
        $t->kernel->bind(SettingsExtras::class, new class extends SettingsExtras {
            public function notes(): array
            {
                return ['general' => ['title' => 'Embedding', 'html' => '<p><code>[x]</code></p>']];
            }
        });
        $data = $this->call($t, 'GET', '/admin/settings')->data();
        self::assertEquals(new \stdClass(), $data['values'], 'bez nastavení prázdny objekt');
        self::assertSame(['general' => ['title' => 'Embedding', 'html' => '<p><code>[x]</code></p>']], $data['notes']);
    }

    public function testSave(): void
    {
        $t = new TestKernel(['iban' => '']);
        $t->actor->set(Actor::manager());
        $res = $this->call($t, 'POST', '/admin/settings', [
            'tab'    => 'payments',
            'values' => ['iban' => 'bad', 'qr_enabled' => '1'],
        ]);
        self::assertSame(200, $res->status(), 'chyba platieb má stav 200');
        self::assertSame('The IBAN is not valid – please check it.', $res->data()['error']);
        self::assertSame(['BAD', 0], [$res->data()['values']['iban'], $res->data()['values']['qr_enabled']]);

        $res = $this->call($t, 'POST', '/admin/settings', ['tab' => 'cancel', 'values' => 'nie pole']);
        self::assertNull($res->data()['error']);
        self::assertSame(0, $res->data()['values']['cancel_allowed']);

        foreach ([['values' => []], ['tab' => ['general']], ['tab' => 'nie']] as $body) {
            try {
                $this->call($t, 'POST', '/admin/settings', $body);
                self::fail('neznáma záložka musí zlyhať');
            } catch (DomainError $e) {
                self::assertSame(['rzv_input', 400], [$e->errorCode(), $e->status()]);
            }
        }
    }

    /**
     * Zavolá trasu cez smerovač jadra a vráti odpoveď.
     *
     * @param array<string,mixed>|null $json Telo JSON.
     */
    private function call(TestKernel $t, string $method, string $path, ?array $json = null): Response
    {
        $router = $t->kernel->get(Router::class);
        $found  = $router->find($method, $path);
        self::assertNotNull($found, $method . ' ' . $path . ' nemá trasu');
        [$route, $args] = $found;
        self::assertTrue($route->allows($t->kernel->actor()));
        return $router->handle($route, (new Request($method, $path, [], $json))->withParams($args));
    }
}
