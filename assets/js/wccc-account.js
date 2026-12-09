/**
 * Customer Club - "Introduce friends" account page.
 * Copy and share the invitation link. No dependencies, no external requests.
 */

( function () {
	'use strict';

	var root = document.querySelector( '.wccc-club' );
	if ( ! root ) {
		return;
	}

	var strings = window.wcccAccount || {};
	var feedback = root.querySelector( '.wccc-feedback' );
	var share = root.querySelector( '.wccc-share' );

	// The share sheet exists only in browsers that support it (mostly phones).
	if ( share && navigator.share ) {
		share.hidden = false;
	}

	function show( message ) {
		if ( feedback ) {
			feedback.textContent = message;
		}
	}

	function copyText( text ) {
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text );
		}

		// Older browsers and plain http: fall back to selecting the field.
		return new Promise( function ( resolve, reject ) {
			var input = root.querySelector( '.wccc-link-input' );
			var ok = false;
			try {
				input.select();
				input.setSelectionRange( 0, 99999 );
				ok = document.execCommand( 'copy' );
			} catch ( e ) {
				ok = false;
			}
			input.blur();
			if ( ok ) {
				resolve();
			} else {
				reject( new Error( 'copy failed' ) );
			}
		} );
	}

	root.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.wccc-copy, .wccc-share' );
		var target;

		if ( ! button ) {
			return;
		}
		target = root.querySelector( button.getAttribute( 'data-target' ) );
		if ( ! target ) {
			return;
		}
		event.preventDefault();

		if ( button.classList.contains( 'wccc-share' ) && navigator.share ) {
			navigator.share( {
				title: strings.title,
				text: strings.text + ' ' + target.value,
				url: target.value
			} ).catch( function () {} );
			return;
		}

		copyText( target.value ).then(
			function () {
				show( strings.copied );
			},
			function () {
				show( strings.failed );
			}
		);
	} );
}() );
