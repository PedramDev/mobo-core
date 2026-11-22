<?php
/**
 * Batch C contract-audit additions:
 *  [1] health capabilities use the gated Mobo_Core_Webhook_Batch list
 *      (nothing advertised while the runner is migration-only);
 *  [2] a re-created panel webhook (new WebHookId, same X-SEC) is accepted for
 *      exactly one matching Connection; ambiguity, a wrong secret or a WebHookId
 *      owned by another Connection are refused; the rebind is CAS + audited.
 *
 * Real Connection Repository SQL against SQLite (sqlite-wpdb-stub.php).
 * Run: php tests-dev/contract-audit-c-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MOBO_CORE_VERSION', '10.34.77' );

$GLOBALS['t_options'] = array();
$GLOBALS['t_failures'] = 0;
$GLOBALS['t_checks']   = 0;
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function current_time( $type, $gmt = 0 ) { return gmdate( 'Y-m-d H:i:s' ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['t_options'][ $k ] ); return true; }
class WP_Error { private $c; private $d; public function __construct( $c = '', $m = '', $d = array() ) { $this->c = $c; $this->d = $d; } public function get_error_code() { return $this->c; } public function get_error_data() { return $this->d; } }
function is_wp_error( $t ) { return $t instanceof WP_Error; }
final class Mobo_Core_Settings {
	public static function normalize_security_code( $v ) { return trim( (string) $v ); }
	public static function is_valid_security_code( $v ) { return '' !== $v && (bool) preg_match( '/^[\x21-\x7e]+$/', $v ); }
	public static function get( $k, $d = '' ) { return get_option( $k, $d ); }
}

function t_check( $cond, $label ) {
	$GLOBALS['t_checks']++;
	echo ( $cond ? '  ok   - ' : '  FAIL - ' ) . $label . "\n";
	if ( ! $cond ) { $GLOBALS['t_failures']++; }
}
function t_same( $e, $a, $label ) { t_check( $e === $a, $label . ( $e === $a ? '' : ' (expected ' . var_export( $e, true ) . ', got ' . var_export( $a, true ) . ')' ) ); }
function t_code( $code, $r, $label ) { t_check( is_wp_error( $r ) && $code === $r->get_error_code(), $label . ( is_wp_error( $r ) ? ' [' . $r->get_error_code() . ']' : ' [no error]' ) ); }

require __DIR__ . '/sqlite-wpdb-stub.php';
$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-webhook-batch.php';
require $inc . 'class-mobo-core-health-reporter.php';
require $inc . 'class-mobo-core-connection-repository.php';

$wpdb = new Sqlite_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;

/* ================================================================== */
echo "[1] Health capabilities are the gated handshake list\n";
update_option( 'mobo_core_db_version', '10.33.67' );
t_same( array(), Mobo_Core_Health_Reporter::capabilities(), 'migration-only (unstamped, no structural readiness): nothing advertised' );
t_same( Mobo_Core_Webhook_Batch::capabilities(), Mobo_Core_Health_Reporter::capabilities(), '  identical to Mobo_Core_Webhook_Batch::capabilities()' );
update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
t_same( array( 'product-delta-v1', 'webhook-batch-v1', 'revision-recovery-v1' ), Mobo_Core_Health_Reporter::capabilities(), 'stamped database: delta + batch + revision recovery advertised' );

/* ================================================================== */
echo "\n[2] Re-created panel webhook: new WebHookId with the same X-SEC\n";
$wpdb->pdo->exec( "CREATE TABLE wp_mobo_connections (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_key TEXT DEFAULT '', source_key TEXT DEFAULT '', provider_key TEXT DEFAULT '', display_name TEXT DEFAULT '', webhook_id TEXT NULL UNIQUE, api_base_url TEXT DEFAULT '', source_site_url TEXT DEFAULT '', money_unit TEXT DEFAULT '', money_fraction_digits INTEGER DEFAULT 0, money_price_representation TEXT DEFAULT '', money_contract_version INTEGER DEFAULT 0, license_token TEXT DEFAULT '', security_code TEXT DEFAULT '', is_default INTEGER DEFAULT 0, is_enabled INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT)" );
$now = gmdate( 'Y-m-d H:i:s' );
$wpdb->insert( 'wp_mobo_connections', array( 'connection_key' => 'default', 'webhook_id' => 'old-hook-1', 'security_code' => 'SEC-ONE', 'is_default' => 1, 'is_enabled' => 1, 'created_at' => $now, 'updated_at' => $now ) );
$R = 'Mobo_Core_Connection_Repository';

