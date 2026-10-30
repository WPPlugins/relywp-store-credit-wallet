<?php
/**
 * Sell store credit / gift cards as catalog products.
 *
 * Adds a dedicated "Store credit / gift card" WooCommerce product type. When
 * an order containing one is paid the buyer - or a recipient they choose at
 * checkout - receives store credit, delivered either to an account balance or
 * as a credit voucher.
 *
 * The credit value can equal the price paid, be a fixed amount, be one of a
 * set of denominations, or be a customer-entered amount ("choose your own
 * value"). Recipients are always delivered a voucher (they may not have an
 * account), mirroring the gifting feature. Crediting is idempotent and
 * lock-guarded, exactly like the top-up and gifting flows, so duplicate /
 * near-simultaneous gateway callbacks cannot award the same purchase twice.
 *
 * Each product can optionally replace its featured image with a dynamic
 * gift-card image (the same renderer as the voucher gift-card image) that
 * updates as the customer changes the amount.
 *
 * Products flagged before the product type existed (the old "Store Credit"
 * product-data tab) keep working: simple ones are migrated to the new type
 * once, and variable ones keep their flag and get a legacy tab in the editor.
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* -------------------------------------------------------------------------
 * Product type registration
 * ---------------------------------------------------------------------- */

/**
 * The store credit product type slug.
 *
 * @return string
 */
function sscp_giftcard_product_type() {
	return 'sscp_giftcard';
}

/**
 * Load the product class once WooCommerce's own product classes are available.
 */
function sscp_giftcard_load_product_class() {
	if ( class_exists( 'WC_Product_Simple' ) && ! class_exists( 'WC_Product_SSCP_Giftcard' ) ) {
		require_once SSCP_PLUGIN_PATH . 'includes/class-wc-product-sscp-giftcard.php';
	}
}
if ( did_action( 'woocommerce_loaded' ) ) {
	sscp_giftcard_load_product_class();
} else {
	add_action( 'woocommerce_loaded', 'sscp_giftcard_load_product_class' );
}

/**
 * Add the type to the product editor's "Product type" dropdown.
 *
 * @param array $types Product types.
 * @return array
 */
function sscp_giftcard_product_type_selector( $types ) {
	// On the product editor, offer the type only where its editor script loads
	// (see sscp_giftcard_admin_assets()). Without it, choosing the type hides the
	// price fields and saves a store credit product with no price. Elsewhere
	// (product filters, the REST API, imports) the type is always known.
	$screen = is_admin() && function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( $screen && 'product' === $screen->post_type && 'post' === $screen->base && ! sscp_giftcard_editor_enabled() ) {
		return $types;
	}

	$types[ sscp_giftcard_product_type() ] = __( 'Store credit / gift card', 'relywp-store-credit-wallet' );
	return $types;
}
add_filter( 'product_type_selector', 'sscp_giftcard_product_type_selector' );

/**
 * Map the type to its product class so wc_get_product() builds the right object.
 *
 * @param string $classname    Resolved class name.
 * @param string $product_type Product type.
 * @return string
 */
function sscp_giftcard_product_class( $classname, $product_type ) {
	if ( sscp_giftcard_product_type() === $product_type ) {
		sscp_giftcard_load_product_class();
		if ( class_exists( 'WC_Product_SSCP_Giftcard' ) ) {
			return 'WC_Product_SSCP_Giftcard';
		}
	}
	return $classname;
}
add_filter( 'woocommerce_product_class', 'sscp_giftcard_product_class', 10, 2 );

// The single product page renders the add-to-cart form through a per-type hook;
// the type behaves like a simple product so reuse that template.
add_action( 'woocommerce_' . sscp_giftcard_product_type() . '_add_to_cart', 'woocommerce_simple_add_to_cart' );

/**
 * One-off migration: products flagged as store credit from the old "Store
 * Credit" tab become the dedicated product type.
 *
 * Only simple products can be converted (the type is single-line). Variable
 * products keep their flag and are still honoured - see
 * sscp_get_giftcard_product_config() - with a legacy tab in the editor.
 */
function sscp_giftcard_migrate_legacy_products() {
	if ( get_option( 'sscp_giftcard_type_migrated' ) ) {
		return;
	}
	if ( ! class_exists( 'WC_Product_Factory' ) || ! function_exists( 'wc_delete_product_transients' ) ) {
		return;
	}

	$ids = get_posts( array(
		'post_type'      => 'product',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_key'       => '_sscp_is_giftcard', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'meta_value'     => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		'no_found_rows'  => true,
	) );

	$converted = false;

	foreach ( (array) $ids as $product_id ) {
		if ( 'simple' !== WC_Product_Factory::get_product_type( $product_id ) ) {
			continue;
		}

		wp_set_object_terms( $product_id, sscp_giftcard_product_type(), 'product_type' );
		update_post_meta( $product_id, '_virtual', 'yes' );

		// WooCommerce caches each product's type (see
		// WC_Product_Data_Store_CPT::get_product_type()), so the term change is
		// invisible to wc_get_product() until that entry is dropped.
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			wp_cache_delete( WC_Cache_Helper::get_cache_prefix( 'product_' . $product_id ) . '_type_' . $product_id, 'products' );
		}
		wc_delete_product_transients( $product_id );
		clean_post_cache( $product_id );
		$converted = true;
	}

	if ( $converted && class_exists( 'WC_Cache_Helper' ) && method_exists( 'WC_Cache_Helper', 'invalidate_cache_group' ) ) {
		WC_Cache_Helper::invalidate_cache_group( 'products' );
	}

	update_option( 'sscp_giftcard_type_migrated', 1 );
}
add_action( 'admin_init', 'sscp_giftcard_migrate_legacy_products' );

/* -------------------------------------------------------------------------
 * Availability + configuration helpers
 * ---------------------------------------------------------------------- */

/**
 * Whether selling store credit as catalog products is enabled and usable.
 *
 * @return bool
 */
function sscp_giftcard_products_enabled() {
	if ( ! sscp_option_enabled( 'enable_giftcard_products' ) ) {
		return false;
	}

	// At least one credit type must be enabled to deliver the purchase.
	return sscp_account_credit_enabled() || sscp_voucher_credit_enabled();
}

/**
 * Whether customers may send a store credit product to a recipient as a gift.
 *
 * Gifts are always delivered as vouchers, so voucher credit must be enabled.
 *
 * @return bool
 */
function sscp_giftcard_recipient_allowed() {
	return sscp_giftcard_products_enabled()
		&& sscp_option_enabled( 'giftcard_allow_recipient' )
		&& sscp_voucher_credit_enabled();
}

/**
 * The voucher expiry (in days) for vouchers issued from store credit products.
 *
 * 0 falls back to the global credit expiry setting (handled downstream by
 * sscp_calc_expiry_date()).
 *
 * @return int
 */
function sscp_giftcard_expiry_days() {
	return absint( sscp_get_option( 'giftcard_default_expiry_days' ) );
}

/**
 * The credit amount modes a store credit product can use.
 *
 * @return string[]
 */
function sscp_giftcard_amount_modes() {
	return array( 'price', 'fixed', 'custom', 'preset' );
}

/**
 * Whether an amount mode lets the customer decide the amount (and so the price).
 *
 * @param string $mode Amount mode.
 * @return bool
 */
function sscp_giftcard_mode_is_dynamic( $mode ) {
	return in_array( $mode, array( 'custom', 'preset' ), true );
}

/**
 * Parse a merchant-entered list of denominations ("25, 50, 100").
 *
 * @param string $raw Raw list.
 * @return float[] Unique, ascending, positive amounts (base currency).
 */
function sscp_giftcard_parse_presets( $raw ) {
	$amounts = array();

	foreach ( preg_split( '/[\s,;|]+/', (string) $raw ) as $part ) {
		$part = trim( $part );
		if ( '' === $part ) {
			continue;
		}
		$amount = round( (float) wc_format_decimal( $part ), 2 );
		if ( $amount > 0 ) {
			$amounts[] = $amount;
		}
	}

	$amounts = array_values( array_unique( $amounts ) );
	sort( $amounts );

	return $amounts;
}

/**
 * The default dynamic-image design for a new store credit product: a copy of
 * the "Voucher Gift Card Image" settings, so the product cards match the
 * vouchers customers receive.
 *
 * Keys match the shared renderer (window.sscpBuildVoucherCardSVG). The
 * voucher-code options are omitted: a product card has no code to show.
 *
 * @return array
 */
function sscp_giftcard_image_defaults() {
	$v = sscp_get_voucher_card_settings();

	return array(
		'template'    => $v['template'],
		'title'       => $v['title'],
		'showTitle'   => (int) $v['showTitle'],
		'showStore'   => (int) $v['showStore'],
		'bgType'      => $v['bgType'],
		'bgColor'     => $v['bgColor'],
		'bgColor2'    => $v['bgColor2'],
		'pattern'     => $v['pattern'],
		'bgImage'     => $v['bgImage'],
		'logo'        => $v['logo'],
		'logoPos'     => $v['logoPos'],
		'textColor'   => $v['textColor'],
		'accentColor' => $v['accentColor'],
		'amountPos'   => $v['amountPos'],
		'amountSize'  => (int) $v['amountSize'],
	);
}

/**
 * Sanitise a dynamic-image design, filling anything missing from the defaults.
 *
 * @param mixed $raw Saved meta or posted values.
 * @return array
 */
function sscp_giftcard_normalize_image_settings( $raw ) {
	$defaults = sscp_giftcard_image_defaults();
	$raw      = is_array( $raw ) ? $raw : array();
	$out      = array();

	foreach ( $defaults as $key => $default ) {
		$out[ $key ] = array_key_exists( $key, $raw ) ? $raw[ $key ] : $default;
	}

	// Selects: only the renderer's known values.
	$selects = array(
		'template'  => 'voucher_card_template',
		'bgType'    => 'voucher_card_bg_type',
		'pattern'   => 'voucher_card_pattern',
		'logoPos'   => 'voucher_card_logo_pos',
		'amountPos' => 'voucher_card_amount_pos',
	);
	foreach ( $selects as $key => $option_key ) {
		$out[ $key ] = sanitize_key( (string) $out[ $key ] );
		if ( ! array_key_exists( $out[ $key ], sscp_get_select_options( $option_key ) ) ) {
			$out[ $key ] = $defaults[ $key ];
		}
	}

	foreach ( array( 'bgColor', 'bgColor2', 'textColor', 'accentColor' ) as $key ) {
		$color       = sanitize_hex_color( (string) $out[ $key ] );
		$out[ $key ] = $color ? $color : $defaults[ $key ];
	}

	foreach ( array( 'bgImage', 'logo' ) as $key ) {
		$out[ $key ] = esc_url_raw( (string) $out[ $key ] );
	}

	$out['title']     = sanitize_text_field( (string) $out['title'] );
	$out['showTitle'] = empty( $out['showTitle'] ) ? 0 : 1;
	$out['showStore'] = empty( $out['showStore'] ) ? 0 : 1;

	$size              = absint( $out['amountSize'] );
	$out['amountSize'] = ( $size >= 4 && $size <= 30 ) ? $size : (int) $defaults['amountSize'];

	return $out;
}

/**
 * Resolve the store credit product configuration for a product.
 *
 * Variations inherit the configuration from their parent product; the credit
 * value for "price" mode still uses the variation's own price.
 *
 * @param WC_Product|null $product Product object.
 * @return array { enabled, legacy, mode, amount, min, max, presets, delivery, image }.
 */
function sscp_get_giftcard_product_config( $product ) {
	$config = array(
		'enabled'  => false,
		'legacy'   => false,
		'mode'     => 'price',
		'amount'   => 0.0,
		'min'      => 0.0,
		'max'      => 0.0,
		'presets'  => array(),
		'delivery' => 'default',
		// Dynamic gift-card image design, or null when the product keeps its
		// own featured image.
		'image'    => null,
	);

	if ( ! $product instanceof WC_Product ) {
		return $config;
	}

	// Read the configuration from the parent product for variations.
	$source = $product;
	if ( $product->is_type( 'variation' ) ) {
		$parent = wc_get_product( $product->get_parent_id() );
		if ( $parent ) {
			$source = $parent;
		}
	}

	$is_type = $source->is_type( sscp_giftcard_product_type() );
	// Products flagged from the old Store Credit tab (variable products, or simple
	// ones not yet migrated) keep working.
	$legacy = ! $is_type && 'yes' === $source->get_meta( '_sscp_is_giftcard' );

	if ( ! $is_type && ! $legacy ) {
		return $config;
	}

	$mode = $source->get_meta( '_sscp_giftcard_amount_mode' );
	$mode = in_array( $mode, sscp_giftcard_amount_modes(), true ) ? $mode : 'price';

	// Customer-chosen amounts need a single-line product.
	if ( sscp_giftcard_mode_is_dynamic( $mode ) && ! ( $product->is_type( 'simple' ) || $product->is_type( sscp_giftcard_product_type() ) ) ) {
		$mode = 'price';
	}

	$presets = sscp_giftcard_parse_presets( $source->get_meta( '_sscp_giftcard_presets' ) );
	if ( 'preset' === $mode && empty( $presets ) ) {
		$mode = 'price';
	}

	$delivery = $source->get_meta( '_sscp_giftcard_delivery' );
	$delivery = in_array( $delivery, array( 'default', 'account', 'voucher' ), true ) ? $delivery : 'default';

	$config['enabled']  = true;
	$config['legacy']   = $legacy;
	$config['mode']     = $mode;
	$config['amount']   = round( (float) $source->get_meta( '_sscp_giftcard_amount' ), 2 );
	$config['min']      = round( (float) $source->get_meta( '_sscp_giftcard_min' ), 2 );
	$config['max']      = round( (float) $source->get_meta( '_sscp_giftcard_max' ), 2 );
	$config['presets']  = $presets;
	$config['delivery'] = $delivery;

	if ( $is_type && 'yes' === $source->get_meta( '_sscp_giftcard_image_enabled' ) ) {
		$config['image'] = sscp_giftcard_normalize_image_settings( $source->get_meta( '_sscp_giftcard_image' ) );
	}

	/**
	 * Filter the resolved store credit product configuration.
	 *
	 * @param array      $config  Configuration.
	 * @param WC_Product $product Product.
	 */
	return apply_filters( 'sscp_giftcard_product_config', $config, $product );
}

