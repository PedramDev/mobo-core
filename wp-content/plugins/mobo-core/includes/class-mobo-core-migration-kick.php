<?php
/**
 * Batch G: Backend-authorized migration kick.
 *
 * POST /mobo-core/v1/migration/kick lets the Backend start the database
 * migration right after /upgrade/apply without the site's cron token.
 *
 * Authentication (X-SEC header, optional X-Mobo-Webhook-Id):
 *   1. When the Connection table exists: the X-SEC of the enabled Default
 *      Connection (installation controller), via authenticate_inbound().
 *   2. Otherwise, or while that store cannot authenticate yet: the legacy
 *      10.33.67 credential (wp_options mobo_core_security_code, the only inbound
 *      secret 10.33.67 had; it had no WebHookId), accepted ONLY while the new
 *      version is not stamped and the Default Connection has not been rebound
 *      by signed provisioning.
 *
 * Work (one per 20 s per site, atomic option slot, same worker lease as /cron/run):
 *   - migration still needs work and the runtime prerequisites are missing:
 *     one bounded migration-only pass (<= 8 s);
 *   - otherwise, while migration or queued work is pending (webhook events,
 *     Source revisions not yet applied): one bounded ordinary runner pass
 *     (<= 8 s, a few rounds), so hosts without cron and with loopback blocked
 *     still drain between Backend heartbeats (audit-2 G10);
 *   - nothing pending: no work ("complete").
 * Every response carries the migration state, the queue depth and the
 * desired/applied revision convergence.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Migration_Kick {

	const ROUTE         = '/migration/kick';
	const RATE_OPTION   = 'mobo_core_migration_kick_slot';
	const MIN_INTERVAL  = 20;
	const BUDGET        = 8;
	/** Review (decay2) #1: kick budget while image imports starve (one image unit fits; request stays well below 25 s). */
	const BUDGET_IMAGE_STARVED = 14;
	const LEGACY_OPTION = 'mobo_core_security_code';
	const QUEUE_ROUNDS  = 3;

	/**
	 * Pure: which pass a kick runs.
	 *
	 * @param bool $migration_needed Migration::needs_budgeted_migration_slice().
	 * @param bool $runtime_ready    Migration::normal_runtime_ready().
	 * @param bool $work_pending     Queue/revision work pending.
	 * @return string migration|runner|none
	 */
	public static function decide_pass( $migration_needed, $runtime_ready, $work_pending ) {
		if ( $migration_needed && ! $runtime_ready ) {
			return 'migration';
		}
		return ( $migration_needed || $work_pending ) ? 'runner' : 'none';
	}

	/**
	 * Pure: whether the legacy 10.33.67 X-SEC may authenticate a kick.
	 *
	 * @param string $db_version     mobo_core_db_version.
	 * @param string $code_version   MOBO_CORE_VERSION.
	 * @param string $binding_source Default Connection binding source ('' when none).
	 * @return bool
	 */
	public static function legacy_xsec_allowed( $db_version, $code_version, $binding_source ) {
		return '' !== trim( (string) $code_version )
			&& trim( (string) $db_version ) !== trim( (string) $code_version )
			&& 'provision' !== (string) $binding_source;
	}

	/**
	 * Pure: seconds until the next kick is allowed (0 = this request owns the slot).
	 *
	 * @param string $stored Stored slot value "<unix>:<token>".
	 * @param string $token  This request's token.
	 * @param int    $now    Now.
	 * @return int
	 */
	public static function retry_after( $stored, $token, $now ) {
		$stored = (string) $stored;
		if ( '' !== $stored && '' !== (string) $token && hash_equals( $stored, (string) $token ) ) {
			return 0;
		}
		$parts = explode( ':', $stored, 2 );
		$last  = absint( $parts[0] );
		return max( 1, min( self::MIN_INTERVAL, $last + self::MIN_INTERVAL - absint( $now ) ) );
	}

	/** @return void */
	public static function register_route() {
		register_rest_route(
			'mobo-core/v1',
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public static function permission( $request ) {
		$provided   = is_object( $request ) && method_exists( $request, 'get_header' ) ? (string) $request->get_header( 'X-SEC' ) : '';
		$webhook_id = is_object( $request ) && method_exists( $request, 'get_header' ) ? (string) $request->get_header( 'X-Mobo-Webhook-Id' ) : '';
		return self::authorize( $provided, $webhook_id );
	}

	/**
	 * Authenticate a kick credential (also used by the REST auth-error filter).
	 *
	 * @param string $provided   X-SEC.
	 * @param string $webhook_id X-Mobo-Webhook-Id ('' allowed).
	 * @return bool|WP_Error
	 */
	public static function authorize( $provided, $webhook_id = '' ) {
		$provided = trim( class_exists( 'Mobo_Core_Settings' ) ? Mobo_Core_Settings::normalize_security_code( $provided ) : (string) $provided );
		if ( '' === $provided ) {
			return new WP_Error( 'mobo_core_security_missing', 'X-SEC is required.', array( 'status' => 401 ) );
		}
		if ( class_exists( 'Mobo_Core_Connection_Context' ) ) {
			Mobo_Core_Connection_Context::clear();
		}

		$binding = '';
		$repo    = class_exists( 'Mobo_Core_Connection_Repository' ) && Mobo_Core_Connection_Repository::table_exists();
		if ( $repo ) {
			$connection = Mobo_Core_Connection_Repository::authenticate_inbound( (string) $webhook_id, $provided );
			$controller = Mobo_Core_Connection_Repository::get_default_fresh();
			if ( is_array( $connection ) && ! is_wp_error( $connection ) ) {
				if ( is_array( $controller ) && absint( $connection['id'] ?? 0 ) === absint( $controller['id'] ?? 0 ) ) {
					return true;
				}
				return new WP_Error( 'mobo_core_installation_scope_forbidden', 'This route is restricted to the installation controller Connection.', array( 'status' => 403 ) );
			}
			if ( is_array( $controller ) && method_exists( 'Mobo_Core_Connection_Repository', 'binding_source' ) ) {
				$binding = (string) Mobo_Core_Connection_Repository::binding_source( absint( $controller['id'] ?? 0 ) );
			}
		}

		$code_version = defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '';
		if ( self::legacy_xsec_allowed( (string) get_option( 'mobo_core_db_version', '' ), $code_version, $binding ) ) {
			$legacy = (string) get_option( self::LEGACY_OPTION, '' );
			$legacy = trim( class_exists( 'Mobo_Core_Settings' ) ? Mobo_Core_Settings::normalize_security_code( $legacy ) : $legacy );
			if ( '' !== $legacy && hash_equals( $legacy, $provided ) ) {
				return true;
			}
		}
		return new WP_Error( 'mobo_core_unauthorized', 'Unauthorized.', array( 'status' => 401 ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( $request ) {
		$now   = time();
		$retry = self::claim_slot( $now );
		if ( $retry > 0 ) {
			return self::response( 429, array( 'success' => false, 'status' => 'rate-limited', 'retryAfter' => $retry, 'migration' => self::state(), 'queue' => self::queue_state() ), $retry );
		}
		if ( ! class_exists( 'Mobo_Core_Migration' ) ) {
			return self::response( 503, array( 'success' => false, 'status' => 'migration-unavailable', 'migration' => self::state() ), self::MIN_INTERVAL );
		}
		$migration_needed = Mobo_Core_Migration::needs_budgeted_migration_slice();
		$reason           = '';
		$runtime_ready    = (bool) Mobo_Core_Migration::normal_runtime_ready( $reason );
		$queue_before     = self::queue_state();
		$pass             = self::decide_pass( $migration_needed, $runtime_ready, ! empty( $queue_before['workPending'] ) );
		if ( 'none' === $pass ) {
			return self::response( 200, array( 'success' => true, 'status' => 'complete', 'migration' => self::state(), 'queue' => $queue_before ) );
		}

		$claim = class_exists( 'Mobo_Core_Self_Runner' ) ? Mobo_Core_Self_Runner::claim_worker_request( '' ) : array( 'success' => true, 'token' => '' );
		if ( empty( $claim['success'] ) ) {
			return self::response( 423, array( 'success' => false, 'status' => 'runner-busy', 'retryAfter' => self::MIN_INTERVAL, 'migration' => self::state(), 'queue' => $queue_before ), self::MIN_INTERVAL );
		}
		$token  = isset( $claim['token'] ) ? (string) $claim['token'] : '';
		$budget = class_exists( 'Mobo_Core_Request_Deadline' )
			? (int) max( 2, min( self::kick_budget_cap(), floor( Mobo_Core_Request_Deadline::remaining() - 1.0 ) ) )
			: self::kick_budget_cap();
		try {
			if ( 'migration' === $pass ) {
				$slice = Mobo_Core_Migration::run_budgeted_slice( 'backend-kick', $budget, 200 );
			} else {
				$runner = new Mobo_Core_Cron_Runner();
				$slice  = $runner->run(
					'backend-kick',
					false,
					array(
						'maxTimeBudgetSeconds'     => $budget,
						'maxRounds'                => self::QUEUE_ROUNDS,
						'suppressContinuationKick' => true,
						'dispatcherToken'          => $token,
					)
				);
			}
		} finally {
			if ( '' !== $token && class_exists( 'Mobo_Core_Self_Runner' ) ) {
				Mobo_Core_Self_Runner::release_worker_request( $token );
			}
		}
		$slice = is_array( $slice ) ? $slice : array();
		$body  = array(
			'success'   => ! empty( $slice['success'] ),
			'status'    => 'kicked',
			'mode'      => $pass,
			'pass'      => 'migration' === $pass ? self::compact_pass( $slice ) : self::compact_runner_pass( $slice ),
			'migration' => self::state(),
			'queue'     => self::queue_state(),
		);
		/* Continue in the background only after real progress (same rule as cron). */
		$progressed = 'migration' === $pass
			? ( ! empty( $slice['needsContinuation'] ) && 'progressed' === (string) ( $slice['status'] ?? '' ) )
			: ( class_exists( 'Mobo_Core_Self_Runner' ) && Mobo_Core_Self_Runner::should_continue_after_result( $slice ) );
		if ( $progressed && class_exists( 'Mobo_Core_Self_Runner' ) ) {
			$kick = Mobo_Core_Self_Runner::kick( 'backend-kick-continuation', true );
			$body['continuation'] = is_array( $kick ) ? sanitize_key( (string) ( $kick['status'] ?? '' ) ) : '';
		}
		return self::response( 200, $body );
	}

	/**
	 * Review (decay2) #1: on kick-only hosts the 8 s kick slice can never fit an
	 * image unit; while image imports starve, a runner pass gets 14 s.
	 *
	 * @return int
	 */
	public static function kick_budget_cap() {
		return ( class_exists( 'Mobo_Core_Image_Sync' ) && method_exists( 'Mobo_Core_Image_Sync', 'import_starved' ) && Mobo_Core_Image_Sync::import_starved() )
			? self::BUDGET_IMAGE_STARVED
			: self::BUDGET;
	}

	/**
	 * Atomically claim the per-site kick slot.
	 *
	 * @param int $now Now.
	 * @return int 0 when claimed, else seconds to wait.
	 */
	private static function claim_slot( $now ) {
		global $wpdb;
		$token = absint( $now ) . ':' . ( function_exists( 'wp_generate_password' ) ? wp_generate_password( 12, false, false ) : (string) wp_rand() );
		$sql   = $wpdb->prepare(
			"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')
			 ON DUPLICATE KEY UPDATE option_value = IF( CAST( SUBSTRING_INDEX( option_value, ':', 1 ) AS UNSIGNED ) <= %d OR CAST( SUBSTRING_INDEX( option_value, ':', 1 ) AS UNSIGNED ) > %d, VALUES( option_value ), option_value )",
			self::RATE_OPTION,
			$token,
			absint( $now ) - self::MIN_INTERVAL,
			absint( $now ) + 300
		);
		$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::RATE_OPTION, 'options' );
		}
		$stored = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::RATE_OPTION ) );
		return self::retry_after( $stored, $token, $now );
	}

	/** @param array $result Cron runner result. @return array */
	private static function compact_runner_pass( $result ) {
		$webhook = isset( $result['webhookQueue'] ) && is_array( $result['webhookQueue'] ) ? $result['webhookQueue'] : array();
		$migration = isset( $result['databaseMigration'] ) && is_array( $result['databaseMigration'] ) ? $result['databaseMigration'] : array();
		return array(
			'status'            => sanitize_key( (string) ( $result['status'] ?? '' ) ),
			'needsContinuation' => ! empty( $result['needsContinuation'] ),
			'rounds'            => absint( $result['rounds'] ?? 0 ),
			'webhookProcessed'  => absint( $webhook['processed'] ?? 0 ),
			'webhookFailed'     => absint( $webhook['failed'] ?? 0 ),
			'migrationStatus'   => sanitize_key( (string) ( $migration['status'] ?? '' ) ),
			'backfillBlocked'     => absint( $migration['backfillBlocked'] ?? 0 ),
		);
	}

	/**
	 * Queue depth + Source revision convergence (installation-wide), so the
	 * Backend can tell "converged" from "accepted but still queued".
	 *
	 * @return array
	 */
	public static function queue_state( $with_revisions = true ) {
		$state = array(
			'pendingEvents'  => 0,
			'dueEvents'      => 0,
			'failedEvents'   => 0,
			'pendingFiles'   => 0,
			'workPending'    => false,
			'revisions'      => $with_revisions ? self::revision_convergence() : array(),
		);
		/* Before the Connection foundation (103412) the queue tables lack their
		 * connection_id columns: reading them only logs database errors. */
		$foundation         = ! class_exists( 'Mobo_Core_Migration' ) || Mobo_Core_Migration::runtime_foundation_ready();
		$state['available'] = $foundation;
		try {
			if ( $state['available'] && class_exists( 'Mobo_Core_Webhook_Queue' ) ) {
				$queue = new Mobo_Core_Webhook_Queue();
				$q     = $queue->get_installation_status();
				/* Audit-5: a failed SQL read does not throw; get_summary() reports
				 * readFailed with zeros. Unknown is not zero. */
				if ( ! empty( $q['tableMetricsReadFailed'] ) || ( isset( $q['tableMetricsAvailable'] ) && false === $q['tableMetricsAvailable'] ) ) {
					$state['available'] = false;
					$state['error']     = 'queue_metrics_read_failed';
					/* Audit-6: only the table metrics are unknown; pendingFiles is a
					 * filesystem count and stays. */
					$q = array( 'pendingFiles' => $q['pendingFiles'] ?? 0 );
				}
				$state['pendingEvents'] = absint( $q['pendingTableEvents'] ?? 0 ) + absint( $q['processingTableEvents'] ?? 0 );
				$state['dueEvents']     = absint( $q['dueTableEvents'] ?? 0 );
				$state['failedEvents']  = absint( $q['failedTableEvents'] ?? 0 );
				$state['pendingFiles']  = absint( $q['pendingFiles'] ?? 0 );
				$state['workPending']   = ! empty( $q['hasPending'] ) || $state['pendingEvents'] > 0 || $state['pendingFiles'] > 0;
			}
		} catch ( Throwable $e ) {
			$state['error'] = sanitize_text_field( get_class( $e ) );
			$state['available'] = false; /* audit-4: unknown is not zero */
		}
		/* Audit-6: the foundation is in place but the queue could not be read, so
		 * the work left is unknown. Unknown counts as pending: the kick runs a
		 * runner pass and answers "kicked", never "complete". (Before the
		 * foundation the migration itself is pending, so nothing is needed here.) */
		$state['queueUnknown'] = $foundation && empty( $state['available'] );
		/* Converge-page: a pending post-upgrade convergence start is runner work:
		 * the kick runs a runner pass (which advances its paged scan). */
		/* Review #2: not while the stage only waits for signed provisioning (it
		 * could never finish, and the kick would never answer complete). */
		$state['convergencePending'] = '1' === (string) get_option( 'mobo_core_103473_post_upgrade_convergence_pending', '0' )
			&& 'awaiting-provisioning' !== (string) get_option( 'mobo_core_103473_post_upgrade_convergence_deferred_reason', '' );
		/* Review (decay2) #1: due image imports are runner work too, so a kick-only
		 * host keeps importing images after the webhook queue drained (one cheap
		 * indexed check, only after the Connection foundation). */
		$state['imagesDue'] = false;
		if ( $foundation && class_exists( 'Mobo_Core_Image_Queue' ) && Mobo_Core_Image_Queue::table_exists()
			&& ( ! class_exists( 'Mobo_Core_Settings' ) || Mobo_Core_Settings::enabled( 'mobo_core_image_queue_enabled', '1' ) ) ) {
			try {
				$image_queue        = new Mobo_Core_Image_Queue();
				$state['imagesDue'] = method_exists( $image_queue, 'has_due' ) ? (bool) $image_queue->has_due() : $image_queue->count_due() > 0;
			} catch ( Throwable $e ) {
				$state['imagesDue'] = false;
			}
		}
		$state['workPending']  = $state['workPending'] || $state['queueUnknown'] || $state['convergencePending'] || $state['imagesDue'] || ! empty( $state['revisions']['behind'] );
		$state['pendingWebhookJobs'] = absint( $state['pendingEvents'] ) + absint( $state['pendingFiles'] );
		return $state;
	}

	const CLASSIFY_LIMIT  = 500;
	const NOT_CREATED_AGE = 86400;

	/**
	 * Pure (audit-3): why a behind row must not keep "converged" false ('' = it counts).
	 *
	 * @param array $row Behind row: connection_id, product_guid, woo_id, last_received_at.
	 * @param array $ctx enabled => array<int,bool>, quarantined => callable(int):bool,
	 *                   terminal => array<string,bool>, now => int.
	 * @return string connection_disabled|quarantined|terminal_failure|not_created_24h|''
	 */
	public static function exclusion_reason( $row, $ctx ) {
		$cid = absint( $row['connection_id'] ?? 0 );
		if ( ! empty( $ctx['enabled'] ) && ! isset( $ctx['enabled'][ $cid ] ) ) {
			return 'connection_disabled';
		}
		$woo = absint( $row['woo_id'] ?? 0 );
		if ( $woo > 0 && isset( $ctx['quarantined'] ) && is_callable( $ctx['quarantined'] ) && call_user_func( $ctx['quarantined'], $woo ) ) {
			return 'quarantined';
		}
		$guid = (string) ( $row['product_guid'] ?? '' );
		if ( '' !== $guid && ! empty( $ctx['terminal'][ $guid ] ) ) {
			return 'terminal_failure';
		}
		if ( $woo <= 0 ) {
			$received = strtotime( (string) ( $row['last_received_at'] ?? '' ) . ' UTC' );
			if ( false !== $received && ( absint( $ctx['now'] ?? time() ) - $received ) > self::NOT_CREATED_AGE ) {
				return 'not_created_24h';
			}
		}
		return '';
	}

	/**
	 * Desired vs applied Source revision over Custom Storage products/variants.
	 * desired_revision is raised when an event is ACCEPTED (Revision_Intake), so a
	 * received-but-unapplied event keeps converged false. Rows that will never be
	 * applied by the normal path (disabled Connection, quarantined object,
	 * terminally failed product - each reported as a problem elsewhere - or a
	 * placeholder whose Woo object was never created within 24 h) are excluded and
	 * counted by reason instead.
	 *
	 * @return array
	 */
	public static function revision_convergence() {
		global $wpdb;
		$out = array( 'available' => false, 'productsBehind' => 0, 'variantsBehind' => 0, 'behind' => 0, 'maxDesiredRevision' => 0, 'maxAppliedRevision' => 0, 'converged' => false, 'excludedCount' => 0, 'excludedReasons' => array(), 'classifiedLimited' => false );
		if ( ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready() || ! class_exists( 'Mobo_Core_Product_State_Repository' ) || ! class_exists( 'Mobo_Core_Variant_State_Repository' ) ) {
			return $out;
		}
		$ctx    = self::exclusion_context();
		$tables = array(
			'products' => array( Mobo_Core_Product_State_Repository::table_name(), 'woo_product_id' ),
			'variants' => array( Mobo_Core_Variant_State_Repository::table_name(), 'woo_variation_id' ),
		);
		foreach ( $tables as $kind => $spec ) {
			list( $table, $woo_col ) = $spec;
			$wpdb->last_error = '';
			$row = $wpdb->get_row( "SELECT SUM(desired_revision > applied_revision) AS behind, MAX(desired_revision) AS max_desired, MAX(applied_revision) AS max_applied FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
			if ( '' !== (string) $wpdb->last_error || ! is_array( $row ) ) {
				return $out;
			}
			$behind = absint( $row['behind'] ?? 0 );
			$out['maxDesiredRevision'] = max( $out['maxDesiredRevision'], absint( $row['max_desired'] ?? 0 ) );
			$out['maxAppliedRevision'] = max( $out['maxAppliedRevision'], absint( $row['max_applied'] ?? 0 ) );
			if ( $behind > 0 ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT connection_id, product_guid, {$woo_col} AS woo_id, last_received_at FROM {$table} WHERE desired_revision > applied_revision LIMIT %d", self::CLASSIFY_LIMIT ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table/column.
				if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
					return $out;
				}
				$out['classifiedLimited'] = $out['classifiedLimited'] || $behind > count( $rows );
				foreach ( $rows as $r ) {
					$reason = self::exclusion_reason( $r, $ctx );
					if ( '' === $reason ) {
						continue;
					}
					$behind--;
					$out['excludedCount']++;
					$out['excludedReasons'][ $reason ] = absint( $out['excludedReasons'][ $reason ] ?? 0 ) + 1;
				}
			}
			$out[ $kind . 'Behind' ] = max( 0, $behind );
		}
		/* Audit-4: received products that do not exist yet (intake markers). */
		$pending = self::marker_backlog( $ctx );
		if ( null === $pending ) {
			return $out;
		}
		$out['receivedNotCreated'] = $pending['behind'];
		foreach ( $pending['excluded'] as $reason => $n ) {
			$out['excludedCount'] += $n;
			$out['excludedReasons'][ $reason ] = absint( $out['excludedReasons'][ $reason ] ?? 0 ) + $n;
		}
		$out['available'] = true;
		$out['behind']    = $out['productsBehind'] + $out['variantsBehind'] + $out['receivedNotCreated'];
		$out['converged'] = 0 === $out['behind'];
		/* JSON object even when empty ({} not []): one shape for the Backend. */
		$out['excludedReasons'] = (object) $out['excludedReasons'];
		return $out;
	}

	/**
	 * Pure (audit-4): one intake marker against its product row ('' row = none yet).
	 *
	 * @param array      $marker [rev, at].
	 * @param array|null $row    woo_product_id, applied_revision of the product row.
	 * @param int        $now    Now.
	 * @return string satisfied|behind|not_created_24h
	 */
	public static function marker_state( $marker, $row, $now ) {
		if ( is_array( $row ) && absint( $row['woo_product_id'] ?? 0 ) > 0 && absint( $row['applied_revision'] ?? 0 ) >= absint( $marker['rev'] ?? 0 ) ) {
			return 'satisfied';
		}
		if ( ( ! is_array( $row ) || absint( $row['woo_product_id'] ?? 0 ) <= 0 ) && ( absint( $now ) - absint( $marker['at'] ?? 0 ) ) > self::NOT_CREATED_AGE ) {
			return 'not_created_24h';
		}
		return 'behind';
	}

	/** @return array{behind:int,excluded:array}|null Null on a read error. */
	private static function marker_backlog( $ctx ) {
		global $wpdb;
		$out = array( 'behind' => 0, 'excluded' => array() );
		if ( ! class_exists( 'Mobo_Core_Revision_Intake' ) || ! method_exists( 'Mobo_Core_Revision_Intake', 'markers' ) ) {
			return $out;
		}
		$markers = Mobo_Core_Revision_Intake::markers();
		if ( empty( $markers ) ) {
			return $out;
		}
		$by_cid = array();
		foreach ( $markers as $key => $m ) {
			$parts = explode( '|', (string) $key, 2 );
			if ( 2 === count( $parts ) && is_array( $m ) ) {
				$by_cid[ absint( $parts[0] ) ][ $parts[1] ] = $m;
			}
		}
		$table = Mobo_Core_Product_State_Repository::table_name();
		foreach ( $by_cid as $cid => $set ) {
			if ( ! empty( $ctx['enabled'] ) && ! isset( $ctx['enabled'][ $cid ] ) ) {
				$out['excluded']['connection_disabled'] = absint( $out['excluded']['connection_disabled'] ?? 0 ) + count( $set );
				continue;
			}
			$guids = array_keys( $set );
			$ph    = implode( ',', array_fill( 0, count( $guids ), '%s' ) );
			$wpdb->last_error = '';
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT product_guid, woo_product_id, applied_revision FROM {$table} WHERE connection_id = %d AND product_guid IN ({$ph})", array_merge( array( $cid ), $guids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
			if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
				return null;
			}
			$found = array();
			foreach ( $rows as $r ) {
				$found[ (string) $r['product_guid'] ] = $r;
			}
			foreach ( $set as $guid => $m ) {
				$state = ! empty( $ctx['terminal'][ $guid ] ) ? 'terminal_failure' : self::marker_state( $m, $found[ $guid ] ?? null, absint( $ctx['now'] ?? time() ) );
				if ( 'behind' === $state ) {
					$out['behind']++;
				} elseif ( 'satisfied' !== $state ) {
					$out['excluded'][ $state ] = absint( $out['excluded'][ $state ] ?? 0 ) + 1;
				}
			}
		}
		return $out;
	}

	/** @return array Context for exclusion_reason() (one read each). */
	private static function exclusion_context() {
		$enabled = array();
		if ( class_exists( 'Mobo_Core_Connection_Repository' ) && method_exists( 'Mobo_Core_Connection_Repository', 'list_enabled' ) ) {
			foreach ( (array) Mobo_Core_Connection_Repository::list_enabled() as $c ) {
				if ( is_array( $c ) && absint( $c['id'] ?? 0 ) > 0 ) {
					$enabled[ absint( $c['id'] ) ] = true;
				}
			}
		}
		$terminal = array();
		if ( class_exists( 'Mobo_Core_Revision_Recovery' ) && method_exists( 'Mobo_Core_Revision_Recovery', 'records' ) ) {
			$records = Mobo_Core_Revision_Recovery::records();
			foreach ( (array) ( $records['products'] ?? array() ) as $guid => $rec ) {
				if ( is_array( $rec ) && 'failed' === (string) ( $rec['state'] ?? '' ) ) {
					$terminal[ (string) $guid ] = true;
				}
			}
		}
		return array(
			'enabled'     => $enabled,
			'quarantined' => class_exists( 'Mobo_Core_Migration_Quarantine' ) ? array( 'Mobo_Core_Migration_Quarantine', 'is_marked' ) : null,
			'terminal'    => $terminal,
			'now'         => time(),
		);
	}

	/**
	 * Fresh webhook queue counts for Health (live overlay) and the kick response.
	 *
	 * @return array
	 */
	public static function live_queue_counts() {
		$q = self::queue_state( false );
		if ( empty( $q['available'] ) ) {
			return array();
		}
		return array(
			'pendingWebhookJobs' => absint( $q['pendingEvents'] ) + absint( $q['pendingFiles'] ),
			'failedWebhookJobs'  => absint( $q['failedEvents'] ),
		);
	}

	/** @param array $slice Runner result. @return array */
	private static function compact_pass( $slice ) {
		$workers = array();
		foreach ( (array) ( $slice['workers'] ?? array() ) as $name => $worker ) {
			if ( is_array( $worker ) ) {
				$workers[ sanitize_key( (string) $name ) ] = sanitize_key( (string) ( $worker['status'] ?? '' ) );
			}
		}
		$progress = self::progress_view();
		return array(
			'status'              => sanitize_key( (string) ( $slice['status'] ?? '' ) ),
			'needsContinuation'   => ! empty( $slice['needsContinuation'] ),
			'elapsedMs'           => absint( $slice['elapsedMs'] ?? 0 ),
			'iterations'          => absint( $slice['iterations'] ?? 0 ),
			'workers'             => $workers,
			/* Review: the Backend kicker needs the backfill state and the progress
			 * fingerprint to tell "stalled" from "slow but progressing". */
			'backfill'            => self::compact_backfill( isset( $slice['backfill'] ) && is_array( $slice['backfill'] ) ? $slice['backfill'] : null ),
			'progressFingerprint' => $progress['progressFingerprint'],
			'progressAt'          => $progress['progressAt'],
		);
	}

	/**
	 * Backfill state for the Backend: {status, systemic, blocked, quarantined,
	 * gaps, nextRetryAt}. Read live when the slice did not carry it.
	 *
	 * @param array|null $backfill Slice backfill block.
	 * @return array
	 */
	private static function compact_backfill( $backfill = null ) {
		if ( ! is_array( $backfill ) && class_exists( 'Mobo_Core_Storage_Backfill' ) && method_exists( 'Mobo_Core_Storage_Backfill', 'health' ) ) {
			try {
				$backfill = Mobo_Core_Storage_Backfill::health();
			} catch ( Throwable $e ) {
				$backfill = null;
			}
		}
		if ( ! is_array( $backfill ) ) {
			return array( 'status' => 'unavailable', 'systemic' => 0, 'blocked' => 0, 'degraded' => 0, 'quarantined' => 0, 'gaps' => 0, 'nextRetryAt' => 0, 'blockedObject' => null, 'excluded' => 0 );
		}
		return array(
			'status'      => sanitize_key( (string) ( $backfill['status'] ?? '' ) ),
			'systemic'    => absint( $backfill['systemic'] ?? 0 ),
			'blocked'     => absint( $backfill['blocked'] ?? 0 ),
			'degraded'    => absint( $backfill['degraded'] ?? 0 ),
			'quarantined' => absint( $backfill['quarantined'] ?? 0 ),
			'gaps'        => absint( $backfill['gaps'] ?? 0 ),
			'nextRetryAt' => absint( $backfill['nextRetryAt'] ?? 0 ),
			'blockedObject' => isset( $backfill['blockedObject'] ) && is_array( $backfill['blockedObject'] ) ? $backfill['blockedObject'] : null,
			'excluded'    => absint( $backfill['excluded'] ?? 0 ),
			'excludedObjects' => isset( $backfill['excludedObjects'] ) && is_array( $backfill['excludedObjects'] ) ? $backfill['excludedObjects'] : array(),
		);
	}

	/** @return array{progressFingerprint:string,progressAt:int} From the saved migration status snapshot. */
	private static function progress_view() {
		$snapshot = class_exists( 'Mobo_Core_Migration_Quarantine' ) ? Mobo_Core_Migration_Quarantine::status_snapshot() : array();
		return array(
			'progressFingerprint' => sanitize_key( (string) ( $snapshot['progressFingerprint'] ?? '' ) ),
			'progressAt'          => absint( $snapshot['progressAt'] ?? 0 ),
		);
	}

	/**
	 * Read-only migration state for the Backend.
	 *
	 * @return array
	 */
	public static function state() {
		$db_version = trim( (string) get_option( 'mobo_core_db_version', '' ) );
		$code       = defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '';
		$state      = array(
			'codeVersion'       => $code,
			'dbVersion'         => $db_version,
			'stamped'           => '' !== $code && $code === $db_version,
			'complete'          => false,
			'connectionStorage' => class_exists( 'Mobo_Core_Connection_Repository' ) && Mobo_Core_Connection_Repository::table_exists(),
			'foundationReady'   => false,
			'runtimeReady'      => false,
			'runtimeReason'     => '',
			'backfill'          => self::compact_backfill(),
		);
		$state = array_merge( $state, self::progress_view() );
		try {
			if ( class_exists( 'Mobo_Core_Migration' ) ) {
				$state['complete']        = ! Mobo_Core_Migration::needs_budgeted_migration_slice();
				$state['foundationReady'] = Mobo_Core_Migration::runtime_foundation_ready();
				$reason                   = '';
				$state['runtimeReady']    = (bool) Mobo_Core_Migration::normal_runtime_ready( $reason );
				$state['runtimeReason']   = sanitize_key( (string) $reason );
			}
		} catch ( Throwable $e ) {
			$state['error'] = sanitize_text_field( get_class( $e ) );
		}
		return $state;
	}

	/**
	 * @param int   $code        HTTP status.
	 * @param array $body        Body.
	 * @param int   $retry_after Retry-After seconds (0 = none).
	 * @return WP_REST_Response
	 */
	private static function response( $code, $body, $retry_after = 0 ) {
		$response = new WP_REST_Response( $body, $code );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		if ( $retry_after > 0 ) {
			$response->header( 'Retry-After', (string) absint( $retry_after ) );
		}
		return $response;
	}
}
