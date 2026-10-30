<?php
/**
 * Credit vouchers, implemented as WooCommerce coupons.
 *
 * Each voucher is a `shop_coupon` with a unique code (prefixed `credit-`) and a
 * `fixed_cart` discount equal to its remaining balance. Vouchers are assigned to
 * a single customer (via the coupon's email restriction) so only they can apply
 * it. When an order is placed, the amount actually discounted is subtracted from
 * the coupon so the balance carries over to future orders, gift-card style.
 *
 * This file replaces the legacy custom-table voucher system. The public function
 * names and the object shape returned by sscp_get_voucher() are preserved so the
 * rest of the plugin (gifting, top-up, My Account, emails) keeps working.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* -------------------------------------------------------------------------
 * Identification helpers
 * ---------------------------------------------------------------------- */

/**
 * Get the configured voucher code prefix (lowercase, trailing hyphen).
 *
 * @return string
 */
function sscp_get_voucher_code_prefix() {
	$prefix = sscp_get_option( 'voucher_code_prefix' );
	$prefix = $prefix ? strtolower( preg_replace( '/[^a-z0-9]/i', '', $prefix ) ) : 'credit';
	if ( '' === $prefix ) {
		$prefix = 'credit';
	}
	return $prefix . '-';
}

/**
 * Whether a coupon code belongs to the credit voucher system.
 *
 * @param string $code Coupon code.
 * @return bool
 */
function sscp_is_credit_coupon_code( $code ) {
	$code = strtolower( (string) $code );
	return 0 === strpos( $code, sscp_get_voucher_code_prefix() ) || 0 === strpos( $code, 'credit-' );
}

/**
 * Get the configured template coupon ID, if any.
 *
 * @return int
 */
function sscp_get_voucher_template_coupon_id() {
	return absint( sscp_get_option( 'voucher_template_coupon' ) );
}

/**
 * Get the number of days after creation before a voucher expires.
 *
 * @return int Days, or 0 when voucher expiry is disabled.
 */
function sscp_get_voucher_expiry_days() {
	if ( ! sscp_option_enabled( 'enable_voucher_expiry' ) ) {
		return 0;
	}
	return absint( sscp_get_option( 'voucher_expiry_days' ) );
}

/**
 * Find a coupon ID by code across all statuses (publish, draft, trash).
 *
 * WooCommerce's wc_get_coupon_id_by_code() only matches published coupons; this
 * is needed for depleted vouchers that have been moved out of publish.
 *
 * @param string $code Coupon code.
 * @return int
 */
function sscp_get_coupon_id_by_code_any( $code ) {
	global $wpdb;

	$code = function_exists( 'wc_format_coupon_code' ) ? wc_format_coupon_code( $code ) : strtolower( $code );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coupon lookup across statuses.
	$id = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_title = %s AND post_type = 'shop_coupon' AND post_status IN ( 'publish', 'draft', 'trash' ) ORDER BY ID DESC LIMIT 1",
			$code
		)
	);

	return (int) $id;
}

/**
 * Coupon-ID lookup for order-save hot paths: cached per request, cheapest first.
 *
 * wc_get_coupon_id_by_code() is object-cached but only matches published
 * coupons (a depleted voucher moved to draft escapes it), so it is tried first
 * and the all-statuses query runs only on a miss. The per-request memo means
 * one order save never pays for the same code twice.
 *
 * @param string $code Coupon code.
 * @return int
 */
function sscp_get_coupon_id_by_code_cached( $code ) {
	static $memo = array();

	$code = strtolower( (string) $code );
	if ( '' === $code ) {
		return 0;
	}

	if ( ! array_key_exists( $code, $memo ) ) {
		$id = function_exists( 'wc_get_coupon_id_by_code' ) ? (int) wc_get_coupon_id_by_code( $code ) : 0;
		if ( ! $id ) {
			$id = sscp_get_coupon_id_by_code_any( $code );
		}
		$memo[ $code ] = (int) $id;
	}

	return $memo[ $code ];
}

/* -------------------------------------------------------------------------
 * Code generation
 * ---------------------------------------------------------------------- */

/**
 * Generate a unique voucher coupon code.
 *
 * @param string $prefix Unused; kept for backwards compatibility.
 * @return string
 */
function sscp_generate_voucher_code( $prefix = '' ) {
	$prefix = sscp_get_voucher_code_prefix();

	do {
		$random = strtolower( wp_generate_password( 10, false, false ) );
		$code   = $prefix . $random;
	} while ( sscp_get_coupon_id_by_code_any( $code ) );

	return $code;
}

/* -------------------------------------------------------------------------
 * Create
 * ---------------------------------------------------------------------- */

/**
 * Copy restriction settings from the configured template coupon onto a voucher.
 *
 * The discount type, amount, code and customer restriction are always set by the
 * voucher system itself, so only the usage/restriction rules are copied here.
 *
 * @param WC_Coupon $coupon Target voucher coupon.
 */
function sscp_apply_voucher_template_settings( $coupon ) {
	$template_id = sscp_get_voucher_template_coupon_id();
	if ( ! $template_id ) {
		return;
	}

	$template = new WC_Coupon( $template_id );
	if ( ! $template->get_id() ) {
		return;
	}

	$coupon->set_individual_use( $template->get_individual_use() );
	$coupon->set_exclude_sale_items( $template->get_exclude_sale_items() );
	$coupon->set_free_shipping( $template->get_free_shipping() );
	$coupon->set_product_ids( $template->get_product_ids() );
	$coupon->set_excluded_product_ids( $template->get_excluded_product_ids() );
	$coupon->set_product_categories( $template->get_product_categories() );
	$coupon->set_excluded_product_categories( $template->get_excluded_product_categories() );
	$coupon->set_minimum_amount( $template->get_minimum_amount() );
	$coupon->set_maximum_amount( $template->get_maximum_amount() );
}

/**
 * Create a credit voucher (WooCommerce coupon).
 *
 * @param array $args code|user_id|amount|currency|source|note|order_id|date_expires|log.
 *                    Set 'log' => false to skip the credit-history entry when the
 *                    caller already records the movement itself (e.g. converting an
 *                    account balance to a voucher, which logs the balance deduction).
 * @return int|WP_Error Voucher (coupon) ID on success.
 */
function sscp_create_voucher( $args = array() ) {
	if ( ! class_exists( 'WC_Coupon' ) ) {
		return new WP_Error( 'sscp_no_wc', __( 'WooCommerce is required to create vouchers.', 'relywp-store-credit-wallet' ) );
	}

	$defaults = array(
		'code'         => '',
		'user_id'      => 0,
		'amount'       => 0,
		'currency'     => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
		'source'       => 'admin',
		'note'         => '',
		'order_id'     => 0,
		'date_expires' => null,
		'log'          => true,
	);
	$args   = wp_parse_args( $args, $defaults );
	$amount = round( (float) $args['amount'], 4 );

	if ( $amount <= 0 ) {
		return new WP_Error( 'sscp_invalid_amount', __( 'Voucher amount must be greater than zero.', 'relywp-store-credit-wallet' ) );
	}

	$code    = $args['code'] ? strtolower( sanitize_text_field( $args['code'] ) ) : sscp_generate_voucher_code();
	$user_id = absint( $args['user_id'] );

	$coupon = new WC_Coupon();
	$coupon->set_code( $code );

	// Copy restriction rules from the template (if any) before forcing essentials.
	sscp_apply_voucher_template_settings( $coupon );

	$coupon->set_discount_type( 'fixed_cart' );
	$coupon->set_amount( $amount );
	$coupon->set_description( $args['note'] ? $args['note'] : __( 'Store credit voucher', 'relywp-store-credit-wallet' ) );

	// Expiry.
	if ( ! empty( $args['date_expires'] ) ) {
		$ts = is_numeric( $args['date_expires'] ) ? (int) $args['date_expires'] : strtotime( $args['date_expires'] );
		if ( $ts ) {
			$coupon->set_date_expires( $ts );
		}
	} else {
		// Fall back to the global voucher expiry setting when no explicit date is given.
		$expiry_days = sscp_get_voucher_expiry_days();
		if ( $expiry_days ) {
			// WC_Coupon treats a numeric expiry as a UTC timestamp, so base it on
			// real UTC now (time()) rather than the site-local current_time().
			$coupon->set_date_expires( time() + ( $expiry_days * DAY_IN_SECONDS ) );
		}
	}

	// Restrict to the assigned customer so only they can apply it.
	if ( $user_id ) {
		$user = get_userdata( $user_id );
		if ( $user && $user->user_email ) {
			$coupon->set_email_restrictions( array( strtolower( $user->user_email ) ) );
		}
	}

	$coupon->update_meta_data( '_sscp_credit_voucher', 'yes' );
	$coupon->update_meta_data( '_sscp_user_id', $user_id );
	$coupon->update_meta_data( '_sscp_initial_amount', $amount );
	$coupon->update_meta_data( '_sscp_currency', sanitize_text_field( $args['currency'] ) );
	$coupon->update_meta_data( '_sscp_source', sanitize_key( $args['source'] ) );
	$coupon->update_meta_data( '_sscp_note', sanitize_text_field( $args['note'] ) );
	$coupon->update_meta_data( '_sscp_order_id', absint( $args['order_id'] ) );
	$coupon->update_meta_data( '_sscp_status', 'active' );

	$voucher_id = $coupon->save();

	if ( ! $voucher_id ) {
		return new WP_Error( 'sscp_voucher_insert_failed', __( 'Could not create the voucher.', 'relywp-store-credit-wallet' ) );
	}

	// New voucher for this user - drop the cached set so later reads include it.
	sscp_flush_user_voucher_cache( $user_id );

	// Record the voucher in the customer's credit history. Account-balance awards
	// are logged inside sscp_adjust_balance(); vouchers are a separate (coupon)
	// system that never touches the balance, so without this every voucher - bought
	// via the "Buy Credit" tab, refunded, earned, gifted or issued by an admin -
	// would be silently absent from the history timeline.
	//
	// The entry is typed by its source, exactly as the account-balance branch types
	// its entry (sscp_award_credit() passes the source straight to sscp_adjust_balance()
	// as the log type). A top-up voucher therefore reads the same as a top-up to
	// balance, and source-filtered totals (e.g. the cashback panel's "earn" total)
	// count it regardless of how it was delivered. The balance figure stored is the
	// voucher's own value (mirroring the 'voucher_spend' entries), since the account
	// balance is unchanged. Callers that already log the movement themselves pass
	// 'log' => false to avoid a duplicate entry.
	if ( $user_id && $args['log'] ) {
		$log_type = $args['source'] ? sanitize_key( $args['source'] ) : 'voucher_create';
		sscp_add_log(
			$user_id,
			$amount,
			$amount,
			$log_type,
			$args['note'] ? $args['note'] : __( 'Store credit voucher issued', 'relywp-store-credit-wallet' ),
			array(
				'order_id'   => absint( $args['order_id'] ),
				'voucher_id' => (int) $voucher_id,
			)
		);
	}

	/**
	 * Fires after a credit voucher is created.
	 *
	 * @param int   $voucher_id Voucher (coupon) ID.
	 * @param array $args       Voucher data.
	 */
	do_action( 'sscp_voucher_created', $voucher_id, $args );

	return (int) $voucher_id;
}

