/**
 * RelyWP Store Credit - "Store credit / gift card" product type editor.
 *
 * - Opts the pricing / tax / inventory groups into the product type (WooCommerce
 *   only shows them for its own types) and keeps the product virtual.
 * - Shows the amount fields that apply to the chosen credit-amount mode.
 * - Drives the dynamic product image builder and its live preview.
 */
( function ( $ ) {
	'use strict';

	var cfg  = window.sscpGiftcardAdmin || {};
	var TYPE = cfg.type || 'sscp_giftcard';

	function isOurType() {
		return $( 'select#product-type' ).val() === TYPE;
	}

	/**
	 * WooCommerce toggles editor sections with show_if_{type} classes; add ours
	 * to the sections a store credit product still needs.
	 */
	function addTypeClasses() {
		$( '#general_product_data .show_if_simple, #inventory_product_data .show_if_simple, #inventory_product_data .options_group' )
			.addClass( 'show_if_' + TYPE );
	}

	/**
	 * Store credit is always digital: keep the (hidden) virtual box ticked so
	 * WooCommerce hides shipping and skips it in the cart.
	 */
	function syncVirtual() {
		if ( ! isOurType() ) {
			return;
		}
		var $virtual = $( 'input#_virtual' );
		if ( $virtual.length && ! $virtual.is( ':checked' ) ) {
			$virtual.prop( 'checked', true ).trigger( 'change' );
		}
	}

	/**
	 * Show only the fields relevant to the selected amount mode / image toggle.
	 */
	function syncFields() {
		var $panel = $( '#sscp_giftcard_product_data' );
		if ( $panel.length ) {
			var mode = $( '#_sscp_giftcard_amount_mode' ).val();

			$panel.find( '.sscp-giftcard-field-fixed' ).toggle( 'fixed' === mode );
			$panel.find( '.sscp-giftcard-field-custom' ).toggle( 'custom' === mode );
			$panel.find( '.sscp-giftcard-field-preset' ).toggle( 'preset' === mode );
			$panel.find( '.sscp-giftcard-mode-help' ).hide().filter( '[data-mode="' + mode + '"]' ).show();

			$panel.find( '.sscp-giftcard-image-builder' ).toggle( $( '#_sscp_giftcard_image_enabled' ).is( ':checked' ) );
		}

		var $legacy = $( '#sscp_giftcard_legacy_product_data' );
		if ( $legacy.length ) {
			var on   = $( '#_sscp_giftcard_legacy_enabled' ).is( ':checked' );
			var lmod = $( '#_sscp_giftcard_legacy_mode' ).val();
			$legacy.find( '.sscp-giftcard-legacy-options' ).toggle( on );
			$legacy.find( '.sscp-giftcard-legacy-field-fixed' ).toggle( on && 'fixed' === lmod );
		}
	}

	/* ------------------------------------------------------------------
	 * Dynamic image builder + preview
	 * --------------------------------------------------------------- */

	function parseAmount( raw ) {
		var sep = ( cfg.currency && cfg.currency.decimalSep ) || '.';
		var str = String( raw == null ? '' : raw ).replace( sep, '.' ).replace( /[^0-9.\-]/g, '' );
		return parseFloat( str );
	}

	/**
	 * The amount printed on the preview: whatever the current mode would show
	 * first on the product page, or a sample.
	 */
	function sampleAmount() {
		var mode = $( '#_sscp_giftcard_amount_mode' ).val();
		var n;

		if ( 'fixed' === mode ) {
			n = parseAmount( $( '#_sscp_giftcard_amount' ).val() );
		} else if ( 'custom' === mode ) {
			n = parseAmount( $( '#_sscp_giftcard_min' ).val() );
		} else if ( 'preset' === mode ) {
			n = parseAmount( String( $( '#_sscp_giftcard_presets' ).val() || '' ).split( /[,;\s]+/ )[ 0 ] );
		} else {
			n = parseAmount( $( '#_sale_price' ).val() );
			if ( ! ( n > 0 ) ) {
				n = parseAmount( $( '#_regular_price' ).val() );
			}
		}

		if ( ! ( n > 0 ) ) {
			n = cfg.sampleAmount || 25;
		}

		return window.sscpFormatCardAmount ? window.sscpFormatCardAmount( n, cfg.currency ) : String( n );
	}

	function fieldValue( key ) {
		var $f = $( '#sscp_giftcard_product_data [data-card-key="' + key + '"]' );
		if ( 'checkbox' === $f.attr( 'type' ) ) {
			return $f.is( ':checked' ) ? 1 : 0;
		}
		return $f.val();
	}

	function syncBgFields() {
		var type = fieldValue( 'bgType' );
		$( '#sscp_giftcard_product_data .sscp-card-bg-field' ).each( function () {
			var show = String( $( this ).data( 'bg-show' ) ).split( ' ' );
			$( this ).toggle( show.indexOf( type ) !== -1 );
		} );
	}

	function renderPreview() {
		var $preview = $( '#sscp-giftcard-image-preview' );
		if ( ! $preview.length || ! window.sscpBuildVoucherCardSVG ) {
			return;
		}

		syncBgFields();

		$preview.html( window.sscpBuildVoucherCardSVG( {
			uid: 'preview',
			template: fieldValue( 'template' ),
			title: fieldValue( 'title' ),
			showTitle: fieldValue( 'showTitle' ),
			showStore: fieldValue( 'showStore' ),
			storeName: cfg.storeName || '',
			bgType: fieldValue( 'bgType' ),
			bgColor: fieldValue( 'bgColor' ),
			bgColor2: fieldValue( 'bgColor2' ),
			pattern: fieldValue( 'pattern' ),
			bgImage: fieldValue( 'bgImage' ),
			logo: fieldValue( 'logo' ),
			logoPos: fieldValue( 'logoPos' ),
			textColor: fieldValue( 'textColor' ),
			accentColor: fieldValue( 'accentColor' ),
			amountPos: fieldValue( 'amountPos' ),
			amountSize: fieldValue( 'amountSize' ),
			amount: sampleAmount(),
			showCode: 0
		} ) );
	}

	function initColorPickers() {
		if ( ! $.fn.wpColorPicker ) {
			return;
		}
		$( '#sscp_giftcard_product_data .sscp-color-field' ).wpColorPicker( {
			change: function () {
				// Defer so the input value is updated before it is read.
				setTimeout( renderPreview, 30 );
			},
			clear: function () {
				setTimeout( renderPreview, 30 );
			}
		} );
	}

	function initImagePickers() {
		$( document ).on( 'click', '#sscp_giftcard_product_data .sscp-image-select', function ( e ) {
			e.preventDefault();
			var $field = $( this ).closest( '.sscp-field-image' ).find( '.sscp-image-url' );

			if ( ! window.wp || ! window.wp.media ) {
				return;
			}

			var frame = window.wp.media( {
				title: ( cfg.i18n && cfg.i18n.selectImage ) || 'Select or upload an image',
				button: { text: ( cfg.i18n && cfg.i18n.useImage ) || 'Use this image' },
				multiple: false
			} );

			frame.on( 'select', function () {
				var attachment = frame.state().get( 'selection' ).first().toJSON();
				$field.val( attachment.url ).trigger( 'change' );
			} );

			frame.open();
		} );

		$( document ).on( 'click', '#sscp_giftcard_product_data .sscp-image-clear', function ( e ) {
			e.preventDefault();
			$( this ).closest( '.sscp-field-image' ).find( '.sscp-image-url' ).val( '' ).trigger( 'change' );
		} );
	}

	$( function () {
		if ( ! $( '#sscp_giftcard_product_data' ).length && ! $( '#sscp_giftcard_legacy_product_data' ).length ) {
			return;
		}

		addTypeClasses();
		initColorPickers();
		initImagePickers();

		var $type = $( 'select#product-type' );
		$type.on( 'change', function () {
			syncVirtual();
			syncFields();
		} );
		$( document.body ).on( 'woocommerce-product-type-change', syncFields );

		$( document.body ).on(
			'change',
			'#_sscp_giftcard_amount_mode, #_sscp_giftcard_image_enabled, #_sscp_giftcard_legacy_enabled, #_sscp_giftcard_legacy_mode',
			function () {
				syncFields();
				renderPreview();
			}
		);

		$( document.body ).on(
			'change input',
			'#sscp_giftcard_product_data [data-card-key], #_sscp_giftcard_amount, #_sscp_giftcard_min, #_sscp_giftcard_presets, #_regular_price, #_sale_price',
			renderPreview
		);

		// Let WooCommerce re-evaluate its show/hide rules now the classes are in place.
		$type.trigger( 'change' );

		syncFields();
		renderPreview();
	} );
}( jQuery ) );
