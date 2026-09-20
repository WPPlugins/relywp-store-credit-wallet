<?php
/**
 * Migration source: Wallet for WooCommerce (TeraWallet).
 *
 * Balance: user meta `_current_woo_wallet_balance` (or the plugin API).
 * History: `{prefix}woo_wallet_transactions` table.
 *
 * @package RelyWP Store Credit for WooCommerce
 * @link https://wordpress.org/plugins/woo-wallet/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Source definition.
 *
 * @return array
 */
function sscp_migration_source_terawallet() {
	return array(
		'label'              => __( 'TeraWallet (Wallet for WooCommerce)', 'relywp-store-credit-wallet' ),
		'kind'               => 'wallet',
		'plugin_files'       => array( 'woo-wallet/woo-wallet.php' ),
		'is_active_callback' => function () {
			return function_exists( 'woo_wallet' ) || class_exists( 'WOO_Wallet' );
		},
		'link'               => 'https://wordpress.org/plugins/woo-wallet/',
		'description'        => __( 'TeraWallet gives each customer a single wallet balance that they top up and spend at checkout, with a full transaction log.', 'relywp-store-credit-wallet' ),
		'supports'           => array( 'balance', 'history' ),
		'balance_callback'   => 'sscp_migrate_terawallet_get_balance',
		'history_callback'   => 'sscp_migrate_terawallet_get_transactions',
		'preview_callback'   => 'sscp_migrate_terawallet_preview',
		'how'                => array(
			__( 'Each customer’s current wallet balance is read from TeraWallet and copied into their store credit account.', 'relywp-store-credit-wallet' ),
			__( 'Transaction history is read from TeraWallet’s transactions table. Credits become positive entries and debits become negative entries in the activity log.', 'relywp-store-credit-wallet' ),
		),
		'notes'              => array(
			__( 'Customers with no TeraWallet balance are left untouched.', 'relywp-store-credit-wallet' ),
			__( 'Deactivate TeraWallet once the migration is complete so the same balance cannot be spent twice.', 'relywp-store-credit-wallet' ),
		),
	);
}

/**
 * Get a user's TeraWallet balance.
 *
 * @param int $user_id WordPress user ID.
 * @return float|null Balance, or null when the customer has no wallet.
 */
function sscp_migrate_terawallet_get_balance( $user_id ) {
	$user_id = absint( $user_id );

	if ( ! $user_id ) {
		return null;
	}

	// The API returns 0.0 for customers who never had a wallet, which "replace"
	// mode would treat as a real zero and wipe their existing store credit. So
	// first establish that a wallet exists: a cached balance meta or ledger rows.
	$meta = sscp_migration_usermeta_balance( $user_id, '_current_woo_wallet_balance' );

	if ( null === $meta && ! sscp_migrate_terawallet_has_ledger_rows( $user_id ) ) {
		return null;
	}

	// Preferred: the official API accessor returns the raw balance in 'edit'
	// context, including any adjustments applied by TeraWallet add-ons.
	if ( function_exists( 'woo_wallet' ) ) {
		$wallet = woo_wallet();

		if ( $wallet && isset( $wallet->wallet ) && is_object( $wallet->wallet ) && method_exists( $wallet->wallet, 'get_wallet_balance' ) ) {
			$raw = $wallet->wallet->get_wallet_balance( $user_id, 'edit' );

			if ( is_numeric( $raw ) ) {
				return (float) $raw;
			}
		}
	}

	return $meta;
}

/**
 * Whether the customer has any live rows in the TeraWallet ledger.
 *
 * @param int $user_id WordPress user ID.
 * @return bool
 */
function sscp_migrate_terawallet_has_ledger_rows( $user_id ) {
	global $wpdb;

	$table = $wpdb->base_prefix . 'woo_wallet_transactions';

	if ( ! sscp_migration_table_exists( $table ) ) {
		return false;
	}

	$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading an external plugin table.
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND blog_id = %d AND deleted = 0', $table, absint( $user_id ), $blog_id ) ) > 0;
}

/**
 * Backwards compatible accessor kept for third-party code.
 *
 * @param int $user_id WordPress user ID.
 * @return array|false
 */
function sscp_migrate_terawallet_get_user_data( $user_id ) {
	$balance = sscp_migrate_terawallet_get_balance( $user_id );

	if ( null === $balance ) {
		return false;
	}

	return array(
		'user_id' => absint( $user_id ),
		'balance' => $balance,
	);
}

/**
 * Preview totals.
 *
 * @return array
 */
function sscp_migrate_terawallet_preview() {
	return sscp_migration_usermeta_preview( '_current_woo_wallet_balance' );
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

	if ( ! sscp_migration_table_exists( $table ) ) {
		return array();
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading an external plugin table.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT transaction_id, type, amount, details, date FROM %i WHERE user_id = %d AND blog_id = %d AND deleted = 0 ORDER BY transaction_id ASC',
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
