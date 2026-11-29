<?php
/**
 * The preflight's SQL against a real MySQL/MariaDB server: scratch-table
 * CREATE/ALTER/DROP, GET_LOCK, the Mobo postmeta COUNT and the charset clause.
 *
 * Uses its own scratch database (mobo_preflight_probe_test_<pid>) and drops it
 * on exit; never touches another database. Skips (exit 0) when no server is
 * configured. Configuration as in README-db-tests.md: MOBO_TEST_MYSQL_HOST/PORT/
 * USER/PASS, or MOBO_TEST_DB_ENV_FILE pointing at a .db-test.env file
 * (MOBO_TEST_MYSQL_PASS_FROM=<secrets file>:<VARIABLE>).
 *
 * Run: php tests-dev/probe-10.33.68/db-probe-real-test.php
 */

require __DIR__ . '/bootstrap.php';
mobo_test_load( 'class-mobo-core-upgrade-preflight.php' );

function db_cfg( $key, $env_file_values ) {
	$v = getenv( $key );
	if ( false !== $v && '' !== $v ) { return $v; }
	return isset( $env_file_values[ $key ] ) ? $env_file_values[ $key ] : '';
}
function read_env_file( $path ) {
	$out = array();
	if ( '' === (string) $path || ! is_file( $path ) ) { return $out; }
	foreach ( file( $path, FILE_IGNORE_NEW_LINES ) as $line ) {
		if ( preg_match( '/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $line, $m ) ) { $out[ $m[1] ] = trim( $m[2] ); }
	}
	return $out;
}
$file_values = read_env_file( (string) getenv( 'MOBO_TEST_DB_ENV_FILE' ) );
$host = db_cfg( 'MOBO_TEST_MYSQL_HOST', $file_values );
$port = (int) db_cfg( 'MOBO_TEST_MYSQL_PORT', $file_values );
$user = db_cfg( 'MOBO_TEST_MYSQL_USER', $file_values );
$pass = db_cfg( 'MOBO_TEST_MYSQL_PASS', $file_values );
$from = db_cfg( 'MOBO_TEST_MYSQL_PASS_FROM', $file_values );
if ( '' === $pass && '' !== $from && preg_match( '/^(.*):([A-Z0-9_]+)$/', $from, $m ) ) {
	$secrets = read_env_file( $m[1] );
	$pass    = isset( $secrets[ $m[2] ] ) ? $secrets[ $m[2] ] : '';
}
if ( '' === $host || '' === $user || ! class_exists( 'mysqli' ) ) {
	echo "SKIP: no test database configured\n";
	exit( 0 );
}

mysqli_report( MYSQLI_REPORT_OFF );
$link = @new mysqli( $host, $user, $pass, '', $port > 0 ? $port : 3306 );
if ( $link->connect_errno ) {
	echo 'SKIP: cannot connect to the test database (' . $link->connect_errno . ")\n";
	exit( 0 );
}
$link->set_charset( 'utf8mb4' );
$scratch = 'mobo_preflight_probe_test_' . getmypid();

/** Minimal wpdb over mysqli (only what the preflight uses). */
class Mobo_Test_Mysqli_Wpdb {
	public $prefix = 'wp_';
	public $postmeta = 'wp_postmeta';
	public $posts = 'wp_posts';
	public $collate = '';
	public $last_error = '';
	public $queries = array();
	private $link;
	private $suppress = false;
	public function __construct( $link ) { $this->link = $link; }
	public function suppress_errors( $s = true ) { $o = $this->suppress; $this->suppress = (bool) $s; return $o; }
	public function esc_like( $t ) { return addcslashes( (string) $t, '_%\\' ); }
	public function has_cap( $c ) { return true; }
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; }
		$i = 0;
		$link = $this->link;
		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $args, $link ) {
			$v = isset( $args[ $i ] ) ? $args[ $i ] : '';
			$i++;
			return '%d' === $m[0] ? (string) (int) $v : "'" . $link->real_escape_string( (string) $v ) . "'";
		}, $query );
	}
	private function run( $sql ) {
		$this->queries[] = $sql;
		$this->last_error = '';
		$r = $this->link->query( $sql );
		if ( false === $r ) { $this->last_error = $this->link->error; }
		return $r;
	}
	public function query( $sql ) { $r = $this->run( $sql ); return false === $r ? false : ( true === $r ? $this->link->affected_rows : $r->num_rows ); }
	public function get_var( $sql ) { $r = $this->run( $sql ); if ( ! $r || true === $r ) { return null; } $row = $r->fetch_row(); return $row ? $row[0] : null; }
	public function get_col( $sql, $x = 0 ) { $r = $this->run( $sql ); $out = array(); if ( $r && true !== $r ) { while ( $row = $r->fetch_row() ) { $out[] = $row[ $x ]; } } return $out; }
}

