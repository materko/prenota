<?php
/**
 * Darčekové poukážky a permanentky.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Darčekové poukážky a permanentky.
 *  value   – hodnotová poukážka (zostatok v €, dá sa čerpať po častiach)
 *  service – poukážka na konkrétnu službu (1 vstup)
 *  pass    – permanentka (N vstupov na službu)
 */
class Vouchers {

	/**
	 * Popisy hodnôt (KINDS) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function kinds(): array {
		return self::core()->kinds();
	}
	/**
	 * Popisy hodnôt (STATUSES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function statuses(): array {
		return self::core()->statuses();
	}

	/**
	 * Nájde poukážku podľa kódu.
	 *
	 * @param string $code Kód poukážky (aj neformátovaný).
	 * @return array<string,mixed>|null Riadok poukážky alebo null.
	 */
	public static function find( string $code ): ?array {
		return self::core()->find( $code );
	}

	/**
	 * Nájde poukážku podľa verejného tokenu.
	 *
	 * @param string $token Token poukážky.
	 * @return array<string,mixed>|null Riadok poukážky alebo null.
	 */
	public static function by_token( string $token ): ?array {
		return self::core()->byToken( $token );
	}

	/**
	 * Koľko pokryje poukážka z rezervácie.
	 *
	 * @param array<string,mixed> $v             Riadok poukážky.
	 * @param int                 $service_id    ID služby rezervácie.
	 * @param float               $service_price Cena služby.
	 * @param float               $remaining     Zostávajúca suma na úhradu.
	 * @return array<string,mixed>|\WP_Error Pole ['amount' => float, 'entries' => int] alebo chyba.
	 */
	public static function check_for_booking( array $v, int $service_id, float $service_price, float $remaining ) {
		return Bridge\Errors::call( fn() => self::core()->checkForBooking( $v, $service_id, $service_price, $remaining ) );
	}

	/**
	 * Zaznamená čerpanie poukážky a upraví zostatok a vstupy.
	 *
	 * @param int      $voucher_id ID poukážky.
	 * @param int|null $booking_id ID rezervácie alebo null.
	 * @param float    $amount     Čerpaná suma.
	 * @param int      $entries    Počet čerpaných vstupov.
	 * @param string   $note       Poznámka.
	 */
	public static function redeem( int $voucher_id, ?int $booking_id, float $amount, int $entries, string $note = '' ): void {
		self::core()->redeem( $voucher_id, $booking_id, $amount, $entries, $note );
	}

	/**
	 * Vráti čerpanie pri zrušení rezervácie.
	 *
	 * @param int $booking_id ID rezervácie.
	 */
	public static function refund_booking( int $booking_id ): void {
		self::core()->refundBooking( $booking_id );
	}

	/**
	 * Objednávka poukážky zákazníkom (stav nezaplatená).
	 *
	 * @param array<string,mixed> $d Údaje: type_id, buyer_name, buyer_email, buyer_phone, recipient, message, coupon.
	 * @return array<string,mixed>|\WP_Error Riadok poukážky alebo chyba.
	 */
	public static function order( array $d ) {
		return Bridge\Errors::call( fn() => self::core()->order( $d ) );
	}

	/**
	 * Vytvorí poukážku podľa typu poukážky a doplnkových údajov.
	 *
	 * @param array<string,mixed> $type  Riadok typu poukážky.
	 * @param array<string,mixed> $extra Údaje, ktoré prepíšu predvolené hodnoty.
	 * @return array<string,mixed> Riadok vytvorenej poukážky.
	 */
	public static function create_from_type( array $type, array $extra ): array {
		return self::core()->createFromType( $type, $extra );
	}

	/**
	 * Aktivuje poukážku (nastaví platnosť) a voliteľne ju odošle e-mailom.
	 *
	 * @param int  $id   ID poukážky.
	 * @param bool $send Či odoslať e-mail kupujúcemu.
	 * @return array<string,mixed>|null Aktuálny riadok poukážky.
	 */
	public static function activate( int $id, bool $send = true ): ?array {
		return self::core()->activate( $id, $send );
	}

	/**
	 * Načíta poukážku podľa ID.
	 *
	 * @param int $id ID poukážky.
	 * @return array<string,mixed>|null Riadok poukážky alebo null.
	 */
	public static function get( int $id ): ?array {
		return self::core()->get( $id );
	}

	/**
	 * Vygeneruje unikátny kód poukážky.
	 *
	 * @return string Kód v tvare PREDPONA-XXXX-XXXX.
	 */
	public static function generate_code(): string {
		return self::core()->generateCode();
	}

	/**
	 * Vráti verejnú URL poukážky.
	 *
	 * @param array<string,mixed> $v Riadok poukážky.
	 * @return string URL s tokenom poukážky.
	 */
	public static function url( array $v ): string {
		return self::core()->url( $v );
	}

	/**
	 * Vráti popis hodnoty poukážky (suma, služba alebo počet vstupov).
	 *
	 * @param array<string,mixed> $v Riadok poukážky.
	 * @return string Popis hodnoty.
	 */
	public static function value_label( array $v ): string {
		return self::core()->valueLabel( $v );
	}

	/**
	 * Vráti popis zostávajúcej hodnoty alebo počtu vstupov.
	 *
	 * @param array<string,mixed> $v Riadok poukážky.
	 * @return string Popis zostatku.
	 */
	public static function remaining_label( array $v ): string {
		return self::core()->remainingLabel( $v );
	}

	/**
	 * Zistí, či existuje aspoň jedna aktívna poukážka.
	 *
	 * @return bool True, ak existuje aktívna poukážka.
	 */
	public static function has_active(): bool {
		return self::core()->hasActive();
	}

	/**
	 * Naformátuje dátum (bez času) alebo vráti pomlčku, ak je prázdny.
	 *
	 * @param string|null $d Dátum (Y-m-d).
	 * @return string Formátovaný dátum.
	 */
	public static function date( ?string $d ): string {
		return self::core()->date( $d );
	}

	/**
	 * Zruší nezaplatené objednávky staršie ako voucher_pay_days a expiruje staré poukážky.
	 */
	public static function cron(): void {
		self::core()->cron();
	}

	/**
	 * Vypíše samostatnú stránku s poukážkou na tlač (?rzv_voucher=token).
	 *
	 * @param array<string,mixed> $v Riadok poukážky.
	 */
	public static function render_print( array $v ): void {
		$res = Bridge\Wp::kernel()->get( \Prenota\Core\Page\VoucherPage::class )->render( (string) $v['token'] );
		if ( $res ) {
			Bridge\Page::send( $res );
		}
	}

	/**
	 * Doména poukážok v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Vouchers {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Vouchers::class );
	}
}
