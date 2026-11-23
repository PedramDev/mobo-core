<?php
/**
 * Custom-storage backfill, simple model (review of 4d658ea: the quarantine /
 * breaker / fallback-read machinery is reverted to the pre-e818769 shape).
 *
 * A row that cannot be mirrored is retried with bounded backoff; after
 * BLOCK_AFTER attempts the backfill reports status "blocked" with the exact
 * blockedObject {postId, guid, kind, reason, attempts, since} and ONE error
 * problem storage_backfill_blocked (origin migration). It keeps retrying
 * (<= 10 min). An administrator can retry it now or EXCLUDE it (legacy data
 * kept, the migration completes). No automatic quarantine, no canary, the
 * fenced read paths as before e818769.
 *
 *  [1] a blocked row: backoff, then status blocked + blockedObject + problem;
 *  [2] retry now: mirrors, resolves, completes;
 *  [3] exclude: the migration completes, legacy data untouched, problem resolved;
 *  [4] the read paths are unchanged; admin actions are nonce/capability guarded;
 *      fingerprint and health names.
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
	public static function mirror_product_legacy_state( $g, $id, $inc = false ) { self::$scoped[] = self::$depth > 0; return self::attempt( $g, $id ); }
	public static function mirror_variant_legacy_state( $g, $id, $p, $inc = false ) { self::$scoped[] = self::$depth > 0; return self::attempt( $g, $id ); }
	/* Pre-fence legacy-read scope and verification (retry path). */
	public static $depth = 0; public static $scoped = array(); public static $covers = true; public static $verified = array();
	public static function begin_migration_pre_fence_legacy_reads() { self::$depth++; }
	public static function end_migration_pre_fence_legacy_reads() { self::$depth = max( 0, self::$depth - 1 ); }
	public static function custom_covers_legacy( $post_id ) { self::$verified[] = array( $post_id, self::$depth > 0 ); return self::$covers; }
}

$GLOBALS['marks'] = array();
final class Mobo_Core_Request_Deadline { public static $ok = true; public static function has_time( $s = 0 ) { return self::$ok; } }
require_once dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-storage-backfill.php';
$B = 'Mobo_Core_Storage_Backfill';

