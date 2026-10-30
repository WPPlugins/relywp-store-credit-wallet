<?php
/**
 * WooCommerce Subscriptions compatibility (core).
 *
 * Keeps the redemption tool, the store credit gateway and credit-holding orders
 * correct when WooCommerce Subscriptions is active:
 *
 * - Credit redeemed at checkout pays for that order only. It is never copied onto
 *   the subscription, so renewals are not discounted by credit that was only
 *   deducted once.
 * - Subscriptions and renewal orders that picked up such a discount before this
 *   was fixed have it removed at their next renewal.
 * - Renewals paid through the cart (manual renewals, failed renewals) carry any
 *   credit already applied over to the cart, where the customer can change it.
 *
 * Paying renewals from the balance and applying credit to renewals automatically
 * are part of the PRO subscriptions module (premium-files/functions-subscriptions.php).
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether WooCommerce Subscriptions is active.
 *
 * @return bool
 */
function sscp_wcs_active() {
	return function_exists( 'wcs_is_subscription' ) && function_exists( 'wcs_order_contains_renewal' );
}

/**
 * Keep the redemption discount on a renewal cart.
 *
 * WooCommerce Subscriptions removes every fee from a renewal cart that was not
 * already on the renewal order. The discount the customer applies with the
 * redemption tool is not a recurring fee - it is how they pay for this renewal -
 * so it is kept. The recurring carts are left alone: credit must never recur.
 *
 * @param bool    $is_recurring Whether WooCommerce Subscriptions keeps the fee.
 * @param object  $fee          Cart fee.
 * @param WC_Cart $cart         Cart being calculated.
 * @return bool
 */
function sscp_wcs_keep_credit_fee_on_renewal_cart( $is_recurring, $fee, $cart ) {
	if ( is_object( $cart ) && ! empty( $cart->recurring_cart_key ) ) {
		return $is_recurring;
	}

	if ( is_object( $fee ) && isset( $fee->name ) && $fee->name === sscp_get_credit_fee_label() && (float) $fee->amount < 0 ) {
		return true;
	}

	return $is_recurring;
}
add_filter( 'woocommerce_subscriptions_is_recurring_fee', 'sscp_wcs_keep_credit_fee_on_renewal_cart', 10, 3 );

/**
 * Stop an order's store credit line being copied into a renewal, resubscribe or
 * initial-payment cart.
 *
 * WooCommerce Subscriptions rebuilds these carts from an existing order, fees
 * included. A copied credit discount would be a second, unfunded discount next to
 * whatever the redemption tool applies, so it is dropped from the in-memory order
 * (the saved order is not changed). Credit the order was holding is carried over
 * separately - see sscp_wcs_release_renewal_credit_to_cart().
 *
 * @param WC_Order $order Order the cart is being built from (by reference).
 */
function sscp_wcs_strip_credit_fee_from_cart_setup( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return;
	}

	foreach ( $order->get_items( 'fee' ) as $item_id => $fee_item ) {
		if ( sscp_is_credit_fee_item( $fee_item ) ) {
			$order->remove_item( $item_id );
		}
	}
}
add_action( 'woocommerce_adjust_order_fees_for_setup_cart_for_subscription_renewal', 'sscp_wcs_strip_credit_fee_from_cart_setup', 10, 1 );
add_action( 'woocommerce_adjust_order_fees_for_setup_cart_for_subscription_resubscribe', 'sscp_wcs_strip_credit_fee_from_cart_setup', 10, 1 );
add_action( 'woocommerce_adjust_order_fees_for_setup_cart_for_subscription_initial_payment', 'sscp_wcs_strip_credit_fee_from_cart_setup', 10, 1 );

/**
 * Carry a renewal order's credit over to the cart when the customer pays it there.
 *
 * Paying a pending or failed renewal sends the customer through the cart and
 * checkout, which rebuild the order from scratch. Any credit the order already
 * holds is handed back to the balance, its discount is removed from the saved
 * order, and the same amount is pre-selected in the redemption tool - so the
 * customer sees it applied and can keep, change or remove it before paying.
 *
 * @param WC_Subscription[] $subscriptions Subscriptions being renewed.
 * @param WC_Order          $order         Renewal order being paid.
 */
