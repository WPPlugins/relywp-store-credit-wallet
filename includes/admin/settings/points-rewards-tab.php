<?php
/**
 * Points and Rewards integration settings tab.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether the Simple Points and Rewards plugin is active.
 *
 * @return bool
 */
function sscp_is_points_rewards_active() {
	return function_exists( 'spar_fs' )
		|| defined( 'SPAR_VERSION' )
		|| apply_filters( 'sscp_points_rewards_active', false );
}

/**
 * Render the Points and Rewards settings tab.
 */
function sscp_settings_tab_points_rewards() {
	$active = sscp_is_points_rewards_active();

	// Steps describing how the two plugins work together. All configuration
	// happens inside the Simple Points and Rewards plugin.
	$steps = array(
		array(
			'icon'  => 'awards',
			'title' => __( 'Customers earn points', 'relywp-store-credit-wallet' ),
			'desc'  => __( 'Simple Points and Rewards awards loyalty points for purchases, account sign-ups, reviews, referrals, and more.', 'relywp-store-credit-wallet' ),
		),
		array(
			'icon'  => 'cart',
			'title' => __( 'Add a store credit reward', 'relywp-store-credit-wallet' ),
			'desc'  => __( 'In Simple Points and Rewards, create a reward that gives store credit when redeemed - either a credit voucher or a top-up to their account balance.', 'relywp-store-credit-wallet' ),
		),
		array(
			'icon'  => 'money-alt',
			'title' => __( 'Points become store credit', 'relywp-store-credit-wallet' ),
			'desc'  => __( 'Customers redeem their points for that reward and instantly receive store credit they can spend at checkout - managed here in RelyWP Store Credit.', 'relywp-store-credit-wallet' ),
		),
	);
	?>
	<h3><?php esc_html_e( 'Points and Rewards', 'relywp-store-credit-wallet' ); ?></h3>
	<p><?php esc_html_e( 'Store credit pairs perfectly with our Simple Points and Rewards plugin. Let customers earn loyalty points as they shop, then redeem those points for store credit vouchers or account balance they can spend with you.', 'relywp-store-credit-wallet' ); ?></p>

	<?php if ( $active ) : ?>
		<?php sscp_section_open( esc_html__( 'Points and Rewards Integration', 'relywp-store-credit-wallet' ), esc_html__( 'Simple Points and Rewards is active. Here is how to let customers turn their points into store credit.', 'relywp-store-credit-wallet' ), 'sscp-settings-section--master' ); ?>
			<div class="sscp-pr-status-bar">
				<span class="sscp-pr-status-pill sscp-pr-status-pill--active">
					<span class="sscp-pr-status-dot" aria-hidden="true"></span>
					<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
					<?php esc_html_e( 'Simple Points and Rewards Connected', 'relywp-store-credit-wallet' ); ?>
				</span>
				<span class="sscp-pr-status-subtext"><?php esc_html_e( 'Seamless two-way bridge active: loyalty points can convert directly into store credit vouchers or account balance.', 'relywp-store-credit-wallet' ); ?></span>
			</div>

			<div class="sscp-pr-steps-grid" role="list">
				<?php foreach ( $steps as $index => $step ) : ?>
					<div class="sscp-pr-step-card" role="listitem">
						<div class="sscp-pr-step-header">
							<span class="sscp-pr-step-badge">
								<?php
								/* translators: %d: step number. */
								printf( esc_html__( 'Step %d', 'relywp-store-credit-wallet' ), absint( $index + 1 ) );
								?>
							</span>
							<span class="sscp-pr-step-icon" aria-hidden="true"><span class="dashicons dashicons-<?php echo esc_attr( $step['icon'] ); ?>"></span></span>
						</div>
						<h4 class="sscp-pr-step-title"><?php echo esc_html( $step['title'] ); ?></h4>
						<p class="sscp-pr-step-desc"><?php echo esc_html( $step['desc'] ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>

			<div class="sscp-pr-info-card">
				<span class="dashicons dashicons-info" aria-hidden="true"></span>
				<div class="sscp-pr-info-text">
					<strong><?php esc_html_e( 'Automatic Configuration', 'relywp-store-credit-wallet' ); ?></strong>
					<p><?php esc_html_e( 'Everything is configured inside the Simple Points and Rewards plugin - rewards created there will automatically issue store credit vouchers or fund customer account balances.', 'relywp-store-credit-wallet' ); ?></p>
				</div>
			</div>

			<p class="sscp-pr-actions">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=spar-settings' ) ); ?>" class="button button-primary sscp-pr-btn">
					<span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>
					<span class="sscp-pr-btn-text"><?php esc_html_e( 'Open Points and Rewards Settings', 'relywp-store-credit-wallet' ); ?></span>
					<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
				</a>
			</p>
		<?php sscp_section_close(); ?>
	<?php else : ?>
		<div class="sscp-settings-section sscp-pr-promo-section">
			<div class="sscp-pr-promo-header">
				<div class="sscp-pr-promo-titles">
					<span class="sscp-pr-promo-badge"><?php esc_html_e( 'Recommended Pairing', 'relywp-store-credit-wallet' ); ?></span>
					<h4><?php esc_html_e( 'Add a Loyalty Points Program to Your Store', 'relywp-store-credit-wallet' ); ?></h4>
					<p><?php esc_html_e( 'Simple Points and Rewards adds a complete loyalty system that pairs natively with RelyWP Store Credit so customers can earn points as they shop and redeem them for store credit.', 'relywp-store-credit-wallet' ); ?></p>
				</div>
				<div class="sscp-pr-promo-icon-art" aria-hidden="true">
					<span class="dashicons dashicons-awards"></span>
				</div>
			</div>

			<div class="sscp-pr-feature-grid">
				<div class="sscp-pr-feature-item">
					<span class="sscp-pr-check-icon"><span class="dashicons dashicons-yes"></span></span>
					<div class="sscp-pr-feature-body">
						<strong><?php esc_html_e( 'Reward Everyday Actions', 'relywp-store-credit-wallet' ); ?></strong>
						<p><?php esc_html_e( 'Award points for purchases, account registrations, reviews, referrals, and birthdays.', 'relywp-store-credit-wallet' ); ?></p>
					</div>
				</div>
				<div class="sscp-pr-feature-item">
					<span class="sscp-pr-check-icon"><span class="dashicons dashicons-yes"></span></span>
					<div class="sscp-pr-feature-body">
						<strong><?php esc_html_e( 'Points to Store Credit', 'relywp-store-credit-wallet' ); ?></strong>
						<p><?php esc_html_e( 'Let customers redeem loyalty points for store credit vouchers or account balance.', 'relywp-store-credit-wallet' ); ?></p>
					</div>
				</div>
				<div class="sscp-pr-feature-item">
					<span class="sscp-pr-check-icon"><span class="dashicons dashicons-yes"></span></span>
					<div class="sscp-pr-feature-body">
						<strong><?php esc_html_e( 'Custom Earning & Redemption Rates', 'relywp-store-credit-wallet' ); ?></strong>
						<p><?php esc_html_e( 'Set your own points values, minimum spend thresholds, and tier multipliers.', 'relywp-store-credit-wallet' ); ?></p>
					</div>
				</div>
				<div class="sscp-pr-feature-item">
					<span class="sscp-pr-check-icon"><span class="dashicons dashicons-yes"></span></span>
					<div class="sscp-pr-feature-body">
						<strong><?php esc_html_e( 'Encourage Repeat Purchases', 'relywp-store-credit-wallet' ); ?></strong>
						<p><?php esc_html_e( 'Gamify the customer experience and dramatically increase customer lifetime value.', 'relywp-store-credit-wallet' ); ?></p>
					</div>
				</div>
			</div>

			<div class="sscp-pr-promo-footer">
				<a href="https://relywp.com/plugins/simple-points-rewards-woocommerce/" target="_blank" rel="noopener" class="button button-primary button-hero sscp-pr-promo-btn">
					<span class="sscp-pr-btn-text"><?php esc_html_e( 'Get Simple Points and Rewards', 'relywp-store-credit-wallet' ); ?></span>
					<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
				</a>
				<span class="sscp-pr-promo-guarantee">
					<span class="dashicons dashicons-shield"></span>
					<?php esc_html_e( '14-day money-back guarantee with priority support', 'relywp-store-credit-wallet' ); ?>
				</span>
			</div>
		</div>
	<?php endif; ?>
	<?php
}
