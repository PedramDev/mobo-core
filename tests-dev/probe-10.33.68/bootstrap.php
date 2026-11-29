<?php
/**
 * Standalone harness for the 10.33.68 probe release tests.
 * Minimal WordPress stubs, an in-memory options table, a scripted fake wpdb and
 * a throw-away WP_PLUGIN_DIR / data dir per process. No network, no real DB.
 *
 * PHP 7.4 compatible.
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

$GLOBALS['mobo_test_root'] = rtrim( str_replace( '\\', '/', sys_get_temp_dir() ), '/' ) . '/mobo-probe-test-' . getmypid() . '-' . substr( md5( uniqid( '', true ) ), 0, 6 );
@mkdir( $GLOBALS['mobo_test_root'] . '/abspath/wp-admin/includes', 0777, true );
@mkdir( $GLOBALS['mobo_test_root'] . '/wp-content/plugins/mobo-core/includes', 0777, true );
@mkdir( $GLOBALS['mobo_test_root'] . '/wp-content/uploads/mobo-core', 0777, true );
@mkdir( $GLOBALS['mobo_test_root'] . '/tmp', 0777, true );

/* ABSPATH . 'wp-admin/includes/file.php' stub (get_filesystem_method, WP_Filesystem, unzip_file). */
file_put_contents( $GLOBALS['mobo_test_root'] . '/abspath/wp-admin/includes/file.php', '<?php require_once ' . var_export( __DIR__ . '/wp-file-stub.php', true ) . ';' );

define( 'ABSPATH', $GLOBALS['mobo_test_root'] . '/abspath/' );
define( 'WP_CONTENT_DIR', $GLOBALS['mobo_test_root'] . '/wp-content' );
define( 'WP_PLUGIN_DIR', $GLOBALS['mobo_test_root'] . '/wp-content/plugins' );
define( 'MOBO_CORE_PLUGIN_DIR', WP_PLUGIN_DIR . '/mobo-core/' );
define( 'MOBO_CORE_PLUGIN_FILE', WP_PLUGIN_DIR . '/mobo-core/mobo-core.php' );
define( 'MOBO_CORE_DATA_DIR', WP_CONTENT_DIR . '/uploads/mobo-core/' );
define( 'MOBO_CORE_VERSION', '10.33.68' );
define( 'MOBO_CORE_TEST_FAULTS', true );
/* The tests run under CLI; pretend to be web PHP unless a test says otherwise. */
$GLOBALS['mobo_core_test_sapi'] = 'fpm-fcgi';
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'WC_VERSION', '9.4.0' );

$GLOBALS['wp_version']          = '6.6.2';
$GLOBALS['mobo_test_options']   = array();
$GLOBALS['mobo_test_cron']      = array();
$GLOBALS['mobo_test_failures']  = 0;
$GLOBALS['mobo_test_count']     = 0;
$GLOBALS['mobo_test_http_file'] = '';

class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
	public function has_errors() { return '' !== $this->code; }
}

class WP_REST_Request {
	private $method;
	private $route;
	private $json;
	private $headers = array();
	public function __construct( $method = 'GET', $route = '', $json = null ) {
		$this->method = $method;
		$this->route  = $route;
		$this->json   = $json;
	}
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
	public function get_json_params() { return $this->json; }
	public function set_header( $k, $v ) { $this->headers[ strtolower( $k ) ] = $v; }
	public function get_header( $k ) { return isset( $this->headers[ strtolower( $k ) ] ) ? $this->headers[ strtolower( $k ) ] : null; }
}

class WP_REST_Response {
	private $data;
	private $status;
	private $headers = array();
	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function get_data() { return $this->data; }
	public function get_status() { return $this->status; }
	public function header( $k, $v ) { $this->headers[ $k ] = $v; }
	public function get_headers() { return $this->headers; }
}

