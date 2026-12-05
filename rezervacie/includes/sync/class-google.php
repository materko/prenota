<?php
/**
 * Pripojenie na Kalendár Google (účet Gmail / Google Workspace) cez OAuth 2.0 a Calendar API v3.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

use Rezervacie\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Poskytovateľ Google Calendar.
 */
class Google extends Provider {

	const API       = 'https://www.googleapis.com/calendar/v3';
	const AUTH_URL  = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	const SCOPES    = 'https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.calendarlist.readonly';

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
		$opt = Manager::options();
		return self::AUTH_URL . '?' . http_build_query(
			array(
				'client_id'     => $opt['google_client_id'],
				'redirect_uri'  => self::redirect_uri(),
				'response_type' => 'code',
				'scope'         => self::SCOPES,
				'access_type'   => 'offline',
				'prompt'        => 'consent',
				'state'         => $state,
			)
		);
	}

	/**
	 * Vymení autorizačný kód za tokeny.
	 *
	 * @param string $code Kód z presmerovania.
	 * @return array<string,mixed> Nastavenia pripojenia (zašifrované tokeny, platnosť).
	 * @throws \RuntimeException Ak Google kód odmietne alebo nevráti obnovovací token.
	 */
	public static function exchange( string $code ): array {
		$data = self::token_request(
			array(
				'grant_type'   => 'authorization_code',
				'code'         => $code,
				'redirect_uri' => self::redirect_uri(),
			)
		);
		if ( empty( $data['refresh_token'] ) ) {
			throw new \RuntimeException( __( 'Google did not return a refresh token. Remove the app\'s access in your Google account, then connect it again.', 'rezervacie' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escapuje sa pri výpise.
		}
		return array(
			'refresh_token' => Secrets::encrypt( (string) $data['refresh_token'] ),
			'access_token'  => Secrets::encrypt( (string) $data['access_token'] ),
			'expires'       => time() + (int) ( $data['expires_in'] ?? 3600 ) - 60,
			'calendar_id'   => 'primary',
		);
	}

	/**
	 * Kalendáre účtu, do ktorých sa dá zapisovať.
	 *
	 * @return array<int,array{id:string,name:string}> Kalendáre.
	 * @throws \RuntimeException Pri chybe komunikácie.
	 */
	public function calendars(): array {
		$res = $this->api( 'GET', '/users/me/calendarList', array( 'minAccessRole' => 'writer' ) );
		if ( 200 !== $res['code'] ) {
			$this->fail( __( 'Reading the calendar list', 'rezervacie' ), $res );
		}
		$out = array();
		foreach ( (array) ( self::json( $res )['items'] ?? array() ) as $c ) {
			$out[] = array(
				'id'   => (string) $c['id'],
				'name' => (string) ( $c['summaryOverride'] ?? $c['summary'] ?? $c['id'] ),
			);
		}
		return $out;
	}

	/**
	 * Udalosti kalendára v okne; opakované udalosti rozvinie Google.
	 *
	 * @param int $from Začiatok okna (Unix timestamp).
	 * @param int $to   Koniec okna (Unix timestamp).
	 * @return array<int,array<string,mixed>> Udalosti v jednotnom tvare.
	 * @throws \RuntimeException Pri chybe komunikácie.
	 */
	public function list_events( int $from, int $to ): array {
		$out   = array();
		$query = array(
			'timeMin'      => gmdate( 'Y-m-d\TH:i:s\Z', $from ),
			'timeMax'      => gmdate( 'Y-m-d\TH:i:s\Z', $to ),
			'singleEvents' => 'true',
			'showDeleted'  => 'true',
			'maxResults'   => 2500,
		);
		for ( $page = 0; $page < 20; $page++ ) {
			$res = $this->api( 'GET', $this->events_path(), $query );
			if ( 200 !== $res['code'] ) {
				$this->fail( __( 'Reading the calendar', 'rezervacie' ), $res );
			}
			$data = self::json( $res );
			foreach ( (array) ( $data['items'] ?? array() ) as $item ) {
				$out[] = self::normalize( $item );
			}
			if ( empty( $data['nextPageToken'] ) ) {
				break;
			}
			$query['pageToken'] = $data['nextPageToken'];
		}
		return $out;
	}

	/**
	 * Vytvorí alebo upraví udalosť rezervácie.
	 *
	 * @param array<string,mixed> $event     Udalosť rezervácie.
	 * @param string              $remote_id ID udalosti v Google alebo prázdny reťazec.
	 * @return string ID udalosti v Google.
	 * @throws \RuntimeException Pri chybe komunikácie.
	 */
	public function upsert( array $event, string $remote_id ): string {
		$body = array(
			'summary'            => (string) ( $event['summary'] ?? '' ),
			'description'        => (string) ( $event['description'] ?? '' ),
			'location'           => (string) ( $event['location'] ?? '' ),
			'start'              => array( 'dateTime' => gmdate( 'Y-m-d\TH:i:s\Z', (int) $event['start'] ) ),
			'end'                => array( 'dateTime' => gmdate( 'Y-m-d\TH:i:s\Z', (int) $event['end'] ) ),
			'status'             => empty( $event['tentative'] ) ? 'confirmed' : 'tentative',
			'transparency'       => 'opaque',
			'extendedProperties' => array( 'private' => array( 'rzvBooking' => (string) (int) $event['booking_id'] ) ),
		);
		if ( '' !== $remote_id ) {
			$res = $this->api( 'PATCH', $this->events_path() . '/' . rawurlencode( $remote_id ), array(), $body );
			if ( 200 === $res['code'] ) {
				return (string) ( self::json( $res )['id'] ?? $remote_id );
			}
			if ( ! in_array( $res['code'], array( 404, 410 ), true ) ) {
				$this->fail( __( 'Editing the event', 'rezervacie' ), $res );
			}
		}
		$res = $this->api( 'POST', $this->events_path(), array(), $body );
		if ( 200 !== $res['code'] ) {
			$this->fail( __( 'Creating the event', 'rezervacie' ), $res );
		}
		$id = (string) ( self::json( $res )['id'] ?? '' );
		if ( '' === $id ) {
			throw new \RuntimeException( __( 'Google did not return an event ID.', 'rezervacie' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escapuje sa pri výpise.
		}
		return $id;
	}

	/**
	 * Zmaže udalosť.
	 *
	 * @param string $remote_id ID udalosti v Google.
	 * @throws \RuntimeException Pri chybe komunikácie.
	 */
	public function delete( string $remote_id ): void {
		$res = $this->api( 'DELETE', $this->events_path() . '/' . rawurlencode( $remote_id ) );
		if ( ! in_array( $res['code'], array( 200, 204, 404, 410 ), true ) ) {
			$this->fail( __( 'Deleting the event', 'rezervacie' ), $res );
		}
	}

	/**
	 * Overí, či udalosť existuje a nie je zrušená.
	 *
	 * @param string $remote_id ID udalosti v Google.
	 * @return bool False pri 404/410 alebo stave cancelled.
	 * @throws \RuntimeException Pri inej chybe.
	 */
	public function exists( string $remote_id ): bool {
		$res = $this->api( 'GET', $this->events_path() . '/' . rawurlencode( $remote_id ) );
		if ( in_array( $res['code'], array( 404, 410 ), true ) ) {
			return false;
		}
		if ( 200 !== $res['code'] ) {
			$this->fail( __( 'Checking the event', 'rezervacie' ), $res );
		}
		return 'cancelled' !== ( self::json( $res )['status'] ?? '' );
	}

	/**
	 * Prevedie udalosť Google na jednotný tvar.
	 *
	 * @param array<string,mixed> $item Udalosť z API.
	 * @return array<string,mixed> Udalosť: id, occ, start, end, all_day, summary, busy, cancelled, booking_id.
	 */
	private static function normalize( array $item ): array {
		$all_day = isset( $item['start']['date'] );
		$time    = static function ( $v ): int {
			if ( isset( $v['dateTime'] ) ) {
				return (int) strtotime( (string) $v['dateTime'] );
			}
			return isset( $v['date'] ) ? Db::ts( $v['date'] . ' 00:00:00' ) : 0;
		};
		return array(
			'id'         => (string) ( $item['id'] ?? '' ),
			'occ'        => '',
			'start'      => $time( $item['start'] ?? array() ),
			'end'        => $time( $item['end'] ?? array() ),
			'all_day'    => $all_day,
			'summary'    => (string) ( $item['summary'] ?? '' ),
			'busy'       => 'transparent' !== ( $item['transparency'] ?? 'opaque' ),
			'cancelled'  => 'cancelled' === ( $item['status'] ?? '' ),
			'booking_id' => (int) ( $item['extendedProperties']['private']['rzvBooking'] ?? 0 ),
		);
	}

	/**
	 * Cesta k udalostiam zvoleného kalendára.
	 *
	 * @return string Cesta v API.
	 */
	private function events_path(): string {
		return '/calendars/' . rawurlencode( (string) ( $this->config['calendar_id'] ?? 'primary' ) ) . '/events';
	}

	/**
	 * Volanie Calendar API s platným prístupovým tokenom.
	 *
	 * @param string                   $method HTTP metóda.
	 * @param string                   $path   Cesta v API.
	 * @param array<string,mixed>      $query  Parametre v adrese.
	 * @param array<string,mixed>|null $body   JSON telo.
	 * @return array{code:int,body:string,headers:array<string,string>} Odpoveď.
	 * @throws \RuntimeException Ak sa spojenie alebo obnova tokenu nepodarí.
	 */
	private function api( string $method, string $path, array $query = array(), ?array $body = null ): array {
		$args = array(
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->access_token(),
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json; charset=utf-8';
			$args['body']                    = wp_json_encode( $body );
		}
		return $this->request( $method, self::API . $path . ( $query ? '?' . http_build_query( $query ) : '' ), $args );
	}

	/**
	 * Platný prístupový token; po vypršaní ho obnoví a uloží.
	 *
	 * @return string Prístupový token.
	 * @throws \RuntimeException Ak pripojenie nemá obnovovací token alebo ho Google odmietne.
	 */
	private function access_token(): string {
		$token = Secrets::decrypt( (string) ( $this->config['access_token'] ?? '' ) );
		if ( '' !== $token && (int) ( $this->config['expires'] ?? 0 ) > time() ) {
			return $token;
		}
		$refresh = Secrets::decrypt( (string) ( $this->config['refresh_token'] ?? '' ) );
		if ( '' === $refresh ) {
			throw new \RuntimeException( __( 'Google Calendar is not connected – connect the account again.', 'rezervacie' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escapuje sa pri výpise.
		}
		$data                         = self::token_request(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh,
			)
		);
		$token                        = (string) $data['access_token'];
		$this->config['access_token'] = Secrets::encrypt( $token );
		$this->config['expires']      = time() + (int) ( $data['expires_in'] ?? 3600 ) - 60;
		if ( ! empty( $this->calendar['id'] ) ) {
			Manager::save_config( (int) $this->calendar['id'], $this->config );
		}
		return $token;
	}

	/**
	 * Požiadavka na tokenový koncový bod Google.
	 *
	 * @param array<string,string> $params Parametre podľa typu grantu.
	 * @return array<string,mixed> Odpoveď s access_token.
	 * @throws \RuntimeException Ak Google požiadavku odmietne.
	 */
	private static function token_request( array $params ): array {
		$opt = Manager::options();
		$res = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 20,
				'body'    => $params + array(
					'client_id'     => $opt['google_client_id'],
					'client_secret' => Secrets::decrypt( $opt['google_client_secret'] ),
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			throw new \RuntimeException(
				esc_html(
					sprintf(
						/* translators: %s: connection error message. */
						__( 'Connection to Google failed: %s', 'rezervacie' ),
						$res->get_error_message()
					)
				)
			);
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) || empty( $data['access_token'] ) ) {
			$why = is_array( $data ) ? (string) ( $data['error_description'] ?? $data['error'] ?? '' ) : '';
			throw new \RuntimeException(
				esc_html(
					sprintf(
						/* translators: %s: reason Google gave for refusing the login, or "unknown error". */
						__( 'Google refused the login: %s', 'rezervacie' ),
						'' !== $why ? $why : __( 'unknown error', 'rezervacie' )
					)
				)
			);
		}
		return $data;
	}

	/**
	 * Dekóduje JSON odpoveď.
	 *
	 * @param array{code:int,body:string,headers:array<string,string>} $res Odpoveď.
	 * @return array<string,mixed> Dáta (prázdne pole pri neplatnom JSON).
	 */
	private static function json( array $res ): array {
		$data = json_decode( $res['body'], true );
		return is_array( $data ) ? $data : array();
	}
}
