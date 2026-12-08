<?php
/**
 * - F8d: snímok obrazoviek zľavových kódov, poukážok a platieb na porovnanie pred a po (wp eval-file, výstup JSON).
 * - Všetko beží v transakcii START TRANSACTION a ROLLBACK, testovacia databáza ostane bez zmeny.
 * - V transakcii zmaže riadky obchodných tabuliek a vloží vlastné služby, zákazníka, rezerváciu a platby.
 * - E-maily zachytí filter pre_wp_mail a zapíše len príjemcu a predmet.
 * - Bez trás REST /admin/crud volá starý Crud a Commerce cez $_GET a $_POST s nonce.
 * - S trasami REST volá rest_do_request a z odpovedí zostaví rovnaký tvar ako zo starého HTML.
 * - Bunky zoznamu, akcie, hodnoty formulára a stránku platieb číta v starom režime z HTML.
 * - ID sú relatívne k začiatku testu, časy, tokeny a vygenerované kódy sú zamaskované.
 *
 * @package Rezervacie
 */

// phpcs:ignoreFile -- testovací skript pre wp eval-file.

wp_set_current_user( 1 );
global $wpdb;
$routes = rest_get_server()->get_routes();
$rest   = isset( $routes['/rzv/v1/admin/crud/(?P<slug>[a-z0-9-]+)'] );
$out    = array( 'mode' => $rest ? 'rest' : 'php' );
$t0     = time();

$tbl    = fn( string $t ): string => $wpdb->prefix . 'rzv_' . $t;
$tables = array( 'services', 'customers', 'bookings', 'coupons', 'coupon_service', 'voucher_types', 'vouchers', 'voucher_uses', 'payments' );
$slugs  = array(
	'rzv-coupons'       => 'coupons',
	'rzv-voucher-types' => 'voucher_types',
	'rzv-vouchers'      => 'vouchers',
);
$fk     = array(
	'coupon_id'   => 'coupons',
	'service_id'  => 'services',
	'type_id'     => 'voucher_types',
	'voucher_id'  => 'vouchers',
	'booking_id'  => 'bookings',
	'customer_id' => 'customers',
);
// Polia formulára s ID inej tabuľky (hodnoty a možnosti).
$field_fk = array(
	'services'   => 'services',
	'service_id' => 'services',
	'type_id'    => 'voucher_types',
);

$mails = array();
add_filter(
	'pre_wp_mail',
	function ( $none, $atts ) use ( &$mails ) {
		$mails[] = array(
			'to'      => $atts['to'],
			'subject' => $atts['subject'],
		);
		return true;
	},
	10,
	2
);

/* ---------- pomocné funkcie HTML ---------- */

$ws   = fn( string $s ): string => trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
$dom  = function ( string $html ): array {
	$d = new DOMDocument();
	libxml_use_internal_errors( true );
	$d->loadHTML( '<html><head><meta charset="utf-8"></head><body><div id="f15root">' . $html . '</div></body></html>' );
	libxml_clear_errors();
	return array( $d, new DOMXPath( $d ) );
};
$inner = function ( DOMNode $n ) use ( $ws ): string {
	$h = '';
	foreach ( $n->childNodes as $c ) {
		$h .= $n->ownerDocument->saveHTML( $c );
	}
	return $ws( $h );
};
$html = function ( string $h ) use ( $dom, $inner ): string {
	if ( '' === trim( $h ) ) {
		return '';
	}
	[ , $x ] = $dom( $h );
	return $inner( $x->query( '//div[@id="f15root"]' )->item( 0 ) );
};
$text = fn( ?DOMNode $n ): string => $n ? $ws( $n->textContent ) : '';

/* ---------- relatívne ID ---------- */

$base = array();
foreach ( $tables as $t ) {
	if ( 'coupon_service' !== $t ) {
		$base[ $t ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $tbl( $t ) ) ) - 1;
	}
}
$rel     = function ( string $t, $id ) use ( &$base ) {
	if ( null === $id || '' === $id || 0 === (int) $id ) {
		return $id;
	}
	return (int) $id - $base[ $t ];
};
$B1      = 0;
$relhtml = function ( string $s ) use ( $rel, &$B1 ): string {
	$s = (string) preg_replace_callback(
		'/(page=rzv-(bookings|vouchers)&(?:amp;)?edit=)(\d+)/',
		fn( $m ) => $m[1] . '{' . $m[2] . ':' . $rel( $m[2], $m[3] ) . '}',
		$s
	);
	return (string) preg_replace_callback(
		'/#(\d+)/',
		fn( $m ) => (int) $m[1] === $B1 ? '#{bookings:' . $rel( 'bookings', $m[1] ) . '}' : $m[0],
		$s
	);
};
$dbrow   = function ( string $t, ?array $r ) use ( $rel, $fk ) {
	if ( ! $r ) {
		return null;
	}
	foreach ( $r as $k => $v ) {
		if ( in_array( $k, array( 'created_at', 'activated_at', 'paid_at', 'token', 'updated_at' ), true ) ) {
			$r[ $k ] = null === $v ? null : 'MASK';
		} elseif ( 'id' === $k ) {
			$r[ $k ] = $rel( $t, $v );
		} elseif ( isset( $fk[ $k ] ) ) {
			$r[ $k ] = $rel( $fk[ $k ], $v );
		}
	}
	return $r;
};
$record  = function ( string $t, int $id ) use ( $wpdb, $tbl, $dbrow, $rel ) {
	$r = $dbrow( $t, $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $tbl( $t ) . ' WHERE id = %d', $id ), ARRAY_A ) );
	if ( $r && 'coupons' === $t ) {
		$r['_services'] = array_map( fn( $s ) => $rel( 'services', $s ), $wpdb->get_col( $wpdb->prepare( 'SELECT service_id FROM ' . $tbl( 'coupon_service' ) . ' WHERE coupon_id = %d ORDER BY service_id', $id ) ) );
	}
	return $r;
};
$dump    = function ( string $t ) use ( $wpdb, $tbl, $dbrow, $rel ) {
	if ( 'coupon_service' === $t ) {
		return array_map(
			fn( $r ) => array( $rel( 'coupons', $r['coupon_id'] ), $rel( 'services', $r['service_id'] ) ),
			$wpdb->get_results( 'SELECT * FROM ' . $tbl( $t ) . ' ORDER BY coupon_id, service_id', ARRAY_A )
		);
	}
	return array_map( fn( $r ) => $dbrow( $t, $r ), $wpdb->get_results( 'SELECT * FROM ' . $tbl( $t ) . ' ORDER BY id', ARRAY_A ) );
};

