<?php
/**
 * Vernostný program – úrovne, priebeh zákazníka a popis.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Vernostný program – úrovne podľa počtu návštev alebo útraty, každá úroveň má % zľavu.
 * Návšteva = zrealizovaná rezervácia (alebo potvrdená, ktorej termín už prebehol).
 */
class Loyalty {

	/**
	 * Či je vernostný program zapnutý a má nastavenú aspoň jednu úroveň.
	 *
	 * @return bool True, ak je program aktívny.
	 */
	public static function enabled(): bool {
		return (bool) Settings::get( 'loyalty_enabled' ) && self::levels();
	}

	/**
	 * Úrovne zoradené od najnižšej.
	 *
	 * @return array<int,array<string,mixed>> Zoznam úrovní (name, min, discount).
	 */
	public static function levels(): array {
		$levels = array_values( array_filter( (array) Settings::get( 'loyalty_levels', array() ), fn( $l ) => ! empty( $l['name'] ) && (float) ( $l['min'] ?? 0 ) > 0 ) );
		usort( $levels, fn( $a, $b ) => (float) $a['min'] <=> (float) $b['min'] );
		return $levels;
	}

	/**
	 * Počet návštev a útrata zákazníka.
	 *
	 * @param int $customer_id ID zákazníka.
	 * @return array{visits:int,spend:float} Počet návštev a súčet útraty.
	 */
	public static function progress( int $customer_id ): array {
		global $wpdb;
		$r = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS visits, COALESCE(SUM(price - discount), 0) AS spend FROM %i
             WHERE customer_id = %d AND (status = 'completed' OR (status = 'confirmed' AND end_at < %s))",
				Db::t( 'bookings' ),
				$customer_id,
				Db::now()
			),
			ARRAY_A
		);
		return array(
			'visits' => (int) ( $r['visits'] ?? 0 ),
			'spend'  => (float) ( $r['spend'] ?? 0 ),
		);
	}

	/**
	 * Aktuálna vernostná úroveň zákazníka a čo mu chýba do ďalšej.
	 *
	 * @param int $customer_id ID zákazníka.
	 * @return array<string,mixed>|null ['name','discount','value','visits','spend','next' => ['name','min','missing']|null] alebo null, ak program nie je aktívny.
	 */
	public static function for_customer( int $customer_id ): ?array {
		if ( ! self::enabled() || ! $customer_id ) {
			return null;
		}
		$p       = self::progress( $customer_id );
		$value   = 'spend' === Settings::get( 'loyalty_basis' ) ? $p['spend'] : $p['visits'];
		$current = null;
		$next    = null;
		foreach ( self::levels() as $l ) {
			if ( $value >= (float) $l['min'] ) {
				$current = $l;
			} elseif ( ! $next ) {
				$next = $l;
			}
		}
		return array(
			'name'     => $current['name'] ?? '',
			'discount' => (float) ( $current['discount'] ?? 0 ),
			'value'    => $value,
			'visits'   => $p['visits'],
			'spend'    => $p['spend'],
			'next'     => $next ? array(
				'name'    => $next['name'],
				'min'     => (float) $next['min'],
				'missing' => (float) $next['min'] - $value,
			) : null,
		);
	}

	/**
	 * Vernostná úroveň zákazníka podľa e-mailu.
	 *
	 * @param string $email E-mail zákazníka.
	 * @return array<string,mixed>|null Údaje ako vo for_customer() alebo null.
	 */
	public static function for_email( string $email ): ?array {
		if ( ! self::enabled() || ! is_email( $email ) ) {
			return null;
		}
		$c = Customers::find( $email, '' );
		return $c ? self::for_customer( (int) $c['id'] ) : null;
	}

	/**
	 * Slovný popis úrovne a toho, čo chýba do ďalšej.
	 *
	 * @param array<string,mixed>|null $l Výstup for_customer() / for_email().
	 * @return string Popis alebo prázdny reťazec.
	 */
	public static function describe( ?array $l ): string {
		if ( ! $l ) {
			return '';
		}
		$unit = 'spend' === Settings::get( 'loyalty_basis' );
		$have = $unit ? Settings::money( $l['value'] ) : (int) $l['value'] . ' návštev';
		$s    = $l['name'] ? sprintf( 'Vernostná úroveň %s – zľava %s %% (%s).', $l['name'], self::num( $l['discount'] ), $have ) : sprintf( 'Zatiaľ máte %s.', $have );
		if ( $l['next'] ) {
			$s .= ' ' . sprintf( 'Do úrovne %s chýba %s.', $l['next']['name'], $unit ? Settings::money( $l['next']['missing'] ) : (int) ceil( $l['next']['missing'] ) . ' návštev' );
		}
		return $s;
	}

	/**
	 * Formátuje číslo s desatinnou čiarkou bez zbytočných núl.
	 *
	 * @param float $n Číslo.
	 * @return string Formátované číslo.
	 */
	public static function num( float $n ): string {
		return rtrim( rtrim( number_format( $n, 2, ',', '' ), '0' ), ',' );
	}
}
