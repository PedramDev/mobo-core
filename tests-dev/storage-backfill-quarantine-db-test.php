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
 * Requirement: no single product blocks the migration forever.
 *  [1] a failing row is retried with backoff (not on every kick) and reported
 *      truthfully (blocked, attempts, next retry);
 *  [2] after 5 failures it is quarantined: problem with the reason and the
 *      legacy map id, legacy data untouched, the backfill continues and
 *      completes (completed-gaps -> the retirement and the stamp can proceed);
 *  [3] the bounded repair path retries it later and resolves the problem.
 *
 *  [4] review: a systemic failure trips a circuit breaker (blocked-systemic,
 *      one problem, backoff, nothing evicted) instead of quarantining the
 *      catalog; quarantined rows are counted apart from real gaps and the
 *      status flips to completed once they resolve; one option per row (no
 *      shared read-modify-write); the 10.34.78 array store is migrated.
 *  [5] review of the breaker: independent bad rows never trip it (in-loop
 *      streak reset + probe-mirroring the next rows); a real systemic failure
 *      still blocks and recovers; the systemic problem closes whenever the
 *      status leaves blocked-systemic; per-Connection counts; real merges.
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

echo "[1] a failing row: backoff + truthful report\n";
$r = $B::process_batch( 50 );
$s = $state();
t_check( 'retry' === $r['status'] && '674484' === $s['cursor_bigint'] && '1' === $s['attempt_count'] && false !== strpos( $s['last_error'], 'legacy map id 674512 (attempt 1 of 5' ), 'first failure: s7 mirrored, the cursor stops before s8 (map id 674512), attempt 1 of 5' );
$calls = count( Mobo_Core_Storage_Bridge::$calls );
$r = $B::process_batch( 50 );
t_check( 'retry-wait' === $r['status'] && $calls === count( Mobo_Core_Storage_Bridge::$calls ) && $r['nextRetryAt'] > time(), 'an immediate kick does not hammer the product: retry-wait until the backoff (30 s) has passed' );
$h = $B::health();
t_check( 1 === $h['blocked'] && 1 === $h['attempts'] && $h['nextRetryAt'] > time() && 0 === $h['quarantined'] && false !== strpos( $h['lastError'], '674512' ), 'health reports blocked=1, attempts, next retry and the failing map id (no silent "ok")' );
for ( $i = 2; $i <= 4; $i++ ) { $age( 700 ); $B::process_batch( 50 ); }
$s = $state();
t_check( '4' === $s['attempt_count'] && '674484' === $s['cursor_bigint'], 'attempts 2-4 (with backoff): still the same row, still reported' );

