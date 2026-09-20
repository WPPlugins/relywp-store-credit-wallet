<?php
/**
 * Migration source: PW WooCommerce Gift Cards (Pimwick).
 *
 * Verified against pw-woocommerce-gift-cards 2.51 on WordPress.org (includes/pwgc-database.php,
 * includes/class-pw-gift-card.php, includes/pw-gift-cards-purchasing.php):
 *   - `{prefix}pimwick_gift_card`: pimwick_gift_card_id, number, active, create_date, expiration_date (DATE, NULL = never).
 *   - `{prefix}pimwick_gift_card_activity`: pimwick_gift_card_activity_id, pimwick_gift_card_id,
 *     user_id, activity_date, action, amount (signed), note, reference_activity_id.
 *   - Balance = SUM(activity.amount) for the card.
 *   - Cards are deliberately not tied to accounts (the vendor states this so guests can redeem).
 *     The only ownership signal is the purchase: the order line item stores the card number
 *     (`pw_gift_card_number`) and the recipient email(s) (`pw_gift_card_to`, comma-separated).
 *
 * @package RelyWP Store Credit for WooCommerce
 * @link https://wordpress.org/plugins/pw-woocommerce-gift-cards/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Source definition.
 *
 * @return array
 */
function sscp_migration_source_pw_gift_cards() {
	return array(
		'label'              => __( 'PW WooCommerce Gift Cards', 'relywp-store-credit-wallet' ),
		'kind'               => 'giftcards',
		'plugin_files'       => array(
			'pw-woocommerce-gift-cards/pw-gift-cards.php',
			'pw-gift-cards-pro/pw-gift-cards-pro.php',
			'pw-woocommerce-gift-cards-pro/pw-gift-cards-pro.php',
		),
		'is_active_callback' => function () {
			return class_exists( 'PW_Gift_Cards' ) || class_exists( 'PW_Gift_Card' ) || defined( 'PWGC_VERSION' );
		},
		'link'               => 'https://wordpress.org/plugins/pw-woocommerce-gift-cards/',
		'description'        => __( 'PW Gift Cards sells gift card numbers that are emailed to a recipient. Each card’s balance is tracked through an activity log of purchases, uses and adjustments.', 'relywp-store-credit-wallet' ),
		'supports'           => array( 'balance', 'vouchers', 'history' ),
		'items_callback'     => 'sscp_migrate_pw_gift_cards_get_items',
		'history_callback'   => 'sscp_migrate_pw_gift_cards_get_transactions',
		'preview_callback'   => 'sscp_migrate_pw_gift_cards_preview',
		'how'                => array(
			__( 'PW Gift Cards does not attach cards to accounts, so cards are matched to customers by the recipient email address entered when the card was purchased.', 'relywp-store-credit-wallet' ),
			__( 'Import as vouchers to keep every card number, its remaining balance and its expiry date. Or add the remaining balances together and apply the total to each customer’s account balance.', 'relywp-store-credit-wallet' ),
			__( 'The activity of each matched card (purchase, uses, adjustments) can be added to the customer’s activity log for reference.', 'relywp-store-credit-wallet' ),
		),
		'notes'              => array(
			__( 'Cards that are fully used, expired, deactivated, or whose recipient email does not belong to a customer account are skipped. The preview shows how many could not be matched.', 'relywp-store-credit-wallet' ),
			__( 'Cards created manually in the admin have no purchase and therefore no recipient, so they are not matched unless you supply the mapping with the sscp_migration_pw_gift_cards_user_numbers filter.', 'relywp-store-credit-wallet' ),
			__( 'The original gift cards are not edited or removed. Importing as vouchers creates new vouchers that keep the card number as the code, unless that number is already in use as a coupon on this site, in which case a new code is generated and the original is noted on the voucher.', 'relywp-store-credit-wallet' ),
			__( 'Deactivate PW Gift Cards once the migration is complete so the same card cannot be used in both systems.', 'relywp-store-credit-wallet' ),
		),
	);
}

/**
 * The cards table, or '' when it does not exist or lacks the expected columns.
 *
 * @return string
 */
function sscp_migrate_pw_gift_cards_table() {
	global $wpdb;

	$table = $wpdb->prefix . 'pimwick_gift_card';

	if ( ! sscp_migration_table_exists( $table ) ) {
		return '';
	}

	$columns = sscp_migration_table_columns( $table );

	foreach ( array( 'pimwick_gift_card_id', 'number', 'active' ) as $required ) {
		if ( ! in_array( $required, $columns, true ) ) {
			return '';
		}
	}

	return $table;
}

/**
 * The activity table, or '' when it does not exist or lacks the expected columns.
 *
 * @return string
 */
