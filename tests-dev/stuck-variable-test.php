<?php
/**
 * Stuck-variable false alarm (staging retest): variable products whose variants
 * are still arriving after the post-upgrade resend must not be ERROR problems;
 * the detector refreshes on the cron path; the category shrink guard explains
 * a held refresh. Real Mobo_Core_Stuck_Variable_Detector, stubbed WordPress.
 * Run: php tests-dev/stuck-variable-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'ARRAY_A', 'ARRAY_A' );
$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0;
function ok( $c, $l ) { if ( $c ) { $GLOBALS['t_pass']++; echo "  ok   - $l\n"; } else { $GLOBALS['t_fail']++; echo "  FAIL - $l\n"; } }
$GLOBALS['o'] = array(); $GLOBALS['tr'] = array();
function absint( $v ) { return abs( (int) $v ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['o'] ) ? $GLOBALS['o'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['o'][ $k ] = $v; return true; }
function get_transient( $k ) { return $GLOBALS['tr'][ $k ] ?? false; }
function set_transient( $k, $v, $e = 0 ) { $GLOBALS['tr'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['tr'][ $k ] ); return true; }
function sanitize_text_field( $v ) { return trim( (string) $v ); }

/* Fake catalog: product map + event store + product/variant state rows. */
class T_WPDB {
	public $prefix = 'wp_'; public $last_error = ''; public $candidates = array(); public $map = array(); public $pending = array(); public $state = array();
	public function esc_like( $s ) { return $s; }
	public function prepare( $q, ...$a ) { if ( isset( $a[0] ) && is_array( $a[0] ) ) { $a = $a[0]; } $this->args = $a; return $q; }
	public $args = array();
	public function get_var( $q ) { return false !== strpos( $q, 'SHOW TABLES' ) ? 'wp_mobo_product_map' : null; }
	public function get_col( $q ) {
		if ( false !== strpos( $q, 'SELECT p.ID FROM' ) ) { return $this->candidates; }
		if ( false !== strpos( $q, 'SELECT DISTINCT entity_guid' ) ) { return array_values( array_intersect( $this->pending, $this->args ) ); }
		return array();
	}
	public function get_results( $q, $o = null ) {
		if ( false !== strpos( $q, 'FROM wp_mobo_product_map WHERE object_type' ) ) {
			$out = array(); foreach ( $this->args as $id ) { if ( isset( $this->map[ $id ] ) ) { $out[] = array( 'wp_post_id' => $id, 'remote_guid' => $this->map[ $id ], 'connection_id' => 1 ); } } return $out;
		}
		if ( false !== strpos( $q, 'FROM wp_mobo_products ' ) ) {
			$out = array(); foreach ( $this->args as $g ) { if ( isset( $this->state[ $g ] ) ) { $out[] = array( 'product_guid' => $g ) + $this->state[ $g ]; } } return $out;
		}
		return array();
	}
}
$wpdb = new T_WPDB(); $GLOBALS['wpdb'] = $wpdb;
final class Mobo_Core_Sync_Event_Store { public static function table_name() { return 'wp_mobo_sync_events'; } }
final class Mobo_Core_Product_State_Repository { public static function table_name() { return 'wp_mobo_products'; } }
final class Mobo_Core_Revision_Recovery { public static $req = array(); public static function requests() { return self::$req; } }
final class Mobo_Core_Problem_Report {
	public static $open = array(); public static $recorded = array(); public static $resolved = array();
	public static function open_items( $n ) { return self::$open; }
	public static function record( $code, $args ) { self::$recorded[ $args['object_id'] ] = $args['severity']; return 'x'; }
	public static function resolve( $code, $key, $cid = 0 ) { self::$resolved[] = (int) $key; return 1; }
}
require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-stuck-variable-detector.php';
$D = 'Mobo_Core_Stuck_Variable_Detector';
$now = 1800000000;

echo "[1] classification\n";
ok( 'in_flight' === $D::classify( array( 'pendingEvents' => true ), $now ), 'a pending variant event for the GUID -> in flight (not a problem)' );
ok( 'in_flight' === $D::classify( array( 'revisionBehind' => true ), $now ), 'revision convergence pending -> in flight' );
ok( 'grace' === $D::classify( array( 'lastReceivedAt' => $now - 600 ), $now ), 'last delivery 10 min ago -> within the 30 min grace' );
ok( 'recovering' === $D::classify( array( 'lastReceivedAt' => $now - 1900, 'snapshotRequested' => true ), $now ), 'past the grace but a full snapshot is requested -> recovering' );
ok( 'stuck' === $D::classify( array( 'lastReceivedAt' => $now - 1900 ), $now ), 'past the grace with nothing in flight -> stuck' );
ok( 'stuck' === $D::classify( array(), $now ), 'no signal at all -> stuck' );
ok( '' === $D::severity_for( 'in_flight' ) && 'warn' === $D::severity_for( 'grace' ) && 'warn' === $D::severity_for( 'recovering' ) && 'error' === $D::severity_for( 'stuck' ), 'severity: none / warn / warn / error' );

