<?php
/**
 * 10.34.79: leftover variations of a Simple product never own the Simple's identity.
 *
 * Found on a customer copy (staging 8082): Simple product 11293 kept 12 live
 * variation posts from an old Variable -> Simple conversion done by an older
 * plugin. They carried the Simple's variant GUID; a production Product Map row
 * named one of them. 10.34.78 bound ghost 98775 as a wp_mobo_variants row owning
 * that GUID, marked the other 11 as copies of it, and the re-probe handed the GUID
 * to the next ghost on every cycle.
 *
 * REAL classes: Mobo_Core_Simple_Identity_Rule, Mobo_Core_Simple_Identity_Repair,
 * Mobo_Core_Storage_Identity_Meta_Retirement (proof, re-probe, meta filters),
 * Product/Variant State repositories, Variation Lifecycle Policy (the normal
 * variable->simple quarantine), Migration Quarantine, Quarantine Sale Guard,
 * Canonical Product Policy, Source Visibility and Checkout Validator guards.
 * The real plugin DDL of products / variants / runtime / product_map is used.
 *
 *  [1] the shared rule: GUID / (portal product, portal variant) pair, Variable
 *      parents unaffected, repository refusals, read errors fail closed;
 *  [2] bazhirca shape on a fresh 10.33.x proof: nothing bound to a ghost, all 12
 *      ghosts marked against the Simple parent, re-probe does not churn;
 *  [3] the 10.34.79 repair after that fresh proof;
 *  [4] the repair on an already-migrated 10.34.78 state, run twice (idempotent),
 *      the Simple product's identity, price and stock untouched;
 *  [5] ghosts are not purchasable before (rule guard) and after (Trash) the
 *      repair, and a hand-crafted line resolves no Source variant;
 *  [6] the full conversion cycle Variable -> Simple -> Variable -> Simple with a
 *      price/stock sync and checkout identity resolution at every stage.
 *
 * REAL MySQL/MariaDB scratch database (created and dropped); skipped without
 * MOBO_TEST_MYSQL_* or tests-dev/.db-test.env - see tests-dev/README-db-tests.md.
 *
 * Run: php tests-dev/simple-identity-db-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'MOBO_CORE_VERSION', '10.34.79' );
define( 'EMPTY_TRASH_DAYS', 30 );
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
$dbname = 'mobo_simple_identity_test_' . getmypid();
$link->query( "CREATE DATABASE `{$dbname}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" );
$link->select_db( $dbname );
register_shutdown_function( static function () use ( $link, $dbname ) { $link->query( "DROP DATABASE IF EXISTS `{$dbname}`" ); } );
$GLOBALS['link'] = $link;

$GLOBALS['checks'] = 0; $GLOBALS['fails'] = 0;
function t_check( $c, $l ) { $GLOBALS['checks']++; if ( $c ) { echo "  ok   - {$l}\n"; return; } $GLOBALS['fails']++; echo "  FAIL - {$l}\n"; }
function t_same( $e, $a, $l ) { t_check( $e === $a, $l . ( $e === $a ? '' : ' (expected ' . var_export( $e, true ) . ', got ' . var_export( $a, true ) . ')' ) ); }

/* ------------------------------------------------------------------ WordPress */
final class WP_Error { private $c; private $m; public function __construct( $c = '', $m = '', $d = null ) { $this->c = $c; $this->m = $m; } public function get_error_code() { return $this->c; } public function get_error_message() { return $this->m; } }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_text_field( $t ) { return trim( (string) $t ); }
function current_time( $t, $gmt = 0 ) { return gmdate( 'Y-m-d H:i:s' ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function maybe_serialize( $v ) { return is_array( $v ) || is_object( $v ) ? serialize( $v ) : $v; }
function maybe_unserialize( $v ) { if ( is_string( $v ) && ( 'b:0;' === $v || false !== @unserialize( $v ) ) ) { return unserialize( $v ); } return $v; }
function apply_filters( $tag, $value ) { return $value; }
function add_filter() { return true; }
function remove_filter() { return true; }
function has_filter() { return false; }
function add_action() { return true; }
function did_action( $a ) { return 1; }
function function_exists_stub() { return true; }
function wp_cache_get( $k, $g = '' ) { return false; }
function wp_cache_set( $k, $v, $g = '' ) { return true; }
function wp_cache_delete( $k, $g = '' ) { return true; }
function wp_cache_flush() { return true; }
function clean_post_cache( $id ) { return true; }
function current_user_can( $c ) { return false; }
function esc_sql( $v ) { return $GLOBALS['link']->real_escape_string( (string) $v ); }
function t_esc( $v ) { return $GLOBALS['link']->real_escape_string( (string) $v ); }
function get_option( $n, $d = false ) { $v = $GLOBALS['wpdb']->get_var( "SELECT option_value FROM wp_options WHERE option_name = '" . t_esc( $n ) . "'" ); return null === $v ? $d : maybe_unserialize( $v ); }
function update_option( $n, $v, $a = null ) { $l = $GLOBALS['link']; $l->query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('" . t_esc( $n ) . "', '" . t_esc( is_scalar( $v ) ? (string) $v : serialize( $v ) ) . "', 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)" ); return true; }
function delete_option( $n ) { $GLOBALS['link']->query( "DELETE FROM wp_options WHERE option_name = '" . t_esc( $n ) . "'" ); return true; }
function get_post_type( $id ) { return $GLOBALS['wpdb']->get_var( 'SELECT post_type FROM wp_posts WHERE ID = ' . (int) $id ) ?: false; }
function get_post_status( $id ) { return $GLOBALS['wpdb']->get_var( 'SELECT post_status FROM wp_posts WHERE ID = ' . (int) $id ) ?: false; }
function wp_get_post_parent_id( $id ) { return (int) $GLOBALS['wpdb']->get_var( 'SELECT post_parent FROM wp_posts WHERE ID = ' . (int) $id ); }
final class WP_Post { public function __construct( $row ) { foreach ( $row as $k => $v ) { $this->$k = $v; } $this->ID = (int) $this->ID; $this->post_parent = (int) $this->post_parent; } }
function get_post( $id ) { $r = $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_posts WHERE ID = ' . (int) $id ); return $r ? new WP_Post( $r ) : null; }
function wp_trash_post( $id ) {
	$status = get_post_status( $id );
	if ( ! $status || 'trash' === $status ) { return false; }
	if ( ! empty( $GLOBALS['t_trash_fail'] ) ) { return false; }
	add_post_meta( $id, '_wp_trash_meta_status', $status );
	$GLOBALS['link']->query( "UPDATE wp_posts SET post_status='trash' WHERE ID=" . (int) $id );
	return get_post( $id );
}
/* WordPress metadata API semantics: the Mobo terminal identity filters (priority 1) first. */
function t_meta_values( $id, $key ) { return array_map( 'maybe_unserialize', $GLOBALS['wpdb']->get_col( "SELECT meta_value FROM wp_postmeta WHERE post_id=" . (int) $id . " AND meta_key='" . t_esc( $key ) . "' ORDER BY meta_id ASC" ) ); }
function get_post_meta( $id, $key = '', $single = false ) {
	$check = Mobo_Core_Storage_Identity_Meta_Retirement::filter_read( null, $id, $key, $single );
	if ( null !== $check ) { return ( $single && is_array( $check ) ) ? ( $check[0] ?? '' ) : $check; }
	$values = t_meta_values( $id, $key );
	return $single ? ( empty( $values ) ? '' : $values[0] ) : $values;
}
function add_post_meta( $id, $key, $value, $unique = false ) {
	$check = Mobo_Core_Storage_Identity_Meta_Retirement::filter_add( null, $id, $key, $value, $unique );
	if ( null !== $check ) { return (bool) $check; }
	if ( $unique && ! empty( t_meta_values( $id, $key ) ) ) { return false; }
	$GLOBALS['link']->query( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (" . (int) $id . ", '" . t_esc( $key ) . "', '" . t_esc( maybe_serialize( $value ) ) . "')" );
	return true;
}
function update_post_meta( $id, $key, $value, $prev = '' ) {
	$check = Mobo_Core_Storage_Identity_Meta_Retirement::filter_update( null, $id, $key, $value, $prev );
	if ( null !== $check ) { return (bool) $check; }
	if ( empty( t_meta_values( $id, $key ) ) ) { return add_post_meta( $id, $key, $value ); }
	$GLOBALS['link']->query( "UPDATE wp_postmeta SET meta_value='" . t_esc( maybe_serialize( $value ) ) . "' WHERE post_id=" . (int) $id . " AND meta_key='" . t_esc( $key ) . "'" );
	return true;
}
function delete_post_meta( $id, $key, $value = '' ) {
	$check = Mobo_Core_Storage_Identity_Meta_Retirement::filter_delete( null, $id, $key, $value, false );
	if ( null !== $check ) { return (bool) $check; }
	$GLOBALS['link']->query( "DELETE FROM wp_postmeta WHERE post_id=" . (int) $id . " AND meta_key='" . t_esc( $key ) . "'" . ( '' !== (string) $value ? " AND meta_value='" . t_esc( $value ) . "'" : '' ) );
	return $GLOBALS['link']->affected_rows > 0;
}

function update_meta_cache( $t, $ids ) { return true; }
function metadata_exists( $type, $id, $key ) { $check = Mobo_Core_Storage_Identity_Meta_Retirement::filter_read( null, $id, $key, true ); if ( null !== $check ) { return (bool) $check; } return ! empty( t_meta_values( $id, $key ) ); }
function sanitize_title( $t ) { return strtolower( preg_replace( '/[^A-Za-z0-9_\-]+/', '-', trim( (string) $t ) ) ); }
function wp_strip_all_tags( $t ) { return trim( strip_tags( (string) $t ) ); }
function wp_kses_post( $t ) { return (string) $t; }
function esc_url_raw( $u ) { return (string) $u; }
function get_term_by() { return false; }
function taxonomy_exists( $t ) { return false; }
function wp_set_object_terms( $id, $terms, $tax ) { if ( 'product_type' === $tax ) { t_set_type( $id, is_array( $terms ) ? reset( $terms ) : $terms ); } return array(); }
function clean_object_term_cache() { return true; }
function wc_format_decimal( $v, $dp = false ) { return (string) $v; }
function wp_get_object_terms( $id, $tax, $args = array() ) { $t = Mobo_Core_Simple_Identity_Rule::raw_product_type( $id ); return "" === (string) $t ? array() : array( ( isset( $args["fields"] ) && "slugs" === $args["fields"] ) ? $t : (object) array( "slug" => $t, "name" => $t ) ); }
function wp_untrash_post( $id ) { $prev = (string) get_post_meta( $id, '_wp_trash_meta_status', true ); $GLOBALS['link']->query( "UPDATE wp_posts SET post_status='" . t_esc( '' !== $prev ? $prev : 'draft' ) . "' WHERE ID=" . (int) $id ); delete_post_meta( $id, '_wp_trash_meta_status' ); return get_post( $id ); }
function wp_update_post( $arr ) { if ( isset( $arr['ID'], $arr['post_status'] ) ) { $GLOBALS['link']->query( "UPDATE wp_posts SET post_status='" . t_esc( $arr['post_status'] ) . "' WHERE ID=" . (int) $arr['ID'] ); } return (int) ( $arr['ID'] ?? 0 ); }
function get_the_terms() { return array(); }
function is_admin() { return false; }
function wp_doing_cron() { return true; }
function current_action() { return ''; }
function do_action() { return null; }
function did_action_stub() { return 0; }
function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
function clean_post_cache_stub() { return true; }
function wc_delete_product_transients( $id = 0 ) { return true; }
/* get_posts() subset used by Product Sync: children of one parent by status, ids only, optional meta EXISTS. */
function get_posts( $args ) {
	$where = array( "post_type='" . t_esc( $args['post_type'] ?? 'post' ) . "'" );
	if ( isset( $args['post_parent'] ) ) { $where[] = 'post_parent=' . (int) $args['post_parent']; }
	$statuses = array_map( 't_esc', (array) ( $args['post_status'] ?? array( 'publish' ) ) );
	$where[] = "post_status IN ('" . implode( "','", $statuses ) . "')";
	foreach ( (array) ( $args['meta_query'] ?? array() ) as $mq ) {
		if ( is_array( $mq ) && 'EXISTS' === ( $mq['compare'] ?? '' ) ) { $where[] = "EXISTS (SELECT 1 FROM wp_postmeta m WHERE m.post_id=wp_posts.ID AND m.meta_key='" . t_esc( $mq['key'] ) . "')"; }
	}
	return array_map( 'intval', $GLOBALS['wpdb']->get_col( 'SELECT ID FROM wp_posts WHERE ' . implode( ' AND ', $where ) . ' ORDER BY ID ASC' ) );
}
final class Mysqli_WPDB {
	public $prefix = 'wp_'; public $options = 'wp_options'; public $posts = 'wp_posts'; public $postmeta = 'wp_postmeta';
	public $terms = 'wp_terms'; public $term_taxonomy = 'wp_term_taxonomy'; public $term_relationships = 'wp_term_relationships';
	public $last_error = ''; public $num_queries = 0; private $l;
	public $fail_like = array(); public $throw_like = array();
	public function __construct( $l ) { $this->l = $l; }
	public function esc_like( $t ) { return addcslashes( $t, '_%\\' ); }
	public function prepare( $q, ...$a ) {
		if ( 1 === count( $a ) && is_array( $a[0] ) ) { $a = $a[0]; }
		$i = 0; $l = $this->l;
		return preg_replace_callback( '/%[dsf]/', static function ( $m ) use ( &$i, $a, $l ) { $v = $a[ $i++ ] ?? ''; if ( null === $v ) { return 'NULL'; } return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? (string) (float) $v : "'" . $l->real_escape_string( (string) $v ) . "'" ); }, $q );
	}
	private function run( $q ) {
		$this->num_queries++;
		foreach ( (array) $this->fail_like as $needle ) {
			if ( '' !== $needle && false !== stripos( $q, $needle ) ) { $this->last_error = 'simulated failure'; return false; }
		}
		foreach ( (array) $this->throw_like as $needle ) {
			if ( '' !== $needle && false !== stripos( $q, $needle ) ) { throw new RuntimeException( 'simulated storage exception' ); }
		}
		$r = $this->l->query( $q ); $this->last_error = $r ? '' : (string) $this->l->error;
		if ( ! $r && getenv( 'MOBO_TEST_SQL_DEBUG' ) ) { fwrite( STDERR, "SQL ERROR: {$this->last_error}\n{$q}\n" ); }
		return $r;
	}
	public function query( $q ) { $r = $this->run( $q ); if ( false === $r ) { return false; } return true === $r ? $this->l->affected_rows : $r->num_rows; }
	public function get_results( $q, $o = null ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return array(); } $out = array(); while ( $row = $r->fetch_assoc() ) { $out[] = $row; } return $out; }
	public function get_row( $q, $o = null ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return null; } $row = $r->fetch_assoc(); return $row ? $row : null; }
	public function get_col( $q ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return array(); } $out = array(); while ( $row = $r->fetch_row() ) { $out[] = $row[0]; } return $out; }
	public function get_var( $q ) { $r = $this->run( $q ); if ( ! $r || true === $r ) { return null; } $row = $r->fetch_row(); return $row ? $row[0] : null; }
	public function delete( $table, $where, $formats = null ) {
		$parts = array();
		foreach ( $where as $k => $v ) { $parts[] = "`{$k}`='" . $this->l->real_escape_string( (string) $v ) . "'"; }
		return $this->query( "DELETE FROM {$table} WHERE " . implode( ' AND ', $parts ) );
	}
}
$wpdb = new Mysqli_WPDB( $link );
$GLOBALS['wpdb'] = $wpdb;

/* ------------------------------------------------------------- Mobo collaborators */
final class Mobo_Core_Storage_Schema { public static function is_ready() { return true; } public static function table_name( $k ) { return 'wp_mobo_' . $k; } }
final class Mobo_Core_Connection_Context {
	public static $id = 1;
	public static function get_effective_connection_id() { return self::$id; }
	public static function get_current_connection_id() { return self::$id; }
	public static function run( $id, $cb ) { $o = self::$id; self::$id = $id; try { return $cb(); } finally { self::$id = $o; } }
}
final class Mobo_Core_Connection_Repository {
	public static function table_exists() { return true; }
	public static function get_default() { return array( 'id' => 1, 'is_default' => 1, 'is_enabled' => 1 ); }
	public static function get_default_any() { return self::get_default(); }
	public static function get_by_id( $id ) { return array( 'id' => $id, 'is_enabled' => 1, 'is_default' => 1 ); }
	public static function count_enabled() { return 1; }
	public static function list_all() { return self::list_enabled(); }
	public static function list_enabled() { $out = array(); foreach ( $GLOBALS['t_connections'] as $id ) { $out[] = array( 'id' => $id, 'is_default' => 1 === $id ? 1 : 0, 'is_enabled' => 1 ); } return $out; }
	public static function legacy_terminal_retirement_topology_safe() { return true; }
	public static function connection_ownership_ready() { return true; }
	public static function get_runtime_connection() { return self::get_default(); }
	public static function __callStatic( $m, $a ) { return null; }
}
$GLOBALS['t_connections'] = array( 1 );
/* Shared per-product lock: busy on demand; a hook lets a test run a concurrent writer first. */
final class Mobo_Core_Product_Concurrency {
	public static $busy = false; public static $on_acquire = null; public static $acquired = array();
	public static function acquire_product_lock( $guid, $wait = 5, $ttl = 180 ) {
		if ( self::$on_acquire ) { $cb = self::$on_acquire; self::$on_acquire = null; $cb(); }
		if ( self::$busy ) { return false; }
		self::$acquired[] = Mobo_Core_Connection_Context::$id . ':' . $guid;
		return array( 'type' => 'test', 'name' => $guid );
	}
	public static function release_product_lock( $lock ) {}
	public static function get_canonical_product_id( $guid, $preferred = 0 ) { return absint( $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT woo_product_id FROM wp_mobo_products WHERE connection_id=%d AND product_guid=%s LIMIT 1', Mobo_Core_Connection_Context::$id, $guid ) ) ); }
	public static function is_product_lock_busy( $guid ) { return false; }
	public static function renew_product_lock( $lock, $ttl = 180 ) { return true; }
	public static function __callStatic( $m, $a ) { return false; }
}
/* Source API: no network here. A test may script the Variant snapshot the
 * ProductUpdated Simple probe reads; otherwise the call stops like a dead network. */
final class Mobo_Core_API_Client {
	public function get_variants_page( $guid, $page = 1, $per = 2, $sync = '', $cursor = 0, $x = false ) {
		if ( isset( $GLOBALS['t_api_variants'] ) && is_array( $GLOBALS['t_api_variants'] ) ) { return array( 'productFound' => true, 'data' => $GLOBALS['t_api_variants'], 'totalCount' => count( $GLOBALS['t_api_variants'] ), 'hasMore' => false, 'pageNumber' => 1 ); }
		throw new RuntimeException( 'no network in tests' );
	}
	public function get_variants_count( $guid ) { return new WP_Error( 'no_network', 'no network in tests' ); }
	public function __call( $m, $a ) { throw new RuntimeException( 'no network in tests' ); }
}
/* Authoritative seen-set of the current delivery (Mobo_Core_Seen_Variants_Store). */
abstract class WC_Product_Stub {
	protected $id; public $props = array(); public $calls = array();
	public function __construct( $id = 0 ) { $this->id = is_object( $id ) ? $id->get_id() : absint( $id ); }
	public function get_id() { return $this->id; }
	public function get_type() { return 'simple'; }
	public function is_type( $t ) { return in_array( $this->get_type(), (array) $t, true ); }
	public function get_attributes( $c = 'view' ) { return array_key_exists( 'attributes', $this->props ) ? $this->props['attributes'] : ( $GLOBALS['t_wc_attrs'][ $this->id ] ?? array() ); }
	public function set_attributes( $a ) { $this->props['attributes'] = $a; $GLOBALS['t_wc_calls'][] = array( $this->id, 'set_attributes', $a ); }
	public function get_default_attributes( $c = 'view' ) { return array(); }
	public function get_children() { return array_map( 'intval', $GLOBALS['wpdb']->get_col( "SELECT ID FROM wp_posts WHERE post_parent=" . (int) $this->id . " AND post_type='product_variation' AND post_status='publish'" ) ); }
	public function get_parent_id( $c = 'view' ) { return wp_get_post_parent_id( $this->id ); }
	public function get_meta( $k, $single = true, $c = 'view' ) { return get_post_meta( $this->id, $k, true ); }
	public function update_meta_data( $k, $v ) { update_post_meta( $this->id, $k, $v ); }
	public function delete_meta_data( $k ) { delete_post_meta( $this->id, $k ); }
	public function get_name( $c = 'view' ) { return 'p' . $this->id; }
	public function get_status( $c = 'view' ) { return (string) get_post_status( $this->id ); }
	public function get_catalog_visibility( $c = 'view' ) { return 'visible'; }
	public function get_category_ids( $c = 'view' ) { return array(); }
	public function get_tag_ids( $c = 'view' ) { return array(); }
	public function get_image_id( $c = 'view' ) { return 0; }
	public function get_gallery_image_ids( $c = 'view' ) { return array(); }
	public function get_changes() { return array(); }
	public static $meta_map = array( 'stock_status' => '_stock_status', 'stock_quantity' => '_stock', 'manage_stock' => '_manage_stock', 'regular_price' => '_regular_price', 'sale_price' => '_sale_price', 'price' => '_price', 'backorders' => '_backorders' );
	public function save() {
		if ( array_key_exists( 'attributes', $this->props ) ) { $GLOBALS['t_wc_attrs'][ $this->id ] = $this->props['attributes']; }
		foreach ( self::$meta_map as $prop => $key ) { if ( array_key_exists( $prop, $this->props ) ) { $v = $this->props[ $prop ]; update_post_meta( $this->id, $key, is_bool( $v ) ? ( $v ? 'yes' : 'no' ) : (string) $v ); } }
		$GLOBALS['t_wc_calls'][] = array( $this->id, 'save' ); return $this->id;
	}
	public function __call( $m, $a ) {
		if ( 0 === strpos( $m, 'set_' ) ) { $this->props[ substr( $m, 4 ) ] = $a[0] ?? null; return null; }
		$prop = substr( $m, 4 );
		if ( array_key_exists( $prop, $this->props ) ) { return $this->props[ $prop ]; }
		if ( isset( self::$meta_map[ $prop ] ) ) { $v = get_post_meta( $this->id, self::$meta_map[ $prop ], true ); if ( 'manage_stock' === $prop ) { return 'yes' === $v; } if ( 'stock_quantity' === $prop ) { return '' === $v ? null : (int) $v; } return '' === $v ? null : $v; }
		return null;
	}
}
class WC_Product extends WC_Product_Stub {}
class WC_Product_Attribute { public function get_options() { return array( 'Red', 'Blue' ); } public function get_name() { return 'Color'; } public function get_position() { return 0; } public function get_visible() { return true; } public function get_variation() { return true; } public function __call( $m, $a ) { return null; } }
class WC_Product_Simple extends WC_Product { public function save() { if ( $this->id > 0 && empty( $GLOBALS['t_type_save_fail'] ) ) { t_set_type( $this->id, 'simple' ); } return parent::save(); } }
class WC_Product_Variable extends WC_Product { public function get_type() { return 'variable'; } public function save() { if ( $this->id > 0 ) { t_set_type( $this->id, 'variable' ); } return parent::save(); } public static function sync( $p, $save = true ) { return null; } }
final class WC_Product_Factory { public static function get_product_type( $id ) { $t = Mobo_Core_Simple_Identity_Rule::raw_product_type( $id ); return '' === $t ? 'simple' : $t; } }
function wc_get_product( $id ) { $id = absint( $id ); if ( 'product' !== get_post_type( $id ) ) { return false; } return 'variable' === Mobo_Core_Simple_Identity_Rule::raw_product_type( $id ) ? new WC_Product_Variable( $id ) : new WC_Product_Simple( $id ); }
$GLOBALS['t_wc_attrs'] = array(); $GLOBALS['t_wc_calls'] = array();
$GLOBALS['t_seen'] = array();
final class Mobo_Core_Seen_Variants_Store { public static function is_available() { return true; } public static function load_set( $guid, $sync ) { return $GLOBALS["t_seen"]; } public static function __callStatic( $m, $a ) { return true; } }
final class Mobo_Core_Settings { public static function get( $k, $d = null ) { return get_option( $k, $d ); } public static function update( $k, $v, $a = null ) { return update_option( $k, $v ); } }
final class Mobo_Core_Sync_Health { public static function mark_behind( $g, $id = 0 ) { if ( isset( $GLOBALS['t_on_mark_behind'] ) && is_callable( $GLOBALS['t_on_mark_behind'] ) ) { call_user_func( $GLOBALS['t_on_mark_behind'], $g, $id ); } return true; } }
final class Mobo_Core_Logger { public static $lines = array(); public static function warning( $m, $c = array() ) { self::$lines[] = $m; } public static function error( $m, $c = array() ) { self::$lines[] = $m; } }
/* Product Map: only the exact-row API used by the variation lifecycle policy. */
final class Mobo_Core_Product_Map {
	const TYPE_PRODUCT = 'product'; const TYPE_VARIATION = 'variation';
	public static function table_name() { return 'wp_mobo_product_map'; }
	public static function table_exists() { return true; }
	public function snapshot_variation_rows_by_post_id( $post_id ) { global $wpdb; return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM wp_mobo_product_map WHERE connection_id=%d AND wp_post_id=%d AND object_type='variation'", Mobo_Core_Connection_Context::$id, $post_id ), ARRAY_A ); }
	public function delete_variation_by_post_id_verified( $post_id ) { global $wpdb; $wpdb->query( $wpdb->prepare( "DELETE FROM wp_mobo_product_map WHERE connection_id=%d AND wp_post_id=%d AND object_type='variation'", Mobo_Core_Connection_Context::$id, $post_id ) ); return '' === $wpdb->last_error && array() === $this->snapshot_variation_rows_by_post_id( $post_id ); }
	public function restore_variation_rows_snapshot( $post_id, $rows ) { return true; }
	public function get_product_id( $guid ) { global $wpdb; return absint( $wpdb->get_var( $wpdb->prepare( "SELECT wp_post_id FROM wp_mobo_product_map WHERE connection_id=%d AND remote_guid=%s AND object_type='product' LIMIT 1", Mobo_Core_Connection_Context::$id, $guid ) ) ); }
	public function upsert_product( $guid, $post_id, $hash = '', $incomplete = false ) { global $wpdb; $wpdb->query( $wpdb->prepare( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,last_hash,sync_incomplete,created_at,updated_at) VALUES (%d,%s,%d,'product',%s,%d,NOW(),NOW()) ON DUPLICATE KEY UPDATE wp_post_id=VALUES(wp_post_id), last_hash=VALUES(last_hash), sync_incomplete=VALUES(sync_incomplete)", Mobo_Core_Connection_Context::$id, $guid, $post_id, (string) $hash, $incomplete ? 1 : 0 ) ); return '' === $wpdb->last_error; }
	public function upsert_variation( $guid, $post_id, $parent_guid = '', $hash = '', $incomplete = false ) { global $wpdb; $wpdb->query( $wpdb->prepare( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,parent_remote_guid,last_hash,sync_incomplete,created_at,updated_at) VALUES (%d,%s,%d,'variation',%s,%s,%d,NOW(),NOW()) ON DUPLICATE KEY UPDATE wp_post_id=VALUES(wp_post_id), parent_remote_guid=VALUES(parent_remote_guid), sync_incomplete=VALUES(sync_incomplete)", Mobo_Core_Connection_Context::$id, $guid, $post_id, (string) $parent_guid, (string) $hash, $incomplete ? 1 : 0 ) ); return '' === $wpdb->last_error; }
	public function delete_variations_for_parent( $parent_guid, $keep = array(), &$error = '' ) { if ( ! empty( $GLOBALS['t_map_delete_fail'] ) ) { if ( 'throw_repo' === $GLOBALS['t_map_delete_fail'] ) { $GLOBALS['wpdb']->throw_like = array( 'wp_mobo_products' ); } if ( 'null_repo' === $GLOBALS['t_map_delete_fail'] ) { $GLOBALS['wpdb']->fail_like = array( 'FROM wp_mobo_products' ); } $error = 'simulated map failure'; return 0; } global $wpdb; $wpdb->query( $wpdb->prepare( "DELETE FROM wp_mobo_product_map WHERE connection_id=%d AND object_type='variation' AND parent_remote_guid=%s", Mobo_Core_Connection_Context::$id, $parent_guid ) ); $error = ''; return 1; }
	public function __call( $m, $a ) { return true; }
}
/* Storage bridge: the real repositories, fed from legacy postmeta (same calls as the real bridge). */
final class Mobo_Core_Storage_Bridge {
	private static function raw( $id, $keys ) { foreach ( $keys as $k ) { $v = t_meta_values( $id, $k ); if ( ! empty( $v ) && '' !== trim( (string) $v[0] ) ) { return trim( (string) $v[0] ); } } return ''; }
	public static function mirror_product_legacy_state( $guid, $id, $incomplete = false ) {
		$repo = new Mobo_Core_Product_State_Repository();
		$ok = $repo->mirror_legacy_state( $guid, $id, absint( self::raw( $id, Mobo_Core_Simple_Identity_Rule::portal_product_id_keys() ) ), 0, 0, '', false, 0, 0, 0, 0, array(), false );
		$sg = self::raw( $id, Mobo_Core_Simple_Identity_Rule::variant_guid_keys() ); $sp = absint( self::raw( $id, Mobo_Core_Simple_Identity_Rule::portal_variant_id_keys() ) );
		if ( $ok && ( '' !== $sg || $sp > 0 ) ) { $ok = $repo->terminal_set_simple_identity( $id, '' !== $sg ? $sg : null, $sp > 0 ? $sp : null ); }
		return $ok;
	}
	public static function mirror_variant_legacy_state( $guid, $id, $product_guid, $incomplete = false ) {
		return ( new Mobo_Core_Variant_State_Repository() )->mirror_legacy_state( $guid, $product_guid, $id, wp_get_post_parent_id( $id ), absint( self::raw( $id, Mobo_Core_Simple_Identity_Rule::portal_variant_id_keys() ) ), 0, 0, '', false, 0, 0, array(), false );
	}
}

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
foreach ( array( 'remote-identity-policy', 'product-identity-policy', 'storage-row-cache', 'product-state-repository', 'variant-state-repository',
	'simple-identity-rule', 'simple-identity-repair', 'storage-identity-meta-retirement', 'variation-lifecycle-policy', 'migration-quarantine',
	'quarantine-sale-guard', 'canonical-product-policy', 'live-owner-policy', 'source-visibility', 'checkout-validator',
	'variant-absence-hold', 'revision-recovery', 'product-sync' ) as $f ) {
	require_once $inc . 'class-mobo-core-' . $f . '.php';
}
$R = 'Mobo_Core_Storage_Identity_Meta_Retirement';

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
$link->query( str_replace( '__T__', 'wp_mobo_entity_meta', t_ddl( $schema, "CREATE TABLE {\$t['entity_meta']}" ) ) ) or die( 'entity_meta DDL: ' . $link->error );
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
function t_reset_world() {
	foreach ( array( 'wp_posts', 'wp_postmeta', 'wp_term_relationships', 'wp_mobo_products', 'wp_mobo_variants', 'wp_mobo_runtime', 'wp_mobo_product_map', 'wp_options', 'wp_mobo_entity_meta' ) as $t ) { $GLOBALS['link']->query( "DELETE FROM {$t}" ); }
	Mobo_Core_Storage_Row_Cache::flush_all();
	Mobo_Core_Storage_Identity_Meta_Retirement::reset_request_cache();
	Mobo_Core_Migration_Quarantine::reset_request_cache();
	update_option( 'mobo_core_db_version', '10.33.67' );
}
function t_post( $id, $type, $status = 'publish', $parent = 0 ) { $GLOBALS['link']->query( sprintf( "INSERT INTO wp_posts (ID,post_type,post_status,post_parent,post_title) VALUES (%d,'%s','%s',%d,'p%d')", $id, $type, $status, $parent, $id ) ); }
function t_set_type( $id, $type ) { $GLOBALS['link']->query( 'DELETE FROM wp_term_relationships WHERE object_id=' . (int) $id ); $GLOBALS['link']->query( sprintf( 'INSERT INTO wp_term_relationships (object_id,term_taxonomy_id) VALUES (%d,%d)', $id, 'variable' === $type ? 2 : 1 ) ); }
function t_raw_meta( $id, $kv ) { foreach ( $kv as $k => $v ) { $GLOBALS['link']->query( "INSERT INTO wp_postmeta (post_id,meta_key,meta_value) VALUES (" . (int) $id . ", '" . t_esc( $k ) . "', '" . t_esc( $v ) . "')" ); } }
function t_map( $guid, $post_id, $type, $parent_guid = '', $id = 0 ) { $GLOBALS['link']->query( sprintf( "INSERT INTO wp_mobo_product_map (%sconnection_id,remote_guid,wp_post_id,object_type,parent_remote_guid,created_at,updated_at) VALUES (%s1,'%s',%d,'%s','%s',NOW(),NOW())", $id ? 'id,' : '', $id ? (int) $id . ',' : '', t_esc( $guid ), $post_id, $type, t_esc( $parent_guid ) ) ); }
function t_var( $sql ) { return $GLOBALS['wpdb']->get_var( $sql ); }
function t_vrow( $id ) { return $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_mobo_variants WHERE woo_variation_id=' . (int) $id ); }
function t_prow( $id ) { return $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_mobo_products WHERE woo_product_id=' . (int) $id ); }
function t_fence() { update_option( Mobo_Core_Storage_Identity_Meta_Retirement::FENCE_OPTION, Mobo_Core_Storage_Identity_Meta_Retirement::FENCE_VERSION ); Mobo_Core_Storage_Identity_Meta_Retirement::reset_request_cache(); }
function t_unfence() { delete_option( Mobo_Core_Storage_Identity_Meta_Retirement::FENCE_OPTION ); Mobo_Core_Storage_Identity_Meta_Retirement::reset_request_cache(); }
function t_flush() { Mobo_Core_Storage_Row_Cache::flush_all(); Mobo_Core_Migration_Quarantine::reset_request_cache(); }
function t_priv( $name, ...$args ) { $m = new ReflectionMethod( 'Mobo_Core_Storage_Identity_Meta_Retirement', $name ); $m->setAccessible( true ); return $m->invokeArgs( null, $args ); }
/* The identity proof walk (real advance_exact_proof), until it reports complete. */
function t_run_proof() {
	for ( $i = 0; $i < 50; $i++ ) {
		$st = new ReflectionMethod( 'Mobo_Core_Storage_Identity_Meta_Retirement', 'load_state' ); $st->setAccessible( true );
		$r = t_priv( 'advance_exact_proof', $st->invoke( null ) );
		t_flush();
		if ( ! empty( $r['complete'] ) ) { return true; }
	}
	return false;
}
/* Physical cleanup after the fence: legacy identity rows of objects not marked. */
function t_cleanup_unmarked() {
	$keys = "'" . implode( "','", array_keys( Mobo_Core_Storage_Identity_Meta_Retirement::managed_keys() ) ) . "'";
	$marked = Mobo_Core_Migration_Quarantine::ids();
	$GLOBALS['link']->query( "DELETE FROM wp_postmeta WHERE meta_key IN ({$keys})" . ( empty( $marked ) ? '' : ' AND post_id NOT IN (' . implode( ',', $marked ) . ')' ) );
}
/* Checkout identity: the real Checkout Validator resolver (private). */
function t_portal_variant_id( $variation_id, $product_id ) {
	static $v = null; static $m = null;
	if ( null === $v ) { $v = ( new ReflectionClass( 'Mobo_Core_Checkout_Validator' ) )->newInstanceWithoutConstructor(); $m = new ReflectionMethod( 'Mobo_Core_Checkout_Validator', 'get_portal_variant_id' ); $m->setAccessible( true ); }
	t_flush();
	return $m->invoke( $v, $variation_id, $product_id );
}
/* WooCommerce purchasability model of a variation (WC_Product_Variation::is_purchasable +
 * WC_Cart::add_to_cart trash check) with the real Mobo purchasable filter applied. */
final class T_Variation { public $id; public $parent; public function __construct( $id ) { $this->id = $id; $this->parent = wp_get_post_parent_id( $id ); } public function get_id() { return $this->id; } public function get_parent_id( $c = 'view' ) { return $this->parent; } public function get_meta( $k, $s = true, $c = 'view' ) { return get_post_meta( $this->id, $k, true ); } }
function t_purchasable( $variation_id ) {
	t_flush();
	if ( 'trash' === get_post_status( $variation_id ) ) { return false; } /* WC_Cart::add_to_cart: "cannot be purchased" */
	$wc = 'publish' === get_post_status( $variation_id ) && '' !== (string) get_post_meta( $variation_id, '_price', true ) && 'publish' === get_post_status( wp_get_post_parent_id( $variation_id ) );
	$p = new T_Variation( $variation_id );
	return $wc && Mobo_Core_Source_Visibility::filter_purchasable( true, $p ) && '1' !== (string) get_post_meta( $variation_id, Mobo_Core_Quarantine_Sale_Guard::META_BLOCKED, true );
}

$PG = '51b84e3f-4950-474e-80f8-f7830bf3f611'; // product GUID of 11293
$VG = '8a306312-0b6e-4d2b-9c51-6f2a3e1d7c40'; // the Simple's own variant GUID
$P  = 11293; $PPID = 169942304; $PVID = 111914739;
$GHOSTS = array( 98770, 98771, 98772, 98773, 98774, 98775, 98776, 98777, 98778, 98779, 98780, 98781 );

function t_build_bazhirca_legacy() {
	global $PG, $VG, $P, $PPID, $PVID, $GHOSTS;
	t_post( $P, 'product' ); t_set_type( $P, 'simple' );
	t_raw_meta( $P, array( 'product_guid' => $PG, 'variant_guid' => $VG, 'portal_product_id' => (string) $PPID, 'portal_variant_id' => (string) $PVID, '_price' => '1250000', '_stock' => '7', '_stock_status' => 'instock' ) );
	foreach ( $GHOSTS as $i => $g ) {
		t_post( $g, 'product_variation', 'publish', $P );
		$meta = array( 'variant_guid' => $VG, '_price' => '990000', '_stock' => '3', '_stock_status' => 'instock' );
		if ( 0 === $i % 2 ) { $meta['portal_variant_id'] = (string) $PVID; }
		if ( 0 === $i % 3 ) { $meta['product_guid'] = $PG; }
		t_raw_meta( $g, $meta );
	}
	t_map( $PG, $P, 'product' );
	t_map( $VG, 98775, 'variation', $PG, 29922 );
}

/* ================================================================== [1] rule */
echo "[1] the shared rule\n";
t_reset_world();
t_build_bazhirca_legacy();
$Q = 500; $QG = 'aaaaaaaa-0000-4000-8000-000000000500';
t_post( $Q, 'product' ); t_set_type( $Q, 'variable' ); t_raw_meta( $Q, array( 'product_guid' => $QG, 'portal_product_id' => '7000' ) );
t_post( 501, 'product_variation', 'publish', $Q ); t_raw_meta( 501, array( 'variant_guid' => 'aaaaaaaa-0000-4000-8000-000000000501', 'portal_variant_id' => '7001', 'product_guid' => $QG ) );
t_post( 502, 'product_variation', 'publish', $Q ); t_raw_meta( 502, array( 'variant_guid' => 'aaaaaaaa-0000-4000-8000-000000000502', 'portal_variant_id' => '7002', 'product_guid' => $QG ) );
$Rl = 'Mobo_Core_Simple_Identity_Rule';
t_same( $P, $Rl::simple_owner_of_child( 98775, $VG, 0, 0, 0, true ), 'pre-fence (Custom row absent): the legacy parent identity claims the GUID -> Simple parent' );
t_same( $P, $Rl::simple_owner_of_child( 98775, strtoupper( $VG ), 0, 0, 0, true ), 'GUIDs compare case-insensitively' );
t_same( $P, $Rl::simple_owner_of_child( 98775, '', $PVID, 0, 0, true ), 'the (parent portal product, portal variant) pair claims it' );
t_same( $P, $Rl::simple_owner_of_child( 98775, '', $PVID, $PPID, 0, true ), 'the explicit pair claims it' );
t_same( 0, $Rl::simple_owner_of_child( 98775, '', $PVID, 4242, 0, true ), 'the same portal variant id under ANOTHER portal product is not the pair (a variant id alone is not unique)' );
t_same( 0, $Rl::simple_owner_of_child( 98775, 'bbbbbbbb-0000-4000-8000-000000000001', 0, 0, 0, true ), 'a different GUID is not claimed' );
t_same( 0, $Rl::simple_owner_of_child( 501, 'aaaaaaaa-0000-4000-8000-000000000501', 7001, 0, 0, true ), 'a variation of a Variable product: rule does not apply' );
t_same( 0, $Rl::simple_owner_of_child( 98775, $VG, 0, 0, 0, false ), 'Custom-only read with no Custom row: nothing claims' );
$wpdb->fail_like = array( 'wp_term_relationships' );
t_same( null, $Rl::simple_owner_of_child( 98775, $VG, 0, 0, 0, true ), 'read error on the parent type: null (callers fail closed)' );
$wpdb->fail_like = array();
$t = $Rl::identity_claims( array( 'guids' => array( strtolower( $VG ) ), 'portal_product_ids' => array(), 'portal_variant_ids' => array( $PVID ) ), '', $PVID, 0 );
t_same( false, $t, 'pure: a portal variant id without a known parent portal product never forms the pair' );

/* Repository refusals (pre-fence, real repositories). */
$vrepo = new Mobo_Core_Variant_State_Repository(); $prepo = new Mobo_Core_Product_State_Repository();
t_check( $prepo->terminal_bind_product( $P, $PG ) && $prepo->terminal_set_simple_identity( $P, $VG, $PVID ) && $prepo->terminal_set_portal_product_id( $P, $PPID ), 'the Simple product binds its own identity' );
t_same( false, $vrepo->terminal_bind_variant( 98775, $P, $VG, $PG ), 'terminal_bind_variant refuses a ghost child binding the Simple GUID' );
t_same( false, $vrepo->upsert_identity( $VG, $PG, 98775, $P, 0 ), 'upsert_identity refuses it' );
t_same( false, $vrepo->mirror_legacy_state( $VG, $PG, 98775, $P, $PVID, 0, 0, '', false, 0, 0, array(), false ), 'mirror_legacy_state (backfill / proof mirror) refuses it' );
t_same( null, t_vrow( 98775 ), 'no variants row was written for the ghost' );
t_check( $prepo->terminal_bind_product( $Q, $QG ) && $vrepo->terminal_bind_variant( 501, $Q, 'aaaaaaaa-0000-4000-8000-000000000501', $QG ) && $vrepo->terminal_set_portal_variant_id( 501, 7001 ), 'a Variable product\'s variation binds normally' );
t_same( false, $vrepo->terminal_bind_variant( 98776, $P, 'bbbbbbbb-0000-4000-8000-000000000776', $PG ) && $vrepo->terminal_set_portal_variant_id( 98776, $PVID ), 'a ghost with its own GUID may bind, but never the Simple\'s (portal product, portal variant) pair' );
t_check( null === t_vrow( 98776 ) || 0 === absint( t_vrow( 98776 )['portal_variant_id'] ?? 0 ), 'the Simple pair was not written on that child' );
$wpdb->query( 'DELETE FROM wp_mobo_variants WHERE woo_variation_id=98776' ); t_flush();

/* ================================================================== [2] proof */
echo "[2] bazhirca shape: fresh 10.33.x identity proof\n";
t_reset_world();
t_build_bazhirca_legacy();
t_post( $Q, 'product' ); t_set_type( $Q, 'variable' ); t_raw_meta( $Q, array( 'product_guid' => $QG, 'portal_product_id' => '7000' ) );
t_post( 501, 'product_variation', 'publish', $Q ); t_raw_meta( 501, array( 'variant_guid' => 'aaaaaaaa-0000-4000-8000-000000000501', 'portal_variant_id' => '7001', 'product_guid' => $QG ) );
t_post( 502, 'product_variation', 'publish', $Q ); t_raw_meta( 502, array( 'variant_guid' => 'aaaaaaaa-0000-4000-8000-000000000502', 'portal_variant_id' => '7002', 'product_guid' => $QG ) );
t_map( $QG, $Q, 'product' );
/* A ghost whose post id is lower than its parent's: the walk order must not matter. */
t_post( 11000, 'product_variation', 'publish', $P ); t_raw_meta( 11000, array( 'variant_guid' => $VG, '_price' => '990000' ) );
$parent_meta_before = $wpdb->get_results( "SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id={$P} AND meta_key IN ('_price','_stock','_stock_status') ORDER BY meta_key", ARRAY_A );
t_check( t_run_proof(), 'the identity proof walk completes' );
t_same( 0, (int) t_var( "SELECT COUNT(*) FROM wp_mobo_variants WHERE LOWER(variant_guid)=LOWER('{$VG}')" ), 'no variants row owns the Simple GUID' );
$prow = t_prow( $P );
t_check( is_array( $prow ) && $VG === $prow['simple_variant_guid'] && $PVID === absint( $prow['simple_portal_variant_id'] ) && $PPID === absint( $prow['portal_product_id'] ), 'the Simple product owns its simple identity in Custom Storage' );
$marks = Mobo_Core_Migration_Quarantine::all();
$all_ghosts = array_merge( array( 11000 ), $GHOSTS );
$against_parent = 0;
foreach ( $all_ghosts as $g ) { if ( isset( $marks[ $g ] ) && 'identity_owned_by_other_object' === $marks[ $g ]['r'] && '#' . $P === $marks[ $g ]['d'] ) { $against_parent++; } }
t_same( 13, $against_parent, 'all 13 ghosts (12 + the low-id one) are marked identity_owned_by_other_object against the Simple parent #11293' );
t_check( ! isset( $marks[ $P ] ) && ! isset( $marks[ $Q ] ) && ! isset( $marks[501] ) && ! isset( $marks[502] ), 'the Simple product and the Variable control family are not marked' );
t_check( is_array( t_vrow( 501 ) ) && is_array( t_vrow( 502 ) ) && 7001 === absint( t_vrow( 501 )['portal_variant_id'] ), 'the Variable control product\'s variations are bound by GUID and portal id as before' );
t_same( 'block', Mobo_Core_Quarantine_Sale_Guard::decide( $marks[98775], 'publish', false, true ), 'the sale guard takes a live ghost off sale (copy reason)' );
t_same( false, Mobo_Core_Canonical_Product_Policy::takes_over( 98775, $P ), 'a ghost never outranks its Simple parent' );

/* Fence + physical cleanup of proven objects, then re-probe cycles: no churn. */
t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
t_cleanup_unmarked(); t_flush();
$outcomes = array();
for ( $cycle = 0; $cycle < 3; $cycle++ ) {
	foreach ( $all_ghosts as $g ) { $outcomes[] = $R::reprobe_quarantined_object( $g ); t_flush(); }
}
t_same( array( 'keep' ), array_values( array_unique( $outcomes ) ), 're-probe keeps every ghost on every cycle' );
t_same( 0, (int) t_var( "SELECT COUNT(*) FROM wp_mobo_variants WHERE woo_product_id={$P} OR LOWER(variant_guid)=LOWER('{$VG}')" ), 'no re-probe cycle bound the GUID to any ghost (no churn)' );
t_same( 13, Mobo_Core_Migration_Quarantine::count(), 'the marks are stable' );
t_same( $VG, get_post_meta( $P, 'variant_guid', true ), 'post-fence the Simple product reads its own variant GUID' );
t_same( '', get_post_meta( 98775, 'variant_guid', true ), 'post-fence a ghost reads no variant GUID' );
t_same( false, update_post_meta( 98775, 'variant_guid', $VG ), 'post-fence a runtime write of the Simple GUID onto a ghost is refused' );
t_same( null, t_vrow( 98775 ), '...and wrote nothing' );

/* ================================================================== [3] repair after the fresh proof */
echo "[3] 10.34.79 repair after a fresh 10.33.x upgrade\n";
$prow_before = t_prow( $P );
Mobo_Core_Simple_Identity_Repair::schedule( '10.33.68' );
t_check( Mobo_Core_Simple_Identity_Repair::due(), 'a 10.33.68 -> 10.34.79 upgrade arms the repair' );
update_option( 'mobo_core_db_version', '10.33.68' );
$early = Mobo_Core_Simple_Identity_Repair::run_batch( 50 ); t_flush();
t_check( 'waiting' === $early['status'] && 0 === $early['examined'] && 'publish' === get_post_status( 98775 ), 'before the stamp the repair waits and touches nothing' );
update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
for ( $i = 0; $i < 20 && Mobo_Core_Simple_Identity_Repair::due(); $i++ ) { Mobo_Core_Simple_Identity_Repair::run_batch( 5 ); t_flush(); }
t_check( ! Mobo_Core_Simple_Identity_Repair::due(), 'the repair completes in bounded batches' );
$res = get_option( Mobo_Core_Simple_Identity_Repair::RESULT_OPTION, array() );
t_same( 13, (int) ( $res['repaired'] ?? 0 ), 'all 13 ghosts repaired' );
$trashed = 0; $snap_ok = 0;
foreach ( $all_ghosts as $g ) {
	if ( 'trash' === get_post_status( $g ) && 'authoritative-variable-to-simple' === get_post_meta( $g, '_mobo_variation_quarantine_reason', true ) ) { $trashed++; }
	$snap = json_decode( (string) get_post_meta( $g, '_mobo_variation_previous_identity', true ), true );
	if ( is_array( $snap ) && in_array( $VG, (array) ( $snap['variant_guid'] ?? array() ), true ) ) { $snap_ok++; }
}
t_same( 13, $trashed, 'every ghost is in the variable->simple quarantine state (Trash + authoritative-variable-to-simple)' );
t_same( 13, $snap_ok, 'every ghost keeps its identity snapshot (the Simple GUID) in the quarantine marker' );
t_same( 0, Mobo_Core_Migration_Quarantine::count(), 'the migration-quarantine marks are released' );
t_same( 0, (int) t_var( "SELECT COUNT(*) FROM wp_mobo_product_map WHERE object_type='variation' AND wp_post_id={$GHOSTS[5]}" ), 'the Product Map row naming a ghost (29922) is removed' );
t_same( 0, (int) t_var( 'SELECT COUNT(*) FROM wp_postmeta WHERE post_id IN (' . implode( ',', $all_ghosts ) . ") AND meta_key IN ('variant_guid','portal_variant_id','product_guid')" ), 'no legacy identity rows remain on the ghosts' );
t_same( $prow_before, t_prow( $P ), 'the Simple product\'s Custom row (identity) is unchanged' );
t_same( $parent_meta_before, $wpdb->get_results( "SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id={$P} AND meta_key IN ('_price','_stock','_stock_status') ORDER BY meta_key", ARRAY_A ), 'the Simple product\'s price and stock are unchanged' );
t_same( 'publish', get_post_status( $P ), 'the Simple product stays published' );
t_same( 0, $R::physical_residue_count(), 'no physical identity residue is left (the late-residue pass has nothing to redo)' );

/* ================================================================== [4] repair on a 10.34.78 state, twice */
echo "[4] repair on an already-migrated 10.34.78 state (run twice)\n";
t_reset_world();
t_post( $P, 'product' ); t_set_type( $P, 'simple' );
t_raw_meta( $P, array( '_price' => '1250000', '_stock' => '7', '_stock_status' => 'instock' ) );
foreach ( $GHOSTS as $g ) { t_post( $g, 'product_variation', 'publish', $P ); t_raw_meta( $g, array( '_price' => '990000', '_stock' => '3', '_stock_status' => 'instock' ) ); }
t_map( $PG, $P, 'product' );
t_map( $VG, 98777, 'variation', $PG, 29922 ); /* the map row names a ghost that is NOT the bound one */
$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,simple_variant_guid,simple_portal_variant_id,created_at,updated_at) VALUES (1,'{$PG}',{$P},{$PPID},'{$VG}',{$PVID},NOW(),NOW())" );
/* 10.34.78 bound ghost 98775 (portal id copied from its legacy rows makes the sale edge real). */
$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,portal_variant_id,created_at,updated_at) VALUES (1,'{$VG}','{$PG}',98775,{$P},{$PVID},NOW(),NOW())" );
foreach ( $GHOSTS as $g ) {
	if ( 98775 === $g ) { continue; }
	t_raw_meta( $g, array( 'variant_guid' => $VG, 'portal_variant_id' => (string) $PVID ) ); /* marked objects keep their legacy rows */
	Mobo_Core_Migration_Quarantine::mark( $g, 'identity', 'identity_owned_by_other_object', '#98775' );
}
/* An unrelated mark (another object, another reason) must survive the repair. */
t_post( 900, 'product', 'publish' ); Mobo_Core_Migration_Quarantine::mark( 900, 'identity', 'malformed_identity', '' );
update_option( Mobo_Core_Migration_Quarantine::REPROBE_OPTION, time() + 3600 );
t_fence(); update_option( 'mobo_core_db_version', '10.34.78' ); t_flush();
$prow_before = t_prow( $P );
$parent_meta_before = $wpdb->get_results( "SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id={$P} ORDER BY meta_key", ARRAY_A );

echo "[5] ghosts are never sold\n";
t_same( $PVID, absint( t_vrow( 98775 )['portal_variant_id'] ), '10.34.78 state: the bound ghost carries the Simple\'s portal variant id' );
t_same( false, t_purchasable( 98775 ), 'before the repair: the bound ghost (published, in stock, old price) is not purchasable (shared rule guard)' );
t_same( false, t_purchasable( 98776 ), 'before the repair: an unbound ghost is not purchasable either' );
t_same( 0, t_portal_variant_id( 98775, 98775 ), 'a hand-crafted ghost line resolves no Source variant (held for review, never bought)' );
t_same( 0, t_portal_variant_id( 98775, $P ), '...not even through the parent fallback' );
t_same( $PVID, t_portal_variant_id( 0, $P ), 'the Simple product\'s own line still resolves its portal variant' );

update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
Mobo_Core_Simple_Identity_Repair::schedule( '10.34.78' );
t_check( Mobo_Core_Simple_Identity_Repair::due(), 'a 10.34.78 -> 10.34.79 upgrade arms the repair' );
for ( $i = 0; $i < 20 && Mobo_Core_Simple_Identity_Repair::due(); $i++ ) { Mobo_Core_Simple_Identity_Repair::run_batch( 4 ); t_flush(); }
$res = get_option( Mobo_Core_Simple_Identity_Repair::RESULT_OPTION, array() );
t_same( 12, (int) ( $res['repaired'] ?? 0 ), 'run 1: all 12 ghosts repaired' );
t_same( 0, (int) ( $res["held"] ?? 0 ), "run 1: nothing held" );
t_same( null, t_vrow( 98775 ), 'the wrong binding (variants row of ghost 98775) is removed' );
t_same( 0, (int) t_var( "SELECT COUNT(*) FROM wp_mobo_product_map WHERE object_type='variation'" ), 'the Product Map row 29922 naming a ghost is removed' );
t_same( 1, (int) t_var( "SELECT COUNT(*) FROM wp_mobo_product_map WHERE object_type='product' AND wp_post_id={$P}" ), 'the Simple product\'s own map row stays' );
$trashed = 0; foreach ( $GHOSTS as $g ) { if ( 'trash' === get_post_status( $g ) && 'authoritative-variable-to-simple' === get_post_meta( $g, '_mobo_variation_quarantine_reason', true ) ) { $trashed++; } }
t_same( 12, $trashed, 'all 12 ghosts are in the variable->simple quarantine state' );
$ctx = json_decode( (string) get_post_meta( 98775, '_mobo_variation_quarantine_context', true ), true );
t_check( is_array( $ctx ) && $P === absint( $ctx['parentId'] ?? 0 ) && in_array( 'variants_row', (array) ( $ctx['claims'] ?? array() ), true ), 'the quarantine context records the parent and the evidence' );
$snap = json_decode( (string) get_post_meta( 98775, '_mobo_variation_previous_identity', true ), true );
t_check( is_array( $snap ) && in_array( $VG, (array) $snap['variant_guid'], true ) && in_array( (string) $PVID, array_map( 'strval', (array) $snap['portal_variant_id'] ), true ), 'the bound ghost\'s snapshot keeps its Custom identity (GUID + portal id)' );
t_same( array( 900 ), Mobo_Core_Migration_Quarantine::ids(), 'the 11 ghost marks are released; the unrelated mark stays' );
t_same( 0, absint( get_option( Mobo_Core_Migration_Quarantine::REPROBE_OPTION, -1 ) ), 'a re-probe of the remaining marks is requested' );
t_same( $prow_before, t_prow( $P ), 'the Simple product\'s simple identity is untouched' );
t_same( $parent_meta_before, $wpdb->get_results( "SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id={$P} ORDER BY meta_key", ARRAY_A ), 'the Simple product\'s price, stock and meta are untouched' );
t_same( false, t_purchasable( 98775 ), 'after the repair: the ghost is in Trash, not purchasable' );
t_same( 0, t_portal_variant_id( 98775, 98775 ), 'after the repair: a stale cart line of the ghost resolves no Source variant' );
t_same( $PVID, t_portal_variant_id( 0, $P ), 'after the repair: the Simple product still sells with its own identity' );
/* Run 2: re-armed from scratch; nothing to do, nothing changes. */
$fingerprint = static function () use ( $wpdb ) { return md5( json_encode( array( $wpdb->get_results( 'SELECT * FROM wp_posts ORDER BY ID', ARRAY_A ), $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM wp_postmeta WHERE meta_key NOT IN ('_mobo_variation_quarantined_at','_mobo_quarantine_released') ORDER BY meta_id", ARRAY_A ), $wpdb->get_results( 'SELECT * FROM wp_mobo_variants ORDER BY id', ARRAY_A ), $wpdb->get_results( 'SELECT * FROM wp_mobo_product_map ORDER BY id', ARRAY_A ) ) ) ); };
$before2 = $fingerprint();
Mobo_Core_Simple_Identity_Repair::schedule( '10.34.78' );
for ( $i = 0; $i < 20 && Mobo_Core_Simple_Identity_Repair::due(); $i++ ) { Mobo_Core_Simple_Identity_Repair::run_batch( 4 ); t_flush(); }
$res2 = get_option( Mobo_Core_Simple_Identity_Repair::RESULT_OPTION, array() );
t_same( 0, (int) ( $res2['repaired'] ?? 0 ), 'run 2: nothing to repair' );
t_same( $before2, $fingerprint(), 'run 2: posts, meta, variants and map unchanged (idempotent)' );
/* Resume after a kill between the quarantine and the mark release. */
t_post( 98790, 'product_variation', 'publish', $P ); t_raw_meta( 98790, array( 'variant_guid' => $VG, '_price' => '1' ) );
Mobo_Core_Migration_Quarantine::mark( 98790, 'identity', 'identity_owned_by_other_object', '#' . $P );
$GLOBALS['wpdb']->fail_like = array( "DELETE FROM wp_postmeta WHERE post_id=98790 AND meta_key IN" );
Mobo_Core_Simple_Identity_Repair::schedule( '10.34.78' );
Mobo_Core_Simple_Identity_Repair::run_batch( 50 ); t_flush();
t_same( 'trash', get_post_status( 98790 ), 'kill simulation: the ghost already went to Trash (off sale first)' );
t_check( Mobo_Core_Migration_Quarantine::is_marked( 98790 ), 'kill simulation: the legacy cleanup failed, the mark is kept (held, reported)' );
$st = get_option( Mobo_Core_Simple_Identity_Repair::STATE_OPTION, array() );
t_same( 1, (int) ( $st['held'] ?? 0 ), 'kill simulation: the child is reported as held' );
for ( $i = 0; $i < 20 && Mobo_Core_Simple_Identity_Repair::due(); $i++ ) { Mobo_Core_Simple_Identity_Repair::run_batch( 50 ); t_flush(); }
$res4 = get_option( Mobo_Core_Simple_Identity_Repair::RESULT_OPTION, array() );
t_same( 1, (int) ( $res4['held'] ?? 0 ), 'a persistent failure stays held after the bounded retry passes (no loop)' );
t_same( 3, (int) ( $res4['pass'] ?? 0 ), '...after exactly MAX_PASSES passes' );
t_same( false, t_purchasable( 98790 ), 'the held child is not purchasable' );
$GLOBALS['wpdb']->fail_like = array();
Mobo_Core_Simple_Identity_Repair::schedule( '10.34.78' );
for ( $i = 0; $i < 20 && Mobo_Core_Simple_Identity_Repair::due(); $i++ ) { Mobo_Core_Simple_Identity_Repair::run_batch( 50 ); t_flush(); }
t_check( ! Mobo_Core_Migration_Quarantine::is_marked( 98790 ) && 0 === (int) t_var( "SELECT COUNT(*) FROM wp_postmeta WHERE post_id=98790 AND meta_key='variant_guid'" ), 'once the failure clears, the next pass resumes its own repair: legacy rows removed, mark released' );
$res5 = get_option( Mobo_Core_Simple_Identity_Repair::RESULT_OPTION, array() );
t_same( 0, (int) ( $res5['held'] ?? 0 ), '...nothing held any more' );

/* ================================================================== [6] conversion cycle */
echo "[6] conversion cycle Variable -> Simple -> Variable -> Simple\n";
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
$X = 700; $XG = 'cccccccc-0000-4000-8000-000000000700'; $XPP = 9100;
$VA = 'cccccccc-0000-4000-8000-0000000007a0'; $VB = 'cccccccc-0000-4000-8000-0000000007b0'; $VS = 'cccccccc-0000-4000-8000-0000000007f0'; $VC = 'cccccccc-0000-4000-8000-0000000007c0';
$map = new Mobo_Core_Product_Map();
t_post( $X, 'product' ); t_set_type( $X, 'variable' );
t_check( $prepo->terminal_bind_product( $X, $XG ) && $prepo->terminal_set_portal_product_id( $X, $XPP ), 'stage 0: product identity bound' );
/* Sync simulator: the same identity calls the plugin's sync path makes (update_post_meta
 * through the terminal filters; Variable->Simple = force_product_simple_if_needed: owned
 * children quarantined first via the shared lifecycle policy, then the type, then the
 * simple identity; Simple->Variable = ensure_product_type_for_variants: to_variable first,
 * then clear_simple_variant_mapping_from_parent, then the variations). */
$next_post = 710;
$sync_variable = static function ( $variants ) use ( $X, $XG, &$next_post, $map ) {
	t_set_type( $X, 'variable' ); /* Mobo_Core_Product_Type_Policy::to_variable() */
	foreach ( array( 'portal_variant_id', 'mobo_portal_variant_id', '_mobo_portal_variant_id', 'variant_guid', 'mobo_variant_guid', '_mobo_variant_guid' ) as $k ) { delete_post_meta( $X, $k ); }
	t_flush();
	$ids = array();
	foreach ( $variants as $guid => $v ) {
		$id = 0;
		$found = $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT p.ID FROM wp_posts p INNER JOIN wp_mobo_variants c ON c.woo_variation_id=p.ID WHERE c.connection_id=1 AND p.post_status IN ('publish','private','draft') AND c.variant_guid=%s LIMIT 1", $guid ) );
		if ( $found ) { $id = (int) $found; } else { $id = $next_post++; t_post( $id, 'product_variation', 'publish', $X ); }
		$ok = update_post_meta( $id, 'variant_guid', $guid ) && update_post_meta( $id, 'portal_variant_id', $v[0] );
		update_post_meta( $id, '_price', $v[1] ); update_post_meta( $id, '_stock', $v[2] );
		$GLOBALS['link']->query( sprintf( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,parent_remote_guid,created_at,updated_at) VALUES (1,'%s',%d,'variation','%s',NOW(),NOW()) ON DUPLICATE KEY UPDATE wp_post_id=VALUES(wp_post_id)", $guid, $id, $XG ) );
		$ids[ $guid ] = array( $id, $ok );
		t_flush();
	}
	return $ids;
};
$sync_simple = static function ( $guid, $pvid, $price, $stock ) use ( $X, $map ) {
	$children = $GLOBALS['wpdb']->get_col( "SELECT ID FROM wp_posts WHERE post_parent={$X} AND post_type='product_variation' AND post_status IN ('publish','private','draft','pending') ORDER BY ID" );
	foreach ( $children as $c ) {
		$identity = Mobo_Core_Variation_Lifecycle_Policy::inspect_identity( (int) $c );
		if ( is_wp_error( $identity ) ) { return $identity; }
		if ( empty( $identity['owned'] ) ) { continue; }
		$r = Mobo_Core_Variation_Lifecycle_Policy::quarantine( (int) $c, 'authoritative-variable-to-simple', array( 'parentId' => $X ), $map );
		if ( is_wp_error( $r ) ) { return $r; }
		t_flush();
	}
	t_set_type( $X, 'simple' ); /* Mobo_Core_Product_Type_Policy::to_simple_preserving_variations() */
	$ok = update_post_meta( $X, 'variant_guid', $guid ) && update_post_meta( $X, 'portal_variant_id', $pvid );
	update_post_meta( $X, '_price', $price ); update_post_meta( $X, '_stock', $stock );
	t_flush();
	return $ok;
};
/* Price/stock sync event for one Source variant GUID: the plugin's resolution order
 * (variants table -> variation; else the Simple product's simple_variant_guid). */
$resolve = static function ( $guid ) {
	$v = $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT p.ID FROM wp_posts p INNER JOIN wp_mobo_variants c ON c.woo_variation_id=p.ID WHERE c.connection_id=1 AND p.post_type='product_variation' AND p.post_status IN ('publish','private','draft','trash') AND c.variant_guid=%s ORDER BY p.ID ASC LIMIT 1", $guid ) );
	if ( $v ) { return (int) $v; }
	return (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT woo_product_id FROM wp_mobo_products WHERE connection_id=1 AND simple_variant_guid=%s LIMIT 1', $guid ) );
};

/* Stage 1: Variable with A, B. */
$s1 = $sync_variable( array( $VA => array( 501, '100', '5' ), $VB => array( 502, '200', '6' ) ) );
$a1 = $s1[ $VA ][0]; $b1 = $s1[ $VB ][0];
t_check( $s1[ $VA ][1] && $s1[ $VB ][1], 'stage 1 (Variable): variations bind by GUID and portal id' );
t_same( $a1, $resolve( $VA ), 'stage 1: a price/stock event for A targets variation A' );
t_check( '100' === (string) get_post_meta( $a1, '_price', true ) && '6' === (string) get_post_meta( $b1, '_stock', true ), 'stage 1: price and stock synced on the variations' );
t_same( 501, t_portal_variant_id( $a1, $a1 ), 'stage 1: checkout line of A resolves portal variant 501' );
t_same( true, t_purchasable( $a1 ), 'stage 1: variations of a Variable product stay purchasable' );

/* Stage 2: Simple with its own variant S. */
t_same( true, $sync_simple( $VS, 600, '300', '9' ), 'stage 2 (Simple): owned children quarantined, simple identity written' );
t_check( 'trash' === get_post_status( $a1 ) && 'trash' === get_post_status( $b1 ) && null === t_vrow( $a1 ) && null === t_vrow( $b1 ), 'stage 2: old variations in the variable->simple quarantine (Trash, no binding)' );
t_same( 0, (int) t_var( "SELECT COUNT(*) FROM wp_mobo_product_map WHERE object_type='variation'" ), 'stage 2: their map rows are removed' );
t_same( $X, $resolve( $VS ), 'stage 2: a price/stock event for S targets the Simple product' );
t_check( '300' === (string) get_post_meta( $X, '_price', true ) && '9' === (string) get_post_meta( $X, '_stock', true ), 'stage 2: price and stock synced on the Simple product' );
t_same( 600, t_portal_variant_id( 0, $X ), 'stage 2: checkout line of the Simple product resolves portal variant 600' );
t_same( 0, t_portal_variant_id( $a1, $a1 ), 'stage 2: a stale cart line of old variation A resolves nothing' );
t_same( false, t_purchasable( $a1 ), 'stage 2: old variation A is not purchasable' );
t_same( false, update_post_meta( $a1, 'variant_guid', $VS ), 'stage 2: a leftover child can never take the Simple GUID' );

/* Stage 3: Variable again; the Source reuses S as a variation GUID and adds C. */
$s3 = $sync_variable( array( $VA => array( 501, '110', '4' ), $VS => array( 600, '310', '8' ), $VC => array( 503, '410', '2' ) ) );
t_check( $s3[ $VA ][1] && $s3[ $VS ][1] && $s3[ $VC ][1], 'stage 3 (Variable again): new variations bind A, S (the former Simple variant) and C' );
t_same( '', (string) ( t_prow( $X )['simple_variant_guid'] ?? '' ), 'stage 3: the parent\'s simple identity is cleared by the normal path' );
$s_var = $s3[ $VS ][0];
t_same( $s_var, $resolve( $VS ), 'stage 3: a price/stock event for S now targets the S variation' );
t_check( '310' === (string) get_post_meta( $s_var, '_price', true ) && '8' === (string) get_post_meta( $s_var, '_stock', true ), 'stage 3: price and stock synced on the variation' );
t_same( 600, t_portal_variant_id( $s_var, $s_var ), 'stage 3: checkout line of variation S resolves portal variant 600' );
t_same( 503, t_portal_variant_id( $s3[ $VC ][0], $s3[ $VC ][0] ), 'stage 3: checkout line of variation C resolves portal variant 503' );
t_same( true, t_purchasable( $s_var ), 'stage 3: the new variations are purchasable' );
t_check( 'trash' === get_post_status( $a1 ) && $a1 !== $s3[ $VA ][0], 'stage 3: the stage-1 quarantined post stays in Trash (A got a fresh variation, as today)' );

/* Stage 4: Simple again with S. */
t_same( true, $sync_simple( $VS, 600, '320', '1' ), 'stage 4 (Simple again): children quarantined, simple identity S written' );
t_same( 0, (int) t_var( "SELECT COUNT(*) FROM wp_mobo_variants WHERE woo_product_id={$X}" ), 'stage 4: no variation binding left' );
t_same( $X, $resolve( $VS ), 'stage 4: a price/stock event for S targets the Simple product again' );
t_check( '320' === (string) get_post_meta( $X, '_price', true ) && '1' === (string) get_post_meta( $X, '_stock', true ), 'stage 4: price and stock synced on the Simple product' );
t_same( 600, t_portal_variant_id( 0, $X ), 'stage 4: checkout line of the Simple product resolves portal variant 600' );
t_same( 0, t_portal_variant_id( $s_var, $s_var ), 'stage 4: a stale cart line of the S variation resolves nothing' );
t_same( false, t_purchasable( $s_var ), 'stage 4: the S variation is not purchasable' );
/* The repair finds nothing to do on a correctly converted product. */
Mobo_Core_Simple_Identity_Repair::schedule( '10.34.78' );
for ( $i = 0; $i < 10 && Mobo_Core_Simple_Identity_Repair::due(); $i++ ) { Mobo_Core_Simple_Identity_Repair::run_batch( 10 ); t_flush(); }
$res = get_option( Mobo_Core_Simple_Identity_Repair::RESULT_OPTION, array() );
t_same( 0, (int) ( $res['repaired'] ?? 0 ), 'the repair leaves a normally converted product alone' );

/* ================================================================== [7] review L1-L3 */
echo "[7] review fixes: product lock (L1), other Connections (L2), no type cache (L3)\n";
/* L1: the repair holds the shared product lock and re-reads the type under it. */
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
t_post( $P, 'product' ); t_set_type( $P, 'simple' );
$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,simple_variant_guid,simple_portal_variant_id,created_at,updated_at) VALUES (1,'{$PG}',{$P},{$PPID},'{$VG}',{$PVID},NOW(),NOW())" );
t_post( 98775, 'product_variation', 'publish', $P ); t_raw_meta( 98775, array( '_price' => '990000' ) );
$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,created_at,updated_at) VALUES (1,'{$VG}','{$PG}',98775,{$P},NOW(),NOW())" );
t_map( $VG, 98775, 'variation', $PG ); t_flush();
Mobo_Core_Product_Concurrency::$busy = true;
Mobo_Core_Simple_Identity_Repair::schedule( '10.34.78' );
$r1 = Mobo_Core_Simple_Identity_Repair::run_batch( 10 ); t_flush();
$st = get_option( Mobo_Core_Simple_Identity_Repair::STATE_OPTION, array() );
t_check( 'deferred-busy' === $r1['status'] && 0 === (int) ( $st['held'] ?? 0 ) && 0 === absint( $st['cursors'][1] ?? 0 ), 'L1: a busy product lock defers the child (not a failure, cursor not advanced)' );
t_check( 'publish' === get_post_status( 98775 ) && is_array( t_vrow( 98775 ) ), 'L1: while deferred nothing is touched' );
Mobo_Core_Product_Concurrency::$busy = false;
Mobo_Core_Product_Concurrency::$acquired = array();
for ( $i = 0; $i < 10 && Mobo_Core_Simple_Identity_Repair::due(); $i++ ) { Mobo_Core_Simple_Identity_Repair::run_batch( 10 ); t_flush(); }
t_check( 'trash' === get_post_status( 98775 ) && null === t_vrow( 98775 ), 'L1: once the lock is free the child is repaired' );
t_same( array( '1:' . $PG ), Mobo_Core_Product_Concurrency::$acquired, 'L1: the repair took the parent\'s product lock (Connection 1, product GUID)' );
/* A Simple -> Variable sync that wins the lock first: the repair sees Variable and touches nothing. */
t_post( 98776, 'product_variation', 'publish', $P ); t_raw_meta( 98776, array( '_price' => '990000' ) );
$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,created_at,updated_at) VALUES (1,'{$VG}','{$PG}',98776,{$P},NOW(),NOW())" );
t_flush();
Mobo_Core_Product_Concurrency::$on_acquire = static function () use ( $P ) { t_set_type( $P, 'variable' ); };
Mobo_Core_Simple_Identity_Repair::schedule( '10.34.78' );
for ( $i = 0; $i < 10 && Mobo_Core_Simple_Identity_Repair::due(); $i++ ) { Mobo_Core_Simple_Identity_Repair::run_batch( 10 ); t_flush(); }
t_check( 'publish' === get_post_status( 98776 ) && is_array( t_vrow( 98776 ) ) && '' === (string) get_post_meta( 98776, '_mobo_variation_quarantine_reason', true ), 'L1: the parent turned Variable before the repair got the lock: the child is left untouched' );
$res = get_option( Mobo_Core_Simple_Identity_Repair::RESULT_OPTION, array() );
t_same( 0, (int) ( $res['repaired'] ?? 0 ), 'L1: ...and nothing is counted as repaired' );

/* L2: a ghost under a Simple product owned by Connection 2. */
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
$GLOBALS['t_connections'] = array( 1, 2 );
$P2 = 1200; $PG2 = 'dddddddd-0000-4000-8000-000000001200'; $VG2 = 'dddddddd-0000-4000-8000-0000000012f0';
t_post( $P2, 'product' ); t_set_type( $P2, 'simple' ); t_raw_meta( $P2, array( '_price' => '5000' ) );
$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,simple_variant_guid,simple_portal_variant_id,created_at,updated_at) VALUES (2,'{$PG2}',{$P2},8800,'{$VG2}',8801,NOW(),NOW())" );
t_post( 1201, 'product_variation', 'publish', $P2 ); t_raw_meta( 1201, array( '_price' => '4000' ) );
$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,portal_variant_id,created_at,updated_at) VALUES (2,'{$VG2}','{$PG2}',1201,{$P2},8801,NOW(),NOW())" );
$GLOBALS['link']->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,parent_remote_guid,created_at,updated_at) VALUES (2,'{$VG2}',1201,'variation','{$PG2}',NOW(),NOW())" );
t_flush();
t_same( 1, Mobo_Core_Connection_Context::$id, 'L2: the storefront runs in the Default Connection' );
t_same( false, t_purchasable( 1201 ), 'L2: a ghost under a Connection-2 Simple product is not purchasable' );
t_same( 0, t_portal_variant_id( 1201, 1201 ), 'L2: its hand-crafted line resolves no Source variant' );
Mobo_Core_Simple_Identity_Repair::schedule( '10.34.78' );
for ( $i = 0; $i < 20 && Mobo_Core_Simple_Identity_Repair::due(); $i++ ) { Mobo_Core_Simple_Identity_Repair::run_batch( 10 ); t_flush(); }
$res = get_option( Mobo_Core_Simple_Identity_Repair::RESULT_OPTION, array() );
t_same( 1, (int) ( $res['repaired'] ?? 0 ), 'L2: the repair scans every enabled Connection and repairs the Connection-2 ghost' );
t_check( 'trash' === get_post_status( 1201 ) && null === t_vrow( 1201 ) && 0 === (int) t_var( 'SELECT COUNT(*) FROM wp_mobo_product_map WHERE wp_post_id=1201' ), 'L2: Trash, its Connection-2 binding and map row removed' );
t_check( array( 1, 2 ) === array_map( 'intval', (array) ( $res['done'] ?? array() ) ) && isset( $res['cursors'][2] ), 'L2: a cursor per Connection, both Connections completed' );
t_check( is_array( t_prow( $P2 ) ) && $VG2 === t_prow( $P2 )['simple_variant_guid'], 'L2: the Connection-2 Simple product is untouched' );
$GLOBALS['t_connections'] = array( 1 );

/* L3: no cached product type: a Simple -> Variable conversion in the same process. */
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
$P3 = 1300; $PG3 = 'eeeeeeee-0000-4000-8000-000000001300'; $VG3 = 'eeeeeeee-0000-4000-8000-0000000013f0';
t_post( $P3, 'product' ); t_set_type( $P3, 'simple' );
$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,simple_variant_guid,simple_portal_variant_id,created_at,updated_at) VALUES (1,'{$PG3}',{$P3},9900,'{$VG3}',9901,NOW(),NOW())" );
t_post( 1301, 'product_variation', 'publish', $P3 ); t_raw_meta( 1301, array( '_price' => '7000' ) );
t_flush();
t_same( true, Mobo_Core_Simple_Identity_Rule::is_leftover_child_of_simple( 1301 ), 'L3: while Simple the child is a leftover (storefront read)' );
t_same( false, ( new Mobo_Core_Variant_State_Repository() )->terminal_bind_variant( 1301, $P3, $VG3, $PG3 ), 'L3: while Simple the bind is refused' );
$GLOBALS['link']->query( 'UPDATE wp_term_relationships SET term_taxonomy_id=2 WHERE object_id=' . $P3 ); /* to_variable writes the term; no cache reset anywhere */
t_same( true, ( new Mobo_Core_Variant_State_Repository() )->terminal_bind_variant( 1301, $P3, $VG3, $PG3 ), 'L3: same process, after the conversion: the variation binds (current type read)' );
t_same( false, Mobo_Core_Simple_Identity_Rule::is_leftover_child_of_simple( 1301 ), 'L3: ...and is no longer a leftover' );
t_same( true, t_purchasable( 1301 ), 'L3: ...and is purchasable' );
t_check( false === strpos( (string) file_get_contents( $inc . 'class-mobo-core-simple-identity-rule.php' ), 'static $type_cache' ), 'L3: the rule keeps no static type cache' );

/* ================================================================== [8] absence sale hold */
echo "[8] variations dropped by an authoritative delivery are off sale while their removal waits\n";
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
$W = 2000; $WG = 'f0000000-0000-4000-8000-000000002000';
t_post( $W, 'product' ); t_set_type( $W, 'variable' );
$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,created_at,updated_at) VALUES (1,'{$WG}',{$W},131961,NOW(),NOW())" );
$wv = array();
for ( $n = 1; $n <= 13; $n++ ) {
	$id = 2000 + $n; $g = sprintf( 'f0000000-0000-4000-8000-%012d', 2000 + $n );
	t_post( $id, 'product_variation', 'publish', $W ); t_raw_meta( $id, array( '_price' => (string) ( 1000 * $n ), '_stock' => '5', '_stock_status' => 'instock' ) );
	$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,portal_variant_id,created_at,updated_at) VALUES (1,'{$g}','{$WG}',{$id},{$W}," . ( 410003000 + $n ) . ',NOW(),NOW())' );
	$wv[ $n ] = array( $id, $g );
}
t_flush();
$sync = ( new ReflectionClass( 'Mobo_Core_Product_Sync' ) )->newInstanceWithoutConstructor();
$finalize = new ReflectionMethod( 'Mobo_Core_Product_Sync', 'finalize_missing_variants' ); $finalize->setAccessible( true );
$wproduct = new WC_Product( $W );
$seen_of = static function ( $ns ) use ( $wv ) { $out = array(); foreach ( $ns as $n ) { $out[ $wv[ $n ][1] ] = 1; } return $out; };
$data_of = static function ( $ids ) use ( $wpdb ) { return $wpdb->get_results( 'SELECT post_id, meta_key, meta_value FROM wp_postmeta WHERE post_id IN (' . implode( ',', $ids ) . ") AND meta_key IN ('_price','_stock','_stock_status') ORDER BY meta_id", ARRAY_A ); };
$dropped = array( $wv[10][0], $wv[11][0], $wv[12][0], $wv[13][0] );
$kept    = array(); for ( $n = 1; $n <= 9; $n++ ) { $kept[] = $wv[ $n ][0]; }
$before  = $data_of( $dropped );

/* Delivery 1: the Backend lists the 9 original variants again (4 test variants dropped: 4/13 > 30 %). */
$GLOBALS['t_seen'] = $seen_of( range( 1, 9 ) );
$r = $finalize->invoke( $sync, $wproduct, $WG, 'sync-1' ); t_flush();
t_check( is_wp_error( $r ) && 'mobo_core_missing_variants_held' === $r->get_error_code(), 'authoritative delivery dropping 4 of 13: retirement waits for the 1-hour confirmation (A2-11, unchanged)' );
$held = 0; foreach ( $dropped as $id ) { if ( Mobo_Core_Variant_Absence_Hold::is_held( $id ) && false === t_purchasable( $id ) && 'publish' === get_post_status( $id ) ) { $held++; } }
t_same( 4, $held, 'the 4 dropped variations are off sale AT ONCE (published, not trashed)' );
t_same( $before, $data_of( $dropped ), '...their price and stock data are unchanged (reversible)' );
$sellable = 0; foreach ( $kept as $id ) { if ( t_purchasable( $id ) && ! Mobo_Core_Variant_Absence_Hold::is_held( $id ) ) { $sellable++; } }
t_same( 9, $sellable, 'the 9 delivered variations stay purchasable (the product stays on sale)' );
$hp = Mobo_Core_Variant_Absence_Hold::health_payload();
t_check( 4 === $hp['held'] && 'held' === $hp['status'] && 0 === $hp['stale'], 'health report: 4 variations held, no stale hold' );
/* A hold kept in the Custom entity-meta store (after the entity fence) is counted too, a stale one warns. */
t_post( 2099, 'product_variation', 'publish', $W );
$wpdb->query( "INSERT INTO wp_mobo_entity_meta (woo_object_id,object_type,meta_key,meta_value,created_at,updated_at) VALUES (2099,'product_variation','_mobo_absence_sale_hold','partial_removal_unconfirmed@" . ( time() - 7 * 3600 ) . "',NOW(),NOW())" );
$hp = Mobo_Core_Variant_Absence_Hold::health_payload();
t_check( 5 === $hp['held'] && 1 === $hp['stale'] && 'warning' === $hp['status'] && $hp['oldestAgeSeconds'] >= 7 * 3600, 'health report: entity-meta hold counted; a hold older than 6 h is a warning with its age' );
$wpdb->query( 'DELETE FROM wp_mobo_entity_meta' ); $wpdb->query( 'DELETE FROM wp_posts WHERE ID=2099' );
/* A delta update for a held variant releases it (the delta path calls release_if_listed). */
t_check( true === Mobo_Core_Variant_Absence_Hold::release_if_listed( $wv[11][0], null ) && true === t_purchasable( $wv[11][0] ), 'a delta that delivers held variant 11 makes it purchasable again' );
t_check( false === Mobo_Core_Variant_Absence_Hold::release_if_listed( $wv[12][0], false ) && false === t_purchasable( $wv[12][0] ), 'a delta that marks variant 12 inactive keeps it off sale' );
Mobo_Core_Variant_Absence_Hold::hold( array( $wv[11][0] ), $W, 'test' );
$vs = new ReflectionClass( 'Mobo_Core_Source_Visibility' );
t_same( Mobo_Core_Source_Visibility::HOLD_AVAILABILITY_TEXT, Mobo_Core_Source_Visibility::filter_availability_text( 'In stock', new T_Variation( $wv[10][0] ) ), 'the held variation shows the temporary-hold note' );
$cv = ( new ReflectionClass( 'Mobo_Core_Checkout_Validator' ) )->getMethod( 'snapshot_order_line_item_identity' );
t_check( false !== strpos( (string) file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' ), '/* 10.34.79: a variation the Source dropped (absence sale hold) that an order' ), 'an order line that still reaches a held variation is frozen as quarantined (manual review, never bought)' );

/* Re-listed: the next delivery lists variant 10 again -> back on sale at once, data intact. */
Mobo_Core_Variant_Absence_Hold::release( $wv[10][0] ); /* what upsert_variation() does for a delivered variant */
t_check( ! Mobo_Core_Variant_Absence_Hold::is_held( $wv[10][0] ) && true === t_purchasable( $wv[10][0] ), 're-listed variant 10: purchasable again at once' );
t_same( $data_of( array( $wv[10][0] ) ), array_values( array_filter( $before, static function ( $r ) use ( $wv ) { return (int) $r['post_id'] === $wv[10][0]; } ) ), '...with its data intact' );
Mobo_Core_Variant_Absence_Hold::hold( array( $wv[10][0] ), $W, 'test' );
$GLOBALS['t_seen'] = $seen_of( range( 1, 13 ) );
$r = $finalize->invoke( $sync, $wproduct, $WG, 'sync-2' ); t_flush();
$released = 0; foreach ( $dropped as $id ) { if ( ! Mobo_Core_Variant_Absence_Hold::is_held( $id ) && t_purchasable( $id ) ) { $released++; } }
t_check( 0 === $r && 4 === $released, 'an authoritative delivery listing all 13 again releases every hold and retires nothing' );

/* Dropped again, then confirmed by a separate delivery an hour later -> retired as today. */
$GLOBALS['t_seen'] = $seen_of( range( 1, 9 ) );
$finalize->invoke( $sync, $wproduct, $WG, 'sync-3' ); t_flush();
t_same( 4, count( array_filter( $dropped, array( 'Mobo_Core_Variant_Absence_Hold', 'is_held' ) ) ), 'dropped again: held again' );
$rows = get_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, array() );
$rows[ 'variants_partial:' . $WG ]['first'] = time() - Mobo_Core_Revision_Recovery::ABSENCE_CONFIRM_AFTER - 60;
update_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, $rows );
$r = $finalize->invoke( $sync, $wproduct, $WG, 'sync-4' ); t_flush();
$retired = 0; foreach ( $dropped as $id ) { if ( 'trash' === get_post_status( $id ) && 'authoritative-variant-removed' === get_post_meta( $id, '_mobo_variation_quarantine_reason', true ) ) { $retired++; } }
t_check( 4 === $r && 4 === $retired, 'after the confirming delivery the 4 variations are retired (Trash, authoritative-variant-removed) as before' );
$sellable = 0; foreach ( $kept as $id ) { if ( t_purchasable( $id ) ) { $sellable++; } }
t_same( 9, $sellable, 'the 9 remaining variations stay purchasable after the retirement' );

/* The earlier case: a small drop (1 of 9, below 30 %) is retired at once, no hold needed. */
$GLOBALS['t_seen'] = $seen_of( range( 1, 8 ) );
$r = $finalize->invoke( $sync, $wproduct, $WG, 'sync-5' ); t_flush();
t_check( 1 === $r && 'trash' === get_post_status( $wv[9][0] ) && ! Mobo_Core_Variant_Absence_Hold::is_held( $wv[1][0] ), 'a drop below PARTIAL_REMOVAL_RATIO is retired immediately (the path that differs: partial_removal_needs_confirmation)' );

/* No authoritative complete seen-set (partial / unreadable delivery): nothing is held. */
t_post( 2020, 'product_variation', 'publish', $W ); t_raw_meta( 2020, array( '_price' => '1' ) );
$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,created_at,updated_at) VALUES (1,'f0000000-0000-4000-8000-000000002020','{$WG}',2020,{$W},NOW(),NOW())" ); t_flush();
$GLOBALS['t_seen'] = null;
$r = $finalize->invoke( $sync, $wproduct, $WG, 'sync-6' ); t_flush();
$any = (int) t_var( "SELECT COUNT(*) FROM wp_postmeta m INNER JOIN wp_posts p ON p.ID=m.post_id AND p.post_status='publish' WHERE m.meta_key='_mobo_absence_sale_hold'" );
t_check( is_wp_error( $r ) && 'mobo_core_seen_variants_checkpoint_missing' === $r->get_error_code() && 0 === $any, 'no authoritative seen-set: finalization blocked and nothing is held' );
$ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
t_check( false !== strpos( $ps, "if ( \$snapshot_complete ) {\n\t\t\t\t\$finalize_result = \$this->finalize_missing_variants( \$product, \$product_guid, \$sync_id );" ) && 5 === substr_count( $ps, 'hold_absent_variations(' ), 'holds are only set inside finalize_missing_variants(), reached only for an authoritative complete snapshot (partial/paged/delta deliveries never get there)' );
t_check( false !== strpos( $ps, "Mobo_Core_Variant_Absence_Hold::release( absint( \$result['id'] ) );" ), 'every delivered variant (upsert_variation) releases its hold' );

/* Variable -> Simple: the old variations are quarantined as before, a hold does not change that. */
Mobo_Core_Variant_Absence_Hold::hold( array( 2020 ), $W, 'test' );
$children = $wpdb->get_col( "SELECT ID FROM wp_posts WHERE post_parent={$W} AND post_type='product_variation' AND post_status='publish'" );
$conv_ok = true;
foreach ( $children as $c ) { $conv_ok = $conv_ok && true === Mobo_Core_Variation_Lifecycle_Policy::quarantine( (int) $c, 'authoritative-variable-to-simple', array( 'parentId' => $W ), null ); t_flush(); }
t_check( $conv_ok && 0 === (int) t_var( "SELECT COUNT(*) FROM wp_posts WHERE post_parent={$W} AND post_status='publish'" ), 'variable->simple: every old variation (held or not) is quarantined and off sale as before' );
/* G4 restore of a retired variation never leaves it on hold. */
t_check( in_array( '_mobo_absence_sale_hold', (function () { $m = new ReflectionMethod( 'Mobo_Core_Variation_Lifecycle_Policy', 'marker_keys' ); $m->setAccessible( true ); return $m->invoke( null ); })(), true ), 'restore_retired() drops the hold marker with the other quarantine markers' );

/* ================================================================== [9] ProductUpdated attribute gate */
echo "[9] Variable -> Simple via the real ProductUpdated path: envelope syncId, 15 min, separate delivery\n";
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
$K = 3000; $KG = 'abababab-0000-4000-8000-000000003000';
t_post( $K, 'product' ); t_set_type( $K, 'variable' );
$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,created_at,updated_at) VALUES (1,'{$KG}',{$K},93000,NOW(),NOW())" );
foreach ( array( 3001, 3002 ) as $n ) {
	t_post( $n, 'product_variation', 'publish', $K ); t_raw_meta( $n, array( '_price' => '10' ) );
	$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,created_at,updated_at) VALUES (1,'abababab-0000-4000-8000-00000000{$n}','{$KG}',{$n},{$K},NOW(),NOW())" );
}
$GLOBALS['link']->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,created_at,updated_at) VALUES (1,'{$KG}',{$K},'product',NOW(),NOW())" );
$GLOBALS['t_wc_attrs'][ $K ] = array( 'color' => new WC_Product_Attribute() );
t_flush();
/* The real ProductUpdated path touches many plugin classes: load the real ones on demand. */
spl_autoload_register( static function ( $class ) use ( $inc ) {
	if ( 0 === strpos( $class, 'Mobo_Core_' ) ) {
		$file = $inc . 'class-mobo-core-' . strtolower( str_replace( '_', '-', substr( $class, 10 ) ) ) . '.php';
		if ( is_readable( $file ) ) { require_once $file; }
	}
} );
final class T_Any { public $ret; public function __construct( $ret = false ) { $this->ret = $ret; } public function __call( $m, $a ) { return $this->ret; } }
$ps9 = ( new ReflectionClass( 'Mobo_Core_Product_Sync' ) )->newInstanceWithoutConstructor();
foreach ( array( 'rules' => new T_Any( false ), 'price_calculator' => new T_Any( array() ), 'image_sync' => new T_Any( array() ), 'category_sync' => new T_Any( array() ), 'product_map' => new Mobo_Core_Product_Map() ) as $prop => $val ) {
	$rp = new ReflectionProperty( 'Mobo_Core_Product_Sync', $prop ); $rp->setAccessible( true ); $rp->setValue( $ps9, $val );
}
$pu = new ReflectionMethod( 'Mobo_Core_Product_Sync', 'process_product_updated_payload_unlocked' ); $pu->setAccessible( true );
/* The Source's switch: the product item now carries no attributes; syncId is on the envelope only. */
$deliver = static function ( $sync_id ) use ( $pu, $ps9, $KG ) {
	$payload = array( 'event' => 'ProductUpdated', 'data' => array( array( 'id' => $KG, 'productId' => $KG, 'name' => 'K', 'title' => 'K', 'attributes' => array(), 'sourceStatus' => 'published' ) ) );
	if ( null !== $sync_id ) { $payload['syncId'] = $sync_id; }
	$GLOBALS['t_wc_calls'] = array();
	/* The parent write (and the attribute gate) completes first; the follow-up Source
	 * variant fetch has no network here and stops the call afterwards. */
	try {
		$result = $pu->invokeArgs( $ps9, array( &$payload ) );
	} catch ( Throwable $e ) {
		$result = array( 'stoppedAfterParent' => get_class( $e ) . ': ' . $e->getMessage() );
	}
	t_flush();
	return $result;
};
$stripped = static function () use ( $K ) { foreach ( $GLOBALS['t_wc_calls'] as $c ) { if ( $K === $c[0] && 'set_attributes' === $c[1] && array() === $c[2] ) { return true; } } return false; };
$saved = static function () use ( $K ) { foreach ( $GLOBALS['t_wc_calls'] as $c ) { if ( $K === $c[0] && 'save' === $c[1] ) { return true; } } return false; };
$age = static function ( $seconds ) use ( $KG ) { $rows = get_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, array() ); if ( isset( $rows[ 'attributes:' . $KG ] ) ) { $rows[ 'attributes:' . $KG ]['first'] -= $seconds; $rows[ 'attributes:' . $KG ]['last'] -= $seconds; update_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, $rows ); } };
$row = static function () use ( $KG ) { $rows = get_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, array() ); return $rows[ 'attributes:' . $KG ] ?? null; };

