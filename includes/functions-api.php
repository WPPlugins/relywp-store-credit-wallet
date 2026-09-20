<?php
/**
 * Public API: high-level helpers for awarding, spending and querying credit.
 *
 * These functions are the stable integration surface for other plugins
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Add store credit to a user's account balance.
 *
 * @param int    $user_id User ID.
 * @param float  $amount  Amount to add (positive).
 * @param string $note    Reason / note.
 * @param array  $args    Optional type|reference|order_id|voucher_id.
 * @return float New balance.
 */
function sscp_add_credit( $user_id, $amount, $note = '', $args = array() ) {
	$amount = abs( round( (float) $amount, 4 ) );
	$type   = isset( $args['type'] ) ? $args['type'] : 'admin';
	return sscp_adjust_balance( $user_id, $amount, $type, $note, $args );
}

/**
 * Deduct store credit from a user's account balance.
 *
 * @param int    $user_id User ID.
 * @param float  $amount  Amount to deduct (positive).
 * @param string $note    Reason / note.
 * @param array  $args    Optional type|reference|order_id|voucher_id.
 * @return float New balance.
 */
function sscp_deduct_credit( $user_id, $amount, $note = '', $args = array() ) {
	$amount = abs( round( (float) $amount, 4 ) );
	$type   = isset( $args['type'] ) ? $args['type'] : 'spend';
	return sscp_adjust_balance( $user_id, -$amount, $type, $note, $args );
}

/**
 * Award credit to a user using the configured delivery method.
 *
 * Depending on settings the credit is added to the account balance, issued
 * as a voucher, or both. This is the recommended way to grant earned credit.
 *
 * @param int    $user_id User ID.
 * @param float  $amount  Amount.
 * @param array  $args    note|source|order_id|delivery (account|voucher)|expires_days.
 * @return array Result with keys: balance, voucher_id (or 0).
 */
function sscp_award_credit( $user_id, $amount, $args = array() ) {
	$user_id = absint( $user_id );
	$amount  = abs( round( (float) $amount, 4 ) );

	$result = array(
		'balance'    => $user_id ? sscp_get_balance( $user_id ) : 0.0,
		'voucher_id' => 0,
		'delivery'   => 'none',
		'awarded'    => 0.0,
	);

	if ( ! $user_id || $amount <= 0 ) {
		return $result;
	}

	$defaults = array(
		'note'         => '',
		'source'       => 'earn',
		'order_id'     => 0,
		'delivery'     => sscp_get_credit_delivery_method(),
		'expires_days' => 0,
	);
	$args = wp_parse_args( $args, $defaults );

	/**
	 * Filter the amount before it is awarded.
	 *
	 * @param float $amount  Amount.
	 * @param int   $user_id User ID.
	 * @param array $args    Award args.
	 */
	$amount = (float) apply_filters( 'sscp_award_credit_amount', $amount, $user_id, $args );

	if ( $amount <= 0 ) {
		return $result;
	}

	$delivery = $args['delivery'];

	if ( 'voucher' === $delivery && sscp_voucher_credit_enabled() ) {
		$voucher_args = array(
			'user_id'      => $user_id,
			'amount'       => $amount,
			'source'       => $args['source'],
			'note'         => $args['note'],
			'order_id'     => $args['order_id'],
			'date_expires' => sscp_calc_expiry_date( $args['expires_days'] ),
		);

		$voucher_id = sscp_create_voucher( $voucher_args );

		if ( is_wp_error( $voucher_id ) ) {
			// One retry: the most likely failure is transient (a duplicate
			// coupon-code race regenerates a fresh code on the next attempt).
			$voucher_id = sscp_create_voucher( $voucher_args );
		}

		if ( ! is_wp_error( $voucher_id ) ) {
			$result['voucher_id'] = $voucher_id;
			$result['delivery']   = 'voucher';
			$result['awarded']    = $amount;
			do_action( 'sscp_credit_awarded', $user_id, $amount, 'voucher', $args );
			return $result;
		}

		// The voucher could not be created. Losing the award entirely is worse
		// than delivering it the other way, so fall back to the account balance.
		// Only when there is no balance to fall back to (a voucher-only store,
		// where balance credit would be invisible to the customer) is the failure
		// reported to the caller instead: `awarded` stays 0 and `error` carries
		// the WP_Error, so money-critical callers (refund-to-credit) can abort.
		if ( ! sscp_account_credit_enabled() ) {
			$result['error'] = $voucher_id;

			/**
			 * Fires when an award could not be delivered at all.
			 *
			 * @param int      $user_id User ID.
			 * @param float    $amount  Amount that failed to deliver.
			 * @param array    $args    Award args.
			 * @param WP_Error $error   The voucher creation error.
			 */
			do_action( 'sscp_award_credit_failed', $user_id, $amount, $args, $voucher_id );

			return $result;
		}

		$args['note'] = trim( $args['note'] . ' ' . __( '(voucher could not be issued - credited to balance instead)', 'relywp-store-credit-wallet' ) );
	}

	// Default: account balance.
	$result['balance']  = sscp_adjust_balance(
		$user_id,
		$amount,
		$args['source'],
		$args['note'],
		array( 'order_id' => $args['order_id'] )
	);
	$result['delivery'] = 'account';
	$result['awarded']  = $amount;
	do_action( 'sscp_credit_awarded', $user_id, $amount, 'account', $args );

	return $result;
}

