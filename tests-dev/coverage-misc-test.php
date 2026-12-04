<?php
/**
 * Standalone test (fix-coverage-misc-1122):
 *  1 SMS: billing phone normalized before substitution; recipients split only on , ، ; newlines
 *  2 failed-event cleanup: metadata-only scan, unpreservable rows skipped/reported once, no pinned catch-up
 *  3 revenue summary: SQL keyset build (no WC_Order loads), incremental record apply, legacy reported apart
 *  4 automatic shipping: once applied, no reads and no re-disable on wp-admin; one-time notice
 *  5 cache purge: overflow carried (bounded) instead of dropped, drained by the runner
 *  6 held products: availability note, no stock change
 *
 * Run: php tests-dev/coverage-misc-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }
require __DIR__ . '/sqlite-wpdb-stub.php';

$GLOBALS['wpdb'] = new Sqlite_Test_WPDB();
$wpdb            = $GLOBALS['wpdb'];
$GLOBALS['t_options']  = array();
$GLOBALS['t_meta']     = array();
$GLOBALS['t_problems'] = array();
$GLOBALS['t_is_admin'] = true;
$GLOBALS['t_wc_get_order_calls'] = 0;

class WP_Error { public function __construct( $c = '', $m = '' ) {} }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['t_options'][ $k ] ); return true; }
function get_post_meta( $id, $k, $single = false ) { return $GLOBALS['t_meta'][ $id ][ $k ] ?? ''; }
function maybe_unserialize( $v ) { return is_string( $v ) && preg_match( '/^[aOs]:/', $v ) ? unserialize( $v ) : $v; }
function is_admin() { return $GLOBALS['t_is_admin']; }
function wc_get_order( $id ) { $GLOBALS['t_wc_get_order_calls']++; return false; }
function esc_html( $v ) { return htmlspecialchars( (string) $v ); }
function current_user_can( $c ) { return true; }

class Mobo_Core_Problem_Report {
	public static function record( $code, $args = array() ) { $GLOBALS['t_problems'][] = $code; return 'id'; }
}
class Mobo_Core_Sync_Event_Store { public static function table_name() { return 'wp_mobo_sync_events'; } }
class Mobo_Core_Sync_Health {
	public static function preserve_terminal_update_variant_evidence( $payload, $version, $error, $type, $guid ) { $GLOBALS['t_preserved'][] = $payload; return true; }
}
class Mobo_Core_Money_Policy {
	public static function get_source_contract( $connection_id = 0, $fresh = false ) {
		$units = array( 0 => 'IRT', 5 => 'IRT', 6 => 'IRR' );
		return array( 'unit' => $units[ absint( $connection_id ) ] ?? 'IRT' );
	}
	public static function normalize_unit( $unit ) {
		$u = strtoupper( trim( (string) $unit ) );
		$map = array( 'TOMAN' => 'IRT', 'RIAL' => 'IRR' );
		return $map[ $u ] ?? $u;
	}
}
class Mobo_Core_Settings {
	public static function get( $k, $d = null ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
	public static function update( $k, $v, $a = false ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-sms-notifications.php';
require $inc . 'class-mobo-core-maintenance.php';
require $inc . 'class-mobo-core-revenue-ledger.php';
require $inc . 'class-mobo-core-automatic-shipping.php';
require_once $inc . 'class-mobo-core-source-brand.php';
require $inc . 'class-mobo-core-cache-purger.php';
require $inc . 'class-mobo-core-source-visibility.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}

/* ---------------------------------------------------------------- 1 */
echo "1 SMS recipients\n";
$S = 'Mobo_Core_SMS_Notifications';
check( '09123456789' === $S::normalize_mobile_static( '0912 345 6789' ), 'spaces stripped' );
check( '09123456789' === $S::normalize_mobile_static( '+98 912-345-6789' ), '+98 with spaces/dashes -> 0' );
check( '09123456789' === $S::normalize_mobile_static( '0098 912 345 6789' ), '0098 -> 0' );
check( '09123456789' === $S::normalize_mobile_static( '۰۹۱۲ ۳۴۵ ۶۷۸۹' ), 'Persian digits' );
check( array( '0912 345 6789' ) === $S::split_recipient_candidates( '0912 345 6789' ), 'a spaced number stays one recipient' );
check( array( '09121111111', '09122222222', '09123333333', '09124444444' ) === $S::split_recipient_candidates( "09121111111, 09122222222\n09123333333; 09124444444" ), 'split on , ; and newlines' );
check( array( '09121111111', '09122222222' ) === $S::split_recipient_candidates( '09121111111، 09122222222' ), 'split on Arabic comma' );
check( array( '09121111111', '09122222222' ) === $S::split_recipient_candidates( '09121111111 09122222222' ), 'older space-separated list still works' );
$sms_src = file_get_contents( $inc . 'class-mobo-core-sms-notifications.php' );
check( false !== strpos( $sms_src, '$customer = $this->normalize_mobile_number( $this->get_order_billing_phone( $order ) );' ) && false === strpos( $sms_src, "preg_split( '/[\\s,،;]+/u', \$raw )" ), 'billing phone normalized before substitution; no whitespace split of the substituted text' );

