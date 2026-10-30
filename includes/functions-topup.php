<?php

/**
 * Credit top-up: let customers purchase store credit through checkout.
 *
 * Flow: the [sscp_credit_topup] form adds a virtual "credit" product to the
 * cart with a custom price. When the order is paid, the purchased amount is
 * added to the customer's account balance (or issued as a voucher).
 *
 * @package RelyWP Store Credit for WooCommerce
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Whether the credit top-up feature is enabled and usable.
 *
 * @return bool
 */
function sscp_topup_enabled() {
    if ( !sscp_option_enabled( 'enable_credit_topup' ) ) {
        return false;
    }
    // At least one credit type must be enabled to deliver the purchase.
    return sscp_account_credit_enabled() || sscp_voucher_credit_enabled();
}

/**
 * Delivery types a customer may purchase, based on enabled credit types.
 *
 * @return array Map of delivery key => label.
 */
function sscp_topup_available_deliveries() {
    $deliveries = array();
    if ( sscp_account_credit_enabled() ) {
        $deliveries['account'] = __( 'Add to my account balance', 'relywp-store-credit-wallet' );
    }
    if ( sscp_voucher_credit_enabled() ) {
        $deliveries['voucher'] = __( 'Receive as a credit voucher', 'relywp-store-credit-wallet' );
    }
    return $deliveries;
}

/**
 * The configured fixed voucher purchase amounts, cleaned for display.
 *
 * Each entry is array( 'value' => float, 'price' => float ) where "value" is
 * the credit the customer receives and "price" is what they pay (always less
 * than or equal to the value). The discounted sale price is a PRO feature; on
 * the free version the price always equals the voucher value.
 *
 * @return array
 */
function sscp_get_voucher_fixed_amounts() {
    $rows = sscp_get_option( 'voucher_fixed_amounts' );
    $out = array();
    if ( !is_array( $rows ) ) {
        return $out;
    }
    foreach ( $rows as $row ) {
        if ( !is_array( $row ) ) {
            continue;
        }
        $value = ( isset( $row['value'] ) ? round( (float) $row['value'], 2 ) : 0 );
        if ( $value <= 0 ) {
            continue;
        }
        // The discounted sale price is a PRO feature; on the free version the
        // price always equals the voucher value.
        $price = $value;
        $out[] = array(
            'value' => $value,
            'price' => $price,
        );
    }
    return $out;
}

/**
 * Whether vouchers are purchased from a list of fixed amounts (rather than a
 * customer-entered amount).
 *
 * @return bool
 */
function sscp_voucher_fixed_mode() {
    if ( !sscp_voucher_credit_enabled() ) {
        return false;
    }
    if ( 'fixed' !== sscp_get_option( 'voucher_amount_type' ) ) {
        return false;
    }
    return !empty( sscp_get_voucher_fixed_amounts() );
}

/**
 * Get (or create) the hidden product used to carry purchased credit.
 *
 * @return int Product ID, or 0 on failure.
 */
function sscp_get_topup_product_id() {
    if ( !function_exists( 'wc_get_product' ) || !class_exists( 'WC_Product_Simple' ) ) {
        return 0;
    }
    $product_id = (int) get_option( 'sscp_topup_product_id' );
    if ( $product_id ) {
        $product = wc_get_product( $product_id );
        if ( $product && 'trash' !== $product->get_status() ) {
            return $product_id;
        }
    }
    $name = sscp_get_option( 'topup_product_name' );
    $name = ( $name ? $name : __( 'Store Credit Top-up', 'relywp-store-credit-wallet' ) );
    $product = new WC_Product_Simple();
    $product->set_name( $name );
    $product->set_status( 'publish' );
    $product->set_catalog_visibility( 'hidden' );
    $product->set_virtual( true );
    $product->set_sold_individually( false );
    $product->set_price( 0 );
    $product->set_regular_price( 0 );
    $product->set_tax_status( 'none' );
    $product->update_meta_data( '_sscp_topup_product', 1 );
    $product_id = $product->save();
    if ( $product_id ) {
        update_option( 'sscp_topup_product_id', $product_id, false );
    }
    return (int) $product_id;
}

/**
 * Whether a product ID is the credit top-up product.
 *
 * Answers are memoised for the request: this is consulted once per cart line while
 * working out what store credit may not be spent on, and the meta fallback (which
 * catches a top-up product left over from an earlier install) would otherwise load
 * every ordinary product in the cart on every totals calculation.
 *
 * @param int $product_id Product ID.
 * @return bool
 */
function sscp_is_topup_product(  $product_id  ) {
    static $cache = array();
    $product_id = absint( $product_id );
    if ( !$product_id ) {
        return false;
    }
    if ( (int) get_option( 'sscp_topup_product_id' ) === $product_id ) {
        return true;
    }
    if ( !isset( $cache[$product_id] ) ) {
        $product = ( function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false );
        $cache[$product_id] = $product && '1' === (string) $product->get_meta( '_sscp_topup_product' );
    }
    return $cache[$product_id];
}

/**
 * [sscp_credit_topup] - render the form used to purchase store credit.
 *
 * @param array $atts Shortcode attributes.
 * @return string
 */
