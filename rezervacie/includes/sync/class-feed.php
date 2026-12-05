<?php
/**
 * Odber rezervácií vo formáte .ics pre ľubovoľný kalendár (Outlook, Apple, Google, Thunderbird…).
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

use Rezervacie\Booking;
use Rezervacie\Db;
use Rezervacie\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Verejný koncový bod ?rzv_ical=<pracovník>-<token> chránený tajným tokenom.
 */
class Feed {

	/**
	 * Pripojí obsluhu odberu.
	 */
	public static function init(): void {
		add_action( 'init', array( self::class, 'serve' ), 5 );
	}

	/**
	 * Ak požiadavka obsahuje platný token odberu, vypíše kalendár a skončí.
	 */
	public static function serve(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verejný odber chránený vlastným tajným tokenom.
		$raw = isset( $_GET['rzv_ical'] ) ? sanitize_text_field( wp_unslash( $_GET['rzv_ical'] ) ) : '';
		if ( '' === $raw ) {
			return;
		}
		if ( ! preg_match( '/^(\d+)-([a-f0-9]{32})(\.ics)?$/', $raw, $m ) || ! hash_equals( Manager::feed_token( (int) $m[1] ), $m[2] ) ) {
			status_header( 404 );
			exit;
		}
		$worker_id = (int) $m[1];
		$today     = Db::dt( wp_date( 'Y-m-d' ) );
		$filter    = array(
			'from'   => $today->modify( '-30 days' )->format( 'Y-m-d' ),
			'to'     => $today->modify( '+365 days' )->format( 'Y-m-d' ),
			'status' => Manager::PUSH_STATUSES,
		);
		$name      = (string) Settings::get( 'business_name', get_bloginfo( 'name' ) );
		if ( $worker_id ) {
			$filter['worker_id'] = $worker_id;
			$worker              = Db::row( 'workers', $worker_id );
			$name               .= $worker ? ' – ' . $worker['name'] : '';
		}
		$events = array();
		foreach ( Booking::query( $filter ) as $b ) {
			$events[] = Manager::event( $b );
		}
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="rezervacie.ics"' );
		/* translators: %s: business (and, if set, staff member) name used as the calendar title. */
		$calendar_title = sprintf( __( '%s – bookings', 'rezervacie' ), $name );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar, hodnoty escapuje Ical::build() podľa RFC 5545.
		echo Ical::build( $events, $calendar_title );
		exit;
	}
}
