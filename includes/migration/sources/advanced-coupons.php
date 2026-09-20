<?php
/**
 * Migration source: Advanced Coupons for WooCommerce (Rymera) store credits.
 *
 * Verified against advanced-coupons-for-woocommerce-free 4.7.5 on WordPress.org:
 *   - Table `{prefix}acfw_store_credits` (Models/Store_Credits/Admin.php) with columns
 *     entry_id, user_id, entry_date, entry_type, entry_action, entry_amount (varchar),
 *     object_id, entry_note.
 *   - Balance (Models/Store_Credits/Calculate.php) = max( 0, SUM(entry_amount where
 *     entry_type = 'increase') - SUM(entry_amount where entry_type = 'decrease') ),
 *     cached in user meta `acfw_store_credit_balance`.
 *
 * @package RelyWP Store Credit for WooCommerce
 * @link https://wordpress.org/plugins/advanced-coupons-for-woocommerce-free/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Source definition.
 *
 * @return array
 */
function sscp_migration_source_advanced_coupons() {
	return array(
		'label'              => __( 'Advanced Coupons – Store Credits', 'relywp-store-credit-wallet' ),
		'kind'               => 'wallet',
		'plugin_files'       => array(
			'advanced-coupons-for-woocommerce-free/advanced-coupons-for-woocommerce-free.php',
			'advanced-coupons-for-woocommerce/advanced-coupons-for-woocommerce.php',
		),
		'is_active_callback' => function () {
			return class_exists( 'ACFWF' ) || class_exists( 'ACFWP' );
		},
		'link'               => 'https://wordpress.org/plugins/advanced-coupons-for-woocommerce-free/',
		'description'        => __( 'Advanced Coupons keeps a store credit ledger for each customer. Every credit and deduction is a row, and the balance is the running total.', 'relywp-store-credit-wallet' ),
		'supports'           => array( 'balance', 'history' ),
		'balance_callback'   => 'sscp_migrate_advanced_coupons_get_balance',
		'history_callback'   => 'sscp_migrate_advanced_coupons_get_transactions',
		'preview_callback'   => 'sscp_migrate_advanced_coupons_preview',
		'how'                => array(
			__( 'Each customer’s balance is calculated from the store credits ledger (increases minus decreases, never below zero), exactly as Advanced Coupons calculates it, and copied into their store credit account.', 'relywp-store-credit-wallet' ),
			__( 'Every ledger row is imported into the activity log, so customers keep their full history of credits and spends.', 'relywp-store-credit-wallet' ),
		),
		'notes'              => array(
			__( 'Customers with no store credit entries are left untouched.', 'relywp-store-credit-wallet' ),
			__( 'Advanced Coupons can stay active for its other coupon features. Just switch off its store credit feature after migrating so the same balance cannot be spent twice.', 'relywp-store-credit-wallet' ),
		),
	);
}

/**
 * The ledger table, or '' when it does not exist or lacks the expected columns.
 *
 * @return string
 */
function sscp_migrate_advanced_coupons_table() {
	global $wpdb;

	$table = $wpdb->prefix . 'acfw_store_credits';

	if ( ! sscp_migration_table_exists( $table ) ) {
		return '';
	}

	$columns = sscp_migration_table_columns( $table );

	foreach ( array( 'entry_id', 'user_id', 'entry_type', 'entry_amount' ) as $required ) {
		if ( ! in_array( $required, $columns, true ) ) {
			return '';
		}
	}

	return $table;
}

/**
 * Get a user's store credit balance from the ledger.
 *
 * @param int $user_id WordPress user ID.
 * @return float|null Null when the customer has no ledger rows.
 */
function sscp_migrate_advanced_coupons_get_balance( $user_id ) {
	global $wpdb;

	$user_id = absint( $user_id );
	$table   = sscp_migrate_advanced_coupons_table();

	if ( ! $user_id || ! $table ) {
		return null;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading an external plugin table.
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT COUNT(*) AS entries,
			        SUM(CASE WHEN entry_type = 'increase' THEN CAST(entry_amount AS DECIMAL(20,4)) ELSE 0 END) AS earned,
			        SUM(CASE WHEN entry_type = 'decrease' THEN CAST(entry_amount AS DECIMAL(20,4)) ELSE 0 END) AS used
			 FROM %i WHERE user_id = %d",
			$table,
			$user_id
		)
	);

	if ( ! $row || (int) $row->entries === 0 ) {
		return null;
	}

	return max( 0.0, round( (float) $row->earned - (float) $row->used, 4 ) );
}

/**
 * Preview totals.
 *
 * @return array
 */
function sscp_migrate_advanced_coupons_preview() {
	global $wpdb;

	$table = sscp_migrate_advanced_coupons_table();

	if ( ! $table ) {
		return array( 'customers' => 0, 'total' => 0.0 );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only preview of external plugin data.
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT COUNT(*) AS customers, SUM(balance) AS total FROM (
				SELECT user_id,
				       SUM(CASE WHEN entry_type = 'increase' THEN CAST(entry_amount AS DECIMAL(20,4)) ELSE 0 END)
				     - SUM(CASE WHEN entry_type = 'decrease' THEN CAST(entry_amount AS DECIMAL(20,4)) ELSE 0 END) AS balance
				FROM %i GROUP BY user_id HAVING balance > 0
			) AS balances",
			$table
		)
	);

	return array(
		'customers' => $row ? (int) $row->customers : 0,
		'total'     => $row ? (float) $row->total : 0.0,
	);
}

/**
 * Get a user's ledger rows, oldest first.
 *
 * @param int $user_id WordPress user ID.
 * @return array
 */
function sscp_migrate_advanced_coupons_get_transactions( $user_id ) {
	global $wpdb;

	$user_id = absint( $user_id );
	$table   = sscp_migrate_advanced_coupons_table();

	if ( ! $user_id || ! $table ) {
		return array();
	}

	$columns   = sscp_migration_table_columns( $table );
	$has_note  = in_array( 'entry_note', $columns, true );
	$has_date  = in_array( 'entry_date', $columns, true );
	$has_actn  = in_array( 'entry_action', $columns, true );

	$select = 'entry_id, entry_type, entry_amount'
		. ( $has_actn ? ', entry_action' : '' )
		. ( $has_note ? ', entry_note' : '' )
		. ( $has_date ? ', entry_date' : '' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Column list is built from verified schema names; reading an external plugin table.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$select} FROM %i WHERE user_id = %d ORDER BY entry_id ASC", $table, $user_id ) );

	if ( empty( $rows ) ) {
		return array();
	}

	$transactions = array();

	foreach ( $rows as $row ) {
		$amount = abs( (float) $row->entry_amount );
		$signed = ( 'decrease' === $row->entry_type ) ? -$amount : $amount;
		$note   = isset( $row->entry_note ) ? wp_strip_all_tags( (string) $row->entry_note ) : '';

		if ( '' === trim( $note ) && ! empty( $row->entry_action ) ) {
			// Turn the machine action slug into readable words ("admin_increase" -> "Admin increase").
			$note = ucfirst( str_replace( array( '_', '-' ), ' ', (string) $row->entry_action ) );
		}

		$transactions[] = array(
			'id'     => (int) $row->entry_id,
			'type'   => (string) $row->entry_type,
			'amount' => $signed,
			'note'   => $note,
			'date'   => isset( $row->entry_date ) ? (string) $row->entry_date : '',
		);
	}

	return $transactions;
}
