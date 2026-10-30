<?php
/**
 * Frontend: the Credit Redemption Tool, compact widget, fee application,
 * and order capture / refund of redeemed store credit.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* -------------------------------------------------------------------------
 * Assets
 * ---------------------------------------------------------------------- */

/**
 * Enqueue frontend styles and scripts on cart/checkout.
 */
function sscp_enqueue_frontend_assets() {
	if ( ! function_exists( 'is_cart' ) ) {
		return;
	}

	$is_cart_checkout = is_cart() || is_checkout();
	$is_account       = function_exists( 'is_account_page' ) && is_account_page();

	// Also load styles on any page that renders the credit top-up form.
	$has_topup = false;
	if ( ! $is_cart_checkout && ! $is_account && sscp_topup_enabled() ) {
		$post      = get_post();
		$has_topup = $post instanceof WP_Post && has_shortcode( $post->post_content, 'sscp_credit_topup' );
	}

	if ( ! $is_cart_checkout && ! $is_account && ! $has_topup ) {
		return;
	}

	if ( ! sscp_is_enabled() ) {
		return;
	}

	wp_enqueue_style( 'sscp-store-credit', SSCP_PLUGIN_URL . 'assets/css/store-credit.css', array(), SSCP_VERSION );

	// The redemption tool header uses a Dashicon, which is not reliably loaded on the
	// frontend (only when the admin bar is showing). Enqueue it explicitly on cart/checkout.
	if ( $is_cart_checkout ) {
		wp_enqueue_style( 'dashicons' );
	}

	// Inline accent colors from settings (used by both the redemption tool and the account page).
	// sanitize_hex_color() rather than esc_attr(): these land in a CSS declaration, not
	// an HTML attribute, and esc_attr() leaves `;` and `}` intact - so anything that is
	// not a plain hex colour is dropped rather than escaped.
	$primary   = sanitize_hex_color( (string) sscp_get_option( 'redeem_tool_primary' ) );
	$secondary = sanitize_hex_color( (string) sscp_get_option( 'redeem_tool_secondary' ) );
	$css       = '';
	if ( $primary && $secondary ) {
		$css = sprintf( ':root{--sscp-primary:%s;--sscp-secondary:%s;}', $primary, $secondary );
	}

	// The My Account store credit area has its own, separately configurable accent colors.
	$acc_primary   = sanitize_hex_color( (string) sscp_get_option( 'account_primary_color' ) );
	$acc_secondary = sanitize_hex_color( (string) sscp_get_option( 'account_secondary_color' ) );
	if ( $acc_primary && $acc_secondary ) {
		$css .= sprintf(
			'.sscp-account-dashboard{--sscp-primary:%s;--sscp-secondary:%s;}',
			$acc_primary,
			$acc_secondary
		);
	}

	if ( '' !== $css ) {
		wp_add_inline_style( 'sscp-store-credit', $css );
	}

	// The account page uses a small script for tab switching and voucher claiming.
	if ( $is_account ) {
		wp_enqueue_script( 'sscp-voucher-card', SSCP_PLUGIN_URL . 'assets/js/voucher-card.js', array(), SSCP_VERSION, true );
		wp_enqueue_script( 'sscp-account', SSCP_PLUGIN_URL . 'assets/js/account.js', array( 'sscp-voucher-card' ), SSCP_VERSION, true );

		/* translators: %s: voucher balance amount. */
		$convert_confirm = __( 'Convert this voucher (%s) into account credit? This cannot be undone.', 'relywp-store-credit-wallet' );

		wp_localize_script( 'sscp-account', 'sscpAccount', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'sscp_redeem_nonce' ),
			'cartUrl' => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '',
			'card'    => sscp_get_voucher_card_settings(),
			'i18n'    => array(
				'claiming'       => __( 'Adding…', 'relywp-store-credit-wallet' ),
				'claimed'        => __( 'Voucher added to your account.', 'relywp-store-credit-wallet' ),
				'error'          => __( 'Something went wrong. Please try again.', 'relywp-store-credit-wallet' ),
				'applying'       => __( 'Applying…', 'relywp-store-credit-wallet' ),
				'applied'        => __( 'Voucher applied. Redirecting to your cart…', 'relywp-store-credit-wallet' ),
				'converting'     => __( 'Converting…', 'relywp-store-credit-wallet' ),
				'converted'      => __( 'Voucher converted to account credit.', 'relywp-store-credit-wallet' ),
				'convertConfirm' => $convert_confirm,
				'voucherCreating'      => __( 'Creating voucher…', 'relywp-store-credit-wallet' ),
				'voucherCreated'       => __( 'Voucher created from your balance.', 'relywp-store-credit-wallet' ),
				'voucherAmountInvalid' => __( 'Please enter a valid amount.', 'relywp-store-credit-wallet' ),
			),
		) );
	}

	// The redemption tool script is only needed on cart/checkout.
	if ( ! $is_cart_checkout ) {
		return;
	}

	// The voucher tab renders gift-card graphics, which need the shared card builder.
	wp_enqueue_script( 'sscp-voucher-card', SSCP_PLUGIN_URL . 'assets/js/voucher-card.js', array(), SSCP_VERSION, true );

	wp_enqueue_script( 'sscp-frontend', SSCP_PLUGIN_URL . 'assets/js/frontend.js', array( 'jquery', 'sscp-voucher-card' ), SSCP_VERSION, true );

	// On the block-based Cart/Checkout the classic hooks do not fire, and prepending the
	// tool to the block markup server-side breaks React hydration. Instead we pass the
	// rendered tool HTML to the frontend script, which injects it after the block hydrates.
	$block_inject   = '';
	$compact_inject = '';
	$post           = function_exists( 'get_post' ) ? get_post() : null;
	$block_checkout = is_checkout() && $post && function_exists( 'has_block' )
		&& has_block( 'woocommerce/checkout', $post ) && sscp_option_enabled( 'show_redeem_on_checkout' );
	$block_cart     = is_cart() && $post && function_exists( 'has_block' )
		&& has_block( 'woocommerce/cart', $post ) && sscp_option_enabled( 'show_redeem_on_cart' );

	if ( $block_checkout || $block_cart ) {
		if ( sscp_should_show_redemption_tool() ) {
			ob_start();
			sscp_render_redemption_tool();
			$block_inject = ob_get_clean();
		}

		// The compact totals widget also relies on classic hooks that do not fire on blocks.
		$compact_inject = sscp_get_compact_widget_inner_html();
	}

	// PRO cashback preview for the block Cart/Checkout. The classic totals hooks do
	// not fire on the block order summary, so the rendered preview is handed to the
	// frontend script, which injects it beneath the totals and keeps it fresh. This
	// is independent of the redemption-tool display options above.
	$cashback_inject  = '';
	$cashback_context = '';
	if ( function_exists( 'sscp_cart_cashback_preview_enabled' ) && sscp_cart_cashback_preview_enabled()
		&& is_user_logged_in() && $post && function_exists( 'has_block' ) ) {
		if ( is_cart() && has_block( 'woocommerce/cart', $post ) && sscp_option_enabled( 'earn_preview_in_cart' ) ) {
			$cashback_context = 'cart';
		} elseif ( is_checkout() && has_block( 'woocommerce/checkout', $post ) && sscp_option_enabled( 'earn_preview_in_checkout' ) ) {
			$cashback_context = 'checkout';
		}
		if ( '' !== $cashback_context ) {
			$cashback_inject = sscp_get_cashback_preview_html( $cashback_context );
		}
	}

	wp_localize_script( 'sscp-frontend', 'sscpFrontend', array(
		'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
		'blockInject'     => $block_inject,
		'compactInject'   => $compact_inject,
		'cashbackInject'  => $cashback_inject,
		'cashbackContext' => $cashback_context,
		'nonce'         => wp_create_nonce( 'sscp_redeem_nonce' ),
		'feeLabel'      => sscp_get_credit_fee_label(),
		// Lets the slider recompute the note live as it moves, matching the
		// server-rendered one (see sscp_get_credit_tax_note()).
		'taxNote'       => array(
			'show'  => sscp_credit_tax_note_visible() ? 1 : 0,
			'ratio' => (float) sscp_get_credit_fee_tax_ratio(),
			/* translators: %s: the part of the credit that goes towards tax. */
			'text'  => __( '(incl. %s tax)', 'relywp-store-credit-wallet' ),
			// The block cart renders its totals from the Store API, so the PHP filter
			// that annotates the classic fee row never runs there. These let the script
			// add the same note: the exact tax already on the cart for the first paint,
			// and the format/ratio to recompute it as the customer changes the amount.
			/* translators: %s: the amount of tax the store credit covered. */
			'feeText'    => __( '+ %s tax', 'relywp-store-credit-wallet' ),
			'appliedTax' => (float) sscp_get_applied_credit_fee_tax(),
		),
		'voucherBalances' => sscp_get_user_voucher_balance_map(),
		'voucherPrefix' => strtolower( sscp_get_voucher_code_prefix() ),
		'card'          => sscp_get_voucher_card_settings(),
		'currency'      => array(
			'symbol'      => function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol() ) : '',
			'decimals'    => function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2,
			'decimalSep'  => function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : '.',
			'thousandSep' => function_exists( 'wc_get_price_thousand_separator' ) ? wc_get_price_thousand_separator() : ',',
			// Decode entities (the format embeds a literal &nbsp; between symbol and
			// amount) so the JS, which writes the price via textContent, does not show
			// the raw entity. Mirrors the symbol decode above.
			'format'      => function_exists( 'get_woocommerce_price_format' ) ? html_entity_decode( get_woocommerce_price_format() ) : '%1$s%2$s',
		),
		// Cashback earning rules, so the "you'll earn X back" figure can be recomputed
		// live from the block cart totals (mirrors sscp_calculate_cart_cashback()).
		'earn'          => ( function_exists( 'sscp_cart_cashback_preview_enabled' ) && sscp_cart_cashback_preview_enabled() ) ? array(
			'enabled'         => true,
			'rate'            => (float) sscp_get_option( 'earn_purchase_rate' ),
			'basis'           => (string) sscp_get_option( 'earn_purchase_basis' ),
			'excludeTax'      => sscp_option_enabled( 'earn_exclude_tax' ),
			'excludeShipping' => sscp_option_enabled( 'earn_exclude_shipping' ),
			'excludeStoreCredit' => sscp_option_enabled( 'earn_exclude_store_credit' ),
			'excludeCreditPurchases' => sscp_option_enabled( 'earn_exclude_credit_purchases' ),
			// Both limits are stored in the base currency but are compared
			// client-side against block-cart totals in the active one, so convert
			// them here (mirrors sscp_calculate_cart_cashback()).
			'cap'             => (float) sscp_mc_convert( (float) sscp_get_option( 'earn_purchase_cap' ) ),
			'minOrder'        => (float) sscp_mc_convert( (float) sscp_get_option( 'earn_min_order_total' ) ),
			// Buying store credit never earns cashback (see the cart excluded-base
			// filters). The top-up product is a single known id, so the live block
			// estimate can subtract its line total; other credit products (gift cards,
			// gifting) are corrected by the server refresh that follows a cart change.
			'topupProductId'  => (int) get_option( 'sscp_topup_product_id' ),
		) : array( 'enabled' => false ),
		'i18n'          => array(
			'applying' => __( 'Applying…', 'relywp-store-credit-wallet' ),
			'applied'  => __( 'Store credit applied.', 'relywp-store-credit-wallet' ),
			'removing' => __( 'Removing…', 'relywp-store-credit-wallet' ),
			'error'    => __( 'Something went wrong. Please try again.', 'relywp-store-credit-wallet' ),
			'remove'   => sscp_get_option( 'redeem_remove_text' ) ? sscp_get_option( 'redeem_remove_text' ) : __( 'Remove', 'relywp-store-credit-wallet' ),
			'balance'  => __( 'Balance', 'relywp-store-credit-wallet' ),
			'creditVoucher' => __( 'Credit Voucher', 'relywp-store-credit-wallet' ),
		),
	) );
}
add_action( 'wp_enqueue_scripts', 'sscp_enqueue_frontend_assets' );

/* -------------------------------------------------------------------------
 * Helpers
 * ---------------------------------------------------------------------- */

/**
 * Get the current redemption selection from the session.
 *
 * @return array
 */
function sscp_get_redemption_session() {
	if ( ! function_exists( 'WC' ) || ! WC()->session ) {
		return array();
	}

	$data = WC()->session->get( 'sscp_credit_redemption' );
	return is_array( $data ) ? $data : array();
}

/**
 * Persist the redemption selection to the session.
 *
 * @param array $data Selection.
 */
function sscp_set_redemption_session( $data ) {
	if ( function_exists( 'WC' ) && WC()->session ) {
		WC()->session->set( 'sscp_credit_redemption', $data );
	}
}

/**
 * Clear the redemption selection.
 */
function sscp_clear_redemption_session() {
	if ( function_exists( 'WC' ) && WC()->session ) {
		WC()->session->set( 'sscp_credit_redemption', null );
	}
}

/**
 * Total credit currently selected for redemption.
 *
 * Only the account balance contributes here. Vouchers are applied as native
 * WooCommerce coupons and are handled by WooCommerce's own discount totals.
 *
 * @return float
 */
function sscp_get_selected_redemption_total() {
	$data = sscp_get_redemption_session();
	return isset( $data['account'] ) ? round( (float) $data['account'], 4 ) : 0.0;
}

/**
 * The value of the current cart that is itself a purchase of store credit.
 *
 * Top-ups, store credit / gift-card products and gift purchases all hand back
 * credit once the order is paid, so paying for them *with* credit is at best a
 * no-op and, whenever the purchase is discounted (a PRO bulk-discount tier, a
 * discounted fixed voucher amount, an intentionally under-priced gift card),
 * mints credit out of nothing: spend 90, receive 100, repeat. That value is
 * therefore held back from everything credit can be applied to - the redemption
 * tool's ceiling here, and the store credit gateway (see gateway.php).
 *
 * Each credit-selling module contributes its own lines through the filter, in
 * tax-inclusive terms so the figure is comparable with the redeemable base.
 *
 * @param WC_Cart|null $cart Cart object. Defaults to the current cart.
 * @return float Amount of the cart that may not be paid for with store credit (>= 0).
 */
