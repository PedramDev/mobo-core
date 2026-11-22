<?php
/**
 * In-flight crash marker for product-delta-v1 writes (M5).
 *
 * A delta's phase 2 saves several WooCommerce objects one after another. A PHP
 * kill in the middle left a half-applied product with no marker (the incomplete
 * flag was only set in the catch block). Now the marker is written before the
 * first write and removed after the last; a leftover marker makes the next delta
 * on that product ask for a full snapshot, and a bounded sweep marks products
 * whose marker outlived any product lock as incomplete + requests a snapshot.
 *
 * The key is deliberately outside the managed `_mobo_` / `mobo_` prefixes so it
 * stays a plain wp_postmeta row that the sweep can find by meta_key.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class Mobo_Core_Delta_Inflight {

	/** Marker meta key (value "{revision}|{unixTime}|{productGuid}"). */
	const META_KEY = '_mbcore_delta_inflight';

	/** A marker older than this cannot belong to a live writer (product lock TTL is 120s). */
	const STALE_AFTER_SECONDS = 300;

	/** Sweep bound per request. */
	const SWEEP_LIMIT = 20;

	/**
	 * Build a marker value.
	 *
	 * @param string $guid     Product GUID.
	 * @param int    $revision Delta revision.
	 * @param int    $now      Unix time.
	 * @return string
	 */
	public static function value( $guid, $revision, $now ) {
		return absint( $revision ) . '|' . absint( $now ) . '|' . sanitize_text_field( (string) $guid );
	}

	/**
	 * Parse a marker value.
	 *
	 * @param string $value Raw value.
	 * @return array{revision:int,at:int,productGuid:string}|null
	 */
	public static function parse( $value ) {
		$parts = explode( '|', (string) $value, 3 );
		if ( 3 !== count( $parts ) || absint( $parts[1] ) <= 0 || '' === trim( $parts[2] ) ) {
			return null;
		}
		return array( 'revision' => absint( $parts[0] ), 'at' => absint( $parts[1] ), 'productGuid' => (string) $parts[2] );
	}

	/**
	 * Write the marker before the first delta write.
	 *
	 * @param int    $product_id Product id.
	 * @param string $guid       Product GUID.
	 * @param int    $revision   Delta revision.
	 * @return bool
	 */
	public static function mark( $product_id, $guid, $revision ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 ) {
			return false;
		}
		$value = self::value( $guid, $revision, time() );
		update_post_meta( $product_id, self::META_KEY, $value );
		return $value === (string) get_post_meta( $product_id, self::META_KEY, true );
	}

	/**
	 * Remove the marker after the last delta write (or once superseded).
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	public static function clear( $product_id ) {
		$product_id = absint( $product_id );
		if ( $product_id > 0 ) {
			delete_post_meta( $product_id, self::META_KEY );
		}
	}

	/**
	 * Whether a product carries a leftover marker.
	 *
	 * @param int $product_id Product id.
	 * @return bool
	 */
	public static function is_marked( $product_id ) {
		$product_id = absint( $product_id );
		return $product_id > 0 && '' !== (string) get_post_meta( $product_id, self::META_KEY, true );
	}

	/**
	 * Markers older than STALE_AFTER_SECONDS (bounded).
	 *
	 * @param int $now   Unix time.
	 * @param int $limit Max rows.
	 * @return array<int,array{productId:int,productGuid:string,revision:int}>
	 */
	public static function stale( $now, $limit = self::SWEEP_LIMIT ) {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return array();
		}
		$limit = max( 1, min( 100, absint( $limit ) ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = 'product' ORDER BY pm.meta_id ASC LIMIT %d",
				self::META_KEY,
				$limit
			),
			ARRAY_A
		);
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$parsed = self::parse( isset( $row['meta_value'] ) ? $row['meta_value'] : '' );
			if ( null === $parsed ) {
				$parsed = array( 'revision' => 0, 'at' => 0, 'productGuid' => '' ); // Malformed: just cleaned up.
			}
			if ( $parsed['at'] > (int) $now - self::STALE_AFTER_SECONDS ) {
				continue;
			}
			$out[] = array( 'productId' => absint( $row['post_id'] ), 'productGuid' => $parsed['productGuid'], 'revision' => $parsed['revision'] );
		}
		return $out;
	}
	/* ---------------------------------------------------------------------
	 * G9: apply-in-flight heartbeat for full ProductUpdated / UpdateVariant
	 * applies. Written (and refreshed) while an apply runs and removed when it
	 * returns normally. A PHP kill leaves it behind: after STUCK_AFTER_MINUTES
	 * without a completed apply the product is not sold, and the sweep marks it
	 * incomplete and requests a full snapshot (once per marker).
	 * Value: "{unixTime}|{productGuid}|{requested 0/1}".
	 * ------------------------------------------------------------------- */

	/** Apply heartbeat meta key (plain wp_postmeta row, found by meta_key). */
	const APPLY_KEY = '_mbcore_apply_inflight';

	/** Default minutes without a completed apply before sales are blocked. */
	const STUCK_AFTER_MINUTES = 10;

	/** Pure: parse an apply heartbeat. @return array{at:int,productGuid:string,requested:bool}|null */
	public static function parse_apply( $value ) {
		$parts = explode( '|', (string) $value );
		if ( count( $parts ) < 2 || absint( $parts[0] ) <= 0 ) {
			return null;
		}
		return array( 'at' => absint( $parts[0] ), 'productGuid' => sanitize_text_field( (string) $parts[1] ), 'requested' => isset( $parts[2] ) && '1' === $parts[2] );
	}

	/** Write / refresh the heartbeat (cheap; one meta write). */
	public static function apply_touch( $product_id, $guid ) {
		$product_id = absint( $product_id );
		if ( $product_id > 0 ) {
			update_post_meta( $product_id, self::APPLY_KEY, absint( time() ) . '|' . sanitize_text_field( (string) $guid ) . '|0' );
		}
	}

	/** Remove the heartbeat after an apply returned normally. */
	public static function apply_clear( $product_id ) {
		$product_id = absint( $product_id );
		if ( $product_id > 0 && '' !== (string) get_post_meta( $product_id, self::APPLY_KEY, true ) ) {
			delete_post_meta( $product_id, self::APPLY_KEY );
		}
	}

	/** Minutes after which a leftover marker blocks sales (filterable, 2..1440). */
	public static function stuck_after_seconds() {
		$minutes = function_exists( 'apply_filters' ) ? apply_filters( 'mobo_core_apply_stuck_minutes', self::STUCK_AFTER_MINUTES ) : self::STUCK_AFTER_MINUTES;
		return 60 * max( 2, min( 1440, absint( $minutes ) ) );
	}

	/** Pure: whether a heartbeat / delta marker value is older than $after seconds. */
	public static function value_is_stuck( $apply_value, $delta_value, $now, $after ) {
		$apply = self::parse_apply( $apply_value );
		if ( null !== $apply && $apply['at'] <= (int) $now - (int) $after ) {
			return true;
		}
		$delta = self::parse( $delta_value );
		return null !== $delta && $delta['at'] <= (int) $now - (int) $after;
	}

	/**
	 * Whether a product (or the parent of a variation) has a crash marker older
	 * than the stuck threshold: its last apply died halfway and nothing has
	 * completed since. Such a product is not sold.
	 *
	 * @param int $product_id Product or variation id.
	 * @return bool
	 */
	public static function is_stuck( $product_id ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 ) {
			return false;
		}
		$ids    = array( $product_id );
		$parent = function_exists( 'wp_get_post_parent_id' ) ? absint( wp_get_post_parent_id( $product_id ) ) : 0;
		if ( $parent > 0 ) {
			$ids[] = $parent;
		}
		$now   = time();
		$after = self::stuck_after_seconds();
		foreach ( $ids as $id ) {
			if ( self::value_is_stuck( (string) get_post_meta( $id, self::APPLY_KEY, true ), (string) get_post_meta( $id, self::META_KEY, true ), $now, $after ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Leftover apply heartbeats older than STALE_AFTER_SECONDS that have not been
	 * reported yet (bounded).
	 *
	 * @return array<int,array{productId:int,productGuid:string}>
	 */
	public static function stale_applies( $now, $limit = self::SWEEP_LIMIT ) {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm WHERE pm.meta_key = %s AND pm.meta_value NOT LIKE %s ORDER BY pm.meta_id ASC LIMIT %d",
				self::APPLY_KEY,
				'%|1',
				max( 1, min( 100, absint( $limit ) ) )
			),
			ARRAY_A
		);
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$parsed = self::parse_apply( isset( $row['meta_value'] ) ? $row['meta_value'] : '' );
			if ( null === $parsed || $parsed['requested'] || $parsed['at'] > (int) $now - self::STALE_AFTER_SECONDS ) {
				continue;
			}
			$out[] = array( 'productId' => absint( $row['post_id'] ), 'productGuid' => $parsed['productGuid'], 'at' => $parsed['at'] );
		}
		return $out;
	}

	/** Keep the marker (sales stay blocked) but remember it was reported. */
	public static function apply_mark_requested( $product_id, $at, $guid ) {
		$product_id = absint( $product_id );
		if ( $product_id > 0 ) {
			update_post_meta( $product_id, self::APPLY_KEY, absint( $at ) . '|' . sanitize_text_field( (string) $guid ) . '|1' );
		}
	}
}
