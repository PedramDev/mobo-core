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
$start = strpos( $src, 'public static function inherited_run_should_expire' );
$end   = strpos( $src, "\n\t}\n", $start );
eval( 'class T_PS { ' . substr( $src, $start, $end - $start ) . "\n\t}\n}" );

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$V = '10.34.77';

check( T_PS::inherited_run_should_expire( array( 'status' => 'running', 'repairMode' => true, 'startedPluginVersion' => '10.33.67' ), $V, $V ), 'frozen 10.33.67 Repair expires after the stamp' );
check( T_PS::inherited_run_should_expire( array( 'status' => 'running' ), $V, $V ), 'a run without startedPluginVersion (pre-stamp builds) expires' );
check( T_PS::inherited_run_should_expire( array( 'status' => 'waiting_for_portal', 'startedPluginVersion' => '10.33.67' ), $V, $V ), 'waiting_for_portal inherited run expires' );
check( T_PS::inherited_run_should_expire( array( 'status' => 'needs_attention', 'startedPluginVersion' => '10.33.67' ), $V, $V ), 'needs_attention inherited run expires (it would block forever)' );
check( ! T_PS::inherited_run_should_expire( array( 'status' => 'running', 'startedPluginVersion' => '10.33.67' ), '10.33.67', $V ), 'not before this build\'s migration stamp' );
check( ! T_PS::inherited_run_should_expire( array( 'status' => 'running', 'startedPluginVersion' => $V ), $V, $V ), 'a run of this build continues' );
check( ! T_PS::inherited_run_should_expire( array( 'status' => 'done', 'startedPluginVersion' => '10.33.67' ), $V, $V ), 'finished runs are left alone' );
check( ! T_PS::inherited_run_should_expire( array( 'status' => 'cancelled' ), $V, $V ), 'cancelled runs are left alone' );
check( ! T_PS::inherited_run_should_expire( array(), $V, $V ), 'no state: nothing to expire' );

// Wiring.
$pw = (string) file_get_contents( $inc . 'class-mobo-core-problem-wiring.php' );
check( false !== strpos( $src, "self::inherited_run_should_expire( \$this->load_durable_sync_state(), (string) get_option( 'mobo_core_db_version', '' ), MOBO_CORE_VERSION )" ), 'runner pass checks the stamp' );
check( 2 === substr_count( $src, '$this->expire_inherited_run( $' ), 'runner pass and targeted convergence share one expiry' );
check( false !== strpos( $src, 'Mobo_Core_Problem_Wiring::inherited_run_frozen( $frozen, $error );' ) && false !== strpos( $src, "'inherited'            => true," ), 'expiry raises inherited_run_frozen and sync_run_stopped' );
check( false !== strpos( $src, '$this->preserve_inherited_run_products( $current_state );' ), 'frozen products are marked and re-requested (nothing lost)' );
check( false !== strpos( $pw, 'Mobo_Core_Product_Sync::sync_state_started_by_current_build( $state )' ), 'incomplete-products sweep ignores runs of an older build' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