function sscp_get_cart_credit_purchase_total( $cart = null ) {
	if ( ! $cart && function_exists( 'WC' ) ) {
		$cart = WC()->cart;
	}
	if ( ! $cart || ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
		return 0.0;
	}

	/**
	 * Filter the cart value that store credit may not be spent on.
	 *
	 * @param float   $total Running total (active currency, including tax).
	 * @param WC_Cart $cart  Cart.
	 */
	$total = (float) apply_filters( 'sscp_cart_credit_purchase_total', 0.0, $cart );

	return max( 0.0, round( $total, 4 ) );
}

/**
 * Whether the current cart contains a purchase of store credit.
 *
 * @param WC_Cart|null $cart Cart object. Defaults to the current cart.
 * @return bool
 */
function sscp_cart_has_credit_purchase( $cart = null ) {
	return sscp_get_cart_credit_purchase_total( $cart ) > 0;
}

/**
 * The message shown when store credit cannot be used because the order is itself
 * buying store credit.
 *
 * Shared by the redemption tool, the voucher coupon validation and the store credit
 * gateway so a customer meets the same wording whichever way they try.
 *
 * @return string
 */
function sscp_credit_purchase_message() {
	return __( 'Store credit cannot be used to pay for store credit. Please choose another payment method.', 'relywp-store-credit-wallet' );
}

/**
 * The tax-inclusive value of a cart line, falling back to the product price
 * before the cart totals have been calculated.
 *
 * Shared by the credit-purchase contributors so each module measures its lines
 * the same way.
 *
 * @param array $cart_item Cart item.
 * @param float $fallback  Per-unit price to use when no line total exists yet.
 * @return float
 */
function sscp_cart_line_gross_total( $cart_item, $fallback = 0.0 ) {
	$qty = isset( $cart_item['quantity'] ) ? max( 1, (int) $cart_item['quantity'] ) : 1;

	if ( isset( $cart_item['line_total'] ) ) {
		return max( 0.0, (float) $cart_item['line_total'] + (float) ( isset( $cart_item['line_tax'] ) ? $cart_item['line_tax'] : 0 ) );
	}

	if ( $fallback <= 0 && isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) && method_exists( $cart_item['data'], 'get_price' ) ) {
		$fallback = (float) $cart_item['data']->get_price();
	}

	return max( 0.0, (float) $fallback * $qty );
}

/**
 * Maximum redeemable amount for the current cart, respecting the percentage cap.
 *
 * @param WC_Cart $cart Cart object.
 * @return float
 */
function sscp_get_cart_redeemable_max( $cart = null ) {
	if ( ! $cart && function_exists( 'WC' ) ) {
		$cart = WC()->cart;
	}
	if ( ! $cart ) {
		return 0.0;
	}

	// Store credit reduces the order total one-for-one: it is applied as a negative
	// fee that sscp_apply_credit_fee() grosses down by the cart's blended tax ratio,
	// so WooCommerce's tax split brings the reduction back up to exactly the credit
	// applied. The ceiling is therefore the cart's tax-INCLUSIVE payable value,
	// regardless of the store's price-display setting - what the customer can clear
	// with credit is what they would otherwise have to pay.
	$base = (float) $cart->get_cart_contents_total() // After coupon discounts, ex tax.
		+ (float) $cart->get_shipping_total();        // Ex tax.

	if ( function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() ) {
		// Tax on the discounted line totals plus shipping tax - the tax the negative
		// fee's proportional split can actually reach. Other (positive) fees are
		// deliberately left out: they widen WooCommerce's own clamp, so omitting them
		// only ever makes this ceiling more conservative.
		$base += max( 0, (float) $cart->get_cart_contents_tax() )
			+ max( 0, (float) $cart->get_shipping_tax() );
	}

	// Buying store credit can never be paid for with store credit - that would let a
	// discounted top-up or gift card mint more credit than it consumed.
	$base -= sscp_get_cart_credit_purchase_total( $cart );

	$base = max( 0, $base );

	$percent = (float) sscp_get_option( 'max_redemption_percent' );
	$percent = $percent > 0 ? min( 100, $percent ) : 100;

	$max = round( $base * ( $percent / 100 ), 2 );

	/**
	 * Filter the maximum redeemable amount for the current cart.
	 *
	 * Used by PRO conditional spending rules to further restrict (or block) how
	 * much store credit can be applied based on the cart's contents.
	 *
	 * @param float        $max  Redeemable maximum.
	 * @param WC_Cart|null $cart Cart object.
	 */
	$max = (float) apply_filters( 'sscp_cart_redeemable_max', $max, $cart );

	return round( max( 0, $max ), 2 );
}

/**
 * Whether account credit and voucher credit may be spent on the same order.
 *
 * Only meaningful when both credit types are enabled; otherwise there is nothing
 * to combine and the restriction is treated as satisfied.
 *
 * @return bool
 */
function sscp_can_combine_credit_types() {
	if ( ! sscp_account_credit_enabled() || ! sscp_voucher_credit_enabled() ) {
		return true;
	}

	return sscp_option_enabled( 'voucher_combine_account' );
}

/**
 * Whether a credit voucher coupon is currently applied to the cart.
 *
 * @param WC_Cart|null $cart Cart object. Defaults to the current cart.
 * @return bool
 */
function sscp_cart_has_voucher_coupon( $cart = null ) {
	if ( ! $cart && function_exists( 'WC' ) ) {
		$cart = WC()->cart;
	}
	if ( ! $cart ) {
		return false;
	}

	foreach ( $cart->get_applied_coupons() as $code ) {
		if ( sscp_is_credit_coupon_code( $code ) && sscp_get_voucher( $code ) ) {
			return true;
		}
	}

	return false;
}

/**
 * The message shown when the store does not allow account credit and vouchers on
 * the same order. Shared by both directions of the check so the wording matches.
 *
 * @return string
 */
function sscp_combine_credit_types_message() {
	return __( 'Account credit and credit vouchers cannot be used on the same order. Please remove one before applying the other.', 'relywp-store-credit-wallet' );
}

/**
 * Whether the redemption tool should be shown to the current visitor.
 *
 * @return bool
 */
function sscp_should_show_redemption_tool() {
	if ( ! sscp_is_enabled() || ! is_user_logged_in() ) {
		return false;
	}

	$user_id = get_current_user_id();

	$has_account = sscp_account_credit_enabled() && sscp_get_balance( $user_id ) > 0;
	$has_voucher = sscp_voucher_credit_enabled() && (
		sscp_get_total_voucher_credit( $user_id ) > 0
		|| sscp_option_enabled( 'allow_voucher_code_entry' )
	);

	return $has_account || $has_voucher;
}

/* -------------------------------------------------------------------------
 * Redemption tool rendering
 * ---------------------------------------------------------------------- */

/**
 * Render the full Credit Redemption Tool.
 */