function sscp_migrate_pw_gift_cards_activity_table() {
	global $wpdb;

	$table = $wpdb->prefix . 'pimwick_gift_card_activity';

	if ( ! sscp_migration_table_exists( $table ) ) {
		return '';
	}

	$columns = sscp_migration_table_columns( $table );

	foreach ( array( 'pimwick_gift_card_activity_id', 'pimwick_gift_card_id', 'amount' ) as $required ) {
		if ( ! in_array( $required, $columns, true ) ) {
			return '';
		}
	}

	return $table;
}

/**
 * Card number => lower-cased recipient emails, from purchase order line items.
 *
 * @param string $email Optional lower-cased email to restrict to.
 * @return array number => array of emails.
 */
function sscp_migrate_pw_gift_cards_purchased_numbers( $email = '' ) {
	global $wpdb;
	static $all = null;

	if ( null === $all ) {
		$all   = array();
		$table = $wpdb->prefix . 'woocommerce_order_itemmeta';

		if ( sscp_migration_table_exists( $table ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading WooCommerce order item meta.
			$rows = $wpdb->get_results(
				"SELECT num.meta_value AS number, rcp.meta_value AS recipients
				 FROM {$table} num
				 INNER JOIN {$table} rcp ON rcp.order_item_id = num.order_item_id AND rcp.meta_key = 'pw_gift_card_to'
				 WHERE num.meta_key = 'pw_gift_card_number' AND num.meta_value <> '' AND rcp.meta_value <> ''"
			);

			foreach ( (array) $rows as $row ) {
				$number = strtolower( trim( (string) $row->number ) );
				$emails = array_filter( array_map( 'trim', explode( ',', strtolower( (string) $row->recipients ) ) ), 'is_email' );

				if ( $number && $emails ) {
					$all[ $number ] = array_values( array_unique( array_merge( isset( $all[ $number ] ) ? $all[ $number ] : array(), $emails ) ) );
				}
			}
		}
	}

	if ( '' === $email ) {
		return $all;
	}

	$mine = array();

	foreach ( $all as $number => $emails ) {
		if ( in_array( $email, $emails, true ) ) {
			$mine[ $number ] = $emails;
		}
	}

	return $mine;
}

/**
 * Card numbers considered owned by a customer.
 *
 * @param int $user_id WordPress user ID.
 * @return array Lower-cased card numbers.
 */
function sscp_migrate_pw_gift_cards_user_numbers( $user_id ) {
	$user_id = absint( $user_id );
	$email   = sscp_migration_user_email( $user_id );
	$numbers = $email ? array_keys( sscp_migrate_pw_gift_cards_purchased_numbers( $email ) ) : array();

	/**
	 * Filter the PW gift card numbers considered owned by a customer.
	 *
	 * @param array $numbers Lower-cased card numbers.
	 * @param int   $user_id User ID.
	 */
	$numbers = apply_filters( 'sscp_migration_pw_gift_cards_user_numbers', $numbers, $user_id );

	return array_values( array_unique( array_filter( array_map( 'strtolower', array_map( 'strval', (array) $numbers ) ) ) ) );
}

/**
 * Live card rows (with computed balance), optionally restricted to card numbers.
 *
 * @param array|null $numbers Lower-cased card numbers, or null for all cards.
 * @return array
 */
function sscp_migrate_pw_gift_cards_rows( $numbers = null ) {
	global $wpdb;

	$cards    = sscp_migrate_pw_gift_cards_table();
	$activity = sscp_migrate_pw_gift_cards_activity_table();

	if ( ! $cards || ! $activity ) {
		return array();
	}

	if ( is_array( $numbers ) && empty( $numbers ) ) {
		return array();
	}

	$has_create = in_array( 'create_date', sscp_migration_table_columns( $cards ), true );
	$has_expiry = in_array( 'expiration_date', sscp_migration_table_columns( $cards ), true );

	$sql = 'SELECT c.pimwick_gift_card_id AS id, c.number, c.active'
		. ( $has_create ? ', c.create_date' : '' )
		. ( $has_expiry ? ', c.expiration_date' : '' )
		. ', COALESCE(SUM(a.amount), 0) AS balance'
		. ', COALESCE(SUM(CASE WHEN a.amount > 0 THEN a.amount ELSE 0 END), 0) AS initial'
		. ' FROM %i c LEFT JOIN %i a ON a.pimwick_gift_card_id = c.pimwick_gift_card_id'
		. ' WHERE c.active = 1';
	$params = array( $cards, $activity );

	if ( $has_expiry ) {
		$sql .= ' AND ( c.expiration_date IS NULL OR c.expiration_date = %s OR c.expiration_date >= %s )';
		$params[] = '0000-00-00';
		$params[] = current_time( 'Y-m-d' );
	}

	if ( is_array( $numbers ) ) {
		$sql   .= ' AND LOWER(c.number) IN (' . implode( ',', array_fill( 0, count( $numbers ), '%s' ) ) . ')';
		$params = array_merge( $params, $numbers );
	}

	$sql .= ' GROUP BY c.pimwick_gift_card_id HAVING balance > 0 ORDER BY c.pimwick_gift_card_id ASC';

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
function sscp_migrate_pw_gift_cards_get_items( $user_id ) {
	$numbers = sscp_migrate_pw_gift_cards_user_numbers( $user_id );

	if ( empty( $numbers ) ) {
		return array();
	}

	$items = array();

	foreach ( sscp_migrate_pw_gift_cards_rows( $numbers ) as $row ) {
		$balance = round( (float) $row->balance, 4 );
		$initial = round( (float) $row->initial, 4 );

		$items[] = array(
			'id'      => (int) $row->id,
			'code'    => (string) $row->number,
			'amount'  => $balance,
			'initial' => $initial > 0 ? $initial : $balance,
			'expires' => isset( $row->expiration_date ) ? sscp_migration_mysql_date( sscp_migration_to_timestamp( $row->expiration_date ) ) : '',
			'date'    => isset( $row->create_date ) ? sscp_migration_mysql_date( sscp_migration_to_timestamp( $row->create_date ) ) : '',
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
function sscp_migrate_pw_gift_cards_preview() {
	$preview   = array( 'customers' => 0, 'total' => 0.0, 'items' => 0, 'unassigned' => 0 );
	$purchased = sscp_migrate_pw_gift_cards_purchased_numbers();
	$owners    = array();

	foreach ( sscp_migrate_pw_gift_cards_rows() as $row ) {
		$number = strtolower( (string) $row->number );
		$owner  = '';

		if ( isset( $purchased[ $number ] ) ) {
			foreach ( $purchased[ $number ] as $candidate ) {
				if ( email_exists( $candidate ) ) {
					$owner = 'email:' . $candidate;
					break;
				}
			}
		}

		if ( ! $owner ) {
			$preview['unassigned']++;
			continue;
		}

		$owners[ $owner ] = true;
		$preview['items']++;
		$preview['total'] += (float) $row->balance;
	}

	$preview['customers'] = count( $owners );
	$preview['total']     = round( $preview['total'], 4 );

	return $preview;
}

/**
 * Activity for a user's cards, oldest first.
 *
 * @param int $user_id WordPress user ID.
 * @return array
 */
function sscp_migrate_pw_gift_cards_get_transactions( $user_id ) {
	global $wpdb;

	$activity = sscp_migrate_pw_gift_cards_activity_table();
	$numbers  = sscp_migrate_pw_gift_cards_user_numbers( $user_id );

	if ( ! $activity || empty( $numbers ) ) {
		return array();
	}

	$card_ids = array();

	foreach ( sscp_migrate_pw_gift_cards_rows( $numbers ) as $row ) {
		$card_ids[ (int) $row->id ] = (string) $row->number;
	}

	if ( empty( $card_ids ) ) {
		return array();
	}

	$columns   = sscp_migration_table_columns( $activity );
	$date_col  = in_array( 'activity_date', $columns, true ) ? 'activity_date' : '';
	$select    = 'pimwick_gift_card_activity_id AS id, pimwick_gift_card_id AS card_id, amount'
		. ( in_array( 'action', $columns, true ) ? ', action' : '' )
		. ( in_array( 'note', $columns, true ) ? ', note' : '' )
		. ( $date_col ? ', ' . $date_col . ' AS activity_date' : '' );

	$params = array_merge( array( $activity ), array_keys( $card_ids ) );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Column list is built from verified schema names; reading an external plugin table.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$select} FROM %i WHERE pimwick_gift_card_id IN (" . implode( ',', array_fill( 0, count( $card_ids ), '%d' ) ) . ') ORDER BY pimwick_gift_card_activity_id ASC', $params ) );

	if ( empty( $rows ) ) {
		return array();
	}

	$transactions = array();

	foreach ( $rows as $row ) {
		$amount = round( (float) $row->amount, 4 );
		$note   = isset( $row->note ) ? wp_strip_all_tags( (string) $row->note ) : '';

		if ( '' === trim( $note ) ) {
			$action = isset( $row->action ) && '' !== $row->action ? ucfirst( str_replace( array( '_', '-' ), ' ', (string) $row->action ) ) : __( 'Gift card activity', 'relywp-store-credit-wallet' );
			$number = isset( $card_ids[ (int) $row->card_id ] ) ? $card_ids[ (int) $row->card_id ] : '';
			$note   = $number ? $action . ' – ' . $number : $action;
		}

		$transactions[] = array(
			'id'     => (int) $row->id,
			'type'   => isset( $row->action ) ? (string) $row->action : '',
			'amount' => $amount,
			'note'   => $note,
			'date'   => isset( $row->activity_date ) ? sscp_migration_mysql_date( sscp_migration_to_timestamp( $row->activity_date ) ) : '',
		);
	}

	return $transactions;
}