echo "\n[2] the post-upgrade resend case (17 products on 8082)\n";
$fresh = gmdate( 'Y-m-d H:i:s', time() - 120 );
$old   = gmdate( 'Y-m-d H:i:s', time() - 7200 );
$wpdb->candidates = array( 11, 12, 13, 14 );
$wpdb->map        = array( 11 => 'g11', 12 => 'g12', 13 => 'g13', 14 => 'g14' );
$wpdb->pending    = array( 'g11' );                                             /* variant event queued */
$wpdb->state      = array( 'g12' => array( 'behind' => 0, 'received' => $fresh ), /* variants just delivered */
	'g13' => array( 'behind' => 0, 'received' => $old ), 'g14' => array( 'behind' => 0, 'received' => $old ) );
Mobo_Core_Revision_Recovery::$req = array( 'g13' => array( 'at' => time() ) );   /* snapshot requested */
Mobo_Core_Problem_Report::$open = array( array( 'code' => 'product_variable_stuck_simple', 'objectId' => 11, 'connectionId' => 1 ) );
$classes = $D::classify_found( $wpdb->candidates );
ok( array( 11 => 'in_flight', 12 => 'grace', 13 => 'recovering', 14 => 'stuck' ) === $classes, 'signals read from the event store, state rows and snapshot requests' );
$D::report( $wpdb->candidates, $classes );
ok( in_array( 11, Mobo_Core_Problem_Report::$resolved, true ) && ! isset( Mobo_Core_Problem_Report::$recorded[11] ), 'in flight: an earlier error is resolved, nothing recorded' );
ok( 'warn' === ( Mobo_Core_Problem_Report::$recorded[12] ?? '' ) && 'warn' === ( Mobo_Core_Problem_Report::$recorded[13] ?? '' ), 'within the grace / recovering: warning (the Backend soak is not held)' );
ok( 'error' === ( Mobo_Core_Problem_Report::$recorded[14] ?? '' ), 'really stuck past the grace: error' );

echo "\n[3] refresh on the cron path\n";
$GLOBALS['o'] = array(); $GLOBALS['tr'] = array(); Mobo_Core_Problem_Report::$recorded = array();
ok( true === $D::maybe_refresh_from_runner( time() ), 'first runner slice refreshes' );
ok( false === $D::maybe_refresh_from_runner( time() + 60 ), 'not again within 5 minutes' );
ok( true === $D::maybe_refresh_from_runner( time() + 301 ), 'refreshes again after 5 minutes (a resolved problem clears within minutes)' );
$c = $D::cached();
ok( 1 === $c['count'] && array( 14 ) === $c['ids'], 'the admin notice counts only really stuck products (1), not in-flight ones' );
$cron = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-cron-runner.php' );
$a = strpos( $cron, "Mobo_Core_Stuck_Variable_Detector::maybe_refresh_from_runner()" );
ok( false !== $a && $a < strpos( $cron, '10.34.78: a stale or outdated Health snapshot is rebuilt FIRST.' ), 'the runner refreshes the detector before the Health snapshot (bounded: time + memory checks)' );

echo "\n[4] category shrink guard message\n";
$ps = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-product-sync.php' );
preg_match( '/(public static function category_snapshot_message.*?\n\t}\n)/s', $ps, $m );
eval( 'final class T_PS { ' . $m[1] . ' }' );
$held = T_PS::category_snapshot_message( array( 'held' => true, 'skipped' => 0, 'active' => 2 ), 'زمان موفقیت جلو نرفت.' );
ok( false !== strpos( $held, 'محافظ کاهش ناگهانی' ) && false !== strpos( $held, '2 مورد' ) && false === strpos( $held, 'ردیف نامعتبر' ), 'a held refresh names the shrink guard and why (no "0 invalid rows")' );
$bad = T_PS::category_snapshot_message( array( 'held' => false, 'skipped' => 3 ), 'x' );
ok( false !== strpos( $bad, '3 ردیف نامعتبر' ), 'a really incomplete snapshot still reports its invalid rows' );
ok( 2 === substr_count( $ps, 'self::category_snapshot_message( $category_result,' ), 'both category snapshot paths use it' );

echo "\n[5] E2E spec\n";
$spec = (string) file_get_contents( dirname( __DIR__ ) . '/tests/e2e/specs/orders.spec.ts' );
ok( false !== strpos( $spec, '.mobo-box-action[data-mobo-action="mobo_core_clear_mobo_order_log"] button[data-mobo-submit]' ) && false === strpos( $spec, 'form:has(input[name="action"][value="mobo_core_clear_mobo_order_log"])' ) && false !== strpos( $spec, "page.once('dialog', (dialog) => dialog.accept());" ), '"پاک کردن لاگ فنی" spec targets the current box action and accepts its confirm' );

echo "\n" . $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed (PHP " . PHP_VERSION . ")\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
