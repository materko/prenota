<?php
/**
 * Tenká vrstva nad $wpdb – názvy tabuliek a časté dotazy.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Tenká vrstva nad $wpdb – názvy tabuliek a časté dotazy.
 */
class Db {

	/**
	 * Vráti celý názov tabuľky pluginu vrátane prefixu databázy.
	 *
	 * @param string $name Názov tabuľky bez prefixu `rzv_`.
	 * @return string Plný názov tabuľky.
	 */
	public static function t( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'rzv_' . $name;
	}

	/**
	 * Načíta jeden riadok tabuľky podľa ID.
	 *
	 * @param string $table Názov tabuľky bez prefixu.
	 * @param int    $id    ID riadku.
	 * @return array<string,mixed>|null Riadok alebo null, ak neexistuje.
	 */
	public static function row( string $table, int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::t( $table ), $id ), ARRAY_A );
		return $r ?: null;
	}

	/**
	 * Načíta všetky riadky tabuľky s voliteľnou podmienkou a radením.
	 *
	 * Parametre $where a $order sú doslovné SQL fragmenty z kódu volajúcich, nikdy nie vstup používateľa.
	 *
	 * @param string $table Názov tabuľky bez prefixu.
	 * @param string $where Podmienka WHERE (doslovný fragment z kódu).
	 * @param string $order Radenie ORDER BY (doslovný fragment z kódu).
	 * @return array<int,array<string,mixed>> Zoznam riadkov.
	 */
	public static function all( string $table, string $where = '1=1', string $order = 'priority DESC, id ASC' ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where a $order sú doslovné fragmenty z kódu volajúcich (hodnoty pretypované na int), názov tabuľky ide cez %i.
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE $where ORDER BY $order", self::t( $table ) ), ARRAY_A ) ?: array();
	}

	/**
	 * ID-čka z pivot tabuľky, napr. pivot('service_worker','service_id',5,'worker_id').
	 *
	 * @param string $table Názov pivot tabuľky bez prefixu.
	 * @param string $key   Stĺpec, podľa ktorého sa filtruje.
	 * @param int    $id    Hodnota kľúča.
	 * @param string $other Stĺpec, ktorého hodnoty sa vracajú.
	 * @return int[] Zoznam ID.
	 */
	public static function pivot( string $table, string $key, int $id, string $other ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					'SELECT %i FROM %i WHERE %i = %d',
					$other,
					self::t( $table ),
					$key,
					$id
				)
			)
		);
	}

	/**
	 * Nahradí väzby v pivot tabuľke pre daný kľúč novým zoznamom ID.
	 *
	 * @param string $table Názov pivot tabuľky bez prefixu.
	 * @param string $key   Stĺpec kľúča.
	 * @param int    $id    Hodnota kľúča.
	 * @param string $other Stĺpec druhej strany väzby.
	 * @param int[]  $ids   Nové ID druhej strany.
	 * @return void
	 */
	public static function set_pivot( string $table, string $key, int $id, string $other, array $ids ): void {
		global $wpdb;
		$t = self::t( $table );
		$wpdb->delete( $t, array( $key => $id ) );
		foreach ( array_unique( array_filter( array_map( 'intval', $ids ) ) ) as $o ) {
			$wpdb->insert(
				$t,
				array(
					$key   => $id,
					$other => $o,
				)
			);
		}
	}

	/**
	 * Celá mapa pivotu: [key_id => [other_ids]].
	 *
	 * @param string $table Názov pivot tabuľky bez prefixu.
	 * @param string $key   Stĺpec kľúča.
	 * @param string $other Stĺpec druhej strany väzby.
	 * @return array<int,int[]> Mapa kľúč => zoznam ID.
	 */
	public static function pivot_map( string $table, string $key, string $other ): array {
		global $wpdb;
		$map  = array();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %i AS k, %i AS o FROM %i', $key, $other, self::t( $table ) ), ARRAY_A ) ?: array();
		foreach ( $rows as $r ) {
			$map[ (int) $r['k'] ][] = (int) $r['o'];
		}
		return $map;
	}

	/**
	 * Aktuálny lokálny čas vo formáte MySQL.
	 *
	 * @return string Čas 'Y-m-d H:i:s'.
	 */
	public static function now(): string {
		return Bridge\Wp::kernel()->localNow();
	}

	/**
	 * Časová zóna WordPressu.
	 *
	 * @return \DateTimeZone Časová zóna stránky.
	 */
	public static function tz(): \DateTimeZone {
		return Bridge\Wp::kernel()->clock()->timezone();
	}

	/**
	 * Vytvorí dátum a čas v časovej zóne stránky.
	 *
	 * @param string $s Reťazec dátumu a času.
	 * @return \DateTimeImmutable Nemenný objekt dátumu a času.
	 */
	public static function dt( string $s ): \DateTimeImmutable {
		return new \DateTimeImmutable( $s, self::tz() );
	}

	/**
	 * Unix timestamp z lokálneho 'Y-m-d H:i:s' (WP beží v UTC, strtotime by klamal).
	 *
	 * @param string $s Lokálny dátum a čas.
	 * @return int Unix timestamp.
	 */
	public static function ts( string $s ): int {
		return self::dt( $s )->getTimestamp();
	}

	/**
	 * Lokálny 'Y-m-d H:i:s' z timestampu.
	 *
	 * @param int    $ts     Unix timestamp.
	 * @param string $format Formát výstupu.
	 * @return string Formátovaný lokálny čas.
	 */
	public static function fmt( int $ts, string $format = 'Y-m-d H:i:s' ): string {
		return wp_date( $format, $ts, self::tz() );
	}
}