/* -------------------------------------------------------------------------
 * Read
 * ---------------------------------------------------------------------- */

/**
 * Build a voucher object (legacy shape) from a coupon.
 *
 * @param WC_Coupon $coupon Coupon.
 * @return object
 */
/**
 * A voucher's stored balance, in the shop's base currency.
 *
 * Every read of a voucher balance goes through here, because the obvious readings
 * are both wrong under a currency switcher. get_amount() in 'view' context runs
 * sscp_voucher_coupon_amount(), which grosses the figure down for WooCommerce's
 * discount maths; 'edit' context avoids that filter but not the switcher, which
 * does more than filter - WOOCS converts the amount while the coupon is loading
 * and writes the result back onto the object, so the property itself is in the
 * active currency by the time anything reads it.
 *
 * The `coupon_amount` meta is the one figure neither of those touches. Balances
 * are held in the base currency throughout the plugin - callers convert for
 * display through sscp_format_credit() and settle in base - so this keeps every
 * caller in the unit it expects.
 *
 * @param WC_Coupon|int $coupon Coupon object or ID.
 * @return float Stored balance in the base currency.
 */
function sscp_get_voucher_stored_amount( $coupon ) {
	$id     = is_object( $coupon ) ? $coupon->get_id() : absint( $coupon );
	$stored = $id ? get_post_meta( $id, 'coupon_amount', true ) : '';

	// No meta row yet - a coupon built in memory and not saved. Its own property is
	// then the only value there is, and no switcher has seen it.
	if ( '' === $stored || null === $stored ) {
		$stored = is_object( $coupon ) ? $coupon->get_amount( 'edit' ) : 0;
	}

	return round( (float) $stored, 4 );
}

function sscp_voucher_object_from_coupon( $coupon ) {
	$id      = $coupon->get_id();
	$amount  = sscp_get_voucher_stored_amount( $coupon );
	$post    = get_post( $id );
	$expires = $coupon->get_date_expires();

	$expires_str = $expires ? $expires->date( 'Y-m-d H:i:s' ) : null;
	// WC_DateTime::getTimestamp() returns a real UTC timestamp, so compare it
	// against real UTC now (time()) rather than the site-local current_time().
	$is_expired  = $expires && $expires->getTimestamp() < time();

	$status_meta = $coupon->get_meta( '_sscp_status' );
	if ( 'cancelled' === $status_meta ) {
		$status = 'cancelled';
	} elseif ( $post && 'trash' === $post->post_status ) {
		$status = 'used';
	} elseif ( $amount <= 0 ) {
		$status = 'used';
	} elseif ( $is_expired ) {
		$status = 'expired';
	} else {
		$status = 'active';
	}

	$initial = (float) $coupon->get_meta( '_sscp_initial_amount' );
	if ( $initial <= 0 ) {
		$initial = $amount;
	}

	$created = $coupon->get_date_created();

	return (object) array(
		'id'               => (int) $id,
		'code'             => $coupon->get_code(),
		'user_id'          => (int) $coupon->get_meta( '_sscp_user_id' ),
		'initial_amount'   => $initial,
		'remaining_amount' => $amount,
		'currency'         => $coupon->get_meta( '_sscp_currency' ),
		'status'           => $status,
		'source'           => $coupon->get_meta( '_sscp_source' ),
		'note'             => $coupon->get_meta( '_sscp_note' ) ? $coupon->get_meta( '_sscp_note' ) : $coupon->get_description(),
		'order_id'         => (int) $coupon->get_meta( '_sscp_order_id' ),
		'date_created'     => $created ? $created->date( 'Y-m-d H:i:s' ) : '',
		'date_expires'     => $expires_str,
	);
}

/**
 * Get a single voucher by ID or code.
 *
 * @param int|string $id_or_code Voucher (coupon) ID or code.
 * @return object|null
 */
function sscp_get_voucher( $id_or_code ) {
	if ( ! class_exists( 'WC_Coupon' ) ) {
		return null;
	}

	if ( is_numeric( $id_or_code ) ) {
		$id = absint( $id_or_code );
	} else {
		$id = sscp_get_coupon_id_by_code_any( $id_or_code );
	}

	if ( ! $id ) {
		return null;
	}

	$coupon = new WC_Coupon( $id );
	if ( ! $coupon->get_id() ) {
		return null;
	}

	// Templates are not redeemable vouchers.
	if ( 'yes' === $coupon->get_meta( '_sscp_voucher_template' ) ) {
		return null;
	}

	// A coupon is only ever treated as a credit voucher when it carries our own
	// flag. Matching on the code prefix alone would let an ordinary store coupon
	// that merely starts with "credit-" be drained and trashed as if it were a
	// voucher, so the meta flag is authoritative.
	if ( 'yes' !== $coupon->get_meta( '_sscp_credit_voucher' ) ) {
		return null;
	}

	return sscp_voucher_object_from_coupon( $coupon );
}

/**
 * Request-scoped store backing the per-user voucher cache.
 *
 * Returns a reference to a static array keyed by user ID, so the reader
 * (sscp_get_user_vouchers) and the invalidator (sscp_flush_user_voucher_cache)
 * share one in-memory cache for the duration of the request.
 *
 * @return array Reference to the cache store.
 */
function &sscp_user_voucher_cache() {
	static $store = array();
	return $store;
}

/**
 * Invalidate the request-scoped voucher cache.
 *
 * Must be called by any code that creates, updates, redeems, re-owns or deletes
 * a voucher so a later read in the same request sees the change. Every voucher
 * mutation funnels through the handful of writer functions in this file, which
 * each call this, so callers elsewhere do not need to.
 *
 * @param int $user_id Optional. Clear just this user; 0 clears every user.
 * @return void
 */
function sscp_flush_user_voucher_cache( $user_id = 0 ) {
	$store   = &sscp_user_voucher_cache();
	$user_id = absint( $user_id );

	if ( $user_id ) {
		unset( $store[ $user_id ] );
	} else {
		$store = array();
	}
}

/**
 * Get vouchers belonging to a user.
 *
 * @param int    $user_id User ID.
 * @param string $status  active|used|expired|cancelled|any.
 * @return array
 */
function sscp_get_user_vouchers( $user_id, $status = 'active' ) {
	$user_id = absint( $user_id );
	if ( ! $user_id || ! class_exists( 'WC_Coupon' ) ) {
		return array();
	}

	// A user's full voucher set (all statuses) is loaded once per request and
	// reused by every caller - the redeemable set, balance map, totals and admin
	// listings all filter the same base set - so the unbounded coupon query and
	// the per-coupon loads it drives run once per user, not several times per page.
	// sscp_flush_user_voucher_cache() clears this whenever a voucher is written.
	$store = &sscp_user_voucher_cache();

	if ( ! isset( $store[ $user_id ] ) ) {
		$base_args = array(
			'post_type'              => 'shop_coupon',
			'orderby'                => 'ID',
			'order'                  => 'DESC',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'             => array(
				array(
					'key'   => '_sscp_user_id',
					'value' => $user_id,
				),
			),
		);

		// Spendable vouchers are always published (they are trashed the moment they
		// are depleted or cancelled), so this set is naturally small - and it is the
		// one every money figure is derived from, so it is never capped. Truncating it
		// would silently understate a customer's voucher balance.
		$ids = get_posts( array_merge( $base_args, array(
			'post_status'    => 'publish',
			'posts_per_page' => -1,
		) ) );

		/**
		 * Filter how many of a customer's spent/cancelled vouchers are loaded.
		 *
		 * Unlike the live vouchers above, these only feed history listings and grow
		 * without bound on a busy store - and every row costs a coupon load, on the
		 * account page and on each row of the admin Customers list. Newest first.
		 *
		 * @param int $limit   Maximum historical vouchers to load.
		 * @param int $user_id User ID.
		 */
		$limit = (int) apply_filters( 'sscp_user_vouchers_history_limit', 500, $user_id );
		$limit = $limit > 0 ? $limit : 500;

		$ids = array_merge( $ids, get_posts( array_merge( $base_args, array(
			'post_status'    => array( 'draft', 'trash' ),
			'posts_per_page' => $limit,
		) ) ) );

		// Prime the meta cache in one query rather than one per coupon load below.
		if ( ! empty( $ids ) ) {
			update_meta_cache( 'post', $ids );
		}

		$vouchers = array();
		foreach ( $ids as $id ) {
			$voucher = sscp_get_voucher( $id );
			if ( $voucher ) {
				$vouchers[] = $voucher;
			}
		}

		$store[ $user_id ] = $vouchers;
	}

	if ( 'any' === $status || '' === $status ) {
		return $store[ $user_id ];
	}

	$filtered = array();
	foreach ( $store[ $user_id ] as $voucher ) {
		if ( $voucher->status === $status ) {
			$filtered[] = $voucher;
		}
	}

	return $filtered;
}

