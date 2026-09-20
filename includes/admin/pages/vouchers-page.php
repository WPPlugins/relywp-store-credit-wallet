<?php
/**
 * Admin: Vouchers page (list and create credit vouchers).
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
 * List table for credit vouchers (WooCommerce coupons flagged as vouchers).
 */
class SSCP_Vouchers_List_Table extends WP_List_Table {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'sscp_voucher',
				'plural'   => 'sscp_vouchers',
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
			'cb'        => '<input type="checkbox" />',
			'code'      => esc_html__( 'Code', 'relywp-store-credit-wallet' ),
			'customer'  => esc_html__( 'Customer', 'relywp-store-credit-wallet' ),
			'initial'   => esc_html__( 'Initial', 'relywp-store-credit-wallet' ),
			'remaining' => esc_html__( 'Remaining', 'relywp-store-credit-wallet' ),
			'status'    => esc_html__( 'Status', 'relywp-store-credit-wallet' ),
			'source'    => esc_html__( 'Source', 'relywp-store-credit-wallet' ),
			'created'   => esc_html__( 'Created', 'relywp-store-credit-wallet' ),
			'expires'   => esc_html__( 'Expires', 'relywp-store-credit-wallet' ),
		);
	}

	/**
	 * Sortable columns. Second tuple element = sort descending on first click.
	 *
	 * @return array
	 */
	public function get_sortable_columns() {
		return array(
			'code'      => array( 'code', false ),
			'initial'   => array( 'initial', true ),
			'remaining' => array( 'remaining', true ),
			'created'   => array( 'created', true ),
		);
	}

	/**
	 * The primary column.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'code';
	}

	/**
	 * Bulk actions.
	 *
	 * @return array
	 */
	public function get_bulk_actions() {
		return array(
			'delete' => esc_html__( 'Delete', 'relywp-store-credit-wallet' ),
		);
	}

	/**
	 * Placeholder when there are no vouchers.
	 */
	public function no_items() {
		esc_html_e( 'No vouchers created yet.', 'relywp-store-credit-wallet' );
	}

	/**
	 * Checkbox column.
	 *
	 * @param object $item Voucher.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="voucher[]" value="%d" />', esc_attr( $item->id ) );
	}

	/**
	 * Code column with row actions.
	 *
	 * @param object $item Voucher.
	 * @return string
	 */
	protected function column_code( $item ) {
		// Depleted and cancelled vouchers live in the trash, which WordPress refuses to
		// open in the post editor - so don't offer an Edit link that only dead-ends.
		$is_trashed = in_array( $item->status, array( 'used', 'cancelled' ), true );
		$edit_link  = $is_trashed ? '' : get_edit_post_link( $item->id );
		$delete_url = wp_nonce_url(
			add_query_arg(
				array(
					'page'                => 'sscp-vouchers',
					'sscp_delete_voucher' => $item->id,
				),
				admin_url( 'admin.php' )
			),
			'sscp_delete_voucher_' . $item->id
		);

		$actions = array();
		if ( $edit_link ) {
			$actions['edit'] = sprintf( '<a href="%s">%s</a>', esc_url( $edit_link ), esc_html__( 'Edit', 'relywp-store-credit-wallet' ) );
		}
		$actions['delete'] = sprintf(
			'<a href="%s" class="submitdelete" onclick="return confirm(\'%s\');">%s</a>',
			esc_url( $delete_url ),
			esc_js( __( 'Delete this voucher?', 'relywp-store-credit-wallet' ) ),
			esc_html__( 'Delete', 'relywp-store-credit-wallet' )
		);

		return sprintf(
			'<strong><code>%s</code></strong>%s',
			esc_html( $item->code ),
			$this->row_actions( $actions )
		);
	}

	/**
	 * Customer column.
	 *
	 * @param object $item Voucher.
	 * @return string
	 */
	protected function column_customer( $item ) {
		if ( ! $item->user_id ) {
			return esc_html__( 'Unassigned', 'relywp-store-credit-wallet' );
		}

		$user = get_userdata( $item->user_id );
		if ( ! $user ) {
			return esc_html__( 'Unassigned', 'relywp-store-credit-wallet' );
		}

		$edit_user = get_edit_user_link( $item->user_id );
		if ( $edit_user ) {
			return sprintf( '<a href="%s">%s</a>', esc_url( $edit_user ), esc_html( $user->display_name ) );
		}

		return esc_html( $user->display_name );
	}

	/**
	 * Initial amount column.
	 *
	 * @param object $item Voucher.
	 * @return string
	 */
	protected function column_initial( $item ) {
		return wp_kses_post( sscp_format_credit( $item->initial_amount ) );
	}

	/**
	 * Remaining amount column.
	 *
	 * @param object $item Voucher.
	 * @return string
	 */
	protected function column_remaining( $item ) {
		return wp_kses_post( sscp_format_credit( $item->remaining_amount ) );
	}

	/**
	 * Status column.
	 *
	 * @param object $item Voucher.
	 * @return string
	 */
	protected function column_status( $item ) {
		return sprintf(
			'<span class="sscp-status sscp-status--%s">%s</span>',
			esc_attr( $item->status ),
			esc_html( ucfirst( $item->status ) )
		);
	}

	/**
	 * Source column.
	 *
	 * @param object $item Voucher.
	 * @return string
	 */
	protected function column_source( $item ) {
		return $item->source ? esc_html( ucfirst( str_replace( '_', ' ', $item->source ) ) ) : '&ndash;';
	}

	/**
	 * Created column.
	 *
	 * @param object $item Voucher.
	 * @return string
	 */
	protected function column_created( $item ) {
		return $item->date_created ? esc_html( mysql2date( get_option( 'date_format' ), $item->date_created ) ) : '&ndash;';
	}

	/**
	 * Expires column.
	 *
	 * @param object $item Voucher.
	 * @return string
	 */
	protected function column_expires( $item ) {
		return $item->date_expires
			? esc_html( mysql2date( get_option( 'date_format' ), $item->date_expires ) )
			: esc_html__( 'Never', 'relywp-store-credit-wallet' );
	}

	/**
	 * Fallback column renderer.
	 *
	 * @param object $item        Voucher.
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
		return array( 'wp-list-table', 'widefat', 'fixed', 'striped', 'sscp-vouchers-table' );
	}

	/**
	 * Load and prepare voucher rows.
	 */
	public function prepare_items() {
		$columns               = $this->get_columns();
		$hidden                = array();
		$sortable              = $this->get_sortable_columns();
		$this->_column_headers = array( $columns, $hidden, $sortable );

		$per_page     = 20;
		$current_page = $this->get_pagenum();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search filter.
		$search = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only sort.
		$orderby = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only sort.
		$order = ( isset( $_REQUEST['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_REQUEST['order'] ) ) ) ) ? 'ASC' : 'DESC';

		// The credit-voucher flag is always required; sorting by an amount adds a
		// second, numeric-cast meta clause referenced by orderby.
		$meta_query = array(
			'relation'    => 'AND',
			'flag_clause' => array(
				'key'   => '_sscp_credit_voucher',
				'value' => 'yes',
			),
		);

		// A depleted or cancelled voucher is moved to the trash so it can no longer be
		// applied (see sscp_update_voucher_remaining() / sscp_update_voucher_status()),
		// so trashed coupons must be included or the list could only ever show active
		// vouchers - hiding every "Used" and "Cancelled" row from the merchant.
		$args = array(
			'post_type'      => 'shop_coupon',
			'post_status'    => array( 'publish', 'draft', 'trash' ),
			'posts_per_page' => $per_page,
			'paged'          => $current_page,
			'fields'         => 'ids',
		);

		switch ( $orderby ) {
			case 'code':
				$args['orderby'] = 'title';
				$args['order']   = $order;
				break;
			case 'created':
				$args['orderby'] = 'date';
				$args['order']   = $order;
				break;
			case 'initial':
				$meta_query['amount_clause'] = array(
					'key'     => '_sscp_initial_amount',
					'compare' => 'EXISTS',
					'type'    => 'DECIMAL(20,4)',
				);
				$args['orderby'] = array( 'amount_clause' => $order );
				break;
			case 'remaining':
				$meta_query['amount_clause'] = array(
					'key'     => 'coupon_amount',
					'compare' => 'EXISTS',
					'type'    => 'DECIMAL(20,4)',
				);
				$args['orderby'] = array( 'amount_clause' => $order );
				break;
			default:
				$args['orderby'] = 'ID';
				$args['order']   = 'DESC';
				break;
		}

		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin-only voucher list: the coupon flag can only be selected through meta, and the result set is paginated.
		$args['meta_query'] = $meta_query;

		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		$query = new WP_Query( $args );

		$items = array();
		foreach ( $query->posts as $voucher_id ) {
			$voucher = sscp_get_voucher( $voucher_id );
			if ( $voucher ) {
				$items[] = $voucher;
			}
		}

		$this->items = $items;

		$this->set_pagination_args(
			array(
				'total_items' => (int) $query->found_posts,
				'per_page'    => $per_page,
				'total_pages' => max( 1, (int) $query->max_num_pages ),
			)
		);
	}

}

/**
 * Handle voucher create / delete actions.
 *
 * Runs on admin_init - before any page output - so every branch can finish with a
 * redirect. The bulk delete in particular cannot live in the list table's
 * process_bulk_action(): that is invoked from the page callback, by which point
 * WordPress has already printed the admin header and the redirect would fail.
 */
function sscp_handle_voucher_actions() {
	if ( ! is_admin() || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page detection; each action verifies its own nonce below.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

	// Every branch below belongs to the Vouchers screen. Without this gate they run
	// on any admin request that happens to carry a matching key, so an unrelated form
	// posting `sscp_create_voucher` would hit check_admin_referer() and wp_die() the
	// page instead of being ignored.
	if ( 'sscp-vouchers' !== $page ) {
		return;
	}

	// Bulk delete from the vouchers list. WordPress posts the chosen bulk action in
	// `action` (top select) or `action2` (bottom select), with '-1' meaning "no action".
	if ( ! empty( $_POST['voucher'] ) ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified below, once this is confirmed to be our bulk action.
		$bulk_action = '';
		foreach ( array( 'action', 'action2' ) as $sscp_action_field ) {
			// is_string() guards sanitize_key() against a malformed array payload.
			if ( isset( $_POST[ $sscp_action_field ] ) && is_string( $_POST[ $sscp_action_field ] ) && '-1' !== $_POST[ $sscp_action_field ] ) {
				$bulk_action = sanitize_key( wp_unslash( $_POST[ $sscp_action_field ] ) );
				break;
			}
		}
		$sscp_bulk_ids = array_map( 'absint', (array) wp_unslash( $_POST['voucher'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( 'delete' === $bulk_action ) {
			// Must match the nonce printed by sscp_vouchers_page(), which uses the list
			// table's plural name ('sscp_vouchers').
			check_admin_referer( 'bulk-sscp_vouchers' );

			foreach ( $sscp_bulk_ids as $sscp_voucher_id ) {
				if ( $sscp_voucher_id > 0 ) {
					sscp_delete_voucher( $sscp_voucher_id );
				}
			}

			wp_safe_redirect( add_query_arg( array( 'page' => 'sscp-vouchers', 'sscp-voucher' => 'deleted' ), admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	// Create voucher.
	if ( ! empty( $_POST['sscp_create_voucher'] ) ) {
		check_admin_referer( 'sscp_create_voucher_action', 'sscp_voucher_nonce' );

		$amount      = isset( $_POST['sscp_voucher_amount'] ) ? sscp_sanitize_amount_input( sanitize_text_field( wp_unslash( $_POST['sscp_voucher_amount'] ) ) ) : 0;
		$user_id     = isset( $_POST['sscp_voucher_user'] ) ? absint( $_POST['sscp_voucher_user'] ) : 0;
		$note        = isset( $_POST['sscp_voucher_note'] ) ? sanitize_text_field( wp_unslash( $_POST['sscp_voucher_note'] ) ) : '';
		$expiry_days = isset( $_POST['sscp_voucher_expiry'] ) ? absint( $_POST['sscp_voucher_expiry'] ) : 0;

		$result = 'error';

		if ( $amount > 0 ) {
			$voucher_id = sscp_create_voucher( array(
				'user_id'      => $user_id,
				'amount'       => $amount,
				'source'       => 'admin',
				'note'         => $note,
				'date_expires' => $expiry_days ? sscp_calc_expiry_date( $expiry_days ) : null,
			) );

			if ( ! is_wp_error( $voucher_id ) ) {
				$result = 'created';
				if ( $user_id ) {
					do_action( 'sscp_voucher_issued_to_user', $voucher_id, $user_id );
				}
			}
		}

		wp_safe_redirect( add_query_arg( array( 'page' => 'sscp-vouchers', 'sscp-voucher' => $result ), admin_url( 'admin.php' ) ) );
		exit;
	}

	// Delete a single voucher.
	if ( isset( $_GET['sscp_delete_voucher'] ) && isset( $_GET['_wpnonce'] ) ) {
		$voucher_id = absint( $_GET['sscp_delete_voucher'] );
		if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'sscp_delete_voucher_' . $voucher_id ) ) {
			sscp_delete_voucher( $voucher_id );
			wp_safe_redirect( add_query_arg( array( 'page' => 'sscp-vouchers', 'sscp-voucher' => 'deleted' ), admin_url( 'admin.php' ) ) );
			exit;
		}
	}
}
add_action( 'admin_init', 'sscp_handle_voucher_actions' );

/**
 * Render the Vouchers page.
 */
function sscp_vouchers_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	// Bulk actions are processed on admin_init (see sscp_handle_voucher_actions()).
	$table = new SSCP_Vouchers_List_Table();

	sscp_render_admin_header( esc_html__( 'Vouchers', 'relywp-store-credit-wallet' ) );

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice flag.
	$notice = isset( $_GET['sscp-voucher'] ) ? sanitize_key( wp_unslash( $_GET['sscp-voucher'] ) ) : '';

	$table->prepare_items();
	?>
	<div class="wrap sscp-admin-page">
		<?php if ( 'created' === $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Voucher created.', 'relywp-store-credit-wallet' ); ?></p></div>
		<?php elseif ( 'deleted' === $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Voucher deleted.', 'relywp-store-credit-wallet' ); ?></p></div>
		<?php elseif ( 'error' === $notice ) : ?>
			<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The voucher could not be created. Please check the amount and try again.', 'relywp-store-credit-wallet' ); ?></p></div>
		<?php endif; ?>

		<details class="sscp-voucher-create">
			<summary class="sscp-voucher-create__toggle button">
				<span class="sscp-voucher-create__toggle-text"><?php esc_html_e( 'Create a Credit Voucher', 'relywp-store-credit-wallet' ); ?></span> +
			</summary>

			<div class="sscp-voucher-create__panel">
				<form method="post" class="sscp-create-voucher-form">
					<?php wp_nonce_field( 'sscp_create_voucher_action', 'sscp_voucher_nonce' ); ?>
					<input type="hidden" name="sscp_create_voucher" value="1" />

					<div class="sscp-voucher-create__grid">
						<div class="sscp-field">
							<label for="sscp_voucher_amount"><?php esc_html_e( 'Amount', 'relywp-store-credit-wallet' ); ?> <span class="sscp-required">*</span></label>
							<input type="number" step="0.01" min="0" id="sscp_voucher_amount" name="sscp_voucher_amount" required />
						</div>

						<div class="sscp-field sscp-field--wide">
							<label for="sscp_voucher_user"><?php esc_html_e( 'Assign to customer', 'relywp-store-credit-wallet' ); ?></label>
							<select id="sscp_voucher_user" name="sscp_voucher_user" class="wc-customer-search" style="width:100%;" data-placeholder="<?php esc_attr_e( 'Unassigned (anyone can redeem the code)', 'relywp-store-credit-wallet' ); ?>" data-allow_clear="true">
								<option value=""></option>
							</select>
						</div>

						<div class="sscp-field">
							<label for="sscp_voucher_expiry"><?php esc_html_e( 'Expires after (days)', 'relywp-store-credit-wallet' ); ?></label>
							<input type="number" step="1" min="0" id="sscp_voucher_expiry" name="sscp_voucher_expiry" placeholder="<?php esc_attr_e( 'Never', 'relywp-store-credit-wallet' ); ?>" />
						</div>

						<div class="sscp-field sscp-field--wide">
							<label for="sscp_voucher_note"><?php esc_html_e( 'Note', 'relywp-store-credit-wallet' ); ?></label>
							<input type="text" id="sscp_voucher_note" name="sscp_voucher_note" placeholder="<?php esc_attr_e( 'Optional internal note', 'relywp-store-credit-wallet' ); ?>" />
						</div>
					</div>

					<div class="sscp-voucher-create__actions">
						<button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Create Voucher', 'relywp-store-credit-wallet' ); ?></button>
					</div>
				</form>
			</div>
		</details>

		<form method="get">
			<input type="hidden" name="page" value="sscp-vouchers" />
			<?php $table->search_box( esc_html__( 'Search Vouchers', 'relywp-store-credit-wallet' ), 'sscp-voucher-search' ); ?>
		</form>

		<form method="post">
			<?php
			wp_nonce_field( 'bulk-' . $table->_args['plural'] );
			$table->display();
			?>
		</form>
	</div>
	<?php
}