/* ---------- volania starého PHP a REST ---------- */

$catch = function ( callable $fn ) {
	$stop = function ( $loc ) {
		throw new RuntimeException( 'f15-redirect:' . $loc );
	};
	add_filter( 'wp_redirect', $stop );
	try {
		$fn();
	} catch ( RuntimeException $e ) {
		if ( 0 !== strpos( $e->getMessage(), 'f15-redirect:' ) ) {
			throw $e;
		}
	} finally {
		remove_filter( 'wp_redirect', $stop );
	}
};
$call  = function ( string $method, string $path, array $query = array(), ?array $body = null ): array {
	$req = new WP_REST_Request( $method, '/rzv/v1' . $path );
	if ( $query ) {
		$req->set_query_params( $query );
	}
	if ( null !== $body ) {
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( $body ) );
	}
	$res = rest_do_request( $req );
	return array( $res->get_status(), $res->get_data() );
};
$crud  = fn( string $slug ) => Rezervacie\Admin\Admin::cruds()[ $slug ];
$reset = function () {
	$_GET                      = array();
	$_POST                     = array();
	$_REQUEST                  = array();
	$_SERVER['REQUEST_METHOD'] = 'GET';
};

/** Možnosť alebo hodnota poľa s ID inej tabuľky na relatívne ID. */
$relopt = function ( string $key, $v ) use ( $field_fk, $rel ) {
	return isset( $field_fk[ $key ] ) && '' !== (string) $v ? (string) $rel( $field_fk[ $key ], $v ) : $v;
};

/** Uloží záznam a vráti výsledok s uloženým riadkom. */
$save = function ( string $slug, int $id, array $values ) use ( $rest, $call, $crud, $catch, $reset, $slugs, $wpdb, $tbl, $record, $rel, $relopt ): array {
	$t = $slugs[ $slug ];
	if ( $rest ) {
		[ $st, $data ] = $call( 'POST', '/admin/crud/' . $slug . '/save', array(), array( 'id' => $id, 'values' => $values, 'stay' => false ) );
		$err           = 200 === $st ? null : (string) $data['message'];
		$new           = 200 === $st ? (int) $data['id'] : 0;
	} else {
		$reset();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = wp_slash(
			array(
				'rzv_crud' => $slug,
				'id'       => (string) $id,
				'f'        => $values,
			)
		);
		$_REQUEST['_wpnonce']      = wp_create_nonce( 'rzv_save_' . $slug );
		$catch( fn() => $crud( $slug )->handle() );
		$reset();
		$err = get_transient( 'rzv_crud_err_1' ) ?: null;
		delete_transient( 'rzv_crud_err_1' );
		$new = $err ? 0 : ( $id ?: (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . $tbl( $t ) ) );
	}
	$echo = array();
	foreach ( $values as $k => $v ) {
		$echo[ $k ] = is_array( $v ) ? array_map( fn( $x ) => $relopt( $k, $x ), $v ) : $relopt( $k, $v );
	}
	return array(
		'id'     => $rel( $t, $id ),
		'values' => $echo,
		'error'  => $err,
		'row'    => $new ? $record( $t, $new ) : null,
		'_abs'   => $new,
	);
};

/** Zmaže záznam. */
$delete = function ( string $slug, int $id ) use ( $rest, $call, $crud, $catch, $reset ) {
	if ( $rest ) {
		[ $st, $data ] = $call( 'POST', '/admin/crud/' . $slug . '/delete', array(), array( 'id' => $id ) );
		return array( $st, $data );
	}
	$reset();
	$_GET                 = array(
		'page'   => $slug,
		'delete' => (string) $id,
	);
	$_REQUEST             = $_GET;
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'rzv_del_' . $slug . '_' . $id );
	$catch( fn() => $crud( $slug )->handle() );
	$reset();
	return array( 200, array( 'deleted' => true ) );
};

/** Akcia nad poukážkou (paid, send). */
$voucher_op = function ( int $id, string $op ) use ( $rest, $call, $catch, $reset ) {
	if ( $rest ) {
		return $call( 'POST', '/admin/crud/rzv-vouchers/action', array(), array( 'id' => $id, 'op' => $op ) )[0];
	}
	$reset();
	$_GET                 = array(
		'id' => (string) $id,
		'do' => $op,
	);
	$_REQUEST             = $_GET;
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'rzv_voucher_' . $id );
	$catch( array( Rezervacie\Admin\Commerce::class, 'voucher_action' ) );
	$reset();
	return 200;
};

/** Označí platbu ako prijatú. */
$payment_paid = function ( int $id ) use ( $rest, $call, $catch, $reset ) {
	if ( $rest ) {
		return $call( 'POST', '/admin/payments/' . $id . '/paid', array(), array() )[0];
	}
	$reset();
	$_GET                 = array( 'id' => (string) $id );
	$_REQUEST             = $_GET;
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'rzv_payment_' . $id );
	$catch( array( Rezervacie\Admin\Commerce::class, 'payment_paid' ) );
	$reset();
	return 200;
};

/** Vykreslí starú obrazovku CRUD s parametrami $get. */
$render = function ( string $slug, array $get ) use ( $crud, $reset ): string {
	$reset();
	$_GET     = array( 'page' => $slug ) + $get;
	$_REQUEST = $_GET;
	ob_start();
	$crud( $slug )->render();
	$h = (string) ob_get_clean();
	$reset();
	return $h;
};

/** Akcia riadku v jednotnom tvare. */
$action = fn( array $a ): array => array_filter(
	array(
		'label'   => $a['label'] ?? null,
		'op'      => $a['op'] ?? null,
		'confirm' => $a['confirm'] ?? null,
		'href'    => $a['href'] ?? null,
		'target'  => $a['target'] ?? null,
	),
	fn( $v ) => null !== $v && '' !== $v
);

