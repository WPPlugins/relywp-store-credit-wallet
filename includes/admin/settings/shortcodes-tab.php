<?php
/**
 * Shortcodes settings tab.
 *
 * A read-only reference listing every shortcode the plugin provides, grouped
 * into sub-tabs with a one-click copy button for each. No settings are saved
 * from this tab (the inputs have no name attribute).
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the Shortcodes settings tab.
 */
function sscp_settings_tab_shortcodes() {
	$credit_label = sscp_credit_label();

	$shortcode_groups = array(
		'balance'  => array(
			'icon'  => '💳',
			'label' => esc_html__( 'Balance', 'relywp-store-credit-wallet' ),
			'items' => array(
				array( 'code' => '[sscp_balance]', 'label' => esc_html__( 'Total available credit (account balance plus vouchers) for the logged-in customer.', 'relywp-store-credit-wallet' ) ),
				array( 'code' => '[sscp_balance type="account"]', 'label' => esc_html__( 'Account balance only.', 'relywp-store-credit-wallet' ) ),
				array( 'code' => '[sscp_balance type="voucher"]', 'label' => esc_html__( 'Voucher credit only.', 'relywp-store-credit-wallet' ) ),
			),
		),
		'activity' => array(
			'icon'  => '🕑',
			'label' => esc_html__( 'Activity & Top-up', 'relywp-store-credit-wallet' ),
			'items' => array(
				array( 'code' => '[sscp_credit_history]', 'label' => esc_html__( 'Table of the customer’s credit activity.', 'relywp-store-credit-wallet' ) ),
				array( 'code' => '[sscp_credit_history rows="20"]', 'label' => esc_html__( 'Limit how many rows of activity are shown.', 'relywp-store-credit-wallet' ) ),
				array( 'code' => '[sscp_credit_topup]', 'label' => esc_html__( 'The buy-credit / top-up form so customers can load their wallet.', 'relywp-store-credit-wallet' ) ),
			),
		),
		'public'   => array(
			'icon'  => '🎟️',
			'label' => esc_html__( 'Public', 'relywp-store-credit-wallet' ),
			'items' => array(
				array( 'code' => '[sscp_balance_check]', 'label' => esc_html__( 'Public voucher balance lookup (no login required) - great for gift recipients to check a code’s remaining balance.', 'relywp-store-credit-wallet' ) ),
			),
		),
	);
	?>
	<h3><?php esc_html_e( 'Shortcodes', 'relywp-store-credit-wallet' ); ?></h3>
	<p><?php esc_html_e( 'Use these shortcodes to show store credit balances, history, and tools anywhere on your site.', 'relywp-store-credit-wallet' ); ?></p>

	<?php sscp_section_open(
		esc_html__( 'Shortcode Library', 'relywp-store-credit-wallet' ),
		esc_html__( 'Copy the shortcode for the balance, activity, or tool you want to display, then paste it into any page, post, or widget.', 'relywp-store-credit-wallet' )
	); ?>

		<div class="sscp-subtabs" data-sscp-subtabs>
			<div class="sscp-subtabs-nav" role="tablist" aria-label="<?php echo esc_attr__( 'Shortcode categories', 'relywp-store-credit-wallet' ); ?>">
				<?php $first = true; foreach ( $shortcode_groups as $group_key => $group ) : ?>
					<button type="button" class="sscp-subtab<?php echo esc_attr( $first ? ' is-active' : '' ); ?>" data-subtab="<?php echo esc_attr( $group_key ); ?>" role="tab">
						<span class="sscp-subtab-icon" aria-hidden="true"><?php echo esc_html( $group['icon'] ); ?></span>
						<span class="sscp-subtab-text"><?php echo esc_html( $group['label'] ); ?></span>
					</button>
				<?php $first = false; endforeach; ?>
			</div>

			<div class="sscp-subtabs-panels">
				<?php $first = true; foreach ( $shortcode_groups as $group_key => $group ) : ?>
					<div class="sscp-subtab-panel<?php echo esc_attr( $first ? '' : ' sscp-hidden' ); ?>" data-subtab="<?php echo esc_attr( $group_key ); ?>">
						<div class="sscp-shortcode-list">
							<?php foreach ( $group['items'] as $index => $shortcode ) :
								$field_id = 'sscp-shortcode-' . sanitize_key( $group_key ) . '-' . (int) $index;
								?>
								<div class="sscp-shortcode-item">
									<label for="<?php echo esc_attr( $field_id ); ?>" class="sscp-shortcode-label">
										<?php echo esc_html( $shortcode['label'] ); ?>
									</label>
									<div class="sscp-shortcode-field">
										<input type="text" id="<?php echo esc_attr( $field_id ); ?>" class="regular-text code" value="<?php echo esc_attr( $shortcode['code'] ); ?>" readonly />
										<button type="button" class="button sscp-copy-shortcode" data-copy-target="#<?php echo esc_attr( $field_id ); ?>" data-copied-text="<?php echo esc_attr__( 'Copied!', 'relywp-store-credit-wallet' ); ?>" data-error-text="<?php echo esc_attr__( 'Copy failed.', 'relywp-store-credit-wallet' ); ?>">
											<?php esc_html_e( 'Copy', 'relywp-store-credit-wallet' ); ?>
										</button>
										<span class="sscp-copy-status" aria-live="polite"></span>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
				<?php $first = false; endforeach; ?>
			</div>
		</div>

	<?php sscp_section_close(); ?>

	<?php sscp_section_open(
		esc_html__( 'Optional Attributes', 'relywp-store-credit-wallet' ),
		esc_html__( 'Add these attributes to customise a shortcode’s output when needed.', 'relywp-store-credit-wallet' )
	); ?>
		<ul class="sscp-shortcode-attrs">
			<li><code>type</code> - <?php esc_html_e( 'On [sscp_balance], choose "total" (default), "account", or "voucher".', 'relywp-store-credit-wallet' ); ?></li>
			<li><code>rows</code> - <?php esc_html_e( 'On [sscp_credit_history], the number of activity rows to show (default 10).', 'relywp-store-credit-wallet' ); ?></li>
			<li><code>title</code>, <code>description</code>, <code>button</code>, <code>placeholder</code> - <?php esc_html_e( 'On [sscp_balance_check], customise the heading, help text, button label, and input placeholder.', 'relywp-store-credit-wallet' ); ?></li>
		</ul>
		<p class="description">
			<?php
			printf(
				/* translators: %s: the store credit label (e.g. "store credit"). */
				esc_html__( 'The %s label shown by these shortcodes follows your General settings.', 'relywp-store-credit-wallet' ),
				esc_html( $credit_label )
			);
			?>
		</p>
	<?php sscp_section_close(); ?>
	<?php
}
