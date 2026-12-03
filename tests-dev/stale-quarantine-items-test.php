<?php
/**
 * 10.34.82: the problem sweep resolves migration_object_quarantined items whose
 * object is no longer marked (seen on the test store: 9 of 50 left open after
 * every mark was released).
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

$GLOBALS['calls'] = array();

final class Mobo_Core_Problem_Report {
	public static $open = array();
	public static $resolved = array();
	public static $throw_on = 0;
	public static function open_items( $limit = 100 ) { $GLOBALS['calls'][] = 'rows'; return self::$open; }
	public static function resolve( $code, $key, $cid = 0 ) {
		if ( self::$throw_on > 0 && (int) $key === self::$throw_on ) { throw new RuntimeException( 'db' ); }
		self::$resolved[] = array( $code, $key, $cid );
		return 1;
	}
}
final class Mobo_Core_Migration_Quarantine {
	public static $marked = array();
	public static $fail = false;
	public static function marked_ids_fresh() { $GLOBALS['calls'][] = 'marks'; return self::$fail ? null : self::$marked; }
}

require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-problem-wiring.php';
$W = 'Mobo_Core_Problem_Wiring';
$step = new ReflectionMethod( $W, 'sweep_stale_quarantine_items' );
$step->setAccessible( true );
function item( $code, $oid, $cid = 1 ) { return array( 'code' => $code, 'objectId' => (string) $oid, 'connectionId' => $cid ); }
function reset_state() {
	$GLOBALS['calls'] = array();
	Mobo_Core_Problem_Report::$open = array();
	Mobo_Core_Problem_Report::$resolved = array();
	Mobo_Core_Problem_Report::$throw_on = 0;
	Mobo_Core_Migration_Quarantine::$marked = array();
	Mobo_Core_Migration_Quarantine::$fail = false;
}

echo "[1] pure helper\n";
$items = array(
	item( 'migration_object_quarantined', 7007 ),
	item( 'migration_object_quarantined', 9135 ),
	item( 'migration_object_quarantined', 8888, 2 ),
	item( 'data_health_unrepaired', 'site' ),
	item( 'product_sync_incomplete', 7007 ),
	item( 'migration_object_quarantined', 0 ),
	'not-an-array',
);
$stale = $W::stale_quarantine_items( $items, array( 9135 => true ) );
check( 'unmarked objects are stale, with their own connection id', array( array( 7007, 1 ), array( 8888, 2 ) ) === $stale );
check( 'a still-marked object is not stale', ! in_array( array( 9135, 1 ), $stale, true ) );
check( 'other codes and object id 0 are ignored', 2 === count( $stale ) );
check( 'nothing marked: every quarantine item is stale', 3 === count( $W::stale_quarantine_items( $items, array() ) ) );

echo "[2] sweep step\n";
reset_state();
Mobo_Core_Problem_Report::$open = array( item( 'migration_object_quarantined', 7007 ), item( 'migration_object_quarantined', 9135 ), item( 'data_health_unrepaired', 'site' ) );
Mobo_Core_Migration_Quarantine::$marked = array( 9135 => true );
$step->invoke( null );
check( 'resolves only the unmarked object, scoped to its connection', array( array( 'migration_object_quarantined', '7007', 1 ) ) === Mobo_Core_Problem_Report::$resolved );
check( 'rows are read before the marks', array( 'rows', 'marks' ) === $GLOBALS['calls'] );

reset_state();
Mobo_Core_Problem_Report::$open = array( item( 'migration_object_quarantined', 7007 ) );
Mobo_Core_Migration_Quarantine::$fail = true;
$step->invoke( null );
check( 'marks read failed: nothing is resolved', array() === Mobo_Core_Problem_Report::$resolved );

reset_state();
Mobo_Core_Problem_Report::$open = array( item( 'data_health_unrepaired', 'site' ) );
$step->invoke( null );
check( 'no open quarantine item: the marks are not read', array( 'rows' ) === $GLOBALS['calls'] && array() === Mobo_Core_Problem_Report::$resolved );

reset_state();
Mobo_Core_Problem_Report::$open = array( item( 'migration_object_quarantined', 7007 ), item( 'migration_object_quarantined', 7365 ) );
Mobo_Core_Problem_Report::$throw_on = 7007;
$step->invoke( null );
check( 'one failing resolve does not stop the others', array( array( 'migration_object_quarantined', '7365', 1 ) ) === Mobo_Core_Problem_Report::$resolved );

echo "[3] wiring\n";
$src = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-problem-wiring.php' );
check( 'the step runs in the throttled sweep', false !== strpos( $src, "'sweep_site_conditions', 'sweep_stale_quarantine_items'," ) );
$q = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-migration-quarantine.php' );
check( 'marked_ids_fresh drops the caches and returns null on a failed read', 1 === preg_match( '/function marked_ids_fresh\(\) \{\s*self::forget_cached_marks\(\);\s*\$items = self::all\(\);\s*if \( self::\$read_failed \) \{ return null; \}/', $q ) );
check( 'mark() saves the mark before it records the item', strpos( $q, 'if ( ! self::persist_items( $items ) ) { return false; }' ) < strpos( $q, 'Mobo_Core_Problem_Wiring::quarantine_marked(' ) );

echo "\n" . $GLOBALS['__pass'] . ' passed, ' . $GLOBALS['__fail'] . " failed\n";
exit( $GLOBALS['__fail'] > 0 ? 1 : 0 );
