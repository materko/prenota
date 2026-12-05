<?php
/**
 * Databáza jadra cez $wpdb.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Bridge;

use Prenota\Core\Storage\DbError;
use Prenota\Core\Storage\Dialect;
use Prenota\Core\Storage\MysqlDialect;
use Prenota\Core\Storage\WriteSql;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- SQL skladá jadro so zástupnými znakmi „?“; hodnoty escapuje bind() cez $wpdb->prepare.

/**
 * Port Connection nad $wpdb. Zástupné znaky „?“ nahradí hodnotami cez $wpdb->prepare.
 */
final class Db implements \Prenota\Core\Port\Connection {

	/**
	 * Dialekt MySQL.
	 *
	 * @var MysqlDialect|null
	 */
	private ?MysqlDialect $dialect = null;

	/**
	 * Hĺbka vnorených transakcií.
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Celý názov tabuľky s predponou.
	 *
	 * @param string $name Krátky názov.
	 */
	public function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'rzv_' . $name;
	}

	/**
	 * Všetky riadky.
	 *
	 * @param string            $sql    SQL so „?“.
	 * @param list<scalar|null> $params Hodnoty.
	 * @return list<array<string,mixed>>
	 */
	public function select( string $sql, array $params = array() ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $this->bind( $sql, $params ), ARRAY_A );
		$this->check();
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Prvý riadok alebo null.
	 *
	 * @param string            $sql    SQL so „?“.
	 * @param list<scalar|null> $params Hodnoty.
	 * @return array<string,mixed>|null
	 */
	public function row( string $sql, array $params = array() ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $this->bind( $sql, $params ), ARRAY_A );
		$this->check();
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Prvá hodnota alebo null.
	 *
	 * @param string            $sql    SQL so „?“.
	 * @param list<scalar|null> $params Hodnoty.
	 */
	public function value( string $sql, array $params = array() ): ?string {
		global $wpdb;
		$value = $wpdb->get_var( $this->bind( $sql, $params ) );
		$this->check();
		return null === $value ? null : (string) $value;
	}

	/**
	 * Prvý stĺpec.
	 *
	 * @param string            $sql    SQL so „?“.
	 * @param list<scalar|null> $params Hodnoty.
	 * @return list<string|null>
	 */
	public function column( string $sql, array $params = array() ): array {
		global $wpdb;
		$col = $wpdb->get_col( $this->bind( $sql, $params ) );
		$this->check();
		return array_values( array_map( fn( $v ) => null === $v ? null : (string) $v, $col ) );
	}

	/**
	 * Príkaz bez výsledku.
	 *
	 * @param string            $sql    SQL so „?“.
	 * @param list<scalar|null> $params Hodnoty.
	 */
	public function execute( string $sql, array $params = array() ): int {
		global $wpdb;
		$n = $wpdb->query( $this->bind( $sql, $params ) );
		$this->check();
		return (int) $n;
	}

	/**
	 * Vloží riadok.
	 *
	 * @param string                    $table Krátky názov.
	 * @param array<string,scalar|null> $data  Hodnoty.
	 */
	public function insert( string $table, array $data ): int {
		global $wpdb;
		[ $sql, $params ] = WriteSql::insert( $this->dialect(), $this->table( $table ), $data );
		$this->execute( $sql, $params );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Upraví riadky.
	 *
	 * @param string                    $table Krátky názov.
	 * @param array<string,scalar|null> $data  Nové hodnoty.
	 * @param array<string,scalar|null> $where Podmienka.
	 */
	public function update( string $table, array $data, array $where ): int {
		[ $sql, $params ] = WriteSql::update( $this->dialect(), $this->table( $table ), $data, $where );
		return $this->execute( $sql, $params );
	}

	/**
	 * Zmaže riadky.
	 *
	 * @param string                    $table Krátky názov.
	 * @param array<string,scalar|null> $where Podmienka.
	 */
	public function delete( string $table, array $where ): int {
		[ $sql, $params ] = WriteSql::delete( $this->dialect(), $this->table( $table ), $where );
		return $this->execute( $sql, $params );
	}

	/**
	 * Transakcia.
	 *
	 * @param callable $callback Funkcia.
	 * @return mixed
	 * @throws \Throwable Chyba z $callback po ROLLBACK.
	 */
	public function transaction( callable $callback ): mixed {
		global $wpdb;
		if ( $this->depth > 0 ) {
			++$this->depth;
			try {
				return $callback();
			} finally {
				--$this->depth;
			}
		}
		$wpdb->query( 'START TRANSACTION' );
		$this->depth = 1;
		try {
			$result = $callback();
			$wpdb->query( 'COMMIT' );
			return $result;
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		} finally {
			$this->depth = 0;
		}
	}

	/**
	 * Dialekt MySQL.
	 */
	public function dialect(): Dialect {
		return $this->dialect ??= new MysqlDialect();
	}

	/**
	 * Nahradí „?“ mimo reťazcov v úvodzovkách hodnotami.
	 *
	 * @param string            $sql    SQL so „?“.
	 * @param list<scalar|null> $params Hodnoty.
	 * @throws DbError Ak počet „?“ nesedí s počtom hodnôt.
	 */
	public function bind( string $sql, array $params ): string {
		global $wpdb;
		$params = array_values( $params );
		$out    = '';
		$quote  = '';
		$i      = 0;
		$len    = strlen( $sql );
		for ( $pos = 0; $pos < $len; $pos++ ) {
			$ch = $sql[ $pos ];
			if ( '' !== $quote ) {
				$out .= $ch;
				if ( $ch === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( "'" === $ch || '"' === $ch || '`' === $ch ) {
				$quote = $ch;
				$out  .= $ch;
				continue;
			}
			if ( '?' !== $ch ) {
				$out .= $ch;
				continue;
			}
			if ( ! array_key_exists( $i, $params ) ) {
				throw new DbError( 'Missing SQL parameter.' );
			}
			$v = $params[ $i++ ];
			if ( null === $v ) {
				$out .= 'NULL';
			} elseif ( is_int( $v ) || is_bool( $v ) ) {
				$out .= (string) (int) $v;
			} else {
				$out .= $wpdb->prepare( '%s', (string) $v );
			}
		}
		if ( count( $params ) !== $i ) {
			throw new DbError( 'Too many SQL parameters.' );
		}
		return $out;
	}

	/**
	 * Vyhodí chybu, ak posledný dotaz zlyhal.
	 *
	 * @throws DbError Chyba MySQL.
	 */
	private function check(): void {
		global $wpdb;
		if ( '' !== (string) $wpdb->last_error ) {
			throw new DbError( esc_html( $wpdb->last_error ) );
		}
	}
}
