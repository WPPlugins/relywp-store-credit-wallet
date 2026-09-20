<?php
/**
 * Credit Redemption Tool settings tab.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Open a numbered "way to redeem" card.
 *
 * @param string $title    Card heading.
 * @param string $desc     Short description of the redemption method.
 * @param string $scope    Which credit types the method works with (shown as a tag).
 * @param string $requires Optional condition string deciding whether this method
 *                        is available at all. A bare credit requirement
 *                        (account|voucher|both|any) is accepted as shorthand -
 *                        see sscp_show_when_met() for the full syntax.
 */
function sscp_redeem_way_open( $title, $desc, $scope = '', $requires = '' ) {
	$classes  = 'sscp-redeem-way';
	$requires = sscp_normalize_conditions( $requires );

	if ( $requires ) {
		$classes .= ' sscp-requires-credit';
		if ( ! sscp_show_when_met( $requires ) ) {
			$classes .= ' sscp-hidden';
		}
	}

	echo '<div class="' . esc_attr( $classes ) . '"';
	if ( $requires ) {
		echo ' data-sscp-show-when="' . esc_attr( $requires ) . '"';
	}
	echo '>';
	echo '<span class="sscp-redeem-way-number" aria-hidden="true"></span>';
	echo '<div class="sscp-redeem-way-body">';
	echo '<div class="sscp-redeem-way-header">';
	echo '<h4>' . esc_html( $title );
	if ( $scope ) {
		echo ' <span class="sscp-redeem-way-scope">' . esc_html( $scope ) . '</span>';
	}
	echo '</h4>';
	if ( $desc ) {
		echo '<p>' . esc_html( $desc ) . '</p>';
	}
	echo '</div>';
}

/**
 * Close a "way to redeem" card.
 */
function sscp_redeem_way_close() {
	echo '</div></div>';
}

/**
 * Render the redemption tool settings tab.
 */
