<?php
/**
 * Pripojenie na kalendár cez CalDAV (Nextcloud, iCloud, Fastmail, SOGo, Radicale, Baïkal…).
 *
 * @package Rezervacie
 */

namespace Rezervacie\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Poskytovateľ CalDAV s prihlásením menom a heslom (heslom aplikácie).
 */
class Caldav extends Provider {

	const NS_DAV    = 'DAV:';
	const NS_CALDAV = 'urn:ietf:params:xml:ns:caldav';

	/**
	 * Udalosti kolekcie v okne (REPORT calendar-query), opakovania rozvinuté lokálne.
	 *
	 * @param int $from Začiatok okna (Unix timestamp).
	 * @param int $to   Koniec okna (Unix timestamp).
	 * @return array<int,array<string,mixed>> Udalosti v jednotnom tvare.
	 * @throws \RuntimeException Pri chybe komunikácie.
	 */
	public function list_events( int $from, int $to ): array {
		$body = '<?xml version="1.0" encoding="utf-8"?>'
			. '<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
			. '<d:prop><d:getetag/><c:calendar-data/></d:prop>'
			. '<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">'
			. '<c:time-range start="' . gmdate( 'Ymd\THis\Z', $from ) . '" end="' . gmdate( 'Ymd\THis\Z', $to ) . '"/>'
			. '</c:comp-filter></c:comp-filter></c:filter></c:calendar-query>';
		$res  = $this->dav( 'REPORT', $this->collection(), $body, 1 );
		if ( 207 !== $res['code'] ) {
			$this->fail( __( 'Reading the calendar', 'rezervacie' ), $res );
		}
		$xp  = self::xpath( $res['body'] );
		$out = array();
		foreach ( self::nodes( $xp, '//d:response' ) as $node ) {
			$href = self::text( $xp, 'd:href', $node );
			$data = self::text( $xp, 'd:propstat/d:prop/c:calendar-data', $node );
			if ( '' === $href || '' === $data ) {
				continue;
			}
			foreach ( Ical::parse( $data, $from, $to ) as $e ) {
				$e['id'] = self::path( $href );
				$out[]   = $e;
			}
		}
		return $out;
	}

	/**
	 * Zapíše udalosť ako samostatný .ics zdroj (PUT).
	 *
	 * @param array<string,mixed> $event     Udalosť rezervácie.
	 * @param string              $remote_id Cesta existujúceho zdroja alebo prázdny reťazec.
	 * @return string Cesta zdroja na serveri.
	 * @throws \RuntimeException Pri chybe komunikácie.
	 */
	public function upsert( array $event, string $remote_id ): string {
		$url = '' !== $remote_id
			? $this->absolute( $remote_id )
			: $this->collection() . rawurlencode( (string) $event['uid'] ) . '.ics';
		$res = $this->request(
			'PUT',
			$url,
			array(
				'headers' => $this->headers() + array( 'Content-Type' => 'text/calendar; charset=utf-8' ),
				'body'    => Ical::build( array( $event ) ),
			)
		);
		if ( ! in_array( $res['code'], array( 200, 201, 204 ), true ) ) {
			$this->fail( __( 'Writing the event', 'rezervacie' ), $res );
		}
		return self::path( $url );
	}

	/**
	 * Zmaže zdroj udalosti.
	 *
	 * @param string $remote_id Cesta zdroja.
	 * @throws \RuntimeException Pri chybe komunikácie.
	 */
	public function delete( string $remote_id ): void {
		$res = $this->request( 'DELETE', $this->absolute( $remote_id ), array( 'headers' => $this->headers() ) );
		if ( ! in_array( $res['code'], array( 200, 204, 404, 410 ), true ) ) {
			$this->fail( __( 'Deleting the event', 'rezervacie' ), $res );
		}
	}

	/**
	 * Overí existenciu zdroja udalosti.
	 *
	 * @param string $remote_id Cesta zdroja.
	 * @return bool False pri odpovedi 404/410.
	 * @throws \RuntimeException Pri inej chybe.
	 */
	public function exists( string $remote_id ): bool {
		$res = $this->request( 'GET', $this->absolute( $remote_id ), array( 'headers' => $this->headers() ) );
		if ( in_array( $res['code'], array( 404, 410 ), true ) ) {
			return false;
		}
		if ( 200 !== $res['code'] ) {
			$this->fail( __( 'Checking the event', 'rezervacie' ), $res );
		}
		return true;
	}

