/**
 * Registers the Store Credit payment method on the WooCommerce block checkout.
 *
 * The method is offered to any logged-in customer with an order to pay for, even
 * when their balance does not cover it: in that case the content shows a message and
 * an onCheckoutValidation observer blocks the order, rather than hiding the option.
 * Server-side is_available()/process_payment() remain the authoritative gate.
 */
( function () {
	'use strict';

	if ( ! window.wc || ! window.wc.wcBlocksRegistry || ! window.wc.wcSettings || ! window.wp ) {
		return;
	}

	var settings = window.wc.wcSettings.getSetting( 'sscp_store_credit_data', {} );
	var createElement = window.wp.element.createElement;
	var useEffect = window.wp.element.useEffect;
	var decodeEntities = window.wp.htmlEntities.decodeEntities;
	var label = decodeEntities( settings.title || 'Store Credit' );
	var insufficientMessage = decodeEntities(
		settings.insufficientMessage || 'Your store credit balance does not cover this order total.'
	);

	/**
	 * Put the customer's available credit toward the order (partial redemption) and
	 * move them off this gateway, then reload so the discounted totals and the newly
	 * selected payment method take effect. Mirrors the classic checkout button, reusing
	 * the reload the block redemption tool already relies on to refresh totals.
	 */
	function applyAvailableCredit() {
		if ( ! settings.ajaxUrl ) {
			return;
		}
		var body = 'action=sscp_gateway_apply_available_credit&nonce=' + encodeURIComponent( settings.applyNonce || '' );
		window.fetch( settings.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( res ) {
			if ( res && res.success ) {
				window.location.reload();
			}
		} ).catch( function () {} );
	}

	/**
	 * Magnitude (major units) of any store-credit redemption discount fee currently on
	 * the cart. The gateway adds this back and charges the full order value, so it must
	 * be added to the total the balance is compared against. 0 when there is no fee or
	 * the cart store is unavailable.
	 *
	 * @param {number} minor Currency minor-unit count.
	 * @return {number} Applied credit fee.
	 */
	function appliedCreditFee( minor ) {
		if ( ! settings.feeLabel || ! window.wp || ! window.wp.data ) {
			return 0;
		}
		var cart;
		try {
			cart = window.wp.data.select( 'wc/store/cart' ).getCartData();
		} catch ( e ) {
			return 0;
		}
		if ( ! cart || ! Array.isArray( cart.fees ) ) {
			return 0;
		}
		var div = Math.pow( 10, minor );
		var sum = 0;
		cart.fees.forEach( function ( fee ) {
			if ( ! fee || fee.name !== settings.feeLabel || ! fee.totals ) {
				return;
			}
			var t = parseFloat( fee.totals.total );
			var x = parseFloat( fee.totals.total_tax );
			if ( ! isNaN( t ) ) {
				sum += Math.abs( t );
			}
			if ( ! isNaN( x ) ) {
				sum += Math.abs( x );
			}
		} );
		return sum / div;
	}

	/**
	 * The full order value (major units) the gateway would charge - the block total
	 * with any redemption discount fee added back. 0 when unknown.
	 *
	 * @param {Object} billing Billing data prop.
	 * @return {number} Order total.
	 */
	function orderTotal( billing ) {
		if ( ! billing || ! billing.cartTotal ) {
			return 0;
		}
		var minor = billing.currency && typeof billing.currency.minorUnit === 'number' ? billing.currency.minorUnit : 2;
		var total = parseInt( billing.cartTotal.value, 10 ) / Math.pow( 10, minor );
		if ( isNaN( total ) ) {
			return 0;
		}
		return total + appliedCreditFee( minor );
	}

	/**
	 * Whether the customer's balance cannot cover the current order total.
	 *
	 * @param {Object} billing Billing data prop.
	 * @return {boolean} True when the balance is short.
	 */
	function isInsufficient( billing ) {
		if ( typeof settings.balanceValue !== 'number' ) {
			return false;
		}
		var total = orderTotal( billing );
		return total > 0 && settings.balanceValue + 0.0001 < total;
	}

	/**
	 * Hold the block checkout's Place Order button disabled while `shouldDisable` is
	 * true. That button is React-controlled, so a re-render can clear a plain
	 * `disabled` we set; a MutationObserver re-applies it (with per-change guards so it
	 * never re-triggers itself). The effect is only mounted while this method's content
	 * is (i.e. Store Credit is selected), and its cleanup restores the button when the
	 * balance covers the order or another method is chosen.
	 *
	 * @param {boolean} shouldDisable Whether to keep the button disabled.
	 */
	function useDisablePlaceOrder( shouldDisable ) {
		useEffect( function () {
			if ( ! shouldDisable || typeof window.MutationObserver === 'undefined' ) {
				return undefined;
			}

			var SELECTOR = '.wc-block-components-checkout-place-order-button';
			var CLASS = 'sscp-place-order-disabled';

			function apply() {
				var buttons = document.querySelectorAll( SELECTOR );
				Array.prototype.forEach.call( buttons, function ( btn ) {
					// Guard each write so a no-op pass cannot re-trigger the observer.
					if ( ! btn.disabled ) {
						btn.disabled = true;
					}
					if ( ! btn.classList.contains( CLASS ) ) {
						btn.classList.add( CLASS );
					}
					if ( 'true' !== btn.getAttribute( 'aria-disabled' ) ) {
						btn.setAttribute( 'aria-disabled', 'true' );
					}
				} );
			}

			apply();

			var observer = new window.MutationObserver( apply );
			observer.observe( document.body, {
				subtree: true,
				childList: true,
				attributes: true,
				attributeFilter: [ 'disabled', 'class' ]
			} );

			return function () {
				observer.disconnect();
				var buttons = document.querySelectorAll( SELECTOR );
				Array.prototype.forEach.call( buttons, function ( btn ) {
					btn.classList.remove( CLASS );
					btn.removeAttribute( 'aria-disabled' );
					// Hand control of the disabled state back to the checkout.
					btn.disabled = false;
				} );
			};
		}, [ shouldDisable ] );
	}

	/**
	 * Description, available balance and (when short) the insufficient-balance notice.
	 * Registers an onCheckoutValidation observer that blocks the order while short and
	 * disables the Place Order button.
	 *
	 * @param {Object} props Payment method props.
	 * @return {Object} React element.
	 */
	function Content( props ) {
		var billing = props ? props.billing : null;
		var events = props ? props.eventRegistration : null;
		var short = isInsufficient( billing );

		// Disable the Place Order button while the balance is short.
		useDisablePlaceOrder( short );

		// Block checkout submission while the balance cannot cover the order. This
		// observer is only mounted while Store Credit is the selected method, so it
		// never affects other payment methods. Supports the current and older event
		// names across WooCommerce Blocks versions.
		useEffect( function () {
			if ( ! events ) {
				return undefined;
			}
			var register = events.onCheckoutValidation
				|| events.onCheckoutValidationBeforeProcessing
				|| events.onCheckoutBeforeProcessing;
			if ( typeof register !== 'function' ) {
				return undefined;
			}
			return register( function () {
				if ( isInsufficient( billing ) ) {
					return { errorMessage: insufficientMessage };
				}
				return true;
			} );
		}, [ events, billing ] );

		var lines = [];

		if ( settings.description ) {
			lines.push( createElement( 'span', { key: 'desc' }, decodeEntities( settings.description ) ) );
		}

		if ( settings.balance ) {
			lines.push(
				createElement(
					'span',
					{ key: 'bal', className: 'sscp-gateway-balance' },
					( settings.balanceLabel ? decodeEntities( settings.balanceLabel ) + ' ' : '' ) + decodeEntities( settings.balance )
				)
			);
		}

		if ( short ) {
			lines.push(
				createElement(
					'span',
					{ key: 'short', className: 'sscp-gateway-insufficient' },
					insufficientMessage
				)
			);

			// One-click: apply their available credit toward the order and move to a
			// method that can pay the remainder.
			if ( typeof settings.applicableCredit === 'number' && settings.applicableCredit > 0 ) {
				lines.push(
					createElement(
						'button',
						{
							key: 'apply',
							type: 'button',
							className: 'sscp-gateway-apply-credit',
							onClick: function ( e ) {
								e.currentTarget.disabled = true;
								applyAvailableCredit();
							}
						},
						decodeEntities( settings.applyCreditLabel || 'Apply my store credit to this order' )
					)
				);
			}
		}

		return createElement( 'div', { className: 'sscp-gateway-content' }, lines );
	}

	/**
	 * Offer the method to any logged-in customer. An insufficient balance is surfaced
	 * as a message and blocked at validation rather than hiding the option, so this no
	 * longer gates on the balance covering the cart. The extra gates are deliberately
	 * strict about their types so a payload without those keys behaves as before.
	 *
	 * @return {boolean} Whether the method may be shown.
	 */
	function canMakePayment() {
		if ( ! settings.loggedIn ) {
			return false;
		}

		// The cart purchases store credit; paying for credit with credit is blocked.
		if ( settings.sellsCredit === true ) {
			return false;
		}

		// Nothing left the gateway could charge to the balance.
		// (unless choosing a payment method for later, e.g. a free-trial subscription).
		if ( typeof settings.payable === 'number' && settings.payable <= 0 && settings.allowZeroTotal !== true ) {
			return false;
		}

		return true;
	}

	window.wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'sscp_store_credit',
		label: label,
		ariaLabel: label,
		content: createElement( Content, null ),
		edit: createElement( Content, null ),
		canMakePayment: canMakePayment,
		supports: {
			features: settings.supports || [ 'products' ],
		},
	} );
} )();
