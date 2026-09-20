<?php
/**
 * The "Store Credit / Gift Card" WooCommerce product type.
 *
 * A dedicated product type (rather than a flag on a simple product) so the
 * product editor can show only the tabs and settings that matter for selling
 * store credit, and so the type can be picked out in product lists, filters and
 * the REST API. Behaviour-wise it is a virtual simple product: one line, one
 * price (or a customer-chosen amount), no shipping.
 *
 * Loaded once WooCommerce is available - see sscp_giftcard_load_product_class().
 *
 * @package RelyWP Store Credit for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'WC_Product_Simple' ) && ! class_exists( 'WC_Product_SSCP_Giftcard' ) ) {

	/**
	 * Store credit product.
	 */
	class WC_Product_SSCP_Giftcard extends WC_Product_Simple {

		/**
		 * Product type slug.
		 *
		 * @return string
		 */
		public function get_type() {
			return 'sscp_giftcard';
		}

		/**
		 * Store credit is always delivered digitally, so the product is always
		 * virtual regardless of what is stored - this keeps shipping out of the
		 * cart even for products created before the type existed.
		 *
		 * @param string $context view|edit.
		 * @return bool
		 */
		public function get_virtual( $context = 'view' ) {
			return true;
		}
	}
}
