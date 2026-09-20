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

	return false;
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

	$order = wc_get_order( absint( $order_id ) );
	if ( ! $order ) {
		return;
	}

	$recorded = round( (float) $order->get_meta( '_sscp_refunded_to_credit' ), 4 );
	if ( $recorded <= 0 ) {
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

		if ( $amount > 0 && $user_id ) {
			sscp_reclaim_credit(
				$user_id,
				$amount,
				sprintf(
					/* translators: %s: order number */
					__( 'Store credit reclaimed: a refund was deleted from order #%s', 'relywp-store-credit-wallet' ),
					$order->get_order_number()
				),
				$order
			);

			$order->add_order_note( sprintf(
				/* translators: %s: formatted store credit amount */
				__( 'A refund issued as store credit was deleted. %s of credit has been reclaimed from the customer.', 'relywp-store-credit-wallet' ),
				wp_strip_all_tags( sscp_format_credit( $amount ) )
			) );
		} elseif ( $amount > 0 ) {
			$order->add_order_note( __( 'A refund issued as store credit was deleted, but the order has no customer account to reclaim the credit from. Please review.', 'relywp-store-credit-wallet' ) );
		}

		$order->save();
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
}
add_action( 'woocommerce_refund_deleted', 'sscp_handle_refund_deleted', 10, 2 );
