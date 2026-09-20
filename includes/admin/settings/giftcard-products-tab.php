<?php
/**
 * Store Credit Products settings tab.
 *
 * Sell store credit / gift cards as normal WooCommerce catalog products.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the Store Credit Products settings tab.
 */
function sscp_settings_tab_giftcard_products() {
	?>
	<h3><?php esc_html_e( 'Store Credit Products', 'relywp-store-credit-wallet' ); ?></h3>
	<p><?php esc_html_e( 'Sell store credit and gift cards as normal products in your catalog. Shoppers can browse them, choose an amount, and even send the credit to someone else as a gift.', 'relywp-store-credit-wallet' ); ?></p>

	<?php sscp_section_open( esc_html__( 'Enable Store Credit Products', 'relywp-store-credit-wallet' ), esc_html__( 'Adds a "Store credit / gift card" product type to WooCommerce.', 'relywp-store-credit-wallet' ), 'sscp-settings-section--master' ); ?>
		<?php sscp_field_toggle( 'enable_giftcard_products', __( 'Sell store credit and gift cards as catalog products', 'relywp-store-credit-wallet' ) ); ?>
		<p class="description">
			<?php esc_html_e( 'Once enabled, add a product and set its product type to "Store credit / gift card". Its Store Credit tab sets the credit amount (customer-chosen, fixed denominations, a fixed amount, or equal to the price) and can replace the product image with a dynamic gift-card image that shows the amount.', 'relywp-store-credit-wallet' ); ?>
		</p>

		<?php
		// Quick generator: spin up a ready-to-edit store credit product without
		// leaving this page. Pointless while the feature is off, since the
		// product it creates would not grant any credit.
		if ( current_user_can( 'edit_products' ) ) :
			sscp_show_when_open( 'toggle:enable_giftcard_products', '' );
			$sscp_gen_symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '';

			/* translators: %s: store currency symbol. */
			$sscp_gen_price_label = sprintf( __( 'Price (%s)', 'relywp-store-credit-wallet' ), $sscp_gen_symbol );
			/* translators: %s: store currency symbol. */
			$sscp_gen_amount_label = sprintf( __( 'Credit granted (%s)', 'relywp-store-credit-wallet' ), $sscp_gen_symbol );
			/* translators: %s: store currency symbol. */
			$sscp_gen_presets_label = sprintf( __( 'Denominations (%s)', 'relywp-store-credit-wallet' ), $sscp_gen_symbol );
			?>
			<div class="sscp-giftcard-generator" id="sscp-giftcard-generator">
				<button type="button" class="button button-secondary sscp-giftcard-generator-toggle" aria-expanded="false" aria-controls="sscp-giftcard-generator-form">
					<?php esc_html_e( 'Create a store credit product', 'relywp-store-credit-wallet' ); ?>
				</button>

				<div class="sscp-giftcard-generator-form sscp-hidden" id="sscp-giftcard-generator-form">
					<p class="sscp-gen-row">
						<label for="sscp-gen-name"><?php esc_html_e( 'Product name', 'relywp-store-credit-wallet' ); ?></label>
						<input type="text" id="sscp-gen-name" class="regular-text" value="<?php echo esc_attr__( 'Gift Card', 'relywp-store-credit-wallet' ); ?>" />
					</p>
					<p class="sscp-gen-row">
						<label for="sscp-gen-mode"><?php esc_html_e( 'Credit amount', 'relywp-store-credit-wallet' ); ?></label>
						<select id="sscp-gen-mode">
							<option value="custom"><?php esc_html_e( 'Let the customer choose the amount', 'relywp-store-credit-wallet' ); ?></option>
							<option value="preset"><?php esc_html_e( 'Fixed denominations (customer picks one)', 'relywp-store-credit-wallet' ); ?></option>
							<option value="fixed"><?php esc_html_e( 'A fixed credit amount', 'relywp-store-credit-wallet' ); ?></option>
							<option value="price"><?php esc_html_e( 'Equal to the price paid', 'relywp-store-credit-wallet' ); ?></option>
						</select>
					</p>
					<p class="sscp-gen-row sscp-gen-field sscp-gen-field-preset sscp-hidden">
						<label for="sscp-gen-presets"><?php echo esc_html( $sscp_gen_presets_label ); ?></label>
						<input type="text" id="sscp-gen-presets" class="regular-text" placeholder="25, 50, 100" />
						<span class="description sscp-gen-desc"><?php esc_html_e( 'Comma-separated amounts the customer can pick from. They pay the amount they pick.', 'relywp-store-credit-wallet' ); ?></span>
					</p>
					<p class="sscp-gen-row sscp-gen-field sscp-gen-field-price sscp-hidden">
						<label for="sscp-gen-price"><?php echo esc_html( $sscp_gen_price_label ); ?></label>
						<input type="number" id="sscp-gen-price" class="regular-text" step="0.01" min="0" placeholder="0.00" />
						<span class="description sscp-gen-desc"><?php esc_html_e( 'What the customer pays for this product.', 'relywp-store-credit-wallet' ); ?></span>
					</p>
					<p class="sscp-gen-row sscp-gen-field sscp-gen-field-fixed sscp-hidden">
						<label for="sscp-gen-amount"><?php echo esc_html( $sscp_gen_amount_label ); ?></label>
						<input type="number" id="sscp-gen-amount" class="regular-text" step="0.01" min="0" placeholder="0.00" />
						<span class="description sscp-gen-desc"><?php esc_html_e( 'Credit given per item, regardless of the price paid.', 'relywp-store-credit-wallet' ); ?></span>
					</p>
					<p class="sscp-gen-row sscp-gen-field sscp-gen-field-custom sscp-hidden">
						<label><?php esc_html_e( 'Amount range', 'relywp-store-credit-wallet' ); ?></label>
						<span class="sscp-gen-range">
							<input type="number" id="sscp-gen-min" class="small-text" step="0.01" min="0" placeholder="<?php esc_attr_e( 'Min', 'relywp-store-credit-wallet' ); ?>" />
							<span aria-hidden="true">&ndash;</span>
							<input type="number" id="sscp-gen-max" class="small-text" step="0.01" min="0" placeholder="<?php esc_attr_e( 'Max', 'relywp-store-credit-wallet' ); ?>" />
						</span>
						<span class="description sscp-gen-desc"><?php esc_html_e( 'Optional limits on the amount a customer can choose. Leave blank for none.', 'relywp-store-credit-wallet' ); ?></span>
					</p>
					<?php // With one credit system enabled there is nothing to pick: "Use global default" resolves to that system. ?>
					<p class="sscp-gen-row sscp-requires-credit<?php echo esc_attr( sscp_credit_types_requirement_met( 'both' ) ? '' : ' sscp-hidden' ); ?>" data-requires-credit="both">
						<label for="sscp-gen-delivery"><?php esc_html_e( 'Deliver as', 'relywp-store-credit-wallet' ); ?></label>
						<select id="sscp-gen-delivery">
							<option value="default"><?php esc_html_e( 'Use global default', 'relywp-store-credit-wallet' ); ?></option>
							<option value="account"><?php esc_html_e( 'Account balance', 'relywp-store-credit-wallet' ); ?></option>
							<option value="voucher"><?php esc_html_e( 'Credit voucher', 'relywp-store-credit-wallet' ); ?></option>
						</select>
					</p>
					<p class="sscp-gen-row sscp-gen-check">
						<label for="sscp-gen-image">
							<input type="checkbox" id="sscp-gen-image" value="1" checked="checked" />
							<?php esc_html_e( 'Use a dynamic gift-card image as the product image', 'relywp-store-credit-wallet' ); ?>
						</label>
						<span class="description sscp-gen-desc"><?php esc_html_e( 'Starts from your Voucher Gift Card Image design and shows the credit amount. You can restyle it on the product.', 'relywp-store-credit-wallet' ); ?></span>
					</p>
					<p class="sscp-gen-actions">
						<button type="button" class="button button-primary sscp-giftcard-generate"><?php esc_html_e( 'Create product', 'relywp-store-credit-wallet' ); ?></button>
						<span class="spinner sscp-gen-spinner"></span>
					</p>
					<div class="sscp-gen-result sscp-hidden" role="status" aria-live="polite"></div>
				</div>
			</div>
			<?php sscp_show_when_close(); ?>
		<?php endif; ?>
	<?php sscp_section_close(); ?>

	<?php sscp_toggle_extra_open( 'enable_giftcard_products' ); ?>

		<?php sscp_section_open( esc_html__( 'Delivery', 'relywp-store-credit-wallet' ), esc_html__( 'How purchased credit reaches the customer when they keep it themselves.', 'relywp-store-credit-wallet' ) ); ?>
			<?php sscp_field_credit_delivery( 'giftcard_default_delivery', __( 'Default delivery method:', 'relywp-store-credit-wallet' ), __( 'Used when a product does not set its own delivery method. Individual products can override this.', 'relywp-store-credit-wallet' ) ); ?>
			<?php sscp_delivery_extra_open( 'giftcard_default_delivery', 'voucher' ); ?>
				<?php sscp_field_number( 'giftcard_default_expiry_days', __( 'Voucher expiry:', 'relywp-store-credit-wallet' ), array( 'suffix' => __( 'days', 'relywp-store-credit-wallet' ), 'desc' => __( 'Days until a voucher issued from these products expires. Set 0 to use the global credit expiry setting.', 'relywp-store-credit-wallet' ) ) ); ?>
			<?php sscp_delivery_extra_close(); ?>
		<?php sscp_section_close(); ?>

		<?php sscp_section_open( esc_html__( 'Gifting to a Recipient', 'relywp-store-credit-wallet' ), esc_html__( 'Let customers send the credit to someone else at checkout. Gifts are delivered as a credit voucher, so this requires credit vouchers to be enabled.', 'relywp-store-credit-wallet' ), '', 'voucher' ); ?>
			<?php sscp_field_toggle( 'giftcard_allow_recipient', __( 'Allow sending store credit products as a gift to someone else', 'relywp-store-credit-wallet' ) ); ?>
			<?php sscp_toggle_extra_open( 'giftcard_allow_recipient' ); ?>
				<?php sscp_field_toggle( 'giftcard_allow_message', __( 'Allow a personal gift message', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_field_text( 'giftcard_gift_toggle_label', __( '"Send as a gift" label:', 'relywp-store-credit-wallet' ), __( 'The checkbox label shown on the product page.', 'relywp-store-credit-wallet' ) ); ?>
				<?php sscp_field_text( 'giftcard_recipient_heading', __( 'Gift details heading:', 'relywp-store-credit-wallet' ), __( 'Shown above the recipient fields on the product page.', 'relywp-store-credit-wallet' ) ); ?>
			<?php sscp_toggle_extra_close(); ?>
		<?php sscp_section_close(); ?>

	<?php sscp_toggle_extra_close(); ?>
	<?php
}
