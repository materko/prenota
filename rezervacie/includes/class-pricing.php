<?php
/**
 * Výpočet ceny rezervácie – zľavy, vernosť, poukážky a online platba.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Výpočet ceny rezervácie: služba + doplnky − zľavový kód − poukážka, a koľko treba zaplatiť online.
 */
class Pricing {

	/**
	 * Vypočíta cenovú ponuku rezervácie vrátane zliav, poukážky a sumy na online úhradu.
	 *
	 * @param int               $service_id ID služby.
	 * @param int[]             $addon_ids  ID vybraných doplnkov.
	 * @param array<int,string> $codes      Zadané kódy (zľavový kód a/alebo poukážka).
	 * @param string            $email      E-mail zákazníka (pre limity kupónu a vernostnú zľavu).
	 * @param bool              $admin      Admin režim bez online platby.
	 * @return array<string,mixed>|\WP_Error Ponuka (base, discount, total, pay_online, applied, …) alebo chyba.
	 */
	public static function quote( int $service_id, array $addon_ids, array $codes, string $email = '', bool $admin = false ) {
		$svc = Db::row( 'services', $service_id );
		if ( ! $svc ) {
			return new \WP_Error( 'rzv_input', __( 'Invalid service.', 'rezervacie' ) );
		}
		$addons        = Booking::addon_rows( $service_id, array_map( 'intval', $addon_ids ) );
		$service_price = (float) $svc['price'];
		$base          = round( $service_price + array_sum( array_column( $addons, 'price' ) ), 2 );

		$q = array(
			'base'            => $base,
			'discount'        => 0.0,
			'coupon'          => null,
			'voucher'         => null,
			'voucher_amount'  => 0.0,
			'voucher_entries' => 0,
			'total'           => $base,
			'pay_online'      => 0.0,
			'loyalty_level'   => null,
			'online_required' => false,
			'applied'         => array(),
		);

		$codes = array_values( array_unique( array_filter( array_map( fn( $c ) => Coupons::normalize( (string) $c ), $codes ) ) ) );
		foreach ( $codes as $code ) {
			$c = Coupons::find( $code );
			if ( $c ) {
				if ( $q['coupon'] ) {
					return new \WP_Error( 'rzv_coupon', __( 'Only one discount code can be used.', 'rezervacie' ) );
				}
				$d = Coupons::discount( $c, 'bookings', $base, $service_id, $email );
				if ( is_wp_error( $d ) ) {
					return $d;
				}
				$q['coupon']    = $c['code'];
				$q['discount']  = $d;
				$q['applied'][] = array(
					'code'   => $c['code'],
					'kind'   => 'coupon',
					/* translators: %s: coupon label, e.g. "10 %". */
					'label'  => sprintf( __( 'Discount %s', 'rezervacie' ), Coupons::label( $c ) ),
					'amount' => $d,
				);
				continue;
			}
			$v = Vouchers::find( $code );
			if ( $v ) {
				if ( $q['voucher'] ) {
					return new \WP_Error( 'rzv_voucher', __( 'Only one voucher can be used.', 'rezervacie' ) );
				}
				$q['voucher'] = $v;
				continue;
			}
			/* translators: %s: code entered by the customer. */
			return new \WP_Error( 'rzv_code', sprintf( __( 'Code %s does not exist.', 'rezervacie' ), $code ) );
		}

		// Vernostná zľava (bez kódu, alebo spolu s kódom ak je to povolené).
		if ( $email && ( ! $q['coupon'] || Settings::get( 'loyalty_combine' ) ) ) {
			$l = Loyalty::for_email( $email );
			if ( $l && $l['discount'] > 0 ) {
				$ld = round( ( $base - $q['discount'] ) * $l['discount'] / 100, 2 );
				if ( $ld > 0 ) {
					$q['discount']      = round( $q['discount'] + $ld, 2 );
					$q['loyalty_level'] = $l['name'];
					$q['applied'][]     = array(
						'code'   => '',
						'kind'   => 'loyalty',
						/* translators: %1$s: loyalty level name, %2$s: discount percentage. */
						'label'  => sprintf( __( 'Loyalty discount %1$s %2$s %%', 'rezervacie' ), $l['name'], Loyalty::num( $l['discount'] ) ),
						'amount' => $ld,
					);
				}
			}
		}

		if ( $q['voucher'] ) {
			$v = $q['voucher'];
			$r = Vouchers::check_for_booking( $v, $service_id, $service_price, $base - $q['discount'] );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$q['voucher_amount']  = $r['amount'];
			$q['voucher_entries'] = $r['entries'];
			$q['applied'][]       = array(
				'code'   => $v['code'],
				'kind'   => 'voucher',
				/* translators: %s: voucher name. */
				'label'  => sprintf( __( 'Voucher %s', 'rezervacie' ), $v['name'] ),
				'amount' => $r['amount'],
			);
			$q['voucher']         = array(
				'id'   => (int) $v['id'],
				'code' => $v['code'],
			);
		}

		$q['total'] = round( max( 0, $base - $q['discount'] - $q['voucher_amount'] ), 2 );

		// Online platba.
		if ( ! $admin && Settings::get( 'online_enabled' ) && Stripe::configured() && $q['total'] > 0 ) {
			$mode    = Settings::get( 'payment_mode', 'deposit' );
			$deposit = (float) $svc['deposit'];
			if ( 'full' === $mode ) {
				$q['pay_online']      = $q['total'];
				$q['online_required'] = true;
			} elseif ( $deposit > 0 ) {
				$q['pay_online']      = round( min( $deposit, $q['total'] ), 2 );
				$q['online_required'] = true;
			} elseif ( 'optional' === $mode ) {
				$q['pay_online'] = $q['total'];
			}
		}
		return $q;
	}

