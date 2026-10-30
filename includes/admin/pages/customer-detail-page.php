<?php
/**
 * Admin: Customer Overview detail page.
 *
 * Mirrors the layout of the customer overview screen with stats, balances,
 * credit activity, recent orders and vouchers for a single customer.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Aggregate a customer's lifetime received / redeemed credit from the log.
 *
 * Credit the customer moved between their own buckets - converting a voucher to
 * balance, or minting a voucher from it - is logged on both sides so the history
 * timeline reads correctly, but it is the same money in a different form. Counting
 * it here would report a 10 voucher converted to balance as 20 received and 10
 * redeemed, so those types are excluded. Gifts are kept: credit arriving from
 * another customer really was received by this one.
 *
 * @param int $user_id User ID.
 * @return array { earned: float, redeemed: float }
 */
function sscp_get_user_credit_totals( $user_id ) {
	global $wpdb;

	$user_id = absint( $user_id );
	$table   = sscp_log_table();

	$totals = array(
		'earned'   => 0.0,
		'redeemed' => 0.0,
	);

	if ( ! $user_id ) {
		return $totals;
	}

	list( $exclude, $exclude_params ) = sscp_log_exclude_types_sql( sscp_credit_self_transfer_types() );

	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $exclude holds only placeholders; their values are bound from $exclude_params.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Trusted internal table; values prepared.
	$earned = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COALESCE(SUM(amount),0) FROM %i WHERE user_id = %d AND amount > 0" . $exclude,
			array_merge( array( $table, $user_id ), $exclude_params )
		)
	);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Trusted internal table; values prepared.
	$redeemed = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COALESCE(SUM(amount),0) FROM %i WHERE user_id = %d AND amount < 0" . $exclude,
			array_merge( array( $table, $user_id ), $exclude_params )
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

	$totals['earned']   = round( (float) $earned, 2 );
	$totals['redeemed'] = round( abs( (float) $redeemed ), 2 );

	return $totals;
}

/**
 * Build the reusable inline "manage credit" control markup.
 *
 * @param int         $user_id       User ID.
 * @param string      $nonce         Manage-credit nonce.
 * @param string      $context       'compact' (list table) or 'panel' (sidebar).
 * @param string|null $customer_name Customer display name, when the caller already has it.
 * @return string
 */
function sscp_build_credit_actions_html( $user_id, $nonce, $context = 'compact', $customer_name = null ) {
	$user_id      = absint( $user_id );
	$panel        = ( 'panel' === $context );
	$add_class    = $panel ? 'button button-primary sscp-add-credit' : 'button button-small sscp-add-credit';
	$remove_class = $panel ? 'button sscp-remove-credit' : 'button button-small sscp-remove-credit';

	if ( null === $customer_name ) {
		$user          = get_userdata( $user_id );
		$customer_name = $user ? ( $user->display_name ? $user->display_name : $user->user_login ) : '';
	}

	// The name and context let admin-customer.js confirm a change with the
	// customer it applies to - in the Customers list every row has these
	// controls, so it is easy to type into the wrong one.
	ob_start();
	?>
	<div class="sscp-credit-actions" data-user-id="<?php echo esc_attr( $user_id ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" data-customer="<?php echo esc_attr( $customer_name ); ?>" data-context="<?php echo esc_attr( $panel ? 'panel' : 'compact' ); ?>">
		<div class="sscp-credit-controls">
			<input type="number" class="sscp-credit-input" placeholder="0.00" min="0" step="0.01" />
			<input type="text" class="sscp-credit-reason" placeholder="<?php esc_attr_e( 'Reason (optional)', 'relywp-store-credit-wallet' ); ?>" />
			<div class="sscp-credit-buttons">
				<button type="button" class="<?php echo esc_attr( $add_class ); ?>"><?php esc_html_e( 'Add', 'relywp-store-credit-wallet' ); ?></button>
				<button type="button" class="<?php echo esc_attr( $remove_class ); ?>"><?php esc_html_e( 'Remove', 'relywp-store-credit-wallet' ); ?></button>
			</div>
		</div>
		<div class="sscp-credit-loading"><span class="spinner is-active"></span></div>
	</div>
	<?php
	return ob_get_clean();
}

/**
 * Render the Customer Overview page.
 */