/**
 * Convenience: whether a product is configured as a store credit product.
 *
 * @param WC_Product|null $product Product.
 * @return bool
 */
function sscp_product_is_giftcard( $product ) {
	$config = sscp_get_giftcard_product_config( $product );
	return ! empty( $config['enabled'] );
}

/**
 * Resolve the per-unit credit value a store credit product grants.
 *
 * @param WC_Product $product       Product (or variation) being purchased.
 * @param array      $config        Product configuration.
 * @param float      $custom_amount Customer-entered/chosen amount (custom + preset modes).
 * @return float
 */
function sscp_giftcard_line_amount( $product, $config, $custom_amount = 0 ) {
	if ( sscp_giftcard_mode_is_dynamic( $config['mode'] ) ) {
		return round( (float) $custom_amount, 2 );
	}

	if ( 'fixed' === $config['mode'] && $config['amount'] > 0 ) {
		return round( (float) $config['amount'], 2 );
	}

	// Price mode (default): the credit equals the product price paid.
	return round( (float) $product->get_price(), 2 );
}

/**
 * Resolve a delivery preference to a usable delivery method.
 *
 * Falls back gracefully to whichever credit type is enabled.
 *
 * @param string $pref account|voucher.
 * @return string account|voucher
 */
function sscp_giftcard_resolve_delivery( $pref ) {
	$pref = ( 'voucher' === $pref ) ? 'voucher' : 'account';

	if ( 'voucher' === $pref && sscp_voucher_credit_enabled() ) {
		return 'voucher';
	}
	if ( 'account' === $pref && sscp_account_credit_enabled() ) {
		return 'account';
	}
	if ( sscp_account_credit_enabled() ) {
		return 'account';
	}
	if ( sscp_voucher_credit_enabled() ) {
		return 'voucher';
	}

	return 'account';
}

/**
 * The denominations of a preset-mode product in the customer's active currency.
 *
 * @param array $config Product configuration.
 * @return array[] { value (input value), amount (float), label }.
 */
function sscp_giftcard_preset_choices( $config ) {
	$choices = array();

	foreach ( $config['presets'] as $preset ) {
		$display   = round( sscp_mc_convert( $preset ), 2 );
		$choices[] = array(
			'value'  => sscp_format_amount_input( $display ),
			'amount' => $display,
			'label'  => sscp_format_credit_plain( $preset ),
		);
	}

	return $choices;
}

/* -------------------------------------------------------------------------
 * Front-end: product page fields
 * ---------------------------------------------------------------------- */

/**
 * Render the store credit fields inside the add-to-cart form.
 */
