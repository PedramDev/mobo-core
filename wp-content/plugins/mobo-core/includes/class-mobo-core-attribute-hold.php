<?php
/**
 * Attribute hold (redesign, 2026-11-23).
 *
 * A product whose Source attributes cannot be represented in WooCommerce
 * (colliding names/values, the "|" delimiter, unbuildable values, duplicate
 * selections) is held: not sold, reported, nothing merged. This class owns the
 * whole release side as one small state machine:
 *
 *   CLEAN ──problem──▶ HELD ──clean complete generation──▶ RELEASE_PENDING ──marker clear──▶ CLEAN
 *                       ▲  │                                   │
 *                       │  └──recheck (cron, backoff)──┐        │ new variants problem
 *                       └──────────────────────────────┴────────┘
 *
 * - Hold record (post meta META, JSON): {origins: {product|variants: {reasons, at}},
 *   guid, reasons, heldAt, at, lastProblemSyncId, lastProblemRevision, lastProblemAt,
 *   recheckDueAt, backoffStep, lastRequestAt, requests[], releasePending,
 *   releasePendingSyncId, releasePendingRevision}. DUE_META mirrors recheckDueAt so
 *   the cron sweep can find due products with one indexed query.
 * - A problem on an authoritative page TAINTS its generation (syncId) in a small
 *   bounded list (TAINT_META) that a release never wipes and that never expires: a
 *   tainted generation is never finalized (no retirement on partial data). The
 *   fallback syncId ("no-sync-id-<guid>") is shared by every syncId-less snapshot,
 *   so its taint is lifted only when all its pages 1..last were seen clean since.
 * - While a product is held (or a generation is tainted) the page numbers of each
 *   generation are recorded (LEDGER_META). Release needs a complete authoritative
 *   generation (all page numbers, or a single page), no taint, retirement not held,
 *   a revision not older than the held event, and the stale/ordering checks passed.
 *   It is recorded durably (releasePending) at finalize; the actual release runs on
 *   the next delivery or cron tick once the product's completion marker is clear.
 * - Recheck: the cron sweep asks for a full snapshot (renewed `at`, minimum revision
 *   = the held event's revision) when recheckDueAt is due, with exponential backoff
 *   30 min → 1 h → … → 24 h and at most DAILY_CAP requests per product per day. Any
 *   clean event resets the backoff and makes the next recheck due within minutes;
 *   held events never ask, they only push the next recheck out.
 *
 * Pure helpers are public static and unit tested without WordPress.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Attribute_Hold {

	const META        = '_mbcore_attribute_hold';
	const DUE_META    = '_mbcore_attr_recheck_due';
	const TAINT_META  = '_mbcore_attr_tainted_gens';
	const LEDGER_META = '_mbcore_attr_gen_pages';
	const REPORT_CODE = 'product_attribute_hold';

	/** First recheck after a new hold; doubled after every request. */
	const RECHECK_BASE = 1800;
	/** Longest recheck interval. */
	const RECHECK_CAP = 86400;
	/** A clean event makes the next recheck due this soon ... */
	const CLEAN_DELAY = 120;
	/** ... but never sooner than this after the previous request. */
	const MIN_GAP = 600;
	/** At most this many recheck requests per product per rolling day. */
	const DAILY_CAP = 24;
	/** Highest backoff step (RECHECK_BASE << 6 > RECHECK_CAP). */
	const MAX_STEP = 6;
	/** Tainted generations kept per product (oldest evicted first). */
	const TAINT_MAX = 32;
	/** Page ledgers kept per product. */
	const LEDGER_MAX = 8;
	/** Products handled per cron sweep. */
	const SWEEP_LIMIT = 20;
	/** Due time of a trashed held product's parked recheck (2100-01-01: never due; restore reschedules). */
	const PARKED_DUE = 4102444800;
	/** Prefix of the syncId used when a snapshot carries none. */
	const FALLBACK_PREFIX = 'no-sync-id-';
	/** Owning Connection of a held product (the sweep handles only its context's products). */
	const CONN_META = '_mbcore_attr_hold_conn';
	/** At most this many rechecks per product per day may be brought forward by clean events. */
	const CLEAN_DAILY_CAP = 4;
	/** Holds from older builds are first rechecked within CLEAN_DELAY + 0..JITTER seconds. */
	const LEGACY_JITTER = 1800;
	/** CAS attempts of one hold write. */
	const CAS_ATTEMPTS = 5;

	/* ================================================================ pure */

	/** @return array A fresh hold record. */
	public static function empty_hold( $now ) {
		return array(
			'origins'                => array(),
			'guid'                   => '',
			'reasons'                => array(),
			'heldAt'                 => absint( $now ),
			'at'                     => absint( $now ),
			'lastProblemSyncId'      => '',
			'lastProblemRevision'    => 0,
			'lastProblemAt'          => 0,
			'recheckDueAt'           => 0,
			'backoffStep'            => 0,
			'lastRequestAt'          => 0,
			'requests'               => array(),
			'releasePending'         => 0,
			'releasePendingSyncId'   => '',
			'releasePendingRevision' => 0,
			/* The last recheck answer since the previous backoff reset came back held. */
			'answerHeld'             => 0,
			/* The current recheckDueAt was brought forward by a clean event. */
			'dueByClean'             => 0,
			/* Rechecks brought forward by clean events (rolling day, CLEAN_DAILY_CAP). */
			'cleanRequests'          => array(),
			'connectionId'           => 0,
		);
	}

	/**
	 * Pure: canonical hold record from any stored format (null = no hold).
	 *
	 * Older formats: {reasons, at, origin?} (no origins) and the intermediate builds'
	 * {origins (incl. "legacy"), heldPages, heldPagesAt, heldSyncIds, snapshotRequestedAt}.
	 * Every one of them is read as (at least) a variants origin that needs a clean
	 * complete generation; the old per-page marks are returned in '_taints' so the
	 * caller turns them into generation taints (never dropped silently).
	 *
	 * @param mixed $raw Decoded meta (array), or a non-array for an unreadable value.
	 * @param int   $now Unix time.
	 * @return array|null
	 */
	public static function normalize( $raw, $now ) {
		if ( null === $raw ) {
			return null;
		}
		$raw  = is_array( $raw ) ? $raw : array();
		$hold = self::empty_hold( $now );
		foreach ( array_keys( $hold ) as $key ) {
			if ( array_key_exists( $key, $raw ) && 'origins' !== $key ) {
				$hold[ $key ] = $raw[ $key ];
			}
		}
		$origins = array();
		if ( isset( $raw['origins'] ) && is_array( $raw['origins'] ) ) {
			foreach ( $raw['origins'] as $key => $row ) {
				$key = 'product' === (string) $key ? 'product' : 'variants';
				$row = is_array( $row ) ? $row : array();
				$origins[ $key ] = self::merge_origin( isset( $origins[ $key ] ) ? $origins[ $key ] : null, $row, $now );
			}
		}
		if ( empty( $origins ) ) {
			$origins['variants'] = self::merge_origin( null, array( 'reasons' => isset( $raw['reasons'] ) ? $raw['reasons'] : array(), 'at' => isset( $raw['at'] ) ? $raw['at'] : $now ), $now );
		}
		$hold['origins']                = $origins;
		$hold['guid']                   = sanitize_text_field( (string) $hold['guid'] );
		$hold['heldAt']                 = absint( isset( $raw['heldAt'] ) ? $raw['heldAt'] : ( isset( $raw['at'] ) ? $raw['at'] : $now ) );
		$hold['at']                     = absint( $hold['at'] );
		$hold['lastProblemSyncId']      = sanitize_text_field( (string) $hold['lastProblemSyncId'] );
		$hold['lastProblemRevision']    = absint( $hold['lastProblemRevision'] );
		$hold['lastProblemAt']          = absint( $hold['lastProblemAt'] );
		$hold['backoffStep']            = min( self::MAX_STEP, absint( $hold['backoffStep'] ) );
		$hold['lastRequestAt']          = absint( isset( $raw['lastRequestAt'] ) ? $raw['lastRequestAt'] : ( isset( $raw['snapshotRequestedAt'] ) ? $raw['snapshotRequestedAt'] : 0 ) );
		$hold['requests']               = self::recent_requests( $hold['requests'], $now );
		$hold['releasePending']         = absint( $hold['releasePending'] );
		$hold['releasePendingSyncId']   = sanitize_text_field( (string) $hold['releasePendingSyncId'] );
		$hold['releasePendingRevision'] = absint( $hold['releasePendingRevision'] );
		$hold['recheckDueAt']           = absint( $hold['recheckDueAt'] );
		$hold['answerHeld']             = absint( $hold['answerHeld'] ) > 0 ? 1 : 0;
		$hold['dueByClean']             = absint( $hold['dueByClean'] ) > 0 ? 1 : 0;
		$hold['cleanRequests']          = self::recent_requests( $hold['cleanRequests'], $now );
		$hold['connectionId']           = absint( $hold['connectionId'] );
		if ( 0 === $hold['lastProblemAt'] ) {
			foreach ( $origins as $origin ) {
				$hold['lastProblemAt'] = max( $hold['lastProblemAt'], absint( $origin['at'] ) );
			}
		}
		if ( 0 === $hold['recheckDueAt'] ) {
			/* A hold from an older build was never scheduled: recheck soon, spread over
			 * LEGACY_JITTER (deterministic per record) so an upgrade causes no burst. */
			$hold['recheckDueAt'] = absint( $now ) + self::CLEAN_DELAY + self::jitter( $raw );
		}
		$hold['reasons'] = self::union_reasons( $origins );
		$taints          = array();
		foreach ( array( 'heldPages', 'heldPagesAt' ) as $key ) {
			if ( isset( $raw[ $key ] ) && is_array( $raw[ $key ] ) ) {
				foreach ( array_keys( $raw[ $key ] ) as $sync ) {
					$taints[] = (string) $sync;
				}
			}
		}
		foreach ( (array) ( isset( $raw['heldSyncIds'] ) ? $raw['heldSyncIds'] : array() ) as $sync ) {
			$taints[] = (string) $sync;
		}
		$taints = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $taints ) ) ) );
		if ( ! empty( $taints ) ) {
			$hold['_taints'] = $taints;
		}
		return $hold;
	}

	/** Pure: 0..LEGACY_JITTER seconds, stable for one stored record. @return int */
	public static function jitter( $raw ) {
		return absint( crc32( (string) wp_json_encode( $raw ) ) ) % ( self::LEGACY_JITTER + 1 );
	}

	/** @return array */
	private static function merge_origin( $prev, $row, $now ) {
		$reasons = array_map( 'strval', (array) ( isset( $row['reasons'] ) ? $row['reasons'] : array() ) );
		$at      = absint( isset( $row['at'] ) ? $row['at'] : $now );
		if ( is_array( $prev ) ) {
			$reasons = array_merge( (array) $prev['reasons'], $reasons );
			$at      = max( absint( $prev['at'] ), $at );
		}
		return array( 'reasons' => array_values( array_unique( $reasons ) ), 'at' => $at );
	}

	/** @return array */
	private static function union_reasons( $origins ) {
		$reasons = array();
		foreach ( (array) $origins as $origin ) {
			$reasons = array_merge( $reasons, (array) ( isset( $origin['reasons'] ) ? $origin['reasons'] : array() ) );
		}
		return array_values( array_unique( array_map( 'strval', $reasons ) ) );
	}

	/** @return int[] Request times within the last day. */
	public static function recent_requests( $requests, $now ) {
		$out = array();
		foreach ( (array) $requests as $at ) {
			$at = absint( $at );
			if ( $at > 0 && $at > absint( $now ) - DAY_IN_SECONDS ) {
				$out[] = $at;
			}
		}
		sort( $out );
		return array_slice( $out, -self::DAILY_CAP );
	}

	/** Pure: recheck interval of a backoff step. @return int */
	public static function interval( $step ) {
		$step = min( self::MAX_STEP, absint( $step ) );
		return min( self::RECHECK_CAP, self::RECHECK_BASE * ( 1 << $step ) );
	}

	/** Pure: a due time respecting the daily request cap. @return int */
	public static function cap_due( $hold, $due, $now ) {
		$requests = self::recent_requests( isset( $hold['requests'] ) ? $hold['requests'] : array(), $now );
		if ( count( $requests ) >= self::DAILY_CAP ) {
			$due = max( $due, $requests[0] + DAY_IN_SECONDS );
		}
		return absint( $due );
	}

	/**
	 * Pure: a problem was found (held event). Sets/merges the origin, remembers the
	 * held event's generation and revision, cancels a pending release (variants) and
	 * schedules the recheck: a new hold in RECHECK_BASE; an existing one only has its
	 * next recheck pushed out (held events never ask themselves).
	 *
	 * @return array
	 */
	public static function on_problem( $hold, $origin, $reasons, $sync_id, $revision, $guid, $now ) {
		$origin = 'product' === $origin ? 'product' : 'variants';
		$new    = ! is_array( $hold );
		$hold   = $new ? self::empty_hold( $now ) : $hold;
		$hold['origins'][ $origin ] = array( 'reasons' => array_values( array_unique( array_map( 'strval', (array) $reasons ) ) ), 'at' => absint( $now ) );
		$hold['reasons'] = self::union_reasons( $hold['origins'] );
		$hold['at']      = absint( $now );
		if ( '' !== (string) $guid ) {
			$hold['guid'] = sanitize_text_field( (string) $guid );
		}
		if ( 'variants' === $origin ) {
			if ( '' !== (string) $sync_id ) {
				$hold['lastProblemSyncId'] = sanitize_text_field( (string) $sync_id );
			}
			$hold['releasePending']         = 0;
			$hold['releasePendingSyncId']   = '';
			$hold['releasePendingRevision'] = 0;
		}
		$hold['lastProblemRevision'] = max( absint( $hold['lastProblemRevision'] ), absint( $revision ) );
		$hold['lastProblemAt']       = absint( $now );
		if ( absint( $hold['lastRequestAt'] ) > 0 ) {
			/* A problem after a recheck request: the answer (or what came since) is still
			 * held. Clean events no longer reset the backoff until a clean answer arrives. */
			$hold['answerHeld'] = 1;
		}
		if ( $new || 0 === absint( $hold['recheckDueAt'] ) ) {
			$hold['backoffStep']  = 0;
			$hold['recheckDueAt'] = absint( $now ) + self::interval( 0 );
		} else {
			$hold['recheckDueAt'] = max( absint( $hold['recheckDueAt'] ), absint( $now ) + self::interval( $hold['backoffStep'] ) );
		}
		$hold['recheckDueAt'] = self::cap_due( $hold, $hold['recheckDueAt'], $now );
		return $hold;
	}

	/**
	 * Pure: a clean event (delta, ProductUpdated, Manual Sync/Repair) while held. The
	 * merchant may have fixed the Source: reset the backoff, recheck within minutes.
	 *
	 * @return array
	 */
	public static function on_clean_event( $hold, $now ) {
		if ( ! is_array( $hold ) ) {
			return $hold;
		}
		/* An unrelated clean event (price/stock delta, ProductUpdated) must not defeat
		 * the backoff of a persistent problem: once a recheck answer came back held,
		 * only a clean answer re-enables the reset; and at most CLEAN_DAILY_CAP rechecks
		 * a day are brought forward by clean events. */
		if ( ! empty( $hold['answerHeld'] ) ) {
			return $hold;
		}
		if ( count( self::recent_requests( isset( $hold['cleanRequests'] ) ? $hold['cleanRequests'] : array(), $now ) ) >= self::CLEAN_DAILY_CAP ) {
			return $hold;
		}
		/* Only ever brings the recheck EARLIER (a stream of clean events must not keep
		 * pushing it out), never sooner than MIN_GAP after the previous request. */
		$current = absint( $hold['recheckDueAt'] );
		$soon    = absint( $now ) + self::CLEAN_DELAY;
		$due     = $current > 0 ? min( $current, $soon ) : $soon;
		$due     = self::cap_due( $hold, max( $due, absint( $hold['lastRequestAt'] ) + self::MIN_GAP ), $now );
		if ( $current <= 0 || $due < $current ) {
			$hold['backoffStep']  = 0;
			$hold['recheckDueAt'] = $due;
			$hold['dueByClean']   = 1;
		}
		return $hold;
	}

	/** Pure: a clean authoritative page arrived (a clean answer): clean events may reset again. @return array */
	public static function on_clean_answer( $hold ) {
		if ( is_array( $hold ) ) {
			$hold['answerHeld'] = 0;
		}
		return $hold;
	}

	/** Pure: a recheck request was sent. @return array */
	public static function after_request( $hold, $now ) {
		$hold['lastRequestAt'] = absint( $now );
		$requests              = self::recent_requests( isset( $hold['requests'] ) ? $hold['requests'] : array(), $now );
		$requests[]            = absint( $now );
		$hold['requests']      = self::recent_requests( $requests, $now );
		if ( ! empty( $hold['dueByClean'] ) ) {
			$clean                 = self::recent_requests( isset( $hold['cleanRequests'] ) ? $hold['cleanRequests'] : array(), $now );
			$clean[]               = absint( $now );
			$hold['cleanRequests'] = self::recent_requests( $clean, $now );
		}
		$hold['dueByClean']    = 0;
		$hold['backoffStep']   = min( self::MAX_STEP, absint( $hold['backoffStep'] ) + 1 );
		$hold['recheckDueAt']  = self::cap_due( $hold, absint( $now ) + self::interval( $hold['backoffStep'] ), $now );
		return $hold;
	}

	/**
	 * Pure: page-ledger key of a generation. The shared fallback syncId (snapshots
	 * without one) is split per delivery by its revision, so pages of different
	 * snapshots never complete each other.
	 *
	 * @return string
	 */
	public static function ledger_key( $sync_id, $revision = 0 ) {
		$sync = (string) $sync_id;
		return self::is_fallback_sync( $sync ) ? $sync . '@' . absint( $revision ) : $sync;
	}

	/** Pure: is this the shared syncId of snapshots that carry none? @return bool */
	public static function is_fallback_sync( $sync_id ) {
		return 0 === strpos( (string) $sync_id, self::FALLBACK_PREFIX );
	}

	/**
	 * Pure: record one clean authoritative page in the page ledger of its generation.
	 *
	 * @param array  $ledger   syncId => {pages[], last, noNumber, at}.
	 * @param string $sync_id  Generation.
	 * @param int    $page     Page number (0 = the payload carried none).
	 * @param bool   $is_last  The page says it is the last one.
	 * @param bool   $single   The page is a whole snapshot by itself (last page, all variants).
	 * @param int    $now      Unix time.
	 * @return array
	 */
	public static function ledger_note( $ledger, $sync_id, $page, $is_last, $single, $now ) {
		$ledger = is_array( $ledger ) ? $ledger : array();
		$sync   = (string) $sync_id;
		if ( '' === $sync ) {
			return $ledger;
		}
		$entry = isset( $ledger[ $sync ] ) && is_array( $ledger[ $sync ] ) ? $ledger[ $sync ] : array( 'pages' => array(), 'last' => 0, 'noNumber' => false );
		$page  = absint( $page );
		if ( $page <= 0 ) {
			if ( $single ) {
				$entry['pages'][] = 1;
				$entry['last']    = 1;
			} else {
				$entry['noNumber'] = true;
			}
		} else {
			$entry['pages'][] = $page;
			if ( $is_last ) {
				$entry['last'] = $page;
			}
		}
		$entry['pages'] = array_values( array_unique( array_map( 'absint', $entry['pages'] ) ) );
		sort( $entry['pages'] );
		$entry['pages'] = array_slice( $entry['pages'], -500 );
		$entry['at']    = absint( $now );
		unset( $ledger[ $sync ] );
		$ledger[ $sync ] = $entry;
		return array_slice( $ledger, -self::LEDGER_MAX, null, true );
	}

	/**
	 * Pure: page evidence that a generation is complete.
	 *
	 * @return string ok | missing_page_number | incomplete
	 */
	public static function ledger_complete( $ledger, $sync_id ) {
		$entry = is_array( $ledger ) && isset( $ledger[ (string) $sync_id ] ) && is_array( $ledger[ (string) $sync_id ] ) ? $ledger[ (string) $sync_id ] : null;
		if ( null === $entry ) {
			return 'incomplete';
		}
		if ( ! empty( $entry['noNumber'] ) ) {
			return 'missing_page_number';
		}
		$last = absint( isset( $entry['last'] ) ? $entry['last'] : 0 );
		if ( $last <= 0 ) {
			return 'incomplete';
		}
		$pages = array_map( 'absint', (array) ( isset( $entry['pages'] ) ? $entry['pages'] : array() ) );
		for ( $i = 1; $i <= $last; $i++ ) {
			if ( ! in_array( $i, $pages, true ) ) {
				return 'incomplete';
			}
		}
		return 'ok';
	}

	/** Pure: add a taint (bounded, oldest evicted). @return array syncId => time */
	public static function taint_add( $taints, $sync_id, $now ) {
		$taints = is_array( $taints ) ? $taints : array();
		$sync   = (string) $sync_id;
		if ( '' === $sync ) {
			return $taints;
		}
		unset( $taints[ $sync ] );
		$taints[ $sync ] = absint( $now );
		return array_slice( $taints, -self::TAINT_MAX, null, true );
	}

	/**
	 * Pure: the release decision of a complete authoritative generation.
	 *
	 * @param array|null $hold Hold record.
	 * @param array      $g    {tainted, retirementHeld, evidence, revision}.
	 * @return string release | request_again | none
	 */
	public static function release_decision( $hold, $g ) {
		if ( ! is_array( $hold ) || ! isset( $hold['origins']['variants'] ) ) {
			return 'none';
		}
		if ( ! empty( $g['tainted'] ) || ! empty( $g['retirementHeld'] ) ) {
			return 'none';
		}
		$revision = absint( isset( $g['revision'] ) ? $g['revision'] : 0 );
		$held_rev = absint( $hold['lastProblemRevision'] );
		$reset    = class_exists( 'Mobo_Core_Revision_Recovery' ) && method_exists( 'Mobo_Core_Revision_Recovery', 'looks_like_backend_reset' ) && Mobo_Core_Revision_Recovery::looks_like_backend_reset( $revision, $held_rev );
		if ( $revision > 0 && $held_rev > $revision && empty( $g['adminScope'] ) && ! $reset ) {
			return 'request_again'; /* older than the held event: never releases it */
		}
		return 'ok' === ( isset( $g['evidence'] ) ? $g['evidence'] : '' ) ? 'release' : 'request_again';
	}

	/**
	 * Pure: may a pending release complete now?
	 *
	 * @return bool
	 */
	public static function release_ready( $hold, $completion_marker ) {
		return is_array( $hold )
			&& absint( $hold['releasePending'] ) > 0
			&& ! isset( $hold['origins']['product'] )
			&& '1' !== (string) $completion_marker;
	}

	/* ============================================================ storage */

	/** Fresh raw hold meta (the object cache is bypassed: CAS compares the DB value). @return string */
	private static function raw( $product_id ) {
		wp_cache_delete( absint( $product_id ), 'post_meta' );
		return (string) get_post_meta( absint( $product_id ), self::META, true );
	}

	/** @return bool $wpdb can run the raw compare-and-swap statements. */
	private static function cas_sql_available() {
		global $wpdb;
		return isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && ! empty( $wpdb->postmeta );
	}

	/**
	 * Compare-and-swap of one meta row: UPDATE ... WHERE post_id, meta_key AND BINARY
	 * meta_value = the value read (byte-exact: meta_value is utf8mb4_unicode_ci, where a plain
	 * "=" ignores case and trailing spaces). Lands only when that exact row still exists
	 * (0 rows = changed or deleted meanwhile: the caller re-reads). Unlike update_post_meta
	 * with a previous value, a row deleted meanwhile is never re-added from a stale copy.
	 *
	 * @return bool The row was swapped.
	 */
	private static function cas_update( $product_id, $key, $old, $new ) {
		global $wpdb;
		$product_id = absint( $product_id );
		if ( self::cas_sql_available() ) {
			$rows = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = %s",
					(string) $new,
					$product_id,
					(string) $key,
					(string) $old
				)
			);
			wp_cache_delete( $product_id, 'post_meta' );
			return is_int( $rows ) && $rows > 0;
		}
		/* update_post_meta() unslashes the value but matches the previous value raw (10.34.84). */
		return (bool) update_post_meta( $product_id, $key, wp_slash( (string) $new ), (string) $old );
	}

	/** Compare-and-delete of one meta row (same byte-exact WHERE as cas_update). @return bool */
	private static function cas_delete( $product_id, $key, $old ) {
		global $wpdb;
		$product_id = absint( $product_id );
		if ( self::cas_sql_available() ) {
			$rows = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = %s",
					$product_id,
					(string) $key,
					(string) $old
				)
			);
			wp_cache_delete( $product_id, 'post_meta' );
			return is_int( $rows ) && $rows > 0;
		}
		/* delete_post_meta() unslashes the value it matches (10.34.84). */
		return (bool) delete_post_meta( $product_id, $key, wp_slash( (string) $old ) );
	}

	/**
	 * Delete side metas of a hold (due / ledger / Connection) only while the product has NO
	 * hold, in one conditional statement: a hold written concurrently right after ours was
	 * deleted keeps its due time, ledger and Connection. (The aggregate derived table is
	 * always materialized, so MySQL accepts the self-reference of postmeta.)
	 *
	 * @param int      $product_id Product id.
	 * @param string[] $keys       Side meta keys.
	 * @return void
	 */
	private static function delete_side_metas_if_unheld( $product_id, $keys ) {
		global $wpdb;
		$product_id = absint( $product_id );
		$keys       = array_values( array_intersect( (array) $keys, array( self::DUE_META, self::LEDGER_META, self::CONN_META ) ) );
		if ( $product_id <= 0 || empty( $keys ) ) {
			return;
		}
		if ( self::cas_sql_available() ) {
			$in   = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
			$rows = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ( {$in} ) AND 0 = ( SELECT n FROM ( SELECT COUNT(*) AS n FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ) AS held )",
					array_merge( array( $product_id ), $keys, array( $product_id, self::META ) )
				)
			);
			wp_cache_delete( $product_id, 'post_meta' );
			if ( false !== $rows ) {
				return;
			}
			/* The statement failed (database refused it): re-check right before deleting. */
		}
		if ( '' === self::raw( $product_id ) ) {
			foreach ( $keys as $key ) {
				delete_post_meta( $product_id, $key );
			}
		}
	}

	/** Insert a meta row only when the key has none (add_post_meta unique; the value is slashed for it). @return bool */
	private static function cas_add( $product_id, $key, $value ) {
		$stored = add_post_meta( absint( $product_id ), $key, function_exists( 'wp_slash' ) ? wp_slash( (string) $value ) : (string) $value, true );
		wp_cache_delete( absint( $product_id ), 'post_meta' );
		return false !== $stored;
	}

	/** @return array|null */
	private static function decode( $raw, $now ) {
		if ( '' === (string) $raw ) {
			return null;
		}
		$decoded = json_decode( (string) $raw, true );
		return self::normalize( is_array( $decoded ) ? $decoded : false, $now );
	}

	/**
	 * Read-modify-write of the hold with compare-and-swap: the mutator always sees the
	 * value currently stored, and the write (UPDATE / DELETE WHERE meta_value = the value
	 * read, checked by rows affected; add_post_meta unique) only lands if nobody changed
	 * or removed it meanwhile; otherwise it is re-read and re-applied. No writer can
	 * overwrite a concurrent hold / origin / cancelled release with a stale copy, nor
	 * resurrect a hold released meanwhile.
	 *
	 * @param int      $product_id Product id.
	 * @param callable $mutator    function( array|null $hold ): array (write) | null (delete the hold) | false (no change).
	 * @return array {ok: bool, changed: bool, hold: array|null (the value now stored)}
	 */
	public static function mutate( $product_id, $mutator ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 ) {
			return array( 'ok' => false, 'changed' => false, 'hold' => null );
		}
		for ( $attempt = 0; $attempt < self::CAS_ATTEMPTS; $attempt++ ) {
			$raw    = self::raw( $product_id );
			$hold   = self::decode( $raw, time() );
			$taints = is_array( $hold ) && ! empty( $hold['_taints'] ) ? $hold['_taints'] : array();
			if ( is_array( $hold ) ) {
				unset( $hold['_taints'] );
			}
			$next = call_user_func( $mutator, $hold );
			if ( false === $next ) {
				return array( 'ok' => true, 'changed' => false, 'hold' => $hold );
			}
			if ( null === $next ) {
				if ( '' === $raw ) {
					return array( 'ok' => true, 'changed' => false, 'hold' => null );
				}
				/* A landed compare-and-delete is the success (never re-read: a hold written
				 * right after it is a new hold, not ours to delete again); only a failed one
				 * (changed / deleted concurrently) re-reads and re-applies. */
				if ( ! self::cas_delete( $product_id, self::META, $raw ) ) {
					continue;
				}
				self::delete_side_metas_if_unheld( $product_id, array( self::DUE_META, self::LEDGER_META, self::CONN_META ) );
				return array( 'ok' => true, 'changed' => true, 'hold' => null );
			}
			unset( $next['_taints'] );
			$next['reasons'] = self::union_reasons( $next['origins'] );
			$json            = (string) wp_json_encode( $next );
			if ( $json !== $raw ) {
				/* A landed swap is the success: never re-read and re-apply after it (a newer
				 * concurrent value would get the mutator applied twice). Only a failed swap
				 * (changed / deleted / added concurrently) re-reads and re-applies. */
				$swapped = '' === $raw ? self::cas_add( $product_id, self::META, $json ) : self::cas_update( $product_id, self::META, $raw, $json );
				if ( ! $swapped ) {
					continue;
				}
			}
			update_post_meta( $product_id, self::DUE_META, (string) absint( $next['recheckDueAt'] ) );
			if ( absint( $next['connectionId'] ) > 0 ) {
				update_post_meta( $product_id, self::CONN_META, (string) absint( $next['connectionId'] ) );
			}
			foreach ( $taints as $sync ) {
				self::taint( $product_id, $sync );
			}
			return array( 'ok' => true, 'changed' => $json !== $raw, 'hold' => $next );
		}
		return array( 'ok' => false, 'changed' => false, 'hold' => self::decode( self::raw( $product_id ), time() ) );
	}

	/** @return array|null */
	public static function read( $product_id ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 ) {
			return null;
		}
		$raw = self::raw( $product_id );
		if ( '' === $raw ) {
			return null;
		}
		$decoded = json_decode( $raw, true );
		$hold    = self::normalize( is_array( $decoded ) ? $decoded : false, time() );
		if ( ! empty( $hold['_taints'] ) || ! is_array( $decoded ) || ! isset( $decoded['recheckDueAt'] ) ) {
			/* Older format: store it canonically (old page marks become taints, scheduled). */
			$result = self::mutate( $product_id, static function ( $current ) { return null === $current ? false : $current; } );
			return $result['hold'];
		}
		unset( $hold['_taints'] );
		return $hold;
	}

	/** @return bool */
	public static function exists( $product_id ) {
		return absint( $product_id ) > 0 && '' !== self::raw( $product_id );
	}

	/**
	 * Replace the stored hold as a whole (admin / tests). Normal writers use mutate().
	 *
	 * @return bool
	 */
	public static function write( $product_id, $hold ) {
		if ( ! is_array( $hold ) ) {
			return false;
		}
		$result = self::mutate( $product_id, static function () use ( $hold ) { return $hold; } );
		return $result['ok'];
	}

	/** @return array syncId => time */
	public static function taints( $product_id ) {
		$raw = json_decode( (string) get_post_meta( absint( $product_id ), self::TAINT_META, true ), true );
		return is_array( $raw ) ? $raw : array();
	}

	/** @return bool */
	public static function is_tainted( $product_id, $sync_id ) {
		return '' !== (string) $sync_id && array_key_exists( (string) $sync_id, self::taints( $product_id ) );
	}

	/**
	 * A problem on an authoritative page taints its generation (CAS on the taint list,
	 * verified: the caller keeps the page for a retry when the taint did not stick).
	 *
	 * @return bool The generation is tainted now.
	 */
	public static function taint( $product_id, $sync_id ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 || '' === (string) $sync_id ) {
			return false;
		}
		for ( $attempt = 0; $attempt < self::CAS_ATTEMPTS && ! self::is_tainted_fresh( $product_id, $sync_id ); $attempt++ ) {
			$raw     = (string) get_post_meta( $product_id, self::TAINT_META, true );
			$decoded = json_decode( $raw, true );
			$next    = (string) wp_json_encode( self::taint_add( is_array( $decoded ) ? $decoded : array(), $sync_id, time() ) );
			if ( '' === $raw ) {
				self::cas_add( $product_id, self::TAINT_META, $next );
			} else {
				self::cas_update( $product_id, self::TAINT_META, $raw, $next );
			}
		}
		/* The generation's page ledgers restart: only pages seen clean AFTER the problem
		 * count towards lifting a fallback-syncId taint. */
		$ledger = self::ledger( $product_id );
		$kept   = array();
		foreach ( $ledger as $key => $entry ) {
			if ( (string) $key !== (string) $sync_id && 0 !== strpos( (string) $key, (string) $sync_id . '@' ) ) {
				$kept[ $key ] = $entry;
			}
		}
		if ( count( $kept ) !== count( $ledger ) ) {
			update_post_meta( $product_id, self::LEDGER_META, wp_slash( wp_json_encode( $kept ) ) );
		}
		return self::is_tainted_fresh( $product_id, $sync_id );
	}

	/** @return bool */
	private static function is_tainted_fresh( $product_id, $sync_id ) {
		wp_cache_delete( absint( $product_id ), 'post_meta' );
		return self::is_tainted( $product_id, $sync_id );
	}

	/** Lift a fallback-syncId taint (all its pages were seen clean since). @return void */
	public static function untaint( $product_id, $sync_id ) {
		for ( $attempt = 0; $attempt < self::CAS_ATTEMPTS && self::is_tainted_fresh( $product_id, $sync_id ); $attempt++ ) {
			$raw    = (string) get_post_meta( absint( $product_id ), self::TAINT_META, true );
			$taints = json_decode( $raw, true );
			$taints = is_array( $taints ) ? $taints : array();
			unset( $taints[ (string) $sync_id ] );
			self::cas_update( $product_id, self::TAINT_META, $raw, (string) wp_json_encode( $taints ) );
		}
	}

	/** @return array */
	public static function ledger( $product_id ) {
		$raw = json_decode( (string) get_post_meta( absint( $product_id ), self::LEDGER_META, true ), true );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Record a clean authoritative page (only while it matters: the product is held
	 * or the generation is tainted). One clean page is not a clean answer (an earlier
	 * page of the same answer may have been held): only a complete, untainted
	 * generation re-enables clean-event resets (generation_completed).
	 *
	 * @return void
	 */
	public static function note_clean_page( $product_id, $sync_id, $page, $is_last, $single, $revision = 0 ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 || '' === (string) $sync_id || ( ! self::exists( $product_id ) && ! self::is_tainted( $product_id, $sync_id ) ) ) {
			return;
		}
		update_post_meta( $product_id, self::LEDGER_META, wp_slash( wp_json_encode( self::ledger_note( self::ledger( $product_id ), self::ledger_key( $sync_id, $revision ), $page, $is_last, $single, time() ) ) ) );
	}

	/**
	 * Finalize gate: may this generation be finalized? A tainted generation never is,
	 * except a fallback-syncId one whose pages 1..last of THIS delivery (revision) were
	 * all seen clean since its taint (that taint is lifted here).
	 *
	 * @return bool
	 */
	public static function generation_finalizable( $product_id, $sync_id, $revision = 0 ) {
		if ( ! self::is_tainted( $product_id, $sync_id ) ) {
			return true;
		}
		if ( self::is_fallback_sync( $sync_id ) && 'ok' === self::ledger_complete( self::ledger( $product_id ), self::ledger_key( $sync_id, $revision ) ) ) {
			self::untaint( $product_id, $sync_id );
			return true;
		}
		return false;
	}

	/** @return int Connection of the current request context (0 when unknown). */
	private static function current_connection_id() {
		return class_exists( 'Mobo_Core_Connection_Context' ) && method_exists( 'Mobo_Core_Connection_Context', 'get_effective_connection_id' )
			? absint( Mobo_Core_Connection_Context::get_effective_connection_id() )
			: 0;
	}

	/** @return int Owning Connection of a product (0 when unknown). */
	public static function owner_connection_id( $product_id ) {
		$stored = absint( get_post_meta( absint( $product_id ), self::CONN_META, true ) );
		if ( $stored > 0 ) {
			return $stored;
		}
		return class_exists( 'Mobo_Core_Product_Pricing_Policy' ) && method_exists( 'Mobo_Core_Product_Pricing_Policy', 'owner_connection_id' )
			? absint( Mobo_Core_Product_Pricing_Policy::owner_connection_id( absint( $product_id ) ) )
			: 0;
	}

	/**
	 * Hold the product (not sold) and report it. Returns false when the hold (or the
	 * generation taint) could not be stored: the caller keeps the page for a retry,
	 * so a later page can never retire variants of a page that was consumed unheld.
	 *
	 * @param int    $product_id   Local product id (0 = not created yet: report only).
	 * @param string $product_guid Product GUID (the report key).
	 * @param array  $problems     Problems.
	 * @param string $origin       product|variants.
	 * @param string $sync_id      Generation of an authoritative page ('' for deltas).
	 * @param int    $revision     Revision of the held event.
	 * @return bool Stored.
	 */
	public static function hold( $product_id, $product_guid, $problems, $origin, $sync_id = '', $revision = 0 ) {
		$product_id = absint( $product_id );
		$reasons    = array_values( array_unique( array_map( function ( $p ) { return (string) ( is_array( $p ) && isset( $p['reason'] ) ? $p['reason'] : 'unknown' ); }, (array) $problems ) ) );
		$ok         = true;
		if ( $product_id > 0 ) {
			$connection = self::current_connection_id();
			if ( 'variants' === $origin && '' !== (string) $sync_id ) {
				$ok = self::taint( $product_id, $sync_id );
			}
			$result = self::mutate(
				$product_id,
				static function ( $hold ) use ( $origin, $reasons, $sync_id, $revision, $product_guid, $connection ) {
					$next = self::on_problem( $hold, $origin, $reasons, $sync_id, $revision, $product_guid, time() );
					if ( $connection > 0 ) {
						$next['connectionId'] = $connection;
					}
					return $next;
				}
			);
			$ok = $ok && $result['ok'];
			if ( function_exists( 'wc_delete_product_transients' ) ) {
				wc_delete_product_transients( $product_id );
			}
		}
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			$detail = array();
			foreach ( array_slice( (array) $problems, 0, 5 ) as $p ) {
				$p        = is_array( $p ) ? $p : array();
				$detail[] = ( isset( $p['reason'] ) ? $p['reason'] : '' ) . ' ' . ( isset( $p['attribute'] ) ? $p['attribute'] : '' ) . ': ' . implode( ' / ', array_slice( (array) ( isset( $p['values'] ) ? $p['values'] : array() ), 0, 4 ) );
			}
			Mobo_Core_Problem_Report::record(
				self::REPORT_CODE,
				array(
					'severity'    => 'error',
					'scope'       => 'product',
					'object_type' => 'product',
					'object_id'   => $product_id > 0 ? (string) $product_id : '',
					'remote_guid' => (string) $product_guid,
					'title'       => 'مقادیر ویژگی محصول در ووکامرس قابل تفکیک یا ساخت نیستند؛ محصول تا اصلاح در منبع فروخته نمی‌شود',
					'detail'      => implode( ' | ', $detail ),
					'data'        => array( 'reasons' => $reasons, 'origin' => 'product' === $origin ? 'product' : 'variants' ),
					/* Problem origin for the Backend soak (not the hold's own origin above). */
					'origin'      => self::problem_origin( $product_id ),
				)
			);
		}
		return $ok;
	}

	/** Post-upgrade resend window in which holds on EXISTING products are pre-existing data. */
	const PREEXISTING_WINDOW = 1209600; // 14 days

	/**
	 * Pure-ish: a hold discovered on a product that existed before the upgrade,
	 * within PREEXISTING_WINDOW after the upgrade began (the post-upgrade resend),
	 * is a pre-existing data problem ('preexisting'), not a new regression;
	 * anything else is 'runtime'.
	 *
	 * @param int $product_id Product id.
	 * @return string
	 */
	public static function problem_origin( $product_id ) {
		$gap = function_exists( 'get_option' ) ? absint( get_option( 'mobo_core_upgrade_gap_started_at', 0 ) ) : 0;
		return self::problem_origin_with( $gap, self::product_created_at( $product_id ), time() );
	}

	/** Pure: see problem_origin(). @return string */
	public static function problem_origin_with( $gap_started_at, $product_created_at, $now ) {
		$gap_started_at     = absint( $gap_started_at );
		$product_created_at = absint( $product_created_at );
		if ( $gap_started_at <= 0 || $product_created_at <= 0 || $product_created_at >= $gap_started_at ) {
			return 'runtime';
		}
		return absint( $now ) - $gap_started_at <= self::PREEXISTING_WINDOW ? 'preexisting' : 'runtime';
	}

	/** @return int Product creation time (GMT unix; 0 unknown). */
	private static function product_created_at( $product_id ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 || ! function_exists( 'get_post' ) ) {
			return 0;
		}
		$post = get_post( $product_id );
		$date = is_object( $post ) && isset( $post->post_date_gmt ) ? (string) $post->post_date_gmt : '';
		$time = '' !== $date && '0000-00-00 00:00:00' !== $date ? strtotime( $date . ' UTC' ) : 0;
		return false === $time ? 0 : (int) $time;
	}

	/** A clean event while held: may bring the recheck forward (see on_clean_event). @return void */
	public static function clean_event( $product_id ) {
		self::mutate( $product_id, static function ( $hold ) { return null === $hold ? false : self::on_clean_event( $hold, time() ); } );
	}

	/**
	 * A clean product-level delivery (ProductUpdated with attributes, Manual
	 * Sync/Repair parent) that passed the ordering checks: releases the product
	 * origin. Returns true when the product became sellable.
	 *
	 * @return bool
	 */
	public static function product_clean( $product_id, $product_guid, $request_snapshot = true ) {
		$emptied = false;
		$result  = self::mutate(
			$product_id,
			static function ( $hold ) use ( &$emptied ) {
				$emptied = false;
				if ( null === $hold ) {
					return false;
				}
				if ( ! isset( $hold['origins']['product'] ) ) {
					return self::on_clean_event( $hold, time() );
				}
				unset( $hold['origins']['product'] );
				if ( empty( $hold['origins'] ) ) {
					$emptied = true;
					return null;
				}
				return self::on_clean_event( $hold, time() );
			}
		);
		if ( $emptied && $result['ok'] && $result['changed'] ) {
			self::after_release( $product_id, $product_guid, 'product' );
			if ( $request_snapshot && '' !== (string) $product_guid && class_exists( 'Mobo_Core_Revision_Recovery' ) ) {
				/* The variants were not re-checked while the product was held. */
				Mobo_Core_Revision_Recovery::request_full_snapshot( (string) $product_guid, absint( $product_id ), 'attribute_hold_released' );
			}
			return true;
		}
		return self::maybe_release( $product_id, $product_guid );
	}

	/**
	 * Decision of a complete, finalized authoritative generation (or a complete
	 * authoritative simple snapshot): record the release durably or ask again.
	 *
	 * @param array $g {syncId, tainted, retirementHeld, evidence, revision, adminScope}.
	 * @return string release | request_again | none
	 */
	public static function generation_completed( $product_id, $g ) {
		if ( ! isset( $g['evidence'] ) ) {
			$g['evidence'] = self::ledger_complete( self::ledger( $product_id ), self::ledger_key( isset( $g['syncId'] ) ? $g['syncId'] : '', isset( $g['revision'] ) ? $g['revision'] : 0 ) );
		}
		$decision = 'none';
		self::mutate(
			$product_id,
			static function ( $hold ) use ( $g, &$decision, $product_id ) {
				$decision = null === $hold ? 'none' : self::release_decision( $hold, $g );
				if ( null === $hold ) {
					return false;
				}
				/* A clean answer: complete page evidence, an untainted generation, nothing
				 * retirement-held, not older than the held event. Clean events may reset again. */
				$clean_answer = 'ok' === ( isset( $g['evidence'] ) ? $g['evidence'] : '' ) && empty( $g['tainted'] ) && empty( $g['retirementHeld'] )
					&& 'request_again' !== $decision && ! self::is_tainted( $product_id, isset( $g['syncId'] ) ? $g['syncId'] : '' );
				if ( $clean_answer ) {
					$hold = self::on_clean_answer( $hold );
				}
				if ( 'release' === $decision ) {
					$hold['releasePending']         = time();
					$hold['releasePendingSyncId']   = sanitize_text_field( (string) ( isset( $g['syncId'] ) ? $g['syncId'] : '' ) );
					$hold['releasePendingRevision'] = absint( isset( $g['revision'] ) ? $g['revision'] : 0 );
					return $hold;
				}
				if ( 'request_again' === $decision ) {
					return self::on_clean_event( $hold, time() );
				}
				return $clean_answer ? $hold : false;
			}
		);
		return $decision;
	}

	/**
	 * Complete a pending release once the completion marker is clear. Decided on the
	 * value stored at that moment (CAS): a concurrent problem (which cancels the
	 * pending release), a product origin, or a taint of the releasing generation keep
	 * the product held.
	 *
	 * @return bool Released now.
	 */
	public static function maybe_release( $product_id, $product_guid = '' ) {
		$product_id = absint( $product_id );
		wp_cache_delete( $product_id, 'post_meta' );
		$marker   = (string) get_post_meta( $product_id, 'mobo_sync_incomplete', true );
		$released = false;
		$guid     = (string) $product_guid;
		$result   = self::mutate(
			$product_id,
			static function ( $hold ) use ( $product_id, $marker, &$released, &$guid ) {
				$released = false;
				if ( ! self::release_ready( $hold, $marker ) ) {
					return false;
				}
				if ( '' !== (string) $hold['releasePendingSyncId'] && self::is_tainted( $product_id, $hold['releasePendingSyncId'] ) ) {
					return false;
				}
				if ( '' === $guid ) {
					$guid = (string) $hold['guid'];
				}
				$released = true;
				return null;
			}
		);
		if ( ! $released || ! $result['ok'] || ! $result['changed'] ) {
			return false;
		}
		self::after_release( $product_id, $guid, 'generation' );
		return true;
	}

	/**
	 * Remove the hold unconditionally (product trashed / deleted / excluded, admin).
	 * Taints are kept.
	 *
	 * @return void
	 */
	public static function release( $product_id, $product_guid, $why = '' ) {
		$result = self::mutate( $product_id, static function () { return null; } );
		if ( $result['ok'] ) {
			self::after_release( $product_id, $product_guid, $why );
		}
	}

	/** What follows a removed hold: sellable again, recheck/ledger gone, report closed. @return void */
	private static function after_release( $product_id, $product_guid, $why ) {
		$product_id = absint( $product_id );
		self::delete_side_metas_if_unheld( $product_id, array( self::DUE_META, self::LEDGER_META, self::CONN_META ) );
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $product_id );
		}
		self::resolve_report( $product_id, $product_guid );
		if ( '' !== (string) $product_guid && class_exists( 'Mobo_Core_Revision_Recovery' ) && method_exists( 'Mobo_Core_Revision_Recovery', 'answer_open_request' ) ) {
			/* The hold's own recheck request is answered by the release (even when the
			 * releasing generation's revision cannot cover it, e.g. after a Backend reset). */
			Mobo_Core_Revision_Recovery::answer_open_request( (string) $product_guid, 'attribute_hold_recheck' );
		}
		if ( class_exists( 'Mobo_Core_Logger' ) ) {
			Mobo_Core_Logger::warning( 'Attribute hold released.', array( 'productId' => $product_id, 'by' => (string) $why ) );
		}
	}

	/** Close the problem report (keyed by GUID; older rows by product id). @return void */
	public static function resolve_report( $product_id, $product_guid ) {
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		if ( '' !== (string) $product_guid ) {
			Mobo_Core_Problem_Report::resolve( self::REPORT_CODE, (string) $product_guid );
		}
		if ( absint( $product_id ) > 0 ) {
			Mobo_Core_Problem_Report::resolve( self::REPORT_CODE, (string) absint( $product_id ) );
		}
	}

	/**
	 * A held product that is gone (deleted / missing) or excluded from sync: its hold is
	 * dropped. A product in the Trash is NOT gone: it keeps its hold (restoring it must not
	 * make it sellable with the held data), only its rechecks are parked (is_trashed).
	 *
	 * @return bool
	 */
	public static function product_gone( $product_id ) {
		$post = function_exists( 'get_post' ) ? get_post( absint( $product_id ) ) : null;
		if ( ! $post || 'product' !== $post->post_type ) {
			return true;
		}
		return class_exists( 'Mobo_Core_Product_Exclusions' ) && method_exists( 'Mobo_Core_Product_Exclusions', 'is_local_product_excluded' )
			&& Mobo_Core_Product_Exclusions::is_local_product_excluded( absint( $product_id ) );
	}

	/** @return bool The held product is in the Trash (hold kept, rechecks parked). */
	public static function is_trashed( $product_id ) {
		$post = function_exists( 'get_post' ) ? get_post( absint( $product_id ) ) : null;
		return $post && 'product' === $post->post_type && 'trash' === $post->post_status;
	}

	/** Park the recheck of a trashed held product (the hold record itself is unchanged). @return void */
	private static function park( $product_id ) {
		update_post_meta( absint( $product_id ), self::DUE_META, (string) self::PARKED_DUE );
	}

	/* =============================================================== cron */

	/**
	 * Bounded cron sweep (runs once per Connection, inside its context): completes
	 * pending releases and sends due rechecks (full snapshot requests with backoff)
	 * for the held products OF THE CURRENT CONNECTION only, each under its product
	 * lock (skipped when busy). Holds of trashed / deleted / excluded products are
	 * dropped and their report closed. Also schedules holds from older builds.
	 *
	 * @param int $limit Products per run.
	 * @return array {checked, requested, released, dropped, parked, busy, foreign}
	 */
	public static function sweep( $limit = self::SWEEP_LIMIT ) {
		global $wpdb;
		$out = array( 'checked' => 0, 'requested' => 0, 'released' => 0, 'dropped' => 0, 'parked' => 0, 'unparked' => 0, 'busy' => 0, 'foreign' => 0 );
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return $out;
		}
		$limit      = max( 1, min( 100, absint( $limit ) ) );
		$now        = time();
		$connection = self::current_connection_id();
		/* Parked holds (trashed products) whose post is no longer in the Trash, restored by a
		 * path that fires no hook (direct SQL) or before this build: rescheduled soon. Own
		 * small budget, so a full due queue never starves it. */
		$restored = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT d.post_id FROM {$wpdb->postmeta} d INNER JOIN {$wpdb->posts} p ON p.ID = d.post_id LEFT JOIN {$wpdb->postmeta} c ON c.post_id = d.post_id AND c.meta_key = %s WHERE d.meta_key = %s AND d.meta_value = %s AND p.post_status <> 'trash' AND ( %d = 0 OR c.meta_id IS NULL OR c.meta_value = %s ) LIMIT %d",
				self::CONN_META,
				self::DUE_META,
				(string) self::PARKED_DUE,
				$connection,
				(string) $connection,
				max( 1, (int) ceil( $limit / 4 ) )
			)
		);
		foreach ( is_array( $restored ) ? array_values( array_unique( array_map( 'absint', $restored ) ) ) : array() as $product_id ) {
			if ( $product_id > 0 && ! self::is_trashed( $product_id ) && self::reschedule_soon( $product_id ) ) {
				$out['unparked']++;
			}
		}
		$ids        = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT d.post_id FROM {$wpdb->postmeta} d LEFT JOIN {$wpdb->postmeta} c ON c.post_id = d.post_id AND c.meta_key = %s WHERE d.meta_key = %s AND CAST(d.meta_value AS UNSIGNED) <= %d AND ( %d = 0 OR c.meta_id IS NULL OR c.meta_value = %s ) ORDER BY CAST(d.meta_value AS UNSIGNED) ASC LIMIT %d",
				self::CONN_META,
				self::DUE_META,
				$now,
				$connection,
				(string) $connection,
				$limit
			)
		);
		$ids = is_array( $ids ) ? $ids : array();
		if ( count( $ids ) < $limit ) {
			/* Holds written by an older build have no due time yet. */
			$legacy = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT h.post_id FROM {$wpdb->postmeta} h LEFT JOIN {$wpdb->postmeta} d ON d.post_id = h.post_id AND d.meta_key = %s WHERE h.meta_key = %s AND h.meta_value <> '' AND d.meta_id IS NULL LIMIT %d",
					self::DUE_META,
					self::META,
					$limit - count( $ids )
				)
			);
			$ids = array_merge( $ids, is_array( $legacy ) ? $legacy : array() );
		}
		if ( count( $ids ) < $limit ) {
			/* Held products whose post is missing (deleted without the hook, e.g. by SQL):
			 * dropped now, not only when their recheck falls due. (Trashed ones keep the hold.) */
			$gone = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT h.post_id FROM {$wpdb->postmeta} h LEFT JOIN {$wpdb->posts} p ON p.ID = h.post_id LEFT JOIN {$wpdb->postmeta} c ON c.post_id = h.post_id AND c.meta_key = %s WHERE h.meta_key = %s AND h.meta_value <> '' AND p.ID IS NULL AND ( %d = 0 OR c.meta_id IS NULL OR c.meta_value = %s ) LIMIT %d",
					self::CONN_META,
					self::META,
					$connection,
					(string) $connection,
					$limit - count( $ids )
				)
			);
			$ids = array_merge( $ids, is_array( $gone ) ? $gone : array() );
		}
		foreach ( array_values( array_unique( array_map( 'absint', $ids ) ) ) as $product_id ) {
			if ( $product_id <= 0 ) {
				continue;
			}
			$out['checked']++;
			/* Peek without writing: the legacy conversion (read) and the drop of a gone
			 * product happen under the product lock below. */
			$peek = self::decode( self::raw( $product_id ), $now );
			if ( null === $peek ) {
				self::delete_side_metas_if_unheld( $product_id, array( self::DUE_META, self::CONN_META ) );
				continue;
			}
			$owner = absint( $peek['connectionId'] ) > 0 ? absint( $peek['connectionId'] ) : self::owner_connection_id( $product_id );
			if ( $owner > 0 && '' === (string) get_post_meta( $product_id, self::CONN_META, true ) ) {
				update_post_meta( $product_id, self::CONN_META, (string) $owner );
			}
			if ( $connection > 0 && $owner > 0 && $owner !== $connection ) {
				$out['foreign']++; /* asked by its own Connection's sweep, never by this one */
				continue;
			}
			$guid = '' !== (string) $peek['guid'] ? (string) $peek['guid'] : self::guid_of( $product_id );
			$lock = true;
			if ( '' !== $guid && class_exists( 'Mobo_Core_Product_Concurrency' ) && method_exists( 'Mobo_Core_Product_Concurrency', 'acquire_product_lock' ) ) {
				$lock = Mobo_Core_Product_Concurrency::acquire_product_lock( $guid, 0, 60 );
				if ( false === $lock ) {
					$out['busy']++; /* a delivery is applying this product: next tick */
					continue;
				}
			}
			try {
				$hold = self::read( $product_id ); /* an older-format hold is stored canonically here */
				if ( null === $hold ) {
					continue;
				}
				if ( '' === (string) get_post_meta( $product_id, self::DUE_META, true ) ) {
					/* Self-heal: a held product without its due time is scheduled again. */
					update_post_meta( $product_id, self::DUE_META, (string) absint( $hold['recheckDueAt'] ) );
				}
				if ( self::is_trashed( $product_id ) ) {
					self::park( $product_id ); /* no recheck while in the Trash; restore schedules one */
					$out['parked']++;
					continue;
				}
				if ( self::product_gone( $product_id ) ) {
					self::release( $product_id, $guid, 'product_gone' );
					$out['dropped']++;
					continue;
				}
				if ( self::maybe_release( $product_id, $guid ) ) {
					$out['released']++;
					continue;
				}
				$fresh = self::read( $product_id );
				if ( null === $fresh || absint( $fresh['recheckDueAt'] ) > time() ) {
					continue; /* released, or rescheduled meanwhile (older format, held event) */
				}
				if ( self::request_recheck( $product_id, $fresh ) ) {
					$out['requested']++;
				}
			} finally {
				if ( true !== $lock && class_exists( 'Mobo_Core_Product_Concurrency' ) ) {
					Mobo_Core_Product_Concurrency::release_product_lock( $lock );
				}
			}
		}
		return $out;
	}

	/* ============================================================== hooks */

	/* Hooked in mobo-core.php: before_delete_post -> handle_post_removed; trashed_post ->
	 * handle_post_trashed; transition_post_status (out of the Trash) -> handle_status_transition;
	 * mobo_core_product_exclusions_changed (fired by Mobo_Core_Settings) -> handle_exclusions_changed. */

	/**
	 * A held product goes to the Trash: the hold (and its report) stays, so a restore never
	 * makes it sellable with the held data; its rechecks are parked while it is trashed.
	 *
	 * @return void
	 */
	public static function handle_post_trashed( $post_id ) {
		$post_id = absint( $post_id );
		/* trashed_post fires after the status change: a trash that failed never parks. */
		if ( $post_id <= 0 || ! self::is_trashed( $post_id ) || ! self::exists( $post_id ) ) {
			return;
		}
		self::park( $post_id );
	}

	/**
	 * Any status change OUT of the Trash (wp_untrash_post, WC REST status=publish, WP-CLI
	 * post update, bulk editors): a held product stays held and its recheck is scheduled
	 * soon (un-parked). Hooked on transition_post_status.
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param object $post       Post.
	 * @return void
	 */
	public static function handle_status_transition( $new_status, $old_status, $post ) {
		if ( 'trash' !== (string) $old_status || 'trash' === (string) $new_status || ! is_object( $post ) || 'product' !== ( isset( $post->post_type ) ? $post->post_type : '' ) ) {
			return;
		}
		self::handle_post_untrashed( isset( $post->ID ) ? $post->ID : 0 );
	}

	/**
	 * A held product is restored from the Trash: still held; a recheck is scheduled soon
	 * (CLEAN_DELAY, never sooner than MIN_GAP after the previous request, daily cap kept).
	 *
	 * @return void
	 */
	public static function handle_post_untrashed( $post_id ) {
		$post_id = absint( $post_id );
		$post    = $post_id > 0 && function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		if ( ! $post || 'product' !== $post->post_type || ! self::exists( $post_id ) ) {
			return;
		}
		self::reschedule_soon( $post_id );
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $post_id );
		}
	}

	/**
	 * Schedule the recheck of a held product soon (CLEAN_DELAY, never sooner than MIN_GAP
	 * after the previous request, daily cap kept). The due meta is rewritten from the
	 * record, which un-parks a parked hold.
	 *
	 * @return bool The hold exists and was rescheduled.
	 */
	private static function reschedule_soon( $product_id ) {
		$now    = time();
		$result = self::mutate(
			$product_id,
			static function ( $hold ) use ( $now ) {
				if ( null === $hold ) {
					return false;
				}
				$hold['recheckDueAt'] = self::cap_due( $hold, max( $now + self::CLEAN_DELAY, absint( $hold['lastRequestAt'] ) + self::MIN_GAP ), $now );
				return $hold;
			}
		);
		return $result['ok'] && null !== $result['hold'];
	}

	/**
	 * A product is deleted permanently: its hold (and recheck) is dropped and the report
	 * closed now.
	 *
	 * @return void
	 */
	public static function handle_post_removed( $post_id ) {
		$post_id = absint( $post_id );
		$post    = $post_id > 0 && function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		if ( ! $post || 'product' !== $post->post_type || ! self::exists( $post_id ) ) {
			return;
		}
		$peek = self::decode( self::raw( $post_id ), time() );
		$guid = is_array( $peek ) && '' !== (string) $peek['guid'] ? (string) $peek['guid'] : self::guid_of( $post_id );
		self::release( $post_id, $guid, 'product_removed' );
	}

	/**
	 * The excluded-products list changed: held products of the current Connection that
	 * are excluded now are dropped immediately (bounded; the sweep drops the rest).
	 *
	 * @param int $limit Held products examined.
	 * @return int Dropped.
	 */
	public static function handle_exclusions_changed( $limit = 200 ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! class_exists( 'Mobo_Core_Product_Exclusions' ) || ! method_exists( 'Mobo_Core_Product_Exclusions', 'is_local_product_excluded' ) ) {
			return 0;
		}
		$connection = self::current_connection_id();
		$ids        = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT h.post_id FROM {$wpdb->postmeta} h LEFT JOIN {$wpdb->postmeta} c ON c.post_id = h.post_id AND c.meta_key = %s WHERE h.meta_key = %s AND h.meta_value <> '' AND ( %d = 0 OR c.meta_id IS NULL OR c.meta_value = %s ) LIMIT %d",
				self::CONN_META,
				self::META,
				$connection,
				(string) $connection,
				max( 1, min( 1000, absint( $limit ) ) )
			)
		);
		$dropped = 0;
		foreach ( is_array( $ids ) ? array_values( array_unique( array_map( 'absint', $ids ) ) ) : array() as $product_id ) {
			if ( $product_id > 0 && Mobo_Core_Product_Exclusions::is_local_product_excluded( $product_id ) ) {
				$peek = self::decode( self::raw( $product_id ), time() );
				self::release( $product_id, is_array( $peek ) && '' !== (string) $peek['guid'] ? (string) $peek['guid'] : self::guid_of( $product_id ), 'product_excluded' );
				$dropped++;
			}
		}
		return $dropped;
	}

	/** Send one recheck request (full snapshot, renewed, minimum revision). @return bool */
	public static function request_recheck( $product_id, $hold ) {
		$guid = (string) $hold['guid'];
		if ( '' === $guid ) {
			$guid = self::guid_of( $product_id );
		}
		$now = time();
		if ( '' === $guid || ! class_exists( 'Mobo_Core_Revision_Recovery' ) ) {
			/* Nothing to ask: try again at the backoff interval (never a hot loop). */
			self::mutate( $product_id, static function ( $current ) use ( $now ) { return null === $current ? false : self::after_request( $current, $now ); } );
			return false;
		}
		Mobo_Core_Revision_Recovery::request_full_snapshot( $guid, absint( $product_id ), 'attribute_hold_recheck', absint( $hold['lastProblemRevision'] ), true, 60 );
		self::mutate(
			$product_id,
			static function ( $current ) use ( $now, $guid ) {
				if ( null === $current ) {
					return false;
				}
				$current['guid'] = $guid;
				return self::after_request( $current, $now );
			}
		);
		return true;
	}

	/** @return string Product GUID from the product meta. */
	private static function guid_of( $product_id ) {
		$guid = class_exists( 'Mobo_Core_Revision_Recovery' ) && method_exists( 'Mobo_Core_Revision_Recovery', 'product_guid' )
			? (string) Mobo_Core_Revision_Recovery::product_guid( absint( $product_id ) )
			: (string) get_post_meta( absint( $product_id ), 'product_guid', true );
		return sanitize_text_field( $guid );
	}
}