function sscp_customer_detail_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'relywp-store-credit-wallet' ) );
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified below.
	$user_id = isset( $_GET['user_id'] ) ? absint( $_GET['user_id'] ) : 0;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified immediately after.
	$nonce   = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';

	if ( ! $user_id || ! $nonce || ! wp_verify_nonce( $nonce, 'sscp_customer_detail_view_' . $user_id ) ) {
		wp_die( esc_html__( 'Invalid request.', 'relywp-store-credit-wallet' ) );
	}

	$user = get_userdata( $user_id );
	if ( ! $user ) {
		wp_die( esc_html__( 'Customer not found.', 'relywp-store-credit-wallet' ) );
	}

	$account_balance = sscp_get_balance( $user_id );
	$voucher_credit  = sscp_get_total_voucher_credit( $user_id );
	$total_available = sscp_get_total_available_credit( $user_id );
	$totals          = sscp_get_user_credit_totals( $user_id );
	$credit_label    = sscp_credit_label();

	$total_spend = 0.0;
	$last_order  = null;
	if ( function_exists( 'wc_get_customer_total_spent' ) ) {
		$total_spend = (float) wc_get_customer_total_spent( $user_id );
	}
	if ( function_exists( 'wc_get_customer_last_order' ) ) {
		$last_order = wc_get_customer_last_order( $user_id );
	}

	$recent_orders = array();
	if ( function_exists( 'wc_get_orders' ) ) {
		$recent_orders = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'limit'       => 10,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);
	}

	$log_limit  = 15;
	$credit_log = sscp_get_user_log( $user_id, $log_limit, 0 );
	$log_total  = count( $credit_log ) < $log_limit ? count( $credit_log ) : sscp_count_user_log( $user_id );
	$vouchers   = sscp_get_user_vouchers( $user_id, 'any' );

	$registered_date = $user->user_registered ? date_i18n( get_option( 'date_format' ), strtotime( $user->user_registered ) ) : '';
	$last_order_date = '';
	if ( $last_order && $last_order->get_date_created() ) {
		$last_order_date = $last_order->get_date_created()->date_i18n( get_option( 'date_format' ) );
	}

	$back_url     = admin_url( 'admin.php?page=sscp-customers' );
	$edit_url     = get_edit_user_link( $user_id );
	$credit_nonce = wp_create_nonce( 'sscp_manage_credit_action' );

	// The Expiring Credit tab only exists when the premium FIFO expiry feature is
	// active, so both the tab and its panel are gated on the same check.
	$expiring_on = function_exists( 'sscp_fifo_enabled' ) && sscp_fifo_enabled() && function_exists( 'sscp_render_expiring_credits' );

	sscp_render_admin_header( esc_html__( 'Customer Overview', 'relywp-store-credit-wallet' ) );
	?>
	<div class="wrap sscp-admin-page sscp-customer-detail">
		<div class="sscp-customer-detail__toolbar">
			<a class="button" href="<?php echo esc_url( $back_url ); ?>">
				<span class="dashicons dashicons-arrow-left-alt2"></span>
				<?php esc_html_e( 'Back to Customers', 'relywp-store-credit-wallet' ); ?>
			</a>
		</div>

		<?php
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice flag.
		$sscp_voucher_notice = isset( $_GET['sscp-voucher'] ) ? sanitize_key( wp_unslash( $_GET['sscp-voucher'] ) ) : '';
		if ( 'created' === $sscp_voucher_notice ) :
			?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Gift voucher created and assigned to this customer.', 'relywp-store-credit-wallet' ); ?></p></div>
		<?php elseif ( 'error' === $sscp_voucher_notice ) : ?>
			<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The gift voucher could not be created. Please check the amount and try again.', 'relywp-store-credit-wallet' ); ?></p></div>
		<?php endif; ?>

		<div class="sscp-customer-layout">
			<div class="sscp-customer-main">
				<div class="sscp-customer-hero">
					<div class="sscp-customer-hero__profile">
						<?php echo wp_kses_post( get_avatar( $user_id, 72 ) ); ?>
						<div class="sscp-customer-hero__meta">
							<h1><?php echo esc_html( $user->display_name ); ?></h1>
							<p><?php echo esc_html( $user->user_email ); ?></p>
						</div>
					</div>
					<div class="sscp-customer-hero__right">
						<?php if ( $edit_url ) : ?>
							<a class="button" href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit User', 'relywp-store-credit-wallet' ); ?></a>
						<?php endif; ?>
					</div>
				</div>

				<div class="sscp-customer-stats">
					<div class="sscp-stat-card">
						<span class="sscp-stat-card__label"><span class="dashicons dashicons-money-alt"></span><?php esc_html_e( 'Total Received', 'relywp-store-credit-wallet' ); ?></span>
						<span class="sscp-stat-card__value sscp-earned-value" data-user-id="<?php echo esc_attr( $user_id ); ?>"><?php echo wp_kses_post( sscp_format_credit( $totals['earned'] ) ); ?></span>
					</div>
					<div class="sscp-stat-card">
						<span class="sscp-stat-card__label"><span class="dashicons dashicons-vault"></span><?php esc_html_e( 'Account Credit', 'relywp-store-credit-wallet' ); ?></span>
						<span class="sscp-stat-card__value sscp-account-display" data-user-id="<?php echo esc_attr( $user_id ); ?>"><span class="sscp-account-value"><?php echo wp_kses_post( sscp_format_credit( $account_balance ) ); ?></span></span>
						<?php
						if ( function_exists( 'sscp_fifo_enabled' ) && sscp_fifo_enabled() && $account_balance > 0 ) {
							$next_expiry = sscp_fifo_get_next_expiry( $user_id );
							if ( $next_expiry && ! empty( $next_expiry['timestamp'] ) ) {
								printf(
									'<span class="sscp-stat-card__sub">%s</span>',
									sprintf(
										/* translators: 1: formatted credit amount, 2: expiry date */
										esc_html__( 'Next %1$s expires %2$s', 'relywp-store-credit-wallet' ),
										esc_html( wp_strip_all_tags( sscp_format_credit( $next_expiry['amount'] ) ) ),
										esc_html( wp_date( get_option( 'date_format' ), $next_expiry['timestamp'] ) )
									)
								);
							}
						}
						?>
					</div>
					<div class="sscp-stat-card">
						<span class="sscp-stat-card__label"><span class="dashicons dashicons-tickets-alt"></span><?php esc_html_e( 'Voucher Credit', 'relywp-store-credit-wallet' ); ?></span>
						<span class="sscp-stat-card__value"><?php echo wp_kses_post( sscp_format_credit( $voucher_credit ) ); ?></span>
					</div>
					<div class="sscp-stat-card">
						<span class="sscp-stat-card__label"><span class="dashicons dashicons-redo"></span><?php esc_html_e( 'Total Redeemed', 'relywp-store-credit-wallet' ); ?></span>
						<span class="sscp-stat-card__value sscp-redeemed-value" data-user-id="<?php echo esc_attr( $user_id ); ?>"><?php echo wp_kses_post( sscp_format_credit( $totals['redeemed'] ) ); ?></span>
					</div>
					<div class="sscp-stat-card">
						<span class="sscp-stat-card__label"><span class="dashicons dashicons-cart"></span><?php esc_html_e( 'Total Spend', 'relywp-store-credit-wallet' ); ?></span>
						<span class="sscp-stat-card__value"><?php echo wp_kses_post( sscp_format_credit( $total_spend ) ); ?></span>
					</div>
				</div>

				<div class="sscp-cd-tabs-nav" role="tablist" aria-label="<?php esc_attr_e( 'Customer sections', 'relywp-store-credit-wallet' ); ?>">
					<button type="button" class="sscp-cd-tab is-active" id="sscp-cd-tab-activity" data-cdpanel="activity" role="tab" aria-selected="true" aria-controls="sscp-cd-panel-activity"><span class="dashicons dashicons-list-view"></span> <?php esc_html_e( 'Credit Activity', 'relywp-store-credit-wallet' ); ?></button>
					<?php if ( $expiring_on ) : ?>
						<button type="button" class="sscp-cd-tab" id="sscp-cd-tab-expiring" data-cdpanel="expiring" role="tab" aria-selected="false" aria-controls="sscp-cd-panel-expiring"><span class="dashicons dashicons-clock"></span> <?php esc_html_e( 'Expiring Credit', 'relywp-store-credit-wallet' ); ?></button>
					<?php endif; ?>
					<button type="button" class="sscp-cd-tab" id="sscp-cd-tab-orders" data-cdpanel="orders" role="tab" aria-selected="false" aria-controls="sscp-cd-panel-orders"><span class="dashicons dashicons-cart"></span> <?php esc_html_e( 'Recent Orders', 'relywp-store-credit-wallet' ); ?></button>
					<button type="button" class="sscp-cd-tab" id="sscp-cd-tab-vouchers" data-cdpanel="vouchers" role="tab" aria-selected="false" aria-controls="sscp-cd-panel-vouchers"><span class="dashicons dashicons-tickets-alt"></span> <?php esc_html_e( 'Vouchers', 'relywp-store-credit-wallet' ); ?></button>
				</div>

				<?php // Each panel is titled by its tab, so it carries no heading of its own. ?>
				<div class="sscp-panel sscp-cd-section" id="sscp-cd-panel-activity" data-cdpanel="activity" role="tabpanel" aria-labelledby="sscp-cd-tab-activity" tabindex="0">
					<div class="sscp-table-wrap">
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Date', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Type', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Amount', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Balance After', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Order / Voucher', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Note', 'relywp-store-credit-wallet' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php echo wp_kses_post( sscp_build_customer_detail_credit_rows( $credit_log ) ); ?>
							</tbody>
						</table>
					</div>
					<?php if ( $log_total > 0 ) : ?>
						<p class="sscp-cd-activity-footer">
							<?php if ( $log_total > count( $credit_log ) ) : ?>
								<span>
									<?php
									echo esc_html(
										sprintf(
											/* translators: 1: number of entries shown, 2: total number of entries. */
											__( 'Showing the %1$s most recent of %2$s entries.', 'relywp-store-credit-wallet' ),
											number_format_i18n( count( $credit_log ) ),
											number_format_i18n( $log_total )
										)
									);
									?>
								</span>
							<?php endif; ?>
							<a href="<?php echo esc_url( sscp_activity_customer_url( $user_id ) ); ?>">
								<?php esc_html_e( 'View all activity, search and export', 'relywp-store-credit-wallet' ); ?>
								<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
							</a>
						</p>
					<?php endif; ?>
				</div>

				<?php if ( $expiring_on ) : ?>
				<div class="sscp-panel sscp-cd-section sscp-hidden" id="sscp-cd-panel-expiring" data-cdpanel="expiring" role="tabpanel" aria-labelledby="sscp-cd-tab-expiring" tabindex="0">
					<?php echo wp_kses( sscp_render_expiring_credits( $user_id, 'admin' ), sscp_kses_allowed_html() ); ?>
				</div>
				<?php endif; ?>

				<div class="sscp-panel sscp-cd-section sscp-hidden" id="sscp-cd-panel-orders" data-cdpanel="orders" role="tabpanel" aria-labelledby="sscp-cd-tab-orders" tabindex="0">
					<div class="sscp-table-wrap">
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Order', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Date', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Status', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Total', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Credit Used', 'relywp-store-credit-wallet' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php echo wp_kses_post( sscp_build_customer_detail_orders_rows( $recent_orders, $user_id ) ); ?>
							</tbody>
						</table>
					</div>
				</div>

				<div class="sscp-panel sscp-cd-section sscp-hidden" id="sscp-cd-panel-vouchers" data-cdpanel="vouchers" role="tabpanel" aria-labelledby="sscp-cd-tab-vouchers" tabindex="0">
					<div class="sscp-table-wrap">
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Code', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Initial', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Remaining', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Status', 'relywp-store-credit-wallet' ); ?></th>
									<th><?php esc_html_e( 'Expires', 'relywp-store-credit-wallet' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php echo wp_kses_post( sscp_build_customer_detail_voucher_rows( $vouchers ) ); ?>
							</tbody>
						</table>
					</div>
				</div>
			</div>

			<div class="sscp-customer-sidebar">
				<div class="sscp-panel sscp-credit-adjust">
					<h2><span class="dashicons dashicons-admin-generic"></span><?php esc_html_e( 'Adjust Credit', 'relywp-store-credit-wallet' ); ?></h2>
					<?php echo wp_kses( sscp_build_credit_actions_html( $user_id, $credit_nonce, 'panel' ), sscp_customer_detail_allowed_html() ); ?>
				</div>

				<?php if ( sscp_voucher_credit_enabled() ) : ?>
				<div class="sscp-panel sscp-gift-voucher">
					<h2><span class="dashicons dashicons-tickets-alt"></span><?php esc_html_e( 'Gift Voucher', 'relywp-store-credit-wallet' ); ?></h2>
					<p class="sscp-gift-voucher__intro"><?php esc_html_e( 'Generate a credit voucher assigned to this customer.', 'relywp-store-credit-wallet' ); ?></p>
					<form method="post" class="sscp-gift-voucher-form">
						<?php wp_nonce_field( 'sscp_customer_voucher_action', 'sscp_customer_voucher_nonce' ); ?>
						<input type="hidden" name="sscp_create_customer_voucher" value="1" />
						<input type="hidden" name="sscp_cv_user" value="<?php echo esc_attr( $user_id ); ?>" />

						<div class="sscp-field">
							<label for="sscp_cv_amount"><?php esc_html_e( 'Amount', 'relywp-store-credit-wallet' ); ?> <span class="sscp-required">*</span></label>
							<input type="number" step="0.01" min="0" id="sscp_cv_amount" name="sscp_cv_amount" required />
						</div>

						<div class="sscp-field">
							<label for="sscp_cv_expiry"><?php esc_html_e( 'Expires in (days)', 'relywp-store-credit-wallet' ); ?></label>
							<input type="number" step="1" min="0" id="sscp_cv_expiry" name="sscp_cv_expiry" placeholder="<?php esc_attr_e( 'Leave blank for default', 'relywp-store-credit-wallet' ); ?>" />
						</div>

						<div class="sscp-field">
							<label for="sscp_cv_note"><?php esc_html_e( 'Note', 'relywp-store-credit-wallet' ); ?></label>
							<input type="text" id="sscp_cv_note" name="sscp_cv_note" placeholder="<?php esc_attr_e( 'Optional internal note', 'relywp-store-credit-wallet' ); ?>" />
						</div>

						<button type="submit" class="button button-primary"><?php esc_html_e( 'Create Gift Voucher', 'relywp-store-credit-wallet' ); ?></button>
					</form>
				</div>
				<?php endif; ?>

				<div class="sscp-panel">
					<h2><span class="dashicons dashicons-admin-users"></span><?php esc_html_e( 'Account Information', 'relywp-store-credit-wallet' ); ?></h2>
					<ul class="sscp-details-list">
						<li><span><?php esc_html_e( 'Registered', 'relywp-store-credit-wallet' ); ?></span><strong><?php echo esc_html( $registered_date ); ?></strong></li>
						<li><span><?php esc_html_e( 'Last Order', 'relywp-store-credit-wallet' ); ?></span><strong><?php echo $last_order_date ? esc_html( $last_order_date ) : esc_html__( 'None', 'relywp-store-credit-wallet' ); ?></strong></li>
						<li><span><?php esc_html_e( 'Username', 'relywp-store-credit-wallet' ); ?></span><strong><?php echo esc_html( $user->user_login ); ?></strong></li>
						<li><span><?php esc_html_e( 'Email', 'relywp-store-credit-wallet' ); ?></span><strong><?php echo esc_html( $user->user_email ); ?></strong></li>
					</ul>
				</div>
			</div>
		</div>
	</div>
	<?php
}

