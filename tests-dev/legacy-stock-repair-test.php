<?php
/**
 * Standalone regression test (10.34.90): one-time legacy "empty stock" repair.
 *
 * Objects written by the pre-e555085 rule (empty Source stock -> manage_stock=no +
 * instock, source api-empty-stock) stayed purchasable without limit after the
 * Source stock went to 0. Mobo_Core_Legacy_Stock_Repair asks the Backend for one
 * full snapshot per parent product, a few at a time, never writes stock, and
 * reports what is still unknown at the end.
 *
 * Run: php tests-dev/legacy-stock-repair-test.php
 * No WordPress, no network, no database. PHP 7.4 compatible.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MOBO_CORE_VERSION', '10.34.90' );

$GLOBALS['t_options']  = array();
$GLOBALS['t_behind']   = array();
$GLOBALS['t_problems'] = array();
$GLOBALS['t_resolved'] = array();
$GLOBALS['t_writes']   = array();

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { $changed = ! array_key_exists( $k, $GLOBALS['t_options'] ) || $GLOBALS['t_options'][ $k ] !== $v; $GLOBALS['t_options'][ $k ] = $v; return $changed; }
function delete_option( $k ) { unset( $GLOBALS['t_options'][ $k ] ); return true; }
function get_post_meta( $id, $key, $single = false ) { return ''; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['t_writes'][] = array( $id, $key, $value ); return true; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function get_post( $id ) {
	$o = $GLOBALS['t_objects'][ $id ] ?? null;
	return $o ? (object) array( 'ID' => $id, 'post_type' => $o['type'], 'post_status' => $o['status'] ) : null;
}

class Mobo_Core_Sync_Health {
	public static function mark_behind( $guid, $id ) { $GLOBALS['t_behind'][] = array( $guid, $id ); }
}
class Mobo_Core_Storage_Schema {
	public static $ready = true;
	public static function is_ready() { return self::$ready; }
	public static function table_name( $k ) { return 'wp_mobo_' . $k; }
}
class Mobo_Core_Problem_Report {
	public static function record( $code, $args ) { $GLOBALS['t_problems'][] = array( $code, $args ); return 'x'; }
	public static function resolve( $code, $key ) { $GLOBALS['t_resolved'][] = array( $code, $key ); return 1; }
}
class Mobo_Core_Migration {
	public static $pending = false;
	public static function release_repairs_pending() { return self::$pending; }
}

/** Fake $wpdb answering only the repair's queries from $GLOBALS['t_objects']. */
class T_WPDB {
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $last_error = '';
	public $fail = false;
	public $queries = array();
	public function prepare( $sql, ...$args ) {
		$i = 0;
		return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $sql );
	}
	private function src_key( $sql ) {
		return false !== strpos( $sql, 'FROM wp_mobo_entity_meta' ) ? 'em' : 'pm';
	}
	public function get_col( $sql ) {
		$this->queries[] = $sql;
		if ( $this->fail ) {
			$this->last_error = 'boom';
			return null;
		}
		$this->last_error = '';
		$src  = $this->src_key( $sql );
		$out  = array();
		$tags = array();
		if ( preg_match( '/m\.meta_value IN \(([^)]*)\)/', $sql, $t ) ) {
			$tags = array_map( function ( $s ) { return trim( $s, " '" ); }, explode( ',', $t[1] ) );
		}
		if ( preg_match( '/t\.pid>(\d+) ORDER BY t\.pid ASC LIMIT (\d+)/', $sql, $m ) ) {
			foreach ( $GLOBALS['t_objects'] as $id => $o ) {
				if ( ! in_array( $o[ $src ] ?? '', $tags, true ) ) {
					continue;
				}
				$pid = 'product_variation' === $o['type'] ? $o['parent'] : $id;
				if ( $pid > (int) $m[1] ) {
					$out[ $pid ] = $pid;
				}
			}
			ksort( $out );
			return array_map( 'strval', array_slice( array_values( $out ), 0, (int) $m[2] ) );
		}
		if ( false !== strpos( $sql, 'NOT EXISTS' ) ) {
			foreach ( $GLOBALS['t_objects'] as $id => $o ) {
				if ( ! in_array( $o[ $src ] ?? '', $tags, true ) || in_array( $o['status'], array( 'trash', 'auto-draft' ), true ) ) {
					continue;
				}
				if ( 'product' === $o['type'] && self::has_children( $id ) ) {
					continue;
				}
				$out[] = (string) $id;
			}
			return $out;
		}
		return array();
	}
	private static function has_children( $id ) {
		foreach ( $GLOBALS['t_objects'] as $o ) {
			if ( 'product_variation' === $o['type'] && $o['parent'] === $id ) {
				return true;
			}
		}
		return false;
	}
	public function get_var( $sql ) {
		if ( preg_match( "/FROM wp_mobo_products WHERE woo_product_id = (\\d+)/", $sql, $m ) ) {
			return $GLOBALS['t_guids'][ (int) $m[1] ] ?? null;
		}
		return null;
	}
}
$GLOBALS['wpdb'] = new T_WPDB();

