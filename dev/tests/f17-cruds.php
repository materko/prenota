<?php
/**
 * - F8f: snímok ostatných obrazoviek CRUD na porovnanie pred a po (wp eval-file, výstup JSON).
 * - Obrazovky sú služby, kategórie, pracovníci, doplnky, miestnosti, otázky, blokované časy, zákazníci, štítky a prenájmy.
 * - Všetko beží v transakcii START TRANSACTION a ROLLBACK, testovacia databáza ostane bez zmeny.
 * - V transakcii zmaže riadky tabuliek obrazoviek, väzieb a rezervácií a vloží vlastné záznamy.
 * - Bez pluginu BS Cenník nahradí funkciu bs_cennik_get_tree pevný strom s dvoma položkami.
 * - Režim určí každá obrazovka sama podľa Admin\Crud\Registry jadra (kľúč modes vo výstupe).
 * - Obrazovka jadra ide cez rest_do_request na /rzv/v1/admin/crud/{slug} a z odpovedí zostaví rovnaký tvar ako zo starého HTML.
 * - Obrazovka starého Crud ide cez $_GET a $_POST s nonce a zoznamy a formuláre číta z HTML.
 * - ID sú relatívne k začiatku testu, nonce a časy vytvorenia sú zamaskované.
 * - Spustenie: wp eval-file /dev-scripts/tests/f17-cruds.php.
 *
 * @package Rezervacie
 */

// phpcs:ignoreFile -- testovací skript pre wp eval-file.

wp_set_current_user( 1 );
global $wpdb;

/* ---------- cenník bez pluginu BS Cenník ---------- */

$cennik_stub = ! function_exists( 'bs_cennik_get_tree' );
if ( $cennik_stub ) {
	/** Pevný strom cenníka pre test F8f (položka 7 má trvanie, položka 8 nie). */
	function bs_cennik_get_tree() {
		return array(
			'kategorie' => array(
				array(
					'id'           => 1,
					'nazov'        => 'Masáže',
					'polozky'      => array(
						array(
							'id'      => 7,
							'nazov'   => 'Masáž chrbta',
							'cena'    => '40 €',
							'trvanie' => 60,
						),
						array(
							'id'      => 8,
							'nazov'   => 'Peeling',
							'cena'    => '8 €',
							'trvanie' => '',
						),
					),
					'podkategorie' => array(),
				),
			),
		);
	}
}

/* ---------- obrazovky a režim ---------- */

$tbl   = fn( string $t ): string => $wpdb->prefix . 'rzv_' . $t;
$slugs = array(
	'rzv-services'   => 'services',
	'rzv-categories' => 'categories',
	'rzv-workers'    => 'workers',
	'rzv-addons'     => 'addons',
	'rzv-resources'  => 'resources',
	'rzv-fields'     => 'fields',
	'rzv-blocked'    => 'blocked',
	'rzv-customers'  => 'customers',
	'rzv-tags'       => 'tags',
	'rzv-rentals'    => 'services',
);
$core  = array_keys( Rezervacie\Bridge\Wp::kernel()->get( Prenota\Core\Admin\Crud\Registry::class )->all() );
$modes = array();
foreach ( $slugs as $slug => $t ) {
	$modes[ $slug ] = in_array( $slug, $core, true ) ? 'rest' : ( isset( Rezervacie\Admin\Admin::cruds()[ $slug ] ) ? 'php' : 'missing' );
}
$is_rest = fn( string $slug ): bool => 'rest' === $modes[ $slug ];
$out     = array(
	'modes'       => $modes,
	'cennik_stub' => $cennik_stub,
);

