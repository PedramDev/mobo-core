<?php
/**
 * Shared helper for the real MySQL/MariaDB tests: configuration (README-db-tests
 * convention: MOBO_TEST_MYSQL_HOST/PORT/USER/PASS or MOBO_TEST_DB_ENV_FILE with
 * MOBO_TEST_MYSQL_PASS_FROM=<secrets file>:<VARIABLE>), a scratch database that
 * is dropped on exit, and a minimal wpdb over mysqli. The password is never
 * printed. Include after bootstrap.php.
 *
 * PHP 7.4 compatible.
 */

function mobo_real_db_read_env_file( $path ) {
	$out = array();
	if ( '' === (string) $path || ! is_file( $path ) ) { return $out; }
	foreach ( file( $path, FILE_IGNORE_NEW_LINES ) as $line ) {
		if ( preg_match( '/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $line, $m ) ) { $out[ $m[1] ] = trim( $m[2] ); }
	}
	return $out;
}

/**
 * Connect and create the scratch database, or print SKIP and exit 0.
 *
 * @param string $name Scratch database name.
 * @return mysqli
 */
function mobo_real_db_connect_or_skip( $name ) {
	$file = mobo_real_db_read_env_file( (string) getenv( 'MOBO_TEST_DB_ENV_FILE' ) );
	$cfg  = function ( $key ) use ( $file ) {
		$v = getenv( $key );
		return ( false !== $v && '' !== $v ) ? $v : ( isset( $file[ $key ] ) ? $file[ $key ] : '' );
	};
	$host = $cfg( 'MOBO_TEST_MYSQL_HOST' );
	$port = (int) $cfg( 'MOBO_TEST_MYSQL_PORT' );
	$user = $cfg( 'MOBO_TEST_MYSQL_USER' );
	$pass = $cfg( 'MOBO_TEST_MYSQL_PASS' );
	$from = $cfg( 'MOBO_TEST_MYSQL_PASS_FROM' );
	if ( '' === $pass && '' !== $from && preg_match( '/^(.*):([A-Z0-9_]+)$/', $from, $m ) ) {
		$secrets = mobo_real_db_read_env_file( $m[1] );
		$pass    = isset( $secrets[ $m[2] ] ) ? $secrets[ $m[2] ] : '';
	}
	if ( '' === $host || '' === $user || ! class_exists( 'mysqli' ) ) {
		echo "SKIP: no test database configured\n";
		exit( 0 );
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$link = @new mysqli( $host, $user, $pass, '', $port > 0 ? $port : 3306 );
	unset( $pass );
	if ( $link->connect_errno ) {
		echo 'SKIP: cannot connect to the test database (' . $link->connect_errno . ")\n";
		exit( 0 );
	}
	$link->set_charset( 'utf8mb4' );
	mobo_assert( true === $link->query( "CREATE DATABASE `{$name}` CHARACTER SET utf8mb4" ), 'scratch database created' );
	$link->select_db( $name );
	echo 'server: ' . $link->server_info . "\n";
	register_shutdown_function( function () use ( $link, $name ) {
		try { @$link->query( "DROP DATABASE IF EXISTS `{$name}`" ); } catch ( Throwable $e ) { unset( $e ); }
	} );
	return $link;
}

/** Drop the scratch database now and assert it is gone. */
function mobo_real_db_drop( $link, $name ) {
	$link->query( "DROP DATABASE IF EXISTS `{$name}`" );
	$gone = $link->query( "SHOW DATABASES LIKE '" . $link->real_escape_string( $name ) . "'" );
	mobo_assert( $gone && 0 === $gone->num_rows, 'scratch database dropped' );
}

/** Minimal wpdb over mysqli (what the preflight and Mobo_Core_Lock use). */
class Mobo_Test_Mysqli_Wpdb {
	public $prefix = 'wp_';
	public $postmeta = 'wp_postmeta';
	public $posts = 'wp_posts';
	public $options = 'wp_options';
	public $collate = '';
	public $last_error = '';
	public $queries = array();
	private $link;
	private $suppress = false;
	public function __construct( $link ) { $this->link = $link; }
	public function suppress_errors( $s = true ) { $o = $this->suppress; $this->suppress = (bool) $s; return $o; }
	public function esc_like( $t ) { return addcslashes( (string) $t, '_%\\' ); }
	public function has_cap( $c ) { return true; }
	public function db_server_info() { return (string) $this->link->server_info; }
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
	public function get_results( $sql, $output = 'OBJECT' ) {
		$r = $this->run( $sql );
		$out = array();
		if ( $r && true !== $r ) {
			while ( $row = $r->fetch_assoc() ) { $out[] = 'ARRAY_A' === $output ? $row : (object) $row; }
		}
		return $out;
	}
	public function delete( $table, $where ) {
		$parts = array();
		foreach ( $where as $k => $v ) { $parts[] = "`{$k}` = '" . $this->link->real_escape_string( (string) $v ) . "'"; }
		return $this->query( "DELETE FROM `{$table}` WHERE " . implode( ' AND ', $parts ) );
	}
}
