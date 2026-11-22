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
 *   - older ones (up to 30 days) are held for the administrator (held_stale, with
 *     Send/Dismiss) and their queue row - e.g. one inherited from 10.33.67 - is
 *     removed, so "no automatic purchase" is true (G1: one decision per order).
 *   Age = payment time, else creation time: the same rule the queue processor
 *   applies to rows queued by 10.33.67.
 *
 * Before the stamp, Custom Storage owner rows do not exist yet, so a checkout in
 * the gap captured its line items as "not Mobo" (connection 0) for good. Such
 * negative captures written after the gap began are cleared when the product IS
 * Mobo-owned now, so the validator re-resolves them (live env-A a3 finding).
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
	const GAP_MARGIN     = 300;     // seconds: orders just before the recorded gap start go to review only.
	const OPTION_GAP_STARTED = 'mobo_core_upgrade_gap_started_at';
	const IDENTITY_META_KEYS = array(
		'_mobo_identity_captured',
		'_mobo_identity_is_mobo',
		'_mobo_identity_product_guid',
		'_mobo_identity_variant_guid',
		'_mobo_identity_portal_product_id',
		'_mobo_identity_portal_variant_id',
		'_mobo_identity_sku',
		'_mobo_identity_captured_at',
		'_mobo_identity_connection_id',
	);

	/**
	 * Pure: whether a captured line-item identity is a stale gap negative.
	 *
	 * @param string $captured     _mobo_identity_captured.
	 * @param string $is_mobo      _mobo_identity_is_mobo.
	 * @param int    $connection   _mobo_identity_connection_id.
	 * @param int    $captured_at  _mobo_identity_captured_at.
	 * @param int    $gap_started  mobo_core_upgrade_gap_started_at (0 = unknown).
	 * @param bool   $mobo_now     The product is Mobo-owned now.
	 * @return bool
	 */
	public static function is_stale_gap_negative( $captured, $is_mobo, $connection, $captured_at, $gap_started, $mobo_now ) {
		return 'yes' === (string) $captured && 'yes' !== (string) $is_mobo && absint( $connection ) <= 0
			&& absint( $gap_started ) > 0 && absint( $captured_at ) >= absint( $gap_started ) && (bool) $mobo_now;
	}

	/**
	 * Pure: classify one order for the catch-up.
	 *
	 * @param int  $created_at   Order creation time (unix).
	 * @param int  $now          Now (unix).
	 * @param bool $has_mobo     Order has at least one Mobo line item.
	 * @param bool $has_status   _mobo_order_submit_status already present.
	 * @return string queue|review|skip
	 */
	public static function classify( $created_at, $now, $has_mobo, $has_status, $gap_started = 0 ) {
		$created_at  = absint( $created_at );
		$now         = absint( $now );
		$gap_started = absint( $gap_started );
		if ( ! $has_mobo || $has_status || $created_at <= 0 || $created_at > $now + 300 ) {
			return 'skip';
		}
		/* Audit H4: only the update gap. No recorded gap = nothing to catch up;
		 * orders from before it were 10.33.67's (or the merchant's) to handle. */
		if ( $gap_started <= 0 || $created_at < $gap_started - self::GAP_MARGIN ) {
			return 'skip';
		}
		$age = $now - $created_at;
		/* Never auto-buy an order created before the gap started (margin = review). */
		if ( $created_at >= $gap_started && $age <= self::AUTO_WINDOW ) {
			return 'queue';
		}
		return $age <= self::REVIEW_WINDOW ? 'review' : 'skip';
	}

	/** Whether the one-time job still has to run. @return bool */
	public static function due() {
		/* After the stamp only: the gap is over, Custom Storage ownership exists. */
		return false === get_option( self::OPTION_DONE, false )
			&& defined( 'MOBO_CORE_VERSION' ) && MOBO_CORE_VERSION === trim( (string) get_option( 'mobo_core_db_version', '' ) )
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
		$now         = time();
		$gap_started = absint( get_option( self::OPTION_GAP_STARTED, 0 ) );
		/* Audit H4: no recorded gap, or automatic ordering off for every Connection:
		 * nothing to queue and no "placed during the update" notes. */
		$auto_order = class_exists( 'Mobo_Core_Order_Submission_Policy' ) && ( method_exists( 'Mobo_Core_Order_Submission_Policy', 'is_enabled_for_any_connection' )
			? Mobo_Core_Order_Submission_Policy::is_enabled_for_any_connection()
			: Mobo_Core_Order_Submission_Policy::is_enabled() );
		if ( $gap_started <= 0 || ! $auto_order ) {
			$result['status'] = $gap_started <= 0 ? 'no-gap' : 'auto-order-off';
			update_option( self::OPTION_RESULT, $result, false );
			update_option( self::OPTION_DONE, $now, false );
			return $result;
		}
		/* meta_key + meta_compare shortcut: honoured by both HPOS (OrdersTableQuery
		 * remap) and the CPT store (WP_Query); a nested meta_query is not (CPT). */
		$ids = wc_get_orders(
			array(
				'status'       => array( 'processing' ),
				'limit'        => self::SCAN_LIMIT,
				'return'       => 'ids',
				'orderby'      => 'ID',
				'order'        => 'DESC',
				/* 30-day window; classify() applies the gap on the payment-time reference. */
				'date_created' => '>' . ( $now - self::REVIEW_WINDOW ),
				'meta_key'     => '_mobo_order_submit_status', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time bounded catch-up.
				'meta_compare' => 'NOT EXISTS',
			)
		);
		$ids       = is_array( $ids ) ? array_values( array_filter( array_map( 'absint', $ids ) ) ) : array();
		$validator = class_exists( 'Mobo_Core_Checkout_Validator' ) ? new Mobo_Core_Checkout_Validator() : null;
		$review    = get_option( self::OPTION_REVIEW, array() );
		$review    = is_array( $review ) ? $review : array();
		$result['identityReset'] = array();
		foreach ( $ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$result['scanned']++;
			if ( self::reset_stale_gap_identities( $order ) ) {
				$result['identityReset'][] = $order_id;
				$order = wc_get_order( $order_id );
				if ( ! $order instanceof WC_Order ) {
					continue;
				}
			}
			/* One decision per order: anything the validator already decided (queued,
			 * held_stale by the legacy queued-order hold, review) is never touched.
			 * Age/gap reference = payment time, else creation time (G1 money rule:
			 * submission is triggered at payment). */
			$decided = '' !== (string) $order->get_meta( '_mobo_order_submit_status', true )
				|| 'yes' === (string) $order->get_meta( '_mobo_order_requires_review', true )
				|| 'yes' === (string) $order->get_meta( '_mobo_order_window_checked', true ); /* money: migration-window catch-up already decided it */
			$class = self::classify( self::order_age_reference( $order ), $now, self::order_has_mobo_items( $order ), $decided, $gap_started );
			if ( 'queue' === $class && $validator && method_exists( $validator, 'handle_scheduled_order_queue' ) ) {
				$validator->handle_scheduled_order_queue( $order_id, array( 'source' => 'post-upgrade-catchup' ) );
				$result['queued'][] = $order_id;
			} elseif ( 'review' === $class && $validator && method_exists( $validator, 'hold_order_for_upgrade_review' ) ) {
				/* Held (Send/Dismiss notice) and dequeued; remote evidence is left to
				 * reconciliation and gets no misleading note. */
				if ( $validator->hold_order_for_upgrade_review( $order_id, 'post_upgrade_catchup' ) ) {
					$result['review'][] = $order_id;
				} else {
					$result['notHeld'][] = $order_id;
				}
			} elseif ( 'review' === $class || 'queue' === $class ) {
				/* No validator: nothing can buy it automatically in this request either. */
				$review[ $order_id ] = $now;
				$result['review'][]  = $order_id;
				$order->add_order_note( 'موبو: این سفارش در فاصله به‌روزرسانی افزونه ثبت شده و برای خرید خودکار در صف قرار نگرفت. لطفاً سفارش را دستی بررسی کنید.' );
			}
		}
		update_option( self::OPTION_REVIEW, array_slice( $review, -100, null, true ), false );
		$result['status'] = 'done';
		update_option( self::OPTION_RESULT, $result, false );
		update_option( self::OPTION_DONE, $now, false );
		return $result;
	}

	/**
	 * Clear stale gap-negative identity captures on an order's line items.
	 *
	 * @param WC_Order $order Order.
	 * @return bool True when at least one item was reset.
	 */
	private static function reset_stale_gap_identities( $order ) {
		$gap_started = absint( get_option( self::OPTION_GAP_STARTED, 0 ) );
		if ( $gap_started <= 0 || ! class_exists( 'Mobo_Core_Product_Identity_Policy' ) ) {
			return false;
		}
		$reset = false;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) || ! method_exists( $item, 'get_product_id' ) ) {
				continue;
			}
			$variation = method_exists( $item, 'get_variation_id' ) ? absint( $item->get_variation_id() ) : 0;
			$mobo_now  = ( $variation > 0 && Mobo_Core_Product_Identity_Policy::is_mobo_object_id( $variation ) )
				|| Mobo_Core_Product_Identity_Policy::is_mobo_object_id( absint( $item->get_product_id() ) );
			if ( ! self::is_stale_gap_negative( $item->get_meta( '_mobo_identity_captured', true ), $item->get_meta( '_mobo_identity_is_mobo', true ), absint( $item->get_meta( '_mobo_identity_connection_id', true ) ), absint( $item->get_meta( '_mobo_identity_captured_at', true ) ), $gap_started, $mobo_now ) ) {
				continue;
			}
			foreach ( self::IDENTITY_META_KEYS as $key ) {
				$item->delete_meta_data( $key );
			}
			$item->save();
			$reset = true;
		}
		if ( $reset ) {
			$order->add_order_note( 'موبو: شناسه آیتم‌های این سفارش در فاصله به‌روزرسانی افزونه قابل تشخیص نبود؛ پس از پایان به‌روزرسانی دوباره بررسی شد.' );
		}
		return $reset;
	}

	/**
	 * Payment time, else creation time (the validator's order age reference).
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	private static function order_age_reference( $order ) {
		foreach ( array( 'get_date_paid', 'get_date_created' ) as $getter ) {
			if ( method_exists( $order, $getter ) ) {
				$date = $order->{$getter}();
				if ( is_object( $date ) && method_exists( $date, 'getTimestamp' ) && $date->getTimestamp() > 0 ) {
					return (int) $date->getTimestamp();
				}
			}
		}
		return 0;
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
