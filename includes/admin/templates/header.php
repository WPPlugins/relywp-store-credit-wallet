<?php

/**
 * Admin header template.
 *
 * @package RelyWP Store Credit for WooCommerce
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
$sscp_current_admin_page = filter_input( INPUT_GET, 'page', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
// Define all admin pages.
$sscp_admin_pages = array(
    'sscp-settings'  => array(
        'title' => esc_html__( 'Settings', 'relywp-store-credit-wallet' ),
        'icon'  => 'admin-settings',
    ),
    'sscp-customers' => array(
        'title' => esc_html__( 'Customers', 'relywp-store-credit-wallet' ),
        'icon'  => 'groups',
    ),
    'sscp-vouchers'  => array(
        'title' => esc_html__( 'Vouchers', 'relywp-store-credit-wallet' ),
        'icon'  => 'tickets-alt',
    ),
    'sscp-activity'  => array(
        'title' => esc_html__( 'Activity', 'relywp-store-credit-wallet' ),
        'icon'  => 'list-view',
    ),
    'sscp-reports'   => array(
        'title' => esc_html__( 'Reports & Analytics', 'relywp-store-credit-wallet' ),
        'icon'  => 'chart-bar',
    ),
);
?>
<div class="sscp-admin-header">
	<div class="sscp-header-content">
		<div class="sscp-header-left">
			<div class="sscp-plugin-branding">
				<div class="sscp-plugin-info">
					<h1 class="sscp-plugin-name"><?php 
esc_html_e( 'RelyWP Store Credit', 'relywp-store-credit-wallet' );
?></h1>
					<h2 class="sscp-page-title"><?php 
echo esc_html( $page_title );
?></h2>
				</div>
			</div>
		</div>

		<div class="sscp-header-right">
			<div class="sscp-header-nav">
				<!-- Page Navigation -->
				<div class="sscp-nav-pages">
					<?php 
foreach ( $sscp_admin_pages as $sscp_page_slug => $sscp_page_data ) {
    $sscp_is_current_page = $sscp_current_admin_page === $sscp_page_slug;
    $sscp_admin_url = admin_url( 'admin.php?page=' . $sscp_page_slug );
    ?>
						<a href="<?php 
    echo esc_url( $sscp_admin_url );
    ?>"
							class="sscp-nav-link<?php 
    echo esc_attr( ( $sscp_is_current_page ? ' active' : '' ) );
    ?>"
							title="<?php 
    echo esc_attr( $sscp_page_data['title'] );
    ?>">
							<span class="dashicons dashicons-<?php 
    echo esc_attr( $sscp_page_data['icon'] );
    ?>"></span>
							<span class="sscp-nav-text"><?php 
    echo esc_html( $sscp_page_data['title'] );
    ?></span>
						</a>
					<?php 
}
?>
				</div>

				<!-- Tools row: stats bar (left) + action links (right) -->
				<div class="sscp-header-tools">
					<?php 
if ( current_user_can( 'manage_woocommerce' ) ) {
    $sscp_snapshot = sscp_get_admin_analytics_snapshot();
    ?>
						<div class="sscp-stats-bar" aria-label="<?php 
    echo esc_attr__( 'Store Credit Statistics', 'relywp-store-credit-wallet' );
    ?>">
							<div class="sscp-stats-item" title="<?php 
    echo esc_attr__( 'Total outstanding store credit (account + vouchers)', 'relywp-store-credit-wallet' );
    ?>">
								<span class="sscp-stats-label"><?php 
    echo esc_html__( 'Outstanding', 'relywp-store-credit-wallet' );
    ?></span>
								<span class="sscp-stats-value"><?php 
    echo wp_kses_post( sscp_format_credit( $sscp_snapshot['total_outstanding'] ) );
    ?></span>
							</div>
							<div class="sscp-stats-item" title="<?php 
    echo esc_attr__( 'Total account balances', 'relywp-store-credit-wallet' );
    ?>">
								<span class="sscp-stats-label"><?php 
    echo esc_html__( 'Account Credit', 'relywp-store-credit-wallet' );
    ?></span>
								<span class="sscp-stats-value"><?php 
    echo wp_kses_post( sscp_format_credit( $sscp_snapshot['total_account'] ) );
    ?></span>
							</div>
							<div class="sscp-stats-item" title="<?php 
    echo esc_attr__( 'Total active voucher credit', 'relywp-store-credit-wallet' );
    ?>">
								<span class="sscp-stats-label"><?php 
    echo esc_html__( 'Voucher Credit', 'relywp-store-credit-wallet' );
    ?></span>
								<span class="sscp-stats-value"><?php 
    echo wp_kses_post( sscp_format_credit( $sscp_snapshot['total_voucher'] ) );
    ?></span>
							</div>
							<div class="sscp-stats-item" title="<?php 
    echo esc_attr__( 'Number of active vouchers', 'relywp-store-credit-wallet' );
    ?>">
								<span class="sscp-stats-label"><?php 
    echo esc_html__( 'Active Vouchers', 'relywp-store-credit-wallet' );
    ?></span>
								<span class="sscp-stats-value"><?php 
    echo esc_html( number_format_i18n( (int) $sscp_snapshot['active_vouchers'] ) );
    ?></span>
							</div>
						</div>
					<?php 
}
?>

					<!-- Action Links -->
					<div class="sscp-action-links">
						<?php 
?>
							<a href="https://relywp.com/plugins/simple-store-credit-woocommerce/#pricing" class="sscp-action-link sscp-link-upgrade">
								<span class="dashicons dashicons-superhero"></span>
								<span><?php 
esc_html_e( 'Try PRO for free!', 'relywp-store-credit-wallet' );
?></span>
							</a>
						<?php 
?>

						<a href="https://relywp.com/docs/simple-store-credit/"
							class="sscp-action-link"
							target="_blank"
							rel="noopener noreferrer">
							<span class="dashicons dashicons-book"></span>
							<span><?php 
esc_html_e( 'Docs', 'relywp-store-credit-wallet' );
?></span>
						</a>

						<a href="https://wordpress.org/support/plugin/relywp-store-credit-wallet/"
							class="sscp-action-link"
							target="_blank"
							rel="noopener noreferrer">
							<span class="dashicons dashicons-sos"></span>
							<span><?php 
esc_html_e( 'Support', 'relywp-store-credit-wallet' );
?></span>
						</a>

						<a href="https://relywp.com/?utm_campaign=store-credit-plugin&utm_source=plugin-settings&utm_medium=header"
							class="sscp-relywp-logo-link"
							target="_blank"
							rel="noopener noreferrer"
							title="<?php 
esc_attr_e( 'Developed by RelyWP', 'relywp-store-credit-wallet' );
?>">
							<img src="<?php 
echo esc_url( SSCP_PLUGIN_URL . 'assets/images/relywp.png' );
?>"
								alt="<?php 
esc_attr_e( 'RelyWP', 'relywp-store-credit-wallet' );
?>"
								class="sscp-relywp-logo" />
						</a>
					</div><!-- /.sscp-action-links -->
				</div><!-- /.sscp-header-tools -->
			</div>
		</div>
	</div>
</div>
<?php 
/*
 * Anchor for core's admin notice relocation (wp-admin/js/common.js). Without it
 * core drops the notices after the first h1/h2 inside .wrap - and as this header
 * sits outside .wrap, that is whichever heading a settings tab happens to render
 * first. Marking the end of the header pins them to the top of every page.
 */
?>
<hr class="wp-header-end">