$link->query( 'CREATE TABLE wp_posts (ID bigint(20) unsigned NOT NULL, post_type varchar(20) NOT NULL, post_status varchar(20) NOT NULL, PRIMARY KEY (ID))' );
$link->query( "CREATE TABLE wp_options (option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL, option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT 'yes', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name))" );
$link->query( "CREATE TABLE wp_mobo_migrations (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, connection_id bigint(20) unsigned NOT NULL DEFAULT 0, migration_key varchar(191) NOT NULL, migration_version int NOT NULL DEFAULT 1, status varchar(32) NOT NULL DEFAULT 'pending', cursor_bigint bigint(20) unsigned NOT NULL DEFAULT 0, cursor_text varchar(191) NOT NULL DEFAULT '0', attempt_count int NOT NULL DEFAULT 0, last_error text NULL, started_at datetime NULL, completed_at datetime NULL, created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (id), UNIQUE KEY migration_key (connection_id, migration_key(180)))" );
$link->query( "CREATE TABLE wp_mobo_products (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, connection_id bigint(20) unsigned NOT NULL DEFAULT 0, product_guid varchar(191) NOT NULL, woo_product_id bigint(20) unsigned NULL DEFAULT NULL, desired_hash varchar(64) NOT NULL DEFAULT '', created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (id), UNIQUE KEY product_guid (connection_id, product_guid(180)))" );
$link->query( "CREATE TABLE wp_mobo_variants (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, connection_id bigint(20) unsigned NOT NULL DEFAULT 0, variant_guid varchar(191) NOT NULL, product_guid varchar(191) NOT NULL, desired_hash varchar(64) NOT NULL DEFAULT '', created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (id), UNIQUE KEY variant_guid (connection_id, variant_guid(180)))" );
$link->query( "CREATE TABLE wp_mobo_product_map (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, connection_id bigint(20) unsigned NOT NULL DEFAULT 0, remote_guid varchar(191) NOT NULL, wp_post_id bigint(20) unsigned NOT NULL, object_type varchar(20) NOT NULL, parent_remote_guid varchar(191) NOT NULL DEFAULT '', last_hash varchar(64) NOT NULL DEFAULT '', sync_incomplete tinyint(1) NOT NULL DEFAULT 0, PRIMARY KEY (id))" );
/* The griffinstore shape: attribute-hold test products s7, s8 (unmirrorable), s9, one trashed (s13s). */
$rows = array( array( 674484, 'ahf595839-s7', 28491, 'product' ), array( 674512, 'ahf595839-s8', 28498, 'product' ), array( 674514, 'ahf595839-s8-v-c0', 28499, 'variation', 'ahf595839-s8' ), array( 674566, 'ahf595839-s9', 28505, 'product' ), array( 675168, 'ahf595839-s13s', 28540, 'product' ) );
foreach ( $rows as $r ) {
	$link->query( sprintf( "INSERT INTO wp_mobo_product_map (id, connection_id, remote_guid, wp_post_id, object_type, parent_remote_guid) VALUES (%d, 1, '%s', %d, '%s', '%s')", $r[0], $r[1], $r[2], $r[3], $r[4] ?? '' ) );
	$link->query( sprintf( "INSERT INTO wp_posts VALUES (%d, '%s', '%s')", $r[2], 'variation' === $r[3] ? 'product_variation' : 'product', 28540 === $r[2] ? 'trash' : 'publish' ) );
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
$r = $B::retry_now();
t_check( in_array( $r['status'], array( 'completed', 'completed-gaps' ), true ) && null === $B::blocked_object() && in_array( $problem, $GLOBALS['resolved'], true ), 'retry now (no waiting for the backoff): the row mirrors, the blocked object is cleared, the problem resolves, the backfill completes' );
t_same( 0, $B::health()['blocked'], 'health: blocked=0' );

echo "\n[3] administrator: exclude\n";
$reset_all();
$seed_families( array( array( 'e1', 0 ), array( 'e2', 1 ), array( 'e3', 0 ) ) );
Mobo_Core_Storage_Bridge::$bad_set = array( 'e2' => true );
$r = $drive( 50 );
t_check( 'blocked' === $r['status'] && 'e2' === $B::health()['blockedObject']['guid'], 'e2 blocks after its attempts' );
$before_map   = (string) $db->get_var( 'SELECT GROUP_CONCAT(id, remote_guid, wp_post_id ORDER BY id) FROM wp_mobo_product_map' );
$before_posts = (string) $db->get_var( 'SELECT GROUP_CONCAT(ID, post_status ORDER BY ID) FROM wp_posts' );
t_check( true === $B::exclude_blocked(), 'exclude the blocked product' );
$calls_at_exclude = count( Mobo_Core_Storage_Bridge::$calls );
t_check( null === $B::blocked_object() && in_array( $problem, $GLOBALS['resolved'], true ), '...the blocked object is cleared and the problem resolves' );
$r = $drive( 50 );
t_check( 'completed' === $r['status'] && 1 === $B::health()['excluded'] && isset( $B::excluded()[50002] ), 'the backfill completes (the excluded row is skipped; it is not a real gap); health excluded=1' );
t_check( ! in_array( 'e2', array_slice( Mobo_Core_Storage_Bridge::$calls, $calls_at_exclude ), true ) && in_array( 'e3', array_slice( Mobo_Core_Storage_Bridge::$calls, $calls_at_exclude ), true ), '...the excluded row is never mirrored again; the rows after it are' );
t_same( $before_map, (string) $db->get_var( 'SELECT GROUP_CONCAT(id, remote_guid, wp_post_id ORDER BY id) FROM wp_mobo_product_map' ), 'legacy data kept: the map rows are untouched' );
t_same( $before_posts, (string) $db->get_var( 'SELECT GROUP_CONCAT(ID, post_status ORDER BY ID) FROM wp_posts' ), '...and the products are untouched' );
$ex = $B::excluded()[50002];
t_check( $ex['excludedAt'] > 0 && array_key_exists( 'excludedBy', $ex ) && 'e2' === $ex['guid'] && 'repository_write_failed' === $ex['reason'], '...the exclusion is recorded (product, reason, time, user) and listed in the admin notice' );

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
t_check( false === strpos( $mq, 'function retains_legacy' ) && false === strpos( $bf, 'canary' ) && false === strpos( $bf, 'quarantine_family' ) && false === strpos( $bf, 'paused-systemic\', $' ), 'no automatic quarantine, no canary, no paused-systemic machinery' );
$g = substr( $bf, strpos( $bf, 'private static function guard_admin_action(' ), 400 );
t_check( false !== strpos( $g, "current_user_can( 'manage_woocommerce' )" ) && false !== strpos( $g, 'check_admin_referer( $action );' ), 'retry now / exclude: capability manage_woocommerce + nonce' );
$ad = file_get_contents( $inc . 'class-mobo-core-admin.php' );
t_check( false !== strpos( $ad, 'Mobo_Core_Storage_Backfill::register_hooks();' ), '...hooks registered with the admin' );
t_same( 'waiting', Mobo_Core_Storage_Backfill::progress_status( 'blocked' ), 'progress fingerprint: blocked rounds are "waiting" (no false progress)' );
t_check( 'waiting' === Mobo_Core_Storage_Backfill::progress_status( 'retry' ) && 'waiting' === Mobo_Core_Storage_Backfill::progress_status( 'retry-wait' ) && 'running' === Mobo_Core_Storage_Backfill::progress_status( 'running' ), '...retry / retry-wait too; running stays running' );
foreach ( array( 'status', 'blocked', 'systemic', 'degraded', 'attempts', 'nextRetryAt', 'lastError', 'gaps', 'cursor', 'quarantined', 'blockedObject', 'excluded' ) as $key ) {
	t_check( array_key_exists( $key, $B::health() ), 'health.' . $key );
}

echo "\n" . $GLOBALS['checks'] . ' checks, ' . $GLOBALS['fails'] . ' failure(s) on PHP ' . PHP_VERSION . "\n";
exit( $GLOBALS['fails'] > 0 ? 1 : 0 );