/**
 * Get all active vouchers for a user that still have a remaining balance.
 *
 * @param int $user_id User ID.
 * @return array
 */
function sscp_get_redeemable_vouchers( $user_id ) {
	$vouchers = sscp_get_user_vouchers( $user_id, 'active' );
	return array_values(
		array_filter(
			$vouchers,
			function ( $v ) {
				return (float) $v->remaining_amount > 0;
			}
		)
	);
}

/**
 * Total remaining voucher credit available to a user.
 *
 * @param int $user_id User ID.
 * @return float
 */
function sscp_get_total_voucher_credit( $user_id ) {
	$total = 0.0;
	foreach ( sscp_get_redeemable_vouchers( $user_id ) as $voucher ) {
		$total += (float) $voucher->remaining_amount;
	}
	return round( $total, 4 );
}

/**
 * Active voucher totals for many customers at once.
 *
 * The admin Customers list needs each row's voucher credit and active voucher
 * count. Asking sscp_get_total_voucher_credit() per row runs the full per-user
 * load - two post queries plus a WC_Coupon load for every voucher that customer
 * has ever held - twenty times over, which is the single slowest thing on the
 * screen. Only *spendable* vouchers matter here and those are always published,
 * so one query covers the whole page.
 *
 * The status is still derived by sscp_voucher_object_from_coupon(), so these
 * figures can never drift from the ones the customer is shown.
 *
 * @param int[] $user_ids User IDs.
 * @return array user_id => array( 'total' => float, 'count' => int )
 */
function sscp_get_users_active_voucher_totals( $user_ids ) {
	$user_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $user_ids ) ) ) );
	$totals   = array();

	foreach ( $user_ids as $user_id ) {
		$totals[ $user_id ] = array(
			'total' => 0.0,
			'count' => 0,
		);
	}

	if ( empty( $user_ids ) || ! class_exists( 'WC_Coupon' ) ) {
		return $totals;
	}

	// Anyone whose full voucher set is already loaded this request is answered from
	// that set, so the two paths can never disagree within a request.
	$store   = &sscp_user_voucher_cache();
	$pending = array();

	foreach ( $user_ids as $user_id ) {
		if ( ! isset( $store[ $user_id ] ) ) {
			$pending[] = $user_id;
			continue;
		}

		foreach ( $store[ $user_id ] as $voucher ) {
			if ( 'active' === $voucher->status && (float) $voucher->remaining_amount > 0 ) {
				$totals[ $user_id ]['total'] += (float) $voucher->remaining_amount;
				++$totals[ $user_id ]['count'];
			}
		}
	}

	if ( ! empty( $pending ) ) {
		// Spendable vouchers are always published - they are trashed the moment they
		// are depleted or cancelled - so the historical set is not needed here, and
		// this stays the small query the per-user loader relies on it being.
		$ids = get_posts( array(
			'post_type'              => 'shop_coupon',
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'orderby'                => 'ID',
			'order'                  => 'DESC',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'             => array(
				array(
					'key'     => '_sscp_user_id',
					'value'   => $pending,
					'compare' => 'IN',
				),
			),
		) );

		if ( ! empty( $ids ) ) {
			// One meta query for the page rather than one per coupon load below.
			update_meta_cache( 'post', $ids );

			foreach ( $ids as $id ) {
				$voucher = sscp_get_voucher( $id );

				if ( ! $voucher || 'active' !== $voucher->status || (float) $voucher->remaining_amount <= 0 ) {
					continue;
				}

				$owner = (int) $voucher->user_id;
				if ( ! isset( $totals[ $owner ] ) ) {
					continue;
				}

				$totals[ $owner ]['total'] += (float) $voucher->remaining_amount;
				++$totals[ $owner ]['count'];
			}
		}
	}

	foreach ( $totals as $user_id => $row ) {
		$totals[ $user_id ]['total'] = round( $row['total'], 4 );
	}

	return $totals;
}

/**
 * Map of a user's voucher codes to their remaining balance.
 *
 * Used to show the current balance next to an applied voucher coupon in the
 * cart/checkout totals.
 *
 * Converted to the active currency on the way out: the frontend script prints these
 * with the active currency's symbol and format and has no exchange rate of its own,
 * so a base-currency figure would be labelled with the wrong currency.
 *
 * @param int $user_id User ID. Defaults to the current user.
 * @return array Code (lowercase) => remaining balance, in the active currency.
 */
function sscp_get_user_voucher_balance_map( $user_id = 0 ) {
	$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
	$map     = array();

	if ( ! $user_id ) {
		return $map;
	}

	foreach ( sscp_get_redeemable_vouchers( $user_id ) as $voucher ) {
		$map[ strtolower( $voucher->code ) ] = round( (float) sscp_mc_convert( (float) $voucher->remaining_amount ), 4 );
	}

	return $map;
}

/* -------------------------------------------------------------------------
 * Update / delete
 * ---------------------------------------------------------------------- */

/**
 * Update a voucher's remaining amount, disabling it when depleted.
 *
 * @param int   $voucher_id Voucher (coupon) ID.
 * @param float $remaining  New remaining amount.
 * @return bool
 */
function sscp_update_voucher_remaining( $voucher_id, $remaining ) {
	if ( ! class_exists( 'WC_Coupon' ) ) {
		return false;
	}

	$coupon = new WC_Coupon( absint( $voucher_id ) );
	if ( ! $coupon->get_id() ) {
		return false;
	}

	$remaining = max( 0.0, round( (float) $remaining, 4 ) );
	$coupon->set_amount( $remaining );

	if ( $remaining <= 0 ) {
		$coupon->update_meta_data( '_sscp_status', 'used' );
		$coupon->save();
		// Move out of publish so it can no longer be applied.
		wp_trash_post( $coupon->get_id() );
	} else {
		$coupon->update_meta_data( '_sscp_status', 'active' );
		$coupon->save();
		$post = get_post( $coupon->get_id() );
		if ( $post && 'publish' !== $post->post_status ) {
			if ( 'trash' === $post->post_status ) {
				wp_untrash_post( $coupon->get_id() );
			}
			wp_update_post(
				array(
					'ID'          => $coupon->get_id(),
					'post_status' => 'publish',
				)
			);
		}
	}

	sscp_flush_user_voucher_cache( (int) $coupon->get_meta( '_sscp_user_id' ) );

	return true;
}

/**
 * Atomically adjust a voucher's remaining balance under a per-voucher lock.
 *
 * Reads the current balance from the database inside the lock, applies the
 * signed delta (clamped at zero) and writes it back, so two concurrent orders
 * spending or restoring the same voucher cannot lose an update or over-draw it.
 * Use this - not a read followed by sscp_update_voucher_remaining() - for any
 * balance change driven by request or order data.
 *
 * @param int   $voucher_id Voucher (coupon) ID.
 * @param float $delta      Signed amount (negative to spend, positive to restore).
 * @return array|false { changed: signed amount actually applied, remaining: new balance }, or false on failure.
 */
function sscp_adjust_voucher_remaining( $voucher_id, $delta ) {
	$voucher_id = absint( $voucher_id );
	if ( ! $voucher_id || ! class_exists( 'WC_Coupon' ) ) {
		return false;
	}

	$delta = round( (float) $delta, 4 );

	// A voucher balance is money: under genuine contention report failure (the
	// caller retries on a later hook) instead of racing the concurrent writer.
	$lock_key = 'voucher_' . $voucher_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return false;
	}
	$locked = ( 'locked' === $lock );

	// Read the current amount fresh so the change is based on the committed
	// value rather than a copy captured before the lock was held.
	clean_post_cache( $voucher_id );
	$coupon = new WC_Coupon( $voucher_id );
	if ( ! $coupon->get_id() ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return false;
	}

	// The stored, base-currency balance - never the grossed-down figure the discount
	// calculation works with, nor a switcher's converted one (see
	// sscp_get_voucher_stored_amount()). The delta is in base currency too, so a
	// customer browsing in another currency still spends the balance they hold.
	$current = sscp_get_voucher_stored_amount( $coupon );
	$new     = max( 0.0, round( $current + $delta, 4 ) );

	sscp_update_voucher_remaining( $voucher_id, $new );

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}

	return array(
		'changed'   => round( $new - $current, 4 ),
		'remaining' => $new,
	);
}

