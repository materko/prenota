<?php
/**
 * Platby rezervácií a poukážok – fasáda nad Prenota\Core\Domain\Payments.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Evidencia platieb a pokyny na úhradu.
 */
class Payments {

	/**
	 * Popisy hodnôt (METHODS) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function methods(): array {
		return self::core()->methods();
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
	 * Vytvorí platbu a ak je rovno zaplatená, spracuje následky.
	 *
	 * @param array<string,mixed> $d Údaje platby (booking_id, voucher_id, method, amount, status, reference, provider_ref, note).
	 * @return int ID vytvorenej platby.
	 */
	public static function create( array $d ): int {
		return self::core()->create( $d );
	}

	/**
	 * Variabilný symbol: rezervácia = ID, poukážka = 9 000 000 + ID.
	 *
	 * @param array<string,mixed> $row Riadok platby.
	 * @return string Variabilný symbol.
	 */
	public static function vs_for( array $row ): string {
		return self::core()->vsFor( $row );
	}

	/**
	 * Načíta platbu podľa ID.
	 *
	 * @param int $id ID platby.
	 * @return array<string,mixed>|null Riadok platby alebo null.
	 */
	public static function get( int $id ): ?array {
		return self::core()->get( $id );
	}

	/**
	 * Vráti platby rezervácie od najstaršej.
	 *
	 * @param int $booking_id ID rezervácie.
	 * @return array<int,array<string,mixed>> Zoznam platieb.
	 */
	public static function for_booking( int $booking_id ): array {
		return self::core()->forBooking( $booking_id );
	}

	/**
	 * Vráti platby poukážky od najstaršej.
	 *
	 * @param int $voucher_id ID poukážky.
	 * @return array<int,array<string,mixed>> Zoznam platieb.
	 */
	public static function for_voucher( int $voucher_id ): array {
		return self::core()->forVoucher( $voucher_id );
	}

	/**
	 * Označí platbu ako zaplatenú (webhook, návrat zo Stripe alebo ručne v admine).
	 *
	 * @param int    $id           ID platby.
	 * @param string $method       Spôsob úhrady (voliteľné).
	 * @param string $provider_ref Referencia poskytovateľa (voliteľné).
	 * @return array<string,mixed>|null Aktuálny riadok platby.
	 */
	public static function mark_paid( int $id, string $method = '', string $provider_ref = '' ): ?array {
		return self::core()->markPaid( $id, $method, $provider_ref );
	}

	/**
	 * Platobné údaje pre nezaplatenú poukážku.
	 *
	 * @param int $voucher_id ID poukážky.
	 * @return array<string,mixed>|null Pokyny na úhradu alebo null.
	 */
	public static function pending_for_voucher( int $voucher_id ): ?array {
		return self::core()->pendingForVoucher( $voucher_id );
	}

	/**
	 * Údaje na zaplatenie: QR (PAY by square), IBAN, VS, odkaz na online platbu.
	 *
	 * @param array<string,mixed> $p        Riadok platby.
	 * @param string              $note     Poznámka pre príjemcu.
	 * @param string|null         $due_date Dátum splatnosti (Y-m-d) alebo null.
	 * @return array<string,mixed> Pokyny na úhradu.
	 */
	public static function instructions( array $p, string $note, ?string $due_date ): array {
		return self::core()->instructions( $p, $note, $due_date );
	}

	/**
	 * Údaje na zaplatenie zostatku rezervácie (vytvorí čakajúcu platbu, ak treba).
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return array<string,mixed>|null Pokyny na úhradu alebo null, ak nie je čo platiť.
	 */
	public static function for_booking_due( array $b ): ?array {
		return self::core()->forBookingDue( $b );
	}

	/**
	 * Podpíše ID platby (HMAC) pre odkazy na platbu a QR kód.
	 *
	 * @param int $id ID platby.
	 * @return string Skrátený podpis.
	 */
	public static function sign( int $id ): string {
		return self::core()->sign( $id );
	}

	/**
	 * Uloží referenciu platby u poskytovateľa (napr. ID Stripe Checkout Session).
	 *
	 * @param int    $id           ID platby.
	 * @param string $provider_ref Referencia poskytovateľa.
	 * @return void
	 */
	public static function set_provider_ref( int $id, string $provider_ref ): void {
		self::core()->setProviderRef( $id, $provider_ref );
	}

	/**
	 * Zruší čakajúce platby rezervácie (nahradené inou platbou).
	 *
	 * @param int $booking_id ID rezervácie.
	 * @return void
	 */
	public static function cancel_pending_for_booking( int $booking_id ): void {
		self::core()->cancelPendingForBooking( $booking_id );
	}

	/**
	 * Zruší čakajúce platby poukážky.
	 *
	 * @param int $voucher_id ID poukážky.
	 * @return void
	 */
	public static function cancel_pending_for_voucher( int $voucher_id ): void {
		self::core()->cancelPendingForVoucher( $voucher_id );
	}

	/** Uvoľní termíny nezaplatené v časovom limite. */
	public static function cron(): void {
		self::core()->cron();
	}

	/**
	 * Text pre e-mail: {platba}.
	 *
	 * @param array<string,mixed>|null $ins Pokyny na úhradu.
	 * @return string Text s platobnými údajmi.
	 */
	public static function email_text( ?array $ins ): string {
		return self::core()->emailText( $ins );
	}

	/**
	 * Doména platieb v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Payments {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Payments::class );
	}
}
