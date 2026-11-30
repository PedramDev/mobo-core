<?php
/**
 * Read-only feasibility self-check for the 10.34 upgrade and migration.
 *
 * Probe release 10.33.68 (contract: PROBE-10.33.68-CONTRACT.md). Answers "will
 * the 10.34.78 upgrade and migration succeed on this site?" and caches the
 * answer in the option mobo_core_upgrade_readiness (autoload no) for /health.
 *
 * Rules:
 * - Never migrates, never touches real data, Woo settings, store behaviour or
 *   the upgrade barrier. The only writes are the cache/request options, one
 *   scratch directory WP_PLUGIN_DIR/.mobo-preflight-<rand> and one scratch table
 *   {prefix}mobo_preflight_probe, both always removed in a finally path.
 * - A run holds the runtime lock "upgrade_preflight" (short TTL), so two runs
 *   never overlap, and never starts while an upgrade barrier is active.
 * - Every check is isolated: a Throwable becomes status "unknown".
 * - /health only reads the cache (health_fields()); it never runs a probe.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class Mobo_Core_Upgrade_Preflight {

	const OPTION               = 'mobo_core_upgrade_readiness';
	const DUE_OPTION           = 'mobo_core_upgrade_preflight_due_at';
	const SCHEDULED_FOR_OPTION = 'mobo_core_upgrade_preflight_scheduled_for';
	const CRON_HOOK            = 'mobo_core_upgrade_preflight_event';
	const ATTEMPT_OPTION       = 'mobo_core_upgrade_preflight_last_attempt_at';
	const FINISH_OPTION        = 'mobo_core_upgrade_preflight_last_finish_at';
	const LOOPBACK_OPTION      = 'mobo_core_upgrade_preflight_loopback_at';
	const LOCK_NAME            = 'upgrade_preflight';

	/*
	 * Short lease, renewed before every check. The longest check is the bounded
	 * 20 s COUNT, so a live run keeps it; a dead run's lease is gone within 30 s,
	 * below the smallest effective upgrade drain timeout (45 s), so a stale
	 * preflight lock can never make the drain report blocked-site-busy. A live
	 * run sees an active barrier at the next check boundary and stops.
	 */
	const LOCK_TTL             = 30;
	const BACKOFF_SECONDS      = 1800; // A run that started but never finished: wait 30 min.
	const COUNT_TIMEOUT_SECONDS = 20;

	const SCHEMA        = 1;
	const TARGET_SERIES = '10.34';

	const THROTTLE_SECONDS     = 600;   // On-demand runs: at most once per 10 minutes.
	const DAILY_SECONDS        = 86400; // Scheduled re-check.
	const HEALTH_STALE_SECONDS = 93600; // /health schedules a run when the cache is older than 26 h.
	const AFTER_UPGRADE_DELAY  = 120;   // About 2 minutes after activation/upgrade.
	const RUNNER_MIN_BUDGET    = 10.0;  // Seconds of runner budget a scheduled run needs.

	const PROBE_TABLE      = 'mobo_preflight_probe';
	/* Same shape as the updater's hidden siblings (.mobo-core-probe-<YmdHis>-<8 hex>),
	 * so the stale-sibling cleanup of 10.33.68 and 10.34.78 also removes leftovers. */
	const PROBE_DIR_PREFIX = '.mobo-core-probe-';

	const DATA_ROWS_WARN = 2000000;

	/*
	 * Conservative migration throughput for the 10.34.78 postmeta retirement
	 * (steps 103394-103396). Source: reports/FINAL-MIGRATION-RETEST-10.34.78.md and
	 * MIGRATION-TEST-2026-11-21.md. griffinstore (about 350k Mobo postmeta rows
	 * moved) stamped after 31 min, i.e. about 190 rows/s; casemobilee (larger
	 * catalog) stamped after 72 min, about 150 rows/s. Both ran back-to-back kicks
	 * on a 30 s / 256 MB host. 100 rows/s rounds that down to leave headroom for a
	 * slower database. A once-a-minute cron can be several times slower again.
	 */
	const MIGRATION_ROWS_PER_SECOND = 100;

	const MAX_TEXT = 200;

	/** @var array<string,bool>|null */
	private static $ini_disabled = null;

	/**
	 * Stable check ids, in report order (contract section 2).
	 *
	 * @return string[]
	 */
	public static function check_ids() {
		return array(
			'php_64bit',
			'php_version',
			'wp_version',
			'wc_version',
			'fs_direct',
			'fs_owner_match',
			'fs_plugin_dir_writable',
			'fs_rename_probe',
			'disk_free',
			'db_privileges',
			'db_utf8mb4',
			'db_lock',
			'memory_limit',
			'time_limit',
			'disabled_functions',
			'cron_progress',
			'plugin_integrity',
			'mobo_data_size',
		);
	}

	/**
	 * Capability flags advertised to the Backend.
	 *
	 * @return array
	 */
	public static function capabilities() {
		return array(
			'upgradePreflightV1' => true,
			'safeSwapInstallV1'  => true,
		);
	}

	/* ---------------------------------------------------------------------
	 * Cache / health
	 * ------------------------------------------------------------------- */

	/**
	 * The cached readiness object, or null when the check never ran.
	 *
	 * @return array|null
	 */
	public static function get_cached() {
		$cached = get_option( self::OPTION, null );
		if ( ! is_array( $cached )
			|| self::SCHEMA !== ( isset( $cached['schema'] ) ? (int) $cached['schema'] : 0 )
			|| empty( $cached['checkedAt'] )
			|| ! isset( $cached['checks'] ) || ! is_array( $cached['checks'] )
			|| ! in_array( isset( $cached['verdict'] ) ? $cached['verdict'] : '', array( 'ready', 'warning', 'blocked' ), true ) ) {
			return null;
		}
		return $cached;
	}

	/**
	 * Seconds since the cached result was produced; PHP_INT_MAX when none.
	 *
	 * @param array|null $cached Cached object.
	 * @param int|null   $now    Now.
	 * @return int
	 */
	public static function cache_age( $cached, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( ! is_array( $cached ) || empty( $cached['checkedAt'] ) ) {
			return PHP_INT_MAX;
		}
		$at = strtotime( (string) $cached['checkedAt'] );
		if ( false === $at || $at <= 0 ) {
			return PHP_INT_MAX;
		}
		return $now - $at;
	}

	/**
	 * Fields /health adds at top level (and inside data). Read-only apart from
	 * requesting a background run when the cache is missing or older than 26 h.
	 *
	 * @return array
	 */
	public static function health_fields() {
		$cached = self::get_cached();
		try {
			self::maybe_request_from_health( $cached );
		} catch ( Throwable $e ) {
			unset( $e ); // Scheduling is best effort; /health must always answer.
		}
		return array(
			'phpIntSize'       => PHP_INT_SIZE,
			'capabilities'     => self::capabilities(),
			'upgradeReadiness' => $cached,
		);
	}

	/**
	 * /health: request a run when there is no result or it is older than 26 h.
	 *
	 * @param array|null $cached Cached object.
	 * @return bool True when a run was requested by this call.
	 */
	public static function maybe_request_from_health( $cached ) {
		if ( null !== $cached && self::cache_age( $cached ) <= self::HEALTH_STALE_SECONDS ) {
			return false;
		}
		return self::request_run();
	}

	/**
	 * Mark a run as due now (unless one is already pending) and make sure the
	 * single WP-Cron event exists. The Mobo real-cron runner also picks it up.
	 *
	 * @return bool True when the due marker was written.
	 */
	public static function request_run() {
		$now     = time();
		$due     = absint( get_option( self::DUE_OPTION, 0 ) );
		$written = false;
		if ( $due <= 0 || $due > $now + self::AFTER_UPGRADE_DELAY ) {
			update_option( self::DUE_OPTION, $now, false );
			$written = true;
		}
		self::ensure_cron_event( $now );
		return $written;
	}

	/**
	 * Schedule the one run about 2 minutes after activation or upgrade. Once per
	 * plugin version unless forced (activation).
	 *
	 * @param bool $force Ignore the per-version marker.
	 * @return bool True when scheduled.
	 */
	public static function schedule_after_upgrade( $force = false ) {
		$version = defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '';
		if ( ! $force && $version === (string) get_option( self::SCHEDULED_FOR_OPTION, '' ) ) {
			return false;
		}
		$at = time() + self::AFTER_UPGRADE_DELAY;
		update_option( self::SCHEDULED_FOR_OPTION, $version, false );
		update_option( self::DUE_OPTION, $at, false );
		self::ensure_cron_event( $at );
		return true;
	}

	/**
	 * @param int $at Timestamp.
	 * @return void
	 */
	private static function ensure_cron_event( $at ) {
		if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( max( time(), (int) $at ), self::CRON_HOOK );
		}
	}

	/**
	 * Whether a scheduled run is due.
	 *
	 * @param int|null $now Now.
	 * @return bool
	 */
	public static function is_due( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( self::backoff_remaining( $now ) > 0 ) {
			return false;
		}
		$due = absint( get_option( self::DUE_OPTION, 0 ) );
		if ( $due > 0 ) {
			return $now >= $due;
		}
		$cached = self::get_cached();
		if ( null === $cached ) {
			return true;
		}
		return self::cache_age( $cached, $now ) >= self::DAILY_SECONDS;
	}

	/**
	 * Single WP-Cron event callback (wp-cron.php may run over HTTP or CLI).
	 *
	 * @return void
	 */
	public static function handle_cron_event() {
		try {
			self::run_due( 'wp-cron', 0.0 );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * PHP_SAPI, overridable only by the test harness.
	 *
	 * @return string
	 */
	public static function sapi() {
		if ( defined( 'MOBO_CORE_TEST_FAULTS' ) && MOBO_CORE_TEST_FAULTS && isset( $GLOBALS['mobo_core_test_sapi'] ) ) {
			return (string) $GLOBALS['mobo_core_test_sapi'];
		}
		return PHP_SAPI;
	}

	/**
	 * Whether this request runs in the web PHP that also serves /upgrade/apply.
	 * CLI crons (php mobo-cron.php, wp-cron.php from CLI, WP-CLI) use another
	 * php.ini and often another OS user, so they must never produce a result.
	 *
	 * @param string|null $sapi SAPI name (null = current).
	 * @return bool
	 */
	public static function is_web_sapi( $sapi = null ) {
		$sapi = strtolower( null === $sapi ? self::sapi() : (string) $sapi );
		return '' !== $sapi && ! in_array( $sapi, array( 'cli', 'phpdbg', 'embed' ), true ) && 0 !== strpos( $sapi, 'cli' );
	}

	/**
	 * Seconds left of the 30-minute back-off after a run that started (lock held,
	 * attempt recorded) but never stored a result: killed, timed out or stopped
	 * by the upgrade barrier. 0 when no back-off applies.
	 *
	 * @param int|null $now Now.
	 * @return int
	 */
	public static function backoff_remaining( $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$attempt = absint( get_option( self::ATTEMPT_OPTION, 0 ) );
		if ( $attempt <= 0 ) {
			return 0;
		}
		$finished = absint( get_option( self::FINISH_OPTION, 0 ) );
		if ( $finished > 0 && $finished >= $attempt ) {
			return 0; // The last attempt finished and stored its result.
		}
		$elapsed = $now - $attempt;
		if ( $elapsed < -60 || $elapsed >= self::BACKOFF_SECONDS ) {
			return 0;
		}
		return max( 1, self::BACKOFF_SECONDS - $elapsed );
	}

	/**
	 * Run when due. Called from the Mobo real-cron runner with its deadline and
	 * from the single WP-Cron event. In a web SAPI it runs here (runContext
	 * cron-web); from CLI it only asks the web PHP to run it through a
	 * non-blocking loopback and keeps the due marker for the next web chance.
	 *
	 * @param string $source   Source label.
	 * @param float  $deadline Absolute microtime deadline, 0 for none.
	 * @return array
	 */
	public static function run_due( $source = 'real-cron', $deadline = 0.0 ) {
		if ( ! self::is_due() ) {
			return array( 'status' => 'not-due' );
		}
		if ( ! self::is_web_sapi() ) {
			return self::request_loopback();
		}
		$deadline = (float) $deadline;
		if ( $deadline > 0 && microtime( true ) + self::RUNNER_MIN_BUDGET >= $deadline ) {
			return array( 'status' => 'deferred-budget' );
		}
		$result = self::run( 'cron-web' );
		if ( false === $result ) {
			return array( 'status' => 'busy' );
		}
		return array(
			'status'     => 'ran',
			'verdict'    => $result['verdict'],
			'durationMs' => $result['durationMs'],
		);
	}

	/**
	 * From a non-web context: fire a non-blocking POST to this site's own
	 * /upgrade/preflight with the stored X-SEC code (the same check_security
	 * expects), at most once per 10 minutes. The secret is never logged or
	 * returned. The due marker stays until a web-context run stores a result.
	 *
	 * @return array
	 */
	public static function request_loopback() {
		$now  = time();
		$last = absint( get_option( self::LOOPBACK_OPTION, 0 ) );
		if ( $last > 0 && ( $now - $last ) >= -60 && ( $now - $last ) < self::THROTTLE_SECONDS ) {
			return array( 'status' => 'loopback-throttled' );
		}
		$cached = self::get_cached();
		if ( null !== $cached && self::cache_age( $cached, $now ) >= -60 && self::cache_age( $cached, $now ) < self::THROTTLE_SECONDS ) {
			return array( 'status' => 'loopback-throttled' );
		}
		if ( ! function_exists( 'wp_remote_post' ) || ! function_exists( 'rest_url' ) ) {
			return array( 'status' => 'loopback-unavailable' );
		}
		$security = class_exists( 'Mobo_Core_Settings' )
			? Mobo_Core_Settings::normalize_security_code( get_option( 'mobo_core_security_code', '' ) )
			: trim( (string) get_option( 'mobo_core_security_code', '' ) );
		if ( '' === $security || ( class_exists( 'Mobo_Core_Settings' ) && method_exists( 'Mobo_Core_Settings', 'is_valid_security_code' ) && ! Mobo_Core_Settings::is_valid_security_code( $security ) ) ) {
			return array( 'status' => 'loopback-no-credential' );
		}
		update_option( self::LOOPBACK_OPTION, $now, false );
		$response = wp_remote_post(
			rest_url( 'mobo-core/v1/upgrade/preflight' ),
			array(
				'timeout'     => 1,
				'redirection' => 0,
				'blocking'    => false,
				'sslverify'   => (bool) apply_filters( 'mobo_core_http_sslverify', true, 'upgrade_preflight' ),
				'headers'     => array(
					'Accept'                    => 'application/json',
					'X-SEC'                     => $security,
					'X-Mobo-Preflight-Loopback' => '1',
				),
			)
		);
		unset( $security );
		return array( 'status' => is_wp_error( $response ) ? 'loopback-failed' : 'loopback-requested' );
	}

	/**
	 * POST /upgrade/preflight. At most one run per 10 minutes; inside the window
	 * (or during the back-off after an unfinished run) the cached object comes
	 * back with throttled: true.
	 *
	 * @param string $context rest (Backend) or loopback (own non-blocking kick).
	 * @return array|WP_Error
	 */
	public static function run_on_demand( $context = 'rest' ) {
		$context = 'loopback' === $context ? 'loopback' : 'rest';
		$cached  = self::get_cached();
		if ( null !== $cached ) {
			$age = self::cache_age( $cached );
			if ( $age >= -60 && $age < self::THROTTLE_SECONDS ) {
				$cached['throttled'] = true;
				return $cached;
			}
		}

		$backoff = self::backoff_remaining();
		$result  = $backoff > 0 ? false : self::run( $context );
		if ( false === $result ) {
			if ( null !== $cached ) {
				$cached['throttled'] = true;
				return $cached;
			}
			return new WP_Error(
				'mobo_core_upgrade_preflight_busy',
				$backoff > 0 ? 'The previous readiness check did not finish; retry later.' : 'Another readiness check or a plugin upgrade is running; retry later.',
				array( 'status' => 423, 'retryAfter' => $backoff > 0 ? $backoff : 60 )
			);
		}
		$result['throttled'] = false;
		return $result;
	}

	/**
	 * One full run under the preflight lock. Returns false when not in a web
	 * SAPI, when another run or an upgrade barrier is active, or when the run
	 * stopped early (barrier became active, lease lost); nothing is stored then.
	 *
	 * @param string $context rest|cron-web|loopback.
	 * @return array|false
	 */
	public static function run( $context = 'rest' ) {
		if ( ! self::is_web_sapi() ) {
			return false;
		}
		if ( self::barrier_active() || ! class_exists( 'Mobo_Core_Lock' ) ) {
			return false;
		}
		$lock = Mobo_Core_Lock::acquire( self::LOCK_NAME, self::LOCK_TTL );
		if ( false === $lock ) {
			return false;
		}

		update_option( self::ATTEMPT_OPTION, time(), false );
		delete_option( self::FINISH_OPTION );
		try {
			$result = self::run_checks( $context, $lock );
			if ( false === $result ) {
				return false;
			}
			update_option( self::OPTION, $result, false );
			update_option( self::FINISH_OPTION, time(), false );
			delete_option( self::DUE_OPTION );
			return $result;
		} finally {
			Mobo_Core_Lock::release( self::LOCK_NAME, $lock );
		}
	}

	/** @return bool */
	private static function barrier_active() {
		return class_exists( 'Mobo_Core_Upgrade_Coordinator' ) && Mobo_Core_Upgrade_Coordinator::is_active();
	}

	/**
	 * Execute every check, each isolated. With a lock token, the lease is renewed
	 * and the upgrade barrier re-checked before every check; the run stops
	 * (returns false) at the first check boundary after the barrier activates.
	 * Every write probe cleans up inside its own check, so stopping leaves nothing.
	 *
	 * @param string      $context rest|cron-web|loopback.
	 * @param string|null $lock    Lock token or null (no lease handling).
	 * @return array|false Readiness object (contract section 1), false when stopped.
	 */
	public static function run_checks( $context = 'rest', $lock = null ) {
		$started = microtime( true );
		$checks  = array();
		foreach ( self::check_ids() as $id ) {
			self::fault( 'check.before.' . $id );
			if ( null !== $lock ) {
				if ( self::barrier_active() || ! Mobo_Core_Lock::renew( self::LOCK_NAME, $lock, self::LOCK_TTL ) ) {
					return false;
				}
			}
			$method = 'check_' . $id;
			try {
				$check = self::$method();
			} catch ( Throwable $e ) {
				$check = self::check( $id, 'unknown', '', '', 'Check could not run: ' . $e->getMessage() );
			}
			if ( ! is_array( $check ) ) {
				$check = self::check( $id, 'unknown', '', '', 'Check returned no result.' );
			}
			$check['id'] = $id;
			$checks[]    = self::normalize_check( $check );
		}

		return array(
			'schema'        => self::SCHEMA,
			'pluginVersion' => defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '',
			'targetSeries'  => self::TARGET_SERIES,
			'checkedAt'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'durationMs'    => max( 0, (int) round( ( microtime( true ) - $started ) * 1000 ) ),
			'sapi'          => self::short( self::sapi() ),
			'runContext'    => in_array( $context, array( 'rest', 'cron-web', 'loopback' ), true ) ? $context : 'rest',
			'verdict'       => self::compute_verdict( $checks ),
			'checks'        => $checks,
		);
	}

	/**
	 * blocked if any fail; warning if any warn/unknown; otherwise ready.
	 *
	 * @param array $checks Checks.
	 * @return string
	 */
	public static function compute_verdict( $checks ) {
		$warning = false;
		foreach ( is_array( $checks ) ? $checks : array() as $check ) {
			$status = is_array( $check ) && isset( $check['status'] ) ? (string) $check['status'] : 'unknown';
			if ( 'fail' === $status ) {
				return 'blocked';
			}
			if ( 'pass' !== $status ) {
				$warning = true;
			}
		}
		return $warning ? 'warning' : 'ready';
	}

	/* ---------------------------------------------------------------------
	 * Checks: each check_<id>() gathers inputs and calls the pure evaluate_<id>().
	 * ------------------------------------------------------------------- */

	private static function check_php_64bit() {
		return self::evaluate_php_64bit( PHP_INT_SIZE );
	}

	public static function evaluate_php_64bit( $int_size ) {
		$int_size = (int) $int_size;
		return $int_size < 8
			? self::check( 'php_64bit', 'fail', (string) $int_size, '8', 'PHP is 32-bit; 10.34 requires 64-bit PHP' )
			: self::check( 'php_64bit', 'pass', (string) $int_size, '8', 'PHP is 64-bit' );
	}

	private static function check_php_version() {
		return self::evaluate_php_version( PHP_VERSION );
	}

	public static function evaluate_php_version( $version ) {
		$version = (string) $version;
		return version_compare( $version, '7.4', '<' )
			? self::check( 'php_version', 'fail', $version, '7.4', 'PHP is older than 7.4' )
			: self::check( 'php_version', 'pass', $version, '7.4', 'PHP version is supported' );
	}

	private static function check_wp_version() {
		$version = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '';
		if ( '' === $version && isset( $GLOBALS['wp_version'] ) ) {
			$version = (string) $GLOBALS['wp_version'];
		}
		return self::evaluate_wp_version( $version );
	}

	public static function evaluate_wp_version( $version ) {
		$version = trim( (string) $version );
		if ( '' === $version ) {
			return self::check( 'wp_version', 'unknown', '', '5.8', 'WordPress version could not be read' );
		}
		return version_compare( $version, '5.8', '<' )
			? self::check( 'wp_version', 'fail', $version, '5.8', 'WordPress is older than 5.8' )
			: self::check( 'wp_version', 'pass', $version, '5.8', 'WordPress version is supported' );
	}

	private static function check_wc_version() {
		$version = defined( 'WC_VERSION' ) ? (string) WC_VERSION : '';
		if ( '' === $version && function_exists( 'WC' ) ) {
			$wc = WC();
			if ( is_object( $wc ) && isset( $wc->version ) ) {
				$version = (string) $wc->version;
			}
		}
		return self::evaluate_wc_version( $version );
	}

	public static function evaluate_wc_version( $version ) {
		$version = trim( (string) $version );
		if ( '' === $version ) {
			return self::check( 'wc_version', 'fail', 'missing', '8.2', 'WooCommerce is not active' );
		}
		return version_compare( $version, '8.2', '<' )
			? self::check( 'wc_version', 'fail', $version, '8.2', 'WooCommerce is older than 8.2' )
			: self::check( 'wc_version', 'pass', $version, '8.2', 'WooCommerce version is supported' );
	}

	private static function check_fs_direct() {
		$method = '';
		if ( ! function_exists( 'get_filesystem_method' ) && is_readable( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			return self::check( 'fs_direct', 'unknown', '', 'direct', 'get_filesystem_method() is unavailable' );
		}
		$method = (string) get_filesystem_method( array(), WP_PLUGIN_DIR, true );
		return self::evaluate_fs_direct( $method );
	}

	public static function evaluate_fs_direct( $method ) {
		$method = sanitize_key( (string) $method );
		return 'direct' === $method
			? self::check( 'fs_direct', 'pass', $method, 'direct', 'WordPress can write plugin files directly' )
			: self::check( 'fs_direct', 'fail', '' === $method ? 'none' : $method, 'direct', 'WordPress filesystem method is not direct' );
	}

	private static function check_fs_owner_match() {
		$in = array(
			'fileowner' => self::can( 'fileowner' ),
			'posix'     => self::can( 'posix_geteuid' ),
			'owner'     => null,
			'uid'       => null,
		);
		if ( $in['fileowner'] && defined( 'MOBO_CORE_PLUGIN_FILE' ) ) {
			$owner       = @fileowner( MOBO_CORE_PLUGIN_FILE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$in['owner'] = false === $owner ? null : (int) $owner;
		}
		if ( $in['posix'] ) {
			$in['uid'] = (int) posix_geteuid();
		}
		return self::evaluate_fs_owner_match( $in );
	}

	/**
	 * @param array $in fileowner(bool), posix(bool), owner(int|null), uid(int|null).
	 * @return array
	 */
	public static function evaluate_fs_owner_match( $in ) {
		if ( empty( $in['posix'] ) ) {
			return self::check( 'fs_owner_match', 'unknown', 'posix unavailable', 'owner = php uid', 'posix is unavailable; file owner cannot be compared' );
		}
		if ( empty( $in['fileowner'] ) || null === $in['owner'] || null === $in['uid'] ) {
			return self::check( 'fs_owner_match', 'unknown', 'owner unreadable', 'owner = php uid', 'Owner of the plugin main file could not be read' );
		}
		$value = 'owner ' . (int) $in['owner'] . ', php ' . (int) $in['uid'];
		return (int) $in['owner'] === (int) $in['uid']
			? self::check( 'fs_owner_match', 'pass', $value, 'owner = php uid', 'Plugin files are owned by the PHP user' )
			: self::check( 'fs_owner_match', 'fail', $value, 'owner = php uid', 'Plugin files are owned by another user than PHP' );
	}

	private static function check_fs_plugin_dir_writable() {
		$plugin_dir = defined( 'MOBO_CORE_PLUGIN_DIR' ) ? untrailingslashit( MOBO_CORE_PLUGIN_DIR ) : '';
		return self::evaluate_fs_plugin_dir_writable(
			'' !== $plugin_dir && is_dir( $plugin_dir ) && self::is_writable_path( $plugin_dir ),
			defined( 'WP_PLUGIN_DIR' ) && is_dir( WP_PLUGIN_DIR ) && self::is_writable_path( WP_PLUGIN_DIR )
		);
	}

	public static function evaluate_fs_plugin_dir_writable( $plugin_dir_writable, $plugins_root_writable ) {
		$value = 'plugin ' . ( $plugin_dir_writable ? 'yes' : 'no' ) . ', plugins ' . ( $plugins_root_writable ? 'yes' : 'no' );
		return $plugin_dir_writable && $plugins_root_writable
			? self::check( 'fs_plugin_dir_writable', 'pass', $value, 'writable', 'Plugin directories are writable' )
			: self::check( 'fs_plugin_dir_writable', 'fail', $value, 'writable', 'The plugin directory or WP_PLUGIN_DIR is not writable by PHP' );
	}

	private static function check_fs_rename_probe() {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			return self::check( 'fs_rename_probe', 'unknown', '', 'ok', 'WP_PLUGIN_DIR is not defined' );
		}
		self::cleanup_stale_probe_dirs( WP_PLUGIN_DIR );
		if ( class_exists( 'Mobo_Core_Remote_Updater' ) && method_exists( 'Mobo_Core_Remote_Updater', 'cleanup_stale_siblings' ) ) {
			try {
				Mobo_Core_Remote_Updater::cleanup_stale_siblings( false );
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
		$probe = self::probe_rename( WP_PLUGIN_DIR );
		return self::evaluate_fs_rename_probe( $probe );
	}

	/**
	 * @param array $probe probe_rename() result.
	 * @return array
	 */
	public static function evaluate_fs_rename_probe( $probe ) {
		$probe = is_array( $probe ) ? $probe : array();
		if ( ! empty( $probe['ok'] ) ) {
			return self::check( 'fs_rename_probe', 'pass', 'ok', 'ok', 'PHP can create, write, rename and delete a directory in wp-content/plugins' );
		}
		$step = isset( $probe['step'] ) ? sanitize_key( (string) $probe['step'] ) : 'unknown';
		$message = 'Scratch directory probe failed at step ' . $step;
		if ( ! empty( $probe['error'] ) ) {
			$message .= ': ' . (string) $probe['error'];
		}
		if ( ! empty( $probe['leftover'] ) ) {
			$message .= ' (scratch directory could not be removed)';
		}
		return self::check( 'fs_rename_probe', 'fail', $step, 'ok', $message );
	}

	/**
	 * Create WP_PLUGIN_DIR/.mobo-core-probe-<YmdHis>-<8 hex>, write a file, rename
	 * the dir to a second probe name, delete it. Always cleans up both names,
	 * even when a step throws.
	 *
	 * @param string $plugins_dir Plugins root.
	 * @return array ok(bool), step(string), error(string), leftover(bool)
	 */
	public static function probe_rename( $plugins_dir ) {
		$root    = rtrim( (string) $plugins_dir, '/\\' ) . '/';
		$base    = $root . self::probe_dir_name();
		$renamed = $root . self::probe_dir_name();
		while ( $renamed === $base ) {
			$renamed = $root . self::probe_dir_name();
		}
		$name    = 'probe.txt';
		$result  = array( 'ok' => false, 'step' => 'mkdir', 'error' => '', 'leftover' => false );

		try {
			do {
				self::fault( 'rename_probe.mkdir' );
				if ( ! @mkdir( $base, 0755 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
					break;
				}
				$result['step'] = 'write';
				self::fault( 'rename_probe.write' );
				if ( false === @file_put_contents( $base . '/' . $name, 'mobo-preflight' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					break;
				}
				$result['step'] = 'rename';
				self::fault( 'rename_probe.rename' );
				if ( ! self::can( 'rename' ) || ! @rename( $base, $renamed ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
					break;
				}
				$result['step'] = 'delete';
				self::fault( 'rename_probe.delete' );
				if ( ! @unlink( $renamed . '/' . $name ) || ! @rmdir( $renamed ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
					break;
				}
				$result['ok']   = true;
				$result['step'] = '';
			} while ( false );
		} catch ( Throwable $e ) {
			$result['ok']    = false;
			$result['error'] = $e->getMessage();
		} finally {
			foreach ( array( $base, $renamed ) as $dir ) {
				if ( is_file( $dir . '/' . $name ) ) {
					@unlink( $dir . '/' . $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
				if ( is_dir( $dir ) ) {
					@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				}
			}
		}
		clearstatcache();
		$result['leftover'] = is_dir( $base ) || is_dir( $renamed );
		return $result;
	}

	/**
	 * Remove probe directories a killed earlier run left behind (older than one
	 * hour, holding nothing but the probe file).
	 *
	 * @param string $plugins_dir Plugins root.
	 * @return void
	 */
	private static function cleanup_stale_probe_dirs( $plugins_dir ) {
		if ( ! function_exists( 'glob' ) ) {
			return;
		}
		$found = glob( rtrim( (string) $plugins_dir, '/\\' ) . '/' . self::PROBE_DIR_PREFIX . '*', GLOB_ONLYDIR );
		foreach ( is_array( $found ) ? $found : array() as $dir ) {
			if ( ! self::is_probe_dir_name( basename( $dir ) ) ) {
				continue;
			}
			$mtime = @filemtime( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $mtime || ( time() - (int) $mtime ) < HOUR_IN_SECONDS ) {
				continue;
			}
			if ( is_file( $dir . '/probe.txt' ) ) {
				@unlink( $dir . '/probe.txt' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	private static function check_disk_free() {
		$uploads = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : array();
		$paths   = array(
			'plugins' => defined( 'WP_PLUGIN_DIR' ) ? (string) WP_PLUGIN_DIR : '',
			'uploads' => is_array( $uploads ) && ! empty( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '',
			'temp'    => function_exists( 'get_temp_dir' ) ? (string) get_temp_dir() : '',
		);
		$free = array();
		foreach ( $paths as $label => $path ) {
			$free[ $label ] = ( '' !== $path && self::can( 'disk_free_space' ) ) ? @disk_free_space( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$tree = defined( 'MOBO_CORE_PLUGIN_DIR' ) ? self::directory_bytes( MOBO_CORE_PLUGIN_DIR ) : 0;
		return self::evaluate_disk_free( $free, $tree );
	}

	/**
	 * @param array $free       label => bytes|false.
	 * @param int   $tree_bytes Size of the plugin tree.
	 * @return array
	 */
	public static function evaluate_disk_free( $free, $tree_bytes ) {
		$mb       = 1048576;
		$required = max( 4 * max( 0, (int) $tree_bytes ), 50 * $mb );
		$warn_at  = 500 * $mb;
		$parts    = array();
		$failing  = array();
		$warning  = array();
		$unknown  = array();
		foreach ( is_array( $free ) ? $free : array() as $label => $bytes ) {
			$label = sanitize_key( (string) $label );
			if ( false === $bytes || null === $bytes || ! is_numeric( $bytes ) ) {
				$unknown[] = $label;
				$parts[]   = $label . ' ?';
				continue;
			}
			$bytes   = (float) $bytes;
			$parts[] = $label . ' ' . (int) floor( $bytes / $mb ) . ' MB';
			if ( $bytes < $required ) {
				$failing[] = $label;
			} elseif ( $bytes < $warn_at ) {
				$warning[] = $label;
			}
		}
		$value       = implode( ', ', $parts );
		$required_mb = 'min ' . (int) ceil( $required / $mb ) . ' MB (warn below 500 MB)';
		if ( ! empty( $failing ) ) {
			return self::check( 'disk_free', 'fail', $value, $required_mb, 'Not enough free disk space in: ' . implode( ', ', $failing ) );
		}
		if ( ! empty( $warning ) ) {
			return self::check( 'disk_free', 'warn', $value, $required_mb, 'Less than 500 MB free in: ' . implode( ', ', $warning ) );
		}
		if ( ! empty( $unknown ) || empty( $parts ) ) {
			return self::check( 'disk_free', 'unknown', $value, $required_mb, 'Free disk space could not be read for: ' . ( empty( $unknown ) ? 'all paths' : implode( ', ', $unknown ) ) );
		}
		return self::check( 'disk_free', 'pass', $value, $required_mb, 'Enough free disk space' );
	}

	private static function check_db_privileges() {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return self::check( 'db_privileges', 'unknown', '', 'create/alter/drop', 'Database connection is unavailable' );
		}
		return self::evaluate_db_privileges( self::probe_db_privileges( $wpdb ) );
	}

	/**
	 * @param array $probe probe_db_privileges() result.
	 * @return array
	 */
	public static function evaluate_db_privileges( $probe ) {
		$probe = is_array( $probe ) ? $probe : array();
		if ( ! empty( $probe['ok'] ) ) {
			return self::check( 'db_privileges', 'pass', 'ok', 'create/alter/drop', 'Database user can create, alter and drop tables' );
		}
		$step    = isset( $probe['step'] ) ? sanitize_key( (string) $probe['step'] ) : 'unknown';
		$message = 'Scratch table probe failed at step ' . $step;
		if ( ! empty( $probe['error'] ) ) {
			$message .= ': ' . (string) $probe['error'];
		}
		if ( ! empty( $probe['leftover'] ) ) {
			$message .= ' (scratch table could not be dropped)';
		}
		return self::check( 'db_privileges', 'fail', $step, 'create/alter/drop', $message );
	}

	/**
	 * CREATE (utf8mb4, InnoDB, VARCHAR(191) + composite keys shaped like the
	 * 10.34.78 storage tables), ALTER ADD INDEX, ALTER DROP INDEX, DROP on the
	 * scratch table {prefix}mobo_preflight_probe. The table is always dropped.
	 *
	 * @param object $db wpdb.
	 * @return array ok(bool), step(string), error(string), leftover(bool)
	 */
	public static function probe_db_privileges( $db ) {
		$table   = (string) $db->prefix . self::PROBE_TABLE;
		$result  = array( 'ok' => false, 'step' => 'create', 'error' => '', 'leftover' => false );
		$suppress = method_exists( $db, 'suppress_errors' ) ? $db->suppress_errors( true ) : null;

		try {
			/* Our own scratch table left by an interrupted earlier run. */
			$db->query( "DROP TABLE IF EXISTS `{$table}`" );
			$collate = self::probe_charset_collate( $db );
			$steps   = array(
				'create'     => "CREATE TABLE `{$table}` (
					id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					connection_id bigint(20) unsigned NOT NULL DEFAULT 0,
					probe_guid varchar(191) NOT NULL,
					probe_status varchar(32) NOT NULL DEFAULT '',
					next_attempt_at datetime NULL DEFAULT NULL,
					PRIMARY KEY  (id),
					UNIQUE KEY probe_guid (connection_id,probe_guid(180)),
					KEY probe_due (connection_id,probe_status,next_attempt_at,id)
				) ENGINE=InnoDB {$collate}",
				'add_index'  => "ALTER TABLE `{$table}` ADD INDEX probe_extra (connection_id,probe_status,id)",
				'drop_index' => "ALTER TABLE `{$table}` DROP INDEX probe_extra",
				'drop_table' => "DROP TABLE `{$table}`",
			);
			foreach ( $steps as $step => $sql ) {
				$result['step'] = $step;
				self::fault( 'db_probe.' . $step );
				$db->last_error = '';
				$ok = $db->query( $sql );
				if ( false === $ok || '' !== (string) $db->last_error ) {
					$result['error'] = (string) $db->last_error;
					break;
				}
				if ( 'drop_table' === $step ) {
					$result['ok']   = true;
					$result['step'] = '';
				}
			}
		} catch ( Throwable $e ) {
			$result['ok']    = false;
			$result['error'] = $e->getMessage();
		} finally {
			try {
				$db->query( "DROP TABLE IF EXISTS `{$table}`" );
				$exists = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) );
				$result['leftover'] = is_string( $exists ) && '' !== $exists;
			} catch ( Throwable $cleanup_error ) {
				$result['leftover'] = true;
			}
			if ( null !== $suppress && method_exists( $db, 'suppress_errors' ) ) {
				$db->suppress_errors( $suppress );
			}
		}
		return $result;
	}

	/**
	 * utf8mb4 charset/collation clause (ported from 10.34.78
	 * Mobo_Core_Database_Charset::schema_charset_collate()).
	 *
	 * @param object $db wpdb.
	 * @return string
	 */
	public static function probe_charset_collate( $db ) {
		$collations = array();
		$rows = $db->get_col( "SHOW COLLATION WHERE Charset = 'utf8mb4'", 0 );
		foreach ( is_array( $rows ) ? $rows : array() as $collation ) {
			$collation = strtolower( trim( (string) $collation ) );
			if ( '' !== $collation ) {
				$collations[ $collation ] = true;
			}
		}
		$candidates = array();
		if ( defined( 'DB_COLLATE' ) && 0 === strpos( strtolower( trim( (string) DB_COLLATE ) ), 'utf8mb4_' ) ) {
			$candidates[] = strtolower( trim( (string) DB_COLLATE ) );
		}
		if ( isset( $db->collate ) && 0 === strpos( strtolower( trim( (string) $db->collate ) ), 'utf8mb4_' ) ) {
			$candidates[] = strtolower( trim( (string) $db->collate ) );
		}
		$candidates[] = 'utf8mb4_unicode_ci';
		$candidates[] = 'utf8mb4_general_ci';
		foreach ( $candidates as $candidate ) {
			if ( preg_match( '/^[a-z0-9_]+$/', $candidate ) && ( empty( $collations ) || isset( $collations[ $candidate ] ) ) ) {
				return 'DEFAULT CHARACTER SET utf8mb4 COLLATE ' . $candidate;
			}
		}
		return 'DEFAULT CHARACTER SET utf8mb4';
	}

	private static function check_db_utf8mb4() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'has_cap' ) ) {
			return self::check( 'db_utf8mb4', 'unknown', '', 'yes', 'Database capability could not be read' );
		}
		return self::evaluate_db_utf8mb4( (bool) $wpdb->has_cap( 'utf8mb4' ) );
	}

	public static function evaluate_db_utf8mb4( $supported ) {
		return $supported
			? self::check( 'db_utf8mb4', 'pass', 'yes', 'yes', 'Database supports utf8mb4' )
			: self::check( 'db_utf8mb4', 'fail', 'no', 'yes', 'Database does not support utf8mb4' );
	}

	private static function check_db_lock() {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return self::check( 'db_lock', 'unknown', '', 'GET_LOCK', 'Database connection is unavailable' );
		}
		return self::evaluate_db_lock( self::probe_db_lock( $wpdb ) );
	}

	/**
	 * @param object $db wpdb.
	 * @return bool
	 */
	public static function probe_db_lock( $db ) {
		$name     = 'mobo_preflight_' . self::random_suffix();
		$acquired = false;
		$suppress = method_exists( $db, 'suppress_errors' ) ? $db->suppress_errors( true ) : null;
		try {
			$acquired = '1' === (string) $db->get_var( $db->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
		} finally {
			if ( $acquired ) {
				$db->get_var( $db->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
			if ( null !== $suppress && method_exists( $db, 'suppress_errors' ) ) {
				$db->suppress_errors( $suppress );
			}
		}
		return $acquired;
	}

	public static function evaluate_db_lock( $works ) {
		return $works
			? self::check( 'db_lock', 'pass', 'yes', 'GET_LOCK', 'MySQL GET_LOCK works' )
			: self::check( 'db_lock', 'warn', 'no', 'GET_LOCK', 'MySQL GET_LOCK does not work; the option-based fallback lock will be used' );
	}

	private static function check_memory_limit() {
		if ( ! self::can( 'ini_get' ) ) {
			return self::check( 'memory_limit', 'unknown', '', '256M', 'ini_get() is disabled' );
		}
		return self::evaluate_memory_limit( (string) ini_get( 'memory_limit' ) );
	}

	public static function evaluate_memory_limit( $raw ) {
		$raw   = trim( (string) $raw );
		$bytes = self::parse_bytes( $raw );
		if ( -1 === $bytes ) {
			return self::check( 'memory_limit', 'pass', '-1', '256M', 'PHP memory is unlimited' );
		}
		if ( 0 === $bytes ) {
			return self::check( 'memory_limit', 'unknown', $raw, '256M', 'PHP memory limit could not be read' );
		}
		return $bytes < 256 * 1048576
			? self::check( 'memory_limit', 'fail', $raw, '256M', 'PHP memory limit is below 256M' )
			: self::check( 'memory_limit', 'pass', $raw, '256M', 'PHP memory limit is enough' );
	}

	private static function check_time_limit() {
		$in = array(
			'setTimeLimit' => self::can( 'set_time_limit' ),
			'iniGet'       => self::can( 'ini_get' ),
			'max'          => null,
			'raisable'     => null,
		);
		if ( $in['iniGet'] ) {
			$raw       = ini_get( 'max_execution_time' );
			$in['max'] = is_numeric( $raw ) ? (int) $raw : null;
		}
		if ( $in['setTimeLimit'] && null !== $in['max'] && $in['max'] > 0 && $in['max'] < 60 ) {
			/* Raising resets the timer only upward; restore the host value afterwards. */
			$original = $in['max'];
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
			$raised = (bool) @set_time_limit( 60 );
			$now    = $in['iniGet'] ? ini_get( 'max_execution_time' ) : '';
			$in['raisable'] = $raised && is_numeric( $now ) && ( 0 === (int) $now || (int) $now >= 60 );
			if ( $raised ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
				@set_time_limit( $original );
			}
		}
		return self::evaluate_time_limit( $in );
	}

	/**
	 * @param array $in setTimeLimit(bool), iniGet(bool), max(int|null), raisable(bool|null).
	 * @return array
	 */
	public static function evaluate_time_limit( $in ) {
		$max   = isset( $in['max'] ) && null !== $in['max'] ? (int) $in['max'] : null;
		$value = null === $max ? 'unknown' : ( 0 === $max ? 'unlimited' : $max . 's' );
		if ( empty( $in['setTimeLimit'] ) ) {
			return self::check( 'time_limit', 'warn', $value, '60s or raisable', 'set_time_limit() is disabled' );
		}
		if ( null === $max ) {
			return self::check( 'time_limit', 'unknown', $value, '60s or raisable', 'max_execution_time could not be read' );
		}
		if ( 0 === $max || $max >= 60 ) {
			return self::check( 'time_limit', 'pass', $value, '60s or raisable', 'PHP time limit is enough' );
		}
		if ( ! empty( $in['raisable'] ) ) {
			return self::check( 'time_limit', 'pass', $value . ' (raisable)', '60s or raisable', 'PHP time limit is below 60s but can be raised' );
		}
		return self::check( 'time_limit', 'warn', $value, '60s or raisable', 'PHP time limit is below 60s and cannot be raised' );
	}

	private static function check_disabled_functions() {
		$available = array();
		foreach ( array( 'scandir', 'rename', 'fileowner', 'set_time_limit', 'ignore_user_abort', 'posix_geteuid' ) as $name ) {
			$available[ $name ] = self::can( $name );
		}
		return self::evaluate_disabled_functions( $available );
	}

	/**
	 * @param array $available function => callable?
	 * @return array
	 */
	public static function evaluate_disabled_functions( $available ) {
		$fail = array();
		$warn = array();
		foreach ( array( 'scandir', 'rename', 'fileowner' ) as $name ) {
			if ( empty( $available[ $name ] ) ) {
				$fail[] = $name;
			}
		}
		foreach ( array( 'set_time_limit', 'ignore_user_abort', 'posix_geteuid' ) as $name ) {
			if ( empty( $available[ $name ] ) ) {
				$warn[] = $name;
			}
		}
		$value = empty( $fail ) && empty( $warn ) ? 'none' : implode( ',', array_merge( $fail, $warn ) );
		if ( ! empty( $fail ) ) {
			return self::check( 'disabled_functions', 'fail', $value, 'scandir,rename,fileowner', 'Required PHP functions are disabled: ' . implode( ', ', $fail ) );
		}
		if ( ! empty( $warn ) ) {
			return self::check( 'disabled_functions', 'warn', $value, 'scandir,rename,fileowner', 'Optional PHP functions are disabled: ' . implode( ', ', $warn ) );
		}
		return self::check( 'disabled_functions', 'pass', $value, 'scandir,rename,fileowner', 'No relevant PHP function is disabled' );
	}

	private static function check_cron_progress() {
		/* Same sources as the 10.33.67 health lastCronHitAt (self runner or real cron). */
		$last = max(
			absint( get_option( 'mobo_core_self_runner_last_run_at', 0 ) ),
			absint( get_option( 'mobo_core_real_cron_last_hit_at', 0 ) )
		);
		return self::evaluate_cron_progress( $last, time() );
	}

	public static function evaluate_cron_progress( $last_hit, $now ) {
		$last_hit = absint( $last_hit );
		$now      = (int) $now;
		if ( $last_hit <= 0 ) {
			return self::check( 'cron_progress', 'fail', 'never', 'within 60 min', 'No cron or runner hit was ever recorded' );
		}
		$age   = max( 0, $now - $last_hit );
		$value = (int) floor( $age / 60 ) . ' min ago';
		if ( $age > DAY_IN_SECONDS ) {
			return self::check( 'cron_progress', 'fail', $value, 'within 60 min', 'No cron or runner hit in the last 24 hours' );
		}
		if ( $age > HOUR_IN_SECONDS ) {
			return self::check( 'cron_progress', 'warn', $value, 'within 60 min', 'No cron or runner hit in the last 60 minutes' );
		}
		return self::check( 'cron_progress', 'pass', $value, 'within 60 min', 'Cron or runner ran recently' );
	}

	private static function check_plugin_integrity() {
		if ( ! defined( 'MOBO_CORE_PLUGIN_DIR' ) ) {
			return self::check( 'plugin_integrity', 'unknown', '', 'manifest match', 'Plugin directory is not defined' );
		}
		return self::evaluate_plugin_integrity( self::verify_manifest( MOBO_CORE_PLUGIN_DIR, defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '' ) );
	}

	/**
	 * Verify every manifest entry's SHA-256 (ported from 10.34.78
	 * Mobo_Core_Support_Access::verify_manifest(), but counting mismatches).
	 *
	 * @param string $root    Plugin root.
	 * @param string $version Expected version.
	 * @return array status(ok|mismatch|missing), mismatched(int), files(int), sample(string[])
	 */
	public static function verify_manifest( $root, $version ) {
		$root = rtrim( (string) $root, '/\\' ) . '/';
		$file = $root . 'mobo-core-manifest.json';
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return array( 'status' => 'missing', 'mismatched' => 0, 'files' => 0, 'sample' => array() );
		}
		$manifest = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $manifest ) || empty( $manifest['files'] ) || ! is_array( $manifest['files'] ) ) {
			return array( 'status' => 'mismatch', 'mismatched' => 1, 'files' => 0, 'sample' => array( 'mobo-core-manifest.json' ) );
		}
		$mismatched = 0;
		$sample     = array();
		if ( '' !== (string) $version && isset( $manifest['version'] ) && (string) $manifest['version'] !== (string) $version ) {
			$mismatched++;
			$sample[] = 'manifest version';
		}
		foreach ( $manifest['files'] as $relative => $expected ) {
			$relative = str_replace( '\\', '/', (string) $relative );
			$ok       = '' !== $relative && false === strpos( $relative, '..' ) && preg_match( '/^[a-f0-9]{64}$/i', (string) $expected );
			if ( $ok ) {
				$path   = $root . ltrim( $relative, '/' );
				$actual = is_file( $path ) ? hash_file( 'sha256', $path ) : '';
				$ok     = is_string( $actual ) && '' !== $actual && hash_equals( strtolower( (string) $expected ), strtolower( $actual ) );
			}
			if ( ! $ok ) {
				$mismatched++;
				if ( count( $sample ) < 3 ) {
					$sample[] = $relative;
				}
			}
		}
		return array(
			'status'     => 0 === $mismatched ? 'ok' : 'mismatch',
			'mismatched' => $mismatched,
			'files'      => count( $manifest['files'] ),
			'sample'     => $sample,
		);
	}

	/**
	 * @param array $verification verify_manifest() result.
	 * @return array
	 */
	public static function evaluate_plugin_integrity( $verification ) {
		$verification = is_array( $verification ) ? $verification : array();
		$status       = isset( $verification['status'] ) ? (string) $verification['status'] : '';
		if ( 'ok' === $status ) {
			return self::check( 'plugin_integrity', 'pass', absint( $verification['files'] ?? 0 ) . ' files', 'manifest match', 'Live plugin files match the shipped manifest' );
		}
		if ( 'missing' === $status ) {
			return self::check( 'plugin_integrity', 'unknown', 'no manifest', 'manifest match', 'Shipped manifest not found' );
		}
		$sample = isset( $verification['sample'] ) && is_array( $verification['sample'] ) ? $verification['sample'] : array();
		return self::check(
			'plugin_integrity',
			'warn',
			absint( $verification['mismatched'] ?? 0 ) . ' differ',
			'manifest match',
			'Live plugin files differ from the shipped manifest' . ( empty( $sample ) ? '' : ': ' . implode( ', ', $sample ) )
		);
	}

	private static function check_mobo_data_size() {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return self::check( 'mobo_data_size', 'unknown', '', '<= 2000000 rows', 'Database connection is unavailable' );
		}
		$count = self::count_mobo_postmeta_rows( $wpdb );
		if ( null === $count ) {
			return self::check(
				'mobo_data_size',
				'unknown',
				self::$count_timed_out ? 'timeout' : '',
				'<= 2000000 rows',
				self::$count_timed_out
					? 'Counting Mobo postmeta rows exceeded ' . self::COUNT_TIMEOUT_SECONDS . ' s; the data set is very large'
					: 'Mobo postmeta rows could not be counted' . ( '' !== self::$count_error ? ': ' . self::$count_error : '' )
			);
		}
		return self::evaluate_mobo_data_size( $count );
	}

	/** @var bool Whether the last count hit the statement time limit. */
	private static $count_timed_out = false;

	/** @var string Last count error (short). */
	private static $count_error = '';

	/**
	 * Whether the server is MariaDB (bounded with SET STATEMENT) or MySQL
	 * (bounded with the MAX_EXECUTION_TIME optimizer hint).
	 *
	 * @param object $db wpdb.
	 * @return bool
	 */
	public static function is_mariadb( $db ) {
		$info = '';
		if ( method_exists( $db, 'db_server_info' ) ) {
			$info = (string) $db->db_server_info();
		}
		if ( '' === $info ) {
			$info = (string) $db->get_var( 'SELECT VERSION()' );
		}
		return false !== stripos( $info, 'mariadb' );
	}

	/**
	 * Count the Product/Variation postmeta rows the 10.34.78 migration moves
	 * (steps 103394 operational, 103395 identity, 103396 entity: every _mobo_* /
	 * mobo_* key plus the unprefixed identity aliases). Attachment and order meta
	 * are excluded, like in the migration. The entity step's extra published_at
	 * key (one row per Mobo product) is not counted; it is negligible.
	 *
	 * One indexed COUNT (meta_key index ranges + posts primary key), a consistent
	 * non-locking read, bounded to 20 s: MariaDB "SET STATEMENT
	 * max_statement_time=20 FOR SELECT", MySQL "MAX_EXECUTION_TIME(20000)" hint.
	 * A timeout returns null (check unknown) with $count_timed_out set.
	 *
	 * @param object $db wpdb.
	 * @return int|null
	 */
	public static function count_mobo_postmeta_rows( $db ) {
		self::$count_timed_out = false;
		self::$count_error     = '';
		$keys         = array( 'product_guid', 'variant_guid', 'portal_product_id', 'PortalProductId', 'portal_variant_id', 'PortalVariantId' );
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$suppress     = method_exists( $db, 'suppress_errors' ) ? $db->suppress_errors( true ) : null;
		$count        = null;
		$error        = '';
		try {
			$prefix = self::is_mariadb( $db )
				? 'SET STATEMENT max_statement_time=' . (int) self::COUNT_TIMEOUT_SECONDS . ' FOR SELECT'
				: 'SELECT /*+ MAX_EXECUTION_TIME(' . ( 1000 * (int) self::COUNT_TIMEOUT_SECONDS ) . ') */';
			$sql = $db->prepare(
				"{$prefix} COUNT(*) FROM {$db->postmeta} pm
				INNER JOIN {$db->posts} p ON p.ID = pm.post_id
				WHERE p.post_type IN ('product','product_variation')
				AND ( pm.meta_key LIKE %s OR pm.meta_key LIKE %s OR pm.meta_key IN ({$placeholders}) )",
				array_merge( array( $db->esc_like( '_mobo_' ) . '%', $db->esc_like( 'mobo_' ) . '%' ), $keys )
			);
			$db->last_error = '';
			/* PHP 7.4 mysqlnd raises a warning when the server interrupts the statement;
			 * keep it out of REST JSON. The error itself is read from last_error. */
			$count = @$db->get_var( $sql ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$error = (string) $db->last_error;
		} finally {
			if ( null !== $suppress && method_exists( $db, 'suppress_errors' ) ) {
				$db->suppress_errors( $suppress );
			}
		}
		if ( '' !== $error ) {
			/* MariaDB 1969 "max_statement_time exceeded", MySQL 3024 "maximum statement execution time exceeded". */
			self::$count_timed_out = (bool) preg_match( '/max_statement_time|maximum statement execution time|execution was interrupted/i', $error );
			self::$count_error     = substr( $error, 0, 120 );
			return null;
		}
		if ( null === $count || ! is_numeric( $count ) ) {
			return null;
		}
		return (int) $count;
	}

	public static function evaluate_mobo_data_size( $rows ) {
		$rows     = max( 0, (int) $rows );
		$estimate = self::format_duration( (int) ceil( $rows / self::MIGRATION_ROWS_PER_SECOND ) );
		$message  = 'Estimated migration time about ' . $estimate . ' at ' . self::MIGRATION_ROWS_PER_SECOND . ' rows/s';
		return $rows > self::DATA_ROWS_WARN
			? self::check( 'mobo_data_size', 'warn', (string) $rows, '<= 2000000 rows', 'Large Mobo data set. ' . $message )
			: self::check( 'mobo_data_size', 'pass', (string) $rows, '<= 2000000 rows', $message );
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Build one check entry.
	 *
	 * @return array
	 */
	private static function check( $id, $status, $value, $required, $message ) {
		return array(
			'id'       => (string) $id,
			'status'   => (string) $status,
			'value'    => (string) $value,
			'required' => (string) $required,
			'message'  => (string) $message,
		);
	}

	/**
	 * Enforce the contract shape: known status, short one-line strings.
	 *
	 * @param array $check Check.
	 * @return array
	 */
	public static function normalize_check( $check ) {
		$status = isset( $check['status'] ) ? (string) $check['status'] : 'unknown';
		if ( ! in_array( $status, array( 'pass', 'warn', 'fail', 'unknown' ), true ) ) {
			$status = 'unknown';
		}
		return array(
			'id'       => self::short( isset( $check['id'] ) ? $check['id'] : '' ),
			'status'   => $status,
			'value'    => self::short( isset( $check['value'] ) ? $check['value'] : '' ),
			'required' => self::short( isset( $check['required'] ) ? $check['required'] : '' ),
			'message'  => self::short( isset( $check['message'] ) ? $check['message'] : '' ),
		);
	}

	/**
	 * One line, no tags, no absolute paths, at most 200 chars.
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	private static function short( $text ) {
		$text = is_scalar( $text ) ? (string) $text : '';
		foreach ( array( defined( 'ABSPATH' ) ? ABSPATH : '', defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '' ) as $path ) {
			if ( '' !== $path && strlen( $path ) > 3 ) {
				$text = str_replace( array( $path, str_replace( '\\', '/', $path ) ), '', $text );
			}
		}
		$text = trim( preg_replace( '/\s+/', ' ', strip_tags( $text ) ) );
		if ( strlen( $text ) > self::MAX_TEXT ) {
			$text = function_exists( 'mb_strcut' ) ? mb_strcut( $text, 0, self::MAX_TEXT, 'UTF-8' ) : substr( $text, 0, self::MAX_TEXT );
		}
		return $text;
	}

	/**
	 * @param int $seconds Seconds.
	 * @return string
	 */
	private static function format_duration( $seconds ) {
		$seconds = max( 0, (int) $seconds );
		$hours   = (int) floor( $seconds / 3600 );
		$minutes = (int) ceil( ( $seconds % 3600 ) / 60 );
		if ( 60 === $minutes ) {
			$hours++;
			$minutes = 0;
		}
		return $hours > 0 ? $hours . ' h ' . $minutes . ' min' : max( 1, $minutes ) . ' min';
	}

	/**
	 * Bytes of a php.ini size value ('-1' => -1, unreadable => 0).
	 *
	 * @param string $raw Raw.
	 * @return int
	 */
	public static function parse_bytes( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return 0;
		}
		if ( '-1' === $raw ) {
			return -1;
		}
		$unit  = strtolower( substr( $raw, -1 ) );
		$value = (float) $raw;
		switch ( $unit ) {
			case 'g':
				$value *= 1024;
				// Fall through.
			case 'm':
				$value *= 1024;
				// Fall through.
			case 'k':
				$value *= 1024;
		}
		return (int) $value;
	}

	/**
	 * Whether a PHP function can be called (function_exists and not listed in
	 * disable_functions / the Suhosin blacklist). Ported from 10.34.78
	 * Mobo_Core_Environment::can().
	 *
	 * @param string $function Function name.
	 * @return bool
	 */
	public static function can( $function ) {
		$key = strtolower( (string) $function );
		if ( null === self::$ini_disabled ) {
			self::$ini_disabled = array();
			if ( function_exists( 'ini_get' ) ) {
				foreach ( array( 'disable_functions', 'suhosin.executor.func.blacklist' ) as $directive ) {
					$raw = @ini_get( $directive ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					foreach ( explode( ',', strtolower( is_string( $raw ) ? $raw : '' ) ) as $name ) {
						$name = trim( $name );
						if ( '' !== $name && preg_match( '/^[a-z0-9_]+$/', $name ) ) {
							self::$ini_disabled[ $name ] = true;
						}
					}
				}
			}
		}
		return function_exists( $key ) && ! isset( self::$ini_disabled[ $key ] );
	}

	/**
	 * @param string $path Path.
	 * @return bool
	 */
	private static function is_writable_path( $path ) {
		return function_exists( 'wp_is_writable' ) ? (bool) wp_is_writable( $path ) : is_writable( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
	}

	/**
	 * Total size of the files under a directory (bounded, never throws).
	 *
	 * @param string $root Root.
	 * @return int
	 */
	public static function directory_bytes( $root ) {
		$bytes = 0;
		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( untrailingslashit( (string) $root ), FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY
			);
			$count = 0;
			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$bytes += (int) $file->getSize();
				}
				if ( ++$count > 20000 ) {
					break;
				}
			}
		} catch ( Exception $e ) {
			unset( $e );
		}
		return $bytes;
	}

	/**
	 * Hidden probe directory name matching the stale-sibling cleanup pattern.
	 *
	 * @return string
	 */
	public static function probe_dir_name() {
		return self::PROBE_DIR_PREFIX . gmdate( 'YmdHis' ) . '-' . substr( self::random_suffix(), 0, 8 );
	}

	/**
	 * @param string $name Directory name.
	 * @return bool
	 */
	public static function is_probe_dir_name( $name ) {
		return 1 === preg_match( '/^\.mobo-core-probe-[0-9]{14}-[a-f0-9]{8}$/', (string) $name );
	}

	/** @return string 16 hex chars. */
	private static function random_suffix() {
		try {
			return bin2hex( random_bytes( 8 ) );
		} catch ( Exception $e ) {
			return substr( md5( uniqid( '', true ) ), 0, 16 );
		}
	}

	/**
	 * Test-only fault injection; inert unless MOBO_CORE_TEST_FAULTS is defined
	 * (never in a shipped site).
	 *
	 * @param string $point Fault point.
	 * @return void
	 */
	private static function fault( $point ) {
		if ( defined( 'MOBO_CORE_TEST_FAULTS' ) && MOBO_CORE_TEST_FAULTS
			&& isset( $GLOBALS['mobo_core_test_fault'] ) && is_callable( $GLOBALS['mobo_core_test_fault'] ) ) {
			call_user_func( $GLOBALS['mobo_core_test_fault'], (string) $point );
		}
	}
}
