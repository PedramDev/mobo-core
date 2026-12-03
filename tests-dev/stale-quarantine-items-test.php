<?php
/**
 * 10.34.82: the problem sweep resolves migration_object_quarantined items whose
 * object is no longer marked (seen on the test store: 9 of 50 left open after
 * every mark was released). A row is resolved only when two sweeps at least
 * SWEEP_INTERVAL apart saw it stale, and by its row id (any connection, 0 too).
 *
 * Run: php tests-dev/stale-quarantine-items-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;
function check( $label, $ok ) {
	if ( $ok ) { $GLOBALS['__pass']++; echo "  ok   - $label\n"; } else { $GLOBALS['__fail']++; echo "  FAIL - $label\n"; }
}
function absint( $v ) { return abs( (int) $v ); }
$GLOBALS['opts'] = array();
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['opts'][ $k ] ); $GLOBALS['calls'][] = 'delete'; return true; }

$GLOBALS['calls'] = array();

final class Mobo_Core_Problem_Report {
	public static $open = array();
	public static $resolved = array();
	public static function open_items( $limit = 100 ) { $GLOBALS['calls'][] = 'rows'; return self::$open; }
	public static function resolve_ids( $code, $ids ) { self::$resolved[] = array( $code, array_values( $ids ) ); return count( $ids ); }
}
final class Mobo_Core_Migration_Quarantine {
	public static $marked = array();
	public static $fail = false;
	public static function marked_ids_fresh() { $GLOBALS['calls'][] = 'marks'; return self::$fail ? null : self::$marked; }
}

require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-problem-wiring.php';
$W   = 'Mobo_Core_Problem_Wiring';
$OPT = $W::STALE_QUARANTINE_OPTION;
$step = new ReflectionMethod( $W, 'sweep_stale_quarantine_items' );
$step->setAccessible( true );
function rid( $n ) { return str_pad( dechex( $n ), 40, 'a', STR_PAD_LEFT ); }
function item( $code, $oid, $n, $cid = 1 ) { return array( 'id' => rid( $n ), 'code' => $code, 'objectId' => (string) $oid, 'connectionId' => $cid ); }
function reset_state() {
	$GLOBALS['calls'] = array();
	$GLOBALS['opts'] = array();
	Mobo_Core_Problem_Report::$open = array();
	Mobo_Core_Problem_Report::$resolved = array();
	Mobo_Core_Migration_Quarantine::$marked = array();
	Mobo_Core_Migration_Quarantine::$fail = false;
}

echo "[1] pure helpers\n";
$items = array(
	item( 'migration_object_quarantined', 7007, 1 ),
	item( 'migration_object_quarantined', 9135, 2 ),
	item( 'migration_object_quarantined', 8888, 3, 0 ),
	item( 'data_health_unrepaired', 'site', 4 ),
	item( 'product_sync_incomplete', 7007, 5 ),
	item( 'migration_object_quarantined', 0, 6 ),
	array( 'code' => 'migration_object_quarantined', 'objectId' => '7365' ),
	'not-an-array',
);
$stale = $W::stale_quarantine_row_ids( $items, array( 9135 => true ) );
check( 'unmarked objects are stale (connection 0 included), by row id', array( rid( 1 ), rid( 3 ) ) === $stale );
check( 'other codes, object id 0 and rows without id are ignored', 2 === count( $stale ) );

$now = 1000000;
list( $c, $n ) = $W::confirm_stale_rows( array( 'a', 'b', 'c' ), array( 'a' => $now - 600, 'b' => $now - 599, 'x' => $now - 9999 ), $now, 600 );
check( 'confirmed only when first seen at least min_age ago', array( 'a' ) === $c );
check( 'a younger candidate is kept with its first sighting', $n === array( 'b' => $now - 599, 'c' => $now ) );
check( 'a candidate no longer stale is dropped', ! isset( $n['x'] ) );
list( $c2, $n2 ) = $W::confirm_stale_rows( array( 'a' ), array( 'a' => $now + 50 ), $now, 600 );
check( 'a first sighting in the future (clock change) restarts the wait', array() === $c2 && array( 'a' => $now ) === $n2 );

echo "[2] sweep step\n";
reset_state();
Mobo_Core_Problem_Report::$open = array( item( 'migration_object_quarantined', 7007, 1 ), item( 'migration_object_quarantined', 9135, 2 ) );
Mobo_Core_Migration_Quarantine::$marked = array( 9135 => true );
$step->invoke( null );
check( 'first sweep resolves nothing, only remembers the stale row', array() === Mobo_Core_Problem_Report::$resolved && array( rid( 1 ) ) === array_keys( $GLOBALS['opts'][ $OPT ] ) );
check( 'rows are read before the marks', array( 'rows', 'marks' ) === $GLOBALS['calls'] );
$step->invoke( null );
check( 'an immediate second sweep (forced) still resolves nothing', array() === Mobo_Core_Problem_Report::$resolved );
$GLOBALS['opts'][ $OPT ][ rid( 1 ) ] = time() - 601;
$step->invoke( null );
check( 'a sweep 10+ min later resolves the stale row by id', array( array( 'migration_object_quarantined', array( rid( 1 ) ) ) ) === Mobo_Core_Problem_Report::$resolved );
check( 'the marked object is never resolved', false === strpos( json_encode( Mobo_Core_Problem_Report::$resolved ), rid( 2 ) ) );

reset_state();
Mobo_Core_Problem_Report::$open = array( item( 'migration_object_quarantined', 7007, 1 ) );
$GLOBALS['opts'][ $OPT ] = array( rid( 1 ) => time() - 700 );
Mobo_Core_Migration_Quarantine::$marked = array( 7007 => true );
$step->invoke( null );
check( 'object marked again before confirmation: not resolved and candidate dropped', array() === Mobo_Core_Problem_Report::$resolved && ! isset( $GLOBALS['opts'][ $OPT ] ) );

reset_state();
Mobo_Core_Problem_Report::$open = array( item( 'migration_object_quarantined', 7007, 1 ) );
$GLOBALS['opts'][ $OPT ] = array( rid( 1 ) => time() - 700 );
Mobo_Core_Migration_Quarantine::$fail = true;
$step->invoke( null );
check( 'marks read failed: nothing resolved, candidates kept', array() === Mobo_Core_Problem_Report::$resolved && isset( $GLOBALS['opts'][ $OPT ][ rid( 1 ) ] ) );

reset_state();
Mobo_Core_Problem_Report::$open = array( item( 'data_health_unrepaired', 'site', 4 ) );
$step->invoke( null );
check( 'no open quarantine item and no candidates: marks not read, no option write', array( 'rows' ) === $GLOBALS['calls'] && array() === $GLOBALS['opts'] );
$GLOBALS['opts'][ $OPT ] = array( rid( 1 ) => 1 );
$step->invoke( null );
check( 'no open quarantine item: old candidates are cleared', ! isset( $GLOBALS['opts'][ $OPT ] ) );

echo "[3] wiring\n";
$src = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-problem-wiring.php' );
check( 'the step runs in the throttled sweep', false !== strpos( $src, "'sweep_site_conditions', 'sweep_stale_quarantine_items'," ) );
$q = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-migration-quarantine.php' );
check( 'marked_ids_fresh drops the caches and returns null on a failed read', 1 === preg_match( '/function marked_ids_fresh\(\) \{\s*self::forget_cached_marks\(\);\s*\$items = self::all\(\);\s*if \( self::\$read_failed \|\| self::\$read_partial \) \{ return null; \}/', $q ) );
check( 'mark() saves the mark before it records the item', strpos( $q, 'if ( ! self::persist_items( $items ) ) { return false; }' ) < strpos( $q, 'Mobo_Core_Problem_Wiring::quarantine_marked(' ) );

echo "\n" . $GLOBALS['__pass'] . ' passed, ' . $GLOBALS['__fail'] . " failed\n";
exit( $GLOBALS['__fail'] > 0 ? 1 : 0 );
