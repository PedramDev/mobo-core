<?php
/**
 * Problem-report wiring (#97, merge-1122): every place where the plugin gives up
 * records a Mobo_Core_Problem_Report item, and the same item is resolved as soon
 * as its condition clears. All codes live here; call sites stay one-liners.
 *
 * Direct points (called where the give-up happens):
 *   webhook_event_terminal      terminal ProductUpdated/UpdateVariant (expired, final, crash reclaim)
 *   awaiting_variants_timeout   R1: product still waiting for its Variants after 30 min
 *   variant_absence_unconfirmed empty / unknown Variant probe held (A2-1/A2-11)
 *   inherited_run_frozen        products of an expired pre-upgrade Sync/Repair
 *   migration_object_quarantined object marked by the migration quarantine
 *   webhook_event_failed        terminal failure of any other event type (audit #97a)
 *   webhook_payload_undecodable stored event row could not be decoded (#97b)
 *   webhook_equal_version_conflict equal version, different payload: marked failed (#97c)
 *   webhook_file_expired        file-fallback event expired before processing (#97d)
 * Swept conditions (throttled; record while true, resolve when false):
 *   product_sync_incomplete     product left incomplete (Product Map) > 1 h, no Sync/Repair owning it
 *   migration_blocked           migration stopped with an error / quarantine overflow
 *   migration_objects_quarantined_many more than QUARANTINE_ITEM_CAP objects quarantined (one site item with the count)
 *   data_health_unrepaired      data-health findings that need an admin or are report-only
 *   money_pricing_stopped       money contract incompatible and no conversion bridge: prices not written
 *   store_currency_reprice_pending store currency changed after sync, Reprice not finished
 *   image_failed_permanently    product images that failed permanently
 *   site_clone_blocked          clone/staging copy: Source purchases blocked
 *   order_owner_pending_stale   order still waiting for its owner proof after 24 h
 *
 * Never throws; without the registry every call is a no-op. PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Problem_Wiring {

	const SWEEP_OPTION        = 'mobo_core_problem_wiring_swept_at';
	const SWEEP_INTERVAL      = 600;
	const INCOMPLETE_AFTER    = 3600;
	const OWNER_PENDING_AFTER = 86400;
	const SWEEP_LIMIT         = 200;
	/** Per-object quarantine items stop here; beyond it one site item carries the count (registry keeps 500 rows). */
	const QUARANTINE_ITEM_CAP = 50;

	/** Order statuses that will never be bought, so owner-pending is not a problem. */
	const OWNER_PENDING_CLOSED_STATUSES = array( 'cancelled', 'refunded' );

	/** Order statuses the owner-pending sweep reads (same set as the held-order scans). */
	const OWNER_PENDING_OPEN_STATUSES = array( 'processing', 'on-hold', 'pending' );

	/** @return bool */
	public static function available() {
		return class_exists( 'Mobo_Core_Problem_Report' );
	}

	private static function record( $code, $args ) {
		if ( self::available() ) {
			try {
				Mobo_Core_Problem_Report::record( $code, $args );
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
	}

	private static function resolve( $code, $key ) {
		if ( self::available() && '' !== (string) $key ) {
			try {
				Mobo_Core_Problem_Report::resolve( $code, (string) $key );
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
	}

	/* ------------------------------------------------------------ direct */

	public static function terminal_webhook( $guid, $product_id, $event_type, $message ) {
		self::record(
			'webhook_event_terminal',
			array(
				'severity'    => 'warn',
				'scope'       => 'queue',
				'object_type' => 'product',
				'object_id'   => absint( $product_id ) > 0 ? (string) absint( $product_id ) : '',
				'remote_guid' => (string) $guid,
				'title'       => 'رویداد همگام‌سازی محصول به‌صورت نهایی شکست خورد؛ Snapshot کامل درخواست شد',
				'detail'      => sanitize_text_field( (string) $event_type ) . ': ' . (string) $message,
				'data'        => array( 'eventType' => sanitize_key( (string) $event_type ) ),
			)
		);
	}

	/** #97a: terminal failure of an event type other than ProductUpdated/UpdateVariant. */
	public static function event_failed( $event_type, $guid, $event_id, $message ) {
		self::record(
			'webhook_event_failed',
			array(
				'severity'    => 'warn',
				'scope'       => 'queue',
				'object_type' => 'event',
				'object_id'   => absint( $event_id ) > 0 ? (string) absint( $event_id ) : '',
				'remote_guid' => (string) $guid,
				'title'       => 'رویداد همگام‌سازی به‌صورت نهایی شکست خورد',
				'detail'      => sanitize_text_field( (string) $event_type ) . ': ' . (string) $message,
				'data'        => array( 'eventType' => sanitize_key( (string) $event_type ) ),
			)
		);
	}

	/** #97b: a stored event row could not be decoded and was marked failed. */
	public static function payload_undecodable( $event_id, $error_code ) {
		self::record(
			'webhook_payload_undecodable',
			array(
				'severity'    => 'error',
				'scope'       => 'queue',
				'object_type' => 'event',
				'object_id'   => (string) absint( $event_id ),
				'title'       => 'محتوای یک رویداد همگام‌سازی قابل خواندن نبود و کنار گذاشته شد',
				'detail'      => sanitize_key( (string) $error_code ),
			)
		);
	}

	/** #97c: equal event version with a conflicting payload: failed, full snapshot requested. */
	public static function equal_version_conflict( $guid, $event_uuid ) {
		self::record(
			'webhook_equal_version_conflict',
			array(
				'severity'    => 'warn',
				'scope'       => 'queue',
				'object_type' => 'product',
				'remote_guid' => (string) $guid,
				'title'       => 'دو رویداد با نسخه یکسان و محتوای متفاوت رسید؛ Snapshot کامل درخواست شد',
				'detail'      => 'conflicts with ' . sanitize_text_field( (string) $event_uuid ),
			)
		);
	}

	/** #97d: a file-fallback event expired; recovery is requested when the product is known. */
	public static function file_event_expired( $event_type, $guid, $file ) {
		$requested = false;
		if ( '' !== (string) $guid && class_exists( 'Mobo_Core_Revision_Recovery' ) ) {
			$requested = Mobo_Core_Revision_Recovery::request_full_snapshot( (string) $guid, 0, 'file_event_expired' );
		}
		self::record(
			'webhook_file_expired',
			array(
				'severity'    => 'warn',
				'scope'       => 'queue',
				'object_type' => '' !== (string) $guid ? 'product' : 'event',
				'object_id'   => '' !== (string) $guid ? '' : substr( sanitize_file_name( basename( (string) $file ) ), 0, 64 ),
				'remote_guid' => (string) $guid,
				'title'       => $requested ? 'رویداد صف فایل منقضی شد؛ Snapshot کامل درخواست شد' : 'رویداد صف فایل پیش از پردازش منقضی شد',
				'detail'      => sanitize_text_field( (string) $event_type ),
			)
		);
	}

	public static function awaiting_timeout( $guid, $product_id ) {
		self::record(
			'awaiting_variants_timeout',
			array(
				'severity'    => 'warn',
				'scope'       => 'product',
				'object_type' => 'product',
				'object_id'   => (string) absint( $product_id ),
				'remote_guid' => (string) $guid,
				'title'       => 'محصول جدید بیش از ۳۰ دقیقه منتظر تنوع‌ها مانده و فروش آن بسته است',
				'detail'      => 'R1 awaiting-Variants timeout; full snapshot requested.',
			)
		);
	}

	public static function awaiting_released( $product_id ) {
		self::resolve( 'awaiting_variants_timeout', (string) absint( $product_id ) );
	}

	public static function absence_held( $guid, $kind ) {
		self::record(
			'variant_absence_unconfirmed',
			array(
				'severity'    => 'info',
				'scope'       => 'product',
				'object_type' => 'product',
				'remote_guid' => (string) $guid,
				'title'       => 'Variant خالی/نامشخص از منبع رسید؛ تا تأیید با خواندن دوباره چیزی حذف یا صفر نشد',
				'detail'      => 'Absence hold: ' . sanitize_key( (string) $kind ),
				'data'        => array( 'kind' => sanitize_key( (string) $kind ) ),
			)
		);
	}

	public static function absence_cleared( $guid ) {
		self::resolve( 'variant_absence_unconfirmed', (string) $guid );
	}

	/**
	 * @param array  $frozen Products of the inherited run (guid, productId).
	 * @param string $last_error The run's last error.
	 */
	public static function inherited_run_frozen( $frozen, $last_error ) {
		foreach ( (array) $frozen as $ref ) {
			if ( ! is_array( $ref ) ) {
				continue;
			}
			self::record(
				'inherited_run_frozen',
				array(
					'severity'    => 'warn',
					'scope'       => 'product',
					'object_type' => 'product',
					'object_id'   => absint( $ref['productId'] ?? 0 ) > 0 ? (string) absint( $ref['productId'] ) : '',
					'remote_guid' => (string) ( $ref['guid'] ?? '' ),
					'title'       => 'همگام‌سازی به‌جامانده از قبل از آپدیت روی این محصول متوقف شده بود؛ دوباره دریافت می‌شود',
					'detail'      => 'Inherited pre-upgrade Sync/Repair expired. Last error: ' . (string) $last_error,
				)
			);
		}
	}

	/** A complete (authoritative or covering) full snapshot was applied. */
	public static function product_recovered( $guid, $product_id = 0 ) {
		foreach ( array( 'webhook_event_terminal', 'inherited_run_frozen', 'variant_absence_unconfirmed' ) as $code ) {
			self::resolve( $code, (string) $guid );
			if ( absint( $product_id ) > 0 ) {
				self::resolve( $code, (string) absint( $product_id ) );
			}
		}
	}

	public static function quarantine_marked( $post_id, $reason, $detail ) {
		/* A mass quarantine must not flood the bounded registry (and evict other
		 * findings): per-object items up to QUARANTINE_ITEM_CAP, then the sweep's
		 * site item migration_objects_quarantined_many carries the total. */
		static $quarantined = null;
		if ( null === $quarantined ) {
			try {
				$quarantined = class_exists( 'Mobo_Core_Migration_Quarantine' ) ? (int) Mobo_Core_Migration_Quarantine::count() : 0;
			} catch ( Throwable $e ) {
				$quarantined = 0;
			}
		} else {
			$quarantined++;
		}
		if ( $quarantined > self::QUARANTINE_ITEM_CAP ) {
			return;
		}
		self::record(
			'migration_object_quarantined',
			array(
				'severity'    => 'warn',
				'scope'       => 'migration',
				'object_type' => function_exists( 'get_post_type' ) && 'product_variation' === get_post_type( absint( $post_id ) ) ? 'variation' : 'product',
				'object_id'   => (string) absint( $post_id ),
				'title'       => 'شیء در مهاجرت پایگاه داده قرنطینه شد و بررسی می‌شود',
				'detail'      => sanitize_key( (string) $reason ) . ( '' !== (string) $detail ? ' ' . sanitize_text_field( (string) $detail ) : '' ),
				'data'        => array( 'reason' => sanitize_key( (string) $reason ) ),
			)
		);
	}

	public static function quarantine_released( $post_id ) {
		self::resolve( 'migration_object_quarantined', (string) absint( $post_id ) );
	}

	/* ------------------------------------------------------------- sweep */

	/**
	 * Throttled sweep of the swept conditions (health report / cron).
	 *
	 * @param bool $force Ignore the throttle.
	 * @return bool Ran.
	 */
	public static function sweep( $force = false ) {
		if ( ! self::available() ) {
			return false;
		}
		$last = absint( get_option( self::SWEEP_OPTION, 0 ) );
		if ( ! $force && $last > 0 && ( time() - $last ) < self::SWEEP_INTERVAL ) {
			return false;
		}
		update_option( self::SWEEP_OPTION, time(), false );
		foreach ( array( 'sweep_site_conditions', 'sweep_stale_quarantine_items', 'sweep_incomplete_products', 'sweep_data_health', 'sweep_images', 'sweep_owner_pending_orders', 'sweep_updater_siblings' ) as $step ) {
			try {
				self::$step();
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
		return true;
	}

	/** #77: periodic home of the stale updater-sibling cleanup (own daily throttle + healthy-boot checks). */
	private static function sweep_updater_siblings() {
		if ( class_exists( 'Mobo_Core_Remote_Updater' ) && method_exists( 'Mobo_Core_Remote_Updater', 'cleanup_stale_siblings' ) ) {
			Mobo_Core_Remote_Updater::cleanup_stale_siblings();
		}
	}

	/** Pure: record/resolve decision for one site-level condition. */
	public static function site_condition( $code, $active, $args ) {
		if ( $active ) {
			self::record( $code, array_merge( array( 'scope' => 'config', 'object_type' => 'site', 'object_id' => 'site' ), $args ) );
		} else {
			self::resolve( $code, 'site' );
		}
	}

	private static function sweep_site_conditions() {
		/* Money: incompatible contract without a conversion bridge = prices are not written. */
		$money_stop = false;
		$money_code = '';
		if ( class_exists( 'Mobo_Core_Money_Policy' ) ) {
			$compat = Mobo_Core_Money_Policy::assert_compatible();
			if ( is_wp_error( $compat ) ) {
				$money_code = sanitize_key( (string) $compat->get_error_code() );
				$money_stop = 'mobo_core_money_unit_mismatch' !== $money_code || is_wp_error( Mobo_Core_Money_Policy::pricing_conversion_context() );
			}
		}
		self::site_condition( 'money_pricing_stopped', $money_stop, array( 'severity' => 'error', 'title' => 'واحد پول منبع با فروشگاه سازگار نیست و قیمت محصولات نوشته نمی‌شود', 'detail' => $money_code ) );

		$currency = class_exists( 'Mobo_Core_Store_Currency_Guard' ) ? Mobo_Core_Store_Currency_Guard::current_event() : null;
		self::site_condition( 'store_currency_reprice_pending', null !== $currency, array( 'severity' => 'warn', 'title' => 'ارز فروشگاه بعد از همگام‌سازی عوض شد؛ قیمت‌ها تا اجرای Reprice درست نیستند', 'detail' => is_array( $currency ) ? sanitize_text_field( (string) ( $currency['from'] ?? '' ) . ' -> ' . (string) ( $currency['to'] ?? '' ) ) : '' ) );

		$clone = class_exists( 'Mobo_Core_Clone_Guard' ) && Mobo_Core_Clone_Guard::is_clone_suspected();
		self::site_condition( 'site_clone_blocked', $clone, array( 'severity' => 'error', 'title' => 'سایت کپی/استیجینگ تشخیص داده شد؛ خرید از منبع و پرداخت کیف پول مسدود است' ) );

		$schema_error = trim( (string) get_option( 'mobo_core_schema_last_error', '' ) );
		$overflow     = class_exists( 'Mobo_Core_Migration_Quarantine' ) ? Mobo_Core_Migration_Quarantine::overflow_status() : array();
		$unstamped    = defined( 'MOBO_CORE_VERSION' ) && MOBO_CORE_VERSION !== trim( (string) get_option( 'mobo_core_db_version', '' ) );
		/* #97: any migration step stuck longer than N hours, not only a schema error. */
		$stuck = self::migration_stuck_hours( $unstamped );
		$blocked      = ( $unstamped && '' !== $schema_error ) || ! empty( $overflow ) || $stuck > 0;
		$detail       = '' !== $schema_error ? $schema_error : ( ! empty( $overflow ) ? 'quarantine overflow' : ( $stuck > 0 ? 'migration made no progress for ' . $stuck . ' h' : '' ) );
		$quarantined = class_exists( 'Mobo_Core_Migration_Quarantine' ) ? (int) Mobo_Core_Migration_Quarantine::count() : 0;
		self::site_condition( 'migration_objects_quarantined_many', $quarantined > self::QUARANTINE_ITEM_CAP, array( 'scope' => 'migration', 'severity' => 'error', 'title' => 'تعداد زیادی محصول/تنوع در مهاجرت پایگاه داده علامت‌گذاری شده‌اند و نیاز به بررسی دارند؛ هیچ محصولی حذف نشده و فهرست در تب «سلامت همگام‌سازی» است', 'detail' => 'Migration quarantine holds ' . $quarantined . ' objects (per-object items are reported only for the first ' . self::QUARANTINE_ITEM_CAP . ').', 'data' => array( 'count' => $quarantined ) ) );
		self::site_condition( 'migration_blocked', $blocked, array( 'scope' => 'migration', 'severity' => 'error', 'title' => 'مهاجرت پایگاه داده متوقف شده و نیاز به بررسی دارد', 'detail' => $detail, 'data' => array( 'overflow' => ! empty( $overflow ), 'stuckHours' => $stuck ) ) );
	}

	const MIGRATION_STUCK_HOURS       = 6;
	const MIGRATION_INCOMPLETE_OPTION = 'mobo_core_migration_incomplete_since';

	/**
	 * Pure: hours a migration has been stuck (0 = not stuck).
	 *
	 * @param bool $unstamped          DB version not stamped yet.
	 * @param int  $stalled_seconds    Gate: seconds without progress while unstamped.
	 * @param int  $incomplete_since   Post-stamp: first time retirement/repairs were seen unfinished (0 = none).
	 * @param int  $now                Now.
	 * @return int
	 */
	public static function stuck_hours( $unstamped, $stalled_seconds, $incomplete_since, $now ) {
		$limit = self::MIGRATION_STUCK_HOURS * 3600;
		if ( $unstamped ) {
			return absint( $stalled_seconds ) >= $limit ? (int) floor( absint( $stalled_seconds ) / 3600 ) : 0;
		}
		/* Post-stamp workers/repairs have no progress fingerprint: 4x the limit. */
		$age = absint( $incomplete_since ) > 0 ? absint( $now ) - absint( $incomplete_since ) : 0;
		return $age >= 4 * $limit ? (int) floor( $age / 3600 ) : 0;
	}

	/** @return int */
	private static function migration_stuck_hours( $unstamped ) {
		$stalled = 0;
		if ( $unstamped && class_exists( 'Mobo_Core_Remote_Updater' ) && method_exists( 'Mobo_Core_Remote_Updater', 'get_migration_gate_status' ) ) {
			$gate    = Mobo_Core_Remote_Updater::get_migration_gate_status();
			$stalled = empty( $gate['lockHeld'] ) ? absint( $gate['stalledForSeconds'] ?? 0 ) : 0;
		}
		$since = 0;
		if ( ! $unstamped ) {
			$incomplete = class_exists( 'Mobo_Core_Migration' ) && Mobo_Core_Migration::needs_budgeted_migration_slice();
			$since      = absint( get_option( self::MIGRATION_INCOMPLETE_OPTION, 0 ) );
			if ( $incomplete && $since <= 0 ) {
				update_option( self::MIGRATION_INCOMPLETE_OPTION, time(), false );
				$since = time();
			} elseif ( ! $incomplete && $since > 0 ) {
				delete_option( self::MIGRATION_INCOMPLETE_OPTION );
				$since = 0;
			}
		}
		return self::stuck_hours( $unstamped, $stalled, $since, time() );
	}

	/** Row ids seen stale by the previous sweep => first time seen stale. */
	const STALE_QUARANTINE_OPTION = 'mobo_core_problem_stale_quarantine_rows';

	/**
	 * Pure: row ids of open migration_object_quarantined items whose object is not marked.
	 *
	 * @param array           $items  Open problem items (Problem_Report item shape).
	 * @param array<int,true> $marked Marked post ids.
	 * @return string[]
	 */
	public static function stale_quarantine_row_ids( $items, $marked ) {
		$out = array();
		foreach ( (array) $items as $item ) {
			if ( ! is_array( $item ) || 'migration_object_quarantined' !== (string) ( $item['code'] ?? '' ) ) {
				continue;
			}
			$oid = absint( $item['objectId'] ?? 0 );
			$id  = (string) ( $item['id'] ?? '' );
			if ( $oid > 0 && '' !== $id && ! isset( $marked[ $oid ] ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Pure: a row is resolved only when an earlier sweep, at least $min_age seconds
	 * ago, already saw it stale, so a mark hidden for a moment (a re-mark racing the
	 * sweep, or a list page read halfway through a rewrite) never resolves its row.
	 *
	 * @param string[]          $stale    Row ids stale now.
	 * @param array<string,int> $previous Candidates from earlier sweeps (id => first seen).
	 * @param int               $now      Now.
	 * @param int               $min_age  Seconds between the two sightings.
	 * @return array{0:string[],1:array<string,int>} [ids to resolve, candidates to keep]
	 */
	public static function confirm_stale_rows( $stale, $previous, $now, $min_age ) {
		$confirmed = array();
		$next      = array();
		foreach ( array_unique( array_map( 'strval', (array) $stale ) ) as $id ) {
			$first = absint( is_array( $previous ) ? ( $previous[ $id ] ?? 0 ) : 0 );
			if ( $first > 0 && $first <= $now && ( $now - $first ) >= $min_age ) {
				$confirmed[] = $id;
			} else {
				$next[ $id ] = $first > 0 && $first <= $now ? $first : $now;
			}
		}
		return array( $confirmed, $next );
	}

	/**
	 * 10.34.82: resolve per-object quarantine items whose object is no longer marked.
	 * A release resolves its item, but that write can fail silently, and the backfill's
	 * stale-item heal runs only once (seen on the test store: 9 of 50 left open).
	 * The rows are read before the marks (mark() saves the mark before it records the
	 * item); a row is resolved only when two sweeps at least SWEEP_INTERVAL apart saw it
	 * stale, and by its row id, so rows recorded without a connection are reached too.
	 */
	private static function sweep_stale_quarantine_items() {
		if ( ! class_exists( 'Mobo_Core_Migration_Quarantine' ) || ! method_exists( 'Mobo_Core_Migration_Quarantine', 'marked_ids_fresh' )
			|| ! method_exists( 'Mobo_Core_Problem_Report', 'resolve_ids' ) ) {
			return;
		}
		$open     = self::open_items_of( 'migration_object_quarantined' );
		$previous = get_option( self::STALE_QUARANTINE_OPTION, array() );
		if ( empty( $open ) ) {
			if ( ! empty( $previous ) ) {
				delete_option( self::STALE_QUARANTINE_OPTION );
			}
			return;
		}
		$marked = Mobo_Core_Migration_Quarantine::marked_ids_fresh();
		if ( null === $marked ) {
			return; // Unknown marks: resolve nothing, keep the candidates.
		}
		list( $confirmed, $next ) = self::confirm_stale_rows( self::stale_quarantine_row_ids( $open, $marked ), is_array( $previous ) ? $previous : array(), time(), self::SWEEP_INTERVAL );
		if ( ! empty( $confirmed ) ) {
			Mobo_Core_Problem_Report::resolve_ids( 'migration_object_quarantined', $confirmed );
		}
		if ( empty( $next ) ) {
			if ( ! empty( $previous ) ) {
				delete_option( self::STALE_QUARANTINE_OPTION );
			}
		} else {
			update_option( self::STALE_QUARANTINE_OPTION, $next, false );
		}
	}

	/** Open problem items of one code (for swept resolution). */
	private static function open_items_of( $code ) {
		$out = array();
		foreach ( (array) Mobo_Core_Problem_Report::open_items( 500 ) as $item ) {
			if ( is_array( $item ) && $code === (string) ( $item['code'] ?? '' ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	private static function sweep_incomplete_products() {
		global $wpdb;
		if ( ! class_exists( 'Mobo_Core_Storage_Schema' ) ) {
			return;
		}
		/* A running Sync/Repair owns incomplete products; do not report them meanwhile. */
		if ( class_exists( 'Mobo_Core_State_Store' ) ) {
			$state = Mobo_Core_State_Store::get( 'sync_state', array() );
			if ( is_array( $state ) && in_array( (string) ( $state['status'] ?? '' ), array( 'running', 'waiting_for_portal' ), true )
				&& ( ! class_exists( 'Mobo_Core_Product_Sync' ) || Mobo_Core_Product_Sync::sync_state_started_by_current_build( $state ) ) ) {
				return; /* G12: a run inherited from an older build owns nothing */
			}
		}
		$table = Mobo_Core_Storage_Schema::table_name( 'products' );
		$prev  = $wpdb->suppress_errors( true );
		/* An attribute-held product is reported as product_attribute_hold (not sold); the
		 * incomplete marker its held generation leaves behind is not a second problem. */
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT woo_product_id id, product_guid g FROM {$table} WHERE sync_incomplete = 1 AND updated_at < %s AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} h WHERE h.post_id = woo_product_id AND h.meta_key = '_mbcore_attribute_hold' AND h.meta_value <> '' ) ORDER BY updated_at ASC LIMIT %d", gmdate( 'Y-m-d H:i:s', time() - self::INCOMPLETE_AFTER ), self::SWEEP_LIMIT ), ARRAY_A );
		$wpdb->suppress_errors( $prev );
		$open    = array();
		$origins = method_exists( 'Mobo_Core_Problem_Report', 'product_marker_origins' ) ? Mobo_Core_Problem_Report::product_marker_origins( array_map( static function ( $r ) { return absint( $r['id'] ?? 0 ); }, (array) $rows ) ) : array();
		foreach ( (array) $rows as $row ) {
			$open[ (string) absint( $row['id'] ) ] = true;
			self::record( 'product_sync_incomplete', array( 'severity' => 'warn', 'scope' => 'product', 'object_type' => 'product', 'object_id' => (string) absint( $row['id'] ), 'remote_guid' => (string) $row['g'], 'origin' => (string) ( $origins[ absint( $row['id'] ) ] ?? '' ), 'title' => 'محصول بیش از یک ساعت ناقص مانده است (همگام‌سازی کامل نشد)', 'detail' => 'Product Map sync_incomplete=1' ) );
		}
		foreach ( self::open_items_of( 'product_sync_incomplete' ) as $item ) {
			$id = (string) ( $item['objectId'] ?? '' );
			if ( '' !== $id && ! isset( $open[ $id ] ) ) {
				$still = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE woo_product_id = %d AND sync_incomplete = 1", absint( $id ) ) );
				if ( 0 === $still || '' !== (string) get_post_meta( absint( $id ), '_mbcore_attribute_hold', true ) ) {
					self::resolve( 'product_sync_incomplete', $id );
				}
			}
		}
	}

	/**
	 * Pure helper (10.34.81): one row is recorded per data-health detector, so the
	 * title names the detector and its counts. With one fixed title every detector
	 * row looked like the same problem repeated.
	 *
	 * @param string $detector     Detector id.
	 * @param int    $admin_confirm Findings that need admin confirmation.
	 * @param int    $report_only   Report-only findings.
	 * @return string
	 */
	public static function data_health_title( $detector, $admin_confirm, $report_only ) {
		$label = '';
		if ( class_exists( 'Mobo_Core_Data_Health_Detectors' ) ) {
			$defs  = Mobo_Core_Data_Health_Detectors::definitions();
			$label = isset( $defs[ $detector ]['label'] ) ? (string) $defs[ $detector ]['label'] : '';
		}
		$parts = array();
		if ( absint( $admin_confirm ) > 0 ) { $parts[] = absint( $admin_confirm ) . ' نیاز به تأیید'; }
		if ( absint( $report_only ) > 0 ) { $parts[] = absint( $report_only ) . ' فقط گزارش'; }
		/* Counts first: the stored title is cut at 190 bytes, so only the end of a long label can be lost. */
		return 'سلامت داده' . ( empty( $parts ) ? '' : ' (' . implode( '، ', $parts ) . ')' ) . ': ' . ( '' !== $label ? $label : (string) $detector );
	}

	private static function sweep_data_health() {
		if ( ! class_exists( 'Mobo_Core_Data_Health' ) ) {
			return;
		}
		$state = Mobo_Core_Data_Health::get_state();
		if ( ! is_array( $state ) || 'complete' !== (string) ( $state['status'] ?? '' ) ) {
			return; /* only a complete scan decides */
		}
		foreach ( (array) ( $state['detectors'] ?? array() ) as $id => $d ) {
			if ( ! is_array( $d ) ) {
				continue;
			}
			$manual = absint( $d['byClass']['b'] ?? 0 ) + absint( $d['byClass']['c'] ?? 0 );
			$key    = sanitize_key( (string) $id );
			if ( $manual > 0 ) {
				self::record( 'data_health_unrepaired', array( 'severity' => 'warn', 'scope' => 'storage', 'object_type' => 'detector', 'object_id' => $key, 'title' => self::data_health_title( $key, absint( $d['byClass']['b'] ?? 0 ), absint( $d['byClass']['c'] ?? 0 ) ), 'detail' => $key, 'data' => array( 'adminConfirm' => absint( $d['byClass']['b'] ?? 0 ), 'reportOnly' => absint( $d['byClass']['c'] ?? 0 ) ) ) );
			} else {
				self::resolve( 'data_health_unrepaired', $key );
			}
		}
	}

	private static function sweep_images() {
		global $wpdb;
		if ( ! class_exists( 'Mobo_Core_Image_Queue' ) || ! method_exists( 'Mobo_Core_Image_Queue', 'table_name' ) ) {
			return;
		}
		$table = Mobo_Core_Image_Queue::table_name();
		$prev  = $wpdb->suppress_errors( true );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT q.product_id id, COUNT(*) n FROM {$table} q INNER JOIN {$wpdb->posts} p ON p.ID = q.product_id AND p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft') WHERE q.status = 'failed' AND q.last_error LIKE %s GROUP BY q.product_id ORDER BY q.product_id LIMIT %d", $wpdb->esc_like( 'Permanent:' ) . '%', self::SWEEP_LIMIT ), ARRAY_A );
		$wpdb->suppress_errors( $prev );
		if ( ! is_array( $rows ) ) {
			return; /* table missing / query error: decide nothing */
		}
		$open = array();
		foreach ( $rows as $row ) {
			$open[ (string) absint( $row['id'] ) ] = true;
			self::record( 'image_failed_permanently', array( 'severity' => 'info', 'scope' => 'product', 'object_type' => 'product', 'object_id' => (string) absint( $row['id'] ), 'title' => 'تصویر محصول به‌صورت دائمی دریافت نشد', 'detail' => absint( $row['n'] ) . ' image(s) failed permanently', 'data' => array( 'images' => absint( $row['n'] ) ) ) );
		}
		foreach ( self::open_items_of( 'image_failed_permanently' ) as $item ) {
			$id = (string) ( $item['objectId'] ?? '' );
			if ( '' !== $id && ! isset( $open[ $id ] ) && count( $rows ) < self::SWEEP_LIMIT ) {
				self::resolve( 'image_failed_permanently', $id );
			}
		}
	}

	private static function sweep_owner_pending_orders() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		/* UI audit L7: only orders that can still be bought, so cancelled/refunded
		 * orders never use up SWEEP_LIMIT slots (open items for them are resolved below). */
		$orders = wc_get_orders( array( 'limit' => self::SWEEP_LIMIT, 'return' => 'ids', 'status' => self::OWNER_PENDING_OPEN_STATUSES, 'meta_key' => '_mobo_order_submit_status', 'meta_value' => 'blocked_owner_pending' ) );
		$open   = array();
		foreach ( (array) $orders as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				continue;
			}
			if ( 'yes' === (string) $order->get_meta( '_mobo_order_submitted', true ) || absint( $order->get_meta( '_mobo_order_id', true ) ) > 0 ) {
				continue; // Bought: owner scope no longer applies (resolved below).
			}
			if ( $order->has_status( self::OWNER_PENDING_CLOSED_STATUSES ) ) {
				continue; // UI audit #24: a cancelled/refunded order needs no purchase (resolved below).
			}
			$since = absint( $order->get_meta( '_mobo_order_owner_pending_since', true ) );
			if ( $since > 0 && ( time() - $since ) >= self::OWNER_PENDING_AFTER ) {
				$open[ (string) absint( $order_id ) ] = true;
				self::record( 'order_owner_pending_stale', array( 'severity' => 'warn', 'scope' => 'order', 'object_type' => 'order', 'object_id' => (string) absint( $order_id ), 'title' => 'سفارش بیش از ۲۴ ساعت منتظر تأیید مالکیت اقلام ' . Mobo_Core_Source_Brand::name() . ' مانده است', 'detail' => 'owner_pending since ' . gmdate( 'c', $since ) ) );
			}
		}
		foreach ( self::open_items_of( 'order_owner_pending_stale' ) as $item ) {
			$id = (string) ( $item['objectId'] ?? '' );
			if ( '' === $id || isset( $open[ $id ] ) ) {
				continue;
			}
			$order = wc_get_order( absint( $id ) );
			if ( ! $order || 'blocked_owner_pending' !== (string) $order->get_meta( '_mobo_order_submit_status', true ) || $order->has_status( self::OWNER_PENDING_CLOSED_STATUSES ) ) {
				self::resolve( 'order_owner_pending_stale', $id );
			}
		}
	}
}
