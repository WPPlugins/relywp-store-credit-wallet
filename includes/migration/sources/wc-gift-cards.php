<?php
/**
 * Migration source: WooCommerce Gift Cards (official, by Kestrel / SomewhereWarm).
 *
 * Verified against plugin version 2.7.4 (includes/class-wc-gc-install.php and
 * includes/db/class-wc-gc-gift-cards-db.php):
 *   - `{prefix}woocommerce_gc_cards`: id, code, order_id, order_item_id, recipient (email),
 *     redeemed_by (user ID, 0 = not redeemed), sender, sender_email, message,
 *     balance (INITIAL value), remaining (CURRENT value), template_id, create_date (unix),
 *     deliver_date, delivered, expire_date (unix, 0 = never), redeem_date, is_virtual ('on'/'off'),
 *     is_active ('on'/'off'), last_modify_date.
 *   - `{prefix}woocommerce_gc_activity`: id, type, user_id, user_email, object_id, gc_id,
 *     gc_code, amount, date (unix), note.
 *   - Activity types (wc-gc-functions.php): issued, redeemed, used, refunded,
 *     manually_refunded, refund_reversed.
 *   - The plugin's own "account balance" query (get_active_giftcards) uses
 *     is_active = 'on', redeemed_by = user, remaining > 0 and expire_date = 0 OR > now.
 *
 * @package RelyWP Store Credit for WooCommerce
 * @link https://woocommerce.com/products/gift-cards/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Source definition.
 *
 * @return array
 */
function sscp_migration_source_wc_gift_cards() {
	return array(
		'label'              => __( 'WooCommerce Gift Cards', 'relywp-store-credit-wallet' ),
		'kind'               => 'giftcards',
		'plugin_files'       => array( 'woocommerce-gift-cards/woocommerce-gift-cards.php' ),
		'is_active_callback' => function () {
			return class_exists( 'WC_Gift_Cards' ) || function_exists( 'WC_GC' );
		},
		'link'               => 'https://woocommerce.com/products/gift-cards/',
		'description'        => __( 'WooCommerce Gift Cards sells gift card codes that are emailed to a recipient. Customers can redeem a code to their account, and every use is recorded in an activity log.', 'relywp-store-credit-wallet' ),
		'supports'           => array( 'balance', 'vouchers', 'history' ),
		'items_callback'     => 'sscp_migrate_wc_gift_cards_get_items',
		'history_callback'   => 'sscp_migrate_wc_gift_cards_get_transactions',
		'preview_callback'   => 'sscp_migrate_wc_gift_cards_preview',
		'how'                => array(
			__( 'Active gift cards with remaining balance are matched to customers first by the account the card was redeemed to, then by the recipient email address.', 'relywp-store-credit-wallet' ),
			__( 'Import as vouchers to keep every code, its remaining balance and its expiry date. Or add the remaining balances together and apply the total to each customer’s account balance.', 'relywp-store-credit-wallet' ),
			__( 'Gift card activity recorded against the customer’s account (redemptions, uses and refunds) can be added to their activity log for reference.', 'relywp-store-credit-wallet' ),
		),
		'notes'              => array(
			__( 'Cards that are fully used, expired, deactivated, or sent to an email address without a customer account are skipped.', 'relywp-store-credit-wallet' ),
			__( 'Cards sent to a customer’s email but never redeemed are still imported for that customer, so the code stops working for anyone else once the source plugin is deactivated.', 'relywp-store-credit-wallet' ),
			__( 'The original gift cards are not edited or removed. Importing as vouchers creates new vouchers that keep the original code, unless that code is already in use as a coupon on this site, in which case a new code is generated and the original is noted on the voucher.', 'relywp-store-credit-wallet' ),
			__( 'Deactivate WooCommerce Gift Cards once the migration is complete so the same card cannot be used in both systems.', 'relywp-store-credit-wallet' ),
		),
	);
}

/**
 * The cards table, or '' when it does not exist or lacks the expected columns.
 *
 * @return string
 */
function sscp_migrate_wc_gift_cards_table() {
	global $wpdb;

	$table = $wpdb->prefix . 'woocommerce_gc_cards';

	if ( ! sscp_migration_table_exists( $table ) ) {
		return '';
	}

	$columns = sscp_migration_table_columns( $table );

	foreach ( array( 'id', 'code', 'remaining', 'balance', 'recipient', 'redeemed_by', 'expire_date', 'is_active' ) as $required ) {
		if ( ! in_array( $required, $columns, true ) ) {
			return '';
		}
	}

	return $table;
}

/**
 * The activity table, or '' when it does not exist.
 *
 * @return string
 */
function sscp_migrate_wc_gift_cards_activity_table() {
	global $wpdb;

	$table = $wpdb->prefix . 'woocommerce_gc_activity';

	return sscp_migration_table_exists( $table ) ? $table : '';
}

/**
 * Raw live card rows, optionally restricted to one owner.
 *
 * @param int    $user_id User ID to match on redeemed_by, or 0.
 * @param string $email   Lower-cased email to match on recipient, or ''.
 * @return array
 */