require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-ordering-policy.php';
require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-revision-recovery.php';
require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-stock-policy.php';
require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-legacy-stock-repair.php';

$failures = 0;
function check( $cond, $label ) {
	global $failures;
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $cond ) {
		$failures++;
	}
}

$L   = 'Mobo_Core_Legacy_Stock_Repair';
$R   = 'Mobo_Core_Revision_Recovery';
$now = time();

function guid_of( $pid ) { return sprintf( '00000000-0000-0000-0000-%012d', $pid ); }
function answer_all() {
	$req = get_option( 'mobo_core_delta_full_snapshot_requests', array() );
	foreach ( $req as $g => $row ) {
		$req[ $g ]['answeredAt'] = absint( $row['at'] ) + 1;
	}
	$GLOBALS['t_options']['mobo_core_delta_full_snapshot_requests'] = $req;
}

// --- 1. scheduling (policy 3, 10.34.92)
$L::schedule( '' );
check( ! $L::due(), 'schedule: fresh install is not armed' );
$L::schedule( '10.34.92' );
check( ! $L::due(), 'schedule: 10.34.92 is not armed' );
$L::schedule( '10.34.91' );
check( $L::due(), 'schedule: upgrade from 10.34.91 is armed' );
$st = get_option( $L::STATE_OPTION );
check( 'requesting' === $st['phase'] && 0 === $st['cursor'] && '10.34.91' === $st['from'] && 3 === $st['policy'], 'schedule: initial state (policy 3)' );
$GLOBALS['t_options'][ $L::STATE_OPTION ]['cursor'] = 7;
$L::schedule( '10.33.95' );
check( 7 === get_option( $L::STATE_OPTION )['cursor'], 'schedule: a running policy-3 pass is left alone' );

/* A 10.34.90 (policy 1) pass still running on the site. */
$GLOBALS['t_options'] = array(
	$L::PENDING_OPTION => '1',
	$L::STATE_OPTION   => array( 'phase' => 'waiting', 'cursor' => 9000, 'open' => array( 'g1' => 5170 ), 'requested' => 135, 'answered' => 85, 'lastTickAt' => 123, 'scanDoneAt' => 456 ),
);
$L::schedule( '10.34.90' );
$st = get_option( $L::STATE_OPTION );
check( $L::due() && 3 === $st['policy'] && 'requesting' === $st['phase'] && 0 === $st['cursor'] && 0 === $st['lastTickAt'] && ! isset( $st['scanDoneAt'] ), 'schedule: running 10.34.90 pass switched to policy 3 from the start' );
check( array( 'g1' => 5170 ) === $st['open'] && 135 === $st['requested'] && 85 === $st['answered'], 'schedule: open requests and counters kept' );

/* A finished 10.34.90 (policy 1) pass: run again once, its report resolved. */
$GLOBALS['t_options']  = array( $L::RESULT_OPTION => array( 'completedAt' => 1, 'stillUnknown' => 2656 ) );
$GLOBALS['t_resolved'] = array();
$L::schedule( '10.34.90' );
check( $L::due() && 0 === get_option( $L::STATE_OPTION )['requested'] && 3 === get_option( $L::STATE_OPTION )['policy'], 'schedule: finished 10.34.90 pass re-armed (policy 3)' );
check( array( array( 'legacy_stock_unknown', 'site' ) ) === $GLOBALS['t_resolved'], 'schedule: the 10.34.90 report (parents + unlimited counted) is resolved' );

