<?php
/**
 * Obojsmerná synchronizácia rezervácií s externými kalendármi – fasáda nad Prenota\Core\Calendar\Sync\Manager.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Riadi pripojenia, frontu zápisov do kalendárov a preberanie zmien z kalendárov.
 *
 * Logika je v jadre (Prenota\Core\Calendar\Sync\Manager), táto trieda len pripája hooky a deleguje.
 */
class Manager {

	/**
	 * Pripojí hooky rezervácií a cronu.
	 */
	public static function init(): void {
		foreach ( array( 'rezervacie_booking_created', 'rezervacie_booking_updated', 'rezervacie_booking_status', 'rezervacie_booking_paid' ) as $hook ) {
			add_action( $hook, array( self::class, 'on_booking' ), 20, 1 );
		}
		add_action( 'rzv_cron', array( self::class, 'run' ), 20 );
		add_action( 'rezervacie_sync_push', array( self::class, 'on_push' ) );
		Feed::init();
	}

	/**
	 * Typy pripojení.
	 *
	 * @return array<string,string> Kľúč poskytovateľa => názov.
	 */
	public static function providers(): array {
		return self::core()->providers();
	}

	/**
	 * Globálne nastavenia synchronizácie (prihlasovacie údaje aplikácie Google, tajomstvo odberov).
	 *
	 * @return array{google_client_id:string,google_client_secret:string,feed_secret:string} Nastavenia.
	 */
	public static function options(): array {
		return self::core()->options();
	}

	/**
	 * Uloží globálne nastavenia synchronizácie.
	 *
	 * @param array<string,string> $changes Meniace sa kľúče.
	 */
	public static function save_options( array $changes ): void {
		self::core()->saveOptions( $changes );
	}

	/**
	 * Zoznam pripojení.
	 *
	 * @param bool $active_only Len zapnuté pripojenia.
	 * @return array<int,array<string,mixed>> Pripojenia s dekódovaným config.
	 */
	public static function calendars( bool $active_only = false ): array {
		return self::core()->calendars( $active_only );
	}

	/**
	 * Jedno pripojenie.
	 *
	 * @param int $id ID pripojenia.
	 * @return array<string,mixed>|null Pripojenie alebo null.
	 */
	public static function get( int $id ): ?array {
		return self::core()->get( $id );
	}

	/**
	 * Vytvorí alebo upraví pripojenie.
	 *
	 * @param int                 $id   ID pripojenia, 0 pre nové.
	 * @param array<string,mixed> $data Stĺpce; config ako pole.
	 * @return int ID pripojenia.
	 */
	public static function save( int $id, array $data ): int {
		return self::core()->save( $id, $data );
	}

	/**
	 * Uloží len nastavenia pripojenia (napr. obnovený token).
	 *
	 * @param int                 $id     ID pripojenia.
	 * @param array<string,mixed> $config Nastavenia.
	 */
	public static function save_config( int $id, array $config ): void {
		self::core()->saveConfig( $id, $config );
	}

	/**
	 * Zmaže pripojenie, jeho prevzaté blokované časy a väzby na udalosti.
	 *
	 * Udalosti už zapísané v externom kalendári tam zostávajú.
	 *
	 * @param int $id ID pripojenia.
	 */
	public static function remove( int $id ): void {
		self::core()->remove( $id );
	}

	/**
	 * Poskytovateľ pre pripojenie – objekt jadra, volá ho len táto fasáda (sync).
	 *
	 * @param array<string,mixed> $calendar Pripojenie.
	 * @throws \RuntimeException Pri neznámom type pripojenia.
	 */
	public static function provider( array $calendar ): \Prenota\Core\Calendar\Sync\Provider {
		return self::core()->provider( $calendar );
	}

	/**
	 * Reakcia na vytvorenie alebo zmenu rezervácie.
	 *
	 * @param mixed $booking Riadok rezervácie z hooku.
	 */
	public static function on_booking( $booking ): void {
		self::core()->onBooking( $booking );
	}

