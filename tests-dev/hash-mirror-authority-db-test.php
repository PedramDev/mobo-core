<?php
/**
 * 10.34.80: a same-revision source-hash change must reach the Custom mirror while
 * Legacy is still authoritative, and the objects 10.34.79 marked for it are
 * proven again and released.
 *
 * Found on evelo (production, 2026-12-01): 978 products differed between Legacy
 * postmeta and wp_mobo_products, 977 of them ONLY in product_source_hash at equal
 * revisions. The no-op sync path rewrites the hash without a revision bump; the
 * mirror refused it ("same-revision drift"), so the operational proof failed three
 * times per product and marked it mirror_failed (checkout -> manual review).
 *
 * REAL classes: Product/Variant State repositories (real DDL, real SQL guard),
 * Storage Bridge, Storage Mode, Migration Quarantine, Operational Meta Retirement
 * (exact proof + the 10.34.80 re-prove pass), Simple Identity Rule, Source Hash
 * Policy, Remote Identity Policy, Storage Row Cache.
 *
 *  [1] Product repository: equal revisions + new hash refused when Legacy is not
 *      authoritative (old rule kept), accepted when it is; never lowers revisions;
 *      a newer Custom row is never overwritten; a higher Legacy revision as before;
 *  [2] Variant repository: the same rule;
 *  [3] Storage_Bridge::legacy_is_authoritative(): dual-write pre-fence only;
 *  [4] the exact proof mirrors a hash-only product instead of marking it;
 *  [5] the one-time re-prove pass: releases hash-only product/variant marks,
 *      keeps a newer-Custom object, an unmapped object, a Simple's leftover child
 *      and every non-reprovable mark; batches of 50; idempotent;
 *  [6] after the fence the old rule holds (Custom authoritative, nothing replaced).
 *
 * REAL MySQL/MariaDB scratch database (created and dropped); skipped without
 * MOBO_TEST_MYSQL_* or tests-dev/.db-test.env - see tests-dev/README-db-tests.md.
 *
 * Run: php tests-dev/hash-mirror-authority-db-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'MOBO_CORE_VERSION', '10.34.80' );
require_once __DIR__ . '/db-test-env.php';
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
$dbname = 'mobo_hash_mirror_test_' . getmypid();
$link->query( "CREATE DATABASE `{$dbname}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" );
$link->select_db( $dbname );
register_shutdown_function( static function () use ( $link, $dbname ) { $link->query( "DROP DATABASE IF EXISTS `{$dbname}`" ); } );
$GLOBALS['link'] = $link;

$GLOBALS['checks'] = 0; $GLOBALS['fails'] = 0;
function t_check( $c, $l ) { $GLOBALS['checks']++; if ( $c ) { echo "  ok   - {$l}\n"; return; } $GLOBALS['fails']++; echo "  FAIL - {$l}\n"; }
function t_same( $e, $a, $l ) { t_check( $e === $a, $l . ( $e === $a ? '' : ' (expected ' . var_export( $e, true ) . ', got ' . var_export( $a, true ) . ')' ) ); }

/* ------------------------------------------------------------------ WordPress */
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_text_field( $t ) { return trim( (string) $t ); }
function current_time( $t, $gmt = 0 ) { return gmdate( 'Y-m-d H:i:s' ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function maybe_serialize( $v ) { return is_array( $v ) || is_object( $v ) ? serialize( $v ) : $v; }
function maybe_unserialize( $v ) { if ( is_string( $v ) && ( 'b:0;' === $v || false !== @unserialize( $v ) ) ) { return unserialize( $v ); } return $v; }
function apply_filters( $tag, $value ) { return $value; }
function add_filter() { return true; }
function add_action() { return true; }
function do_action() { return null; }
function did_action( $a ) { return 1; }
function wp_cache_get( $k, $g = '' ) { return false; }
function wp_cache_set( $k, $v, $g = '' ) { return true; }
$GLOBALS['t_cache'] = array(); $GLOBALS['t_stale'] = array();
function wp_cache_delete( $k, $g = '' ) { if ( 'post_meta' === $g ) { unset( $GLOBALS['t_cache'][ (int) $k ] ); } return true; }
/* Primes the request meta cache from the DB; t_stale simulates a row another request changed after this one read it. */
function update_meta_cache( $t, $ids ) { foreach ( (array) $ids as $id ) { $id = (int) $id; $GLOBALS['t_cache'][ $id ] = array(); foreach ( $GLOBALS['wpdb']->get_results( 'SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id=' . $id . ' ORDER BY meta_id ASC' ) as $r ) { $GLOBALS['t_cache'][ $id ][ $r['meta_key'] ][] = maybe_unserialize( $r['meta_value'] ); } foreach ( $GLOBALS['t_stale'][ $id ] ?? array() as $k => $v ) { $GLOBALS['t_cache'][ $id ][ $k ] = array( $v ); } } return true; }
function wp_list_pluck( $list, $field ) { return array_map( static function ( $r ) use ( $field ) { return is_array( $r ) ? ( $r[ $field ] ?? null ) : ( $r->$field ?? null ); }, (array) $list ); }
function t_esc( $v ) { return $GLOBALS['link']->real_escape_string( (string) $v ); }
function get_option( $n, $d = false ) { $v = $GLOBALS['wpdb']->get_var( "SELECT option_value FROM wp_options WHERE option_name = '" . t_esc( $n ) . "'" ); return null === $v ? $d : maybe_unserialize( $v ); }
function update_option( $n, $v, $a = null ) { $GLOBALS['link']->query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('" . t_esc( $n ) . "', '" . t_esc( is_scalar( $v ) ? (string) $v : serialize( $v ) ) . "', 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)" ); return true; }
function add_option( $n, $v, $x = '', $a = null ) { return update_option( $n, $v ); }
function delete_option( $n ) { $GLOBALS['link']->query( "DELETE FROM wp_options WHERE option_name = '" . t_esc( $n ) . "'" ); return true; }
function get_post_type( $id ) { return $GLOBALS['wpdb']->get_var( 'SELECT post_type FROM wp_posts WHERE ID = ' . (int) $id ) ?: false; }
function get_post_status( $id ) { return $GLOBALS['wpdb']->get_var( 'SELECT post_status FROM wp_posts WHERE ID = ' . (int) $id ) ?: false; }
function wp_get_post_parent_id( $id ) { return (int) $GLOBALS['wpdb']->get_var( 'SELECT post_parent FROM wp_posts WHERE ID = ' . (int) $id ); }
function t_meta_values( $id, $key ) { return array_map( 'maybe_unserialize', $GLOBALS['wpdb']->get_col( "SELECT meta_value FROM wp_postmeta WHERE post_id=" . (int) $id . " AND meta_key='" . t_esc( $key ) . "' ORDER BY meta_id ASC" ) ); }
function t_meta_read( $id, $key ) { $id = (int) $id; if ( isset( $GLOBALS['t_cache'][ $id ] ) ) { return $GLOBALS['t_cache'][ $id ][ $key ] ?? array(); } return t_meta_values( $id, $key ); }
function get_post_meta( $id, $key = '', $single = false ) { $v = t_meta_read( $id, $key ); return $single ? ( empty( $v ) ? '' : $v[0] ) : $v; }
function metadata_exists( $type, $id, $key ) { return ! empty( t_meta_read( $id, $key ) ); }
function wp_get_object_terms( $id, $tax, $args = array() ) { $t = Mobo_Core_Simple_Identity_Rule::raw_product_type( $id ); return '' === (string) $t ? array() : array( ( isset( $args['fields'] ) && 'slugs' === $args['fields'] ) ? $t : (object) array( 'slug' => $t, 'name' => $t ) ); }

final class Mysqli_WPDB {
	public $prefix = 'wp_'; public $options = 'wp_options'; public $posts = 'wp_posts'; public $postmeta = 'wp_postmeta';
	public $terms = 'wp_terms'; public $term_taxonomy = 'wp_term_taxonomy'; public $term_relationships = 'wp_term_relationships';
	public $last_error = ''; public $num_queries = 0; private $l;
	public function __construct( $l ) { $this->l = $l; }
	public function esc_like( $t ) { return addcslashes( $t, '_%\\' ); }
	public function prepare( $q, ...$a ) {
		if ( 1 === count( $a ) && is_array( $a[0] ) ) { $a = $a[0]; }
		$i = 0; $l = $this->l;
		return preg_replace_callback( '/%[dsf]/', static function ( $m ) use ( &$i, $a, $l ) { $v = $a[ $i++ ] ?? ''; if ( null === $v ) { return 'NULL'; } return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? (string) (float) $v : "'" . $l->real_escape_string( (string) $v ) . "'" ); }, $q );
	}
	private function run( $q ) {
		$this->num_queries++;
		if ( isset( $GLOBALS['t_count_like'] ) && false !== stripos( $q, $GLOBALS['t_count_like'] ) ) { $GLOBALS['t_count'] = ( $GLOBALS['t_count'] ?? 0 ) + 1; }
		$r = $this->l->query( $q ); $this->last_error = $r ? '' : (string) $this->l->error;
		if ( ! $r && getenv( 'MOBO_TEST_SQL_DEBUG' ) ) { fwrite( STDERR, "SQL ERROR: {$this->last_error}\n{$q}\n" ); }
		return $r;
	}
	public function query( $q ) { $r = $this->run( $q ); if ( false === $r ) { return false; } return true === $r ? $this->l->affected_rows : $r->num_rows; }
	public function get_results( $q, $o = null ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return array(); } $out = array(); while ( $row = $r->fetch_assoc() ) { $out[] = $row; } return $out; }
	public function get_row( $q, $o = null ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return null; } $row = $r->fetch_assoc(); return $row ? $row : null; }
	public function get_col( $q ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return array(); } $out = array(); while ( $row = $r->fetch_row() ) { $out[] = $row[0]; } return $out; }
	public function get_var( $q ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return null; } $row = $r->fetch_row(); return $row ? $row[0] : null; }
}
$wpdb = new Mysqli_WPDB( $link );
$GLOBALS['wpdb'] = $wpdb;

