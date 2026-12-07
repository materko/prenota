<?php
/**
 * Prihlásenie Google Calendar (OAuth) – fasáda nad jadrom.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Logika Google Calendar je v jadre: Prenota\Core\Calendar\Sync\Google.
 * Táto fasáda dodáva len návratovú adresu OAuth, ktorá je koncovým bodom WordPressu.
 */
class Google {

	/**
	 * Adresa, na ktorú Google vráti používateľa po udelení súhlasu.
	 *
	 * @return string Presmerovacia adresa (treba ju zadať v Google Cloud Console).
	 */
	public static function redirect_uri(): string {
		return admin_url( 'admin-post.php?action=rezervacie_google_oauth' );
	}

	/**
	 * Adresa súhlasu Google.
	 *
	 * @param string $state Hodnota state (ochrana proti CSRF).
	 * @return string URL, na ktorú sa presmeruje správca.
	 */
	public static function auth_url( string $state ): string {
		return self::core()->authUrl( $state, self::redirect_uri() );
	}

	/**
	 * Vymení autorizačný kód za tokeny.
	 *
	 * @param string $code Kód z presmerovania.
	 * @return array<string,mixed> Nastavenia pripojenia (zašifrované tokeny, platnosť).
	 * @throws \RuntimeException Ak Google kód odmietne alebo nevráti obnovovací token.
	 */
	public static function exchange( string $code ): array {
		return self::core()->exchange( $code, self::redirect_uri() );
	}

	/**
	 * Google Calendar jadra pre prihlasovacie volania (bez konkrétneho pripojenia).
	 */
	private static function core(): \Prenota\Core\Calendar\Sync\Google {
		return new \Prenota\Core\Calendar\Sync\Google( \Rezervacie\Bridge\Wp::kernel(), array() );
	}
}