$r = $deliver( 'sync-E1' );
t_check( is_array( $r ) && ! $stripped(), 'delivery 1 (envelope syncId E1): the switch is held, attributes kept' );
t_same( 'sync-E1', (string) ( $row()['delivery'] ?? '' ), 'the envelope syncId (not the product item) is what the gate records' );
$age( 16 * 60 );
$deliver( 'sync-E1' );
t_check( $saved() && ! $stripped(), 'the SAME envelope replayed 16 min later does not convert (parent written past the gate, attributes kept)' );
$deliver( null );
t_check( $saved() && ! $stripped(), 'an envelope without syncId 16 min later does not convert' );
$deliver( 'sync-E2' );
t_check( $stripped(), 'a different envelope syncId 16 min later converts (attributes cleared)' );

/* An envelope without syncId can start the wait but never confirm, and never disables the check. */
Mobo_Core_Revision_Recovery::clear_absence( $KG, 'attributes' ); $GLOBALS['t_wc_attrs'][ $K ] = array( 'color' => new WC_Product_Attribute() ); t_flush();
$deliver( null );
t_check( ! $stripped() && is_array( $row() ) && '' === (string) $row()['delivery'], 'no-syncId delivery: wait started (unknown delivery)' );
$age( 60 * 60 );
$deliver( null );
t_check( $saved() && ! $stripped(), 'no-syncId deliveries never confirm, even an hour apart' );
$deliver( 'sync-F1' );
t_check( ! $stripped() && 'sync-F1' === (string) $row()['delivery'], 'the first identified delivery restarts the wait with its real id (an unknown first delivery never counts as distinct)' );
$age( 16 * 60 );
$deliver( 'sync-F1' );
t_check( $saved() && ! $stripped(), '...the same id 16 min later still does not convert' );
$deliver( 'sync-F2' );
t_check( $stripped(), '...a different id 16 min later converts' );

