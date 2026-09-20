<?php
/**
 * Migration source: WooCommerce Store Credit (Kestrel / Themesquad).
 *
 * Store credit is a WooCommerce coupon with discount type `store_credit`,
 * restricted to the customer's email. The coupon amount is the remaining value.
 *
 * @package RelyWP Store Credit for WooCommerce
 * @link https://woocommerce.com/products/store-credit/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Source definition.
 *
 * @return array
 */
function sscp_migration_source_wc_store_credit() {
	return array(
		'label'              => __( 'WooCommerce Store Credit', 'relywp-store-credit-wallet' ),
		'kind'               => 'coupons',
		'plugin_files'       => array( 'woocommerce-store-credit/woocommerce-store-credit.php' ),
		'is_active_callback' => function () {
			// 4.x exposes WC_Store_Credit; 5.x (Kestrel) is namespaced but keeps the legacy functions.
			return class_exists( 'WC_Store_Credit' ) || class_exists( '\\Kestrel\\Store_Credit' ) || function_exists( 'wc_store_credit_get_customer_coupons' );
		},
		'link'               => 'https://woocommerce.com/products/store-credit/',
		'description'        => __( 'WooCommerce Store Credit issues credit as individual coupon codes sent to a customer’s email address. Each code carries its own remaining value and expiry date.', 'relywp-store-credit-wallet' ),
		'supports'           => array( 'balance', 'vouchers' ),
		'items_callback'     => 'sscp_migrate_wc_store_credit_get_items',
		'preview_callback'   => 'sscp_migrate_wc_store_credit_preview',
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
function sscp_migrate_wc_store_credit_get_items( $user_id ) {
	return sscp_migration_get_coupon_items_by_type( $user_id, 'store_credit' );
}

/**
 * Preview totals.
 *
 * @return array
 */
function sscp_migrate_wc_store_credit_preview() {
	return sscp_migration_coupon_preview( 'store_credit' );
}
