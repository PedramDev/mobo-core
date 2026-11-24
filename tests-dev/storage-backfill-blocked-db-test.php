<?php
/**
 * Custom-storage backfill, simple model (review of 4d658ea: the quarantine /
 * breaker / fallback-read machinery is reverted to the pre-e818769 shape).
 *
 * A row that cannot be mirrored is retried with bounded backoff; after
 * BLOCK_AFTER attempts the backfill reports status "blocked" with the exact
 * blockedObject {postId, guid, kind, reason, attempts, since} and ONE error
 * problem storage_backfill_blocked (origin migration). It keeps retrying
 * (<= 10 min). An administrator can retry it now (reset + kick, never inline)
 * or EXCLUDE it: legacy data kept, the migration completes, and the product
 * (with its variations) is OFF SALE through the sale guard with an open error
 * problem storage_backfill_excluded until a "retry" mirrors it. No automatic
 * quarantine, no fallback reads, the fenced read paths as before e818769.
 * cleanup_intermediate_builds() converts the state of the 10.34.7x builds.
 *
 *  [1] a blocked row: backoff, then status blocked + blockedObject + problem;
 *  [2] retry now: resets the backoff and kicks; the next pass mirrors, resolves, completes;
 *  [3] exclude: the migration completes, legacy data untouched, OFF SALE + open problem;
 *      retry of the excluded product: failure keeps it off sale, success restores sale;
 *  [4] the read paths are unchanged; admin actions are nonce/capability guarded;
 *      fingerprint and health names;
 *  [5] map_id mismatch, clear-on-passed, schema-wait;
 *  [6] one-time cleanup of the intermediate quarantine builds (pre/post fence);
 *  [7] review of e633127: stale blocked on the failure path, backfill-only
 *      unmark, excluded entry of a deleted post, variations by Woo parent and
 *      beyond one page;
 *  [8] cleanup: canary rows per Connection, marks / mark-failed entries of
 *      another Connection, sbq entries post-fence;
 *  [9] the cleanup on a clean 10.33.67-shaped store is a no-op;
 * [12] fail closed: a failed query never drops an exclusion, puts nothing back
 *      on sale, never completes the backfill; drops capped and confirmed;
 *      the heal covers every Connection and continues after a deadline;
 *      a variation's own exclusion stays unless it was mirrored.
 * [13] post reads fail closed (unit / retry), heal reads fail closed, the
 *      cron runner continues cleanup / heal / prune after the stamp.
 * [14] the heal trusts Migration_Quarantine::last_read_failed() (an earlier
 *      failed, cached-empty read); the runner prunes every Connection.
 * [10] a successful retry (or a gone parent) releases the whole family: the
 *      variations' exclusion and quarantine problems resolve; one-time heal
 *      of families an earlier build released parent-only.
 *
 * REAL MySQL/MariaDB scratch database (created and dropped); skipped without
 * MOBO_TEST_MYSQL_* or tests-dev/.db-test.env - see tests-dev/README-db-tests.md.
 *
 * Run: php tests-dev/storage-backfill-blocked-db-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }
require_once __DIR__ . '/db-test-env.php'; // Env vars, or tests-dev/.db-test.env (git-ignored).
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
$dbname = 'mobo_backfill_blocked_test_' . getmypid();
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
function wp_get_post_parent_id( $id ) { return (int) $GLOBALS['wpdb']->get_var( 'SELECT post_parent FROM wp_posts WHERE ID = ' . (int) $id ); }

final class Mysqli_WPDB {
	public $prefix = 'wp_'; public $options = 'wp_options'; public $posts = 'wp_posts'; public $last_error = ''; private $l;
	public function esc_like( $t ) { return addcslashes( $t, '_%\\' ); }
	public function __construct( $l ) { $this->l = $l; }
	public function prepare( $q, ...$a ) {
		if ( 1 === count( $a ) && is_array( $a[0] ) ) { $a = $a[0]; }
		$i = 0; $l = $this->l;
		return preg_replace_callback( '/%[dsf]/', static function ( $m ) use ( &$i, $a, $l ) { $v = $a[ $i++ ]; if ( null === $v ) { return 'NULL'; } return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? (string) (float) $v : "'" . $l->real_escape_string( (string) $v ) . "'" ); }, $q );
	}
	public $fail_like = array(); /* simulated failures: queries containing one of these fail */
	public $log = array();
	private function run( $q ) {
		$this->log[] = $q;
		foreach ( (array) $this->fail_like as $needle ) {
			if ( '' !== $needle && false !== stripos( $q, $needle ) ) { $this->last_error = 'simulated failure'; return false; }
		}
		$r = $this->l->query( $q ); $this->last_error = $r ? '' : (string) $this->l->error; return $r;
	}
	public function query( $q ) { $r = $this->run( $q ); if ( false === $r ) { return false; } return true === $r ? $this->l->affected_rows : $r->num_rows; }
	/* As wpdb: a failed query returns array() (only last_error tells). */
	public function get_results( $q, $o = null ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return array(); } $out = array(); while ( $row = $r->fetch_assoc() ) { $out[] = $row; } return $out; }
	public function get_row( $q, $o = null ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return null; } $row = $r->fetch_assoc(); return $row ? $row : null; }
	public function get_col( $q ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return array(); } $out = array(); while ( $row = $r->fetch_row() ) { $out[] = $row[0]; } return $out; }
	public function get_var( $q ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return null; } $row = $r->fetch_row(); return $row ? $row[0] : null; }
}
$db = new Mysqli_WPDB( $link );
$GLOBALS['wpdb'] = $db;

/* --- Mobo collaborators (fakes) --- */
final class Mobo_Core_Storage_Mode { public static function writes_custom() { return true; } }
final class Mobo_Core_Storage_Schema { public static $ready = true; public static function is_ready() { return self::$ready; } public static function table_name( $k ) { return 'wp_mobo_' . $k; } }
final class Mobo_Core_Product_Map { const TYPE_PRODUCT = 'product'; const TYPE_VARIATION = 'variation'; public static function table_name() { return 'wp_mobo_product_map'; } public static function table_exists() { return true; } }
final class Mobo_Core_Connection_Context { public static $id = 1; public static function get_effective_connection_id() { return self::$id; } public static function legacy_default_owner_allowed() { return true; } public static function run( $id, $cb ) { $o = self::$id; self::$id = $id; try { return $cb(); } finally { self::$id = $o; } } }
final class Mobo_Core_Connection_Repository { public static function table_exists() { return true; } public static function get_by_id( $id ) { return array( 'id' => $id, 'is_enabled' => 1, 'is_default' => 1 ); } }
final class Mobo_Core_Remote_Identity_Policy { public static function is_valid( $g ) { return '' !== (string) $g; } }
final class Mobo_Core_Migration { public static function connection_scoped_writes_allowed() { return true; } }
final class Mobo_Core_Problem_Report {
	public static function record( $code, $args ) { $GLOBALS['problems'][ $code . '|' . $args['object_id'] ] = $args; return 'id'; }
	public static function resolve( $code, $object_id ) { $GLOBALS['resolved'][] = $code . '|' . $object_id; unset( $GLOBALS['problems'][ $code . '|' . $object_id ] ); return true; }
	public static function resolve_code( $code ) { $GLOBALS['resolved_codes'][] = $code; return 1; }
	public static function open_items( $limit = 100 ) {
		if ( ! empty( $GLOBALS['open_fail'] ) ) { $GLOBALS['wpdb']->last_error = 'simulated failure'; return array(); }
		$out = array();
		foreach ( $GLOBALS['problems'] as $key => $args ) { $out[] = array( 'code' => substr( $key, 0, strpos( $key, '|' ) ), 'objectId' => (string) $args['object_id'], 'connectionId' => 0 ); }
		return $out;
	}
}
/* Sale guard: the excluded hold (the real one sets _mobo_backfill_excluded_hold; see quarantine-sale-guard-test). */
final class Mobo_Core_Quarantine_Sale_Guard {
	public static $held = array();
	public static function hold_excluded( $post_id ) { self::$held[ absint( $post_id ) ] = true; return true; }
	public static function release_excluded( $post_id ) { unset( self::$held[ absint( $post_id ) ] ); return true; }
}
final class Mobo_Core_Self_Runner { public static $kicks = array(); public static function kick( $reason, $force = false ) { self::$kicks[] = $reason; return true; } }
final class Mobo_Core_Migration_Quarantine {
	public static function all() { if ( ! empty( $GLOBALS['marks_fail'] ) ) { $GLOBALS['wpdb']->last_error = 'simulated failure'; return array(); } return $GLOBALS['marks']; }
	public static function is_marked( $id ) { return isset( $GLOBALS['marks'][ absint( $id ) ] ); }
	public static function unmark( $id ) { unset( $GLOBALS['marks'][ absint( $id ) ] ); return true; }
	public static function last_read_failed() { return ! empty( $GLOBALS['marks_read_failed'] ); }
}
final class Mobo_Core_Storage_Operational_Meta_Retirement { public static $fenced = false; public static function is_fenced() { return self::$fenced; } }
/** Bridge: one product can never mirror (as on griffinstore) until $fixed. */
final class Mobo_Core_Storage_Bridge {
	public static $bad = 'ahf595839-s8'; public static $bad_set = array(); public static $fixed = false; public static $calls = array();
	private static function attempt( $guid, $id ) {
		self::$calls[] = $guid;
		if ( ! ( ( $guid === self::$bad || 'ALL' === self::$bad || isset( self::$bad_set[ $guid ] ) ) && ! self::$fixed ) ) { $GLOBALS['bound'][ absint( $id ) ] = true; }
		if ( ( $guid === self::$bad || 'ALL' === self::$bad || isset( self::$bad_set[ $guid ] ) ) && ! self::$fixed ) {
			update_option( 'mobo_core_storage_dual_write_last_error', json_encode( array( 'entityType' => 'product', 'guid' => $guid, 'objectId' => $id, 'message' => 'repository_write_failed' ) ) );
			return false;
		}
		return true;
	}
	public static function mirror_product_legacy_state( $g, $id, $inc = false ) { self::$scoped[] = self::$depth > 0; return self::attempt( $g, $id ); }
	public static function mirror_variant_legacy_state( $g, $id, $p, $inc = false ) { self::$scoped[] = self::$depth > 0; return self::attempt( $g, $id ); }
	/* Pre-fence legacy-read scope and verification (retry path). */
	public static $depth = 0; public static $scoped = array();
	public static function begin_migration_pre_fence_legacy_reads() { self::$depth++; }
	public static function end_migration_pre_fence_legacy_reads() { self::$depth = max( 0, self::$depth - 1 ); }
}

