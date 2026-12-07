<?php

/**
 * - Test pridania na čakaciu listinu, upozornenia pri uvoľnení termínu a vypršania starých záznamov.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Mailer;
use Prenota\Core\Domain\Waitlist;
use Prenota\Core\DomainError;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class WaitlistTest extends DomainTestCase
{
    public function testAddRejectsWhenWaitlistDisabled(): void
    {
        $w = (new TestKernel())->kernel->get(Waitlist::class);
        $this->expectAddError(
            $w,
            ['service_id' => 1, 'date' => '2027-03-20'],
            'rzv_off',
            'The waitlist is not enabled.'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testAddRejectsInvalidServiceOrDate(string $driver): void
    {
        $t        = $this->kernel($driver, ['waitlist' => true]);
        $db       = $t->kernel->db();
        $inactive = Fixtures::insert($db, 'services', ['active' => 0]);
        $active   = Fixtures::insert($db, 'services', ['active' => 1]);
        $w        = $t->kernel->get(Waitlist::class);

        $this->expectAddError(
            $w,
            ['service_id' => $inactive, 'date' => '2027-03-20'],
            'rzv_input',
            'Invalid service or date.'
        );
        $this->expectAddError(
            $w,
            ['service_id' => 999, 'date' => '2027-03-20'],
            'rzv_input',
            'Invalid service or date.'
        );
        $this->expectAddError(
            $w,
            ['service_id' => $active, 'date' => 'not-a-date'],
            'rzv_input',
            'Invalid service or date.'
        );
        $this->expectAddError(
            $w,
            ['service_id' => $active, 'date' => '2027-01-01'],
            'rzv_input',
            'Invalid service or date.'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testAddInsertsRecordAndNotifiesAdmin(string $driver): void
    {
        if (!class_exists(Mailer::class)) {
            self::markTestIncomplete('Mailer ešte nie je v jadre – test doplniť po jeho prevode.');
        }
        $t   = $this->kernel($driver, [
            'waitlist' => true, 'notify_admin' => true, 'business_email' => 'admin@example.com',
        ]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'active' => 1]);
        $w   = $t->kernel->get(Waitlist::class);

        $id = $w->add([
            'service_id' => $svc, 'date' => '2027-03-20', 'time_from' => '10:00', 'time_to' => '12:00',
            'first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'jana@example.com',
        ]);
        self::assertGreaterThan(0, $id);
        $row = $t->kernel->repo(Tables::class)->row('waitlist', $id);
        self::assertNotNull($row);
        self::assertSame('waiting', $row['status']);
        self::assertSame('10:00:00', $row['time_from']);
        self::assertSame('12:00:00', $row['time_to']);
        self::assertNotEmpty($t->mails, 'Administrátor má dostať upozornenie na nový záznam.');
    }

    public function testOnSlotFreedNoopWhenDisabled(): void
    {
        $t = new TestKernel();
        $t->kernel->get(Waitlist::class)->onSlotFreed(['start_at' => '2027-03-11 10:00:00']);
        self::assertSame([], $t->mails);
    }

    public function testOnSlotFreedSkipsPastDate(): void
    {
        $t = new TestKernel(['waitlist' => true, 'waitlist_auto' => true]);
        $t->kernel->get(Waitlist::class)->onSlotFreed(['start_at' => '2027-01-01 10:00:00']);
        self::assertSame([], $t->mails);
    }

    /**
     * @dataProvider databases
     */
    public function testOnSlotFreedNotifiesMatchingWaitersWithinWindow(string $driver): void
    {
        if (!class_exists(Mailer::class)) {
            self::markTestIncomplete('Mailer ešte nie je v jadre – test doplniť po jeho prevode.');
        }
        $t   = $this->kernel($driver, ['waitlist' => true, 'waitlist_auto' => true, 'hours' => $this->hours()]);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert(
            $db,
            'services',
            ['name' => 'Strihanie', 'active' => 1, 'visible' => 1, 'duration' => 60]
        );
        $wk  = Fixtures::insert($db, 'workers', ['name' => 'Jana', 'active' => 1]);
        $db->insert('service_worker', ['service_id' => $svc, 'worker_id' => $wk]);
        $cust = Fixtures::insert(
            $db,
            'customers',
            ['first_name' => 'Peter', 'last_name' => 'Novy', 'email' => 'peter@example.com']
        );
        $wlid = Fixtures::insert($db, 'waitlist', [
            'customer_id' => $cust, 'service_id' => $svc, 'worker_id' => $wk,
            'date' => '2027-03-11', 'time_from' => '09:00:00', 'time_to' => '11:00:00', 'status' => 'waiting',
        ]);

        $t->kernel->get(Waitlist::class)->onSlotFreed(['start_at' => '2027-03-11 10:00:00']);

        self::assertNotEmpty($t->mails, 'Čakateľ v okne 09:00–11:00 má dostať upozornenie.');
        $row = $t->kernel->repo(Tables::class)->row('waitlist', $wlid);
        self::assertNotNull($row);
        self::assertSame('notified', $row['status']);
        self::assertNotNull($row['notified_at']);
    }

    /**
     * @dataProvider databases
     */
    public function testCleanupExpiresOnlyPastWaitingEntries(string $driver): void
    {
        $t      = $this->kernel($driver);
        $db     = $t->kernel->db();
        $past   = Fixtures::insert($db, 'waitlist', ['date' => '2027-01-01', 'status' => 'waiting']);
        $future = Fixtures::insert($db, 'waitlist', ['date' => '2027-12-01', 'status' => 'waiting']);
        $done   = Fixtures::insert($db, 'waitlist', ['date' => '2027-01-01', 'status' => 'notified']);

        $t->kernel->get(Waitlist::class)->cleanup();

        $tables   = $t->kernel->repo(Tables::class);
        $pastRow  = $tables->row('waitlist', $past);
        $futRow   = $tables->row('waitlist', $future);
        $doneRow  = $tables->row('waitlist', $done);
        self::assertNotNull($pastRow);
        self::assertNotNull($futRow);
        self::assertNotNull($doneRow);
        self::assertSame('expired', $pastRow['status']);
        self::assertSame('waiting', $futRow['status']);
        self::assertSame('notified', $doneRow['status'], 'Len status waiting sa mení.');
    }

    /**
     * @param array<string,mixed> $d
     */
    private function expectAddError(Waitlist $w, array $d, string $code, string $message): void
    {
        try {
            $w->add($d);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame($code, $e->errorCode());
            self::assertSame($message, $e->getMessage());
        }
    }

    /**
     * Pracovný čas prevádzky: otvorené každý deň 09:00–17:00.
     *
     * @return array<int,array<string,mixed>>
     */
    private function hours(): array
    {
        $day = ['open' => true, 'intervals' => [['09:00', '17:00']]];
        return [1 => $day, 2 => $day, 3 => $day, 4 => $day, 5 => $day, 6 => $day, 7 => $day];
    }
}
