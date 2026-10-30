<?php
/**
 * Admin: CSV export for Customers, Activity log and Reports.
 *
 * Each export is a nonce-protected link handled on admin_init that streams a
 * CSV download and exits. Exports honour the filters active on the page they
 * are triggered from (search / credit filter / type / date range).
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The export types this module can produce, mapped to their handler callbacks.
 *
 * @return array
 */
function sscp_export_types() {
	return array(
		'customers' => 'sscp_export_customers_csv',
		'activity'  => 'sscp_export_activity_csv',
		'reports'   => 'sscp_export_reports_csv',
	);
}

/**
 * Build a nonce-protected CSV export URL for the given type.
 *
 * @param string $type  Export type (customers|activity|reports).
 * @param array  $extra Extra query args to carry the current filters through.
 * @return string
 */
function sscp_export_url( $type, $extra = array() ) {
	// add_query_arg() does not encode values, so a search like "Tom & Jerry"
	// would split at the ampersand and break the filter on export.
	$args = array_merge(
		array_map( 'rawurlencode', $extra ),
		array( 'sscp_export' => $type )
	);

	return wp_nonce_url( add_query_arg( $args, admin_url( 'admin.php' ) ), 'sscp_export_' . $type );
}

/**
 * Render a standard "Export CSV" button that links to an export URL.
 *
 * @param string $type  Export type.
 * @param array  $extra Extra query args (current filters).
 * @param string $label Optional button label.
 */
function sscp_render_export_button( $type, $extra = array(), $label = '' ) {
	$label = $label ? $label : __( 'Export CSV', 'relywp-store-credit-wallet' );
	printf(
		'<a href="%s" class="button sscp-export-button">%s</a>',
		esc_url( sscp_export_url( $type, $extra ) ),
		esc_html( $label )
	);
}

/**
 * Dispatch a CSV export request.
 */
function sscp_handle_csv_export() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified below once the type is known.
	if ( ! isset( $_GET['sscp_export'] ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	$type     = sanitize_key( wp_unslash( $_GET['sscp_export'] ) );
	$handlers = sscp_export_types();

	if ( ! isset( $handlers[ $type ] ) ) {
		return;
	}

	check_admin_referer( 'sscp_export_' . $type );

	call_user_func( $handlers[ $type ] );
	exit;
}
add_action( 'admin_init', 'sscp_handle_csv_export' );

/* -------------------------------------------------------------------------
 * CSV helpers
 * ---------------------------------------------------------------------- */

/**
 * Send the HTTP headers that begin a CSV file download.
 *
 * @param string $filename Download filename.
 */
function sscp_stream_csv_headers( $filename ) {
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename=' . sanitize_file_name( $filename ) );
}

/**
 * Neutralise CSV formula injection for a single cell value.
 *
 * A leading =, +, -, @ (or control char) can be interpreted as a formula by
 * spreadsheet software, so such values are prefixed with a single quote.
 *
 * @param mixed $value Cell value.
 * @return string
 */
function sscp_csv_cell( $value ) {
	$value = (string) $value;

	// A plain number is data, not a formula: quoting it would turn every
	// negative amount (e.g. -5.00) into text in the spreadsheet.
	if ( preg_match( '/^-?\d+(\.\d+)?$/', $value ) ) {
		return $value;
	}

	if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
		$value = "'" . $value;
	}

	return $value;
}

/**
 * Format a credit amount as a plain, locale-neutral number for a CSV cell.
 *
 * @param float $amount Amount.
 * @return string
 */
function sscp_export_amount( $amount ) {
	return number_format( (float) $amount, 2, '.', '' );
}

/**
 * Write one row to the output CSV stream, sanitising every cell.
 *
 * @param resource $handle Output stream.
 * @param array    $row    Row values.
 */
function sscp_csv_write_row( $handle, $row ) {
	fputcsv( $handle, array_map( 'sscp_csv_cell', $row ) );
}

/* -------------------------------------------------------------------------
 * Customers export
 * ---------------------------------------------------------------------- */

