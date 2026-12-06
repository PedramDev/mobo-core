<?php
/**
 * 10.34.90 repair (policy 2 since 10.34.91): products/variations whose stock was
 * not last decided by a Source value under the current rule.
 *
 * Before e555085 (2026-11-21) an empty Source stock (null or '') was written as
 * manage_stock=no + instock (api-empty-stock); 10.34.75-10.34.90 treated a Source
 * null as unknown (api-unknown-stock-new: created out of stock; -kept: last state
 * kept), so a product could stay purchasable after the Source went to 0, and an
 * unlimited (null) Source product could stay out of stock. Since 10.34.91 a Source
 * null is unlimited (Portal D3, owner decision).
 *
 * This one-time, resumable step:
 *  - finds every object tagged api-empty-stock, api-unknown-stock-new or
 *    api-unknown-stock-kept (wp_mobo_entity_meta, plus legacy postmeta on sites
 *    not moved yet), maps variations to their parent product and walks the
 *    parents in id order with a durable cursor;
 *  - asks the Backend for one authoritative full snapshot per product
 *    (Mobo_Core_Revision_Recovery::request_full_snapshot, reason
 *    legacy_empty_stock), at most BATCH new requests per tick and only while
 *    fewer than WINDOW of its own requests are unanswered and the site has fewer
 *    than GLOBAL_CAP open requests (backpressure);
 *  - never writes stock itself: the full snapshot goes through the normal sync,
 *    so the Backend number decides;
 *  - when every request is answered (or WAIT_MAX passed), counts the products
 *    and variations (not variable parents) that still carry one of those tags,
 *    i.e. no snapshot refreshed them, and reports them (problem
 *    legacy_stock_unknown, report only: nothing is blocked).
 *  - 10.34.91 re-arms it once (policy 2) on sites that ran or are running the
 *    10.34.90 pass, which only looked at api-empty-stock and reported variable
 *    parents and Source-unlimited objects by mistake.
 *  - 10.34.92 re-arms it once more (policy 3): until then a snapshot that found
 *    the stock already correct took the sync's no-op path, which did not rewrite
 *    the stock tag, so the report counted correct objects (griffin: 2357, all
 *    Source-unlimited). The no-op paths now refresh the tag.
 *
 * Runs from the real cron runner (after the stamp and after the release repairs),
 * at most once per TICK_INTERVAL. It is not one of the migration's deferred
 * release repairs, so waiting for Backend answers never keeps the migration
 * "in progress".
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class Mobo_Core_Legacy_Stock_Repair {

	const PENDING_OPTION = 'mobo_core_103490_legacy_stock_repair_pending';
	const STATE_OPTION   = 'mobo_core_103490_legacy_stock_repair_state';
	const RESULT_OPTION  = 'mobo_core_103490_legacy_stock_repair_result';
	const SOURCE_META    = '_mobo_stock_update_source';
	const LEGACY_SOURCE  = 'api-empty-stock';
	const CANDIDATE_TAGS = array( 'api-empty-stock', 'api-unknown-stock-new', 'api-unknown-stock-kept' );
	const POLICY         = 3;
	const REASON         = 'legacy_empty_stock';
	const PROBLEM_CODE   = 'legacy_stock_unknown';
	const BATCH          = 50;
	const WINDOW         = 50;
	const GLOBAL_CAP     = 800;
	const TICK_INTERVAL  = 300;
	const WAIT_MAX       = 3 * DAY_IN_SECONDS;
	const SAMPLE         = 20;

	/** @return bool */
	public static function due() {
		return '1' === (string) get_option( self::PENDING_OPTION, '0' );
	}

	/**
	 * Arm the repair (policy 3) for upgrades from a build older than 10.34.92. A
	 * fresh install has no legacy objects. An older pass that is still running is
	 * switched to policy 3 (cursor back to the start, open requests and counters
	 * kept); a finished one is run again once and its report is resolved.
	 *
	 * @param string $previous_version Stored database version before this upgrade.
	 * @return void
	 */
	public static function schedule( $previous_version ) {
		$previous_version = trim( (string) $previous_version );
		if ( '' === $previous_version || version_compare( $previous_version, '10.34.92', '>=' ) ) {
			return;
		}
		$result = get_option( self::RESULT_OPTION, false );
		if ( is_array( $result ) && absint( $result['policy'] ?? 1 ) >= self::POLICY ) {
			return;
		}
		$state = self::due() ? get_option( self::STATE_OPTION, array() ) : array();
		if ( is_array( $state ) && ! empty( $state ) ) {
			if ( absint( $state['policy'] ?? 1 ) >= self::POLICY ) {
				return;
			}
			$state['policy']     = self::POLICY;
			$state['phase']      = 'requesting';
			$state['cursor']     = 0;
			$state['lastTickAt'] = 0;
			unset( $state['scanDoneAt'] );
		} else {
			$state = self::initial_state( $previous_version, time() );
		}
		update_option( self::PENDING_OPTION, '1', false );
		update_option( self::STATE_OPTION, $state, false );
		/* Older reports counted variable parents and correct objects with a stale tag. */
		if ( is_array( $result ) && class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::resolve( self::PROBLEM_CODE, 'site' );
		}
	}

	/**
	 * Pure: the state of a freshly armed repair.
	 *
	 * @param string $previous_version Previous version.
	 * @param int    $now Now.
	 * @return array
	 */
	public static function initial_state( $previous_version, $now ) {
		return array(
			'phase'         => 'requesting',
			'cursor'        => 0,
			'open'          => array(),
			'requested'     => 0,
			'answered'      => 0,
			'expired'       => 0,
			'noGuid'        => 0,
			'skipped'       => 0,
			'failed'        => 0,
			'samplesNoGuid' => array(),
			'scheduledAt'   => absint( $now ),
			'lastTickAt'    => 0,
			'lastRequestAt' => 0,
			'from'          => sanitize_text_field( (string) $previous_version ),
			'policy'        => self::POLICY,
		);
	}

	/**
	 * One throttled tick from the real cron runner.
	 *
	 * @return string Status.
	 */
	public static function maybe_tick() {
		if ( ! self::due() ) {
			return 'not-pending';
		}
		/* After the stamp and after the release repairs (post-upgrade convergence first). */
		if ( ! defined( 'MOBO_CORE_VERSION' ) || MOBO_CORE_VERSION !== trim( (string) get_option( 'mobo_core_db_version', '' ) ) ) {
			return 'waiting-stamp';
		}
		if ( class_exists( 'Mobo_Core_Migration' ) && method_exists( 'Mobo_Core_Migration', 'release_repairs_pending' ) && Mobo_Core_Migration::release_repairs_pending() ) {
			return 'waiting-release-repairs';
		}
		if ( ! class_exists( 'Mobo_Core_Revision_Recovery' ) ) {
			return 'unavailable';
		}
		$state = self::state();
		$now   = time();
		if ( $now - absint( $state['lastTickAt'] ?? 0 ) < self::TICK_INTERVAL ) {
			return 'throttled';
		}
		$state['lastTickAt'] = $now;
		update_option( self::STATE_OPTION, $state, false );
		return self::tick( $now );
	}

	/**
	 * One bounded step (no throttle). Public for tests and wp-admin diagnostics.
	 *
	 * @param int $now Now.
	 * @return string Status.
	 */
	public static function tick( $now ) {
		if ( ! self::due() ) {
			return 'not-pending';
		}
		$now   = absint( $now );
		$state = self::state();
		$state = self::refresh_open( $state, Mobo_Core_Revision_Recovery::requests(), $now );
		$phase = (string) ( $state['phase'] ?? 'requesting' );

		if ( 'requesting' === $phase ) {
			$free = self::free_slots( count( $state['open'] ), Mobo_Core_Revision_Recovery::open_request_count() );
			if ( $free > 0 ) {
				$parents = self::next_parents( absint( $state['cursor'] ?? 0 ), $free );
				if ( null === $parents ) {
					update_option( self::STATE_OPTION, $state, false );
					return 'read-error';
				}
				foreach ( $parents as $pid ) {
					$state['cursor'] = $pid;
					$state           = self::request_one( $state, $pid, $now );
				}
				if ( count( $parents ) < $free ) {
					$state['phase']    = 'waiting';
					$state['scanDoneAt'] = $now;
				}
			}
			update_option( self::STATE_OPTION, $state, false );
			return 'requesting';
		}

		if ( ! self::wait_over( $state, $now ) ) {
			update_option( self::STATE_OPTION, $state, false );
			return 'waiting';
		}
		self::complete( $state, $now );
		return 'complete';
	}

	/**
	 * Pure: how many new requests may be added now.
	 *
	 * @param int $own_open    Own unanswered requests.
	 * @param int $global_open All open requests of the site.
	 * @return int
	 */
	public static function free_slots( $own_open, $global_open ) {
		if ( absint( $global_open ) >= self::GLOBAL_CAP ) {
			return 0;
		}
		return max( 0, min( self::BATCH, self::WINDOW - absint( $own_open ), self::GLOBAL_CAP - absint( $global_open ) ) );
	}

	/**
	 * Pure: drop own requests that are no longer reportable (answered, expired or
	 * pruned) from the open window and count them.
	 *
	 * @param array $state    State.
	 * @param array $requests Request map (guid => row).
	 * @param int   $now      Now.
	 * @return array
	 */
	public static function refresh_open( $state, $requests, $now ) {
		$state = is_array( $state ) ? $state : array();
		$open  = isset( $state['open'] ) && is_array( $state['open'] ) ? $state['open'] : array();
		foreach ( $open as $guid => $pid ) {
			$row = isset( $requests[ $guid ] ) && is_array( $requests[ $guid ] ) ? $requests[ $guid ] : null;
			if ( null !== $row && Mobo_Core_Revision_Recovery::request_is_reportable( $row, $now ) ) {
				continue;
			}
			$at       = absint( is_array( $row ) && isset( $row['at'] ) ? $row['at'] : 0 );
			$answered = absint( is_array( $row ) && isset( $row['answeredAt'] ) ? $row['answeredAt'] : 0 );
			if ( $at > 0 && $answered >= $at ) {
				$state['answered'] = absint( $state['answered'] ?? 0 ) + 1;
			} else {
				$state['expired'] = absint( $state['expired'] ?? 0 ) + 1;
			}
			unset( $open[ $guid ] );
		}
		$state['open'] = $open;
		return $state;
	}

	/**
	 * Pure: whether the waiting phase is over.
	 *
	 * @param array $state State.
	 * @param int   $now   Now.
	 * @return bool
	 */
	public static function wait_over( $state, $now ) {
		$open = isset( $state['open'] ) && is_array( $state['open'] ) ? $state['open'] : array();
		if ( empty( $open ) ) {
			return true;
		}
		$anchor = max( absint( $state['lastRequestAt'] ?? 0 ), absint( $state['scanDoneAt'] ?? 0 ) );
		return $anchor > 0 && absint( $now ) - $anchor >= self::WAIT_MAX;
	}

	/**
	 * Request one product's full snapshot.
	 *
	 * @param array $state State.
	 * @param int   $pid   Parent product id.
	 * @param int   $now   Now.
	 * @return array
	 */
	private static function request_one( $state, $pid, $now ) {
		$post = get_post( $pid );
		if ( ! $post || 'product' !== $post->post_type || in_array( (string) $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			$state['skipped'] = absint( $state['skipped'] ?? 0 ) + 1;
			return $state;
		}
		$guid = Mobo_Core_Revision_Recovery::product_guid( $pid );
		if ( '' === $guid ) {
			$state['noGuid'] = absint( $state['noGuid'] ?? 0 ) + 1;
			$samples         = isset( $state['samplesNoGuid'] ) && is_array( $state['samplesNoGuid'] ) ? $state['samplesNoGuid'] : array();
			if ( count( $samples ) < self::SAMPLE ) {
				$samples[] = $pid;
			}
			$state['samplesNoGuid'] = $samples;
			return $state;
		}
		if ( isset( $state['open'][ $guid ] ) ) {
			return $state;
		}
		if ( Mobo_Core_Revision_Recovery::request_full_snapshot( $guid, $pid, self::REASON ) ) {
			$state['open'][ $guid ] = $pid;
			$state['requested']     = absint( $state['requested'] ?? 0 ) + 1;
			$state['lastRequestAt'] = $now;
		} else {
			$state['failed'] = absint( $state['failed'] ?? 0 ) + 1;
		}
		return $state;
	}

	/**
	 * Next parent products (id > cursor) that own an object with a candidate tag.
	 *
	 * @param int $cursor Last parent id handled.
	 * @param int $limit  Max ids.
	 * @return int[]|null Null on a read error.
	 */
	private static function next_parents( $cursor, $limit ) {
		global $wpdb;
		$ids = array();
		foreach ( self::tagged_sources() as $source ) {
			$wpdb->last_error = '';
			$rows = $wpdb->get_col( $wpdb->prepare(
				"SELECT t.pid FROM (
				   SELECT DISTINCT CASE WHEN o.post_type='product_variation' THEN o.post_parent ELSE o.ID END AS pid
				   FROM {$source['table']} m INNER JOIN {$wpdb->posts} o ON o.ID=m.{$source['id']}
				   WHERE m.meta_key=%s AND m.meta_value IN (%s,%s,%s) AND o.post_type IN ('product','product_variation')
				 ) t WHERE t.pid>%d ORDER BY t.pid ASC LIMIT %d",
				self::SOURCE_META,
				self::CANDIDATE_TAGS[0],
				self::CANDIDATE_TAGS[1],
				self::CANDIDATE_TAGS[2],
				absint( $cursor ),
				absint( $limit )
			) );
			if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
				return null;
			}
			foreach ( $rows as $id ) {
				$id = absint( $id );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}
		ksort( $ids );
		return array_slice( array_values( $ids ), 0, absint( $limit ) );
	}

	/**
	 * Products and variations (never a variable parent: its stock follows the
	 * variations) that still carry a candidate tag, i.e. no snapshot gave them a
	 * Source value under the current rule.
	 *
	 * @return array{count:int,samples:int[]}|null Null on a read error.
	 */
	public static function still_unknown() {
		global $wpdb;
		$ids = array();
		foreach ( self::tagged_sources() as $source ) {
			$wpdb->last_error = '';
			$rows = $wpdb->get_col( $wpdb->prepare(
				"SELECT DISTINCT m.{$source['id']} FROM {$source['table']} m
				 INNER JOIN {$wpdb->posts} o ON o.ID=m.{$source['id']} AND o.post_type IN ('product','product_variation') AND o.post_status NOT IN ('trash','auto-draft')
				 WHERE m.meta_key=%s AND m.meta_value IN (%s,%s,%s)
				   AND ( o.post_type='product_variation' OR NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} c WHERE c.post_parent=o.ID AND c.post_type='product_variation' ) )
				 LIMIT 20000",
				self::SOURCE_META,
				self::CANDIDATE_TAGS[0],
				self::CANDIDATE_TAGS[1],
				self::CANDIDATE_TAGS[2]
			) );
			if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
				return null;
			}
			foreach ( $rows as $id ) {
				$id = absint( $id );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}
		ksort( $ids );
		return array(
			'count'   => count( $ids ),
			'samples' => array_slice( array_values( $ids ), 0, self::SAMPLE ),
		);
	}

	/**
	 * Where the stock source tag lives: the Mobo entity meta table and, on sites
	 * not moved yet, postmeta.
	 *
	 * @return array[] table, id column.
	 */
	private static function tagged_sources() {
		global $wpdb;
		$sources = array();
		if ( class_exists( 'Mobo_Core_Storage_Schema' ) && Mobo_Core_Storage_Schema::is_ready() ) {
			$table = Mobo_Core_Storage_Schema::table_name( 'entity_meta' );
			if ( $table ) {
				$sources[] = array( 'table' => $table, 'id' => 'woo_object_id' );
			}
		}
		$sources[] = array( 'table' => $wpdb->postmeta, 'id' => 'post_id' );
		return $sources;
	}

	/**
	 * Finish: verify, report, log.
	 *
	 * @param array $state State.
	 * @param int   $now   Now.
	 * @return void
	 */
	private static function complete( $state, $now ) {
		$left                  = self::still_unknown();
		$state['completedAt']  = absint( $now );
		$state['policy']       = self::POLICY;
		$state['stillUnknown'] = is_array( $left ) ? $left['count'] : -1;
		$state['samples']      = is_array( $left ) ? $left['samples'] : array();
		$state['openAtEnd']    = count( isset( $state['open'] ) && is_array( $state['open'] ) ? $state['open'] : array() );
		$state['open']         = array();
		update_option( self::RESULT_OPTION, $state, false );
		delete_option( self::STATE_OPTION );
		delete_option( self::PENDING_OPTION );

		if ( class_exists( 'Mobo_Core_Problem_Report' ) && is_array( $left ) ) {
			if ( $left['count'] > 0 ) {
				Mobo_Core_Problem_Report::record( self::PROBLEM_CODE, array(
					'severity'    => 'warn',
					'scope'       => 'product',
					'object_type' => 'site',
					'object_id'   => 'site',
					'origin'      => 'preexisting',
					'title'       => sprintf( 'موجودی %d محصول/متغیر بعد از Snapshot کامل هنوز از منبع به‌روز نشده است.', $left['count'] ),
					'detail'      => 'After the one-time legacy stock repair (full snapshot requested for every product), these products/variations still carry api-empty-stock or api-unknown-stock-new/-kept: no snapshot gave them a Source stock value. Nothing was blocked (report only).',
					'data'        => array(
						'count'     => $left['count'],
						'sampleIds' => $left['samples'],
						'requested' => absint( $state['requested'] ?? 0 ),
						'answered'  => absint( $state['answered'] ?? 0 ),
						'expired'   => absint( $state['expired'] ?? 0 ) + absint( $state['openAtEnd'] ),
					),
				) );
			} else {
				Mobo_Core_Problem_Report::resolve( self::PROBLEM_CODE, 'site' );
			}
		}
		if ( class_exists( 'Mobo_Core_Logger' ) && ( absint( $state['requested'] ?? 0 ) > 0 || ( is_array( $left ) && $left['count'] > 0 ) ) ) {
			Mobo_Core_Logger::warning( '10.34.90 legacy stock repair finished.', array(
				'requested'    => absint( $state['requested'] ?? 0 ),
				'answered'     => absint( $state['answered'] ?? 0 ),
				'expired'      => absint( $state['expired'] ?? 0 ),
				'noGuid'       => absint( $state['noGuid'] ?? 0 ),
				'stillUnknown' => $state['stillUnknown'],
			) );
		}
	}

	/**
	 * Counts-only progress for diagnostics / health.
	 *
	 * @return array
	 */
	public static function summary() {
		$pending = self::due();
		$data    = $pending ? self::state() : get_option( self::RESULT_OPTION, array() );
		$data    = is_array( $data ) ? $data : array();
		return array(
			'pending'      => $pending,
			'phase'        => $pending ? (string) ( $data['phase'] ?? 'requesting' ) : ( empty( $data ) ? 'none' : 'complete' ),
			'requested'    => absint( $data['requested'] ?? 0 ),
			'open'         => count( isset( $data['open'] ) && is_array( $data['open'] ) ? $data['open'] : array() ),
			'answered'     => absint( $data['answered'] ?? 0 ),
			'expired'      => absint( $data['expired'] ?? 0 ),
			'noGuid'       => absint( $data['noGuid'] ?? 0 ),
			'stillUnknown' => isset( $data['stillUnknown'] ) ? (int) $data['stillUnknown'] : null,
			'completedAt'  => absint( $data['completedAt'] ?? 0 ),
		);
	}

	/** @return array */
	private static function state() {
		$state = get_option( self::STATE_OPTION, array() );
		if ( ! is_array( $state ) || empty( $state ) ) {
			$state = self::initial_state( '', time() );
		}
		if ( ! isset( $state['open'] ) || ! is_array( $state['open'] ) ) {
			$state['open'] = array();
		}
		return $state;
	}
}
