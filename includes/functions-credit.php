<?php
/**
 * Store credit data layer: balances, activity log, and credit vouchers.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get the activity log table name.
 *
 * @return string
 */
function sscp_log_table() {
	global $wpdb;
	return $wpdb->prefix . 'sscp_log';
}

/**
 * Build the voucher gift-card settings array for the front-end renderer.
 *
 * Keys mirror the option keys (minus the `voucher_card_` prefix) and match the
 * option names expected by the shared JS builder (window.sscpBuildVoucherCardSVG).
 *
 * @return array
 */
function sscp_get_voucher_card_settings() {
	return array(
		'enabled'     => sscp_option_enabled( 'voucher_card_enabled' ) ? 1 : 0,
		'template'    => sscp_get_option( 'voucher_card_template', 'classic' ),
		'title'       => sscp_get_option( 'voucher_card_title', __( 'Gift Voucher', 'relywp-store-credit-wallet' ) ),
		'showTitle'   => sscp_option_enabled( 'voucher_card_show_title' ) ? 1 : 0,
		'showStore'   => sscp_option_enabled( 'voucher_card_show_store' ) ? 1 : 0,
		'storeName'   => get_bloginfo( 'name' ),
		'bgType'      => sscp_get_option( 'voucher_card_bg_type', 'gradient' ),
		'bgColor'     => sscp_get_option( 'voucher_card_bg_color', '#b8860b' ),
		'bgColor2'    => sscp_get_option( 'voucher_card_bg_color2', '#8a6209' ),
		'pattern'     => sscp_get_option( 'voucher_card_pattern', 'dots' ),
		'bgImage'     => sscp_get_option( 'voucher_card_bg_image', '' ),
		'logo'        => sscp_get_option( 'voucher_card_logo', '' ),
		'logoPos'     => sscp_get_option( 'voucher_card_logo_pos', 'top-right' ),
		'textColor'   => sscp_get_option( 'voucher_card_text_color', '#ffffff' ),
		'accentColor' => sscp_get_option( 'voucher_card_accent_color', '#ffe9a8' ),
		'amountPos'   => sscp_get_option( 'voucher_card_amount_pos', 'bottom-right' ),
		'codePos'     => sscp_get_option( 'voucher_card_code_pos', 'center' ),
		'amountSize'  => sscp_get_option( 'voucher_card_amount_size', 14 ),
		'codeSize'    => sscp_get_option( 'voucher_card_code_size', 7 ),
	);
}


/**
 * Create the credit activity log table on activation.
 */
function sscp_create_log_table() {
	global $wpdb;

	$table_name      = sscp_log_table();
	$charset_collate = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE {$table_name} (
		id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
		user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
		amount DECIMAL(20,4) NOT NULL DEFAULT 0,
		balance_after DECIMAL(20,4) NOT NULL DEFAULT 0,
		type VARCHAR(40) NOT NULL DEFAULT '',
		note VARCHAR(255) NOT NULL DEFAULT '',
		reference VARCHAR(100) NOT NULL DEFAULT '',
		order_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
		voucher_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
		created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
		PRIMARY KEY  (id),
		KEY user_id (user_id),
		KEY type (type),
		KEY order_id (order_id),
		KEY created_at (created_at)
	) {$charset_collate};";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql );
}

/**
 * Create the credit vouchers (now WooCommerce coupons) - no custom table needed.
 *
 * Kept as a no-op so the activation hook reference stays valid.
 */
function sscp_create_vouchers_table() {
	// Vouchers are stored as WooCommerce coupons; no custom table required.
}

/**
 * Ensure custom tables exist (defensive helper for installs that miss activation).
 *
 * Runs on `init` as well as `admin_init`: the activity log is written by front-end
 * requests (a checkout capture, a cashback award), and after an update those would
 * otherwise write against a stale schema until somebody happened to load an admin
 * page. The version check is a single cached option read, so the common path costs
 * nothing.
 */
function sscp_maybe_create_tables() {
	$installed_version = get_option( 'sscp_db_version', '' );
	if ( SSCP_VERSION === $installed_version ) {
		return;
	}

	sscp_create_log_table();

	// Only stamp the version once the table verifiably exists. dbDelta() fails
	// silently (missing CREATE privilege, transient DB error), and stamping
	// regardless would disarm this re-check until the next version bump while
	// every log write quietly failed.
	global $wpdb;
	$table = sscp_log_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema existence check.
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

	if ( $found === $table ) {
		update_option( 'sscp_db_version', SSCP_VERSION, false );
	}
}
add_action( 'init', 'sscp_maybe_create_tables' );
add_action( 'admin_init', 'sscp_maybe_create_tables' );

/**
 * Clear the premium daily expiry event if its handler no longer exists.
 *
 * The event is scheduled by premium code; after a premium-to-free downgrade
 * (plugin files swapped while active, so no deactivation hook ran) it keeps
 * firing with no callback forever. This check lives in free code so either
 * build can tidy it up.
 */
function sscp_clear_orphaned_expiry_event() {
	if ( ! has_action( 'sscp_daily_expiry_check' ) && wp_next_scheduled( 'sscp_daily_expiry_check' ) ) {
		wp_clear_scheduled_hook( 'sscp_daily_expiry_check' );
	}
}
add_action( 'admin_init', 'sscp_clear_orphaned_expiry_event' );

/* -------------------------------------------------------------------------
 * Account balance
 * ---------------------------------------------------------------------- */

/**
 * Get a user's store credit account balance.
 *
 * @param int $user_id User ID.
 * @return float
 */
function sscp_get_balance( $user_id = 0 ) {
	$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
	if ( ! $user_id ) {
		return 0.0;
	}

	$balance = get_user_meta( $user_id, '_sscp_balance', true );
	$balance = '' === $balance ? 0.0 : (float) $balance;

	/**
	 * Filter a user's store credit balance.
	 *
	 * @param float $balance Balance amount.
	 * @param int   $user_id User ID.
	 */
	return (float) apply_filters( 'sscp_get_balance', round( $balance, 4 ), $user_id );
}

/**
 * The stored balance, bypassing the sscp_get_balance display filter.
 *
 * The balance writers below must do their arithmetic on what is actually
 * persisted: routing a filtered read back through a write would bake any
 * third-party display adjustment into the stored balance, compounding it on
 * every subsequent change.
 *
 * @param int $user_id User ID.
 * @return float
 */
function sscp_get_balance_raw( $user_id ) {
	$user_id = absint( $user_id );
	if ( ! $user_id ) {
		return 0.0;
	}

	$balance = get_user_meta( $user_id, '_sscp_balance', true );

	return '' === $balance ? 0.0 : round( (float) $balance, 4 );
}

