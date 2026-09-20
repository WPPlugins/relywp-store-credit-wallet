<?php
/**
 * Migration source: Account Funds for WooCommerce (Kestrel, formerly WooCommerce).
 *
 * Two storage generations exist and both are supported:
 *
 *   - 3.x and earlier: the balance is the numeric user meta `account_funds`.
 *   - 4.0.0+ (verified against 4.0.8, src/Lifecycle/Database.php): balances live in
 *     `{prefix}wc_kestrel_store_credit_balances` (email, amount, currency) and a ledger in
 *     `{prefix}wc_kestrel_store_credit_transactions` (customer_id, customer_email, amount
 *     signed +/-, balance, status committed|voided|expired, event, note, created_at…).
 *     Legacy meta is migrated into the ledger on first use, and get_user_meta() for the
 *     legacy key is filtered to return the wallet balance, so the raw meta row is only
 *     meaningful for customers not yet migrated.
 *
 * @package RelyWP Store Credit for WooCommerce
 * @link https://woocommerce.com/products/account-funds/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Source definition.
 *
 * @return array
 */
function sscp_migration_source_account_funds() {
	$has_ledger = (bool) sscp_migrate_account_funds_transactions_table();

	$how = array(
		__( 'Each customer’s current funds balance is read from their account and copied into their store credit account.', 'relywp-store-credit-wallet' ),
	);
	$notes = array(
		__( 'Customers with no funds balance are left untouched.', 'relywp-store-credit-wallet' ),
		__( 'Deactivate Account Funds once the migration is complete so the same balance cannot be spent twice.', 'relywp-store-credit-wallet' ),
	);

	if ( $has_ledger ) {
		$how[]   = __( 'Account Funds 4.0+ keeps a transaction ledger. Committed entries are imported into the activity log; voided and expired entries are skipped.', 'relywp-store-credit-wallet' );
		$notes[] = __( 'Balances are read in your shop’s base currency. If Account Funds holds balances in other currencies for the same customer, those are not migrated.', 'relywp-store-credit-wallet' );
	} else {
		$notes[] = __( 'This version of Account Funds does not keep a transaction ledger, so past deposits and spends cannot be imported as history. They remain visible on the original orders.', 'relywp-store-credit-wallet' );
	}

	return array(
		'label'              => __( 'WooCommerce Account Funds', 'relywp-store-credit-wallet' ),
		'kind'               => 'wallet',
		'plugin_files'       => array( 'woocommerce-account-funds/woocommerce-account-funds.php' ),
		'is_active_callback' => function () {
			return class_exists( 'WC_Account_Funds' ) || class_exists( '\\Kestrel\\Account_Funds' ) || class_exists( '\\Kestrel\\Account_Funds\\Plugin' );
		},
		'link'               => 'https://woocommerce.com/products/account-funds/',
		'description'        => __( 'Account Funds lets customers deposit money into their account and spend it at checkout. Each customer has a single funds balance.', 'relywp-store-credit-wallet' ),
		'supports'           => $has_ledger ? array( 'balance', 'history' ) : array( 'balance' ),
		'balance_callback'   => 'sscp_migrate_account_funds_get_balance',
		'history_callback'   => $has_ledger ? 'sscp_migrate_account_funds_get_transactions' : null,
		'preview_callback'   => 'sscp_migrate_account_funds_preview',
		'how'                => $how,
		'notes'              => $notes,
	);
}

/**
 * The 4.x balances table, or '' when absent.
 *
 * @return string
 */
function sscp_migrate_account_funds_balances_table() {
	global $wpdb;

	$table = $wpdb->prefix . 'wc_kestrel_store_credit_balances';

	return sscp_migration_table_exists( $table ) ? $table : '';
}

/**
 * The 4.x transactions table, or '' when absent.
 *
 * @return string
 */
function sscp_migrate_account_funds_transactions_table() {
	global $wpdb;

	$table = $wpdb->prefix . 'wc_kestrel_store_credit_transactions';

	return sscp_migration_table_exists( $table ) ? $table : '';
}

/**
 * Shop base currency code.
 *
 * @return string
 */
function sscp_migrate_account_funds_currency() {
	return function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
}

/**
 * Raw legacy `account_funds` meta value, bypassing the 4.x get_user_meta filter.
 *
 * @param int $user_id User ID.
 * @return float|null
 */
function sscp_migrate_account_funds_raw_legacy_meta( $user_id ) {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must bypass the plugin's meta filter.
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = 'account_funds' LIMIT 1", absint( $user_id ) ) );

	return ( null !== $value && '' !== $value && is_numeric( $value ) ) ? (float) $value : null;
}