/** Zoznam záznamov v jednotnom tvare. */
$list = function ( string $slug, array $get ) use ( $rest, $call, $render, $dom, $inner, $html, $text, $relhtml, $rel, $slugs, $action ): array {
	$t = $slugs[ $slug ];
	if ( $rest ) {
		[ $st, $d ] = $call( 'GET', '/admin/crud/' . $slug, $get );
		if ( 200 !== $st ) {
			return array( 'status' => $st, 'error' => $d );
		}
		$rows = array();
		foreach ( $d['rows'] as $r ) {
			$rows[] = array(
				'id'      => $rel( $t, $r['id'] ),
				'cells'   => array_map( fn( $c ) => $relhtml( $html( (string) $c ) ), $r['cells'] ),
				'actions' => array_map( $action, $r['actions'] ),
			);
		}
		return array(
			'title'       => $d['title'],
			'can_add'     => $d['can_add'],
			'header_html' => $html( (string) $d['header_html'] ),
			'intro'       => $html( (string) $d['intro'] ),
			'search'      => $d['search'],
			'q'           => $d['q'],
			'columns'     => $d['columns'],
			'rows'        => $rows,
			'page'        => $d['page'],
			'pages'       => max( 1, $d['pages'] ),
		);
	}
	[ $doc, $x ] = $dom( $render( $slug, $get ) );
	$wrap        = $x->query( '//div[contains(@class,"wrap")]' )->item( 0 );
	$can_add     = false;
	$header      = '';
	foreach ( $x->query( './/a[contains(@class,"page-title-action")]', $wrap ) as $a ) {
		if ( ! $can_add && '' === $header && false !== strpos( $a->getAttribute( 'href' ), 'new=1' ) ) {
			$can_add = true;
			continue;
		}
		$header .= ' ' . $doc->saveHTML( $a );
	}
	$intro   = $x->query( './p[contains(@class,"description")]', $wrap )->item( 0 );
	$search  = $x->query( './/form[contains(@class,"rzv-search")]', $wrap )->item( 0 );
	$columns = array();
	foreach ( $x->query( './/table[contains(@class,"rzv-table")]/thead/tr/th', $wrap ) as $th ) {
		if ( false === strpos( $th->getAttribute( 'class' ), 'rzv-actions-col' ) ) {
			$columns[] = $text( $th );
		}
	}
	$rows = array();
	foreach ( $x->query( './/table[contains(@class,"rzv-table")]/tbody/tr', $wrap ) as $tr ) {
		$tds = $x->query( './td', $tr );
		if ( 1 === $tds->length && $tds->item( 0 )->hasAttribute( 'colspan' ) ) {
			continue;
		}
		$cells = array();
		for ( $i = 0; $i < $tds->length - 1; $i++ ) {
			$cells[] = $relhtml( $html( $inner( $tds->item( $i ) ) ) );
		}
		$id      = 0;
		$actions = array();
		$std     = array();
		foreach ( $x->query( './/a', $tds->item( $tds->length - 1 ) ) as $a ) {
			$href  = $a->getAttribute( 'href' );
			$label = $text( $a );
			if ( false !== strpos( $a->getAttribute( 'class' ), 'button-link-delete' ) ) {
				$std[] = preg_match( '/[?&]delete=(\d+)&_wpnonce=/', $href ) && __( 'Delete', 'rezervacie' ) === $label ? 'delete' : 'delete?';
				continue;
			}
			if ( false === strpos( $href, 'admin-post.php' ) && preg_match( '/[?&]edit=(\d+)/', $href, $m ) && __( 'Edit', 'rezervacie' ) === $label ) {
				$id    = (int) $m[1];
				$std[] = 'edit';
				continue;
			}
			$item = array( 'label' => $label );
			if ( false !== strpos( $href, 'admin-post.php' ) ) {
				parse_str( (string) wp_parse_url( $href, PHP_URL_QUERY ), $qv );
				$item['op'] = $qv['do'];
				if ( preg_match( "/confirm\\('(.*)'\\)/s", $a->getAttribute( 'onclick' ), $m ) ) {
					$item['confirm'] = stripslashes( $m[1] );
				}
			} else {
				$item['href']   = $href;
				$item['target'] = $a->getAttribute( 'target' );
			}
			$actions[] = $action( $item );
		}
		if ( array( 'edit', 'delete' ) !== $std ) {
			$actions[] = array( 'label' => 'F15: chýba Upraviť/Zmazať ' . implode( ',', $std ) );
		}
		$rows[] = array(
			'id'      => $rel( $t, $id ),
			'cells'   => $cells,
			'actions' => $actions,
		);
	}
	$page  = max( 1, (int) ( $get['paged'] ?? 1 ) );
	$pages = 1;
	$nav   = $x->query( './/div[contains(@class,"tablenav-pages")]', $wrap )->item( 0 );
	if ( $nav ) {
		$cur  = $x->query( './/span[contains(@class,"current")]', $nav )->item( 0 );
		$page = $cur ? (int) $text( $cur ) : $page;
		foreach ( $x->query( './/*[contains(@class,"page-numbers")]', $nav ) as $pn ) {
			$pages = max( $pages, (int) $text( $pn ) );
		}
	}
	return array(
		'title'       => $text( $x->query( './/h1', $wrap )->item( 0 ) ),
		'can_add'     => $can_add,
		'header_html' => $html( $header ),
		'intro'       => $intro ? $html( $inner( $intro ) ) : '',
		'search'      => null !== $search,
		'q'           => $search ? $x->query( './/input[@name="s"]', $search )->item( 0 )->getAttribute( 'value' ) : (string) ( $get['s'] ?? '' ),
		'columns'     => $columns,
		'rows'        => $rows,
		'page'        => $page,
		'pages'       => $pages,
	);
};