/**
 * Directly set a user's store credit balance (no logging).
 *
 * @param int   $user_id User ID.
 * @param float $balance New balance.
 * @return float
 */
function sscp_set_balance( $user_id, $balance ) {
	$user_id = absint( $user_id );
	$balance = max( 0.0, round( (float) $balance, 4 ) );
	update_user_meta( $user_id, '_sscp_balance', $balance );
	return $balance;
}

/**
 * Adjust a user's account balance and write an activity log entry.
 *
 * @param int    $user_id User ID.
 * @param float  $amount  Positive to add credit, negative to deduct.
 * @param string $type    Log type (earn, spend, admin, refund, expire, voucher, giftcard).
 * @param string $note    Human-readable note.
 * @param array  $args    Optional. reference|order_id|voucher_id.
 * @return float New balance.
 */
function sscp_adjust_balance( $user_id, $amount, $type = 'admin', $note = '', $args = array() ) {
	$user_id = absint( $user_id );
	$amount  = round( (float) $amount, 4 );

	if ( ! $user_id || 0.0 === $amount ) {
		return $user_id ? sscp_get_balance( $user_id ) : 0.0;
	}

	// Serialise the read-modify-write so two concurrent requests for the same
	// user cannot both read the old balance and lose one another's update
	// (a double-spend or a duplicated credit). Falls back to an unlocked update
	// when advisory locks are unavailable. Under genuine contention (the lock is
	// held for the whole timeout) one long retry is made; after that the write
	// proceeds unlocked rather than being dropped - unlike the all-or-nothing
	// deduction paths, this function carries awards and restores whose silent
	// loss would be worse than the residual race, and after 16 seconds the
	// holder's write has almost certainly landed.
	$lock_key = 'balance_' . $user_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		$lock = sscp_acquire_lock_guarded( $lock_key );
	}
	$locked = ( 'locked' === $lock );

	// Read the authoritative balance from the database inside the critical
	// section (a persistent object cache may hold a value another request just
	// superseded while we waited for the lock).
	wp_cache_delete( $user_id, 'user_meta' );

	$current = sscp_get_balance_raw( $user_id );
	$new     = max( 0.0, round( $current + $amount, 4 ) );

	// When deducting more than available, clamp the logged amount to the real change.
	$real_change = round( $new - $current, 4 );

	sscp_set_balance( $user_id, $new );
	sscp_add_log( $user_id, $real_change, $new, $type, $note, $args );

	/**
	 * Fires after the balance is written but while the per-user lock is still held,
	 * letting premium features (e.g. FIFO expiry lots) mirror the change atomically.
	 *
	 * @param int    $user_id     User ID.
	 * @param float  $real_change Signed amount applied.
	 * @param float  $new         New balance.
	 * @param string $type        Log type.
	 * @param array  $args        Extra args (reference|order_id|voucher_id).
	 */
	if ( 0.0 !== $real_change ) {
		do_action( 'sscp_balance_changed_locked', $user_id, $real_change, $new, $type, $args );
	}

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}

	/**
	 * Fires after a user's store credit balance changes.
	 *
	 * @param int    $user_id User ID.
	 * @param float  $real_change Signed amount applied.
	 * @param float  $new     New balance.
	 * @param string $type    Log type.
	 */
	do_action( 'sscp_balance_adjusted', $user_id, $real_change, $new, $type );

	if ( $real_change > 0 ) {
		do_action( 'sscp_credit_added', $user_id, $real_change, $type, $note, $args );
	} elseif ( $real_change < 0 ) {
		do_action( 'sscp_credit_deducted', $user_id, abs( $real_change ), $type, $note, $args );
	}

	return $new;
}

/**
 * Atomically deduct an exact amount from a user's balance, but only if the full
 * amount is currently available.
 *
 * Unlike sscp_adjust_balance(), which clamps a too-large deduction to whatever
 * is available, this either deducts the whole amount or does nothing. Callers
 * can therefore gate an action - such as minting a voucher from the balance - on
 * the return value without a separate, race-prone "is there enough?" check.
 *
 * @param int    $user_id User ID.
 * @param float  $amount  Positive amount to deduct.
 * @param string $type    Log type.
 * @param string $note    Note.
 * @param array  $args    Optional reference|order_id|voucher_id.
 * @return bool True when the amount was deducted; false when funds were insufficient.
 */
function sscp_deduct_balance_if_available( $user_id, $amount, $type = 'spend', $note = '', $args = array() ) {
	$user_id = absint( $user_id );
	$amount  = round( abs( (float) $amount ), 4 );

	if ( ! $user_id || $amount <= 0 ) {
		return false;
	}

	// All-or-nothing has a safe failure mode, so genuine lock contention -
	// another request mid-write on this same balance - refuses the deduction
	// rather than racing it. The caller already handles "insufficient funds";
	// "try again in a moment" is the same answer.
	$lock_key = 'balance_' . $user_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return false;
	}
	$locked = ( 'locked' === $lock );

	wp_cache_delete( $user_id, 'user_meta' );
	$current = sscp_get_balance_raw( $user_id );

	// Compare in integer units of 0.0001 (both values are already stored to 4dp).
	// This avoids binary-float error so spending an exact whole balance succeeds,
	// while guaranteeing we never proceed when the amount exceeds the balance -
	// which would otherwise let the caller mint a voucher fractionally larger than
	// the credit actually consumed.
	if ( (int) round( $amount * 10000 ) > (int) round( $current * 10000 ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return false;
	}

	$new         = max( 0.0, round( $current - $amount, 4 ) );
	$real_change = round( $new - $current, 4 );

	sscp_set_balance( $user_id, $new );
	sscp_add_log( $user_id, $real_change, $new, $type, $note, $args );

	// Mirror the change while the lock is still held (premium FIFO expiry, if any).
	if ( 0.0 !== $real_change ) {
		do_action( 'sscp_balance_changed_locked', $user_id, $real_change, $new, $type, $args );
	}

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}

	do_action( 'sscp_balance_adjusted', $user_id, $real_change, $new, $type );
	do_action( 'sscp_credit_deducted', $user_id, $amount, $type, $note, $args );

	return true;
}