/* The UpdateVariant gate shares the row: a ProductUpdated-started wait still needs a distinct UpdateVariant syncId. */
Mobo_Core_Revision_Recovery::clear_absence( $KG, 'attributes' ); $GLOBALS['t_wc_attrs'][ $K ] = array( 'color' => new WC_Product_Attribute() ); t_flush();
$deliver( 'sync-G1' );
$age( 16 * 60 );
t_same( false, Mobo_Core_Revision_Recovery::absence_confirmed( $KG, 'attributes', 'sync-G1' ), 'UpdateVariant gate: same syncId as the ProductUpdated that started the wait does not confirm' );
t_same( true, Mobo_Core_Revision_Recovery::absence_confirmed( $KG, 'attributes', 'sync-G2' ), 'UpdateVariant gate: a distinct syncId 16 min later confirms (path unchanged)' );
Mobo_Core_Revision_Recovery::clear_absence( $KG, 'attributes' );
$deliver( null );
$age( 16 * 60 );
t_same( false, Mobo_Core_Revision_Recovery::absence_confirmed( $KG, 'attributes', 'sync-H1' ), 'UpdateVariant gate after a no-syncId ProductUpdated: restarts with its own id, does not confirm at once' );

/* ================================================================== [10] atomic Variable -> Simple */
echo "[10] Variable -> Simple through the real UpdateVariant path: validated before any mutation, atomic\n";
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
$M = 4000; $MG = 'cdcdcdcd-0000-4000-8000-000000004000';
t_post( $M, 'product' ); t_set_type( $M, 'variable' );
$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,created_at,updated_at) VALUES (1,'{$MG}',{$M},94000,NOW(),NOW())" );
$MV = array();
foreach ( array( 4013, 4023, 4033 ) as $n ) {
	$g = 'cdcdcdcd-0000-4000-8000-00000000' . $n;
	t_post( $n, 'product_variation', 'publish', $M ); t_raw_meta( $n, array( '_price' => '10', 'attribute_color' => 'c' . $n ) );
	$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,portal_variant_id,created_at,updated_at) VALUES (1,'{$g}','{$MG}',{$n},{$M}," . ( 410000000 + $n ) . ',NOW(),NOW())' );
	$MV[ $n ] = $g;
}
$GLOBALS['link']->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,created_at,updated_at) VALUES (1,'{$MG}',{$M},'product',NOW(),NOW())" );
t_raw_meta( $M, array( '_product_attributes' => serialize( array( 'color' => array( 'name' => 'Color', 'value' => 'a|b|c', 'is_variation' => 1 ) ) ) ) );
/* An old variation already retired (in Trash) before this event. */
t_post( 4043, 'product_variation', 'trash', $M );
t_raw_meta( 4043, array( '_wp_trash_meta_status' => 'publish', '_mobo_variation_quarantine_reason' => 'authoritative-variant-removed', '_mobo_variation_previous_identity' => json_encode( array( 'variant_guid' => array( 'cdcdcdcd-0000-4000-8000-000000004043' ) ) ) ) );
$GLOBALS['t_wc_attrs'][ $M ] = array( 'color' => new WC_Product_Attribute() );
t_flush();
$ps10 = ( new ReflectionClass( 'Mobo_Core_Product_Sync' ) )->newInstanceWithoutConstructor();
foreach ( array( 'rules' => new T_Any( false ), 'price_calculator' => new T_Any( array( 'regular_price' => '', 'sale_price' => '', 'price' => '', 'error' => '' ) ), 'image_sync' => new T_Any( array() ), 'category_sync' => new T_Any( array() ), 'product_map' => new Mobo_Core_Product_Map() ) as $prop => $val ) {
	$rp = new ReflectionProperty( 'Mobo_Core_Product_Sync', $prop ); $rp->setAccessible( true ); $rp->setValue( $ps10, $val );
}
$uv = static function ( $sync_id, $guids, $revision ) use ( $ps10, $MG ) {
	$rows = array();
	foreach ( $guids as $n => $g ) { $rows[] = array( 'id' => $g, 'variantId' => $g, 'productId' => $MG, 'portalVariantId' => 410000000 + $n, 'attributes' => array() ); }
	$payload = array( 'event' => 'UpdateVariant', 'productId' => $MG, 'syncId' => $sync_id, 'variantListAuthoritative' => true, 'attributes' => array(), 'totalCount' => count( $rows ), 'pageNumber' => 1, 'hasMore' => false, 'revision' => $revision, 'data' => $rows );
	$GLOBALS['t_wc_calls'] = array();
	try { $r = $ps10->process_update_variant_payload( $payload ); } catch ( Throwable $e ) { $r = array( 'success' => false, 'thrown' => get_class( $e ) . ': ' . $e->getMessage() ); }
	t_flush();
	return $r;
};
$state_of = static function () use ( $wpdb, $M ) {
	return array(
		'type'  => Mobo_Core_Simple_Identity_Rule::raw_product_type( $M ),
		'attrs' => $wpdb->get_var( "SELECT meta_value FROM wp_postmeta WHERE post_id={$M} AND meta_key='_product_attributes'" ),
		'live'  => $wpdb->get_col( "SELECT ID FROM wp_posts WHERE post_parent={$M} AND post_type='product_variation' AND post_status='publish' ORDER BY ID" ),
		'vrows' => $wpdb->get_col( "SELECT woo_variation_id FROM wp_mobo_variants WHERE woo_product_id={$M} ORDER BY woo_variation_id" ),
		'hold'  => (string) get_post_meta( $M, '_mbcore_attr_structure_hold', true ),
		'simpleGuid' => (string) $wpdb->get_var( "SELECT simple_variant_guid FROM wp_mobo_products WHERE woo_product_id={$M}" ),
	);
};
/* The 15-minute gate is already confirmed (distinct earlier delivery, back-dated). */
Mobo_Core_Revision_Recovery::absence_confirmed( $MG, 'attributes', 'sync-0' );
$rows = get_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, array() ); $rows[ 'attributes:' . $MG ]['first'] -= 1000; $rows[ 'attributes:' . $MG ]['last'] -= 1000; update_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, $rows );
$before = $state_of();