function sscp_shortcode_topup(  $atts  ) {
    if ( !sscp_topup_enabled() ) {
        return '';
    }
    $deliveries = sscp_topup_available_deliveries();
    if ( empty( $deliveries ) ) {
        return '';
    }
    // Crediting requires a customer account.
    if ( !is_user_logged_in() ) {
        return '<div class="sscp-topup sscp-topup--guest"><p>' . esc_html__( 'Please log in to purchase store credit.', 'relywp-store-credit-wallet' ) . ' <a href="' . esc_url( wc_get_page_permalink( 'myaccount' ) ) . '">' . esc_html__( 'Log in', 'relywp-store-credit-wallet' ) . '</a></p></div>';
    }
    $min = (float) sscp_get_option( 'topup_min_amount' );
    $max = (float) sscp_get_option( 'topup_max_amount' );
    // Pre-select the delivery that matches the store's Default Credit Type
    // ("Award new credit as"), falling back to the first available option.
    $default_dlv = sscp_get_credit_delivery_method();
    $default_dlv = ( isset( $deliveries[$default_dlv] ) ? $default_dlv : key( $deliveries ) );
    $symbol = ( function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '' );
    $voucher_only = !sscp_account_credit_enabled() && sscp_voucher_credit_enabled();
    $fixed_mode = sscp_voucher_fixed_mode();
    $fixed = ( $fixed_mode ? sscp_get_voucher_fixed_amounts() : array() );
    // The amount is entered and shown in the customer's active (display) currency,
    // while the min/max limits are stored in the shop's base currency. Convert them so
    // the field's client-side bounds (and the matching server-side check on submit)
    // line up with what the customer sees.
    $min_display = ( $min > 0 ? round( sscp_mc_convert( $min ), 2 ) : $min );
    $max_display = ( $max > 0 ? round( sscp_mc_convert( $max ), 2 ) : $max );
    // Pre-fill with the minimum (or a sensible default), in the same active currency
    // as the field's bounds so the value always satisfies them.
    $default_amt = ( $min_display > 0 ? $min_display : round( sscp_mc_convert( 10 ), 2 ) );
    // The custom-amount input is needed whenever a customer-entered amount can
    // apply: the account path, or the voucher path when it is not fixed-amount.
    $show_custom = sscp_account_credit_enabled() || !$fixed_mode;
    $amount_label = ( $voucher_only ? __( 'Voucher amount', 'relywp-store-credit-wallet' ) : __( 'Amount of credit to buy', 'relywp-store-credit-wallet' ) );
    $submit_label = ( $voucher_only ? __( 'Buy Voucher', 'relywp-store-credit-wallet' ) : __( 'Buy Credit', 'relywp-store-credit-wallet' ) );
    $form_classes = 'sscp-topup-form';
    if ( $fixed_mode ) {
        $form_classes .= ' sscp-topup--has-fixed';
    }
    if ( $voucher_only ) {
        $form_classes .= ' sscp-topup--voucher-only';
    }
    ob_start();
    ?>
	<form class="<?php 
    echo esc_attr( $form_classes );
    ?>" method="post" action="">
		<?php 
    wp_nonce_field( 'sscp_topup', 'sscp_topup_nonce' );
    ?>
		<input type="hidden" name="sscp_topup_submit" value="1" />

		<?php 
    if ( count( $deliveries ) > 1 ) {
        ?>
			<div class="sscp-topup-field sscp-topup-delivery">
				<span class="sscp-topup-delivery-label"><?php 
        esc_html_e( 'How would you like to receive your credit?', 'relywp-store-credit-wallet' );
        ?></span>
				<div class="sscp-topup-radio-group">
					<?php 
        foreach ( $deliveries as $value => $label ) {
            ?>
						<label class="sscp-topup-radio">
							<input type="radio" name="sscp_topup_delivery" value="<?php 
            echo esc_attr( $value );
            ?>" <?php 
            checked( $default_dlv, $value );
            ?> />
							<span><?php 
            echo esc_html( $label );
            ?></span>
						</label>
					<?php 
        }
        ?>
				</div>
			</div>
		<?php 
    } else {
        ?>
			<input type="hidden" name="sscp_topup_delivery" value="<?php 
        echo esc_attr( key( $deliveries ) );
        ?>" />
		<?php 
    }
    ?>

		<?php 
    if ( $show_custom ) {
        ?>
			<div class="sscp-topup-field sscp-topup-custom-amount">
				<label for="sscp-topup-amount"><?php 
        echo esc_html( $amount_label );
        ?></label>
				<div class="sscp-topup-amount-wrap">
					<?php 
        if ( $symbol ) {
            ?><span class="sscp-topup-symbol"><?php 
            echo esc_html( $symbol );
            ?></span><?php 
        }
        ?>
					<input type="number" id="sscp-topup-amount" name="sscp_topup_amount"
						value="<?php 
        echo esc_attr( sscp_format_amount_input( $default_amt ) );
        ?>"
						step="0.01" min="<?php 
        echo esc_attr( ( $min_display > 0 ? $min_display : '0.01' ) );
        ?>"
						<?php 
        echo ( $max_display > 0 ? 'max="' . esc_attr( $max_display ) . '"' : '' );
        ?>
						<?php 
        echo esc_attr( ( $fixed_mode ? '' : 'required' ) );
        ?> />
				</div>
				<?php 
        if ( $min > 0 || $max > 0 ) {
            ?>
					<small class="sscp-topup-hint">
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
				<?php 
        }
        ?>
			</div>
		<?php 
    }
    ?>

		<?php 
    /**
     * Fires inside the top-up form, just after the custom amount field.
     *
     * PRO uses this to render the live bulk-discount savings message.
     *
     * @param bool $show_custom  Whether the custom amount input is shown.
     * @param bool $voucher_only Whether only credit vouchers are available.
     */
    do_action( 'sscp_topup_after_amount_field', $show_custom, $voucher_only );
    ?>

		<?php 
    if ( $fixed_mode ) {
        ?>
			<div class="sscp-topup-field sscp-topup-fixed">
				<span class="sscp-topup-fixed-label"><?php 
        esc_html_e( 'Choose a voucher', 'relywp-store-credit-wallet' );
        ?></span>
				<div class="sscp-topup-fixed-grid">
					<?php 
        foreach ( $fixed as $i => $row ) {
            $discounted = $row['price'] < $row['value'];
            $save_pct = ( $discounted && $row['value'] > 0 ? (int) round( ($row['value'] - $row['price']) / $row['value'] * 100 ) : 0 );
            ?>
						<label class="sscp-topup-fixed-card<?php 
            echo esc_attr( ( $discounted ? ' is-discounted' : '' ) );
            ?>">
							<input type="radio" name="sscp_topup_fixed" value="<?php 
            echo esc_attr( $i );
            ?>" <?php 
            checked( 0, $i );
            ?> />
							<span class="sscp-topup-fixed-card-inner">
								<?php 
            if ( $save_pct > 0 ) {
                ?>
									<span class="sscp-topup-fixed-badge">
										<?php 
                /* translators: %d: discount percentage. */
                echo esc_html( sprintf( __( 'Save %d%%', 'relywp-store-credit-wallet' ), $save_pct ) );
                ?>
									</span>
								<?php 
            }
            ?>
								<span class="sscp-topup-fixed-value"><?php 
            echo wp_kses_post( sscp_format_credit( $row['value'] ) );
            ?></span>
								<span class="sscp-topup-fixed-caption"><?php 
            esc_html_e( 'voucher value', 'relywp-store-credit-wallet' );
            ?></span>
								<span class="sscp-topup-fixed-price">
									<span class="sscp-topup-fixed-price-now"><?php 
            echo wp_kses_post( sscp_format_credit( $row['price'] ) );
            ?></span>
									<?php 
            if ( $discounted ) {
                ?>
										<span class="sscp-topup-fixed-price-was"><?php 
                echo wp_kses_post( sscp_format_credit( $row['value'] ) );
                ?></span>
									<?php 
            }
            ?>
								</span>
							</span>
						</label>
					<?php 
        }
        ?>
				</div>
			</div>
		<?php 
    }
    ?>

		<button type="submit" class="sscp-topup-submit button"><?php 
    echo esc_html( $submit_label );
    ?></button>
	</form>
	<?php 
    return ob_get_clean();
}