function sscp_wcs_release_renewal_credit_to_cart( $subscriptions, $order ) {
	if ( ! $order instanceof WC_Order || ! $order->get_meta( '_sscp_credit_redeemed_deducted' ) ) {
		return;
	}

	// Pre-select what was handed back now, or the credit a failed payment already
	// returned. Nothing is pre-selected when the order was locked by another
	// request: the selection would otherwise stay in the session and be applied
	// to the customer's next, unrelated cart.
	$restored = $order->get_meta( '_sscp_credit_redeemed_restored' )
		? round( min( sscp_order_redeemed_credit_unreturned( $order ), sscp_order_credit_spent_in_ledger( $order->get_id() ) ), 4 )
		: 0.0;
	$released = round( (float) sscp_release_order_redemption( $order, true ), 4 );
	$amount   = $released > 0 ? $released : $restored;

	if ( $amount > 0 && sscp_account_credit_enabled() && function_exists( 'WC' ) && WC()->session ) {
		$selection            = sscp_get_redemption_session();
		$selection['account'] = $amount;
		sscp_set_redemption_session( $selection );
	}
}
add_action( 'wcs_before_renewal_setup_cart_subscriptions', 'sscp_wcs_release_renewal_credit_to_cart', 10, 2 );

/**
 * Whether a meta key is a store credit record that belongs to one order only.
 *
 * Almost every `_sscp_*` key on an order records what happened to that order:
 * credit redeemed and returned, credit paid through the gateway, cashback,
 * top-ups and gifts awarded, vouchers used. Only a few describe the subscription
 * itself and may travel with it.
 *
 * @param string $key Meta key.
 * @return bool
 */
function sscp_wcs_is_order_only_meta_key( $key ) {
	if ( ! is_string( $key ) || 0 !== strpos( $key, '_sscp_' ) ) {
		return false;
	}

	/**
	 * Filter the store credit meta keys that belong to a subscription rather
	 * than to one order, and are copied with it.
	 *
	 * @param string[] $keys Meta keys.
	 */
	$subscription_keys = (array) apply_filters( 'sscp_wcs_subscription_meta_keys', array( '_sscp_renewal_credit', '_sscp_subs_low_balance_reminded' ) );

	return ! in_array( $key, $subscription_keys, true );
}

/**
 * Stop WooCommerce Subscriptions copying an order's store credit records.
 *
 * WooCommerce Subscriptions copies an order's meta onto the subscription created
 * from it, and the subscription's meta onto every renewal, resubscribe and
 * early-renewal order. Copied redemption records would make each renewal look as
 * if it had already taken credit, so cancelling or failing it would hand back
 * credit it never took, and the cart carry-over would release that credit again.
 * The other records (gateway payment, cashback, awards) would make a renewal look
 * already charged or already credited.
 *
 * @param array $data Meta to copy, keyed by meta key.
 * @return array
 */
function sscp_wcs_exclude_order_meta_from_copy( $data ) {
	if ( ! is_array( $data ) ) {
		return $data;
	}

	foreach ( array_keys( $data ) as $key ) {
		if ( sscp_wcs_is_order_only_meta_key( $key ) ) {
			unset( $data[ $key ] );
		}
	}

	return $data;
}
add_filter( 'wc_subscriptions_object_data', 'sscp_wcs_exclude_order_meta_from_copy' );

/**
 * Remove store credit discount lines from an order and recalculate its totals.
 *
 * Tax lines are rebuilt from the remaining items rather than recalculated from
 * the current tax rates, so nothing else on the order changes.
 *
 * @param WC_Abstract_Order $order Order or subscription.
 * @return bool Whether anything was removed.
 */
function sscp_wcs_strip_credit_fee_lines( $order ) {
	if ( ! sscp_remove_credit_fee_items( $order ) ) {
		return false;
	}

	$order->update_taxes();
	$order->calculate_totals( false );

	return true;
}

/**
 * Remove a store credit discount copied onto a new renewal order.
 *
 * Before recurring carts were excluded, credit applied at sign-up could be saved
 * on the subscription and copied onto each renewal, discounting it with credit
 * that was never deducted. A freshly created renewal cannot legitimately hold a
 * credit discount yet, so any such line is removed from the renewal and from the
 * subscription so it stops recurring. Runs before the PRO module applies credit
 * to renewals itself.
 *
 * @param WC_Order        $renewal_order Renewal order.
 * @param WC_Subscription $subscription  Subscription being renewed.
 * @return WC_Order
 */
