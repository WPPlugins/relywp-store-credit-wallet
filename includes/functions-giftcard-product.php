<?php
/**
 * Sell store credit / gift cards as catalog products.
 *
 * Lets a merchant flag any WooCommerce product (simple or variable) as a
 * "store credit" product from its Store Credit product-data tab. When the order
 * is paid the buyer - or a recipient they choose at checkout - receives store
 * credit, delivered either to an account balance or as a credit voucher.
 *
 * The credit value can equal the price paid, be a fixed amount, or be a
 * customer-entered amount ("choose your own value"). Recipients are always
 * delivered a voucher (they may not have an account), mirroring the gifting
 * feature. Crediting is idempotent and lock-guarded, exactly like the top-up
 * and gifting flows, so duplicate/near-simultaneous gateway callbacks cannot
 * award the same purchase twice.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* -------------------------------------------------------------------------
 * Availability + configuration helpers
 * ---------------------------------------------------------------------- */

/**
 * Whether selling store credit as catalog products is enabled and usable.
 *
 * @return bool
 */
function sscp_giftcard_products_enabled() {
	if ( ! sscp_option_enabled( 'enable_giftcard_products' ) ) {
		return false;
	}

	// At least one credit type must be enabled to deliver the purchase.
	return sscp_account_credit_enabled() || sscp_voucher_credit_enabled();
}

/**
 * Whether customers may send a store credit product to a recipient as a gift.
 *
 * Gifts are always delivered as vouchers, so voucher credit must be enabled.
 *
 * @return bool
 */
function sscp_giftcard_recipient_allowed() {
	return sscp_giftcard_products_enabled()
		&& sscp_option_enabled( 'giftcard_allow_recipient' )
		&& sscp_voucher_credit_enabled();
}

/**
 * The voucher expiry (in days) for vouchers issued from store credit products.
 *
 * 0 falls back to the global credit expiry setting (handled downstream by
 * sscp_calc_expiry_date()).
 *
 * @return int
 */
function sscp_giftcard_expiry_days() {
	return absint( sscp_get_option( 'giftcard_default_expiry_days' ) );
}

/**
 * Resolve the store credit product configuration for a product.
 *
 * Variations inherit the configuration from their parent product; the credit
 * value for "price" mode still uses the variation's own price.
 *
 * @param WC_Product|null $product Product object.
 * @return array { enabled, mode, amount, min, max, delivery }.
 */
function sscp_get_giftcard_product_config( $product ) {
	$config = array(
		'enabled'  => false,
		'mode'     => 'price',
		'amount'   => 0.0,
		'min'      => 0.0,
		'max'      => 0.0,
		'delivery' => 'default',
	);

	if ( ! $product instanceof WC_Product ) {
		return $config;
	}

	// Read the configuration from the parent product for variations.
	$source = $product;
	if ( $product->is_type( 'variation' ) ) {
		$parent = wc_get_product( $product->get_parent_id() );
		if ( $parent ) {
			$source = $parent;
		}
	}

	if ( 'yes' !== $source->get_meta( '_sscp_is_giftcard' ) ) {
		return $config;
	}

	$mode = $source->get_meta( '_sscp_giftcard_amount_mode' );
	$mode = in_array( $mode, array( 'price', 'fixed', 'custom' ), true ) ? $mode : 'price';

	// "Choose your own amount" only applies to simple products.
	if ( 'custom' === $mode && ! $product->is_type( 'simple' ) ) {
		$mode = 'price';
	}

	$delivery = $source->get_meta( '_sscp_giftcard_delivery' );
	$delivery = in_array( $delivery, array( 'default', 'account', 'voucher' ), true ) ? $delivery : 'default';

	$config['enabled']  = true;
	$config['mode']     = $mode;
	$config['amount']   = round( (float) $source->get_meta( '_sscp_giftcard_amount' ), 2 );
	$config['min']      = round( (float) $source->get_meta( '_sscp_giftcard_min' ), 2 );
	$config['max']      = round( (float) $source->get_meta( '_sscp_giftcard_max' ), 2 );
	$config['delivery'] = $delivery;

	/**
	 * Filter the resolved store credit product configuration.
	 *
	 * @param array      $config  Configuration.
	 * @param WC_Product $product Product.
	 */
	return apply_filters( 'sscp_giftcard_product_config', $config, $product );
}

/**
 * Convenience: whether a product is configured as a store credit product.
 *
 * @param WC_Product|null $product Product.
 * @return bool
 */
function sscp_product_is_giftcard( $product ) {
	$config = sscp_get_giftcard_product_config( $product );
	return ! empty( $config['enabled'] );
}

/**
 * Resolve the per-unit credit value a store credit product grants.
 *
 * @param WC_Product $product       Product (or variation) being purchased.
 * @param array      $config        Product configuration.
 * @param float      $custom_amount Customer-entered amount (custom mode).
 * @return float
 */
function sscp_giftcard_line_amount( $product, $config, $custom_amount = 0 ) {
	if ( 'custom' === $config['mode'] ) {
		return round( (float) $custom_amount, 2 );
	}

	if ( 'fixed' === $config['mode'] && $config['amount'] > 0 ) {
		return round( (float) $config['amount'], 2 );
	}

	// Price mode (default): the credit equals the product price paid.
	return round( (float) $product->get_price(), 2 );
}

/**
 * Resolve a delivery preference to a usable delivery method.
 *
 * Falls back gracefully to whichever credit type is enabled.
 *
 * @param string $pref account|voucher.
 * @return string account|voucher
 */
function sscp_giftcard_resolve_delivery( $pref ) {
	$pref = ( 'voucher' === $pref ) ? 'voucher' : 'account';

	if ( 'voucher' === $pref && sscp_voucher_credit_enabled() ) {
		return 'voucher';
	}
	if ( 'account' === $pref && sscp_account_credit_enabled() ) {
		return 'account';
	}
	if ( sscp_account_credit_enabled() ) {
		return 'account';
	}
	if ( sscp_voucher_credit_enabled() ) {
		return 'voucher';
	}

	return 'account';
}

/* -------------------------------------------------------------------------
 * Front-end: product page fields
 * ---------------------------------------------------------------------- */

/**
 * Render the store credit fields inside the add-to-cart form.
 */