/* ---------------------------------------------------------------- 2 */
echo "2 failed-event cleanup\n";
$wpdb->pdo->exec( "CREATE TABLE wp_mobo_sync_events (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER DEFAULT 0, status TEXT, event_type TEXT, entity_type TEXT DEFAULT '', entity_guid TEXT DEFAULT '', event_version TEXT DEFAULT '', try_count INTEGER DEFAULT 0, payload_json TEXT DEFAULT '', last_error TEXT DEFAULT '', updated_at TEXT)" );
$old = '2020-01-01 00:00:00';
$ins = static function ( $cid, $type, $tries, $error, $payload ) use ( $wpdb, $old ) {
	$st = $wpdb->pdo->prepare( "INSERT INTO wp_mobo_sync_events (connection_id, status, event_type, try_count, payload_json, last_error, updated_at) VALUES (?, 'failed', ?, ?, ?, ?, ?)" );
	$st->execute( array( $cid, $type, $tries, $payload, $error, $old ) );
};
$ins( 0, 'UpdateVariant', 5, 'Incomplete Mobo variant attributes. x', '{"big":1}' ); // unpreservable (no owner), oldest
$ins( 0, 'UpdateVariant', 6, 'Incomplete Mobo variant attributes. y', '{"big":2}' ); // unpreservable
$ins( 7, 'ProductUpdated', 1, 'boom', str_repeat( 'p', 5000 ) );
$ins( 7, 'UpdateVariant', 5, 'Incomplete Mobo variant attributes. z', '{"keep":3}' ); // preservable terminal
$ins( 8, 'ProductUpdated', 2, 'boom', str_repeat( 'q', 5000 ) );
$wpdb->pdo->exec( "INSERT INTO wp_mobo_sync_events (connection_id, status, event_type, try_count, payload_json, last_error, updated_at) VALUES (0, 'failed', 'UpdateVariant', 6, 'x', NULL, '{$old}')" ); // NULL last_error, 5+ tries: NOT (TRUE AND TRUE AND NULL) was NULL -> skipped forever
$wpdb->pdo->exec( "INSERT INTO wp_mobo_sync_events (connection_id, status, event_type, try_count, payload_json, last_error, updated_at) VALUES (NULL, 'failed', 'UpdateVariant', 5, 'x', 'Incomplete Mobo variant attributes. n', '{$old}')" ); // NULL owner: unpreservable
$clean = new ReflectionMethod( 'Mobo_Core_Maintenance', 'cleanup_failed_sync_events' );
$clean->setAccessible( true );
$wpdb->queries = array();
$GLOBALS['t_preserved'] = array();
$r = $clean->invoke( null, 'wp_mobo_sync_events', '2025-01-01 00:00:00', 500, microtime( true ) + 5 );
check( 4 === $r['deleted'], 'newer failed rows are cleaned although older unpreservable rows exist (incl. a NULL last_error row)' );
check( 3 === $r['unpreservable'] && 0 === $r['blocked'], 'unpreservable rows counted separately (not "blocked"), incl. a NULL connection_id row' );
check( false === $r['likelyRemaining'], 'likelyRemaining false: maintenance is not pinned to the 5-minute catch-up' );
check( 3 === absint( $wpdb->get_var( 'SELECT COUNT(*) FROM wp_mobo_sync_events' ) ), 'unpreservable rows are kept as evidence' );
check( 0 === absint( $wpdb->get_var( 'SELECT COUNT(*) FROM wp_mobo_sync_events WHERE last_error IS NULL' ) ), 'review: a failed row with NULL last_error is cleaned (NOT (... NULL ...) used to skip it)' );
check( array( array( 'keep' => 3 ) ) === $GLOBALS['t_preserved'], 'preservable terminal evidence still preserved (payload loaded for it)' );
$scan = array_values( array_filter( $wpdb->queries, static function ( $q ) { return 0 === strpos( ltrim( $q ), 'SELECT id, connection_id' ); } ) );
check( ! empty( $scan ) && false === strpos( $scan[0], 'payload_json' ), 'the scan selects metadata only (no payload_json)' );
check( 1 === count( array_keys( $GLOBALS['t_problems'], 'sync_event_unpreservable', true ) ), 'reported once' );
$clean->invoke( null, 'wp_mobo_sync_events', '2025-01-01 00:00:00', 500, microtime( true ) + 5 );
check( 1 === count( array_keys( $GLOBALS['t_problems'], 'sync_event_unpreservable', true ) ), 'not reported again while the count is unchanged' );

