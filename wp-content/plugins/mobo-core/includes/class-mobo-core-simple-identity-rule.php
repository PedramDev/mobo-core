<?php
/**
 * 10.34.79: one shared identity rule for leftover variations of Simple products.
 *
 * While a product is Simple, its own identity outranks every child variation
 * post: the Custom simple_variant_guid and the (portal_product_id,
 * simple_portal_variant_id) pair, or the same values still present in the
 * parent's legacy postmeta before the terminal identity fence. A child of a
 * Simple product therefore never owns that identity: it never gets a
 * wp_mobo_variants row for it, the identity proof / re-probe / backfill report
 * the Simple parent as the owner, and the child is never sold under it.
 *
 * "Simple" means the parent's raw WooCommerce product_type term is not
 * "variable" (WooCommerce treats a product without a term as Simple). The Source
 * may switch a product Variable <-> Simple any number of times. The normal sync
 * path handles both directions: Variable -> Simple quarantines the owned
 * children first and only then writes the parent's simple identity;
 * Simple -> Variable flips the WooCommerce type first (to_variable) and clears
 * the parent's simple identity. From that moment this rule no longer applies and
 * the children (or newly created variations) bind by their variant GUIDs and
 * portal ids exactly as before.
 *
 * Portal ids are only ever compared as the (portal_product_id,
 * portal_variant_id) pair; a portal variant id alone is not unique.
 *
 * Read-only. A null result means a read error: callers fail closed.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class Mobo_Core_Simple_Identity_Rule {

	/** @var array<int,string> Storefront-only request cache of raw product types. */
	private static $type_cache = array();

	/** @return string[] */
	public static function variant_guid_keys() {
		return array( 'variant_guid', 'mobo_variant_guid', '_mobo_variant_guid' );
	}

	/** @return string[] */
	public static function portal_variant_id_keys() {
		return array( 'portal_variant_id', 'mobo_portal_variant_id', '_mobo_portal_variant_id', 'PortalVariantId' );
	}

	/** @return string[] */
	public static function portal_product_id_keys() {
		return array( 'portal_product_id', 'mobo_portal_product_id', '_mobo_portal_product_id', 'PortalProductId' );
	}

	/** @return void */
	public static function reset_request_cache() {
		self::$type_cache = array();
	}

	/**
	 * Raw WooCommerce product type from the product_type term (no object cache).
	 *
	 * @param int  $product_id Product id.
	 * @param bool $cached     Storefront callers may reuse the answer within the request.
	 * @return string|null 'variable', another slug, '' (no term: WooCommerce Simple), null on a read error.
	 */
	public static function raw_product_type( $product_id, $cached = false ) {
		global $wpdb;
		$product_id = absint( $product_id );
		if ( $product_id <= 0 || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return null;
		}
		if ( $cached && isset( self::$type_cache[ $product_id ] ) ) {
			return self::$type_cache[ $product_id ];
		}
		$relationships = isset( $wpdb->term_relationships ) ? $wpdb->term_relationships : $wpdb->prefix . 'term_relationships';
		$taxonomy      = isset( $wpdb->term_taxonomy ) ? $wpdb->term_taxonomy : $wpdb->prefix . 'term_taxonomy';
		$terms         = isset( $wpdb->terms ) ? $wpdb->terms : $wpdb->prefix . 'terms';
		$wpdb->last_error = '';
		$slugs = $wpdb->get_col( $wpdb->prepare(
			"SELECT t.slug FROM {$relationships} tr INNER JOIN {$taxonomy} tt ON tt.term_taxonomy_id=tr.term_taxonomy_id INNER JOIN {$terms} t ON t.term_id=tt.term_id WHERE tr.object_id=%d AND tt.taxonomy='product_type'",
			$product_id
		) );
		if ( '' !== (string) $wpdb->last_error || ! is_array( $slugs ) ) {
			return null;
		}
		$slugs = array_values( array_filter( array_map( 'sanitize_key', array_map( 'strval', $slugs ) ) ) );
		$type  = in_array( 'variable', $slugs, true ) ? 'variable' : ( empty( $slugs ) ? '' : (string) $slugs[0] );
		if ( $cached ) {
			self::$type_cache[ $product_id ] = $type;
		}
		return $type;
	}

	/**
	 * Whether a product post is currently Simple (not Variable) in WooCommerce.
	 *
	 * @param int  $product_id Product id.
	 * @param bool $cached     Storefront request cache.
	 * @return bool|null Null on a read error.
	 */
	public static function is_simple_product( $product_id, $cached = false ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 || 'product' !== get_post_type( $product_id ) ) {
			return false;
		}
		$type = self::raw_product_type( $product_id, $cached );
		if ( null === $type ) {
			return null;
		}
		return 'variable' !== $type;
	}

	/**
	 * The parent's own simple identity from Custom Storage (current Connection)
	 * and, when requested, from its legacy postmeta.
	 *
	 * @param int       $product_id Parent product id.
	 * @param bool|null $legacy     true: also legacy postmeta; false: Custom only;
	 *                              null: legacy only while the identity fence is not active.
	 * @return array{guids:string[],portal_product_ids:int[],portal_variant_ids:int[]}|null
	 */
	public static function parent_simple_identity( $product_id, $legacy = null ) {
		global $wpdb;
		$product_id = absint( $product_id );
		$out = array( 'guids' => array(), 'portal_product_ids' => array(), 'portal_variant_ids' => array() );
		if ( $product_id <= 0 ) {
			return $out;
		}
		if ( class_exists( 'Mobo_Core_Product_State_Repository' ) && class_exists( 'Mobo_Core_Storage_Schema' ) && Mobo_Core_Storage_Schema::is_ready() ) {
			$wpdb->last_error = '';
			$row = ( new Mobo_Core_Product_State_Repository() )->get_by_woo_product_id( $product_id );
			if ( '' !== (string) $wpdb->last_error ) {
				return null;
			}
			if ( is_array( $row ) ) {
				self::add_guid( $out['guids'], $row['simple_variant_guid'] ?? '' );
				self::add_id( $out['portal_product_ids'], $row['portal_product_id'] ?? 0 );
				self::add_id( $out['portal_variant_ids'], $row['simple_portal_variant_id'] ?? 0 );
			}
		}
		if ( null === $legacy ) {
			$legacy = ! ( class_exists( 'Mobo_Core_Storage_Identity_Meta_Retirement' ) && Mobo_Core_Storage_Identity_Meta_Retirement::is_fenced() );
		}
		if ( $legacy ) {
			$rows = self::raw_identity_rows( $product_id );
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $row ) {
				$key = (string) ( $row['meta_key'] ?? '' );
				$value = $row['meta_value'] ?? '';
				if ( in_array( $key, self::variant_guid_keys(), true ) ) {
					self::add_guid( $out['guids'], $value );
				} elseif ( in_array( $key, self::portal_product_id_keys(), true ) ) {
					self::add_id( $out['portal_product_ids'], $value );
				} elseif ( in_array( $key, self::portal_variant_id_keys(), true ) ) {
					self::add_id( $out['portal_variant_ids'], $value );
				}
			}
		}
		return $out;
	}

	/**
	 * Pure (unit tested): does the parent's simple identity claim this child
	 * identity? GUIDs compare case-insensitively; portal ids only as the
	 * (portal_product_id, portal_variant_id) pair. A child's own portal product id
	 * of 0 means "the parent's" (a variation belongs to its parent product).
	 *
	 * @param array  $simple            parent_simple_identity() result.
	 * @param string $variant_guid      Child variant GUID ('' = none).
	 * @param int    $portal_variant_id Child portal variant id (0 = none).
	 * @param int    $portal_product_id Child's own portal product id (0 = parent's).
	 * @return bool
	 */
	public static function identity_claims( $simple, $variant_guid, $portal_variant_id = 0, $portal_product_id = 0 ) {
		if ( ! is_array( $simple ) ) {
			return false;
		}
		$guid = strtolower( trim( (string) $variant_guid ) );
		if ( '' !== $guid && in_array( $guid, (array) ( $simple['guids'] ?? array() ), true ) ) {
			return true;
		}
		$portal_variant_id = absint( $portal_variant_id );
		$portal_product_id = absint( $portal_product_id );
		$parent_products   = array_map( 'absint', (array) ( $simple['portal_product_ids'] ?? array() ) );
		$parent_variants   = array_map( 'absint', (array) ( $simple['portal_variant_ids'] ?? array() ) );
		if ( $portal_variant_id <= 0 || empty( $parent_products ) || ! in_array( $portal_variant_id, $parent_variants, true ) ) {
			return false;
		}
		return $portal_product_id <= 0 || in_array( $portal_product_id, $parent_products, true );
	}

	/**
	 * The Simple parent that owns a child variation's identity claim.
	 *
	 * @param int       $variation_id      Child variation id.
	 * @param string    $variant_guid      Claimed variant GUID ('' = none).
	 * @param int       $portal_variant_id Claimed portal variant id (0 = none).
	 * @param int       $portal_product_id Child's own portal product id (0 = parent's).
	 * @param int       $parent_id         Parent id (0 = read post_parent).
	 * @param bool|null $legacy            See parent_simple_identity().
	 * @return int|null Parent id when the claim must yield to the Simple parent, 0 when the rule does not apply, null on a read error.
	 */
	public static function simple_owner_of_child( $variation_id, $variant_guid, $portal_variant_id = 0, $portal_product_id = 0, $parent_id = 0, $legacy = null ) {
		$variation_id = absint( $variation_id );
		$parent_id    = absint( $parent_id );
		if ( $parent_id <= 0 && $variation_id > 0 ) {
			if ( 'product_variation' !== get_post_type( $variation_id ) ) {
				return 0;
			}
			$parent_id = absint( wp_get_post_parent_id( $variation_id ) );
		}
		if ( $parent_id <= 0 || $parent_id === $variation_id ) {
			return 0;
		}
		$simple = self::parent_simple_identity( $parent_id, $legacy );
		if ( null === $simple ) {
			return null;
		}
		if ( ! self::identity_claims( $simple, $variant_guid, $portal_variant_id, $portal_product_id ) ) {
			return 0;
		}
		/* Only now ask for the (uncached) raw type: Variable parents never get here
		 * in normal operation because their simple identity is cleared. */
		$is_simple = self::is_simple_product( $parent_id, false );
		if ( null === $is_simple ) {
			return null;
		}
		return $is_simple ? $parent_id : 0;
	}

	/**
	 * Storefront / checkout: a variation whose parent is a Simple Mobo product with
	 * its own simple identity (a leftover of an older Variable shape). Such a child
	 * is never sold: not purchasable, and its order line resolves no Source variant.
	 * A read error answers false (the ordinary checkout identity checks still hold).
	 *
	 * @param int $variation_id Variation id.
	 * @return bool
	 */
	public static function is_leftover_child_of_simple( $variation_id ) {
		global $wpdb;
		$variation_id = absint( $variation_id );
		if ( $variation_id <= 0 || 'product_variation' !== get_post_type( $variation_id ) ) {
			return false;
		}
		$parent_id = absint( wp_get_post_parent_id( $variation_id ) );
		if ( $parent_id <= 0 || ! class_exists( 'Mobo_Core_Product_State_Repository' ) || ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready() ) {
			return false;
		}
		$wpdb->last_error = '';
		$row = ( new Mobo_Core_Product_State_Repository() )->get_by_woo_product_id( $parent_id );
		if ( '' !== (string) $wpdb->last_error || ! is_array( $row ) ) {
			return false;
		}
		$has_simple = '' !== trim( (string) ( $row['simple_variant_guid'] ?? '' ) ) || absint( $row['simple_portal_variant_id'] ?? 0 ) > 0;
		if ( ! $has_simple ) {
			return false;
		}
		return true === self::is_simple_product( $parent_id, true );
	}

	/**
	 * Raw identity postmeta rows of one object (bypasses every read filter).
	 *
	 * @param int $post_id Post id.
	 * @return array<int,array{meta_key:string,meta_value:string}>|null
	 */
	public static function raw_identity_rows( $post_id ) {
		global $wpdb;
		$post_id = absint( $post_id );
		if ( $post_id <= 0 ) {
			return array();
		}
		$keys = array_merge( self::variant_guid_keys(), self::portal_variant_id_keys(), self::portal_product_id_keys(), array( 'product_guid' ) );
		$ph   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$wpdb->last_error = '';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN ({$ph}) ORDER BY meta_id ASC", array_merge( array( $post_id ), $keys ) ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}
		return $rows;
	}

	/** @return void */
	private static function add_guid( array &$list, $value ) {
		$value = strtolower( trim( sanitize_text_field( (string) $value ) ) );
		if ( '' !== $value && class_exists( 'Mobo_Core_Remote_Identity_Policy' ) && Mobo_Core_Remote_Identity_Policy::is_valid( $value ) && ! in_array( $value, $list, true ) ) {
			$list[] = $value;
		}
	}

	/** @return void */
	private static function add_id( array &$list, $value ) {
		$raw = trim( (string) $value );
		if ( '' === $raw || ! preg_match( '/^[0-9]+$/', $raw ) ) {
			return;
		}
		$id = absint( $raw );
		if ( $id > 0 && ! in_array( $id, $list, true ) ) {
			$list[] = $id;
		}
	}
}