/**
 * Deduct up to the requested amount from a user's balance and report the amount
 * actually removed.
 *
 * Unlike sscp_deduct_balance_if_available() (all-or-nothing) this deducts whatever
 * is available when the balance is short, and unlike sscp_adjust_balance() it
 * returns the signed-magnitude of the real change rather than the new balance. The
 * whole read-modify-write runs inside the per-user advisory lock, so callers that
 * must record how much credit was truly consumed - for example the checkout
 * redemption capture, which would otherwise log the intended figure and later
 * refund credit that was never taken - get an authoritative amount.
 *
 * @param int    $user_id User ID.
 * @param float  $amount  Positive amount to attempt to deduct.
 * @param string $type    Log type.
 * @param string $note    Note.
 * @param array  $args    Optional reference|order_id|voucher_id.
 * @return float The amount actually deducted (0 when nothing was removed).
 */
function sscp_deduct_credit_capped( $user_id, $amount, $type = 'spend', $note = '', $args = array() ) {
	$user_id = absint( $user_id );
	$amount  = round( abs( (float) $amount ), 4 );

	if ( ! $user_id || $amount <= 0 ) {
		return 0.0;
	}

	// As in sscp_deduct_balance_if_available(): under genuine contention the
	// deduction is refused (0 taken) instead of racing the concurrent writer.
	// Callers already treat 0 as "nothing could be taken" - the checkout capture
	// flags it as a shortfall for the merchant rather than hiding it.
	$lock_key = 'balance_' . $user_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return 0.0;
	}
	$locked = ( 'locked' === $lock );

	wp_cache_delete( $user_id, 'user_meta' );
	$current = sscp_get_balance_raw( $user_id );

	// Deduct only what is available so the balance never goes negative.
	$deduct = round( max( 0.0, min( $amount, $current ) ), 4 );

	if ( $deduct <= 0 ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return 0.0;
	}

	$new = round( $current - $deduct, 4 );

	sscp_set_balance( $user_id, $new );
	sscp_add_log( $user_id, -$deduct, $new, $type, $note, $args );

	// Mirror the change while the lock is still held (premium FIFO expiry, if any).
	do_action( 'sscp_balance_changed_locked', $user_id, -$deduct, $new, $type, $args );

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}

	do_action( 'sscp_balance_adjusted', $user_id, -$deduct, $new, $type );
	do_action( 'sscp_credit_deducted', $user_id, $deduct, $type, $note, $args );

	return $deduct;
}

/* -------------------------------------------------------------------------
 * Clawback debt
 * -------------------------------------------------------------------------
 * When credit has to be taken back - a refunded top-up, a reversed gift card, a
 * clawed-back cashback award - the customer may already have spent it, and a
 * balance can never go negative. The unrecovered remainder is held here as a debt
 * and netted against the next credit the customer receives, so the value is
 * recovered rather than silently absorbed by the store.
 * ---------------------------------------------------------------------- */

/**
 * Add to a user's outstanding clawback debt.
 *
 * @param int   $user_id User ID.
 * @param float $amount  Positive amount to add to the debt.
 * @return void
 */
function sscp_add_credit_debt( $user_id, $amount ) {
	$user_id = absint( $user_id );
	$amount  = round( abs( (float) $amount ), 4 );

	if ( ! $user_id || $amount <= 0 ) {
		return;
	}

	// The debt bucket is money too: serialise its read-modify-write under the
	// same per-user lock as the balance, so two concurrent reversals cannot both
	// read the old debt and lose one of the additions. As with balance credits,
	// a genuinely contended lock is retried once and then the write proceeds -
	// silently dropping a debt would let the value walk away.
	$lock_key = 'balance_' . $user_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		$lock = sscp_acquire_lock_guarded( $lock_key );
	}
	$locked = ( 'locked' === $lock );

	wp_cache_delete( $user_id, 'user_meta' );

	$debt = (float) get_user_meta( $user_id, '_sscp_cashback_debt', true );
	update_user_meta( $user_id, '_sscp_cashback_debt', round( $debt + $amount, 4 ) );

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}

	/**
	 * Fires after clawback debt is recorded against a customer.
	 *
	 * @param int   $user_id User ID.
	 * @param float $amount  Amount added to the debt.
	 */
	do_action( 'sscp_credit_debt_added', $user_id, $amount );
}

/**
 * A user's outstanding clawback debt.
 *
 * @param int $user_id User ID.
 * @return float
 */
function sscp_get_credit_debt( $user_id ) {
	$user_id = absint( $user_id );
	if ( ! $user_id ) {
		return 0.0;
	}

	return max( 0.0, round( (float) get_user_meta( $user_id, '_sscp_cashback_debt', true ), 4 ) );
}

/**
 * Cancel part of a user's outstanding clawback debt, when the reversal that
 * booked it is undone.
 *
 * @param int   $user_id User ID.
 * @param float $amount  Amount of debt to cancel.
 * @return float Debt actually cancelled (no more than is outstanding).
 */
function sscp_cancel_credit_debt( $user_id, $amount ) {
	$user_id = absint( $user_id );
	$amount  = round( abs( (float) $amount ), 4 );

	if ( ! $user_id || $amount <= 0 ) {
		return 0.0;
	}

	// Same lock as sscp_add_credit_debt(), so a concurrent change is not lost.
	$lock_key = 'balance_' . $user_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		$lock = sscp_acquire_lock_guarded( $lock_key );
	}
	$locked = ( 'locked' === $lock );

	wp_cache_delete( $user_id, 'user_meta' );

	$debt      = max( 0.0, round( (float) get_user_meta( $user_id, '_sscp_cashback_debt', true ), 4 ) );
	$cancelled = min( $debt, $amount );

	if ( $cancelled > 0 ) {
		update_user_meta( $user_id, '_sscp_cashback_debt', round( $debt - $cancelled, 4 ) );
	}

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}

	return $cancelled;
}

/**
 * Recover outstanding clawback debt from a user's balance whenever credit is added.
 *
 * The recovery is itself a deduction, which fires sscp_credit_deducted (not
 * sscp_credit_added), so it cannot recurse through the hook that triggered it. The
 * per-user balance lock inside sscp_deduct_credit_capped() serialises the write.
 *
 * @param int $user_id User ID.
 * @return void
 */