/* ---------------------------------------------------------------- 3 */
echo "3 revenue summary\n";
$wpdb->pdo->exec( "DELETE FROM wp_posts; DELETE FROM wp_postmeta;" );
$add_order = static function ( $id, $record, $owner = 0, $type = 'shop_order', $status = 'wc-completed' ) use ( $wpdb ) {
	$wpdb->pdo->exec( "INSERT INTO wp_posts (ID, post_type, post_status) VALUES ({$id}, '{$type}', '{$status}')" );
	$st = $wpdb->pdo->prepare( 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)' );
	$st->execute( array( $id, '_mobo_revenue_ledger_version', '1' ) );
	$st->execute( array( $id, '_mobo_revenue_ledger_v1', serialize( $record ) ) );
	if ( $owner > 0 ) { $st->execute( array( $id, '_mobo_revenue_connection_id', (string) $owner ) ); }
};
$rec = static function ( $id, $sales, $cost, $converted, $cid = 5, $at = null ) {
	$at = null === $at ? time() - 86400 : $at;
	$r = array( 'schemaVersion' => 1, 'orderId' => $id, 'connectionId' => $cid, 'currency' => 'IRT', 'itemCount' => 1, 'quantity' => 1, 'customerSales' => $sales, 'customerTax' => 0, 'moboCost' => $cost, 'grossProfit' => $sales - $cost, 'orderCompletedAtUnix' => $at, 'calculatedAtUnix' => $at );
	if ( $converted ) { $r['costConverted'] = true; $r['costUnit'] = 'IRT'; $r['costSourceUnit'] = 'IRR'; }
	return $r;
};
$add_order( 101, $rec( 101, 1000, 600, true ) );
$add_order( 102, $rec( 102, 2000, 1500, true, 0 ), 6 );          // owner from order meta
$add_order( 103, $rec( 103, 5000, 4000, false ) );                // 10.33.67-shaped, Source IRT = order IRT: counts normally
$add_order( 107, $rec( 107, 800, 5000, false, 6 ) );              // 10.33.67-shaped, Source IRR != order IRT: legacy (unconverted)
$add_order( 104, $rec( 104, 9999, 1, true ), 0, 'shop_order', 'trash' );   // trashed: excluded
$add_order( 105, $rec( 105, 7777, 1, true ), 0, 'shop_order_refund' );     // other type: excluded
$ledger = new Mobo_Core_Revenue_Ledger();
$GLOBALS['t_wc_get_order_calls'] = 0;
$all = $ledger->get_summary( 0 );
check( 'complete' === $all['summaryStatus'] && 3 === $all['recordCount'], 'installation summary: 2 flagged + 1 flagless same-unit record (trash / refunds excluded)' );
check( 1 === count( $all['allTime'] ) && 8000.0 === $all['allTime'][0]['customerSales'] && 1900.0 === $all['allTime'][0]['grossProfit'], 'review: a 10.33.67-shaped record with Source unit = order currency counts normally' );
check( 1 === $all['legacyUnconverted']['recordCount'] && 5000.0 === $all['legacyUnconverted']['totals'][0]['moboCost'], 'review: only the flagless record whose Source unit (IRR) differs from the order currency (IRT) is legacy' );
check( 0 === $GLOBALS['t_wc_get_order_calls'], 'no WC_Order loaded to build the summary' );
$c6 = $ledger->get_summary( 6 );
check( 1 === $c6['recordCount'] && 2000.0 === $c6['allTime'][0]['customerSales'] && 1 === $c6['legacyUnconverted']['recordCount'], 'connection scope uses the order owner meta for records without connectionId' );
$wpdb->queries = array();
$apply = new ReflectionMethod( $ledger, 'apply_record_to_summary_cache' );
$apply->setAccessible( true );
$apply->invoke( $ledger, $rec( 106, 3000, 1000, true ) );
$queries_for_apply = count( $wpdb->queries );
$all2 = $ledger->get_summary( 0 );
check( 0 === $queries_for_apply && 0 === count( $wpdb->queries ), 'a new record updates the cached summary without any query (no rebuild)' );
check( 4 === $all2['recordCount'] && 11000.0 === $all2['allTime'][0]['customerSales'] && 106 === $all2['recent'][0]['orderId'], 'incremental totals and recent list' );
check( ! isset( $all2['recent'][0]['calculatedAtUnix'] ), 'internal sort key not exposed' );
$rl_src = file_get_contents( $inc . 'class-mobo-core-revenue-ledger.php' );
check( false !== strpos( $rl_src, "'costConverted'        => true," ) && false !== strpos( $rl_src, "'costUnit'" ), 'new records carry costUnit / costSourceUnit / costConverted' );
check( false !== strpos( $rl_src, 'const BUILD_BUDGET_SECONDS = 3.0;' ) && false === strpos( $rl_src, 'private function build_summary( $connection_id' ), 'unbounded build replaced by the time-budgeted keyset build' );

