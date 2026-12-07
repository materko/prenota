<?php
/**
 * Rezervácie – fasáda nad Prenota\Core\Domain\Booking.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Model rezervácie: vytvorenie s kontrolou termínu, úpravy, stavy a dotazy.
 */
class Booking {

	/**
	 * Popisy hodnôt (STATUSES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function statuses(): array {
		return self::core()->statuses();
	}

	/**
	 * Vytvorí rezerváciu.
	 *
	 * $d: service_id, worker_id (0 = ktokoľvek), date (Y-m-d), time (H:i), addons[], answers{field_id:val},
	 *     first_name, last_name, email, phone, note, [status, internal_note, price, force] (admin).
	 *
	 * @param array<string,mixed> $d     Vstupné údaje rezervácie.
	 * @param bool                $admin Či ide o vytvorenie z administrácie (bez obmedzení online rezervácie).
	 * @return array<string,mixed>|\WP_Error Riadok rezervácie alebo chyba.
	 */
	public static function create( array $d, bool $admin = false ) {
		return Bridge\Errors::call( fn() => self::core()->create( $d, $admin ) );
	}

	/**
	 * Admin úprava (presun termínu, pracovník, cena, poznámky, stav).
	 *
	 * @param int                 $id ID rezervácie.
	 * @param array<string,mixed> $d  Meniteľné polia rezervácie.
	 * @return array<string,mixed>|\WP_Error Upravená rezervácia alebo chyba.
	 */
	public static function update( int $id, array $d ) {
		return Bridge\Errors::call( fn() => self::core()->update( $id, $d ) );
	}

	/**
	 * Zmení stav rezervácie, vyrieši kódy a poukážky, odošle e-mail a uvoľní termín čakateľom.
	 *
	 * @param int    $id     ID rezervácie.
	 * @param string $status Nový stav (kľúč z self::statuses()).
	 * @param bool   $notify Či poslať zákazníkovi e-mail.
	 * @return array<string,mixed>|\WP_Error Rezervácia po zmene alebo chyba.
	 */
	public static function set_status( int $id, string $status, bool $notify = true ) {
		return Bridge\Errors::call( fn() => self::core()->setStatus( $id, $status, $notify ) );
	}

	/**
	 * Zrušenie zákazníkom cez odkaz z e-mailu.
	 *
	 * @param string $token Token rezervácie z odkazu.
	 * @return array<string,mixed>|\WP_Error Zrušená rezervácia alebo chyba.
	 */
	public static function cancel_by_customer( string $token ) {
		return Bridge\Errors::call( fn() => self::core()->cancelByCustomer( $token ) );
	}

	/**
	 * Zistí, či môže zákazník rezerváciu ešte sám zrušiť (stav, nastavenie, lehota).
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return true|\WP_Error True, ak je zrušenie možné, inak chyba s dôvodom.
	 */
	public static function can_customer_cancel( array $b ) {
		return Bridge\Errors::call( fn() => self::core()->canCustomerCancel( $b ) );
	}

	/**
	 * Načíta rezerváciu podľa ID aj s údajmi zákazníka, služby a pracovníka.
	 *
	 * @param int $id ID rezervácie.
	 * @return array<string,mixed>|null Rezervácia alebo null.
	 */
	public static function get( int $id ): ?array {
		return self::core()->get( $id );
	}

	/**
	 * Načíta rezerváciu podľa verejného tokenu (po overení formátu tokenu).
	 *
	 * @param string $token Token rezervácie.
	 * @return array<string,mixed>|null Rezervácia alebo null.
	 */
	public static function by_token( string $token ): ?array {
		return self::core()->byToken( $token );
	}

	/**
	 * Zoznam s filtrami: from, to (Y-m-d), status, worker_id, service_id, customer_id, q, limit, offset.
	 *
	 * @param array<string,mixed> $f Filtre zoznamu.
	 * @return array<int,array<string,mixed>> Zoznam rezervácií.
	 */
	public static function query( array $f = array() ): array {
		return self::core()->query( $f );
	}

	/**
	 * Spočíta rezervácie podľa rovnakých filtrov ako query().
	 *
	 * @param array<string,mixed> $f Filtre zoznamu.
	 * @return int Počet rezervácií.
	 */
	public static function count( array $f = array() ): int {
		return self::core()->count( $f );
	}

	/**
	 * Riadky doplnkových služieb (id, názov, cena, trvanie) povolené pre danú službu.
	 *
	 * @param int   $service_id ID služby.
	 * @param int[] $ids        Vybrané ID doplnkov.
	 * @return array<int,array<string,mixed>> Zoznam doplnkov na uloženie do rezervácie.
	 */
	public static function addon_rows( int $service_id, array $ids ): array {
		return self::core()->addonRows( $service_id, $ids );
	}

	/**
	 * Vygeneruje náhodný token rezervácie pre verejný odkaz.
	 *
	 * @return string Alfanumerický token dĺžky 32.
	 */
	public static function token(): string {
		return self::core()->token();
	}

	/**
	 * Verejný odkaz na správu rezervácie zákazníkom.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return string URL odkazu.
	 */
	public static function manage_url( array $b ): string {
		return self::core()->manageUrl( $b );
	}

	/**
	 * Doména rezervácií v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Booking {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Booking::class );
	}
}
