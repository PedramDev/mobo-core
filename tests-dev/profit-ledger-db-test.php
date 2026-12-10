<?php
/**
 * "دفتر سود" admin list (owner request 2026-12-10: show the revenue ledger to
 * store managers). Mobo_Core_Revenue_Ledger::list_records() reads the immutable
 * ledger rows newest first with a keyset cursor, on BOTH order stores (posts
 * and HPOS), and the summary (oldest-first path) is unchanged.
 *
 *  [1] posts store: newest first, pages of 3 via nextBefore, nothing skipped or repeated;
 *      trashed orders, other post types and copied records are not listed;
 *  [2] Connection scope: only that Connection's records (owner from record or order meta);
 *  [3] order status passes through (refunded after completion is shown as such);
 *      a pre-conversion record with a different Source unit is flagged legacy;
 *  [4] the summary (ascending SQL) still counts the same records and totals;
 *  [5] HPOS store: the same list from wc_orders / wc_orders_meta;
 *  [6] a failed read returns error=true and no cursor (never a silent empty ledger);
 *  [7] list_records writes nothing (no option, no meta);
 *  [8] owner decision 2026-12-10: orders refunded/cancelled after completion stay
 *      in the list but leave the totals; a status change in or out invalidates them.
 *
 * Runs the real SQL: a MySQL/MariaDB scratch database (created and dropped) when
 * MOBO_TEST_MYSQL_* / tests-dev/.db-test.env is configured and reachable, else an
 * in-memory SQLite database. See tests-dev/README-db-tests.md.
 *
 * Run: php tests-dev/profit-ledger-db-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );
require_once __DIR__ . '/db-test-env.php';
/* Real MySQL/MariaDB when configured and reachable; otherwise a real in-memory
 * SQLite database runs the same SQL (the ledger queries are portable). */
$pdo = null; $engine = 'sqlite'; $dbname = '';
$host = getenv( 'MOBO_TEST_MYSQL_HOST' );
$pass = getenv( 'MOBO_TEST_MYSQL_PASS' );
if ( false === $pass && '1' === getenv( 'MOBO_TEST_MYSQL_NOPASS' ) ) {
	$pass = ''; /* a local WAMP root without password (PowerShell cannot set an empty variable) */
}
if ( false !== $host && false !== $pass && extension_loaded( 'pdo_mysql' ) ) {
	try {
		$pdo = new PDO( 'mysql:host=' . $host . ';port=' . (int) ( getenv( 'MOBO_TEST_MYSQL_PORT' ) ?: 3306 ) . ';charset=utf8mb4', (string) ( getenv( 'MOBO_TEST_MYSQL_USER' ) ?: 'root' ), $pass, array( PDO::ATTR_TIMEOUT => 3 ) );
		$dbname = 'mobo_profit_ledger_test_' . getmypid();
		$pdo->exec( "CREATE DATABASE `{$dbname}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" );
		$pdo->exec( "USE `{$dbname}`" );
		register_shutdown_function( static function () use ( $pdo, $dbname ) { $pdo->exec( "DROP DATABASE IF EXISTS `{$dbname}`" ); } );
		$engine = 'mysql';
	} catch ( Exception $e ) {
		$pdo = null;
	}
}
if ( null === $pdo ) {
	if ( ! extension_loaded( 'pdo_sqlite' ) ) { echo "skipped: neither MySQL nor pdo_sqlite available
"; exit( 0 ); }
	$pdo = new PDO( 'sqlite::memory:' );
}
$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT );
echo "engine: {$engine}
";

$GLOBALS['checks'] = 0; $GLOBALS['fails'] = 0;
function t_check( $c, $l ) { $GLOBALS['checks']++; if ( $c ) { echo "  ok   - {$l}\n"; return; } $GLOBALS['fails']++; echo "  FAIL - {$l}\n"; }
function t_same( $e, $a, $l ) { t_check( $e === $a, $l . ( $e === $a ? '' : ' (expected ' . var_export( $e, true ) . ', got ' . var_export( $a, true ) . ')' ) ); }

