<?php
/**
 * Coverage audit (fix-coverage-sec-1122): health privacy, unauthenticated REST
 * refusals not logged, support-user guards at top level, webhook status only on
 * evidence, lifecycle (deactivation, multisite, uninstall), housekeeping
 * (Action Scheduler log purge scope, cron option, shipping diagnostics).
 * Run: php tests-dev/coverage-sec-test.php
 */
require __DIR__ . '/diagnostics-test-stubs.php';
$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
$plugin = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/';
require $inc . 'class-mobo-core-environment.php';
require $inc . 'class-mobo-core-correlation.php';
require $inc . 'class-mobo-core-error-log.php';
require $inc . 'class-mobo-core-health-reporter.php';
require $inc . 'class-mobo-core-shipping-diagnostics.php';
$H = 'Mobo_Core_Health_Reporter';
$L = 'Mobo_Core_Error_Log';

echo "[3] Health privacy\n";
t_same( 'ABSPATH/wp-content/debug.log', $H::privacy_path( '/home/acct42/public_html/wp-content/debug.log', '/home/acct42/public_html/' ), 'path inside WordPress -> ABSPATH-relative' );
$p = $H::privacy_path( '/var/log/php-fpm/acct42-error.log', '/home/acct42/public_html' );
t_ok( 0 === strpos( $p, '[path:' ) && false === strpos( $p, '/var/log' ) && '/acct42-error.log' === substr( $p, -17 ), 'path outside WordPress -> hash + file name (no directory layout)' );
t_same( '', $H::privacy_path( '' ), 'empty path stays empty' );
$data = array(
	'lastError'       => 'Order sync failed for ali@example.com, phone 09121234567, token=abcdef123456',
	'debugLogPath'    => ABSPATH . 'wp-content/debug.log',
	'phpErrorLogPath' => '/var/log/php/error.log',
	'phpInfoSummary'  => array( 'iniFile' => 'C:\\wamp64\\bin\\php\\php.ini', 'sapi' => 'fpm' ),
	'imageProcessing' => array( 'uploadsError' => 'Unable to create directory /home/acct42/public_html/wp-content/uploads/2026/11. Is its parent writable?', 'writeProbeError' => '' ),
	'portalHeartbeat' => array( 'lastResult' => array( 'message' => 'Backend said: password=hunter2 at https://x.ir/a?sig=1', 'status' => 401 ) ),
	'sourceAccount'   => array( 'message' => 'wallet of 09351112233 is low' ),
	'siteUrl'         => 'https://example.test/',
);
$f = $H::privacy_filter( $data );
t_ok( false === strpos( $f['lastError'], 'ali@example.com' ) && false === strpos( $f['lastError'], '09121234567' ) && false === strpos( $f['lastError'], 'abcdef123456' ), 'lastError scrubbed (email, phone, token)' );
t_same( 'ABSPATH/wp-content/debug.log', $f['debugLogPath'], 'debugLogPath relative' );
t_ok( 0 === strpos( $f['phpErrorLogPath'], '[path:' ) && 0 === strpos( $f['phpInfoSummary']['iniFile'], '[path:' ) && 'fpm' === $f['phpInfoSummary']['sapi'], 'phpErrorLogPath and iniFile hashed; other fields untouched' );
t_ok( false === strpos( $f['imageProcessing']['uploadsError'], '/home/acct42' ) && false !== strpos( $f['imageProcessing']['uploadsError'], 'Unable to create directory' ), 'uploadsError keeps the message, loses the server path' );
t_ok( false === strpos( $f['portalHeartbeat']['lastResult']['message'], 'hunter2' ) && false === strpos( $f['portalHeartbeat']['lastResult']['message'], 'sig=1' ) && 401 === $f['portalHeartbeat']['lastResult']['status'], 'heartbeat result scrubbed deep (secret, query string); numbers kept' );
t_ok( false === strpos( $f['sourceAccount']['message'], '09351112233' ), 'support/source sections scrubbed' );
t_same( 'https://example.test/', $f['siteUrl'], 'unlisted fields are not rewritten' );
$hr = (string) file_get_contents( $inc . 'class-mobo-core-health-reporter.php' );
t_ok( false !== strpos( $hr, "return self::privacy_filter( array(\n\t\t\t'siteUrl'" ), 'build_report returns through privacy_filter' );

