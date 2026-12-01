<?php
/**
 * 10.34.79: sale hold for variations an authoritative delivery no longer lists.
 *
 * finalize_missing_variants() only runs for an authoritative, complete variant
 * set. When such a delivery drops more than PARTIAL_REMOVAL_RATIO of the live
 * variations, retirement waits for a separate confirming delivery at least
 * ABSENCE_CONFIRM_AFTER later (G4 / A2-11), and the per-run / daily caps can
 * postpone the rest. Until now the dropped variations stayed purchasable while
 * they waited, so a buyer could order a variant the Source no longer sells.
 *
 * While waiting, such a variation is now off sale at once (not purchasable; an
 * order line that still reaches it goes to manual review). Nothing else changes:
 * no Trash, no price or stock write, so the hold is fully reversible. A later
 * delivery that lists the variant again releases it immediately; a confirmed
 * absence retires it exactly as before. Only the dropped variations are held:
 * the delivered ones (and with them the parent) stay on sale.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Variant_Absence_Hold {

	const META = '_mobo_absence_sale_hold';

	/** A hold older than this is reported as a warning (a stale flag, e.g. after a DB restore). */
	const STALE_AFTER = 21600;

	/** Max rows read for the health count. */
	const HEALTH_SCAN = 500;

	/**
	 * Hold the live variations among $variation_ids (idempotent).
	 *
	 * @param int[]  $variation_ids Variations missing from the authoritative delivery.
	 * @param int    $parent_id     Parent product.
	 * @param string $reason        Why retirement is postponed.
	 * @return int Number of newly held variations.
	 */
	public static function hold( $variation_ids, $parent_id, $reason ) {
		$held = 0;
		foreach ( array_unique( array_map( 'absint', (array) $variation_ids ) ) as $id ) {
			if ( $id <= 0 || 'product_variation' !== get_post_type( $id ) || ! in_array( (string) get_post_status( $id ), array( 'publish', 'private', 'draft', 'pending' ), true ) ) {
				continue;
			}
			if ( self::is_held( $id ) ) {
				continue;
			}
			update_post_meta( $id, self::META, sanitize_key( (string) $reason ) . '@' . time() );
			$held++;
		}
		if ( $held > 0 ) {
			self::touch( $parent_id );
			if ( class_exists( 'Mobo_Core_Logger' ) ) {
				Mobo_Core_Logger::warning( 'Variations missing from an authoritative delivery are off sale until their removal is confirmed or they are listed again (price and stock unchanged).', array( 'parentId' => absint( $parent_id ), 'held' => $held, 'reason' => sanitize_key( (string) $reason ) ) );
			}
		}
		return $held;
	}

	/**
	 * The variant was delivered again: back on sale at once, data untouched.
	 *
	 * @param int $variation_id Variation.
	 * @return bool Whether a hold was released.
	 */
	public static function release( $variation_id ) {
		$variation_id = absint( $variation_id );
		if ( $variation_id <= 0 || ! self::is_held( $variation_id ) ) {
			return false;
		}
		delete_post_meta( $variation_id, self::META );
		self::touch( absint( wp_get_post_parent_id( $variation_id ) ) );
		return true;
	}

	/**
	 * A delta delivered this variant: release unless the delta marks it inactive.
	 *
	 * @param int       $variation_id Variation.
	 * @param bool|null $purchasable  The delta's purchasable/sourceStatus verdict (null: not stated).
	 * @return bool Whether a hold was released.
	 */
	public static function release_if_listed( $variation_id, $purchasable ) {
		return false === $purchasable ? false : self::release( $variation_id );
	}

	/** @return bool A live (not trashed) variation carrying the hold. */
	public static function is_held( $variation_id ) {
		$variation_id = absint( $variation_id );
		return $variation_id > 0
			&& 'trash' !== (string) get_post_status( $variation_id )
			&& '' !== trim( (string) get_post_meta( $variation_id, self::META, true ) );
	}

	/**
	 * Health / diagnostics: held variations (not trashed), the oldest hold and the
	 * stale ones (older than STALE_AFTER: warning). Reads the hold rows from the
	 * Custom entity-meta store (after the entity fence) and from legacy postmeta.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return array
	 */
	public static function health_payload( $now = null ) {
		return self::held_meta_payload( self::META, 'product_variation', $now );
	}

	/**
	 * Health / diagnostics: products on the 10.34.79 Variable -> Simple conversion
	 * sale hold (Mobo_Core_Product_Sync::CONVERSION_SALE_HOLD_META), same shape and
	 * 6-hour warning as health_payload(), so a stuck conversion hold is visible.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return array
	 */
	public static function conversion_hold_health_payload( $now = null ) {
		return self::held_meta_payload( '_mobo_conversion_sale_hold', 'product', $now );
	}

	/** A waiting Variable -> Simple switch older than this is a warning (it is safe, but stuck). */
	const WAITING_STALE_AFTER = 86400;

	/**
	 * Health / diagnostics: products whose Variable -> Simple switch waits for its
	 * confirmation (_mobo_simple_conversion_waiting, JSON with `since`). Safe (the
	 * product stays as it was), but a switch that never confirms, e.g. because the
	 * Source never sends a distinct delivery syncId, is a warning after 24 hours.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return array
	 */
	public static function conversion_waiting_health_payload( $now = null ) {
		return self::held_meta_payload( '_mobo_simple_conversion_waiting', 'product', $now, self::WAITING_STALE_AFTER, array( __CLASS__, 'waiting_since' ) );
	}

	/** Pure: when a waiting switch started (`since`, else `at`); 0 when unknown. @return int */
	public static function waiting_since( $value ) {
		$data = json_decode( (string) $value, true );
		return is_array( $data ) ? absint( $data['since'] ?? ( $data['at'] ?? 0 ) ) : 0;
	}

	/** @return array Shared counter of time-stamped flags on live posts of one type. */
	private static function held_meta_payload( $meta_key, $post_type, $now = null, $stale_after = self::STALE_AFTER, $at_reader = null ) {
		global $wpdb;
		$now  = null === $now ? time() : absint( $now );
		$rows = array();
		$post_type = 'product' === $post_type ? 'product' : 'product_variation';
		$sources = array( "SELECT pm.post_id AS id, pm.meta_value AS v FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE pm.meta_key=%s AND p.post_type='{$post_type}' AND p.post_status<>'trash' LIMIT %d" );
		if ( class_exists( 'Mobo_Core_Storage_Schema' ) && Mobo_Core_Storage_Schema::is_ready() ) {
			$entity = Mobo_Core_Storage_Schema::table_name( 'entity_meta' );
			$sources[] = "SELECT em.woo_object_id AS id, em.meta_value AS v FROM {$entity} em INNER JOIN {$wpdb->posts} p ON p.ID=em.woo_object_id WHERE em.meta_key=%s AND p.post_type='{$post_type}' AND p.post_status<>'trash' LIMIT %d";
		}
		foreach ( $sources as $sql ) {
			$wpdb->last_error = '';
			$found = $wpdb->get_results( $wpdb->prepare( $sql, $meta_key, self::HEALTH_SCAN ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- internal table names.
			if ( '' !== (string) $wpdb->last_error || ! is_array( $found ) ) {
				return array( 'status' => 'unavailable', 'held' => 0 );
			}
			foreach ( $found as $row ) {
				$id = absint( $row['id'] ?? 0 );
				if ( $id > 0 && '' !== trim( (string) ( $row['v'] ?? '' ) ) ) {
					$rows[ $id ] = (string) $row['v'];
				}
			}
		}
		$oldest = 0; $stale = 0;
		foreach ( $rows as $value ) {
			$at = is_callable( $at_reader ) ? absint( call_user_func( $at_reader, $value ) ) : self::held_at( $value );
			if ( $at > 0 && ( 0 === $oldest || $at < $oldest ) ) {
				$oldest = $at;
			}
			if ( $at <= 0 || $now - $at > $stale_after ) {
				$stale++;
			}
		}
		$held = count( $rows );
		return array(
			'status'           => 0 === $held ? 'ok' : ( $stale > 0 ? 'warning' : 'held' ),
			'held'             => $held,
			'capped'           => $held >= self::HEALTH_SCAN,
			'stale'            => $stale,
			'staleAfterSeconds'=> (int) $stale_after,
			'oldestAt'         => $oldest,
			'oldestAgeSeconds' => $oldest > 0 ? max( 0, $now - $oldest ) : 0,
			'sample'           => array_slice( array_keys( $rows ), 0, 20 ),
		);
	}

	/** Pure: the hold time stamped in a value ("reason@unix"); 0 when unknown. @return int */
	public static function held_at( $value ) {
		$value = (string) $value;
		$at    = strrpos( $value, '@' );
		return false === $at ? 0 : absint( substr( $value, $at + 1 ) );
	}

	/** @return void */
	private static function touch( $parent_id ) {
		if ( absint( $parent_id ) > 0 && function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( absint( $parent_id ) );
		}
	}
}