add_shortcode( 'sscp_credit_topup', 'sscp_shortcode_topup' );
/**
 * Handle the top-up form submission: validate, add to cart, go to checkout.
 */
function sscp_handle_topup_submit() {
    if ( empty( $_POST['sscp_topup_submit'] ) ) {
        return;
    }
    if ( !isset( $_POST['sscp_topup_nonce'] ) || !wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sscp_topup_nonce'] ) ), 'sscp_topup' ) ) {
        return;
    }
    if ( !sscp_topup_enabled() || !is_user_logged_in() || !function_exists( 'WC' ) || !WC()->cart ) {
        return;
    }
    $deliveries = sscp_topup_available_deliveries();
    $amount = ( isset( $_POST['sscp_topup_amount'] ) ? round( (float) sanitize_text_field( wp_unslash( $_POST['sscp_topup_amount'] ) ), 2 ) : 0 );
    $delivery = ( isset( $_POST['sscp_topup_delivery'] ) ? sanitize_key( wp_unslash( $_POST['sscp_topup_delivery'] ) ) : '' );
    if ( !isset( $deliveries[$delivery] ) ) {
        $delivery = key( $deliveries );
    }
    $min = (float) sscp_get_option( 'topup_min_amount' );
    $max = (float) sscp_get_option( 'topup_max_amount' );
    // Price charged at checkout. Defaults to the credit amount, but a fixed
    // voucher may be sold at a discounted sale price.
    $price = null;
    if ( 'voucher' === $delivery && sscp_voucher_fixed_mode() ) {
        $fixed = sscp_get_voucher_fixed_amounts();
        $index = ( isset( $_POST['sscp_topup_fixed'] ) ? absint( wp_unslash( $_POST['sscp_topup_fixed'] ) ) : -1 );
        if ( !isset( $fixed[$index] ) ) {
            wc_add_notice( __( 'Please choose a voucher amount.', 'relywp-store-credit-wallet' ), 'error' );
            return;
        }
        $amount = $fixed[$index]['value'];
        $price = $fixed[$index]['price'];
    }
    if ( null === $price ) {
        // Customer-entered amount: enforce the configured min/max limits. The amount is
        // entered in the customer's active (display) currency, while the limits are
        // stored in the shop's base currency. Convert the limits to the active currency
        // and compare there, using the same rounding the form's bounds use, so the check
        // exactly matches what the customer was shown (the amount keeps its active-currency
        // value and is converted to base only when the order is credited).
        $min_check = ( $min > 0 ? round( sscp_mc_convert( $min ), 2 ) : $min );
        $max_check = ( $max > 0 ? round( sscp_mc_convert( $max ), 2 ) : $max );
        if ( $amount <= 0 || $min_check > 0 && $amount < $min_check || $max_check > 0 && $amount > $max_check ) {
            wc_add_notice( __( 'Please enter a valid credit amount.', 'relywp-store-credit-wallet' ), 'error' );
            return;
        }
        $price = $amount;
    } elseif ( $amount <= 0 ) {
        wc_add_notice( __( 'Please choose a voucher amount.', 'relywp-store-credit-wallet' ), 'error' );
        return;
    }
    // Bulk-purchase discounts (PRO) apply to customer-entered amounts, lowering
    // the price while the customer still receives the full credit value. Fixed
    // vouchers already carry their own sale price and are excluded.
    $is_fixed_voucher = 'voucher' === $delivery && sscp_voucher_fixed_mode();
    /**
     * Filter the price charged for a credit top-up before it is added to the cart.
     *
     * @param float  $price            Price the customer will pay.
     * @param float  $amount           Credit value the customer receives.
     * @param string $delivery         Delivery type (account|voucher).
     * @param bool   $is_fixed_voucher Whether this is a fixed-amount voucher purchase.
     */
    $price = (float) apply_filters(
        'sscp_topup_purchase_price',
        $price,
        $amount,
        $delivery,
        $is_fixed_voucher
    );
    if ( $price < 0 ) {
        $price = 0;
    }
    $product_id = sscp_get_topup_product_id();
    if ( !$product_id ) {
        wc_add_notice( __( 'Store credit cannot be purchased right now. Please try again later.', 'relywp-store-credit-wallet' ), 'error' );
        return;
    }
    // Record the currency the credit value is denominated in so it can be
    // converted to the shop's base currency when the order is credited. Custom
    // amounts are entered in the currency the customer is viewing (the active
    // currency); fixed-value vouchers are configured in the base currency.
    $amount_currency = ( $is_fixed_voucher ? sscp_mc_get_base_currency() : sscp_mc_get_active_currency() );
    $cart_item_data = array(
        'sscp_topup_amount'          => $amount,
        'sscp_topup_price'           => $price,
        'sscp_topup_delivery'        => $delivery,
        'sscp_topup_amount_currency' => $amount_currency,
        'sscp_topup_key'             => md5( $amount . '|' . $price . '|' . $delivery . '|' . microtime() ),
    );
    $added = WC()->cart->add_to_cart(
        $product_id,
        1,
        0,
        array(),
        $cart_item_data
    );
    if ( $added ) {
        wp_safe_redirect( wc_get_checkout_url() );
        exit;
    }
    wc_add_notice( __( 'Could not add store credit to your cart. Please try again.', 'relywp-store-credit-wallet' ), 'error' );
}

