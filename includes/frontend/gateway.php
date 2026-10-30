<?php
/**
 * Store Credit payment gateway.
 *
 * Adds an optional WooCommerce payment method that lets a logged-in customer pay
 * for an entire order using their account credit balance. Enabled from
 * Store Credit → Settings → Credit Redemption.
 *
 * This is distinct from the redemption tool: the tool applies credit as a partial
 * discount (customer pays the rest with any gateway), whereas this gateway pays the
 * whole order from the balance. To keep the balance deducted exactly once, the
 * redemption fee is suppressed and the redemption capture is skipped whenever this
 * gateway is the chosen payment method (see cart-checkout.php).
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'SSCP_CREDIT_GATEWAY_ID' ) ) {
	define( 'SSCP_CREDIT_GATEWAY_ID', 'sscp_store_credit' );
}

/* -------------------------------------------------------------------------
 * Registration
 * ---------------------------------------------------------------------- */

/**
 * Add the gateway to WooCommerce's list of payment gateways.
 *
 * @param array $gateways Gateway class names.
 * @return array
 */
function sscp_register_credit_gateway( $gateways ) {
	$gateways[] = 'SSCP_Gateway_Store_Credit';
	return $gateways;
}
add_filter( 'woocommerce_payment_gateways', 'sscp_register_credit_gateway' );

/**
 * Define the gateway class once WooCommerce's base class is available.
 */
