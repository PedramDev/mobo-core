<?php
/**
 * Bounded Product/Variation custom-storage backfill.
 *
 * The legacy mobo_product_map table is the cursor source. Backfill never scans
 * wp_postmeta globally: it reads a small ordered map batch, resolves only those
 * mapped Woo objects and mirrors their already-committed legacy state through
 * Mobo_Core_Storage_Bridge. Runtime reads remain legacy-only.
 *
 * PHP 7.4 compatible.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class Mobo_Core_Storage_Backfill {

	const MIGRATION_KEY     = 'product_variant_state_v1';
	const MIGRATION_VERSION = 1;
	const DEFAULT_BATCH     = 50;
	const MAX_BATCH         = 250;

	/** No single product may block the migration forever: quarantine after this many failures. */
	const QUARANTINE_AFTER  = 5;
	/** Backoff before the next attempt of a failing row: 30 s, 60 s, 120 s, 240 s (max 600 s). */
	const RETRY_BASE_SECONDS = 30;
	/** 10.34.78 single-array quarantine store (migrated to one option per row). */
	const QUARANTINE_OPTION = 'mobo_core_storage_backfill_quarantine';
	/** One autoload=no option per quarantined row: prefix + connection + '_' + map id. */
	const QUARANTINE_ENTRY_PREFIX = 'mobo_core_sbq_';
	const QUARANTINE_RETRY_AT_OPTION = 'mobo_core_storage_backfill_quarantine_retry_at';
	/** Retired (10.34.7x streak breaker): no longer read or written. */
	const CONSECUTIVE_OPTION   = 'mobo_core_storage_backfill_consecutive_quarantined';
	/** Open while the backfill is paused for a system-wide failure. */
	const SYSTEMIC_PROBLEM     = 'storage_backfill_systemic';
	const SYSTEMIC_OPEN_OPTION = 'mobo_core_storage_backfill_systemic_open';
	/** Already-mirrored rows (behind the cursor) re-mirrored to tell "this family" from "the system". */
	const PROBE_BEHIND         = 2;
	/** Many quarantined families: one high-severity problem, the migration still completes. */
	const DEGRADED_PROBLEM     = 'backfill_degraded';
	const DEGRADED_OPTION      = 'mobo_core_storage_backfill_degraded';
	/** Backoff cap while paused-systemic (seconds). */
	const PAUSE_MAX_SECONDS    = 600;

	/** @return string */
	private static function migration_table() {
		return Mobo_Core_Storage_Schema::table_name( 'migrations' );
	}

	/** Active durable Connection owner for this backfill lane. @return int */
	private static function connection_id() {
		return class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
	}

	/**
	 * Validate the current durable owner and, only for Default, adopt a legacy
	 * connection_id=0 cursor. Non-Default Connections get independent rows and
	 * must never inherit the pre-Multi-Connection cursor.
	 *
	 * @param int $connection_id Durable Connection id.
	 * @return bool
	 */
	private static function prepare_owner_state( $connection_id ) {
		global $wpdb;
		$connection_id = absint( $connection_id );
		if ( $connection_id <= 0 || ! class_exists( 'Mobo_Core_Connection_Repository' ) || ! Mobo_Core_Connection_Repository::table_exists() ) { return false; }
		$row = Mobo_Core_Connection_Repository::get_by_id( $connection_id );
		if ( ! is_array( $row ) || empty( $row['is_enabled'] ) ) { return false; }
		if ( empty( $row['is_default'] ) ) { return true; }
		if ( ! class_exists( 'Mobo_Core_Connection_Context' ) || ! method_exists( 'Mobo_Core_Connection_Context', 'legacy_default_owner_allowed' ) || ! Mobo_Core_Connection_Context::legacy_default_owner_allowed() ) { return false; }

		$table = self::migration_table();
		$owned = absint( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE connection_id=%d AND migration_key=%s LIMIT 1", $connection_id, self::MIGRATION_KEY ) ) );
		if ( $owned > 0 ) { return true; }
		$legacy = absint( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE connection_id=0 AND migration_key=%s ORDER BY id ASC LIMIT 1", self::MIGRATION_KEY ) ) );
		if ( $legacy <= 0 ) { return true; }
		return false !== $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET connection_id=%d WHERE id=%d AND connection_id=0", $connection_id, $legacy ) );
	}

	/**
	 * Create the durable migration row without doing any catalog work.
	 * Existing progress for the same migration version is preserved.
	 *
	 * @return bool
	 */
	public static function schedule() {
		global $wpdb;

		if ( ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready() ) {
			return false;
		}

		$connection_id = self::connection_id();
		if ( $connection_id <= 0 || ! self::prepare_owner_state( $connection_id ) ) { return false; }
		$table = self::migration_table();
		$now   = current_time( 'mysql', true );
		$sql   = "INSERT INTO {$table}
			(connection_id, migration_key, migration_version, status, cursor_bigint, cursor_text, attempt_count, last_error, created_at, updated_at)
			VALUES (%d, %s, %d, 'pending', 0, '0', 0, NULL, %s, %s)
			ON DUPLICATE KEY UPDATE
				status = IF(migration_version < VALUES(migration_version), 'pending', status),
				cursor_bigint = IF(migration_version < VALUES(migration_version), 0, cursor_bigint),
				cursor_text = IF(migration_version < VALUES(migration_version), '0', cursor_text),
				attempt_count = IF(migration_version < VALUES(migration_version), 0, attempt_count),
				last_error = IF(migration_version < VALUES(migration_version), NULL, last_error),
				started_at = IF(migration_version < VALUES(migration_version), NULL, started_at),
				completed_at = IF(migration_version < VALUES(migration_version), NULL, completed_at),
				updated_at = IF(migration_version < VALUES(migration_version), VALUES(updated_at), updated_at),
				migration_version = GREATEST(migration_version, VALUES(migration_version))";

		$result = $wpdb->query( $wpdb->prepare( $sql, $connection_id, self::MIGRATION_KEY, self::MIGRATION_VERSION, $now, $now ) );
		return false !== $result;
	}

	/**
	 * Whether the current runtime is allowed to advance backfill.
	 *
	 * Backfill is deliberately dormant in legacy mode. This guarantees that a
	 * customer who has not entered the dual-write rollout pays no catalog-walk
	 * cost and prevents a one-time backfill from immediately becoming stale.
	 *
	 * @return bool
	 */
	public static function should_run() {
		return class_exists( 'Mobo_Core_Storage_Mode' )
			&& Mobo_Core_Storage_Mode::writes_custom()
			&& class_exists( 'Mobo_Core_Storage_Schema' )
			&& Mobo_Core_Storage_Schema::is_ready()
			&& class_exists( 'Mobo_Core_Product_Map' )
			&& Mobo_Core_Product_Map::table_exists();
	}

	/**
	 * Return compact durable progress for health/tests.
	 *
	 * @return array
	 */
	public static function get_status() {
		global $wpdb;

		$base = array(
			'connectionId'     => self::connection_id(),
			'migrationKey'     => self::MIGRATION_KEY,
			'migrationVersion' => self::MIGRATION_VERSION,
			'status'           => 'unavailable',
			'cursor'           => 0,
			'gaps'             => 0,
			'attemptCount'     => 0,
			'lastError'        => '',
			'startedAt'        => '',
			'completedAt'      => '',
			'updatedAt'        => '',
			'runnable'         => self::should_run(),
		);

		if ( ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready() ) {
			$base['status'] = 'schema-unavailable';
			return $base;
		}

		$connection_id = self::connection_id();
		if ( $connection_id <= 0 || ! self::prepare_owner_state( $connection_id ) ) { $base['status'] = 'owner-unavailable'; return $base; }
		$table = self::migration_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE connection_id=%d AND migration_key = %s LIMIT 1", $connection_id, self::MIGRATION_KEY ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			$base['status'] = 'not-scheduled';
			return $base;
		}

		$base['status']       = sanitize_key( (string) ( isset( $row['status'] ) ? $row['status'] : 'pending' ) );
		$base['cursor']       = absint( isset( $row['cursor_bigint'] ) ? $row['cursor_bigint'] : 0 );
		$base['gaps']         = absint( isset( $row['cursor_text'] ) ? $row['cursor_text'] : 0 );
		$base['attemptCount'] = absint( isset( $row['attempt_count'] ) ? $row['attempt_count'] : 0 );
		$base['lastError']    = sanitize_text_field( (string) ( isset( $row['last_error'] ) ? $row['last_error'] : '' ) );
		$base['startedAt']    = sanitize_text_field( (string) ( isset( $row['started_at'] ) ? $row['started_at'] : '' ) );
		$base['completedAt']  = sanitize_text_field( (string) ( isset( $row['completed_at'] ) ? $row['completed_at'] : '' ) );
		$base['updatedAt']    = sanitize_text_field( (string) ( isset( $row['updated_at'] ) ? $row['updated_at'] : '' ) );
		/* Quarantined rows are counted apart from real gaps (they resolve). */
		$base['quarantinedGaps'] = self::quarantined_count();
		return $base;
	}

	/**
	 * Process at most one ordered legacy-map batch.
	 *
	 * The unit of failure is the PRODUCT FAMILY (the parent and its variations,
	 * by parent_remote_guid). A failing head row is retried with backoff; when
	 * it exhausts QUARANTINE_AFTER attempts, 1-2 rows that already mirrored
	 * (behind the cursor) are re-mirrored (idempotent):
	 *  - they mirror -> the failure is this family's: the whole family is
	 *    quarantined (legacy data kept, posts marked so physical cleanup keeps
	 *    their legacy rows, problem recorded, retried later) and the cursor moves
	 *    past it;
	 *  - they fail too -> the system is broken right now: paused-systemic (no
	 *    attempts burned, nothing quarantined, backoff capped at 10 min, the same
	 *    head and probe retried); the first proof of recovery resumes and
	 *    resolves the problem. paused-systemic is never terminal.
	 * Many quarantined families raise one backfill_degraded problem; the
	 * migration still completes (runtime reads fall back to legacy for objects
	 * without a Custom row).
	 *
	 * @param int  $limit             Maximum map rows for this invocation.
	 * @param bool $trusted_pre_fence Migration pre-fence legacy-read scope.
	 * @return array
	 */
	public static function process_batch( $limit = self::DEFAULT_BATCH, $trusted_pre_fence = false ) {
		global $wpdb;

		$limit = max( 1, min( self::MAX_BATCH, absint( $limit ) ) );
		$result = array(
			'success'   => true,
			'status'    => 'dormant',
			'processed' => 0,
			'mirrored'  => 0,
			'skipped'   => 0,
			'quarantined' => 0,
			'failed'    => 0,
			'gaps'      => 0,
			'cursor'    => 0,
			'remaining' => false,
		);

		if ( ! self::should_run() ) {
			$status = self::get_status();
			$result['status']    = Mobo_Core_Storage_Mode::writes_custom() ? 'blocked' : 'dormant';
			$result['cursor']    = absint( isset( $status['cursor'] ) ? $status['cursor'] : 0 );
			$result['gaps']      = absint( isset( $status['gaps'] ) ? $status['gaps'] : 0 );
			$result['remaining'] = ! in_array( sanitize_key( (string) ( isset( $status['status'] ) ? $status['status'] : '' ) ), array( 'completed', 'completed-gaps' ), true );
			return $result;
		}

		if ( ! self::schedule() ) {
			$result['success'] = false;
			$result['status']  = 'schedule-failed';
			$result['failed']  = 1;
			return $result;
		}

		$connection_id = self::connection_id();
		if ( $connection_id <= 0 || ! self::prepare_owner_state( $connection_id ) ) { $result['success']=false; $result['status']='owner-unavailable'; $result['failed']=1; return $result; }
		$migration_table = self::migration_table();
		$state = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$migration_table} WHERE connection_id=%d AND migration_key = %s LIMIT 1", $connection_id, self::MIGRATION_KEY ), ARRAY_A );
		if ( ! is_array( $state ) ) {
			$result['success'] = false;
			$result['status']  = 'state-missing';
			$result['failed']  = 1;
			return $result;
		}

		$status = sanitize_key( (string) ( isset( $state['status'] ) ? $state['status'] : 'pending' ) );
		$cursor = absint( isset( $state['cursor_bigint'] ) ? $state['cursor_bigint'] : 0 );
		$gaps   = absint( isset( $state['cursor_text'] ) ? $state['cursor_text'] : 0 );
		$result['cursor'] = $cursor;
		$result['gaps']   = $gaps;

		if ( in_array( $status, array( 'completed', 'completed-gaps' ), true ) ) {
			$result['status']    = $status;
			$result['remaining'] = false;
			return $result;
		}

		/* A failing row is retried with backoff, not on every kick. */
		$failed_attempts = absint( isset( $state['attempt_count'] ) ? $state['attempt_count'] : 0 );
		if ( 'blocked-systemic' === $status ) {
			$status = 'paused-systemic'; // 10.34.7x name.
		}
		if ( in_array( $status, array( 'retry', 'paused-systemic' ), true ) && $failed_attempts > 0 ) {
			$next_retry_at = self::next_retry_at( $failed_attempts, (string) ( isset( $state['updated_at'] ) ? $state['updated_at'] : '' ) );
			if ( $next_retry_at > time() ) {
				$result['status']      = 'retry-wait';
				$result['remaining']   = true;
				$result['nextRetryAt'] = $next_retry_at;
				$result['attempts']    = $failed_attempts;
				return $result;
			}
		}

		$map_table = Mobo_Core_Product_Map::table_name();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, remote_guid, wp_post_id, object_type, parent_remote_guid, last_hash, sync_incomplete
				 FROM {$map_table}
				 WHERE connection_id=%d AND id > %d AND object_type IN (%s, %s)
				 ORDER BY id ASC
				 LIMIT %d",
				$connection_id,
				$cursor,
				Mobo_Core_Product_Map::TYPE_PRODUCT,
				Mobo_Core_Product_Map::TYPE_VARIATION,
				$limit
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			$final_status = ( $gaps + self::quarantined_count() ) > 0 ? 'completed-gaps' : 'completed';
			self::persist_progress( $cursor, $gaps, $final_status, '', true, false );
			$result['status']    = $final_status;
			$result['remaining'] = false;
			return $result;
		}

		/* Prime only the bounded Post objects used by this backfill unit. Do not load
		 * full postmeta for the page: bridge reads remain authoritative and the small
		 * unit size keeps sudden host termination replay-safe. Post-object priming
		 * removes repeated type/status/parent queries without creating a large retained
		 * meta cache across a multi-iteration Cron slice. */
		$post_ids = array_values( array_unique( array_filter( array_map( 'absint', wp_list_pluck( $rows, 'wp_post_id' ) ) ) ) );
		if ( ! empty( $post_ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $post_ids, false, false );
		}
		/* MIGOPT09: bulk-prime only this bounded 100-row unit's Legacy postmeta.
		 * WordPress otherwise lazy-loads the full meta cache once per object, which
		 * creates avoidable query fan-out. The cache is explicitly released in the
		 * finally block below so a fast multi-iteration Cron slice cannot retain one
		 * completed unit after another until request shutdown. */
		if ( ! empty( $post_ids ) ) {
			update_meta_cache( 'post', $post_ids );
		}

		$started = ! empty( $state['started_at'] );
		$legacy_scope = (bool) $trusted_pre_fence
			&& class_exists( 'Mobo_Core_Storage_Bridge' )
			&& method_exists( 'Mobo_Core_Storage_Bridge', 'begin_migration_pre_fence_legacy_reads' );
		if ( $legacy_scope ) {
			Mobo_Core_Storage_Bridge::begin_migration_pre_fence_legacy_reads();
		}
		try {
		$quarantine = self::quarantine_index();
		foreach ( array_values( $rows ) as $row ) {
			$row_id = absint( isset( $row['id'] ) ? $row['id'] : 0 );
			if ( $row_id <= 0 ) {
				continue;
			}
			$family = self::family_guid( $row );
			$fkey   = '' !== $family ? self::family_key( $family ) : '';
			if ( ( '' !== $fkey && isset( $quarantine['families'][ $fkey ] ) ) || isset( $quarantine['rows'][ $row_id ] ) ) {
				/* A member of a quarantined family: no attempt; the family is retried as a whole later. */
				$cursor = $row_id;
				$result['processed']++;
				$result['skipped']++;
				continue;
			}
			$outcome = self::try_mirror_row( $row );
			if ( 'residue' === $outcome || 'gap' === $outcome ) {
				/* Deleted/trash/retargeted rows are legacy residue; an invalid identity is a gap. */
				if ( 'gap' === $outcome ) {
					$gaps++;
				}
				$cursor = $row_id;
				$result['processed']++;
				$result['skipped']++;
				continue;
			}
			if ( 'mirrored' === $outcome ) {
				if ( 'paused-systemic' === $status ) {
					self::resolve_systemic_problem(); // Proof of recovery.
					$status = 'running';
				}
				$cursor = $row_id;
				$result['processed']++;
				$result['mirrored']++;
				continue;
			}

			$guid        = sanitize_text_field( (string) ( isset( $row['remote_guid'] ) ? $row['remote_guid'] : '' ) );
			$object_type = sanitize_key( (string) ( isset( $row['object_type'] ) ? $row['object_type'] : '' ) );
			/* Still paused until a proof of recovery (a mirror): rows skipped as
			 * residue/gaps/quarantined members do not end the pause (no flapping). */
			$paused      = 'paused-systemic' === $status && 0 === $result['mirrored'];
			/* Consecutive failures of THIS head row (earlier rows of this batch
			 * succeeded -> it is its first failure). While paused, attempt_count
			 * holds the pause rounds and the head counts as exhausted. */
			$attempt = 0 === $result['processed'] ? $failed_attempts + 1 : 1;
			if ( $paused || $attempt >= self::QUARANTINE_AFTER ) {
				$probe = self::deadline_ok() ? self::probe_behind( $connection_id, $row_id, $family, $quarantine ) : 'deadline';
				if ( 'deadline' === $probe ) {
					/* Out of time before a probe: save without burning an attempt. */
					self::persist_progress( $cursor, $gaps, $paused ? 'paused-systemic' : 'retry', sprintf( 'Custom-storage backfill: %s %s at legacy map id %d waits for a probe (request deadline).', $object_type, $guid, $row_id ), false, false, false, $failed_attempts );
					$result['success']   = false;
					$result['status']    = 'retry-deadline';
					$result['cursor']    = $cursor;
					$result['gaps']      = $gaps;
					$result['remaining'] = true;
					$result['attempts']  = $failed_attempts;
					return $result;
				}
				if ( 'all-failed' === $probe ) {
					/* The system is broken right now: pause, never quarantine on. */
					$rounds  = $paused ? $failed_attempts + 1 : 1;
					$message = sprintf( 'Custom-storage backfill paused: %s %s at legacy map id %d fails and rows that already mirrored fail too (a system-wide cause); retried automatically.', $object_type, $guid, $row_id );
					self::persist_progress( $cursor, $gaps, 'paused-systemic', $message, false, false, false, $rounds );
					self::record_systemic_problem( $message );
					$result['success']     = false;
					$result['status']      = 'paused-systemic';
					$result['failed']      = 1;
					$result['cursor']      = $cursor;
					$result['gaps']        = $gaps;
					$result['remaining']   = true;
					$result['attempts']    = $rounds;
					$result['nextRetryAt'] = self::next_retry_at( $rounds, gmdate( 'Y-m-d H:i:s' ) );
					return $result;
				}
				if ( 'mirrored' === $probe && 'paused-systemic' === $status ) {
					self::resolve_systemic_problem(); // Proof of recovery: the probe mirrored.
				}
				/* This family alone fails: quarantine all of it and move past it. */
				self::quarantine_family( $connection_id, $family, $row, $paused ? self::QUARANTINE_AFTER : $attempt );
				if ( '' !== $fkey ) {
					$quarantine['families'][ $fkey ] = true;
				} else {
					$quarantine['rows'][ $row_id ] = true;
				}
				$status = 'running';
				$cursor = $row_id;
				$result['processed']++;
				$result['skipped']++;
				$result['quarantined'] = absint( $result['quarantined'] ?? 0 ) + 1;
				$failed_attempts = 0;
				continue;
			}
			$message = sprintf( 'Custom-storage backfill failed for %s %s at legacy map id %d (attempt %d of %d before its product family is quarantined).', $object_type, $guid, $row_id, $attempt, self::QUARANTINE_AFTER );
			self::persist_progress( $cursor, $gaps, 'retry', $message, false, true, false, $attempt );
			$result['success']     = false;
			$result['status']      = 'retry';
			$result['failed']      = 1;
			$result['cursor']      = $cursor;
			$result['gaps']        = $gaps;
			$result['remaining']   = true;
			$result['attempts']    = $attempt;
			$result['nextRetryAt'] = self::next_retry_at( $attempt, gmdate( 'Y-m-d H:i:s' ) );
			return $result;
		}
		} finally {
			if ( $legacy_scope ) {
				Mobo_Core_Storage_Bridge::end_migration_pre_fence_legacy_reads();
			}
			/* Keep cache lifetime equal to the durable Backfill unit. Replays after a
			 * kill still rebuild from Legacy, while successful units do not accumulate
			 * heavy wp_postmeta caches across the rest of the Cron request. */
			foreach ( $post_ids as $post_id ) {
				$post_id = absint( $post_id );
				if ( $post_id > 0 ) { wp_cache_delete( $post_id, 'post_meta' ); }
			}
		}

		$remaining = count( $rows ) >= $limit;
		$next_status = $remaining ? 'running' : ( ( $gaps + self::quarantined_count() ) > 0 ? 'completed-gaps' : 'completed' );
		self::persist_progress( $cursor, $gaps, $next_status, '', ! $remaining, false, ! $started );

		$result['status']    = $next_status;
		$result['cursor']    = $cursor;
		$result['gaps']      = $gaps;
		$result['remaining'] = $remaining;
		return $result;
	}

	/**
	 * Resolve a variation's parent GUID without catalog-wide queries.
	 *
	 * @param array $row Legacy map row.
	 * @param int   $variation_id Variation post ID.
	 * @return string
	 */
	private static function resolve_parent_guid( $row, $variation_id ) {
		global $wpdb;

		$parent_guid = sanitize_text_field( (string) ( isset( $row['parent_remote_guid'] ) ? $row['parent_remote_guid'] : '' ) );
		if ( class_exists( 'Mobo_Core_Remote_Identity_Policy' ) && Mobo_Core_Remote_Identity_Policy::is_valid( $parent_guid ) ) {
			return $parent_guid;
		}

		$parent_id = absint( wp_get_post_parent_id( absint( $variation_id ) ) );
		if ( $parent_id <= 0 ) {
			return '';
		}

		$parent_guid = sanitize_text_field( (string) get_post_meta( $parent_id, 'product_guid', true ) );
		if ( Mobo_Core_Remote_Identity_Policy::is_valid( $parent_guid ) ) {
			return $parent_guid;
		}

		$map_table = Mobo_Core_Product_Map::table_name();
		$parent_guid = sanitize_text_field(
			(string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT remote_guid FROM {$map_table} WHERE connection_id=%d AND wp_post_id = %d AND object_type = %s ORDER BY id DESC LIMIT 1",
					self::connection_id(),
					$parent_id,
					Mobo_Core_Product_Map::TYPE_PRODUCT
				)
			)
		);
		return Mobo_Core_Remote_Identity_Policy::is_valid( $parent_guid ) ? $parent_guid : '';
	}

	/**
	 * Persist one durable cursor checkpoint.
	 *
	 * @return bool
	 */
	/** @return int Unix time of the next allowed attempt after $attempts consecutive failures (cap 10 min). */
	private static function next_retry_at( $attempts, $updated_at_gmt ) {
		$attempts = max( 1, min( 20, absint( $attempts ) ) );
		$delay    = min( self::PAUSE_MAX_SECONDS, self::RETRY_BASE_SECONDS * (int) pow( 2, $attempts - 1 ) );
		$last     = '' !== trim( (string) $updated_at_gmt ) ? strtotime( (string) $updated_at_gmt . ' UTC' ) : 0;
		return ( false === $last || $last <= 0 ) ? 0 : $last + $delay;
	}

	/** @return bool Time left for one probe (no deadline helper -> unlimited). */
	private static function deadline_ok() {
		return ! class_exists( 'Mobo_Core_Request_Deadline' ) || Mobo_Core_Request_Deadline::has_time( 3.0 );
	}

	/**
	 * Mirror one legacy map row.
	 *
	 * @return string residue | gap | mirrored | failed
	 */
	private static function try_mirror_row( $row ) {
		$guid        = sanitize_text_field( (string) ( isset( $row['remote_guid'] ) ? $row['remote_guid'] : '' ) );
		$post_id     = absint( isset( $row['wp_post_id'] ) ? $row['wp_post_id'] : 0 );
		$object_type = sanitize_key( (string) ( isset( $row['object_type'] ) ? $row['object_type'] : '' ) );
		$incomplete  = ! empty( $row['sync_incomplete'] );
		$expected_type  = Mobo_Core_Product_Map::TYPE_VARIATION === $object_type ? 'product_variation' : 'product';
		$current_type   = $post_id > 0 ? get_post_type( $post_id ) : false;
		$current_status = $post_id > 0 ? sanitize_key( (string) get_post_status( $post_id ) ) : '';
		if ( $post_id <= 0 || $current_type !== $expected_type || in_array( $current_status, array( 'trash', 'auto-draft' ), true ) ) {
			return 'residue';
		}
		if ( ! class_exists( 'Mobo_Core_Remote_Identity_Policy' ) || ! Mobo_Core_Remote_Identity_Policy::is_valid( $guid ) ) {
			return 'gap';
		}
		if ( Mobo_Core_Product_Map::TYPE_PRODUCT === $object_type ) {
			return Mobo_Core_Storage_Bridge::mirror_product_legacy_state( $guid, $post_id, $incomplete ) ? 'mirrored' : 'failed';
		}
		if ( Mobo_Core_Product_Map::TYPE_VARIATION === $object_type ) {
			$parent_guid = self::resolve_parent_guid( $row, $post_id );
			if ( '' === $parent_guid ) {
				return 'gap';
			}
			return Mobo_Core_Storage_Bridge::mirror_variant_legacy_state( $guid, $post_id, $parent_guid, $incomplete ) ? 'mirrored' : 'failed';
		}
		return 'residue';
	}

	/** @return string Product family GUID of a map row (the parent GUID; '' if unknown). */
	private static function family_guid( $row ) {
		$type = sanitize_key( (string) ( $row['object_type'] ?? '' ) );
		if ( Mobo_Core_Product_Map::TYPE_VARIATION === $type ) {
			$parent = sanitize_text_field( (string) ( $row['parent_remote_guid'] ?? '' ) );
			if ( '' === $parent && absint( $row['wp_post_id'] ?? 0 ) > 0 ) {
				$parent = self::resolve_parent_guid( $row, absint( $row['wp_post_id'] ) );
			}
			return $parent;
		}
		return sanitize_text_field( (string) ( $row['remote_guid'] ?? '' ) );
	}

	/** @return string Stable option-safe key of a product family. */
	private static function family_key( $family_guid ) {
		return 'f' . md5( strtolower( (string) $family_guid ) );
	}

	/** @return string Option name of one quarantine entry (a family key or a legacy map id). */
	private static function entry_option( $connection_id, $key ) {
		return self::QUARANTINE_ENTRY_PREFIX . absint( $connection_id ) . '_' . sanitize_key( (string) $key );
	}

	/** @return array{families:array<string,bool>,rows:array<int,bool>} Quarantined families (and 10.34.7x single rows) of this Connection. */
	private static function quarantine_index() {
		global $wpdb;
		self::migrate_array_store();
		$prefix = self::QUARANTINE_ENTRY_PREFIX . self::connection_id() . '_';
		$names  = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 5000", $wpdb->esc_like( $prefix ) . '%' ) );
		$out    = array( 'families' => array(), 'rows' => array() );
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			$key = substr( (string) $name, strlen( $prefix ) );
			if ( ctype_digit( $key ) ) {
				$out['rows'][ absint( $key ) ] = true;
			} elseif ( '' !== $key ) {
				$out['families'][ $key ] = true;
			}
		}
		return $out;
	}

	/** @return array<int,array> All map rows of a product family (bounded). */
	private static function family_members( $connection_id, $family_guid ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, remote_guid, wp_post_id, object_type, parent_remote_guid, sync_incomplete FROM ' . Mobo_Core_Product_Map::table_name() . " WHERE connection_id = %d AND ( ( object_type = %s AND remote_guid = %s ) OR ( object_type = %s AND parent_remote_guid = %s ) ) ORDER BY id ASC LIMIT 500", absint( $connection_id ), Mobo_Core_Product_Map::TYPE_PRODUCT, (string) $family_guid, Mobo_Core_Product_Map::TYPE_VARIATION, (string) $family_guid ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Re-mirror up to PROBE_BEHIND rows that already mirrored (behind the cursor,
	 * other families, not quarantined). Idempotent: the repository upserts with
	 * revision guards. With nothing behind (the store's first rows), rows ahead of
	 * other families are used. The request deadline is checked before each probe.
	 *
	 * @return string mirrored (not systemic) | all-failed | none | deadline
	 */
	private static function probe_behind( $connection_id, $head_id, $family, $quarantine ) {
		global $wpdb;
		$table = Mobo_Core_Product_Map::table_name();
		$sets  = array(
			array( 'id < %d', 'DESC' ),
			array( 'id > %d', 'ASC' ),
		);
		$attempted = 0;
		foreach ( $sets as $set ) {
			$candidates = $wpdb->get_results( $wpdb->prepare( "SELECT id, remote_guid, wp_post_id, object_type, parent_remote_guid, sync_incomplete FROM {$table} WHERE connection_id = %d AND {$set[0]} AND object_type IN (%s, %s) ORDER BY id {$set[1]} LIMIT 20", absint( $connection_id ), absint( $head_id ), Mobo_Core_Product_Map::TYPE_PRODUCT, Mobo_Core_Product_Map::TYPE_VARIATION ), ARRAY_A );
			foreach ( is_array( $candidates ) ? $candidates : array() as $candidate ) {
				$cfamily = self::family_guid( $candidate );
				if ( '' !== $family && 0 === strcasecmp( $cfamily, $family ) ) {
					continue; // Siblings say nothing about the system.
				}
				if ( ( '' !== $cfamily && isset( $quarantine['families'][ self::family_key( $cfamily ) ] ) ) || isset( $quarantine['rows'][ absint( $candidate['id'] ) ] ) ) {
					continue;
				}
				if ( ! self::deadline_ok() ) {
					return 'deadline';
				}
				$outcome = self::try_mirror_row( $candidate );
				if ( 'mirrored' === $outcome ) {
					return 'mirrored';
				}
				if ( 'failed' === $outcome && ++$attempted >= self::PROBE_BEHIND ) {
					return 'all-failed';
				}
			}
			if ( $attempted > 0 ) {
				return 'all-failed';
			}
		}
		/* Nothing to compare with: never call one family "systemic". */
		return 'none';
	}

	/** Paused for a system-wide failure: one problem record (upserted). */
	private static function record_systemic_problem( $message ) {
		update_option( self::SYSTEMIC_OPEN_OPTION, time(), false );
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		Mobo_Core_Problem_Report::record(
			self::SYSTEMIC_PROBLEM,
			array(
				'severity'    => 'error',
				'scope'       => 'storage',
				'object_type' => 'site',
				'object_id'   => 'backfill_systemic',
				'title'       => 'انتقال محصولات به ذخیره‌سازی جدید موقتاً متوقف شد: حتی محصولاتی که قبلاً منتقل شده بودند دوباره منتقل نمی‌شوند (علت عمومی، مثلاً پایگاه داده)؛ چیزی کنار گذاشته نمی‌شود و به محض رفع علت خودکار ادامه می‌یابد',
				'detail'      => substr( (string) $message, 0, 500 ),
				'data'        => array( 'quarantined' => self::quarantined_count() ),
			)
		);
	}

	/** Close the systemic problem - only on proof of recovery (a mirror or a probe that mirrored). */
	private static function resolve_systemic_problem() {
		if ( false === get_option( self::SYSTEMIC_OPEN_OPTION, false ) ) {
			return;
		}
		delete_option( self::SYSTEMIC_OPEN_OPTION );
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::resolve( self::SYSTEMIC_PROBLEM, 'backfill_systemic' );
		}
	}

	/** @return int Product families of this Connection (product map rows of type product). */
	private static function family_count( $connection_id ) {
		global $wpdb;
		return absint( $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Mobo_Core_Product_Map::table_name() . ' WHERE connection_id = %d AND object_type = %s', absint( $connection_id ), Mobo_Core_Product_Map::TYPE_PRODUCT ) ) );
	}

	/**
	 * More than max(10, 1 % of families) quarantined: ONE high-severity
	 * backfill_degraded problem (the Backend gate may hold the site for review);
	 * the migration still completes. Resolved when the count drops back.
	 */
	private static function refresh_degraded( $connection_id ) {
		$count     = self::quarantined_count();
		$threshold = max( 10, (int) ceil( self::family_count( $connection_id ) * 0.01 ) );
		$open      = false !== get_option( self::DEGRADED_OPTION, false );
		if ( $count > $threshold && ! $open ) {
			update_option( self::DEGRADED_OPTION, time(), false );
			if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
				Mobo_Core_Problem_Report::record(
					self::DEGRADED_PROBLEM,
					array(
						'severity'    => 'error',
						'scope'       => 'storage',
						'object_type' => 'site',
						'object_id'   => 'backfill_degraded',
						'title'       => sprintf( '%d محصول (با تنوع‌هایشان) به ذخیره‌سازی جدید منتقل نشدند و کنار گذاشته شدند (بیش از %d)؛ ارتقا کامل می‌شود و این محصولات از داده‌های قبلی خوانده می‌شوند، ولی بررسی لازم است', $count, $threshold ),
						'detail'      => 'Many product families were quarantined by the custom-storage backfill; the migration completes, runtime reads fall back to legacy for them.',
						'data'        => array( 'quarantinedFamilies' => $count, 'threshold' => $threshold ),
					)
				);
			}
		} elseif ( $count <= $threshold && $open ) {
			delete_option( self::DEGRADED_OPTION );
			if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
				Mobo_Core_Problem_Report::resolve( self::DEGRADED_PROBLEM, 'backfill_degraded' );
			}
		}
	}

	/**
	 * Quarantine a whole product family: legacy data untouched, every member post
	 * marked (physical cleanup keeps its legacy rows; runtime reads fall back to
	 * legacy without a Custom row), one problem with the reason and the legacy
	 * map ids, retried later by retry_quarantined(). One option per family; a
	 * repeated quarantine merges (keeps its first time and retries).
	 */
	private static function quarantine_family( $connection_id, $family_guid, $head_row, $attempts ) {
		$members = '' !== $family_guid ? self::family_members( $connection_id, $family_guid ) : array();
		if ( empty( $members ) ) {
			$members = array( $head_row );
		}
		$head_guid = sanitize_text_field( (string) ( $head_row['remote_guid'] ?? '' ) );
		$head_post = absint( $head_row['wp_post_id'] ?? 0 );
		$reason    = self::bridge_failure_reason( $head_guid, $head_post );
		$list      = array();
		foreach ( array_slice( $members, 0, 300 ) as $member ) {
			$list[] = array(
				'mapId'      => absint( $member['id'] ?? 0 ),
				'guid'       => substr( sanitize_text_field( (string) ( $member['remote_guid'] ?? '' ) ), 0, 191 ),
				'postId'     => absint( $member['wp_post_id'] ?? 0 ),
				'objectType' => sanitize_key( (string) ( $member['object_type'] ?? '' ) ),
				'parentGuid' => substr( sanitize_text_field( (string) ( $member['parent_remote_guid'] ?? '' ) ), 0, 191 ),
				'incomplete' => ! empty( $member['sync_incomplete'] ) ? 1 : 0,
			);
		}
		$key   = '' !== $family_guid ? self::family_key( $family_guid ) : (string) absint( $head_row['id'] ?? 0 );
		$entry = array(
			'familyKey'    => $key,
			'familyGuid'   => substr( (string) $family_guid, 0, 191 ),
			'mapId'        => absint( $head_row['id'] ?? 0 ),
			'guid'         => $head_guid,
			'postId'       => $head_post,
			'objectType'   => sanitize_key( (string) ( $head_row['object_type'] ?? '' ) ),
			'members'      => $list,
			'memberCount'  => count( $members ),
			'connectionId' => absint( $connection_id ),
			'reason'       => $reason,
			'attempts'     => absint( $attempts ),
			'at'           => time(),
			'retries'      => 0,
		);
		$name = self::entry_option( $connection_id, $key );
		if ( ! add_option( $name, $entry, '', false ) ) {
			$stored = get_option( $name, array() );
			if ( is_array( $stored ) ) {
				$entry['at']      = absint( $stored['at'] ?? $entry['at'] );
				$entry['retries'] = absint( $stored['retries'] ?? 0 );
			}
			$entry['lastAt'] = time();
			update_option( $name, $entry, false );
		}
		if ( class_exists( 'Mobo_Core_Migration_Quarantine' ) ) {
			foreach ( $list as $member ) {
				if ( $member['postId'] > 0 ) {
					Mobo_Core_Migration_Quarantine::mark( $member['postId'], 'backfill', 'mirror_failed', 'family ' . substr( (string) $family_guid, 0, 60 ) );
				}
			}
		}
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::record(
				'storage_backfill_quarantined',
				array(
					'severity'    => 'warn',
					'scope'       => 'storage',
					'object_type' => 'site',
					'object_id'   => 'backfill_' . $key,
					'title'       => sprintf( 'محصول «%s» با %d ردیف (شناسه نگاشت %d) پس از %d تلاش ناموفق به ذخیره‌سازی جدید منتقل نشد و کنار گذاشته شد تا ارتقا متوقف نماند؛ داده‌های قبلی آن دست‌نخورده است، از همان خوانده می‌شود و بعداً خودکار دوباره تلاش می‌شود (علت: %s)', '' !== $family_guid ? $family_guid : $head_guid, count( $members ), $entry['mapId'], $entry['attempts'], $reason ),
					'detail'      => 'Custom-storage backfill quarantined one product family after repeated mirror failures; legacy data untouched; retried by the bounded repair path.',
					'data'        => array( 'familyGuid' => $entry['familyGuid'], 'mapId' => $entry['mapId'], 'memberCount' => $entry['memberCount'], 'reason' => $reason, 'attempts' => $entry['attempts'] ),
				)
			);
		}
		self::refresh_degraded( $connection_id );
	}

	/** @return string The storage bridge's recorded reason for this object, or a generic one. */
	private static function bridge_failure_reason( $guid, $post_id ) {
		$raw = null;
		if ( class_exists( 'Mobo_Core_State_Store' ) && Mobo_Core_State_Store::is_available() ) {
			$raw = Mobo_Core_State_Store::get( 'mobo_core_storage_dual_write_last_error', null );
		}
		if ( null === $raw ) {
			$raw = get_option( 'mobo_core_storage_dual_write_last_error', '' );
		}
		$decoded = is_string( $raw ) ? json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : null );
		if ( is_array( $decoded ) && (string) ( $decoded['guid'] ?? '' ) === (string) $guid && absint( $decoded['objectId'] ?? 0 ) === absint( $post_id ) && '' !== (string) ( $decoded['message'] ?? '' ) ) {
			return sanitize_key( (string) $decoded['message'] );
		}
		return 'mirror_failed';
	}

	/** Move the 10.34.78 single-array store into per-row options (once). */
	private static function migrate_array_store() {
		$legacy = get_option( self::QUARANTINE_OPTION, false );
		if ( false === $legacy ) {
			return;
		}
		foreach ( is_array( $legacy ) ? $legacy : array() as $entry ) {
			if ( is_array( $entry ) && absint( $entry['mapId'] ?? 0 ) > 0 ) {
				$name = self::entry_option( absint( $entry['connectionId'] ?? 0 ), absint( $entry['mapId'] ) );
				if ( false === get_option( $name, false ) ) {
					add_option( $name, $entry, '', false );
				}
			}
		}
		delete_option( self::QUARANTINE_OPTION );
	}

	/** @return string LIKE pattern for this Connection's quarantine entries. */
	private static function entry_like() {
		global $wpdb;
		return $wpdb->esc_like( self::QUARANTINE_ENTRY_PREFIX . self::connection_id() . '_' ) . '%';
	}

	/** @return int Quarantined product families (plus 10.34.7x single rows) of the current Connection. */
	public static function quarantined_count() {
		global $wpdb;
		self::migrate_array_store();
		return absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", self::entry_like() ) ) );
	}

	/**
	 * @param int $limit Entries returned (oldest first).
	 * @return array<string,array> Quarantine entries keyed by family key (or legacy map id).
	 */
	public static function quarantined( $limit = 500 ) {
		global $wpdb;
		self::migrate_array_store();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d", self::entry_like(), max( 1, absint( $limit ) ) ), ARRAY_A );
		$prefix = self::QUARANTINE_ENTRY_PREFIX . self::connection_id() . '_';
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$entry = maybe_unserialize( $row['option_value'] );
			if ( is_array( $entry ) ) {
				$entry['_option'] = (string) $row['option_name'];
				$out[ substr( (string) $row['option_name'], strlen( $prefix ) ) ] = $entry;
			}
		}
		return $out;
	}

	/**
	 * Truthful state for the kick / runner / snapshot: status (running, retry,
	 * paused-systemic, completed, completed-gaps), systemic (= paused-systemic),
	 * blocked (a head row is waiting for its next attempt), degraded (many
	 * families quarantined), quarantined families, real gaps, cursor, attempts,
	 * next retry.
	 *
	 * @return array
	 */
	public static function health() {
		$status   = self::get_status();
		$name     = 'blocked-systemic' === (string) $status['status'] ? 'paused-systemic' : (string) $status['status'];
		$systemic = 'paused-systemic' === $name;
		$blocked  = in_array( $name, array( 'retry', 'paused-systemic' ), true ) && absint( $status['attemptCount'] ) > 0;
		return array(
			'status'      => $name,
			'blocked'     => $blocked ? 1 : 0,
			'systemic'    => $systemic ? 1 : 0,
			'degraded'    => false !== get_option( self::DEGRADED_OPTION, false ) ? 1 : 0,
			'attempts'    => absint( $status['attemptCount'] ),
			'nextRetryAt' => $blocked ? self::next_retry_at( absint( $status['attemptCount'] ), (string) $status['updatedAt'] ) : 0,
			'lastError'   => $blocked ? (string) $status['lastError'] : '',
			'gaps'        => absint( $status['gaps'] ),
			'cursor'      => absint( $status['cursor'] ),
			'quarantined' => absint( $status['quarantinedGaps'] ?? self::quarantined_count() ),
		);
	}

	/**
	 * A finished backfill whose only gaps were quarantined families becomes
	 * "completed" once the last one is resolved.
	 */
	private static function flip_completed_if_clean() {
		global $wpdb;
		if ( self::quarantined_count() > 0 ) {
			return;
		}
		$connection_id = self::connection_id();
		if ( $connection_id <= 0 ) {
			return;
		}
		$table = self::migration_table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'completed', updated_at = %s WHERE connection_id = %d AND migration_key = %s AND status = 'completed-gaps' AND cursor_text = '0'", current_time( 'mysql', true ), $connection_id, self::MIGRATION_KEY ) );
	}

	/**
	 * Bounded repair path: retry up to $limit quarantined families (at most once
	 * an hour, only when writes are allowed). A family whose members all mirror
	 * (or are gone) leaves the quarantine and its problem resolves; otherwise one
	 * more retry is recorded with a conditional UPDATE (never re-adds an entry a
	 * parallel run resolved).
	 *
	 * @param int $limit Families per call.
	 * @return array{tried:int,mirrored:int,removed:int,remaining:int}
	 */
	public static function retry_quarantined( $limit = 3 ) {
		global $wpdb;
		$out  = array( 'tried' => 0, 'mirrored' => 0, 'removed' => 0, 'remaining' => 0 );
		$out['remaining'] = self::quarantined_count();
		if ( 0 === $out['remaining'] || ! class_exists( 'Mobo_Core_Storage_Bridge' ) ) {
			return $out;
		}
		if ( time() - absint( get_option( self::QUARANTINE_RETRY_AT_OPTION, 0 ) ) < HOUR_IN_SECONDS ) {
			return $out;
		}
		if ( class_exists( 'Mobo_Core_Migration' ) && method_exists( 'Mobo_Core_Migration', 'connection_scoped_writes_allowed' ) && ! Mobo_Core_Migration::connection_scoped_writes_allowed() ) {
			return $out;
		}
		update_option( self::QUARANTINE_RETRY_AT_OPTION, time(), false );
		$list = self::quarantined( 200 );
		uasort( $list, static function ( $a, $b ) { return absint( $a['retries'] ?? 0 ) <=> absint( $b['retries'] ?? 0 ); } );
		$resolved_any = false;
		foreach ( $list as $key => $entry ) {
			if ( $out['tried'] >= max( 1, absint( $limit ) ) ) {
				break;
			}
			$out['tried']++;
			$name    = (string) $entry['_option'];
			$members = isset( $entry['members'] ) && is_array( $entry['members'] ) ? $entry['members'] : array( $entry );
			$ok      = true;
			$live    = 0;
			$connection = absint( $entry['connectionId'] ?? 0 );
			foreach ( $members as $member ) {
				$row = array(
					'id'                 => absint( $member['mapId'] ?? 0 ),
					'remote_guid'        => (string) ( $member['guid'] ?? '' ),
					'wp_post_id'         => absint( $member['postId'] ?? 0 ),
					'object_type'        => 'variation' === (string) ( $member['objectType'] ?? '' ) ? 'variation' : 'product',
					'parent_remote_guid' => (string) ( $member['parentGuid'] ?? '' ),
					'sync_incomplete'    => ! empty( $member['incomplete'] ) ? 1 : 0,
				);
				try {
					$outcome = $connection > 0 && class_exists( 'Mobo_Core_Connection_Context' )
						? (string) Mobo_Core_Connection_Context::run( $connection, static function () use ( $row ) { return self::try_mirror_row( $row ); } )
						: self::try_mirror_row( $row );
				} catch ( Throwable $e ) {
					$outcome = 'failed';
				}
				if ( 'failed' === $outcome ) {
					$ok = false;
					break;
				}
				if ( 'mirrored' === $outcome ) {
					$live++;
				}
			}
			if ( $ok ) {
				delete_option( $name );
				$resolved_any = true;
				if ( $live > 0 ) {
					$out['mirrored']++;
				} else {
					$out['removed']++; // Every member is gone now: residue.
				}
				if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
					Mobo_Core_Problem_Report::resolve( 'storage_backfill_quarantined', 'backfill_' . sanitize_key( (string) $key ) );
				}
			} else {
				unset( $entry['_option'] );
				$entry['retries']     = absint( $entry['retries'] ?? 0 ) + 1;
				$entry['lastRetryAt'] = time();
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", maybe_serialize( $entry ), $name ) );
				wp_cache_delete( $name, 'options' );
			}
		}
		if ( $resolved_any ) {
			self::flip_completed_if_clean();
			self::refresh_degraded( self::connection_id() );
		}
		$out['remaining'] = self::quarantined_count();
		return $out;
	}

	/**
	 * Persist the durable backfill cursor and status.
	 *
	 * @param int       $cursor            Last processed legacy map id.
	 * @param int       $gaps              Real (non-quarantined) gaps.
	 * @param string    $status            Status.
	 * @param string    $last_error        Last error ('' clears).
	 * @param bool      $complete          Stamp completed_at.
	 * @param bool      $increment_attempt attempt_count + 1 (else 0).
	 * @param bool      $set_started       Stamp started_at once.
	 * @param int|null  $attempt_count     Exact attempt count (overrides the above).
	 * @return bool
	 */
	private static function persist_progress( $cursor, $gaps, $status, $last_error = '', $complete = false, $increment_attempt = false, $set_started = false, $attempt_count = null ) {
		global $wpdb;

		$connection_id = self::connection_id();
		if ( $connection_id <= 0 ) { return false; }
		$table      = self::migration_table();
		$now        = current_time( 'mysql', true );
		$status     = sanitize_key( (string) $status );
		$last_error = '' === trim( (string) $last_error ) ? null : substr( sanitize_text_field( (string) $last_error ), 0, 1000 );
		$sql = "UPDATE {$table}
			SET status = %s,
				cursor_bigint = %d,
				cursor_text = %s,
				attempt_count = " . ( null !== $attempt_count ? (string) absint( $attempt_count ) : ( $increment_attempt ? 'attempt_count + 1' : '0' ) ) . ",
				last_error = %s,
				started_at = " . ( $set_started ? 'IFNULL(started_at, %s)' : 'started_at' ) . ",
				completed_at = " . ( $complete ? '%s' : 'NULL' ) . ",
				updated_at = %s
			WHERE connection_id=%d AND migration_key = %s";

		$args = array( $status, absint( $cursor ), (string) absint( $gaps ), $last_error );
		if ( $set_started ) { $args[] = $now; }
		if ( $complete ) { $args[] = $now; }
		$args[] = $now;
		$args[] = $connection_id;
		$args[] = self::MIGRATION_KEY;

		$updated = $wpdb->query( $wpdb->prepare( $sql, $args ) );
		return false !== $updated;
	}
}
