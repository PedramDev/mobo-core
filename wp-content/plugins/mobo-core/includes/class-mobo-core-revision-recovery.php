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
	/** A request stays "open" for the follow-up pages of the answer this long. */
	const ANSWER_GRACE = 1800;
	const REQUEST_TTL = DAY_IN_SECONDS;
	/** R1: a new product may wait this long for its Variant topology. */
	const AWAITING_TIMEOUT = 1800;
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
	public static function is_authoritative( $payload, $guid = '' ) {
		if ( self::in_admin_scope() || self::payload_flagged_authoritative( $payload ) ) {
			return true;
		}
		return '' !== (string) $guid && self::is_full_snapshot( $payload ) && self::has_open_request( $guid );
	}

	/* -------------------------------------------------------------- requests */

	/**
	 * Ask the Backend for one authoritative full snapshot of a product (reported as
	 * needFullSnapshotProducts until it is answered).
	 *
	 * @param string $guid Product GUID.
	 * @param int    $product_id Local product ID (optional).
	 * @param string $reason Short reason key.
	 * @return bool
	 */
	public static function request_full_snapshot( $guid, $product_id = 0, $reason = '' ) {
		$guid = sanitize_text_field( (string) $guid );
		if ( '' === $guid ) {
			return false;
		}
		$requests = self::requests();
		unset( $requests[ $guid ] );
		$requests[ $guid ] = array( 'at' => time(), 'reason' => sanitize_key( (string) $reason ) );
		if ( count( $requests ) > self::MAX_ROWS ) {
			$requests = array_slice( $requests, -self::MAX_ROWS, null, true );
		}
		$stored = self::store( self::REQUESTS_OPTION, $requests );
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
		self::request_full_snapshot( $guid, $product_id, 'stale_' . sanitize_key( (string) $scope ) );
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
		if ( $answer && isset( $requests[ $guid ] ) && is_array( $requests[ $guid ] ) ) {
			$requests[ $guid ]['answeredAt'] = time();
			self::store( self::REQUESTS_OPTION, $requests );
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
			self::request_full_snapshot( $guid, 0, $reason );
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
		$requests = self::requests();
		$out      = array();
		$changed  = false;
		foreach ( $requests as $guid => $row ) {
			if ( ! is_array( $row ) ) {
				unset( $requests[ $guid ] );
				$changed = true;
				continue;
			}
			$at = absint( isset( $row['at'] ) ? $row['at'] : 0 );
			if ( $at < $now - 2 * self::REQUEST_TTL ) {
				unset( $requests[ $guid ] );
				$changed = true;
				continue;
			}
			if ( ! self::request_due_for_report( $row, $now ) ) {
				continue;
			}
			$out[] = array( 'productGuid' => (string) $guid, 'reason' => isset( $row['reason'] ) ? (string) $row['reason'] : '', 'at' => gmdate( 'c', $at ) );
		}
		if ( $changed ) {
			self::store( self::REQUESTS_OPTION, $requests );
		}
		return array_slice( $out, -self::MAX_ROWS );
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
		$records = self::records();
		$row     = isset( $records['products'][ $guid ] ) && is_array( $records['products'][ $guid ] ) ? $records['products'][ $guid ] : array( 'firstAt' => time() );
		$row     = call_user_func( $mutate, $row );
		$row['lastAt'] = time();
		unset( $records['products'][ $guid ] );
		$records['products'][ $guid ] = $row;
		if ( count( $records['products'] ) > self::MAX_ROWS ) {
			$records['products'] = array_slice( $records['products'], -self::MAX_ROWS, null, true );
		}
		if ( '' !== $total_key ) {
			$records['totals'][ $total_key ] = absint( isset( $records['totals'][ $total_key ] ) ? $records['totals'][ $total_key ] : 0 ) + 1;
		}
		self::store( self::RECORDS_OPTION, $records );
	}

	private static function bump_total( $key ) {
		$records = self::records();
		$records['totals'][ $key ] = absint( isset( $records['totals'][ $key ] ) ? $records['totals'][ $key ] : 0 ) + 1;
		self::store( self::RECORDS_OPTION, $records );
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
	public static function sweep_awaiting_variants() {
		$timed_out = self::timed_out_awaiting( self::awaiting_variant_products(), time() );
		$requests  = self::requests();
		foreach ( $timed_out as $row ) {
			$guid = (string) $row['guid'];
			if ( '' === $guid ) {
				continue;
			}
			/* Re-ask at most every 30 minutes while it is still stuck. */
			$open = isset( $requests[ $guid ] ) && is_array( $requests[ $guid ] ) && self::request_is_reportable( $requests[ $guid ], time() )
				&& ( time() - absint( $requests[ $guid ]['at'] ) ) < self::AWAITING_TIMEOUT;
			if ( ! $open ) {
				self::request_full_snapshot( $guid, absint( $row['productId'] ), 'awaiting_variants_timeout' );
				self::bump_total( 'awaitingTimeouts' );
			}
		}
		return $timed_out;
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
		return $table ? absint( $wpdb->get_var( $wpdb->prepare( "SELECT woo_product_id FROM {$table} WHERE BINARY product_guid = BINARY %s LIMIT 1", $guid ) ) ) : 0;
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