function sscp_load_credit_gateway_class() {
	if ( ! class_exists( 'WC_Payment_Gateway' ) || class_exists( 'SSCP_Gateway_Store_Credit' ) ) {
		return;
	}

	/**
	 * Store credit payment gateway.
	 */
	class SSCP_Gateway_Store_Credit extends WC_Payment_Gateway {

		/**
		 * Constructor.
		 */
		public function __construct() {
			$this->id                 = SSCP_CREDIT_GATEWAY_ID;
			$this->method_title       = __( 'Store Credit', 'relywp-store-credit-wallet' );
			$this->method_description = sprintf(
				/* translators: %s: settings page URL */
				__( 'Let logged-in customers pay for an order using their store credit account balance. Enable and configure this from <a href="%s">Store Credit → Settings → Credit Redemption</a>.', 'relywp-store-credit-wallet' ),
				esc_url( admin_url( 'admin.php?page=sscp-settings' ) )
			);
			$this->has_fields = true;
			$this->supports   = sscp_credit_gateway_supports();

			$this->init_form_fields();
			$this->init_settings();

			// The plugin's own settings page is the single source of truth for whether
			// the method is offered and how it is labelled.
			$this->enabled = sscp_option_enabled( 'enable_credit_gateway' ) ? 'yes' : 'no';

			$title             = (string) sscp_get_option( 'credit_gateway_title' );
			$this->title       = '' !== $title ? $title : __( 'Store Credit', 'relywp-store-credit-wallet' );
			$this->description = (string) sscp_get_option( 'credit_gateway_description' );

			add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		}

		/**
		 * Minimal settings form - the real controls live on the plugin settings page.
		 */
		public function init_form_fields() {
			$this->form_fields = array(
				'sscp_notice' => array(
					'title'       => __( 'Store Credit', 'relywp-store-credit-wallet' ),
					'type'        => 'title',
					'description' => sprintf(
						/* translators: %s: settings page URL */
						__( 'This payment method is controlled from <a href="%s">Store Credit → Settings → Credit Redemption</a>.', 'relywp-store-credit-wallet' ),
						esc_url( admin_url( 'admin.php?page=sscp-settings' ) )
					),
				),
			);
		}

		/**
		 * Offer the method to any logged-in customer with an order to pay for.
		 *
		 * The method is shown even when the balance does not cover the order: the
		 * checkout then displays a message and blocks payment (via the client script
		 * and the woocommerce_checkout_process / process_payment guards) rather than
		 * hiding the option, so the customer understands why they cannot use it.
		 *
		 * @return bool
		 */
		public function is_available() {
			if ( 'yes' !== $this->enabled ) {
				return false;
			}

			if ( ! sscp_option_enabled( 'enable_credit_gateway' )
				|| ! sscp_account_credit_enabled() ) {
				return false;
			}

			if ( ! is_user_logged_in() ) {
				return false;
			}

			// Store credit can never buy store credit - see
			// sscp_gateway_cart_sells_credit() for why.
			if ( sscp_gateway_cart_sells_credit() ) {
				return false;
			}

			$payable = sscp_gateway_get_payable_total();
			if ( $payable <= 0 ) {
				/**
				 * Filter whether the method is offered when there is nothing to charge today.
				 *
				 * Normally a zero total leaves the balance nothing to pay. A subscription
				 * with a free trial is the exception: the customer is choosing how future
				 * renewals will be paid, so the method must still be selectable.
				 *
				 * @param bool $allow Whether to offer the method. Default false.
				 */
				return (bool) apply_filters( 'sscp_credit_gateway_allow_zero_total', false );
			}

			return true;
		}

		/**
		 * Description + current balance shown under the method on the classic checkout.
		 */
		public function payment_fields() {
			if ( '' !== (string) $this->description ) {
				echo wp_kses_post( wpautop( $this->description ) );
			}

			if ( ! is_user_logged_in() ) {
				return;
			}

			echo wp_kses(
				'<p class="sscp-gateway-balance">' . sprintf(
					/* translators: %s: formatted store credit balance */
					esc_html__( 'Your available balance: %s', 'relywp-store-credit-wallet' ),
					wp_kses_post( sscp_format_credit( sscp_get_balance( get_current_user_id() ) ) )
				) . '</p>',
				sscp_kses_allowed_html()
			);

			// When the balance cannot cover the order, warn the customer. The payment
			// fields re-render on every checkout update, so this tracks the current
			// total; the frontend script disables Place Order while this is shown, and
			// woocommerce_checkout_process blocks it server-side as the authority.
			if ( sscp_gateway_balance_shortfall() > 0 ) {
				echo '<p class="sscp-gateway-insufficient">' . esc_html( sscp_gateway_insufficient_message() ) . '</p>';

				// Offer a one-click way to put their available credit toward the order.
				if ( sscp_gateway_applicable_credit() > 0 ) {
					echo '<button type="button" class="button sscp-gateway-apply-credit">' . esc_html( sscp_gateway_apply_credit_label() ) . '</button>';
				}
			}
		}

		/**
		 * Whether the gateway has already recorded a credit charge against an order.
		 *
		 * A stored zero counts: it is the gateway's own record that an order which
		 * coupons covered in full was completed with nothing taken from the balance.
		 * Only a genuinely absent meta means "not yet paid through this gateway" (or
		 * an order that predates the meta). Both process_payment() and
		 * process_refund() read the value through here so they cannot disagree about
		 * what a zero means.
		 *
		 * @param WC_Order $order Order.
		 * @return bool
		 */
		protected function credit_charge_recorded( $order ) {
			$paid = $order->get_meta( '_sscp_paid_with_credit' );

			return '' !== $paid && null !== $paid;
		}

		/**
		 * Deduct the full order value from the customer's balance and complete payment.
		 *
		 * @param int $order_id Order ID.
		 * @return array
		 */
		public function process_payment( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return array( 'result' => 'failure' );
			}

			/**
			 * Short-circuit payment processing.
			 *
			 * Return a WooCommerce payment result array to handle the request instead
			 * of charging the balance - for example when WooCommerce Subscriptions
			 * calls this with a subscription to switch its payment method to store
			 * credit, where nothing is due today.
			 *
			 * @param array|null                $result  Null to continue normally.
			 * @param WC_Order                  $order   Order (or subscription).
			 * @param SSCP_Gateway_Store_Credit $gateway This gateway.
			 */
			$pre = apply_filters( 'sscp_credit_gateway_pre_process_payment', null, $order, $this );
			if ( is_array( $pre ) ) {
				return $pre;
			}

			$user_id = $order->get_user_id();
			if ( ! $user_id ) {
				wc_add_notice( __( 'You must be logged in to pay with store credit.', 'relywp-store-credit-wallet' ), 'error' );
				return array( 'result' => 'failure' );
			}

			// Last line of defence against paying for store credit with store credit.
			// is_available() already hides the method for such carts; this catches a
			// stale checkout session or a direct call to the order-pay endpoint.
			if ( sscp_order_sold_store_credit( $order ) ) {
				wc_add_notice( sscp_credit_purchase_message(), 'error' );
				return array( 'result' => 'failure' );
			}

			// Serialise on the order and bail if it has already been paid from the
			// balance, so a double-submit (a double-click, or two concurrent posts to
			// the order-pay page of a pending order) cannot debit the balance twice for
			// one order. Genuine contention IS that concurrent submission - refuse it.
			$lock_key = 'order_gateway_pay_' . $order->get_id();
			$lock     = sscp_acquire_lock_guarded( $lock_key );
			if ( false === $lock ) {
				wc_add_notice( __( 'This order is already being processed. Please wait a moment.', 'relywp-store-credit-wallet' ), 'error' );
				return array( 'result' => 'failure' );
			}
			$locked = ( 'locked' === $lock );

			// Re-read through a cold cache so a concurrent request that has just
			// paid this order is seen (the pre-lock load primed the order caches).
			sscp_refresh_order_cache( $order_id );
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				if ( $locked ) {
					sscp_release_lock( $lock_key );
				}
				return array( 'result' => 'failure' );
			}

			if ( $this->credit_charge_recorded( $order ) ) {
				if ( $locked ) {
					sscp_release_lock( $lock_key );
				}
				// Already paid from store credit - treat the resubmission as success.
				// Includes a recorded zero charge, so a double-submit of an order that
				// coupons covered in full does not run payment_complete() twice.
				return array(
					'result'   => 'success',
					'redirect' => $this->get_return_url( $order ),
				);
			}

			// A redemption discount fee on the order is either *funded* - the checkout
			// capture already deducted its amount from the balance (an order that failed
			// payment and is being retried from the order-pay page) - or *unfunded* (the
			// capture skipped deduction because this gateway was the recorded payment
			// method). A funded fee must be kept: its discount is already paid for, so
			// the gateway charges the discounted total and the two deductions add up to
			// exactly the full order value. Stripping it would charge the full total on
			// top of the earlier deduction - a double debit. An unfunded fee is an
			// unbacked discount, so it is removed and the full order value is charged.
			$funded_credit = 0.0;
			if ( ! $order->get_meta( '_sscp_credit_redeemed_restored' ) ) {
				$funded_credit = round( (float) $order->get_meta( '_sscp_credit_redeemed' ), 4 );
			}

			if ( $funded_credit <= 0 ) {
				$fee_removed = sscp_remove_credit_fee_items( $order );

				// Credit already handed back after a failed payment: the discount it
				// funded is gone, so drop the redemption record too. Otherwise the
				// paid-order backstop (sscp_settle_restored_credit_on_paid()) would
				// take that credit again on top of the full total charged here.
				if ( $order->get_meta( '_sscp_credit_redeemed_restored' ) ) {
					$order->delete_meta_data( '_sscp_credit_redeemed_restored' );
					$order->update_meta_data( '_sscp_credit_redeemed', 0 );
					$order->update_meta_data( '_sscp_credit_redeemed_breakdown', array( 'account' => 0 ) );
				}

				if ( $fee_removed ) {
					$order->calculate_totals( true );
				}
			}

			$total = round( (float) $order->get_total(), 4 );

			// Fully covered by coupons/vouchers - nothing to charge.
			if ( $total <= 0 ) {
				// Record the (zero) credit charge explicitly so process_refund() has an
				// unambiguous signal. Without it the meta is simply absent, and a refund
				// would fall through to the live-exchange-rate branch meant for orders
				// paid before the meta existed.
				$order->update_meta_data( '_sscp_paid_with_credit', 0 );
				$order->update_meta_data( '_sscp_paid_with_credit_currency', $order->get_currency() );
				$order->save();

				$order->payment_complete();
				if ( $locked ) {
					sscp_release_lock( $lock_key );
				}
				if ( function_exists( 'WC' ) && WC()->cart ) {
					WC()->cart->empty_cart();
				}
				return array(
					'result'   => 'success',
					'redirect' => $this->get_return_url( $order ),
				);
			}

			$total_base = round( sscp_mc_convert_to_base( $total, $order->get_currency() ), 4 );

			$note = sprintf(
				/* translators: %s: order number */
				__( 'Store credit payment for order #%s', 'relywp-store-credit-wallet' ),
				$order->get_order_number()
			);

			// Atomic, all-or-nothing deduction: guards against the balance changing
			// between the availability check and payment (double tabs, concurrent orders).
			$ok = sscp_deduct_balance_if_available( $user_id, $total_base, 'spend', $note, array( 'order_id' => $order_id ) );

			if ( ! $ok ) {
				if ( $locked ) {
					sscp_release_lock( $lock_key );
				}
				wc_add_notice( __( 'Your store credit balance does not cover this order. Please choose another payment method.', 'relywp-store-credit-wallet' ), 'error' );
				return array( 'result' => 'failure' );
			}

			$order->update_meta_data( '_sscp_paid_with_credit', $total_base );
			$order->update_meta_data( '_sscp_paid_with_credit_currency', $order->get_currency() );
			$order->add_order_note( sprintf(
				/* translators: %s: formatted amount of store credit */
				__( 'Order paid with %s of store credit.', 'relywp-store-credit-wallet' ),
				wp_strip_all_tags( sscp_format_credit( $total_base ) )
			) );
			$order->save();

			// This gateway is the single deduction; ensure the redemption-tool capture
			// does not also run for this order.
			sscp_clear_redemption_session();

			$order->payment_complete();

			if ( $locked ) {
				sscp_release_lock( $lock_key );
			}

			if ( function_exists( 'WC' ) && WC()->cart ) {
				WC()->cart->empty_cart();
			}

			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		/**
		 * Refund a store-credit-paid order back to the customer's balance.
		 *
		 * @param int        $order_id Order ID.
		 * @param float|null $amount   Amount to refund (order currency).
		 * @param string     $reason   Reason.
		 * @return bool|WP_Error
		 */
		public function process_refund( $order_id, $amount = null, $reason = '' ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return new WP_Error( 'sscp_refund_no_order', __( 'Order not found.', 'relywp-store-credit-wallet' ) );
			}

			$user_id = $order->get_user_id();
			if ( ! $user_id ) {
				return new WP_Error( 'sscp_refund_no_user', __( 'This order has no customer account to refund store credit to.', 'relywp-store-credit-wallet' ) );
			}

			$amount = round( (float) $amount, 4 );
			if ( $amount <= 0 ) {
				return new WP_Error( 'sscp_refund_amount', __( 'Invalid refund amount.', 'relywp-store-credit-wallet' ) );
			}

			// Convert the refund (in the order's currency) to base credit using the rate
			// the order was actually paid at - derived from the amount debited at
			// purchase (_sscp_paid_with_credit, in base) relative to the order total -
			// rather than the live exchange rate, which may have moved since. This keeps
			// the credit returned equal to the credit taken. Legacy orders with no stored
			// base amount fall back to a live conversion.
			$paid_base   = (float) $order->get_meta( '_sscp_paid_with_credit' );
			$order_total = (float) $order->get_total();

			// A stored zero is a positive statement, not a missing value: the gateway
			// recorded that it charged no credit because coupons/vouchers already
			// covered the order. Only a genuinely absent meta is a legacy order that
			// should fall through to the live-rate conversion below.
			if ( $this->credit_charge_recorded( $order ) && $paid_base <= 0 ) {
				return new WP_Error( 'sscp_refund_nothing', __( 'No store credit was charged for this order.', 'relywp-store-credit-wallet' ) );
			}

			if ( $paid_base > 0 && $order_total > 0 ) {
				$amount_base = round( $paid_base * ( $amount / $order_total ), 4 );
			} else {
				$amount_base = round( sscp_mc_convert_to_base( $amount, $order->get_currency() ), 4 );
			}

			// Never restore more than was actually debited from the balance.
			$restored = (float) $order->get_meta( '_sscp_paid_with_credit_restored' );
			if ( $paid_base > 0 ) {
				$remaining   = round( max( 0, $paid_base - $restored ), 4 );
				$amount_base = min( $amount_base, $remaining );
			}

			if ( $amount_base <= 0 ) {
				return new WP_Error( 'sscp_refund_nothing', __( 'No store credit remains to refund for this order.', 'relywp-store-credit-wallet' ) );
			}

			sscp_add_credit(
				$user_id,
				$amount_base,
				sprintf(
					/* translators: %s: order number */
					__( 'Refund to store credit for order #%s', 'relywp-store-credit-wallet' ),
					$order->get_order_number()
				),
				array(
					'type'     => 'refund',
					'order_id' => $order_id,
				)
			);

			$order->update_meta_data( '_sscp_paid_with_credit_restored', round( $restored + $amount_base, 4 ) );
			$order->add_order_note( sprintf(
				/* translators: %s: formatted amount */
				__( '%s refunded to the customer\'s store credit balance.', 'relywp-store-credit-wallet' ),
				wp_strip_all_tags( sscp_format_credit( $amount_base ) )
			) );
			$order->save();

			return true;
		}
	}
}
add_action( 'plugins_loaded', 'sscp_load_credit_gateway_class', 11 );

