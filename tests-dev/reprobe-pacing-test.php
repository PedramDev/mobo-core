<?php
/**
 * 10.34.81: behaviour of Mobo_Core_Migration_Quarantine::run_reprobe_batch()
 * (deadline cut, failing probe, concurrent release, released parent frees its
 * variations, next-pass interval, problem/failure cleanup on release).
 *
 * Run: php tests-dev/reprobe-pacing-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'MOBO_CORE_VERSION', '10.34.81' );

$GLOBALS['__options'] = array();
$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;
function check( $label, $ok ) {
	if ( $ok ) { $GLOBALS['__pass']++; echo "  ok   - $label\n"; } else { $GLOBALS['__fail']++; echo "  FAIL - $label\n"; }
}
final class Rp_WPDB { public $last_error = ''; }
$GLOBALS['wpdb'] = new Rp_WPDB();
$GLOBALS['__fail_read'] = false;
function get_option( $name, $default = false ) {
	if ( $GLOBALS['__fail_read'] && 0 === strpos( $name, 'mobo_core_migration_quarantine_v1' ) ) { $GLOBALS['wpdb']->last_error = 'simulated read error'; return $default; }
	return array_key_exists( $name, $GLOBALS['__options'] ) ? $GLOBALS['__options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) { $GLOBALS['__options'][ $name ] = $value; return true; }
function delete_option( $name ) { unset( $GLOBALS['__options'][ $name ] ); return true; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t]+/', ' ', strip_tags( (string) $v ) ) ); }
function wp_cache_delete( $k, $g = '' ) { $GLOBALS['__cache_deleted'][] = $k; return true; }
function get_post_type( $id ) { return false; }
function wp_get_post_parent_id( $id ) { return 0; }

/* Scripted probes: post_id => clear|keep|error|throw; 'hook' runs before a given post is probed. */
$GLOBALS['__probe'] = array();
$GLOBALS['__probe_sleep_us'] = 0;
$GLOBALS['__probe_hook'] = array();
$GLOBALS['__probed'] = array();
final class Mobo_Core_Storage_Identity_Meta_Retirement {
	public static function is_fenced() { return true; }
	public static function reprobe_quarantined_object( $post_id ) {
		$GLOBALS['__probed'][] = $post_id;
		if ( isset( $GLOBALS['__probe_hook'][ $post_id ] ) ) { call_user_func( $GLOBALS['__probe_hook'][ $post_id ] ); }
		if ( $GLOBALS['__probe_sleep_us'] > 0 ) { usleep( $GLOBALS['__probe_sleep_us'] ); }
		$o = $GLOBALS['__probe'][ $post_id ] ?? 'keep';
		if ( 'throw' === $o ) { throw new RuntimeException( 'probe failed' ); }
		return $o;
	}
}
final class Mobo_Core_Storage_Operational_Meta_Retirement {
	public static function is_fenced() { return true; }
	public static function reprobe_quarantined_object( $post_id ) { return 'clear'; }
}
final class Mobo_Core_Problem_Wiring {
	public static function quarantine_released( $post_id ) { $GLOBALS['__resolved'][] = $post_id; }
}

require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-migration-quarantine.php';
$Q = 'Mobo_Core_Migration_Quarantine';

function rp_reset( $items ) {
	$GLOBALS['__options'] = array( 'mobo_core_db_version' => MOBO_CORE_VERSION, Mobo_Core_Migration_Quarantine::OPTION => $items );
	$GLOBALS['__probe'] = array();
	$GLOBALS['__probe_sleep_us'] = 0;
	$GLOBALS['__probe_hook'] = array();
	$GLOBALS['__probed'] = array();
	$GLOBALS['__resolved'] = array();
	Mobo_Core_Migration_Quarantine::reset_request_cache();
}
function rp_marks() { return get_option( Mobo_Core_Migration_Quarantine::OPTION, array() ); }
function rp_next_in() { return absint( get_option( Mobo_Core_Migration_Quarantine::REPROBE_OPTION, 0 ) ) - time(); }
function rp_product( $probe_at = 0 ) { return array( 'w' => 'identity', 'r' => 'x', 't' => 'product', 'parent' => 0, 'at' => 1, 'probes' => 0, 'probeAt' => $probe_at, 'probe' => '' ); }
function rp_variation( $parent, $probe_at = 0 ) { return array( 'w' => 'identity', 'r' => 'parent_quarantined', 't' => 'product_variation', 'parent' => $parent, 'at' => 1, 'probes' => 0, 'probeAt' => $probe_at, 'probe' => '' ); }

echo "\n[1] released parent frees its variations; problem rows and failure counters are cleared\n";
rp_reset( array( 10 => rp_product(), 11 => rp_product(), 20 => rp_variation( 10 ), 21 => rp_variation( 10 ), 30 => rp_variation( 11 ) ) );
$GLOBALS['__options'][ $Q::FAILURES_OPTION ] = array( 10 => array( 'n' => 2 ) );
$GLOBALS['__probe'] = array( 10 => 'clear', 11 => 'keep', 20 => 'keep', 21 => 'keep', 30 => 'keep' );
$r = $Q::run_reprobe_batch( 100 );
$m = rp_marks();
check( 'parent 10 released', ! isset( $m[10] ) && 1 === $r['released'] );
check( 'parents were probed before the waiting variations', 10 === $GLOBALS['__probed'][0] && 11 === $GLOBALS['__probed'][1] );
check( 'variations of the released parent are reset to probeAt 0', 0 === $m[20]['probeAt'] && 0 === $m[21]['probeAt'] );
check( 'variation of the kept parent keeps its probe time', $m[30]['probeAt'] > 0 );
check( 'kept parent recorded as probed', $m[11]['probeAt'] > 0 && 1 === $m[11]['probes'] && 'keep' === $m[11]['probe'] );
check( 'problem row resolved for the released object', array( 10 ) === $GLOBALS['__resolved'] );
check( 'failure counter of the released object cleared', ! isset( get_option( $Q::FAILURES_OPTION, array() )[10] ) );
check( 'freed variations -> next pass in the drain interval', abs( rp_next_in() - $Q::REPROBE_DRAIN_INTERVAL ) <= 2 );

