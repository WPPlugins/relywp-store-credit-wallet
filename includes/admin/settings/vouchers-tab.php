<?php

/**
 * Vouchers settings tab.
 *
 * @package RelyWP Store Credit for WooCommerce
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Render the vouchers settings tab.
 */
function sscp_settings_tab_vouchers() {
    ?>
	<h3><?php 
    esc_html_e( 'Credit Vouchers', 'relywp-store-credit-wallet' );
    ?></h3>
	<p><?php 
    esc_html_e( 'Credit vouchers are coupon-style codes that carry a balance. Set up how vouchers are sold, generated and presented to customers. Create and manage individual vouchers from the Vouchers screen. These settings only apply to the credit voucher type.', 'relywp-store-credit-wallet' );
    ?></p>

	<?php 
    sscp_section_open( esc_html__( 'Voucher Codes', 'relywp-store-credit-wallet' ), esc_html__( 'Control how generated voucher codes look.', 'relywp-store-credit-wallet' ), 'sscp-settings-section--master' );
    ?>
		<?php 
    sscp_field_text( 'voucher_code_prefix', __( 'Voucher code prefix:', 'relywp-store-credit-wallet' ), __( 'Generated coupon codes start with this prefix, e.g. credit-ab12cd34ef.', 'relywp-store-credit-wallet' ) );
    ?>
	<?php 
    sscp_section_close();
    ?>

	<?php 
    sscp_section_open( esc_html__( 'Voucher Coupon Template', 'relywp-store-credit-wallet' ), esc_html__( 'Optionally configure a template coupon. Its restriction settings - product/category limits, minimum spend, individual use, free shipping and so on - are copied onto every voucher that is generated. The code, balance and assigned customer are always set automatically.', 'relywp-store-credit-wallet' ) );
    ?>
		<?php 
    $sscp_template_id = sscp_get_voucher_template_coupon_id();
    $sscp_has_template = $sscp_template_id && get_post( $sscp_template_id ) && 'shop_coupon' === get_post_type( $sscp_template_id );
    $sscp_create_url = wp_nonce_url( add_query_arg( 'sscp_voucher_template', 'create' ), 'sscp_voucher_template' );
    ?>
		<p>
			<?php 
    if ( $sscp_has_template ) {
        ?>
				<a href="<?php 
        echo esc_url( admin_url( 'post.php?post=' . $sscp_template_id . '&action=edit' ) );
        ?>" class="button"><?php 
        esc_html_e( 'Edit voucher template coupon', 'relywp-store-credit-wallet' );
        ?></a>
			<?php 
    } else {
        ?>
				<a href="<?php 
        echo esc_url( $sscp_create_url );
        ?>" class="button button-primary"><?php 
        esc_html_e( 'Create voucher template coupon', 'relywp-store-credit-wallet' );
        ?></a>
			<?php 
    }
    ?>
		</p>
		<p class="description"><?php 
    esc_html_e( 'The template coupon is hidden from the WooCommerce Coupons list and cannot be redeemed by customers.', 'relywp-store-credit-wallet' );
    ?></p>
	<?php 
    sscp_section_close();
    ?>

	<?php 
    // Voucher amounts are only ever chosen on the buy-credit form, so this
    // section follows the credit top-up feature as well as the voucher type.
    sscp_section_open(
        esc_html__( 'Buying Vouchers', 'relywp-store-credit-wallet' ),
        esc_html__( 'Choose how customers pick an amount when they buy a credit voucher from the “Buy Credit” area.', 'relywp-store-credit-wallet' ),
        '',
        'credit:voucher toggle:enable_credit_topup'
    );
    ?>
		<?php 
    sscp_field_select( 'voucher_amount_type', __( 'Voucher amounts:', 'relywp-store-credit-wallet' ), __( 'Let customers type any amount, or offer a set of fixed amounts they can pick from.', 'relywp-store-credit-wallet' ) );
    ?>
		<?php 
    sscp_select_extra_open( 'voucher_amount_type', 'fixed' );
    ?>
			<?php 
    sscp_field_voucher_fixed_amounts();
    ?>
		<?php 
    sscp_select_extra_close();
    ?>
	<?php 
    sscp_section_close();
    ?>

	<?php 
    sscp_section_open(
        esc_html__( 'Convert Balance into a Voucher', 'relywp-store-credit-wallet' ),
        esc_html__( 'Let customers turn part of their account balance into a credit voucher they can keep or share. Both credit types must be enabled.', 'relywp-store-credit-wallet' ),
        '',
        'both'
    );
    ?>
		<?php 
    sscp_field_toggle( 'voucher_allow_create_from_balance', __( 'Allow customers to create a voucher from their account balance', 'relywp-store-credit-wallet' ) );
    ?>
		<p class="description"><?php 
    esc_html_e( 'A “Convert balance to a voucher” form is shown on the My Vouchers tab in My Account.', 'relywp-store-credit-wallet' );
    ?></p>
	<?php 
    sscp_section_close();
    ?>

	<?php 
    sscp_settings_voucher_card_section();
    ?>
	<?php 
}

