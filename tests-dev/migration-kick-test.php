<?php
/**
 * Batch G: Backend-authorized migration kick (POST /mobo-core/v1/migration/kick).
 * Pure helpers + authorize() against stubbed options/Connection storage, and
 * wiring checks (route, auth-error filter kind, worker-route bootstrap, 503 list).
 * Run: php tests-dev/migration-kick-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'MOBO_CORE_VERSION', '10.34.77' );
$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0;
function mobo_assert( $cond, $label ) { if ( $cond ) { $GLOBALS['t_pass']++; echo "  ok   - $label\n"; } else { $GLOBALS['t_fail']++; echo "  FAIL - $label\n"; } }

class WP_Error { private $c; private $d; public function __construct( $c = '', $m = '', $d = array() ) { $this->c = $c; $this->d = $d; } public function get_error_code() { return $this->c; } public function get_error_data() { return $this->d; } }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $v ) ); }
$GLOBALS['t_opts'] = array();
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_opts'] ) ? $GLOBALS['t_opts'][ $k ] : $d; }

final class Mobo_Core_Settings { public static function normalize_security_code( $c ) { return is_scalar( $c ) ? (string) $c : ''; } }
final class Mobo_Core_Connection_Repository {
	public static $table = false; public static $rows = array(); public static $binding = array();
	public static function table_exists() { return self::$table; }
	public static function authenticate_inbound( $webhook_id, $sec ) {
		foreach ( self::$rows as $r ) { if ( $r['is_enabled'] && hash_equals( $r['security_code'], (string) $sec ) && ( '' === $webhook_id || $webhook_id === $r['webhook_id'] ) ) { return $r; } }
		return new WP_Error( 'mobo_core_security_invalid', 'x', array( 'status' => 401 ) );
	}
	public static function get_default_fresh() { foreach ( self::$rows as $r ) { if ( $r['is_default'] && $r['is_enabled'] ) { return $r; } } return null; }
	public static function binding_source( $id ) { return self::$binding[ $id ] ?? ''; }
}
require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-migration-kick.php';
require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-request-deadline.php';
$K = 'Mobo_Core_Migration_Kick';

echo "[pure] legacy window + rate slot\n";
mobo_assert( true === $K::legacy_xsec_allowed( '10.33.67', '10.34.77', '' ), 'unstamped upgrade -> legacy 10.33.67 X-SEC accepted' );
mobo_assert( true === $K::legacy_xsec_allowed( '10.33.67', '10.34.77', 'legacy_adopted' ), '  also after the foundation adopted the legacy identity' );
mobo_assert( false === $K::legacy_xsec_allowed( '10.34.77', '10.34.77', '' ), 'stamped -> legacy X-SEC no longer accepted' );
mobo_assert( false === $K::legacy_xsec_allowed( '10.33.67', '10.34.77', 'provision' ), 'signed provisioning rebound the Default -> legacy X-SEC rejected (may be rotated)' );
$now = 1800000000;
mobo_assert( 0 === $K::retry_after( $now . ':abc', $now . ':abc', $now ), 'slot claimed by this request -> run' );
mobo_assert( 15 === $K::retry_after( ( $now - 5 ) . ':other', $now . ':abc', $now ), 'slot taken 5 s ago -> Retry-After 15' );
mobo_assert( 1 === $K::retry_after( '', $now . ':abc', $now ), 'unreadable slot (DB error) -> not run, Retry-After 1 (fail closed)' );

echo "\n[authorize] before the Connection table exists (10.33.67 options only)\n";
$GLOBALS['t_opts'] = array( 'mobo_core_db_version' => '10.33.67', 'mobo_core_security_code' => 'LEGACY-XSEC-1' );
mobo_assert( true === $K::authorize( 'LEGACY-XSEC-1', '' ), 'legacy X-SEC from wp_options authenticates (no WebHookId in 10.33.67)' );
mobo_assert( true === $K::authorize( 'LEGACY-XSEC-1', 'some-webhook-id' ), '  a WebHookId header is ignored while there is no Connection store' );
$e = $K::authorize( 'WRONG', '' );
mobo_assert( is_wp_error( $e ) && 401 === ( $e->get_error_data()['status'] ?? 0 ), 'wrong X-SEC -> 401' );
$e = $K::authorize( '', '' );
mobo_assert( is_wp_error( $e ) && 401 === ( $e->get_error_data()['status'] ?? 0 ), 'missing X-SEC -> 401' );
$GLOBALS['t_opts']['mobo_core_security_code'] = '';
mobo_assert( is_wp_error( $K::authorize( '', '' ) ) && is_wp_error( $K::authorize( 'x', '' ) ), 'empty legacy secret never matches' );

echo "\n[authorize] Connection store exists\n";
$GLOBALS['t_opts'] = array( 'mobo_core_db_version' => '10.33.67', 'mobo_core_security_code' => 'LEGACY-XSEC-1' );
Mobo_Core_Connection_Repository::$table = true;
Mobo_Core_Connection_Repository::$rows = array(
	array( 'id' => 1, 'is_default' => 1, 'is_enabled' => 1, 'security_code' => 'DEFAULT-XSEC', 'webhook_id' => 'wh-1' ),
	array( 'id' => 2, 'is_default' => 0, 'is_enabled' => 1, 'security_code' => 'SOURCE2-XSEC', 'webhook_id' => 'wh-2' ),
);
mobo_assert( true === $K::authorize( 'DEFAULT-XSEC', 'wh-1' ) && true === $K::authorize( 'DEFAULT-XSEC', '' ), 'installation controller (Default) X-SEC, with or without WebHookId' );
$e = $K::authorize( 'SOURCE2-XSEC', 'wh-2' );
mobo_assert( is_wp_error( $e ) && 403 === ( $e->get_error_data()['status'] ?? 0 ), 'a non-Default Source credential -> 403 (installation-wide action)' );
mobo_assert( true === $K::authorize( 'LEGACY-XSEC-1', '' ), 'legacy X-SEC still accepted while unstamped (store not provisioned yet)' );
Mobo_Core_Connection_Repository::$binding = array( 1 => 'provision' );
mobo_assert( is_wp_error( $K::authorize( 'LEGACY-XSEC-1', '' ) ), '  rejected once signed provisioning bound the Default' );
Mobo_Core_Connection_Repository::$binding = array();
$GLOBALS['t_opts']['mobo_core_db_version'] = '10.34.77';
mobo_assert( is_wp_error( $K::authorize( 'LEGACY-XSEC-1', '' ) ) && true === $K::authorize( 'DEFAULT-XSEC', '' ), '  rejected after the stamp; Connection X-SEC keeps working' );

echo "\n[wiring]\n";
$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
mobo_assert( true === Mobo_Core_Request_Deadline::is_budgeted_worker_route( '/wp-json/mobo-core/v1/migration/kick', '' ) && true === Mobo_Core_Request_Deadline::is_budgeted_worker_route( '/?rest_route=/mobo-core/v1/migration/kick', '/mobo-core/v1/migration/kick' ), 'kick route bootstraps like cron/worker (no extra foundation pass before the slice)' );
mobo_assert( true === Mobo_Core_Request_Deadline::is_budgeted_worker_route( '/wp-json/mobo-core/v1/cron/run', '' ) && false === Mobo_Core_Request_Deadline::is_budgeted_worker_route( '/wp-json/mobo-core/v1/health', '' ), '  cron/run unchanged, /health still a normal REST request' );
$rest = (string) file_get_contents( $inc . 'class-mobo-core-rest-controller.php' );
mobo_assert( false !== strpos( $rest, "'/mobo-core/v1/migration/kick'                   => 'kick'," ) && false !== strpos( $rest, "Mobo_Core_Migration_Kick::authorize( self::request_header( 'X-SEC' ), self::request_header( 'X-Mobo-Webhook-Id' ) )" ), 'security-plugin REST blocks are lifted only with a valid kick credential' );
mobo_assert( false !== strpos( $rest, 'Mobo_Core_Migration_Kick::register_route();' ), 'route registered' );
$kick = (string) file_get_contents( $inc . 'class-mobo-core-migration-kick.php' );
mobo_assert( false !== strpos( $kick, "'methods'             => 'POST'," ) && false !== strpos( $kick, "run_budgeted_slice( 'backend-kick', \$budget, 200 )" ) && false !== strpos( $kick, 'claim_worker_request(' ) && false !== strpos( $kick, 'release_worker_request( $token )' ), 'POST only; one bounded migration slice under the shared worker lease' );
mobo_assert( false !== strpos( $kick, 'ON DUPLICATE KEY UPDATE option_value = IF(' ), 'rate slot is claimed atomically in SQL' );
mobo_assert( false === strpos( $kick, 'record_real_cron_hit' ), 'a kick is not counted as a real-cron hit (self-runner nudges stay active)' );
$dep = (string) file_get_contents( $inc . 'class-mobo-core-dependencies.php' );
mobo_assert( false !== strpos( $dep, "'/connection/provision', '/migration/kick'," ), 'WooCommerce missing -> the route answers the retryable 503 like other Backend routes' );

echo "\n[audit-6: queue_state when the queue cannot be read]\n";
function sanitize_text_field( $v ) { return (string) $v; }
final class Mobo_Core_Migration { public static $foundation = true; public static function runtime_foundation_ready() { return self::$foundation; } }
final class Mobo_Core_Webhook_Queue {
	public static $status = array(); public static $throw = false; public static $reads = 0;
	public function get_installation_status() { self::$reads++; if ( self::$throw ) { throw new RuntimeException( 'boom' ); } return self::$status; }
}
$QB = 'Mobo_Core_Webhook_Queue';
Mobo_Core_Migration::$foundation = false; $QB::$reads = 0;
$s = $K::queue_state( false );
mobo_assert( 0 === $QB::$reads && false === $s['available'] && false === $s['queueUnknown'], 'before the Connection foundation the queue is not read (no DB errors on the first kick); not reported as unknown' );
Mobo_Core_Migration::$foundation = true;
$QB::$status = array( 'tableMetricsAvailable' => true, 'pendingTableEvents' => 0, 'processingTableEvents' => 0, 'pendingFiles' => 0, 'hasPending' => false );
$s = $K::queue_state( false );
mobo_assert( true === $s['available'] && false === $s['queueUnknown'] && false === $s['workPending'] && 'none' === $K::decide_pass( false, true, ! empty( $s['workPending'] ) ), 'readable and empty queue: nothing pending, kick may answer complete' );
$QB::$status = array( 'tableMetricsReadFailed' => true, 'tableMetricsAvailable' => false, 'pendingTableEvents' => 0, 'pendingFiles' => 3, 'hasPending' => false );
$s = $K::queue_state( false );
mobo_assert( false === $s['available'] && 'queue_metrics_read_failed' === $s['error'] && 3 === $s['pendingFiles'] && 0 === $s['pendingEvents'], 'metrics read failed: table counts dropped, pendingFiles (filesystem count) kept' );
mobo_assert( true === $s['queueUnknown'] && true === $s['workPending'] && 'runner' === $K::decide_pass( false, true, ! empty( $s['workPending'] ) ), 'metrics read failed: unknown counts as pending -> runner pass ("kicked"), never complete' );
$QB::$status = array( 'tableMetricsAvailable' => false, 'pendingFiles' => 0 );
$s = $K::queue_state( false );
mobo_assert( true === $s['queueUnknown'] && true === $s['workPending'] && 'runner' === $K::decide_pass( false, true, true ), 'metrics unavailable with no files: still pending (unknown is not zero)' );
$QB::$throw = true;
$s = $K::queue_state( false );
mobo_assert( false === $s['available'] && 'RuntimeException' === $s['error'] && true === $s['queueUnknown'] && true === $s['workPending'], 'queue read throws: unknown -> pending' );
$QB::$throw = false;
mobo_assert( false !== strpos( $kick, "self::decide_pass( \$migration_needed, \$runtime_ready, ! empty( \$queue_before['workPending'] ) )" ) && false !== strpos( $kick, "\$state['workPending']  = \$state['workPending'] || \$state['queueUnknown'] ||" ), 'handle() decides the pass from queue workPending, which includes queueUnknown' );

echo "\n" . $GLOBALS['t_pass'] . ' assertions passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
