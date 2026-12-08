/*
 * - admin-ui: obrazovka „Služby a kategórie“ ukáže celý katalóg na jednom mieste (vzor: BS Cenník).
 * - Hostiteľ odovzdá strom vo window.rzvCatalog a nastavenie vo window.rzvCatalogHost: api, headers alebo nonce, query, links.
 * - Odkaz, ktorý v links chýba, obrazovka nevykreslí.
 * - Texty idú cez wp.i18n, ak ho hostiteľ načíta; inak ostanú anglické.
 * - Presun riadkov robí vlastný sortable bez jQuery a s rovnakým pravidlom ako jQuery UI (tolerance pointer).
 */
( function () {
	'use strict';

	const I18N = ( window.wp && window.wp.i18n ) || {
		__: ( t ) => t,
		_x: ( t ) => t,
		_n: ( s, p, n ) => ( n === 1 ? s : p ),
		sprintf( f, ...a ) {
			let i = 0;
			return String( f ).replace( /%(?:(\d+)\$)?[sd]/g, ( m, n ) => String( a[ n ? n - 1 : i++ ] ) );
		},
	};
	var __ = I18N.__, _x = I18N._x, _n = I18N._n, sprintf = I18N.sprintf;
	const H = window.rzvCatalogHost || {};
	const LINKS = H.links || {};
	/* Odkaz zo šablóny hostiteľa, napr. 'admin.php?page={page}&edit={id}'; bez šablóny null. */
	const link = ( name, vars ) => ( LINKS[ name ] ? String( LINKS[ name ] ).replace( /\{(\w+)\}/g, ( m, k ) => String( ( vars || {} )[ k ] ) ) : null );

	const KIND_LABELS = {
		service: _x( 'service', 'item being deleted', 'rezervacie' ),
		subcategory: _x( 'subcategory', 'item being deleted', 'rezervacie' ),
		category: _x( 'category', 'item being deleted', 'rezervacie' ),
	};

	let tree = window.rzvCatalog;
	let dirty = false;
	const OPEN_KEY = 'rzvCatalogOpen';
	const app = document.getElementById( 'rzc-app' );
	if ( ! app ) return;

	function h( tag, attrs, ...children ) {
		const n = document.createElement( tag );
		Object.entries( attrs || {} ).forEach( ( [ k, v ] ) => {
			if ( v === null || v === undefined || v === false ) return;
			if ( k === 'class' ) n.className = v;
			else if ( k.startsWith( 'on' ) ) n.addEventListener( k.slice( 2 ), v );
			else if ( k === 'value' ) n.value = v;
			else if ( k === 'checked' ) n.checked = !! v;
			else n.setAttribute( k, v === true ? '' : v );
		} );
		children.flat( Infinity ).forEach( ( c ) => {
			if ( c === null || c === undefined || c === false ) return;
			n.appendChild( c instanceof Node ? c : document.createTextNode( String( c ) ) );
		} );
		return n;
	}
	const icon = ( name ) => h( 'span', { class: 'dashicons dashicons-' + name, 'aria-hidden': 'true' } );

	function openSet() {
		try { return new Set( JSON.parse( localStorage.getItem( OPEN_KEY ) || '[]' ) ); } catch ( e ) { return new Set(); }
	}
	function saveOpen() {
		const ids = [ ...app.querySelectorAll( '.rzc-kat.is-open' ) ].map( ( k ) => k.dataset.id );
		try { localStorage.setItem( OPEN_KEY, JSON.stringify( ids ) ); } catch ( e ) {}
	}

	function setDirty( v ) {
		dirty = v;
		app.classList.toggle( 'is-dirty', v );
		const st = app.querySelector( '.rzc-status' );
		if ( st ) st.textContent = v ? __( 'You have unsaved changes', 'rezervacie' ) : __( 'Everything is saved', 'rezervacie' );
		updateCounts();
	}

	function toast( msg, actionLabel, action, timeout ) {
		const box = document.getElementById( 'rzc-toasts' );
		const t = h( 'div', { class: 'rzc-toast', role: 'status' }, h( 'span', null, msg ) );
		if ( actionLabel ) t.appendChild( h( 'button', { type: 'button', class: 'button-link', onclick: () => { action(); t.remove(); } }, actionLabel ) );
		t.appendChild( h( 'button', { type: 'button', class: 'rzc-toast-x', 'aria-label': __( 'Close', 'rezervacie' ), onclick: () => t.remove() }, '×' ) );
		box.appendChild( t );
		setTimeout( () => t.remove(), timeout || 8000 );
	}

	/* ───────── riadok služby ───────── */

	function itemEl( it ) {
		const linked = !! it.cennik_id;
		const locked = linked && tree.cennik.enabled && ! tree.cennik.two_way;
		const rental = it.kind === 'rental';
		const issues = it.issues || [];
		const worst = issues.some( ( i ) => i.level === 'error' ) ? 'error' : ( issues.length ? 'warn' : '' );
		const detail = it.id ? link( 'detail', { page: rental ? 'rzv-rentals' : 'rzv-services', id: it.id } ) : null;
		return h( 'li', { class: 'rzc-item' + ( it.active === 0 ? ' is-off' : '' ) + ( worst ? ' has-' + worst : '' ), 'data-id': it.id || 0 },
			h( 'span', { class: 'rzc-handle', title: __( 'Move (drag and drop)', 'rezervacie' ) }, icon( 'menu' ) ),
			h( 'span', { class: 'rzc-name-wrap' },
				h( 'input', { type: 'text', class: 'rzc-in rzc-name', value: it.name || '', placeholder: __( 'Service name', 'rezervacie' ), 'aria-label': __( 'Service name', 'rezervacie' ), readonly: locked, title: locked ? __( 'The name is taken from the price list. Change it there.', 'rezervacie' ) : null } ),
				/* translators: %s: price shown in the price list */
				linked ? h( 'span', { class: 'rzc-badge rzc-badge--cennik', title: __( 'Linked to price list', 'rezervacie' ) + ( it.price_text ? ' ' + sprintf( __( '- price in price list: %s', 'rezervacie' ), it.price_text ) : '' ) }, icon( 'admin-links' ), __( 'price list', 'rezervacie' ) ) : null,
				rental ? h( 'span', { class: 'rzc-badge', title: __( 'Rental without a staff member', 'rezervacie' ) }, __( 'rental', 'rezervacie' ) ) : null,
				worst ? h( 'span', { class: 'rzc-badge rzc-badge--' + worst, title: issues.map( ( i ) => i.msg ).join( '\n' ) }, icon( 'warning' ), worst === 'error' ? __( 'cannot be booked', 'rezervacie' ) : __( 'to complete', 'rezervacie' ) ) : null
			),
			h( 'span', { class: 'rzc-num' }, h( 'input', { type: 'number', class: 'rzc-in rzc-duration', value: it.duration || '', min: '0', max: '1440', step: '5', placeholder: 'min', 'aria-label': __( 'Duration in minutes', 'rezervacie' ) } ) ),
			h( 'span', { class: 'rzc-num' }, h( 'input', { type: 'number', class: 'rzc-in rzc-buffer', value: it.buffer || '', min: '0', max: '720', step: '5', placeholder: '0', 'aria-label': __( 'Buffer after the service in minutes', 'rezervacie' ), title: __( 'Time after the service (cleanup, preparation). The customer does not see it. The next slot is offered only after it.', 'rezervacie' ) } ) ),
			h( 'span', { class: 'rzc-num' }, h( 'input', { type: 'number', class: 'rzc-in rzc-price', value: it.price || ( it.id ? 0 : '' ), min: '0', step: '0.01', placeholder: tree.currency, 'aria-label': __( 'Price', 'rezervacie' ), readonly: locked, title: locked ? __( 'The price is taken from the price list.', 'rezervacie' ) : ( it.price_from ? __( 'Price "from"', 'rezervacie' ) : null ) } ) ),
			h( 'label', { class: 'rzc-active', title: __( 'Active - can be booked', 'rezervacie' ) }, h( 'input', { type: 'checkbox', class: 'rzc-act', checked: it.active !== 0 } ) ),
			detail ? h( 'a', { class: 'rzc-detail', href: detail, title: __( 'Details: staff members, add-ons, questions, breaks, deposit...', 'rezervacie' ) }, icon( 'admin-generic' ) ) : h( 'span', { class: 'rzc-detail' } ),
			h( 'button', { type: 'button', class: 'rzc-del', title: __( 'Delete service', 'rezervacie' ), 'aria-label': __( 'Delete service', 'rezervacie' ), onclick: ( e ) => removeWithUndo( e.currentTarget.closest( '.rzc-item' ), 'service' ) }, icon( 'trash' ) )
		);
	}

	const itemsList = ( items ) => h( 'ul', { class: 'rzc-items' }, ( items || [] ).map( itemEl ) );

	function addItem( list, after ) {
		const li = itemEl( { id: 0, active: 1 } );
		if ( after ) after.after( li ); else list.appendChild( li );
		li.querySelector( '.rzc-name' ).focus();
		setDirty( true );
	}

	/* ───────── podkategória a kategória ───────── */

	function pkEl( pk ) {
		const list = itemsList( pk.services );
		return h( 'div', { class: 'rzc-pk', 'data-id': pk.id || 0 },
			h( 'div', { class: 'rzc-pk-head' },
				h( 'span', { class: 'rzc-handle rzc-pk-handle', title: __( 'Move subcategory', 'rezervacie' ) }, icon( 'menu' ) ),
				h( 'input', { type: 'text', class: 'rzc-in rzc-pk-name', value: pk.name || '', placeholder: __( 'Subcategory name', 'rezervacie' ), 'aria-label': __( 'Subcategory name', 'rezervacie' ) } ),
				pk.cennik_ref ? h( 'span', { class: 'rzc-badge rzc-badge--cennik', title: __( 'Subcategory from the price list', 'rezervacie' ) }, icon( 'admin-links' ), __( 'price list', 'rezervacie' ) ) : null,
				h( 'button', { type: 'button', class: 'rzc-del', title: __( 'Delete subcategory', 'rezervacie' ), onclick: ( e ) => removeWithUndo( e.currentTarget.closest( '.rzc-pk' ), 'subcategory' ) }, icon( 'trash' ) )
			),
			list,
			h( 'button', { type: 'button', class: 'button rzc-add', onclick: () => addItem( list ) }, icon( 'plus-alt2' ), ' ', __( 'Add service', 'rezervacie' ) )
		);
	}

	function katEl( k, open ) {
		const free = itemsList( k.services );
		const pks = h( 'div', { class: 'rzc-pks' }, ( k.children || [] ).map( pkEl ) );
		return h( 'div', { class: 'rzc-kat' + ( open ? ' is-open' : '' ) + ( k.fixed ? ' rzc-kat--fixed' : '' ), 'data-id': k.id || 0 },
			h( 'div', { class: 'rzc-kat-head' },
				k.fixed ? h( 'span', { class: 'rzc-handle' } ) : h( 'span', { class: 'rzc-handle rzc-kat-handle', title: __( 'Move category', 'rezervacie' ) }, icon( 'menu' ) ),
				h( 'button', { type: 'button', class: 'rzc-toggle', 'aria-label': __( 'Expand / collapse', 'rezervacie' ), onclick: ( e ) => { e.currentTarget.closest( '.rzc-kat' ).classList.toggle( 'is-open' ); saveOpen(); } }, icon( 'arrow-right-alt2' ) ),
				k.fixed ? h( 'strong', { class: 'rzc-kat-name' }, k.name ) : h( 'input', { type: 'text', class: 'rzc-in rzc-kat-name', value: k.name || '', placeholder: __( 'Category name, e.g. Skin treatment', 'rezervacie' ), 'aria-label': __( 'Category name', 'rezervacie' ) } ),
				k.cennik_ref ? h( 'span', { class: 'rzc-badge rzc-badge--cennik', title: __( 'Category from the price list', 'rezervacie' ) }, icon( 'admin-links' ), __( 'price list', 'rezervacie' ) ) : null,
				h( 'span', { class: 'rzc-count' } ),
				k.fixed ? null : h( 'label', { class: 'rzc-vis', title: __( 'Show category in the online form', 'rezervacie' ) }, h( 'input', { type: 'checkbox', class: 'rzc-kat-visible', checked: k.visible !== 0 } ), ' ', __( 'in form', 'rezervacie' ) ),
				k.fixed ? null : h( 'button', { type: 'button', class: 'rzc-del', title: __( 'Delete entire category', 'rezervacie' ), onclick: ( e ) => removeWithUndo( e.currentTarget.closest( '.rzc-kat' ), 'category' ) }, icon( 'trash' ) )
			),
			h( 'div', { class: 'rzc-kat-body' },
				free,
				h( 'button', { type: 'button', class: 'button rzc-add', onclick: () => addItem( free ) }, icon( 'plus-alt2' ), ' ', __( 'Add service', 'rezervacie' ) ),
				k.fixed ? null : pks,
				k.fixed ? null : h( 'button', { type: 'button', class: 'button rzc-add-pk', onclick: () => {
					const el = pkEl( { id: 0, services: [] } );
					pks.appendChild( el );
					initSortables( el );
					el.querySelector( '.rzc-pk-name' ).focus();
					setDirty( true );
				} }, icon( 'plus-alt2' ), ' ', __( 'Add subcategory', 'rezervacie' ) )
			)
		);
	}

	function removeWithUndo( node, kind ) {
		const name = ( node.querySelector( '.rzc-in' ) || {} ).value || '';
		const label = KIND_LABELS[ kind ] || kind;
		if ( 'service' !== kind ) {
			const n = node.querySelectorAll( '.rzc-item' ).length;
			/* translators: %d: number of services inside the deleted category or subcategory */
			const extra = n ? sprintf( __( ', together with %d services', 'rezervacie' ), n ) : '';
			/* translators: 1: label (category or subcategory), 2: name of the item, 3: note about services inside it, if any */
			const msg = sprintf( __( 'Delete %1$s "%2$s"%3$s?\n\nServices that already have bookings or come from the price list will not be deleted. They will only be deactivated.', 'rezervacie' ), label, name, extra );
			if ( ! window.confirm( msg ) ) return;
		}
		const parent = node.parentNode;
		const next = node.nextSibling;
		node.remove();
		setDirty( true );
		/* translators: %s: name of the deleted item, or its kind if it has no name */
		toast( sprintf( __( 'Deleted: %s. Final only after saving.', 'rezervacie' ), name || label ), __( 'Undo', 'rezervacie' ), () => {
			parent.insertBefore( node, next && next.parentNode === parent ? next : null );
			setDirty( true );
		}, 12000 );
	}

	/* ───────── presun myšou a dotykom (náhrada jQuery UI sortable, os y, tolerance pointer) ───────── */

	const SORT = new WeakMap(); // zoznam → nastavenie
	let drag = null; // prebiehajúci presun

	/* Pravidlo jQuery UI pre položky aktuálneho zoznamu: ukazovateľ v položke, pohyb hore → pred ňu, dole → za ňu. */
	function pickRow( rows, y, dir ) {
		if ( ! dir ) return null;
		for ( let i = rows.length - 1; i >= 0; i-- ) {
			const r = rows[ i ];
			if ( r.self || ! ( y >= r.top && y < r.top + r.height ) ) continue;
			if ( dir === 'up' ? r.phBefore : r.phAfter ) continue;
			return { index: i, after: dir === 'down' };
		}
		return null;
	}
	/*
	 * Vstup do iného zoznamu: položka s najbližším horným okrajom; pod jej polovicou ide miesto za ňu.
	 * jQuery UI meria výšku položiek len v zozname, ktorý bol počas presunu aktuálny; inde je výška 0.
	 */
	function pickNearest( rows, y, measured ) {
		let dist = 10000, best = null;
		for ( let i = rows.length - 1; i >= 0; i-- ) {
			const r = rows[ i ];
			if ( r.self || r.hidden ) continue;
			if ( Math.abs( y - r.top ) < dist ) {
				dist = Math.abs( y - r.top );
				best = { index: i, after: y - r.top > ( measured ? r.height / 2 : 0 ) };
			}
		}
		return best;
	}

	const itemsOf = ( box, o ) => [ ...box.children ].filter( ( c ) => c.matches( o.items ) && ! c.classList.contains( 'ui-sortable-placeholder' ) );
	const pageTop = ( r ) => r.top + window.scrollY;

	function rowsOf( box ) {
		const ph = drag.ph;
		return itemsOf( box, SORT.get( box ) ).map( ( el ) => {
			const r = el.getBoundingClientRect();
			return { el, top: pageTop( r ), height: r.height, self: el === drag.item, hidden: ! el.getClientRects().length, phBefore: ph.nextElementSibling === el, phAfter: ph.previousElementSibling === el };
		} );
	}

	function place( hit, rows ) {
		const el = rows[ hit.index ].el;
		el.parentNode.insertBefore( drag.ph, hit.after ? el.nextSibling : el );
	}

	function sortable( box, o ) {
		if ( SORT.has( box ) ) return;
		SORT.set( box, o );
		box.classList.add( 'ui-sortable' );
		itemsOf( box, o ).forEach( ( it ) => it.querySelectorAll( o.handle ).forEach( ( hd ) => hd.classList.add( 'ui-sortable-handle' ) ) );
		box.addEventListener( 'mousedown', ( e ) => { if ( e.button === 0 ) dragDown( e, box, o, null ); } );
		box.addEventListener( 'pointerdown', ( e ) => { if ( e.pointerType !== 'mouse' && e.isPrimary ) dragDown( e, box, o, e.pointerId ); } );
	}

	function dragDown( e, box, o, pid ) {
		if ( drag ) return; // vnorený zoznam už presun prevzal
		const t = e.target;
		if ( ! ( t instanceof Element ) || t.closest( 'input, textarea, button, select, option' ) ) return;
		let item = t;
		while ( item && item.parentElement !== box ) item = item.parentElement;
		if ( ! item || ! item.matches( o.items ) ) return;
		const hd = t.closest( o.handle );
		if ( ! hd || ! item.contains( hd ) ) return;
		e.preventDefault();
		drag = { box, o, item, pid, x0: e.pageX, y0: e.pageY, started: false };
		const names = pid === null ? [ 'mousemove', 'mouseup' ] : [ 'pointermove', 'pointerup', 'pointercancel' ];
		drag.off = () => names.forEach( ( n ) => document.removeEventListener( n, dragEvent, true ) );
		names.forEach( ( n ) => document.addEventListener( n, dragEvent, true ) );
	}

	function dragEvent( e ) {
		if ( ! drag || ( drag.pid !== null && e.pointerId !== drag.pid ) ) return;
		if ( /move$/.test( e.type ) ) dragMove( e ); else dragUp();
	}

	function dragStart() {
		const d = drag, el = d.item, cs = getComputedStyle( el ), r = el.getBoundingClientRect();
		const px = ( v ) => parseFloat( v ) || 0;
		const padY = px( cs.paddingTop ) + px( cs.paddingBottom );
		const bb = cs.boxSizing === 'border-box';
		d.prev = el.previousElementSibling;
		d.parent = el.parentNode;
		d.cur = d.box;
		d.seen = new Set( [ d.box ] );
		d.lastY = d.y0;
		d.boxes = d.o.connectWith ? [ ...document.querySelectorAll( d.o.connectWith ) ].filter( ( b ) => SORT.has( b ) ) : [ d.box ];
		/* Pomocník je samotný riadok (helper: original): absolútna poloha, rovnaký rozmer, vodorovne ostáva na mieste. */
		el.style.width = ( bb ? r.width : r.width - px( cs.paddingLeft ) - px( cs.paddingRight ) - px( cs.borderLeftWidth ) - px( cs.borderRightWidth ) ) + 'px';
		el.style.height = ( bb ? r.height : r.height - padY - px( cs.borderTopWidth ) - px( cs.borderBottomWidth ) ) + 'px';
		const ph = document.createElement( el.nodeName );
		ph.className = 'ui-sortable-placeholder ' + d.o.placeholder;
		el.after( ph );
		el.style.position = 'absolute';
		el.style.top = '0px';
		d.top = r.top - el.getBoundingClientRect().top;
		el.style.top = d.top + 'px';
		el.style.zIndex = '1000';
		el.classList.add( 'ui-sortable-helper' );
		/* forcePlaceholderSize: výška obsahu miesta = výška obsahu riadka. */
		const pcs = getComputedStyle( ph );
		const content = el.clientHeight - padY;
		ph.style.height = ( pcs.boxSizing === 'border-box' ? content + px( pcs.paddingTop ) + px( pcs.paddingBottom ) + px( pcs.borderTopWidth ) + px( pcs.borderBottomWidth ) : content ) + 'px';
		d.ph = ph;
		d.started = true;
	}

	function dragMove( e ) {
		const d = drag, y = e.pageY;
		if ( ! d.started ) {
			if ( Math.max( Math.abs( e.pageX - d.x0 ), Math.abs( y - d.y0 ) ) < 1 ) return;
			dragStart();
		}
		e.preventDefault();
		d.item.style.top = ( d.top + y - d.y0 ) + 'px';
		/* Posun stránky pri okraji okna (jQuery UI: 20 px, krok 20 px). */
		if ( e.clientY < 20 ) window.scrollBy( 0, -20 );
		else if ( window.innerHeight - e.clientY < 20 ) window.scrollBy( 0, 20 );
		const dir = y > d.lastY ? 'down' : ( y < d.lastY ? 'up' : false );
		let rows = rowsOf( d.cur );
		const hit = pickRow( rows, y, dir );
		if ( hit ) place( hit, rows );
		/* Iný prepojený zoznam pod ukazovateľom (connectWith). */
		if ( d.boxes.length > 1 ) {
			let inner = null;
			d.boxes.forEach( ( b ) => {
				const r = b.getBoundingClientRect();
				if ( b.getClientRects().length && y > pageTop( r ) && y < pageTop( r ) + r.height && ! ( inner && b.contains( inner ) ) ) inner = b;
			} );
			if ( inner && inner !== d.cur ) {
				rows = rowsOf( inner );
				const near = pickNearest( rows, y, d.seen.has( inner ) );
				if ( near ) place( near, rows ); else inner.appendChild( d.ph );
				d.cur = inner;
				d.seen.add( inner );
			}
		}
		d.lastY = y;
	}

	function dragUp() {
		const d = drag;
		d.off();
		drag = null;
		if ( ! d.started ) return;
		const el = d.item;
		d.ph.before( el );
		[ 'width', 'height', 'position', 'top', 'left', 'zIndex' ].forEach( ( p ) => { el.style[ p ] = ''; } );
		el.classList.remove( 'ui-sortable-helper' );
		d.ph.remove();
		if ( d.prev !== el.previousElementSibling || d.parent !== el.parentNode ) d.o.update();
	}

	function initSortables( root ) {
		const opts = { placeholder: 'rzc-placeholder', update: () => setDirty( true ) };
		const all = ( sel ) => ( root.matches( sel ) ? [ root ] : [] ).concat( [ ...root.querySelectorAll( sel ) ] );
		all( '.rzc-items' ).forEach( ( b ) => sortable( b, Object.assign( {}, opts, { handle: '.rzc-handle', connectWith: '.rzc-items', items: '*' } ) ) );
		all( '.rzc-pks' ).forEach( ( b ) => sortable( b, Object.assign( {}, opts, { handle: '.rzc-pk-handle', items: '.rzc-pk' } ) ) );
	}

	function updateCounts() {
		app.querySelectorAll( '.rzc-kat' ).forEach( ( k ) => {
			const n = k.querySelectorAll( '.rzc-item' ).length;
			const bad = k.querySelectorAll( '.rzc-item.has-error, .rzc-item.has-warn' ).length;
			const c = k.querySelector( '.rzc-count' );
			if ( c ) {
				/* translators: %d: number of services in the category */
				c.textContent = sprintf( _n( '%d service', '%d services', n, 'rezervacie' ), n ) + ( bad ? ' · ' + sprintf( __( '%d to complete', 'rezervacie' ), bad ) : '' );
				c.classList.toggle( 'has-bad', bad > 0 );
			}
		} );
	}

	const norm = ( s ) => ( s || '' ).toLowerCase().normalize( 'NFD' ).replace( /[̀-ͯ]/g, '' );

	function search( q, onlyBad ) {
		q = norm( q.trim() );
		app.classList.toggle( 'is-searching', !! q || onlyBad );
		app.querySelectorAll( '.rzc-kat' ).forEach( ( k ) => {
			let any = false;
			k.querySelectorAll( '.rzc-item' ).forEach( ( li ) => {
				const hit = ( ! q || norm( li.querySelector( '.rzc-name' ).value ).includes( q ) ) && ( ! onlyBad || li.classList.contains( 'has-error' ) || li.classList.contains( 'has-warn' ) );
				li.classList.toggle( 'is-hidden', ! hit );
				any = any || hit;
			} );
			k.querySelectorAll( '.rzc-pk' ).forEach( ( pk ) => pk.classList.toggle( 'is-hidden', ( !! q || onlyBad ) && ! pk.querySelector( '.rzc-item:not(.is-hidden)' ) ) );
			k.classList.toggle( 'is-hidden', ( !! q || onlyBad ) && ! any );
		} );
	}

	/* ───────── uloženie ───────── */

	const readItems = ( ul ) => [ ...ul.children ].filter( ( li ) => li.classList.contains( 'rzc-item' ) ).map( ( li ) => ( {
		id: parseInt( li.dataset.id, 10 ) || 0,
		name: li.querySelector( '.rzc-name' ).value.trim(),
		duration: parseInt( li.querySelector( '.rzc-duration' ).value, 10 ) || 0,
		buffer: parseInt( li.querySelector( '.rzc-buffer' ).value, 10 ) || 0,
		price: parseFloat( String( li.querySelector( '.rzc-price' ).value ).replace( ',', '.' ) ) || 0,
		active: li.querySelector( '.rzc-act' ).checked ? 1 : 0,
	} ) );

	function serialize() {
		const fixed = app.querySelector( '.rzc-kat--fixed' );
		return {
			rev: tree.rev,
			categories: [ ...app.querySelectorAll( '.rzc-kats > .rzc-kat:not(.rzc-kat--fixed)' ) ].map( ( k ) => ( {
				id: parseInt( k.dataset.id, 10 ) || 0,
				name: k.querySelector( '.rzc-kat-name' ).value.trim(),
				visible: k.querySelector( '.rzc-kat-visible' ).checked ? 1 : 0,
				services: readItems( k.querySelector( ':scope > .rzc-kat-body > .rzc-items' ) ),
				children: [ ...k.querySelectorAll( '.rzc-pks > .rzc-pk' ) ].map( ( pk ) => ( {
					id: parseInt( pk.dataset.id, 10 ) || 0,
					name: pk.querySelector( '.rzc-pk-name' ).value.trim(),
					services: readItems( pk.querySelector( '.rzc-items' ) ),
				} ) ),
			} ) ),
			uncategorized: fixed ? readItems( fixed.querySelector( '.rzc-items' ) ) : [],
		};
	}

	function save() {
		if ( ! dirty ) { toast( __( 'Nothing to save. Everything is up to date.', 'rezervacie' ) ); return; }
		const btn = app.querySelector( '.rzc-save' );
		btn.disabled = true;
		btn.textContent = __( 'Saving…', 'rezervacie' );
		fetch( H.api + '/admin/tree' + ( H.query || '' ), {
			method: 'POST',
			headers: Object.assign( { 'Content-Type': 'application/json' }, H.headers || { 'X-WP-Nonce': H.nonce } ),
			credentials: 'same-origin',
			body: JSON.stringify( serialize() ),
		} )
			/* Chyba REST bez textu skončí ako „unknown error“, rovnako ako pri wp.apiFetch. */
			.then( ( r ) => r.json().then( ( j ) => { if ( ! r.ok ) throw new Error( j.message || '' ); return j; } ) )
			.then( ( t ) => {
				const notes = t.notes || [];
				tree = t;
				dirty = false;
				render();
				toast( __( 'Saved.', 'rezervacie' ) + ( notes.length ? ' ' + notes.join( ' ' ) : '' ), null, null, notes.length ? 15000 : 5000 );
			} )
			.catch( ( err ) => {
				btn.disabled = false;
				btn.textContent = __( 'Save changes', 'rezervacie' );
				/* translators: %s: error message */
				window.alert( sprintf( __( 'Could not save: %s', 'rezervacie' ), ( err && err.message ) || __( 'unknown error', 'rezervacie' ) ) );
			} );
	}

	/* ───────── celá obrazovka ───────── */

	function render() {
		const open = openSet();
		const first = tree.categories.length <= 3;
		app.textContent = '';
		const kats = h( 'div', { class: 'rzc-kats' }, tree.categories.map( ( k ) => katEl( k, first || open.has( String( k.id ) ) ) ) );
		if ( tree.uncategorized.length || ! tree.categories.length ) {
			kats.appendChild( katEl( { id: 0, name: __( 'No category', 'rezervacie' ), fixed: true, services: tree.uncategorized }, true ) );
		}
		const c = tree.cennik;
		const n = tree.counts || { error: 0, warn: 0 };
		let onlyBad = false;
		let q = '';

		app.append(
			h( 'div', { class: 'rzc-header' },
				h( 'h1', null, __( 'Services and categories', 'rezervacie' ) ),
				h( 'p', { class: 'rzc-intro' },
					__( 'All categories and services in one place. Type directly into the rows, Enter adds another row, drag to reorder. Set staff members, add-ons, questions, and other details via the gear icon next to the service.', 'rezervacie' ) + ' ',
					c.enabled ? h( 'span', null,
						__( 'Services marked', 'rezervacie' ), ' ',
						h( 'span', { class: 'rzc-badge rzc-badge--cennik' }, __( 'price list', 'rezervacie' ) ),
						' ' + __( 'are taken from the price list', 'rezervacie' ),
						c.two_way ? ' ' + __( '- a change to the name, price, or duration also writes to the price list there.', 'rezervacie' ) : ' ' + __( '- change the name and price in the price list.', 'rezervacie' ),
						' ',
						h( 'a', { href: c.settings }, __( 'Connection settings', 'rezervacie' ) )
					) : ( c.url ? h( 'a', { href: c.settings }, __( 'Services can be taken from the price list on the site ->', 'rezervacie' ) ) : null )
				),
				( n.error + n.warn ) ? h( 'div', { class: 'rzc-alert' }, icon( 'warning' ), ' ' + __( 'Something is missing:', 'rezervacie' ) + ' ',
					/* translators: %d: number of services that cannot be booked */
					n.error ? h( 'strong', null, sprintf( _n( '%d service cannot be booked', '%d services cannot be booked', n.error, 'rezervacie' ), n.error ) ) : null, n.error && n.warn ? ', ' : '',
					/* translators: %d: number of items to check */
					n.warn ? sprintf( __( '%d to check', 'rezervacie' ), n.warn ) : '', '. ',
					link( 'health' ) ? h( 'a', { href: link( 'health' ) }, __( 'Show what needs completing', 'rezervacie' ) ) : null ) : null,
				h( 'div', { class: 'rzc-tools' },
					h( 'span', { class: 'rzc-search' }, icon( 'search' ), h( 'input', { type: 'search', class: 'rzc-in', placeholder: __( 'Search for a service…', 'rezervacie' ), oninput: ( e ) => { q = e.target.value; search( q, onlyBad ); } } ) ),
					h( 'label', { class: 'rzc-filter' }, h( 'input', { type: 'checkbox', onchange: ( e ) => { onlyBad = e.target.checked; search( q, onlyBad ); } } ), ' ' + __( 'only to complete', 'rezervacie' ) ),
					h( 'button', { type: 'button', class: 'button', onclick: () => { app.querySelectorAll( '.rzc-kat' ).forEach( ( k ) => k.classList.add( 'is-open' ) ); saveOpen(); } }, __( 'Expand all', 'rezervacie' ) ),
					h( 'button', { type: 'button', class: 'button', onclick: () => { app.querySelectorAll( '.rzc-kat' ).forEach( ( k ) => k.classList.remove( 'is-open' ) ); saveOpen(); } }, __( 'Collapse all', 'rezervacie' ) ),
					link( 'tools' ) ? h( 'a', { class: 'button', href: link( 'tools' ) }, icon( 'download' ), ' ', __( 'Export', 'rezervacie' ) ) : null,
					c.url ? h( 'a', { class: 'button', href: c.url }, icon( 'tag' ), ' ', __( 'Price list', 'rezervacie' ) ) : null
				),
				/* translators: %s: currency code */
				h( 'div', { class: 'rzc-legend', 'aria-hidden': 'true' }, h( 'span' ), h( 'span', null, __( 'Name', 'rezervacie' ) ), h( 'span', null, __( 'Duration (min)', 'rezervacie' ) ), h( 'span', null, __( '+ after (min)', 'rezervacie' ) ), h( 'span', null, sprintf( __( 'Price (%s)', 'rezervacie' ), tree.currency ) ), h( 'span', null, __( 'Active', 'rezervacie' ) ), h( 'span' ), h( 'span' ) )
			),
			kats,
			h( 'button', { type: 'button', class: 'button button-hero rzc-add-kat', onclick: () => {
				const el = katEl( { id: 0, services: [], children: [], visible: 1 }, true );
				const fixed = kats.querySelector( '.rzc-kat--fixed' );
				kats.insertBefore( el, fixed );
				initSortables( el );
				el.querySelector( '.rzc-kat-name' ).focus();
				setDirty( true );
			} }, icon( 'plus-alt2' ), ' ', __( 'Add category', 'rezervacie' ) ),
			h( 'div', { class: 'rzc-savebar' },
				h( 'span', { class: 'rzc-status' } ),
				h( 'button', { type: 'button', class: 'button rzc-discard', onclick: () => { if ( window.confirm( __( 'Discard all unsaved changes?', 'rezervacie' ) ) ) { dirty = false; render(); } } }, __( 'Discard changes', 'rezervacie' ) ),
				h( 'button', { type: 'button', class: 'button button-primary button-large rzc-save', onclick: save }, __( 'Save changes', 'rezervacie' ) )
			),
			h( 'div', { id: 'rzc-toasts', 'aria-live': 'polite' } )
		);

		sortable( kats, { handle: '.rzc-kat-handle', items: '.rzc-kat:not(.rzc-kat--fixed)', placeholder: 'rzc-placeholder', update: () => setDirty( true ) } );
		initSortables( kats );
		setDirty( false );
	}

	app.addEventListener( 'input', ( e ) => {
		if ( e.target.matches( '.rzc-in' ) && e.target.type !== 'search' ) setDirty( true );
	} );
	app.addEventListener( 'change', ( e ) => {
		if ( e.target.matches( '.rzc-act, .rzc-kat-visible' ) ) {
			const li = e.target.closest( '.rzc-item' );
			if ( li ) li.classList.toggle( 'is-off', ! e.target.checked );
			setDirty( true );
		}
	} );
	app.addEventListener( 'keydown', ( e ) => {
		if ( e.key === 'Enter' && e.target.closest( '.rzc-item' ) ) {
			e.preventDefault();
			const li = e.target.closest( '.rzc-item' );
			addItem( li.parentNode, li );
		}
	} );
	document.addEventListener( 'keydown', ( e ) => {
		if ( ( e.ctrlKey || e.metaKey ) && e.key.toLowerCase() === 's' ) { e.preventDefault(); save(); }
	} );
	window.addEventListener( 'beforeunload', ( e ) => {
		if ( dirty ) { e.preventDefault(); e.returnValue = ''; }
	} );

	render();
}() );
