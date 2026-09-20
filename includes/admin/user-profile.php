<?php
/**
 * Admin: store credit fields on the user edit screen.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Output the store credit section on the user profile screen.
 *
 * @param WP_User $user User being edited.
 */
function sscp_render_user_profile_fields( $user ) {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	$balance = sscp_get_balance( $user->ID );
	?>
	<h2><?php esc_html_e( 'Store Credit', 'relywp-store-credit-wallet' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th><label for="sscp_profile_balance"><?php esc_html_e( 'Account balance', 'relywp-store-credit-wallet' ); ?></label></th>
			<td>
				<input type="number" step="0.01" min="0" name="sscp_profile_balance" id="sscp_profile_balance" value="<?php echo esc_attr( $balance ); ?>" class="regular-text" />
				<?php wp_nonce_field( 'sscp_save_profile_credit', 'sscp_profile_nonce' ); ?>
				<p class="description"><?php esc_html_e( 'Set this customer\'s store credit balance directly. The change will be recorded in the activity log.', 'relywp-store-credit-wallet' ); ?></p>
				<p class="description">
					<?php
					printf(
						/* translators: %s: voucher credit amount */
						esc_html__( 'Voucher credit available: %s', 'relywp-store-credit-wallet' ),
						wp_kses_post( sscp_format_credit( sscp_get_total_voucher_credit( $user->ID ) ) )
					);
					?>
				</p>
			</td>
		</tr>
	</table>
	<?php
}
add_action( 'show_user_profile', 'sscp_render_user_profile_fields' );
add_action( 'edit_user_profile', 'sscp_render_user_profile_fields' );

/**
 * Save the store credit balance from the user profile screen.
 *
 * @param int $user_id Edited user ID.
 */
function sscp_save_user_profile_fields( $user_id ) {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	if ( ! isset( $_POST['sscp_profile_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sscp_profile_nonce'] ) ), 'sscp_save_profile_credit' ) ) {
		return;
	}

	if ( ! isset( $_POST['sscp_profile_balance'] ) ) {
		return;
	}

	$new_balance = sscp_sanitize_amount_input( sanitize_text_field( wp_unslash( $_POST['sscp_profile_balance'] ) ) );
	$current     = sscp_get_balance( $user_id );
	$diff        = round( $new_balance - $current, 4 );

	if ( 0.0 !== $diff ) {
		sscp_adjust_balance( $user_id, $diff, 'admin', __( 'Adjusted from user profile', 'relywp-store-credit-wallet' ) );
	}
}
add_action( 'personal_options_update', 'sscp_save_user_profile_fields' );
add_action( 'edit_user_profile_update', 'sscp_save_user_profile_fields' );