/* A finished 10.34.91 (policy 2) pass, as on griffin (2357 correct objects
 * reported because the no-op path kept their old tag): run once more. */
$GLOBALS['t_options']  = array( $L::RESULT_OPTION => array( 'completedAt' => 1, 'policy' => 2, 'stillUnknown' => 2357 ) );
$GLOBALS['t_resolved'] = array();
$L::schedule( '10.34.91' );
check( $L::due() && 3 === get_option( $L::STATE_OPTION )['policy'], 'schedule: finished 10.34.91 (policy 2) pass re-armed (policy 3)' );
check( array( array( 'legacy_stock_unknown', 'site' ) ) === $GLOBALS['t_resolved'], 'schedule: the 10.34.91 report (2357 stale tags) is resolved' );

/* A running 10.34.91 (policy 2) pass: switched to policy 3. */
$GLOBALS['t_options'] = array(
	$L::PENDING_OPTION => '1',
	$L::STATE_OPTION   => array( 'phase' => 'requesting', 'cursor' => 4000, 'open' => array(), 'requested' => 300, 'policy' => 2 ),
);
$L::schedule( '10.34.91' );
check( 3 === get_option( $L::STATE_OPTION )['policy'] && 0 === get_option( $L::STATE_OPTION )['cursor'] && 300 === get_option( $L::STATE_OPTION )['requested'], 'schedule: running policy-2 pass switched to policy 3 from the start' );

/* Finished under policy 3: never again. */
$GLOBALS['t_options'] = array( $L::RESULT_OPTION => array( 'completedAt' => 1, 'policy' => 3 ) );
$L::schedule( '10.34.80' );
check( ! $L::due(), 'schedule: never armed again after a policy-3 pass completed' );
$GLOBALS['t_options']  = array();
$GLOBALS['t_resolved'] = array();

// --- 2. pure backpressure
check( 50 === $L::free_slots( 0, 0 ), 'slots: empty window -> BATCH' );
check( 20 === $L::free_slots( 30, 100 ), 'slots: own window 30/50 -> 20' );
check( 0 === $L::free_slots( 50, 0 ), 'slots: own window full -> 0' );
check( 0 === $L::free_slots( 0, 800 ), 'slots: site has 800 open requests -> 0' );
check( 10 === $L::free_slots( 0, 790 ), 'slots: never above the global cap' );

// --- 3. pure open-window refresh
$state = array( 'open' => array( 'a' => 1, 'b' => 2, 'c' => 3, 'd' => 4 ), 'answered' => 0, 'expired' => 0 );
$req   = array(
	'a' => array( 'at' => $now - 100 ),                               /* still open */
	'b' => array( 'at' => $now - 100, 'answeredAt' => $now - 50 ),    /* answered */
	'c' => array( 'at' => $now - 8 * DAY_IN_SECONDS ),                /* TTL expired */
);                                                                    /* d: pruned */
$state = $L::refresh_open( $state, $req, $now );
check( array( 'a' => 1 ) === $state['open'], 'refresh: only the unanswered request stays open' );
check( 1 === $state['answered'] && 2 === $state['expired'], 'refresh: 1 answered, 2 expired/pruned' );

// --- 4. wait over
check( $L::wait_over( array( 'open' => array() ), $now ), 'wait: nothing open -> over' );
check( ! $L::wait_over( array( 'open' => array( 'a' => 1 ), 'lastRequestAt' => $now - 3600 ), $now ), 'wait: open + recent -> wait' );
check( $L::wait_over( array( 'open' => array( 'a' => 1 ), 'lastRequestAt' => $now - 3 * DAY_IN_SECONDS ), $now ), 'wait: open after WAIT_MAX -> over' );