echo "\n[2] the 5th failure quarantines it: the backfill completes\n";
$age( 700 );
$r = $B::process_batch( 50 );
$s = $state();
t_check( 'completed-gaps' === $r['status'] && 1 === $r['quarantined'] && '675168' === $s['cursor_bigint'], 'quarantined on attempt 5; s8\'s variation, s9 and the trashed s13s are processed; status completed-gaps (accepted by the operational retirement -> the migration can stamp)' );
$q = $B::quarantined();
t_check( isset( $q[674512] ) && 'ahf595839-s8' === $q[674512]['guid'] && 28498 === $q[674512]['postId'] && 'repository_write_failed' === $q[674512]['reason'] && 5 === $q[674512]['attempts'], 'quarantine entry: map id, guid, post, the bridge reason, attempts' );
$st0 = $B::get_status();
t_check( 0 === $st0['gaps'] && 1 === $st0['quarantinedGaps'] && 'completed-gaps' === $st0['status'], 'review: the quarantined row is counted apart (quarantinedGaps=1, real gaps=0)' );
$p = $GLOBALS['problems']['storage_backfill_quarantined|backfill_674512'] ?? null;
t_check( is_array( $p ) && false !== strpos( $p['title'], '674512' ) && false !== strpos( $p['title'], 'repository_write_failed' ) && false !== strpos( $p['title'], 'دست‌نخورده' ), 'problem recorded with the reason and the legacy map id (Persian)' );
t_same( '5', (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_product_map' ), 'legacy data untouched: every map row is still there' );
t_same( 'publish', get_post_status( 28498 ), '...and the product itself is untouched' );
$h = $B::health();
t_check( 0 === $h['blocked'] && 1 === $h['quarantined'] && 'completed-gaps' === $h['status'], 'health: no longer blocked, 1 quarantined' );
$mg = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-migration.php' );
t_check( false !== strpos( $mg, "\$result['backfillBlocked']     = absint( \$backfill['blocked'] );" ) && false !== strpos( $mg, "\$result['backfillQuarantined'] = absint( \$backfill['quarantined'] );" ), 'every migration slice (the kick answer) carries backfillBlocked / backfillQuarantined' );
$cr = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-cron-runner.php' );
t_check( false !== strpos( $cr, "'backfillQuarantined' => absint( \$migration['backfillQuarantined'] ?? 0 )," ) && false !== strpos( $cr, 'Mobo_Core_Storage_Backfill::retry_quarantined( 3 )' ), 'the runner answer includes them; the runner calls the bounded repair path' );

echo "\n[3] bounded repair path\n";
$o = $B::retry_quarantined( 3 );
t_check( 1 === $o['tried'] && 0 === $o['mirrored'] && 1 === $o['remaining'], 'still unmirrorable: tried once, stays quarantined' );
$o = $B::retry_quarantined( 3 );
t_same( 0, $o['tried'], '...at most once an hour' );
Mobo_Core_Storage_Bridge::$fixed = true;
update_option( Mobo_Core_Storage_Backfill::QUARANTINE_RETRY_AT_OPTION, time() - 4000 );
$o = $B::retry_quarantined( 3 );
t_check( 1 === $o['mirrored'] && 0 === $o['remaining'] && in_array( 'storage_backfill_quarantined|backfill_674512', $GLOBALS['resolved'], true ), 'once it can mirror: it leaves the quarantine and its problem resolves' );
t_same( 'completed', $B::get_status()['status'], 'review: the last quarantined row resolved -> status flips to completed (reconciler and promotion evidence come back on)' );

/* A quarantined product that was deleted meanwhile is residue, not work. */
Mobo_Core_Storage_Bridge::$fixed = false;
$link->query( "UPDATE wp_mobo_migrations SET status='pending', cursor_bigint=674484, cursor_text='0', attempt_count=4" );
$age( 700 );
$B::process_batch( 50 );
$link->query( "UPDATE wp_posts SET post_status='trash' WHERE ID=28498" );
update_option( Mobo_Core_Storage_Backfill::QUARANTINE_RETRY_AT_OPTION, 0 );
$o = $B::retry_quarantined( 3 );
t_check( 1 === $o['removed'] && 0 === $o['remaining'], 'a quarantined product trashed meanwhile leaves the quarantine (nothing left to mirror)' );

echo "\n[4] review of the quarantine: systemic breaker, gap accounting, storage\n";
/* 30 rows that ALL fail: a systemic cause. */
$link->query( 'TRUNCATE wp_mobo_product_map' ); $link->query( 'TRUNCATE wp_posts' ); $link->query( 'TRUNCATE wp_mobo_migrations' );
$link->query( "DELETE FROM wp_options" );
$GLOBALS['problems'] = array(); $GLOBALS['resolved'] = array();
for ( $i = 1; $i <= 30; $i++ ) {
	$link->query( sprintf( "INSERT INTO wp_mobo_product_map (id, connection_id, remote_guid, wp_post_id, object_type) VALUES (%d, 1, 'sys-%d', %d, 'product')", 1000 + $i, $i, 5000 + $i ) );
	$link->query( sprintf( "INSERT INTO wp_posts VALUES (%d, 'product', 'publish')", 5000 + $i ) );
}
Mobo_Core_Storage_Bridge::$fixed = false;
Mobo_Core_Storage_Bridge::$bad = 'ALL';
$r = null;
for ( $k = 0; $k < 200; $k++ ) {
	$age( 700 );
	$r = $B::process_batch( 50 );
	if ( 'blocked-systemic' === $r['status'] ) { break; }
}
t_same( 'blocked-systemic', $r['status'], 'review: when every row fails, the backfill stops as blocked-systemic (non-completed: the migration does not stamp)' );
$qc = $B::quarantined_count();
t_check( $qc <= 10, sprintf( '...after at most max(10, 1 %%) quarantined rows (%d), not the whole catalog', $qc ) );
t_check( isset( $GLOBALS['problems']['storage_backfill_systemic|backfill_systemic'] ) && 1 === count( array_filter( array_keys( $GLOBALS['problems'] ), static function ( $k ) { return 0 === strpos( $k, 'storage_backfill_systemic' ); } ) ), '...one systemic problem record (not one per row)' );
$h = $B::health();
t_check( 1 === $h['blocked'] && 1 === $h['systemic'] && $h['nextRetryAt'] > time() && $qc === $h['quarantined'], 'health / kick: blocked=1, systemic=1, next retry, quarantined count' );
$calls = count( Mobo_Core_Storage_Bridge::$calls );
$r = $B::process_batch( 50 );
t_check( 'retry-wait' === $r['status'] && $calls === count( Mobo_Core_Storage_Bridge::$calls ), '...retried with backoff, not on every kick' );
$age( 700 );
$B::process_batch( 50 );
t_same( $qc, $B::quarantined_count(), '...while blocked, no further row is quarantined and nothing is evicted' );
/* The cause is fixed: the backfill resumes and completes; the problem resolves. */
Mobo_Core_Storage_Bridge::$fixed = true;
$age( 700 );
$r = $B::process_batch( 50 );
t_check( 'completed-gaps' === $r['status'] && in_array( 'storage_backfill_systemic|backfill_systemic', $GLOBALS['resolved'], true ), 'cause fixed: the backfill resumes, finishes (completed-gaps while rows are still quarantined), the systemic problem resolves' );
for ( $k = 0; $k < 10 && $B::quarantined_count() > 0; $k++ ) {
	update_option( Mobo_Core_Storage_Backfill::QUARANTINE_RETRY_AT_OPTION, 0 );
	$B::retry_quarantined( 3 );
}
t_check( 0 === $B::quarantined_count() && 'completed' === $B::get_status()['status'], '...the bounded repair path drains the quarantine and the status becomes completed' );
Mobo_Core_Storage_Bridge::$bad = 'ahf595839-s8';

/* One option per row: concurrent quarantine/retry cannot overwrite each other. */
$src = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-storage-backfill.php' );
t_check( false === strpos( $src, 'update_option( self::QUARANTINE_OPTION' ) && false === strpos( $src, 'QUARANTINE_CAP' ) && false !== strpos( $src, "add_option( \$name, \$entry, '', false );" ), 'review: one option per quarantined row (no shared array write, no eviction cap)' );
/* The 10.34.78 single-array store is migrated. */
update_option( Mobo_Core_Storage_Backfill::QUARANTINE_OPTION, array( 777 => array( 'mapId' => 777, 'guid' => 'old', 'postId' => 1, 'objectType' => 'product', 'connectionId' => 1 ) ) );
t_check( 1 === $B::quarantined_count() && false === get_option( Mobo_Core_Storage_Backfill::QUARANTINE_OPTION, false ) && isset( $B::quarantined()[777] ), 'a 10.34.78 array-store entry is migrated to its own option (nothing lost)' );
delete_option( 'mobo_core_sbq_1_777' );

echo "\n[5] review of the breaker: independent bad rows never block; real systemic failures do\n";
$reset_all = static function () use ( $link ) {
	$link->query( 'TRUNCATE wp_mobo_product_map' ); $link->query( 'TRUNCATE wp_posts' ); $link->query( 'TRUNCATE wp_mobo_migrations' );
	$link->query( 'DELETE FROM wp_options' );
	$GLOBALS['problems'] = array(); $GLOBALS['resolved'] = array();
	Mobo_Core_Storage_Bridge::$fixed = false; Mobo_Core_Storage_Bridge::$bad = 'none'; Mobo_Core_Storage_Bridge::$bad_set = array();
};
$seed = static function ( $n ) use ( $link ) {
	for ( $i = 1; $i <= $n; $i++ ) {
		$link->query( sprintf( "INSERT INTO wp_mobo_product_map (id, connection_id, remote_guid, wp_post_id, object_type) VALUES (%d, 1, 'p-%d', %d, 'product')", 10000 + $i, $i, 20000 + $i ) );
		$link->query( sprintf( "INSERT INTO wp_posts VALUES (%d, 'product', 'publish')", 20000 + $i ) );
	}
};
$drive = static function ( $limit, $max = 400 ) use ( $B, $age ) {
	$r = null;
	for ( $k = 0; $k < $max; $k++ ) {
		$age( 700 );
		$r = $B::process_batch( $limit );
		if ( in_array( $r['status'], array( 'completed', 'completed-gaps', 'blocked-systemic' ), true ) ) { break; }
	}
	return $r;
};
/* 12 independent bad rows, spaced 20 apart, batch 100, a 300-row store (1 % = 3 -> limit 10). */
$reset_all(); $seed( 300 );
for ( $i = 1; $i <= 12; $i++ ) { Mobo_Core_Storage_Bridge::$bad_set[ 'p-' . ( 10 + ( $i - 1 ) * 20 ) ] = true; }
$r = $drive( 100 );
t_check( 'completed-gaps' === $r['status'] && 12 === $B::quarantined_count(), sprintf( 'HIGH: 12 bad rows spaced 20 apart (batch 100, 300 rows) -> completes with 12 quarantined (status %s, %d quarantined)', $r['status'], $B::quarantined_count() ) );
t_check( ! isset( $GLOBALS['problems']['storage_backfill_systemic|backfill_systemic'] ), '...no "systemic" problem is recorded for independent bad products' );
t_same( 0, absint( get_option( Mobo_Core_Storage_Backfill::CONSECUTIVE_OPTION, 0 ) ), '...the streak was reset by the good rows in between (inside the loop)' );
/* 11 bad rows in a row on a small store: the probes (next rows mirror) prove it is not systemic. */
$reset_all(); $seed( 60 );
for ( $i = 1; $i <= 11; $i++ ) { Mobo_Core_Storage_Bridge::$bad_set[ 'p-' . ( 5 + $i ) ] = true; }
$r = $drive( 100 );
t_check( 'completed-gaps' === $r['status'] && 11 === $B::quarantined_count() && ! isset( $GLOBALS['problems']['storage_backfill_systemic|backfill_systemic'] ), '11 consecutive bad rows on a small store: the next rows mirror on probe -> not systemic, all 11 quarantined, the migration completes' );
/* Every row fails: a real systemic failure blocks. */
$reset_all(); $seed( 40 );
Mobo_Core_Storage_Bridge::$bad = 'ALL';
$r = $drive( 100 );
t_check( 'blocked-systemic' === $r['status'] && $B::quarantined_count() <= 10 && isset( $GLOBALS['problems']['storage_backfill_systemic|backfill_systemic'] ), sprintf( 'every row fails (probes too) -> blocked-systemic after %d quarantined, one systemic problem', $B::quarantined_count() ) );
$h = $B::health();
t_check( 1 === $h['systemic'] && 1 === $h['blocked'] && $h['cursor'] > 0, 'health: systemic=1, blocked=1, cursor reported' );
/* The cause is fixed: recovery resolves the problem even though the batch then returns early. */
Mobo_Core_Storage_Bridge::$fixed = true;
Mobo_Core_Storage_Bridge::$bad = 'none';
Mobo_Core_Storage_Bridge::$bad_set = array( 'p-35' => true ); // a later independent bad row -> the batch ends early in "retry"
$GLOBALS['resolved'] = array();
$age( 700 );
Mobo_Core_Storage_Bridge::$fixed = false; Mobo_Core_Storage_Bridge::$bad = 'none';
$r = $B::process_batch( 100 );
t_check( 'retry' === $r['status'] && in_array( 'storage_backfill_systemic|backfill_systemic', $GLOBALS['resolved'], true ) && false === get_option( Mobo_Core_Storage_Backfill::SYSTEMIC_OPEN_OPTION, false ), 'MED: recovery in a batch that then returns early ("retry" on a later row) still resolves the systemic problem' );
Mobo_Core_Storage_Bridge::$bad_set = array();
$r = $drive( 100 );
t_check( in_array( $r['status'], array( 'completed', 'completed-gaps' ), true ), '...and the backfill completes once the cause is fixed' );

/* Per-Connection counts. */
add_option( 'mobo_core_sbq_2_555', array( 'mapId' => 555, 'connectionId' => 2 ) );
$before = $B::quarantined_count();
Mobo_Core_Connection_Context::$id = 2;
$other = $B::quarantined_count();
Mobo_Core_Connection_Context::$id = 1;
t_check( 1 === $other && ! isset( $B::quarantined()[555] ), sprintf( 'LOW: counts and lists are per Connection (Connection 1: %d, Connection 2: %d)', $before, $other ) );
delete_option( 'mobo_core_sbq_2_555' );

/* Real merge + conditional UPDATE. */
$reset_all(); $seed( 3 );
Mobo_Core_Storage_Bridge::$bad_set = array( 'p-2' => true );
$drive( 100 );
$name = 'mobo_core_sbq_1_10002';
$first = get_option( $name );
$link->query( "UPDATE wp_mobo_migrations SET status='retry', cursor_bigint=10001, attempt_count=4" );
$st = get_option( $name ); $st['retries'] = 3; $st['at'] = 1000; update_option( $name, $st );
$age( 700 );
$B::process_batch( 100 ); // quarantined again
$again = get_option( $name );
t_check( 3 === absint( $again['retries'] ) && 1000 === absint( $again['at'] ) && absint( $again['lastAt'] ?? 0 ) > 0, 'LOW: a second quarantine of the same row merges (keeps first time and retries, adds lastAt)' );
$src5 = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-storage-backfill.php' );
t_check( false !== strpos( $src5, '"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s"' ) && false === strpos( substr( $src5, strpos( $src5, 'public static function retry_quarantined(' ) ), 'update_option( $name, $entry' ), 'LOW: the retry failure path is a conditional UPDATE (a row resolved in parallel is never re-added)' );
/* Conditional update in action: the entry vanished between list and failure -> not re-added. */
update_option( Mobo_Core_Storage_Backfill::QUARANTINE_RETRY_AT_OPTION, 0 );
Mobo_Core_Storage_Bridge::$bad_set = array( 'p-2' => true );
$GLOBALS['wpdb_hook_delete'] = $name;
$o = $B::retry_quarantined( 3 );
t_check( 1 === $o['tried'] && false !== get_option( $name, false ), '...a still-failing row stays quarantined with one more retry' );

echo "\n" . $GLOBALS['checks'] . ' checks, ' . $GLOBALS['fails'] . ' failure(s) on PHP ' . PHP_VERSION . "\n";
exit( $GLOBALS['fails'] > 0 ? 1 : 0 );
