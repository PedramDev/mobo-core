<?php
/**
 * Live finding (griffinstore, 10.34.78 retest): "Custom-storage backfill failed
 * for product ahf595839-s8 at legacy map id 674512", 150+ attempts; the
 * operational retirement stayed in waiting-backfill, the migration could never
 * stamp and every kick answered 200 in about 1 s.
 *
 * The bridge recorded repository_write_failed for an object whose Custom row
 * already existed: the repository fails closed when the Custom row's revision
 * watermarks cross the legacy snapshot (or are equal with a different state),
 * so the row could never mirror and the cursor never moved.
 *
 * Breaker redesign (review of 309030a: one variable product with failing
 * variations, or 15 failing siblings, blocked forever):
 *  [1] the unit is the PRODUCT FAMILY; a failing head is retried with backoff;
 *      when it exhausts its attempts, rows that already mirrored (behind the
 *      cursor) are re-mirrored: they mirror -> the whole family is quarantined
 *      (legacy kept, posts marked, problem, retried later) and the backfill
 *      completes;
 *  [2] the bounded repair path retries families;
 *  [3] one family with 20 failing variations -> quarantined, completes;
 *  [4] 12 independent bad families -> completes, one backfill_degraded problem;
 *  [5] every row failing -> paused-systemic (no attempts burned, nothing
 *      quarantined, no flapping), the cause fixed -> resumes and completes;
 *  [6] a probe under a tight request deadline saves without burning an attempt;
 *  [7] runtime reads fall back to legacy for objects without a Custom row, and
 *      physical cleanup keeps the legacy rows of quarantined family posts;
 *  [8] health / kick / snapshot names.
 *
 * REAL MySQL/MariaDB scratch database (created and dropped); skipped without
 * MOBO_TEST_MYSQL_HOST / _PORT / _USER / _PASS - see tests-dev/README-db-tests.md.
 *
 * Run: php tests-dev/storage-backfill-quarantine-db-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }
$host = getenv( 'MOBO_TEST_MYSQL_HOST' );
$pass = getenv( 'MOBO_TEST_MYSQL_PASS' );
if ( false === $host || false === $pass || ! class_exists( 'mysqli' ) ) {
	echo "skipped: no test database configured (MOBO_TEST_MYSQL_*)\n";
	exit( 0 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$link = new mysqli( $host, (string) ( getenv( 'MOBO_TEST_MYSQL_USER' ) ?: 'root' ), $pass, '', (int) ( getenv( 'MOBO_TEST_MYSQL_PORT' ) ?: 3306 ) );
if ( $link->connect_error ) { echo "skipped: test database unreachable\n"; exit( 0 ); }
$link->set_charset( 'utf8mb4' );
$dbname = 'mobo_backfill_quarantine_test_' . getmypid();
$link->query( "CREATE DATABASE `{$dbname}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" );
$link->select_db( $dbname );
register_shutdown_function( static function () use ( $link, $dbname ) { $link->query( "DROP DATABASE IF EXISTS `{$dbname}`" ); } );

$GLOBALS['checks'] = 0; $GLOBALS['fails'] = 0; $GLOBALS['problems'] = array(); $GLOBALS['resolved'] = array();
function t_check( $c, $l ) { $GLOBALS['checks']++; if ( $c ) { echo "  ok   - {$l}\n"; return; } $GLOBALS['fails']++; echo "  FAIL - {$l}\n"; }
function t_same( $e, $a, $l ) { t_check( $e === $a, $l . ( $e === $a ? '' : ' (expected ' . var_export( $e, true ) . ', got ' . var_export( $a, true ) . ')' ) ); }

/* --- minimal WordPress --- */
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_text_field( $t ) { return trim( (string) $t ); }
function current_time( $t, $gmt = 0 ) { return gmdate( 'Y-m-d H:i:s' ); }
/* Options live in a real wp_options table: the quarantine lists rows with LIKE. */
function maybe_serialize( $v ) { return is_array( $v ) || is_object( $v ) ? serialize( $v ) : $v; }
function maybe_unserialize( $v ) { if ( is_string( $v ) && ( 'b:0;' === $v || false !== @unserialize( $v ) ) ) { return unserialize( $v ); } return $v; }
function get_option( $n, $d = false ) { $v = $GLOBALS['wpdb']->get_var( "SELECT option_value FROM wp_options WHERE option_name = '" . $GLOBALS['link']->real_escape_string( $n ) . "'" ); return null === $v ? $d : maybe_unserialize( $v ); }
function update_option( $n, $v, $a = null ) { $l = $GLOBALS['link']; $l->query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('" . $l->real_escape_string( $n ) . "', '" . $l->real_escape_string( is_scalar( $v ) ? (string) $v : serialize( $v ) ) . "', 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)" ); return true; }
function add_option( $n, $v, $dep = '', $a = 'no' ) { $l = $GLOBALS['link']; $l->query( "INSERT IGNORE INTO wp_options (option_name, option_value, autoload) VALUES ('" . $l->real_escape_string( $n ) . "', '" . $l->real_escape_string( is_scalar( $v ) ? (string) $v : serialize( $v ) ) . "', 'no')" ); return $l->affected_rows > 0; }
function delete_option( $n ) { $l = $GLOBALS['link']; $l->query( "DELETE FROM wp_options WHERE option_name = '" . $l->real_escape_string( $n ) . "'" ); return true; }
function wp_list_pluck( $l, $f ) { return array_map( static function ( $r ) use ( $f ) { return $r[ $f ]; }, $l ); }
function update_meta_cache( $t, $ids ) { return true; }
function wp_cache_delete( $k, $g = '' ) { return true; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_post_type( $id ) { return $GLOBALS['wpdb']->get_var( 'SELECT post_type FROM wp_posts WHERE ID = ' . (int) $id ) ?: false; }
function get_post_status( $id ) { return $GLOBALS['wpdb']->get_var( 'SELECT post_status FROM wp_posts WHERE ID = ' . (int) $id ) ?: false; }

final class Mysqli_WPDB {
	public $prefix = 'wp_'; public $options = 'wp_options'; public $last_error = ''; private $l;
	public function esc_like( $t ) { return addcslashes( $t, '_%\\' ); }
	public function __construct( $l ) { $this->l = $l; }
	public function prepare( $q, ...$a ) {
		if ( 1 === count( $a ) && is_array( $a[0] ) ) { $a = $a[0]; }
		$i = 0; $l = $this->l;
		return preg_replace_callback( '/%[dsf]/', static function ( $m ) use ( &$i, $a, $l ) { $v = $a[ $i++ ]; if ( null === $v ) { return 'NULL'; } return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? (string) (float) $v : "'" . $l->real_escape_string( (string) $v ) . "'" ); }, $q );
	}
	private function run( $q ) { $r = $this->l->query( $q ); $this->last_error = $r ? '' : (string) $this->l->error; return $r; }
	public function query( $q ) { $r = $this->run( $q ); if ( false === $r ) { return false; } return true === $r ? $this->l->affected_rows : $r->num_rows; }
	public function get_results( $q, $o = null ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return $r ? array() : null; } $out = array(); while ( $row = $r->fetch_assoc() ) { $out[] = $row; } return $out; }
	public function get_row( $q, $o = null ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return null; } $row = $r->fetch_assoc(); return $row ? $row : null; }
	public function get_col( $q ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return array(); } $out = array(); while ( $row = $r->fetch_row() ) { $out[] = $row[0]; } return $out; }
	public function get_var( $q ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return null; } $row = $r->fetch_row(); return $row ? $row[0] : null; }
}
$db = new Mysqli_WPDB( $link );
$GLOBALS['wpdb'] = $db;

