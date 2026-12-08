/*
 * - admin-ui: obrazovky CRUD administrácie nad REST /admin/crud/{slug} (služby, pracovníci, zákazníci, poukážky a ďalšie).
 * - Hostiteľ pripraví prvok #rzv-crud (trieda wrap rzv-admin, atribút data-slug) a vo window.rzvCrudHost odovzdá api, headers alebo nonce, query, slug a page.
 * - Značky a triedy sú rovnaké ako vo vykreslení Crud::render() v PHP pred F8d.
 * - Zoznam alebo formulár a hlášky určujú parametre adresy edit, new, msg, s a paged; prechody idú cez history.pushState.
 * - Formulár sa odošle ako {id, values, stay}, pričom values majú rovnaký tvar ako pole f[...] z PHP formulára.
 * - Nezaškrtnuté zaškrtávacie pole v hodnotách chýba, ako pri odoslaní formulára HTML.
 * - HTML buniek, úvodu, hlavičky a pomocných textov je HTML pluginu; ostanú z neho len povolené značky a atribúty.
 * - Odkaz s onclick ostane, len ak je onclick presne return confirm('…') ako z esc_js (odpojenie od cenníka).
 * - Zaškrtávacie polia v HTML polí (strom „čo pracovník robí“) ostanú a odošlú sa s formulárom.
 * - Prepínač vlastného času (.rzv-hours-custom) a strom „čo pracovník robí“ (.rzv-skills) obsluhuje tento súbor.
 * - Výber obrázka (.rzv-media-btn) obsluhuje hostiteľ; vo WordPresse assets/admin.js delegovaním na document (wp.media).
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
	var __ = I18N.__;
	const H = window.rzvCrudHost || {};
	const root = document.getElementById( 'rzv-crud' );
	if ( ! root ) return;
	const SLUG = String( H.slug || root.getAttribute( 'data-slug' ) || '' );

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

	/* Povolené značky a atribúty v HTML z REST; ostatné značky sa odstránia a ich text ostane. */
	const ALLOWED = {
		A: [ 'href', 'target', 'class', 'title', 'onclick' ],
		B: [], BR: [], CODE: [], EM: [], I: [], SMALL: [], STRONG: [],
		SPAN: [ 'class', 'style', 'title' ],
		P: [ 'class' ], DIV: [ 'class', 'data-mode' ], H3: [], H4: [],
		UL: [ 'class' ], OL: [], LI: [ 'class' ],
		LABEL: [], INPUT: [ 'type', 'class', 'name', 'value', 'checked' ],
		TABLE: [ 'class', 'style' ], THEAD: [], TBODY: [], TR: [ 'class' ], TH: [ 'colspan', 'scope' ], TD: [ 'colspan', 'class' ],
	};
	/* Obsah týchto značiek sa zahodí celý. */
	const DROP = [ 'SCRIPT', 'STYLE', 'TEMPLATE', 'IFRAME', 'OBJECT', 'EMBED', 'NOSCRIPT', 'SVG', 'MATH' ];
	function safeHref( v ) {
		const s = String( v || '' ).trim();
		return /^(https?:|mailto:|tel:|\/|#|\?|\.)/i.test( s ) || ! /^[a-z][a-z0-9+.-]*:/i.test( s ) ? s : null;
	}
	function safeAttr( name, v ) {
		if ( name === 'href' ) return safeHref( v );
		if ( name === 'style' ) return /url\s*\(|expression|javascript:|@import/i.test( v ) ? null : v;
		if ( name === 'target' ) return /^_(blank|self|parent|top)$/.test( v ) ? v : null;
		/* Len potvrdenie s textom z esc_js, bez ďalšieho kódu. */
		if ( name === 'onclick' ) return /^return confirm\('(?:[^'\\]|\\.)*'\)$/.test( v ) ? v : null;
		return v;
	}
	function cleanNodes( from, to ) {
		from.childNodes.forEach( ( c ) => {
			if ( c.nodeType === 3 ) {
				to.appendChild( document.createTextNode( c.nodeValue ) );
			} else if ( c.nodeType === 1 ) {
				const tag = c.tagName.toUpperCase();
				/* Vstup ostane len ako zaškrtávacie pole. */
				if ( ALLOWED[ tag ] && ! ( tag === 'INPUT' && String( c.getAttribute( 'type' ) ).toLowerCase() !== 'checkbox' ) ) {
					const el = document.createElement( tag.toLowerCase() );
					/* Atribúty v poradí zo zdroja, aby značky boli ako v HTML z PHP. */
					[ ...c.attributes ].forEach( ( at ) => {
						const a = at.name.toLowerCase();
						if ( ! ALLOWED[ tag ].includes( a ) ) return;
						const val = safeAttr( a, at.value );
						if ( val !== null ) el.setAttribute( a, val );
					} );
					cleanNodes( c, el );
					to.appendChild( el );
				} else if ( ! DROP.includes( tag ) ) {
					cleanNodes( c, to );
				}
			}
		} );
		return to;
	}
	/* HTML z REST ako zoznam uzlov (fragment) s povolenými značkami. */
	function safeHtml( html, into ) {
		const t = document.createElement( 'template' );
		t.innerHTML = String( html || '' );
		return cleanNodes( t.content, into || document.createDocumentFragment() );
	}

	/* Možnosti výberu: zoznam [ hodnota, text ] alebo objekt hodnota => text. */
	function optionPairs( o ) {
		if ( Array.isArray( o ) ) return o.map( ( p ) => ( Array.isArray( p ) ? [ str( p[ 0 ] ), str( p[ 1 ] ) ] : [ str( p && p.value ), str( p && p.label ) ] ) );
		return Object.entries( o || {} ).map( ( [ k, v ] ) => [ k, str( v ) ] );
	}

	/* ---------- adresa stránky a REST ---------- */

	/* Adresa stránky CRUD (H.page) s parametrami; prázdne hodnoty sa vynechajú. */
	function pageUrl( args ) {
		const u = new URL( H.page || window.location.pathname, window.location.href );
		Object.entries( args || {} ).forEach( ( [ k, v ] ) => {
			if ( v !== null && v !== undefined && v !== '' ) u.searchParams.set( k, String( v ) );
		} );
		return u.toString();
	}

	/* Aktuálna adresa so zmenenými parametrami; null parameter odstráni. */
	function hereUrl( args ) {
		const u = new URL( window.location.href );
		Object.entries( args || {} ).forEach( ( [ k, v ] ) => {
			if ( v === null ) u.searchParams.delete( k );
			else u.searchParams.set( k, String( v ) );
		} );
		return u.toString();
	}

	function state() {
		const p = new URLSearchParams( window.location.search );
		return {
			edit: p.has( 'edit' ) ? parseInt( p.get( 'edit' ), 10 ) || 0 : null,
			isNew: p.has( 'new' ),
			msg: String( p.get( 'msg' ) || '' ).toLowerCase().replace( /[^a-z0-9_-]/g, '' ),
			s: String( p.get( 's' ) || '' ).trim(),
			paged: Math.max( 1, parseInt( p.get( 'paged' ), 10 ) || 1 ),
		};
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
	const base = () => '/admin/crud/' + encodeURIComponent( SLUG );

	/* ---------- vykreslenie ---------- */

	/* Vlastné uzly: hlavička na začiatku prvku, telo na konci; hlášky iných pluginov medzi nimi ostanú. */
	let head = [];
	let body = [];
	let first = true;
	function mount( headNodes, bodyNodes ) {
		head.concat( body ).forEach( ( n ) => n.remove() );
		if ( first ) {
			/* Zástupný obsah hostiteľa (napr. „Loading…“) zmizne, cudzie hlášky ostanú. */
			[ ...root.childNodes ].forEach( ( n ) => {
				if ( ! ( n.nodeType === 1 && n.matches( 'div.notice, div.updated, div.error' ) ) ) n.remove();
			} );
			first = false;
		}
		head = headNodes;
		body = bodyNodes;
		root.prepend( ...head );
		root.append( ...body );
		if ( body.some( ( n ) => n.nodeType === 1 && n.classList.contains( 'notice' ) ) && window.jQuery ) window.jQuery( document ).trigger( 'wp-notice-added' );
	}

	function notice( kind, text ) {
		return h( 'div', { class: 'notice notice-' + kind + ( kind === 'success' ? ' is-dismissible' : '' ) }, h( 'p', null, text ) );
	}

	/* Hlášky ako Crud::notices() podľa parametra msg. */
	function notices( msg ) {
		if ( msg === 'saved' ) return [ notice( 'success', __( 'Saved.', 'rezervacie' ) ) ];
		if ( msg === 'deleted' ) return [ notice( 'success', __( 'Deleted.', 'rezervacie' ) ) ];
		return [];
	}

	/* Chyba namiesto vlastných hlášok; formulár a jeho hodnoty ostanú. */
	function flash( text ) {
		const n = notice( 'error', text || __( 'unknown error', 'rezervacie' ) );
		body = body.filter( ( x ) => {
			if ( x.nodeType === 1 && x.classList.contains( 'notice' ) ) {
				x.remove();
				return false;
			}
			return true;
		} );
		if ( body.length ) root.insertBefore( n, body[ 0 ] );
		else root.append( n );
		body.unshift( n );
		window.scrollTo( 0, 0 );
	}

	/* Odkaz v rámci obrazovky: bez modifikátora prejde cez pushState bez načítania stránky. */
	function navLink( href, attrs, ...children ) {
		return h( 'a', Object.assign( {}, attrs, {
			href,
			onclick: ( e ) => {
				if ( e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey ) return;
				e.preventDefault();
				go( href );
			},
		} ), ...children );
	}

	/* Stránkovanie ako paginate_links() (end_size 1, mid_size 2, predchádzajúca a ďalšia). */
	function pagination( cur, total ) {
		const at = ( n ) => hereUrl( { paged: n, msg: null } );
		const out = [];
		/* Texty sú z domény WordPressu (paginate_links), plugin ich neprekladá. */
		if ( cur > 1 ) out.push( navLink( at( cur - 1 ), { class: 'prev page-numbers' }, '« Previous' ) );
		let dots = false;
		for ( let n = 1; n <= total; n++ ) {
			if ( n === cur ) {
				out.push( h( 'span', { 'aria-current': 'page', class: 'page-numbers current' }, String( n ) ) );
				dots = true;
			} else if ( n <= 1 || ( n >= cur - 2 && n <= cur + 2 ) || n > total - 1 ) {
				out.push( navLink( at( n ), { class: 'page-numbers' }, String( n ) ) );
				dots = true;
			} else if ( dots ) {
				out.push( h( 'span', { class: 'page-numbers dots' }, '…' ) );
				dots = false;
			}
		}
		if ( cur < total ) out.push( navLink( at( cur + 1 ), { class: 'next page-numbers' }, 'Next »' ) );
		const joined = [];
		out.forEach( ( n, i ) => { if ( i ) joined.push( '\n' ); joined.push( n ); } );
		return h( 'div', { class: 'tablenav' }, h( 'div', { class: 'tablenav-pages' }, joined ) );
	}

	/* Zoznam ako Crud::table(). */
	function renderList( d, st ) {
		const hd = [ h( 'h1', { class: 'wp-heading-inline' }, str( d.title ) ) ];
		if ( d.can_add ) hd.push( document.createTextNode( ' ' ), navLink( pageUrl( { new: 1 } ), { class: 'page-title-action' }, __( 'Add', 'rezervacie' ) ) );
		if ( d.header_html ) hd.push( ...safeHtml( d.header_html ).childNodes );
		hd.push( h( 'hr', { class: 'wp-header-end' } ) );

		const bd = notices( st.msg );
		if ( d.intro ) bd.push( safeHtml( d.intro, h( 'p', { class: 'description' } ) ) );
		if ( d.search ) {
			const input = h( 'input', { type: 'search', name: 's', value: str( d.q ), placeholder: __( 'Search…', 'rezervacie' ) } );
			bd.push( h( 'form', {
				method: 'get',
				class: 'rzv-search',
				onsubmit: ( e ) => { e.preventDefault(); go( pageUrl( { s: input.value.trim() } ) ); },
			}, h( 'input', { type: 'hidden', name: 'page', value: SLUG } ), input, ' ', h( 'button', { class: 'button' }, __( 'Search', 'rezervacie' ) ) ) );
		}
		const cols = Array.isArray( d.columns ) ? d.columns : [];
		const rows = Array.isArray( d.rows ) ? d.rows : [];
		const tbody = h( 'tbody' );
		if ( ! rows.length ) tbody.append( h( 'tr', null, h( 'td', { colspan: cols.length + 1 }, __( 'Nothing yet.', 'rezervacie' ) ) ) );
		rows.forEach( ( r ) => {
			const tr = h( 'tr' );
			cols.forEach( ( c, i ) => tr.append( safeHtml( ( r.cells || [] )[ i ], h( 'td' ) ) ) );
			tr.append( h( 'td', { class: 'rzv-actions-col' }, actions( r ) ) );
			tbody.append( tr );
		} );
		bd.push( h( 'table', { class: 'widefat striped rzv-table' },
			h( 'thead', null, h( 'tr', null, cols.map( ( l ) => h( 'th', null, str( Array.isArray( l ) ? l[ 0 ] : l ) ) ), h( 'th', { class: 'rzv-actions-col' } ) ) ),
			tbody
		) );
		const pages = parseInt( d.pages, 10 ) || 0;
		if ( pages > 1 ) bd.push( pagination( Math.min( Math.max( 1, parseInt( d.page, 10 ) || st.paged ), pages ), pages ) );
		mount( hd, bd );
	}

	/* Tlačidlá riadka: akcie z REST, potom Upraviť a Zmazať (ako row_actions a Crud::table). */
	function actions( r ) {
		const out = [];
		( Array.isArray( r.actions ) ? r.actions : [] ).forEach( ( a ) => {
			if ( a.op ) {
				out.push( h( 'a', {
					class: 'button button-small',
					href: '#',
					onclick: ( e ) => {
						e.preventDefault();
						if ( a.confirm && ! window.confirm( str( a.confirm ) ) ) return;
						rowPost( e.currentTarget, '/action', { id: r.id, op: a.op }, () => go( hereUrl( { msg: 'saved' } ) ) );
					},
				}, str( a.label ) ), ' ' );
			} else {
				out.push( h( 'a', { class: 'button button-small', target: a.target || null, href: safeHref( a.href ) || '#' }, str( a.label ) ), ' ' );
			}
		} );
		out.push( navLink( pageUrl( { edit: r.id } ), { class: 'button button-small' }, __( 'Edit', 'rezervacie' ) ), ' ' );
		out.push( h( 'a', {
			class: 'button button-small button-link-delete',
			href: '#',
			onclick: ( e ) => {
				e.preventDefault();
				if ( ! window.confirm( __( 'Delete this?', 'rezervacie' ) ) ) return;
				rowPost( e.currentTarget, '/delete', { id: r.id }, () => go( pageUrl( { msg: 'deleted' } ) ) );
			},
		}, __( 'Delete', 'rezervacie' ) ) );
		return out;
	}

	let busy = false;
	function rowPost( btn, path, payload, done ) {
		if ( busy ) return;
		busy = true;
		btn.classList.add( 'disabled' );
		request( base() + path, null, payload )
			.then( () => { busy = false; done(); } )
			.catch( ( err ) => { busy = false; btn.classList.remove( 'disabled' ); flash( err && err.message ); } );
	}

	/* ---------- formulár ---------- */

	/* Editor pracovného času ako Crud::hours_editor( $name, $val, true ). */
	function hoursEditor( name, val ) {
		let data = val;
		if ( typeof data === 'string' ) {
			try { data = JSON.parse( data ); } catch ( e ) { data = {}; }
		}
		data = data && typeof data === 'object' ? data : {};
		const custom = truthy( data.custom );
		const days = data.days && typeof data.days === 'object' ? data.days : {};
		const tbody = h( 'tbody', null, DAYS.map( ( [ n, label ] ) => {
			const d = days[ n ] || days[ String( n ) ] || { open: false, intervals: [] };
			const iv = ( Array.isArray( d.intervals ) ? d.intervals : [] ).map( ( i ) => str( i[ 0 ] ) + '-' + str( i[ 1 ] ) ).join( ', ' );
			return h( 'tr', null,
				h( 'th', null, label ),
				h( 'td', null, h( 'label', null, h( 'input', { type: 'checkbox', name: name + '[days][' + n + '][open]', value: '1', checked: truthy( d.open ) ? 'checked' : null } ), ' ' + __( 'open', 'rezervacie' ) ) ),
				h( 'td', null, h( 'input', { type: 'text', name: name + '[days][' + n + '][intervals]', value: iv || '09:00-17:00', placeholder: '09:00-12:00, 13:00-17:00', class: 'regular-text' } ) )
			);
		} ) );
		const table = h( 'table', { class: 'rzv-hours-table' + ( custom ? '' : ' is-disabled' ) }, tbody );
		return h( 'div', { class: 'rzv-hours' },
			h( 'p', null, h( 'label', null,
				h( 'input', {
					type: 'checkbox', name: name + '[custom]', value: '1', class: 'rzv-hours-custom', checked: custom ? 'checked' : null,
					/* Bez vlastného času je tabuľka sivá (ako predtým assets/admin.js). */
					onchange: ( e ) => table.classList.toggle( 'is-disabled', ! e.target.checked ),
				} ),
				' ' + __( 'Custom hours (otherwise the business hours apply)', 'rezervacie' )
			) ),
			table,
			h( 'p', { class: 'description' }, __( 'Separate multiple intervals with a comma (e.g. a lunch break). Format HH:MM-HH:MM.', 'rezervacie' ) )
		);
	}

	/* Vstupný prvok poľa podľa typu ako Crud::field(). */
	function field( f, val ) {
		const name = 'f[' + f.key + ']';
		const id = 'rzv-f-' + f.key;
		const req = f.required ? true : null;
		switch ( f.type || 'text' ) {
			case 'textarea':
				return [ h( 'textarea', { id, name, rows: f.rows != null ? parseInt( f.rows, 10 ) || 0 : 4, class: 'large-text', required: req }, str( val ) ) ];
			case 'number':
				return [ h( 'input', { type: 'number', id, name, value: str( val ), class: 'small-text', step: f.step != null ? str( f.step ) : '1', min: str( f.min ), required: req } ), f.suffix != null ? ' ' + str( f.suffix ) : null ];
			case 'decimal':
				return [ h( 'input', { type: 'number', id, name, value: str( val ), class: 'small-text', step: '0.01', min: '0', required: req } ) ];
			case 'money':
				return [ h( 'input', { type: 'number', id, name, value: str( val ), class: 'small-text', step: '0.01', min: '0', required: req } ), ' ' + str( f.currency ) ];
			case 'checkbox':
				return [ h( 'label', null, h( 'input', { type: 'checkbox', id, name, value: '1', checked: truthy( val ) ? 'checked' : null } ), ' ' + ( f.cb_label != null ? str( f.cb_label ) : __( 'Yes', 'rezervacie' ) ) ) ];
			case 'select':
				return [ h( 'select', { id, name, required: req },
					f.nullable ? h( 'option', { value: '' }, __( '— none selected —', 'rezervacie' ) ) : null,
					optionPairs( f.options ).map( ( [ k, l ] ) => h( 'option', { value: k, selected: str( val ) === k ? 'selected' : null }, l ) )
				) ];
			case 'multi': {
				const opts = optionPairs( f.options );
				const chosen = ( Array.isArray( val ) ? val : ( val && typeof val === 'object' ? Object.values( val ) : [] ) ).map( ( x ) => parseInt( x, 10 ) );
				return [ h( 'div', { class: 'rzv-multi' },
					opts.length ? null : h( 'em', null, __( 'Nothing to select yet.', 'rezervacie' ) ),
					opts.map( ( [ k, l ] ) => h( 'label', null, h( 'input', { type: 'checkbox', name: name + '[]', value: k, checked: chosen.includes( parseInt( k, 10 ) ) ? 'checked' : null } ), ' ' + l ) )
				) ];
			}
			case 'color':
				return [ h( 'input', { type: 'color', id, name, value: str( val ) || '#c2185b' } ) ];
			case 'datetime':
				return [ h( 'input', { type: 'datetime-local', id, name, value: str( val ) ? str( val ).slice( 0, 16 ).replace( ' ', 'T' ) : '', required: req } ) ];
			case 'date':
				return [ h( 'input', { type: 'date', id, name, value: str( val ), required: req } ) ];
			case 'hours':
				return [ hoursEditor( name, val ) ];
			case 'media':
				return [ h( 'input', { type: 'url', id, name, value: str( val ), class: 'regular-text rzv-media-input' } ), ' ', h( 'button', { type: 'button', class: 'button rzv-media-btn', 'data-target': id }, __( 'Select', 'rezervacie' ) ) ];
			default:
				return [ h( 'input', { type: [ 'email', 'tel', 'url' ].includes( f.type ) ? f.type : 'text', id, name, value: str( val ), class: 'regular-text', required: req } ) ];
		}
	}

	/* Formulár ako Crud::form(). */
	function renderForm( d, st, id ) {
		if ( d.not_found ) {
			mount( [], [ h( 'p', null, __( 'Record not found.', 'rezervacie' ) ) ] );
			return;
		}
		const values = d.values || {};
		const htmls = d.html || {};
		const rows = ( Array.isArray( d.fields ) ? d.fields : [] ).map( ( f ) => {
			if ( f.type === 'html' ) return h( 'tr', null, h( 'th' ), safeHtml( htmls[ f.key ], h( 'td' ) ) );
			const v = values[ f.key ] !== undefined && values[ f.key ] !== null ? values[ f.key ] : ( f.type === 'multi' ? [] : '' );
			return h( 'tr', null,
				h( 'th', { scope: 'row' }, h( 'label', { for: 'rzv-f-' + f.key }, str( f.label ) + ( f.required ? ' *' : '' ) ) ),
				h( 'td', null, field( f, v ), f.help ? safeHtml( f.help, h( 'p', { class: 'description' } ) ) : null )
			);
		} );
		let stay = false;
		const saveBtn = h( 'button', { class: 'button button-primary', onclick: () => { stay = false; } }, __( 'Save', 'rezervacie' ) );
		const stayBtn = h( 'button', { class: 'button', name: 'stay', value: '1', onclick: () => { stay = true; } }, __( 'Save and continue', 'rezervacie' ) );
		const form = h( 'form', {
			method: 'post',
			class: 'rzv-form',
			onsubmit: ( e ) => {
				e.preventDefault();
				const s = e.submitter ? e.submitter === stayBtn : stay;
				stay = false;
				save( form, id, s, [ saveBtn, stayBtn ] );
			},
		},
		h( 'input', { type: 'hidden', name: 'rzv_crud', value: SLUG } ),
		h( 'input', { type: 'hidden', name: 'id', value: String( id ) } ),
		h( 'table', { class: 'form-table', role: 'presentation' }, h( 'tbody', null, rows ) ),
		d.form_after ? safeHtml( d.form_after ) : null,
		h( 'p', { class: 'submit' }, saveBtn, ' ', stayBtn )
		);
		mount( [ h( 'h1', null, str( d.title ) ) ], [
			...notices( st.msg ),
			h( 'p', null, navLink( pageUrl(), null, '← ' + __( 'Back to list', 'rezervacie' ) ) ),
			form,
		] );
		skills( form );
	}

	/* Pracovník: čo robí (všetko / len vybrané / všetko okrem / ručne), ako predtým assets/admin.js po načítaní stránky. */
	function skills( form ) {
		const box = form.querySelector( '.rzv-skills' );
		if ( ! box ) return;
		let modeSel = null;
		try {
			modeSel = document.querySelector( box.getAttribute( 'data-mode' ) );
		} catch ( e ) {
			modeSel = null;
		}
		let manualRow = document.querySelector( '[name="f[services][]"]' );
		manualRow = manualRow ? manualRow.closest( 'tr' ) : null;
		const sync = () => {
			const m = modeSel ? modeSel.value : 'manual';
			const rules = m === 'allow' || m === 'deny';
			box.closest( 'tr' ).style.display = rules ? '' : 'none';
			if ( manualRow ) manualRow.style.display = m === 'manual' ? '' : 'none';
			box.className = 'rzv-skills rzv-skills--' + m;
			const legend = box.querySelector( '.rzv-skills__legend' );
			if ( legend ) {
				legend.textContent = m === 'allow'
					? __( 'Check what the staff member DOES. They do not do anything else.', 'rezervacie' )
					: __( 'Check what the staff member DOES NOT do. They do everything else – including services added later.', 'rezervacie' );
			}
			box.querySelectorAll( '.rzv-skills__catbox' ).forEach( ( cb ) => {
				cb.closest( 'li' ).classList.toggle( 'is-whole', cb.checked );
			} );
		};
		if ( modeSel ) modeSel.addEventListener( 'change', sync );
		box.addEventListener( 'change', sync );
		sync();
	}

	/* Názov f[a][b][] => cesta [ a, b, '' ]; prázdny kľúč znamená ďalšiu položku zoznamu. */
	function path( name ) {
		const m = /^f\[([^\]]*)\]((?:\[[^\]]*\])*)$/.exec( name );
		if ( ! m ) return null;
		return [ m[ 1 ] ].concat( ( m[ 2 ].match( /\[([^\]]*)\]/g ) || [] ).map( ( p ) => p.slice( 1, -1 ) ) );
	}

	/* Hodnoty formulára v tvare poľa f[...] z PHP. */
	function serialize( form ) {
		const out = {};
		[ ...form.elements ].forEach( ( el ) => {
			if ( ! el.name || el.disabled || el.tagName === 'BUTTON' ) return;
			const p = path( el.name );
			if ( ! p ) return;
			if ( ( el.type === 'checkbox' || el.type === 'radio' ) && ! el.checked ) return;
			let o = out;
			for ( let i = 0; i < p.length - 1; i++ ) {
				const k = p[ i ];
				if ( Array.isArray( o ) ) break;
				if ( ! o[ k ] || typeof o[ k ] !== 'object' ) o[ k ] = p[ i + 1 ] === '' ? [] : {};
				o = o[ k ];
			}
			const last = p[ p.length - 1 ];
			if ( Array.isArray( o ) ) o.push( el.value );
			else if ( last !== '' ) o[ last ] = el.value;
		} );
		return out;
	}

	function save( form, id, stay, buttons ) {
		buttons.forEach( ( b ) => { b.disabled = true; } );
		request( base() + '/save', null, { id, values: serialize( form ), stay: !! stay } )
			.then( ( res ) => {
				const nid = parseInt( res && res.id, 10 ) || id;
				go( stay ? pageUrl( { msg: 'saved', edit: nid } ) : pageUrl( { msg: 'saved' } ) );
				window.scrollTo( 0, 0 );
			} )
			.catch( ( err ) => {
				buttons.forEach( ( b ) => { b.disabled = false; } );
				flash( err && err.message );
			} );
	}

	/* ---------- prechody ---------- */

	let seq = 0;
	function route() {
		const st = state();
		const my = ++seq;
		const failed = ( err ) => {
			if ( my !== seq ) return;
			mount( [], [ notice( 'error', ( err && err.message ) || __( 'unknown error', 'rezervacie' ) ) ] );
		};
		if ( st.edit !== null || st.isNew ) {
			const id = st.edit || 0;
			request( base() + '/form', { id } ).then( ( d ) => { if ( my === seq ) renderForm( d || {}, st, id ); } ).catch( failed );
		} else {
			request( base(), { s: st.s, paged: st.paged } ).then( ( d ) => { if ( my === seq ) renderList( d || {}, st ); } ).catch( failed );
		}
	}

	function go( url ) {
		if ( url !== window.location.href ) window.history.pushState( null, '', url );
		route();
	}

	window.addEventListener( 'popstate', route );
	route();
}() );
