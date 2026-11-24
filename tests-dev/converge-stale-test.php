<?php
/**
 * Converge-stale (ghaborg on 8bafefa: 521 post-upgrade convergence targets
 * instead of ~20): the convergence start must wait until the migration's
 * deferred release repairs - the residue finalizer that clears stale
 * pre-upgrade incomplete markers - are done, and must classify normalized
 * live state only (a decision scan recorded before is dropped).
 *
 * Converge-simple: the wait has ONE wall-clock cap (6 h after the first wait,
 * never reset by state flips; finalizer deferral counts play no part); after
 * it the normal full start runs and the reason is recorded. A decision scan
 * started before normalization is dropped by timestamp. The residue finalizer
 * skips unattributable rows, looks up failed rows only for its own candidates
 * and attributes orphan failed rows through their payload parent GUID.
 * Converge-simple 2: the cap is tied to the upgrade gap version; a windowed
 * targeted run left by the stale3 build keeps the convergence pending until it
 * ends; the wait-timeout record is written once.
 * Converge-simple 3: the gap version is stamped by the mobo-cron.php bootstrap
 * too, and the anchor restarts when the plugin version changed since it was set.
 *
 * The real Mobo_Core_Migration methods are extracted and run against stubs.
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
function sanitize_key( $v ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $v ) ); }
define( 'ARRAY_A', 'ARRAY_A' );
final class Mobo_Core_Sync_Health { public static function scan_state_option( $cid, $key = '' ) { return 'scan_state_' . $cid . '_' . $key; } }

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
	/* The residue finalizer: clears the stale markers of converged products (up to a map id). */
	public static function normalize( $upto = PHP_INT_MAX ) {
		foreach ( self::$products as $id => $p ) {
			if ( ! $p['customIncomplete'] && $id <= $upto ) {
				self::$products[ $id ]['mapIncomplete'] = false;
			}
		}
		if ( PHP_INT_MAX === $upto ) {
			delete_option( 'mobo_core_103353_convergence_residue_selfheal_pending' );
			delete_option( 'mobo_core_103353_convergence_residue_selfheal_cursor' );
		} else {
			update_option( 'mobo_core_103353_convergence_residue_selfheal_cursor', $upto );
		}
	}
}
final class Mobo_Core_Connection_Repository {
	public static function get_default_fresh() { return array( 'id' => 1 ); }
	public static function get_default() { return array( 'id' => 1 ); }
	public static function is_provisioned( $c ) { return true; }
}
final class Mobo_Core_Connection_Context {
	public static function run( $cid, $fn ) { return $fn(); }
	public static function get_effective_connection_id() { return 1; }
}
final class Mobo_Core_Product_Sync {
	const CONVERGENCE_SCAN_START = 'conv';
	public static $starts = array(); public static $resets = 0; public static $running = false; public static $scanning = false; public static $state = array();
	public function get_manual_sync_state() { return self::$state; }
	public static function reset_convergence_scan( $key ) { self::$resets++; }
	/* Classifies like Sync Health: a product is a target when its live markers say incomplete. */
	public function start_targeted_convergence_recovery( $source, $deadline ) {
		if ( self::$running ) {
			return array( 'success' => true, 'data' => array( 'alreadyAccepted' => true ) );
		}
		if ( self::$scanning ) {
			return array( 'success' => false, 'data' => array( 'scanInProgress' => true, 'scanProgress' => array() ) );
		}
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
$bypassfn = $grab( 'public static function convergence_wait_bypass(' );
$stalefn  = $grab( 'public static function convergence_scan_is_stale(' );
$busyfn   = $grab( 'private static function residue_selfheal_busy_guids(' );
$orphfn   = $grab( 'private static function advance_selfheal_orphan_attribution(' );
$anchorfn = $grab( 'public static function convergence_wait_anchor(' );
$leftfn   = $grab( 'private static function leftover_partial_convergence_run(' );
$isleftfn = $grab( 'public static function is_leftover_partial_run(' );
$extract  = $grab( 'private static function extract_product_guid_for_residue_repair(' );
preg_match_all( '/^\t(const (?:CONVERGENCE_|SELFHEAL_)[A-Z_]+\s*=\s*[^;]+;)/m', $src, $cm );
ok( '' !== $advance && '' !== $deferred && '' !== $bypassfn && '' !== $stalefn && '' !== $busyfn && '' !== $orphfn && '' !== $anchorfn && '' !== $leftfn && '' !== $isleftfn && count( $cm[1] ) >= 5, 'extracted the gate, its pure helpers, the finalizer ownership scan and their constants' );
eval( 'final class T_Migration {
	' . implode( "\n\t", $cm[1] ) . '
	public static $retired = true;
	private static function terminal_retirements_physically_complete() { return self::$retired; }
	private static function revenue_ledger_backfill_due() { return false; }
	private static function current_version_backup_due() { return false; }
	public static function busy( $cid, $c ) { return self::residue_selfheal_busy_guids( $cid, $c, "ev", "pr", "va" ); }
	public static function orphan_step( $cid ) { return self::advance_selfheal_orphan_attribution( $cid, "ev", "va" ); }
	' . $advance . '
	' . $deferred . '
	' . $bypassfn . '
	' . $stalefn . '
	' . $busyfn . '
	' . $extract . '
	' . $orphfn . '
	' . $anchorfn . '
	' . $leftfn . '
	' . $isleftfn . '
}' );

echo "[1] stale pre-upgrade incomplete markers, residue finalizer still pending\n";
T_Store::seed();
$GLOBALS['o'] = array(
	'mobo_core_103473_post_upgrade_convergence_pending'   => '1',
	'mobo_core_db_version'                                 => '10.34.78',
	'mobo_core_103353_convergence_residue_selfheal_pending' => '1',
	'scan_state_1_conv'                                    => array( 'startedAt' => time() - 600, 'cursor' => 300 ),   /* stale pages from before */
);
$r1 = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( 'awaiting-normalization' === $r1['status'] && array() === Mobo_Core_Product_Sync::$starts, 'stamped + retired, but the residue finalizer is pending: no start (awaiting-normalization)' );
ok( 'awaiting-normalization' === get_option( 'mobo_core_103473_post_upgrade_convergence_deferred_reason' ) && get_option( T_Migration::CONVERGENCE_WAIT_STARTED_OPTION ) > 0, '  the reason is visible to Health/kick, the wait start is recorded' );
T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( array() === Mobo_Core_Product_Sync::$starts, '  further waits: still no start' );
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
ok( false === get_option( 'scan_state_1_conv', false ) && get_option( 'mobo_core_103473_convergence_stale_scan_reset_at' ) > 0, '  the decision scan started before normalization was dropped (timestamp), not resumed' );
ok( false === get_option( T_Migration::CONVERGENCE_WAIT_STARTED_OPTION, false ) && false === get_option( T_Migration::CONVERGENCE_NORMALIZED_AT_OPTION, false ), '  wait/normalization marks cleared for the next upgrade' );

echo "\n[3] the existing gates still apply first\n";
Mobo_Core_Product_Sync::$starts = array();
$GLOBALS['o'] = array( 'mobo_core_103473_post_upgrade_convergence_pending' => '1', 'mobo_core_db_version' => '10.33.67' );
ok( 'waiting-for-stamp' === T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 )['status'], 'before the stamp: waiting-for-stamp' );
$GLOBALS['o']['mobo_core_db_version'] = '10.34.78';
T_Migration::$retired = false;
ok( 'waiting-for-runtime' === T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 )['status'] && array() === Mobo_Core_Product_Sync::$starts, 'stamped but terminal retirement not physically complete (legacy postmeta still readable): waiting-for-runtime' );
T_Migration::$retired = true;

