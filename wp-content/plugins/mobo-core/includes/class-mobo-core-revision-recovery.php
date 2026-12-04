<?php
/**
 * Product Revision recovery (batch A, 2026-11-22).
 *
 * The ordering watermarks (_mobo_product/variant_seen/applied_revision and the
 * Custom Storage fence) protect a product from an old event, but they must never
 * freeze a product for good. This class holds the rules that keep them honest:
 *
 * - An authoritative snapshot always applies, even when its revision is lower than
 *   (or equal to, with different content) the site watermark, and resets the
 *   watermarks. Authoritative = the Backend marked the delivery "authoritative"
 *   (answer to needFullSnapshot, money-contract resend, admin resync), the site is
 *   inside an admin Manual Sync / Repair / product resync, or a full snapshot
 *   arrives while this site has an open full-snapshot request for that product.
 * - A revision far below the watermark is a Backend reset: applied and reported.
 * - Every other stale skip is recorded (health report) and asks the Backend for
 *   one authoritative full snapshot of that product.
 * - Terminal failures of ProductUpdated / UpdateVariant ask for a full snapshot.
 * - R1: a new product still "awaiting Variants" after 30 minutes asks for a full
 *   snapshot (it stays blocked: money-safe) and is listed for the admin.
 *
 * Pure helpers are public static so they can be unit tested without WordPress.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Revision_Recovery {

	/** Open full-snapshot requests, reported as needFullSnapshotProducts. */
	const REQUESTS_OPTION = 'mobo_core_delta_full_snapshot_requests';
	/** Stale-skip / reset / applied bookkeeping per product (bounded). */
	const RECORDS_OPTION = 'mobo_core_revision_recovery';
	const MAX_ROWS = 200;
	/* The request map is the durable per-product "full snapshot needed" flag: not
	 * capped like the bookkeeping rows, only pruned when answered or very old. */
	const MAX_REQUESTS = 5000;
	/** At most this many open requests per health report (Backend list limit). */
	const MAX_REPORTED_REQUESTS = 1000;
	/** Absence (empty Variant probe) needs a confirming read at least this much later.
	 * G4: one hour, from a separate delivery: the plugin's own snapshot request is
	 * answered within minutes and must not confirm its own trigger. */
	const ABSENCE_CONFIRM_AFTER = 3600;

	/**
	 * 10.34.79 (owner decision): the Variable -> Simple conversion confirmation.
	 * The Source's switch arrives as an empty attribute set on a Variable product
	 * with live variations (absence kind "attributes"); it still needs a separate,
	 * later delivery, but only 15 minutes later. The other kinds (empty variant
	 * list, simple variant, variants_partial) keep ABSENCE_CONFIRM_AFTER: dropped
	 * variations wait on the absence sale hold, off sale with their data kept.
	 */
	const CONVERSION_CONFIRM_AFTER = 900;
	/** G4: more than this share of a product's live variations missing in one read is held. */
	const PARTIAL_REMOVAL_RATIO = 0.30;
	/** G4: at most this many variations retired per product per day (cumulative). */
	const DAILY_RETIRE_CAP = 25;
	const ABSENCE_OPTION = 'mobo_core_absence_confirmations';
	/** G6: pages of a snapshot that failed or did not complete, per product GUID. */
	const GAPS_OPTION = 'mobo_core_snapshot_page_gaps';
	/** A request stays "open" for the follow-up pages of the answer this long. */
	const ANSWER_GRACE = 1800;
	const REQUEST_TTL = 7 * DAY_IN_SECONDS;
	/** R1: a new product may wait this long for its Variant topology. */
	const AWAITING_TIMEOUT = 1800;
	/** #20: a re-ask renews the request `at` at most this often. */
	const RENEW_AFTER = 1800;
	/** Backend reset: incoming * RATIO <= watermark and watermark - incoming >= MIN_GAP. */
	const RESET_RATIO = 10;
	const RESET_MIN_GAP = 1000;

	/** @var int Nesting depth of admin authoritative scopes (Manual Sync, Repair, resync). */
	private static $admin_depth = 0;
	/** @var int Nesting depth of watermark-regression allowances. */
	private static $regression_depth = 0;

	/* ------------------------------------------------------------------ pure */

	/**
	 * Whether a revision far below the durable watermark means the Backend was
	 * reset/restored (its revision counter restarted) rather than a late event.
	 *
	 * @param int $incoming Incoming revision.
	 * @param int $watermark Durable site watermark.
	 * @return bool
	 */
	public static function looks_like_backend_reset( $incoming, $watermark ) {
		$incoming  = absint( $incoming );
		$watermark = absint( $watermark );
		if ( $incoming <= 0 || $watermark <= $incoming ) {
			return false;
		}
		return ( $incoming * self::RESET_RATIO ) <= $watermark && ( $watermark - $incoming ) >= self::RESET_MIN_GAP;
	}

	/**
	 * Whether a payload (any wrapper level) carries the Backend "authoritative" flag.
	 *
	 * @param mixed $payload Payload or envelope.
	 * @return bool
	 */
	public static function payload_flagged_authoritative( $payload ) {
		if ( ! is_array( $payload ) ) {
			return false;
		}
		foreach ( array( 'authoritative', 'Authoritative', '_moboAuthoritative' ) as $key ) {
			if ( array_key_exists( $key, $payload ) && self::truthy( $payload[ $key ] ) ) {
				return true;
			}
		}
		$data = isset( $payload['data'] ) ? $payload['data'] : null;
		if ( is_array( $data ) && ! self::is_list( $data ) ) {
			foreach ( array( 'authoritative', '_moboAuthoritative' ) as $key ) {
				if ( array_key_exists( $key, $data ) && self::truthy( $data[ $key ] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a payload is a full snapshot (not a product-delta-v1 partial payload).
	 *
	 * @param mixed $payload Payload.
	 * @return bool
	 */
	public static function is_full_snapshot( $payload ) {
		if ( ! is_array( $payload ) ) {
			return false;
		}
		if ( class_exists( 'Mobo_Core_Product_Delta' ) ) {
			return ! Mobo_Core_Product_Delta::is_delta( $payload );
		}
		return ! ( isset( $payload['delta'] ) && self::truthy( $payload['delta'] ) );
	}

	/**
	 * Pure decision for one ordering fence.
	 *
	 * @param int  $incoming Incoming revision (0 = none).
	 * @param int  $watermark Durable watermark.
	 * @param bool $authoritative Authoritative delivery.
	 * @param bool $full_snapshot Full snapshot (not a delta).
	 * @return string apply|stale|reset
	 */
	public static function decide( $incoming, $watermark, $authoritative, $full_snapshot ) {
		$incoming  = absint( $incoming );
		$watermark = absint( $watermark );
		if ( $incoming <= 0 || $watermark <= $incoming ) {
			return 'apply';
		}
		if ( $authoritative ) {
			return 'apply';
		}
		if ( $full_snapshot && self::looks_like_backend_reset( $incoming, $watermark ) ) {
			return 'reset';
		}
		return 'stale';
	}

	/* ---------------------------------------------------------------- scopes */

	/** Enter an admin authoritative scope (Manual Sync / Repair / product resync). */
	public static function begin_admin_scope() {
		self::$admin_depth++;
		self::$regression_depth++;
	}

	/** Leave an admin authoritative scope. */
	public static function end_admin_scope() {
		self::$admin_depth      = max( 0, self::$admin_depth - 1 );
		self::$regression_depth = max( 0, self::$regression_depth - 1 );
	}

	/** @return bool */
	public static function in_admin_scope() {
		return self::$admin_depth > 0;
	}

	/** Allow the durable watermark fences to move down (authoritative apply). */
	public static function allow_regression() {
		self::$regression_depth++;
	}

	/** End one regression allowance. */
	public static function end_regression() {
		self::$regression_depth = max( 0, self::$regression_depth - 1 );
	}

	/** @return bool */
	public static function regression_allowed() {
		return self::$regression_depth > 0;
	}

	/**
	 * Whether this delivery must be applied as authoritative for the product.
	 *
	 * @param array  $payload Payload.
	 * @param string $guid Product GUID.
	 * @return bool
	 */
	public static function is_authoritative( $payload, $guid = '', $incoming = null, $watermark = null ) {
		if ( self::in_admin_scope() || self::payload_flagged_authoritative( $payload ) ) {
			return true; /* Backend-flagged (incl. a genuine Backend reset) or admin */
		}
		/* H3: an unflagged full snapshot answering an open request is authoritative
		 * only when it is not older than what this site already applied; no grace
		 * window after the answer. Without a known revision it is not. */
		if ( null === $incoming || '' === (string) $guid || ! self::is_full_snapshot( $payload ) || ! self::has_unanswered_request( $guid ) ) {
			return false;
		}
		return self::unflagged_answer_authoritative( $incoming, $watermark );
	}

	/** H3 (pure): an unflagged answer never moves a watermark down. @return bool */
	public static function unflagged_answer_authoritative( $incoming, $watermark ) {
		return absint( $watermark ) <= absint( $incoming );
	}

	/** H3: an open request that was not answered yet (no grace window). @return bool */
	public static function has_unanswered_request( $guid ) {
		$guid     = sanitize_text_field( (string) $guid );
		$requests = '' === $guid ? array() : self::requests();
		return isset( $requests[ $guid ] ) && is_array( $requests[ $guid ] ) && self::request_is_reportable( $requests[ $guid ], time() );
	}

	/* -------------------------------------------------------------- requests */

	/**
	 * Ask the Backend for one authoritative full snapshot of a product (reported as
	 * needFullSnapshotProducts until it is answered).
	 *
	 * An open, unanswered request keeps its `at` (the Backend dedupes by it); the
	 * reason is updated and the requested revision only grows.
	 *
	 * @param string $guid Product GUID.
	 * @param int    $product_id Local product ID (optional).
	 * @param string $reason Short reason key.
	 * @param int    $revision Revision the answer must reach (0 = any full snapshot).
	 * @return bool
	 */
	public static function request_full_snapshot( $guid, $product_id = 0, $reason = '', $revision = 0, $renew = false, $renew_after = self::RENEW_AFTER ) {
		$guid = sanitize_text_field( (string) $guid );
		if ( '' === $guid ) {
			return false;
		}
		$reason   = sanitize_key( (string) $reason );
		$revision = absint( $revision );
		$stored   = self::mutate_option(
			self::REQUESTS_OPTION,
			function ( $requests ) use ( $guid, $reason, $revision, $renew, $renew_after ) {
				$requests[ $guid ] = self::merge_request( isset( $requests[ $guid ] ) ? $requests[ $guid ] : null, $reason, $revision, time(), $renew, $renew_after );
				if ( count( $requests ) > self::MAX_REQUESTS ) {
					$requests = self::prune_requests( $requests, time(), self::MAX_REQUESTS );
				}
				return $requests;
			}
		);
		if ( ! $stored ) {
			$current = self::requests();
			$stored  = isset( $current[ $guid ] );
		}
		if ( absint( $product_id ) > 0 && class_exists( 'Mobo_Core_Sync_Health' ) && method_exists( 'Mobo_Core_Sync_Health', 'mark_behind' ) ) {
			Mobo_Core_Sync_Health::mark_behind( $guid, absint( $product_id ) );
		}
		return (bool) $stored;
	}

	/**
	 * #13: request full snapshots for many products with ONE locked write of the
	 * request map (never truncates it).
	 *
	 * @param array  $guids  Product GUIDs.
	 * @param string $reason Reason.
	 * @return bool
	 */
	public static function request_full_snapshots( $guids, $reason ) {
		$guids  = array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', (array) $guids ) ) ) );
		$reason = sanitize_key( (string) $reason );
		if ( empty( $guids ) ) {
			return true;
		}
		return self::mutate_option(
			self::REQUESTS_OPTION,
			function ( $requests ) use ( $guids, $reason ) {
				$now = time();
				foreach ( $guids as $guid ) {
					$requests[ $guid ] = self::merge_request( isset( $requests[ $guid ] ) ? $requests[ $guid ] : null, $reason, 0, $now );
				}
				if ( count( $requests ) > self::MAX_REQUESTS ) {
					$requests = self::prune_requests( $requests, $now, self::MAX_REQUESTS );
				}
				return $requests;
			}
		);
	}

	/**
	 * Pure: new or updated request row.
	 *
	 * @param array|null $row Existing row.
	 * @param string     $reason Reason.
	 * @param int        $revision Requested revision.
	 * @param int        $now Now.
	 * @return array
	 */
	public static function merge_request( $row, $reason, $revision, $now, $renew = false, $renew_after = self::RENEW_AFTER ) {
		if ( is_array( $row ) && self::request_is_reportable( $row, $now ) ) {
			$row['reason']   = $reason;
			$row['revision'] = max( absint( isset( $row['revision'] ) ? $row['revision'] : 0 ), absint( $revision ) );
			/* #20: the Backend dedupes on (product, at). A re-ask (R1 timeout, failed
			 * authoritative answer) needs a NEW `at`; at most every RENEW_AFTER. */
			/* The attribute-hold recheck paces itself (backoff, daily cap) and passes a
			 * shorter $renew_after so a merchant's fix is re-asked within minutes. */
			if ( $renew && absint( $now ) - absint( $row['at'] ) >= max( 60, absint( $renew_after ) ) ) {
				$history        = isset( $row['history'] ) && is_array( $row['history'] ) ? $row['history'] : array();
				$history[]      = absint( $row['at'] );
				$row['history'] = array_slice( $history, -5 );
				$row['at']      = absint( $now );
			}
			return $row;
		}
		$fresh = array( 'at' => absint( $now ), 'reason' => $reason, 'revision' => absint( $revision ) );
		if ( is_array( $row ) && absint( isset( $row['at'] ) ? $row['at'] : 0 ) > 0 ) {
			$history          = isset( $row['history'] ) && is_array( $row['history'] ) ? $row['history'] : array();
			$history[]        = absint( $row['at'] );
			$fresh['history'] = array_slice( $history, -5 );
		}
		return $fresh;
	}

	/**
	 * Pure: drop answered rows after the grace period and rows older than the TTL;
	 * above $max keep the newest.
	 *
	 * @param array $requests Requests.
	 * @param int   $now Now.
	 * @param int   $max Max rows.
	 * @return array
	 */
	public static function prune_requests( $requests, $now, $max = self::MAX_REQUESTS ) {
		foreach ( (array) $requests as $guid => $row ) {
			$at       = absint( is_array( $row ) && isset( $row['at'] ) ? $row['at'] : 0 );
			$answered = absint( is_array( $row ) && isset( $row['answeredAt'] ) ? $row['answeredAt'] : 0 );
			if ( ! is_array( $row ) || $at <= 0 || $at < $now - self::REQUEST_TTL || ( $answered >= $at && $now - $answered > self::ANSWER_GRACE ) ) {
				unset( $requests[ $guid ] );
			}
		}
		if ( count( $requests ) > $max ) {
			uasort(
				$requests,
				function ( $a, $b ) {
					return absint( $a['at'] ) <=> absint( $b['at'] );
				}
			);
			$requests = array_slice( $requests, -$max, null, true );
		}
		return $requests;
	}

	/**
	 * Pure: whether an applied revision covers a request row.
	 *
	 * @param array $row Request row.
	 * @param int   $revision Applied revision.
	 * @return bool
	 */
	public static function request_covered( $row, $revision ) {
		$wanted = absint( is_array( $row ) && isset( $row['revision'] ) ? $row['revision'] : 0 );
		return 0 === $wanted || absint( $revision ) >= $wanted;
	}

	/**
	 * A complete ordinary (non-authoritative) full snapshot at a revision that
	 * covers an open request answers it too.
	 *
	 * @param string $guid Product GUID.
	 * @param int    $revision Applied revision.
	 * @return bool Answered.
	 */
	public static function answer_if_covered( $guid, $revision ) {
		$guid     = sanitize_text_field( (string) $guid );
		$requests = self::requests();
		if ( '' === $guid || ! isset( $requests[ $guid ] ) || ! self::request_is_reportable( $requests[ $guid ], time() ) ) {
			return false;
		}
		$wanted = absint( isset( $requests[ $guid ]['revision'] ) ? $requests[ $guid ]['revision'] : 0 );
		if ( $wanted <= 0 || absint( $revision ) < $wanted ) {
			return false;
		}
		self::mark_answered( $guid );
		if ( class_exists( 'Mobo_Core_Problem_Wiring' ) ) {
			Mobo_Core_Problem_Wiring::product_recovered( $guid, self::product_id_by_guid( $guid ) );
		}
		return true;
	}

	/**
	 * Whether a full snapshot was requested for this product and is not answered
	 * yet (or was answered a moment ago, so the remaining pages of the answer are
	 * treated the same way).
	 *
	 * @param string $guid Product GUID.
	 * @return bool
	 */
	public static function has_open_request( $guid ) {
		$guid = sanitize_text_field( (string) $guid );
		if ( '' === $guid ) {
			return false;
		}
		$requests = self::requests();
		if ( ! isset( $requests[ $guid ] ) || ! is_array( $requests[ $guid ] ) ) {
			return false;
		}
		return self::request_is_open( $requests[ $guid ], time() );
	}

	/**
	 * Pure: request row state.
	 *
	 * @param array $row Request row.
	 * @param int   $now Now.
	 * @return bool
	 */
	public static function request_is_open( $row, $now ) {
		$at       = absint( isset( $row['at'] ) ? $row['at'] : 0 );
		$answered = absint( isset( $row['answeredAt'] ) ? $row['answeredAt'] : 0 );
		if ( $at <= 0 || $at < $now - self::REQUEST_TTL ) {
			return false;
		}
		return $answered < $at || ( $now - $answered ) <= self::ANSWER_GRACE;
	}

	/**
	 * Pure: whether a request row must still be reported to the Backend.
	 *
	 * @param array $row Request row.
	 * @param int   $now Now.
	 * @return bool
	 */
	public static function request_is_reportable( $row, $now ) {
		$at       = absint( is_array( $row ) && isset( $row['at'] ) ? $row['at'] : 0 );
		$answered = absint( is_array( $row ) && isset( $row['answeredAt'] ) ? $row['answeredAt'] : 0 );
		return $at > 0 && $at >= $now - self::REQUEST_TTL && $answered < $at;
	}

	/**
	 * Attribute hold: mark an open request answered when it is still the given
	 * reason (the hold it was asked for was released).
	 *
	 * @param string $guid   Product GUID.
	 * @param string $reason Reason the request must still carry.
	 * @return bool Answered now.
	 */
	public static function answer_open_request( $guid, $reason ) {
		$guid     = sanitize_text_field( (string) $guid );
		$requests = self::requests();
		if ( '' === $guid || ! isset( $requests[ $guid ] ) || ! is_array( $requests[ $guid ] ) || ! self::request_is_reportable( $requests[ $guid ], time() )
			|| sanitize_key( (string) $reason ) !== (string) ( isset( $requests[ $guid ]['reason'] ) ? $requests[ $guid ]['reason'] : '' ) ) {
			return false;
		}
		self::mark_answered( $guid );
		return true;
	}

	/** Lower: mark one request answered under the option lock. @return void */
	private static function mark_answered( $guid ) {
		self::mutate_option(
			self::REQUESTS_OPTION,
			function ( $requests ) use ( $guid ) {
				if ( isset( $requests[ $guid ] ) && is_array( $requests[ $guid ] ) ) {
					$requests[ $guid ]['answeredAt'] = time();
				}
				return $requests;
			}
		);
	}

	/** @return array */
	public static function requests() {
		$requests = class_exists( 'Mobo_Core_Settings' ) ? Mobo_Core_Settings::get( self::REQUESTS_OPTION, array() ) : get_option( self::REQUESTS_OPTION, array() );
		return is_array( $requests ) ? $requests : array();
	}

	/* --------------------------------------------------------------- records */

	/**
	 * A stale event was skipped: remember it (health) and ask for a full snapshot.
	 *
	 * @param string $guid Product GUID.
	 * @param int    $product_id Local product ID.
	 * @param string $scope product|variant|enqueue.
	 * @param int    $incoming Incoming revision.
	 * @param int    $watermark Durable watermark.
	 * @param string $reason Reason key.
	 * @return void
	 */
	public static function record_stale_skip( $guid, $product_id, $scope, $incoming, $watermark, $reason = 'stale_revision' ) {
		$guid = sanitize_text_field( (string) $guid );
		if ( '' === $guid ) {
			return;
		}
		self::update_record(
			$guid,
			function ( $row ) use ( $product_id, $scope, $incoming, $watermark, $reason ) {
				$row['productId']     = absint( $product_id ) > 0 ? absint( $product_id ) : absint( isset( $row['productId'] ) ? $row['productId'] : 0 );
				$row['staleSkips']    = absint( isset( $row['staleSkips'] ) ? $row['staleSkips'] : 0 ) + 1;
				$row['lastIncoming']  = absint( $incoming );
				$row['watermark']     = absint( $watermark );
				$row['lastScope']     = sanitize_key( (string) $scope );
				$row['lastReason']    = sanitize_key( (string) $reason );
				$row['state']         = 'stale';
				return $row;
			},
			'staleSkipped'
		);
		/* H3: the answer must reach the newest revision already seen here. */
		self::request_full_snapshot( $guid, $product_id, 'stale_' . sanitize_key( (string) $scope ), max( absint( $incoming ), absint( $watermark ) ) );
	}

	/**
	 * A revision far below the watermark was applied as a Backend reset.
	 *
	 * @return void
	 */
	public static function record_backend_reset( $guid, $product_id, $incoming, $watermark ) {
		self::update_record(
			$guid,
			function ( $row ) use ( $product_id, $incoming, $watermark ) {
				$row['productId']    = absint( $product_id );
				$row['lastIncoming'] = absint( $incoming );
				$row['watermark']    = absint( $watermark );
				$row['lastReason']   = 'backend_reset';
				$row['state']        = 'reset';
				return $row;
			},
			'backendResets'
		);
	}

	/**
	 * An authoritative snapshot (part) was applied: remember the applied revision
	 * and, once the whole snapshot is applied ($answer: last variant page), mark
	 * the open request answered.
	 *
	 * @param string $guid Product GUID.
	 * @param int    $product_id Local product ID.
	 * @param int    $revision Applied revision.
	 * @param bool   $watermark_moved_down The watermark was reset downwards.
	 * @param bool   $answer The snapshot is complete (answers the request).
	 * @return void
	 */
	public static function record_authoritative_applied( $guid, $product_id, $revision, $watermark_moved_down = false, $answer = true ) {
		$guid = sanitize_text_field( (string) $guid );
		if ( '' === $guid ) {
			return;
		}
		$requests = self::requests();
		if ( $answer && isset( $requests[ $guid ] ) && is_array( $requests[ $guid ] ) && self::request_covered( $requests[ $guid ], $revision ) ) {
			self::mark_answered( $guid );
		}
		if ( $answer && class_exists( 'Mobo_Core_Problem_Wiring' ) ) {
			Mobo_Core_Problem_Wiring::product_recovered( $guid, $product_id );
		}
		$records = self::records();
		if ( ! $watermark_moved_down && ! isset( $records['products'][ $guid ] ) ) {
			return;
		}
		self::update_record(
			$guid,
			function ( $row ) use ( $product_id, $revision, $watermark_moved_down, $answer ) {
				$row['productId']       = absint( $product_id );
				$row['appliedRevision'] = absint( $revision );
				$row['state']           = $answer ? 'recovered' : 'recovering';
				if ( $watermark_moved_down ) {
					$row['watermarkReset'] = absint( isset( $row['watermarkReset'] ) ? $row['watermarkReset'] : 0 ) + 1;
				}
				return $row;
			},
			$watermark_moved_down ? 'watermarkResets' : ''
		);
	}

	/**
	 * A ProductUpdated / UpdateVariant event ended in a terminal failure.
	 *
	 * @return void
	 */
	public static function record_terminal_failure( $guid, $event_type, $message = '' ) {
		$guid = sanitize_text_field( (string) $guid );
		if ( '' === $guid ) {
			return;
		}
		$records = self::records();
		$row     = isset( $records['products'][ $guid ] ) && is_array( $records['products'][ $guid ] ) ? $records['products'][ $guid ] : array();
		$window  = absint( isset( $row['terminalWindowAt'] ) ? $row['terminalWindowAt'] : 0 );
		$count   = absint( isset( $row['terminalRequests'] ) ? $row['terminalRequests'] : 0 );
		if ( time() - $window > DAY_IN_SECONDS ) {
			$window = time();
			$count  = 0;
		}
		$count++;
		$reason = 'terminal_' . sanitize_key( strtolower( (string) $event_type ) );
		self::update_record(
			$guid,
			function ( $row ) use ( $window, $count, $reason ) {
				$row['terminalWindowAt'] = $window;
				$row['terminalRequests'] = $count;
				$row['lastReason']       = $reason;
				if ( empty( $row['state'] ) || 'recovered' === $row['state'] ) {
					$row['state'] = 'failed';
				}
				return $row;
			},
			'terminalFailures'
		);
		/* A product that keeps failing must not trigger an endless resend loop. */
		if ( self::terminal_request_allowed( $count ) ) {
			self::request_full_snapshot( $guid, 0, $reason, 0, true ); /* #20: re-ask after a failed answer */
		}
	}

	/** Pure: full-snapshot requests caused by terminal failures per product per day. */
	public static function terminal_request_allowed( $count_in_window ) {
		return absint( $count_in_window ) <= 3;
	}

	/**
	 * Open requests to report now: every unanswered request younger than 24 hours.
	 * The health endpoint serves a cached (stale-while-revalidate) snapshot that a
	 * busy site may refresh only every several minutes, so a request stays in every
	 * report until an authoritative snapshot answers it. The Backend does not
	 * resend while its last authoritative resend is recent (cooldown), so a stale
	 * snapshot cannot cause a resend loop. Nothing is written per report; old rows
	 * are pruned.
	 *
	 * @param int $now Now.
	 * @return array
	 */
	public static function requests_for_report( $now ) {
		$now      = absint( $now );
		$all      = self::requests();
		$requests = self::prune_requests( $all, $now, self::MAX_REQUESTS );
		if ( count( $requests ) !== count( $all ) ) {
			self::mutate_option(
				self::REQUESTS_OPTION,
				function ( $current ) use ( $now ) {
					return self::prune_requests( $current, $now, self::MAX_REQUESTS );
				}
			);
		}
		$out = array();
		foreach ( $requests as $guid => $row ) {
			if ( ! self::request_due_for_report( $row, $now ) ) {
				continue;
			}
			$out[] = array(
				'productGuid' => (string) $guid,
				'reason'      => isset( $row['reason'] ) ? (string) $row['reason'] : '',
				'at'          => gmdate( 'c', absint( $row['at'] ) ),
				'revision'    => absint( isset( $row['revision'] ) ? $row['revision'] : 0 ),
			);
		}
		/* Oldest first: a request that waits longest is never starved by the limit. */
		usort(
			$out,
			function ( $a, $b ) {
				return strcmp( $a['at'], $b['at'] );
			}
		);
		return array_slice( $out, 0, self::MAX_REPORTED_REQUESTS );
	}

	/** Number of open (unanswered) full-snapshot requests: products not converged. */
	public static function open_request_count() {
		$count = 0;
		$now   = time();
		foreach ( self::requests() as $row ) {
			if ( self::request_is_reportable( $row, $now ) ) {
				$count++;
			}
		}
		return $count;
	}

	/* ------------------------------------------------------ absence (A2-1) */

	/**
	 * A2-1: an empty/unknown Variant probe never finalizes, zeroes or clears a
	 * product by itself. The first empty read is recorded; only a second empty
	 * read at least ABSENCE_CONFIRM_AFTER later (within the request TTL) confirms.
	 *
	 * @param string $guid Product GUID.
	 * @param string $kind Absence kind (simple_variant, variants, attributes).
	 * @return bool Confirmed.
	 */
	public static function absence_confirmed( $guid, $kind, $delivery = '', $signature = '' ) {
		$guid = sanitize_text_field( (string) $guid );
		if ( '' === $guid ) {
			return false;
		}
		$wait      = self::confirm_after( $kind );
		/* 10.34.79: the Variable -> Simple switch needs two IDENTIFIED deliveries. */
		$strict    = 'attributes' === sanitize_key( (string) $kind );
		$key       = sanitize_key( (string) $kind ) . ':' . $guid;
		$delivery  = sanitize_text_field( (string) $delivery );
		$signature = sanitize_text_field( (string) $signature );
		$confirmed = false;
		$decision  = 'first';
		self::mutate_option(
			self::ABSENCE_OPTION,
			function ( $rows ) use ( $key, $delivery, $signature, $wait, $strict, &$confirmed, &$decision ) {
				$now      = time();
				$row      = isset( $rows[ $key ] ) ? $rows[ $key ] : null;
				$decision = self::absence_decision( $row, $now, $delivery, $signature, $wait, $strict );
				if ( 'confirmed' === $decision ) {
					$confirmed = true;
					return $rows;
				}
				$rows[ $key ] = 'first' === $decision
					? array( 'first' => $now, 'last' => $now, 'delivery' => $delivery, 'sig' => $signature )
					: array_merge( $row, array( 'last' => $now ) );
				if ( count( $rows ) > 2000 ) {
					$rows = array_slice( $rows, -2000, null, true );
				}
				return $rows;
			}
		);
		if ( $confirmed ) {
			/* Confirmed: the caller now applies the absence; it is no longer a hold. */
			if ( class_exists( 'Mobo_Core_Problem_Wiring' ) ) {
				Mobo_Core_Problem_Wiring::absence_cleared( $guid );
			}
			return true;
		}
		if ( class_exists( 'Mobo_Core_Problem_Wiring' ) ) {
			Mobo_Core_Problem_Wiring::absence_held( $guid, $kind );
		}
		return false;
	}

	/**
	 * Pure: first|waiting|confirmed for one absence row.
	 *
	 * @param array|null $row Row.
	 * @param int        $now Now.
	 * @return string
	 */
	public static function absence_decision( $row, $now, $delivery = '', $signature = '', $wait = self::ABSENCE_CONFIRM_AFTER, $strict = false ) {
		if ( ! is_array( $row ) || empty( $row['first'] ) ) {
			return 'first';
		}
		$first = absint( $row['first'] );
		$last  = absint( isset( $row['last'] ) ? $row['last'] : $first );
		if ( $now - $last > self::REQUEST_TTL ) {
			return 'first';
		}
		/* G4: a different missing set is a new observation, not a confirmation. */
		$stored_sig = isset( $row['sig'] ) ? (string) $row['sig'] : '';
		if ( '' !== (string) $signature && $stored_sig !== (string) $signature ) {
			return 'first';
		}
		/* Strict (the Variable -> Simple switch): a delivery without an id may start
		 * the wait but never confirms; a wait started without an id restarts with
		 * the first identified delivery, so two distinct identified deliveries at
		 * least $wait apart are always required. */
		if ( $strict ) {
			if ( '' === (string) $delivery ) {
				return 'waiting';
			}
			if ( '' === ( isset( $row['delivery'] ) ? (string) $row['delivery'] : '' ) ) {
				return 'first';
			}
		}
		if ( ( $now - $first ) < max( 1, absint( $wait ) ) ) {
			return 'waiting';
		}
		/* G4: the confirming read must be a separate delivery. */
		$first_delivery = isset( $row['delivery'] ) ? (string) $row['delivery'] : '';
		if ( '' !== (string) $delivery && '' !== $first_delivery && $first_delivery === (string) $delivery ) {
			return 'waiting';
		}
		return 'confirmed';
	}

	/**
	 * Pure: the confirmation wait of one absence kind (seconds).
	 *
	 * @param string $kind Absence kind.
	 * @return int
	 */
	public static function confirm_after( $kind ) {
		return 'attributes' === sanitize_key( (string) $kind ) ? self::CONVERSION_CONFIRM_AFTER : self::ABSENCE_CONFIRM_AFTER;
	}

	/**
	 * G4 (pure): whether a read that misses $missing of $live owned variations must
	 * be held for confirmation instead of retiring them.
	 *
	 * @param int   $live Owned live variations.
	 * @param int   $missing Owned variations absent from the snapshot.
	 * @param float $ratio Threshold.
	 * @return bool
	 */
	public static function partial_removal_needs_confirmation( $live, $missing, $ratio = self::PARTIAL_REMOVAL_RATIO ) {
		$live    = absint( $live );
		$missing = absint( $missing );
		if ( $missing <= 0 || $live <= 0 ) {
			return false;
		}
		return ( $missing / $live ) > (float) $ratio;
	}

	/**
	 * G4 (pure): retirements still allowed today for one product.
	 *
	 * @param mixed  $stored Stored '{day}:{count}' value.
	 * @param string $today Y-m-d.
	 * @param int    $cap Daily cap.
	 * @return int
	 */
	public static function daily_retire_remaining( $stored, $today, $cap = self::DAILY_RETIRE_CAP ) {
		$parts = explode( ':', (string) $stored );
		$used  = ( 2 === count( $parts ) && $parts[0] === (string) $today ) ? absint( $parts[1] ) : 0;
		return max( 0, absint( $cap ) - $used );
	}

	/** G4: remaining daily retire budget of a product. @return int */
	public static function retire_budget( $product_id ) {
		$cap = (int) ( function_exists( 'apply_filters' ) ? apply_filters( 'mobo_core_missing_variants_daily_cap', self::DAILY_RETIRE_CAP ) : self::DAILY_RETIRE_CAP );
		return self::daily_retire_remaining( get_post_meta( absint( $product_id ), '_mobo_variants_retired_day', true ), gmdate( 'Y-m-d' ), max( 1, $cap ) );
	}

	/** G4: count retirements against the daily cap. @return void */
	public static function record_retired( $product_id, $count ) {
		$count = absint( $count );
		if ( $count <= 0 ) {
			return;
		}
		$today = gmdate( 'Y-m-d' );
		$parts = explode( ':', (string) get_post_meta( absint( $product_id ), '_mobo_variants_retired_day', true ) );
		$used  = ( 2 === count( $parts ) && $parts[0] === $today ) ? absint( $parts[1] ) : 0;
		update_post_meta( absint( $product_id ), '_mobo_variants_retired_day', $today . ':' . ( $used + $count ) );
	}

	/**
	 * Lower: whole-option read-modify-write under a short lock so two workers
	 * cannot lose each other's request/absence/record rows. Falls back to a plain
	 * write only when locking is unavailable.
	 *
	 * @param string   $option Option name.
	 * @param callable $mutate fn(array $rows): array.
	 * @return bool
	 */
	public static function mutate_option( $option, $mutate ) {
		$token = false;
		if ( class_exists( 'Mobo_Core_Lock' ) ) {
			for ( $i = 0; $i < 20 && false === $token; $i++ ) {
				$token = Mobo_Core_Lock::acquire( 'revrec_' . md5( (string) $option ), 10 );
				if ( false === $token ) {
					usleep( 50000 );
				}
			}
		}
		try {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $option, 'options' );
				/* Audit3 #2: these options are not autoloaded; dropping `alloptions`
				 * made every storefront request on a persistent object cache reload
				 * all autoloaded options during a full resend. Only an option that is
				 * still autoloaded (legacy row) needs the alloptions entry refreshed. */
				$alloptions = function_exists( 'wp_load_alloptions' ) ? wp_load_alloptions() : array();
				if ( is_array( $alloptions ) && array_key_exists( $option, $alloptions ) ) {
					wp_cache_delete( 'alloptions', 'options' );
				}
			}
			$plain = in_array( $option, array( self::ABSENCE_OPTION, self::GAPS_OPTION ), true );
			$rows  = $plain ? get_option( $option, array() ) : ( class_exists( 'Mobo_Core_Settings' ) ? Mobo_Core_Settings::get( $option, array() ) : get_option( $option, array() ) );
			$rows = is_array( $rows ) ? $rows : array();
			$new  = call_user_func( $mutate, $rows );
			if ( ! is_array( $new ) || $new === $rows ) {
				return true;
			}
			return $plain ? (bool) update_option( $option, $new, false ) : self::store( $option, $new );
		} finally {
			if ( false !== $token && class_exists( 'Mobo_Core_Lock' ) ) {
				Mobo_Core_Lock::release( 'revrec_' . md5( (string) $option ), $token );
			}
		}
	}

	/**
	 * G6: record whether one page ($page: 'p' product part, 'v<n>' variant page)
	 * of snapshot $sync_id left a gap (failed, kept for retry, skipped, held). A
	 * later complete apply of the same page closes it again.
	 */
	public static function snapshot_gap( $guid, $sync_id, $page, $gap ) {
		$guid    = sanitize_text_field( (string) $guid );
		$sync_id = sanitize_text_field( (string) $sync_id );
		$page    = sanitize_key( (string) $page );
		if ( '' === $guid || '' === $sync_id || '' === $page ) {
			return;
		}
		if ( ! $gap ) {
			$rows = get_option( self::GAPS_OPTION, array() );
			if ( ! is_array( $rows ) || empty( $rows[ $guid ]['pages'][ $page ] ) ) {
				return; /* nothing to close: no write on the hot path */
			}
		}
		$now = time();
		self::mutate_option(
			self::GAPS_OPTION,
			function ( $rows ) use ( $guid, $sync_id, $page, $gap, $now ) {
				return self::snapshot_gap_update( $rows, $guid, $sync_id, $page, (bool) $gap, $now );
			}
		);
	}

	/** G6 (pure): new gap map after one page result. @return array */
	public static function snapshot_gap_update( $rows, $guid, $sync_id, $page, $gap, $now ) {
		$rows = is_array( $rows ) ? $rows : array();
		foreach ( $rows as $key => $row ) {
			if ( ! is_array( $row ) || absint( isset( $row['at'] ) ? $row['at'] : 0 ) < $now - 2 * DAY_IN_SECONDS ) {
				unset( $rows[ $key ] );
			}
		}
		$row = isset( $rows[ $guid ] ) && is_array( $rows[ $guid ] ) ? $rows[ $guid ] : array();
		if ( ! isset( $row['sync'] ) || (string) $row['sync'] !== (string) $sync_id ) {
			if ( ! $gap ) {
				return $rows; /* a gap of another (older) snapshot is irrelevant */
			}
			$row = array( 'sync' => (string) $sync_id, 'pages' => array() ); /* newest snapshot wins */
		}
		$pages = isset( $row['pages'] ) && is_array( $row['pages'] ) ? $row['pages'] : array();
		if ( $gap ) {
			$pages[ $page ] = $now;
		} else {
			unset( $pages[ $page ] );
		}
		if ( empty( $pages ) ) {
			unset( $rows[ $guid ] );
			return $rows;
		}
		$row['pages']   = $pages;
		$row['at']      = $now;
		$rows[ $guid ]  = $row;
		if ( count( $rows ) > self::MAX_REQUESTS ) {
			$rows = array_slice( $rows, -self::MAX_REQUESTS, null, true );
		}
		return $rows;
	}

	/** G6: whether any page of snapshot $sync_id of this product is still a gap. */
	public static function snapshot_has_gap( $guid, $sync_id ) {
		$guid = sanitize_text_field( (string) $guid );
		$rows = get_option( self::GAPS_OPTION, array() );
		return self::gap_open( is_array( $rows ) ? $rows : array(), $guid, sanitize_text_field( (string) $sync_id ) );
	}

	/** G6 (pure). @return bool */
	public static function gap_open( $rows, $guid, $sync_id ) {
		if ( '' === (string) $sync_id || ! isset( $rows[ $guid ] ) || ! is_array( $rows[ $guid ] ) ) {
			return false;
		}
		return (string) $sync_id === (string) ( isset( $rows[ $guid ]['sync'] ) ? $rows[ $guid ]['sync'] : '' ) && ! empty( $rows[ $guid ]['pages'] );
	}

	/** A non-empty read clears a pending absence. */
	public static function clear_absence( $guid, $kind ) {
		$key  = sanitize_key( (string) $kind ) . ':' . sanitize_text_field( (string) $guid );
		$rows = get_option( self::ABSENCE_OPTION, array() );
		if ( is_array( $rows ) && isset( $rows[ $key ] ) ) {
			self::mutate_option(
				self::ABSENCE_OPTION,
				function ( $rows ) use ( $key ) {
					unset( $rows[ $key ] );
					return $rows;
				}
			);
			if ( class_exists( 'Mobo_Core_Problem_Wiring' ) ) {
				Mobo_Core_Problem_Wiring::absence_cleared( $guid );
			}
		}
	}

	/* ------------------------------------------------- queue failures (1b) */

	/**
	 * 1b: called by the queue right after it committed a failure transition. When
	 * the row ended terminally (expired, final failure) and it is the newest row
	 * of its product: older pending rows of that product are superseded, the local
	 * product is marked incomplete (targeted convergence, checkout fence) and one
	 * authoritative full snapshot is requested so the current state is pulled.
	 *
	 * @param int $event_id Queue row ID.
	 * @return void
	 */
	public static function after_queue_failure( $event_id ) {
		global $wpdb;
		$event_id = absint( $event_id );
		if ( $event_id <= 0 || ! isset( $wpdb ) || ! class_exists( 'Mobo_Core_Sync_Event_Store' ) || ! Mobo_Core_Sync_Event_Store::table_exists() ) {
			return;
		}
		$table = Mobo_Core_Sync_Event_Store::table_name();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, connection_id, status, event_type, entity_type, entity_guid, last_error, payload_json FROM {$table} WHERE id = %d LIMIT 1", $event_id ), ARRAY_A );
		if ( is_array( $row ) && 'failed' === (string) $row['status'] && ! in_array( (string) $row['event_type'], array( 'ProductUpdated', 'UpdateVariant' ), true ) ) {
			/* #97a: other event types give up silently no more. */
			if ( class_exists( 'Mobo_Core_Problem_Wiring' ) ) {
				Mobo_Core_Problem_Wiring::event_failed( (string) $row['event_type'], (string) $row['entity_guid'], $event_id, (string) $row['last_error'] );
			}
			return;
		}
		if ( ! is_array( $row ) || 'failed' !== (string) $row['status'] || ! in_array( (string) $row['event_type'], array( 'ProductUpdated', 'UpdateVariant' ), true ) ) {
			return;
		}
		$guid = self::queue_row_product_guid( $row );
		if ( '' === $guid ) {
			return;
		}
		$connection = absint( $row['connection_id'] );
		$newer      = absint(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE connection_id = %d AND id > %d AND status IN ('pending','processing') AND event_type IN ('ProductUpdated','UpdateVariant') AND (entity_guid = %s OR payload_json LIKE %s)",
					$connection,
					$event_id,
					$guid,
					'%' . $wpdb->esc_like( '"productId":"' . $guid . '"' ) . '%'
				)
			)
		);
		$same_snapshot_only = false;
		if ( $newer > 0 ) {
			/* G6: a newer row that is only another page of the SAME snapshot (same
			 * syncId) will not repair the failed page: still mark, request and report,
			 * but leave the other pages of that snapshot alone. */
			$failed_sync = self::payload_sync_id( (string) $row['payload_json'] );
			$newer_syncs = '' === $failed_sync ? array() : $wpdb->get_col(
				$wpdb->prepare(
					"SELECT payload_json FROM {$table} WHERE connection_id = %d AND id > %d AND status IN ('pending','processing') AND event_type IN ('ProductUpdated','UpdateVariant') AND (entity_guid = %s OR payload_json LIKE %s) LIMIT 50",
					$connection,
					$event_id,
					$guid,
					'%' . $wpdb->esc_like( '"productId":"' . $guid . '"' ) . '%'
				)
			);
			$same_snapshot_only = '' !== $failed_sync && is_array( $newer_syncs ) && count( $newer_syncs ) === $newer
				&& self::all_same_snapshot( $failed_sync, array_map( array( __CLASS__, 'payload_sync_id' ), $newer_syncs ) );
			if ( ! $same_snapshot_only ) {
				return; /* a newer delivery of this product is still on its way */
			}
		}
		if ( $same_snapshot_only ) {
			$failed_payload = json_decode( (string) $row['payload_json'], true );
			$failed_page    = 'UpdateVariant' === (string) $row['event_type'] ? 'v' . max( 1, absint( is_array( $failed_payload ) && isset( $failed_payload['pageNumber'] ) ? $failed_payload['pageNumber'] : 1 ) ) : 'p';
			self::snapshot_gap( $guid, $failed_sync, $failed_page, true );
			$product_id = self::product_id_by_guid( $guid );
			if ( $product_id > 0 ) {
				update_post_meta( $product_id, 'mobo_sync_incomplete', '1' );
			}
			self::record_terminal_failure( $guid, (string) $row['event_type'], (string) $row['last_error'] );
			if ( class_exists( 'Mobo_Core_Problem_Wiring' ) ) {
				Mobo_Core_Problem_Wiring::terminal_webhook( $guid, $product_id, (string) $row['event_type'], (string) $row['last_error'] );
			}
			return;
		}
		$progress = wp_json_encode( array( 'deleteFile' => true, 'superseded' => true, 'reason' => 'superseded-by-terminal-newest', 'terminalEventId' => $event_id ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'done', locked_until = NULL, next_retry_at = NULL, progress_json = %s, updated_at = %s
				WHERE connection_id = %d AND id < %d AND status = 'pending' AND event_type IN ('ProductUpdated','UpdateVariant') AND (entity_guid = %s OR payload_json LIKE %s)",
				false === $progress ? '{"superseded":true}' : $progress,
				current_time( 'mysql', true ),
				$connection,
				$event_id,
				$guid,
				'%' . $wpdb->esc_like( '"productId":"' . $guid . '"' ) . '%'
			)
		);
		if ( is_callable( array( 'Mobo_Core_Sync_Event_Store', 'invalidate_summary_cache' ) ) ) {
			Mobo_Core_Sync_Event_Store::invalidate_summary_cache();
		}
		$product_id = self::product_id_by_guid( $guid );
		if ( $product_id > 0 ) {
			update_post_meta( $product_id, 'mobo_sync_incomplete', '1' );
			if ( class_exists( 'Mobo_Core_Product_Map' ) ) {
				$map = new Mobo_Core_Product_Map();
				if ( method_exists( $map, 'upsert_product' ) ) {
					$map->upsert_product( $guid, $product_id, (string) get_post_meta( $product_id, '_mobo_product_source_hash', true ), true );
				}
			}
		}
		self::record_terminal_failure( $guid, (string) $row['event_type'], (string) $row['last_error'] );
		if ( class_exists( 'Mobo_Core_Problem_Wiring' ) ) {
			Mobo_Core_Problem_Wiring::terminal_webhook( $guid, $product_id, (string) $row['event_type'], (string) $row['last_error'] );
		}
	}

	/** G6: syncId of a queued payload ('' when absent). @return string */
	public static function payload_sync_id( $payload_json ) {
		$payload = json_decode( (string) $payload_json, true );
		if ( ! is_array( $payload ) ) {
			return '';
		}
		foreach ( array( 'syncId', 'SyncId' ) as $key ) {
			if ( isset( $payload[ $key ] ) && is_scalar( $payload[ $key ] ) && '' !== (string) $payload[ $key ] ) {
				return sanitize_text_field( (string) $payload[ $key ] );
			}
		}
		return '';
	}

	/** G6 (pure): every newer row belongs to the same snapshot (syncId). @return bool */
	public static function all_same_snapshot( $sync_id, $others ) {
		$sync_id = (string) $sync_id;
		if ( '' === $sync_id || empty( $others ) ) {
			return false;
		}
		foreach ( (array) $others as $other ) {
			if ( (string) $other !== $sync_id ) {
				return false;
			}
		}
		return true;
	}

	/** @return string Product GUID of a queue row. */
	private static function queue_row_product_guid( $row ) {
		if ( 'product' === (string) ( isset( $row['entity_type'] ) ? $row['entity_type'] : '' ) && '' !== (string) $row['entity_guid'] ) {
			return sanitize_text_field( (string) $row['entity_guid'] );
		}
		$payload = json_decode( (string) ( isset( $row['payload_json'] ) ? $row['payload_json'] : '' ), true );
		if ( ! is_array( $payload ) ) {
			return '';
		}
		if ( ! empty( $payload['productId'] ) && is_scalar( $payload['productId'] ) ) {
			return sanitize_text_field( (string) $payload['productId'] );
		}
		$items = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
		$first = isset( $items[0] ) && is_array( $items[0] ) ? $items[0] : array();
		return ! empty( $first['productId'] ) && is_scalar( $first['productId'] ) ? sanitize_text_field( (string) $first['productId'] ) : '';
	}

	/**
	 * Pure: product GUID of a webhook payload (ProductUpdated snapshot page,
	 * UpdateVariant page or a flat body). '' when unknown.
	 *
	 * @param mixed $payload Decoded payload.
	 * @return string
	 */
	public static function payload_product_guid( $payload ) {
		if ( ! is_array( $payload ) ) {
			return '';
		}
		foreach ( array( $payload, isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array() ) as $level ) {
			if ( ! empty( $level['productId'] ) && is_scalar( $level['productId'] ) ) {
				return sanitize_text_field( (string) $level['productId'] );
			}
			$items = isset( $level['data'] ) && is_array( $level['data'] ) ? $level['data'] : array();
			if ( isset( $items[0] ) && is_array( $items[0] ) && ! empty( $items[0]['productId'] ) && is_scalar( $items[0]['productId'] ) ) {
				return sanitize_text_field( (string) $items[0]['productId'] );
			}
		}
		return '';
	}

	/** Pure: an open, unanswered request is reported. */
	public static function request_due_for_report( $row, $now ) {
		return self::request_is_reportable( $row, $now );
	}

	/** @return array */
	public static function records() {
		$records = class_exists( 'Mobo_Core_Settings' ) ? Mobo_Core_Settings::get( self::RECORDS_OPTION, array() ) : get_option( self::RECORDS_OPTION, array() );
		$records = is_array( $records ) ? $records : array();
		if ( ! isset( $records['totals'] ) || ! is_array( $records['totals'] ) ) {
			$records['totals'] = array();
		}
		if ( ! isset( $records['products'] ) || ! is_array( $records['products'] ) ) {
			$records['products'] = array();
		}
		return $records;
	}

	private static function update_record( $guid, $mutate, $total_key = '' ) {
		$guid = sanitize_text_field( (string) $guid );
		if ( '' === $guid ) {
			return;
		}
		self::mutate_option(
			self::RECORDS_OPTION,
			function ( $records ) use ( $guid, $mutate, $total_key ) {
				$records['totals']   = isset( $records['totals'] ) && is_array( $records['totals'] ) ? $records['totals'] : array();
				$records['products'] = isset( $records['products'] ) && is_array( $records['products'] ) ? $records['products'] : array();
				$row = isset( $records['products'][ $guid ] ) && is_array( $records['products'][ $guid ] ) ? $records['products'][ $guid ] : array( 'firstAt' => time() );
				$row = call_user_func( $mutate, $row );
				$row['lastAt'] = time();
				unset( $records['products'][ $guid ] );
				$records['products'][ $guid ] = $row;
				if ( count( $records['products'] ) > self::MAX_ROWS ) {
					$records['products'] = array_slice( $records['products'], -self::MAX_ROWS, null, true );
				}
				if ( '' !== $total_key ) {
					$records['totals'][ $total_key ] = absint( isset( $records['totals'][ $total_key ] ) ? $records['totals'][ $total_key ] : 0 ) + 1;
				}
				return $records;
			}
		);
	}

	private static function bump_total( $key ) {
		self::mutate_option(
			self::RECORDS_OPTION,
			function ( $records ) use ( $key ) {
				$records['totals'] = isset( $records['totals'] ) && is_array( $records['totals'] ) ? $records['totals'] : array();
				$records['totals'][ $key ] = absint( isset( $records['totals'][ $key ] ) ? $records['totals'][ $key ] : 0 ) + 1;
				return $records;
			}
		);
	}

	/* ------------------------------------------------------------ R1 timeout */

	/**
	 * Products created from a ProductUpdated that are still waiting for their
	 * Variant topology. They stay blocked from sale (money-safe).
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array{productId:int,guid:string,since:int}>
	 */
	public static function awaiting_variant_products( $limit = 100 ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! class_exists( 'Mobo_Core_Source_Visibility' ) ) {
			return array();
		}
		$key   = Mobo_Core_Source_Visibility::META_AWAITING_VARIANTS;
		$limit = max( 1, min( 500, absint( $limit ) ) );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = '1' LIMIT %d", $key, $limit ) );
		$ids   = is_array( $ids ) ? $ids : array();
		if ( class_exists( 'Mobo_Core_Storage_Schema' ) ) {
			$meta_table = Mobo_Core_Storage_Schema::table_name( 'entity_meta' );
			$exists     = $meta_table && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $meta_table ) ) === $meta_table;
			if ( $exists ) {
				$more = $wpdb->get_col( $wpdb->prepare( "SELECT woo_object_id FROM {$meta_table} WHERE meta_key = %s AND meta_value = '1' LIMIT %d", $key, $limit ) );
				$ids  = array_merge( $ids, is_array( $more ) ? $more : array() );
			}
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		$out = array();
		foreach ( array_slice( $ids, 0, $limit ) as $id ) {
			if ( '1' !== (string) get_post_meta( $id, $key, true ) ) {
				continue;
			}
			$post = get_post( $id );
			if ( ! $post || 'product' !== $post->post_type || 'trash' === $post->post_status ) {
				continue;
			}
			$out[] = array(
				'productId' => $id,
				'guid'      => self::product_guid( $id ),
				'since'     => self::awaiting_since( $id ),
			);
		}
		return $out;
	}

	/**
	 * When a product started waiting for its Variants. The post date is the Source
	 * publish date, so the plugin stores its own timestamp; products flagged by an
	 * older build get the moment this build first saw them.
	 *
	 * @param int $product_id Product ID.
	 * @return int
	 */
	private static function awaiting_since( $product_id ) {
		$key   = defined( 'Mobo_Core_Source_Visibility::META_AWAITING_VARIANTS_SINCE' ) ? Mobo_Core_Source_Visibility::META_AWAITING_VARIANTS_SINCE : '_mobo_awaiting_variants_since';
		$since = absint( get_post_meta( $product_id, $key, true ) );
		if ( $since > 0 ) {
			return $since;
		}
		$seen = get_option( 'mobo_core_awaiting_first_seen', array() );
		$seen = is_array( $seen ) ? $seen : array();
		if ( empty( $seen[ $product_id ] ) ) {
			$seen[ $product_id ] = time();
			if ( count( $seen ) > 500 ) {
				$seen = array_slice( $seen, -500, null, true );
			}
			update_option( 'mobo_core_awaiting_first_seen', $seen, false );
		}
		return absint( $seen[ $product_id ] );
	}

	/**
	 * Pure: which awaiting rows are past the timeout.
	 *
	 * @param array $rows Rows from awaiting_variant_products().
	 * @param int   $now Now.
	 * @param int   $timeout Timeout seconds.
	 * @return array
	 */
	public static function timed_out_awaiting( $rows, $now, $timeout = self::AWAITING_TIMEOUT ) {
		$out = array();
		foreach ( (array) $rows as $row ) {
			$since = absint( is_array( $row ) && isset( $row['since'] ) ? $row['since'] : 0 );
			if ( $since > 0 && ( $now - $since ) >= $timeout ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * R1 timeout sweep (cheap; runs with the health report): every product waiting
	 * for its Variants longer than 30 minutes asks the Backend for a full snapshot.
	 * The product stays blocked from sale; the admin can resync or release it.
	 *
	 * @return array Timed-out rows.
	 */
	/**
	 * #20 (pure): R1 timeout handling for one product.
	 * 'transition' = first timeout (ask + count + report), 'reask' = still stuck
	 * and the last ask is 30+ minutes old (ask again, new `at`), 'none' otherwise.
	 *
	 * @param array|null $request Existing request row.
	 * @param int        $now     Unix time.
	 * @return string
	 */
	public static function awaiting_reask_decision( $request, $now ) {
		$open = is_array( $request ) && self::request_is_reportable( $request, $now );
		if ( ! $open || 'awaiting_variants_timeout' !== (string) ( isset( $request['reason'] ) ? $request['reason'] : '' ) ) {
			return 'transition';
		}
		return ( $now - absint( $request['at'] ) ) >= self::AWAITING_TIMEOUT ? 'reask' : 'none';
	}

	public static function sweep_awaiting_variants() {
		$timed_out = self::timed_out_awaiting( self::awaiting_variant_products(), time() );
		$requests  = self::requests();
		foreach ( $timed_out as $row ) {
			$guid = (string) $row['guid'];
			if ( '' === $guid ) {
				continue;
			}
			$existing = isset( $requests[ $guid ] ) && is_array( $requests[ $guid ] ) ? $requests[ $guid ] : null;
			$decision = self::awaiting_reask_decision( $existing, time() );
			if ( 'none' === $decision ) {
				continue;
			}
			/* Re-ask at most every 30 minutes while it is still stuck, each time with
			 * a new `at` (#20) so the Backend does not dedupe it away. */
			self::request_full_snapshot( $guid, absint( $row['productId'] ), 'awaiting_variants_timeout', 0, true );
			if ( 'transition' === $decision ) {
				/* #20: counter and problem report once per timeout transition. */
				if ( class_exists( 'Mobo_Core_Problem_Wiring' ) ) {
					Mobo_Core_Problem_Wiring::awaiting_timeout( $guid, absint( $row['productId'] ) );
				}
				self::bump_total( 'awaitingTimeouts' );
			}
		}
		return $timed_out;
	}

	/* ------------------------------------------ waiting Variable -> Simple re-ask */

	/** Product meta of a Variable -> Simple switch that waits for its confirmation. */
	const CONVERSION_WAITING_META = '_mobo_simple_conversion_waiting';
	/** Reason of the plugin's own re-ask once the confirmation window has passed. */
	const CONVERSION_REASK_REASON = 'conversion_confirm_due';
	/** Bounded: the ask when the window opens plus 3 retries, RENEW_AFTER apart. */
	const CONVERSION_MAX_REASKS = 4;

	/**
	 * Pure: what to do for one waiting switch.
	 * 'wait' (window not passed), 'ask' (window passed: first ask, or a retry due
	 * RENEW_AFTER after the last one), 'none' (retry not due yet), 'exhausted'.
	 *
	 * @param array $waiting       Decoded waiting meta (since, reasks, lastReaskAt).
	 * @param int   $absence_first First delivery of the confirmation window (0: unknown).
	 * @param int   $now           Unix time.
	 * @return string
	 */
	public static function conversion_reask_decision( $waiting, $absence_first, $now ) {
		$waiting = is_array( $waiting ) ? $waiting : array();
		$start   = absint( $absence_first ) > 0 ? absint( $absence_first ) : absint( $waiting['since'] ?? ( $waiting['at'] ?? 0 ) );
		if ( $start <= 0 || absint( $now ) < $start + self::CONVERSION_CONFIRM_AFTER ) {
			return 'wait';
		}
		$reasks = absint( $waiting['reasks'] ?? 0 );
		if ( $reasks >= self::CONVERSION_MAX_REASKS ) {
			return 'exhausted';
		}
		if ( 0 === $reasks ) {
			return 'ask';
		}
		return absint( $now ) - absint( $waiting['lastReaskAt'] ?? 0 ) >= self::RENEW_AFTER ? 'ask' : 'none';
	}

	/**
	 * Products whose Variable -> Simple switch waits (legacy postmeta and the Custom
	 * entity-meta store), with the decoded waiting meta.
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array> productId => waiting meta.
	 */
	public static function conversion_waiting_products( $limit = 100 ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}
		$limit = max( 1, min( 500, absint( $limit ) ) );
		$key   = self::CONVERSION_WAITING_META;
		/* Products whose bounded re-ask is done are left out, so a backlog of stuck
		 * ones never starves the products that can still be asked. */
		$done  = '%' . $wpdb->esc_like( '"reaskDone":1' ) . '%';
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' AND meta_value NOT LIKE %s ORDER BY meta_id ASC LIMIT %d", $key, $done, $limit ) );
		$ids   = is_array( $ids ) ? $ids : array();
		if ( class_exists( 'Mobo_Core_Storage_Schema' ) && Mobo_Core_Storage_Schema::is_ready() ) {
			$meta_table = Mobo_Core_Storage_Schema::table_name( 'entity_meta' );
			$more       = $wpdb->get_col( $wpdb->prepare( "SELECT woo_object_id FROM {$meta_table} WHERE meta_key = %s AND meta_value <> '' AND meta_value NOT LIKE %s LIMIT %d", $key, $done, $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
			$ids        = array_merge( $ids, is_array( $more ) ? $more : array() );
		}
		$out = array();
		foreach ( array_slice( array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ), 0, $limit ) as $id ) {
			$data = json_decode( (string) get_post_meta( $id, $key, true ), true );
			if ( ! is_array( $data ) || ! empty( $data['reaskDone'] ) || 'trash' === (string) get_post_status( $id ) ) {
				continue;
			}
			$out[ $id ] = $data;
		}
		return $out;
	}

	/**
	 * A waiting Variable -> Simple switch only converts on a separate delivery after
	 * the 15-minute window, and the Backend sends nothing unless something changes.
	 * Runs with every health report (the transport of full-snapshot requests): once
	 * the window has passed, ask ONE full snapshot (a new `at`, so the Backend does
	 * not dedupe it), then at most CONVERSION_MAX_REASKS - 1 retries RENEW_AFTER
	 * apart while no confirming delivery arrives. The confirmation (or a full
	 * processing) removes the waiting meta, which ends the re-asks.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return int[] Product ids asked now.
	 */
	public static function sweep_conversion_waiting( $now = null ) {
		$now    = null === $now ? time() : absint( $now );
		$asked  = array();
		$absent = get_option( self::ABSENCE_OPTION, array() );
		$absent = is_array( $absent ) ? $absent : array();
		foreach ( self::conversion_waiting_products() as $product_id => $waiting ) {
			$guid = self::product_guid( $product_id );
			if ( '' === $guid ) {
				continue;
			}
			$row   = isset( $absent[ 'attributes:' . $guid ] ) && is_array( $absent[ 'attributes:' . $guid ] ) ? $absent[ 'attributes:' . $guid ] : array();
			$first = absint( $row['first'] ?? 0 );
			if ( 'ask' !== self::conversion_reask_decision( $waiting, $first, $now ) ) {
				continue;
			}
			if ( ! self::request_full_snapshot( $guid, $product_id, self::CONVERSION_REASK_REASON, 0, true, 60 ) ) {
				continue;
			}
			$asked[] = $product_id;
			/* Re-read right before the write: a confirmation (or full processing) that
			 * removed the waiting state meanwhile is never undone by this count. */
			$fresh = json_decode( (string) get_post_meta( $product_id, self::CONVERSION_WAITING_META, true ), true );
			if ( ! is_array( $fresh ) ) {
				continue;
			}
			$fresh['reasks']      = absint( $waiting['reasks'] ?? 0 ) + 1;
			$fresh['lastReaskAt'] = $now;
			if ( $fresh['reasks'] >= self::CONVERSION_MAX_REASKS ) {
				$fresh['reaskDone'] = 1;
			}
			update_post_meta( $product_id, self::CONVERSION_WAITING_META, wp_slash( wp_json_encode( $fresh ) ) );
		}
		return $asked;
	}

	/* ---------------------------------------------------------------- health */

	/**
	 * Health payload (additive): stale skips, resets, recoveries and products
	 * stuck waiting for Variants.
	 *
	 * @return array
	 */
	public static function health_payload() {
		$records  = self::records();
		$products = array();
		$stale    = 0;
		foreach ( array_reverse( $records['products'], true ) as $guid => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( 'stale' === ( isset( $row['state'] ) ? $row['state'] : '' ) ) {
				$stale++;
			}
			if ( count( $products ) >= 50 ) {
				continue;
			}
			$local_id = absint( isset( $row['productId'] ) ? $row['productId'] : 0 );
			$products[] = array(
				'productGuid'      => (string) $guid,
				'productId'        => $local_id > 0 ? $local_id : self::product_id_by_guid( $guid ),
				'state'            => (string) ( isset( $row['state'] ) ? $row['state'] : '' ),
				'staleSkips'       => absint( isset( $row['staleSkips'] ) ? $row['staleSkips'] : 0 ),
				'incomingRevision' => absint( isset( $row['lastIncoming'] ) ? $row['lastIncoming'] : 0 ),
				'siteWatermark'    => absint( isset( $row['watermark'] ) ? $row['watermark'] : 0 ),
				'appliedRevision'  => absint( isset( $row['appliedRevision'] ) ? $row['appliedRevision'] : 0 ),
				'reason'           => (string) ( isset( $row['lastReason'] ) ? $row['lastReason'] : '' ),
				'lastAt'           => gmdate( 'c', absint( isset( $row['lastAt'] ) ? $row['lastAt'] : 0 ) ),
			);
		}
		$awaiting  = self::awaiting_variant_products( 100 );
		$timed_out = self::timed_out_awaiting( $awaiting, time() );
		$stuck     = array();
		foreach ( array_slice( $timed_out, 0, 50 ) as $row ) {
			$stuck[] = array(
				'productGuid' => (string) $row['guid'],
				'productId'   => absint( $row['productId'] ),
				'since'       => gmdate( 'c', absint( $row['since'] ) ),
			);
		}
		$totals = array();
		foreach ( array( 'staleSkipped', 'backendResets', 'watermarkResets', 'terminalFailures', 'awaitingTimeouts' ) as $key ) {
			$totals[ $key ] = absint( isset( $records['totals'][ $key ] ) ? $records['totals'][ $key ] : 0 );
		}
		return array(
			'schema'                  => 1,
			'totals'                  => $totals,
			'staleProducts'           => $stale,
			'products'                => $products,
			'openFullSnapshotRequests' => self::open_request_count(),
			'awaitingVariants'        => count( $awaiting ),
			'awaitingVariantsTimedOut' => $stuck,
		);
	}

	/* --------------------------------------------------------------- helpers */

	/** @return int */
	public static function product_id_by_guid( $guid ) {
		global $wpdb;
		$guid = sanitize_text_field( (string) $guid );
		if ( '' === $guid || ! isset( $wpdb ) || ! is_object( $wpdb ) || ! class_exists( 'Mobo_Core_Storage_Schema' ) ) {
			return 0;
		}
		$table = Mobo_Core_Storage_Schema::table_name( 'products' );
		if ( ! $table ) {
			return 0;
		}
		/* H2: indexable equality (a literal takes the column collation) + BINARY as
		 * an exact filter, scoped to the effective connection (unique key prefix). */
		$cid = class_exists( 'Mobo_Core_Connection_Context' ) && method_exists( 'Mobo_Core_Connection_Context', 'get_effective_connection_id' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		if ( $cid > 0 ) {
			return absint( $wpdb->get_var( $wpdb->prepare( "SELECT woo_product_id FROM {$table} WHERE connection_id = %d AND product_guid = %s AND BINARY product_guid = BINARY %s LIMIT 1", $cid, $guid, $guid ) ) );
		}
		return absint( $wpdb->get_var( $wpdb->prepare( "SELECT woo_product_id FROM {$table} WHERE product_guid = %s AND BINARY product_guid = BINARY %s LIMIT 1", $guid, $guid ) ) );
	}

	/** @return string */
	public static function product_guid( $product_id ) {
		global $wpdb;
		$product_id = absint( $product_id );
		if ( $product_id <= 0 ) {
			return '';
		}
		if ( isset( $wpdb ) && is_object( $wpdb ) && class_exists( 'Mobo_Core_Storage_Schema' ) ) {
			$table = Mobo_Core_Storage_Schema::table_name( 'products' );
			if ( $table ) {
				$guid = $wpdb->get_var( $wpdb->prepare( "SELECT product_guid FROM {$table} WHERE woo_product_id = %d LIMIT 1", $product_id ) );
				if ( is_string( $guid ) && '' !== $guid ) {
					return sanitize_text_field( $guid );
				}
			}
		}
		foreach ( array( 'mobo_product_guid', '_mobo_product_guid', 'product_guid' ) as $key ) {
			$guid = (string) get_post_meta( $product_id, $key, true );
			if ( '' !== $guid ) {
				return sanitize_text_field( $guid );
			}
		}
		return '';
	}

	private static function store( $option, $value ) {
		if ( class_exists( 'Mobo_Core_Settings' ) ) {
			return (bool) Mobo_Core_Settings::update( $option, $value, false );
		}
		return (bool) update_option( $option, $value, false );
	}

	private static function truthy( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return 1 === $value;
		}
		return is_string( $value ) && in_array( strtolower( trim( $value ) ), array( '1', 'true', 'yes' ), true );
	}

	private static function is_list( $value ) {
		return is_array( $value ) && ( array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) );
	}
}
