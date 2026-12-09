/* global jQuery, kanonConnectorStockLock */
/**
 * Read-only stock inputs for products Kanon fulfills. The server ignores these edits anyway; this
 * keeps people from typing a number that will not be saved. Only stock that is already managed when
 * the page loads is locked, so stock management can still be switched on for a new product.
 */
( function ( $ ) {
	'use strict';

	var settings = window.kanonConnectorStockLock || {};

	function exempt() {
		var box = $( '#' + settings.exemptField );
		return box.length && box.is( ':checked' );
	}

	// Pairs of [manage stock checkbox, quantity input] for the product and each loaded variation.
	function pairs() {
		var list = [ [ $( '#_manage_stock' ), $( '#_stock' ) ] ];
		$( 'input[name^="variable_manage_stock["]' ).each( function () {
			var match = this.name.match( /\[(\d+)\]/ );
			if ( match ) {
				list.push( [ $( this ), $( 'input[name="variable_stock[' + match[ 1 ] + ']"]' ) ] );
			}
		} );
		return list;
	}

	function apply() {
		var free = exempt();
		pairs().forEach( function ( pair ) {
			var manage = pair[ 0 ];
			var stock = pair[ 1 ];
			if ( ! manage.length ) {
				return;
			}
			if ( undefined === manage.data( 'kanonManagedAtLoad' ) ) {
				manage.data( 'kanonManagedAtLoad', manage.is( ':checked' ) );
			}
			var locked = ! free && manage.data( 'kanonManagedAtLoad' );
			manage.toggleClass( 'kanon-connector-locked', locked );
			stock.prop( 'readonly', locked ).attr( 'title', locked ? settings.title : null );
		} );
	}

	// A locked checkbox may not be switched off. It stays enabled so its value is still submitted.
	$( document ).on( 'click', '.kanon-connector-locked', function ( event ) {
		if ( this.checked ) {
			event.preventDefault();
		}
	} );
	$( document ).on( 'change', '#' + settings.exemptField, apply );
	$( document ).on( 'woocommerce_variations_loaded woocommerce_variations_added', apply );
	$( apply );
}( jQuery ) );