function sscp_recover_credit_debt( $user_id ) {
	$user_id = absint( $user_id );
	if ( ! $user_id ) {
		return;
	}

	// Cheap unlocked pre-check; the authoritative read happens under the lock.
	if ( sscp_get_credit_debt( $user_id ) <= 0 ) {
		return;
	}

	// Hold the per-user lock across the whole read-deduct-write cycle so a debt
	// added concurrently (a second reversal landing mid-recovery) cannot be
	// clobbered by this function's final debt write. The nested lock taken by
	// sscp_deduct_credit_capped() is the same name on the same DB session, which
	// GET_LOCK treats as re-entrant on MySQL >= 5.7.5 / MariaDB >= 10.0.2 (older
	// servers silently release on re-acquire, degrading the tail of this
	// function to the unlocked behaviour it had before - never a deadlock).
	// Contention here just means "later": the debt stays recorded and the next
	// credit added will retry the recovery.
	$lock_key = 'balance_' . $user_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	wp_cache_delete( $user_id, 'user_meta' );

	$debt    = sscp_get_credit_debt( $user_id );
	$balance = sscp_get_balance_raw( $user_id );
	$recover = round( min( $debt, $balance ), 4 );

	if ( $debt <= 0 || $recover <= 0 ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$deducted = sscp_deduct_credit_capped(
		$user_id,
		$recover,
		'reverse',
		__( 'Recovered outstanding store credit clawback', 'relywp-store-credit-wallet' )
	);

	if ( $deducted > 0 ) {
		$remaining = round( max( 0, $debt - $deducted ), 4 );
		if ( $remaining > 0 ) {
			update_user_meta( $user_id, '_sscp_cashback_debt', $remaining );
		} else {
			delete_user_meta( $user_id, '_sscp_cashback_debt' );
		}
	}

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
add_action( 'sscp_credit_added', 'sscp_recover_credit_debt', 5, 1 );

/**
 * Take credit back from a customer, holding whatever the balance cannot cover as
 * clawback debt, and record the shortfall on the originating order.
 *
 * Every reversal path - a refunded top-up, a cancelled gift-card purchase, a
 * clawed-back cashback award - has the same problem: the credit may already be
 * spent. Deducting through sscp_adjust_balance() would silently clamp at zero and
 * leave the store out of pocket with nothing to show for it. This deducts what is
 * there, banks the rest as debt, and leaves the merchant an order note so the gap
 * is visible rather than absorbed.
 *
 * @param int      $user_id User ID.
 * @param float    $amount  Positive amount to reclaim (base currency).
 * @param string   $note    Credit-history note.
 * @param WC_Order $order   Optional originating order, for the shortfall note.
 * @return float Amount actually deducted from the balance.
 */
function sscp_reclaim_credit( $user_id, $amount, $note = '', $order = null ) {
	$user_id = absint( $user_id );
	$amount  = round( abs( (float) $amount ), 4 );

	if ( ! $user_id || $amount <= 0 ) {
		return 0.0;
	}

	$order_id = ( $order instanceof WC_Order ) ? $order->get_id() : 0;

	$deducted = sscp_deduct_credit_capped(
		$user_id,
		$amount,
		'reverse',
		$note,
		array( 'order_id' => $order_id )
	);

	$shortfall = round( $amount - $deducted, 4 );

	if ( $shortfall > 0.0001 ) {
		sscp_add_credit_debt( $user_id, $shortfall );

		if ( $order instanceof WC_Order ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: formatted store credit amount */
					__( '%s of the reversed store credit had already been spent. It has been recorded as a clawback and will be recovered from the next credit this customer receives.', 'relywp-store-credit-wallet' ),
					wp_strip_all_tags( sscp_format_credit( $shortfall ) )
				)
			);
		}
	}

	return $deducted;
}

/* -------------------------------------------------------------------------
 * Payment confirmed by the merchant
 * -------------------------------------------------------------------------
 * Purchased credit is delivered when payment is captured
 * (woocommerce_payment_complete) or the order is completed. Bank transfer and
 * cheque orders never fire the first - they wait on-hold until the merchant sees
 * the money and moves them to processing - so without this their credit would
 * sit undelivered until the order was also marked completed.
 * ---------------------------------------------------------------------- */

/**
 * Announce that an on-hold order has been moved to processing, i.e. its payment
 * has been confirmed.
 *
 * Cash on delivery is excluded: a COD order can reach processing before any
 * money has changed hands, so its credit still waits for completed.
 *
 * @param int           $order_id Order ID.
 * @param WC_Order|null $order    Order.
 */
function sscp_maybe_confirm_order_payment( $order_id, $order = null ) {
	$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}

	/**
	 * Filter whether moving an on-hold order to processing confirms its payment,
	 * which delivers any store credit it sold.
	 *
	 * @param bool     $confirmed Default true, except for cash on delivery.
	 * @param WC_Order $order     Order.
	 */
	if ( ! apply_filters( 'sscp_on_hold_to_processing_confirms_payment', 'cod' !== $order->get_payment_method(), $order ) ) {
		return;
	}

	/**
	 * Fires when the merchant has confirmed an order's payment by moving it from
	 * on-hold to processing.
	 *
	 * @param int $order_id Order ID.
	 */
	do_action( 'sscp_order_payment_confirmed', $order->get_id() );
}
add_action( 'woocommerce_order_status_on-hold_to_processing', 'sscp_maybe_confirm_order_payment', 10, 2 );

/* -------------------------------------------------------------------------
 * Partial refunds of orders that sold store credit
 * -------------------------------------------------------------------------
 * A top-up, gift card, gift or credit membership is reversed in full when its
 * order is cancelled or fully refunded. A partial refund leaves the order in its
 * paid status, so each of those modules also takes back the refunded share of
 * what it awarded - otherwise refunding one of two gift cards would return the
 * money and leave the customer with both cards' worth of credit.
 * ---------------------------------------------------------------------- */

/**
 * Whether an order line sells store credit (a top-up, gift card or gift).
 *
 * @param WC_Order_Item $item Order line.
 * @return bool
 */
function sscp_is_credit_sale_item( $item ) {
	if ( ! $item instanceof WC_Order_Item_Product ) {
		return false;
	}

	$sells = (float) $item->get_meta( '_sscp_topup_amount' ) > 0
		|| (bool) $item->get_meta( '_sscp_giftcard' )
		|| (float) $item->get_meta( '_sscp_gift_amount' ) > 0;

	/**
	 * Filter whether an order line sells store credit.
	 *
	 * @param bool                  $sells Whether the line sells store credit.
	 * @param WC_Order_Item_Product $item  Order line.
	 */
	return (bool) apply_filters( 'sscp_is_credit_sale_item', $sells, $item );
}

/**
 * Whether every product line on an order sells store credit.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function sscp_order_sells_only_credit( $order ) {
	$items = $order->get_items();
	if ( ! $items ) {
		return false;
	}

	foreach ( $items as $item ) {
		if ( ! sscp_is_credit_sale_item( $item ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Money refunded on an order as a bare amount, without naming any line.
 *
 * @param WC_Order $order Order.
 * @return float Order currency.
 */
