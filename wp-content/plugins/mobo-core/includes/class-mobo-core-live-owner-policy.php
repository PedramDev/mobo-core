<?php
/**
 * Which Woo object may own a remote identity (batch E addition).
 *
 * After a WooCommerce "Duplicate" the original (lower ID, often trashed or left
 * as a draft) kept the Source GUID while the live copy was marked as a duplicate
 * and taken off sale. A dormant object (trash, draft, auto-draft, or a variation
 * under such a parent) is not ownership evidence against a live one: the live
 * product is what customers buy and what Source updates must reach.
 *
 * PHP 7.4 compatible.
 *
 * @package MoboCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Live_Owner_Policy {

	const LIVE_STATUSES    = array( 'publish', 'private', 'pending', 'future' );
	const DORMANT_STATUSES = array( 'trash', 'draft', 'auto-draft' );

	/**
	 * Pure: classify one status pair (object, parent for variations).
	 *
	 * @param string      $status Object status.
	 * @param string|null $parent_status Parent status for a variation, null otherwise.
	 * @return string live|dormant|other
	 */
	public static function classify( $status, $parent_status = null ) {
		$status = sanitize_key( (string) $status );
		if ( null !== $parent_status ) {
			$parent = self::classify( $parent_status );
			if ( 'dormant' === $parent ) {
				return 'dormant';
			}
			if ( 'live' !== $parent ) {
				return 'other';
			}
		}
		if ( in_array( $status, self::LIVE_STATUSES, true ) ) {
			return 'live';
		}
		return in_array( $status, self::DORMANT_STATUSES, true ) ? 'dormant' : 'other';
	}

	/**
	 * @param int $post_id Product or variation id.
	 * @return string live|dormant|other ('other' for missing posts).
	 */
	public static function state( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id <= 0 || ! function_exists( 'get_post_status' ) || ! function_exists( 'get_post_type' ) ) {
			return 'other';
		}
		$status = get_post_status( $post_id );
		if ( false === $status ) {
			return 'other';
		}
		$parent_status = null;
		if ( 'product_variation' === get_post_type( $post_id ) && function_exists( 'wp_get_post_parent_id' ) ) {
			$parent        = absint( wp_get_post_parent_id( $post_id ) );
			$parent_status = $parent > 0 ? (string) get_post_status( $parent ) : '';
		}
		return self::classify( (string) $status, $parent_status );
	}

	/**
	 * Whether $owner's claim on an identity must yield to the live $candidate.
	 *
	 * @param int $owner Current owner id.
	 * @param int $candidate Candidate id.
	 * @return bool
	 */
	public static function owner_yields_to( $owner, $candidate ) {
		$owner     = absint( $owner );
		$candidate = absint( $candidate );
		if ( $owner <= 0 || $candidate <= 0 || $owner === $candidate ) {
			return false;
		}
		return 'dormant' === self::state( $owner ) && 'live' === self::state( $candidate );
	}
}