// --- 5. end-to-end: 120 parent products (each with 2 tagged variations), one
//        simple product tagged in legacy postmeta only, one trashed parent, one
//        parent without GUID, and an already healed variation.
$GLOBALS['t_objects'] = array();
$GLOBALS['t_guids']   = array();
$id = 1000;
for ( $p = 0; $p < 120; $p++ ) {
	$pid = $id++;
	$GLOBALS['t_objects'][ $pid ] = array( 'type' => 'product', 'parent' => 0, 'status' => 'publish', 'em' => '', 'manage' => 'no', 'stock' => 'instock' );
	$GLOBALS['t_guids'][ $pid ]   = guid_of( $pid );
	for ( $v = 0; $v < 2; $v++ ) {
		$GLOBALS['t_objects'][ $id++ ] = array( 'type' => 'product_variation', 'parent' => $pid, 'status' => 'publish', 'em' => 'api-empty-stock', 'manage' => 'no', 'stock' => 'instock' );
	}
}
$GLOBALS['t_objects'][5000] = array( 'type' => 'product', 'parent' => 0, 'status' => 'publish', 'pm' => 'api-empty-stock', 'manage' => 'no', 'stock' => 'instock' );
$GLOBALS['t_guids'][5000]   = guid_of( 5000 );
$GLOBALS['t_objects'][5100] = array( 'type' => 'product', 'parent' => 0, 'status' => 'trash', 'em' => '', 'manage' => 'no', 'stock' => 'instock' );
$GLOBALS['t_objects'][5101] = array( 'type' => 'product_variation', 'parent' => 5100, 'status' => 'publish', 'em' => 'api-empty-stock', 'manage' => 'no', 'stock' => 'instock' );
$GLOBALS['t_objects'][5200] = array( 'type' => 'product', 'parent' => 0, 'status' => 'publish', 'em' => '', 'manage' => 'no', 'stock' => 'instock' );
$GLOBALS['t_objects'][5201] = array( 'type' => 'product_variation', 'parent' => 5200, 'status' => 'publish', 'em' => 'api-empty-stock', 'manage' => 'no', 'stock' => 'instock' );
$GLOBALS['t_objects'][5300] = array( 'type' => 'product', 'parent' => 0, 'status' => 'publish', 'em' => '', 'manage' => 'yes', 'stock' => 'outofstock' );
$GLOBALS['t_objects'][5301] = array( 'type' => 'product_variation', 'parent' => 5300, 'status' => 'publish', 'em' => 'api-stock', 'manage' => 'yes', 'stock' => 'outofstock' );
$GLOBALS['t_guids'][5300]   = guid_of( 5300 );
/* 10.34.75-10.34.90 "unknown" tags: a Source-unlimited simple product created out
 * of stock, and a variation whose last state was kept. */
$GLOBALS['t_objects'][6000] = array( 'type' => 'product', 'parent' => 0, 'status' => 'publish', 'em' => 'api-unknown-stock-new', 'manage' => 'no', 'stock' => 'outofstock' );
$GLOBALS['t_guids'][6000]   = guid_of( 6000 );
$GLOBALS['t_objects'][6100] = array( 'type' => 'product', 'parent' => 0, 'status' => 'publish', 'em' => '', 'manage' => 'no', 'stock' => 'instock' );
$GLOBALS['t_objects'][6101] = array( 'type' => 'product_variation', 'parent' => 6100, 'status' => 'publish', 'em' => 'api-unknown-stock-kept', 'manage' => 'no', 'stock' => 'instock' );
$GLOBALS['t_guids'][6100]   = guid_of( 6100 );

$L::schedule( '10.34.89' );

/* Gates. */
$GLOBALS['t_options']['mobo_core_db_version'] = '10.34.89';
check( 'waiting-stamp' === $L::maybe_tick(), 'gate: waits for the stamp' );
$GLOBALS['t_options']['mobo_core_db_version'] = '10.34.90';
Mobo_Core_Migration::$pending = true;
check( 'waiting-release-repairs' === $L::maybe_tick(), 'gate: waits for the release repairs' );
Mobo_Core_Migration::$pending = false;

/* Tick 1: 50 requests. */
check( 'requesting' === $L::maybe_tick(), 'tick 1: requesting' );
$req = $R::requests();
check( 50 === count( $req ), 'tick 1: exactly BATCH (50) snapshot requests' );
check( isset( $req[ guid_of( 1000 ) ] ) && 'legacy_empty_stock' === $req[ guid_of( 1000 ) ]['reason'], 'tick 1: first parent requested with reason legacy_empty_stock' );
check( 50 === count( $GLOBALS['t_behind'] ), 'tick 1: products marked behind (Sync Health)' );
check( array() === $GLOBALS['t_writes'], 'never writes product/variation meta (stock untouched)' );
check( 'throttled' === $L::maybe_tick(), 'tick: throttled inside TICK_INTERVAL' );

