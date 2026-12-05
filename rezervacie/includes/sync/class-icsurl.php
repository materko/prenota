<?php
/**
 * Odber cudzieho kalendára cez adresu .ics (Outlook, Apple, Google a iné) – len čítanie.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Poskytovateľ, ktorý z verejnej alebo tajnej adresy .ics načíta obsadené časy.
 */
class Icsurl extends Provider {

	/**
	 * Odber sa dá len čítať.
	 *
	 * @return bool Vždy false.
	 */
	public function can_push(): bool {
		return false;
	}

	/**
	 * Stiahne súbor .ics a vráti výskyty udalostí v okne.
	 *
	 * @param int $from Začiatok okna (Unix timestamp).
	 * @param int $to   Koniec okna (Unix timestamp).
	 * @return array<int,array<string,mixed>> Udalosti v jednotnom tvare.
	 * @throws \RuntimeException Pri chybe komunikácie alebo ak odpoveď nie je kalendár.
	 */
	public function list_events( int $from, int $to ): array {
		$url = preg_replace( '#^webcal://#i', 'https://', (string) ( $this->config['url'] ?? '' ) );
		if ( ! $url ) {
			throw new \RuntimeException( __( 'The subscription feed address is missing.', 'rezervacie' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escapuje sa pri výpise.
		}
		$res = $this->request( 'GET', $url, array( 'headers' => array( 'Accept' => 'text/calendar' ) ) );
		if ( 200 !== $res['code'] ) {
			$this->fail( __( 'Reading the subscription feed', 'rezervacie' ), $res );
		}
		if ( false === stripos( $res['body'], 'BEGIN:VCALENDAR' ) ) {
			throw new \RuntimeException( __( 'The address does not return a calendar in iCalendar format.', 'rezervacie' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escapuje sa pri výpise.
		}
		$out = array();
		foreach ( Ical::parse( $res['body'], $from, $to ) as $e ) {
			$e['id'] = $e['uid'];
			$out[]   = $e;
		}
		return $out;
	}

	/**
	 * Zápis nie je podporovaný.
	 *
	 * @param array<string,mixed> $event     Udalosť.
	 * @param string              $remote_id Identifikátor.
	 * @return string Vždy prázdny reťazec (volanie sa ignoruje, can_push() vracia false).
	 */
	public function upsert( array $event, string $remote_id ): string {
		unset( $event, $remote_id );
		return '';
	}

	/**
	 * Mazanie nie je podporované a nič nerobí.
	 *
	 * @param string $remote_id Identifikátor.
	 */
	public function delete( string $remote_id ): void {
		unset( $remote_id );
	}

	/**
	 * Odber neobsahuje udalosti rezervácií, preto sa existencia nezisťuje.
	 *
	 * @param string $remote_id Identifikátor.
	 * @return bool Vždy true.
	 */
	public function exists( string $remote_id ): bool {
		unset( $remote_id );
		return true;
	}
}