	/**
	 * Po uložení rezervácie: započítať kód a čerpanie poukážky.
	 *
	 * @param array<string,mixed> $b Uložená rezervácia (potrebné `id`).
	 * @param array<string,mixed> $q Ponuka z quote().
	 * @return void
	 */
	public static function commit( array $b, array $q ): void {
		if ( ! empty( $q['coupon'] ) ) {
			Coupons::count_use( $q['coupon'] );
		}
		if ( ! empty( $q['voucher'] ) && ( $q['voucher_amount'] > 0 || $q['voucher_entries'] > 0 ) ) {
			/* translators: %d: booking ID. */
			Vouchers::redeem( (int) $q['voucher']['id'], (int) $b['id'], (float) $q['voucher_amount'], (int) $q['voucher_entries'], sprintf( __( 'Booking #%d', 'rezervacie' ), $b['id'] ) );
		}
	}

	/**
	 * Pri zrušení rezervácie: vrátiť kód a poukážku.
	 *
	 * @param array<string,mixed> $b Rezervácia, ktorá sa ruší.
	 * @return void
	 */
	public static function release( array $b ): void {
		if ( ! empty( $b['coupon_code'] ) ) {
			Coupons::count_use( $b['coupon_code'], -1 );
		}
		if ( ! empty( $b['voucher_id'] ) ) {
			Vouchers::refund_booking( (int) $b['id'] );
		}
	}

	/**
	 * Koľko ešte zostáva zaplatiť.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return float Nedoplatok (nikdy záporný).
	 */
	public static function due( array $b ): float {
		return round( max( 0, (float) $b['price'] - (float) $b['discount'] - (float) $b['voucher_amount'] - (float) $b['paid'] ), 2 );
	}

	/**
	 * Celková cena rezervácie po zľavách a poukážke.
	 *
	 * @param array<string,mixed> $b Riadok rezervácie.
	 * @return float Celková suma na úhradu.
	 */
	public static function total( array $b ): float {
		return round( max( 0, (float) $b['price'] - (float) $b['discount'] - (float) $b['voucher_amount'] ), 2 );
	}
}
