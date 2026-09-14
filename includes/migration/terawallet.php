<?php
/**
 * Migration source helper: Wallet for WooCommerce (TeraWallet).
 *
 * Reads a user's wallet balance so it can be imported as store credit.
 *
 * @package RelyWP Store Credit for WooCommerce
 * @link https://wordpress.org/plugins/woo-wallet/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get a user's wallet data from TeraWallet (Wallet for WooCommerce).
 *
 * @param int $user_id WordPress user ID.
 * @return array|false {
 *     User wallet data, or false when unavailable.
 *
 *     @type int        $user_id Wallet owner ID.
 *     @type float|null $balance Current wallet balance, or null when unknown.
 * }
 */
function sscp_migrate_terawallet_get_user_data( $user_id ) {
	$user_id = absint( $user_id );

	if ( ! $user_id ) {
		return false;
	}

	$balance = null;

	// Preferred: the official API accessor returns the raw balance in 'edit' context.
	if ( function_exists( 'woo_wallet' ) ) {
		$wallet = woo_wallet();

		if ( $wallet && isset( $wallet->wallet ) && is_object( $wallet->wallet ) && method_exists( $wallet->wallet, 'get_wallet_balance' ) ) {
			$raw = $wallet->wallet->get_wallet_balance( $user_id, 'edit' );

			if ( is_numeric( $raw ) ) {
				$balance = (float) $raw;
			}
		}
	}

	// Fallback: TeraWallet caches the current balance in user meta.
	if ( null === $balance ) {
		$meta = get_user_meta( $user_id, '_current_woo_wallet_balance', true );

		if ( '' !== $meta && is_numeric( $meta ) ) {
			$balance = (float) $meta;
		}
	}

	if ( null === $balance ) {
		return false;
	}

	return array(
		'user_id' => $user_id,
		'balance' => $balance,
	);
}

/**
 * Get a user's TeraWallet transaction history, oldest first.
 *
 * Reads directly from the wallet transactions table (read-only) so the import
 * does not depend on TeraWallet's API signatures. Soft-deleted rows are skipped.
 *
 * @param int $user_id WordPress user ID.
 * @return array List of transactions, each with keys: id, type, amount, note, date.
 */
function sscp_migrate_terawallet_get_transactions( $user_id ) {
	global $wpdb;

	$user_id = absint( $user_id );

	if ( ! $user_id ) {
		return array();
	}

	$table   = $wpdb->base_prefix . 'woo_wallet_transactions';
	$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;

	// Confirm the wallet transactions table exists before querying. esc_like()
	// so the underscores in the name match literally rather than as LIKE
	// single-character wildcards.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema check for an external plugin table.
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

	if ( $exists !== $table ) {
		return array();
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading an external plugin table.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT transaction_id, type, amount, details, date FROM %i WHERE user_id = %d AND blog_id = %d AND deleted = 0 ORDER BY transaction_id ASC",
			$table,
			$user_id,
			$blog_id
		)
	);

	if ( empty( $rows ) || ! is_array( $rows ) ) {
		return array();
	}

	$transactions = array();

	foreach ( $rows as $row ) {
		$amount = abs( (float) $row->amount );
		$signed = ( isset( $row->type ) && 'debit' === $row->type ) ? -$amount : $amount;

		$transactions[] = array(
			'id'     => (int) $row->transaction_id,
			'type'   => isset( $row->type ) ? (string) $row->type : 'credit',
			'amount' => $signed,
			'note'   => isset( $row->details ) ? (string) $row->details : '',
			'date'   => isset( $row->date ) ? (string) $row->date : '',
		);
	}

	return $transactions;
}
