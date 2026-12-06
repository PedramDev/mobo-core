<?php
/**
 * Pure stock decisions for Mobo-managed products and variations.
 *
 * Owner rules:
 * - Source stock 0 (or a negative balance) is ALWAYS out of stock. Backorders are
 *   forced to 'no' on every Mobo-managed object, so WooCommerce can never turn a
 *   zero quantity into 'onbackorder' (B13).
 * - An explicit Source stock null (or '') means UNLIMITED (Portal contract D3: a
 *   present "stock": null is a value, unlimited): manage_stock=no + instock, on new
 *   and existing objects alike (10.34.91, owner decision; the 10.34.75-10.34.90
 *   rule treated it as unknown).
 * - Unknown stock (the stock field ABSENT) never makes a NEW product/variation
 *   purchasable without limit: it is created out of stock until the Source sends a
 *   value. An EXISTING object keeps its last known stock state (B16).
 * - An object the Source hides/deactivates is persisted out of stock in the database
 *   (manage_stock=no, stock_status=outofstock) so feeds, lookup tables and REST see the
 *   same state as the storefront. The natural (Source) state is remembered separately
 *   and restored when the Source publishes the object again (B14).
 *
 * A state is array( 'manage' => bool, 'qty' => int|null, 'status' => string ).
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Stock_Policy {

	const SOURCE_NUMERIC     = 'api-stock';
	const SOURCE_UNKNOWN_NEW = 'api-unknown-stock-new';
	const SOURCE_UNKNOWN_KEPT = 'api-unknown-stock-kept';
	const SOURCE_UNLIMITED   = 'api-unlimited-stock';

	/**
	 * Normalize an arbitrary state array.
	 *
	 * @param mixed $state State.
	 * @return array
	 */
	public static function normalize_state( $state ) {
		$state  = is_array( $state ) ? $state : array();
		$manage = ! empty( $state['manage'] );
		$qty    = isset( $state['qty'] ) && is_numeric( $state['qty'] ) ? (int) $state['qty'] : null;
		$status = isset( $state['status'] ) ? (string) $state['status'] : '';
		if ( ! in_array( $status, array( 'instock', 'outofstock' ), true ) ) {
			/* 'onbackorder' (or anything unknown) is never a valid Mobo state. */
			$status = 'outofstock';
		}
		if ( $manage ) {
			if ( null === $qty ) {
				$qty = 0;
			}
			$status = $qty > 0 ? 'instock' : 'outofstock';
		} else {
			$qty = null;
		}
		return array(
			'manage' => $manage,
			'qty'    => $qty,
			'status' => $status,
		);
	}

	/**
	 * Natural (Source-driven) state for a Source stock value.
	 *
	 * @param int|null $quantity Normalized Source quantity; null = unknown or unlimited.
	 * @param bool     $has_known_state Whether Mobo already applied a stock state to the object.
	 * @param array    $current Current natural state of the object.
	 * @param bool     $unlimited The Source sent an explicit null (unlimited); ignored
	 *                            when a quantity is given.
	 * @return array State plus 'source' diagnostic code.
	 */
	public static function natural_state( $quantity, $has_known_state, $current, $unlimited = false ) {
		if ( null === $quantity && $unlimited ) {
			return array(
				'manage' => false,
				'qty'    => null,
				'status' => 'instock',
				'source' => self::SOURCE_UNLIMITED,
			);
		}

		if ( null !== $quantity ) {
			$quantity = max( 0, (int) $quantity );
			return array(
				'manage' => true,
				'qty'    => $quantity,
				'status' => $quantity > 0 ? 'instock' : 'outofstock',
				'source' => self::SOURCE_NUMERIC,
			);
		}

		if ( ! $has_known_state ) {
			return array(
				'manage' => false,
				'qty'    => null,
				'status' => 'outofstock',
				'source' => self::SOURCE_UNKNOWN_NEW,
			);
		}

		$kept           = self::normalize_state( $current );
		$kept['source'] = self::SOURCE_UNKNOWN_KEPT;
		return $kept;
	}

	/**
	 * State that is written to WooCommerce for a natural state.
	 *
	 * @param array $natural Natural state.
	 * @param bool  $blocked Whether the Source hides/deactivates the object.
	 * @return array
	 */
	public static function persisted_state( $natural, $blocked ) {
		if ( $blocked ) {
			return array(
				'manage' => false,
				'qty'    => null,
				'status' => 'outofstock',
			);
		}
		return self::normalize_state( $natural );
	}

	/**
	 * WooCommerce's "Out of stock threshold" (woocommerce_notify_no_stock_amount).
	 *
	 * @return int
	 */
	public static function out_of_stock_threshold() {
		if ( ! function_exists( 'get_option' ) ) {
			return 0;
		}
		return abs( (int) get_option( 'woocommerce_notify_no_stock_amount', 0 ) ); /* same as WooCommerce's absint() */
	}

	/**
	 * Stock status WooCommerce persists for a state. On every save,
	 * WC_Product::validate_props() sets a stock-managed object to 'instock' only when
	 * its quantity is above the store's out-of-stock threshold (backorders are always
	 * 'no' here), so a quantity at or below the threshold is saved 'outofstock'.
	 * Writing or expecting anything else never converges (10.34.84).
	 *
	 * @param array    $state State.
	 * @param int|null $threshold Threshold; null reads the store option.
	 * @return string
	 */
	public static function woo_status( $state, $threshold = null ) {
		$state = self::normalize_state( $state );
		if ( ! $state['manage'] ) {
			return $state['status'];
		}
		$threshold = null === $threshold ? self::out_of_stock_threshold() : max( 0, (int) $threshold );
		return $state['qty'] > $threshold ? 'instock' : 'outofstock';
	}

	/**
	 * Whether the current WooCommerce stock props equal the desired persisted state.
	 *
	 * @param array  $current Current props: manage, qty, status, backorders.
	 * @param array  $desired Desired persisted state.
	 * @param int|null $threshold Out-of-stock threshold; null reads the store option.
	 * @return bool
	 */
	public static function props_match( $current, $desired, $threshold = null ) {
		$current = is_array( $current ) ? $current : array();
		$desired = self::normalize_state( $desired );
		$manage  = ! empty( $current['manage'] );
		$status  = isset( $current['status'] ) ? (string) $current['status'] : '';
		if ( $manage !== $desired['manage'] || $status !== self::woo_status( $desired, $threshold ) ) {
			return false;
		}
		if ( ! $desired['manage'] ) {
			return true;
		}
		$qty        = isset( $current['qty'] ) && is_numeric( $current['qty'] ) ? (int) $current['qty'] : null;
		$backorders = isset( $current['backorders'] ) ? (string) $current['backorders'] : 'no';
		return null !== $qty && $qty === $desired['qty'] && 'no' === $backorders;
	}
}
