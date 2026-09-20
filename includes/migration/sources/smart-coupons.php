<?php
/**
 * Migration source: WooCommerce Smart Coupons (StoreApps) store credit.
 *
 * Store credit is a WooCommerce coupon with discount type `smart_coupon`,
 * restricted to the customer's email. The coupon amount is the remaining value.
 *
 * @package RelyWP Store Credit for WooCommerce
 * @link https://woocommerce.com/products/smart-coupons/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Source definition.
 *
 * @return array
 */
function sscp_migration_source_smart_coupons() {
	return array(
		'label'              => __( 'WooCommerce Smart Coupons – Store Credit', 'relywp-store-credit-wallet' ),
		'kind'               => 'coupons',
		'plugin_files'       => array( 'woocommerce-smart-coupons/woocommerce-smart-coupons.php' ),
		'is_active_callback' => function () {
			return class_exists( 'WC_Smart_Coupons' );
		},
		'link'               => 'https://woocommerce.com/products/smart-coupons/',
		'description'        => __( 'Smart Coupons issues store credit as individual coupon codes assigned to a customer’s email address. Each code carries its own remaining value and expiry date.', 'relywp-store-credit-wallet' ),
		'supports'           => array( 'balance', 'vouchers' ),
		'items_callback'     => 'sscp_migrate_smart_coupons_get_items',
		'preview_callback'   => 'sscp_migrate_smart_coupons_preview',
		'how'                => array(
			__( 'Published store credit coupons are matched to customers using the email address they are restricted to.', 'relywp-store-credit-wallet' ),
			__( 'Import as vouchers to keep every code, its remaining value and its expiry date. Or add the remaining values together and apply the total to each customer’s account balance.', 'relywp-store-credit-wallet' ),
		),
		'notes'              => array(
			__( 'Coupons that are fully used, expired, in the trash, or not restricted to a registered customer’s email are skipped.', 'relywp-store-credit-wallet' ),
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
function sscp_migrate_smart_coupons_get_items( $user_id ) {
	return sscp_migration_get_coupon_items_by_type( $user_id, 'smart_coupon' );
}

/**
 * Preview totals.
 *
 * @return array
 */
function sscp_migrate_smart_coupons_preview() {
	return sscp_migration_coupon_preview( 'smart_coupon' );
}