function sscp_order_unitemised_refund_total( $order ) {
	$total = 0.0;

	foreach ( $order->get_refunds() as $refund ) {
		if ( ! $refund->get_items( array( 'line_item', 'fee', 'shipping' ) ) ) {
			$total += abs( (float) $refund->get_amount() );
		}
	}

	return $total;
}

/**
 * The share (0-1) of an order line's value refunded so far.
 *
 * Itemised refunds count against the line they name. On an order that sells
 * nothing but store credit, a refund entered as a bare amount is spread across
 * the lines in proportion to the order total. On a mixed order it cannot be tied
 * to the credit, so it is left for the merchant - see
 * sscp_note_unitemised_credit_refund().
 *
 * @param WC_Order              $order Order.
 * @param WC_Order_Item_Product $item  Order line.
 * @return float
 */
function sscp_order_item_refunded_share( $order, $item ) {
	$share      = 0.0;
	$line_total = (float) $item->get_total();
	$quantity   = (int) $item->get_quantity();

	if ( $line_total > 0 ) {
		$share = abs( (float) $order->get_total_refunded_for_item( $item->get_id() ) ) / $line_total;
	} elseif ( $quantity > 0 ) {
		// A line discounted to nothing has no value to measure - use the quantity.
		$share = abs( (int) $order->get_qty_refunded_for_item( $item->get_id() ) ) / $quantity;
	}

	$order_total = (float) $order->get_total();
	if ( $order_total > 0 && sscp_order_sells_only_credit( $order ) ) {
		$share += sscp_order_unitemised_refund_total( $order ) / $order_total;
	}

	return max( 0.0, min( 1.0, $share ) );
}

/**
 * Find the order line a recorded credit award came from.
 *
 * Awards record their line ID. Older awards did not, so they are matched to the
 * order's only qualifying line when there is exactly one.
 *
 * @param WC_Order $order   Order.
 * @param array    $entry   Recorded award.
 * @param callable $matches Whether a line belongs to the module that made the award.
 * @return WC_Order_Item_Product|null
 */
function sscp_resolve_award_item( $order, $entry, $matches ) {
	if ( ! empty( $entry['item_id'] ) ) {
		$item = $order->get_item( (int) $entry['item_id'] );
		return $item instanceof WC_Order_Item_Product ? $item : null;
	}

	$found = array();
	foreach ( $order->get_items() as $item ) {
		if ( call_user_func( $matches, $item ) ) {
			$found[] = $item;
		}
	}

	return 1 === count( $found ) ? $found[0] : null;
}

/**
 * Take back part of a credit award, however it was delivered.
 *
 * Account credit is reclaimed from the balance, with anything already spent held
 * as clawback debt. A voucher is reduced by the amount; whatever its holder had
 * already spent is held as debt when the voucher belongs to the customer, or
 * noted on the order when it went to someone else.
 *
 * @param array    $args {
 *     @type string $delivery   account|voucher (a voucher with no ID is treated as account).
 *     @type int    $user_id    Customer the award belongs to (0 for a voucher held by someone else).
 *     @type int    $voucher_id Voucher ID, for voucher delivery.
 *     @type float  $amount     Base-currency amount to take back.
 *     @type string $note       Credit-history note.
 * }
 * @param WC_Order $order Order the award came from.
 * @return float Amount dealt with - 0 when a busy voucher means it must be retried.
 */
function sscp_reclaim_award_portion( $args, $order ) {
	$amount     = round( abs( (float) ( isset( $args['amount'] ) ? $args['amount'] : 0 ) ), 4 );
	$user_id    = isset( $args['user_id'] ) ? absint( $args['user_id'] ) : 0;
	$voucher_id = isset( $args['voucher_id'] ) ? absint( $args['voucher_id'] ) : 0;
	$note       = isset( $args['note'] ) ? (string) $args['note'] : '';

	if ( $amount <= 0 ) {
		return 0.0;
	}

	// A voucher award with no voucher ID fell back to the account balance when it
	// was delivered, so it is reclaimed from there.
	if ( isset( $args['delivery'] ) && 'voucher' === $args['delivery'] && $voucher_id ) {
		$result = sscp_adjust_voucher_remaining( $voucher_id, -$amount );
		if ( false === $result ) {
			return 0.0;
		}

		$spent = round( $amount - abs( (float) $result['changed'] ), 4 );
		if ( $spent > 0.0001 ) {
			sscp_record_voucher_reversal_shortfall( $voucher_id, $spent, (bool) $user_id );

			if ( $user_id ) {
				sscp_add_credit_debt( $user_id, $spent );
				/* translators: %s: formatted store credit amount */
				$message = __( '%s of the refunded voucher credit had already been spent. It has been recorded as a clawback and will be recovered from the next credit this customer receives.', 'relywp-store-credit-wallet' );
			} else {
				/* translators: %s: formatted store credit amount */
				$message = __( '%s of the refunded voucher credit had already been spent by its holder and could not be recovered.', 'relywp-store-credit-wallet' );
			}

			$order->add_order_note( sprintf( $message, wp_strip_all_tags( sscp_format_credit( $spent ) ) ) );
		}

		return $amount;
	}

	if ( $user_id ) {
		sscp_reclaim_credit( $user_id, $amount, $note, $order );
	}

	return $amount;
}

/**
 * Record voucher value a reversal counted as taken back but could not remove.
 *
 * A reversal shrinks a voucher by at most what is left on it. Anything its holder
 * had already spent is either booked as the customer's clawback debt or written
 * off. Recording which on the voucher lets sscp_return_award_portion() undo
 * exactly that when the refund is deleted, instead of refilling the voucher with
 * value it never lost.
 *
 * @param int   $voucher_id Voucher (coupon) ID.
 * @param float $amount     Amount that could not be removed from the voucher.
 * @param bool  $as_debt    Whether it was booked as the customer's clawback debt.
 * @return void
 */
function sscp_record_voucher_reversal_shortfall( $voucher_id, $amount, $as_debt ) {
	$voucher_id = absint( $voucher_id );
	$amount     = round( (float) $amount, 4 );

	if ( ! $voucher_id || $amount <= 0 ) {
		return;
	}

	$key = $as_debt ? '_sscp_reclaim_debt' : '_sscp_reclaim_unbacked';
	update_post_meta( $voucher_id, $key, round( (float) get_post_meta( $voucher_id, $key, true ) + $amount, 4 ) );
}

