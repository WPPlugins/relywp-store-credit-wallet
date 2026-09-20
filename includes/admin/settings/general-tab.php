<?php
/**
 * General settings tab.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the General settings tab.
 */
function sscp_settings_tab_general() {
	?>
	<h3><?php esc_html_e( 'General Settings', 'relywp-store-credit-wallet' ); ?></h3>
	<p><?php esc_html_e( 'Start here. Choose which credit systems your store offers - you can run one or both at the same time.', 'relywp-store-credit-wallet' ); ?></p>

	<?php sscp_section_open( esc_html__( 'Credit Systems', 'relywp-store-credit-wallet' ), esc_html__( 'Enable one or both credit systems. Each one offers its own way of managing credit.', 'relywp-store-credit-wallet' ), 'sscp-settings-section--master' ); ?>
		<?php sscp_field_toggle( 'enable_account_credit', __( 'Account Balance - store credit attached to a customer account that they apply at checkout', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_field_toggle( 'enable_voucher_credit', __( 'Credit Vouchers - coupon-style codes that carry a balance customers redeem and spend down', 'relywp-store-credit-wallet' ) ); ?>
	<?php sscp_section_close(); ?>

	<?php sscp_section_open( esc_html__( 'Labels', 'relywp-store-credit-wallet' ), esc_html__( 'Customise the wording used throughout the store.', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_field_text( 'credit_label', __( 'Store credit label:', 'relywp-store-credit-wallet' ), __( 'Used in the redemption tool, emails and the My Account area.', 'relywp-store-credit-wallet' ) ); ?>
	<?php sscp_section_close(); ?>
	<?php
}
