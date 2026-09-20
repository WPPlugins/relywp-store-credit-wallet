<?php
/**
 * My Account display settings tab.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the My Account settings tab.
 */
function sscp_settings_tab_account() {
	?>
	<h3><?php esc_html_e( 'My Account Page', 'relywp-store-credit-wallet' ); ?></h3>
	<p><?php esc_html_e( 'Control the dedicated store credit page inside the customer\'s WooCommerce My Account area, where they see their balance, vouchers, and history.', 'relywp-store-credit-wallet' ); ?></p>

	<?php sscp_section_open( esc_html__( 'Store Credit Dashboard', 'relywp-store-credit-wallet' ), esc_html__( 'Add a dedicated store credit page to My Account.', 'relywp-store-credit-wallet' ), 'sscp-settings-section--master' ); ?>
		<?php sscp_field_toggle( 'show_myaccount_credit', __( 'Show a store credit dashboard in My Account', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_toggle_extra_open( 'show_myaccount_credit' ); ?>
			<?php sscp_field_text( 'myaccount_menu_label', __( 'Menu item label:', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_toggle_extra_close(); ?>
		<p<?php sscp_print_show_when_attrs( 'toggle:show_myaccount_credit' ); ?>>
			<a href="<?php echo esc_url( wc_get_account_endpoint_url( sscp_account_endpoint() ) ); ?>" class="button button-primary button-hero" target="_blank" rel="noopener">
				<?php esc_html_e( 'View the store credit dashboard', 'relywp-store-credit-wallet' ); ?> <span class="dashicons dashicons-external"></span>
			</a>
		</p>
	<?php sscp_section_close(); ?>

	<?php
	// Everything below only styles or arranges the dashboard page itself, so it
	// is irrelevant while that page is switched off.
	sscp_section_open(
		esc_html__( 'Appearance', 'relywp-store-credit-wallet' ),
		esc_html__( 'Choose the accent colors used for the store credit area in My Account - the balance header, buttons, badges, and highlights.', 'relywp-store-credit-wallet' ),
		'',
		'toggle:show_myaccount_credit'
	);
	?>
		<?php sscp_field_color( 'account_primary_color', __( 'Primary color:', 'relywp-store-credit-wallet' ), __( 'Used for buttons, badges, and the start of the gradient header.', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_field_color( 'account_secondary_color', __( 'Secondary color:', 'relywp-store-credit-wallet' ), __( 'Used for links and the end of the gradient header.', 'relywp-store-credit-wallet' ) ); ?>
	<?php sscp_section_close(); ?>

	<?php sscp_settings_account_dashboard_customisation(); ?>
	<?php
}

/**
 * Render the "Dashboard Customisation" section - a tabbed control panel that
 * mirrors the customer dashboard so each tab and section can be toggled and
 * relabelled independently.
 */
function sscp_settings_account_dashboard_customisation() {
	sscp_section_open(
		esc_html__( 'Dashboard Customisation', 'relywp-store-credit-wallet' ),
		esc_html__( 'Tailor every tab and section of the customer dashboard. Use the tabs below to control what each part of the page looks like and which sections appear.', 'relywp-store-credit-wallet' ),
		'',
		'toggle:show_myaccount_credit'
	);

	/*
	 * Each sub-tab configures one dashboard tab, so it is only worth showing
	 * while the feature behind that tab is available - mirroring the conditions
	 * sscp_account_endpoint_content() uses to build the customer's tab list.
	 */
	$subtabs = array(
		'header'   => array( 'icon' => '🏠', 'label' => __( 'Header & Balance', 'relywp-store-credit-wallet' ) ),
		'overview' => array( 'icon' => '✨', 'label' => __( 'Overview', 'relywp-store-credit-wallet' ) ),
		'cashback' => array( 'icon' => '💰', 'label' => __( 'Cashback', 'relywp-store-credit-wallet' ), 'when' => 'toggle:enable_earn_purchase' ),
		'buy'      => array( 'icon' => '💳', 'label' => __( 'Buy Credit', 'relywp-store-credit-wallet' ), 'when' => 'toggle:enable_credit_topup' ),
		'vouchers' => array( 'icon' => '🎟️', 'label' => __( 'My Vouchers', 'relywp-store-credit-wallet' ), 'when' => 'credit:voucher' ),
		'gift'     => array( 'icon' => '🎀', 'label' => __( 'Gift Credit', 'relywp-store-credit-wallet' ), 'when' => 'toggle:enable_gifting' ),
		'history'  => array( 'icon' => '🕑', 'label' => __( 'History', 'relywp-store-credit-wallet' ) ),
	);
	?>
	<div class="sscp-subtabs" data-sscp-subtabs>
		<div class="sscp-subtabs-nav" role="tablist">
			<?php
			$first = true;
			foreach ( $subtabs as $key => $data ) :
				// Conditions live on the button only: the panels are shown and
				// hidden by sub-tab switching, so a rule that un-hides them
				// would reveal an inactive panel.
				$when = isset( $data['when'] ) ? $data['when'] : '';
				?>
				<button type="button"
					class="sscp-subtab<?php echo esc_attr( $first ? ' is-active' : '' ); ?><?php echo esc_attr( $when && ! sscp_show_when_met( $when ) ? ' sscp-hidden' : '' ); ?>"
					data-subtab="<?php echo esc_attr( $key ); ?>"
					<?php echo $when ? 'data-sscp-show-when="' . esc_attr( $when ) . '"' : ''; ?>
					role="tab">
					<span class="sscp-subtab-icon" aria-hidden="true"><?php echo esc_html( $data['icon'] ); ?></span>
					<span class="sscp-subtab-text"><?php echo esc_html( $data['label'] ); ?></span>
				</button>
			<?php $first = false; endforeach; ?>
		</div>

		<div class="sscp-subtabs-panels">

			<?php /* ---- Header & Balance ---- */ ?>
			<div class="sscp-subtab-panel" data-subtab="header">
				<p class="sscp-subtab-intro"><?php esc_html_e( 'The header sits at the top of the dashboard, above the tabs. It greets the customer and shows their balance summary cards.', 'relywp-store-credit-wallet' ); ?></p>
				<?php sscp_field_toggle( 'dash_show_header_title', __( 'Show the heading', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_open( 'dash_show_header_title' ); ?>
					<?php sscp_field_text( 'dash_header_title', __( 'Heading:', 'relywp-store-credit-wallet' ), __( 'Leave blank to use “Your {credit label}”.', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_close(); ?>
				<?php sscp_field_toggle( 'dash_show_header_subtitle', __( 'Show the subheading', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_open( 'dash_show_header_subtitle' ); ?>
					<?php sscp_field_text( 'dash_header_subtitle', __( 'Subheading:', 'relywp-store-credit-wallet' ), __( 'Leave blank to use “Track your balance, vouchers, and credit activity.”.', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_close(); ?>
				<?php
				// A tab that is not available to customers cannot open first, so
				// those choices are greyed out rather than silently ignored.
				sscp_field_select(
					'dash_default_tab',
					__( 'Tab shown first:', 'relywp-store-credit-wallet' ),
					__( 'Which tab is open when the page loads. Falls back to Overview if the chosen tab is unavailable.', 'relywp-store-credit-wallet' ),
					array(
						'option_when' => array(
							'cashback' => 'toggle:enable_earn_purchase toggle:dash_show_cashback',
							'buy'      => 'toggle:enable_credit_topup toggle:dash_show_buy',
							'vouchers' => 'credit:voucher toggle:dash_show_vouchers',
							'gift'     => 'toggle:enable_gifting toggle:dash_show_gift',
							'history'  => 'toggle:show_credit_history',
						),
					)
				);
				?>
				<?php sscp_field_toggle( 'dash_show_stats', __( 'Show the balance summary cards', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_open( 'dash_show_stats' ); ?>
					<p class="description"><?php esc_html_e( 'Choose which summary cards appear.', 'relywp-store-credit-wallet' ); ?></p>
					<?php sscp_field_toggle( 'dash_show_stat_balance', __( 'Account Balance card', 'relywp-store-credit-wallet' ), 'credit:account' ); ?>
					<?php sscp_field_toggle( 'dash_show_stat_vouchers', __( 'Voucher Credit card', 'relywp-store-credit-wallet' ), 'credit:voucher' ); ?>
					<?php // The total only means something when there are two figures to add up. ?>
					<?php sscp_field_toggle( 'dash_show_stat_total', __( 'Total Available card', 'relywp-store-credit-wallet' ), 'credit:both' ); ?>
				<?php sscp_toggle_extra_close(); ?>
			</div>

			<?php /* ---- Overview ---- */ ?>
			<div class="sscp-subtab-panel sscp-hidden" data-subtab="overview">
				<p class="sscp-subtab-intro"><?php esc_html_e( 'The Overview tab introduces customers to all the ways they can build up and spend their credit. It is always the first tab.', 'relywp-store-credit-wallet' ); ?></p>
				<?php sscp_field_text( 'dash_tab_label_overview', __( 'Tab label:', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_field_toggle( 'dash_show_overview_intro', __( 'Show custom content at the top of the tab', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_open( 'dash_show_overview_intro' ); ?>
					<?php sscp_field_editor( 'dash_overview_intro', __( 'Custom content:', 'relywp-store-credit-wallet' ), __( 'This appears at the very top of the Overview tab, above the other sections.', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_close(); ?>
				<?php sscp_field_toggle( 'dash_show_ways_receive', __( 'Show the “Ways to Receive” section', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_open( 'dash_show_ways_receive' ); ?>
					<?php sscp_field_text( 'dash_ways_receive_title', __( 'Section heading:', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_close(); ?>
				<?php sscp_field_toggle( 'dash_show_ways_redeem', __( 'Show the “Ways to Redeem” section', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_open( 'dash_show_ways_redeem' ); ?>
					<?php sscp_field_text( 'dash_ways_redeem_title', __( 'Section heading:', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_close(); ?>
			</div>

			<?php /* ---- Cashback ---- */ ?>
			<div class="sscp-subtab-panel sscp-hidden" data-subtab="cashback">
				<p class="sscp-subtab-intro"><?php esc_html_e( 'The Cashback tab promotes your rewards program and shows the customer’s earning history.', 'relywp-store-credit-wallet' ); ?></p>
				<?php sscp_field_toggle( 'dash_show_cashback', __( 'Show the Cashback tab', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_open( 'dash_show_cashback' ); ?>
					<?php sscp_field_text( 'dash_tab_label_cashback', __( 'Tab label:', 'relywp-store-credit-wallet' ) ); ?>
					<?php sscp_field_toggle( 'dash_cashback_show_hero', __( 'Hero banner', 'relywp-store-credit-wallet' ) ); ?>
					<?php sscp_toggle_extra_open( 'dash_cashback_show_hero' ); ?>
						<p class="description"><?php esc_html_e( 'Customise the hero banner text. Leave a field blank to use the default wording. Use {rate} for the cashback percentage and {label} for the credit label.', 'relywp-store-credit-wallet' ); ?></p>
						<br/>
						<?php sscp_field_text( 'dash_cashback_hero_eyebrow', __( 'Eyebrow text:', 'relywp-store-credit-wallet' ), __( 'Small label above the heading. Default: “Rewards Program”.', 'relywp-store-credit-wallet' ) ); ?>
						<?php sscp_field_text( 'dash_cashback_hero_title', __( 'Heading:', 'relywp-store-credit-wallet' ), __( 'Default: “Earn {rate}% back as {label} on everything you buy”.', 'relywp-store-credit-wallet' ) ); ?>
						<?php sscp_field_textarea( 'dash_cashback_hero_desc', __( 'Description:', 'relywp-store-credit-wallet' ), __( 'Supporting paragraph below the heading.', 'relywp-store-credit-wallet' ) ); ?>
						<?php sscp_field_toggle( 'dash_cashback_show_cta', __( 'Show the call-to-action button', 'relywp-store-credit-wallet' ) ); ?>
						<?php sscp_toggle_extra_open( 'dash_cashback_show_cta' ); ?>
							<?php sscp_field_text( 'dash_cashback_hero_cta', __( 'Button text:', 'relywp-store-credit-wallet' ), __( 'Default: “Start shopping & earning”.', 'relywp-store-credit-wallet' ) ); ?>
						<?php sscp_toggle_extra_close(); ?>
					<?php sscp_toggle_extra_close(); ?>
					<?php sscp_field_toggle( 'dash_cashback_show_stats', __( 'Earning statistics', 'relywp-store-credit-wallet' ) ); ?>
					<?php sscp_field_toggle( 'dash_cashback_show_benefits', __( 'Benefits grid', 'relywp-store-credit-wallet' ) ); ?>
					<?php sscp_field_toggle( 'dash_cashback_show_how', __( '“How it works” steps', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_close(); ?>
			</div>

			<?php /* ---- Buy Credit ---- */ ?>
			<div class="sscp-subtab-panel sscp-hidden" data-subtab="buy">
				<p class="sscp-subtab-intro"><?php esc_html_e( 'The Buy Credit tab lets customers top up their balance or purchase a voucher.', 'relywp-store-credit-wallet' ); ?></p>
				<?php sscp_field_toggle( 'dash_show_buy', __( 'Show the Buy Credit tab', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_open( 'dash_show_buy' ); ?>
					<?php sscp_field_text( 'dash_tab_label_buy', __( 'Tab label:', 'relywp-store-credit-wallet' ), __( 'Leave blank to use “Buy Credit” (or “Buy Voucher” for voucher-only stores).', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_close(); ?>
			</div>

			<?php /* ---- My Vouchers ---- */ ?>
			<div class="sscp-subtab-panel sscp-hidden" data-subtab="vouchers">
				<p class="sscp-subtab-intro"><?php esc_html_e( 'The My Vouchers tab lists a customer’s credit vouchers and the tools to redeem, convert, or create them.', 'relywp-store-credit-wallet' ); ?></p>
				<?php sscp_field_toggle( 'dash_show_vouchers', __( 'Show the My Vouchers tab', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_open( 'dash_show_vouchers' ); ?>
					<?php sscp_field_text( 'dash_tab_label_vouchers', __( 'Tab label:', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_close(); ?>
			</div>

			<?php /* ---- Gift Credit ---- */ ?>
			<div class="sscp-subtab-panel sscp-hidden" data-subtab="gift">
				<p class="sscp-subtab-intro"><?php esc_html_e( 'The Gift Credit tab lets customers send credit to friends and family.', 'relywp-store-credit-wallet' ); ?></p>
				<?php sscp_field_toggle( 'dash_show_gift', __( 'Show the Gift Credit tab', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_open( 'dash_show_gift' ); ?>
					<?php sscp_field_text( 'dash_tab_label_gift', __( 'Tab label:', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_close(); ?>
			</div>

			<?php /* ---- History ---- */ ?>
			<div class="sscp-subtab-panel sscp-hidden" data-subtab="history">
				<p class="sscp-subtab-intro"><?php esc_html_e( 'The History tab shows a timeline of every change to the customer’s credit balance.', 'relywp-store-credit-wallet' ); ?></p>
				<?php sscp_field_toggle( 'show_credit_history', __( 'Show the History tab', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_toggle_extra_open( 'show_credit_history' ); ?>
					<?php sscp_field_text( 'dash_tab_label_history', __( 'Tab label:', 'relywp-store-credit-wallet' ) ); ?>
					<?php sscp_field_number( 'history_rows', __( 'Rows to display:', 'relywp-store-credit-wallet' ), array( 'step' => '1', 'min' => '1', 'max' => '200' ) ); ?>
				<?php sscp_toggle_extra_close(); ?>
			</div>

		</div>
	</div>
	<?php
	sscp_section_close();
}
