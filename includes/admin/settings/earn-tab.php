<?php
/**
 * How credit is received (earning) settings tab.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the earning settings tab.
 */
function sscp_settings_tab_earn() {
	?>
	<h3><?php esc_html_e( 'Credit Topup', 'relywp-store-credit-wallet' ); ?></h3>
	<p><?php esc_html_e( 'Manage how customers top up and receive their store credit.', 'relywp-store-credit-wallet' ); ?></p>

	<?php sscp_section_open( esc_html__( 'Default Credit Type', 'relywp-store-credit-wallet' ), esc_html__( 'When both credit types are enabled, choose which one customers receive by default whenever credit is awarded (if not specified otherwise).', 'relywp-store-credit-wallet' ), 'sscp-settings-section--master', 'both' ); ?>
		<?php sscp_field_select( 'credit_delivery_method', __( 'Award new credit as:', 'relywp-store-credit-wallet' ), __( 'The default credit type used when credit is added to a customer.', 'relywp-store-credit-wallet' ) ); ?>
	<?php sscp_section_close(); ?>

	<?php sscp_section_open( esc_html__( 'Buy Store Credit (Top-up)', 'relywp-store-credit-wallet' ), esc_html__( 'Let customers purchase credit and have it added to their account.', 'relywp-store-credit-wallet' ) ); ?>
		<p><?php esc_html_e( 'Place the [sscp_credit_topup] shortcode on any page to show the top-up form.', 'relywp-store-credit-wallet' ); ?></p>
		<p><?php esc_html_e( 'The top-up form will also show on the "my account" store credit dashboard page if enabled.', 'relywp-store-credit-wallet' ); ?></p>
		<?php sscp_field_toggle( 'enable_credit_topup', __( 'Allow customers to purchase store credit', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_toggle_extra_open( 'enable_credit_topup' ); ?>
			<?php sscp_field_text( 'topup_product_name', __( 'Product name:', 'relywp-store-credit-wallet' ), __( 'Shown in the cart, checkout and order for the purchased credit.', 'relywp-store-credit-wallet' ) ); ?>
			<?php sscp_field_number( 'topup_min_amount', __( 'Minimum top-up amount:', 'relywp-store-credit-wallet' ), array( 'step' => '0.01', 'min' => '0', 'desc' => __( 'Smallest amount of credit a customer can buy at once.', 'relywp-store-credit-wallet' ) ) ); ?>
			<?php sscp_field_number( 'topup_max_amount', __( 'Maximum top-up amount:', 'relywp-store-credit-wallet' ), array( 'step' => '0.01', 'min' => '0', 'desc' => __( 'Largest amount of credit a customer can buy at once. Set 0 for no limit.', 'relywp-store-credit-wallet' ) ) ); ?>
			<?php sscp_requires_open( 'both' ); ?>
				<p class="description"><?php esc_html_e( 'When both account balance and vouchers are enabled, customers choose how to receive their purchase. The pre-selected option follows the Default Credit Type above.', 'relywp-store-credit-wallet' ); ?></p>
			<?php sscp_requires_close(); ?>
		<?php sscp_toggle_extra_close(); ?>
	<?php sscp_section_close(); ?>
	<?php
}
