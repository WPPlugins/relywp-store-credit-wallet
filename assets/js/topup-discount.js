/**
 * RelyWP Store Credit - bulk credit purchase discounts (PRO).
 *
 * Shows a live savings message on the buy-credit form: the discount the
 * customer is already getting, and how much more to spend to reach the next
 * tier. Updates as they change the amount.
 */
( function () {
	'use strict';

	var data = window.sscpTopupDiscount || {};
	var tiers = Array.isArray( data.tiers ) ? data.tiers : [];
	var currency = data.currency || {};
	var i18n = data.i18n || {};

	if ( ! tiers.length ) {
		return;
	}

	// Normalise tier numbers once (wp_localize_script delivers them as strings).
	tiers = tiers
		.map( function ( tier ) {
			return {
				threshold: parseFloat( tier.threshold ) || 0,
				type: 'fixed' === tier.type ? 'fixed' : 'percent',
				value: parseFloat( tier.value ) || 0,
			};
		} )
		.filter( function ( tier ) {
			return tier.threshold > 0 && tier.value > 0;
		} )
		.sort( function ( a, b ) {
			return a.threshold - b.threshold;
		} );

	if ( ! tiers.length ) {
		return;
	}

	var decimals = parseInt( currency.decimals, 10 );
	if ( isNaN( decimals ) ) {
		decimals = 2;
	}

	function round2( value ) {
		return Math.round( ( value + Number.EPSILON ) * 100 ) / 100;
	}

	function formatMoney( amount ) {
		var negative = amount < 0;
		amount = Math.abs( amount );

		var fixed = amount.toFixed( decimals );
		var parts = fixed.split( '.' );

		parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, currency.thousandSep || ',' );

		var num = parts.length > 1 ? parts[ 0 ] + ( currency.decimalSep || '.' ) + parts[ 1 ] : parts[ 0 ];
		var format = currency.format || '%1$s%2$s';
		var formatted = format
			.replace( '%1$s', currency.symbol || '' )
			.replace( '%2$s', num );

		return ( negative ? '-' : '' ) + formatted;
	}

	function tierLabel( tier ) {
		if ( 'fixed' === tier.type ) {
			return formatMoney( tier.value );
		}
		// Trim a trailing .0 / .00 from whole percentages for a cleaner read.
		var pct = parseFloat( tier.value.toFixed( 2 ) );
		return pct + '%';
	}

	function tierDiscount( tier, amount ) {
		if ( 'fixed' === tier.type ) {
			return Math.min( tier.value, amount );
		}
		return amount * ( tier.value / 100 );
	}

	function fillTemplate( template, tokens ) {
		return String( template ).replace( /\{(\w+)\}/g, function ( match, key ) {
			return Object.prototype.hasOwnProperty.call( tokens, key ) ? tokens[ key ] : match;
		} );
	}

	function buildMessage( amount ) {
		var current = null;
		var next = null;
		var i;

		for ( i = 0; i < tiers.length; i++ ) {
			if ( amount >= tiers[ i ].threshold ) {
				current = tiers[ i ];
			} else if ( null === next ) {
				next = tiers[ i ];
			}
		}

		var lines = [];

		if ( current ) {
			var discount = round2( tierDiscount( current, amount ) );
			var price = round2( amount - discount );
			lines.push(
				fillTemplate( i18n.current || '', {
					discount: tierLabel( current ),
					price: formatMoney( price ),
					credit: formatMoney( amount ),
				} )
			);
		}

		if ( next ) {
			lines.push(
				fillTemplate( i18n.next || '', {
					amount: formatMoney( round2( next.threshold - amount ) ),
					discount: tierLabel( next ),
				} )
			);
		} else if ( current ) {
			lines.push(
				fillTemplate( i18n.best || '', {
					discount: tierLabel( current ),
				} )
			);
		}

		return { lines: lines, hasDiscount: !! current };
	}

	function init( form ) {
		var input = form.querySelector( '#sscp-topup-amount, input[name="sscp_topup_amount"]' );
		var box = form.querySelector( '[data-sscp-topup-discount]' );

		if ( ! input || ! box ) {
			return;
		}

		var msg = box.querySelector( '[data-sscp-topup-discount-msg]' ) || box;
		var hasFixed = form.classList.contains( 'sscp-topup--has-fixed' );
		var deliveries = form.querySelectorAll( 'input[name="sscp_topup_delivery"]' );

		// Fixed-amount vouchers are sold at their own price, so no bulk discount
		// applies - the custom amount input is swapped out for the voucher cards.
		function buyingFixedVoucher() {
			if ( ! hasFixed ) {
				return false;
			}

			// A single available delivery is a hidden input, which is never :checked.
			var delivery =
				form.querySelector( 'input[name="sscp_topup_delivery"]:checked' ) ||
				form.querySelector( 'input[name="sscp_topup_delivery"]' );

			return !! delivery && 'voucher' === delivery.value;
		}

		function hide() {
			box.hidden = true;
			box.classList.remove( 'is-active' );
		}

		function update() {
			if ( buyingFixedVoucher() ) {
				hide();
				return;
			}

			var amount = parseFloat( input.value );
			if ( isNaN( amount ) || amount <= 0 ) {
				hide();
				return;
			}

			var result = buildMessage( amount );

			if ( ! result.lines.length ) {
				hide();
				return;
			}

			msg.textContent = result.lines.join( ' ' );
			box.hidden = false;
			box.classList.toggle( 'is-active', result.hasDiscount );
		}

		input.addEventListener( 'input', update );
		input.addEventListener( 'change', update );
		Array.prototype.forEach.call( deliveries, function ( radio ) {
			radio.addEventListener( 'change', update );
		} );
		update();
	}

	function boot() {
		var forms = document.querySelectorAll( '.sscp-topup-form' );
		Array.prototype.forEach.call( forms, init );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
