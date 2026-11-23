<?php
/**
 * Release blocker (live repro on 10.33.67 restores): runtime code wrote
 * Connection rows into wp_mobo_product_map while the Connection ownership
 * migration was pending; the reassignment UPDATE then failed for good with
 * "Duplicate entry '1-<guid>-variation' for key remote_object".
 *
 * Runs against a REAL MySQL/MariaDB scratch database (own copy, created and
 * dropped by this test). Skipped (exit 0) when no test database is configured:
 *   MOBO_TEST_MYSQL_HOST, MOBO_TEST_MYSQL_PORT, MOBO_TEST_MYSQL_USER, MOBO_TEST_MYSQL_PASS
 * (variables and a run recipe: tests-dev/README-db-tests.md)
 *
 *  [1] the plain reassignment fails on a seeded duplicate (repro);
 *  [2] the chunked reassignment resolves collisions itself (only on 1062):
 *      same object -> legacy duplicate dropped; different objects -> the live
 *      Woo object with the same GUID wins, a real id beats an unknown one, a tie
 *      keeps the legacy row; variants compare the variation id; a secondary key
 *      (simple_variant_guid) clears the value instead of deleting a row;
 *      prefix keys and tables without a Woo object column;
 *  [3] product map writers refuse while ownership is pending;
 *  [4] 100k-row table after a partial assignment, under a time budget (the old
 *      prefix join was quadratic).
 *
 * Run: php tests-dev/ownership-conflict-db-test.php   (PHP 7.4 and 8.x)
 */

require __DIR__ . '/pricing-test-stubs.php';
if ( ! defined( 'MOBO_CORE_VERSION' ) ) { define( 'MOBO_CORE_VERSION', '10.34.99' ); }

require_once __DIR__ . '/db-test-env.php'; // Env vars, or tests-dev/.db-test.env (git-ignored).
$host = getenv( 'MOBO_TEST_MYSQL_HOST' );
$pass = getenv( 'MOBO_TEST_MYSQL_PASS' );
if ( false === $host || false === $pass || ! class_exists( 'mysqli' ) ) {
	echo "skipped: no test database configured (MOBO_TEST_MYSQL_*)\n";
	exit( 0 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$port = (int) ( getenv( 'MOBO_TEST_MYSQL_PORT' ) ?: 3306 );
$user = (string) ( getenv( 'MOBO_TEST_MYSQL_USER' ) ?: 'root' );
$link = new mysqli( $host, $user, $pass, '', $port );
if ( $link->connect_error ) {
	echo "skipped: test database unreachable\n";
	exit( 0 );
}
$link->set_charset( 'utf8mb4' );
$dbname = 'mobo_ownership_conflict_test_' . getmypid();
$link->query( "CREATE DATABASE `{$dbname}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" );
$link->select_db( $dbname );
register_shutdown_function( static function () use ( $link, $dbname ) { $link->query( "DROP DATABASE IF EXISTS `{$dbname}`" ); } );

/** Minimal $wpdb over mysqli (only what the migration helpers use). */
final class Mysqli_WPDB {
	public $prefix = 'wp_'; public $options = 'wp_options'; public $posts = 'wp_posts'; public $postmeta = 'wp_postmeta';
	public $last_error = ''; private $l;
	public function __construct( $l ) { $this->l = $l; }
	public function prepare( $q, ...$a ) {
		if ( 1 === count( $a ) && is_array( $a[0] ) ) { $a = $a[0]; }
		$i = 0; $l = $this->l;
		return preg_replace_callback( '/%[dsf]/', static function ( $m ) use ( &$i, $a, $l ) {
			$v = $a[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? (string) (float) $v : "'" . $l->real_escape_string( (string) $v ) . "'" );
		}, $q );
	}
	public function esc_like( $t ) { return addcslashes( $t, '_%\\' ); }
	public $suppress = false; public $printed = array(); public $post_lookups = 0;
	public function suppress_errors( $s = true ) { $p = $this->suppress; $this->suppress = (bool) $s; return $p; }
	private function run( $q ) {
		if ( false !== strpos( $q, 'FROM wp_posts p WHERE p.ID' ) ) { $this->post_lookups++; }
		$r = $this->l->query( $q ); $this->last_error = $r ? '' : (string) $this->l->error;
		if ( ! $r && ! $this->suppress ) { $this->printed[] = $this->last_error; } // wpdb::print_error()
		return $r;
	}
	public function get_row( $q, $o = null ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return null; } $row = $r->fetch_assoc(); return $row ? $row : null; }
	public function query( $q ) { $r = $this->run( $q ); if ( false === $r ) { return false; } return true === $r ? $this->l->affected_rows : $r->num_rows; }
	public function get_results( $q, $o = null ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return $r ? array() : null; } $out = array(); while ( $row = $r->fetch_assoc() ) { $out[] = $row; } return $out; }
	public function get_col( $q ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return array(); } $out = array(); while ( $row = $r->fetch_row() ) { $out[] = $row[0]; } return $out; }
	public function get_var( $q ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return null; } $row = $r->fetch_row(); return $row ? $row[0] : null; }
}
$db = new Mysqli_WPDB( $link );
$GLOBALS['wpdb'] = $db;