/** Formulár v jednotnom tvare. */
$form = function ( string $slug, int $id ) use ( $rest, $call, $render, $dom, $inner, $html, $text, $ws, $relhtml, $relopt ): array {
	if ( $rest ) {
		[ $st, $d ] = $call( 'GET', '/admin/crud/' . $slug . '/form', array( 'id' => $id ) );
		if ( 200 !== $st ) {
			return array( 'status' => $st, 'error' => $d );
		}
		if ( $d['not_found'] ) {
			return array( 'not_found' => true );
		}
		$fields = array();
		foreach ( $d['fields'] as $f ) {
			$type = $f['type'] ?? 'text';
			if ( 'html' === $type ) {
				$fields[] = array(
					'control' => 'html',
					'html'    => $relhtml( $html( (string) ( $d['html'][ $f['key'] ] ?? '' ) ) ),
				);
				continue;
			}
			$val  = $d['values'][ $f['key'] ] ?? '';
			$opts = array_map( fn( $o ) => array( (string) $o[0], (string) $o[1] ), $f['options'] ?? array() );
			$rec  = array(
				'key'      => $f['key'],
				'label'    => $f['label'],
				'required' => ! empty( $f['required'] ),
			);
			switch ( $type ) {
				case 'textarea':
					$rec += array(
						'control' => 'textarea',
						'rows'    => (string) ( $f['rows'] ?? 4 ),
						'value'   => (string) $val,
					);
					break;
				case 'number':
				case 'decimal':
				case 'money':
					$num  = 'number' === $type;
					$rec += array(
						'control' => 'input:number',
						'step'    => $num ? (string) ( $f['step'] ?? '1' ) : '0.01',
						'min'     => $num ? (string) ( $f['min'] ?? '' ) : '0',
						'suffix'  => $ws( 'money' === $type ? (string) $f['currency'] : (string) ( $f['suffix'] ?? '' ) ),
						'value'   => (string) $val,
					);
					break;
				case 'checkbox':
					$rec += array(
						'control'  => 'checkbox',
						'cb_label' => $f['cb_label'],
						'value'    => (bool) $val,
					);
					break;
				case 'select':
					$sel = null;
					foreach ( $opts as $o ) {
						if ( (string) $val === $o[0] ) {
							$sel = $o[0];
						}
					}
					$rec += array(
						'control' => 'select',
						'options' => array_merge( ! empty( $f['nullable'] ) ? array( array( '', __( '— none selected —', 'rezervacie' ) ) ) : array(), $opts ),
						'value'   => $sel,
					);
					break;
				case 'multi':
					$rec += array(
						'control' => 'multi',
						'options' => $opts,
						'value'   => array_values( array_map( fn( $o ) => $o[0], array_filter( $opts, fn( $o ) => in_array( (int) $o[0], (array) $val, true ) ) ) ),
					);
					break;
				case 'color':
					$rec += array(
						'control' => 'input:color',
						'value'   => (string) ( $val ?: '#c2185b' ),
					);
					break;
				case 'media':
					$rec += array(
						'control' => 'media',
						'value'   => (string) $val,
					);
					break;
				case 'date':
				case 'email':
				case 'tel':
				case 'url':
					$rec += array(
						'control' => 'input:' . $type,
						'value'   => (string) $val,
					);
					break;
				default:
					$rec += array(
						'control' => 'input:text',
						'value'   => (string) $val,
					);
			}
			$rec['help'] = $html( (string) ( $f['help'] ?? '' ) );
			$fields[]    = $rec;
		}
		$res = array(
			'title'      => $d['title'],
			'fields'     => $fields,
			'form_after' => $html( (string) $d['form_after'] ),
		);
	} else {
		[ $doc, $x ] = $dom( $render( $slug, $id ? array( 'edit' => (string) $id ) : array( 'new' => '1' ) ) );
		$wrap        = $x->query( '//div[contains(@class,"wrap")]' )->item( 0 );
		$h1          = $x->query( './/h1', $wrap )->item( 0 );
		if ( ! $h1 ) {
			return __( 'Record not found.', 'rezervacie' ) === $text( $x->query( './p', $wrap )->item( 0 ) ) ? array( 'not_found' => true ) : array( 'error' => $inner( $wrap ) );
		}
		$fields = array();
		foreach ( $x->query( './/form[contains(@class,"rzv-form")]/table[contains(@class,"form-table")]/tbody/tr', $wrap ) as $tr ) {
			$td    = $x->query( './td', $tr )->item( 0 );
			$label = $x->query( './th//label', $tr )->item( 0 );
			if ( ! $label ) {
				$fields[] = array(
					'control' => 'html',
					'html'    => $relhtml( $html( $inner( $td ) ) ),
				);
				continue;
			}
			$key  = substr( $label->getAttribute( 'for' ), 6 );
			$name = 'f[' . $key . ']';
			$lt   = $text( $label );
			$req  = ' *' === substr( $lt, -2 );
			$rec  = array(
				'key'      => $key,
				'label'    => $req ? substr( $lt, 0, -2 ) : $lt,
				'required' => $req,
			);
			$ta   = $x->query( './/textarea[@name="' . $name . '"]', $td )->item( 0 );
			$sel  = $x->query( './/select[@name="' . $name . '"]', $td )->item( 0 );
			$mul  = $x->query( './/input[@name="' . $name . '[]"]', $td );
			$inp  = $x->query( './/input[@name="' . $name . '"]', $td )->item( 0 );
			if ( $ta ) {
				$rec += array(
					'control' => 'textarea',
					'rows'    => $ta->getAttribute( 'rows' ),
					'value'   => $ta->textContent,
				);
			} elseif ( $sel ) {
				$opts = array();
				$v    = null;
				foreach ( $x->query( './option', $sel ) as $o ) {
					$opts[] = array( $o->getAttribute( 'value' ), $text( $o ) );
					if ( $o->hasAttribute( 'selected' ) ) {
						$v = $o->getAttribute( 'value' );
					}
				}
				$rec += array(
					'control' => 'select',
					'options' => $opts,
					'value'   => $v,
				);
			} elseif ( $mul->length || $x->query( './/div[contains(@class,"rzv-multi")]', $td )->length ) {
				$opts = array();
				$v    = array();
				foreach ( $mul as $o ) {
					$opts[] = array( $o->getAttribute( 'value' ), $text( $o->parentNode ) );
					if ( $o->hasAttribute( 'checked' ) ) {
						$v[] = $o->getAttribute( 'value' );
					}
				}
				$rec += array(
					'control' => 'multi',
					'options' => $opts,
					'value'   => $v,
				);
			} elseif ( $inp && 'checkbox' === $inp->getAttribute( 'type' ) ) {
				$rec += array(
					'control'  => 'checkbox',
					'cb_label' => $text( $inp->parentNode ),
					'value'    => $inp->hasAttribute( 'checked' ),
				);
			} elseif ( $inp ) {
				$type = $inp->getAttribute( 'type' );
				if ( false !== strpos( $inp->getAttribute( 'class' ), 'rzv-media-input' ) ) {
					$rec['control'] = 'media';
				} else {
					$rec['control'] = 'input:' . $type;
				}
				if ( 'number' === $type ) {
					$suffix = '';
					foreach ( $td->childNodes as $c ) {
						if ( XML_TEXT_NODE === $c->nodeType ) {
							$suffix .= $c->textContent;
						}
					}
					$rec += array(
						'step'   => $inp->getAttribute( 'step' ),
						'min'    => $inp->getAttribute( 'min' ),
						'suffix' => $ws( $suffix ),
					);
				}
				$rec['value'] = $inp->getAttribute( 'value' );
			} else {
				$rec['control'] = 'F15: neznámy prvok ' . $inner( $td );
			}
			$help        = $x->query( './p[contains(@class,"description")]', $td )->item( 0 );
			$rec['help'] = $help ? $html( $inner( $help ) ) : '';
			$fields[]    = $rec;
		}
		$after = '';
		$form  = $x->query( './/form[contains(@class,"rzv-form")]', $wrap )->item( 0 );
		$seen  = false;
		foreach ( $form->childNodes as $c ) {
			if ( $c instanceof DOMElement && 'table' === $c->tagName ) {
				$seen = true;
				continue;
			}
			if ( $seen && ! ( $c instanceof DOMElement && 'p' === $c->tagName && false !== strpos( $c->getAttribute( 'class' ), 'submit' ) ) ) {
				$after .= $doc->saveHTML( $c );
			}
			if ( $c instanceof DOMElement && 'p' === $c->tagName && false !== strpos( $c->getAttribute( 'class' ), 'submit' ) ) {
				$seen = false;
			}
		}
		$res = array(
			'title'      => $text( $h1 ),
			'fields'     => $fields,
			'form_after' => $html( $after ),
		);
	}
	foreach ( $res['fields'] as &$f ) {
		if ( isset( $f['key'] ) ) {
			if ( isset( $f['options'] ) ) {
				$f['options'] = array_map( fn( $o ) => array( $relopt( $f['key'], $o[0] ), $o[1] ), $f['options'] );
			}
			$f['value'] = is_array( $f['value'] ) ? array_map( fn( $v ) => $relopt( $f['key'], $v ), $f['value'] ) : ( is_string( $f['value'] ) ? $relopt( $f['key'], $f['value'] ) : $f['value'] );
		}
	}
	unset( $f );
	return $res;
};

