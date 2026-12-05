<?php

/**
 * - Test SQL synchronizácie kalendárov: pripojenia, väzby udalostí, prevzaté blokovania.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Storage\Repository;

use Prenota\Core\Storage\Repository\CalendarRepository;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\Storage\StorageTestCase;

final class CalendarRepositoryTest extends StorageTestCase
{
    /**
     * @dataProvider databases
     */
    public function testCalendarCrud(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new CalendarRepository($db);

        $id   = $r->insertCalendar(['provider' => 'google', 'name' => 'Práca']);
        $name = 'SELECT name FROM ' . $db->table('calendars') . ' WHERE id = ?';
        self::assertSame('Práca', $db->value($name, [$id]));

        $r->updateCalendar($id, ['name' => 'Súkromné', 'last_error' => 'chyba']);
        $cols = $db->select('SELECT name, last_error FROM ' . $db->table('calendars') . ' WHERE id = ?', [$id]);
        self::assertSame([['name' => 'Súkromné', 'last_error' => 'chyba']], $cols);

        $r->deleteCalendar($id);
        self::assertSame([], $db->select('SELECT id FROM ' . $db->table('calendars') . ' WHERE id = ?', [$id]));
    }

    /**
     * @dataProvider databases
     */
    public function testBlockedCrud(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new CalendarRepository($db);
        $cal = Fixtures::insert($db, 'calendars', ['provider' => 'caldav']);
        $other = Fixtures::insert($db, 'calendars', ['provider' => 'caldav']);
        Fixtures::insert($db, 'blocked', ['calendar_id' => $other]);

        self::assertCount(0, $r->blockedByCalendar($cal));

        $id = $r->insertBlocked([
            'calendar_id' => $cal,
            'start_at'    => '2027-01-02 10:00:00',
            'end_at'      => '2027-01-02 11:00:00',
            'remote_id'   => 'abc',
        ]);
        $rows = $r->blockedByCalendar($cal);
        self::assertCount(1, $rows);
        self::assertSame('abc', $rows[0]['remote_id'] ?? null);

        $r->updateBlocked($id, ['note' => 'Dovolenka']);
        self::assertSame('Dovolenka', $r->blockedByCalendar($cal)[0]['note'] ?? null);

        $r->deleteBlocked($id);
        self::assertCount(0, $r->blockedByCalendar($cal));

        $r->deleteBlockedByCalendar($other);
        self::assertSame([], $r->blockedByCalendar($other));
    }

    /**
     * @dataProvider databases
     */
    public function testEventQueueAndDirty(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new CalendarRepository($db);
        $cal = Fixtures::insert($db, 'calendars', ['provider' => 'google']);
        $booking = Fixtures::insert($db, 'bookings');

        self::assertFalse($r->hasDirtyEvents());

        $r->queueEvent($cal, $booking);
        self::assertTrue($r->hasDirtyEvents());
        $rows = $r->eventsByCalendar($cal);
        self::assertCount(1, $rows);
        self::assertSame((string) $booking, (string) $rows[0]['booking_id']);
        self::assertSame('1', (string) $rows[0]['dirty']);

        // Druhé zaradenie tej istej dvojice nič nepridá (INSERT IGNORE na jedinečný kľúč).
        $r->queueEvent($cal, $booking);
        self::assertCount(1, $r->eventsByCalendar($cal));

        $eventId = (int) $rows[0]['id'];
        $r->updateEvent($eventId, ['dirty' => 0, 'attempts' => 0]);
        self::assertFalse($r->hasDirtyEvents());

        $r->markOtherEventsDirty($booking, 0);
        self::assertTrue($r->hasDirtyEvents());
    }

    /**
     * @dataProvider databases
     */
    public function testDirtyEventsAndDelete(string $driver): void
    {
        $db  = $this->connect($driver);
        $r   = new CalendarRepository($db);
        $cal = Fixtures::insert($db, 'calendars', ['provider' => 'google']);
        $b1  = Fixtures::insert($db, 'bookings');
        $b2  = Fixtures::insert($db, 'bookings');
        $b3  = Fixtures::insert($db, 'bookings');

        $e1 = Fixtures::insert($db, 'calendar_events', [
            'calendar_id' => $cal, 'booking_id' => $b1, 'dirty' => 1, 'attempts' => 0,
        ]);
        Fixtures::insert($db, 'calendar_events', [
            'calendar_id' => $cal, 'booking_id' => $b2, 'dirty' => 1, 'attempts' => 8,
        ]);
        Fixtures::insert($db, 'calendar_events', [
            'calendar_id' => $cal, 'booking_id' => $b3, 'dirty' => 0, 'attempts' => 0,
        ]);

        $dirty = $r->dirtyEvents(8, 50);
        self::assertSame([$e1], array_map('intval', array_column($dirty, 'id')), 'len dirty a pod limitom pokusov');

        $r->deleteEvent($e1);
        self::assertSame([], $r->dirtyEvents(8, 50));
    }

    /**
     * @dataProvider databases
     */
    public function testUpdateBookingTime(string $driver): void
    {
        $db = $this->connect($driver);
        $r  = new CalendarRepository($db);
        $id = Fixtures::insert($db, 'bookings', ['end_at' => '2027-01-01 12:00:00']);

        $r->updateBookingTime($id, '2027-01-01 13:00:00', '2027-01-01 09:00:00');

        $row = $db->row('SELECT * FROM ' . $db->table('bookings') . ' WHERE id = ?', [$id]);
        self::assertSame('2027-01-01 13:00:00', $row['end_at'] ?? null);
        self::assertSame('2027-01-01 09:00:00', $row['updated_at'] ?? null);
    }
}