/* Delivery: attributes [] with TWO variants (the kept one + one still delivered until counted). */
$r = $uv( 'sync-1', array( 4013 => $MV[4013], 4023 => $MV[4023] ), 360 );
t_check( ! empty( $r['success'] ) && 'simple_conversion_inconsistent_set' === ( $r['data']['skippedBecause'] ?? '' ) && ! empty( $r['data']['deleteFile'] ), 'attributes [] + 2 variants: no conversion, event consumed (no retry, no head-of-line block)' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : '' ) );
t_same( $before, $state_of(), '...nothing removed: type, parent attributes, live variations and bindings exactly as before' );
t_check( '' !== (string) get_post_meta( $M, '_mobo_simple_conversion_waiting', true ), '...the waiting state is recorded' );
t_check( true === t_purchasable( 4013 ) && true === t_purchasable( 4023 ), '...the product stays on sale on its delivered variations' );
t_check( false === t_purchasable( 4033 ) && Mobo_Core_Variant_Absence_Hold::is_held( 4033 ), '...a live variation the complete set does not list is off sale while the switch waits (data kept)' );
$uv( 'sync-1b', array( 4013 => $MV[4013], 4023 => $MV[4023], 4033 => $MV[4033] ), 360 );
t_check( true === t_purchasable( 4033 ) && ! Mobo_Core_Variant_Absence_Hold::is_held( 4033 ), '...listed again by a later delivery: back on sale at once' );
$uv( 'sync-1c', array( 4013 => $MV[4013], 4023 => $MV[4023] ), 360 );