/**
 * Render the voucher redemption settings tab.
 */
function sscp_settings_tab_voucher_redemption() {
    ?>
	<h3><?php 
    esc_html_e( 'Voucher Redemption', 'relywp-store-credit-wallet' );
    ?></h3>
	<p><?php 
    esc_html_e( 'Control how customers redeem credit vouchers and use them alongside their account balance. These settings only apply to the credit voucher type.', 'relywp-store-credit-wallet' );
    ?></p>

	<?php 
    sscp_section_open( esc_html__( 'Redeeming Voucher Codes', 'relywp-store-credit-wallet' ), esc_html__( 'Let customers claim a voucher code straight from the redemption tool.', 'relywp-store-credit-wallet' ) );
    ?>
		<?php 
    sscp_field_toggle( 'allow_voucher_code_entry', __( 'Allow customers to enter a voucher code to claim it', 'relywp-store-credit-wallet' ) );
    ?>
		<?php 
    sscp_toggle_extra_open( 'allow_voucher_code_entry' );
    ?>
			<?php 
    sscp_field_text( 'voucher_entry_label', __( 'Voucher entry label:', 'relywp-store-credit-wallet' ), __( 'Prompt shown above the voucher code field.', 'relywp-store-credit-wallet' ) );
    ?>
		<?php 
    sscp_toggle_extra_close();
    ?>
	<?php 
    sscp_section_close();
    ?>

	<?php 
    sscp_section_open(
        esc_html__( 'Using Vouchers with Account Balance', 'relywp-store-credit-wallet' ),
        esc_html__( 'Options that apply when both the account balance and credit voucher types are enabled.', 'relywp-store-credit-wallet' ),
        '',
        'both'
    );
    ?>
		<?php 
    sscp_field_toggle( 'voucher_combine_account', __( 'Allow account balance and voucher credit to be combined on the same order', 'relywp-store-credit-wallet' ) );
    ?>
		<?php 
    sscp_field_toggle( 'voucher_allow_convert', __( 'Allow customers to convert a voucher into their account balance', 'relywp-store-credit-wallet' ) );
    ?>
		<p class="description"><?php 
    esc_html_e( 'When enabled, a “Convert to credit” button is shown on each redeemable voucher in My Account.', 'relywp-store-credit-wallet' );
    ?></p>
	<?php 
    sscp_section_close();
    ?>
	<?php 
}

/**
 * Render the repeater used to configure fixed voucher purchase amounts.
 *
 * Each row sets a voucher value (the credit the customer receives) and an
 * optional, lower sale price (what they pay), so a discount can be offered.
 */
