<?php
/**
 * Periodic bounded database maintenance.
 *
 * Mobo Core keeps its active queues intentionally durable. This component only
 * removes terminal/orphaned rows after conservative retention windows and uses
 * short, indexed chunks so housekeeping can never monopolize the real-cron
 * runner. When a large historical backlog exists, maintenance temporarily
 * switches to a five-minute catch-up cadence until the old rows are drained.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
class Mobo_Core_Maintenance {

	const RUN_INTERVAL_SECONDS              = 21600; // 6 hours.
	const CATCHUP_INTERVAL_SECONDS          = 300;   // 5 minutes while old rows remain.
	const EXECUTION_BUDGET_SECONDS          = 3.0;
	const DELETE_CHUNK_SIZE                 = 500;
	const SYNC_DONE_RETENTION_DAYS          = 7;
	const SYNC_FAILED_RETENTION_DAYS        = 30;
	const IMAGE_FAILED_RETENTION_DAYS       = 30;
	const IMAGE_ORPHAN_RETENTION_DAYS       = 30;
	const IMAGE_DONE_RETENTION_DAYS         = 180;
	const IMAGE_REFRESH_DONE_RETENTION_DAYS = 45;
	const PRODUCT_MAP_ORPHAN_RETENTION_DAYS = 30;
	const ACTION_COMPLETED_LOG_RETENTION_DAYS = 14;
	const ACTION_FAILED_LOG_RETENTION_DAYS    = 30;
	const ACTION_ORPHAN_LOG_RETENTION_DAYS    = 7;

	/** @var array<string,bool> Request-local table existence cache. */
	private static $table_exists_cache = array();

	/**
	 * Run maintenance when due.
	 *
	 * @param string $source Source label.
	 * @return array
	 */
	public static function maybe_run( $source = 'real-cron' ) {
		$now      = time();
		$last_run = absint( get_option( 'mobo_core_maintenance_last_run_at', 0 ) );
		$next_due = absint( get_option( 'mobo_core_maintenance_next_due_at', 0 ) );

		if ( $next_due <= 0 && $last_run > 0 ) {
			$next_due = $last_run + self::RUN_INTERVAL_SECONDS;
		}

		if ( $next_due > $now ) {
			return array(
				'success'      => true,
				'status'       => 'skipped-not-due',
				'lastRunAt'    => $last_run,
				'nextDueAt'    => $next_due,
				'intervalSecs' => max( 0, $next_due - $now ),
			);
		}

		if ( ! class_exists( 'Mobo_Core_Lock' ) ) {
			return array(
				'success' => false,
				'status'  => 'lock-class-missing',
			);
		}

		$lock = Mobo_Core_Lock::acquire( 'maintenance_cleanup', 300 );
		if ( false === $lock ) {
			return array(
				'success' => true,
				'status'  => 'locked',
			);
		}

		try {
			$result = self::run_now( $source );
		} catch ( Throwable $e ) {
			$result = array(
				'success'        => false,
				'status'         => 'exception',
				'message'        => 'Maintenance operation failed with an internal exception.',
				'exceptionClass' => sanitize_key( get_class( $e ) ),
				'executedAt'     => time(),
			);
		} finally {
			Mobo_Core_Lock::release( 'maintenance_cleanup', $lock );
		}

		$finished_at = time();
		$catchup     = empty( $result['success'] ) || ! empty( $result['needsContinuation'] );
		$interval    = $catchup ? self::CATCHUP_INTERVAL_SECONDS : self::RUN_INTERVAL_SECONDS;
		$next_due    = $finished_at + $interval;

		$result['lastRunAt']    = $finished_at;
		$result['nextDueAt']    = $next_due;
		$result['intervalSecs'] = $interval;

		update_option( 'mobo_core_maintenance_last_run_at', $finished_at, false );
		update_option( 'mobo_core_maintenance_next_due_at', $next_due, false );
		update_option( 'mobo_core_maintenance_last_result', $result, false );

		return $result;
	}

	/**
	 * Run one short housekeeping slice.
	 *
	 * Each subsystem receives a fair sub-budget. A large sync-event backlog cannot
	 * starve image/map maintenance, while unused time from fast stages remains
	 * available to later stages up to the overall deadline.
	 *
	 * @param string $source Source label.
	 * @return array
	 */
	private static function run_now( $source ) {
		$started  = microtime( true );
		$deadline = $started + self::EXECUTION_BUDGET_SECONDS;

		$sync_deadline    = self::slice_deadline( $deadline, 0.85 );
		$sync_events      = self::cleanup_sync_events( $sync_deadline );
		$image_deadline   = self::slice_deadline( $deadline, 0.85 );
		$image_queue      = self::cleanup_image_queue( $image_deadline );
		$refresh_deadline = self::slice_deadline( $deadline, 0.40 );
		$image_refresh    = self::cleanup_image_refresh_queue( $refresh_deadline );
		$map_deadline     = self::slice_deadline( $deadline, 0.40 );
		$product_map      = self::cleanup_product_map( $map_deadline );

		$legacy_map_seed = self::has_time( $deadline, 0.10 )
			? self::continue_legacy_map_seed()
			: array( 'status' => 'skipped-budget', 'likelyRemaining' => self::legacy_map_seed_is_pending() );

		$action_scheduler = self::has_time( $deadline, 0.12 )
			? self::cleanup_action_scheduler_logs( self::slice_deadline( $deadline, 0.30 ) )
			: array( 'status' => 'skipped-budget', 'deleted' => 0, 'likelyRemaining' => false );

		$wp_cron = self::has_time( $deadline, 0.03 )
			? self::cleanup_wp_cron_option()
			: array( 'status' => 'skipped-budget', 'removed' => 0 );
		/* Coverage audit: checkout diagnostics (customer city) expire after 7 days. */
		if ( class_exists( 'Mobo_Core_Shipping_Diagnostics' ) && method_exists( 'Mobo_Core_Shipping_Diagnostics', 'purge_expired' ) ) {
			Mobo_Core_Shipping_Diagnostics::purge_expired();
		}

		$continuation = false;
		/* Catch-up cadence is driven only by Mobo-owned tables. A third-party
		 * Action Scheduler backlog must not make Mobo wake every five minutes. */
		foreach ( array( $sync_events, $image_queue, $image_refresh, $product_map, $legacy_map_seed ) as $stage ) {
			if ( is_array( $stage ) && ! empty( $stage['likelyRemaining'] ) ) {
				$continuation = true;
				break;
			}
		}

		return array(
			'success'             => true,
			'status'              => $continuation ? 'catchup' : 'ok',
			'source'              => sanitize_key( (string) $source ),
			'executedAt'          => time(),
			'elapsedMs'           => (int) round( ( microtime( true ) - $started ) * 1000 ),
			'budgetMs'            => (int) round( self::EXECUTION_BUDGET_SECONDS * 1000 ),
			'needsContinuation'   => $continuation,
			'syncEvents'          => $sync_events,
			'imageQueue'          => $image_queue,
			'imageRefreshQueue'   => $image_refresh,
			'productMap'          => $product_map,
			'legacyMapSeed'        => $legacy_map_seed,
			'actionScheduler'     => $action_scheduler,
			'wpCron'              => $wp_cron,
		);
	}


	/**
	 * Whether the one-time 10.33.28 legacy identity-map re-audit is still pending.
	 *
	 * @return bool
	 */
	private static function legacy_map_seed_is_pending() {
		$product_pending  = false === get_option( 'mobo_core_product_map_seed_completed_at', false );
		$category_pending = false === get_option( 'mobo_core_category_map_seed_completed_at', false );
		return $product_pending || $category_pending;
	}

	/**
	 * Continue legacy Product/Variation/Category map seeding in bounded batches.
	 * Existing mappings are preserved; every seed method performs idempotent upserts.
	 *
	 * @return array
	 */
	private static function continue_legacy_map_seed() {
		$result = array(
			'status'          => 'ok',
			'products'        => 0,
			'variations'      => 0,
			'categories'      => 0,
			'stalled'         => false,
			'likelyRemaining' => false,
		);

		if ( false === get_option( 'mobo_core_product_map_seed_completed_at', false ) ) {
			if ( ! class_exists( 'Mobo_Core_Product_Map' ) || ! Mobo_Core_Product_Map::table_exists() ) {
				$result['status']  = 'product-map-missing';
				$result['stalled'] = true;
			} else {
				$map = new Mobo_Core_Product_Map();
				$seed = $map->seed_from_legacy_meta( 250 );
				$result['products']   = absint( isset( $seed['products'] ) ? $seed['products'] : 0 );
				$result['variations'] = absint( isset( $seed['variations'] ) ? $seed['variations'] : 0 );
				if ( ! empty( $seed['stalled'] ) ) {
					$result['stalled'] = true;
					$result['status']  = 'stalled';
				}
			}
		}

		if ( false === get_option( 'mobo_core_category_map_seed_completed_at', false ) ) {
			if ( ! class_exists( 'Mobo_Core_Category_Map' ) || ! Mobo_Core_Category_Map::table_exists() ) {
				$result['status']  = 'category-map-missing';
				$result['stalled'] = true;
			} else {
				$map = new Mobo_Core_Category_Map();
				$seed = $map->seed_from_legacy_term_meta( 250 );
				$result['categories'] = absint( isset( $seed['categories'] ) ? $seed['categories'] : 0 );
				if ( ! empty( $seed['stalled'] ) ) {
					$result['stalled'] = true;
					$result['status']  = 'stalled';
				}
			}
		}

		$result['likelyRemaining'] = self::legacy_map_seed_is_pending();
		if ( ! $result['likelyRemaining'] && ! $result['stalled'] ) {
			$result['status'] = 'complete';
			update_option( 'mobo_core_103328_legacy_map_reseed_completed_at', time(), false );
		}

		return $result;
	}

	/**
	 * Delete terminal webhook rows in indexed chunks.
	 *
	 * @param float $deadline Monotonic wall-clock deadline.
	 * @return array
	 */
	private static function cleanup_sync_events( $deadline ) {
		if ( ! class_exists( 'Mobo_Core_Sync_Event_Store' ) || ! Mobo_Core_Sync_Event_Store::table_exists() ) {
			return array( 'status' => 'missing-table', 'deleted' => 0, 'likelyRemaining' => false );
		}

		$table       = Mobo_Core_Sync_Event_Store::table_name();
		$done_cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::SYNC_DONE_RETENTION_DAYS * DAY_IN_SECONDS ) );
		$fail_cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::SYNC_FAILED_RETENTION_DAYS * DAY_IN_SECONDS ) );

		$done   = self::delete_status_before( $table, 'done', $done_cutoff, 3500, $deadline );
		$failed = self::has_time( $deadline, 0.03 )
			? self::cleanup_failed_sync_events( $table, $fail_cutoff, 1500, $deadline )
			: array( 'deleted' => 0, 'preservedTerminalEvidence' => 0, 'likelyRemaining' => false, 'status' => 'skipped-budget' );

		return array(
			'status'              => 'ok',
			'deletedDone'         => absint( $done['deleted'] ),
			'deletedFailed'       => absint( $failed['deleted'] ),
			'preservedTerminalEvidence' => absint( isset( $failed['preservedTerminalEvidence'] ) ? $failed['preservedTerminalEvidence'] : 0 ),
			'doneRetentionDays'   => self::SYNC_DONE_RETENTION_DAYS,
			'failedRetentionDays' => self::SYNC_FAILED_RETENTION_DAYS,
			'likelyRemaining'     => ! empty( $done['likelyRemaining'] ) || ! empty( $failed['likelyRemaining'] ),
		);
	}


	/**
	 * Delete old failed sync events without erasing the only durable evidence that
	 * an incomplete product is blocked by an upstream-invalid UpdateVariant.
	 *
	 * Terminal attribute failures are mirrored into Sync Health first, under their
	 * own durable Connection context. Only after that write is verified may the old
	 * queue row be deleted. Ordinary failed rows retain the historical retention
	 * behavior. A raced row that is no longer failed is not deleted.
	 *
	 * @param string $table Sync-event table.
	 * @param string $cutoff UTC cutoff.
	 * @param int    $max_rows Maximum rows per slice.
	 * @param float  $deadline Monotonic deadline.
	 * @return array
	 */
	private static function cleanup_failed_sync_events( $table, $cutoff, $max_rows, $deadline ) {
		global $wpdb;

		$max_rows = max( 1, absint( $max_rows ) );
		$total = 0;
		$preserved = 0;
		$blocked = 0;
		$likely = false;
		$can_preserve = class_exists( 'Mobo_Core_Sync_Health' ) && method_exists( 'Mobo_Core_Sync_Health', 'preserve_terminal_update_variant_evidence' );
		/* Terminal attribute failures that can NEVER be preserved (no owning
		 * Connection, or no Sync Health store) are kept as evidence but excluded from
		 * the cleanup scan: they used to be selected first (ORDER BY id) on every pass,
		 * counted as "blocked", which kept likelyRemaining=true (maintenance pinned to
		 * the 5-minute catch-up interval forever) and stopped the pass before any
		 * newer failed row could be cleaned. They are counted and reported once. */
		/* COALESCE: last_error is NULLable (and older schemas may allow NULL in the
		 * other columns). Without it NOT (... NULL ...) is NULL, so such rows were
		 * neither cleaned nor counted. The predicate is now always TRUE or FALSE. */
		$terminal_sql = "COALESCE(event_type, '')='UpdateVariant' AND COALESCE(try_count, 0) >= 5 AND COALESCE(last_error, '') LIKE 'Incomplete Mobo variant attributes.%%'"; // always used inside prepare(): %% is a literal %
		$unpreservable_sql = $can_preserve ? "( {$terminal_sql} AND COALESCE(connection_id, 0) = 0 )" : "( {$terminal_sql} )";
		$unpreservable = self::report_unpreservable_failed_events( $table, $cutoff, $unpreservable_sql );

		while ( self::has_time( $deadline, 0.03 ) && $total < $max_rows ) {
			$limit = min( self::DELETE_CHUNK_SIZE, $max_rows - $total );
			$wpdb->last_error = '';
			/* Metadata only: payload_json (can be large) is loaded per row only for the
			 * terminal rows whose evidence must be preserved. */
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, connection_id, event_type, entity_type, entity_guid, event_version, try_count, last_error, updated_at
					 FROM {$table}
					 WHERE status='failed' AND updated_at < %s AND NOT {$unpreservable_sql}
					 ORDER BY id ASC
					 LIMIT %d",
					$cutoff,
					$limit
				),
				ARRAY_A
			);
			if ( '' !== trim( (string) $wpdb->last_error ) || ! is_array( $rows ) ) {
				return array( 'status' => 'db-error', 'deleted' => $total, 'preservedTerminalEvidence' => $preserved, 'blocked' => $blocked, 'likelyRemaining' => true );
			}
			if ( empty( $rows ) ) {
				$likely = false;
				break;
			}

			$delete_ids = array();
			foreach ( $rows as $row ) {
				$id = absint( isset( $row['id'] ) ? $row['id'] : 0 );
				if ( $id <= 0 ) {
					continue;
				}
				$error = (string) ( isset( $row['last_error'] ) ? $row['last_error'] : '' );
				$is_terminal = 'UpdateVariant' === (string) ( isset( $row['event_type'] ) ? $row['event_type'] : '' )
					&& absint( isset( $row['try_count'] ) ? $row['try_count'] : 0 ) >= 5
					&& 0 === strpos( $error, 'Incomplete Mobo variant attributes.' );

				if ( $is_terminal ) {
					$wpdb->last_error = '';
					$payload_json = $wpdb->get_var( $wpdb->prepare( "SELECT payload_json FROM {$table} WHERE id = %d", $id ) );
					if ( '' !== trim( (string) $wpdb->last_error ) ) {
						$blocked++;
						continue;
					}
					$payload = json_decode( (string) $payload_json, true );
					$connection_id = absint( isset( $row['connection_id'] ) ? $row['connection_id'] : 0 );
					$ok = false;
					if ( class_exists( 'Mobo_Core_Sync_Health' ) && method_exists( 'Mobo_Core_Sync_Health', 'preserve_terminal_update_variant_evidence' ) && $connection_id > 0 ) {
						$callback = function () use ( $payload, $row, $error ) {
							return Mobo_Core_Sync_Health::preserve_terminal_update_variant_evidence(
								is_array( $payload ) ? $payload : array(),
								isset( $row['event_version'] ) ? (string) $row['event_version'] : '',
								$error,
								isset( $row['entity_type'] ) ? (string) $row['entity_type'] : '',
								isset( $row['entity_guid'] ) ? (string) $row['entity_guid'] : ''
							);
						};
						$ok = class_exists( 'Mobo_Core_Connection_Context' )
							? (bool) Mobo_Core_Connection_Context::run( $connection_id, $callback )
							: (bool) call_user_func( $callback );
					}
					if ( ! $ok ) {
						$blocked++;
						continue;
					}
					$preserved++;
				}

				$delete_ids[] = $id;
			}

			$deleted = self::delete_failed_sync_event_ids( $table, $delete_ids, $cutoff );
			if ( false === $deleted ) {
				return array( 'status' => 'db-error', 'deleted' => $total, 'preservedTerminalEvidence' => $preserved, 'blocked' => $blocked, 'likelyRemaining' => true );
			}
			$total += absint( $deleted );
			$likely = count( $rows ) >= $limit;

			/* If preservation failed for a row, avoid spinning on that same oldest
			 * evidence inside one maintenance slice. Keep it durably for retry. */
			if ( $blocked > 0 ) {
				$likely = true;
				break;
			}
			if ( count( $rows ) < $limit ) {
				$likely = false;
				break;
			}
		}

		return array(
			'status'                    => 'ok',
			'deleted'                   => $total,
			'preservedTerminalEvidence' => $preserved,
			'blocked'                   => $blocked,
			'unpreservable'             => $unpreservable,
			'likelyRemaining'           => $likely,
		);
	}

	/** Option: last reported count of unpreservable terminal failed events. */
	const OPTION_UNPRESERVABLE_REPORTED = 'mobo_core_maintenance_unpreservable_failed_events';

	/**
	 * Count terminal failed events that can never be preserved and report them once
	 * (again only when the count grows). They are kept, never deleted silently.
	 *
	 * @param string $table Sync-event table.
	 * @param string $cutoff UTC cutoff.
	 * @param string $unpreservable_sql Internal SQL predicate.
	 * @return int Count (0 on a read failure).
	 */
	private static function report_unpreservable_failed_events( $table, $cutoff, $unpreservable_sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$count = absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status='failed' AND updated_at < %s AND {$unpreservable_sql}", $cutoff ) ) );
		if ( '' !== trim( (string) $wpdb->last_error ) ) {
			return 0;
		}
		$reported = get_option( self::OPTION_UNPRESERVABLE_REPORTED, array() );
		$reported = is_array( $reported ) ? $reported : array();
		if ( 0 === $count ) {
			if ( ! empty( $reported ) ) {
				delete_option( self::OPTION_UNPRESERVABLE_REPORTED );
			}
			return 0;
		}
		if ( $count > absint( $reported['count'] ?? 0 ) ) {
			update_option( self::OPTION_UNPRESERVABLE_REPORTED, array( 'count' => $count, 'reportedAt' => time() ), false );
			if ( class_exists( 'Mobo_Core_Logger' ) ) {
				Mobo_Core_Logger::warning( 'Terminal failed sync events without an owning Connection cannot be preserved; they are kept and skipped by cleanup.', array( 'count' => $count ) );
			}
			if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
				try {
					Mobo_Core_Problem_Report::record(
						'sync_event_unpreservable',
						array(
							'severity'    => 'warn',
							'scope'       => 'queue',
							'object_type' => 'sync_event',
							'object_id'   => 'failed-terminal',
							'title'       => 'رویدادهای ناموفق نهایی بدون اتصال مالک قابل نگهداری در سلامت همگام‌سازی نیستند',
							'detail'      => $count . ' terminal UpdateVariant failures have no owning Connection; they are kept and skipped by maintenance cleanup.',
							'data'        => array( 'count' => $count ),
						)
					);
				} catch ( Throwable $e ) {
					unset( $e );
				}
			}
		}
		return $count;
	}

	/** Delete selected failed event IDs only if their retained state is unchanged. */
	private static function delete_failed_sync_event_ids( $table, $ids, $cutoff ) {
		global $wpdb;
		$ids = self::normalize_ids( $ids );
		if ( empty( $ids ) ) {
			return 0;
		}
		if ( ! class_exists( 'Mobo_Core_Sync_Event_Store' ) || (string) $table !== (string) Mobo_Core_Sync_Event_Store::table_name() ) {
			return false;
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$args = array_merge( array( $cutoff ), $ids );
		$sql = "DELETE FROM {$table} WHERE status='failed' AND updated_at < %s AND id IN ({$placeholders})";
		$rows = $wpdb->query( $wpdb->prepare( $sql, $args ) );
		return false === $rows ? false : absint( $rows );
	}

	/**
	 * Cleanup stale image queue rows without deleting media attachments.
	 *
	 * @param float $deadline Deadline.
	 * @return array
	 */
	private static function cleanup_image_queue( $deadline ) {
		global $wpdb;

		if ( ! class_exists( 'Mobo_Core_Image_Queue' ) || ! Mobo_Core_Image_Queue::table_exists() ) {
			return array( 'status' => 'missing-table', 'deleted' => 0, 'likelyRemaining' => false );
		}

		$table          = Mobo_Core_Image_Queue::table_name();
		$posts_table    = $wpdb->posts;
		$fail_cutoff    = gmdate( 'Y-m-d H:i:s', time() - ( self::IMAGE_FAILED_RETENTION_DAYS * DAY_IN_SECONDS ) );
		$orphan_cutoff  = gmdate( 'Y-m-d H:i:s', time() - ( self::IMAGE_ORPHAN_RETENTION_DAYS * DAY_IN_SECONDS ) );
		$permanent_like = $wpdb->esc_like( 'Permanent:' ) . '%';

		$legacy_recovery = self::has_time( $deadline, 0.12 ) && method_exists( 'Mobo_Core_Image_Queue', 'recover_legacy_failed' )
			? Mobo_Core_Image_Queue::recover_legacy_failed( 150 )
			: array( 'status' => 'skipped-budget', 'recovered' => 0, 'remaining' => 0 );
		$file_recovery = self::has_time( $deadline, 0.12 ) && method_exists( 'Mobo_Core_Image_Queue', 'schedule_file_repairs' )
			? Mobo_Core_Image_Queue::schedule_file_repairs( 75 )
			: array( 'status' => 'skipped-budget', 'scheduled' => 0, 'scanned' => 0, 'cycleComplete' => false );
		$linkage_recovery = self::has_time( $deadline, 0.12 ) && method_exists( 'Mobo_Core_Image_Queue', 'schedule_linkage_repairs' )
			? Mobo_Core_Image_Queue::schedule_linkage_repairs( 75 )
			: array( 'status' => 'skipped-budget', 'scheduled' => 0 );

		$deleted_failed = 0;
		$failed_likely  = false;
		while ( self::has_time( $deadline, 0.03 ) && $deleted_failed < 500 ) {
			$limit = min( self::DELETE_CHUNK_SIZE, 500 - $deleted_failed );
			$rows  = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table}
					WHERE status = 'failed'
						AND updated_at < %s
						AND last_error LIKE %s
					ORDER BY id ASC
					LIMIT %d",
					$fail_cutoff,
					$permanent_like,
					$limit
				)
			);
			if ( false === $rows ) {
				break;
			}
			$rows = absint( $rows );
			$deleted_failed += $rows;
			$failed_likely = $rows >= $limit;
			if ( $rows < $limit ) {
				break;
			}
		}

		$deleted_missing_product = 0;
		$missing_product_likely  = false;
		if ( self::has_time( $deadline, 0.06 ) ) {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT q.id
					FROM {$table} q
					LEFT JOIN {$posts_table} p ON p.ID = q.product_id
					WHERE q.updated_at < %s
						AND q.product_id > 0
						AND (p.ID IS NULL OR p.post_type <> 'product' OR p.post_status IN ('trash','auto-draft'))
					ORDER BY q.updated_at ASC, q.id ASC
					LIMIT %d",
					$orphan_cutoff,
					500
				)
			);
			$ids = self::normalize_ids( $ids );
			$missing_product_likely  = count( $ids ) >= 500;
			$deleted_missing_product = self::delete_ids( $table, $ids );
		}

		$requeued_missing_attachment = 0;
		$missing_attachment_likely   = false;
		if ( self::has_time( $deadline, 0.06 ) ) {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT q.id
					FROM {$table} q
					LEFT JOIN {$posts_table} a ON a.ID = q.attachment_id AND a.post_type = 'attachment'
					WHERE q.status = 'done'
						AND q.updated_at < %s
						AND q.attachment_id > 0
						AND a.ID IS NULL
					ORDER BY q.updated_at ASC, q.id ASC
					LIMIT %d",
					$orphan_cutoff,
					500
				)
			);
			$ids = self::normalize_ids( $ids );
			$missing_attachment_likely = count( $ids ) >= 500;
			if ( ! empty( $ids ) ) {
				$now          = current_time( 'mysql', true );
				$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$args         = array_merge( array( $now, $now ), $ids );
				$query        = "UPDATE {$table}
					SET status = 'pending', attachment_id = 0, try_count = 0,
						next_retry_at = %s, locked_until = NULL,
						last_error = 'Completed image attachment was missing; source retry scheduled.',
						updated_at = %s
					WHERE id IN ({$placeholders})";
				$updated = $wpdb->query( $wpdb->prepare( $query, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Internal table name and generated %d placeholder list; all values are bound by wpdb::prepare().
				$requeued_missing_attachment = absint( false === $updated ? 0 : $updated );
			}
		}

		/*
		 * Completed image rows are durable desired-state records, not disposable logs.
		 * They drive image order, file-health repair and linkage recovery even when a
		 * product has not changed for many months. Stale rows are pruned when a new
		 * explicit image payload arrives, and rows for deleted products are removed
		 * above, so age alone must never delete a valid done row.
		 */
		$done = array( 'deleted' => 0, 'likelyRemaining' => false );

		return array(
			'status'                    => 'ok',
			'recoveredLegacyFailed'     => isset( $legacy_recovery['recovered'] ) ? absint( $legacy_recovery['recovered'] ) : 0,
			'remainingLegacyFailed'     => isset( $legacy_recovery['remaining'] ) ? absint( $legacy_recovery['remaining'] ) : 0,
			'scheduledFileRepairs'      => isset( $file_recovery['scheduled'] ) ? absint( $file_recovery['scheduled'] ) : 0,
			'scannedFileRepairs'        => isset( $file_recovery['scanned'] ) ? absint( $file_recovery['scanned'] ) : 0,
			'fileRepairCycleComplete'   => ! empty( $file_recovery['cycleComplete'] ),
			'scheduledLinkageRepairs'   => isset( $linkage_recovery['scheduled'] ) ? absint( $linkage_recovery['scheduled'] ) : 0,
			'deletedPermanentFailed'    => $deleted_failed,
			'deletedMissingProduct'     => $deleted_missing_product,
			'requeuedMissingAttachment' => $requeued_missing_attachment,
			'deletedOldDone'            => absint( $done['deleted'] ),
			'failedRetentionDays'       => self::IMAGE_FAILED_RETENTION_DAYS,
			'orphanRetentionDays'       => self::IMAGE_ORPHAN_RETENTION_DAYS,
			'doneRetentionDays'         => 0,
			'doneRowsRetained'           => true,
			'likelyRemaining'           => $failed_likely || $missing_product_likely || $missing_attachment_likely || ! empty( $done['likelyRemaining'] ) || ! empty( $legacy_recovery['remaining'] ) || ( 'ok' === ( isset( $file_recovery['status'] ) ? $file_recovery['status'] : '' ) && empty( $file_recovery['cycleComplete'] ) ),
		);
	}

	/**
	 * Remove old completed/skipped image-refresh bookkeeping rows.
	 *
	 * Failed rows are intentionally preserved for manual retry/diagnostics. Active
	 * pending/processing rows are never touched.
	 *
	 * @param float $deadline Deadline.
	 * @return array
	 */
	private static function cleanup_image_refresh_queue( $deadline ) {
		if ( ! class_exists( 'Mobo_Core_Image_Refresh_Queue' ) || ! Mobo_Core_Image_Refresh_Queue::table_exists() ) {
			return array( 'status' => 'missing-table', 'deleted' => 0, 'likelyRemaining' => false );
		}

		$table  = Mobo_Core_Image_Refresh_Queue::table_name();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::IMAGE_REFRESH_DONE_RETENTION_DAYS * DAY_IN_SECONDS ) );
		$done   = self::delete_status_before( $table, 'done', $cutoff, 750, $deadline );
		$skip   = self::has_time( $deadline, 0.02 )
			? self::delete_status_before( $table, 'skipped', $cutoff, 750, $deadline )
			: array( 'deleted' => 0, 'likelyRemaining' => false );

		return array(
			'status'            => 'ok',
			'deletedDone'       => absint( $done['deleted'] ),
			'deletedSkipped'    => absint( $skip['deleted'] ),
			'retentionDays'     => self::IMAGE_REFRESH_DONE_RETENTION_DAYS,
			'likelyRemaining'   => ! empty( $done['likelyRemaining'] ) || ! empty( $skip['likelyRemaining'] ),
		);
	}

	/**
	 * Remove remote->local map rows only when the local post has been physically
	 * deleted for at least the retention window. Trashed posts still exist and are
	 * therefore retained.
	 *
	 * @param float $deadline Deadline.
	 * @return array
	 */
	private static function cleanup_product_map( $deadline ) {
		global $wpdb;

		if ( ! class_exists( 'Mobo_Core_Product_Map' ) || ! Mobo_Core_Product_Map::table_exists() ) {
			return array( 'status' => 'missing-table', 'deleted' => 0, 'likelyRemaining' => false );
		}

		$table  = Mobo_Core_Product_Map::table_name();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::PRODUCT_MAP_ORPHAN_RETENTION_DAYS * DAY_IN_SECONDS ) );
		$total  = 0;
		$likely = false;

		while ( self::has_time( $deadline, 0.03 ) && $total < 1000 ) {
			$limit = min( self::DELETE_CHUNK_SIZE, 1000 - $total );
			$ids   = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT m.id
					FROM {$table} m
					LEFT JOIN {$wpdb->posts} p ON p.ID = m.wp_post_id
					WHERE m.wp_post_id > 0
						AND m.updated_at < %s
						AND p.ID IS NULL
					ORDER BY m.updated_at ASC, m.id ASC
					LIMIT %d",
					$cutoff,
					$limit
				)
			);
			$ids = self::normalize_ids( $ids );
			if ( empty( $ids ) ) {
				$likely = false;
				break;
			}
			$id_placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$delete_sql      = "DELETE m FROM {$table} m
				LEFT JOIN {$wpdb->posts} p ON p.ID = m.wp_post_id
				WHERE m.id IN ({$id_placeholders})
					AND m.wp_post_id > 0
					AND m.updated_at < %s
					AND p.ID IS NULL";
			$delete_args     = array_merge( $ids, array( $cutoff ) );
			$prepared_delete = call_user_func_array( array( $wpdb, 'prepare' ), array_merge( array( $delete_sql ), $delete_args ) );
			$deleted_result  = $wpdb->query( $prepared_delete ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL structure is internal; IDs/cutoff are bound immediately above.
			$deleted         = absint( false === $deleted_result ? 0 : $deleted_result );
			$total          += $deleted;
			$likely          = count( $ids ) >= $limit;
			if ( count( $ids ) < $limit || $deleted <= 0 ) {
				break;
			}
		}

		return array(
			'status'          => 'ok',
			'deletedOrphans'  => $total,
			'retentionDays'   => self::PRODUCT_MAP_ORPHAN_RETENTION_DAYS,
			'likelyRemaining' => $likely,
		);
	}

	/**
	 * Cleanup old Action Scheduler log rows in bulk. Actions themselves are never
	 * deleted here; only old log text is pruned.
	 *
	 * @param float $deadline Deadline.
	 * @return array
	 */
	private static function cleanup_action_scheduler_logs( $deadline ) {
		global $wpdb;

		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$logs_table    = $wpdb->prefix . 'actionscheduler_logs';
		$groups_table  = $wpdb->prefix . 'actionscheduler_groups';
		if ( ! self::table_exists( $actions_table ) || ! self::table_exists( $logs_table ) || ! self::table_exists( $groups_table ) ) {
			return array( 'status' => 'missing-table', 'deleted' => 0, 'likelyRemaining' => false );
		}
		/* Coverage audit: only Mobo's own Action Scheduler group. Other plugins'
		 * logs (WooCommerce, payment gateways) are theirs to keep or purge; orphan
		 * logs have no group and are therefore left alone. */
		$group_id = absint( $wpdb->get_var( $wpdb->prepare( "SELECT group_id FROM {$groups_table} WHERE slug = %s LIMIT 1", 'mobo-core' ) ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- trusted prefix.
		if ( $group_id <= 0 ) {
			return array( 'status' => 'no-mobo-group', 'deleted' => 0, 'likelyRemaining' => false );
		}

		$completed_cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::ACTION_COMPLETED_LOG_RETENTION_DAYS * DAY_IN_SECONDS ) );
		$failed_cutoff    = gmdate( 'Y-m-d H:i:s', time() - ( self::ACTION_FAILED_LOG_RETENTION_DAYS * DAY_IN_SECONDS ) );
		$deleted_completed = 0;
		$deleted_failed    = 0;
		$deleted_orphan    = 0;
		$likely            = false;

		if ( self::has_time( $deadline, 0.03 ) ) {
			$ids = $wpdb->get_col( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Action Scheduler table names are derived only from the trusted WordPress table prefix.
				$wpdb->prepare(
					"SELECT l.log_id FROM {$logs_table} l
					INNER JOIN {$actions_table} a ON a.action_id = l.action_id
					WHERE a.group_id = %d AND a.status IN ('complete','canceled') AND l.log_date_gmt < %s
					ORDER BY l.log_id ASC LIMIT 500",
					$group_id,
					$completed_cutoff
				)
			);
			$ids = self::normalize_ids( $ids );
			$likely = $likely || count( $ids ) >= 500;
			$deleted_completed = self::delete_ids( $logs_table, $ids, 'log_id' );
		}

		if ( self::has_time( $deadline, 0.03 ) ) {
			$ids = $wpdb->get_col( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Action Scheduler table names are derived only from the trusted WordPress table prefix.
				$wpdb->prepare(
					"SELECT l.log_id FROM {$logs_table} l
					INNER JOIN {$actions_table} a ON a.action_id = l.action_id
					WHERE a.group_id = %d AND a.status = 'failed' AND l.log_date_gmt < %s
					ORDER BY l.log_id ASC LIMIT 500",
					$group_id,
					$failed_cutoff
				)
			);
			$ids = self::normalize_ids( $ids );
			$likely = $likely || count( $ids ) >= 500;
			$deleted_failed = self::delete_ids( $logs_table, $ids, 'log_id' );
		}

		return array(
			'status'                     => 'ok',
			'deletedCompletedOrCanceled' => $deleted_completed,
			'deletedFailed'              => $deleted_failed,
			'deletedOrphan'              => $deleted_orphan,
			'completedRetentionDays'     => self::ACTION_COMPLETED_LOG_RETENTION_DAYS,
			'failedRetentionDays'        => self::ACTION_FAILED_LOG_RETENTION_DAYS,
			'orphanRetentionDays'        => self::ACTION_ORPHAN_LOG_RETENTION_DAYS,
			'likelyRemaining'            => $likely,
		);
	}

	/**
	 * Cleanup leftover legacy Mobo WP-Cron hooks with one cron-option write.
	 *
	 * Calling wp_clear_scheduled_hook() once per legacy hook can repeatedly read and
	 * rewrite the large cron option. Mobo's architecture no longer uses WP-Cron, so
	 * a single deterministic pass is both safer for performance and equivalent.
	 *
	 * @return array
	 */
	private static function cleanup_wp_cron_option() {
		$hooks = self::mobo_cron_hooks();
		$cron  = function_exists( '_get_cron_array' ) ? _get_cron_array() : get_option( 'cron', array() );
		if ( ! is_array( $cron ) ) {
			return array( 'status' => 'invalid-cron-option', 'removed' => 0 );
		}

		/* Read-only pass first: usually nothing is left and nothing is written. */
		$present = array();
		$removed = 0;
		foreach ( $cron as $timestamp => $events ) {
			if ( 'version' === $timestamp || ! is_array( $events ) ) {
				continue;
			}
			foreach ( $hooks as $hook ) {
				if ( isset( $events[ $hook ] ) ) {
					$present[ $hook ] = true;
					$removed += is_array( $events[ $hook ] ) ? count( $events[ $hook ] ) : 1;
				}
			}
		}
		if ( empty( $present ) ) {
			return array( 'status' => 'ok', 'removed' => 0, 'hooks' => $hooks );
		}

		/* Coverage audit: never rewrite the whole cron option by hand (a lost
		 * update would drop other plugins' events scheduled meanwhile). Use the
		 * WordPress API, one Mobo pass at a time. */
		if ( ! function_exists( 'wp_unschedule_hook' ) || ! class_exists( 'Mobo_Core_Lock' ) ) {
			return array( 'status' => 'skipped-no-api', 'removed' => 0, 'hooks' => $hooks );
		}
		$token = Mobo_Core_Lock::acquire( 'cron_option_cleanup', 60 );
		if ( false === $token ) {
			return array( 'status' => 'skipped-locked', 'removed' => 0, 'hooks' => $hooks );
		}
		try {
			foreach ( array_keys( $present ) as $hook ) {
				wp_unschedule_hook( $hook );
			}
		} finally {
			Mobo_Core_Lock::release( 'cron_option_cleanup', $token );
		}

		return array( 'status' => 'ok', 'removed' => absint( $removed ), 'hooks' => $hooks );
	}

	/**
	 * Delete terminal rows by status/age in short indexed chunks.
	 *
	 * @param string $table Table name.
	 * @param string $status Terminal status.
	 * @param string $cutoff UTC datetime.
	 * @param int    $max_rows Maximum rows this pass.
	 * @param float  $deadline Deadline.
	 * @return array
	 */
	private static function delete_status_before( $table, $status, $cutoff, $max_rows, $deadline ) {
		global $wpdb;

		$status   = sanitize_key( (string) $status );
		$max_rows = max( 1, absint( $max_rows ) );

		$allowed_tables = array();
		if ( class_exists( 'Mobo_Core_Sync_Event_Store' ) ) {
			$allowed_tables[] = Mobo_Core_Sync_Event_Store::table_name();
		}
		if ( class_exists( 'Mobo_Core_Image_Queue' ) ) {
			$allowed_tables[] = Mobo_Core_Image_Queue::table_name();
		}
		if ( class_exists( 'Mobo_Core_Image_Refresh_Queue' ) ) {
			$allowed_tables[] = Mobo_Core_Image_Refresh_Queue::table_name();
		}
		if ( ! in_array( (string) $table, $allowed_tables, true ) ) {
			return array( 'status' => 'invalid-table', 'deleted' => 0, 'likelyRemaining' => false );
		}

		$total  = 0;
		$likely = false;

		while ( self::has_time( $deadline, 0.02 ) && $total < $max_rows ) {
			$limit = min( self::DELETE_CHUNK_SIZE, $max_rows - $total );
			$rows  = $wpdb->query( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is restricted to the private internal whitelist immediately above.
				$wpdb->prepare(
					"DELETE FROM {$table}
					WHERE status = %s AND updated_at < %s
					ORDER BY id ASC
					LIMIT %d",
					$status,
					$cutoff,
					$limit
				)
			);
			if ( false === $rows ) {
				return array( 'status' => 'db-error', 'deleted' => $total, 'likelyRemaining' => $likely );
			}
			$rows  = absint( $rows );
			$total += $rows;
			$likely = $rows >= $limit;
			if ( $rows < $limit ) {
				break;
			}
		}

		return array( 'status' => 'ok', 'deleted' => $total, 'likelyRemaining' => $likely );
	}

	/**
	 * Delete an ID list in one SQL statement from a strict internal whitelist.
	 *
	 * @param string $table Table name.
	 * @param array  $ids IDs.
	 * @param string $id_column ID column.
	 * @return int
	 */
	private static function delete_ids( $table, $ids, $id_column = 'id' ) {
		global $wpdb;

		$ids = self::normalize_ids( $ids );
		if ( empty( $ids ) ) {
			return 0;
		}

		$allowed = array();
		if ( class_exists( 'Mobo_Core_Image_Queue' ) ) {
			$allowed[ Mobo_Core_Image_Queue::table_name() . '|id' ] = true;
		}
		if ( class_exists( 'Mobo_Core_Product_Map' ) ) {
			$allowed[ Mobo_Core_Product_Map::table_name() . '|id' ] = true;
		}
		$allowed[ $wpdb->prefix . 'actionscheduler_logs|log_id' ] = true;

		$key = (string) $table . '|' . sanitize_key( (string) $id_column );
		if ( empty( $allowed[ $key ] ) ) {
			return 0;
		}

		$id_column       = sanitize_key( (string) $id_column );
		$id_placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql             = "DELETE FROM {$table} WHERE {$id_column} IN ({$id_placeholders})";
		$deleted         = $wpdb->query( $wpdb->prepare( $sql, $ids ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Table/column pair is restricted by the strict whitelist above; IDs are %d-bound.
		return absint( false === $deleted ? 0 : $deleted );
	}

	/** @return array<int,int> */
	private static function normalize_ids( $ids ) {
		return array_values( array_unique( array_filter( array_map( 'absint', is_array( $ids ) ? $ids : array() ) ) ) );
	}

	/**
	 * Return a fair stage deadline without exceeding the global maintenance budget.
	 *
	 * @param float $overall_deadline Overall deadline.
	 * @param float $seconds Stage budget.
	 * @return float
	 */
	private static function slice_deadline( $overall_deadline, $seconds ) {
		return min( (float) $overall_deadline, microtime( true ) + max( 0.05, (float) $seconds ) );
	}

	/** @return bool */
	private static function has_time( $deadline, $reserve = 0.0 ) {
		return microtime( true ) + max( 0.0, (float) $reserve ) < (float) $deadline;
	}

	/**
	 * Mobo-related WP-Cron hooks that should not stay in wp_options:cron.
	 *
	 * @return array
	 */
	public static function mobo_cron_hooks() {
		/* 'mobo_core_queue_mobo_order_submission' is NOT listed: 10.34.77 still
		 * schedules it as the WP-Cron fallback of order submission
		 * (Mobo_Core_Checkout_Validator) with the same arguments 10.33.67 used. */
		return array(
			'mobo_core_cron',
			'mobo_core_sync_cron',
			'mobo_core_product_sync_cron',
			'mobo_core_products_sync_cron',
			'mobo_core_webhook_cron',
			'mobo_core_webhook_queue_cron',
			'mobo_core_process_webhook_queue',
			'mobo_core_run_webhooks',
			'mobo_core_update_products',
			'mobo_core_update_variants',
			'mobo_core_process_queued_mobo_orders',
			'mobo_core_read_webhook_interval',
			'mobo_core_sync_products_24_event',
			'mobo_core_sync_products_event',
			'mobo_core_sync_categories_event',
			'mobo_cron_hook',
			'mobo_sync_cron_hook',
			'mobo_webhook_cron_hook',
			'mobo_core_health_snapshot_refresh_v1',
			'mobo_core_health_snapshot_refresh_v2',
			'mobo_core_sync_health_snapshot_refresh_v1',
			'mobo_core_sync_health_snapshot_refresh_v2',
		);
	}

	/**
	 * Check whether a DB table exists.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;

		$table = (string) $table;
		if ( '' === $table ) {
			return false;
		}
		if ( array_key_exists( $table, self::$table_exists_cache ) ) {
			return (bool) self::$table_exists_cache[ $table ];
		}

		self::$table_exists_cache[ $table ] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		return (bool) self::$table_exists_cache[ $table ];
	}
}
