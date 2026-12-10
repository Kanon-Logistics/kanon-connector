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
	 * A running product check: check the products in small steps from this page and move the bar
	 * after each one, then reload to show the results. After repeated errors, fall back to reloading.
	 */
	var live = document.querySelector( '[data-kanon-audit]' );
	if ( live && window.fetch && window.FormData ) {
		var bar = live.querySelector( 'progress' );
		var seen = live.querySelector( '[data-kanon-seen]' );
		var total = live.querySelector( '[data-kanon-total]' );
		var failures = 0;
		var reload = function () {
			var url = new URL( window.location.href );
			url.searchParams.delete( 'kanon-message' );
			window.location.replace( url.toString() );
		};
		var step = function () {
			var body = new FormData();
			body.append( 'action', 'kanon_connector_audit_step' );
			body.append( '_ajax_nonce', live.getAttribute( 'data-kanon-nonce' ) );
			window.fetch( live.getAttribute( 'data-kanon-ajax' ), { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( response ) {
					if ( ! response || ! response.success ) {
						throw new Error( 'step failed' );
					}
					failures = 0;
					if ( response.data.done ) {
						reload();
						return;
					}
					bar.max = Math.max( 1, response.data.total );
					bar.value = response.data.seen;
					seen.textContent = response.data.seen;
					total.textContent = response.data.total;
					window.setTimeout( step, 300 );
				} )
				.catch( function () {
					failures++;
					window.setTimeout( failures > 3 ? reload : step, 4000 );
				} );
		};
		step();
	}
}() );
