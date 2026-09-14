/**
 * Admin order screen: "Refund as Store Credit" button.
 *
 * Injects a button into the WooCommerce refund panel that refunds the entered
 * amount to the customer's store credit balance instead of the payment method.
 */
( function ( $ ) {
	'use strict';

	if ( typeof window.sscpRefundCredit === 'undefined' ) {
		return;
	}

	var config = window.sscpRefundCredit;

	/**
	 * Format a numeric amount as a price string.
	 *
	 * @param {number} amount Amount.
	 * @return {string} Formatted price.
	 */
	function formatAmount( amount ) {
		if ( typeof accounting !== 'undefined' ) {
			return accounting.formatMoney( amount, {
				symbol: config.currency.symbol,
				decimal: config.currency.decimal,
				thousand: config.currency.thousand,
				precision: config.currency.precision,
				format: config.currency.format
			} );
		}
		return config.currency.symbol + Number( amount ).toFixed( config.currency.precision );
	}

	/**
	 * Build the button label from the configured template.
	 *
	 * @param {number} amount Amount.
	 * @return {string} Label text.
	 */
	function buttonLabel( amount ) {
		return String( config.labelTemplate )
			.replace( '{amount}', formatAmount( amount ) )
			.replace( '{label}', config.creditLabel );
	}

	/**
	 * Read the current refund amount from the refund panel.
	 *
	 * @return {number} Amount.
	 */
	function getRefundAmount() {
		var raw = $( 'input#refund_amount' ).val();
		if ( typeof raw === 'undefined' || '' === raw ) {
			return 0;
		}
		if ( typeof accounting !== 'undefined' ) {
			return parseFloat( accounting.unformat( raw, config.currency.decimal ) ) || 0;
		}
		return parseFloat( raw ) || 0;
	}

	/**
	 * Refresh the button label and disabled state.
	 */
	function updateButton() {
		var $btn = $( '.sscp-refund-as-credit' );
		if ( ! $btn.length ) {
			return;
		}
		var amount = getRefundAmount();
		$btn.text( buttonLabel( amount ) );
		$btn.prop( 'disabled', ! ( amount > 0 ) );
	}

	/**
	 * Inject the button into the refund actions area.
	 */
	function injectButton() {
		var $actions = $( '.wc-order-refund-items .refund-actions' );
		if ( ! $actions.length || $actions.find( '.sscp-refund-as-credit' ).length ) {
			return;
		}

		var $btn = $( '<button />', {
			type: 'button',
			'class': 'button button-primary sscp-refund-as-credit',
			text: buttonLabel( getRefundAmount() )
		} );

		var $manual = $actions.find( '.do-manual-refund' );
		if ( $manual.length ) {
			$btn.insertBefore( $manual );
		} else {
			$actions.prepend( $btn );
		}

		updateButton();
	}

	/**
	 * Collect refund data and submit it to the server.
	 */
	function submitRefund() {
		var amount = getRefundAmount();
		if ( ! ( amount > 0 ) ) {
			window.alert( config.i18n.invalidAmount );
			return;
		}

		if ( ! window.confirm( config.i18n.confirm.replace( '{amount}', formatAmount( amount ) ) ) ) {
			return;
		}

		var $wrapper = $( '#woocommerce-order-items' );
		if ( typeof $wrapper.block === 'function' ) {
			$wrapper.block( {
				message: null,
				overlayCSS: { background: '#fff', opacity: 0.6 }
			} );
		}

		var lineItemQtys = {};
		var lineItemTotals = {};
		var lineItemTaxTotals = {};

		$( '.refund input.refund_order_item_qty' ).each( function () {
			var $row = $( this ).closest( 'tr' );
			if ( $row.data( 'order_item_id' ) && this.value ) {
				lineItemQtys[ $row.data( 'order_item_id' ) ] = this.value;
			}
		} );

		$( '.refund input.refund_line_total' ).each( function () {
			var $row = $( this ).closest( 'tr' );
			if ( $row.data( 'order_item_id' ) ) {
				lineItemTotals[ $row.data( 'order_item_id' ) ] = accounting.unformat( this.value, config.currency.decimal );
			}
		} );

		$( '.refund input.refund_line_tax' ).each( function () {
			var $row = $( this ).closest( 'tr' );
			var itemId = $row.data( 'order_item_id' );
			if ( itemId ) {
				var taxId = $( this ).data( 'tax_id' );
				if ( ! lineItemTaxTotals[ itemId ] ) {
					lineItemTaxTotals[ itemId ] = {};
				}
				lineItemTaxTotals[ itemId ][ taxId ] = accounting.unformat( this.value, config.currency.decimal );
			}
		} );

		var data = {
			action: 'sscp_refund_as_credit',
			security: config.nonce,
			order_id: config.orderId,
			refund_amount: $( 'input#refund_amount' ).val(),
			refund_reason: $( 'input#refund_reason' ).val(),
			line_item_qtys: JSON.stringify( lineItemQtys, null, '' ),
			line_item_totals: JSON.stringify( lineItemTotals, null, '' ),
			line_item_tax_totals: JSON.stringify( lineItemTaxTotals, null, '' ),
			restock_refunded_items: $( '#restock_refunded_items:checked' ).length ? 'true' : 'false'
		};

		$.ajax( {
			url: config.ajaxUrl,
			data: data,
			type: 'POST',
			success: function ( response ) {
				if ( response && response.success ) {
					window.location.reload();
				} else {
					var msg = response && response.data && response.data.error ? response.data.error : config.i18n.error;
					window.alert( msg );
					if ( typeof $wrapper.unblock === 'function' ) {
						$wrapper.unblock();
					}
				}
			},
			error: function () {
				window.alert( config.i18n.error );
				if ( typeof $wrapper.unblock === 'function' ) {
					$wrapper.unblock();
				}
			}
		} );
	}

	$( function () {
		// WooCommerce injects the refund panel when "Refund" is clicked.
		$( '#woocommerce-order-items' ).on( 'click', 'button.refund-items', function () {
			window.setTimeout( injectButton, 10 );
		} );

		// The order items box is re-rendered after saves/refunds; re-inject
		// whenever the refund panel appears in the DOM.
		var $box = $( '#woocommerce-order-items' );
		if ( $box.length && typeof window.MutationObserver !== 'undefined' ) {
			var observer = new window.MutationObserver( function () {
				if ( $( '.wc-order-refund-items .refund-actions' ).length ) {
					injectButton();
				}
			} );
			observer.observe( $box.get( 0 ), { childList: true, subtree: true } );
		}

		// In case the refund panel is already open on load.
		injectButton();

		// Keep the label in sync as the amount changes.
		$( document.body ).on(
			'change keyup',
			'.wc-order-refund-items #refund_amount, .refund input.refund_line_total, .refund input.refund_line_tax, .refund input.refund_order_item_qty',
			function () {
				window.setTimeout( updateButton, 10 );
			}
		);

		$( document.body ).on( 'click', '.sscp-refund-as-credit', function ( e ) {
			e.preventDefault();
			submitRefund();
		} );
	} );
} )( jQuery );
