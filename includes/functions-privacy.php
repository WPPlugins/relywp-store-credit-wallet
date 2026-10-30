<?php
/**
 * Privacy: personal data exporter, eraser and suggested privacy policy text.
 *
 * Hooks the plugin into WordPress's Tools > Export Personal Data and Tools >
 * Erase Personal Data screens. A customer's store credit data lives in three
 * places: the `_sscp_balance` / `_sscp_cashback_debt` user meta, their rows in
 * the activity log table, and the credit vouchers (WooCommerce coupons) they own
 * or that are restricted to their email address.
 *
 * Unspent credit is money the store owes the customer, so by default the eraser
 * retains everything for a customer who still has a balance or a redeemable
 * voucher - the same way WooCommerce retains orders still in progress - and says
 * so in the erasure result. Once the balance is spent (or the merchant opts in
 * through the `sscp_privacy_erase_unspent_credit` filter) the history is
 * anonymised rather than deleted, so the store's credit totals and reports still
 * add up.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activity log rows processed per exporter/eraser page.
 *
 * @return int
 */
function sscp_privacy_batch_size() {
	return 250;
}

/**
 * Register the store credit personal data exporter.
 *
 * @param array $exporters Registered exporters.
 * @return array
 */
function sscp_privacy_register_exporter( $exporters ) {
	$exporters['relywp-store-credit'] = array(
		'exporter_friendly_name' => __( 'Store Credit', 'relywp-store-credit-wallet' ),
		'callback'               => 'sscp_privacy_exporter',
	);
	return $exporters;
}
add_filter( 'wp_privacy_personal_data_exporters', 'sscp_privacy_register_exporter' );

/**
 * Register the store credit personal data eraser.
 *
 * @param array $erasers Registered erasers.
 * @return array
 */
function sscp_privacy_register_eraser( $erasers ) {
	$erasers['relywp-store-credit'] = array(
		'eraser_friendly_name' => __( 'Store Credit', 'relywp-store-credit-wallet' ),
		'callback'             => 'sscp_privacy_eraser',
	);
	return $erasers;
}
add_filter( 'wp_privacy_personal_data_erasers', 'sscp_privacy_register_eraser' );

/**
 * Plain-text amount in the base currency, for export rows.
 *
 * Exports record what is stored, so the multi-currency display conversion used
 * everywhere else is skipped.
 *
 * @param float $amount Amount in the base currency.
 * @return string
 */