function sscp_render_redemption_tool() {
	if ( ! sscp_should_show_redemption_tool() ) {
		return;
	}

	$user_id      = get_current_user_id();
	$account_bal  = sscp_account_credit_enabled() ? sscp_get_balance( $user_id ) : 0.0;
	$vouchers     = sscp_voucher_credit_enabled() ? sscp_get_redeemable_vouchers( $user_id ) : array();
	$allow_code   = sscp_voucher_credit_enabled() && sscp_option_enabled( 'allow_voucher_code_entry' );
	$applied      = sscp_get_selected_redemption_total();
	$style        = sscp_get_option( 'redeem_tool_style' );
	$theme        = sscp_get_option( 'redeem_tool_theme' );

	$max          = sscp_get_cart_redeemable_max();
	// The cart is priced in the active currency; show the balance-capped maximum
	// in that same currency so the entered amount matches the discount applied.
	$account_max  = min( sscp_mc_convert( $account_bal ), $max );

	// The negative fee is capped to the cart's redeemable maximum, so cap the
	// "X of store credit applied" figure the same way. Otherwise a selection stored
	// when the cart was larger (or before this cap existed) would overstate what is
	// actually discounted. $applied is in the base currency; $max is active.
	$applied      = min( $applied, sscp_mc_convert_to_base( $max ) );

	$total_available = $account_bal;
	if ( sscp_voucher_credit_enabled() ) {
		$total_available += (float) sscp_get_total_voucher_credit( $user_id );
	}

	// Only offer the controls when there is actually headroom to apply credit against.
	// A cart that is buying store credit drives the maximum to zero, and a slider
	// pinned at 0.00 with an Apply button that can only fail is worse than nothing.
	$blocked      = sscp_cart_has_credit_purchase();
	// Once credit is on the order the account controls should read as a state, not as
	// an invitation to apply it again: the amount fields carry what was applied
	// rather than the maximum, and the action becomes update/remove.
	$credit_applied = $applied > 0;
	$applied_active = $credit_applied ? min( sscp_mc_convert( $applied ), $account_max ) : 0.0;
	$field_value    = $credit_applied ? $applied_active : $account_max;

	$remove_text = sscp_get_option( 'redeem_remove_text' );
	$remove_text = '' !== (string) $remove_text ? $remove_text : __( 'Remove', 'relywp-store-credit-wallet' );

	$show_account = sscp_account_credit_enabled() && $account_bal > 0 && $account_max > 0;
	$show_voucher = ! empty( $vouchers ) && ! $blocked;

	// Build the list of available redemption tabs. Account credit and vouchers
	// share a single combined tab (rendered as two columns on larger screens).
	$tabs = array();
	if ( $show_account && $show_voucher ) {
		$tabs['credit'] = __( 'Credit & Vouchers', 'relywp-store-credit-wallet' );
	} elseif ( $show_account ) {
		$tabs['credit'] = __( 'Account Credit', 'relywp-store-credit-wallet' );
	} elseif ( $show_voucher ) {
		$tabs['credit'] = __( 'Your gift Vouchers', 'relywp-store-credit-wallet' );
	}
	if ( $allow_code ) {
		$tabs['code'] = __( 'Enter Code', 'relywp-store-credit-wallet' );
	}

	$active_tab    = $tabs ? (string) array_key_first( $tabs ) : '';
	$show_tabs     = count( $tabs ) > 1;
	$toggle_label  = sscp_get_option( 'redeem_toggle_text' );
	if ( '' === (string) $toggle_label ) {
		$toggle_label = __( 'Apply Credit', 'relywp-store-credit-wallet' );
	}
	?>
	<div class="sscp-redeem-tool sscp-theme-<?php echo esc_attr( $theme ); ?> sscp-style-<?php echo esc_attr( $style ); ?>" id="sscp-redeem-tool" data-max="<?php echo esc_attr( $max ); ?>">
		<div class="sscp-redeem-header">
			<div class="sscp-redeem-title-section">
				<h3 class="sscp-redeem-title">
					<?php if ( sscp_option_enabled( 'redeem_tool_icon' ) ) : ?>
						<span class="sscp-redeem-icon dashicons dashicons-money-alt" aria-hidden="true"></span>
					<?php endif; ?>
					<span><?php echo esc_html( sscp_get_option( 'redeem_tool_title' ) ); ?></span>
				</h3>
				<?php $desc = sscp_get_option( 'redeem_tool_description' ); ?>
				<?php if ( $desc ) : ?><p class="sscp-redeem-desc"><?php echo esc_html( $desc ); ?></p><?php endif; ?>
					<?php
					/**
					 * Fires inside the redemption tool header, directly beneath the
					 * title/description.
					 *
					 * PRO cashback uses this to show the "you'll earn X back" preview
					 * grouped with the intro text, without this core template needing
					 * to know about the earning feature.
					 */
					do_action( 'sscp_redemption_tool_after_header' );
					?>
			</div>
			<div class="sscp-redeem-summary">
				<div class="sscp-redeem-balance-pill">
					<span class="sscp-redeem-pill-amount"><?php echo wp_kses_post( sscp_format_credit( $total_available ) ); ?></span>
					<span class="sscp-redeem-pill-label"><?php esc_html_e( 'available', 'relywp-store-credit-wallet' ); ?></span>
				</div>
				<?php if ( ! empty( $tabs ) ) : ?>
					<button type="button" class="sscp-redeem-toggle-btn" aria-expanded="false" data-label-open="<?php echo esc_attr( $toggle_label ); ?>" data-label-close="<?php esc_attr_e( 'Close', 'relywp-store-credit-wallet' ); ?>"><?php echo esc_html( $toggle_label ); ?></button>
				<?php endif; ?>
			</div>
		</div>

		<?php if ( $applied > 0 ) : ?>
			<div class="sscp-redeem-applied">
				<span class="sscp-applied-amount">
					<?php
					printf(
						/* translators: %s: applied amount */
						esc_html__( '%s of store credit applied', 'relywp-store-credit-wallet' ),
						wp_kses_post( sscp_format_credit( $applied ) )
					);
					?>
					<?php
					// $applied is in the base currency; the split describes the cart, so
					// convert to the active currency first.
					$sscp_applied_tax_note = sscp_get_credit_tax_note( sscp_mc_convert( $applied ) );
					?>
					<?php if ( '' !== $sscp_applied_tax_note ) : ?>
						<span class="sscp-credit-tax-note"><?php echo esc_html( $sscp_applied_tax_note ); ?></span>
					<?php endif; ?>
				</span>
				<button type="button" class="sscp-remove-redeem button" data-action="all"><?php echo esc_html( $remove_text ); ?></button>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $tabs ) ) : ?>
		<div class="sscp-redeem-dropdown">
			<?php if ( $show_tabs ) : ?>
				<div class="sscp-redeem-tabs" role="tablist">
					<?php foreach ( $tabs as $tab_key => $tab_label ) : ?>
						<button type="button" class="sscp-redeem-tab<?php echo esc_attr( $tab_key === $active_tab ? ' active' : '' ); ?>" data-tab="<?php echo esc_attr( $tab_key ); ?>"><?php echo esc_html( $tab_label ); ?></button>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<div class="sscp-redeem-body">

				<?php if ( $show_account || $show_voucher ) : ?>
					<div class="sscp-redeem-tab-content sscp-redeem-credit<?php echo esc_attr( 'credit' === $active_tab ? ' active' : '' ); ?>" data-tab="credit">
						<div class="sscp-redeem-columns<?php echo esc_attr( ( $show_account && $show_voucher ) ? '' : ' sscp-redeem-columns-single' ); ?>">
							<?php if ( $show_account ) : ?>
								<div class="sscp-redeem-col sscp-redeem-account<?php echo esc_attr( $credit_applied ? ' is-applied' : '' ); ?>">
									<div class="sscp-redeem-section-head">
										<span class="sscp-redeem-label"><?php esc_html_e( 'Account credit:', 'relywp-store-credit-wallet' ); ?></span>
										<span class="sscp-redeem-balance-circle"><?php echo wp_kses_post( sscp_format_credit( $account_bal ) ); ?></span>
									</div>
									<?php $partial_on = sscp_option_enabled( 'allow_partial_redemption' ); ?>
									<?php if ( $partial_on ) : ?>
										<div class="sscp-redeem-amount-row">
											<input type="range" class="sscp-account-slider" min="0" step="0.01" max="<?php echo esc_attr( $account_max ); ?>"
												value="<?php echo esc_attr( $field_value ); ?>" aria-label="<?php esc_attr_e( 'Credit amount to apply', 'relywp-store-credit-wallet' ); ?>" />
											<input type="number" class="sscp-account-amount" min="0" step="0.01" max="<?php echo esc_attr( $account_max ); ?>"
												value="<?php echo esc_attr( $field_value ); ?>" />
										</div>
									<?php else : ?>
										<input type="hidden" class="sscp-account-amount" value="<?php echo esc_attr( $field_value ); ?>" />
									<?php endif; ?>
									<div class="sscp-redeem-actions">
										<?php if ( $partial_on ) : ?>
											<div class="sscp-discount-box">
												<span class="sscp-redeem-value-label">
													<?php
													echo esc_html(
														$credit_applied
															? __( 'Credit applied:', 'relywp-store-credit-wallet' )
															: __( 'Credit to be applied:', 'relywp-store-credit-wallet' )
													);
													?>
												</span>
												<span class="sscp-redeem-value"><?php echo wp_kses_post( sscp_format_credit( $field_value, array(), false ) ); ?></span>
												<?php
												// Names the tax inside the amount, so the smaller figure that
												// appears on a tax-exclusive totals table is one the customer
												// has already been shown. Empty (and hidden) otherwise.
												$sscp_tax_note = sscp_get_credit_tax_note( $field_value );
												?>
												<span class="sscp-credit-tax-note"<?php echo esc_attr( '' === $sscp_tax_note ? ' hidden' : '' ); ?>><?php echo esc_html( $sscp_tax_note ); ?></span>
											</div>
										<?php endif; ?>
										<div class="sscp-redeem-buttons">
											<button type="button" class="sscp-apply-account button sscp-btn-primary">
												<?php
												// Applying again replaces the selection, so once credit is on the
												// order the same control reads as an update rather than a repeat.
												echo esc_html(
													$credit_applied
														? __( 'Update', 'relywp-store-credit-wallet' )
														: sscp_get_option( 'redeem_button_text' )
												);
												?>
											</button>
											<?php if ( $credit_applied ) : ?>
												<button type="button" class="sscp-remove-redeem button sscp-btn-secondary" data-action="all"><?php echo esc_html( $remove_text ); ?></button>
											<?php endif; ?>
										</div>
									</div>
								</div>
							<?php endif; ?>

							<?php if ( $show_voucher ) : ?>
								<div class="sscp-redeem-col sscp-redeem-vouchers">
									<div class="sscp-redeem-section-head">
										<span class="sscp-redeem-label"><?php esc_html_e( 'Your gift vouchers', 'relywp-store-credit-wallet' ); ?>:</span>
									</div>
									<?php
									$card_on       = sscp_option_enabled( 'voucher_card_enabled' );
									$applied_codes = array();
									if ( function_exists( 'WC' ) && WC()->cart ) {
										foreach ( WC()->cart->get_applied_coupons() as $applied_code ) {
											$applied_codes[] = strtolower( $applied_code );
										}
									}
									?>
									<div class="sscp-voucher-grid">
										<?php foreach ( $vouchers as $voucher ) : ?>
											<?php
											$remaining_html = sscp_format_credit( $voucher->remaining_amount );
											$remaining_text = wp_strip_all_tags( $remaining_html );
											$remaining_num  = number_format( (float) $voucher->remaining_amount, 2, '.', '' );
											$expires_text   = ! empty( $voucher->date_expires ) ? mysql2date( get_option( 'date_format' ), $voucher->date_expires ) : __( 'Never', 'relywp-store-credit-wallet' );
											$is_applied     = in_array( strtolower( $voucher->code ), $applied_codes, true );
											$applied_amount = 0;
											if ( $is_applied && function_exists( 'WC' ) && WC()->cart ) {
												// The face value the voucher is taking off the total, not the
												// grossed-down coupon amount WooCommerce works with internally
												// (see sscp_voucher_coupon_amount()) - the customer should be
												// told what their voucher is actually worth here.
												$applied_amount = sscp_get_cart_coupon_face_used( WC()->cart, $voucher->code );
											}
											?>
											<div class="sscp-voucher-box">
												<?php if ( $card_on ) : ?>
													<div class="sscp-voucher-card">
														<div class="sscp-voucher-card-canvas"
															data-code="<?php echo esc_attr( $voucher->code ); ?>"
															data-amount="<?php echo esc_attr( $remaining_text ); ?>"></div>
													</div>
												<?php endif; ?>

												<div class="sscp-voucher-box-body">
													<div class="sscp-voucher-box-row">
														<span class="sscp-voucher-box-label"><?php esc_html_e( 'Code', 'relywp-store-credit-wallet' ); ?></span>
														<code class="sscp-voucher-code"><?php echo esc_html( $voucher->code ); ?></code>
													</div>
													<div class="sscp-voucher-box-row">
														<span class="sscp-voucher-box-label"><?php esc_html_e( 'Remaining', 'relywp-store-credit-wallet' ); ?></span>
														<span class="sscp-voucher-box-amount"><?php echo wp_kses_post( $remaining_html ); ?></span>
													</div>
													<div class="sscp-voucher-box-row">
														<span class="sscp-voucher-box-label"><?php esc_html_e( 'Expires', 'relywp-store-credit-wallet' ); ?></span>
														<span><?php echo esc_html( $expires_text ); ?></span>
													</div>
												</div>

												<div class="sscp-voucher-actions">
													<?php if ( $is_applied ) : ?>
														<span class="sscp-voucher-applied">
															<?php
															// $applied_amount is read live from the cart, so it is already in the
															// active currency; format it without re-converting (would double-convert).
															/* translators: %s: amount of voucher credit applied to the cart. */
															echo wp_kses_post( sprintf( __( '%s applied', 'relywp-store-credit-wallet' ), sscp_format_credit( $applied_amount, array(), false ) ) );
															?>
														</span>
														<button type="button" class="sscp-remove-voucher sscp-voucher-remove-link" data-voucher-code="<?php echo esc_attr( $voucher->code ); ?>"><?php esc_html_e( 'Remove', 'relywp-store-credit-wallet' ); ?></button>
													<?php else : ?>
														<button type="button" class="sscp-apply-voucher sscp-voucher-action" data-voucher-id="<?php echo esc_attr( $voucher->id ); ?>" data-remaining="<?php echo esc_attr( $remaining_num ); ?>"><?php esc_html_e( 'Apply to cart', 'relywp-store-credit-wallet' ); ?></button>
													<?php endif; ?>
												</div>
											</div>
										<?php endforeach; ?>
									</div>
								</div>
							<?php endif; ?>
						</div>
					</div>
				<?php endif; ?>

				<?php if ( $allow_code ) : ?>
					<div class="sscp-redeem-tab-content sscp-redeem-code<?php echo esc_attr( 'code' === $active_tab ? ' active' : '' ); ?>" data-tab="code">
						<div class="sscp-redeem-section-head">
							<span class="sscp-redeem-label"><?php echo esc_html( sscp_get_option( 'voucher_entry_label' ) ); ?></span>
						</div>
						<div class="sscp-redeem-amount-row">
							<input type="text" class="sscp-voucher-code" placeholder="<?php esc_attr_e( 'Enter code', 'relywp-store-credit-wallet' ); ?>" />
							<button type="button" class="sscp-claim-code button"><?php esc_html_e( 'Claim Voucher', 'relywp-store-credit-wallet' ); ?></button>
						</div>
					</div>
				<?php endif; ?>

			</div>
			<div class="sscp-redeem-feedback" role="status" aria-live="polite"></div>
		</div>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Hook the redemption tool to the cart and checkout.
 */
function sscp_register_redemption_tool_hooks() {
	if ( sscp_option_enabled( 'show_redeem_on_cart' ) ) {
		add_action( 'woocommerce_before_cart', 'sscp_render_redemption_tool' );
	}
	if ( sscp_option_enabled( 'show_redeem_on_checkout' ) ) {
		add_action( 'woocommerce_before_checkout_form', 'sscp_render_redemption_tool', 15 );
	}
}
add_action( 'init', 'sscp_register_redemption_tool_hooks' );

/**
 * Inject the redemption tool into the block-based Cart and Checkout.
 *
 * The classic `woocommerce_before_cart` and `woocommerce_before_checkout_form`
 * hooks do not fire on the block Cart/Checkout. Prepending the tool *inside* the block
 * markup (via a `render_block` filter) breaks React hydration. Instead - mirroring the
 * sibling Points & Rewards plugin - we prepend the tool to `the_content`, so it renders
 * server-side as a sibling immediately before the block. This appears instantly and does
 * not interfere with hydration because the block element itself is left untouched. The
 * frontend script keeps a JS fallback for themes/builders where `the_content` does not run.
 *
 * @param string $content Post content.
 * @return string
 */
function sscp_prepend_redemption_tool_to_block_content( $content ) {
	static $done = false;

	if ( $done ) {
		return $content;
	}

	if ( is_admin() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}

	if ( ! function_exists( 'has_block' ) ) {
		return $content;
	}

	$is_checkout_block = has_block( 'woocommerce/checkout' ) && sscp_option_enabled( 'show_redeem_on_checkout' );
	$is_cart_block     = has_block( 'woocommerce/cart' ) && sscp_option_enabled( 'show_redeem_on_cart' );

	if ( ! $is_checkout_block && ! $is_cart_block ) {
		return $content;
	}

	// Do not show on the order-received (thank you) page.
	if ( ( function_exists( 'is_order_received_page' ) && is_order_received_page() )
		|| ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) ) {
		return $content;
	}

	if ( ! sscp_should_show_redemption_tool() ) {
		return $content;
	}

	ob_start();
	sscp_render_redemption_tool();
	$tool = (string) ob_get_clean();

	if ( '' === trim( $tool ) ) {
		return $content;
	}

	$done = true;

	return $tool . $content;
}
add_filter( 'the_content', 'sscp_prepend_redemption_tool_to_block_content', 9 );

/* -------------------------------------------------------------------------
 * Compact widget (inside cart totals)
 * ---------------------------------------------------------------------- */

/**
 * Build the inner markup for the compact account-credit widget.
 *
 * Returns the bare `.sscp-redeem-compact` element so it can be wrapped in a table
 * row for the classic totals, or injected directly into the block order summary.
 *
 * @return string Widget HTML, or '' when it should not be shown.
 */
function sscp_get_compact_widget_inner_html() {
	if ( ! sscp_option_enabled( 'show_compact_widget' ) || ! sscp_account_credit_enabled() || ! is_user_logged_in() ) {
		return '';
	}

	$user_id = get_current_user_id();
	$balance = sscp_get_balance( $user_id );

	if ( $balance <= 0 ) {
		return '';
	}

	// All slider/input values are expressed in the active (cart) currency.
	$balance_active = sscp_mc_convert( $balance );
	$cart_max       = sscp_get_cart_redeemable_max();
	$max            = round( min( (float) $balance_active, (float) $cart_max ), 2 );

	if ( $max <= 0 ) {
		return '';
	}

	$selection = sscp_get_redemption_session();
	$applied   = isset( $selection['account'] ) ? sscp_mc_convert( (float) $selection['account'] ) : 0.0;
	$applied   = round( min( $applied, $max ), 2 );

	$min = (float) sscp_get_option( 'min_redemption_amount' );
	$min = $min > 0 ? min( sscp_mc_convert( $min ), $max ) : 0;

	$value      = $applied > 0 ? $applied : 0;
	$step       = '0.01';
	$btn_label  = sscp_get_option( 'compact_widget_label' );
	$btn_label  = '' !== (string) $btn_label ? $btn_label : __( 'Apply store credit', 'relywp-store-credit-wallet' );
	$apply_text = sscp_get_option( 'redeem_button_text' );
	$apply_text = '' !== (string) $apply_text ? $apply_text : __( 'Apply', 'relywp-store-credit-wallet' );

	ob_start();
	?>
	<div class="sscp-redeem-compact sscp-redeem-compact--totals"
		data-max="<?php echo esc_attr( $max ); ?>"
		data-min="<?php echo esc_attr( $min ); ?>"
		data-applied="<?php echo esc_attr( $applied ); ?>">
		<div class="sscp-compact-row wc-block-components-totals-coupon">
			<div class="sscp-compact-left">
				<?php
				printf(
					/* translators: %s: available store credit balance */
					esc_html__( 'You have %s store credit', 'relywp-store-credit-wallet' ),
					esc_html( wp_strip_all_tags( sscp_format_credit( $balance ) ) )
				);
				?>
			</div>
			<button type="button" class="button sscp-compact-toggle-btn" aria-expanded="false">
				<?php echo esc_html( $btn_label ); ?><span class="sscp-caret" aria-hidden="true"></span>
			</button>
		</div>
		<div class="sscp-redeem-panel wc-block-components-totals-coupon" style="display:none;">
			<div class="sscp-panel-row">
				<input type="range" class="sscp-compact-slider" min="<?php echo esc_attr( $min ); ?>" step="<?php echo esc_attr( $step ); ?>" value="<?php echo esc_attr( $value ); ?>" max="<?php echo esc_attr( $max ); ?>" />
				<div class="sscp-panel-right">
					<input type="number" class="sscp-compact-input" min="<?php echo esc_attr( $min ); ?>" step="<?php echo esc_attr( $step ); ?>" value="<?php echo esc_attr( $value ); ?>" max="<?php echo esc_attr( $max ); ?>" />
				</div>
			</div>
			<div class="sscp-redeem-actions">
				<div class="sscp-discount-box">
					<span class="sscp-redeem-value-label">
						<?php
						echo esc_html(
							$applied > 0
								? __( 'Credit applied:', 'relywp-store-credit-wallet' )
								: __( 'Credit to be applied:', 'relywp-store-credit-wallet' )
						);
						?>
					</span>
					<span class="sscp-redeem-value"><?php echo wp_kses_post( sscp_format_credit( $value, array(), false ) ); ?></span>
					<?php $split = sscp_get_credit_tax_note( $value ); ?>
					<span class="sscp-credit-tax-note"<?php echo esc_attr( '' === $split ? ' hidden' : '' ); ?>><?php echo esc_html( $split ); ?></span>
				</div>
				<div class="sscp-redeem-buttons">
					<button type="button" class="button sscp-compact-apply-btn">
						<?php
						echo esc_html( $applied > 0 ? __( 'Update', 'relywp-store-credit-wallet' ) : $apply_text );
						?>
					</button>
				</div>
			</div>
		</div>
	</div>
	<?php
	return (string) ob_get_clean();
}

