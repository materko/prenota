<?php
/**
 * Inštalácia pluginu – tabuľky, oprávnenia, stránky a cron.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

use Prenota\Core\Storage\Migrator;

defined( 'ABSPATH' ) || exit;

/**
 * Aktivácia, deaktivácia a upgrade databázy pluginu.
 */
class Install {

	/**
	 * Aktivácia pluginu: vytvorí tabuľky, oprávnenia, predvolené nastavenia, stránky a naplánuje cron.
	 */
	public static function activate(): void {
		self::create_tables();
		self::add_caps();
		Settings::ensure_defaults();
		self::create_booking_page();
		self::create_voucher_page();
		self::migrate_v5();
		if ( ! wp_next_scheduled( 'rzv_cron' ) ) {
			wp_schedule_event( time() + 60, 'rzv_quarter', 'rzv_cron' );
		}
		update_option( 'rzv_db_version', REZERVACIE_DB_VERSION );
	}

	/**
	 * Deaktivácia pluginu: zruší naplánovaný cron.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'rzv_cron' );
	}

	/**
	 * Ak je uložená verzia DB staršia než aktuálna, dorobí tabuľky, oprávnenia a chýbajúce stránky.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( 'rzv_db_version' ) < REZERVACIE_DB_VERSION ) {
			self::create_tables();
			self::add_caps();
			Settings::ensure_defaults();
			$from = (int) get_option( 'rzv_db_version' );
			if ( $from < 2 ) {
				self::create_voucher_page();
			}
			if ( $from < 5 ) {
				self::migrate_v5();
			}
			// DB v7: preklady. Nezmenené slovenské texty v nastaveniach sa odstránia a prekladajú.
			// ensure_defaults() vyššie to už urobilo; stĺpce locale pridal create_tables().
			// DB v8: rezerva pred a po blokovanom čase (blocked.buffer_before, buffer_after), pridal create_tables().
			update_option( 'rzv_db_version', REZERVACIE_DB_VERSION );
		}
	}

	/**
	 * Pridá oprávnenie rzv_manage administrátorom a editorom a vytvorí rolu pracovníka.
	 */
	public static function add_caps(): void {
		foreach ( array( 'administrator', 'editor' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				$role->add_cap( 'rzv_manage' );
			}
		}
		if ( ! get_role( 'rzv_worker' ) ) {
			add_role(
				'rzv_worker',
				__( 'Staff member (bookings)', 'rezervacie' ),
				array(
					'read'       => true,
					'rzv_worker' => true,
				)
			);
		}
	}

	/**
	 * Prechod na DB v5: rozsah otázok, štítky zákazníkov z textu do tabuľky, predvolené štítky.
	 */
	public static function migrate_v5(): void {
		Bridge\Wp::kernel()->get( Migrator::class )->migrateV5();
	}

	/**
	 * Vytvorí stránku s predajom poukážok, ak ešte neexistuje, a uloží jej ID do nastavení.
	 */
	private static function create_voucher_page(): void {
		$id = (int) Settings::get( 'voucher_page' );
		if ( $id && get_post( $id ) ) {
			return;
		}
		$id = wp_insert_post(
			array(
				'post_title'   => __( 'Gift vouchers', 'rezervacie' ),
				'post_name'    => 'poukazky',
				// Na webe, ktorý už stránku s poukážkami má, novú nezverejňovať.
				'post_status'  => get_page_by_path( 'poukazky' ) || get_page_by_path( 'darcekove-poukazky' ) ? 'draft' : 'publish',
				'post_type'    => 'page',
				'post_content' => '<!-- wp:shortcode -->[rezervacie_poukazky]<!-- /wp:shortcode -->',
			)
		);
		if ( $id && ! is_wp_error( $id ) ) {
			Settings::set( 'voucher_page', $id );
		}
	}

	/**
	 * Vytvorí stránku s rezervačným formulárom, ak ešte neexistuje, a uloží jej ID do nastavení.
	 */
	private static function create_booking_page(): void {
		$id = (int) Settings::get( 'booking_page' );
		if ( $id && get_post( $id ) ) {
			return;
		}
		$id = wp_insert_post(
			array(
				'post_title'   => __( 'Booking', 'rezervacie' ),
				'post_name'    => 'rezervacia',
				// Ak už web stránku „rezervacia“ má (napr. so starým systémom), novú nezverejňovať.
				'post_status'  => get_page_by_path( 'rezervacia' ) ? 'draft' : 'publish',
				'post_type'    => 'page',
				'post_content' => '<!-- wp:shortcode -->[rezervacie]<!-- /wp:shortcode -->',
			)
		);
		if ( $id && ! is_wp_error( $id ) ) {
			Settings::set( 'booking_page', $id );
		}
	}

	/**
	 * Vytvorí alebo aktualizuje všetky tabuľky pluginu (Migrator v jadre, rovnaký postup ako dbDelta).
	 */
	public static function create_tables(): void {
		global $wpdb;
		$migrator = Bridge\Wp::kernel()->get( Migrator::class );
		$migrator->schema( $wpdb->get_charset_collate() );
		foreach ( $migrator->errors() as $error ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- chybu úpravy tabuľky zapíše aj dbDelta.
			error_log( 'Rezervacie: ' . $error );
		}
	}
}