/**
 * Allowed HTML for the manage-credit control markup passed through wp_kses.
 *
 * @return array
 */
function sscp_customer_detail_allowed_html() {
	return array(
		'div'    => array( 'class' => true, 'data-user-id' => true, 'data-nonce' => true, 'data-customer' => true, 'data-context' => true ),
		'input'  => array( 'type' => true, 'class' => true, 'placeholder' => true, 'min' => true, 'step' => true, 'value' => true ),
		'button' => array( 'type' => true, 'class' => true ),
		'span'   => array( 'class' => true ),
	);
}

/**
 * Build credit activity rows.
 *
 * @param array $logs Log rows.
 * @return string
 */
function sscp_build_customer_detail_credit_rows( $logs ) {
	if ( empty( $logs ) ) {
		return '<tr><td colspan="6">' . esc_html__( 'No credit activity yet.', 'relywp-store-credit-wallet' ) . '</td></tr>';
	}

	$rows = '';
	foreach ( $logs as $log ) {
		$amount    = (float) $log->amount;
		$amount_cl = $amount >= 0 ? 'sscp-amount-positive' : 'sscp-amount-negative';
		$amount_h  = sprintf( '<span class="%s">%s%s</span>', esc_attr( $amount_cl ), $amount >= 0 ? '+' : '', wp_kses_post( sscp_format_credit( $amount ) ) );
		$type      = ucfirst( str_replace( '_', ' ', $log->type ) );
		$actor     = sscp_admin_log_actor_html( $log );

		$rows .= sprintf(
			'<tr><td>%s</td><td><span class="sscp-credit-type">%s</span></td><td>%s</td><td>%s</td><td>%s</td><td>%s%s%s</td></tr>',
			esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $log->created_at ) ),
			esc_html( $type ),
			$amount_h,
			wp_kses_post( sscp_format_credit( $log->balance_after ) ),
			sscp_admin_log_links_html( $log ),
			esc_html( $log->note ),
			$actor && '' !== $log->note ? '<br />' : '',
			$actor
		);
	}

	return $rows;
}