/**
 * Render the compact account-credit widget inside the totals.
 */
function sscp_render_compact_widget() {
	static $rendered = false;
	if ( $rendered ) {
		return;
	}

	$inner = sscp_get_compact_widget_inner_html();
	if ( '' === $inner ) {
		return;
	}

	$rendered = true;
	?>
	<tr class="sscp-redeem-compact-row">
		<th colspan="2" style="padding:0;border:0;">
			<?php echo wp_kses( $inner, sscp_kses_allowed_html() ); ?>
		</th>
	</tr>
	<?php
}
add_action( 'woocommerce_cart_totals_before_order_total', 'sscp_render_compact_widget', 9 );
add_action( 'woocommerce_review_order_before_order_total', 'sscp_render_compact_widget', 9 );

/* -------------------------------------------------------------------------
 * Fee application
 * ---------------------------------------------------------------------- */

/**
 * The label used for the store-credit discount fee line in the cart totals.
 *
 * @return string
 */
function sscp_get_credit_fee_label() {
	$label = sscp_get_option( 'redeem_tool_title' );
	return $label ? $label : sscp_credit_label();
}

/**
 * The blended tax rate WooCommerce will add on top of a negative fee on this cart.
 *
 * WooCommerce ignores a fee's `taxable` flag when the fee is negative: it always
 * splits the discount's tax proportionally across the cart's items so the fee
 * behaves like a percentage discount rather than a payment (see
 * WC_Cart_Totals::get_fees_from_cart()). A -100 fee on a 20%-tax cart therefore
 * reduces the order total by 120, not 100 - which would hand the customer 20 of
 * discount the balance was never charged for.
 *
 * Store credit is money, so sscp_apply_credit_fee() divides the fee by (1 + this
 * ratio) before adding it; WooCommerce then adds the tax back and the order total
 * falls by exactly the credit applied.
 *
 * The ratio mirrors WooCommerce's own split - tax over the tax-exclusive cost base
 * it distributes across - so non-taxable lines dilute it here exactly as they do
 * there. Any residual rounding is squared off by sscp_correct_credit_fee_taxes().
 *
 * @param WC_Cart|null $cart Cart object.
 * @return float Ratio >= 0. 0 when taxes are off, the customer is exempt, or
 *               nothing in the cart is taxable.
 */
function sscp_get_credit_fee_tax_ratio( $cart = null ) {
	if ( ! $cart && function_exists( 'WC' ) ) {
		$cart = WC()->cart;
	}

	if ( ! $cart || ! function_exists( 'wc_tax_enabled' ) || ! wc_tax_enabled() ) {
		return 0.0;
	}

	$base = (float) $cart->get_cart_contents_total() + (float) $cart->get_shipping_total();
	$tax  = (float) $cart->get_cart_contents_tax() + (float) $cart->get_shipping_tax();

	if ( $base <= 0 || $tax <= 0 ) {
		return 0.0;
	}

	/**
	 * Filter the blended tax ratio applied to the store credit fee.
	 *
	 * @param float   $ratio Ratio of tax to tax-exclusive value.
	 * @param WC_Cart $cart  Cart.
	 */
	$ratio = (float) apply_filters( 'sscp_credit_fee_tax_ratio', $tax / $base, $cart );

	return $ratio > 0 ? $ratio : 0.0;
}

/**
 * Get or set the order-total reduction the store credit fee is aiming for.
 *
 * sscp_apply_credit_fee() records the exact credit being applied here so
 * sscp_correct_credit_fee_taxes() can snap WooCommerce's tax split to it. Request
 * scoped, which is all that is needed: the fee is added and its taxes filtered
 * within the same WC_Cart_Totals::calculate() call.
 *
 * @param float|false|null $value Amount to record, false to clear, null to read.
 * @return float|null The pending target, or null when no fee is being applied.
 */
function sscp_credit_fee_target( $value = null ) {
	static $target = null;

	if ( false === $value ) {
		$target = null;
	} elseif ( null !== $value ) {
		$target = (float) $value;
	}

	return $target;
}

/**
 * Snap the store credit fee's tax split so the order total falls by exactly the
 * credit applied.
 *
 * sscp_apply_credit_fee() grosses the fee down by an estimate of the cart's blended
 * tax ratio; estimating can leave a penny of drift, so the split is trued up here
 * against the authoritative figure - the tax is scaled to exactly
 * "credit applied minus fee magnitude", preserving WooCommerce's per-rate breakdown
 * so the order's tax lines stay correct.
 *
 * The correction only ever lowers the tax below what WooCommerce calculated, so the
 * fee can never discount more tax than the cart actually carries. When the fee was
 * clamped by WooCommerce (the cart is worth less than the credit selected) the
 * reduction simply lands below the target, and the order capture deducts only what
 * was really applied.
 *
 * @param array  $taxes Tax amounts keyed by rate id (WooCommerce's internal
 *                      precision, negative for a discount).
 * @param object $fee   Fee being calculated.
 * @return array
 */
function sscp_correct_credit_fee_taxes( $taxes, $fee ) {
	$target = sscp_credit_fee_target();

	if ( null === $target || $target <= 0 || ! is_array( $taxes ) || empty( $taxes ) ) {
		return $taxes;
	}

	if ( ! isset( $fee->object->name ) || sscp_get_credit_fee_label() !== $fee->object->name ) {
		return $taxes;
	}

	$fee_total = isset( $fee->total ) ? (float) $fee->total : 0.0;
	if ( $fee_total >= 0 ) {
		return $taxes;
	}

	$computed = array_sum( $taxes );
	if ( $computed >= 0 || ! function_exists( 'wc_add_number_precision' ) ) {
		return $taxes;
	}

	// Everything below is in WooCommerce's internal (minor-unit) precision.
	$desired = -max( 0.0, (float) wc_add_number_precision( $target ) - abs( $fee_total ) );

	// Never discount more tax than the cart actually carries.
	if ( $desired < $computed ) {
		$desired = $computed;
	}

	$scale = $desired / $computed;

	foreach ( $taxes as $rate_id => $amount ) {
		$taxes[ $rate_id ] = (float) $amount * $scale;
	}

	return $taxes;
}
add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', 'sscp_correct_credit_fee_taxes', 10, 2 );

/**
 * Apply the selected store credit as a negative fee.
 *
 * @param WC_Cart $cart Cart object.
 */
function sscp_apply_credit_fee( $cart ) {
	// WooCommerce Subscriptions recalculates a separate "recurring cart" for every
	// subscription in the cart, and that fires this hook again. Credit redeemed at
	// checkout pays for today's order only: a fee added here would be copied onto the
	// subscription and then onto every renewal order, discounting each one with credit
	// that is only ever deducted once. Bail before touching the fee-tax target, which
	// belongs to the main cart's calculation.
	if ( is_object( $cart ) && ! empty( $cart->recurring_cart_key ) ) {
		return;
	}

	// Clear any target left by a previous calculation before the early returns below,
	// so a suppressed fee can never be trued up against a stale figure.
	sscp_credit_fee_target( false );

	if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
		return;
	}

	if ( ! is_user_logged_in() ) {
		return;
	}

	// When the customer is paying the whole order with the store-credit gateway,
	// do not also apply the account-credit discount fee: the gateway deducts the
	// full order total from the balance, so a fee here would double-count. The
	// gateway id is used as a literal to avoid a load-order dependency on gateway.php.
	if ( sscp_option_enabled( 'enable_credit_gateway' )
		&& function_exists( 'WC' ) && WC()->session
		&& 'sscp_store_credit' === WC()->session->get( 'chosen_payment_method' ) ) {
		return;
	}

	// If account credit has been disabled since the amount was selected, never
	// apply the stale selection as a discount. The order capture caps its
	// deduction to the fee actually applied, so suppressing the fee here also
	// prevents the balance from being deducted.
	if ( ! sscp_account_credit_enabled() ) {
		return;
	}

	$discount = sscp_get_selected_redemption_total();
	if ( $discount <= 0 ) {
		return;
	}

	// When the store does not allow the two credit types on one order, an applied
	// voucher coupon takes precedence: it is already discounting the cart, so the
	// account fee is suppressed (and, with it, the balance deduction at capture).
	// Checked after the early return above so the per-coupon lookups only run when
	// there is actually an account selection to suppress.
	if ( ! sscp_can_combine_credit_types() && sscp_cart_has_voucher_coupon( $cart ) ) {
		return;
	}

	// The stored credit is in the base currency; the cart is priced in the
	// active currency, so convert before adding the discount fee.
	$discount = sscp_mc_convert( $discount );

	// Cap to the cart's redeemable maximum so the total never goes negative.
	$max = sscp_get_cart_redeemable_max( $cart );
	if ( $discount > $max ) {
		$discount = $max;
	}

	if ( $discount <= 0 ) {
		return;
	}

	// WooCommerce treats every negative fee as a discount and splits its tax across
	// the cart's items, whatever the `taxable` argument says - so a -X fee would
	// reduce the order total by X plus tax while only X was ever deducted from the
	// balance. Gross the fee down by that ratio: WooCommerce adds the tax back and
	// the order total falls by exactly the credit applied. The target is handed to
	// sscp_correct_credit_fee_taxes(), which squares off the rounding.
	$ratio = sscp_get_credit_fee_tax_ratio( $cart );
	$fee   = $ratio > 0 ? ( $discount / ( 1 + $ratio ) ) : $discount;

	// The ratio is blended from figures WooCommerce has already rounded to the
	// store's precision, so it can come out a hair off the true rate and hand back a
	// fee fractionally smaller than the one whose tax split lands on the target.
	// That direction cannot be recovered: sscp_correct_credit_fee_taxes() only ever
	// scales the tax *down*, so a fee that is too small leaves the reduction short
	// by up to a penny while the balance is still debited the full amount. Rounding
	// the fee up to the store's price precision keeps WooCommerce's computed tax at
	// or above what the correction needs, leaving it room to scale onto the target
	// exactly. Rounding to 6dp first keeps float noise from tipping an already-exact
	// fee up by a whole cent.
	if ( $ratio > 0 ) {
		$sscp_factor = pow( 10, function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2 );
		$fee         = ceil( round( $fee * $sscp_factor, 6 ) ) / $sscp_factor;
	}

	sscp_credit_fee_target( $discount );

	$cart->add_fee( sscp_get_credit_fee_label(), -abs( $fee ), false );
}
add_action( 'woocommerce_cart_calculate_fees', 'sscp_apply_credit_fee', 25, 1 );

/* -------------------------------------------------------------------------
 * Explaining how the credit lands on a tax-exclusive totals table
 * -------------------------------------------------------------------------
 * With "Display prices during cart and checkout" set to Excluding tax, every row in
 * WooCommerce's totals table is a net figure and tax is collected into its own row.
 * The store credit fee follows that convention, so 10.00 of credit renders as
 * "-8.33" and the remaining 1.67 shows up as a smaller tax row.
 *
 * The row itself is deliberately left alone: rewriting it to say "-10.00" makes the
 * column stop adding up (100.00 - 10.00 + 18.33 is not 110.00), which is worse than
 * a row that is merely net. Faking the tax row instead would misstate a figure that
 * ends up on an invoice. So the split is explained up front, beside the amount the
 * customer is about to apply, where both halves can be named and neither number has
 * to lie.
 * ---------------------------------------------------------------------- */

/**
 * The tax the store credit fee currently absorbs on the cart.
 *
 * Handed to the frontend script so it can annotate the block cart's totals row,
 * which the classic PHP filter below never reaches.
 *
 * @param WC_Cart|null $cart Cart. Defaults to the current cart.
 * @return float Positive tax amount, 0 when no credit is applied.
 */
function sscp_get_applied_credit_fee_tax( $cart = null ) {
	if ( ! $cart && function_exists( 'WC' ) ) {
		$cart = WC()->cart;
	}

	if ( ! $cart || ! method_exists( $cart, 'get_fees' ) ) {
		return 0.0;
	}

	$label = sscp_get_credit_fee_label();
	$tax   = 0.0;

	foreach ( $cart->get_fees() as $fee ) {
		if ( isset( $fee->name ) && $fee->name === $label && (float) $fee->total < 0 ) {
			$tax += abs( (float) ( isset( $fee->tax ) ? $fee->tax : 0 ) );
		}
	}

	if ( $tax > 0 ) {
		return round( $tax, 4 );
	}

	// The fee only exists once totals have been calculated, which is not guaranteed
	// by the time scripts are localised. Fall back to deriving it from the pending
	// selection so the first paint still has a figure to show.
	$applied = sscp_mc_convert( sscp_get_selected_redemption_total() );
	$applied = min( $applied, sscp_get_cart_redeemable_max( $cart ) );
	$ratio   = sscp_get_credit_fee_tax_ratio( $cart );

	if ( $applied > 0 && $ratio > 0 ) {
		return round( $applied - ( $applied / ( 1 + $ratio ) ), 4 );
	}

	return 0.0;
}

/**
 * The tax note appended to the store credit row in a tax-exclusive totals table.
 *
 * Appended, never substituted: replacing "-100.00" with "-120.00" would make the
 * column stop adding up (100.00 - 120.00 + 0.00 is not 0.00), whereas leaving the
 * net figure in place and naming the rest keeps every row summable while explaining
 * where the other 20.00 of credit went - the tax row below, which dropped by exactly
 * that. WooCommerce annotates its own total row the same way ("includes X VAT").
 *
 * @param float $tax Tax amount the credit absorbed (positive).
 * @return string Escaped HTML, or '' when there is nothing to add.
 */