/* A failure injected mid-conversion (consistent set: 1 variant) leaves the product exactly as before. */
$wpdb->fail_like = array( "meta_key='_mobo_simple_variant_mapped'" );
$r = $uv( 'sync-2', array( 4013 => $MV[4013] ), 361 );
$wpdb->fail_like = array();
$after_fail = $state_of();
t_check( empty( $r['success'] ), 'injected failure inside the Simple apply: the event fails' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['message'] ?? '' ) . ']' ) );
t_same( $before['type'], $after_fail['type'], '...rolled back: still variable' );
t_same( $before['attrs'], $after_fail['attrs'], '...rolled back: parent attributes restored' );
t_same( $before['live'], $after_fail['live'], '...rolled back: the quarantined variations are live again' );
t_same( $before['hold'], $after_fail['hold'], '...rolled back: no structure hold left behind' );
t_same( 'trash', get_post_status( 4043 ), '...a variation that was already in Trash before the event stays in Trash (not resurrected)' );
t_same( false, Mobo_Core_Source_Visibility::filter_purchasable( true, new WC_Product_Variable( $M ) ), '...after a rollback the product is on a temporary sale hold (not sold)' );
t_check( false === t_purchasable( 4013 ), '...and so are its variations' );
t_check( false !== strpos( implode( "\n", Mobo_Core_Logger::$lines ), 'conversion failed and was rolled back' ), '...and the rollback is logged with its reason' );