/**
 * Give back part of a credit award that an earlier refund took away.
 *
 * The reverse of sscp_reclaim_award_portion(), used when that refund is deleted
 * without any money having left the store. Account credit is added back as a
 * positive reversal (so reports net it out), which also settles any clawback debt
 * first; a voucher has its balance restored.
 *
 * @param array    $args  Same keys as sscp_reclaim_award_portion().
 * @param WC_Order $order Order the award came from.
 * @return float Amount given back - 0 when a busy voucher means it must be retried.
 */
function sscp_return_award_portion( $args, $order ) {
	$amount     = round( abs( (float) ( isset( $args['amount'] ) ? $args['amount'] : 0 ) ), 4 );
	$user_id    = isset( $args['user_id'] ) ? absint( $args['user_id'] ) : 0;
	$voucher_id = isset( $args['voucher_id'] ) ? absint( $args['voucher_id'] ) : 0;

	if ( $amount <= 0 ) {
		return 0.0;
	}

	if ( isset( $args['delivery'] ) && 'voucher' === $args['delivery'] && $voucher_id ) {
		// Only what the reversal actually removed goes back on the voucher. The
		// part its holder had already spent was booked as the customer's debt
		// (cancelled now) or written off (nothing to give back).
		$debt_held = round( (float) get_post_meta( $voucher_id, '_sscp_reclaim_debt', true ), 4 );
		$lost_held = round( (float) get_post_meta( $voucher_id, '_sscp_reclaim_unbacked', true ), 4 );
		$debt_part = round( max( 0.0, min( $amount, $debt_held ) ), 4 );
		$lost_part = round( max( 0.0, min( $amount - $debt_part, $lost_held ) ), 4 );
		$refill    = round( $amount - $debt_part - $lost_part, 4 );

		if ( $refill > 0 && false === sscp_adjust_voucher_remaining( $voucher_id, $refill ) ) {
			return 0.0;
		}

		if ( $lost_part > 0 ) {
			update_post_meta( $voucher_id, '_sscp_reclaim_unbacked', round( $lost_held - $lost_part, 4 ) );
		}

		if ( $debt_part > 0 ) {
			update_post_meta( $voucher_id, '_sscp_reclaim_debt', round( $debt_held - $debt_part, 4 ) );

			// Debt already recovered from later credit was paid, so it is repaid.
			$repaid = $user_id ? round( $debt_part - sscp_cancel_credit_debt( $user_id, $debt_part ), 4 ) : 0.0;
			if ( $repaid > 0.0001 ) {
				sscp_adjust_balance(
					$user_id,
					$repaid,
					'reverse',
					sprintf(
						/* translators: %s: order number */
						__( 'Store credit given back: a refund was deleted from order #%s', 'relywp-store-credit-wallet' ),
						$order->get_order_number()
					),
					array( 'order_id' => $order->get_id() )
				);
			}
		}

		return $amount;
	}

	if ( ! $user_id ) {
		return 0.0;
	}

	sscp_adjust_balance(
		$user_id,
		$amount,
		'reverse',
		sprintf(
			/* translators: %s: order number */
			__( 'Store credit given back: a refund was deleted from order #%s', 'relywp-store-credit-wallet' ),
			$order->get_order_number()
		),
		array( 'order_id' => $order->get_id() )
	);

	return $amount;
}

/**
 * Flag an order whose partial refund could not be matched to the credit it sold.
 *
 * Only awards made before per-line tracking can hit this, and only on orders
 * with several credit lines. Noted once per order.
 *
 * @param WC_Order $order Order (saved by the caller).
 * @return void
 */
function sscp_note_unmatched_credit_refund( $order ) {
	if ( $order->get_meta( '_sscp_credit_refund_unmatched_noted' ) ) {
		return;
	}

	$order->update_meta_data( '_sscp_credit_refund_unmatched_noted', 1 );
	$order->add_order_note( __( 'Part of this order was refunded, but the store credit it sold was issued before per-line tracking, so the refunded share could not be worked out automatically. Please adjust the customer\'s store credit manually.', 'relywp-store-credit-wallet' ) );
}

/**
 * Point out a bare-amount refund that could not be applied to the credit an order sold.
 *
 * On an order selling both store credit and other products, a refund that names
 * no lines cannot be attributed, so the credit is left alone and the merchant is
 * told why.
 *
 * @param int $order_id  Order ID.
 * @param int $refund_id Refund ID.
 * @return void
 */
function sscp_note_unitemised_credit_refund( $order_id, $refund_id ) {
	$order  = wc_get_order( $order_id );
	$refund = wc_get_order( $refund_id );

	if ( ! $order || ! $refund || $refund->get_items( array( 'line_item', 'fee', 'shipping' ) ) ) {
		return;
	}

	$has_credit = false;
	$has_other  = false;
	foreach ( $order->get_items() as $item ) {
		if ( sscp_is_credit_sale_item( $item ) ) {
			$has_credit = true;
		} else {
			$has_other = true;
		}
	}

	if ( $has_credit && $has_other ) {
		$order->add_order_note( __( 'This refund is not linked to any items, so the store credit sold on this order was not adjusted. If the refund was for store credit, refund the credit line itself, or deduct the credit from the customer\'s balance.', 'relywp-store-credit-wallet' ) );
	}
}
add_action( 'woocommerce_order_partially_refunded', 'sscp_note_unitemised_credit_refund', 30, 2 );

/* -------------------------------------------------------------------------
 * Unpaid order credit holds
 * -------------------------------------------------------------------------
 * Store credit is taken the moment an order is placed, before payment. That is
 * deliberate - it reserves the credit, so the same balance cannot be spent again
 * from a second tab while the first order is still at the payment step - but it
 * means an order that is never paid walks off with the customer's credit.
 *
 * WooCommerce's own unpaid-order cleanup cannot be relied on to tidy these up:
 * wc_cancel_unpaid_orders() returns early (and does not even reschedule itself)
 * unless stock management is switched on, which plenty of stores selling virtual
 * goods or services never enable. So each order that holds credit schedules its
 * own release, and if it is still awaiting payment when that fires the order is
 * cancelled - which hands the credit back through the existing restore paths.
 * ---------------------------------------------------------------------- */

/**
 * How long an unpaid order may hold a customer's store credit before it is released.
 *
 * @return int Seconds.
 */
function sscp_credit_hold_release_delay() {
	/**
	 * Filter the grace period, in days, before an unpaid order's store credit hold
	 * is released and the order cancelled.
	 *
	 * @param int $days Grace period in days.
	 */
	$days = (int) apply_filters( 'sscp_unpaid_order_credit_hold_days', 7 );

	return max( 1, $days ) * DAY_IN_SECONDS;
}