add_action( 'template_redirect', 'sscp_handle_topup_submit' );
/**
 * Apply the custom price to top-up line items in the cart.
 *
 * @param WC_Cart $cart Cart object.
 */
function sscp_topup_set_cart_price(  $cart  ) {
    if ( is_admin() && !defined( 'DOING_AJAX' ) ) {
        return;
    }
    if ( !$cart || !is_object( $cart ) ) {
        return;
    }
    foreach ( $cart->get_cart() as $cart_item ) {
        if ( !empty( $cart_item['sscp_topup_amount'] ) && isset( $cart_item['data'] ) ) {
            $price = ( isset( $cart_item['sscp_topup_price'] ) ? (float) $cart_item['sscp_topup_price'] : (float) $cart_item['sscp_topup_amount'] );
            $cart_item['data']->set_price( $price );
        }
    }
}

add_action(
    'woocommerce_before_calculate_totals',
    'sscp_topup_set_cart_price',
    20,
    1
);
/**
 * Show the purchased amount and delivery type in cart / checkout.
 *
 * @param array $item_data Item data.
 * @param array $cart_item Cart item.
 * @return array
 */
function sscp_topup_cart_item_data(  $item_data, $cart_item  ) {
    if ( empty( $cart_item['sscp_topup_amount'] ) ) {
        return $item_data;
    }
    $deliveries = sscp_topup_available_deliveries();
    $delivery = ( isset( $cart_item['sscp_topup_delivery'] ) ? $cart_item['sscp_topup_delivery'] : 'account' );
    $voucher_only = !sscp_account_credit_enabled() && sscp_voucher_credit_enabled();
    $amount = (float) $cart_item['sscp_topup_amount'];
    $price = ( isset( $cart_item['sscp_topup_price'] ) ? (float) $cart_item['sscp_topup_price'] : $amount );
    $amount_key = ( $voucher_only ? __( 'Voucher amount', 'relywp-store-credit-wallet' ) : __( 'Credit amount', 'relywp-store-credit-wallet' ) );
    $item_data[] = array(
        'key'   => $amount_key,
        'value' => wp_strip_all_tags( sscp_format_credit( $amount ) ),
    );
    // Discounted fixed voucher: show what the customer is saving.
    if ( $price < $amount ) {
        $item_data[] = array(
            'key'   => __( 'You save', 'relywp-store-credit-wallet' ),
            'value' => wp_strip_all_tags( sscp_format_credit( $amount - $price ) ),
        );
    }
    if ( !$voucher_only && isset( $deliveries[$delivery] ) ) {
        $item_data[] = array(
            'key'   => __( 'Delivered as', 'relywp-store-credit-wallet' ),
            'value' => $deliveries[$delivery],
        );
    }
    return $item_data;
}

