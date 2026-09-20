<?php
/**
 * Refund to Store Credit settings tab.
 *
 * Adds a "Refund as Store Credit" button on the admin edit order screen so
 * shop managers can return money to a customer's store credit balance instead
 * of (or as well as) refunding to the original payment method.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the Refund to Store Credit settings tab.
 */
function sscp_settings_tab_refund() {
	?>
	<h3><?php esc_html_e( 'Refund to Store Credit', 'relywp-store-credit-wallet' ); ?></h3>
	<p><?php esc_html_e( 'Add a button to the order edit screen so you can refund all or part of an order straight to the customer’s store credit balance.', 'relywp-store-credit-wallet' ); ?></p>

	<?php sscp_section_open( esc_html__( 'Refund to Store Credit', 'relywp-store-credit-wallet' ), esc_html__( 'When editing an order and processing a refund, show a button that returns the refund amount as store credit.', 'relywp-store-credit-wallet' ), 'sscp-settings-section--master' ); ?>
		<?php sscp_field_toggle( 'enable_refund_to_credit', __( 'Show a “Refund as Store Credit” button on the order edit screen', 'relywp-store-credit-wallet' ) ); ?>
		<?php sscp_toggle_extra_open( 'enable_refund_to_credit' ); ?>
			<?php
			sscp_field_text(
				'refund_credit_button_label',
				__( 'Button label:', 'relywp-store-credit-wallet' ),
				__( 'Use {amount} for the refund amount and {label} for your store credit label.', 'relywp-store-credit-wallet' )
			);
			?>
			<?php
			sscp_field_credit_delivery(
				'refund_credit_delivery',
				__( 'Deliver refunded credit as:', 'relywp-store-credit-wallet' ),
				__( 'Choose whether the refunded amount is added to the account balance or issued as a credit voucher.', 'relywp-store-credit-wallet' )
			);
			?>
			<?php
			sscp_field_text(
				'refund_credit_note',
				__( 'Credit log note:', 'relywp-store-credit-wallet' ),
				__( 'Recorded against the customer’s credit history. Use {order} for the order number.', 'relywp-store-credit-wallet' )
			);
			?>
			<p class="description">
				<?php
				printf(
					/* translators: %s: link to the email settings tab. */
					esc_html__( 'A notification email can be sent to the customer when credit is refunded. Configure it under %s.', 'relywp-store-credit-wallet' ),
					'<a href="#" class="sscp-switch-tab" data-target-tab="emails">' . esc_html__( 'Email Notifications', 'relywp-store-credit-wallet' ) . '</a>'
				);
				?>
			</p>
		<?php sscp_toggle_extra_close(); ?>
	<?php sscp_section_close(); ?>
	<?php
}