echo "\n[4] one wall-clock cap; no early start from deferral counts\n";
Mobo_Core_Product_Sync::$starts = array();
T_Store::seed();
$T = time();
/* A > 2000-event backlog: the finalizer defers on every call; leftovers of the old counters are present. */
$GLOBALS['o'] = array( 'mobo_core_103473_post_upgrade_convergence_pending' => '1', 'mobo_core_db_version' => '10.34.78', 'mobo_core_103353_convergence_residue_selfheal_pending' => '1',
	'mobo_core_103353_convergence_residue_selfheal_deferred_reason' => 'event-ownership-unresolved-or-backlog',
	'mobo_core_103353_convergence_residue_selfheal_deferrals' => 500,
	'mobo_core_103353_convergence_residue_selfheal_deferral' => array( 'since' => $T - 10800, 'lastAt' => $T - 30, 'slices' => 400 ) );
$r = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
$ws = get_option( T_Migration::CONVERGENCE_WAIT_STARTED_OPTION );
ok( 'awaiting-normalization' === $r['status'] && array() === Mobo_Core_Product_Sync::$starts, 'finalizer deferring on every call (500 counted, 3 h of deferral state): no early start' );
$GLOBALS['o'][ T_Migration::CONVERGENCE_WAIT_STARTED_OPTION ] = $T - 3600;
ok( 'awaiting-normalization' === T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 )['status'], '  1 h into the wait: still waiting' );
/* State flips: the finalizer finishes, another repair re-arms, the finalizer is re-armed - the wait start stays. */
delete_option( 'mobo_core_103353_convergence_residue_selfheal_pending' );
$GLOBALS['o']['mobo_core_103454_singleton_meta_dedupe_pending'] = '1';
T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
delete_option( 'mobo_core_103454_singleton_meta_dedupe_pending' );
$GLOBALS['o']['mobo_core_103353_convergence_residue_selfheal_pending'] = '1';
T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( $T - 3600 === ( get_option( T_Migration::CONVERGENCE_WAIT_STARTED_OPTION )['startedAt'] ?? 0 ) && array() === Mobo_Core_Product_Sync::$starts, '  the wait start survives repair state flips (never reset), still no start' );
$GLOBALS['o'][ T_Migration::CONVERGENCE_WAIT_STARTED_OPTION ] = $T - 21599;
ok( 'awaiting-normalization' === T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 )['status'], '  5 h 59 min 59 s: still waiting' );
$GLOBALS['o'][ T_Migration::CONVERGENCE_WAIT_STARTED_OPTION ] = $T - 21601;
$r = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
$bp = get_option( T_Migration::CONVERGENCE_WAIT_BYPASS_OPTION );
ok( 'started' === $r['status'] && is_array( $bp ) && 'wait-timeout' === $bp['reason'] && $bp['waitedSeconds'] >= 21600 && true === $bp['selfhealPending'] && 'event-ownership-unresolved-or-backlog' === $bp['selfhealDeferredReason'], '6 h after the first wait: the normal start runs, reason wait-timeout recorded (finalizer still pending, its reason kept)' );
$left = array_filter( array( 'mobo_core_103353_convergence_residue_selfheal_deferrals', 'mobo_core_103353_convergence_residue_selfheal_deferral', 'mobo_core_103473_convergence_map_window', 'mobo_core_103473_convergence_partial_after' ), static function ( $k ) { return false !== get_option( $k, false ); } );
ok( array() === $left && false === get_option( T_Migration::CONVERGENCE_WAIT_STARTED_OPTION, false ), '  leftovers of the removed window/deferral machinery cleared; the wait start cleared for the next upgrade' );
ok( '' === T_Migration::convergence_wait_bypass( 21599 ) && 'wait-timeout' === T_Migration::convergence_wait_bypass( 21600 ), '  the cap rule: wall clock only' );
$fin = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-migration.php' );
ok( false === strpos( $fin, 'note_selfheal_deferral' ) && false === strpos( $fin, 'selfheal_continuous_deferral' ) && false === strpos( $fin, "'selfheal-deferred'" ) && false === strpos( $fin, 'partial-waiting' ) && false === strpos( $fin, 'CONVERGENCE_WINDOW_OPTION' ), '  the deferral-bypass and partial-window machinery is gone' );

