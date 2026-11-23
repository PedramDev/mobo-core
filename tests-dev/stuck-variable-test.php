<?php
/**
 * Stuck-variable detector: no false ERROR while variants arrive (resend), but
 * a permanently stuck product always surfaces (in-flight cap, fresh-only
 * signals, grace anchored to first sight); Connection-scoped indexed queries;
 * bounded refresh (slot claim, backoff, after the queue rounds); owner
 * Connection on problems; rotating window (unknown, not stuck).
 * Real Mobo_Core_Stuck_Variable_Detector, stubbed WordPress.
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

/* Fake catalog per Connection: candidates, map, events (guid => updated unix), behind rows (guid => updated unix). */
class T_WPDB {
	public $prefix = 'wp_'; public $last_error = ''; public $args = array(); public $sqls = array(); public $throw = false;
	public $cand = array(); public $map = array(); public $events = array(); public $behind = array();
	public function esc_like( $s ) { return $s; }
	public function prepare( $q, ...$a ) { if ( isset( $a[0] ) && is_array( $a[0] ) ) { $a = $a[0]; } $this->args = $a; return $q; }
	public function get_var( $q ) { return false !== strpos( $q, 'SHOW TABLES' ) ? 'wp_mobo_product_map' : null; }
	private function fresh( $set, $cid ) {
		$cutoff = strtotime( end( $this->args ) . ' UTC' ); $guids = array_slice( $this->args, 1, -1 ); $out = array();
		foreach ( $guids as $g ) { if ( isset( $set[ $cid ][ $g ] ) && $set[ $cid ][ $g ] >= $cutoff ) { $out[] = $g; } }
		return $out;
	}
	public function get_col( $q ) {
		$this->sqls[] = $q;
		if ( $this->throw && false !== strpos( $q, 'SELECT DISTINCT connection_id' ) ) { throw new RuntimeException( 'killed' ); }
		if ( false !== strpos( $q, 'SELECT DISTINCT connection_id' ) ) { return array_keys( $this->cand ); }
		if ( false !== strpos( $q, 'FROM wp_mobo_sync_events' ) ) { return $this->fresh( $this->events, (int) $this->args[0] ); }
		if ( false !== strpos( $q, 'FROM wp_mobo_products ' ) || false !== strpos( $q, 'FROM wp_mobo_variants ' ) ) { return $this->fresh( $this->behind, (int) $this->args[0] ); }
		return array();
	}
	public function get_results( $q, $o = null ) {
		$this->sqls[] = $q;
		if ( preg_match( '/m\.connection_id = (\d+) AND m\.wp_post_id/', $q, $m ) ) {
			$out = array(); foreach ( $this->cand[ (int) $m[1] ] ?? array() as $id ) { $out[] = array( 'ID' => $id, 'connection_id' => (int) $m[1] ); } return $out;
		}
		if ( false !== strpos( $q, 'SELECT wp_post_id, remote_guid FROM wp_mobo_product_map WHERE connection_id = %d' ) ) {
			$cid = (int) $this->args[0]; $out = array();
			foreach ( array_slice( $this->args, 1 ) as $id ) { if ( isset( $this->map[ $cid ][ $id ] ) ) { $out[] = array( 'wp_post_id' => $id, 'remote_guid' => $this->map[ $cid ][ $id ] ); } }
			return $out;
		}
		return array();
	}
}
$wpdb = new T_WPDB(); $GLOBALS['wpdb'] = $wpdb;
final class Mobo_Core_Sync_Event_Store { public static function table_name() { return 'wp_mobo_sync_events'; } }
final class Mobo_Core_Product_State_Repository { public static function table_name() { return 'wp_mobo_products'; } }
final class Mobo_Core_Variant_State_Repository { public static function table_name() { return 'wp_mobo_variants'; } }
final class Mobo_Core_Revision_Recovery { public static $req = array(); public static function requests() { return self::$req; } }
final class Mobo_Core_Problem_Report {
	public static $open = array(); public static $recorded = array(); public static $resolved = array();
	public static function open_items( $n ) { return self::$open; }
	public static function record( $code, $args ) { self::$recorded[ $args['object_id'] ] = array( $args['severity'], $args['connection_id'] ?? null ); return 'x'; }
	public static function resolve( $code, $key, $cid = 0 ) { self::$resolved[] = (int) $key; return 1; }
}
require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-stuck-variable-detector.php';
$D = 'Mobo_Core_Stuck_Variable_Detector';
$now = time();
function reset_all() { global $wpdb; $GLOBALS['o'] = array(); $GLOBALS['tr'] = array(); $wpdb->cand = $wpdb->map = $wpdb->events = $wpdb->behind = array(); $wpdb->throw = false; Mobo_Core_Problem_Report::$open = Mobo_Core_Problem_Report::$recorded = Mobo_Core_Problem_Report::$resolved = array(); Mobo_Core_Revision_Recovery::$req = array(); }

