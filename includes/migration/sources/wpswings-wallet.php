<?php
/**
 * Migration source: Wallet System for WooCommerce (WP Swings, formerly MakeWebBetter).
 *
 * Verified against wallet-system-for-woocommerce trunk on WordPress.org:
 *   - Balance: user meta `wps_wallet` (public class reads/writes this key).
 *   - History: `{prefix}wps_wsfw_wallet_transaction` created by the activator with
 *     columns id, user_id, amount, currency, transaction_type, transaction_type_1,
 *     payment_method, transaction_id, note, date.
 *   - `transaction_type` holds a description sentence (run through htmlentities);
 *     `transaction_type_1` holds the word 'credit' or 'debit'.
 * Older MakeWebBetter builds used the `mwb_` prefix for both, so those are read too.
 *
 * @package RelyWP Store Credit for WooCommerce
 * @link https://wordpress.org/plugins/wallet-system-for-woocommerce/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Source definition.
 *
 * @return array
 */
function sscp_migration_source_wpswings_wallet() {
	return array(
		'label'              => __( 'Wallet System for WooCommerce (WP Swings)', 'relywp-store-credit-wallet' ),
		'kind'               => 'wallet',
		'plugin_files'       => array(
			'wallet-system-for-woocommerce/wallet-system-for-woocommerce.php',
			'wallet-system-for-woocommerce-pro/wallet-system-for-woocommerce-pro.php',
		),
		'is_active_callback' => function () {
			return class_exists( 'Wallet_System_For_Woocommerce' ) || defined( 'WALLET_SYSTEM_FOR_WOOCOMMERCE_VERSION' );
		},
		'link'               => 'https://wordpress.org/plugins/wallet-system-for-woocommerce/',
		'description'        => __( 'Wallet System gives each customer a digital wallet balance they can top up, transfer and spend at checkout, with a transaction log.', 'relywp-store-credit-wallet' ),
		'supports'           => array( 'balance', 'history' ),
		'balance_callback'   => 'sscp_migrate_wpswings_get_balance',
		'history_callback'   => 'sscp_migrate_wpswings_get_transactions',
		'preview_callback'   => 'sscp_migrate_wpswings_preview',
		'how'                => array(
			__( 'Each customer’s current wallet balance is read from their account and copied into their store credit account.', 'relywp-store-credit-wallet' ),
			__( 'Transaction history is read from the wallet transactions table. Credits become positive entries and debits become negative entries in the activity log, with the original description kept as the note.', 'relywp-store-credit-wallet' ),
		),
		'notes'              => array(
			__( 'Both the current WP Swings storage and the older MakeWebBetter storage are recognised automatically.', 'relywp-store-credit-wallet' ),
			__( 'Customers with no wallet balance are left untouched.', 'relywp-store-credit-wallet' ),
			__( 'Deactivate Wallet System once the migration is complete so the same balance cannot be spent twice.', 'relywp-store-credit-wallet' ),
		),
	);
}

/**
 * The user meta key holding the wallet balance on this site.
 *
 * @return string
 */
function sscp_migrate_wpswings_meta_key() {
	global $wpdb;
	static $key = null;

	if ( null !== $key ) {
		return $key;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off schema detection.
	$has_new = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = 'wps_wallet'" );

	$key = $has_new > 0 ? 'wps_wallet' : 'mwb_wallet';

	return $key;
}

/**
 * The wallet transactions table on this site, or '' when none exists.
 *
 * @return string
 */
function sscp_migrate_wpswings_table() {
	global $wpdb;

	foreach ( array( 'wps_wsfw_wallet_transaction', 'mwb_wsfw_wallet_transaction' ) as $suffix ) {
		$table = $wpdb->prefix . $suffix;

		if ( sscp_migration_table_exists( $table ) ) {
			return $table;
		}
	}

	return '';
}

/**
 * Get a user's wallet balance.
 *
 * @param int $user_id WordPress user ID.
 * @return float|null
 */
function sscp_migrate_wpswings_get_balance( $user_id ) {
	$user_id = absint( $user_id );

	if ( ! $user_id ) {
		return null;
	}

	$balance = sscp_migration_usermeta_balance( $user_id, 'wps_wallet' );

	if ( null === $balance ) {
		$balance = sscp_migration_usermeta_balance( $user_id, 'mwb_wallet' );
	}

	return $balance;
}

/**
 * Preview totals.
 *
 * @return array
 */
function sscp_migrate_wpswings_preview() {
	return sscp_migration_usermeta_preview( sscp_migrate_wpswings_meta_key() );
}

/**
 * Get a user's wallet transaction history, oldest first.
 *
 * @param int $user_id WordPress user ID.
 * @return array
 */
function sscp_migrate_wpswings_get_transactions( $user_id ) {
	global $wpdb;

	$user_id = absint( $user_id );
	$table   = sscp_migrate_wpswings_table();

	if ( ! $user_id || ! $table ) {
		return array();
	}

	$id_col     = sscp_migration_pick_column( $table, array( 'id', 'transaction_id' ) );
	$user_col   = sscp_migration_pick_column( $table, array( 'user_id' ) );
	$amount_col = sscp_migration_pick_column( $table, array( 'amount' ) );
	// transaction_type_1 is the credit/debit flag; transaction_type is a description.
	$flag_col   = sscp_migration_pick_column( $table, array( 'transaction_type_1', 'type' ) );
	$desc_col   = sscp_migration_pick_column( $table, array( 'transaction_type' ) );
	$note_col   = sscp_migration_pick_column( $table, array( 'note', 'details', 'description' ) );
	$date_col   = sscp_migration_pick_column( $table, array( 'date', 'created_at', 'transaction_date' ) );

	if ( ! $id_col || ! $user_col || ! $amount_col ) {
		return array();
	}

	$select = array( '%i AS id', '%i AS amount' );
	$params = array( $id_col, $amount_col );

	foreach ( array( 'flag' => $flag_col, 'description' => $desc_col, 'note' => $note_col, 'date' => $date_col ) as $alias => $column ) {
		if ( $column ) {
			$select[] = '%i AS ' . $alias;
			$params[] = $column;
		}
	}

	$params[] = $table;
	$params[] = $user_col;
	$params[] = $user_id;
	$params[] = $id_col;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Column identifiers are placeholders; reading an external plugin table.
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . implode( ', ', $select ) . ' FROM %i WHERE %i = %d ORDER BY %i ASC', $params ) );

	if ( empty( $rows ) ) {
		return array();
	}

	$transactions = array();

	foreach ( $rows as $row ) {
		$flag        = isset( $row->flag ) ? strtolower( trim( (string) $row->flag ) ) : '';
		$description = isset( $row->description ) ? html_entity_decode( wp_strip_all_tags( (string) $row->description ), ENT_QUOTES, 'UTF-8' ) : '';

		// Fall back to the description wording when the flag column is missing (very old builds).
		if ( '' === $flag ) {
			$flag = ( false !== stripos( $description, 'debit' ) ) ? 'debit' : 'credit';
		}

		$amount = abs( (float) $row->amount );
		$signed = ( 'debit' === $flag ) ? -$amount : $amount;

		$note = isset( $row->note ) ? html_entity_decode( wp_strip_all_tags( (string) $row->note ), ENT_QUOTES, 'UTF-8' ) : '';
		if ( '' === trim( $note ) ) {
			$note = $description;
		}

		$transactions[] = array(
			'id'     => (int) $row->id,
			'type'   => $flag,
			'amount' => $signed,
			'note'   => $note,
			'date'   => isset( $row->date ) ? (string) $row->date : '',
		);
	}

	return $transactions;
}