echo "\n[5] review: a store updated mid-scan (repairs already done at the first call)\n";
Mobo_Core_Product_Sync::$starts = array();
$GLOBALS['o'] = array( 'mobo_core_103473_post_upgrade_convergence_pending' => '1', 'mobo_core_db_version' => '10.34.78', 'scan_state_1_conv' => array( 'startedAt' => time() - 900, 'cursor' => 4000 ) );
T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( false === get_option( 'scan_state_1_conv', false ), 'a scan started before the first normalized slice is dropped (stale pages never resumed)' );
ok( T_Migration::convergence_scan_is_stale( array( 'startedAt' => 100 ), 200 ) && ! T_Migration::convergence_scan_is_stale( array( 'startedAt' => 300 ), 200 ) && ! T_Migration::convergence_scan_is_stale( null, 200 ), '  a scan started after normalization is kept' );

echo "\n[6] review: the residue finalizer no longer fails closed for everything\n";
/* Fake event/product/variant tables for residue_selfheal_busy_guids(). */
final class T_WPDB {
	public $last_error = ''; public $args = array();
	public $events = array(); public $variants = array(); public $products = array(); public $payload = array();
	public function esc_like( $s ) { return $s; }
	public function prepare( $q, ...$a ) { if ( isset( $a[0] ) && is_array( $a[0] ) ) { $a = $a[0]; } $this->args = $a; return $q; }
	public function get_results( $q, $o = null ) {
		if ( false !== strpos( $q, "SELECT id,entity_guid FROM ev WHERE connection_id=%d AND event_type='UpdateVariant' AND status='failed'" ) ) { return $this->orphan_page(); }
		if ( false !== strpos( $q, 'SELECT id,payload_json FROM ev WHERE id IN' ) ) { $out = array(); foreach ( $this->args as $id ) { $out[] = array( 'id' => $id, 'payload_json' => $this->payload[ (int) $id ] ?? '{}' ); } return $out; }
		if ( false !== strpos( $q, 'FROM va WHERE connection_id=%d AND product_guid IN' ) ) { $w = array_flip( array_slice( $this->args, 1 ) ); return array_values( array_filter( $this->variants, function ( $v ) use ( $w ) { return isset( $w[ $v['product_guid'] ] ); } ) ); }
		if ( false !== strpos( $q, 'FROM va WHERE connection_id=%d AND variant_guid IN' ) ) { $w = array_flip( array_slice( $this->args, 1 ) ); return array_values( array_filter( $this->variants, function ( $v ) use ( $w ) { return isset( $w[ $v['variant_guid'] ] ); } ) ); }
		if ( false !== strpos( $q, "status IN ('pending','processing','retry','deferred')" ) ) {
			$cursor = (int) $this->args[1]; $out = array();
			foreach ( $this->events as $e ) { if ( $e['id'] > $cursor && in_array( $e['status'], array( 'pending', 'processing', 'retry', 'deferred' ), true ) ) { $out[] = $e; if ( count( $out ) >= 200 ) { break; } } }
			return $out;
		}
		return array();
	}
	public function get_col( $q ) {
		if ( false !== strpos( $q, "SELECT DISTINCT entity_guid FROM ev WHERE connection_id=%d AND event_type='UpdateVariant' AND entity_guid IN" ) ) {
			$w = array_flip( array_slice( $this->args, 1, -1 ) ); $out = array();
			foreach ( $this->events as $e ) { if ( 'failed' === $e['status'] && isset( $w[ $e['entity_guid'] ] ) ) { $out[ $e['entity_guid'] ] = $e['entity_guid']; } }
			return array_values( $out );
		}
		if ( false !== strpos( $q, 'SELECT variant_guid FROM va WHERE connection_id=%d AND variant_guid IN' ) ) { $w = array_flip( array_slice( $this->args, 1 ) ); $out = array(); foreach ( $this->variants as $v ) { if ( isset( $w[ $v['variant_guid'] ] ) ) { $out[] = $v['variant_guid']; } } return $out; }
		if ( false !== strpos( $q, 'SELECT product_guid FROM pr' ) ) { $w = array_slice( $this->args, 1 ); return array_values( array_intersect( $w, $this->products ) ); }
		return array();
	}
	public function get_var( $q ) { return $this->payload[ (int) $this->args[0] ] ?? null; }
	/* orphan attribution pass */
	public function orphan_page() { $cursor = (int) $this->args[2]; $out = array(); foreach ( $this->events as $e ) { if ( 'failed' === $e['status'] && $e['id'] > $cursor ) { $out[] = array( 'id' => $e['id'], 'entity_guid' => $e['entity_guid'] ); if ( count( $out ) >= 200 ) { break; } } } return $out; }
}
$GLOBALS['wpdb'] = $wpdb = new T_WPDB();
$c1 = '11111111-1111-1111-1111-111111111111'; $c2 = '22222222-2222-2222-2222-222222222222'; $c3 = '33333333-3333-3333-3333-333333333333';
$wpdb->products = array( $c1, $c2, $c3 );
$wpdb->variants = array( array( 'variant_guid' => 'v-c1-a', 'product_guid' => $c1 ), array( 'variant_guid' => 'v-c2-a', 'product_guid' => $c2 ) );
$id = 0;
for ( $i = 0; $i < 2500; $i++ ) { $wpdb->events[] = array( 'id' => ++$id, 'event_type' => 'UpdateVariant', 'entity_type' => 'variant', 'entity_guid' => 'v-other-' . $i, 'status' => 'failed' ); }   /* 30-day pile of other products */
$wpdb->events[] = array( 'id' => ++$id, 'event_type' => 'UpdateVariant', 'entity_type' => 'variant', 'entity_guid' => 'v-c1-a', 'status' => 'failed' );     /* candidate 1: terminal */
$wpdb->events[] = array( 'id' => ++$id, 'event_type' => 'UpdateVariant', 'entity_type' => 'variant', 'entity_guid' => 'v-c2-a', 'status' => 'pending' );    /* candidate 2: active */
$wpdb->events[] = array( 'id' => ++$id, 'event_type' => 'UpdateVariant', 'entity_type' => 'variant', 'entity_guid' => '', 'status' => 'pending' );          /* unattributable */
$c4 = '44444444-4444-4444-4444-444444444444';
$wpdb->products[] = $c4;
$wpdb->events[] = array( 'id' => ++$id, 'event_type' => 'UpdateVariant', 'entity_type' => 'variant', 'entity_guid' => 'v-c3-missing', 'status' => 'failed' );   /* candidate 3: orphan variant (not in Custom) */
$wpdb->payload[ $id ] = json_encode( array( 'productId' => $c3, 'variantId' => 'v-c3-missing' ) );
$wpdb->events[] = array( 'id' => ++$id, 'event_type' => 'UpdateVariant', 'entity_type' => 'variant', 'entity_guid' => 'v-nobody', 'status' => 'failed' );      /* orphan without a parent GUID */
$GLOBALS['o'] = array();
$steps = 0;
while ( T_Migration::orphan_step( 1 ) && $steps < 100 ) { $steps++; }
$os = get_option( T_Migration::SELFHEAL_ORPHAN_STATE_OPTION );
ok( ! empty( $os['done'] ) && $c3 === ( $os['map']['v-c3-missing'] ?? '' ) && $os['skipped'] >= 1 && $steps >= 25, 'orphan attribution pass: bounded pages (' . $steps . ', <= 100 payload reads each), the orphan variant attributed to its parent through the payload, rows without a parent skipped' );
$busy = T_Migration::busy( 1, array( $c1, $c2, $c3, $c4 ) );
ok( is_array( $busy ), '2500 failed rows of other products + an unattributable pending row: the ownership scan answers (was: null -> finalizer deferred for every product)' );
ok( is_array( $busy ) && isset( $busy['terminal'][ $c1 ] ) && isset( $busy['active'][ $c2 ] ) && isset( $busy['terminal'][ $c3 ] ) && ! isset( $busy['active'][ $c4 ] ) && ! isset( $busy['terminal'][ $c4 ] ) && 1 === $busy['unattributed'], '  candidate 1 excluded (failed variant), 2 busy (pending), 3 excluded (orphan failed variant via payload parent), 4 healable; 1 unattributable row skipped' );
$wpdb->last_error = '';
for ( $i = 0; $i < 2100; $i++ ) { $wpdb->events[] = array( 'id' => ++$id, 'event_type' => 'ProductUpdated', 'entity_type' => 'product', 'entity_guid' => sprintf( '%08d-0000-0000-0000-000000000000', $i ), 'status' => 'pending' ); }
ok( null === T_Migration::busy( 1, array( $c1, $c2, $c3, $c4 ) ), '  a real ACTIVE backlog beyond the cap still defers (bounded by the convergence wait)' );