$r = $R::authenticate_inbound( 'old-hook-1', 'SEC-ONE' );
t_check( is_array( $r ) && 1 === (int) $r['id'], 'existing binding authenticates' );
$r = $R::authenticate_inbound( 'new-hook-2', 'WRONG' );
t_code( 'mobo_core_unknown_webhook_id', $r, 'new WebHookId with a wrong X-SEC: still 401' );
t_same( 'old-hook-1', (string) $wpdb->get_var( 'SELECT webhook_id FROM wp_mobo_connections WHERE id=1' ), '  binding unchanged' );
$r = $R::authenticate_inbound( 'new-hook-2', 'SEC-ONE' );
t_check( is_array( $r ) && 1 === (int) $r['id'] && 'new-hook-2' === $r['webhook_id'], 'new WebHookId with the Connection\'s X-SEC is accepted and bound' );
$r = $R::authenticate_inbound( 'old-hook-1', 'SEC-ONE' );
t_code( 'mobo_core_webhook_id_rebind_cooldown', $r, '  the replaced WebHookId does not flip the binding back (24 h cooldown)' );
t_same( 'new-hook-2', (string) $wpdb->get_var( 'SELECT webhook_id FROM wp_mobo_connections WHERE id=1' ), '  binding stays on the new WebHookId' );
$log = get_option( 'mobo_core_webhook_id_rebind_log', array() );
t_check( 1 === count( $log ) && 'x-sec' === $log[0]['via'] && 12 === strlen( $log[0]['to'] ) && false === strpos( json_encode( $log ), 'new-hook-2' ), '  rebind audited (hashed ids only)' );

/* Two Connections sharing one secret: never guess (cooldown cleared; ownership ready for two). */
update_option( 'mobo_core_webhook_id_rebind_log', array() );
final class Mobo_Core_Storage_Schema {
	const VERSION = '15';
	const VERSION_OPTION = 'mobo_core_storage_schema_version';
	public static function is_ready() { return true; }
	public static function table_name( $k ) { return 'wp_mobo_' . $k; }
}
update_option( 'mobo_core_storage_schema_version', '15' );
update_option( 'mobo_core_103414_connection_ownership_ready', time() );
update_option( 'mobo_core_103414_connection_ownership_default_id', 1 );
$wpdb->insert( 'wp_mobo_connections', array( 'connection_key' => 'second', 'webhook_id' => 'hook-b', 'security_code' => 'SEC-ONE', 'is_default' => 0, 'is_enabled' => 1, 'created_at' => $now, 'updated_at' => $now ) );
$r = $R::authenticate_inbound( 'brand-new', 'SEC-ONE' );
t_code( 'mobo_core_webhook_id_rebind_ambiguous', $r, 'X-SEC matching two bound Connections: 409, nothing rebound' );
t_same( 2, (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_mobo_connections WHERE webhook_id IN ('new-hook-2','hook-b')" ), '  both bindings unchanged' );
$wpdb->pdo->exec( "UPDATE wp_mobo_connections SET security_code='SEC-TWO' WHERE id=2" );

/* A WebHookId owned by another Connection is never taken over. */
t_same( false, $R::rebind_webhook_id( 1, 'new-hook-2', 'hook-b', 'signed-provisioning' ), 'rebind to a WebHookId owned by another Connection is refused' );
t_same( 'new-hook-2', (string) $wpdb->get_var( 'SELECT webhook_id FROM wp_mobo_connections WHERE id=1' ), '  binding unchanged' );
/* Compare-and-swap on the old value. */
t_same( false, $R::rebind_webhook_id( 1, 'stale-old', 'hook-c', 'signed-provisioning' ), 'stale expected WebHookId: CAS refuses' );
t_same( true, $R::rebind_webhook_id( 1, 'new-hook-2', 'hook-c', 'signed-provisioning' ), 'signed-provisioning rebind with the current value succeeds' );
$log = get_option( 'mobo_core_webhook_id_rebind_log', array() );
t_same( 'signed-provisioning', $log[ count( $log ) - 1 ]['via'], '  audited as signed-provisioning' );
/* Disabled Connections are never rebound. */
$wpdb->pdo->exec( 'UPDATE wp_mobo_connections SET is_enabled=0 WHERE id=2' );
t_same( false, $R::rebind_webhook_id( 2, 'hook-b', 'hook-d', 'x-sec' ), 'disabled Connection: no rebind' );
$src = file_get_contents( $inc . 'class-mobo-core-connection-repository.php' );
t_check( false !== strpos( $src, "\$payload['webhook_id'] ?? ( \$payload['webhookId']" ) && false !== strpos( $src, "'signed-provisioning'" ), 'signed provisioning accepts webhook_id / webhookId and rebinds through the same CAS' );

echo "\n" . $GLOBALS['t_checks'] . ' checks, ' . $GLOBALS['t_failures'] . ' failure(s) on PHP ' . PHP_VERSION . "\n";
exit( $GLOBALS['t_failures'] > 0 ? 1 : 0 );