$tables = array( 'services', 'categories', 'workers', 'addons', 'resources', 'fields', 'blocked', 'customers', 'tags', 'bookings' );
$pivots = array(
	'service_worker'   => array( 'service_id', 'services', 'worker_id', 'workers' ),
	'service_addon'    => array( 'service_id', 'services', 'addon_id', 'addons' ),
	'service_resource' => array( 'service_id', 'services', 'resource_id', 'resources' ),
	'service_field'    => array( 'service_id', 'services', 'field_id', 'fields' ),
	'customer_tag'     => array( 'customer_id', 'customers', 'tag_id', 'tags' ),
);
// Stĺpce riadkov s ID inej tabuľky.
$fk = array(
	'category_id' => 'categories',
	'parent_id'   => 'categories',
	'worker_id'   => 'workers',
	'resource_id' => 'resources',
	'customer_id' => 'customers',
	'service_id'  => 'services',
	'addon_id'    => 'addons',
	'field_id'    => 'fields',
	'tag_id'      => 'tags',
);
// Polia formulára s ID inej tabuľky (hodnoty a možnosti).
$field_fk = array(
	'category_id' => 'categories',
	'parent_id'   => 'categories',
	'workers'     => 'workers',
	'addons'      => 'addons',
	'resources'   => 'resources',
	'fields'      => 'fields',
	'services'    => 'services',
	'worker_id'   => 'workers',
	'resource_id' => 'resources',
	'tag_ids'     => 'tags',
);
$day_names = array(
	1 => __( 'Monday', 'rezervacie' ),
	2 => __( 'Tuesday', 'rezervacie' ),
	3 => __( 'Wednesday', 'rezervacie' ),
	4 => __( 'Thursday', 'rezervacie' ),
	5 => __( 'Friday', 'rezervacie' ),
	6 => __( 'Saturday', 'rezervacie' ),
	7 => __( 'Sunday', 'rezervacie' ),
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

$ws    = fn( string $s ): string => trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
$dom   = function ( string $html ): array {
	$d = new DOMDocument();
	libxml_use_internal_errors( true );
	$d->loadHTML( '<html><head><meta charset="utf-8"></head><body><div id="f17root">' . $html . '</div></body></html>' );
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
$html  = function ( string $h ) use ( $dom, $inner ): string {
	if ( '' === trim( $h ) ) {
		return '';
	}
	[ , $x ] = $dom( $h );
	return $inner( $x->query( '//div[@id="f17root"]' )->item( 0 ) );
};
$text  = fn( ?DOMNode $n ): string => $n ? $ws( $n->textContent ) : '';

/* ---------- relatívne ID ---------- */

$base = array();
foreach ( $tables as $t ) {
	$base[ $t ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $tbl( $t ) ) ) - 1;
}
$rel     = function ( string $t, $id ) use ( &$base ) {
	if ( null === $id || '' === $id || 0 === (int) $id ) {
		return $id;
	}
	return (int) $id - $base[ $t ];
};
$relhtml = function ( string $s ) use ( $rel ): string {
	$amp = '(?:&amp;|&#038;|&)';
	$s   = (string) preg_replace( '/(_wpnonce(?:=|"\s+value="))[a-f0-9]{10}/', '$1NONCE', $s );
	$s   = (string) preg_replace_callback( '/(customer_id=)(\d+)/', fn( $m ) => $m[1] . '{customers:' . $rel( 'customers', $m[2] ) . '}', $s );
	$s   = (string) preg_replace_callback( '/(table=(services|addons)' . $amp . 'id=)(\d+)/', fn( $m ) => $m[1] . '{' . $m[2] . ':' . $rel( $m[2], $m[3] ) . '}', $s );
	return (string) preg_replace_callback(
		'/(name="f\[rules\]\[(cat|svc)\]\[\]" value=")(\d+)/',
		fn( $m ) => $m[1] . '{' . ( 'cat' === $m[2] ? 'categories' : 'services' ) . ':' . $rel( 'cat' === $m[2] ? 'categories' : 'services', $m[3] ) . '}',
		$s
	);
};
$dbrow   = function ( string $t, ?array $r ) use ( $rel, $fk ) {
	if ( ! $r ) {
		return null;
	}
	foreach ( $r as $k => $v ) {
		if ( in_array( $k, array( 'created_at', 'updated_at', 'marketing_at' ), true ) && 'bookings' !== $t ) {
			$r[ $k ] = null === $v ? null : 'MASK';
		} elseif ( 'id' === $k ) {
			$r[ $k ] = $rel( $t, $v );
		} elseif ( isset( $fk[ $k ] ) ) {
			$r[ $k ] = $rel( $fk[ $k ], $v );
		}
	}
	return $r;
};
/** Väzba ako zoradené dvojice relatívnych ID (prípadne len pre jeden kľúč). */
$pairs   = function ( string $p, ?int $id = null, bool $right = false ) use ( $wpdb, $tbl, $pivots, $rel ): array {
	[ $ka, $ta, $kb, $tb ] = $pivots[ $p ];
	$where                 = null === $id ? '' : $wpdb->prepare( ' WHERE ' . ( $right ? $kb : $ka ) . ' = %d', $id );
	$rows                  = $wpdb->get_results( 'SELECT ' . $ka . ' AS a, ' . $kb . ' AS b FROM ' . $tbl( $p ) . $where . ' ORDER BY ' . $ka . ', ' . $kb, ARRAY_A );
	if ( null !== $id ) {
		return array_map( fn( $r ) => $rel( $right ? $ta : $tb, $right ? $r['a'] : $r['b'] ), $rows );
	}
	return array_map( fn( $r ) => array( $rel( $ta, $r['a'] ), $rel( $tb, $r['b'] ) ), $rows );
};
$rules   = function ( ?int $worker = null ) use ( $wpdb, $tbl, $rel ): array {
	$where = null === $worker ? '' : $wpdb->prepare( ' WHERE worker_id = %d', $worker );
	return array_map(
		fn( $r ) => array( $rel( 'workers', $r['worker_id'] ), $r['kind'], $rel( 'cat' === $r['kind'] ? 'categories' : 'services', $r['ref_id'] ) ),
		$wpdb->get_results( 'SELECT * FROM ' . $tbl( 'worker_rules' ) . $where . ' ORDER BY worker_id, kind, ref_id', ARRAY_A )
	);
};
$record  = function ( string $t, int $id ) use ( $wpdb, $tbl, $dbrow, $pairs, $rules ) {
	$r = $dbrow( $t, $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $tbl( $t ) . ' WHERE id = %d', $id ), ARRAY_A ) );
	if ( ! $r ) {
		return $r;
	}
	if ( 'services' === $t ) {
		$r['_workers']   = $pairs( 'service_worker', $id );
		$r['_addons']    = $pairs( 'service_addon', $id );
		$r['_resources'] = $pairs( 'service_resource', $id );
		$r['_fields']    = $pairs( 'service_field', $id );
	} elseif ( 'workers' === $t ) {
		$r['_services'] = $pairs( 'service_worker', $id, true );
		$r['_rules']    = $rules( $id );
	} elseif ( 'addons' === $t ) {
		$r['_services'] = $pairs( 'service_addon', $id, true );
	} elseif ( 'resources' === $t ) {
		$r['_services'] = $pairs( 'service_resource', $id, true );
	} elseif ( 'fields' === $t ) {
		$r['_services'] = $pairs( 'service_field', $id, true );
	} elseif ( 'customers' === $t ) {
		$r['_tags'] = $pairs( 'customer_tag', $id );
	} elseif ( 'tags' === $t ) {
		$r['_customers'] = $pairs( 'customer_tag', $id, true );
	}
	return $r;
};
$dump    = function ( string $t ) use ( $wpdb, $tbl, $dbrow ) {
	return array_map( fn( $r ) => $dbrow( $t, $r ), $wpdb->get_results( 'SELECT * FROM ' . $tbl( $t ) . ' ORDER BY id', ARRAY_A ) );
};
$rev     = fn(): int => (int) get_option( 'rzv_tree_rev', 1 );

/* ---------- volania starého PHP a REST ---------- */

