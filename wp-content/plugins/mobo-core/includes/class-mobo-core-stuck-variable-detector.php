<?php
/**
 * Batch H: detector "Mobo product with variants still Simple and incomplete".
 *
 * A product whose conversion to Variable did not persist (the WooCommerce
 * term write is ignored by WooCommerce itself, a plugin rewrites the type, a
 * stale cache) stayed Simple with no variations and an incomplete marker -
 * e.g. bazhirca #131922 froze a Repair-all at 491/494 for days on 10.33.67.
 *
 * Kept as its own class so the Data Health files (batch E) stay untouched; it
 * can be registered there later as a detector (see find() / requeue()).
 *
 * Evidence of "has variants": variation attributes on the product
 * (_product_attributes is_variation=1) or Mobo variation map rows whose
 * parent is this product. Read-only SQL; requeue() never deletes anything.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class Mobo_Core_Stuck_Variable_Detector {

	const COUNT_TRANSIENT = 'mobo_core_stuck_variable_count';
	const ACTION          = 'mobo_core_requeue_stuck_variable';

	/**
	 * SQL selecting affected product ids (ordered, bounded).
	 *
	 * @param string $prefix Table prefix.
	 * @param int    $limit Limit.
	 * @return string
	 */
	public static function sql( $prefix, $limit = 200 ) {
		$p     = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $prefix );
		$limit = max( 1, min( 1000, absint( $limit ) ) );
		return "SELECT p.ID FROM {$p}posts p
			JOIN {$p}term_relationships r ON r.object_id = p.ID
			JOIN {$p}term_taxonomy tt ON tt.term_taxonomy_id = r.term_taxonomy_id AND tt.taxonomy = 'product_type'
			JOIN {$p}terms t ON t.term_id = tt.term_id AND t.slug = 'simple'
			JOIN {$p}mobo_product_map m ON m.wp_post_id = p.ID AND m.object_type = 'product'
			WHERE p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft')
			  AND ( m.sync_incomplete = 1 OR EXISTS ( SELECT 1 FROM {$p}postmeta i WHERE i.post_id = p.ID AND i.meta_key = 'mobo_sync_incomplete' AND i.meta_value = '1' ) )
			  AND NOT EXISTS ( SELECT 1 FROM {$p}posts v WHERE v.post_parent = p.ID AND v.post_type = 'product_variation' AND v.post_status <> 'trash' )
			  AND NOT EXISTS ( SELECT 1 FROM {$p}postmeta h WHERE h.post_id = p.ID AND h.meta_key = '_mbcore_attribute_hold' AND h.meta_value <> '' )
			  AND ( EXISTS ( SELECT 1 FROM {$p}postmeta a WHERE a.post_id = p.ID AND a.meta_key = '_product_attributes' AND a.meta_value LIKE '%is_variation\";i:1%' )
			     OR EXISTS ( SELECT 1 FROM {$p}mobo_product_map vm WHERE vm.object_type = 'variation' AND vm.parent_remote_guid = m.remote_guid ) )
			ORDER BY p.ID ASC LIMIT {$limit}";
	}

	/**
	 * Affected product ids.
	 *
	 * @param int $limit Limit.
	 * @return int[]
	 */
	public static function find( $limit = 200 ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}
		$table = $wpdb->prefix . 'mobo_product_map';
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return array();
		}
		$ids = $wpdb->get_col( self::sql( $wpdb->prefix, $limit ) );
		return array_values( array_map( 'absint', is_array( $ids ) ? $ids : array() ) );
	}

	/** @return int Cached count (1 h). */
	public static function cached_count() {
		$cached = self::cached();
		return absint( $cached['count'] );
	}

	/**
	 * L7: count and the first 10 IDs, cached together for 1 h, so the admin
	 * notice never runs the detector query on every wp-admin page.
	 *
	 * @return array{count:int,ids:int[]}
	 */
	public static function cached() {
		$value = get_transient( self::COUNT_TRANSIENT );
		if ( is_array( $value ) && isset( $value['count'], $value['ids'] ) ) {
			return array( 'count' => absint( $value['count'] ), 'ids' => array_map( 'absint', (array) $value['ids'] ) );
		}
		$found = self::find( 1000 );
		$value = array( 'count' => count( $found ), 'ids' => array_slice( $found, 0, 10 ) );
		set_transient( self::COUNT_TRANSIENT, $value, HOUR_IN_SECONDS );
		self::report( $found );
		return $value;
	}

	/**
	 * Report findings to the problem registry (and resolve the ones that
	 * cleared since the last refresh).
	 *
	 * @param int[] $found Affected product ids.
	 * @return void
	 */
	public static function report( $found ) {
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		foreach ( Mobo_Core_Problem_Report::open_items( 500 ) as $item ) {
			if ( 'product_variable_stuck_simple' === $item['code'] && ! in_array( absint( $item['objectId'] ), $found, true ) ) {
				Mobo_Core_Problem_Report::resolve( 'product_variable_stuck_simple', $item['objectId'], absint( $item['connectionId'] ) );
			}
		}
		foreach ( array_slice( $found, 0, 200 ) as $id ) {
			Mobo_Core_Problem_Report::record(
				'product_variable_stuck_simple',
				array(
					'severity'    => 'error',
					'scope'       => 'product',
					'object_type' => 'product',
					'object_id'   => absint( $id ),
					'title'       => 'محصول متغیر موبو هنوز «ساده» و ناقص است (تنوع‌ها ساخته نشده‌اند)',
					'detail'      => 'Mobo product with variant evidence is still WooCommerce Simple, incomplete and without variations.',
					'data'        => array( 'productType' => 'simple', 'variations' => 0, 'syncIncomplete' => true ),
				)
			);
		}
	}

	/**
	 * Re-queue affected products for a full snapshot: incomplete marker, the
	 * desired-state rebuild request and Sync Health "behind" (picked up by the
	 * catch-up/Sync path). Nothing is deleted.
	 *
	 * @param int[] $ids Product ids (empty = all affected, bounded).
	 * @return int Products re-queued.
	 */
	public static function requeue( $ids = array() ) {
		global $wpdb;
		$ids = empty( $ids ) ? self::find( 200 ) : array_values( array_intersect( array_map( 'absint', (array) $ids ), self::find( 1000 ) ) );
		$done = 0;
		foreach ( $ids as $id ) {
			$guid = (string) $wpdb->get_var( $wpdb->prepare( "SELECT remote_guid FROM {$wpdb->prefix}mobo_product_map WHERE wp_post_id = %d AND object_type = 'product' LIMIT 1", $id ) );
			update_post_meta( $id, 'mobo_sync_incomplete', '1' );
			update_post_meta( $id, '_mobo_desired_state_rebuild_pending', '1' );
			update_post_meta( $id, '_mobo_desired_state_rebuild_requested_at', gmdate( 'c' ) );
			if ( '' !== $guid && class_exists( 'Mobo_Core_Sync_Health' ) ) {
				Mobo_Core_Sync_Health::mark_behind( sanitize_text_field( $guid ), $id );
			}
			$done++;
		}
		delete_transient( self::COUNT_TRANSIENT );
		if ( $done > 0 && class_exists( 'Mobo_Core_Logger' ) ) {
			Mobo_Core_Logger::warning( 'Re-queued ' . $done . ' Mobo variable product(s) stuck as Simple for a full snapshot.', array( 'ids' => array_slice( $ids, 0, 50 ) ) );
		}
		return $done;
	}

	const AUTO_REQUEUE_OPTION = 'mobo_core_stuck_variable_auto_requeue_version';

	/** #92: one automatic re-queue per build, after the stamp. @return bool */
	public static function auto_requeue_due() {
		return defined( 'MOBO_CORE_VERSION' )
			&& MOBO_CORE_VERSION === trim( (string) get_option( 'mobo_core_db_version', '' ) )
			&& MOBO_CORE_VERSION !== (string) get_option( self::AUTO_REQUEUE_OPTION, '' );
	}

	/**
	 * #92: request an authoritative full snapshot (Revision Recovery, never
	 * destructive) for every stuck "variable still Simple + incomplete" product,
	 * once per build, and report them as problems. The admin button stays as a
	 * manual retry.
	 *
	 * @return int Products requested.
	 */
	public static function auto_requeue_once() {
		global $wpdb;
		update_option( self::AUTO_REQUEUE_OPTION, defined( 'MOBO_CORE_VERSION' ) ? MOBO_CORE_VERSION : '', false );
		$ids  = self::find( 200 );
		$done = 0;
		foreach ( $ids as $id ) {
			$guid = (string) $wpdb->get_var( $wpdb->prepare( "SELECT remote_guid FROM {$wpdb->prefix}mobo_product_map WHERE wp_post_id = %d AND object_type = 'product' LIMIT 1", $id ) );
			if ( '' === $guid ) {
				continue;
			}
			update_post_meta( $id, 'mobo_sync_incomplete', '1' );
			if ( class_exists( 'Mobo_Core_Revision_Recovery' ) && Mobo_Core_Revision_Recovery::request_full_snapshot( sanitize_text_field( $guid ), $id, 'stuck_variable_simple' ) ) {
				$done++;
			}
		}
		self::report( $ids );
		delete_transient( self::COUNT_TRANSIENT );
		if ( $done > 0 && class_exists( 'Mobo_Core_Logger' ) ) {
			Mobo_Core_Logger::warning( 'Requested a full Source snapshot for ' . $done . ' Mobo variable product(s) stuck as Simple (one automatic re-queue after the update).', array( 'ids' => array_slice( $ids, 0, 50 ) ) );
		}
		return $done;
	}

	/** wp-admin hooks. */
	public static function register_admin_hooks() {
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_requeue' ) );
	}

	/** Notice with count + one-click re-queue (manage_options). */
	public static function render_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( isset( $_GET['mobo_stuck_variable_requeued'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( '%d محصول برای دریافت دوباره کامل از منبع در صف قرار گرفت.', absint( $_GET['mobo_stuck_variable_requeued'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		$cached = self::cached();
		$count  = absint( $cached['count'] );
		if ( $count <= 0 ) {
			return;
		}
		$ids   = array_slice( $cached['ids'], 0, 10 );
		$links = array();
		foreach ( $ids as $id ) {
			$links[] = '<a href="' . esc_url( get_edit_post_link( $id ) ) . '">#' . absint( $id ) . '</a>';
		}
		echo '<div class="notice notice-warning"><p><strong>موبو: ' . absint( $count ) . ' محصول متغیر موبو هنوز «ساده» و ناقص مانده است</strong> (تنوع‌ها ساخته نشده‌اند و محصول قابل خرید نیست): ' . implode( '، ', $links ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<p><button type="submit" class="button button-primary">دریافت دوباره این محصولات از منبع</button> <span class="description">اگر بعد از آن هم ساده بمانند، احتمالاً افزونه دیگری نوع محصول را تغییر می‌دهد؛ گزارش خطای همگام‌سازی نام آن را نشان می‌دهد.</span></p></form></div>';
	}

	/** admin-post handler. */
	public static function handle_requeue() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی کافی ندارید.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$done = self::requeue();
		wp_safe_redirect( add_query_arg( 'mobo_stuck_variable_requeued', $done, wp_get_referer() ? wp_get_referer() : admin_url() ) );
		exit;
	}
}