function sscp_settings_tab_redemption() {
	?>
	<h3><?php esc_html_e( 'Credit Redemption', 'relywp-store-credit-wallet' ); ?></h3>
	<p><?php esc_html_e( 'Customers redeem their credit against an order right on the cart and checkout pages. Redemption options only appear when a customer actually has credit available, and the settings on this tab apply to both credit types.', 'relywp-store-credit-wallet' ); ?></p>

	<div class="sscp-settings-section sscp-redeem-ways">
		<div class="sscp-settings-section-header">
			<h4><?php esc_html_e( 'Ways customers can redeem', 'relywp-store-credit-wallet' ); ?></h4>
			<p><?php esc_html_e( 'Each of these is a separate place customers apply or manage their credit. The redemption options work independently, so enable one or any combination.', 'relywp-store-credit-wallet' ); ?></p>
		</div>

		<?php sscp_redeem_way_open( esc_html__( 'Redemption Tool', 'relywp-store-credit-wallet' ), esc_html__( 'The main redemption box shown on the cart and checkout pages. Customers apply their account balance and choose which vouchers to use, without leaving the page.', 'relywp-store-credit-wallet' ), esc_html__( 'Account balance & vouchers', 'relywp-store-credit-wallet' ) ); ?>
			<?php sscp_field_toggle( 'show_redeem_on_cart', __( 'Show the redemption tool on the cart page', 'relywp-store-credit-wallet' ) ); ?>
			<?php sscp_field_toggle( 'show_redeem_on_checkout', __( 'Show the redemption tool on the checkout page', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_redeem_way_close(); ?>

		<?php sscp_redeem_way_open( esc_html__( 'Compact Cart Widget', 'relywp-store-credit-wallet' ), esc_html__( 'A small one-line control inside the cart/checkout totals so customers can apply their account balance in one click. A subtler alternative to the full tool.', 'relywp-store-credit-wallet' ), esc_html__( 'Account balance', 'relywp-store-credit-wallet' ), 'account' ); ?>
			<?php sscp_field_toggle( 'show_compact_widget', __( 'Show the compact account credit widget in the cart/checkout totals', 'relywp-store-credit-wallet' ) ); ?>
			<?php sscp_toggle_extra_open( 'show_compact_widget' ); ?>
				<?php sscp_field_text( 'compact_widget_label', __( 'Compact widget label:', 'relywp-store-credit-wallet' ), __( 'Wording shown next to the apply control inside the cart totals.', 'relywp-store-credit-wallet' ) ); ?>
			<?php sscp_toggle_extra_close(); ?>
		<?php sscp_redeem_way_close(); ?>

		<?php sscp_redeem_way_open( esc_html__( 'Store Credit Payment Method', 'relywp-store-credit-wallet' ), esc_html__( 'A dedicated payment method at checkout that pays for the entire order with the customer\'s account balance. It appears only for logged-in customers whose balance covers the full order total.', 'relywp-store-credit-wallet' ), esc_html__( 'Account balance', 'relywp-store-credit-wallet' ), 'account' ); ?>
			<?php sscp_field_toggle( 'enable_credit_gateway', __( 'Offer store credit as a payment method at checkout', 'relywp-store-credit-wallet' ) ); ?>
			<?php sscp_toggle_extra_open( 'enable_credit_gateway' ); ?>
				<?php sscp_field_text( 'credit_gateway_title', __( 'Payment method title:', 'relywp-store-credit-wallet' ), __( 'The name customers see for this payment option at checkout.', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_field_textarea( 'credit_gateway_description', __( 'Payment method description:', 'relywp-store-credit-wallet' ), __( 'Shown beneath the payment option at checkout.', 'relywp-store-credit-wallet' ) ); ?>
				<p class="description"><?php esc_html_e( 'This pays for the whole order with the customer\'s balance. To let customers apply part of their credit and pay the rest another way, use the redemption tool above instead. The two can both be enabled.', 'relywp-store-credit-wallet' ); ?></p>
			<?php sscp_toggle_extra_close(); ?>
		<?php sscp_redeem_way_close(); ?>

		<?php sscp_redeem_way_open( esc_html__( 'Credit Dashboard', 'relywp-store-credit-wallet' ), esc_html__( 'A page in the customer\'s account area where they view their balance, see and copy voucher codes, and track every credit transaction. Anything they redeem on the cart also shows up here.', 'relywp-store-credit-wallet' ), esc_html__( 'Account balance & vouchers', 'relywp-store-credit-wallet' ) ); ?>
			<p class="sscp-redeem-way-action">
				<a href="#" class="sscp-switch-tab" data-target-tab="account">
					<?php esc_html_e( 'Configure the Credit Dashboard', 'relywp-store-credit-wallet' ); ?>
					<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
				</a>
			</p>
		<?php sscp_redeem_way_close(); ?>
	</div>

	<?php
	// Only the full redemption tool offers a custom amount, so this needs the
	// tool to be shown on the cart or the checkout.
	sscp_section_open(
		esc_html__( 'Partial Cart Redemption', 'relywp-store-credit-wallet' ),
		esc_html__( 'Let customers enter a custom amount of credit to apply instead of automatically redeeming enough to cover the full cart total.', 'relywp-store-credit-wallet' ),
		'',
		'credit:account toggle:show_redeem_on_cart|toggle:show_redeem_on_checkout'
	);
	?>
		<?php sscp_field_toggle( 'allow_partial_redemption', __( 'Allow customers to enter a custom amount of credit to apply (when applying through account balance)', 'relywp-store-credit-wallet' ) ); ?>
	<?php sscp_section_close(); ?>

	<?php sscp_section_open( esc_html__( 'Redemption Limits', 'relywp-store-credit-wallet' ), esc_html__( 'Control how much credit customers can apply to an order. These limits apply to both account balance and vouchers.', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_field_number( 'min_redemption_amount', __( 'Minimum redemption amount:', 'relywp-store-credit-wallet' ), array( 'step' => '0.01', 'min' => '0', 'desc' => __( 'Smallest amount of credit that can be applied to an order. Set 0 for no minimum.', 'relywp-store-credit-wallet' ) ) ); ?>
		<?php sscp_field_number( 'max_redemption_percent', __( 'Maximum order coverage:', 'relywp-store-credit-wallet' ), array( 'step' => '0.01', 'min' => '0', 'max' => '100', 'suffix' => '%', 'desc' => __( 'Largest share of an order total that credit can cover. Set 100 to allow paying the full order with credit.', 'relywp-store-credit-wallet' ) ) ); ?>
	<?php sscp_section_close(); ?>

	<?php sscp_section_open( esc_html__( 'Text & Labels', 'relywp-store-credit-wallet' ), esc_html__( 'Customise the wording shown in the redemption tool.', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_field_text( 'redeem_tool_title', __( 'Tool title:', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_field_textarea( 'redeem_tool_description', __( 'Tool description:', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_field_text( 'redeem_toggle_text', __( 'Toggle button text:', 'relywp-store-credit-wallet' ), __( 'Label for the button that opens the redemption options.', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_field_text( 'redeem_button_text', __( 'Apply button text:', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_field_text( 'redeem_remove_text', __( 'Remove link text:', 'relywp-store-credit-wallet' ) ); ?>
	<?php sscp_section_close(); ?>

	<?php sscp_section_open( esc_html__( 'Redemption Tool Appearance', 'relywp-store-credit-wallet' ), esc_html__( 'Match the redemption tool to your store branding.', 'relywp-store-credit-wallet' ) ); ?>
		<?php
		/*
		 * The colors below are the plugin's shared frontend accents, so they stay
		 * whatever is enabled. The layout, color scheme and header icon only
		 * affect the tool itself, so they follow where it is shown.
		 */
		$sscp_tool_shown = 'toggle:show_redeem_on_cart|toggle:show_redeem_on_checkout';
		?>
		<?php sscp_field_select( 'redeem_tool_theme', __( 'Layout:', 'relywp-store-credit-wallet' ), '', array( 'when' => $sscp_tool_shown ) ); ?>
		<?php sscp_field_select( 'redeem_tool_style', __( 'Color scheme:', 'relywp-store-credit-wallet' ), '', array( 'when' => $sscp_tool_shown ) ); ?>
		<?php sscp_field_color( 'redeem_tool_primary', __( 'Primary color:', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_field_color( 'redeem_tool_secondary', __( 'Accent color:', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_field_toggle( 'redeem_tool_icon', __( 'Show an icon in the redemption tool header', 'relywp-store-credit-wallet' ), $sscp_tool_shown ); ?>
	<?php sscp_section_close(); ?>
	<?php
}
