/**
 * Customer Club - admin page.
 * Variable buttons, the character/parts counter, the live preview and the
 * test-send button. No dependencies, no external requests.
 */

( function () {
	'use strict';

	var data = window.wcccAdmin || {};
	var samples = data.samples || {};
	var strings = data.strings || {};
	var page = document.querySelector( '.wccc-wrap' );
	if ( ! page ) {
		return;
	}

	function persian( value ) {
		return String( value ).replace( /\d/g, function ( digit ) {
			return '۰۱۲۳۴۵۶۷۸۹'.charAt( Number( digit ) );
		} );
	}

	// A Persian message of up to 70 characters is one SMS; longer ones use parts of 67.
	function parts( count ) {
		if ( count <= 70 ) {
			return 1;
		}
		return Math.ceil( count / 67 );
	}

	function preview( text, birthday ) {
		var values = samples;
		return text.replace( /\{([A-Za-z0-9_]+)\}/g, function ( whole, name ) {
			if ( birthday && 'occasion' === name ) {
				return samples.occasion_birthday || '';
			}
			return Object.prototype.hasOwnProperty.call( values, name ) ? values[ name ] : '';
		} );
	}

	function update( area ) {
		var box = area.closest( '.wccc-template, .wccc-row' );
		if ( ! box ) {
			return;
		}
		var text = area.value || '';
		// Array.from counts characters, not UTF-16 units.
		var count = Array.from( text ).length;
		var counter = box.querySelector( '.wccc-count' );
		var sample = box.querySelector( '.wccc-preview' );
		if ( counter ) {
			counter.textContent = persian( count ) + ' ' + strings.chars + ' — ' + persian( parts( count ) ) + ' ' + strings.parts;
		}
		if ( sample ) {
			sample.textContent = preview( text, box.getAttribute( 'data-occasion' ) === 'birthday' );
		}
	}

	function insert( area, variable ) {
		var token = '{' + variable + '}';
		var start = area.selectionStart;
		var end = area.selectionEnd;
		area.value = area.value.slice( 0, start ) + token + area.value.slice( end );
		area.selectionStart = area.selectionEnd = start + token.length;
		area.focus();
		update( area );
	}

	// The settings form must not be nested, so the test request gets its own form.
	function sendTest( button ) {
		var nonce = document.getElementById( 'wccc_test_nonce' );
		var box = button.closest( '.wccc-template' );
		var area = box ? box.querySelector( '.wccc-tmpl' ) : null;
		if ( ! nonce || ! area || ! data.testUrl ) {
			return;
		}
		var fields = [
			[ 'action', 'wccc_send_test' ],
			[ '_wpnonce', nonce.value ],
			[ 'template', button.getAttribute( 'data-template' ) ],
			[ 'text', area.value ]
		];
		var form = document.createElement( 'form' );
		form.method = 'post';
		form.action = data.testUrl;
		fields.forEach( function ( field ) {
			var input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = field[ 0 ];
			input.value = field[ 1 ];
			form.appendChild( input );
		} );
		document.body.appendChild( form );
		button.disabled = true;
		form.submit();
	}

	page.addEventListener( 'click', function ( event ) {
		var target = event.target;
		if ( ! target || ! target.closest ) {
			return;
		}
		var variable = target.closest( '.wccc-var' );
		if ( variable ) {
			var box = variable.closest( '.wccc-template, .wccc-row' );
			var area = box ? box.querySelector( '.wccc-tmpl' ) : null;
			if ( area ) {
				event.preventDefault();
				insert( area, variable.getAttribute( 'data-var' ) );
			}
			return;
		}
		var test = target.closest( '.wccc-test' );
		if ( test ) {
			event.preventDefault();
			sendTest( test );
		}
	} );

	page.addEventListener( 'input', function ( event ) {
		if ( event.target.classList && event.target.classList.contains( 'wccc-tmpl' ) ) {
			update( event.target );
		}
	} );

	// The year drop-down is only needed for a date of one specific year.
	page.addEventListener( 'change', function ( event ) {
		if ( ! event.target.classList || ! event.target.classList.contains( 'wccc-type' ) ) {
			return;
		}
		var row = event.target.closest( '.wccc-row' );
		var year = row ? row.querySelector( '.wccc-year-wrap' ) : null;
		if ( year ) {
			year.hidden = event.target.value !== 'yearly';
		}
	} );

	Array.prototype.forEach.call( page.querySelectorAll( '.wccc-tmpl' ), update );
}() );
