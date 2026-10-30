<?php
/**
 * Email notifications settings tab.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render a single email's settings as a collapsible accordion card.
 *
 * The header shows the email's name, description and enable switch; clicking
 * it reveals the subject, content editor and test button. The TinyMCE editor
 * is initialised by admin-settings.js the first time a card is opened, so the
 * tab does not start nine editor instances on page load.
 *
 * An email that can never be sent with the current settings - a top-up override
 * while top-ups are off, a voucher email in an account-only store - is hidden
 * rather than left as noise. Its fields stay in the form, so the wording is kept
 * for whenever the feature is switched back on.
 *
 * @param string $email_id   Registry key.
 * @param array  $cfg        Registry config for this email.
 * @param bool   $show_toggle Whether to render the enable toggle.
 * @param string $when       Optional condition string - see sscp_show_when_met().
 */
function sscp_render_email_settings_block( $email_id, $cfg, $show_toggle = true, $when = '' ) {
	$label   = isset( $cfg['label'] ) ? $cfg['label'] : $email_id;
	$desc    = isset( $cfg['desc'] ) ? $cfg['desc'] : '';
	$body_id = 'sscp-email-body-' . sanitize_key( $email_id );
	?>
	<div class="sscp-email-accordion<?php echo esc_attr( $when && ! sscp_show_when_met( $when ) ? ' sscp-hidden' : '' ); ?>"
		<?php echo $when ? 'data-sscp-show-when="' . esc_attr( $when ) . '"' : ''; ?>>
		<div class="sscp-email-accordion-header" role="button" tabindex="0" aria-expanded="false" aria-controls="<?php echo esc_attr( $body_id ); ?>">
			<?php if ( $show_toggle ) : ?>
				<label class="sscp-email-accordion-switch" title="<?php esc_attr_e( 'Enable or disable this email', 'relywp-store-credit-wallet' ); ?>">
					<span class="sscp-toggle-switch">
						<input type="checkbox" name="<?php echo esc_attr( $cfg['toggle'] ); ?>" <?php checked( sscp_option_enabled( $cfg['toggle'] ) ); ?> />
						<span class="sscp-toggle-slider"></span>
					</span>
					<span class="screen-reader-text"><?php esc_html_e( 'Enable this email', 'relywp-store-credit-wallet' ); ?></span>
				</label>
			<?php endif; ?>
			<span class="sscp-email-accordion-titles">
				<strong><?php echo esc_html( $label ); ?></strong>
				<?php if ( $desc ) : ?><span class="sscp-email-accordion-desc"><?php echo esc_html( $desc ); ?></span><?php endif; ?>
			</span>
			<span class="dashicons dashicons-arrow-down-alt2 sscp-email-accordion-chevron" aria-hidden="true"></span>
		</div>

		<div class="sscp-email-accordion-body sscp-hidden" id="<?php echo esc_attr( $body_id ); ?>">
			<?php sscp_field_text( $cfg['subject'], __( 'Subject', 'relywp-store-credit-wallet' ) ); ?>
			<?php sscp_field_editor_lazy( $cfg['body'], __( 'Email content', 'relywp-store-credit-wallet' ), __( 'Use the merge tags listed above to personalise this email.', 'relywp-store-credit-wallet' ) ); ?>
			<p>
				<button type="button" class="button sscp-preview-email"
					data-email-id="<?php echo esc_attr( $email_id ); ?>"
					data-subject-field="<?php echo esc_attr( $cfg['subject'] ); ?>"
					data-body-field="<?php echo esc_attr( $cfg['body'] ); ?>">
					<?php esc_html_e( 'Send a test to my email', 'relywp-store-credit-wallet' ); ?>
				</button>
				<span class="sscp-preview-email-status" aria-live="polite"></span>
			</p>
		</div>
	</div>
	<?php
}

/**
 * Render the email settings tab.
 */
