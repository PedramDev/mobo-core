<?php
/**
 * Shared Source session reset after a credential change (found live with the
 * stateful Source double, 2026-11-22).
 *
 * Saving the Source username/password sets mobo_core_checkout_mobo_cookie_reset_pending.
 * The reset ran "delete jar; if ( null !== Settings::get( jar, null ) ) fail" -
 * but Settings::get() replaces a null fallback with the registered default
 * (array()), so the check was always true: every purchase and cart validation
 * failed with mobo_core_shared_cart_cookie_reset_failed and the order was
 * deferred as cart_lock_busy until the age limit held it.
 *
 * Uses the real Mobo_Core_Settings with an in-memory option store.
 * Run: php tests-dev/cookie-reset-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['opts'] = array();
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['opts'][ $k ] ); return true; }
function wp_unslash( $v ) { return $v; }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function absint( $v ) { return abs( (int) $v ); }
function apply_filters( $t, $v ) { return $v; }

final class Mobo_Core_Connection_Context { public static function get_effective_connection_id() { return 1; } }
final class Mobo_Core_Problem_Report {
	public static $log = array();
	public static function record( $c, $a ) { self::$log[] = array( 'record', $c, $a ); return 'x'; }
	public static function resolve( $c, $k, $cid = 0 ) { self::$log[] = array( 'resolve', $c, (string) $k ); return 1; }
}
$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-settings.php';

$failures = 0; $checks = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $failures++; }
}

$K = 'mobo_core_checkout_mobo_cookie_jar';
check( array() === Mobo_Core_Settings::get( $K, null ), 'root cause: get( jar, null ) returns the registered default array(), never null' );

/* The reset block exactly as the validator runs it (extracted from the source). */
$src   = file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' );
$start = strpos( $src, "if ( '1' === (string) Mobo_Core_Settings::get( 'mobo_core_checkout_mobo_cookie_reset_pending', '0' ) ) {" );
$marker = "Mobo_Core_Problem_Report::resolve( 'source_cookie_reset_stuck', \$reset_conn );";
$end   = strpos( $src, $marker, $start );
$end   = false === $end ? false : strpos( $src, '}', $end + strlen( $marker ) ) + 1;
check( false !== $start && false !== $end, 'reset block found in the validator' );
$block = substr( $src, $start, $end - $start );
$block = str_replace( array( "Mobo_Core_Lock::release( 'shared_mobo_cart', \$this->active_mobo_cart_lock_token );", "\$this->active_mobo_cart_lock_token = '';" ), '', $block );
$block = str_replace( "return new WP_Error( 'mobo_core_shared_cart_cookie_reset_failed'", "return array( 'mobo_core_shared_cart_cookie_reset_failed'", $block );
$reset = eval( 'return function () { ' . $block . ' } return true; };' );

update_option( $K, array( 'userauth' => 'old-account-cookie' ) );
update_option( 'mobo_core_checkout_mobo_cookie_reset_pending', '1' );
$r = $reset();
check( true === $r, 'credential change: the old cookie is cleared and the reset completes (was: always "reset failed")' );
check( null === get_option( $K, null ) && false === get_option( 'mobo_core_checkout_mobo_cookie_reset_pending' ), '...jar gone, pending flag cleared, next purchase logs in fresh' );

update_option( 'mobo_core_checkout_mobo_cookie_reset_pending', '1' );
check( true === $reset(), 'reset with an already empty jar also completes' );

/* A delete that does not take effect must still fail closed. */
update_option( $K, array( 'userauth' => 'stuck' ) );
update_option( 'mobo_core_checkout_mobo_cookie_reset_pending', '1' );
$GLOBALS['opts_lock'] = true;
$reset_stuck = eval( 'return function () { ' . str_replace( "Mobo_Core_Settings::delete( 'mobo_core_checkout_mobo_cookie_jar' );", '', $block ) . ' } return true; };' );
$r = $reset_stuck();
check( is_array( $r ) && 'mobo_core_shared_cart_cookie_reset_failed' === $r[0], 'jar still holding a cookie after the delete -> fail closed (no cross-account session)' );

check( empty( Mobo_Core_Problem_Report::$log ) || 'record' !== Mobo_Core_Problem_Report::$log[ count( Mobo_Core_Problem_Report::$log ) - 1 ][0], 'a fresh failure is not reported yet (grace period)' );
$GLOBALS['opts']['mobo_core_checkout_mobo_cookie_reset_failing_since_1'] = time() - 1900;
$r = $reset_stuck();
$last = end( Mobo_Core_Problem_Report::$log );
check( is_array( $r ) && 'record' === $last[0] && 'source_cookie_reset_stuck' === $last[1] && 'connection' === $last[2]['object_type'] && 1 === $last[2]['object_id'] && $last[2]['data']['failingMinutes'] >= 30, 'failing for 30+ minutes -> source_cookie_reset_stuck reported (per Connection)' );
delete_option( $K );
$r = $reset();
$last = end( Mobo_Core_Problem_Report::$log );
check( true === $r && array( 'resolve', 'source_cookie_reset_stuck', '1' ) === $last && false === get_option( 'mobo_core_checkout_mobo_cookie_reset_failing_since_1' ), 'reset completes later -> problem resolved, failure clock cleared' );

/* Inherited from 10.33.67: the pending flag and the old account's cookie were left by the
 * previous release (10.33.67 itself completed resets correctly; its flag can still be pending
 * at upgrade time when no order ran after the credential change). */
$GLOBALS['opts'] = array( $K => array( 'userauth' => 'cookie-from-10.33.67', 'sdpre' => 'x' ), 'mobo_core_checkout_mobo_cookie_reset_pending' => '1' );
check( true === $reset() && null === get_option( $K, null ) && false === get_option( 'mobo_core_checkout_mobo_cookie_reset_pending' ), 'pending reset inherited from 10.33.67 completes on the first run' );

echo PHP_EOL . ( $failures ? "FAILED: $failures of $checks" : "ALL $checks CHECKS PASSED" ) . PHP_EOL;
exit( $failures ? 1 : 0 );