echo "\n[3] Unauthenticated REST refusals are not logged\n";
class T_Req { public $r; public $m = 'POST'; public function __construct( $r ) { $this->r = $r; } public function get_route() { return $this->r; } public function get_method() { return $this->m; } }
$buf = new ReflectionProperty( $L, 'buffer' ); $buf->setAccessible( true );
$buf->setValue( null, array() );
$req = new T_Req( '/mobo-core/v1/connection/provision' );
$L::observe_rest_response( new WP_Error( 'mobo_core_provision_payload_invalid', 'Provisioning payload is incomplete.', array( 'status' => 400 ) ), null, $req );
$L::observe_rest_response( new WP_Error( 'mobo_core_connection_storage_unavailable', 'x', array( 'status' => 503 ) ), null, new T_Req( '/mobo-core/v1/health' ) );
t_same( 0, count( $buf->getValue() ), 'a 400/503 refusal before the permission callback passed is not captured' );
$GLOBALS['mobo_core_rest_authorized'][ spl_object_id( $req ) ] = true;
$L::observe_rest_response( new WP_Error( 'mobo_core_provision_payload_invalid', 'Provisioning payload is incomplete.', array( 'status' => 400 ) ), null, $req );
t_same( 1, count( $buf->getValue() ), 'the same 400 after the permission callback passed is captured' );
$L::observe_rest_response( new WP_Error( 'boom', 'x', array( 'status' => 500 ) ), null, new T_Req( '/mobo-core/v1/health' ) );
t_same( 2, count( $buf->getValue() ), 'a 500 is captured regardless' );
$buf->setValue( null, array() );
$main = (string) file_get_contents( $plugin . 'mobo-core.php' );
t_ok( false !== strpos( $main, "add_filter( 'rest_dispatch_request', 'mobo_core_diagnostics_rest_authorized', 0, 4 );" ) && false !== strpos( $main, "\$GLOBALS['mobo_core_rest_authorized'][ spl_object_id( \$request ) ] = true;" ), 'mobo-core.php records permission-passed requests on rest_dispatch_request' );

echo "\n[2] Support-user guards before the dependency checks\n";
$guards = strpos( $main, "function mobo_core_register_support_guards() {" );
$call   = strpos( $main, "mobo_core_register_support_guards();" );
$boot   = strpos( $main, "Bootstrap plugin." ); /* the plugins_loaded closure with the early returns */
$missing = strpos( $main, "Mobo_Core_Dependencies::get_missing_dependencies()", (int) $boot );
$body   = substr( $main, $guards, $call - $guards );
t_ok( false !== $guards && false !== $call && $call < $boot && $call < $missing, 'guards registered at top level, before the 32-bit and WooCommerce early returns' );
t_ok( false !== strpos( $body, "'user_has_cap'" ) && false !== strpos( $body, "'wp_is_application_passwords_available_for_user'" ) && false !== strpos( $body, 'enforce_current_session()' ), '  ... all three: capability stripping, app-password filter, expiry/session guard' );
t_same( 1, substr_count( $main, "'user_has_cap'" ), '  ... registered once (removed from the bootstrap closure)' );

echo "\n[5] Webhook credential status only on evidence\n";
$rc = (string) file_get_contents( $inc . 'class-mobo-core-rest-controller.php' );
$cs = substr( $rc, strpos( $rc, 'public function check_security(' ), 3000 );
$fail = substr( $cs, strpos( $cs, 'if ( is_wp_error( $connection ) ) {' ), 600 );
t_ok( false === strpos( $fail, 'Webhook_Auth_Status::record' ) && false === strpos( $fail, 'record_webhook_auth_status_for_candidate' ) && false !== strpos( $cs, "Mobo_Core_Webhook_Auth_Status::record( 'valid'" ), 'a failed X-SEC writes no status; an authenticated request still records valid' );

