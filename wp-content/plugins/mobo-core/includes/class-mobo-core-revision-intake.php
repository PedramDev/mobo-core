<?php
/**
 * Audit-3: record the desired Source revision when an event is ACCEPTED.
 *
 * revisionConvergence compares desired vs applied revisions in Custom Storage.
 * desired_revision used to move only when product sync processed an event, so an
 * accepted-but-unprocessed event never made "converged" false. At intake (after
 * the durable queue insert) the product's desired revision is raised on its
 * EXISTING Custom Storage row only (guarded UPDATE; an UpdateVariant raises its
 * parent product, whose desired revision already covers variant revisions).
 * Audit-4: a row is never inserted here - a placeholder without woo_product_id
 * reads as custom_invalid_object on custom-primary/custom-only stores, triggers
 * primary-read fallbacks and counts as an orphan. A product that does not exist
 * yet is tracked in a small bounded marker option instead, which convergence
 * counts until the product's row exists with that revision applied.
 * Product sync later moves applied_revision (GREATEST merge), so converged means
 * "everything received is applied".
 *
 * Never blocks intake: any error is swallowed. Skipped before the Connection
 * foundation and for locally excluded products (they are never applied).
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Revision_Intake {

	const MAX_TARGETS     = 200;
	const MARKER_OPTION   = 'mobo_core_revision_intake_pending';
	const MARKER_CAP      = 500;
	const MARKER_MAX_AGE  = 604800; // 7 days
	const CLEANUP_OPTION  = 'mobo_core_revision_intake_placeholder_cleanup';

	/**
	 * Pure: revision and product targets of a webhook payload.
	 *
	 * @param mixed $payload Decoded webhook body.
	 * @return array{revision:int,targets:array<string,array>} guid => source item (empty for UpdateVariant)
	 */
	public static function targets( $payload ) {
		$out = array( 'revision' => 0, 'targets' => array() );
		if ( ! is_array( $payload ) ) {
			return $out;
		}
		$event = (string) ( $payload['event'] ?? '' );
		$data  = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
		if ( 'ProductUpdated' === $event ) {
			foreach ( isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array() as $item ) {
				if ( count( $out['targets'] ) >= self::MAX_TARGETS ) {
					break;
				}
				$guid = is_array( $item ) && isset( $item['productId'] ) && is_scalar( $item['productId'] ) ? trim( (string) $item['productId'] ) : '';
				$rev  = self::revision( $item, $payload );
				if ( '' !== $guid && $rev > 0 ) {
					$out['targets'][ $guid ] = $item;
					$out['revision']         = max( $out['revision'], $rev );
				}
			}
		} elseif ( 'UpdateVariant' === $event ) {
			$guid = isset( $data['productId'] ) && is_scalar( $data['productId'] ) ? trim( (string) $data['productId'] ) : '';
			$rev  = self::revision( $payload, $payload );
			if ( '' !== $guid && $rev > 0 ) {
				$out['targets'][ $guid ] = array();
				$out['revision']         = $rev;
			}
		}
		return $out;
	}

	/** Same revision rule as product sync (Ordering_Policy). @return int */
	private static function revision( $item, $wrapper ) {
		if ( class_exists( 'Mobo_Core_Ordering_Policy' ) && method_exists( 'Mobo_Core_Ordering_Policy', 'extract_numeric_revision_from_sources' ) ) {
			return absint( Mobo_Core_Ordering_Policy::extract_numeric_revision_from_sources( is_array( $item ) ? $item : array(), is_array( $wrapper ) ? $wrapper : array() ) );
		}
		return absint( is_array( $wrapper ) ? ( $wrapper['sourceRevision'] ?? 0 ) : 0 );
	}

	/**
	 * Mark the accepted event's desired revision (never throws).
	 *
	 * @param array $payload       Webhook body.
	 * @param int   $connection_id Owner Connection.
	 * @return int Products marked.
	 */
	public static function mark( $payload, $connection_id ) {
		$connection_id = absint( $connection_id );
		if ( $connection_id <= 0 || ! class_exists( 'Mobo_Core_Product_State_Repository' ) || ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready() ) {
			return 0;
		}
		if ( class_exists( 'Mobo_Core_Migration' ) && method_exists( 'Mobo_Core_Migration', 'runtime_foundation_ready' ) && ! Mobo_Core_Migration::runtime_foundation_ready() ) {
			return 0;
		}
		try {
			$t = self::targets( $payload );
			if ( $t['revision'] <= 0 || empty( $t['targets'] ) ) {
				return 0;
			}
			global $wpdb;
			$table   = Mobo_Core_Product_State_Repository::table_name();
			$now     = current_time( 'mysql', true );
			$done    = 0;
			$missing = array();
			foreach ( $t['targets'] as $guid => $item ) {
				if ( self::excluded( $guid, $item ) ) {
					continue;
				}
				$rev = ! empty( $item ) ? self::revision( $item, $payload ) : $t['revision'];
				if ( $rev <= 0 ) {
					continue;
				}
				$wpdb->last_error = '';
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET desired_revision = %d, last_received_at = %s WHERE connection_id = %d AND product_guid = %s AND desired_revision < %d", $rev, $now, $connection_id, $guid, $rev ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
				if ( false === $updated || '' !== (string) $wpdb->last_error ) {
					continue;
				}
				if ( $updated > 0 ) {
					$done++;
					continue;
				}
				$exists = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE connection_id = %d AND product_guid = %s LIMIT 1", $connection_id, $guid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
				if ( null === $exists ) {
					$missing[ $guid ] = $rev; /* not created yet: marker, never a placeholder row */
				}
			}
			if ( ! empty( $missing ) ) {
				self::add_markers( $connection_id, $missing, time() );
				$done += count( $missing );
			}
			return $done;
		} catch ( Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Pure: merge new markers (cid|guid => [rev, at]) into the bounded set.
	 *
	 * @param array $markers Existing markers.
	 * @param int   $connection_id Connection.
	 * @param array $missing guid => revision.
	 * @param int   $now Now.
	 * @return array
	 */
	public static function merge_markers( $markers, $connection_id, $missing, $now ) {
		$markers = is_array( $markers ) ? $markers : array();
		foreach ( $markers as $key => $m ) {
			if ( ! is_array( $m ) || ( $now - absint( $m['at'] ?? 0 ) ) > self::MARKER_MAX_AGE ) {
				unset( $markers[ $key ] );
			}
		}
		foreach ( $missing as $guid => $rev ) {
			$key = absint( $connection_id ) . '|' . (string) $guid;
			$old = isset( $markers[ $key ] ) && is_array( $markers[ $key ] ) ? $markers[ $key ] : array();
			$markers[ $key ] = array( 'rev' => max( absint( $old['rev'] ?? 0 ), absint( $rev ) ), 'at' => absint( $old['at'] ?? 0 ) > 0 ? absint( $old['at'] ) : absint( $now ) );
		}
		if ( count( $markers ) > self::MARKER_CAP ) {
			uasort( $markers, static function ( $a, $b ) { return absint( $a['at'] ) <=> absint( $b['at'] ); } );
			$markers = array_slice( $markers, -self::MARKER_CAP, null, true );
		}
		return $markers;
	}

	/** @return void */
	private static function add_markers( $connection_id, $missing, $now ) {
		update_option( self::MARKER_OPTION, self::merge_markers( get_option( self::MARKER_OPTION, array() ), $connection_id, $missing, $now ), false );
	}

	/** @return array cid|guid => [rev, at] */
	public static function markers() {
		$m = get_option( self::MARKER_OPTION, array() );
		return is_array( $m ) ? $m : array();
	}

	/** One-time (per build) removal of intake placeholder rows (984736c builds). @return bool */
	public static function placeholder_cleanup_due() {
		return defined( 'MOBO_CORE_VERSION' ) && MOBO_CORE_VERSION !== (string) get_option( self::CLEANUP_OPTION, '' )
			&& class_exists( 'Mobo_Core_Storage_Schema' ) && Mobo_Core_Storage_Schema::is_ready();
	}

	/**
	 * Audit-4: delete Custom product rows that only intake ever wrote (every column
	 * still at its default: no Woo object, no identity, nothing seen or applied),
	 * after turning each into a marker so convergence keeps counting it.
	 *
	 * @return int Rows removed.
	 */
	public static function cleanup_placeholders() {
		global $wpdb;
		$table = Mobo_Core_Product_State_Repository::table_name();
		$where = "woo_product_id IS NULL AND portal_product_id IS NULL AND simple_variant_guid IS NULL AND applied_revision = 0 AND product_seen_revision_present = 0 AND product_applied_revision_present = 0 AND variant_seen_revision_present = 0 AND variant_applied_revision_present = 0 AND product_source_hash = '' AND applied_hash = '' AND last_applied_at IS NULL";
		$removed = 0;
		for ( $i = 0; $i < 20; $i++ ) {
			$wpdb->last_error = '';
			$rows = $wpdb->get_results( "SELECT id, connection_id, product_guid, desired_revision, last_received_at FROM {$table} WHERE {$where} LIMIT 200", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table, constant predicate.
			if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
				return $removed; /* retried next build/pass; option not set */
			}
			if ( empty( $rows ) ) {
				break;
			}
			$ids     = array();
			$markers = get_option( self::MARKER_OPTION, array() );
			foreach ( $rows as $r ) {
				/* Keep the original receive time: an old placeholder is not "fresh". */
				$at      = strtotime( (string) $r['last_received_at'] . ' UTC' );
				$markers = self::merge_markers( $markers, absint( $r['connection_id'] ), array( (string) $r['product_guid'] => absint( $r['desired_revision'] ) ), false !== $at && $at > 0 ? $at : time() );
				$ids[]   = absint( $r['id'] );
			}
			update_option( self::MARKER_OPTION, $markers, false );
			$ph = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$ph}) AND {$where}", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- internal table, constant predicate.
			if ( false === $deleted ) {
				return $removed;
			}
			$removed += absint( $deleted );
		}
		update_option( self::CLEANUP_OPTION, defined( 'MOBO_CORE_VERSION' ) ? MOBO_CORE_VERSION : '', false );
		if ( $removed > 0 && class_exists( 'Mobo_Core_Storage_Row_Cache' ) && method_exists( 'Mobo_Core_Storage_Row_Cache', 'flush_all' ) ) {
			Mobo_Core_Storage_Row_Cache::flush_all();
		}
		return $removed;
	}

	/** A locally excluded product is never applied: do not mark it. @return bool */
	private static function excluded( $guid, $item ) {
		if ( ! class_exists( 'Mobo_Core_Product_Exclusions' ) ) {
			return false;
		}
		if ( ! empty( $item ) && Mobo_Core_Product_Exclusions::is_payload_excluded( $item, false ) ) {
			return true;
		}
		return method_exists( 'Mobo_Core_Product_Exclusions', 'is_product_guid_excluded' ) && Mobo_Core_Product_Exclusions::is_product_guid_excluded( $guid );
	}
}