function sscp_wcs_strip_inherited_credit_from_renewal( $renewal_order, $subscription ) {
	if ( ! $renewal_order instanceof WC_Order ) {
		return $renewal_order;
	}

	// A gateway that bills the subscription itself (PayPal Standard) keeps
	// charging the amount it was set up with. Removing the discount here would
	// only make the store's totals disagree with what was actually charged, so it
	// is left for the merchant to change at the gateway.
	if ( is_object( $subscription ) && method_exists( $subscription, 'payment_method_supports' ) && $subscription->payment_method_supports( 'gateway_scheduled_payments' ) ) {
		foreach ( $renewal_order->get_items( 'fee' ) as $fee_item ) {
			if ( sscp_is_credit_fee_item( $fee_item ) ) {
				$renewal_order->add_order_note( __( 'This renewal carries a store credit discount copied from the subscription. The payment gateway bills this subscription itself, so the discount was left in place to match what it charged. Update the recurring amount at the gateway to stop discounting future renewals.', 'relywp-store-credit-wallet' ) );
				break;
			}
		}

		return $renewal_order;
	}

	if ( sscp_wcs_strip_credit_fee_lines( $renewal_order ) ) {
		$renewal_order->add_order_note( __( 'Removed a store credit discount copied from the subscription. Store credit used at sign-up applies to that order only and is not a recurring discount.', 'relywp-store-credit-wallet' ) );
	}

	if ( is_object( $subscription ) && function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $subscription ) && sscp_wcs_strip_credit_fee_lines( $subscription ) ) {
		$subscription->add_order_note( __( 'Removed a store credit discount from the recurring total. Store credit used at sign-up applies to that order only, so renewals are charged the full recurring amount.', 'relywp-store-credit-wallet' ) );
	}

	return $renewal_order;
}
add_filter( 'wcs_renewal_order_created', 'sscp_wcs_strip_inherited_credit_from_renewal', 5, 2 );

/**
 * Remove an order's store credit records from a subscription created from it.
 *
 * Subscriptions created before sscp_wcs_exclude_order_meta_from_copy() carry their
 * sign-up order's store credit records. They are no longer copied onward, but are
 * removed at the next renewal so nothing reads them from the subscription either.
 *
 * @param WC_Order        $renewal_order Renewal order.
 * @param WC_Subscription $subscription  Subscription being renewed.
 * @return WC_Order
 */
function sscp_wcs_remove_copied_order_meta( $renewal_order, $subscription ) {
	if ( ! is_object( $subscription ) || ! function_exists( 'wcs_is_subscription' ) || ! wcs_is_subscription( $subscription ) ) {
		return $renewal_order;
	}

	$copied = false;
	foreach ( $subscription->get_meta_data() as $meta ) {
		if ( sscp_wcs_is_order_only_meta_key( $meta->key ) ) {
			$subscription->delete_meta_data( $meta->key );
			$copied = true;
		}
	}

	if ( $copied ) {
		$subscription->save();
	}

	return $renewal_order;
}
add_filter( 'wcs_renewal_order_created', 'sscp_wcs_remove_copied_order_meta', 4, 2 );

/**
 * Store credit records that pre-1.1.0 renewals copied from their sign-up order.
 *
 * The redemption and Store Credit gateway records: the ones that make a renewal
 * look as if it took credit or was already paid. Records the renewal writes for
 * itself (emails sent, credit awarded) are not in this list.
 *
 * @return string[]
 */
function sscp_wcs_legacy_copied_meta_keys() {
	return array(
		'_sscp_credit_redeemed_deducted',
		'_sscp_credit_redeemed_restored',
		'_sscp_credit_redeemed_shortfall',
		'_sscp_credit_redeemed',
		'_sscp_credit_redeemed_breakdown',
		'_sscp_credit_redeemed_returned',
		'_sscp_redeemed_return_map',
		'_sscp_paid_with_credit',
		'_sscp_paid_with_credit_currency',
		'_sscp_paid_with_credit_restored',
	);
}

/**
 * IDs of unpaid orders that hold a store credit redemption or gateway record.
 *
 * @return int[] Sorted ascending.
 */
function sscp_wcs_legacy_renewal_candidate_ids() {
	$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	$ids  = array();

	foreach ( array( '_sscp_credit_redeemed_deducted', '_sscp_paid_with_credit' ) as $key ) {
		$args = array(
			'type'   => 'shop_order',
			'status' => array( 'pending', 'failed' ),
			'limit'  => -1,
			'return' => 'ids',
		);

		// The posts order store only understands meta_key; HPOS only meta_query.
		if ( $hpos ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One-off cleanup of unpaid orders.
			$args['meta_query'] = array(
				array(
					'key'     => $key,
					'compare' => 'EXISTS',
				),
			);
		} else {
			$args['meta_key']     = $key; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-off cleanup of unpaid orders.
			$args['meta_compare'] = 'EXISTS';
		}

		$ids = array_merge( $ids, array_map( 'absint', (array) wc_get_orders( $args ) ) );
	}

	$ids = array_values( array_unique( $ids ) );
	sort( $ids );

	return $ids;
}