/**
 * How much of a voucher has already been spent.
 *
 * Used by the reversal paths: cancelling a voucher recovers only what is left on
 * it, so anything the customer already spent is a real loss that needs recording
 * rather than quietly writing off.
 *
 * @param int   $voucher_id Voucher (coupon) ID.
 * @param float $issued     Amount originally issued. Defaults to the voucher's own
 *                          initial amount; pass the awarded figure when the caller
 *                          knows it (a voucher can be topped up after issue).
 * @return float Amount spent (>= 0).
 */
function sscp_voucher_spent_amount( $voucher_id, $issued = 0 ) {
	$voucher = sscp_get_voucher( absint( $voucher_id ) );
	if ( ! $voucher ) {
		return 0.0;
	}

	$issued = (float) $issued > 0 ? (float) $issued : (float) $voucher->initial_amount;

	return max( 0.0, round( $issued - (float) $voucher->remaining_amount, 4 ) );
}

/**
 * Update a voucher's status.
 *
 * @param int    $voucher_id Voucher (coupon) ID.
 * @param string $status     active|used|expired|cancelled.
 * @return bool
 */
function sscp_update_voucher_status( $voucher_id, $status ) {
	if ( ! class_exists( 'WC_Coupon' ) ) {
		return false;
	}

	$allowed = array( 'active', 'used', 'expired', 'cancelled' );
	$status  = in_array( $status, $allowed, true ) ? $status : 'active';

	$coupon = new WC_Coupon( absint( $voucher_id ) );
	if ( ! $coupon->get_id() ) {
		return false;
	}

	$coupon->update_meta_data( '_sscp_status', $status );
	$coupon->save();

	$post = get_post( $coupon->get_id() );
	if ( 'active' === $status ) {
		if ( $post && 'trash' === $post->post_status ) {
			wp_untrash_post( $coupon->get_id() );
		}
		wp_update_post(
			array(
				'ID'          => $coupon->get_id(),
				'post_status' => 'publish',
			)
		);
	} elseif ( $post && 'trash' !== $post->post_status ) {
		// Cancelled / used / expired vouchers should not be redeemable.
		wp_trash_post( $coupon->get_id() );
	}

	sscp_flush_user_voucher_cache( (int) $coupon->get_meta( '_sscp_user_id' ) );

	return true;
}

/**
 * Delete a voucher.
 *
 * Only deletes posts that are genuine credit vouchers (a `shop_coupon` flagged
 * with the `_sscp_credit_voucher` meta). This prevents an arbitrary post ID from
 * a bulk/single delete request being force-deleted.
 *
 * @param int $voucher_id Voucher (coupon) ID.
 * @return bool
 */
function sscp_delete_voucher( $voucher_id ) {
	$voucher_id = absint( $voucher_id );
	if ( $voucher_id <= 0 ) {
		return false;
	}

	if ( 'shop_coupon' !== get_post_type( $voucher_id ) ) {
		return false;
	}

	if ( 'yes' !== get_post_meta( $voucher_id, '_sscp_credit_voucher', true ) ) {
		return false;
	}

	// Capture the owner before the post (and its meta) is gone.
	$owner  = (int) get_post_meta( $voucher_id, '_sscp_user_id', true );
	$result = wp_delete_post( $voucher_id, true );

	if ( $result ) {
		sscp_flush_user_voucher_cache( $owner );
	}

	return (bool) $result;
}

/**
 * Mark any active vouchers past their expiry date as expired.
 *
 * WooCommerce enforces coupon expiry at validation time, so this is a no-op kept
 * for backwards compatibility with the previous custom-table system.
 *
 * @param int $user_id Optional user scope.
 */
function sscp_expire_due_vouchers( $user_id = 0 ) {
	unset( $user_id );
}

/**
 * Assign an unclaimed voucher to a user.
 *
 * @param int $voucher_id Voucher (coupon) ID.
 * @param int $user_id    User ID.
 * @return bool
 */
function sscp_assign_voucher_to_user( $voucher_id, $user_id ) {
	if ( ! class_exists( 'WC_Coupon' ) ) {
		return false;
	}

	$coupon = new WC_Coupon( absint( $voucher_id ) );
	if ( ! $coupon->get_id() ) {
		return false;
	}

	$user = get_userdata( absint( $user_id ) );
	if ( ! $user ) {
		return false;
	}

	// Capture the prior owner so a reassignment invalidates both cached sets.
	$previous_owner = (int) $coupon->get_meta( '_sscp_user_id' );

	$coupon->update_meta_data( '_sscp_user_id', (int) $user->ID );
	if ( $user->user_email ) {
		$coupon->set_email_restrictions( array( strtolower( $user->user_email ) ) );
	}
	$coupon->save();

	sscp_flush_user_voucher_cache( $previous_owner );
	sscp_flush_user_voucher_cache( (int) $user->ID );

	return true;
}

/**
 * Keep a voucher's email restriction pointed at its owner's current address.
 *
 * A voucher is restricted to the customer it belongs to by writing their email
 * into the coupon's `customer_email` list at issue time. That address is a
 * snapshot: if the customer later changes their account email, WooCommerce's
 * `validate_coupon_allowed_emails()` compares the new address against the old
 * restriction, and every voucher they own stops working - with a generic coupon
 * error and no way for them to tell why.
 *
 * The owner, not the address, is the real restriction, so it is resolved live
 * here instead. `_sscp_user_id` remains the single source of truth (it is what
 * sscp_assign_voucher_to_user() moves when a voucher changes hands), and the
 * stored meta is left alone so nothing has to be rewritten in bulk on an email
 * change. Unassigned vouchers - claimable gift codes - are untouched.
 *
 * @param array     $restrictions Email restrictions stored on the coupon.
 * @param WC_Coupon $coupon       Coupon.
 * @return array
 */
function sscp_voucher_email_restrictions( $restrictions, $coupon ) {
	static $emails = array();

	if ( ! is_object( $coupon ) || ! method_exists( $coupon, 'get_meta' ) ) {
		return $restrictions;
	}

	if ( 'yes' !== $coupon->get_meta( '_sscp_credit_voucher' ) ) {
		return $restrictions;
	}

	$user_id = (int) $coupon->get_meta( '_sscp_user_id' );
	if ( ! $user_id ) {
		return $restrictions;
	}

	if ( ! array_key_exists( $user_id, $emails ) ) {
		$user               = get_userdata( $user_id );
		$emails[ $user_id ] = ( $user && $user->user_email ) ? strtolower( $user->user_email ) : '';
	}

	if ( '' === $emails[ $user_id ] ) {
		return $restrictions;
	}

	return array( $emails[ $user_id ] );
}
add_filter( 'woocommerce_coupon_get_email_restrictions', 'sscp_voucher_email_restrictions', 10, 2 );

/**
 * Stop a credit voucher being spent on a cart that is buying store credit.
 *
 * The account-balance side of this is handled by holding those lines back from the
 * redeemable ceiling (see sscp_get_cart_credit_purchase_total()), but a voucher is
 * an ordinary WooCommerce coupon, so it would otherwise sail straight past that and
 * reopen the same hole: settle a discounted top-up with a voucher and the customer
 * receives back more credit than the voucher was worth.
 *
 * Hooked into WooCommerce's own validation rather than only the plugin's apply
 * button, so it covers the native coupon field on the block cart and checkout too -
 * and so an already-applied voucher is dropped if a credit purchase is added to the
 * cart afterwards.
 *
 * @param bool             $valid     Whether the coupon is valid so far.
 * @param WC_Coupon        $coupon    Coupon.
 * @param WC_Discounts|null $discounts Discounts object being validated against.
 * @return bool
 */
function sscp_voucher_valid_for_credit_purchase( $valid, $coupon, $discounts = null ) {
	if ( ! $valid || ! is_object( $coupon ) || ! method_exists( $coupon, 'get_meta' ) ) {
		return $valid;
	}

	if ( 'yes' !== $coupon->get_meta( '_sscp_credit_voucher' ) ) {
		return $valid;
	}

	// Judge the cart being discounted, not whatever happens to be in the current
	// session. WC_Discounts also validates against an order - a merchant adding a
	// coupon from the order editor - and there the shopper's own cart is irrelevant.
	$cart = ( $discounts && method_exists( $discounts, 'get_object' ) ) ? $discounts->get_object() : null;
	if ( ! $cart instanceof WC_Cart ) {
		return $valid;
	}

	return sscp_cart_has_credit_purchase( $cart ) ? false : $valid;
}
add_filter( 'woocommerce_coupon_is_valid', 'sscp_voucher_valid_for_credit_purchase', 10, 3 );

/**
 * Explain why a credit voucher was rejected on a credit-purchase cart.
 *
 * WooCommerce's generic "Coupon is not valid" tells the customer nothing, and this
 * is a rule they have no way of guessing.
 *
 * @param string    $err      Error message.
 * @param int       $err_code Error code.
 * @param WC_Coupon $coupon   Coupon.
 * @return string
 */
function sscp_voucher_credit_purchase_error( $err, $err_code, $coupon ) {
	if ( 100 !== (int) $err_code || ! is_object( $coupon ) || ! method_exists( $coupon, 'get_meta' ) ) {
		return $err;
	}

	if ( 'yes' !== $coupon->get_meta( '_sscp_credit_voucher' ) ) {
		return $err;
	}

	if ( function_exists( 'WC' ) && WC()->cart
		&& sscp_cart_has_credit_purchase( WC()->cart ) ) {
		return sscp_credit_purchase_message();
	}

	return $err;
}
add_filter( 'woocommerce_coupon_error', 'sscp_voucher_credit_purchase_error', 10, 3 );

