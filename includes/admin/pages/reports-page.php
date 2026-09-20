<?php
/**
 * Admin: Reports & Analytics page.
 *
 * Aggregated store credit insights: issuance, redemption, sources,
 * top customers and outstanding liability.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Display metadata (label + dashicon) for a credit activity type.
 *
 * @return array Map of type => array( 'label' => string, 'icon' => dashicon slug, 'flow' => issue|redeem ).
 */
function sscp_get_report_type_meta() {
	$map = array(
		'earn'            => array( 'label' => __( 'Earned (Shop & Earn)', 'relywp-store-credit-wallet' ), 'icon' => 'cart', 'flow' => 'issue' ),
		'topup'           => array( 'label' => __( 'Top-Up Purchases', 'relywp-store-credit-wallet' ), 'icon' => 'money-alt', 'flow' => 'issue' ),
		'giftcard'        => array( 'label' => __( 'Gift Cards', 'relywp-store-credit-wallet' ), 'icon' => 'tickets-alt', 'flow' => 'issue' ),
		'refund'          => array( 'label' => __( 'Order Refunds', 'relywp-store-credit-wallet' ), 'icon' => 'undo', 'flow' => 'issue' ),
		'admin'           => array( 'label' => __( 'Admin Adjustments', 'relywp-store-credit-wallet' ), 'icon' => 'admin-generic', 'flow' => 'issue' ),
		'voucher_convert' => array( 'label' => __( 'Voucher Conversions', 'relywp-store-credit-wallet' ), 'icon' => 'update', 'flow' => 'issue' ),
		'voucher_create'  => array( 'label' => __( 'Balance Converted to Vouchers', 'relywp-store-credit-wallet' ), 'icon' => 'tickets-alt', 'flow' => 'transfer' ),
		'migration'       => array( 'label' => __( 'Imported Balances', 'relywp-store-credit-wallet' ), 'icon' => 'download', 'flow' => 'issue' ),
		'reconcile'       => array( 'label' => __( 'Existing Balance', 'relywp-store-credit-wallet' ), 'icon' => 'backup', 'flow' => 'issue' ),
		'gift'            => array( 'label' => __( 'Gifting', 'relywp-store-credit-wallet' ), 'icon' => 'heart', 'flow' => 'transfer' ),
		'spend'           => array( 'label' => __( 'Spent at Checkout', 'relywp-store-credit-wallet' ), 'icon' => 'cart', 'flow' => 'redeem' ),
		'voucher_spend'   => array( 'label' => __( 'Voucher Spends', 'relywp-store-credit-wallet' ), 'icon' => 'tag', 'flow' => 'redeem' ),
		'reverse'         => array( 'label' => __( 'Reversals', 'relywp-store-credit-wallet' ), 'icon' => 'dismiss', 'flow' => 'redeem' ),
		'expire'          => array( 'label' => __( 'Expired Credit', 'relywp-store-credit-wallet' ), 'icon' => 'clock', 'flow' => 'redeem' ),
	);

	// Voucher conversions are one customer's own credit changing form, so they are a
	// movement rather than an issuance - see sscp_credit_self_transfer_types().
	$map['voucher_convert']['flow'] = 'transfer';

	/**
	 * Filter the report type metadata map.
	 *
	 * @param array $map Type metadata.
	 */
	return apply_filters( 'sscp_report_type_meta', $map );
}

/**
 * Build a SQL date-range WHERE fragment + params for the log table.
 *
 * @param string $date_from Y-m-d or ''.
 * @param string $date_to   Y-m-d or ''.
 * @return array { string $where, array $params }
 */
function sscp_reports_date_clause( $date_from, $date_to ) {
	$where  = '';
	$params = array();

	if ( $date_from && strtotime( $date_from ) ) {
		$where   .= ' AND created_at >= %s';
		$params[] = $date_from . ' 00:00:00';
	}
	if ( $date_to && strtotime( $date_to ) ) {
		$where   .= ' AND created_at <= %s';
		$params[] = $date_to . ' 23:59:59';
	}

	return array( $where, $params );
}

/**
 * Get headline reports statistics within an optional date range.
 *
 * @param array $args date_from|date_to|limit.
 * @return array
 */
