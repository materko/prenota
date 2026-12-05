<?php
/**
 * Zľavové kódy – overenie, výpočet zľavy a evidencia použitia.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Zľavové kódy – pre rezervácie, poukážky alebo oboje.
 */
class Coupons {

	/**
	 * Popisy hodnôt (TYPES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function types(): array {
		return array(
			'percent' => __( 'Percentage', 'rezervacie' ),
			'fixed'   => __( 'Fixed amount', 'rezervacie' ),
		);
	}
	/**
	 * Popisy hodnôt (SCOPES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function scopes(): array {
		return array(
			'all'      => __( 'Bookings and vouchers', 'rezervacie' ),
			'bookings' => __( 'Bookings only', 'rezervacie' ),
			'vouchers' => __( 'Vouchers only', 'rezervacie' ),
		);
	}

	/**
	 * Nájde zľavový kód podľa (normalizovaného) kódu.
	 *
	 * @param string $code Zadaný kód.
	 * @return array<string,mixed>|null Riadok kupónu alebo null.
	 */
	public static function find( string $code ): ?array {
		global $wpdb;
		$code = self::normalize( $code );
		if ( '' === $code ) {
			return null;
		}
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE code = %s', Db::t( 'coupons' ), $code ), ARRAY_A );
		return $r ?: null;
	}

	/**
	 * Normalizuje kód: odstráni medzery a prevedie na veľké písmená.
	 *
	 * @param string $code Zadaný kód.
	 * @return string Normalizovaný kód.
	 */
	public static function normalize( string $code ): string {
		return strtoupper( preg_replace( '/\s+/', '', $code ) );
	}

	/**
	 * Overí kód a vráti výšku zľavy.
	 *
	 * @param array<string,mixed> $c          Riadok kupónu.
	 * @param string              $scope      Kde sa kód uplatňuje: bookings|vouchers.
	 * @param float               $amount     Suma, z ktorej sa zľava počíta.
	 * @param int                 $service_id ID služby (pri rezerváciách, 0 = bez kontroly).
	 * @param string              $email      E-mail zákazníka pre limit použití na zákazníka.
	 * @return float|\WP_Error Výška zľavy alebo chyba s dôvodom.
	 */
	public static function discount( array $c, string $scope, float $amount, int $service_id = 0, string $email = '' ) {
		global $wpdb;
		$today = wp_date( 'Y-m-d' );
		if ( ! $c['active'] ) {
			return new \WP_Error( 'rzv_coupon', __( 'Discount code is not valid.', 'rezervacie' ) );
		}
		if ( 'all' !== $c['scope'] && $c['scope'] !== $scope ) {
			return new \WP_Error( 'rzv_coupon', 'bookings' === $scope ? __( 'This code is valid only for buying vouchers.', 'rezervacie' ) : __( 'This code is valid only for bookings.', 'rezervacie' ) );
		}
		if ( ( $c['valid_from'] && $today < $c['valid_from'] ) || ( $c['valid_to'] && $today > $c['valid_to'] ) ) {
			return new \WP_Error( 'rzv_coupon', __( 'The discount code has expired.', 'rezervacie' ) );
		}
		if ( null !== $c['max_uses'] && '' !== $c['max_uses'] && (int) $c['uses'] >= (int) $c['max_uses'] ) {
			return new \WP_Error( 'rzv_coupon', __( 'The discount code has already been used up.', 'rezervacie' ) );
		}
		if ( (float) $c['min_amount'] > 0 && $amount < (float) $c['min_amount'] ) {
			/* translators: %s: minimum amount. */
			return new \WP_Error( 'rzv_coupon', sprintf( __( 'The discount code is valid from an amount of %s.', 'rezervacie' ), Settings::money( $c['min_amount'] ) ) );
		}
		if ( 'bookings' === $scope && $service_id ) {
			$services = Db::pivot( 'coupon_service', 'coupon_id', (int) $c['id'], 'service_id' );
			if ( $services && ! in_array( $service_id, $services, true ) ) {
				return new \WP_Error( 'rzv_coupon', __( 'The discount code is not valid for the selected service.', 'rezervacie' ) );
			}
		}
		if ( null !== $c['per_customer'] && '' !== $c['per_customer'] && (int) $c['per_customer'] > 0 && $email ) {
			$used  = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i b JOIN %i c ON c.id = b.customer_id
                 WHERE b.coupon_code = %s AND c.email = %s AND b.status <> 'cancelled'",
					Db::t( 'bookings' ),
					Db::t( 'customers' ),
					$c['code'],
					$email
				)
			);
			$used += (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE coupon_code = %s AND buyer_email = %s AND status <> 'cancelled'",
					Db::t( 'vouchers' ),
					$c['code'],
					$email
				)
			);
			if ( $used >= (int) $c['per_customer'] ) {
				return new \WP_Error( 'rzv_coupon', __( 'You have already used this discount code.', 'rezervacie' ) );
			}
		}
		$d = 'percent' === $c['type'] ? $amount * (float) $c['value'] / 100 : (float) $c['value'];
		return round( min( $amount, max( 0, $d ) ), 2 );
	}

	/**
	 * Zvýši (alebo zníži) počítadlo použití kódu, nikdy pod nulu.
	 *
	 * @param string $code  Kód kupónu.
	 * @param int    $delta Zmena počtu použití (záporná pri vrátení).
	 * @return void
	 */
	public static function count_use( string $code, int $delta = 1 ): void {
		global $wpdb;
		if ( '' === $code ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET uses = GREATEST(0, uses + %d) WHERE code = %s', Db::t( 'coupons' ), $delta, $code ) );
	}

	/**
	 * Textový popis zľavy kupónu (percentá alebo suma).
	 *
	 * @param array<string,mixed> $c Riadok kupónu.
	 * @return string Popis, napr. "10 %" alebo "5,00 €".
	 */
	public static function label( array $c ): string {
		return 'percent' === $c['type'] ? rtrim( rtrim( number_format( (float) $c['value'], 2, ',', '' ), '0' ), ',' ) . ' %' : Settings::money( $c['value'] );
	}
}
