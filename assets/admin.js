/* global kanonConnectorAdmin */
/**
 * Copy buttons: <button data-kanon-copy="#element-id">.
 */
( function () {
	'use strict';

	var text = window.kanonConnectorAdmin || {};

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-kanon-copy]' );
		if ( ! button ) {
			return;
		}
		var source = document.querySelector( button.getAttribute( 'data-kanon-copy' ) );
		if ( ! source ) {
			return;
		}
		var value = 'value' in source ? source.value : source.textContent;
		var original = button.textContent;
		var done = function () {
			button.textContent = text.copied || 'Copied';
			window.setTimeout( function () {
				button.textContent = original;
			}, 1500 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( value ).then( done, function () {
				window.alert( text.failed );
			} );
		} else if ( 'select' in source ) {
			source.select();
			document.execCommand( 'copy' );
			done();
		}
	} );
}() );