/* --- Mobo collaborators (fakes) --- */
final class Mobo_Core_Storage_Mode { public static function writes_custom() { return true; } }
final class Mobo_Core_Storage_Schema { public static function is_ready() { return true; } public static function table_name( $k ) { return 'wp_mobo_' . $k; } }
final class Mobo_Core_Product_Map { const TYPE_PRODUCT = 'product'; const TYPE_VARIATION = 'variation'; public static function table_name() { return 'wp_mobo_product_map'; } public static function table_exists() { return true; } }
final class Mobo_Core_Connection_Context { public static $id = 1; public static function get_effective_connection_id() { return self::$id; } public static function legacy_default_owner_allowed() { return true; } public static function run( $id, $cb ) { $o = self::$id; self::$id = $id; try { return $cb(); } finally { self::$id = $o; } } }
final class Mobo_Core_Connection_Repository { public static function table_exists() { return true; } public static function get_by_id( $id ) { return array( 'id' => $id, 'is_enabled' => 1, 'is_default' => 1 ); } }
final class Mobo_Core_Remote_Identity_Policy { public static function is_valid( $g ) { return '' !== (string) $g; } }
final class Mobo_Core_Migration { public static function connection_scoped_writes_allowed() { return true; } }
final class Mobo_Core_Problem_Report {
	public static function record( $code, $args ) { $GLOBALS['problems'][ $code . '|' . $args['object_id'] ] = $args; return 'id'; }
	public static function resolve( $code, $object_id ) { $GLOBALS['resolved'][] = $code . '|' . $object_id; unset( $GLOBALS['problems'][ $code . '|' . $object_id ] ); return true; }
}
/** Bridge: one product can never mirror (as on griffinstore) until $fixed. */
final class Mobo_Core_Storage_Bridge {
	public static $bad = 'ahf595839-s8'; public static $bad_set = array(); public static $fixed = false; public static $calls = array();
	private static function attempt( $guid, $id ) {
		self::$calls[] = $guid;
		if ( ( $guid === self::$bad || 'ALL' === self::$bad || isset( self::$bad_set[ $guid ] ) ) && ! self::$fixed ) {
			update_option( 'mobo_core_storage_dual_write_last_error', json_encode( array( 'entityType' => 'product', 'guid' => $guid, 'objectId' => $id, 'message' => 'repository_write_failed' ) ) );
			return false;
		}
		return true;
	}
	public static function mirror_product_legacy_state( $g, $id, $inc = false ) { return self::attempt( $g, $id ); }
	public static function mirror_variant_legacy_state( $g, $id, $p, $inc = false ) { return self::attempt( $g, $id ); }
}