echo "\n[6] Lifecycle\n";
t_ok( false !== strpos( $main, "register_deactivation_hook( __FILE__, 'mobo_core_deactivate_schedules' );" ), 'deactivation hook registered' );
$deact = substr( $main, strpos( $main, 'function mobo_core_deactivate_schedules() {' ), 900 );
t_ok( false !== strpos( $deact, "0 === strpos( (string) \$hook, 'mobo_core' )" ) && false !== strpos( $deact, 'wp_unschedule_hook( $hook );' ) && false !== strpos( $deact, "as_unschedule_all_actions( '', array(), 'mobo-core' );" ), '  ... unschedules every mobo_core_* WP-Cron hook and Action Scheduler group mobo-core' );
$act = substr( $main, strpos( $main, 'function mobo_core_activate( $network_wide = false ) {' ), 700 );
t_ok( false !== strpos( $act, 'if ( $network_wide && function_exists( \'is_multisite\' ) && is_multisite() ) {' ) && false !== strpos( $act, 'wp_die(' ) && false !== strpos( $act, 'Network Activate' ), 'network activation is refused with a Persian message' );
$un = (string) file_get_contents( $plugin . 'uninstall.php' );
t_ok( false === strpos( $un, "delete_option( 'mobo_core_db_version' )" ) && false === strpos( $un, "delete_option( 'mobo_core_cron_token' )" ), 'uninstall keeps mobo_core_db_version and mobo_core_cron_token' );
t_ok( false !== strpos( $un, "delete_option( 'mobo_core_schema_version' )" ), '  ... other runtime state is still removed' );

echo "\n[7] Housekeeping\n";
$mt = (string) file_get_contents( $inc . 'class-mobo-core-maintenance.php' );
$as = substr( $mt, strpos( $mt, 'private static function cleanup_action_scheduler_logs(' ), 4000 );
t_ok( false !== strpos( $as, "WHERE slug = %s LIMIT 1\", 'mobo-core'" ) && 2 === substr_count( $as, 'WHERE a.group_id = %d AND' ) && false === strpos( $as, 'LEFT JOIN' ), 'Action Scheduler log purge limited to group mobo-core (no orphan purge)' );
$cr = substr( $mt, strpos( $mt, 'private static function cleanup_wp_cron_option(' ), 2500 );
t_ok( false === strpos( $cr, "update_option( 'cron'" ) && false !== strpos( $cr, 'wp_unschedule_hook( $hook );' ) && false !== strpos( $cr, "Mobo_Core_Lock::acquire( 'cron_option_cleanup', 60 )" ), 'cron option never rewritten by hand: WP API under a lock' );
$S = 'Mobo_Core_Shipping_Diagnostics';
$now = 1800000000;
t_ok( true === $S::should_write( array(), 'package_rates', $now ), 'shipping: first report is written' );
t_ok( false === $S::should_write( array( 'capturedAt' => $now - 60, 'event' => 'package_rates' ), 'package_rates', $now ), 'shipping: another rate calculation within 5 minutes is not written' );
t_ok( true === $S::should_write( array( 'capturedAt' => $now - 301, 'event' => 'package_rates' ), 'package_rates', $now ), 'shipping: after 5 minutes it is written' );
t_ok( true === $S::should_write( array( 'capturedAt' => $now - 60, 'event' => 'package_rates' ), 'no_shipping_available_html', $now ), 'shipping: a no-shipping event replaces an ordinary report at once' );
t_ok( false === $S::should_write( array( 'capturedAt' => $now - 60, 'event' => 'no_shipping_available_html' ), 'cart_no_shipping_available_html', $now ), 'shipping: ... but not another no-shipping report within 5 minutes' );
t_ok( true === $S::is_expired( array( 'capturedAt' => $now - 604800 ), $now ) && false === $S::is_expired( array( 'capturedAt' => $now - 604000 ), $now ), 'shipping: report expires after 7 days' );
$sd = (string) file_get_contents( $inc . 'class-mobo-core-shipping-diagnostics.php' );
t_ok( false === strpos( $sd, 'postcode\'' ) && false === strpos( $sd, 'get_shipping_postcode' ) && false === strpos( $sd, 'get_billing_postcode' ), 'shipping: no postcode is captured' );
t_ok( false !== strpos( $mt, 'Mobo_Core_Shipping_Diagnostics::purge_expired();' ), 'maintenance purges an expired report nobody opened' );

t_done();
