<?php
/**
 * Converge-stale (ghaborg on 8bafefa: 521 post-upgrade convergence targets
 * instead of ~20): the convergence start must wait until the migration's
 * deferred release repairs - the residue finalizer that clears stale
 * pre-upgrade incomplete markers - are done, and must classify normalized
 * live state only (a decision scan recorded before is dropped).
 *
 * The real Mobo_Core_Migration::advance_post_upgrade_convergence() and
 * deferred_release_repairs_pending() are extracted and run against stubs.
 * Run: php tests-dev/converge-stale-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'MOBO_CORE_VERSION', '10.34.78' );
$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0;
function ok( $c, $l ) { if ( $c ) { $GLOBALS['t_pass']++; echo "  ok   - $l\n"; } else { $GLOBALS['t_fail']++; echo "  FAIL - $l\n"; } }
$GLOBALS['o'] = array();
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['o'] ) ? $GLOBALS['o'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['o'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['o'][ $k ] ); return true; }
function did_action( $a ) { return 1; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }

/* A store of 521 products carrying the 10.33.67 incomplete marker; custom
 * storage (post-migration truth) says only 21 are really incomplete. */
final class T_Store {
	public static $products = array();
	public static function seed() {
		self::$products = array();
		for ( $i = 1; $i <= 521; $i++ ) {
			self::$products[ 1000 + $i ] = array( 'legacyIncomplete' => true, 'mapIncomplete' => true, 'customIncomplete' => $i <= 21 );
		}
	}
	/* The residue finalizer: clears the stale markers of converged products. */
	public static function normalize() {
		foreach ( self::$products as $id => $p ) {
			if ( ! $p['customIncomplete'] ) {
				self::$products[ $id ]['mapIncomplete'] = false;
			}
		}
		delete_option( 'mobo_core_103353_convergence_residue_selfheal_pending' );
	}
}
final class Mobo_Core_Connection_Repository {
	public static function get_default_fresh() { return array( 'id' => 1 ); }
	public static function get_default() { return array( 'id' => 1 ); }
	public static function is_provisioned( $c ) { return true; }
}
final class Mobo_Core_Connection_Context {
	public static function run( $cid, $fn ) { return $fn(); }
}
final class Mobo_Core_Product_Sync {
	const CONVERGENCE_SCAN_START = 'conv';
	public static $starts = array(); public static $resets = 0;
	public static function reset_convergence_scan( $key ) { self::$resets++; }
	/* Classifies like Sync Health: a product is a target when its live markers say incomplete. */
	public function start_targeted_convergence_recovery( $source, $deadline ) {
		$targets = array();
		foreach ( T_Store::$products as $id => $p ) {
			if ( $p['mapIncomplete'] ) {
				$targets[] = $id;
			}
		}
		self::$starts[] = $targets;
		return array( 'success' => true, 'data' => array( 'targetCount' => count( $targets ) ) );
	}
}

$src = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-migration.php' );
$grab = static function ( $sig ) use ( $src ) {
	$a = strpos( $src, $sig );
	$b = strpos( $src, "\n\t}\n", $a );
	return false === $a ? '' : substr( $src, $a, $b - $a + 3 );
};
$advance  = $grab( 'public static function advance_post_upgrade_convergence(' );
$deferred = $grab( 'private static function deferred_release_repairs_pending(' );
ok( '' !== $advance && '' !== $deferred, 'extracted advance_post_upgrade_convergence() and deferred_release_repairs_pending()' );
eval( 'final class T_Migration {
	public static $retired = true;
	private static function terminal_retirements_physically_complete() { return self::$retired; }
	private static function revenue_ledger_backfill_due() { return false; }
	private static function current_version_backup_due() { return false; }
	' . $advance . '
	' . $deferred . '
}' );

echo "[1] stale pre-upgrade incomplete markers, residue finalizer still pending\n";
T_Store::seed();
$GLOBALS['o'] = array(
	'mobo_core_103473_post_upgrade_convergence_pending'   => '1',
	'mobo_core_db_version'                                 => '10.34.78',
	'mobo_core_103353_convergence_residue_selfheal_pending' => '1',
);
$r1 = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( 'awaiting-normalization' === $r1['status'] && array() === Mobo_Core_Product_Sync::$starts, 'stamped + retired, but the residue finalizer is pending: no start (awaiting-normalization)' );
ok( 1 === Mobo_Core_Product_Sync::$resets && 'awaiting-normalization' === get_option( 'mobo_core_103473_post_upgrade_convergence_deferred_reason' ), '  a decision scan recorded before is dropped (once), the reason is visible to Health/kick' );
T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( 1 === Mobo_Core_Product_Sync::$resets && array() === Mobo_Core_Product_Sync::$starts, '  further waits: no second reset, still no start' );
$GLOBALS['o']['mobo_core_103454_singleton_meta_dedupe_pending'] = '1';
T_Store::normalize();
$r2 = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( 'awaiting-normalization' === $r2['status'] && array() === Mobo_Core_Product_Sync::$starts, '  any other deferred release repair (singleton meta dedupe) also holds it' );
delete_option( 'mobo_core_103454_singleton_meta_dedupe_pending' );

echo "\n[2] after normalization: classified from live state\n";
$r3 = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
$targets = Mobo_Core_Product_Sync::$starts[0] ?? null;
ok( 'started' === $r3['status'] && is_array( $targets ) && 21 === count( $targets ), 'started once the migration is complete: 21 targets (the really incomplete ones), not 521' );
$stale_targets = array_values( array_filter( (array) $targets, static function ( $id ) { return ! T_Store::$products[ $id ]['customIncomplete']; } ) );
ok( array() === $stale_targets, '  0 targets among the 500 products whose custom storage says complete (stale legacy incomplete=1)' );
ok( false === get_option( 'mobo_core_103473_post_upgrade_convergence_pending', false ) && false === get_option( 'mobo_core_103473_post_upgrade_convergence_deferred_reason', false ), '  pending cleared, no deferred reason left' );

echo "\n[3] the existing gates still apply first\n";
Mobo_Core_Product_Sync::$starts = array();
$GLOBALS['o'] = array( 'mobo_core_103473_post_upgrade_convergence_pending' => '1', 'mobo_core_db_version' => '10.33.67' );
ok( 'waiting-for-stamp' === T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 )['status'], 'before the stamp: waiting-for-stamp' );
$GLOBALS['o']['mobo_core_db_version'] = '10.34.78';
T_Migration::$retired = false;
ok( 'waiting-for-runtime' === T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 )['status'] && array() === Mobo_Core_Product_Sync::$starts, 'stamped but terminal retirement not physically complete (legacy postmeta still readable): waiting-for-runtime' );
T_Migration::$retired = true;

echo "\n" . $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed (PHP " . PHP_VERSION . ")\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