function sscp_credit_fee_tax_note_html( $tax ) {
	$tax = abs( (float) $tax );

	if ( $tax <= 0 ) {
		return '';
	}

	/**
	 * Filter the wording of the tax note on the store credit totals row.
	 *
	 * @param string $format sprintf format taking the formatted tax amount.
	 */
	$format = (string) apply_filters(
		'sscp_credit_fee_tax_note_format',
		/* translators: %s: the amount of tax the store credit covered. */
		__( '+ %s tax', 'relywp-store-credit-wallet' )
	);

	// No leading space: the gap is a CSS margin, so this matches the note the
	// frontend script appends on the block cart character for character.
	return '<small class="sscp-fee-tax-note">'
		. esc_html( sprintf( $format, wp_strip_all_tags( sscp_format_credit( $tax, array(), false ) ) ) )
		. '</small>';
}

/**
 * Annotate the store credit row in the cart/checkout totals with the tax it covered.
 *
 * Only under the tax-exclusive presentation: showing prices including tax, the row
 * already prints the fee and its tax combined, so there is nothing to explain.
 *
 * @param string $html Rendered amount.
 * @param object $fee  Fee object.
 * @return string
 */
function sscp_cart_totals_credit_fee_html( $html, $fee ) {
	if ( ! isset( $fee->name ) || $fee->name !== sscp_get_credit_fee_label() ) {
		return $html;
	}

	if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->display_prices_including_tax() ) {
		return $html;
	}

	return $html . sscp_credit_fee_tax_note_html( isset( $fee->tax ) ? $fee->tax : 0 );
}
add_filter( 'woocommerce_cart_totals_fee_html', 'sscp_cart_totals_credit_fee_html', 10, 2 );

/**
 * Annotate the store credit row on an order (thank-you page, emails, My Account)
 * with the tax it covered, for the same reason as the cart row above.
 *
 * @param array    $total_rows  Rows about to be rendered.
 * @param WC_Order $order       Order.
 * @param string   $tax_display Tax display mode.
 * @return array
 */
function sscp_order_totals_credit_fee_html( $total_rows, $order, $tax_display ) {
	if ( 'excl' !== $tax_display || ! $order instanceof WC_Order ) {
		return $total_rows;
	}

	$label = sscp_get_credit_fee_label();

	foreach ( $order->get_items( 'fee' ) as $item_id => $fee ) {
		$key = 'fee_' . $item_id;

		if ( ! isset( $total_rows[ $key ]['value'] ) || $fee->get_name() !== $label ) {
			continue;
		}

		$total_rows[ $key ]['value'] .= sscp_credit_fee_tax_note_html( $fee->get_total_tax() );
	}

	return $total_rows;
}
add_filter( 'woocommerce_get_order_item_totals', 'sscp_order_totals_credit_fee_html', 10, 3 );

/**
 * Whether an amount of credit needs the tax inside it called out.
 *
 * Only when the totals table will actually separate them: taxes on, prices shown
 * excluding tax, and something taxable in the cart. Showing prices including tax
 * needs no explanation - the credit row there already reads as the full amount.
 *
 * @param WC_Cart|null $cart Cart. Defaults to the current cart.
 * @return bool
 */
function sscp_credit_tax_note_visible( $cart = null ) {
	if ( ! function_exists( 'wc_tax_enabled' ) || ! wc_tax_enabled() ) {
		return false;
	}

	if ( 'excl' !== get_option( 'woocommerce_tax_display_cart' ) ) {
		return false;
	}

	return sscp_get_credit_fee_tax_ratio( $cart ) > 0;
}

/**
 * How much of an amount of credit will go towards tax.
 *
 * Shown beside the amount the customer is applying so the smaller figure on the
 * totals row is expected rather than alarming. Returns an empty string when the
 * totals will not be split, so callers can print it unconditionally.
 *
 * @param float        $amount Credit amount in the active (cart) currency.
 * @param WC_Cart|null $cart   Cart. Defaults to the current cart.
 * @return string Plain text, already formatted as a price.
 */
function sscp_get_credit_tax_note( $amount, $cart = null ) {
	$amount = (float) $amount;

	if ( $amount <= 0 || ! sscp_credit_tax_note_visible( $cart ) ) {
		return '';
	}

	$ratio = sscp_get_credit_fee_tax_ratio( $cart );
	$tax   = $amount - ( $amount / ( 1 + $ratio ) );

	return sprintf(
		/* translators: %s: the part of the credit that goes towards tax. */
		__( '(incl. %s tax)', 'relywp-store-credit-wallet' ),
		wp_strip_all_tags( sscp_format_credit( $tax, array(), false ) )
	);
}

/* -------------------------------------------------------------------------
 * AJAX handlers
 * ---------------------------------------------------------------------- */

/**
 * Apply account credit to the cart.
 */
function sscp_ajax_apply_account_credit() {
	check_ajax_referer( 'sscp_redeem_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'Please log in to use store credit.', 'relywp-store-credit-wallet' ) ) );
	}

	$user_id = get_current_user_id();
	$balance = sscp_get_balance( $user_id );

	// The submitted amount is in the active (cart) currency. An absent/empty
	// amount means "apply the maximum"; an explicit value must be positive -
	// treating 0 or a negative as "everything" would be a surprising meaning
	// for a client-supplied number.
	$has_amount = isset( $_POST['amount'] ) && '' !== trim( sanitize_text_field( wp_unslash( $_POST['amount'] ) ) );
	$requested  = $has_amount ? round( (float) sanitize_text_field( wp_unslash( $_POST['amount'] ) ), 4 ) : 0;

	if ( $has_amount && $requested <= 0 ) {
		wp_send_json_error( array( 'message' => __( 'Please enter an amount greater than zero.', 'relywp-store-credit-wallet' ) ) );
	}

	if ( ! sscp_account_credit_enabled() || $balance <= 0 ) {
		wp_send_json_error( array( 'message' => __( 'No account credit available.', 'relywp-store-credit-wallet' ) ) );
	}

	if ( ! sscp_can_combine_credit_types() && sscp_cart_has_voucher_coupon() ) {
		wp_send_json_error( array( 'message' => sscp_combine_credit_types_message() ) );
	}

	// Say why rather than silently applying nothing: the redeemable maximum below is
	// zero for these carts, which would otherwise report a successful "0 applied".
	if ( sscp_cart_has_credit_purchase() ) {
		wp_send_json_error( array( 'message' => sscp_credit_purchase_message() ) );
	}

	// Work in the base currency the balance is stored in.
	$requested_base = $has_amount ? sscp_mc_convert_to_base( $requested ) : $balance;
	$max_base       = sscp_mc_convert_to_base( sscp_get_cart_redeemable_max() );

	$amount = min( $requested_base, $balance, $max_base );
	$amount = round( max( 0, $amount ), 2 );

	$min = (float) sscp_get_option( 'min_redemption_amount' );
	if ( $min > 0 && $amount < $min ) {
		/* translators: %s: minimum amount */
		wp_send_json_error( array( 'message' => sprintf( __( 'The minimum amount you can redeem is %s.', 'relywp-store-credit-wallet' ), wp_strip_all_tags( sscp_format_credit( $min ) ) ) ) );
	}

	$selection            = sscp_get_redemption_session();
	$selection['account'] = $amount;
	sscp_set_redemption_session( $selection );

	// Report the amount back in the active currency for display.
	wp_send_json_success( array( 'amount' => sscp_mc_convert( $amount ) ) );
}
add_action( 'wp_ajax_sscp_apply_account_credit', 'sscp_ajax_apply_account_credit' );

/**
 * Return freshly rendered redemption-tool markup.
 *
 * The cart can change without a full page reload - most notably when a credit
 * voucher coupon is removed from the order summary - which leaves the tool showing
 * stale figures, e.g. the account-credit field's max stuck at the smaller cart total
 * it had while the voucher was applied. The frontend fetches this on cart/checkout
 * totals updates and swaps the markup in place.
 */
function sscp_ajax_render_redemption_tool() {
	check_ajax_referer( 'sscp_redeem_nonce', 'nonce' );

	// Make sure the redeemable max reflects the current cart (e.g. after a coupon was
	// removed) before rendering.
	if ( function_exists( 'WC' ) && WC()->cart ) {
		WC()->cart->calculate_totals();
	}

	$html = '';
	if ( sscp_should_show_redemption_tool() ) {
		ob_start();
		sscp_render_redemption_tool();
		$html = ob_get_clean();
	}

	wp_send_json_success( array( 'html' => $html ) );
}
add_action( 'wp_ajax_sscp_render_redemption_tool', 'sscp_ajax_render_redemption_tool' );

/**
 * Apply a voucher to the cart as a WooCommerce coupon.
 */
function sscp_ajax_apply_voucher() {
	check_ajax_referer( 'sscp_redeem_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'Please log in to use store credit.', 'relywp-store-credit-wallet' ) ) );
	}

	$user_id    = get_current_user_id();
	$voucher_id = isset( $_POST['voucher_id'] ) ? absint( $_POST['voucher_id'] ) : 0;
	$code       = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';

	$voucher = $voucher_id ? sscp_get_voucher( $voucher_id ) : ( $code ? sscp_get_voucher( $code ) : null );
	if ( ! $voucher || (int) $voucher->user_id !== $user_id || 'active' !== $voucher->status || (float) $voucher->remaining_amount <= 0 ) {
		wp_send_json_error( array( 'message' => __( 'That voucher is not available.', 'relywp-store-credit-wallet' ) ) );
	}

	$result = sscp_apply_voucher_coupon_to_cart( $voucher );
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	wp_send_json_success(
		array(
			'code'   => $voucher->code,
			'reload' => true,
		)
	);
}
add_action( 'wp_ajax_sscp_apply_voucher', 'sscp_ajax_apply_voucher' );

/**
 * Remove an applied voucher coupon from the active cart.
 */
function sscp_ajax_remove_voucher() {
	check_ajax_referer( 'sscp_redeem_nonce', 'nonce' );

	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		wp_send_json_error( array( 'message' => __( 'Your cart is not available right now.', 'relywp-store-credit-wallet' ) ) );
	}

	$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';

	if ( ! $code || ! sscp_is_credit_coupon_code( $code ) ) {
		wp_send_json_error( array( 'message' => __( 'That voucher is not available.', 'relywp-store-credit-wallet' ) ) );
	}

	WC()->cart->remove_coupon( $code );

	if ( function_exists( 'wc_clear_notices' ) ) {
		wc_clear_notices();
	}

	wp_send_json_success( array( 'reload' => true ) );
}
add_action( 'wp_ajax_sscp_remove_voucher', 'sscp_ajax_remove_voucher' );

/**
 * Apply a voucher coupon to the active cart.
 *
 * @param object $voucher Voucher object.
 * @return true|WP_Error
 */
function sscp_apply_voucher_coupon_to_cart( $voucher ) {
	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		return new WP_Error( 'sscp_no_cart', __( 'Your cart is not available right now.', 'relywp-store-credit-wallet' ) );
	}

	$cart = WC()->cart;

	if ( $cart->has_discount( $voucher->code ) ) {
		return true;
	}

	// Mirror of the check in sscp_ajax_apply_account_credit(): when the store does
	// not allow both credit types on one order, a pending account-credit selection
	// blocks the voucher.
	if ( ! sscp_can_combine_credit_types() && sscp_get_selected_redemption_total() > 0 ) {
		return new WP_Error( 'sscp_no_combine', sscp_combine_credit_types_message() );
	}

	// WooCommerce's own validation rejects this too (see
	// sscp_voucher_valid_for_credit_purchase()), but saying so directly beats
	// reading the reason back out of a notice.
	if ( sscp_cart_has_credit_purchase( $cart ) ) {
		return new WP_Error( 'sscp_credit_purchase', sscp_credit_purchase_message() );
	}

	// Suppress WooCommerce notices so we can report our own result.
	$applied = $cart->apply_coupon( $voucher->code );

	if ( ! $applied ) {
		$notices = function_exists( 'wc_get_notices' ) ? wc_get_notices( 'error' ) : array();
		if ( function_exists( 'wc_clear_notices' ) ) {
			wc_clear_notices();
		}
		$message = __( 'That voucher could not be applied to your cart.', 'relywp-store-credit-wallet' );
		if ( ! empty( $notices ) ) {
			$last    = end( $notices );
			$message = is_array( $last ) && isset( $last['notice'] ) ? wp_strip_all_tags( $last['notice'] ) : $message;
		}
		return new WP_Error( 'sscp_apply_failed', $message );
	}

	if ( function_exists( 'wc_clear_notices' ) ) {
		wc_clear_notices();
	}

	return true;
}

/**
 * Whether the given account may submit another voucher code, and record the
 * attempt if so.
 *
 * Mirrors sscp_balance_check_rate_ok(), but keyed on the user id rather than the
 * client IP because this endpoint requires login. Voucher codes carry roughly 50
 * bits of entropy, so this is a consistency guard against scripted submissions
 * rather than a defence against a feasible brute force.
 *
 * @param int $user_id Account submitting the code.
 * @return bool True when the attempt is allowed (and has been counted).
 */
function sscp_claim_voucher_rate_ok( $user_id ) {
	$limit  = (int) apply_filters( 'sscp_claim_voucher_rate_limit', 15 );
	$window = (int) apply_filters( 'sscp_claim_voucher_rate_window', 5 * MINUTE_IN_SECONDS );

	if ( $limit <= 0 ) {
		return true; // Rate limiting disabled via filter.
	}

	$key   = 'sscp_cv_rl_' . (int) $user_id;
	$count = (int) get_transient( $key );

	if ( $count >= $limit ) {
		return false;
	}

	set_transient( $key, $count + 1, $window );
	return true;
}

/**
 * Claim a voucher code and apply it to the cart.
 */
function sscp_ajax_claim_voucher_code() {
	check_ajax_referer( 'sscp_redeem_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'Please log in to use store credit.', 'relywp-store-credit-wallet' ) ) );
	}

	if ( ! sscp_voucher_credit_enabled() || ! sscp_option_enabled( 'allow_voucher_code_entry' ) ) {
		wp_send_json_error( array( 'message' => __( 'Voucher codes are not accepted.', 'relywp-store-credit-wallet' ) ) );
	}

	$user_id = get_current_user_id();

	if ( ! sscp_claim_voucher_rate_ok( $user_id ) ) {
		wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes and try again.', 'relywp-store-credit-wallet' ) ) );
	}

	$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';

	$voucher = $code ? sscp_get_voucher( $code ) : null;
	if ( ! $voucher || 'active' !== $voucher->status || (float) $voucher->remaining_amount <= 0 ) {
		wp_send_json_error( array( 'message' => __( 'That voucher code is not valid.', 'relywp-store-credit-wallet' ) ) );
	}

	// Claim unassigned vouchers; reject vouchers owned by someone else.
	if ( (int) $voucher->user_id && (int) $voucher->user_id !== $user_id ) {
		wp_send_json_error( array( 'message' => __( 'That voucher code is not valid.', 'relywp-store-credit-wallet' ) ) );
	}

	if ( ! (int) $voucher->user_id ) {
		sscp_assign_voucher_to_user( $voucher->id, $user_id );
		$voucher = sscp_get_voucher( $voucher->id );
	}

	$result = sscp_apply_voucher_coupon_to_cart( $voucher );
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	wp_send_json_success(
		array(
			'message' => __( 'Voucher applied to your cart.', 'relywp-store-credit-wallet' ),
			'code'    => $voucher->code,
			'reload'  => true,
		)
	);
}
add_action( 'wp_ajax_sscp_claim_voucher_code', 'sscp_ajax_claim_voucher_code' );

