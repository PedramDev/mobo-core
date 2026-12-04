<?php
/**
 * Batch H (fix-sync-stuck-1122): two bugs real 10.33.67 customers hit.
 *
 *  [1] Product_Type_Policy: a failed Variable read-back gets ONE targeted
 *      repair (term rewrite / type-cache drop) and full evidence; a filter that
 *      overrides the type is reported as a plugin conflict naming the callback.
 *  [2] Retry classification: the type-conversion wording is transient.
 *      Inherited 10.33.67 runs are expired by batch A (not unfrozen here); a run
 *      stopped by a run-level error is reported to the problem registry.
 *  [3] Detector "Mobo product with variants still Simple and incomplete"
 *      (real SQL on SQLite).
 *  [4] Manual sync never freezes on one product: lastError stays empty,
 *      bounded counter-and-isolate at every product-level failure site, an
 *      in-flight marker counts fatals, watchdog/shutdown-guard/admin wiring.
 *
 * Run: php tests-dev/sync-stuck-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'HOUR_IN_SECONDS', 3600 );

$failures = 0; $checks = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $failures++; }
}

/* ---------- minimal WordPress / WooCommerce doubles for the type policy ---------- */
class WP_Error {
	private $c; private $m; private $d;
	public function __construct( $c = '', $m = '', $d = null ) { $this->c = $c; $this->m = $m; $this->d = $d; }
	public function get_error_code() { return $this->c; }
	public function get_error_message() { return $this->m; }
	public function get_error_data() { return $this->d; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function add_filter() { return true; }
function remove_filter() { return true; }
function clean_object_term_cache( $id, $t ) {}
function clean_post_cache( $id ) {}
function wp_cache_delete( $k, $g = '' ) { $GLOBALS['cache_deleted'][] = $g . ':' . $k; return true; }

$GLOBALS['world'] = array();
function world( $k, $d = null ) { return array_key_exists( $k, $GLOBALS['world'] ) ? $GLOBALS['world'][ $k ] : $d; }
function wp_get_object_terms( $id, $tax, $args ) { return array( world( 'raw', 'simple' ) ); }
function wp_set_object_terms( $id, $term, $tax, $append ) {
	$GLOBALS['world']['termWrites'] = world( 'termWrites', 0 ) + 1;
	if ( world( 'termWriteFails' ) ) { return new WP_Error( 'db_insert_error', 'Could not insert term relationship' ); }
	$GLOBALS['world']['raw'] = $term;
	return array( 1 );
}
class WC_Cache_Helper {
	public static function invalidate_cache_group( $g ) { $GLOBALS['world']['invalidated'][] = $g; if ( 'products' === $g ) { $GLOBALS['world']['factoryCacheStale'] = false; } }
	public static function get_cache_prefix( $g ) { return 'p_'; }
}
class WC_Product_Factory {
	public static function get_product_type( $id ) {
		if ( world( 'filterOverride' ) ) { return 'simple'; }
		if ( world( 'factoryCacheStale' ) ) { return 'simple'; }
		return world( 'raw', 'simple' );
	}
}
class WC_Product { protected $id; public function __construct( $id = 0 ) { $this->id = $id; } public function get_id() { return $this->id; } }
class WC_Product_Simple extends WC_Product {}
class WC_Product_Variable extends WC_Product_Simple {
	public function save() {
		$GLOBALS['world']['saves'] = world( 'saves', 0 ) + 1;
		$GLOBALS['world']['raw'] = world( 'saveLosesTerm' ) ? 'simple' : 'variable';
		return $this->id;
	}
}
function wc_get_product( $id ) { return 'variable' === WC_Product_Factory::get_product_type( $id ) ? new WC_Product_Variable( $id ) : new WC_Product_Simple( $id ); }
class Mobo_Core_Logger {
	public static $lines = array();
	public static function warning( $m, $c = array() ) { self::$lines[] = array( 'warning', $m, $c ); }
	public static function error( $m, $c = array() ) { self::$lines[] = array( 'error', $m, $c ); }
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-product-type-policy.php';
$TP = 'Mobo_Core_Product_Type_Policy';

/* ------------------------------------------------------------------ */
echo "\n[1] product type conversion: repair once, full evidence, plugin conflict\n";
$GLOBALS['world'] = array( 'raw' => 'simple' );
$r = $TP::to_variable( 131922 );
check( $r instanceof WC_Product_Variable && 1 === world( 'saves' ) && 0 === world( 'termWrites', 0 ), 'normal conversion: one save, no repair' );

$GLOBALS['world'] = array( 'raw' => 'simple', 'saveLosesTerm' => true );
Mobo_Core_Logger::$lines = array();
$r = $TP::to_variable( 131922 );
check( $r instanceof WC_Product_Variable && 1 === world( 'termWrites' ), 'term write lost by WooCommerce (bug 1): product_type term rewritten once -> Variable persists' );
check( ! empty( Mobo_Core_Logger::$lines ) && 'warning' === Mobo_Core_Logger::$lines[0][0] && 'rewrite_product_type_term' === Mobo_Core_Logger::$lines[0][2]['repair']['action'], 'repair logged with its evidence (first-attempt rawTypes/factory/class + action)' );

$GLOBALS['world'] = array( 'raw' => 'simple', 'saveLosesTerm' => true, 'termWriteFails' => true );
$GLOBALS['wpdb'] = (object) array( 'last_error' => "Duplicate entry for key 'PRIMARY'" );
Mobo_Core_Logger::$lines = array();
$r = $TP::to_variable( 131922 );
$d = is_wp_error( $r ) ? $r->get_error_data() : array();
check( is_wp_error( $r ) && 'mobo_core_variable_product_save_failed' === $r->get_error_code(), 'term write itself fails: still an error (never a false success)' );
check( false !== strpos( $r->get_error_message(), 'raw=simple factory=simple class=WC_Product_Simple saved=131922' ) && false !== strpos( $r->get_error_message(), 'term=wp_error:db_insert_error' ) && false !== strpos( $r->get_error_message(), 'db=Duplicate entry' ), 'message carries the evidence (raw/factory/class/saved/term/db error) wherever callers store it' );
check( isset( $d['firstAttempt'], $d['repair'], $d['filterCallbacks'], $d['dbError'] ) && 'error' === Mobo_Core_Logger::$lines[0][0], 'WP_Error data + Logger error keep firstAttempt, repair, filter callbacks, DB error' );

$GLOBALS['world'] = array( 'raw' => 'simple', 'factoryCacheStale' => true );
$GLOBALS['wpdb'] = (object) array( 'last_error' => '' );
$r = $TP::to_variable( 7 );
check( $r instanceof WC_Product_Variable && in_array( 'products', world( 'invalidated', array() ), true ), 'raw term right but WooCommerce type cache stale: cache dropped, re-read succeeds' );

$GLOBALS['world'] = array( 'raw' => 'simple', 'filterOverride' => true );
$GLOBALS['wp_filter'] = array( 'woocommerce_product_type_query' => (object) array( 'callbacks' => array( 10 => array( array( 'function' => array( 'Some_Bundle_Plugin', 'force_type' ) ) ) ) ) );
$r = $TP::to_variable( 8 );
check( is_wp_error( $r ) && true === $r->get_error_data()['pluginConflict'], 'raw term right but a filter answers "simple": reported as a plugin conflict' );
check( false !== strpos( $r->get_error_message(), 'تداخل افزونه' ) && false !== strpos( $r->get_error_message(), 'Some_Bundle_Plugin::force_type' ), 'Persian conflict message names the callback' );
check( array( 'woocommerce_product_type_query:Some_Bundle_Plugin::force_type' ) === $TP::type_filter_callbacks(), 'type_filter_callbacks() lists third-party type overrides' );
unset( $GLOBALS['wp_filter'] );

/* ------------------------------------------------------------------ */
echo "\n[2] retry classification\n";
$store = file_get_contents( $inc . 'class-mobo-core-sync-event-store.php' );
check( false !== strpos( $store, "'durably saved', 'did not persist'," ), 'event store: type-conversion read-back failures get the long transient retry' );
$mig = file_get_contents( $inc . 'class-mobo-core-migration.php' );
check( false === strpos( $mig, 'unfreeze_inherited_sync_run' ), 'no batch H unfreeze of inherited 10.33.67 runs: batch A expires them and hands their products to targeted convergence' );

echo "\n[2b] a run stopped by a run-level error is reported once and resolved when it clears\n";
eval( 'final class Mobo_Core_Problem_Report { public static $log = array(); public static function record( $c, $a ) { self::$log[] = array( "record", $c, $a ); return "x"; } public static function resolve( $c, $k, $cid = 0 ) { self::$log[] = array( "resolve", $c, (string) $k ); return 1; } public static function open_items( $n ) { return array(); } }' );
$ps_src = file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$fn     = substr( $ps_src, strpos( $ps_src, "\tprivate function report_sync_run_stop( &\$state ) {" ) );
$fn     = substr( $fn, 0, strpos( $fn, "\n\t}\n" ) + 3 );
eval( 'final class T_Run { const RUN_STOP_PROBLEM = "sync_run_stopped"; public function go( &$s ) { $this->report_sync_run_stop( $s ); } ' . $fn . ' }' );
$run   = new T_Run();
$state = array( 'status' => 'running', 'syncId' => 's1', 'repairMode' => true, 'lastError' => 'Repair integrity service is unavailable.', 'currentProductGuid' => 'g-1', 'currentProductId' => 7 );
$run->go( $state );
$run->go( $state );
$log = Mobo_Core_Problem_Report::$log;
check( 1 === count( $log ) && 'record' === $log[0][0] && 'sync_run_stopped' === $log[0][1] && 'queue' === $log[0][2]['scope'] && 'sync' === $log[0][2]['object_type'] && ! isset( $log[0][2]['object_id'] ) && 1 === $state['runStopReported'], 'stopped run -> one sync_run_stopped item (site-level, scope queue), not one per checkpoint' );
check( 'g-1' === $log[0][2]['data']['currentProductGuid'] && 's1' === $log[0][2]['data']['syncId'] && 'Repair integrity service is unavailable.' === $log[0][2]['detail'], '...with the run, its current product and the error' );
$state['lastError'] = '';
$run->go( $state );
check( 2 === count( Mobo_Core_Problem_Report::$log ) && array( 'resolve', 'sync_run_stopped', 'site' ) === Mobo_Core_Problem_Report::$log[1] && ! isset( $state['runStopReported'] ), 'error cleared (resume / integrity slice ok) -> resolved' );
$state = array( 'status' => 'cancelled', 'lastError' => 'x', 'runStopReported' => 1 );
$run->go( $state );
check( 3 === count( Mobo_Core_Problem_Report::$log ) && 'resolve' === Mobo_Core_Problem_Report::$log[2][0], 'run cancelled/expired -> resolved even with a leftover lastError' );
$state = array( 'status' => 'needs_attention', 'lastError' => 'Repair parent identity conflicts: 2 unresolved product(s).', 'repairParentConflictCount' => 2 );
$run->go( $state );
check( 4 === count( Mobo_Core_Problem_Report::$log ) && 2 === Mobo_Core_Problem_Report::$log[3][2]['data']['repairParentConflictCount'], 'Repair ending with unresolved parent conflicts -> reported' );
check( false !== strpos( $ps_src, "\t\t\$this->report_sync_run_stop( \$state );\n\t\t\$state['updatedAt'] = time();" ) && false !== strpos( $ps_src, "/* A new generation replaces whatever stopped run was reported. */\n\t\t\tMobo_Core_Problem_Report::resolve( self::RUN_STOP_PROBLEM, 'site' );" ), 'wired into save_manual_sync_state() (every checkpoint) and resolved on a new start' );

/* ------------------------------------------------------------------ */
echo "\n[3] detector: Mobo variable product still Simple and incomplete (SQLite)\n";
require __DIR__ . '/sqlite-wpdb-stub.php';
$db = new Sqlite_Test_WPDB();
$db->pdo->exec( 'CREATE TABLE wp_terms (term_id INTEGER PRIMARY KEY, slug TEXT)' );
$db->pdo->exec( 'CREATE TABLE wp_term_taxonomy (term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy TEXT)' );
$db->pdo->exec( 'CREATE TABLE wp_term_relationships (object_id INTEGER, term_taxonomy_id INTEGER)' );
$db->pdo->exec( 'CREATE TABLE wp_mobo_product_map (id INTEGER PRIMARY KEY, connection_id INTEGER NOT NULL DEFAULT 0, remote_guid TEXT, wp_post_id INTEGER, object_type TEXT, parent_remote_guid TEXT, sync_incomplete INTEGER)' );
$db->pdo->exec( "INSERT INTO wp_terms VALUES (1,'simple'),(2,'variable')" );
$db->pdo->exec( "INSERT INTO wp_term_taxonomy VALUES (1,1,'product_type'),(2,2,'product_type')" );
$db->pdo->exec( 'CREATE TABLE wp_mobo_products (id INTEGER PRIMARY KEY, connection_id INTEGER NOT NULL DEFAULT 0, product_guid TEXT, woo_product_id INTEGER, simple_variant_guid TEXT NULL)' );
$db->pdo->exec( 'CREATE TABLE wp_mobo_variants (id INTEGER PRIMARY KEY, connection_id INTEGER NOT NULL DEFAULT 0, variant_guid TEXT, product_guid TEXT)' );
/* Review 4 (griffinstore: 494 false reports): seed products with explicit
 * evidence. o: type, incomplete (map), incompleteMeta, attr (Mobo-written
 * is_variation=1 attributes), vars (live variations), vmap (variation map rows,
 * connection), variants (Source variant rows: count, connection), simpleMeta
 * (_mobo_simple_variant_mapped=1), simpleGuid (mobo_products.simple_variant_guid),
 * cids (product map rows per connection). */
$add = static function ( $id, $o ) use ( $db ) {
	$o = array_merge( array( 'type' => 'simple', 'incomplete' => 1, 'incompleteMeta' => 0, 'attr' => true, 'vars' => 0, 'vmap' => array(), 'variants' => array(), 'simpleMeta' => false, 'simpleGuid' => false, 'cids' => array( 1 ) ), $o );
	$db->pdo->exec( "INSERT INTO wp_posts (ID, post_type, post_status) VALUES ($id, 'product', 'publish')" );
	$db->pdo->exec( "INSERT INTO wp_term_relationships VALUES ($id, " . ( 'simple' === $o['type'] ? 1 : 2 ) . ')' );
	foreach ( $o['cids'] as $cid ) { $db->pdo->exec( "INSERT INTO wp_mobo_product_map (connection_id, remote_guid, wp_post_id, object_type, parent_remote_guid, sync_incomplete) VALUES ($cid, 'g$id', $id, 'product', '', {$o['incomplete']})" ); }
	if ( $o['incompleteMeta'] ) { $db->pdo->exec( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES ($id, 'mobo_sync_incomplete', '1')" ); }
	if ( $o['attr'] ) { $db->pdo->exec( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES ($id, '_product_attributes', 'a:1:{s:8:\"pa_color\";a:2:{s:12:\"is_variation\";i:1;s:10:\"is_visible\";i:1;}}')" ); }
	for ( $i = 1; $i <= $o['vars']; $i++ ) { $db->pdo->exec( 'INSERT INTO wp_posts (ID, post_type, post_status, post_parent) VALUES (' . ( $id * 10 + $i ) . ", 'product_variation', 'publish', $id)" ); }
	foreach ( $o['vmap'] as $n => $cid ) { $db->pdo->exec( "INSERT INTO wp_mobo_product_map (connection_id, remote_guid, wp_post_id, object_type, parent_remote_guid, sync_incomplete) VALUES ($cid, 'v$id-$n', 0, 'variation', 'g$id', 0)" ); }
	foreach ( $o['variants'] as $n => $cid ) { $db->pdo->exec( "INSERT INTO wp_mobo_variants (connection_id, variant_guid, product_guid) VALUES ($cid, 'sv$id-$n', 'g$id')" ); }
	if ( $o['simpleMeta'] ) { $db->pdo->exec( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES ($id, '_mobo_simple_variant_mapped', '1')" ); }
	if ( false !== $o['simpleGuid'] || ! empty( $o['variants'] ) ) { $db->pdo->exec( "INSERT INTO wp_mobo_products (connection_id, product_guid, woo_product_id, simple_variant_guid) VALUES (1, 'g$id', $id, " . ( $o['simpleGuid'] ? "'sv$id-0'" : 'NULL' ) . ')' ); }
};
$db->pdo->exec( 'ALTER TABLE wp_posts ADD COLUMN post_parent INTEGER DEFAULT 0' );
/* Really stuck (positive evidence). */
$add( 131922, array( 'variants' => array( 1, 1, 1 ) ) );                        // bazhirca case: 3 Source variants, no children
$add( 200, array( 'attr' => false, 'vmap' => array( 1, 1 ) ) );                 // Mobo variation map rows, no children
$add( 700, array( 'cids' => array( 0 ), 'vmap' => array( 0 ) ) );               // legacy Connection 0 rows, variation map rows under 0
/* Not this bug / not candidates. */
$add( 132353, array( 'attr' => false ) );                                         // incomplete simple, no evidence
$add( 300, array( 'incomplete' => 0, 'variants' => array( 1, 1 ) ) );            // complete
$add( 400, array( 'type' => 'variable', 'variants' => array( 1, 1 ) ) );         // already Variable
$add( 500, array( 'vars' => 2, 'variants' => array( 1, 1 ) ) );                  // has children
/* Plain simple Mobo products (griffinstore): Mobo-written is_variation=1 attributes, incomplete. */
$add( 600, array( 'simpleMeta' => true, 'simpleGuid' => true, 'variants' => array( 1 ) ) );                 // fully mapped simple
$add( 601, array( 'incomplete' => 0, 'incompleteMeta' => 1 ) );                                              // attributes only, meta-incomplete
$add( 602, array( 'variants' => array( 1 ) ) );                                                              // not yet simple-mapped, ONE Source variant
$add( 603, array( 'cids' => array( 0, 1 ), 'variants' => array( 1 ) ) );                                     // legacy Connection 0 + 1 rows (migration)
$add( 604, array( 'cids' => array( 0 ) ) );                                                                  // legacy Connection 0 only, attributes only
$add( 605, array( 'simpleMeta' => true, 'vmap' => array( 1, 1 ) ) );                                         // Source made it simple: stale variation map rows
$add( 606, array( 'simpleGuid' => true, 'variants' => array( 1, 1, 1 ) ) );                                  // simple_variant_guid set, stale variant rows
$add( 607, array( 'variants' => array( 2, 2 ) ) );                                                           // two variants of ANOTHER Connection
$add( 608, array( 'cids' => array( 0 ), 'vmap' => array( 1 ), 'variants' => array( 1, 1 ) ) );               // legacy 0 map row, evidence only under 1
if ( ! function_exists( 'get_option' ) ) { function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_opts'] ?? array() ) ? $GLOBALS['t_opts'][ $k ] : $d; } }
if ( ! function_exists( 'update_option' ) ) { function update_option( $k, $v, $a = null ) { $GLOBALS['t_opts'][ $k ] = $v; return true; } }
require $inc . 'class-mobo-core-stuck-variable-detector.php';
require_once $inc . 'class-mobo-core-source-brand.php';
$sql_runs = static function ( $tables ) use ( $db ) {
	foreach ( array( 0, 1, 2 ) as $cid ) {
		$st = $db->pdo->query( Mobo_Core_Stuck_Variable_Detector::sql( 'wp_', 100, $cid, $tables ) );
		check( false !== $st, '  pre-selection SQL runs for Connection ' . $cid . ( '' === $tables['variants'] ? ' (custom tables missing)' : '' ) . ( false === $st ? ': ' . implode( ' ', $db->pdo->errorInfo() ) : '' ) );
	}
};
$saved_wpdb = $GLOBALS['wpdb'] ?? null;
$GLOBALS['wpdb'] = $db;
$keys = static function () { $out = array(); foreach ( Mobo_Core_Stuck_Variable_Detector::find_rows( 1000 ) as $r ) { $out[] = $r['cid'] . ':' . $r['id']; } sort( $out ); return $out; };
$sql_runs( array( 'products' => 'wp_mobo_products', 'variants' => 'wp_mobo_variants' ) );
$after = $keys();
check( array( '0:700', '1:131922', '1:200' ) === $after, 'after the migration: exactly the products with positive evidence (' . implode( ',', $after ) . ')' );
$db->pdo->exec( 'ALTER TABLE wp_mobo_products RENAME TO off_mobo_products' );
$db->pdo->exec( 'ALTER TABLE wp_mobo_variants RENAME TO off_mobo_variants' );
check( array( 'products' => '', 'variants' => '' ) === Mobo_Core_Stuck_Variable_Detector::state_tables(), '  custom tables detected as missing (migration not done yet)' );
$sql_runs( array( 'products' => '', 'variants' => '' ) );
$during = $keys();
$db->pdo->exec( 'ALTER TABLE off_mobo_products RENAME TO wp_mobo_products' );
$db->pdo->exec( 'ALTER TABLE off_mobo_variants RENAME TO wp_mobo_variants' );
check( array( '0:700', '1:200' ) === $during, 'during the migration (no custom tables): only Mobo variation map evidence (' . implode( ',', $during ) . ')' );
$plain = array_values( array_filter( array_merge( $after, $during ), static function ( $k ) { $id = (int) substr( $k, strpos( $k, ':' ) + 1 ); return $id >= 600 && $id < 700; } ) );
check( array() === $plain, 'plain simple Mobo products (is_variation attributes, incomplete, legacy Connection 0 rows, one Source variant, stale evidence after Source made them simple, other Connection) -> 0 candidates' );
/* Paging: 1100 plain incomplete simple products ahead of one real candidate. */
$db->pdo->beginTransaction();
for ( $i = 10001; $i <= 11100; $i++ ) { $add( $i, array() ); }
$add( 11101, array( 'attr' => false, 'vmap' => array( 1 ) ) );
$db->pdo->commit();
$GLOBALS['t_opts'] = array();
$paged = $keys();
check( in_array( '1:11101', $paged, true ) && ! array_filter( $paged, static function ( $k ) { $id = (int) substr( $k, 2 ); return $id >= 10001 && $id <= 11100; } ), 'pre-selection pages past 1100 plain products to the real candidate (bounded pages), none of the plain ones listed' );
/* Review 5: rotating pre-selection cursor - 6000 plain incomplete products ahead of one real candidate
 * (beyond 5 x 1000 per refresh): reached by a later refresh, clocks outside the scanned range kept. */
$db->pdo->beginTransaction();
for ( $i = 20001; $i <= 26000; $i++ ) { $add( $i, array() ); }
$add( 26001, array( 'attr' => false, 'vmap' => array( 1 ) ) );
$db->pdo->commit();
$GLOBALS['t_opts'] = array();
$first  = $keys();
$cursor = $GLOBALS['t_opts'][ Mobo_Core_Stuck_Variable_Detector::PRESELECT_CURSOR_OPTION ][1] ?? 0;
check( ! in_array( '1:26001', $first, true ) && $cursor > 0, 'refresh 1: 5 pages examined, the candidate beyond them not yet reached, cursor kept (' . $cursor . ')' );
check( Mobo_Core_Stuck_Variable_Detector::was_scanned( 1, 200 ) && ! Mobo_Core_Stuck_Variable_Detector::was_scanned( 1, 26001 ), '  scanned ranges: product 200 examined, 26001 not (its clock is not pruned)' );
$second = $keys();
check( in_array( '1:26001', $second, true ), 'refresh 2 resumes from the cursor and reaches the candidate beyond 5000 incomplete products' );
$third = $keys();
check( in_array( '1:200', $third, true ) || in_array( '1:200', $second, true ), '  and wraps around to the start again' );
/* Review 5 (ghaborg on 520870b): the one automatic re-queue after the stamp must request snapshots
 * (Sync Health behind -> convergence targets) ONLY for candidates with positive evidence, bounded. */
if ( ! function_exists( 'update_post_meta' ) ) { function update_post_meta( $id, $k, $v ) { $GLOBALS['t_meta'][ $id ][ $k ] = $v; return true; } }
if ( ! function_exists( 'delete_transient' ) ) { function delete_transient( $k ) { return true; } }
if ( ! class_exists( 'Mobo_Core_Revision_Recovery' ) ) { eval( 'final class Mobo_Core_Revision_Recovery { public static $asked = array(); public static function requests() { return array(); } public static function request_full_snapshot( $g, $id, $r ) { self::$asked[] = $g; return true; } }' ); }
$GLOBALS['t_opts'] = array();
Mobo_Core_Revision_Recovery::$asked = array();
$done  = Mobo_Core_Stuck_Variable_Detector::auto_requeue_once();
$asked = Mobo_Core_Revision_Recovery::$asked;
$plain_asked = array_values( array_filter( $asked, static function ( $g ) { $id = (int) substr( $g, 1 ); return ( $id >= 600 && $id < 700 ) || ( $id >= 10001 && $id <= 11100 ) || ( $id >= 20001 && $id <= 26000 ); } ) );
check( array() === $plain_asked && count( $asked ) === $done && $done <= Mobo_Core_Stuck_Variable_Detector::AUTO_REQUEUE_MAX, 'auto re-queue after the stamp: 0 snapshot requests for the 7100+ plain simple products, bounded (' . $done . ' requested: ' . implode( ',', array_slice( $asked, 0, 8 ) ) . ')' );
check( in_array( 'g131922', $asked, true ) || in_array( 'g200', $asked, true ) || in_array( 'g11101', $asked, true ), '  products with positive evidence are still requested' );
$GLOBALS['wpdb'] = $saved_wpdb;
$src_sql = Mobo_Core_Stuck_Variable_Detector::sql( 'wp_', 100, 1 );
check( false === strpos( $src_sql, 'is_variation' ) && false !== strpos( $src_sql, "s.meta_key = '_mobo_simple_variant_mapped'" ) && false !== strpos( $src_sql, 'sp.woo_product_id = p.ID' ), 'is_variation attributes are no evidence; products the Source made simple are excluded' );
check( false !== strpos( file_get_contents( $inc . 'class-mobo-core-stuck-variable-detector.php' ), "update_post_meta( \$id, '_mobo_desired_state_rebuild_pending', '1' );" ), 're-queue requests a full snapshot (never deletes)' );

/* ------------------------------------------------------------------ */
echo "\n[4] manual sync never freezes on one product\n";
$ps = file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$iso = substr( $ps, strpos( $ps, 'private function isolate_failed_parent_product(' ), 4000 );
check( false === strpos( $iso, "\$state['lastError']   = \$message;" ) && false !== strpos( $iso, "\$state['lastItemError']     = \$message;" ), 'parent upsert retry keeps lastError empty (message in lastItemError)' );
check( false !== strpos( $ps, "throw new RuntimeException( 'Product ordering watermark could not be persisted.' );" ), 'watermark failure goes through the bounded isolate path (was: product lost + run frozen)' );
check( false !== strpos( $ps, "new RuntimeException( 'Could not durably initialize the variation seen-set.' )" ), 'seen-set failure: product re-queued via isolate, never a frozen run' );
check( false !== strpos( $ps, "return \$this->isolate_failed_current_product( \$state, isset( \$result['message'] ) ? (string) \$result['message'] : 'خطا در پردازش تنوع محصول.', 'variant-page' );" ), 'variant-page failure: bounded retry then isolate' );
$advance = substr( $ps, strpos( $ps, 'private function mark_product_failed_and_advance(' ), 3500 );
check( false !== strpos( $advance, "\$state['lastError']         = '';" ) && false !== strpos( $advance, "'_mobo_desired_state_rebuild_pending'" ) && false !== strpos( $advance, 'failedProductSamples' ) && false !== strpos( $advance, "'mobo_sync_incomplete', '1'" ), 'one give-up path: incomplete + snapshot request + samples, lastError stays empty' );
$nonempty = array();
if ( preg_match_all( "/\\\$state\['lastError'\]\s*+=\s*+(?!'';)[^;]+;/", $ps, $m ) ) { $nonempty = $m[0]; }
check( 4 === count( $nonempty ), 'remaining non-empty lastError writes are run-level only (repair integrity x3, unresolved parent conflicts): ' . count( $nonempty ) );
check( false !== strpos( $ps, '$fatal_skip = $this->skip_product_after_repeated_fatal();' ) && false !== strpos( $ps, '$this->mark_manual_sync_inflight();' ) && false !== strpos( $ps, '$this->clear_manual_sync_inflight();' ), 'in-flight marker written before each step, cleared after; survives a fatal and is counted' );
check( false !== strpos( $ps, "Mobo_Core_Shutdown_Guard::track_lock( 'manual_sync', \$lock );" ), 'manual_sync lock tracked by the shutdown guard' );
$guard = file_get_contents( $inc . 'class-mobo-core-shutdown-guard.php' );
check( false !== strpos( $guard, "add_filter( 'wp_php_error_message', array( __CLASS__, 'run_before_fatal_page' ), 1, 1 );" ), "guard also runs before WordPress's fatal page (its wp_die()/exit skipped every later shutdown function - found live)" );
check( false !== strpos( file_get_contents( $inc . 'class-mobo-core-product-concurrency.php' ), 'self::track_for_fatal( $runtime_name, $runtime_token );' ), 'product locks released by the guard after a fatal (were held 180 s)' );
$cr = file_get_contents( $inc . 'class-mobo-core-cron-runner.php' );
check( false !== strpos( $cr, '( $this->sync_state_should_continue() || $this->sync_state_is_running() )' ), 'dispatcher watchdog runs for any running/waiting Sync, frozen or not' );
$adm = file_get_contents( $inc . 'class-mobo-core-admin.php' );
check( false !== strpos( $adm, 'value="retry" class="button">تلاش دوباره</button>' ) && false !== strpos( $adm, '>رد کردن این محصول</button>' ) && false !== strpos( $adm, "check_admin_referer( 'mobo_core_sync_error_action' );" ), 'admin: "تلاش دوباره / رد کردن این محصول" when running with lastError (nonce, manage_options)' );
check( false !== strpos( $adm, "} catch ( Throwable \$step_error ) {" ), 'admin AJAX fallback step wrapped in try/catch' );
$health = file_get_contents( $inc . 'class-mobo-core-sync-health.php' );
check( false !== strpos( $health, "( 'synced' === \$status && '1' === (string) get_post_meta( \$stored_wp_id, 'mobo_sync_incomplete', true ) ) ? 'incomplete' : \$status" ), '_mobo_sync_status never says "synced" while the product is incomplete' );

echo PHP_EOL . ( $failures ? "FAILED: $failures of $checks" : "ALL $checks CHECKS PASSED" ) . PHP_EOL;
exit( $failures ? 1 : 0 );
