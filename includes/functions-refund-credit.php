<?php
/**
 * Admin order screen: refund an order amount as store credit.
 *
 * Adds a "Refund {amount} as Store Credit" button to the WooCommerce order
 * edit screen refund panel. Clicking it creates a WooCommerce refund (without
 * touching the original payment method) and awards the refunded amount to the
 * customer's store credit balance (or as a voucher, per settings).
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve the order ID currently being edited, supporting both the legacy
 * post-based screen and the HPOS orders screen.
 *
 * @return int Order ID, or 0 when not on an order edit screen.
 */
function sscp_refund_credit_get_screen_order_id() {
	if ( ! function_exists( 'get_current_screen' ) ) {
		return 0;
	}

	$screen = get_current_screen();
	if ( ! $screen ) {
		return 0;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
	// HPOS custom-orders screen (admin.php?page=wc-orders&action=edit&id=123).
	if ( 'woocommerce_page_wc-orders' === $screen->id ) {
		$action = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : '';
		if ( 'edit' === $action && isset( $_GET['id'] ) ) {
			return absint( wp_unslash( $_GET['id'] ) );
		}
		return 0;
	}

	// Legacy post-based order screen (post.php?post=123&action=edit).
	if ( 'shop_order' === $screen->id ) {
		if ( isset( $_GET['post'] ) ) {
			return absint( wp_unslash( $_GET['post'] ) );
		}
		global $post;
		if ( $post && isset( $post->ID ) ) {
			return absint( $post->ID );
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	return 0;
}

/**
 * Whether an order sold store credit (a top-up, a store credit product, or a gift
 * purchase) rather than ordinary goods.
 *
 * Refunding such an order *as store credit* cancels itself out: the award made here
 * is undone moments later by the reversal that the resulting "refunded" status fires
 * (sscp_topup_reverse_order() / sscp_giftcard_reverse_order() / sscp_gift_reverse_order()),
 * and because the refund deliberately does not touch the original payment method the
 * customer is left with neither the credit nor their money. These orders must be
 * refunded through WooCommerce's normal refund flow instead.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function sscp_order_sold_store_credit( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return false;
	}

	foreach ( $order->get_items() as $item ) {
		if ( (float) $item->get_meta( '_sscp_topup_amount' ) > 0
			|| $item->get_meta( '_sscp_giftcard' )
			|| (float) $item->get_meta( '_sscp_gift_amount' ) > 0 ) {
			return true;
		}
	}

	/**
	 * Filter whether an order sells store credit.
	 *
	 * @param bool     $sold  Whether the order sells store credit.
	 * @param WC_Order $order Order.
	 */
	return (bool) apply_filters( 'sscp_order_sold_store_credit', false, $order );
}

/**
 * Enqueue the order-refund script on the order edit screen.
 *
 * @param string $hook Current admin hook suffix.
 */
function sscp_enqueue_order_refund_assets( $hook ) {
	if ( ! sscp_option_enabled( 'enable_refund_to_credit' ) || ! sscp_is_enabled() ) {
		return;
	}

	if ( ! current_user_can( 'edit_shop_orders' ) ) {
		return;
	}

	$order_id = sscp_refund_credit_get_screen_order_id();
	if ( ! $order_id ) {
		return;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order || $order->get_user_id() <= 0 ) {
		// Store credit can only be awarded to a registered customer account.
		return;
	}

	// Don't offer the button on orders that sold store credit - see the docblock on
	// sscp_order_sold_store_credit() for why it would leave the customer out of pocket.
	if ( sscp_order_sold_store_credit( $order ) ) {
		return;
	}

	$js_url = SSCP_PLUGIN_URL . 'assets/js/';

	wp_enqueue_script(
		'sscp-admin-order-refund',
		$js_url . 'admin-order-refund.js',
		array( 'jquery', 'wc-admin-meta-boxes', 'accounting' ),
		SSCP_VERSION,
		true
	);

	wp_localize_script(
		'sscp-admin-order-refund',
		'sscpRefundCredit',
		array(
			'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
			'nonce'         => wp_create_nonce( 'sscp_refund_credit' ),
			'orderId'       => $order_id,
			'creditLabel'   => sscp_credit_label(),
			'labelTemplate' => sscp_get_option( 'refund_credit_button_label' ),
			'currency'      => array(
				'symbol'    => html_entity_decode( get_woocommerce_currency_symbol( $order->get_currency() ) ),
				'decimal'   => wc_get_price_decimal_separator(),
				'thousand'  => wc_get_price_thousand_separator(),
				'precision' => wc_get_price_decimals(),
				'format'    => str_replace( array( '%1$s', '%2$s' ), array( '%s', '%v' ), get_woocommerce_price_format() ),
			),
			'i18n'          => array(
				'invalidAmount' => __( 'Please enter a refund amount greater than zero.', 'relywp-store-credit-wallet' ),
				'confirm'       => __( 'Refund {amount} to the customer as store credit? This cannot be undone.', 'relywp-store-credit-wallet' ),
				'error'         => __( 'The refund could not be processed. Please try again.', 'relywp-store-credit-wallet' ),
			),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'sscp_enqueue_order_refund_assets' );

/**
 * AJAX: process an order refund and award the amount as store credit.
 */
function sscp_ajax_refund_as_credit() {
	check_ajax_referer( 'sscp_refund_credit', 'security' );

	if ( ! current_user_can( 'edit_shop_orders' ) ) {
		wp_send_json_error( array( 'error' => __( 'You do not have permission to refund this order.', 'relywp-store-credit-wallet' ) ) );
	}

	if ( ! sscp_option_enabled( 'enable_refund_to_credit' ) ) {
		wp_send_json_error( array( 'error' => __( 'Refund to store credit is disabled.', 'relywp-store-credit-wallet' ) ) );
	}

	// Mirror the enqueue gate: with every credit type disabled there is nowhere
	// for the refunded value to visibly land, so refuse rather than pushing it
	// into a balance the customer cannot see.
	if ( ! sscp_is_enabled() ) {
		wp_send_json_error( array( 'error' => __( 'Store credit is disabled, so refunds cannot be issued as credit.', 'relywp-store-credit-wallet' ) ) );
	}

	$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
	$order    = $order_id ? wc_get_order( $order_id ) : false;

	if ( ! $order ) {
		wp_send_json_error( array( 'error' => __( 'Order not found.', 'relywp-store-credit-wallet' ) ) );
	}

	$user_id = $order->get_user_id();
	if ( $user_id <= 0 ) {
		wp_send_json_error( array( 'error' => __( 'This order has no customer account to receive store credit.', 'relywp-store-credit-wallet' ) ) );
	}

	if ( sscp_order_sold_store_credit( $order ) ) {
		wp_send_json_error( array( 'error' => __( 'This order sold store credit, so it cannot be refunded as store credit - the purchased credit is withdrawn automatically when the order is refunded. Please use the standard refund instead.', 'relywp-store-credit-wallet' ) ) );
	}

	$refund_amount = isset( $_POST['refund_amount'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['refund_amount'] ) ), wc_get_price_decimals() ) : 0;
	$refund_reason = isset( $_POST['refund_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['refund_reason'] ) ) : '';

	$line_item_qtys       = isset( $_POST['line_item_qtys'] ) ? json_decode( sanitize_text_field( wp_unslash( $_POST['line_item_qtys'] ) ), true ) : array();
	$line_item_totals     = isset( $_POST['line_item_totals'] ) ? json_decode( sanitize_text_field( wp_unslash( $_POST['line_item_totals'] ) ), true ) : array();
	$line_item_tax_totals = isset( $_POST['line_item_tax_totals'] ) ? json_decode( sanitize_text_field( wp_unslash( $_POST['line_item_tax_totals'] ) ), true ) : array();
	$restock              = isset( $_POST['restock_refunded_items'] ) && 'true' === sanitize_text_field( wp_unslash( $_POST['restock_refunded_items'] ) );

	$line_item_qtys       = is_array( $line_item_qtys ) ? $line_item_qtys : array();
	$line_item_totals     = is_array( $line_item_totals ) ? $line_item_totals : array();
	$line_item_tax_totals = is_array( $line_item_tax_totals ) ? $line_item_tax_totals : array();

	if ( $refund_amount <= 0 ) {
		wp_send_json_error( array( 'error' => __( 'Please enter a refund amount greater than zero.', 'relywp-store-credit-wallet' ) ) );
	}

	// Serialise per order so two rapid submissions (a double-click, or two tabs) cannot
	// both pass the remaining-balance check and each create a refund and award credit -
	// which would refund the customer twice for one order. Genuine contention means
	// exactly such a concurrent submission is mid-flight, so this one is refused
	// rather than allowed to proceed unlocked past the remaining-balance check.
	$lock_key = 'order_refund_credit_' . $order_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		wp_send_json_error( array( 'error' => __( 'Another refund for this order is still being processed. Please wait a moment and try again.', 'relywp-store-credit-wallet' ) ) );
	}
	$locked = ( 'locked' === $lock );

	// Re-read the order inside the lock: the remaining-balance check below must
	// see any refund a just-finished concurrent request created, not the copy
	// cached before the lock was acquired.
	sscp_refresh_order_cache( $order_id );
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		wp_send_json_error( array( 'error' => __( 'Order not found.', 'relywp-store-credit-wallet' ) ) );
	}

	$max_refund = wc_format_decimal( $order->get_total() - $order->get_total_refunded(), wc_get_price_decimals() );
	if ( $refund_amount > $max_refund ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		wp_send_json_error( array( 'error' => __( 'The refund amount is greater than the remaining order total.', 'relywp-store-credit-wallet' ) ) );
	}

	// Prepare the line items being refunded (mirrors WooCommerce core).
	$line_items = array();
	$item_ids   = array_unique( array_merge( array_keys( $line_item_qtys ), array_keys( $line_item_totals ) ) );

	foreach ( $item_ids as $item_id ) {
		$line_items[ $item_id ] = array(
			'qty'          => 0,
			'refund_total' => 0,
			'refund_tax'   => array(),
		);
	}
	foreach ( $line_item_qtys as $item_id => $qty ) {
		$line_items[ $item_id ]['qty'] = max( (int) $qty, 0 );
	}
	foreach ( $line_item_totals as $item_id => $total ) {
		$line_items[ $item_id ]['refund_total'] = wc_format_decimal( $total );
	}
	foreach ( $line_item_tax_totals as $item_id => $tax_totals ) {
		$line_items[ $item_id ]['refund_tax'] = array_filter( array_map( 'wc_format_decimal', (array) $tax_totals ) );
	}

	// Reconcile the client-supplied line items with the validated refund amount: their
	// combined value (item totals + taxes) must not exceed the amount actually being
	// refunded, so a tampered request cannot refund/restock line items worth more than
	// the money returned. A smaller line-item total is allowed (e.g. an amount that also
	// covers un-itemised shipping).
	$line_items_total = 0.0;
	foreach ( $line_items as $line_item ) {
		$line_items_total += (float) $line_item['refund_total'];
		foreach ( (array) $line_item['refund_tax'] as $tax_amount ) {
			$line_items_total += (float) $tax_amount;
		}
	}
	$line_items_total = (float) wc_format_decimal( $line_items_total, wc_get_price_decimals() );

	if ( $line_items_total - (float) $refund_amount > 0.01 ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		wp_send_json_error( array( 'error' => __( 'The selected line items exceed the refund amount.', 'relywp-store-credit-wallet' ) ) );
	}

	// Order totals are in the order's currency; balances are kept in the base
	// currency, so convert before awarding.
	$credit_amount = (float) $refund_amount;
	$credit_amount = round( sscp_mc_convert_to_base( $credit_amount, $order->get_currency() ), 2 );

	// An order paid with the store credit gateway gives back its credit at the
	// rate it was paid at, and never more than is still unreturned - the same
	// sum the gateway's own refund uses (SSCP_Gateway_Store_Credit::process_refund()).
	if ( SSCP_CREDIT_GATEWAY_ID === $order->get_payment_method() ) {
		$paid_base   = round( (float) $order->get_meta( '_sscp_paid_with_credit' ), 4 );
		$order_total = (float) $order->get_total();

		if ( $paid_base > 0 && $order_total > 0 ) {
			$unreturned    = round( max( 0.0, $paid_base - (float) $order->get_meta( '_sscp_paid_with_credit_restored' ) ), 4 );
			$credit_amount = round( min( $paid_base * ( (float) $refund_amount / $order_total ), $unreturned ), 4 );

			if ( $credit_amount <= 0 ) {
				if ( $locked ) {
					sscp_release_lock( $lock_key );
				}
				wp_send_json_error( array( 'error' => __( 'All of the store credit this order was paid with has already been returned to the customer.', 'relywp-store-credit-wallet' ) ) );
			}
		}
	}

	// Resolve the delivery method, falling back when a type is disabled.
	$delivery = 'voucher' === sscp_get_option( 'refund_credit_delivery' ) ? 'voucher' : 'account';
	if ( 'voucher' === $delivery && ! sscp_voucher_credit_enabled() ) {
		$delivery = 'account';
	}
	if ( 'account' === $delivery && ! sscp_account_credit_enabled() ) {
		$delivery = sscp_voucher_credit_enabled() ? 'voucher' : 'account';
	}

	$note_tpl = (string) sscp_get_option( 'refund_credit_note' );
	$note     = str_replace( '{order}', $order->get_order_number(), $note_tpl );
	if ( '' === trim( $note ) ) {
		$note = sprintf(
			/* translators: %s: order number */
			__( 'Refund for order #%s', 'relywp-store-credit-wallet' ),
			$order->get_order_number()
		);
	}

	// When the award can only be delivered as a voucher (account credit is
	// disabled, so there is no fallback), mint the voucher BEFORE creating the
	// refund. A full-amount refund flips the order to 'refunded' and fires that
	// status's side-effect hooks (voucher restores, customer emails), none of
	// which can be cleanly rolled back - so the only fallible step must happen
	// while nothing has moved yet.
	$preflight_voucher_id = 0;
	if ( 'voucher' === $delivery && ! sscp_account_credit_enabled() ) {
		$voucher_args = array(
			'user_id'      => $user_id,
			'amount'       => $credit_amount,
			'source'       => 'refund',
			'note'         => $note,
			'order_id'     => $order_id,
			'date_expires' => sscp_calc_expiry_date( 0 ),
		);

		$preflight = sscp_create_voucher( $voucher_args );
		if ( is_wp_error( $preflight ) ) {
			$preflight = sscp_create_voucher( $voucher_args );
		}

		if ( is_wp_error( $preflight ) ) {
			if ( $locked ) {
				sscp_release_lock( $lock_key );
			}
			wp_send_json_error( array( 'error' => __( 'The store credit voucher could not be created, so nothing has been refunded. Please try again.', 'relywp-store-credit-wallet' ) ) );
		}

		$preflight_voucher_id = (int) $preflight;
	}

	$prev_status = $order->get_status();

	// An order paid with the store credit gateway tracks how much of that payment
	// has gone back to the balance, and hands the rest back when the order is
	// cancelled or marked refunded (sscp_gateway_restore_paid_credit()). Credit
	// refunded here is part of that same payment, so count it now - before the
	// refund below can flip the order to "refunded" and fire that restore -
	// or the customer is credited twice.
	$gateway_restored_before = null;
	if ( SSCP_CREDIT_GATEWAY_ID === $order->get_payment_method() ) {
		$gateway_paid = round( (float) $order->get_meta( '_sscp_paid_with_credit' ), 4 );

		if ( $gateway_paid > 0 ) {
			$gateway_restored_before = (float) $order->get_meta( '_sscp_paid_with_credit_restored' );
			$order->update_meta_data( '_sscp_paid_with_credit_restored', round( min( $gateway_paid, $gateway_restored_before + $credit_amount ), 4 ) );
			$order->save();
		}
	}

	// Create the refund without refunding the original payment method.
	$refund = wc_create_refund(
		array(
			'amount'         => $refund_amount,
			'reason'         => $refund_reason,
			'order_id'       => $order_id,
			'line_items'     => $line_items,
			'refund_payment' => false,
			'restock_items'  => $restock,
		)
	);

	if ( is_wp_error( $refund ) ) {
		if ( $preflight_voucher_id ) {
			sscp_delete_voucher( $preflight_voucher_id );
		}
		if ( null !== $gateway_restored_before ) {
			$order->update_meta_data( '_sscp_paid_with_credit_restored', $gateway_restored_before );
			$order->save();
		}
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		wp_send_json_error( array( 'error' => $refund->get_error_message() ) );
	}

	if ( $preflight_voucher_id ) {
		$award = array(
			'voucher_id' => $preflight_voucher_id,
			'delivery'   => 'voucher',
			'awarded'    => $credit_amount,
		);
		do_action( 'sscp_credit_awarded', $user_id, $credit_amount, 'voucher', array(
			'note'     => $note,
			'source'   => 'refund',
			'order_id' => $order_id,
			'delivery' => 'voucher',
		) );
	} else {
		// Account delivery is available here, so the award cannot fail short of
		// a database outage; the rollback below is a last-resort safety net.
		$award = sscp_award_credit(
			$user_id,
			$credit_amount,
			array(
				'note'     => $note,
				'source'   => 'refund',
				'order_id' => $order_id,
				'delivery' => $delivery,
			)
		);
	}

	if ( empty( $award['awarded'] ) || (float) $award['awarded'] <= 0 ) {
		// Snapshot first, so credit the refund already returned ("Also return
		// store credit") is reconciled - see sscp_handle_refund_deleted_elsewhere().
		sscp_capture_refund_before_delete( $refund->get_id() );
		$refund->delete( true );

		if ( function_exists( 'wc_delete_shop_order_transients' ) ) {
			wc_delete_shop_order_transients( $order_id );
		}

		// A full-amount refund already flipped the order to 'refunded'; put the
		// previous status back so the order does not read as refunded with no
		// refund records.
		if ( 'refunded' === $order->get_status() && 'refunded' !== $prev_status ) {
			$order->update_status( $prev_status, __( 'Status restored after a rolled-back store credit refund.', 'relywp-store-credit-wallet' ) );
		}

		if ( null !== $gateway_restored_before ) {
			$order->update_meta_data( '_sscp_paid_with_credit_restored', $gateway_restored_before );
		}

		$order->add_order_note( __( 'Refund to store credit failed: the credit could not be issued, so the refund was rolled back.', 'relywp-store-credit-wallet' ) );
		$order->save();

		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		wp_send_json_error( array( 'error' => __( 'The store credit could not be issued, so the refund was rolled back. Nothing has been refunded - please try again.', 'relywp-store-credit-wallet' ) ) );
	}

	// Record which refund produced how much credit, on both sides: the refund
	// carries an informational tag, and the order keeps an authoritative
	// per-refund map so deleting any single refund can be reconciled exactly
	// (see sscp_handle_refund_deleted()).
	$refund->update_meta_data( '_sscp_refund_as_credit', $credit_amount );
	$refund->save();

	$credit_map = $order->get_meta( '_sscp_refund_credit_map' );
	$credit_map = is_array( $credit_map ) ? $credit_map : array();

	$credit_map[ $refund->get_id() ] = $credit_amount;
	$order->update_meta_data( '_sscp_refund_credit_map', $credit_map );

	// Credit delivered as a voucher is taken back from that voucher if the refund
	// is deleted, not from the account balance.
	if ( isset( $award['delivery'], $award['voucher_id'] ) && 'voucher' === $award['delivery'] && $award['voucher_id'] ) {
		$voucher_map = $order->get_meta( '_sscp_refund_credit_voucher_map' );
		$voucher_map = is_array( $voucher_map ) ? $voucher_map : array();

		$voucher_map[ $refund->get_id() ] = (int) $award['voucher_id'];
		$order->update_meta_data( '_sscp_refund_credit_voucher_map', $voucher_map );
	}

	// Record the running total refunded to credit for reference.
	$already = (float) $order->get_meta( '_sscp_refunded_to_credit' );
	$order->update_meta_data( '_sscp_refunded_to_credit', round( $already + $credit_amount, 4 ) );

	$order->add_order_note(
		sprintf(
			/* translators: 1: formatted amount, 2: store credit label */
			__( '%1$s refunded to the customer as %2$s.', 'relywp-store-credit-wallet' ),
			wp_strip_all_tags( wc_price( $refund_amount, array( 'currency' => $order->get_currency() ) ) ),
			sscp_credit_label()
		)
	);
	$order->save();

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}

	wp_send_json_success( array( 'reload' => true ) );
}
add_action( 'wp_ajax_sscp_refund_as_credit', 'sscp_ajax_refund_as_credit' );

/**
 * Reclaim issued credit when a refund is deleted from an order.
 *
 * WooCommerce lets an admin remove a refund line from the order screen at any
 * time. For a refund that was issued as store credit, deleting it restores the
 * order's refundable balance while the customer keeps the credit - the same
 * money could then be refunded a second time. Each credit-refund carries a
 * `_sscp_refund_as_credit` tag, so when one disappears the gap between the
 * recorded credit total and the tags still present is reclaimed (or, if the
 * customer has spent it, held as clawback debt by sscp_reclaim_credit()).
 *
 * @param int $refund_id Deleted refund ID (already gone when this fires).
 * @param int $order_id  Parent order ID.
 */
function sscp_handle_refund_deleted( $refund_id, $order_id ) {
	$refund_id = absint( $refund_id );
	$order_id  = absint( $order_id );

	$order = wc_get_order( $order_id );
	if ( ! $order || round( (float) $order->get_meta( '_sscp_refunded_to_credit' ), 4 ) <= 0 ) {
		return;
	}

	// Same lock as sscp_ajax_refund_as_credit(), which writes the map below, so a
	// duplicate delete request cannot reclaim the same refund twice.
	$lock_key = 'order_refund_credit_' . $order_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	sscp_refresh_order_cache( $order_id );
	$order    = wc_get_order( $order_id );
	$recorded = $order ? round( (float) $order->get_meta( '_sscp_refunded_to_credit' ), 4 ) : 0.0;
	if ( $recorded <= 0 ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	// The order-side map is the authority: the deleted refund's own tag is gone
	// by the time this hook fires, and summing the surviving tags cannot tell
	// "a credit refund was deleted" from "an ordinary money refund was deleted
	// alongside untagged history". Per-refund attribution can.
	$credit_map = $order->get_meta( '_sscp_refund_credit_map' );
	$credit_map = is_array( $credit_map ) ? $credit_map : array();

	if ( isset( $credit_map[ $refund_id ] ) ) {
		$amount = round( (float) $credit_map[ $refund_id ], 4 );
		unset( $credit_map[ $refund_id ] );

		$order->update_meta_data( '_sscp_refund_credit_map', $credit_map );
		$order->update_meta_data( '_sscp_refunded_to_credit', max( 0.0, round( $recorded - $amount, 4 ) ) );

		$user_id = $order->get_user_id();

		if ( SSCP_CREDIT_GATEWAY_ID === $order->get_payment_method() && (float) $order->get_meta( '_sscp_paid_with_credit' ) > 0 ) {
			if ( $order->has_status( array( 'refunded', 'cancelled' ) ) ) {
				// The order has since returned the rest of its store credit payment,
				// so this credit is owed to the customer either way.
				$user_id = 0;
				$amount  = 0.0;
				$order->add_order_note( __( 'A refund issued as store credit was deleted. The credit has not been reclaimed, because the order has since returned all of its store credit payment to the customer.', 'relywp-store-credit-wallet' ) );
			} else {
				// The credit is being reclaimed, so it no longer counts as returned
				// from the store credit payment (see sscp_ajax_refund_as_credit()).
				$gateway_restored = (float) $order->get_meta( '_sscp_paid_with_credit_restored' );
				$order->update_meta_data( '_sscp_paid_with_credit_restored', max( 0.0, round( $gateway_restored - $amount, 4 ) ) );
			}
		}

		$voucher_map = $order->get_meta( '_sscp_refund_credit_voucher_map' );
		$voucher_id  = is_array( $voucher_map ) && isset( $voucher_map[ $refund_id ] ) ? absint( $voucher_map[ $refund_id ] ) : 0;
		if ( $voucher_id ) {
			unset( $voucher_map[ $refund_id ] );
			$order->update_meta_data( '_sscp_refund_credit_voucher_map', $voucher_map );
		}

		$reclaim_note = sprintf(
			/* translators: %s: order number */
			__( 'Store credit reclaimed: a refund was deleted from order #%s', 'relywp-store-credit-wallet' ),
			$order->get_order_number()
		);

		if ( $amount > 0 && $user_id && $voucher_id ) {
			// Delivered as a voucher: shrink that voucher, holding whatever was
			// already spent from it as clawback debt.
			$done = sscp_reclaim_award_portion(
				array(
					'delivery'   => 'voucher',
					'user_id'    => $user_id,
					'voucher_id' => $voucher_id,
					'amount'     => $amount,
					'note'       => $reclaim_note,
				),
				$order
			);

			if ( $done > 0 ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: formatted store credit amount */
						__( 'A refund issued as a store credit voucher was deleted. %s has been taken back from the voucher.', 'relywp-store-credit-wallet' ),
						wp_strip_all_tags( sscp_format_credit( $amount ) )
					)
				);
			} else {
				$order->add_order_note( __( 'A refund issued as a store credit voucher was deleted, but the voucher was busy and could not be reduced. Please review the voucher.', 'relywp-store-credit-wallet' ) );
			}
		} elseif ( $amount > 0 && $user_id ) {
			sscp_reclaim_credit( $user_id, $amount, $reclaim_note, $order );

			$order->add_order_note( sprintf(
				/* translators: %s: formatted store credit amount */
				__( 'A refund issued as store credit was deleted. %s of credit has been reclaimed from the customer.', 'relywp-store-credit-wallet' ),
				wp_strip_all_tags( sscp_format_credit( $amount ) )
			) );
		} elseif ( $amount > 0 ) {
			$order->add_order_note( __( 'A refund issued as store credit was deleted, but the order has no customer account to reclaim the credit from. Please review.', 'relywp-store-credit-wallet' ) );
		}

		$order->save();
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	// Not a tracked credit refund. With a populated map this was an ordinary
	// money refund - nothing to reconcile. An empty map with credit recorded
	// means the credit refunds predate per-refund tracking, so the deletion
	// cannot be attributed either way: surface it once for manual review
	// instead of guessing (a wrong guess either reclaims over a money refund
	// or lets a deleted credit refund keep its credit).
	if ( empty( $credit_map ) && ! $order->get_meta( '_sscp_refund_delete_review_noted' ) ) {
		$order->update_meta_data( '_sscp_refund_delete_review_noted', 1 );
		$order->add_order_note( __( 'A refund was deleted from an order with store credit refunds recorded, but those refunds predate per-refund credit tracking. Please review the customer\'s credit manually.', 'relywp-store-credit-wallet' ) );
		$order->save();
	}

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
add_action( 'woocommerce_refund_deleted', 'sscp_handle_refund_deleted', 10, 2 );

/* -------------------------------------------------------------------------
 * Returning spent store credit with a refund
 * -------------------------------------------------------------------------
 * Store credit spent at checkout is a discount line, so WooCommerce's refund
 * amount only ever covers what was paid by other means. The refund panel gets an
 * "Also return store credit" field so a partial refund can hand back the credit
 * share too. It is capped at the credit the order still holds, checked before
 * WooCommerce creates the refund, and only paid out once the refund succeeds.
 * ---------------------------------------------------------------------- */

/**
 * Enqueue the refund panel wallet summary and "Also return store credit" field.
 *
 * @param string $hook Current admin hook suffix.
 */
function sscp_enqueue_refund_wallet_assets( $hook ) {
	if ( ! current_user_can( 'edit_shop_orders' ) ) {
		return;
	}

	$order_id = sscp_refund_credit_get_screen_order_id();
	$order    = $order_id ? wc_get_order( $order_id ) : false;

	if ( ! $order || 'shop_order' !== $order->get_type() || $order->get_user_id() <= 0 ) {
		return;
	}

	$rate        = sscp_order_redeemed_credit_rate( $order );
	$outstanding = sscp_order_redeemed_credit_outstanding( $order );
	$returned    = (float) $order->get_meta( '_sscp_credit_redeemed_returned' );
	$credit_used = 0.0;
	foreach ( $order->get_items( 'fee' ) as $fee_item ) {
		if ( sscp_is_credit_fee_item( $fee_item ) ) {
			$credit_used += abs( (float) $fee_item->get_total() ) + abs( (float) $fee_item->get_total_tax() );
		}
	}

	$gateway_paid = SSCP_CREDIT_GATEWAY_ID === $order->get_payment_method() && (float) $order->get_meta( '_sscp_paid_with_credit' ) > 0;

	// Nothing about this order touches the wallet on a refund.
	if ( $credit_used <= 0 && ! $gateway_paid ) {
		return;
	}

	$to_order_currency = function ( $base ) use ( $rate ) {
		return $rate > 0 ? round( $base / $rate, wc_get_price_decimals() ) : 0.0;
	};

	$refund_as_credit_button = sscp_option_enabled( 'enable_refund_to_credit' ) && sscp_is_enabled() && ! sscp_order_sold_store_credit( $order );

	wp_enqueue_script(
		'sscp-admin-refund-wallet',
		SSCP_PLUGIN_URL . 'assets/js/admin-refund-wallet.js',
		array( 'jquery', 'wc-admin-meta-boxes', 'accounting' ),
		SSCP_VERSION,
		true
	);

	wp_localize_script(
		'sscp-admin-refund-wallet',
		'sscpRefundWallet',
		array(
			'creditUsed'           => round( $credit_used, wc_get_price_decimals() ),
			'creditReturned'       => $to_order_currency( $returned ),
			'creditOutstanding'    => $to_order_currency( $outstanding ),
			'paidOtherwise'        => round( (float) $order->get_total(), wc_get_price_decimals() ),
			'refundable'           => round( (float) $order->get_total() - (float) $order->get_total_refunded(), wc_get_price_decimals() ),
			'gatewayPaid'          => $gateway_paid,
			'refundAsCreditButton' => $refund_as_credit_button,
			'currency'             => array(
				'symbol'    => html_entity_decode( get_woocommerce_currency_symbol( $order->get_currency() ) ),
				'decimal'   => wc_get_price_decimal_separator(),
				'thousand'  => wc_get_price_thousand_separator(),
				'precision' => wc_get_price_decimals(),
				'format'    => str_replace( array( '%1$s', '%2$s' ), array( '%s', '%v' ), get_woocommerce_price_format() ),
			),
			'i18n'                 => array(
				'paidWithCredit'  => __( 'Paid with store credit:', 'relywp-store-credit-wallet' ),
				/* translators: %s: formatted amount already returned */
				'returnedSoFar'   => __( '(%s returned so far)', 'relywp-store-credit-wallet' ),
				'returnCredit'    => __( 'Also return store credit:', 'relywp-store-credit-wallet' ),
				/* translators: %s: formatted maximum amount */
				'upTo'            => __( 'Up to %s', 'relywp-store-credit-wallet' ),
				/* translators: %s: formatted suggested amount */
				'useSuggested'    => __( 'Use %s (the same share as this refund)', 'relywp-store-credit-wallet' ),
				/* translators: %s: formatted maximum amount */
				'capped'          => __( 'Limited to %s - the store credit this order still holds.', 'relywp-store-credit-wallet' ),
				/* translators: 1: formatted amount being refunded, 2: formatted amount to the payment method, 3: formatted amount to the wallet */
				'split'           => __( '%1$s is more than was paid by other means. Split it: %2$s refunded + %3$s back to the wallet', 'relywp-store-credit-wallet' ),
				/* translators: 1: formatted total given back, 2: formatted value of the refunded items, 3: formatted suggested money refund */
				'overpay'         => __( 'This gives back %1$s for %2$s of items. Lower the refund to %3$s (edit the line totals above) or reduce the credit.', 'relywp-store-credit-wallet' ),
				'toWallet'        => __( 'Going to the customer\'s wallet:', 'relywp-store-credit-wallet' ),
				/* translators: 1: formatted wallet amount with a normal refund, 2: formatted wallet amount with the "Refund as store credit" button */
				'toWalletEither'  => __( '%1$s, or %2$s with "Refund as store credit"', 'relywp-store-credit-wallet' ),
				'gatewayNote'     => __( 'This order was paid with store credit, so the refund goes back to the customer\'s wallet.', 'relywp-store-credit-wallet' ),
			),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'sscp_enqueue_refund_wallet_assets' );

/**
 * The "Also return store credit" amount posted with the refund being created for an order.
 *
 * Only read inside WooCommerce's own refund request or the "Refund as store
 * credit" request, both of which verify their nonce and the user's capability
 * before any refund is created.
 *
 * @param int $order_id Order the refund is for.
 * @return float Order currency (0 when none was posted).
 */
function sscp_refund_posted_credit_return( $order_id ) {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by the refund request handler (woocommerce_refund_line_items / sscp_refund_as_credit) before any refund is created.
	if ( ! wp_doing_ajax() || empty( $_POST['sscp_return_credit'] ) || empty( $_POST['order_id'] ) || empty( $_POST['action'] ) ) {
		return 0.0;
	}

	$action = sanitize_key( wp_unslash( $_POST['action'] ) );
	if ( ! in_array( $action, array( 'woocommerce_refund_line_items', 'sscp_refund_as_credit' ), true ) ) {
		return 0.0;
	}

	if ( absint( wp_unslash( $_POST['order_id'] ) ) !== absint( $order_id ) || ! current_user_can( 'edit_shop_orders' ) ) {
		return 0.0;
	}

	$amount = (float) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['sscp_return_credit'] ) ), wc_get_price_decimals() );
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	return max( 0.0, $amount );
}

/**
 * Refuse a refund whose "Also return store credit" amount the order cannot cover.
 *
 * Runs before WooCommerce saves the refund or refunds the payment, so an
 * over-large amount stops the whole refund with a clear message instead of
 * quietly returning less than the merchant asked for.
 *
 * @param WC_Order_Refund $refund Refund being created (not yet saved).
 * @param array           $args   Refund arguments.
 * @throws Exception When the requested credit exceeds what the order holds.
 */
function sscp_validate_refund_credit_return( $refund, $args ) {
	$order_id  = isset( $args['order_id'] ) ? absint( $args['order_id'] ) : 0;
	$requested = sscp_refund_posted_credit_return( $order_id );

	if ( $requested <= 0 ) {
		return;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order || ! $order->get_user_id() ) {
		throw new Exception( esc_html__( 'Store credit can only be returned to a registered customer account.', 'relywp-store-credit-wallet' ) );
	}

	$rate        = sscp_order_redeemed_credit_rate( $order );
	$outstanding = sscp_order_redeemed_credit_outstanding( $order );
	$max         = $rate > 0 ? round( $outstanding / $rate, wc_get_price_decimals() ) : 0.0;

	if ( $requested - $max > 0.005 ) {
		throw new Exception(
			esc_html(
				sprintf(
					/* translators: %s: formatted maximum amount */
					__( 'You can return at most %s of store credit on this order. Nothing has been refunded.', 'relywp-store-credit-wallet' ),
					// Shown as plain text in an alert, so decode the price's entities.
					html_entity_decode( wp_strip_all_tags( wc_price( $max, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' )
				)
			)
		);
	}
}
add_action( 'woocommerce_create_refund', 'sscp_validate_refund_credit_return', 10, 2 );

/**
 * Keep an order partially refunded while it still holds store credit the
 * merchant chose not to return.
 *
 * WooCommerce marks an order fully refunded once the money paid by other means
 * is all refunded, and that status hands back every remaining credit. When the
 * merchant has entered a credit amount of their own and some credit is left
 * over, that explicit choice wins - the order stays partially refunded.
 *
 * @param bool $is_partial Whether WooCommerce treats the refund as partial.
 * @param int  $order_id   Order ID.
 * @param int  $refund_id  Refund ID.
 * @return bool
 */
function sscp_keep_partial_when_credit_remains( $is_partial, $order_id, $refund_id ) {
	if ( $is_partial ) {
		return $is_partial;
	}

	$requested = sscp_refund_posted_credit_return( $order_id );
	$order     = $requested > 0 ? wc_get_order( $order_id ) : false;

	if ( ! $order ) {
		return $is_partial;
	}

	$left = sscp_order_redeemed_credit_outstanding( $order ) - $requested * sscp_order_redeemed_credit_rate( $order );

	return $left > 0.0001 ? true : $is_partial;
}
add_filter( 'woocommerce_order_is_partially_refunded', 'sscp_keep_partial_when_credit_remains', 10, 3 );

/**
 * Return the "Also return store credit" amount once the refund has gone through.
 *
 * Hooked to WooCommerce's partially/fully refunded actions, which only fire after
 * the payment refund succeeded, so a declined gateway refund never returns
 * credit. Runs before the fully-refunded status change, whose restore then only
 * hands back what is left.
 *
 * @param int $order_id  Order ID.
 * @param int $refund_id Refund ID.
 */
function sscp_return_redeemed_credit_with_refund( $order_id, $refund_id ) {
	$requested = sscp_refund_posted_credit_return( $order_id );
	if ( $requested <= 0 ) {
		return;
	}

	// Same lock as the other paths that return or re-reserve this order's credit.
	$lock_key = 'order_credit_restore_' . absint( $order_id );
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	sscp_refresh_order_cache( $order_id );
	$order = wc_get_order( $order_id );
	$map   = $order ? $order->get_meta( '_sscp_redeemed_return_map' ) : array();
	$map   = is_array( $map ) ? $map : array();

	if ( ! $order || ! $order->get_user_id() || isset( $map[ $refund_id ] ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$amount = round( min( sscp_order_redeemed_credit_outstanding( $order ), $requested * sscp_order_redeemed_credit_rate( $order ) ), 4 );

	if ( $amount > 0 ) {
		sscp_add_credit(
			$order->get_user_id(),
			$amount,
			sprintf(
				/* translators: %s: order number */
				__( 'Store credit returned with a refund on order #%s', 'relywp-store-credit-wallet' ),
				$order->get_order_number()
			),
			array(
				'type'     => 'refund',
				'order_id' => $order->get_id(),
			)
		);

		$map[ $refund_id ] = $amount;
		$order->update_meta_data( '_sscp_redeemed_return_map', $map );
		$order->update_meta_data( '_sscp_credit_redeemed_returned', round( (float) $order->get_meta( '_sscp_credit_redeemed_returned' ) + $amount, 4 ) );
		$order->add_order_note( sprintf(
			/* translators: %s: formatted store credit amount */
			__( '%s of the store credit spent on this order was returned to the customer\'s wallet with this refund.', 'relywp-store-credit-wallet' ),
			wp_strip_all_tags( sscp_format_credit( $amount ) )
		) );
		$order->save();

		$refund = wc_get_order( $refund_id );
		if ( $refund ) {
			$refund->update_meta_data( '_sscp_redeemed_credit_returned', $amount );
			$refund->save();
		}
	}

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
add_action( 'woocommerce_order_partially_refunded', 'sscp_return_redeemed_credit_with_refund', 5, 2 );
add_action( 'woocommerce_order_fully_refunded', 'sscp_return_redeemed_credit_with_refund', 5, 2 );

/* -------------------------------------------------------------------------
 * Deleting a refund
 * -------------------------------------------------------------------------
 * Deleting a refund in WooCommerce only removes the record - money a gateway
 * already paid out stays paid out. Store credit is different: the plugin can
 * undo what it did. So when a refund is deleted, any credit handed out because
 * of it is reclaimed, and when no money actually left the store (a manual
 * refund, or one paid to the wallet) any credit taken back because of it is
 * given back. When a gateway did pay money out, the reversals stand and the
 * order gets a note explaining why.
 * ---------------------------------------------------------------------- */

/**
 * Remember what a refund was before WooCommerce deletes it.
 *
 * The deletion hook fires after the refund is gone, so the details the handlers
 * below need are captured first.
 *
 * @param int        $refund_id Refund ID.
 * @param array|null $data      Snapshot to store, or null to read.
 * @return array|null
 */
function sscp_refund_delete_snapshot( $refund_id, $data = null ) {
	static $snapshots = array();

	$refund_id = absint( $refund_id );

	if ( null !== $data ) {
		$snapshots[ $refund_id ] = $data;
	}

	return isset( $snapshots[ $refund_id ] ) ? $snapshots[ $refund_id ] : null;
}

/**
 * Capture a refund's details ahead of deletion.
 *
 * @param int $refund_id Refund ID.
 */
function sscp_capture_refund_before_delete( $refund_id ) {
	$refund = wc_get_order( absint( $refund_id ) );
	if ( ! $refund instanceof WC_Order_Refund ) {
		return;
	}

	$parent = wc_get_order( $refund->get_parent_id() );

	sscp_refund_delete_snapshot(
		$refund_id,
		array(
			'parent_id'        => (int) $refund->get_parent_id(),
			'amount'           => (float) $refund->get_amount(),
			'refunded_payment' => (bool) $refund->get_refunded_payment(),
			'payment_method'   => $parent ? $parent->get_payment_method() : '',
			'payment_title'    => $parent ? $parent->get_payment_method_title() : '',
		)
	);
}

/**
 * Snapshot the refunds WooCommerce's "Delete refund" request is about to remove.
 *
 * Runs ahead of WooCommerce's own handler. It only reads, so it takes no action
 * on an invalid request - WooCommerce's handler rejects those itself.
 */
function sscp_capture_refunds_before_ajax_delete() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Read-only snapshot; WooCommerce's handler verifies the nonce before deleting anything.
	if ( ! current_user_can( 'edit_shop_orders' ) || empty( $_POST['refund_id'] ) ) {
		return;
	}

	$ids = is_array( $_POST['refund_id'] ) ? wp_unslash( $_POST['refund_id'] ) : array( wp_unslash( $_POST['refund_id'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to int below.
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	foreach ( array_map( 'absint', (array) $ids ) as $refund_id ) {
		sscp_capture_refund_before_delete( $refund_id );
	}
}
add_action( 'wp_ajax_woocommerce_delete_refund', 'sscp_capture_refunds_before_ajax_delete', 1 );

/**
 * Snapshot a refund the REST API is about to delete.
 *
 * Only reads; the REST controller checks permissions before deleting anything.
 *
 * @param WP_REST_Response|WP_Error|mixed $response Response so far.
 * @param array                           $handler  Route handler.
 * @param WP_REST_Request                 $request  Request.
 * @return WP_REST_Response|WP_Error|mixed Unchanged response.
 */
function sscp_capture_refund_before_rest_delete( $response, $handler, $request ) {
	if ( $request instanceof WP_REST_Request && 'DELETE' === $request->get_method() && preg_match( '#^/wc/v[0-9]+/orders/[0-9]+/refunds/([0-9]+)$#', $request->get_route(), $matches ) ) {
		sscp_capture_refund_before_delete( absint( $matches[1] ) );
	}

	return $response;
}
add_filter( 'rest_request_before_callbacks', 'sscp_capture_refund_before_rest_delete', 10, 3 );

/**
 * Reconcile store credit for a refund deleted somewhere other than the order screen.
 *
 * WooCommerce only fires woocommerce_refund_deleted from the order screen's
 * "Delete refund" request. A refund deleted through the REST API, or rolled back
 * by this plugin, only fires woocommerce_delete_order_refund, so the same
 * handlers are run from here. Only refunds snapshotted on purpose are handled:
 * deleting a whole order also deletes its refunds, and that must not take any
 * credit back.
 *
 * @param int $refund_id Deleted refund ID.
 */
function sscp_handle_refund_deleted_elsewhere( $refund_id ) {
	// The order screen fires woocommerce_refund_deleted itself, straight after.
	if ( doing_action( 'wp_ajax_woocommerce_delete_refund' ) ) {
		return;
	}

	$snapshot = sscp_refund_delete_snapshot( $refund_id );
	if ( ! $snapshot || empty( $snapshot['parent_id'] ) ) {
		return;
	}

	sscp_handle_refund_deleted( $refund_id, $snapshot['parent_id'] );
	sscp_reclaim_wallet_credit_on_refund_delete( $refund_id, $snapshot['parent_id'] );
	sscp_resync_credit_on_refund_delete( $refund_id, $snapshot['parent_id'] );
}
add_action( 'woocommerce_delete_order_refund', 'sscp_handle_refund_deleted_elsewhere', 10, 1 );

/**
 * Reclaim credit a deleted refund handed out.
 *
 * Covers the "Also return store credit" amount and a refund paid through the
 * store credit gateway. ("Refund as store credit" refunds are reconciled by
 * sscp_handle_refund_deleted().)
 *
 * @param int $refund_id Deleted refund ID.
 * @param int $order_id  Parent order ID.
 */
function sscp_reclaim_wallet_credit_on_refund_delete( $refund_id, $order_id ) {
	$refund_id = absint( $refund_id );
	$order_id  = absint( $order_id );
	$order     = wc_get_order( $order_id );

	if ( ! $order || ! $order->get_user_id() ) {
		return;
	}

	$map      = $order->get_meta( '_sscp_redeemed_return_map' );
	$snapshot = sscp_refund_delete_snapshot( $refund_id );
	$gateway  = $snapshot && ! empty( $snapshot['refunded_payment'] ) && SSCP_CREDIT_GATEWAY_ID === $snapshot['payment_method'];

	if ( ! $gateway && ! ( is_array( $map ) && isset( $map[ $refund_id ] ) ) ) {
		return;
	}

	// Same lock as the paths that return or re-reserve this order's credit, so a
	// duplicate delete request cannot reclaim the same refund twice.
	$lock_key = 'order_credit_restore_' . $order_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	sscp_refresh_order_cache( $order_id );
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$reclaim = 0.0;
	$kept    = 0.0;

	// Spent credit returned with the refund.
	$map = $order->get_meta( '_sscp_redeemed_return_map' );
	if ( is_array( $map ) && isset( $map[ $refund_id ] ) ) {
		$amount = round( (float) $map[ $refund_id ], 4 );
		unset( $map[ $refund_id ] );

		$order->update_meta_data( '_sscp_redeemed_return_map', $map );
		$order->update_meta_data( '_sscp_credit_redeemed_returned', max( 0.0, round( (float) $order->get_meta( '_sscp_credit_redeemed_returned' ) - $amount, 4 ) ) );

		// Once the order has handed back all of its spent credit (it was refunded,
		// cancelled or failed), that restore already covered this share, so the
		// customer keeps it. Lowering the returned total above still matters: if
		// the order is paid again, the re-reservation then takes back the full
		// amount.
		if ( $order->get_meta( '_sscp_credit_redeemed_restored' ) ) {
			$kept += $amount;
		} else {
			$reclaim += $amount;
		}
	}

	// A refund the store credit gateway paid back to the wallet. A refunded or
	// cancelled order has already returned the rest of the payment, so this
	// share is owed to the customer either way.
	if ( $gateway ) {
		$paid_base   = (float) $order->get_meta( '_sscp_paid_with_credit' );
		$restored    = (float) $order->get_meta( '_sscp_paid_with_credit_restored' );
		$order_total = (float) $order->get_total();

		if ( $paid_base > 0 && $order_total > 0 && $restored > 0 ) {
			$amount = round( min( $restored, $paid_base * ( (float) $snapshot['amount'] / $order_total ) ), 4 );

			if ( $order->has_status( array( 'refunded', 'cancelled' ) ) ) {
				$kept += $amount;
			} else {
				$order->update_meta_data( '_sscp_paid_with_credit_restored', round( $restored - $amount, 4 ) );
				$reclaim += $amount;
			}
		}
	}

	if ( $kept > 0 ) {
		$order->add_order_note(
			sprintf(
				/* translators: %s: formatted store credit amount */
				__( 'A refund was deleted. The %s of store credit it returned has not been reclaimed, because the order has since returned all of its store credit to the customer.', 'relywp-store-credit-wallet' ),
				wp_strip_all_tags( sscp_format_credit( $kept ) )
			)
		);
	}

	if ( $reclaim <= 0 ) {
		$order->save();
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	sscp_reclaim_credit(
		$order->get_user_id(),
		$reclaim,
		sprintf(
			/* translators: %s: order number */
			__( 'Store credit reclaimed: a refund was deleted from order #%s', 'relywp-store-credit-wallet' ),
			$order->get_order_number()
		),
		$order
	);

	$order->add_order_note( sprintf(
		/* translators: %s: formatted store credit amount */
		__( 'A refund was deleted. The %s of store credit it returned to the customer\'s wallet has been reclaimed.', 'relywp-store-credit-wallet' ),
		wp_strip_all_tags( sscp_format_credit( $reclaim ) )
	) );
	$order->save();

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
add_action( 'woocommerce_refund_deleted', 'sscp_reclaim_wallet_credit_on_refund_delete', 10, 2 );

/**
 * Give back credit that a deleted refund had taken back - when no money left the store.
 *
 * Purchased credit (top-ups, gift cards, gifts, memberships) and cashback are
 * reduced when their order is partly refunded. If that refund is deleted and no
 * money was paid out through a gateway, the reduction is undone by re-running
 * those reconciliations against the order's remaining refunds. If a gateway did
 * pay money out, deleting the record does not bring that money back, so the
 * reductions stand (set aside from the remaining refunds, so later ones are
 * still reconciled correctly) and the order is noted.
 *
 * @param int $refund_id Deleted refund ID.
 * @param int $order_id  Parent order ID.
 */
function sscp_resync_credit_on_refund_delete( $refund_id, $order_id ) {
	$order = wc_get_order( absint( $order_id ) );
	if ( ! $order || $order->has_status( array( 'refunded', 'cancelled', 'failed' ) ) ) {
		return;
	}

	$snapshot = sscp_refund_delete_snapshot( $refund_id );

	// Unknown (deleted outside the order screen) is treated as paid out: never
	// hand credit back on a guess.
	$paid_out = ! $snapshot || ( ! empty( $snapshot['refunded_payment'] ) && SSCP_CREDIT_GATEWAY_ID !== $snapshot['payment_method'] );

	if ( ! $paid_out ) {
		/**
		 * Re-run the partial-refund reconciliations after a refund was removed,
		 * allowing credit taken back by it to be returned.
		 *
		 * @param int  $order_id Order ID.
		 * @param bool $resync   Always true: amounts may be given back as well as taken.
		 */
		do_action( 'sscp_refund_removed', $order->get_id(), true );
		return;
	}

	/**
	 * Set aside the credit a removed, paid-out refund took back.
	 *
	 * The reduction stands, but the refund no longer counts towards the order's
	 * refunded share. Each partial-refund reconciliation records the difference
	 * apart from what it took back, so later refunds still take their own share
	 * and deleting one of them gives back only what that one took.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $mode     Always 'detach'.
	 */
	do_action( 'sscp_paid_refund_removed', $order->get_id(), 'detach' );

	$reversed = $order->get_meta( '_sscp_credit_earned_clawed' )
		|| $order->get_meta( '_sscp_subs_credit_clawed' )
		|| sscp_order_has_partial_award_reversals( $order );

	if ( $reversed ) {
		$order->add_order_note( sprintf(
			/* translators: %s: payment method title */
			__( 'A refund that was paid back through %s was deleted. That money has already left the store, so the store credit taken back because of the refund has not been given back. Adjust the customer\'s credit manually if needed.', 'relywp-store-credit-wallet' ),
			$snapshot && ! empty( $snapshot['payment_title'] ) ? $snapshot['payment_title'] : __( 'the payment gateway', 'relywp-store-credit-wallet' )
		) );
	}
}
add_action( 'woocommerce_refund_deleted', 'sscp_resync_credit_on_refund_delete', 20, 2 );

/**
 * Whether any purchased-credit award on an order has been partly taken back.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function sscp_order_has_partial_award_reversals( $order ) {
	foreach ( array( '_sscp_topup_awarded', '_sscp_giftcard_awarded', '_sscp_gift_awarded' ) as $key ) {
		$awarded = $order->get_meta( $key );
		if ( ! is_array( $awarded ) ) {
			continue;
		}

		foreach ( $awarded as $entry ) {
			if ( ! empty( $entry['reversed'] ) ) {
				return true;
			}
		}
	}

	return false;
}