/**
 * Get a user's Account Funds balance.
 *
 * @param int $user_id WordPress user ID.
 * @return float|null
 */
function sscp_migrate_account_funds_get_balance( $user_id ) {
	global $wpdb;

	$user_id = absint( $user_id );

	if ( ! $user_id ) {
		return null;
	}

	$balances = sscp_migrate_account_funds_balances_table();

	if ( $balances ) {
		$email = sscp_migration_user_email( $user_id );

		if ( $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading an external plugin table.
			$amount = $wpdb->get_var( $wpdb->prepare( 'SELECT amount FROM %i WHERE LOWER(email) = %s AND currency = %s LIMIT 1', $balances, $email, sscp_migrate_account_funds_currency() ) );

			if ( null !== $amount && is_numeric( $amount ) ) {
				return (float) $amount;
			}
		}

		// Not yet migrated by the plugin: the legacy meta row still holds the truth.
		return sscp_migrate_account_funds_raw_legacy_meta( $user_id );
	}

	// 3.x: read the meta row directly. The plugin's accessor returns 0 for
	// customers who never had funds, which "replace" mode would treat as a real
	// zero and wipe their existing store credit; a missing meta row means "no
	// wallet" and is skipped instead.
	return sscp_migration_usermeta_balance( $user_id, 'account_funds' );
}

/**
 * Preview totals.
 *
 * @return array
 */
function sscp_migrate_account_funds_preview() {
	global $wpdb;

	$balances = sscp_migrate_account_funds_balances_table();

	if ( ! $balances ) {
		return sscp_migration_usermeta_preview( 'account_funds' );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only preview of external plugin data.
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT COUNT(*) AS customers, SUM(b.amount) AS total
			 FROM %i b
			 INNER JOIN {$wpdb->users} u ON LOWER(u.user_email) = LOWER(b.email)
			 WHERE b.amount > 0 AND b.currency = %s",
			$balances,
			sscp_migrate_account_funds_currency()
		)
	);

	$preview = array(
		'customers' => $row ? (int) $row->customers : 0,
		'total'     => $row ? (float) $row->total : 0.0,
	);

	// Customers the plugin has not migrated yet still hold legacy meta only.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only preview.
	$legacy = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT COUNT(*) AS customers, SUM(CAST(m.meta_value AS DECIMAL(20,4))) AS total
			 FROM {$wpdb->usermeta} m
			 INNER JOIN {$wpdb->users} u ON u.ID = m.user_id
			 LEFT JOIN %i b ON LOWER(b.email) = LOWER(u.user_email) AND b.currency = %s
			 WHERE m.meta_key = 'account_funds' AND m.meta_value <> '' AND CAST(m.meta_value AS DECIMAL(20,4)) > 0
			   AND b.email IS NULL
			   AND NOT EXISTS ( SELECT 1 FROM {$wpdb->usermeta} f WHERE f.user_id = m.user_id AND f.meta_key = 'account_funds_migrated_on' )",
			$balances,
			sscp_migrate_account_funds_currency()
		)
	);

	if ( $legacy ) {
		$preview['customers'] += (int) $legacy->customers;
		$preview['total']     += (float) $legacy->total;
	}

	$preview['total'] = round( $preview['total'], 4 );

	return $preview;
}

/**
 * Committed ledger entries for a user (4.x only), oldest first.
 *
 * @param int $user_id WordPress user ID.
 * @return array
 */
function sscp_migrate_account_funds_get_transactions( $user_id ) {
	global $wpdb;

	$user_id = absint( $user_id );
	$table   = sscp_migrate_account_funds_transactions_table();
	$email   = sscp_migration_user_email( $user_id );

	if ( ! $user_id || ! $table ) {
		return array();
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading an external plugin table.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT id, amount, event, note, created_at FROM %i
			 WHERE status = 'committed' AND currency = %s AND ( customer_id = %d OR LOWER(customer_email) = %s )
			 ORDER BY id ASC",
			$table,
			sscp_migrate_account_funds_currency(),
			$user_id,
			$email
		)
	);

	if ( empty( $rows ) ) {
		return array();
	}

	$transactions = array();

	foreach ( $rows as $row ) {
		$note = wp_strip_all_tags( (string) $row->note );

		if ( '' === trim( $note ) && ! empty( $row->event ) ) {
			$note = ucfirst( str_replace( array( '_', '-' ), ' ', (string) $row->event ) );
		}

		$transactions[] = array(
			'id'     => (int) $row->id,
			'type'   => ( (float) $row->amount < 0 ) ? 'debit' : 'credit',
			'amount' => round( (float) $row->amount, 4 ),
			'note'   => $note,
			'date'   => (string) $row->created_at,
		);
	}

	return $transactions;
}
