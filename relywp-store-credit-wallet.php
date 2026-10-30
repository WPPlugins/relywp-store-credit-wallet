<?php

/**
 * Plugin Name: RelyWP: Simple Store Credit for WooCommerce
 * Description: Give customers store credit and credit vouchers they can redeem at checkout. Reward purchases, refunds and more, with a sleek credit redemption tool.
 * Plugin URI: https://relywp.com/plugins/simple-store-credit-woocommerce/
 * License: GPLv3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Version: 1.1.0
 * Author: Elliot Sowersby, RelyWP
 * Author URI: https://relywp.com/
 * Text Domain: relywp-store-credit-wallet
 * Requires at least: 6.5
 * Requires PHP: 7.2
 * Requires Plugins: woocommerce
 *
 * WC requires at least: 3.7
 * WC tested up to: 11.1
 *
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
// Define constants.
define( 'SSCP_VERSION', '1.1.0' );
define( 'SSCP_PLUGIN_FILE', __FILE__ );
define( 'SSCP_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );
define( 'SSCP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
// Include vendor autoload if available (Freemius SDK).
if ( file_exists( SSCP_PLUGIN_PATH . 'vendor/autoload.php' ) ) {
    require_once SSCP_PLUGIN_PATH . 'vendor/autoload.php';
}
if ( function_exists( 'sscp_fs' ) ) {
    sscp_fs()->set_basename( false, __FILE__ );
} else {
    // Create a helper function for easy SDK access.
    function sscp_fs() {
        global $sscp_fs;
        if ( !isset( $sscp_fs ) ) {
            // Include Freemius SDK (auto-loaded through composer).
            $sscp_fs = fs_dynamic_init( array(
                'id'               => '32368',
                'slug'             => 'relywp-store-credit-wallet',
                'type'             => 'plugin',
                'public_key'       => 'pk_be2aeae1f09f84408f9a48d8d6508',
                'is_premium'       => false,
                'premium_suffix'   => 'Pro',
                'has_addons'       => false,
                'has_paid_plans'   => true,
                'is_org_compliant' => true,
                'trial'            => array(
                    'days'               => 7,
                    'is_require_payment' => true,
                ),
                'menu'             => array(
                    'slug'       => 'sscp-settings',
                    'first-path' => 'admin.php?page=sscp-settings',
                    'support'    => true,
                    'contact'    => false,
                ),
                'is_live'          => true,
            ) );
        }
        return $sscp_fs;
    }

    // Init Freemius.
    sscp_fs();
    // Signal that SDK was initiated.
    do_action( 'sscp_fs_loaded' );
    // Include core files.
    require_once SSCP_PLUGIN_PATH . 'includes/functions-core.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-icons.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-escaping.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-multicurrency.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-credit.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-vouchers.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-api.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-email.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-myaccount.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-shortcodes.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-topup.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-giftcard-product.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-admin.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-refund-credit.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-subscriptions.php';
    require_once SSCP_PLUGIN_PATH . 'includes/functions-privacy.php';
    // Admin-only tools: CSV export for the Customers, Activity and Reports
    // screens, and migration (import balances from other wallet/points plugins).
    if ( is_admin() ) {
        require_once SSCP_PLUGIN_PATH . 'includes/admin/export.php';
        require_once SSCP_PLUGIN_PATH . 'includes/migration/migration.php';
    }
    // Frontend.
    require_once SSCP_PLUGIN_PATH . 'includes/frontend/cart-checkout.php';
    require_once SSCP_PLUGIN_PATH . 'includes/frontend/gateway.php';
    // Settings utilities (shared by admin + frontend helpers).
    require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/settings-utilities.php';
    /*
     * Uninstall cleanup.
     *
     * Freemius does not permit a plugin-root uninstall.php file (it makes
     * WordPress skip the SDK's own uninstall handler), so the routine is hooked
     * to the SDK's `after_uninstall` action instead. WordPress loads this file
     * during uninstall, so the callback is registered in time to run.
     */
    if ( defined( 'WP_UNINSTALL_PLUGIN' ) ) {
        require_once SSCP_PLUGIN_PATH . 'includes/uninstall.php';
        sscp_fs()->add_action( 'after_uninstall', 'sscp_uninstall_cleanup' );
    }
    // Activation hooks.
    register_activation_hook( __FILE__, 'sscp_activate_plugin' );
    register_activation_hook( __FILE__, 'sscp_create_log_table' );
    // Deactivation hooks.
    register_deactivation_hook( __FILE__, 'sscp_deactivate_plugin' );
    /**
     * Plugin activation tasks.
     */
    function sscp_activate_plugin() {
        sscp_register_account_endpoint();
        flush_rewrite_rules();
        // Open the setup wizard on the next admin page load (new installs only).
        if ( function_exists( 'sscp_setup_wizard_queue_redirect' ) ) {
            sscp_setup_wizard_queue_redirect();
        }
    }

    /**
     * Plugin deactivation tasks.
     *
     * The My Account endpoint's rewrite rule is cached in the `rewrite_rules`
     * option, so without this it survives deactivation.
     *
     * The plugin is still loaded when this runs, which means `init` has already
     * registered the endpoint - flushing on its own would simply write the same
     * rule straight back. Drop it from the in-memory endpoint list first so the
     * regenerated rules come out clean.
     */
    function sscp_deactivate_plugin() {
        global $wp_rewrite;
        if ( isset( $wp_rewrite ) && !empty( $wp_rewrite->endpoints ) && function_exists( 'sscp_account_endpoint' ) ) {
            $sscp_endpoint = sscp_account_endpoint();
            foreach ( $wp_rewrite->endpoints as $sscp_index => $sscp_item ) {
                // Endpoints are stored as array( $mask, $name, $query_var ).
                if ( isset( $sscp_item[1] ) && $sscp_item[1] === $sscp_endpoint ) {
                    unset($wp_rewrite->endpoints[$sscp_index]);
                }
            }
            $wp_rewrite->endpoints = array_values( $wp_rewrite->endpoints );
        }
        flush_rewrite_rules();
    }

}
/**
 * Declare WooCommerce feature compatibility.
 *
 * - custom_order_tables: HPOS. The admin tools use the CRUD order APIs throughout.
 * - cart_checkout_blocks: the gateway registers a Blocks payment method and the
 *   redemption tool is injected into the block cart/checkout by the frontend script.
 */
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
    }
} );