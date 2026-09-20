<?php
/**
 * Migration source: YITH WooCommerce Gift Cards (free and premium).
 *
 * Verified against yith-woocommerce-gift-cards 4.37.0 on WordPress.org
 * (includes/class-yith-ywgc-gift-card.php, includes/functions.yith-ywgc.php):
 *   - Post type `gift_card` (YWGC_CUSTOM_POST_TYPE_NAME); the code is the post title.
 *   - Meta: `_ywgc_amount_total` (initial), `_ywgc_balance_total` (remaining),
 *     `_ywgc_recipient` (email), `_ywgc_expiration` (unix timestamp, 0 = never).
 *   - Card state lives in post_status: 'publish' = enabled; 'ywgc-dismissed',
 *     'ywgc-disabled', 'ywgc-code-not-valid' and 'ywgc-pre-printed' are not usable,
 *     so only published cards are read.
 *   - is_expired() is simply time() > expiration.
 *
 * @package RelyWP Store Credit for WooCommerce
 * @link https://wordpress.org/plugins/yith-woocommerce-gift-cards/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Source definition.
 *
 * @return array
 */
function sscp_migration_source_yith_gift_cards() {
	return array(
		'label'              => __( 'YITH WooCommerce Gift Cards', 'relywp-store-credit-wallet' ),
		'kind'               => 'giftcards',
		'plugin_files'       => array(
			'yith-woocommerce-gift-cards/init.php',
			'yith-woocommerce-gift-cards-premium/init.php',
		),
		'is_active_callback' => function () {
			return class_exists( 'YITH_YWGC' ) || class_exists( 'YITH_WooCommerce_Gift_Cards' ) || defined( 'YITH_YWGC_VERSION' );
		},
		'link'               => 'https://wordpress.org/plugins/yith-woocommerce-gift-cards/',
		'description'        => __( 'YITH Gift Cards sells gift card codes that are emailed to a recipient. Each card keeps its own remaining balance and optional expiry date.', 'relywp-store-credit-wallet' ),
		'supports'           => array( 'balance', 'vouchers' ),
		'items_callback'     => 'sscp_migrate_yith_gift_cards_get_items',
		'preview_callback'   => 'sscp_migrate_yith_gift_cards_preview',
		'how'                => array(
			__( 'Gift cards with remaining balance are matched to customers by the recipient email address.', 'relywp-store-credit-wallet' ),
			__( 'Import as vouchers to keep every code, its remaining balance and its expiry date. Or add the remaining balances together and apply the total to each customer’s account balance.', 'relywp-store-credit-wallet' ),
		),
		'notes'              => array(
			__( 'Cards that are fully used, expired, dismissed, disabled, or sent to an email address without a customer account are skipped.', 'relywp-store-credit-wallet' ),
			__( 'YITH does not keep a per-customer transaction ledger, so history is not imported. Card usage remains visible on the original orders.', 'relywp-store-credit-wallet' ),
			__( 'The original gift cards are not edited or removed. Importing as vouchers creates new vouchers that keep the original code, unless that code is already in use as a coupon on this site, in which case a new code is generated and the original is noted on the voucher.', 'relywp-store-credit-wallet' ),
			__( 'Deactivate YITH Gift Cards once the migration is complete so the same card cannot be used in both systems.', 'relywp-store-credit-wallet' ),
		),
	);
}

/**
 * Raw gift card rows, optionally limited to one recipient email.
 *
 * @param string $email Lower-cased recipient email, or '' for all cards.
 * @return array
 */
function sscp_migrate_yith_gift_cards_rows( $email = '' ) {
	global $wpdb;

	$sql = "SELECT p.ID, p.post_title, p.post_date_gmt,
	               bal.meta_value AS balance,
	               amt.meta_value AS initial,
	               LOWER(rcp.meta_value) AS recipient,
	               exp.meta_value AS expires
	        FROM {$wpdb->posts} p
	        LEFT JOIN {$wpdb->postmeta} bal ON bal.post_id = p.ID AND bal.meta_key = '_ywgc_balance_total'
	        LEFT JOIN {$wpdb->postmeta} amt ON amt.post_id = p.ID AND amt.meta_key = '_ywgc_amount_total'
	        LEFT JOIN {$wpdb->postmeta} rcp ON rcp.post_id = p.ID AND rcp.meta_key = '_ywgc_recipient'
	        LEFT JOIN {$wpdb->postmeta} exp ON exp.post_id = p.ID AND exp.meta_key = '_ywgc_expiration'
	        WHERE p.post_type = 'gift_card' AND p.post_status = 'publish'";

	if ( $email ) {
		$sql .= $wpdb->prepare( ' AND LOWER(rcp.meta_value) = %s', $email );
	}

	$sql .= ' ORDER BY p.ID ASC';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Static SQL with a prepared filter appended.
	$rows = $wpdb->get_results( $sql );

	return is_array( $rows ) ? $rows : array();
}

/**
 * Whether a raw row is a live card with remaining balance.
 *
 * @param object $row Raw row.
 * @return bool
 */
function sscp_migrate_yith_gift_cards_row_is_live( $row ) {
	if ( round( (float) $row->balance, 4 ) <= 0 ) {
		return false;
	}

	if ( sscp_migration_is_expired( sscp_migration_to_timestamp( $row->expires ) ) ) {
		return false;
	}

	return true;
}

/**
 * A user's gift cards with remaining balance.
 *
 * @param int $user_id WordPress user ID.
 * @return array
 */
function sscp_migrate_yith_gift_cards_get_items( $user_id ) {
	$email = sscp_migration_user_email( $user_id );

	if ( ! $email ) {
		return array();
	}

	$items = array();

	foreach ( sscp_migrate_yith_gift_cards_rows( $email ) as $row ) {
		if ( ! sscp_migrate_yith_gift_cards_row_is_live( $row ) ) {
			continue;
		}

		$balance = round( (float) $row->balance, 4 );
		$expires = sscp_migration_to_timestamp( $row->expires );

		$items[] = array(
			'id'      => (int) $row->ID,
			'code'    => (string) $row->post_title,
			'amount'  => $balance,
			'initial' => is_numeric( $row->initial ) ? round( (float) $row->initial, 4 ) : $balance,
			'expires' => sscp_migration_mysql_date( $expires ),
			'date'    => (string) $row->post_date_gmt,
			'note'    => '',
		);
	}

	return $items;
}

/**
 * Preview totals.
 *
 * @return array
 */
function sscp_migrate_yith_gift_cards_preview() {
	$preview = array( 'customers' => 0, 'total' => 0.0, 'items' => 0, 'unassigned' => 0 );
	$owners  = array();

	foreach ( sscp_migrate_yith_gift_cards_rows() as $row ) {
		if ( ! sscp_migrate_yith_gift_cards_row_is_live( $row ) ) {
			continue;
		}

		if ( ! $row->recipient || ! email_exists( $row->recipient ) ) {
			$preview['unassigned']++;
			continue;
		}

		$owners[ $row->recipient ] = true;
		$preview['items']++;
		$preview['total'] += (float) $row->balance;
	}

	$preview['customers'] = count( $owners );
	$preview['total']     = round( $preview['total'], 4 );

	return $preview;
}
