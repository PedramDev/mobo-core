<?php
/**
 * Audit-3: record the desired Source revision when an event is ACCEPTED.
 *
 * revisionConvergence compares desired vs applied revisions in Custom Storage.
 * desired_revision used to move only when product sync processed an event, so an
 * accepted-but-unprocessed event never made "converged" false. At intake (after
 * the durable queue insert) the product's desired revision is raised with
 * Product_State_Repository::mark_desired() (one bounded upsert per product; an
 * UpdateVariant raises its parent product, whose desired revision already covers
 * variant revisions). Product sync later moves applied_revision (GREATEST merge),
 * so converged means "everything received is applied".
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

	const MAX_TARGETS = 200;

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
			$marker = static function () use ( $t, $payload ) {
				$repo = new Mobo_Core_Product_State_Repository();
				$done = 0;
				foreach ( $t['targets'] as $guid => $item ) {
					if ( self::excluded( $guid, $item ) ) {
						continue;
					}
					$rev = ! empty( $item ) ? self::revision( $item, $payload ) : $t['revision'];
					if ( $rev > 0 && $repo->mark_desired( $guid, $rev ) ) {
						$done++;
					}
				}
				return $done;
			};
			return class_exists( 'Mobo_Core_Connection_Context' )
				? absint( Mobo_Core_Connection_Context::run( $connection_id, $marker ) )
				: absint( $marker() );
		} catch ( Throwable $e ) {
			return 0;
		}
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
