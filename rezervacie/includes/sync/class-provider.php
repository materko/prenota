<?php
/**
 * Spoločný základ pripojení na externé kalendáre.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Poskytovateľ kalendára: číta udalosti a (ak to vie) zapisuje udalosti rezervácií.
 *
 * Každá chyba komunikácie sa hlási výnimkou – prázdny zoznam udalostí smie znamenať
 * len naozaj prázdny kalendár, inak by synchronizácia mylne rušila rezervácie.
 */
abstract class Provider {

	/**
	 * Riadok pripojenia z tabuľky calendars.
	 *
	 * @var array<string,mixed>
	 */
	protected array $calendar;

	/**
	 * Nastavenia pripojenia (dekódovaný stĺpec config).
	 *
	 * @var array<string,mixed>
	 */
	protected array $config;

	/**
	 * Vytvorí poskytovateľa pre pripojenie.
	 *
	 * @param array<string,mixed> $calendar Riadok pripojenia vrátane kľúča config (pole).
	 */
	public function __construct( array $calendar ) {
		$this->calendar = $calendar;
		$this->config   = (array) ( $calendar['config'] ?? array() );
	}

	/**
	 * Či poskytovateľ vie zapisovať udalosti.
	 *
	 * @return bool True, ak sa dajú rezervácie posielať do kalendára.
	 */
	public function can_push(): bool {
		return true;
	}

	/**
	 * Udalosti kalendára v okne, opakované udalosti rozvinuté na výskyty.
	 *
	 * @param int $from Začiatok okna (Unix timestamp).
	 * @param int $to   Koniec okna (Unix timestamp).
	 * @return array<int,array<string,mixed>> Udalosti: id, occ, start, end, all_day, summary, busy, cancelled, booking_id.
	 * @throws \RuntimeException Pri chybe komunikácie.
	 */
	abstract public function list_events( int $from, int $to ): array;

	/**
	 * Vytvorí alebo prepíše udalosť rezervácie.
	 *
	 * @param array<string,mixed> $event     Udalosť: uid, start, end, summary, description, location, tentative, booking_id.
	 * @param string              $remote_id Identifikátor existujúcej udalosti alebo prázdny reťazec.
	 * @return string Identifikátor udalosti v kalendári.
	 * @throws \RuntimeException Pri chybe komunikácie.
	 */
	abstract public function upsert( array $event, string $remote_id ): string;

	/**
	 * Zmaže udalosť; chýbajúca udalosť nie je chyba.
	 *
	 * @param string $remote_id Identifikátor udalosti v kalendári.
	 * @throws \RuntimeException Pri chybe komunikácie.
	 */
	abstract public function delete( string $remote_id ): void;

	/**
	 * Overí, či udalosť v kalendári stále existuje.
	 *
	 * @param string $remote_id Identifikátor udalosti v kalendári.
	 * @return bool False len vtedy, keď kalendár výslovne potvrdí, že udalosť nie je.
	 * @throws \RuntimeException Pri chybe komunikácie.
	 */
	abstract public function exists( string $remote_id ): bool;

	/**
	 * HTTP požiadavka s jednotným spracovaním chýb spojenia.
	 *
	 * @param string              $method HTTP metóda.
	 * @param string              $url    Adresa.
	 * @param array<string,mixed> $args   Argumenty pre wp_remote_request (headers, body).
	 * @return array{code:int,body:string,headers:array<string,string>} Odpoveď.
	 * @throws \RuntimeException Ak sa spojenie nepodarí.
	 */
	protected function request( string $method, string $url, array $args = array() ): array {
		$res = wp_remote_request(
			$url,
			$args + array(
				'method'      => $method,
				'timeout'     => 20,
				'redirection' => 3,
				'user-agent'  => 'Rezervacie/' . REZERVACIE_VERSION . '; ' . home_url(),
			)
		);
		if ( is_wp_error( $res ) ) {
			throw new \RuntimeException(
				esc_html(
					sprintf(
						/* translators: %s: connection error message. */
						__( 'Connection failed: %s', 'rezervacie' ),
						$res->get_error_message()
					)
				)
			);
		}
		$headers = array();
		foreach ( wp_remote_retrieve_headers( $res ) as $k => $v ) {
			$headers[ strtolower( (string) $k ) ] = is_array( $v ) ? (string) end( $v ) : (string) $v;
		}
		return array(
			'code'    => (int) wp_remote_retrieve_response_code( $res ),
			'body'    => (string) wp_remote_retrieve_body( $res ),
			'headers' => $headers,
		);
	}

	/**
	 * Vyhodí výnimku s čitateľným popisom neúspešnej odpovede.
	 *
	 * @param string                                                   $what Čo sa robilo.
	 * @param array{code:int,body:string,headers:array<string,string>} $res  Odpoveď.
	 * @throws \RuntimeException Vždy.
	 * @return never
	 */
	protected function fail( string $what, array $res ) {
		$detail = trim( wp_strip_all_tags( substr( $res['body'], 0, 300 ) ) );
		throw new \RuntimeException(
			esc_html(
				sprintf(
					/* translators: %1$s: action description, %2$d: HTTP status code, %3$s: response detail from the server. */
					__( '%1$s: HTTP %2$d %3$s', 'rezervacie' ),
					$what,
					$res['code'],
					$detail
				)
			)
		);
	}
}