/* --- minimal WordPress --- */
$GLOBALS['opts'] = array();
$GLOBALS['option_writes'] = 0;
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_text_field( $t ) { return trim( (string) $t ); }
function maybe_unserialize( $v ) { if ( is_string( $v ) && ( 'b:0;' === $v || false !== @unserialize( $v ) ) ) { return unserialize( $v ); } return $v; }
function get_option( $n, $d = false ) { return array_key_exists( $n, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $n ] : $d; }
function update_option( $n, $v, $a = null ) { $GLOBALS['option_writes']++; $GLOBALS['opts'][ $n ] = $v; return true; }
function wc_get_order( $id ) { return false; } /* every test record carries its owner: no order object needed */

final class Pdo_WPDB {
	public $prefix = 'wp_'; public $posts = 'wp_posts'; public $postmeta = 'wp_postmeta'; public $last_error = ''; private $p;
	public $fail_like = array(); public $log = array();
	public function __construct( $p ) { $this->p = $p; }
	public function prepare( $q, ...$a ) {
		if ( 1 === count( $a ) && is_array( $a[0] ) ) { $a = $a[0]; }
		$i = 0; $p = $this->p;
		return preg_replace_callback( '/%[dsf]/', static function ( $m ) use ( &$i, $a, $p ) { $v = $a[ $i++ ]; return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? (string) (float) $v : $p->quote( (string) $v ) ); }, $q );
	}
	private function run( $q ) {
		$this->log[] = $q;
		foreach ( (array) $this->fail_like as $needle ) {
			if ( '' !== $needle && false !== stripos( $q, $needle ) ) { $this->last_error = 'simulated failure'; return false; }
		}
		$r = $this->p->query( $q ); $e = $this->p->errorInfo(); $this->last_error = $r ? '' : (string) ( $e[2] ?? 'error' ); return $r;
	}
	public function query( $q ) { $r = $this->run( $q ); return false === $r ? false : $r->rowCount(); }
	public function get_results( $q, $o = null ) { $r = $this->run( $q ); return $r ? $r->fetchAll( PDO::FETCH_ASSOC ) : array(); }
	public function get_var( $q ) { $r = $this->run( $q ); if ( ! $r ) { return null; } $row = $r->fetch( PDO::FETCH_NUM ); return $row ? $row[0] : null; }
}
$db = new Pdo_WPDB( $pdo );
$GLOBALS['wpdb'] = $db;

/* HPOS switch, as WooCommerce exposes it. */
eval( 'namespace Automattic\\WooCommerce\\Utilities; class OrderUtil { public static $on = false; public static function custom_orders_table_usage_is_enabled() { return self::$on; } }' );

require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-revenue-ledger.php';

/* --- schema --- */
$ai = 'mysql' === $engine ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
$pdo->exec( 'CREATE TABLE wp_posts (ID BIGINT PRIMARY KEY, post_type VARCHAR(20), post_status VARCHAR(20))' );
$pdo->exec( "CREATE TABLE wp_postmeta (meta_id {$ai}, post_id BIGINT, meta_key VARCHAR(255), meta_value LONGTEXT)" );
$pdo->exec( 'CREATE TABLE wp_wc_orders (id BIGINT PRIMARY KEY, type VARCHAR(20), status VARCHAR(20))' );
$pdo->exec( "CREATE TABLE wp_wc_orders_meta (id {$ai}, order_id BIGINT, meta_key VARCHAR(255), meta_value LONGTEXT)" );