/* ------------------------------------------------------------- Mobo collaborators */
final class Mobo_Core_Storage_Schema { public static function is_ready() { return true; } public static function table_name( $k ) { return 'wp_mobo_' . $k; } }
final class Mobo_Core_Connection_Context {
	public static $id = 1;
	public static function get_effective_connection_id() { return self::$id; }
	public static function run( $id, $cb ) { $o = self::$id; self::$id = $id; try { return $cb(); } finally { self::$id = $o; } }
}
final class Mobo_Core_Product_Map {
	const TYPE_PRODUCT = 'product'; const TYPE_VARIATION = 'variation';
	public static function table_name() { return 'wp_mobo_product_map'; }
	public static function table_exists() { return true; }
}
final class Mobo_Core_Migration { public static function accelerated_slice_lock_is_valid() { return true; } public static function is_accelerated_context() { return false; } }
final class Mobo_Core_Storage_Identity_Meta_Retirement { public static function begin_legacy_read_bypass() {} public static function end_legacy_read_bypass() {} public static function is_fenced() { return false; } }
final class Mobo_Core_Request_Deadline { public static $pressure = false; public static function memory_pressure( $r = 0.8 ) { return self::$pressure; } public static function has_time( $s = 0 ) { return true; } }
final class Mobo_Core_Logger { public static function warning( $m, $c = array() ) {} public static function error( $m, $c = array() ) {} }

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
foreach ( array( 'remote-identity-policy', 'source-hash-policy', 'storage-row-cache', 'storage-mode', 'product-state-repository', 'variant-state-repository',
	'simple-identity-rule', 'storage-bridge', 'migration-quarantine', 'storage-operational-meta-retirement' ) as $f ) {
	require_once $inc . 'class-mobo-core-' . $f . '.php';
}
$O = 'Mobo_Core_Storage_Operational_Meta_Retirement';

