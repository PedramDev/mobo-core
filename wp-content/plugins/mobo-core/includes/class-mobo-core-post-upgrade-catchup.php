<?php
/**
 * Batch G2: one-time post-upgrade order catch-up.
 *
 * Between the 10.34.77 file swap and the migration creating the Connection
 * tables, orders that reached "processing" could not be queued for automatic Mobo
 * submission (no durable queue/Connection storage yet). This job runs once, inside
 * the budgeted runner slice under the migration mutex, after the migration is
 * stamped:
 *   - processing orders with Mobo line items and NO _mobo_order_submit_status,
 *     created within the last 24 h, are handed to the normal queue path
 *     (Mobo_Core_Checkout_Validator::handle_scheduled_order_queue(), which
 *     re-checks scope, ownership and the per-Connection auto-order setting);
 *   - older ones (up to 30 days) are listed for admin review and NEVER auto-bought.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Post_Upgrade_Catchup {

	const OPTION_DONE    = 'mobo_core_post_upgrade_order_catchup_done';
	const OPTION_RESULT  = 'mobo_core_post_upgrade_order_catchup_result';
	const OPTION_REVIEW  = 'mobo_core_post_upgrade_review_orders';
	const AUTO_WINDOW    = 86400;   // 24 h: still eligible for automatic submission.
	const REVIEW_WINDOW  = 2592000; // 30 days: older processing orders are ignored.
	const SCAN_LIMIT     = 200;

	/**
	 * Pure: classify one order for the catch-up.
	 *
	 * @param int  $created_at   Order creation time (unix).
	 * @param int  $now          Now (unix).
	 * @param bool $has_mobo     Order has at least one Mobo line item.
	 * @param bool $has_status   _mobo_order_submit_status already present.
	 * @return string queue|review|skip
	 */
	public static function classify( $created_at, $now, $has_mobo, $has_status ) {
		$created_at = absint( $created_at );
		$now        = absint( $now );
		if ( ! $has_mobo || $has_status || $created_at <= 0 || $created_at > $now + 300 ) {
			return 'skip';
		}
		$age = $now - $created_at;
		if ( $age <= self::AUTO_WINDOW ) {
			return 'queue';
		}
		return $age <= self::REVIEW_WINDOW ? 'review' : 'skip';
	}

	/** Whether the one-time job still has to run. @return bool */
	public static function due() {
		return false === get_option( self::OPTION_DONE, false )
			&& absint( get_option( 'mobo_core_103412_connection_migrated_at', 0 ) ) > 0
			&& function_exists( 'wc_get_orders' );
	}

	/**
	 * Run the catch-up once. Bounded to SCAN_LIMIT orders.
	 *
	 * @return array Summary.
	 */
	public static function run() {
		$result = array( 'status' => 'skipped', 'scanned' => 0, 'queued' => array(), 'review' => array(), 'at' => time() );
		if ( ! self::due() ) {
			return $result;
		}
		$now = time();
		/* meta_key + meta_compare shortcut: honoured by both HPOS (OrdersTableQuery
		 * remap) and the CPT store (WP_Query); a nested meta_query is not (CPT). */
		$ids = wc_get_orders(
			array(
				'status'       => array( 'processing' ),
				'limit'        => self::SCAN_LIMIT,
				'return'       => 'ids',
				'orderby'      => 'ID',
				'order'        => 'DESC',
				'date_created' => '>' . ( $now - self::REVIEW_WINDOW ),
				'meta_key'     => '_mobo_order_submit_status', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time bounded catch-up.
				'meta_compare' => 'NOT EXISTS',
			)
		);
		$ids       = is_array( $ids ) ? array_values( array_filter( array_map( 'absint', $ids ) ) ) : array();
		$validator = class_exists( 'Mobo_Core_Checkout_Validator' ) ? new Mobo_Core_Checkout_Validator() : null;
		$review    = get_option( self::OPTION_REVIEW, array() );
		$review    = is_array( $review ) ? $review : array();
		foreach ( $ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$result['scanned']++;
			$created  = $order->get_date_created();
			$class    = self::classify( $created ? $created->getTimestamp() : 0, $now, self::order_has_mobo_items( $order ), '' !== (string) $order->get_meta( '_mobo_order_submit_status', true ) );
			if ( 'queue' === $class && $validator && method_exists( $validator, 'handle_scheduled_order_queue' ) ) {
				$validator->handle_scheduled_order_queue( $order_id, array( 'source' => 'post-upgrade-catchup' ) );
				$result['queued'][] = $order_id;
			} elseif ( 'review' === $class || ( 'queue' === $class && ! $validator ) ) {
				$review[ $order_id ] = $now;
				$result['review'][]  = $order_id;
				$order->add_order_note( 'موبو: این سفارش در فاصله به‌روزرسانی افزونه ثبت شده و برای خرید خودکار در صف قرار نگرفت. به‌دلیل گذشت بیش از ۲۴ ساعت، خرید خودکار انجام نمی‌شود؛ لطفاً سفارش را دستی بررسی کنید.' );
			}
		}
		update_option( self::OPTION_REVIEW, array_slice( $review, -100, null, true ), false );
		$result['status'] = 'done';
		update_option( self::OPTION_RESULT, $result, false );
		update_option( self::OPTION_DONE, $now, false );
		return $result;
	}

	/** @param WC_Order $order Order. @return bool */
	private static function order_has_mobo_items( $order ) {
		if ( ! class_exists( 'Mobo_Core_Product_Identity_Policy' ) ) {
			return false;
		}
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) ) {
				continue;
			}
			$variation = method_exists( $item, 'get_variation_id' ) ? absint( $item->get_variation_id() ) : 0;
			if ( ( $variation > 0 && Mobo_Core_Product_Identity_Policy::is_mobo_object_id( $variation ) )
				|| Mobo_Core_Product_Identity_Policy::is_mobo_object_id( absint( $item->get_product_id() ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Admin notice for orders that need manual review. @return void */
	public static function render_admin_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$review = get_option( self::OPTION_REVIEW, array() );
		if ( ! is_array( $review ) || empty( $review ) ) {
			return;
		}
		$links = array();
		foreach ( array_slice( array_keys( $review ), 0, 20 ) as $order_id ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null;
			if ( $order instanceof WC_Order && $order->has_status( 'processing' ) ) {
				$links[] = '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>';
			}
		}
		if ( empty( $links ) ) {
			delete_option( self::OPTION_REVIEW );
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html( 'موبو: سفارش‌های زیر در فاصله به‌روزرسانی افزونه ثبت شده‌اند و خرید خودکار برایشان انجام نمی‌شود؛ لطفاً دستی بررسی کنید:' ) . ' ' . implode( '، ', $links ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	}
}