/* -------------------------------------------------------------------------
 * Making a voucher worth its face value
 * -------------------------------------------------------------------------
 * A voucher is money, but WooCommerce applies a fixed_cart coupon to the cart's
 * tax-EXCLUSIVE base and then recalculates tax on what is left - so a 10.00
 * voucher takes 10.00 off the net and the tax falls by another 2.00 on a 20% cart.
 * The customer saves 12.00 for a 10.00 voucher, on tax-inclusive and tax-exclusive
 * stores alike (for inclusive pricing WooCommerce has already stripped tax out of
 * the item subtotals by the time discounts run, so the base is the same).
 *
 * That is how every ordinary coupon behaves, but it is wrong for store credit: it
 * makes a voucher worth more than the identical amount of account credit, which the
 * plugin presents as the same thing and lets customers convert between - so the gap
 * is not just inconsistent, it is arbitrage.
 *
 * The fix mirrors the redemption fee (see sscp_get_credit_fee_tax_ratio()): the
 * coupon amount is divided by 1 + the cart's blended tax rate while WooCommerce is
 * calculating discounts, so the tax it adds back lands the reduction exactly on the
 * voucher's face value.
 * ---------------------------------------------------------------------- */

/**
 * Track whether WooCommerce is currently calculating cart totals.
 *
 * The coupon amount is only rewritten inside that window, so every other read -
 * the balance shown on the account page, the figure sscp_adjust_voucher_remaining()
 * works from, the admin voucher list - still sees the voucher's real value. Kept as
 * a depth counter because a plugin recalculating totals from inside a totals hook
 * would otherwise close the window early.
 *
 * @param int|null $delta +1 to open, -1 to close, null to read.
 * @return bool Whether a calculation is in progress.
 */
function sscp_voucher_discount_scope( $delta = null ) {
	static $depth = 0;

	if ( null !== $delta ) {
		$depth = max( 0, $depth + (int) $delta );
	}

	return $depth > 0;
}

/**
 * Open the discount-calculation window.
 */
function sscp_voucher_discount_scope_open() {
	sscp_voucher_discount_scope( 1 );
}
add_action( 'woocommerce_before_calculate_totals', 'sscp_voucher_discount_scope_open', -9999 );

/**
 * Close the discount-calculation window.
 */
function sscp_voucher_discount_scope_close() {
	sscp_voucher_discount_scope( -1 );
}
add_action( 'woocommerce_after_calculate_totals', 'sscp_voucher_discount_scope_close', 9999 );

/**
 * Whether a coupon is currently being read from the data store.
 *
 * Reading a coupon is not the same as spending it, and the difference matters
 * because currency switchers do their conversion during the read: WOOCS, for one,
 * hooks `woocommerce_coupon_loaded`, calls get_amount() - firing the gross-down
 * filter below - and writes the result back onto the coupon object. The adjusted
 * figure is then the coupon's amount, so when WC_Discounts finally asks for it to
 * calculate the discount the filter runs against an already-adjusted value and
 * takes the tax off a second time.
 *
 * Holding the gross-down back until the coupon is actually being discounted lets
 * the switcher convert the true face value, and leaves exactly one place where the
 * tax is taken out.
 *
 * @param int|null $delta +1/-1 to move the depth, null to read it.
 * @return bool
 */
function sscp_voucher_coupon_reading( $delta = null ) {
	static $depth = 0;

	if ( null !== $delta ) {
		$depth = max( 0, $depth + (int) $delta );
	}

	return $depth > 0;
}

/**
 * Open the coupon-read window.
 */
function sscp_voucher_coupon_read_open() {
	sscp_voucher_coupon_reading( 1 );
}
add_action( 'woocommerce_coupon_loaded', 'sscp_voucher_coupon_read_open', -PHP_INT_MAX );

/**
 * Close the coupon-read window.
 *
 * The extremes matter: the window has to stay open across every other callback on
 * this action, and switchers hook it late (WOOCS uses 9999). Closing on a merely
 * large priority would tie with them and, being registered first, run before the
 * conversion it is meant to cover.
 */
function sscp_voucher_coupon_read_close() {
	sscp_voucher_coupon_reading( -1 );
}
add_action( 'woocommerce_coupon_loaded', 'sscp_voucher_coupon_read_close', PHP_INT_MAX );

/**
 * The blended tax rate a voucher coupon's discount will be grossed up by.
 *
 * Derived from the cart's item subtotals rather than its contents totals: coupons
 * are applied inside WC_Cart_Totals::calculate_item_totals(), where the subtotals
 * have been calculated but the contents totals have not been written back yet, so
 * they are the only figures current at that point. Shipping is excluded because a
 * coupon does not discount it.
 *
 * @param WC_Cart|null $cart Cart. Defaults to the current cart.
 * @return float Ratio >= 0.
 */
function sscp_get_voucher_coupon_tax_ratio( $cart = null ) {
	if ( ! $cart && function_exists( 'WC' ) ) {
		$cart = WC()->cart;
	}

	if ( ! $cart || ! function_exists( 'wc_tax_enabled' ) || ! wc_tax_enabled() ) {
		return 0.0;
	}

	$subtotal = (float) $cart->get_subtotal();
	$tax      = (float) $cart->get_subtotal_tax();

	if ( $subtotal <= 0 || $tax <= 0 ) {
		return 0.0;
	}

	/**
	 * Filter the blended tax ratio a voucher coupon is grossed down by.
	 *
	 * @param float   $ratio Ratio of subtotal tax to tax-exclusive subtotal.
	 * @param WC_Cart $cart  Cart.
	 */
	$ratio = (float) apply_filters( 'sscp_voucher_coupon_tax_ratio', $tax / $subtotal, $cart );

	return $ratio > 0 ? $ratio : 0.0;
}

/**
 * Gross a credit voucher's coupon amount down while discounts are being calculated.
 *
 * Deliberately unrounded: WooCommerce converts the amount to its internal
 * minor-unit precision itself, and rounding twice would shave a penny off the
 * reduction.
 *
 * @param string|float $amount Coupon amount.
 * @param WC_Coupon    $coupon Coupon.
 * @return string|float
 */
function sscp_voucher_coupon_amount( $amount, $coupon ) {
	if ( ! sscp_voucher_discount_scope() ) {
		return $amount;
	}

	// Not while the coupon is merely being loaded - a currency switcher reads the
	// amount there and writes its converted value back, which would carry the
	// gross-down into the stored amount and apply it again on the discount pass.
	if ( sscp_voucher_coupon_reading() ) {
		return $amount;
	}

	if ( ! is_object( $coupon ) || ! method_exists( $coupon, 'get_meta' ) ) {
		return $amount;
	}

	if ( 'yes' !== $coupon->get_meta( '_sscp_credit_voucher' ) ) {
		return $amount;
	}

	$value = (float) $amount;
	if ( $value <= 0 ) {
		return $amount;
	}

	// With prices entered including tax there is nothing to gross down: WooCommerce
	// already reads a fixed_cart coupon's amount as a gross figure and splits the tax
	// out of it itself, so the face value passes straight through and the payable
	// total falls by exactly that. Dividing here as well would take the tax out twice
	// and leave the customer short by that fraction of every voucher they spend.
	if ( function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax() ) {
		return $amount;
	}

	$ratio = sscp_get_voucher_coupon_tax_ratio();
	if ( $ratio <= 0 ) {
		return $amount;
	}

	return $value / ( 1 + $ratio );
}
add_filter( 'woocommerce_coupon_get_amount', 'sscp_voucher_coupon_amount', 10, 2 );

/**
 * Work out the face value a coupon consumed from the discount pair WooCommerce
 * recorded for it - that is, how much the payable total actually fell by.
 *
 * WooCommerce records the pair as the net taken off plus the tax that came off
 * with it, whichever way prices are entered, so the two always add up to the fall
 * in the payable total - which is the voucher's face value, because the coupon is
 * sized so that it lands on exactly that (see sscp_voucher_coupon_amount()).
 *
 * Deriving it from the recorded pair rather than from current settings keeps it
 * correct for an order read back after the store's tax configuration has changed.
 *
 * @param float $discount     Recorded discount (excluding tax).
 * @param float $discount_tax Recorded discount tax.
 * @return float
 */
function sscp_coupon_face_from_discount( $discount, $discount_tax ) {
	return max( 0.0, (float) $discount + (float) $discount_tax );
}

/**
 * The face value a voucher coupon is currently taking off the cart.
 *
 * Used for the "X applied" figure in the redemption tool, so the customer is told
 * what their voucher is really worth against this cart rather than the grossed-down
 * coupon amount WooCommerce is working with internally.
 *
 * @param WC_Cart $cart Cart.
 * @param string  $code Coupon code.
 * @return float
 */
function sscp_get_cart_coupon_face_used( $cart, $code ) {
	if ( ! $cart || ! method_exists( $cart, 'get_coupon_discount_amount' ) ) {
		return 0.0;
	}

	return round(
		sscp_coupon_face_from_discount(
			(float) $cart->get_coupon_discount_amount( $code, true ),
			(float) $cart->get_coupon_discount_tax_amount( $code )
		),
		4
	);
}

