<?php
/**
 * MoboCore Health / Sync Health last-good snapshot layer.
 *
 * r2 security contract:
 * - NEVER intercept REST before the endpoint permission_callback.
 * - Health snapshots are served only from rest_dispatch_request, which runs
 *   after route matching, validation and permission_callback.
 * - Expensive Health collectors run in background refresh mode.
 * - Sync Health operational audit is served from a durable last-good snapshot
 *   and refreshed outside ordinary admin page reads.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Health_Read_Cache {

	const REST_SNAPSHOT_TRANSIENT = 'mobo_core_health_rest_snapshot_v2';
	const REST_SNAPSHOT_OPTION    = 'mobo_core_health_rest_snapshot_last_good_v2';
	const AUX_SNAPSHOT_OPTION     = 'mobo_core_health_aux_snapshot_v2';
	const CPANEL_SNAPSHOT_OPTION  = 'mobo_core_health_cpanel_http_snapshot_v2';
	const REST_SNAPSHOT_STATE_KEY = 'health_rest_snapshot_last_good_v2';
	const AUX_SNAPSHOT_STATE_KEY  = 'health_aux_snapshot_v2';
	const CPANEL_SNAPSHOT_STATE_KEY = 'health_cpanel_http_snapshot_v2';
	const SYNC_SNAPSHOT_STATE_PREFIX = 'sync_health_operational_last_good_v2_';

	const REFRESH_LOCK_OPTION     = 'mobo_core_health_snapshot_refresh_lock_v2';
	const CRON_HOOK               = 'mobo_core_health_snapshot_refresh_v2';
	const SYNC_CRON_HOOK          = 'mobo_core_sync_health_snapshot_refresh_v2';
	const CRON_SCHEDULE           = 'mobo_core_health_every_minute_v2';

	const HEALTH_REFRESH_REQUESTED_OPTION = 'mobo_core_health_snapshot_refresh_requested_at';
	const HEALTH_BACKGROUND_SUCCESS_OPTION = 'mobo_core_health_snapshot_last_background_success_at';
	const SYNC_REFRESH_REQUESTED_AT_OPTION = 'mobo_core_sync_health_snapshot_refresh_requested_at';
	const SYNC_REFRESH_REQUESTED_LIMIT_OPTION = 'mobo_core_sync_health_snapshot_refresh_requested_limit';
	/** Review #1: detail rows the background snapshot scan always collects. */
	const SYNC_SCAN_LIMIT = 500;
	const SYNC_BACKGROUND_SUCCESS_OPTION = 'mobo_core_sync_health_snapshot_last_background_success_at';

	const SYNC_TRANSIENT_PREFIX   = 'mobo_core_sync_health_operational_snapshot_v2_';
	const SYNC_OPTION_PREFIX      = 'mobo_core_sync_health_operational_last_good_v2_';

	private static $booted          = false;
	private static $refreshing      = false;
	private static $sync_refreshing = false;
	private static $refresh_lock_token = '';

	/** Namespace volatile cache keys by active/default Connection. */
	private static function connection_cache_key( $base ) {
		$id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		return sanitize_key( (string) $base ) . '_c' . $id;
	}

	/** Read a large durable snapshot. Legacy fallback exists only before strict cutover. */
	private static function durable_snapshot_get( $legacy_option, $state_key, $default = array() ) {
		if ( class_exists( 'Mobo_Core_State_Store' ) && Mobo_Core_State_Store::is_available() ) {
			if ( ! class_exists( 'Mobo_Core_Large_Runtime_Storage' ) || Mobo_Core_Large_Runtime_Storage::legacy_fallback_allowed() ) { Mobo_Core_State_Store::migrate_option( $legacy_option, $state_key ); }
			return Mobo_Core_State_Store::get( $state_key, $default );
		}
		if ( class_exists( 'Mobo_Core_Large_Runtime_Storage' ) && ! Mobo_Core_Large_Runtime_Storage::legacy_fallback_allowed() ) { return $default; }
		if ( class_exists( 'Mobo_Core_Connection_Context' ) && method_exists( 'Mobo_Core_Connection_Context', 'legacy_default_owner_allowed' ) && ! Mobo_Core_Connection_Context::legacy_default_owner_allowed() ) { return $default; }
		return get_option( $legacy_option, $default );
	}

	/** Persist a large durable snapshot; wp_options fallback is upgrade-only. */
	private static function durable_snapshot_set( $legacy_option, $state_key, $value ) {
		$legacy_owner_allowed = ! class_exists( 'Mobo_Core_Connection_Context' ) || ! method_exists( 'Mobo_Core_Connection_Context', 'legacy_default_owner_allowed' ) || Mobo_Core_Connection_Context::legacy_default_owner_allowed();
		if ( class_exists( 'Mobo_Core_State_Store' ) && Mobo_Core_State_Store::is_available() ) {
			if ( ! Mobo_Core_State_Store::set( $state_key, $value ) ) { return false; }
			if ( $legacy_owner_allowed && ( ! class_exists( 'Mobo_Core_Large_Runtime_Storage' ) || Mobo_Core_Large_Runtime_Storage::legacy_fallback_allowed() ) ) {
				delete_option( $legacy_option );
				wp_cache_delete( $legacy_option, 'options' );
			}
			return true;
		}
		if ( class_exists( 'Mobo_Core_Large_Runtime_Storage' ) && ! Mobo_Core_Large_Runtime_Storage::legacy_fallback_allowed() ) { return false; }
		if ( ! $legacy_owner_allowed ) { return false; }
		return class_exists( 'Mobo_Core_Durable_State_Policy' )
			? Mobo_Core_Durable_State_Policy::update_option_verified( $legacy_option, $value, false )
			: update_option( $legacy_option, $value, false );
	}

	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		/*
		 * 10.33.53: snapshot refresh ownership belongs to the deterministic Mobo
		 * real-cron runner. Keep the hook callbacks registered only for backward
		 * compatibility with explicit do_action() callers; this class no longer
		 * creates WP-Cron schedules.
		 */
		add_action( self::CRON_HOOK, array( __CLASS__, 'refresh_now' ) );
		add_action( self::SYNC_CRON_HOOK, array( __CLASS__, 'refresh_sync_health_snapshot' ), 10, 1 );

		/*
		 * SECURITY: rest_dispatch_request runs after permission_callback.
		 * Do not move this to rest_pre_dispatch.
		 */
		add_filter( 'rest_dispatch_request', array( __CLASS__, 'serve_health_snapshot' ), 10, 4 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'capture_health_snapshot' ), 999, 3 );

		/*
		 * The legacy reporter can call cPanel directly. During ordinary Health
		 * reads we substitute the last-good HTTP response. During background
		 * refresh we allow the real request and retain only a serializable,
		 * successful response.
		 */
		add_filter( 'pre_http_request', array( __CLASS__, 'serve_cpanel_http_snapshot' ), 10, 3 );
		add_filter( 'http_response', array( __CLASS__, 'capture_cpanel_http_snapshot' ), 10, 3 );
	}

	public static function cron_schedules( $schedules ) {
		if ( ! isset( $schedules[ self::CRON_SCHEDULE ] ) ) {
			$schedules[ self::CRON_SCHEDULE ] = array(
				'interval' => 60,
				'display'  => 'MoboCore Health Snapshot (60 seconds)',
			);
		}
		return $schedules;
	}

	public static function ensure_schedule() {
		/* Deprecated compatibility shim. Final architecture does not schedule WP-Cron. */
		self::schedule_near_refresh();
		self::schedule_sync_refresh( 20 );
	}

	public static function is_refreshing() {
		return self::$refreshing;
	}

	public static function is_sync_refreshing() {
		return self::$sync_refreshing;
	}

	private static function is_health_route( $request ) {
		return $request instanceof WP_REST_Request
			&& 'GET' === strtoupper( (string) $request->get_method() )
			&& '/mobo-core/v1/health' === $request->get_route();
	}

	private static function get_health_snapshot() {
		$snapshot = get_transient( self::connection_cache_key( self::REST_SNAPSHOT_TRANSIENT ) );
		if ( is_array( $snapshot ) ) {
			return $snapshot;
		}

		$snapshot = self::durable_snapshot_get( self::REST_SNAPSHOT_OPTION, self::REST_SNAPSHOT_STATE_KEY, array() );
		return is_array( $snapshot ) ? $snapshot : array();
	}

	private static function snapshot_to_response( $snapshot, $stale = false ) {
		if ( ! is_array( $snapshot ) || ! isset( $snapshot['body'] ) || ! is_array( $snapshot['body'] ) ) {
			return null;
		}

		$status   = isset( $snapshot['status'] ) ? absint( $snapshot['status'] ) : 200;
		$response = new WP_REST_Response( $snapshot['body'], $status > 0 ? $status : 200 );

		if ( ! empty( $snapshot['headers'] ) && is_array( $snapshot['headers'] ) ) {
			foreach ( $snapshot['headers'] as $name => $value ) {
				if ( is_scalar( $name ) && is_scalar( $value ) ) {
					$response->header( (string) $name, (string) $value );
				}
			}
		}

		$generated = isset( $snapshot['generatedAt'] ) ? absint( $snapshot['generatedAt'] ) : 0;
		$age       = $generated > 0 ? max( 0, time() - $generated ) : 0;

		$response->header( 'X-Mobo-Health-Snapshot', '1' );
		$response->header( 'X-Mobo-Health-Snapshot-Age', (string) $age );
		$response->header( 'X-Mobo-Health-Snapshot-Stale', $stale ? '1' : '0' );

		return $response;
	}

	/** @return bool Plugin runs in its unsupported-platform mode (32-bit PHP or simulation). */
	private static function platform_unsupported() {
		return class_exists( 'Mobo_Core_Dependencies' ) && method_exists( 'Mobo_Core_Dependencies', 'platform_requirements_met' )
			&& ! Mobo_Core_Dependencies::platform_requirements_met();
	}

	/**
	 * Serve a cached Health result only after the endpoint permission callback
	 * has succeeded. WordPress calls this filter from respond_to_request().
	 */
	public static function serve_health_snapshot( $dispatch_result, $request, $route, $handler ) {
		if ( null !== $dispatch_result || self::$refreshing || ! self::is_health_route( $request ) ) {
			return $dispatch_result;
		}
		/* Audit-3: on an unsupported platform (32-bit PHP) the live route answers
		 * platform-unsupported; a stored snapshot from a supported past must not. */
		if ( self::platform_unsupported() ) {
			return $dispatch_result;
		}

		$snapshot = self::get_health_snapshot();
		if ( ! is_array( $snapshot ) || empty( $snapshot['generatedAt'] ) ) {
			self::schedule_near_refresh();
			return $dispatch_result;
		}

		/* S1: a database copy (clone/staging/backup restore) carries the original
		 * site's last-good snapshot. Never answer with another site's identity or
		 * with a clone verdict that no longer matches the live guard: compute live. */
		if ( ! self::snapshot_matches_current_site( $snapshot ) ) {
			self::schedule_near_refresh();
			return $dispatch_result;
		}

		/* 10.34.78: a body built by another plugin version describes another build
		 * (gates, capabilities, integrity): answer live, once; the live answer is
		 * captured as the new snapshot. */
		if ( self::snapshot_plugin_version( $snapshot ) !== ( defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '' ) ) {
			self::schedule_near_refresh();
			return $dispatch_result;
		}
		/* 10.34.79: two builds of the same version (e.g. a re-built release) differ
		 * in pluginBuildFingerprint; a body cached by the previous build is answered
		 * live once (the manifest hash is one file read, not a full integrity scan). */
		if ( (string) ( $snapshot['buildId'] ?? '' ) !== self::current_build_id() ) {
			self::schedule_near_refresh();
			return $dispatch_result;
		}

		$age = max( 0, time() - absint( $snapshot['generatedAt'] ) );
		/* Batch A: product Revision recovery must not wait for a full snapshot
		 * refresh (a busy runner defers it for many minutes). */
		$snapshot = self::with_live_recovery_fields( $snapshot );
		/* 10.34.78: the gate fields (migration state, upgradeAllowed, DB version,
		 * money contract, purchase block, recovery hold) are always live. */
		$snapshot = self::with_live_gate_fields( $snapshot );

		if ( $age <= 120 ) {
			$response = self::snapshot_to_response( $snapshot, false );
			return $response instanceof WP_REST_Response ? $response : $dispatch_result;
		}

		/*
		 * Stale-while-revalidate. A last-good snapshot remains usable while a
		 * bounded background refresh is requested. We prefer stale diagnostic
		 * data to a 30-second admin/Portal timeout.
		 */
		self::schedule_near_refresh();
		$response = self::snapshot_to_response( $snapshot, true );
		return $response instanceof WP_REST_Response ? $response : $dispatch_result;
	}

	/**
	 * Batch A: overlay the cheap, live product-recovery fields (open full-snapshot
	 * requests, revisionRecovery) on a cached Health body, so the Backend sees a
	 * request at its next pull even while the full snapshot refresh is deferred.
	 *
	 * @param array $snapshot Stored snapshot.
	 * @return array
	 */
	public static function with_live_recovery_fields( $snapshot ) {
		if ( ! is_array( $snapshot ) || ! isset( $snapshot['body'] ) || ! is_array( $snapshot['body'] )
			|| ! class_exists( 'Mobo_Core_Health_Reporter' ) || ! method_exists( 'Mobo_Core_Health_Reporter', 'live_recovery_fields' ) ) {
			return $snapshot;
		}
		try {
			$live = Mobo_Core_Health_Reporter::live_recovery_fields();
		} catch ( Throwable $e ) {
			return $snapshot;
		}
		if ( ! is_array( $live ) || empty( $live ) ) {
			return $snapshot;
		}
		if ( isset( $snapshot['body']['data'] ) && is_array( $snapshot['body']['data'] ) ) {
			foreach ( $live as $key => $value ) {
				$snapshot['body']['data'][ $key ] = $value;
			}
		} else {
			foreach ( $live as $key => $value ) {
				$snapshot['body'][ $key ] = $value;
			}
		}
		return $snapshot;
	}

	/**
	 * Plugin version a cached Health body was built by ('' when unknown).
	 *
	 * @param array $snapshot Stored snapshot.
	 * @return string
	 */
	/** @return string Hash of the installed manifest: changes with every build. */
	public static function current_build_id() {
		static $id = null;
		if ( null === $id ) {
			$file = defined( 'MOBO_CORE_PLUGIN_DIR' ) ? MOBO_CORE_PLUGIN_DIR . 'mobo-core-manifest.json' : '';
			$hash = '' !== $file && is_readable( $file ) ? md5_file( $file ) : false;
			$id   = is_string( $hash ) ? $hash : '';
		}
		return $id;
	}

	public static function snapshot_plugin_version( $snapshot ) {
		$body = is_array( $snapshot ) && isset( $snapshot['body'] ) && is_array( $snapshot['body'] ) ? $snapshot['body'] : array();
		if ( isset( $body['pluginVersion'] ) && is_scalar( $body['pluginVersion'] ) ) {
			return (string) $body['pluginVersion'];
		}
		if ( isset( $body['data']['pluginVersion'] ) && is_scalar( $body['data']['pluginVersion'] ) ) {
			return (string) $body['data']['pluginVersion'];
		}
		return '';
	}

	/**
	 * 10.34.78: overlay the live gate fields (Mobo_Core_Health_Reporter::live_gate_fields)
	 * on a cached Health body and say so in the body (liveFields.generatedAt,
	 * liveFields.keys). X-Mobo-Health-Snapshot-Age stays the age of the rest.
	 *
	 * @param array $snapshot Stored snapshot.
	 * @return array
	 */
	public static function with_live_gate_fields( $snapshot ) {
		if ( ! is_array( $snapshot ) || ! isset( $snapshot['body'] ) || ! is_array( $snapshot['body'] )
			|| ! class_exists( 'Mobo_Core_Health_Reporter' ) || ! method_exists( 'Mobo_Core_Health_Reporter', 'live_gate_fields' ) ) {
			return $snapshot;
		}
		$has_data = isset( $snapshot['body']['data'] ) && is_array( $snapshot['body']['data'] );
		try {
			$live = Mobo_Core_Health_Reporter::live_gate_fields( $has_data ? $snapshot['body']['data'] : $snapshot['body'] );
		} catch ( Throwable $e ) {
			return $snapshot;
		}
		if ( ! is_array( $live ) || empty( $live ) ) {
			return $snapshot;
		}
		$live['liveFields'] = array(
			'generatedAt'         => time(),
			'snapshotGeneratedAt' => absint( $snapshot['generatedAt'] ?? 0 ),
			'keys'                => array_keys( $live ),
		);
		foreach ( $live as $key => $value ) {
			if ( $has_data ) {
				$snapshot['body']['data'][ $key ] = $value;
			} else {
				$snapshot['body'][ $key ] = $value;
			}
		}
		if ( $has_data && isset( $live['pluginVersion'] ) ) {
			$snapshot['body']['pluginVersion'] = $live['pluginVersion'];
		}
		return $snapshot;
	}

	const PRIORITY_MAX_AGE        = 300;
	const PRIORITY_RETRY_SECONDS  = 60;
	const PRIORITY_MIN_BUDGET     = 3.0;
	const PRIORITY_ATTEMPT_OPTION = 'mobo_core_health_priority_refresh_attempt_at';

	/**
	 * Pure (10.34.78): why the cached Health body must be rebuilt before other
	 * runner work ('' = it is fresh enough). A busy shop's slices can use their
	 * whole budget for hours, so the leftover-budget refresh alone starves.
	 *
	 * @param array $snapshot Stored snapshot.
	 * @param array $live     pluginVersion, dbVersion, runtimeReady (bool|null), retirementComplete (bool|null).
	 * @param int   $now      Unix time.
	 * @return string
	 */
	public static function priority_refresh_reason( $snapshot, $live, $now ) {
		if ( ! is_array( $snapshot ) || empty( $snapshot['generatedAt'] ) || ! isset( $snapshot['body'] ) || ! is_array( $snapshot['body'] ) ) {
			return 'missing';
		}
		$live = is_array( $live ) ? $live : array();
		if ( absint( $now ) - absint( $snapshot['generatedAt'] ) >= self::PRIORITY_MAX_AGE ) {
			return 'stale';
		}
		if ( self::snapshot_plugin_version( $snapshot ) !== (string) ( $live['pluginVersion'] ?? '' ) ) {
			return 'plugin-version';
		}
		$data = isset( $snapshot['body']['data'] ) && is_array( $snapshot['body']['data'] ) ? $snapshot['body']['data'] : $snapshot['body'];
		$dm   = isset( $data['databaseMigration'] ) && is_array( $data['databaseMigration'] ) ? $data['databaseMigration'] : array();
		$snap_db = isset( $data['pluginDatabaseVersion'] ) ? (string) $data['pluginDatabaseVersion'] : (string) ( $dm['databaseVersion'] ?? '' );
		if ( $snap_db !== (string) ( $live['dbVersion'] ?? '' ) ) {
			return 'db-version';
		}
		$ms = isset( $dm['snapshot'] ) && is_array( $dm['snapshot'] ) ? $dm['snapshot'] : array();
		foreach ( array( 'runtimeReady', 'retirementComplete' ) as $key ) {
			if ( isset( $live[ $key ] ) && null !== $live[ $key ] && (bool) $live[ $key ] !== ! empty( $ms[ $key ] ) ) {
				return 'migration-state';
			}
		}
		return '';
	}

	/** @return array Live identity for priority_refresh_reason() (options only). */
	private static function live_identity() {
		$ms = class_exists( 'Mobo_Core_Migration_Quarantine' ) ? Mobo_Core_Migration_Quarantine::status_snapshot() : array();
		return array(
			'pluginVersion'      => defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '',
			'dbVersion'          => sanitize_text_field( (string) get_option( 'mobo_core_db_version', '' ) ),
			'runtimeReady'       => array_key_exists( 'runtimeReady', $ms ) ? ! empty( $ms['runtimeReady'] ) : null,
			'retirementComplete' => array_key_exists( 'retirementComplete', $ms ) ? ! empty( $ms['retirementComplete'] ) : null,
		);
	}

	/**
	 * 10.34.78: called by the real-cron runner at the START of a slice (before
	 * queue work). Rebuilds the Health snapshot when it is older than
	 * PRIORITY_MAX_AGE or the plugin/DB version or migration state changed since
	 * it was built. At most one attempt per PRIORITY_RETRY_SECONDS, so a failing
	 * refresh cannot eat every slice.
	 *
	 * @param float $deadline Absolute microtime deadline, or 0.
	 * @return array
	 */
	public static function refresh_priority_from_real_cron( $deadline = 0.0 ) {
		if ( self::platform_unsupported() ) {
			return array( 'status' => 'skipped-platform', 'reason' => '' );
		}
		$now    = time();
		$reason = self::priority_refresh_reason( self::get_health_snapshot(), self::live_identity(), $now );
		if ( '' === $reason ) {
			return array( 'status' => 'fresh', 'reason' => '' );
		}
		$last = absint( Mobo_Core_Settings::get( self::PRIORITY_ATTEMPT_OPTION, 0 ) );
		if ( $last > 0 && $last <= $now && ( $now - $last ) < self::PRIORITY_RETRY_SECONDS ) {
			return array( 'status' => 'throttled', 'reason' => $reason );
		}
		if ( (float) $deadline > 0 && microtime( true ) + self::PRIORITY_MIN_BUDGET >= (float) $deadline ) {
			return array( 'status' => 'deferred-budget', 'reason' => $reason );
		}
		Mobo_Core_Settings::update( self::PRIORITY_ATTEMPT_OPTION, $now, false );
		return array( 'status' => self::refresh_now() ? 'refreshed' : 'failed', 'reason' => $reason );
	}

	/**
	 * Whether a cached Health body was generated for THIS site address and the
	 * current clone-guard verdict. Snapshots without the fields (older releases)
	 * are accepted unchanged.
	 *
	 * @param array $snapshot Stored snapshot.
	 * @return bool
	 */
	public static function snapshot_matches_current_site( $snapshot ) {
		$body = is_array( $snapshot ) && isset( $snapshot['body'] ) && is_array( $snapshot['body'] ) ? $snapshot['body'] : array();
		$data = isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : $body;
		if ( ! class_exists( 'Mobo_Core_Clone_Guard' ) ) {
			return true;
		}
		if ( isset( $data['siteUrl'] ) && is_scalar( $data['siteUrl'] ) && '' !== (string) $data['siteUrl'] ) {
			/* Same source the Health body uses (home_url), so filtered/multilingual
			 * home URLs compare like for like. */
			$current = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
			if ( '' !== $current && Mobo_Core_Clone_Guard::site_key( (string) $data['siteUrl'] ) !== Mobo_Core_Clone_Guard::site_key( $current ) ) {
				return false;
			}
		}
		if ( array_key_exists( 'cloneSuspected', $data ) ) {
			if ( (bool) $data['cloneSuspected'] !== (bool) Mobo_Core_Clone_Guard::is_clone_suspected() ) {
				return false;
			}
		}
		return true;
	}

	private static function store_health_response( $response ) {
		if ( ! $response instanceof WP_REST_Response ) {
			return false;
		}

		$status = absint( $response->get_status() );
		$body   = $response->get_data();

		if ( $status < 200 || $status >= 300 || ! is_array( $body ) ) {
			return false;
		}

		if ( isset( $body['success'] ) && false === (bool) $body['success'] ) {
			return false;
		}

		$headers = $response->get_headers();
		if ( ! is_array( $headers ) ) {
			$headers = array();
		}
		unset(
			$headers['X-Mobo-Health-Snapshot'],
			$headers['X-Mobo-Health-Snapshot-Age'],
			$headers['X-Mobo-Health-Snapshot-Stale']
		);

		$safe_headers = array();
		foreach ( $headers as $name => $value ) {
			if ( is_scalar( $name ) && is_scalar( $value ) ) {
				$safe_headers[ (string) $name ] = (string) $value;
			}
		}

		$snapshot = array(
			'schemaVersion' => 2,
			'generatedAt'   => time(),
			'buildId'       => self::current_build_id(),
			'status'        => $status,
			'headers'       => $safe_headers,
			'body'          => $body,
		);

		set_transient( self::connection_cache_key( self::REST_SNAPSHOT_TRANSIENT ), $snapshot, DAY_IN_SECONDS );
		if ( ! self::durable_snapshot_set( self::REST_SNAPSHOT_OPTION, self::REST_SNAPSHOT_STATE_KEY, $snapshot ) ) { return false; }
		Mobo_Core_Settings::update( 'mobo_core_health_snapshot_last_success_at', time(), false );
		Mobo_Core_Settings::delete( 'mobo_core_health_snapshot_last_error' );
		return true;
	}

	public static function capture_health_snapshot( $response, $server, $request ) {
		if ( self::platform_unsupported() ) {
			return $response; /* audit-3: never store a platform-unsupported answer */
		}
		if ( ! self::is_health_route( $request ) || ! $response instanceof WP_REST_Response ) {
			return $response;
		}

		/*
		 * Never re-store a response that was itself served from the last-good cache.
		 * Re-capturing it would reset generatedAt and make stale diagnostic data look
		 * fresh forever when WP-Cron is disabled.
		 */
		$headers = $response->get_headers();
		if ( is_array( $headers ) ) {
			foreach ( $headers as $name => $value ) {
				if ( 0 === strcasecmp( (string) $name, 'X-Mobo-Health-Snapshot' )
					&& '1' === trim( is_array( $value ) ? implode( ',', $value ) : (string) $value ) ) {
					return $response;
				}
			}
		}

		self::store_health_response( $response );
		return $response;
	}

	private static function schedule_near_refresh() {
		$now      = time();
		$existing = absint( Mobo_Core_Settings::get( self::HEALTH_REFRESH_REQUESTED_OPTION, 0 ) );
		if ( $existing <= 0 || ( $now - $existing ) >= 30 ) {
			Mobo_Core_Settings::update( self::HEALTH_REFRESH_REQUESTED_OPTION, $now, false );
		}
	}

	private static function acquire_refresh_lock() {
		if ( ! class_exists( 'Mobo_Core_Lock' ) ) {
			return false;
		}
		$token = Mobo_Core_Lock::acquire( 'health_snapshot_refresh', 180 );
		if ( false === $token ) {
			return false;
		}
		self::$refresh_lock_token = (string) $token;
		return true;
	}

	private static function release_refresh_lock() {
		if ( '' !== self::$refresh_lock_token && class_exists( 'Mobo_Core_Lock' ) ) {
			Mobo_Core_Lock::release( 'health_snapshot_refresh', self::$refresh_lock_token );
		}
		self::$refresh_lock_token = '';
	}

	public static function refresh_now() {
		if ( self::$refreshing || ! self::acquire_refresh_lock() ) {
			return false;
		}

		self::$refreshing = true;

		try {
			self::refresh_auxiliary_stats();

			$request = new WP_REST_Request( 'GET', '/mobo-core/v1/health' );
			$connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
			$connection = ( $connection_id > 0 && class_exists( 'Mobo_Core_Connection_Repository' ) )
				? Mobo_Core_Connection_Repository::get_by_id( $connection_id )
				: null;
			$sec = is_array( $connection )
				? trim( (string) ( $connection['security_code'] ?? '' ) )
				: '';

			if ( '' === $sec ) {
				Mobo_Core_Settings::update( 'mobo_core_health_snapshot_last_error', 'Health refresh cannot authenticate because X-SEC is empty.', false );
				return false;
			}

			$request->set_header( 'X-SEC', $sec );
			if ( is_array( $connection ) && ! empty( $connection['webhook_id'] ) ) {
				$request->set_header( 'X-Mobo-Webhook-Id', (string) $connection['webhook_id'] );
			}
			$request->set_header( 'X-Mobo-Webhook-Test', '1' );
			$request->set_header( 'Cache-Control', 'no-cache, no-store' );

			$response = rest_do_request( $request );

			if ( $response instanceof WP_REST_Response ) {
				$status = absint( $response->get_status() );
				if ( $status >= 200 && $status < 300 && self::store_health_response( $response ) ) {
					Mobo_Core_Settings::update( self::HEALTH_BACKGROUND_SUCCESS_OPTION, time(), false );
					Mobo_Core_Settings::delete( self::HEALTH_REFRESH_REQUESTED_OPTION );
					return true;
				}
				Mobo_Core_Settings::update( 'mobo_core_health_snapshot_last_error', 'Health refresh HTTP ' . $status, false );
				return false;
			}

			Mobo_Core_Settings::update( 'mobo_core_health_snapshot_last_error', 'Health refresh did not return WP_REST_Response.', false );
			return false;
		} catch ( Throwable $e ) {
			Mobo_Core_Settings::update( 'mobo_core_health_snapshot_last_error', 'Health snapshot refresh failed with an internal exception.', false );
			return false;
		} finally {
			self::$refreshing = false;
			self::release_refresh_lock();
		}
	}

	/** Count legacy webhook files owned by the effective Connection. */
	private static function count_owned_legacy_webhook_files( $pattern ) {
		$files = glob( (string) $pattern );
		if ( ! is_array( $files ) || empty( $files ) ) { return 0; }
		$current_connection_id = class_exists( 'Mobo_Core_Connection_Context' )
			? absint( Mobo_Core_Connection_Context::get_effective_connection_id() )
			: 0;
		$default_connection_id = 0;
		if ( class_exists( 'Mobo_Core_Connection_Repository' ) ) {
			$default = Mobo_Core_Connection_Repository::get_default();
			$default_connection_id = is_array( $default ) ? absint( $default['id'] ?? 0 ) : 0;
		}
		$count = 0;
		foreach ( $files as $file ) {
			if ( ! is_string( $file ) || ! is_file( $file ) || ! is_readable( $file ) ) { continue; }
			$contents = file_get_contents( $file );
			$data = is_string( $contents ) && '' !== trim( $contents ) ? json_decode( $contents, true ) : null;
			if ( is_array( $data ) && array_key_exists( 'connectionId', $data ) ) {
				if ( $current_connection_id > 0 && absint( $data['connectionId'] ) === $current_connection_id ) { $count++; }
				continue;
			}
			/* Pre-Multi-Connection or malformed fallback files are Default-owned. */
			if ( $default_connection_id > 0 && $current_connection_id === $default_connection_id ) { $count++; }
		}
		return $count;
	}

	public static function refresh_auxiliary_stats() {
		$pending = 0;
		$failed  = 0;

		if ( defined( 'MOBO_CORE_WEBHOOK_FILE_DIR' ) ) {
			$pending = self::count_owned_legacy_webhook_files( trailingslashit( MOBO_CORE_WEBHOOK_FILE_DIR ) . '*.json' );
			$failed  = self::count_owned_legacy_webhook_files( trailingslashit( MOBO_CORE_WEBHOOK_FILE_DIR ) . 'failed/*.json' );
		}

		$as_past_due = null;
		$as_failed   = null;

		/*
		 * Reuse the reporter's canonical private counter while refresh mode is
		 * enabled. The reporter patch only short-circuits ordinary read paths.
		 */
		if ( class_exists( 'Mobo_Core_Health_Reporter' ) ) {
			try {
				$rc       = new ReflectionClass( 'Mobo_Core_Health_Reporter' );
				$reporter = $rc->newInstanceWithoutConstructor();
				$method   = new ReflectionMethod( 'Mobo_Core_Health_Reporter', 'get_action_scheduler_count' );
				if ( method_exists( $method, 'setAccessible' ) ) {
					$method->setAccessible( true );
				}
				$as_past_due = $method->invoke( $reporter, 'pending', true );
				$as_failed   = $method->invoke( $reporter, 'failed', false );
			} catch ( Throwable $e ) {
				$as_past_due = null;
				$as_failed   = null;
			}
		}

		$snapshot = array(
			'schemaVersion'          => 2,
			'generatedAt'            => time(),
			'legacyWebhookPending'   => $pending,
			'legacyWebhookFailed'    => $failed,
			'actionSchedulerPastDue' => $as_past_due,
			'actionSchedulerFailed'  => $as_failed,
		);

		self::durable_snapshot_set( self::AUX_SNAPSHOT_OPTION, self::AUX_SNAPSHOT_STATE_KEY, $snapshot );
		return $snapshot;
	}

	public static function get_legacy_webhook_file_stats() {
		$snapshot = self::durable_snapshot_get( self::AUX_SNAPSHOT_OPTION, self::AUX_SNAPSHOT_STATE_KEY, array() );
		if ( ! is_array( $snapshot ) || empty( $snapshot['generatedAt'] ) ) {
			self::schedule_near_refresh();
			return array( 'pending' => 0, 'failed' => 0, 'generatedAt' => 0, 'stale' => true );
		}

		$age = max( 0, time() - absint( $snapshot['generatedAt'] ) );
		if ( $age > 120 ) {
			self::schedule_near_refresh();
		}

		return array(
			'pending'     => isset( $snapshot['legacyWebhookPending'] ) ? absint( $snapshot['legacyWebhookPending'] ) : 0,
			'failed'      => isset( $snapshot['legacyWebhookFailed'] ) ? absint( $snapshot['legacyWebhookFailed'] ) : 0,
			'generatedAt' => absint( $snapshot['generatedAt'] ),
			'stale'       => $age > 120,
		);
	}

	public static function get_action_scheduler_count_snapshot( $status, $past_due ) {
		$snapshot = self::durable_snapshot_get( self::AUX_SNAPSHOT_OPTION, self::AUX_SNAPSHOT_STATE_KEY, array() );
		if ( ! is_array( $snapshot ) || empty( $snapshot['generatedAt'] ) ) {
			self::schedule_near_refresh();
			return null;
		}

		$age = max( 0, time() - absint( $snapshot['generatedAt'] ) );
		if ( $age > 120 ) {
			self::schedule_near_refresh();
		}

		if ( $past_due && 'pending' === (string) $status ) {
			return isset( $snapshot['actionSchedulerPastDue'] ) && null !== $snapshot['actionSchedulerPastDue']
				? absint( $snapshot['actionSchedulerPastDue'] )
				: null;
		}

		if ( ! $past_due && 'failed' === (string) $status ) {
			return isset( $snapshot['actionSchedulerFailed'] ) && null !== $snapshot['actionSchedulerFailed']
				? absint( $snapshot['actionSchedulerFailed'] )
				: null;
		}

		return null;
	}

	private static function sync_key( $prefix, $limit ) {
		return $prefix . max( 1, absint( $limit ) );
	}

	private static function schedule_sync_refresh( $limit ) {
		$limit    = max( 1, absint( $limit ) );
		$now      = time();
		$existing = absint( Mobo_Core_Settings::get( self::SYNC_REFRESH_REQUESTED_AT_OPTION, 0 ) );
		if ( $existing <= 0 || ( $now - $existing ) >= 30 ) {
			Mobo_Core_Settings::update( self::SYNC_REFRESH_REQUESTED_AT_OPTION, $now, false );
		}
		if ( absint( Mobo_Core_Settings::get( self::SYNC_REFRESH_REQUESTED_LIMIT_OPTION, 0 ) ) !== $limit ) {
			Mobo_Core_Settings::update( self::SYNC_REFRESH_REQUESTED_LIMIT_OPTION, $limit, false );
		}
	}

	/**
	 * A last-good Sync Health snapshot must represent a completed operational
	 * classification. Transport/query/storage failures return an array too, but
	 * must never replace the previous known-good snapshot.
	 *
	 * @param mixed $result Candidate result.
	 * @return bool
	 */
	private static function sync_health_result_is_usable( $result ) {
		if ( ! is_array( $result ) ) {
			return false;
		}

		$status = sanitize_key( (string) ( isset( $result['operationalStatus'] ) ? $result['operationalStatus'] : '' ) );
		return '' !== $status && 'unavailable' !== $status;
	}

	/**
	 * Return a last-good operational Sync Health result. Ordinary page reads do
	 * not run the full Product Map scan once a snapshot exists.
	 */
	public static function get_sync_health_operational_snapshot( $limit, $max_age = 0 ) {
		$limit = max( 1, absint( $limit ) );
		$key   = self::connection_cache_key( self::sync_key( self::SYNC_TRANSIENT_PREFIX, $limit ) );

		$wrapper = get_transient( $key );
		if ( ! is_array( $wrapper ) ) {
			$legacy_key = self::sync_key( self::SYNC_OPTION_PREFIX, $limit );
			$state_key  = self::SYNC_SNAPSHOT_STATE_PREFIX . $limit;
			$wrapper    = self::durable_snapshot_get( $legacy_key, $state_key, array() );
		}

		if ( ! is_array( $wrapper ) || ! isset( $wrapper['result'] ) || ! self::sync_health_result_is_usable( $wrapper['result'] ) ) {
			self::schedule_sync_refresh( $limit );
			return null;
		}

		$generated = isset( $wrapper['generatedAt'] ) ? absint( $wrapper['generatedAt'] ) : 0;
		$age       = $generated > 0 ? max( 0, time() - $generated ) : PHP_INT_MAX;
		$published = isset( $wrapper['publishedAt'] ) ? absint( $wrapper['publishedAt'] ) : $generated;
		$pub_age   = $published > 0 ? max( 0, time() - $published ) : PHP_INT_MAX;

		/* Review #5: a long paged scan publishes data older than 60 s by design;
		 * refresh by publication age, or every read would restart a scan. */
		if ( $pub_age > 60 ) {
			self::schedule_sync_refresh( $limit );
		}

		/* A2-8: decisions (targeted convergence) must not act on an old snapshot. */
		if ( absint( $max_age ) > 0 && $age > absint( $max_age ) ) {
			return null;
		}

		$result = $wrapper['result'];
		$result['snapshotGeneratedAt'] = $generated;
		return $result;
	}

	public static function store_sync_health_operational_snapshot( $limit, $result, $generated_at = 0 ) {
		if ( ! self::sync_health_result_is_usable( $result ) ) {
			return false;
		}

		$limit   = max( 1, absint( $limit ) );
		$wrapper = array(
			'schemaVersion' => 2,
			/* Review #5: a paged scan's data is as old as its first page: age checks
			 * (decision max-age) use the scan start; publishedAt drives refreshes. */
			'generatedAt'   => absint( $generated_at ) > 0 ? min( time(), absint( $generated_at ) ) : time(),
			'publishedAt'   => time(),
			'limit'         => $limit,
			'result'        => $result,
		);

		set_transient( self::connection_cache_key( self::sync_key( self::SYNC_TRANSIENT_PREFIX, $limit ) ), $wrapper, 10 * MINUTE_IN_SECONDS );
		if ( ! self::durable_snapshot_set( self::sync_key( self::SYNC_OPTION_PREFIX, $limit ), self::SYNC_SNAPSHOT_STATE_PREFIX . $limit, $wrapper ) ) { return false; }
		Mobo_Core_Settings::update( 'mobo_core_sync_health_snapshot_last_success_at', time(), false );
		Mobo_Core_Settings::delete( 'mobo_core_sync_health_snapshot_last_error' );
		return true;
	}

	public static function refresh_sync_health_snapshot( $limit = 20 ) {
		if ( self::$sync_refreshing || ! class_exists( 'Mobo_Core_Sync_Health' ) ) {
			return false;
		}

		$limit = max( 1, absint( $limit ) );
		self::$sync_refreshing = true;

		try {
			$method = new ReflectionMethod( 'Mobo_Core_Sync_Health', 'get_operational_dashboard_status' );
			if ( method_exists( $method, 'setAccessible' ) ) {
				$method->setAccessible( true );
			}

			$target = null;
			if ( ! $method->isStatic() ) {
				$rc     = new ReflectionClass( 'Mobo_Core_Sync_Health' );
				$target = $rc->newInstanceWithoutConstructor();
			}

			$args = array();
			if ( $method->getNumberOfParameters() > 0 ) {
				$args[] = $limit;
			}
			/* Background/Admin snapshots must stay targeted. Passing only the limit
			 * leaves Sync Health's $deep_structure parameter at its forensic default
			 * (true), which hydrates the full WooCommerce catalog and can turn a
			 * dashboard/cache refresh into an hours-long operation on large stores. */
			if ( $method->getNumberOfParameters() > 1 ) {
				$args[] = false;
			}

			$result = $method->invokeArgs( $target, $args );
			if ( self::sync_health_result_is_usable( $result ) && self::store_sync_health_operational_snapshot( $limit, $result ) ) {
				Mobo_Core_Settings::update( self::SYNC_BACKGROUND_SUCCESS_OPTION, time(), false );
				Mobo_Core_Settings::delete( self::SYNC_REFRESH_REQUESTED_AT_OPTION );
				Mobo_Core_Settings::delete( self::SYNC_REFRESH_REQUESTED_LIMIT_OPTION );
				return true;
			}

			$reason = is_array( $result ) ? sanitize_key( (string) ( isset( $result['operationalReason'] ) ? $result['operationalReason'] : '' ) ) : '';
			$error  = '' !== $reason
				? 'Operational Sync Health refresh unavailable: ' . $reason
				: 'Operational Sync Health refresh did not return a usable result.';
			Mobo_Core_Settings::update( 'mobo_core_sync_health_snapshot_last_error', $error, false );
			return false;
		} catch ( Throwable $e ) {
			Mobo_Core_Settings::update( 'mobo_core_sync_health_snapshot_last_error', 'Sync Health refresh failed with an internal exception.', false );
			return false;
		} finally {
			self::$sync_refreshing = false;
		}
	}


	/**
	 * Advance the paged operational Sync Health scan by one deadline-bounded slice
	 * and publish the snapshot when it completes.
	 *
	 * @param int   $limit    Detail limit.
	 * @param float $deadline Absolute microtime deadline (0 = short default).
	 * @return string refreshed|in-progress|failed
	 */
	public static function refresh_sync_health_snapshot_paged( $limit, $deadline ) {
		$step = self::advance_sync_health_scan( $limit, $deadline );
		return (string) $step['status'];
	}

	/**
	 * Converge-page: one deadline/memory-bounded slice of a paged operational
	 * scan; on completion (owner-aware scans only) the snapshot is published for
	 * $limit and trimmed for 20 and 15 rows, and the result is returned.
	 *
	 * @param int    $limit        Detail limit.
	 * @param float  $deadline     Absolute microtime deadline.
	 * @param string $scan_key     Independent scan key ('' = the snapshot refresh).
	 * @param bool   $ignore_owner Classify ignoring the targeted-recovery owner (never published).
	 * @return array{status:string,result?:array,progress?:array}
	 */
	public static function advance_sync_health_scan( $limit, $deadline, $scan_key = '', $ignore_owner = false ) {
		if ( self::$sync_refreshing ) {
			return array( 'status' => 'in-progress' );
		}
		$limit = max( 1, absint( $limit ) );
		self::$sync_refreshing = true;
		try {
			$page = Mobo_Core_Sync_Health::run_operational_scan_page( $limit, (float) $deadline, 200, 0, (string) $scan_key, (bool) $ignore_owner );
			$limit = max( $limit, absint( $page['limit'] ?? 0 ) ); /* review #1: the scan's own (larger) limit */
			if ( empty( $page['complete'] ) ) {
				if ( 'in-progress' === (string) ( $page['status'] ?? '' ) ) {
					return array( 'status' => 'in-progress', 'progress' => array( 'processed' => absint( $page['processed'] ?? 0 ), 'cursor' => absint( $page['cursor'] ?? 0 ), 'memoryStopped' => ! empty( $page['memoryStopped'] ) ) );
				}
				Mobo_Core_Settings::update( 'mobo_core_sync_health_snapshot_last_error', 'Operational Sync Health refresh unavailable: ' . sanitize_key( (string) ( $page['status'] ?? '' ) ), false );
				return array( 'status' => 'failed' );
			}
			$result = isset( $page['result'] ) && is_array( $page['result'] ) ? $page['result'] : array();
			if ( ! self::sync_health_result_is_usable( $result ) ) {
				Mobo_Core_Settings::update( 'mobo_core_sync_health_snapshot_last_error', 'Operational Sync Health refresh did not return a usable result.', false );
				return array( 'status' => 'failed' );
			}
			if ( $ignore_owner ) {
				return array( 'status' => 'refreshed', 'result' => $result ); /* A2-8: never cached */
			}
			$started = absint( $result['scanStartedAt'] ?? 0 );
			if ( ! self::store_sync_health_operational_snapshot( $limit, $result, $started ) ) {
				return array( 'status' => 'failed' );
			}
			/* The /health payload asks for 15 detail rows, the admin for 20 and the
			 * worker for 500; same scan, first rows. */
			foreach ( array( 500, 20, 15 ) as $small ) {
				if ( $limit > $small ) {
					$trimmed = $result;
					foreach ( array( 'unownedRows', 'verificationRows', 'activeRetryRows', 'terminalRows' ) as $list_key ) {
						if ( isset( $trimmed[ $list_key ] ) && is_array( $trimmed[ $list_key ] ) ) {
							$trimmed[ $list_key ] = array_slice( $trimmed[ $list_key ], 0, $small );
						}
					}
					self::store_sync_health_operational_snapshot( $small, $trimmed, $started );
				}
			}
			Mobo_Core_Settings::update( self::SYNC_BACKGROUND_SUCCESS_OPTION, time(), false );
			Mobo_Core_Settings::delete( self::SYNC_REFRESH_REQUESTED_AT_OPTION );
			Mobo_Core_Settings::delete( self::SYNC_REFRESH_REQUESTED_LIMIT_OPTION );
			return array( 'status' => 'refreshed', 'result' => $result );
		} catch ( Throwable $e ) {
			Mobo_Core_Settings::update( 'mobo_core_sync_health_snapshot_last_error', 'Sync Health refresh failed with an internal exception.', false );
			return array( 'status' => 'failed' );
		} finally {
			self::$sync_refreshing = false;
		}
	}

	/**
	 * Converge-page: ask for a snapshot refresh instead of running the full scan
	 * inline (the paged real-cron refresh picks it up).
	 *
	 * @param int $limit Detail limit.
	 * @return void
	 */
	public static function request_sync_refresh( $limit = 20 ) {
		self::schedule_sync_refresh( max( 1, absint( $limit ) ) );
	}

	/**
	 * Refresh stale/requested snapshots from the deterministic real-cron runner.
	 *
	 * Health refresh can include an 8-second cPanel request, so it only starts when
	 * the caller still has at least 10 seconds of runner budget. Sync Health gets a
	 * smaller 4-second floor. A busy runner simply carries the durable request to
	 * the next invocation instead of falling back to WP-Cron.
	 *
	 * @param float $deadline Absolute microtime deadline, or 0 for no deadline.
	 * @return array
	 */
	public static function refresh_due_from_real_cron( $deadline = 0.0 ) {
		$deadline = (float) $deadline;
		$now      = time();
		$result   = array(
			'success' => true,
			'status'  => 'not-due',
			'health'  => 'not-due',
			'sync'    => 'not-due',
		);

		$health_requested = absint( Mobo_Core_Settings::get( self::HEALTH_REFRESH_REQUESTED_OPTION, 0 ) ) > 0;
		$health_last      = absint( Mobo_Core_Settings::get( self::HEALTH_BACKGROUND_SUCCESS_OPTION, 0 ) );
		$health_due       = $health_requested || $health_last <= 0 || ( $now - $health_last ) >= 120;

		if ( $health_due ) {
			if ( $deadline > 0 && microtime( true ) + 10.0 >= $deadline ) {
				$result['health'] = 'deferred-budget';
			} else {
				$result['health'] = self::refresh_now() ? 'refreshed' : 'failed';
				if ( 'failed' === $result['health'] ) {
					$result['success'] = false;
				}
			}
		}

		$sync_requested = absint( Mobo_Core_Settings::get( self::SYNC_REFRESH_REQUESTED_AT_OPTION, 0 ) ) > 0;
		$sync_last      = absint( Mobo_Core_Settings::get( self::SYNC_BACKGROUND_SUCCESS_OPTION, 0 ) );
		$sync_paged     = class_exists( 'Mobo_Core_Sync_Health' ) && method_exists( 'Mobo_Core_Sync_Health', 'run_operational_scan_page' );
		$sync_resuming  = $sync_paged && Mobo_Core_Sync_Health::operational_scan_in_progress();
		$sync_due       = $sync_resuming || $sync_requested || $sync_last <= 0 || ( $now - $sync_last ) >= 300;
		/* Review #1: the background scan always collects SYNC_SCAN_LIMIT rows (or
		 * more when asked) and is trimmed on publish, so callers asking 15/20/500
		 * never restart it. */
		$sync_limit     = max( self::SYNC_SCAN_LIMIT, absint( Mobo_Core_Settings::get( self::SYNC_REFRESH_REQUESTED_LIMIT_OPTION, 20 ) ) );

		if ( $sync_due ) {
			/* The paged scan only needs a little headroom: it stops ~1 s before the
			 * deadline and resumes from its durable cursor on the next cron request. */
			$floor = $sync_paged ? 2.5 : 4.0;
			if ( $deadline > 0 && microtime( true ) + $floor >= $deadline ) {
				$result['sync'] = 'deferred-budget';
			} elseif ( $sync_paged ) {
				$result['sync'] = self::refresh_sync_health_snapshot_paged( $sync_limit, $deadline );
				if ( 'failed' === $result['sync'] ) {
					$result['success'] = false;
				}
			} else {
				$result['sync'] = self::refresh_sync_health_snapshot( $sync_limit ) ? 'refreshed' : 'failed';
				if ( 'failed' === $result['sync'] ) {
					$result['success'] = false;
				}
			}
		}

		if ( 'not-due' !== $result['health'] || 'not-due' !== $result['sync'] ) {
			$result['status'] = $result['success'] ? 'processed' : 'partial';
		}
		$result['healthLastBackgroundSuccessAt'] = absint( Mobo_Core_Settings::get( self::HEALTH_BACKGROUND_SUCCESS_OPTION, 0 ) );
		$result['syncLastBackgroundSuccessAt']   = absint( Mobo_Core_Settings::get( self::SYNC_BACKGROUND_SUCCESS_OPTION, 0 ) );
		return $result;
	}

	private static function is_cpanel_health_request( $args ) {
		if ( ! is_array( $args ) || empty( $args['headers'] ) ) {
			return false;
		}

		$headers = $args['headers'];
		$auth    = '';

		if ( is_array( $headers ) ) {
			foreach ( $headers as $name => $value ) {
				if ( 0 === strcasecmp( (string) $name, 'Authorization' ) ) {
					$auth = is_array( $value ) ? implode( ',', $value ) : (string) $value;
					break;
				}
			}
		}

		if ( 0 !== stripos( trim( $auth ), 'cpanel ' ) ) {
			return false;
		}

		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 16 ) as $frame ) {
			if ( isset( $frame['class'] ) && 'Mobo_Core_Health_Reporter' === $frame['class'] ) {
				return true;
			}
		}

		return false;
	}

	public static function serve_cpanel_http_snapshot( $preempt, $args, $url ) {
		if ( self::$refreshing || ! self::is_cpanel_health_request( $args ) ) {
			return $preempt;
		}

		$snapshot = self::durable_snapshot_get( self::CPANEL_SNAPSHOT_OPTION, self::CPANEL_SNAPSHOT_STATE_KEY, array() );
		if ( is_array( $snapshot ) && ! empty( $snapshot['generatedAt'] ) && isset( $snapshot['response'] ) && is_array( $snapshot['response'] ) ) {
			$age = max( 0, time() - absint( $snapshot['generatedAt'] ) );
			if ( $age <= 900 ) {
				if ( $age > 300 ) {
					self::schedule_near_refresh();
				}
				return $snapshot['response'];
			}
		}

		self::schedule_near_refresh();
		return new WP_Error( 'mobo_core_health_cpanel_snapshot_pending', 'cPanel health data is refreshing in background.' );
	}

	public static function capture_cpanel_http_snapshot( $response, $args, $url ) {
		if ( ! self::$refreshing || ! self::is_cpanel_health_request( $args ) || ! is_array( $response ) ) {
			return $response;
		}

		$code = absint( wp_remote_retrieve_response_code( $response ) );
		if ( $code >= 200 && $code < 300 ) {
			$retrieved_headers = wp_remote_retrieve_headers( $response );
			if ( is_object( $retrieved_headers ) && method_exists( $retrieved_headers, 'getAll' ) ) {
				$retrieved_headers = $retrieved_headers->getAll();
			}
			if ( ! is_array( $retrieved_headers ) ) {
				$retrieved_headers = array();
			}

			$safe_response = array(
				'headers'  => $retrieved_headers,
				'body'     => (string) wp_remote_retrieve_body( $response ),
				'response' => array(
					'code'    => $code,
					'message' => (string) wp_remote_retrieve_response_message( $response ),
				),
				'cookies'  => array(),
				'filename' => null,
			);

			$cpanel_snapshot = array(
				'schemaVersion' => 2,
				'generatedAt'   => time(),
				'urlHash'       => hash( 'sha256', (string) $url ),
				'response'      => $safe_response,
			);
			self::durable_snapshot_set( self::CPANEL_SNAPSHOT_OPTION, self::CPANEL_SNAPSHOT_STATE_KEY, $cpanel_snapshot );
		}

		return $response;
	}
}

Mobo_Core_Health_Read_Cache::boot();
