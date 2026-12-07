<?php
/**
 * Odoslanie celej stránky z jadra (HTML, ICS) vo WordPresse.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Prenota\Core\Api\Response;

defined( 'ABSPATH' ) || exit;

/**
 * Pošle stav, hlavičky a telo stránky jadra a ukončí požiadavku.
 */
final class Page {

	/**
	 * Odošle stránku a skončí.
	 *
	 * @param Response $res Odpoveď jadra (Response::page).
	 */
	public static function send( Response $res ): void {
		status_header( $res->status() );
		nocache_headers();
		foreach ( $res->headers() as $name => $value ) {
			header( $name . ': ' . $value );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- telo zostavilo jadro (Html::esc, Ical::build).
		echo $res->body();
		exit;
	}
}
