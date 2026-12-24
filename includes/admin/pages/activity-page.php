<?php
/**
 * Admin: Activity log page.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * List table for the store credit activity log.
 */
class SSCP_Activity_List_Table extends WP_List_Table {

	/**
	 * Active list filters (see sscp_get_activity_filters()).
	 *
	 * @var array
	 */
	protected $filters = array( 'customer' => 0 );

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'sscp_activity',
				'plural'   => 'sscp_activities',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Define the table columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'cb'       => '<input type="checkbox" />',
			'created'  => esc_html__( 'Date', 'relywp-store-credit-wallet' ),
			'customer' => esc_html__( 'Customer', 'relywp-store-credit-wallet' ),
			'type'     => esc_html__( 'Type', 'relywp-store-credit-wallet' ),
			'amount'   => esc_html__( 'Amount', 'relywp-store-credit-wallet' ),
			'balance'  => esc_html__( 'Balance After', 'relywp-store-credit-wallet' ),
			'related'  => esc_html__( 'Order / Voucher', 'relywp-store-credit-wallet' ),
			'note'     => esc_html__( 'Note', 'relywp-store-credit-wallet' ),
		);
	}

	/**
	 * Define the available bulk actions.
	 *
	 * @return array
	 */
	public function get_bulk_actions() {
		return array(
			'delete' => esc_html__( 'Delete', 'relywp-store-credit-wallet' ),
		);
	}

	/**
	 * Checkbox column.
	 *
	 * @param object $item Log row.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return sprintf(
			'<input type="checkbox" name="log_ids[]" value="%d" />',
			(int) $item->id
		);
	}

	/**
	 * The primary column.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'created';
	}

	/**
	 * Placeholder when there is no activity.
	 */
	public function no_items() {
		esc_html_e( 'No activity yet.', 'relywp-store-credit-wallet' );
	}

	/**
	 * Date column.
	 *
	 * @param object $item Log row.
	 * @return string
	 */
	protected function column_created( $item ) {
		return sscp_admin_log_date_html( $item );
	}

	/**
	 * Customer column: links to the Customer Overview, plus a shortcut that
	 * narrows the log to this customer.
	 *
	 * @param object $item Log row.
	 * @return string
	 */
	protected function column_customer( $item ) {
		if ( ! $item->user_id ) {
			return esc_html__( 'Guest', 'relywp-store-credit-wallet' );
		}

		$user = get_userdata( $item->user_id );
		if ( ! $user ) {
			return esc_html__( 'Guest', 'relywp-store-credit-wallet' );
		}

		$filter_link = '';
		if ( (int) $this->filters['customer'] !== (int) $item->user_id ) {
			$filter_link = sprintf(
				' <a class="sscp-activity-filter-customer" href="%1$s" title="%2$s"><span class="dashicons dashicons-filter" aria-hidden="true"></span><span class="screen-reader-text">%3$s</span></a>',
				esc_url( sscp_activity_customer_url( $item->user_id ) ),
				esc_attr__( 'Show only this customer’s activity', 'relywp-store-credit-wallet' ),
				esc_html__( 'Show only this customer’s activity', 'relywp-store-credit-wallet' )
			);
		}

		return sprintf(
			'<a href="%1$s">%2$s</a>%3$s<br /><small class="sscp-activity-email">%4$s</small>',
			esc_url( sscp_get_customer_overview_url( $item->user_id ) ),
			esc_html( $user->display_name ),
			$filter_link,
			esc_html( $user->user_email )
		);
	}

	/**
	 * Type column.
	 *
	 * @param object $item Log row.
	 * @return string
	 */
	protected function column_type( $item ) {
		return esc_html( ucfirst( str_replace( '_', ' ', $item->type ) ) );
	}

	/**
	 * Amount column.
	 *
	 * @param object $item Log row.
	 * @return string
	 */
	protected function column_amount( $item ) {
		$amount    = (float) $item->amount;
		$amount_cl = $amount >= 0 ? 'sscp-amount-positive' : 'sscp-amount-negative';
		return sprintf(
			'<span class="%s">%s%s</span>',
			esc_attr( $amount_cl ),
			$amount >= 0 ? '+' : '',
			wp_kses_post( sscp_format_credit( $amount ) )
		);
	}

	/**
	 * Balance after column.
	 *
	 * @param object $item Log row.
	 * @return string
	 */
	protected function column_balance( $item ) {
		return wp_kses_post( sscp_format_credit( $item->balance_after ) );
	}

	/**
	 * Order / voucher column.
	 *
	 * @param object $item Log row.
	 * @return string
	 */
	protected function column_related( $item ) {
		return sscp_admin_log_links_html( $item );
	}

	/**
	 * Note column, with the staff member who made the change when recorded.
	 *
	 * @param object $item Log row.
	 * @return string
	 */
	protected function column_note( $item ) {
		$actor = sscp_admin_log_actor_html( $item );

		return esc_html( $item->note ) . ( $actor && '' !== $item->note ? '<br />' : '' ) . $actor;
	}

	/**
	 * Fallback column renderer.
	 *
	 * @param object $item        Log row.
	 * @param string $column_name Column key.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		return '';
	}

	/**
	 * Table CSS classes.
	 *
	 * @return array
	 */
	protected function get_table_classes() {
		return array( 'wp-list-table', 'widefat', 'fixed', 'striped', 'sscp-activity-table' );
	}

	/**
	 * Process any pending bulk action (delete) before listing rows.
	 */
	public function process_bulk_action() {
		if ( 'delete' !== $this->current_action() ) {
			return;
		}

		check_admin_referer( 'bulk-' . $this->_args['plural'] );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce checked above.
		$raw_ids = isset( $_REQUEST['log_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_REQUEST['log_ids'] ) ) : array();
		$log_ids = array_filter( $raw_ids );

		if ( empty( $log_ids ) ) {
			return;
		}

		global $wpdb;
		$log_table    = sscp_log_table();
		$placeholders = implode( ', ', array_fill( 0, count( $log_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table; prepared values.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ({$placeholders})", array_merge( array( $log_table ), $log_ids ) ) );

		// Deleting audit rows must itself be audited, or anyone able to grant
		// credit could silently erase the record of having done so.
		if ( $deleted ) {
			sscp_add_log(
				0,
				0,
				0,
				'admin',
				sprintf(
					/* translators: 1: number of deleted log entries, 2: admin username. */
					__( '%1$d activity log entries deleted by %2$s.', 'relywp-store-credit-wallet' ),
					(int) $deleted,
					wp_get_current_user()->user_login
				)
			);
		}
	}

	/**
	 * Load and prepare log rows.
	 */
	public function prepare_items() {
		global $wpdb;

		$this->process_bulk_action();

		$columns               = $this->get_columns();
		$hidden                = array();
		$sortable              = array();
		$this->_column_headers = array( $columns, $hidden, $sortable );

		$log_table    = sscp_log_table();
		$per_page     = 30;
		$current_page = $this->get_pagenum();
		$offset       = ( $current_page - 1 ) * $per_page;

		$filters                = sscp_get_activity_filters();
		$this->filters          = $filters;
		list( $where, $params ) = sscp_activity_filter_sql( $filters );

		$count_params = array_merge( array( $log_table ), $params );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table via %i; filter values bound as placeholders.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i' . $where, $count_params ) );

		$data_params = array_merge( array( $log_table ), $params, array( $per_page, $offset ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table via %i; filter values bound as placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i' . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d', $data_params ) );

		$this->items = $rows ? $rows : array();

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => max( 1, (int) ceil( $total / $per_page ) ),
			)
		);
	}
}

/**
 * Read and normalise the active Activity log filters from the request.
 *
 * These are read-only list filters (like the core search term), so no nonce is
 * required. Dates are validated to a strict Y-m-d shape.
 *
 * @return array { search: string, type: string, date_from: string, date_to: string, customer: int }
 */
function sscp_get_activity_filters() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
	$search   = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
	$type     = isset( $_REQUEST['type_filter'] ) ? sanitize_key( wp_unslash( $_REQUEST['type_filter'] ) ) : '';
	$from     = isset( $_REQUEST['sscp_from'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['sscp_from'] ) ) : '';
	$to       = isset( $_REQUEST['sscp_to'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['sscp_to'] ) ) : '';
	$customer = isset( $_REQUEST['customer'] ) ? absint( $_REQUEST['customer'] ) : 0;
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	if ( $from && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
		$from = '';
	}
	if ( $to && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
		$to = '';
	}

	return array(
		'search'    => $search,
		'type'      => $type,
		'date_from' => $from,
		'date_to'   => $to,
		'customer'  => $customer,
	);
}

/**
 * The Activity page narrowed to one customer.
 *
 * @param int $user_id User ID.
 * @return string
 */
function sscp_activity_customer_url( $user_id ) {
	return add_query_arg(
		array(
			'page'     => 'sscp-activity',
			'customer' => absint( $user_id ),
		),
		admin_url( 'admin.php' )
	);
}

/**
 * Build the shared WHERE clause + bound params for the activity log filters.
 *
 * @param array $filters Output of sscp_get_activity_filters().
 * @return array { 0: string $where, 1: array $params }
 */
function sscp_activity_filter_sql( $filters ) {
	global $wpdb;

	$where  = ' WHERE 1=1';
	$params = array();

	if ( '' !== $filters['search'] ) {
		$like = '%' . $wpdb->esc_like( $filters['search'] ) . '%';

		// Match the entry itself or the customer it belongs to: someone looking
		// into a complaint usually has a name or an email, not a log type.
		$match = 'type LIKE %s OR note LIKE %s OR user_id IN ( SELECT ID FROM %i WHERE user_login LIKE %s OR user_email LIKE %s OR display_name LIKE %s )';
		array_push( $params, $like, $like, $wpdb->users, $like, $like, $like );

		// "123" or "#123" also finds every entry recorded against that order. The
		// number shown to customers can differ from the order ID (sequential order
		// number plugins), so it is also resolved the way WooCommerce's order
		// tracking form resolves it. "0" is skipped: entries with no order store
		// order_id 0, so it would match all of them.
		if ( preg_match( '/^#?(\d+)$/', trim( $filters['search'] ), $order_match ) && (int) $order_match[1] > 0 ) {
			$number = (int) $order_match[1];

			/** This filter is documented in woocommerce/includes/shortcodes/class-wc-shortcode-order-tracking.php */
			$resolved = absint( apply_filters( 'woocommerce_shortcode_order_tracking_order_id', (string) $number ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own order-number lookup filter.

			$match   .= ' OR order_id IN ( %d, %d )';
			$params[] = $number;
			$params[] = $resolved ? $resolved : $number;
		}

		$where .= ' AND ( ' . $match . ' )';
	}

	if ( ! empty( $filters['customer'] ) ) {
		$where   .= ' AND user_id = %d';
		$params[] = (int) $filters['customer'];
	}

	if ( '' !== $filters['type'] ) {
		$where   .= ' AND type = %s';
		$params[] = $filters['type'];
	}

	if ( '' !== $filters['date_from'] ) {
		$where   .= ' AND created_at >= %s';
		$params[] = $filters['date_from'] . ' 00:00:00';
	}

	if ( '' !== $filters['date_to'] ) {
		$where   .= ' AND created_at <= %s';
		$params[] = $filters['date_to'] . ' 23:59:59';
	}

	return array( $where, $params );
}

/**
 * Build the Type filter dropdown options (value => label) from the credit
 * activity types actually present in the log, labelled via the reports meta map.
 *
 * @return array
 */
function sscp_activity_type_filter_options() {
	global $wpdb;

	$labels = array();
	foreach ( sscp_get_report_type_meta() as $meta_type => $meta ) {
		$labels[ $meta_type ] = isset( $meta['label'] ) ? $meta['label'] : ucwords( str_replace( '_', ' ', $meta_type ) );
	}

	$table = sscp_log_table();
	$types = wp_cache_get( 'sscp_activity_log_types', 'sscp' );
	if ( false === $types ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Trusted table; result cached below.
		$types = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT type FROM %i ORDER BY type ASC', $table ) );
		$types = is_array( $types ) ? $types : array();
		wp_cache_set( 'sscp_activity_log_types', $types, 'sscp', 300 );
	}

	$options = array();
	foreach ( $types as $type ) {
		$type = (string) $type;
		if ( '' === $type ) {
			continue;
		}
		$options[ $type ] = isset( $labels[ $type ] ) ? $labels[ $type ] : ucwords( str_replace( '_', ' ', $type ) );
	}

	return $options;
}

/**
 * Admin link to the order a log row was recorded against.
 *
 * Cached per request: a page of log rows often points at the same order more
 * than once (a capture and its later refund).
 *
 * @param int $order_id Order ID.
 * @return string Escaped HTML, or '' for no order.
 */
function sscp_admin_log_order_link( $order_id ) {
	static $cache = array();

	$order_id = absint( $order_id );
	if ( ! $order_id ) {
		return '';
	}

	if ( isset( $cache[ $order_id ] ) ) {
		return $cache[ $order_id ];
	}

	$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;

	// A refund has no edit screen of its own; open the order it belongs to.
	if ( $order instanceof WC_Order_Refund ) {
		$order = wc_get_order( $order->get_parent_id() );
	}

	if ( $order instanceof WC_Order ) {
		$html = sprintf(
			'<a href="%s">%s</a>',
			// Resolves to the HPOS orders screen or the legacy post editor, whichever the store uses.
			esc_url( $order->get_edit_order_url() ),
			/* translators: %s: order number. */
			esc_html( sprintf( __( 'Order #%s', 'relywp-store-credit-wallet' ), $order->get_order_number() ) )
		);
	} else {
		// The order has since been deleted. Keep its number so the entry can still be traced.
		/* translators: %s: order ID. */
		$html = esc_html( sprintf( __( 'Order #%s (deleted)', 'relywp-store-credit-wallet' ), $order_id ) );
	}

	$cache[ $order_id ] = $html;

	return $html;
}

/**
 * Admin link to the voucher a log row was recorded against.
 *
 * Links to the Vouchers list searched for the code rather than the coupon editor,
 * which refuses to open a used or cancelled voucher (those sit in the trash).
 *
 * @param int $voucher_id Voucher (coupon) ID.
 * @return string Escaped HTML, or '' for no voucher.
 */
function sscp_admin_log_voucher_link( $voucher_id ) {
	static $cache = array();

	$voucher_id = absint( $voucher_id );
	if ( ! $voucher_id ) {
		return '';
	}

	if ( isset( $cache[ $voucher_id ] ) ) {
		return $cache[ $voucher_id ];
	}

	$voucher = function_exists( 'sscp_get_voucher' ) ? sscp_get_voucher( $voucher_id ) : null;

	if ( $voucher && '' !== (string) $voucher->code ) {
		$html = sprintf(
			'<a href="%s" title="%s"><code>%s</code></a>',
			esc_url(
				add_query_arg(
					array(
						'page' => 'sscp-vouchers',
						's'    => rawurlencode( $voucher->code ),
					),
					admin_url( 'admin.php' )
				)
			),
			esc_attr__( 'View voucher', 'relywp-store-credit-wallet' ),
			esc_html( $voucher->code )
		);
	} else {
		$html = esc_html__( 'Voucher (deleted)', 'relywp-store-credit-wallet' );
	}

	$cache[ $voucher_id ] = $html;

	return $html;
}

/**
 * The order and/or voucher a log row was recorded against, as admin links.
 *
 * @param object $log Log row.
 * @return string Escaped HTML.
 */
function sscp_admin_log_links_html( $log ) {
	$links = array_filter(
		array(
			sscp_admin_log_order_link( isset( $log->order_id ) ? $log->order_id : 0 ),
			sscp_admin_log_voucher_link( isset( $log->voucher_id ) ? $log->voucher_id : 0 ),
		)
	);

	if ( ! $links ) {
		return '&ndash;';
	}

	return '<span class="sscp-log-links">' . implode( '<br />', $links ) . '</span>';
}

/**
 * When a log row was recorded: the date, with the time on its own line.
 *
 * Splitting them keeps a narrow date column from wrapping mid-time.
 *
 * @param object $log Log row.
 * @return string Escaped HTML.
 */
function sscp_admin_log_date_html( $log ) {
	return sprintf(
		'<span class="sscp-log-date">%1$s</span><span class="sscp-log-time">%2$s</span>',
		esc_html( mysql2date( get_option( 'date_format' ), $log->created_at ) ),
		esc_html( mysql2date( get_option( 'time_format' ), $log->created_at ) )
	);
}

/**
 * Name of the staff member recorded against a log row.
 *
 * @param object $log Log row.
 * @return string Plain text, or '' when none was recorded.
 */
function sscp_log_actor_name( $log ) {
	$actor_id = sscp_log_actor_id( $log );
	if ( ! $actor_id ) {
		return '';
	}

	$actor = get_userdata( $actor_id );

	/* translators: %d: user ID of a staff account that no longer exists. */
	return $actor ? $actor->display_name : sprintf( __( 'Deleted user #%d', 'relywp-store-credit-wallet' ), $actor_id );
}

/**
 * "By <staff member>" line for a log row.
 *
 * @param object $log Log row.
 * @return string Escaped HTML, or '' when none was recorded.
 */
function sscp_admin_log_actor_html( $log ) {
	$name = sscp_log_actor_name( $log );
	if ( '' === $name ) {
		return '';
	}

	return sprintf(
		'<span class="sscp-log-actor">%s</span>',
		/* translators: %s: name of the staff member who made the change. */
		esc_html( sprintf( __( 'By %s', 'relywp-store-credit-wallet' ), $name ) )
	);
}

/**
 * Render the Activity page.
 */
function sscp_activity_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	$table = new SSCP_Activity_List_Table();

	sscp_render_admin_header( esc_html__( 'Activity', 'relywp-store-credit-wallet' ) );

	$table->prepare_items();

	$filters       = sscp_get_activity_filters();
	$type_options  = sscp_activity_type_filter_options();
	$has_filters   = ( '' !== $filters['search'] || '' !== $filters['type'] || '' !== $filters['date_from'] || '' !== $filters['date_to'] || $filters['customer'] );
	$customer_user = $filters['customer'] ? get_userdata( $filters['customer'] ) : false;
	?>
	<div class="wrap sscp-admin-page">
		<?php if ( $filters['customer'] ) : ?>
			<div class="notice notice-info inline sscp-activity-customer-notice">
				<p>
					<?php if ( $customer_user ) : ?>
						<?php
						printf(
							/* translators: 1: customer name, 2: customer email. */
							esc_html__( 'Showing activity for %1$s (%2$s).', 'relywp-store-credit-wallet' ),
							'<strong>' . esc_html( $customer_user->display_name ) . '</strong>',
							esc_html( $customer_user->user_email )
						);
						?>
						<a href="<?php echo esc_url( sscp_get_customer_overview_url( $customer_user->ID ) ); ?>"><?php esc_html_e( 'View customer', 'relywp-store-credit-wallet' ); ?></a>
						&middot;
					<?php else : ?>
						<?php
						/* translators: %d: user ID. */
						echo esc_html( sprintf( __( 'Showing activity for user #%d, who no longer exists.', 'relywp-store-credit-wallet' ), $filters['customer'] ) );
						?>
					<?php endif; ?>
					<a href="<?php echo esc_url( remove_query_arg( array( 'customer', 'paged' ) ) ); ?>"><?php esc_html_e( 'Show all customers', 'relywp-store-credit-wallet' ); ?></a>
				</p>
			</div>
		<?php endif; ?>

		<form method="get" class="sscp-activity-filter-form">
			<input type="hidden" name="page" value="sscp-activity" />
			<div class="sscp-activity-filters alignleft actions">
				<label for="sscp-customer-filter" class="screen-reader-text"><?php esc_html_e( 'Filter by customer', 'relywp-store-credit-wallet' ); ?></label>
				<select name="customer" id="sscp-customer-filter" class="wc-customer-search" style="width:240px;" data-placeholder="<?php esc_attr_e( 'All customers', 'relywp-store-credit-wallet' ); ?>" data-allow_clear="true">
					<option value=""></option>
					<?php if ( $customer_user ) : ?>
						<option value="<?php echo esc_attr( $customer_user->ID ); ?>" selected="selected">
							<?php
							// Same "Name (#ID – email)" label WooCommerce's customer search returns.
							echo esc_html( sprintf( '%1$s (#%2$d – %3$s)', $customer_user->display_name, $customer_user->ID, $customer_user->user_email ) );
							?>
						</option>
					<?php endif; ?>
				</select>

				<label for="sscp-type-filter" class="screen-reader-text"><?php esc_html_e( 'Filter by type', 'relywp-store-credit-wallet' ); ?></label>
				<select name="type_filter" id="sscp-type-filter">
					<option value=""><?php esc_html_e( 'All types', 'relywp-store-credit-wallet' ); ?></option>
					<?php foreach ( $type_options as $type_value => $type_label ) : ?>
						<option value="<?php echo esc_attr( $type_value ); ?>" <?php selected( $filters['type'], $type_value ); ?>><?php echo esc_html( $type_label ); ?></option>
					<?php endforeach; ?>
				</select>

				<label for="sscp-from" class="screen-reader-text"><?php esc_html_e( 'From date', 'relywp-store-credit-wallet' ); ?></label>
				<input type="date" id="sscp-from" name="sscp_from" value="<?php echo esc_attr( $filters['date_from'] ); ?>" placeholder="<?php esc_attr_e( 'From', 'relywp-store-credit-wallet' ); ?>" />

				<label for="sscp-to" class="screen-reader-text"><?php esc_html_e( 'To date', 'relywp-store-credit-wallet' ); ?></label>
				<input type="date" id="sscp-to" name="sscp_to" value="<?php echo esc_attr( $filters['date_to'] ); ?>" placeholder="<?php esc_attr_e( 'To', 'relywp-store-credit-wallet' ); ?>" />

				<?php submit_button( esc_html__( 'Filter', 'relywp-store-credit-wallet' ), '', 'sscp_filter', false ); ?>
				<?php if ( $has_filters ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=sscp-activity' ) ); ?>" class="button"><?php esc_html_e( 'Reset', 'relywp-store-credit-wallet' ); ?></a>
				<?php endif; ?>
				<?php
				sscp_render_export_button( 'activity', array_filter( array(
					's'           => $filters['search'],
					'type_filter' => $filters['type'],
					'sscp_from'   => $filters['date_from'],
					'sscp_to'     => $filters['date_to'],
					'customer'    => $filters['customer'] ? (string) $filters['customer'] : '',
				) ) );
				?>
			</div>
			<?php $table->search_box( esc_html__( 'Search Activity', 'relywp-store-credit-wallet' ), 'sscp-activity-search' ); ?>
		</form>

		<form method="post">
			<input type="hidden" name="page" value="sscp-activity" />
			<?php
			// Preserve the active filters across bulk actions and pagination.
			$sscp_persist = array(
				's'           => $filters['search'],
				'type_filter' => $filters['type'],
				'sscp_from'   => $filters['date_from'],
				'sscp_to'     => $filters['date_to'],
				'customer'    => $filters['customer'] ? (string) $filters['customer'] : '',
			);
			foreach ( $sscp_persist as $sscp_key => $sscp_val ) {
				if ( '' !== $sscp_val ) {
					printf( '<input type="hidden" name="%s" value="%s" />', esc_attr( $sscp_key ), esc_attr( $sscp_val ) );
				}
			}
			$table->display();
			?>
		</form>
	</div>
	<?php
}