/**
 * Record on the order exactly how much of a voucher's face value it consumed.
 *
 * The figure is recoverable from the discount pair the order stores (see
 * sscp_coupon_face_from_discount()), but only by dividing one rounded number by
 * another - which on a tax-inclusive store can drift a penny or two and quietly
 * over-drain the voucher. The cart still holds these totals at full precision at
 * this point (wc_remove_number_precision() divides without rounding), so taking the
 * figure here and carrying it on the order is exact. It also fixes the value
 * against the tax settings in force when the order was placed.
 *
 * Fires for the block checkout too: the Store API's OrderController delegates to
 * WC_Checkout::create_order_coupon_lines().
 *
 * @param WC_Order_Item_Coupon $item   Coupon line item.
 * @param string               $code   Coupon code.
 * @param WC_Coupon            $coupon Coupon.
 * @param WC_Order             $order  Order.
 */
function sscp_stamp_voucher_coupon_face( $item, $code, $coupon, $order ) {
	if ( ! is_object( $coupon ) || ! method_exists( $coupon, 'get_meta' ) ) {
		return;
	}

	if ( 'yes' !== $coupon->get_meta( '_sscp_credit_voucher' ) ) {
		return;
	}

	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		return;
	}

	$face = sscp_get_cart_coupon_face_used( WC()->cart, $code );

	if ( $face > 0 ) {
		$item->add_meta_data( '_sscp_face_used', $face, true );
	}
}
add_action( 'woocommerce_checkout_create_order_coupon_item', 'sscp_stamp_voucher_coupon_face', 10, 4 );

/* -------------------------------------------------------------------------
 * Order integration: carry remaining balance across orders
 * ---------------------------------------------------------------------- */

/**
 * How much of a voucher's face value an order consumed - that is, how much the
 * order's payable total actually fell by because of it.
 *
 * That is the only figure worth draining: it is what the customer got, and with the
 * coupon sized against the cart's tax (see sscp_voucher_coupon_amount()) it lands
 * exactly on the face value the voucher was worth. Because
 * sscp_coupon_face_from_discount() reads the fall in the total straight off the
 * recorded pair rather than recomputing it from current settings, this stays
 * correct for an order whose voucher took off more or less than its face value -
 * such an order is drained for what it actually took.
 *
 * @param WC_Order $order Order.
 * @param string   $code  Coupon code.
 * @return float Face value consumed, in the order's currency.
 */
function sscp_get_order_coupon_discount( $order, $code ) {
	$code  = strtolower( $code );
	$total = 0.0;

	foreach ( $order->get_items( 'coupon' ) as $item ) {
		if ( strtolower( $item->get_code() ) !== $code ) {
			continue;
		}

		// Prefer the exact figure captured at checkout; fall back to reconstructing it
		// for orders placed before that was recorded.
		$stamped = (float) $item->get_meta( '_sscp_face_used' );

		$total += $stamped > 0
			? $stamped
			: sscp_coupon_face_from_discount( $item->get_discount(), $item->get_discount_tax() );
	}

	return round( $total, 4 );
}

/**
 * The order statuses at which a credit voucher on an order is committed and
 * should be drawn down.
 *
 * An order that reaches any of these has been placed for real, which mirrors the
 * cancelled/refunded statuses the restore below listens on.
 *
 * @return string[]
 */
function sscp_voucher_reduce_order_statuses() {
	/**
	 * Filter the order statuses that draw down a credit voucher.
	 *
	 * @param string[] $statuses Status slugs (without the `wc-` prefix).
	 */
	return (array) apply_filters(
		'sscp_voucher_reduce_order_statuses',
		array( 'on-hold', 'processing', 'completed' )
	);
}

/**
 * The credit voucher coupon codes on an order that still have value to draw down.
 *
 * Cheap enough to run on every order save: the overwhelmingly common case is an
 * order carrying no coupons at all, which exits on the empty list. Orders with
 * coupons pay at most one memoised, object-cached lookup per code (see
 * sscp_get_coupon_id_by_code_cached()); the prefix test alone cannot be trusted
 * to identify vouchers because the merchant can change the prefix after
 * vouchers have been issued.
 *
 * @param WC_Order $order Order.
 * @return string[] Coupon codes.
 */
function sscp_get_unreduced_voucher_codes( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return array();
	}

	$all_codes = $order->get_coupon_codes();
	if ( empty( $all_codes ) ) {
		return array();
	}

	$codes = array();

	foreach ( $all_codes as $code ) {
		if ( sscp_is_credit_coupon_code( $code ) ) {
			$codes[] = $code;
			continue;
		}

		// The prefix test only covers the *current* prefix (plus the legacy
		// "credit-"). A voucher issued before the merchant changed the prefix
		// still redeems like any coupon, so missing it here would leave it
		// undrained - reusable at full value on every future order. The meta
		// flag is the authority; one memoised lookup per non-matching coupon on
		// an order save is the price of not being fooled by a settings change.
		$coupon_id = sscp_get_coupon_id_by_code_cached( $code );
		if ( $coupon_id && 'yes' === get_post_meta( $coupon_id, '_sscp_credit_voucher', true ) ) {
			$codes[] = $code;
		}
	}

	// Codes whose coupon has been hard-deleted can never be drawn down; the
	// reduce loop records them the first time it fails to load one, so this
	// order stops being rescanned as forever-unsettled.
	$unresolved = $order->get_meta( '_sscp_voucher_codes_unresolved' );
	if ( is_array( $unresolved ) && ! empty( $unresolved ) ) {
		$codes = array_values( array_diff( $codes, $unresolved ) );
	}

	if ( empty( $codes ) ) {
		return array();
	}

	// Once the order has been reduced, usage is recorded per voucher ID. Only
	// codes whose voucher is not yet on record still need loading and pricing -
	// comparing counts alone would skip a voucher swapped onto an already
	// reduced order (coupon A removed, voucher B added: one recorded, one
	// present, and B would keep both the discount and its full balance).
	$recorded = $order->get_meta( '_sscp_voucher_coupons_used' );
	$recorded = is_array( $recorded ) ? $recorded : array();

	if ( $order->get_meta( '_sscp_voucher_coupons_reduced' ) && ! empty( $recorded ) ) {
		$unrecorded = array();

		foreach ( $codes as $code ) {
			$coupon_id = sscp_get_coupon_id_by_code_cached( $code );
			if ( ! $coupon_id || ! isset( $recorded[ $coupon_id ] ) ) {
				$unrecorded[] = $code;
			}
		}

		return $unrecorded;
	}

	return $codes;
}

/**
 * Reduce voucher coupon balances by the amount used on a placed order.
 *
 * Draws down each voucher by whatever the order has consumed that is not already
 * on record, rather than treating the order as a single all-or-nothing event. That
 * makes the function safe to run repeatedly - it is now reached from several
 * hooks - and means a voucher added to an order after it was first reduced is
 * still drawn down, instead of being silently left at full value.
 *
 * @param int $order_id Order ID.
 */
