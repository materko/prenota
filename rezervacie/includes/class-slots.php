<?php
/**
 * Výpočet voľných termínov služby – fasáda nad Prenota\Core\Domain\Slots.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Termín pre pracovníka je voľný, ak:
 *  - leží celý v pracovnom čase (vlastný čas pracovníka, inak čas prevádzky),
 *  - neprekrýva blokovaný čas (celoprevádzkový alebo pracovníka),
 *  - neprekrýva inú rezerváciu pracovníka (vrátane prestávok pred/po),
 *    okrem skupinovej služby v tom istom čase, kým je voľná kapacita,
 *  - pre každú miestnosť/prístroj služby je voľná aspoň 1 jednotka,
 *  - je najskôr "hours_before" hodín od teraz a najneskôr "days_ahead" dní dopredu.
 */
class Slots {

	/**
	 * Plán voľných termínov z jadra, ktorý táto fasáda obaľuje.
	 *
	 * @var \Prenota\Core\Domain\Schedule
	 */
	private \Prenota\Core\Domain\Schedule $schedule;

	/**
	 * Fasáda obaľuje už pripravený plán jadra.
	 *
	 * @param \Prenota\Core\Domain\Schedule $schedule Plán z jadra.
	 */
	private function __construct( \Prenota\Core\Domain\Schedule $schedule ) {
		$this->schedule = $schedule;
	}

	/**
	 * Vytvorí výpočtový objekt pre službu, jej pracovníkov a zdroje.
	 *
	 * @param int   $service_id      ID služby.
	 * @param int[] $addon_ids       ID vybraných doplnkov (predlžujú trvanie).
	 * @param int   $worker_id       Požadovaný pracovník, 0 = ktokoľvek.
	 * @param int   $exclude_booking ID rezervácie, ktorú pri kolíziách ignorovať.
	 * @param bool  $admin           Admin režim bez obmedzení online rezervácie.
	 * @return self|null Objekt alebo null, ak služba neexistuje alebo nie je dostupná.
	 */
	public static function make( int $service_id, array $addon_ids = array(), int $worker_id = 0, int $exclude_booking = 0, bool $admin = false ): ?self {
		$schedule = self::core()->make( $service_id, $addon_ids, $worker_id, $exclude_booking, $admin );
		return $schedule ? new self( $schedule ) : null;
	}

	/**
	 * Súčet trvania povolených a aktívnych doplnkov služby.
	 *
	 * @param int   $service_id ID služby.
	 * @param int[] $addon_ids  ID vybraných doplnkov.
	 * @return int Predĺženie trvania v minútach.
	 */
	public static function addons_duration( int $service_id, array $addon_ids ): int {
		return self::core()->addonsDuration( $service_id, $addon_ids );
	}

	/**
	 * Pracovný čas pracovníka: vlastný, ak je nastavený, inak čas prevádzky.
	 *
	 * @param array<string,mixed> $w Riadok pracovníka.
	 * @return array<int|string,mixed> Pracovné hodiny podľa dňa v týždni (1 = pondelok … 7 = nedeľa).
	 */
	public static function worker_hours( array $w ): array {
		return self::core()->workerHours( $w );
	}

	/**
	 * Celkové trvanie rezervácie (služba + doplnky) v minútach.
	 *
	 * @return int Trvanie v minútach.
	 */
	public function duration(): int {
		return $this->schedule->duration();
	}

	/**
	 * ID pracovníkov, ktorí môžu službu vykonať (zoradení podľa priority).
	 *
	 * @return int[] Zoznam ID pracovníkov (0 = prenájom bez pracovníka).
	 */
	public function worker_ids(): array {
		return $this->schedule->workerIds();
	}

	/**
	 * Prednačítanie blokácií a rezervácií pre rozsah dátumov (Y-m-d, vrátane).
	 *
	 * @param string $from Prvý deň rozsahu (Y-m-d).
	 * @param string $to   Posledný deň rozsahu (Y-m-d).
	 * @return void
	 */
	public function load( string $from, string $to ): void {
		$this->schedule->load( $from, $to );
	}

	/**
	 * Voľné časy v daný deň.
	 *
	 * @param string $date Deň (Y-m-d).
	 * @return array<string,int[]> 'H:i' => [worker_id, …] (zoradené podľa priority).
	 */
	public function day( string $date ): array {
		return $this->schedule->day( $date );
	}

	/**
	 * Admin: je konkrétny čas voľný pre pracovníka? (ignoruje pracovný čas, ak $ignore_hours).
	 *
	 * @param int    $worker_id    ID pracovníka.
	 * @param string $start_at     Začiatok termínu (Y-m-d H:i:s).
	 * @param bool   $ignore_hours Či ignorovať pracovný čas a kontrolovať len kolízie.
	 * @return bool True, ak je termín voľný.
	 */
	public function check( int $worker_id, string $start_at, bool $ignore_hours = false ): bool {
		return $this->schedule->check( $worker_id, $start_at, $ignore_hours );
	}

	/**
	 * Dátumy (Y-m-d) v rozsahu, v ktorých je aspoň jeden voľný čas.
	 *
	 * @param string $from Prvý deň rozsahu (Y-m-d).
	 * @param string $to   Posledný deň rozsahu (Y-m-d).
	 * @return string[] Zoznam dní s voľným termínom.
	 */
	public function days( string $from, string $to ): array {
		return $this->schedule->days( $from, $to );
	}

	/**
	 * Doména voľných termínov v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Slots {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Slots::class );
	}
}