if ( ! function_exists( 'get_post_status' ) ) {
	function get_post_status( $id ) { $p = get_post( $id ); return $p ? ( isset( $p->post_status ) ? $p->post_status : 'publish' ) : false; }
}
$link->query( 'CREATE TABLE wp_posts (ID bigint(20) unsigned NOT NULL, post_type varchar(20) NOT NULL, post_status varchar(20) NOT NULL, PRIMARY KEY (ID))' );
$link->query( 'CREATE TABLE wp_postmeta (meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, post_id bigint(20) unsigned NOT NULL, meta_key varchar(255) NULL, meta_value longtext NULL, PRIMARY KEY (meta_id), KEY post_id (post_id), KEY meta_key (meta_key(191)))' );
/** A Woo post the conflict scoring reads with one direct query. */
function t_post( $id, $type, $guid_key = '', $guid = '', $status = 'publish' ) {
	$l = $GLOBALS['link']; $id = (int) $id;
	$l->query( "DELETE FROM wp_posts WHERE ID = {$id}" );
	$l->query( "DELETE FROM wp_postmeta WHERE post_id = {$id}" );
	$l->query( "INSERT INTO wp_posts (ID, post_type, post_status) VALUES ({$id}, '" . $l->real_escape_string( $type ) . "', '" . $l->real_escape_string( $status ) . "')" );
	if ( '' !== $guid_key ) { $l->query( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES ({$id}, '" . $l->real_escape_string( $guid_key ) . "', '" . $l->real_escape_string( $guid ) . "')" ); }
}
/** Request deadline / memory stand-in: has_time() turns false after $calls checks. */
final class Mobo_Core_Request_Deadline {
	public static $calls = -1; public static $pressure = false;
	public static function has_time( $s = 0 ) { if ( self::$calls < 0 ) { return true; } return self::$calls-- > 0; }
	public static function memory_pressure( $r = 0.75 ) { return self::$pressure; }
}
require_once $t_inc . 'class-mobo-core-migration.php';
$assign  = new ReflectionMethod( 'Mobo_Core_Migration', 'assign_unowned_rows_chunked' ); $assign->setAccessible( true );

$map_ddl = "CREATE TABLE wp_mobo_product_map (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	connection_id bigint(20) unsigned NOT NULL DEFAULT 0,
	remote_guid varchar(191) NOT NULL,
	wp_post_id bigint(20) unsigned NOT NULL,
	object_type varchar(20) NOT NULL,
	parent_remote_guid varchar(191) NOT NULL DEFAULT '',
	last_hash varchar(64) NOT NULL DEFAULT '',
	sync_incomplete tinyint(1) NOT NULL DEFAULT 0,
	created_at datetime NOT NULL,
	updated_at datetime NOT NULL,
	PRIMARY KEY (id),
	UNIQUE KEY remote_object (connection_id, remote_guid(140), object_type),
	KEY wp_post_id (wp_post_id)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$state_ddl = "CREATE TABLE wp_mobo_state (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	connection_id bigint(20) unsigned NOT NULL DEFAULT 0,
	state_key varchar(191) NOT NULL,
	state_value longtext NULL,
	PRIMARY KEY (id),
	UNIQUE KEY state_key (connection_id, state_key(180))
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

function seed_map( $link ) {
	$link->query( 'DROP TABLE IF EXISTS wp_mobo_product_map' );
	$link->query( $GLOBALS['map_ddl'] );
	$now = "'2026-11-22 00:00:00'";
	$rows = array();
	for ( $i = 1; $i <= 140; $i++ ) { // 140 legacy rows (60 products, 80 variations), connection_id = 0
		$type = $i <= 60 ? 'product' : 'variation';
		$rows[] = "(0,'guid-{$i}'," . ( 1000 + $i ) . ",'{$type}',''," . "'h{$i}',0,{$now},{$now})";
	}
	/* Runtime rows written during the upgrade window (connection_id = 1). */
	for ( $i = 61; $i <= 140; $i++ ) { $rows[] = "(1,'guid-{$i}'," . ( 1000 + $i ) . ",'variation','','r{$i}',0,{$now},{$now})"; } // same Woo object
	$rows[] = "(1,'guid-5',9005,'product','','r5',0,{$now},{$now})";   // different Woo object
	$rows[] = "(1,'guid-new',7000,'product','','rn',0,{$now},{$now})"; // a genuinely new Default row
	$link->query( 'INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,parent_remote_guid,last_hash,sync_incomplete,created_at,updated_at) VALUES ' . implode( ',', $rows ) );
}

echo "[1] repro: the plain reassignment fails on a runtime duplicate\n";
seed_map( $link );
t_reset(); $GLOBALS['wpdb'] = $db;
$plain = $db->query( 'UPDATE wp_mobo_product_map SET connection_id = 1 WHERE connection_id = 0 LIMIT 2000' );
t_check( false === $plain && false !== stripos( $db->last_error, 'Duplicate entry' ), 'UPDATE ... SET connection_id=1 WHERE connection_id=0 fails with a duplicate key - the live blocker' );

echo "\n[2] the chunked reassignment resolves collisions itself\n";
seed_map( $link );
t_reset(); $GLOBALS['wpdb'] = $db;
t_post( 1005, 'product', 'product_guid', 'guid-5' );   // legacy guid-5 -> live product with the same GUID
$ok = $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 );
t_check( true === $ok, 'assignment completes (collisions resolved on the 1062 of each chunk)' );
t_same( '0', (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_product_map WHERE connection_id = 0' ), 'no unowned row is left' );
t_same( '141', (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_product_map' ), 'exactly one row per object: 140 legacy objects + the new Default row' );
t_same( '1005', (string) $db->get_var( "SELECT wp_post_id FROM wp_mobo_product_map WHERE remote_guid = 'guid-5' AND object_type = 'product'" ), 'different objects: the live product with the same GUID (1005) wins over a missing post (9005)' );
t_same( 'r61', (string) $db->get_var( "SELECT last_hash FROM wp_mobo_product_map WHERE remote_guid = 'guid-61'" ), 'same object: the legacy duplicate is dropped, the Default row stays' );
t_same( '7000', (string) $db->get_var( "SELECT wp_post_id FROM wp_mobo_product_map WHERE remote_guid = 'guid-new'" ), 'an unrelated Default row is untouched' );
$conf = get_option( 'mobo_core_103414_ownership_conflicts', array() );
t_check( 1 === count( $conf ) && 'default-deleted' === $conf[0]['outcome'] && 1005 === $conf[0]['legacyObject'] && 9005 === $conf[0]['defaultObject'], 'only the differing pair is recorded (ids only) + a problem report' );
t_same( '', (string) get_option( 'mobo_core_103414_connection_ownership_error', '' ), 'no ownership error recorded' );

/* The runtime row is the correct one: the legacy post is trashed. */
seed_map( $link );
t_reset(); $GLOBALS['wpdb'] = $db;
t_post( 1005, 'product', 'product_guid', 'guid-5', 'trash' );
t_post( 9005, 'product', 'product_guid', 'guid-5' );
t_check( true === $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 ) && '9005' === (string) $db->get_var( "SELECT wp_post_id FROM wp_mobo_product_map WHERE remote_guid = 'guid-5' AND object_type = 'product'" ), 'review: legacy points at a trashed post, the runtime row at the live product -> the runtime row is kept' );
seed_map( $link );
t_reset(); $GLOBALS['wpdb'] = $db;
t_post( 1005, 'product', 'product_guid', 'other-guid' );
t_post( 9005, 'product', 'product_guid', 'guid-5' );
t_check( true === $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 ) && '9005' === (string) $db->get_var( "SELECT wp_post_id FROM wp_mobo_product_map WHERE remote_guid = 'guid-5' AND object_type = 'product'" ), '...legacy post carries another GUID -> the runtime row (matching GUID) is kept' );

/* Long GUIDs collide on the 140-character prefix only (anchored LIKE probe). */
$link->query( 'TRUNCATE wp_mobo_product_map' );
$long = str_repeat( 'a', 150 );
$link->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,created_at,updated_at) VALUES (0,'{$long}-x',501,'variation',NOW(),NOW()),(1,'{$long}-y',501,'variation',NOW(),NOW())" );
t_check( true === $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 ) && '1' === (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_product_map' ), 'prefix-indexed key (remote_guid(140)): a prefix-only collision is found and resolved' );

/* Table without a Woo object column (state): the legacy duplicate goes. */
$link->query( $state_ddl );
$link->query( "INSERT INTO wp_mobo_state (connection_id,state_key,state_value) VALUES (0,'mobo_core_reprice_state','legacy'),(1,'mobo_core_reprice_state','runtime'),(0,'other_key','keep')" );
t_check( true === $assign->invoke( null, '`wp_mobo_state`', 'wp_mobo_state', 1 ), 'state-like table: resolved and reassigned' );
t_same( 'runtime|keep', implode( '|', $db->get_col( 'SELECT state_value FROM wp_mobo_state WHERE connection_id = 1 ORDER BY state_key' ) ), '...the Default row wins for the same key; other legacy rows are reassigned' );

/* Storage products: NULL Woo id = unknown; secondary key simple_variant_guid. */
$link->query( "CREATE TABLE wp_mobo_products (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	connection_id bigint(20) unsigned NOT NULL DEFAULT 0,
	product_guid varchar(191) NOT NULL,
	woo_product_id bigint(20) unsigned NULL DEFAULT NULL,
	simple_variant_guid varchar(191) NULL DEFAULT NULL,
	PRIMARY KEY (id),
	UNIQUE KEY product_guid (connection_id,product_guid(180)),
	UNIQUE KEY woo_product_id (woo_product_id),
	UNIQUE KEY simple_variant_guid (connection_id,simple_variant_guid(180))
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci" );
t_reset(); $GLOBALS['wpdb'] = $db;
t_post( 301, 'product', 'product_guid', 'p-null' );
t_post( 401, 'product', 'product_guid', 'p-a' );
t_post( 402, 'product', 'product_guid', 'p-b' );
$link->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,simple_variant_guid) VALUES
	(0,'p-null',NULL,NULL),(1,'p-null',301,NULL),
	(0,'p-a',401,'sv-1'),(1,'p-b',402,'sv-1')" );
t_check( true === $assign->invoke( null, '`wp_mobo_products`', 'wp_mobo_products', 1 ), 'storage products: assignment completes' );
t_same( '301', (string) $db->get_var( "SELECT woo_product_id FROM wp_mobo_products WHERE product_guid = 'p-null'" ), 'review: a NULL Woo id is unknown -> the row with the real id (301) wins' );
t_same( '2', (string) $db->get_var( "SELECT COUNT(*) FROM wp_mobo_products WHERE product_guid IN ('p-a','p-b')" ), 'review: a simple_variant_guid collision deletes no product row' );
t_same( '1', (string) $db->get_var( "SELECT COUNT(*) FROM wp_mobo_products WHERE simple_variant_guid = 'sv-1'" ), '...the duplicate secondary value is cleared on one row (recorded)' );
$conf = get_option( 'mobo_core_103414_ownership_conflicts', array() );
$outs = array_map( static function ( $e ) { return $e['outcome']; }, $conf );
t_check( in_array( 'secondary-cleared:legacy', $outs, true ) || in_array( 'secondary-cleared:default', $outs, true ), '...recorded as secondary-cleared' );

/* Storage variants: identity is the VARIATION id (not the parent product id). */
$link->query( "CREATE TABLE wp_mobo_variants (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	connection_id bigint(20) unsigned NOT NULL DEFAULT 0,
	variant_guid varchar(191) NOT NULL,
	product_guid varchar(191) NOT NULL,
	woo_variation_id bigint(20) unsigned NULL DEFAULT NULL,
	woo_product_id bigint(20) unsigned NULL DEFAULT NULL,
	PRIMARY KEY (id),
	UNIQUE KEY variant_guid (connection_id,variant_guid(180)),
	UNIQUE KEY woo_variation_id (woo_variation_id)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci" );
t_reset(); $GLOBALS['wpdb'] = $db;
t_post( 601, 'product_variation', 'variant_guid', 'v-1' );
t_post( 602, 'product_variation', 'variant_guid', 'v-1' );
$link->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id) VALUES (0,'v-1','p',601,500),(1,'v-1','p',602,500)" );
t_check( true === $assign->invoke( null, '`wp_mobo_variants`', 'wp_mobo_variants', 1 ) && 1 === count( get_option( 'mobo_core_103414_ownership_conflicts', array() ) ), 'review: same parent (500) but different variations (601/602) is a differing pair, not "the same object"' );

$mg = file_get_contents( $t_inc . 'class-mobo-core-migration.php' );
$as = substr( $mg, strpos( $mg, 'private static function assign_unowned_rows_chunked(' ), 2600 );
t_check( false !== strpos( $as, "if ( ++\$rounds > 5 ) {" ) && false !== strpos( $as, "continue in the next request (chunked)." ), 'review: the resolve-round cap returns false and continues in the next request (no misleading "query failed")' );
t_check( false === strpos( $mg, 'LEFT(d.' ) && false === strpos( $mg, 'function resolve_ownership_conflicts' ), 'no prefix join and no full-table conflict scan remain' );

echo "\n[3] product map writers refuse while ownership is pending\n";
require_once $t_inc . 'class-mobo-core-product-map.php';
t_reset(); $GLOBALS['wpdb'] = $db;
update_option( 'mobo_core_db_version', '10.33.67' );
t_check( false === Mobo_Core_Migration::connection_scoped_writes_allowed() && false === Mobo_Core_Product_Map::writes_allowed(), 'upgrade from 10.33.67, ownership not proven: map writes refused' );
$map = new Mobo_Core_Product_Map();
t_check( false === $map->upsert_product( 'guid-z', 1234 ), '...upsert refused (sync/webhook/Repair retry later)' );
$seed = $map->seed_from_legacy_meta( 100 );
t_check( ! empty( $seed['stalled'] ) || ( 0 === $seed['products'] && 0 === $seed['variations'] ), '...legacy seeding writes nothing (stalled, not "completed")' );
t_check( false === get_option( 'mobo_core_product_map_seed_completed_at', false ), '...and is never marked completed' );
update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
t_check( true === Mobo_Core_Product_Map::writes_allowed(), 'migration completed for this build: map writes allowed' );
$mg = file_get_contents( $t_inc . 'class-mobo-core-migration.php' );
$own = substr( $mg, strpos( $mg, 'private static function migrate_103414_connection_ownership()' ), 9000 );
t_check( false !== strpos( $own, 'self::assign_unowned_rows_chunked( $quoted, (string) $table, $default_id )' ) && false === strpos( $own, 'resolve_ownership_conflicts' ), 'ownership migration: every table goes through the self-resolving chunked assignment (no pre-scan)' );
$fd = substr( $mg, strpos( $mg, 'private static function migrate_103412_connection_foundation()' ), 2500 );
t_check( false !== strpos( $fd, 'self::assign_unowned_rows_chunked( $quoted_events,' ), '...and so does the webhook-event reassignment (103412)' );
$pm = file_get_contents( $t_inc . 'class-mobo-core-product-map.php' );
t_same( 4, substr_count( $pm, '! self::writes_allowed()' ), 'all four product map writers are guarded (upsert, snapshot restore, legacy seed batch, legacy seed row)' );

echo "\n[4] 100k-row table after a partial assignment, under a time budget\n";
t_reset(); $GLOBALS['wpdb'] = $db;
$link->query( 'DROP TABLE IF EXISTS wp_mobo_product_map' );
$link->query( $map_ddl );
$t0 = microtime( true );
$seq = $link->query( 'SELECT 1 FROM seq_1_to_2' );
if ( $seq ) {
	$link->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,last_hash,created_at,updated_at)
		SELECT IF(seq <= 40000, 1, 0), CONCAT('big-guid-', seq), 100000 + seq, IF(seq % 3 = 0, 'variation', 'product'), '', NOW(), NOW() FROM seq_1_to_100000" );
} else {
	for ( $b = 0; $b < 100; $b++ ) {
		$vals = array();
		for ( $i = 1; $i <= 1000; $i++ ) { $n = $b * 1000 + $i; $vals[] = '(' . ( $n <= 40000 ? 1 : 0 ) . ",'big-guid-{$n}'," . ( 100000 + $n ) . ",'" . ( 0 === $n % 3 ? 'variation' : 'product' ) . "','',NOW(),NOW())"; }
		$link->query( 'INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,last_hash,created_at,updated_at) VALUES ' . implode( ',', $vals ) );
	}
}
/* 60 runtime rows created during the upgrade window, scattered through the legacy part. */
$dups = array();
for ( $k = 0; $k < 60; $k++ ) { $n = 40001 + $k * 997; $dups[] = "(1,'big-guid-{$n}'," . ( 100000 + $n ) . ",'" . ( 0 === $n % 3 ? 'variation' : 'product' ) . "','rt',NOW(),NOW())"; }
$link->query( 'INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,last_hash,created_at,updated_at) VALUES ' . implode( ',', $dups ) );
$seeded = microtime( true ) - $t0;
t_same( '100060', (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_product_map' ), sprintf( 'seeded 100,000 rows (40,000 already assigned) + 60 runtime duplicates in %.1f s', $seeded ) );
$budget = 25.0; // a shared host request stays below 30 s
$t1 = microtime( true );
$passes = 0; $done = false;
while ( ! $done && $passes < 50 && microtime( true ) - $t1 < $budget ) {
	$passes++;
	$done = $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 );
}
$took = microtime( true ) - $t1;
t_check( $done && $took < $budget, sprintf( 'assignment completed in %.2f s over %d request-sized pass(es) (budget %.0f s)', $took, $passes, $budget ) );
t_same( '0', (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_product_map WHERE connection_id = 0' ), '...no unowned row is left' );
t_same( '100000', (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_product_map' ), '...one row per object (the 60 legacy duplicates of the same posts dropped)' );
t_same( '60', (string) $db->get_var( "SELECT COUNT(*) FROM wp_mobo_product_map WHERE last_hash = 'rt'" ), '...the 60 Default rows written during the window are kept' );

echo "\n[5] review of conflict2: bounded rounds, no printed 1062, prefix boundary, scoring\n";
/* 1062 is expected: never printed as a database error; the previous state is restored. */
seed_map( $link );
t_reset(); $GLOBALS['wpdb'] = $db; $db->printed = array(); $db->suppress = false;
t_check( true === $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 ), 'conflicts resolved' );
t_check( array() === $db->printed && false === $db->suppress, 'the expected duplicate-key error is not printed (suppress_errors around the UPDATE) and the previous error mode is restored' );
/* Only differing pairs are scored. */
$db->post_lookups = 0;
seed_map( $link );
t_reset(); $GLOBALS['wpdb'] = $db;
$assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 );
t_same( 2, $db->post_lookups, '80 same-object pairs cost no post lookup; the one differing pair costs two (one direct query per row)' );
/* Deadline reached inside the pair loop: partial result kept, the rest next request. */
seed_map( $link );
t_reset(); $GLOBALS['wpdb'] = $db;
Mobo_Core_Request_Deadline::$calls = 10;
$partial = $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 );
Mobo_Core_Request_Deadline::$calls = -1;
$left = (int) $db->get_var( "SELECT COUNT(*) FROM wp_mobo_product_map WHERE connection_id = 0 AND remote_guid IN (SELECT remote_guid FROM (SELECT remote_guid FROM wp_mobo_product_map WHERE connection_id = 1) d)" );
t_check( false === $partial && false !== strpos( (string) get_option( 'mobo_core_103414_connection_ownership_error' ), 'continue in the next request' ) && $left > 0 && $left < 81, sprintf( 'deadline inside the pair loop: stops with the partial count (%d conflicts left), "continues in the next request"', $left ) );
t_check( true === $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 ) && '0' === (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_product_map WHERE connection_id = 0' ), '...the next request completes it' );
Mobo_Core_Request_Deadline::$pressure = true;
seed_map( $link );
t_reset(); $GLOBALS['wpdb'] = $db;
t_check( false === $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 ), 'memory pressure inside the pair loop also stops the round (retried next request)' );
Mobo_Core_Request_Deadline::$pressure = false;
/* Exactly the prefix length: 140 (product map) and 180 (storage) characters. */
$link->query( 'TRUNCATE wp_mobo_product_map' );
$p140 = str_repeat( 'b', 140 );
$link->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,created_at,updated_at) VALUES (0,'{$p140}',801,'product',NOW(),NOW()),(1,'{$p140}-longer',801,'product',NOW(),NOW())" );
t_reset(); $GLOBALS['wpdb'] = $db;
t_check( true === $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 ) && '0' === (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_product_map WHERE connection_id = 0' ), 'a legacy GUID of exactly 140 characters colliding with a longer Default GUID is resolved (was: table blocked for good)' );
$link->query( 'TRUNCATE wp_mobo_products' );
$p180 = str_repeat( 'c', 180 );
$link->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id) VALUES (0,'{$p180}',811),(1,'{$p180}-x',812)" );
t_reset(); $GLOBALS['wpdb'] = $db;
t_check( true === $assign->invoke( null, '`wp_mobo_products`', 'wp_mobo_products', 1 ) && '0' === (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_products WHERE connection_id = 0' ), '...and exactly 180 characters on a storage table (product_guid(180))' );
/* A live object carrying ANOTHER GUID ranks below unknown. */
$link->query( 'TRUNCATE wp_mobo_products' );
t_post( 821, 'product', 'product_guid', 'someone-else' );
$link->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id) VALUES (0,'p-other',821),(1,'p-other',NULL)" );
t_reset(); $GLOBALS['wpdb'] = $db;
t_check( true === $assign->invoke( null, '`wp_mobo_products`', 'wp_mobo_products', 1 ) && null === $db->get_var( "SELECT woo_product_id FROM wp_mobo_products WHERE product_guid = 'p-other'" ), 'review: the legacy row points at a live product of ANOTHER GUID (-1) -> the unknown Default row (0) is kept' );
$mg5 = file_get_contents( $t_inc . 'class-mobo-core-migration.php' );
$va  = substr( $mg5, strpos( $mg5, 'private static function ownership_object_validity(' ), 2200 );
t_check( false === strpos( $va, 'get_post_meta(' ) && false !== strpos( $va, 'LIMIT 1) AS guid' ), 'the GUID is read with one direct SELECT ... LIMIT 1 (no full meta load)' );

t_done();
