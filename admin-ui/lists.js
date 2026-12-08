/*
 * - admin-ui: zoznamy administrácie nad REST jadra: rezervácie, čakacia listina, hodnotenia a kontrola katalógu.
 * - Hostiteľ pripraví prvok #rzv-bookings, #rzv-waitlist, #rzv-ratings alebo #rzv-health (trieda wrap rzv-admin).
 * - Vo window.rzvListsHost hostiteľ odovzdá api, headers alebo nonce a query.
 * - Značky a triedy sú rovnaké ako vo vykreslení Bookings, Extras a Catalog v PHP pred F8g.
 * - Texty aj bunky pošle jadro; HTML buniek je HTML jadra a ostanú z neho len povolené značky a atribúty.
 * - Surové texty kontroly sa zobrazia ako po esc_html: entity sa zobrazia ako znaky, značky ako text.
 * - Filtre, odkazy filtra a stránkovanie sú obyčajné odkazy a formulár GET; stránka načíta údaje z parametrov adresy.
 * - Akcie (zmena stavu, zmazanie, odpoveď) idú cez REST a zoznam sa potom načíta znova.
 * - Nová rezervácia a úprava rezervácie (data-rzv-new, data-rzv-edit) obsluhuje admin-ui/calendar.js.
 * - Rýchlu opravu v kontrole (.rzv-quickfix) obsluhuje assets/admin.js delegovaním na document.
 * - Texty idú cez wp.i18n, ak ho hostiteľ načíta; inak ostanú anglické.
 */