echo "[1] classification (grace anchored to first sight, in-flight cap)\n";
ok( 'in_flight' === $D::classify( array( 'firstSeen' => $now, 'pendingEvents' => true ), $now ), 'fresh pending variant event -> in flight' );
ok( 'grace' === $D::classify( array( 'firstSeen' => $now - 600 ), $now ), 'first seen 10 min ago, nothing in flight -> grace (warn)' );
ok( 'recovering' === $D::classify( array( 'firstSeen' => $now - 2400, 'snapshotRequested' => true ), $now ), 'past the grace with a snapshot request -> recovering (warn)' );
ok( 'stuck' === $D::classify( array( 'firstSeen' => $now - 2400 ), $now ), 'past the grace, nothing in flight -> stuck (error)' );
ok( 'in_flight' === $D::classify( array( 'firstSeen' => $now - 3600, 'revisionBehind' => true ), $now ), 'within grace + cap, fresh revision lag -> still in flight' );
ok( 'stuck' === $D::classify( array( 'firstSeen' => $now - 9000, 'revisionBehind' => true, 'pendingEvents' => true, 'snapshotRequested' => true ), $now ), 'past grace + 2 h cap: stuck WHATEVER the signals (permanent apply failure / stuck event / re-asked snapshot)' );
ok( '' === $D::severity_for( 'in_flight' ) && 'warn' === $D::severity_for( 'grace' ) && 'warn' === $D::severity_for( 'recovering' ) && 'error' === $D::severity_for( 'stuck' ) && '' === $D::severity_for( 'unknown' ), 'severity: none / warn / warn / error / none' );

echo "\n[2] a permanently failing product surfaces; a busy delta stream cannot keep it silent\n";
reset_all();
$wpdb->cand   = array( 1 => array( 21, 22 ) );
$wpdb->map    = array( 1 => array( 21 => 'g21', 22 => 'g22' ) );
$wpdb->behind = array( 1 => array( 'g21' => $now ) );       /* apply keeps failing, deltas keep touching the row */
$r = $D::classify_rows( $D::find_rows( 1000 ), $now );
ok( 'in_flight' === $r['classes'][21] && 'grace' === $r['classes'][22], 'first refresh: in flight / grace' );
ok( isset( $GLOBALS['o'][ $D::FIRST_SEEN_OPTION ]['1:21'] ) && $now === $GLOBALS['o'][ $D::FIRST_SEEN_OPTION ]['1:21'], 'firstSeen persisted per Connection:product' );
$later = $now + 9100;                                         /* 2.5 h later, the stream still renews the row */
$wpdb->behind = array( 1 => array( 'g21' => $later ) );
$r = $D::classify_rows( $D::find_rows( 1000 ), $later );
ok( 'stuck' === $r['classes'][21], 'after the in-flight cap the permanently failing product is stuck although its row is fresh' );
ok( $now === $GLOBALS['o'][ $D::FIRST_SEEN_OPTION ]['1:21'], '  firstSeen is not renewed by deltas' );
/* Stale signals do not count: a revision lag untouched for longer than the grace. */
reset_all();
$wpdb->cand = array( 1 => array( 31 ) ); $wpdb->map = array( 1 => array( 31 => 'g31' ) );
$wpdb->behind = array( 1 => array( 'g31' => $now - 2400 ) ); $wpdb->events = array( 1 => array( 'g31' => $now - 2400 ) );
$GLOBALS['o'][ $D::FIRST_SEEN_OPTION ] = array( '1:31' => $now - 2400 );
$r = $D::classify_rows( $D::find_rows( 1000 ), $now );
ok( 'stuck' === $r['classes'][31], 'an event/revision lag not touched within the grace is not "in flight"' );
$prune = $GLOBALS['o'][ $D::FIRST_SEEN_OPTION ];
ok( array( '1:31' ) === array_keys( $prune ), 'firstSeen map pruned to the current candidates' );