function sscp_get_reports_stats( $args = array() ) {
	global $wpdb;

	$defaults = array(
		'date_from' => '',
		'date_to'   => '',
		'limit'     => 10,
	);
	$args = wp_parse_args( $args, $defaults );

	$table     = sscp_log_table();
	$date_from = sanitize_text_field( $args['date_from'] );
	$date_to   = sanitize_text_field( $args['date_to'] );
	$limit     = max( 1, absint( $args['limit'] ) );

	list( $where, $params ) = sscp_reports_date_clause( $date_from, $date_to );

	// Credit that only moved - a voucher converted to balance, balance turned into a
	// voucher, a gift passed between customers - is logged on both sides but never
	// changes what the store has issued. Counting it would inflate both headline
	// figures (a 10 voucher converted to balance would read as 20 issued), so it is
	// excluded from the money totals while still counting as activity.
	list( $exclude, $exclude_params ) = sscp_log_exclude_types_sql( sscp_credit_non_issuance_types() );

	// Movements are still real activity, so the transaction and customer counts keep
	// every row; only the money columns filter them out. The exclusion sits inside
	// each SUM(CASE ...) for that reason, which is why its placeholders bind ahead of
	// the table name and the date range.
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where/$exclude hold only placeholders; their values are bound below.
	$totals_sql = $wpdb->prepare(
		"SELECT
		SUM(CASE WHEN amount > 0{$exclude} THEN amount ELSE 0 END) AS issued,
		SUM(CASE WHEN amount < 0{$exclude} THEN ABS(amount) ELSE 0 END) AS redeemed,
		COUNT(*) AS transactions,
		COUNT(DISTINCT user_id) AS customers
		FROM %i WHERE 1=1" . $where,
		array_merge( $exclude_params, $exclude_params, array( $table ), $params )
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

	$totals_key = 'sscp_reports_totals_' . md5( $totals_sql );
	$totals     = wp_cache_get( $totals_key, 'sscp' );
	if ( false === $totals ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $totals_sql prepared above with %i + placeholders.
		$totals = $wpdb->get_row( $totals_sql, ARRAY_A );
		if ( ! is_array( $totals ) ) {
			$totals = array();
		}
		wp_cache_set( $totals_key, $totals, 'sscp', 60 );
	}

	$issued       = (float) ( $totals['issued'] ?? 0 );
	$redeemed     = (float) ( $totals['redeemed'] ?? 0 );
	$transactions = (int) ( $totals['transactions'] ?? 0 );
	$customers    = (int) ( $totals['customers'] ?? 0 );

	// Per-customer lists drop only the customer's own bucket-to-bucket moves. A gift
	// stays in: credit arriving from another customer really was received by this one,
	// even though store-wide it was only a movement.
	list( $self_exclude, $self_exclude_params ) = sscp_log_exclude_types_sql( sscp_credit_self_transfer_types() );

	// Top recipients: total credit received (positive).
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where/$self_exclude hold only placeholders; their values are bound below.
	$recipients_sql = $wpdb->prepare(
		"SELECT user_id, SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) AS total
		FROM %i WHERE user_id > 0" . $where . $self_exclude . '
		GROUP BY user_id HAVING total > 0 ORDER BY total DESC LIMIT %d',
		array_merge( array( $table ), $params, $self_exclude_params, array( $limit ) )
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

	$recipients_key = 'sscp_reports_recipients_' . md5( $recipients_sql );
	$top_recipients = wp_cache_get( $recipients_key, 'sscp' );
	if ( false === $top_recipients ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $recipients_sql prepared above with %i + placeholders.
		$top_recipients = $wpdb->get_results( $recipients_sql, ARRAY_A );
		wp_cache_set( $recipients_key, $top_recipients, 'sscp', 60 );
	}

	// Top spenders: total credit spent (abs negative).
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where/$self_exclude hold only placeholders; their values are bound below.
	$spenders_sql = $wpdb->prepare(
		"SELECT user_id, SUM(CASE WHEN amount < 0 THEN ABS(amount) ELSE 0 END) AS total
		FROM %i WHERE user_id > 0" . $where . $self_exclude . '
		GROUP BY user_id HAVING total > 0 ORDER BY total DESC LIMIT %d',
		array_merge( array( $table ), $params, $self_exclude_params, array( $limit ) )
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

	$spenders_key = 'sscp_reports_spenders_' . md5( $spenders_sql );
	$top_spenders = wp_cache_get( $spenders_key, 'sscp' );
	if ( false === $top_spenders ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $spenders_sql prepared above with %i + placeholders.
		$top_spenders = $wpdb->get_results( $spenders_sql, ARRAY_A );
		wp_cache_set( $spenders_key, $top_spenders, 'sscp', 60 );
	}

	return array(
		'issued'         => round( $issued, 2 ),
		'redeemed'       => round( $redeemed, 2 ),
		'net'            => round( max( 0, $issued - $redeemed ), 2 ),
		'transactions'   => $transactions,
		'customers'      => $customers,
		'top_recipients' => is_array( $top_recipients ) ? $top_recipients : array(),
		'top_spenders'   => is_array( $top_spenders ) ? $top_spenders : array(),
	);
}

/**
 * Get total credit issued grouped by source/type within an optional date range.
 *
 * @param array $args date_from|date_to.
 * @return array List of rows: array( 'type', 'label', 'icon', 'amount', 'count' ).
 */
function sscp_get_credit_by_source( $args = array() ) {
	global $wpdb;

	$defaults = array(
		'date_from' => '',
		'date_to'   => '',
	);
	$args = wp_parse_args( $args, $defaults );

	$table     = sscp_log_table();
	$date_from = sanitize_text_field( $args['date_from'] );
	$date_to   = sanitize_text_field( $args['date_to'] );

	list( $where, $params ) = sscp_reports_date_clause( $date_from, $date_to );

	// Only issued (positive) amounts contribute to a "source".
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where holds only placeholders; their values are bound from $params.
	$sql = $wpdb->prepare(
		"SELECT type, COUNT(*) AS count_events, SUM(amount) AS total
		FROM %i WHERE amount > 0" . $where . '
		GROUP BY type ORDER BY total DESC',
		array_merge( array( $table ), $params )
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

	$cache_key = 'sscp_reports_by_source_' . md5( $sql );
	$rows      = wp_cache_get( $cache_key, 'sscp' );
	if ( false === $rows ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql prepared above with %i + placeholders.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		wp_cache_set( $cache_key, $rows, 'sscp', 60 );
	}

	$meta = sscp_get_report_type_meta();
	$out  = array();
	foreach ( (array) $rows as $row ) {
		$type   = sanitize_key( (string) ( $row['type'] ?? '' ) );
		$amount = (float) ( $row['total'] ?? 0 );
		if ( $amount <= 0 ) {
			continue;
		}
		$label = isset( $meta[ $type ] ) ? $meta[ $type ]['label'] : ucwords( str_replace( '_', ' ', $type ) );
		$icon  = isset( $meta[ $type ] ) ? $meta[ $type ]['icon'] : 'money';
		$out[] = array(
			'type'   => $type,
			'label'  => $label,
			'icon'   => $icon,
			'amount' => round( $amount, 2 ),
			'count'  => (int) ( $row['count_events'] ?? 0 ),
		);
	}

	/**
	 * Filter the computed credit-by-source rows before rendering.
	 *
	 * @param array $out  Source rows.
	 * @param array $args Input args including date range.
	 */
	return apply_filters( 'sscp_credit_by_source_rows', $out, $args );
}

/**
 * Get the users holding the largest current account balances.
 *
 * @param int $limit Max rows.
 * @return array List of array( 'user_id', 'balance' ).
 */
function sscp_get_top_credit_holders( $limit = 10 ) {
	global $wpdb;

	$limit     = max( 1, absint( $limit ) );
	$cache_key = 'sscp_reports_top_holders_' . $limit;
	$rows      = wp_cache_get( $cache_key, 'sscp' );
	if ( false === $rows ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value AS balance
				 FROM {$wpdb->usermeta}
				 WHERE meta_key = '_sscp_balance' AND CAST(meta_value AS DECIMAL(20,4)) > 0
				 ORDER BY CAST(meta_value AS DECIMAL(20,4)) DESC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		wp_cache_set( $cache_key, $rows, 'sscp', 60 );
	}

	return is_array( $rows ) ? $rows : array();
}

/**
 * Render a user cell with an edit link when possible.
 *
 * @param int $user_id User ID.
 * @return string HTML.
 */
function sscp_reports_user_cell( $user_id ) {
	$user_id = absint( $user_id );
	$user    = $user_id ? get_userdata( $user_id ) : false;

	if ( ! $user ) {
		return esc_html__( 'Guest', 'relywp-store-credit-wallet' );
	}

	$edit = get_edit_user_link( $user_id );
	if ( $edit ) {
		return sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html( $user->display_name ) );
	}

	return esc_html( $user->display_name );
}

/**
 * Render the Reports & Analytics admin page.
 */
function sscp_reports_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to view this page.', 'relywp-store-credit-wallet' ) );
	}

	// Read + validate the date filters (GET). They are only honoured when the
	// filter form's nonce is present and valid; without it the page falls back
	// to the unfiltered "all time" view rather than trusting the query string.
	$date_from = '';
	$date_to   = '';

	$sscp_reports_nonce = isset( $_GET['sscp_reports_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['sscp_reports_nonce'] ) ) : '';

	if ( $sscp_reports_nonce && wp_verify_nonce( $sscp_reports_nonce, 'sscp_reports_filter' ) ) {
		$date_from = isset( $_GET['sscp_from'] ) ? sanitize_text_field( wp_unslash( $_GET['sscp_from'] ) ) : '';
		$date_to   = isset( $_GET['sscp_to'] ) ? sanitize_text_field( wp_unslash( $_GET['sscp_to'] ) ) : '';
	}

	if ( $date_from && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_from ) ) {
		$date_from = '';
	}
	if ( $date_to && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_to ) ) {
		$date_to = '';
	}

	$stats     = sscp_get_reports_stats( array( 'date_from' => $date_from, 'date_to' => $date_to, 'limit' => 10 ) );
	$sources   = sscp_get_credit_by_source( array( 'date_from' => $date_from, 'date_to' => $date_to ) );
	$snapshot  = sscp_get_admin_analytics_snapshot();
	$holders   = sscp_get_top_credit_holders( 10 );

	sscp_render_admin_header( esc_html__( 'Reports & Analytics', 'relywp-store-credit-wallet' ) );
	?>
	<div class="wrap sscp-admin-page sscp-reports-wrap">

		<form method="get" action="" class="sscp-reports-filters">
			<input type="hidden" name="page" value="sscp-reports" />
			<?php wp_nonce_field( 'sscp_reports_filter', 'sscp_reports_nonce', false ); ?>
			<label for="sscp_from" class="screen-reader-text"><?php esc_html_e( 'From date', 'relywp-store-credit-wallet' ); ?></label>
			<input type="date" id="sscp_from" name="sscp_from" value="<?php echo esc_attr( $date_from ); ?>" />

			<label for="sscp_to" class="screen-reader-text"><?php esc_html_e( 'To date', 'relywp-store-credit-wallet' ); ?></label>
			<input type="date" id="sscp_to" name="sscp_to" value="<?php echo esc_attr( $date_to ); ?>" />

			<div class="actions">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Apply', 'relywp-store-credit-wallet' ); ?></button>
				<a href="<?php echo esc_url( remove_query_arg( array( 'sscp_from', 'sscp_to', 'sscp_reports_nonce', '_wp_http_referer' ) ) ); ?>" class="button"><?php esc_html_e( 'Reset', 'relywp-store-credit-wallet' ); ?></a>
				<?php
				sscp_render_export_button( 'reports', array_filter( array(
					'sscp_from' => $date_from,
					'sscp_to'   => $date_to,
				) ) );
				?>
			</div>
		</form>

		<h2><?php esc_html_e( 'General Analytics', 'relywp-store-credit-wallet' ); ?></h2>

		<div class="sscp-reports-cards">
			<div class="sscp-card is-issued">
				<div class="sscp-card-icon"><span class="dashicons dashicons-money-alt"></span></div>
				<div class="sscp-card-content">
					<div class="sscp-card-label"><?php esc_html_e( 'Credit Issued', 'relywp-store-credit-wallet' ); ?></div>
					<div class="sscp-card-value"><?php echo wp_kses_post( sscp_format_credit( $stats['issued'] ) ); ?></div>
				</div>
			</div>
			<div class="sscp-card is-redeemed">
				<div class="sscp-card-icon"><span class="dashicons dashicons-cart"></span></div>
				<div class="sscp-card-content">
					<div class="sscp-card-label"><?php esc_html_e( 'Credit Redeemed', 'relywp-store-credit-wallet' ); ?></div>
					<div class="sscp-card-value"><?php echo wp_kses_post( sscp_format_credit( $stats['redeemed'] ) ); ?></div>
				</div>
			</div>
			<div class="sscp-card is-net">
				<div class="sscp-card-icon"><span class="dashicons dashicons-chart-line"></span></div>
				<div class="sscp-card-content">
					<div class="sscp-card-label"><?php esc_html_e( 'Net Issued', 'relywp-store-credit-wallet' ); ?></div>
					<div class="sscp-card-value"><?php echo wp_kses_post( sscp_format_credit( $stats['net'] ) ); ?></div>
				</div>
			</div>
			<div class="sscp-card is-activity">
				<div class="sscp-card-icon"><span class="dashicons dashicons-list-view"></span></div>
				<div class="sscp-card-content">
					<div class="sscp-card-label"><?php esc_html_e( 'Transactions', 'relywp-store-credit-wallet' ); ?></div>
					<div class="sscp-card-value"><?php echo esc_html( number_format_i18n( (int) $stats['transactions'] ) ); ?></div>
				</div>
			</div>
			<div class="sscp-card is-customers">
				<div class="sscp-card-icon"><span class="dashicons dashicons-groups"></span></div>
				<div class="sscp-card-content">
					<div class="sscp-card-label"><?php esc_html_e( 'Active Customers', 'relywp-store-credit-wallet' ); ?></div>
					<div class="sscp-card-value"><?php echo esc_html( number_format_i18n( (int) $stats['customers'] ) ); ?></div>
				</div>
			</div>
		</div>

		<h2><?php esc_html_e( 'Credit by Source', 'relywp-store-credit-wallet' ); ?></h2>
		<?php if ( ! empty( $sources ) ) : ?>
			<div class="sscp-reports-cards sscp-source-cards">
				<?php foreach ( $sources as $row ) : ?>
					<div class="sscp-card is-issued">
						<div class="sscp-card-icon"><span class="dashicons dashicons-<?php echo esc_attr( $row['icon'] ); ?>"></span></div>
						<div class="sscp-card-content">
							<div class="sscp-card-label"><?php echo esc_html( $row['label'] ); ?></div>
							<div class="sscp-card-value"><?php echo wp_kses_post( sscp_format_credit( $row['amount'] ) ); ?></div>
							<div class="sscp-card-meta"><?php echo esc_html( sprintf( /* translators: %s: number of transactions */ _n( '%s transaction', '%s transactions', (int) $row['count'], 'relywp-store-credit-wallet' ), number_format_i18n( (int) $row['count'] ) ) ); ?></div>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		<?php else : ?>
			<p class="sscp-reports-empty"><?php esc_html_e( 'No credit has been issued in this range.', 'relywp-store-credit-wallet' ); ?></p>
		<?php endif; ?>

		<div class="sscp-reports-tables">
			<div class="sscp-report-table">
				<h2><?php esc_html_e( 'Top Recipients', 'relywp-store-credit-wallet' ); ?></h2>
				<div class="sscp-table-wrap">
					<table class="widefat striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Customer', 'relywp-store-credit-wallet' ); ?></th>
								<th style="text-align:right;"><?php esc_html_e( 'Credit Received', 'relywp-store-credit-wallet' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php if ( ! empty( $stats['top_recipients'] ) ) : ?>
								<?php foreach ( $stats['top_recipients'] as $row ) : ?>
									<tr>
										<td><?php echo wp_kses_post( sscp_reports_user_cell( $row['user_id'] ) ); ?></td>
										<td style="text-align:right;"><span class="sscp-amount-positive"><?php echo wp_kses_post( sscp_format_credit( (float) $row['total'] ) ); ?></span></td>
									</tr>
								<?php endforeach; ?>
							<?php else : ?>
								<tr><td colspan="2"><?php esc_html_e( 'No data found for this range.', 'relywp-store-credit-wallet' ); ?></td></tr>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>

			<div class="sscp-report-table">
				<h2><?php esc_html_e( 'Top Spenders', 'relywp-store-credit-wallet' ); ?></h2>
				<div class="sscp-table-wrap">
					<table class="widefat striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Customer', 'relywp-store-credit-wallet' ); ?></th>
								<th style="text-align:right;"><?php esc_html_e( 'Credit Spent', 'relywp-store-credit-wallet' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php if ( ! empty( $stats['top_spenders'] ) ) : ?>
								<?php foreach ( $stats['top_spenders'] as $row ) : ?>
									<tr>
										<td><?php echo wp_kses_post( sscp_reports_user_cell( $row['user_id'] ) ); ?></td>
										<td style="text-align:right;"><span class="sscp-amount-negative"><?php echo wp_kses_post( sscp_format_credit( (float) $row['total'] ) ); ?></span></td>
									</tr>
								<?php endforeach; ?>
							<?php else : ?>
								<tr><td colspan="2"><?php esc_html_e( 'No data found for this range.', 'relywp-store-credit-wallet' ); ?></td></tr>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>
		</div>

		<?php if ( ! empty( $snapshot ) ) : ?>
			<div class="sscp-reports-tables sscp-liability-section">
				<div class="sscp-report-table sscp-report-table--full">
					<h2><?php esc_html_e( 'Outstanding Liability', 'relywp-store-credit-wallet' ); ?></h2>
					<p class="sscp-reports-note"><?php esc_html_e( 'Current unredeemed store credit your business owes customers. These figures reflect live balances and are not affected by the date filter.', 'relywp-store-credit-wallet' ); ?></p>

					<div class="sscp-reports-cards">
						<div class="sscp-card is-net">
							<div class="sscp-card-icon"><span class="dashicons dashicons-bank"></span></div>
							<div class="sscp-card-content">
								<div class="sscp-card-label"><?php esc_html_e( 'Total Outstanding', 'relywp-store-credit-wallet' ); ?></div>
								<div class="sscp-card-value"><?php echo wp_kses_post( sscp_format_credit( $snapshot['total_outstanding'] ) ); ?></div>
							</div>
						</div>
						<div class="sscp-card is-issued">
							<div class="sscp-card-icon"><span class="dashicons dashicons-money-alt"></span></div>
							<div class="sscp-card-content">
								<div class="sscp-card-label"><?php esc_html_e( 'Account Credit', 'relywp-store-credit-wallet' ); ?></div>
								<div class="sscp-card-value"><?php echo wp_kses_post( sscp_format_credit( $snapshot['total_account'] ) ); ?></div>
							</div>
						</div>
						<div class="sscp-card is-activity">
							<div class="sscp-card-icon"><span class="dashicons dashicons-tickets-alt"></span></div>
							<div class="sscp-card-content">
								<div class="sscp-card-label"><?php esc_html_e( 'Voucher Credit', 'relywp-store-credit-wallet' ); ?></div>
								<div class="sscp-card-value"><?php echo wp_kses_post( sscp_format_credit( $snapshot['total_voucher'] ) ); ?></div>
							</div>
						</div>
						<div class="sscp-card is-customers">
							<div class="sscp-card-icon"><span class="dashicons dashicons-tag"></span></div>
							<div class="sscp-card-content">
								<div class="sscp-card-label"><?php esc_html_e( 'Active Vouchers', 'relywp-store-credit-wallet' ); ?></div>
								<div class="sscp-card-value"><?php echo esc_html( number_format_i18n( (int) $snapshot['active_vouchers'] ) ); ?></div>
							</div>
						</div>
					</div>

					<h3 class="sscp-subheading"><?php esc_html_e( 'Largest Credit Balances', 'relywp-store-credit-wallet' ); ?></h3>
					<div class="sscp-table-wrap">
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Customer', 'relywp-store-credit-wallet' ); ?></th>
									<th style="text-align:right;"><?php esc_html_e( 'Current Balance', 'relywp-store-credit-wallet' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php if ( ! empty( $holders ) ) : ?>
									<?php foreach ( $holders as $row ) : ?>
										<tr>
											<td><?php echo wp_kses_post( sscp_reports_user_cell( $row['user_id'] ) ); ?></td>
											<td style="text-align:right;"><?php echo wp_kses_post( sscp_format_credit( (float) $row['balance'] ) ); ?></td>
										</tr>
									<?php endforeach; ?>
								<?php else : ?>
									<tr><td colspan="2"><?php esc_html_e( 'No customers hold account credit yet.', 'relywp-store-credit-wallet' ); ?></td></tr>
								<?php endif; ?>
							</tbody>
						</table>
					</div>
				</div>
			</div>
		<?php endif; ?>

	</div>
	<?php
}