function sscp_giftcard_product_form_fields() {
	global $product;

	if ( ! sscp_giftcard_products_enabled() || ! $product instanceof WC_Product ) {
		return;
	}

	$config = sscp_get_giftcard_product_config( $product );
	if ( ! $config['enabled'] ) {
		return;
	}

	$symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '';

	echo '<div class="sscp-giftcard-product-fields">';

	// Custom "choose your own amount" input.
	if ( 'custom' === $config['mode'] ) {
		$min = $config['min'];
		$max = $config['max'];

		// The amount is entered in the customer's active currency while the limits
		// are stored in the base currency; convert so the field bounds match.
		$min_display = ( $min > 0 ) ? round( sscp_mc_convert( $min ), 2 ) : $min;
		$max_display = ( $max > 0 ) ? round( sscp_mc_convert( $max ), 2 ) : $max;
		$default     = $min_display > 0 ? sscp_format_amount_input( $min_display ) : '';
		?>
		<div class="sscp-giftcard-field sscp-giftcard-amount">
			<label for="sscp-giftcard-amount"><?php esc_html_e( 'Amount', 'relywp-store-credit-wallet' ); ?></label>
			<div class="sscp-giftcard-amount-wrap">
				<?php if ( $symbol ) : ?><span class="sscp-giftcard-symbol"><?php echo esc_html( $symbol ); ?></span><?php endif; ?>
				<input type="number" id="sscp-giftcard-amount" name="sscp_giftcard_amount"
					value="<?php echo esc_attr( $default ); ?>"
					step="0.01" min="<?php echo esc_attr( $min_display > 0 ? $min_display : '0.01' ); ?>"
					<?php echo $max_display > 0 ? 'max="' . esc_attr( $max_display ) . '"' : ''; ?> required />
			</div>
			<?php if ( $min > 0 || $max > 0 ) : ?>
				<small class="sscp-giftcard-hint">
					<?php
					if ( $min > 0 && $max > 0 ) {
						/* translators: 1: minimum amount, 2: maximum amount */
						echo esc_html( sprintf( __( 'Between %1$s and %2$s.', 'relywp-store-credit-wallet' ), sscp_format_credit_plain( $min ), sscp_format_credit_plain( $max ) ) );
					} elseif ( $min > 0 ) {
						/* translators: %s: minimum amount */
						echo esc_html( sprintf( __( 'Minimum %s.', 'relywp-store-credit-wallet' ), sscp_format_credit_plain( $min ) ) );
					} else {
						/* translators: %s: maximum amount */
						echo esc_html( sprintf( __( 'Maximum %s.', 'relywp-store-credit-wallet' ), sscp_format_credit_plain( $max ) ) );
					}
					?>
				</small>
			<?php endif; ?>
		</div>
		<?php
	}

	// Optional "send as a gift" recipient fields.
	if ( sscp_giftcard_recipient_allowed() ) {
		$toggle_label = sscp_get_option( 'giftcard_gift_toggle_label' );
		$toggle_label = $toggle_label ? $toggle_label : __( 'Send as a gift to someone else', 'relywp-store-credit-wallet' );
		$heading      = sscp_get_option( 'giftcard_recipient_heading' );
		$heading      = $heading ? $heading : __( 'Gift details', 'relywp-store-credit-wallet' );
		$allow_msg    = sscp_option_enabled( 'giftcard_allow_message' );
		?>
		<div class="sscp-giftcard-field sscp-giftcard-gift-toggle">
			<label>
				<input type="checkbox" id="sscp-giftcard-is-gift" name="sscp_giftcard_is_gift" value="1" />
				<?php echo esc_html( $toggle_label ); ?>
			</label>
		</div>
		<div class="sscp-giftcard-recipient sscp-giftcard-hidden" id="sscp-giftcard-recipient">
			<p class="sscp-giftcard-recipient-heading"><?php echo esc_html( $heading ); ?></p>
			<div class="sscp-giftcard-field">
				<label for="sscp-giftcard-recipient-email"><?php esc_html_e( "Recipient's email", 'relywp-store-credit-wallet' ); ?></label>
				<input type="email" id="sscp-giftcard-recipient-email" name="sscp_giftcard_recipient" placeholder="<?php esc_attr_e( 'name@example.com', 'relywp-store-credit-wallet' ); ?>" />
			</div>
			<div class="sscp-giftcard-field">
				<label for="sscp-giftcard-sender"><?php esc_html_e( 'Your name (optional)', 'relywp-store-credit-wallet' ); ?></label>
				<input type="text" id="sscp-giftcard-sender" name="sscp_giftcard_sender" maxlength="80" />
			</div>
			<?php if ( $allow_msg ) : ?>
				<div class="sscp-giftcard-field">
					<label for="sscp-giftcard-message"><?php esc_html_e( 'Personal message (optional)', 'relywp-store-credit-wallet' ); ?></label>
					<textarea id="sscp-giftcard-message" name="sscp_giftcard_message" rows="2" maxlength="300"></textarea>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	echo '</div>';
}
add_action( 'woocommerce_before_add_to_cart_button', 'sscp_giftcard_product_form_fields' );

/**
 * Load assets for the store credit fields on a single product page.
 *
 * The shared frontend stylesheet is only enqueued on cart/checkout/account, so
 * ensure it is present on gift-card products too. The recipient toggle script is
 * only needed when the "send as a gift" fields are rendered.
 */
function sscp_giftcard_frontend_assets() {
	if ( ! function_exists( 'is_product' ) || ! is_product() || ! sscp_giftcard_products_enabled() ) {
		return;
	}

	global $post;
	$product = ( $post instanceof WP_Post ) ? wc_get_product( $post->ID ) : null;
	if ( ! sscp_product_is_giftcard( $product ) ) {
		return;
	}

	if ( ! wp_style_is( 'sscp-store-credit', 'enqueued' ) ) {
		wp_enqueue_style( 'sscp-store-credit', SSCP_PLUGIN_URL . 'assets/css/store-credit.css', array(), SSCP_VERSION );
	}

	if ( sscp_giftcard_recipient_allowed() ) {
		wp_enqueue_script(
			'sscp-giftcard-product',
			SSCP_PLUGIN_URL . 'assets/js/giftcard-product.js',
			array(),
			SSCP_VERSION,
			true
		);
	}
}
add_action( 'wp_enqueue_scripts', 'sscp_giftcard_frontend_assets', 20 );

/**
 * Send custom-amount store credit products to their product page from listings,
 * since the amount must be chosen there (like variable products).
 *
 * @param string     $html    Add-to-cart link HTML.
 * @param WC_Product $product Product.
 * @return string
 */
function sscp_giftcard_loop_add_to_cart_link( $html, $product ) {
	if ( ! sscp_giftcard_products_enabled() || ! $product instanceof WC_Product ) {
		return $html;
	}

	$config = sscp_get_giftcard_product_config( $product );
	if ( $config['enabled'] && 'custom' === $config['mode'] ) {
		return sprintf(
			'<a href="%s" class="button %s">%s</a>',
			esc_url( $product->get_permalink() ),
			esc_attr( 'product_type_' . $product->get_type() ),
			esc_html__( 'Choose amount', 'relywp-store-credit-wallet' )
		);
	}

	return $html;
}
add_filter( 'woocommerce_loop_add_to_cart_link', 'sscp_giftcard_loop_add_to_cart_link', 10, 2 );

/**
 * Custom-amount store credit products have a dynamic price, so make them
 * purchasable even when no base price is set.
 *
 * @param bool       $purchasable Whether the product is purchasable.
 * @param WC_Product $product     Product.
 * @return bool
 */
function sscp_giftcard_is_purchasable( $purchasable, $product ) {
	if ( $purchasable || ! sscp_giftcard_products_enabled() || ! $product instanceof WC_Product ) {
		return $purchasable;
	}

	$config = sscp_get_giftcard_product_config( $product );
	if ( $config['enabled'] && 'custom' === $config['mode'] ) {
		return true;
	}

	return $purchasable;
}
add_filter( 'woocommerce_is_purchasable', 'sscp_giftcard_is_purchasable', 10, 2 );

/**
 * Show a friendly price label for custom-amount store credit products.
 *
 * @param string     $html    Price HTML.
 * @param WC_Product $product Product.
 * @return string
 */
function sscp_giftcard_price_html( $html, $product ) {
	if ( ! sscp_giftcard_products_enabled() || ! $product instanceof WC_Product ) {
		return $html;
	}

	$config = sscp_get_giftcard_product_config( $product );
	if ( $config['enabled'] && 'custom' === $config['mode'] ) {
		if ( $config['min'] > 0 ) {
			/* translators: %s: minimum amount */
			return sprintf( esc_html__( 'From %s', 'relywp-store-credit-wallet' ), wp_kses_post( sscp_format_credit( $config['min'] ) ) );
		}
		return esc_html__( 'Choose an amount', 'relywp-store-credit-wallet' );
	}

	return $html;
}
add_filter( 'woocommerce_get_price_html', 'sscp_giftcard_price_html', 10, 2 );

/* -------------------------------------------------------------------------
 * Cart: validation, item data, pricing, display
 * ---------------------------------------------------------------------- */

/**
 * Validate the store credit fields when adding to the cart.
 *
 * @param bool $passed     Whether validation passed.
 * @param int  $product_id Product ID.
 * @param int  $quantity   Quantity.
 * @return bool
 */
function sscp_giftcard_validate_add_to_cart( $passed, $product_id, $quantity ) {
	if ( ! $passed || ! sscp_giftcard_products_enabled() ) {
		return $passed;
	}

	$config = sscp_get_giftcard_product_config( wc_get_product( $product_id ) );
	if ( ! $config['enabled'] ) {
		return $passed;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Standard WooCommerce add-to-cart form (no plugin nonce); values are sanitized.
	if ( 'custom' === $config['mode'] ) {
		$amount    = isset( $_POST['sscp_giftcard_amount'] ) ? round( (float) sanitize_text_field( wp_unslash( $_POST['sscp_giftcard_amount'] ) ), 2 ) : 0;
		$min       = $config['min'];
		$max       = $config['max'];
		$min_check = ( $min > 0 ) ? round( sscp_mc_convert( $min ), 2 ) : $min;
		$max_check = ( $max > 0 ) ? round( sscp_mc_convert( $max ), 2 ) : $max;

		if ( $amount <= 0 || ( $min_check > 0 && $amount < $min_check ) || ( $max_check > 0 && $amount > $max_check ) ) {
			wc_add_notice( __( 'Please enter a valid store credit amount.', 'relywp-store-credit-wallet' ), 'error' );
			return false;
		}
	}

	if ( sscp_giftcard_recipient_allowed() && ! empty( $_POST['sscp_giftcard_is_gift'] ) ) {
		$recipient = isset( $_POST['sscp_giftcard_recipient'] ) ? sanitize_email( wp_unslash( $_POST['sscp_giftcard_recipient'] ) ) : '';
		if ( ! is_email( $recipient ) ) {
			wc_add_notice( __( 'Please enter a valid recipient email address for your gift.', 'relywp-store-credit-wallet' ), 'error' );
			return false;
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	return $passed;
}
add_filter( 'woocommerce_add_to_cart_validation', 'sscp_giftcard_validate_add_to_cart', 10, 3 );

/**
 * Capture the store credit selections into the cart item data.
 *
 * @param array $cart_item_data Cart item data.
 * @param int   $product_id     Product ID.
 * @param int   $variation_id   Variation ID.
 * @return array
 */
function sscp_giftcard_add_cart_item_data( $cart_item_data, $product_id, $variation_id ) {
	if ( ! sscp_giftcard_products_enabled() ) {
		return $cart_item_data;
	}

	$config = sscp_get_giftcard_product_config( wc_get_product( $product_id ) );
	if ( ! $config['enabled'] ) {
		return $cart_item_data;
	}

	$cart_item_data['sscp_giftcard'] = true;
	$unique                          = false;

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Standard WooCommerce add-to-cart form; values are sanitized.
	if ( 'custom' === $config['mode'] && isset( $_POST['sscp_giftcard_amount'] ) ) {
		$cart_item_data['sscp_giftcard_custom'] = round( (float) sanitize_text_field( wp_unslash( $_POST['sscp_giftcard_amount'] ) ), 2 );
		$unique                                 = true;
	}

	if ( sscp_giftcard_recipient_allowed() && ! empty( $_POST['sscp_giftcard_is_gift'] ) ) {
		$recipient = isset( $_POST['sscp_giftcard_recipient'] ) ? sanitize_email( wp_unslash( $_POST['sscp_giftcard_recipient'] ) ) : '';
		if ( is_email( $recipient ) ) {
			$cart_item_data['sscp_giftcard_recipient'] = $recipient;

			if ( ! empty( $_POST['sscp_giftcard_sender'] ) ) {
				$cart_item_data['sscp_giftcard_sender'] = sanitize_text_field( wp_unslash( $_POST['sscp_giftcard_sender'] ) );
			}
			if ( sscp_option_enabled( 'giftcard_allow_message' ) && ! empty( $_POST['sscp_giftcard_message'] ) ) {
				$cart_item_data['sscp_giftcard_message'] = sanitize_textarea_field( wp_unslash( $_POST['sscp_giftcard_message'] ) );
			}
			$unique = true;
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	// Keep gift / custom lines separate so they never merge with other items.
	if ( $unique ) {
		$cart_item_data['sscp_giftcard_key'] = md5( microtime() . wp_rand() );
	}

	return $cart_item_data;
}
add_filter( 'woocommerce_add_cart_item_data', 'sscp_giftcard_add_cart_item_data', 10, 3 );

/**
 * Apply the customer-entered amount as the price for custom store credit items.
 *
 * @param WC_Cart $cart Cart object.
 */
function sscp_giftcard_set_cart_price( $cart ) {
	if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
		return;
	}
	if ( ! $cart || ! is_object( $cart ) ) {
		return;
	}

	foreach ( $cart->get_cart() as $cart_item ) {
		if ( ! empty( $cart_item['sscp_giftcard'] ) && isset( $cart_item['sscp_giftcard_custom'], $cart_item['data'] ) ) {
			$amount = (float) $cart_item['sscp_giftcard_custom'];
			if ( $amount > 0 ) {
				$cart_item['data']->set_price( $amount );
			}
		}
	}
}
add_action( 'woocommerce_before_calculate_totals', 'sscp_giftcard_set_cart_price', 20, 1 );

/**
 * Show the credit value and recipient in cart / checkout.
 *
 * @param array $item_data Item data.
 * @param array $cart_item Cart item.
 * @return array
 */
function sscp_giftcard_cart_item_data( $item_data, $cart_item ) {
	if ( empty( $cart_item['sscp_giftcard'] ) ) {
		return $item_data;
	}

	if ( isset( $cart_item['sscp_giftcard_custom'] ) && (float) $cart_item['sscp_giftcard_custom'] > 0 ) {
		$item_data[] = array(
			'key'   => __( 'Credit amount', 'relywp-store-credit-wallet' ),
			'value' => wp_strip_all_tags( sscp_format_credit( (float) $cart_item['sscp_giftcard_custom'] ) ),
		);
	}

	if ( ! empty( $cart_item['sscp_giftcard_recipient'] ) ) {
		$item_data[] = array(
			'key'   => __( 'Gift to', 'relywp-store-credit-wallet' ),
			'value' => $cart_item['sscp_giftcard_recipient'],
		);
	}

	return $item_data;
}
add_filter( 'woocommerce_get_item_data', 'sscp_giftcard_cart_item_data', 10, 2 );

/**
 * Persist the store credit details onto the order line item.
 *
 * @param WC_Order_Item_Product $item          Order line item.
 * @param string                $cart_item_key Cart item key.
 * @param array                 $values        Cart item values.
 */
function sscp_giftcard_add_order_item_meta( $item, $cart_item_key, $values ) {
	if ( empty( $values['sscp_giftcard'] ) || empty( $values['data'] ) ) {
		return;
	}

	$product = $values['data'];
	$config  = sscp_get_giftcard_product_config( $product );
	if ( ! $config['enabled'] ) {
		return;
	}

	$custom = isset( $values['sscp_giftcard_custom'] ) ? (float) $values['sscp_giftcard_custom'] : 0;
	$unit   = sscp_giftcard_line_amount( $product, $config, $custom );
	if ( $unit <= 0 ) {
		return;
	}

	// Record the currency the credit value is denominated in so it can be
	// converted to base at award time. Fixed amounts are configured in the base
	// currency; price/custom amounts follow the active (display) currency.
	$currency = ( 'fixed' === $config['mode'] )
		? sscp_mc_get_base_currency()
		: sscp_mc_get_active_currency();

	$item->add_meta_data( '_sscp_giftcard', 1, true );
	$item->add_meta_data( '_sscp_giftcard_amount', $unit, true );
	$item->add_meta_data( '_sscp_giftcard_delivery', $config['delivery'], true );
	if ( $currency ) {
		$item->add_meta_data( '_sscp_giftcard_amount_currency', $currency, true );
	}

	$recipient = isset( $values['sscp_giftcard_recipient'] ) ? sanitize_email( $values['sscp_giftcard_recipient'] ) : '';
	if ( is_email( $recipient ) ) {
		$item->add_meta_data( '_sscp_giftcard_recipient', $recipient, true );
		if ( ! empty( $values['sscp_giftcard_sender'] ) ) {
			$item->add_meta_data( '_sscp_giftcard_sender', sanitize_text_field( $values['sscp_giftcard_sender'] ), true );
		}
		if ( ! empty( $values['sscp_giftcard_message'] ) ) {
			$item->add_meta_data( '_sscp_giftcard_message', sanitize_textarea_field( $values['sscp_giftcard_message'] ), true );
		}
	}

	// Visible meta for the order details / emails.
	$item->add_meta_data( __( 'Store credit value', 'relywp-store-credit-wallet' ), wp_strip_all_tags( sscp_format_credit( $unit ) ), true );
	if ( is_email( $recipient ) ) {
		$item->add_meta_data( __( 'Gift to', 'relywp-store-credit-wallet' ), $recipient, true );
	}
}
add_action( 'woocommerce_checkout_create_order_line_item', 'sscp_giftcard_add_order_item_meta', 10, 3 );

/* -------------------------------------------------------------------------
 * Voucher / email helpers
 * ---------------------------------------------------------------------- */

/**
 * Create a credit voucher addressed to a gift recipient and email them.
 *
 * @param float  $amount          Gift amount (base currency).
 * @param string $recipient_email Recipient email.
 * @param array  $args            sender_id|sender_name|message|order_id.
 * @return object|WP_Error Voucher row on success.
 */
function sscp_giftcard_create_recipient_voucher( $amount, $recipient_email, $args = array() ) {
	$amount          = round( (float) $amount, 2 );
	$recipient_email = sanitize_email( $recipient_email );

	if ( ! is_email( $recipient_email ) ) {
		return new WP_Error( 'sscp_giftcard_email', __( 'Invalid recipient email address.', 'relywp-store-credit-wallet' ) );
	}
	if ( $amount <= 0 ) {
		return new WP_Error( 'sscp_giftcard_amount', __( 'Invalid gift amount.', 'relywp-store-credit-wallet' ) );
	}

	$args = wp_parse_args( $args, array( 'sender_id' => 0, 'sender_name' => '', 'message' => '', 'order_id' => 0 ) );

	// Attach the voucher to the recipient's account when one exists.
	$recipient_user = get_user_by( 'email', $recipient_email );
	$recipient_id   = $recipient_user ? (int) $recipient_user->ID : 0;

	$sender_name = $args['sender_name'];
	if ( ! $sender_name && $args['sender_id'] ) {
		$sender      = get_userdata( $args['sender_id'] );
		$sender_name = $sender ? $sender->display_name : '';
	}

	$note = $sender_name
		/* translators: %s: sender name */
		? sprintf( __( 'Gift from %s', 'relywp-store-credit-wallet' ), $sender_name )
		: __( 'Gift store credit', 'relywp-store-credit-wallet' );

	// Source 'gift' suppresses the automatic voucher-issued email so the gift
	// email below is the only one the recipient receives.
	$voucher_id = sscp_create_voucher( array(
		'user_id'      => $recipient_id,
		'amount'       => $amount,
		'source'       => 'gift',
		'note'         => $note,
		'order_id'     => (int) $args['order_id'],
		'date_expires' => sscp_calc_expiry_date( sscp_giftcard_expiry_days() ),
	) );

	if ( is_wp_error( $voucher_id ) ) {
		return $voucher_id;
	}

	$voucher = sscp_get_voucher( $voucher_id );

	$replacements = sscp_email_build_replacements( array(
		'amount'       => $voucher->initial_amount,
		'voucher_code' => $voucher->code,
		'expiry'       => $voucher->date_expires,
		'sender_name'  => $sender_name ? $sender_name : __( 'Someone', 'relywp-store-credit-wallet' ),
		'gift_message' => $args['message'],
	) );
	sscp_email_send_template( 'gift', $recipient_email, $replacements );

	/**
	 * Fires after a store credit product gift voucher is created and emailed.
	 *
	 * @param object $voucher         Voucher row.
	 * @param string $recipient_email Recipient email.
	 * @param array  $args            Context.
	 */
	do_action( 'sscp_giftcard_gifted', $voucher, $recipient_email, $args );

	return $voucher;
}

/**
 * Issue a claimable voucher to a guest buyer's own email.
 *
 * Used when the buyer keeps the credit but has no customer account, so the
 * value is delivered as a voucher rather than lost.
 *
 * @param float  $amount Amount (base currency).
 * @param string $email  Buyer email.
 * @param array  $args   order_id|name.
 * @return object|WP_Error Voucher row on success.
 */
function sscp_giftcard_create_self_voucher( $amount, $email, $args = array() ) {
	$amount = round( (float) $amount, 2 );
	$email  = sanitize_email( $email );

	if ( ! is_email( $email ) ) {
		return new WP_Error( 'sscp_giftcard_email', __( 'Invalid email address.', 'relywp-store-credit-wallet' ) );
	}
	if ( $amount <= 0 ) {
		return new WP_Error( 'sscp_giftcard_amount', __( 'Invalid amount.', 'relywp-store-credit-wallet' ) );
	}

	$args    = wp_parse_args( $args, array( 'order_id' => 0, 'name' => '' ) );
	$user    = get_user_by( 'email', $email );
	$user_id = $user ? (int) $user->ID : 0;

	$voucher_id = sscp_create_voucher( array(
		'user_id'      => $user_id,
		'amount'       => $amount,
		'source'       => 'topup',
		'note'         => __( 'Store credit purchased', 'relywp-store-credit-wallet' ),
		'order_id'     => (int) $args['order_id'],
		'date_expires' => sscp_calc_expiry_date( sscp_giftcard_expiry_days() ),
	) );

	if ( is_wp_error( $voucher_id ) ) {
		return $voucher_id;
	}

	$voucher = sscp_get_voucher( $voucher_id );

	// When the voucher is not attached to an account, the automatic voucher
	// email does not fire - email the buyer their code directly.
	if ( ! $user_id ) {
		$replacements = sscp_email_build_replacements( array(
			'customer_name'  => $args['name'],
			'customer_email' => $email,
			'amount'         => $voucher->initial_amount,
			'voucher_code'   => $voucher->code,
			'expiry'         => $voucher->date_expires,
		) );
		sscp_email_send_template( 'voucher_created', $email, $replacements );
	}

	return $voucher;
}

/* -------------------------------------------------------------------------
 * Order processing: award + reverse
 * ---------------------------------------------------------------------- */

/**
 * Award the purchased store credit once the order is paid.
 *
 * @param int $order_id Order ID.
 */
function sscp_giftcard_process_order( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}

	// Idempotency guard. A reversed order is equally final: _sscp_giftcard_processed
	// is only set once every line is delivered, so a partially awarded order that was
	// reversed must be blocked by its own flag or a later paid callback would re-award.
	if ( $order->get_meta( '_sscp_giftcard_processed' ) || $order->get_meta( '_sscp_giftcard_reversed' ) ) {
		return;
	}

	// Serialise per order so duplicate/near-simultaneous payment callbacks
	// cannot award the same purchase twice. Contention IS such a duplicate
	// mid-award - skip, don't race it.
	$lock_key = 'order_giftcard_process_' . $order->get_id();
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	// Re-read and re-check inside the lock; also require the order to still be in
	// a paid state so an out-of-order cancel/refund callback cannot leave it
	// awarded-but-cancelled.
	sscp_refresh_order_cache( $order->get_id() );
	$order = wc_get_order( $order->get_id() );
	if ( ! $order || $order->get_meta( '_sscp_giftcard_processed' ) || $order->get_meta( '_sscp_giftcard_reversed' ) || ! $order->has_status( array( 'processing', 'completed' ) ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$buyer_id = $order->get_user_id();

	// Per-item delivery tracking (read and written inside the lock): lines already
	// delivered on an earlier run are recorded here, so a line whose voucher failed
	// can be retried on the next paid/completed transition without re-awarding its
	// siblings. _sscp_giftcard_processed is only set once every gift line is in the map.
	$awarded_map = $order->get_meta( '_sscp_giftcard_awarded_items' );
	$awarded_map = is_array( $awarded_map ) ? array_map( 'absint', array_values( $awarded_map ) ) : array();

	$awarded = $order->get_meta( '_sscp_giftcard_awarded' );
	$awarded = is_array( $awarded ) ? $awarded : array();

	$gift_item_ids = array();

	foreach ( $order->get_items() as $item ) {
		if ( ! $item->get_meta( '_sscp_giftcard' ) ) {
			continue;
		}

		$item_id         = (int) $item->get_id();
		$gift_item_ids[] = $item_id;

		// Already delivered on an earlier run; this run only retries failed lines.
		if ( in_array( $item_id, $awarded_map, true ) ) {
			continue;
		}

		$unit = (float) $item->get_meta( '_sscp_giftcard_amount' );
		if ( $unit <= 0 ) {
			$awarded_map[] = $item_id;
			continue;
		}

		// Scale the credit by the fraction of the line the customer actually paid, so
		// a coupon applied to the gift-card product cannot mint credit above what was
		// paid (an intentionally configured below-face-value price is preserved).
		$total = round( $unit * (int) $item->get_quantity() * sscp_order_item_paid_ratio( $item ), 2 );

		// Convert the credit value to the base currency balances/vouchers use.
		$currency = $item->get_meta( '_sscp_giftcard_amount_currency' );
		if ( $currency ) {
			$total = round( sscp_mc_convert_to_base( $total, $currency ), 2 );
		}

		if ( $total <= 0 ) {
			$awarded_map[] = $item_id;
			continue;
		}

		$recipient = sanitize_email( (string) $item->get_meta( '_sscp_giftcard_recipient' ) );

		/* -----------------------------------------------------------------
		 * Gift to someone else - always delivered as a voucher.
		 * -------------------------------------------------------------- */
		if ( is_email( $recipient ) ) {
			if ( ! sscp_voucher_credit_enabled() ) {
				$order->add_order_note( sprintf(
					/* translators: %s: recipient email */
					__( 'Store credit gift to %s could not be delivered because credit vouchers are disabled.', 'relywp-store-credit-wallet' ),
					$recipient
				) );
				// A disabled credit type is a configuration choice, not a transient
				// failure: the note records the drop and the line counts as handled
				// so later transitions do not repeat it.
				$awarded_map[] = $item_id;
				continue;
			}

			$voucher = sscp_giftcard_create_recipient_voucher( $total, $recipient, array(
				'sender_id'   => $buyer_id,
				'sender_name' => (string) $item->get_meta( '_sscp_giftcard_sender' ),
				'message'     => (string) $item->get_meta( '_sscp_giftcard_message' ),
				'order_id'    => $order->get_id(),
			) );

			if ( is_wp_error( $voucher ) ) {
				// Leave the line out of the awarded map so the next paid/completed
				// transition retries just this line.
				$order->add_order_note( sprintf(
					/* translators: 1: order line item name, 2: error message. */
					__( 'Store credit line "%1$s" could not be delivered: %2$s It will be retried the next time the order is marked paid or completed.', 'relywp-store-credit-wallet' ),
					$item->get_name(),
					$voucher->get_error_message()
				) );
				continue;
			}

			$awarded[]     = array( 'type' => 'voucher', 'voucher_id' => (int) $voucher->id, 'amount' => $total );
			$awarded_map[] = $item_id;
			continue;
		}

		/* -----------------------------------------------------------------
		 * Buyer keeps the credit.
		 * -------------------------------------------------------------- */
		$pref = $item->get_meta( '_sscp_giftcard_delivery' );
		$pref = $pref ? $pref : 'default';
		if ( 'default' === $pref ) {
			$pref = sscp_get_option( 'giftcard_default_delivery' );
		}
		$delivery = sscp_giftcard_resolve_delivery( $pref );

		$note = sprintf(
			/* translators: %s: order number */
			__( 'Store credit purchased on order #%s', 'relywp-store-credit-wallet' ),
			$order->get_order_number()
		);

		if ( $buyer_id ) {
			$result = sscp_award_credit( $buyer_id, $total, array(
				'note'     => $note,
				'source'   => 'topup',
				'order_id' => $order->get_id(),
				'delivery' => $delivery,
			) );

			if ( isset( $result['error'] ) && is_wp_error( $result['error'] ) ) {
				// Nothing was delivered: leave the line out of the awarded map so
				// the next paid/completed transition retries just this line.
				$order->add_order_note( sprintf(
					/* translators: 1: order line item name, 2: error message. */
					__( 'Store credit line "%1$s" could not be delivered: %2$s It will be retried the next time the order is marked paid or completed.', 'relywp-store-credit-wallet' ),
					$item->get_name(),
					$result['error']->get_error_message()
				) );
				continue;
			}

			$voucher_id = isset( $result['voucher_id'] ) ? (int) $result['voucher_id'] : 0;
			$awarded[]  = array(
				'type'       => $voucher_id ? 'voucher' : 'account',
				'voucher_id' => $voucher_id,
				// Record what was actually delivered so a reversal takes back no
				// more than the customer received.
				'amount'     => isset( $result['awarded'] ) ? (float) $result['awarded'] : $total,
				'user_id'    => $buyer_id,
			);
			$awarded_map[] = $item_id;
		} else {
			// Guest buyer: deliver as a claimable voucher to their billing email.
			if ( ! sscp_voucher_credit_enabled() ) {
				$order->add_order_note( __( 'Store credit purchase could not be delivered: the order has no customer account and credit vouchers are disabled.', 'relywp-store-credit-wallet' ) );
				$awarded_map[] = $item_id;
				continue;
			}

			$voucher = sscp_giftcard_create_self_voucher( $total, $order->get_billing_email(), array(
				'order_id' => $order->get_id(),
				'name'     => $order->get_billing_first_name(),
			) );

			if ( is_wp_error( $voucher ) ) {
				$order->add_order_note( sprintf(
					/* translators: 1: order line item name, 2: error message. */
					__( 'Store credit line "%1$s" could not be delivered: %2$s It will be retried the next time the order is marked paid or completed.', 'relywp-store-credit-wallet' ),
					$item->get_name(),
					$voucher->get_error_message()
				) );
				continue;
			}

			$awarded[]     = array( 'type' => 'voucher', 'voucher_id' => (int) $voucher->id, 'amount' => $total );
			$awarded_map[] = $item_id;
		}
	}

	if ( empty( $gift_item_ids ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$awarded_map = array_values( array_unique( $awarded_map ) );

	$order->update_meta_data( '_sscp_giftcard_awarded_items', $awarded_map );
	$order->update_meta_data( '_sscp_giftcard_awarded', $awarded );

	// Only mark the order fully processed when every gift line has been delivered
	// (or deliberately dropped with a note); otherwise the next status transition
	// retries the missing lines only.
	if ( ! array_diff( $gift_item_ids, $awarded_map ) ) {
		$order->update_meta_data( '_sscp_giftcard_processed', 1 );
	}

	$order->save();

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
// Award only once payment is actually captured. woocommerce_payment_complete fires
// when a gateway takes payment; it never fires for Cash on Delivery or other
// non-capturing methods, so a customer cannot receive spendable credit for an order
// they have not paid for. The completed hook still covers offline/manual fulfilment
// where the merchant marks the order complete after confirming payment.
add_action( 'woocommerce_payment_complete', 'sscp_giftcard_process_order', 20, 1 );
add_action( 'woocommerce_order_status_completed', 'sscp_giftcard_process_order', 20, 1 );

/**
 * Reverse the awarded store credit if the order is cancelled, refunded or fails.
 *
 * @param int $order_id Order ID.
 */
function sscp_giftcard_reverse_order( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}

	// A partially awarded order (a failed line means _sscp_giftcard_processed is
	// not yet set) still holds delivered credit to take back, so gate on the
	// awarded entries rather than the all-lines-done marker.
	if ( ( ! $order->get_meta( '_sscp_giftcard_processed' ) && ! $order->get_meta( '_sscp_giftcard_awarded' ) ) || $order->get_meta( '_sscp_giftcard_reversed' ) ) {
		return;
	}

	// Contention means a duplicate reversal is mid-flight - skip, don't race it.
	$lock_key = 'order_giftcard_reverse_' . $order->get_id();
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	// Cold-cache re-read so a just-finished duplicate's reversed marker is seen.
	sscp_refresh_order_cache( $order->get_id() );

	$order = wc_get_order( $order->get_id() );
	if ( ! $order || ( ! $order->get_meta( '_sscp_giftcard_processed' ) && ! $order->get_meta( '_sscp_giftcard_awarded' ) ) || $order->get_meta( '_sscp_giftcard_reversed' ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$awarded = $order->get_meta( '_sscp_giftcard_awarded' );

	if ( is_array( $awarded ) ) {
		$note = sprintf(
			/* translators: %s: order number */
			__( 'Store credit purchase reversed for order #%s', 'relywp-store-credit-wallet' ),
			$order->get_order_number()
		);

		foreach ( $awarded as $entry ) {
			if ( 'voucher' === $entry['type'] && ! empty( $entry['voucher_id'] ) ) {
				// Cancelling only recovers the unspent remainder. Whatever the holder
				// already spent is gone, so surface it instead of absorbing it - and
				// when the voucher went to the buyer's own account, hold it as a
				// clawback so it can still be recovered.
				$spent = sscp_voucher_spent_amount( (int) $entry['voucher_id'], isset( $entry['amount'] ) ? (float) $entry['amount'] : 0 );
				sscp_update_voucher_status( (int) $entry['voucher_id'], 'cancelled' );

				if ( $spent > 0.0001 ) {
					if ( ! empty( $entry['user_id'] ) ) {
						sscp_add_credit_debt( (int) $entry['user_id'], $spent );
					}
					$order->add_order_note( sprintf(
						/* translators: %s: formatted store credit amount */
						__( '%s of the purchased voucher had already been spent when the order was reversed and could not be recovered.', 'relywp-store-credit-wallet' ),
						wp_strip_all_tags( sscp_format_credit( $spent ) )
					) );
				}
			} elseif ( 'account' === $entry['type'] && ! empty( $entry['user_id'] ) && ! empty( $entry['amount'] ) ) {
				// Take back what the balance can cover and hold the rest as clawback
				// debt, rather than clamping at zero and absorbing the difference.
				sscp_reclaim_credit( (int) $entry['user_id'], (float) $entry['amount'], $note, $order );
			}
		}
	}

	// Once reversed we never re-award the same order even if a later/duplicate
	// "processing" callback arrives: the award handler treats _sscp_giftcard_reversed
	// as final (it cannot rely on _sscp_giftcard_processed, which stays unset when a
	// line had failed).
	$order->update_meta_data( '_sscp_giftcard_reversed', 1 );
	$order->save();

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
add_action( 'woocommerce_order_status_cancelled', 'sscp_giftcard_reverse_order', 20, 1 );
add_action( 'woocommerce_order_status_refunded', 'sscp_giftcard_reverse_order', 20, 1 );
add_action( 'woocommerce_order_status_failed', 'sscp_giftcard_reverse_order', 20, 1 );

/**
 * Keep gift-card purchase lines out of the order-side cashback earning base.
 *
 * Registered on the excluded-base filter rather than adjusting the earned
 * amount afterwards: base exclusion happens before conditional rules and the
 * cap, so it stays exact whatever the effective rate ends up being, and it
 * composes additively with the top-up and gift exclusions. Mirrors
 * sscp_giftcard_exclude_cart_cashback_base() for placed orders.
 *
 * @param float    $excluded Running excluded amount (order currency).
 * @param WC_Order $order    Order.
 * @return float
 */
function sscp_giftcard_exclude_order_cashback_base( $excluded, $order ) {
	// Merchants can choose to let purchasing store credit earn cashback.
	if ( ! sscp_option_enabled( 'earn_exclude_credit_purchases' ) ) {
		return $excluded;
	}

	if ( ! $order instanceof WC_Order ) {
		return $excluded;
	}

	foreach ( $order->get_items() as $item ) {
		if ( $item->get_meta( '_sscp_giftcard' ) ) {
			$excluded += (float) $item->get_total();
		}
	}

	return $excluded;
}
add_filter( 'sscp_order_cashback_excluded_base', 'sscp_giftcard_exclude_order_cashback_base', 10, 2 );

/**
 * Keep gift-card purchases out of the cart-side cashback preview base.
 *
 * Mirrors sscp_giftcard_exclude_order_cashback_base() for the live cart, so the "you'll
 * earn X" preview never counts money spent buying a store credit gift card.
 *
 * @param float   $excluded Running excluded amount (active currency).
 * @param WC_Cart $cart     Cart.
 * @return float
 */
function sscp_giftcard_exclude_cart_cashback_base( $excluded, $cart ) {
	if ( ! sscp_option_enabled( 'earn_exclude_credit_purchases' ) ) {
		return $excluded;
	}

	if ( ! $cart || ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
		return $excluded;
	}

	foreach ( $cart->get_cart() as $cart_item ) {
		if ( empty( $cart_item['sscp_giftcard'] ) ) {
			continue;
		}

		// Amount paid for the gift card. Prefer the calculated line total (matches the
		// order-side get_total()); fall back to the product price before totals run.
		if ( isset( $cart_item['line_total'] ) ) {
			$paid = (float) $cart_item['line_total'];
		} elseif ( isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) ) {
			$qty  = isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 1;
			$paid = (float) $cart_item['data']->get_price() * $qty;
		} else {
			$paid = 0.0;
		}

		$excluded += max( 0, $paid );
	}

	return $excluded;
}
add_filter( 'sscp_cart_cashback_excluded_base', 'sscp_giftcard_exclude_cart_cashback_base', 10, 2 );

/**
 * Hold store credit / gift-card product lines back from what store credit may be
 * spent on.
 *
 * A gift card priced below its face value would otherwise let a customer pay for it
 * from their balance and come out ahead - see sscp_get_cart_credit_purchase_total().
 *
 * @param float   $total Running total (active currency, including tax).
 * @param WC_Cart $cart  Cart.
 * @return float
 */
function sscp_giftcard_credit_purchase_total( $total, $cart ) {
	foreach ( $cart->get_cart() as $cart_item ) {
		if ( empty( $cart_item['sscp_giftcard'] ) ) {
			continue;
		}

		$total += sscp_cart_line_gross_total( $cart_item );
	}

	return $total;
}
add_filter( 'sscp_cart_credit_purchase_total', 'sscp_giftcard_credit_purchase_total', 10, 2 );

/* -------------------------------------------------------------------------
 * Admin: product-data tab + fields
 * ---------------------------------------------------------------------- */

/**
 * Add the "Store Credit" product-data tab.
 *
 * @param array $tabs Product data tabs.
 * @return array
 */
function sscp_giftcard_product_data_tab( $tabs ) {
	$tabs['sscp_giftcard'] = array(
		'label'    => __( 'Store Credit', 'relywp-store-credit-wallet' ),
		'target'   => 'sscp_giftcard_product_data',
		'class'    => array( 'sscp_giftcard_options' ),
		'priority' => 65,
	);
	return $tabs;
}
add_filter( 'woocommerce_product_data_tabs', 'sscp_giftcard_product_data_tab' );

/**
 * Render the "Store Credit" product-data panel.
 */
function sscp_giftcard_product_data_panel() {
	$symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '';
	?>
	<div id="sscp_giftcard_product_data" class="panel woocommerce_options_panel hidden">
		<div class="options_group">
			<?php
			woocommerce_wp_checkbox( array(
				'id'          => '_sscp_is_giftcard',
				'label'       => __( 'Store credit product', 'relywp-store-credit-wallet' ),
				'description' => __( 'Sell this product as store credit / a gift card. When the order is paid, the buyer (or a recipient) receives store credit.', 'relywp-store-credit-wallet' ),
			) );
			?>
		</div>
		<div class="options_group sscp-giftcard-options">
			<?php
			woocommerce_wp_select( array(
				'id'          => '_sscp_giftcard_amount_mode',
				'label'       => __( 'Credit amount', 'relywp-store-credit-wallet' ),
				'options'     => array(
					'price'  => __( 'Equal to the price paid', 'relywp-store-credit-wallet' ),
					'fixed'  => __( 'A fixed credit amount', 'relywp-store-credit-wallet' ),
					'custom' => __( 'Let the customer choose (simple products)', 'relywp-store-credit-wallet' ),
				),
				'desc_tip'    => true,
				'description' => __( 'How much store credit this product grants. "Equal to the price paid" suits variable products with different denominations.', 'relywp-store-credit-wallet' ),
			) );

			woocommerce_wp_text_input( array(
				'id'            => '_sscp_giftcard_amount',
				'label'         => sprintf(
					/* translators: %s: currency symbol */
					__( 'Fixed credit amount (%s)', 'relywp-store-credit-wallet' ),
					$symbol
				),
				'data_type'     => 'price',
				'wrapper_class' => 'sscp-giftcard-field-fixed',
				'desc_tip'      => true,
				'description'   => __( 'The credit granted per item, regardless of the price paid.', 'relywp-store-credit-wallet' ),
			) );

			woocommerce_wp_text_input( array(
				'id'            => '_sscp_giftcard_min',
				'label'         => sprintf(
					/* translators: %s: currency symbol */
					__( 'Minimum amount (%s)', 'relywp-store-credit-wallet' ),
					$symbol
				),
				'data_type'     => 'price',
				'wrapper_class' => 'sscp-giftcard-field-custom',
				'desc_tip'      => true,
				'description'   => __( 'The lowest amount a customer may choose. Leave blank for no minimum.', 'relywp-store-credit-wallet' ),
			) );

			woocommerce_wp_text_input( array(
				'id'            => '_sscp_giftcard_max',
				'label'         => sprintf(
					/* translators: %s: currency symbol */
					__( 'Maximum amount (%s)', 'relywp-store-credit-wallet' ),
					$symbol
				),
				'data_type'     => 'price',
				'wrapper_class' => 'sscp-giftcard-field-custom',
				'desc_tip'      => true,
				'description'   => __( 'The highest amount a customer may choose. Leave blank for no maximum.', 'relywp-store-credit-wallet' ),
			) );

			woocommerce_wp_select( array(
				'id'          => '_sscp_giftcard_delivery',
				'label'       => __( 'Deliver as', 'relywp-store-credit-wallet' ),
				'options'     => array(
					'default' => __( 'Use global default', 'relywp-store-credit-wallet' ),
					'account' => __( 'Account balance', 'relywp-store-credit-wallet' ),
					'voucher' => __( 'Credit voucher', 'relywp-store-credit-wallet' ),
				),
				'desc_tip'    => true,
				'description' => __( 'How the credit is delivered when the buyer keeps it. Gifts sent to a recipient are always delivered as a voucher.', 'relywp-store-credit-wallet' ),
			) );
			?>
		</div>
	</div>
	<?php
}
add_action( 'woocommerce_product_data_panels', 'sscp_giftcard_product_data_panel' );

/**
 * Save the store credit product fields.
 *
 * @param WC_Product $product Product being saved.
 */
function sscp_giftcard_save_product_fields( $product ) {
	// The mode select is always present when our panel was rendered; use it to
	// detect our form so programmatic saves (e.g. REST) don't clear the meta.
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product editor nonce before this hook runs.
	if ( ! isset( $_POST['_sscp_giftcard_amount_mode'] ) ) {
		return;
	}

	$is = ( isset( $_POST['_sscp_is_giftcard'] ) && 'yes' === $_POST['_sscp_is_giftcard'] ) ? 'yes' : 'no';
	$product->update_meta_data( '_sscp_is_giftcard', $is );

	$mode = sanitize_key( wp_unslash( $_POST['_sscp_giftcard_amount_mode'] ) );
	if ( ! in_array( $mode, array( 'price', 'fixed', 'custom' ), true ) ) {
		$mode = 'price';
	}
	$product->update_meta_data( '_sscp_giftcard_amount_mode', $mode );

	$amount = isset( $_POST['_sscp_giftcard_amount'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['_sscp_giftcard_amount'] ) ) ) : '';
	$product->update_meta_data( '_sscp_giftcard_amount', $amount );

	$min = isset( $_POST['_sscp_giftcard_min'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['_sscp_giftcard_min'] ) ) ) : '';
	$product->update_meta_data( '_sscp_giftcard_min', $min );

	$max = isset( $_POST['_sscp_giftcard_max'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['_sscp_giftcard_max'] ) ) ) : '';
	$product->update_meta_data( '_sscp_giftcard_max', $max );

	$delivery = isset( $_POST['_sscp_giftcard_delivery'] ) ? sanitize_key( wp_unslash( $_POST['_sscp_giftcard_delivery'] ) ) : 'default';
	if ( ! in_array( $delivery, array( 'default', 'account', 'voucher' ), true ) ) {
		$delivery = 'default';
	}
	$product->update_meta_data( '_sscp_giftcard_delivery', $delivery );
	// phpcs:enable WordPress.Security.NonceVerification.Missing
}
add_action( 'woocommerce_admin_process_product_object', 'sscp_giftcard_save_product_fields' );

/**
 * Enqueue the product-editor script + tab icon on the product edit screen.
 *
 * @param string $hook Current admin hook suffix.
 */
function sscp_giftcard_admin_assets( $hook ) {
	if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
		return;
	}

	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'product' !== $screen->post_type ) {
		return;
	}

	wp_enqueue_script(
		'sscp-admin-giftcard-product',
		SSCP_PLUGIN_URL . 'assets/js/admin-giftcard-product.js',
		array( 'jquery' ),
		SSCP_VERSION,
		true
	);

	// Give the product-data tab a dashicon.
	if ( wp_style_is( 'woocommerce_admin_styles', 'enqueued' ) || wp_style_is( 'woocommerce_admin_styles', 'registered' ) ) {
		wp_add_inline_style(
			'woocommerce_admin_styles',
			'#woocommerce-product-data ul.wc-tabs li.sscp_giftcard_options a::before{content:"\\f18e";font-family:dashicons;}'
		);
	}
}
add_action( 'admin_enqueue_scripts', 'sscp_giftcard_admin_assets' );

/**
 * AJAX: create a store credit product from the settings-page quick generator.
 *
 * Builds a simple, virtual WooCommerce product pre-configured as a store credit
 * product and saves it as a draft, then returns its edit link so the merchant
 * can finish it (image, description) and publish.
 */
function sscp_ajax_create_giftcard_product() {
	check_ajax_referer( 'sscp_admin_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_products' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to create products.', 'relywp-store-credit-wallet' ) ) );
	}

	if ( ! class_exists( 'WC_Product_Simple' ) ) {
		wp_send_json_error( array( 'message' => __( 'WooCommerce must be active to create products.', 'relywp-store-credit-wallet' ) ) );
	}

	$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
	if ( '' === $name ) {
		$name = __( 'Gift Card', 'relywp-store-credit-wallet' );
	}

	$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'custom';
	if ( ! in_array( $mode, array( 'price', 'fixed', 'custom' ), true ) ) {
		$mode = 'custom';
	}

	$price  = isset( $_POST['price'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['price'] ) ) ) : '';
	$amount = isset( $_POST['amount'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['amount'] ) ) ) : '';
	$min    = isset( $_POST['min'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['min'] ) ) ) : '';
	$max    = isset( $_POST['max'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['max'] ) ) ) : '';

	$delivery = isset( $_POST['delivery'] ) ? sanitize_key( wp_unslash( $_POST['delivery'] ) ) : 'default';
	if ( ! in_array( $delivery, array( 'default', 'account', 'voucher' ), true ) ) {
		$delivery = 'default';
	}

	// Per-mode validation: price/fixed need something to charge, custom needs a
	// sane range. Everything else falls back to a usable default.
	if ( ( 'price' === $mode || 'fixed' === $mode ) && ( '' === $price || (float) $price <= 0 ) ) {
		wp_send_json_error( array( 'message' => __( 'Please enter a price greater than zero.', 'relywp-store-credit-wallet' ) ) );
	}
	if ( 'fixed' === $mode && ( '' === $amount || (float) $amount <= 0 ) ) {
		wp_send_json_error( array( 'message' => __( 'Please enter the credit amount this product grants.', 'relywp-store-credit-wallet' ) ) );
	}
	if ( 'custom' === $mode && '' !== $min && '' !== $max && (float) $max > 0 && (float) $min > (float) $max ) {
		wp_send_json_error( array( 'message' => __( 'The minimum amount cannot be greater than the maximum.', 'relywp-store-credit-wallet' ) ) );
	}

	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_status( 'draft' );
	$product->set_virtual( true );
	$product->set_catalog_visibility( 'visible' );

	if ( ( 'price' === $mode || 'fixed' === $mode ) && '' !== $price ) {
		$product->set_regular_price( $price );
	}

	$product->update_meta_data( '_sscp_is_giftcard', 'yes' );
	$product->update_meta_data( '_sscp_giftcard_amount_mode', $mode );
	$product->update_meta_data( '_sscp_giftcard_amount', ( 'fixed' === $mode ) ? $amount : '' );
	$product->update_meta_data( '_sscp_giftcard_min', ( 'custom' === $mode ) ? $min : '' );
	$product->update_meta_data( '_sscp_giftcard_max', ( 'custom' === $mode ) ? $max : '' );
	$product->update_meta_data( '_sscp_giftcard_delivery', $delivery );

	$product_id = $product->save();

	if ( ! $product_id ) {
		wp_send_json_error( array( 'message' => __( 'The product could not be created. Please try again.', 'relywp-store-credit-wallet' ) ) );
	}

	wp_send_json_success( array(
		'message'   => sprintf(
			/* translators: %s: product name */
			__( '"%s" was created as a draft. Add an image and description, then publish it when you are ready.', 'relywp-store-credit-wallet' ),
			$name
		),
		'editUrl'   => get_edit_post_link( $product_id, 'raw' ),
		'editLabel' => __( 'Edit product', 'relywp-store-credit-wallet' ),
	) );
}
add_action( 'wp_ajax_sscp_create_giftcard_product', 'sscp_ajax_create_giftcard_product' );
