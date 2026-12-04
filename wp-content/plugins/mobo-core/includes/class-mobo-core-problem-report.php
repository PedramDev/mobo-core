<?php
/**
 * Problem registry: everything the plugin cannot fix (or does not know how to
 * fix) is recorded here and reported to the Backend for the same Connection
 * and site (health payload section "problems", schemaVersion 1), so the owner
 * can plan a fix.
 *
 * - record( $code, $args ) / resolve( $code, $object_key ).
 * - Stable id = sha1( code | connection_id | object_type | object key ), where
 *   the object key is the remote GUID when known, else the local object id.
 *   Re-recording the same problem only bumps attempts and lastSeenAt.
 * - Own small table, created on first use. Every write is best effort: a DB
 *   error / full disk never raises; the record is dropped silently.
 * - Bounded: at most MAX_ITEMS rows; the oldest resolved rows go first, then
 *   the oldest open "info", then the oldest open "warn" ("error" rows stay).
 * - data: bounded key/values (<= 2 KB JSON) without personal data: keys that
 *   look like names, phones, addresses or e-mails are dropped and e-mail /
 *   phone-like values are redacted. Orders are referenced by id only.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class Mobo_Core_Problem_Report {

	const SCHEMA_VERSION    = 1;
	const TABLE_VERSION     = '1';
	const TABLE_OPTION      = 'mobo_core_problem_report_table';
	const MAX_ITEMS         = 500;
	const MAX_REPORT_ITEMS  = 200;
	const MAX_DATA_BYTES    = 2048;

	const SEVERITIES = array( 'info', 'warn', 'error' );
	const SCOPES     = array( 'product', 'variation', 'order', 'queue', 'migration', 'storage', 'config', 'plugin_conflict' );
	/**
	 * Where a problem comes from, for the Backend soak:
	 *  - migration   derived from legacy data during or by the migration;
	 *  - preexisting a data problem that already existed before the upgrade and
	 *                was only discovered after it (e.g. an attribute hold found on
	 *                an existing product during the post-upgrade resend);
	 *  - runtime     everything else (a new problem of the running store).
	 */
	const ORIGINS    = array( 'migration', 'preexisting', 'runtime' );
	/** Codes derived from legacy data by the migration (scope 'migration' is migration too). */
	const MIGRATION_CODES = array( 'storage_backfill_blocked', 'storage_backfill_excluded', 'connection_ownership_conflict', 'pricing_rule_semantics_changed', 'pricing_rule_benefit_as_written', 'inherited_run_frozen', 'intake_placeholder_cleanup_failed', 'backfill_degraded' );

	/** @var bool|null */
	private static $table_ready = null;
	/** @var array<int,array> */
	private static $connection_cache = array();
	/** @var int */
	private static $writes = 0;

	/** @return string */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mobo_problem_reports';
	}

	/**
	 * Record (or re-record) one problem. Never throws.
	 *
	 * @param string $code Stable machine code (e.g. product_type_not_persisted).
	 * @param array  $args severity, scope, object_type, object_id, remote_guid,
	 *                     title (short Persian), detail (technical), data, connection_id.
	 * @return string Problem id ('' when it could not be stored).
	 */
	public static function record( $code, $args = array() ) {
		try {
			$row = self::build_row( $code, is_array( $args ) ? $args : array() );
			if ( null === $row || ! self::ensure_table() ) {
				return '';
			}
			global $wpdb;
			$table = self::table_name();
			/* Origin is frozen at first sight (see keep_first_origin). */
			$row['data_json'] = self::keep_first_origin( $row['id'], $row['data_json'] );
			$now   = gmdate( 'Y-m-d H:i:s' );
			$sql   = $wpdb->prepare(
				"INSERT INTO {$table} (id, code, severity, scope, connection_id, object_type, object_id, object_key, remote_guid, title, detail, data_json, attempts, first_seen_at, last_seen_at, status, resolved_at)
				VALUES (%s, %s, %s, %s, %d, %s, %s, %s, %s, %s, %s, %s, 1, %s, %s, 'open', NULL)
				ON DUPLICATE KEY UPDATE severity = VALUES(severity), scope = VALUES(scope), title = VALUES(title), detail = VALUES(detail), data_json = VALUES(data_json),
					attempts = attempts + 1, last_seen_at = VALUES(last_seen_at), status = 'open', resolved_at = NULL",
				$row['id'], $row['code'], $row['severity'], $row['scope'], $row['connection_id'], $row['object_type'], $row['object_id'], $row['object_key'],
				$row['remote_guid'], $row['title'], $row['detail'], $row['data_json'], $now, $now
			);
			$ok = self::quiet_query( $sql );
			if ( false === $ok ) {
				return '';
			}
			self::$writes++;
			if ( 1 === absint( $ok ) || 0 === self::$writes % 25 ) {
				self::enforce_cap();
			}
			return $row['id'];
		} catch ( Throwable $e ) {
			return '';
		}
	}

	/**
	 * Resolve open problems of one code for one object (GUID or local id).
	 *
	 * @param string     $code Code.
	 * @param string|int $object_key Remote GUID or local object id.
	 * @param int        $connection_id Connection (0 = effective).
	 * @return int Rows resolved.
	 */
	public static function resolve( $code, $object_key, $connection_id = 0 ) {
		try {
			$code       = sanitize_key( (string) $code );
			$object_key = substr( sanitize_text_field( (string) $object_key ), 0, 191 );
			if ( '' === $code || '' === $object_key || ! self::table_exists_cached() ) {
				return 0;
			}
			global $wpdb;
			$table = self::table_name();
			$cid   = $connection_id > 0 ? absint( $connection_id ) : self::effective_connection_id();
			$done  = self::quiet_query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = 'resolved', resolved_at = %s WHERE code = %s AND connection_id = %d AND status = 'open' AND ( object_key = %s OR object_id = %s OR remote_guid = %s )",
					gmdate( 'Y-m-d H:i:s' ),
					$code,
					$cid,
					$object_key,
					$object_key,
					$object_key
				)
			);
			return false === $done ? 0 : absint( $done );
		} catch ( Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Health payload section "problems" (schemaVersion 1).
	 *
	 * @return array
	 */
	public static function health_payload() {
		$out = array( 'schemaVersion' => self::SCHEMA_VERSION, 'generatedAt' => gmdate( 'c' ), 'totalOpen' => 0, 'byCode' => array(), 'items' => array() );
		try {
			if ( ! self::table_exists_cached() ) {
				return $out;
			}
			global $wpdb;
			$table   = self::table_name();
			$prev    = $wpdb->suppress_errors( true );
			$counts  = $wpdb->get_results( "SELECT code, COUNT(*) AS n FROM {$table} WHERE status = 'open' GROUP BY code", ARRAY_A );
			$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'open' ORDER BY last_seen_at DESC, id ASC LIMIT %d", self::MAX_REPORT_ITEMS ), ARRAY_A );
			$wpdb->suppress_errors( $prev );
			foreach ( is_array( $counts ) ? $counts : array() as $c ) {
				$out['byCode'][ (string) $c['code'] ] = absint( $c['n'] );
				$out['totalOpen'] += absint( $c['n'] );
			}
			foreach ( is_array( $rows ) ? $rows : array() as $r ) {
				$out['items'][] = self::row_to_item( $r );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
		return $out;
	}

	/**
	 * Open problems for the admin list.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public static function open_items( $limit = 100 ) {
		try {
			if ( ! self::table_exists_cached() ) {
				return array();
			}
			global $wpdb;
			$prev = $wpdb->suppress_errors( true );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table_name() . " WHERE status = 'open' ORDER BY last_seen_at DESC LIMIT %d", max( 1, min( 500, absint( $limit ) ) ) ), ARRAY_A );
			$wpdb->suppress_errors( $prev );
			return array_map( array( __CLASS__, 'row_to_item' ), is_array( $rows ) ? $rows : array() );
		} catch ( Throwable $e ) {
			return array();
		}
	}

	/** Read-only admin list «مشکلات حل‌نشده» (rendered inside the existing health page). */
	public static function render_admin_list() {
		$items = self::open_items( 100 );
		echo '<div class="mobo-card"><div class="mobo-card-head"><h2>مشکلات حل‌نشده</h2><p>مواردی که افزونه نتوانست خودکار اصلاح کند. همین فهرست برای پنل مدیریت مرکزی هم گزارش می‌شود.</p></div>';
		if ( empty( $items ) ) {
			echo '<p>موردی ثبت نشده است.</p></div>';
			return;
		}
		/* UI audit #26: code is a muted support hint, "attempts" is a repeat count, time is Jalali Tehran. */
		echo '<table class="widefat striped"><thead><tr><th>مشکل</th><th>مورد</th><th>دفعات تکرار</th><th>آخرین بار (تهران)</th></tr></thead><tbody>';
		foreach ( $items as $item ) {
			$link = '';
			$id   = absint( $item['objectId'] );
			if ( $id > 0 && in_array( $item['objectType'], array( 'product', 'variation' ), true ) && function_exists( 'get_edit_post_link' ) ) {
				$url  = get_edit_post_link( 'variation' === $item['objectType'] ? ( function_exists( 'wp_get_post_parent_id' ) ? ( wp_get_post_parent_id( $id ) ?: $id ) : $id ) : $id );
				$link = $url ? '<a href="' . esc_url( $url ) . '">#' . $id . '</a>' : '#' . $id;
			} elseif ( $id > 0 && 'order' === $item['objectType'] && function_exists( 'wc_get_order' ) ) {
				$order = wc_get_order( $id );
				$link  = $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">سفارش #' . $id . '</a>' : 'سفارش #' . $id;
			} elseif ( '' !== $item['remoteGuid'] ) {
				$link = esc_html( $item['remoteGuid'] );
			}
			echo '<tr><td>' . esc_html( $item['title'] ) . '<br><small style="color:#646970" dir="ltr" title="کد برای پشتیبانی">' . esc_html( $item['code'] ) . '</small></td><td>' . $link . '</td><td>' . esc_html( number_format_i18n( absint( $item['attempts'] ) ) ) . '</td><td>' . esc_html( self::last_seen_label( $item['lastSeenAt'] ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link built from escaped parts.
		}
		echo '</tbody></table></div>';
	}

	/**
	 * UI audit #26: ISO UTC lastSeenAt as a Jalali Tehran time for the admin.
	 *
	 * @param string|null $iso ISO-8601 time.
	 * @return string
	 */
	public static function last_seen_label( $iso ) {
		$ts = ( null === $iso || '' === (string) $iso ) ? false : strtotime( (string) $iso );
		if ( false === $ts || $ts <= 0 ) {
			return '—';
		}
		return class_exists( 'Mobo_Core_Iran_Date' ) ? (string) Mobo_Core_Iran_Date::format( 'Y-m-d H:i', $ts ) : gmdate( 'Y-m-d H:i', $ts );
	}

	/* ------------------------------------------------------------------ */

	/**
	 * Pure: normalize one record into a storable row (null when invalid).
	 *
	 * @param string $code Code.
	 * @param array  $args Args.
	 * @return array|null
	 */
	/**
	 * Audit3: cut to at most $bytes bytes without splitting a UTF-8 character.
	 * A byte substr() of a long Persian title produced invalid UTF-8, the strict
	 * INSERT failed and the problem was silently never recorded.
	 *
	 * @param string $value Value.
	 * @param int    $bytes Max bytes.
	 * @return string
	 */
	public static function cut( $value, $bytes ) {
		$value = (string) $value;
		if ( strlen( $value ) <= $bytes ) {
			return $value;
		}
		if ( function_exists( 'mb_strcut' ) ) {
			return (string) mb_strcut( $value, 0, $bytes, 'UTF-8' );
		}
		$cut = substr( $value, 0, $bytes );
		return (string) preg_replace( '/[\xC0-\xFF][\x80-\xBF]*$/', '', $cut );
	}

	public static function build_row( $code, $args ) {
		$code = substr( sanitize_key( (string) $code ), 0, 64 );
		if ( '' === $code ) {
			return null;
		}
		$severity    = in_array( $args['severity'] ?? '', self::SEVERITIES, true ) ? $args['severity'] : 'warn';
		$scope       = in_array( $args['scope'] ?? '', self::SCOPES, true ) ? $args['scope'] : 'product';
		$object_type = substr( sanitize_key( (string) ( $args['object_type'] ?? $scope ) ), 0, 32 );
		$object_id   = substr( sanitize_text_field( (string) ( $args['object_id'] ?? '' ) ), 0, 64 );
		$remote_guid = substr( sanitize_text_field( (string) ( $args['remote_guid'] ?? '' ) ), 0, 191 );
		$object_key  = '' !== $remote_guid ? $remote_guid : ( '' !== $object_id ? $object_id : 'site' );
		$cid         = isset( $args['connection_id'] ) && absint( $args['connection_id'] ) > 0 ? absint( $args['connection_id'] ) : self::effective_connection_id();
		return array(
			'id'            => sha1( $code . '|' . $cid . '|' . $object_type . '|' . $object_key ),
			'code'          => $code,
			'severity'      => $severity,
			'scope'         => $scope,
			'connection_id' => $cid,
			'object_type'   => $object_type,
			'object_id'     => $object_id,
			'object_key'    => $object_key,
			'remote_guid'   => $remote_guid,
			'title'         => self::cut( sanitize_text_field( (string) ( $args['title'] ?? $code ) ), 190 ),
			'detail'        => self::cut( self::scrub_string( self::textarea( (string) ( $args['detail'] ?? '' ) ) ), 1000 ),
			/* origin first: it survives data truncation (the tail is dropped). */
			'data_json'     => self::encode_data( array( '_origin' => self::origin_for( $code, $scope, $args['origin'] ?? '' ) ) + ( isset( $args['data'] ) && is_array( $args['data'] ) ? $args['data'] : array() ) ),
		);
	}

	/**
	 * Origin is frozen at first sight: while the stored item is open, an update
	 * keeps its _origin (a marker ageing past the upgrade gap must not flip a
	 * pre-existing problem to "runtime"). A resolved item that comes back is a
	 * new sighting and gets a fresh origin.
	 *
	 * @return string data_json with the _origin of the open stored row (if any).
	 */
	private static function keep_first_origin( $id, $data_json ) {
		global $wpdb;
		$prev   = $wpdb->suppress_errors( true );
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT data_json FROM ' . self::table_name() . " WHERE id = %s AND status = 'open' LIMIT 1", (string) $id ) );
		$wpdb->suppress_errors( $prev );
		$old = is_string( $stored ) ? json_decode( $stored, true ) : null;
		$new = json_decode( (string) $data_json, true );
		if ( ! is_array( $old ) || ! is_array( $new ) || ! in_array( (string) ( $old['_origin'] ?? '' ), self::ORIGINS, true ) ) {
			return (string) $data_json;
		}
		$new['_origin'] = (string) $old['_origin'];
		return self::encode_data( array( '_origin' => $new['_origin'] ) + $new );
	}

	/**
	 * Resolve every open item of one code (one-time cleanups). Never throws.
	 *
	 * @param string $code Problem code.
	 * @return int Rows resolved.
	 */
	public static function resolve_code( $code ) {
		try {
			if ( ! self::table_exists_cached() ) {
				return 0;
			}
			global $wpdb;
			$prev = $wpdb->suppress_errors( true );
			$n    = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table_name() . " SET status = 'resolved', resolved_at = %s WHERE code = %s AND status = 'open'", gmdate( 'Y-m-d H:i:s' ), substr( sanitize_key( (string) $code ), 0, 64 ) ) );
			$wpdb->suppress_errors( $prev );
			return false === $n ? 0 : absint( $n );
		} catch ( Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Resolve open items of one code by their row ids (any connection, including 0). Never throws.
	 *
	 * @param string   $code Problem code.
	 * @param string[] $ids  Row ids (the item 'id').
	 * @return int Rows resolved.
	 */
	public static function resolve_ids( $code, $ids ) {
		try {
			$ids = array_values( array_unique( array_filter( array_map( static function ( $id ) {
				return preg_match( '/^[a-f0-9]{40}$/', (string) $id ) ? (string) $id : '';
			}, (array) $ids ) ) ) );
			if ( empty( $ids ) || ! self::table_exists_cached() ) {
				return 0;
			}
			global $wpdb;
			$done = 0;
			foreach ( array_chunk( $ids, 100 ) as $chunk ) {
				$in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				$args = array_merge( array( gmdate( 'Y-m-d H:i:s' ), substr( sanitize_key( (string) $code ), 0, 64 ) ), $chunk );
				$n    = self::quiet_query( $wpdb->prepare( 'UPDATE ' . self::table_name() . " SET status = 'resolved', resolved_at = %s WHERE code = %s AND status = 'open' AND id IN ({$in})", $args ) );
				$done += false === $n ? 0 : absint( $n );
			}
			return $done;
		} catch ( Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Origin of product markers (product_sync_incomplete, product_variable_stuck_simple).
	 *
	 * The Custom row's own times cannot tell: stores come from 10.33.67 (no
	 * Custom Storage), so every Custom row is first written by the backfill after
	 * the upgrade gap began (created_at = updated_at = then). The marker time is
	 * therefore taken from the LEGACY Product Map row (its updated_at while it
	 * carries sync_incomplete), and a Custom row the backfill mirrored after the
	 * gap for a product that existed before it, untouched since, still carries the
	 * mirrored (pre-existing) state. See marker_origin_from().
	 *
	 * @param int[]     $product_ids     Woo product ids.
	 * @param bool|null $repairs_pending Release residue repairs pending, as the
	 *                                   caller saw it before acting (null = now).
	 * @return array<int,string> Origin per product id.
	 */
	public static function product_marker_origins( $product_ids, $repairs_pending = null ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $product_ids ) ) ) );
		$out = array();
		if ( empty( $ids ) ) {
			return $out;
		}
		$gap = absint( get_option( 'mobo_core_upgrade_gap_started_at', 0 ) );
		/* Read per call (one batch per report), never cached across the request:
		 * a repair finishing mid-request must not leave a stale answer. */
		$pending = null !== $repairs_pending
			? (bool) $repairs_pending
			: ( class_exists( 'Mobo_Core_Migration' ) && method_exists( 'Mobo_Core_Migration', 'release_repairs_pending' ) && Mobo_Core_Migration::release_repairs_pending() );
		$facts = $gap > 0 && ! $pending ? self::product_marker_facts( $ids ) : array();
		foreach ( $ids as $id ) {
			$out[ $id ] = self::marker_origin_from( $gap, $pending, $facts[ $id ] ?? array() );
		}
		return $out;
	}

	/**
	 * Pure: origin of one product marker from its facts (unix times, 0 unknown):
	 * legacyCreated / legacyUpdated / legacyIncomplete (legacy Product Map row),
	 * customCreated / customUpdated (Custom products row), postCreated (Woo post).
	 *  1. no upgrade recorded -> runtime; release residue repairs pending -> preexisting;
	 *  2. the legacy row carries the incomplete marker: last written before the
	 *     gap -> preexisting; written after the gap -> runtime (a post-gap
	 *     failure, dual-written) - unless that legacy row was itself created
	 *     after the gap for a pre-gap product and not written since (seeded /
	 *     mirrored by the migration): then rule 3 decides;
	 *  3. no legacy incomplete marker (10.33.67 meta-only markers), or a seeded
	 *     legacy row: the Custom row was created after the gap (by the backfill)
	 *     for a product that existed before it and was not written again since
	 *     -> preexisting (the mirrored legacy state);
	 *  4. a Custom row last written before the gap -> preexisting;
	 *  5. otherwise runtime.
	 *
	 * @return string
	 */
	public static function marker_origin_from( $gap_started_at, $repairs_pending, $facts ) {
		$gap = absint( $gap_started_at );
		if ( $gap <= 0 ) {
			return 'runtime';
		}
		if ( $repairs_pending ) {
			return 'preexisting';
		}
		$f              = is_array( $facts ) ? $facts : array();
		$legacy_updated = absint( $f['legacyUpdated'] ?? 0 );
		$custom_created = absint( $f['customCreated'] ?? 0 );
		$custom_updated = absint( $f['customUpdated'] ?? 0 );
		$post_created   = absint( $f['postCreated'] ?? 0 );
		$legacy_created = absint( $f['legacyCreated'] ?? 0 );
		$pre_gap_post   = $post_created > 0 && $post_created < $gap;
		$seeded_legacy  = $legacy_created >= $gap && $legacy_updated <= $legacy_created + self::MIRROR_TOUCH_SECONDS && $pre_gap_post;
		if ( ! empty( $f['legacyIncomplete'] ) && $legacy_updated > 0 ) {
			if ( $legacy_updated < $gap ) {
				return 'preexisting';
			}
			if ( ! $seeded_legacy ) {
				return 'runtime';
			}
		}
		if ( ( empty( $f['legacyIncomplete'] ) || $seeded_legacy ) && $custom_created >= $gap && $pre_gap_post && $custom_updated <= $custom_created + self::MIRROR_TOUCH_SECONDS ) {
			return 'preexisting';
		}
		if ( $custom_updated > 0 && $custom_updated < $gap ) {
			return 'preexisting';
		}
		return 'runtime';
	}

	/** A Custom row written again within this many seconds of its creation is still the mirrored state. */
	const MIRROR_TOUCH_SECONDS = 120;

	/** @return array<int,array> Marker facts per product id (bounded, indexed lookups; never throws). */
	private static function product_marker_facts( $ids ) {
		global $wpdb;
		$facts = array();
		try {
			if ( ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready() ) {
				return $facts;
			}
			$ids  = array_slice( $ids, 0, 500 );
			$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$time = static function ( $v ) {
				$v = (string) $v;
				$t = ( '' !== $v && '0000-00-00 00:00:00' !== $v ) ? strtotime( $v . ' UTC' ) : 0;
				return false === $t ? 0 : (int) $t;
			};
			$prev   = $wpdb->suppress_errors( true );
			$custom = $wpdb->get_results( $wpdb->prepare( 'SELECT woo_product_id id, connection_id c, product_guid g, created_at ca, updated_at ua FROM ' . Mobo_Core_Storage_Schema::table_name( 'products' ) . " WHERE woo_product_id IN ({$in})", $ids ), ARRAY_A );
			$posts  = $wpdb->get_results( $wpdb->prepare( "SELECT ID id, post_date_gmt d FROM {$wpdb->posts} WHERE ID IN ({$in})", $ids ), ARRAY_A );
			$wpdb->suppress_errors( $prev );
			$guids = array();
			$cids  = array();
			foreach ( is_array( $custom ) ? $custom : array() as $row ) {
				$id = absint( $row['id'] );
				$facts[ $id ]  = array( 'customCreated' => $time( $row['ca'] ), 'customUpdated' => $time( $row['ua'] ) );
				$guids[ $id ]  = (string) $row['g'];
				$cids[ absint( $row['c'] ) ] = true;
			}
			foreach ( is_array( $posts ) ? $posts : array() as $row ) {
				$facts[ absint( $row['id'] ) ]['postCreated'] = $time( $row['d'] );
			}
			if ( ! empty( $cids ) && class_exists( 'Mobo_Core_Product_Map' ) && Mobo_Core_Product_Map::table_exists() ) {
				/* Index wp_post_id (connection_id, wp_post_id); the GUID is compared in
				 * PHP (no cross-table collation in SQL). */
				$cid_list = array_keys( $cids );
				$sql      = 'SELECT wp_post_id id, remote_guid g, sync_incomplete i, created_at ca, updated_at ua FROM ' . Mobo_Core_Product_Map::table_name()
					. ' WHERE connection_id IN (' . implode( ',', array_fill( 0, count( $cid_list ), '%d' ) ) . ") AND wp_post_id IN ({$in}) AND object_type = 'product'";
				$prev   = $wpdb->suppress_errors( true );
				$legacy = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $cid_list, $ids ) ), ARRAY_A );
				$wpdb->suppress_errors( $prev );
				foreach ( is_array( $legacy ) ? $legacy : array() as $row ) {
					$id = absint( $row['id'] );
					if ( isset( $guids[ $id ] ) && '' !== $guids[ $id ] && (string) $row['g'] !== $guids[ $id ] ) {
						continue; // A retargeted legacy row of another Source product.
					}
					$facts[ $id ]['legacyCreated']    = $time( $row['ca'] ?? '' );
					$facts[ $id ]['legacyUpdated']    = $time( $row['ua'] );
					$facts[ $id ]['legacyIncomplete'] = ! empty( $row['i'] );
				}
			}
		} catch ( Throwable $e ) {
			return $facts;
		}
		return $facts;
	}

	/**
	 * Pure: the origin of a problem: an explicit valid 'origin' argument wins;
	 * otherwise migration-scoped items and the known migration codes are
	 * 'migration', everything else 'runtime'.
	 *
	 * @param string $code     Problem code.
	 * @param string $scope    Problem scope.
	 * @param string $explicit Origin passed by the caller ('' = default).
	 * @return string
	 */
	public static function origin_for( $code, $scope, $explicit = '' ) {
		$explicit = sanitize_key( (string) $explicit );
		if ( in_array( $explicit, self::ORIGINS, true ) ) {
			return $explicit;
		}
		$code = sanitize_key( (string) $code );
		if ( 'migration' === (string) $scope || 0 === strpos( $code, 'migration_' ) || 0 === strpos( $code, 'storage_backfill_' ) || in_array( $code, self::MIGRATION_CODES, true ) ) {
			return 'migration';
		}
		return 'runtime';
	}

	/**
	 * Pure: personal-data-free, bounded JSON of the data map.
	 *
	 * @param array $data Data.
	 * @return string
	 */
	public static function encode_data( $data ) {
		$clean = self::scrub_data( $data, 0 );
		$json  = function_exists( 'wp_json_encode' ) ? wp_json_encode( $clean ) : json_encode( $clean );
		while ( is_string( $json ) && strlen( $json ) > self::MAX_DATA_BYTES && ! empty( $clean ) ) {
			array_pop( $clean ); // never the marker: it is added only to the encoded copy
			$copy      = $clean + array( '_truncated' => true );
			$json      = function_exists( 'wp_json_encode' ) ? wp_json_encode( $copy ) : json_encode( $copy );
		}
		return is_string( $json ) && strlen( $json ) <= self::MAX_DATA_BYTES ? $json : '{"_truncated":true}';
	}

	/** Pure: drop personal keys, redact personal-looking values, bound depth/length. */
	private static function scrub_data( $data, $depth ) {
		$out = array();
		foreach ( (array) $data as $key => $value ) {
			$k = (string) $key;
			if ( preg_match( '/name|phone|mobile|tel|email|e_mail|address|addr|street|city|postcode|post_code|zip|national|customer|billing|shipping_(first|last|addr|city|phone)|recipient|ip_?address/i', $k ) && ! preg_match( '/^(product|variant|variation|attribute|option|class|callback|filter|file|host|source|provider|code|type|stage)[_a-z]*name$/i', $k ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$out[ $k ] = $depth < 2 ? self::scrub_data( array_slice( $value, 0, 20, true ), $depth + 1 ) : '[array]';
			} elseif ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
				$out[ $k ] = $value;
			} else {
				$out[ $k ] = self::cut( self::scrub_string( (string) $value ), 300 );
			}
			if ( count( $out ) >= 40 ) {
				break;
			}
		}
		return $out;
	}

	/** Pure: redact e-mail addresses and phone-like numbers in free text. */
	public static function scrub_string( $text ) {
		$text = preg_replace( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', (string) $text );
		$text = preg_replace( '/(?<![\d\-])(?:\+?98|0098|0)?9\d{9}(?!\d)/', '[phone]', (string) $text );
		return (string) $text;
	}

	/** Row -> schema item. */
	private static function row_to_item( $r ) {
		$cid  = absint( $r['connection_id'] ?? 0 );
		$conn = self::connection_meta( $cid );
		$data = json_decode( (string) ( $r['data_json'] ?? '' ), true );
		$ts   = static function ( $v ) {
			return ( null === $v || '' === (string) $v ) ? null : gmdate( 'c', strtotime( (string) $v . ' UTC' ) );
		};
		return array(
			'id'           => (string) $r['id'],
			'code'         => (string) $r['code'],
			'severity'     => (string) $r['severity'],
			'scope'        => (string) $r['scope'],
			'connectionId' => $cid,
			'providerKey'  => $conn['providerKey'],
			'sourceKey'    => $conn['sourceKey'],
			'objectType'   => (string) $r['object_type'],
			'objectId'     => (string) $r['object_id'],
			'remoteGuid'   => (string) $r['remote_guid'],
			'title'        => (string) $r['title'],
			'detail'       => (string) $r['detail'],
			'origin'       => is_array( $data ) && in_array( (string) ( $data['_origin'] ?? '' ), self::ORIGINS, true ) ? (string) $data['_origin'] : self::origin_for( (string) $r['code'], (string) $r['scope'] ),
			'data'         => is_array( $data ) ? $data : array(),
			'attempts'     => absint( $r['attempts'] ),
			'firstSeenAt'  => $ts( $r['first_seen_at'] ?? null ),
			'lastSeenAt'   => $ts( $r['last_seen_at'] ?? null ),
			'status'       => 'resolved' === (string) $r['status'] ? 'resolved' : 'open',
			'resolvedAt'   => $ts( $r['resolved_at'] ?? null ),
		);
	}

	/** Keep the table bounded (resolved first, then info, then warn; errors stay). */
	private static function enforce_cap() {
		global $wpdb;
		$table = self::table_name();
		foreach ( array( "status = 'resolved'", "status = 'open' AND severity = 'info'", "status = 'open' AND severity = 'warn'" ) as $where ) {
			$total = absint( $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );
			$excess = $total - self::MAX_ITEMS;
			if ( $excess <= 0 ) {
				return;
			}
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE {$where} ORDER BY COALESCE(resolved_at, last_seen_at) ASC, last_seen_at ASC LIMIT %d", $excess ) );
			if ( ! empty( $ids ) ) {
				$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
				self::quiet_query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids ) );
			}
		}
	}

	const CREATE_FAILED_OPTION = 'mobo_core_problem_report_create_failed_at';
	const CREATE_RETRY_SECONDS = 21600;

	/** @var bool M4: a CREATE already failed in this request. */
	private static $create_failed = false;

	/**
	 * Pure: whether a CREATE may be retried now (M4: never on every record()).
	 *
	 * @param int $failed_at Last persistent failure (0 = none).
	 * @param int $now       Now.
	 * @return bool
	 */
	public static function create_retry_allowed( $failed_at, $now ) {
		$failed_at = absint( $failed_at );
		return $failed_at <= 0 || ( absint( $now ) - $failed_at ) >= self::CREATE_RETRY_SECONDS;
	}

	/**
	 * Pure (M4): byte length of the code_object index for a key-length limit check.
	 * utf8mb4 = 4 bytes per character; bigint = 8 bytes.
	 *
	 * @param int $code_chars   Indexed characters of code.
	 * @param int $object_chars Indexed characters of object_key.
	 * @return int
	 */
	public static function code_object_index_bytes( $code_chars = 48, $object_chars = 100 ) {
		return 4 * absint( $code_chars ) + 8 + 4 * absint( $object_chars );
	}

	/** Create the table once (best effort). @return bool */
	private static function ensure_table() {
		if ( self::table_exists_cached() ) {
			return true;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}
		/* M4: a failed CREATE (key too long on MyISAM/old InnoDB, no privilege) is
		 * not retried on every record(); per request, then every 6 h. */
		if ( self::$create_failed || ( function_exists( 'get_option' ) && ! self::create_retry_allowed( absint( get_option( self::CREATE_FAILED_OPTION, 0 ) ), time() ) ) ) {
			return false;
		}
		try {
			$table   = self::table_name();
			$collate = class_exists( 'Mobo_Core_Database_Charset' ) && method_exists( 'Mobo_Core_Database_Charset', 'schema_charset_collate' ) ? Mobo_Core_Database_Charset::schema_charset_collate() : ( method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '' );
			self::quiet_query(
				"CREATE TABLE IF NOT EXISTS {$table} (
					id char(40) NOT NULL,
					code varchar(64) NOT NULL,
					severity varchar(8) NOT NULL DEFAULT 'warn',
					scope varchar(32) NOT NULL DEFAULT 'product',
					connection_id bigint(20) unsigned NOT NULL DEFAULT 0,
					object_type varchar(32) NOT NULL DEFAULT '',
					object_id varchar(64) NOT NULL DEFAULT '',
					object_key varchar(191) NOT NULL DEFAULT '',
					remote_guid varchar(191) NOT NULL DEFAULT '',
					title varchar(190) NOT NULL DEFAULT '',
					detail text NULL,
					data_json text NULL,
					attempts int(10) unsigned NOT NULL DEFAULT 1,
					first_seen_at datetime NOT NULL,
					last_seen_at datetime NOT NULL,
					status varchar(10) NOT NULL DEFAULT 'open',
					resolved_at datetime NULL,
					PRIMARY KEY  (id),
					KEY status_seen (status, last_seen_at),
					KEY code_object (code(48), connection_id, object_key(100))
				) {$collate}"
			);
			self::$table_ready = null;
			$ready = self::table_exists_cached();
			if ( $ready && function_exists( 'update_option' ) ) {
				update_option( self::TABLE_OPTION, self::TABLE_VERSION, false );
				if ( function_exists( 'delete_option' ) ) {
					delete_option( self::CREATE_FAILED_OPTION );
				}
			} elseif ( ! $ready ) {
				self::$create_failed = true;
				if ( function_exists( 'update_option' ) ) {
					update_option( self::CREATE_FAILED_OPTION, time(), false );
				}
			}
			return $ready;
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/** @return bool */
	private static function table_exists_cached() {
		if ( null !== self::$table_ready ) {
			return self::$table_ready;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}
		$table = self::table_name();
		$prev  = $wpdb->suppress_errors( true );
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		$wpdb->suppress_errors( $prev );
		self::$table_ready = ( $table === $found );
		return self::$table_ready;
	}

	/** Run a write with DB errors suppressed (never prints, never throws). @return int|false */
	private static function quiet_query( $sql ) {
		global $wpdb;
		$prev = $wpdb->suppress_errors( true );
		try {
			$result = $wpdb->query( $sql );
		} catch ( Throwable $e ) {
			$result = false;
		}
		$wpdb->suppress_errors( $prev );
		return $result;
	}

	/** @return int */
	private static function effective_connection_id() {
		return class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
	}

	/** @return array{providerKey:string,sourceKey:string} */
	private static function connection_meta( $cid ) {
		if ( ! isset( self::$connection_cache[ $cid ] ) ) {
			$row = $cid > 0 && class_exists( 'Mobo_Core_Connection_Repository' ) && method_exists( 'Mobo_Core_Connection_Repository', 'get_by_id' ) ? Mobo_Core_Connection_Repository::get_by_id( $cid ) : null;
			self::$connection_cache[ $cid ] = array(
				/* merge-1122: provider keys contain dots (portal.ir); sanitize_key() made
				 * them "portalir" and the Backend's ownership filter dropped every item. */
				'providerKey' => is_array( $row ) ? self::provider_key( (string) ( $row['provider_key'] ?? '' ) ) : '',
				'sourceKey'   => is_array( $row ) ? sanitize_key( (string) ( $row['source_key'] ?? '' ) ) : '',
			);
		}
		return self::$connection_cache[ $cid ];
	}

	/** Provider key as the Backend stores it (lowercase, dots kept). @return string */
	public static function provider_key( $key ) {
		$key = class_exists( 'Mobo_Core_Provider_Registry' ) ? Mobo_Core_Provider_Registry::normalize_key( $key ) : strtolower( trim( (string) $key ) );
		return substr( (string) preg_replace( '/[^a-z0-9._\-]/', '', $key ), 0, 64 );
	}

	/** sanitize_textarea_field() when WordPress is loaded, a plain strip otherwise. */
	private static function textarea( $text ) {
		return function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( $text ) : trim( strip_tags( (string) $text ) );
	}

	/** Test hook. */
	public static function reset_cache() {
		self::$table_ready      = null;
		self::$connection_cache = array();
		self::$writes           = 0;
	}
}