	/**
	 * Nájde kalendáre používateľa: zadaná adresa môže byť kolekcia, účet alebo len server.
	 *
	 * @return array<int,array{url:string,name:string}> Kalendáre, ktoré podporujú udalosti.
	 * @throws \RuntimeException Pri chybe komunikácie alebo prihlásenia.
	 */
	public function discover(): array {
		$start = trailingslashit( (string) ( $this->config['url'] ?? '' ) );
		$props = '<d:prop><d:resourcetype/><d:displayname/><d:current-user-principal/>'
			. '<c:calendar-home-set/><c:supported-calendar-component-set/></d:prop>';

		$res = $this->propfind( $start, $props, 0 );
		if ( 207 !== $res['code'] && ! in_array( $res['code'], array( 401, 403 ), true ) ) {
			// Zadaný je len server – skúsime štandardný vstupný bod.
			$parts = wp_parse_url( $start );
			$start = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' )
				. ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . '/.well-known/caldav';
			$res   = $this->propfind( $start, $props, 0 );
		}
		if ( 207 !== $res['code'] ) {
			$this->fail( in_array( $res['code'], array( 401, 403 ), true ) ? __( 'Login failed', 'rezervacie' ) : __( 'Server did not respond as CalDAV', 'rezervacie' ), $res );
		}
		$xp = self::xpath( $res['body'] );
		if ( self::nodes( $xp, '//d:resourcetype/c:calendar' )->length ) {
			return array(
				array(
					'url'  => $start,
					'name' => self::text( $xp, '//d:displayname' ),
				),
			);
		}

		$home = self::text( $xp, '//c:calendar-home-set/d:href' );
		if ( '' === $home ) {
			$principal = self::text( $xp, '//d:current-user-principal/d:href' );
			if ( '' === $principal ) {
				throw new \RuntimeException( __( 'The server did not provide a user account – enter the calendar address directly.', 'rezervacie' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escapuje sa pri výpise.
			}
			$res = $this->propfind( $this->absolute( $principal, $start ), $props, 0 );
			if ( 207 !== $res['code'] ) {
				$this->fail( __( 'Reading the account', 'rezervacie' ), $res );
			}
			$home = self::text( self::xpath( $res['body'] ), '//c:calendar-home-set/d:href' );
		}
		if ( '' === $home ) {
			throw new \RuntimeException( __( 'The server did not provide a calendar folder – enter the calendar address directly.', 'rezervacie' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escapuje sa pri výpise.
		}

		$res = $this->propfind( $this->absolute( $home, $start ), $props, 1 );
		if ( 207 !== $res['code'] ) {
			$this->fail( __( 'Reading the calendar list', 'rezervacie' ), $res );
		}
		$xp  = self::xpath( $res['body'] );
		$out = array();
		foreach ( self::nodes( $xp, '//d:response' ) as $node ) {
			if ( ! self::nodes( $xp, 'd:propstat/d:prop/d:resourcetype/c:calendar', $node )->length ) {
				continue;
			}
			$comps     = self::nodes( $xp, 'd:propstat/d:prop/c:supported-calendar-component-set/c:comp', $node );
			$has_event = 0 === $comps->length;
			foreach ( $comps as $comp ) {
				if ( $comp instanceof \DOMElement && 'VEVENT' === strtoupper( $comp->getAttribute( 'name' ) ) ) {
					$has_event = true;
				}
			}
			if ( $has_event ) {
				$href  = self::text( $xp, 'd:href', $node );
				$out[] = array(
					'url'  => trailingslashit( $this->absolute( $href, $start ) ),
					'name' => self::text( $xp, 'd:propstat/d:prop/d:displayname', $node ) ?: basename( $href ),
				);
			}
		}
		return $out;
	}

	/**
	 * Adresa kolekcie kalendára s lomkou na konci.
	 *
	 * @return string URL kolekcie.
	 * @throws \RuntimeException Ak adresa nie je nastavená.
	 */
	private function collection(): string {
		$url = (string) ( $this->config['url'] ?? '' );
		if ( '' === $url ) {
			throw new \RuntimeException( __( 'The calendar address is missing.', 'rezervacie' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escapuje sa pri výpise.
		}
		return trailingslashit( $url );
	}

	/**
	 * Hlavičky s prihlásením.
	 *
	 * @return array<string,string> HTTP hlavičky.
	 */
	private function headers(): array {
		$user = (string) ( $this->config['user'] ?? '' );
		if ( '' === $user ) {
			return array();
		}
		$pass = Secrets::decrypt( (string) ( $this->config['pass'] ?? '' ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic autentifikácia.
		return array( 'Authorization' => 'Basic ' . base64_encode( $user . ':' . $pass ) );
	}

	/**
	 * WebDAV požiadavka s XML telom.
	 *
	 * @param string $method Metóda (PROPFIND, REPORT).
	 * @param string $url    Adresa.
	 * @param string $body   XML telo.
	 * @param int    $depth  Hlavička Depth.
	 * @return array{code:int,body:string,headers:array<string,string>} Odpoveď.
	 * @throws \RuntimeException Ak sa spojenie nepodarí.
	 */
	private function dav( string $method, string $url, string $body, int $depth ): array {
		return $this->request(
			$method,
			$url,
			array(
				'headers' => $this->headers() + array(
					'Content-Type' => 'application/xml; charset=utf-8',
					'Depth'        => (string) $depth,
				),
				'body'    => $body,
			)
		);
	}

	/**
	 * PROPFIND so zadanými vlastnosťami.
	 *
	 * @param string $url   Adresa.
	 * @param string $props Element d:prop.
	 * @param int    $depth Hlavička Depth.
	 * @return array{code:int,body:string,headers:array<string,string>} Odpoveď.
	 * @throws \RuntimeException Ak sa spojenie nepodarí.
	 */
	private function propfind( string $url, string $props, int $depth ): array {
		$body = '<?xml version="1.0" encoding="utf-8"?>'
			. '<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">' . $props . '</d:propfind>';
		return $this->dav( 'PROPFIND', $url, $body, $depth );
	}

	/**
	 * Doplní k ceste schému a server.
	 *
	 * @param string $href Cesta alebo celá adresa.
	 * @param string $base Adresa, z ktorej sa berie server (predvolene adresa pripojenia).
	 * @return string Celá adresa.
	 */
	private function absolute( string $href, string $base = '' ): string {
		if ( preg_match( '#^https?://#i', $href ) ) {
			return $href;
		}
		$parts = wp_parse_url( '' !== $base ? $base : (string) ( $this->config['url'] ?? '' ) );
		return ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' )
			. ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . '/' . ltrim( $href, '/' );
	}

	/**
	 * Cesta zdroja bez servera – stabilný identifikátor udalosti.
	 *
	 * @param string $href Cesta alebo celá adresa.
	 * @return string Cesta začínajúca lomkou.
	 */
	private static function path( string $href ): string {
		$path = (string) wp_parse_url( $href, PHP_URL_PATH );
		return '/' . ltrim( $path, '/' );
	}

	/**
	 * Pripraví XPath nad odpoveďou multistatus.
	 *
	 * @param string $xml XML odpoveď.
	 * @return \DOMXPath XPath s prefixmi d (DAV) a c (CalDAV).
	 * @throws \RuntimeException Ak odpoveď nie je platné XML.
	 */
	private static function xpath( string $xml ): \DOMXPath {
		$doc = new \DOMDocument();
		if ( '' === $xml || ! $doc->loadXML( $xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
			throw new \RuntimeException( __( 'The server returned an invalid response (XML).', 'rezervacie' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escapuje sa pri výpise.
		}
		$xp = new \DOMXPath( $doc );
		$xp->registerNamespace( 'd', self::NS_DAV );
		$xp->registerNamespace( 'c', self::NS_CALDAV );
		return $xp;
	}

	/**
	 * Uzly podľa XPath výrazu.
	 *
	 * @param \DOMXPath     $xp      XPath.
	 * @param string        $query   Výraz.
	 * @param \DOMNode|null $context Kontextový uzol.
	 * @return \DOMNodeList<\DOMNode> Nájdené uzly.
	 */
	private static function nodes( \DOMXPath $xp, string $query, ?\DOMNode $context = null ): \DOMNodeList {
		$list = $xp->query( $query, $context );
		return $list instanceof \DOMNodeList ? $list : new \DOMNodeList();
	}

	/**
	 * Text prvého uzla podľa XPath výrazu.
	 *
	 * @param \DOMXPath     $xp      XPath.
	 * @param string        $query   Výraz.
	 * @param \DOMNode|null $context Kontextový uzol.
	 * @return string Orezaný text alebo prázdny reťazec.
	 */
	private static function text( \DOMXPath $xp, string $query, ?\DOMNode $context = null ): string {
		$node = self::nodes( $xp, $query, $context )->item( 0 );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- vlastnosť triedy DOMNode.
		return $node ? trim( (string) $node->textContent ) : '';
	}
}
