/*
 * - admin-ui: obrazovka „Štatistiky“ nad REST GET /admin/stats (KPI, graf po dňoch, pracovníci, služby, heatmapa, stavy a zákazníci).
 * - Hostiteľ pripraví prvok #rzv-stats (triedy wrap rzv-admin rzv-stats) a vo window.rzvStatsHost odovzdá api, headers alebo nonce, query a page.
 * - Značky, triedy a inline štýly sú rovnaké ako vo vykreslení Stats::render() v PHP pred F8e.
 * - Čísla, sumy, dátumy a popisy prídu z REST ako hotové texty; skript ich len vypíše.
 * - Obdobie určujú parametre adresy preset, from a to; predvoľby a formulár menia adresu cez history.pushState.
 * - Texty skriptu idú cez wp.i18n, ak ho hostiteľ načíta; inak ostanú anglické.
 */
( function () {
	'use strict';

	const I18N = ( window.wp && window.wp.i18n ) || { __: ( t ) => t };
	var __ = I18N.__;
	const H = window.rzvStatsHost || {};
	const root = document.getElementById( 'rzv-stats' );
	if ( ! root ) return;

	/* Parametre adresy, ktoré určujú obdobie. */
	const KEYS = [ 'preset', 'from', 'to' ];

	function h( tag, attrs, ...children ) {
		const n = document.createElement( tag );
		Object.entries( attrs || {} ).forEach( ( [ k, v ] ) => {
			if ( v === null || v === undefined || v === false ) return;
			if ( k === 'class' ) n.className = v;
			else if ( k.startsWith( 'on' ) ) n.addEventListener( k.slice( 2 ), v );
			else n.setAttribute( k, v === true ? '' : String( v ) );
		} );
		children.flat( Infinity ).forEach( ( c ) => {
			if ( c === null || c === undefined || c === false || c === '' ) return;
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

	function list( v ) {
		return Array.isArray( v ) ? v : [];
	}

	/* Obdobie z adresy stránky: len parametre, ktoré v adrese sú. */
	function current() {
		const q = new URLSearchParams( window.location.search );
		const p = {};
		KEYS.forEach( ( k ) => { if ( q.has( k ) ) p[ k ] = q.get( k ); } );
		return p;
	}

	/* Adresa stránky štatistík (H.page) s parametrami query; staré parametre obdobia zmiznú. */
	function pageUrl( query ) {
		const u = new URL( H.page || window.location.pathname, window.location.href );
		KEYS.forEach( ( k ) => u.searchParams.delete( k ) );
		Object.entries( query || {} ).forEach( ( [ k, v ] ) => u.searchParams.set( k, str( v ) ) );
		return u.toString();
	}

	function go( href ) {
		if ( href !== window.location.href ) window.history.pushState( null, '', href );
		load();
	}

	function request( path, params ) {
		let url = H.api + path + ( H.query || '' );
		Object.entries( params || {} ).forEach( ( [ k, v ] ) => {
			url += ( url.indexOf( '?' ) < 0 ? '?' : '&' ) + encodeURIComponent( k ) + '=' + encodeURIComponent( str( v ) );
		} );
		return fetch( url, {
			method: 'GET',
			headers: Object.assign( { 'Content-Type': 'application/json' }, H.headers || { 'X-WP-Nonce': H.nonce } ),
			credentials: 'same-origin',
		} )
			/* Chyba REST bez textu skončí ako „unknown error“. */
			.then( ( r ) => r.json().catch( () => ( {} ) ).then( ( j ) => { if ( ! r.ok ) throw new Error( ( j && j.message ) || '' ); return j; } ) );
	}

	function notice( kind, text ) {
		return h( 'div', { class: 'notice notice-' + kind }, h( 'p', null, text ) );
	}

	/* Nadpis ostane (WordPress za neho presúva hlášky iných pluginov); zvyšok sa vykreslí nanovo. */
	let own = [];
	function heading( title ) {
		let h1 = root.querySelector( ':scope > h1' );
		if ( ! h1 ) {
			h1 = h( 'h1', null, __( 'Statistics', 'rezervacie' ) );
			root.prepend( h1 );
		}
		if ( title ) h1.textContent = title;
		return h1;
	}
	function mount( nodes, title ) {
		heading( title );
		own.forEach( ( n ) => n.remove() );
		/* Zástupný obsah hostiteľa (napr. „Loading…“) zmizne. */
		root.querySelectorAll( ':scope > p' ).forEach( ( n ) => n.remove() );
		own = nodes;
		root.append( ...own );
	}

	/* Klik bez modifikátora zmení adresu bez načítania stránky. */
	function follow( e ) {
		if ( e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey ) return;
		e.preventDefault();
		go( e.currentTarget.href );
	}

	/* Formulár obdobia: predvoľby, dátumy od – do a tlačidlo; odoslanie mení adresu ako formulár GET. */
	function filters( d ) {
		const labels = d.labels || {};
		return h( 'form', {
			method: 'get',
			class: 'rzv-filters',
			onsubmit: ( e ) => {
				e.preventDefault();
				const q = {};
				new FormData( e.currentTarget ).forEach( ( v, k ) => { q[ k ] = v; } );
				go( pageUrl( q ) );
			},
		},
		h( 'input', { type: 'hidden', name: 'page', value: str( d.page ) } ),
		list( d.presets ).map( ( p ) => [
			h( 'a', { class: 'button' + ( p.primary ? ' button-primary' : '' ), href: pageUrl( p.query ), onclick: follow }, str( p.label ) ),
			' ',
		] ),
		' ',
		h( 'label', null, str( labels.from ), ' ', h( 'input', { type: 'date', name: 'from', value: str( d.from ) } ) ),
		' ',
		h( 'label', null, str( labels.to ), ' ', h( 'input', { type: 'date', name: 'to', value: str( d.to ) } ) ),
		' ',
		h( 'button', { class: 'button' }, str( labels.show ) )
		);
	}

	function kpis( cards ) {
		return h( 'div', { class: 'rzv-kpis' }, list( cards ).map( ( c ) => h( 'div', { class: 'rzv-kpi' },
			h( 'span', null, str( c[ 0 ] ) ),
			h( 'strong', null, str( c[ 1 ] ) ),
			str( c[ 2 ] ) !== '' ? h( 'small', null, str( c[ 2 ] ) ) : null
		) ) );
	}

	function bars( b ) {
		return [
			h( 'h2', null, str( b.title ) ),
			h( 'div', { class: 'rzv-bars', role: 'img', 'aria-label': str( b.aria ) }, list( b.items ).map( ( x ) =>
				h( 'div', { class: 'rzv-bar' + ( x.weekend ? ' is-weekend' : '' ), title: str( x.title ) },
					h( 'i', { style: 'height:' + ( parseInt( x.height, 10 ) || 0 ) + '%' } ),
					h( 'span', null, str( x.label ) )
				)
			) ),
		];
	}

	function table( cls, columns, rows ) {
		return h( 'table', { class: cls },
			columns ? h( 'thead', null, h( 'tr', null, columns.map( ( c ) => h( 'th', null, c ) ) ) ) : null,
			h( 'tbody', null, rows )
		);
	}

	function staff( s ) {
		return [
			h( 'h2', null, str( s.title ) ),
			table( 'widefat striped', list( s.columns ).map( str ), list( s.rows ).map( ( w ) => {
				const util = parseInt( w.util, 10 ) || 0;
				return h( 'tr', null,
					h( 'td', null, str( w.name ) ),
					h( 'td', null, str( w.bookings ) ),
					h( 'td', null, str( w.revenue ) ),
					h( 'td', null,
						h( 'div', { class: 'rzv-meter' }, h( 'i', { style: 'width:' + util + '%' } ) ),
						' ' + util + ' % ',
						h( 'small', { class: 'rzv-muted' }, '(' + str( w.worked ) + ' h / ' + str( w.available ) + ' h)' )
					),
					h( 'td', null, str( w.rating ) )
				);
			} ) ),
		];
	}

	function services( s ) {
		const rows = list( s.rows );
		return [
			h( 'h2', null, str( s.title ) ),
			table( 'widefat striped', list( s.columns ).map( str ), rows.length ? rows.map( ( x ) => h( 'tr', null,
				h( 'td', null, str( x.name ), x.rental ? [ ' ', h( 'small', { class: 'rzv-muted' }, '(' + str( s.rental ) + ')' ) ] : null ),
				h( 'td', null, str( x.count ) ),
				h( 'td', null, str( x.revenue ) ),
				h( 'td', null, str( x.average ) )
			) ) : h( 'tr', null, h( 'td', { colspan: 4 }, '—' ) ) ),
		];
	}

	function heat( m ) {
		return [
			h( 'h2', null, str( m.title ) ),
			table( 'rzv-heat', [ '' ].concat( list( m.hours ).map( str ) ), list( m.rows ).map( ( r ) => h( 'tr', null,
				h( 'th', null, str( r.label ) ),
				list( r.cells ).map( ( c ) => h( 'td', { style: '--a:' + str( c.alpha ), title: str( c.title ) }, str( c.text ) ) )
			) ) ),
		];
	}

	function statuses( s ) {
		return [
			h( 'h2', null, str( s.title ) ),
			table( 'widefat striped', null, list( s.rows ).map( ( r ) => h( 'tr', null,
				h( 'td', null, h( 'span', { class: 'rzv-badge rzv-badge--' + str( r.key ) }, str( r.label ) ) ),
				h( 'td', null, str( r.count ) )
			) ) ),
		];
	}

	function customers( c ) {
		const rows = list( c.rows );
		return [
			h( 'h2', null, str( c.title ) ),
			table( 'widefat striped', null, rows.length ? rows.map( ( x ) => h( 'tr', null,
				h( 'td', null, h( 'a', { href: str( x.href ) }, str( x.name ) ) ),
				h( 'td', null, str( x.count ) + '×' ),
				h( 'td', null, str( x.revenue ) )
			) ) : h( 'tr', null, h( 'td', null, '—' ) ) ),
		];
	}

	function render( d ) {
		mount( [
			filters( d ),
			kpis( d.kpis ),
			...bars( d.bars || {} ),
			h( 'div', { class: 'rzv-stats-grid' },
				h( 'div', null, staff( d.staff || {} ), services( d.services || {} ) ),
				h( 'div', null, heat( d.heat || {} ), statuses( d.statuses || {} ), customers( d.customers || {} ) )
			),
		], str( d.title ) );
	}

	let seq = 0;
	function load() {
		const my = ++seq;
		request( '/admin/stats', current() )
			.then( ( d ) => { if ( my === seq ) render( d || {} ); } )
			.catch( ( err ) => { if ( my === seq ) mount( [ notice( 'error', ( err && err.message ) || __( 'unknown error', 'rezervacie' ) ) ] ); } );
	}

	window.addEventListener( 'popstate', load );
	heading();
	load();
}() );