echo "\n[3] Connection-scoped, indexed queries; owner Connection on problems\n";
reset_all();
$wpdb->cand = array( 1 => array( 41 ), 2 => array( 42 ) );
$wpdb->map  = array( 1 => array( 41 => 'g41' ), 2 => array( 42 => 'g42' ) );
$GLOBALS['o'][ $D::FIRST_SEEN_OPTION ] = array( '1:41' => $now - 9000, '2:42' => $now - 9000 );
$wpdb->sqls = array();
$D::refresh();
$sql = $D::sql( 'wp_', 100, 2 );
ok( false !== strpos( $sql, 'm.connection_id = 2 AND m.wp_post_id = p.ID' ) && false !== strpos( $sql, 'vm.connection_id = m.connection_id AND vm.parent_remote_guid = m.remote_guid' ), 'candidate SQL: map join and variation evidence scoped by connection_id (index lookups)' );
$all = implode( "\n", $wpdb->sqls );
ok( false !== strpos( $all, "FROM wp_mobo_sync_events WHERE connection_id = %d AND event_type IN ('ProductUpdated','UpdateVariant')" ) && false !== strpos( $all, 'FROM wp_mobo_products WHERE connection_id = %d' ) && false !== strpos( $all, 'FROM wp_mobo_variants WHERE connection_id = %d' ) && false !== strpos( $all, 'FROM wp_mobo_product_map WHERE connection_id = %d' ), 'signal queries all lead with connection_id' );
ok( false !== strpos( $all, "sync_status <> 'failed' AND updated_at >= %s" ) && false !== strpos( $all, "status IN ('pending','processing') AND updated_at >= %s" ), 'only fresh, non-failed signals count' );
ok( array( 'error', 1 ) === ( Mobo_Core_Problem_Report::$recorded[41] ?? null ) && array( 'error', 2 ) === ( Mobo_Core_Problem_Report::$recorded[42] ?? null ), 'problems recorded under the owning Connection (1 and 2)' );

echo "\n[4] rotating window: candidates beyond 200 are unknown, not stuck\n";
reset_all();
$ids = range( 1001, 1250 );
$wpdb->cand = array( 1 => $ids ); $wpdb->map = array( 1 => array_combine( $ids, array_map( static function ( $i ) { return 'g' . $i; }, $ids ) ) );
Mobo_Core_Problem_Report::$open = array( array( 'code' => 'product_variable_stuck_simple', 'objectId' => 1240, 'connectionId' => 1 ) );
$v = $D::refresh();
ok( 200 === ( $v['count'] + $v['inFlight'] ) && 50 === $v['unknown'], 'first refresh classifies 200, 50 are unknown (not counted as stuck)' );
ok( ! in_array( 1240, Mobo_Core_Problem_Report::$resolved, true ), 'an open problem of a not-yet-classified candidate is kept' );
ok( 1200 === $GLOBALS['o'][ $D::CURSOR_OPTION ], 'cursor after the window' );
$w2 = $D::window( $ids, 1200 );
ok( 1201 === $w2[0] && 200 === count( $w2 ) && in_array( 1250, $w2, true ) && in_array( 1001, $w2, true ), 'next refresh: the remaining 50 first, then wrap' );

