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
		return esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $item->created_at ) );
	}

	/**
	 * Customer column.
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

		$edit_user = get_edit_user_link( $item->user_id );
		if ( $edit_user ) {
			return sprintf( '<a href="%s">%s</a>', esc_url( $edit_user ), esc_html( $user->display_name ) );
		}

		return esc_html( $user->display_name );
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
	 * Note column.
	 *
	 * @param object $item Log row.
	 * @return string
	 */
	protected function column_note( $item ) {
		return esc_html( $item->note );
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

		$filters              = sscp_get_activity_filters();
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
 * @return array { search: string, type: string, date_from: string, date_to: string }
 */
function sscp_get_activity_filters() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
	$search = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
	$type   = isset( $_REQUEST['type_filter'] ) ? sanitize_key( wp_unslash( $_REQUEST['type_filter'] ) ) : '';
	$from   = isset( $_REQUEST['sscp_from'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['sscp_from'] ) ) : '';
	$to     = isset( $_REQUEST['sscp_to'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['sscp_to'] ) ) : '';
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
		$like     = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
		$where   .= ' AND ( type LIKE %s OR note LIKE %s )';
		$params[] = $like;
		$params[] = $like;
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
 * Render the Activity page.
 */
function sscp_activity_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	$table = new SSCP_Activity_List_Table();

	sscp_render_admin_header( esc_html__( 'Activity', 'relywp-store-credit-wallet' ) );

	$table->prepare_items();

	$filters      = sscp_get_activity_filters();
	$type_options = sscp_activity_type_filter_options();
	$has_filters  = ( '' !== $filters['search'] || '' !== $filters['type'] || '' !== $filters['date_from'] || '' !== $filters['date_to'] );
	?>
	<div class="wrap sscp-admin-page">
		<form method="get" class="sscp-activity-filter-form">
			<input type="hidden" name="page" value="sscp-activity" />
			<div class="sscp-activity-filters alignleft actions">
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
