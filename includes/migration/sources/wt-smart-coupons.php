<?php
/**
 * Migration source: WebToffee Smart Coupons (free + Pro) and WebToffee Gift Cards store credit.
 *
 * Verified against wt-smart-coupons-for-woocommerce 2.3.2 and wt-gift-cards-woocommerce on
 * WordPress.org (public/class-wt-smart-coupon-public.php, common/class-wbte-woocommerce-gift-cards-free-common.php,
 * public/modules/gift_card/gift_card.php, common/classes/class-wbte-gc-store-credit-apply-free.php):
 *   - Store credit is a `shop_coupon` with discount_type `store_credit`, restricted to the
 *     customer via `customer_email`, with the remaining value in `coupon_amount`.
 *   - Coupons auto-generated at purchase time carry `wt_auto_generated_store_credit_coupon` or
 *     `_wt_gc_auto_generated_store_credit_coupon` and are only valid once
 *     `_wt_smart_coupon_credit_activated` is set (on order completion). Unactivated ones are skipped.
 *   - The My Account listing in both plugins queries exactly these keys.
 *
 * The same discount type is used by Kestrel's "WooCommerce Store Credit"; if both plugin
 * families are active the two sources list the same coupons, so only run one of them.
 *
 * @package RelyWP Store Credit for WooCommerce
 * @link https://wordpress.org/plugins/wt-smart-coupons-for-woocommerce/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Source definition.
 *
 * @return array
 */
function sscp_migration_source_wt_smart_coupons() {
	return array(
		'label'              => __( 'WebToffee Smart Coupons / Gift Cards – Store Credit', 'relywp-store-credit-wallet' ),
		'kind'               => 'coupons',
		'plugin_files'       => array(
			'wt-smart-coupons-for-woocommerce/wt-smart-coupon.php',
			'wt-smart-coupon-pro/wt-smart-coupon-pro.php',
			'wt-gift-cards-woocommerce/wt-gift-cards-woocommerce.php',
			'wt-woocommerce-gift-cards/wt-woocommerce-gift-cards.php',
		),
		'is_active_callback' => function () {
			return class_exists( 'Wt_Smart_Coupon' ) || defined( 'WEBTOFFEE_SMARTCOUPON_VERSION' ) || class_exists( 'Wbte_Woocommerce_Gift_Cards_Free' ) || class_exists( 'Wbte_Woocommerce_Gift_Cards' );
		},
		'link'               => 'https://wordpress.org/plugins/wt-smart-coupons-for-woocommerce/',
		'description'        => __( 'WebToffee’s Smart Coupons and Gift Cards plugins issue store credit as individual coupon codes assigned to a customer’s email address. Each code carries its own remaining value and expiry date.', 'relywp-store-credit-wallet' ),
		'supports'           => array( 'balance', 'vouchers' ),
		'items_callback'     => 'sscp_migrate_wt_smart_coupons_get_items',
		'preview_callback'   => 'sscp_migrate_wt_smart_coupons_preview',
		'how'                => array(
			__( 'Published store credit coupons are matched to customers using the email address they are restricted to, the same way the plugin’s own My Account page lists them.', 'relywp-store-credit-wallet' ),
			__( 'Import as vouchers to keep every code, its remaining value and its expiry date. Or add the remaining values together and apply the total to each customer’s account balance.', 'relywp-store-credit-wallet' ),
		),
		'notes'              => array(
			__( 'Coupons that are fully used, expired, in the trash, not yet activated (order not completed), or not restricted to a registered customer’s email are skipped.', 'relywp-store-credit-wallet' ),
			__( 'Store credit coupons bought as gift cards through WebToffee Gift Cards are included once they have been activated for the recipient.', 'relywp-store-credit-wallet' ),
			__( 'The original coupons are not edited or removed. Importing as vouchers creates new vouchers, and because the original coupon codes still exist in WooCommerce, every imported voucher receives a new code (the original code is noted on it). Customers will see their new codes under My Account.', 'relywp-store-credit-wallet' ),
			__( 'After verifying, delete or deactivate the original coupons so they cannot be used alongside the new vouchers.', 'relywp-store-credit-wallet' ),
		),
	);
}

/**
 * A user's store credit coupons.
 *
 * @param int $user_id WordPress user ID.
 * @return array
 */
function sscp_migrate_wt_smart_coupons_get_items( $user_id ) {
	return sscp_migration_get_coupon_items_by_type( $user_id, 'store_credit' );
}

/**
 * Preview totals.
 *
 * @return array
 */
function sscp_migrate_wt_smart_coupons_preview() {
	return sscp_migration_coupon_preview( 'store_credit' );
}
