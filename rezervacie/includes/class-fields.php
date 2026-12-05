<?php
/**
 * Doplňujúce otázky vo formulári rezervácie.
 *
 * @package Rezervacie
 */

namespace Rezervacie;

defined( 'ABSPATH' ) || exit;

/**
 * Otázky vo formulári: otvorené (text), výberové (select/radio/checkbox/áno-nie) a overovacie
 * (potvrdenie zaškrtnutím alebo výberová otázka s požadovanou odpoveďou).
 */
class Fields {

	/**
	 * Popisy hodnôt (TYPES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function types(): array {
		return array(
			'text'     => __( 'Short text', 'rezervacie' ),
			'textarea' => __( 'Long text', 'rezervacie' ),
			'number'   => __( 'Number', 'rezervacie' ),
			'date'     => __( 'Date', 'rezervacie' ),
			'select'   => __( 'Choice from options (drop-down list)', 'rezervacie' ),
			'radio'    => __( 'One option (radio buttons)', 'rezervacie' ),
			'checkbox' => __( 'Several options (checkboxes)', 'rezervacie' ),
			'yesno'    => __( 'Yes / No', 'rezervacie' ),
			'confirm'  => __( 'Confirmation by ticking (required check)', 'rezervacie' ),
		);
	}

	/**
	 * Popisy hodnôt (APPLIES) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function applies(): array {
		return array(
			'all'      => __( 'For everything (services and rentals)', 'rezervacie' ),
			'service'  => __( 'For all services', 'rezervacie' ),
			'rental'   => __( 'For all rentals', 'rezervacie' ),
			'selected' => __( 'Only for selected services and rentals', 'rezervacie' ),
		);
	}

	/**
	 * Aktívne otázky, ktoré sa zobrazia pri danej službe (podľa rozsahu + priradené).
	 *
	 * @param int $service_id ID služby.
	 * @return array<int,array<string,mixed>> Zoznam otázok vo verejnom tvare.
	 */
	public static function for_service( int $service_id ): array {
		$svc    = Db::row( 'services', $service_id );
		$kind   = $svc && 'rental' === $svc['kind'] ? 'rental' : 'service';
		$linked = Db::pivot( 'service_field', 'service_id', $service_id, 'field_id' );
		$out    = array();
		foreach ( Db::all( 'fields', 'active = 1' ) as $f ) {
			$applies = $f['applies'] ?: 'all';
			if ( 'all' === $applies || $kind === $applies || in_array( (int) $f['id'], $linked, true ) ) {
				$out[] = self::public( $f );
			}
		}
		return $out;
	}

	/**
	 * Prevedie riadok otázky na tvar pre formulár.
	 *
	 * @param array<string,mixed> $f Riadok otázky z databázy.
	 * @return array<string,mixed> Verejný tvar otázky.
	 */
	public static function public( array $f ): array {
		return array(
			'id'       => (int) $f['id'],
			'label'    => $f['label'],
			'type'     => $f['type'],
			'required' => (bool) $f['required'] || 'confirm' === $f['type'],
			'options'  => array_values( array_filter( array_map( 'trim', preg_split( '/\r?\n/', (string) $f['options'] ) ) ) ),
			'help'     => (string) ( $f['help'] ?? '' ),
			'expect'   => (string) ( $f['expect'] ?? '' ),
			'fail'     => (string) ( $f['fail_message'] ?? '' ) ?: __( 'Unfortunately, online booking is not possible with this answer. Please contact us.', 'rezervacie' ),
		);
	}

	/**
	 * Overí a vyčistí odpovede zákazníka na otázky služby.
	 *
	 * @param int                 $service_id ID služby.
	 * @param array<string,mixed> $answers    Odpovede podľa ID otázky.
	 * @param bool                $admin      Admin môže vynechať povinné aj overovacie otázky.
	 * @return array<int,array<string,mixed>>|\WP_Error Zoznam [{id,label,value}] alebo chyba.
	 */
	public static function validate( int $service_id, array $answers, bool $admin ) {
		$out = array();
		foreach ( self::for_service( $service_id ) as $f ) {
			$raw = $answers[ $f['id'] ] ?? $answers[ (string) $f['id'] ] ?? '';
			if ( 'checkbox' === $f['type'] ) {
				$val   = array_values( array_intersect( array_map( 'sanitize_text_field', (array) $raw ), $f['options'] ) );
				$empty = ! $val;
				$val   = implode( ', ', $val );
			} else {
				$raw = is_array( $raw ) ? reset( $raw ) : $raw;
				$val = 'textarea' === $f['type'] ? sanitize_textarea_field( (string) $raw ) : sanitize_text_field( (string) $raw );
				if ( in_array( $f['type'], array( 'select', 'radio' ), true ) && '' !== $val && ! in_array( $val, $f['options'], true ) ) {
					$val = '';
				}
				if ( 'yesno' === $f['type'] && '' !== $val ) {
					$val = '1' === $val || 'Áno' === $val ? 'Áno' : 'Nie';
				}
				if ( 'confirm' === $f['type'] ) {
					$val = in_array( $val, array( '1', 'on', 'true', 'Áno' ), true ) ? 'Áno' : '';
				}
				if ( 'number' === $f['type'] && '' !== $val ) {
					$val = is_numeric( str_replace( ',', '.', $val ) ) ? str_replace( ',', '.', $val ) : '';
				}
				if ( 'date' === $f['type'] && '' !== $val && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $val ) ) {
					$val = '';
				}
				$empty = '' === $val;
			}
			if ( $f['required'] && $empty && ! $admin ) {
				/* translators: %s: field label. */
				return new \WP_Error( 'rzv_input', 'confirm' === $f['type'] ? sprintf( __( 'Confirmation required: %s', 'rezervacie' ), $f['label'] ) : sprintf( __( 'Please fill in: %s', 'rezervacie' ), $f['label'] ) );
			}
			// Overovacia otázka: iná než požadovaná odpoveď rezerváciu zastaví.
			if ( ! $admin && ! $empty && '' !== $f['expect'] && in_array( $f['type'], array( 'select', 'radio', 'yesno' ), true ) && $val !== $f['expect'] ) {
				return new \WP_Error( 'rzv_verify', $f['label'] . ' – ' . $f['fail'] );
			}
			if ( ! $empty ) {
				$out[] = array(
					'id'    => $f['id'],
					'label' => $f['label'],
					'value' => $val,
				);
			}
		}
		return $out;
	}
}
