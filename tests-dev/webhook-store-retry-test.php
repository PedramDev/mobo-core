<?php
/**
 * Standalone test (batch E item 7): a transient Sync Event Store failure (busy
 * dedupe lock, failed insert) is answered with HTTP 503 so the Backend retries,
 * instead of silently writing a JSON fallback file; the JSON queue backs off
 * between attempts instead of burning every try within seconds.
 *
 * Run: php tests-dev/webhook-store-retry-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MOBO_CORE_WEBHOOK_FILE_DIR', sys_get_temp_dir() . '/mobo-webhook-test-' . getmypid() . '/' );

$GLOBALS['t_store_result'] = null;

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function trailingslashit( $v ) { return rtrim( $v, '/\\' ) . '/'; }
function wp_generate_uuid4() { return '11111111-2222-4333-8444-555555555555'; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function sanitize_file_name( $v ) { return preg_replace( "/[^A-Za-z0-9._-]/", "", (string) $v ); }
function wp_generate_password( $l = 12, $s = true, $e = false ) { return substr( str_repeat( "abc123", 10 ), 0, $l ); }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
class WP_Error {
	private $code; private $data;
	public function __construct( $code, $message = '', $data = null ) { $this->code = $code; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_data() { return $this->data; }
}
class Mobo_Core_Connection_Repository {
	public static function get_default() { return array( 'id' => 1 ); }
	public static function get_by_id( $id ) { return array( 'id' => 1, 'is_enabled' => 1 ); }
}
class Mobo_Core_Event_Type_Policy { public static function detect( $p ) { return 'ProductUpdated'; } }
class Mobo_Core_Settings { public static function get_int( $k, $d, $min = 0, $max = 0 ) { return $d; } }
class Mobo_Core_Sync_Event_Store {
	public function enqueue( $payload, $connection_id = 0 ) { return $GLOBALS['t_store_result']; }
}

require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-webhook-queue.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
function json_files() { return glob( MOBO_CORE_WEBHOOK_FILE_DIR . '*.json' ) ?: array(); }

$q = new Mobo_Core_Webhook_Queue();
$payload = array( 'event' => 'ProductUpdated', 'syncId' => 's1', 'data' => array( array( 'productId' => 'x' ) ) );

$GLOBALS['t_store_result'] = 42;
check( 'event:42' === $q->store( $payload, 1 ), 'durable table insert returns the event id' );

foreach ( array( 'mobo_core_event_dedupe_lock_busy', 'mobo_core_event_insert_failed', 'mobo_core_event_insert_readback_failed' ) as $cause ) {
	$GLOBALS['t_store_result'] = new WP_Error( $cause, 'x' );
	$r = $q->store( $payload, 1 );
	$data = is_wp_error( $r ) ? $r->get_error_data() : array();
	check( is_wp_error( $r ) && 'mobo_core_webhook_retry_later' === $r->get_error_code() && 503 === ( $data['status'] ?? 0 ), "{$cause}: answered with 503 retry-later" );
}
check( 0 === count( json_files() ), 'no JSON fallback file is written for transient store failures' );

$GLOBALS['t_store_result'] = new WP_Error( 'mobo_core_event_table_missing', 'x' );
$fallback = $q->store( $payload, 1 );
check( ! is_wp_error( $fallback ) && 1 === count( json_files() ), 'missing table (old install) still uses the JSON file fallback' );

check( 60 === Mobo_Core_Webhook_Queue::retry_backoff_seconds( 1 ), 'backoff after try 1: 60 s' );
check( 120 === Mobo_Core_Webhook_Queue::retry_backoff_seconds( 2 ), 'backoff after try 2: 120 s' );
check( 480 === Mobo_Core_Webhook_Queue::retry_backoff_seconds( 4 ), 'backoff after try 4: 480 s' );
check( 1800 === Mobo_Core_Webhook_Queue::retry_backoff_seconds( 20 ), 'backoff capped at 30 min' );

$src = (string) file_get_contents( __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-webhook-queue.php' );
check( false !== strpos( $src, "\$item['retryBackoff'] = true;" ) && false !== strpos( $src, "if ( ! empty( \$item['retryBackoff'] ) ) {" ), 'failed files get a backoff and block the ordered queue while waiting' );

foreach ( glob( MOBO_CORE_WEBHOOK_FILE_DIR . '{,failed/,processed/}*', GLOB_BRACE ) ?: array() as $f ) { if ( is_file( $f ) ) { @unlink( $f ); } }
foreach ( array( 'failed', 'processed', '' ) as $d ) { @rmdir( MOBO_CORE_WEBHOOK_FILE_DIR . $d ); }

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