/* ---------------------------------------------------------------- 4 */
echo "4 automatic shipping\n";
$GLOBALS['t_options']['mobo_core_shipping_mapping_only_policy_version'] = '1';
$GLOBALS['t_options']['woocommerce_flat_rate_44_settings'] = array( 'enabled' => 'yes' ); // merchant re-enabled
$GLOBALS['t_options']['mobo_core_shipping_store_fallback_instances'] = array( 44 );
$wpdb->queries = array();
$res = ( new Mobo_Core_Automatic_Shipping() )->retire_legacy_runtime( 'policy-10.33.0' );
check( ! empty( $res['alreadyApplied'] ) && 0 === count( $wpdb->queries ), 'applied policy on wp-admin: early return, no SELECT' );
check( 'yes' === $GLOBALS['t_options']['woocommerce_flat_rate_44_settings']['enabled'], 'merchant re-enable respected' );
$GLOBALS['t_options']['mobo_core_shipping_retired_notice'] = array( 'count' => 2, 'at' => time() );
ob_start();
( new Mobo_Core_Automatic_Shipping() )->render_retired_methods_notice();
$html = ob_get_clean();
ob_start();
( new Mobo_Core_Automatic_Shipping() )->render_retired_methods_notice();
$html2 = ob_get_clean();
check( false !== strpos( $html, 'notice' ) && '' === $html2, 'one-time admin notice' );
$as_src = file_get_contents( $inc . 'class-mobo-core-automatic-shipping.php' );
check( false !== strpos( $as_src, "if ( ! \$force && isset( \$retired[ 'flat_rate:' . \$instance_id ] ) )" ), 'each legacy instance is disabled once (repair can still force)' );

