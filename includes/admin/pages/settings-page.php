<?php

/**
 * Main settings page with vertical tabs.
 *
 * @package RelyWP Store Credit for WooCommerce
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
// Settings utilities already loaded via main plugin; load tab renderers.
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/general-tab.php';
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/vouchers-tab.php';
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/earn-tab.php';
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/giftcard-products-tab.php';
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/redemption-tab.php';
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/refund-tab.php';
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/account-tab.php';
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/email-tab.php';
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/multicurrency-tab.php';
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/shortcodes-tab.php';
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/points-rewards-tab.php';
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/pro-tab-sales-pages.php';
require_once SSCP_PLUGIN_PATH . 'includes/admin/settings/pro-modules-tab.php';
/**
 * Render the settings page.
 */
function sscp_settings_page() {
    // Gate the renderer on capability in addition to the menu registration, so it is
    // safe if ever invoked from another context (it also writes default options).
    if ( !current_user_can( 'manage_woocommerce' ) ) {
        return;
    }
    // Seed defaults on very first view so the plugin works out of the box.
    if ( false === get_option( 'sscp_options', false ) ) {
        $defaults = sscp_settings_default();
        sscp_save_settings_option_value( $defaults );
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only success flag from the save redirect, not submitted form data.
    $sscp_saved = ( isset( $_GET['sscp-saved'] ) ? sanitize_text_field( wp_unslash( $_GET['sscp-saved'] ) ) : '' );
    sscp_render_admin_header( esc_html__( 'Settings', 'relywp-store-credit-wallet' ) );
    ?>

	<div class="wrap sscp-settings-wrap">

		<?php 
    if ( '1' === $sscp_saved ) {
        ?>
			<div class="updated notice is-dismissible"><p><?php 
        esc_html_e( 'Settings saved.', 'relywp-store-credit-wallet' );
        ?></p></div>
		<?php 
    } elseif ( '0' === $sscp_saved ) {
        ?>
			<div class="error notice is-dismissible"><p><?php 
        esc_html_e( 'There was a problem saving your settings. Please try again.', 'relywp-store-credit-wallet' );
        ?></p></div>
		<?php 
    }
    ?>

		<?php 
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag from the setup wizard's finish button.
    ?>
		<?php 
    if ( isset( $_GET['sscp-wizard'] ) && 'done' === sanitize_key( wp_unslash( $_GET['sscp-wizard'] ) ) ) {
        ?>
			<div class="updated notice is-dismissible">
				<p>
					<strong><?php 
        esc_html_e( 'Setup complete - your store credit program is live.', 'relywp-store-credit-wallet' );
        ?></strong>
					<?php 
        esc_html_e( 'Everything you chose in the setup wizard can be fine-tuned here, along with many more options.', 'relywp-store-credit-wallet' );
        ?>
				</p>
			</div>
		<?php 
    }
    ?>

		<?php 
    if ( !sscp_options_table_supports_emoji() ) {
        ?>
			<div class="notice notice-warning inline sscp-settings-emoji-notice">
				<p>
					<strong><?php 
        esc_html_e( 'Emoji support is limited by this database.', 'relywp-store-credit-wallet' );
        ?></strong>
					<?php 
        esc_html_e( 'The WordPress options table cannot store 4-byte Unicode characters, so emoji in these settings will be converted to plain text when saved. To preserve emojis, ask your host to convert the options table option_value column to utf8mb4.', 'relywp-store-credit-wallet' );
        ?>
				</p>
			</div>
		<?php 
    }
    ?>

		<?php 
    // Quick setup guide visibility.
    $show_setup_guide = false;
    $current_user_id = get_current_user_id();
    if ( !get_user_meta( $current_user_id, 'sscp_hide_setup_guide', true ) ) {
        $first_saved = (int) get_user_meta( $current_user_id, 'sscp_user_settings_first_saved', true );
        if ( !$first_saved || time() - $first_saved <= DAY_IN_SECONDS ) {
            $show_setup_guide = true;
        }
    }
    ?>

		<?php 
    if ( $show_setup_guide ) {
        ?>
			<div class="sscp-setup-guide" id="sscp-setup-guide" aria-labelledby="sscp-setup-guide-title">
				<div class="sscp-setup-guide-header">
					<h2 id="sscp-setup-guide-title" class="sscp-setup-guide-title"><?php 
        esc_html_e( 'Quick Setup Guide', 'relywp-store-credit-wallet' );
        ?></h2>
					<div class="sscp-setup-guide-header-actions">
						<a href="<?php 
        echo esc_url( sscp_setup_wizard_url() );
        ?>" class="button button-primary sscp-launch-wizard"><?php 
        esc_html_e( 'Launch the setup wizard', 'relywp-store-credit-wallet' );
        ?></a>
						<button type="button" id="sscp-hide-setup-guide" class="button button-secondary" aria-label="<?php 
        esc_attr_e( 'Hide setup guide permanently', 'relywp-store-credit-wallet' );
        ?>"><?php 
        esc_html_e( 'Hide', 'relywp-store-credit-wallet' );
        ?></button>
					</div>
				</div>
				<p class="sscp-setup-guide-intro"><?php 
        esc_html_e( 'Your store credit system is ready to go with sensible defaults. Use these steps to fine-tune it.', 'relywp-store-credit-wallet' );
        ?></p>
				<div class="sscp-setup-guide-row" role="list">
					<div role="listitem" class="sscp-setup-guide-step">
						<span class="sscp-step-number" aria-hidden="true">1</span>
						<h3><?php 
        esc_html_e( 'Choose Credit Types', 'relywp-store-credit-wallet' );
        ?></h3>
						<p><?php 
        esc_html_e( 'Decide whether to offer account credit, credit vouchers, or both.', 'relywp-store-credit-wallet' );
        ?></p>
						<div class="sscp-setup-guide-actions">
							<button type="button" class="button button-secondary sscp-switch-tab" data-target-tab="general"><?php 
        esc_html_e( 'Open General', 'relywp-store-credit-wallet' );
        ?></button>
						</div>
					</div>
					<div role="listitem" class="sscp-setup-guide-step">
						<span class="sscp-step-number" aria-hidden="true">2</span>
						<h3><?php 
        esc_html_e( 'Credit Topup', 'relywp-store-credit-wallet' );
        ?></h3>
						<p><?php 
        esc_html_e( 'Customise ways for customers to topup and receive credit, including the topup product and gift cards.', 'relywp-store-credit-wallet' );
        ?></p>
						<div class="sscp-setup-guide-actions">
							<button type="button" class="button button-secondary sscp-switch-tab" data-target-tab="earn"><?php 
        esc_html_e( 'Open Earning', 'relywp-store-credit-wallet' );
        ?></button>
						</div>
					</div>
					<div role="listitem" class="sscp-setup-guide-step">
						<span class="sscp-step-number" aria-hidden="true">3</span>
						<h3><?php 
        esc_html_e( 'Redemption Tool', 'relywp-store-credit-wallet' );
        ?></h3>
						<p><?php 
        esc_html_e( 'Customise the sleek credit redemption tool shown at cart and checkout and other ways to redeem credit.', 'relywp-store-credit-wallet' );
        ?></p>
						<div class="sscp-setup-guide-actions">
							<button type="button" class="button button-secondary sscp-switch-tab" data-target-tab="redemption"><?php 
        esc_html_e( 'Open Redemption Tool', 'relywp-store-credit-wallet' );
        ?></button>
						</div>
					</div>
					<div role="listitem" class="sscp-setup-guide-step">
						<span class="sscp-step-number" aria-hidden="true">4</span>
						<h3><?php 
        esc_html_e( 'Manage Customers', 'relywp-store-credit-wallet' );
        ?></h3>
						<p><?php 
        esc_html_e( 'View balances and manually add or remove credit for any customer.', 'relywp-store-credit-wallet' );
        ?></p>
						<div class="sscp-setup-guide-actions">
							<a class="button button-secondary"
							target="_blank" rel="noopener noreferrer"
							href="<?php 
        echo esc_url( admin_url( 'admin.php?page=sscp-customers' ) );
        ?>">
								<span><?php 
        esc_html_e( 'Open Customers', 'relywp-store-credit-wallet' );
        ?></span>
								<span class="dashicons dashicons-external" aria-hidden="true"></span>
							</a>
						</div>
					</div>
					<!-- View dashboard -->
					<div role="listitem" class="sscp-setup-guide-step">
						<span class="sscp-step-number" aria-hidden="true">5</span>
						<h3><?php 
        esc_html_e( 'Customer Dashboard', 'relywp-store-credit-wallet' );
        ?></h3>
						<p><?php 
        esc_html_e( 'Customers can view their credit history and manage vouchers from their account.', 'relywp-store-credit-wallet' );
        ?></p>
						<div class="sscp-setup-guide-actions">
							<a class="button button-secondary"
							target="_blank" rel="noopener noreferrer"
							href="<?php 
        echo esc_url( wc_get_endpoint_url( sscp_account_endpoint(), '', wc_get_page_permalink( 'myaccount' ) ) );
        ?>">
								<span><?php 
        esc_html_e( 'View Dashboard', 'relywp-store-credit-wallet' );
        ?></span>
								<span class="dashicons dashicons-external" aria-hidden="true"></span>
							</a>
						</div>
					</div>
				</div>
			</div>
		<?php 
    }
    ?>

		<?php 
    $sscp_settings_main_class = 'sscp-settings-main';
    ?>
		<div class="sscp-settings-container">
			<div class="<?php 
    echo esc_attr( $sscp_settings_main_class );
    ?>">
				<div class="sscp-settings-two-col">
					<div class="sscp-tabs-sidebar">
						<?php 
    /*
     * Sidebar tabs, grouped by the credit lifecycle. Each tab may set:
     *  - 'pro'      => true    PRO feature (badged in the free version).
     *  - 'requires' => string  Credit-type requirement (account|voucher|both),
     *                          mirrored as data-requires-credit for the
     *                          live show/hide handling in admin-settings.js.
     */
    $sscp_tab_groups = array(
        array(
            'label' => '',
            'tabs'  => array(
                'general' => array(
                    'label' => __( 'General', 'relywp-store-credit-wallet' ),
                ),
            ),
        ),
        array(
            'label' => __( 'Getting Credit', 'relywp-store-credit-wallet' ),
            'tabs'  => array(
                'earn'              => array(
                    'label' => __( 'Credit Topup', 'relywp-store-credit-wallet' ),
                ),
                'giftcard-products' => array(
                    'label' => __( 'Store Credit Products', 'relywp-store-credit-wallet' ),
                ),
                'vouchers'          => array(
                    'label'    => __( 'Vouchers', 'relywp-store-credit-wallet' ),
                    'requires' => 'voucher',
                ),
                'cashback'          => array(
                    'label' => __( 'Cashback', 'relywp-store-credit-wallet' ),
                    'pro'   => true,
                ),
                'conditional-rules' => array(
                    'label' => __( 'Conditional Rules', 'relywp-store-credit-wallet' ),
                    'pro'   => true,
                ),
                'bulk-discount'     => array(
                    'label' => __( 'Credit Discounts', 'relywp-store-credit-wallet' ),
                    'pro'   => true,
                ),
            ),
        ),
        array(
            'label' => __( 'Spending Credit', 'relywp-store-credit-wallet' ),
            'tabs'  => array(
                'redemption'         => array(
                    'label' => __( 'Credit Redemption', 'relywp-store-credit-wallet' ),
                ),
                'voucher-redemption' => array(
                    'label'    => __( 'Voucher Redemption', 'relywp-store-credit-wallet' ),
                    'requires' => 'voucher',
                ),
                'expiry'             => array(
                    'label' => __( 'Credit Expiry', 'relywp-store-credit-wallet' ),
                    'pro'   => true,
                ),
                'subscriptions'      => array(
                    'label' => __( 'Subscriptions', 'relywp-store-credit-wallet' ),
                    'pro'   => true,
                ),
            ),
        ),
        array(
            'label' => __( 'Customer Experience', 'relywp-store-credit-wallet' ),
            'tabs'  => array(
                'account' => array(
                    'label' => __( 'Credit Dashboard', 'relywp-store-credit-wallet' ),
                ),
                'gifting' => array(
                    'label' => __( 'Gifting', 'relywp-store-credit-wallet' ),
                    'pro'   => true,
                ),
                'emails'  => array(
                    'label' => __( 'Email Notifications', 'relywp-store-credit-wallet' ),
                ),
            ),
        ),
        array(
            'label' => __( 'Store Operations', 'relywp-store-credit-wallet' ),
            'tabs'  => array(
                'refund'         => array(
                    'label' => __( 'Refund to Credit', 'relywp-store-credit-wallet' ),
                ),
                'multicurrency'  => array(
                    'label' => __( 'Multi-Currency', 'relywp-store-credit-wallet' ),
                ),
                'points-rewards' => array(
                    'label' => __( 'Points and Rewards', 'relywp-store-credit-wallet' ),
                ),
            ),
        ),
        array(
            'label' => __( 'Reference', 'relywp-store-credit-wallet' ),
            'tabs'  => array(
                'shortcodes'  => array(
                    'label' => __( 'Shortcodes', 'relywp-store-credit-wallet' ),
                ),
                'pro-modules' => array(
                    'label' => __( 'All PRO Features', 'relywp-store-credit-wallet' ),
                ),
            ),
        )
    );
    $sscp_show_pro_badge = true;
    /*
     * In the free version the locked PRO tabs would clutter the
     * lifecycle groups, so pull them (and the PRO Features
     * overview) out into a single "PRO" group at the bottom.
     * PRO users keep every tab in its lifecycle group.
     */
    if ( $sscp_show_pro_badge ) {
        $sscp_pro_tabs = array();
        foreach ( $sscp_tab_groups as $sscp_group_index => $sscp_group ) {
            foreach ( $sscp_group['tabs'] as $sscp_tab_key => $sscp_tab ) {
                if ( !empty( $sscp_tab['pro'] ) || 'pro-modules' === $sscp_tab_key ) {
                    $sscp_pro_tabs[$sscp_tab_key] = $sscp_tab;
                    unset($sscp_tab_groups[$sscp_group_index]['tabs'][$sscp_tab_key]);
                }
            }
        }
        if ( $sscp_pro_tabs ) {
            // Extraction order keeps the "All PRO Features"
            // overview last, at the very bottom of the sidebar.
            $sscp_tab_groups[] = array(
                'label' => __( 'PRO', 'relywp-store-credit-wallet' ),
                'tabs'  => $sscp_pro_tabs,
            );
        }
    }
    ?>
						<a href="<?php 
    echo esc_url( sscp_setup_wizard_url() );
    ?>" class="sscp-wizard-launch">
							<span class="sscp-wizard-launch-icon" aria-hidden="true"><span class="dashicons dashicons-welcome-learn-more"></span></span>
							<span class="sscp-wizard-launch-text">
								<strong><?php 
    esc_html_e( 'Setup wizard', 'relywp-store-credit-wallet' );
    ?></strong>
								<small><?php 
    esc_html_e( 'A guided tour of the key settings', 'relywp-store-credit-wallet' );
    ?></small>
							</span>
							<span class="dashicons dashicons-arrow-right-alt2 sscp-wizard-launch-arrow" aria-hidden="true"></span>
						</a>
						<?php 
    // Outside the settings form, so the search text is never submitted.
    ?>
						<div class="sscp-settings-search" role="search">
							<label for="sscp-settings-search-input" class="screen-reader-text"><?php 
    esc_html_e( 'Search settings', 'relywp-store-credit-wallet' );
    ?></label>
							<span class="dashicons dashicons-search" aria-hidden="true"></span>
							<input type="search" id="sscp-settings-search-input" class="sscp-settings-search-input"
								placeholder="<?php 
    esc_attr_e( 'Search settings…', 'relywp-store-credit-wallet' );
    ?>"
								autocomplete="off" spellcheck="false"
								role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="sscp-settings-search-results" />
							<div id="sscp-settings-search-results" class="sscp-settings-search-results" role="listbox" aria-label="<?php 
    esc_attr_e( 'Matching settings', 'relywp-store-credit-wallet' );
    ?>" hidden></div>
						</div>
						<nav class="nav-tab-wrapper sscp-vertical-tabs" aria-label="<?php 
    echo esc_attr__( 'Settings tabs', 'relywp-store-credit-wallet' );
    ?>">
							<?php 
    foreach ( $sscp_tab_groups as $sscp_group ) {
        ?>
								<?php 
        if ( empty( $sscp_group['tabs'] ) ) {
            continue;
        }
        ?>
								<span class="sscp-tabs-group-label"><?php 
        echo esc_html( $sscp_group['label'] );
        ?></span>
								<?php 
        foreach ( $sscp_group['tabs'] as $sscp_tab_key => $sscp_tab ) {
            ?>
									<?php 
            $sscp_is_pro_tab = !empty( $sscp_tab['pro'] ) && $sscp_show_pro_badge;
            ?>
									<a href="#"
										class="nav-tab<?php 
            echo esc_attr( ( 'general' === $sscp_tab_key ? ' nav-tab-active' : '' ) );
            echo esc_attr( ( $sscp_is_pro_tab ? ' sscp-pro-tab' : '' ) );
            ?>"
										data-tab="<?php 
            echo esc_attr( $sscp_tab_key );
            ?>"
										<?php 
            echo ( !empty( $sscp_tab['requires'] ) ? 'data-requires-credit="' . esc_attr( $sscp_tab['requires'] ) . '"' : '' );
            ?>>
										<?php 
            echo esc_html( $sscp_tab['label'] );
            ?>
										<?php 
            if ( $sscp_is_pro_tab ) {
                ?>
											<span class="sscp-pro-badge-nav">PRO</span>
										<?php 
            }
            ?>
									</a>
								<?php 
        }
        ?>
							<?php 
    }
    ?>
						</nav>
					</div>
					<div class="sscp-tabs-content">
						<form method="post" id="sscp-settings-form" novalidate>
							<?php 
    wp_nonce_field( 'sscp_save_settings_action', 'sscp_settings_nonce' );
    ?>
							<input type="hidden" name="sscp_save_settings" value="1" />
							<input type="hidden" name="sscp_active_tab" id="sscp-active-tab" value="general" />
							<div id="sscp-settings-tabs">
								<div class="sscp-settings-tab" data-tab="general">
									<?php 
    sscp_settings_tab_general();
    ?>
								</div>
								<div class="sscp-settings-tab sscp-hidden" data-tab="vouchers" data-requires-credit="voucher">
									<?php 
    sscp_settings_tab_vouchers();
    ?>
								</div>
								<div class="sscp-settings-tab sscp-hidden" data-tab="earn">
									<?php 
    sscp_settings_tab_earn();
    ?>
								</div>
								<div class="sscp-settings-tab sscp-hidden" data-tab="giftcard-products">
									<?php 
    sscp_settings_tab_giftcard_products();
    ?>
								</div>
								<div class="sscp-settings-tab sscp-hidden" data-tab="cashback">
									<?php 
    ?>
										<?php 
    sscp_pro_sales_page_cashback();
    ?>
									<?php 
    ?>
								</div>
								<div class="sscp-settings-tab sscp-hidden" data-tab="redemption">
									<?php 
    sscp_settings_tab_redemption();
    ?>
								</div>
								<div class="sscp-settings-tab sscp-hidden" data-tab="voucher-redemption" data-requires-credit="voucher">
									<?php 
    sscp_settings_tab_voucher_redemption();
    ?>
								</div>
								<div class="sscp-settings-tab sscp-hidden" data-tab="refund">
									<?php 
    sscp_settings_tab_refund();
    ?>
								</div>
								<div class="sscp-settings-tab sscp-hidden" data-tab="account">
									<?php 
    sscp_settings_tab_account();
    ?>
								</div>
								<div class="sscp-settings-tab sscp-hidden" data-tab="emails">
									<?php 
    sscp_settings_tab_email();
    ?>
								</div>
								<div class="sscp-settings-tab sscp-hidden" data-tab="multicurrency">
									<?php 
    sscp_settings_tab_multicurrency();
    ?>
								</div>
								<?php 
    ?>
									<div class="sscp-settings-tab sscp-hidden" data-tab="conditional-rules">
										<?php 
    sscp_pro_sales_page_conditional_rules();
    ?>
									</div>
									<div class="sscp-settings-tab sscp-hidden" data-tab="bulk-discount">
										<?php 
    sscp_pro_sales_page_bulk_discount();
    ?>
									</div>
									<div class="sscp-settings-tab sscp-hidden" data-tab="expiry">
										<?php 
    sscp_pro_sales_page_expiry();
    ?>
									</div>
									<div class="sscp-settings-tab sscp-hidden" data-tab="gifting">
										<?php 
    sscp_pro_sales_page_gifting();
    ?>
									</div>
									<div class="sscp-settings-tab sscp-hidden" data-tab="subscriptions">
										<?php 
    sscp_pro_sales_page_subscriptions();
    ?>
									</div>
								<?php 
    ?>
								<div class="sscp-settings-tab sscp-hidden" data-tab="shortcodes">
									<?php 
    sscp_settings_tab_shortcodes();
    ?>
								</div>
								<div class="sscp-settings-tab sscp-hidden" data-tab="points-rewards">
									<?php 
    sscp_settings_tab_points_rewards();
    ?>
								</div>
								<div class="sscp-settings-tab sscp-hidden" data-tab="pro-modules">
									<?php 
    sscp_settings_tab_pro_modules();
    ?>
								</div>
							</div>
							<br/>
							<p class="sscp-save-actions">
								<input type="hidden" name="sscp_form_end" value="1" />
								<input type="submit" class="button button-primary button-hero sscp-save-btn" value="<?php 
    esc_attr_e( 'Save All Settings', 'relywp-store-credit-wallet' );
    ?>" />
								<span class="sscp-unsaved-status" aria-live="polite" hidden></span>
							</p>
						</form>
					</div>
				</div>

			</div>

			<?php 
    ?>
				<div class="sscp-settings-sidebar">
					<div class="sscp-pro-sidebar">
						<h3>🚀 <?php 
    esc_html_e( 'Upgrade to PRO', 'relywp-store-credit-wallet' );
    ?></h3>
						<p><?php 
    esc_html_e( 'Unlock powerful premium features to take your store credit program to the next level!', 'relywp-store-credit-wallet' );
    ?></p>

						<a href="https://relywp.com/plugins/simple-store-credit-woocommerce/#pricing" target="_blank" rel="noopener" class="button button-primary button-hero sscp-upgrade-btn">
							<?php 
    esc_html_e( 'Start Free 7 Day Trial', 'relywp-store-credit-wallet' );
    ?>
						</a>

						<div class="sscp-pro-features">
							<h4><?php 
    esc_html_e( 'Premium Features:', 'relywp-store-credit-wallet' );
    ?></h4>
							<ul>
								<li>✅ <?php 
    esc_html_e( 'Cashback on Purchases', 'relywp-store-credit-wallet' );
    ?></li>
								<li>✅ <?php 
    esc_html_e( 'Conditional Earning Rules', 'relywp-store-credit-wallet' );
    ?></li>
								<li>✅ <?php 
    esc_html_e( 'Credit Expiry & Reminders', 'relywp-store-credit-wallet' );
    ?></li>
								<li>✅ <?php 
    esc_html_e( 'Credit Top-up Discounts', 'relywp-store-credit-wallet' );
    ?></li>
								<li>✅ <?php 
    esc_html_e( 'Gifting Store Credit', 'relywp-store-credit-wallet' );
    ?></li>
								<li>✅ <?php 
    esc_html_e( 'WooCommerce Subscriptions Support', 'relywp-store-credit-wallet' );
    ?></li>
								<li><strong><?php 
    esc_html_e( 'Bulk Credit Tools', 'relywp-store-credit-wallet' );
    ?>:</strong></li>
								<li>✅ <?php 
    esc_html_e( 'Add or Remove Credit in Bulk', 'relywp-store-credit-wallet' );
    ?></li>
								<li>✅ <?php 
    esc_html_e( 'Import Credit Balances', 'relywp-store-credit-wallet' );
    ?></li>
								<li><strong><?php 
    esc_html_e( 'Other Features', 'relywp-store-credit-wallet' );
    ?>:</strong></li>
								<li>✅ <?php 
    esc_html_e( 'Priority Support', 'relywp-store-credit-wallet' );
    ?></li>
								<li>✅ <?php 
    esc_html_e( 'All Features & Updates', 'relywp-store-credit-wallet' );
    ?></li>
							</ul>
						</div>

						<div class="sscp-pro-pricing">
							<div class="sscp-price">
								<span class="sscp-currency">$</span>
								<span class="sscp-amount">79</span>
								<span class="sscp-period">.99 / <?php 
    esc_html_e( 'year', 'relywp-store-credit-wallet' );
    ?></span>
							</div>
							<p class="sscp-price-note"><?php 
    esc_html_e( 'Lifetime license also available!', 'relywp-store-credit-wallet' );
    ?></p>
						</div>

						<?php 
    $sscp_promo = sscp_pro_promo_text();
    ?>
						<?php 
    if ( '' !== $sscp_promo ) {
        ?>
							<div class="sscp-discount sscp-text-center sscp-mt--10">
								<p class="sscp-price-note" style="font-size: 20px; color: #ffe058; font-weight: bold;"><?php 
        echo esc_html( $sscp_promo );
        ?></p>
							</div>
						<?php 
    }
    ?>

						<br/>

						<a href="https://relywp.com/plugins/simple-store-credit-woocommerce/#pricing" target="_blank" rel="noopener" class="button button-primary button-hero sscp-upgrade-btn">
							<?php 
    esc_html_e( 'Start Free 7 Day Trial', 'relywp-store-credit-wallet' );
    ?>
						</a>

						<div class="sscp-guarantee">
							<p><span class="dashicons dashicons-shield"></span> <?php 
    esc_html_e( 'Free Trial + 14-day money-back guarantee!', 'relywp-store-credit-wallet' );
    ?></p>
						</div>
					</div>
				</div>
			<?php 
    ?>
		</div>
	</div>
	<?php 
}