function sscp_migrate_wc_gift_cards_rows( $user_id = 0, $email = '' ) {
	global $wpdb;

	$table = sscp_migrate_wc_gift_cards_table();

	if ( ! $table ) {
		return array();
	}

	$sql    = "SELECT id, code, remaining, balance, recipient, redeemed_by, expire_date, create_date, message
	           FROM %i
	           WHERE is_active = 'on' AND remaining > 0 AND ( expire_date = 0 OR expire_date > %d )";
	$params = array( $table, time() );

	if ( $user_id || $email ) {
		$owner = array();

		if ( $user_id ) {
			$owner[]  = 'redeemed_by = %d';
			$params[] = absint( $user_id );
		}

		if ( $email ) {
			// Cards redeemed by someone else belong to that account, not to the recipient.
			$owner[]  = '( LOWER(recipient) = %s AND redeemed_by = 0 )';
			$params[] = $email;
		}

		$sql .= ' AND ( ' . implode( ' OR ', $owner ) . ' )';
	}

	$sql .= ' ORDER BY id ASC';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Query assembled from static fragments with placeholders.
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );

	return is_array( $rows ) ? $rows : array();
}

/**
 * A user's gift cards with remaining balance.
 *
 * @param int $user_id WordPress user ID.
 * @return array
 */
function sscp_migrate_wc_gift_cards_get_items( $user_id ) {
	$user_id = absint( $user_id );
	$email   = sscp_migration_user_email( $user_id );

	if ( ! $user_id ) {
		return array();
	}

	$items = array();

	foreach ( sscp_migrate_wc_gift_cards_rows( $user_id, $email ) as $row ) {
		$remaining = round( (float) $row->remaining, 4 );
		$initial   = round( (float) $row->balance, 4 );

		$items[] = array(
			'id'      => (int) $row->id,
			'code'    => (string) $row->code,
			'amount'  => $remaining,
			'initial' => $initial > 0 ? $initial : $remaining,
			'expires' => sscp_migration_mysql_date( (int) $row->expire_date ),
			'date'    => sscp_migration_mysql_date( (int) $row->create_date ),
			'note'    => wp_strip_all_tags( (string) $row->message ),
		);
	}

	return $items;
}

/**
 * Preview totals.
 *
 * @return array
 */
function sscp_migrate_wc_gift_cards_preview() {
	$preview = array( 'customers' => 0, 'total' => 0.0, 'items' => 0, 'unassigned' => 0 );
	$owners  = array();

	foreach ( sscp_migrate_wc_gift_cards_rows() as $row ) {
		$owner = '';

		if ( (int) $row->redeemed_by > 0 && get_userdata( (int) $row->redeemed_by ) ) {
			$owner = 'user:' . (int) $row->redeemed_by;
		} elseif ( (int) $row->redeemed_by === 0 && $row->recipient && email_exists( strtolower( $row->recipient ) ) ) {
			$owner = 'email:' . strtolower( $row->recipient );
		}

		if ( ! $owner ) {
			$preview['unassigned']++;
			continue;
		}

		$owners[ $owner ] = true;
		$preview['items']++;
		$preview['total'] += (float) $row->remaining;
	}

	$preview['customers'] = count( $owners );
	$preview['total']     = round( $preview['total'], 4 );

	return $preview;
}

/**
 * Gift card activity recorded against a user account, oldest first.
 *
 * @param int $user_id WordPress user ID.
 * @return array
 */
function sscp_migrate_wc_gift_cards_get_transactions( $user_id ) {
	global $wpdb;

	$user_id = absint( $user_id );
	$table   = sscp_migrate_wc_gift_cards_activity_table();

	if ( ! $user_id || ! $table ) {
		return array();
	}

	// 'issued' rows carry the purchaser's user ID, not the recipient's, so they
	// would show up as credit in the buyer's history. Only account-side activity
	// (redeem, use, refunds) is imported.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading an external plugin table.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT id, type, amount, gc_code, date, note FROM %i WHERE user_id = %d AND type <> 'issued' ORDER BY id ASC",
			$table,
			$user_id
		)
	);

	if ( empty( $rows ) ) {
		return array();
	}

	// Types that reduce the customer's available value.
	$debits = array( 'used', 'refund_reversed' );
	$labels = array(
		'issued'            => __( 'Gift card issued', 'relywp-store-credit-wallet' ),
		'redeemed'          => __( 'Gift card redeemed to account', 'relywp-store-credit-wallet' ),
		'used'              => __( 'Gift card used', 'relywp-store-credit-wallet' ),
		'refunded'          => __( 'Gift card credited', 'relywp-store-credit-wallet' ),
		'manually_refunded' => __( 'Gift card refunded', 'relywp-store-credit-wallet' ),
		'refund_reversed'   => __( 'Gift card refund reversed', 'relywp-store-credit-wallet' ),
	);

	$transactions = array();

	foreach ( $rows as $row ) {
		$type   = strtolower( (string) $row->type );
		$amount = abs( (float) $row->amount );

		/**
		 * Filter whether a WooCommerce Gift Cards activity type counts as a deduction.
		 *
		 * @param bool   $is_spend Whether the amount should be negative.
		 * @param string $type     Activity type.
		 * @param object $row      Raw activity row.
		 */
		$is_spend = (bool) apply_filters( 'sscp_migration_wc_gift_cards_is_spend', in_array( $type, $debits, true ), $type, $row );

		$note = wp_strip_all_tags( (string) $row->note );

		if ( '' === trim( $note ) ) {
			$note = isset( $labels[ $type ] ) ? $labels[ $type ] : ucfirst( str_replace( '_', ' ', $type ) );

			if ( ! empty( $row->gc_code ) ) {
				$note .= ' – ' . (string) $row->gc_code;
			}
		}

		$transactions[] = array(
			'id'     => (int) $row->id,
			'type'   => $type,
			'amount' => $is_spend ? -$amount : $amount,
			'note'   => $note,
			'date'   => sscp_migration_mysql_date( (int) $row->date ),
		);
	}

	return $transactions;
}