function sscp_reduce_voucher_coupons_for_order( $order_id ) {
	// The block (Store API) checkout hook passes the order object, the classic
	// checkout hook passes the ID - normalise to an ID so the audit log records
	// a real order number rather than a stringified object.
	$order_id = $order_id instanceof WC_Order ? $order_id->get_id() : absint( $order_id );

	$order = wc_get_order( $order_id );
	if ( ! $order || ! sscp_get_unreduced_voucher_codes( $order ) ) {
		return;
	}

	// Serialise per order so a duplicated hook cannot reduce the same order twice.
	// Contention means the duplicate is mid-reduction - skip rather than race it;
	// the delta-based drawdown means a later hook settles anything outstanding.
	$lock_key = 'order_voucher_reduce_' . $order_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	// Re-read and re-check the guard inside the lock, through a cold cache, so a
	// concurrent run that has just recorded this order's usage is seen.
	sscp_refresh_order_cache( $order_id );
	$order = wc_get_order( $order_id );
	$codes = $order ? sscp_get_unreduced_voucher_codes( $order ) : array();

	if ( ! $codes ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	// Usage already recorded against this order. Each voucher is drawn down by the
	// difference, so re-running can never double-charge one.
	$usage = $order->get_meta( '_sscp_voucher_coupons_used' );
	$usage = is_array( $usage ) ? $usage : array();

	$voucher_shortfall = 0.0;
	$changed           = false;

	foreach ( $codes as $code ) {
		// sscp_get_voucher() only returns coupons flagged as our vouchers, so an
		// ordinary "credit-*" store coupon is never drained here.
		$voucher = sscp_get_voucher( $code );
		if ( ! $voucher ) {
			// The coupon behind this code is gone (hard-deleted). Record it so
			// the drawdown scan stops treating this order as forever-unsettled
			// and re-entering the full reduce path on every save.
			$unresolved = $order->get_meta( '_sscp_voucher_codes_unresolved' );
			$unresolved = is_array( $unresolved ) ? $unresolved : array();

			if ( ! in_array( $code, $unresolved, true ) ) {
				$unresolved[] = $code;
				$order->update_meta_data( '_sscp_voucher_codes_unresolved', $unresolved );
				$changed = true;
			}
			continue;
		}

		$used = sscp_get_order_coupon_discount( $order, $code );
		if ( $used <= 0 ) {
			continue;
		}

		// The discount is recorded in the order's currency; voucher balances are
		// stored in the shop's base currency. Convert before subtracting so a
		// voucher is depleted by the base-currency value it actually covered
		// (matching how earned/refunded credit is converted to base elsewhere).
		$used = round( sscp_mc_convert_to_base( $used, $order->get_currency() ), 4 );
		if ( $used <= 0 ) {
			continue;
		}

		// Only the part this order has consumed but not yet been charged for.
		$recorded    = isset( $usage[ $voucher->id ] ) ? round( (float) $usage[ $voucher->id ], 4 ) : 0.0;
		$outstanding = round( $used - $recorded, 4 );

		if ( $outstanding <= 0.0001 ) {
			continue;
		}

		// Atomically subtract the amount this order actually used, and log the
		// real change so concurrent orders on the same voucher can't over-draw
		// it or write a spend larger than the voucher's balance.
		$result = sscp_adjust_voucher_remaining( $voucher->id, -$outstanding );

		if ( false === $result ) {
			// Not processable right now (lock contention or a vanished coupon).
			// Leave the code unrecorded so the next status hook retries it -
			// flagging it as a shortfall here would false-alarm the merchant
			// over a drawdown that has simply not happened yet.
			continue;
		}

		$actual_used   = abs( $result['changed'] );
		$new_remaining = $result['remaining'];

		// The order was discounted by more than the voucher's balance could cover
		// (e.g. the same voucher applied to two simultaneous orders, where each
		// checkout validated the coupon before either reduction ran). Accumulate the
		// unbacked portion so the merchant can reconcile it below.
		$shortfall = round( $outstanding - $actual_used, 4 );
		if ( $shortfall > 0.0001 ) {
			$voucher_shortfall += $shortfall;
		}

		if ( $actual_used <= 0 ) {
			continue;
		}

		$usage[ $voucher->id ] = round( $recorded + $actual_used, 4 );
		$changed               = true;

		if ( $order->get_user_id() ) {
			sscp_add_log(
				$order->get_user_id(),
				-$actual_used,
				$new_remaining,
				'voucher_spend',
				sprintf(
					/* translators: 1: voucher code, 2: order number */
					__( 'Voucher %1$s used on order #%2$s', 'relywp-store-credit-wallet' ),
					$code,
					$order->get_order_number()
				),
				array(
					'order_id'   => $order_id,
					'voucher_id' => $voucher->id,
				)
			);
		}
	}

	if ( $changed ) {
		$order->update_meta_data( '_sscp_voucher_coupons_used', $usage );

		// Drawn down again after an earlier restore, so a later cancel or refund
		// must be able to restore it again.
		$order->delete_meta_data( '_sscp_voucher_coupons_restored' );
	}

	// Surface any unbacked voucher discount for manual review rather than silently
	// absorbing it. Accumulated, since this can now run more than once per order.
	if ( $voucher_shortfall > 0.0001 ) {
		$prior = (float) $order->get_meta( '_sscp_voucher_coupons_shortfall' );

		$order->update_meta_data( '_sscp_voucher_coupons_shortfall', round( $prior + $voucher_shortfall, 4 ) );
		$order->add_order_note( sprintf(
			/* translators: %s: formatted store credit amount */
			__( 'Credit voucher shortfall of %s: the order was discounted by more than the voucher balance could cover (possible concurrent redemption). Please review.', 'relywp-store-credit-wallet' ),
			wp_strip_all_tags( sscp_format_credit( round( $voucher_shortfall, 4 ) ) )
		) );

		$changed = true;
	}

	// Recorded even when nothing was drawn down (an order carrying only a plain
	// "credit-*" store coupon), so the cheap guard above settles it next time.
	if ( ! $order->get_meta( '_sscp_voucher_coupons_reduced' ) ) {
		$order->update_meta_data( '_sscp_voucher_coupons_reduced', 1 );
		$changed = true;
	}

	if ( $changed ) {
		$order->save();
	}

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}

	// A voucher drawn down by an order that is still awaiting payment is only
	// reserved; make sure it is handed back if that payment never arrives.
	if ( $changed ) {
		sscp_schedule_order_credit_hold_release( $order_id, $order );
	}
}
add_action( 'woocommerce_checkout_order_processed', 'sscp_reduce_voucher_coupons_for_order', 25, 1 );
add_action( 'woocommerce_store_api_checkout_order_processed', 'sscp_reduce_voucher_coupons_for_order', 25, 1 );

/**
 * Reduce voucher balances for an order that never passed through the checkout.
 *
 * Orders created in wp-admin, over the REST API or by another plugin carry their
 * coupon lines just like a checkout order does, but fire none of the checkout
 * hooks above - so without this a credit voucher applied to one is never drawn
 * down and stays spendable at full value. The reduction is tied to the statuses
 * that mean the order is committed, so a draft or still-pending order does not
 * consume the voucher early.
 *
 * @param int $order_id Order ID.
 */
function sscp_reduce_voucher_coupons_for_committed_order( $order_id ) {
	$order_id = $order_id instanceof WC_Order ? $order_id->get_id() : absint( $order_id );
	$order    = $order_id ? wc_get_order( $order_id ) : false;

	if ( ! $order || ! $order->has_status( sscp_voucher_reduce_order_statuses() ) ) {
		return;
	}

	sscp_reduce_voucher_coupons_for_order( $order_id );
}

/**
 * Hook the non-checkout voucher reduction into the committed order statuses.
 *
 * Registered on `init` rather than at load time so the status list filter is
 * resolved once every plugin has had a chance to add to it - otherwise the hooks
 * and the has_status() check inside the handler could disagree.
 */
function sscp_register_voucher_reduce_order_hooks() {
	foreach ( sscp_voucher_reduce_order_statuses() as $status ) {
		add_action( 'woocommerce_order_status_' . $status, 'sscp_reduce_voucher_coupons_for_committed_order', 25, 1 );
	}

	// Also catch a voucher added to an existing order from the order editor, which
	// changes no status. Priority 60 so WooCommerce has saved the line items (10)
	// and the order data (40) first. Fires on both the legacy and HPOS screens.
	add_action( 'woocommerce_process_shop_order_meta', 'sscp_reduce_voucher_coupons_for_committed_order', 60, 1 );
}
add_action( 'init', 'sscp_register_voucher_reduce_order_hooks' );

/**
 * Restore voucher coupon balances when an order is cancelled, failed or refunded.
 *
 * @param int $order_id Order ID.
 */