$now = time();
function rec( $id, $conn, $sales, $cost, $extra = array() ) {
	global $now;
	return array_merge(
		array(
			'schemaVersion' => 1, 'orderId' => $id, 'moboOrderId' => 9000 + $id, 'connectionId' => $conn, 'currency' => 'IRT',
			'itemCount' => 1, 'quantity' => 2, 'customerSales' => $sales, 'customerTax' => 0, 'moboCost' => $cost,
			'grossProfit' => $sales - $cost, 'grossMarginPercent' => $sales > 0 ? round( ( $sales - $cost ) / $sales * 100, 2 ) : 0,
			'orderCompletedAt' => gmdate( 'c', $now - $id * 3600 ), 'orderCompletedAtUnix' => $now - $id * 3600,
			'calculatedAt' => gmdate( 'c', $now - $id * 3600 ), 'calculatedAtUnix' => $now - $id * 3600,
			'costUnit' => 'IRT', 'costSourceUnit' => 'IRT', 'costConverted' => true,
		),
		$extra
	);
}
/* id => [post_type, status, record|null, owner meta] */
$fixture = array(
	101 => array( 'shop_order', 'wc-completed', rec( 101, 1, 1000000, 800000 ), 1 ),
	102 => array( 'shop_order', 'wc-completed', rec( 102, 1, 500000, 550000 ), 1 ),   // a loss
	103 => array( 'shop_order', 'wc-completed', rec( 103, 2, 700000, 600000 ), 2 ),   // other Connection
	104 => array( 'shop_order', 'trash', rec( 104, 1, 900000, 100000 ), 1 ),          // trashed: never listed
	105 => array( 'shop_order', 'wc-refunded', rec( 105, 1, 300000, 200000 ), 1 ),    // refunded after completion
	106 => array( 'shop_order', 'wc-completed', rec( 999, 1, 400000, 100000 ), 1 ),   // copied record of order 999
	107 => array( 'shop_order_refund', 'wc-completed', rec( 107, 1, 1, 1 ), 1 ),      // other order type
	108 => array( 'shop_order', 'wc-completed', rec( 108, 1, 2000000, 15000000, array( 'costConverted' => false, 'costSourceUnit' => 'IRR' ) ), 1 ), // legacy
	109 => array( 'shop_order', 'wc-completed', rec( 109, 0, 600000, 450000 ), 1 ),   // owner only in order meta
	110 => array( 'shop_order', 'wc-completed', rec( 110, 1, 800000, 700000 ), 1 ),
	111 => array( 'shop_order', 'wc-processing', null, 0 ),                           // no ledger record
);
$esc = static function ( $v ) use ( $pdo ) { return $pdo->quote( (string) $v ); };
foreach ( $fixture as $id => $f ) {
	$pdo->exec( "INSERT INTO wp_posts VALUES ({$id}, " . $esc( $f[0] ) . ', ' . $esc( $f[1] ) . ')' );
	$pdo->exec( "INSERT INTO wp_wc_orders VALUES ({$id}, " . $esc( $f[0] ) . ', ' . $esc( $f[1] ) . ')' );
	if ( null === $f[2] ) { continue; }
	foreach ( array( '_mobo_revenue_ledger_version' => '1', '_mobo_revenue_ledger_v1' => serialize( $f[2] ), '_mobo_revenue_connection_id' => (string) $f[3] ) as $k => $v ) {
		$pdo->exec( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES ({$id}, " . $esc( $k ) . ', ' . $esc( $v ) . ')' );
		$pdo->exec( "INSERT INTO wp_wc_orders_meta (order_id, meta_key, meta_value) VALUES ({$id}, " . $esc( $k ) . ', ' . $esc( $v ) . ')' );
	}
}

$ledger = new Mobo_Core_Revenue_Ledger();
$walk = static function ( $conn, $per ) use ( $ledger ) {
	$ids = array(); $before = 0; $pages = 0; $by_id = array();
	do {
		$page = $ledger->list_records( $conn, $before, $per );
		$pages++;
		foreach ( $page['records'] as $r ) { $ids[] = $r['orderId']; $by_id[ $r['orderId'] ] = $r; }
		$before = $page['nextBefore'];
	} while ( $before > 0 && $pages < 20 );
	return array( $ids, $pages, $by_id );
};

foreach ( array( 'posts' => false, 'HPOS' => true ) as $store => $hpos ) {
	\Automattic\WooCommerce\Utilities\OrderUtil::$on = $hpos;
	echo "[{$store}] installation scope, pages of 3\n";
	$first = $ledger->list_records( 0, 0, 3 );
	t_same( array( 110, 109, 108 ), array_column( $first['records'], 'orderId' ), "{$store}: first page is the 3 newest ledger orders" );
	t_same( 108, $first['nextBefore'], "{$store}: next page continues below the last order shown" );
	list( $ids, $pages, $by_id ) = $walk( 0, 3 );
	t_same( array( 110, 109, 108, 105, 103, 102, 101 ), $ids, "{$store}: all pages together: every ledger order once, newest first; trash / refund-type / copied record left out" );
	t_check( $pages <= 4, "{$store}: 7 records in at most 4 pages ({$pages})" );

	echo "[{$store}] status and legacy flags\n";
	t_same( 'refunded', $by_id[105]['orderStatus'], "{$store}: an order refunded after completion shows status refunded" );
	t_same( 'completed', $by_id[101]['orderStatus'], "{$store}: wc- prefix removed from the status" );
	t_same( true, $by_id[108]['legacyUnconverted'], "{$store}: pre-conversion record with Source unit IRR on an IRT order is flagged" );
	t_same( false, $by_id[101]['legacyUnconverted'], "{$store}: a converted record is not flagged" );
	t_same( -50000.0, $by_id[102]['grossProfit'], "{$store}: a loss keeps its negative profit" );

	echo "[{$store}] Connection scope\n";
	list( $c1 ) = $walk( 1, 2 );
	t_same( array( 110, 109, 108, 105, 102, 101 ), $c1, "{$store}: Connection 1 lists its own records (109 owned through order meta)" );
	list( $c2 ) = $walk( 2, 2 );
	t_same( array( 103 ), $c2, "{$store}: Connection 2 lists only order 103" );

	echo "[{$store}] summary unchanged (ascending path)\n";
	$GLOBALS['opts'] = array();
	$sum = $ledger->get_summary( 0 );
	t_same( 'complete', $sum['summaryStatus'], "{$store}: summary completes" );
	t_same( 5, $sum['recordCount'], "{$store}: summary counts 5 records (legacy 108 and refunded 105 apart; trash / copied / refund type out)" );
	t_same( 1, $sum['legacyUnconverted']['recordCount'], "{$store}: summary reports 1 legacy record" );
	t_same( 1, $sum['excludedAfterCompletion']['recordCount'], "{$store}: the order refunded after completion is reported as excluded" );
	t_same( 3600000.0, (float) $sum['allTime'][0]['customerSales'], "{$store}: summary sales total without the refunded order" );
	t_same( 500000.0, (float) $sum['allTime'][0]['grossProfit'], "{$store}: summary profit total without the refunded order" );
	$GLOBALS['opts'] = array();
	$s1 = $ledger->get_summary( 1 );
	t_same( array( 4, 1 ), array( $s1['recordCount'], $s1['excludedAfterCompletion']['recordCount'] ), "{$store}: Connection 1 summary: 4 counted, refunded 105 excluded" );
	t_same( 400000.0, (float) $s1['allTime'][0]['grossProfit'], "{$store}: Connection 1 profit = 101 + 102 + 109 + 110" );
	$GLOBALS['opts'] = array();
	$s2 = $ledger->get_summary( 2 );
	t_same( array( 1, 100000.0 ), array( $s2['recordCount'], (float) $s2['allTime'][0]['grossProfit'] ), "{$store}: Connection 2 summary has only its own order" );
}

echo "[8] status change after completion\n";
final class WC_Order { public $meta; public function __construct( $m ) { $this->meta = $m; } public function get_meta( $k, $single = true ) { return $this->meta[ $k ] ?? ''; } }
$GLOBALS['opts'] = array( 'mobo_core_revenue_ledger_revision' => 4, Mobo_Core_Revenue_Ledger::OPTION_CACHE => array( 'revision' => 4, 'entries' => array( 'all' => array() ) ) );
function delete_option( $n ) { unset( $GLOBALS['opts'][ $n ] ); return true; }
$ledger->handle_order_status_changed( 101, 'processing', 'completed', new WC_Order( array( '_mobo_revenue_ledger_version' => '1' ) ) );
t_same( 4, $GLOBALS['opts']['mobo_core_revenue_ledger_revision'], 'a change that does not touch refunded/cancelled keeps the cache' );
$ledger->handle_order_status_changed( 102, 'completed', 'cancelled', new WC_Order( array() ) );
t_same( 4, $GLOBALS['opts']['mobo_core_revenue_ledger_revision'], 'an order without a ledger record keeps the cache' );
$ledger->handle_order_status_changed( 101, 'completed', 'refunded', new WC_Order( array( '_mobo_revenue_ledger_version' => '1' ) ) );
t_same( 5, $GLOBALS['opts']['mobo_core_revenue_ledger_revision'], 'a ledger order refunded after completion invalidates the totals' );
t_check( ! isset( $GLOBALS['opts'][ Mobo_Core_Revenue_Ledger::OPTION_CACHE ] ), 'the cached summary is dropped' );
$ledger->handle_order_status_changed( 101, 'wc-refunded', 'wc-completed', new WC_Order( array( '_mobo_revenue_ledger_version' => '1' ) ) );
t_same( 6, $GLOBALS['opts']['mobo_core_revenue_ledger_revision'], 'back to completed (wc- prefix) invalidates again so it is counted again' );
t_same( array( 'refunded', 'cancelled' ), Mobo_Core_Revenue_Ledger::excluded_statuses(), 'excluded statuses are refunded and cancelled only' );
t_check( 'mobo_core_revenue_summary_cache' !== Mobo_Core_Revenue_Ledger::OPTION_CACHE && 'mobo_core_revenue_summary_build' !== Mobo_Core_Revenue_Ledger::OPTION_BUILD, 'caches built by earlier versions (without the exclusion) are not read' );
$hooks = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/mobo-core.php' );
t_check( false !== strpos( $hooks, "'woocommerce_order_status_changed'" ) && false !== strpos( $hooks, 'handle_order_status_changed( $order_id, $from, $to, $order )' ), 'the status-change hook is registered' );

echo "[6] failed read\n";
\Automattic\WooCommerce\Utilities\OrderUtil::$on = false;
$db->fail_like = array( '_mobo_revenue_ledger_v1' );
$failed = $ledger->list_records( 0, 0, 3 );
t_same( true, $failed['error'], 'a failed query is reported as an error' );
t_same( 0, $failed['nextBefore'], 'no cursor after a failed read' );
$db->fail_like = array();

echo "[7] read-only\n";
$writes = $GLOBALS['option_writes'];
$db->log = array();
$ledger->list_records( 0, 0, 25 );
$ledger->list_records( 1, 105, 25 );
t_same( $writes, $GLOBALS['option_writes'], 'list_records writes no option' );
$mutating = array_filter( $db->log, static function ( $q ) { return preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|CREATE)\b/i', $q ); } );
t_same( array(), array_values( $mutating ), 'list_records runs no writing SQL' );
$p = $ledger->list_records( 0, 105, 25 );
t_same( array( 103, 102, 101 ), array_column( $p['records'], 'orderId' ), 'a cursor in the middle continues below it' );
t_same( 0, $p['nextBefore'], 'last page has no next cursor' );

echo "\n" . ( $GLOBALS['fails'] ? "FAILED {$GLOBALS['fails']} of {$GLOBALS['checks']}" : "PASS: {$GLOBALS['checks']} checks" ) . "\n";
exit( $GLOBALS['fails'] ? 1 : 0 );