/* -------------------------------------------------------------------------
 * Helpers
 * ---------------------------------------------------------------------- */

/**
 * The features the store credit gateway declares to WooCommerce.
 *
 * With WooCommerce Subscriptions active the gateway always declares the features
 * a subscription already paid with store credit needs to stay manageable -
 * cancelling, suspending, date and amount changes - so those subscriptions keep
 * working whatever else is switched on. Offering the method for new subscriptions
 * ('subscriptions') is added separately by the subscriptions module.
 *
 * @return string[]
 */
function sscp_credit_gateway_supports() {
	$supports = array( 'products', 'refunds' );

	if ( function_exists( 'wcs_is_subscription' ) ) {
		$supports = array_merge(
			$supports,
			array(
				'subscription_cancellation',
				'subscription_suspension',
				'subscription_reactivation',
				'subscription_amount_changes',
				'subscription_date_changes',
				'subscription_payment_method_change_admin',
				'multiple_subscriptions',
			)
		);
	}

	/**
	 * Filter the features the store credit gateway supports.
	 *
	 * @param string[] $supports Feature names.
	 */
	return array_values( array_unique( (array) apply_filters( 'sscp_credit_gateway_supports', $supports ) ) );
}

/**
 * The order value (in the active currency) the gateway must charge.
 *
 * @return float
 */