try {
	mobo_assert( true === $link->query( "CREATE DATABASE `{$scratch}` CHARACTER SET utf8mb4" ), 'scratch database created' );
	$link->select_db( $scratch );
	echo 'server: ' . $link->server_info . "\n";
	$db = new Mobo_Test_Mysqli_Wpdb( $link );

	/* Minimal WordPress-shaped posts/postmeta with the core meta_key index. */
	$link->query( 'CREATE TABLE wp_posts (ID bigint(20) unsigned NOT NULL AUTO_INCREMENT, post_type varchar(20) NOT NULL DEFAULT \'post\', PRIMARY KEY (ID)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' );
	$link->query( 'CREATE TABLE wp_postmeta (meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, post_id bigint(20) unsigned NOT NULL DEFAULT 0, meta_key varchar(255) DEFAULT NULL, meta_value longtext, PRIMARY KEY (meta_id), KEY post_id (post_id), KEY meta_key (meta_key(191))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' );
	$link->query( "INSERT INTO wp_posts (ID, post_type) VALUES (1,'product'),(2,'product_variation'),(3,'attachment'),(4,'post'),(5,'product')" );
	$rows = array(
		array( 1, 'product_guid' ), array( 1, '_mobo_product_source_hash' ), array( 1, 'mobo_sync_incomplete' ), array( 1, 'PortalProductId' ), array( 1, '_price' ),
		array( 2, 'variant_guid' ), array( 2, '_mobo_variant_seen_revision' ), array( 2, 'mobo_portal_variant_id' ), array( 2, 'attribute_pa_color' ),
		array( 3, '_mobo_image_guid' ), array( 4, 'product_guid' ), array( 5, 'xmobo_not_ours' ), array( 5, 'mobo_additional_price' ),
	);
	foreach ( $rows as $r ) {
		$link->query( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES ({$r[0]}, '" . $link->real_escape_string( $r[1] ) . "', 'x')" );
	}

	echo "scratch table probe\n";
	$probe = Mobo_Core_Upgrade_Preflight::probe_db_privileges( $db );
	mobo_assert( true === $probe['ok'], 'CREATE / ALTER ADD INDEX / ALTER DROP INDEX / DROP succeed' . ( $probe['ok'] ? '' : ' (' . $probe['step'] . ': ' . $probe['error'] . ')' ) );
	mobo_assert_same( false, $probe['leftover'], 'no leftover reported' );
	mobo_assert_same( null, $db->get_var( "SHOW TABLES LIKE 'wp\\_mobo\\_preflight\\_probe'" ), 'scratch table really gone' );
	$create = '';
	foreach ( $db->queries as $q ) { if ( 0 === strpos( ltrim( $q ), 'CREATE TABLE' ) ) { $create = $q; } }
	mobo_assert( false !== strpos( Mobo_Core_Upgrade_Preflight::probe_charset_collate( $db ), 'utf8mb4' ), 'charset clause is utf8mb4' );
	mobo_assert( '' !== $create, 'CREATE statement issued' );

	$link->query( 'CREATE TABLE wp_mobo_preflight_probe (id int) ENGINE=InnoDB' );
	$probe = Mobo_Core_Upgrade_Preflight::probe_db_privileges( $db );
	mobo_assert( true === $probe['ok'] && null === $db->get_var( "SHOW TABLES LIKE 'wp\\_mobo\\_preflight\\_probe'" ), 'a leftover scratch table from a killed run is replaced and removed' );

	echo "GET_LOCK\n";
	mobo_assert_same( true, Mobo_Core_Upgrade_Preflight::probe_db_lock( $db ), 'GET_LOCK works and is released' );

	echo "Mobo postmeta COUNT\n";
	mobo_assert_same( 8, Mobo_Core_Upgrade_Preflight::count_mobo_postmeta_rows( $db ), 'counts _mobo_/mobo_/identity keys on products and variations only (not attachments, posts, _price, xmobo_)' );
	mobo_assert_same( '', $db->last_error, 'COUNT (with the MAX_EXECUTION_TIME hint) is valid SQL here' );
} finally {
	$link->query( "DROP DATABASE IF EXISTS `{$scratch}`" );
	$gone = $link->query( "SHOW DATABASES LIKE '" . $link->real_escape_string( $scratch ) . "'" );
	mobo_assert( $gone && 0 === $gone->num_rows, 'scratch database dropped' );
	$link->close();
}

mobo_test_finish();
