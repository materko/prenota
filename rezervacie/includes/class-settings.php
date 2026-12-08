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
		return self::core()->all( get_bloginfo( 'name' ), get_option( 'admin_email' ), get_privacy_policy_url() );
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
		return self::core()->textKeys();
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
		$all         = self::core()->strip( $all, $known );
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

	/**
	 * Predvolené nastavenia v jadre.
	 */
	private static function core(): \Prenota\Core\Settings\Defaults {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Settings\Defaults::class );
	}
}
