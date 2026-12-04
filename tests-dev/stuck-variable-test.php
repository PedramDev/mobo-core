<?php
/**
 * Stuck-variable detector: no false ERROR while variants arrive (resend), but
 * a permanently stuck product always surfaces (in-flight cap, fresh-only
 * signals, grace anchored to first sight); Connection-scoped indexed queries;
 * bounded refresh (slot claim, backoff, after the queue rounds); owner
 * Connection on problems; rotating window (unknown, not stuck).
 * Review 3: the cap counts active time only (paused while the queue drains
 * with the product's events in it, while it progresses, while its Connection
 * is disabled, over an outage gap); the detector runs before the rounds when
 * overdue; partial reports merge clocks instead of trimming them.
 * Review 4: the queue pause ends at a 12 h ceiling (an endlessly deferred
 * product surfaces); draining counts only claimed, non-superseded rows not
 * newer than the product's oldest waiting row; waitingForProduct rows do not
 * wait; outages come from runner heartbeat gaps (sparse cron is not one); the
 * pre-round refresh needs a fast last refresh.
 * Review 5: draining compares within the claim class (ProductUpdated first);
 * a stale (> 2 h) refresh runs before the rounds even when slow; an open
 * outage is counted once (countedUntil); the pre-selection keeps a cursor.
 * Real Mobo_Core_Stuck_Variable_Detector, stubbed WordPress.
 * Run: php tests-dev/stuck-variable-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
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
	public $cand = array(); public $map = array(); public $events = array(); public $behind = array(); public $applied = array(); public $done = array();
	public function esc_like( $s ) { return $s; }
	public function prepare( $q, ...$a ) { if ( isset( $a[0] ) && is_array( $a[0] ) ) { $a = $a[0]; } $this->args = $a; return $q; }
	public function get_var( $q ) {
		$this->sqls[] = $q;
		if ( false !== strpos( $q, 'SHOW TABLES' ) ) { return 'wp_mobo_product_map'; }
		return null;
	}
	public function get_row( $q, $o = null ) {
		$this->sqls[] = $q;
		if ( false !== strpos( $q, "status = 'done' AND updated_at >= %s AND try_count > 0" ) ) {
			$cid = (int) $this->args[0];
			if ( ! isset( $this->done[ $cid ] ) ) { return array( 'pu' => null, 'other' => null ); }
			$d = $this->done[ $cid ]; $at = is_array( $d ) ? $d[0] : $d;
			if ( $at < strtotime( $this->args[1] . ' UTC' ) ) { return array( 'pu' => null, 'other' => null ); }
			return array( 'pu' => is_array( $d ) && isset( $d[2] ) ? (string) $d[2] : null, 'other' => (string) ( is_array( $d ) ? $d[1] : 1 ) );
		}
		return null;
	}
	/* events: cid => guid => updated unix (waiting UpdateVariant, id 1000) or array( updated, error, id, waitingForProduct, type ) */
	private function ev_rows() {
		$cutoff = strtotime( $this->args[0] . ' UTC' ); $cid = (int) $this->args[1]; $out = array();
		foreach ( array_slice( $this->args, 2 ) as $g ) {
			if ( ! isset( $this->events[ $cid ][ $g ] ) ) { continue; }
			$e = $this->events[ $cid ][ $g ]; $u = is_array( $e ) ? $e[0] : $e; $err = is_array( $e ) && ! empty( $e[1] ); $eid = is_array( $e ) && isset( $e[2] ) ? $e[2] : 1000; $wfp = is_array( $e ) && ! empty( $e[3] ); $pu = is_array( $e ) && 'ProductUpdated' === ( $e[4] ?? '' );
			$w = ( $err || $wfp ) ? null : (string) $eid;
			$out[] = array( 'entity_guid' => $g, 'fresh' => $u >= $cutoff ? '1' : '0', 'oldest_pu' => $pu ? $w : null, 'oldest_other' => $pu ? null : $w );
		}
		return $out;
	}
	private function state_rows( $products ) {
		$cutoff = strtotime( $this->args[0] . ' UTC' ); $cid = (int) $this->args[1]; $out = array();
		foreach ( array_slice( $this->args, 2 ) as $g ) {
			$b = isset( $this->behind[ $cid ][ $g ] ) && $this->behind[ $cid ][ $g ] >= $cutoff;
			$a = $products && isset( $this->applied[ $cid ][ $g ] ) ? $this->applied[ $cid ][ $g ] : null;
			if ( $b || null !== $a ) { $out[] = array( 'product_guid' => $g, 'applied' => (string) (int) $a, 'behind' => $b ? '1' : '0' ); }
		}
		return $out;
	}
	public function get_col( $q ) {
		$this->sqls[] = $q;
		if ( $this->throw && false !== strpos( $q, 'SELECT DISTINCT connection_id' ) ) { throw new RuntimeException( 'killed' ); }
		if ( false !== strpos( $q, 'SELECT DISTINCT connection_id' ) ) { return array_keys( $this->cand ); }
		return array();
	}
	public function get_results( $q, $o = null ) {
		$this->sqls[] = $q;
		if ( preg_match( '/m\.connection_id = (\d+) AND m\.wp_post_id/', $q, $m ) ) {
			if ( false !== strpos( $q, 'p.ID > 0' ) ) { $out = array(); foreach ( $this->cand[ (int) $m[1] ] ?? array() as $id ) { $out[] = array( 'ID' => $id, 'connection_id' => (int) $m[1], 'remote_guid' => 'g' . $id, 'has_vm' => '1' ); } return $out; } return array(); /* page 2: nothing more */
		}
		if ( false !== strpos( $q, 'FROM wp_mobo_sync_events' ) && false !== strpos( $q, 'GROUP BY entity_guid' ) ) { return $this->ev_rows(); }
		if ( false !== strpos( $q, 'FROM wp_mobo_products ' ) ) { return $this->state_rows( true ); }
		if ( false !== strpos( $q, 'FROM wp_mobo_variants ' ) ) { return $this->state_rows( false ); }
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
final class Mobo_Core_Connection_Repository { public static $disabled = array(); public static function get_by_id( $id ) { return array( 'id' => $id, 'is_enabled' => isset( self::$disabled[ $id ] ) ? 0 : 1 ); } }
final class Mobo_Core_Revision_Recovery { public static $req = array(); public static function requests() { return self::$req; } }
final class Mobo_Core_Problem_Report {
	public static $open = array(); public static $recorded = array(); public static $resolved = array();
	public static function open_items( $n ) { return self::$open; }
	public static function record( $code, $args ) { self::$recorded[ $args['object_id'] ] = array( $args['severity'], $args['connection_id'] ?? null ); return 'x'; }
	public static function resolve( $code, $key, $cid = 0 ) { self::$resolved[] = (int) $key; return 1; }
	public static $pending_seen = array();
	public static function product_marker_origins( $ids, $repairs_pending = null ) { self::$pending_seen[] = $repairs_pending; return array(); }
}
/* "Release residue repairs pending" includes this build's auto re-queue not having run yet. */
final class Mobo_Core_Migration { public static function release_repairs_pending() { return ! array_key_exists( Mobo_Core_Stuck_Variable_Detector::AUTO_REQUEUE_OPTION, $GLOBALS['o'] ); } }
require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-stuck-variable-detector.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-source-brand.php';
$D = 'Mobo_Core_Stuck_Variable_Detector';
$now = time();
function fseen( $key ) { $v = $GLOBALS['o'][ Mobo_Core_Stuck_Variable_Detector::FIRST_SEEN_OPTION ][ $key ] ?? null; return is_array( $v ) ? $v['f'] : $v; }
function reset_all() { global $wpdb; $GLOBALS['o'] = array(); $GLOBALS['tr'] = array(); $wpdb->cand = $wpdb->map = $wpdb->events = $wpdb->behind = $wpdb->applied = $wpdb->done = array(); $wpdb->throw = false; Mobo_Core_Connection_Repository::$disabled = array(); Mobo_Core_Problem_Report::$open = Mobo_Core_Problem_Report::$recorded = Mobo_Core_Problem_Report::$resolved = array(); Mobo_Core_Revision_Recovery::$req = array(); }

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
ok( $now === fseen( '1:21' ), 'firstSeen (clock anchor) persisted per Connection:product' );
$later = $now + 9100;                                         /* 2.5 h later, the stream still renews the row */
$wpdb->behind = array( 1 => array( 'g21' => $later ) );
$r = $D::classify_rows( $D::find_rows( 1000 ), $later );
ok( 'stuck' === $r['classes'][21], 'after the in-flight cap the permanently failing product is stuck although its row is fresh' );
ok( $now === fseen( '1:21' ), '  firstSeen is not renewed by deltas (no progress, no draining queue)' );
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
ok( false !== strpos( $all, "MAX(desired_revision > applied_revision AND sync_status <> 'failed' AND updated_at >= %s) AS behind" ) && false !== strpos( $all, "MAX(updated_at >= %s) AS fresh, MIN(CASE WHEN ( last_error IS NULL OR last_error = '' )" ) && false !== strpos( $all, "AND event_type <> 'ProductUpdated' THEN id END) AS oldest_other FROM" ) && false !== strpos( $all, "status IN ('pending','processing') GROUP BY entity_guid" ), 'fresh-only lag/events; waiting events (no error) of any age reported separately' );
ok( false !== strpos( $all, "SELECT MAX(CASE WHEN event_type = 'ProductUpdated' THEN id END) AS pu, MAX(CASE WHEN event_type <> 'ProductUpdated' THEN id END) AS other FROM wp_mobo_sync_events WHERE connection_id = %d AND status = 'done' AND updated_at >= %s AND try_count > 0 AND ( progress_json IS NULL OR INSTR(progress_json, '\"superseded\":true') = 0 )" ), '  draining: claimed (try_count > 0), non-superseded processed rows only; leads with connection_id (index status_updated_id)' );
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
$loop = strpos( $cron, "while ( \$rounds < absint( \$config['maxRounds'] ) )" );
$pre  = strpos( $cron, "Mobo_Core_Stuck_Variable_Detector::maybe_refresh_from_runner() ? 'refreshed-overdue'" );
$a    = strpos( $cron, "Mobo_Core_Stuck_Variable_Detector::maybe_refresh_from_runner() ? 'refreshed' : 'not-due'" );
ok( false !== $a && $a > $loop && $a < strpos( $cron, '* Health/read-cache refresh is owned by the same deterministic real cron as' ), 'normally the runner refreshes it AFTER the webhook/queue rounds, before the tail Health refresh' );
ok( false !== strpos( substr( $cron, $a - 700, 700 ), "has_time_remaining( \$deadline, (float) \$config['safetyMarginSeconds'] + 2.0 )" ) && false !== strpos( substr( $cron, $a - 700, 700 ), '! $stuck_detector_ran &&' ), '  bounded by the slice deadline, skipped when it already ran before the rounds' );
ok( false !== $pre && $pre < $loop && false !== strpos( substr( $cron, $pre - 700, 700 ), 'Mobo_Core_Stuck_Variable_Detector::run_before_rounds( null,' ) && false !== strpos( substr( $cron, $pre - 900, 900 ), "has_time_remaining( \$deadline, (float) \$config['safetyMarginSeconds'] + 2.0 )" ), 'review 3: when OVERDUE it runs BEFORE the rounds (a backlog cannot starve it), bounded' );
$GLOBALS['o'] = array( $D::REFRESH_OPTION => $t - 700, $D::DURATION_OPTION => 0.4 );
$o1 = $D::is_overdue( $t );
$GLOBALS['o'][ $D::REFRESH_OPTION ] = $t - 500;
ok( $o1 && ! $D::is_overdue( $t ) && $D::is_overdue( $t + 0 ) === false, '  overdue = more than 2x the interval (700 s yes, 500 s no)' );
$GLOBALS['o'] = array();
ok( $D::is_overdue( $t ), '  never refreshed = overdue' );
$GLOBALS['o'] = array( $D::REFRESH_OPTION => $t - 700, $D::DURATION_OPTION => 0.4 );
$fast = $D::run_before_rounds( $t );
$GLOBALS['o'][ $D::DURATION_OPTION ] = 4.0; $GLOBALS['o'][ $D::REFRESH_OPTION ] = $t - 4000;
ok( $fast && $D::is_overdue( $t ) && ! $D::run_before_rounds( $t ), 'review 4: before the rounds only after a FAST last refresh (a slow/killed one runs after the rounds)' );
$GLOBALS['o'] = array();
ok( false !== strpos( $cron, 'Mobo_Core_Stuck_Variable_Detector::note_runner_beat();' ) && strpos( $cron, 'Mobo_Core_Stuck_Variable_Detector::note_runner_beat();' ) < $loop, '  every runner invocation notes its heartbeat (before the rounds)' );

echo "\n[8] review 3: the cap counts active time (backlog, progress, outage, disabled Connection)\n";
/* Simulate refreshes every 5 min over $hours; $each($t) mutates the fake per tick. */
function ticks( $start, $hours, $each ) { $D = 'Mobo_Core_Stuck_Variable_Detector'; $r = null; for ( $t = $start; $t <= $start + (int) ( $hours * 3600 ); $t += 300 ) { $each( $t ); $r = $D::classify_rows( $D::find_rows( 1000 ), $t ); } return $r; }
/* (a) a deep backlog that drains: the variant event waits untouched for 4 h. */
reset_all();
$wpdb->cand = array( 1 => array( 51 ) ); $wpdb->map = array( 1 => array( 51 => 'g51' ) );
$wpdb->events = array( 1 => array( 'g51' => $now ) );        /* queued once, never touched again */
$classes = array();
$r = ticks( $now, 4, function ( $t ) use ( $wpdb, &$classes ) { $wpdb->done[1] = $t - 60; if ( isset( $classes['x'] ) ) { return; } } );
ok( 'in_flight' === $r['classes'][51], 'backlog draining: an untouched waiting event after 4 h is still in flight (no error)' );
ok( fseen( '1:51' ) >= $now + 4 * 3600 - 300, '  its clock was paused the whole time (anchor shifted)' );
$wpdb->events = array();                                     /* processed, but the product stays Simple */
$r = $D::classify_rows( $D::find_rows( 1000 ), $now + 4 * 3600 + 300 );
ok( 'grace' === $r['classes'][51], '  once its events are processed it gets a fresh grace (warn), not an instant error' );
$r = ticks( $now + 4 * 3600 + 600, 0.6, function ( $t ) use ( $wpdb ) { $wpdb->done[1] = $t - 60; } );
ok( 'stuck' === $r['classes'][51], '  ...and is stuck (error) 30 active min later: still surfaces' );
/* (b) a queue that does NOT drain: the same waiting event, no event finishes. */
reset_all();
$wpdb->cand = array( 1 => array( 52 ) ); $wpdb->map = array( 1 => array( 52 => 'g52' ) );
$seen_classes = array();
$r = ticks( $now, 1, function ( $t ) use ( $wpdb ) { $wpdb->events = array( 1 => array( 'g52' => $t ) ); } );
ok( 'in_flight' === $r['classes'][52], 'queue not draining: in flight while its event is fresh (1 h)' );
$r = ticks( $now + 3900, 1.6, function ( $t ) use ( $wpdb ) { $wpdb->events = array( 1 => array( 'g52' => $t ) ); } );
ok( 'stuck' === $r['classes'][52], '  ERROR after grace + cap (2.5 h of active time) although its event row stays fresh' );
$wpdb->events = array( 1 => array( 'g52' => $now - 7200 ) );
$r = $D::classify_rows( $D::find_rows( 1000 ), $now + 9600 );
ok( 'stuck' === $r['classes'][52], '  a waiting event in a queue that is not draining does not count as in flight' );
/* (c) permanent apply failure while the queue drains for everyone else. */
reset_all();
$wpdb->cand = array( 1 => array( 53 ) ); $wpdb->map = array( 1 => array( 53 => 'g53' ) ); $wpdb->applied = array( 1 => array( 'g53' => 7 ) );
$r = ticks( $now, 2.6, function ( $t ) use ( $wpdb ) { $wpdb->done[1] = $t - 60; $wpdb->behind = array( 1 => array( 'g53' => $t ) ); } );
ok( 'stuck' === $r['classes'][53], 'permanent apply failure (lag renewed by deltas, applied never moves, queue draining for others): ERROR after the cap' );
/* (d) apply progress pauses the clock; the cap applies once progress stops. */
reset_all();
$wpdb->cand = array( 1 => array( 54 ) ); $wpdb->map = array( 1 => array( 54 => 'g54' ) );
$n = 0;
$r = ticks( $now, 3, function ( $t ) use ( $wpdb, &$n ) { $n++; $wpdb->applied = array( 1 => array( 'g54' => $n ) ); $wpdb->behind = array( 1 => array( 'g54' => $t ) ); } );
ok( 'in_flight' === $r['classes'][54], 'a long import that keeps applying revisions (3 h): in flight, no error' );
$r = ticks( $now + 3 * 3600 + 300, 2.6, function ( $t ) use ( $wpdb ) { $wpdb->behind = array( 1 => array( 'g54' => $t ) ); } );
ok( 'stuck' === $r['classes'][54], '  progress stops: ERROR after 2.5 h without progress' );
/* (e) review 4: outages come from runner heartbeat gaps. */
reset_all();
$T = time();
for ( $i = 0; $i <= 8; $i++ ) { $D::note_runner_beat( $T - 4 * 3600 + $i * 1800 ); }      /* sparse cron: every 30 min for 4 h */
ok( 0 === $D::take_outage(), 'sparse cron (30-min heartbeat) is not an outage' );
reset_all();
$D::note_runner_beat( $T - 21600 ); $D::note_runner_beat( $T - 21590 ); $D::note_runner_beat( $T );   /* cron down for 6 h */
$wpdb->cand = array( 1 => array( 55 ) ); $wpdb->map = array( 1 => array( 55 => 'g55' ) );
$GLOBALS['o'][ $D::REFRESH_OPTION ] = $T - 21600; $GLOBALS['o'][ $D::DURATION_OPTION ] = 0.4;
$GLOBALS['o'][ $D::FIRST_SEEN_OPTION ] = array( '1:55' => array( 'f' => $T - 21900, 't' => $T - 21600, 'r' => -1 ) );
$v = $D::refresh();
ok( 0 === $v['count'] && 21300 === $v['outageShift'] && fseen( '1:55' ) >= $T - 700, 'outage: a 6 h runner gap counts as one interval, the candidate stays in its grace (no error)' );
ok( 0 === $D::take_outage(), '  the outage is consumed once' );
reset_all();
$wpdb->cand = array( 1 => array( 58 ) ); $wpdb->map = array( 1 => array( 58 => 'g58' ) );
$GLOBALS['o'][ $D::REFRESH_OPTION ] = $T - 3 * 3600; $GLOBALS['o'][ $D::DURATION_OPTION ] = 0.4;
$GLOBALS['o'][ $D::FIRST_SEEN_OPTION ] = array( '1:58' => array( 'f' => $T - 3 * 3600, 't' => $T - 3 * 3600, 'r' => -1 ) );
for ( $i = 0; $i <= 6; $i++ ) { $D::note_runner_beat( $T - 3 * 3600 + $i * 1800 ); }
$v = $D::refresh();
ok( 0 === $v['outageShift'] && 1 === $v['count'], 'sparse cron + a 3 h refresh gap: no stretch, the stuck product is an error after the cap (review 3 counted this as an outage)' );
ok( 0 === $D::outage_for_gap( 1800 ) && 0 === $D::outage_for_gap( 3600 ) && 21300 === $D::outage_for_gap( 21600 ), '  gap rule: up to 1 h normal, beyond that one interval of active time' );
/* (f) disabled Connection: its queue is held on purpose. */
reset_all();
$wpdb->cand = array( 3 => array( 56 ) ); $wpdb->map = array( 3 => array( 56 => 'g56' ) ); Mobo_Core_Connection_Repository::$disabled = array( 3 => true );
$wpdb->events = array( 3 => array( 'g56' => $now - 9000 ) );
$r = ticks( $now, 3, function ( $t ) {} );
ok( 'in_flight' === $r['classes'][56] && fseen( '3:56' ) >= $now + 3 * 3600 - 300, 'disabled Connection: waiting events in flight, clock paused (no error)' );
/* (g) a retrying (erroring) event does not pause the clock. */
reset_all();
$wpdb->cand = array( 1 => array( 57 ) ); $wpdb->map = array( 1 => array( 57 => 'g57' ) );
$r = ticks( $now, 2.6, function ( $t ) use ( $wpdb ) { $wpdb->done[1] = $t - 60; $wpdb->events = array( 1 => array( 'g57' => array( $t, true ) ) ); } );
ok( 'stuck' === $r['classes'][57], 'an event that keeps failing (retry with an error) cannot keep it silent past the cap, even in a draining queue' );
/* (j) review 4: an event deferred forever WITHOUT an error (Repair heartbeat / product lock re-queue
 * via mark_pending_progress, which keeps it fresh and clears last_error) in a queue that looks draining. */
reset_all();
$wpdb->cand = array( 1 => array( 60 ) ); $wpdb->map = array( 1 => array( 60 => 'g60' ) );
$r = ticks( $now, 11.9, function ( $t ) use ( $wpdb ) { $wpdb->done[1] = array( $t - 60, 500 ); $wpdb->events = array( 1 => array( 'g60' => array( $t, false, 1000, false ) ) ); } );
ok( 'in_flight' === $r['classes'][60], 'endlessly deferred, queue draining older rows: in flight for ~12 h (clock paused)' );
$r = ticks( $now + 11.9 * 3600 + 300, 3, function ( $t ) use ( $wpdb ) { $wpdb->done[1] = array( $t - 60, 500 ); $wpdb->events = array( 1 => array( 'g60' => array( $t, false, 1000, false ) ) ); } );
ok( 'stuck' === $r['classes'][60] && ( $GLOBALS['o'][ $D::FIRST_SEEN_OPTION ]['1:60']['q'] ?? 0 ) === $D::QUEUE_PAUSE_CEILING, '  ...surfaces after the 12 h pause ceiling + the cap (error), paused total stored on the clock' );
reset_all();
$wpdb->cand = array( 1 => array( 61 ) ); $wpdb->map = array( 1 => array( 61 => 'g61' ) );
$r = ticks( $now, 2.6, function ( $t ) use ( $wpdb ) { $wpdb->done[1] = array( $t - 60, 5000 ); $wpdb->events = array( 1 => array( 'g61' => array( $t, false, 1000, false ) ) ); } );
ok( 'stuck' === $r['classes'][61], 'deferred while NEWER events finish (the queue passed it): not draining for it -> error after the cap' );
reset_all();
$wpdb->cand = array( 1 => array( 62 ) ); $wpdb->map = array( 1 => array( 62 => 'g62' ) );
$r = ticks( $now, 2.6, function ( $t ) use ( $wpdb ) { $wpdb->done[1] = array( $t - 60, 500 ); $wpdb->events = array( 1 => array( 'g62' => array( $t, false, 1000, true ) ) ); } );
ok( 'stuck' === $r['classes'][62], 'a row deferred behind a busy product (waitingForProduct) does not pause the clock -> error after the cap' );
/* (h) partial classification (auto re-queue) merges instead of trimming. */
reset_all();
$ids = range( 1001, 1250 );
$wpdb->cand = array( 1 => $ids ); $wpdb->map = array( 1 => array_combine( $ids, array_map( static function ( $i ) { return 'g' . $i; }, $ids ) ) );
$D::refresh();
$GLOBALS['o'][ $D::FIRST_SEEN_OPTION ]['1:1240'] = array( 'f' => $now - 5000, 't' => $now - 300, 'r' => -1 );
$cursor = $GLOBALS['o'][ $D::CURSOR_OPTION ];
$D::report( range( 1001, 1010 ) );
ok( 250 === count( $GLOBALS['o'][ $D::FIRST_SEEN_OPTION ] ) && $now - 5000 === fseen( '1:1240' ), 'report() on a subset keeps every other clock (merged, not trimmed to the subset)' );
ok( $cursor === $GLOBALS['o'][ $D::CURSOR_OPTION ] && 1200 === $cursor, '  and does not reset the rotating cursor' );
$src = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-stuck-variable-detector.php' );
ok( false !== strpos( $src, "self::report( \$ids, null, array(), \$repairs_pending ); /* classified:" ) && false !== strpos( $src, 'self::classify_rows( $rows, null, 0, true ); /* review 3: merge, keep the cursor */' ), '  auto_requeue_once -> report($ids) -> partial classification' );
/* (j) origin of the auto re-queue: "repairs pending" is read BEFORE the run is claimed. */
reset_all();
Mobo_Core_Problem_Report::$pending_seen = array();
$wpdb->cand = array( 1 => array( 41, 42 ) ); $wpdb->map = array( 1 => array( 41 => 'g41', 42 => 'g42' ) );
try { $D::auto_requeue_once(); } catch ( Throwable $e ) { unset( $e ); }
ok( array( true ) === Mobo_Core_Problem_Report::$pending_seen && array_key_exists( $D::AUTO_REQUEUE_OPTION, $GLOBALS['o'] ), 'auto_requeue_once(): origins computed with repairs pending = true (seen before the claim), so pre-existing stuck simples are not labelled runtime' );
$pos_read  = strpos( $src, '$repairs_pending = class_exists( \'Mobo_Core_Migration\' )' );
$pos_claim = strpos( $src, 'update_option( self::AUTO_REQUEUE_OPTION' );
ok( false !== $pos_read && false !== $pos_claim && $pos_read < $pos_claim, '  the pending state is read before AUTO_REQUEUE_OPTION is written' );
/* (i) legacy review-2 entries (plain int) keep their anchor. */
$e = $D::clock_entry( $now - 4000, $now );
ok( $now - 4000 === $e['f'] && $now === $e['t'] && -1 === $e['r'], 'legacy firstSeen int: anchor kept, ticks from now' );

echo "\n[9] review 5: claim classes, stale refresh, open outage\n";
/* (a) a big ProductUpdated backlog legitimately overtakes a waiting UpdateVariant (id 100). */
reset_all();
$wpdb->cand = array( 1 => array( 70 ) ); $wpdb->map = array( 1 => array( 70 => 'g70' ) );
$r = ticks( $now, 4, function ( $t ) use ( $wpdb ) { $wpdb->done[1] = array( $t - 60, 50, 9000 + (int) ( ( $t - $GLOBALS['now'] ) / 300 ) ); $wpdb->events = array( 1 => array( 'g70' => array( $now = $GLOBALS['now'], false, 100, false, 'UpdateVariant' ) ) ); } );
ok( 'in_flight' === $r['classes'][70], 'waiting UpdateVariant overtaken by NEWER ProductUpdated rows (claim order): still draining, no GRACE/STUCK for 4 h' );
reset_all();
$wpdb->cand = array( 1 => array( 71 ) ); $wpdb->map = array( 1 => array( 71 => 'g71' ) );
$r = ticks( $now, 2.6, function ( $t ) use ( $wpdb ) { $wpdb->done[1] = array( $t - 60, 500, 9000 ); $wpdb->events = array( 1 => array( 'g71' => array( $GLOBALS['now'], false, 100, false, 'UpdateVariant' ) ) ); } );
ok( 'stuck' === $r['classes'][71], 'waiting UpdateVariant passed by a newer processed UpdateVariant (same class): not draining -> error after the cap' );
reset_all();
$wpdb->cand = array( 1 => array( 72 ) ); $wpdb->map = array( 1 => array( 72 => 'g72' ) );
$r = ticks( $now, 2.6, function ( $t ) use ( $wpdb ) { $wpdb->done[1] = array( $t - 60, 50, 9000 ); $wpdb->events = array( 1 => array( 'g72' => array( $GLOBALS['now'], false, 800, false, 'ProductUpdated' ) ) ); } );
ok( 'stuck' === $r['classes'][72], 'waiting ProductUpdated passed by a newer processed ProductUpdated: not draining -> error after the cap' );
reset_all();
$wpdb->cand = array( 1 => array( 73 ) ); $wpdb->map = array( 1 => array( 73 => 'g73' ) );
$r = ticks( $now, 3, function ( $t ) use ( $wpdb ) { $wpdb->done[1] = array( $t - 60, 9000, 500 ); $wpdb->events = array( 1 => array( 'g73' => array( $GLOBALS['now'], false, 800, false, 'ProductUpdated' ) ) ); } );
ok( 'in_flight' === $r['classes'][73], 'waiting ProductUpdated with only OLDER ProductUpdated done (newer UpdateVariant rows do not pass it): draining' );
/* (b) a slow store / killed refresh: before the rounds once the last refresh is > 2 h old, with >= 15 s left. */
$T = time();
$GLOBALS['o'] = array( $D::REFRESH_OPTION => $T - 7300, $D::DURATION_OPTION => 4.0 );
$forced = $D::run_before_rounds( $T, 20.0 );
$short  = $D::run_before_rounds( $T, 10.0 );
$GLOBALS['o'][ $D::REFRESH_OPTION ] = $T - 4000;
ok( $forced && ! $short && ! $D::run_before_rounds( $T, 20.0 ), 'slow/killed last refresh: before the rounds when > 2 h old and >= 15 s remain (not with 10 s, not at 67 min)' );
ok( false !== strpos( $cron, 'Mobo_Core_Stuck_Variable_Detector::run_before_rounds( null, max( 0.0, (float) $deadline - microtime( true ) ) )' ), '  the runner passes the remaining slice budget' );
/* (c) an outage still open: an admin refresh during a 3 h cron outage does not age candidates. */
reset_all();
$T = time();
$GLOBALS['o'][ $D::BEAT_OPTION ] = array( 'at' => $T - 3 * 3600, 'outage' => 0 );
$wpdb->cand = array( 1 => array( 74 ) ); $wpdb->map = array( 1 => array( 74 => 'g74' ) );
$GLOBALS['o'][ $D::FIRST_SEEN_OPTION ] = array( '1:74' => array( 'f' => $T - 3 * 3600 - 600, 't' => $T - 3 * 3600, 'r' => -1 ) );
$v = $D::refresh();
ok( 0 === $v['count'] && 3 * 3600 - 300 === $v['outageShift'] && ( $GLOBALS['o'][ $D::BEAT_OPTION ]['countedUntil'] ?? 0 ) === $T, 'open outage (cron down 3 h, admin refresh): shifted (no STUCK), countedUntil marked' );
$D::note_runner_beat( $T + 1800 );                                        /* cron comes back 30 min later */
ok( 1800 === $D::take_outage( $T + 1800 ), '  when cron returns only the uncounted rest is added (no double counting)' );
ok( 0 === $D::open_outage( $T - 1800, 0, $T ) && 7200 - 300 === $D::open_outage( $T - 7200, 0, $T ) && 1000 === $D::open_outage( $T - 7200, $T - 1000, $T ), '  open_outage: 30 min gap none; 2 h gap 6900 s; from countedUntil on' );
/* (d) pre-selection cursor: tested with the real SQL in sync-stuck-test.php. */
ok( false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-stuck-variable-detector.php' ), 'by design (review 5): in legacy mode' ) || false !== strpos( (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-stuck-variable-detector.php' ), 'By design (review 5): in legacy mode' ), 'legacy-mode coverage by Mobo_Core_Product_Type_Policy documented' );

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