/* Window full: no new requests until answers arrive. */
check( 'requesting' === $L::tick( $now ), 'tick 2 (window full): still requesting' );
check( 50 === count( $R::requests() ), 'tick 2: no new requests while 50 are unanswered' );

/* Answers arrive. */
answer_all();
$L::tick( $now );
check( 100 === count( $R::requests() ), 'tick 3: next 50 after the answers' );
$s = $L::summary();
check( 50 === $s['answered'] && 50 === $s['open'] && 100 === $s['requested'], 'summary: 100 requested, 50 answered, 50 open' );

/* Global backpressure: the site already has 800 open requests. */
answer_all();
$big = $R::requests();
for ( $i = 0; $i < 800; $i++ ) {
	$big[ 'other-' . $i ] = array( 'at' => time(), 'reason' => 'other' );
}
$GLOBALS['t_options']['mobo_core_delta_full_snapshot_requests'] = $big;
$L::tick( $now );
check( 100 === absint( get_option( $L::STATE_OPTION )['requested'] ), 'backpressure: nothing added while the site has 800 open requests' );
foreach ( $big as $g => $row ) {
	if ( 0 === strpos( $g, 'other-' ) ) {
		unset( $big[ $g ] );
	}
}
$GLOBALS['t_options']['mobo_core_delta_full_snapshot_requests'] = $big;

/* Rest of the scan: 20 normal parents + 5000 (postmeta) + 5100 trash + 5200 no GUID + 6000 + 6100. */
$L::tick( $now );
$st = get_option( $L::STATE_OPTION );
check( 'waiting' === $st['phase'], 'scan finished -> waiting' );
check( 123 === $st['requested'], 'all 120 live parents + the postmeta-only product + the 2 "unknown" products requested' );
check( isset( $R::requests()[ guid_of( 6000 ) ] ) && isset( $R::requests()[ guid_of( 6100 ) ] ), 'api-unknown-stock-new / -kept objects are candidates too (policy 2)' );
check( isset( $R::requests()[ guid_of( 5000 ) ] ), 'legacy postmeta tag found (site not moved to custom tables)' );
check( 1 === $st['skipped'], 'trashed parent skipped' );
check( 1 === $st['noGuid'] && array( 5200 ) === $st['samplesNoGuid'], 'parent without GUID counted and sampled' );
check( ! isset( $R::requests()[ guid_of( 5300 ) ] ), 'healed product (api-stock) not requested' );
$per = array();
foreach ( $R::requests() as $g => $row ) {
	$per[ $g ] = true;
}
check( 123 === count( $per ), 'one request per parent product (variations deduped)' );

/* Still waiting while requests are open. */
check( 'waiting' === $L::tick( $now ), 'waiting while answers are pending' );

/* Snapshots applied: most converge (a number, or null = unlimited); 2 objects are
 * not refreshed, and a variable parent keeps an old tag (not counted). */
answer_all();
foreach ( $GLOBALS['t_objects'] as $oid => $o ) {
	if ( 'api-empty-stock' === ( $o['em'] ?? '' ) || 'api-empty-stock' === ( $o['pm'] ?? '' ) ) {
		$GLOBALS['t_objects'][ $oid ]['em']     = isset( $o['em'] ) ? 'api-stock' : '';
		$GLOBALS['t_objects'][ $oid ]['pm']     = isset( $o['pm'] ) ? 'api-stock' : '';
		$GLOBALS['t_objects'][ $oid ]['manage'] = 'yes';
		$GLOBALS['t_objects'][ $oid ]['stock']  = 'outofstock';
	}
}
foreach ( array( 6000, 6101 ) as $oid ) {
	$GLOBALS['t_objects'][ $oid ]['em']    = 'api-unlimited-stock';
	$GLOBALS['t_objects'][ $oid ]['stock'] = 'instock';
}
$GLOBALS['t_objects'][1000]['em'] = 'api-empty-stock'; /* variable parent: stock follows its variations */
$GLOBALS['t_objects'][1001]['em'] = 'api-unknown-stock-kept';
$GLOBALS['t_objects'][1001]['manage'] = 'no';
$GLOBALS['t_objects'][1001]['stock'] = 'instock';
$GLOBALS['t_objects'][5201]['em'] = 'api-empty-stock';
$GLOBALS['t_objects'][5201]['manage'] = 'no';
$GLOBALS['t_objects'][5201]['stock'] = 'instock';
$GLOBALS['t_objects'][5101]['em'] = 'api-empty-stock'; /* parent trashed: not counted */
$GLOBALS['t_objects'][5101]['status'] = 'trash';