/**
 * Clean unpaid renewal orders that were created with copied store credit records.
 *
 * Renewals created before sscp_wcs_exclude_order_meta_from_copy() existed carry
 * the sign-up order's redemption or gateway records and its discount line. New
 * renewals are cleaned as they are created, but one already waiting for payment
 * would still discount the renewal by credit it never took, look already paid
 * through the Store Credit gateway, or hand that credit "back" when it is paid
 * through the cart, cancelled or deleted.
 *
 * Runs on admin page loads, a small batch at a time, until every candidate has
 * been checked. A renewal is only touched while the activity log shows no credit
 * redeemed on it, so credit the customer really applied is never removed. The
 * position is saved before each order, so one that cannot be processed is
 * skipped rather than retried on every page load.
 */
function sscp_wcs_clean_legacy_renewal_orders() {
	if ( get_option( 'sscp_wcs_legacy_renewals_cleaned' ) || wp_doing_ajax() || ! sscp_wcs_active() || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	$after = absint( get_option( 'sscp_wcs_legacy_renewals_cursor', 0 ) );
	$batch = array();
	foreach ( sscp_wcs_legacy_renewal_candidate_ids() as $order_id ) {
		if ( $order_id > $after ) {
			$batch[] = $order_id;
		}
	}

	if ( empty( $batch ) ) {
		update_option( 'sscp_wcs_legacy_renewals_cleaned', 1, false );
		delete_option( 'sscp_wcs_legacy_renewals_cursor' );
		return;
	}

	foreach ( array_slice( $batch, 0, 25 ) as $order_id ) {
		update_option( 'sscp_wcs_legacy_renewals_cursor', $order_id, false );

		$order = wc_get_order( $order_id );
		if ( ! $order || ! wcs_order_contains_renewal( $order ) || sscp_order_credit_spent_in_ledger( $order_id ) > 0 ) {
			continue;
		}

		foreach ( sscp_wcs_legacy_copied_meta_keys() as $key ) {
			$order->delete_meta_data( $key );
		}

		if ( sscp_wcs_strip_credit_fee_lines( $order ) ) {
			$order->add_order_note( __( 'Removed a store credit discount copied from the subscription. Store credit used at sign-up applies to that order only and is not a recurring discount.', 'relywp-store-credit-wallet' ) );
		}

		$order->save();
	}
}
add_action( 'admin_init', 'sscp_wcs_clean_legacy_renewal_orders' );

/**
 * Make sure a new subscription never starts with a store credit discount line.
 *
 * sscp_apply_credit_fee() already skips recurring carts; this is the backstop for
 * any other path that adds the fee to one.
 *
 * @param WC_Subscription $subscription New subscription.
 */
function sscp_wcs_strip_credit_from_new_subscription( $subscription ) {
	if ( is_object( $subscription ) && sscp_wcs_strip_credit_fee_lines( $subscription ) ) {
		$subscription->save();
	}
}
add_action( 'woocommerce_checkout_subscription_created', 'sscp_wcs_strip_credit_from_new_subscription', 10, 1 );

/**
 * Fail a store-credit renewal that nothing is available to charge.
 *
 * Charging renewals from the balance is part of the PRO subscriptions module.
 * If a store has subscriptions set to pay with store credit but the module is not
 * loaded, the renewal would otherwise sit unpaid with no explanation. Failing it
 * puts the subscription on hold and lets the customer pay the renewal another way.
 *
 * @param float    $amount        Amount due.
 * @param WC_Order $renewal_order Renewal order.
 */
function sscp_wcs_fallback_gateway_renewal( $amount, $renewal_order ) {
	if ( has_action( 'woocommerce_scheduled_subscription_payment_sscp_store_credit', 'sscp_subs_process_gateway_renewal' ) ) {
		return;
	}

	if ( ! $renewal_order instanceof WC_Order || ! $renewal_order->needs_payment() ) {
		return;
	}

	$renewal_order->update_status( 'failed', __( 'Automatic store credit renewals are not available on this store. The customer can pay for this renewal another way.', 'relywp-store-credit-wallet' ) );
}
add_action( 'woocommerce_scheduled_subscription_payment_sscp_store_credit', 'sscp_wcs_fallback_gateway_renewal', 20, 2 );
