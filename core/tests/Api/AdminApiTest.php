<?php

/**
 * - Test administrácie rezervácií: kalendár, voľné časy, detail, vytvorenie, úprava, zákazníci, blokácie.
 * - Prístup pracovníka: vidí a mení len svoj kalendár a svoje blokované časy (zodpovedá
 *   dev/tests/f6-worker.php).
 * - Každá obsluha sa volá cez smerovač, nech test overí aj tabuľku trás.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Api;

use Prenota\Core\Api\Request;
use Prenota\Core\Api\Response;
use Prenota\Core\Api\Router;
use Prenota\Core\Auth\Actor;
use Prenota\Core\DomainError;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class AdminApiTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testCalendarRejectsInvalidRange(string $driver): void
    {
        $t = $this->kernel($driver);
        $t->actor->set(Actor::manager());
        try {
            $this->call($t, 'GET', '/admin/calendar', ['from' => 'bad', 'to' => '2027-03-20']);
            self::fail('neplatný rozsah musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame(400, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testCalendarReturnsBookingsAndBlockedExcludingCancelledByDefault(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $t->actor->set(Actor::manager());

        [$w1, $w2, $svc] = $this->worker2AndService($t);
        $cust = Fixtures::insert($db, 'customers', ['first_name' => 'Jana', 'last_name' => 'Nová']);
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $cust, 'service_id' => $svc, 'worker_id' => $w1,
            'start_at'    => '2027-03-15 10:00:00', 'end_at' => '2027-03-15 11:00:00', 'status' => 'confirmed',
        ]);
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $cust, 'service_id' => $svc, 'worker_id' => $w2,
            'start_at'    => '2027-03-16 10:00:00', 'end_at' => '2027-03-16 11:00:00', 'status' => 'cancelled',
        ]);
        $tag = Fixtures::insert($db, 'tags', ['name' => 'VIP']);
        $db->insert('customer_tag', ['customer_id' => $cust, 'tag_id' => $tag]);
        Fixtures::insert($db, 'blocked', [
            'worker_id' => $w1, 'start_at' => '2027-03-15 08:00:00', 'end_at' => '2027-03-15 09:00:00',
        ]);

        $res = $this->call($t, 'GET', '/admin/calendar', ['from' => '2027-03-14', 'to' => '2027-03-17']);
        $data = $res->data();
        self::assertSame(200, $res->status());
        self::assertCount(1, $data['bookings'], 'zrušená rezervácia je predvolene vynechaná');
        self::assertSame((int) $w1, $data['bookings'][0]['worker_id']);
        self::assertSame('VIP', $data['bookings'][0]['tags'][0]['name']);
        self::assertCount(1, $data['blocked']);
        self::assertFalse($data['blocked'][0]['calendar'], 'ručný blok');

        Fixtures::insert($db, 'blocked', [
            'worker_id'   => $w1, 'start_at' => '2027-03-16 08:00:00', 'end_at' => '2027-03-16 09:00:00',
            'calendar_id' => 3, 'remote_id' => 'ev1',
        ]);
        $data = $this->call($t, 'GET', '/admin/calendar', ['from' => '2027-03-16', 'to' => '2027-03-16'])->data();
        self::assertTrue($data['blocked'][0]['calendar'], 'udalosť zo synchronizovaného kalendára');
    }

    /**
     * @dataProvider databases
     */
    public function testCalendarWorkerSeesOnlyOwnBookingsAndBlockedIgnoringWorkerParam(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        [$w1, $w2, $svc] = $this->worker2AndService($t);
        $cust = Fixtures::insert($db, 'customers', ['first_name' => 'Jana']);
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $cust, 'service_id' => $svc, 'worker_id' => $w1,
            'start_at'    => '2027-03-15 10:00:00', 'end_at' => '2027-03-15 11:00:00', 'status' => 'confirmed',
        ]);
        Fixtures::insert($db, 'bookings', [
            'customer_id' => $cust, 'service_id' => $svc, 'worker_id' => $w2,
            'start_at'    => '2027-03-15 12:00:00', 'end_at' => '2027-03-15 13:00:00', 'status' => 'confirmed',
        ]);
        Fixtures::insert($db, 'blocked', [
            'worker_id' => $w1, 'start_at' => '2027-03-15 08:00:00', 'end_at' => '2027-03-15 09:00:00',
        ]);
        Fixtures::insert($db, 'blocked', [
            'worker_id' => $w2, 'start_at' => '2027-03-15 09:00:00', 'end_at' => '2027-03-15 10:00:00',
        ]);

        $t->actor->set(Actor::worker($w1));
        $res  = $this->call(
            $t,
            'GET',
            '/admin/calendar',
            ['from' => '2027-03-15', 'to' => '2027-03-15', 'worker' => $w2]
        );
        $data = $res->data();
        self::assertCount(1, $data['bookings'], 'parameter worker sa ignoruje, pracovník vidí len seba');
        self::assertSame((int) $w1, $data['bookings'][0]['worker_id']);
        self::assertCount(1, $data['blocked']);
        self::assertSame((int) $w1, $data['blocked'][0]['worker_id']);
    }

    /**
     * @dataProvider databases
     */
    public function testCalendarExpandsWeeklyRepeatedBlockedWithinRange(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $t->actor->set(Actor::manager());
        [$w1] = $this->worker2AndService($t);
        // 2027-03-01 je pondelok.
        Fixtures::insert($db, 'blocked', [
            'worker_id' => $w1, 'start_at' => '2027-03-01 08:00:00', 'end_at' => '2027-03-01 09:00:00',
            'repeat_weekly' => 1,
        ]);

        $res  = $this->call($t, 'GET', '/admin/calendar', ['from' => '2027-03-01', 'to' => '2027-03-15']);
        $data = $res->data();
        $starts = array_column($data['blocked'], 'start');
        self::assertSame(
            ['2027-03-01 08:00:00', '2027-03-08 08:00:00', '2027-03-15 08:00:00'],
            $starts
        );
        self::assertTrue($data['blocked'][0]['repeat']);
    }

    /**
     * @dataProvider databases
     */
    public function testTimesReturnsFreeSlotsAndDuration(string $driver): void
    {
        $t = $this->kernel($driver, ['hours' => $this->hours(), 'interval' => 15]);
        $db = $t->kernel->db();
        $t->actor->set(Actor::manager());
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'duration' => 60]);
        $w   = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w]);

        $res  = $this->call($t, 'GET', '/admin/times', ['service' => $svc, 'worker' => $w, 'date' => '2027-03-15']);
        $data = $res->data();
        self::assertSame(60, $data['duration']);
        self::assertArrayHasKey('09:00', $data['times']);
    }

    /**
     * @dataProvider databases
     */
    public function testTimesInvalidDateThrowsInput(string $driver): void
    {
        $t = $this->kernel($driver);
        $t->actor->set(Actor::manager());
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie']);
        try {
            $this->call($t, 'GET', '/admin/times', ['service' => $svc, 'date' => 'nie-je-datum']);
            self::fail('neplatný dátum musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame(400, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testTimesForbidsWorkerExcludingForeignBooking(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        [$w1, $w2, $svc] = $this->worker2AndService($t);
        $cust = Fixtures::insert($db, 'customers', ['first_name' => 'Jana']);
        $foreign = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cust, 'service_id' => $svc, 'worker_id' => $w2,
            'start_at'    => '2027-03-15 10:00:00', 'end_at' => '2027-03-15 11:00:00', 'status' => 'confirmed',
        ]);
        $t->actor->set(Actor::worker($w1));
        try {
            $this->call($t, 'GET', '/admin/times', ['service' => $svc, 'date' => '2027-03-15', 'exclude' => $foreign]);
            self::fail('cudzia vylúčená rezervácia musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_forbidden', $e->errorCode());
            self::assertSame(403, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testGetReturnsBookingWithPaymentsTotalsVoucherAndTags(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $t->actor->set(Actor::manager());
        [$w1, , $svc] = $this->worker2AndService($t);
        $cust = Fixtures::insert($db, 'customers', ['first_name' => 'Jana']);
        $tag  = Fixtures::insert($db, 'tags', ['name' => 'VIP']);
        $db->insert('customer_tag', ['customer_id' => $cust, 'tag_id' => $tag]);
        $voucher = Fixtures::insert($db, 'vouchers', ['code' => 'DAR-0001', 'buyer_name' => 'x']);
        $bid = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cust, 'service_id' => $svc, 'worker_id' => $w1,
            'start_at'    => '2027-03-15 10:00:00', 'end_at' => '2027-03-15 11:00:00', 'status' => 'confirmed',
            'price'       => 50, 'discount' => 5, 'paid' => 10, 'voucher_id' => $voucher, 'voucher_amount' => 5,
        ]);
        Fixtures::insert($db, 'payments', [
            'booking_id' => $bid, 'method' => 'cash', 'amount' => 10, 'status' => 'paid',
        ]);

        $res  = $this->call($t, 'GET', '/admin/bookings/' . $bid);
        $data = $res->data();
        self::assertSame(40.0, $data['total'], '50 - 5 (discount) - 5 (voucher)');
        self::assertSame(30.0, $data['due'], '40 - 10 zaplatené');
        self::assertSame('DAR-0001', $data['voucher_code']);
        self::assertSame('VIP', $data['tags'][0]['name']);
        self::assertCount(1, $data['payments']);
        self::assertSame('Cash', $data['payments'][0]['method_label']);
        self::assertSame('Paid', $data['payments'][0]['status_label']);
    }

    /**
     * @dataProvider databases
     */
    public function testGetForbidsWorkerForForeignBookingAnd404WhenMissing(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        [$w1, $w2, $svc] = $this->worker2AndService($t);
        $cust = Fixtures::insert($db, 'customers', ['first_name' => 'Jana']);
        $bid  = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cust, 'service_id' => $svc, 'worker_id' => $w2,
            'start_at'    => '2027-03-15 10:00:00', 'end_at' => '2027-03-15 11:00:00',
        ]);
        $t->actor->set(Actor::worker($w1));
        try {
            $this->call($t, 'GET', '/admin/bookings/' . $bid);
            self::fail('detail cudzej rezervácie musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_forbidden', $e->errorCode());
            self::assertSame(403, $e->status());
        }
        try {
            $this->call($t, 'GET', '/admin/bookings/999999');
            self::fail('neexistujúca rezervácia musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_404', $e->errorCode());
            self::assertSame(404, $e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testCreateAssignsWorkerIdForWorkerAndRejectsInvalidService(string $driver): void
    {
        // Pozn.: Slots::make() v admin režime vynúti požadovaného pracovníka bez ohľadu na pivot
        // service_worker (pozri core/tests/Domain/SlotsTest.php), preto kontrola v admin_create
        // reálne zlyhá len na neexistujúcej/neplatnej službe – správanie je zachované 1:1 z originálu.
        $t  = $this->kernel($driver);
        [$w1, $w2, $svc1] = $this->worker2AndService($t);

        $t->actor->set(Actor::worker($w1));
        try {
            $this->call($t, 'POST', '/admin/bookings', [], [
                'first_name' => 'Peter', 'service_id' => 999999, 'date' => '2027-03-15', 'time' => '10:00',
            ]);
            self::fail('neexistujúca služba musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame(400, $e->status());
        }

        $res = $this->call($t, 'POST', '/admin/bookings', [], [
            'first_name'  => 'Peter', 'service_id' => $svc1, 'worker_id' => $w2,
            'date'        => '2027-03-15', 'time' => '10:00',
        ]);
        self::assertSame(200, $res->status());
        self::assertSame(
            (int) $w1,
            (int) $res->data()['worker_id'],
            'zapíše sa k sebe, nie ku kolegovi z tela požiadavky'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testCreateWrapsDomainErrorWithStatus400(string $driver): void
    {
        $t = $this->kernel($driver);
        $t->actor->set(Actor::manager());
        try {
            $this->call($t, 'POST', '/admin/bookings', [], [
                'first_name' => 'Peter', 'service_id' => 0, 'date' => 'nie-je-datum', 'time' => '10:00',
            ]);
            self::fail('neplatný dátum musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame(400, $e->status(), 'chyba domény sa zabalí na stav 400 ako WP_Error::add_data');
        }
    }

    /**
     * @dataProvider databases
     */
    public function testUpdateForbidsWorkerForForeignBookingAndForcesOwnWorkerId(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        [$w1, $w2, $svc] = $this->worker2AndService($t);
        $cust    = Fixtures::insert($db, 'customers', ['first_name' => 'Jana']);
        $foreign = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cust, 'service_id' => $svc, 'worker_id' => $w2,
            'start_at'    => '2027-03-15 10:00:00', 'end_at' => '2027-03-15 11:00:00',
        ]);
        $mine = Fixtures::insert($db, 'bookings', [
            'customer_id' => $cust, 'service_id' => $svc, 'worker_id' => $w1,
            'start_at'    => '2027-03-15 12:00:00', 'end_at' => '2027-03-15 13:00:00',
        ]);

        $t->actor->set(Actor::worker($w1));
        try {
            $this->call($t, 'POST', '/admin/bookings/' . $foreign, [], ['note' => 'nesmie']);
            self::fail('úprava cudzej rezervácie musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_forbidden', $e->errorCode());
            self::assertSame(403, $e->status());
        }

        $res = $this->call($t, 'POST', '/admin/bookings/' . $mine, [], ['worker_id' => $w2, 'note' => 'moja']);
        self::assertSame((int) $w1, (int) $res->data()['worker_id'], 'presun ku kolegovi robí len správca');
    }

    /**
     * @dataProvider databases
     */
    public function testUpdateWrapsDomainErrorWithStatus400ForUnknownBooking(string $driver): void
    {
        $t = $this->kernel($driver);
        $t->actor->set(Actor::manager());
        try {
            $this->call($t, 'POST', '/admin/bookings/999999', [], ['note' => 'x']);
            self::fail('neexistujúca rezervácia musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_404', $e->errorCode());
            self::assertSame(400, $e->status(), 'chyba domény sa zabalí na stav 400 ako WP_Error::add_data');
        }
    }

    /**
     * @dataProvider databases
     */
    public function testCustomersSearchesByNameEmailAndSlovakPhonePrefix(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $t->actor->set(Actor::manager());
        Fixtures::insert($db, 'customers', [
            'first_name' => 'Jana', 'last_name' => 'Nová', 'email' => 'jana@example.com', 'phone' => '+421911111111',
        ]);
        Fixtures::insert($db, 'customers', [
            'first_name' => 'Peter', 'last_name' => 'Nový', 'email' => 'peter@example.com', 'phone' => '+421911222222',
        ]);

        $byName = $this->call($t, 'GET', '/admin/customers', ['q' => 'Nová'])->data();
        self::assertCount(1, $byName);
        self::assertSame('jana@example.com', $byName[0]['email']);

        $byEmail = $this->call($t, 'GET', '/admin/customers', ['q' => 'peter@example.com'])->data();
        self::assertCount(1, $byEmail);

        $byPhonePrefix = $this->call($t, 'GET', '/admin/customers', ['q' => '0911222222'])->data();
        self::assertCount(1, $byPhonePrefix, 'tvar s 0 nájde zákazníka uloženého ako +421');
        self::assertSame('peter@example.com', $byPhonePrefix[0]['email']);
    }

    /**
     * @dataProvider databases
     */
    public function testBlockCreatesForOperationAsManagerAndForOwnAsWorker(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        [$w1] = $this->worker2AndService($t);

        $t->actor->set(Actor::manager());
        try {
            $this->call($t, 'POST', '/admin/blocked', [], [
                'start' => '2027-03-15 10:00', 'end' => '2027-03-15 09:00',
            ]);
            self::fail('koniec pred začiatkom musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame(400, $e->status());
        }
        $res = $this->call($t, 'POST', '/admin/blocked', [], [
            'start' => '2027-03-15 10:00', 'end' => '2027-03-15 11:00', 'note' => 'servis',
        ]);
        $id = (int) $res->data()['id'];
        self::assertNull($db->value('SELECT worker_id FROM ' . $db->table('blocked') . ' WHERE id = ?', [$id]));

        $t->actor->set(Actor::worker($w1));
        $res2 = $this->call($t, 'POST', '/admin/blocked', [], [
            'worker_id' => 0, 'start' => '2027-03-15 08:00', 'end' => '2027-03-15 09:00', 'note' => 'moje',
        ]);
        $id2 = (int) $res2->data()['id'];
        self::assertSame(
            $w1,
            (int) $db->value('SELECT worker_id FROM ' . $db->table('blocked') . ' WHERE id = ?', [$id2]),
            'pracovník blokuje len svoj čas, nie celú prevádzku'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testUnblockForbidsWorkerForColleagueAndAllowsOwn(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        [$w1, $w2] = $this->worker2AndService($t);
        $colleague = Fixtures::insert($db, 'blocked', [
            'worker_id' => $w2, 'start_at' => '2027-03-15 08:00:00', 'end_at' => '2027-03-15 09:00:00',
        ]);
        $own = Fixtures::insert($db, 'blocked', [
            'worker_id' => $w1, 'start_at' => '2027-03-15 09:00:00', 'end_at' => '2027-03-15 10:00:00',
        ]);

        $t->actor->set(Actor::worker($w1));
        try {
            $this->call($t, 'DELETE', '/admin/blocked/' . $colleague);
            self::fail('zrušenie voľna kolegu musí zlyhať');
        } catch (DomainError $e) {
            self::assertSame('rzv_forbidden', $e->errorCode());
            self::assertSame(403, $e->status());
        }
        $res = $this->call($t, 'DELETE', '/admin/blocked/' . $own);
        self::assertSame(['ok' => true], $res->data());
        self::assertNull($db->value('SELECT id FROM ' . $db->table('blocked') . ' WHERE id = ?', [$own]));
    }

    /**
     * Pracovné hodiny každý deň 09:00–17:00 (ako ScheduleTest).
     *
     * @return array<int,array<string,mixed>>
     */
    private function hours(): array
    {
        $day = ['open' => true, 'intervals' => [['09:00', '17:00']]];
        return [1 => $day, 2 => $day, 3 => $day, 4 => $day, 5 => $day, 6 => $day, 7 => $day];
    }

    /**
     * @dataProvider databases
     */
    public function testBootstrapForManagerAndWorker(string $driver): void
    {
        $t  = $this->kernel($driver, ['hours' => ['1' => [['09:00', '17:00']]], 'interval' => '15', 'currency' => '€']);
        $db = $t->kernel->db();
        [$w1, $w2, $svc] = $this->worker2AndService($t);
        $db->update('workers', ['color' => '#123456'], ['id' => $w1]);
        $addon = Fixtures::insert($db, 'addons', ['name' => 'Masáž', 'price' => 10, 'duration' => 15, 'active' => 1]);
        $db->insert('service_addon', ['service_id' => $svc, 'addon_id' => $addon]);
        $t->actor->set(Actor::manager());
        $d = $this->call($t, 'GET', '/admin/bootstrap')->data();
        $keys = ['me', 'workers', 'services', 'addons', 'statuses', 'hours', 'interval', 'currency', 'methods'];
        self::assertSame($keys, array_keys($d));
        self::assertSame(0, $d['me']);
        self::assertSame([
            ['id' => $w1, 'name' => 'Jana', 'color' => '#123456', 'active' => 1],
            ['id' => $w2, 'name' => 'Peter', 'color' => '', 'active' => 1],
        ], $d['workers']);
        self::assertSame([[
            'id' => $svc, 'name' => 'Strihanie', 'duration' => 60, 'price' => 0.0, 'active' => 1, 'kind' => 'service',
            'workers' => [$w1], 'addons' => [$addon],
        ]], $d['services']);
        self::assertSame([['id' => $addon, 'name' => 'Masáž', 'price' => 10.0, 'duration' => 15]], $d['addons']);
        self::assertArrayHasKey('awaiting_payment', $d['statuses']);
        self::assertSame(['1' => [['09:00', '17:00']]], $d['hours']);
        self::assertSame(15, $d['interval']);
        self::assertSame('€', $d['currency']);
        $methods = ['transfer', 'cash', 'card', 'other'];
        self::assertSame($methods, array_keys($d['methods']), 'bez pending, stripe a voucher');

        $t->actor->set(Actor::worker($w2));
        $d = $this->call($t, 'GET', '/admin/bootstrap')->data();
        self::assertSame($w2, $d['me']);
        self::assertSame([$w2], array_column($d['workers'], 'id'), 'pracovník vidí len seba');
    }

    /**
     * Dvaja aktívni pracovníci a služba, ktorú robí len prvý z nich.
     *
     * @return array{0:int,1:int,2:int} [worker1, worker2, service]
     */
    private function worker2AndService(TestKernel $t): array
    {
        $db  = $t->kernel->db();
        $w1  = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $w2  = Fixtures::insert($db, 'workers', ['name' => 'Peter', 'active' => 1]);
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'duration' => 60]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $w1]);
        return [$w1, $w2, $svc];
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
        $request = (new Request($method, $path, $query, $json))->withParams($args);
        return $router->handle($route, $request);
    }
}