/**
 * Stream the Customers list as CSV, honouring the active search / credit filter.
 */
function sscp_export_customers_csv() {
	global $wpdb;

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Export nonce verified by dispatcher.
	$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	$filter = isset( $_GET['credit_filter'] ) ? sanitize_key( wp_unslash( $_GET['credit_filter'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	$conds  = array();
	$params = array( $wpdb->usermeta, '_sscp_balance' );
	$join   = ' LEFT JOIN %i pm ON u.ID = pm.user_id AND pm.meta_key = %s';

	if ( '' !== $search ) {
		$like    = '%' . $wpdb->esc_like( $search ) . '%';
		$conds[] = ' AND (u.user_login LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s)';
		$params  = array_merge( $params, array( $like, $like, $like ) );
	}

	if ( 'has_credit' === $filter ) {
		$conds[] = ' AND CAST(COALESCE(pm.meta_value, 0) AS DECIMAL(20,4)) > 0';
	} elseif ( 'no_credit' === $filter ) {
		$conds[] = ' AND (pm.meta_value IS NULL OR CAST(pm.meta_value AS DECIMAL(20,4)) <= 0)';
	}

	$where = implode( '', $conds );

	/**
	 * Filter the maximum number of customers a single CSV export will include.
	 *
	 * Each row costs a user lookup plus a voucher query, so an unbounded export on a
	 * large store would exhaust the request's time limit and return a truncated file
	 * with no indication that anything was missing. The cap is applied in
	 * highest-balance-first order and reported in the CSV when it bites.
	 *
	 * @param int $limit Maximum rows.
	 */
	$limit = (int) apply_filters( 'sscp_export_customers_limit', 5000 );
	$limit = $limit > 0 ? $limit : 5000;

	// Fetch one extra row so we can tell a full export from a truncated one.
	$sql = ' SELECT u.ID FROM %i u' . $join . ' WHERE 1=1' . $where . ' ORDER BY CAST(COALESCE(pm.meta_value, 0) AS DECIMAL(20,4)) DESC LIMIT %d';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared inline; tables via %i; custom join.
	$ids = $wpdb->get_col( $wpdb->prepare( $sql, ...array_merge( array( $wpdb->users ), $params, array( $limit + 1 ) ) ) );

	$truncated = count( (array) $ids ) > $limit;
	if ( $truncated ) {
		$ids = array_slice( (array) $ids, 0, $limit );
	}

	sscp_stream_csv_headers( 'store-credit-customers-' . gmdate( 'Y-m-d' ) . '.csv' );
	$out = fopen( 'php://output', 'w' );

	sscp_csv_write_row( $out, array(
		__( 'Customer', 'relywp-store-credit-wallet' ),
		__( 'Email', 'relywp-store-credit-wallet' ),
		__( 'Username', 'relywp-store-credit-wallet' ),
		__( 'Account Credit', 'relywp-store-credit-wallet' ),
		__( 'Voucher Credit', 'relywp-store-credit-wallet' ),
		__( 'Total Available', 'relywp-store-credit-wallet' ),
		__( 'Total Earned', 'relywp-store-credit-wallet' ),
		__( 'Total Redeemed', 'relywp-store-credit-wallet' ),
		__( 'Active Vouchers', 'relywp-store-credit-wallet' ),
		__( 'Registered', 'relywp-store-credit-wallet' ),
	) );

	// Voucher figures are loaded a chunk of customers at a time rather than per row:
	// asking per customer runs a full per-customer voucher load, which is the bulk of
	// the work in a large export. The chunk size keeps the working set bounded.
	foreach ( array_chunk( (array) $ids, 100 ) as $chunk ) {
		$chunk          = array_map( 'intval', $chunk );
		$voucher_totals = sscp_get_users_active_voucher_totals( $chunk );

		foreach ( $chunk as $uid ) {
			$user = get_userdata( $uid );
			if ( ! $user ) {
				continue;
			}

			$totals   = sscp_get_user_credit_totals( $uid );
			$vouchers = isset( $voucher_totals[ $uid ] )
				? $voucher_totals[ $uid ]
				: array(
					'total' => 0.0,
					'count' => 0,
				);

			// Mirrors sscp_get_total_available_credit(), which counts each side only
			// while that credit type is enabled.
			$available  = sscp_account_credit_enabled() ? sscp_get_balance( $uid ) : 0.0;
			$available += sscp_voucher_credit_enabled() ? (float) $vouchers['total'] : 0.0;

			sscp_csv_write_row( $out, array(
				$user->display_name,
				$user->user_email,
				$user->user_login,
				sscp_export_amount( sscp_get_balance( $uid ) ),
				sscp_export_amount( $vouchers['total'] ),
				sscp_export_amount( round( $available, 4 ) ),
				sscp_export_amount( $totals['earned'] ),
				sscp_export_amount( $totals['redeemed'] ),
				(int) $vouchers['count'],
				$user->user_registered ? mysql2date( 'Y-m-d', $user->user_registered ) : '',
			) );
		}

		// Vouchers are cached for the request; release each chunk as we go so a large
		// export does not accumulate every coupon in memory.
		sscp_flush_user_voucher_cache();
	}

	// Say so explicitly rather than handing back a silently short file.
	if ( $truncated ) {
		sscp_csv_write_row( $out, array() );
		sscp_csv_write_row(
			$out,
			array(
				sprintf(
					/* translators: %s: number of customers included in the export. */
					__( 'Export limited to the %s customers with the highest account credit.', 'relywp-store-credit-wallet' ),
					number_format_i18n( $limit )
				),
			)
		);
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the php://output stream the CSV is written to; WP_Filesystem cannot stream a download.
	fclose( $out );
}

/* -------------------------------------------------------------------------
 * Activity export
 * ---------------------------------------------------------------------- */

/**
 * Stream the Activity log as CSV, honouring the active filters.
 */
function sscp_export_activity_csv() {
	global $wpdb;

	$filters = sscp_get_activity_filters();

	$table                  = sscp_log_table();
	list( $where, $params ) = sscp_activity_filter_sql( $filters );

	/**
	 * Filter the maximum number of log entries a single CSV export will include.
	 *
	 * An unbounded export materializes the whole log in memory, so on a large
	 * store it would exhaust the request before the file finished. The cap is
	 * applied newest-first and reported in the CSV when it bites.
	 *
	 * @param int $limit Maximum rows.
	 */
	$limit = (int) apply_filters( 'sscp_export_activity_limit', 5000 );
	$limit = $limit > 0 ? $limit : 5000;

	// Fetch one extra row so we can tell a full export from a truncated one.
	$data_params = array_merge( array( $table ), $params, array( $limit + 1 ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table via %i; filter values bound as placeholders, passed as one array.
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i' . $where . ' ORDER BY id DESC LIMIT %d', $data_params ) );

	$truncated = count( (array) $rows ) > $limit;
	if ( $truncated ) {
		$rows = array_slice( (array) $rows, 0, $limit );
	}

	$meta = sscp_get_report_type_meta();

	// Voucher codes are the coupon titles: load them in one query rather than one per row.
	$voucher_ids = array_filter( array_map( 'absint', wp_list_pluck( (array) $rows, 'voucher_id' ) ) );
	if ( $voucher_ids ) {
		_prime_post_caches( array_unique( $voucher_ids ), false, false );
	}

	sscp_stream_csv_headers( 'store-credit-activity-' . gmdate( 'Y-m-d' ) . '.csv' );
	$out = fopen( 'php://output', 'w' );

	// New columns go on the end so spreadsheets built on the earlier layout keep working.
	sscp_csv_write_row( $out, array(
		__( 'Date', 'relywp-store-credit-wallet' ),
		__( 'Customer', 'relywp-store-credit-wallet' ),
		__( 'Email', 'relywp-store-credit-wallet' ),
		__( 'Type', 'relywp-store-credit-wallet' ),
		__( 'Amount', 'relywp-store-credit-wallet' ),
		__( 'Balance After', 'relywp-store-credit-wallet' ),
		__( 'Note', 'relywp-store-credit-wallet' ),
		__( 'Order ID', 'relywp-store-credit-wallet' ),
		__( 'Voucher', 'relywp-store-credit-wallet' ),
		__( 'Recorded By', 'relywp-store-credit-wallet' ),
	) );

	foreach ( (array) $rows as $row ) {
		$user  = $row->user_id ? get_userdata( $row->user_id ) : null;
		$label = isset( $meta[ $row->type ]['label'] ) ? $meta[ $row->type ]['label'] : ucwords( str_replace( '_', ' ', (string) $row->type ) );

		sscp_csv_write_row( $out, array(
			$row->created_at,
			$user ? $user->display_name : __( 'Guest', 'relywp-store-credit-wallet' ),
			$user ? $user->user_email : '',
			$label,
			sscp_export_amount( $row->amount ),
			sscp_export_amount( $row->balance_after ),
			$row->note,
			$row->order_id ? (int) $row->order_id : '',
			$row->voucher_id ? (string) get_post_field( 'post_title', (int) $row->voucher_id ) : '',
			sscp_log_actor_name( $row ),
		) );
	}

	// Say so explicitly rather than handing back a silently short file.
	if ( $truncated ) {
		sscp_csv_write_row( $out, array() );
		sscp_csv_write_row(
			$out,
			array(
				sprintf(
					/* translators: %s: number of log entries included in the export. */
					__( 'Export limited to the %s most recent log entries.', 'relywp-store-credit-wallet' ),
					number_format_i18n( $limit )
				),
			)
		);
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the php://output stream the CSV is written to; WP_Filesystem cannot stream a download.
	fclose( $out );
}

/* -------------------------------------------------------------------------
 * Reports export
 * ---------------------------------------------------------------------- */

/**
 * Read + validate the reports date range from the export request.
 *
 * @return array { date_from: string, date_to: string }
 */
function sscp_export_reports_range() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Export nonce verified by dispatcher.
	$from = isset( $_GET['sscp_from'] ) ? sanitize_text_field( wp_unslash( $_GET['sscp_from'] ) ) : '';
	$to   = isset( $_GET['sscp_to'] ) ? sanitize_text_field( wp_unslash( $_GET['sscp_to'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	if ( $from && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
		$from = '';
	}
	if ( $to && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
		$to = '';
	}

	return array( 'date_from' => $from, 'date_to' => $to );
}

/**
 * Stream the Reports & Analytics summary as a sectioned CSV for the date range.
 */
function sscp_export_reports_csv() {
	$range    = sscp_export_reports_range();
	$stats    = sscp_get_reports_stats( array( 'date_from' => $range['date_from'], 'date_to' => $range['date_to'], 'limit' => 10 ) );
	$sources  = sscp_get_credit_by_source( array( 'date_from' => $range['date_from'], 'date_to' => $range['date_to'] ) );
	$snapshot = sscp_get_admin_analytics_snapshot();
	$holders  = sscp_get_top_credit_holders( 10 );

	sscp_stream_csv_headers( 'store-credit-reports-' . gmdate( 'Y-m-d' ) . '.csv' );
	$out = fopen( 'php://output', 'w' );

	// Date range context.
	sscp_csv_write_row( $out, array(
		__( 'Date range', 'relywp-store-credit-wallet' ),
		( $range['date_from'] ? $range['date_from'] : __( 'All time', 'relywp-store-credit-wallet' ) ) . ' – ' . ( $range['date_to'] ? $range['date_to'] : __( 'now', 'relywp-store-credit-wallet' ) ),
	) );
	sscp_csv_write_row( $out, array() );

	// Headline summary.
	sscp_csv_write_row( $out, array( __( 'Summary', 'relywp-store-credit-wallet' ), __( 'Value', 'relywp-store-credit-wallet' ) ) );
	sscp_csv_write_row( $out, array( __( 'Credit Issued', 'relywp-store-credit-wallet' ), sscp_export_amount( $stats['issued'] ) ) );
	sscp_csv_write_row( $out, array( __( 'Credit Redeemed', 'relywp-store-credit-wallet' ), sscp_export_amount( $stats['redeemed'] ) ) );
	sscp_csv_write_row( $out, array( __( 'Net Issued', 'relywp-store-credit-wallet' ), sscp_export_amount( $stats['net'] ) ) );
	sscp_csv_write_row( $out, array( __( 'Transactions', 'relywp-store-credit-wallet' ), (int) $stats['transactions'] ) );
	sscp_csv_write_row( $out, array( __( 'Active Customers', 'relywp-store-credit-wallet' ), (int) $stats['customers'] ) );
	sscp_csv_write_row( $out, array() );

	// Credit by source.
	sscp_csv_write_row( $out, array( __( 'Credit by Source', 'relywp-store-credit-wallet' ), __( 'Amount', 'relywp-store-credit-wallet' ), __( 'Transactions', 'relywp-store-credit-wallet' ) ) );
	foreach ( (array) $sources as $source ) {
		sscp_csv_write_row( $out, array( $source['label'], sscp_export_amount( $source['amount'] ), (int) $source['count'] ) );
	}
	sscp_csv_write_row( $out, array() );

	// Top recipients.
	sscp_csv_write_row( $out, array( __( 'Top Recipients', 'relywp-store-credit-wallet' ), __( 'Credit Received', 'relywp-store-credit-wallet' ) ) );
	foreach ( (array) $stats['top_recipients'] as $recipient ) {
		sscp_csv_write_row( $out, array( sscp_export_user_name( $recipient['user_id'] ), sscp_export_amount( $recipient['total'] ) ) );
	}
	sscp_csv_write_row( $out, array() );

	// Top spenders.
	sscp_csv_write_row( $out, array( __( 'Top Spenders', 'relywp-store-credit-wallet' ), __( 'Credit Spent', 'relywp-store-credit-wallet' ) ) );
	foreach ( (array) $stats['top_spenders'] as $spender ) {
		sscp_csv_write_row( $out, array( sscp_export_user_name( $spender['user_id'] ), sscp_export_amount( $spender['total'] ) ) );
	}
	sscp_csv_write_row( $out, array() );

	// Outstanding liability (live figures, not affected by the date range).
	if ( ! empty( $snapshot ) ) {
		sscp_csv_write_row( $out, array( __( 'Outstanding Liability (live)', 'relywp-store-credit-wallet' ), __( 'Value', 'relywp-store-credit-wallet' ) ) );
		sscp_csv_write_row( $out, array( __( 'Total Outstanding', 'relywp-store-credit-wallet' ), sscp_export_amount( $snapshot['total_outstanding'] ) ) );
		sscp_csv_write_row( $out, array( __( 'Account Credit', 'relywp-store-credit-wallet' ), sscp_export_amount( $snapshot['total_account'] ) ) );
		sscp_csv_write_row( $out, array( __( 'Voucher Credit', 'relywp-store-credit-wallet' ), sscp_export_amount( $snapshot['total_voucher'] ) ) );
		sscp_csv_write_row( $out, array( __( 'Active Vouchers', 'relywp-store-credit-wallet' ), (int) $snapshot['active_vouchers'] ) );
		sscp_csv_write_row( $out, array() );

		sscp_csv_write_row( $out, array( __( 'Largest Credit Balances', 'relywp-store-credit-wallet' ), __( 'Current Balance', 'relywp-store-credit-wallet' ) ) );
		foreach ( (array) $holders as $holder ) {
			sscp_csv_write_row( $out, array( sscp_export_user_name( $holder['user_id'] ), sscp_export_amount( $holder['balance'] ) ) );
		}
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the php://output stream the CSV is written to; WP_Filesystem cannot stream a download.
	fclose( $out );
}

/**
 * Resolve a user's display name for a CSV cell, falling back to "Guest".
 *
 * @param int $user_id User ID.
 * @return string
 */
function sscp_export_user_name( $user_id ) {
	$user = $user_id ? get_userdata( (int) $user_id ) : null;
	return $user ? $user->display_name : __( 'Guest', 'relywp-store-credit-wallet' );
}