add_filter(
    'woocommerce_get_item_data',
    'sscp_topup_cart_item_data',
    10,
    2
);
/**
 * Persist the top-up amount and delivery onto the order line item.
 *
 * @param WC_Order_Item_Product $item          Order line item.
 * @param string                $cart_item_key Cart item key.
 * @param array                 $values        Cart item values.
 */
function sscp_topup_add_order_item_meta(  $item, $cart_item_key, $values  ) {
    if ( empty( $values['sscp_topup_amount'] ) ) {
        return;
    }
    $delivery = ( isset( $values['sscp_topup_delivery'] ) ? $values['sscp_topup_delivery'] : 'account' );
    // Hidden meta used for crediting.
    $item->add_meta_data( '_sscp_topup_amount', (float) $values['sscp_topup_amount'], true );
    $item->add_meta_data( '_sscp_topup_delivery', $delivery, true );
    // The currency the credit value is denominated in (for base conversion).
    if ( !empty( $values['sscp_topup_amount_currency'] ) ) {
        $item->add_meta_data( '_sscp_topup_amount_currency', sanitize_text_field( $values['sscp_topup_amount_currency'] ), true );
    }
    // Record the price actually charged when it differs from the credit value
    // (a discounted fixed voucher), so cashback is based on the real spend.
    if ( isset( $values['sscp_topup_price'] ) && (float) $values['sscp_topup_price'] < (float) $values['sscp_topup_amount'] ) {
        $item->add_meta_data( '_sscp_topup_price', (float) $values['sscp_topup_price'], true );
    }
    // Visible meta for the order details.
    $meta_label = ( !sscp_account_credit_enabled() && sscp_voucher_credit_enabled() ? __( 'Credit voucher purchased', 'relywp-store-credit-wallet' ) : __( 'Store credit purchased', 'relywp-store-credit-wallet' ) );
    $item->add_meta_data( $meta_label, wp_strip_all_tags( sscp_format_credit( (float) $values['sscp_topup_amount'] ) ), true );
}

add_action(
    'woocommerce_checkout_create_order_line_item',
    'sscp_topup_add_order_item_meta',
    10,
    3
);
/**
 * Add purchased credit to the customer when the order is paid.
 *
 * @param int $order_id Order ID.
 */
