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

	/*
	 * A row that cannot be mirrored is retried with bounded backoff; after
	 * BLOCK_AFTER attempts the backfill reports status "blocked" with the exact
	 * object and reason (one error problem). It keeps retrying (<= 10 min) and an
	 * administrator can retry it now or EXCLUDE it. No automatic quarantine.
	 */
	const BLOCK_AFTER        = 5;
	const RETRY_BASE_SECONDS = 30;
	const RETRY_MAX_SECONDS  = 600;
	const BLOCKED_OPTION     = 'mobo_core_storage_backfill_blocked';
	const EXCLUDED_OPTION    = 'mobo_core_storage_backfill_excluded';
	const BLOCKED_PROBLEM    = 'storage_backfill_blocked';
	const ACTION_RETRY       = 'mobo_core_backfill_retry_now';
	const ACTION_EXCLUDE     = 'mobo_core_backfill_exclude';
	const ACTION_RETRY_EXCLUDED = 'mobo_core_backfill_retry_excluded';
	/** Open (error) while an excluded product is off sale. */
	const EXCLUDED_PROBLEM   = 'storage_backfill_excluded';
	/** One-time cleanup of the 10.34.7x quarantine builds' leftovers. */
	const CLEANUP_OPTION     = 'mobo_core_backfill_simple_cleanup_v1';
	const CANARY_GUID        = '__mobo_backfill_canary__';
	/** One-time heal of families released by an earlier build's retry (variation marks / problems left open). */
	const FAMILY_HEAL_OPTION = 'mobo_core_backfill_family_heal_v1';
	/** Heal progress (last mark post id handled) while it continues over requests. */
	const FAMILY_HEAL_CURSOR = 'mobo_core_backfill_family_heal_cursor';
	/** At most this many excluded entries are dropped per prune call. */
	const PRUNE_MAX_DROPS = 20;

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
		return $base;
	}

	/**
	 * Process at most one ordered legacy-map batch.
	 *
	 * Cursor advances only across successful mirrors or rows proven stale. A live,
	 * representable object that fails to mirror is retried on a later real-runner
	 * invocation; the failed row is never silently skipped.
	 *
	 * @param int $limit Maximum map rows for this invocation.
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
			'failed'    => 0,
			'gaps'      => 0,
			'cursor'    => 0,
			'remaining' => false,
		);

		if ( ! self::should_run() ) {
			$status = self::get_status();
			$result['status']    = Mobo_Core_Storage_Mode::writes_custom() ? 'schema-wait' : 'dormant';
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

		/* A failing row is retried with bounded backoff, not on every kick. */
		$failed_attempts = absint( isset( $state['attempt_count'] ) ? $state['attempt_count'] : 0 );
		if ( in_array( $status, array( 'retry', 'blocked' ), true ) && $failed_attempts > 0 ) {
			$next_retry_at = self::next_retry_at( $failed_attempts, (string) ( isset( $state['updated_at'] ) ? $state['updated_at'] : '' ) );
			if ( $next_retry_at > time() ) {
				$result['status']      = 'retry-wait';
				$result['remaining']   = true;
				$result['nextRetryAt'] = $next_retry_at;
				$result['attempts']    = $failed_attempts;
				return $result;
			}
		}
		$excluded = self::excluded();
		/* Variations of an excluded product stay with it (off sale through the
		 * parent; mirrored together by its "retry"). */
		$excluded_parents      = array();
		$excluded_parent_posts = array();
		foreach ( $excluded as $entry ) {
			if ( 'variation' !== ( $entry['kind'] ?? '' ) ) {
				if ( '' !== (string) ( $entry['guid'] ?? '' ) ) {
					$excluded_parents[ (string) $entry['guid'] ] = true;
				}
				if ( absint( $entry['postId'] ?? 0 ) > 0 ) {
					$excluded_parent_posts[ absint( $entry['postId'] ) ] = true;
				}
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
		if ( self::query_failed( $rows ) ) {
			/* A failed SELECT is not "no rows left": never complete (or prune) on it. */
			$result['success']   = false;
			$result['status']    = 'db-error';
			$result['remaining'] = true;
			return $result;
		}

		if ( empty( $rows ) ) {
			/* Completion: no row is left after the cursor, so a remembered blocked
			 * row (passed, or deleted meanwhile) no longer exists. */
			if ( self::blocked_map_id() > 0 ) {
				self::clear_blocked();
			}
			self::prune_gone_excluded();
			$final_status = $gaps > 0 ? 'completed-gaps' : 'completed';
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
		/* Residue detection reads type/status directly: a failed read must never
		 * look like "deleted" (that would advance the cursor past a live row). */
		$post_states = self::post_states( $post_ids );
		if ( null === $post_states ) {
			self::persist_progress( $cursor, $gaps, 'blocked' === $status ? 'blocked' : 'retry', 'Custom-storage backfill: reading the posts of this unit failed; retried.', false, false, false, $failed_attempts );
			$result['success']   = false;
			$result['status']    = 'retry';
			$result['remaining'] = true;
			$result['cursor']    = $cursor;
			return $result;
		}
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
		foreach ( $rows as $row ) {
			$row_id      = absint( isset( $row['id'] ) ? $row['id'] : 0 );
			$guid        = sanitize_text_field( (string) ( isset( $row['remote_guid'] ) ? $row['remote_guid'] : '' ) );
			$post_id     = absint( isset( $row['wp_post_id'] ) ? $row['wp_post_id'] : 0 );
			$object_type = sanitize_key( (string) ( isset( $row['object_type'] ) ? $row['object_type'] : '' ) );
			$incomplete  = ! empty( $row['sync_incomplete'] );

			if ( $row_id <= 0 ) {
				continue;
			}
			if ( isset( $excluded[ $row_id ] ) || ( Mobo_Core_Product_Map::TYPE_VARIATION === $object_type && self::is_child_of_excluded( $row, $post_id, $excluded_parents, $excluded_parent_posts ) ) ) {
				/* Excluded by an administrator: legacy data kept, never mirrored. */
				$cursor = $row_id;
				$result['processed']++;
				$result['skipped']++;
				$result['excluded'] = absint( $result['excluded'] ?? 0 ) + 1;
				continue;
			}

			$expected_type = Mobo_Core_Product_Map::TYPE_VARIATION === $object_type ? 'product_variation' : 'product';
			$current_type   = $post_id > 0 && isset( $post_states[ $post_id ] ) ? $post_states[ $post_id ]['type'] : false;
			$current_status = $post_id > 0 && isset( $post_states[ $post_id ] ) ? $post_states[ $post_id ]['status'] : '';

			/* Deleted/trash/retargeted map rows are legacy residue, not backfill gaps. */
			if ( $post_id <= 0 || $current_type !== $expected_type || in_array( $current_status, array( 'trash', 'auto-draft' ), true ) ) {
				$cursor = $row_id;
				$result['processed']++;
				$result['skipped']++;
				continue;
			}

			if ( ! class_exists( 'Mobo_Core_Remote_Identity_Policy' ) || ! Mobo_Core_Remote_Identity_Policy::is_valid( $guid ) ) {
				$gaps++;
				$cursor = $row_id;
				$result['processed']++;
				$result['skipped']++;
				continue;
			}

			$mirrored = false;
			if ( Mobo_Core_Product_Map::TYPE_PRODUCT === $object_type ) {
				$mirrored = Mobo_Core_Storage_Bridge::mirror_product_legacy_state( $guid, $post_id, $incomplete );
			} elseif ( Mobo_Core_Product_Map::TYPE_VARIATION === $object_type ) {
				$parent_guid = self::resolve_parent_guid( $row, $post_id );
				if ( '' === $parent_guid ) {
					$gaps++;
					$cursor = $row_id;
					$result['processed']++;
					$result['skipped']++;
					continue;
				}
				/* 10.34.79 shared rule: a leftover child of a Simple product whose map row
				 * names the Simple's own identity is never mirrored (the Simple parent owns
				 * it). Not a backfill failure: it is skipped here, marked by the identity
				 * proof and quarantined by the 10.34.79 repair. A read error retries. */
				$simple_owner = class_exists( 'Mobo_Core_Simple_Identity_Rule' ) ? Mobo_Core_Simple_Identity_Rule::simple_owner_of_child( $post_id, $guid, 0, 0, 0, true ) : 0;
				if ( null !== $simple_owner && $simple_owner > 0 ) {
					$cursor = $row_id;
					$result['processed']++;
					$result['skipped']++;
					$result['simpleOwned'] = absint( $result['simpleOwned'] ?? 0 ) + 1;
					continue;
				}
				$mirrored = null === $simple_owner ? false : Mobo_Core_Storage_Bridge::mirror_variant_legacy_state( $guid, $post_id, $parent_guid, $incomplete );
			}

			if ( ! $mirrored ) {
				/* Consecutive failures of THIS row (earlier rows of this batch
				 * succeeded -> it is its first failure). */
				$attempt = 0 === $result['processed'] ? $failed_attempts + 1 : 1;
				$blocked = $attempt >= self::BLOCK_AFTER;
				$message = sprintf( 'Custom-storage backfill failed for %s %s at legacy map id %d (attempt %d).', $object_type, $guid, $row_id, $attempt );
				self::clear_blocked_if_passed( $cursor ); // A different, later row fails now.
				self::persist_progress( $cursor, $gaps, $blocked ? 'blocked' : 'retry', $message, false, false, false, $attempt );
				if ( $blocked ) {
					self::record_blocked( $row_id, $post_id, $guid, $object_type, $attempt );
				}
				$result['success']     = false;
				$result['status']      = $blocked ? 'blocked' : 'retry';
				$result['failed']      = 1;
				$result['cursor']      = $cursor;
				$result['gaps']        = $gaps;
				$result['remaining']   = true;
				$result['attempts']    = $attempt;
				$result['nextRetryAt'] = self::next_retry_at( $attempt, gmdate( 'Y-m-d H:i:s' ) );
				return $result;
			}

			if ( $row_id === self::blocked_map_id() ) {
				self::clear_blocked(); // The blocked row mirrors now: resolved.
			}
			$cursor = $row_id;
			$result['processed']++;
			$result['mirrored']++;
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

		self::clear_blocked_if_passed( $cursor );
		$remaining = count( $rows ) >= $limit;
		if ( ! $remaining ) {
			self::prune_gone_excluded();
		}
		$next_status = $remaining ? 'running' : ( $gaps > 0 ? 'completed-gaps' : 'completed' );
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

	/** @return int Unix time of the next attempt after $attempts consecutive failures (30 s doubling, cap 10 min). */
	private static function next_retry_at( $attempts, $updated_at_gmt ) {
		$attempts = max( 1, min( 20, absint( $attempts ) ) );
		$delay    = min( self::RETRY_MAX_SECONDS, self::RETRY_BASE_SECONDS * (int) pow( 2, $attempts - 1 ) );
		$last     = '' !== trim( (string) $updated_at_gmt ) ? strtotime( (string) $updated_at_gmt . ' UTC' ) : 0;
		return ( false === $last || $last <= 0 ) ? 0 : $last + $delay;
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

	/**
	 * Plain Persian explanation of a stored reason code (the code itself stays
	 * available for support in a muted spot).
	 *
	 * @param string $code Reason code.
	 * @return string
	 */
	public static function reason_fa( $code ) {
		$code = sanitize_key( (string) $code );
		$map  = array(
			'invalid_identity'             => 'شناسه‌ی منبع این مورد ناقص یا نامعتبر است',
			'repository_write_failed'      => 'نوشتن در جدول ذخیره‌سازی جدید انجام نشد',
			'internal_exception'           => 'خطای داخلی هنگام انتقال',
			'mirror_failed'                => 'انتقال به ذخیره‌سازی جدید انجام نشد',
			'quarantined_by_earlier_build' => 'نسخه‌ی قبلی افزونه این مورد را کنار گذاشته بود',
		);
		return isset( $map[ $code ] ) ? $map[ $code ] : 'انتقال به ذخیره‌سازی جدید انجام نشد';
	}

	/**
	 * Product title for owner-facing text (a variation's parent title is used by
	 * get_the_title). Falls back to the supplier identifier, then the post ID.
	 *
	 * @param int    $post_id Product/variation ID.
	 * @param string $guid    Supplier identifier.
	 * @return string
	 */
	public static function object_title( $post_id, $guid = '' ) {
		$post_id = absint( $post_id );
		$title   = $post_id > 0 && function_exists( 'get_the_title' ) ? trim( html_entity_decode( strip_tags( (string) get_the_title( $post_id ) ), ENT_QUOTES, 'UTF-8' ) ) : '';
		if ( '' !== $title ) {
			return $title;
		}
		return '' !== (string) $guid ? (string) $guid : sprintf( 'شناسه %d', $post_id );
	}

	/**
	 * HTML: product title linked to its edit screen (the parent for a variation),
	 * with the reason code muted. Everything is escaped here.
	 *
	 * @param array $entry Blocked/excluded entry.
	 * @return string
	 */
	private static function object_html( $entry ) {
		$post_id = absint( $entry['postId'] ?? 0 );
		$title   = self::object_title( $post_id, (string) ( $entry['guid'] ?? '' ) );
		$edit_id = $post_id;
		if ( 'variation' === ( $entry['kind'] ?? '' ) && function_exists( 'wp_get_post_parent_id' ) ) {
			$parent  = absint( wp_get_post_parent_id( $post_id ) );
			$edit_id = $parent > 0 ? $parent : $post_id;
		}
		$link = $edit_id > 0 && function_exists( 'get_edit_post_link' ) ? (string) get_edit_post_link( $edit_id, 'raw' ) : '';
		$html = '«' . esc_html( $title ) . '»';
		return '' !== $link ? '<a href="' . esc_url( $link ) . '">' . $html . '</a>' : $html;
	}

	/** Muted support details (IDs and reason code). @return string HTML. */
	private static function support_html( $entry ) {
		return ' <small style="color:#646970">' . esc_html( sprintf( '(شناسه %d، شناسه منبع %s، کد: %s)', absint( $entry['postId'] ?? 0 ), (string) ( $entry['guid'] ?? '' ), (string) ( $entry['reason'] ?? '' ) ) ) . '</small>';
	}

	/** @return string Per-Connection option name. */
	private static function scoped_option( $base ) {
		return $base . '_' . ( null !== self::$scope_override ? self::$scope_override : self::connection_id() );
	}

	/** @var int|null Connection whose scoped options are used (the prune of every list, Connection 0 included). */
	private static $scope_override = null;

	/** @return array|null The blocked object of this Connection (null = not blocked). */
	public static function blocked_object() {
		$entry = get_option( self::scoped_option( self::BLOCKED_OPTION ), null );
		return is_array( $entry ) ? $entry : null;
	}

	/** @return int Legacy map id of the blocked row (0 = none). */
	private static function blocked_map_id() {
		$entry = self::blocked_object();
		return is_array( $entry ) ? absint( $entry['mapId'] ?? 0 ) : 0;
	}

	/** Blocked after BLOCK_AFTER attempts: remember the exact object and raise ONE error problem. */
	private static function record_blocked( $map_id, $post_id, $guid, $object_type, $attempts ) {
		$previous = self::blocked_object();
		$entry    = array(
			'mapId'    => absint( $map_id ),
			'postId'   => absint( $post_id ),
			'guid'     => substr( sanitize_text_field( (string) $guid ), 0, 191 ),
			'kind'     => 'variation' === sanitize_key( (string) $object_type ) ? 'variation' : 'product',
			'reason'   => self::bridge_failure_reason( $guid, $post_id ),
			'attempts' => absint( $attempts ),
			'since'    => is_array( $previous ) && absint( $previous['mapId'] ?? 0 ) === absint( $map_id ) ? absint( $previous['since'] ?? time() ) : time(),
		);
		update_option( self::scoped_option( self::BLOCKED_OPTION ), $entry, false );
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::record(
				self::BLOCKED_PROBLEM,
				array(
					'severity'    => 'error',
					'scope'       => 'storage',
					'object_type' => 'site',
					'object_id'   => 'backfill_blocked',
					'origin'      => 'migration',
					'title'       => sprintf( 'ارتقای پایگاه داده منتظر یک %s است: «%s» (شناسه %d) پس از %d تلاش به ذخیره‌سازی جدید منتقل نمی‌شود (علت: %s). فروشگاه عادی کار می‌کند؛ از اعلان مدیریت «تلاش دوباره همین حالا» یا «کنار گذاشتن این محصول از ارتقا» را بزنید', 'variation' === $entry['kind'] ? 'تنوع' : 'محصول', self::object_title( $entry['postId'], $entry['guid'] ), $entry['postId'], $entry['attempts'], self::reason_fa( $entry['reason'] ) ),
					'detail'      => 'Custom-storage backfill is blocked on one legacy map row; it keeps retrying with backoff (<= 10 min). An administrator can retry it now or exclude it.',
					'data'        => $entry,
				)
			);
		}
	}

	/** The blocked row mirrored or was excluded: forget it and resolve the problem. */
	private static function clear_blocked() {
		delete_option( self::scoped_option( self::BLOCKED_OPTION ) );
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::resolve( self::BLOCKED_PROBLEM, 'backfill_blocked' );
		}
	}

	/** @return array<int,array> Excluded rows of this Connection, keyed by legacy map id. */
	public static function excluded() {
		$list = get_option( self::scoped_option( self::EXCLUDED_OPTION ), array() );
		return is_array( $list ) ? $list : array();
	}

	/** The cursor has moved past the blocked row (residue, gap, retargeted, deleted): forget it. */
	private static function clear_blocked_if_passed( $cursor ) {
		$blocked = self::blocked_map_id();
		if ( $blocked > 0 && $blocked <= absint( $cursor ) ) {
			self::clear_blocked();
		}
	}

	/**
	 * Exclude the blocked row from the migration (owner rule: never sell without
	 * a Source order). Its legacy data is kept; the product (and its variations)
	 * is taken OFF SALE through the quarantine sale guard (not purchasable, stock
	 * untouched, a short availability note) and stays off sale, with an open
	 * error problem, until a "retry" mirrors it. The migration completes.
	 *
	 * @param int $expected_map_id Map id the administrator saw (0 = the current one).
	 * @return bool
	 */
	public static function exclude_blocked( $expected_map_id = 0 ) {
		$entry = self::blocked_object();
		if ( ! is_array( $entry ) || absint( $entry['mapId'] ?? 0 ) <= 0 ) {
			return false;
		}
		if ( absint( $expected_map_id ) > 0 && absint( $expected_map_id ) !== absint( $entry['mapId'] ) ) {
			return false; // The blocked row changed since the page was shown.
		}
		self::add_excluded( $entry );
		self::clear_blocked();
		self::reset_backoff( 0 );
		return true;
	}

	/** Store one excluded row, take it off sale and open its error problem. */
	private static function add_excluded( $entry ) {
		$map_id = absint( $entry['mapId'] ?? 0 );
		$list   = self::excluded();
		$list[ $map_id ] = array_merge( $entry, array( 'excludedAt' => time(), 'excludedBy' => function_exists( 'get_current_user_id' ) ? absint( get_current_user_id() ) : 0 ) );
		update_option( self::scoped_option( self::EXCLUDED_OPTION ), $list, false );
		if ( class_exists( 'Mobo_Core_Quarantine_Sale_Guard' ) && method_exists( 'Mobo_Core_Quarantine_Sale_Guard', 'hold_excluded' ) ) {
			Mobo_Core_Quarantine_Sale_Guard::hold_excluded( absint( $entry['postId'] ?? 0 ) );
		}
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::record(
				self::EXCLUDED_PROBLEM,
				array(
					'severity'    => 'error',
					'scope'       => 'storage',
					'object_type' => 'variation' === ( $entry['kind'] ?? '' ) ? 'variation' : 'product',
					'object_id'   => (string) absint( $entry['postId'] ?? 0 ),
					'origin'      => 'migration',
					'title'       => sprintf( 'این محصول از انتقال داده کنار گذاشته شده و تا رفع مشکل فروخته نمی‌شود: «%s» (شناسه %d، علت: %s)', self::object_title( absint( $entry['postId'] ?? 0 ), (string) ( $entry['guid'] ?? '' ) ), absint( $entry['postId'] ?? 0 ), self::reason_fa( (string) ( $entry['reason'] ?? '' ) ) ),
					'detail'      => 'Excluded from the custom-storage migration by an administrator; kept off sale (no Source order is possible) until a retry mirrors it.',
					'data'        => $entry,
				)
			);
		}
	}

	/** Make the next pass try now (attempt count kept below the block threshold unless $attempts given). */
	private static function reset_backoff( $attempts = null ) {
		global $wpdb;
		$connection_id = self::connection_id();
		if ( $connection_id <= 0 || ! class_exists( 'Mobo_Core_Storage_Schema' ) ) {
			return false;
		}
		$table = self::migration_table();
		$count = null === $attempts ? max( 0, self::BLOCK_AFTER - 1 ) : absint( $attempts );
		return false !== $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = IF(status IN ('retry','blocked'), 'running', status), attempt_count = %d, updated_at = %s WHERE connection_id = %d AND migration_key = %s", $count, '1970-01-02 00:00:00', $connection_id, self::MIGRATION_KEY ) );
	}

	/**
	 * Administrator "retry now": clear the backoff and kick the runner. The pass
	 * itself runs in the worker under the migration lock, never inline here.
	 *
	 * @param int $expected_map_id Map id the administrator saw (0 = any).
	 * @return bool Whether a blocked row was reset.
	 */
	public static function retry_now( $expected_map_id = 0 ) {
		$entry = self::blocked_object();
		if ( ! is_array( $entry ) || ( absint( $expected_map_id ) > 0 && absint( $expected_map_id ) !== absint( $entry['mapId'] ?? 0 ) ) ) {
			return false;
		}
		self::reset_backoff();
		if ( class_exists( 'Mobo_Core_Self_Runner' ) && method_exists( 'Mobo_Core_Self_Runner', 'kick' ) ) {
			Mobo_Core_Self_Runner::kick( 'backfill-retry-now', true );
		}
		return true;
	}

	/**
	 * Administrator "retry" of an EXCLUDED row: un-exclude and re-attempt the
	 * mirror at once, reading the retained legacy values (pre-fence legacy-read
	 * scopes). Success = the mirror succeeds and a Custom row bound to this Woo
	 * object exists; only then the product goes back on sale and the problem
	 * resolves. Otherwise it stays excluded and off sale.
	 *
	 * @param int $map_id Legacy map id of the excluded row.
	 * @return bool Whether it was restored.
	 */
	public static function retry_excluded( $map_id ) {
		global $wpdb;
		$map_id = absint( $map_id );
		$list   = self::excluded();
		if ( ! isset( $list[ $map_id ] ) ) {
			return false;
		}
		if ( true === self::excluded_target_gone( $list[ $map_id ] ) ) {
			self::drop_excluded( $map_id, $list[ $map_id ] );
			return true; // Deleted / retargeted (confirmed): nothing left to sell or to mirror.
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, remote_guid, wp_post_id, object_type, parent_remote_guid, sync_incomplete FROM ' . Mobo_Core_Product_Map::table_name() . ' WHERE connection_id = %d AND id = %d LIMIT 1', self::connection_id(), $map_id ), ARRAY_A );
		$ok  = is_array( $row ) && self::mirror_one_with_legacy_reads( $row );
		$mirrored_variations = array();
		if ( $ok && Mobo_Core_Product_Map::TYPE_PRODUCT === (string) $row['object_type'] ) {
			/* Its variations were skipped with it (by parent GUID or by Woo parent):
			 * all of them must mirror too, paged. */
			$after = 0;
			do {
				$variations = $wpdb->get_results( $wpdb->prepare( 'SELECT id, remote_guid, wp_post_id, object_type, parent_remote_guid, sync_incomplete FROM ' . Mobo_Core_Product_Map::table_name() . " WHERE connection_id = %d AND object_type = %s AND id > %d AND ( parent_remote_guid = %s OR wp_post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation' ) ) ORDER BY id ASC LIMIT %d", self::connection_id(), Mobo_Core_Product_Map::TYPE_VARIATION, $after, (string) $row['remote_guid'], absint( $row['wp_post_id'] ), self::VARIATION_PAGE ), ARRAY_A );
				if ( self::query_failed( $variations ) ) {
					$ok = false; // Unknown variations: the product stays off sale.
					break;
				}
				$vstates = self::post_states( array_map( static function ( $v ) { return absint( $v['wp_post_id'] ); }, $variations ) );
				if ( null === $vstates ) {
					$ok = false; // Unknown post states: the product stays off sale.
					break;
				}
				foreach ( $variations as $variation ) {
					$after   = absint( $variation['id'] );
					$vpost   = absint( $variation['wp_post_id'] );
					$vtype   = isset( $vstates[ $vpost ] ) ? $vstates[ $vpost ]['type'] : false;
					$vstatus = isset( $vstates[ $vpost ] ) ? $vstates[ $vpost ]['status'] : '';
					if ( 'product_variation' !== $vtype || in_array( $vstatus, array( 'trash', 'auto-draft' ), true ) ) {
						continue; // Residue, as in the backfill.
					}
					if ( ! self::mirror_one_with_legacy_reads( $variation ) ) {
						$ok = false;
						break 2;
					}
					$mirrored_variations[] = absint( $variation['wp_post_id'] );
				}
			} while ( count( $variations ) >= self::VARIATION_PAGE );
		}
		if ( ! $ok ) {
			$list[ $map_id ]['lastRetryAt'] = time();
			$list[ $map_id ]['retries']     = absint( $list[ $map_id ]['retries'] ?? 0 ) + 1;
			update_option( self::scoped_option( self::EXCLUDED_OPTION ), $list, false );
			return false;
		}
		$post_id = absint( $list[ $map_id ]['postId'] ?? 0 );
		unset( $list[ $map_id ] );
		update_option( self::scoped_option( self::EXCLUDED_OPTION ), $list, false );
		if ( class_exists( 'Mobo_Core_Quarantine_Sale_Guard' ) && method_exists( 'Mobo_Core_Quarantine_Sale_Guard', 'release_excluded' ) ) {
			Mobo_Core_Quarantine_Sale_Guard::release_excluded( $post_id );
		}
		/* Marks converted from an earlier quarantine build (worker "backfill") kept
		 * their legacy rows for this retry; the Custom rows now exist. Marks of
		 * other workers are not ours to remove. */
		foreach ( array_merge( array( $post_id ), $mirrored_variations ) as $marked ) {
			self::unmark_backfill( $marked );
		}
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::resolve( self::EXCLUDED_PROBLEM, (string) $post_id );
		}
		if ( Mobo_Core_Product_Map::TYPE_PRODUCT === (string) ( $row['object_type'] ?? '' ) ) {
			self::release_family( $post_id, (string) $row['remote_guid'], $mirrored_variations );
		}
		return true;
	}

	/**
	 * Whether a query result is a failure (fail closed): false, or wpdb reports
	 * an error for the last query. wpdb::get_results() returns array() on a
	 * failed query, so an empty result alone proves nothing.
	 *
	 * @param mixed $result Query result.
	 * @return bool
	 */
	private static function query_failed( $result ) {
		global $wpdb;
		return false === $result || ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error );
	}

	/**
	 * Type and status of posts, read directly (one SELECT), fail closed.
	 *
	 * @param int[] $post_ids Post ids.
	 * @return array<int,array{type:string,status:string}>|null Null when the read failed; a missing id = no post.
	 */
	private static function post_states( $post_ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $post_ids ) ) ) );
		$out = array();
		if ( empty( $ids ) ) {
			return $out;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_status FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ), ARRAY_A );
		if ( self::query_failed( $rows ) || ! is_array( $rows ) ) {
			return null;
		}
		foreach ( $rows as $row ) {
			$out[ absint( $row['ID'] ) ] = array( 'type' => (string) $row['post_type'], 'status' => sanitize_key( (string) $row['post_status'] ) );
		}
		return $out;
	}

	/**
	 * Cron-runner maintenance: the one-time cleanup and heal continue after the
	 * version is stamped (activate()/maybe_run() stop then), and gone exclusions
	 * are pruned without an admin page view. Option-gated no-ops once done.
	 *
	 * @return array Summary.
	 */
	public static function maintenance_from_runner() {
		$out = array( 'cleanup' => false, 'heal' => false, 'pruned' => 0 );
		if ( false === get_option( self::CLEANUP_OPTION, false ) ) {
			$out['cleanup'] = self::cleanup_intermediate_builds();
		}
		if ( false === get_option( self::FAMILY_HEAL_OPTION, false ) ) {
			$out['heal'] = self::heal_released_families();
		}
		$out['pruned'] = self::prune_every_connection();
		return $out;
	}

	/**
	 * A product is back on sale (retry succeeded) or gone: its variations - the
	 * same matching as the hold, parent_remote_guid OR the Woo parent - follow
	 * it. A variation's OWN exclusion (entry, hold, problem) is released only
	 * when it was mirrored by this retry or has a bound Custom row; otherwise it
	 * stays off sale. Quarantine problems resolve once no mark remains (a mark
	 * of another worker is a real quarantine and keeps its problem).
	 *
	 * @param int    $parent_post_id Woo product id.
	 * @param string $parent_guid    Source product GUID ('' unknown).
	 * @param int[]  $mirrored       Variation ids mirrored by the retry.
	 * @return int Variations released.
	 */
	private static function release_family( $parent_post_id, $parent_guid, $mirrored = array() ) {
		$posts = self::family_variation_posts( $parent_post_id, $parent_guid );
		if ( empty( $posts ) ) {
			return 0;
		}
		$mirrored = array_flip( array_map( 'absint', (array) $mirrored ) );
		$entries  = array(); // post id => map ids of its own entries
		foreach ( self::excluded() as $map_id => $entry ) {
			$entries[ absint( $entry['postId'] ?? 0 ) ][] = $map_id;
		}
		$released = 0;
		$drop     = array();
		foreach ( $posts as $variation_id ) {
			$own_entry = isset( $entries[ $variation_id ] );
			$own_hold  = function_exists( 'get_post_meta' ) && class_exists( 'Mobo_Core_Quarantine_Sale_Guard' ) && '' !== (string) get_post_meta( $variation_id, Mobo_Core_Quarantine_Sale_Guard::META_EXCLUDED_HOLD, true );
			$migrated  = isset( $mirrored[ $variation_id ] ) || self::has_bound_custom_row( $variation_id, 'variation' );
			if ( ( $own_entry || $own_hold ) && ! $migrated ) {
				continue; // Its own exclusion stands: not mirrored, stays off sale.
			}
			if ( $own_entry ) {
				$drop = array_merge( $drop, $entries[ $variation_id ] );
			}
			if ( ( $own_entry || $own_hold ) && class_exists( 'Mobo_Core_Quarantine_Sale_Guard' ) && method_exists( 'Mobo_Core_Quarantine_Sale_Guard', 'release_excluded' ) ) {
				Mobo_Core_Quarantine_Sale_Guard::release_excluded( $variation_id );
			}
			if ( $migrated ) {
				self::unmark_backfill( $variation_id );
			}
			self::resolve_object_problems( $variation_id );
			$released++;
		}
		if ( ! empty( $drop ) ) {
			$list = self::excluded();
			foreach ( $drop as $map_id ) {
				unset( $list[ $map_id ] );
			}
			update_option( self::scoped_option( self::EXCLUDED_OPTION ), $list, false );
		}
		return $released;
	}

	/** Resolve the exclusion problem and, when no mark remains, the quarantine problem of one object. */
	private static function resolve_object_problems( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id <= 0 || ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		Mobo_Core_Problem_Report::resolve( self::EXCLUDED_PROBLEM, (string) $post_id );
		if ( ! class_exists( 'Mobo_Core_Migration_Quarantine' ) || ! Mobo_Core_Migration_Quarantine::is_marked( $post_id ) ) {
			Mobo_Core_Problem_Report::resolve( 'migration_object_quarantined', (string) $post_id );
		}
	}

	/** @return int[] Variation post ids of a product: legacy rows by parent GUID, and Woo children. */
	private static function family_variation_posts( $parent_post_id, $parent_guid ) {
		global $wpdb;
		$parent_post_id = absint( $parent_post_id );
		$posts          = array();
		if ( '' !== (string) $parent_guid && class_exists( 'Mobo_Core_Product_Map' ) ) {
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT wp_post_id FROM ' . Mobo_Core_Product_Map::table_name() . ' WHERE connection_id = %d AND parent_remote_guid = %s AND object_type = %s LIMIT 5000', null !== self::$scope_override ? self::$scope_override : self::connection_id(), (string) $parent_guid, Mobo_Core_Product_Map::TYPE_VARIATION ) );
			/* A failed lookup only means fewer variations released (fail closed). */
			$posts = array_merge( $posts, ! self::query_failed( $ids ) && is_array( $ids ) ? $ids : array() );
		}
		if ( $parent_post_id > 0 && isset( $wpdb->posts ) ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation' LIMIT 5000", $parent_post_id ) );
			$posts = array_merge( $posts, ! self::query_failed( $ids ) && is_array( $ids ) ? $ids : array() );
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $posts ) ) ) );
	}

	/**
	 * One-time heal for stores where an earlier build's retry released only the
	 * parent: a backfill mark whose object (and its parent) is no longer
	 * excluded and which has a bound Custom row is removed; then every open
	 * quarantine problem of an unmarked object, and every exclusion problem of
	 * an object no longer excluded, is resolved. Runs once when the storage is
	 * ready; bounded.
	 *
	 * @return bool Whether it ran now.
	 */
	public static function heal_released_families() {
		global $wpdb;
		if ( false !== get_option( self::FAMILY_HEAL_OPTION, false ) ) {
			return false;
		}
		if ( ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready() || ! class_exists( 'Mobo_Core_Product_Map' ) || ! Mobo_Core_Product_Map::table_exists() ) {
			return false;
		}
		/* Exclusions of EVERY Connection (fail closed: unknown = do nothing now). */
		$lists = $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::EXCLUDED_OPTION . '_' ) . '%' ) );
		if ( self::query_failed( $lists ) ) {
			return false;
		}
		$covered = array();
		foreach ( $lists as $raw ) {
			$list = maybe_unserialize( $raw );
			foreach ( is_array( $list ) ? $list : array() as $entry ) {
				if ( is_array( $entry ) && absint( $entry['postId'] ?? 0 ) > 0 ) {
					$covered[ absint( $entry['postId'] ) ] = true;
				}
			}
		}
		$is_covered = static function ( $post_id ) use ( $covered ) {
			$parent = function_exists( 'wp_get_post_parent_id' ) ? absint( wp_get_post_parent_id( $post_id ) ) : 0;
			return isset( $covered[ $post_id ] ) || ( $parent > 0 && isset( $covered[ $parent ] ) );
		};
		$has_time = static function () {
			return ! class_exists( 'Mobo_Core_Request_Deadline' ) || ! method_exists( 'Mobo_Core_Request_Deadline', 'has_time' ) || Mobo_Core_Request_Deadline::has_time( 2.0 );
		};
		if ( class_exists( 'Mobo_Core_Migration_Quarantine' ) ) {
			$cursor = absint( get_option( self::FAMILY_HEAL_CURSOR, 0 ) );
			$wpdb->last_error = ''; // Judge only the read below.
			$marks  = Mobo_Core_Migration_Quarantine::all();
			if ( self::query_failed( $marks ) || ! is_array( $marks ) || ( method_exists( 'Mobo_Core_Migration_Quarantine', 'last_read_failed' ) && Mobo_Core_Migration_Quarantine::last_read_failed() ) ) {
				return false; // An empty list on a failed read is not "no marks".
			}
			ksort( $marks );
			foreach ( $marks as $post_id => $mark ) {
				$post_id = absint( $post_id );
				if ( $post_id <= $cursor ) {
					continue;
				}
				if ( ! $has_time() ) {
					update_option( self::FAMILY_HEAL_CURSOR, $cursor, false );
					return false; // Continues on the next request.
				}
				if ( 'backfill' === (string) ( $mark['w'] ?? '' ) && ! $is_covered( $post_id ) ) {
					$kind = function_exists( 'get_post_type' ) && 'product_variation' === get_post_type( $post_id ) ? 'variation' : 'product';
					if ( self::has_bound_custom_row( $post_id, $kind ) ) {
						Mobo_Core_Migration_Quarantine::unmark( $post_id );
					}
				}
				$cursor = $post_id;
			}
			update_option( self::FAMILY_HEAL_CURSOR, $cursor, false );
		}
		if ( class_exists( 'Mobo_Core_Problem_Report' ) && method_exists( 'Mobo_Core_Problem_Report', 'open_items' ) ) {
			$wpdb->last_error = '';
			$items    = Mobo_Core_Problem_Report::open_items( 500 );
			if ( self::query_failed( $items ) || ! is_array( $items ) ) {
				return false; // An empty list on a failed read is not "nothing open".
			}
			$resolved = 0;
			foreach ( $items as $item ) {
				if ( ! $has_time() ) {
					return false; // Continues on the next request.
				}
				$code = (string) ( $item['code'] ?? '' );
				$oid  = absint( $item['objectId'] ?? 0 );
				if ( $oid <= 0 || ! in_array( $code, array( 'migration_object_quarantined', self::EXCLUDED_PROBLEM ), true ) || $is_covered( $oid ) ) {
					continue;
				}
				if ( self::EXCLUDED_PROBLEM === $code || ! class_exists( 'Mobo_Core_Migration_Quarantine' ) || ! Mobo_Core_Migration_Quarantine::is_marked( $oid ) ) {
					Mobo_Core_Problem_Report::resolve( $code, (string) $oid, absint( $item['connectionId'] ?? 0 ) );
					$resolved++;
				}
			}
			if ( count( $items ) >= 500 && $resolved > 0 ) {
				return false; // A full page with progress: more on the next request.
			}
		}
		update_option( self::FAMILY_HEAL_OPTION, time(), false );
		delete_option( self::FAMILY_HEAL_CURSOR );
		return true;
	}

	/** Variation map rows looked up per page by a product retry. */
	const VARIATION_PAGE = 500;

	/** @return bool A variation row belongs to an excluded product (parent GUID or Woo parent post). */
	private static function is_child_of_excluded( $row, $post_id, $parent_guids, $parent_posts ) {
		if ( isset( $parent_guids[ (string) ( $row['parent_remote_guid'] ?? '' ) ] ) ) {
			return true;
		}
		if ( empty( $parent_posts ) || absint( $post_id ) <= 0 || ! function_exists( 'wp_get_post_parent_id' ) ) {
			return false;
		}
		return isset( $parent_posts[ absint( wp_get_post_parent_id( absint( $post_id ) ) ) ] );
	}

	/** Remove a Migration_Quarantine mark only when it is a backfill mark. @return void */
	private static function unmark_backfill( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id <= 0 || ! class_exists( 'Mobo_Core_Migration_Quarantine' ) || ! Mobo_Core_Migration_Quarantine::is_marked( $post_id ) ) {
			return;
		}
		$marks = Mobo_Core_Migration_Quarantine::all();
		if ( 'backfill' === (string) ( $marks[ $post_id ]['w'] ?? '' ) ) {
			Mobo_Core_Migration_Quarantine::unmark( $post_id );
		}
	}

	/**
	 * Whether the excluded object's Woo post is gone or no longer of its kind,
	 * read directly (no cache) and fail closed.
	 *
	 * @return bool|null true gone, false present, null unknown (query failed).
	 */
	private static function excluded_target_gone( $entry ) {
		global $wpdb;
		$post_id = absint( $entry['postId'] ?? 0 );
		if ( $post_id <= 0 ) {
			return true;
		}
		$expected = 'variation' === ( $entry['kind'] ?? '' ) ? 'product_variation' : 'product';
		$type     = $wpdb->get_var( $wpdb->prepare( "SELECT post_type FROM {$wpdb->posts} WHERE ID = %d LIMIT 1", $post_id ) );
		if ( self::query_failed( $type ) ) {
			return null;
		}
		return null === $type || (string) $type !== $expected;
	}

	/** Forget an excluded entry whose object is gone: release its hold, resolve its problem. */
	private static function drop_excluded( $map_id, $entry ) {
		$list = self::excluded();
		unset( $list[ absint( $map_id ) ] );
		update_option( self::scoped_option( self::EXCLUDED_OPTION ), $list, false );
		$post_id = absint( $entry['postId'] ?? 0 );
		if ( $post_id > 0 && class_exists( 'Mobo_Core_Quarantine_Sale_Guard' ) && method_exists( 'Mobo_Core_Quarantine_Sale_Guard', 'release_excluded' ) ) {
			Mobo_Core_Quarantine_Sale_Guard::release_excluded( $post_id );
		}
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::resolve( self::EXCLUDED_PROBLEM, (string) $post_id );
		}
		if ( 'variation' !== ( $entry['kind'] ?? '' ) ) {
			self::release_family( $post_id, (string) ( $entry['guid'] ?? '' ) );
		}
	}

	/**
	 * Drop excluded entries whose post was deleted or retargeted. ALL entries
	 * are screened with one SELECT ID, post_type per chunk; fail closed: any
	 * failed chunk query drops nothing, each candidate is confirmed by its own
	 * lookup before it is dropped, and at most PRUNE_MAX_DROPS are dropped per
	 * call (a drop puts the object back on sale).
	 *
	 * @return int Dropped.
	 */
	public static function prune_gone_excluded() {
		global $wpdb;
		$list = self::excluded();
		if ( empty( $list ) ) {
			return 0;
		}
		$ids = array();
		foreach ( $list as $entry ) {
			if ( absint( $entry['postId'] ?? 0 ) > 0 ) {
				$ids[] = absint( $entry['postId'] );
			}
		}
		$types = array();
		foreach ( array_chunk( array_values( array_unique( $ids ) ), self::PRUNE_CHUNK ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', $chunk ), ARRAY_A );
			if ( self::query_failed( $rows ) || ! is_array( $rows ) ) {
				return 0; // Unknown (query failed): never drop on missing data.
			}
			foreach ( $rows as $row ) {
				$types[ absint( $row['ID'] ) ] = (string) $row['post_type'];
			}
		}
		$dropped = 0;
		foreach ( $list as $map_id => $entry ) {
			if ( $dropped >= self::PRUNE_MAX_DROPS ) {
				break; // The rest on the next call.
			}
			$post_id  = absint( $entry['postId'] ?? 0 );
			$expected = 'variation' === ( $entry['kind'] ?? '' ) ? 'product_variation' : 'product';
			if ( $post_id > 0 && ( $types[ $post_id ] ?? '' ) === $expected ) {
				continue;
			}
			$gone = self::excluded_target_gone( $entry ); // Second, per-ID confirmation.
			if ( null === $gone ) {
				return $dropped; // Query failed now: stop, drop nothing more.
			}
			if ( true === $gone ) {
				self::drop_excluded( $map_id, $entry );
				$dropped++;
			}
		}
		return $dropped;
	}

	/** @return int Dropped across every Connection's excluded list (fail closed). */
	private static function prune_every_connection() {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::EXCLUDED_OPTION . '_' ) . '%' ) );
		if ( self::query_failed( $names ) ) {
			return 0;
		}
		$dropped = 0;
		foreach ( (array) $names as $name ) {
			$suffix = substr( (string) $name, strlen( self::EXCLUDED_OPTION . '_' ) );
			if ( ! ctype_digit( (string) $suffix ) ) {
				continue;
			}
			$cid   = absint( $suffix ); // 0 = the legacy (pre-Connection) list, included.
			$prune = static function () use ( $cid ) {
				$previous             = self::$scope_override;
				self::$scope_override = $cid;
				try {
					return empty( self::excluded() ) ? 0 : self::prune_gone_excluded();
				} finally {
					self::$scope_override = $previous;
				}
			};
			$dropped += absint( $cid > 0 && class_exists( 'Mobo_Core_Connection_Context' ) && method_exists( 'Mobo_Core_Connection_Context', 'run' ) && $cid !== self::connection_id()
				? Mobo_Core_Connection_Context::run( $cid, $prune )
				: $prune() );
		}
		return $dropped;
	}

	/** Post ids per prune query. */
	const PRUNE_CHUNK = 500;

	/** Mirror one map row from the retained legacy values and prove a bound Custom row. @return bool */
	private static function mirror_one_with_legacy_reads( $row ) {
		$guid    = sanitize_text_field( (string) ( $row['remote_guid'] ?? '' ) );
		$post_id = absint( $row['wp_post_id'] ?? 0 );
		$type    = sanitize_key( (string) ( $row['object_type'] ?? '' ) );
		if ( $post_id <= 0 || ! class_exists( 'Mobo_Core_Remote_Identity_Policy' ) || ! Mobo_Core_Remote_Identity_Policy::is_valid( $guid ) ) {
			return false;
		}
		$bridge   = class_exists( 'Mobo_Core_Storage_Bridge' ) && method_exists( 'Mobo_Core_Storage_Bridge', 'begin_migration_pre_fence_legacy_reads' );
		$identity = class_exists( 'Mobo_Core_Storage_Identity_Meta_Retirement', false ) && method_exists( 'Mobo_Core_Storage_Identity_Meta_Retirement', 'begin_legacy_read_bypass' );
		if ( $bridge ) {
			Mobo_Core_Storage_Bridge::begin_migration_pre_fence_legacy_reads();
		}
		if ( $identity ) {
			Mobo_Core_Storage_Identity_Meta_Retirement::begin_legacy_read_bypass();
		}
		try {
			if ( Mobo_Core_Product_Map::TYPE_VARIATION === $type ) {
				$parent = self::resolve_parent_guid( $row, $post_id );
				$ok     = '' !== $parent && Mobo_Core_Storage_Bridge::mirror_variant_legacy_state( $guid, $post_id, $parent, ! empty( $row['sync_incomplete'] ) );
				$bound  = $ok && class_exists( 'Mobo_Core_Variant_State_Repository' ) ? is_array( ( new Mobo_Core_Variant_State_Repository() )->get_by_woo_variation_id( $post_id ) ) : $ok;
			} else {
				$ok    = Mobo_Core_Storage_Bridge::mirror_product_legacy_state( $guid, $post_id, ! empty( $row['sync_incomplete'] ) );
				$bound = $ok && class_exists( 'Mobo_Core_Product_State_Repository' ) ? is_array( ( new Mobo_Core_Product_State_Repository() )->get_by_woo_product_id( $post_id ) ) : $ok;
			}
			return (bool) ( $ok && $bound );
		} catch ( Throwable $e ) {
			return false;
		} finally {
			if ( $identity ) {
				Mobo_Core_Storage_Identity_Meta_Retirement::end_legacy_read_bypass();
			}
			if ( $bridge ) {
				Mobo_Core_Storage_Bridge::end_migration_pre_fence_legacy_reads();
			}
		}
	}

	/**
	 * One-time cleanup on stores that ran the intermediate quarantine builds
	 * (10.34.7x canaries): resolve their problems, delete their options and
	 * canary rows, normalize their stored backfill status, and convert their
	 * backfill marks: before the fences -> unmark and rewind the cursor so the
	 * row blocks for an administrator decision; after the fences -> list them as
	 * excluded (off sale, with the notice). Runs once when the storage is ready.
	 *
	 * @return bool Whether it ran now.
	 */
	public static function cleanup_intermediate_builds() {
		global $wpdb;
		if ( false !== get_option( self::CLEANUP_OPTION, false ) ) {
			return false;
		}
		if ( ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready() || ! class_exists( 'Mobo_Core_Product_Map' ) || ! Mobo_Core_Product_Map::table_exists() ) {
			return false; // Retried on the next migration pass.
		}
		if ( class_exists( 'Mobo_Core_Problem_Report' ) && method_exists( 'Mobo_Core_Problem_Report', 'resolve_code' ) ) {
			foreach ( array( 'storage_backfill_quarantined', 'storage_backfill_systemic', 'storage_backfill_mark_failed', 'backfill_degraded' ) as $code ) {
				Mobo_Core_Problem_Report::resolve_code( $code );
			}
		}
		/* Read the quarantine-build entries and convert their rows BEFORE deleting
		 * anything; a failed query stops the step (retried on the next pass) so no
		 * entry is lost and nothing is unmarked or released on missing data. */
		$skipped = self::earlier_build_entries();
		if ( null === $skipped || false === self::convert_earlier_build_rows( $skipped ) ) {
			return false;
		}
		foreach ( array( 'mobo_core_sbq_', 'mobo_core_storage_backfill_quarantine' ) as $prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		}
		foreach ( array( 'mobo_core_storage_backfill_consecutive_quarantined', 'mobo_core_storage_backfill_systemic_open', 'mobo_core_storage_backfill_degraded' ) as $name ) {
			delete_option( $name );
		}
		foreach ( array( 'products' => 'product_guid', 'variants' => 'variant_guid' ) as $key => $column ) {
			$table = (string) Mobo_Core_Storage_Schema::table_name( $key );
			if ( '' === $table ) {
				continue;
			}
			$table = '`' . str_replace( '`', '``', $table ) . '`';
			/* Per Connection: the unique key (connection_id, guid) is used (no full scan). */
			$cids = $wpdb->get_col( "SELECT DISTINCT connection_id FROM {$table}" );
			foreach ( is_array( $cids ) ? $cids : array() as $cid ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE connection_id = %d AND {$column} = %s", absint( $cid ), self::CANARY_GUID ) );
			}
		}
		$migrations = self::migration_table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$migrations} SET status = 'completed' WHERE migration_key = %s AND status = 'completed-gaps' AND cursor_text = '0'", self::MIGRATION_KEY ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$migrations} SET status = 'retry', attempt_count = 0 WHERE migration_key = %s AND status IN ('paused-systemic','blocked-systemic')", self::MIGRATION_KEY ) );
		update_option( self::CLEANUP_OPTION, time(), false );
		return true;
	}

	/**
	 * Entries of the quarantine builds (per-row mobo_core_sbq_<cid>_<key> options
	 * and the older single-array store): {connectionId, mapId, postId} of every
	 * member. Read before the cleanup deletes them.
	 *
	 * @return array<int,array{connectionId:int,mapId:int,postId:int}>|null Null when the read failed.
	 */
	private static function earlier_build_entries() {
		global $wpdb;
		$out  = array();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name n, option_value v FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'mobo_core_sbq_' ) . '%', $wpdb->esc_like( 'mobo_core_storage_backfill_quarantine' ) . '%' ), ARRAY_A );
		if ( self::query_failed( $rows ) ) {
			return null;
		}
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$cid   = preg_match( '/^mobo_core_sbq_(\d+)_/', (string) $row['n'], $m ) ? absint( $m[1] ) : 0;
			$value = maybe_unserialize( $row['v'] );
			self::collect_entries( $value, $cid, $out, 0 );
		}
		return $out;
	}

	/** Walk one stored value for entries with a mapId (members included). */
	private static function collect_entries( $value, $cid, &$out, $depth ) {
		if ( ! is_array( $value ) || $depth > 4 || count( $out ) > 5000 ) {
			return;
		}
		if ( isset( $value['mapId'] ) ) {
			$cid = absint( $value['connectionId'] ?? $cid );
			$out[] = array( 'connectionId' => $cid, 'mapId' => absint( $value['mapId'] ), 'postId' => absint( $value['postId'] ?? 0 ) );
			if ( isset( $value['members'] ) && is_array( $value['members'] ) ) {
				foreach ( $value['members'] as $member ) {
					if ( is_array( $member ) && isset( $member['mapId'] ) ) {
						$out[] = array( 'connectionId' => $cid, 'mapId' => absint( $member['mapId'] ), 'postId' => absint( $member['postId'] ?? 0 ) );
					}
				}
			}
			return;
		}
		foreach ( $value as $child ) {
			self::collect_entries( $child, $cid, $out, $depth + 1 );
		}
	}

	/** @return int[]|null Connection ids present in the legacy Product Map (index-led) plus the current one; null when the read failed. */
	private static function map_connection_ids() {
		global $wpdb;
		$cids = $wpdb->get_col( 'SELECT DISTINCT connection_id FROM ' . Mobo_Core_Product_Map::table_name() );
		if ( self::query_failed( $cids ) ) {
			return null;
		}
		$cids = array_map( 'absint', is_array( $cids ) ? $cids : array() );
		$cids[] = self::connection_id();
		return array_values( array_unique( array_filter( $cids ) ) );
	}

	/**
	 * Rows the quarantine builds skipped: Migration_Quarantine marks of worker
	 * "backfill" and the entries of their own store (also the mark-failed ones).
	 *  - before the fences: nothing was ever sold wrongly; unmark and rewind every
	 *    Connection's cursor before its first such row, so it blocks again for an
	 *    administrator decision;
	 *  - after the fences: a row whose object has a bound Custom row is done
	 *    (backfill mark removed); any other is listed as excluded (off sale,
	 *    notice, open problem). A product's variations go with it. Marks stay
	 *    (their legacy rows are kept for the retry).
	 *
	 * @param array $entries earlier_build_entries().
	 * @return bool False when a read failed (nothing was changed).
	 */
	private static function convert_earlier_build_rows( $entries ) {
		global $wpdb;
		$marked = array();
		if ( class_exists( 'Mobo_Core_Migration_Quarantine' ) ) {
			$all = Mobo_Core_Migration_Quarantine::all();
			if ( method_exists( 'Mobo_Core_Migration_Quarantine', 'last_read_failed' ) && Mobo_Core_Migration_Quarantine::last_read_failed() ) {
				return false; // Unknown marks: convert nothing now.
			}
			foreach ( $all as $post_id => $entry ) {
				if ( 'backfill' === (string) ( $entry['w'] ?? '' ) ) {
					$marked[] = absint( $post_id );
				}
			}
		}
		$by_map = array(); // cid => map ids
		foreach ( (array) $entries as $entry ) {
			if ( absint( $entry['mapId'] ?? 0 ) > 0 ) {
				$cid = absint( $entry['connectionId'] ?? 0 ) > 0 ? absint( $entry['connectionId'] ) : self::connection_id();
				$by_map[ $cid ][ absint( $entry['mapId'] ) ] = true;
			}
		}
		if ( empty( $marked ) && empty( $by_map ) ) {
			return true;
		}
		$fields = 'id, remote_guid, wp_post_id, object_type, parent_remote_guid';
		$rows   = array(); // cid => map id => row
		$cids   = self::map_connection_ids();
		if ( null === $cids ) {
			return false;
		}
		foreach ( $cids as $cid ) {
			$found = array();
			if ( ! empty( $marked ) ) {
				$r = $wpdb->get_results( $wpdb->prepare( "SELECT {$fields} FROM " . Mobo_Core_Product_Map::table_name() . ' WHERE connection_id = %d AND wp_post_id IN (' . implode( ',', array_fill( 0, count( $marked ), '%d' ) ) . ')', array_merge( array( $cid ), $marked ) ), ARRAY_A );
				if ( self::query_failed( $r ) ) {
					return false;
				}
				$found = array_merge( $found, is_array( $r ) ? $r : array() );
			}
			if ( ! empty( $by_map[ $cid ] ) ) {
				$ids = array_keys( $by_map[ $cid ] );
				$r   = $wpdb->get_results( $wpdb->prepare( "SELECT {$fields} FROM " . Mobo_Core_Product_Map::table_name() . ' WHERE connection_id = %d AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $cid ), $ids ) ), ARRAY_A );
				if ( self::query_failed( $r ) ) {
					return false;
				}
				$found = array_merge( $found, is_array( $r ) ? $r : array() );
			}
			foreach ( $found as $row ) {
				$rows[ $cid ][ absint( $row['id'] ) ] = $row;
			}
		}
		$fenced = class_exists( 'Mobo_Core_Storage_Operational_Meta_Retirement' ) && Mobo_Core_Storage_Operational_Meta_Retirement::is_fenced();
		if ( ! $fenced ) {
			foreach ( $marked as $post_id ) {
				Mobo_Core_Migration_Quarantine::unmark( $post_id );
			}
			foreach ( $rows as $cid => $list ) {
				$min = min( array_keys( $list ) );
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::migration_table() . " SET status = 'running', cursor_bigint = LEAST(cursor_bigint, %d), attempt_count = 0, completed_at = NULL WHERE connection_id = %d AND migration_key = %s", $min - 1, $cid, self::MIGRATION_KEY ) );
			}
			return true;
		}
		foreach ( $rows as $cid => $list ) {
			$convert = static function () use ( $list ) {
				$products = array();
				foreach ( $list as $row ) {
					if ( Mobo_Core_Product_Map::TYPE_PRODUCT === (string) $row['object_type'] ) {
						$products[ (string) $row['remote_guid'] ] = absint( $row['wp_post_id'] );
					}
				}
				ksort( $list );
				foreach ( $list as $row ) {
					$post_id = absint( $row['wp_post_id'] );
					$kind    = Mobo_Core_Product_Map::TYPE_VARIATION === (string) $row['object_type'] ? 'variation' : 'product';
					if ( 'variation' === $kind && ( isset( $products[ (string) $row['parent_remote_guid'] ] ) || ( function_exists( 'wp_get_post_parent_id' ) && in_array( absint( wp_get_post_parent_id( $post_id ) ), $products, true ) ) ) ) {
						continue; // Goes with its excluded product.
					}
					if ( self::has_bound_custom_row( $post_id, $kind ) ) {
						self::unmark_backfill( $post_id );
						continue;
					}
					self::add_excluded(
						array(
							'mapId'    => absint( $row['id'] ),
							'postId'   => $post_id,
							'guid'     => substr( sanitize_text_field( (string) $row['remote_guid'] ), 0, 191 ),
							'kind'     => $kind,
							'reason'   => 'quarantined_by_earlier_build',
							'attempts' => 0,
							'since'    => time(),
						)
					);
				}
			};
			if ( class_exists( 'Mobo_Core_Connection_Context' ) && method_exists( 'Mobo_Core_Connection_Context', 'run' ) && $cid !== self::connection_id() ) {
				Mobo_Core_Connection_Context::run( $cid, $convert );
			} else {
				$convert();
			}
		}
		return true;
	}

	/** @return bool A Custom row bound to this Woo object exists (the migration reached it). */
	private static function has_bound_custom_row( $post_id, $kind ) {
		try {
			if ( 'variation' === $kind ) {
				return class_exists( 'Mobo_Core_Variant_State_Repository' ) && is_array( ( new Mobo_Core_Variant_State_Repository() )->get_by_woo_variation_id( absint( $post_id ) ) );
			}
			return class_exists( 'Mobo_Core_Product_State_Repository' ) && is_array( ( new Mobo_Core_Product_State_Repository() )->get_by_woo_product_id( absint( $post_id ) ) );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * Fingerprint view of the PERSISTED backfill state: cursor, real gaps, the
	 * exclusion count and the persisted status, with every waiting status
	 * (retry, retry-wait, blocked) mapped to one value.
	 *
	 * @return array
	 */
	public static function progress_state() {
		$status = self::get_status();
		return array(
			'status'   => self::progress_status( (string) $status['status'] ),
			'cursor'   => absint( $status['cursor'] ),
			'gaps'     => absint( $status['gaps'] ),
			'excluded' => count( self::excluded() ),
		);
	}

	/** @return string One value for every waiting status. */
	public static function progress_status( $status ) {
		$status = sanitize_key( (string) $status );
		return in_array( $status, array( 'retry', 'retry-wait', 'retry-deadline', 'blocked', 'paused-systemic', 'blocked-systemic' ), true ) ? 'waiting' : $status;
	}

	/**
	 * Live state for health, the kick response and the migration snapshot.
	 * Field names kept: status (running | retry | blocked | completed |
	 * completed-gaps), blocked 0|1, systemic 0, degraded 0, quarantined 0,
	 * blockedObject {postId, guid, kind, reason, attempts, since, mapId} or null,
	 * excluded (count).
	 *
	 * @return array
	 */
	public static function health() {
		$status  = self::get_status();
		$name    = (string) $status['status'];
		$waiting = in_array( $name, array( 'retry', 'blocked' ), true ) && absint( $status['attemptCount'] ) > 0;
		return array(
			'status'        => $name,
			'blocked'       => 'blocked' === $name ? 1 : 0,
			'systemic'      => 0,
			'degraded'      => 0,
			'attempts'      => absint( $status['attemptCount'] ),
			'nextRetryAt'   => $waiting ? self::next_retry_at( absint( $status['attemptCount'] ), (string) $status['updatedAt'] ) : 0,
			'lastError'     => $waiting ? (string) $status['lastError'] : '',
			'gaps'          => absint( $status['gaps'] ),
			'cursor'        => absint( $status['cursor'] ),
			'quarantined'   => 0, // Always 0 (no automatic quarantine); kept for the Health schema.
			'blockedObject' => 'blocked' === $name ? self::blocked_object() : null,
			'excluded'      => count( self::excluded() ),
			'excludedObjects' => self::excluded_objects( 20 ),
		);
	}

	/** @return array<int,array> Up to $limit excluded objects {postId, guid, kind, reason, excludedAt} (off sale). */
	public static function excluded_objects( $limit = 20 ) {
		$out = array();
		foreach ( array_slice( self::excluded(), 0, max( 1, absint( $limit ) ), true ) as $map_id => $entry ) {
			$out[] = array(
				'mapId'      => absint( $map_id ),
				'postId'     => absint( $entry['postId'] ?? 0 ),
				'guid'       => (string) ( $entry['guid'] ?? '' ),
				'kind'       => 'variation' === ( $entry['kind'] ?? '' ) ? 'variation' : 'product',
				'reason'     => (string) ( $entry['reason'] ?? '' ),
				'excludedAt' => absint( $entry['excludedAt'] ?? 0 ),
			);
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Admin: notice with "retry now" / "exclude" (nonce + capability)
	 * ------------------------------------------------------------------ */

	/** @return void */
	public static function register_hooks() {
		add_action( 'admin_notices', array( __CLASS__, 'render_admin_notice' ) );
		add_action( 'admin_post_' . self::ACTION_RETRY, array( __CLASS__, 'handle_retry_now' ) );
		add_action( 'admin_post_' . self::ACTION_EXCLUDE, array( __CLASS__, 'handle_exclude' ) );
		add_action( 'admin_post_' . self::ACTION_RETRY_EXCLUDED, array( __CLASS__, 'handle_retry_excluded' ) );
	}

	/** One admin-post button carrying the map id. @return void */
	private static function action_button( $action, $map_id, $label, $primary = false ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-left:8px">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		echo '<input type="hidden" name="map_id" value="' . esc_attr( (string) absint( $map_id ) ) . '" />';
		wp_nonce_field( $action . '_' . absint( $map_id ) );
		echo '<button type="submit" class="button' . ( $primary ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/** Blocked row (retry now / exclude) and excluded rows (retry), for manage_woocommerce. @return void */
	public static function render_admin_notice() {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$blocked = self::blocked_object();
		if ( ! empty( self::excluded() ) ) {
			self::prune_gone_excluded(); // A deleted product is not kept off sale forever.
		}
		$excluded = self::excluded();
		if ( ! is_array( $blocked ) && empty( $excluded ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html( 'موبو: انتقال محصولات به ذخیره‌سازی جدید' ) . '</strong></p>';
		if ( is_array( $blocked ) ) {
			echo '<p>' . esc_html( sprintf( 'ارتقای پایگاه داده منتظر این %s است که پس از %d تلاش منتقل نمی‌شود: ', 'variation' === ( $blocked['kind'] ?? '' ) ? 'تنوع' : 'محصول', absint( $blocked['attempts'] ?? 0 ) ) )
				. self::object_html( $blocked ) // Escaped inside.
				. esc_html( sprintf( ' — علت: %s. فروشگاه، سفارش‌ها و همگام‌سازی عادی کار می‌کنند و انتقال هر چند دقیقه خودکار دوباره امتحان می‌شود.', self::reason_fa( (string) ( $blocked['reason'] ?? '' ) ) ) )
				. self::support_html( $blocked ) . '</p>';
			self::action_button( self::ACTION_RETRY, absint( $blocked['mapId'] ?? 0 ), 'تلاش دوباره همین حالا', true );
			self::action_button( self::ACTION_EXCLUDE, absint( $blocked['mapId'] ?? 0 ), 'کنار گذاشتن این محصول از ارتقا' );
			echo '<p class="description">' . esc_html( 'کنار گذاشتن: داده‌های فعلی این محصول نگه داشته می‌شود و ارتقا کامل می‌شود، ولی این محصول تا رفع مشکل از فروش خارج می‌شود (موجودی تغییر نمی‌کند) تا هیچ سفارشی بدون خرید از منبع ثبت نشود.' ) . '</p>';
		}
		foreach ( array_slice( $excluded, 0, 20, true ) as $map_id => $entry ) {
			echo '<p>' . esc_html( 'این محصول از انتقال داده کنار گذاشته شده و تا رفع مشکل فروخته نمی‌شود: ' )
				. self::object_html( $entry ) // Escaped inside.
				. esc_html( sprintf( ' — علت: %s.', self::reason_fa( (string) ( $entry['reason'] ?? '' ) ) ) )
				. self::support_html( $entry ) . ' ';
			self::action_button( self::ACTION_RETRY_EXCLUDED, absint( $map_id ), 'تلاش دوباره' );
			echo '</p>';
		}
		echo '</div>';
	}

	/** @return void */
	public static function handle_retry_now() {
		$map_id = self::guard_admin_action( self::ACTION_RETRY );
		self::redirect_back( self::retry_now( $map_id ) ? 'retry-queued' : 'nothing-blocked' );
	}

	/** @return void */
	public static function handle_exclude() {
		$map_id = self::guard_admin_action( self::ACTION_EXCLUDE );
		self::redirect_back( self::exclude_blocked( $map_id ) ? 'excluded' : 'nothing-blocked' );
	}

	/** @return void */
	public static function handle_retry_excluded() {
		$map_id = self::guard_admin_action( self::ACTION_RETRY_EXCLUDED );
		self::redirect_back( self::retry_excluded( $map_id ) ? 'restored' : 'still-excluded' );
	}

	/** Capability + nonce (bound to the map id). @return int Posted map id. */
	private static function guard_admin_action( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified right below with the map id.
		$map_id = isset( $_POST['map_id'] ) ? absint( wp_unslash( $_POST['map_id'] ) ) : 0;
		check_admin_referer( $action . '_' . $map_id );
		return $map_id;
	}

	/** @return void */
	private static function redirect_back( $result ) {
		$target = wp_get_referer();
		$target = $target ? $target : admin_url( 'admin.php?page=mobo-core' );
		wp_safe_redirect( add_query_arg( 'mobo_backfill', sanitize_key( (string) $result ), $target ) );
		exit;
	}
}
