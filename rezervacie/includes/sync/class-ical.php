<?php
/**
 * Formát iCalendar (RFC 5545) – fasáda nad jadrom.
 *
 * - Čítanie udalostí vrátane opakovaní a zápis udalostí dodá Prenota\Core\Calendar\Ical.
 * - Táto trieda dodáva len pásmo webu, aby jadro nepoznalo WordPress.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

use Prenota\Core\Calendar\Ical as CoreIcal;
use Rezervacie\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Parser a generátor iCalendar dát pre CalDAV a ICS odbery.
 */
class Ical {

	/**
	 * Poistka proti nekonečným opakovaniam.
	 */
	const MAX_OCCURRENCES = CoreIcal::MAX_OCCURRENCES;

	/**
	 * Dni v týždni podľa RFC 5545 (ISO číslo dňa).
	 */
	const DAYS = CoreIcal::DAYS;

	/**
	 * Prečíta iCalendar text a vráti výskyty udalostí, ktoré zasahujú do okna.
	 *
	 * @param string $ics  Obsah VCALENDAR.
	 * @param int    $from Začiatok okna (Unix timestamp).
	 * @param int    $to   Koniec okna (Unix timestamp).
	 * @return array<int,array<string,mixed>> Udalosti: uid, occ, start, end, all_day, summary, busy, cancelled, booking_id.
	 */
	public static function parse( string $ics, int $from, int $to ): array {
		return CoreIcal::parse( $ics, $from, $to, Db::tz() );
	}

	/**
	 * Zostaví VCALENDAR s jednou alebo viacerými udalosťami.
	 *
	 * @param array<int,array<string,mixed>> $events Udalosti: uid, start, end, summary, description, location, tentative, booking_id.
	 * @param string                         $name   Názov kalendára (pre ICS odber), prázdny pri jednej udalosti.
	 * @return string Text iCalendar s CRLF koncami riadkov.
	 */
	public static function build( array $events, string $name = '' ): string {
		return CoreIcal::build( $events, $name, Db::tz() );
	}
}
