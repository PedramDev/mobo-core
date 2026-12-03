<?php
/**
 * Problem registry (owner requirement): everything the plugin cannot fix is
 * recorded and reported to the Backend (health "problems", schemaVersion 1).
 * Real SQL on SQLite: dedup, reopen, resolve, cap order, PII-free data,
 * bounded payload, DB errors never fatal.
 *
 * Run: php tests-dev/problem-report-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
require __DIR__ . '/sqlite-wpdb-stub.php';

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
function wp_json_encode( $v ) { return json_encode( $v, JSON_UNESCAPED_UNICODE ); }
function update_option( $k, $v, $a = null ) { return true; }
final class Mobo_Core_Connection_Context { public static $id = 1; public static function get_effective_connection_id() { return self::$id; } }
final class Mobo_Core_Connection_Repository { public static function get_by_id( $id ) { return array( 'provider_key' => 'portal', 'source_key' => 'mobo' . $id ); } }

/** MySQL -> SQLite upsert translation + suppress_errors() for the shared stub. */
final class Upsert_WPDB {
	public $inner; public $prefix = 'wp_'; public $suppress = false;
	public function __construct( $inner ) { $this->inner = $inner; }
	public function __get( $n ) { return $this->inner->$n; }
	public function __set( $n, $v ) { $this->inner->$n = $v; }
	public function __call( $m, $a ) { return call_user_func_array( array( $this->inner, $m ), $a ); }
	public function suppress_errors( $on = true ) { $prev = $this->suppress; $this->suppress = (bool) $on; return $prev; }
	public function query( $sql ) {
		if ( false !== stripos( $sql, 'ON DUPLICATE KEY UPDATE' ) ) {
			$sql = preg_replace( '/ON DUPLICATE KEY UPDATE/i', 'ON CONFLICT(id) DO UPDATE SET', $sql );
			$sql = preg_replace( '/VALUES\((\w+)\)/', 'excluded.$1', $sql );
		}
		return $this->inner->query( $sql );
	}
}

$inner = new Sqlite_Test_WPDB();
$inner->pdo->exec( "CREATE TABLE wp_mobo_problem_reports (id TEXT PRIMARY KEY, code TEXT, severity TEXT, scope TEXT, connection_id INTEGER, object_type TEXT, object_id TEXT, object_key TEXT, remote_guid TEXT, title TEXT, detail TEXT, data_json TEXT, attempts INTEGER DEFAULT 1, first_seen_at TEXT, last_seen_at TEXT, status TEXT DEFAULT 'open', resolved_at TEXT NULL)" );
$GLOBALS['wpdb'] = new Upsert_WPDB( $inner );

require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-problem-report.php';
$P = 'Mobo_Core_Problem_Report';

$failures = 0; $checks = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $failures++; }
}
function rows( $where = '1=1' ) { return $GLOBALS['wpdb']->inner->pdo->query( "SELECT * FROM wp_mobo_problem_reports WHERE $where" )->fetchAll( PDO::FETCH_ASSOC ); }

echo "\n[1] dedup / attempts / reopen / resolve\n";
$id1 = $P::record( 'product_isolated', array( 'severity' => 'error', 'scope' => 'product', 'object_type' => 'product', 'object_id' => 131922, 'remote_guid' => 'guid-a', 'title' => 'محصول کنار گذاشته شد', 'detail' => 'x' ) );
$id2 = $P::record( 'product_isolated', array( 'severity' => 'error', 'scope' => 'product', 'object_type' => 'product', 'object_id' => 131922, 'remote_guid' => 'guid-a', 'title' => 'محصول کنار گذاشته شد', 'detail' => 'y' ) );
$r = rows( "id = '$id1'" );
check( '' !== $id1 && $id1 === $id2 && 1 === count( rows() ) && 2 === (int) $r[0]['attempts'] && 'y' === $r[0]['detail'], 'same code+connection+object -> one row, attempts 2, latest detail' );
check( $id1 === sha1( 'product_isolated|1|product|guid-a' ), 'stable id = sha1(code|connection|objectType|remoteGuid or objectId)' );
$P::record( 'product_isolated', array( 'object_type' => 'product', 'object_id' => 5 ) );
Mobo_Core_Connection_Context::$id = 2;
$P::record( 'product_isolated', array( 'object_type' => 'product', 'object_id' => 131922, 'remote_guid' => 'guid-a' ) );
Mobo_Core_Connection_Context::$id = 1;
check( 3 === count( rows() ), 'another object or another Connection -> separate rows' );
check( 1 === $P::resolve( 'product_isolated', 'guid-a' ) && 'resolved' === rows( "id = '$id1'" )[0]['status'] && null !== rows( "id = '$id1'" )[0]['resolved_at'], 'resolve() by remote GUID marks it resolved (only this Connection)' );
check( 1 === $P::resolve( 'product_isolated', 5 ), 'resolve() by local object id' );
$P::record( 'product_isolated', array( 'object_type' => 'product', 'object_id' => 131922, 'remote_guid' => 'guid-a' ) );
check( 'open' === rows( "id = '$id1'" )[0]['status'] && null === rows( "id = '$id1'" )[0]['resolved_at'] && 3 === (int) rows( "id = '$id1'" )[0]['attempts'], 'the problem coming back reopens the same item' );