/**
 * Whether an order is currently holding store credit that the customer has not
 * yet received any goods for.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function sscp_order_holds_credit( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return false;
	}

	// Credit already restored (a failed payment hands it straight back) is no
	// longer held, so such an order needs no hold-release cancellation.
	if ( (float) $order->get_meta( '_sscp_credit_redeemed' ) > 0 && ! $order->get_meta( '_sscp_credit_redeemed_restored' ) ) {
		return true;
	}

	$vouchers = $order->get_meta( '_sscp_voucher_coupons_used' );

	return is_array( $vouchers ) && ! empty( $vouchers );
}

/**
 * Schedule the release of an order's store credit hold.
 *
 * Safe to call more than once for the same order: an already-queued release is
 * left alone, and orders that are paid, cancelled or holding nothing are skipped.
 *
 * @param int|WC_Order  $order_id Order ID (or object).
 * @param WC_Order|null $order    Optional pre-loaded order, to save a reload.
 * @return void
 */
function sscp_schedule_order_credit_hold_release( $order_id, $order = null ) {
	$order_id = $order_id instanceof WC_Order ? $order_id->get_id() : absint( $order_id );

	if ( ! $order_id ) {
		return;
	}

	if ( ! $order instanceof WC_Order ) {
		$order = wc_get_order( $order_id );
	}

	if ( ! $order || $order->get_meta( '_sscp_credit_hold_released' ) ) {
		return;
	}

	// Only an order still awaiting payment can strand credit. Anything already paid,
	// cancelled or refunded has either earned the credit or handed it back.
	if ( ! $order->has_status( array( 'pending', 'failed' ) ) ) {
		return;
	}

	if ( ! sscp_order_holds_credit( $order ) ) {
		return;
	}

	$args = array( $order_id );
	$when = time() + sscp_credit_hold_release_delay();

	if ( function_exists( 'as_schedule_single_action' ) ) {
		if ( function_exists( 'as_has_scheduled_action' )
			&& as_has_scheduled_action( 'sscp_release_order_credit_hold', $args, 'sscp' ) ) {
			return;
		}

		as_schedule_single_action( $when, 'sscp_release_order_credit_hold', $args, 'sscp' );
		return;
	}

	// Action Scheduler ships with WooCommerce, so this is only a safety net.
	if ( ! wp_next_scheduled( 'sscp_release_order_credit_hold', $args ) ) {
		wp_schedule_single_event( $when, 'sscp_release_order_credit_hold', $args );
	}
}

/**
 * Release an unpaid order's store credit hold by cancelling the order.
 *
 * Cancelling is what actually returns the credit: the cancelled status fires the
 * restore paths for both the redeemed account balance
 * (sscp_refund_redemption_for_order) and any voucher drawn down
 * (sscp_restore_voucher_coupons_for_order). Restoring the credit *without*
 * cancelling would leave a live order still discounted by it, so the customer
 * could pay the reduced total later and keep the credit as well.
 *
 * @param int $order_id Order ID.
 * @return void
 */
function sscp_release_order_credit_hold( $order_id ) {
	$order = wc_get_order( absint( $order_id ) );

	if ( ! $order || $order->get_meta( '_sscp_credit_hold_released' ) ) {
		return;
	}

	// Paid, cancelled or refunded since the release was scheduled - nothing to do.
	if ( ! $order->has_status( array( 'pending', 'failed' ) ) ) {
		return;
	}

	if ( ! sscp_order_holds_credit( $order ) ) {
		return;
	}

	// Marked before the transition so the restore handlers - and any duplicate run
	// of this release - see the order as already dealt with.
	$order->update_meta_data( '_sscp_credit_hold_released', 1 );

	$order->update_status(
		'cancelled',
		__( 'Cancelled automatically: the order was never paid, so the store credit it was holding has been returned to the customer.', 'relywp-store-credit-wallet' ),
		true
	);
}
add_action( 'sscp_release_order_credit_hold', 'sscp_release_order_credit_hold', 10, 1 );

/* -------------------------------------------------------------------------
 * Activity log
 * ---------------------------------------------------------------------- */

/**
 * Log types that move credit a customer already holds between buckets.
 *
 * Converting a voucher to balance, or turning balance into a voucher, is one
 * customer's own money changing form. Both sides are logged so the history
 * timeline can show what happened, but an aggregate that treats them as new credit
 * counts the same money twice - a 10 top-up voucher later converted would report as
 * 20 received.
 *
 * @return string[]
 */
function sscp_credit_self_transfer_types() {
	/**
	 * Filter the log types treated as a customer moving their own credit.
	 *
	 * @param string[] $types Log types.
	 */
	return (array) apply_filters(
		'sscp_credit_self_transfer_types',
		array( 'voucher_convert', 'voucher_create' )
	);
}

/**
 * Log types that never change the store's total outstanding credit liability.
 *
 * The self-transfers above, plus gifting: a gift debits one customer and credits
 * another (or re-issues an existing voucher to someone else), so store-wide it is a
 * movement, not an issuance. Excluding these keeps "Credit Issued" reporting what
 * the store actually gave away.
 *
 * @return string[]
 */
function sscp_credit_non_issuance_types() {
	/**
	 * Filter the log types excluded from store-wide issuance/redemption totals.
	 *
	 * @param string[] $types Log types.
	 */
	return (array) apply_filters(
		'sscp_credit_non_issuance_types',
		array_merge( sscp_credit_self_transfer_types(), array( 'gift' ) )
	);
}

/**
 * Build a `type NOT IN (...)` fragment plus its bound values for the log table.
 *
 * @param string[] $types Log types to exclude.
 * @return array { string $where, array $params } Empty fragment when nothing to exclude.
 */
function sscp_log_exclude_types_sql( $types ) {
	$types = array_values( array_filter( array_map( 'sanitize_key', (array) $types ) ) );

	if ( empty( $types ) ) {
		return array( '', array() );
	}

	$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

	return array( ' AND type NOT IN ( ' . $placeholders . ' )', $types );
}

/**
 * Insert an activity log record.
 *
 * @param int    $user_id       User ID.
 * @param float  $amount        Signed amount.
 * @param float  $balance_after Balance after the change.
 * @param string $type          Log type.
 * @param string $note          Note.
 * @param array  $args          Optional reference|order_id|voucher_id.
 * @return int Inserted log ID.
 */
