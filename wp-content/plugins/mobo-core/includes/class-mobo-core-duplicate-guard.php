<?php
/**
 * WooCommerce "Duplicate" must not copy the Source identity (batch E).
 *
 * WooCommerce's Duplicate action copies every meta key, so the copy (and its
 * variations) carried the same product_guid / variant_guid / Portal ids as the
 * original: one GUID on several products, «هشدار محصول تکراری», and the wrong
 * product hidden later. The copy is the merchant's own new product.
 *
 * PHP 7.4 compatible.
 *
 * @package MoboCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Duplicate_Guard {

	const IDENTITY_META = array(
		'product_guid', 'variant_guid', 'mobo_variant_guid', '_mobo_variant_guid',
		'portal_product_id', 'mobo_portal_product_id', '_mobo_portal_product_id', 'PortalProductId',
		'portal_variant_id', 'mobo_portal_variant_id', '_mobo_portal_variant_id', 'PortalVariantId',
		'_mobo_external_variant_id', '_mobo_simple_variant_mapped',
		/* Sale holds of the ORIGINAL (backfill exclusion, migration quarantine):
		 * copied, they would hold the merchant's new product forever and send its
		 * orders to manual review. */
		'_mobo_backfill_excluded_hold',
		'_mobo_quarantine_sale_blocked', '_mobo_quarantine_prev_visibility', '_mobo_quarantine_released',
	);

	/** @return void */
	public static function init() {
		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'woocommerce_duplicate_product_exclude_meta', array( __CLASS__, 'exclude_identity_meta' ), 10, 2 );
		}
	}

	/**
	 * @param array $exclude Meta keys WooCommerce will not copy.
	 * @param array $existing_meta_keys Keys present on the source object.
	 * @return array
	 */
	public static function exclude_identity_meta( $exclude, $existing_meta_keys = array() ) {
		$exclude = is_array( $exclude ) ? $exclude : array();
		return array_values( array_unique( array_merge( $exclude, self::IDENTITY_META ) ) );
	}
}