$GLOBALS['marks'] = array();
final class Mobo_Core_Migration_Quarantine { public static function mark( $post_id, $worker, $reason, $detail = '' ) { $GLOBALS['marks'][ $post_id ] = array( $worker, $reason ); return true; } }
final class Mobo_Core_Request_Deadline { public static $ok = true; public static function has_time( $s = 0 ) { return self::$ok; } }
require_once dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-storage-backfill.php';
$B = 'Mobo_Core_Storage_Backfill';

$link->query( 'CREATE TABLE wp_posts (ID bigint(20) unsigned NOT NULL, post_type varchar(20) NOT NULL, post_status varchar(20) NOT NULL, PRIMARY KEY (ID))' );
$link->query( "CREATE TABLE wp_options (option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL, option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT 'yes', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name))" );
$link->query( "CREATE TABLE wp_mobo_migrations (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, connection_id bigint(20) unsigned NOT NULL DEFAULT 0, migration_key varchar(191) NOT NULL, migration_version int NOT NULL DEFAULT 1, status varchar(32) NOT NULL DEFAULT 'pending', cursor_bigint bigint(20) unsigned NOT NULL DEFAULT 0, cursor_text varchar(191) NOT NULL DEFAULT '0', attempt_count int NOT NULL DEFAULT 0, last_error text NULL, started_at datetime NULL, completed_at datetime NULL, created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (id), UNIQUE KEY migration_key (connection_id, migration_key(180)))" );
$link->query( "CREATE TABLE wp_mobo_product_map (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, connection_id bigint(20) unsigned NOT NULL DEFAULT 0, remote_guid varchar(191) NOT NULL, wp_post_id bigint(20) unsigned NOT NULL, object_type varchar(20) NOT NULL, parent_remote_guid varchar(191) NOT NULL DEFAULT '', last_hash varchar(64) NOT NULL DEFAULT '', sync_incomplete tinyint(1) NOT NULL DEFAULT 0, PRIMARY KEY (id))" );
/* The griffinstore shape: attribute-hold test products s7, s8 (unmirrorable), s9, one trashed (s13s). */
$rows = array( array( 674484, 'ahf595839-s7', 28491, 'product' ), array( 674512, 'ahf595839-s8', 28498, 'product' ), array( 674514, 'ahf595839-s8-v-c0', 28499, 'variation', 'ahf595839-s8' ), array( 674566, 'ahf595839-s9', 28505, 'product' ), array( 675168, 'ahf595839-s13s', 28540, 'product' ) );
foreach ( $rows as $r ) {
	$link->query( sprintf( "INSERT INTO wp_mobo_product_map (id, connection_id, remote_guid, wp_post_id, object_type, parent_remote_guid) VALUES (%d, 1, '%s', %d, '%s', '%s')", $r[0], $r[1], $r[2], $r[3], $r[4] ?? '' ) );
	$link->query( sprintf( "INSERT INTO wp_posts VALUES (%d, '%s', '%s')", $r[2], 'variation' === $r[3] ? 'product_variation' : 'product', 28540 === $r[2] ? 'trash' : 'publish' ) );
}
$age = static function ( $seconds ) use ( $link ) { $link->query( "UPDATE wp_mobo_migrations SET updated_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$seconds} SECOND)" ); };
$state = static function () use ( $db ) { return $db->get_row( "SELECT status, cursor_bigint, cursor_text, attempt_count, last_error FROM wp_mobo_migrations WHERE migration_key = 'product_variant_state_v1'" ); };