/* ---------------------------------------------------------------- 5 */
echo "5 cache purge overflow\n";
$P = 'Mobo_Core_Cache_Purger';
check( 0 === $P::carry_overflow( array( 'https://s/a', 'https://s/b' ), array( 1, 2 ) ), 'overflow carried, nothing dropped' );
check( 0 === $P::carry_overflow( array( 'https://s/b', 'https://s/c' ), array( 2, 3 ) ), 'merged and de-duplicated' );
$o = $GLOBALS['t_options']['mobo_core_cache_purge_overflow'];
check( array( 'https://s/a', 'https://s/b', 'https://s/c' ) === $o['urls'] && array( 1, 2, 3 ) === $o['productIds'], 'oldest first, unique' );
$many = array();
for ( $i = 0; $i < 1200; $i++ ) { $many[] = 'https://s/p' . $i; }
check( 203 === $P::carry_overflow( $many, array() ), 'bounded: only what exceeds 1000 is dropped (reported as stale)' );
check( 1000 === count( $GLOBALS['t_options']['mobo_core_cache_purge_overflow']['urls'] ), 'bound kept' );
$cp_src = file_get_contents( $inc . 'class-mobo-core-cache-purger.php' );
check( false !== strpos( $cp_src, '$stale_count          = self::carry_overflow( $deferred_urls, $deferred_product_ids );' ) && false !== strpos( $cp_src, '$drained = self::drain_overflow();' ), 'flush carries the overflow and the runner drains it (archive interval 0)' );

/* ---------------------------------------------------------------- 6 */
echo "6 held products availability note\n";
class T_Product {
	public $id; public $meta = array();
	public function __construct( $id, $meta = array() ) { $this->id = $id; $this->meta = $meta; }
	public function get_id() { return $this->id; }
	public function get_parent_id( $c = 'view' ) { return 0; }
	public function get_meta( $k, $single = true, $c = 'view' ) { return $this->meta[ $k ] ?? ''; }
}
$V = 'Mobo_Core_Source_Visibility';
$GLOBALS['t_meta'][301]['_mbcore_attribute_hold'] = '1';
check( 'موقتاً قابل سفارش نیست' === $V::filter_availability_text( 'In stock', new T_Product( 301 ) ), 'attribute-held product shows the hold note' );
check( 'In stock' === $V::filter_availability_text( 'In stock', new T_Product( 302 ) ), 'normal product unchanged' );
$hidden = new T_Product( 303, array( '_mobo_source_hidden' => '1' ) );
$GLOBALS['t_meta'][303]['_mbcore_attribute_hold'] = '1';
check( 'Out of stock' === $V::filter_availability_text( 'Out of stock', $hidden ), 'Source-blocked product keeps WooCommerce\'s own text' );
check( true === $V::filter_in_stock( true, new T_Product( 301 ) ) && 'instock' === $V::filter_stock_status( 'instock', new T_Product( 301 ) ), 'held product stock is not changed' );
check( false === $V::filter_purchasable( true, new T_Product( 301 ) ), 'held product still not purchasable' );
$sv_src = file_get_contents( $inc . 'class-mobo-core-source-visibility.php' );
check( false !== strpos( $sv_src, "add_filter( 'woocommerce_get_availability_text', array( __CLASS__, 'filter_availability_text' ), 50, 2 );" ), 'availability filter registered' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
