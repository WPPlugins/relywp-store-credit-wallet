/**
 * RelyWP Store Credit - frontend redemption tool.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.sscpFrontend || {};

	// The amount of account credit currently applied, kept in sync across the
	// main redemption tool and the compact totals widget. Starts null (unknown)
	// and is set whenever credit is applied or removed, so a freshly (re)injected
	// compact widget can be corrected even if its server HTML is stale.
	var appliedAccount = null;

	$( function () {
		bindToggle();
		bindTabs();
		bindAccount();
		bindVoucher();
		bindRemoveVoucher();
		bindClaimCode();
		bindRemove();
		bindCompactWidget();
		bindAccountAmountClamp();
		renderVoucherCards();
		injectBlockTool();
		bindFeeRemoveLink();
		bindToolRefresh();
		bindBlockCartBridge();
		injectCashbackPreview();
		bindGatewayInsufficient();
	} );

	/**
	 * Show the "cashback you'll earn" preview at the bottom of the block Cart/Checkout
	 * order summary. The classic PHP totals hooks do not fire on the block summary, so
	 * the server-rendered preview is injected here and re-fetched when the cart changes
	 * so the figure stays current.
	 */
	function injectCashbackPreview() {
		if ( ! cfg.cashbackContext ) {
			return;
		}

		// Initial placement (retried while the block order summary hydrates).
		if ( cfg.cashbackInject ) {
			var attempts = 0;
			( function place() {
				attempts++;
				if ( ! placeCashbackNode() && attempts < 20 ) {
					setTimeout( place, 400 );
				}
			} )();
		}

		// Keep the amount current as the cart/checkout totals change without a reload.
		var timer = null;
		var schedule = function () {
			if ( timer ) {
				clearTimeout( timer );
			}
			timer = setTimeout( refreshCashbackPreview, 400 );
		};

		$( document.body ).on(
			'updated_cart_totals updated_checkout removed_coupon_in_checkout applied_coupon_in_checkout wc-blocks_cart_updated',
			schedule
		);
	}

	/**
	 * Insert the cashback-preview markup beneath the block order-summary totals.
	 *
	 * @return {boolean} True once handled (placed, already present, or nothing to place).
	 */
	function placeCashbackNode() {
		if ( document.querySelector( '.sscp-cashback-preview--injected' ) ) {
			return true;
		}

		var html = cfg.cashbackInject;
		if ( ! html || typeof html !== 'string' ) {
			return true;
		}

		var temp = document.createElement( 'div' );
		temp.innerHTML = html;
		var node = temp.firstElementChild;
		if ( ! node ) {
			return true;
		}
		node.classList.add( 'sscp-cashback-preview--injected' );

		// Preferred: immediately after the order-total footer row.
		var footer = document.querySelector( '.wc-block-components-totals-footer-item' );
		if ( footer ) {
			var wrap = footer.closest( '.wc-block-components-totals-wrapper' ) || footer;
			wrap.parentNode.insertBefore( node, wrap.nextSibling );
			return true;
		}

		// Fallback: append to the totals / order-summary wrapper.
		var totals = document.querySelector( '.wc-block-components-totals' ) ||
			document.querySelector( '.wc-block-components-order-summary' );
		if ( totals ) {
			totals.appendChild( node );
			return true;
		}

		return false;
	}

	/**
	 * Re-fetch the cashback preview for the current cart and swap it in place.
	 */
	function refreshCashbackPreview() {
		if ( ! cfg.cashbackContext ) {
			return;
		}

		$.post( cfg.ajaxUrl, {
			action: 'sscp_render_cashback_preview',
			nonce: cfg.nonce,
			context: cfg.cashbackContext
		} ).done( function ( res ) {
			if ( ! res || ! res.success || ! res.data || typeof res.data.html !== 'string' ) {
				return;
			}

			cfg.cashbackInject = res.data.html;
			var current = document.querySelector( '.sscp-cashback-preview--injected' );

			// Nothing to show now (e.g. cart no longer qualifies) - remove any existing.
			if ( $.trim( res.data.html ) === '' ) {
				if ( current && current.parentNode ) {
					current.parentNode.removeChild( current );
				}
				return;
			}

			var temp = document.createElement( 'div' );
			temp.innerHTML = res.data.html;
			var node = temp.firstElementChild;
			if ( ! node ) {
				return;
			}
			node.classList.add( 'sscp-cashback-preview--injected' );

			if ( current && current.parentNode ) {
				current.parentNode.replaceChild( node, current );
			} else {
				placeCashbackNode();
			}

			// Ensure the figure matches the live block cart even if the server render lagged.
			updateCashbackAmounts();
		} );
	}

	/**
	 * Inject the redemption tool into the block-based Cart/Checkout.
	 *
	 * The block Cart/Checkout is rendered by React and the classic PHP hooks do not fire
	 * there. Prepending the tool to the block markup server-side breaks React hydration,
	 * so instead we insert the server-rendered HTML after the block has hydrated. Event
	 * handlers are delegated on `document`, so the injected markup is wired up automatically;
	 * only the voucher-card graphics need to be (re)rendered after insertion.
	 */
	function injectBlockTool() {
		var hasTool = cfg.blockInject && typeof cfg.blockInject === 'string';
		var hasCompact = cfg.compactInject && typeof cfg.compactInject === 'string';

		if ( ! hasTool && ! hasCompact ) {
			return;
		}

		var attempts = 0;
		var maxAttempts = 20;

		function placeMainTool() {
			// Already rendered (classic page) or already injected.
			if ( ! hasTool || document.querySelector( '.sscp-redeem-tool' ) ) {
				return;
			}

			var block = document.querySelector( '.wp-block-woocommerce-checkout' ) ||
				document.querySelector( '.wc-block-checkout' ) ||
				document.querySelector( '.wp-block-woocommerce-cart' ) ||
				document.querySelector( '.wc-block-cart' );

			if ( ! block ) {
				return;
			}

			var temp = document.createElement( 'div' );
			temp.innerHTML = cfg.blockInject;
			var tool = temp.firstElementChild;

			if ( ! tool ) {
				return;
			}

			// Place the tool at the top of the page, above the whole Cart/Checkout block
			// (matching the sibling Points & Rewards plugin), not inside a single column.
			block.insertAdjacentElement( 'beforebegin', tool );
			renderVoucherCards();
		}

		function placeCompact() {
			if ( ! hasCompact || document.querySelector( '.sscp-redeem-compact--totals' ) ) {
				return;
			}

			var temp = document.createElement( 'div' );
			temp.innerHTML = cfg.compactInject;
			var widget = temp.firstElementChild;

			if ( ! widget ) {
				return;
			}

			// Seed the tracked applied amount from the server HTML the first time,
			// so later re-injections keep whatever was last applied.
			if ( appliedAccount === null ) {
				var seeded = parseFloat( widget.getAttribute( 'data-applied' ) );
				if ( ! isNaN( seeded ) ) {
					appliedAccount = Math.max( 0, seeded );
				}
			}

			// Preferred: directly after the "Add coupons" row in the order summary.
			var couponRow = document.querySelector( '.wc-block-components-totals-coupon' );
			if ( couponRow && couponRow.parentNode ) {
				couponRow.parentNode.insertBefore( widget, couponRow.nextSibling );
				syncCompactWidgets();
				return;
			}

			// Fallback: after the subtotal row.
			var subtotal = document.querySelector(
				'.wc-block-components-totals-item--subtotal, .wc-block-components-totals-item'
			);
			if ( subtotal && subtotal.parentNode ) {
				subtotal.parentNode.insertBefore( widget, subtotal.nextSibling );
				syncCompactWidgets();
				return;
			}

			// Last resort: append to the totals wrapper.
			var totals = document.querySelector( '.wc-block-components-totals' );
			if ( totals ) {
				totals.appendChild( widget );
				syncCompactWidgets();
			}
		}

		function place() {
			attempts++;

			placeMainTool();
			placeCompact();

			var toolDone = ! hasTool || !! document.querySelector( '.sscp-redeem-tool' );
			var compactDone = ! hasCompact || !! document.querySelector( '.sscp-redeem-compact--totals' );

			if ( ( ! toolDone || ! compactDone ) && attempts < maxAttempts ) {
				setTimeout( place, 400 );
			}
		}

		place();

		if ( typeof window.wp !== 'undefined' && window.wp.hooks &&
			typeof window.wp.hooks.addAction === 'function' ) {
			window.wp.hooks.addAction(
				'experimental__woocommerce_blocks-checkout-render-checkout-form',
				'sscp',
				function () {
					setTimeout( place, 100 );
				}
			);
		}
	}

	/**
	 * Render the gift-card graphics inside the voucher tab cards.
	 */
	function renderVoucherCards() {
		if ( typeof window.sscpBuildVoucherCardSVG !== 'function' ) {
			return;
		}

		var card = cfg.card || {};

		var optsFor = function ( el ) {
			return {
				template: card.template,
				title: card.title,
				showTitle: card.showTitle,
				showStore: card.showStore,
				storeName: card.storeName,
				bgType: card.bgType,
				bgColor: card.bgColor,
				bgColor2: card.bgColor2,
				pattern: card.pattern,
				bgImage: card.bgImage,
				logo: card.logo,
				logoPos: card.logoPos,
				textColor: card.textColor,
				accentColor: card.accentColor,
				amountPos: card.amountPos,
				codePos: card.codePos,
				amountSize: card.amountSize,
				codeSize: card.codeSize,
				amount: el.getAttribute( 'data-amount' ) || '',
				code: el.getAttribute( 'data-code' ) || ''
			};
		};

		document.querySelectorAll( '.sscp-redeem-tool .sscp-voucher-card-canvas' ).forEach( function ( el ) {
			el.innerHTML = window.sscpBuildVoucherCardSVG( optsFor( el ) );
		} );
	}

	/**
	 * Re-fetch and swap the main redemption tool in place. The cart can change without
	 * a page reload - most notably when a credit voucher coupon is removed from the
	 * order summary - which leaves the tool showing stale figures such as the account
	 * field's max (stuck at the smaller total it had while the voucher was applied).
	 * Preserves whether the dropdown was open and re-renders the voucher card graphics.
	 */
	function refreshTool() {
		var $current = $( '.sscp-redeem-tool' );
		if ( ! $current.length ) {
			return;
		}

		// Don't yank the markup out from under an active edit.
		var active = document.activeElement;
		if ( active && $( active ).closest( '.sscp-redeem-tool' ).length ) {
			return;
		}

		$.post( cfg.ajaxUrl, {
			action: 'sscp_render_redemption_tool',
			nonce: cfg.nonce
		} ).done( function ( res ) {
			if ( ! res || ! res.success || ! res.data || typeof res.data.html !== 'string' ) {
				return;
			}

			var $tool = $( '.sscp-redeem-tool' );
			if ( ! $tool.length ) {
				return;
			}

			// Empty markup means the tool should no longer show (no balance/vouchers).
			if ( $.trim( res.data.html ) === '' ) {
				$tool.remove();
				return;
			}

			var wasOpen = $tool.find( '.sscp-redeem-dropdown' ).hasClass( 'active' );
			var $new = $( res.data.html );
			$tool.replaceWith( $new );

			if ( wasOpen ) {
				$new.find( '.sscp-redeem-dropdown' ).addClass( 'active' ).show();
				var $toggle = $new.find( '.sscp-redeem-toggle-btn' );
				$toggle.addClass( 'active' ).attr( 'aria-expanded', 'true' );
				if ( $toggle.data( 'label-close' ) ) {
					$toggle.text( $toggle.data( 'label-close' ) );
				}
			}

			renderVoucherCards();
			// Keep the cashback figure on the freshly rendered tool in sync with the
			// live block cart (overrides it if the server render lagged the cart).
			updateCashbackAmounts();
		} );
	}

	/**
	 * Refresh the tool when the cart total changes without a reload (coupon removed,
	 * quantity changed, block totals updated, checkout totals recalculated), so the
	 * account field's max, the voucher list and the cashback preview reflect the
	 * current cart. Debounced to coalesce rapid updates.
	 */
	function bindToolRefresh() {
		var timer = null;
		var schedule = function () {
			if ( timer ) {
				clearTimeout( timer );
			}
			timer = setTimeout( refreshTool, 350 );
		};

		$( document.body ).on(
			'updated_cart_totals updated_checkout removed_coupon_in_checkout applied_coupon_in_checkout wc-blocks_cart_updated',
			schedule
		);
	}

	/**
	 * Bridge WooCommerce Blocks cart changes to the jQuery events this script listens
	 * on. The block Cart/Checkout is React-driven and never fires the classic
	 * `updated_cart_totals` / `updated_checkout` events, so without this the redemption
	 * tool and cashback preview would never refresh when a shopper changes quantities,
	 * shipping or coupons on a block cart/checkout. We subscribe to the Store API cart
	 * data and re-broadcast `wc-blocks_cart_updated` whenever the figures actually
	 * change, which drives the existing refresh listeners (tool, cashback, fee links).
	 */
	function bindBlockCartBridge() {
		// The block data store may register a moment after this script runs; retry
		// briefly until it's available, then give up (classic pages never have it).
		bindBlockCartBridge.tries = ( bindBlockCartBridge.tries || 0 );
		if ( ! window.wp || ! wp.data || typeof wp.data.subscribe !== 'function' ) {
			if ( ++bindBlockCartBridge.tries < 20 ) {
				setTimeout( bindBlockCartBridge, 300 );
			}
			return;
		}

		// A compact signature of the cart figures the tool/cashback depend on.
		var readKey = function () {
			var sel;
			try {
				sel = wp.data.select( 'wc/store/cart' );
			} catch ( e ) {
				return null;
			}
			if ( ! sel || typeof sel.getCartData !== 'function' ) {
				return null;
			}
			var data = sel.getCartData();
			var totals = data && data.totals ? data.totals : null;
			if ( ! totals ) {
				return null;
			}
			return [
				data.itemsCount,
				totals.total_price,
				totals.total_items,
				totals.total_discount,
				totals.total_shipping
			].join( ':' );
		};

		var lastKey = null;
		wp.data.subscribe( function () {
			var key = readKey();
			if ( key === null ) {
				return;
			}
			// Prime on the first populated read so we don't fire on initial load
			// (the tool is already rendered with correct figures server-side).
			if ( lastKey === null ) {
				lastKey = key;
				return;
			}
			if ( key !== lastKey ) {
				lastKey = key;
				// Update the cashback figure immediately from the store data (no
				// round-trip, so it tracks the cart the instant the totals do)…
				updateCashbackAmounts();
				// …then let the existing listeners re-sync the rest server-side.
				$( document.body ).trigger( 'wc-blocks_cart_updated' );
			}
		} );
	}

	/**
	 * Recompute the cashback "you'll earn" figure from the live block cart totals and
	 * write it into every earn-mode preview on the page - so it tracks the cart the
	 * same way the block totals do, without a server round-trip. Mirrors the PHP
	 * sscp_calculate_cart_cashback(). No-ops on classic pages (no block cart store) and
	 * when the cart no longer qualifies (the server refresh handles hiding/mode change).
	 */
	function updateCashbackAmounts() {
		var earn = cfg.earn;
		if ( ! earn || ! earn.enabled ) {
			return;
		}
		var totals = getBlockCartTotals();
		if ( ! totals ) {
			return;
		}
		var calc = calcCashback( totals, earn );

		// Update whichever message the cart currently warrants: the earned amount, or
		// the "spend X more" nudge. A change of mode (earn <-> nudge) is a different
		// message structure and is handled by the server refresh, so only touch the
		// matching variant here. Never the order-details message (fixed to an order).
		var value, selector;
		if ( calc.qualifies && calc.amount > 0 ) {
			value = calc.amount;
			selector = '.sscp-cashback-preview--earn:not( .sscp-cashback-preview--order-details ) .sscp-cashback-preview-amount';
		} else if ( calc.remaining > 0 ) {
			value = calc.remaining;
			selector = '.sscp-cashback-preview--hint .sscp-cashback-preview-amount';
		} else {
			return;
		}

		var formatted = formatPrice( value );
		Array.prototype.forEach.call(
			document.querySelectorAll( selector ),
			function ( el ) {
				el.textContent = formatted;
			}
		);
	}

	/**
	 * Read the current block cart totals (major currency units) from the Store API data
	 * store, or null when it isn't available (e.g. classic cart/checkout pages).
	 */
	function getBlockCartTotals() {
		var sel;
		try {
			sel = ( window.wp && wp.data && wp.data.select ) ? wp.data.select( 'wc/store/cart' ) : null;
		} catch ( e ) {
			return null;
		}
		if ( ! sel || typeof sel.getCartData !== 'function' ) {
			return null;
		}
		var data = sel.getCartData() || {};
		var t = data.totals;
		if ( ! t ) {
			return null;
		}
		var minor = typeof t.currency_minor_unit === 'number' ? t.currency_minor_unit : 2;
		var div = Math.pow( 10, minor );
		var num = function ( v ) {
			var n = parseFloat( v );
			return isNaN( n ) ? 0 : n / div;
		};

		// Store credit redeemed through the tool is applied as a negative fee under the
		// credit label. Sum its magnitude (incl. any tax) so the cashback estimate can
		// exclude - or include - it to match sscp_get_cart_redeemed_fee_amount(). Track
		// the tax portion separately (WooCommerce splits a negative fee's tax across the
		// items) so it is only counted where tax belongs, mirroring the PHP calc.
		var storeCredit = 0;
		var storeCreditTax = 0;
		if ( Array.isArray( data.fees ) && cfg.feeLabel ) {
			data.fees.forEach( function ( fee ) {
				if ( ! fee || fee.name !== cfg.feeLabel || ! fee.totals ) {
					return;
				}
				var ft = parseFloat( fee.totals.total );
				var fx = parseFloat( fee.totals.total_tax );
				if ( ! isNaN( ft ) ) {
					storeCredit += Math.abs( ft ) / div;
				}
				if ( ! isNaN( fx ) ) {
					storeCredit += Math.abs( fx ) / div;
					storeCreditTax += Math.abs( fx ) / div;
				}
			} );
		}

		// Buying store credit never earns cashback. Sum the line subtotal of any top-up
		// product lines so the estimate can drop them, matching the PHP cart excluded-base
		// filter (sscp_topup_exclude_cart_cashback_base).
		var topup = 0;
		var topupId = ( cfg.earn && cfg.earn.topupProductId ) ? parseInt( cfg.earn.topupProductId, 10 ) : 0;
		if ( topupId && Array.isArray( data.items ) ) {
			data.items.forEach( function ( it ) {
				if ( ! it || parseInt( it.id, 10 ) !== topupId || ! it.totals ) {
					return;
				}
				var ls = parseFloat( it.totals.line_subtotal );
				if ( ! isNaN( ls ) ) {
					topup += Math.abs( ls ) / div;
				}
			} );
		}

		return {
			subtotal: num( t.total_items ),
			total: num( t.total_price ),
			tax: num( t.total_tax ),
			shipping: num( t.total_shipping ),
			storeCredit: storeCredit,
			storeCreditTax: storeCreditTax,
			topup: topup
		};
	}

	/**
	 * Client-side mirror of PHP sscp_calculate_cart_cashback(): estimate the cashback
	 * the current cart will earn from its totals and the configured earning rules.
	 *
	 * @param {Object} totals Cart totals in major units (subtotal/total/tax/shipping).
	 * @param {Object} earn   Earning rules from cfg.earn.
	 * @return {{amount:number, qualifies:boolean, remaining:number}}
	 */
	function calcCashback( totals, earn ) {
		var res = { amount: 0, qualifies: false, remaining: 0 };
		var rate = parseFloat( earn.rate ) || 0;
		if ( rate <= 0 ) {
			return res;
		}

		var storeCredit = totals.storeCredit || 0;
		var storeCreditTax = totals.storeCreditTax || 0;
		// The credit's net (ex-tax) value; its tax portion is handled separately so it
		// is only ever counted where tax is part of the base (mirrors the PHP calc).
		var storeCreditNet = storeCredit - storeCreditTax;

		var base;
		if ( 'subtotal' === earn.basis ) {
			base = totals.subtotal;
			// The subtotal never includes the redemption fee, so remove redeemed credit.
			// The subtotal is tax-exclusive, so remove only the credit's net value.
			if ( earn.excludeStoreCredit ) {
				base -= storeCreditNet;
			}
		} else {
			base = totals.total;
			if ( earn.excludeTax ) {
				base -= totals.tax;
			}
			if ( earn.excludeShipping ) {
				base -= totals.shipping;
			}
			// The total already has the redemption fee removed; add it back when store
			// credit is not being excluded so the estimate is on the full pre-credit value.
			// Restore the net value always, and the tax portion only when tax is part of
			// the base - otherwise the tax stripped above is re-added twice.
			if ( ! earn.excludeStoreCredit ) {
				base += storeCreditNet;
				if ( ! earn.excludeTax ) {
					base += storeCreditTax;
				}
			}
		}

		// Buying store credit itself does not earn cashback while that exclusion is on
		// (mirrors the PHP sscp_cart_cashback_excluded_base filter).
		if ( earn.excludeCreditPurchases ) {
			base -= ( totals.topup || 0 );
		}

		if ( base < 0 ) {
			base = 0;
		}

		// Minimum order gate - compared against the cart total (mirrors PHP).
		var min = parseFloat( earn.minOrder ) || 0;
		if ( min > 0 && totals.total < min ) {
			res.remaining = Math.round( ( min - totals.total ) * 100 ) / 100;
			return res;
		}

		var amount = base * ( rate / 100 );
		var cap = parseFloat( earn.cap ) || 0;
		if ( cap > 0 && amount > cap ) {
			amount = cap;
		}
		amount = Math.round( amount * 100 ) / 100;
		if ( amount <= 0 ) {
			return res;
		}

		res.amount = amount;
		res.qualifies = true;
		return res;
	}

	/**
	 * Classic checkout: disable the Place Order button while the Store Credit method is
	 * selected but the balance cannot cover the order. The gateway's payment fields
	 * render a `.sscp-gateway-insufficient` notice (server-computed, refreshed on every
	 * checkout update) which is the single source of truth here; woocommerce_checkout_process
	 * is the authoritative server-side block. No-ops on pages without a checkout form.
	 */
	function bindGatewayInsufficient() {
		var CLASS = 'sscp-place-order-disabled';

		function isBlocked() {
			var method = $( 'input[name="payment_method"]:checked' ).val();
			return 'sscp_store_credit' === method
				&& $( '.payment_method_sscp_store_credit .sscp-gateway-insufficient' ).length > 0;
		}

		function update() {
			var $btn = $( '#place_order' );
			if ( ! $btn.length ) {
				return;
			}
			if ( isBlocked() ) {
				$btn.prop( 'disabled', true ).addClass( CLASS );
			} else if ( $btn.hasClass( CLASS ) ) {
				// Only re-enable what we disabled, so we never fight WooCommerce's own state.
				$btn.prop( 'disabled', false ).removeClass( CLASS );
			}
		}

		// Re-evaluate when the checkout refreshes (totals/payment fields re-render) and
		// when the customer switches payment method.
		$( document.body ).on( 'updated_checkout', update );
		$( document ).on( 'change', 'input[name="payment_method"]', update );

		// "Apply my available credit" - put their balance toward the order, then move off
		// the store-credit gateway so the discount lands, and refresh the checkout.
		$( document ).on( 'click', '.sscp-gateway-apply-credit', function ( e ) {
			e.preventDefault();
			var $btn = $( this );
			$btn.prop( 'disabled', true );

			$.post( cfg.ajaxUrl, {
				action: 'sscp_gateway_apply_available_credit',
				nonce: cfg.nonce
			} ).done( function ( res ) {
				if ( res && res.success ) {
					// Select the first non-store-credit method so the applied credit
					// discounts the order (the gateway suppresses the discount fee).
					var $other = $( 'input[name="payment_method"]' ).filter( function () {
						return 'sscp_store_credit' !== this.value;
					} ).first();
					if ( $other.length ) {
						$other.prop( 'checked', true ).trigger( 'change' );
					}
					$( document.body ).trigger( 'update_checkout' );
				} else {
					$btn.prop( 'disabled', false );
				}
			} ).fail( function () {
				$btn.prop( 'disabled', false );
			} );
		} );

		update();
	}

	/**
	 * Toggle the redemption dropdown open/closed.
	 */
	function bindToggle() {
		$( document ).on( 'click', '.sscp-redeem-toggle-btn', function ( e ) {
			e.preventDefault();

			var $btn = $( this );
			var $dropdown = $btn.closest( '.sscp-redeem-tool' ).find( '.sscp-redeem-dropdown' );
			var isOpen = $dropdown.hasClass( 'active' );

			if ( isOpen ) {
				$dropdown.removeClass( 'active' ).slideUp( 250 );
				$btn.removeClass( 'active' ).attr( 'aria-expanded', 'false' )
					.text( $btn.data( 'label-open' ) || $btn.text() );
			} else {
				$dropdown.addClass( 'active' ).slideDown( 250 );
				$btn.addClass( 'active' ).attr( 'aria-expanded', 'true' )
					.text( $btn.data( 'label-close' ) || $btn.text() );
			}
		} );
	}

	/**
	 * Switch between redemption tabs.
	 */
	function bindTabs() {
		$( document ).on( 'click', '.sscp-redeem-tab', function ( e ) {
			e.preventDefault();

			var $tab = $( this );
			var tabName = $tab.data( 'tab' );
			var $dropdown = $tab.closest( '.sscp-redeem-dropdown' );

			$dropdown.find( '.sscp-redeem-tab' ).removeClass( 'active' );
			$tab.addClass( 'active' );

			$dropdown.find( '.sscp-redeem-tab-content' ).removeClass( 'active' ).filter( function () {
				return $( this ).data( 'tab' ) === tabName;
			} ).addClass( 'active' );
		} );
	}

	/**
	 * Whether we are on the checkout page.
	 *
	 * @return {boolean} True on checkout.
	 */
	function isCheckout() {
		return $( 'body' ).hasClass( 'woocommerce-checkout' );
	}

	/**
	 * Whether the page uses the block-based Cart or Checkout.
	 *
	 * @return {boolean} True when block cart/checkout markup is present.
	 */
	function isBlockCartCheckout() {
		return !! document.querySelector(
			'.wp-block-woocommerce-cart, .wp-block-woocommerce-checkout, .wc-block-cart, .wc-block-checkout'
		);
	}

	/**
	 * Refresh totals after applying or removing store credit.
	 *
	 * Classic checkout recalculates in place via WooCommerce's own AJAX. On the block
	 * Cart/Checkout the applied credit is a server-side session fee the React app does
	 * not know about, so ask the Store API cart to refetch: that updates the block
	 * totals in place and, through bindBlockCartBridge(), refreshes the redemption tool
	 * and the "you'll earn" message live - no full-page reload. Falls back to a reload
	 * only where the block data layer is unavailable (e.g. the classic cart page).
	 */
	function refreshTotals() {
		if ( isCheckout() && ! isBlockCartCheckout() ) {
			$( document.body ).trigger( 'update_checkout' );
			return;
		}

		if ( isBlockCartCheckout() ) {
			try {
				var cartStore = ( window.wp && wp.data && wp.data.dispatch )
					? wp.data.dispatch( 'wc/store/cart' )
					: null;
				if ( cartStore && typeof cartStore.invalidateResolutionForStore === 'function' ) {
					// Re-fetch the cart from the server. When the fresh totals arrive the
					// cart bridge fires updated-cart events, which re-sync the tool and the
					// cashback preview - the same path a coupon or quantity change uses.
					cartStore.invalidateResolutionForStore();
					return;
				}
			} catch ( e ) {}
		}

		window.location.reload();
	}

	/**
	 * Show feedback in the tool.
	 *
	 * @param {string}  message Text.
	 * @param {boolean} isError Error styling.
	 */
	function feedback( message, isError ) {
		var $f = $( '.sscp-redeem-feedback' );
		$f.text( message ).toggleClass( 'sscp-error', !! isError );
	}

	/**
	 * Apply account credit.
	 */
	function bindAccount() {
		$( document ).on( 'click', '.sscp-apply-account', function () {
			var $btn = $( this );
			var label = $btn.text();
			var amount = $btn.closest( '.sscp-redeem-account' ).find( '.sscp-account-amount' ).val();

			$btn.prop( 'disabled', true ).text( cfg.i18n.applying );

			$.post( cfg.ajaxUrl, {
				action: 'sscp_apply_account_credit',
				nonce: cfg.nonce,
				amount: amount
			} ).done( function ( res ) {
				if ( res && res.success ) {
					// Confirm explicitly: re-applying the amount already on the order is a
					// no-op for the totals, so without this the click looks like it did
					// nothing at all.
					feedback( cfg.i18n.applied || '' );
					syncCompactWidgets( res.data && typeof res.data.amount !== 'undefined' ? parseFloat( res.data.amount ) : undefined );
					refreshTotals();
				} else {
					feedback( ( res && res.data && res.data.message ) || cfg.i18n.error, true );
				}
			} ).fail( function () {
				feedback( cfg.i18n.error, true );
			} ).always( function () {
				// Restore here rather than waiting to be re-rendered. Applying an amount
				// that is already on the order leaves the totals unchanged, so the cart
				// emits no update event and nothing would ever replace this markup -
				// leaving the button stuck on "Applying…" forever.
				$btn.prop( 'disabled', false ).text( label );
			} );
		} );
	}

	/**
	 * Apply a voucher.
	 */
	function bindVoucher() {
		$( document ).on( 'click', '.sscp-apply-voucher', function () {
			var $btn = $( this );
			var voucherId = $btn.data( 'voucher-id' );

			if ( ! voucherId ) {
				feedback( cfg.i18n.error, true );
				return;
			}

			var originalText = $btn.text();
			$btn.prop( 'disabled', true ).text( cfg.i18n.applying );

			$.post( cfg.ajaxUrl, {
				action: 'sscp_apply_voucher',
				nonce: cfg.nonce,
				voucher_id: voucherId
			} ).done( function ( res ) {
				if ( res && res.success ) {
					window.location.reload();
				} else {
					feedback( ( res && res.data && res.data.message ) || cfg.i18n.error, true );
					$btn.prop( 'disabled', false ).text( originalText );
				}
			} ).fail( function () {
				feedback( cfg.i18n.error, true );
				$btn.prop( 'disabled', false ).text( originalText );
			} );
		} );
	}

	/**
	 * Remove an applied voucher coupon from the cart.
	 */
	function bindRemoveVoucher() {
		$( document ).on( 'click', '.sscp-remove-voucher', function () {
			var $btn = $( this );
			var code = $btn.data( 'voucher-code' );

			if ( ! code ) {
				feedback( cfg.i18n.error, true );
				return;
			}

			$btn.prop( 'disabled', true ).text( cfg.i18n.removing );

			$.post( cfg.ajaxUrl, {
				action: 'sscp_remove_voucher',
				nonce: cfg.nonce,
				code: code
			} ).done( function ( res ) {
				if ( res && res.success ) {
					window.location.reload();
				} else {
					feedback( ( res && res.data && res.data.message ) || cfg.i18n.error, true );
					$btn.prop( 'disabled', false ).text( cfg.i18n.remove || 'Remove' );
				}
			} ).fail( function () {
				feedback( cfg.i18n.error, true );
				$btn.prop( 'disabled', false ).text( cfg.i18n.remove || 'Remove' );
			} );
		} );
	}

	/**
	 * Claim a voucher by code.
	 */
	function bindClaimCode() {
		$( document ).on( 'click', '.sscp-claim-code', function () {
			var $btn = $( this );
			var code = $btn.closest( '.sscp-redeem-code' ).find( '.sscp-voucher-code' ).val();

			if ( ! code ) {
				return;
			}

			$btn.prop( 'disabled', true );

			$.post( cfg.ajaxUrl, {
				action: 'sscp_claim_voucher_code',
				nonce: cfg.nonce,
				code: code
			} ).done( function ( res ) {
				if ( res && res.success ) {
					window.location.reload();
				} else {
					feedback( ( res && res.data && res.data.message ) || cfg.i18n.error, true );
					$btn.prop( 'disabled', false );
				}
			} ).fail( function () {
				feedback( cfg.i18n.error, true );
				$btn.prop( 'disabled', false );
			} );
		} );
	}

	/**
	 * Remove all applied credit.
	 */
	function bindRemove() {
		$( document ).on( 'click', '.sscp-remove-redeem', function () {
			var $btn = $( this );
			var label = $btn.text();

			$btn.prop( 'disabled', true ).text( cfg.i18n.removing );

			$.post( cfg.ajaxUrl, {
				action: 'sscp_remove_redemption',
				nonce: cfg.nonce
			} ).always( function () {
				// Removing does change the totals, so a re-render normally replaces this
				// button - but restore it anyway so a failed request cannot strand it.
				$btn.prop( 'disabled', false ).text( label );
				syncCompactWidgets( 0 );
				refreshTotals();
			} );
		} );
	}

	/**
	 * For WooCommerce Blocks (and classic) totals: append a plain "Remove" link
	 * to the store-credit discount fee row so customers can clear the credit
	 * directly from the order summary line item.
	 */
	function attachFeeRemoveLink() {
		var label = cfg.feeLabel ? String( cfg.feeLabel ).trim().toLowerCase() : '';
		if ( ! label ) {
			return;
		}

		var rows = document.querySelectorAll(
			'.wc-block-components-totals-item, [class*="wc-block-components-order-summary-item"], tr.fee'
		);

		Array.prototype.forEach.call( rows, function ( row ) {
			var labelEl = row.querySelector(
				'.wc-block-components-totals-item__label, [class*="totals-item__label"], [class*="order-summary-item__label"], th'
			);
			if ( ! labelEl ) {
				labelEl = row;
			}

			var text = ( labelEl.textContent || '' ).trim().toLowerCase();
			if ( ! text || text.indexOf( label ) === -1 ) {
				return;
			}

			// Already added to this row.
			if ( row.querySelector( '.sscp-fee-remove-link' ) ) {
				return;
			}

			var sep = document.createElement( 'span' );
			sep.className = 'sscp-fee-remove-sep';
			sep.textContent = ' – ';

			var btn = document.createElement( 'button' );
			btn.type = 'button';
			btn.className = 'sscp-fee-remove-link sscp-remove-redeem';
			btn.setAttribute( 'data-action', 'all' );
			btn.textContent = cfg.i18n && cfg.i18n.remove ? cfg.i18n.remove : 'Remove';

			labelEl.appendChild( sep );
			labelEl.appendChild( btn );
		} );
	}

	/**
	 * Annotate the store credit row in the totals with the tax it covered.
	 *
	 * The classic cart gets this from PHP, but the block cart renders its totals from
	 * the Store API where no such filter runs - so without this a customer applying
	 * 120.00 sees a bare "-100.00" and no sign of where the rest went. Appended to the
	 * value, never replacing it, so the column still adds up.
	 */
	function attachFeeTaxNote() {
		var note = cfg.taxNote || {};

		if ( ! note.show ) {
			return;
		}

		var label = cfg.feeLabel ? String( cfg.feeLabel ).trim().toLowerCase() : '';
		if ( ! label ) {
			return;
		}

		// Prefer the amount tracked as the customer changes it; fall back to the tax
		// the server measured on the cart for the first paint.
		var ratio = parseFloat( note.ratio );
		var tax = parseFloat( note.appliedTax );

		if ( appliedAccount !== null && ! isNaN( appliedAccount ) && appliedAccount > 0 &&
			! isNaN( ratio ) && ratio > 0 ) {
			tax = appliedAccount - ( appliedAccount / ( 1 + ratio ) );
		}

		if ( isNaN( tax ) || tax <= 0 ) {
			return;
		}

		var text = ( typeof note.feeText === 'string' ? note.feeText : '+ %s tax' )
			.replace( '%s', formatPrice( tax ) );

		var rows = document.querySelectorAll(
			'.wc-block-components-totals-item, [class*="wc-block-components-order-summary-item"], tr.fee'
		);

		Array.prototype.forEach.call( rows, function ( row ) {
			var labelEl = row.querySelector(
				'.wc-block-components-totals-item__label, [class*="totals-item__label"], [class*="order-summary-item__label"], th'
			) || row;

			var text_ = ( labelEl.textContent || '' ).trim().toLowerCase();
			if ( ! text_ || text_.indexOf( label ) === -1 ) {
				return;
			}

			var valueEl = row.querySelector(
				'.wc-block-components-totals-item__value, [class*="totals-item__value"], td'
			);
			if ( ! valueEl ) {
				return;
			}

			// PHP already rendered it on the classic cart; keep it in step rather than
			// adding a second one.
			//
			// Only ever write when the text actually differs. This runs from a
			// MutationObserver on the block totals, and assigning textContent replaces
			// the text node - a childList mutation - so an unconditional write would
			// retrigger the observer, rewrite, retrigger, and spin forever.
			var existing = valueEl.querySelector( '.sscp-fee-tax-note' );
			if ( existing ) {
				if ( existing.textContent !== text ) {
					existing.textContent = text;
				}
				return;
			}

			var el = document.createElement( 'small' );
			el.className = 'sscp-fee-tax-note';
			el.textContent = text;
			valueEl.appendChild( el );
		} );
	}

	/**
	 * Show the remaining balance next to each applied voucher coupon in the
	 * cart/checkout totals. A voucher coupon may discount less than its balance
	 * when the cart total is lower, so the balance clarifies what is left.
	 */
	function attachVoucherBalances() {
		var balances = cfg.voucherBalances;
		if ( ! balances || typeof balances !== 'object' ) {
			return;
		}

		var codes = [];
		for ( var key in balances ) {
			if ( Object.prototype.hasOwnProperty.call( balances, key ) ) {
				codes.push( key );
			}
		}
		if ( ! codes.length ) {
			return;
		}

		var label = cfg.i18n && cfg.i18n.balance ? cfg.i18n.balance : 'Balance';

		// Block cart/checkout render applied coupons as removable chips.
		var chips = document.querySelectorAll(
			'.wc-block-components-chip, .wc-block-components-totals-discount__coupon-list-item, tr.cart-discount'
		);

		Array.prototype.forEach.call( chips, function ( chip ) {
			if ( chip.querySelector( '.sscp-voucher-balance' ) ) {
				return;
			}

			var textEl = chip.querySelector(
				'.wc-block-components-chip__text, .wc-block-components-totals-item__label, th'
			) || chip;

			var raw = ( textEl.textContent || '' ).toLowerCase();

			for ( var i = 0; i < codes.length; i++ ) {
				var code = codes[ i ];
				if ( raw.indexOf( code ) === -1 ) {
					continue;
				}

				var span = document.createElement( 'span' );
				span.className = 'sscp-voucher-balance';
				span.textContent = ' (' + label + ': ' + formatPrice( balances[ code ] ) + ')';
				textEl.appendChild( span );
				return;
			}
		} );
	}

	/**
	 * Whether a coupon code belongs to the credit voucher system.
	 *
	 * @param {string} code Coupon code.
	 * @return {boolean} True for credit vouchers.
	 */
	function isCreditVoucherCode( code ) {
		code = ( code || '' ).toLowerCase();
		var prefix = cfg.voucherPrefix ? String( cfg.voucherPrefix ).toLowerCase() : 'credit-';
		return code.indexOf( prefix ) === 0 || code.indexOf( 'credit-' ) === 0;
	}

	/**
	 * Relabel the block "Discount" total row to "Credit Voucher" when a credit
	 * voucher coupon is applied. Normal coupons keep the default label.
	 */
	function attachVoucherDiscountLabel() {
		var newLabel = cfg.i18n && cfg.i18n.creditVoucher ? cfg.i18n.creditVoucher : 'Credit Voucher';

		var rows = document.querySelectorAll( '.wc-block-components-totals-discount' );

		Array.prototype.forEach.call( rows, function ( row ) {
			var labelEl = row.querySelector(
				'.wc-block-components-totals-item__label, [class*="totals-item__label"]'
			);
			if ( ! labelEl ) {
				return;
			}

			// Detect an applied credit-voucher chip within this discount row.
			var hasVoucher = false;
			var chips = row.querySelectorAll( '.wc-block-components-chip__text' );
			Array.prototype.forEach.call( chips, function ( chip ) {
				var text = ( chip.getAttribute( 'data-coupon-code' ) || chip.textContent || '' ).trim();
				if ( isCreditVoucherCode( text ) ) {
					hasVoucher = true;
				}
			} );

			// The balance suffix span lives inside the label; preserve it.
			var balanceSpan = labelEl.querySelector( '.sscp-voucher-balance' );

			if ( hasVoucher ) {
				if ( labelEl.firstChild && labelEl.firstChild.nodeType === 3 ) {
					if ( labelEl.firstChild.nodeValue !== newLabel ) {
						labelEl.firstChild.nodeValue = newLabel;
					}
				} else {
					labelEl.insertBefore( document.createTextNode( newLabel ), labelEl.firstChild );
				}
				labelEl.setAttribute( 'data-sscp-relabelled', '1' );
				if ( balanceSpan ) {
					// Keep the balance span at the end of the label.
					labelEl.appendChild( balanceSpan );
				}
			}
		} );
	}

	/**
	 * Keep the fee-row remove link present across block re-renders and totals updates.
	 */
	function bindFeeRemoveLink() {
		// Initial attempts while the block hydrates and the Store API recalculates.
		var attempts = 0;
		var timer = setInterval( function () {
			attachFeeRemoveLink();
			attachFeeTaxNote();
			attachVoucherBalances();
			attachVoucherDiscountLabel();
			attempts++;
			if ( attempts >= 20 ) {
				clearInterval( timer );
			}
		}, 400 );

		// Re-run on classic and block cart/checkout update events.
		$( document.body ).on(
			'updated_checkout updated_cart_totals updated_wc_div wc-blocks_cart_updated wc_fragments_refreshed wc_fragments_loaded',
			function () {
				setTimeout( attachFeeRemoveLink, 200 );
				setTimeout( attachFeeTaxNote, 200 );
				setTimeout( attachVoucherBalances, 200 );
				setTimeout( attachVoucherDiscountLabel, 200 );
			}
		);

		// Observe totals containers that re-render dynamically in the block UI.
		if ( window.MutationObserver ) {
			var observed = false;
			var observeTotals = function () {
				var containers = document.querySelectorAll(
					'.wc-block-components-totals, .wc-block-components-order-summary, .wc-block-components-totals-wrapper'
				);
				if ( ! containers.length ) {
					return;
				}
				Array.prototype.forEach.call( containers, function ( c ) {
					var mo = new MutationObserver( function () {
						attachFeeRemoveLink();
						attachFeeTaxNote();
						attachVoucherBalances();
						attachVoucherDiscountLabel();
					} );
					mo.observe( c, { childList: true, subtree: true, characterData: true } );
				} );
				observed = true;
			};

			observeTotals();
			// If totals weren't in the DOM yet, keep trying briefly.
			if ( ! observed ) {
				var oAttempts = 0;
				var oTimer = setInterval( function () {
					observeTotals();
					oAttempts++;
					if ( observed || oAttempts >= 20 ) {
						clearInterval( oTimer );
					}
				}, 400 );
			}
		}
	}

	/**
	 * Format a numeric amount as a localized price string.
	 *
	 * @param {number} amount Amount.
	 * @return {string} Formatted price.
	 */
	function formatPrice( amount ) {
		var c = cfg.currency || {};
		var symbol = typeof c.symbol === 'string' ? c.symbol : '';
		var decimals = typeof c.decimals === 'number' ? c.decimals : 2;
		var decSep = typeof c.decimalSep === 'string' ? c.decimalSep : '.';
		var thouSep = typeof c.thousandSep === 'string' ? c.thousandSep : ',';
		var format = typeof c.format === 'string' ? c.format : '%1$s%2$s';

		var n = isNaN( amount ) ? 0 : Math.abs( amount );
		var fixed = n.toFixed( decimals );
		var parts = fixed.split( '.' );
		parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, thouSep );
		var number = parts.length > 1 ? parts.join( decSep ) : parts[ 0 ];

		return format.replace( '%1$s', symbol ).replace( '%2$s', number );
	}

	/**
	 * Show how much of the credit being applied goes towards tax.
	 *
	 * On a store showing prices excluding tax, WooCommerce puts the net part of the
	 * credit on its own row and the rest on the tax row - so 120.00 of credit reads
	 * as "-100.00" there. Naming the tax inside the amount means that smaller figure
	 * is expected. Mirrors sscp_get_credit_tax_note() so the live value matches the
	 * server-rendered one.
	 *
	 * @param {jQuery} $scope Container holding the .sscp-credit-tax-note element.
	 * @param {number} amount Credit amount in the active currency.
	 */
	function updateCreditTaxNote( $scope, amount ) {
		var $el = $scope.find( '.sscp-credit-tax-note' );

		if ( ! $el.length ) {
			return;
		}

		var note = cfg.taxNote || {};
		var ratio = parseFloat( note.ratio );

		if ( ! note.show || isNaN( ratio ) || ratio <= 0 || isNaN( amount ) || amount <= 0 ) {
			$el.text( '' ).attr( 'hidden', 'hidden' );
			return;
		}

		var tax = amount - ( amount / ( 1 + ratio ) );
		var text = typeof note.text === 'string' ? note.text : '(incl. %s tax)';

		$el.text( text.replace( '%s', formatPrice( tax ) ) ).removeAttr( 'hidden' );
	}

	/**
	 * Compact store-credit widget inside the cart/checkout totals.
	 */
	function bindCompactWidget() {
		// Toggle the slider panel open/closed.
		$( document ).on( 'click', '.sscp-compact-toggle-btn', function ( e ) {
			e.preventDefault();

			var $btn = $( this );
			var $panel = $btn.closest( '.sscp-redeem-compact' ).find( '.sscp-redeem-panel' );
			var isOpen = $btn.hasClass( 'is-open' );

			if ( isOpen ) {
				$btn.removeClass( 'is-open' ).attr( 'aria-expanded', 'false' );
				$panel.slideUp( 200 );
			} else {
				$btn.addClass( 'is-open' ).attr( 'aria-expanded', 'true' );
				$panel.slideDown( 200 );
			}
		} );

		// Keep the slider and number input in sync and update the value display.
		$( document ).on( 'input change', '.sscp-compact-slider, .sscp-compact-input', function () {
			var $field = $( this );
			var $compact = $field.closest( '.sscp-redeem-compact' );
			var max = parseFloat( $compact.data( 'max' ) );
			var min = parseFloat( $compact.data( 'min' ) ) || 0;
			var value = parseFloat( $field.val() );

			if ( isNaN( value ) ) {
				value = min;
			}
			if ( ! isNaN( max ) && value > max ) {
				value = max;
			}
			if ( value < min ) {
				value = min;
			}

			$compact.find( '.sscp-compact-slider' ).val( value );
			if ( $field.hasClass( 'sscp-compact-slider' ) ) {
				$compact.find( '.sscp-compact-input' ).val( value.toFixed( 2 ) );
			}
			$compact.find( '.sscp-redeem-value' ).text( formatPrice( value ) );
			updateCreditTaxNote( $compact, value );
		} );

		// Apply (or remove when zero) the chosen credit amount.
		$( document ).on( 'click', '.sscp-compact-apply-btn', function () {
			var $btn = $( this );
			var label = $btn.text();
			var $compact = $btn.closest( '.sscp-redeem-compact' );
			var amount = parseFloat( $compact.find( '.sscp-compact-input' ).val() );

			// Same reasoning as bindAccount(): the button restores itself instead of
			// waiting for a re-render that a no-op cart update never triggers.
			var restore = function () {
				$btn.prop( 'disabled', false ).text( label );
			};

			if ( isNaN( amount ) || amount <= 0 ) {
				$btn.prop( 'disabled', true ).text( cfg.i18n.removing );
				$.post( cfg.ajaxUrl, {
					action: 'sscp_remove_redemption',
					nonce: cfg.nonce
				} ).always( function () {
					restore();
					syncCompactWidgets( 0 );
					refreshTotals();
				} );
				return;
			}

			$btn.prop( 'disabled', true ).text( cfg.i18n.applying );
			$.post( cfg.ajaxUrl, {
				action: 'sscp_apply_account_credit',
				nonce: cfg.nonce,
				amount: amount
			} ).done( function ( res ) {
				if ( res && res.success && res.data && typeof res.data.amount !== 'undefined' ) {
					syncCompactWidgets( parseFloat( res.data.amount ) );
				}
			} ).always( function () {
				restore();
				refreshTotals();
			} );
		} );
	}

	/**
	 * Update every compact totals widget to reflect the currently applied
	 * account credit. Reads the tracked amount when one is given, falling back to
	 * the widget's own data-applied attribute. Keeps the slider, number input and
	 * "Credit applied" display in sync, which matters when the widget is injected
	 * (or re-injected by the block) with server HTML that predates an apply/remove.
	 *
	 * @param {number} [amount] Newly applied account amount. Omit to refresh only.
	 */
	function syncCompactWidgets( amount ) {
		if ( typeof amount === 'number' && ! isNaN( amount ) ) {
			appliedAccount = Math.max( 0, amount );
		}

		if ( appliedAccount === null ) {
			return;
		}

		$( '.sscp-redeem-compact--totals' ).each( function () {
			var $compact = $( this );
			var max = parseFloat( $compact.data( 'max' ) );
			var value = appliedAccount;

			if ( ! isNaN( max ) && value > max ) {
				value = max;
			}

			$compact.attr( 'data-applied', value );
			$compact.find( '.sscp-compact-slider' ).val( value );
			$compact.find( '.sscp-compact-input' ).val( value > 0 ? value.toFixed( 2 ) : 0 );
			$compact.find( '.sscp-redeem-value' ).text( formatPrice( value ) );
			updateCreditTaxNote( $compact, value );
		} );
	}

	/**
	 * Clamp the account credit amount to the allowed maximum so a larger value
	 * can never be typed (or pasted) into the redemption tool input, keep the
	 * slider and number input in sync, and update the "Credit applied" preview.
	 */
	function bindAccountAmountClamp() {
		$( document ).on( 'input change', '.sscp-account-amount, .sscp-account-slider', function () {
			var $field = $( this );
			var $section = $field.closest( '.sscp-redeem-account' );
			var $input = $section.find( '.sscp-account-amount' );
			var max = parseFloat( $input.attr( 'max' ) );
			var value = parseFloat( $field.val() );

			if ( ! isNaN( max ) && ! isNaN( value ) && value > max ) {
				value = max;
				$input.val( max.toFixed( 2 ) );
			}
			if ( isNaN( value ) || value < 0 ) {
				value = 0;
			}

			// Only overwrite the number input from the slider; while typing in the
			// input itself, rewriting the value would fight the user's caret.
			if ( $field.hasClass( 'sscp-account-slider' ) ) {
				$input.val( value.toFixed( 2 ) );
			}
			$section.find( '.sscp-account-slider' ).val( value );
			$section.find( '.sscp-redeem-value' ).text( formatPrice( value ) );
			updateCreditTaxNote( $section, value );
		} );
	}

} )( jQuery );
