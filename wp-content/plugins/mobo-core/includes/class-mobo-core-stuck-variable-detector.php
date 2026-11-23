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
 * Positive evidence of "should be variable" (review 4): Mobo variation map
 * rows whose parent is this product, or at least two Source variants for its
 * GUID in the custom variant table. NOT evidence: _product_attributes with
 * is_variation=1 - Mobo writes every attribute with set_variation( true ),
 * also on genuinely simple products (griffinstore: 494 false reports). A
 * product the Source made simple (_mobo_simple_variant_mapped = 1 or a
 * simple_variant_guid in mobo_products) is never a candidate; a failed
 * simple -> variable conversion is reported as product_type_not_persisted by
 * Mobo_Core_Product_Type_Policy. Read-only SQL; requeue() never deletes anything.
 *
 * By design (review 5): in legacy mode (no custom tables yet) a product left
 * Simple by an older build, with no Mobo variation map rows, is not reported
 * here. It is covered on its next variant event: UpdateVariant ->
 * process_update_variant_payload_unlocked() -> ensure_product_type_for_variants()
 * -> Mobo_Core_Product_Type_Policy::to_variable(), which records
 * product_type_not_persisted (error) when the conversion does not persist.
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
	const GRACE_SECONDS         = 1800;
	/* Review 2: in-flight signals can keep a candidate silent at most until
	 * GRACE + IN_FLIGHT_CAP after it was first seen (a permanent apply failure
	 * leaves desired > applied forever; deltas renew delivery times).
	 * Review 3: the cap counts ACTIVE time only. The clock (the shifted
	 * firstSeen anchor) is paused while the product makes apply progress, while
	 * its own events wait in a queue that is draining, while its Connection is
	 * disabled, and over an outage (a refresh gap far beyond the interval). So
	 * "stuck past the cap" means: no progress for this product AND its queue not
	 * draining for GRACE + IN_FLIGHT_CAP.
	 * Review 4: the queue pause (and the "waiting event is in flight" shortcut)
	 * stops after QUEUE_PAUSE_CEILING in total, so an event that is deferred
	 * forever without an error still surfaces; the queue drains for a product
	 * only through claimed, non-superseded rows that are not newer than its
	 * oldest waiting row; the outage comes from the runner's heartbeat gaps
	 * (sparse 15/30-min cron is not an outage). */
	const IN_FLIGHT_CAP         = 7200;
	const DRAIN_WINDOW          = 900;
	const QUEUE_PAUSE_CEILING   = 43200;
	const RUNNER_OUTAGE_GAP     = 3600;
	const BEAT_OPTION           = 'mobo_core_stuck_variable_runner_beat';
	/* Review 5: a refresh older than this runs before the rounds whatever its
	 * last duration (with at least FORCE_BUDGET_SECONDS of slice left). */
	const FORCE_BEFORE_AGE      = 7200;
	const FORCE_BUDGET_SECONDS  = 15;
	const PRESELECT_CURSOR_OPTION = 'mobo_core_stuck_variable_preselect_cursor';
	const REFRESH_INTERVAL      = 300;
	const SLOW_REFRESH_SECONDS  = 3.0;
	const SLOW_REFRESH_INTERVAL = 1800;
	const CLASSIFY_WINDOW       = 200;
	const REFRESH_OPTION        = 'mobo_core_stuck_variable_refreshed_at';
	const DURATION_OPTION       = 'mobo_core_stuck_variable_refresh_seconds';
	const FIRST_SEEN_OPTION     = 'mobo_core_stuck_variable_first_seen';
	const CURSOR_OPTION         = 'mobo_core_stuck_variable_cursor';
	const CLASS_IN_FLIGHT       = 'in_flight';
	const CLASS_GRACE           = 'grace';
	const CLASS_RECOVERING      = 'recovering';
	const CLASS_STUCK           = 'stuck';
	const CLASS_UNKNOWN         = 'unknown';

	/**
	 * Pre-selection SQL for ONE Connection (ordered, bounded, after an ID):
	 * Simple, incomplete, no live variations, not held, not made simple by the
	 * Source; has_vm flags Mobo variation map rows for its GUID (same table, same
	 * collation, index parent_object). The Source-variant evidence is checked by
	 * find_rows() with GUID literals (no Map<->Custom column join: collation-safe
	 * and index-friendly on (connection_id, product_guid)).
	 * Review 2: every Mobo index leads with connection_id.
	 * Review 4: positive evidence only (see the class comment).
	 *
	 * @param string     $prefix        Table prefix.
	 * @param int        $limit         Limit.
	 * @param int        $connection_id Connection.
	 * @param array|null $tables        products/variants custom table names ('' = table missing, e.g. during the migration); null = default names.
	 * @param int        $after_id      Only products with a larger ID (paging).
	 * @return string
	 */
	public static function sql( $prefix, $limit = 200, $connection_id = 0, $tables = null, $after_id = 0 ) {
		$p        = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $prefix );
		$limit    = max( 1, min( 1000, absint( $limit ) ) );
		$cid      = absint( $connection_id );
		$after    = absint( $after_id );
		$tables   = is_array( $tables ) ? $tables : array( 'products' => $p . 'mobo_products', 'variants' => $p . 'mobo_variants' );
		$products = preg_replace( '/[^A-Za-z0-9_]/', '', (string) ( $tables['products'] ?? '' ) );
		/* Source made it simple: never a candidate. */
		$not_simple = "AND NOT EXISTS ( SELECT 1 FROM {$p}postmeta s WHERE s.post_id = p.ID AND s.meta_key = '_mobo_simple_variant_mapped' AND s.meta_value = '1' )";
		if ( '' !== $products ) {
			$not_simple .= "
			  AND NOT EXISTS ( SELECT 1 FROM {$products} sp WHERE sp.woo_product_id = p.ID AND sp.simple_variant_guid IS NOT NULL AND sp.simple_variant_guid <> '' )";
		}
		return "SELECT p.ID, m.connection_id, m.remote_guid,
			  EXISTS ( SELECT 1 FROM {$p}mobo_product_map vm WHERE vm.connection_id = m.connection_id AND vm.parent_remote_guid = m.remote_guid AND vm.object_type = 'variation' ) AS has_vm
			FROM {$p}posts p
			JOIN {$p}term_relationships r ON r.object_id = p.ID
			JOIN {$p}term_taxonomy tt ON tt.term_taxonomy_id = r.term_taxonomy_id AND tt.taxonomy = 'product_type'
			JOIN {$p}terms t ON t.term_id = tt.term_id AND t.slug = 'simple'
			JOIN {$p}mobo_product_map m ON m.connection_id = {$cid} AND m.wp_post_id = p.ID AND m.object_type = 'product'
			WHERE p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft') AND p.ID > {$after}
			  AND m.remote_guid <> ''
			  AND ( m.sync_incomplete = 1 OR EXISTS ( SELECT 1 FROM {$p}postmeta i WHERE i.post_id = p.ID AND i.meta_key = 'mobo_sync_incomplete' AND i.meta_value = '1' ) )
			  AND NOT EXISTS ( SELECT 1 FROM {$p}posts v WHERE v.post_parent = p.ID AND v.post_type = 'product_variation' AND v.post_status <> 'trash' )
			  AND NOT EXISTS ( SELECT 1 FROM {$p}postmeta h WHERE h.post_id = p.ID AND h.meta_key = '_mbcore_attribute_hold' AND h.meta_value <> '' )
			  {$not_simple}
			ORDER BY p.ID ASC LIMIT {$limit}";
	}

	/**
	 * Custom state table names when they exist ('' when missing, e.g. before
	 * the custom-storage migration created them).
	 *
	 * @return array{products:string,variants:string}
	 */
	public static function state_tables() {
		global $wpdb;
		$out = array( 'products' => '', 'variants' => '' );
		foreach ( array( 'products' => 'Mobo_Core_Product_State_Repository', 'variants' => 'Mobo_Core_Variant_State_Repository' ) as $k => $repo ) {
			$t = class_exists( $repo ) ? (string) call_user_func( array( $repo, 'table_name' ) ) : $wpdb->prefix . 'mobo_' . $k;
			if ( '' !== $t && $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) ) {
				$out[ $k ] = $t;
			}
		}
		return $out;
	}

	/**
	 * Source variant rows per product GUID of one Connection (GUID literals,
	 * index (connection_id, product_guid), chunks of 200).
	 *
	 * @param int      $cid   Connection.
	 * @param string[] $guids Product GUIDs.
	 * @param string   $table Variant table ('' = missing).
	 * @return array<string,int> lower-case GUID => rows
	 */
	public static function variant_counts( $cid, $guids, $table ) {
		global $wpdb;
		$out   = array();
		$table = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $table );
		$guids = array_values( array_unique( array_filter( array_map( 'strval', (array) $guids ), 'strlen' ) ) );
		if ( '' === $table || empty( $guids ) ) {
			return $out;
		}
		foreach ( array_chunk( $guids, 200 ) as $chunk ) {
			$ph    = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$wpdb->last_error = '';
			$found = $wpdb->get_results( $wpdb->prepare( "SELECT product_guid, COUNT(*) AS n FROM {$table} WHERE connection_id = %d AND product_guid IN ({$ph}) GROUP BY product_guid", array_merge( array( absint( $cid ) ), $chunk ) ), ARRAY_A );
			if ( '' !== (string) $wpdb->last_error || ! is_array( $found ) ) {
				continue;
			}
			foreach ( $found as $r ) {
				$g         = strtolower( (string) ( $r['product_guid'] ?? '' ) );
				$out[ $g ] = ( $out[ $g ] ?? 0 ) + absint( $r['n'] ?? 0 );
			}
		}
		return $out;
	}

	const PRESELECT_PAGE  = 1000;
	const PRESELECT_PAGES = 5;

	/** @var array<int,array>|null cid => scanned (after, upto] ID ranges of the last find_rows(). */
	private static $scanned = null;

	/**
	 * Affected products with their owning Connection, bounded. Positive evidence
	 * (review 4): Mobo variation map rows, or at least two Source variants for
	 * the GUID in the same Connection. Review 5: the pre-selection resumes from
	 * a persistent per-Connection cursor and wraps, so candidates beyond
	 * PRESELECT_PAGES x PRESELECT_PAGE incomplete products are reached in later
	 * refreshes; the scanned ID ranges are kept so that only clocks inside them
	 * are pruned.
	 *
	 * @param int $limit Limit.
	 * @return array<int,array{id:int,cid:int}>
	 */
	public static function find_rows( $limit = 200 ) {
		global $wpdb;
		self::$scanned = null;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}
		$table = $wpdb->prefix . 'mobo_product_map';
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return array();
		}
		$limit   = max( 1, min( 1000, absint( $limit ) ) );
		$tables  = self::state_tables();
		$cursors = get_option( self::PRESELECT_CURSOR_OPTION, array() );
		$cursors = is_array( $cursors ) ? $cursors : array();
		$next_cursors = array();
		$scanned      = array();
		/* Index-only: (connection_id, object_type) prefix. */
		$cids = $wpdb->get_col( "SELECT DISTINCT connection_id FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		$rows = array();
		foreach ( array_map( 'absint', is_array( $cids ) ? $cids : array() ) as $cid ) {
			$start  = absint( $cursors[ $cid ] ?? 0 );
			$after  = $start;
			$wrap   = false;
			$next   = 0;
			$ranges = array();
			for ( $page = 0; $page < self::PRESELECT_PAGES && count( $rows ) < $limit; $page++ ) {
				$pre  = $wpdb->get_results( self::sql( $wpdb->prefix, self::PRESELECT_PAGE, $cid, $tables, $after ), ARRAY_A );
				$pre  = is_array( $pre ) ? array_values( $pre ) : array();
				$full = count( $pre ) >= self::PRESELECT_PAGE;
				if ( $wrap ) {
					$kept_pre = array_values( array_filter( $pre, static function ( $r ) use ( $start ) { return absint( $r['ID'] ?? 0 ) <= $start; } ) );
					$full     = $full && count( $kept_pre ) === count( $pre );
					$pre      = $kept_pre;
				}
				$need = array();
				foreach ( $pre as $r ) {
					if ( empty( $r['has_vm'] ) ) {
						$need[] = (string) ( $r['remote_guid'] ?? '' );
					}
				}
				$counts  = self::variant_counts( $cid, $need, $tables['variants'] );
				$last    = $after;
				$stopped = false;
				foreach ( $pre as $r ) {
					if ( count( $rows ) >= $limit ) {
						$stopped = true;
						break;
					}
					$last = max( $last, absint( $r['ID'] ?? 0 ) );
					if ( ! empty( $r['has_vm'] ) || ( $counts[ strtolower( (string) ( $r['remote_guid'] ?? '' ) ) ] ?? 0 ) >= 2 ) {
						$rows[] = array( 'id' => absint( $r['ID'] ?? 0 ), 'cid' => absint( $r['connection_id'] ?? $cid ) );
					}
				}
				if ( $full || $stopped ) {
					$ranges[] = array( $after, $last );
					$after    = $last;
					$next     = $last;
					continue;
				}
				/* The end of this pass. */
				$ranges[] = array( $after, $wrap ? $start : PHP_INT_MAX );
				if ( ! $wrap && $start > 0 ) {
					$wrap  = true;
					$after = 0;
					$next  = 0;
					continue;
				}
				$next = 0;
				break;
			}
			$scanned[ $cid ] = $ranges;
			if ( $next > 0 ) {
				$next_cursors[ $cid ] = $next;
			}
		}
		if ( $next_cursors !== $cursors ) {
			update_option( self::PRESELECT_CURSOR_OPTION, $next_cursors, false );
		}
		self::$scanned = $scanned;
		usort( $rows, static function ( $a, $b ) { return $a['id'] - $b['id']; } );
		return array_slice( $rows, 0, $limit );
	}

	/**
	 * Whether the last find_rows() examined this product (its clock may be
	 * pruned when it is no longer a candidate). Without scan data: true.
	 *
	 * @param int $cid Connection.
	 * @param int $id  Product ID.
	 * @return bool
	 */
	public static function was_scanned( $cid, $id ) {
		if ( ! is_array( self::$scanned ) ) {
			return true;
		}
		foreach ( self::$scanned[ absint( $cid ) ] ?? array() as $range ) {
			if ( absint( $id ) > $range[0] && absint( $id ) <= $range[1] ) {
				return true;
			}
		}
		return ! isset( self::$scanned[ absint( $cid ) ] );
	}

	/**
	 * Affected product ids.
	 *
	 * @param int $limit Limit.
	 * @return int[]
	 */
	public static function find( $limit = 200 ) {
		return array_values( array_map( static function ( $r ) { return $r['id']; }, self::find_rows( $limit ) ) );
	}

	/**
	 * Pure: classify one candidate. The grace is anchored to the candidate's
	 * clock (firstSeen, shifted forward over paused time); past GRACE +
	 * IN_FLIGHT_CAP of ACTIVE time it is stuck whatever the signals.
	 *
	 * @param array $signals firstSeen(int, the shifted anchor), pendingEvents(bool), revisionBehind(bool) (both fresh-only),
	 *                       queuedEvents(bool, waiting without an error, any age), queueDraining(bool), queuePausedSeconds(int),
	 *                       connectionDisabled(bool), snapshotRequested(bool).
	 * @param int   $now     Unix time.
	 * @param int   $grace   Grace seconds.
	 * @param int   $cap     In-flight cap after the grace.
	 * @return string in_flight|grace|recovering|stuck
	 */
	public static function classify( $signals, $now, $grace = self::GRACE_SECONDS, $cap = self::IN_FLIGHT_CAP ) {
		$signals = is_array( $signals ) ? $signals : array();
		$now     = absint( $now );
		$first   = absint( $signals['firstSeen'] ?? 0 );
		if ( $first <= 0 || $first > $now ) {
			$first = $now;
		}
		$age = $now - $first;
		if ( $age >= absint( $grace ) + absint( $cap ) ) {
			return self::CLASS_STUCK;
		}
		if ( ! empty( $signals['pendingEvents'] ) || ! empty( $signals['revisionBehind'] ) ) {
			return self::CLASS_IN_FLIGHT;
		}
		/* Review 3: an event waiting (no error) behind a backlog is in flight
		 * while its Connection's queue is draining, however long ago it was
		 * touched; a disabled Connection holds its queue on purpose.
		 * Review 4: the draining shortcut ends at QUEUE_PAUSE_CEILING. */
		$queue_paused = absint( $signals['queuePausedSeconds'] ?? 0 );
		if ( ! empty( $signals['queuedEvents'] ) && ( ! empty( $signals['connectionDisabled'] ) || ( ! empty( $signals['queueDraining'] ) && $queue_paused < self::QUEUE_PAUSE_CEILING ) ) ) {
			return self::CLASS_IN_FLIGHT;
		}
		if ( $age < absint( $grace ) ) {
			return self::CLASS_GRACE;
		}
		if ( ! empty( $signals['snapshotRequested'] ) ) {
			return self::CLASS_RECOVERING;
		}
		return self::CLASS_STUCK;
	}

	/**
	 * Pure: why the candidate's clock is paused for the interval since its last
	 * tick: 'progress' (apply progress on the product or its variants),
	 * 'disabled' (its Connection is disabled), 'queue' (its own events wait in a
	 * draining queue, until QUEUE_PAUSE_CEILING in total), '' (it runs).
	 *
	 * @param array $signals Signals (progressed, connectionDisabled, queuedEvents, queueDraining, queuePausedSeconds).
	 * @return string
	 */
	public static function pause_kind( $signals ) {
		$s = is_array( $signals ) ? $signals : array();
		if ( ! empty( $s['progressed'] ) ) {
			return 'progress';
		}
		if ( ! empty( $s['connectionDisabled'] ) ) {
			return 'disabled';
		}
		if ( ! empty( $s['queuedEvents'] ) && ! empty( $s['queueDraining'] ) && absint( $s['queuePausedSeconds'] ?? 0 ) < self::QUEUE_PAUSE_CEILING ) {
			return 'queue';
		}
		return '';
	}

	/** Back-compat: whether the clock is paused. @return bool */
	public static function clock_paused( $signals ) {
		return '' !== self::pause_kind( $signals );
	}

	/**
	 * Pure: a stored clock entry. Legacy entries (review 2 stored a plain
	 * firstSeen int) keep their anchor and tick from now.
	 *
	 * @param mixed $entry Stored value.
	 * @param int   $now   Unix time.
	 * @return array{f:int,t:int,r:int,q:int} f anchor, t last tick, r applied-revision mark (-1 unknown), q total queue-paused seconds
	 */
	public static function clock_entry( $entry, $now ) {
		$now = absint( $now );
		if ( is_array( $entry ) ) {
			$f = absint( $entry['f'] ?? 0 );
			$t = absint( $entry['t'] ?? 0 );
			$r = isset( $entry['r'] ) ? (int) $entry['r'] : -1;
			$q = absint( $entry['q'] ?? 0 );
		} else {
			$f = absint( $entry );
			$t = $now;
			$r = -1;
			$q = 0;
		}
		$f = $f > 0 && $f <= $now ? $f : $now;
		$t = $t > 0 && $t <= $now ? max( $t, $f ) : $now;
		return array( 'f' => $f, 't' => $t, 'r' => $r, 'q' => $q );
	}

	/**
	 * Pure: advance a clock entry to $now; a paused interval shifts the anchor.
	 * A queue pause counts towards QUEUE_PAUSE_CEILING and stops there.
	 *
	 * @param mixed       $entry Stored value.
	 * @param int         $now   Unix time.
	 * @param string|bool $kind  pause_kind() (true = back-compat 'progress').
	 * @return array{f:int,t:int,r:int,q:int}
	 */
	public static function advance_clock( $entry, $now, $kind ) {
		$now  = absint( $now );
		$e    = self::clock_entry( $entry, $now );
		$d    = $now - $e['t'];
		$kind = true === $kind ? 'progress' : (string) $kind;
		if ( $d > 0 && '' !== $kind ) {
			$shift = 'queue' === $kind ? min( $d, max( 0, self::QUEUE_PAUSE_CEILING - $e['q'] ) ) : $d;
			$e['f'] = min( $now, $e['f'] + $shift );
			if ( 'queue' === $kind ) {
				$e['q'] += $shift;
			}
		}
		$e['t'] = $now;
		return $e;
	}

	/**
	 * Pure: outage seconds of one runner heartbeat gap. Gaps up to
	 * RUNNER_OUTAGE_GAP (sparse 15/30-min cron, WP-Cron) are normal; a longer gap
	 * counts one interval of active time, the rest is outage.
	 *
	 * @param int $gap Seconds between two runner invocations.
	 * @return int
	 */
	public static function outage_for_gap( $gap ) {
		$gap = absint( $gap );
		return $gap > self::RUNNER_OUTAGE_GAP ? $gap - self::REFRESH_INTERVAL : 0;
	}

	/**
	 * Pure (review 5): uncounted outage seconds of the gap since the last runner
	 * beat, also while it is still open (cron still down). countedUntil marks
	 * what an earlier refresh already took, so nothing is counted twice.
	 *
	 * @param int $at            Last runner beat.
	 * @param int $counted_until Outage counted up to this time (0 = none).
	 * @param int $now           Unix time.
	 * @return int
	 */
	public static function open_outage( $at, $counted_until, $now ) {
		$at  = absint( $at );
		$now = absint( $now );
		if ( $at <= 0 || $at > $now || $now - $at <= self::RUNNER_OUTAGE_GAP ) {
			return 0;
		}
		$start = max( $at + self::REFRESH_INTERVAL, absint( $counted_until ) );
		return $now > $start ? $now - $start : 0;
	}

	/**
	 * Runner heartbeat (called at the start of every runner invocation):
	 * accumulates outage seconds from gaps between invocations (one option
	 * write per minute at most).
	 *
	 * @param int|null $now Unix time.
	 * @return void
	 */
	public static function note_runner_beat( $now = null ) {
		$now  = null === $now ? time() : absint( $now );
		$beat = get_option( self::BEAT_OPTION, array() );
		$beat = is_array( $beat ) ? $beat : array();
		$at   = absint( $beat['at'] ?? 0 );
		if ( $at > 0 && $at <= $now && $now - $at < 60 ) {
			return;
		}
		$outage = min( 30 * DAY_IN_SECONDS, absint( $beat['outage'] ?? 0 ) + self::open_outage( $at, absint( $beat['countedUntil'] ?? 0 ), $now ) );
		update_option( self::BEAT_OPTION, array( 'at' => $now, 'outage' => $outage, 'countedUntil' => 0 ), false );
	}

	/**
	 * Outage seconds accumulated since the last refresh (and reset), plus the
	 * still-open gap since the last runner beat (review 5: an admin refresh during
	 * a long cron outage must not age candidates), marked as counted.
	 *
	 * @param int|null $now Unix time.
	 * @return int
	 */
	public static function take_outage( $now = null ) {
		$now  = null === $now ? time() : absint( $now );
		$beat = get_option( self::BEAT_OPTION, array() );
		if ( ! is_array( $beat ) ) {
			return 0;
		}
		$open   = self::open_outage( absint( $beat['at'] ?? 0 ), absint( $beat['countedUntil'] ?? 0 ), $now );
		$outage = min( 30 * DAY_IN_SECONDS, absint( $beat['outage'] ?? 0 ) + $open );
		if ( $outage <= 0 ) {
			return 0;
		}
		$beat['outage'] = 0;
		if ( $open > 0 ) {
			$beat['countedUntil'] = $now;
		}
		update_option( self::BEAT_OPTION, $beat, false );
		return $outage;
	}

	/** @return string Problem severity for a class ('' = not reported). */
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
	 * Queue state of one Connection: the newest event PROCESSED within
	 * DRAIN_WINDOW (claimed: try_count > 0; not superseded or retired at
	 * enqueue; index status_updated_id) per claim class (ProductUpdated /
	 * other), and enabled. A product's own queue drains only while no processed
	 * row of the SAME claim class is newer than its oldest waiting row of that
	 * class (a waiting UpdateVariant is legitimately overtaken by ProductUpdated).
	 *
	 * @param int $cid Connection.
	 * @param int $now Unix time.
	 * @return array{draining:bool,doneMaxId:int,doneMaxPu:int,doneMaxOther:int,disabled:bool}
	 */
	public static function queue_state( $cid, $now ) {
		global $wpdb;
		$out = array( 'draining' => false, 'doneMaxId' => 0, 'doneMaxPu' => 0, 'doneMaxOther' => 0, 'disabled' => false );
		if ( class_exists( 'Mobo_Core_Sync_Event_Store' ) && isset( $wpdb ) ) {
			$t   = Mobo_Core_Sync_Event_Store::table_name();
			/* Review 5: claims run ProductUpdated first, then by id, so the
			 * newest processed id is kept per claim class. */
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT MAX(CASE WHEN event_type = 'ProductUpdated' THEN id END) AS pu, MAX(CASE WHEN event_type <> 'ProductUpdated' THEN id END) AS other FROM {$t} WHERE connection_id = %d AND status = 'done' AND updated_at >= %s AND try_count > 0 AND ( progress_json IS NULL OR INSTR(progress_json, '\"superseded\":true') = 0 )", absint( $cid ), gmdate( 'Y-m-d H:i:s', absint( $now ) - self::DRAIN_WINDOW ) ), ARRAY_A );
			$out['doneMaxPu']    = absint( is_array( $row ) ? ( $row['pu'] ?? 0 ) : 0 );
			$out['doneMaxOther'] = absint( is_array( $row ) ? ( $row['other'] ?? 0 ) : 0 );
			$out['doneMaxId']    = max( $out['doneMaxPu'], $out['doneMaxOther'] );
			$out['draining']     = $out['doneMaxId'] > 0;
		}
		if ( absint( $cid ) > 0 && class_exists( 'Mobo_Core_Connection_Repository' ) && method_exists( 'Mobo_Core_Connection_Repository', 'get_by_id' ) ) {
			$conn = Mobo_Core_Connection_Repository::get_by_id( absint( $cid ) );
			$out['disabled'] = is_array( $conn ) && isset( $conn['is_enabled'] ) && 1 !== absint( $conn['is_enabled'] );
		}
		return $out;
	}

	/**
	 * Signals for candidates, Connection-scoped (index lookups):
	 * - pendingEvents: a pending/processing event touched within the grace;
	 * - queuedEvents: a pending/processing event waiting without an error (any age),
	 *   not deferred behind a busy product (progress waitingForProduct);
	 * - revisionBehind: revision lag touched within the grace and not failed;
	 * - applied: the applied-revision mark of the product and its variants;
	 * - queueDraining: the Connection processed events within DRAIN_WINDOW and
	 *   none newer than this product's oldest waiting row;
	 * - connectionDisabled: the owning Connection is disabled;
	 * - snapshotRequested: an open full-snapshot request.
	 *
	 * @param array $rows Candidates {id, cid}.
	 * @param int   $now  Unix time.
	 * @return array<int,array> id => signals
	 */
	public static function signals_for( $rows, $now = 0 ) {
		global $wpdb;
		$now    = absint( $now ) > 0 ? absint( $now ) : time();
		$cutoff = gmdate( 'Y-m-d H:i:s', $now - self::GRACE_SECONDS );
		$out    = array();
		$by_cid = array();
		foreach ( (array) $rows as $r ) {
			if ( is_array( $r ) && absint( $r['id'] ?? 0 ) > 0 ) {
				$by_cid[ absint( $r['cid'] ?? 0 ) ][] = absint( $r['id'] );
			}
		}
		if ( empty( $by_cid ) || ! isset( $wpdb ) ) {
			return $out;
		}
		$requests = class_exists( 'Mobo_Core_Revision_Recovery' ) && method_exists( 'Mobo_Core_Revision_Recovery', 'requests' ) ? (array) Mobo_Core_Revision_Recovery::requests() : array();
		foreach ( $by_cid as $cid => $ids ) {
			$queue = self::queue_state( $cid, $now );
			$ph    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$map   = $wpdb->get_results( $wpdb->prepare( "SELECT wp_post_id, remote_guid FROM {$wpdb->prefix}mobo_product_map WHERE connection_id = %d AND object_type = 'product' AND wp_post_id IN ({$ph})", array_merge( array( $cid ), $ids ) ), ARRAY_A );
			$guid_of = array();
			foreach ( is_array( $map ) ? $map : array() as $m ) {
				if ( '' !== (string) ( $m['remote_guid'] ?? '' ) ) {
					$guid_of[ absint( $m['wp_post_id'] ) ] = (string) $m['remote_guid'];
				}
			}
			foreach ( $ids as $id ) {
				$out[ $id ] = array(
					'cid'                => $cid,
					'guid'               => $guid_of[ $id ] ?? '',
					'pendingEvents'      => false,
					'queuedEvents'       => false,
					'revisionBehind'     => false,
					'applied'            => -1,
					'queueDraining'      => false,
					'connectionDisabled' => $queue['disabled'],
					'snapshotRequested'  => false,
				);
			}
			$guids = array_values( array_unique( array_values( $guid_of ) ) );
			if ( empty( $guids ) ) {
				continue;
			}
			$gph     = implode( ',', array_fill( 0, count( $guids ), '%s' ) );
			$pending = array();
			$queued  = array();
			$oldest  = array();
			$passed  = array();
			if ( class_exists( 'Mobo_Core_Sync_Event_Store' ) ) {
				$t = Mobo_Core_Sync_Event_Store::table_name();
				/* Index event_entity_id (connection_id, event_type, entity_guid). */
				$found = $wpdb->get_results( $wpdb->prepare( "SELECT entity_guid, MAX(updated_at >= %s) AS fresh, MIN(CASE WHEN ( last_error IS NULL OR last_error = '' ) AND ( progress_json IS NULL OR INSTR(progress_json, '\"waitingForProduct\":true') = 0 ) AND event_type = 'ProductUpdated' THEN id END) AS oldest_pu, MIN(CASE WHEN ( last_error IS NULL OR last_error = '' ) AND ( progress_json IS NULL OR INSTR(progress_json, '\"waitingForProduct\":true') = 0 ) AND event_type <> 'ProductUpdated' THEN id END) AS oldest_other FROM {$t} WHERE connection_id = %d AND event_type IN ('ProductUpdated','UpdateVariant') AND entity_guid IN ({$gph}) AND status IN ('pending','processing') GROUP BY entity_guid", array_merge( array( $cutoff, $cid ), $guids ) ), ARRAY_A );
				foreach ( is_array( $found ) ? $found : array() as $e ) {
					$g = (string) ( $e['entity_guid'] ?? '' );
					if ( ! empty( $e['fresh'] ) ) {
						$pending[ $g ] = true;
					}
					$opu = absint( $e['oldest_pu'] ?? 0 );
					$oot = absint( $e['oldest_other'] ?? 0 );
					if ( $opu > 0 || $oot > 0 ) {
						$queued[ $g ] = true;
						$oldest[ $g ] = true;
						/* Passed only by a newer processed row of the same claim class. */
						$passed[ $g ] = ( $opu > 0 && $queue['doneMaxPu'] > $opu ) || ( $oot > 0 && $queue['doneMaxOther'] > $oot );
					}
				}
			}
			$behind  = array();
			$applied = array();
			foreach ( array( 'Mobo_Core_Product_State_Repository', 'Mobo_Core_Variant_State_Repository' ) as $repo ) {
				if ( ! class_exists( $repo ) ) {
					continue;
				}
				$t = call_user_func( array( $repo, 'table_name' ) );
				$wpdb->last_error = '';
				/* Index product_guid (connection_id, product_guid). */
				$found = $wpdb->get_results( $wpdb->prepare( "SELECT product_guid, SUM(applied_revision) AS applied, MAX(desired_revision > applied_revision AND sync_status <> 'failed' AND updated_at >= %s) AS behind FROM {$t} WHERE connection_id = %d AND product_guid IN ({$gph}) GROUP BY product_guid", array_merge( array( $cutoff, $cid ), $guids ) ), ARRAY_A );
				if ( '' === (string) $wpdb->last_error && is_array( $found ) ) {
					foreach ( $found as $s ) {
						$g = (string) ( $s['product_guid'] ?? '' );
						$applied[ $g ] = ( $applied[ $g ] ?? 0 ) + absint( $s['applied'] ?? 0 );
						if ( ! empty( $s['behind'] ) ) {
							$behind[ $g ] = true;
						}
					}
				}
			}
			foreach ( $guid_of as $id => $g ) {
				$out[ $id ]['pendingEvents']     = isset( $pending[ $g ] );
				$out[ $id ]['queuedEvents']      = isset( $queued[ $g ] );
				$out[ $id ]['queueDraining']     = isset( $oldest[ $g ] ) && $queue['draining'] && empty( $passed[ $g ] );
				$out[ $id ]['revisionBehind']    = isset( $behind[ $g ] );
				$out[ $id ]['applied']           = isset( $applied[ $g ] ) ? $applied[ $g ] : -1;
				$out[ $id ]['snapshotRequested'] = isset( $requests[ $g ] );
			}
		}
		return $out;
	}

	/**
	 * Pure: the rotating classification window (CLASSIFY_WINDOW candidates after
	 * the cursor, wrapping), so candidates beyond it are classified in the next
	 * refreshes instead of being counted blindly.
	 *
	 * @param int[] $ids    Sorted candidate ids.
	 * @param int   $cursor Last id classified by the previous refresh.
	 * @param int   $size   Window size.
	 * @return int[]
	 */
	public static function window( $ids, $cursor, $size = self::CLASSIFY_WINDOW ) {
		$ids = array_values( array_map( 'absint', (array) $ids ) );
		if ( count( $ids ) <= $size ) {
			return $ids;
		}
		$after  = array_values( array_filter( $ids, static function ( $id ) use ( $cursor ) { return $id > absint( $cursor ); } ) );
		$before = array_values( array_filter( $ids, static function ( $id ) use ( $cursor ) { return $id <= absint( $cursor ); } ) );
		return array_slice( array_merge( $after, $before ), 0, $size );
	}

	/**
	 * Classify candidates and advance their clocks.
	 * Full mode (refresh): the clock map is pruned to the current candidates,
	 * an outage shift moves every clock, the rotating window advances.
	 * Partial mode (review 3, a caller classifying a subset such as the one-time
	 * auto re-queue): clocks of other candidates are kept (merged, not trimmed)
	 * and the cursor is not touched.
	 *
	 * @param array    $rows         Candidates {id, cid}.
	 * @param int|null $now          Unix time.
	 * @param int      $outage_shift Seconds every clock is shifted (full mode).
	 * @param bool     $partial      Partial mode.
	 * @return array{classes:array<int,string>,cids:array<int,int>}
	 */
	public static function classify_rows( $rows, $now = null, $outage_shift = 0, $partial = false ) {
		$now  = null === $now ? time() : absint( $now );
		$rows = array_values( array_filter( (array) $rows, 'is_array' ) );
		$cids = array();
		foreach ( $rows as $r ) {
			$cids[ absint( $r['id'] ) ] = absint( $r['cid'] ?? 0 );
		}
		$stored = get_option( self::FIRST_SEEN_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$seen   = array();
		$shift  = $partial ? 0 : absint( $outage_shift );
		foreach ( $stored as $key => $value ) {
			$e = self::clock_entry( $value, $now );
			if ( $shift > 0 ) {
				$e['f'] = min( $now, $e['f'] + $shift );
				$e['t'] = min( $now, max( $e['f'], $e['t'] + $shift ) );
			}
			$seen[ (string) $key ] = $e;
		}
		$next = array();
		foreach ( $seen as $key => $e ) {
			/* Partial mode keeps every clock; full mode prunes only clocks of
			 * products the pre-selection examined (review 5: rotating cursor). */
			$parts = explode( ':', (string) $key );
			if ( $partial || ( 2 === count( $parts ) && ! self::was_scanned( absint( $parts[0] ), absint( $parts[1] ) ) ) ) {
				$next[ $key ] = $e;
			}
		}
		foreach ( $cids as $id => $cid ) {
			$key          = $cid . ':' . $id;
			$next[ $key ] = isset( $seen[ $key ] ) ? $seen[ $key ] : array( 'f' => $now, 't' => $now, 'r' => -1, 'q' => 0 );
		}
		$ids = array_keys( $cids );
		sort( $ids );
		if ( $partial ) {
			$window = array_slice( $ids, 0, self::CLASSIFY_WINDOW );
		} else {
			$window = self::window( $ids, absint( get_option( self::CURSOR_OPTION, 0 ) ) );
			update_option( self::CURSOR_OPTION, count( $ids ) > self::CLASSIFY_WINDOW && ! empty( $window ) ? end( $window ) : 0, false );
		}
		$in_window = array_flip( $window );
		$signals   = self::signals_for( array_map( static function ( $id ) use ( $cids ) { return array( 'id' => $id, 'cid' => $cids[ $id ] ); }, $window ), $now );
		$classes   = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $in_window[ $id ] ) ) {
				$classes[ $id ] = self::CLASS_UNKNOWN; /* its clock ticks when it is classified */
				continue;
			}
			$key  = $cids[ $id ] . ':' . $id;
			$s    = isset( $signals[ $id ] ) ? $signals[ $id ] : array();
			$mark = (int) ( $s['applied'] ?? -1 );
			$s['progressed'] = $mark >= 0 && $next[ $key ]['r'] >= 0 && $mark > $next[ $key ]['r'];
			$s['queuePausedSeconds'] = $next[ $key ]['q'] ?? 0;
			$next[ $key ]    = self::advance_clock( $next[ $key ], $now, self::pause_kind( $s ) );
			$s['queuePausedSeconds'] = $next[ $key ]['q'];
			if ( $mark >= 0 ) {
				$next[ $key ]['r'] = $mark;
			}
			$s['firstSeen'] = $next[ $key ]['f'];
			$classes[ $id ] = self::classify( $s, $now );
		}
		if ( $next !== $stored ) {
			update_option( self::FIRST_SEEN_OPTION, $next, false );
		}
		return array( 'classes' => $classes, 'cids' => $cids );
	}

	/**
	 * Back-compat: classify ids (owner Connections are looked up).
	 *
	 * @param int[] $found Candidate ids.
	 * @return array<int,string>
	 */
	public static function classify_found( $found ) {
		$found = array_flip( array_map( 'absint', (array) $found ) );
		$rows  = array_values( array_filter( self::find_rows( 1000 ), static function ( $r ) use ( $found ) { return isset( $found[ $r['id'] ] ); } ) );
		$res   = self::classify_rows( $rows, null, 0, true ); /* a subset: merge */
		return $res['classes'];
	}

	/**
	 * Refresh the detector. Review 2: the slot is claimed BEFORE running (a killed
	 * request does not repeat it next tick) and the duration is recorded (a
	 * provisional slow value first, so a killed run backs off too).
	 *
	 * @return array{count:int,ids:int[],inFlight:int,unknown:int,outageShift:int}
	 */
	public static function refresh() {
		$now = time();
		update_option( self::REFRESH_OPTION, $now, false );
		$previous = (float) get_option( self::DURATION_OPTION, 0 );
		update_option( self::DURATION_OPTION, max( $previous, self::SLOW_REFRESH_SECONDS + 1 ), false );
		$t0      = microtime( true );
		/* Review 3: an outage (cron down, sync paused) does not age candidates.
		 * Review 4: measured from the runner's heartbeat gaps, not this refresh's. */
		$shift   = self::take_outage( $now );
		$rows    = self::find_rows( 1000 );
		$res     = self::classify_rows( $rows, $now, $shift );
		$classes = $res['classes'];
		$stuck   = array_keys( array_filter( $classes, static function ( $c ) { return self::CLASS_STUCK === $c; } ) );
		$unknown = count( array_filter( $classes, static function ( $c ) { return self::CLASS_UNKNOWN === $c; } ) );
		$value   = array( 'count' => count( $stuck ), 'ids' => array_slice( $stuck, 0, 10 ), 'inFlight' => count( $classes ) - count( $stuck ) - $unknown, 'unknown' => $unknown, 'outageShift' => $shift );
		set_transient( self::COUNT_TRANSIENT, $value, HOUR_IN_SECONDS );
		self::report( array_keys( $classes ), $classes, $res['cids'] );
		update_option( self::DURATION_OPTION, round( microtime( true ) - $t0, 3 ), false );
		return $value;
	}

	/** Pure: refresh interval after a refresh that took $seconds. @return int */
	public static function refresh_interval_for( $seconds ) {
		return (float) $seconds > self::SLOW_REFRESH_SECONDS ? self::SLOW_REFRESH_INTERVAL : self::REFRESH_INTERVAL;
	}

	/**
	 * Review 3: overdue = never refreshed, or more than 2x the interval ago (the
	 * runner then refreshes BEFORE the queue rounds, so a backlog that uses the
	 * whole slice cannot starve the detector).
	 *
	 * @param int|null $now Unix time.
	 * @return bool
	 */
	public static function is_overdue( $now = null ) {
		$now  = null === $now ? time() : absint( $now );
		$last = absint( get_option( self::REFRESH_OPTION, 0 ) );
		return $last <= 0 || $last > $now || $now - $last > 2 * self::refresh_interval_for( (float) get_option( self::DURATION_OPTION, 0 ) );
	}

	/**
	 * Review 4: the runner refreshes BEFORE the queue rounds only when overdue AND
	 * the last refresh was fast (a slow or killed one runs after the rounds,
	 * from leftover budget, so a host kill at 30 s cannot cost the whole slice).
	 * Review 5: also when the last refresh is older than FORCE_BEFORE_AGE and at
	 * least FORCE_BUDGET_SECONDS of the slice remain.
	 *
	 * @param int|null   $now               Unix time.
	 * @param float|null $remaining_seconds Seconds left in the runner slice.
	 * @return bool
	 */
	public static function run_before_rounds( $now = null, $remaining_seconds = null ) {
		$now = null === $now ? time() : absint( $now );
		if ( ! self::is_overdue( $now ) ) {
			return false;
		}
		if ( (float) get_option( self::DURATION_OPTION, 0 ) <= self::SLOW_REFRESH_SECONDS ) {
			return true;
		}
		/* Review 5: a slow store (or a killed refresh, provisional duration)
		 * must not starve under backlog: refresh before the rounds anyway once
		 * the last refresh is older than FORCE_BEFORE_AGE, with enough budget. */
		$last = absint( get_option( self::REFRESH_OPTION, 0 ) );
		return ( $last <= 0 || $last > $now || $now - $last > self::FORCE_BEFORE_AGE )
			&& null !== $remaining_seconds && (float) $remaining_seconds >= self::FORCE_BUDGET_SECONDS;
	}

	/**
	 * Cron path: refresh when due (5 min, or 30 min after a slow/killed refresh).
	 *
	 * @param int|null $now Unix time.
	 * @return bool Whether it refreshed.
	 */
	public static function maybe_refresh_from_runner( $now = null ) {
		$now      = null === $now ? time() : absint( $now );
		$last     = absint( get_option( self::REFRESH_OPTION, 0 ) );
		$interval = self::refresh_interval_for( (float) get_option( self::DURATION_OPTION, 0 ) );
		if ( $last > 0 && $last <= $now && $now - $last < $interval ) {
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
	 * cleared since the last refresh). Unknown (not yet classified) candidates
	 * keep their current state.
	 *
	 * @param int[]      $found   Candidate ids.
	 * @param array|null $classes id => class (null = classify now).
	 * @param array      $cids    id => owning Connection.
	 * @return void
	 */
	public static function report( $found, $classes = null, $cids = array() ) {
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		$found = array_values( array_map( 'absint', (array) $found ) );
		if ( ! is_array( $classes ) ) {
			$wanted = array_flip( $found );
			$rows   = array_values( array_filter( self::find_rows( 1000 ), static function ( $r ) use ( $wanted ) { return isset( $wanted[ $r['id'] ] ); } ) );
			$res    = self::classify_rows( $rows, null, 0, true ); /* review 3: merge, keep the cursor */
			$classes = $res['classes'];
			$cids    = $res['cids'];
			$found   = array_keys( $classes );
		}
		$reported = array();
		$keep     = array();
		foreach ( $found as $id ) {
			$class = $classes[ $id ] ?? self::CLASS_UNKNOWN;
			if ( self::CLASS_UNKNOWN === $class ) {
				$keep[ $id ] = true;
			} elseif ( '' !== self::severity_for( $class ) ) {
				$reported[] = $id;
			}
		}
		foreach ( Mobo_Core_Problem_Report::open_items( 500 ) as $item ) {
			$oid = absint( $item['objectId'] );
			if ( 'product_variable_stuck_simple' === $item['code'] && ! isset( $keep[ $oid ] ) && ! in_array( $oid, $reported, true ) ) {
				Mobo_Core_Problem_Report::resolve( 'product_variable_stuck_simple', $item['objectId'], absint( $item['connectionId'] ) );
			}
		}
		$markers = self::marker_times( $reported );
		foreach ( $reported as $id ) {
			$class = $classes[ $id ];
			Mobo_Core_Problem_Report::record(
				'product_variable_stuck_simple',
				array(
					'origin'        => method_exists( 'Mobo_Core_Problem_Report', 'marker_origin' ) ? Mobo_Core_Problem_Report::marker_origin( (string) ( $markers[ absint( $id ) ] ?? '' ) ) : '',
					/* warn while within the grace or while a full snapshot is on its
					 * way; error when stuck past the grace (or the in-flight cap). */
					'severity'      => self::severity_for( $class ),
					'scope'         => 'product',
					'object_type'   => 'product',
					'object_id'     => absint( $id ),
					'connection_id' => absint( $cids[ $id ] ?? 0 ), /* review 2: the owning Connection */
					'title'         => 'محصول متغیر موبو هنوز «ساده» و ناقص است (تنوع‌ها ساخته نشده‌اند)',
					'detail'        => 'Mobo product with variant evidence is still WooCommerce Simple, incomplete and without variations.',
					'data'          => array( 'productType' => 'simple', 'variations' => 0, 'syncIncomplete' => true, 'state' => $class, 'graceSeconds' => self::GRACE_SECONDS, 'inFlightCapSeconds' => self::IN_FLIGHT_CAP ),
				)
			);
		}
	}

	/** @return array<int,string> Custom-row update time (GMT) per product id (marker age for the origin). */
	private static function marker_times( $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
		if ( empty( $ids ) || ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready() ) {
			return array();
		}
		$table = Mobo_Core_Storage_Schema::table_name( 'products' );
		$prev  = $wpdb->suppress_errors( true );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT woo_product_id id, updated_at u FROM {$table} WHERE woo_product_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ), ARRAY_A );
		$wpdb->suppress_errors( $prev );
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ absint( $row['id'] ) ] = (string) $row['u'];
		}
		return $out;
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
	const AUTO_REQUEUE_MAX    = 200;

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
		/* Review 5 (ghaborg on 520870b: 197 convergence targets from 200 false
		 * candidates): each request marks Sync Health behind, which makes the
		 * product a post-upgrade convergence target and a Source snapshot fetch.
		 * Only candidates with positive evidence (find_rows) that are not already
		 * in flight are requested, at most AUTO_REQUEUE_MAX, once per build. */
		$rows = self::find_rows( self::AUTO_REQUEUE_MAX );
		$pre  = self::classify_rows( $rows, null, 0, true );
		$ids  = array();
		$cid_of = array();
		foreach ( $rows as $r ) {
			if ( self::CLASS_IN_FLIGHT !== ( $pre['classes'][ $r['id'] ] ?? self::CLASS_UNKNOWN ) ) {
				$ids[]              = $r['id'];
				$cid_of[ $r['id'] ] = $r['cid'];
			}
		}
		$done = 0;
		foreach ( $ids as $id ) {
			$guid = (string) $wpdb->get_var( $wpdb->prepare( "SELECT remote_guid FROM {$wpdb->prefix}mobo_product_map WHERE connection_id = %d AND wp_post_id = %d AND object_type = 'product' LIMIT 1", $cid_of[ $id ], $id ) );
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
