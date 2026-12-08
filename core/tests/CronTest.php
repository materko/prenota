<?php

/**
 * - Test pravidelnej údržby (Cron::tick) a poslucháčov synchronizácie kalendárov (Cron::listen).
 */

declare(strict_types=1);

namespace Prenota\Core\Tests;

use Prenota\Core\Cron;
use Prenota\Core\Settings\Defaults;
use Prenota\Core\Tests\Domain\DomainTestCase;
use Prenota\Core\Tests\Storage\Fixtures;

final class CronTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testTickSendsReminderAndDispatchesEvent(string $driver): void
    {
        $defaults = (new TestKernel())->kernel->get(Defaults::class)->all('Demo', 'demo@example.test');
        $t        = $this->kernel($driver, ['reminder_hours' => 24] + $defaults);
        $db       = $t->kernel->db();
        $service  = Fixtures::insert($db, 'services', ['name' => 'Strih', 'duration' => 60]);
        $customer = Fixtures::insert($db, 'customers', ['first_name' => 'Eva', 'email' => 'eva@example.test']);
        $id       = Fixtures::insert($db, 'bookings', [
            'service_id'    => $service,
            'customer_id'   => $customer,
            'status'        => 'confirmed',
            'start_at'      => '2027-03-11 10:00:00',
            'end_at'        => '2027-03-11 11:00:00',
            'created_at'    => '2027-03-01 09:00:00',
            'reminder_sent' => 0,
        ]);
        $order = [];
        $t->kernel->events()->listen(Cron::EVENT, function () use (&$order, $t): void {
            $order[] = 'rzv_cron after ' . count($t->mails) . ' mail(s)';
        });
        $t->kernel->get(Cron::class)->tick();
        self::assertSame(['rzv_cron after 1 mail(s)'], $order);
        self::assertSame('eva@example.test', $t->mails[0]['to']);
        self::assertStringStartsWith('Reminder: Strih', (string) $t->mails[0]['subject']);
        $sql = 'SELECT reminder_sent FROM ' . $db->table('bookings') . ' WHERE id = ?';
        self::assertSame('1', $db->value($sql, [$id]));
        $t->kernel->get(Cron::class)->tick();
        self::assertCount(1, $t->mails, 'pripomienka sa nepošle dvakrát');
        self::assertSame(900, Cron::INTERVAL);
    }

    /**
     * @dataProvider databases
     */
    public function testListenQueuesCalendarPush(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        $t->kernel->get(Cron::class)->listen();
        Fixtures::insert($db, 'calendars', [
            'provider' => 'caldav',
            'active'   => 1,
            'do_push'  => 1,
            'do_pull'  => 0,
            'config'   => '{}',
        ]);
        $id = Fixtures::insert($db, 'bookings', ['status' => 'confirmed', 'start_at' => '2027-03-12 10:00:00']);
        $t->kernel->events()->dispatch('rezervacie_booking_created', ['id' => $id]);
        self::assertArrayHasKey('rezervacie_sync_push', $t->scheduler->queued, 'zmena rezervácie naplánuje zápis');
        $t->scheduler->run($t->kernel->events());
        self::assertSame([], $t->scheduler->queued, 'rezervacie_sync_push spustí zápis (Manager::onPush)');
        $t->kernel->events()->dispatch('rezervacie_booking_status', 'nie je riadok');
        self::assertSame([], $t->scheduler->queued, 'neplatný argument udalosti nič nenaplánuje');
    }
}