function sscp_topup_credit_order(  $order_id  ) {
    $order = wc_get_order( $order_id );
    if ( !$order ) {
        return;
    }
    // Idempotency guard.
    if ( $order->get_meta( '_sscp_topup_credited' ) ) {
        return;
    }
    $user_id = $order->get_user_id();
    if ( !$user_id ) {
        // Guest / user-less order: crediting needs a customer account. If the order
        // actually contains top-up lines, leave a visible trace instead of silently
        // keeping the money - and deliberately do NOT write the processed marker, so
        // an admin can assign a customer and re-run the paid/completed transition to
        // credit it.
        $has_topup = false;
        foreach ( $order->get_items() as $item ) {
            if ( (float) $item->get_meta( '_sscp_topup_amount' ) > 0 ) {
                $has_topup = true;
                break;
            }
        }
        if ( $has_topup && !$order->get_meta( '_sscp_topup_no_user_noted' ) ) {
            $order->add_order_note( __( 'The purchased store credit top-up could not be credited because this order has no customer account. Assign a customer to the order and re-run the paid/completed status to credit it.', 'relywp-store-credit-wallet' ) );
            $order->update_meta_data( '_sscp_topup_no_user_noted', 1 );
            $order->save();
        }
        return;
    }
    // Serialise per order so duplicate or near-simultaneous payment callbacks (a
    // common gateway/IPN behaviour) cannot credit the same top-up twice.
    // Contention IS such a duplicate mid-award - skip, don't race it.
    $lock_key = 'order_topup_credit_' . $order->get_id();
    $lock = sscp_acquire_lock_guarded( $lock_key );
    if ( false === $lock ) {
        return;
    }
    $locked = 'locked' === $lock;
    // Re-read and re-check the guard inside the lock, through a cold cache (the
    // pre-lock check primed the order caches, so a duplicate that just finished
    // would otherwise not be seen). Also require the order to still be in a paid
    // state: the credit and reverse handlers use separate locks, so if this
    // order has meanwhile transitioned to cancelled/refunded/failed (e.g. an
    // out-of-order gateway callback), crediting it now would leave it
    // credited-but-cancelled.
    sscp_refresh_order_cache( $order->get_id() );
    $order = wc_get_order( $order->get_id() );
    if ( !$order || $order->get_meta( '_sscp_topup_credited' ) || !$order->has_status( array('processing', 'completed') ) ) {
        if ( $locked ) {
            sscp_release_lock( $lock_key );
        }
        return;
    }
    $awarded = array();
    foreach ( $order->get_items() as $item ) {
        $amount = (float) $item->get_meta( '_sscp_topup_amount' );
        if ( $amount <= 0 ) {
            continue;
        }
        $delivery = $item->get_meta( '_sscp_topup_delivery' );
        $delivery = ( $delivery ? $delivery : 'account' );
        // Scale the credit by the fraction of the line the customer actually paid, so
        // a coupon applied to the top-up product cannot mint credit above what was
        // paid (an intentionally configured below-face-value price is preserved).
        $total = round( $amount * (int) $item->get_quantity() * sscp_order_item_paid_ratio( $item ), 2 );
        if ( $total <= 0 ) {
            continue;
        }
        // The amount is denominated in the currency it was purchased in (active
        // currency for custom amounts, base for fixed-value vouchers). Convert it
        // to the base currency that balances and vouchers are stored in. Orders
        // placed before this meta existed have no currency recorded and are
        // credited unchanged (their amount was already treated as base).
        $amount_currency = $item->get_meta( '_sscp_topup_amount_currency' );
        if ( $amount_currency ) {
            $total = round( sscp_mc_convert_to_base( $total, $amount_currency ), 2 );
        }
        $note = sprintf( 
            /* translators: %s: order number */
            __( 'Store credit purchased on order #%s', 'relywp-store-credit-wallet' ),
            $order->get_order_number()
         );
        $result = sscp_award_credit( $user_id, $total, array(
            'note'     => $note,
            'source'   => 'topup',
            'order_id' => $order_id,
            'delivery' => $delivery,
        ) );
        $awarded[] = array(
            'delivery'   => $delivery,
            'amount'     => $total,
            'voucher_id' => ( isset( $result['voucher_id'] ) ? (int) $result['voucher_id'] : 0 ),
            'item_id'    => (int) $item->get_id(),
        );
    }
    if ( empty( $awarded ) ) {
        if ( $locked ) {
            sscp_release_lock( $lock_key );
        }
        return;
    }
    $order->update_meta_data( '_sscp_topup_credited', 1 );
    $order->update_meta_data( '_sscp_topup_awarded', $awarded );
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
add_action(
    'woocommerce_payment_complete',
    'sscp_topup_credit_order',
    20,
    1
);
add_action(
    'woocommerce_order_status_completed',
    'sscp_topup_credit_order',
    20,
    1
);
add_action(
    'sscp_order_payment_confirmed',
    'sscp_topup_credit_order',
    20,
    1
);
/**
 * Reverse purchased credit if the order is cancelled, refunded or failed.
 *
 * @param int $order_id Order ID.
 */
function sscp_topup_reverse_order(  $order_id  ) {
    $order = wc_get_order( $order_id );
    if ( !$order ) {
        return;
    }
    if ( !$order->get_meta( '_sscp_topup_credited' ) || $order->get_meta( '_sscp_topup_reversed' ) ) {
        return;
    }
    // Serialise per order and re-check the guard so a duplicated cancel/refund/
    // fail callback cannot reverse (and so double-deduct) the same top-up twice.
    // Contention means the duplicate is mid-reversal - skip, don't race it.
    $lock_key = 'order_topup_reverse_' . $order->get_id();
    $lock = sscp_acquire_lock_guarded( $lock_key );
    if ( false === $lock ) {
        return;
    }
    $locked = 'locked' === $lock;
    // Cold-cache re-read so a just-finished duplicate's reversed marker is seen.
    sscp_refresh_order_cache( $order->get_id() );
    $order = wc_get_order( $order->get_id() );
    if ( !$order || !$order->get_meta( '_sscp_topup_credited' ) || $order->get_meta( '_sscp_topup_reversed' ) ) {
        if ( $locked ) {
            sscp_release_lock( $lock_key );
        }
        return;
    }
    $user_id = $order->get_user_id();
    $awarded = $order->get_meta( '_sscp_topup_awarded' );
    if ( !$user_id || !is_array( $awarded ) ) {
        if ( $locked ) {
            sscp_release_lock( $lock_key );
        }
        return;
    }
    $note = sprintf( 
        /* translators: %s: order number */
        __( 'Purchased credit reversed for order #%s', 'relywp-store-credit-wallet' ),
        $order->get_order_number()
     );
    foreach ( $awarded as $entry ) {
        // Partial refunds may already have taken some of this award back.
        $left = round( (( isset( $entry['amount'] ) ? (float) $entry['amount'] : 0.0 )) - (( isset( $entry['reversed'] ) ? (float) $entry['reversed'] : 0.0 )), 4 );
        if ( 'voucher' === $entry['delivery'] && !empty( $entry['voucher_id'] ) ) {
            // Cancel the voucher, and flag anything the customer already spent from it:
            // that value is gone, and silently swallowing it hides a real loss.
            $spent = ( $left > 0.0001 ? sscp_voucher_spent_amount( (int) $entry['voucher_id'], $left ) : 0.0 );
            sscp_update_voucher_status( (int) $entry['voucher_id'], 'cancelled' );
            if ( $spent > 0.0001 ) {
                sscp_add_credit_debt( $user_id, $spent );
                $order->add_order_note( sprintf( 
                    /* translators: %s: formatted store credit amount */
                    __( '%s of the purchased voucher had already been spent when the order was reversed. It has been recorded as a clawback and will be recovered from the next credit this customer receives.', 'relywp-store-credit-wallet' ),
                    wp_strip_all_tags( sscp_format_credit( $spent ) )
                 ) );
            }
        } elseif ( $left > 0.0001 ) {
            // Take back what the balance can cover and hold the rest as clawback debt,
            // rather than clamping at zero and absorbing the difference.
            sscp_reclaim_credit(
                $user_id,
                $left,
                $note,
                $order
            );
        }
    }
    // Mark as reversed and deliberately keep _sscp_topup_credited set. This is the
    // conservative, store-safe choice: once a paid top-up has been reversed we
    // never re-credit the same order, even if a later/duplicate "processing"
    // callback arrives (which, if the credit had already been spent, would
    // otherwise hand out the value a second time). The rare "failed then genuinely
    // re-paid" case is left for an admin to top up manually rather than risk a
    // double credit.
    $order->update_meta_data( '_sscp_topup_reversed', 1 );
    $order->save();
    if ( $locked ) {
        sscp_release_lock( $lock_key );
    }
}

add_action(
    'woocommerce_order_status_cancelled',
    'sscp_topup_reverse_order',
    20,
    1
);
add_action(
    'woocommerce_order_status_refunded',
    'sscp_topup_reverse_order',
    20,
    1
);
add_action(
    'woocommerce_order_status_failed',
    'sscp_topup_reverse_order',
    20,
    1
);
/**
 * Take back the refunded share of purchased credit after a partial refund.
 *
 * Each award is reduced to match how much of its line is still paid for, and
 * the amount taken back is recorded on the award so repeated partial refunds -
 * and the full reversal if the order is later cancelled or fully refunded -
 * never take the same credit twice.
 *
 * @param int         $order_id Order ID.
 * @param bool|string $resync   True to also give back credit when less of the
 *                              order is now refunded (a refund was deleted).
 *                              'detach' when the deleted refund was paid out:
 *                              set the surplus aside instead. Default false.
 */
function sscp_topup_reverse_partial_refund(  $order_id, $resync = false  ) {
    $order = wc_get_order( $order_id );
    if ( !$order || !$order->get_meta( '_sscp_topup_credited' ) || $order->get_meta( '_sscp_topup_reversed' ) ) {
        return;
    }
    // Same lock as the full reversal, so the two can never overlap.
    $lock_key = 'order_topup_reverse_' . $order->get_id();
    $lock = sscp_acquire_lock_guarded( $lock_key );
    if ( false === $lock ) {
        return;
    }
    $locked = 'locked' === $lock;
    sscp_refresh_order_cache( $order->get_id() );
    $order = wc_get_order( $order->get_id() );
    $awarded = ( $order ? $order->get_meta( '_sscp_topup_awarded' ) : null );
    if ( !$order || $order->get_meta( '_sscp_topup_reversed' ) || !$order->get_user_id() || !is_array( $awarded ) ) {
        if ( $locked ) {
            sscp_release_lock( $lock_key );
        }
        return;
    }
    $note = sprintf( 
        /* translators: %s: order number */
        __( 'Purchased credit reversed for a partial refund on order #%s', 'relywp-store-credit-wallet' ),
        $order->get_order_number()
     );
    $is_topup_line = function ( $item ) {
        return (float) $item->get_meta( '_sscp_topup_amount' ) > 0;
    };
    $changed = false;
    foreach ( $awarded as $i => $entry ) {
        $amount = ( isset( $entry['amount'] ) ? (float) $entry['amount'] : 0.0 );
        if ( $amount <= 0 ) {
            continue;
        }
        $item = sscp_resolve_award_item( $order, $entry, $is_topup_line );
        if ( !$item ) {
            sscp_note_unmatched_credit_refund( $order );
            $changed = true;
            continue;
        }
        // Credit taken back for refunds that were paid out and then deleted is
        // detached: it stays taken, but no remaining refund accounts for it.
        $reversed = ( isset( $entry['reversed'] ) ? (float) $entry['reversed'] : 0.0 );
        $detached = ( isset( $entry['detached'] ) ? (float) $entry['detached'] : 0.0 );
        $due = round( $amount * sscp_order_item_refunded_share( $order, $item ) + $detached - $reversed, 4 );
        $portion = array(
            'delivery'   => $entry['delivery'],
            'user_id'    => $order->get_user_id(),
            'voucher_id' => ( isset( $entry['voucher_id'] ) ? (int) $entry['voucher_id'] : 0 ),
            'amount'     => $due,
            'note'       => $note,
        );
        if ( 'detach' === $resync ) {
            if ( $due < -0.0001 ) {
                $awarded[$i]['detached'] = round( $detached - $due, 4 );
                $changed = true;
            }
            continue;
        }
        if ( $resync && $due < -0.0001 ) {
            $portion['amount'] = min( -$due, $reversed );
            $back = sscp_return_award_portion( $portion, $order );
            if ( $back > 0 ) {
                $awarded[$i]['reversed'] = round( $reversed - $back, 4 );
                $changed = true;
            }
            continue;
        }
        if ( $due <= 0.0001 ) {
            continue;
        }
        $done = sscp_reclaim_award_portion( $portion, $order );
        if ( $done > 0 ) {
            $awarded[$i]['reversed'] = round( $reversed + $done, 4 );
            $changed = true;
        }
    }
    if ( $changed ) {
        $order->update_meta_data( '_sscp_topup_awarded', $awarded );
        $order->save();
    }
    if ( $locked ) {
        sscp_release_lock( $lock_key );
    }
}

add_action(
    'woocommerce_order_partially_refunded',
    'sscp_topup_reverse_partial_refund',
    20,
    1
);
add_action(
    'sscp_refund_removed',
    'sscp_topup_reverse_partial_refund',
    20,
    2
);
add_action(
    'sscp_paid_refund_removed',
    'sscp_topup_reverse_partial_refund',
    20,
    2
);
/**
 * Keep purchased top-up credit out of the order-side cashback earning base.
 *
 * Registered on the excluded-base filter rather than adjusting the earned
 * amount afterwards: base exclusion happens before conditional rules and the
 * cap, so it stays exact whatever the effective rate ends up being, and it
 * composes additively with the gift and gift-card exclusions. Mirrors
 * sscp_topup_exclude_cart_cashback_base() for placed orders.
 *
 * @param float    $excluded Running excluded amount (order currency).
 * @param WC_Order $order    Order.
 * @return float
 */
function sscp_topup_exclude_order_cashback_base(  $excluded, $order  ) {
    // Merchants can choose to let purchasing store credit earn cashback.
    if ( !sscp_option_enabled( 'earn_exclude_credit_purchases' ) ) {
        return $excluded;
    }
    if ( !$order instanceof WC_Order ) {
        return $excluded;
    }
    foreach ( $order->get_items() as $item ) {
        $line = (float) $item->get_meta( '_sscp_topup_amount' );
        if ( $line <= 0 ) {
            continue;
        }
        // Base the exclusion on the price actually paid where it was discounted.
        $paid = (float) $item->get_meta( '_sscp_topup_price' );
        if ( $paid > 0 ) {
            $line = $paid;
        }
        $excluded += $line * (int) $item->get_quantity();
    }
    return $excluded;
}

add_filter(
    'sscp_order_cashback_excluded_base',
    'sscp_topup_exclude_order_cashback_base',
    10,
    2
);
/**
 * Keep top-up spend out of the cart-side cashback preview base.
 *
 * The cart "you'll earn X" figure is computed from the cart, not an order, so it
 * cannot use the sscp_order_earned_credit filter above. This mirrors that exclusion
 * for the live cart so buying store credit is never previewed as earning cashback.
 *
 * @param float   $excluded Running excluded amount (active currency).
 * @param WC_Cart $cart     Cart.
 * @return float
 */
function sscp_topup_exclude_cart_cashback_base(  $excluded, $cart  ) {
    if ( !sscp_option_enabled( 'earn_exclude_credit_purchases' ) ) {
        return $excluded;
    }
    if ( !$cart || !is_object( $cart ) || !method_exists( $cart, 'get_cart' ) ) {
        return $excluded;
    }
    foreach ( $cart->get_cart() as $cart_item ) {
        if ( empty( $cart_item['sscp_topup_amount'] ) ) {
            continue;
        }
        // The price actually charged for the top-up (what sscp_topup_set_cart_price used).
        $price = ( isset( $cart_item['sscp_topup_price'] ) ? (float) $cart_item['sscp_topup_price'] : (float) $cart_item['sscp_topup_amount'] );
        $qty = ( isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 1 );
        $excluded += $price * $qty;
    }
    return $excluded;
}

add_filter(
    'sscp_cart_cashback_excluded_base',
    'sscp_topup_exclude_cart_cashback_base',
    10,
    2
);
/**
 * Hold top-up lines back from what store credit may be spent on.
 *
 * Buying credit with credit is a no-op at best, and once a bulk-purchase discount
 * is in play it mints credit: pay 180 from the balance for a 200 top-up and the
 * customer is 20 up, repeatably. See sscp_get_cart_credit_purchase_total().
 *
 * @param float   $total Running total (active currency, including tax).
 * @param WC_Cart $cart  Cart.
 * @return float
 */
function sscp_topup_credit_purchase_total(  $total, $cart  ) {
    foreach ( $cart->get_cart() as $cart_item ) {
        // Normally identified by the data the top-up form attaches, but also match the
        // product itself so a line added straight from its URL - which carries no
        // amount or delivery data - is still held back rather than slipping through.
        $is_topup = !empty( $cart_item['sscp_topup_amount'] ) || sscp_is_topup_product( ( isset( $cart_item['product_id'] ) ? $cart_item['product_id'] : 0 ) );
        if ( !$is_topup ) {
            continue;
        }
        // The price actually charged for the top-up (what sscp_topup_set_cart_price used).
        $price = ( isset( $cart_item['sscp_topup_price'] ) ? (float) $cart_item['sscp_topup_price'] : (float) (( isset( $cart_item['sscp_topup_amount'] ) ? $cart_item['sscp_topup_amount'] : 0 )) );
        $total += sscp_cart_line_gross_total( $cart_item, $price );
    }
    return $total;
}

add_filter(
    'sscp_cart_credit_purchase_total',
    'sscp_topup_credit_purchase_total',
    10,
    2
);
/**
 * Keep the top-up product name in sync with the configured product name.
 *
 * @param int $product_id Product ID created/updated.
 */
function sscp_topup_sync_product_name() {
    $product_id = (int) get_option( 'sscp_topup_product_id' );
    if ( !$product_id || !function_exists( 'wc_get_product' ) ) {
        return;
    }
    $product = wc_get_product( $product_id );
    if ( !$product ) {
        return;
    }
    $name = sscp_get_option( 'topup_product_name' );
    $name = ( $name ? $name : __( 'Store Credit Top-up', 'relywp-store-credit-wallet' ) );
    if ( $product->get_name() !== $name ) {
        $product->set_name( $name );
        $product->save();
    }
}

add_action( 'sscp_settings_saved', 'sscp_topup_sync_product_name' );