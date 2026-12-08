/*
 * - admin-ui: obrazovka „Nastavenia rezervácií“ so záložkami nad REST (GET a POST /admin/settings).
 * - Hostiteľ pripraví prvok #rzv-settings (trieda wrap rzv-admin) a vo window.rzvSettingsHost odovzdá api, headers alebo nonce a query.
 * - Značky a triedy sú rovnaké ako vo vykreslení SettingsPage::render() v PHP pred F8c.
 * - Formulár sa odošle ako {tab, values} v rovnakom tvare, ako PHP formulár posielal pole s[...].
 * - Nezaškrtnuté zaškrtávacie pole v hodnotách chýba, ako pri odoslaní formulára HTML.
 * - Pomocný text poľa je HTML pluginu; ostanú z neho len značky code, a s href, strong, em a br.
 * - Texty idú cez wp.i18n, ak ho hostiteľ načíta; inak ostanú anglické.
 */
( function () {
	'use strict';

	const I18N = ( window.wp && window.wp.i18n ) || {
		__: ( t ) => t,
		sprintf( f, ...a ) {
			let i = 0;
			return String( f ).replace( /%(?:(\d+)\$)?[sd]/g, ( m, n ) => String( a[ n ? n - 1 : i++ ] ) );
		},
	};
	var __ = I18N.__, sprintf = I18N.sprintf;
	const H = window.rzvSettingsHost || {};
	const root = document.getElementById( 'rzv-settings' );
	if ( ! root ) return;

	/* Dni v poradí a s textami ako Crud::days(). */
	const DAYS = [
		[ 1, __( 'Monday', 'rezervacie' ) ],
		[ 2, __( 'Tuesday', 'rezervacie' ) ],
		[ 3, __( 'Wednesday', 'rezervacie' ) ],
		[ 4, __( 'Thursday', 'rezervacie' ) ],
		[ 5, __( 'Friday', 'rezervacie' ) ],
		[ 6, __( 'Saturday', 'rezervacie' ) ],
		[ 7, __( 'Sunday', 'rezervacie' ) ],
	];

	let data = null;
	let tab = 'general';
	/* Vlastné hlášky (uloženie, chyba); hlášky iných pluginov ostanú. */
	let own = [];

	/* Atribúty idú cez setAttribute, aby značky (value, checked, selected) boli ako v HTML z PHP. */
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

	/* Hodnota ako (string) v PHP. */
	function str( v ) {
		if ( v === null || v === undefined || v === false ) return '';
		if ( v === true ) return '1';
		if ( typeof v === 'object' ) return '';
		return String( v );
	}

	/* Pravdivosť ako (bool) alebo ! empty() v PHP: "0", "", 0, prázdne pole sú nepravda. */
	function truthy( v ) {
		if ( Array.isArray( v ) ) return v.length > 0;
		if ( v && typeof v === 'object' ) return Object.keys( v ).length > 0;
		return ! ( v === null || v === undefined || v === false || v === 0 || v === '' || v === '0' );
	}

	/* Povolené značky v pomocnom texte; ostatné značky sa odstránia a ich text ostane. */
	const ALLOWED = { CODE: [], A: [ 'href' ], STRONG: [], EM: [], BR: [] };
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
					ALLOWED[ tag ].forEach( ( a ) => {
						const val = a === 'href' ? safeHref( c.getAttribute( a ) ) : c.getAttribute( a );
						if ( c.hasAttribute( a ) && val !== null ) el.setAttribute( a, val );
					} );
					cleanNodes( c, el );
					to.appendChild( el );
				} else if ( tag !== 'SCRIPT' && tag !== 'STYLE' ) {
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

	/* Možnosti výberu: zoznam [ hodnota, text ] alebo objekt hodnota => text. */
	function optionPairs( o ) {
		if ( Array.isArray( o ) ) return o.map( ( p ) => ( Array.isArray( p ) ? [ str( p[ 0 ] ), str( p[ 1 ] ) ] : [ str( p && p.value ), str( p && p.label ) ] ) );
		return Object.entries( o || {} ).map( ( [ k, v ] ) => [ k, str( v ) ] );
	}

	/* Editor pracovného času ako Crud::hours_editor( $name, [ 'custom' => true, 'days' => $v ], false ). */
	function hoursEditor( name, v ) {
		const days = v && typeof v === 'object' ? v : {};
		const tbody = h( 'tbody', null, DAYS.map( ( [ n, label ] ) => {
			const d = days[ n ] || days[ String( n ) ] || { open: false, intervals: [] };
			const iv = ( Array.isArray( d.intervals ) ? d.intervals : [] ).map( ( i ) => str( i[ 0 ] ) + '-' + str( i[ 1 ] ) ).join( ', ' );
			return h( 'tr', null,
				h( 'th', null, label ),
				h( 'td', null, h( 'label', null, h( 'input', { type: 'checkbox', name: name + '[days][' + n + '][open]', value: '1', checked: truthy( d.open ) ? 'checked' : null } ), ' ' + __( 'open', 'rezervacie' ) ) ),
				h( 'td', null, h( 'input', { type: 'text', name: name + '[days][' + n + '][intervals]', value: iv || '09:00-17:00', placeholder: '09:00-12:00, 13:00-17:00', class: 'regular-text' } ) )
			);
		} ) );
		return h( 'div', { class: 'rzv-hours' },
			h( 'table', { class: 'rzv-hours-table' }, tbody ),
			h( 'p', { class: 'description' }, __( 'Separate multiple intervals with a comma (e.g. a lunch break). Format HH:MM-HH:MM.', 'rezervacie' ) )
		);
	}

	/* Tabuľka troch úrovní vernostného programu. */
	function levelsTable( name, v ) {
		const levels = Array.isArray( v ) ? v : ( v && typeof v === 'object' ? Object.values( v ) : [] );
		const rows = [];
		for ( let i = 0; i < 3; i++ ) {
			const l = levels[ i ] && typeof levels[ i ] === 'object' ? levels[ i ] : { name: '', min: '', discount: '' };
			rows.push( h( 'tr', null,
				h( 'td', null, h( 'input', { type: 'text', name: name + '[' + i + '][name]', value: str( l.name ) } ) ),
				h( 'td', null, h( 'input', { type: 'number', step: '0.01', min: '0', class: 'small-text', name: name + '[' + i + '][min]', value: str( l.min ) } ) ),
				h( 'td', null, h( 'input', { type: 'number', step: '0.5', min: '0', max: '100', class: 'small-text', name: name + '[' + i + '][discount]', value: str( l.discount ) } ) )
			) );
		}
		return h( 'table', { class: 'rzv-levels' },
			h( 'thead', null, h( 'tr', null, h( 'th', null, __( 'Name', 'rezervacie' ) ), h( 'th', null, __( 'From (visits / €)', 'rezervacie' ) ), h( 'th', null, __( 'Discount %', 'rezervacie' ) ) ) ),
			h( 'tbody', null, rows )
		);
	}

	/* Obsah bunky td pre jedno pole podľa typu (rovnaké značky ako printf v SettingsPage::render). */
	function control( f, v ) {
		const name = 's[' + f.key + ']';
		switch ( f.type || 'text' ) {
			case 'checkbox':
				return [ h( 'label', null, h( 'input', { type: 'checkbox', name, value: '1', checked: truthy( v ) ? 'checked' : null } ), ' ' + ( f.cb_label != null ? str( f.cb_label ) : __( 'Yes', 'rezervacie' ) ) ) ];
			case 'number':
				return [ h( 'input', { type: 'number', name, value: str( v ), class: 'small-text', step: f.step != null ? str( f.step ) : '1', min: '0' } ), ' ' + str( f.suffix ) ];
			case 'textarea':
				return [ h( 'textarea', { name, rows: parseInt( f.rows, 10 ) || ( f.rows == null ? 4 : 0 ), class: 'large-text' }, str( v ) ) ];
			case 'select':
				return [ h( 'select', { name }, optionPairs( f.options ).map( ( [ ok, ol ] ) => h( 'option', { value: ok, selected: str( v ) === ok ? 'selected' : null }, ol ) ) ) ];
			case 'color':
				return [ h( 'input', { type: 'color', name, value: str( v ) } ) ];
			case 'hours':
				return [ hoursEditor( name, v ) ];
			case 'levels':
				return [ levelsTable( name, v ) ];
			default:
				return [ h( 'input', { type: [ 'email', 'url' ].includes( f.type ) ? f.type : 'text', name, value: str( v ), class: f.class != null ? str( f.class ) : 'regular-text' } ) ];
		}
	}

	/* Odkaz na záložku: aktuálna adresa s iným parametrom tab. */
	function tabUrl( k ) {
		const u = new URL( window.location.href );
		u.searchParams.set( 'tab', k );
		return u.toString();
	}

	function currentTab() {
		const keys = data.tabs.map( ( t ) => t.key );
		const want = new URLSearchParams( window.location.search ).get( 'tab' ) || 'general';
		const k = String( want ).toLowerCase().replace( /[^a-z0-9_-]/g, '' );
		return keys.includes( k ) ? k : ( keys.includes( 'general' ) ? 'general' : keys[ 0 ] );
	}

	/* Poznámka pod záložkou z REST (notes): nadpis ako text, obsah ako HTML s povolenými značkami. */
	function note( k ) {
		const n = ( data.notes || {} )[ k ];
		if ( ! n || typeof n !== 'object' ) return [];
		return [ n.title ? h( 'h2', null, n.title ) : null, n.html ? safeHtml( n.html, h( 'p' ) ) : null ];
	}

	function placeholders() {
		return [
			h( 'h2', null, __( 'Template variables', 'rezervacie' ) ),
			h( 'ul', { class: 'rzv-placeholders' }, optionPairs( data.placeholders ).map( ( [ k, l ] ) => h( 'li', null, h( 'code', null, k ), ' ' + l ) ) ),
		];
	}

	function notice( kind, text ) {
		return h( 'div', { class: 'notice notice-' + kind + ( kind === 'success' ? ' is-dismissible' : '' ) }, h( 'p', null, text ) );
	}

	/* Hlavička ostane (WordPress za ňu presúva hlášky iných pluginov); zvyšok sa vykreslí nanovo. */
	function heading() {
		let h1 = root.querySelector( ':scope > h1' );
		if ( ! h1 ) {
			h1 = h( 'h1', null, __( 'Booking settings', 'rezervacie' ) );
			root.prepend( h1 );
		}
		return h1;
	}

	function clear() {
		own.forEach( ( n ) => n.remove() );
		own = [];
		root.querySelectorAll( ':scope > nav.nav-tab-wrapper, :scope > form, :scope > p' ).forEach( ( n ) => n.remove() );
	}

	function render( notices ) {
		heading();
		clear();
		tab = currentTab();
		const def = data.tabs.find( ( t ) => t.key === tab );
		const values = data.values || {};
		const nav = h( 'nav', { class: 'nav-tab-wrapper' }, data.tabs.map( ( t ) => h( 'a', {
			href: tabUrl( t.key ),
			class: 'nav-tab' + ( t.key === tab ? ' nav-tab-active' : '' ),
			onclick: ( e ) => {
				if ( e.ctrlKey || e.metaKey || e.shiftKey || e.button ) return;
				e.preventDefault();
				window.history.replaceState( null, '', tabUrl( t.key ) );
				render( [] );
			},
		}, t.label ) ) );
		const rows = ( def.fields || [] ).map( ( f ) => h( 'tr', null,
			h( 'th', { scope: 'row' }, f.label ),
			h( 'td', null, control( f, values[ f.key ] !== undefined ? values[ f.key ] : '' ), f.help ? safeHtml( f.help, h( 'p', { class: 'description' } ) ) : null )
		) );
		const form = h( 'form', { method: 'post', onsubmit: ( e ) => { e.preventDefault(); save( form, def ); } },
			h( 'table', { class: 'form-table', role: 'presentation' }, h( 'tbody', null, rows ) ),
			tab === 'emails' ? placeholders() : null,
			note( tab ),
			h( 'p', { class: 'submit' }, h( 'input', { type: 'submit', name: 'submit', id: 'submit', class: 'button button-primary', value: __( 'Save', 'rezervacie' ) } ) )
		);
		own = notices || [];
		root.append( ...own, nav, form );
		/* WordPress (common.js) pridá tlačidlo na zavretie hlášky. */
		if ( notices && notices.length && window.jQuery ) window.jQuery( document ).trigger( 'wp-notice-added' );
	}

	/* Názov s[a][b][c] => cesta [ a, b, c ]. */
	function path( name ) {
		const m = /^s\[([^\]]*)\]((?:\[[^\]]*\])*)$/.exec( name );
		if ( ! m ) return null;
		return [ m[ 1 ] ].concat( ( m[ 2 ].match( /\[([^\]]*)\]/g ) || [] ).map( ( p ) => p.slice( 1, -1 ) ) );
	}

	/* Hodnoty formulára v tvare poľa s[...] z PHP; úrovne (levels) ako zoznam riadkov. */
	function serialize( form, def ) {
		const out = {};
		[ ...form.elements ].forEach( ( el ) => {
			if ( ! el.name || el.disabled ) return;
			const p = path( el.name );
			if ( ! p ) return;
			if ( ( el.type === 'checkbox' || el.type === 'radio' ) && ! el.checked ) return;
			let o = out;
			p.slice( 0, -1 ).forEach( ( k ) => {
				if ( ! o[ k ] || typeof o[ k ] !== 'object' ) o[ k ] = {};
				o = o[ k ];
			} );
			o[ p[ p.length - 1 ] ] = el.value;
		} );
		( def.fields || [] ).forEach( ( f ) => {
			if ( f.type === 'levels' && out[ f.key ] && typeof out[ f.key ] === 'object' ) {
				out[ f.key ] = Object.keys( out[ f.key ] ).sort( ( a, b ) => a - b ).map( ( k ) => out[ f.key ][ k ] );
			}
		} );
		return out;
	}

	function request( method, body ) {
		return fetch( H.api + '/admin/settings' + ( H.query || '' ), {
			method,
			headers: Object.assign( { 'Content-Type': 'application/json' }, H.headers || { 'X-WP-Nonce': H.nonce } ),
			credentials: 'same-origin',
			body: body ? JSON.stringify( body ) : undefined,
		} )
			/* Chyba REST bez textu skončí ako „unknown error“. */
			.then( ( r ) => r.json().catch( () => ( {} ) ).then( ( j ) => { if ( ! r.ok ) throw new Error( ( j && j.message ) || '' ); return j; } ) );
	}

	function failed( err ) {
		/* translators: %s: error message */
		return notice( 'error', sprintf( __( 'Could not save: %s', 'rezervacie' ), ( err && err.message ) || __( 'unknown error', 'rezervacie' ) ) );
	}

	function save( form, def ) {
		const btn = form.querySelector( 'input[type=submit]' );
		btn.disabled = true;
		request( 'POST', { tab: def.key, values: serialize( form, def ) } )
			.then( ( res ) => {
				if ( res && res.values ) data.values = res.values;
				const list = [ notice( 'success', __( 'Settings saved.', 'rezervacie' ) ) ];
				if ( res && res.error ) list.push( notice( 'error', String( res.error ) ) );
				render( list );
				window.scrollTo( 0, 0 );
			} )
			.catch( ( err ) => {
				btn.disabled = false;
				own.forEach( ( n ) => n.remove() );
				own = [ failed( err ) ];
				root.insertBefore( own[ 0 ], root.querySelector( ':scope > nav.nav-tab-wrapper' ) );
				window.scrollTo( 0, 0 );
			} );
	}

	heading();
	request( 'GET' )
		.then( ( res ) => {
			if ( ! res || ! Array.isArray( res.tabs ) || ! res.tabs.length ) throw new Error( '' );
			data = res;
			render( [] );
		} )
		.catch( ( err ) => {
			clear();
			own = [ notice( 'error', ( err && err.message ) || __( 'unknown error', 'rezervacie' ) ) ];
			root.append( own[ 0 ] );
		} );
}() );
