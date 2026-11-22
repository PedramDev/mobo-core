<?php
/**
 * 10.34.78 release blocker: Health snapshot starvation on a busy shop.
 *
 * Reproduces 8082 (final staging retest): every cron slice uses its whole
 * budget, so the leftover-budget Health refresh is deferred on every slice and
 * the Backend reads a mid-migration snapshot forever. Checks the two fixes:
 *   1. refresh at the START of a slice when the snapshot is stale/outdated;
 *   2. live gate fields overlaid on any cached /health body.
 * Real Mobo_Core_Health_Read_Cache + Mobo_Core_Health_Reporter; stubbed WP.
 * Run: php tests-dev/health-freshness-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'MOBO_CORE_VERSION', '10.34.78' );
define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0;
function ok( $cond, $label ) { if ( $cond ) { $GLOBALS['t_pass']++; echo "  ok   - $label\n"; } else { $GLOBALS['t_fail']++; echo "  FAIL - $label\n"; } }

$GLOBALS['o'] = array(); $GLOBALS['tr'] = array();
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['o'] ) ? $GLOBALS['o'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['o'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['o'][ $k ] ); return true; }
function wp_cache_delete( $k, $g = '' ) { return true; }
function get_transient( $k ) { return array_key_exists( $k, $GLOBALS['tr'] ) ? $GLOBALS['tr'][ $k ] : false; }
function set_transient( $k, $v, $e = 0 ) { $GLOBALS['tr'][ $k ] = $v; return true; }
function home_url( $p = '' ) { return 'http://shop.test/'; }
function add_action() { return true; }
function add_filter() { return true; }
function trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }

final class Mobo_Core_Settings {
	public static function get( $k, $d = null ) { return get_option( $k, $d ); }
	public static function update( $k, $v, $a = null ) { return update_option( $k, $v ); }
	public static function delete( $k ) { return delete_option( $k ); }
}
final class Mobo_Core_Lock {
	public static $fail = false;
	public static function acquire( $n, $ttl ) { return self::$fail ? false : 'tok'; }
	public static function release( $n, $t ) { return true; }
}
final class Mobo_Core_Connection_Context { public static function get_effective_connection_id() { return 1; } }
final class Mobo_Core_Connection_Repository { public static function get_by_id( $id ) { return array( 'security_code' => 'sec', 'webhook_id' => 'wh' ); } }
class WP_REST_Request {
	private $m; private $r; public $h = array();
	public function __construct( $m = 'GET', $r = '' ) { $this->m = $m; $this->r = $r; }
	public function get_method() { return $this->m; }
	public function get_route() { return $this->r; }
	public function set_header( $k, $v ) { $this->h[ $k ] = $v; }
}
class WP_REST_Response {
	private $d; private $s; private $h = array();
	public function __construct( $d = null, $s = 200 ) { $this->d = $d; $this->s = $s; }
	public function get_status() { return $this->s; }
	public function get_data() { return $this->d; }
	public function get_headers() { return $this->h; }
	public function header( $k, $v ) { $this->h[ $k ] = $v; }
}
/* Live site state (what a full Health build would report right now). */
function t_db() { return (string) get_option( 'mobo_core_db_version', '' ); }
final class Mobo_Core_Migration_Quarantine {
	public static function status_snapshot() { $s = get_option( 't_mq_status', array() ); return is_array( $s ) ? $s : array(); }
	public static function health_payload( $readiness = null ) {
		$stamped = MOBO_CORE_VERSION === t_db();
		return array( 'targetVersion' => MOBO_CORE_VERSION, 'databaseVersion' => t_db(), 'stamped' => $stamped, 'snapshot' => self::status_snapshot(), 'markedCount' => 0 )
			+ ( is_array( $readiness ) ? $readiness : Mobo_Core_Remote_Updater::upgrade_readiness() );
	}
}
final class Mobo_Core_Remote_Updater {
	public static $full = 0;
	public static function upgrade_readiness() { self::$full++; return self::upgrade_readiness_with( true, true ); } /* full = hashes the plugin files */
	public static function upgrade_readiness_with( $b, $r ) {
		$complete = MOBO_CORE_VERSION === t_db();
		$hold     = false !== get_option( 't_hold', false );
		$allowed  = $complete && ! $hold && ( $b || $r );
		return array( 'upgradeAllowed' => $allowed, 'upgradeBlockReason' => $hold ? 'manual_recovery_hold' : ( $complete ? '' : 'migration_in_progress' ), 'migrationState' => $complete ? 'complete' : 'pending', 'buildIntegrity' => (bool) $b, 'rollbackReady' => (bool) $r, 'manualRecoveryHold' => $hold );
	}
}
final class Mobo_Core_Money_Policy { public static function compatibility_status( $c = 0, $f = false ) { return array( 'compatible' => (bool) get_option( 't_money', true ) ); } }
final class Mobo_Core_Clone_Guard {
	public static function is_clone_suspected() { return false; }
	public static function health_payload() { return array( 'cloneSuspected' => false, 'purchaseBlocked' => (bool) get_option( 't_pb', false ) ); }
	public static function site_key( $u ) { return (string) $u; }
}
$GLOBALS['t_builds'] = 0;
function rest_do_request( $request ) {
	$GLOBALS['t_builds']++;
	return new WP_REST_Response( array(
		'success'       => true,
		'pluginVersion' => MOBO_CORE_VERSION,
		'data'          => array(
			'siteUrl'               => 'http://shop.test/',
			'pluginVersion'         => MOBO_CORE_VERSION,
			'pluginDatabaseVersion' => t_db(),
			'databaseUnicode'       => array( 'ready' => true ),
			'cloneSuspected'        => false,
			'moneyContract'         => Mobo_Core_Money_Policy::compatibility_status(),
			'siteBinding'           => Mobo_Core_Clone_Guard::health_payload(),
			'databaseMigration'     => Mobo_Core_Migration_Quarantine::health_payload(),
			'heavyDiagnostics'      => 'built at ' . microtime( true ),
		),
	), 200 );
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-health-reporter.php';
require $inc . 'class-mobo-core-health-read-cache.php';
$C = 'Mobo_Core_Health_Read_Cache';
function t_snapshot() { return get_transient( 'mobo_core_health_rest_snapshot_v2_c1' ); }
function t_age_snapshot( $seconds ) { $s = t_snapshot(); $s['generatedAt'] = time() - $seconds; set_transient( 'mobo_core_health_rest_snapshot_v2_c1', $s ); }
function t_serve() {
	$r = Mobo_Core_Health_Read_Cache::serve_health_snapshot( null, new WP_REST_Request( 'GET', '/mobo-core/v1/health' ), '/mobo-core/v1/health', array() );
	return $r;
}

echo "[pure] priority_refresh_reason\n";
$live = array( 'pluginVersion' => '10.34.78', 'dbVersion' => '10.34.78', 'runtimeReady' => true, 'retirementComplete' => true );
$snap = array( 'generatedAt' => 1000, 'body' => array( 'pluginVersion' => '10.34.78', 'data' => array( 'pluginDatabaseVersion' => '10.34.78', 'databaseMigration' => array( 'snapshot' => array( 'runtimeReady' => true, 'retirementComplete' => true ) ) ) ) );
ok( 'missing' === $C::priority_refresh_reason( array(), $live, 1010 ), 'no snapshot -> missing' );
ok( '' === $C::priority_refresh_reason( $snap, $live, 1010 ), 'fresh and matching -> no priority refresh' );
ok( 'stale' === $C::priority_refresh_reason( $snap, $live, 1000 + 300 ), 'older than 5 minutes -> stale' );
ok( 'plugin-version' === $C::priority_refresh_reason( $snap, array( 'pluginVersion' => '10.34.79' ) + $live, 1010 ), 'built by another plugin version -> plugin-version' );
$mid = $snap; $mid['body']['data']['pluginDatabaseVersion'] = '10.33.67';
ok( 'db-version' === $C::priority_refresh_reason( $mid, $live, 1010 ), 'built mid-migration (dbVersion 10.33.67), now stamped -> db-version' );
$ms = $snap; $ms['body']['data']['databaseMigration']['snapshot']['runtimeReady'] = false;
ok( 'migration-state' === $C::priority_refresh_reason( $ms, $live, 1010 ), 'migration runtimeReady changed since the build -> migration-state' );
ok( '' === $C::priority_refresh_reason( $snap, array( 'runtimeReady' => null, 'retirementComplete' => null ) + $live, 1010 ), 'unknown live migration fields are not a change' );

echo "\n[8082 reproduction: every slice uses its whole budget]\n";
update_option( 'mobo_core_db_version', '10.33.67' );
update_option( 't_mq_status', array( 'runtimeReady' => false, 'retirementComplete' => false, 'targetVersion' => '10.34.78' ) );
ok( true === $C::refresh_now(), 'snapshot built mid-migration' );
ok( false === t_snapshot()['body']['data']['databaseMigration']['stamped'], '  ... it says stamped=false (dbVersion 10.33.67)' );
/* The migration finishes; the Backend keeps pulling /health, which requests a refresh. */
update_option( 'mobo_core_db_version', '10.34.78' );
update_option( 'mobo_core_schema_version', '10.34.78' );
update_option( 't_mq_status', array( 'runtimeReady' => true, 'retirementComplete' => true, 'targetVersion' => '10.34.78' ) );
t_age_snapshot( 700 );
update_option( $C::HEALTH_REFRESH_REQUESTED_OPTION, time() );
$deferred = 0;
for ( $i = 0; $i < 25; $i++ ) {
	/* Leftover budget after a full slice: < 10 s. */
	$r = $C::refresh_due_from_real_cron( microtime( true ) + 2.0 );
	$deferred += ( 'deferred-budget' === $r['health'] ) ? 1 : 0;
}
ok( 25 === $deferred && '10.33.67' === t_snapshot()['body']['data']['pluginDatabaseVersion'], 'before the fix: the tail refresh is deferred on 25/25 slices and the snapshot stays mid-migration (the 8082 failure)' );

echo "\n[fix 2: live gate fields on a cached /health body]\n";
Mobo_Core_Remote_Updater::$full = 0; $builds = $GLOBALS['t_builds'];
$resp = t_serve();
$d    = $resp instanceof WP_REST_Response ? $resp->get_data()['data'] : array();
$h    = $resp instanceof WP_REST_Response ? $resp->get_headers() : array();
ok( $resp instanceof WP_REST_Response && $builds === $GLOBALS['t_builds'], 'the cached snapshot is served (no full Health build on the request path)' );
ok( true === $d['databaseMigration']['stamped'] && '10.34.78' === $d['databaseMigration']['databaseVersion'] && true === $d['databaseMigration']['upgradeAllowed'] && 'complete' === $d['databaseMigration']['migrationState'], 'databaseMigration is live: stamped, dbVersion 10.34.78, upgradeAllowed, migrationState complete' );
ok( '10.34.78' === $d['pluginDatabaseVersion'] && true === $d['databaseSchemaReady'], 'pluginDatabaseVersion live; databaseSchemaReady recomputed from live options' );
ok( 0 === Mobo_Core_Remote_Updater::$full && true === $d['databaseMigration']['buildIntegrity'], 'build/rollback verdicts reused from the cached body (no file hashing per request)' );
ok( isset( $d['liveFields']['generatedAt'] ) && abs( $d['liveFields']['generatedAt'] - time() ) <= 2 && in_array( 'databaseMigration', $d['liveFields']['keys'], true ) && in_array( 'siteBinding', $d['liveFields']['keys'], true ), 'liveFields.generatedAt is now and lists the overlaid keys' );
ok( isset( $h['X-Mobo-Health-Snapshot-Age'] ) && (int) $h['X-Mobo-Health-Snapshot-Age'] >= 700 && '1' === $h['X-Mobo-Health-Snapshot-Stale'], 'X-Mobo-Health-Snapshot-Age stays the age of the rest (700 s), stale=1' );
ok( false !== strpos( $resp->get_data()['data']['heavyDiagnostics'], 'built at' ) && '10.34.78' === $resp->get_data()['pluginVersion'], 'other fields come from the snapshot unchanged' );
update_option( 't_pb', true ); update_option( 't_money', false ); update_option( 't_hold', '1' );
$d = t_serve()->get_data()['data'];
ok( true === $d['siteBinding']['purchaseBlocked'] && false === $d['moneyContract']['compatible'], 'siteBinding.purchaseBlocked and the money contract are live' );
ok( true === $d['databaseMigration']['manualRecoveryHold'] && false === $d['databaseMigration']['upgradeAllowed'] && 'manual_recovery_hold' === $d['databaseMigration']['upgradeBlockReason'], 'a recovery hold set after the build blocks upgradeAllowed at once' );
delete_option( 't_pb' ); delete_option( 't_money' ); delete_option( 't_hold' );

echo "\n[fix 1: refresh at the start of a slice]\n";
$r = $C::refresh_priority_from_real_cron( microtime( true ) + 21.0 );
ok( 'refreshed' === $r['status'] && 'stale' === $r['reason'], 'slice start: stale snapshot rebuilt before any queue work' );
ok( '10.34.78' === t_snapshot()['body']['data']['pluginDatabaseVersion'] && true === t_snapshot()['body']['data']['databaseMigration']['stamped'], '  ... the stored snapshot now says migration complete' );
ok( 'fresh' === $C::refresh_priority_from_real_cron( microtime( true ) + 21.0 )['status'], 'next slice: fresh, no extra work' );
ok( 'not-due' === $C::refresh_due_from_real_cron( microtime( true ) + 2.0 )['health'], 'the tail refresh is not due any more' );
/* Migration state changes right after a fresh build: refresh at once, not after 5 minutes. */
delete_option( $C::PRIORITY_ATTEMPT_OPTION );
update_option( 't_mq_status', array( 'runtimeReady' => false, 'retirementComplete' => true ) );
$r = $C::refresh_priority_from_real_cron( microtime( true ) + 21.0 );
ok( 'refreshed' === $r['status'] && 'migration-state' === $r['reason'], 'a migration-state change triggers the refresh on a fresh snapshot' );
update_option( 't_mq_status', array( 'runtimeReady' => true, 'retirementComplete' => true ) );
ok( 'throttled' === $C::refresh_priority_from_real_cron( microtime( true ) + 21.0 )['status'], 'at most one attempt per minute' );
update_option( $C::PRIORITY_ATTEMPT_OPTION, time() - 61 );
Mobo_Core_Lock::$fail = true;
$r = $C::refresh_priority_from_real_cron( microtime( true ) + 21.0 );
ok( 'failed' === $r['status'] && 'throttled' === $C::refresh_priority_from_real_cron( microtime( true ) + 21.0 )['status'], 'a failing refresh is retried after a minute, not on every slice' );
Mobo_Core_Lock::$fail = false;
update_option( $C::PRIORITY_ATTEMPT_OPTION, time() - 61 );
ok( 'deferred-budget' === $C::refresh_priority_from_real_cron( microtime( true ) + 1.0 )['status'], 'bounded: not started with under 3 s left' );

echo "\n[a snapshot of another plugin version is not served]\n";
$s = t_snapshot(); $s['body']['pluginVersion'] = '10.34.77'; $s['body']['data']['pluginVersion'] = '10.34.77'; set_transient( 'mobo_core_health_rest_snapshot_v2_c1', $s );
ok( null === t_serve(), 'body built by 10.34.77 -> live Health (null dispatch result), captured as the new snapshot' );

echo "\n[wiring]\n";
$cr  = (string) file_get_contents( $inc . 'class-mobo-core-cron-runner.php' );
$run = substr( $cr, strpos( $cr, 'private function run_locked(' ) );
$p   = strpos( $run, 'refresh_priority_from_real_cron( $deadline )' );
ok( false !== $p && $p < strpos( $run, 'process_due_archive_purge' ) && $p < strpos( $run, 'while ( $rounds < absint( $config[\'maxRounds\'] ) )' ), 'cron runner: priority refresh runs at the start of the slice, before archive purge and queue rounds' );
$blk = substr( $run, strrpos( substr( $run, 0, $p ), 'if ( class_exists( \'Mobo_Core_Health_Read_Cache\' )' ), 900 );
ok( false !== strpos( $blk, 'has_memory_headroom( $config )' ) && false !== strpos( $blk, "skip_stage_when_degraded( 'health-snapshot', \$config )" ) && false !== strpos( $blk, 'Mobo_Core_Upgrade_Coordinator::is_active()' ), '  ... skipped under memory pressure, degraded mode or the upgrade barrier' );
ok( false !== strpos( $run, 'Mobo_Core_Health_Read_Cache::refresh_due_from_real_cron( $deadline )' ), 'the leftover-budget refresh is kept' );
$hc = (string) file_get_contents( $inc . 'class-mobo-core-health-read-cache.php' );
ok( false !== strpos( $hc, '$snapshot = self::with_live_gate_fields( $snapshot );' ), 'serve_health_snapshot overlays the live gate fields' );
$ru = (string) file_get_contents( $inc . 'class-mobo-core-remote-updater.php' );
ok( false !== strpos( $ru, 'return self::upgrade_readiness_with( ! empty( $build[\'ready\'] ), ! empty( $rollback[\'ready\'] ) );' ), 'upgrade_readiness() and the overlay share one readiness rule' );

echo "\n" . $GLOBALS['t_pass'] . ' assertions passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
