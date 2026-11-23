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
	/** Prefix of the syncId used when a snapshot carries none. */
	const FALLBACK_PREFIX = 'no-sync-id-';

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
		if ( 0 === $hold['lastProblemAt'] ) {
			foreach ( $origins as $origin ) {
				$hold['lastProblemAt'] = max( $hold['lastProblemAt'], absint( $origin['at'] ) );
			}
		}
		if ( 0 === $hold['recheckDueAt'] ) {
			/* A hold from an older build was never scheduled: recheck soon. */
			$hold['recheckDueAt'] = absint( $now ) + self::CLEAN_DELAY;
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
		$hold['backoffStep'] = 0;
		/* Only ever brings the recheck EARLIER (a stream of clean events must not keep
		 * pushing it out), never sooner than MIN_GAP after the previous request. */
		$current = absint( $hold['recheckDueAt'] );
		$soon    = absint( $now ) + self::CLEAN_DELAY;
		$due     = $current > 0 ? min( $current, $soon ) : $soon;
		$due     = max( $due, absint( $hold['lastRequestAt'] ) + self::MIN_GAP );
		$hold['recheckDueAt'] = self::cap_due( $hold, $due, $now );
		return $hold;
	}

	/** Pure: a recheck request was sent. @return array */
	public static function after_request( $hold, $now ) {
		$hold['lastRequestAt'] = absint( $now );
		$requests              = self::recent_requests( isset( $hold['requests'] ) ? $hold['requests'] : array(), $now );
		$requests[]            = absint( $now );
		$hold['requests']      = self::recent_requests( $requests, $now );
		$hold['backoffStep']   = min( self::MAX_STEP, absint( $hold['backoffStep'] ) + 1 );
		$hold['recheckDueAt']  = self::cap_due( $hold, absint( $now ) + self::interval( $hold['backoffStep'] ), $now );
		return $hold;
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

	/** @return array|null */
	public static function read( $product_id ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 ) {
			return null;
		}
		$stored = (string) get_post_meta( $product_id, self::META, true );
		if ( '' === $stored ) {
			return null;
		}
		$decoded = json_decode( $stored, true );
		$hold    = self::normalize( is_array( $decoded ) ? $decoded : false, time() );
		if ( ! empty( $hold['_taints'] ) ) {
			foreach ( $hold['_taints'] as $sync ) {
				self::taint( $product_id, $sync );
			}
			unset( $hold['_taints'] );
			self::write( $product_id, $hold );
		} elseif ( ! is_array( $decoded ) || ! isset( $decoded['recheckDueAt'] ) ) {
			self::write( $product_id, $hold ); /* older format: schedule it */
		}
		unset( $hold['_taints'] );
		return $hold;
	}

	/** @return bool */
	public static function exists( $product_id ) {
		return absint( $product_id ) > 0 && '' !== (string) get_post_meta( absint( $product_id ), self::META, true );
	}

	/** @return bool */
	public static function write( $product_id, $hold ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 || ! is_array( $hold ) ) {
			return false;
		}
		unset( $hold['_taints'] );
		$hold['reasons'] = self::union_reasons( $hold['origins'] );
		$ok              = (bool) update_post_meta( $product_id, self::META, wp_json_encode( $hold ) ) || (string) get_post_meta( $product_id, self::META, true ) === wp_json_encode( $hold );
		update_post_meta( $product_id, self::DUE_META, (string) absint( $hold['recheckDueAt'] ) );
		return $ok;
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

	/** A problem on an authoritative page taints its generation. @return void */
	public static function taint( $product_id, $sync_id ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 || '' === (string) $sync_id ) {
			return;
		}
		update_post_meta( $product_id, self::TAINT_META, wp_json_encode( self::taint_add( self::taints( $product_id ), $sync_id, time() ) ) );
		/* The generation's page ledger restarts: only pages seen clean AFTER the
		 * problem count towards lifting a fallback-syncId taint. */
		$ledger = self::ledger( $product_id );
		if ( isset( $ledger[ (string) $sync_id ] ) ) {
			unset( $ledger[ (string) $sync_id ] );
			update_post_meta( $product_id, self::LEDGER_META, wp_json_encode( $ledger ) );
		}
	}

	/** Lift a fallback-syncId taint (all its pages were seen clean since). @return void */
	public static function untaint( $product_id, $sync_id ) {
		$taints = self::taints( $product_id );
		if ( array_key_exists( (string) $sync_id, $taints ) ) {
			unset( $taints[ (string) $sync_id ] );
			update_post_meta( absint( $product_id ), self::TAINT_META, wp_json_encode( $taints ) );
		}
	}

	/** @return array */
	public static function ledger( $product_id ) {
		$raw = json_decode( (string) get_post_meta( absint( $product_id ), self::LEDGER_META, true ), true );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Record a clean authoritative page (only while it matters: the product is held
	 * or the generation is tainted).
	 *
	 * @return void
	 */
	public static function note_clean_page( $product_id, $sync_id, $page, $is_last, $single ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 || '' === (string) $sync_id || ( ! self::exists( $product_id ) && ! self::is_tainted( $product_id, $sync_id ) ) ) {
			return;
		}
		update_post_meta( $product_id, self::LEDGER_META, wp_json_encode( self::ledger_note( self::ledger( $product_id ), $sync_id, $page, $is_last, $single, time() ) ) );
	}

	/**
	 * Finalize gate: may this generation be finalized? A tainted generation never is,
	 * except a fallback-syncId one whose pages 1..last were all seen clean since its
	 * taint (that taint is lifted here).
	 *
	 * @return bool
	 */
	public static function generation_finalizable( $product_id, $sync_id ) {
		if ( ! self::is_tainted( $product_id, $sync_id ) ) {
			return true;
		}
		if ( self::is_fallback_sync( $sync_id ) && 'ok' === self::ledger_complete( self::ledger( $product_id ), $sync_id ) ) {
			self::untaint( $product_id, $sync_id );
			return true;
		}
		return false;
	}

	/**
	 * Hold the product (not sold) and report it.
	 *
	 * @param int    $product_id   Local product id (0 = not created yet: report only).
	 * @param string $product_guid Product GUID (the report key).
	 * @param array  $problems     Problems.
	 * @param string $origin       product|variants.
	 * @param string $sync_id      Generation of an authoritative page ('' for deltas).
	 * @param int    $revision     Revision of the held event.
	 * @return void
	 */
	public static function hold( $product_id, $product_guid, $problems, $origin, $sync_id = '', $revision = 0 ) {
		$product_id = absint( $product_id );
		$reasons    = array_values( array_unique( array_map( function ( $p ) { return (string) ( is_array( $p ) && isset( $p['reason'] ) ? $p['reason'] : 'unknown' ); }, (array) $problems ) ) );
		if ( $product_id > 0 ) {
			$hold = self::on_problem( self::read( $product_id ), $origin, $reasons, $sync_id, $revision, $product_guid, time() );
			self::write( $product_id, $hold );
			if ( 'variants' === $origin && '' !== (string) $sync_id ) {
				self::taint( $product_id, $sync_id );
			}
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
				)
			);
		}
	}

	/** A clean event while held: reset the backoff, recheck within minutes. @return void */
	public static function clean_event( $product_id ) {
		$hold = self::read( $product_id );
		if ( null !== $hold ) {
			self::write( $product_id, self::on_clean_event( $hold, time() ) );
		}
	}

	/**
	 * A clean product-level delivery (ProductUpdated with attributes, Manual
	 * Sync/Repair parent) that passed the ordering checks: releases the product
	 * origin. Returns true when the product became sellable.
	 *
	 * @return bool
	 */
	public static function product_clean( $product_id, $product_guid, $request_snapshot = true ) {
		$hold = self::read( $product_id );
		if ( null === $hold ) {
			return false;
		}
		if ( ! isset( $hold['origins']['product'] ) ) {
			self::write( $product_id, self::on_clean_event( $hold, time() ) );
			return self::maybe_release( $product_id, $product_guid );
		}
		unset( $hold['origins']['product'] );
		if ( empty( $hold['origins'] ) ) {
			self::release( $product_id, $product_guid, 'product' );
			if ( $request_snapshot && '' !== (string) $product_guid && class_exists( 'Mobo_Core_Revision_Recovery' ) ) {
				/* The variants were not re-checked while the product was held. */
				Mobo_Core_Revision_Recovery::request_full_snapshot( (string) $product_guid, absint( $product_id ), 'attribute_hold_released' );
			}
			return true;
		}
		self::write( $product_id, self::on_clean_event( $hold, time() ) );
		return self::maybe_release( $product_id, $product_guid );
	}

	/**
	 * Decision of a complete, finalized authoritative generation (or a complete
	 * authoritative simple snapshot): record the release durably or ask again.
	 *
	 * @param array $g {syncId, tainted, retirementHeld, evidence, revision}.
	 * @return string release | request_again | none
	 */
	public static function generation_completed( $product_id, $g ) {
		$hold = self::read( $product_id );
		if ( null === $hold ) {
			return 'none';
		}
		if ( ! isset( $g['evidence'] ) ) {
			$g['evidence'] = self::ledger_complete( self::ledger( $product_id ), isset( $g['syncId'] ) ? $g['syncId'] : '' );
		}
		$decision = self::release_decision( $hold, $g );
		if ( 'release' === $decision ) {
			$hold['releasePending']         = time();
			$hold['releasePendingSyncId']   = sanitize_text_field( (string) ( isset( $g['syncId'] ) ? $g['syncId'] : '' ) );
			$hold['releasePendingRevision'] = absint( isset( $g['revision'] ) ? $g['revision'] : 0 );
			self::write( $product_id, $hold );
		} elseif ( 'request_again' === $decision ) {
			self::write( $product_id, self::on_clean_event( $hold, time() ) );
		}
		return $decision;
	}

	/**
	 * Complete a pending release once the completion marker is clear.
	 *
	 * @return bool Released now.
	 */
	public static function maybe_release( $product_id, $product_guid = '' ) {
		$hold = self::read( $product_id );
		if ( ! self::release_ready( $hold, (string) get_post_meta( absint( $product_id ), 'mobo_sync_incomplete', true ) ) ) {
			return false;
		}
		self::release( $product_id, '' !== (string) $product_guid ? $product_guid : $hold['guid'], 'generation' );
		return true;
	}

	/** Release the hold: sellable again, report closed. Taints are kept. @return void */
	public static function release( $product_id, $product_guid, $why = '' ) {
		$product_id = absint( $product_id );
		delete_post_meta( $product_id, self::META );
		delete_post_meta( $product_id, self::DUE_META );
		delete_post_meta( $product_id, self::LEDGER_META );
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
			Mobo_Core_Logger::warning( 'Attribute hold released by a clean Source delivery.', array( 'productId' => $product_id, 'by' => (string) $why ) );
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

	/* =============================================================== cron */

	/**
	 * Bounded cron sweep: completes pending releases and sends due rechecks (full
	 * snapshot requests with backoff). Also schedules holds from older builds.
	 *
	 * @param int $limit Products per run.
	 * @return array {checked, requested, released}
	 */
	public static function sweep( $limit = self::SWEEP_LIMIT ) {
		global $wpdb;
		$out = array( 'checked' => 0, 'requested' => 0, 'released' => 0 );
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return $out;
		}
		$limit = max( 1, min( 100, absint( $limit ) ) );
		$now   = time();
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST(meta_value AS UNSIGNED) <= %d ORDER BY CAST(meta_value AS UNSIGNED) ASC LIMIT %d",
				self::DUE_META,
				$now,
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
		foreach ( array_values( array_unique( array_map( 'absint', $ids ) ) ) as $product_id ) {
			if ( $product_id <= 0 ) {
				continue;
			}
			$out['checked']++;
			$hold = self::read( $product_id );
			if ( null === $hold ) {
				delete_post_meta( $product_id, self::DUE_META );
				continue;
			}
			if ( self::maybe_release( $product_id, $hold['guid'] ) ) {
				$out['released']++;
				continue;
			}
			if ( absint( $hold['recheckDueAt'] ) > time() ) {
				continue; /* rescheduled by read() (older format) */
			}
			if ( self::request_recheck( $product_id, $hold ) ) {
				$out['requested']++;
			}
		}
		return $out;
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
			self::write( $product_id, self::after_request( $hold, $now ) );
			return false;
		}
		$hold['guid'] = $guid;
		Mobo_Core_Revision_Recovery::request_full_snapshot( $guid, absint( $product_id ), 'attribute_hold_recheck', absint( $hold['lastProblemRevision'] ), true, 60 );
		self::write( $product_id, self::after_request( $hold, $now ) );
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
