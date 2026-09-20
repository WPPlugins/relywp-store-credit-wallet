<?php
/**
 * Core helpers: settings getters, mode checks and formatting utilities.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get all store credit settings merged with defaults.
 *
 * @return array
 */
function sscp_get_options() {
	$defaults = sscp_settings_default();
	$saved    = get_option( 'sscp_options', array() );

	if ( ! is_array( $saved ) ) {
		$saved = array();
	}

	return array_merge( $defaults, $saved );
}

/**
 * Get a single setting value.
 *
 * @param string $key     Setting key.
 * @param mixed  $fallback Optional fallback if not set.
 * @return mixed
 */
function sscp_get_option( $key, $fallback = null ) {
	$options = sscp_get_options();

	if ( array_key_exists( $key, $options ) ) {
		return $options[ $key ];
	}

	return $fallback;
}

/**
 * Alias used in some contexts for readability.
 *
 * @param string $key Setting key.
 * @return mixed
 */
function sscp_get_single_option( $key ) {
	return sscp_get_option( $key );
}

/**
 * Update a single setting value.
 *
 * @param string $key   Setting key.
 * @param mixed  $value Value.
 * @return bool
 */
function sscp_update_single_option( $key, $value ) {
	$options         = get_option( 'sscp_options', array() );
	$options         = is_array( $options ) ? $options : array();
	$options[ $key ] = $value;
	return update_option( 'sscp_options', $options );
}

/**
 * Whether a checkbox-style option is enabled.
 *
 * @param string $key Setting key.
 * @return bool
 */
function sscp_option_enabled( $key ) {
	return ! empty( sscp_get_option( $key ) );
}

/* -------------------------------------------------------------------------
 * Mode helpers
 * ---------------------------------------------------------------------- */

/**
 * Whether account-based store credit is enabled.
 *
 * @return bool
 */
function sscp_account_credit_enabled() {
	return sscp_option_enabled( 'enable_account_credit' );
}

/**
 * Whether voucher (coupon) based store credit is enabled.
 *
 * @return bool
 */
function sscp_voucher_credit_enabled() {
	return sscp_option_enabled( 'enable_voucher_credit' );
}

/* -------------------------------------------------------------------------
 * Labels & formatting
 * ---------------------------------------------------------------------- */

/**
 * The configurable label for store credit (singular noun).
 *
 * @return string
 */
function sscp_credit_label() {
	$label = sscp_get_option( 'credit_label' );
	$label = $label ? $label : __( 'Store Credit', 'relywp-store-credit-wallet' );
	return apply_filters( 'sscp_credit_label', $label );
}

/**
 * Format a credit amount as a price using WooCommerce formatting.
 *
 * Store credit balances are stored in the shop's base currency. When a
 * currency switcher is active the amount is converted to, and displayed in,
 * the currency the customer is currently viewing. Pass $convert = false for
 * amounts that are already in the active currency (e.g. cart-derived values).
 *
 * @param float $amount  Amount in the base currency.
 * @param array $args    Optional wc_price args.
 * @param bool  $convert Whether to convert to the active currency. Default true.
 * @return string
 */
function sscp_format_credit( $amount, $args = array(), $convert = true ) {
	if ( $convert && sscp_mc_is_active() ) {
		$amount = sscp_mc_convert( $amount );
		if ( ! isset( $args['currency'] ) ) {
			$args['currency'] = sscp_mc_get_active_currency();
		}
	}

	if ( function_exists( 'wc_price' ) ) {
		return wc_price( $amount, $args );
	}
	return number_format_i18n( (float) $amount, 2 );
}

/**
 * Plain (unwrapped) formatted amount, no HTML.
 *
 * @param float $amount Amount.
 * @return string
 */
function sscp_format_credit_plain( $amount ) {
	return wp_strip_all_tags( sscp_format_credit( $amount ) );
}

/**
 * Format an amount for the value/min/max of an <input type="number">.
 *
 * Never use sscp_format_credit_plain() for this: it renders a human-readable
 * price, which carries the currency symbol (as an HTML entity) and, in many
 * locales, a comma decimal separator. Browsers reject such a string as a numeric
 * input value - the field renders empty and any max attribute is ignored - so a
 * bare dot-decimal number is required instead.
 *
 * @param float $amount Amount.
 * @return string
 */
function sscp_format_amount_input( $amount ) {
	return number_format( (float) $amount, 2, '.', '' );
}

/**
 * Whether the store credit system has any usable mode enabled.
 *
 * @return bool
 */
function sscp_is_enabled() {
	return sscp_account_credit_enabled() || sscp_voucher_credit_enabled();
}

