<?php
/**
 * 10.34.84: the title WooCommerce gives a variation.
 *
 * On every create and update the variation data store replaces the variation's
 * name with "Parent - Value, Value" (or just the parent title), so a variation's
 * stored title never equals the Source variant title. This exposes WooCommerce's
 * own (protected) generator, filters included, so the sync can compare against
 * what WooCommerce would store.
 *
 * Only load when WooCommerce is loaded (the caller checks).
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Product_Variation_Data_Store_CPT' ) ) {
	return;
}

class Mobo_Core_Variation_Title_Probe extends WC_Product_Variation_Data_Store_CPT {

	/**
	 * Title WooCommerce would store for this variation on its next save.
	 *
	 * @param WC_Product_Variation $variation Variation.
	 * @return string
	 */
	public function title_for( $variation ) {
		return (string) $this->generate_product_title( $variation );
	}
}