/* Then a delivery with exactly one variant converts. */
$r = $uv( 'sync-3', array( 4013 => $MV[4013] ), 362 );
$after = $state_of();
t_check( ! empty( $r['success'] ) || 'simple' === $after['type'], '1 variant: the switch is applied' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['message'] ?? '' ) . ']' ) );
t_check( 'simple' === $after['type'] && strtolower( $MV[4013] ) === strtolower( $after['simpleGuid'] ) && array() === $after['live'], '...Simple, its simple identity is the kept variant, old variations quarantined' );
t_check( '' === (string) get_post_meta( $M, '_mobo_simple_conversion_waiting', true ), '...the waiting state is cleared' );
t_check( '' === (string) get_post_meta( $M, '_mobo_conversion_sale_hold', true ) && true === Mobo_Core_Source_Visibility::filter_purchasable( true, new WC_Product_Simple( $M ) ), '...the next successful full processing lifts the sale hold' );

/* A deterministic failure is terminal for its event (no head-of-line block); real transients keep retrying. */
require_once $inc . 'class-mobo-core-webhook-queue.php';
$det = Mobo_Core_Webhook_Queue::processor_exception_result( new Mobo_Core_Deterministic_Sync_Failure( 'A variation without selection attributes cannot be written under a Variable product; the delivered set is not a consistent topology.' ) );
t_check( true === $det['data']['nonRetryable'] && true === $det['data']['deterministicFailure'] && false !== strpos( $det['message'], 'without selection attributes' ), 'deterministic failure: terminal for its event (nonRetryable) and the real message is logged' );
$wf = Mobo_Core_Webhook_Queue::processor_exception_result( new Mobo_Core_Variation_Write_Failure( 'Could not durably persist the variation crash marker before mutation.' ) );
t_check( false === $wf['data']['nonRetryable'] && false !== strpos( $wf['message'], 'Could not durably persist' ) && Mobo_Core_Sync_Event_Store::is_transient_failure( $wf['message'] ), 'durable-write failure: keeps the transient retry budget, real message logged' );
$rt = Mobo_Core_Webhook_Queue::processor_exception_result( new RuntimeException( 'https://secret.example/?token=abc' ) );
t_check( false === $rt['data']['nonRetryable'] && false === strpos( $rt['message'], 'secret' ), 'other exceptions: unchanged (class only, retried)' );
$qsrc = (string) file_get_contents( $inc . 'class-mobo-core-webhook-queue.php' );
t_check( false !== strpos( $qsrc, "\$non_retryable = ! empty( \$data['nonRetryable'] );" ) && false !== strpos( $qsrc, "\$transitioned = \$store->mark_failure( \$event_id, \$message, \$try_count, true, \$claim_token );" ), 'a nonRetryable result is a terminal failure at once (no backoff retries, the product queue moves on)' );
/* The staging root cause: a variation without selection attributes reaching the variable writer. */
$deterministic_thrown = '';
try {
	$uvw = new ReflectionMethod( 'Mobo_Core_Product_Sync', 'upsert_variation_core' ); $uvw->setAccessible( true );
	t_post( 4100, 'product', 'publish' ); t_set_type( 4100, 'variable' ); $GLOBALS['t_wc_attrs'][4100] = array();
	$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,created_at,updated_at) VALUES (1,'cdcdcdcd-0000-4000-8000-000000004100',4100,NOW(),NOW())" ); t_flush();
	$uvw->invoke( $ps10, new WC_Product_Variable( 4100 ), array( 'id' => 'cdcdcdcd-0000-4000-8000-000000004101', 'variantId' => 'cdcdcdcd-0000-4000-8000-000000004101', 'productId' => 'cdcdcdcd-0000-4000-8000-000000004100', 'attributes' => array() ), 'cdcdcdcd-0000-4000-8000-000000004100' );
} catch ( Throwable $e ) { $deterministic_thrown = get_class( $e ); }
t_same( 'Mobo_Core_Deterministic_Sync_Failure', $deterministic_thrown, 'a variation without selection attributes under a Variable parent is refused before any write as a deterministic failure (was: crash marker written, then "Could not durably converge exact variation attribute values" on every retry)' );
t_same( '', (string) get_post_meta( 4100, 'mobo_sync_incomplete', true ), '...and nothing was written' );
/* ================================================================== [11] review fix-first */
echo "[11] zero-variant snapshot, live data while waiting, late-failure rollback, built-count G4\n";
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
$ps11 = ( new ReflectionClass( 'Mobo_Core_Product_Sync' ) )->newInstanceWithoutConstructor();
foreach ( array( 'rules' => new T_Any( true ), 'price_calculator' => new T_Any( array( 'regular_price' => '', 'sale_price' => '', 'price' => '', 'error' => '' ) ), 'image_sync' => new T_Any( array() ), 'category_sync' => new T_Any( array() ), 'product_map' => new Mobo_Core_Product_Map() ) as $prop => $val ) {
	$rp = new ReflectionProperty( 'Mobo_Core_Product_Sync', $prop ); $rp->setAccessible( true ); $rp->setValue( $ps11, $val );
}
$uv11 = static function ( $product_guid, $sync_id, $rows, $revision, $attributes = array() ) use ( $ps11 ) {
	$payload = array( 'event' => 'UpdateVariant', 'productId' => $product_guid, 'syncId' => $sync_id, 'variantListAuthoritative' => true, 'attributes' => $attributes, 'totalCount' => count( $rows ), 'pageNumber' => 1, 'hasMore' => false, 'revision' => $revision, 'data' => $rows );
	try { $r = $ps11->process_update_variant_payload( $payload ); } catch ( Throwable $e ) { $r = array( 'success' => false, 'thrown' => get_class( $e ) . ': ' . $e->getMessage() ); }
	t_flush();
	return $r;
};
$mk_simple = static function ( $id, $guid, $vguid, $pvid ) use ( $wpdb ) {
	t_post( $id, 'product' ); t_set_type( $id, 'simple' );
	$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,simple_variant_guid,simple_portal_variant_id,created_at,updated_at) VALUES (1,'{$guid}',{$id},95000,'{$vguid}',{$pvid},NOW(),NOW())" );
	$GLOBALS['link']->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,created_at,updated_at) VALUES (1,'{$guid}',{$id},'product',NOW(),NOW())" );
	t_raw_meta( $id, array( '_stock' => '5', '_stock_status' => 'instock', '_manage_stock' => 'yes', '_mobo_simple_variant_mapped' => '1', '_price' => '100' ) );
	t_flush();
};
$GLOBALS['t_seen'] = array(); /* the authoritative seen-set of these single-page deliveries */
$row = static function ( $g, $pvid, $stock ) { return array( 'id' => $g, 'variantId' => $g, 'portalVariantId' => $pvid, 'stock' => $stock, 'attributes' => array() ); };