function sscp_gateway_get_payable_total() {
	/**
	 * Filter the amount the store credit gateway would charge right now.
	 *
	 * @param float $payable Amount in the active currency.
	 */
	return (float) apply_filters( 'sscp_gateway_payable_total', sscp_gateway_calculate_payable_total() );
}

/**
 * Work out the order value (in the active currency) the gateway must charge.
 *
 * Selecting the gateway suppresses the account-credit redemption discount fee, so
 * any fee currently applied is added back to reflect the full order value.
 *
 * @return float
 */
function sscp_gateway_calculate_payable_total() {
	if ( function_exists( 'WC' ) && WC()->cart && ! WC()->cart->is_empty() ) {
		$total = (float) WC()->cart->get_total( 'edit' );

		foreach ( WC()->cart->get_fees() as $fee ) {
			if ( isset( $fee->name ) && $fee->name === sscp_get_credit_fee_label() && (float) $fee->total < 0 ) {
				$total += abs( (float) $fee->total );
				if ( isset( $fee->tax ) ) {
					$total += abs( (float) $fee->tax );
				}
			}
		}

		return round( max( 0, $total ), 2 );
	}

	// "Pay for order" page (e.g. retrying a failed order) has no cart.
	$order = sscp_gateway_get_order_pay_order();
	if ( $order ) {
		$total = (float) $order->get_total();

		// Mirror process_payment(): an unfunded redemption fee (no credit was
		// captured for this order) is stripped at payment time, so the customer
		// must cover the full value; a funded fee stays and its discount stands.
		$funded = $order->get_meta( '_sscp_credit_redeemed_restored' ) ? 0.0 : (float) $order->get_meta( '_sscp_credit_redeemed' );
		if ( $funded <= 0 ) {
			foreach ( $order->get_items( 'fee' ) as $fee_item ) {
				if ( sscp_is_credit_fee_item( $fee_item ) ) {
					$total += abs( (float) $fee_item->get_total() ) + abs( (float) $fee_item->get_total_tax() );
				}
			}
		}

		return round( max( 0, $total ), 2 );
	}

	return 0.0;
}

