<?php

/**
 * - SQL synchronizácie kalendárov: pripojenia (calendars), väzby udalostí (calendar_events).
 * - Aj prevzaté blokované časy (blocked), ktoré sync vytvára z cudzích udalostí.
 * - Jediný zápis do bookings, ktorý sync potrebuje priamo (posun konca pri zhode začiatku).
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class CalendarRepository extends Repository
{
    /**
     * Vloží nové pripojenie a vráti jeho ID.
     *
     * @param array<string,scalar|null> $data Stĺpce pripojenia.
     */
    public function insertCalendar(array $data): int
    {
        return $this->db->insert('calendars', $data);
    }

    /**
     * Upraví pripojenie.
     *
     * @param array<string,scalar|null> $data Meniace sa stĺpce.
     */
    public function updateCalendar(int $id, array $data): void
    {
        $this->db->update('calendars', $data, ['id' => $id]);
    }

    /**
     * Zmaže pripojenie.
     */
    public function deleteCalendar(int $id): void
    {
        $this->db->delete('calendars', ['id' => $id]);
    }

    /**
     * Zmaže prevzaté blokované časy pripojenia.
     */
    public function deleteBlockedByCalendar(int $calendarId): void
    {
        $this->db->delete('blocked', ['calendar_id' => $calendarId]);
    }

    /**
     * Prevzaté blokované časy jedného pripojenia.
     *
     * @return list<array<string,mixed>>
     */
    public function blockedByCalendar(int $calendarId): array
    {
        return $this->db->select(
            'SELECT * FROM ' . $this->t('blocked') . ' WHERE calendar_id = ?',
            [$calendarId]
        );
    }

    /**
     * Vloží nový prevzatý blokovaný čas a vráti jeho ID.
     *
     * @param array<string,scalar|null> $data Stĺpce blokovaného času.
     */
    public function insertBlocked(array $data): int
    {
        return $this->db->insert('blocked', $data);
    }

    /**
     * Upraví prevzatý blokovaný čas.
     *
     * @param array<string,scalar|null> $data Meniace sa stĺpce.
     */
    public function updateBlocked(int $id, array $data): void
    {
        $this->db->update('blocked', $data, ['id' => $id]);
    }

    /**
     * Zmaže prevzatý blokovaný čas.
     */
    public function deleteBlocked(int $id): void
    {
        $this->db->delete('blocked', ['id' => $id]);
    }

    /**
     * Zmaže väzby udalostí pripojenia na kalendár.
     */
    public function deleteEventsByCalendar(int $calendarId): void
    {
        $this->db->delete('calendar_events', ['calendar_id' => $calendarId]);
    }

    /**
     * Zaradí rezerváciu na zápis do kalendára, ak väzba ešte neexistuje.
     */
    public function queueEvent(int $calendarId, int $bookingId): void
    {
        $this->db->execute(
            $this->dialect()->insertIgnore() . ' ' . $this->t('calendar_events')
            . ' (calendar_id, booking_id, dirty) VALUES (?, ?, 1)',
            [$calendarId, $bookingId]
        );
    }

    /**
     * Označí väzby rezervácie okrem jedného pripojenia ako neaktuálne (dirty) a vynuluje ich pokusy.
     */
    public function markOtherEventsDirty(int $bookingId, int $exceptCalendarId): void
    {
        $this->db->execute(
            'UPDATE ' . $this->t('calendar_events')
            . ' SET dirty = 1, attempts = 0 WHERE booking_id = ? AND calendar_id <> ?',
            [$bookingId, $exceptCalendarId]
        );
    }

    /**
     * Či existuje aspoň jedna neaktuálna (dirty) väzba udalosti.
     */
    public function hasDirtyEvents(): bool
    {
        return null !== $this->db->value(
            'SELECT 1 FROM ' . $this->t('calendar_events') . ' WHERE dirty = 1 LIMIT 1'
        );
    }

    /**
     * Neaktuálne väzby na zápis (najstaršie prvé), ktoré ešte neprekročili počet pokusov.
     *
     * @return list<array<string,mixed>>
     */
    public function dirtyEvents(int $maxAttempts, int $limit): array
    {
        return $this->db->select(
            'SELECT * FROM ' . $this->t('calendar_events')
            . ' WHERE dirty = 1 AND attempts < ? ORDER BY id ASC LIMIT ?',
            [$maxAttempts, $limit]
        );
    }

    /**
     * Väzby udalostí jedného pripojenia.
     *
     * @return list<array<string,mixed>>
     */
    public function eventsByCalendar(int $calendarId): array
    {
        return $this->db->select(
            'SELECT * FROM ' . $this->t('calendar_events') . ' WHERE calendar_id = ?',
            [$calendarId]
        );
    }

    /**
     * Upraví väzbu udalosti.
     *
     * @param array<string,scalar|null> $data Meniace sa stĺpce.
     */
    public function updateEvent(int $id, array $data): void
    {
        $this->db->update('calendar_events', $data, ['id' => $id]);
    }

    /**
     * Zmaže väzbu udalosti.
     */
    public function deleteEvent(int $id): void
    {
        $this->db->delete('calendar_events', ['id' => $id]);
    }

    /**
     * Posunie koniec rezervácie podľa zmeny dĺžky udalosti v kalendári (začiatok sa nemenil).
     */
    public function updateBookingTime(int $bookingId, string $endAt, string $updatedAt): void
    {
        $this->db->update('bookings', ['end_at' => $endAt, 'updated_at' => $updatedAt], ['id' => $bookingId]);
    }
}