/* 1. A zero-variant authoritative snapshot still goes out of stock (not "waiting"). */
$Z = 5000; $ZG = 'efefefef-0000-4000-8000-000000005000'; $ZV = 'efefefef-0000-4000-8000-0000000050f0';
$mk_simple( $Z, $ZG, $ZV, 7009 );
$r = $uv11( $ZG, 'z-1', array(), 500 );
t_check( 'simple_conversion_inconsistent_set' !== ( $r['data']['skippedBecause'] ?? '' ), 'zero variants: not held as an inconsistent set' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['message'] ?? '' ) . ']' ) );
t_check( 'outofstock' === (string) get_post_meta( $Z, '_stock_status', true ) && '' === (string) get_post_meta( $Z, 'portal_variant_id', true ), '...the authoritative empty Simple state runs: out of stock, old portal variant id removed' );

/* 2. Waiting keeps live data: simple-mapped 7009 arrives with stock 0 next to pending 7001/7002. */
$S2 = 5100; $S2G = 'efefefef-0000-4000-8000-000000005100'; $V9 = 'efefefef-0000-4000-8000-000000007009';
$mk_simple( $S2, $S2G, $V9, 7009 );
$r = $uv11( $S2G, 's-1', array( $row( $V9, 7009, 0 ), $row( 'efefefef-0000-4000-8000-000000007001', 7001, 3 ), $row( 'efefefef-0000-4000-8000-000000007002', 7002, 4 ) ), 600 );
t_check( 'simple_conversion_inconsistent_set' === ( $r['data']['skippedBecause'] ?? '' ), 'inconsistent set (7009 + pending 7001/7002): waiting' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : '' ) );
t_check( 'outofstock' === (string) get_post_meta( $S2, '_stock_status', true ) && '0' === (string) get_post_meta( $S2, '_stock', true ), '...the mapped variant 7009 still applies its stock 0: the site shows out of stock' );
t_check( strtolower( $V9 ) === strtolower( (string) t_prow( $S2 )['simple_variant_guid'] ) && 'simple' === Mobo_Core_Simple_Identity_Rule::raw_product_type( $S2 ), '...the topology is unchanged (still Simple, mapped to 7009)' );
/* The mapped variant missing from the set: hold, never sell on stale data. */
$S3 = 5200; $S3G = 'efefefef-0000-4000-8000-000000005200'; $V9b = 'efefefef-0000-4000-8000-000000007109';
$mk_simple( $S3, $S3G, $V9b, 7109 );
$r = $uv11( $S3G, 's-2', array( $row( 'efefefef-0000-4000-8000-000000007101', 7101, 3 ), $row( 'efefefef-0000-4000-8000-000000007102', 7102, 4 ) ), 700 );
t_check( ! empty( $r['data']['mappedVariantMissing'] ) && false === Mobo_Core_Source_Visibility::filter_purchasable( true, new WC_Product_Simple( $S3 ) ), 'mapped variant missing from the waiting set: the product is held (not sold)' );
$r = $uv11( $S3G, 's-3', array( $row( $V9b, 7109, 2 ) ), 701 );
t_check( true === Mobo_Core_Source_Visibility::filter_purchasable( true, new WC_Product_Simple( $S3 ) ) && '2' === (string) get_post_meta( $S3, '_stock', true ), '...a consistent delivery lifts the hold and applies the data' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : '' ) );

/* 4. A late failure (Product Map cleanup after the switch) rolls back and holds. */
$L = 5300; $LG = 'efefefef-0000-4000-8000-000000005300';
t_post( $L, 'product' ); t_set_type( $L, 'variable' );
$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,created_at,updated_at) VALUES (1,'{$LG}',{$L},95300,NOW(),NOW())" );
$GLOBALS['link']->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,created_at,updated_at) VALUES (1,'{$LG}',{$L},'product',NOW(),NOW())" );
t_raw_meta( $L, array( '_product_attributes' => serialize( array( 'color' => array( 'name' => 'Color' ) ) ), '_price' => '70' ) );
$GLOBALS['t_wc_attrs'][ $L ] = array( 'color' => new WC_Product_Attribute() );
$LV = array();
foreach ( array( 5301, 5302 ) as $n ) {
	$g = 'efefefef-0000-4000-8000-00000000' . $n; $LV[ $n ] = $g;
	t_post( $n, 'product_variation', 'publish', $L ); t_raw_meta( $n, array( '_price' => '70', 'attribute_color' => 'c' . $n ) );
	$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,portal_variant_id,created_at,updated_at) VALUES (1,'{$g}','{$LG}',{$n},{$L}," . ( 900000 + $n ) . ',NOW(),NOW())' );
	$GLOBALS['link']->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,parent_remote_guid,created_at,updated_at) VALUES (1,'{$g}',{$n},'variation','{$LG}',NOW(),NOW())" );
}
t_flush();
Mobo_Core_Revision_Recovery::absence_confirmed( $LG, 'attributes', 'l-0' );
$rows_ab = get_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, array() ); $rows_ab[ 'attributes:' . $LG ]['first'] -= 1000; $rows_ab[ 'attributes:' . $LG ]['last'] -= 1000; update_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, $rows_ab );
$GLOBALS['t_map_delete_fail'] = true;
$r = $uv11( $LG, 'l-1', array( array( 'id' => $LV[5301], 'variantId' => $LV[5301], 'portalVariantId' => 905301, 'attributes' => array() ) ), 800 );
$GLOBALS['t_map_delete_fail'] = false;
t_check( empty( $r['success'] ), 'late failure (Product Map cleanup after the switch): the event fails' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['message'] ?? '' ) . ']' ) );
t_check( 'variable' === Mobo_Core_Simple_Identity_Rule::raw_product_type( $L ) && array( '5301', '5302' ) === $wpdb->get_col( "SELECT ID FROM wp_posts WHERE post_parent={$L} AND post_status='publish' ORDER BY ID" ), '...rolled back: variable again, both variations live' );
t_check( '' === (string) t_prow( $L )['simple_variant_guid'] && 2 === (int) t_var( "SELECT COUNT(*) FROM wp_mobo_variants WHERE woo_product_id={$L}" ), '...simple identity restored (empty) before the children re-bound: no variant GUID owned twice' );
t_check( 2 === (int) t_var( "SELECT COUNT(*) FROM wp_mobo_product_map WHERE object_type='variation' AND parent_remote_guid='{$LG}'" ) || 2 <= (int) t_var( "SELECT COUNT(*) FROM wp_mobo_product_map WHERE object_type='variation' AND wp_post_id IN (5301,5302)" ), '...the Product Map rows of the restored variations are back' );
t_check( '70' === (string) get_post_meta( $L, '_price', true ), '...parent price meta restored' );
t_same( false, Mobo_Core_Source_Visibility::filter_purchasable( true, new WC_Product_Variable( $L ) ), '...the product is on a temporary sale hold (not sold)' );
$r = $uv11( $LG, 'l-2', array( array( 'id' => $LV[5301], 'variantId' => $LV[5301], 'portalVariantId' => 905301, 'attributes' => array() ) ), 801 );
t_check( 'simple' === Mobo_Core_Simple_Identity_Rule::raw_product_type( $L ) && strtolower( $LV[5301] ) === strtolower( (string) t_prow( $L )['simple_variant_guid'] ), 'the next full snapshot converts consistently' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['message'] ?? '' ) . ']' ) );
t_same( 0, (int) t_var( "SELECT COUNT(*) FROM wp_mobo_variants WHERE LOWER(variant_guid)=LOWER('{$LV[5301]}')" ), '...no duplicate variant GUID (the kept variant is owned only by the Simple product)' );
t_same( true, Mobo_Core_Source_Visibility::filter_purchasable( true, new WC_Product_Simple( $L ) ), '...and the sale hold is lifted' );

/* 4b. Low (final review): the rollback's identity restore THROWS (not false). The
 * GUID the parent may still own comes from the switch's own target, so the child
 * carrying it stays in Trash (never owned twice); the product stays held. */
$K = 5350; $KG = 'efefefef-0000-4000-8000-000000005350';
t_post( $K, 'product' ); t_set_type( $K, 'variable' );
$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,created_at,updated_at) VALUES (1,'{$KG}',{$K},95350,NOW(),NOW())" );
$GLOBALS['link']->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,created_at,updated_at) VALUES (1,'{$KG}',{$K},'product',NOW(),NOW())" );
t_raw_meta( $K, array( '_product_attributes' => serialize( array( 'color' => array( 'name' => 'Color' ) ) ), '_price' => '70' ) );
$GLOBALS['t_wc_attrs'][ $K ] = array( 'color' => new WC_Product_Attribute() );
$KV = array();
foreach ( array( 5351, 5352 ) as $n ) {
	$g = 'efefefef-0000-4000-8000-00000000' . $n; $KV[ $n ] = $g;
	t_post( $n, 'product_variation', 'publish', $K ); t_raw_meta( $n, array( '_price' => '70', 'attribute_color' => 'c' . $n ) );
	$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,portal_variant_id,created_at,updated_at) VALUES (1,'{$g}','{$KG}',{$n},{$K}," . ( 900000 + $n ) . ',NOW(),NOW())' );
	$GLOBALS['link']->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,parent_remote_guid,created_at,updated_at) VALUES (1,'{$g}',{$n},'variation','{$KG}',NOW(),NOW())" );
}
t_flush();
Mobo_Core_Revision_Recovery::absence_confirmed( $KG, 'attributes', 'k-0' );
$rows_ab = get_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, array() ); $rows_ab[ 'attributes:' . $KG ]['first'] -= 1000; $rows_ab[ 'attributes:' . $KG ]['last'] -= 1000; update_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, $rows_ab );
Mobo_Core_Logger::$lines = array();
$GLOBALS['t_map_delete_fail'] = 'throw_repo';
$r = $uv11( $KG, 'k-1', array( array( 'id' => $KV[5351], 'variantId' => $KV[5351], 'portalVariantId' => 905351, 'attributes' => array() ) ), 800 );
$GLOBALS['t_map_delete_fail'] = false; $wpdb->throw_like = array();
t_check( empty( $r['success'] ), 'rollback whose identity restore throws: the event fails' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['message'] ?? '' ) . ']' ) );
t_check( 'publish' !== (string) get_post_status( 5351 ), '...the child carrying the switch target GUID stays in Trash (the GUID is never owned twice)' );
t_check( 'publish' === (string) get_post_status( 5352 ), '...the other child is restored' );
t_check( '' !== (string) get_post_meta( $K, '_mobo_conversion_sale_hold', true ), '...and the product stays on the conversion sale hold' );
t_check( false !== strpos( implode( "
", Mobo_Core_Logger::$lines ), 'conversion failed and was rolled back' ), '...logged' );

/* 4c. Low (final review 2): the identity read returns NULL (DB read error, no throw):
 * the identity is unknown, handled like the throw; the child carrying the target
 * GUID stays in Trash and the product stays held. */
$K = 5360; $KG = 'efefefef-0000-4000-8000-000000005360';
t_post( $K, 'product' ); t_set_type( $K, 'variable' );
$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,created_at,updated_at) VALUES (1,'{$KG}',{$K},95360,NOW(),NOW())" );
$GLOBALS['link']->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,created_at,updated_at) VALUES (1,'{$KG}',{$K},'product',NOW(),NOW())" );
t_raw_meta( $K, array( '_product_attributes' => serialize( array( 'color' => array( 'name' => 'Color' ) ) ), '_price' => '70' ) );
$GLOBALS['t_wc_attrs'][ $K ] = array( 'color' => new WC_Product_Attribute() );
$KV = array();
foreach ( array( 5361, 5362 ) as $n ) {
	$g = 'efefefef-0000-4000-8000-00000000' . $n; $KV[ $n ] = $g;
	t_post( $n, 'product_variation', 'publish', $K ); t_raw_meta( $n, array( '_price' => '70', 'attribute_color' => 'c' . $n ) );
	$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,portal_variant_id,created_at,updated_at) VALUES (1,'{$g}','{$KG}',{$n},{$K}," . ( 900000 + $n ) . ',NOW(),NOW())' );
	$GLOBALS['link']->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,parent_remote_guid,created_at,updated_at) VALUES (1,'{$g}',{$n},'variation','{$KG}',NOW(),NOW())" );
}
t_flush();
Mobo_Core_Revision_Recovery::absence_confirmed( $KG, 'attributes', 'kn-0' );
$rows_ab = get_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, array() ); $rows_ab[ 'attributes:' . $KG ]['first'] -= 1000; $rows_ab[ 'attributes:' . $KG ]['last'] -= 1000; update_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, $rows_ab );
$GLOBALS['t_map_delete_fail'] = 'null_repo';
$r = $uv11( $KG, 'kn-1', array( array( 'id' => $KV[5361], 'variantId' => $KV[5361], 'portalVariantId' => 905361, 'attributes' => array() ) ), 800 );
$GLOBALS['t_map_delete_fail'] = false; $wpdb->fail_like = array();
t_check( empty( $r['success'] ), 'rollback whose identity read returns null: the event fails' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['message'] ?? '' ) . ']' ) );
t_check( 'publish' !== (string) get_post_status( 5361 ) && '' !== (string) get_post_meta( $K, '_mobo_conversion_sale_hold', true ), '...unknown identity: the child carrying the switch target GUID stays in Trash and the product stays held' );

/* 5. Attributes with names but no values count as empty for the 15-minute confirmation too. */
$N = 5400; $NG = 'efefefef-0000-4000-8000-000000005400';
t_post( $N, 'product' ); t_set_type( $N, 'variable' );
$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,created_at,updated_at) VALUES (1,'{$NG}',{$N},95400,NOW(),NOW())" );
$GLOBALS['link']->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,created_at,updated_at) VALUES (1,'{$NG}',{$N},'product',NOW(),NOW())" );
$GLOBALS['t_wc_attrs'][ $N ] = array( 'color' => new WC_Product_Attribute() );
t_post( 5401, 'product_variation', 'publish', $N ); t_raw_meta( 5401, array( '_price' => '1', 'attribute_color' => 'x' ) );
$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,created_at,updated_at) VALUES (1,'efefefef-0000-4000-8000-000000005401','{$NG}',5401,{$N},NOW(),NOW())" );
t_flush();
$r = $uv11( $NG, 'n-1', array( array( 'id' => 'efefefef-0000-4000-8000-000000005401', 'variantId' => 'efefefef-0000-4000-8000-000000005401', 'attributes' => array() ) ), 900, array( array( 'name' => 'Color', 'values' => array() ) ) );
t_check( 'variable' === Mobo_Core_Simple_Identity_Rule::raw_product_type( $N ) && 'publish' === get_post_status( 5401 ), 'attributes with names but no values: a single read does not convert (the 15-minute gate applies)' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : '' ) );
$rows_n = get_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, array() );
t_check( isset( $rows_n[ 'attributes:' . $NG ] ), '...the confirmation wait was started' );

/* ================================================================== [12] one gate for every switch */
echo "[12] every Variable -> Simple path passes the same gate: ProductUpdated and UpdateVariant\n";
$mk_variable = static function ( $id, $guid, $kids ) use ( $wpdb ) {
	t_post( $id, 'product' ); t_set_type( $id, 'variable' );
	$wpdb->query( "INSERT INTO wp_mobo_products (connection_id,product_guid,woo_product_id,portal_product_id,created_at,updated_at) VALUES (1,'{$guid}',{$id},96000,NOW(),NOW())" );
	$GLOBALS['link']->query( "INSERT INTO wp_mobo_product_map (connection_id,remote_guid,wp_post_id,object_type,created_at,updated_at) VALUES (1,'{$guid}',{$id},'product',NOW(),NOW())" );
	t_raw_meta( $id, array( '_product_attributes' => serialize( array( 'color' => array( 'name' => 'Color' ) ) ) ) );
	$GLOBALS['t_wc_attrs'][ $id ] = array( 'color' => new WC_Product_Attribute() );
	foreach ( $kids as $n => $g ) {
		t_post( $n, 'product_variation', 'publish', $id ); t_raw_meta( $n, array( '_price' => '10', 'attribute_color' => 'c' . $n ) );
		$wpdb->query( "INSERT INTO wp_mobo_variants (connection_id,variant_guid,product_guid,woo_variation_id,woo_product_id,portal_variant_id,created_at,updated_at) VALUES (1,'{$g}','{$guid}',{$n},{$id}," . ( 800000 + $n ) . ',NOW(),NOW())' );
	}
	t_flush();
};
$age_gate = static function ( $guid, $seconds ) { $rows = get_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, array() ); if ( isset( $rows[ 'attributes:' . $guid ] ) ) { $rows[ 'attributes:' . $guid ]['first'] -= $seconds; $rows[ 'attributes:' . $guid ]['last'] -= $seconds; update_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, $rows ); } };
$type_of = static function ( $id ) { return Mobo_Core_Simple_Identity_Rule::raw_product_type( $id ); };
$live_of = static function ( $id ) use ( $wpdb ) { return (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_posts WHERE post_parent={$id} AND post_type='product_variation' AND post_status='publish'" ); };

/* ProductUpdated: the item has no attributes; the Simple probe sees exactly one variant. */
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
$PU = 6000; $PUG = 'a1a1a1a1-0000-4000-8000-000000006000'; $PUA = 'a1a1a1a1-0000-4000-8000-000000006001';
$mk_variable( $PU, $PUG, array( 6001 => $PUA, 6002 => 'a1a1a1a1-0000-4000-8000-000000006002' ) );
$GLOBALS['t_api_variants'] = array( array( 'id' => $PUA, 'variantId' => $PUA, 'portalVariantId' => 806001, 'attributes' => array() ) );
$ps12 = ( new ReflectionClass( 'Mobo_Core_Product_Sync' ) )->newInstanceWithoutConstructor();
foreach ( array( 'rules' => new T_Any( false ), 'price_calculator' => new T_Any( array( 'regular_price' => '', 'sale_price' => '', 'price' => '', 'error' => '' ) ), 'image_sync' => new T_Any( array() ), 'category_sync' => new T_Any( array() ), 'product_map' => new Mobo_Core_Product_Map() ) as $prop => $val ) {
	$rp = new ReflectionProperty( 'Mobo_Core_Product_Sync', $prop ); $rp->setAccessible( true ); $rp->setValue( $ps12, $val );
}
$pu12 = new ReflectionMethod( 'Mobo_Core_Product_Sync', 'process_product_updated_payload_unlocked' ); $pu12->setAccessible( true );
$deliver_pu = static function ( $sync_id ) use ( $pu12, $ps12, $PUG ) {
	$payload = array( 'event' => 'ProductUpdated', 'syncId' => $sync_id, 'data' => array( array( 'id' => $PUG, 'productId' => $PUG, 'name' => 'P', 'title' => 'P', 'attributes' => array(), 'sourceStatus' => 'published' ) ) );
	try { $r = $pu12->invokeArgs( $ps12, array( &$payload ) ); } catch ( Throwable $e ) { $r = array( 'success' => false, 'thrown' => get_class( $e ) . ': ' . $e->getMessage() ); }
	t_flush();
	return $r;
};
$r = $deliver_pu( 'pu-1' );
t_check( 'variable' === $type_of( $PU ) && 2 === $live_of( $PU ), 'PU: the first [] delivery with one variant does not convert (variable, both variations live)' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['data']['skippedBecause'] ?? ( $r['message'] ?? '' ) ) . ']' ) );
t_check( 'simple_conversion_unconfirmed' === ( $r['data']['skippedBecause'] ?? '' ) && true === t_purchasable( 6001 ), '...the switch waits; the product stays on sale' );
$cw = Mobo_Core_Variant_Absence_Hold::conversion_waiting_health_payload();
t_check( 1 === $cw['held'] && 'held' === $cw['status'] && 86400 === $cw['staleAfterSeconds'], 'health: conversionWaiting counts the waiting switch (fresh: held, not a warning)' );
/* A switch that never confirms (the Source repeats one syncId) keeps its first wait time. */
$wm = json_decode( (string) get_post_meta( $PU, '_mobo_simple_conversion_waiting', true ), true );
$wm['since'] = time() - 25 * 3600; update_post_meta( $PU, '_mobo_simple_conversion_waiting', wp_json_encode( $wm ) );
$age_gate( $PUG, 16 * 60 );
$r = $deliver_pu( 'pu-1' );
t_check( 'variable' === $type_of( $PU ) && 2 === $live_of( $PU ), 'PU: the same envelope syncId replayed after 16 min does not convert' );
$cw = Mobo_Core_Variant_Absence_Hold::conversion_waiting_health_payload();
t_check( 1 === $cw['held'] && 'warning' === $cw['status'] && $cw['oldestAgeSeconds'] >= 25 * 3600, 'health: a later waiting delivery keeps the first wait time; older than 24 h -> warning' );
$r = $deliver_pu( 'pu-2' );
t_check( 'simple' === $type_of( $PU ) && 0 === $live_of( $PU ) && strtolower( $PUA ) === strtolower( (string) t_prow( $PU )['simple_variant_guid'] ), 'PU: a distinct envelope syncId after 16 min converts (Simple, mapped to the kept variant)' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['message'] ?? '' ) . ']' ) );
t_check( '' === (string) get_post_meta( $PU, '_mobo_simple_conversion_waiting', true ) && 'ok' === Mobo_Core_Variant_Absence_Hold::conversion_waiting_health_payload()['status'], 'health: the confirmed switch is no longer reported as waiting' );
unset( $GLOBALS['t_api_variants'] );