function sscp_giftcard_product_form_fields() {
	global $product;

	if ( ! sscp_giftcard_products_enabled() || ! $product instanceof WC_Product ) {
		return;
	}

	$config = sscp_get_giftcard_product_config( $product );
	if ( ! $config['enabled'] ) {
		return;
	}

	$symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '';

	echo '<div class="sscp-giftcard-product-fields">';

	// Custom "choose your own amount" input.
	if ( 'custom' === $config['mode'] ) {
		$min = $config['min'];
		$max = $config['max'];

		// The amount is entered in the customer's active currency while the limits
		// are stored in the base currency; convert so the field bounds match.
		$min_display = ( $min > 0 ) ? round( sscp_mc_convert( $min ), 2 ) : $min;
		$max_display = ( $max > 0 ) ? round( sscp_mc_convert( $max ), 2 ) : $max;
		$default     = $min_display > 0 ? sscp_format_amount_input( $min_display ) : '';
		?>
		<div class="sscp-giftcard-field sscp-giftcard-amount">
			<label for="sscp-giftcard-amount"><?php esc_html_e( 'Amount', 'relywp-store-credit-wallet' ); ?></label>
			<div class="sscp-giftcard-amount-wrap">
				<?php if ( $symbol ) : ?><span class="sscp-giftcard-symbol"><?php echo esc_html( $symbol ); ?></span><?php endif; ?>
				<input type="number" id="sscp-giftcard-amount" name="sscp_giftcard_amount"
					value="<?php echo esc_attr( $default ); ?>"
					step="0.01" min="<?php echo esc_attr( $min_display > 0 ? $min_display : '0.01' ); ?>"
					<?php echo $max_display > 0 ? 'max="' . esc_attr( $max_display ) . '"' : ''; ?> required />
			</div>
			<?php if ( $min > 0 || $max > 0 ) : ?>
				<small class="sscp-giftcard-hint">
					<?php
					if ( $min > 0 && $max > 0 ) {
						/* translators: 1: minimum amount, 2: maximum amount */
						echo esc_html( sprintf( __( 'Between %1$s and %2$s.', 'relywp-store-credit-wallet' ), sscp_format_credit_plain( $min ), sscp_format_credit_plain( $max ) ) );
					} elseif ( $min > 0 ) {
						/* translators: %s: minimum amount */
						echo esc_html( sprintf( __( 'Minimum %s.', 'relywp-store-credit-wallet' ), sscp_format_credit_plain( $min ) ) );
					} else {
						/* translators: %s: maximum amount */
						echo esc_html( sprintf( __( 'Maximum %s.', 'relywp-store-credit-wallet' ), sscp_format_credit_plain( $max ) ) );
					}
					?>
				</small>
			<?php endif; ?>
		</div>
		<?php
	}

	// Fixed denominations: the customer picks one.
	if ( 'preset' === $config['mode'] ) {
		$choices = sscp_giftcard_preset_choices( $config );
		?>
		<div class="sscp-giftcard-field sscp-giftcard-presets">
			<span class="sscp-giftcard-presets-label" id="sscp-giftcard-presets-label"><?php esc_html_e( 'Amount', 'relywp-store-credit-wallet' ); ?></span>
			<div class="sscp-giftcard-preset-list" role="radiogroup" aria-labelledby="sscp-giftcard-presets-label">
				<?php foreach ( $choices as $index => $choice ) : ?>
					<label class="sscp-giftcard-preset">
						<input type="radio" name="sscp_giftcard_amount" value="<?php echo esc_attr( $choice['value'] ); ?>" <?php checked( 0, $index ); ?> required />
						<span><?php echo esc_html( $choice['label'] ); ?></span>
					</label>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	// Optional "send as a gift" recipient fields.
	if ( sscp_giftcard_recipient_allowed() ) {
		$toggle_label = sscp_get_option( 'giftcard_gift_toggle_label' );
		$toggle_label = $toggle_label ? $toggle_label : __( 'Send as a gift to someone else', 'relywp-store-credit-wallet' );
		$heading      = sscp_get_option( 'giftcard_recipient_heading' );
		$heading      = $heading ? $heading : __( 'Gift details', 'relywp-store-credit-wallet' );
		$allow_msg    = sscp_option_enabled( 'giftcard_allow_message' );
		?>
		<div class="sscp-giftcard-field sscp-giftcard-gift-toggle">
			<label>
				<input type="checkbox" id="sscp-giftcard-is-gift" name="sscp_giftcard_is_gift" value="1" />
				<?php echo esc_html( $toggle_label ); ?>
			</label>
		</div>
		<div class="sscp-giftcard-recipient sscp-giftcard-hidden" id="sscp-giftcard-recipient">
			<p class="sscp-giftcard-recipient-heading"><?php echo esc_html( $heading ); ?></p>
			<div class="sscp-giftcard-field">
				<label for="sscp-giftcard-recipient-email"><?php esc_html_e( "Recipient's email", 'relywp-store-credit-wallet' ); ?></label>
				<input type="email" id="sscp-giftcard-recipient-email" name="sscp_giftcard_recipient" placeholder="<?php esc_attr_e( 'name@example.com', 'relywp-store-credit-wallet' ); ?>" />
			</div>
			<div class="sscp-giftcard-field">
				<label for="sscp-giftcard-sender"><?php esc_html_e( 'Your name (optional)', 'relywp-store-credit-wallet' ); ?></label>
				<input type="text" id="sscp-giftcard-sender" name="sscp_giftcard_sender" maxlength="80" />
			</div>
			<?php if ( $allow_msg ) : ?>
				<div class="sscp-giftcard-field">
					<label for="sscp-giftcard-message"><?php esc_html_e( 'Personal message (optional)', 'relywp-store-credit-wallet' ); ?></label>
					<textarea id="sscp-giftcard-message" name="sscp_giftcard_message" rows="2" maxlength="300"></textarea>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	echo '</div>';
}
add_action( 'woocommerce_before_add_to_cart_button', 'sscp_giftcard_product_form_fields' );

/**
 * Currency formatting details for the front-end/admin scripts, which format
 * the live amount shown on dynamic gift-card images.
 *
 * @return array
 */
function sscp_giftcard_currency_js_config() {
	return array(
		'symbol'      => function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '',
		'position'    => get_option( 'woocommerce_currency_pos', 'left' ),
		'decimals'    => function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2,
		'decimalSep'  => function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : '.',
		'thousandSep' => function_exists( 'wc_get_price_thousand_separator' ) ? wc_get_price_thousand_separator() : ',',
	);
}

/**
 * Enqueue the shared card renderer + product script, once, with its data.
 *
 * Called from the product page enqueue hook and lazily from the image filters
 * (shop loops, cart) so the dynamic images render wherever they appear.
 */
function sscp_giftcard_enqueue_card_assets() {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;

	wp_enqueue_script( 'sscp-voucher-card', SSCP_PLUGIN_URL . 'assets/js/voucher-card.js', array(), SSCP_VERSION, true );
	wp_enqueue_script( 'sscp-giftcard-product', SSCP_PLUGIN_URL . 'assets/js/giftcard-product.js', array( 'sscp-voucher-card' ), SSCP_VERSION, true );

	$data = array(
		'currency' => sscp_giftcard_currency_js_config(),
		'product'  => null,
	);

	// On a store credit product page the image follows the amount the customer picks.
	if ( function_exists( 'is_product' ) && is_product() ) {
		$product = wc_get_product( get_queried_object_id() );
		$config  = sscp_get_giftcard_product_config( $product );
		if ( $config['enabled'] ) {
			$data['product'] = array(
				'id'         => $product->get_id(),
				'mode'       => $config['mode'],
				'amountText' => sscp_giftcard_static_amount_text( $product, $config ),
				'card'       => $config['image'] ? sscp_giftcard_card_render_settings( $config, $product->get_id() ) : null,
			);
		}
	}

	wp_localize_script( 'sscp-giftcard-product', 'sscpGiftcardProduct', $data );
}

/**
 * Load assets for the store credit fields on a single product page.
 *
 * The shared frontend stylesheet is only enqueued on cart/checkout/account, so
 * ensure it is present on gift-card products too.
 */
function sscp_giftcard_frontend_assets() {
	if ( ! function_exists( 'is_product' ) || ! is_product() || ! sscp_giftcard_products_enabled() ) {
		return;
	}

	global $post;
	$product = ( $post instanceof WP_Post ) ? wc_get_product( $post->ID ) : null;
	if ( ! sscp_product_is_giftcard( $product ) ) {
		return;
	}

	if ( ! wp_style_is( 'sscp-store-credit', 'enqueued' ) ) {
		wp_enqueue_style( 'sscp-store-credit', SSCP_PLUGIN_URL . 'assets/css/store-credit.css', array(), SSCP_VERSION );
	}

	sscp_giftcard_enqueue_card_assets();
}
add_action( 'wp_enqueue_scripts', 'sscp_giftcard_frontend_assets', 20 );

/**
 * Send customer-chosen-amount store credit products to their product page from
 * listings, since the amount must be chosen there (like variable products).
 *
 * @param string     $html    Add-to-cart link HTML.
 * @param WC_Product $product Product.
 * @return string
 */
function sscp_giftcard_loop_add_to_cart_link( $html, $product ) {
	if ( ! sscp_giftcard_products_enabled() || ! $product instanceof WC_Product ) {
		return $html;
	}

	$config = sscp_get_giftcard_product_config( $product );
	if ( $config['enabled'] && sscp_giftcard_mode_is_dynamic( $config['mode'] ) ) {
		return sprintf(
			'<a href="%s" class="button %s">%s</a>',
			esc_url( $product->get_permalink() ),
			esc_attr( 'product_type_' . $product->get_type() ),
			esc_html__( 'Choose amount', 'relywp-store-credit-wallet' )
		);
	}

	return $html;
}
add_filter( 'woocommerce_loop_add_to_cart_link', 'sscp_giftcard_loop_add_to_cart_link', 10, 2 );

/**
 * Customer-chosen-amount store credit products have a dynamic price, so make
 * them purchasable even when no base price is set.
 *
 * @param bool       $purchasable Whether the product is purchasable.
 * @param WC_Product $product     Product.
 * @return bool
 */
function sscp_giftcard_is_purchasable( $purchasable, $product ) {
	if ( $purchasable || ! sscp_giftcard_products_enabled() || ! $product instanceof WC_Product ) {
		return $purchasable;
	}

	$config = sscp_get_giftcard_product_config( $product );
	if ( $config['enabled'] && sscp_giftcard_mode_is_dynamic( $config['mode'] ) ) {
		return true;
	}

	return $purchasable;
}
add_filter( 'woocommerce_is_purchasable', 'sscp_giftcard_is_purchasable', 10, 2 );

/**
 * Show a friendly price label for customer-chosen-amount store credit products.
 *
 * @param string     $html    Price HTML.
 * @param WC_Product $product Product.
 * @return string
 */
function sscp_giftcard_price_html( $html, $product ) {
	if ( ! sscp_giftcard_products_enabled() || ! $product instanceof WC_Product ) {
		return $html;
	}

	$config = sscp_get_giftcard_product_config( $product );
	if ( ! $config['enabled'] ) {
		return $html;
	}

	if ( 'custom' === $config['mode'] ) {
		if ( $config['min'] > 0 ) {
			/* translators: %s: minimum amount */
			return sprintf( esc_html__( 'From %s', 'relywp-store-credit-wallet' ), wp_kses_post( sscp_format_credit( $config['min'] ) ) );
		}
		return esc_html__( 'Choose an amount', 'relywp-store-credit-wallet' );
	}

	if ( 'preset' === $config['mode'] ) {
		$presets = $config['presets'];
		if ( count( $presets ) > 1 ) {
			/* translators: 1: lowest denomination, 2: highest denomination */
			return sprintf( esc_html__( '%1$s &ndash; %2$s', 'relywp-store-credit-wallet' ), wp_kses_post( sscp_format_credit( min( $presets ) ) ), wp_kses_post( sscp_format_credit( max( $presets ) ) ) );
		}
		return wp_kses_post( sscp_format_credit( reset( $presets ) ) );
	}

	return $html;
}
add_filter( 'woocommerce_get_price_html', 'sscp_giftcard_price_html', 10, 2 );

/* -------------------------------------------------------------------------
 * Dynamic gift-card product image
 * ---------------------------------------------------------------------- */

/**
 * The renderer options for a product's dynamic gift-card image.
 *
 * @param array $config     Product configuration (with a non-null image design).
 * @param int   $product_id Product ID, used to keep SVG ids unique per card.
 * @return array
 */
function sscp_giftcard_card_render_settings( $config, $product_id ) {
	$settings              = is_array( $config['image'] ) ? $config['image'] : sscp_giftcard_image_defaults();
	$settings['storeName'] = get_bloginfo( 'name' );
	$settings['showCode']  = 0;
	$settings['uid']       = 'p' . absint( $product_id );

	return $settings;
}

/**
 * The amount printed on a product's card when the customer has not picked one:
 * the fixed credit, the price, the minimum, or the lowest denomination.
 *
 * @param WC_Product $product Product.
 * @param array      $config  Product configuration.
 * @return string Formatted amount, or '' when there is nothing sensible to show.
 */
function sscp_giftcard_static_amount_text( $product, $config ) {
	switch ( $config['mode'] ) {
		case 'fixed':
			$text = $config['amount'] > 0 ? sscp_format_credit_plain( $config['amount'] ) : '';
			break;

		case 'custom':
			$text = $config['min'] > 0 ? sscp_format_credit_plain( $config['min'] ) : '';
			break;

		case 'preset':
			$text = ! empty( $config['presets'] ) ? sscp_format_credit_plain( min( $config['presets'] ) ) : '';
			break;

		case 'price':
		default:
			$text = ( '' === $product->get_price() ) ? '' : wp_strip_all_tags( wc_price( wc_get_price_to_display( $product ) ) );
			break;
	}

	return sscp_giftcard_plain_amount( $text );
}

/**
 * Turn a stripped price string into plain text for the card renderer.
 *
 * wc_price() encodes the currency symbol as an entity (e.g. &#36;), which is
 * fine in HTML but would be drawn literally inside the SVG.
 *
 * @param string $text Formatted amount, possibly with entities.
 * @return string
 */
function sscp_giftcard_plain_amount( $text ) {
	return trim( html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ) );
}

/**
 * Build the dynamic gift-card image markup.
 *
 * The card itself is drawn client-side by the shared renderer (so it matches
 * the voucher cards exactly and can follow the amount the customer types); the
 * markup carries the design and starts as a flat card of the background colour
 * at the right aspect ratio, so nothing jumps when the full card is drawn.
 *
 * @param WC_Product $product     Product.
 * @param array      $config      Product configuration (with an image design).
 * @param string     $amount_text Formatted amount to print.
 * @param string     $class       Extra CSS classes.
 * @return string
 */
function sscp_giftcard_dynamic_image_html( $product, $config, $amount_text, $class = '' ) {
	sscp_giftcard_enqueue_card_assets();

	$settings = sscp_giftcard_card_render_settings( $config, $product->get_id() );
	$label    = $settings['title'] ? $settings['title'] : $product->get_name();
	if ( '' !== $amount_text ) {
		$label .= ' - ' . $amount_text;
	}

	$placeholder = sprintf(
		'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 480 300" width="480" height="300" role="img" aria-label="%1$s" style="display:block;width:100%%;height:auto;"><rect width="480" height="300" rx="18" fill="%2$s"/></svg>',
		esc_attr( $label ),
		esc_attr( $settings['bgColor'] )
	);

	return sprintf(
		'<span class="sscp-giftcard-dynamic-image %1$s" data-sscp-product="%2$d" data-sscp-card="%3$s" data-sscp-amount="%4$s" style="display:block;width:100%%;line-height:0;">%5$s</span>',
		esc_attr( trim( $class ) ),
		absint( $product->get_id() ),
		esc_attr( wp_json_encode( $settings ) ),
		esc_attr( $amount_text ),
		$placeholder
	);
}

/**
 * Whether dynamic images should replace product images in the current request.
 *
 * Admin screens (product list thumbnails, order screens) keep the real image:
 * the renderer script is not loaded there.
 *
 * @return bool
 */
function sscp_giftcard_dynamic_images_active() {
	if ( is_admin() && ! wp_doing_ajax() ) {
		return false;
	}
	return sscp_giftcard_products_enabled();
}

/**
 * Swap a product's image for its dynamic card (shop loops, related products,
 * product blocks - anything using WC_Product::get_image()).
 *
 * @param string     $image   Image HTML.
 * @param WC_Product $product Product.
 * @return string
 */
function sscp_giftcard_product_get_image( $image, $product ) {
	if ( ! sscp_giftcard_dynamic_images_active() || ! $product instanceof WC_Product ) {
		return $image;
	}

	$config = sscp_get_giftcard_product_config( $product );
	if ( empty( $config['image'] ) ) {
		return $image;
	}

	return sscp_giftcard_dynamic_image_html( $product, $config, sscp_giftcard_static_amount_text( $product, $config ) );
}
add_filter( 'woocommerce_product_get_image', 'sscp_giftcard_product_get_image', 10, 2 );

/**
 * Themes and blocks that print a product's featured image through
 * the_post_thumbnail() get the dynamic card too.
 *
 * @param string $html    Thumbnail HTML.
 * @param int    $post_id Post ID.
 * @return string
 */
function sscp_giftcard_post_thumbnail_html( $html, $post_id ) {
	if ( ! sscp_giftcard_dynamic_images_active() || 'product' !== get_post_type( $post_id ) ) {
		return $html;
	}

	$product = wc_get_product( $post_id );
	$config  = sscp_get_giftcard_product_config( $product );
	if ( empty( $config['image'] ) ) {
		return $html;
	}

	return sscp_giftcard_dynamic_image_html( $product, $config, sscp_giftcard_static_amount_text( $product, $config ) );
}
add_filter( 'post_thumbnail_html', 'sscp_giftcard_post_thumbnail_html', 10, 2 );

/**
 * Replace the main image in the single product gallery with the dynamic card.
 *
 * Only the main image is swapped - extra gallery images stay as thumbnails.
 *
 * @param string $html          Gallery image HTML.
 * @param int    $attachment_id Attachment ID (the featured image ID for the main slot, empty without one).
 * @return string
 */
function sscp_giftcard_single_product_image_html( $html, $attachment_id ) {
	global $product;
	static $done = array();

	if ( ! sscp_giftcard_dynamic_images_active() || ! $product instanceof WC_Product ) {
		return $html;
	}

	// The main slot is rendered first with the featured image ID; gallery
	// thumbnails follow with their own IDs (a thumbnail that repeats the featured
	// image is left alone).
	if ( (int) $attachment_id !== (int) $product->get_image_id() || isset( $done[ $product->get_id() ] ) ) {
		return $html;
	}

	$config = sscp_get_giftcard_product_config( $product );
	if ( empty( $config['image'] ) ) {
		return $html;
	}

	$done[ $product->get_id() ] = true;

	return '<div class="woocommerce-product-gallery__image sscp-giftcard-gallery-image">'
		. sscp_giftcard_dynamic_image_html( $product, $config, sscp_giftcard_static_amount_text( $product, $config ), 'wp-post-image' )
		. '</div>';
}
add_filter( 'woocommerce_single_product_image_thumbnail_html', 'sscp_giftcard_single_product_image_html', 10, 2 );

/**
 * The gallery zoom, lightbox and slider all expect a real attachment image, so
 * switch them off on products showing a dynamic card.
 *
 * @param bool $enabled Whether the feature is enabled.
 * @return bool
 */
function sscp_giftcard_disable_gallery_features( $enabled ) {
	if ( ! $enabled || ! function_exists( 'is_product' ) || ! is_product() || ! sscp_giftcard_dynamic_images_active() ) {
		return $enabled;
	}

	$config = sscp_get_giftcard_product_config( wc_get_product( get_queried_object_id() ) );

	return empty( $config['image'] ) ? $enabled : false;
}
add_filter( 'woocommerce_single_product_zoom_enabled', 'sscp_giftcard_disable_gallery_features' );
add_filter( 'woocommerce_single_product_photoswipe_enabled', 'sscp_giftcard_disable_gallery_features' );
add_filter( 'woocommerce_single_product_flexslider_enabled', 'sscp_giftcard_disable_gallery_features' );

/**
 * Cart / mini-cart thumbnails show the card with the amount actually chosen.
 *
 * @param string $thumbnail Thumbnail HTML.
 * @param array  $cart_item Cart item.
 * @return string
 */
function sscp_giftcard_cart_item_thumbnail( $thumbnail, $cart_item ) {
	if ( empty( $cart_item['sscp_giftcard'] ) || empty( $cart_item['data'] ) || ! sscp_giftcard_dynamic_images_active() ) {
		return $thumbnail;
	}

	$product = $cart_item['data'];
	$config  = sscp_get_giftcard_product_config( $product );
	if ( empty( $config['image'] ) ) {
		return $thumbnail;
	}

	if ( isset( $cart_item['sscp_giftcard_custom'] ) && (float) $cart_item['sscp_giftcard_custom'] > 0 ) {
		// Chosen amounts are already in the active currency.
		$amount_text = sscp_giftcard_plain_amount( wp_strip_all_tags( sscp_format_credit( (float) $cart_item['sscp_giftcard_custom'], array(), false ) ) );
	} else {
		$amount_text = sscp_giftcard_static_amount_text( $product, $config );
	}

	return sscp_giftcard_dynamic_image_html( $product, $config, $amount_text );
}
add_filter( 'woocommerce_cart_item_thumbnail', 'sscp_giftcard_cart_item_thumbnail', 10, 2 );

/* -------------------------------------------------------------------------
 * Cart: validation, item data, pricing, display
 * ---------------------------------------------------------------------- */

/**
 * Validate the store credit fields when adding to the cart.
 *
 * @param bool $passed     Whether validation passed.
 * @param int  $product_id Product ID.
 * @param int  $quantity   Quantity.
 * @return bool
 */
function sscp_giftcard_validate_add_to_cart( $passed, $product_id, $quantity ) {
	if ( ! $passed || ! sscp_giftcard_products_enabled() ) {
		return $passed;
	}

	$config = sscp_get_giftcard_product_config( wc_get_product( $product_id ) );
	if ( ! $config['enabled'] ) {
		return $passed;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Standard WooCommerce add-to-cart form (no plugin nonce); values are sanitized.
	if ( 'custom' === $config['mode'] ) {
		$amount    = isset( $_POST['sscp_giftcard_amount'] ) ? round( (float) sanitize_text_field( wp_unslash( $_POST['sscp_giftcard_amount'] ) ), 2 ) : 0;
		$min       = $config['min'];
		$max       = $config['max'];
		$min_check = ( $min > 0 ) ? round( sscp_mc_convert( $min ), 2 ) : $min;
		$max_check = ( $max > 0 ) ? round( sscp_mc_convert( $max ), 2 ) : $max;

		if ( $amount <= 0 || ( $min_check > 0 && $amount < $min_check ) || ( $max_check > 0 && $amount > $max_check ) ) {
			wc_add_notice( __( 'Please enter a valid store credit amount.', 'relywp-store-credit-wallet' ), 'error' );
			return false;
		}
	}

	if ( 'preset' === $config['mode'] ) {
		$amount = isset( $_POST['sscp_giftcard_amount'] ) ? round( (float) sanitize_text_field( wp_unslash( $_POST['sscp_giftcard_amount'] ) ), 2 ) : 0;
		$valid  = false;

		foreach ( sscp_giftcard_preset_choices( $config ) as $choice ) {
			if ( abs( $choice['amount'] - $amount ) < 0.005 ) {
				$valid = true;
				break;
			}
		}

		if ( ! $valid ) {
			wc_add_notice( __( 'Please choose one of the available store credit amounts.', 'relywp-store-credit-wallet' ), 'error' );
			return false;
		}
	}

	if ( sscp_giftcard_recipient_allowed() && ! empty( $_POST['sscp_giftcard_is_gift'] ) ) {
		$recipient = isset( $_POST['sscp_giftcard_recipient'] ) ? sanitize_email( wp_unslash( $_POST['sscp_giftcard_recipient'] ) ) : '';
		if ( ! is_email( $recipient ) ) {
			wc_add_notice( __( 'Please enter a valid recipient email address for your gift.', 'relywp-store-credit-wallet' ), 'error' );
			return false;
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	return $passed;
}
add_filter( 'woocommerce_add_to_cart_validation', 'sscp_giftcard_validate_add_to_cart', 10, 3 );

/**
 * Capture the store credit selections into the cart item data.
 *
 * @param array $cart_item_data Cart item data.
 * @param int   $product_id     Product ID.
 * @param int   $variation_id   Variation ID.
 * @return array
 */
function sscp_giftcard_add_cart_item_data( $cart_item_data, $product_id, $variation_id ) {
	if ( ! sscp_giftcard_products_enabled() ) {
		return $cart_item_data;
	}

	$config = sscp_get_giftcard_product_config( wc_get_product( $product_id ) );
	if ( ! $config['enabled'] ) {
		return $cart_item_data;
	}

	$cart_item_data['sscp_giftcard'] = true;
	$unique                          = false;

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Standard WooCommerce add-to-cart form; values are sanitized.
	if ( sscp_giftcard_mode_is_dynamic( $config['mode'] ) && isset( $_POST['sscp_giftcard_amount'] ) ) {
		$cart_item_data['sscp_giftcard_custom'] = round( (float) sanitize_text_field( wp_unslash( $_POST['sscp_giftcard_amount'] ) ), 2 );
		$unique                                 = true;
	}

	if ( sscp_giftcard_recipient_allowed() && ! empty( $_POST['sscp_giftcard_is_gift'] ) ) {
		$recipient = isset( $_POST['sscp_giftcard_recipient'] ) ? sanitize_email( wp_unslash( $_POST['sscp_giftcard_recipient'] ) ) : '';
		if ( is_email( $recipient ) ) {
			$cart_item_data['sscp_giftcard_recipient'] = $recipient;

			if ( ! empty( $_POST['sscp_giftcard_sender'] ) ) {
				$cart_item_data['sscp_giftcard_sender'] = sanitize_text_field( wp_unslash( $_POST['sscp_giftcard_sender'] ) );
			}
			if ( sscp_option_enabled( 'giftcard_allow_message' ) && ! empty( $_POST['sscp_giftcard_message'] ) ) {
				$cart_item_data['sscp_giftcard_message'] = sanitize_textarea_field( wp_unslash( $_POST['sscp_giftcard_message'] ) );
			}
			$unique = true;
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	// Keep gift / custom lines separate so they never merge with other items.
	if ( $unique ) {
		$cart_item_data['sscp_giftcard_key'] = md5( microtime() . wp_rand() );
	}

	return $cart_item_data;
}
add_filter( 'woocommerce_add_cart_item_data', 'sscp_giftcard_add_cart_item_data', 10, 3 );

/**
 * Apply the customer-chosen amount as the price for custom / preset store credit items.
 *
 * @param WC_Cart $cart Cart object.
 */
function sscp_giftcard_set_cart_price( $cart ) {
	if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
		return;
	}
	if ( ! $cart || ! is_object( $cart ) ) {
		return;
	}

	foreach ( $cart->get_cart() as $cart_item ) {
		if ( ! empty( $cart_item['sscp_giftcard'] ) && isset( $cart_item['sscp_giftcard_custom'], $cart_item['data'] ) ) {
			$amount = (float) $cart_item['sscp_giftcard_custom'];
			if ( $amount > 0 ) {
				$cart_item['data']->set_price( $amount );
			}
		}
	}
}
add_action( 'woocommerce_before_calculate_totals', 'sscp_giftcard_set_cart_price', 20, 1 );

/**
 * Show the credit value and recipient in cart / checkout.
 *
 * @param array $item_data Item data.
 * @param array $cart_item Cart item.
 * @return array
 */
function sscp_giftcard_cart_item_data( $item_data, $cart_item ) {
	if ( empty( $cart_item['sscp_giftcard'] ) ) {
		return $item_data;
	}

	if ( isset( $cart_item['sscp_giftcard_custom'] ) && (float) $cart_item['sscp_giftcard_custom'] > 0 ) {
		$item_data[] = array(
			'key'   => __( 'Credit amount', 'relywp-store-credit-wallet' ),
			'value' => wp_strip_all_tags( sscp_format_credit( (float) $cart_item['sscp_giftcard_custom'] ) ),
		);
	}

	if ( ! empty( $cart_item['sscp_giftcard_recipient'] ) ) {
		$item_data[] = array(
			'key'   => __( 'Gift to', 'relywp-store-credit-wallet' ),
			'value' => $cart_item['sscp_giftcard_recipient'],
		);
	}

	return $item_data;
}
add_filter( 'woocommerce_get_item_data', 'sscp_giftcard_cart_item_data', 10, 2 );

/**
 * Persist the store credit details onto the order line item.
 *
 * @param WC_Order_Item_Product $item          Order line item.
 * @param string                $cart_item_key Cart item key.
 * @param array                 $values        Cart item values.
 */
function sscp_giftcard_add_order_item_meta( $item, $cart_item_key, $values ) {
	if ( empty( $values['sscp_giftcard'] ) || empty( $values['data'] ) ) {
		return;
	}

	$product = $values['data'];
	$config  = sscp_get_giftcard_product_config( $product );
	if ( ! $config['enabled'] ) {
		return;
	}

	$custom = isset( $values['sscp_giftcard_custom'] ) ? (float) $values['sscp_giftcard_custom'] : 0;
	$unit   = sscp_giftcard_line_amount( $product, $config, $custom );
	if ( $unit <= 0 ) {
		return;
	}

	// Record the currency the credit value is denominated in so it can be
	// converted to base at award time. Fixed amounts are configured in the base
	// currency; price/custom/preset amounts follow the active (display) currency.
	$currency = ( 'fixed' === $config['mode'] )
		? sscp_mc_get_base_currency()
		: sscp_mc_get_active_currency();

	$item->add_meta_data( '_sscp_giftcard', 1, true );
	$item->add_meta_data( '_sscp_giftcard_amount', $unit, true );
	$item->add_meta_data( '_sscp_giftcard_delivery', $config['delivery'], true );
	if ( $currency ) {
		$item->add_meta_data( '_sscp_giftcard_amount_currency', $currency, true );
	}

	$recipient = isset( $values['sscp_giftcard_recipient'] ) ? sanitize_email( $values['sscp_giftcard_recipient'] ) : '';
	if ( is_email( $recipient ) ) {
		$item->add_meta_data( '_sscp_giftcard_recipient', $recipient, true );
		if ( ! empty( $values['sscp_giftcard_sender'] ) ) {
			$item->add_meta_data( '_sscp_giftcard_sender', sanitize_text_field( $values['sscp_giftcard_sender'] ), true );
		}
		if ( ! empty( $values['sscp_giftcard_message'] ) ) {
			$item->add_meta_data( '_sscp_giftcard_message', sanitize_textarea_field( $values['sscp_giftcard_message'] ), true );
		}
	}

	// Visible meta for the order details / emails.
	$item->add_meta_data( __( 'Store credit value', 'relywp-store-credit-wallet' ), wp_strip_all_tags( sscp_format_credit( $unit ) ), true );
	if ( is_email( $recipient ) ) {
		$item->add_meta_data( __( 'Gift to', 'relywp-store-credit-wallet' ), $recipient, true );
	}
}
add_action( 'woocommerce_checkout_create_order_line_item', 'sscp_giftcard_add_order_item_meta', 10, 3 );

/* -------------------------------------------------------------------------
 * Voucher / email helpers
 * ---------------------------------------------------------------------- */

/**
 * Create a credit voucher addressed to a gift recipient and email them.
 *
 * @param float  $amount          Gift amount (base currency).
 * @param string $recipient_email Recipient email.
 * @param array  $args            sender_id|sender_name|message|order_id.
 * @return object|WP_Error Voucher row on success.
 */
function sscp_giftcard_create_recipient_voucher( $amount, $recipient_email, $args = array() ) {
	$amount          = round( (float) $amount, 2 );
	$recipient_email = sanitize_email( $recipient_email );

	if ( ! is_email( $recipient_email ) ) {
		return new WP_Error( 'sscp_giftcard_email', __( 'Invalid recipient email address.', 'relywp-store-credit-wallet' ) );
	}
	if ( $amount <= 0 ) {
		return new WP_Error( 'sscp_giftcard_amount', __( 'Invalid gift amount.', 'relywp-store-credit-wallet' ) );
	}

	$args = wp_parse_args( $args, array( 'sender_id' => 0, 'sender_name' => '', 'message' => '', 'order_id' => 0 ) );

	// Attach the voucher to the recipient's account when one exists.
	$recipient_user = get_user_by( 'email', $recipient_email );
	$recipient_id   = $recipient_user ? (int) $recipient_user->ID : 0;

	$sender_name = $args['sender_name'];
	if ( ! $sender_name && $args['sender_id'] ) {
		$sender      = get_userdata( $args['sender_id'] );
		$sender_name = $sender ? $sender->display_name : '';
	}

	$note = $sender_name
		/* translators: %s: sender name */
		? sprintf( __( 'Gift from %s', 'relywp-store-credit-wallet' ), $sender_name )
		: __( 'Gift store credit', 'relywp-store-credit-wallet' );

	// Source 'gift' suppresses the automatic voucher-issued email so the gift
	// email below is the only one the recipient receives.
	$voucher_id = sscp_create_voucher( array(
		'user_id'      => $recipient_id,
		'amount'       => $amount,
		'source'       => 'gift',
		'note'         => $note,
		'order_id'     => (int) $args['order_id'],
		'date_expires' => sscp_calc_expiry_date( sscp_giftcard_expiry_days() ),
	) );

	if ( is_wp_error( $voucher_id ) ) {
		return $voucher_id;
	}

	$voucher = sscp_get_voucher( $voucher_id );

	$replacements = sscp_email_build_replacements( array(
		'amount'       => $voucher->initial_amount,
		'voucher_code' => $voucher->code,
		'expiry'       => $voucher->date_expires,
		'sender_name'  => $sender_name ? $sender_name : __( 'Someone', 'relywp-store-credit-wallet' ),
		'gift_message' => $args['message'],
	) );
	sscp_email_send_template( 'gift', $recipient_email, $replacements );

	/**
	 * Fires after a store credit product gift voucher is created and emailed.
	 *
	 * @param object $voucher         Voucher row.
	 * @param string $recipient_email Recipient email.
	 * @param array  $args            Context.
	 */
	do_action( 'sscp_giftcard_gifted', $voucher, $recipient_email, $args );

	return $voucher;
}

/**
 * Issue a claimable voucher to a guest buyer's own email.
 *
 * Used when the buyer keeps the credit but has no customer account, so the
 * value is delivered as a voucher rather than lost.
 *
 * @param float  $amount Amount (base currency).
 * @param string $email  Buyer email.
 * @param array  $args   order_id|name.
 * @return object|WP_Error Voucher row on success.
 */
function sscp_giftcard_create_self_voucher( $amount, $email, $args = array() ) {
	$amount = round( (float) $amount, 2 );
	$email  = sanitize_email( $email );

	if ( ! is_email( $email ) ) {
		return new WP_Error( 'sscp_giftcard_email', __( 'Invalid email address.', 'relywp-store-credit-wallet' ) );
	}
	if ( $amount <= 0 ) {
		return new WP_Error( 'sscp_giftcard_amount', __( 'Invalid amount.', 'relywp-store-credit-wallet' ) );
	}

	$args    = wp_parse_args( $args, array( 'order_id' => 0, 'name' => '' ) );
	$user    = get_user_by( 'email', $email );
	$user_id = $user ? (int) $user->ID : 0;

	$voucher_id = sscp_create_voucher( array(
		'user_id'      => $user_id,
		'amount'       => $amount,
		'source'       => 'topup',
		'note'         => __( 'Store credit purchased', 'relywp-store-credit-wallet' ),
		'order_id'     => (int) $args['order_id'],
		'date_expires' => sscp_calc_expiry_date( sscp_giftcard_expiry_days() ),
	) );

	if ( is_wp_error( $voucher_id ) ) {
		return $voucher_id;
	}

	$voucher = sscp_get_voucher( $voucher_id );

	// When the voucher is not attached to an account, the automatic voucher
	// email does not fire - email the buyer their code directly.
	if ( ! $user_id ) {
		$replacements = sscp_email_build_replacements( array(
			'customer_name'  => $args['name'],
			'customer_email' => $email,
			'amount'         => $voucher->initial_amount,
			'voucher_code'   => $voucher->code,
			'expiry'         => $voucher->date_expires,
		) );
		sscp_email_send_template( 'voucher_created', $email, $replacements );
	}

	return $voucher;
}

/* -------------------------------------------------------------------------
 * Order processing: award + reverse
 * ---------------------------------------------------------------------- */

/**
 * Award the purchased store credit once the order is paid.
 *
 * @param int $order_id Order ID.
 */
function sscp_giftcard_process_order( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}

	// Idempotency guard. A reversed order is equally final: _sscp_giftcard_processed
	// is only set once every line is delivered, so a partially awarded order that was
	// reversed must be blocked by its own flag or a later paid callback would re-award.
	if ( $order->get_meta( '_sscp_giftcard_processed' ) || $order->get_meta( '_sscp_giftcard_reversed' ) ) {
		return;
	}

	// Serialise per order so duplicate/near-simultaneous payment callbacks
	// cannot award the same purchase twice. Contention IS such a duplicate
	// mid-award - skip, don't race it.
	$lock_key = 'order_giftcard_process_' . $order->get_id();
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	// Re-read and re-check inside the lock; also require the order to still be in
	// a paid state so an out-of-order cancel/refund callback cannot leave it
	// awarded-but-cancelled.
	sscp_refresh_order_cache( $order->get_id() );
	$order = wc_get_order( $order->get_id() );
	if ( ! $order || $order->get_meta( '_sscp_giftcard_processed' ) || $order->get_meta( '_sscp_giftcard_reversed' ) || ! $order->has_status( array( 'processing', 'completed' ) ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$buyer_id = $order->get_user_id();

	// Per-item delivery tracking (read and written inside the lock): lines already
	// delivered on an earlier run are recorded here, so a line whose voucher failed
	// can be retried on the next paid/completed transition without re-awarding its
	// siblings. _sscp_giftcard_processed is only set once every gift line is in the map.
	$awarded_map = $order->get_meta( '_sscp_giftcard_awarded_items' );
	$awarded_map = is_array( $awarded_map ) ? array_map( 'absint', array_values( $awarded_map ) ) : array();

	$awarded = $order->get_meta( '_sscp_giftcard_awarded' );
	$awarded = is_array( $awarded ) ? $awarded : array();

	$gift_item_ids = array();

	foreach ( $order->get_items() as $item ) {
		if ( ! $item->get_meta( '_sscp_giftcard' ) ) {
			continue;
		}

		$item_id         = (int) $item->get_id();
		$gift_item_ids[] = $item_id;

		// Already delivered on an earlier run; this run only retries failed lines.
		if ( in_array( $item_id, $awarded_map, true ) ) {
			continue;
		}

		$unit = (float) $item->get_meta( '_sscp_giftcard_amount' );
		if ( $unit <= 0 ) {
			$awarded_map[] = $item_id;
			continue;
		}

		// Scale the credit by the fraction of the line the customer actually paid, so
		// a coupon applied to the gift-card product cannot mint credit above what was
		// paid (an intentionally configured below-face-value price is preserved).
		$total = round( $unit * (int) $item->get_quantity() * sscp_order_item_paid_ratio( $item ), 2 );

		// Convert the credit value to the base currency balances/vouchers use.
		$currency = $item->get_meta( '_sscp_giftcard_amount_currency' );
		if ( $currency ) {
			$total = round( sscp_mc_convert_to_base( $total, $currency ), 2 );
		}

		if ( $total <= 0 ) {
			$awarded_map[] = $item_id;
			continue;
		}

		$recipient = sanitize_email( (string) $item->get_meta( '_sscp_giftcard_recipient' ) );

		/* -----------------------------------------------------------------
		 * Gift to someone else - always delivered as a voucher.
		 * -------------------------------------------------------------- */
		if ( is_email( $recipient ) ) {
			if ( ! sscp_voucher_credit_enabled() ) {
				$order->add_order_note( sprintf(
					/* translators: %s: recipient email */
					__( 'Store credit gift to %s could not be delivered because credit vouchers are disabled.', 'relywp-store-credit-wallet' ),
					$recipient
				) );
				// A disabled credit type is a configuration choice, not a transient
				// failure: the note records the drop and the line counts as handled
				// so later transitions do not repeat it.
				$awarded_map[] = $item_id;
				continue;
			}

			$voucher = sscp_giftcard_create_recipient_voucher( $total, $recipient, array(
				'sender_id'   => $buyer_id,
				'sender_name' => (string) $item->get_meta( '_sscp_giftcard_sender' ),
				'message'     => (string) $item->get_meta( '_sscp_giftcard_message' ),
				'order_id'    => $order->get_id(),
			) );

			if ( is_wp_error( $voucher ) ) {
				// Leave the line out of the awarded map so the next paid/completed
				// transition retries just this line.
				$order->add_order_note( sprintf(
					/* translators: 1: order line item name, 2: error message. */
					__( 'Store credit line "%1$s" could not be delivered: %2$s It will be retried the next time the order is marked paid or completed.', 'relywp-store-credit-wallet' ),
					$item->get_name(),
					$voucher->get_error_message()
				) );
				continue;
			}

			$awarded[]     = array( 'type' => 'voucher', 'voucher_id' => (int) $voucher->id, 'amount' => $total, 'item_id' => $item_id );
			$awarded_map[] = $item_id;
			continue;
		}

		/* -----------------------------------------------------------------
		 * Buyer keeps the credit.
		 * -------------------------------------------------------------- */
		$pref = $item->get_meta( '_sscp_giftcard_delivery' );
		$pref = $pref ? $pref : 'default';
		if ( 'default' === $pref ) {
			$pref = sscp_get_option( 'giftcard_default_delivery' );
		}
		$delivery = sscp_giftcard_resolve_delivery( $pref );

		$note = sprintf(
			/* translators: %s: order number */
			__( 'Store credit purchased on order #%s', 'relywp-store-credit-wallet' ),
			$order->get_order_number()
		);

		if ( $buyer_id ) {
			$result = sscp_award_credit( $buyer_id, $total, array(
				'note'     => $note,
				'source'   => 'topup',
				'order_id' => $order->get_id(),
				'delivery' => $delivery,
			) );

			if ( isset( $result['error'] ) && is_wp_error( $result['error'] ) ) {
				// Nothing was delivered: leave the line out of the awarded map so
				// the next paid/completed transition retries just this line.
				$order->add_order_note( sprintf(
					/* translators: 1: order line item name, 2: error message. */
					__( 'Store credit line "%1$s" could not be delivered: %2$s It will be retried the next time the order is marked paid or completed.', 'relywp-store-credit-wallet' ),
					$item->get_name(),
					$result['error']->get_error_message()
				) );
				continue;
			}

			$voucher_id = isset( $result['voucher_id'] ) ? (int) $result['voucher_id'] : 0;
			$awarded[]  = array(
				'type'       => $voucher_id ? 'voucher' : 'account',
				'voucher_id' => $voucher_id,
				// Record what was actually delivered so a reversal takes back no
				// more than the customer received.
				'amount'     => isset( $result['awarded'] ) ? (float) $result['awarded'] : $total,
				'user_id'    => $buyer_id,
				'item_id'    => $item_id,
			);
			$awarded_map[] = $item_id;
		} else {
			// Guest buyer: deliver as a claimable voucher to their billing email.
			if ( ! sscp_voucher_credit_enabled() ) {
				$order->add_order_note( __( 'Store credit purchase could not be delivered: the order has no customer account and credit vouchers are disabled.', 'relywp-store-credit-wallet' ) );
				$awarded_map[] = $item_id;
				continue;
			}

			$voucher = sscp_giftcard_create_self_voucher( $total, $order->get_billing_email(), array(
				'order_id' => $order->get_id(),
				'name'     => $order->get_billing_first_name(),
			) );

			if ( is_wp_error( $voucher ) ) {
				$order->add_order_note( sprintf(
					/* translators: 1: order line item name, 2: error message. */
					__( 'Store credit line "%1$s" could not be delivered: %2$s It will be retried the next time the order is marked paid or completed.', 'relywp-store-credit-wallet' ),
					$item->get_name(),
					$voucher->get_error_message()
				) );
				continue;
			}

			$awarded[]     = array( 'type' => 'voucher', 'voucher_id' => (int) $voucher->id, 'amount' => $total, 'item_id' => $item_id );
			$awarded_map[] = $item_id;
		}
	}

	if ( empty( $gift_item_ids ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$awarded_map = array_values( array_unique( $awarded_map ) );

	$order->update_meta_data( '_sscp_giftcard_awarded_items', $awarded_map );
	$order->update_meta_data( '_sscp_giftcard_awarded', $awarded );

	// Only mark the order fully processed when every gift line has been delivered
	// (or deliberately dropped with a note); otherwise the next status transition
	// retries the missing lines only.
	if ( ! array_diff( $gift_item_ids, $awarded_map ) ) {
		$order->update_meta_data( '_sscp_giftcard_processed', 1 );
	}

	$order->save();

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
// Award only once payment is actually captured. woocommerce_payment_complete fires
// when a gateway takes payment; it never fires for Cash on Delivery or other
// non-capturing methods, so a customer cannot receive spendable credit for an order
// they have not paid for. The completed hook still covers offline/manual fulfilment
// where the merchant marks the order complete after confirming payment.
add_action( 'woocommerce_payment_complete', 'sscp_giftcard_process_order', 20, 1 );
add_action( 'woocommerce_order_status_completed', 'sscp_giftcard_process_order', 20, 1 );
add_action( 'sscp_order_payment_confirmed', 'sscp_giftcard_process_order', 20, 1 );

/**
 * Reverse the awarded store credit if the order is cancelled, refunded or fails.
 *
 * @param int $order_id Order ID.
 */
function sscp_giftcard_reverse_order( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}

	// A partially awarded order (a failed line means _sscp_giftcard_processed is
	// not yet set) still holds delivered credit to take back, so gate on the
	// awarded entries rather than the all-lines-done marker.
	if ( ( ! $order->get_meta( '_sscp_giftcard_processed' ) && ! $order->get_meta( '_sscp_giftcard_awarded' ) ) || $order->get_meta( '_sscp_giftcard_reversed' ) ) {
		return;
	}

	// Contention means a duplicate reversal is mid-flight - skip, don't race it.
	$lock_key = 'order_giftcard_reverse_' . $order->get_id();
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	// Cold-cache re-read so a just-finished duplicate's reversed marker is seen.
	sscp_refresh_order_cache( $order->get_id() );

	$order = wc_get_order( $order->get_id() );
	if ( ! $order || ( ! $order->get_meta( '_sscp_giftcard_processed' ) && ! $order->get_meta( '_sscp_giftcard_awarded' ) ) || $order->get_meta( '_sscp_giftcard_reversed' ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$awarded = $order->get_meta( '_sscp_giftcard_awarded' );

	if ( is_array( $awarded ) ) {
		$note = sprintf(
			/* translators: %s: order number */
			__( 'Store credit purchase reversed for order #%s', 'relywp-store-credit-wallet' ),
			$order->get_order_number()
		);

		foreach ( $awarded as $entry ) {
			// Partial refunds may already have taken some of this award back.
			$left = round( ( isset( $entry['amount'] ) ? (float) $entry['amount'] : 0.0 ) - ( isset( $entry['reversed'] ) ? (float) $entry['reversed'] : 0.0 ), 4 );

			if ( 'voucher' === $entry['type'] && ! empty( $entry['voucher_id'] ) ) {
				// Cancelling only recovers the unspent remainder. Whatever the holder
				// already spent is gone, so surface it instead of absorbing it - and
				// when the voucher went to the buyer's own account, hold it as a
				// clawback so it can still be recovered.
				$spent = $left > 0.0001 ? sscp_voucher_spent_amount( (int) $entry['voucher_id'], $left ) : 0.0;
				sscp_update_voucher_status( (int) $entry['voucher_id'], 'cancelled' );

				if ( $spent > 0.0001 ) {
					if ( ! empty( $entry['user_id'] ) ) {
						sscp_add_credit_debt( (int) $entry['user_id'], $spent );
					}
					$order->add_order_note( sprintf(
						/* translators: %s: formatted store credit amount */
						__( '%s of the purchased voucher had already been spent when the order was reversed and could not be recovered.', 'relywp-store-credit-wallet' ),
						wp_strip_all_tags( sscp_format_credit( $spent ) )
					) );
				}
			} elseif ( 'account' === $entry['type'] && ! empty( $entry['user_id'] ) && $left > 0.0001 ) {
				// Take back what the balance can cover and hold the rest as clawback
				// debt, rather than clamping at zero and absorbing the difference.
				sscp_reclaim_credit( (int) $entry['user_id'], $left, $note, $order );
			}
		}
	}

	// Once reversed we never re-award the same order even if a later/duplicate
	// "processing" callback arrives: the award handler treats _sscp_giftcard_reversed
	// as final (it cannot rely on _sscp_giftcard_processed, which stays unset when a
	// line had failed).
	$order->update_meta_data( '_sscp_giftcard_reversed', 1 );
	$order->save();

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
add_action( 'woocommerce_order_status_cancelled', 'sscp_giftcard_reverse_order', 20, 1 );
add_action( 'woocommerce_order_status_refunded', 'sscp_giftcard_reverse_order', 20, 1 );
add_action( 'woocommerce_order_status_failed', 'sscp_giftcard_reverse_order', 20, 1 );

/**
 * Take back the refunded share of store credit bought as a gift card after a
 * partial refund.
 *
 * Mirrors sscp_topup_reverse_partial_refund(): each award is reduced to match how
 * much of its line is still paid for, and the amount taken back is recorded on
 * the award so it is never taken twice.
 *
 * @param int         $order_id Order ID.
 * @param bool|string $resync   True to also give back credit when less of the
 *                              order is now refunded (a refund was deleted).
 *                              'detach' when the deleted refund was paid out:
 *                              set the surplus aside instead. Default false.
 */
function sscp_giftcard_reverse_partial_refund( $order_id, $resync = false ) {
	$order = wc_get_order( $order_id );
	if ( ! $order || ! $order->get_meta( '_sscp_giftcard_awarded' ) || $order->get_meta( '_sscp_giftcard_reversed' ) ) {
		return;
	}

	// Same lock as the full reversal, so the two can never overlap.
	$lock_key = 'order_giftcard_reverse_' . $order->get_id();
	$lock     = sscp_acquire_lock_guarded( $lock_key );
	if ( false === $lock ) {
		return;
	}
	$locked = ( 'locked' === $lock );

	sscp_refresh_order_cache( $order->get_id() );
	$order   = wc_get_order( $order->get_id() );
	$awarded = $order ? $order->get_meta( '_sscp_giftcard_awarded' ) : null;

	if ( ! $order || $order->get_meta( '_sscp_giftcard_reversed' ) || ! is_array( $awarded ) ) {
		if ( $locked ) {
			sscp_release_lock( $lock_key );
		}
		return;
	}

	$note = sprintf(
		/* translators: %s: order number */
		__( 'Store credit purchase reversed for a partial refund on order #%s', 'relywp-store-credit-wallet' ),
		$order->get_order_number()
	);

	$is_giftcard_line = function ( $item ) {
		return (bool) $item->get_meta( '_sscp_giftcard' );
	};

	$changed = false;
	foreach ( $awarded as $i => $entry ) {
		$amount = isset( $entry['amount'] ) ? (float) $entry['amount'] : 0.0;
		if ( $amount <= 0 ) {
			continue;
		}

		$item = sscp_resolve_award_item( $order, $entry, $is_giftcard_line );
		if ( ! $item ) {
			sscp_note_unmatched_credit_refund( $order );
			$changed = true;
			continue;
		}

		// Credit taken back for refunds that were paid out and then deleted is
		// detached: it stays taken, but no remaining refund accounts for it.
		$reversed = isset( $entry['reversed'] ) ? (float) $entry['reversed'] : 0.0;
		$detached = isset( $entry['detached'] ) ? (float) $entry['detached'] : 0.0;
		$due      = round( $amount * sscp_order_item_refunded_share( $order, $item ) + $detached - $reversed, 4 );
		$portion  = array(
			'delivery'   => isset( $entry['type'] ) ? $entry['type'] : 'account',
			'user_id'    => isset( $entry['user_id'] ) ? (int) $entry['user_id'] : 0,
			'voucher_id' => isset( $entry['voucher_id'] ) ? (int) $entry['voucher_id'] : 0,
			'amount'     => $due,
			'note'       => $note,
		);

		if ( 'detach' === $resync ) {
			if ( $due < -0.0001 ) {
				$awarded[ $i ]['detached'] = round( $detached - $due, 4 );
				$changed                   = true;
			}
			continue;
		}

		if ( $resync && $due < -0.0001 ) {
			$portion['amount'] = min( -$due, $reversed );
			$back              = sscp_return_award_portion( $portion, $order );
			if ( $back > 0 ) {
				$awarded[ $i ]['reversed'] = round( $reversed - $back, 4 );
				$changed                   = true;
			}
			continue;
		}

		if ( $due <= 0.0001 ) {
			continue;
		}

		$done = sscp_reclaim_award_portion( $portion, $order );

		if ( $done > 0 ) {
			$awarded[ $i ]['reversed'] = round( $reversed + $done, 4 );
			$changed                   = true;
		}
	}

	if ( $changed ) {
		$order->update_meta_data( '_sscp_giftcard_awarded', $awarded );
		$order->save();
	}

	if ( $locked ) {
		sscp_release_lock( $lock_key );
	}
}
add_action( 'woocommerce_order_partially_refunded', 'sscp_giftcard_reverse_partial_refund', 20, 1 );
add_action( 'sscp_refund_removed', 'sscp_giftcard_reverse_partial_refund', 20, 2 );
add_action( 'sscp_paid_refund_removed', 'sscp_giftcard_reverse_partial_refund', 20, 2 );

/**
 * Keep gift-card purchase lines out of the order-side cashback earning base.
 *
 * Registered on the excluded-base filter rather than adjusting the earned
 * amount afterwards: base exclusion happens before conditional rules and the
 * cap, so it stays exact whatever the effective rate ends up being, and it
 * composes additively with the top-up and gift exclusions. Mirrors
 * sscp_giftcard_exclude_cart_cashback_base() for placed orders.
 *
 * @param float    $excluded Running excluded amount (order currency).
 * @param WC_Order $order    Order.
 * @return float
 */
function sscp_giftcard_exclude_order_cashback_base( $excluded, $order ) {
	// Merchants can choose to let purchasing store credit earn cashback.
	if ( ! sscp_option_enabled( 'earn_exclude_credit_purchases' ) ) {
		return $excluded;
	}

	if ( ! $order instanceof WC_Order ) {
		return $excluded;
	}

	foreach ( $order->get_items() as $item ) {
		if ( $item->get_meta( '_sscp_giftcard' ) ) {
			$excluded += (float) $item->get_total();
		}
	}

	return $excluded;
}
add_filter( 'sscp_order_cashback_excluded_base', 'sscp_giftcard_exclude_order_cashback_base', 10, 2 );

/**
 * Keep gift-card purchases out of the cart-side cashback preview base.
 *
 * Mirrors sscp_giftcard_exclude_order_cashback_base() for the live cart, so the "you'll
 * earn X" preview never counts money spent buying a store credit gift card.
 *
 * @param float   $excluded Running excluded amount (active currency).
 * @param WC_Cart $cart     Cart.
 * @return float
 */
function sscp_giftcard_exclude_cart_cashback_base( $excluded, $cart ) {
	if ( ! sscp_option_enabled( 'earn_exclude_credit_purchases' ) ) {
		return $excluded;
	}

	if ( ! $cart || ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
		return $excluded;
	}

	foreach ( $cart->get_cart() as $cart_item ) {
		if ( empty( $cart_item['sscp_giftcard'] ) ) {
			continue;
		}

		// Amount paid for the gift card. Prefer the calculated line total (matches the
		// order-side get_total()); fall back to the product price before totals run.
		if ( isset( $cart_item['line_total'] ) ) {
			$paid = (float) $cart_item['line_total'];
		} elseif ( isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) ) {
			$qty  = isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 1;
			$paid = (float) $cart_item['data']->get_price() * $qty;
		} else {
			$paid = 0.0;
		}

		$excluded += max( 0, $paid );
	}

	return $excluded;
}
add_filter( 'sscp_cart_cashback_excluded_base', 'sscp_giftcard_exclude_cart_cashback_base', 10, 2 );

/**
 * Hold store credit / gift-card product lines back from what store credit may be
 * spent on.
 *
 * A gift card priced below its face value would otherwise let a customer pay for it
 * from their balance and come out ahead - see sscp_get_cart_credit_purchase_total().
 *
 * @param float   $total Running total (active currency, including tax).
 * @param WC_Cart $cart  Cart.
 * @return float
 */
function sscp_giftcard_credit_purchase_total( $total, $cart ) {
	foreach ( $cart->get_cart() as $cart_item ) {
		if ( empty( $cart_item['sscp_giftcard'] ) ) {
			continue;
		}

		$total += sscp_cart_line_gross_total( $cart_item );
	}

	return $total;
}
add_filter( 'sscp_cart_credit_purchase_total', 'sscp_giftcard_credit_purchase_total', 10, 2 );

/* -------------------------------------------------------------------------
 * Admin: product-data tab + fields
 * ---------------------------------------------------------------------- */

/**
 * Whether the product being edited is a legacy (pre-product-type) store credit
 * product: flagged from the old tab but not of the dedicated type. Only
 * variable products can still be in this state after migration.
 *
 * @return bool
 */
function sscp_giftcard_editing_legacy_product() {
	global $post;

	if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || ! class_exists( 'WC_Product_Factory' ) ) {
		return false;
	}

	return 'yes' === get_post_meta( $post->ID, '_sscp_is_giftcard', true )
		&& sscp_giftcard_product_type() !== WC_Product_Factory::get_product_type( $post->ID );
}

/**
 * Whether the product being edited is already a store credit product, either
 * of the dedicated type or a legacy one.
 *
 * @return bool
 */
function sscp_giftcard_editing_store_credit_product() {
	global $post;

	if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || ! class_exists( 'WC_Product_Factory' ) ) {
		return false;
	}

	return sscp_giftcard_product_type() === WC_Product_Factory::get_product_type( $post->ID )
		|| sscp_giftcard_editing_legacy_product();
}

/**
 * Whether the product editor offers the store credit type, its tab and panel.
 *
 * Stores that don't sell store credit products don't need them; a product that
 * already is one keeps them, so it stays editable. The type selector, the tab,
 * the panel and the editor script must all agree: WooCommerce only hides a
 * show_if_{type} section for types its selector lists, so a tab added without
 * the type would show on every product.
 *
 * @return bool
 */
function sscp_giftcard_editor_enabled() {
	return sscp_giftcard_products_enabled() || sscp_giftcard_editing_store_credit_product();
}

/**
 * Add the "Store Credit" product-data tab and trim the others for the type.
 *
 * Store credit is virtual and single-line, so shipping, attributes and linked
 * products have nothing to configure; general (price), inventory (SKU, stock)
 * and advanced (purchase note) stay.
 *
 * @param array $tabs Product data tabs.
 * @return array
 */
function sscp_giftcard_product_data_tab( $tabs ) {
	// The type is not offered here (see sscp_giftcard_product_type_selector()),
	// so WooCommerce would never hide a tab tied to it.
	if ( ! sscp_giftcard_editor_enabled() ) {
		return $tabs;
	}

	$type = sscp_giftcard_product_type();

	$tabs['sscp_giftcard'] = array(
		'label'    => __( 'Store Credit', 'relywp-store-credit-wallet' ),
		'target'   => 'sscp_giftcard_product_data',
		'class'    => array( 'show_if_' . $type, 'sscp_giftcard_options' ),
		'priority' => 15,
	);

	foreach ( array( 'shipping', 'linked_product', 'attribute' ) as $key ) {
		if ( isset( $tabs[ $key ] ) ) {
			$tabs[ $key ]['class'][] = 'hide_if_' . $type;
		}
	}
	if ( isset( $tabs['inventory'] ) ) {
		$tabs['inventory']['class'][] = 'show_if_' . $type;
	}

	if ( sscp_giftcard_editing_legacy_product() ) {
		$tabs['sscp_giftcard_legacy'] = array(
			'label'    => __( 'Store Credit', 'relywp-store-credit-wallet' ),
			'target'   => 'sscp_giftcard_legacy_product_data',
			'class'    => array( 'hide_if_' . $type, 'sscp_giftcard_options' ),
			'priority' => 65,
		);
	}

	return $tabs;
}
add_filter( 'woocommerce_product_data_tabs', 'sscp_giftcard_product_data_tab' );

/**
 * Render the "Store Credit" product-data panel.
 */
function sscp_giftcard_product_data_panel() {
	global $post;

	if ( ! sscp_giftcard_editor_enabled() ) {
		return;
	}

	$symbol     = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '';
	$product_id = $post instanceof WP_Post ? (int) $post->ID : 0;
	$mode_meta  = $product_id ? get_post_meta( $product_id, '_sscp_giftcard_amount_mode', true ) : '';
	$is_new     = '' === $mode_meta;

	// A fresh product starts as a "choose your own amount" gift card, the most
	// common setup; existing products keep whatever they have.
	$mode = in_array( $mode_meta, sscp_giftcard_amount_modes(), true ) ? $mode_meta : ( $is_new ? 'custom' : 'price' );

	$image_meta    = $product_id ? get_post_meta( $product_id, '_sscp_giftcard_image', true ) : '';
	$image_enabled = $product_id && 'yes' === get_post_meta( $product_id, '_sscp_giftcard_image_enabled', true );
	// New products copy the voucher gift-card design as their starting point.
	$image = sscp_giftcard_normalize_image_settings( is_array( $image_meta ) ? $image_meta : array() );

	$mode_help = array(
		'price'  => __( 'The customer receives credit equal to the price set on the General tab.', 'relywp-store-credit-wallet' ),
		'fixed'  => __( 'Charge the price set on the General tab and grant a fixed credit amount, e.g. pay 90 and receive 100 of credit.', 'relywp-store-credit-wallet' ),
		'custom' => __( 'The customer types the amount they want and pays exactly that. The price on the General tab is not used.', 'relywp-store-credit-wallet' ),
		'preset' => __( 'The customer picks one of the denominations below and pays exactly that. The price on the General tab is not used.', 'relywp-store-credit-wallet' ),
	);
	?>
	<div id="sscp_giftcard_product_data" class="panel woocommerce_options_panel hidden">
		<div class="options_group show_if_<?php echo esc_attr( sscp_giftcard_product_type() ); ?>">
			<?php
			woocommerce_wp_select( array(
				'id'      => '_sscp_giftcard_amount_mode',
				'label'   => __( 'Credit amount', 'relywp-store-credit-wallet' ),
				'value'   => $mode,
				'options' => array(
					'custom' => __( 'Let the customer choose the amount', 'relywp-store-credit-wallet' ),
					'preset' => __( 'Fixed denominations (customer picks one)', 'relywp-store-credit-wallet' ),
					'price'  => __( 'Equal to the price paid', 'relywp-store-credit-wallet' ),
					'fixed'  => __( 'A fixed credit amount', 'relywp-store-credit-wallet' ),
				),
			) );

			foreach ( $mode_help as $help_mode => $help ) {
				printf(
					'<p class="form-field sscp-giftcard-mode-help" data-mode="%1$s"><label>&nbsp;</label><span class="description">%2$s</span></p>',
					esc_attr( $help_mode ),
					esc_html( $help )
				);
			}

			woocommerce_wp_text_input( array(
				'id'            => '_sscp_giftcard_amount',
				'label'         => sprintf(
					/* translators: %s: currency symbol */
					__( 'Fixed credit amount (%s)', 'relywp-store-credit-wallet' ),
					$symbol
				),
				'data_type'     => 'price',
				'wrapper_class' => 'sscp-giftcard-field-fixed',
				'desc_tip'      => true,
				'description'   => __( 'The credit granted per item, regardless of the price paid.', 'relywp-store-credit-wallet' ),
			) );

			woocommerce_wp_text_input( array(
				'id'            => '_sscp_giftcard_presets',
				'label'         => sprintf(
					/* translators: %s: currency symbol */
					__( 'Denominations (%s)', 'relywp-store-credit-wallet' ),
					$symbol
				),
				'wrapper_class' => 'sscp-giftcard-field-preset',
				'placeholder'   => '25, 50, 100',
				'description'   => __( 'Comma-separated amounts the customer can pick from.', 'relywp-store-credit-wallet' ),
			) );

			woocommerce_wp_text_input( array(
				'id'            => '_sscp_giftcard_min',
				'label'         => sprintf(
					/* translators: %s: currency symbol */
					__( 'Minimum amount (%s)', 'relywp-store-credit-wallet' ),
					$symbol
				),
				'data_type'     => 'price',
				'wrapper_class' => 'sscp-giftcard-field-custom',
				'desc_tip'      => true,
				'description'   => __( 'The lowest amount a customer may choose. Leave blank for no minimum.', 'relywp-store-credit-wallet' ),
			) );

			woocommerce_wp_text_input( array(
				'id'            => '_sscp_giftcard_max',
				'label'         => sprintf(
					/* translators: %s: currency symbol */
					__( 'Maximum amount (%s)', 'relywp-store-credit-wallet' ),
					$symbol
				),
				'data_type'     => 'price',
				'wrapper_class' => 'sscp-giftcard-field-custom',
				'desc_tip'      => true,
				'description'   => __( 'The highest amount a customer may choose. Leave blank for no maximum.', 'relywp-store-credit-wallet' ),
			) );

			woocommerce_wp_select( array(
				'id'          => '_sscp_giftcard_delivery',
				'label'       => __( 'Deliver as', 'relywp-store-credit-wallet' ),
				'options'     => array(
					'default' => __( 'Use global default', 'relywp-store-credit-wallet' ),
					'account' => __( 'Account balance', 'relywp-store-credit-wallet' ),
					'voucher' => __( 'Credit voucher', 'relywp-store-credit-wallet' ),
				),
				'desc_tip'    => true,
				'description' => __( 'How the credit is delivered when the buyer keeps it. Gifts sent to a recipient are always delivered as a voucher.', 'relywp-store-credit-wallet' ),
			) );
			?>
		</div>

		<div class="options_group show_if_<?php echo esc_attr( sscp_giftcard_product_type() ); ?> sscp-giftcard-image-group">
			<?php
			woocommerce_wp_checkbox( array(
				'id'          => '_sscp_giftcard_image_enabled',
				'label'       => __( 'Dynamic product image', 'relywp-store-credit-wallet' ),
				'value'       => $image_enabled ? 'yes' : 'no',
				'description' => __( 'Replace the featured image with a gift-card image that shows the credit amount and updates as the customer changes it.', 'relywp-store-credit-wallet' ),
			) );
			?>
			<div class="sscp-giftcard-image-builder">
				<?php sscp_giftcard_image_builder( $image ); ?>
			</div>
		</div>
	</div>
	<?php
}
add_action( 'woocommerce_product_data_panels', 'sscp_giftcard_product_data_panel' );

/**
 * Render the dynamic-image design builder with its live preview.
 *
 * The layout and field markup mirror the "Voucher Gift Card Image" builder on
 * the settings screen (same stylesheet); the fields post as
 * _sscp_giftcard_image[key] and carry data-card-key for the preview script.
 *
 * @param array $image Normalised design.
 */
function sscp_giftcard_image_builder( $image ) {
	?>
	<div class="sscp-card-builder">
		<div class="sscp-card-builder-controls">

			<div class="sscp-card-row">
				<?php sscp_giftcard_builder_select( 'template', __( 'Template:', 'relywp-store-credit-wallet' ), $image['template'], sscp_get_select_options( 'voucher_card_template' ) ); ?>
				<?php sscp_giftcard_builder_text( 'title', __( 'Card title:', 'relywp-store-credit-wallet' ), $image['title'] ); ?>
			</div>
			<div class="sscp-card-row">
				<?php sscp_giftcard_builder_toggle( 'showTitle', __( 'Show the card title', 'relywp-store-credit-wallet' ), $image['showTitle'] ); ?>
				<?php sscp_giftcard_builder_toggle( 'showStore', __( 'Show your store name', 'relywp-store-credit-wallet' ), $image['showStore'] ); ?>
			</div>

			<hr />

			<div class="sscp-card-row">
				<?php sscp_giftcard_builder_image( 'logo', __( 'Logo image:', 'relywp-store-credit-wallet' ), $image['logo'], '' ); ?>
				<?php sscp_giftcard_builder_select( 'logoPos', __( 'Logo position:', 'relywp-store-credit-wallet' ), $image['logoPos'], sscp_get_select_options( 'voucher_card_logo_pos' ) ); ?>
			</div>

			<hr />

			<?php sscp_giftcard_builder_select( 'bgType', __( 'Background type:', 'relywp-store-credit-wallet' ), $image['bgType'], sscp_get_select_options( 'voucher_card_bg_type' ) ); ?>

			<div class="sscp-card-row">
				<div class="sscp-card-bg-field" data-bg-show="solid gradient pattern">
					<?php sscp_giftcard_builder_color( 'bgColor', __( 'Background color:', 'relywp-store-credit-wallet' ), $image['bgColor'] ); ?>
				</div>
				<div class="sscp-card-bg-field" data-bg-show="gradient">
					<?php sscp_giftcard_builder_color( 'bgColor2', __( 'Gradient end color:', 'relywp-store-credit-wallet' ), $image['bgColor2'] ); ?>
				</div>
			</div>
			<div class="sscp-card-bg-field" data-bg-show="pattern">
				<?php sscp_giftcard_builder_select( 'pattern', __( 'Pattern:', 'relywp-store-credit-wallet' ), $image['pattern'], sscp_get_select_options( 'voucher_card_pattern' ) ); ?>
			</div>
			<div class="sscp-card-bg-field" data-bg-show="image">
				<?php sscp_giftcard_builder_image( 'bgImage', __( 'Background image:', 'relywp-store-credit-wallet' ), $image['bgImage'], __( 'Scaled to cover the whole card.', 'relywp-store-credit-wallet' ) ); ?>
			</div>

			<hr />

			<div class="sscp-card-row">
				<?php sscp_giftcard_builder_color( 'textColor', __( 'Text color:', 'relywp-store-credit-wallet' ), $image['textColor'] ); ?>
				<?php sscp_giftcard_builder_color( 'accentColor', __( 'Accent color:', 'relywp-store-credit-wallet' ), $image['accentColor'] ); ?>
			</div>

			<hr />

			<div class="sscp-card-row">
				<?php sscp_giftcard_builder_select( 'amountPos', __( 'Amount position:', 'relywp-store-credit-wallet' ), $image['amountPos'], sscp_get_select_options( 'voucher_card_amount_pos' ) ); ?>
				<?php sscp_giftcard_builder_number( 'amountSize', __( 'Amount text size:', 'relywp-store-credit-wallet' ), $image['amountSize'], 4, 30, __( '% of card', 'relywp-store-credit-wallet' ) ); ?>
			</div>
		</div>

		<div class="sscp-card-builder-preview">
			<div class="sscp-card-preview-sticky">
				<span class="sscp-card-preview-label"><?php esc_html_e( 'Live preview', 'relywp-store-credit-wallet' ); ?></span>
				<div id="sscp-giftcard-image-preview" class="sscp-voucher-card-canvas"></div>
				<p class="description"><?php esc_html_e( 'The amount on the card follows what the customer chooses on the product page.', 'relywp-store-credit-wallet' ); ?></p>
			</div>
		</div>
	</div>
	<?php
}

/**
 * Builder field: select.
 *
 * @param string $key     Design key.
 * @param string $label   Label.
 * @param string $value   Current value.
 * @param array  $choices value => label.
 */
function sscp_giftcard_builder_select( $key, $label, $value, $choices ) {
	$id = 'sscp-gc-img-' . sanitize_html_class( $key );
	?>
	<p>
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
		<select name="_sscp_giftcard_image[<?php echo esc_attr( $key ); ?>]" id="<?php echo esc_attr( $id ); ?>" data-card-key="<?php echo esc_attr( $key ); ?>">
			<?php foreach ( $choices as $choice => $text ) : ?>
				<option value="<?php echo esc_attr( $choice ); ?>" <?php selected( $value, $choice ); ?>><?php echo esc_html( $text ); ?></option>
			<?php endforeach; ?>
		</select>
	</p>
	<?php
}

/**
 * Builder field: text.
 *
 * @param string $key   Design key.
 * @param string $label Label.
 * @param string $value Current value.
 */
function sscp_giftcard_builder_text( $key, $label, $value ) {
	$id = 'sscp-gc-img-' . sanitize_html_class( $key );
	?>
	<p>
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
		<input type="text" name="_sscp_giftcard_image[<?php echo esc_attr( $key ); ?>]" id="<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" data-card-key="<?php echo esc_attr( $key ); ?>" />
	</p>
	<?php
}

/**
 * Builder field: checkbox.
 *
 * @param string $key     Design key.
 * @param string $label   Label.
 * @param int    $checked Whether checked.
 */
function sscp_giftcard_builder_toggle( $key, $label, $checked ) {
	$id = 'sscp-gc-img-' . sanitize_html_class( $key );
	?>
	<p class="sscp-card-toggle">
		<label for="<?php echo esc_attr( $id ); ?>">
			<input type="checkbox" name="_sscp_giftcard_image[<?php echo esc_attr( $key ); ?>]" id="<?php echo esc_attr( $id ); ?>" value="1" <?php checked( ! empty( $checked ) ); ?> data-card-key="<?php echo esc_attr( $key ); ?>" />
			<?php echo esc_html( $label ); ?>
		</label>
	</p>
	<?php
}

/**
 * Builder field: colour picker.
 *
 * @param string $key   Design key.
 * @param string $label Label.
 * @param string $value Current value.
 */
function sscp_giftcard_builder_color( $key, $label, $value ) {
	$id = 'sscp-gc-img-' . sanitize_html_class( $key );
	?>
	<p>
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
		<input type="text" name="_sscp_giftcard_image[<?php echo esc_attr( $key ); ?>]" id="<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( $value ); ?>" data-default-color="<?php echo esc_attr( $value ); ?>" class="sscp-color-field" data-card-key="<?php echo esc_attr( $key ); ?>" />
	</p>
	<?php
}

/**
 * Builder field: image picker (URL + media library button).
 *
 * @param string $key   Design key.
 * @param string $label Label.
 * @param string $value Current value.
 * @param string $desc  Optional description.
 */
function sscp_giftcard_builder_image( $key, $label, $value, $desc = '' ) {
	$id = 'sscp-gc-img-' . sanitize_html_class( $key );
	?>
	<p class="sscp-field-image">
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label><br />
		<span class="sscp-image-controls">
			<input type="text" name="_sscp_giftcard_image[<?php echo esc_attr( $key ); ?>]" id="<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text sscp-image-url" placeholder="https://…" data-card-key="<?php echo esc_attr( $key ); ?>" />
			<button type="button" class="button sscp-image-select"><?php esc_html_e( 'Select image', 'relywp-store-credit-wallet' ); ?></button>
			<button type="button" class="button-link sscp-image-clear"><?php esc_html_e( 'Clear', 'relywp-store-credit-wallet' ); ?></button>
		</span>
		<?php if ( $desc ) : ?><small class="description"><?php echo esc_html( $desc ); ?></small><?php endif; ?>
	</p>
	<?php
}

/**
 * Builder field: number.
 *
 * @param string $key    Design key.
 * @param string $label  Label.
 * @param int    $value  Current value.
 * @param int    $min    Minimum.
 * @param int    $max    Maximum.
 * @param string $suffix Suffix text.
 */
function sscp_giftcard_builder_number( $key, $label, $value, $min, $max, $suffix = '' ) {
	$id = 'sscp-gc-img-' . sanitize_html_class( $key );
	?>
	<p>
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
		<input type="number" name="_sscp_giftcard_image[<?php echo esc_attr( $key ); ?>]" id="<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( $value ); ?>" step="1" min="<?php echo esc_attr( $min ); ?>" max="<?php echo esc_attr( $max ); ?>" class="small-text" data-card-key="<?php echo esc_attr( $key ); ?>" />
		<?php echo $suffix ? ' ' . esc_html( $suffix ) : ''; ?>
	</p>
	<?php
}

/**
 * Render the legacy "Store Credit" panel for products flagged before the
 * product type existed (variable products with denominations as variations).
 */
function sscp_giftcard_legacy_product_data_panel() {
	if ( ! sscp_giftcard_editing_legacy_product() ) {
		return;
	}

	global $post;
	$symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '';
	$mode   = get_post_meta( $post->ID, '_sscp_giftcard_amount_mode', true );
	$mode   = in_array( $mode, array( 'price', 'fixed' ), true ) ? $mode : 'price';
	?>
	<div id="sscp_giftcard_legacy_product_data" class="panel woocommerce_options_panel hidden">
		<input type="hidden" name="_sscp_giftcard_legacy" value="1" />
		<div class="options_group">
			<p class="form-field">
				<label>&nbsp;</label>
				<span class="description"><?php esc_html_e( 'This product was set up as store credit before the "Store credit / gift card" product type existed. It keeps working as it is; new store credit products should use the product type instead.', 'relywp-store-credit-wallet' ); ?></span>
			</p>
			<?php
			woocommerce_wp_checkbox( array(
				'id'          => '_sscp_giftcard_legacy_enabled',
				'label'       => __( 'Store credit product', 'relywp-store-credit-wallet' ),
				'value'       => 'yes',
				'description' => __( 'Sell this product as store credit / a gift card. Untick to make it an ordinary product again.', 'relywp-store-credit-wallet' ),
			) );
			?>
		</div>
		<div class="options_group sscp-giftcard-legacy-options">
			<?php
			woocommerce_wp_select( array(
				'id'      => '_sscp_giftcard_legacy_mode',
				'label'   => __( 'Credit amount', 'relywp-store-credit-wallet' ),
				'value'   => $mode,
				'options' => array(
					'price' => __( 'Equal to the price paid', 'relywp-store-credit-wallet' ),
					'fixed' => __( 'A fixed credit amount', 'relywp-store-credit-wallet' ),
				),
			) );

			woocommerce_wp_text_input( array(
				'id'            => '_sscp_giftcard_legacy_amount',
				'label'         => sprintf(
					/* translators: %s: currency symbol */
					__( 'Fixed credit amount (%s)', 'relywp-store-credit-wallet' ),
					$symbol
				),
				'value'         => get_post_meta( $post->ID, '_sscp_giftcard_amount', true ),
				'data_type'     => 'price',
				'wrapper_class' => 'sscp-giftcard-legacy-field-fixed',
				'desc_tip'      => true,
				'description'   => __( 'The credit granted per item, regardless of the price paid.', 'relywp-store-credit-wallet' ),
			) );

			woocommerce_wp_select( array(
				'id'          => '_sscp_giftcard_legacy_delivery',
				'label'       => __( 'Deliver as', 'relywp-store-credit-wallet' ),
				'value'       => get_post_meta( $post->ID, '_sscp_giftcard_delivery', true ),
				'options'     => array(
					'default' => __( 'Use global default', 'relywp-store-credit-wallet' ),
					'account' => __( 'Account balance', 'relywp-store-credit-wallet' ),
					'voucher' => __( 'Credit voucher', 'relywp-store-credit-wallet' ),
				),
				'desc_tip'    => true,
				'description' => __( 'How the credit is delivered when the buyer keeps it. Gifts sent to a recipient are always delivered as a voucher.', 'relywp-store-credit-wallet' ),
			) );
			?>
		</div>
	</div>
	<?php
}
add_action( 'woocommerce_product_data_panels', 'sscp_giftcard_legacy_product_data_panel' );

/**
 * Save the store credit product fields.
 *
 * @param WC_Product $product Product being saved.
 */
function sscp_giftcard_save_product_fields( $product ) {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product editor nonce before this hook runs.

	if ( $product->is_type( sscp_giftcard_product_type() ) ) {
		// Store credit is always digital.
		$product->set_virtual( true );
		$product->update_meta_data( '_sscp_is_giftcard', 'yes' );

		// The mode select is always present when our panel was rendered; use it to
		// detect our form so programmatic saves don't clear the meta.
		if ( ! isset( $_POST['_sscp_giftcard_amount_mode'] ) ) {
			return;
		}

		$mode = sanitize_key( wp_unslash( $_POST['_sscp_giftcard_amount_mode'] ) );
		if ( ! in_array( $mode, sscp_giftcard_amount_modes(), true ) ) {
			$mode = 'custom';
		}
		$product->update_meta_data( '_sscp_giftcard_amount_mode', $mode );

		$amount = isset( $_POST['_sscp_giftcard_amount'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['_sscp_giftcard_amount'] ) ) ) : '';
		$product->update_meta_data( '_sscp_giftcard_amount', $amount );

		$min = isset( $_POST['_sscp_giftcard_min'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['_sscp_giftcard_min'] ) ) ) : '';
		$product->update_meta_data( '_sscp_giftcard_min', $min );

		$max = isset( $_POST['_sscp_giftcard_max'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['_sscp_giftcard_max'] ) ) ) : '';
		$product->update_meta_data( '_sscp_giftcard_max', $max );

		$presets = isset( $_POST['_sscp_giftcard_presets'] ) ? sscp_giftcard_parse_presets( sanitize_text_field( wp_unslash( $_POST['_sscp_giftcard_presets'] ) ) ) : array();
		$product->update_meta_data( '_sscp_giftcard_presets', implode( ', ', array_map( 'sscp_format_amount_input', $presets ) ) );

		$delivery = isset( $_POST['_sscp_giftcard_delivery'] ) ? sanitize_key( wp_unslash( $_POST['_sscp_giftcard_delivery'] ) ) : 'default';
		if ( ! in_array( $delivery, array( 'default', 'account', 'voucher' ), true ) ) {
			$delivery = 'default';
		}
		$product->update_meta_data( '_sscp_giftcard_delivery', $delivery );

		$product->update_meta_data( '_sscp_giftcard_image_enabled', isset( $_POST['_sscp_giftcard_image_enabled'] ) ? 'yes' : 'no' );

		if ( isset( $_POST['_sscp_giftcard_image'] ) && is_array( $_POST['_sscp_giftcard_image'] ) ) {
			// Unchecked boxes are not posted; normalise() treats missing keys as
			// "use the default", so pin them to off explicitly first.
			$raw              = wp_unslash( $_POST['_sscp_giftcard_image'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised field-by-field in sscp_giftcard_normalize_image_settings().
			$raw['showTitle'] = empty( $raw['showTitle'] ) ? 0 : 1;
			$raw['showStore'] = empty( $raw['showStore'] ) ? 0 : 1;
			$product->update_meta_data( '_sscp_giftcard_image', sscp_giftcard_normalize_image_settings( $raw ) );
		}

		return;
	}

	// Legacy (pre-type) store credit product: the old fields, namespaced.
	if ( isset( $_POST['_sscp_giftcard_legacy'] ) ) {
		$is = isset( $_POST['_sscp_giftcard_legacy_enabled'] ) ? 'yes' : 'no';
		$product->update_meta_data( '_sscp_is_giftcard', $is );

		$mode = isset( $_POST['_sscp_giftcard_legacy_mode'] ) ? sanitize_key( wp_unslash( $_POST['_sscp_giftcard_legacy_mode'] ) ) : 'price';
		$product->update_meta_data( '_sscp_giftcard_amount_mode', in_array( $mode, array( 'price', 'fixed' ), true ) ? $mode : 'price' );

		$amount = isset( $_POST['_sscp_giftcard_legacy_amount'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['_sscp_giftcard_legacy_amount'] ) ) ) : '';
		$product->update_meta_data( '_sscp_giftcard_amount', $amount );

		$delivery = isset( $_POST['_sscp_giftcard_legacy_delivery'] ) ? sanitize_key( wp_unslash( $_POST['_sscp_giftcard_legacy_delivery'] ) ) : 'default';
		if ( ! in_array( $delivery, array( 'default', 'account', 'voucher' ), true ) ) {
			$delivery = 'default';
		}
		$product->update_meta_data( '_sscp_giftcard_delivery', $delivery );

		return;
	}

	// The product was switched away from the store credit type: it is an ordinary
	// product now, so drop the flag that would keep awarding credit.
	if ( 'yes' === $product->get_meta( '_sscp_is_giftcard' ) ) {
		$product->update_meta_data( '_sscp_is_giftcard', 'no' );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing
}
add_action( 'woocommerce_admin_process_product_object', 'sscp_giftcard_save_product_fields' );

/**
 * Enqueue the product-editor script, builder styles and tab icon on the product
 * edit screen.
 *
 * @param string $hook Current admin hook suffix.
 */
function sscp_giftcard_admin_assets( $hook ) {
	if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
		return;
	}

	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'product' !== $screen->post_type ) {
		return;
	}

	// Stores that don't sell store credit products don't need the editor; a
	// product that already is one still gets it, so it stays editable.
	if ( ! sscp_giftcard_editor_enabled() ) {
		return;
	}

	// The image builder uses the colour picker and the media library.
	wp_enqueue_style( 'wp-color-picker' );
	wp_enqueue_script( 'wp-color-picker' );
	wp_enqueue_media();

	wp_enqueue_style( 'sscp-admin-card-builder', SSCP_PLUGIN_URL . 'assets/css/admin-card-builder.css', array(), SSCP_VERSION );

	wp_enqueue_script( 'sscp-voucher-card', SSCP_PLUGIN_URL . 'assets/js/voucher-card.js', array(), SSCP_VERSION, true );
	wp_enqueue_script(
		'sscp-admin-giftcard-product',
		SSCP_PLUGIN_URL . 'assets/js/admin-giftcard-product.js',
		array( 'jquery', 'wp-color-picker', 'sscp-voucher-card' ),
		SSCP_VERSION,
		true
	);

	wp_localize_script( 'sscp-admin-giftcard-product', 'sscpGiftcardAdmin', array(
		'type'         => sscp_giftcard_product_type(),
		'storeName'    => get_bloginfo( 'name' ),
		'currency'     => sscp_giftcard_currency_js_config(),
		'sampleAmount' => 25,
		'i18n'         => array(
			'selectImage' => __( 'Select or upload an image', 'relywp-store-credit-wallet' ),
			'useImage'    => __( 'Use this image', 'relywp-store-credit-wallet' ),
		),
	) );

	// Give the product-data tab a dashicon.
	if ( wp_style_is( 'woocommerce_admin_styles', 'enqueued' ) || wp_style_is( 'woocommerce_admin_styles', 'registered' ) ) {
		wp_add_inline_style(
			'woocommerce_admin_styles',
			'#woocommerce-product-data ul.wc-tabs li.sscp_giftcard_options a::before{content:"\\f18e";font-family:dashicons;}'
		);
	}
}
add_action( 'admin_enqueue_scripts', 'sscp_giftcard_admin_assets' );

/**
 * AJAX: create a store credit product from the settings-page quick generator.
 *
 * Builds a store credit product pre-configured from the form and saves it as
 * a draft, then returns its edit link so the merchant can finish it
 * (description, image) and publish.
 */
function sscp_ajax_create_giftcard_product() {
	check_ajax_referer( 'sscp_admin_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_products' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to create products.', 'relywp-store-credit-wallet' ) ) );
	}

	sscp_giftcard_load_product_class();
	if ( ! class_exists( 'WC_Product_SSCP_Giftcard' ) ) {
		wp_send_json_error( array( 'message' => __( 'WooCommerce must be active to create products.', 'relywp-store-credit-wallet' ) ) );
	}

	$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
	if ( '' === $name ) {
		$name = __( 'Gift Card', 'relywp-store-credit-wallet' );
	}

	$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'custom';
	if ( ! in_array( $mode, sscp_giftcard_amount_modes(), true ) ) {
		$mode = 'custom';
	}

	$price   = isset( $_POST['price'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['price'] ) ) ) : '';
	$amount  = isset( $_POST['amount'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['amount'] ) ) ) : '';
	$min     = isset( $_POST['min'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['min'] ) ) ) : '';
	$max     = isset( $_POST['max'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['max'] ) ) ) : '';
	$presets = isset( $_POST['presets'] ) ? sscp_giftcard_parse_presets( sanitize_text_field( wp_unslash( $_POST['presets'] ) ) ) : array();
	$image   = ! empty( $_POST['image'] );

	$delivery = isset( $_POST['delivery'] ) ? sanitize_key( wp_unslash( $_POST['delivery'] ) ) : 'default';
	if ( ! in_array( $delivery, array( 'default', 'account', 'voucher' ), true ) ) {
		$delivery = 'default';
	}

	// Per-mode validation: price/fixed need something to charge, custom needs a
	// sane range, preset needs denominations. Everything else falls back to a
	// usable default.
	if ( ( 'price' === $mode || 'fixed' === $mode ) && ( '' === $price || (float) $price <= 0 ) ) {
		wp_send_json_error( array( 'message' => __( 'Please enter a price greater than zero.', 'relywp-store-credit-wallet' ) ) );
	}
	if ( 'fixed' === $mode && ( '' === $amount || (float) $amount <= 0 ) ) {
		wp_send_json_error( array( 'message' => __( 'Please enter the credit amount this product grants.', 'relywp-store-credit-wallet' ) ) );
	}
	if ( 'custom' === $mode && '' !== $min && '' !== $max && (float) $max > 0 && (float) $min > (float) $max ) {
		wp_send_json_error( array( 'message' => __( 'The minimum amount cannot be greater than the maximum.', 'relywp-store-credit-wallet' ) ) );
	}
	if ( 'preset' === $mode && empty( $presets ) ) {
		wp_send_json_error( array( 'message' => __( 'Please enter at least one denomination, e.g. 25, 50, 100.', 'relywp-store-credit-wallet' ) ) );
	}

	$product = new WC_Product_SSCP_Giftcard();
	$product->set_name( $name );
	$product->set_status( 'draft' );
	$product->set_virtual( true );
	$product->set_catalog_visibility( 'visible' );

	if ( ( 'price' === $mode || 'fixed' === $mode ) && '' !== $price ) {
		$product->set_regular_price( $price );
	}

	$product->update_meta_data( '_sscp_is_giftcard', 'yes' );
	$product->update_meta_data( '_sscp_giftcard_amount_mode', $mode );
	$product->update_meta_data( '_sscp_giftcard_amount', ( 'fixed' === $mode ) ? $amount : '' );
	$product->update_meta_data( '_sscp_giftcard_min', ( 'custom' === $mode ) ? $min : '' );
	$product->update_meta_data( '_sscp_giftcard_max', ( 'custom' === $mode ) ? $max : '' );
	$product->update_meta_data( '_sscp_giftcard_presets', ( 'preset' === $mode ) ? implode( ', ', array_map( 'sscp_format_amount_input', $presets ) ) : '' );
	$product->update_meta_data( '_sscp_giftcard_delivery', $delivery );
	$product->update_meta_data( '_sscp_giftcard_image_enabled', $image ? 'yes' : 'no' );
	// Start from the voucher gift-card design so the two match.
	$product->update_meta_data( '_sscp_giftcard_image', sscp_giftcard_image_defaults() );

	$product_id = $product->save();

	if ( ! $product_id ) {
		wp_send_json_error( array( 'message' => __( 'The product could not be created. Please try again.', 'relywp-store-credit-wallet' ) ) );
	}

	$message = $image
		/* translators: %s: product name */
		? __( '"%s" was created as a draft with a dynamic gift-card image. Add a description, then publish it when you are ready.', 'relywp-store-credit-wallet' )
		/* translators: %s: product name */
		: __( '"%s" was created as a draft. Add an image and description, then publish it when you are ready.', 'relywp-store-credit-wallet' );

	wp_send_json_success( array(
		'message'   => sprintf( $message, $name ),
		'editUrl'   => get_edit_post_link( $product_id, 'raw' ),
		'editLabel' => __( 'Edit product', 'relywp-store-credit-wallet' ),
	) );
}
add_action( 'wp_ajax_sscp_create_giftcard_product', 'sscp_ajax_create_giftcard_product' );
