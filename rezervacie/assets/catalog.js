/* Rezervácie – obrazovka „Služby a kategórie“: celý katalóg na jednom mieste (vzor: BS Cenník). */
( function ( $ ) {
	'use strict';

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
		if ( st ) st.textContent = v ? 'Máte neuložené zmeny' : 'Všetko je uložené';
		updateCounts();
	}

	function toast( msg, actionLabel, action, timeout ) {
		const box = document.getElementById( 'rzc-toasts' );
		const t = h( 'div', { class: 'rzc-toast', role: 'status' }, h( 'span', null, msg ) );
		if ( actionLabel ) t.appendChild( h( 'button', { type: 'button', class: 'button-link', onclick: () => { action(); t.remove(); } }, actionLabel ) );
		t.appendChild( h( 'button', { type: 'button', class: 'rzc-toast-x', 'aria-label': 'Zavrieť', onclick: () => t.remove() }, '×' ) );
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
		const detail = it.id ? 'admin.php?page=' + ( rental ? 'rzv-rentals' : 'rzv-services' ) + '&edit=' + it.id : null;
		return h( 'li', { class: 'rzc-item' + ( it.active === 0 ? ' is-off' : '' ) + ( worst ? ' has-' + worst : '' ), 'data-id': it.id || 0 },
			h( 'span', { class: 'rzc-handle', title: 'Presunúť (chyťte a ťahajte)' }, icon( 'menu' ) ),
			h( 'span', { class: 'rzc-name-wrap' },
				h( 'input', { type: 'text', class: 'rzc-in rzc-name', value: it.name || '', placeholder: 'Názov služby', 'aria-label': 'Názov služby', readonly: locked, title: locked ? 'Názov sa preberá z cenníka – zmeňte ho tam.' : null } ),
				linked ? h( 'span', { class: 'rzc-badge rzc-badge--cennik', title: 'Prepojené s cenníkom' + ( it.price_text ? ' – cena v cenníku: ' + it.price_text : '' ) }, icon( 'admin-links' ), 'cenník' ) : null,
				rental ? h( 'span', { class: 'rzc-badge', title: 'Prenájom bez pracovníka' }, 'prenájom' ) : null,
				worst ? h( 'span', { class: 'rzc-badge rzc-badge--' + worst, title: issues.map( ( i ) => i.msg ).join( '\n' ) }, icon( 'warning' ), worst === 'error' ? 'nedá sa rezervovať' : 'doplniť' ) : null
			),
			h( 'span', { class: 'rzc-num' }, h( 'input', { type: 'number', class: 'rzc-in rzc-duration', value: it.duration || '', min: '0', max: '1440', step: '5', placeholder: 'min', 'aria-label': 'Trvanie v minútach' } ) ),
			h( 'span', { class: 'rzc-num' }, h( 'input', { type: 'number', class: 'rzc-in rzc-buffer', value: it.buffer || '', min: '0', max: '720', step: '5', placeholder: '0', 'aria-label': 'Rezerva po službe v minútach', title: 'Čas po službe (upratanie, príprava) – zákazník ho nevidí, ďalší termín sa ponúkne až po ňom.' } ) ),
			h( 'span', { class: 'rzc-num' }, h( 'input', { type: 'number', class: 'rzc-in rzc-price', value: it.price || ( it.id ? 0 : '' ), min: '0', step: '0.01', placeholder: tree.currency, 'aria-label': 'Cena', readonly: locked, title: locked ? 'Cena sa preberá z cenníka.' : ( it.price_from ? 'Cena „od“' : null ) } ) ),
			h( 'label', { class: 'rzc-active', title: 'Aktívna – dá sa rezervovať' }, h( 'input', { type: 'checkbox', class: 'rzc-act', checked: it.active !== 0 } ) ),
			detail ? h( 'a', { class: 'rzc-detail', href: detail, title: 'Podrobnosti: pracovníci, doplnky, otázky, prestávky, záloha…' }, icon( 'admin-generic' ) ) : h( 'span', { class: 'rzc-detail' } ),
			h( 'button', { type: 'button', class: 'rzc-del', title: 'Zmazať službu', 'aria-label': 'Zmazať službu', onclick: ( e ) => removeWithUndo( e.currentTarget.closest( '.rzc-item' ), 'službu' ) }, icon( 'trash' ) )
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
				h( 'span', { class: 'rzc-handle rzc-pk-handle', title: 'Presunúť podkategóriu' }, icon( 'menu' ) ),
				h( 'input', { type: 'text', class: 'rzc-in rzc-pk-name', value: pk.name || '', placeholder: 'Názov podkategórie', 'aria-label': 'Názov podkategórie' } ),
				pk.cennik_ref ? h( 'span', { class: 'rzc-badge rzc-badge--cennik', title: 'Podkategória z cenníka' }, icon( 'admin-links' ), 'cenník' ) : null,
				h( 'button', { type: 'button', class: 'rzc-del', title: 'Zmazať podkategóriu', onclick: ( e ) => removeWithUndo( e.currentTarget.closest( '.rzc-pk' ), 'podkategóriu' ) }, icon( 'trash' ) )
			),
			list,
			h( 'button', { type: 'button', class: 'button rzc-add', onclick: () => addItem( list ) }, icon( 'plus-alt2' ), ' Pridať službu' )
		);
	}

	function katEl( k, open ) {
		const free = itemsList( k.services );
		const pks = h( 'div', { class: 'rzc-pks' }, ( k.children || [] ).map( pkEl ) );
		return h( 'div', { class: 'rzc-kat' + ( open ? ' is-open' : '' ) + ( k.fixed ? ' rzc-kat--fixed' : '' ), 'data-id': k.id || 0 },
			h( 'div', { class: 'rzc-kat-head' },
				k.fixed ? h( 'span', { class: 'rzc-handle' } ) : h( 'span', { class: 'rzc-handle rzc-kat-handle', title: 'Presunúť kategóriu' }, icon( 'menu' ) ),
				h( 'button', { type: 'button', class: 'rzc-toggle', 'aria-label': 'Rozbaliť / zbaliť', onclick: ( e ) => { e.currentTarget.closest( '.rzc-kat' ).classList.toggle( 'is-open' ); saveOpen(); } }, icon( 'arrow-right-alt2' ) ),
				k.fixed ? h( 'strong', { class: 'rzc-kat-name' }, k.name ) : h( 'input', { type: 'text', class: 'rzc-in rzc-kat-name', value: k.name || '', placeholder: 'Názov kategórie, napr. Ošetrenie pleti', 'aria-label': 'Názov kategórie' } ),
				k.cennik_ref ? h( 'span', { class: 'rzc-badge rzc-badge--cennik', title: 'Kategória z cenníka' }, icon( 'admin-links' ), 'cenník' ) : null,
				h( 'span', { class: 'rzc-count' } ),
				k.fixed ? null : h( 'label', { class: 'rzc-vis', title: 'Zobraziť kategóriu v online formulári' }, h( 'input', { type: 'checkbox', class: 'rzc-kat-visible', checked: k.visible !== 0 } ), ' vo formulári' ),
				k.fixed ? null : h( 'button', { type: 'button', class: 'rzc-del', title: 'Zmazať celú kategóriu', onclick: ( e ) => removeWithUndo( e.currentTarget.closest( '.rzc-kat' ), 'kategóriu' ) }, icon( 'trash' ) )
			),
			h( 'div', { class: 'rzc-kat-body' },
				free,
				h( 'button', { type: 'button', class: 'button rzc-add', onclick: () => addItem( free ) }, icon( 'plus-alt2' ), ' Pridať službu' ),
				k.fixed ? null : pks,
				k.fixed ? null : h( 'button', { type: 'button', class: 'button rzc-add-pk', onclick: () => {
					const el = pkEl( { id: 0, services: [] } );
					pks.appendChild( el );
					initSortables( el );
					el.querySelector( '.rzc-pk-name' ).focus();
					setDirty( true );
				} }, icon( 'plus-alt2' ), ' Pridať podkategóriu' )
			)
		);
	}

	function removeWithUndo( node, what ) {
		const name = ( node.querySelector( '.rzc-in' ) || {} ).value || '';
		if ( what !== 'službu' ) {
			const n = node.querySelectorAll( '.rzc-item' ).length;
			if ( ! window.confirm( 'Zmazať ' + what + ' „' + name + '“' + ( n ? ' aj s ' + n + ' službami' : '' ) + '?\n\nSlužby, ktoré už majú rezervácie alebo sú z cenníka, sa nezmažú – len sa deaktivujú.' ) ) return;
		}
		const parent = node.parentNode;
		const next = node.nextSibling;
		node.remove();
		setDirty( true );
		toast( 'Zmazané: ' + ( name || what ) + '. Definitívne až po uložení.', 'Späť', () => {
			parent.insertBefore( node, next && next.parentNode === parent ? next : null );
			setDirty( true );
		}, 12000 );
	}

	function initSortables( root ) {
		const opts = { axis: 'y', tolerance: 'pointer', placeholder: 'rzc-placeholder', forcePlaceholderSize: true, update: () => setDirty( true ) };
		$( root ).find( '.rzc-items' ).addBack( '.rzc-items' ).sortable( Object.assign( {}, opts, { handle: '.rzc-handle', connectWith: '.rzc-items' } ) );
		$( root ).find( '.rzc-pks' ).addBack( '.rzc-pks' ).sortable( Object.assign( {}, opts, { handle: '.rzc-pk-handle', items: '> .rzc-pk' } ) );
	}

	function updateCounts() {
		app.querySelectorAll( '.rzc-kat' ).forEach( ( k ) => {
			const n = k.querySelectorAll( '.rzc-item' ).length;
			const bad = k.querySelectorAll( '.rzc-item.has-error, .rzc-item.has-warn' ).length;
			const c = k.querySelector( '.rzc-count' );
			if ( c ) {
				c.textContent = ( n === 1 ? '1 služba' : ( n >= 2 && n <= 4 ? n + ' služby' : n + ' služieb' ) ) + ( bad ? ' · ' + bad + ' na doplnenie' : '' );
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
		if ( ! dirty ) { toast( 'Nie je čo uložiť – všetko je aktuálne.' ); return; }
		const btn = app.querySelector( '.rzc-save' );
		btn.disabled = true;
		btn.textContent = 'Ukladám…';
		wp.apiFetch( { path: '/rzv/v1/admin/tree', method: 'POST', data: serialize() } )
			.then( ( t ) => {
				const notes = t.notes || [];
				tree = t;
				dirty = false;
				render();
				toast( 'Uložené.' + ( notes.length ? ' ' + notes.join( ' ' ) : '' ), null, null, notes.length ? 15000 : 5000 );
			} )
			.catch( ( err ) => {
				btn.disabled = false;
				btn.textContent = 'Uložiť zmeny';
				window.alert( 'Neuložilo sa: ' + ( ( err && err.message ) || 'neznáma chyba' ) );
			} );
	}

	/* ───────── celá obrazovka ───────── */

	function render() {
		const open = openSet();
		const first = tree.categories.length <= 3;
		app.textContent = '';
		const kats = h( 'div', { class: 'rzc-kats' }, tree.categories.map( ( k ) => katEl( k, first || open.has( String( k.id ) ) ) ) );
		if ( tree.uncategorized.length || ! tree.categories.length ) {
			kats.appendChild( katEl( { id: 0, name: 'Bez kategórie', fixed: true, services: tree.uncategorized }, true ) );
		}
		const c = tree.cennik;
		const n = tree.counts || { error: 0, warn: 0 };
		let onlyBad = false;
		let q = '';

		app.append(
			h( 'div', { class: 'rzc-header' },
				h( 'h1', null, 'Služby a kategórie' ),
				h( 'p', { class: 'rzc-intro' },
					'Všetky kategórie a služby na jednom mieste. Píšte priamo do riadkov, Enter pridá ďalší riadok, poradie zmeníte ťahaním. Pracovníkov, doplnky, otázky a ďalšie podrobnosti nastavíte cez ozubené koliesko pri službe. ',
					c.enabled ? h( 'span', null, 'Služby označené ', h( 'span', { class: 'rzc-badge rzc-badge--cennik' }, 'cenník' ), ' sa preberajú z cenníka', c.two_way ? ' – zmena názvu, ceny a trvania sa zapíše aj tam.' : ' – názov a cenu meňte v cenníku.', ' ', h( 'a', { href: c.settings }, 'Nastavenie prepojenia' ) )
						: ( c.url ? h( 'a', { href: c.settings }, 'Služby sa dajú prebrať z cenníka na webe →' ) : null )
				),
				( n.error + n.warn ) ? h( 'div', { class: 'rzc-alert' }, icon( 'warning' ), ' Niečo chýba: ',
					n.error ? h( 'strong', null, n.error + ' služieb sa nedá rezervovať' ) : null, n.error && n.warn ? ', ' : '', n.warn ? n.warn + ' na skontrolovanie' : '', '. ',
					h( 'a', { href: 'admin.php?page=rzv-health' }, 'Zobraziť, čo treba doplniť' ) ) : null,
				h( 'div', { class: 'rzc-tools' },
					h( 'span', { class: 'rzc-search' }, icon( 'search' ), h( 'input', { type: 'search', class: 'rzc-in', placeholder: 'Hľadať službu…', oninput: ( e ) => { q = e.target.value; search( q, onlyBad ); } } ) ),
					h( 'label', { class: 'rzc-filter' }, h( 'input', { type: 'checkbox', onchange: ( e ) => { onlyBad = e.target.checked; search( q, onlyBad ); } } ), ' len na doplnenie' ),
					h( 'button', { type: 'button', class: 'button', onclick: () => { app.querySelectorAll( '.rzc-kat' ).forEach( ( k ) => k.classList.add( 'is-open' ) ); saveOpen(); } }, 'Rozbaliť všetko' ),
					h( 'button', { type: 'button', class: 'button', onclick: () => { app.querySelectorAll( '.rzc-kat' ).forEach( ( k ) => k.classList.remove( 'is-open' ) ); saveOpen(); } }, 'Zbaliť všetko' ),
					h( 'a', { class: 'button', href: 'admin.php?page=rzv-tools' }, icon( 'download' ), ' Export' ),
					c.url ? h( 'a', { class: 'button', href: c.url }, icon( 'tag' ), ' Cenník' ) : null
				),
				h( 'div', { class: 'rzc-legend', 'aria-hidden': 'true' }, h( 'span' ), h( 'span', null, 'Názov' ), h( 'span', null, 'Trvanie (min)' ), h( 'span', null, '+ po (min)' ), h( 'span', null, 'Cena (' + tree.currency + ')' ), h( 'span', null, 'Aktívna' ), h( 'span' ), h( 'span' ) )
			),
			kats,
			h( 'button', { type: 'button', class: 'button button-hero rzc-add-kat', onclick: () => {
				const el = katEl( { id: 0, services: [], children: [], visible: 1 }, true );
				const fixed = kats.querySelector( '.rzc-kat--fixed' );
				kats.insertBefore( el, fixed );
				initSortables( el );
				el.querySelector( '.rzc-kat-name' ).focus();
				setDirty( true );
			} }, icon( 'plus-alt2' ), ' Pridať kategóriu' ),
			h( 'div', { class: 'rzc-savebar' },
				h( 'span', { class: 'rzc-status' } ),
				h( 'button', { type: 'button', class: 'button rzc-discard', onclick: () => { if ( window.confirm( 'Zahodiť všetky neuložené zmeny?' ) ) { dirty = false; render(); } } }, 'Zahodiť zmeny' ),
				h( 'button', { type: 'button', class: 'button button-primary button-large rzc-save', onclick: save }, 'Uložiť zmeny' )
			),
			h( 'div', { id: 'rzc-toasts', 'aria-live': 'polite' } )
		);

		$( kats ).sortable( { handle: '.rzc-kat-handle', axis: 'y', items: '> .rzc-kat:not(.rzc-kat--fixed)', placeholder: 'rzc-placeholder', forcePlaceholderSize: true, update: () => setDirty( true ) } );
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
}( jQuery ) );