echo "\n[2] personal data never stored; data bounded\n";
$pid = $P::record( 'order_uncertain_unpaid', array( 'severity' => 'error', 'scope' => 'order', 'object_type' => 'order', 'object_id' => 1029,
	'detail' => 'customer test@example.com phone 09121234567 order 1029',
	'data' => array( 'orderId' => 1029, 'billing_first_name' => 'Ali', 'shipping_address_1' => 'Street 1', 'customerEmail' => 'a@b.c', 'recipientMobile' => '09120000000', 'phone' => '021', 'note' => 'call 09123334444 or x@y.ir', 'productName' => 'Shirt', 'moboOrderId' => 55 ) ) );
$row  = rows( "id = '$pid'" )[0];
$data = json_decode( $row['data_json'], true );
check( ! isset( $data['billing_first_name'] ) && ! isset( $data['shipping_address_1'] ) && ! isset( $data['customerEmail'] ) && ! isset( $data['recipientMobile'] ) && ! isset( $data['phone'] ), 'name / address / e-mail / mobile / phone keys dropped' );
check( 1029 === $data['orderId'] && 55 === $data['moboOrderId'] && 'Shirt' === $data['productName'], 'ids and product names kept' );
check( false === strpos( $row['data_json'], '09123334444' ) && false === strpos( $row['data_json'], 'x@y.ir' ) && false !== strpos( $row['data_json'], '[phone]' ), 'phone/e-mail values inside free text redacted in data' );
check( false === strpos( $row['detail'], 'test@example.com' ) && false === strpos( $row['detail'], '09121234567' ) && false !== strpos( $row['detail'], 'order 1029' ), 'detail redacted, order id kept' );
$big = array();
for ( $i = 0; $i < 60; $i++ ) { $big[ 'k' . $i ] = str_repeat( 'v', 200 ); }
$bid = $P::record( 'big', array( 'object_id' => 1, 'data' => $big ) );
check( strlen( rows( "id = '$bid'" )[0]['data_json'] ) <= 2048 && false !== strpos( rows( "id = '$bid'" )[0]['data_json'], '_truncated' ), 'data JSON bounded to 2 KB (marked _truncated)' );

echo "\n[3] cap: resolved first, then info, then warn; errors kept\n";
$GLOBALS['wpdb']->inner->pdo->exec( 'DELETE FROM wp_mobo_problem_reports' );
$P::reset_cache();
$age = static function ( $code ) {
	$GLOBALS['wpdb']->inner->pdo->exec( "UPDATE wp_mobo_problem_reports SET last_seen_at = datetime('2026-01-01 00:00:00', '+' || CAST(object_id AS INTEGER) || ' seconds'), resolved_at = CASE WHEN resolved_at IS NULL THEN NULL ELSE datetime('2026-01-01 00:00:00', '+' || CAST(object_id AS INTEGER) || ' seconds') END WHERE code = '$code'" );
};
for ( $i = 1; $i <= 100; $i++ ) { $P::record( 'err', array( 'severity' => 'error', 'object_id' => $i ) ); }
for ( $i = 1; $i <= 150; $i++ ) { $P::record( 'res', array( 'severity' => 'warn', 'object_id' => $i ) ); $P::resolve( 'res', $i ); }
$age( 'res' );
for ( $i = 1; $i <= 250; $i++ ) { $P::record( 'inf', array( 'severity' => 'info', 'object_id' => $i ) ); }
$age( 'inf' );
check( 500 === count( rows() ), 'exactly at the cap: nothing dropped yet' );
for ( $i = 1; $i <= 50; $i++ ) { $P::record( 'new', array( 'severity' => 'warn', 'object_id' => $i ) ); }
check( 500 === count( rows() ) && 100 === count( rows( "status = 'resolved'" ) ) && 250 === count( rows( "code = 'inf'" ) ), '50 new items: 50 RESOLVED items dropped first (info untouched)' );
check( 0 === count( rows( "code = 'res' AND CAST(object_id AS INTEGER) <= 50" ) ), '...and they are the oldest resolved ones' );
for ( $i = 51; $i <= 200; $i++ ) { $P::record( 'new', array( 'severity' => 'warn', 'object_id' => $i ) ); }
check( 500 === count( rows() ) && 0 === count( rows( "status = 'resolved'" ) ) && 200 === count( rows( "code = 'inf'" ) ), 'resolved exhausted: then INFO items are dropped' );
check( 0 === count( rows( "code = 'inf' AND CAST(object_id AS INTEGER) <= 50" ) ) && 1 === count( rows( "code = 'inf' AND object_id = '250'" ) ), '...oldest info dropped, newest info kept' );
check( 100 === count( rows( "code = 'err'" ) ) && 200 === count( rows( "code = 'new'" ) ), 'error and warn items kept' );