/* -------------------------------------------------------------------------
 * Concurrency: advisory locks for money read-modify-write operations
 * -------------------------------------------------------------------------
 * Store credit balances and voucher balances are updated with a read, a
 * calculation and a write. Two concurrent requests (a double-click, two tabs, a
 * gateway firing duplicate callbacks) can otherwise both read the old value and
 * lose one another's update - a lost update or a double-spend. These helpers
 * wrap the critical section in a named MySQL advisory lock (GET_LOCK) so those
 * requests run one at a time. They degrade gracefully: if the database does not
 * support GET_LOCK the caller simply proceeds unlocked, exactly as before.
 * ---------------------------------------------------------------------- */

/**
 * Build a safe, per-site MySQL lock name for a logical key.
 *
 * GET_LOCK names are limited to 64 characters, so the key is hashed. It is
 * namespaced by database name and table prefix so sites sharing a database
 * server (or a multisite install) never contend on each other's locks.
 *
 * @param string $key Logical lock key.
 * @return string
 */
function sscp_lock_name( $key ) {
	global $wpdb;

	$namespace = ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix;

	return 'sscp_' . md5( $namespace . '|' . $key );
}

/**
 * Acquire a named advisory lock to serialise a critical section.
 *
 * @param string $key     Logical lock key (hashed/namespaced internally).
 * @param int    $timeout Seconds to wait for the lock. Default 8.
 * @return bool True when the lock was obtained; false if unavailable/unsupported.
 */
function sscp_acquire_lock( $key, $timeout = 8 ) {
	global $wpdb;

	$name = sscp_lock_name( $key );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock; not cacheable.
	$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, absint( $timeout ) ) );

	return '1' === (string) $got;
}

/**
 * Release a named advisory lock previously obtained with sscp_acquire_lock().
 *
 * @param string $key Logical lock key.
 * @return void
 */
function sscp_release_lock( $key ) {
	global $wpdb;

	$name = sscp_lock_name( $key );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock; not cacheable.
	$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
}

/**
 * Acquire a lock for a money-critical section, refusing to proceed unlocked
 * under real contention.
 *
 * sscp_acquire_lock() returns false for two very different situations: the host
 * has no GET_LOCK support (proceeding unlocked is the only option), and another
 * request holds the lock and did not finish within the timeout (proceeding
 * unlocked is exactly the race the lock exists to prevent). This helper
 * separates them so callers can degrade on the former and bail on the latter.
 *
 * @param string $key     Logical lock key.
 * @param int    $timeout Seconds to wait for the lock. Default 8.
 * @return string|false 'locked' when the lock is held (release it when done),
 *                      'unsupported' when GET_LOCK is unavailable (proceed
 *                      unlocked), false under genuine contention (do NOT
 *                      proceed - a concurrent request is mid-write).
 */
function sscp_acquire_lock_guarded( $key, $timeout = 8 ) {
	if ( sscp_acquire_lock( $key, $timeout ) ) {
		return 'locked';
	}

	if ( sscp_locks_supported() ) {
		/**
		 * Fires when a money-critical section was skipped because its lock was
		 * held by another request for the whole wait timeout.
		 *
		 * @param string $key Logical lock key.
		 */
		do_action( 'sscp_lock_contention', $key );

		return false;
	}

	return 'unsupported';
}

/**
 * Drop any request-local cached copy of an order before an in-lock re-read.
 *
 * An idempotency guard that re-reads order meta after acquiring a lock is only
 * as good as the storage it reads from: wc_get_order() serves the post/meta (or
 * HPOS order) caches primed by the pre-lock fast-path check, and nothing else
 * invalidates them, so without this the re-read returns exactly the stale state
 * the lock was taken to protect against.
 *
 * @param int $order_id Order ID.
 * @return void
 */
function sscp_refresh_order_cache( $order_id ) {
	$order_id = absint( $order_id );
	if ( ! $order_id ) {
		return;
	}

	// Legacy (posts table) order storage.
	clean_post_cache( $order_id );

	// HPOS order object cache.
	if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
		try {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
		} catch ( \Throwable $e ) {
			// Container/cache unavailable on this WooCommerce version; the
			// legacy cache clear above already covered non-HPOS stores.
			unset( $e );
		}
	}
}

/**
 * Whether the database supports advisory locks (GET_LOCK).
 *
 * Lets a caller tell genuine contention (locks work, but this one is currently held
 * by another request) apart from a host where GET_LOCK is unavailable and the code
 * must degrade to an unlocked path. A caller that must not proceed unlocked can then
 * skip only on real contention, without breaking on GET_LOCK-less hosts. Probed once
 * per request and cached.
 *
 * @return bool
 */
function sscp_locks_supported() {
	static $supported = null;

	if ( null !== $supported ) {
		return $supported;
	}

	global $wpdb;

	$name = sscp_lock_name( 'support_probe' );

	// GET_LOCK returns 1 when acquired, 0 on timeout, NULL on error/unsupported.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock probe; not cacheable.
	$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 0 ) );

	if ( '1' === (string) $got ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release probe lock.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		$supported = true;
	} else {
		// NULL means GET_LOCK is unavailable; 0 (a timeout) still means it is supported.
		$supported = ( null !== $got );
	}

	return $supported;
}