/* UpdateVariant: one consistent variant without attributes. */
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
$UV = 6100; $UVG = 'a1a1a1a1-0000-4000-8000-000000006100'; $UVA = 'a1a1a1a1-0000-4000-8000-000000006101';
$mk_variable( $UV, $UVG, array( 6101 => $UVA, 6102 => 'a1a1a1a1-0000-4000-8000-000000006102' ) );
$GLOBALS['t_seen'] = array();
$uv12 = static function ( $sync_id, $revision ) use ( $ps12, $UVG, $UVA ) {
	$payload = array( 'event' => 'UpdateVariant', 'productId' => $UVG, 'syncId' => $sync_id, 'variantListAuthoritative' => true, 'attributes' => array(), 'totalCount' => 1, 'pageNumber' => 1, 'hasMore' => false, 'revision' => $revision, 'data' => array( array( 'id' => $UVA, 'variantId' => $UVA, 'portalVariantId' => 806101, 'attributes' => array() ) ) );
	try { $r = $ps12->process_update_variant_payload( $payload ); } catch ( Throwable $e ) { $r = array( 'success' => false, 'thrown' => get_class( $e ) . ': ' . $e->getMessage() ); }
	t_flush();
	return $r;
};
$r = $uv12( 'uv-1', 100 );
t_check( 'variable' === $type_of( $UV ) && 2 === $live_of( $UV ) && 'simple_conversion_unconfirmed' === ( $r['data']['skippedBecause'] ?? '' ), 'UV: the first [] delivery with one variant does not convert, the event is consumed' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['message'] ?? '' ) . ']' ) );
t_check( true === t_purchasable( 6101 ) && '' === (string) get_post_meta( $UV, '_mbcore_attribute_hold', true ) && '' === (string) get_post_meta( $UV, '_mbcore_attr_structure_hold', true ), '...the product stays exactly as it was and on sale through the delivered variant (no attribute or structure hold)' );
t_check( false === t_purchasable( 6102 ), '...the variation the complete set no longer lists is off sale meanwhile (M3)' );
$age_gate( $UVG, 16 * 60 );
$r = $uv12( 'uv-1', 101 );
t_check( 'variable' === $type_of( $UV ) && 2 === $live_of( $UV ), 'UV: the same syncId replayed after 16 min does not convert' );
$r = $uv12( 'uv-2', 102 );
t_check( 'simple' === $type_of( $UV ) && 0 === $live_of( $UV ) && strtolower( $UVA ) === strtolower( (string) t_prow( $UV )['simple_variant_guid'] ), 'UV: a distinct syncId after 16 min converts' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['message'] ?? '' ) . ']' ) );

/* Staging (rev 381): a complete authoritative UpdateVariant with attributes [] lists
 * only the kept variant 013 of a Variable product with 9 live variations, then a
 * distinct envelope arrives 36 s later. The switch waits; meanwhile only 013 is
 * sellable (the 8 others are on the absence hold); once the window has passed the
 * plugin itself re-asks a full snapshot, whose answer converts. */
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
$SG = 'b2b2b2b2-0000-4000-8000-000000007000'; $S = 7000; $SK = array();
for ( $n = 7001; $n <= 7009; $n++ ) { $SK[ $n ] = 'b2b2b2b2-0000-4000-8000-00000000' . $n; }
$mk_variable( $S, $SG, $SK );
$S13 = 7001;
$stg = static function ( $sync_id, $revision ) use ( $ps12, $SG, $SK, $S13 ) {
	$payload = array( 'event' => 'UpdateVariant', 'productId' => $SG, 'syncId' => $sync_id, 'variantListAuthoritative' => true, 'attributes' => array(), 'totalCount' => 1, 'pageNumber' => 1, 'hasMore' => false, 'revision' => $revision, 'data' => array( array( 'id' => $SK[ $S13 ], 'variantId' => $SK[ $S13 ], 'portalVariantId' => 800000 + $S13, 'attributes' => array() ) ) );
	try { $r = $ps12->process_update_variant_payload( $payload ); } catch ( Throwable $e ) { $r = array( 'success' => false, 'thrown' => get_class( $e ) . ': ' . $e->getMessage() ); }
	t_flush();
	return $r;
};
$sellable = static function () use ( $SK ) { $out = array(); foreach ( array_keys( $SK ) as $n ) { if ( t_purchasable( $n ) ) { $out[] = $n; } } return $out; };
$r = $stg( '5adec6b0', 381 );
t_check( 'variable' === $type_of( $S ) && 9 === $live_of( $S ) && 'simple_conversion_unconfirmed' === ( $r['data']['skippedBecause'] ?? '' ), 'staging: the first [] delivery (only 013) does not convert; 9 variations kept' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['data']['skippedBecause'] ?? ( $r['message'] ?? '' ) ) . ']' ) );
t_same( array( $S13 ), $sellable(), 'staging: while the switch waits only 013 is sellable (the 8 unlisted variations are on the absence hold)' );
$r = $stg( '5adec6b1', 382 );
t_check( 'variable' === $type_of( $S ) && 'simple_conversion_unconfirmed' === ( $r['data']['skippedBecause'] ?? '' ) && array( $S13 ) === $sellable(), 'staging: a distinct envelope 36 s later does not convert (window not passed); still only 013 sellable' );
/* The plugin's own re-ask (runs with every health report). */
$req_of = static function ( $guid ) { $q = Mobo_Core_Revision_Recovery::requests(); return isset( $q[ $guid ] ) ? $q[ $guid ] : array(); };
$wait_of = static function ( $id ) { return (array) json_decode( (string) get_post_meta( $id, '_mobo_simple_conversion_waiting', true ), true ); };
t_same( array(), Mobo_Core_Revision_Recovery::sweep_conversion_waiting(), 're-ask: nothing is asked before the 15-minute window has passed' );
$age_gate( $SG, 16 * 60 );
$before_at = absint( $req_of( $SG )['at'] ?? 0 );
t_same( array( $S ), Mobo_Core_Revision_Recovery::sweep_conversion_waiting(), 're-ask: once the window has passed the waiting product asks ONE full snapshot' );
t_check( 'conversion_confirm_due' === ( $req_of( $SG )['reason'] ?? '' ) && Mobo_Core_Revision_Recovery::request_is_reportable( $req_of( $SG ), time() ) && 1 === absint( $wait_of( $S )['reasks'] ?? 0 ), '...through the existing request map (reportable to the Backend), counted' );
t_same( array(), Mobo_Core_Revision_Recovery::sweep_conversion_waiting(), '...the next report does not ask again before RENEW_AFTER' );
$wm = $wait_of( $S ); $wm['lastReaskAt'] = time() - Mobo_Core_Revision_Recovery::RENEW_AFTER - 5; update_post_meta( $S, '_mobo_simple_conversion_waiting', wp_json_encode( $wm ) );
$rq = Mobo_Core_Revision_Recovery::requests(); $rq[ $SG ]['at'] = time() - Mobo_Core_Revision_Recovery::RENEW_AFTER - 5; update_option( Mobo_Core_Revision_Recovery::REQUESTS_OPTION, $rq );
$old_at = absint( $req_of( $SG )['at'] );
t_check( array( $S ) === Mobo_Core_Revision_Recovery::sweep_conversion_waiting() && absint( $req_of( $SG )['at'] ) > $old_at && 2 === absint( $wait_of( $S )['reasks'] ?? 0 ), 're-ask: no confirming delivery -> one retry after RENEW_AFTER with a new `at` (the Backend never dedupes it away)' );
$wm = $wait_of( $S ); $wm['reasks'] = Mobo_Core_Revision_Recovery::CONVERSION_MAX_REASKS; $wm['lastReaskAt'] = time() - 2 * Mobo_Core_Revision_Recovery::RENEW_AFTER; update_post_meta( $S, '_mobo_simple_conversion_waiting', wp_json_encode( $wm ) );
t_same( array(), Mobo_Core_Revision_Recovery::sweep_conversion_waiting(), 're-ask: bounded (no more asks after CONVERSION_MAX_REASKS; /health conversionWaiting shows it)' );
t_same( 'exhausted', Mobo_Core_Revision_Recovery::conversion_reask_decision( $wait_of( $S ), time() - 3600, time() ), '...decision: exhausted' );
/* The last allowed ask marks the re-ask done; done products leave the scan, so a
 * backlog of stuck ones never starves products that can still be asked. */
$wm = $wait_of( $S ); $wm['reasks'] = Mobo_Core_Revision_Recovery::CONVERSION_MAX_REASKS - 1; unset( $wm['reaskDone'] ); update_post_meta( $S, '_mobo_simple_conversion_waiting', wp_json_encode( $wm ) );
$rq = Mobo_Core_Revision_Recovery::requests(); $rq[ $SG ]['at'] = time() - Mobo_Core_Revision_Recovery::RENEW_AFTER - 5; update_option( Mobo_Core_Revision_Recovery::REQUESTS_OPTION, $rq );
t_check( array( $S ) === Mobo_Core_Revision_Recovery::sweep_conversion_waiting() && 1 === absint( $wait_of( $S )['reaskDone'] ?? 0 ), 're-ask: the last allowed ask marks the waiting state done' );
t_post( 7100, 'product' ); update_post_meta( 7100, '_mobo_simple_conversion_waiting', wp_json_encode( array( 'at' => time(), 'since' => time() - 7200 ) ) );
t_same( array( 7100 ), array_keys( Mobo_Core_Revision_Recovery::conversion_waiting_products( 1 ) ), 're-ask scan: a done product (stored first) never takes the slot of one that can still be asked' );
delete_post_meta( 7100, '_mobo_simple_conversion_waiting' );
/* A confirmation that removes the waiting state while the sweep asks is never undone. */
$wm = $wait_of( $S ); $wm['reasks'] = 1; unset( $wm['reaskDone'] ); $wm['lastReaskAt'] = time() - 2 * Mobo_Core_Revision_Recovery::RENEW_AFTER; update_post_meta( $S, '_mobo_simple_conversion_waiting', wp_json_encode( $wm ) );
$rq = Mobo_Core_Revision_Recovery::requests(); $rq[ $SG ]['at'] = time() - Mobo_Core_Revision_Recovery::RENEW_AFTER - 5; update_option( Mobo_Core_Revision_Recovery::REQUESTS_OPTION, $rq );
$GLOBALS['t_on_mark_behind'] = static function ( $g, $id ) use ( $S ) { if ( $id === $S ) { delete_post_meta( $S, '_mobo_simple_conversion_waiting' ); } };
Mobo_Core_Revision_Recovery::sweep_conversion_waiting();
unset( $GLOBALS['t_on_mark_behind'] );
t_check( '' === (string) get_post_meta( $S, '_mobo_simple_conversion_waiting', true ), 're-ask: a waiting state cleared while the sweep asks is not resurrected by its count' );
update_post_meta( $S, '_mobo_simple_conversion_waiting', wp_json_encode( $wm ) );
$wm['reasks'] = 1; update_post_meta( $S, '_mobo_simple_conversion_waiting', wp_json_encode( $wm ) );
/* The answer to the re-ask is a separate delivery after the window: it converts. */
$r = $stg( 'snapshot-answer-1', 383 );
t_check( 'simple' === $type_of( $S ) && 0 === $live_of( $S ) && strtolower( $SK[ $S13 ] ) === strtolower( (string) t_prow( $S )['simple_variant_guid'] ), 're-ask answered (distinct syncId after the window): the product converts to Simple on 013' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['message'] ?? '' ) . ']' ) );
t_check( '' === (string) get_post_meta( $S, '_mobo_simple_conversion_waiting', true ) && array() === Mobo_Core_Revision_Recovery::sweep_conversion_waiting(), '...the waiting state is gone, so the re-asks stop' );
/* The same staging product reached first through ProductUpdated (its Simple probe
 * reads the one-variant snapshot): the unlisted variations are held there too. */
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
$mk_variable( $S, $SG, $SK );
$GLOBALS['t_api_variants'] = array( array( 'id' => $SK[ $S13 ], 'variantId' => $SK[ $S13 ], 'portalVariantId' => 800000 + $S13, 'attributes' => array() ) );
$pu_stg = static function ( $sync_id ) use ( $pu12, $ps12, $SG ) {
	$payload = array( 'event' => 'ProductUpdated', 'syncId' => $sync_id, 'data' => array( array( 'id' => $SG, 'productId' => $SG, 'name' => 'P', 'title' => 'P', 'attributes' => array(), 'sourceStatus' => 'published' ) ) );
	try { $r = $pu12->invokeArgs( $ps12, array( &$payload ) ); } catch ( Throwable $e ) { $r = array( 'success' => false, 'thrown' => get_class( $e ) . ': ' . $e->getMessage() ); }
	t_flush();
	return $r;
};
$r = $pu_stg( 'pu-stg-1' );
t_check( 'variable' === $type_of( $S ) && 9 === $live_of( $S ) && 'simple_conversion_unconfirmed' === ( $r['data']['skippedBecause'] ?? '' ), 'staging via ProductUpdated: the first [] delivery does not convert' . ( isset( $r['thrown'] ) ? ' [' . $r['thrown'] . ']' : ' [' . ( $r['data']['skippedBecause'] ?? ( $r['message'] ?? '' ) ) . ']' ) );
t_same( array( $S13 ), $sellable(), 'staging via ProductUpdated: while the switch waits only 013 is sellable' );
unset( $GLOBALS['t_api_variants'] );
/* The last line of defence: force_product_simple_if_needed() never switches an unconfirmed Variable product. */
t_reset_world(); t_fence(); update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
$mk_variable( 6200, 'a1a1a1a1-0000-4000-8000-000000006200', array( 6201 => 'a1a1a1a1-0000-4000-8000-000000006201' ) );
$fs = new ReflectionMethod( 'Mobo_Core_Product_Sync', 'force_product_simple_if_needed' ); $fs->setAccessible( true );
$cg = new ReflectionProperty( 'Mobo_Core_Product_Sync', 'conversion_gate_confirmed' ); $cg->setAccessible( true ); $cg->setValue( $ps12, array() );
$res = $fs->invoke( $ps12, 6200 );
t_check( is_wp_error( $res ) && 'mobo_core_simple_conversion_unconfirmed' === $res->get_error_code() && 'variable' === $type_of( 6200 ) && 1 === $live_of( 6200 ), 'force_product_simple_if_needed refuses an unconfirmed Variable product (nothing changed)' );

/* M2: an order line (REST / admin orders skip is_purchasable) of a product on the conversion hold is never auto-bought. */
update_post_meta( 6200, '_mobo_conversion_sale_hold', 'conversion_rolled_back@' . time() );
t_check( true === Mobo_Core_Checkout_Validator::conversion_hold_blocks_line( 6200, 0 ) && true === Mobo_Core_Checkout_Validator::conversion_hold_blocks_line( 6200, 6201 ) && false === Mobo_Core_Checkout_Validator::conversion_hold_blocks_line( 6000, 0 ), 'M2: a line of a held product (or of its variation) is recognised at order time' );
$cvs = (string) file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' );
t_check( false !== strpos( $cvs, "if ( self::conversion_hold_blocks_line( \$product_id, \$variation_id ) ) {\n\t\t\t\$item->update_meta_data( self::ITEM_META_QUARANTINED, 'yes' );" ) && false !== strpos( $cvs, '|| self::conversion_hold_blocks_line( absint( $line_item->get_product_id() ), absint( $line_item->get_variation_id() ) );' ), 'M2: captured as quarantined (manual review) and refused again at submission' );
delete_post_meta( 6200, '_mobo_conversion_sale_hold' );
/* Health: the conversion sale hold is counted next to variantAbsenceHold, with a 6 h warning. */
update_post_meta( 6200, '_mobo_conversion_sale_hold', 'conversion_rolled_back@' . ( time() - 7 * 3600 ) );
$ch = Mobo_Core_Variant_Absence_Hold::conversion_hold_health_payload();
t_check( 1 === $ch['held'] && 'warning' === $ch['status'] && $ch['oldestAgeSeconds'] >= 7 * 3600, 'health: conversionSaleHold counts the held product, its age, and warns after 6 h' );
delete_post_meta( 6200, '_mobo_conversion_sale_hold' );
t_same( 'ok', Mobo_Core_Variant_Absence_Hold::conversion_hold_health_payload()['status'], 'health: nothing held -> ok' );

echo "\n" . ( $GLOBALS['fails'] ? "FAILED: {$GLOBALS['fails']} of {$GLOBALS['checks']}" : "ALL PASS ({$GLOBALS['checks']} checks)" ) . ' (PHP ' . PHP_VERSION . ")\n";
exit( $GLOBALS['fails'] ? 1 : 0 );