$GLOBALS['marks'] = array();
final class Mobo_Core_Request_Deadline { public static $ok = true; public static function has_time( $s = 0 ) { return self::$ok; } }
require_once dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-storage-backfill.php';
$B = 'Mobo_Core_Storage_Backfill';

$link->query( 'CREATE TABLE wp_posts (ID bigint(20) unsigned NOT NULL, post_type varchar(20) NOT NULL, post_status varchar(20) NOT NULL, post_parent bigint(20) unsigned NOT NULL DEFAULT 0, PRIMARY KEY (ID))' );
$link->query( "CREATE TABLE wp_options (option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL, option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT 'yes', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name))" );
$link->query( "CREATE TABLE wp_mobo_migrations (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, connection_id bigint(20) unsigned NOT NULL DEFAULT 0, migration_key varchar(191) NOT NULL, migration_version int NOT NULL DEFAULT 1, status varchar(32) NOT NULL DEFAULT 'pending', cursor_bigint bigint(20) unsigned NOT NULL DEFAULT 0, cursor_text varchar(191) NOT NULL DEFAULT '0', attempt_count int NOT NULL DEFAULT 0, last_error text NULL, started_at datetime NULL, completed_at datetime NULL, created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (id), UNIQUE KEY migration_key (connection_id, migration_key(180)))" );
$link->query( "CREATE TABLE wp_mobo_products (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, connection_id bigint(20) unsigned NOT NULL DEFAULT 0, product_guid varchar(191) NOT NULL, woo_product_id bigint(20) unsigned NULL DEFAULT NULL, desired_hash varchar(64) NOT NULL DEFAULT '', created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (id), UNIQUE KEY product_guid (connection_id, product_guid(180)))" );
$link->query( "CREATE TABLE wp_mobo_variants (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, connection_id bigint(20) unsigned NOT NULL DEFAULT 0, variant_guid varchar(191) NOT NULL, product_guid varchar(191) NOT NULL, desired_hash varchar(64) NOT NULL DEFAULT '', created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (id), UNIQUE KEY variant_guid (connection_id, variant_guid(180)))" );
$link->query( "CREATE TABLE wp_mobo_product_map (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, connection_id bigint(20) unsigned NOT NULL DEFAULT 0, remote_guid varchar(191) NOT NULL, wp_post_id bigint(20) unsigned NOT NULL, object_type varchar(20) NOT NULL, parent_remote_guid varchar(191) NOT NULL DEFAULT '', last_hash varchar(64) NOT NULL DEFAULT '', sync_incomplete tinyint(1) NOT NULL DEFAULT 0, PRIMARY KEY (id))" );
/* The griffinstore shape: attribute-hold test products s7, s8 (unmirrorable), s9, one trashed (s13s). */
$rows = array( array( 674484, 'ahf595839-s7', 28491, 'product' ), array( 674512, 'ahf595839-s8', 28498, 'product' ), array( 674514, 'ahf595839-s8-v-c0', 28499, 'variation', 'ahf595839-s8' ), array( 674566, 'ahf595839-s9', 28505, 'product' ), array( 675168, 'ahf595839-s13s', 28540, 'product' ) );
foreach ( $rows as $r ) {
	$link->query( sprintf( "INSERT INTO wp_mobo_product_map (id, connection_id, remote_guid, wp_post_id, object_type, parent_remote_guid) VALUES (%d, 1, '%s', %d, '%s', '%s')", $r[0], $r[1], $r[2], $r[3], $r[4] ?? '' ) );
	$link->query( sprintf( "INSERT INTO wp_posts (ID, post_type, post_status) VALUES (%d, '%s', '%s')", $r[2], 'variation' === $r[3] ? 'product_variation' : 'product', 28540 === $r[2] ? 'trash' : 'publish' ) );
}
$age = static function ( $seconds ) use ( $link ) { $link->query( "UPDATE wp_mobo_migrations SET updated_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$seconds} SECOND)" ); };
$state = static function () use ( $db ) { return $db->get_row( "SELECT status, cursor_bigint, cursor_text, attempt_count, last_error FROM wp_mobo_migrations WHERE migration_key = 'product_variant_state_v1'" ); };

$drive = static function ( $limit = 50, $max = 200 ) use ( $age ) {
	$r = null;
	for ( $k = 0; $k < $max; $k++ ) {
		$age( 700 );
		$r = Mobo_Core_Storage_Backfill::process_batch( $limit );
		if ( in_array( $r['status'], array( 'completed', 'completed-gaps', 'blocked' ), true ) ) { break; }
	}
	return $r;
};
$reset_all = static function () use ( $link ) {
	$link->query( 'TRUNCATE wp_mobo_product_map' ); $link->query( 'TRUNCATE wp_posts' ); $link->query( 'TRUNCATE wp_mobo_migrations' );
	$link->query( 'DELETE FROM wp_options' );
	$GLOBALS['problems'] = array(); $GLOBALS['resolved'] = array(); $GLOBALS['marks'] = array();
	Mobo_Core_Storage_Bridge::$fixed = false; Mobo_Core_Storage_Bridge::$bad = 'none'; Mobo_Core_Storage_Bridge::$bad_set = array(); Mobo_Core_Storage_Bridge::$calls = array();
	Mobo_Core_Request_Deadline::$ok = true; Mobo_Core_Self_Runner::$kicks = array(); Mobo_Core_Quarantine_Sale_Guard::$held = array();
};
/** $families: list of [guid, variations, parent GUID written on the variation rows (default: guid)]; ids are consecutive in that order. */
$seed_families = static function ( $families, $cid = 1, $id = 50000, $post = 90000 ) use ( $link ) {
	foreach ( $families as $f ) {
		$id++; $post++;
		$parent_post = $post;
		$link->query( sprintf( "INSERT INTO wp_mobo_product_map (id, connection_id, remote_guid, wp_post_id, object_type) VALUES (%d, %d, '%s', %d, 'product')", $id, $cid, $f[0], $post ) );
		$link->query( sprintf( "INSERT INTO wp_posts (ID, post_type, post_status) VALUES (%d, 'product', 'publish')", $post ) );
		$values = array(); $posts = array();
		for ( $v = 1; $v <= $f[1]; $v++ ) {
			$id++; $post++;
			$values[] = sprintf( "(%d, %d, '%s-v%d', %d, 'variation', '%s')", $id, $cid, $f[0], $v, $post, $f[2] ?? $f[0] );
			$posts[]  = sprintf( "(%d, 'product_variation', 'publish', %d)", $post, $parent_post );
		}
		if ( $values ) {
			$link->query( 'INSERT INTO wp_mobo_product_map (id, connection_id, remote_guid, wp_post_id, object_type, parent_remote_guid) VALUES ' . implode( ',', $values ) );
			$link->query( 'INSERT INTO wp_posts (ID, post_type, post_status, post_parent) VALUES ' . implode( ',', $posts ) );
		}
	}
};
$problem = 'storage_backfill_blocked|backfill_blocked';

echo "[1] a row that cannot be mirrored: backoff, then status blocked\n";
$r = $B::process_batch( 50 );
$s1 = $state();
t_check( 'retry' === $r['status'] && '674484' === $s1['cursor_bigint'] && '1' === $s1['attempt_count'], 'first failure: s7 mirrored, the cursor stops before s8 (map id 674512), attempt 1' );
$calls = count( Mobo_Core_Storage_Bridge::$calls );
t_check( 'retry-wait' === $B::process_batch( 50 )['status'] && $calls === count( Mobo_Core_Storage_Bridge::$calls ), 'an immediate kick waits for the backoff (no hammering)' );
for ( $i = 2; $i <= 4; $i++ ) { $age( 700 ); $r = $B::process_batch( 50 ); }
t_check( 'retry' === $r['status'] && ! isset( $GLOBALS['problems'][ $problem ] ), 'attempts 2-4: still retry, no problem yet' );
$age( 700 );
$r = $B::process_batch( 50 );
$h = $B::health();
$bo = $h['blockedObject'];
t_check( 'blocked' === $r['status'] && 'blocked' === $h['status'] && 1 === $h['blocked'] && 0 === $h['systemic'] && 0 === $h['degraded'] && 0 === $h['quarantined'], 'attempt 5: status blocked; health blocked=1, systemic 0, degraded 0, quarantined 0' );
t_check( is_array( $bo ) && 28498 === $bo['postId'] && 'ahf595839-s8' === $bo['guid'] && 'product' === $bo['kind'] && 'repository_write_failed' === $bo['reason'] && 5 === $bo['attempts'] && $bo['since'] > 0 && 674512 === $bo['mapId'], 'blockedObject {postId 28498, guid, kind product, reason repository_write_failed, attempts 5, since, mapId}' );
t_check( isset( $GLOBALS['problems'][ $problem ] ) && 'error' === $GLOBALS['problems'][ $problem ]['severity'] && 'storage' === $GLOBALS['problems'][ $problem ]['scope'] && 'migration' === $GLOBALS['problems'][ $problem ]['origin'] && 1 === count( array_filter( array_keys( $GLOBALS['problems'] ), static function ( $k ) { return 0 === strpos( $k, 'storage_backfill' ); } ) ), 'ONE error problem storage_backfill_blocked (scope storage, origin migration)' );
$since = $bo['since'];
$age( 700 );
$B::process_batch( 50 );
$h2 = $B::health();
t_check( 'blocked' === $h2['status'] && 6 === $h2['blockedObject']['attempts'] && $since === $h2['blockedObject']['since'] && $h2['nextRetryAt'] - time() <= 600 && $h2['nextRetryAt'] > time(), 'while blocked it keeps retrying with capped backoff (<= 10 min); since is kept' );
t_check( '674484' === $state()['cursor_bigint'] && ! in_array( 'ahf595839-s9', Mobo_Core_Storage_Bridge::$calls, true ), 'nothing is skipped automatically: the cursor holds before the blocked row and nothing after it is attempted (no quarantine)' );

