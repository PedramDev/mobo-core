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
 *
 *  [1] the unguarded reassignment fails on a seeded duplicate (repro);
 *  [2] conflict resolution + chunked reassignment complete: same-object
 *      duplicates drop the legacy row, different-object duplicates keep the
 *      legacy row, drop the runtime row and record a problem; tables without a
 *      Woo object column and prefix-indexed keys are handled;
 *  [3] product map writers refuse while ownership is pending.
 *
 * Run: php tests-dev/ownership-conflict-db-test.php   (PHP 7.4 and 8.x)
 */

require __DIR__ . '/pricing-test-stubs.php';
if ( ! defined( 'MOBO_CORE_VERSION' ) ) { define( 'MOBO_CORE_VERSION', '10.34.99' ); }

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
	private function run( $q ) { $r = $this->l->query( $q ); $this->last_error = $r ? '' : (string) $this->l->error; return $r; }
	public function query( $q ) { $r = $this->run( $q ); if ( false === $r ) { return false; } return true === $r ? $this->l->affected_rows : $r->num_rows; }
	public function get_results( $q, $o = null ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return $r ? array() : null; } $out = array(); while ( $row = $r->fetch_assoc() ) { $out[] = $row; } return $out; }
	public function get_col( $q ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return array(); } $out = array(); while ( $row = $r->fetch_row() ) { $out[] = $row[0]; } return $out; }
	public function get_var( $q ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return null; } $row = $r->fetch_row(); return $row ? $row[0] : null; }
}
$db = new Mysqli_WPDB( $link );
$GLOBALS['wpdb'] = $db;

require_once $t_inc . 'class-mobo-core-migration.php';
$resolve = new ReflectionMethod( 'Mobo_Core_Migration', 'resolve_ownership_conflicts' ); $resolve->setAccessible( true );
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
$ok = $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 );
t_check( false === $ok && false !== strpos( (string) get_option( 'mobo_core_103414_connection_ownership_error' ), 'Could not assign legacy rows in wp_mobo_product_map' ), 'UPDATE ... SET connection_id=1 WHERE connection_id=0 fails ("Could not assign legacy rows") - the live blocker' );

echo "\n[2] conflict-safe reassignment completes\n";
seed_map( $link );
t_reset(); $GLOBALS['wpdb'] = $db;
$r1 = $resolve->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 );
$r2 = $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 );
t_check( true === $r1 && true === $r2, 'conflicts resolved, then every legacy row reassigned (no error)' );
t_same( '0', (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_product_map WHERE connection_id = 0' ), 'no unowned row is left' );
t_same( '141', (string) $db->get_var( 'SELECT COUNT(*) FROM wp_mobo_product_map' ), 'exactly one row per object: 140 legacy objects + the new Default row' );
t_same( '1005', (string) $db->get_var( "SELECT wp_post_id FROM wp_mobo_product_map WHERE remote_guid = 'guid-5' AND object_type = 'product'" ), 'different Woo object: the legacy row (post 1005) is kept, the runtime row (post 9005) dropped' );
t_same( 'r61', (string) $db->get_var( "SELECT last_hash FROM wp_mobo_product_map WHERE remote_guid = 'guid-61'" ), 'same Woo object: the runtime row (newer) stays, the legacy duplicate is dropped' );
t_same( '7000', (string) $db->get_var( "SELECT wp_post_id FROM wp_mobo_product_map WHERE remote_guid = 'guid-new'" ), 'an unrelated Default row is untouched' );
$conf = get_option( 'mobo_core_103414_ownership_conflicts', array() );
t_check( 1 === count( $conf ) && 1005 === $conf[0]['legacyObject'] && 9005 === $conf[0]['droppedObject'] && 'remote_object' === $conf[0]['key'], 'the dropped runtime row is recorded once (ids only, no customer data) + a problem report' );
t_same( '', (string) get_option( 'mobo_core_103414_connection_ownership_error', '' ), 'no ownership error recorded' );
$r3 = $resolve->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 );
t_check( true === $r3 && 1 === count( get_option( 'mobo_core_103414_ownership_conflicts', array() ) ), 'a second pass is a no-op (idempotent)' );

/* Long GUIDs collide on the 140-character prefix only. */
$link->query( 'TRUNCATE wp_mobo_product_map' );
$long = str_repeat( 'a', 150 );
$link->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,created_at,updated_at) VALUES (0,'{$long}-x',501,'variation',NOW(),NOW()),(1,'{$long}-y',501,'variation',NOW(),NOW())" );
t_check( true === $resolve->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 ) && true === $assign->invoke( null, '`wp_mobo_product_map`', 'wp_mobo_product_map', 1 ), 'prefix-indexed key (remote_guid(140)): a prefix collision is detected the way the index sees it' );

/* A table without a Woo object column (state): the legacy duplicate goes. */
$link->query( $state_ddl );
$link->query( "INSERT INTO wp_mobo_state (connection_id,state_key,state_value) VALUES (0,'mobo_core_reprice_state','legacy'),(1,'mobo_core_reprice_state','runtime'),(0,'other_key','keep')" );
t_check( true === $resolve->invoke( null, '`wp_mobo_state`', 'wp_mobo_state', 1 ) && true === $assign->invoke( null, '`wp_mobo_state`', 'wp_mobo_state', 1 ), 'state-like table: resolved and reassigned' );
t_same( 'runtime|keep', implode( '|', $db->get_col( 'SELECT state_value FROM wp_mobo_state WHERE connection_id = 1 ORDER BY state_key' ) ), '...the Default row wins for the same key; other legacy rows are reassigned' );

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
t_check( strpos( $own, 'self::resolve_ownership_conflicts( $quoted, (string) $table, $default_id )' ) < strpos( $own, 'self::assign_unowned_rows_chunked( $quoted, (string) $table, $default_id )' ), 'ownership migration resolves conflicts before every table reassignment' );
$fd = substr( $mg, strpos( $mg, 'private static function migrate_103412_connection_foundation()' ), 2500 );
t_check( false !== strpos( $fd, 'self::resolve_ownership_conflicts( $quoted_events,' ), '...and so does the webhook-event reassignment (103412)' );
$pm = file_get_contents( $t_inc . 'class-mobo-core-product-map.php' );
t_same( 4, substr_count( $pm, '! self::writes_allowed()' ), 'all four product map writers are guarded (upsert, snapshot restore, legacy seed batch, legacy seed row)' );

t_done();