echo "\n[4] health payload (schema v1)\n";
$h = $P::health_payload();
check( 1 === $h['schemaVersion'] && isset( $h['generatedAt'], $h['totalOpen'], $h['byCode'], $h['items'] ), 'schemaVersion, generatedAt, totalOpen, byCode, items' );
check( count( $h['items'] ) <= 200 && $h['totalOpen'] === array_sum( $h['byCode'] ) && 100 === $h['byCode']['err'], 'at most 200 items; byCode counts all open items' );
$it = $h['items'][0];
$keys = array( 'id', 'code', 'severity', 'scope', 'connectionId', 'providerKey', 'sourceKey', 'objectType', 'objectId', 'remoteGuid', 'title', 'detail', 'origin', 'data', 'attempts', 'firstSeenAt', 'lastSeenAt', 'status', 'resolvedAt' );
check( $keys === array_keys( $it ), 'item keys exactly as agreed with the Backend' );
check( 'portal' === $it['providerKey'] && 'mobo1' === $it['sourceKey'] && 'open' === $it['status'] && 1 === preg_match( '/^\d{4}-\d\d-\d\dT/', (string) $it['lastSeenAt'] ), 'provider/source keys from the Connection, ISO timestamps' );
check( in_array( $it['severity'], array( 'info', 'warn', 'error' ), true ) && in_array( $it['scope'], array( 'product', 'variation', 'order', 'queue', 'migration', 'storage', 'config', 'plugin_conflict' ), true ), 'severity/scope from the agreed enums' );
$x = $P::build_row( 'x', array( 'severity' => 'fatal', 'scope' => 'space' ) );
check( 'warn' === $x['severity'] && 'product' === $x['scope'], 'unknown severity/scope normalized' );

echo "\n[5] storage failures never fatal\n";
$GLOBALS['wpdb']->inner->fail_pattern = '/^\s*(INSERT|UPDATE|DELETE)/i';
check( '' === $P::record( 'disk_full_case', array( 'object_id' => 1 ) ) && 0 === $P::resolve( 'err', 1 ), 'write rejected (disk full): dropped silently, no exception' );
$GLOBALS['wpdb']->inner->fail_pattern = '';
$saved = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = null;
$P::reset_cache();
check( '' === $P::record( 'no_db', array() ) && array() === $P::open_items() && 0 === $P::health_payload()['totalOpen'], 'no database object: nothing breaks' );
$GLOBALS['wpdb'] = $saved;
check( '' === $P::record( '', array() ), 'empty code ignored' );

echo "\n[10.34.82] resolve_ids (by row id, any connection)\n";
$P::reset_cache();
Mobo_Core_Connection_Context::$id = 0;
$q0 = $P::record( 'migration_object_quarantined', array( 'object_type' => 'product', 'object_id' => 7007 ) );
Mobo_Core_Connection_Context::$id = 1;
$q1 = $P::record( 'migration_object_quarantined', array( 'object_type' => 'product', 'object_id' => 7365 ) );
$q2 = $P::record( 'migration_object_quarantined', array( 'object_type' => 'product', 'object_id' => 8018 ) );
$other = $P::record( 'product_sync_incomplete', array( 'object_type' => 'product', 'object_id' => 7007 ) );
check( 0 === (int) rows( "id = '$q0'" )[0]['connection_id'] && 0 === $P::resolve( 'migration_object_quarantined', 7007 ), 'a row recorded with connection 0 is not reached by resolve() once a connection exists' );
check( 2 === $P::resolve_ids( 'migration_object_quarantined', array( $q0, $q1, $other, 'not-an-id', "x' OR '1'='1" ) ), 'resolve_ids resolves the listed rows of that code only (connection 0 included)' );
check( 'resolved' === rows( "id = '$q0'" )[0]['status'] && 'resolved' === rows( "id = '$q1'" )[0]['status'] && 'open' === rows( "id = '$q2'" )[0]['status'] && 'open' === rows( "id = '$other'" )[0]['status'], 'unlisted rows and other codes stay open' );
check( 0 === $P::resolve_ids( 'migration_object_quarantined', array( $q1 ) ) && 0 === $P::resolve_ids( 'migration_object_quarantined', array() ), 'already resolved / empty list: 0, no error' );
$GLOBALS['wpdb']->inner->fail_pattern = '/^\s*UPDATE/i';
check( 0 === $P::resolve_ids( 'migration_object_quarantined', array( $q2 ) ), 'write error: 0, no exception' );
$GLOBALS['wpdb']->inner->fail_pattern = '';

echo PHP_EOL . ( $failures ? "FAILED: $failures of $checks" : "ALL $checks CHECKS PASSED" ) . PHP_EOL;
exit( $failures ? 1 : 0 );