/**
 * Whether the current cart (or the order on the pay page) is selling store credit.
 *
 * Buying credit with credit is at best a no-op, and whenever the purchase is
 * discounted - a PRO bulk-discount tier, a discounted fixed voucher amount, a
 * gift card priced below its face value - it mints credit from nothing: pay 90
 * from the balance, receive 100 back, repeat. The redemption tool holds these
 * lines back from its ceiling (see sscp_get_cart_credit_purchase_total()); this
 * gateway pays the whole order, so it is withdrawn entirely instead.
 *
 * @return bool
 */
function sscp_gateway_cart_sells_credit() {
	if ( function_exists( 'WC' ) && WC()->cart && ! WC()->cart->is_empty() ) {
		return sscp_cart_has_credit_purchase( WC()->cart );
	}

	// "Pay for order" page (e.g. retrying a failed order) has no cart. The order-side
	// check already exists for the refund-to-credit tool, which withholds itself from
	// these orders for the same reason.
	$order = sscp_gateway_get_order_pay_order();

	return ( $order )
		? sscp_order_sold_store_credit( $order )
		: false;
}

/**
 * How much more store credit (in the active currency) the current customer would
 * need to pay the order in full with the gateway. 0 when the balance covers it (or
 * there is nothing to pay / no customer).
 *
 * @return float
 */
function sscp_gateway_balance_shortfall() {
	if ( ! is_user_logged_in() ) {
		return 0.0;
	}

	$payable = sscp_gateway_get_payable_total();
	if ( $payable <= 0 ) {
		return 0.0;
	}

	$balance = (float) sscp_mc_convert( sscp_get_balance( get_current_user_id() ) );
	$short   = $payable - $balance;

	// Tiny float tolerance mirrors the gateway's availability/deduction checks.
	return $short > 0.0001 ? round( $short, 2 ) : 0.0;
}

/**
 * The message shown when the balance cannot cover the order. Shared by the classic
 * payment fields, the block checkout data and the server-side validation so all
 * three read the same wording.
 *
 * @return string
 */
function sscp_gateway_insufficient_message() {
	return __( 'Your store credit balance does not cover this order total. You can apply what you have and pay the rest another way, or choose another payment method.', 'relywp-store-credit-wallet' );
}

/**
 * The store credit (active currency) that can be applied to the current cart - the
 * smaller of the customer's balance and the cart's redeemable maximum. 0 when there
 * is nothing to apply or no customer.
 *
 * @return float
 */