/**
 * Convert a voucher's remaining balance into account credit.
 */
function sscp_ajax_convert_voucher_to_credit() {
	check_ajax_referer( 'sscp_redeem_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'Please log in to use store credit.', 'relywp-store-credit-wallet' ) ) );
	}

	if ( ! sscp_account_credit_enabled() || ! sscp_option_enabled( 'voucher_allow_convert' ) ) {
		wp_send_json_error( array( 'message' => __( 'Converting vouchers to account credit is not available.', 'relywp-store-credit-wallet' ) ) );
	}

	$user_id    = get_current_user_id();
	$voucher_id = isset( $_POST['voucher_id'] ) ? absint( $_POST['voucher_id'] ) : 0;

	$voucher = sscp_get_voucher( $voucher_id );
	if ( ! $voucher || (int) $voucher->user_id !== $user_id || 'active' !== $voucher->status || (float) $voucher->remaining_amount <= 0 ) {
		wp_send_json_error( array( 'message' => __( 'That voucher is not available.', 'relywp-store-credit-wallet' ) ) );
	}

	// Atomically deplete the voucher and credit only the amount actually removed,
	// so two concurrent requests can't convert the same balance twice.
	$result = sscp_adjust_voucher_remaining( $voucher->id, -$voucher->remaining_amount );
	$amount = $result ? abs( $result['changed'] ) : 0.0;

	if ( $amount <= 0 ) {
		wp_send_json_error( array( 'message' => __( 'That voucher is not available.', 'relywp-store-credit-wallet' ) ) );
	}

	$note = sprintf(
		/* translators: %s: voucher code. */
		__( 'Converted voucher %s to account credit', 'relywp-store-credit-wallet' ),
		$voucher->code
	);
	sscp_adjust_balance( $user_id, $amount, 'voucher_convert', $note, array( 'voucher_id' => $voucher->id ) );

	wp_send_json_success( array( 'message' => __( 'Voucher converted to account credit.', 'relywp-store-credit-wallet' ) ) );
}
add_action( 'wp_ajax_sscp_convert_voucher_to_credit', 'sscp_ajax_convert_voucher_to_credit' );

/**
 * Create a credit voucher from the customer's account credit balance.
 */
function sscp_ajax_create_voucher_from_balance() {
	check_ajax_referer( 'sscp_redeem_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'Please log in to use store credit.', 'relywp-store-credit-wallet' ) ) );
	}

	if ( ! sscp_account_credit_enabled() || ! sscp_voucher_credit_enabled() || ! sscp_option_enabled( 'voucher_allow_create_from_balance' ) ) {
		wp_send_json_error( array( 'message' => __( 'Creating a voucher from your balance is not available.', 'relywp-store-credit-wallet' ) ) );
	}

	$user_id = get_current_user_id();
	$amount  = isset( $_POST['amount'] ) ? round( (float) sanitize_text_field( wp_unslash( $_POST['amount'] ) ), 2 ) : 0;

	if ( $amount <= 0 ) {
		wp_send_json_error( array( 'message' => __( 'Please enter a valid amount.', 'relywp-store-credit-wallet' ) ) );
	}

	// The amount is entered in the customer's active (display) currency; balances
	// and vouchers are stored in the base currency, so convert before deducting and
	// minting (matches sscp_ajax_apply_account_credit).
	$amount = round( sscp_mc_convert_to_base( $amount ), 2 );

	if ( $amount <= 0 ) {
		wp_send_json_error( array( 'message' => __( 'Please enter a valid amount.', 'relywp-store-credit-wallet' ) ) );
	}

	// Atomically deduct the amount, but only if the full balance is available.
	// This fuses the "enough balance?" check and the deduction into one locked
	// operation so two concurrent requests can't both pass the check and mint a
	// voucher for more credit than the customer actually has.
	if ( ! sscp_deduct_balance_if_available( $user_id, $amount, 'voucher_create', __( 'Converted account credit to a voucher', 'relywp-store-credit-wallet' ) ) ) {
		wp_send_json_error( array( 'message' => __( 'That amount is more than your available balance.', 'relywp-store-credit-wallet' ) ) );
	}

	$voucher_id = sscp_create_voucher(
		array(
			'user_id' => $user_id,
			'amount'  => $amount,
			'source'  => 'balance',
			'note'    => __( 'Created from account credit', 'relywp-store-credit-wallet' ),
			// The balance deduction above is already recorded in the history; a
			// second voucher-create entry would double-represent one transfer.
			'log'     => false,
		)
	);

	if ( is_wp_error( $voucher_id ) ) {
		// Refund the balance if the voucher could not be created.
		sscp_adjust_balance(
			$user_id,
			$amount,
			'voucher_create',
			__( 'Voucher could not be created - amount returned', 'relywp-store-credit-wallet' )
		);
		wp_send_json_error( array( 'message' => __( 'Could not create the voucher. Please try again.', 'relywp-store-credit-wallet' ) ) );
	}

	$voucher = sscp_get_voucher( $voucher_id );

	wp_send_json_success(
		array(
			'message' => __( 'Voucher created from your balance.', 'relywp-store-credit-wallet' ),
			'code'    => $voucher ? $voucher->code : '',
		)
	);
}
add_action( 'wp_ajax_sscp_create_voucher_from_balance', 'sscp_ajax_create_voucher_from_balance' );

/**
 * Remove applied store credit.
 */
function sscp_ajax_remove_redemption() {
	check_ajax_referer( 'sscp_redeem_nonce', 'nonce' );

	sscp_clear_redemption_session();

	wp_send_json_success();
}
add_action( 'wp_ajax_sscp_remove_redemption', 'sscp_ajax_remove_redemption' );

/* -------------------------------------------------------------------------
 * Order capture & deduction
 * ---------------------------------------------------------------------- */

/**
 * The store-credit discount actually applied to an order, in the base currency.
 *
 * The credit is applied to the cart as a negative fee that is capped to the
 * cart's redeemable maximum at calculate-totals time (see sscp_apply_credit_fee).
 * That fee - not the raw session selection - is what reduced the order total, so
 * it is the authoritative figure for how much credit to deduct. The fee is
 * recorded in the order's currency; account balances are stored in the shop's
 * base currency, so the total is converted back before being returned.
 *
 * The fee line and its tax together make up the reduction: the fee is deliberately
 * grossed down so WooCommerce's tax split brings the pair back to the credit that
 * was applied (see sscp_get_credit_fee_tax_ratio()), so summing both is what makes
 * the deduction match the discount the customer actually received.
 *
 * @param WC_Order $order Order.
 * @return float Applied credit in the base currency (>= 0).
 */
function sscp_get_order_applied_credit_base( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return 0.0;
	}

	$label   = sscp_get_credit_fee_label();
	$applied = 0.0;

	foreach ( $order->get_items( 'fee' ) as $fee ) {
		if ( $fee->get_name() !== $label ) {
			continue;
		}
		// The credit fee is stored as a negative amount; take its magnitude. Include
		// the fee's tax: WooCommerce splits a negative fee's tax across the items, so
		// that negative tax is part of the order-total reduction the credit delivered.
		// Without it, a tax-inclusive store would deduct less than the discount given.
		$applied += abs( (float) $fee->get_total() ) + abs( (float) $fee->get_total_tax() );
	}

	if ( $applied <= 0 ) {
		return 0.0;
	}

	$applied = sscp_mc_convert_to_base( $applied, $order->get_currency() );

	return round( max( 0, $applied ), 4 );
}

/**
 * Deduct redeemed credit and record it on the order.
 *
 * @param int $order_id Order ID.
 */
