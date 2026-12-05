<?php
/**
 * Inštalácia pluginu – tabuľky, oprávnenia, stránky a cron.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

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
		global $wpdb;
		if ( get_option( 'rzv_migrated_v5' ) ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET applies = 'selected' WHERE all_services = 0", Db::t( 'fields' ) ) );
		if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Db::t( 'tags' ) ) ) ) {
			foreach ( array(
				array( __( 'VIP', 'rezervacie' ), '#b8860b', 0, __( 'Regular or important customer.', 'rezervacie' ) ),
				array( __( 'Forgetful', 'rezervacie' ), '#d9534f', 1, __( 'Forgets appointments - worth a reminder call.', 'rezervacie' ) ),
				array( __( 'Allergy', 'rezervacie' ), '#7b1fa2', 1, __( 'Watch for allergies / contraindications - see note.', 'rezervacie' ) ),
			) as $i => $t ) {
				$wpdb->insert(
					Db::t( 'tags' ),
					array(
						'name'     => $t[0],
						'color'    => $t[1],
						'alert'    => $t[2],
						'note'     => $t[3],
						'priority' => 10 - $i,
					)
				);
			}
		}
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, tags FROM %i WHERE tags IS NOT NULL AND tags <> ''", Db::t( 'customers' ) ), ARRAY_A ) ?: array() as $c ) {
			$names = array_filter( array_map( 'trim', preg_split( '/[,;]+/', (string) $c['tags'] ) ) );
			Tags::set_names( (int) $c['id'], $names );
		}
		update_option( 'rzv_migrated_v5', 1 );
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
	 * Vytvorí alebo aktualizuje všetky tabuľky pluginu cez dbDelta.
	 */
	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		// Tabuľky sú v jadre (Prenota\Core\Storage\Schema), aby ich mali aj Grav a app.
		$sql = \Prenota\Core\Storage\Schema::mysql( $wpdb->prefix . 'rzv_', $wpdb->get_charset_collate() );

		foreach ( $sql as $q ) {
			dbDelta( $q );
		}
	}
}
