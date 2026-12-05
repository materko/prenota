<?php
/**
 * Platby rezervácií a poukážok (evidencia, QR, online platba).
 *
 * @package Rezervacie
 */

namespace Rezervacie;

use Prenota\Core\Storage\Repository\PaymentRepository;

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
		return array(
			'pending'  => _x( 'Unpaid', 'payment method', 'rezervacie' ),
			'stripe'   => __( 'Online by card', 'rezervacie' ),
			'transfer' => __( 'Bank transfer / QR', 'rezervacie' ),
			'cash'     => __( 'Cash', 'rezervacie' ),
			'card'     => __( 'Card on site', 'rezervacie' ),
			'voucher'  => __( 'Voucher', 'rezervacie' ),
			'other'    => __( 'Other', 'rezervacie' ),
		);
	}
	/**
	 * Popisy hodnôt (STATUSES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function statuses(): array {
		return array(
			'pending'   => _x( 'Pending', 'payment status', 'rezervacie' ),
			'paid'      => __( 'Paid', 'rezervacie' ),
			'cancelled' => _x( 'Cancelled', 'payment status', 'rezervacie' ),
			'refunded'  => __( 'Refunded', 'rezervacie' ),
		);
	}

	/**
	 * Vytvorí platbu a ak je rovno zaplatená, spracuje následky.
	 *
	 * @param array<string,mixed> $d Údaje platby (booking_id, voucher_id, method, amount, status, reference, provider_ref, note).
	 * @return int ID vytvorenej platby.
	 */
	public static function create( array $d ): int {
		$row = array(
			'booking_id'   => ! empty( $d['booking_id'] ) ? (int) $d['booking_id'] : null,
			'voucher_id'   => ! empty( $d['voucher_id'] ) ? (int) $d['voucher_id'] : null,
			'method'       => isset( self::methods()[ $d['method'] ?? '' ] ) ? $d['method'] : 'other',
			'amount'       => round( (float) ( $d['amount'] ?? 0 ), 2 ),
			'status'       => $d['status'] ?? 'pending',
			'reference'    => $d['reference'] ?? null,
			'provider_ref' => $d['provider_ref'] ?? null,
			'note'         => isset( $d['note'] ) ? sanitize_text_field( $d['note'] ) : null,
			'created_at'   => Db::now(),
			'paid_at'      => ( $d['status'] ?? '' ) === 'paid' ? Db::now() : null,
		);
		$id  = self::repo()->insert( $row );
		if ( ! $row['reference'] ) {
			self::repo()->update( $id, array( 'reference' => self::vs_for( $row ) ) );
		}
		if ( 'paid' === $row['status'] ) {
			self::after_paid( self::get( $id ) );
		}
		return $id;
	}

	/**
	 * Variabilný symbol: rezervácia = ID, poukážka = 9 000 000 + ID.
	 *
	 * @param array<string,mixed> $row Riadok platby.
	 * @return string Variabilný symbol.
	 */
	public static function vs_for( array $row ): string {
		return ! empty( $row['voucher_id'] ) ? (string) ( 9000000 + (int) $row['voucher_id'] ) : (string) (int) $row['booking_id'];
	}

	/**
	 * Načíta platbu podľa ID.
	 *
	 * @param int $id ID platby.
	 * @return array<string,mixed>|null Riadok platby alebo null.
	 */
	public static function get( int $id ): ?array {
		return Db::row( 'payments', $id );
	}

	/**
	 * Vráti platby rezervácie od najstaršej.
	 *
	 * @param int $booking_id ID rezervácie.
	 * @return array<int,array<string,mixed>> Zoznam platieb.
	 */
	public static function for_booking( int $booking_id ): array {
		return Db::all( 'payments', 'booking_id = ' . (int) $booking_id, 'id ASC' );
	}

	/**
	 * Vráti platby poukážky od najstaršej.
	 *
	 * @param int $voucher_id ID poukážky.
	 * @return array<int,array<string,mixed>> Zoznam platieb.
	 */
	public static function for_voucher( int $voucher_id ): array {
		return Db::all( 'payments', 'voucher_id = ' . (int) $voucher_id, 'id ASC' );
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
		$p = self::get( $id );
		if ( ! $p || 'paid' === $p['status'] ) {
			return $p;
		}
		$upd = array(
			'status'  => 'paid',
			'paid_at' => Db::now(),
		);
		if ( $method && isset( self::methods()[ $method ] ) ) {
			$upd['method'] = $method;
		}
		if ( $provider_ref ) {
			$upd['provider_ref'] = $provider_ref;
		}
		// Atomicky – webhook a návrat zo Stripe môžu prísť naraz.
		if ( ! self::repo()->markPaidIfPending( $id, $upd['paid_at'] ) ) {
			return self::get( $id );
		}
		self::repo()->update( $id, $upd );
		$p = self::get( $id );
		self::after_paid( $p );
		return $p;
	}

	/**
	 * Po zaplatení prepočíta uhradenú sumu rezervácie, potvrdí ju a aktivuje poukážku.
	 *
	 * @param array<string,mixed> $p Riadok zaplatenej platby.
	 */
	private static function after_paid( array $p ): void {
		if ( $p['booking_id'] ) {
			$bid = (int) $p['booking_id'];
			$sum = self::repo()->sumPaidForBooking( $bid );
			self::repo()->updateBookingPaid( $bid, $sum, Db::now() );
			$b = Booking::get( $bid );
			if ( $b && 'awaiting_payment' === $b['status'] ) {
				$svc    = Db::row( 'services', (int) $b['service_id'] );
				$status = ! empty( $svc['auto_confirm'] ) ? 'confirmed' : 'pending';
				self::repo()->updateBookingStatus( $bid, $status );
				$b = Booking::get( $bid );
				Mailer::booking( $b, $status );
				Mailer::admin_new( $b );
			}
			do_action( 'rezervacie_booking_paid', $b, $p );
		}
		if ( $p['voucher_id'] ) {
			$v = Vouchers::get( (int) $p['voucher_id'] );
			if ( $v && 'unpaid' === $v['status'] ) {
				Vouchers::activate( (int) $v['id'] );
			}
		}
	}

	/**
	 * Platobné údaje pre nezaplatenú poukážku.
	 *
	 * @param int $voucher_id ID poukážky.
	 * @return array<string,mixed>|null Pokyny na úhradu alebo null.
	 */
	public static function pending_for_voucher( int $voucher_id ): ?array {
		foreach ( self::for_voucher( $voucher_id ) as $p ) {
			if ( 'pending' === $p['status'] ) {
				$v = Vouchers::get( $voucher_id );
				/* translators: %s: voucher code. Bank payment note - keep short and ASCII-safe. */
				return self::instructions( $p, sprintf( _x( 'Voucher %s', 'payment note', 'rezervacie' ), $v['code'] ?? '' ), null );
			}
		}
		return null;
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
		$out = array(
			'amount'     => (float) $p['amount'],
			'vs'         => $p['reference'],
			'payment_id' => (int) $p['id'],
		);
		if ( Settings::get( 'qr_enabled' ) && Settings::get( 'iban' ) ) {
			$out['iban']        = trim( chunk_split( strtoupper( preg_replace( '/\s+/', '', Settings::get( 'iban' ) ) ), 4, ' ' ) );
			$out['beneficiary'] = Settings::get( 'beneficiary' );
			$out['qr']          = PayBySquare::encode(
				array(
					'iban'   => Settings::get( 'iban' ),
					'bic'    => Settings::get( 'bic' ),
					'amount' => (float) $p['amount'],
					'vs'     => $p['reference'],
					'note'   => $note,
					'name'   => Settings::get( 'beneficiary' ) ?: Settings::get( 'business_name' ),
					'due'    => $due_date,
				)
			);
		}
		if ( Settings::get( 'online_enabled' ) && Stripe::configured() ) {
			$out['online_url'] = rest_url( Rest::NS . '/pay/' . $p['id'] . '?k=' . self::sign( (int) $p['id'] ) );
		}
		return $out;
	}

	/**
	 * Údaje na zaplatenie zostatku rezervácie (vytvorí čakajúcu platbu, ak treba).
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return array<string,mixed>|null Pokyny na úhradu alebo null, ak nie je čo platiť.
	 */
	public static function for_booking_due( array $b ): ?array {
		$due = Pricing::due( $b );
		if ( $due <= 0 || in_array( $b['status'], array( 'cancelled', 'no_show' ), true ) ) {
			return null;
		}
		$pending = null;
		foreach ( self::for_booking( (int) $b['id'] ) as $p ) {
			if ( 'pending' === $p['status'] ) {
				$pending = $p;
			}
		}
		$amount = 'awaiting_payment' === $b['status'] && (float) $b['pay_online'] > 0 ? (float) $b['pay_online'] : $due;
		if ( ! $pending ) {
			$pending = self::get(
				self::create(
					array(
						'booking_id' => (int) $b['id'],
						'method'     => 'pending',
						'amount'     => $amount,
					)
				)
			);
		} elseif ( abs( (float) $pending['amount'] - $amount ) > 0.001 ) {
			self::repo()->update( (int) $pending['id'], array( 'amount' => $amount ) );
			$pending['amount'] = $amount;
		}
		$qr_days  = (int) Settings::get( 'qr_due_days', 0 );
		$due_date = $qr_days > 0 ? wp_date( 'Y-m-d', time() + $qr_days * DAY_IN_SECONDS ) : substr( $b['start_at'], 0, 10 );
		/* translators: %1$d: booking ID, %2$s: service name. Bank payment note - keep short and ASCII-safe. */
		return self::instructions( $pending, sprintf( _x( 'Booking %1$d %2$s', 'payment note', 'rezervacie' ), $b['id'], $b['service_name'] ), $due_date );
	}

	/**
	 * Podpíše ID platby (HMAC) pre odkazy na platbu a QR kód.
	 *
	 * @param int $id ID platby.
	 * @return string Skrátený podpis.
	 */
	public static function sign( int $id ): string {
		return substr( hash_hmac( 'sha256', 'rzv-pay-' . $id, wp_salt( 'auth' ) ), 0, 20 );
	}

	/**
	 * Uloží referenciu platby u poskytovateľa (napr. ID Stripe Checkout Session).
	 *
	 * @param int    $id           ID platby.
	 * @param string $provider_ref Referencia poskytovateľa.
	 * @return void
	 */
	public static function set_provider_ref( int $id, string $provider_ref ): void {
		self::repo()->update( $id, array( 'provider_ref' => $provider_ref ) );
	}

	/**
	 * Zruší čakajúce platby rezervácie (nahradené inou platbou).
	 *
	 * @param int $booking_id ID rezervácie.
	 * @return void
	 */
	public static function cancel_pending_for_booking( int $booking_id ): void {
		self::repo()->cancelPendingForBooking( $booking_id );
	}

	/**
	 * Zruší čakajúce platby poukážky.
	 *
	 * @param int $voucher_id ID poukážky.
	 * @return void
	 */
	public static function cancel_pending_for_voucher( int $voucher_id ): void {
		self::repo()->cancelPendingForVoucher( $voucher_id );
	}

	/** Uvoľní termíny nezaplatené v časovom limite. */
	public static function cron(): void {
		foreach ( self::repo()->expiredAwaitingBookingIds( Db::now() ) as $id ) {
			Booking::set_status( $id, 'cancelled', false );
			self::repo()->cancelPendingForBooking( $id );
		}
	}

	/**
	 * Text pre e-mail: {platba}.
	 *
	 * @param array<string,mixed>|null $ins Pokyny na úhradu.
	 * @return string Text s platobnými údajmi.
	 */
	public static function email_text( ?array $ins ): string {
		if ( ! $ins ) {
			return '';
		}
		$lines = array();
		if ( ! empty( $ins['iban'] ) ) {
			$qr_link = ! empty( $ins['payment_id'] ) ? rest_url( Rest::NS . '/qr/' . $ins['payment_id'] . '?k=' . self::sign( (int) $ins['payment_id'] ) ) : '';
			$lines[] = strtr(
				Settings::get( 'tpl_payment_text' ),
				array(
					'{iban}'     => $ins['iban'],
					'{suma}'     => Settings::money( $ins['amount'] ),
					'{vs}'       => $ins['vs'],
					'{qr_odkaz}' => $qr_link,
					'{prijemca}' => $ins['beneficiary'] ?? '',
				)
			);
		}
		if ( ! empty( $ins['online_url'] ) ) {
			/* translators: %s: payment link URL. */
			$lines[] = sprintf( __( 'Pay by card online: %s', 'rezervacie' ), $ins['online_url'] );
		}
		return implode( "\n\n", $lines );
	}

	/**
	 * Repozitár platieb.
	 */
	private static function repo(): PaymentRepository {
		return Bridge\Wp::repo( PaymentRepository::class );
	}
}