$drive = static function ( $limit = 50, $max = 400 ) use ( $age ) {
	$r = null;
	for ( $k = 0; $k < $max; $k++ ) {
		$age( 700 );
		$r = Mobo_Core_Storage_Backfill::process_batch( $limit );
		if ( in_array( $r['status'], array( 'completed', 'completed-gaps', 'paused-systemic' ), true ) ) { break; }
	}
	return $r;
};
$reset_all = static function () use ( $link ) {
	$link->query( 'TRUNCATE wp_mobo_product_map' ); $link->query( 'TRUNCATE wp_posts' ); $link->query( 'TRUNCATE wp_mobo_migrations' );
	$link->query( 'DELETE FROM wp_options' );
	$GLOBALS['problems'] = array(); $GLOBALS['resolved'] = array(); $GLOBALS['marks'] = array();
	Mobo_Core_Storage_Bridge::$fixed = false; Mobo_Core_Storage_Bridge::$bad = 'none'; Mobo_Core_Storage_Bridge::$bad_set = array(); Mobo_Core_Storage_Bridge::$calls = array();
	Mobo_Core_Request_Deadline::$ok = true;
};
/** $families: list of [guid, variations]; ids are consecutive in that order. */
$seed_families = static function ( $families ) use ( $link ) {
	$id = 50000; $post = 90000;
	foreach ( $families as $f ) {
		$id++; $post++;
		$link->query( sprintf( "INSERT INTO wp_mobo_product_map (id, connection_id, remote_guid, wp_post_id, object_type) VALUES (%d, 1, '%s', %d, 'product')", $id, $f[0], $post ) );
		$link->query( sprintf( "INSERT INTO wp_posts VALUES (%d, 'product', 'publish')", $post ) );
		for ( $v = 1; $v <= $f[1]; $v++ ) {
			$id++; $post++;
			$link->query( sprintf( "INSERT INTO wp_mobo_product_map (id, connection_id, remote_guid, wp_post_id, object_type, parent_remote_guid) VALUES (%d, 1, '%s-v%d', %d, 'variation', '%s')", $id, $f[0], $v, $post, $f[0] ) );
			$link->query( sprintf( "INSERT INTO wp_posts VALUES (%d, 'product_variation', 'publish')", $post ) );
		}
	}
};