/* ------------------------------------------------------------------ schema */
function t_ddl( $file, $marker ) {
	$src = file_get_contents( $file );
	$start = strpos( $src, $marker );
	$end = strpos( $src, '{$charset_collate};', $start );
	$sql = substr( $src, $start, $end - $start );
	$sql = preg_replace( '/^.*?CREATE TABLE \{[^}]+\}/s', 'CREATE TABLE __T__', $sql );
	return $sql . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
}
$schema = $inc . 'class-mobo-core-storage-schema.php';
$link->query( str_replace( '__T__', 'wp_mobo_products', t_ddl( $schema, "CREATE TABLE {\$t['products']}" ) ) ) or die( 'products DDL: ' . $link->error );
$link->query( str_replace( '__T__', 'wp_mobo_variants', t_ddl( $schema, "CREATE TABLE {\$t['variants']}" ) ) ) or die( 'variants DDL: ' . $link->error );
$link->query( str_replace( '__T__', 'wp_mobo_runtime', t_ddl( $schema, "CREATE TABLE {\$t['runtime']}" ) ) ) or die( 'runtime DDL: ' . $link->error );
$link->query( str_replace( '__T__', 'wp_mobo_product_map', t_ddl( $inc . 'class-mobo-core-product-map.php', 'CREATE TABLE {$table}' ) ) ) or die( 'map DDL: ' . $link->error );
$link->query( 'CREATE TABLE wp_options (option_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, option_name varchar(191) NOT NULL UNIQUE, option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT \'yes\') DEFAULT CHARSET=utf8mb4' );
$link->query( 'CREATE TABLE wp_posts (ID bigint unsigned NOT NULL PRIMARY KEY, post_type varchar(20) NOT NULL, post_status varchar(20) NOT NULL, post_parent bigint unsigned NOT NULL DEFAULT 0, post_title text, KEY post_parent (post_parent)) DEFAULT CHARSET=utf8mb4' );
$link->query( 'CREATE TABLE wp_postmeta (meta_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, post_id bigint unsigned NOT NULL, meta_key varchar(255), meta_value longtext, KEY post_id (post_id), KEY meta_key (meta_key(191))) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci' );
$link->query( 'CREATE TABLE wp_terms (term_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, name varchar(200), slug varchar(200)) DEFAULT CHARSET=utf8mb4' );
$link->query( 'CREATE TABLE wp_term_taxonomy (term_taxonomy_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, term_id bigint unsigned, taxonomy varchar(32)) DEFAULT CHARSET=utf8mb4' );
$link->query( 'CREATE TABLE wp_term_relationships (object_id bigint unsigned NOT NULL, term_taxonomy_id bigint unsigned NOT NULL, PRIMARY KEY (object_id, term_taxonomy_id)) DEFAULT CHARSET=utf8mb4' );
$link->query( "INSERT INTO wp_terms (term_id,name,slug) VALUES (1,'simple','simple'),(2,'variable','variable')" );
$link->query( "INSERT INTO wp_term_taxonomy (term_taxonomy_id,term_id,taxonomy) VALUES (1,1,'product_type'),(2,2,'product_type')" );