check( 'complete' === $L::tick( $now ), 'complete after every answer' );
check( ! $L::due() && false === get_option( $L::STATE_OPTION, false ), 'pending + state removed' );
$res = get_option( $L::RESULT_OPTION );
check( 2 === $res['stillUnknown'] && array( 1001, 5201 ) === $res['samples'], 'result: 2 objects not refreshed (kept and legacy tag); variable parent and unlimited ones not counted' );
check( 3 === $res['policy'], 'result: stored with policy 3' );
check( 1 === count( $GLOBALS['t_problems'] ) && 'legacy_stock_unknown' === $GLOBALS['t_problems'][0][0], 'report: one site-level problem recorded' );
$pa = $GLOBALS['t_problems'][0][1];
check( 'warn' === $pa['severity'] && 'preexisting' === $pa['origin'] && 2 === $pa['data']['count'], 'report: warn, preexisting, count 2 (report only)' );
check( 'not-pending' === $L::maybe_tick(), 'runs once: no-op after completion' );
check( 'complete' === $L::summary()['phase'] && 2 === $L::summary()['stillUnknown'], 'summary after completion' );
check( array() === $GLOBALS['t_writes'], 'whole run: stock never written locally' );

// --- 6. clean finish resolves the problem; read error keeps the state
$GLOBALS['t_options']  = array( 'mobo_core_db_version' => '10.34.90' );
$GLOBALS['t_problems'] = array();
$GLOBALS['t_objects']  = array( 7000 => array( 'type' => 'product', 'parent' => 0, 'status' => 'publish', 'em' => 'api-stock', 'manage' => 'yes', 'stock' => 'instock' ) );
$L::schedule( '10.34.85' );
$GLOBALS['wpdb']->fail = true;
check( 'read-error' === $L::tick( $now ), 'read error: reported, state kept' );
check( $L::due() && 0 === get_option( $L::STATE_OPTION )['cursor'], 'read error: cursor unchanged' );
$GLOBALS['wpdb']->fail = false;
$L::tick( $now );
check( 'complete' === $L::tick( $now ), 'nothing tagged: completes' );
check( array() === $GLOBALS['t_problems'] && array( array( 'legacy_stock_unknown', 'site' ) ) === array_slice( $GLOBALS['t_resolved'], -1 ), 'clean finish resolves the problem' );

// --- 7. source wiring
$base = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
$mig  = file_get_contents( $base . 'class-mobo-core-migration.php' );
$cron = file_get_contents( $base . 'class-mobo-core-cron-runner.php' );
check( 2 === substr_count( $mig, 'self::apply_103490_legacy_stock_repair_schedule(' ), 'wiring: scheduled on both migration paths' );
check( false === strpos( substr( $mig, strpos( $mig, 'function deferred_release_repairs_pending' ), 1500 ), 'Legacy_Stock_Repair' ), 'wiring: NOT a deferred release repair (never holds the migration open)' );
check( false !== strpos( $cron, 'Mobo_Core_Legacy_Stock_Repair::maybe_tick()' ) && false !== strpos( $cron, "'legacy-stock-repair'" ), 'wiring: ticks from the real cron runner' );
check( false !== strpos( $mig, "'legacyStock' => class_exists( 'Mobo_Core_Legacy_Stock_Repair' )" ), 'wiring: progress in migration diagnostics' );
$src = file_get_contents( $base . 'class-mobo-core-legacy-stock-repair.php' );
check( false === strpos( $src, 'set_stock' ) && false === strpos( $src, '_manage_stock\', ' ) && false === strpos( $src, 'update_post_meta' ), 'source: the repair has no stock write' );