function sscp_add_log( $user_id, $amount, $balance_after, $type, $note = '', $args = array() ) {
	global $wpdb;

	$reference = isset( $args['reference'] ) ? sanitize_text_field( $args['reference'] ) : '';
	if ( '' === $reference ) {
		$reference = sscp_log_actor_reference( $user_id, $type );
	}

	$data = array(
		'user_id'       => absint( $user_id ),
		'amount'        => round( (float) $amount, 4 ),
		'balance_after' => round( (float) $balance_after, 4 ),
		'type'          => sanitize_key( $type ),
		'note'          => sanitize_text_field( $note ),
		'reference'     => $reference,
		'order_id'      => isset( $args['order_id'] ) ? absint( $args['order_id'] ) : 0,
		'voucher_id'    => isset( $args['voucher_id'] ) ? absint( $args['voucher_id'] ) : 0,
		'created_at'    => current_time( 'mysql' ),
	);

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table insert.
	$inserted = $wpdb->insert( sscp_log_table(), $data, array( '%d', '%f', '%f', '%s', '%s', '%s', '%d', '%d', '%s' ) );

	if ( false === $inserted ) {
		// The balance has already moved; a silently missing audit row would let
		// the ledger drift from reality with nothing surfaced anywhere. This is
		// a money log, so it is reported unconditionally rather than WP_DEBUG-gated.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Deliberate: a failed audit-log write must leave a trace.
		error_log( sprintf( 'SSCP: failed to write credit log for user %d (amount %s, type %s): %s', $data['user_id'], $data['amount'], $data['type'], $wpdb->last_error ) );

		/**
		 * Fires when an activity log row could not be written.
		 *
		 * @param array $data Row that failed to insert.
		 */
		do_action( 'sscp_log_write_failed', $data );

		return 0;
	}

	return (int) $wpdb->insert_id;
}

/**
 * The log reference recording which staff member made a change.
 *
 * A row written while a store manager is signed in - a manual adjustment, a
 * refund to credit from the order screen - records who did it, so the activity
 * log answers "who changed this balance?" as well as "what changed". It lives in
 * the existing reference column rather than a new one: an install whose schema
 * update had not run yet would otherwise fail every log write.
 *
 * A manager's own checkout is not attributed (they are the customer there), but a
 * manual adjustment always is, even to their own balance.
 *
 * Scheduled work is never attributed. Action Scheduler's async queue runner is
 * a loopback request carrying the cookies of whichever manager loaded wp-admin,
 * so without this an expired hold or a subscription renewal would be logged as
 * that manager's doing.
 *
 * @param int    $user_id Customer the row belongs to.
 * @param string $type    Log type.
 * @return string 'actor:<id>', or '' when no staff member is involved.
 */
function sscp_log_actor_reference( $user_id, $type ) {
	if ( wp_doing_cron() || sscp_action_scheduler_executing() ) {
		return '';
	}

	$actor_id = get_current_user_id();

	if ( ! $actor_id || ! current_user_can( 'manage_woocommerce' ) ) {
		return '';
	}

	if ( 'admin' !== $type && absint( $user_id ) === $actor_id ) {
		return '';
	}

	return 'actor:' . $actor_id;
}

/**
 * Whether an Action Scheduler action is running in this request.
 *
 * Pass true or false to record an action starting or finishing; call with no
 * argument to read.
 *
 * @param bool|null $running Optional. Whether an action is starting (true) or has finished (false).
 * @return bool
 */
function sscp_action_scheduler_executing( $running = null ) {
	static $depth = 0;

	if ( true === $running ) {
		++$depth;
	} elseif ( false === $running ) {
		$depth = max( 0, $depth - 1 );
	}

	return $depth > 0;
}

/**
 * Record that an Action Scheduler action has started.
 *
 * Action Scheduler runs one action at a time, and an action it cancels as
 * corrupted fires neither of the "finished" hooks, so each action starts from a
 * clean count rather than inheriting one left behind.
 *
 * @return void
 */
function sscp_action_scheduler_begin() {
	while ( sscp_action_scheduler_executing() ) {
		sscp_action_scheduler_executing( false );
	}
	sscp_action_scheduler_executing( true );
}
add_action( 'action_scheduler_begin_execute', 'sscp_action_scheduler_begin' );
add_action( 'action_scheduler_canceled_corrupted_action', 'sscp_action_scheduler_end' );
add_action( 'action_scheduler_failed_validation', 'sscp_action_scheduler_end' );

/**
 * Record that an Action Scheduler action has finished or failed.
 *
 * @return void
 */
function sscp_action_scheduler_end() {
	sscp_action_scheduler_executing( false );
}
add_action( 'action_scheduler_after_execute', 'sscp_action_scheduler_end' );
add_action( 'action_scheduler_failed_execution', 'sscp_action_scheduler_end' );

/**
 * The staff member recorded against a log row, if any.
 *
 * @param object $log Log row.
 * @return int User ID, or 0.
 */
function sscp_log_actor_id( $log ) {
	$reference = isset( $log->reference ) ? (string) $log->reference : '';

	if ( 0 !== strpos( $reference, 'actor:' ) ) {
		return 0;
	}

	return absint( substr( $reference, 6 ) );
}

/**
 * Number of activity log entries for a user.
 *
 * @param int $user_id User ID.
 * @return int
 */
function sscp_count_user_log( $user_id ) {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Trusted internal table name; values are prepared.
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', sscp_log_table(), absint( $user_id ) ) );
}

/**
 * Retrieve activity log entries for a user.
 *
 * @param int $user_id User ID.
 * @param int $limit   Max rows.
 * @param int $offset  Offset.
 * @return array
 */
function sscp_get_user_log( $user_id, $limit = 20, $offset = 0 ) {
	global $wpdb;

	$user_id = absint( $user_id );
	$limit   = absint( $limit );
	$offset  = absint( $offset );
	$table   = sscp_log_table();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Trusted internal table name; values are prepared.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT * FROM %i WHERE user_id = %d ORDER BY id DESC LIMIT %d OFFSET %d",
			$table,
			$user_id,
			$limit,
			$offset
		)
	);

	return is_array( $rows ) ? $rows : array();
}

/* -------------------------------------------------------------------------
 * Credit vouchers
 * -------------------------------------------------------------------------
 * The voucher data layer now lives in includes/functions-vouchers.php, where
 * vouchers are implemented as native WooCommerce coupons.
 * ---------------------------------------------------------------------- */

/**
 * Total store credit available to a user (account balance + voucher credit, per settings).
 *
 * @param int $user_id User ID.
 * @return float
 */
function sscp_get_total_available_credit( $user_id ) {
	$total = 0.0;

	if ( sscp_account_credit_enabled() ) {
		$total += sscp_get_balance( $user_id );
	}
	if ( sscp_voucher_credit_enabled() ) {
		$total += sscp_get_total_voucher_credit( $user_id );
	}

	return round( $total, 4 );
}
