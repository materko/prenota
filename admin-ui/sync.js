/*
 * - admin-ui: stránka Synchronizácia kalendárov nad REST jadra /admin/sync (zoznam, formulár a akcie).
 * - Hostiteľ pripraví prvok #rzv-sync (trieda wrap) a vo window.rzvSyncHost odovzdá api, headers alebo nonce a query.
 * - Značky a triedy sú rovnaké ako vo vykreslení Calendars::render v PHP pred F8g.
 * - Formulár alebo zoznam určujú parametre adresy edit a provider; po akcii ide stránka cez history.pushState na cieľ.
 * - Hlášku akcie stránka zobrazí raz, rovnako ako hlášku po presmerovaní v PHP.
 * - Texty a hodnoty z jadra sa zobrazia ako po esc_html a esc_attr: entity sa zobrazia ako znaky.
 * - Formuláre sa odošlú cez REST; nezaškrtnuté zaškrtávacie pole v údajoch chýba ako pri odoslaní formulára HTML.
 * - Pripojenie Google presmeruje prehliadač na adresu súhlasu z odpovede; návrat z Google obsluhuje hostiteľ.
 * - Texty idú cez wp.i18n, ak ho hostiteľ načíta; inak ostanú anglické.
 */
( function () {
	'use strict';

	const I18N = ( window.wp && window.wp.i18n ) || { __: ( t ) => t };
	var __ = I18N.__;
	const H = window.rzvSyncHost || {};
	const root = document.getElementById( 'rzv-sync' );
	if ( ! root ) return;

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

	/* Text ako po esc_html alebo esc_attr v PHP: platné entity sa zobrazia ako znaky, ostatné znaky ostanú. */
	const decoder = document.createElement( 'textarea' );
	function shown( v ) {
		const s = str( v );
		if ( s.indexOf( '&' ) < 0 ) return s;
		return s.replace( /&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);/gi, ( m ) => {
			decoder.innerHTML = m;
			return decoder.value;
		} );
	}

	/* Úvod aplikácie Google je HTML jadra; ostanú z neho len odkaz, zlom riadka a kód. */
	const ALLOWED = { A: [ 'href', 'target', 'rel' ], BR: [], CODE: [] };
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
						if ( a === 'href' && ! /^https?:/i.test( val ) ) val = null;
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

	function failed( err ) {
		root.prepend( h( 'div', { class: 'notice notice-error' }, h( 'p', null, ( err && err.message ) || __( 'unknown error', 'rezervacie' ) ) ) );
		window.scrollTo( 0, 0 );
	}

	/* Hláška poslednej akcie; zobrazí sa raz pri ďalšom vykreslení. */
	let pending = null;

	/* Výsledok akcie: presmerovanie na Google, alebo cieľ (zoznam či formulár) s hláškou. */
	function done( res ) {
		if ( res.redirect ) {
			window.location.assign( str( res.redirect ) );
			return;
		}
		pending = Array.isArray( res.notice ) ? res.notice : null;
		const u = new URL( window.location.href );
		[ 'edit', 'provider' ].forEach( ( k ) => u.searchParams.delete( k ) );
		if ( res.edit || str( res.provider ) ) {
			u.searchParams.set( 'edit', str( res.edit || 0 ) );
			u.searchParams.set( 'provider', str( res.provider ) );
		}
		if ( u.toString() !== window.location.href ) window.history.pushState( null, '', u.toString() );
		window.scrollTo( 0, 0 );
		load();
	}

	let busy = false;
	function act( path, body ) {
		if ( busy ) return;
		busy = true;
		request( path, null, body || {} )
			.then( ( res ) => {
				busy = false;
				done( res || {} );
			} )
			.catch( ( err ) => {
				busy = false;
				failed( err );
			} );
	}

	/* Polia formulára ako pri odoslaní HTML: nezaškrtnuté zaškrtávacie polia chýbajú. */
	function fields( form ) {
		const out = {};
		new FormData( form ).forEach( ( v, k ) => {
			if ( k !== 'submit' ) out[ k ] = String( v );
		} );
		return out;
	}

	function hidden( name, value ) {
		return h( 'input', { type: 'hidden', name, value: str( value ) } );
	}

	/* Malý formulár s jedným tlačidlom (synchronizovať teraz, zmazať, pripojiť Google). */
	function button( b, id ) {
		return h( 'form', {
			method: 'post',
			style: 'display:inline',
			onsubmit: ( e ) => {
				e.preventDefault();
				if ( b.confirm && ! window.confirm( str( b.confirm ) ) ) return;
				const paths = { now: '/admin/sync/' + id + '/now', delete: '/admin/sync/' + id + '/delete', google_connect: '/admin/sync/google-connect' };
				act( paths[ b.action ] );
			},
		},
		hidden( 'action', 'rezervacie_sync_' + str( b.action ) ),
		hidden( 'id', id ),
		h( 'button', { type: 'submit', class: str( b.class ) }, str( b.label ) )
		);
	}

	function control( c ) {
		if ( c.tag === 'select' ) {
			return h( 'select', { name: str( c.name ) }, ( Array.isArray( c.options ) ? c.options : [] ).map( ( o ) => h( 'option', {
				value: shown( o[ 0 ] ),
				selected: o[ 2 ] ? 'selected' : null,
			}, shown( o[ 1 ] ) ) ) );
		}
		if ( c.type === 'checkbox' ) {
			return h( 'label', { style: 'display:block;margin-bottom:6px' },
				h( 'input', { type: 'checkbox', name: str( c.name ), value: str( c.value ), checked: c.checked ? 'checked' : null } ),
				' ' + str( c.label )
			);
		}
		const attrs = {};
		[ 'type', 'class', 'name', 'autocomplete', 'readonly', 'onfocus', 'value', 'placeholder' ].forEach( ( k ) => {
			if ( c[ k ] !== undefined && c[ k ] !== null ) attrs[ k ] = 'value' === k ? shown( c[ k ] ) : str( c[ k ] );
		} );
		if ( attrs.readonly === '' ) attrs.readonly = true;
		return h( 'input', attrs );
	}

	function formTable( rows ) {
		return h( 'table', { class: 'form-table', role: 'presentation' }, h( 'tbody', null, ( Array.isArray( rows ) ? rows : [] ).map( ( r ) => h( 'tr', null,
			h( 'th', { scope: 'row' }, str( r.label ) ),
			h( 'td', null,
				( Array.isArray( r.controls ) ? r.controls : [] ).map( control ),
				( Array.isArray( r.help ) ? r.help : [] ).map( ( p ) => h( 'p', { class: 'description', style: str( p[ 1 ] ) || null }, shown( p[ 0 ] ) ) )
			)
		) ) ) );
	}

	function submit( s ) {
		return h( 'p', { class: 'submit' }, h( 'input', { type: 'submit', name: 'submit', id: 'submit', class: str( s[ 1 ] ), value: str( s[ 0 ] ) } ) );
	}

	function listView( d ) {
		const rows = ( Array.isArray( d.rows ) ? d.rows : [] ).map( ( c ) => h( 'tr', null,
			h( 'td', null, h( 'strong', null, h( 'a', { href: shown( c.url ) }, shown( c.name ) ) ), c.disabled ? [ ' ', h( 'em', null, str( c.disabled ) ) ] : null ),
			h( 'td', null, shown( c.type ) ),
			h( 'td', null, shown( c.worker ) ),
			h( 'td', null, shown( c.direction ) ),
			h( 'td', null, shown( c.last_sync ), c.error ? [ h( 'br' ), h( 'span', { style: 'color:#b32d2e' }, shown( c.error ) ) ] : null ),
			h( 'td', { style: 'white-space:nowrap' }, ( Array.isArray( c.buttons ) ? c.buttons : [] ).map( ( b, i ) => [ i ? ' ' : null, button( b, str( c.calendar_id ) ) ] ) )
		) );
		const tbody = h( 'tbody', null, rows );
		if ( ! rows.length ) tbody.append( h( 'tr', null, h( 'td', { colspan: 6 }, str( d.empty ) ) ) );
		const g = d.google_app || {};
		const app = h( 'form', {
			method: 'post',
			onsubmit: ( e ) => {
				e.preventDefault();
				act( '/admin/sync/google-app', fields( e.currentTarget ) );
			},
		}, hidden( 'action', 'rezervacie_sync_google_app' ), formTable( g.rows ), submit( g.submit || [] ) );
		const f = d.feeds || {};
		/* Formulár v odseku HTML parser vysunie za odsek a za ním ostane prázdny odsek; poradie je rovnaké. */
		return [
			h( 'p', null, str( d.intro ) ),
			h( 'p', null, ( Array.isArray( d.add ) ? d.add : [] ).map( ( a ) => [ h( 'a', { class: str( a.class ), href: shown( a.url ) }, str( a.label ) ), ' ' ] ) ),
			d.connect ? button( d.connect, '0' ) : null,
			h( 'p' ),
			h( 'table', { class: 'widefat striped' },
				h( 'thead', null, h( 'tr', null, ( d.columns || [] ).map( ( t ) => h( 'th', null, str( t ) ) ) ) ),
				tbody
			),
			h( 'h2', null, str( g.heading ) ),
			safeHtml( g.info, h( 'p' ) ),
			app,
			h( 'h2', null, str( f.heading ) ),
			h( 'p', null, str( f.intro ) ),
			formTable( f.rows ),
		];
	}

	function formView( d ) {
		const hd = d.hidden || {};
		const back = d.back || {};
		return [
			h( 'h2', null, shown( d.heading ) ),
			h( 'form', {
				method: 'post',
				onsubmit: ( e ) => {
					e.preventDefault();
					act( '/admin/sync/save', fields( e.currentTarget ) );
				},
			},
			hidden( 'action', hd.action ),
			hidden( 'id', hd.calendar_id ),
			h( 'input', { type: 'hidden', name: 'provider', value: shown( hd.provider ) } ),
			formTable( d.rows ),
			submit( d.submit || [] ),
			h( 'a', { href: shown( back.url ) }, str( back.label ) )
			),
		];
	}

	function render( d ) {
		const n = pending ? { type: 'error' === pending[ 0 ] ? 'error' : 'success', text: pending[ 1 ] } : d.notice;
		pending = null;
		root.replaceChildren(
			h( 'h1', null, str( d.title ) ),
			...( n ? [ h( 'div', { class: 'notice notice-' + ( 'error' === n.type ? 'error' : 'success' ) }, h( 'p', null, shown( n.text ) ) ) ] : [] ),
			...( 'form' === d.view ? formView( d ) : listView( d ) ).filter( Boolean )
		);
	}

	let seq = 0;
	function load() {
		const p = new URLSearchParams( window.location.search );
		const my = ++seq;
		const req = p.has( 'edit' )
			? request( '/admin/sync/form', { id: p.get( 'edit' ), provider: p.get( 'provider' ) || '' } )
			: request( '/admin/sync' );
		req.then( ( d ) => {
			if ( my === seq ) render( d || {} );
		} ).catch( ( err ) => {
			if ( my === seq ) failed( err );
		} );
	}

	window.addEventListener( 'popstate', load );
	load();
}() );