function sscp_restore_voucher_coupons_for_order( $order_id ) {
	$order_id = $order_id instanceof WC_Order ? $order_id->get_id() : absint( $order_id );

	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}

	if ( ! $order->get_meta( '_sscp_voucher_coupons_reduced' ) || $order->get_meta( '_sscp_voucher_coupons_restored' ) ) {
		return;
	}

	// Serialise per order and re-check the guard so a duplicated status hook
	// cannot restore the same voucher balance twice. Contention means the
	// duplicate is mid-restore - skip, don't race it.
	$lock_key = 'order_voucher_restore_' . $order_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	// Cold-cache re-read so a just-finished duplicate's restored marker is seen.
	sscp_refresh_order_cache( $order_id );

	$order = wc_get_order( $order_id );
	if ( ! $order || ! $order->get_meta( '_sscp_voucher_coupons_reduced' ) || $order->get_meta( '_sscp_voucher_coupons_restored' ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$usage = $order->get_meta( '_sscp_voucher_coupons_used' );

	// sscp_adjust_voucher_remaining() can refuse (lock contention on that
	// voucher, or the coupon has vanished). Track what was actually handed back
	// per voucher, and only mark the order fully restored when everything was -
	// setting the flag over a refused adjustment would silently leave the
	// customer's voucher permanently short with no retry path.
	$restored_map = $order->get_meta( '_sscp_voucher_coupons_restored_map' );
	$restored_map = is_array( $restored_map ) ? $restored_map : array();
	$all_restored = true;

	if ( is_array( $usage ) ) {
		foreach ( $usage as $voucher_id => $amount ) {
			$voucher_id = absint( $voucher_id );

			if ( isset( $restored_map[ $voucher_id ] ) ) {
				continue;
			}

			if ( ! sscp_get_voucher( $voucher_id ) ) {
				// Voucher deleted since the drawdown; nothing left to restore to.
				$restored_map[ $voucher_id ] = 0.0;
				continue;
			}

			$result = sscp_adjust_voucher_remaining( $voucher_id, (float) $amount );

			if ( false === $result ) {
				$all_restored = false;
				continue;
			}

			$restored_map[ $voucher_id ] = (float) $amount;
		}
	}

	$order->update_meta_data( '_sscp_voucher_coupons_restored_map', $restored_map );

	if ( $all_restored ) {
		$order->update_meta_data( '_sscp_voucher_coupons_restored', 1 );

		// The order no longer holds any voucher value, so clear its drawdown record.
		// If it is later reactivated (a cancelled order set back to processing, or a
		// trashed unpaid order restored and paid) its vouchers are drawn down again
		// by sscp_reduce_voucher_coupons_for_committed_order() - otherwise the order
		// would keep the discount while the voucher kept its balance.
		$order->delete_meta_data( '_sscp_voucher_coupons_used' );
		$order->delete_meta_data( '_sscp_voucher_coupons_reduced' );
		$order->delete_meta_data( '_sscp_voucher_coupons_restored_map' );
		$order->delete_meta_data( '_sscp_voucher_restore_retry_noted' );
	} elseif ( ! $order->get_meta( '_sscp_voucher_restore_retry_noted' ) ) {
		$order->update_meta_data( '_sscp_voucher_restore_retry_noted', 1 );
		$order->add_order_note( __( 'Some voucher balances could not be restored yet (the voucher was busy). The restore will be retried on the next order status change; if the order stays in this status, please review the voucher balances manually.', 'relywp-store-credit-wallet' ) );
	}

	$order->save();

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
// Restore only on terminal outcomes. A "failed" order keeps its voucher
// reduction because the customer can still pay it from the order-pay page;
// restoring on failure would let them get the discount and keep the balance.
add_action( 'woocommerce_order_status_cancelled', 'sscp_restore_voucher_coupons_for_order', 20, 1 );
add_action( 'woocommerce_order_status_refunded', 'sscp_restore_voucher_coupons_for_order', 20, 1 );

/**
 * Return the voucher value held by an unpaid order that is trashed or deleted.
 *
 * The scheduled hold release (sscp_release_order_credit_hold()) can only act on an
 * order that still exists and is still pending, so without this a voucher drawn
 * down by an abandoned order that the merchant tidies away would never be handed
 * back. Paid orders keep their drawdown - they spent the voucher.
 *
 * @param int $order_id Order ID.
 */
function sscp_restore_voucher_coupons_on_removal( $order_id ) {
	$order = wc_get_order( absint( $order_id ) );

	if ( ! $order || 'shop_order' !== $order->get_type() || ! $order->get_meta( '_sscp_voucher_coupons_reduced' ) ) {
		return;
	}

	if ( ! $order->has_status( array( 'pending', 'failed', 'checkout-draft' ) ) ) {
		return;
	}

	sscp_restore_voucher_coupons_for_order( $order->get_id() );
}
add_action( 'woocommerce_before_trash_order', 'sscp_restore_voucher_coupons_on_removal', 10, 1 );
add_action( 'woocommerce_before_delete_order', 'sscp_restore_voucher_coupons_on_removal', 10, 1 );

/**
 * Legacy (posts table) order storage equivalent of sscp_restore_voucher_coupons_on_removal().
 *
 * @param int $post_id Post ID being trashed or deleted.
 */
function sscp_restore_voucher_coupons_on_post_removal( $post_id ) {
	if ( 'shop_order' === get_post_type( $post_id ) ) {
		sscp_restore_voucher_coupons_on_removal( $post_id );
	}
}
add_action( 'wp_trash_post', 'sscp_restore_voucher_coupons_on_post_removal', 10, 1 );
add_action( 'before_delete_post', 'sscp_restore_voucher_coupons_on_post_removal', 10, 1 );

/* -------------------------------------------------------------------------
 * Hide voucher coupons from the WooCommerce coupons list
 * ---------------------------------------------------------------------- */

/**
 * Prepared subquery selecting the IDs of every coupon this plugin hides from the
 * admin WooCommerce coupons list: credit vouchers and the voucher template.
 *
 * Coupons are identified by their meta flags - the same authoritative markers
 * the rest of the plugin uses (see sscp_get_voucher()) - rather than the code
 * prefix. Matching on the prefix instead would both hide ordinary store coupons
 * that merely start with "credit-" and, when the prefix is customised, fail to
 * hide the real vouchers.
 *
 * @return string A self-contained SELECT of post IDs (no bound placeholders left).
 */
function sscp_hidden_coupon_ids_subquery() {
	global $wpdb;

	return $wpdb->prepare(
		"SELECT post_id FROM {$wpdb->postmeta} WHERE ( meta_key = %s AND meta_value = %s ) OR ( meta_key = %s AND meta_value = %s )",
		'_sscp_credit_voucher',
		'yes',
		'_sscp_voucher_template',
		'yes'
	);
}

/**
 * Exclude credit voucher coupons (and the voucher template) from the admin
 * WooCommerce coupons list.
 *
 * @param string   $where SQL where clause.
 * @param WP_Query $query Query.
 * @return string
 */
function sscp_hide_voucher_coupons_from_list( $where, $query ) {
	global $wpdb, $pagenow;

	if ( ! is_admin() || 'edit.php' !== $pagenow ) {
		return $where;
	}

	if ( 'shop_coupon' !== $query->get( 'post_type' ) ) {
		return $where;
	}

	// The subquery is built entirely from constant meta keys/values (no user
	// input), so concatenating the already-prepared fragment here is safe.
	$where .= " AND {$wpdb->posts}.ID NOT IN ( " . sscp_hidden_coupon_ids_subquery() . " )";

	return $where;
}
add_filter( 'posts_where', 'sscp_hide_voucher_coupons_from_list', 10, 2 );

/**
 * Count the hidden coupons (credit vouchers + template) grouped by post status.
 *
 * The status-filter links above the coupons list ("All", "Published", "Trash" …)
 * are derived by WordPress from wp_count_posts(), which does not pass through the
 * posts_where filter, so without this their counts would still include the
 * vouchers hidden from the table itself.
 *
 * @return array Map of post_status => count.
 */
function sscp_get_hidden_coupon_status_counts() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin coupons-list count adjustment.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT p.post_status AS status, COUNT( DISTINCT p.ID ) AS num
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
			 WHERE p.post_type = 'shop_coupon'
			   AND ( ( pm.meta_key = %s AND pm.meta_value = %s ) OR ( pm.meta_key = %s AND pm.meta_value = %s ) )
			 GROUP BY p.post_status",
			'_sscp_credit_voucher',
			'yes',
			'_sscp_voucher_template',
			'yes'
		),
		ARRAY_A
	);

	$counts = array();
	foreach ( (array) $rows as $row ) {
		$counts[ $row['status'] ] = (int) $row['num'];
	}

	return $counts;
}

/**
 * Subtract a number from the "(N)" count rendered inside a status-filter link,
 * preserving the surrounding markup and locale number formatting.
 *
 * @param string $view_html The link HTML containing a <span class="count">(N)</span>.
 * @param int    $subtract  Amount to subtract (floored at zero).
 * @return string
 */
function sscp_subtract_coupon_view_count( $view_html, $subtract ) {
	return preg_replace_callback(
		'/<span class="count">\(([^)]*)\)<\/span>/',
		function ( $matches ) use ( $subtract ) {
			// Strip any locale thousands separators to read the raw integer.
			$current = (int) preg_replace( '/[^0-9]/', '', $matches[1] );
			$new     = max( 0, $current - $subtract );
			return '<span class="count">(' . number_format_i18n( $new ) . ')</span>';
		},
		$view_html,
		1
	);
}

/**
 * Correct the status-filter counts above the coupons list so they exclude the
 * credit vouchers (and template) hidden from the table by
 * sscp_hide_voucher_coupons_from_list().
 *
 * @param array $views Status-filter links keyed by view/status.
 * @return array
 */
function sscp_adjust_coupon_list_view_counts( $views ) {
	$counts = sscp_get_hidden_coupon_status_counts();
	if ( empty( $counts ) ) {
		return $views;
	}

	// The "All" tab omits the statuses WordPress keeps out of the all-list
	// (trash, auto-draft), so mirror that when summing what to subtract from it.
	$excluded_from_all = get_post_stati( array( 'show_in_admin_all_list' => false ) );

	$all_hidden = 0;
	foreach ( $counts as $status => $num ) {
		if ( ! in_array( $status, $excluded_from_all, true ) ) {
			$all_hidden += $num;
		}
	}

	// WordPress keys each status-filter link by its status; "all" is the sum tab.
	$subtract = array( 'all' => $all_hidden ) + $counts;

	foreach ( $subtract as $view_key => $hidden ) {
		if ( $hidden > 0 && isset( $views[ $view_key ] ) ) {
			$views[ $view_key ] = sscp_subtract_coupon_view_count( $views[ $view_key ], $hidden );
		}
	}

	return $views;
}
add_filter( 'views_edit-shop_coupon', 'sscp_adjust_coupon_list_view_counts' );

/* -------------------------------------------------------------------------
 * Template coupon admin handler
 * ---------------------------------------------------------------------- */

/**
 * Create the voucher template coupon.
 *
 * @return int Template coupon ID, or 0 on failure.
 */
function sscp_create_voucher_template_coupon() {
	if ( ! class_exists( 'WC_Coupon' ) ) {
		return 0;
	}

	$coupon = new WC_Coupon();
	$coupon->set_code( sscp_get_voucher_code_prefix() . 'template' );
	$coupon->set_discount_type( 'fixed_cart' );
	$coupon->set_amount( 0 );
	$coupon->set_description( __( 'Template for store credit vouchers. The restriction settings here are copied onto every generated voucher. The code, balance and assigned customer are set automatically.', 'relywp-store-credit-wallet' ) );
	$coupon->update_meta_data( '_sscp_voucher_template', 'yes' );

	$id = $coupon->save();
	if ( ! $id ) {
		return 0;
	}

	// Keep the template out of active use.
	wp_update_post(
		array(
			'ID'          => $id,
			'post_status' => 'draft',
		)
	);
	sscp_update_single_option( 'voucher_template_coupon', $id );

	return (int) $id;
}

/**
 * Handle the "create / edit template coupon" link from the Vouchers settings tab.
 */
function sscp_handle_voucher_template_action() {
	if ( ! is_admin() || empty( $_GET['sscp_voucher_template'] ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	check_admin_referer( 'sscp_voucher_template' );

	$id = sscp_get_voucher_template_coupon_id();
	if ( ! $id || ! get_post( $id ) || 'shop_coupon' !== get_post_type( $id ) ) {
		$id = sscp_create_voucher_template_coupon();
	}

	if ( $id ) {
		wp_safe_redirect( admin_url( 'post.php?post=' . $id . '&action=edit' ) );
		exit;
	}
}
add_action( 'admin_init', 'sscp_handle_voucher_template_action' );