/**
 * Get the configured credit delivery method for earned credit.
 *
 * @return string account|voucher
 */
function sscp_get_credit_delivery_method() {
	$method = sscp_get_option( 'credit_delivery_method' );

	if ( 'voucher' === $method && sscp_voucher_credit_enabled() ) {
		return 'voucher';
	}

	if ( ! sscp_account_credit_enabled() && sscp_voucher_credit_enabled() ) {
		return 'voucher';
	}

	return 'account';
}

/**
 * Calculate an expiry datetime string from a number of days.
 *
 * @param int  $days         Days from now. 0 for no expiry.
 * @param bool $use_fallback Whether 0 may fall back to the global credit expiry
 *                           setting. Pass false where 0 is a promise of "never
 *                           expires" (e.g. the gifting setting says exactly that).
 * @return string|null
 */
function sscp_calc_expiry_date( $days, $use_fallback = true ) {
	$days = absint( $days );

	if ( ! $days && $use_fallback && sscp_option_enabled( 'enable_credit_expiry' ) ) {
		// Fall back to the global expiry setting - but only when the credit
		// expiry feature is actually switched on. credit_expiry_days defaults to
		// 365 even on stores that never enabled expiry, so reading it ungated
		// would silently stamp a one-year expiry on every voucher.
		$days = absint( sscp_get_option( 'credit_expiry_days' ) );
	}

	if ( ! $days ) {
		return null;
	}

	// Build the expiry as a real UTC datetime string. WooCommerce parses this
	// (and stores coupon expiry) in UTC, so basing it on the site-local
	// current_time('timestamp') would offset the expiry by the site's UTC offset.
	return gmdate( 'Y-m-d H:i:s', time() + ( $days * DAY_IN_SECONDS ) );
}

/**
 * Convenience: get a user's available credit total.
 *
 * @param int $user_id User ID.
 * @return float
 */
function sscp_get_available_credit( $user_id = 0 ) {
	$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
	return sscp_get_total_available_credit( $user_id );
}

/**
 * The fraction of a purchased line item's value that the customer actually paid,
 * after cart-level discounts (coupons) are taken into account.
 *
 * "Buy credit" products (top-ups, gift cards, gifting) set their own line price, so
 * a coupon that reduces the line below that price would otherwise let a customer
 * pay less than face value yet still receive the full configured credit. Scaling
 * the awarded credit by this ratio ties the credit granted to the amount actually
 * paid. An intentionally configured below-face-value price (e.g. "buy a $100
 * voucher for $90") is preserved because that discount is baked into the line
 * subtotal, which this ratio measures against - not into the coupon.
 *
 * @param WC_Order_Item $item Order line item.
 * @return float Ratio between 0 and 1 (1 when the line has no reducible value).
 */
function sscp_order_item_paid_ratio( $item ) {
	if ( ! is_object( $item ) || ! method_exists( $item, 'get_subtotal' ) ) {
		return 1.0;
	}

	// Subtotal is the line value before coupon discounts but after the product's
	// own configured price, so it reflects any intentional below-face-value pricing.
	$subtotal = (float) $item->get_subtotal() + (float) $item->get_subtotal_tax();

	// A zero (or negative) line subtotal means the product itself is free by
	// configuration rather than by a coupon, so the full configured credit stands.
	if ( $subtotal <= 0 ) {
		return 1.0;
	}

	$paid  = (float) $item->get_total() + (float) $item->get_total_tax();
	$ratio = $paid / $subtotal;

	// Never award more than the configured value, and never a negative amount.
	return max( 0.0, min( 1.0, $ratio ) );
}
