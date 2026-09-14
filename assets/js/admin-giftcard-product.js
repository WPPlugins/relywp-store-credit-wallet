/**
 * Store Credit product-data panel: show/hide fields based on the selected
 * options.
 */
( function ( $ ) {
	'use strict';

	function sync() {
		var $panel = $( '#sscp_giftcard_product_data' );
		if ( ! $panel.length ) {
			return;
		}

		var enabled = $( '#_sscp_is_giftcard' ).is( ':checked' );
		var mode    = $( '#_sscp_giftcard_amount_mode' ).val();

		$panel.find( '.sscp-giftcard-options' ).toggle( enabled );
		$panel.find( '.sscp-giftcard-field-fixed' ).toggle( enabled && 'fixed' === mode );
		$panel.find( '.sscp-giftcard-field-custom' ).toggle( enabled && 'custom' === mode );
	}

	$( function () {
		if ( ! $( '#sscp_giftcard_product_data' ).length ) {
			return;
		}

		sync();
		$( document.body ).on(
			'change',
			'#_sscp_is_giftcard, #_sscp_giftcard_amount_mode',
			sync
		);

		// WooCommerce fires this when switching product-data tabs.
		$( document.body ).on( 'woocommerce-product-type-change', sync );
	} );
}( jQuery ) );
