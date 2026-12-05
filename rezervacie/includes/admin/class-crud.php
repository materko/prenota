<?php
/**
 * Jednoduchý CRUD pre tabuľky pluginu riadený definíciou polí.
 *
 * @package Rezervacie
 */

namespace Rezervacie\Admin;

use Rezervacie\Db;
use Rezervacie\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Jednoduchý CRUD pre tabuľky pluginu, riadený definíciou polí.
 *
 * Definícia (def): slug, table, title, singular, fields[], columns[], order, where, search[], cap, after_save(callable), row_actions(callable).
 * Pole: key, label, type (text|textarea|number|money|checkbox|select|multi|color|datetime|date|email|tel|url|hours|media|html),
 * options (array|callable), pivot [table, key, other], default, help, required, wide.
 */
class Crud {

	/**
	 * Definícia CRUD stránky (vrátane predvolených hodnôt).
	 *
	 * @var array<string,mixed>
	 */
	public array $d;

	/**
	 * Vytvorí CRUD zo zadanej definície a doplní predvolené hodnoty.
	 *
	 * @param array<string,mixed> $def Definícia stránky (slug, table, fields, columns, …).
	 */
	public function __construct( array $def ) {
		$this->d = $def + array(
			'order'    => 'id DESC',
			'where'    => '1=1',
			'search'   => array(),
			'per_page' => 50,
			'cap'      => 'rzv_manage',
			'can_add'  => true,
		);
	}