// --- 8. 10.34.91 policy: a Source null is unlimited (Portal D3, owner decision)
$S = 'Mobo_Core_Stock_Policy';
$n = $S::natural_state( null, false, array(), true );
check( false === $n['manage'] && null === $n['qty'] && 'instock' === $n['status'] && 'api-unlimited-stock' === $n['source'], 'policy: Source null on a NEW object => unlimited, in stock' );
$n = $S::natural_state( null, true, array( 'manage' => true, 'qty' => 0, 'status' => 'outofstock' ), true );
check( false === $n['manage'] && 'instock' === $n['status'] && 'api-unlimited-stock' === $n['source'], 'policy: Source null on an EXISTING sold-out object => unlimited, in stock' );
$n = $S::natural_state( 0, true, array(), true );
check( true === $n['manage'] && 0 === $n['qty'] && 'outofstock' === $n['status'], 'policy: a number always wins (0 = out of stock)' );
$n = $S::natural_state( null, false, array() );
check( 'outofstock' === $n['status'] && 'api-unknown-stock-new' === $n['source'], 'policy: ABSENT field on a new object stays unknown => out of stock' );
$n = $S::natural_state( null, true, array( 'manage' => true, 'qty' => 4, 'status' => 'instock' ) );
check( 4 === $n['qty'] && 'api-unknown-stock-kept' === $n['source'], 'policy: ABSENT field on an existing object keeps the last state' );
check( array( 'manage' => false, 'qty' => null, 'status' => 'outofstock' ) === $S::persisted_state( $S::natural_state( null, true, array(), true ), true ), 'policy: Source-hidden unlimited object is still persisted out of stock' );

$ps = file_get_contents( $base . 'class-mobo-core-product-sync.php' );
check( 3 === substr_count( $ps, 'apply_api_stock( $product, null, false )' ) + substr_count( $ps, 'apply_api_stock( $variation, null, false )' ), 'sync: the 3 absent-field paths pass present=false (unknown)' );
check( 0 === preg_match( '/apply_api_stock\( \$[a-z]+, null \)/', $ps ), 'sync: no other call passes null as "absent"' );
check( false !== strpos( $ps, "\$unlimited = (bool) \$present && ( null === \$stock || '' === \$stock );" ), 'sync: a present null/empty stock is unlimited' );
check( false !== strpos( $ps, 'null === $normalized );' ), 'sync: read-side convergence uses the same unlimited rule' );
check( false !== strpos( $ps, "make_variable_parent_unmanaged( \$product );\n\t\t\t\$this->delete_product_meta_if_present( \$product, '_mobo_stock_update_source' );" ), 'sync: an old stock tag on a variable parent is removed' );

// --- 9. 10.34.92: the no-op paths refresh the stock tag (stock already verified)
check( false !== strpos( $ps, "\$this->cleanup_stock_diagnostic_meta_fast( \$variation_id, \$data );\n\t\t\t\t\$this->refresh_stock_source_tag_fast( \$variation_id, \$data, false );" ), 'no-op: variation path refreshes the tag' );
check( false !== strpos( $ps, "if ( ! \$this->variant_stream_newer ) {\n\t\t\t\t\t\$this->refresh_stock_source_tag_fast( \$product_id, \$data, \$product->is_type( 'variable' ) );" ), 'no-op: product path refreshes the tag only when its stock was verified (variable parent: tag removed)' );
check( false !== strpos( $ps, "\$this->store_simple_variant_identity_meta_fast( \$product_id, \$variant_data, \$product_guid );\n\t\t\t\$this->refresh_stock_source_tag_fast( \$product_id, \$variant_data, false );" ), 'no-op: simple-variant path refreshes the tag' );
$fn = substr( $ps, strpos( $ps, 'private function refresh_stock_source_tag_fast' ), 1400 );
check( false !== strpos( $fn, 'Mobo_Core_Stock_Policy::SOURCE_UNLIMITED' ) && false !== strpos( $fn, 'Mobo_Core_Stock_Policy::SOURCE_NUMERIC' ), 'no-op: null -> api-unlimited-stock, number -> api-stock' );
check( false !== strpos( $fn, "if ( ! \$present ) {\n\t\t\treturn;" ) && false !== strpos( $fn, 'should_update_stock()' ), 'no-op: absent stock or stock updates off -> tag untouched' );
check( false === strpos( $fn, 'set_stock' ) && false === strpos( $fn, '_manage_stock' ) && false === strpos( $fn, '_stock_status' ), 'no-op: only the tag is written, never stock' );

echo PHP_EOL . ( 0 === $failures ? 'ALL PASS' : $failures . ' FAILURE(S)' ) . PHP_EOL;
exit( 0 === $failures ? 0 : 1 );