function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['mobo_test_options'] ) ? $GLOBALS['mobo_test_options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['mobo_test_options'][ $name ] = $value;
	$GLOBALS['mobo_test_autoload'][ $name ] = $autoload;
	return true;
}
function add_option( $name, $value = '', $deprecated = '', $autoload = 'yes' ) {
	if ( array_key_exists( $name, $GLOBALS['mobo_test_options'] ) ) { return false; }
	$GLOBALS['mobo_test_options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) { unset( $GLOBALS['mobo_test_options'][ $name ] ); return true; }
function get_transient( $name ) { return false; }
function set_transient( $name, $value, $ttl = 0 ) { return true; }
function add_action() { return true; }
function add_filter() { return true; }
function remove_filter() { return true; }
function apply_filters( $tag, $value ) { return $value; }
function do_action() {}
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ); }
function sanitize_file_name( $value ) { return preg_replace( '/[^A-Za-z0-9._-]/', '', (string) $value ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . '/'; }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function wp_normalize_path( $path ) { return preg_replace( '|/+|', '/', str_replace( '\\', '/', (string) $path ) ); }
function wp_mkdir_p( $dir ) { return is_dir( $dir ) || @mkdir( $dir, 0777, true ); }
function wp_delete_file( $file ) { if ( is_file( $file ) ) { @unlink( $file ); } }
function wp_upload_dir( $time = null, $create = true ) { return array( 'basedir' => WP_CONTENT_DIR . '/uploads', 'error' => false ); }
function get_temp_dir() { return $GLOBALS['mobo_test_root'] . '/tmp/'; }
function wp_tempnam( $name = '' ) { $f = get_temp_dir() . 'pkg-' . md5( uniqid( '', true ) ) . '.tmp'; touch( $f ); return $f; }
function wp_is_writable( $path ) { return is_writable( $path ); }
function get_bloginfo( $what ) { return 'version' === $what ? $GLOBALS['wp_version'] : ''; }
function wp_generate_uuid4() { return sprintf( '%08x-0000-4000-8000-%012x', mt_rand(), mt_rand() ); }
function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
function esc_url_raw( $url ) { return trim( (string) $url ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function home_url( $path = '' ) { return 'http://example.test' . $path; }
function wp_next_scheduled( $hook ) {
	foreach ( $GLOBALS['mobo_test_cron'] as $event ) {
		if ( $event['hook'] === $hook ) { return $event['at']; }
	}
	return false;
}
function wp_schedule_single_event( $at, $hook, $args = array() ) {
	$GLOBALS['mobo_test_cron'][] = array( 'hook' => $hook, 'at' => (int) $at );
	return true;
}
function rest_ensure_response( $data ) { return $data instanceof WP_REST_Response ? $data : new WP_REST_Response( $data ); }

/* HTTP: the "download" copies a local fixture ZIP into the stream target. */
function wp_remote_get( $url, $args = array() ) {
	if ( '' === $GLOBALS['mobo_test_http_file'] || ! is_file( $GLOBALS['mobo_test_http_file'] ) ) {
		return new WP_Error( 'http', 'no fixture' );
	}
	copy( $GLOBALS['mobo_test_http_file'], $args['filename'] );
	return array( 'response' => array( 'code' => 200 ), 'headers' => array() );
}
$GLOBALS['mobo_test_posts'] = array();
function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['mobo_test_posts'][] = array( 'url' => $url, 'args' => $args );
	return array( 'response' => array( 'code' => 200 ), 'headers' => array() );
}
function rest_url( $path = '' ) { return 'http://example.test/wp-json/' . ltrim( $path, '/' ); }
function wp_cache_delete( $k, $g = '' ) { return true; }
function delete_transient( $k ) { return true; }
function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? $r['response']['code'] : 0; }
function wp_remote_retrieve_header( $r, $h ) { return ''; }

/* Runtime collaborators of the updater / preflight (in-memory). A test that
 * defines MOBO_TEST_REAL_LOCKS loads the real Lock / Upgrade_Coordinator. */
if ( ! defined( 'MOBO_TEST_REAL_LOCKS' ) ) :
class Mobo_Core_Lock {
	public static $renewals = 0;
	public static $held = array();
	public static $deny = array();
	public static function acquire( $name, $ttl = 30 ) {
		if ( isset( self::$deny[ $name ] ) || isset( self::$held[ $name ] ) ) { return false; }
		self::$held[ $name ] = 'tok-' . $name;
		return self::$held[ $name ];
	}
	public static function renew( $name, $token, $ttl = 30 ) { self::$renewals++; return isset( self::$held[ $name ] ) && self::$held[ $name ] === $token; }
	public static function release( $name, $token ) { if ( isset( self::$held[ $name ] ) && self::$held[ $name ] === $token ) { unset( self::$held[ $name ] ); return true; } return false; }
	public static function get_status( $name ) { return array( 'active' => isset( self::$held[ $name ] ) ); }
}
class Mobo_Core_Upgrade_Coordinator {
	public static $active = false;
	public static $stages = array();
	public static $throw_on_stage = '';
	public static function is_active() { return self::$active; }
	public static function activate( $id, $ttl = 900 ) { self::$active = true; return 'barrier'; }
	public static function wait_for_quiescence( $t, $timeout = 120, $ttl = 900 ) { return true; }
	public static function mark_stage( $t, $stage, $d = array() ) {
		self::$stages[] = $stage;
		if ( '' !== self::$throw_on_stage && $stage === self::$throw_on_stage ) { throw new RuntimeException( 'injected failure at ' . $stage ); }
	}
	public static function renew( $t, $ttl = 900 ) { return true; }
	public static function release( $t, $result = '', $d = array() ) { self::$active = false; }
	public static function get_status() { return array( 'active' => self::$active ); }
}
endif;
class Mobo_Core_Settings {
	public static function normalize_security_code( $v ) { return trim( (string) $v ); }
	public static function is_valid_security_code( $v ) { return '' !== $v && (bool) preg_match( '/^[\x21-\x7e]+$/', $v ); }
	public static function get_int( $k, $d, $min, $max ) { return $d; }
	public static function get( $k, $d = '' ) { return get_option( $k, $d ); }
	public static function enabled( $k, $d = '0' ) { return '1' === (string) get_option( $k, $d ); }
}
class Mobo_Core_Portal_Request_Signer {
	public static function sign_headers( $m, $u, $b, $h ) { return $h; }
}
class Mobo_Core_Self_Runner {
	public static $kicks = 0;
	public static function kick( $reason, $force = false ) { self::$kicks++; return array(); }
}

/**
 * Scripted fake wpdb: records every statement, keeps a set of existing tables,
 * can fail (false + last_error) or throw on a statement that matches a pattern.
 */
class Mobo_Test_Wpdb {
	public $prefix     = 'wp_';
	public $postmeta   = 'wp_postmeta';
	public $posts      = 'wp_posts';
	public $options    = 'wp_options';
	public $collate    = 'utf8mb4_unicode_520_ci';
	public $last_error = '';
	public $queries    = array();
	public $tables     = array();
	public $fail_on    = array(); // regex => error text
	public $throw_on   = array(); // regex => message
	public $count      = 1234;
	public $get_lock   = '1';
	public $utf8mb4    = true;
	public $throw_has_cap = false;
	public $server_info = '10.11.6-MariaDB';
	private $suppress  = false;

	public function db_server_info() { return $this->server_info; }
	public function suppress_errors( $s = true ) { $old = $this->suppress; $this->suppress = (bool) $s; return $old; }
	public function esc_like( $t ) { return addcslashes( (string) $t, '_%\\' ); }
	public function has_cap( $cap ) {
		if ( $this->throw_has_cap ) { throw new RuntimeException( 'has_cap exploded' ); }
		return 'utf8mb4' === $cap ? $this->utf8mb4 : true;
	}
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; }
		$i = 0;
		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $args ) {
			$v = isset( $args[ $i ] ) ? $args[ $i ] : '';
			$i++;
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $query );
	}
	private function scripted( $sql ) {
		foreach ( $this->throw_on as $re => $msg ) {
			if ( preg_match( $re, $sql ) ) { throw new RuntimeException( $msg ); }
		}
		foreach ( $this->fail_on as $re => $err ) {
			if ( preg_match( $re, $sql ) ) { $this->last_error = $err; return false; }
		}
		return true;
	}
	public function query( $sql ) {
		$this->queries[] = $sql;
		if ( true !== $this->scripted( $sql ) ) { return false; }
		if ( preg_match( '/^\s*CREATE TABLE `([^`]+)`/i', $sql, $m ) ) { $this->tables[ $m[1] ] = true; }
		if ( preg_match( '/^\s*DROP TABLE (IF EXISTS )?`([^`]+)`/i', $sql, $m ) ) { unset( $this->tables[ $m[2] ] ); }
		return 0;
	}
	public function get_var( $sql ) {
		$this->queries[] = $sql;
		if ( true !== $this->scripted( $sql ) ) { return null; }
		if ( preg_match( '/SHOW TABLES LIKE \'(.*)\'/', $sql, $m ) ) {
			$name = stripcslashes( str_replace( array( '\\\\_', '\\_' ), '_', $m[1] ) );
			return isset( $this->tables[ $name ] ) ? $name : null;
		}
		if ( false !== stripos( $sql, 'GET_LOCK' ) ) { return $this->get_lock; }
		if ( false !== stripos( $sql, 'RELEASE_LOCK' ) ) { return '1'; }
		if ( false !== stripos( $sql, 'COUNT(*)' ) ) { return (string) $this->count; }
		return null;
	}
	public function get_col( $sql, $x = 0 ) {
		$this->queries[] = $sql;
		if ( false !== stripos( $sql, 'SHOW COLLATION' ) ) { return array( 'utf8mb4_general_ci', 'utf8mb4_unicode_ci', 'utf8mb4_unicode_520_ci' ); }
		return array();
	}
	public function writes() {
		return array_values( array_filter( $this->queries, function ( $q ) { return (bool) preg_match( '/^\s*(CREATE|ALTER|DROP|INSERT|UPDATE|DELETE)/i', $q ); } ) );
	}
}
$GLOBALS['wpdb'] = new Mobo_Test_Wpdb();