echo "\n[7] repairs never finish: the normal full start at the cap\n";
Mobo_Core_Product_Sync::$starts = array(); Mobo_Core_Product_Sync::$running = false;
T_Store::seed();
$GLOBALS['o'] = array( 'mobo_core_103473_post_upgrade_convergence_pending' => '1', 'mobo_core_db_version' => '10.34.78', 'mobo_core_103353_convergence_residue_selfheal_pending' => '1',
	T_Migration::CONVERGENCE_WAIT_STARTED_OPTION => time() - 21700 );
T_Store::normalize( 1200 );                                                    /* the finalizer got only to map id 1200 */
$r = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
$t1 = Mobo_Core_Product_Sync::$starts[0] ?? array();
ok( 'started' === $r['status'] && 21 + 321 === count( $t1 ) && false === get_option( 'mobo_core_103473_post_upgrade_convergence_pending', false ), 'finalizer stuck at map id 1200 past the cap: one normal full start (21 real + 321 not yet normalized: bounded extra load), convergence no longer pending' );
$psrc = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-product-sync.php' );
ok( false === strpos( $psrc, 'targets_in_map_window' ) && false !== strpos( $psrc, "'targetedConvergenceOwnsUnowned'=> true," ), '  Product Sync builds its target windows as before (no map-id window)' );

