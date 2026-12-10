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

	/**
	 * Rate order rows: <button data-kanon-move="up|down"> inside <tr data-kanon-rate-row>.
	 * The hidden rate_order[] inputs move with their rows, so the form posts the new order.
	 */
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-kanon-move]' );
		if ( ! button ) {
			return;
		}
		var row = button.closest( '[data-kanon-rate-row]' );
		if ( ! row ) {
			return;
		}
		var up = 'up' === button.getAttribute( 'data-kanon-move' );
		var sibling = up ? row.previousElementSibling : row.nextElementSibling;
		if ( ! sibling || ! sibling.hasAttribute( 'data-kanon-rate-row' ) ) {
			return;
		}
		if ( up ) {
			row.parentNode.insertBefore( row, sibling );
		} else {
			row.parentNode.insertBefore( sibling, row );
		}
		button.focus();
	} );

	/**
	 * A running product check: reload every few seconds so the progress bar moves, dropping the
	 * one-time "check started" message from the URL.
	 */
	var live = document.querySelector( '[data-kanon-refresh]' );
	if ( live ) {
		window.setTimeout( function () {
			var url = new URL( window.location.href );
			url.searchParams.delete( 'kanon-message' );
			window.location.replace( url.toString() );
		}, 1000 * ( parseInt( live.getAttribute( 'data-kanon-refresh' ), 10 ) || 4 ) );
	}
}() );
