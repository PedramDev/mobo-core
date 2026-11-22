<?php
/**
 * Canonical product among duplicates that share one Source GUID (batch E).
 *
 * Customers hit «هشدار محصول تکراری» with one GUID on up to five WooCommerce
 * products (WooCommerce "Duplicate", imports, old builds). The product that
 * keeps the identity must be the one the store actually sells:
 *
 *   1. published (then other live statuses, then dormant)
 *   2. has orders (wc_order_product_lookup)
 *   3. more live variations that carry a Source variant identity
 *   4. has a Product Map / Custom Storage row
 *   5. lowest ID
 *
 * Only evaluated when a conflict exists, so the cost is a handful of indexed
 * queries per duplicate group. PHP 7.4 compatible.
 *
 * @package MoboCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Canonical_Product_Policy {

	const VARIANT_GUID_KEYS = array( 'variant_guid', 'mobo_variant_guid', '_mobo_variant_guid' );

	/** @var array<int,array> Request-local rank keys. */
	private static $keys = array();

	/** @var bool|null */
	private static $order_lookup = null;

	/** Test hook: inject a rank key. @return void */
	public static function prime_rank_key( $post_id, array $key ) {
		self::$keys[ absint( $post_id ) ] = array_merge( array( 'published' => 0, 'orders' => 0, 'variations' => 0, 'row' => 0, 'id' => absint( $post_id ) ), $key );
	}

	/** Test hook. @return void */
	public static function reset_cache() {
		self::$keys         = array();
		self::$order_lookup = null;
	}

	/**
	 * Pure: compare two rank keys; negative when $a ranks higher.
	 *
	 * @param array $a Key (published, orders, variations, row, id).
	 * @param array $b Key.
	 * @return int
	 */
	public static function compare_keys( array $a, array $b ) {
		foreach ( array( 'published', 'orders', 'variations', 'row' ) as $field ) {
			$x = (int) ( $a[ $field ] ?? 0 );
			$y = (int) ( $b[ $field ] ?? 0 );
			if ( $x !== $y ) {
				return $y - $x;
			}
		}
		return (int) ( $a['id'] ?? 0 ) - (int) ( $b['id'] ?? 0 );
	}

	/**
	 * Rank key of one product.
	 *
	 * @param int $post_id Product ID.
	 * @return array
	 */
	public static function rank_key( $post_id ) {
		$post_id = absint( $post_id );
		if ( isset( self::$keys[ $post_id ] ) ) {
			return self::$keys[ $post_id ];
		}
		global $wpdb;
		$status    = function_exists( 'get_post_status' ) ? (string) get_post_status( $post_id ) : '';
		$state     = class_exists( 'Mobo_Core_Live_Owner_Policy' ) ? Mobo_Core_Live_Owner_Policy::classify( $status ) : '';
		$published = 'publish' === $status ? 2 : ( 'live' === $state ? 1 : 0 );

		$orders = 0;
		if ( self::order_lookup_available() ) {
			$orders = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}wc_order_product_lookup WHERE product_id=%d LIMIT 1", $post_id ) ) ? 1 : 0;
		}

		$in        = "'" . implode( "','", array_map( 'esc_sql', self::VARIANT_GUID_KEYS ) ) . "'";
		$custom_v  = self::custom_table( 'variants' );
		$custom_or = '' !== $custom_v ? " OR EXISTS (SELECT 1 FROM {$custom_v} cv WHERE cv.woo_variation_id=v.ID)" : '';
		$variations = absint( $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed key list and internal table name.
			"SELECT COUNT(*) FROM {$wpdb->posts} v WHERE v.post_parent=%d AND v.post_type='product_variation' AND v.post_status IN ('publish','private')
			 AND ( EXISTS (SELECT 1 FROM {$wpdb->postmeta} vm WHERE vm.post_id=v.ID AND vm.meta_key IN ({$in}) AND vm.meta_value<>''){$custom_or} )",
			$post_id
		) ) );

		$row      = 0;
		$custom_p = self::custom_table( 'products' );
		if ( '' !== $custom_p && $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$custom_p} WHERE woo_product_id=%d LIMIT 1", $post_id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
			$row = 1;
		}
		if ( ! $row && class_exists( 'Mobo_Core_Product_Map' ) && Mobo_Core_Product_Map::table_exists() ) {
			$map = Mobo_Core_Product_Map::table_name();
			$row = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$map} WHERE wp_post_id=%d AND object_type='product' LIMIT 1", $post_id ) ) ? 1 : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		}

		self::$keys[ $post_id ] = array( 'published' => $published, 'orders' => $orders, 'variations' => $variations, 'row' => $row, 'id' => $post_id );
		return self::$keys[ $post_id ];
	}

	/**
	 * Highest-ranked product of a group.
	 *
	 * @param int[] $ids Product IDs.
	 * @return int 0 for an empty group.
	 */
	public static function best( array $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}
		if ( 1 === count( $ids ) ) {
			return $ids[0];
		}
		usort( $ids, static function ( $a, $b ) {
			return self::compare_keys( self::rank_key( $a ), self::rank_key( $b ) );
		} );
		return $ids[0];
	}

	/**
	 * Whether $candidate must take an identity over from $owner: a dormant owner
	 * always yields to a live candidate; otherwise products are ranked directly
	 * and variations by their parent products.
	 *
	 * @param int $candidate Candidate product/variation.
	 * @param int $owner Current owner.
	 * @return bool
	 */
	public static function takes_over( $candidate, $owner ) {
		$candidate = absint( $candidate );
		$owner     = absint( $owner );
		if ( $candidate <= 0 || $owner <= 0 || $candidate === $owner ) {
			return false;
		}
		if ( class_exists( 'Mobo_Core_Live_Owner_Policy' ) && Mobo_Core_Live_Owner_Policy::owner_yields_to( $owner, $candidate ) ) {
			return true;
		}
		if ( ! function_exists( 'get_post_type' ) ) {
			return false;
		}
		$type = get_post_type( $candidate );
		if ( $type !== get_post_type( $owner ) ) {
			return false;
		}
		if ( 'product_variation' === $type ) {
			$cp = function_exists( 'wp_get_post_parent_id' ) ? absint( wp_get_post_parent_id( $candidate ) ) : 0;
			$op = function_exists( 'wp_get_post_parent_id' ) ? absint( wp_get_post_parent_id( $owner ) ) : 0;
			return $cp > 0 && $op > 0 && $cp !== $op && self::compare_keys( self::rank_key( $cp ), self::rank_key( $op ) ) < 0;
		}
		if ( 'product' !== $type ) {
			return false;
		}
		return self::compare_keys( self::rank_key( $candidate ), self::rank_key( $owner ) ) < 0;
	}

	/** @return bool */
	private static function order_lookup_available() {
		if ( null === self::$order_lookup ) {
			global $wpdb;
			$table = $wpdb->prefix . 'wc_order_product_lookup';
			self::$order_lookup = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}
		return self::$order_lookup;
	}

	/** @return string Custom Storage table name or '' when unavailable. */
	private static function custom_table( $name ) {
		return class_exists( 'Mobo_Core_Storage_Schema' ) && Mobo_Core_Storage_Schema::is_ready() ? (string) Mobo_Core_Storage_Schema::table_name( $name ) : '';
	}
}