echo "\n[8] review: the cap belongs to one upgrade gap\n";
Mobo_Core_Product_Sync::$starts = array(); Mobo_Core_Product_Sync::$state = array();
T_Store::seed();
$T = time();
$base = array( 'mobo_core_103473_post_upgrade_convergence_pending' => '1', 'mobo_core_db_version' => '10.34.78', 'mobo_core_103353_convergence_residue_selfheal_pending' => '1' );
$GLOBALS['o'] = $base + array( 'mobo_core_upgrade_gap_version' => '10.34.78', T_Migration::CONVERGENCE_WAIT_STARTED_OPTION => array( 'gapVersion' => '10.34.77', 'startedAt' => $T - 25200 ) );
$r = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
$a = get_option( T_Migration::CONVERGENCE_WAIT_STARTED_OPTION );
ok( 'awaiting-normalization' === $r['status'] && '10.34.78' === $a['gapVersion'] && '10.34.78' === $a['codeVersion'] && $a['startedAt'] >= $T && array() === Mobo_Core_Product_Sync::$starts, 'a 7 h old wait of the PREVIOUS upgrade gap does not count: the wait restarts for the new gap (no start)' );
$GLOBALS['o'] = $base + array( 'mobo_core_upgrade_gap_version' => '10.34.78', T_Migration::CONVERGENCE_WAIT_STARTED_OPTION => array( 'gapVersion' => '10.34.78', 'codeVersion' => '10.34.78', 'startedAt' => $T - 25200 ) );
$r = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( 'started' === $r['status'] && '10.34.78' === ( get_option( T_Migration::CONVERGENCE_WAIT_BYPASS_OPTION )['gapVersion'] ?? '' ), '  the same gap 7 h on: the cap applies (started, gap version recorded)' );
$legacy = T_Migration::convergence_wait_anchor( $T - 100, '10.34.78', $T, '10.34.78' );
ok( $T - 100 === $legacy['startedAt'] && '10.34.78' === $legacy['gapVersion'] && '10.34.78' === $legacy['codeVersion'] && $T === T_Migration::convergence_wait_anchor( null, 'x', $T, 'x' )['startedAt'], '  an int anchor from converge-simple is adopted for the current gap and version; none -> now' );
/* Review 4: a store served only by mobo-cron.php never re-stamped the gap version (still the previous one). */
Mobo_Core_Product_Sync::$starts = array();
$GLOBALS['o'] = $base + array( 'mobo_core_upgrade_gap_version' => '10.34.77', T_Migration::CONVERGENCE_WAIT_STARTED_OPTION => array( 'gapVersion' => '10.34.77', 'startedAt' => $T - 25200 ) );
$r = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
$a = get_option( T_Migration::CONVERGENCE_WAIT_STARTED_OPTION );
ok( 'awaiting-normalization' === $r['status'] && $a['startedAt'] >= $T && '10.34.78' === $a['codeVersion'] && array() === Mobo_Core_Product_Sync::$starts, 'cron-only store, gap version never re-stamped: the previous upgrade\'s 7 h old anchor is restarted by the plugin version change (cap not used up)' );
$GLOBALS['o'][ T_Migration::CONVERGENCE_WAIT_STARTED_OPTION ]['startedAt'] = $T - 25200;
$r = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( 'started' === $r['status'], '  and 6 h after that restart the cap applies normally' );
$x1 = T_Migration::convergence_wait_anchor( array( 'gapVersion' => '', 'startedAt' => $T - 500 ), '', $T, '10.34.78' );
$x2 = T_Migration::convergence_wait_anchor( $x1, '', $T + 60, '10.34.78' );
ok( $T - 500 === $x1['startedAt'] && $x1 === $x2 && $T + 60 === T_Migration::convergence_wait_anchor( array( 'gapVersion' => '', 'codeVersion' => '10.34.77', 'startedAt' => $T - 500 ), '', $T + 60, '10.34.78' )['startedAt'], '  no gap version at all: the anchor is stable (no restart loop); a recorded older plugin version restarts it' );
/* The stamp itself: the real block of mobo-core.php runs for the mobo-cron.php bootstrap too. */
$main = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/mobo-core.php' );
$sa = strpos( $main, "if ( MOBO_CORE_VERSION !== \$current_db_version && '' !== \$current_db_version && ( false === get_option( 'mobo_core_upgrade_gap_started_at', false )" );
$sb = strpos( $main, "\n\t\t}\n", $sa );
$stamp = false !== $sa ? substr( $main, $sa, $sb - $sa + 4 ) : '';
$runner_gate = strpos( $main, 'if ( MOBO_CORE_VERSION !== $current_db_version && ! $is_budgeted_cron_bootstrap ) {' );
ok( '' !== $stamp && false === strpos( $stamp, '$is_budgeted_cron_bootstrap' ) && $sa < $runner_gate, 'mobo-core.php: the gap stamp is outside the non-cron condition' );
$run_stamp = function ( $current_db_version, $is_budgeted_cron_bootstrap ) use ( $stamp ) { eval( $stamp ); };
$GLOBALS['o'] = array( 'mobo_core_upgrade_gap_version' => '10.34.77', 'mobo_core_upgrade_gap_started_at' => 100, 'mobo_core_post_upgrade_order_catchup_done' => 1 );
$run_stamp( '10.34.77', true );
ok( '10.34.78' === get_option( 'mobo_core_upgrade_gap_version' ) && get_option( 'mobo_core_upgrade_gap_started_at' ) >= $T, '  executed as the mobo-cron.php bootstrap with the DB still at 10.34.77: gap version and start stamped' );
$GLOBALS['o'] = array( 'mobo_core_upgrade_gap_version' => '10.34.77' );
$run_stamp( '10.34.78', true );
$run_stamp( '', true );
ok( '10.34.77' === get_option( 'mobo_core_upgrade_gap_version' ), '  not stamped once the DB version is current, nor on a fresh install' );