/**
 * Build recent-order rows.
 *
 * @param array $orders  WC_Order objects.
 * @param int   $user_id User ID.
 * @return string
 */
function sscp_build_customer_detail_orders_rows( $orders, $user_id ) {
	if ( empty( $orders ) ) {
		return '<tr><td colspan="5">' . esc_html__( 'No orders found for this customer.', 'relywp-store-credit-wallet' ) . '</td></tr>';
	}

	$rows = '';
	foreach ( $orders as $order ) {
		if ( ! $order instanceof WC_Order ) {
			continue;
		}

		$order_id = $order->get_id();
		// get_edit_order_url() resolves to the HPOS orders screen or the legacy post
		// editor, whichever the store is using; a hardcoded post.php link 404s on HPOS.
		$order_link = method_exists( $order, 'get_edit_order_url' )
			? $order->get_edit_order_url()
			: admin_url( 'post.php?post=' . $order_id . '&action=edit' );
		$order_date   = $order->get_date_created();
		$status_label = function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $order->get_status() ) : $order->get_status();
		$total        = function_exists( 'wc_price' ) ? wc_price( $order->get_total() ) : sscp_format_credit( (float) $order->get_total() );

		$credit_used = (float) $order->get_meta( '_sscp_credit_redeemed' );
		$credit_disp = $credit_used > 0 ? sscp_format_credit( $credit_used ) : esc_html__( '-', 'relywp-store-credit-wallet' );

		$rows .= sprintf(
			'<tr><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
			esc_url( $order_link ),
			esc_html( '#' . $order_id ),
			$order_date ? esc_html( $order_date->date_i18n( get_option( 'date_format' ) ) ) : esc_html__( '-', 'relywp-store-credit-wallet' ),
			esc_html( $status_label ),
			wp_kses_post( $total ),
			wp_kses_post( $credit_disp )
		);
	}

	return $rows;
}

