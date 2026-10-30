<?php

/**
 * PRO features overview tab.
 *
 * @package RelyWP Store Credit for WooCommerce
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Render the PRO features overview tab.
 */
function sscp_settings_tab_pro_modules() {
    $modules = array(
        array(
            'icon'  => 'money-alt',
            'title' => __( 'Cashback on Purchases', 'relywp-store-credit-wallet' ),
            'desc'  => __( 'Reward customers with a percentage of every order back as store credit.', 'relywp-store-credit-wallet' ),
        ),
        array(
            'icon'  => 'filter',
            'title' => __( 'Conditional Rules', 'relywp-store-credit-wallet' ),
            'desc'  => __( 'Adjust earning by product, category, user role and order conditions.', 'relywp-store-credit-wallet' ),
        ),
        array(
            'icon'  => 'clock',
            'title' => __( 'Credit Expiry', 'relywp-store-credit-wallet' ),
            'desc'  => __( 'Expire unused credit after a set period and send reminder emails.', 'relywp-store-credit-wallet' ),
        ),
        array(
            'icon'  => 'groups',
            'title' => __( 'Bulk Credit Tools', 'relywp-store-credit-wallet' ),
            'desc'  => __( 'Add or remove credit for many customers at once, or import balances.', 'relywp-store-credit-wallet' ),
        ),
        array(
            'icon'  => 'heart',
            'title' => __( 'Gifting', 'relywp-store-credit-wallet' ),
            'desc'  => __( 'Let customers send store credit to friends and family as a gift.', 'relywp-store-credit-wallet' ),
        ),
        array(
            'icon'  => 'update',
            'title' => __( 'Subscriptions', 'relywp-store-credit-wallet' ),
            'desc'  => __( 'Pay for WooCommerce Subscriptions with store credit, use credit on renewals, and sell credit memberships.', 'relywp-store-credit-wallet' ),
        )
    );
    ?>
	<h3><?php 
    esc_html_e( 'PRO Features', 'relywp-store-credit-wallet' );
    ?></h3>
	<?php 
    ?>
		<p><?php 
    esc_html_e( 'Upgrade to PRO to unlock these powerful features for your store credit program.', 'relywp-store-credit-wallet' );
    ?></p>
	<?php 
    ?>

	<div class="sscp-pro-modules-grid">
		<?php 
    foreach ( $modules as $module ) {
        ?>
			<div class="sscp-pro-module-card">
				<span class="dashicons dashicons-<?php 
        echo esc_attr( $module['icon'] );
        ?>"></span>
				<h4><?php 
        echo esc_html( $module['title'] );
        ?></h4>
				<p><?php 
        echo esc_html( $module['desc'] );
        ?></p>
			</div>
		<?php 
    }
    ?>
	</div>

	<?php 
    ?>
		<p style="text-align:center;margin-top:24px;">
			<a href="https://relywp.com/plugins/simple-store-credit-woocommerce/#pricing" target="_blank" rel="noopener" class="button button-primary button-hero"><?php 
    echo esc_html( sscp_pro_upgrade_cta_label() );
    ?></a>
		</p>
	<?php 
    ?>
	<?php 
}