/* ------------------------------------------------------------------ helpers */
const H1 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const H2 = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
function t_reset_world() {
	foreach ( array( 'wp_posts', 'wp_postmeta', 'wp_term_relationships', 'wp_mobo_products', 'wp_mobo_variants', 'wp_mobo_runtime', 'wp_mobo_product_map', 'wp_options' ) as $t ) { $GLOBALS['link']->query( "DELETE FROM {$t}" ); }
	t_flush();
	update_option( 'mobo_core_db_version', '10.33.67' );
	update_option( Mobo_Core_Storage_Mode::OPTION, Mobo_Core_Storage_Mode::DUAL_WRITE );
	Mobo_Core_Storage_Mode::reset_request_cache();
	$GLOBALS['t_stale'] = array();
}
function t_flush() {
	$GLOBALS['t_cache'] = array();
	Mobo_Core_Storage_Row_Cache::flush_all();
	Mobo_Core_Migration_Quarantine::reset_request_cache();
	Mobo_Core_Storage_Operational_Meta_Retirement::reset_request_cache();
	Mobo_Core_Storage_Mode::reset_request_cache();
}
function t_post( $id, $type, $parent = 0 ) { $GLOBALS['link']->query( sprintf( "INSERT INTO wp_posts (ID,post_type,post_status,post_parent,post_title) VALUES (%d,'%s','publish',%d,'p%d')", $id, $type, $parent, $id ) ); }
function t_set_type( $id, $type ) { $GLOBALS['link']->query( sprintf( 'INSERT INTO wp_term_relationships (object_id,term_taxonomy_id) VALUES (%d,%d)', $id, 'variable' === $type ? 2 : 1 ) ); }
function t_meta( $id, $kv ) { foreach ( $kv as $k => $v ) { $GLOBALS['link']->query( "DELETE FROM wp_postmeta WHERE post_id=" . (int) $id . " AND meta_key='" . t_esc( $k ) . "'" ); $GLOBALS['link']->query( "INSERT INTO wp_postmeta (post_id,meta_key,meta_value) VALUES (" . (int) $id . ", '" . t_esc( $k ) . "', '" . t_esc( $v ) . "')" ); } }
function t_map( $guid, $post_id, $type, $parent_guid = '' ) { $GLOBALS['link']->query( sprintf( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,parent_remote_guid,created_at,updated_at) VALUES (1,'%s',%d,'%s','%s',NOW(),NOW())", t_esc( $guid ), $post_id, $type, t_esc( $parent_guid ) ) ); }
function t_prow( $id ) { return $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_mobo_products WHERE woo_product_id=' . (int) $id ); }
function t_vrow( $id ) { return $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_mobo_variants WHERE woo_variation_id=' . (int) $id ); }
function t_guid( $id ) { return sprintf( '00000000-0000-4000-8000-%012d', $id ); }
/** Legacy product meta at revision $rev with hash $hash. */
function t_legacy_product( $id, $rev, $hash ) {
	t_meta( $id, array( 'product_guid' => t_guid( $id ), '_mobo_product_seen_revision' => $rev, '_mobo_product_applied_revision' => $rev, '_mobo_variant_seen_revision' => $rev, '_mobo_variant_applied_revision' => $rev, '_mobo_product_source_hash' => $hash, 'mobo_sync_incomplete' => '0' ) );
}
function t_legacy_variant( $id, $rev, $hash ) {
	t_meta( $id, array( 'variant_guid' => t_guid( $id ), '_mobo_variant_seen_revision' => $rev, '_mobo_variant_applied_revision' => $rev, '_mobo_variant_source_hash' => $hash, 'mobo_sync_incomplete' => '0' ) );
}
/** A published Mobo product: post, Variable type, map row, Legacy meta and a Custom row mirrored at $custom_hash. */
function t_product( $id, $rev, $legacy_hash, $custom_hash, $custom_rev = null ) {
	t_post( $id, 'product' ); t_set_type( $id, 'variable' ); t_map( t_guid( $id ), $id, 'product' );
	t_legacy_product( $id, null === $custom_rev ? $rev : $custom_rev, $custom_hash );
	$ok = Mobo_Core_Storage_Bridge::mirror_product_legacy_state( t_guid( $id ), $id, false );
	t_legacy_product( $id, $rev, $legacy_hash );
	t_flush();
	return $ok;
}
function t_variant( $id, $parent, $rev, $legacy_hash, $custom_hash ) {
	t_post( $id, 'product_variation', $parent ); t_map( t_guid( $id ), $id, 'variation', t_guid( $parent ) );
	t_legacy_variant( $id, $rev, $custom_hash );
	$ok = Mobo_Core_Storage_Bridge::mirror_variant_legacy_state( t_guid( $id ), $id, t_guid( $parent ), false );
	t_legacy_variant( $id, $rev, $legacy_hash );
	t_flush();
	return $ok;
}
function t_mark( $id, $worker, $reason, $detail ) { $ok = Mobo_Core_Migration_Quarantine::mark( $id, $worker, $reason, $detail ); t_flush(); return $ok; }
function t_priv( $name, ...$args ) { $m = new ReflectionMethod( 'Mobo_Core_Storage_Operational_Meta_Retirement', $name ); $m->setAccessible( true ); return $m->invokeArgs( null, $args ); }
function t_state() { t_flush(); return t_priv( 'load_state' ); }
function t_reprove_all( &$rounds ) {
	$rounds = 0;
	do { $rounds++; $done = t_priv( 'reprove_marked_mirror_failures', t_state() ); t_flush(); } while ( true !== $done && $rounds < 20 );
	return $done;
}
/** Repository call with explicit authority (the bridge decides it in production). */
function t_repo_product( $id, $rev, $hash, $auth, $marker = false ) {
	$presence = array( 'product_seen_revision' => true, 'product_applied_revision' => true, 'variant_seen_revision' => true, 'variant_applied_revision' => true, 'product_source_hash' => true, 'sync_incomplete_meta' => true );
	$ok = ( new Mobo_Core_Product_State_Repository() )->mirror_legacy_state( t_guid( $id ), $id, 0, $rev, $rev, $hash, $marker, $rev, $rev, $rev, $rev, $presence, $marker, $auth );
	t_flush();
	return $ok;
}
function t_repo_variant( $id, $parent, $rev, $hash, $auth ) {
	$presence = array( 'variant_seen_revision' => true, 'variant_applied_revision' => true, 'variant_source_hash' => true, 'sync_incomplete_meta' => true );
	$ok = ( new Mobo_Core_Variant_State_Repository() )->mirror_legacy_state( t_guid( $id ), t_guid( $parent ), $id, $parent, 0, $rev, $rev, $hash, false, $rev, $rev, $presence, false, $auth );
	t_flush();
	return $ok;
}

/* ======================================================================= [1] */
echo "[1] Product repository: same-revision hash change\n";
t_reset_world();
t_post( 101, 'product' ); t_set_type( 101, 'variable' );
t_same( true, t_repo_product( 101, 5, H1, false ), '1a: initial mirror at revision 5 / H1' );
t_same( false, t_repo_product( 101, 5, H2, false ), '1b: not authoritative: equal revisions + new hash still refused (old rule)' );
t_same( H1, (string) t_prow( 101 )['product_source_hash'], '1c: ... and the stored hash is unchanged' );
t_same( true, t_repo_product( 101, 5, H2, true ), '1d: Legacy authoritative: equal revisions + new hash accepted' );
$r = t_prow( 101 );
t_same( H2, (string) $r['product_source_hash'], '1e: stored hash is the Legacy hash' );
t_same( '5', (string) $r['product_seen_revision'], '1f: revisions unchanged' );
t_same( H2, (string) $r['desired_hash'], '1g: desired hash follows' );
t_same( 'applied', (string) $r['sync_status'], '1h: status stays applied' );
t_same( true, t_repo_product( 101, 4, H1, true ), '1i: a LOWER Legacy revision is a benign no-op (Custom dominates)' );
$r = t_prow( 101 );
t_same( '5', (string) $r['product_seen_revision'], '1j: revisions never lowered' );
t_same( H2, (string) $r['product_source_hash'], '1k: newer Custom hash kept' );
t_same( true, t_repo_product( 101, 6, H1, false ), '1l: a higher Legacy revision updates as before (not authoritative)' );
t_same( H1, (string) t_prow( 101 )['product_source_hash'], '1m: ... with its hash' );
t_same( true, t_repo_product( 101, 6, '', true ), '1n: authoritative empty Legacy hash at equal revisions is mirrored' );
t_same( '', (string) t_prow( 101 )['product_source_hash'], '1o: ... stored empty' );
t_same( true, t_repo_product( 101, 6, '', true, true ), '1p: authoritative: incomplete marker 1 at equal revisions is mirrored' );
$r = t_prow( 101 );
t_same( '1', (string) $r['sync_incomplete_meta'], '1q: ... marker stored' );
t_same( 'pending', (string) $r['sync_status'], '1r: ... and the row is pending' );
t_same( true, t_repo_product( 101, 6, H1, true, true ), '1r2: authoritative: H1 with marker 1 (non-empty Custom hash for the fence check)' );
/* Review M2: the request still believes "pre-fence" but the durable fence marker exists: the statement refuses. */
update_option( $O::FENCE_OPTION, $O::FENCE_VERSION );
t_same( false, t_repo_product( 101, 6, H2, true ), '1s: fence marker in the DB: authority refused inside the SQL even with the flag true' );
t_same( H1, (string) t_prow( 101 )['product_source_hash'], '1t: ... post-fence Custom value kept' );
t_same( '1', (string) t_prow( 101 )['sync_incomplete_meta'], '1u: ... and its incomplete marker kept' );
delete_option( $O::FENCE_OPTION );

/* ======================================================================= [2] */
echo "[2] Variant repository: same-revision hash change\n";
t_reset_world();
t_post( 201, 'product' ); t_set_type( 201, 'variable' ); t_post( 202, 'product_variation', 201 );
t_same( true, t_repo_variant( 202, 201, 7, H1, false ), '2a: initial variant mirror at revision 7 / H1' );
t_same( false, t_repo_variant( 202, 201, 7, H2, false ), '2b: not authoritative: refused (old rule)' );
t_same( H1, (string) t_vrow( 202 )['variant_source_hash'], '2c: stored hash unchanged' );
t_same( true, t_repo_variant( 202, 201, 7, H2, true ), '2d: authoritative: accepted' );
t_same( H2, (string) t_vrow( 202 )['variant_source_hash'], '2e: stored hash is the Legacy hash' );
t_same( '7', (string) t_vrow( 202 )['variant_seen_revision'], '2f: revisions unchanged' );
t_same( true, t_repo_variant( 202, 201, 6, H1, true ), '2g: lower Legacy revision: benign no-op' );
t_same( H2, (string) t_vrow( 202 )['variant_source_hash'], '2h: newer Custom hash kept' );
update_option( $O::FENCE_OPTION, $O::FENCE_VERSION );
t_same( false, t_repo_variant( 202, 201, 7, H1, true ), '2i: fence marker in the DB: variant authority refused inside the SQL' );
t_same( H2, (string) t_vrow( 202 )['variant_source_hash'], '2j: ... Custom value kept' );
delete_option( $O::FENCE_OPTION );

/* ======================================================================= [3] */
echo "[3] Storage_Bridge::legacy_is_authoritative()\n";
t_reset_world();
t_same( true, Mobo_Core_Storage_Bridge::legacy_is_authoritative(), '3a: dual-write before the fence: Legacy authoritative' );
update_option( Mobo_Core_Storage_Mode::OPTION, Mobo_Core_Storage_Mode::LEGACY ); t_flush();
t_same( false, Mobo_Core_Storage_Bridge::legacy_is_authoritative(), '3b: legacy mode (no Custom writes): false' );
update_option( Mobo_Core_Storage_Mode::OPTION, Mobo_Core_Storage_Mode::DUAL_WRITE ); t_flush();
update_option( $O::FENCE_OPTION, $O::FENCE_VERSION ); t_flush();
t_same( Mobo_Core_Storage_Mode::CUSTOM_ONLY, Mobo_Core_Storage_Mode::effective(), '3c: the fence makes Custom-only' );
t_same( false, Mobo_Core_Storage_Bridge::legacy_is_authoritative(), '3d: after the fence: false' );

/* ======================================================================= [4] */
echo "[4] Exact proof: a hash-only product is mirrored, not marked\n";
t_reset_world();
t_same( true, t_product( 301, 5, H2, H1 ), '4a: setup: Custom row at H1, Legacy now H2 at the same revision' );
t_same( H1, (string) t_prow( 301 )['product_source_hash'], '4b: setup: Custom hash is the old H1' );
t_post( 302, 'product' ); t_set_type( 302, 'variable' ); t_map( t_guid( 302 ), 302, 'product' );
t_same( true, t_product( 303, 5, H1, H1 ), '4c: setup: an already-consistent product' );
$res = t_priv( 'advance_exact_proof', t_state() );
t_flush();
$st = t_state();
t_same( false, Mobo_Core_Migration_Quarantine::is_marked( 301 ), '4d: hash-only product NOT marked' );
t_same( H2, (string) t_prow( 301 )['product_source_hash'], '4e: its Custom hash now equals Legacy' );
t_same( 2, absint( $st['proofMirrorWrites'] ?? 0 ), '4f: two proof mirror writes (the hash-only product and the one without a Custom row)' );
t_same( 0, absint( $st['markedObjects'] ?? 0 ), '4g: no object marked by the proof' );
t_same( 'proof-running', (string) $st['status'], '4h: proof advanced (no error)' );

echo "[4b] Stale request cache (review M1): never proven from a superseded Legacy read\n";
t_reset_world();
t_same( true, t_product( 311, 5, H2, H1 ), '4b-a: setup: Legacy H2 / Custom H1' );
/* The proof request primed H2, then another request committed H3 to Legacy. */
t_meta( 311, array( '_mobo_product_source_hash' => 'cccccccccccccccccccccccccccccccc' ) );
$GLOBALS['t_stale'][311] = array( '_mobo_product_source_hash' => H2 );
t_priv( 'advance_exact_proof', t_state() );
$GLOBALS['t_stale'] = array(); t_flush();
$st = t_state();
t_same( 'cccccccccccccccccccccccccccccccc', (string) t_prow( 311 )['product_source_hash'], '4b-b: the authoritative mirror wrote the COMMITTED Legacy hash, not the cached one' );
t_same( 0, absint( $st['proofMirrorWrites'] ?? 0 ), '4b-c: not counted as proven against the stale snapshot' );
t_same( 'proof-error', (string) $st['status'], '4b-d: recorded as a transient failure (retried)' );
t_same( false, Mobo_Core_Migration_Quarantine::is_marked( 311 ), '4b-e: not marked on the first failure' );
t_priv( 'advance_exact_proof', t_state() ); t_flush();
$st = t_state();
t_same( 'proof-running', (string) $st['status'], '4b-f: the retry proves it' );
t_same( false, Mobo_Core_Migration_Quarantine::is_marked( 311 ), '4b-g: still unmarked' );
/* bridge path outside the proof: a cached superseded value is not written either */
t_same( true, t_product( 312, 5, H2, H1 ), '4b-h: setup: Legacy H2 / Custom H1' );
update_meta_cache( 'post', array( 312 ) );
t_meta( 312, array( '_mobo_product_source_hash' => 'dddddddddddddddddddddddddddddddd' ) );
t_same( true, Mobo_Core_Storage_Bridge::mirror_product_legacy_state( t_guid( 312 ), 312, false ), '4b-i: live bridge mirror with a stale cache succeeds' );
t_same( 'dddddddddddddddddddddddddddddddd', (string) t_prow( 312 )['product_source_hash'], '4b-j: ... and wrote the committed value' );

echo "[4c] Stall guard: a persistently failing object is marked even if its option counter is reset (evelo 10.34.79)\n";
t_reset_world();
/* Custom NEWER than Legacy: the mirror is a benign no-op and the verification keeps failing. */
t_same( true, t_product( 321, 5, H2, H1, 6 ), '4c-a: setup: persistent mismatch (Custom revision 6, Legacy 5)' );
$runs = 0;
do {
	$runs++;
	delete_option( Mobo_Core_Migration_Quarantine::FAILURES_OPTION ); t_flush(); /* what evelo showed: counter back at zero */
	t_priv( 'advance_exact_proof', t_state() ); t_flush();
} while ( ! Mobo_Core_Migration_Quarantine::is_marked( 321 ) && $runs < 6 );
$st = t_state();
t_same( 3, $runs, '4c-b: marked after exactly 3 failing runs although the option counter was wiped each time' );
t_same( true, Mobo_Core_Migration_Quarantine::is_marked( 321 ), '4c-c: the object is marked mirror_failed' );
t_same( 'proof-running', (string) $st['status'], '4c-d: the proof moved past it' );
t_same( true, ! isset( $st['failObject'] ) && ! isset( $st['failCount'] ), '4c-e: the state counter is cleared after marking' );
/* a different failing object restarts the state count */
t_same( true, t_product( 322, 5, H2, H1, 6 ), '4c-f: setup: a second persistent mismatch' );
t_priv( 'advance_exact_proof', t_state() ); t_flush();
$st = t_state();
t_same( 322, absint( $st['failObject'] ?? 0 ), '4c-g: state now counts the new object' );
t_same( 1, absint( $st['failCount'] ?? 0 ), '4c-h: ... from 1' );

echo "[4d] Killed requests count too; memory pressure at the first row still progresses\n";
t_reset_world();
t_same( true, t_product( 331, 5, H2, H1, 6 ), '4d-a: setup: persistent mismatch' );
/* Three slices that were killed right after counting their attempt (before the mirror finished). */
$cm = new ReflectionMethod( $O, 'count_mismatch_attempt' ); $cm->setAccessible( true );
for ( $k = 0; $k < 3; $k++ ) { $st = t_state(); $res = $cm->invokeArgs( null, array( &$st, 331 ) ); t_flush(); }
$st = t_state();
t_same( 331, absint( $st['failObject'] ?? 0 ), '4d-b: attempts persisted for the object' );
t_same( 3, absint( $st['failCount'] ?? 0 ), '4d-c: three attempts counted although no slice reached the failure branch' );
delete_option( Mobo_Core_Migration_Quarantine::FAILURES_OPTION ); t_flush();
$GLOBALS['t_count_like'] = 'INSERT INTO wp_mobo_products'; $GLOBALS['t_count'] = 0;
t_priv( 'advance_exact_proof', t_state() ); t_flush();
unset( $GLOBALS['t_count_like'] );
$st = t_state();
t_same( true, Mobo_Core_Migration_Quarantine::is_marked( 331 ), '4d-d: the next slice marks it' );
t_same( 0, $GLOBALS['t_count'], '4d-d2: ... without another mirror attempt' );
t_same( 'proof-running', (string) $st['status'], '4d-e: and the proof moves on' );
t_reset_world();
t_same( true, t_product( 341, 5, H1, H1 ), '4d-f: setup: a consistent product' );
t_same( true, t_product( 342, 5, H1, H1 ), '4d-g: setup: a second consistent product' );
Mobo_Core_Request_Deadline::$pressure = true;
t_priv( 'advance_exact_proof', t_state() ); t_flush();
Mobo_Core_Request_Deadline::$pressure = false;
$st = t_state();
t_same( 1, absint( $st['proofNoopVerified'] ?? 0 ), '4d-h: memory pressure from the start: the first row is still proven' );
t_same( 1, absint( $st['memoryStops'] ?? 0 ), '4d-i: then the page stops (counted)' );
t_check( absint( $st['proofCursor'] ?? 0 ) > 0, '4d-j: the cursor advanced' );

/* ======================================================================= [5] */
echo "[5] One-time re-prove pass of 10.34.79 marks\n";
t_reset_world();
/* 60 hash-only products marked by 10.34.79 -> released over two batches of 50. */
for ( $i = 1; $i <= 60; $i++ ) { $id = 1000 + $i; t_product( $id, 5, H2, H1 ); t_mark( $id, 'operational', 'mirror_failed', 'product_proof_failed_' . $id ); }
/* a hash-only variant marked by 10.34.79 */
t_product( 2000, 5, H1, H1 ); t_variant( 2001, 2000, 4, H2, H1 ); t_mark( 2001, 'operational', 'mirror_failed', 'variant_proof_failed_9' );
/* Custom NEWER than Legacy (revision 6 vs 5): must stay marked */
t_product( 3001, 5, H2, H1, 6 ); t_mark( 3001, 'operational', 'mirror_failed', 'product_proof_failed_3' );
/* marked but its map row is gone: stays marked */
t_product( 3002, 5, H2, H1 ); $link->query( 'DELETE FROM wp_mobo_product_map WHERE wp_post_id=3002' ); t_mark( 3002, 'operational', 'mirror_failed', 'product_proof_failed_4' );
/* a leftover child of a Simple product (Simple identity owns the GUID): stays marked */
t_post( 3100, 'product' ); t_set_type( 3100, 'simple' ); t_map( t_guid( 3100 ), 3100, 'product' );
t_meta( 3100, array( 'product_guid' => t_guid( 3100 ), 'variant_guid' => t_guid( 3101 ) ) );
t_post( 3101, 'product_variation', 3100 ); t_map( t_guid( 3101 ), 3101, 'variation', t_guid( 3100 ) ); t_legacy_variant( 3101, 4, H2 );
t_mark( 3101, 'operational', 'mirror_failed', 'variant_proof_failed_5' );
/* non-reprovable marks are never touched */
t_product( 3201, 5, H2, H1 ); t_mark( 3201, 'identity', 'mirror_failed', 'product_proof_failed_6' );
t_product( 3202, 5, H2, H1 ); t_mark( 3202, 'operational', 'identity_owned_by_other_object', '#1' );
t_product( 3203, 5, H2, H1 ); t_mark( 3203, 'operational', 'mirror_failed', 'proof_invalid_guid_7' );
t_same( 67, Mobo_Core_Migration_Quarantine::count(), '5a: setup: 67 marks' );

t_same( false, $O::is_reprovable_mark( array( 'w' => 'operational', 'r' => 'mirror_failed', 'd' => 'product_proof_failed_' ) ), '5b: pure: detail without a row id is not reprovable' );
t_same( true, $O::is_reprovable_mark( array( 'w' => 'operational', 'r' => 'mirror_failed', 'd' => 'variant_proof_failed_12' ) ), '5c: pure: variant proof failure is reprovable' );
t_same( false, $O::is_reprovable_mark( null ), '5d: pure: null entry is not reprovable' );

$first = t_priv( 'reprove_marked_mirror_failures', t_state() ); t_flush();
$st = t_state();
t_same( false, $first, '5e: first batch reports more work' );
t_same( 50, absint( $st['markReproveReleased'] ?? 0 ) + absint( $st['markReproveKept'] ?? 0 ), '5f: first batch examined exactly 50' );
$done = t_reprove_all( $rounds );
$st = t_state();
t_same( true, $done, '5g: pass completes' );
t_same( true, ! empty( $st['markReproveDone'] ), '5h: done flag persisted' );
$released = 0; for ( $i = 1; $i <= 60; $i++ ) { if ( ! Mobo_Core_Migration_Quarantine::is_marked( 1000 + $i ) ) { $released++; } }
t_same( 60, $released, '5i: all 60 hash-only products released' );
t_same( H2, (string) t_prow( 1060 )['product_source_hash'], '5j: their Custom hash equals Legacy' );
t_same( false, Mobo_Core_Migration_Quarantine::is_marked( 2001 ), '5k: hash-only variant released' );
t_same( H2, (string) t_vrow( 2001 )['variant_source_hash'], '5l: its Custom hash equals Legacy' );
t_same( true, Mobo_Core_Migration_Quarantine::is_marked( 3001 ), '5m: newer-Custom product stays marked' );
t_same( '6', (string) t_prow( 3001 )['product_seen_revision'], '5n: ... and its newer Custom revision untouched' );
t_same( true, Mobo_Core_Migration_Quarantine::is_marked( 3002 ), '5o: unmapped product stays marked' );
t_same( true, Mobo_Core_Migration_Quarantine::is_marked( 3101 ), "5p: a Simple's leftover child stays marked" );
t_same( null, t_vrow( 3101 ), "5q: ... and no variant row was created for it" );
t_same( true, Mobo_Core_Migration_Quarantine::is_marked( 3201 ), '5r: identity-worker mark untouched' );
t_same( true, Mobo_Core_Migration_Quarantine::is_marked( 3202 ), '5s: copy mark untouched' );
t_same( true, Mobo_Core_Migration_Quarantine::is_marked( 3203 ), '5t: other operational reason untouched' );
t_same( H1, (string) t_prow( 3201 )['product_source_hash'], '5u: untouched marks: no mirror write' );
t_same( 61, absint( $st['markReproveReleased'] ?? 0 ), '5v: released counter 61' );
t_same( 0, absint( $st['markedObjects'] ?? 0 ), '5v2: markedObjects never goes below zero' );
t_same( 3, absint( $st['markReproveKept'] ?? 0 ), '5w: kept counter 3 (newer Custom, unmapped, Simple child)' );
t_same( 6, Mobo_Core_Migration_Quarantine::count(), '5x: 6 marks remain' );
$again = t_priv( 'reprove_marked_mirror_failures', t_state() ); t_flush();
t_same( true, $again, '5y: second call is a no-op (done)' );
t_same( 6, Mobo_Core_Migration_Quarantine::count(), '5z: nothing else released' );
/* a mark added after the pass is left for the post-fence re-probe */
t_product( 3300, 5, H2, H1 ); t_mark( 3300, 'operational', 'mirror_failed', 'product_proof_failed_8' );
t_priv( 'reprove_marked_mirror_failures', t_state() ); t_flush();
t_same( true, Mobo_Core_Migration_Quarantine::is_marked( 3300 ), '5aa: once done, later marks wait for the post-fence re-probe' );

/* ======================================================================= [6] */
echo "[6] After the fence the old rule holds\n";
t_reset_world();
t_same( true, t_product( 401, 5, H2, H1 ), '6a: setup: hash-only drift' );
update_option( $O::FENCE_OPTION, $O::FENCE_VERSION ); t_flush();
t_same( false, Mobo_Core_Storage_Bridge::mirror_product_legacy_state( t_guid( 401 ), 401, false ), '6b: fenced: the bridge mirror refuses the same-revision Legacy hash' );
t_same( H1, (string) t_prow( 401 )['product_source_hash'], '6c: Custom (authoritative) hash unchanged' );
/* unmark_many: one list write, unknown ids ignored */
t_mark( 401, 'operational', 'mirror_failed', 'product_proof_failed_1' ); t_mark( 402, 'operational', 'mirror_failed', 'product_proof_failed_2' );
t_same( true, Mobo_Core_Migration_Quarantine::unmark_many( array( 401, 999999 ) ), '6d: unmark_many releases the listed marks' );
t_flush();
t_same( false, Mobo_Core_Migration_Quarantine::is_marked( 401 ), '6e: 401 released' );
t_same( true, Mobo_Core_Migration_Quarantine::is_marked( 402 ), '6f: 402 untouched' );

echo "\n{$GLOBALS['checks']} checks, {$GLOBALS['fails']} failures\n";
exit( $GLOBALS['fails'] > 0 ? 1 : 0 );
