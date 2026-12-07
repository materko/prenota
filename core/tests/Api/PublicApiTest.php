<?php

/**
 * - Test verejných trás API: katalóg, voľné dni a časy, rezervácia, čakacia listina, správa rezervácie.
 * - Volá sa cez smerovač (Router), nech sa overí aj tabuľka trás v Routes.php.
 * - Trasy závislé na PaymentApi (katalóg – codes, book a manageGet s úspešným výsledkom) zlyhajú,
 *   kým PaymentApi neexistuje – to je očakávané (pozri zadanie F5).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Api;

use Prenota\Core\Api\Request;
use Prenota\Core\Api\Router;
use Prenota\Core\Domain\Booking;
use Prenota\Core\DomainError;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class PublicApiTest extends DomainTestCase
{
    /**
     * Závisí na PaymentApi::codesEnabled() – zlyhá, kým PaymentApi neexistuje (pozri hlavičku súboru).
     *
     * @dataProvider databases
     */
    public function testCatalogListsVisibleServicesWithWorkersAndSettings(string $driver): void
    {
        [$t, $svc, $w] = $this->serviceWithWorker($driver);
        $res = $this->call($t, 'GET', '/catalog');
        self::assertCount(1, $res['services']);
        self::assertSame($svc, $res['services'][0]['id']);
        self::assertSame([$w], $res['services'][0]['workers']);
        self::assertArrayHasKey('codes', $res['settings']);
    }

    /**
     * @dataProvider databases
     */
    public function testCatalogHidesServiceWithoutDuration(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        Fixtures::insert($db, 'services', ['name' => 'Bez trvania', 'active' => 1, 'visible' => 1, 'duration' => 0]);
        $res = $this->call($t, 'GET', '/catalog');
        self::assertSame([], $res['services']);
    }

    /**
     * @dataProvider databases
     */
    public function testDaysRejectsUnavailableService(string $driver): void
    {
        $t = $this->kernel($driver);
        $this->expectDomainError($t, 'GET', '/days', ['service' => '999'], null, 'rzv_input', 400);
    }

    /**
     * @dataProvider databases
     */
    public function testDaysReturnsFreeDaysWithinAllowedRangeAndMax(string $driver): void
    {
        [$t, $svc] = $this->serviceWithWorker($driver);
        $res = $this->call($t, 'GET', '/days', ['service' => (string) $svc]);
        self::assertContains('2027-03-10', $res['days'], 'Dnešný deň má ešte voľný čas po 14:00.');
        self::assertSame('2027-04-09', $res['max'], 'Dnešok + days_ahead (30 dní, predvolené).');
    }

    /**
     * @dataProvider databases
     */
    public function testTimesRejectsInvalidDate(string $driver): void
    {
        [$t, $svc] = $this->serviceWithWorker($driver);
        $this->expectDomainError(
            $t,
            'GET',
            '/times',
            ['service' => (string) $svc, 'date' => 'nie-je-datum'],
            null,
            'rzv_input',
            400
        );
    }

    /**
     * @dataProvider databases
     */
    public function testTimesReturnsFreeTimesForDate(string $driver): void
    {
        [$t, $svc] = $this->serviceWithWorker($driver);
        $res = $this->call($t, 'GET', '/times', ['service' => (string) $svc, 'date' => '2027-03-11']);
        self::assertContains('09:00', $res['times']);
    }

    public function testBookRejectsHoneypotAsSpam(): void
    {
        $t = new TestKernel();
        $this->expectDomainError($t, 'POST', '/bookings', [], ['website' => 'http://spam.example'], 'rzv_spam', 400);
    }

    public function testBookRejectsWithoutAcceptedTerms(): void
    {
        $t = new TestKernel();
        $this->expectDomainError($t, 'POST', '/bookings', [], ['terms' => ''], 'rzv_input', 400);
    }

    public function testBookThrottlesAfterTenAttemptsFromSameIp(): void
    {
        $t      = new TestKernel();
        $router = $t->kernel->get(Router::class);
        $found  = $router->find('POST', '/bookings');
        self::assertNotNull($found);
        [$route] = $found;
        for ($i = 0; $i < 10; ++$i) {
            try {
                $router->handle($route, new Request('POST', '/bookings', [], ['terms' => ''], [], '', '10.0.0.5'));
                self::fail('Expected DomainError rzv_input.');
            } catch (DomainError $e) {
                self::assertSame('rzv_input', $e->errorCode());
            }
        }
        try {
            $router->handle($route, new Request('POST', '/bookings', [], ['terms' => ''], [], '', '10.0.0.5'));
            self::fail('Expected DomainError rzv_throttle on the 11th attempt.');
        } catch (DomainError $e) {
            self::assertSame('rzv_throttle', $e->errorCode());
            self::assertSame(429, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testBookPropagatesCreateErrorAsStatus400(string $driver): void
    {
        $t = $this->kernel($driver);
        $this->expectDomainError(
            $t,
            'POST',
            '/bookings',
            [],
            [
                'terms' => '1', 'service_id' => 999, 'date' => '2027-03-11', 'time' => '10:00',
                'first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'jana@example.com',
            ],
            'rzv_input',
            400
        );
    }

    public function testWaitlistRejectsHoneypotAsSpam(): void
    {
        $t = new TestKernel();
        $this->expectDomainError($t, 'POST', '/waitlist', [], ['website' => 'http://spam.example'], 'rzv_spam', 400);
    }

    /**
     * @dataProvider databases
     */
    public function testWaitlistDisabledThrowsStatus400(string $driver): void
    {
        $t = $this->kernel($driver); // waitlist = predvolene vypnutá.
        $this->expectDomainError(
            $t,
            'POST',
            '/waitlist',
            [],
            [
                'service_id' => 1, 'date' => '2027-03-11',
                'first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'j@example.com',
            ],
            'rzv_off',
            400
        );
    }

    /**
     * @dataProvider databases
     */
    public function testWaitlistAddsEntryWhenEnabled(string $driver): void
    {
        $t   = $this->kernel($driver, ['waitlist' => 1]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'active' => 1]);
        $res = $this->call($t, 'POST', '/waitlist', [], [
            'service_id' => $svc, 'date' => '2027-03-20',
            'first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'jana@example.com',
        ]);
        self::assertSame(['ok' => true], $res);
    }

    /**
     * Závisí na PaymentApi::paymentBlock() – zlyhá, kým PaymentApi neexistuje (pozri hlavičku súboru).
     *
     * @dataProvider databases
     */
    public function testBookCreatesBookingAndReturnsSummary(string $driver): void
    {
        [$t, $svc, $w] = $this->serviceWithWorker($driver);
        $res = $this->call($t, 'POST', '/bookings', [], [
            'terms' => '1', 'service_id' => $svc, 'worker_id' => $w, 'date' => '2027-03-11', 'time' => '10:00',
            'first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'jana@example.com',
        ]);
        self::assertTrue($res['ok']);
        self::assertSame('confirmed', $res['status'], 'auto_confirm = 1 je predvolená hodnota schémy.');
        self::assertSame(32, strlen($res['token']));
        self::assertSame('Strihanie', $res['summary']['service']);
    }

    /**
     * Závisí na PaymentApi::paymentBlock() – zlyhá, kým PaymentApi neexistuje (pozri hlavičku súboru).
     *
     * @dataProvider databases
     */
    public function testManageGetReturnsBookingWithCanCancelAndReason(string $driver): void
    {
        $t   = $this->kernel($driver);
        $b   = $t->kernel->get(Booking::class);
        $row = $b->create(
            [
                'service_id' => $this->simpleService($t), 'date' => '2027-03-20', 'time' => '10:00',
                'first_name' => 'Admin',
            ],
            true
        );
        $res = $this->call($t, 'GET', '/manage/' . $row['token']);
        self::assertSame('Strihanie', $res['booking']['service']);
        self::assertFalse($res['can_cancel'], 'cancel_allowed nie je zapnuté.');
        self::assertNotSame('', $res['reason']);
    }

    /**
     * @dataProvider databases
     */
    public function testManageGetMissingTokenThrowsStatus404(string $driver): void
    {
        $t = $this->kernel($driver);
        $this->expectDomainError($t, 'GET', '/manage/' . str_repeat('a', 32), [], null, 'rzv_404', 404);
    }

    /**
     * @dataProvider databases
     */
    public function testManageCancelMissingTokenThrowsStatus400(string $driver): void
    {
        $t = $this->kernel($driver);
        $this->expectDomainError($t, 'POST', '/manage/' . str_repeat('a', 32) . '/cancel', [], null, 'rzv_404', 400);
    }

    /**
     * @dataProvider databases
     */
    public function testManageCancelCancelsBookingAndReturnsSummary(string $driver): void
    {
        $t = $this->kernel($driver, ['cancel_allowed' => 1]);
        $b = $t->kernel->get(Booking::class);
        $row = $b->create(
            [
                'service_id' => $this->simpleService($t), 'date' => '2027-03-20', 'time' => '10:00',
                'first_name' => 'Admin',
            ],
            true
        );
        $b->setStatus((int) $row['id'], 'confirmed', false);

        $res = $this->call($t, 'POST', '/manage/' . $row['token'] . '/cancel');
        self::assertTrue($res['ok']);
        self::assertSame('cancelled', $res['booking']['status']);
    }

    /**
     * @dataProvider databases
     */
    public function testPublicBookingFormatsDiscountsPaidDueAndAddons(string $driver): void
    {
        $t = $this->kernel($driver);
        $api = $t->kernel->get(\Prenota\Core\Api\PublicApi::class);
        $row = [
            'service_name'   => 'Strihanie',
            'worker_name'    => 'Jana',
            'start_at'       => '2027-03-20 10:00:00',
            'end_at'         => '2027-03-20 11:00:00',
            'price'          => 20.0,
            'discount'       => 2.0,
            'voucher_amount' => 3.0,
            'paid'           => 5.0,
            'coupon_code'    => 'LETO',
            'loyalty_level'  => '',
            'addons_list'    => [['name' => 'Umytie']],
            'status'         => 'confirmed',
            'status_label'   => 'Potvrdená',
            'customer_name'  => 'Jana Nova',
        ];
        $out = $api->publicBooking($row);
        self::assertSame('Strihanie', $out['service']);
        self::assertSame('10:00', $out['time']);
        self::assertSame('11:00', $out['end']);
        self::assertSame(['Umytie'], $out['addons']);
        self::assertSame('confirmed', $out['status']);
        self::assertCount(2, $out['discounts'], 'Zľavový kód aj poukážka majú vlastný riadok.');
        self::assertStringContainsString('LETO', $out['discounts'][0]);
        self::assertStringContainsString('Voucher', $out['discounts'][1]);
    }

    /**
     * @param array<string,mixed>  $params
     * @param array<string,mixed>|null $json
     */
    private function call(
        TestKernel $t,
        string $method,
        string $path,
        array $params = [],
        ?array $json = null
    ): mixed {
        $router       = $t->kernel->get(Router::class);
        $found        = $router->find($method, $path);
        self::assertNotNull($found, 'Trasa ' . $method . ' ' . $path . ' neexistuje.');
        [$route, $args] = $found;
        $request = (new Request($method, $path, $params, $json))->withParams($args);
        return $router->handle($route, $request)->data();
    }

    /**
     * @param array<string,mixed>       $params
     * @param array<string,mixed>|null  $json
     */
    private function expectDomainError(
        TestKernel $t,
        string $method,
        string $path,
        array $params,
        ?array $json,
        string $code,
        int $status
    ): void {
        try {
            $this->call($t, $method, $path, $params, $json);
            self::fail('Expected DomainError ' . $code . '.');
        } catch (DomainError $e) {
            self::assertSame($code, $e->errorCode());
            self::assertSame($status, $e->status());
        }
    }

    /**
     * Služba s jedným aktívnym pracovníkom a otvorenou prevádzkou 09:00-17:00 každý deň.
     *
     * @return array{0:TestKernel,1:int,2:int}
     */
    private function serviceWithWorker(string $driver): array
    {
        $day   = ['open' => true, 'intervals' => [['09:00', '17:00']]];
        $hours = [1 => $day, 2 => $day, 3 => $day, 4 => $day, 5 => $day, 6 => $day, 7 => $day];
        $t     = $this->kernel($driver, ['hours' => $hours]);
        $db    = $t->kernel->db();
        $svc = Fixtures::insert(
            $db,
            'services',
            ['name' => 'Strihanie', 'kind' => 'service', 'active' => 1, 'visible' => 1, 'duration' => 60]
        );
        $w = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1, 'visible' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);
        return [$t, $svc, $w];
    }

    /**
     * Jednoduchá aktívna služba bez pracovníka (admin vytvorenie v teste manage/cancel).
     */
    private function simpleService(TestKernel $t): int
    {
        $db  = $t->kernel->db();
        $svc = Fixtures::insert(
            $db,
            'services',
            ['name' => 'Strihanie', 'kind' => 'service', 'active' => 1, 'visible' => 1, 'duration' => 60]
        );
        $w = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);
        return $svc;
    }
}
