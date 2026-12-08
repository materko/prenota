<?php

/**
 * - Test trasy štatistík GET /admin/stats cez smerovač jadra.
 * - Trasu smie volať len správca (Route::MANAGER).
 * - Parametre preset, from a to prejdú do StatsPage::data; pole alebo chýbajúci parameter je prázdny reťazec.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Api;

use Prenota\Core\Api\Request;
use Prenota\Core\Api\Response;
use Prenota\Core\Api\Route;
use Prenota\Core\Api\Router;
use Prenota\Core\Auth\Actor;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class StatsApiTest extends DomainTestCase
{
    public function testAccess(): void
    {
        $found = (new TestKernel())->kernel->get(Router::class)->find('GET', '/admin/stats');
        self::assertNotNull($found);
        self::assertSame(['get', Route::MANAGER, []], [$found[0]->action(), $found[0]->access(), $found[1]]);
        self::assertTrue($found[0]->allows(Actor::manager()));
        self::assertFalse($found[0]->allows(Actor::worker(1)));
        self::assertFalse($found[0]->allows(Actor::guest()));
    }

    /**
     * @dataProvider databases
     */
    public function testGet(string $driver): void
    {
        $t = $this->kernel($driver);
        $t->actor->set(Actor::manager());
        Fixtures::insert($t->kernel->db(), 'bookings', [
            'start_at' => '2027-01-10 10:00:00', 'end_at' => '2027-01-10 11:00:00', 'status' => 'confirmed',
        ]);
        $year = $this->call($t, ['preset' => 'year'])->data();
        self::assertSame(['2027-01-01', '2027-12-31'], [$year['from'], $year['to']]);
        self::assertSame(['Bookings', '1', '1 including cancelled'], $year['kpis'][0]);
        self::assertTrue($year['presets'][4]['primary']);

        $range = $this->call($t, ['preset' => 'year', 'from' => '2027-01-20', 'to' => '2027-01-05'])->data();
        self::assertSame(['2027-01-05', '2027-01-20', false], [
            $range['from'], $range['to'], $range['presets'][4]['primary'],
        ]);
        self::assertCount(16, $range['bars']['items']);

        $bad = $this->call($t, ['preset' => ['year'], 'from' => ['x'], 'to' => null])->data();
        self::assertSame(['2027-03-01', '2027-03-31', true], [
            $bad['from'], $bad['to'], $bad['presets'][0]['primary'],
        ]);
        self::assertSame(['Bookings', '0', '0 including cancelled'], $this->call($t, [])->data()['kpis'][0]);
    }

    /**
     * Zavolá GET /admin/stats cez smerovač jadra.
     *
     * @param array<string,mixed> $params Parametre dotazu.
     */
    private function call(TestKernel $t, array $params): Response
    {
        $router = $t->kernel->get(Router::class);
        $found  = $router->find('GET', '/admin/stats');
        self::assertNotNull($found);
        self::assertTrue($found[0]->allows($t->kernel->actor()));
        return $router->handle($found[0], new Request('GET', '/admin/stats', $params));
    }
}