/** Stránka platieb v jednotnom tvare. */
$payments = function ( string $status ) use ( $rest, $call, $reset, $dom, $inner, $html, $text, $relhtml ): array {
	if ( $rest ) {
		[ $st, $d ] = $call( 'GET', '/admin/payments', array( 'status' => $status ) );
		if ( 200 !== $st ) {
			return array( 'status' => $st, 'error' => $d );
		}
		$keys = array_map( fn( $f ) => (string) $f[0], $d['filters'] );
		$rows = array();
		foreach ( $d['rows'] as $p ) {
			$rows[] = array(
				'created'      => $p['created'],
				'what'         => $relhtml( $html( (string) $p['what'] ) ),
				'amount'       => $p['amount'],
				'reference'    => (string) $p['reference'],
				'method'       => $p['method'],
				'status'       => $p['status'],
				'status_label' => $p['status_label'],
				'paid_at'      => $p['paid_at'],
				'pending'      => $p['pending'],
			);
		}
		return array(
			'sum'     => $d['sum'],
			'filters' => array_map( fn( $f ) => array( (string) $f[0], $f[1] ), $d['filters'] ),
			'current' => in_array( $d['status'], $keys, true ) ? $d['status'] : null,
			'rows'    => $rows,
		);
	}
	$reset();
	$_GET     = array(
		'page'   => 'rzv-payments',
		'status' => $status,
	);
	$_REQUEST = $_GET;
	ob_start();
	Rezervacie\Admin\Commerce::render_payments();
	[ $doc, $x ] = $dom( (string) ob_get_clean() );
	$reset();
	$wrap    = $x->query( '//div[contains(@class,"wrap")]' )->item( 0 );
	$filters = array();
	$current = null;
	foreach ( $x->query( './/ul[contains(@class,"subsubsub")]/li/a', $wrap ) as $a ) {
		parse_str( (string) wp_parse_url( $a->getAttribute( 'href' ), PHP_URL_QUERY ), $qv );
		$filters[] = array( (string) ( $qv['status'] ?? '' ), $text( $a ) );
		if ( false !== strpos( ' ' . $a->getAttribute( 'class' ) . ' ', ' current ' ) ) {
			$current = (string) ( $qv['status'] ?? '' );
		}
	}
	$rows = array();
	foreach ( $x->query( './/table/tbody/tr', $wrap ) as $tr ) {
		$td = $x->query( './td', $tr );
		if ( 1 === $td->length ) {
			continue;
		}
		$badge  = $x->query( './/span', $td->item( 5 ) )->item( 0 );
		preg_match( '/rzv-badge--p-(\S+)/', $badge->getAttribute( 'class' ), $m );
		$rows[] = array(
			'created'      => $text( $td->item( 0 ) ),
			'what'         => $relhtml( $html( $inner( $td->item( 1 ) ) ) ),
			'amount'       => $text( $td->item( 2 ) ),
			'reference'    => $text( $td->item( 3 ) ),
			'method'       => $text( $td->item( 4 ) ),
			'status'       => $m[1],
			'status_label' => $text( $badge ),
			'paid_at'      => $text( $td->item( 6 ) ),
			'pending'      => $x->query( './/a', $td->item( 7 ) )->length > 0,
		);
	}
	return array(
		'sum'     => $text( $x->query( './p/strong', $wrap )->item( 0 ) ),
		'filters' => $filters,
		'current' => $current,
		'rows'    => $rows,
	);
};

/* ---------- test ---------- */

