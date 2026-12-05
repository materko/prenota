<?php
/**
 * Jazyk textov pluginu pre zákazníka.
 *
 * - Texty v kóde sú po anglicky, preklady sú v súboroch languages/rezervacie-<jazyk>.mo.
 * - Preklad nainštalovaný do wp-content/languages/plugins má prednosť pred súborom v plugine.
 * - Formulár posiela jazyk stránky (parameter lang). Odpovede REST a e-maily počas požiadavky idú v tomto jazyku.
 * - Jazyk sa uloží k zákazníkovi a k poukážke. E-maily z cronu (pripomienky, hodnotenia) idú v ňom.
 * - Prepnutie mení len texty pluginu. Preto funguje aj vtedy, keď WordPress nemá preklad jadra v danom jazyku.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Prepínanie jazyka textov pluginu.
 */
class I18n {

	const DOMAIN = 'rezervacie';

	/**
	 * Jazyk, v ktorom sú práve načítané texty pluginu (null = jazyk WordPressu).
	 *
	 * @var string|null
	 */
	private static ?string $current = null;

	/**
	 * Jazyky, v ktorých má plugin texty (en_US = texty v kóde).
	 *
	 * @return string[]
	 */
	public static function locales(): array {
		$out = array( 'en_US' );
		foreach ( array( WP_LANG_DIR . '/plugins', REZERVACIE_DIR . 'languages' ) as $dir ) {
			// Bez GLOB_BRACE: na systémoch s knižnicou musl (Alpine) táto konštanta neexistuje.
			foreach ( glob( $dir . '/' . self::DOMAIN . '-*' ) ?: array() as $f ) {
				if ( preg_match( '/' . self::DOMAIN . '-([a-z]{2,3}(?:_[A-Z]{2})?(?:_[a-z0-9]+)?)\.(?:mo|l10n\.php)$/', $f, $m ) ) {
					$out[] = $m[1];
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Overí jazyk z požiadavky. Pri jazyku bez prekladu skúsi jazyk bez krajiny (cs → cs_CZ).
	 *
	 * @param mixed $locale Jazyk, napr. „cs_CZ“ alebo „cs-CZ“.
	 * @return string Platný jazyk alebo ''.
	 */
	public static function sanitize( $locale ): string {
		$locale = str_replace( '-', '_', sanitize_text_field( (string) $locale ) );
		if ( '' === $locale ) {
			return '';
		}
		$all = self::locales();
		if ( in_array( $locale, $all, true ) ) {
			return $locale;
		}
		$lang = strtolower( substr( $locale, 0, 2 ) );
		foreach ( $all as $l ) {
			if ( 0 === strpos( $l, $lang ) ) {
				return $l;
			}
		}
		return '';
	}

	/**
	 * Jazyk textov pluginu pre zákazníka v tejto požiadavke.
	 */
	public static function current(): string {
		return self::$current ?? determine_locale();
	}

	/**
	 * Prepne texty pluginu do jazyka do konca požiadavky (verejné REST požiadavky formulára).
	 *
	 * @param string $locale Platný jazyk (pozri sanitize()).
	 */
	public static function apply( string $locale ): void {
		if ( '' === $locale || self::current() === $locale ) {
			return;
		}
		self::load( $locale );
	}

	/**
	 * Spustí $callback s textami pluginu v danom jazyku a potom vráti pôvodný jazyk (e-maily zákazníkom).
	 *
	 * @param string|null $locale Jazyk zákazníka; prázdny = bez zmeny.
	 * @param callable    $callback Funkcia.
	 * @return mixed Výsledok $callback.
	 */
	public static function with( ?string $locale, callable $callback ) {
		$locale = self::sanitize( (string) $locale );
		$before = self::current();
		if ( '' === $locale || $locale === $before ) {
			return $callback();
		}
		self::load( $locale );
		try {
			return $callback();
		} finally {
			self::load( $before );
		}
	}

	/**
	 * Načíta texty pluginu v jazyku (bez zmeny jazyka jadra WordPressu).
	 *
	 * @param string $locale Jazyk.
	 */
	private static function load( string $locale ): void {
		global $l10n;
		unload_textdomain( self::DOMAIN, true );
		$loaded = false;
		if ( 'en_US' !== $locale ) {
			foreach ( array( WP_LANG_DIR . '/plugins/', REZERVACIE_DIR . 'languages/' ) as $dir ) {
				$file = $dir . self::DOMAIN . '-' . $locale . '.mo';
				if ( ( is_readable( $file ) || is_readable( substr( $file, 0, -3 ) . '.l10n.php' ) ) && load_textdomain( self::DOMAIN, $file, $locale ) ) {
					$loaded = true;
					break;
				}
			}
		}
		if ( ! $loaded ) {
			// Bez prekladu platia texty v kóde. WordPress potom sám nenačíta preklad jazyka webu.
			$l10n[ self::DOMAIN ] = new \NOOP_Translations(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- len doména pluginu.
		}
		self::$current = determine_locale() === $locale ? null : $locale;
		Settings::flush();
	}
}