echo "\n[9] review: a windowed run left by the stale3 build\n";
Mobo_Core_Product_Sync::$starts = array();
T_Store::seed(); T_Store::normalize();
Mobo_Core_Product_Sync::$state = array( 'status' => 'running', 'targetedConvergenceOnly' => true, 'targetedConvergenceOwnsUnowned' => false );
$GLOBALS['o'] = array( 'mobo_core_103473_post_upgrade_convergence_pending' => '1', 'mobo_core_db_version' => '10.34.78', 'mobo_core_103473_convergence_partial_after' => 1200 );
$r = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( 'partial-running' === $r['status'] && '1' === get_option( 'mobo_core_103473_post_upgrade_convergence_pending' ) && array() === Mobo_Core_Product_Sync::$starts, 'repairs done, a windowed run (owns unowned = false) still runs: partial-running, pending kept, no start' );
Mobo_Core_Product_Sync::$state['status'] = 'waiting_for_portal';
ok( 'partial-running' === T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 )['status'], '  also while it waits for the portal' );
Mobo_Core_Product_Sync::$state = array( 'status' => 'done', 'targetedConvergenceOnly' => true, 'targetedConvergenceOwnsUnowned' => false );
$r = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( 'started' === $r['status'] && 21 === count( Mobo_Core_Product_Sync::$starts[0] ?? array() ) && false === get_option( 'mobo_core_103473_post_upgrade_convergence_pending', false ) && false === get_option( 'mobo_core_103473_convergence_partial_after', false ), '  when it ended: the full start runs (21 live targets), pending and the leftover marker cleared' );
ok( T_Migration::is_leftover_partial_run( array( 'status' => 'running', 'targetedConvergenceOnly' => true, 'targetedConvergenceOwnsUnowned' => true ), true ) && ! T_Migration::is_leftover_partial_run( array( 'status' => 'running', 'targetedConvergenceOnly' => true, 'targetedConvergenceOwnsUnowned' => true ), false ) && ! T_Migration::is_leftover_partial_run( array( 'status' => 'running', 'targetedConvergenceOnly' => false, 'targetedConvergenceOwnsUnowned' => false ), true ), '  rule: the partial-after marker with an active targeted run also counts; a current full run or an ordinary Sync does not' );