/**
 * Build voucher rows.
 *
 * @param array $vouchers Voucher objects.
 * @return string
 */
function sscp_build_customer_detail_voucher_rows( $vouchers ) {
	if ( empty( $vouchers ) ) {
		return '<tr><td colspan="5">' . esc_html__( 'No vouchers for this customer.', 'relywp-store-credit-wallet' ) . '</td></tr>';
	}

	$rows = '';
	foreach ( $vouchers as $voucher ) {
		$status        = isset( $voucher->status ) ? $voucher->status : 'active';
		$status_label  = ucfirst( $status );
		$expires       = ! empty( $voucher->date_expires ) ? date_i18n( get_option( 'date_format' ), strtotime( $voucher->date_expires ) ) : esc_html__( 'Never', 'relywp-store-credit-wallet' );

		$rows .= sprintf(
			'<tr><td><code>%s</code></td><td>%s</td><td>%s</td><td><span class="sscp-voucher-status is-%s">%s</span></td><td>%s</td></tr>',
			esc_html( $voucher->code ),
			wp_kses_post( sscp_format_credit( $voucher->initial_amount ) ),
			wp_kses_post( sscp_format_credit( $voucher->remaining_amount ) ),
			esc_attr( $status ),
			esc_html( $status_label ),
			esc_html( $expires )
		);
	}

	return $rows;
}

