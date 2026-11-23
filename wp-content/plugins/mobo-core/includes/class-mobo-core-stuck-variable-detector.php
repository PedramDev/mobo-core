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

	/* Staging retest: right after the post-upgrade one-time resend, variable
	 * products are created Simple first and their variants arrive moments later;
	 * reporting them as ERROR held the Backend soak. A candidate is only an error
	 * when nothing is in flight for it and the grace has passed. */
	const GRACE_SECONDS        = 1800;
	const REFRESH_INTERVAL     = 300;
	const REFRESH_OPTION       = 'mobo_core_stuck_variable_refreshed_at';
	const CLASS_IN_FLIGHT      = 'in_flight';
	const CLASS_GRACE          = 'grace';
	const CLASS_RECOVERING     = 'recovering';
	const CLASS_STUCK          = 'stuck';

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

	/**
	 * Pure: classify one candidate from its in-flight signals.
	 *
	 * @param array $signals pendingEvents(bool), revisionBehind(bool), lastReceivedAt(int unix), snapshotRequested(bool).
	 * @param int   $now     Unix time.
	 * @param int   $grace   Grace seconds after the last delivery.
	 * @return string in_flight|grace|recovering|stuck
	 */
	public static function classify( $signals, $now, $grace = self::GRACE_SECONDS ) {
		$signals = is_array( $signals ) ? $signals : array();
		if ( ! empty( $signals['pendingEvents'] ) || ! empty( $signals['revisionBehind'] ) ) {
			return self::CLASS_IN_FLIGHT;
		}
		$last = absint( $signals['lastReceivedAt'] ?? 0 );
		if ( $last > 0 && absint( $now ) - $last < absint( $grace ) ) {
			return self::CLASS_GRACE;
		}
		if ( ! empty( $signals['snapshotRequested'] ) ) {
			return self::CLASS_RECOVERING;
		}
		return self::CLASS_STUCK;
	}

	/** Pure: problem severity for a class ('' = not reported). @return string */
	public static function severity_for( $class ) {
		if ( self::CLASS_STUCK === $class ) {
			return 'error';
		}
		if ( self::CLASS_GRACE === $class || self::CLASS_RECOVERING === $class ) {
			return 'warn';
		}
		return '';
	}

	/**
	 * In-flight signals for candidates (batched, bounded): pending/processing
	 * events for the GUID, revision lag of the product or its variants, the
	 * last delivery time, and an open full-snapshot request.
	 *
	 * @param int[] $ids Candidate product ids.
	 * @return array<int,array> id => signals
	 */
	public static function signals_for( $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
		$out = array();
		if ( empty( $ids ) || ! isset( $wpdb ) ) {
			return $out;
		}
		$ph   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT wp_post_id, remote_guid, connection_id FROM {$wpdb->prefix}mobo_product_map WHERE object_type = 'product' AND wp_post_id IN ({$ph})", $ids ), ARRAY_A );
		$guid_of = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$guid = (string) ( $r['remote_guid'] ?? '' );
			if ( '' !== $guid ) {
				$guid_of[ absint( $r['wp_post_id'] ) ] = $guid;
			}
			$out[ absint( $r['wp_post_id'] ) ] = array( 'guid' => $guid, 'pendingEvents' => false, 'revisionBehind' => false, 'lastReceivedAt' => 0, 'snapshotRequested' => false );
		}
		$guids = array_values( array_unique( array_values( $guid_of ) ) );
		if ( empty( $guids ) ) {
			return $out;
		}
		$gph = implode( ',', array_fill( 0, count( $guids ), '%s' ) );
		$pending = array();
		if ( class_exists( 'Mobo_Core_Sync_Event_Store' ) ) {
			$t = Mobo_Core_Sync_Event_Store::table_name();
			$wpdb->last_error = '';
			$found = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT entity_guid FROM {$t} WHERE status IN ('pending','processing') AND entity_guid IN ({$gph})", $guids ) );
			foreach ( is_array( $found ) ? $found : array() as $g ) {
				$pending[ (string) $g ] = true;
			}
		}
		$state = array();
		foreach ( array( 'Mobo_Core_Product_State_Repository', 'Mobo_Core_Variant_State_Repository' ) as $repo ) {
			if ( ! class_exists( $repo ) ) {
				continue;
			}
			$t = call_user_func( array( $repo, 'table_name' ) );
			$wpdb->last_error = '';
			$rs = $wpdb->get_results( $wpdb->prepare( "SELECT product_guid, MAX(desired_revision > applied_revision) AS behind, MAX(last_received_at) AS received FROM {$t} WHERE product_guid IN ({$gph}) GROUP BY product_guid", $guids ), ARRAY_A );
			if ( '' !== (string) $wpdb->last_error || ! is_array( $rs ) ) {
				continue;
			}
			foreach ( $rs as $r ) {
				$g = (string) $r['product_guid'];
				$received = ! empty( $r['received'] ) ? (int) strtotime( (string) $r['received'] . ' UTC' ) : 0;
				$state[ $g ] = array(
					'behind'   => ! empty( $state[ $g ]['behind'] ) || ! empty( $r['behind'] ),
					'received' => max( absint( $state[ $g ]['received'] ?? 0 ), max( 0, $received ) ),
				);
			}
		}
		$requests = class_exists( 'Mobo_Core_Revision_Recovery' ) && method_exists( 'Mobo_Core_Revision_Recovery', 'requests' ) ? (array) Mobo_Core_Revision_Recovery::requests() : array();
		foreach ( $guid_of as $id => $g ) {
			$out[ $id ]['pendingEvents']     = isset( $pending[ $g ] );
			$out[ $id ]['revisionBehind']    = ! empty( $state[ $g ]['behind'] );
			$out[ $id ]['lastReceivedAt']    = absint( $state[ $g ]['received'] ?? 0 );
			$out[ $id ]['snapshotRequested'] = isset( $requests[ $g ] );
		}
		return $out;
	}

	/**
	 * Classify candidates: id => class.
	 *
	 * @param int[] $found Candidate ids.
	 * @return array<int,string>
	 */
	public static function classify_found( $found ) {
		$found   = array_values( array_map( 'absint', (array) $found ) );
		$signals = self::signals_for( array_slice( $found, 0, 200 ) );
		$now     = time();
		$out     = array();
		foreach ( $found as $id ) {
			$out[ $id ] = isset( $signals[ $id ] ) ? self::classify( $signals[ $id ], $now ) : self::CLASS_STUCK;
		}
		return $out;
	}

	/**
	 * Refresh the detector (find, classify, report, cache). Bounded: at most 1000
	 * candidates, signals for 200.
	 *
	 * @return array{count:int,ids:int[],inFlight:int}
	 */
	public static function refresh() {
		$found   = self::find( 1000 );
		$classes = self::classify_found( $found );
		$stuck   = array_keys( array_filter( $classes, static function ( $c ) { return self::CLASS_STUCK === $c; } ) );
		$value   = array( 'count' => count( $stuck ), 'ids' => array_slice( $stuck, 0, 10 ), 'inFlight' => count( $found ) - count( $stuck ) );
		set_transient( self::COUNT_TRANSIENT, $value, HOUR_IN_SECONDS );
		update_option( self::REFRESH_OPTION, time(), false );
		self::report( $found, $classes );
		return $value;
	}

	/**
	 * Cron path: refresh every REFRESH_INTERVAL so a resolved problem clears within
	 * minutes and the Health report is current (not only on admin page loads).
	 *
	 * @param int|null $now Unix time.
	 * @return bool Whether it refreshed.
	 */
	public static function maybe_refresh_from_runner( $now = null ) {
		$now  = null === $now ? time() : absint( $now );
		$last = absint( get_option( self::REFRESH_OPTION, 0 ) );
		if ( $last > 0 && $last <= $now && $now - $last < self::REFRESH_INTERVAL ) {
			return false;
		}
		self::refresh();
		return true;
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
		$value = self::refresh();
		return array( 'count' => absint( $value['count'] ), 'ids' => array_map( 'absint', (array) $value['ids'] ) );
	}

	/**
	 * Report findings to the problem registry (and resolve the ones that
	 * cleared since the last refresh).
	 *
	 * @param int[] $found Affected product ids.
	 * @return void
	 */
	public static function report( $found, $classes = null ) {
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		$found   = array_values( array_map( 'absint', (array) $found ) );
		$classes = is_array( $classes ) ? $classes : self::classify_found( $found );
		/* Variants in flight: not a problem (yet). Resolve an earlier report. */
		$reported = array();
		foreach ( array_slice( $found, 0, 200 ) as $id ) {
			if ( '' !== self::severity_for( $classes[ $id ] ?? self::CLASS_STUCK ) ) {
				$reported[] = $id;
			}
		}
		foreach ( Mobo_Core_Problem_Report::open_items( 500 ) as $item ) {
			if ( 'product_variable_stuck_simple' === $item['code'] && ! in_array( absint( $item['objectId'] ), $reported, true ) ) {
				Mobo_Core_Problem_Report::resolve( 'product_variable_stuck_simple', $item['objectId'], absint( $item['connectionId'] ) );
			}
		}
		foreach ( $reported as $id ) {
			$class = $classes[ $id ] ?? self::CLASS_STUCK;
			Mobo_Core_Problem_Report::record(
				'product_variable_stuck_simple',
				array(
					/* warn while within the grace or while a full snapshot is on its
					 * way; error only when stuck past the grace with nothing in flight. */
					'severity'    => self::severity_for( $class ),
					'scope'       => 'product',
					'object_type' => 'product',
					'object_id'   => absint( $id ),
					'title'       => 'محصول متغیر موبو هنوز «ساده» و ناقص است (تنوع‌ها ساخته نشده‌اند)',
					'detail'      => 'Mobo product with variant evidence is still WooCommerce Simple, incomplete and without variations.',
					'data'        => array( 'productType' => 'simple', 'variations' => 0, 'syncIncomplete' => true, 'state' => $class, 'graceSeconds' => self::GRACE_SECONDS ),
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
		self::report( $ids ); /* classified: just-requested snapshots are 'recovering' (warn) */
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
