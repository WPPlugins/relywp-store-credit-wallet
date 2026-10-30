<?php
/**
 * Uninstall routine for RelyWP Store Credit.
 *
 * Runs when the plugin is deleted from the WordPress admin, via the Freemius
 * SDK's `after_uninstall` action (Freemius does not permit a plugin-root
 * uninstall.php file, as it prevents the SDK's own uninstall handler running).
 * Removes the plugin's own private data: its options, custom log table, user
 * meta (including customer balances), and any scheduled events.
 *
 * Deliberately preserved:
 *  - Credit vouchers, which are stored as standard WooCommerce `shop_coupon`
 *    posts and may be referenced by existing orders.
 *  - The auto-created top-up / gift products, for the same reason.
 * These are shared WooCommerce entities, so they are left for WooCommerce to
 * manage rather than force-deleted here.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Remove the plugin's per-site data: options, log table, and scheduled events.
 */
function sscp_uninstall_cleanup_site() {
	global $wpdb;

	// Standalone options created by the plugin.
	$options = array(
		'sscp_options',
		'sscp_db_version',
		'sscp_topup_product_id',
		'sscp_gift_product_id',
		'sscp_giftcard_type_migrated',
		'sscp_earn_enabled_at',
		'sscp_fifo_active',
		'sscp_fifo_db_version',
		'sscp_fifo_apply_expiry_progress',
		'sscp_setup_wizard',
		'sscp_wcs_legacy_renewals_cleaned',
		// The Store Credit gateway's settings, persisted by WooCommerce itself
		// under woocommerce_{gateway_id}_settings.
		'woocommerce_sscp_store_credit_settings',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Cached admin analytics. delete_transient() rather than delete_option() so it
	// is also cleared when an external object cache is in use.
	delete_transient( 'sscp_admin_analytics_snapshot' );
	delete_transient( 'sscp_setup_wizard_redirect' );
	delete_transient( 'sscp_subs_daily_check_synced' );

	// Drop the custom tables (activity log + FIFO credit lots).
	foreach ( array( 'sscp_log', 'sscp_credit_lots' ) as $table_suffix ) {
		$table = $wpdb->prefix . $table_suffix;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping the plugin's own tables on uninstall; nothing to cache.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}

	// Clear any scheduled events (premium credit-expiry cron).
	wp_clear_scheduled_hook( 'sscp_daily_expiry_check' );

	// The credit-hold release is scheduled once per order, so every event carries
	// its own arguments. wp_clear_scheduled_hook() only matches argument-less
	// events, so wp_unschedule_hook() is needed to remove them all.
	wp_unschedule_hook( 'sscp_release_order_credit_hold' );
	wp_unschedule_hook( 'sscp_subs_release_renewal_credit' );

	// Cancel any queued Action Scheduler jobs in our group (FIFO sweeps/backfill).
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'sscp' );
	}

	// Bulk Credit run tokens are named per run, so they have to go by prefix. The
	// Bulk Credit screen purges them a day after each run; anything newer than that
	// is still here at uninstall.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup of dynamically named options.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'sscp_bulk_run_' ) . '%'
		)
	);
}

/**
 * Remove the plugin's user meta (includes customer balances).
 *
 * User meta is global on multisite, so this only needs to run once for the
 * whole network rather than per-site.
 */
function sscp_uninstall_cleanup_user_meta() {
	global $wpdb;

	$meta_keys = array(
		'_sscp_balance',
		'_sscp_cashback_debt',
		'sscp_hide_setup_guide',
		'sscp_user_settings_first_saved',
	);
	foreach ( $meta_keys as $meta_key ) {
		delete_metadata( 'user', 0, $meta_key, '', true );
	}

	// The migration "already imported" markers are per source plugin
	// (_sscp_migrated_add_<plugin>), so they have to be removed by prefix.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup of dynamically named meta keys.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
			$wpdb->esc_like( '_sscp_migrated_add_' ) . '%'
		)
	);
}

/**
 * Uninstall entry point, hooked to the Freemius `after_uninstall` action.
 */
function sscp_uninstall_cleanup() {
	sscp_uninstall_cleanup_user_meta();

	if ( is_multisite() ) {
		$site_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id );
			sscp_uninstall_cleanup_site();
			restore_current_blog();
		}
	} else {
		sscp_uninstall_cleanup_site();
	}
}