echo "[1] the griffinstore family: retried with backoff, then the whole family is quarantined\n";
Mobo_Core_Request_Deadline::$ok = true;
$r = $B::process_batch( 50 );
$s1 = $state();
t_check( 'retry' === $r['status'] && '674484' === $s1['cursor_bigint'] && '1' === $s1['attempt_count'] && false !== strpos( $s1['last_error'], 'legacy map id 674512 (attempt 1 of 5' ), 'first failure: s7 mirrored, the cursor stops before s8 (map id 674512), attempt 1 of 5' );
$calls = count( Mobo_Core_Storage_Bridge::$calls );
$r = $B::process_batch( 50 );
t_check( 'retry-wait' === $r['status'] && $calls === count( Mobo_Core_Storage_Bridge::$calls ), 'an immediate kick waits for the backoff' );
$h = $B::health();
t_check( 1 === $h['blocked'] && 0 === $h['systemic'] && 0 === $h['degraded'] && 0 === $h['quarantined'] && 'retry' === $h['status'], 'health: status retry, blocked=1, systemic=0, degraded=0' );
for ( $i = 2; $i <= 4; $i++ ) { $age( 700 ); $B::process_batch( 50 ); }
$age( 700 );
$r = $B::process_batch( 50 );
$q = $B::quarantined();
$entry = reset( $q );
t_check( 'completed-gaps' === $r['status'] && 1 === $B::quarantined_count() && 'ahf595839-s8' === $entry['familyGuid'] && 2 === $entry['memberCount'], 'attempt 5: s7 (already mirrored) re-mirrors on probe -> not systemic -> the whole s8 family (product + variation) is quarantined; s9 and the trashed s13s processed; completed-gaps' );
t_check( isset( $GLOBALS['marks'][28498], $GLOBALS['marks'][28499] ) && 'mirror_failed' === $GLOBALS['marks'][28498][1], 'every family post is marked (physical cleanup keeps their legacy rows)' );
$pk = 'storage_backfill_quarantined|backfill_' . $entry['familyKey'];
t_check( isset( $GLOBALS['problems'][ $pk ] ) && false !== strpos( $GLOBALS['problems'][ $pk ]['title'], '674512' ) && false !== strpos( $GLOBALS['problems'][ $pk ]['title'], 'repository_write_failed' ), 'one problem per family with the legacy map id and the reason' );
t_same( '5', (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_product_map' ), 'legacy data untouched' );
t_same( 'storage', $GLOBALS['problems'][ $pk ]['scope'], 'problem scope is "storage" (a valid Problem_Report scope; "data" was stored as "product")' );
t_same( 0, $B::get_status()['gaps'], 'quarantined families are not real gaps' );

echo "\n[2] bounded repair path (per family)\n";
$o = $B::retry_quarantined( 3 );
t_check( 1 === $o['tried'] && 1 === $o['remaining'], 'still failing: stays quarantined' );
$again = $B::quarantined(); $again = reset( $again );
t_same( 1, absint( $again['retries'] ), '...with one more retry (conditional UPDATE)' );
t_same( 0, $B::retry_quarantined( 3 )['tried'], '...at most once an hour' );
Mobo_Core_Storage_Bridge::$fixed = true;
update_option( Mobo_Core_Storage_Backfill::QUARANTINE_RETRY_AT_OPTION, 0 );
$o = $B::retry_quarantined( 3 );
t_check( 1 === $o['mirrored'] && 0 === $o['remaining'] && in_array( $pk, $GLOBALS['resolved'], true ) && 'completed' === $B::get_status()['status'], 'fixed: the family mirrors, leaves the quarantine, its problem resolves, status completed' );

echo "\n[3] one family with 20 failing variations\n";
$reset_all();
$fams = array();
for ( $i = 1; $i <= 5; $i++ ) { $fams[] = array( 'ok-a' . $i, 2 ); }
$fams[] = array( 'bigfam', 20 );
for ( $i = 1; $i <= 5; $i++ ) { $fams[] = array( 'ok-b' . $i, 2 ); }
$seed_families( $fams );
for ( $v = 1; $v <= 20; $v++ ) { Mobo_Core_Storage_Bridge::$bad_set[ 'bigfam-v' . $v ] = true; }
$r = $drive( 50 );
$q = $B::quarantined(); $entry = reset( $q );
t_check( 'completed-gaps' === $r['status'] && 1 === $B::quarantined_count() && 'bigfam' === $entry['familyGuid'] && 21 === $entry['memberCount'], 'review HIGH: the family (product + 20 failing variations) is quarantined as ONE unit and the migration completes' );
t_check( ! isset( $GLOBALS['problems']['storage_backfill_systemic|backfill_systemic'] ), '...no systemic pause (the probe re-mirrored rows of OTHER families behind the cursor, never siblings)' );
$sibling_calls = count( array_filter( Mobo_Core_Storage_Bridge::$calls, static function ( $g ) { return 0 === strpos( $g, 'bigfam-v' ) && 'bigfam-v1' !== $g; } ) );
t_same( 0, $sibling_calls, '...the other 19 variations were never attempted (skipped as members of the quarantined family)' );

echo "\n[4] 12 independent bad families -> completes, one backfill_degraded\n";
$reset_all();
$fams = array();
for ( $i = 1; $i <= 100; $i++ ) { $fams[] = array( 'fam' . $i, 1 ); }
$seed_families( $fams );
foreach ( array( 1, 2, 3, 20, 21, 40, 41, 42, 60, 80, 99, 100 ) as $i ) { Mobo_Core_Storage_Bridge::$bad_set[ 'fam' . $i ] = true; }
$r = $drive( 50 );
t_check( 'completed-gaps' === $r['status'] && 12 === $B::quarantined_count(), sprintf( '12 bad families (incl. the first rows of the store and consecutive ones) -> completes with 12 quarantined (%s, %d)', $r['status'], $B::quarantined_count() ) );
t_check( isset( $GLOBALS['problems']['backfill_degraded|backfill_degraded'] ) && 'error' === $GLOBALS['problems']['backfill_degraded|backfill_degraded']['severity'] && 1 === count( array_filter( array_keys( $GLOBALS['problems'] ), static function ( $k ) { return 0 === strpos( $k, 'backfill_degraded' ); } ) ), '...more than max(10, 1 % of 100 families): ONE high-severity backfill_degraded problem' );
t_check( ! isset( $GLOBALS['problems']['storage_backfill_systemic|backfill_systemic'] ) && 1 === $B::health()['degraded'] && 0 === $B::health()['systemic'], '...no systemic pause; health degraded=1, systemic=0' );
t_same( 'storage', $GLOBALS['problems']['backfill_degraded|backfill_degraded']['scope'], '...backfill_degraded scope is "storage"' );
Mobo_Core_Storage_Bridge::$fixed = true;
for ( $k = 0; $k < 6 && $B::quarantined_count() > 0; $k++ ) { update_option( Mobo_Core_Storage_Backfill::QUARANTINE_RETRY_AT_OPTION, 0 ); $B::retry_quarantined( 3 ); }
t_check( 0 === $B::quarantined_count() && in_array( 'backfill_degraded|backfill_degraded', $GLOBALS['resolved'], true ) && 0 === $B::health()['degraded'], '...repaired: degraded resolves' );

echo "\n[5] a system-wide outage: paused-systemic, no attempts burned, recovery\n";
$reset_all();
$fams = array();
for ( $i = 1; $i <= 30; $i++ ) { $fams[] = array( 'sys' . $i, 1 ); }
$seed_families( $fams );
Mobo_Core_Storage_Bridge::$fixed = true; // the first 10 families mirror, then the outage starts
$B::process_batch( 20 );
Mobo_Core_Storage_Bridge::$fixed = false; Mobo_Core_Storage_Bridge::$bad = 'ALL';
$r = $drive( 50 );
t_check( 'paused-systemic' === $r['status'] && 0 === $B::quarantined_count() && isset( $GLOBALS['problems']['storage_backfill_systemic|backfill_systemic'] ), 'the head exhausts its attempts and rows that already mirrored fail too -> paused-systemic, nothing quarantined, one problem' );
t_same( 'storage', $GLOBALS['problems']['storage_backfill_systemic|backfill_systemic']['scope'], '...storage_backfill_systemic scope is "storage"' );
$inc_scopes = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
$scope_src = file_get_contents( $inc_scopes . 'class-mobo-core-problem-report.php' );
t_check( false !== strpos( $scope_src, "'storage'" ) && false === strpos( file_get_contents( $inc_scopes . 'class-mobo-core-storage-backfill.php' ) . file_get_contents( $inc_scopes . 'class-mobo-core-migration.php' ), "'scope'       => 'data'" ), 'no backfill / ownership problem uses the invalid "data" scope; "storage" is in Problem_Report::SCOPES' );
$h = $B::health();
t_check( 1 === $h['systemic'] && 'paused-systemic' === $h['status'] && $h['nextRetryAt'] > time() && $h['nextRetryAt'] - time() <= 600, 'health: status paused-systemic, systemic=1, backoff capped at 10 min' );
$cursor_paused = $state()['cursor_bigint'];
for ( $k = 0; $k < 8; $k++ ) { $age( 700 ); $B::process_batch( 50 ); }
t_check( 0 === $B::quarantined_count() && $cursor_paused === $state()['cursor_bigint'] && 'paused-systemic' === $state()['status'], 'while paused: no attempts burned (nothing quarantined, the cursor holds), the same head + probe retried' );
/* No flapping: a residue change during the outage does not resolve the problem. */
$head_post = absint( $db->get_var( 'SELECT wp_post_id FROM wp_mobo_product_map WHERE id > ' . absint( $cursor_paused ) . ' ORDER BY id ASC LIMIT 1' ) );
$link->query( "UPDATE wp_posts SET post_status='trash' WHERE ID={$head_post}" );
$age( 700 );
$B::process_batch( 50 );
t_check( ! in_array( 'storage_backfill_systemic|backfill_systemic', $GLOBALS['resolved'], true ) && 'paused-systemic' === $state()['status'], 'review: a residue change during the outage does not resolve the systemic problem (no flapping)' );
Mobo_Core_Storage_Bridge::$bad = 'none';
$r = $drive( 50 );
t_check( 'completed' === $r['status'] && 0 === $B::quarantined_count() && in_array( 'storage_backfill_systemic|backfill_systemic', $GLOBALS['resolved'], true ), 'the cause fixed: resumes, resolves the problem on the first proof of recovery, completes with nothing quarantined' );

echo "\n[6] a probe under a tight request deadline\n";
$reset_all();
$seed_families( array( array( 'd1', 0 ), array( 'd2', 0 ), array( 'd3', 0 ) ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'd2' => true );
$B::process_batch( 50 );
$link->query( "UPDATE wp_mobo_migrations SET attempt_count=4" );
$age( 700 );
Mobo_Core_Request_Deadline::$ok = false;
$r = $B::process_batch( 50 );
t_check( 'retry-deadline' === $r['status'] && '4' === $state()['attempt_count'] && 0 === $B::quarantined_count(), 'out of time before the probe: retry saved WITHOUT burning an attempt (still 4), nothing quarantined' );
Mobo_Core_Request_Deadline::$ok = true;
$age( 700 );
$r = $B::process_batch( 50 );
t_check( 'completed-gaps' === $r['status'] && 1 === $B::quarantined_count(), '...with time again: probe, quarantine, complete' );

echo "\n[7] the data is safe: legacy fallback and cleanup exclusion (verified in code)\n";
$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
$psr = file_get_contents( $inc . 'class-mobo-core-storage-primary-state-read.php' );
$rp  = substr( $psr, strpos( $psr, 'private static function read_product_meta(' ), 1400 );
$rv  = substr( $psr, strpos( $psr, 'private static function read_variant_meta(' ), 1400 );
t_check( false !== strpos( $rp, "self::result( 'fallback', null, 'state_custom_missing', \$legacy_guid, 0 )" ) && false !== strpos( $rv, "self::result( 'fallback', null, 'state_custom_missing', \$legacy_guid, 0 )" ), 'runtime reads: a product / variation without a Custom row returns "fallback" (state_custom_missing) -> the caller reads legacy' );
$opr = file_get_contents( $inc . 'class-mobo-core-storage-operational-meta-retirement.php' );
t_check( false !== strpos( $opr, "Mobo_Core_Migration_Quarantine::exclusion_sql( 'pm.post_id' )" ) && false !== strpos( $opr, 'Marked objects keep their legacy rows' ), 'physical cleanup excludes marked objects (the quarantined family posts keep their legacy rows)' );
t_check( false !== strpos( $opr, "Mobo_Core_Migration_Quarantine::mark( absint( \$post_id ), 'operational', 'custom_coverage_missing' )" ), '...and the operational proof marks any object without Custom coverage too (double safety)' );
$mq = file_get_contents( $inc . 'class-mobo-core-migration-quarantine.php' );
t_check( false !== strpos( $mq, 'Mobo_Core_Storage_Operational_Meta_Retirement::reprobe_quarantined_object( $post_id )' ), '...a marked post is re-probed after the stamp and cleared once it has its Custom row' );

echo "\n[8] names for health / kick / snapshot\n";
$h = $B::health();
foreach ( array( 'status', 'blocked', 'systemic', 'degraded', 'attempts', 'nextRetryAt', 'lastError', 'gaps', 'cursor', 'quarantined' ) as $key ) {
	t_check( array_key_exists( $key, $h ), 'health.' . $key );
}
$kk = file_get_contents( $inc . 'class-mobo-core-migration-kick.php' );
$sn = file_get_contents( $inc . 'class-mobo-core-migration-quarantine.php' );
t_check( false !== strpos( $kk, "'degraded'    => absint( \$backfill['degraded'] ?? 0 )," ) && false !== strpos( $sn, "'degraded'    => absint( \$health['degraded'] ?? 0 )," ), 'kick backfill and snapshot backfill carry degraded' );
$bf = file_get_contents( $inc . 'class-mobo-core-storage-backfill.php' );
t_check( false === strpos( $bf, "'blocked-systemic'," ) && false === strpos( $bf, 'SYSTEMIC_CONSECUTIVE' ) && false === strpos( $bf, 'quarantine_limit_reached' ), 'no count/percent block and no blocked-systemic status any more (only read as the old name)' );
/* 10.34.7x per-row entries still honored. */
$reset_all();
$seed_families( array( array( 'o1', 0 ), array( 'o2', 0 ) ) );
add_option( 'mobo_core_sbq_1_50002', array( 'mapId' => 50002, 'guid' => 'o2', 'postId' => 90002, 'objectType' => 'product', 'connectionId' => 1 ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'o2' => true );
$r = $drive( 50 );
t_check( 'completed-gaps' === $r['status'] && ! in_array( 'o2', Mobo_Core_Storage_Bridge::$calls, true ), 'a 10.34.7x single-row quarantine entry is still honored (skipped, counted)' );

echo "\n" . $GLOBALS['checks'] . ' checks, ' . $GLOBALS['fails'] . ' failure(s) on PHP ' . PHP_VERSION . "\n";
exit( $GLOBALS['fails'] > 0 ? 1 : 0 );
