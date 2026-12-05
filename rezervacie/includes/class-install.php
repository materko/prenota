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
		$c = $wpdb->get_charset_collate();
		$p = $wpdb->prefix . 'rzv_';

		$sql = array();

		$sql[] = "CREATE TABLE {$p}categories (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            parent_id BIGINT UNSIGNED NULL,
            name VARCHAR(190) NOT NULL,
            description TEXT NULL,
            priority INT NOT NULL DEFAULT 0,
            visible TINYINT(1) NOT NULL DEFAULT 1,
            cennik_ref VARCHAR(20) NULL,
            PRIMARY KEY  (id),
            KEY cennik_ref (cennik_ref)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}services (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            category_id BIGINT UNSIGNED NULL,
            kind VARCHAR(10) NOT NULL DEFAULT 'service',
            name VARCHAR(190) NOT NULL,
            description TEXT NULL,
            duration INT NOT NULL DEFAULT 60,
            buffer_before INT NOT NULL DEFAULT 0,
            buffer_after INT NOT NULL DEFAULT 0,
            price DECIMAL(10,2) NOT NULL DEFAULT 0,
            deposit DECIMAL(10,2) NOT NULL DEFAULT 0,
            capacity INT NOT NULL DEFAULT 1,
            auto_confirm TINYINT(1) NOT NULL DEFAULT 1,
            visible TINYINT(1) NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            priority INT NOT NULL DEFAULT 0,
            color VARCHAR(20) NULL,
            cennik_id BIGINT UNSIGNED NULL,
            price_text VARCHAR(100) NULL,
            price_from TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY category_id (category_id),
            KEY cennik_id (cennik_id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}workers (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NULL,
            name VARCHAR(190) NOT NULL,
            email VARCHAR(190) NULL,
            phone VARCHAR(50) NULL,
            description TEXT NULL,
            photo VARCHAR(255) NULL,
            hours LONGTEXT NULL,
            color VARCHAR(20) NULL,
            notify TINYINT(1) NOT NULL DEFAULT 1,
            visible TINYINT(1) NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            priority INT NOT NULL DEFAULT 0,
            skill_mode VARCHAR(10) NOT NULL DEFAULT 'manual',
            PRIMARY KEY  (id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}worker_rules (
            worker_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(5) NOT NULL,
            ref_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (worker_id,kind,ref_id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}tags (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            color VARCHAR(20) NULL,
            note VARCHAR(255) NULL,
            alert TINYINT(1) NOT NULL DEFAULT 0,
            priority INT NOT NULL DEFAULT 0,
            PRIMARY KEY  (id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}customer_tag (
            customer_id BIGINT UNSIGNED NOT NULL,
            tag_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (customer_id,tag_id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}service_worker (
            service_id BIGINT UNSIGNED NOT NULL,
            worker_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (service_id,worker_id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}resources (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(190) NOT NULL,
            quantity INT NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY  (id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}service_resource (
            service_id BIGINT UNSIGNED NOT NULL,
            resource_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (service_id,resource_id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}addons (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(190) NOT NULL,
            description TEXT NULL,
            duration INT NOT NULL DEFAULT 0,
            price DECIMAL(10,2) NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            priority INT NOT NULL DEFAULT 0,
            applies VARCHAR(10) NOT NULL DEFAULT 'selected',
            cennik_id BIGINT UNSIGNED NULL,
            price_text VARCHAR(100) NULL,
            PRIMARY KEY  (id),
            KEY cennik_id (cennik_id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}service_addon (
            service_id BIGINT UNSIGNED NOT NULL,
            addon_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (service_id,addon_id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}fields (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            label VARCHAR(255) NOT NULL,
            type VARCHAR(20) NOT NULL DEFAULT 'text',
            options TEXT NULL,
            required TINYINT(1) NOT NULL DEFAULT 0,
            all_services TINYINT(1) NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            priority INT NOT NULL DEFAULT 0,
            applies VARCHAR(10) NOT NULL DEFAULT 'all',
            expect VARCHAR(190) NULL,
            fail_message VARCHAR(255) NULL,
            help VARCHAR(255) NULL,
            PRIMARY KEY  (id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}service_field (
            service_id BIGINT UNSIGNED NOT NULL,
            field_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (service_id,field_id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}blocked (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            worker_id BIGINT UNSIGNED NULL,
            resource_id BIGINT UNSIGNED NULL,
            start_at DATETIME NOT NULL,
            end_at DATETIME NOT NULL,
            repeat_weekly TINYINT(1) NOT NULL DEFAULT 0,
            repeat_until DATE NULL,
            note VARCHAR(255) NULL,
            calendar_id BIGINT UNSIGNED NULL,
            remote_id VARCHAR(64) NULL,
            PRIMARY KEY  (id),
            KEY start_at (start_at),
            KEY calendar_id (calendar_id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}customers (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NULL,
            first_name VARCHAR(100) NOT NULL DEFAULT '',
            last_name VARCHAR(100) NOT NULL DEFAULT '',
            email VARCHAR(190) NOT NULL DEFAULT '',
            phone VARCHAR(50) NOT NULL DEFAULT '',
            note TEXT NULL,
            tags VARCHAR(255) NULL,
            marketing TINYINT(1) NOT NULL DEFAULT 0,
            marketing_at DATETIME NULL,
            blocked TINYINT(1) NOT NULL DEFAULT 0,
            locale VARCHAR(20) NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY email (email),
            KEY phone (phone)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}bookings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            token VARCHAR(64) NOT NULL,
            customer_id BIGINT UNSIGNED NOT NULL,
            service_id BIGINT UNSIGNED NOT NULL,
            worker_id BIGINT UNSIGNED NOT NULL,
            start_at DATETIME NOT NULL,
            end_at DATETIME NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            price DECIMAL(10,2) NOT NULL DEFAULT 0,
            discount DECIMAL(10,2) NOT NULL DEFAULT 0,
            paid DECIMAL(10,2) NOT NULL DEFAULT 0,
            coupon_code VARCHAR(50) NULL,
            voucher_id BIGINT UNSIGNED NULL,
            voucher_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            pay_online DECIMAL(10,2) NOT NULL DEFAULT 0,
            expires_at DATETIME NULL,
            loyalty_level VARCHAR(30) NULL,
            addons LONGTEXT NULL,
            answers LONGTEXT NULL,
            note TEXT NULL,
            internal_note TEXT NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'web',
            reminder_sent TINYINT(1) NOT NULL DEFAULT 0,
            rating_sent TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token (token),
            KEY worker_start (worker_id,start_at),
            KEY start_at (start_at),
            KEY customer_id (customer_id),
            KEY status (status)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}waitlist (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            customer_id BIGINT UNSIGNED NOT NULL,
            service_id BIGINT UNSIGNED NOT NULL,
            worker_id BIGINT UNSIGNED NULL,
            date DATE NOT NULL,
            time_from TIME NULL,
            time_to TIME NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'waiting',
            notified_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY date (date)
        ) $c;";

		// ---- F2: zľavové kódy, poukážky, platby ----
		$sql[] = "CREATE TABLE {$p}coupons (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(50) NOT NULL,
            note VARCHAR(255) NULL,
            type VARCHAR(10) NOT NULL DEFAULT 'percent',
            value DECIMAL(10,2) NOT NULL DEFAULT 0,
            scope VARCHAR(10) NOT NULL DEFAULT 'all',
            valid_from DATE NULL,
            valid_to DATE NULL,
            max_uses INT NULL,
            uses INT NOT NULL DEFAULT 0,
            per_customer INT NULL,
            min_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY code (code)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}coupon_service (
            coupon_id BIGINT UNSIGNED NOT NULL,
            service_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (coupon_id,service_id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}voucher_types (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(190) NOT NULL,
            description TEXT NULL,
            kind VARCHAR(10) NOT NULL DEFAULT 'value',
            value DECIMAL(10,2) NOT NULL DEFAULT 0,
            service_id BIGINT UNSIGNED NULL,
            entries INT NOT NULL DEFAULT 1,
            price DECIMAL(10,2) NOT NULL DEFAULT 0,
            validity_days INT NOT NULL DEFAULT 365,
            image VARCHAR(255) NULL,
            color VARCHAR(20) NULL,
            sell_online TINYINT(1) NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            priority INT NOT NULL DEFAULT 0,
            PRIMARY KEY  (id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}vouchers (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(30) NOT NULL,
            token VARCHAR(64) NOT NULL,
            type_id BIGINT UNSIGNED NULL,
            kind VARCHAR(10) NOT NULL DEFAULT 'value',
            name VARCHAR(190) NOT NULL DEFAULT '',
            service_id BIGINT UNSIGNED NULL,
            initial_value DECIMAL(10,2) NOT NULL DEFAULT 0,
            balance DECIMAL(10,2) NOT NULL DEFAULT 0,
            entries_total INT NOT NULL DEFAULT 0,
            entries_left INT NOT NULL DEFAULT 0,
            price DECIMAL(10,2) NOT NULL DEFAULT 0,
            discount DECIMAL(10,2) NOT NULL DEFAULT 0,
            coupon_code VARCHAR(50) NULL,
            buyer_name VARCHAR(190) NULL,
            buyer_email VARCHAR(190) NULL,
            buyer_phone VARCHAR(50) NULL,
            recipient VARCHAR(190) NULL,
            message TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'unpaid',
            valid_to DATE NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'web',
            locale VARCHAR(20) NULL,
            created_at DATETIME NOT NULL,
            activated_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY code (code),
            UNIQUE KEY token (token)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}voucher_uses (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            voucher_id BIGINT UNSIGNED NOT NULL,
            booking_id BIGINT UNSIGNED NULL,
            amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            entries INT NOT NULL DEFAULT 0,
            note VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY voucher_id (voucher_id),
            KEY booking_id (booking_id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}payments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            booking_id BIGINT UNSIGNED NULL,
            voucher_id BIGINT UNSIGNED NULL,
            method VARCHAR(20) NOT NULL,
            amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            reference VARCHAR(64) NULL,
            provider_ref VARCHAR(255) NULL,
            note VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            paid_at DATETIME NULL,
            PRIMARY KEY  (id),
            KEY booking_id (booking_id),
            KEY voucher_id (voucher_id),
            KEY provider_ref (provider_ref(64))
        ) $c;";

		// ---- F3: hodnotenia ----
		$sql[] = "CREATE TABLE {$p}ratings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            booking_id BIGINT UNSIGNED NOT NULL,
            customer_id BIGINT UNSIGNED NOT NULL,
            service_id BIGINT UNSIGNED NULL,
            worker_id BIGINT UNSIGNED NULL,
            stars TINYINT NOT NULL,
            comment TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            reply TEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY booking_id (booking_id),
            KEY worker_id (worker_id),
            KEY status (status)
        ) $c;";

		// ---- F4: synchronizácia kalendárov ----
		$sql[] = "CREATE TABLE {$p}calendars (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(190) NOT NULL DEFAULT '',
            provider VARCHAR(20) NOT NULL,
            worker_id BIGINT UNSIGNED NULL,
            do_push TINYINT(1) NOT NULL DEFAULT 1,
            do_pull TINYINT(1) NOT NULL DEFAULT 1,
            pull_changes TINYINT(1) NOT NULL DEFAULT 1,
            details TINYINT(1) NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            config LONGTEXT NULL,
            last_sync DATETIME NULL,
            last_error TEXT NULL,
            PRIMARY KEY  (id)
        ) $c;";

		$sql[] = "CREATE TABLE {$p}calendar_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            calendar_id BIGINT UNSIGNED NOT NULL,
            booking_id BIGINT UNSIGNED NOT NULL,
            remote_id VARCHAR(255) NULL,
            start_at DATETIME NULL,
            end_at DATETIME NULL,
            dirty TINYINT(1) NOT NULL DEFAULT 1,
            attempts INT NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY calendar_booking (calendar_id,booking_id),
            KEY booking_id (booking_id),
            KEY dirty (dirty)
        ) $c;";

		foreach ( $sql as $q ) {
			dbDelta( $q );
		}
	}
}