$wpdb->query( 'START TRANSACTION' );
// Vnorená transakcia jadra (Bridge\Db::transaction) nesmie urobiť COMMIT.
$conn  = Rezervacie\Bridge\Wp::kernel()->db();
$depth = property_exists( $conn, 'depth' ) ? new ReflectionProperty( $conn, 'depth' ) : null;
if ( $depth ) {
	$depth->setAccessible( true );
	$depth->setValue( $conn, 1 );
}
try {
	foreach ( $tables as $t ) {
		$wpdb->query( 'DELETE FROM ' . $tbl( $t ) );
	}
	$ins = function ( string $t, array $row ) use ( $wpdb, $tbl ): int {
		$wpdb->insert( $tbl( $t ), $row );
		return (int) $wpdb->insert_id;
	};
	$S1  = $ins( 'services', array( 'name' => 'Masáž chrbta', 'duration' => 60, 'price' => 40 ) );
	$S2  = $ins( 'services', array( 'name' => 'Kozmetika & líčenie', 'duration' => 45, 'price' => 30 ) );
	$S3  = $ins( 'services', array( 'name' => 'Pedikúra', 'duration' => 50, 'price' => 25 ) );
	$C1  = $ins(
		'customers',
		array(
			'first_name' => 'Jana',
			'last_name'  => 'Nováková',
			'email'      => 'jana@example.com',
			'created_at' => '2026-01-01 10:00:00',
		)
	);
	$B1  = $ins(
		'bookings',
		array(
			'token'       => 'f15booking',
			'customer_id' => $C1,
			'service_id'  => $S1,
			'worker_id'   => 0,
			'start_at'    => '2026-03-10 10:00:00',
			'end_at'      => '2026-03-10 11:00:00',
			'status'      => 'confirmed',
			'price'       => 40,
			'created_at'  => '2026-01-02 10:00:00',
			'updated_at'  => '2026-01-02 10:00:00',
		)
	);
	$s   = fn( int $id ): string => (string) $id;

	/* Zľavové kódy. */
	$cs   = array();
	$cs[] = $save(
		'rzv-coupons',
		0,
		array(
			'code'         => ' summer 20 ',
			'note'         => 'Leto',
			'type'         => 'percent',
			'value'        => '20',
			'scope'        => 'all',
			'services'     => array( $s( $S1 ), $s( $S3 ) ),
			'valid_from'   => '2026-06-01',
			'valid_to'     => '2026-08-31',
			'max_uses'     => '',
			'per_customer' => '2',
			'min_amount'   => '15,5',
			'active'       => '1',
			'bogus'        => 'x',
		)
	);
	$CP1  = $cs[0]['_abs'];
	$cs[] = $save( 'rzv-coupons', 0, array( 'code' => '   ', 'type' => 'percent', 'value' => '5' ) );
	$cs[] = $save( 'rzv-coupons', 0, array( 'code' => 'summer20', 'type' => 'fixed', 'value' => '5' ) );
	$cs[] = $save( 'rzv-coupons', 0, array( 'code' => 'BIG', 'type' => 'percent', 'value' => '150' ) );
	$cs[] = $save(
		'rzv-coupons',
		0,
		array(
			'code'         => 'fix 5',
			'note'         => '<b>Pevná</b> & "zľava"',
			'type'         => 'fixed',
			'value'        => '5,255',
			'scope'        => 'vouchers',
			'valid_from'   => 'bad-date',
			'valid_to'     => '',
			'max_uses'     => '0',
			'per_customer' => '',
			'min_amount'   => '',
		)
	);
	$CP2  = $cs[4]['_abs'];
	$cs[] = $save( 'rzv-coupons', 0, array( 'code' => 'BIG', 'type' => 'fixed', 'value' => '150', 'scope' => 'bookings', 'max_uses' => '3', 'per_customer' => 'abc', 'active' => '0' ) );
	$CP3  = $cs[5]['_abs'];
	$cs[] = $save(
		'rzv-coupons',
		$CP1,
		array(
			'code'         => 'SUMMER20',
			'note'         => 'Leto 2026',
			'type'         => 'percent',
			'value'        => '10',
			'scope'        => 'bookings',
			'services'     => array( $s( $S2 ) ),
			'valid_from'   => '2026-06-01',
			'valid_to'     => '2026-09-30',
			'max_uses'     => '100',
			'per_customer' => '1',
			'min_amount'   => '0',
			'active'       => '1',
		)
	);
	$cs[] = $save( 'rzv-coupons', $CP1, array( 'code' => 'FIX5', 'type' => 'percent', 'value' => '10' ) );
	$cs[] = $save( 'rzv-coupons', $CP2, array( 'code' => 'FIX5', 'type' => 'percent', 'value' => '100', 'scope' => 'all', 'max_uses' => '', 'per_customer' => '0' ) );

	/* Ponuka poukážok. */
	$ts   = array();
	$ts[] = $save(
		'rzv-voucher-types',
		0,
		array(
			'name'          => 'Poukážka 50 €',
			'description'   => "Prvý riadok\nDruhý <i>riadok</i>",
			'kind'          => 'value',
			'value'         => '50',
			'service_id'    => '',
			'entries'       => '',
			'price'         => '',
			'validity_days' => '30',
			'image'         => 'https://example.com/a b.jpg',
			'color'         => '#ABCDEF',
			'priority'      => '5',
			'sell_online'   => '1',
			'active'        => '1',
		)
	);
	$VT1  = $ts[0]['_abs'];
	$ts[] = $save( 'rzv-voucher-types', 0, array( 'name' => 'Bez služby', 'kind' => 'service', 'service_id' => '' ) );
	$ts[] = $save( 'rzv-voucher-types', 0, array( 'name' => 'Nulová', 'kind' => 'value', 'value' => '0' ) );
	$ts[] = $save(
		'rzv-voucher-types',
		0,
		array(
			'name'          => 'Permanentka 10×',
			'kind'          => 'pass',
			'value'         => '0',
			'service_id'    => $s( $S1 ),
			'entries'       => '10',
			'price'         => '90',
			'validity_days' => '365',
			'image'         => 'javascript:alert(1)',
			'color'         => 'red',
			'priority'      => '',
			'active'        => '1',
		)
	);
	$VT2  = $ts[3]['_abs'];
	$ts[] = $save(
		'rzv-voucher-types',
		0,
		array(
			'name'          => 'Masáž darček',
			'kind'          => 'service',
			'value'         => '12',
			'service_id'    => $s( $S2 ),
			'entries'       => '3',
			'price'         => '40',
			'validity_days' => '60',
			'color'         => '#abc',
			'priority'      => '-2',
			'sell_online'   => '1',
		)
	);
	$VT3  = $ts[4]['_abs'];
	$ts[] = $save(
		'rzv-voucher-types',
		$VT1,
		array(
			'name'          => 'Poukážka 50 €',
			'description'   => '',
			'kind'          => 'value',
			'value'         => '50.00',
			'service_id'    => $s( $S1 ),
			'entries'       => '1',
			'price'         => '0',
			'validity_days' => '30',
			'image'         => '',
			'color'         => '',
			'priority'      => '5',
			'sell_online'   => '1',
			'active'        => '1',
		)
	);
	$ts[] = $save( 'rzv-voucher-types', $VT2, array( 'name' => 'Permanentka 10×', 'kind' => 'pass', 'service_id' => '', 'entries' => '10', 'price' => '90' ) );

	/* Predané poukážky. */
	$vs    = array();
	$empty = array(
		'type_id'       => '',
		'code'          => '',
		'name'          => '',
		'kind'          => 'value',
		'service_id'    => '',
		'initial_value' => '',
		'balance'       => '',
		'entries_total' => '',
		'entries_left'  => '',
		'price'         => '',
		'valid_to'      => '',
		'status'        => 'active',
		'buyer_name'    => '',
		'buyer_email'   => '',
		'buyer_phone'   => '',
		'recipient'     => '',
		'message'       => '',
	);
	$vs[]  = $save(
		'rzv-vouchers',
		0,
		array(
			'type_id'     => $s( $VT1 ),
			'kind'        => 'service',
			'buyer_name'  => 'Peter Malý',
			'buyer_email' => ' peter@example.com ',
			'buyer_phone' => '+421 900 000 000',
			'recipient'   => 'Mama',
			'message'     => "Všetko najlepšie\nk sviatku",
			'history'     => '<b>ignorované</b>',
		) + $empty
	);
	$V1    = $vs[0]['_abs'];
	$vs[]  = $save(
		'rzv-vouchers',
		0,
		array(
			'type_id'     => $s( $VT2 ),
			'code'        => 'pass 01',
			'status'      => 'unpaid',
			'buyer_name'  => 'Anna Veľká',
			'buyer_email' => 'anna@example.com',
		) + $empty
	);
	$V2    = $vs[1]['_abs'];
	$vs[]  = $save( 'rzv-vouchers', 0, array( 'type_id' => $s( $VT3 ), 'name' => 'Vlastný názov' ) + $empty );
	$V3    = $vs[2]['_abs'];
	$vs[]  = $save(
		'rzv-vouchers',
		0,
		array(
			'code'          => 'rucna-1',
			'initial_value' => '25',
			'price'         => '20',
			'valid_to'      => '2027-01-31',
			'status'        => 'unpaid',
			'buyer_name'    => 'Eva',
		) + $empty
	);
	$V4    = $vs[3]['_abs'];
	$vs[]  = $save( 'rzv-vouchers', 0, array( 'kind' => 'service', 'code' => 'NOSVC' ) + $empty );
	$vs[]  = $save( 'rzv-vouchers', 0, array( 'code' => 'summer20' ) + $empty );
	$vs[]  = $save( 'rzv-vouchers', 0, array( 'code' => 'PASS01' ) + $empty );
	$vs[]  = $save( 'rzv-vouchers', $V4, array( 'code' => ' ' ) + $empty );
	$vs[]  = $save(
		'rzv-vouchers',
		$V4,
		array(
			'code'          => 'RUCNA-1',
			'name'          => 'Ručná',
			'initial_value' => '25',
			'balance'       => '10,5',
			'price'         => '20',
			'valid_to'      => '2027-01-31',
			'status'        => 'unpaid',
			'buyer_name'    => 'Eva Malá',
			'buyer_email'   => 'eva@example',
			'recipient'     => 'Sestra',
		) + $empty
	);
	$vs[]  = $save(
		'rzv-vouchers',
		0,
		array(
			'code'          => 'PASS-02',
			'kind'          => 'pass',
			'service_id'    => $s( $S3 ),
			'entries_total' => '5',
			'entries_left'  => '0',
			'initial_value' => '60',
			'status'        => 'expired',
			'valid_to'      => '2026-01-31',
		) + $empty
	);
	$V5    = $vs[9]['_abs'];
	$vs[]  = $save(
		'rzv-vouchers',
		0,
		array(
			'code'          => 'NOPAY-1',
			'initial_value' => '30',
			'status'        => 'unpaid',
			'buyer_name'    => 'Olga',
			'buyer_email'   => 'olga@example.com',
		) + $empty
	);
	$V6    = $vs[10]['_abs'];
	$vs[]  = $save( 'rzv-vouchers', $V3, array( 'code' => 'svc-3', 'kind' => 'service', 'service_id' => '', 'status' => 'active' ) + $empty );
	$vs[]  = $save( 'rzv-vouchers', $V3, array( 'code' => 'svc-3', 'kind' => 'service', 'service_id' => $s( $S2 ), 'entries_total' => '1', 'entries_left' => '1', 'status' => 'active', 'name' => 'Masáž darček' ) + $empty );
	$cs[]  = $save( 'rzv-coupons', 0, array( 'code' => 'RUCNA-1', 'type' => 'fixed', 'value' => '1' ) );

	/* Čerpania a platby. */
	$ins(
		'voucher_uses',
		array(
			'voucher_id' => $V1,
			'booking_id' => $B1,
			'amount'     => 12.5,
			'entries'    => 0,
			'note'       => 'Čerpanie <b>A</b>',
			'created_at' => '2026-03-10 11:00:00',
		)
	);
	$ins(
		'voucher_uses',
		array(
			'voucher_id' => $V1,
			'amount'     => 0,
			'entries'    => 2,
			'note'       => 'Vstupy',
			'created_at' => '2026-03-11 09:30:00',
		)
	);
	$month = wp_date( 'Y-m-01' ) . ' 08:00:00';
	$pay   = function ( array $p ) use ( $ins ): int {
		return $ins( 'payments', $p + array( 'created_at' => '2026-02-01 09:00:00' ) );
	};
	$P1    = $pay( array( 'booking_id' => $B1, 'method' => 'cash', 'amount' => 30, 'status' => 'paid', 'reference' => 'VS1001', 'paid_at' => $month ) );
	$P2    = $pay( array( 'voucher_id' => $V2, 'method' => 'transfer', 'amount' => 90, 'status' => 'pending', 'reference' => 'VS2002' ) );
	$P3    = $pay( array( 'booking_id' => $B1, 'method' => 'transfer', 'amount' => 20, 'status' => 'pending', 'reference' => 'VS<3003>' ) );
	$P4    = $pay( array( 'booking_id' => $B1, 'method' => 'card', 'amount' => 15, 'status' => 'cancelled', 'reference' => 'VS4004' ) );
	$P5    = $pay( array( 'voucher_id' => $V1, 'method' => 'stripe', 'amount' => 50, 'status' => 'paid', 'reference' => 'VS5005', 'paid_at' => '2025-05-01 12:00:00', 'created_at' => '2025-05-01 11:00:00' ) );
	$P6    = $pay( array( 'voucher_id' => $V4, 'method' => 'other', 'amount' => 25, 'status' => 'refunded', 'reference' => null ) );

	$out['saves'] = array(
		'rzv-coupons'       => $cs,
		'rzv-voucher-types' => $ts,
		'rzv-vouchers'      => $vs,
	);

	/* Zoznamy. */
	$out['lists'] = array(
		'rzv-coupons'         => $list( 'rzv-coupons', array() ),
		'rzv-coupons q=fix'   => $list( 'rzv-coupons', array( 's' => 'fix' ) ),
		'rzv-coupons q=leto'  => $list( 'rzv-coupons', array( 's' => 'leto' ) ),
		'rzv-voucher-types'   => $list( 'rzv-voucher-types', array() ),
		'rzv-voucher-types q' => $list( 'rzv-voucher-types', array( 's' => 'perm' ) ),
		'rzv-vouchers'        => $list( 'rzv-vouchers', array() ),
		'rzv-vouchers q=eva'  => $list( 'rzv-vouchers', array( 's' => 'eva' ) ),
		'rzv-vouchers q=none' => $list( 'rzv-vouchers', array( 's' => 'nikto<>' ) ),
		'rzv-vouchers p=2'    => $list( 'rzv-vouchers', array( 'paged' => '2' ) ),
	);

	/* Formuláre. */
	$out['forms'] = array(
		'rzv-coupons new'         => $form( 'rzv-coupons', 0 ),
		'rzv-coupons 1'           => $form( 'rzv-coupons', $CP1 ),
		'rzv-coupons 2'           => $form( 'rzv-coupons', $CP2 ),
		'rzv-coupons 3'           => $form( 'rzv-coupons', $CP3 ),
		'rzv-voucher-types new'   => $form( 'rzv-voucher-types', 0 ),
		'rzv-voucher-types 1'     => $form( 'rzv-voucher-types', $VT1 ),
		'rzv-voucher-types 2'     => $form( 'rzv-voucher-types', $VT2 ),
		'rzv-voucher-types 3'     => $form( 'rzv-voucher-types', $VT3 ),
		'rzv-vouchers new'        => $form( 'rzv-vouchers', 0 ),
		'rzv-vouchers 1'          => $form( 'rzv-vouchers', $V1 ),
		'rzv-vouchers 2'          => $form( 'rzv-vouchers', $V2 ),
		'rzv-vouchers 4'          => $form( 'rzv-vouchers', $V4 ),
		'rzv-vouchers 5'          => $form( 'rzv-vouchers', $V5 ),
		'rzv-vouchers missing'    => $form( 'rzv-vouchers', 999999999 ),
		'rzv-coupons missing'     => $form( 'rzv-coupons', 999999999 ),
	);

	/* Platby pred akciami. */
	foreach ( array( '', 'pending', 'paid', 'cancelled', 'refunded', 'bogus' ) as $st ) {
		$out['payments'][ 'before ' . $st ] = $payments( $st );
	}

	/* Akcie poukážok. */
	$ops   = array();
	$mails = array();
	foreach ( array( array( $V2, 'paid' ), array( $V6, 'paid' ), array( $V1, 'send' ), array( $V3, 'send' ), array( $V5, 'bogus' ) ) as [ $vid, $op ] ) {
		$mails  = array();
		$st     = $voucher_op( $vid, $op );
		$ops[]  = array(
			'voucher'  => $rel( 'vouchers', $vid ),
			'op'       => $op,
			'status'   => 'bogus' === $op ? null : $st,
			'mails'    => $mails,
			'row'      => $record( 'vouchers', $vid ),
			'payments' => array_map( fn( $p ) => $dbrow( 'payments', $p ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $tbl( 'payments' ) . ' WHERE voucher_id = %d ORDER BY id', $vid ), ARRAY_A ) ),
		);
	}
	$out['voucher_ops'] = $ops;
	$out['lists']['rzv-vouchers after ops'] = $list( 'rzv-vouchers', array() );

	/* Platba prijatá. */
	$mails                = array();
	$out['payment_paid']  = array(
		'status' => $payment_paid( $P3 ),
		'mails'  => $mails,
		'row'    => $record( 'payments', $P3 ),
		'other'  => $record( 'payments', $P4 ),
	);
	foreach ( array( '', 'pending', 'paid' ) as $st ) {
		$out['payments'][ 'after ' . $st ] = $payments( $st );
	}

	/* Zmazanie (aj väzby služieb kódu). */
	$out['delete'] = array(
		'coupon'       => $delete( 'rzv-coupons', $CP1 ),
		'coupon row'   => $record( 'coupons', $CP1 ),
		'coupon pivot' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $tbl( 'coupon_service' ) . ' WHERE coupon_id = %d', $CP1 ) ),
		'type'         => $delete( 'rzv-voucher-types', $VT3 ),
		'type row'     => $record( 'voucher_types', $VT3 ),
		'voucher'      => $delete( 'rzv-vouchers', $V5 ),
		'voucher row'  => $record( 'vouchers', $V5 ),
	);
	$out['lists']['rzv-coupons after delete'] = $list( 'rzv-coupons', array() );

	/* Stránkovanie: 55 kódov navyše. */
	for ( $i = 1; $i <= 55; $i++ ) {
		$ins(
			'coupons',
			array(
				'code'       => sprintf( 'PAGE-%03d', $i ),
				'type'       => 'percent',
				'value'      => $i,
				'created_at' => '2026-01-01 00:00:00',
			)
		);
	}
	$p1                = $list( 'rzv-coupons', array() );
	$p1['rows']        = array( count( $p1['rows'] ), $p1['rows'][0], $p1['rows'][49] );
	$out['paging']     = array(
		'page 1'      => $p1,
		'page 2'      => $list( 'rzv-coupons', array( 'paged' => '2' ) ),
		'page 9'      => $list( 'rzv-coupons', array( 'paged' => '9' ) ),
		'q page 1'    => $list( 'rzv-coupons', array( 's' => 'PAGE-05' ) ),
	);

	$out['tables'] = array();
	foreach ( $tables as $t ) {
		$out['tables'][ $t ] = $dump( $t );
	}
} finally {
	$wpdb->query( 'ROLLBACK' );
	if ( $depth ) {
		$depth->setValue( $conn, 0 );
	}
	$reset();
}