$catch = function ( callable $fn ) {
	$stop = function ( $loc ) {
		throw new RuntimeException( 'f17-redirect:' . $loc );
	};
	add_filter( 'wp_redirect', $stop );
	try {
		$fn();
	} catch ( RuntimeException $e ) {
		if ( 0 !== strpos( $e->getMessage(), 'f17-redirect:' ) ) {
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

/** Hodnota poľa s ID inej tabuľky na relatívne ID (aj vnorené polia a pravidlá pracovníka). */
$relopt = function ( string $key, $v ) use ( $field_fk, $rel, &$relopt ) {
	if ( 'rules' === $key && is_array( $v ) ) {
		$r = array();
		foreach ( $v as $k => $x ) {
			$r[ $k ] = array_map( fn( $i ) => is_scalar( $i ) && '' !== (string) $i ? (string) $rel( 'cat' === $k ? 'categories' : 'services', $i ) : $i, (array) $x );
		}
		return $r;
	}
	if ( is_array( $v ) ) {
		return array_map( fn( $x ) => $relopt( $key, $x ), $v );
	}
	return isset( $field_fk[ $key ] ) && is_scalar( $v ) && '' !== (string) $v ? (string) $rel( $field_fk[ $key ], $v ) : $v;
};

/** Uloží záznam a vráti výsledok s uloženým riadkom, zmenou revízie stromu a väzbou služba–pracovník. */
$save = function ( string $slug, int $id, array $values ) use ( $is_rest, $call, $crud, $catch, $reset, $slugs, $wpdb, $tbl, $record, $rel, $relopt, $rev, $pairs ): array {
	$t  = $slugs[ $slug ];
	$r0 = $rev();
	if ( $is_rest( $slug ) ) {
		[ $st, $data ] = $call( 'POST', '/admin/crud/' . $slug . '/save', array(), array( 'id' => $id, 'values' => $values, 'stay' => false ) );
		$err           = 200 === $st ? null : (string) ( $data['message'] ?? $st );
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
		$echo[ $k ] = $relopt( $k, $v );
	}
	return array(
		'id'             => $rel( $t, $id ),
		'values'         => $echo,
		'error'          => $err,
		'row'            => $new ? $record( $t, $new ) : null,
		'rev'            => $rev() - $r0,
		'service_worker' => $pairs( 'service_worker' ),
		'_abs'           => $new,
	);
};

/** Zmaže záznam a vráti stav, riadok po zmazaní, zvyšné väzby a zmenu revízie stromu. */
$delete = function ( string $slug, int $id ) use ( $is_rest, $call, $crud, $catch, $reset, $slugs, $record, $pivots, $pairs, $rules, $rev, $rel ): array {
	$t  = $slugs[ $slug ];
	$r0 = $rev();
	if ( $is_rest( $slug ) ) {
		[ $st, $data ] = $call( 'POST', '/admin/crud/' . $slug . '/delete', array(), array( 'id' => $id ) );
	} else {
		$reset();
		$_GET                 = array(
			'page'   => $slug,
			'delete' => (string) $id,
		);
		$_REQUEST             = $_GET;
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'rzv_del_' . $slug . '_' . $id );
		$catch( fn() => $crud( $slug )->handle() );
		$reset();
		[ $st, $data ] = array( 200, array( 'deleted' => true ) );
	}
	$refs = array();
	foreach ( $pivots as $p => [ $ka, $ta, $kb, $tb ] ) {
		if ( $t === $ta ) {
			$refs[ $p ] = $pairs( $p, $id );
		} elseif ( $t === $tb ) {
			$refs[ $p ] = $pairs( $p, $id, true );
		}
	}
	if ( 'workers' === $t ) {
		$refs['worker_rules'] = $rules( $id );
	}
	return array(
		'id'     => $rel( $t, $id ),
		'status' => $st,
		'data'   => $data,
		'row'    => $record( $t, $id ),
		'refs'   => $refs,
		'rev'    => $rev() - $r0,
	);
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
		'href'    => isset( $a['href'] ) ? $relhtml( (string) $a['href'] ) : null,
		'target'  => $a['target'] ?? null,
	),
	fn( $v ) => null !== $v && '' !== $v
);

/** Zoznam záznamov v jednotnom tvare. */
$list = function ( string $slug, array $get ) use ( $is_rest, $call, $render, $dom, $inner, $html, $text, $relhtml, $rel, $slugs, $action ): array {
	$t = $slugs[ $slug ];
	if ( $is_rest( $slug ) ) {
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
			'header_html' => $relhtml( $html( (string) $d['header_html'] ) ),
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
				$item['op'] = $qv['do'] ?? '';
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
			$actions[] = array( 'label' => 'F17: chýba Upraviť/Zmazať ' . implode( ',', $std ) );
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
		'header_html' => $relhtml( $html( $header ) ),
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
$form = function ( string $slug, int $id ) use ( $is_rest, $call, $render, $dom, $inner, $html, $text, $ws, $relhtml, $relopt, $day_names ): array {
	if ( $is_rest( $slug ) ) {
		[ $st, $d ] = $call( 'GET', '/admin/crud/' . $slug . '/form', array( 'id' => $id ) );
		if ( 200 !== $st ) {
			return array( 'status' => $st, 'error' => $d );
		}
		if ( $d['not_found'] ) {
			return array( 'not_found' => true );
		}
		$values = (array) $d['values'];
		$htmls  = (array) $d['html'];
		$fields = array();
		foreach ( $d['fields'] as $f ) {
			$type = $f['type'] ?? 'text';
			if ( 'html' === $type ) {
				$fields[] = array(
					'control' => 'html',
					'html'    => $relhtml( $html( (string) ( $htmls[ $f['key'] ] ?? '' ) ) ),
				);
				continue;
			}
			$val  = $values[ $f['key'] ] ?? '';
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
				case 'datetime':
					$rec += array(
						'control' => 'input:datetime-local',
						'value'   => $val ? str_replace( ' ', 'T', substr( (string) $val, 0, 16 ) ) : '',
					);
					break;
				case 'hours':
					$hv   = is_array( $val ) ? $val : array();
					$hd   = is_array( $hv['days'] ?? null ) ? $hv['days'] : array();
					$days = array();
					foreach ( $day_names as $n => $label ) {
						$dd     = $hd[ $n ] ?? array(
							'open'      => false,
							'intervals' => array(),
						);
						$iv     = implode( ', ', array_map( fn( $i ) => $i[0] . '-' . $i[1], $dd['intervals'] ?? array() ) );
						$days[] = array( $n, $label, ! empty( $dd['open'] ), $iv ?: '09:00-17:00' );
					}
					$rec += array(
						'control' => 'hours',
						'value'   => array(
							'custom'   => ! empty( $hv['custom'] ),
							'disabled' => empty( $hv['custom'] ),
							'days'     => $days,
						),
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
			$hrs  = $x->query( './/div[contains(@class,"rzv-hours")]', $td )->item( 0 );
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
			} elseif ( $hrs ) {
				$cb   = $x->query( './/input[@name="' . $name . '[custom]"]', $hrs )->item( 0 );
				$tab  = $x->query( './/table', $hrs )->item( 0 );
				$days = array();
				foreach ( $x->query( './/tr', $tab ) as $dtr ) {
					$open   = $x->query( './/input[@type="checkbox"]', $dtr )->item( 0 );
					$iv     = $x->query( './/input[@type="text"]', $dtr )->item( 0 );
					$n      = $open && preg_match( '/\[days\]\[(\d+)\]\[open\]$/', $open->getAttribute( 'name' ), $m ) ? (int) $m[1] : 0;
					$ok     = $iv && $iv->getAttribute( 'name' ) === $name . '[days][' . $n . '][intervals]';
					$days[] = array( $n, $text( $x->query( './th', $dtr )->item( 0 ) ), $open && $open->hasAttribute( 'checked' ), $ok ? $iv->getAttribute( 'value' ) : 'F17: zlý názov intervalov' );
				}
				$rec += array(
					'control' => 'hours',
					'value'   => array(
						'custom'   => $cb ? $cb->hasAttribute( 'checked' ) : 'F17: chýba custom',
						'disabled' => false !== strpos( ' ' . $tab->getAttribute( 'class' ) . ' ', ' is-disabled ' ),
						'days'     => $days,
					),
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
				$rec['control'] = 'F17: neznámy prvok ' . $inner( $td );
				$rec['value']   = null;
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
			if ( 'hours' !== $f['control'] ) {
				$f['value'] = is_array( $f['value'] ) || is_string( $f['value'] ) ? $relopt( $f['key'], $f['value'] ) : $f['value'];
			}
		}
	}
	unset( $f );
	return $res;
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
	foreach ( array_merge( $tables, array_keys( $pivots ), array( 'worker_rules' ) ) as $t ) {
		$wpdb->query( 'DELETE FROM ' . $tbl( $t ) );
	}
	// Cenník zapnutý, obojsmerný, ale bez zápisu (bs_cennik_update_items chýba): Catalog::guard_linked chráni názov, cenu a trvanie.
	update_option(
		Rezervacie\Cennik::OPTION,
		array(
			'enabled'   => 1,
			'direction' => 'both',
			'auto_new'  => 1,
			'map'       => array(),
			'skip'      => array(),
		),
		false
	);
	$ins  = function ( string $t, array $row ) use ( $wpdb, $tbl ): int {
		$wpdb->insert( $tbl( $t ), $row );
		return (int) $wpdb->insert_id;
	};
	$link = function ( string $p, int $a, int $b ) use ( $wpdb, $tbl, $pivots ) {
		$wpdb->insert(
			$tbl( $p ),
			array(
				$pivots[ $p ][0] => $a,
				$pivots[ $p ][2] => $b,
			)
		);
	};
	$s    = fn( int $id ): string => (string) $id;

	/* Východiskové záznamy. */
	$K1 = $ins( 'categories', array( 'name' => 'Masáže', 'priority' => 5, 'visible' => 1, 'cennik_ref' => 'k:1' ) );
	$K2 = $ins( 'categories', array( 'name' => 'Kozmetika & líčenie', 'priority' => 1, 'visible' => 0, 'description' => 'Pleť' ) );
	$K3 = $ins( 'categories', array( 'name' => 'Športové', 'priority' => 0, 'visible' => 1, 'parent_id' => $K1 ) );
	$R1 = $ins( 'resources', array( 'name' => 'Laser', 'quantity' => 1, 'active' => 1 ) );
	$R2 = $ins( 'resources', array( 'name' => 'Salónik', 'quantity' => 2, 'active' => 1 ) );
	$A1 = $ins( 'addons', array( 'name' => 'Aróma', 'applies' => 'all', 'duration' => 10, 'price' => 5, 'priority' => 1, 'active' => 1 ) );
	$A2 = $ins( 'addons', array( 'name' => 'Peeling', 'applies' => 'selected', 'duration' => 15, 'price' => 8, 'priority' => 0, 'active' => 1, 'cennik_id' => 8, 'price_text' => '8 €' ) );
	$F1 = $ins( 'fields', array( 'label' => 'Ste tehotná?', 'type' => 'yesno', 'required' => 1, 'applies' => 'selected', 'all_services' => 0, 'expect' => 'Nie', 'fail_message' => 'Zavolajte nám.', 'active' => 1, 'priority' => 2 ) );
	$F2 = $ins( 'fields', array( 'label' => 'Poznámka', 'type' => 'text', 'applies' => 'all', 'all_services' => 1, 'active' => 1, 'priority' => 0, 'help' => 'Čokoľvek' ) );
	$F3 = $ins( 'fields', array( 'label' => 'Súhlasím', 'type' => 'confirm', 'applies' => 'selected', 'all_services' => 0, 'active' => 0, 'priority' => 0 ) );
	$W1 = $ins(
		'workers',
		array(
			'name'       => 'Eva Krásna',
			'email'      => 'eva@example.com',
			'phone'      => '+421900111222',
			'skill_mode' => 'manual',
			'hours'      => wp_json_encode(
				array(
					'custom' => true,
					'days'   => array(
						1 => array( 'open' => true, 'intervals' => array( array( '08:00', '12:00' ), array( '13:00', '16:00' ) ) ),
						2 => array( 'open' => false, 'intervals' => array() ),
						5 => array( 'open' => true, 'intervals' => array( array( '10:00', '14:00' ) ) ),
					),
				)
			),
			'color'      => '#336699',
			'photo'      => 'https://example.com/eva.jpg',
			'notify'     => 1,
			'visible'    => 1,
			'active'     => 1,
			'priority'   => 2,
		)
	);
	$W2 = $ins( 'workers', array( 'name' => 'Ján Nový', 'skill_mode' => 'all', 'hours' => '', 'notify' => 0, 'visible' => 0, 'active' => 1, 'priority' => 0, 'user_id' => 1 ) );
	$W3 = $ins( 'workers', array( 'name' => 'Oto Neaktívny', 'skill_mode' => 'deny', 'hours' => '{"custom":false}', 'active' => 0, 'priority' => 0 ) );
	$S1 = $ins( 'services', array( 'name' => 'Masáž chrbta', 'kind' => 'service', 'category_id' => $K1, 'duration' => 60, 'price' => 40, 'cennik_id' => 7, 'price_text' => '40 €', 'priority' => 3, 'auto_confirm' => 1, 'visible' => 1, 'active' => 1, 'capacity' => 1, 'color' => '#aa0000' ) );
	$S2 = $ins( 'services', array( 'name' => 'Pleťové ošetrenie', 'kind' => 'service', 'category_id' => $K2, 'duration' => 0, 'price' => 30, 'price_from' => 1, 'priority' => 1, 'auto_confirm' => 0, 'visible' => 1, 'active' => 1, 'capacity' => 1 ) );
	$S3 = $ins( 'services', array( 'name' => 'Športová masáž', 'kind' => 'service', 'category_id' => $K3, 'duration' => 45, 'price' => 35, 'priority' => 0, 'active' => 0, 'capacity' => 2, 'description' => 'Pre športovcov' ) );
	$S4 = $ins( 'services', array( 'name' => 'Prenájom salónika', 'kind' => 'rental', 'duration' => 120, 'buffer_before' => 15, 'buffer_after' => 30, 'price' => 50, 'deposit' => 10, 'priority' => 1, 'active' => 1, 'capacity' => 1 ) );
	$S5 = $ins( 'services', array( 'name' => 'Prenájom bez položky', 'kind' => 'rental', 'duration' => 60, 'price' => 0, 'priority' => 0, 'active' => 1, 'auto_confirm' => 0, 'capacity' => 1 ) );
	foreach ( array( array( $S1, $W1 ), array( $S1, $W2 ), array( $S2, $W2 ), array( $S3, $W2 ) ) as [ $a, $b ] ) {
		$link( 'service_worker', $a, $b );
	}
	$link( 'service_addon', $S1, $A2 );
	$link( 'service_addon', $S4, $A1 );
	$link( 'service_resource', $S1, $R1 );
	$link( 'service_resource', $S4, $R2 );
	$link( 'service_field', $S1, $F1 );
	$link( 'service_field', $S4, $F3 );
	$T1 = $ins( 'tags', array( 'name' => 'VIP', 'color' => '#ffcc00', 'alert' => 0, 'note' => 'Stály klient', 'priority' => 5 ) );
	$T2 = $ins( 'tags', array( 'name' => 'Alergia', 'color' => '', 'alert' => 1, 'note' => 'Pozor <b>alergia</b>', 'priority' => 1 ) );
	$C1 = $ins( 'customers', array( 'first_name' => 'Jana', 'last_name' => 'Nováková', 'email' => 'jana@example.com', 'phone' => '+421905000111', 'marketing' => 1, 'note' => 'Stála', 'created_at' => '2026-01-01 10:00:00' ) );
	$C2 = $ins( 'customers', array( 'first_name' => 'Peter', 'last_name' => 'Blokovaný', 'email' => 'peter@example.com', 'blocked' => 1, 'created_at' => '2026-01-02 10:00:00' ) );
	$C3 = $ins( 'customers', array( 'first_name' => 'Zuzana', 'last_name' => 'Aková', 'phone' => '0905 222 333', 'created_at' => '2026-01-03 10:00:00' ) );
	$link( 'customer_tag', $C1, $T1 );
	$link( 'customer_tag', $C1, $T2 );
	$link( 'customer_tag', $C2, $T2 );
	foreach (
		array(
			array( 'completed', '2026-01-10 10:00:00', 40, 5 ),
			array( 'no_show', '2026-02-10 10:00:00', 40, 0 ),
			array( 'cancelled', '2026-03-10 10:00:00', 40, 0 ),
			array( 'confirmed', '2026-04-10 10:00:00', 30, 0 ),
		) as $i => [ $st, $at, $price, $disc ]
	) {
		$ins(
			'bookings',
			array(
				'token'       => 'f17booking' . $i,
				'customer_id' => $C1,
				'service_id'  => $S1,
				'worker_id'   => $W1,
				'start_at'    => $at,
				'end_at'      => substr( $at, 0, 11 ) . '11:00:00',
				'status'      => $st,
				'price'       => $price,
				'discount'    => $disc,
				'created_at'  => '2026-01-01 09:00:00',
				'updated_at'  => '2026-01-01 09:00:00',
			)
		);
	}
	$ins( 'bookings', array( 'token' => 'f17booking9', 'customer_id' => $C2, 'service_id' => $S2, 'worker_id' => $W2, 'start_at' => '2026-05-01 09:00:00', 'end_at' => '2026-05-01 10:00:00', 'status' => 'no_show', 'price' => 30, 'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00' ) );
	$B1 = $ins( 'blocked', array( 'start_at' => '2099-01-01 08:00:00', 'end_at' => '2099-01-10 18:00:00', 'note' => 'Dovolenka' ) );
	$B2 = $ins( 'blocked', array( 'worker_id' => $W1, 'resource_id' => $R1, 'start_at' => '2099-02-01 12:00:00', 'end_at' => '2099-02-01 13:00:00', 'repeat_weekly' => 1, 'repeat_until' => '2099-06-30', 'note' => 'Obed' ) );
	$B3 = $ins( 'blocked', array( 'start_at' => '2020-01-01 08:00:00', 'end_at' => '2020-01-02 18:00:00', 'note' => 'Staré' ) );
	$B4 = $ins( 'blocked', array( 'worker_id' => $W2, 'start_at' => '2020-03-02 12:00:00', 'end_at' => '2020-03-02 13:00:00', 'repeat_weekly' => 1, 'note' => 'Každý pondelok' ) );
	Rezervacie\Tags::flush();

	$out['lists before'] = array();
	foreach ( $slugs as $slug => $t ) {
		$out['lists before'][ $slug ] = $list( $slug, array() );
	}
	$out['forms linked'] = array(
		'rzv-services 1 enabled' => $form( 'rzv-services', $S1 ),
		'rzv-addons 2 enabled'   => $form( 'rzv-addons', $A2 ),
	);

	/* Kategórie. */
	$cat   = array();
	$cat[] = $save( 'rzv-categories', 0, array( 'name' => ' Nová & <b>kat</b> ', 'parent_id' => $s( $K2 ), 'description' => "Riadok 1\nRiadok <i>2</i>", 'priority' => '3', 'visible' => '1' ) );
	$K4    = $cat[0]['_abs'];
	$cat[] = $save( 'rzv-categories', 0, array( 'name' => '', 'parent_id' => '', 'priority' => 'x' ) );
	$cat[] = $save( 'rzv-categories', $K3, array( 'name' => 'Športové', 'parent_id' => $s( $K3 ), 'description' => '', 'priority' => '0', 'visible' => '1' ) );
	$cat[] = $save( 'rzv-categories', $K3, array( 'name' => 'Športové', 'parent_id' => $s( $K1 ), 'priority' => '-1', 'visible' => '1' ) );
	$cat[] = $save( 'rzv-categories', $K2, array( 'name' => 'Kozmetika & líčenie', 'parent_id' => '0', 'description' => 'Pleť', 'priority' => '1', 'visible' => '' ) );
	$cat[] = $save( 'rzv-categories', 0, array( 'name' => 'Bez rodiča', 'parent_id' => $s( $base['categories'] + 900 ), 'priority' => '2', 'visible' => '1' ) );

	/* Doplnky (cenník zapnutý, A2 prepojený s položkou 8 bez trvania). */
	$add   = array();
	$add[] = $save( 'rzv-addons', 0, array( 'name' => 'Zábal', 'description' => 'Teplý <b>zábal</b>', 'applies' => 'selected', 'duration' => '10', 'price' => '5,5', 'services' => array( $s( $S1 ), $s( $S4 ) ), 'priority' => '1', 'active' => '1' ) );
	$A3    = $add[0]['_abs'];
	$add[] = $save( 'rzv-addons', $A2, array( 'name' => 'Zmenený', 'description' => 'Nový popis', 'applies' => 'all', 'duration' => '20', 'price' => '9', 'services' => array(), 'priority' => '0', 'active' => '1' ) );
	$add[] = $save( 'rzv-addons', 0, array( 'name' => 'Nikde', 'applies' => 'nowhere', 'duration' => '-5', 'price' => '-3', 'services' => array( '0', 'x', $s( $S2 ), $s( $S2 ) ) ) );

	/* Služby (S1 prepojená s položkou 7 s trvaním). */
	$svc   = array();
	$svc[] = $save(
		'rzv-services',
		0,
		array(
			'cennik_info'   => '<b>ignorované</b>',
			'name'          => 'Nová služba <i>x</i>',
			'category_id'   => $s( $K4 ),
			'description'   => "Popis\n<b>tučne</b>",
			'duration'      => '35',
			'buffer_before' => '5',
			'buffer_after'  => '',
			'price'         => '12,345',
			'price_from'    => '1',
			'deposit'       => '5',
			'capacity'      => '',
			'workers'       => array( $s( $W1 ) ),
			'addons'        => array( $s( $A1 ), $s( $A2 ) ),
			'resources'     => array( $s( $R1 ) ),
			'fields'        => array( $s( $F1 ) ),
			'color'         => '#ABCDEF',
			'priority'      => '-1',
			'visible'       => '1',
			'active'        => '1',
			'kind'          => 'rental',
			'cennik_id'     => '5',
		)
	);
	$S6    = $svc[0]['_abs'];
	$svc[] = $save( 'rzv-services', 0, array( 'name' => 'Bez kategórie', 'category_id' => '' ) );
	$S7    = $svc[1]['_abs'];
	$svc[] = $save(
		'rzv-services',
		$S1,
		array(
			'name'         => 'Premenovaná',
			'category_id'  => $s( $K1 ),
			'duration'     => '90',
			'price'        => '99',
			'price_from'   => '1',
			'capacity'     => '1',
			'workers'      => array( $s( $W1 ) ),
			'addons'       => array( $s( $A2 ) ),
			'resources'    => array( $s( $R1 ) ),
			'fields'       => array(),
			'auto_confirm' => '1',
			'color'        => '#aa0000',
			'priority'     => '3',
			'visible'      => '1',
			'active'       => '1',
		)
	);
	$svc[] = $save( 'rzv-services', $S2, array( 'name' => 'Pleťové ošetrenie', 'category_id' => $s( $K2 ), 'duration' => 'abc', 'price' => 'abc', 'color' => 'zelená', 'workers' => array(), 'addons' => array( '0', 'x' ), 'capacity' => '3', 'active' => '1' ) );
	$out['forms linked']['rzv-services 1 after guard'] = $form( 'rzv-services', $S1 );

	/* Cenník vypnutý: bez ochrany prepojených polí. */
	update_option( Rezervacie\Cennik::OPTION, array( 'enabled' => 0 ), false );
	$svc[]                                    = $save( 'rzv-services', $S1, array( 'name' => 'Odpojená', 'category_id' => $s( $K1 ), 'duration' => '75', 'price' => '41', 'workers' => array( $s( $W1 ) ), 'active' => '1' ) );
	$add[]                                    = $save( 'rzv-addons', $A2, array( 'name' => 'Peeling 2', 'applies' => 'selected', 'duration' => '25', 'price' => '7', 'services' => array( $s( $S1 ) ), 'active' => '1' ) );
	$out['forms linked']['rzv-services 1 off'] = $form( 'rzv-services', $S1 );
	$out['forms linked']['rzv-addons 2 off']   = $form( 'rzv-addons', $A2 );

	/* Prenájmy. */
	$ren   = array();
	$ren[] = $save( 'rzv-rentals', 0, array( 'name' => 'Prenájom X', 'duration' => '60' ) );
	$ren[] = $save( 'rzv-rentals', 0, array( 'name' => 'Prenájom Y', 'duration' => '60', 'resources' => array( '0', '' ) ) );
	$ren[] = $save(
		'rzv-rentals',
		0,
		array(
			'name'          => 'Prenájom kresla',
			'category_id'   => $s( $K2 ),
			'description'   => 'Kreslo',
			'duration'      => '30',
			'buffer_before' => '10',
			'buffer_after'  => '5',
			'price'         => '20',
			'deposit'       => '',
			'resources'     => array( $s( $R1 ), $s( $R2 ) ),
			'addons'        => array( $s( $A1 ) ),
			'fields'        => array(),
			'auto_confirm'  => '1',
			'color'         => '#00ff00',
			'priority'      => '2',
			'visible'       => '1',
			'active'        => '1',
			'capacity'      => '5',
		)
	);
	$S8    = $ren[2]['_abs'];
	$ren[] = $save( 'rzv-rentals', $S5, array( 'name' => 'Prenájom s položkou', 'duration' => '60', 'resources' => array( $s( $R2 ) ), 'fields' => array( $s( $F3 ) ), 'active' => '1' ) );
	$ren[] = $save( 'rzv-rentals', $S7, array( 'name' => 'Bez kategórie', 'duration' => '15', 'resources' => array( $s( $R1 ) ) ) );

	/* Pracovníci. */
	$wrk   = array();
	$wrk[] = $save(
		'rzv-workers',
		0,
		array(
			'name'        => 'Mária Nová',
			'email'       => ' MARIA@Example.com ',
			'phone'       => '0905 333 444',
			'description' => 'Popis <b>tučne</b>',
			'photo'       => 'https://example.com/a b.jpg',
			'user_id'     => '1',
			'skill_mode'  => 'allow',
			'rules'       => array(
				'cat' => array( $s( $K1 ) ),
				'svc' => array( $s( $S2 ) ),
			),
			'services'    => array( $s( $S4 ) ),
			'hours'       => array(
				'custom' => '1',
				'days'   => array(
					1 => array( 'open' => '1', 'intervals' => '8:00-12:00; 13:00 - 17:30, zlé, 18:00-17:00' ),
					2 => array( 'open' => '1', 'intervals' => '' ),
					3 => array( 'intervals' => '10:00-11:00' ),
					7 => array( 'open' => '1', 'intervals' => '9:5-10:00,07:00-07:30' ),
				),
			),
			'color'       => '#123456',
			'notify'      => '',
			'priority'    => '4',
			'visible'     => '1',
			'active'      => '1',
		)
	);
	$W4    = $wrk[0]['_abs'];
	$wrk[] = $save( 'rzv-workers', 0, array( 'name' => 'Deny', 'email' => 'zly-email', 'skill_mode' => 'deny', 'rules' => array( 'svc' => array( $s( $S1 ), '0', $s( $S1 ) ) ), 'photo' => 'javascript:alert(1)', 'hours' => array(), 'color' => 'red' ) );
	$W5    = $wrk[1]['_abs'];
	$wrk[] = $save(
		'rzv-workers',
		$W1,
		array(
			'name'       => 'Eva Krásna',
			'email'      => 'eva@example.com',
			'phone'      => '+421900111222',
			'skill_mode' => 'manual',
			'services'   => array( $s( $S2 ), $s( $S3 ) ),
			'hours'      => array(
				'custom' => '',
				'days'   => array( 1 => array( 'open' => '1', 'intervals' => '08:00-12:00' ) ),
			),
			'user_id'    => '',
			'notify'     => '1',
			'priority'   => '2',
			'visible'    => '1',
			'active'     => '1',
		)
	);
	$wrk[] = $save( 'rzv-workers', $W2, array( 'name' => 'Ján Nový', 'skill_mode' => 'bogus', 'rules' => array( 'svc' => array( $s( $S1 ) ) ), 'user_id' => '1', 'active' => '1' ) );
	$wrk[] = $save( 'rzv-workers', $W3, array( 'name' => 'Oto Neaktívny', 'skill_mode' => 'manual', 'services' => array( $s( $S1 ) ), 'rules' => 'zlé' ) );

	/* Miestnosti a vybavenie. */
	$res   = array();
	$res[] = $save( 'rzv-resources', 0, array( 'name' => 'Kreslo', 'quantity' => '', 'services' => array( $s( $S1 ) ), 'active' => '1' ) );
	$R3    = $res[0]['_abs'];
	$res[] = $save( 'rzv-resources', $R1, array( 'name' => 'Laser', 'quantity' => '3', 'services' => array( $s( $S1 ), $s( $S2 ) ) ) );

	/* Otázky formulára. */
	$fld   = array();
	$fld[] = $save( 'rzv-fields', 0, array( 'label' => 'Vyberte farbu', 'type' => 'select', 'options' => "Červená\nModrá\n<b>Zelená</b>", 'help' => 'Pomoc <i>x</i>', 'required' => '1', 'expect' => 'Modrá', 'fail_message' => 'Len modrá.', 'applies' => 'selected', 'services' => array( $s( $S1 ) ), 'priority' => '1', 'active' => '1', 'all_services' => '1' ) );
	$F4    = $fld[0]['_abs'];
	$fld[] = $save( 'rzv-fields', $F1, array( 'label' => 'Ste tehotná?', 'type' => 'yesno', 'required' => '1', 'expect' => 'Nie', 'fail_message' => 'Zavolajte nám.', 'applies' => 'all', 'services' => array(), 'priority' => '2', 'active' => '1' ) );
	$fld[] = $save( 'rzv-fields', 0, array( 'label' => 'Bez typu', 'type' => '', 'applies' => '' ) );

	/* Blokované časy. */
	$blk   = array();
	$blk[] = $save( 'rzv-blocked', 0, array( 'worker_id' => '', 'resource_id' => $s( $R1 ), 'start_at' => '2099-03-01T10:00', 'end_at' => '2099-03-01T12:30', 'repeat_weekly' => '', 'repeat_until' => '', 'note' => 'Servis' ) );
	$blk[] = $save( 'rzv-blocked', 0, array( 'start_at' => '2099-03-01T10:00', 'end_at' => '2099-03-01T09:00' ) );
	$blk[] = $save( 'rzv-blocked', 0, array( 'start_at' => '2099-03-01T10:00', 'end_at' => '2099-03-01T10:00' ) );
	$blk[] = $save( 'rzv-blocked', 0, array( 'start_at' => 'zajtra', 'end_at' => '2099-03-01T10:00' ) );
	$blk[] = $save( 'rzv-blocked', 0, array( 'worker_id' => $s( $W1 ), 'start_at' => '2099-04-01 08:30:45', 'end_at' => '2099-04-01T09:15:59', 'repeat_weekly' => '1', 'repeat_until' => '2099-05-31', 'note' => 'Školenie' ) );
	$B5    = $blk[4]['_abs'];
	$blk[] = $save( 'rzv-blocked', $B1, array( 'worker_id' => '', 'resource_id' => '', 'start_at' => '2099-01-02T08:00', 'end_at' => '2099-01-10T18:00', 'repeat_until' => 'zlý', 'note' => '<b>Dovolenka</b> & "voľno"' ) );
	$blk[] = $save( 'rzv-blocked', 0, array( 'start_at' => '2020-05-01T10:00', 'end_at' => '2020-05-01T11:00', 'note' => 'Minulosť' ) );
	$B6    = $blk[6]['_abs'];

	/* Štítky. */
	$tag   = array();
	$tag[] = $save( 'rzv-tags', 0, array( 'name' => 'Nový <b>tag</b>', 'color' => 'zlá', 'alert' => '1', 'note' => 'Pozn "x"', 'priority' => '2' ) );
	$T3    = $tag[0]['_abs'];
	$tag[] = $save( 'rzv-tags', $T2, array( 'name' => 'Alergia', 'color' => '#ABC', 'alert' => '', 'note' => 'Zmena', 'priority' => '9' ) );

	/* Zákazníci. */
	$cus   = array();
	$cus[] = $save( 'rzv-customers', 0, array( 'first_name' => ' Lucia ', 'last_name' => 'Malá', 'email' => ' LUCIA@Example.COM ', 'phone' => '0905 123 456', 'tag_ids' => array( $s( $T1 ), $s( $T3 ) ), 'note' => "Poznámka\n<b>x</b>", 'marketing' => '1', 'blocked' => '', 'stats' => 'x' ) );
	$C4    = $cus[0]['_abs'];
	$cus[] = $save( 'rzv-customers', 0, array( 'first_name' => '', 'last_name' => '', 'phone' => '00421 900 000 000' ) );
	$cus[] = $save( 'rzv-customers', $C3, array( 'first_name' => 'Zuzana', 'last_name' => 'Aková', 'email' => 'zla-adresa', 'phone' => '+421 905 222 333', 'tag_ids' => array( $s( $T2 ) ), 'blocked' => '1' ) );
	$cus[] = $save( 'rzv-customers', $C1, array( 'first_name' => 'Jana', 'last_name' => 'Nováková', 'email' => 'jana@example.com', 'phone' => '', 'tag_ids' => array(), 'note' => 'Stála', 'marketing' => '' ) );
	$cus[] = $save( 'rzv-customers', $C2, array( 'first_name' => 'Peter', 'last_name' => 'Blokovaný', 'email' => 'peter@example.com', 'phone' => '0905111222', 'tag_ids' => array( $s( $T2 ), $s( $T1 ) ), 'blocked' => '1', 'marketing' => '1' ) );

	$out['saves'] = array(
		'rzv-categories' => $cat,
		'rzv-addons'     => $add,
		'rzv-services'   => $svc,
		'rzv-rentals'    => $ren,
		'rzv-workers'    => $wrk,
		'rzv-resources'  => $res,
		'rzv-fields'     => $fld,
		'rzv-blocked'    => $blk,
		'rzv-tags'       => $tag,
		'rzv-customers'  => $cus,
	);

	/* Zoznamy po uložení. */
	$out['lists'] = array();
	foreach ( $slugs as $slug => $t ) {
		$out['lists'][ $slug ] = $list( $slug, array() );
	}
	$out['lists'] += array(
		'rzv-services s=masáž'   => $list( 'rzv-services', array( 's' => 'masáž' ) ),
		'rzv-services s=prenáj'  => $list( 'rzv-services', array( 's' => 'prenáj' ) ),
		'rzv-rentals s=kresl'    => $list( 'rzv-rentals', array( 's' => 'kresl' ) ),
		'rzv-workers s=example'  => $list( 'rzv-workers', array( 's' => 'example' ) ),
		'rzv-workers s=0905'     => $list( 'rzv-workers', array( 's' => '0905' ) ),
		'rzv-customers s=nov'    => $list( 'rzv-customers', array( 's' => 'nov' ) ),
		'rzv-customers s=%'      => $list( 'rzv-customers', array( 's' => '%' ) ),
		'rzv-customers s=+421'   => $list( 'rzv-customers', array( 's' => '+421' ) ),
		'rzv-customers s=<b>'    => $list( 'rzv-customers', array( 's' => ' <b>nikto</b> ' ) ),
		'rzv-tags s=VIP'         => $list( 'rzv-tags', array( 's' => 'VIP' ) ),
		'rzv-blocked paged=2'    => $list( 'rzv-blocked', array( 'paged' => '2' ) ),
	);

	/* Formuláre. */
	$ids          = array(
		'rzv-services'   => array( $S1, $S2, $S3, $S6, $S7 ),
		'rzv-categories' => array( $K1, $K2, $K3, $K4 ),
		'rzv-workers'    => array( $W1, $W2, $W3, $W4, $W5 ),
		'rzv-addons'     => array( $A1, $A2, $A3 ),
		'rzv-resources'  => array( $R1, $R2, $R3 ),
		'rzv-fields'     => array( $F1, $F2, $F3, $F4 ),
		'rzv-blocked'    => array( $B1, $B2, $B3, $B4, $B5, $B6 ),
		'rzv-customers'  => array( $C1, $C2, $C3, $C4 ),
		'rzv-tags'       => array( $T1, $T2, $T3 ),
		'rzv-rentals'    => array( $S4, $S5, $S7, $S8 ),
	);
	$out['forms'] = array();
	foreach ( $ids as $slug => $list_ids ) {
		$t                                 = $slugs[ $slug ];
		$out['forms'][ $slug . ' new' ]    = $form( $slug, 0 );
		foreach ( $list_ids as $fid ) {
			$out['forms'][ $slug . ' ' . $rel( $t, $fid ) ] = $form( $slug, $fid );
		}
		$out['forms'][ $slug . ' missing' ] = $form( $slug, $base[ $t ] + 900 );
	}
	// Obrazovka služieb otvorí aj prenájom (Db::row nemá podmienku where).
	$out['forms']['rzv-services rental ' . $rel( 'services', $S4 )] = $form( 'rzv-services', $S4 );

	/* Zmazanie. */
	$out['delete'] = array(
		'rzv-services'   => $delete( 'rzv-services', $S6 ),
		'rzv-rentals'    => $delete( 'rzv-rentals', $S4 ),
		'rzv-categories' => $delete( 'rzv-categories', $K1 ),
		'rzv-workers'    => $delete( 'rzv-workers', $W4 ),
		'rzv-addons'     => $delete( 'rzv-addons', $A1 ),
		'rzv-resources'  => $delete( 'rzv-resources', $R1 ),
		'rzv-fields'     => $delete( 'rzv-fields', $F4 ),
		'rzv-blocked'    => $delete( 'rzv-blocked', $B2 ),
		'rzv-customers'  => $delete( 'rzv-customers', $C1 ),
		'rzv-tags'       => $delete( 'rzv-tags', $T1 ),
		'rzv-tags miss'  => $delete( 'rzv-tags', $base['tags'] + 900 ),
	);
	$out['delete']['bookings of deleted customer'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $tbl( 'bookings' ) . ' WHERE customer_id = %d', $C1 ) );
	$out['delete']['blocked of deleted resource']  = array_map( fn( $r ) => $rel( 'blocked', $r ), $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . $tbl( 'blocked' ) . ' WHERE resource_id = %d ORDER BY id', $R1 ) ) );
	$out['lists after delete']                     = array();
	foreach ( $slugs as $slug => $t ) {
		$out['lists after delete'][ $slug ] = $list( $slug, array() );
	}
	$out['forms after delete'] = array(
		'rzv-services ' . $rel( 'services', $S1 )        => $form( 'rzv-services', $S1 ),
		'rzv-categories ' . $rel( 'categories', $K3 )    => $form( 'rzv-categories', $K3 ),
		'rzv-workers ' . $rel( 'workers', $W1 )          => $form( 'rzv-workers', $W1 ),
		'rzv-customers ' . $rel( 'customers', $C1 )      => $form( 'rzv-customers', $C1 ),
	);

	/* Stránkovanie: 55 zákazníkov navyše. */
	for ( $i = 1; $i <= 55; $i++ ) {
		$ins(
			'customers',
			array(
				'first_name' => 'Klient',
				'last_name'  => sprintf( 'Strana %03d', $i ),
				'email'      => sprintf( 'strana%03d@example.com', $i ),
				'created_at' => '2026-01-01 00:00:00',
			)
		);
	}
	$p1            = $list( 'rzv-customers', array() );
	$p1['rows']    = array( count( $p1['rows'] ), $p1['rows'][0], $p1['rows'][49] );
	$out['paging'] = array(
		'page 1'    => $p1,
		'page 2'    => $list( 'rzv-customers', array( 'paged' => '2' ) ),
		'page 9'    => $list( 'rzv-customers', array( 'paged' => '9' ) ),
		'q page 1'  => $list( 'rzv-customers', array( 's' => 'Strana 05' ) ),
		'q paged=2' => $list( 'rzv-customers', array( 's' => 'strana0', 'paged' => '2' ) ),
	);

	$out['mails']  = $mails;
	$out['tables'] = array();
	foreach ( $tables as $t ) {
		$out['tables'][ $t ] = $dump( $t );
	}
	foreach ( array_keys( $pivots ) as $p ) {
		$out['tables'][ $p ] = $pairs( $p );
	}
	$out['tables']['worker_rules'] = $rules();
} finally {
	$wpdb->query( 'ROLLBACK' );
	if ( $depth ) {
		$depth->setValue( $conn, 0 );
	}
	$reset();
	Rezervacie\Tags::flush();
}

/* Odstránenie absolútnych ID pomocného kľúča _abs. */
$strip = function ( $v ) use ( &$strip ) {
	if ( ! is_array( $v ) ) {
		return $v;
	}
	$r = array();
	foreach ( $v as $k => $x ) {
		if ( '_abs' !== $k ) {
			$r[ $k ] = $strip( $x );
		}
	}
	return $r;
};
echo wp_json_encode( $strip( $out ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
