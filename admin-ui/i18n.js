/*
 * - admin-ui: náhrada wp.i18n pre hostiteľov bez WordPressu (Grav, app, vývojový hostiteľ).
 * - Funkcie __, _x, _n, _nx, sprintf a setLocaleData majú rovnaké parametre ako wp.i18n.
 * - Preklady sú súbory JED JSON z rezervacie/languages (rezervacie-<jazyk>-<md5>.json), ktoré vytvorí wp i18n make-json.
 * - Hostiteľ pred skriptom obrazovky zavolá wp.i18n.setLocaleData(locale_data.messages, 'rezervacie').
 * - Viac volaní setLocaleData pre jednu doménu preklady zlúči, ako vo WordPresse.
 * - Kľúč prekladu s kontextom je kontext, znak \u0004 a text.
 * - Tvar množného čísla určí výraz plural-forms zo súboru; vyhodnotí ho malý parser bez eval.
 * - Text bez prekladu ostane anglický; pri množnom čísle platí jednotné číslo len pre n = 1.
 * - Ak hostiteľ už má wp.i18n (WordPress), súbor nič nezmení.
 */
( function () {
	'use strict';

	window.wp = window.wp || {};
	if ( window.wp.i18n ) return;

	const domains = {};

	/* Parser výrazu plural-forms: n, čísla, zátvorky, ! * / % + - < > <= >= == != && || a ?: (ako v jazyku C). */
	function compile( expr ) {
		const tokens = String( expr ).match( /\d+|n|&&|\|\||==|!=|<=|>=|[!*/%+\-<>?:()]/g ) || [];
		let pos = 0;
		const peek = () => tokens[ pos ];
		const next = () => tokens[ pos++ ];
		const binary = [
			[ '||' ], [ '&&' ], [ '==', '!=' ], [ '<', '>', '<=', '>=' ], [ '+', '-' ], [ '*', '/', '%' ],
		];
		const ops = {
			'||': ( a, b ) => ( a || b ? 1 : 0 ),
			'&&': ( a, b ) => ( a && b ? 1 : 0 ),
			'==': ( a, b ) => ( a === b ? 1 : 0 ),
			'!=': ( a, b ) => ( a !== b ? 1 : 0 ),
			'<': ( a, b ) => ( a < b ? 1 : 0 ),
			'>': ( a, b ) => ( a > b ? 1 : 0 ),
			'<=': ( a, b ) => ( a <= b ? 1 : 0 ),
			'>=': ( a, b ) => ( a >= b ? 1 : 0 ),
			'+': ( a, b ) => a + b,
			'-': ( a, b ) => a - b,
			'*': ( a, b ) => a * b,
			'/': ( a, b ) => ( b ? Math.floor( a / b ) : 0 ),
			'%': ( a, b ) => ( b ? a % b : 0 ),
		};
		function primary() {
			const t = next();
			if ( t === '(' ) {
				const e = ternary();
				next();
				return e;
			}
			if ( t === '!' ) {
				const e = primary();
				return ( n ) => ( e( n ) ? 0 : 1 );
			}
			if ( t === 'n' ) return ( n ) => n;
			const v = parseInt( t, 10 ) || 0;
			return () => v;
		}
		function level( i ) {
			if ( i >= binary.length ) return primary();
			let left = level( i + 1 );
			while ( binary[ i ].indexOf( peek() ) >= 0 ) {
				const op = ops[ next() ];
				const l = left, r = level( i + 1 );
				left = ( n ) => op( l( n ), r( n ) );
			}
			return left;
		}
		function ternary() {
			const cond = level( 0 );
			if ( peek() !== '?' ) return cond;
			next();
			const yes = ternary();
			next();
			const no = ternary();
			return ( n ) => ( cond( n ) ? yes( n ) : no( n ) );
		}
		const fn = ternary();
		return ( n ) => fn( n );
	}

	function setLocaleData( data, domain ) {
		const name = domain || 'default';
		const d = domains[ name ] || ( domains[ name ] = { messages: {}, plural: null } );
		Object.keys( data || {} ).forEach( ( k ) => {
			if ( k === '' ) {
				const m = /plural\s*=\s*([^;]*)/.exec( String( ( data[ '' ] || {} )[ 'plural-forms' ] || '' ) );
				if ( m ) d.plural = compile( m[ 1 ] );
				return;
			}
			d.messages[ k ] = data[ k ];
		} );
	}

	function translate( domain, context, single, plural, n ) {
		const d = domains[ domain || 'default' ];
		const key = context ? context + '\u0004' + single : single;
		const forms = d && d.messages[ key ];
		if ( forms !== undefined ) {
			const list = Array.isArray( forms ) ? forms : [ forms ];
			const i = n === undefined ? 0 : ( d.plural ? d.plural( n ) : ( n === 1 ? 0 : 1 ) );
			if ( list[ i ] !== undefined && list[ i ] !== '' ) return String( list[ i ] );
		}
		return n === undefined || n === 1 ? single : plural;
	}

	/* sprintf ako wp.i18n: %s, %d, %i, %f s presnosťou (%.2f), poradie %1$s a %%. */
	function sprintf( format, ...args ) {
		let i = 0;
		return String( format ).replace( /%(?:(\d+)\$)?(?:\.(\d+))?([sdif%])/g, ( m, pos, prec, type ) => {
			if ( type === '%' ) return '%';
			const v = args[ pos ? pos - 1 : i++ ];
			if ( type === 'd' || type === 'i' ) return String( parseInt( v, 10 ) || 0 );
			if ( type === 'f' ) {
				const f = parseFloat( v ) || 0;
				return prec !== undefined ? f.toFixed( +prec ) : String( f );
			}
			return String( v === undefined ? '' : v );
		} );
	}

	window.wp.i18n = {
		__: ( text, domain ) => translate( domain, '', text ),
		_x: ( text, context, domain ) => translate( domain, context, text ),
		_n: ( single, plural, n, domain ) => translate( domain, '', single, plural, n ),
		_nx: ( single, plural, n, context, domain ) => translate( domain, context, single, plural, n ),
		sprintf,
		setLocaleData,
	};
} )();
