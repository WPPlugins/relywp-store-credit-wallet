/**
 * Admin order screen: store credit in the WooCommerce refund panel.
 *
 * Shows how much store credit the order used and how much of a refund goes to
 * the customer's wallet, and adds an "Also return store credit" field that is
 * sent with WooCommerce's refund (and the "Refund as store credit" button). The
 * field starts empty - nothing extra is returned unless the merchant chooses to -
 * is capped at the credit the order still holds, and warns when the refund plus
 * the credit would give back more than the items are worth. The server checks
 * the cap again before any refund is made.
 */
( function ( $ ) {
	'use strict';

	if ( typeof window.sscpRefundWallet === 'undefined' ) {
		return;
	}

	var config    = window.sscpRefundWallet;
	var precision = parseInt( config.currency.precision, 10 ) || 0;
	var factor    = Math.pow( 10, precision );

	function round( amount ) {
		return Math.round( ( Number( amount ) || 0 ) * factor ) / factor;
	}

	function money( amount ) {
		if ( typeof accounting !== 'undefined' ) {
			return accounting.formatMoney( amount, {
				symbol: config.currency.symbol,
				decimal: config.currency.decimal,
				thousand: config.currency.thousand,
				precision: precision,
				format: config.currency.format
			} );
		}
		return config.currency.symbol + Number( amount ).toFixed( precision );
	}

	function parse( raw ) {
		if ( typeof raw === 'undefined' || '' === raw ) {
			return 0;
		}
		if ( typeof accounting !== 'undefined' ) {
			return parseFloat( accounting.unformat( raw, config.currency.decimal ) ) || 0;
		}
		return parseFloat( raw ) || 0;
	}

	function sprintf( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i    = 0;
		return String( template ).replace( /%(\d+\$)?s/g, function ( match, position ) {
			return position ? args[ parseInt( position, 10 ) - 1 ] : args[ i++ ];
		} );
	}

	var outstanding   = round( config.creditOutstanding );
	var creditUsed    = Number( config.creditUsed ) || 0;
	var paidOtherwise = Number( config.paidOtherwise ) || 0;
	var creditShare   = ( creditUsed + paidOtherwise ) > 0 ? creditUsed / ( creditUsed + paidOtherwise ) : 0;

	/** The money refund currently entered. */
	function refundAmount() {
		return parse( $( 'input#refund_amount' ).val() );
	}

	/** The value of the line items being refunded (0 when refunding a bare amount). */
	function itemValue() {
		var total = 0;
		$( '.refund input.refund_line_total, .refund input.refund_line_tax' ).each( function () {
			total += parse( this.value );
		} );
		return round( total );
	}

	/** The credit amount entered in the field. */
	function creditAmount() {
		return round( parse( $( '#sscp_return_credit' ).val() ) );
	}

	/** A fair credit amount for the refund being built. */
	function suggestion() {
		var items = itemValue();
		if ( items > 0 ) {
			// Line items are valued before the credit discount, so the credit's share
			// of what they cost is the share of the whole order it paid for.
			return Math.min( outstanding, round( items * creditShare ) );
		}
		var amount = refundAmount();
		if ( amount > 0 && paidOtherwise > 0 ) {
			// A bare amount: return the same share of the credit as of the money.
			return Math.min( outstanding, round( amount / paidOtherwise * creditUsed ) );
		}
		return 0;
	}

	function row( cls, label, content ) {
		return $( '<tr />', { 'class': 'sscp-refund-wallet-row ' + cls } )
			.append( $( '<td />', { 'class': 'label' } ).append( label ) )
			.append( $( '<td />', { 'class': 'total' } ).append( content ) );
	}

	/** Add the rows to the refund panel (once per render). */
	function inject() {
		var $amountRow = $( '.wc-order-refund-items input#refund_amount' ).closest( 'tr' );
		if ( ! $amountRow.length || $amountRow.closest( 'table' ).find( '.sscp-refund-wallet-row' ).length ) {
			return;
		}

		var rows = [];

		if ( config.gatewayPaid ) {
			rows.push( row( 'sscp-gateway-note', '', $( '<em />' ).text( config.i18n.gatewayNote ) ) );
		}

		if ( creditUsed > 0 ) {
			var used = money( creditUsed );
			if ( Number( config.creditReturned ) > 0 ) {
				used += ' ' + sprintf( config.i18n.returnedSoFar, money( config.creditReturned ) );
			}
			rows.push( row( 'sscp-credit-used', config.i18n.paidWithCredit, $( '<span />' ).text( used ) ) );
		}

		if ( outstanding > 0 ) {
			// autocomplete is set with attr(): in the props object jQuery would call
			// the jQuery UI autocomplete widget instead, which throws when another
			// script on the order screen has loaded it.
			var $input = $( '<input />', {
				type: 'text',
				id: 'sscp_return_credit',
				'class': 'wc_input_price',
				placeholder: money( 0 )
			} ).attr( 'autocomplete', 'off' );
			var $help = $( '<div />', { 'class': 'sscp-return-credit-help description' } );
			rows.push( row(
				'sscp-return-credit',
				$( '<label />', { 'for': 'sscp_return_credit', text: config.i18n.returnCredit } ),
				$( '<div />' ).append( $input ).append( $help )
			) );
		}

		rows.push( row(
			'sscp-to-wallet',
			config.i18n.toWallet,
			$( '<strong />', { 'class': 'sscp-to-wallet-amount' } )
		) );

		$amountRow.after( rows );
		update();
	}

	/** Refresh the help text, warnings and wallet total. */
	function update() {
		var amount  = refundAmount();
		var credit  = creditAmount();
		var items   = itemValue();
		var suggest = suggestion();
		var $help   = $( '.sscp-return-credit-help' ).empty();

		if ( outstanding > 0 ) {
			$help.append( $( '<span />' ).text( sprintf( config.i18n.upTo, money( outstanding ) ) ) );

			if ( suggest > 0 && Math.abs( suggest - credit ) >= 1 / factor ) {
				$help.append( ' ' ).append(
					$( '<a />', { href: '#', 'class': 'sscp-use-suggested', 'data-amount': suggest } )
						.text( sprintf( config.i18n.useSuggested, money( suggest ) ) )
				);
			}

			// Items bought partly with credit: refunding their full value as money and
			// returning credit as well would give back more than they cost.
			if ( items > 0 && credit > 0 && amount + credit - items > 1 / factor ) {
				$help.append( $( '<div />', { 'class': 'sscp-refund-warning' } ).css( { color: '#b32d2e', marginTop: '4px' } ).text(
					sprintf( config.i18n.overpay, money( round( amount + credit ) ), money( items ), money( Math.max( 0, round( items - credit ) ) ) )
				) );
			} else if ( amount - Number( config.refundable ) > 1 / factor ) {
				$help.append( $( '<div />', { 'class': 'sscp-refund-warning' } ).css( { color: '#b32d2e', marginTop: '4px' } ).text(
					sprintf( config.i18n.split, money( amount ), money( Math.max( 0, round( ( items || amount ) - suggest ) ) ), money( suggest ) )
				) );
			}
		}

		var normal = credit + ( config.gatewayPaid ? amount : 0 );
		var text   = money( normal );
		if ( config.refundAsCreditButton && ! config.gatewayPaid && amount > 0 ) {
			text = sprintf( config.i18n.toWalletEither, money( normal ), money( credit + amount ) );
		}
		$( '.sscp-to-wallet-amount' ).text( text );
	}

	$( function () {
		var $box = $( '#woocommerce-order-items' );

		// WooCommerce renders the refund panel on demand and re-renders the box
		// after saves, so inject whenever it appears.
		$box.on( 'click', 'button.refund-items', function () {
			window.setTimeout( inject, 10 );
		} );
		if ( $box.length && typeof window.MutationObserver !== 'undefined' ) {
			new window.MutationObserver( inject ).observe( $box.get( 0 ), { childList: true, subtree: true } );
		}
		inject();

		$( document.body ).on(
			'change keyup',
			'.wc-order-refund-items #refund_amount, .refund input.refund_line_total, .refund input.refund_line_tax, .refund input.refund_order_item_qty',
			function () {
				// WooCommerce recalculates the refund amount on the same event.
				window.setTimeout( update, 20 );
			}
		);

		$( document.body ).on( 'keyup', '#sscp_return_credit', update );

		// Never more than the order still holds.
		$( document.body ).on( 'change', '#sscp_return_credit', function () {
			var credit = creditAmount();
			if ( credit > outstanding ) {
				$( this ).val( accounting.formatNumber( outstanding, precision, config.currency.thousand, config.currency.decimal ) );
				window.alert( sprintf( config.i18n.capped, money( outstanding ) ) );
			} else if ( credit < 0 ) {
				$( this ).val( '' );
			}
			update();
		} );

		$( document.body ).on( 'click', '.sscp-use-suggested', function ( e ) {
			e.preventDefault();
			$( '#sscp_return_credit' )
				.val( accounting.formatNumber( $( this ).data( 'amount' ), precision, config.currency.thousand, config.currency.decimal ) )
				.trigger( 'change' );
		} );

		// Send the credit with WooCommerce's refund request...
		$box.on( 'woocommerce_order_meta_box_do_refund_ajax_data', function ( e, data ) {
			var credit = Math.min( creditAmount(), outstanding );
			if ( credit > 0 ) {
				data.sscp_return_credit = credit.toFixed( precision );
			}
			return data;
		} );

		// ...and with the "Refund as store credit" button's request.
		$.ajaxPrefilter( function ( options ) {
			if ( 'string' !== typeof options.data || -1 === options.data.indexOf( 'action=sscp_refund_as_credit' ) ) {
				return;
			}
			var credit = Math.min( creditAmount(), outstanding );
			if ( credit > 0 ) {
				options.data += '&sscp_return_credit=' + encodeURIComponent( credit.toFixed( precision ) );
			}
		} );
	} );
} )( jQuery );