( function () {
	'use strict';

	const I18N = ( window.wp && window.wp.i18n ) || { __: ( t ) => t };
	var __ = I18N.__;
	const H = window.rzvListsHost || {};
	const SCREENS = [ 'rzv-bookings', 'rzv-waitlist', 'rzv-ratings', 'rzv-health' ];
	const root = SCREENS.map( ( id ) => document.getElementById( id ) ).find( Boolean );
	if ( ! root ) return;
	const SCREEN = root.id;

	function h( tag, attrs, ...children ) {
		const n = document.createElement( tag );
		Object.entries( attrs || {} ).forEach( ( [ k, v ] ) => {
			if ( v === null || v === undefined || v === false ) return;
			if ( k === 'class' ) n.className = v;
			else if ( k.startsWith( 'on' ) && typeof v === 'function' ) n.addEventListener( k.slice( 2 ), v );
			else n.setAttribute( k, v === true ? '' : String( v ) );
		} );
		children.flat( Infinity ).forEach( ( c ) => {
			if ( c === null || c === undefined || c === false ) return;
			n.appendChild( c instanceof Node ? c : document.createTextNode( String( c ) ) );
		} );
		return n;
	}

	function str( v ) {
		if ( v === null || v === undefined || v === false ) return '';
		if ( v === true ) return '1';
		if ( typeof v === 'object' ) return '';
		return String( v );
	}

	/* Text ako po esc_html v PHP: platné entity sa zobrazia ako znaky, ostatné znaky ostanú. */
	const decoder = document.createElement( 'textarea' );
	function shown( v ) {
		const s = str( v );
		if ( s.indexOf( '&' ) < 0 ) return s;
		return s.replace( /&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);/gi, ( m ) => {
			decoder.innerHTML = m;
			return decoder.value;
		} );
	}

	/* Povolené značky v HTML z jadra; ostatné značky sa odstránia a ich text ostane. */
	const ALLOWED = {
		A: [ 'href', 'class', 'target', 'rel' ],
		BR: [],
		SMALL: [ 'class' ],
		STRONG: [],
		EM: [],
		CODE: [],
		P: [ 'class' ],
		SPAN: [ 'class' ],
	};
	function safeHref( v ) {
		const s = String( v || '' ).trim();
		return /^(https?:|mailto:|tel:|\/|#|\?|\.)/i.test( s ) || ! /^[a-z][a-z0-9+.-]*:/i.test( s ) ? s : null;
	}
	function cleanNodes( from, to ) {
		from.childNodes.forEach( ( c ) => {
			if ( c.nodeType === 3 ) {
				to.appendChild( document.createTextNode( c.nodeValue ) );
			} else if ( c.nodeType === 1 ) {
				const tag = c.tagName.toUpperCase();
				if ( ALLOWED[ tag ] ) {
					const el = document.createElement( tag.toLowerCase() );
					[ ...c.attributes ].forEach( ( at ) => {
						const a = at.name.toLowerCase();
						if ( ! ALLOWED[ tag ].includes( a ) ) return;
						let val = at.value;
						if ( a === 'href' ) val = safeHref( val );
						if ( a === 'target' && ! /^_(blank|self|parent|top)$/.test( val ) ) val = null;
						if ( val !== null ) el.setAttribute( a, val );
					} );
					cleanNodes( c, el );
					to.appendChild( el );
				} else if ( ! [ 'SCRIPT', 'STYLE', 'TEMPLATE', 'IFRAME', 'OBJECT', 'EMBED', 'NOSCRIPT', 'SVG', 'MATH' ].includes( tag ) ) {
					cleanNodes( c, to );
				}
			}
		} );
		return to;
	}
	function safeHtml( html, into ) {
		const t = document.createElement( 'template' );
		t.innerHTML = String( html || '' );
		return cleanNodes( t.content, into );
	}

	function request( path, params, body ) {
		let url = H.api + path + ( H.query || '' );
		Object.entries( params || {} ).forEach( ( [ k, v ] ) => {
			url += ( url.indexOf( '?' ) < 0 ? '?' : '&' ) + encodeURIComponent( k ) + '=' + encodeURIComponent( str( v ) );
		} );
		return fetch( url, {
			method: body ? 'POST' : 'GET',
			headers: Object.assign( { 'Content-Type': 'application/json' }, H.headers || { 'X-WP-Nonce': H.nonce } ),
			credentials: 'same-origin',
			body: body ? JSON.stringify( body ) : undefined,
		} )
			/* Chyba REST bez textu skončí ako „unknown error“. */
			.then( ( r ) => r.json().catch( () => ( {} ) ).then( ( j ) => {
				if ( ! r.ok ) throw new Error( ( j && j.message ) || '' );
				return j;
			} ) );
	}

	/* Parametre adresy stránky okrem page (filtre zoznamu). */
	function query() {
		const out = {};
		new URLSearchParams( window.location.search ).forEach( ( v, k ) => {
			if ( k !== 'page' ) out[ k ] = v;
		} );
		return out;
	}

	/* Aktuálna adresa (cesta a parametre) so zmenenými parametrami, ako add_query_arg v PHP. */
	function here( changes ) {
		const u = new URL( window.location.href );
		Object.entries( changes ).forEach( ( [ k, v ] ) => u.searchParams.set( k, str( v ) ) );
		return u.pathname + u.search;
	}

	function mount( nodes ) {
		root.replaceChildren( ...nodes );
		if ( root.querySelector( '.notice.is-dismissible' ) && window.jQuery ) window.jQuery( document ).trigger( 'wp-notice-added' );
	}

	function failed( err ) {
		const n = h( 'div', { class: 'notice notice-error' }, h( 'p', null, ( err && err.message ) || __( 'unknown error', 'rezervacie' ) ) );
		root.prepend( n );
		window.scrollTo( 0, 0 );
	}

	/* Akcia cez REST; po úspechu sa zoznam načíta znova. */
	let busy = false;
	function act( path, body, after ) {
		if ( busy ) return;
		busy = true;
		request( path, null, body || {} )
			.then( ( d ) => {
				busy = false;
				if ( after ) after( d || {} );
				load();
			} )
			.catch( ( err ) => {
				busy = false;
				failed( err );
			} );
	}

	function table( cls, columns, rows, empty ) {
		const tbody = h( 'tbody' );
		if ( ! rows.length ) tbody.append( h( 'tr', null, h( 'td', { colspan: columns.length }, str( empty ) ) ) );
		rows.forEach( ( r ) => tbody.append( r ) );
		return h( 'table', { class: cls },
			h( 'thead', null, h( 'tr', null, columns.map( ( c ) => h( 'th', null, str( c ) ) ) ) ),
			tbody
		);
	}

	function cells( list ) {
		return ( Array.isArray( list ) ? list : [] ).map( ( c ) => safeHtml( c, h( 'td' ) ) );
	}

	/* Výber s možnosťami [hodnota, text]; prvá možnosť (všetko) nie je nikdy označená, ako v PHP. */
	function select( name, options, current ) {
		return h( 'select', { name }, ( Array.isArray( options ) ? options : [] ).map( ( o, i ) => h( 'option', {
			value: str( o[ 0 ] ),
			selected: i > 0 && str( o[ 0 ] ) === str( current ) ? 'selected' : null,
		}, str( o[ 1 ] ) ) ) );
	}

	/* ---------- rezervácie ---------- */

	function download( q ) {
		request( '/admin/export', q )
			.then( ( d ) => {
				const a = h( 'a', { href: URL.createObjectURL( new Blob( [ str( d.csv ) ], { type: str( d.content_type ) } ) ), download: str( d.filename ) } );
				document.body.appendChild( a );
				a.click();
				a.remove();
			} )
			.catch( failed );
	}

	function pager( items ) {
		const out = [];
		( Array.isArray( items ) ? items : [] ).forEach( ( p, i ) => {
			if ( i ) out.push( '\n' );
			const href = p.page ? here( { paged: p.page } ) : null;
			if ( p.kind === 'current' ) out.push( h( 'span', { 'aria-current': 'page', class: 'page-numbers current' }, str( p.text ) ) );
			else if ( p.kind === 'dots' ) out.push( h( 'span', { class: 'page-numbers dots' }, str( p.text ) ) );
			else if ( p.kind === 'prev' ) out.push( h( 'a', { class: 'prev page-numbers', href }, str( p.text ) ) );
			else if ( p.kind === 'next' ) out.push( h( 'a', { class: 'next page-numbers', href }, str( p.text ) ) );
			else out.push( h( 'a', { class: 'page-numbers', href }, str( p.text ) ) );
		} );
		return out;
	}

	function bookingActions( b ) {
		const out = [];
		( Array.isArray( b.actions ) ? b.actions : [] ).forEach( ( a, i ) => {
			if ( i ) out.push( ' ' );
			if ( a.op === 'edit' ) {
				out.push( h( 'a', { href: '#', class: 'button button-small', 'data-rzv-edit': str( b.id ) }, str( a.label ) ) );
				return;
			}
			out.push( h( 'a', {
				class: 'button button-small',
				href: '#',
				onclick: ( e ) => {
					e.preventDefault();
					act( '/admin/bookings/' + encodeURIComponent( str( b.id ) ) + '/status', { status: a.status, notify: str( a.notify ) === '1' } );
				},
			}, str( a.label ) ) );
		} );
		return out;
	}

	function bookings( d ) {
		const f = d.filters || {};
		const v = f.values || {};
		const ex = d.export || {};
		const exportLink = h( 'a', {
			class: 'page-title-action',
			href: str( ex.url ) || '#',
			onclick: str( ex.url ) ? null : ( e ) => {
				e.preventDefault();
				download( ex.query || {} );
			},
		}, str( ex.label ) );
		const form = h( 'form', { method: 'get', class: 'rzv-filters' },
			h( 'input', { type: 'hidden', name: 'page', value: 'rzv-bookings' } ),
			v.customer_id ? [
				h( 'input', { type: 'hidden', name: 'customer_id', value: str( v.customer_id ) } ),
				f.customer_label ? [ h( 'strong', null, str( f.customer_label ) ), ' ' ] : null,
			] : null,
			h( 'label', null, str( f.from ) + ' ', h( 'input', { type: 'date', name: 'from', value: str( v.from ) } ) ), ' ',
			h( 'label', null, str( f.to ) + ' ', h( 'input', { type: 'date', name: 'to', value: str( v.to ) } ) ), ' ',
			select( 'status', f.status, v.status ), ' ',
			select( 'worker_id', f.worker_id, v.worker_id ), ' ',
			select( 'service_id', f.service_id, v.service_id ), ' ',
			h( 'input', { type: 'search', name: 'q', value: str( v.q ), placeholder: str( f.placeholder ) } ), ' ',
			h( 'button', { class: 'button' }, str( f.button ) ), ' ',
			h( 'a', { class: 'button-link', href: str( f.clear_url ) }, str( f.clear ) )
		);
		const rows = ( Array.isArray( d.rows ) ? d.rows : [] ).map( ( b ) => h( 'tr', null,
			cells( b.cells ),
			h( 'td', { class: 'rzv-actions-col' }, bookingActions( b ) )
		) );
		mount( [
			h( 'h1', { class: 'wp-heading-inline' }, str( d.title ) ), ' ',
			h( 'a', { href: '#', class: 'page-title-action', 'data-rzv-new': '' }, str( d.new ) ), ' ',
			exportLink,
			h( 'hr', { class: 'wp-header-end' } ),
			form,
			table( 'widefat striped rzv-table', d.columns || [], rows, d.empty ),
			h( 'div', { class: 'tablenav' }, h( 'div', { class: 'tablenav-pages' },
				h( 'span', { class: 'displaying-num' }, str( d.total ) ), ' ',
				pager( d.pager )
			) ),
		] );
	}

	/* ---------- čakacia listina ---------- */

	function waitlist( d ) {
		const rows = ( Array.isArray( d.rows ) ? d.rows : [] ).map( ( r ) => h( 'tr', null,
			cells( r.cells ),
			h( 'td', null, h( 'a', {
				class: 'button button-small button-link-delete',
				href: '#',
				onclick: ( e ) => {
					e.preventDefault();
					act( '/admin/waitlist/' + encodeURIComponent( str( r.id ) ) + '/delete' );
				},
			}, str( r.delete ) ) )
		) );
		mount( [
			h( 'h1', null, str( d.title ) ),
			d.notice ? safeHtml( d.notice.html, h( 'div', { class: str( d.notice.class ) } ) ) : null,
			table( 'widefat striped', d.columns || [], rows, d.empty ),
		].filter( Boolean ) );
	}

	/* ---------- hodnotenia ---------- */

	function ratingRow( r ) {
		const rp = r.reply || {};
		const text = h( 'textarea', { name: 'reply', rows: '2', class: 'large-text' } );
		text.textContent = str( rp.value );
		const form = h( 'form', {
			method: 'post',
			onsubmit: ( e ) => {
				e.preventDefault();
				act( '/admin/ratings/' + encodeURIComponent( str( r.id ) ) + '/reply', { reply: text.value }, ( res ) => {
					const url = here( { msg: str( res.msg ) || 'saved' } );
					if ( url !== window.location.pathname + window.location.search ) window.history.pushState( null, '', url );
				} );
			},
		},
		h( 'input', { type: 'hidden', name: 'reply_id', value: str( r.id ) } ),
		text,
		h( 'button', { class: 'button button-small' }, str( rp.button ) )
		);
		const actions = [];
		( Array.isArray( r.actions ) ? r.actions : [] ).forEach( ( a ) => {
			actions.push( h( 'a', {
				class: 'button button-small',
				href: '#',
				onclick: ( e ) => {
					e.preventDefault();
					if ( a.confirm && ! window.confirm( str( a.confirm ) ) ) return;
					const id = encodeURIComponent( str( r.id ) );
					if ( a.op === 'delete' ) act( '/admin/ratings/' + id + '/delete' );
					else act( '/admin/ratings/' + id + '/status', { status: a.op } );
				},
			}, str( a.label ) ), ' ' );
		} );
		const c = Array.isArray( r.cells ) ? r.cells : [];
		return h( 'tr', null,
			h( 'td', null,
				safeHtml( r.stars, h( 'span', { class: 'rzv-stars-admin' } ) ),
				null !== r.comment && undefined !== r.comment ? safeHtml( r.comment, h( 'p' ) ) : null,
				h( 'details', null, h( 'summary', null, str( rp.toggle ) ), form ),
				rp.shown ? h( 'p', { class: 'rzv-muted' }, safeHtml( rp.shown, h( 'em' ) ) ) : null
			),
			cells( c ),
			h( 'td', { class: 'rzv-actions-col' }, actions )
		);
	}

	function ratings( d ) {
		const filters = Array.isArray( d.filters ) ? d.filters : [];
		mount( [
			h( 'h1', null, str( d.title ) ),
			( Array.isArray( d.notices ) ? d.notices : [] ).map( ( n ) => safeHtml( n.html, h( 'div', { class: str( n.class ) } ) ) ),
			h( 'div', { class: 'rzv-kpis' }, ( Array.isArray( d.kpis ) ? d.kpis : [] ).map( ( k ) => h( 'div', { class: 'rzv-kpi' },
				h( 'span', null, str( k[ 0 ] ) ), h( 'strong', null, str( k[ 1 ] ) ), h( 'small', null, str( k[ 2 ] ) )
			) ) ),
			safeHtml( d.description, h( 'p', { class: 'description' } ) ),
			h( 'ul', { class: 'subsubsub' }, filters.map( ( f, i ) => h( 'li', null,
				h( 'a', { href: str( f.url ), class: f.current ? 'current' : null }, str( f.label ) ),
				i + 1 < filters.length ? ' | ' : null
			) ) ),
			table( 'widefat striped rzv-table', d.columns || [], ( Array.isArray( d.rows ) ? d.rows : [] ).map( ratingRow ), d.empty ),
		].flat() );
	}

	/* ---------- kontrola ---------- */

	function fix( r ) {
		const q = r.quick;
		const form = q ? h( 'form', { class: 'rzv-quickfix', 'data-type': shown( q.type ), 'data-id': str( q.id ), 'data-field': shown( q.field ) },
			h( 'input', { type: 'number', min: '0', step: str( q.step ), class: 'small-text', required: true } ),
			' ' + shown( q.unit ) + ' ',
			h( 'button', { class: 'button button-small button-primary' }, str( q.button ) )
		) : null;
		const link = r.link ? h( 'a', { class: 'button button-small', href: shown( r.link.url ) }, str( r.link.label ) ) : null;
		return h( 'td', { class: 'rzv-health__fix' }, form, ' ', link );
	}

	function health( d ) {
		const nodes = [
			h( 'h1', null, str( d.title ) ),
			h( 'p', { class: 'description' }, str( d.description ) ),
		];
		if ( d.ok ) {
			nodes.push( h( 'div', { class: 'notice notice-success inline' }, h( 'p', null, str( d.ok ) ) ) );
		}
		( Array.isArray( d.groups ) ? d.groups : [] ).forEach( ( g ) => {
			const rows = Array.isArray( g.rows ) ? g.rows : [];
			nodes.push( h( 'h2', { class: 'rzv-health__h rzv-health__h--' + str( g.level ) }, str( g.label ) + ' ', h( 'span', { class: 'count' }, '(' + rows.length + ')' ) ) );
			nodes.push( h( 'table', { class: 'widefat striped rzv-table rzv-health' },
				h( 'thead', null, h( 'tr', null, ( d.columns || [] ).map( ( c ) => h( 'th', { style: str( c[ 1 ] ) || null }, str( c[ 0 ] ) ) ) ) ),
				h( 'tbody', null, rows.map( ( r ) => h( 'tr', null,
					h( 'td', null, shown( r.what ) ),
					h( 'td', null, h( 'strong', null, shown( r.title ) ) ),
					h( 'td', null, shown( r.problem ) ),
					fix( r )
				) ) )
			) );
		} );
		mount( nodes );
	}

	/* ---------- načítanie ---------- */

	const VIEWS = {
		'rzv-bookings': [ '/admin/bookings', bookings ],
		'rzv-waitlist': [ '/admin/waitlist', waitlist ],
		'rzv-ratings': [ '/admin/ratings', ratings ],
		'rzv-health': [ '/admin/health', health ],
	};
	let seq = 0;
	function load() {
		const [ path, view ] = VIEWS[ SCREEN ];
		const my = ++seq;
		request( path, 'rzv-health' === SCREEN || 'rzv-waitlist' === SCREEN ? null : query() )
			.then( ( d ) => {
				if ( my === seq ) view( d || {} );
			} )
			.catch( ( err ) => {
				if ( my === seq ) failed( err );
			} );
	}

	window.addEventListener( 'popstate', load );
	load();
}() );