function sscp_gateway_applicable_credit() {
	if ( ! is_user_logged_in() || ! sscp_account_credit_enabled() ) {
		return 0.0;
	}

	$balance_active = (float) sscp_mc_convert( sscp_get_balance( get_current_user_id() ) );
	$max_active     = (float) sscp_get_cart_redeemable_max();

	return round( max( 0, min( $balance_active, $max_active ) ), 2 );
}

/**
 * Label for the "apply my available credit" button, including the amount that will
 * be applied (in the active currency).
 *
 * @return string
 */
function sscp_gateway_apply_credit_label() {
	return sprintf(
		/* translators: %s: amount of store credit that will be applied */
		__( 'Apply my %s credit to this order', 'relywp-store-credit-wallet' ),
		wp_strip_all_tags( sscp_format_credit( sscp_gateway_applicable_credit(), array(), false ) )
	);
}

/**
 * AJAX: apply the customer's available store credit to the current order as a partial
 * redemption, and move them off the store-credit gateway to another available method.
 *
 * The gateway suppresses the redemption discount while it is the chosen method (it is
 * meant to pay the whole order), so applying credit only has an effect once the
 * customer is on another method. Switching here means the applied credit discounts the
 * order and they can pay the remainder with that method.
 */
function sscp_ajax_gateway_apply_available_credit() {
	check_ajax_referer( 'sscp_redeem_nonce', 'nonce' );

	if ( ! is_user_logged_in() || ! sscp_account_credit_enabled() ) {
		wp_send_json_error( array( 'message' => __( 'Store credit is not available.', 'relywp-store-credit-wallet' ) ) );
	}

	// Enforce the same rules as the redemption tool's apply endpoint. Without
	// them this handler stores a selection the fee layer then suppresses, and
	// the customer is told credit was applied when no discount actually landed.
	if ( ! sscp_can_combine_credit_types() && sscp_cart_has_voucher_coupon() ) {
		wp_send_json_error( array( 'message' => sscp_combine_credit_types_message() ) );
	}

	if ( sscp_cart_has_credit_purchase() ) {
		wp_send_json_error( array( 'message' => sscp_credit_purchase_message() ) );
	}

	// Largest amount the balance and the cart's redemption cap allow (base currency).
	$balance  = (float) sscp_get_balance( get_current_user_id() );
	$max_base = (float) sscp_mc_convert_to_base( sscp_get_cart_redeemable_max() );
	$amount   = round( max( 0, min( $balance, $max_base ) ), 2 );

	if ( $amount <= 0 ) {
		wp_send_json_error( array( 'message' => __( 'Your store credit cannot be applied to this order.', 'relywp-store-credit-wallet' ) ) );
	}

	$min = (float) sscp_get_option( 'min_redemption_amount' );
	if ( $min > 0 && $amount < $min ) {
		/* translators: %s: minimum amount */
		wp_send_json_error( array( 'message' => sprintf( __( 'The minimum amount you can redeem is %s.', 'relywp-store-credit-wallet' ), wp_strip_all_tags( sscp_format_credit( $min ) ) ) ) );
	}

	$selection            = sscp_get_redemption_session();
	$selection['account'] = $amount;
	sscp_set_redemption_session( $selection );

	// Move to the first other available payment method so the discount is not
	// suppressed. The classic checkout also switches the selected radio client-side;
	// this keeps the server session in step and covers the block checkout reload.
	if ( function_exists( 'WC' ) && WC()->session && WC()->payment_gateways() ) {
		foreach ( WC()->payment_gateways()->get_available_payment_gateways() as $gateway_id => $gateway ) {
			if ( SSCP_CREDIT_GATEWAY_ID !== $gateway_id ) {
				WC()->session->set( 'chosen_payment_method', $gateway_id );
				break;
			}
		}
	}

	wp_send_json_success( array(
		'amount' => sscp_mc_convert( $amount ),
	) );
}
add_action( 'wp_ajax_sscp_gateway_apply_available_credit', 'sscp_ajax_gateway_apply_available_credit' );

/**
 * Block the classic checkout when store credit is chosen but the balance is short.
 *
 * is_available() now offers the method regardless of balance so the customer can see
 * why it cannot be used, so this is the authoritative gate that stops an underfunded
 * order being placed. The block checkout is guarded client-side (onCheckoutValidation)
 * and by process_payment().
 */