function sscp_field_voucher_fixed_amounts() {
    $rows = sscp_get_voucher_fixed_amounts();
    $symbol = ( function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '' );
    // Per-amount sale pricing ships only in the separate PRO plugin, so this
    // version has no sale price column at all and the grid is one column
    // narrower. See sscp_render_voucher_fixed_amount_row().
    $sscp_amounts_class = 'sscp-fixed-amounts';
    ?>
	<div class="<?php 
    echo esc_attr( $sscp_amounts_class );
    ?>" id="sscp-fixed-amounts">
		<div class="sscp-fixed-amounts-head">
			<span class="sscp-fixed-amounts-col"><?php 
    esc_html_e( 'Voucher value', 'relywp-store-credit-wallet' );
    ?></span>
			<?php 
    ?>
			<span class="sscp-fixed-amounts-col sscp-fixed-amounts-col--action"></span>
		</div>

		<div class="sscp-fixed-amounts-rows">
			<?php 
    if ( $rows ) {
        foreach ( $rows as $i => $row ) {
            sscp_render_voucher_fixed_amount_row(
                $i,
                $row['value'],
                ( $row['price'] > 0 && $row['price'] < $row['value'] ? $row['price'] : '' ),
                $symbol
            );
        }
    }
    ?>
		</div>

		<p>
			<button type="button" class="button sscp-add-fixed-amount">
				<span><?php 
    esc_html_e( 'Add voucher amount', 'relywp-store-credit-wallet' );
    ?></span>
				<span class="dashicons dashicons-plus-alt" style="margin-top: 7px; font-size: 15px;"></span>
			</button>
		</p>
		<?php 
    ?>
			<p class="description"><?php 
    esc_html_e( 'Customers are charged the full voucher value.', 'relywp-store-credit-wallet' );
    ?></p>
		<?php 
    ?>
	</div>

	<script type="text/template" id="sscp-fixed-amount-template">
		<?php 
    sscp_render_voucher_fixed_amount_row(
        '__INDEX__',
        '',
        '',
        $symbol
    );
    ?>
	</script>
	<?php 
}

/**
 * Render a single fixed-amount repeater row.
 *
 * @param int|string $index  Row index (or the __INDEX__ template placeholder).
 * @param string     $value  Voucher value.
 * @param string     $price  Sale price (blank when not discounted).
 * @param string     $symbol Currency symbol.
 */
function sscp_render_voucher_fixed_amount_row(
    $index,
    $value,
    $price,
    $symbol
) {
    ?>
	<div class="sscp-fixed-amount-row">
		<span class="sscp-fixed-amount-field">
			<?php 
    if ( $symbol ) {
        ?><span class="sscp-fixed-amount-symbol"><?php 
        echo esc_html( $symbol );
        ?></span><?php 
    }
    ?>
			<input type="number" step="0.01" min="0" inputmode="decimal"
				name="voucher_fixed_amounts[<?php 
    echo esc_attr( $index );
    ?>][value]"
				value="<?php 
    echo esc_attr( ( '' === $value ? '' : $value ) );
    ?>" placeholder="50.00" />
		</span>
		<?php 
    ?>
		<button type="button" class="button-link sscp-remove-fixed-amount" aria-label="<?php 
    esc_attr_e( 'Remove this amount', 'relywp-store-credit-wallet' );
    ?>">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>
	<?php 
}

/**
 * Render the gift-card image builder section with a live preview.
 */
