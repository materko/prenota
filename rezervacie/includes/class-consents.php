<?php
/**
 * Súhlasy vo formulári: obchodné podmienky, zásady ochrany osobných údajov a súhlas s marketingom.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Texty dokumentov sa upravujú v Nastavenia → Súhlasy. Sú to obyčajné texty: odseky oddeľuje prázdny riadok,
 * riadok začínajúci „## “ je nadpis. Značky {prevadzka}, {adresa}, {email}, {telefon}, {storno_hodin} a {storno}
 * sa nahradia údajmi z nastavení.
 */
class Consents {

	/**
	 * Zaregistruje shortcode [rezervacie_dokument typ="vop|ochrana|marketing"].
	 */
	public static function init(): void {
		add_shortcode( 'rezervacie_dokument', array( self::class, 'shortcode' ) );
	}

	/**
	 * Predvolené hodnoty nastavení (vzorové texty na úpravu).
	 *
	 * @return array<string,mixed> Kľúč => hodnota.
	 */
	public static function defaults(): array {
		return self::core()->defaults();
	}

	/**
	 * Text z nastavení s doplnenými údajmi prevádzky.
	 *
	 * @param string $key Kľúč nastavenia (terms_text, privacy_text, marketing_label, marketing_detail).
	 * @return string Text bez značiek.
	 */
	public static function text( string $key ): string {
		return self::core()->text( $key );
	}

	/**
	 * Prevedie text dokumentu na bezpečné HTML (odseky a nadpisy).
	 *
	 * @param string $text Text dokumentu.
	 * @return string HTML.
	 */
	public static function html( string $text ): string {
		return self::core()->html( $text );
	}

	/**
	 * Údaje o súhlasoch pre verejný formulár.
	 *
	 * @return array<string,mixed> Texty a prepínače.
	 */
	public static function public_config(): array {
		return self::core()->publicConfig();
	}

	/**
	 * Shortcode [rezervacie_dokument typ="vop"] – vypíše dokument na samostatnej stránke.
	 *
	 * @param array<string,mixed>|string $atts Atribúty: typ = vop, ochrana alebo marketing.
	 * @return string HTML dokumentu.
	 */
	public static function shortcode( $atts ): string {
		return self::core()->shortcode( $atts );
	}

	/**
	 * Doména súhlasov v jadre.
	 */
	private static function core(): \Prenota\Core\Domain\Consents {
		return Bridge\Wp::kernel()->get( \Prenota\Core\Domain\Consents::class );
	}
}
