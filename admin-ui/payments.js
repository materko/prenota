/*
 * - admin-ui: obrazovka „Platby“ so súčtom za mesiac, filtrom podľa stavu a tlačidlom „Prijaté“ nad REST /admin/payments.
 * - Hostiteľ pripraví prvok #rzv-payments (trieda wrap rzv-admin) a vo window.rzvPaymentsHost odovzdá api, headers alebo nonce, query a page.
 * - Značky a triedy sú rovnaké ako vo vykreslení Commerce::render_payments() v PHP pred F8d.
 * - Filter určuje parameter adresy status; odkazy filtra menia adresu cez history.pushState.
 * - Bunka „Za čo“ je HTML pluginu; ostanú z nej len značky a s href, br, small, strong, em, code a span s class.
 * - Texty idú cez wp.i18n, ak ho hostiteľ načíta; inak ostanú anglické.
 */
( function () {
	'use strict';

	const I18N = ( window.wp && window.wp.i18n ) || { __: ( t ) => t };
	var __ = I18N.__;
	const H = window.rzvPaymentsHost || {};
	const root = document.getElementById( 'rzv-payments' );
	if ( ! root ) return;

	function h( tag, attrs, ...children ) {
		const n = document.createElement( tag );
		Object.entries( attrs || {} ).forEach( ( [ k, v ] ) => {
			if ( v === null || v === undefined || v === false ) return;
			if ( k === 'class' ) n.className = v;
			else if ( k.startsWith( 'on' ) ) n.addEventListener( k.slice( 2 ), v );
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

	/* Povolené značky v bunke „Za čo“; ostatné značky sa odstránia a ich text ostane. */
	const ALLOWED = { A: [ 'href', 'target', 'class' ], BR: [], SMALL: [], STRONG: [], EM: [], CODE: [], SPAN: [ 'class' ] };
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
					/* Atribúty v poradí zo zdroja, aby značky boli ako v HTML z PHP. */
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

	function currentStatus() {
		return String( new URLSearchParams( window.location.search ).get( 'status' ) || '' ).toLowerCase().replace( /[^a-z0-9_-]/g, '' );
	}

	/* Adresa stránky platieb (H.page) s filtrom stavu; prázdny stav filter vynechá. */
	function pageUrl( status ) {
		const u = new URL( H.page || window.location.pathname, window.location.href );
		if ( status ) u.searchParams.set( 'status', status );
		else u.searchParams.delete( 'status' );
		return u.toString();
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
			.then( ( r ) => r.json().catch( () => ( {} ) ).then( ( j ) => { if ( ! r.ok ) throw new Error( ( j && j.message ) || '' ); return j; } ) );
	}

	function notice( kind, text ) {
		return h( 'div', { class: 'notice notice-' + kind }, h( 'p', null, text ) );
	}

	/* Nadpis ostane (WordPress za neho presúva hlášky iných pluginov); zvyšok sa vykreslí nanovo. */
	let own = [];
	function heading() {
		let h1 = root.querySelector( ':scope > h1' );
		if ( ! h1 ) {
			h1 = h( 'h1', null, __( 'Payments', 'rezervacie' ) );
			root.prepend( h1 );
		}
		return h1;
	}
	function mount( nodes ) {
		heading();
		own.forEach( ( n ) => n.remove() );
		/* Zástupný obsah hostiteľa (napr. „Loading…“) zmizne. */
		root.querySelectorAll( ':scope > p, :scope > ul.subsubsub, :scope > table' ).forEach( ( n ) => n.remove() );
		own = nodes;
		root.append( ...own );
	}

	/* „Received this month: %s“ so sumou v značke strong. */
	function received( sum ) {
		/* translators: %s: total amount received this month, formatted as money */
		const parts = String( __( 'Received this month: %s', 'rezervacie' ) ).split( /%(?:1\$)?s/ );
		return h( 'p', null, parts[ 0 ], h( 'strong', null, str( sum ) ), parts.slice( 1 ).join( '' ) );
	}

	function filters( list, status ) {
		const items = Array.isArray( list ) ? list : [];
		return h( 'ul', { class: 'subsubsub' }, items.map( ( f, i ) => {
			const k = str( Array.isArray( f ) ? f[ 0 ] : f && f.key );
			const href = pageUrl( k );
			return h( 'li', null,
				h( 'a', {
					href,
					class: status === k ? 'current' : null,
					onclick: ( e ) => {
						if ( e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey ) return;
						e.preventDefault();
						if ( href !== window.location.href ) window.history.pushState( null, '', href );
						load();
					},
				}, str( Array.isArray( f ) ? f[ 1 ] : f && f.label ) ),
				i + 1 < items.length ? ' | ' : null
			);
		} ) );
	}

	let busy = false;
	function markPaid( btn, id ) {
		if ( busy || ! window.confirm( __( 'Mark payment as received?', 'rezervacie' ) ) ) return;
		busy = true;
		btn.classList.add( 'disabled' );
		request( '/admin/payments/' + encodeURIComponent( id ) + '/paid', null, {} )
			.then( () => { busy = false; load(); } )
			.catch( ( err ) => {
				busy = false;
				btn.classList.remove( 'disabled' );
				own.filter( ( n ) => n.classList.contains( 'notice' ) ).forEach( ( n ) => n.remove() );
				const n = notice( 'error', ( err && err.message ) || __( 'unknown error', 'rezervacie' ) );
				own = [ n ].concat( own.filter( ( x ) => ! x.classList.contains( 'notice' ) ) );
				root.insertBefore( n, own[ 1 ] || null );
				window.scrollTo( 0, 0 );
			} );
	}

	function render( d, status ) {
		const rows = Array.isArray( d.rows ) ? d.rows : [];
		const tbody = h( 'tbody' );
		if ( ! rows.length ) tbody.append( h( 'tr', null, h( 'td', { colspan: 8 }, __( 'No payments.', 'rezervacie' ) ) ) );
		rows.forEach( ( p ) => {
			const pending = p.pending !== undefined ? !! p.pending : p.status === 'pending';
			tbody.append( h( 'tr', null,
				h( 'td', null, str( p.created ) ),
				safeHtml( p.what, h( 'td' ) ),
				h( 'td', null, h( 'strong', null, str( p.amount ) ) ),
				h( 'td', null, str( p.reference ) ),
				h( 'td', null, str( p.method ) ),
				h( 'td', null, h( 'span', { class: 'rzv-badge rzv-badge--p-' + str( p.status ) }, str( p.status_label || p.status ) ) ),
				h( 'td', null, str( p.paid_at ) || '—' ),
				h( 'td', null, pending ? h( 'a', { class: 'button button-small', href: '#', onclick: ( e ) => { e.preventDefault(); markPaid( e.currentTarget, p.id ); } }, __( 'Received', 'rezervacie' ) ) : null )
			) );
		} );
		const heads = [ __( 'Created', 'rezervacie' ), __( 'For', 'rezervacie' ), __( 'Amount', 'rezervacie' ), __( 'Ref.', 'rezervacie' ), __( 'Method', 'rezervacie' ), __( 'Status', 'rezervacie' ), __( 'Paid on', 'rezervacie' ), '' ];
		mount( [
			received( d.sum ),
			filters( d.filters, status ),
			h( 'table', { class: 'widefat striped rzv-table' },
				h( 'thead', null, h( 'tr', null, heads.map( ( t ) => h( 'th', null, t ) ) ) ),
				tbody
			),
		] );
	}

	let seq = 0;
	function load() {
		const status = currentStatus();
		const my = ++seq;
		request( '/admin/payments', { status } )
			.then( ( d ) => { if ( my === seq ) render( d || {}, status ); } )
			.catch( ( err ) => { if ( my === seq ) mount( [ notice( 'error', ( err && err.message ) || __( 'unknown error', 'rezervacie' ) ) ] ); } );
	}

	window.addEventListener( 'popstate', load );
	heading();
	load();
}() );