function sscp_settings_voucher_card_section() {
    ?>
	<?php 
    sscp_section_open( esc_html__( 'Voucher Gift Card Image', 'relywp-store-credit-wallet' ), esc_html__( 'Generate a downloadable gift-card image for every voucher, shown at the top of each voucher in the customer\'s My Account area. Customise it below and watch the live preview update.', 'relywp-store-credit-wallet' ), 'sscp-settings-section--master' );
    ?>
		<?php 
    sscp_field_toggle( 'voucher_card_enabled', __( 'Show a gift-card image on each voucher', 'relywp-store-credit-wallet' ) );
    ?>

		<?php 
    sscp_toggle_extra_open( 'voucher_card_enabled' );
    ?>
			<div class="sscp-card-builder">
				<div class="sscp-card-builder-controls">

					<div class="sscp-card-row">
						<?php 
    sscp_field_select( 'voucher_card_template', __( 'Template:', 'relywp-store-credit-wallet' ) );
    ?>
						<?php 
    sscp_field_text( 'voucher_card_title', __( 'Card title:', 'relywp-store-credit-wallet' ) );
    ?>
					</div>
					<div class="sscp-card-row">
						<?php 
    sscp_field_toggle( 'voucher_card_show_title', __( 'Show the card title', 'relywp-store-credit-wallet' ) );
    ?>
						<?php 
    sscp_field_toggle( 'voucher_card_show_store', __( 'Show your store name', 'relywp-store-credit-wallet' ) );
    ?>
					</div>

					<hr />

					<div class="sscp-card-row">
						<?php 
    sscp_field_image( 'voucher_card_logo', __( 'Logo image:', 'relywp-store-credit-wallet' ), '' );
    ?>
						<?php 
    sscp_field_select( 'voucher_card_logo_pos', __( 'Logo position:', 'relywp-store-credit-wallet' ) );
    ?>
					</div>

					<hr />

					<?php 
    sscp_field_select( 'voucher_card_bg_type', __( 'Background type:', 'relywp-store-credit-wallet' ) );
    ?>

					<div class="sscp-card-row">
						<div class="sscp-card-bg-field" data-bg-show="solid gradient pattern">
							<?php 
    sscp_field_color( 'voucher_card_bg_color', __( 'Background color:', 'relywp-store-credit-wallet' ) );
    ?>
						</div>
						<div class="sscp-card-bg-field" data-bg-show="gradient">
							<?php 
    sscp_field_color( 'voucher_card_bg_color2', __( 'Gradient end color:', 'relywp-store-credit-wallet' ) );
    ?>
						</div>
					</div>
					<div class="sscp-card-bg-field" data-bg-show="pattern">
						<?php 
    sscp_field_select( 'voucher_card_pattern', __( 'Pattern:', 'relywp-store-credit-wallet' ) );
    ?>
					</div>
					<div class="sscp-card-bg-field" data-bg-show="image">
						<?php 
    sscp_field_image( 'voucher_card_bg_image', __( 'Background image:', 'relywp-store-credit-wallet' ), __( 'Scaled to cover the whole card.', 'relywp-store-credit-wallet' ) );
    ?>
					</div>

					<hr />

					<div class="sscp-card-row">
						<?php 
    sscp_field_color( 'voucher_card_text_color', __( 'Text color:', 'relywp-store-credit-wallet' ) );
    ?>
						<?php 
    sscp_field_color( 'voucher_card_accent_color', __( 'Accent color:', 'relywp-store-credit-wallet' ) );
    ?>
					</div>

					<hr />

					<div class="sscp-card-row">
						<?php 
    sscp_field_select( 'voucher_card_amount_pos', __( 'Amount position:', 'relywp-store-credit-wallet' ) );
    ?>
						<?php 
    sscp_field_select( 'voucher_card_code_pos', __( 'Code position:', 'relywp-store-credit-wallet' ) );
    ?>
					</div>
					<div class="sscp-card-row">
						<?php 
    sscp_field_number( 'voucher_card_amount_size', __( 'Amount text size:', 'relywp-store-credit-wallet' ), array(
        'min'    => '4',
        'max'    => '30',
        'suffix' => '% of card',
    ) );
    ?>
						<?php 
    sscp_field_number( 'voucher_card_code_size', __( 'Code text size:', 'relywp-store-credit-wallet' ), array(
        'min'    => '3',
        'max'    => '16',
        'suffix' => '% of card',
    ) );
    ?>
					</div>
				</div>

				<div class="sscp-card-builder-preview">
					<div class="sscp-card-preview-sticky">
						<span class="sscp-card-preview-label"><?php 
    esc_html_e( 'Live preview', 'relywp-store-credit-wallet' );
    ?></span>
						<div id="sscp-voucher-card-preview" class="sscp-voucher-card-canvas"></div>
						<p class="description"><?php 
    esc_html_e( 'This is a sample. The real voucher code and amount appear on each customer\'s card.', 'relywp-store-credit-wallet' );
    ?></p>
					</div>
				</div>
			</div>
		<?php 
    sscp_toggle_extra_close();
    ?>
	<?php 
    sscp_section_close();
    ?>
	<?php 
}
