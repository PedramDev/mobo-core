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

	/** @return bool */
	public static function is_held( $variation_id ) {
		$variation_id = absint( $variation_id );
		return $variation_id > 0 && '' !== trim( (string) get_post_meta( $variation_id, self::META, true ) );
	}

	/** @return void */
	private static function touch( $parent_id ) {
		if ( absint( $parent_id ) > 0 && function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( absint( $parent_id ) );
		}
	}
}