echo "\n[10] review nits: the wait-timeout record is written once; deferred_at cleared\n";
Mobo_Core_Product_Sync::$starts = array(); Mobo_Core_Product_Sync::$state = array(); Mobo_Core_Product_Sync::$scanning = true;
$GLOBALS['o'] = array( 'mobo_core_103473_post_upgrade_convergence_pending' => '1', 'mobo_core_db_version' => '10.34.78', 'mobo_core_103353_convergence_residue_selfheal_pending' => '1',
	T_Migration::CONVERGENCE_WAIT_STARTED_OPTION => array( 'gapVersion' => '', 'startedAt' => time() - 22000 ) );
$r1 = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
$GLOBALS['o'][ T_Migration::CONVERGENCE_WAIT_BYPASS_OPTION ]['at'] = 12345;   /* mark the first write */
$r2 = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( 'scan-in-progress' === $r1['status'] && 'scan-in-progress' === $r2['status'] && 12345 === get_option( T_Migration::CONVERGENCE_WAIT_BYPASS_OPTION )['at'], 'past the cap while the decision scan pages on: the wait-timeout record is written once, not every slice' );
Mobo_Core_Product_Sync::$scanning = false;
ok( 2 === substr_count( $fin, "delete_option( 'mobo_core_103353_convergence_residue_selfheal_deferred_at' );" ), '  selfheal_deferred_at is cleared on finalizer progress and on completion' );

echo "\n" . $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed (PHP " . PHP_VERSION . ")\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
