<?php
/**
 * Vyhľadanie kalendárov CalDAV – fasáda nad jadrom pre formulár administrácie.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Logika CalDAV je v jadre: Prenota\Core\Calendar\Sync\Caldav.
 * Táto fasáda dodáva len vyhľadanie kalendárov podľa zadanej adresy (admin/class-calendars.php).
 */
class Caldav {

	/**
	 * Riadok pripojenia (formulár administrácie posiela len kľúč config).
	 *
	 * @var array<string,mixed>
	 */
	private array $calendar;

	/**
	 * Uloží pripojenie pre neskoršie vyhľadanie kalendárov.
	 *
	 * @param array<string,mixed> $calendar Pripojenie, aspoň kľúč config.
	 */
	public function __construct( array $calendar ) {
		$this->calendar = $calendar;
	}

	/**
	 * Nájde kalendáre používateľa: zadaná adresa môže byť kolekcia, účet alebo len server.
	 *
	 * @return array<int,array{url:string,name:string}> Kalendáre, ktoré podporujú udalosti.
	 * @throws \RuntimeException Pri chybe komunikácie alebo prihlásenia.
	 */
	public function discover(): array {
		return ( new \Prenota\Core\Calendar\Sync\Caldav( \Rezervacie\Bridge\Wp::kernel(), $this->calendar ) )->discover();
	}
}