/**
 * AJAX: add or remove account credit from the Customers / Overview screens.
 */
function sscp_ajax_update_customer_credit() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( esc_html__( 'Permission denied.', 'relywp-store-credit-wallet' ) );
	}

	$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
	if ( ! wp_verify_nonce( $nonce, 'sscp_manage_credit_action' ) ) {
		wp_send_json_error( esc_html__( 'Security check failed.', 'relywp-store-credit-wallet' ) );
	}

	$user_id   = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
	$amount    = isset( $_POST['amount'] ) ? sscp_sanitize_amount_input( sanitize_text_field( wp_unslash( $_POST['amount'] ) ) ) : 0;
	$direction = isset( $_POST['direction'] ) ? sanitize_key( wp_unslash( $_POST['direction'] ) ) : 'add';
	$reason    = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';

	if ( ! $user_id || ! get_userdata( $user_id ) ) {
		wp_send_json_error( esc_html__( 'Invalid customer.', 'relywp-store-credit-wallet' ) );
	}

	if ( $amount <= 0 ) {
		wp_send_json_error( esc_html__( 'Please enter a valid amount.', 'relywp-store-credit-wallet' ) );
	}

	$note = $reason ? $reason : __( 'Manual adjustment', 'relywp-store-credit-wallet' );

	if ( 'remove' === $direction ) {
		sscp_deduct_credit( $user_id, $amount, $note, array( 'type' => 'admin' ) );
	} else {
		sscp_add_credit( $user_id, $amount, $note, array( 'type' => 'admin' ) );
	}

	$totals = sscp_get_user_credit_totals( $user_id );

	wp_send_json_success(
		array(
			'account_html'  => sscp_format_credit( sscp_get_balance( $user_id ) ),
			'total_html'    => sscp_format_credit( sscp_get_total_available_credit( $user_id ) ),
			'earned_html'   => sscp_format_credit( $totals['earned'] ),
			'redeemed_html' => sscp_format_credit( $totals['redeemed'] ),
		)
	);
}
add_action( 'wp_ajax_sscp_update_customer_credit', 'sscp_ajax_update_customer_credit' );