/* ------------------------------------------------------------------ */

function mobo_assert( $condition, $label ) {
	$GLOBALS['mobo_test_count']++;
	if ( $condition ) {
		echo "  ok   - {$label}\n";
		return;
	}
	$GLOBALS['mobo_test_failures']++;
	echo "  FAIL - {$label}\n";
}
function mobo_assert_same( $expected, $actual, $label ) {
	$ok = $expected === $actual;
	mobo_assert( $ok, $label . ( $ok ? '' : ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( is_wp_error( $actual ) ? 'WP_Error:' . $actual->get_error_code() : $actual, true ) . ')' ) );
}
function mobo_test_rmtree( $dir ) {
	if ( ! file_exists( $dir ) ) { return; }
	if ( is_file( $dir ) || is_link( $dir ) ) { @unlink( $dir ); return; }
	foreach ( scandir( $dir ) as $item ) {
		if ( '.' !== $item && '..' !== $item ) { mobo_test_rmtree( $dir . '/' . $item ); }
	}
	@rmdir( $dir );
}
function mobo_test_hidden_siblings() {
	$out = array();
	foreach ( scandir( WP_PLUGIN_DIR ) as $item ) {
		if ( '.' !== $item && '..' !== $item && '.' === $item[0] ) { $out[] = $item; }
	}
	return $out;
}
function mobo_test_finish() {
	mobo_test_rmtree( $GLOBALS['mobo_test_root'] );
	$failures = $GLOBALS['mobo_test_failures'];
	echo sprintf( "\n%d assertions, %d failures\n", $GLOBALS['mobo_test_count'], $failures );
	exit( $failures > 0 ? 1 : 0 );
}
register_shutdown_function( function () {
	if ( is_dir( $GLOBALS['mobo_test_root'] ) ) { mobo_test_rmtree( $GLOBALS['mobo_test_root'] ); }
} );

/** Load a plugin class file from this worktree. */
function mobo_test_load( $file ) {
	require_once dirname( __DIR__, 2 ) . '/wp-content/plugins/mobo-core/includes/' . $file;
}