echo "\n[2] administrator: retry now\n";
Mobo_Core_Storage_Bridge::$fixed = true;
$calls = count( Mobo_Core_Storage_Bridge::$calls );
t_check( true === $B::retry_now( 674512 ) && array( 'backfill-retry-now' ) === Mobo_Core_Self_Runner::$kicks && $calls === count( Mobo_Core_Storage_Bridge::$calls ), 'retry now: resets the backoff and kicks the runner; no pass runs inline (outside the migration lock)' );
$r = $B::process_batch( 50 );
t_check( in_array( $r['status'], array( 'completed', 'completed-gaps' ), true ) && null === $B::blocked_object() && in_array( $problem, $GLOBALS['resolved'], true ), '...the very next pass (no backoff wait): the row mirrors, the blocked object is cleared, the problem resolves, the backfill completes' );
t_same( 0, $B::health()['blocked'], 'health: blocked=0' );

echo "\n[3] administrator: exclude\n";
$reset_all();
$seed_families( array( array( 'e1', 0 ), array( 'e2', 1 ), array( 'e3', 0 ) ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'e2' => true );
$r = $drive( 50 );
t_check( 'blocked' === $r['status'] && 'e2' === $B::health()['blockedObject']['guid'], 'e2 blocks after its attempts' );
$before_map   = (string) $db->get_var( 'SELECT GROUP_CONCAT(id, remote_guid, wp_post_id ORDER BY id) FROM wp_mobo_product_map' );
$before_posts = (string) $db->get_var( 'SELECT GROUP_CONCAT(ID, post_status ORDER BY ID) FROM wp_posts' );
t_check( false === $B::exclude_blocked( 99999 ), 'exclude with a stale map_id (the blocked row changed since the page was shown) does nothing' );
t_check( true === $B::exclude_blocked( 50002 ), 'exclude the blocked product (map_id 50002 posted by the form)' );
$calls_at_exclude = count( Mobo_Core_Storage_Bridge::$calls );
t_check( null === $B::blocked_object() && in_array( $problem, $GLOBALS['resolved'], true ), '...the blocked object is cleared and the blocked problem resolves' );
$xp = $GLOBALS['problems']['storage_backfill_excluded|90002'] ?? null;
t_check( isset( Mobo_Core_Quarantine_Sale_Guard::$held[90002] ) && is_array( $xp ) && 'error' === $xp['severity'] && 'storage' === $xp['scope'] && 'migration' === $xp['origin'] && 'product' === $xp['object_type'] && 0 === strpos( $xp['title'], 'این محصول از انتقال داده کنار گذاشته شده و تا رفع مشکل فروخته نمی‌شود' ), '...the product is OFF SALE (sale guard hold) and an error problem storage_backfill_excluded stays open with the notice' );
$r = $drive( 50 );
t_check( 'completed' === $r['status'] && 1 === $B::health()['excluded'] && isset( $B::excluded()[50002] ), 'the backfill completes (the excluded row is skipped; it is not a real gap); health excluded=1' );
$after = array_slice( Mobo_Core_Storage_Bridge::$calls, $calls_at_exclude );
t_check( ! in_array( 'e2', $after, true ) && ! in_array( 'e2-v1', $after, true ) && in_array( 'e3', $after, true ), '...the excluded product and its variation are never mirrored by the backfill; the rows after them are' );
t_check( isset( $GLOBALS['problems']['storage_backfill_excluded|90002'] ) && isset( Mobo_Core_Quarantine_Sale_Guard::$held[90002] ), '...the completed migration does not resolve it: still off sale, problem open' );
$h3 = $B::health();
t_check( 1 === count( $h3['excludedObjects'] ) && 50002 === $h3['excludedObjects'][0]['mapId'] && 90002 === $h3['excludedObjects'][0]['postId'] && 'e2' === $h3['excludedObjects'][0]['guid'] && 'product' === $h3['excludedObjects'][0]['kind'], 'health.excludedObjects [{mapId, postId, guid, kind, reason, excludedAt}]' );
t_same( $before_map, (string) $db->get_var( 'SELECT GROUP_CONCAT(id, remote_guid, wp_post_id ORDER BY id) FROM wp_mobo_product_map' ), 'legacy data kept: the map rows are untouched' );
t_same( $before_posts, (string) $db->get_var( 'SELECT GROUP_CONCAT(ID, post_status ORDER BY ID) FROM wp_posts' ), '...and the products are untouched' );
$ex = $B::excluded()[50002];
t_check( $ex['excludedAt'] > 0 && array_key_exists( 'excludedBy', $ex ) && 'e2' === $ex['guid'] && 'repository_write_failed' === $ex['reason'], '...the exclusion is recorded (product, reason, time, user) and listed in the admin notice' );
/* Retry of the excluded product. */
$scoped_before = count( Mobo_Core_Storage_Bridge::$scoped );
t_check( false === $B::retry_excluded( 50002 ) && isset( $B::excluded()[50002] ) && 1 === $B::excluded()[50002]['retries'] && isset( Mobo_Core_Quarantine_Sale_Guard::$held[90002] ) && isset( $GLOBALS['problems']['storage_backfill_excluded|90002'] ), 'retry while it still cannot mirror: stays excluded, off sale, problem open (retries counted)' );
t_check( ! in_array( false, array_slice( Mobo_Core_Storage_Bridge::$scoped, $scoped_before ), true ), '...the retry mirrors inside the pre-fence legacy-read scope' );
Mobo_Core_Storage_Bridge::$fixed = true;
$c0 = count( Mobo_Core_Storage_Bridge::$calls );
t_check( true === $B::retry_excluded( 50002 ), 'retry after the cause is fixed: restored' );
t_check( array( 'e2', 'e2-v1' ) === array_slice( Mobo_Core_Storage_Bridge::$calls, $c0 ), '...the product AND its variation are mirrored' );
t_check( ! isset( $B::excluded()[50002] ) && ! isset( Mobo_Core_Quarantine_Sale_Guard::$held[90002] ) && in_array( 'storage_backfill_excluded|90002', $GLOBALS['resolved'], true ) && 0 === $B::health()['excluded'], '...un-excluded, back on sale, the problem resolves' );
t_check( false === $B::retry_excluded( 50002 ), '...a second retry is a no-op' );


echo "\n[4] read paths, admin guards, names\n";
$inc  = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
$core = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/mobo-core.php' );
$rd   = substr( $core, strpos( $core, 'function mobo_core_custom_storage_state_read_rollout(' ), 2600 );
t_check( false === strpos( $rd, 'Migration_Quarantine' ) && false === strpos( $core, 'retains_legacy' ), 'fenced operational read path as before e818769 (no fallback read)' );
$idr = file_get_contents( $inc . 'class-mobo-core-storage-identity-meta-retirement.php' );
$fr  = substr( $idr, strpos( $idr, 'public static function filter_read(' ), 700 );
t_check( false === strpos( $fr, 'retains_legacy' ) && false !== strpos( $fr, "if ( empty( \$current['present'] ) ) { return \$single ? '' : array(); }" ), 'fenced identity read path as before e818769' );
$opr = file_get_contents( $inc . 'class-mobo-core-storage-operational-meta-retirement.php' );
$bri = file_get_contents( $inc . 'class-mobo-core-storage-bridge.php' );
t_check( false === strpos( $opr, 'custom_covers_legacy' ) && false === strpos( $bri, 'custom_covers_legacy' ) && false === strpos( $bri, 'row_covers_snapshot' ), 're-probe and bridge as before e818769' );
$mq = file_get_contents( $inc . 'class-mobo-core-migration-quarantine.php' );
$bf = file_get_contents( $inc . 'class-mobo-core-storage-backfill.php' );
t_check( false === strpos( $mq, 'function retains_legacy' ) && 1 === substr_count( $bf, 'self::CANARY_GUID' ) && false === strpos( $bf, 'quarantine_family' ) && false === strpos( $bf, 'Migration_Quarantine::mark(' ), 'no automatic quarantine, no canary writes (canary rows are only deleted by the cleanup), no paused-systemic machinery' );
$g = substr( $bf, strpos( $bf, 'private static function guard_admin_action(' ), 700 );
t_check( false !== strpos( $g, "current_user_can( 'manage_woocommerce' )" ) && false !== strpos( $g, "check_admin_referer( \$action . '_' . \$map_id );" ) && false !== strpos( $g, "\$_POST['map_id']" ), 'retry now / exclude / retry excluded: capability manage_woocommerce + nonce bound to the posted map_id' );
$ab = substr( $bf, strpos( $bf, 'private static function action_button(' ), 700 );
t_check( false !== strpos( $ab, 'name="map_id"' ) && false !== strpos( $ab, "wp_nonce_field( \$action . '_' . absint( \$map_id ) )" ), '...the forms post a hidden map_id' );
$hd = substr( $bf, strpos( $bf, 'public static function handle_retry_now(' ), 900 );
t_check( false !== strpos( $hd, 'self::retry_now( $map_id )' ) && false !== strpos( $hd, 'self::exclude_blocked( $map_id )' ) && false !== strpos( $hd, 'self::retry_excluded( $map_id )' ), '...the handlers pass it on (exclude_blocked compares it)' );
$ad = file_get_contents( $inc . 'class-mobo-core-admin.php' );
t_check( false !== strpos( $ad, 'Mobo_Core_Storage_Backfill::register_hooks();' ), '...hooks registered with the admin' );
t_same( 'waiting', Mobo_Core_Storage_Backfill::progress_status( 'blocked' ), 'progress fingerprint: blocked rounds are "waiting" (no false progress)' );
t_check( 'waiting' === Mobo_Core_Storage_Backfill::progress_status( 'retry' ) && 'waiting' === Mobo_Core_Storage_Backfill::progress_status( 'retry-wait' ) && 'running' === Mobo_Core_Storage_Backfill::progress_status( 'running' ), '...retry / retry-wait too; running stays running' );
foreach ( array( 'status', 'blocked', 'systemic', 'degraded', 'attempts', 'nextRetryAt', 'lastError', 'gaps', 'cursor', 'quarantined', 'blockedObject', 'excluded', 'excludedObjects' ) as $key ) {
	t_check( array_key_exists( $key, $B::health() ), 'health.' . $key );
}

echo "\n[5] map_id mismatch, clear-on-passed, schema-wait\n";
$reset_all();
$seed_families( array( array( 'm1', 0 ), array( 'm2', 0 ), array( 'm3', 0 ) ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'm2' => true );
$r = $drive( 50 );
t_check( 'blocked' === $r['status'] && 50002 === $B::blocked_object()['mapId'], 'm2 blocks' );
Mobo_Core_Self_Runner::$kicks = array();
t_check( false === $B::retry_now( 50001 ) && array() === Mobo_Core_Self_Runner::$kicks, 'retry now with a stale map_id does nothing' );
/* The row is retargeted / the cursor moved past it (e.g. the map row became residue). */
$link->query( "UPDATE wp_mobo_migrations SET cursor_bigint = 50002, status = 'running', attempt_count = 0 WHERE migration_key = 'product_variant_state_v1'" );
$age( 700 );
$r = $B::process_batch( 50 );
t_check( null === $B::blocked_object() && in_array( $problem, $GLOBALS['resolved'], true ) && 'completed' === $r['status'], 'the cursor passed the blocked row: the blocked object is cleared and its problem resolved (no stale blocked state)' );
$link->query( "UPDATE wp_mobo_migrations SET cursor_bigint = 50001, status = 'retry', attempt_count = 5 WHERE migration_key = 'product_variant_state_v1'" );
update_option( 'mobo_core_storage_backfill_blocked_1', array( 'mapId' => 50002, 'postId' => 90002, 'guid' => 'm2', 'kind' => 'product', 'reason' => 'x', 'attempts' => 5, 'since' => time() ) );
$link->query( 'DELETE FROM wp_mobo_product_map WHERE id >= 50002' );
$GLOBALS['resolved'] = array();
$age( 700 );
$r = $B::process_batch( 50 );
t_check( 'completed' === $r['status'] && null === $B::blocked_object() && in_array( $problem, $GLOBALS['resolved'], true ), 'the blocked row was deleted meanwhile: completion clears it and resolves its problem (nothing stale left open)' );
Mobo_Core_Storage_Schema::$ready = false;
t_same( 'schema-wait', $B::process_batch( 50 )['status'], 'schema not ready: status "schema-wait" (not "blocked", which means an administrator decision)' );
Mobo_Core_Storage_Schema::$ready = true;

echo "\n[6] one-time cleanup of the intermediate quarantine builds\n";
$reset_all();
$seed_families( array( array( 'q1', 0 ), array( 'q2', 1 ), array( 'q3', 0 ) ) );
Mobo_Core_Storage_Bridge::$fixed = true;
$r = $drive( 50 );
t_check( 'completed' === $r['status'], 'a store that ran a quarantine build: backfill completed past q2 (map 50002)' );
$link->query( "UPDATE wp_mobo_migrations SET status = 'completed-gaps', cursor_text = '0' WHERE migration_key = 'product_variant_state_v1'" );
foreach ( array( 'mobo_core_sbq_c1_50002', 'mobo_core_storage_backfill_quarantine_open', 'mobo_core_storage_backfill_consecutive_quarantined', 'mobo_core_storage_backfill_systemic_open', 'mobo_core_storage_backfill_degraded', 'mobo_core_unrelated' ) as $o ) { update_option( $o, '1' ); }
$link->query( "INSERT INTO wp_mobo_products (connection_id, product_guid, woo_product_id, created_at, updated_at) VALUES (1, '__mobo_backfill_canary__', NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP()), (1, 'real-1', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())" );
$link->query( "INSERT INTO wp_mobo_variants (connection_id, variant_guid, product_guid, created_at, updated_at) VALUES (1, '__mobo_backfill_canary__', '__mobo_backfill_canary__', UTC_TIMESTAMP(), UTC_TIMESTAMP())" );
$GLOBALS['marks'] = array( 90002 => array( 'w' => 'backfill', 'r' => 'repository_write_failed' ), 91000 => array( 'w' => 'identity', 'r' => 'other' ) );
$GLOBALS['resolved_codes'] = array();
Mobo_Core_Storage_Operational_Meta_Retirement::$fenced = false;
t_check( true === $B::cleanup_intermediate_builds(), 'pre-fence store: the cleanup runs' );
t_check( array( 'storage_backfill_quarantined', 'storage_backfill_systemic', 'storage_backfill_mark_failed', 'backfill_degraded' ) === $GLOBALS['resolved_codes'], '...resolves storage_backfill_quarantined / _systemic / _mark_failed / backfill_degraded' );
t_same( 'mobo_core_backfill_simple_cleanup_v1,mobo_core_unrelated', (string) $db->get_var( "SELECT GROUP_CONCAT(option_name ORDER BY option_name) FROM wp_options WHERE option_name LIKE 'mobo_core_%' AND option_name NOT LIKE 'mobo_core_storage_backfill_excluded%' AND option_name NOT LIKE 'mobo_core_storage_dual_write%' AND option_name NOT LIKE 'mobo_core_storage_backfill_blocked%'" ), '...deletes the sbq / quarantine / consecutive / systemic / degraded options (others kept)' );
t_check( '0' === (string) $db->get_var( "SELECT COUNT(*) FROM wp_mobo_products WHERE product_guid = '__mobo_backfill_canary__'" ) && '0' === (string) $db->get_var( "SELECT COUNT(*) FROM wp_mobo_variants WHERE variant_guid = '__mobo_backfill_canary__'" ) && '1' === (string) $db->get_var( "SELECT COUNT(*) FROM wp_mobo_products WHERE product_guid = 'real-1'" ), '...deletes the canary rows (real rows kept)' );
$st = $state();
t_check( ! isset( $GLOBALS['marks'][90002] ) && isset( $GLOBALS['marks'][91000] ), '...pre-fence: the backfill mark is removed (other workers\' marks kept)' );
t_check( 'running' === $st['status'] && '50001' === $st['cursor_bigint'] && '0' === $st['attempt_count'], '...and the cursor is rewound before it (completed-gaps "0" normalized, then re-run): status running, cursor 50001' );
Mobo_Core_Storage_Bridge::$bad_set = array( 'q2' => true ); Mobo_Core_Storage_Bridge::$fixed = false;
$r = $drive( 50 );
t_check( 'blocked' === $r['status'] && 50002 === $B::blocked_object()['mapId'], '...so the row blocks again for an administrator decision' );
t_check( false === $B::cleanup_intermediate_builds(), 'the cleanup runs only once' );
/* completed-gaps "0" and paused-systemic, without marks. */
delete_option( 'mobo_core_backfill_simple_cleanup_v1' );
$GLOBALS['marks'] = array();
$link->query( "UPDATE wp_mobo_migrations SET status = 'completed-gaps', cursor_text = '0' WHERE migration_key = 'product_variant_state_v1'" );
$B::cleanup_intermediate_builds();
t_same( 'completed', $state()['status'], 'completed-gaps with gaps "0" -> completed' );
delete_option( 'mobo_core_backfill_simple_cleanup_v1' );
$link->query( "UPDATE wp_mobo_migrations SET status = 'paused-systemic', attempt_count = 7 WHERE migration_key = 'product_variant_state_v1'" );
$B::cleanup_intermediate_builds();
$st = $state();
t_check( 'retry' === $st['status'] && '0' === $st['attempt_count'], 'paused-systemic -> retry with the carried attempt count reset to 0' );
/* Post-fence store. */
$reset_all();
$seed_families( array( array( 'p1', 0 ), array( 'p2', 1 ), array( 'p3', 0 ) ) );
Mobo_Core_Storage_Bridge::$fixed = true;
$drive( 50 );
Mobo_Core_Quarantine_Sale_Guard::$held = array();
$GLOBALS['marks'] = array( 90002 => array( 'w' => 'backfill', 'r' => 'repository_write_failed' ) );
Mobo_Core_Storage_Operational_Meta_Retirement::$fenced = true;
t_check( true === $B::cleanup_intermediate_builds(), 'post-fence store: the cleanup runs' );
$x = $B::excluded()[50002] ?? null;
t_check( is_array( $x ) && 90002 === $x['postId'] && 'p2' === $x['guid'] && 'quarantined_by_earlier_build' === $x['reason'] && isset( Mobo_Core_Quarantine_Sale_Guard::$held[90002] ) && isset( $GLOBALS['problems']['storage_backfill_excluded|90002'] ), '...post-fence: the marked product is listed as excluded, OFF SALE, with the open problem and the notice' );
t_check( isset( $GLOBALS['marks'][90002] ) && 'completed' === $state()['status'], '...its mark stays (legacy rows kept for the retry); the cursor is not rewound' );
Mobo_Core_Storage_Operational_Meta_Retirement::$fenced = false;
t_check( true === $B::retry_excluded( 50002 ) && ! isset( $GLOBALS['marks'][90002] ) && ! isset( Mobo_Core_Quarantine_Sale_Guard::$held[90002] ), '...a successful retry restores sale and removes the mark' );
$mig = file_get_contents( $inc . 'class-mobo-core-migration.php' );
t_check( 2 === substr_count( $mig, 'Mobo_Core_Storage_Backfill::cleanup_intermediate_builds();' ), 'the cleanup is wired into activation and the upgrade path (beside the pricing adoption)' );

echo "\n[7] review of e633127\n";
/* (2) a stale blocked object on the failure path. */
$reset_all();
$seed_families( array( array( 'f1', 0 ), array( 'f2', 0 ), array( 'f3', 0 ) ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'f2' => true );
$r = $drive( 50 );
t_check( 'blocked' === $r['status'] && 50002 === $B::blocked_object()['mapId'], 'f2 blocks' );
/* f2 becomes residue (retargeted) and the next row f3 fails once. */
$link->query( "UPDATE wp_posts SET post_type = 'page' WHERE ID = 90002" );
Mobo_Core_Storage_Bridge::$bad_set = array( 'f3' => true );
$GLOBALS['resolved'] = array();
$link->query( "UPDATE wp_mobo_migrations SET attempt_count = 0, status = 'retry' WHERE migration_key = 'product_variant_state_v1'" );
$age( 700 );
$r = $B::process_batch( 50 );
t_check( 'retry' === $r['status'] && '50002' === $state()['cursor_bigint'] && null === $B::blocked_object() && in_array( $problem, $GLOBALS['resolved'], true ), 'the cursor passed the blocked row and a later row fails: the stale blocked notice and its problem are cleared on the failure path' );

/* (3) retry unmarks only backfill marks; (6) variations by Woo parent, beyond one page. */
$reset_all();
$seed_families( array( array( 'g1', 0 ), array( 'g2', 501, 'G2-CASE' ), array( 'g3', 0 ) ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'g2' => true );
$r = $drive( 600 );
t_check( 'blocked' === $r['status'] && 'g2' === $B::blocked_object()['guid'], 'g2 (501 variations whose parent GUID is written differently) blocks' );
t_check( true === $B::exclude_blocked( 50002 ), 'g2 excluded' );
$c0 = count( Mobo_Core_Storage_Bridge::$calls );
$r  = $drive( 600 );
$after = array_slice( Mobo_Core_Storage_Bridge::$calls, $c0 );
t_check( 'completed' === $r['status'] && array( 'g3' ) === $after, 'its variations are found by their Woo parent (not only the parent GUID) and skipped with it; g3 is mirrored' );
$GLOBALS['marks'] = array( 90002 => array( 'w' => 'identity', 'r' => 'other' ), 90003 => array( 'w' => 'backfill', 'r' => 'x' ) );
Mobo_Core_Storage_Bridge::$fixed = true;
$c0 = count( Mobo_Core_Storage_Bridge::$calls );
t_check( true === $B::retry_excluded( 50002 ), 'retry of g2 succeeds' );
t_same( 502, count( Mobo_Core_Storage_Bridge::$calls ) - $c0, '...the product and ALL 501 variations are mirrored (paged beyond 500)' );
t_check( isset( $GLOBALS['marks'][90002] ) && ! isset( $GLOBALS['marks'][90003] ), '...an identity-worker mark is kept; only backfill marks are removed (here: a mirrored variation)' );

/* (4) an excluded entry whose post was deleted. */
$reset_all();
$seed_families( array( array( 'h1', 0 ), array( 'h2', 0 ) ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'h1' => true );
$drive( 50 );
$B::exclude_blocked( 50001 );
$drive( 50 );
$link->query( 'DELETE FROM wp_posts WHERE ID = 90001' );
t_check( isset( $GLOBALS['problems']['storage_backfill_excluded|90001'] ) && isset( Mobo_Core_Quarantine_Sale_Guard::$held[90001] ), 'h1 excluded, then its product is deleted' );
t_check( true === $B::retry_excluded( 50001 ) && ! isset( $B::excluded()[50001] ) && ! isset( Mobo_Core_Quarantine_Sale_Guard::$held[90001] ) && in_array( 'storage_backfill_excluded|90001', $GLOBALS['resolved'], true ), 'retry of a deleted product: the entry is removed, the hold released, the problem resolved (it can clear)' );
$seed_families( array( array( 'h3', 0 ) ), 1, 50010, 90010 );
Mobo_Core_Storage_Bridge::$bad_set = array( 'h3' => true );
$link->query( "UPDATE wp_mobo_migrations SET status = 'running', attempt_count = 0 WHERE migration_key = 'product_variant_state_v1'" );
$drive( 50 );
$B::exclude_blocked( 50011 );
$link->query( "UPDATE wp_posts SET post_type = 'page' WHERE ID = 90011" );
$r = $drive( 50 );
t_check( 'completed' === $r['status'] && ! isset( $B::excluded()[50011] ) && in_array( 'storage_backfill_excluded|90011', $GLOBALS['resolved'], true ), '...and the completion pass prunes an entry whose post changed type' );

echo "\n[8] cleanup: canary per Connection, other Connections, mark-failed entries\n";
$reset_all();
$link->query( 'TRUNCATE wp_mobo_products' ); $link->query( 'TRUNCATE wp_mobo_variants' );
$link->query( "INSERT INTO wp_mobo_products (connection_id, product_guid, created_at, updated_at) VALUES (1, '__mobo_backfill_canary__', UTC_TIMESTAMP(), UTC_TIMESTAMP()), (2, '__mobo_backfill_canary__', UTC_TIMESTAMP(), UTC_TIMESTAMP()), (2, 'keep', UTC_TIMESTAMP(), UTC_TIMESTAMP())" );
$seed_families( array( array( 'k1', 0 ), array( 'k2', 0 ) ), 2, 70000, 95000 );
$seed_families( array( array( 'j1', 0 ), array( 'j2', 0 ), array( 'j3', 0 ) ), 1, 60000, 93000 );
foreach ( array( 1, 2 ) as $cid ) {
	$link->query( "INSERT INTO wp_mobo_migrations (connection_id, migration_key, status, cursor_bigint, created_at, updated_at) VALUES ({$cid}, 'product_variant_state_v1', 'completed', 99999, UTC_TIMESTAMP(), UTC_TIMESTAMP())" );
}
$GLOBALS['marks'] = array( 95002 => array( 'w' => 'backfill', 'r' => 'mirror_failed' ) ); // a row of Connection 2
update_option( 'mobo_core_sbq_1_60002', array( 'familyKey' => 'j2', 'mapId' => 60002, 'postId' => 93002, 'connectionId' => 1, 'members' => array( array( 'mapId' => 60002, 'postId' => 93002 ) ) ) ); // mark-failed: no mark
Mobo_Core_Storage_Operational_Meta_Retirement::$fenced = false;
t_check( true === $B::cleanup_intermediate_builds(), 'pre-fence cleanup runs' );
t_same( '1', (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_products' ), 'canary rows of EVERY Connection deleted (per-Connection, index-led deletes); real rows kept' );
$mig2 = $db->get_row( "SELECT status, cursor_bigint FROM wp_mobo_migrations WHERE connection_id = 2" );
$mig1 = $db->get_row( "SELECT status, cursor_bigint FROM wp_mobo_migrations WHERE connection_id = 1" );
t_check( ! isset( $GLOBALS['marks'][95002] ) && 'running' === $mig2['status'] && '70001' === $mig2['cursor_bigint'], 'a mark whose map row is in another Connection: unmarked AND that Connection rewound (no unmark without rewind)' );
t_check( 'running' === $mig1['status'] && '60001' === $mig1['cursor_bigint'] && null === get_option( 'mobo_core_sbq_1_60002', null ), 'a mark-failed entry (sbq option, no mark): its Connection is rewound before it, then the option is deleted' );
$bf = file_get_contents( $inc . 'class-mobo-core-storage-backfill.php' );
t_check( false !== strpos( $bf, '"DELETE FROM {$table} WHERE connection_id = %d AND {$column} = %s"' ), 'canary DELETE leads with connection_id' );
/* post-fence: a quarantined family recorded only in its sbq entry. */
$reset_all();
$seed_families( array( array( 'n1', 0 ), array( 'n2', 2 ), array( 'n3', 0 ) ) );
Mobo_Core_Storage_Bridge::$fixed = true;
$drive( 50 );
update_option( 'mobo_core_sbq_1_n2', array( 'mapId' => 50002, 'postId' => 90002, 'connectionId' => 1, 'members' => array( array( 'mapId' => 50002, 'postId' => 90002 ), array( 'mapId' => 50003, 'postId' => 90003 ), array( 'mapId' => 50004, 'postId' => 90004 ) ) ) );
Mobo_Core_Storage_Operational_Meta_Retirement::$fenced = true;
t_check( true === $B::cleanup_intermediate_builds(), 'post-fence cleanup runs' );
t_check( array( 50002 ) === array_keys( $B::excluded() ) && isset( Mobo_Core_Quarantine_Sale_Guard::$held[90002] ), '...a family recorded only in its sbq entry is excluded (product only; its variations go with it), off sale' );
Mobo_Core_Storage_Operational_Meta_Retirement::$fenced = false;

echo "\n[9] the cleanup on a clean 10.33.67-shaped store is a no-op\n";
$reset_all();
$link->query( 'TRUNCATE wp_mobo_products' ); $link->query( 'TRUNCATE wp_mobo_variants' );
$seed_families( array( array( 'c1', 0 ), array( 'c2', 3 ), array( 'c3', 0 ) ) );
update_option( 'mobo_core_settings', 'x' ); update_option( 'mobo_core_db_version', '10.33.67' );
$GLOBALS['resolved_codes'] = array();
$fp = static function () use ( $db ) {
	return md5( implode( '|', array(
		(string) $db->get_var( 'SELECT GROUP_CONCAT(CONCAT_WS(",", id, connection_id, remote_guid, wp_post_id, object_type, parent_remote_guid, sync_incomplete) ORDER BY id) FROM wp_mobo_product_map' ),
		(string) $db->get_var( 'SELECT GROUP_CONCAT(CONCAT_WS(",", ID, post_type, post_status, post_parent) ORDER BY ID) FROM wp_posts' ),
		(string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_migrations' ),
		(string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_products' ) . '/' . (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_variants' ),
	) ) );
};
$opts = static function () use ( $db ) { return (string) $db->get_var( 'SELECT GROUP_CONCAT(CONCAT(option_name, "=", option_value) ORDER BY option_name) FROM wp_options' ); };
$before = $fp(); $opts_before = $opts();
Mobo_Core_Storage_Schema::$ready = false;
t_check( false === $B::cleanup_intermediate_builds() && $opts_before === $opts() && $before === $fp(), 'storage not ready yet (10.33.67 has no Custom Storage): nothing done, nothing written, retried later' );
Mobo_Core_Storage_Schema::$ready = true;
t_check( true === $B::cleanup_intermediate_builds(), 'storage ready: the step runs once' );
t_same( $before, $fp(), '...map rows, products, migrations and Custom tables unchanged' );
t_check( $opts_before === (string) $db->get_var( "SELECT GROUP_CONCAT(CONCAT(option_name, '=', option_value) ORDER BY option_name) FROM wp_options WHERE option_name <> 'mobo_core_backfill_simple_cleanup_v1'" ) && false !== get_option( 'mobo_core_backfill_simple_cleanup_v1', false ), '...the only option written is its own done-marker' );
t_check( array() === $B::excluded() && array() === Mobo_Core_Quarantine_Sale_Guard::$held && array() === $GLOBALS['problems'] && array() === $GLOBALS['marks'] && array() === Mobo_Core_Self_Runner::$kicks, '...nothing excluded, nothing held off sale, no problem recorded, no mark, no kick' );
t_check( false === $B::cleanup_intermediate_builds(), '...and it does not run again' );

echo "\n[10] the whole family is released (live: product 51, variations 71-74)\n";
/* From here on a Custom row is "bound" once the bridge mirrored it. */
if ( ! class_exists( 'Mobo_Core_Product_State_Repository', false ) ) { /* conditional: declared only now (not hoisted) */
	final class Mobo_Core_Product_State_Repository { public function get_by_woo_product_id( $id ) { return isset( $GLOBALS['bound'][ absint( $id ) ] ) ? array( 'woo_product_id' => $id ) : null; } }
	final class Mobo_Core_Variant_State_Repository { public function get_by_woo_variation_id( $id ) { return isset( $GLOBALS['bound'][ absint( $id ) ] ) ? array( 'woo_variation_id' => $id ) : null; } }
}
$open_problem = static function ( $code, $id ) { $GLOBALS['problems'][ $code . '|' . $id ] = array( 'object_id' => (string) $id, 'severity' => 'warn' ); };
$reset_all(); $GLOBALS['bound'] = array();
/* Parent GUID on the variation rows written differently: matched by the Woo parent. */
$seed_families( array( array( 'r1', 4, 'R1-OTHER' ), array( 'r2', 0 ) ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'r1' => true );
$drive( 50 );
t_check( true === $B::exclude_blocked( 50001 ), 'r1 (variations 90002-90005) excluded' );
$drive( 50 );
/* State as an earlier quarantine build left it. */
$GLOBALS['marks'] = array( 90002 => array( 'w' => 'backfill' ), 90003 => array( 'w' => 'backfill' ), 90004 => array( 'w' => 'backfill' ), 90005 => array( 'w' => 'identity' ) );
foreach ( array( 90002, 90003, 90004, 90005 ) as $v ) { $open_problem( 'migration_object_quarantined', $v ); }
$xl = $B::excluded(); $xl[50003] = array( 'mapId' => 50003, 'postId' => 90003, 'guid' => 'r1-v2', 'kind' => 'variation', 'reason' => 'quarantined_by_earlier_build', 'excludedAt' => time() );
update_option( 'mobo_core_storage_backfill_excluded_1', $xl );
Mobo_Core_Quarantine_Sale_Guard::$held[90003] = true;
$open_problem( 'storage_backfill_excluded', 90003 );
Mobo_Core_Storage_Bridge::$fixed = true;
t_check( true === $B::retry_excluded( 50001 ), 'retry of the parent succeeds' );
$open = array_keys( $GLOBALS['problems'] );
t_check( ! in_array( 'storage_backfill_excluded|90001', $open, true ) && ! in_array( 'migration_object_quarantined|90002', $open, true ) && ! in_array( 'migration_object_quarantined|90003', $open, true ) && ! in_array( 'migration_object_quarantined|90004', $open, true ), 'the parent\'s AND its variations\' problems resolve (variations matched by Woo parent)' );
t_check( ! in_array( 'storage_backfill_excluded|90003', $open, true ) && ! isset( $B::excluded()[50003] ) && ! isset( Mobo_Core_Quarantine_Sale_Guard::$held[90003] ), 'a variation\'s own exclusion (entry, hold, problem) is released with the parent' );
t_check( in_array( 'migration_object_quarantined|90005', $open, true ) && isset( $GLOBALS['marks'][90005] ) && ! isset( $GLOBALS['marks'][90002] ) && ! isset( $GLOBALS['marks'][90004] ), 'a variation held by another worker\'s mark keeps its mark and its problem (a real quarantine)' );
t_same( array(), $B::excluded(), 'nothing left excluded' );

/* A gone parent: its family follows too. */
$reset_all(); $GLOBALS['bound'] = array();
$seed_families( array( array( 'd1', 2 ), array( 'd2', 0 ) ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'd1' => true );
$drive( 50 );
$B::exclude_blocked( 50001 );
$drive( 50 );
$open_problem( 'migration_object_quarantined', 90002 ); $open_problem( 'storage_backfill_excluded', 90003 );
$link->query( 'DELETE FROM wp_posts WHERE ID = 90001' );
$B::prune_gone_excluded();
$open = array_keys( $GLOBALS['problems'] );
t_check( array() === $B::excluded() && ! in_array( 'storage_backfill_excluded|90001', $open, true ) && ! in_array( 'migration_object_quarantined|90002', $open, true ) && ! in_array( 'storage_backfill_excluded|90003', $open, true ), 'a deleted parent: its and its variations\' problems resolve (legacy parent GUID)' );

/* One-time heal: an earlier build released only the parent. */
$reset_all(); $GLOBALS['bound'] = array();
$seed_families( array( array( 'h1', 3 ), array( 'h2', 1 ) ) );
Mobo_Core_Storage_Bridge::$fixed = true;
$drive( 50 );                     // everything mirrored (bound)
unset( $GLOBALS['bound'][90004] ); // h1-v3 has no Custom row
$GLOBALS['marks'] = array( 90002 => array( 'w' => 'backfill' ), 90003 => array( 'w' => 'backfill' ), 90004 => array( 'w' => 'backfill' ), 90006 => array( 'w' => 'backfill' ) );
foreach ( array( 90002, 90003, 90004, 90006 ) as $v ) { $open_problem( 'migration_object_quarantined', $v ); }
$open_problem( 'storage_backfill_excluded', 90007 ); // stale: not excluded any more
$xl = array( 50005 => array( 'mapId' => 50005, 'postId' => 90005, 'guid' => 'h2', 'kind' => 'product', 'reason' => 'x', 'excludedAt' => time() ) );
update_option( 'mobo_core_storage_backfill_excluded_1', $xl ); // h2 (90005) still excluded: its variation 90006 is covered
t_check( true === $B::heal_released_families(), 'the heal runs once' );
$open = array_keys( $GLOBALS['problems'] );
t_check( ! isset( $GLOBALS['marks'][90002] ) && ! isset( $GLOBALS['marks'][90003] ) && ! in_array( 'migration_object_quarantined|90002', $open, true ) && ! in_array( 'migration_object_quarantined|90003', $open, true ), '...mirrored variations of a released parent: backfill marks removed, problems resolved' );
t_check( isset( $GLOBALS['marks'][90004] ) && in_array( 'migration_object_quarantined|90004', $open, true ), '...a variation without a Custom row keeps its mark and problem' );
t_check( isset( $GLOBALS['marks'][90006] ) && in_array( 'migration_object_quarantined|90006', $open, true ), '...a variation of a still-excluded product is untouched' );
t_check( ! in_array( 'storage_backfill_excluded|90007', $open, true ), '...a stale exclusion problem of an object no longer excluded resolves' );
t_check( false === $B::heal_released_families(), '...and does not run again' );

echo "\n[11] every gone excluded entry is pruned (not only the first 50 / 20)\n";
$reset_all(); $GLOBALS['bound'] = array();
$xl = array();
$posts = array();
for ( $i = 1; $i <= 120; $i++ ) {
	$xl[ 80000 + $i ] = array( 'mapId' => 80000 + $i, 'postId' => 96000 + $i, 'guid' => 'z' . $i, 'kind' => 'product', 'reason' => 'x', 'excludedAt' => time() );
	if ( 0 !== $i % 3 ) { $posts[] = sprintf( "(%d, 'product', 'publish')", 96000 + $i ); } // every 3rd post deleted
}
$xl[80200] = array( 'mapId' => 80200, 'postId' => 96200, 'guid' => 'zv', 'kind' => 'variation', 'reason' => 'x', 'excludedAt' => time() );
$posts[] = "(96200, 'product', 'publish')"; // retargeted: no longer a variation
$link->query( 'INSERT INTO wp_posts (ID, post_type, post_status) VALUES ' . implode( ',', $posts ) );
update_option( 'mobo_core_storage_backfill_excluded_1', $xl );
$calls = array(); do { $n = $B::prune_gone_excluded(); $calls[] = $n; } while ( $n > 0 && count( $calls ) < 10 );
t_same( array( 20, 20, 1, 0 ), $calls, '121 entries: the 40 deleted posts (spread over all of them) and the retargeted one are dropped, at most 20 per call' );
$left = $B::excluded();
t_check( 80 === count( $left ) && isset( $left[80001] ) && ! isset( $left[80003] ) && ! isset( $left[80120] ) && ! isset( $left[80200] ), '...the 80 live entries are kept' );
t_check( in_array( 'storage_backfill_excluded|96120', $GLOBALS['resolved'], true ), '...an entry far beyond the first 50 resolves its problem' );
$bf5 = file_get_contents( $inc . 'class-mobo-core-storage-backfill.php' );
t_check( false !== strpos( $bf5, 'SELECT ID, post_type FROM {$wpdb->posts} WHERE ID IN (' ) && false !== strpos( $bf5, 'array_chunk( array_values( array_unique( $ids ) ), self::PRUNE_CHUNK )' ), '...one chunked SELECT ID, post_type (no per-entry lookups)' );
$mig = file_get_contents( $inc . 'class-mobo-core-migration.php' );
t_check( 2 === substr_count( $mig, 'Mobo_Core_Storage_Backfill::heal_released_families();' ), 'the heal is wired beside the cleanup (activation and upgrade path)' );

echo "\n[12] fail closed (a failed query never puts an unmirrored product back on sale)\n";
$seed_excluded = static function ( $n, $first_map = 81000, $first_post = 97000 ) use ( $link ) {
	$xl = array(); $posts = array();
	for ( $i = 1; $i <= $n; $i++ ) {
		$xl[ $first_map + $i ] = array( 'mapId' => $first_map + $i, 'postId' => $first_post + $i, 'guid' => 'x' . $i, 'kind' => 'product', 'reason' => 'x', 'excludedAt' => time() );
		$posts[] = sprintf( "(%d, 'product', 'publish')", $first_post + $i );
		Mobo_Core_Quarantine_Sale_Guard::$held[ $first_post + $i ] = true;
	}
	$link->query( 'INSERT INTO wp_posts (ID, post_type, post_status) VALUES ' . implode( ',', $posts ) );
	update_option( 'mobo_core_storage_backfill_excluded_1', $xl );
};
$reset_all(); $GLOBALS['bound'] = array();
$seed_excluded( 30 );
$db->fail_like = array( 'SELECT ID, post_type FROM wp_posts WHERE ID IN' );
$db->log = array();
t_check( 0 === $B::prune_gone_excluded() && 30 === count( $B::excluded() ) && 30 === count( Mobo_Core_Quarantine_Sale_Guard::$held ), 'the chunk SELECT fails (wpdb returns array()): nothing dropped, every product stays off sale' );
t_same( 0, count( preg_grep( '/SELECT post_type FROM wp_posts WHERE ID =/', $db->log ) ), '...it stops at the failed chunk (last_error), before any per-ID lookup' );
$db->fail_like = array();
$link->query( 'DELETE FROM wp_posts WHERE ID = 97005' );
$db->fail_like = array( 'SELECT post_type FROM wp_posts WHERE ID =' );
t_check( 0 === $B::prune_gone_excluded() && 30 === count( $B::excluded() ), 'a candidate whose per-ID confirmation fails is not dropped' );
$db->fail_like = array();
t_check( 1 === $B::prune_gone_excluded() && ! isset( $B::excluded()[81005] ) && 29 === count( $B::excluded() ), '...confirmed on the next call: only the really deleted product is dropped' );
$link->query( 'DELETE FROM wp_posts WHERE ID BETWEEN 97006 AND 97030' );
t_check( 20 === $B::prune_gone_excluded() && 9 === count( $B::excluded() ), 'at most 20 drops per call (25 gone)' );
t_check( 5 === $B::prune_gone_excluded() && 4 === count( $B::excluded() ), '...the rest on the next call' );
/* The retry: a failed variation page keeps the product off sale. */
$reset_all(); $GLOBALS['bound'] = array();
$seed_families( array( array( 'q1', 2 ), array( 'q2', 0 ) ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'q1' => true );
$drive( 50 );
$B::exclude_blocked( 50001 );
$drive( 50 );
Mobo_Core_Storage_Bridge::$fixed = true;
$db->fail_like = array( 'parent_remote_guid = ' );
t_check( false === $B::retry_excluded( 50001 ) && isset( $B::excluded()[50001] ) && isset( Mobo_Core_Quarantine_Sale_Guard::$held[90001] ), 'retry whose variation lookup fails: not restored, still off sale' );
$db->fail_like = array( 'SELECT post_type FROM wp_posts WHERE ID =' );
Mobo_Core_Storage_Bridge::$fixed = false; // the retry itself fails too
$calls_before = count( Mobo_Core_Storage_Bridge::$calls );
$held_before  = Mobo_Core_Quarantine_Sale_Guard::$held;
t_check( false === $B::retry_excluded( 50001 ) && isset( $B::excluded()[50001] ) && $held_before === Mobo_Core_Quarantine_Sale_Guard::$held && count( Mobo_Core_Storage_Bridge::$calls ) > $calls_before, 'retry whose gone-check fails: never treated as gone - a normal (failed) retry runs; excluded()[50001] still set, the hold unchanged' );
$db->fail_like = array();
/* The backfill: a failed row query is not completion. */
$reset_all(); $GLOBALS['bound'] = array();
$seed_families( array( array( 'w1', 0 ), array( 'w2', 0 ) ) );
$db->fail_like = array( 'ORDER BY id ASC' );
$age( 700 );
$r = $B::process_batch( 50 );
$db->fail_like = array();
$st = $state();
t_check( 'db-error' === $r['status'] && ( null === $st || ! in_array( (string) $st['status'], array( 'completed', 'completed-gaps' ), true ) ), 'a failed row SELECT: status db-error, the backfill is NOT completed (no fence, no prune)' );
/* The cleanup: a failed read stops it before anything is deleted or unmarked. */
$reset_all(); $GLOBALS['bound'] = array();
$seed_families( array( array( 'u1', 0 ), array( 'u2', 0 ) ) );
$drive( 50 );
update_option( 'mobo_core_sbq_1_u2', array( 'mapId' => 50002, 'postId' => 90002, 'connectionId' => 1 ) );
$GLOBALS['marks'] = array( 90001 => array( 'w' => 'backfill' ) );
$db->fail_like = array( 'option_value v FROM wp_options' );
t_check( false === $B::cleanup_intermediate_builds() && null !== get_option( 'mobo_core_sbq_1_u2', null ) && isset( $GLOBALS['marks'][90001] ) && false === get_option( 'mobo_core_backfill_simple_cleanup_v1', false ), 'cleanup: the entry read fails -> nothing deleted, nothing unmarked, not marked done (retried)' );
$db->fail_like = array( 'SELECT DISTINCT connection_id FROM wp_mobo_product_map' );
t_check( false === $B::cleanup_intermediate_builds() && null !== get_option( 'mobo_core_sbq_1_u2', null ) && isset( $GLOBALS['marks'][90001] ), 'cleanup: the map read fails -> same' );
$db->fail_like = array();
t_check( true === $B::cleanup_intermediate_builds() && null === get_option( 'mobo_core_sbq_1_u2', null ), '...and runs once the reads work' );
/* Item 4: a variation's own exclusion stays unless it was mirrored. */
$reset_all(); $GLOBALS['bound'] = array();
$seed_families( array( array( 'v1', 2 ), array( 'v2', 0 ) ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'v1' => true );
$drive( 50 );
$B::exclude_blocked( 50001 );
$drive( 50 );
$link->query( "UPDATE wp_posts SET post_status = 'trash' WHERE ID = 90003" ); // residue: not mirrored by the retry
$xl = $B::excluded(); $xl[50003] = array( 'mapId' => 50003, 'postId' => 90003, 'guid' => 'v1-v2', 'kind' => 'variation', 'reason' => 'x', 'excludedAt' => time() );
update_option( 'mobo_core_storage_backfill_excluded_1', $xl );
Mobo_Core_Quarantine_Sale_Guard::$held[90003] = true;
$GLOBALS['problems']['storage_backfill_excluded|90003'] = array( 'object_id' => '90003', 'severity' => 'error' );
Mobo_Core_Storage_Bridge::$fixed = true;
t_check( true === $B::retry_excluded( 50001 ), 'parent v1 restored' );
t_check( isset( $B::excluded()[50003] ) && isset( Mobo_Core_Quarantine_Sale_Guard::$held[90003] ) && isset( $GLOBALS['problems']['storage_backfill_excluded|90003'] ), 'a variation with its own exclusion that was NOT mirrored (no Custom row) keeps its entry, hold and problem' );
t_check( ! isset( Mobo_Core_Quarantine_Sale_Guard::$held[90001] ) && ! isset( $B::excluded()[50001] ), '...the parent itself is back on sale' );
/* Heal: every Connection's exclusions; deadline; done only when complete; failed read. */
$reset_all(); $GLOBALS['bound'] = array( 90002 => true, 90003 => true, 90004 => true );
$link->query( "INSERT INTO wp_posts (ID, post_type, post_status) VALUES (90002, 'product', 'publish'), (90003, 'product', 'publish'), (90004, 'product', 'publish')" );
$GLOBALS['marks'] = array( 90002 => array( 'w' => 'backfill' ), 90003 => array( 'w' => 'backfill' ), 90004 => array( 'w' => 'backfill' ) );
update_option( 'mobo_core_storage_backfill_excluded_2', array( 51111 => array( 'mapId' => 51111, 'postId' => 90003, 'kind' => 'product' ) ) ); // excluded in Connection 2
$db->fail_like = array( 'SELECT option_value FROM wp_options WHERE option_name LIKE' );
t_check( false === $B::heal_released_families() && 3 === count( $GLOBALS['marks'] ) && false === get_option( 'mobo_core_backfill_family_heal_v1', false ), 'heal: the exclusion read fails -> nothing unmarked, not done' );
$db->fail_like = array();
Mobo_Core_Request_Deadline::$ok = false;
t_check( false === $B::heal_released_families() && 3 === count( $GLOBALS['marks'] ) && false === get_option( 'mobo_core_backfill_family_heal_v1', false ), 'heal: out of time -> stops, not marked done (continues on the next request)' );
Mobo_Core_Request_Deadline::$ok = true;
t_check( true === $B::heal_released_families() && false !== get_option( 'mobo_core_backfill_family_heal_v1', false ), 'heal: completes on the next request, then done' );
t_check( ! isset( $GLOBALS['marks'][90002] ) && isset( $GLOBALS['marks'][90003] ) && ! isset( $GLOBALS['marks'][90004] ), '...a mark of a product excluded in ANOTHER Connection is kept; the others (bound, not excluded) are removed' );

echo "\n[13] post reads, heal reads, cron maintenance\n";
/* (1) the unit's post read fails: the cursor never advances over live rows. */
$reset_all(); $GLOBALS['bound'] = array();
$seed_families( array( array( 'p1', 0 ), array( 'p2', 0 ), array( 'p3', 0 ) ) );
$db->fail_like = array( 'SELECT ID, post_type, post_status FROM wp_posts', 'SELECT post_type FROM wp_posts WHERE ID =', 'SELECT post_status FROM wp_posts WHERE ID =' );
$age( 700 );
$r  = $B::process_batch( 50 );
$st = $state();
t_check( 'retry' === $r['status'] && '0' === (string) $st['cursor_bigint'] && 'retry' === $st['status'] && 0 === count( Mobo_Core_Storage_Bridge::$calls ) && 0 === (int) ( $r['skipped'] ?? 0 ), 'the unit\'s post read fails: status retry persisted, cursor not advanced, nothing skipped as residue or mirrored' );
$db->fail_like = array();
$age( 700 );
$r = $drive( 50 );
t_check( 'completed' === $r['status'] && array( 'p1', 'p2', 'p3' ) === Mobo_Core_Storage_Bridge::$calls, '...the next pass mirrors all three (none was lost as "deleted")' );
/* (1) the retry's post read fails: not restored. */
$reset_all(); $GLOBALS['bound'] = array();
$seed_families( array( array( 'k1', 2 ), array( 'k2', 0 ) ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'k1' => true );
$drive( 50 );
$B::exclude_blocked( 50001 );
$drive( 50 );
Mobo_Core_Storage_Bridge::$fixed = true;
$db->fail_like = array( 'SELECT ID, post_type, post_status FROM wp_posts', 'SELECT post_type FROM wp_posts WHERE ID =', 'SELECT post_status FROM wp_posts WHERE ID =' );
t_check( false === $B::retry_excluded( 50001 ) && isset( $B::excluded()[50001] ) && isset( Mobo_Core_Quarantine_Sale_Guard::$held[90001] ), 'retry whose variation post read fails: not restored, still off sale (variations not read as residue)' );
$db->fail_like = array();
t_check( true === $B::retry_excluded( 50001 ) && in_array( 'k1-v1', Mobo_Core_Storage_Bridge::$calls, true ) && in_array( 'k1-v2', Mobo_Core_Storage_Bridge::$calls, true ), '...restored once the read works, its variations mirrored' );
/* (3) heal: a failed marks / open-items read is not "nothing to do". */
$reset_all(); $GLOBALS['bound'] = array( 90002 => true );
$link->query( "INSERT INTO wp_posts (ID, post_type, post_status) VALUES (90002, 'product', 'publish')" );
$GLOBALS['marks'] = array( 90002 => array( 'w' => 'backfill' ) );
$GLOBALS['marks_fail'] = true;
t_check( false === $B::heal_released_families() && false === get_option( 'mobo_core_backfill_family_heal_v1', false ), 'heal: the marks read fails -> not done' );
$GLOBALS['marks_fail'] = false; $GLOBALS['open_fail'] = true;
t_check( false === $B::heal_released_families() && false === get_option( 'mobo_core_backfill_family_heal_v1', false ), 'heal: the open-problems read fails -> not done' );
$GLOBALS['open_fail'] = false;
t_check( true === $B::heal_released_families() && ! isset( $GLOBALS['marks'][90002] ), '...done once both reads work' );
/* (2, 5) the cron runner continues them after the stamp and prunes. */
$reset_all(); $GLOBALS['bound'] = array();
$seed_excluded( 3, 82000, 98000 );
$link->query( 'DELETE FROM wp_posts WHERE ID = 98002' );
$m = $B::maintenance_from_runner();
t_check( true === $m['cleanup'] && true === $m['heal'] && 1 === $m['pruned'] && ! isset( $B::excluded()[82002] ), 'maintenance_from_runner(): cleanup and heal run (not done yet), a gone exclusion is pruned without an admin page view' );
$m = $B::maintenance_from_runner();
t_check( false === $m['cleanup'] && false === $m['heal'] && 0 === $m['pruned'], '...then option-gated no-ops' );
$cr = file_get_contents( $inc . 'class-mobo-core-cron-runner.php' );
t_check( false !== strpos( $cr, "Mobo_Core_Storage_Backfill::maintenance_from_runner();" ) && false !== strpos( $cr, "self::set_stage( 'backfill-maintenance' );" ), 'the cron runner calls it (leftover budget, not while the upgrade is paused)' );

echo "\n[14] earlier failed marks read; prune every Connection\n";
$reset_all(); $GLOBALS['bound'] = array( 90002 => true );
$link->query( "INSERT INTO wp_posts (ID, post_type, post_status) VALUES (90002, 'product', 'publish')" );
$GLOBALS['marks'] = array( 90002 => array( 'w' => 'backfill' ) );
$GLOBALS['problems']['migration_object_quarantined|90002'] = array( 'object_id' => '90002', 'severity' => 'warn' );
$GLOBALS['marks_read_failed'] = true; // an earlier query of all() failed; last_error was cleared by later queries
t_check( false === $B::heal_released_families() && false === get_option( 'mobo_core_backfill_family_heal_v1', false ) && isset( $GLOBALS['marks'][90002] ) && isset( $GLOBALS['problems']['migration_object_quarantined|90002'] ), 'heal: Migration_Quarantine::last_read_failed() -> not done, nothing unmarked, no notice resolved' );
$GLOBALS['marks_read_failed'] = false;
t_check( true === $B::heal_released_families(), '...done once the marks read is good' );
/* The runner prunes every Connection's excluded list. */
$reset_all(); $GLOBALS['bound'] = array();
$link->query( "INSERT INTO wp_posts (ID, post_type, post_status) VALUES (99001, 'product', 'publish')" );
update_option( 'mobo_core_storage_backfill_excluded_2', array( 83001 => array( 'mapId' => 83001, 'postId' => 99001, 'guid' => 'c2a', 'kind' => 'product', 'reason' => 'x', 'excludedAt' => time() ), 83002 => array( 'mapId' => 83002, 'postId' => 99002, 'guid' => 'c2b', 'kind' => 'product', 'reason' => 'x', 'excludedAt' => time() ) ) );
$m = $B::maintenance_from_runner();
$c2 = get_option( 'mobo_core_storage_backfill_excluded_2', array() );
t_check( 1 === $m['pruned'] && isset( $c2[83001] ) && ! isset( $c2[83002] ), 'maintenance: a deleted product in Connection 2\'s excluded list is pruned (not only the current Connection)' );
update_option( 'mobo_core_storage_backfill_excluded_0', array( 84001 => array( 'mapId' => 84001, 'postId' => 99003, 'guid' => 'c0', 'kind' => 'product', 'reason' => 'x', 'excludedAt' => time() ) ) );
$m0 = $B::maintenance_from_runner();
t_check( 1 === $m0['pruned'] && array() === get_option( 'mobo_core_storage_backfill_excluded_0', array( 'x' ) ), '...and the Connection-0 legacy list too' );

echo "\n" . $GLOBALS['checks'] . ' checks, ' . $GLOBALS['fails'] . ' failure(s) on PHP ' . PHP_VERSION . "\n";
exit( $GLOBALS['fails'] > 0 ? 1 : 0 );