function sscp_settings_tab_email() {
	$registry = sscp_email_registry();
	?>
	<h3><?php esc_html_e( 'Email Notifications', 'relywp-store-credit-wallet' ); ?></h3>
	<p><?php esc_html_e( 'Customise the subject and content of every email the plugin sends. Click an email to expand it, use the switch to turn it on or off, and use the test button to send yourself a preview after saving.', 'relywp-store-credit-wallet' ); ?></p>

	<?php
	/* Merge-tag reference box. */
	$tags = sscp_email_merge_tags();
	?>
	<div class="sscp-info-box sscp-email-tags">
		<h4><?php esc_html_e( 'Available merge tags', 'relywp-store-credit-wallet' ); ?></h4>
		<p><?php esc_html_e( 'Insert any of these into a subject or email content and they will be replaced automatically. Tags that do not apply to a given email are simply left blank.', 'relywp-store-credit-wallet' ); ?></p>
		<ul class="sscp-email-tag-list">
			<?php foreach ( $tags as $tag => $tag_desc ) : ?>
				<li><code><?php echo esc_html( $tag ); ?></code> <span><?php echo esc_html( $tag_desc ); ?></span></li>
			<?php endforeach; ?>
		</ul>
	</div>

	<h4 class="sscp-email-group-title"><?php esc_html_e( 'Store credit added', 'relywp-store-credit-wallet' ); ?></h4>
	<?php
	if ( isset( $registry['credit_added'] ) ) {
		sscp_render_email_settings_block( 'credit_added', $registry['credit_added'] );
	}
	?>

	<p class="description sscp-email-group-note">
		<?php esc_html_e( 'Want different wording for specific situations? Enable any override below to replace the default email above for that case only.', 'relywp-store-credit-wallet' ); ?>
	</p>
	<?php
	/*
	 * Each override only ever fires for one source of credit, so it follows the
	 * feature that produces it. "Earned from a purchase" has no single owner -
	 * cashback, the Points and Rewards integration and custom code all award
	 * credit through it - so it is always offered.
	 */
	$overrides = array(
		'credit_earn'     => '',
		'credit_topup'    => 'toggle:enable_credit_topup',
		'credit_giftcard' => 'toggle:enable_giftcard_products',
		'credit_refund'   => 'toggle:enable_refund_to_credit',
	);
	foreach ( $overrides as $id => $when ) {
		if ( isset( $registry[ $id ] ) ) {
			sscp_render_email_settings_block( $id, $registry[ $id ], true, $when );
		}
	}

	/*
	 * Voucher issue and gift-by-voucher emails need the voucher type; a balance
	 * gift is a direct account-to-account transfer, so it needs account credit
	 * and the gifting feature behind it.
	 */
	$voucher_emails = array(
		'voucher_created' => 'credit:voucher',
		'gift'            => 'credit:voucher',
		'gift_balance'    => 'credit:account toggle:enable_gifting toggle:gift_allow_balance',
	);
	$voucher_group  = 'credit:voucher|toggle:enable_gifting';
	?>
	<h4 class="sscp-email-group-title<?php echo esc_attr( sscp_show_when_met( $voucher_group ) ? '' : ' sscp-hidden' ); ?>"
		data-sscp-show-when="<?php echo esc_attr( $voucher_group ); ?>"><?php esc_html_e( 'Vouchers & gifting', 'relywp-store-credit-wallet' ); ?></h4>
	<?php
	foreach ( $voucher_emails as $id => $when ) {
		if ( isset( $registry[ $id ] ) ) {
			sscp_render_email_settings_block( $id, $registry[ $id ], true, $when );
		}
	}

	if ( isset( $registry['expiry'] ) ) :
		// The reminder is switched on from the Credit Expiry tab; only its wording
		// is edited here, so this follows that tab's own toggles.
		$expiry_when = 'credit:account toggle:enable_credit_expiry toggle:credit_expiry_reminder';
		?>
		<div class="<?php echo esc_attr( sscp_show_when_met( $expiry_when ) ? '' : 'sscp-hidden' ); ?>" data-sscp-show-when="<?php echo esc_attr( $expiry_when ); ?>">
			<h4 class="sscp-email-group-title"><?php esc_html_e( 'Credit expiry', 'relywp-store-credit-wallet' ); ?></h4>
			<p class="description sscp-email-group-note">
				<?php esc_html_e( 'Enable or disable this reminder from the Credit Expiry tab. Here you can customise its wording.', 'relywp-store-credit-wallet' ); ?>
			</p>
			<?php sscp_render_email_settings_block( 'expiry', $registry['expiry'], false ); ?>
		</div>
		<?php
	endif;

	if ( isset( $registry['subs_renewal_credit'], $registry['subs_renewal_failed'], $registry['subs_low_balance'] ) ) :
		// Rendered whatever the current settings so their toggles stay in the form;
		// each one only shows while the feature that sends it is switched on.
		$gateway_when  = 'credit:account toggle:subs_gateway_enabled';
		$credit_when   = 'credit:account toggle:subs_gateway_enabled|!select:subs_renewal_credit_mode=off';
		$reminder_when = $gateway_when . ' toggle:subs_low_balance_reminder';
		?>
		<div class="<?php echo esc_attr( sscp_show_when_met( $credit_when ) ? '' : 'sscp-hidden' ); ?>" data-sscp-show-when="<?php echo esc_attr( $credit_when ); ?>">
			<h4 class="sscp-email-group-title"><?php esc_html_e( 'Subscriptions', 'relywp-store-credit-wallet' ); ?></h4>
			<p class="description sscp-email-group-note">
				<?php esc_html_e( 'Sent for WooCommerce Subscriptions renewals. The low balance reminder is switched on from the Subscriptions tab.', 'relywp-store-credit-wallet' ); ?>
			</p>
		</div>
		<?php
		sscp_render_email_settings_block( 'subs_renewal_credit', $registry['subs_renewal_credit'], true, $credit_when );
		sscp_render_email_settings_block( 'subs_renewal_failed', $registry['subs_renewal_failed'], true, $gateway_when );
		sscp_render_email_settings_block( 'subs_low_balance', $registry['subs_low_balance'], false, $reminder_when );
	endif;
}
