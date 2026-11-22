<?php
/**
 * WPML / Polylang translation groups (batch E item 5).
 *
 * Multilingual plugins create one WooCommerce product per language and usually
 * copy custom fields, so every translation carries the same product_guid /
 * variant_guid. Those objects are translations, not duplicate copies: they must
 * never be treated as "identity owned by another object" (which takes copies off
 * sale). Price/stock propagation to translations is left to WooCommerce
 * Multilingual / Polylang for WooCommerce, which already synchronise them.
 *
 * Detection runs only when WPML or Polylang functions exist; otherwise every
 * method is a cheap no-op. PHP 7.4 compatible.
 *
 * @package MoboCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Translation_Groups {

	/** @var array<int,int[]> Request-local cache of translation groups. */
	private static $cache = array();

	/** Whether a supported multilingual plugin is active. @return bool */
	public static function plugin_active() {
		return function_exists( 'pll_get_post_translations' )
			|| defined( 'ICL_SITEPRESS_VERSION' )
			|| ( function_exists( 'has_filter' ) && false !== has_filter( 'wpml_element_trid' ) );
	}

	/**
	 * All post IDs in the translation group of $post_id (including itself).
	 *
	 * @param int $post_id Product or variation ID.
	 * @return int[]
	 */
	public static function translation_ids( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id <= 0 || ! self::plugin_active() ) {
			return array();
		}
		if ( isset( self::$cache[ $post_id ] ) ) {
			return self::$cache[ $post_id ];
		}
		$ids = array();
		if ( function_exists( 'pll_get_post_translations' ) ) {
			$translations = pll_get_post_translations( $post_id );
			foreach ( is_array( $translations ) ? $translations : array() as $id ) {
				$ids[] = absint( $id );
			}
		}
		if ( empty( $ids ) && function_exists( 'apply_filters' ) && function_exists( 'get_post_type' ) ) {
			$type = 'post_' . sanitize_key( (string) get_post_type( $post_id ) );
			$trid = apply_filters( 'wpml_element_trid', null, $post_id, $type );
			if ( ! empty( $trid ) ) {
				$translations = apply_filters( 'wpml_get_element_translations', null, $trid, $type );
				foreach ( is_array( $translations ) ? $translations : array() as $row ) {
					$id = is_object( $row ) && isset( $row->element_id ) ? $row->element_id : ( is_array( $row ) && isset( $row['element_id'] ) ? $row['element_id'] : 0 );
					$ids[] = absint( $id );
				}
			}
		}
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( ! empty( $ids ) && ! in_array( $post_id, $ids, true ) ) {
			$ids[] = $post_id;
		}
		self::$cache[ $post_id ] = $ids;
		return $ids;
	}

	/**
	 * Whether two distinct objects are translations of each other. Variations are
	 * also translations when their parents are (Polylang for WooCommerce links
	 * variations through the parent product).
	 *
	 * @param int $a Post ID.
	 * @param int $b Post ID.
	 * @return bool
	 */
	public static function are_translations( $a, $b ) {
		$a = absint( $a );
		$b = absint( $b );
		if ( $a <= 0 || $b <= 0 || $a === $b || ! self::plugin_active() ) {
			return false;
		}
		if ( in_array( $b, self::translation_ids( $a ), true ) ) {
			return true;
		}
		if ( function_exists( 'get_post_type' ) && function_exists( 'wp_get_post_parent_id' )
			&& 'product_variation' === get_post_type( $a ) && 'product_variation' === get_post_type( $b ) ) {
			$pa = absint( wp_get_post_parent_id( $a ) );
			$pb = absint( wp_get_post_parent_id( $b ) );
			return $pa > 0 && $pb > 0 && $pa !== $pb && in_array( $pb, self::translation_ids( $pa ), true );
		}
		return false;
	}

	/** Test hook: forget the request-local cache. @return void */
	public static function reset_cache() {
		self::$cache = array();
	}
}