function sscp_gateway_validate_balance_on_checkout() {
	// Nonce is verified by WooCommerce before woocommerce_checkout_process fires.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing
	$method = isset( $_POST['payment_method'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_method'] ) ) : '';
	if ( SSCP_CREDIT_GATEWAY_ID !== $method ) {
		return;
	}

	if ( ! is_user_logged_in() ) {
		wc_add_notice( __( 'Please log in to pay with store credit.', 'relywp-store-credit-wallet' ), 'error' );
		return;
	}

	if ( sscp_gateway_cart_sells_credit() ) {
		wc_add_notice( sscp_credit_purchase_message(), 'error' );
		return;
	}

	if ( sscp_gateway_balance_shortfall() > 0 ) {
		wc_add_notice( sscp_gateway_insufficient_message(), 'error' );
	}
}
add_action( 'woocommerce_checkout_process', 'sscp_gateway_validate_balance_on_checkout' );

/**
 * Resolve the order on the "pay for order" page, if the current user owns it.
 *
 * @return WC_Order|null
 */
function sscp_gateway_get_order_pay_order() {
	global $wp;

	if ( empty( $wp->query_vars['order-pay'] ) ) {
		return null;
	}

	$order_id = absint( $wp->query_vars['order-pay'] );
	if ( ! $order_id ) {
		return null;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order || (int) $order->get_user_id() !== get_current_user_id() ) {
		return null;
	}

	return $order;
}

/* -------------------------------------------------------------------------
 * Cancellation / refund restore
 * ---------------------------------------------------------------------- */

/**
 * Return any un-refunded store-credit-gateway payment to the balance when an order
 * is cancelled or set to refunded outside of a gateway refund.
 *
 * A gateway refund (the admin "Refund" button) already restores its amount via
 * process_refund() and updates _sscp_paid_with_credit_restored, so a subsequent
 * "refunded" status change finds nothing left to return.
 *
 * @param int $order_id Order ID.
 */
function sscp_gateway_restore_paid_credit( $order_id ) {
	$order_id = $order_id instanceof WC_Order ? $order_id->get_id() : absint( $order_id );
	$order    = wc_get_order( $order_id );

	if ( ! $order || SSCP_CREDIT_GATEWAY_ID !== $order->get_payment_method() ) {
		return;
	}

	if ( (float) $order->get_meta( '_sscp_paid_with_credit' ) <= 0 ) {
		return;
	}

	// Serialise per order so a duplicated callback cannot restore twice.
	// Contention means the duplicate is mid-restore - skip, don't race it.
	$lock_key = 'order_credit_gateway_restore_' . $order_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	// Cold-cache re-read so a just-finished concurrent restore is seen.
	sscp_refresh_order_cache( $order_id );
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$paid      = (float) $order->get_meta( '_sscp_paid_with_credit' );
	$restored  = (float) $order->get_meta( '_sscp_paid_with_credit_restored' );
	$remaining = round( $paid - $restored, 4 );

	if ( $remaining <= 0 ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$user_id = $order->get_user_id();
	if ( $user_id ) {
		sscp_add_credit(
			$user_id,
			$remaining,
			sprintf(
				/* translators: %s: order number */
				__( 'Store credit returned from order #%s', 'relywp-store-credit-wallet' ),
				$order->get_order_number()
			),
			array(
				'type'     => 'refund',
				'order_id' => $order_id,
			)
		);
		$order->update_meta_data( '_sscp_paid_with_credit_restored', round( $restored + $remaining, 4 ) );
		$order->save();
	}

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
add_action( 'woocommerce_order_status_cancelled', 'sscp_gateway_restore_paid_credit', 20 );
add_action( 'woocommerce_order_status_refunded', 'sscp_gateway_restore_paid_credit', 20 );

/* -------------------------------------------------------------------------
 * Keep WooCommerce → Payments in sync with the plugin settings
 * ---------------------------------------------------------------------- */

/**
 * Mirror the plugin's gateway settings into the WooCommerce gateway option so the
 * WooCommerce → Payments screen reflects the current enabled state / labels.
 *
 * @param array $options Saved plugin options.
 */
function sscp_sync_credit_gateway_settings( $options ) {
	$key = 'woocommerce_' . SSCP_CREDIT_GATEWAY_ID . '_settings';
	$gw  = get_option( $key, array() );
	if ( ! is_array( $gw ) ) {
		$gw = array();
	}

	$gw['enabled']     = ! empty( $options['enable_credit_gateway'] ) ? 'yes' : 'no';
	$gw['title']       = isset( $options['credit_gateway_title'] ) ? $options['credit_gateway_title'] : __( 'Store Credit', 'relywp-store-credit-wallet' );
	$gw['description'] = isset( $options['credit_gateway_description'] ) ? $options['credit_gateway_description'] : '';

	update_option( $key, $gw );
}
add_action( 'sscp_settings_saved', 'sscp_sync_credit_gateway_settings' );

/* -------------------------------------------------------------------------
 * Block-based Cart / Checkout support
 * ---------------------------------------------------------------------- */

/**
 * Register the gateway with the WooCommerce Blocks checkout.
 */
function sscp_register_credit_gateway_blocks() {
	if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
		return;
	}

	if ( ! class_exists( 'SSCP_Gateway_Store_Credit_Blocks' ) ) {

		/**
		 * Blocks integration for the store credit gateway.
		 */
		class SSCP_Gateway_Store_Credit_Blocks extends Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {

			/**
			 * Payment method name (must match the gateway id, SSCP_CREDIT_GATEWAY_ID).
			 *
			 * @var string
			 */
			protected $name = 'sscp_store_credit';

			/**
			 * Initialize.
			 */
			public function initialize() {
				$this->settings = array();
			}

			/**
			 * Whether the method is active (registered) on the block checkout.
			 *
			 * @return bool
			 */
			public function is_active() {
				return sscp_option_enabled( 'enable_credit_gateway' )
					&& sscp_account_credit_enabled();
			}

			/**
			 * Register and return the front-end script handle(s).
			 *
			 * @return array
			 */
			public function get_payment_method_script_handles() {
				wp_register_script(
					'sscp-gateway-blocks',
					SSCP_PLUGIN_URL . 'assets/js/gateway-blocks.js',
					array( 'wc-blocks-registry', 'wp-element', 'wp-html-entities' ),
					SSCP_VERSION,
					true
				);
				return array( 'sscp-gateway-blocks' );
			}

			/**
			 * Data passed to the front-end script.
			 *
			 * @return array
			 */
			public function get_payment_method_data() {
				$title         = (string) sscp_get_option( 'credit_gateway_title' );
				$balance_txt   = '';
				$balance_value = 0.0;
				if ( is_user_logged_in() ) {
					$balance       = sscp_get_balance( get_current_user_id() );
					$balance_txt   = wp_strip_all_tags( sscp_format_credit( $balance ) );
					// Active-currency value so the front-end can compare it to the cart total.
					$balance_value = round( (float) sscp_mc_convert( $balance ), 2 );
				}

				return array(
					'title'        => '' !== $title ? $title : __( 'Store Credit', 'relywp-store-credit-wallet' ),
					'description'  => (string) sscp_get_option( 'credit_gateway_description' ),
					'balance'      => $balance_txt,
					'balanceValue' => $balance_value,
					'balanceLabel' => __( 'Your available balance:', 'relywp-store-credit-wallet' ),
					// The method is offered to any logged-in customer; the script shows a
					// message and blocks checkout when the balance is short rather than
					// hiding it, so it needs to know both facts.
					'loggedIn'            => is_user_logged_in(),
					// Mirror the classic is_available() gates the block checkout
					// otherwise misses: a cart selling store credit can never pay
					// with it, and a zero payable total leaves nothing to charge.
					'sellsCredit'         => sscp_gateway_cart_sells_credit(),
					'payable'             => sscp_gateway_get_payable_total(),
					'insufficientMessage' => sscp_gateway_insufficient_message(),
					// Lets the "apply my credit" button (shown when short) put the
					// customer's available balance toward the order via AJAX.
					'ajaxUrl'             => admin_url( 'admin-ajax.php' ),
					'applyNonce'          => wp_create_nonce( 'sscp_redeem_nonce' ),
					'applicableCredit'    => sscp_gateway_applicable_credit(),
					'applyCreditLabel'    => sscp_gateway_apply_credit_label(),
					// The gateway always charges the full order value, adding back any
					// redemption discount fee. The script adds that fee (matched by label)
					// back to the block total so "insufficient" compares against what the
					// gateway would actually charge, not the discounted total.
					'feeLabel'            => sscp_get_credit_fee_label(),
					// Mirrors the classic sscp_credit_gateway_allow_zero_total filter,
					// e.g. so a free-trial subscription can still choose store credit
					// for its future renewals.
					'allowZeroTotal'      => (bool) apply_filters( 'sscp_credit_gateway_allow_zero_total', false ),
					'supports'            => $this->get_supported_features(),
				);
			}

			/**
			 * Features the method supports on the block checkout - the same list the
			 * classic gateway declares, so subscription carts see it too.
			 *
			 * @return string[]
			 */
			public function get_supported_features() {
				return sscp_credit_gateway_supports();
			}
		}
	}

	add_action(
		'woocommerce_blocks_payment_method_type_registration',
		function ( $registry ) {
			$registry->register( new SSCP_Gateway_Store_Credit_Blocks() );
		}
	);
}
add_action( 'woocommerce_blocks_loaded', 'sscp_register_credit_gateway_blocks' );
