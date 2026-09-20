<?php
/**
 * Admin: Customers page (view balances, adjust credit).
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
 * List table for customers holding store credit.
 */
class SSCP_Customers_List_Table extends WP_List_Table {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'sscp_customer',
				'plural'   => 'sscp_customers',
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
			'customer' => esc_html__( 'Customer', 'relywp-store-credit-wallet' ),
			'account'  => esc_html__( 'Account Credit', 'relywp-store-credit-wallet' ),
			'voucher'  => esc_html__( 'Voucher Credit', 'relywp-store-credit-wallet' ),
			'total'    => esc_html__( 'Total Available', 'relywp-store-credit-wallet' ),
			'stats'    => esc_html__( 'Stats', 'relywp-store-credit-wallet' ),
			'manage'   => esc_html__( 'Manage Credit', 'relywp-store-credit-wallet' ),
			'actions'  => esc_html__( 'Actions', 'relywp-store-credit-wallet' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	public function get_sortable_columns() {
		return array(
			'customer' => array( 'display_name', false ),
			'account'  => array( 'balance', true ),
			'total'    => array( 'total', true ),
		);
	}

	/**
	 * The primary column.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'customer';
	}

	/**
	 * Placeholder when there are no customers.
	 */
	public function no_items() {
		esc_html_e( 'No customers found.', 'relywp-store-credit-wallet' );
	}

	/**
	 * Customer column with avatar, name, email and row actions.
	 *
	 * @param object $item Customer row.
	 * @return string
	 */
	protected function column_customer( $item ) {
		$user_id   = absint( $item->ID );
		$edit_link = get_edit_user_link( $user_id );
		$view_link = sscp_get_customer_overview_url( $user_id );

		$actions = array();
		if ( $edit_link ) {
			$actions['edit'] = sprintf( '<a href="%s">%s</a>', esc_url( $edit_link ), esc_html__( 'Edit User', 'relywp-store-credit-wallet' ) );
		}
		$actions['view'] = sprintf( '<a href="%s">%s</a>', esc_url( $view_link ), esc_html__( 'View Customer', 'relywp-store-credit-wallet' ) );

		$name = sprintf( '<a class="row-title" href="%s">%s</a>', esc_url( $view_link ), esc_html( $item->display_name ) );

		$cell = sprintf(
			'<div class="sscp-customer-cell">%s<div class="sscp-customer-cell__meta">%s<small>%s</small></div></div>',
			get_avatar( $user_id, 40 ),
			$name,
			esc_html( $item->user_email )
		);

		return $cell . $this->row_actions( $actions );
	}

	/**
	 * Account credit column.
	 *
	 * @param object $item Customer row.
	 * @return string
	 */
	protected function column_account( $item ) {
		return sprintf(
			'<span class="sscp-account-display" data-user-id="%d"><span class="sscp-account-value">%s</span></span>',
			absint( $item->ID ),
			wp_kses_post( sscp_format_credit( sscp_get_balance( $item->ID ) ) )
		);
	}

	/**
	 * Active voucher totals for every customer on the current page, keyed by user ID.
	 *
	 * Loaded once in prepare_items() so the three voucher-derived columns below do
	 * not each trigger a full per-customer voucher load.
	 *
	 * @var array
	 */
	protected $voucher_totals = array();

	/**
	 * A customer's active voucher figures from the page-wide lookup.
	 *
	 * @param int $user_id User ID.
	 * @return array { 'total' => float, 'count' => int }
	 */
	protected function voucher_totals_for( $user_id ) {
		$user_id = absint( $user_id );

		if ( isset( $this->voucher_totals[ $user_id ] ) ) {
			return $this->voucher_totals[ $user_id ];
		}

		return array(
			'total' => 0.0,
			'count' => 0,
		);
	}

	/**
	 * Voucher credit column.
	 *
	 * @param object $item Customer row.
	 * @return string
	 */
	protected function column_voucher( $item ) {
		$totals = $this->voucher_totals_for( $item->ID );

		return wp_kses_post( sscp_format_credit( $totals['total'] ) );
	}

	/**
	 * Total available column.
	 *
	 * @param object $item Customer row.
	 * @return string
	 */
	protected function column_total( $item ) {
		// Mirrors sscp_get_total_available_credit(), but reads the voucher side from
		// the page-wide lookup rather than loading this customer's vouchers again.
		$total = 0.0;

		if ( sscp_account_credit_enabled() ) {
			$total += sscp_get_balance( $item->ID );
		}
		if ( sscp_voucher_credit_enabled() ) {
			$totals = $this->voucher_totals_for( $item->ID );
			$total += (float) $totals['total'];
		}

		return sprintf(
			'<span class="sscp-cell-total sscp-total-display" data-user-id="%d"><span class="sscp-total-value">%s</span></span>',
			absint( $item->ID ),
			wp_kses_post( sscp_format_credit( round( $total, 4 ) ) )
		);
	}

	/**
	 * Stats column (earned / redeemed / vouchers).
	 *
	 * @param object $item Customer row.
	 * @return string
	 */
	protected function column_stats( $item ) {
		$user_id  = absint( $item->ID );
		$totals   = sscp_get_user_credit_totals( $user_id );
		$vouchers = $this->voucher_totals_for( $user_id );
		$vouchers = (int) $vouchers['count'];

		return sprintf(
			'<div class="sscp-cell-stats">'
			. '<span>%s <strong class="sscp-earned-value" data-user-id="%d">%s</strong></span>'
			. '<span>%s <strong class="sscp-redeemed-value" data-user-id="%d">%s</strong></span>'
			. '<span>%s <strong>%s</strong></span>'
			. '</div>',
			esc_html__( 'Earned:', 'relywp-store-credit-wallet' ),
			$user_id,
			wp_kses_post( sscp_format_credit( $totals['earned'] ) ),
			esc_html__( 'Redeemed:', 'relywp-store-credit-wallet' ),
			$user_id,
			wp_kses_post( sscp_format_credit( $totals['redeemed'] ) ),
			esc_html__( 'Active vouchers:', 'relywp-store-credit-wallet' ),
			esc_html( number_format_i18n( $vouchers ) )
		);
	}

	/**
	 * Manage credit column (inline add/remove).
	 *
	 * @param object $item Customer row.
	 * @return string
	 */
	protected function column_manage( $item ) {
		$nonce = wp_create_nonce( 'sscp_manage_credit_action' );
		return sscp_build_credit_actions_html( $item->ID, $nonce, 'compact' );
	}

	/**
	 * Actions column (View Customer button).
	 *
	 * @param object $item Customer row.
	 * @return string
	 */
	protected function column_actions( $item ) {
		return sprintf(
			'<a class="button button-primary sscp-view-customer" href="%s">%s</a>',
			esc_url( sscp_get_customer_overview_url( $item->ID ) ),
			esc_html__( 'View Customer', 'relywp-store-credit-wallet' )
		);
	}

	/**
	 * Fallback column renderer.
	 *
	 * @param object $item        Customer row.
	 * @param string $column_name Column key.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		return '';
	}

	/**
	 * Extra filter controls above the table.
	 *
	 * @param string $which Position (top|bottom).
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		$current = isset( $_GET['credit_filter'] ) ? sanitize_key( wp_unslash( $_GET['credit_filter'] ) ) : '';
		?>
		<div class="alignleft actions">
			<select name="credit_filter">
				<option value="" <?php selected( $current, '' ); ?>><?php esc_html_e( 'All customers', 'relywp-store-credit-wallet' ); ?></option>
				<option value="has_credit" <?php selected( $current, 'has_credit' ); ?>><?php esc_html_e( 'Has credit', 'relywp-store-credit-wallet' ); ?></option>
				<option value="no_credit" <?php selected( $current, 'no_credit' ); ?>><?php esc_html_e( 'No credit', 'relywp-store-credit-wallet' ); ?></option>
			</select>
			<?php submit_button( esc_html__( 'Filter', 'relywp-store-credit-wallet' ), '', 'sscp_filter', false ); ?>
		</div>
		<?php
	}

	/**
	 * Table CSS classes.
	 *
	 * @return array
	 */
	protected function get_table_classes() {
		return array( 'wp-list-table', 'widefat', 'fixed', 'striped', 'sscp-customers-table' );
	}

	/**
	 * Load and prepare customer rows.
	 */
	public function prepare_items() {
		global $wpdb;

		$columns               = $this->get_columns();
		$hidden                = array();
		$sortable              = $this->get_sortable_columns();
		$this->_column_headers = array( $columns, $hidden, $sortable );

		$per_page     = 20;
		$current_page = $this->get_pagenum();
		$offset       = ( $current_page - 1 ) * $per_page;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$search = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$filter = isset( $_REQUEST['credit_filter'] ) ? sanitize_key( wp_unslash( $_REQUEST['credit_filter'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only sort.
		$orderby = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : 'balance';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only sort.
		$order = isset( $_REQUEST['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_REQUEST['order'] ) ) ) ? 'ASC' : 'DESC';

		$conds  = array();
		$params = array( $wpdb->usermeta, '_sscp_balance' );

		$join = ' LEFT JOIN %i pm ON u.ID = pm.user_id AND pm.meta_key = %s';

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

		// Sorting by "Total Available" needs each customer's live voucher credit
		// (published credit-voucher coupons, summed by remaining balance) added to
		// their account balance. This mirrors the store-wide "Voucher Credit"
		// figure. The subquery uses only constant table/meta names - no user input.
		//
		// Expired and cancelled vouchers are excluded so the sort agrees with the
		// figures actually rendered in the rows, which come from
		// sscp_get_users_active_voucher_totals() and count only vouchers whose
		// derived status is 'active'. A voucher is not trashed simply for passing
		// its expiry date, so filtering on post_status alone would let dead credit
		// push a customer up the list. `date_expires` is a UTC timestamp, absent or
		// empty when the voucher never expires.
		// The cutoff is PHP's own integer timestamp, cast again on the way in, so it
		// is interpolated rather than bound - the join is concatenated into a query
		// that is prepared once, further down, and a placeholder here would have to
		// thread a value through that call's argument order.
		$voucher_now  = (int) time();
		$voucher_join = " LEFT JOIN (
			SELECT vu.meta_value AS uid, SUM( CAST( va.meta_value AS DECIMAL(20,4) ) ) AS voucher_total
			FROM {$wpdb->posts} vc
			INNER JOIN {$wpdb->postmeta} vf ON vf.post_id = vc.ID AND vf.meta_key = '_sscp_credit_voucher' AND vf.meta_value = 'yes'
			INNER JOIN {$wpdb->postmeta} vu ON vu.post_id = vc.ID AND vu.meta_key = '_sscp_user_id'
			INNER JOIN {$wpdb->postmeta} va ON va.post_id = vc.ID AND va.meta_key = 'coupon_amount'
			LEFT JOIN {$wpdb->postmeta} vx ON vx.post_id = vc.ID AND vx.meta_key = 'date_expires'
			LEFT JOIN {$wpdb->postmeta} vs ON vs.post_id = vc.ID AND vs.meta_key = '_sscp_status'
			WHERE vc.post_type = 'shop_coupon' AND vc.post_status = 'publish'
			  AND ( vs.meta_value IS NULL OR vs.meta_value != 'cancelled' )
			  AND ( vx.meta_value IS NULL OR vx.meta_value = '' OR vx.meta_value + 0 >= {$voucher_now} )
			GROUP BY vu.meta_value
		) vt ON vt.uid = u.ID";

		$data_join = $join;

		if ( 'display_name' === $orderby ) {
			$order_clause = "ORDER BY u.display_name {$order}";
		} elseif ( 'total' === $orderby ) {
			$data_join   .= $voucher_join;
			$order_clause = "ORDER BY ( CAST( COALESCE(pm.meta_value, 0) AS DECIMAL(20,4) ) + COALESCE(vt.voucher_total, 0) ) {$order}";
		} else {
			$order_clause = "ORDER BY CAST(COALESCE(pm.meta_value, 0) AS DECIMAL(20,4)) {$order}";
		}

		// Total count.
		$count_sql = ' SELECT COUNT(DISTINCT u.ID) FROM %i u' . $join . ' WHERE 1=1' . $where;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared inline; table via %i; custom join.
		$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, ...array_merge( array( $wpdb->users ), $params ) ) );

		// Rows.
		$data_sql = ' SELECT u.ID, u.user_login, u.user_email, u.display_name, u.user_registered, COALESCE(pm.meta_value, 0) AS balance FROM %i u' . $data_join . ' WHERE 1=1' . $where . ' ' . $order_clause . ' LIMIT %d OFFSET %d';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared inline; table via %i; custom join.
		$this->items = $wpdb->get_results( $wpdb->prepare( $data_sql, ...array_merge( array( $wpdb->users ), $params, array( $per_page, $offset ) ) ) );

		// Load every row's voucher figures in one pass. Three columns are derived
		// from them, and asking per row runs a full per-customer voucher load each
		// time (see sscp_get_users_active_voucher_totals()).
		$this->voucher_totals = array();
		if ( $this->items ) {
			$this->voucher_totals = sscp_get_users_active_voucher_totals( wp_list_pluck( $this->items, 'ID' ) );
		}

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
 * Build the Customer Overview URL for a user (nonce-protected).
 *
 * @param int $user_id User ID.
 * @return string
 */
function sscp_get_customer_overview_url( $user_id ) {
	$user_id = absint( $user_id );
	return add_query_arg(
		array(
			'page'    => 'sscp-customer',
			'user_id' => $user_id,
			'nonce'   => wp_create_nonce( 'sscp_customer_detail_view_' . $user_id ),
		),
		admin_url( 'admin.php' )
	);
}

/**
 * Handle the manual credit adjustment form submission.
 */
function sscp_handle_customer_credit_adjust() {
	if ( empty( $_POST['sscp_adjust_credit'] ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	check_admin_referer( 'sscp_adjust_credit_action', 'sscp_adjust_credit_nonce' );

	$user_id = isset( $_POST['sscp_user_id'] ) ? absint( $_POST['sscp_user_id'] ) : 0;
	$amount  = isset( $_POST['sscp_amount'] ) ? sscp_sanitize_amount_input( sanitize_text_field( wp_unslash( $_POST['sscp_amount'] ) ) ) : 0;
	$action  = isset( $_POST['sscp_direction'] ) ? sanitize_key( wp_unslash( $_POST['sscp_direction'] ) ) : 'add';
	$note    = isset( $_POST['sscp_note'] ) ? sanitize_text_field( wp_unslash( $_POST['sscp_note'] ) ) : '';

	if ( ! $user_id || ! get_userdata( $user_id ) || $amount <= 0 ) {
		wp_safe_redirect( add_query_arg( array( 'page' => 'sscp-manage-credit', 'sscp-adjust-error' => 'invalid' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	if ( 'remove' === $action ) {
		sscp_deduct_credit( $user_id, $amount, $note ? $note : __( 'Manual adjustment', 'relywp-store-credit-wallet' ), array( 'type' => 'admin' ) );
	} else {
		sscp_add_credit( $user_id, $amount, $note ? $note : __( 'Manual adjustment', 'relywp-store-credit-wallet' ), array( 'type' => 'admin' ) );
	}

	wp_safe_redirect( add_query_arg( array( 'page' => 'sscp-manage-credit', 'sscp-updated' => '1' ), admin_url( 'admin.php' ) ) );
	exit;
}
add_action( 'admin_init', 'sscp_handle_customer_credit_adjust' );

/**
 * Render the Add or Remove Credit page.
 *
 * A dedicated, hidden page reached from the Customers toolbar. Mirrors the Bulk
 * Credit page layout so the two credit tools feel consistent.
 */
function sscp_manage_credit_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	sscp_render_admin_header( esc_html__( 'Add or Remove Credit', 'relywp-store-credit-wallet' ) );

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice flag from redirect.
	$updated = isset( $_GET['sscp-updated'] );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice flag from redirect.
	$error = isset( $_GET['sscp-adjust-error'] ) ? sanitize_key( wp_unslash( $_GET['sscp-adjust-error'] ) ) : '';
	?>
	<div class="wrap sscp-admin-page">
		<p class="sscp-bulk-credit__back">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=sscp-customers' ) ); ?>">
				<span class="dashicons dashicons-arrow-left-alt2"></span>
				<?php esc_html_e( 'Back to Customers', 'relywp-store-credit-wallet' ); ?>
			</a>
		</p>

		<?php if ( $updated ) : ?>
			<div class="updated notice is-dismissible"><p><?php esc_html_e( 'Customer credit updated.', 'relywp-store-credit-wallet' ); ?></p></div>
		<?php elseif ( 'invalid' === $error ) : ?>
			<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Please choose a customer and enter a valid amount.', 'relywp-store-credit-wallet' ); ?></p></div>
		<?php endif; ?>

		<div class="sscp-voucher-create sscp-bulk-credit">
			<div class="sscp-voucher-create__panel">
				<div class="sscp-bulk-credit__header">
					<span class="sscp-bulk-credit__icon dashicons dashicons-money-alt"></span>
					<div class="sscp-bulk-credit__intro">
						<h2><?php esc_html_e( 'Add or Remove Credit', 'relywp-store-credit-wallet' ); ?></h2>
						<p><?php esc_html_e( 'Manually add or remove account credit for a single customer.', 'relywp-store-credit-wallet' ); ?></p>
					</div>
				</div>

				<form method="post" class="sscp-adjust-form">
					<?php wp_nonce_field( 'sscp_adjust_credit_action', 'sscp_adjust_credit_nonce' ); ?>
					<input type="hidden" name="sscp_adjust_credit" value="1" />

					<div class="sscp-voucher-create__grid">
						<div class="sscp-field sscp-field--wide">
							<label for="sscp_user_id"><?php esc_html_e( 'Customer', 'relywp-store-credit-wallet' ); ?> <span class="sscp-required">*</span></label>
							<select id="sscp_user_id" name="sscp_user_id" required class="sscp-user-select wc-customer-search" style="width:100%;" data-placeholder="<?php esc_attr_e( 'Search for a customer…', 'relywp-store-credit-wallet' ); ?>" data-allow_clear="true">
								<option value=""></option>
							</select>
						</div>

						<div class="sscp-field">
							<label for="sscp_amount"><?php esc_html_e( 'Amount', 'relywp-store-credit-wallet' ); ?> <span class="sscp-required">*</span></label>
							<input type="number" step="0.01" min="0" id="sscp_amount" name="sscp_amount" required />
						</div>

						<div class="sscp-field">
							<label><?php esc_html_e( 'Direction', 'relywp-store-credit-wallet' ); ?></label>
							<div class="sscp-radio-row">
								<label><input type="radio" name="sscp_direction" value="add" checked /> <?php esc_html_e( 'Add', 'relywp-store-credit-wallet' ); ?></label>
								<label><input type="radio" name="sscp_direction" value="remove" /> <?php esc_html_e( 'Remove', 'relywp-store-credit-wallet' ); ?></label>
							</div>
						</div>

						<div class="sscp-field sscp-field--wide">
							<label for="sscp_note"><?php esc_html_e( 'Note', 'relywp-store-credit-wallet' ); ?></label>
							<input type="text" id="sscp_note" name="sscp_note" placeholder="<?php esc_attr_e( 'Optional internal note', 'relywp-store-credit-wallet' ); ?>" />
						</div>
					</div>

					<div class="sscp-voucher-create__actions">
						<button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Apply', 'relywp-store-credit-wallet' ); ?></button>
					</div>
				</form>
			</div>
		</div>
	</div>
	<?php
}

/**
 * Render the Customers page.
 */
function sscp_customers_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	$table = new SSCP_Customers_List_Table();

	sscp_render_admin_header( esc_html__( 'Customers', 'relywp-store-credit-wallet' ) );

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice flag.
	$updated = isset( $_GET['sscp-updated'] );

	$table->prepare_items();
	?>
	<div class="wrap sscp-admin-page">
		<?php if ( $updated ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Customer credit updated.', 'relywp-store-credit-wallet' ); ?></p></div>
		<?php endif; ?>

		<?php
		/**
		 * Fires near the top of the Customers page, after core notices.
		 *
		 * Premium features (e.g. Bulk Credit) use this to render their own notices.
		 */
		do_action( 'sscp_customers_page_notices' );
		?>

		<div class="sscp-customers-toolbar">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=sscp-manage-credit' ) ); ?>" class="button sscp-customer-adjust-button">
				<?php esc_html_e( 'Add or Remove Credit', 'relywp-store-credit-wallet' ); ?> +
			</a>

			<?php
			/**
			 * Fires in the Customers page toolbar, after the built-in "Add or Remove
			 * Credit" control. Premium features attach additional action toggles
			 * (e.g. Bulk Credit) here.
			 */
			do_action( 'sscp_customers_page_toolbar' );

			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filter values carried into the nonced export link.
			$sscp_export_args = array_filter( array(
				's'             => isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '',
				'credit_filter' => isset( $_REQUEST['credit_filter'] ) ? sanitize_key( wp_unslash( $_REQUEST['credit_filter'] ) ) : '',
			) );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			sscp_render_export_button( 'customers', $sscp_export_args );
			?>
		</div>

		<form method="get">
			<input type="hidden" name="page" value="sscp-customers" />
			<?php $table->search_box( esc_html__( 'Search Customers', 'relywp-store-credit-wallet' ), 'sscp-customer-search' ); ?>
			<?php $table->display(); ?>
		</form>
	</div>
	<?php
}
