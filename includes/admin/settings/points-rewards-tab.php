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
			<p class="sscp-integration-status sscp-integration-status--active">
				<span class="dashicons dashicons-yes-alt"></span>
				<?php esc_html_e( 'Simple Points and Rewards detected and connected.', 'relywp-store-credit-wallet' ); ?>
			</p>
			<ol class="sscp-pr-steps">
				<?php $num = 1; foreach ( $steps as $step ) : ?>
					<li class="sscp-pr-step">
						<span class="sscp-pr-step-number" aria-hidden="true"><?php echo esc_html( $num ); ?></span>
						<span class="dashicons dashicons-<?php echo esc_attr( $step['icon'] ); ?>" aria-hidden="true"></span>
						<span class="sscp-pr-step-body">
							<strong><?php echo esc_html( $step['title'] ); ?></strong>
							<span class="sscp-pr-step-desc"><?php echo esc_html( $step['desc'] ); ?></span>
						</span>
					</li>
				<?php $num++; endforeach; ?>
			</ol>
			<p class="description"><?php esc_html_e( 'Everything is configured inside the Simple Points and Rewards plugin - nothing needs to be set up here.', 'relywp-store-credit-wallet' ); ?></p>
			<p>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=spar-settings' ) ); ?>" class="button button-primary button-hero"><?php esc_html_e( 'Open Points and Rewards Settings', 'relywp-store-credit-wallet' ); ?></a>
			</p>
		<?php sscp_section_close(); ?>
	<?php else : ?>
		<div class="sscp-settings-section sscp-giftcard-promo">
			<div class="sscp-settings-section-header">
				<h4><?php esc_html_e( 'Add a Loyalty Points Program', 'relywp-store-credit-wallet' ); ?></h4>
				<p><?php esc_html_e( 'Simple Points and Rewards is not currently installed.', 'relywp-store-credit-wallet' ); ?></p>
			</div>
			<p><?php esc_html_e( 'Simple Points and Rewards adds a complete loyalty program to your WooCommerce store. Customers earn points as they shop and can redeem them for rewards - including store credit vouchers and account balance powered by this plugin.', 'relywp-store-credit-wallet' ); ?></p>
			<ul class="sscp-feature-list">
				<li><span class="dashicons dashicons-yes"></span> <?php esc_html_e( 'Reward purchases, sign-ups, reviews, referrals, and more with points', 'relywp-store-credit-wallet' ); ?></li>
				<li><span class="dashicons dashicons-yes"></span> <?php esc_html_e( 'Let customers redeem points for store credit vouchers or account balance', 'relywp-store-credit-wallet' ); ?></li>
				<li><span class="dashicons dashicons-yes"></span> <?php esc_html_e( 'Set your own points earning rates and redemption values', 'relywp-store-credit-wallet' ); ?></li>
				<li><span class="dashicons dashicons-yes"></span> <?php esc_html_e( 'Encourage repeat purchases and build long-term customer loyalty', 'relywp-store-credit-wallet' ); ?></li>
			</ul>
			<p>
				<a href="https://relywp.com/plugins/simple-points-rewards-woocommerce/" target="_blank" rel="noopener" class="button button-primary button-hero"><?php esc_html_e( 'Get Simple Points and Rewards', 'relywp-store-credit-wallet' ); ?></a>
			</p>
		</div>
	<?php endif; ?>
	<?php
}