/* Maskovanie času, tokenov a vygenerovaných kódov. */
$dyn = array();
foreach ( array( 30, 60, 365 ) as $k ) {
	$ymd         = wp_date( 'Y-m-d', $t0 + $k * DAY_IN_SECONDS );
	$dyn[ $ymd ] = '{D+' . $k . '}';
	$dyn[ Rezervacie\Vouchers::date( $ymd ) ] = '{D+' . $k . ':f}';
}
$dyn[ Rezervacie\Mailer::date( $month ) ] = '{M1}';
for ( $t = $t0 - 60; $t <= time() + 60; $t += 60 ) {
	$dyn[ Rezervacie\Mailer::date( wp_date( 'Y-m-d H:i:s', $t ) ) ] = '{NOW}';
}
$mask = function ( $v ) use ( &$mask, $dyn ) {
	if ( is_array( $v ) ) {
		$r = array();
		foreach ( $v as $k => $x ) {
			if ( '_abs' !== $k ) {
				$r[ $k ] = $mask( $x );
			}
		}
		return $r;
	}
	if ( ! is_string( $v ) ) {
		return $v;
	}
	$v = (string) preg_replace( '/\bDAR-[A-Z0-9]{4}-[A-Z0-9]{4}\b/', 'DAR-XXXX-XXXX', $v );
	$v = (string) preg_replace( '/rzv_voucher=[A-Za-z0-9]+/', 'rzv_voucher=TOKEN', $v );
	return strtr( $v, $dyn );
};
echo wp_json_encode( $mask( $out ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
