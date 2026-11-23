<?php
/**
 * Converge-stale (ghaborg on 8bafefa: 521 post-upgrade convergence targets
 * instead of ~20): the convergence start must wait until the migration's
 * deferred release repairs - the residue finalizer that clears stale
 * pre-upgrade incomplete markers - are done, and must classify normalized
 * live state only (a decision scan recorded before is dropped).
 *
 * Converge-stale 2: the wait is bounded (6 h / 30 finalizer deferrals, reason
 * recorded); a decision scan started before normalization is dropped by
 * timestamp; the residue finalizer skips unattributable rows and looks up
 * failed rows only for its own candidates instead of failing closed.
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
$bypassfn = $grab( 'public static function convergence_wait_bypass(' );
$stalefn  = $grab( 'public static function convergence_scan_is_stale(' );
$busyfn   = $grab( 'private static function residue_selfheal_busy_guids(' );
$extract  = $grab( 'private static function extract_product_guid_for_residue_repair(' );
preg_match_all( '/^\t(const (?:CONVERGENCE_|SELFHEAL_)[A-Z_]+\s*=\s*[^;]+;)/m', $src, $cm );
ok( '' !== $advance && '' !== $deferred && '' !== $bypassfn && '' !== $stalefn && '' !== $busyfn && count( $cm[1] ) >= 7, 'extracted the gate, its pure helpers, the finalizer ownership scan and their constants' );
eval( 'final class T_Migration {
	' . implode( "\n\t", $cm[1] ) . '
	public static $retired = true;
	private static function terminal_retirements_physically_complete() { return self::$retired; }
	private static function revenue_ledger_backfill_due() { return false; }
	private static function current_version_backup_due() { return false; }
	public static function busy( $cid, $c ) { return self::residue_selfheal_busy_guids( $cid, $c, "ev", "pr", "va" ); }
	' . $advance . '
	' . $deferred . '
	' . $bypassfn . '
	' . $stalefn . '
	' . $busyfn . '
	' . $extract . '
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

echo "\n[4] review: the wait is bounded, the reason recorded\n";
Mobo_Core_Product_Sync::$starts = array();
T_Store::seed();
$GLOBALS['o'] = array( 'mobo_core_103473_post_upgrade_convergence_pending' => '1', 'mobo_core_db_version' => '10.34.78', 'mobo_core_103353_convergence_residue_selfheal_pending' => '1',
	T_Migration::CONVERGENCE_WAIT_STARTED_OPTION => time() - 21601, 'mobo_core_103353_convergence_residue_selfheal_deferred_reason' => 'event-ownership-unresolved-or-backlog' );
$r = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
$bp = get_option( T_Migration::CONVERGENCE_WAIT_BYPASS_OPTION );
ok( 'started' === $r['status'] && is_array( $bp ) && 'wait-timeout' === $bp['reason'] && $bp['waitedSeconds'] >= 21600 && 'event-ownership-unresolved-or-backlog' === $bp['selfhealDeferredReason'], 'finalizer still pending after 6 h: the convergence starts anyway, reason wait-timeout recorded (with the finalizer reason)' );
Mobo_Core_Product_Sync::$starts = array();
$GLOBALS['o'] = array( 'mobo_core_103473_post_upgrade_convergence_pending' => '1', 'mobo_core_db_version' => '10.34.78', 'mobo_core_103353_convergence_residue_selfheal_pending' => '1',
	T_Migration::SELFHEAL_DEFERRALS_OPTION => 30 );
$r = T_Migration::advance_post_upgrade_convergence( microtime( true ) + 5 );
ok( 'started' === $r['status'] && 'selfheal-deferred' === ( get_option( T_Migration::CONVERGENCE_WAIT_BYPASS_OPTION )['reason'] ?? '' ), '30 consecutive finalizer deferrals: starts, reason selfheal-deferred' );
ok( '' === T_Migration::convergence_wait_bypass( 3600, 29 ) && 'wait-timeout' === T_Migration::convergence_wait_bypass( 21600, 0 ) && 'selfheal-deferred' === T_Migration::convergence_wait_bypass( 60, 30 ), '  bypass rule: 1 h / 29 deferrals wait; 6 h or 30 deferrals proceed' );
$fin = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-migration.php' );
ok( false !== strpos( $fin, "update_option( self::SELFHEAL_DEFERRALS_OPTION, absint( get_option( self::SELFHEAL_DEFERRALS_OPTION, 0 ) ) + 1, false );" ) && false !== strpos( $fin, "delete_option( self::SELFHEAL_DEFERRALS_OPTION );" ), '  the finalizer counts consecutive deferrals and resets the count on progress' );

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
		if ( false !== strpos( $q, 'SELECT product_guid FROM pr' ) ) { $w = array_slice( $this->args, 1 ); return array_values( array_intersect( $w, $this->products ) ); }
		return array();
	}
	public function get_var( $q ) { return $this->payload[ (int) $this->args[0] ] ?? null; }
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
$busy = T_Migration::busy( 1, array( $c1, $c2, $c3 ) );
ok( is_array( $busy ), '2500 failed rows of other products + an unattributable pending row: the ownership scan answers (was: null -> finalizer deferred for every product)' );
ok( is_array( $busy ) && isset( $busy['terminal'][ $c1 ] ) && isset( $busy['active'][ $c2 ] ) && ! isset( $busy['active'][ $c3 ] ) && ! isset( $busy['terminal'][ $c3 ] ) && 1 === $busy['unattributed'], '  candidate 1 excluded (failed variant), 2 busy (pending), 3 healable; 1 unattributable row skipped and counted' );
$wpdb->last_error = '';
for ( $i = 0; $i < 2100; $i++ ) { $wpdb->events[] = array( 'id' => ++$id, 'event_type' => 'ProductUpdated', 'entity_type' => 'product', 'entity_guid' => sprintf( '%08d-0000-0000-0000-000000000000', $i ), 'status' => 'pending' ); }
ok( null === T_Migration::busy( 1, array( $c1, $c2, $c3 ) ), '  a real ACTIVE backlog beyond the cap still defers (bounded by the convergence wait)' );

echo "\n" . $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed (PHP " . PHP_VERSION . ")\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
