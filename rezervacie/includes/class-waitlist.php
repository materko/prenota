<?php
/**
 * Čakacia listina (náhradníci).
 *
 * @package Rezervacie
 */

namespace Rezervacie;

use Prenota\Core\Storage\Repository\WaitlistRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Čakacia listina (náhradníci) – zákazník sa prihlási na deň, pri uvoľnení termínu dostane e-mail.
 */
class Waitlist {

	/**
	 * Pridá zákazníka na čakaciu listinu a upozorní administrátora.
	 *
	 * @param array<string,mixed> $d Údaje: service_id, date, time_from, time_to, worker_id a údaje zákazníka.
	 * @return int|\WP_Error ID záznamu alebo chyba.
	 */
	public static function add( array $d ) {
		if ( ! Settings::get( 'waitlist' ) ) {
			return new \WP_Error( 'rzv_off', __( 'The waitlist is not enabled.', 'rezervacie' ) );
		}
		$service_id = (int) ( $d['service_id'] ?? 0 );
		$date       = (string) ( $d['date'] ?? '' );
		$svc        = Db::row( 'services', $service_id );
		if ( ! $svc || ! $svc['active'] || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || $date < wp_date( 'Y-m-d' ) ) {
			return new \WP_Error( 'rzv_input', __( 'Invalid service or date.', 'rezervacie' ) );
		}
		$c = Customers::validate( $d, false );
		if ( is_wp_error( $c ) ) {
			return $c;
		}
		$cid = Customers::upsert( $c );
		$tf  = preg_match( '/^\d{2}:\d{2}$/', $d['time_from'] ?? '' ) ? $d['time_from'] . ':00' : null;
		$tt  = preg_match( '/^\d{2}:\d{2}$/', $d['time_to'] ?? '' ) ? $d['time_to'] . ':00' : null;
		$id  = self::repo()->insert(
			array(
				'customer_id' => $cid,
				'service_id'  => $service_id,
				'worker_id'   => ! empty( $d['worker_id'] ) ? (int) $d['worker_id'] : null,
				'date'        => $date,
				'time_from'   => $tf,
				'time_to'     => $tt,
				'status'      => 'waiting',
				'created_at'  => Db::now(),
			)
		);
		/* translators: %1$s: service name, %2$s: date. */
		Mailer::admin_text( sprintf( __( 'New waitlist entry - %1$s %2$s', 'rezervacie' ), $svc['name'], $date ), trim( $c['first_name'] . ' ' . $c['last_name'] ) . "\n" . $c['email'] . ' ' . $c['phone'] );
		return $id;
	}

	/**
	 * Volá sa po zrušení / presune rezervácie: upozorní čakateľov, ak sa im uvoľnil vyhovujúci čas.
	 *
	 * @param array<string,mixed> $old_booking Pôvodná rezervácia, ktorej termín sa uvoľnil.
	 * @return void
	 */
	public static function on_slot_freed( array $old_booking ): void {
		if ( ! Settings::get( 'waitlist' ) || ! Settings::get( 'waitlist_auto' ) ) {
			return;
		}
		$date = substr( $old_booking['start_at'], 0, 10 );
		if ( $date < wp_date( 'Y-m-d' ) ) {
			return;
		}
		$rows = self::repo()->waitingOn( $date );
		foreach ( $rows as $w ) {
			$slots = Slots::make( (int) $w['service_id'], array(), (int) $w['worker_id'] );
			if ( ! $slots ) {
				continue;
			}
			$slots->load( $date, $date );
			$times = array_keys( $slots->day( $date ) );
			if ( $w['time_from'] || $w['time_to'] ) {
				$from  = substr( $w['time_from'] ?: '00:00', 0, 5 );
				$to    = substr( $w['time_to'] ?: '23:59', 0, 5 );
				$times = array_filter( $times, fn( $t ) => $t >= $from && $t <= $to );
			}
			if ( ! $times ) {
				continue;
			}
			$c   = Db::row( 'customers', (int) $w['customer_id'] );
			$svc = Db::row( 'services', (int) $w['service_id'] );
			if ( $c && $svc ) {
				Mailer::waitlist( $c, $svc, $date, array_values( $times ) );
				self::repo()->markNotified( (int) $w['id'], Db::now() );
			}
		}
	}

	/**
	 * Označí čakajúce záznamy s minulým dátumom ako vypršané.
	 *
	 * @return void
	 */
	public static function cleanup(): void {
		self::repo()->expireBefore( wp_date( 'Y-m-d' ) );
	}

	/**
	 * Repozitár čakacej listiny.
	 */
	private static function repo(): WaitlistRepository {
		return Bridge\Wp::repo( WaitlistRepository::class );
	}
}