echo "\n[2] objects that never release -> normal interval (no endless 5-minute passes)\n";
$items = array();
for ( $i = 1; $i <= 300; $i++ ) { $items[ $i ] = rp_product( 1 ); }
rp_reset( $items );
$r = $Q::run_reprobe_batch( 100 );
check( 'pass examined 100, released none', 100 === $r['examined'] && 0 === $r['released'] );
check( 'next pass in the normal interval although 200 were not probed this pass', abs( rp_next_in() - $Q::REPROBE_INTERVAL ) <= 2 );
$items = array();
for ( $i = 1; $i <= 300; $i++ ) { $items[ $i ] = rp_product( 0 ); }
rp_reset( $items );
$Q::run_reprobe_batch( 100 );
check( 'never-probed backlog left -> drain interval', abs( rp_next_in() - $Q::REPROBE_DRAIN_INTERVAL ) <= 2 );
rp_reset( $items );
for ( $pass = 0; $pass < 3; $pass++ ) { $Q::reset_request_cache(); $Q::run_reprobe_batch( 100 ); }
check( 'after three passes every object was probed once -> normal interval', abs( rp_next_in() - $Q::REPROBE_INTERVAL ) <= 2 && 300 === count( array_unique( $GLOBALS['__probed'] ) ) );

echo "\n[3] deadline: stops starting objects, skipped ones come first next pass\n";
$items = array();
for ( $i = 1; $i <= 50; $i++ ) { $items[ $i ] = rp_product( 0 ); }
rp_reset( $items );
$GLOBALS['__probe_sleep_us'] = 20000;
$r = $Q::run_reprobe_batch( 100, microtime( true ) + 0.05 );
$first = $GLOBALS['__probed'];
check( 'pass cut by the deadline (at least one, far fewer than 50)', $r['examined'] >= 1 && $r['examined'] < 20 );
$GLOBALS['__probed'] = array();
$GLOBALS['__probe_sleep_us'] = 0;
$Q::reset_request_cache();
$Q::run_reprobe_batch( 5 );
check( 'next pass starts with objects the cut skipped', array() === array_intersect( $GLOBALS['__probed'], $first ) );
rp_reset( array( 1 => rp_product( 0 ) ) );
$r = $Q::run_reprobe_batch( 100, microtime( true ) - 10 );
check( 'deadline already passed: one object still runs', 1 === $r['examined'] );

echo "\n[4] a probe that throws does not drop the pass\n";
rp_reset( array( 1 => rp_product(), 2 => rp_product(), 3 => rp_product() ) );
$GLOBALS['__probe'] = array( 1 => 'clear', 2 => 'throw', 3 => 'clear' );
$r = $Q::run_reprobe_batch( 100 );
$m = rp_marks();
check( 'others released and saved', ! isset( $m[1] ) && ! isset( $m[3] ) && 2 === $r['released'] );
check( 'throwing object stays marked as error', isset( $m[2] ) && 'error' === $m[2]['probe'] && 1 === $r['errors'] );

echo "\n[5] a release made elsewhere during the pass is not undone\n";
rp_reset( array( 1 => rp_product(), 2 => rp_product(), 3 => rp_product() ) );
$GLOBALS['__probe_hook'] = array(
	1 => static function () {
		/* Another request (sale guard / Repair) releases object 3 while this pass runs. */
		$marks = $GLOBALS['__options'][ Mobo_Core_Migration_Quarantine::OPTION ];
		unset( $marks[3] );
		$GLOBALS['__options'][ Mobo_Core_Migration_Quarantine::OPTION ] = $marks;
	},
);
$Q::run_reprobe_batch( 100 );
$m = rp_marks();
check( 'object 3 stays released', ! isset( $m[3] ) );
check( 'objects probed in the pass are still saved', isset( $m[1], $m[2] ) && $m[1]['probeAt'] > 0 && $m[2]['probeAt'] > 0 );
check( 'the per-option WordPress cache was dropped before the re-read', in_array( $Q::OPTION, $GLOBALS['__cache_deleted'] ?? array(), true ) );

echo "\n[6] the re-read before saving fails: nothing is saved, next pass soon\n";
rp_reset( array( 1 => rp_product(), 2 => rp_product() ) );
$GLOBALS['__probe'] = array( 1 => 'clear', 2 => 'keep' );
$GLOBALS['__probe_hook'] = array( 2 => static function () { $GLOBALS['__fail_read'] = true; } );
$r = $Q::run_reprobe_batch( 100 );
$GLOBALS['__fail_read'] = false;
$m = rp_marks();
check( 'marks left exactly as they were (released object stays marked, the safe side)', isset( $m[1], $m[2] ) && 0 === $m[2]['probeAt'] );
check( 'failure reported', $r['errors'] >= 1 );
check( 'no problem row resolved, nothing persisted as released', array() === $GLOBALS['__resolved'] );
check( 'next pass in the drain interval', abs( rp_next_in() - $Q::REPROBE_DRAIN_INTERVAL ) <= 2 );

echo "\n" . $GLOBALS['__pass'] . ' passed, ' . $GLOBALS['__fail'] . " failed\n";
exit( $GLOBALS['__fail'] > 0 ? 1 : 0 );