function sscp_capture_redemption_for_order( $order_id ) {
	// The block (Store API) checkout hook passes the order object; the classic
	// hook passes the ID. Normalise to an ID so the deduction is logged against
	// a real order number.
	$order_id = $order_id instanceof WC_Order ? $order_id->get_id() : absint( $order_id );

	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}

	// Orders paid entirely with the store-credit gateway are deducted by the gateway
	// itself, so no redemption fee should be captured for them. Mark as processed and
	// clear the selection so neither this run nor a duplicate hook double-deducts.
	if ( 'sscp_store_credit' === $order->get_payment_method() ) {
		$order->update_meta_data( '_sscp_credit_redeemed_deducted', 1 );
		$order->save();
		sscp_clear_redemption_session();
		return;
	}

	// Idempotency.
	if ( $order->get_meta( '_sscp_credit_redeemed_deducted' ) ) {
		return;
	}

	// Serialise per order so a duplicated checkout hook cannot deduct twice.
	// Contention means the duplicate is already mid-capture - skip, don't race it.
	$lock_key = 'order_credit_capture_' . $order_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	// Re-read through a cold cache: the pre-lock guard above primed the order
	// caches, and a duplicate that just finished capturing wrote its marker
	// after that - a cached re-read would sail past the guard.
	sscp_refresh_order_cache( $order_id );

	$order = wc_get_order( $order_id );
	if ( ! $order || $order->get_meta( '_sscp_credit_redeemed_deducted' ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$selection = sscp_get_redemption_session();
	$selected  = sscp_get_selected_redemption_total();

	if ( $selected <= 0 ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$user_id = $order->get_user_id();
	if ( ! $user_id ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$breakdown = array( 'account' => 0 );

	// Deduct account credit. Cap the deduction to the credit actually applied to
	// the order: the cart can change (items removed, coupons added) after the
	// credit is selected, in which case the negative fee is capped below the
	// session selection. Deducting the raw selection would over-charge the
	// customer's balance, so never deduct more than was discounted on the order.
	if ( ! empty( $selection['account'] ) ) {
		$account_amount = round( (float) $selection['account'], 4 );
		$applied_base   = sscp_get_order_applied_credit_base( $order );

		$account_amount = round( max( 0, min( $account_amount, $applied_base ) ), 4 );

		if ( $account_amount > 0 ) {
			// Deduct only what the balance can actually cover, and record the amount
			// truly removed. A concurrent checkout on the same account may have spent
			// the balance since this order's credit was applied; recording the intended
			// figure here would both hide the shortfall and, on a later refund, restore
			// credit that was never deducted (minting balance from nothing).
			$deducted = sscp_deduct_credit_capped( $user_id, $account_amount, 'spend', sprintf(
				/* translators: %s: order number */
				__( 'Store credit redeemed on order #%s', 'relywp-store-credit-wallet' ),
				$order->get_order_number()
			), array( 'order_id' => $order_id ) );

			$breakdown['account'] = $deducted;

			// The order was discounted by more store credit than the balance could
			// cover (e.g. the same credit applied to two simultaneous orders). Flag the
			// shortfall so the merchant can reconcile rather than silently absorbing an
			// unbacked discount.
			$shortfall = round( $account_amount - $deducted, 4 );
			if ( $shortfall > 0.0001 ) {
				$order->update_meta_data( '_sscp_credit_redeemed_shortfall', $shortfall );
				$order->add_order_note( sprintf(
					/* translators: %s: formatted store credit amount */
					__( 'Store credit redemption shortfall of %s: the order was discounted by more credit than the customer\'s balance could cover (possible concurrent redemption). Please review.', 'relywp-store-credit-wallet' ),
					wp_strip_all_tags( sscp_format_credit( $shortfall ) )
				) );
			}
		}
	}

	$total = round( (float) $breakdown['account'], 4 );

	if ( $total > 0 ) {
		$order->update_meta_data( '_sscp_credit_redeemed', $total );
		$order->update_meta_data( '_sscp_credit_redeemed_breakdown', $breakdown );
	}

	// Always mark as processed so the deduction cannot run twice for this order.
	$order->update_meta_data( '_sscp_credit_redeemed_deducted', 1 );
	$order->save();

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}

	// The deduction above happens before payment, so it reserves the credit rather
	// than spending it. Queue a release so an order that is never paid cannot hold
	// the customer's balance indefinitely (see sscp_release_order_credit_hold()).
	if ( $total > 0 ) {
		sscp_schedule_order_credit_hold_release( $order_id, $order );
	}

	sscp_clear_redemption_session();
}
add_action( 'woocommerce_checkout_order_processed', 'sscp_capture_redemption_for_order', 20, 1 );
add_action( 'woocommerce_store_api_checkout_order_processed', 'sscp_capture_redemption_for_order', 20, 1 );

/**
 * Store credit an order took from the balance that has not been handed back
 * through a refund (base currency).
 *
 * Refunds can return part of it (see sscp_return_redeemed_credit_with_refund());
 * every path that restores or re-reserves the order's credit works on this
 * figure so nothing is returned twice.
 *
 * @param WC_Order $order Order.
 * @return float
 */
function sscp_order_redeemed_credit_unreturned( $order ) {
	$breakdown = $order->get_meta( '_sscp_credit_redeemed_breakdown' );
	$account   = ( is_array( $breakdown ) && ! empty( $breakdown['account'] ) ) ? (float) $breakdown['account'] : 0.0;

	return max( 0.0, round( $account - (float) $order->get_meta( '_sscp_credit_redeemed_returned' ), 4 ) );
}

/**
 * Store credit the activity log shows was redeemed on an order (base currency).
 *
 * The total of every "spend" entry recorded against the order, less what the
 * Store Credit gateway charged (also logged as spend). Paths that hand redeemed
 * credit back cap what they return at this, because the order's redemption meta
 * alone is not proof the credit was taken: before 1.1.0, WooCommerce
 * Subscriptions copied a parent order's redemption meta onto the subscription and
 * every renewal created from it, so those renewals claim credit they never took.
 *
 * @param int $order_id Order ID.
 * @return float
 */
function sscp_order_credit_spent_in_ledger( $order_id ) {
	global $wpdb;

	$order_id = absint( $order_id );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom log table; must be read fresh.
	$spent = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE( SUM( -amount ), 0 ) FROM %i WHERE order_id = %d AND type = 'spend' AND amount < 0", sscp_log_table(), $order_id ) );

	$order = wc_get_order( $order_id );
	if ( $order ) {
		$spent -= (float) $order->get_meta( '_sscp_paid_with_credit' );
	}

	return max( 0.0, round( $spent, 4 ) );
}

/**
 * Store credit an order is currently holding that a refund could return (base currency).
 *
 * Nothing while the credit is already back in the balance after a failed payment.
 *
 * @param WC_Order $order Order.
 * @return float
 */
function sscp_order_redeemed_credit_outstanding( $order ) {
	if ( ! $order->get_meta( '_sscp_credit_redeemed_deducted' ) || $order->get_meta( '_sscp_credit_redeemed_restored' ) ) {
		return 0.0;
	}

	return sscp_order_redeemed_credit_unreturned( $order );
}

/**
 * Base-currency credit per unit of the order's currency for its store credit discount.
 *
 * Taken from the order itself - what was deducted against the discount line it
 * paid for - so a refund converts at the rate the credit was spent at.
 *
 * @param WC_Order $order Order.
 * @return float
 */
function sscp_order_redeemed_credit_rate( $order ) {
	$discount = 0.0;
	foreach ( $order->get_items( 'fee' ) as $fee_item ) {
		if ( sscp_is_credit_fee_item( $fee_item ) ) {
			$discount += abs( (float) $fee_item->get_total() ) + abs( (float) $fee_item->get_total_tax() );
		}
	}

	$breakdown = $order->get_meta( '_sscp_credit_redeemed_breakdown' );
	$taken     = ( is_array( $breakdown ) && ! empty( $breakdown['account'] ) ) ? (float) $breakdown['account'] : 0.0;
	$taken    += (float) $order->get_meta( '_sscp_credit_redeemed_shortfall' );

	if ( $discount > 0 && $taken > 0 ) {
		return $taken / $discount;
	}

	return (float) sscp_mc_convert_to_base( 1, $order->get_currency() );
}

/**
 * Restore redeemed credit when an order is cancelled, failed or refunded.
 *
 * @param int $order_id Order ID.
 */
function sscp_refund_redemption_for_order( $order_id ) {
	$order_id = $order_id instanceof WC_Order ? $order_id->get_id() : absint( $order_id );

	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}

	if ( ! $order->get_meta( '_sscp_credit_redeemed_deducted' ) || $order->get_meta( '_sscp_credit_redeemed_restored' ) ) {
		return;
	}

	// Serialise per order and re-check the guard so a duplicated cancel/refund
	// callback cannot credit the redeemed amount back more than once. Contention
	// means the duplicate is already mid-restore - skip, don't race it.
	$lock_key = 'order_credit_restore_' . $order_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	// Cold-cache re-read; see sscp_capture_redemption_for_order().
	sscp_refresh_order_cache( $order_id );

	$order = wc_get_order( $order_id );
	if ( ! $order || ! $order->get_meta( '_sscp_credit_redeemed_deducted' ) || $order->get_meta( '_sscp_credit_redeemed_restored' ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	// Only restore while the order is actually in a returning state. Two
	// near-simultaneous opposite transitions (a failure callback racing a
	// success IPN) can queue this handler on an order that has since been
	// paid - restoring then would hand the credit back while the discount
	// stands on a live paid order.
	if ( ! $order->has_status( array( 'cancelled', 'refunded', 'failed' ) ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	/**
	 * Filter whether a failed order hands its redeemed credit straight back.
	 *
	 * A failed checkout payment restores immediately so the customer is not left
	 * without their credit while they decide what to do. Orders that are retried
	 * automatically (such as subscription renewals, which the payment retry
	 * system charges again over the following days) can keep it reserved instead;
	 * they are released through their own path if they are never paid.
	 *
	 * @param bool     $restore Whether to restore now. Default true.
	 * @param WC_Order $order   The failed order.
	 */
	if ( $order->has_status( 'failed' ) && ! apply_filters( 'sscp_restore_redeemed_credit_on_failed', true, $order ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$user_id   = $order->get_user_id();
	$breakdown = $order->get_meta( '_sscp_credit_redeemed_breakdown' );

	if ( ! $user_id || ! is_array( $breakdown ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	// Anything already returned with a partial refund is not returned again, and
	// nothing is returned that the ledger shows this order never took.
	$to_restore = min( sscp_order_redeemed_credit_unreturned( $order ), sscp_order_credit_spent_in_ledger( $order_id ) );

	if ( $to_restore > 0 ) {
		sscp_add_credit( $user_id, $to_restore, sprintf(
			/* translators: %s: order number */
			__( 'Store credit refunded from order #%s', 'relywp-store-credit-wallet' ),
			$order->get_order_number()
		), array( 'type' => 'refund', 'order_id' => $order_id ) );
	}

	$order->update_meta_data( '_sscp_credit_redeemed_restored', 1 );
	$order->save();

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
// Terminal outcomes hand the credit straight back. A failed order also restores
// immediately - a declined card should not strand the customer's credit for the
// length of the hold-release grace period - but its redemption discount stays on
// the order for the order-pay retry, so the restored amount must be taken back
// before that retry is paid. sscp_repay_restored_credit_before_pay() does that
// interactively on the pay page, and sscp_settle_restored_credit_on_paid() is
// the authoritative backstop for any payment path that skips it. Together they
// close the loophole restoring on failure used to open (pay the discounted
// total later while keeping the restored credit).
add_action( 'woocommerce_order_status_cancelled', 'sscp_refund_redemption_for_order', 20, 1 );
add_action( 'woocommerce_order_status_refunded', 'sscp_refund_redemption_for_order', 20, 1 );
add_action( 'woocommerce_order_status_failed', 'sscp_refund_redemption_for_order', 20, 1 );

/**
 * Re-reserve restored credit when a failed order is retried from the pay page.
 *
 * All-or-nothing: either the full restored amount is taken back from the
 * balance (the discount on the order is funded again) or the discount is
 * removed, the totals recalculated, and payment is stopped so the customer sees
 * the new total first. Payment is stopped via an error notice rather than an
 * exception: WC_Form_Handler::pay_action() fires this hook outside its
 * try/catch, but it skips process_payment() whenever an error notice is queued.
 *
 * @param WC_Order $order Order being paid.
 */
function sscp_repay_restored_credit_before_pay( $order ) {
	if ( ! $order instanceof WC_Order || ! $order->get_meta( '_sscp_credit_redeemed_restored' ) ) {
		return;
	}

	$order_id = $order->get_id();

	// Same lock the restore path holds, so a duplicate pay submission (or a
	// concurrent settle/restore) cannot pass the flag check alongside this one
	// and re-reserve twice. Contention = that concurrent duplicate; block this
	// payment attempt rather than racing it.
	$lock_key = 'order_credit_restore_' . $order_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		wc_add_notice( __( 'This order is already being processed. Please try again in a moment.', 'relywp-store-credit-wallet' ), 'error' );
		return;
	}
	$locked = ( 'locked' === $lock );

	// Cold-cache re-read and flag re-check inside the lock.
	sscp_refresh_order_cache( $order_id );
	$order = wc_get_order( $order_id );
	if ( ! $order || ! $order->get_meta( '_sscp_credit_redeemed_restored' ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$reserved  = sscp_order_redeemed_credit_unreturned( $order );
	$user_id   = $order->get_user_id();

	$ok = false;
	if ( $reserved > 0 && $user_id ) {
		$ok = sscp_deduct_balance_if_available(
			$user_id,
			$reserved,
			'spend',
			sprintf(
				/* translators: %s: order number */
				__( 'Store credit re-reserved for order #%s', 'relywp-store-credit-wallet' ),
				$order->get_order_number()
			),
			array( 'order_id' => $order_id )
		);
	}

	if ( $ok ) {
		$order->delete_meta_data( '_sscp_credit_redeemed_restored' );
		$order->save();

		// The original hold-release action was consumed as a no-op while the
		// credit sat restored, so the re-reserved credit needs a fresh one -
		// otherwise a second decline leaves it held on a failed order with no
		// automatic way back.
		sscp_schedule_order_credit_hold_release( $order_id, $order );

		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	// The deduction can refuse for two reasons: the balance really is short, or
	// its lock was contended by an unrelated writer. Only the former warrants
	// destroying the discount - a transient busy signal just blocks this
	// attempt and lets a retry succeed.
	if ( $reserved > 0 && $user_id && sscp_get_balance_raw( $user_id ) >= $reserved ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		wc_add_notice( __( 'Your account is busy processing another credit change. Please try again in a moment.', 'relywp-store-credit-wallet' ), 'error' );
		return;
	}

	// The balance no longer covers the discount (spent elsewhere since the
	// failure). Remove the unfunded discount and stop this payment attempt.
	$fee_removed = sscp_remove_credit_fee_items( $order );

	$order->update_meta_data( '_sscp_credit_redeemed', 0 );
	$order->update_meta_data( '_sscp_credit_redeemed_breakdown', array( 'account' => 0 ) );
	// Nothing is left to re-reserve: clear the flag so retries and the settle
	// backstop do not re-enter this path (and re-note) on every attempt.
	$order->delete_meta_data( '_sscp_credit_redeemed_restored' );
	$order->add_order_note( __( 'The store credit discount was removed: the credit was returned when payment failed and the balance no longer covers it.', 'relywp-store-credit-wallet' ) );

	if ( $fee_removed ) {
		$order->calculate_totals( true );
	} else {
		$order->save();
	}

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}

	wc_add_notice( __( 'Your store credit is no longer available, so its discount was removed and the order total has been updated. Please review the new total before paying.', 'relywp-store-credit-wallet' ), 'error' );
}
add_action( 'woocommerce_before_pay_action', 'sscp_repay_restored_credit_before_pay', 10, 1 );

/**
 * Backstop: settle restored credit on any payment path that skipped the pay page.
 *
 * A Store API pay flow, a gateway IPN flipping failed straight to paid, or an
 * admin manually marking the order paid all bypass woocommerce_before_pay_action.
 * The discount stood on the order, so the restored credit is taken back here -
 * capped at what the balance still holds, with any gap flagged for the merchant
 * exactly like a concurrent-redemption shortfall.
 *
 * @param int $order_id Order ID.
 */
function sscp_settle_restored_credit_on_paid( $order_id ) {
	$order_id = $order_id instanceof WC_Order ? $order_id->get_id() : absint( $order_id );

	// Fast pre-check before the lock.
	$order = wc_get_order( $order_id );
	if ( ! $order || ! $order->get_meta( '_sscp_credit_redeemed_restored' ) ) {
		return;
	}

	// Duplicate paid-status callbacks (the usual gateway/IPN behaviour) must not
	// both observe the restored flag and settle twice. Same lock as the restore
	// and re-reservation paths, so none of the three can interleave.
	$lock_key = 'order_credit_restore_' . $order_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	// Cold-cache re-read and flag re-check inside the lock.
	sscp_refresh_order_cache( $order_id );
	$order = wc_get_order( $order_id );
	if ( ! $order || ! $order->get_meta( '_sscp_credit_redeemed_restored' ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$reserved  = sscp_order_redeemed_credit_unreturned( $order );
	$user_id   = $order->get_user_id();

	if ( $reserved <= 0 || ! $user_id ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$taken = sscp_deduct_credit_capped(
		$user_id,
		$reserved,
		'spend',
		sprintf(
			/* translators: %s: order number */
			__( 'Store credit re-reserved for order #%s', 'relywp-store-credit-wallet' ),
			$order->get_order_number()
		),
		array( 'order_id' => $order_id )
	);

	$order->delete_meta_data( '_sscp_credit_redeemed_restored' );

	$shortfall = round( $reserved - $taken, 4 );
	if ( $shortfall > 0.0001 ) {
		// Record only what was actually taken back, as the capture does, so a later
		// cancel or refund returns that and no more. The shortfall adds to any
		// recorded at capture, keeping sscp_order_redeemed_credit_rate() exact.
		$breakdown            = $order->get_meta( '_sscp_credit_redeemed_breakdown' );
		$breakdown            = is_array( $breakdown ) ? $breakdown : array();
		$breakdown['account'] = round( (float) $order->get_meta( '_sscp_credit_redeemed_returned' ) + $taken, 4 );

		$order->update_meta_data( '_sscp_credit_redeemed_breakdown', $breakdown );
		$order->update_meta_data( '_sscp_credit_redeemed', $breakdown['account'] );
		$order->update_meta_data( '_sscp_credit_redeemed_shortfall', round( (float) $order->get_meta( '_sscp_credit_redeemed_shortfall' ) + $shortfall, 4 ) );
		$order->add_order_note( sprintf(
			/* translators: %s: formatted store credit amount */
			__( 'Store credit redemption shortfall of %s: the order was paid with its credit discount in place, but the restored credit had partly been spent elsewhere. Please review.', 'relywp-store-credit-wallet' ),
			wp_strip_all_tags( sscp_format_credit( $shortfall ) )
		) );
	}

	$order->save();

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
add_action( 'woocommerce_payment_complete', 'sscp_settle_restored_credit_on_paid', 20, 1 );
add_action( 'woocommerce_order_status_on-hold', 'sscp_settle_restored_credit_on_paid', 20, 1 );
add_action( 'woocommerce_order_status_processing', 'sscp_settle_restored_credit_on_paid', 20, 1 );
add_action( 'woocommerce_order_status_completed', 'sscp_settle_restored_credit_on_paid', 20, 1 );

/**
 * Whether an order fee line is the store credit redemption discount.
 *
 * Lines written since fee items were tagged carry `_sscp_credit_fee`; older ones
 * are recognised by the configured label, as everywhere else in the plugin.
 *
 * @param WC_Order_Item_Fee $item Fee line.
 * @return bool
 */
function sscp_is_credit_fee_item( $item ) {
	if ( ! $item instanceof WC_Order_Item_Fee || (float) $item->get_total() >= 0 ) {
		return false;
	}

	return (bool) $item->get_meta( '_sscp_credit_fee' ) || $item->get_name() === sscp_get_credit_fee_label();
}

/**
 * Tag the redemption discount fee line as it is written to an order.
 *
 * Lets later code recognise the line even if the credit label is renamed in
 * the meantime.
 *
 * @param WC_Order_Item_Fee $item    Fee line being created.
 * @param string            $fee_key Cart fee key.
 * @param object            $fee     Cart fee.
 */
function sscp_tag_credit_fee_item( $item, $fee_key, $fee ) {
	if ( isset( $fee->name ) && $fee->name === sscp_get_credit_fee_label() && (float) $fee->amount < 0 ) {
		$item->add_meta_data( '_sscp_credit_fee', 1, true );
	}
}
add_action( 'woocommerce_checkout_create_order_fee_item', 'sscp_tag_credit_fee_item', 10, 3 );

/**
 * Remove every store credit discount line from an order object.
 *
 * Only changes the object; the caller decides whether to recalculate and save.
 *
 * @param WC_Order $order Order.
 * @return bool Whether any line was removed.
 */
function sscp_remove_credit_fee_items( $order ) {
	$removed = false;

	foreach ( $order->get_items( 'fee' ) as $item_id => $fee_item ) {
		if ( sscp_is_credit_fee_item( $fee_item ) ) {
			$order->remove_item( $item_id );
			$removed = true;
		}
	}

	return $removed;
}

/**
 * Unwind an unpaid order's store credit redemption.
 *
 * Returns any credit still held by the order to the balance and clears the
 * redemption records, so the order can capture credit afresh (or be paid in
 * full). Used when an unpaid order is about to be rebuilt from the cart - a
 * retried checkout, or a subscription renewal being paid through the cart - and
 * when an unpaid renewal is abandoned.
 *
 * @param WC_Order $order     Order.
 * @param bool     $strip_fee Also remove the discount line and recalculate. Pass
 *                            false when the order's lines are about to be rebuilt
 *                            from the cart anyway.
 * @param string   $note      Credit history note. A default is used when empty.
 * @return float Credit returned to the balance (base currency).
 */
function sscp_release_order_redemption( $order, $strip_fee = false, $note = '' ) {
	if ( ! $order instanceof WC_Order ) {
		return 0.0;
	}

	$order_id = $order->get_id();

	// Same lock as the restore, re-reservation and settle paths.
	$lock_key = 'order_credit_restore_' . $order_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return 0.0;
	}
	$locked = ( 'locked' === $lock );

	sscp_refresh_order_cache( $order_id );
	$order = wc_get_order( $order_id );

	// Only unpaid orders are ever unwound; a paid order has spent its credit.
	if ( ! $order || ! $order->get_meta( '_sscp_credit_redeemed_deducted' ) || ! $order->has_status( array( 'pending', 'failed', 'checkout-draft' ) ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return 0.0;
	}

	$breakdown = $order->get_meta( '_sscp_credit_redeemed_breakdown' );
	$held      = ( is_array( $breakdown ) && ! empty( $breakdown['account'] ) && ! $order->get_meta( '_sscp_credit_redeemed_restored' ) )
		? min( sscp_order_redeemed_credit_unreturned( $order ), sscp_order_credit_spent_in_ledger( $order_id ) )
		: 0.0;
	$user_id   = $order->get_user_id();

	if ( $held > 0 && $user_id ) {
		if ( '' === $note ) {
			/* translators: %s: order number */
			$note = sprintf( __( 'Store credit returned from unpaid order #%s', 'relywp-store-credit-wallet' ), $order->get_order_number() );
		}

		// The customer has not lost anything - the credit is simply back in their
		// wallet to use again - so this is not something to email them about.
		sscp_credit_emails_suppressed( true );
		sscp_add_credit( $user_id, $held, $note, array( 'type' => 'refund', 'order_id' => $order_id ) );
		sscp_credit_emails_suppressed( false );
	} else {
		$held = 0.0;
	}

	$order->delete_meta_data( '_sscp_credit_redeemed_deducted' );
	$order->delete_meta_data( '_sscp_credit_redeemed_restored' );
	$order->delete_meta_data( '_sscp_credit_redeemed_shortfall' );
	$order->delete_meta_data( '_sscp_credit_redeemed' );
	$order->delete_meta_data( '_sscp_credit_redeemed_breakdown' );
	// Returns made against this redemption go with it, or a re-captured order
	// would subtract them from credit it has only just taken.
	$order->delete_meta_data( '_sscp_credit_redeemed_returned' );
	$order->delete_meta_data( '_sscp_redeemed_return_map' );

	if ( $held > 0 ) {
		$order->add_order_note( sprintf(
			/* translators: %s: formatted store credit amount */
			__( '%s of store credit held by this unpaid order was returned to the customer.', 'relywp-store-credit-wallet' ),
			wp_strip_all_tags( sscp_format_credit( $held ) )
		) );
	}

	/**
	 * Fires after an unpaid order's store credit redemption has been unwound.
	 *
	 * @param WC_Order $order Order (not yet saved).
	 * @param float    $held  Credit returned to the balance (base currency).
	 */
	do_action( 'sscp_order_redemption_released', $order, $held );

	if ( $strip_fee && sscp_remove_credit_fee_items( $order ) ) {
		// Rebuild the tax lines from the remaining items rather than re-rating the
		// order, so nothing but the removed discount changes.
		$order->update_taxes();
		$order->calculate_totals( false );
	} else {
		$order->save();
	}

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}

	return $held;
}

/**
 * Unwind the previous redemption when the classic checkout resumes an unpaid order.
 *
 * WooCommerce reuses a pending or failed order from the session (a retried
 * checkout, or a subscription renewal being paid through the cart) and rebuilds
 * its lines from the cart. The old discount line goes with them, but the credit
 * it held and the "already captured" marker would stay: the credit would be
 * stranded and the new selection never captured. Releasing here lets the capture
 * that follows record exactly what this attempt applies.
 *
 * @param int $order_id Order being resumed.
 */
function sscp_release_redemption_on_resume( $order_id ) {
	$order = wc_get_order( absint( $order_id ) );

	if ( $order && $order->get_meta( '_sscp_credit_redeemed_deducted' ) ) {
		sscp_release_order_redemption( $order, false );
	}
}
add_action( 'woocommerce_resume_order', 'sscp_release_redemption_on_resume', 5 );

/**
 * Block checkout equivalent of sscp_release_redemption_on_resume().
 *
 * The Store API rebuilds a reused order's lines from the cart before this action
 * fires, so only the balance and markers need unwinding - the fee lines on the
 * order now belong to this attempt and must be left alone.
 *
 * Runs when the order is placed, just ahead of the capture at priority 20. The
 * Store API also rebuilds a reused order every time the checkout block loads or
 * updates (woocommerce_store_api_checkout_update_order_meta), and unwinding
 * there would return the credit while the discount line stays on an order that
 * can still be paid from its pay page.
 *
 * @param WC_Order $order Order being placed.
 */
function sscp_release_redemption_on_store_api_update( $order ) {
	if ( $order instanceof WC_Order && $order->get_meta( '_sscp_credit_redeemed_deducted' ) ) {
		sscp_release_order_redemption( $order, false );
	}
}
add_action( 'woocommerce_store_api_checkout_order_processed', 'sscp_release_redemption_on_store_api_update', 5 );

/**
 * The HTTP method of the Store API checkout request being handled, if any.
 *
 * @param string|null $method Optional. Method to record for this request.
 * @return string Upper-case method, or '' outside a Store API checkout request.
 */
function sscp_store_api_checkout_method( $method = null ) {
	static $current = '';

	if ( null !== $method ) {
		$current = strtoupper( (string) $method );
	}

	return $current;
}

/**
 * Record the method of each Store API checkout request as it is dispatched.
 *
 * Read from the dispatched request itself, so a checkout request inside a Store
 * API batch is seen with its own method rather than the batch's POST.
 *
 * @param mixed           $response Response so far (passed through).
 * @param array           $handler  Route handler.
 * @param WP_REST_Request $request  Request.
 * @return mixed
 */
function sscp_note_store_api_checkout_method( $response, $handler, $request ) {
	if ( $request instanceof WP_REST_Request && preg_match( '#^/wc/store(/v\d+)?/checkout/?$#', $request->get_route() ) ) {
		sscp_store_api_checkout_method( $request->get_method() );
	}

	return $response;
}
add_filter( 'rest_request_before_callbacks', 'sscp_note_store_api_checkout_method', 10, 3 );

/**
 * Keep a reused unpaid order consistent when the block checkout rebuilds it.
 *
 * Loading or updating the block checkout rebuilds a reused pending or failed
 * order's lines from the cart and saves it. For an ordinary order the cart has to
 * match the order for it to be reused, so nothing changes. WooCommerce
 * Subscriptions forces the reuse of renewal orders, though, so the rebuilt credit
 * discount can differ from the credit the order's records say it took:
 *
 * - a discount line no credit was taken for (credit carried over to the cart
 *   was pre-selected), which a payment retry would then charge net of; or
 * - a discount line gone while the order still holds, or restored, its credit,
 *   so paying the full total would also cost the customer that credit.
 *
 * Either way the order is returned to a clean, full-price state: any credit it
 * holds goes back to the balance and the discount line is removed. Placing the
 * order (the POST) rebuilds it from the cart again, and the capture then records
 * exactly what that attempt applies. An order whose discount matches its records
 * is left alone, with its credit still held.
 *
 * Only placing the order is skipped. That always comes through the REST server,
 * so its POST is recorded; the page-load rebuild does not (the checkout block
 * preloads the route by calling it directly), so it reads as no method at all.
 *
 * @param WC_Order $order Order the Store API just rebuilt.
 */
function sscp_reconcile_rebuilt_store_api_order( $order ) {
	if ( ! $order instanceof WC_Order || 'POST' === sscp_store_api_checkout_method() || ! $order->has_status( array( 'pending', 'failed' ) ) ) {
		return;
	}

	$breakdown = $order->get_meta( '_sscp_credit_redeemed_breakdown' );
	$deducted  = (bool) $order->get_meta( '_sscp_credit_redeemed_deducted' );
	$expected  = ( $deducted && is_array( $breakdown ) && ! empty( $breakdown['account'] ) ) ? (float) $breakdown['account'] : 0.0;
	$applied   = sscp_get_order_applied_credit_base( $order );

	if ( abs( $applied - $expected ) < 0.01 ) {
		return;
	}

	if ( $deducted ) {
		sscp_release_order_redemption( $order, true );

		// Another request held the order's lock, so nothing was released: leave
		// the order as it is rather than drop the record of the credit it holds.
		sscp_refresh_order_cache( $order->get_id() );
		$fresh = wc_get_order( $order->get_id() );
		if ( ! $fresh || $fresh->get_meta( '_sscp_credit_redeemed_deducted' ) ) {
			return;
		}

		// The release works on a fresh copy of the order, but the Store API saves
		// its own copy again later in the request (a PUT stores the posted
		// fields), so that copy must match or it would write the old state back.
		foreach ( array( '_sscp_credit_redeemed_deducted', '_sscp_credit_redeemed_restored', '_sscp_credit_redeemed_shortfall', '_sscp_credit_redeemed', '_sscp_credit_redeemed_breakdown', '_sscp_credit_redeemed_returned', '_sscp_redeemed_return_map' ) as $key ) {
			$order->delete_meta_data( $key );
		}
	}

	if ( sscp_remove_credit_fee_items( $order ) ) {
		$order->update_taxes();
		$order->calculate_totals( false );
	} else {
		$order->save();
	}
}
add_action( 'woocommerce_store_api_checkout_update_order_meta', 'sscp_reconcile_rebuilt_store_api_order', 20 );

/**
 * Return the credit held by an unpaid order that is trashed or deleted.
 *
 * Tidying up abandoned pending orders is routine, and the scheduled hold release
 * can only act on an order that still exists. Only unpaid orders are touched -
 * see sscp_release_order_redemption().
 *
 * @param int  $order_id  Order ID.
 * @param bool $strip_fee Whether to also remove the discount line (a trashed
 *                        order can be restored, so it must not keep an unfunded
 *                        discount).
 */
function sscp_release_redemption_on_removal( $order_id, $strip_fee = false ) {
	$order = wc_get_order( absint( $order_id ) );

	if ( $order && 'shop_order' === $order->get_type() && $order->get_meta( '_sscp_credit_redeemed_deducted' ) ) {
		sscp_release_order_redemption( $order, $strip_fee );
	}
}

/**
 * Trash handler for sscp_release_redemption_on_removal().
 *
 * @param int $order_id Order ID.
 */
function sscp_release_redemption_on_trash( $order_id ) {
	sscp_release_redemption_on_removal( $order_id, true );
}
add_action( 'woocommerce_before_trash_order', 'sscp_release_redemption_on_trash', 10, 1 );
add_action( 'woocommerce_before_delete_order', 'sscp_release_redemption_on_removal', 10, 1 );

/**
 * Legacy (posts table) order storage equivalent of the removal handlers above.
 *
 * @param int $post_id Post ID being trashed or deleted.
 */
function sscp_release_redemption_on_post_removal( $post_id ) {
	if ( 'shop_order' !== get_post_type( $post_id ) ) {
		return;
	}

	sscp_release_redemption_on_removal( $post_id, doing_action( 'wp_trash_post' ) );
}
add_action( 'wp_trash_post', 'sscp_release_redemption_on_post_removal', 10, 1 );
add_action( 'before_delete_post', 'sscp_release_redemption_on_post_removal', 10, 1 );

/**
 * Clear any stale selection that exceeds available credit when the cart loads.
 */
function sscp_validate_session_on_cart_load() {
	if ( is_admin() || ! is_user_logged_in() || ! function_exists( 'WC' ) || ! WC()->session ) {
		return;
	}

	$selection = sscp_get_redemption_session();
	if ( empty( $selection ) ) {
		return;
	}

	$user_id = get_current_user_id();
	$changed = false;

	// Drop a stale account selection outright if account credit has since been
	// disabled, so it can neither be applied nor deducted.
	if ( ! empty( $selection['account'] ) && ! sscp_account_credit_enabled() ) {
		unset( $selection['account'] );
		$changed = true;
	}

	// Validate account amount against current balance.
	if ( ! empty( $selection['account'] ) ) {
		$balance = sscp_get_balance( $user_id );
		if ( (float) $selection['account'] > $balance ) {
			$selection['account'] = $balance;
			$changed              = true;
		}
	}

	if ( $changed ) {
		sscp_set_redemption_session( $selection );
	}
}
add_action( 'woocommerce_before_calculate_totals', 'sscp_validate_session_on_cart_load', 5 );
