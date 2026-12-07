<?php
/**
 * Preklad textov jadra cez preklady WordPressu.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Rezervacie\I18n;

defined( 'ABSPATH' ) || exit;

/**
 * Preklad v doméne rezervacie. Jazyk zákazníka prepína trieda I18n.
 */
final class Translator implements \Prenota\Core\Port\Translator {

	/**
	 * Preloží text, voliteľne s kontextom.
	 *
	 * @param string $text    Text v angličtine.
	 * @param string $context Kontext prekladu.
	 */
	public function translate( string $text, string $context = '' ): string {
		// phpcs:disable WordPress.WP.I18n -- Texty sú premenné; make-pot ich nájde vo volaniach jadra.
		if ( '' !== $context ) {
			return translate_with_gettext_context( $text, $context, I18n::DOMAIN );
		}
		return translate( $text, I18n::DOMAIN );
		// phpcs:enable
	}

	/**
	 * Preloží text s tvarom podľa čísla.
	 *
	 * @param string $single  Jednotné číslo.
	 * @param string $plural  Množné číslo.
	 * @param int    $number  Číslo.
	 * @param string $context Kontext prekladu.
	 */
	public function plural( string $single, string $plural, int $number, string $context = '' ): string {
		// phpcs:disable WordPress.WP.I18n -- Texty sú premenné; make-pot ich nájde vo volaniach jadra.
		if ( '' !== $context ) {
			return _nx( $single, $plural, $number, $context, I18n::DOMAIN );
		}
		return _n( $single, $plural, $number, I18n::DOMAIN );
		// phpcs:enable
	}

	/**
	 * Aktuálny jazyk textov pluginu.
	 */
	public function locale(): string {
		return I18n::current();
	}

	/**
	 * Jazyk webu.
	 */
	public function siteLocale(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Meno určuje rozhranie jadra.
		return get_locale();
	}

	/**
	 * Spustí $callback s textami v danom jazyku a potom vráti pôvodný jazyk.
	 *
	 * @param string   $locale   Jazyk; prázdny = bez zmeny.
	 * @param callable $callback Funkcia.
	 * @return mixed Výsledok $callback.
	 */
	public function withLocale( string $locale, callable $callback ): mixed { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Meno určuje rozhranie jadra.
		return I18n::with( $locale, $callback );
	}
}