function sscp_privacy_format_amount( $amount ) {
	// wc_price() encodes the currency symbol as an entity (e.g. &#36;), which the
	// export and the eraser's admin messages would otherwise show literally.
	return html_entity_decode( wp_strip_all_tags( sscp_format_credit( (float) $amount, array(), false ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
}

/**
 * IDs of every credit voucher linked to a customer, in any status.
 *
 * A voucher is linked either by owner (`_sscp_user_id`) or, for a gift sent to
 * someone without an account, by the email address it is restricted to.
 *
 * @param int    $user_id User ID (0 when the email has no account).
 * @param string $email   Email address.
 * @return int[]
 */
function sscp_privacy_get_voucher_ids( $user_id, $email ) {
	$base = array(
		'post_type'              => 'shop_coupon',
		// Spent and cancelled vouchers are trashed, which 'any' would skip.
		'post_status'            => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
		'posts_per_page'         => -1,
		'fields'                 => 'ids',
		'no_found_rows'          => true,
		'update_post_term_cache' => false,
	);

	$ids = array();

	if ( $user_id ) {
		$ids = get_posts( array_merge( $base, array(
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query' => array(
				array(
					'key'   => '_sscp_user_id',
					'value' => $user_id,
				),
			),
		) ) );
	}

	if ( $email ) {
		// `customer_email` is a serialized array, so match the quoted address.
		$ids = array_merge( $ids, get_posts( array_merge( $base, array(
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query' => array(
				'relation' => 'AND',
				array(
					'key'   => '_sscp_credit_voucher',
					'value' => 'yes',
				),
				array(
					'key'     => 'customer_email',
					'value'   => '"' . strtolower( $email ) . '"',
					'compare' => 'LIKE',
				),
			),
		) ) ) );
	}

	return array_values( array_unique( array_map( 'absint', $ids ) ) );
}

/**
 * Export a customer's store credit data.
 *
 * Page 1 carries the balance summary and vouchers; every page carries one batch
 * of activity log rows.
 *
 * @param string $email_address Email address being exported.
 * @param int    $page          Page number, from 1.
 * @return array
 */
function sscp_privacy_exporter( $email_address, $page = 1 ) {
	global $wpdb;

	$page    = max( 1, absint( $page ) );
	$user    = get_user_by( 'email', $email_address );
	$user_id = $user ? (int) $user->ID : 0;
	$data    = array();

	if ( 1 === $page ) {
		if ( $user_id ) {
			$summary = array(
				array(
					'name'  => __( 'Account balance', 'relywp-store-credit-wallet' ),
					'value' => sscp_privacy_format_amount( sscp_get_balance_raw( $user_id ) ),
				),
				array(
					'name'  => __( 'Voucher credit remaining', 'relywp-store-credit-wallet' ),
					'value' => sscp_privacy_format_amount( sscp_get_total_voucher_credit( $user_id ) ),
				),
			);

			$debt = (float) get_user_meta( $user_id, '_sscp_cashback_debt', true );
			if ( $debt > 0 ) {
				$summary[] = array(
					'name'  => __( 'Cashback owed back to the store', 'relywp-store-credit-wallet' ),
					'value' => sscp_privacy_format_amount( $debt ),
				);
			}

			$data[] = array(
				'group_id'    => 'sscp-store-credit',
				'group_label' => __( 'Store Credit', 'relywp-store-credit-wallet' ),
				'item_id'     => 'sscp-store-credit-' . $user_id,
				'data'        => $summary,
			);
		}

		foreach ( sscp_privacy_get_voucher_ids( $user_id, $email_address ) as $voucher_id ) {
			$voucher = sscp_get_voucher( $voucher_id );
			if ( ! $voucher ) {
				continue;
			}

			$data[] = array(
				'group_id'    => 'sscp-store-credit-vouchers',
				'group_label' => __( 'Store Credit Vouchers', 'relywp-store-credit-wallet' ),
				'item_id'     => 'sscp-voucher-' . $voucher->id,
				'data'        => array(
					array(
						'name'  => __( 'Code', 'relywp-store-credit-wallet' ),
						'value' => $voucher->code,
					),
					array(
						'name'  => __( 'Initial amount', 'relywp-store-credit-wallet' ),
						'value' => sscp_privacy_format_amount( $voucher->initial_amount ),
					),
					array(
						'name'  => __( 'Remaining amount', 'relywp-store-credit-wallet' ),
						'value' => sscp_privacy_format_amount( $voucher->remaining_amount ),
					),
					array(
						'name'  => __( 'Status', 'relywp-store-credit-wallet' ),
						'value' => sscp_balance_check_status_meta( $voucher->status )['label'],
					),
					array(
						'name'  => __( 'Note', 'relywp-store-credit-wallet' ),
						'value' => $voucher->note,
					),
					array(
						'name'  => __( 'Created', 'relywp-store-credit-wallet' ),
						'value' => $voucher->date_created,
					),
					array(
						'name'  => __( 'Expires', 'relywp-store-credit-wallet' ),
						'value' => $voucher->date_expires ? $voucher->date_expires : __( 'Never', 'relywp-store-credit-wallet' ),
					),
				),
			);
		}
	}

	if ( ! $user_id ) {
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	$limit = sscp_privacy_batch_size();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; must not be cached.
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', sscp_log_table(), $user_id, $limit, ( $page - 1 ) * $limit ) );

	foreach ( (array) $rows as $row ) {
		$item = array(
			array(
				'name'  => __( 'Date', 'relywp-store-credit-wallet' ),
				'value' => $row->created_at,
			),
			array(
				'name'  => __( 'Type', 'relywp-store-credit-wallet' ),
				'value' => ucfirst( str_replace( '_', ' ', $row->type ) ),
			),
			array(
				'name'  => __( 'Amount', 'relywp-store-credit-wallet' ),
				'value' => sscp_privacy_format_amount( $row->amount ),
			),
			array(
				'name'  => __( 'Balance after', 'relywp-store-credit-wallet' ),
				'value' => sscp_privacy_format_amount( $row->balance_after ),
			),
		);

		if ( '' !== $row->note ) {
			$item[] = array(
				'name'  => __( 'Note', 'relywp-store-credit-wallet' ),
				'value' => $row->note,
			);
		}

		if ( (int) $row->order_id ) {
			$item[] = array(
				'name'  => __( 'Order ID', 'relywp-store-credit-wallet' ),
				'value' => (int) $row->order_id,
			);
		}

		$data[] = array(
			'group_id'    => 'sscp-store-credit-activity',
			'group_label' => __( 'Store Credit Activity', 'relywp-store-credit-wallet' ),
			'item_id'     => 'sscp-log-' . (int) $row->id,
			'data'        => $item,
		);
	}

	return array(
		'data' => $data,
		'done' => count( (array) $rows ) < $limit,
	);
}

/**
 * Erase (anonymise) a customer's store credit data.
 *
 * @param string $email_address Email address being erased.
 * @param int    $page          Page number, from 1.
 * @return array
 */
function sscp_privacy_eraser( $email_address, $page = 1 ) {
	global $wpdb;

	$page     = max( 1, absint( $page ) );
	$user     = get_user_by( 'email', $email_address );
	$user_id  = $user ? (int) $user->ID : 0;
	$email    = strtolower( (string) $email_address );
	$removed  = false;
	$retained = false;
	$messages = array();

	$balance = $user_id ? sscp_get_balance_raw( $user_id ) : 0.0;
	$voucher_ids = 1 === $page ? sscp_privacy_get_voucher_ids( $user_id, $email ) : array();

	$unspent_vouchers = array();
	foreach ( $voucher_ids as $voucher_id ) {
		$voucher = sscp_get_voucher( $voucher_id );
		if ( $voucher && 'active' === $voucher->status && (float) $voucher->remaining_amount > 0 ) {
			$unspent_vouchers[] = $voucher;
		}
	}

	$has_unspent = $balance > 0 || ! empty( $unspent_vouchers );
	$debt        = $user_id ? sscp_get_credit_debt( $user_id ) : 0.0;

	/**
	 * Filter whether a customer's unspent store credit is forfeited on erasure.
	 *
	 * By default a customer with an account balance or a redeemable voucher keeps
	 * all of their store credit data, as it is still owed to them, and so does a
	 * customer who still owes the store clawback debt. Return true to erase it
	 * anyway: the balance is cleared, redeemable vouchers are cancelled and any
	 * debt is written off.
	 *
	 * @param bool   $erase   Whether to erase unspent credit. Default false.
	 * @param int    $user_id User ID (0 when the email has no account).
	 * @param string $email   Email address being erased.
	 */
	$force = (bool) apply_filters( 'sscp_privacy_erase_unspent_credit', false, $user_id, $email );

	if ( $has_unspent && ! $force ) {
		$messages[] = sprintf(
			/* translators: 1: account balance, 2: number of vouchers */
			_n(
				'Store credit data retained: the customer still has an account balance of %1$s and %2$d redeemable voucher. Clear the balance and vouchers first to erase it.',
				'Store credit data retained: the customer still has an account balance of %1$s and %2$d redeemable vouchers. Clear the balance and vouchers first to erase it.',
				count( $unspent_vouchers ),
				'relywp-store-credit-wallet'
			),
			sscp_privacy_format_amount( $balance ),
			count( $unspent_vouchers )
		);

		return array(
			'items_removed'  => false,
			'items_retained' => true,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	if ( $debt > 0 && ! $force ) {
		return array(
			'items_removed'  => false,
			'items_retained' => true,
			'messages'       => array(
				sprintf(
					/* translators: %s: amount the customer owes */
					__( 'Store credit data retained: the customer still owes %s of store credit that was taken back after they had spent it.', 'relywp-store-credit-wallet' ),
					sscp_privacy_format_amount( $debt )
				),
			),
			'done'           => true,
		);
	}

	$table = sscp_log_table();

	// A forfeited balance goes through the ledger like any other deduction, so the
	// anonymised history still adds up to what customers hold.
	if ( 1 === $page && $user_id && $balance > 0 ) {
		sscp_credit_emails_suppressed( true );
		$taken = sscp_deduct_credit_capped( $user_id, $balance, 'admin', __( 'Store credit forfeited: personal data erased', 'relywp-store-credit-wallet' ) );
		sscp_credit_emails_suppressed( false );

		if ( $taken + 0.0001 < $balance ) {
			return sscp_privacy_eraser_busy_result();
		}
	}

	if ( 1 === $page ) {
		foreach ( $voucher_ids as $voucher_id ) {
			if ( sscp_privacy_anonymise_voucher( $voucher_id, $email ) ) {
				$removed = true;
			}
		}

		// Other customers' history can name this address (a gift sent to it, a
		// voucher transferred to it), so clear any note that contains it.
		if ( sscp_privacy_scrub_email_from_notes( $email ) ) {
			$removed = true;
		}

		if ( $has_unspent ) {
			$messages[] = __( 'Unspent store credit was forfeited and redeemable vouchers were cancelled.', 'relywp-store-credit-wallet' );
		}
	}

	if ( ! $user_id ) {
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	// The balance meta and the activity log are cleared together under the
	// balance lock. Credit added between the forfeit above and this point (a
	// cashback award, a refund) would otherwise be deleted without a log row, or
	// keep its balance while its history is anonymised.
	$lock_key = 'balance_' . $user_id;
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return sscp_privacy_eraser_busy_result();
	}
	$locked = ( 'locked' === $lock );

	// Debt is booked under the same lock, so a clawback that landed since the
	// check above is caught here rather than deleted with the meta below.
	wp_cache_delete( $user_id, 'user_meta' );
	if ( sscp_get_balance_raw( $user_id ) > 0.0001 || ( ! $force && sscp_get_credit_debt( $user_id ) > $debt + 0.0001 ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return sscp_privacy_eraser_busy_result();
	}

	if ( '' !== get_user_meta( $user_id, '_sscp_balance', true ) || '' !== get_user_meta( $user_id, '_sscp_cashback_debt', true ) ) {
		$removed = true;
	}
	delete_user_meta( $user_id, '_sscp_balance' );
	delete_user_meta( $user_id, '_sscp_cashback_debt' );

	if ( function_exists( 'sscp_fifo_delete_user_lots' ) ) {
		sscp_fifo_delete_user_lots( $user_id );
	}

	// Anonymise the customer's whole activity log in one statement, so an erasure
	// can never stop part-way with a history that no longer adds up. Amounts,
	// types, dates and order IDs are kept so store-wide totals and reports stay
	// accurate; the link to the customer and any free-text note or reference are
	// removed.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; must not be cached.
	$updated = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET user_id = 0, note = '', reference = '' WHERE user_id = %d", $table, $user_id ) );

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}

	if ( $updated > 0 ) {
		$removed = true;
	}

	/**
	 * Fires after a batch of a customer's store credit data has been erased.
	 *
	 * @param int    $user_id User ID.
	 * @param string $email   Email address.
	 * @param int    $page    Page number.
	 */
	do_action( 'sscp_privacy_erased', $user_id, $email, $page );

	return array(
		'items_removed'  => $removed,
		'items_retained' => false,
		'messages'       => $messages,
		'done'           => true,
	);
}

/**
 * Eraser result for a customer whose balance changed while being erased.
 *
 * @return array
 */
function sscp_privacy_eraser_busy_result() {
	return array(
		'items_removed'  => false,
		'items_retained' => true,
		'messages'       => array( __( 'Store credit data retained: the customer\'s balance is being changed by another request. Please run the erasure again.', 'relywp-store-credit-wallet' ) ),
		'done'           => true,
	);
}

/**
 * Clear every activity log note that contains an email address.
 *
 * SQL LIKE finds the candidates; a pattern check then skips notes where the
 * address is only part of a longer one (erasing ann@example.com must not clear
 * a note about joann@example.com).
 *
 * @param string $email Lowercased email address.
 * @return bool Whether any note was cleared.
 */
function sscp_privacy_scrub_email_from_notes( $email ) {
	global $wpdb;

	if ( ! is_email( $email ) ) {
		return false;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; must not be cached.
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, note FROM %i WHERE note LIKE %s', sscp_log_table(), '%' . $wpdb->esc_like( $email ) . '%' ) );

	$pattern = '/(?<![a-z0-9._%+\-])' . preg_quote( $email, '/' ) . '(?![a-z0-9\-]|\.[a-z0-9])/i';
	$ids     = array();
	foreach ( (array) $rows as $row ) {
		if ( preg_match( $pattern, (string) $row->note ) ) {
			$ids[] = (int) $row->id;
		}
	}

	if ( empty( $ids ) ) {
		return false;
	}

	$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; $placeholders is a list of %d placeholders.
	$wpdb->query( $wpdb->prepare( "UPDATE %i SET note = '' WHERE id IN ( {$placeholders} )", array_merge( array( sscp_log_table() ), $ids ) ) );

	return true;
}

/**
 * Detach a voucher from the customer being erased.
 *
 * A redeemable voucher only reaches here when unspent credit is being forfeited,
 * so it is cancelled first - removing its owner and email restriction would
 * otherwise leave it spendable by anyone holding the code.
 *
 * @param int    $voucher_id Voucher (coupon) ID.
 * @param string $email      Email address being erased.
 * @return bool Whether anything was changed.
 */
function sscp_privacy_anonymise_voucher( $voucher_id, $email ) {
	if ( ! class_exists( 'WC_Coupon' ) ) {
		return false;
	}

	$voucher = sscp_get_voucher( $voucher_id );
	if ( ! $voucher ) {
		return false;
	}

	if ( 'active' === $voucher->status && (float) $voucher->remaining_amount > 0 ) {
		sscp_update_voucher_status( $voucher_id, 'cancelled' );
	}

	$coupon = new WC_Coupon( $voucher_id );
	if ( ! $coupon->get_id() ) {
		return false;
	}

	$restrictions = array_values( array_filter(
		(array) $coupon->get_email_restrictions( 'edit' ),
		function ( $address ) use ( $email ) {
			return strtolower( (string) $address ) !== $email;
		}
	) );

	// The note is stored twice (meta and coupon description), and the voucher
	// falls back to the description when the meta is empty, so clear both.
	$coupon->set_email_restrictions( $restrictions );
	$coupon->set_description( __( 'Store credit voucher', 'relywp-store-credit-wallet' ) );
	$coupon->update_meta_data( '_sscp_user_id', 0 );
	$coupon->update_meta_data( '_sscp_note', '' );
	$coupon->save();

	sscp_flush_user_voucher_cache( (int) $voucher->user_id );

	return true;
}

/**
 * Add suggested privacy policy text under Settings > Privacy.
 */
function sscp_privacy_policy_content() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}

	$content = '<p class="privacy-policy-tutorial">'
		. esc_html__( 'This sample text describes the personal data the store credit plugin stores. Adjust it to match how your store uses store credit.', 'relywp-store-credit-wallet' )
		. '</p>'
		. '<h2>' . esc_html__( 'Store credit', 'relywp-store-credit-wallet' ) . '</h2>'
		. '<p>' . esc_html__( 'When you have store credit with us, we store your credit balance, the store credit vouchers issued to you, and a history of each change to your balance (for example top-ups, refunds, cashback, gifts and credit spent on orders), including the date, amount and related order.', 'relywp-store-credit-wallet' ) . '</p>'
		. '<p>' . esc_html__( 'If you gift store credit to someone, we store their name, email address and your message so we can deliver the gift.', 'relywp-store-credit-wallet' ) . '</p>'
		. '<p>' . esc_html__( 'We keep this information for as long as you have an unspent balance or voucher, as this credit is owed to you. When you ask us to erase your data, your balance history is anonymised: the amounts are kept for our accounting records but are no longer linked to you.', 'relywp-store-credit-wallet' ) . '</p>';

	wp_add_privacy_policy_content( __( 'RelyWP Store Credit', 'relywp-store-credit-wallet' ), wp_kses_post( $content ) );
}
add_action( 'admin_init', 'sscp_privacy_policy_content' );
