<?php
/**
 * Source product status / visibility policy.
 *
 * Owner rules (Backend contract, additive fields on ProductUpdated / UpdateVariant):
 * - A product whose Source status is not published is never CREATED on this site.
 * - An existing product that becomes draft/hidden/deleted/absent on the Source is never
 *   trashed, deleted or set to draft (SEO). Its page/URL stay, but it is hidden from the
 *   catalog and search (catalog_visibility = hidden), shown out of stock and made not
 *   purchasable. When the Source publishes it again, the previous catalog visibility is
 *   restored; stock/price come back from the normal desired-state payload.
 * - Inactive variants are out of stock / not purchasable, never deleted for that reason.
 * - "Out of stock" is PERSISTED (manage_stock=no, _stock_status=outofstock, backorders=no),
 *   not only filtered in view context, so DB queries, the product lookup table, feeds
 *   (Torob/Emalls/Google), REST and the variable parent's stock status all agree. The
 *   Source stock is remembered in META_NATURAL_* and restored on republish/reactivation.
 *   The view-context filters below stay as defense in depth.
 * - A payload WITHOUT these fields (10.33.67-era Backend) is "unknown": nothing changes.
 * - Nothing here is ever driven by an empty or failed pull: visibility only changes from an
 *   explicit field inside a concrete product payload.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Source_Visibility {

	const VISIBLE = 'visible';
	const HIDDEN  = 'hidden';
	const UNKNOWN = '';

	const META_HIDDEN          = '_mobo_source_hidden';
	const META_HIDDEN_AT       = '_mobo_source_hidden_at';
	const META_PREV_VISIBILITY = '_mobo_source_hidden_prev_visibility';
	const META_SOURCE_STATUS   = '_mobo_source_status';
	const META_INACTIVE        = '_mobo_source_inactive';

	/* Persisted out-of-stock overlay (B14). The marker means "the DB stock props are
	 * the blocked overlay"; the natural_* keys hold the Source state to restore. */
	const META_STOCK_BLOCKED   = '_mobo_source_stock_blocked';
	const META_NATURAL_MANAGE  = '_mobo_source_natural_manage_stock';
	const META_NATURAL_QTY     = '_mobo_source_natural_stock_qty';
	const META_NATURAL_STATUS  = '_mobo_source_natural_stock_status';

	/* M8: a quarantined non-canonical duplicate copy (see Mobo_Core_Quarantine_Sale_Guard)
	 * reuses the same storefront guards and persisted out-of-stock overlay. */
	const META_QUARANTINE_BLOCKED = '_mobo_quarantine_sale_blocked';

	/* R1: a product created from a ProductUpdated payload whose Variants arrive in
	 * separate UpdateVariant pages starts as a WC_Product_Simple. Until its Variant
	 * topology is applied it must never be purchasable as that Simple parent (with the
	 * lowest Variant price and the summed stock). Set only on products this plugin
	 * creates in that state; released by release_awaiting_variants(). Existing
	 * products are never flagged. */
	const META_AWAITING_VARIANTS = '_mobo_awaiting_variants';
	/** Batch A: when the product started waiting (local time; the post date is the Source publish date). */
	const META_AWAITING_VARIANTS_SINCE = '_mobo_awaiting_variants_since';

	/** @var bool */
	private static $initialized = false;

	/**
	 * Register storefront guards. Cheap: object meta is already loaded with the product.
	 *
	 * @return void
	 */
	public static function init() {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;

		add_filter( 'woocommerce_is_purchasable', array( __CLASS__, 'filter_purchasable' ), 50, 2 );
		add_filter( 'woocommerce_variation_is_purchasable', array( __CLASS__, 'filter_purchasable' ), 50, 2 );
		add_filter( 'woocommerce_product_is_in_stock', array( __CLASS__, 'filter_in_stock' ), 50, 2 );
		add_filter( 'woocommerce_product_get_stock_status', array( __CLASS__, 'filter_stock_status' ), 50, 2 );
		add_filter( 'woocommerce_product_variation_get_stock_status', array( __CLASS__, 'filter_stock_status' ), 50, 2 );
		add_filter( 'woocommerce_get_availability_text', array( __CLASS__, 'filter_availability_text' ), 50, 2 );
	}

	/**
	 * Read a payload key in camelCase / PascalCase / snake_case.
	 *
	 * @param array  $data Payload.
	 * @param string $key camelCase key.
	 * @param bool   $present Out: whether the key exists.
	 * @return mixed
	 */
	private static function payload_value( $data, $key, &$present = false ) {
		$present = false;
		if ( ! is_array( $data ) ) {
			return null;
		}
		$snake = strtolower( preg_replace( '/([a-z])([A-Z])/', '$1_$2', $key ) );
		foreach ( array( $key, ucfirst( $key ), $snake ) as $candidate ) {
			if ( array_key_exists( $candidate, $data ) ) {
				$present = true;
				return $data[ $candidate ];
			}
		}
		return null;
	}

	/**
	 * Normalize a Source status string.
	 *
	 * @param mixed $status Raw status.
	 * @return string published|draft|hidden|deleted|absent|inactive|'' (unknown).
	 */
	public static function normalize_status( $status ) {
		if ( ! is_string( $status ) ) {
			return '';
		}
		$status = strtolower( trim( $status ) );
		if ( in_array( $status, array( 'published', 'publish', 'active', 'visible' ), true ) ) {
			return 'published';
		}
		if ( in_array( $status, array( 'draft', 'hidden', 'deleted', 'absent', 'inactive' ), true ) ) {
			return $status;
		}
		return '';
	}

	/**
	 * Effective product visibility requested by a product payload.
	 *
	 * @param array $data Product payload.
	 * @return string visible|hidden|'' (unknown: field absent or unrecognized).
	 */
	public static function payload_visibility( $data ) {
		$present    = false;
		$visibility = self::payload_value( $data, 'visibility', $present );
		if ( $present && is_string( $visibility ) ) {
			$visibility = strtolower( trim( $visibility ) );
			if ( self::VISIBLE === $visibility || self::HIDDEN === $visibility ) {
				return $visibility;
			}
		}

		$status = self::normalize_status( self::payload_value( $data, 'sourceStatus', $present ) );
		if ( '' === $status ) {
			return self::UNKNOWN;
		}
		return 'published' === $status ? self::VISIBLE : self::HIDDEN;
	}

	/**
	 * Whether a product payload may CREATE a new local product.
	 * Unknown (legacy payload) keeps the historical behavior.
	 *
	 * @param array $data Product payload.
	 * @return bool
	 */
	public static function payload_allows_creation( $data ) {
		return self::HIDDEN !== self::payload_visibility( $data );
	}

	/**
	 * Parent visibility repeated on UpdateVariant pages.
	 *
	 * @param array $payload Variant page payload (already unwrapped).
	 * @return string visible|hidden|''.
	 */
	public static function variant_page_parent_visibility( $payload ) {
		$present    = false;
		$visibility = self::payload_value( $payload, 'productVisibility', $present );
		if ( $present && is_string( $visibility ) ) {
			$visibility = strtolower( trim( $visibility ) );
			if ( self::VISIBLE === $visibility || self::HIDDEN === $visibility ) {
				return $visibility;
			}
		}
		$status = self::normalize_status( self::payload_value( $payload, 'productSourceStatus', $present ) );
		if ( '' === $status ) {
			return self::UNKNOWN;
		}
		return 'published' === $status ? self::VISIBLE : self::HIDDEN;
	}

	/**
	 * Variant purchasability from a variant payload.
	 *
	 * @param array $data Variant payload.
	 * @return bool|null True/false when explicit, null when unknown.
	 */
	public static function payload_variant_purchasable( $data ) {
		$present     = false;
		$purchasable = self::payload_value( $data, 'purchasable', $present );
		if ( $present && is_bool( $purchasable ) ) {
			return $purchasable;
		}
		if ( $present && ( 0 === $purchasable || 1 === $purchasable || '0' === $purchasable || '1' === $purchasable ) ) {
			return 1 === (int) $purchasable;
		}
		$status = self::normalize_status( self::payload_value( $data, 'sourceStatus', $present ) );
		if ( '' === $status ) {
			return null;
		}
		return 'published' === $status;
	}

	/**
	 * Apply product visibility. Never trashes, deletes or changes post_status.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $visibility visible|hidden|''.
	 * @param string $source_status Optional raw source status for diagnostics.
	 * @return bool True when local state changed.
	 */
	public static function apply_to_product( $product_id, $visibility, $source_status = '' ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 || self::UNKNOWN === $visibility || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$is_hidden = '1' === (string) get_post_meta( $product_id, self::META_HIDDEN, true );

		if ( self::HIDDEN === $visibility ) {
			if ( '' !== $source_status ) {
				update_post_meta( $product_id, self::META_SOURCE_STATUS, sanitize_key( $source_status ) );
			}
			$product = wc_get_product( $product_id );
			if ( ! $product instanceof WC_Product ) {
				return false;
			}
			$changed = false;
			if ( ! $is_hidden ) {
				$current = (string) $product->get_catalog_visibility( 'edit' );
				update_post_meta( $product_id, self::META_PREV_VISIBILITY, '' !== $current ? $current : 'visible' );
				update_post_meta( $product_id, self::META_HIDDEN_AT, gmdate( 'c' ) );
				update_post_meta( $product_id, self::META_HIDDEN, '1' );
				$changed = true;
			}
			if ( 'hidden' !== (string) $product->get_catalog_visibility( 'edit' ) ) {
				$product->set_catalog_visibility( 'hidden' );
				$product->save();
				$changed = true;
			}
			/* B14: persist out of stock (product + variations) so the DB, lookup table,
			 * feeds and REST agree with the storefront. Idempotent and cheap when done. */
			if ( self::sync_persisted_stock( $product_id ) ) {
				$changed = true;
			}
			if ( $changed ) {
				self::log( 'info', 'Source product hidden on this site (kept published for SEO; out of stock, not purchasable, hidden from catalog/search).', array( 'productId' => $product_id, 'sourceStatus' => $source_status ) );
			}
			return $changed;
		}

		/* visible */
		delete_post_meta( $product_id, self::META_SOURCE_STATUS );
		if ( ! $is_hidden ) {
			return false;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product ) {
			return false;
		}
		$previous = sanitize_key( (string) get_post_meta( $product_id, self::META_PREV_VISIBILITY, true ) );
		if ( ! in_array( $previous, array( 'visible', 'catalog', 'search', 'hidden' ), true ) ) {
			$previous = 'visible';
		}
		/* Restore only what Mobo changed: if the merchant edited the visibility while the
		 * product was hidden by the Source, keep the merchant's choice. */
		if ( 'hidden' === (string) $product->get_catalog_visibility( 'edit' ) && $previous !== 'hidden' ) {
			$product->set_catalog_visibility( $previous );
			$product->save();
		}
		delete_post_meta( $product_id, self::META_HIDDEN );
		delete_post_meta( $product_id, self::META_HIDDEN_AT );
		delete_post_meta( $product_id, self::META_PREV_VISIBILITY );
		/* Restore the remembered Source stock of the product and of every variation
		 * that is not itself inactive. */
		self::sync_persisted_stock( $product_id );
		self::log( 'info', 'Source product published again; catalog visibility restored.', array( 'productId' => $product_id, 'visibility' => $previous ) );
		return true;
	}

	/**
	 * Apply variant (or single-variant simple product) purchasability flag.
	 *
	 * @param int       $post_id Variation or simple product ID.
	 * @param bool|null $purchasable Null = unknown, nothing changes.
	 * @return bool
	 */
	public static function apply_inactive_flag( $post_id, $purchasable ) {
		$post_id = absint( $post_id );
		if ( $post_id <= 0 || null === $purchasable ) {
			return false;
		}
		$is_inactive = '1' === (string) get_post_meta( $post_id, self::META_INACTIVE, true );
		if ( false === $purchasable && ! $is_inactive ) {
			update_post_meta( $post_id, self::META_INACTIVE, '1' );
			self::sync_persisted_stock( $post_id, false );
			return true;
		}
		if ( true === $purchasable && $is_inactive ) {
			delete_post_meta( $post_id, self::META_INACTIVE );
			self::sync_persisted_stock( $post_id, false );
			return true;
		}
		if ( false === $purchasable && ! self::persisted_stock_is_blocked_cheap( $post_id ) ) {
			/* Flagged inactive before 10.34.77: converge the persisted stock once. */
			self::sync_persisted_stock( $post_id, false );
		}
		return false;
	}

	/**
	 * Whether the DB already carries the blocked stock overlay (no object load).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function persisted_stock_is_blocked_cheap( $post_id ) {
		return '1' === (string) get_post_meta( $post_id, self::META_STOCK_BLOCKED, true )
			&& 'outofstock' === (string) get_post_meta( $post_id, '_stock_status', true );
	}

	/**
	 * Converge the persisted WooCommerce stock props of one product (and, for a
	 * variable product, its variations) with the Source block state: blocked objects
	 * are saved out of stock, unblocked objects get their remembered Source state back.
	 *
	 * @param int  $post_id Product or variation ID.
	 * @param bool $include_children Also converge variations of a variable product.
	 * @return bool Whether anything was saved.
	 */
	public static function sync_persisted_stock( $post_id, $include_children = true ) {
		$post_id = absint( $post_id );
		if ( $post_id <= 0 || ! function_exists( 'wc_get_product' ) || ! class_exists( 'Mobo_Core_Stock_Policy' ) ) {
			return false;
		}
		$product = wc_get_product( $post_id );
		if ( ! $product instanceof WC_Product ) {
			return false;
		}

		$changed  = false;
		$variable = $include_children && method_exists( $product, 'is_type' ) && $product->is_type( 'variable' );
		if ( $variable && method_exists( $product, 'get_children' ) ) {
			$parent_hidden = '1' === (string) get_post_meta( $post_id, self::META_HIDDEN, true )
				|| '1' === (string) get_post_meta( $post_id, self::META_QUARANTINE_BLOCKED, true );
			foreach ( (array) $product->get_children() as $child_id ) {
				$child_id = absint( $child_id );
				if ( $child_id <= 0 ) {
					continue;
				}
				$blocked = $parent_hidden || '1' === (string) get_post_meta( $child_id, self::META_INACTIVE, true );
				$settled = $blocked
					? self::persisted_stock_is_blocked_cheap( $child_id )
					: '1' !== (string) get_post_meta( $child_id, self::META_STOCK_BLOCKED, true );
				if ( $settled ) {
					continue;
				}
				$child = wc_get_product( $child_id );
				if ( $child instanceof WC_Product && self::converge_stock_object( $child ) ) {
					$changed = true;
				}
			}
		}
		if ( self::converge_stock_object( $product ) ) {
			$changed = true;
		}
		if ( $changed && $variable && class_exists( 'WC_Product_Variable' ) && is_callable( array( 'WC_Product_Variable', 'sync' ) ) ) {
			WC_Product_Variable::sync( $post_id );
		}
		if ( $changed && function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $post_id );
		}
		return $changed;
	}

	/**
	 * R1: whether a product being created must start blocked because its Variants
	 * arrive separately. Pure decision (unit tested): only a NEW Simple object whose
	 * payload carries variation attributes (= the Source topology may be variable).
	 *
	 * @param bool $is_new_product      The product is being created now.
	 * @param bool $is_simple_object    The Woo object is a (non-variable) Simple product.
	 * @param bool $payload_can_have_variants The payload proves variation attributes.
	 * @return bool
	 */
	public static function should_await_variants( $is_new_product, $is_simple_object, $payload_can_have_variants ) {
		return (bool) $is_new_product && (bool) $is_simple_object && (bool) $payload_can_have_variants;
	}

	/**
	 * R1: flag an in-memory product (not saved yet) as awaiting its Variant topology.
	 * Stock written afterwards through the normal Stock Policy path is persisted out
	 * of stock and remembered as the natural Source state (see is_blocked()).
	 *
	 * @param WC_Product $product Product being created.
	 * @return bool
	 */
	public static function mark_awaiting_variants( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'update_meta_data' ) ) {
			return false;
		}
		$product->update_meta_data( self::META_AWAITING_VARIANTS, '1' );
		$product->update_meta_data( self::META_AWAITING_VARIANTS_SINCE, (string) time() );
		return true;
	}

	/**
	 * R1: release the "awaiting Variants" block once the Variant topology of the
	 * product is applied (Simple Variant mapped, authoritative empty topology, or the
	 * last authoritative Variant page of a Variable product).
	 *
	 * The remembered natural stock is restored only when the product now has a
	 * purchasable topology (Variable with children, or a mapped Simple Variant whose
	 * stock was written through the Stock Policy path). Otherwise (e.g. the Source
	 * has no purchasable Variant) the overlay bookkeeping is dropped and the current
	 * out-of-stock state is kept: a stale creation-time stock is never restored.
	 *
	 * @param int $post_id Product ID.
	 * @return bool Whether a flag was released.
	 */
	public static function release_awaiting_variants( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id <= 0 || '1' !== (string) get_post_meta( $post_id, self::META_AWAITING_VARIANTS, true ) ) {
			return false;
		}
		delete_post_meta( $post_id, self::META_AWAITING_VARIANTS );
		delete_post_meta( $post_id, self::META_AWAITING_VARIANTS_SINCE );
		if ( class_exists( 'Mobo_Core_Problem_Wiring' ) ) {
			Mobo_Core_Problem_Wiring::awaiting_released( $post_id );
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		if ( ! $product instanceof WC_Product ) {
			return true;
		}
		/* The object may have been loaded with the flag still in its meta cache. */
		if ( '' !== (string) $product->get_meta( self::META_AWAITING_VARIANTS, true, 'edit' ) ) {
			$product->delete_meta_data( self::META_AWAITING_VARIANTS );
		}
		if ( '' !== (string) $product->get_meta( self::META_AWAITING_VARIANTS_SINCE, true, 'edit' ) ) {
			$product->delete_meta_data( self::META_AWAITING_VARIANTS_SINCE );
		}
		$variable    = method_exists( $product, 'is_type' ) && $product->is_type( 'variable' );
		$purchasable = $variable
			? count( (array) ( method_exists( $product, 'get_children' ) ? $product->get_children() : array() ) ) > 0
			: '1' === (string) get_post_meta( $post_id, '_mobo_simple_variant_mapped', true );
		if ( $purchasable && ! self::is_blocked( $product ) ) {
			$product->save();
			self::sync_persisted_stock( $post_id, true );
		} else {
			self::forget_natural_stock( $product );
			self::make_variable_parent_unmanaged( $product );
			$product->save();
		}
		self::log( 'info', 'R1: product left the awaiting-Variants state.', array( 'productId' => $post_id, 'restored' => $purchasable ) );
		return true;
	}

	/**
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	private static function converge_stock_object( $product ) {
		/* A2-4: a variable parent never carries its own stock (nor the overlay): its
		 * children do, and WooCommerce derives the parent status from them. */
		if ( method_exists( $product, 'is_type' ) && $product->is_type( 'variable' ) ) {
			$changed = self::make_variable_parent_unmanaged( $product );
			if ( $changed ) {
				$product->save();
			}
			return $changed;
		}
		$changed = self::is_blocked( $product ) ? self::block_stock( $product ) : self::restore_stock( $product );
		if ( $changed ) {
			$product->save();
		}
		return $changed;
	}

	/**
	 * Remember the natural Source stock state on an object whose persisted props are
	 * the blocked overlay (in memory; the caller saves).
	 *
	 * @param WC_Product $product Product.
	 * @param array      $natural Natural state.
	 * @return bool
	 */
	public static function remember_natural_stock( $product, $natural ) {
		$natural = Mobo_Core_Stock_Policy::normalize_state( $natural );
		$changed = self::set_meta_if_changed( $product, self::META_NATURAL_MANAGE, $natural['manage'] ? 'yes' : 'no' );
		$changed = self::set_meta_if_changed( $product, self::META_NATURAL_QTY, null === $natural['qty'] ? '' : (string) $natural['qty'] ) || $changed;
		$changed = self::set_meta_if_changed( $product, self::META_NATURAL_STATUS, $natural['status'] ) || $changed;
		return self::set_meta_if_changed( $product, self::META_STOCK_BLOCKED, '1' ) || $changed;
	}

	/**
	 * Drop the blocked overlay bookkeeping (in memory; the caller saves).
	 *
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	/**
	 * A2-4: variable parents are never stock-managed at parent level. A managed
	 * parent makes WooCommerce derive the parent status from the parent quantity
	 * (a restocked variation could leave it out of stock / hidden, and the reverse)
	 * and lets a variation without its own stock inherit the parent's summed stock
	 * and become purchasable ("unknown stock is not purchasable" broken). Variation
	 * stock is authoritative; saving the unmanaged parent derives its status from
	 * the children. In memory; the caller saves.
	 *
	 * @param WC_Product $product Product.
	 * @return bool Changed.
	 */
	public static function make_variable_parent_unmanaged( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'is_type' ) || ! $product->is_type( 'variable' ) ) {
			return false;
		}
		$changed = false;
		if ( (bool) $product->get_manage_stock( 'edit' ) ) {
			$product->set_manage_stock( false );
			$changed = true;
		}
		$qty = $product->get_stock_quantity( 'edit' );
		if ( null !== $qty && '' !== $qty ) {
			$product->set_stock_quantity( '' );
			$changed = true;
		}
		if ( 'no' !== (string) $product->get_backorders( 'edit' ) ) {
			$product->set_backorders( 'no' );
			$changed = true;
		}
		return self::forget_natural_stock( $product ) || $changed;
	}

	public static function forget_natural_stock( $product ) {
		$changed = false;
		foreach ( array( self::META_STOCK_BLOCKED, self::META_NATURAL_MANAGE, self::META_NATURAL_QTY, self::META_NATURAL_STATUS ) as $key ) {
			if ( '' !== (string) $product->get_meta( $key, true, 'edit' ) ) {
				$product->delete_meta_data( $key );
				$changed = true;
			}
		}
		return $changed;
	}

	/**
	 * Remembered natural stock state, or null when the object carries no overlay.
	 *
	 * @param WC_Product $product Product.
	 * @return array|null
	 */
	public static function stored_natural_stock( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_meta' ) || '1' !== (string) $product->get_meta( self::META_STOCK_BLOCKED, true, 'edit' ) ) {
			return null;
		}
		$qty = (string) $product->get_meta( self::META_NATURAL_QTY, true, 'edit' );
		return Mobo_Core_Stock_Policy::normalize_state( array(
			'manage' => 'yes' === (string) $product->get_meta( self::META_NATURAL_MANAGE, true, 'edit' ),
			'qty'    => '' === $qty ? null : (int) $qty,
			'status' => (string) $product->get_meta( self::META_NATURAL_STATUS, true, 'edit' ),
		) );
	}

	/**
	 * Apply the blocked overlay, remembering the current state first (in memory).
	 *
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	private static function block_stock( $product ) {
		$changed = false;
		if ( null === self::stored_natural_stock( $product ) ) {
			$changed = self::remember_natural_stock( $product, array(
				'manage' => (bool) $product->get_manage_stock( 'edit' ),
				'qty'    => $product->get_stock_quantity( 'edit' ),
				'status' => (string) $product->get_stock_status( 'edit' ),
			) );
		}
		return self::set_stock_props( $product, Mobo_Core_Stock_Policy::persisted_state( array(), true ) ) || $changed;
	}

	/**
	 * Restore the remembered natural state and drop the overlay (in memory).
	 *
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	private static function restore_stock( $product ) {
		$natural = self::stored_natural_stock( $product );
		if ( null === $natural ) {
			return false;
		}
		self::set_stock_props( $product, $natural );
		self::forget_natural_stock( $product );
		return true;
	}

	/**
	 * Write WooCommerce stock props for a persisted state (in memory). Backorders are
	 * always 'no' for Mobo-managed objects (B13).
	 *
	 * @param WC_Product $product Product.
	 * @param array      $state State.
	 * @return bool
	 */
	public static function set_stock_props( $product, $state ) {
		$state   = Mobo_Core_Stock_Policy::normalize_state( $state );
		$changed = false;
		if ( (bool) $product->get_manage_stock( 'edit' ) !== $state['manage'] ) {
			$product->set_manage_stock( $state['manage'] );
			$changed = true;
		}
		$current_qty = $product->get_stock_quantity( 'edit' );
		$qty_differs = null === $state['qty'] ? null !== $current_qty : ( null === $current_qty || (int) $current_qty !== $state['qty'] );
		if ( $qty_differs ) {
			/* WooCommerce maps '' to "no quantity"; null would become 0 in memory. */
			$product->set_stock_quantity( null === $state['qty'] ? '' : $state['qty'] );
			$changed = true;
		}
		if ( 'no' !== (string) $product->get_backorders( 'edit' ) ) {
			$product->set_backorders( 'no' );
			$changed = true;
		}
		/* 10.34.84: the status WooCommerce's validate_props() will keep (out-of-stock threshold). */
		$status = Mobo_Core_Stock_Policy::woo_status( $state );
		if ( (string) $product->get_stock_status( 'edit' ) !== $status ) {
			$product->set_stock_status( $status );
			$changed = true;
		}
		return $changed;
	}

	/**
	 * @param WC_Product $product Product.
	 * @param string     $key Meta key.
	 * @param string     $value Value.
	 * @return bool
	 */
	private static function set_meta_if_changed( $product, $key, $value ) {
		if ( (string) $product->get_meta( $key, true, 'edit' ) === (string) $value ) {
			return false;
		}
		$product->update_meta_data( $key, (string) $value );
		return true;
	}

	/**
	 * Whether the Source currently blocks sales of this product/variation.
	 *
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	public static function is_blocked( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return false;
		}
		$id = absint( $product->get_id() );
		if ( $id <= 0 ) {
			/* R1: a product still being created carries its awaiting-Variants flag in
			 * memory only; its first stock write must already be the blocked overlay. */
			return method_exists( $product, 'get_meta' )
				&& '1' === (string) $product->get_meta( self::META_AWAITING_VARIANTS, true, 'edit' );
		}
		if ( '1' === (string) $product->get_meta( self::META_HIDDEN, true, 'edit' ) || '1' === (string) $product->get_meta( self::META_INACTIVE, true, 'edit' )
			|| '1' === (string) $product->get_meta( self::META_QUARANTINE_BLOCKED, true, 'edit' )
			|| '1' === (string) $product->get_meta( self::META_AWAITING_VARIANTS, true, 'edit' ) ) {
			return true;
		}
		$parent_id = method_exists( $product, 'get_parent_id' ) ? absint( $product->get_parent_id( 'edit' ) ) : 0;
		return $parent_id > 0 && ( '1' === (string) get_post_meta( $parent_id, self::META_HIDDEN, true )
			|| '1' === (string) get_post_meta( $parent_id, self::META_QUARANTINE_BLOCKED, true ) );
	}

	/**
	 * 10.34.79 shared rule (Mobo_Core_Simple_Identity_Rule): a variation whose parent
	 * is a Simple Mobo product with its own simple identity is a leftover of an older
	 * Variable shape (for example a hand-crafted add-to-cart of a ghost variation at
	 * its frozen price). It is not purchasable. A Variable parent is never affected.
	 *
	 * @param mixed $product Product.
	 * @return bool
	 */
	public static function leftover_simple_child_blocks( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) || ! method_exists( $product, 'get_parent_id' ) || ! class_exists( 'Mobo_Core_Simple_Identity_Rule' ) ) {
			return false;
		}
		if ( absint( $product->get_parent_id() ) <= 0 ) {
			return false;
		}
		return Mobo_Core_Simple_Identity_Rule::is_leftover_child_of_simple( absint( $product->get_id() ) );
	}

	/** Customer-facing note for a temporary sales hold (stock is not changed). */
	const HOLD_AVAILABILITY_TEXT = 'موقتاً قابل سفارش نیست';

	/** @return bool */
	public static function filter_purchasable( $purchasable, $product = null ) {
		if ( $purchasable && self::temporary_hold_blocks( $product ) ) {
			return false; /* G9 apply-stuck, G3 price hold, attribute hold */
		}
		if ( $purchasable && self::leftover_simple_child_blocks( $product ) ) {
			return false; /* 10.34.79: a leftover variation of a Simple Mobo product is never sold */
		}
		return ( $purchasable && self::is_blocked( $product ) ) ? false : $purchasable;
	}

	/**
	 * Temporary sales holds that keep the stock untouched: G9 (the last apply died
	 * halfway), G3 (held price would sell below the new cost) and the mapping-audit
	 * attribute / structure hold.
	 *
	 * @param mixed $product Product.
	 * @return bool
	 */
	public static function temporary_hold_blocks( $product ) {
		if ( self::apply_stuck( $product ) ) {
			return true;
		}
		if ( self::excluded_hold_blocks( $product ) ) {
			return true; /* excluded from the custom-storage migration (never sold without a Source order) */
		}
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) && class_exists( 'Mobo_Core_Variant_Absence_Hold' )
			&& Mobo_Core_Variant_Absence_Hold::is_held( absint( $product->get_id() ) ) ) {
			return true; /* 10.34.79: dropped by an authoritative delivery, removal not yet confirmed */
		}
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) && class_exists( 'Mobo_Core_Product_Sync' )
			&& method_exists( 'Mobo_Core_Product_Sync', 'conversion_sale_hold_blocks' ) && Mobo_Core_Product_Sync::conversion_sale_hold_blocks( absint( $product->get_id() ) ) ) {
			return true; /* 10.34.79: Variable -> Simple state not trustworthy until the next full processing */
		}
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) && class_exists( 'Mobo_Core_Product_Sync' )
			&& method_exists( 'Mobo_Core_Product_Sync', 'price_hold_blocks' ) && Mobo_Core_Product_Sync::price_hold_blocks( absint( $product->get_id() ) ) ) {
			return true;
		}
		return self::attribute_hold_blocks( $product );
	}

	/** @return bool The product (or a variation's parent) is excluded from the migration and off sale. */
	public static function excluded_hold_blocks( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return false;
		}
		$key = class_exists( 'Mobo_Core_Quarantine_Sale_Guard' ) ? Mobo_Core_Quarantine_Sale_Guard::META_EXCLUDED_HOLD : '_mobo_backfill_excluded_hold';
		$id  = absint( $product->get_id() );
		if ( $id > 0 && '1' === (string) get_post_meta( $id, $key, true ) ) {
			return true;
		}
		$parent = method_exists( $product, 'get_parent_id' ) ? absint( $product->get_parent_id( 'edit' ) ) : 0;
		return $parent > 0 && '1' === (string) get_post_meta( $parent, $key, true );
	}

	/**
	 * A held product stays "in stock" (no stock change) but has no buy button; tell
	 * the customer why on the product page instead of a bare "in stock". Products
	 * blocked by the Source (hidden/inactive/quarantine) keep WooCommerce's own
	 * out-of-stock text.
	 *
	 * @param string $text Availability text.
	 * @param mixed  $product Product.
	 * @return string
	 */
	public static function filter_availability_text( $text, $product = null ) {
		if ( ! is_object( $product ) || self::is_blocked( $product ) || ! self::temporary_hold_blocks( $product ) ) {
			return $text;
		}
		return self::HOLD_AVAILABILITY_TEXT;
	}

	/**
	 * Mapping audit: the product (or the parent of a variation) is held for
	 * colliding / unbuildable attribute values, or a variation whose parent's
	 * attribute structure changed and whose new variants have not landed yet
	 * (it would act as "Any" for the new attribute).
	 *
	 * @param mixed $product Product.
	 * @return bool
	 */
	public static function attribute_hold_blocks( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return false;
		}
		$id     = absint( $product->get_id() );
		$parent = method_exists( $product, 'get_parent_id' ) ? absint( $product->get_parent_id( 'edit' ) ) : 0;
		foreach ( array_filter( array( $id, $parent ) ) as $object_id ) {
			if ( '' !== (string) get_post_meta( $object_id, '_mbcore_attribute_hold', true ) ) {
				return true;
			}
		}
		return $parent > 0 && '' !== (string) get_post_meta( $parent, '_mbcore_attr_structure_hold', true );
	}

	/** G9: crash marker older than the stuck threshold (product or its parent). @return bool */
	public static function apply_stuck( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) || ! class_exists( 'Mobo_Core_Delta_Inflight' ) || ! method_exists( 'Mobo_Core_Delta_Inflight', 'is_stuck' ) ) {
			return false;
		}
		return Mobo_Core_Delta_Inflight::is_stuck( absint( $product->get_id() ) );
	}

	/** @return bool */
	public static function filter_in_stock( $in_stock, $product = null ) {
		return ( $in_stock && self::is_blocked( $product ) ) ? false : $in_stock;
	}

	/** @return string */
	public static function filter_stock_status( $status, $product = null ) {
		return self::is_blocked( $product ) ? 'outofstock' : $status;
	}

	/**
	 * @param string $level Level.
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @return void
	 */
	public static function log( $level, $message, $context = array() ) {
		if ( ! class_exists( 'Mobo_Core_Logger' ) ) {
			return;
		}
		/* The logger exposes warning/error only; state transitions are logged as warnings
		 * so the operator can audit every Source-driven visibility change. */
		if ( 'error' === $level ) {
			Mobo_Core_Logger::error( $message, $context );
		} else {
			Mobo_Core_Logger::warning( $message, $context );
		}
	}
}