	/**
	 * Zloží adresu stránky tohto CRUD-u s ďalšími parametrami v URL.
	 *
	 * @param array<string,mixed> $args Parametre pridané do URL.
	 * @return string Adresa v administrácii.
	 */
	public function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . $this->d['slug'] ) );
	}

	/**
	 * Spracovanie POST / zmazania – volá sa na load-{page} (pred výstupom).
	 */
	public function handle(): void {
		global $wpdb;
		if ( ! current_user_can( $this->d['cap'] ) ) {
			return;
		}
		$t = Db::t( $this->d['table'] );

		if ( isset( $_GET['delete'] ) && check_admin_referer( 'rzv_del_' . $this->d['slug'] . '_' . (int) $_GET['delete'] ) ) {
			$id = (int) $_GET['delete'];
			$wpdb->delete( $t, array( 'id' => $id ) );
			foreach ( $this->d['fields'] as $f ) {
				if ( ! empty( $f['pivot'] ) ) {
					$wpdb->delete( Db::t( $f['pivot'][0] ), array( $f['pivot'][1] => $id ) );
				}
			}
			if ( ! empty( $this->d['after_delete'] ) ) {
				( $this->d['after_delete'] )( $id );
			}
			wp_safe_redirect( $this->url( array( 'msg' => 'deleted' ) ) );
			exit;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- iba rozpoznanie odoslaného formulára tejto stránky; nonce sa overuje hneď nižšie cez check_admin_referer().
		if ( 'POST' !== $method || empty( $_POST['rzv_crud'] ) || sanitize_text_field( wp_unslash( $_POST['rzv_crud'] ) ) !== $this->d['slug'] ) {
			return;
		}
		check_admin_referer( 'rzv_save_' . $this->d['slug'] );
		$id     = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		$data   = array();
		$pivots = array();
		$in     = wp_unslash( $_POST['f'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- každé pole sa sanitizuje podľa svojho typu v metóde sanitize().
		foreach ( $this->d['fields'] as $f ) {
			if ( ( $f['type'] ?? '' ) === 'html' || ! empty( $f['readonly'] ) ) {
				continue;
			}
			$v = $this->sanitize( $f, $in[ $f['key'] ] ?? null );
			if ( ! empty( $f['pivot'] ) ) {
				$pivots[] = array( $f['pivot'], (array) $v );
				continue;
			}
			$data[ $f['key'] ] = $v;
		}
		if ( ! empty( $this->d['before_save'] ) ) {
			$data = ( $this->d['before_save'] )( $data, $id, $in );
			if ( is_wp_error( $data ) ) {
				set_transient( 'rzv_crud_err_' . get_current_user_id(), $data->get_error_message(), 60 );
				wp_safe_redirect( $this->url( $id ? array( 'edit' => $id ) : array( 'new' => 1 ) ) );
				exit;
			}
		}
		if ( $id ) {
			$wpdb->update( $t, $data, array( 'id' => $id ) );
		} else {
			$wpdb->insert( $t, $data );
			$id = (int) $wpdb->insert_id;
		}
		foreach ( $pivots as [[$pt, $pk, $po], $ids] ) {
			Db::set_pivot( $pt, $pk, $id, $po, $ids );
		}
		if ( ! empty( $this->d['after_save'] ) ) {
			( $this->d['after_save'] )( $id, $data, $in );
		}
		wp_safe_redirect( $this->url( array( 'msg' => 'saved' ) + ( ! empty( $_POST['stay'] ) ? array( 'edit' => $id ) : array() ) ) );
		exit;
	}

	/**
	 * Očistí hodnotu poľa podľa jeho typu.
	 *
	 * @param array<string,mixed> $f Definícia poľa.
	 * @param mixed               $v Surová hodnota z formulára.
	 * @return mixed Očistená hodnota pripravená na uloženie do DB.
	 */
	private function sanitize( array $f, $v ) {
		switch ( $f['type'] ?? 'text' ) {
			case 'textarea':
				return sanitize_textarea_field( (string) $v );
			case 'number':
				return '' === $v || null === $v ? ( $f['nullable'] ?? false ? null : 0 ) : (int) $v;
			case 'money':
			case 'decimal':
				return round( (float) str_replace( ',', '.', (string) $v ), 2 );
			case 'checkbox':
				return $v ? 1 : 0;
			case 'select':
				return '' === $v || null === $v ? ( $f['nullable'] ?? false ? null : '' ) : sanitize_text_field( (string) $v );
			case 'multi':
				return array_map( 'intval', (array) $v );
			case 'color':
				return sanitize_hex_color( (string) $v ) ?: null;
			case 'email':
				return sanitize_email( (string) $v );
			case 'url':
			case 'media':
				return esc_url_raw( (string) $v );
			case 'datetime':
				$v = str_replace( 'T', ' ', (string) $v );
				return preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $v ) ? substr( $v, 0, 16 ) . ':00' : null;
			case 'date':
				return preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $v ) ? $v : null;
			case 'hours':
				return self::parse_hours( (array) $v );
			default:
				return sanitize_text_field( (string) $v );
		}
	}

	/**
	 * Vypíše stránku: formulár (úprava / nový záznam) alebo zoznam záznamov.
	 */
	public function render(): void {
		if ( ! current_user_can( $this->d['cap'] ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'rezervacie' ) );
		}
		echo '<div class="wrap rzv-admin">';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- voľba zobrazenia (formulár / zoznam), iba čítanie.
		if ( isset( $_GET['edit'] ) || isset( $_GET['new'] ) ) {
			$this->form( isset( $_GET['edit'] ) ? (int) $_GET['edit'] : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- ID upravovaného záznamu, iba čítanie.
		} else {
			$this->table();
		}
		echo '</div>';
	}

	/**
	 * Vypíše hlášky po uložení / zmazaní a chybu uloženú v transiente.
	 */
	private function notices(): void {
		$msg = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- iba zobrazenie hlášky.
		if ( 'saved' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'rezervacie' ) . '</p></div>';
		} elseif ( 'deleted' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Deleted.', 'rezervacie' ) . '</p></div>';
		}
		$err = get_transient( 'rzv_crud_err_' . get_current_user_id() );
		if ( $err ) {
			delete_transient( 'rzv_crud_err_' . get_current_user_id() );
			echo '<div class="notice notice-error"><p>' . esc_html( $err ) . '</p></div>';
		}
	}

	/**
	 * Vypíše zoznam záznamov s vyhľadávaním a stránkovaním.
	 */
	private function table(): void {
		global $wpdb;
		$t     = Db::t( $this->d['table'] );
		$where = $this->d['where'];
		$args  = array();
		$q     = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- hľadaný text, iba čítanie.
		if ( '' !== $q && $this->d['search'] ) {
			$like   = '%' . $wpdb->esc_like( $q ) . '%';
			$where .= ' AND (' . implode( ' OR ', array_map( fn( $c ) => "$c LIKE %s", $this->d['search'] ) ) . ')';
			$args   = array_fill( 0, count( $this->d['search'] ), $like );
		}
		$page   = max( 1, absint( wp_unslash( $_GET['paged'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- číslo strany, iba čítanie.
		$per    = (int) $this->d['per_page'];
		$offset = ( $page - 1 ) * $per;
		// Fragmenty $where a ORDER BY pochádzajú z pevnej definície v kóde (nie od používateľa); hodnoty idú cez zástupné znaky.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where a poradie sú z pevnej definície v kóde, hľadaný text ide cez %s, počet hodnôt sedí (tabuľka + hľadanie + limit + offset).
		$sql  = $wpdb->prepare( "SELECT * FROM %i WHERE $where ORDER BY {$this->d['order']} LIMIT %d OFFSET %d", array_merge( array( $t ), $args, array( $per, $offset ) ) );
		$rows = $wpdb->get_results( $sql, ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql je výsledok $wpdb->prepare() vyššie.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $where je z pevnej definície v kóde, hľadaný text ide cez %s.
		$csql  = $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE $where", array_merge( array( $t ), $args ) );
		$total = (int) $wpdb->get_var( $csql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $csql je výsledok $wpdb->prepare() vyššie.

		echo '<h1 class="wp-heading-inline">' . esc_html( $this->d['title'] ) . '</h1>';
		if ( $this->d['can_add'] ) {
			echo ' <a href="' . esc_url( $this->url( array( 'new' => 1 ) ) ) . '" class="page-title-action">' . esc_html__( 'Add', 'rezervacie' ) . '</a>';
		}
		if ( ! empty( $this->d['header_html'] ) ) {
			echo ( $this->d['header_html'] )(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- callback z pevnej definície v kóde vracia HTML s escapovanými časťami.
		}
		echo '<hr class="wp-header-end">';
		$this->notices();
		if ( ! empty( $this->d['intro'] ) ) {
			echo '<p class="description">' . wp_kses_post( $this->d['intro'] ) . '</p>';
		}
		if ( $this->d['search'] ) {
			echo '<form method="get" class="rzv-search"><input type="hidden" name="page" value="' . esc_attr( $this->d['slug'] ) . '">';
			echo '<input type="search" name="s" value="' . esc_attr( $q ) . '" placeholder="' . esc_attr__( 'Search…', 'rezervacie' ) . '"> <button class="button">' . esc_html__( 'Search', 'rezervacie' ) . '</button></form>';
		}
		echo '<table class="widefat striped rzv-table"><thead><tr>';
		foreach ( $this->d['columns'] as $label ) {
			echo '<th>' . esc_html( is_array( $label ) ? $label[0] : $label ) . '</th>';
		}
		echo '<th class="rzv-actions-col"></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="' . ( count( $this->d['columns'] ) + 1 ) . '">' . esc_html__( 'Nothing yet.', 'rezervacie' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			echo '<tr>';
			foreach ( $this->d['columns'] as $key => $label ) {
				$val = is_array( $label ) && isset( $label[1] ) ? ( $label[1] )( $r ) : esc_html( (string) ( $r[ $key ] ?? '' ) );
				echo '<td>' . $val . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $val je buď esc_html() alebo výstup callbacku stĺpca z pevnej definície v kóde (HTML s escapovanými časťami).
			}
			echo '<td class="rzv-actions-col">';
			if ( ! empty( $this->d['row_actions'] ) ) {
				echo ( $this->d['row_actions'] )( $r ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- callback z pevnej definície v kóde vracia HTML s escapovanými časťami.
			}
			echo '<a class="button button-small" href="' . esc_url( $this->url( array( 'edit' => $r['id'] ) ) ) . '">' . esc_html__( 'Edit', 'rezervacie' ) . '</a> ';
			echo '<a class="button button-small button-link-delete" onclick="return confirm(\'' . esc_js( __( 'Delete this?', 'rezervacie' ) ) . '\')" href="' . esc_url( wp_nonce_url( $this->url( array( 'delete' => $r['id'] ) ), 'rzv_del_' . $this->d['slug'] . '_' . $r['id'] ) ) . '">' . esc_html__( 'Delete', 'rezervacie' ) . '</a>';
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $total / $per );
		if ( $pages > 1 ) {
			$links = paginate_links(
				array(
					'base'    => add_query_arg( 'paged', '%#%' ),
					'format'  => '',
					'current' => $page,
					'total'   => $pages,
				)
			);
			echo '<div class="tablenav"><div class="tablenav-pages">' . $links . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links() vracia HTML escapovaný vo WordPresse.
		}
	}

	/**
	 * Vypíše formulár na úpravu alebo pridanie záznamu.
	 *
	 * @param int $id ID upravovaného záznamu (0 = nový záznam).
	 */
	private function form( int $id ): void {
		$row = $id ? Db::row( $this->d['table'], $id ) : array();
		if ( $id && ! $row ) {
			echo '<p>' . esc_html__( 'Record not found.', 'rezervacie' ) . '</p>';
			return;
		}
		/* translators: %s: record type, e.g. Staff member */
		$title = $id ? __( 'Edit: %s', 'rezervacie' ) : __( 'Add: %s', 'rezervacie' );
		echo '<h1>' . esc_html( sprintf( $title, $this->d['singular'] ) ) . '</h1>';
		$this->notices();
		echo '<p><a href="' . esc_url( $this->url() ) . '">&larr; ' . esc_html__( 'Back to list', 'rezervacie' ) . '</a></p>';
		echo '<form method="post" class="rzv-form">';
		wp_nonce_field( 'rzv_save_' . $this->d['slug'] );
		echo '<input type="hidden" name="rzv_crud" value="' . esc_attr( $this->d['slug'] ) . '"><input type="hidden" name="id" value="' . (int) $id . '">';
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $this->d['fields'] as $f ) {
			$val = $row[ $f['key'] ] ?? ( $f['default'] ?? '' );
			if ( ! empty( $f['pivot'] ) ) {
				$val = $id ? Db::pivot( $f['pivot'][0], $f['pivot'][1], $id, $f['pivot'][2] ) : ( $f['default'] ?? array() );
			}
			if ( ( $f['type'] ?? '' ) === 'html' ) {
				echo '<tr><th></th><td>' . ( $f['html'] )( $row ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- callback poľa typu html z pevnej definície v kóde vracia HTML s escapovanými časťami.
				continue;
			}
			echo '<tr><th scope="row"><label for="rzv-f-' . esc_attr( $f['key'] ) . '">' . esc_html( $f['label'] ) . ( ! empty( $f['required'] ) ? ' *' : '' ) . '</label></th><td>';
			$this->field( $f, $val );
			if ( ! empty( $f['help'] ) ) {
				echo '<p class="description">' . wp_kses_post( $f['help'] ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( ! empty( $this->d['form_after'] ) ) {
			echo ( $this->d['form_after'] )( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- callback z pevnej definície v kóde vracia HTML s escapovanými časťami.
		}
		echo '<p class="submit"><button class="button button-primary">' . esc_html__( 'Save', 'rezervacie' ) . '</button> <button class="button" name="stay" value="1">' . esc_html__( 'Save and continue', 'rezervacie' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * Vypíše vstupný prvok poľa podľa jeho typu.
	 *
	 * @param array<string,mixed> $f   Definícia poľa.
	 * @param mixed               $val Aktuálna hodnota poľa.
	 */
	private function field( array $f, $val ): void {
		$name = 'f[' . $f['key'] . ']';
		$id   = 'rzv-f-' . $f['key'];
		$req  = ! empty( $f['required'] ) ? ' required' : '';
		$opts = $f['options'] ?? array();
		if ( is_callable( $opts ) ) {
			$opts = $opts();
		}
		switch ( $f['type'] ?? 'text' ) {
			case 'textarea':
				printf( '<textarea id="%s" name="%s" rows="%d" class="large-text"%s>%s</textarea>', esc_attr( $id ), esc_attr( $name ), (int) ( $f['rows'] ?? 4 ), esc_attr( $req ), esc_textarea( (string) $val ) );
				break;
			case 'number':
				printf( '<input type="number" id="%s" name="%s" value="%s" class="small-text" step="%s" min="%s"%s>%s', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $val ), esc_attr( $f['step'] ?? '1' ), esc_attr( $f['min'] ?? '' ), esc_attr( $req ), isset( $f['suffix'] ) ? ' ' . esc_html( $f['suffix'] ) : '' );
				break;
			case 'decimal':
				printf( '<input type="number" id="%s" name="%s" value="%s" class="small-text" step="0.01" min="0"%s>', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $val ), esc_attr( $req ) );
				break;
			case 'money':
				printf( '<input type="number" id="%s" name="%s" value="%s" class="small-text" step="0.01" min="0"%s> %s', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $val ), esc_attr( $req ), esc_html( Settings::get( 'currency' ) ) );
				break;
			case 'checkbox':
				printf( '<label><input type="checkbox" id="%s" name="%s" value="1"%s> %s</label>', esc_attr( $id ), esc_attr( $name ), checked( (bool) $val, true, false ), esc_html( $f['cb_label'] ?? __( 'Yes', 'rezervacie' ) ) );
				break;
			case 'select':
				printf( '<select id="%s" name="%s"%s>', esc_attr( $id ), esc_attr( $name ), esc_attr( $req ) );
				if ( ! empty( $f['nullable'] ) ) {
					echo '<option value="">' . esc_html__( '— none selected —', 'rezervacie' ) . '</option>';
				}
				foreach ( $opts as $k => $l ) {
					printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $k ), selected( (string) $val, (string) $k, false ), esc_html( $l ) );
				}
				echo '</select>';
				break;
			case 'multi':
				echo '<div class="rzv-multi">';
				if ( ! $opts ) {
					echo '<em>' . esc_html__( 'Nothing to select yet.', 'rezervacie' ) . '</em>';
				}
				foreach ( $opts as $k => $l ) {
					printf( '<label><input type="checkbox" name="%s[]" value="%s"%s> %s</label>', esc_attr( $name ), esc_attr( (string) $k ), checked( in_array( (int) $k, (array) $val, true ), true, false ), esc_html( $l ) );
				}
				echo '</div>';
				break;
			case 'color':
				printf( '<input type="color" id="%s" name="%s" value="%s">', esc_attr( $id ), esc_attr( $name ), esc_attr( $val ?: '#c2185b' ) );
				break;
			case 'datetime':
				printf( '<input type="datetime-local" id="%s" name="%s" value="%s"%s>', esc_attr( $id ), esc_attr( $name ), esc_attr( $val ? str_replace( ' ', 'T', substr( (string) $val, 0, 16 ) ) : '' ), esc_attr( $req ) );
				break;
			case 'date':
				printf( '<input type="date" id="%s" name="%s" value="%s"%s>', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $val ), esc_attr( $req ) );
				break;
			case 'hours':
				self::hours_editor( $name, $val );
				break;
			case 'media':
				printf( '<input type="url" id="%s" name="%s" value="%s" class="regular-text rzv-media-input"> <button type="button" class="button rzv-media-btn" data-target="%s">%s</button>', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $val ), esc_attr( $id ), esc_html__( 'Select', 'rezervacie' ) );
				break;
			default:
				$type = in_array( $f['type'] ?? 'text', array( 'email', 'tel', 'url' ), true ) ? $f['type'] : 'text';
				printf( '<input type="%s" id="%s" name="%s" value="%s" class="regular-text"%s>', esc_attr( $type ), esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $val ), esc_attr( $req ) );
		}
	}

	/* ---------- pracovný čas ---------- */

	/**
	 * Popisy hodnôt (DAYS) v jazyku používateľa.
	 *
	 * @return array<int|string,string>
	 */
	public static function days(): array {
		return array(
			1 => __( 'Monday', 'rezervacie' ),
			2 => __( 'Tuesday', 'rezervacie' ),
			3 => __( 'Wednesday', 'rezervacie' ),
			4 => __( 'Thursday', 'rezervacie' ),
			5 => __( 'Friday', 'rezervacie' ),
			6 => __( 'Saturday', 'rezervacie' ),
			7 => __( 'Sunday', 'rezervacie' ),
		);
	}

	/**
	 * Vypíše editor pracovného času (týždeň po dňoch s intervalmi).
	 *
	 * @param string $name        Základ názvu vstupných polí (napr. f[hours]).
	 * @param mixed  $val         JSON {custom:bool, days:{1:{open,intervals}}} pri pracovníkovi, alebo pole dní pri prevádzke.
	 * @param bool   $with_custom Či zobraziť prepínač vlastného pracovného času (pracovník) alebo nie (prevádzka).
	 */
	public static function hours_editor( string $name, $val, bool $with_custom = true ): void {
		$data   = is_array( $val ) ? $val : ( json_decode( (string) $val, true ) ?: array() );
		$custom = $with_custom ? ! empty( $data['custom'] ) : true;
		$days   = $data['days'] ?? ( $with_custom ? Settings::get( 'hours' ) : $data );
		echo '<div class="rzv-hours">';
		if ( $with_custom ) {
			printf( '<p><label><input type="checkbox" name="%s[custom]" value="1" class="rzv-hours-custom"%s> %s</label></p>', esc_attr( $name ), checked( $custom, true, false ), esc_html__( 'Custom hours (otherwise the business hours apply)', 'rezervacie' ) );
		}
		echo '<table class="rzv-hours-table' . ( $custom ? '' : ' is-disabled' ) . '">';
		foreach ( self::days() as $n => $label ) {
			$d  = $days[ $n ] ?? $days[ (string) $n ] ?? array(
				'open'      => false,
				'intervals' => array(),
			);
			$iv = implode( ', ', array_map( fn( $i ) => $i[0] . '-' . $i[1], $d['intervals'] ?? array() ) );
			printf(
				'<tr><th>%s</th><td><label><input type="checkbox" name="%s[days][%d][open]" value="1"%s> %s</label></td><td><input type="text" name="%s[days][%d][intervals]" value="%s" placeholder="09:00-12:00, 13:00-17:00" class="regular-text"></td></tr>',
				esc_html( $label ),
				esc_attr( $name ),
				(int) $n,
				checked( ! empty( $d['open'] ), true, false ),
				esc_html__( 'open', 'rezervacie' ),
				esc_attr( $name ),
				(int) $n,
				esc_attr( $iv ?: '09:00-17:00' )
			);
		}
		echo '</table><p class="description">' . esc_html__( 'Separate multiple intervals with a comma (e.g. a lunch break). Format HH:MM-HH:MM.', 'rezervacie' ) . '</p></div>';
	}

	/**
	 * Prevedie vstup z hours_editor na JSON pracovného času (pracovník).
	 *
	 * @param array<string,mixed> $v Odoslané hodnoty editora (custom, days).
	 * @return string JSON s kľúčmi custom a days.
	 */
	public static function parse_hours( array $v ): string {
		return wp_json_encode(
			array(
				'custom' => ! empty( $v['custom'] ),
				'days'   => self::parse_days( $v['days'] ?? array() ),
			)
		);
	}

	/**
	 * Prevedie odoslané dni z editora pracovného času na pole dní s intervalmi.
	 *
	 * @param array<int|string,mixed> $days Odoslané dni (1–7) s kľúčmi open a intervals.
	 * @return array<int,array{open:bool,intervals:array<int,array{0:string,1:string}>}> Dni 1–7: otvorené a zoznam intervalov [od, do].
	 */
	public static function parse_days( array $days ): array {
		$out = array();
		foreach ( self::days() as $n => $_ ) {
			$d         = $days[ $n ] ?? array();
			$intervals = array();
			foreach ( preg_split( '/[,;]+/', (string) ( $d['intervals'] ?? '' ) ) as $part ) {
				if ( preg_match( '/(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})/', $part, $m ) ) {
					$a = sprintf( '%02d:%s', $m[1], $m[2] );
					$b = sprintf( '%02d:%s', $m[3], $m[4] );
					if ( $b > $a ) {
						$intervals[] = array( $a, $b );
					}
				}
			}
			$out[ $n ] = array(
				'open'      => ! empty( $d['open'] ) && $intervals,
				'intervals' => $intervals,
			);
		}
		return $out;
	}
}