	/**
	 * Zaradí udalosti rezervácie na zápis do všetkých príslušných kalendárov.
	 *
	 * @param int $booking_id ID rezervácie.
	 */
	public static function queue( int $booking_id ): void {
		self::core()->queue( $booking_id );
	}

	/**
	 * Obsluha jednorazovej cron udalosti po zmene rezervácie.
	 */
	public static function on_push(): void {
		self::core()->onPush();
	}

	/**
	 * Zapíše čakajúce udalosti do kalendárov.
	 *
	 * @return int Počet úspešne spracovaných udalostí.
	 */
	public static function push(): int {
		return self::core()->push();
	}

	/**
	 * Prevezme zmeny z jedného kalendára.
	 *
	 * @param array<string,mixed> $cal Pripojenie.
	 * @return array{blocks:int,moved:int,cancelled:int} Počty prevzatých zmien.
	 * @throws \RuntimeException Pri chybe komunikácie alebo podozrivo veľkom počte zmazaní.
	 */
	public static function pull( array $cal ): array {
		return self::core()->pull( $cal );
	}

	/**
	 * Pravidelná synchronizácia: zápis čakajúcich udalostí a prevzatie zmien zo všetkých kalendárov.
	 */
	public static function run(): void {
		self::core()->run();
	}

	/**
	 * Prevezme zmeny z jedného kalendára a zapíše výsledok do jeho stavu.
	 *
	 * @param array<string,mixed> $cal Pripojenie.
	 * @return string Správa o výsledku pre správcu.
	 */
	public static function sync( array $cal ): string {
		return self::core()->sync( $cal );
	}

	/**
	 * Tajná adresa odberu .ics pre pracovníka alebo celú prevádzku.
	 *
	 * @param int $worker_id ID pracovníka, 0 = všetky rezervácie.
	 * @return string URL odberu.
	 */
	public static function feed_url( int $worker_id ): string {
		return self::core()->feedUrl( $worker_id );
	}

	/**
	 * Token odberu odvodený z tajomstva.
	 *
	 * @param int $worker_id ID pracovníka, 0 = všetky rezervácie.
	 * @return string 32 hexadecimálnych znakov.
	 */
	public static function feed_token( int $worker_id ): string {
		return self::core()->feedToken( $worker_id );
	}

	/**
	 * Zostaví obsah odberu .ics pre pracovníka alebo celú prevádzku, ak je token platný.
	 *
	 * @param int    $worker_id ID pracovníka, 0 = všetky rezervácie.
	 * @param string $token     Token z adresy odberu.
	 * @return string|null Text iCalendar, alebo null pri neplatnom tokene.
	 */
	public static function feed( int $worker_id, string $token ): ?string {
		return self::core()->feed( $worker_id, $token );
	}

	/**
	 * Verejný koncový bod odberu (?rzv_ical=<raw>): overí tvar vstupu a vráti kalendár alebo 404.
	 *
	 * @param string $raw Hodnota parametra rzv_ical (pracovník-token, voliteľne s koncovkou .ics).
	 */
	public static function feed_page( string $raw ): \Prenota\Core\Api\Response {
		return self::core()->feedPage( $raw );
	}

	/**
	 * Udalosť kalendára pre rezerváciu.
	 *
	 * @param array<string,mixed> $b   Rezervácia.
	 * @param array<string,mixed> $cal Pripojenie (rozhoduje o zobrazení údajov zákazníka), prázdne pole = všetky údaje.
	 * @return array<string,mixed> Udalosť: uid, start, end, summary, description, location, tentative, booking_id.
	 */
	public static function event( array $b, array $cal = array() ): array {
		return self::core()->event( $b, $cal );
	}

	/**
	 * Synchronizácia kalendárov v jadre.
	 */
	private static function core(): \Prenota\Core\Calendar\Sync\Manager {
		return \Rezervacie\Bridge\Wp::kernel()->get( \Prenota\Core\Calendar\Sync\Manager::class );
	}
}