echo "\n[5] bounded refresh: slot claimed first, back-off after a slow or killed run\n";
ok( 300 === $D::refresh_interval_for( 0.4 ) && 1800 === $D::refresh_interval_for( 4.0 ), 'interval 5 min, 30 min after a refresh slower than 3 s' );
reset_all();
$wpdb->throw = true;
$t = time();
try { $D::refresh(); } catch ( RuntimeException $e ) { unset( $e ); }
ok( absint( $GLOBALS['o'][ $D::REFRESH_OPTION ] ?? 0 ) >= $t && (float) ( $GLOBALS['o'][ $D::DURATION_OPTION ] ?? 0 ) > $D::SLOW_REFRESH_SECONDS, 'a killed refresh already claimed its slot and recorded a provisional slow duration' );
ok( false === $D::maybe_refresh_from_runner( $t + 600 ), '  so the next tick does not repeat it (back-off 30 min, no pile-up)' );
$wpdb->throw = false;
$cron = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-cron-runner.php' );
$a = strpos( $cron, 'Mobo_Core_Stuck_Variable_Detector::maybe_refresh_from_runner()' );
ok( false !== $a && $a > strpos( $cron, "while ( \$rounds < absint( \$config['maxRounds'] ) )" ) && $a < strpos( $cron, '* Health/read-cache refresh is owned by the same deterministic real cron as' ), 'the runner refreshes it AFTER the webhook/queue rounds, before the tail Health refresh' );
ok( false !== strpos( substr( $cron, $a - 600, 600 ), "has_time_remaining( \$deadline, (float) \$config['safetyMarginSeconds'] + 2.0 )" ), '  bounded by the slice deadline' );

echo "\n[6] category shrink guard message\n";
$ps = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-product-sync.php' );
preg_match( '/(public static function category_snapshot_message.*?\n\t}\n)/s', $ps, $m );
eval( 'final class T_PS { ' . $m[1] . ' }' );
$held = T_PS::category_snapshot_message( array( 'held' => true, 'skipped' => 0, 'active' => 2 ), 'زمان موفقیت جلو نرفت.' );
ok( false !== strpos( $held, 'محافظ کاهش ناگهانی' ) && false !== strpos( $held, '2 مورد' ) && false === strpos( $held, 'ردیف نامعتبر' ), 'a held refresh names the shrink guard and why (no "0 invalid rows")' );
$bad = T_PS::category_snapshot_message( array( 'held' => false, 'skipped' => 3 ), 'x' );
ok( false !== strpos( $bad, '3 ردیف نامعتبر' ), 'a really incomplete snapshot still reports its invalid rows' );
ok( 2 === substr_count( $ps, 'self::category_snapshot_message( $category_result,' ), 'both category snapshot paths use it' );

echo "\n[7] E2E spec\n";
$spec = (string) file_get_contents( dirname( __DIR__ ) . '/tests/e2e/specs/orders.spec.ts' );
ok( false !== strpos( $spec, '.mobo-box-action[data-mobo-action="mobo_core_clear_mobo_order_log"] button[data-mobo-submit]' ) && false === strpos( $spec, 'form:has(input[name="action"][value="mobo_core_clear_mobo_order_log"])' ) && false !== strpos( $spec, "page.once('dialog', (dialog) => dialog.accept());" ), '"پاک کردن لاگ فنی" spec targets the current box action and accepts its confirm' );

echo "\n" . $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed (PHP " . PHP_VERSION . ")\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