/**
 * Handle the Gift Voucher form on the Customer Overview page.
 */
function sscp_handle_customer_detail_voucher_create() {
	if ( empty( $_POST['sscp_create_customer_voucher'] ) ) {
		return;
	}

	// Scoped to the Customer Overview screen, so an unrelated admin request carrying
	// the same key is ignored rather than being wp_die()d by the referer check.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page detection; the nonce is verified below.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'sscp-customer' !== $page ) {
		return;
	}

	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	check_admin_referer( 'sscp_customer_voucher_action', 'sscp_customer_voucher_nonce' );

	$user_id     = isset( $_POST['sscp_cv_user'] ) ? absint( $_POST['sscp_cv_user'] ) : 0;
	$amount      = isset( $_POST['sscp_cv_amount'] ) ? sscp_sanitize_amount_input( sanitize_text_field( wp_unslash( $_POST['sscp_cv_amount'] ) ) ) : 0;
	$note        = isset( $_POST['sscp_cv_note'] ) ? sanitize_text_field( wp_unslash( $_POST['sscp_cv_note'] ) ) : '';
	$expiry_days = isset( $_POST['sscp_cv_expiry'] ) ? absint( $_POST['sscp_cv_expiry'] ) : 0;

	$result = 'error';

	if ( $user_id && get_userdata( $user_id ) && $amount > 0 ) {
		$voucher_id = sscp_create_voucher(
			array(
				'user_id'      => $user_id,
				'amount'       => $amount,
				'source'       => 'admin',
				'note'         => $note,
				'date_expires' => $expiry_days ? sscp_calc_expiry_date( $expiry_days ) : null,
			)
		);

		if ( ! is_wp_error( $voucher_id ) ) {
			do_action( 'sscp_voucher_issued_to_user', $voucher_id, $user_id );
			$result = 'created';
		}
	}

	$redirect = add_query_arg(
		array(
			'page'         => 'sscp-customer',
			'user_id'      => $user_id,
			'nonce'        => wp_create_nonce( 'sscp_customer_detail_view_' . $user_id ),
			'sscp-voucher' => $result,
		),
		admin_url( 'admin.php' )
	);

	wp_safe_redirect( $redirect );
	exit;
}
add_action( 'admin_init', 'sscp_handle_customer_detail_voucher_create' );
