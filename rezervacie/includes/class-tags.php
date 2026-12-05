<?php
/**
 * Štítky zákazníkov (VIP, zábudlivý, alergia…).
 *
 * @package Rezervacie
 */

namespace Rezervacie;

use Prenota\Core\Storage\Repository\CustomerRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Štítky zákazníkov: číselník so farbou a priradenie k zákazníkom.
 */
class Tags {

	/**
	 * Medzipamäť číselníka štítkov podľa ID.
	 *
	 * @var array<int,array<string,mixed>>|null
	 */
	private static ?array $all = null;

	/**
	 * Všetky štítky podľa ID.
	 *
	 * @return array<int,array<string,mixed>> Štítky (id, name, color, alert, note).
	 */
	public static function all(): array {
		if ( null === self::$all ) {
			self::$all = array();
			foreach ( Db::all( 'tags', '1=1', 'priority DESC, name ASC' ) as $t ) {
				self::$all[ (int) $t['id'] ] = array(
					'id'    => (int) $t['id'],
					'name'  => $t['name'],
					'color' => $t['color'] ?: '#646970',
					'alert' => (bool) $t['alert'],
					'note'  => (string) $t['note'],
				);
			}
		}
		return self::$all;
	}

	/**
	 * Zneplatní medzipamäť (po zmene číselníka).
	 */
	public static function flush(): void {
		self::$all = null;
	}

	/**
	 * Štítky jedného zákazníka.
	 *
	 * @param int $customer_id ID zákazníka.
	 * @return array<int,array<string,mixed>> Zoznam štítkov.
	 */
	public static function for_customer( int $customer_id ): array {
		$all = self::all();
		$out = array();
		foreach ( Db::pivot( 'customer_tag', 'customer_id', $customer_id, 'tag_id' ) as $tid ) {
			if ( isset( $all[ $tid ] ) ) {
				$out[] = $all[ $tid ];
			}
		}
		return $out;
	}

	/**
	 * Mapa zákazník => štítky (pre kalendár a zoznamy).
	 *
	 * @return array<int,array<int,array<string,mixed>>> Mapa ID zákazníka => zoznam štítkov.
	 */
	public static function map(): array {
		$all = self::all();
		$out = array();
		foreach ( Db::pivot_map( 'customer_tag', 'customer_id', 'tag_id' ) as $cid => $tids ) {
			foreach ( $tids as $tid ) {
				if ( isset( $all[ $tid ] ) ) {
					$out[ $cid ][] = $all[ $tid ];
				}
			}
		}
		return $out;
	}

	/**
	 * Priradí zákazníkovi štítky podľa názvov; chýbajúce štítky založí.
	 *
	 * @param int      $customer_id ID zákazníka.
	 * @param string[] $names       Názvy štítkov.
	 */
	public static function set_names( int $customer_id, array $names ): void {
		$ids = array();
		foreach ( $names as $name ) {
			$name = sanitize_text_field( $name );
			if ( '' === $name ) {
				continue;
			}
			$id = self::repo()->findTagIdByName( $name );
			if ( ! $id ) {
				$id = self::repo()->insertTag( $name, '#646970' );
			}
			$ids[] = $id;
		}
		Db::set_pivot( 'customer_tag', 'customer_id', $customer_id, 'tag_id', $ids );
		self::flush();
	}

	/**
	 * HTML farebných štítkov.
	 *
	 * @param array<int,array<string,mixed>> $tags Zoznam štítkov.
	 * @return string HTML (escapované).
	 */
	public static function badges( array $tags ): string {
		$h = '';
		foreach ( $tags as $t ) {
			$h .= sprintf(
				'<span class="rzv-tag%s" style="--tag:%s" title="%s">%s</span> ',
				$t['alert'] ? ' rzv-tag--alert' : '',
				esc_attr( $t['color'] ),
				esc_attr( $t['note'] ),
				esc_html( $t['name'] )
			);
		}
		return $h;
	}

	/**
	 * Repozitár zákazníkov (vyhľadanie a založenie štítku).
	 */
	private static function repo(): CustomerRepository {
		return Bridge\Wp::repo( CustomerRepository::class );
	}
}
