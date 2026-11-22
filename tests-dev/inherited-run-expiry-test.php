<?php
/**
 * Standalone test (G12): a Sync/Repair inherited from an older build (a frozen
 * 10.33.67 Repair) expires on the first runner pass after this build's migration
 * stamp; the incomplete-products sweep ignores runs of an older build; the
 * expiry raises inherited_run_frozen and sync_run_stopped.
 *
 * Run: php tests-dev/inherited-run-expiry-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
$src = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$body = '';
foreach ( array( 'public static function inherited_run_should_expire', 'public static function inherited_run_is_frozen' ) as $sig ) {
	$start = strpos( $src, $sig );
	$end   = strpos( $src, "\n\t}\n", $start );
	$body .= substr( $src, $start, $end - $start ) . "\n\t}\n";
}
function absint( $v ) { return abs( (int) $v ); }
eval( 'class T_PS { const INHERITED_FROZEN_AFTER = 1800; ' . $body . '}' );

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$V = '10.34.77';

$now = 2000000000;
check( T_PS::inherited_run_should_expire( array( 'status' => 'running', 'repairMode' => true, 'startedPluginVersion' => '10.33.67', 'lastError' => 'x', 'updatedAt' => $now ), $V, $V, $now ), 'frozen (stopped on an error) 10.33.67 Repair expires after the stamp' );
check( T_PS::inherited_run_should_expire( array( 'status' => 'running', 'updatedAt' => $now - 3600 ), $V, $V, $now ), 'no progress for 30+ min (no startedPluginVersion): expires' );
check( T_PS::inherited_run_should_expire( array( 'status' => 'waiting_for_portal', 'startedPluginVersion' => '10.33.67', 'updatedAt' => $now - 1900 ), $V, $V, $now ), 'waiting_for_portal inherited run without progress expires' );
check( T_PS::inherited_run_should_expire( array( 'status' => 'needs_attention', 'startedPluginVersion' => '10.33.67', 'updatedAt' => $now ), $V, $V, $now ), 'needs_attention inherited run expires (it would block forever)' );
check( ! T_PS::inherited_run_should_expire( array( 'status' => 'running', 'startedPluginVersion' => '10.33.67', 'updatedAt' => $now - 60 ), $V, $V, $now ), 'M8: a HEALTHY inherited run (progress 1 min ago, no error) keeps going' );
check( ! T_PS::inherited_run_should_expire( array( 'status' => 'running', 'startedPluginVersion' => '10.33.67', 'lastError' => 'x' ), '10.33.67', $V, $now ), 'not before this build\'s migration stamp' );
check( ! T_PS::inherited_run_should_expire( array( 'status' => 'running', 'startedPluginVersion' => $V, 'lastError' => 'x' ), $V, $V, $now ), 'a run of this build continues' );
check( ! T_PS::inherited_run_should_expire( array( 'status' => 'done', 'startedPluginVersion' => '10.33.67' ), $V, $V ), 'finished runs are left alone' );
check( ! T_PS::inherited_run_should_expire( array( 'status' => 'cancelled' ), $V, $V ), 'cancelled runs are left alone' );
check( ! T_PS::inherited_run_should_expire( array(), $V, $V ), 'no state: nothing to expire' );

// Wiring.
$pw = (string) file_get_contents( $inc . 'class-mobo-core-problem-wiring.php' );
check( false !== strpos( $src, "self::inherited_run_should_expire( \$this->load_durable_sync_state(), (string) get_option( 'mobo_core_db_version', '' ), MOBO_CORE_VERSION )" ), 'runner pass checks the stamp' );
$conv = substr( $src, strpos( $src, 'public function start_targeted_convergence_recovery' ), 9000 );
check( false !== strpos( $conv, "'inheritedRunActive' => true" ) && strpos( $conv, 'get_operational_dashboard_status' ) < strpos( $conv, '$this->expire_inherited_run( $current_state )' ), 'M8: convergence expires only a frozen run, and only after the health check' );
check( false !== strpos( $src, "Mobo_Core_Revision_Recovery::request_full_snapshots( \$request_guids, 'inherited_run_frozen' );" ), 'M8: one request-map write per run, not per product' );
check( 2 === substr_count( $src, '$this->expire_inherited_run( $' ), 'runner pass and targeted convergence share one expiry' );
check( false !== strpos( $src, 'Mobo_Core_Problem_Wiring::inherited_run_frozen( $frozen, $error );' ) && false !== strpos( $src, "'inherited'            => true," ), 'expiry raises inherited_run_frozen and sync_run_stopped' );
check( false !== strpos( $src, '$this->preserve_inherited_run_products( $current_state );' ), 'frozen products are marked and re-requested (nothing lost)' );
check( false !== strpos( $pw, 'Mobo_Core_Product_Sync::sync_state_started_by_current_build( $state )' ), 'incomplete-products sweep ignores runs of an older build' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
