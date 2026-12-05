<?php
/**
 * Nastavenia pluginu – predvolené hodnoty, čítanie a ukladanie.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Nastavenia pluginu uložené v jednej voľbe `rzv_settings` s predvolenými hodnotami.
 */
class Settings {

	const OPTION = 'rzv_settings';

	/**
	 * Medzipamäť zlúčených nastavení.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $cache = null;

	/**
	 * Predvolené hodnoty všetkých nastavení.
	 *
	 * @return array<string,mixed> Predvolené nastavenia.
	 */
	public static function defaults(): array {
		$day = array(
			'open'      => true,
			'intervals' => array( array( '09:00', '17:00' ) ),
		);
		$off = array(
			'open'      => false,
			'intervals' => array( array( '09:00', '17:00' ) ),
		);
		return array(
			'business_name'             => get_bloginfo( 'name' ),
			'business_email'            => get_option( 'admin_email' ),
			'business_phone'            => '',
			'business_address'          => '',
			'booking_page'              => 0,
			'currency'                  => '€',
			// Rezervačný systém.
			'hours_before'              => 1,     // Najneskôr X hodín vopred.
			'days_ahead'                => 30,    // Koľko dní do budúcnosti.
			'interval'                  => 15,    // Krok časov v minútach.
			'allow_worker_choice'       => 1,     // Zákazník si vyberá pracovníka.
			'waitlist'                  => 0,     // Čakacia listina (náhradníci).
			'waitlist_auto'             => 1,     // Pri uvoľnení automaticky upozorniť.
			'require_phone'             => 1,
			'terms_url'                 => '',
			'privacy_url'               => get_privacy_policy_url(),
			// Pracovný čas prevádzky: 1 = pondelok … 7 = nedeľa.
			'hours'                     => array(
				1 => $day,
				2 => $day,
				3 => $day,
				4 => $day,
				5 => $day,
				6 => $off,
				7 => $off,
			),
			// Storno.
			'cancel_allowed'            => 1,
			'cancel_hours_before'       => 24,
			'cancel_policy'             => '',
			// E-maily.
			'email_from_name'           => get_bloginfo( 'name' ),
			'email_from'                => get_option( 'admin_email' ),
			'notify_admin'              => 1,
			'notify_emails'             => '',
			'reminder'                  => 1,
			'reminder_hours'            => 24,
			'reminder_mode'             => 'hours', // Hours = X hodín pred termínom, days = X dní vopred v určenú hodinu.
			'reminder_days'             => 1,
			'reminder_time'             => '08:00',
			'reminder2'                 => 0,     // Druhá pripomienka krátko pred termínom.
			'reminder2_hours'           => 2,
			'email_footer'              => '',
			/* translators: Keep the {tokens} unchanged. */
			'tpl_pending_subject'       => __( 'Booking received – awaiting confirmation', 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_pending_body'          => __( "Hello {meno},\n\nthank you for your booking. Your request is awaiting confirmation.\n\n{detail}\n\nManage / cancel: {odkaz}\n\n{prevadzka}", 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_confirmed_subject'     => __( 'Booking confirmed – {sluzba} {datum} {cas}', 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_confirmed_body'        => __( "Hello {meno},\n\nyour booking is confirmed.\n\n{detail}\n\nManage / cancel: {odkaz}\n\n{prevadzka}", 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_cancelled_subject'     => __( 'Booking cancelled – {sluzba} {datum} {cas}', 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_cancelled_body'        => __( "Hello {meno},\n\nyour booking has been cancelled.\n\n{detail}\n\n{prevadzka}", 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_changed_subject'       => __( 'Booking changed – {sluzba} {datum} {cas}', 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_changed_body'          => __( "Hello {meno},\n\nyour booking has been changed.\n\n{detail}\n\nManage / cancel: {odkaz}\n\n{prevadzka}", 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_reminder_subject'      => __( 'Reminder: {sluzba} {datum} at {cas}', 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_reminder_body'         => __( "Hello {meno},\n\nthis is a reminder of your booking.\n\n{detail}\n\nIf you cannot make it, please cancel: {odkaz}\n\n{prevadzka}", 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_waitlist_subject'      => __( 'A time slot opened up – {sluzba} {datum}', 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_waitlist_body'         => __( "Hello {meno},\n\na time slot you were interested in has opened up ({sluzba}, {datum}).\nBook it as soon as possible: {rezervacia}\n\n{prevadzka}", 'rezervacie' ),
			// Platby.
			'qr_enabled'                => 0,
			'iban'                      => '',
			'bic'                       => '',
			'beneficiary'               => get_bloginfo( 'name' ),
			'qr_due_days'               => 0,     // Splatnosť: 0 = deň termínu.
			'online_enabled'            => 0,     // Stripe Checkout.
			'stripe_secret'             => '',
			'stripe_webhook_secret'     => '',
			'payment_mode'              => 'deposit', // Deposit = len zálohy pri službách, full = vždy celá suma, optional = dobrovoľne.
			'payment_timeout'           => 30,    // Minút na zaplatenie, potom sa termín uvoľní.
			/* translators: Keep the {tokens} unchanged. */
			'tpl_payment_text'          => __( "Payment by bank transfer:\nIBAN: {iban}\nAmount: {suma}\nVariable symbol: {vs}\nQR payment: {qr_odkaz}", 'rezervacie' ),
			// Poukážky.
			'voucher_page'              => 0,
			'voucher_prefix'            => 'DAR',
			'voucher_intro'             => __( 'Give the gift of an experience – we will e-mail the voucher as soon as it is paid.', 'rezervacie' ),
			'voucher_terms'             => __( 'The voucher can be redeemed during online booking by entering the code, or in person at the business.', 'rezervacie' ),
			'voucher_pay_days'          => 7,     // Nezaplatené objednávky po X dňoch zrušiť.
			/* translators: Keep the {tokens} unchanged. */
			'tpl_voucher_order_subject' => __( 'Voucher order {kod}', 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_voucher_order_body'    => __( "Hello {meno},\n\nthank you for ordering the voucher \"{poukazka}\" ({cena}).\nWe will e-mail it to you once the payment is received.\n\n{platba}\n\n{prevadzka}", 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_voucher_subject'       => __( 'Your gift voucher {kod}', 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_voucher_body'          => __( "Hello {meno},\n\nhere is your voucher \"{poukazka}\".\nCode: {kod}\nValid until: {platnost}\n\nYou can print or forward the voucher: {odkaz}\n\n{prevadzka}", 'rezervacie' ),
			// Hodnotenia.
			'ratings_enabled'           => 0,
			'ratings_delay_hours'       => 2,     // Koľko hodín po skončení poslať žiadosť.
			'ratings_mode'              => 'internal', // Internal = u nás, external = priamo na portál, both = u nás + pri dobrom hodnotení pozvánka na portál.
			'ratings_external_url'      => '',    // Napr. odkaz na Google recenzie.
			'ratings_external_name'     => 'Google',
			'ratings_threshold'         => 4,     // Od koľkých hviezdičiek je hodnotenie pozitívne.
			'ratings_autopublish'       => 1,     // Pozitívne hodnotenia zverejniť hneď.
			/* translators: Keep the {tokens} unchanged. */
			'tpl_rating_subject'        => __( 'How satisfied were you? – {sluzba}', 'rezervacie' ),
			/* translators: Keep the {tokens} unchanged. */
			'tpl_rating_body'           => __( "Hello {meno},\n\nthank you for your visit. We would appreciate it if you could let us know how satisfied you were – it only takes a few seconds:\n{hodnotenie}\n\n{prevadzka}", 'rezervacie' ),
			// Vernostný program.
			'loyalty_enabled'           => 0,
			'loyalty_basis'             => 'visits', // Visits = počet návštev, spend = útrata v €.
			'loyalty_levels'            => array(
				array(
					'name'     => 'Bronze',
					'min'      => 3,
					'discount' => 5,
				),
				array(
					'name'     => 'Silver',
					'min'      => 8,
					'discount' => 10,
				),
				array(
					'name'     => 'Gold',
					'min'      => 15,
					'discount' => 15,
				),
			),
			'loyalty_combine'           => 0,     // 1 = vernostná zľava sa sčíta so zľavovým kódom.
			// Automatické dokončenie.
			'auto_complete'             => 1,     // Potvrdené rezervácie po skončení označiť ako zrealizované.
			// Vzhľad formulára.
			'color_primary'             => '#c2185b',
			'show_prices'               => 1,
			'show_duration'             => 1,
			'look_preset'               => 'theme',  // Theme = farby a písma z témy, light, dark, custom = vlastné farby.
			'look_custom_color'         => 0,        // 1 = použiť „Hlavnú farbu“ aj pri štýle podľa témy.
			'look_color_bg'             => '#ffffff',
			'look_color_text'           => '#222222',
			'look_radius'               => 14,       // Zaoblenie kariet v px.
			'look_buttons'              => 'pill',   // Pill = zaoblené tlačidlá, round = mierne, square = hranaté.
			'look_layout'               => 'cards',  // Cards = dlaždice kategórií, chips = štítky v riadku.
			'look_steps'                => 1,        // Ukazovateľ krokov nad formulárom.
			'look_width'                => 880,
			'look_css'                  => '',
		) + Consents::defaults();
	}

	/**
	 * Doplní do uložených nastavení chýbajúce predvolené hodnoty.
	 *
	 * @return void
	 */
	public static function ensure_defaults(): void {
		$cur    = get_option( self::OPTION, array() );
		$merged = array_replace( array_diff_key( self::defaults(), array_flip( self::text_keys() ) ), is_array( $cur ) ? $cur : array() );
		update_option( self::OPTION, self::strip_default_texts( $merged ), false );
		self::$cache = null;
	}

	/**
	 * Kľúče nastavení s textom pre zákazníka (šablóny e-mailov, dokumenty, texty poukážok).
	 *
	 * Nezmenený text sa neukladá. Plugin ho preloží do jazyka webu alebo zákazníka.
	 * Text, ktorý správca zmení, sa uloží a ostane v jeho znení.
	 *
	 * @return string[]
	 */
	public static function text_keys(): array {
		$keys = array( 'voucher_intro', 'voucher_terms', 'terms_text', 'privacy_text', 'marketing_label', 'marketing_detail' );
		foreach ( array_keys( self::defaults() ) as $k ) {
			if ( 0 === strpos( $k, 'tpl_' ) ) {
				$keys[] = $k;
			}
		}
		return $keys;
	}

	/**
	 * Odstráni texty, ktoré sa rovnajú predvolenému textu v niektorom jazyku pluginu.
	 *
	 * Staršie verzie ukladali všetky predvolené texty po slovensky. Po odstránení ich plugin prekladá.
	 *
	 * @param array<string,mixed> $all Nastavenia na uloženie.
	 * @return array<string,mixed>
	 */
	public static function strip_default_texts( array $all ): array {
		$keys = array_values( array_intersect( self::text_keys(), array_keys( $all ) ) );
		if ( ! $keys ) {
			return $all;
		}
		// Predvolené texty v každom jazyku pluginu. Preklady sa načítajú priamo zo súborov .mo,
		// lebo switch_to_locale() potrebuje aj preklad jadra WordPressu v danom jazyku.
		global $l10n;
		$orig               = $l10n['rezervacie'] ?? null;
		$known              = array( self::defaults() );
		$l10n['rezervacie'] = new \NOOP_Translations(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- dočasne, obnoví sa nižšie.
		$known[]            = self::defaults();
		foreach ( glob( REZERVACIE_DIR . 'languages/rezervacie-*.mo' ) ?: array() as $file ) {
			$mo = new \MO();
			if ( $mo->import_from_file( $file ) ) {
				$l10n['rezervacie'] = $mo; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- dočasne, obnoví sa nižšie.
				$known[]            = self::defaults();
			}
		}
		if ( null === $orig ) {
			unset( $l10n['rezervacie'] );
		} else {
			$l10n['rezervacie'] = $orig; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- obnova pôvodných prekladov.
		}
		foreach ( $keys as $k ) {
			$v = str_replace( "\r\n", "\n", trim( (string) $all[ $k ] ) );
			if ( '' === $v ) {
				unset( $all[ $k ] );
				continue;
			}
			foreach ( $known as $d ) {
				if ( isset( $d[ $k ] ) && trim( (string) $d[ $k ] ) === $v ) {
					unset( $all[ $k ] );
					break;
				}
			}
		}
		self::$cache = null;
		return $all;
	}

	/**
	 * Zabudne zlúčené nastavenia (po zmene jazyka sa predvolené texty prekladajú znova).
	 */
	public static function flush(): void {
		self::$cache = null;
	}

	/**
	 * Všetky nastavenia (uložené hodnoty prekrývajú predvolené).
	 *
	 * @return array<string,mixed> Zlúčené nastavenia.
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$cur         = get_option( self::OPTION, array() );
			self::$cache = array_replace( self::defaults(), is_array( $cur ) ? $cur : array() );
		}
		return self::$cache;
	}

	/**
	 * Hodnota jedného nastavenia.
	 *
	 * @param string $key      Kľúč nastavenia.
	 * @param mixed  $fallback Hodnota, ak kľúč neexistuje.
	 * @return mixed Hodnota nastavenia alebo $fallback.
	 */
	public static function get( string $key, $fallback = null ) {
		$all = self::all();
		return $all[ $key ] ?? $fallback;
	}

	/**
	 * Uloží jedno nastavenie.
	 *
	 * @param string $key   Kľúč nastavenia.
	 * @param mixed  $value Nová hodnota.
	 * @return void
	 */
	public static function set( string $key, $value ): void {
		$all         = self::all();
		$all[ $key ] = $value;
		self::save( $all );
	}

	/**
	 * Uloží všetky nastavenia a zneplatní medzipamäť.
	 *
	 * @param array<string,mixed> $all Kompletné nastavenia.
	 * @return void
	 */
	public static function save( array $all ): void {
		update_option( self::OPTION, self::strip_default_texts( $all ), false );
		self::$cache = null;
	}

	/**
	 * URL rezervačnej stránky s voliteľnými query parametrami.
	 *
	 * @param array<string,string> $args Query parametre.
	 * @return string URL.
	 */
	public static function booking_url( array $args = array() ): string {
		$id  = (int) self::get( 'booking_page' );
		$url = $id ? get_permalink( $id ) : home_url( '/' );
		return $args ? add_query_arg( $args, $url ) : $url;
	}

	/**
	 * Formátuje sumu s menou podľa nastavení.
	 *
	 * @param mixed $v Suma (číslo alebo číselný reťazec).
	 * @return string Napr. "12,50 €".
	 */
	public static function money( $v ): string {
		return number_format_i18n( (float) $v, 2 ) . ' ' . self::get( 'currency', '€' );
	}
}
