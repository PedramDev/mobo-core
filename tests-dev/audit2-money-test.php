<?php
/**
 * fix-audit2-money-1122: money-path gaps from the second-round audit.
 *
 *  [1] G1  one decision per old/gap order: legacy (10.33.67) queue rows and
 *          upgrade-gap orders older than 24 h are held AND dequeued; the
 *          post-upgrade catch-up note is true; recent ones are bought.
 *  [2] G11 shared Source account: extra/missing cart rows are a race (bounded
 *          defer + rebuild; shopper checkout fails open); no auth retry for
 *          Checkout; cart_compare_failed re-checked by the recovery sweep.
 *  [3] G13 PHP kill before Checkout: no checkpoint -> automatic deferral (also
 *          for already "uncertain" orders); purchase time budget; Checkout
 *          timeout floor 15 s.
 *  [4] G3  re-provisioned money-unit mismatch: Mobo items refused before payment.
 *  [5] old deferred meta-queue orders no longer block the ones behind them.
 *  [6] #100 wall-clock cap / 3 min stale window / lease released on fatal.
 *  [7] #33 unverified Source Details reported.  [8] H1 completed by hand.
 *  [9] M1 aborted stays final.  [10] M2 token discovery needs matching lines.
 *  [11] M3 bounded rejected-Checkout retries.  [12] L3 ledger.
 *  [13] L4 sweep / window paging.  [14] L5 problems under the order's Connection.
 *  [15]-[19] mapping audit: variant guard, resolver deferral, shipping before
 *  Checkout, location problems, shipping cleanup.
 *  [20] a stale shipping cache forces one bounded refresh for held orders.
 *
 * Run: php tests-dev/audit2-money-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['opts']     = array();  // options
$GLOBALS['pm']    = array();  // post meta [id][key]
$GLOBALS['http']  = array();  // queued wp_remote_request responses
$GLOBALS['owner'] = array();  // woo product id => connection id (Custom Storage)
$GLOBALS['money_ok'] = false;
$GLOBALS['live_price'] = array(); // variation id => mobo_api_price
$GLOBALS['locked'] = false;

class WP_Error {
	private $c; private $m; private $d;
	public function __construct( $c = '', $m = '', $d = null ) { $this->c = $c; $this->m = $m; $this->d = $d; }
	public function get_error_code() { return $this->c; }
	public function get_error_message() { return $this->m; }
	public function get_error_data() { return $this->d; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['opts'][ $k ] ); return true; }
function wp_cache_delete( $k, $g = '' ) { return true; }
function apply_filters( $t, $v ) { return $v; }
function add_action() { return true; }
function add_filter() { return true; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function esc_url_raw( $u ) { return trim( (string) $u ); }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function home_url( $p = '' ) { return 'http://shop.test/'; }
function get_post_meta( $id, $k, $single = true ) { return isset( $GLOBALS['pm'][ $id ][ $k ] ) ? $GLOBALS['pm'][ $id ][ $k ] : ''; }
function WC() { return (object) array( 'cart' => null ); }
function wp_remote_request( $url, $args ) { $GLOBALS['http_calls'][] = $url; return array_shift( $GLOBALS['http'] ); }
function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? $r['code'] : 0; }
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? $r['body'] : ''; }
function wp_remote_retrieve_header( $r, $h ) { return ''; }
function current_user_can( $c ) { return true; }

final class Mobo_Core_Settings {
	public static function get( $k, $d = null ) { return get_option( $k, $d ); }
	public static function update( $k, $v, $a = false ) { return update_option( $k, $v ); }
	public static function delete( $k ) { return delete_option( $k ); }
	public static function enabled( $k, $d = '0' ) { return '1' === (string) get_option( $k, $d ); }
	public static function get_int( $k, $d, $min = 0, $max = PHP_INT_MAX ) { return max( $min, min( $max, (int) get_option( $k, $d ) ) ); }
}
final class Mobo_Core_Connection_Context {
	public static function get_effective_connection_id() { return 1; }
	public static function run( $id, $cb ) { return $cb(); }
}
final class Mobo_Core_Storage_Schema { public static function is_ready() { return true; } }
final class Mobo_Core_Product_State_Repository {
	public function get_owner_by_woo_product_id( $id ) { return isset( $GLOBALS['owner'][ $id ] ) ? array( 'connection_id' => $GLOBALS['owner'][ $id ] ) : null; }
}
final class Mobo_Core_Variant_State_Repository {
	public function get_owner_by_woo_variation_id( $id ) { return isset( $GLOBALS['owner'][ $id ] ) ? array( 'connection_id' => $GLOBALS['owner'][ $id ] ) : null; }
}
final class Mobo_Core_Money_Policy {
	public static function assert_compatible( $id, $fresh = false ) { return $GLOBALS['money_ok'] ? true : new WP_Error( 'x', 'monetary contract is missing' ); }
	public static function compatibility_status( $id, $fresh = false ) { return isset( $GLOBALS['money_status'] ) ? $GLOBALS['money_status'] : array( 'compatible' => (bool) $GLOBALS['money_ok'], 'code' => $GLOBALS['money_ok'] ? 'compatible' : 'money_unit_mismatch' ); }
	public static function normalize_unit( $u ) { return strtoupper( (string) $u ); }
	public static function store_unit() { return 'IRT'; }
	public static function get_mobo_api_price( $v, $p ) { return isset( $GLOBALS['live_price'][ $v ] ) ? $GLOBALS['live_price'][ $v ] : null; }
}
final class Mobo_Core_Lock {
	public static function acquire( $n, $ttl ) { return $GLOBALS['locked'] ? false : 'tok'; }
	public static function release( $n, $t ) { return true; }
	public static function is_locked( $n ) { return false; }
	public static function get_status( $n ) { return array( "active" => false ); }
}
final class Mobo_Core_Environment {
	public static function sleep_us( $us ) {}
	public static function try_set_time_limit( $s ) { $GLOBALS['tl_calls'][] = $s; return ! empty( $GLOBALS['tl_allowed'] ); }
	public static function ini( $k, $d = '' ) { return isset( $GLOBALS['ini'][ $k ] ) ? (string) $GLOBALS['ini'][ $k ] : (string) $d; }
}
final class Mobo_Core_Order_Submission_Policy { public static function is_enabled() { return true; } }

class WC_Product { public $id; public function __construct( $id = 1 ) { $this->id = $id; } public function get_id() { return $this->id; } public function get_sku() { return ""; } }
class WC_Order_Item_Product {
	public $meta = array(); public $p; public $v; public $n; public $saved = 0;
	public function __construct( $p, $v, $n, $meta = array() ) { $this->p = $p; $this->v = $v; $this->n = $n; $this->meta = $meta; }
	public function get_meta( $k, $s = true ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function delete_meta_data( $k ) { unset( $this->meta[ $k ] ); }
	public function get_product_id() { return $this->p; }
	public function get_variation_id() { return $this->v; }
	public function get_product() { return new WC_Product( $this->v > 0 ? $this->v : $this->p ); }
	public function get_name() { return $this->n; }
	public function get_sku() { return ''; }
	public function save() { $this->saved++; return 1; }
}
class WC_Order {
	public $id; public $items; public $meta = array(); public $status = 'processing'; public $notes = array();
	public function __construct( $id, $items, $meta = array() ) { $this->id = $id; $this->items = $items; $this->meta = $meta; }
	public function get_id() { return $this->id; }
	public function get_items( $t = 'line_item' ) { return $this->items; }
	public function get_status() { return $this->status; }
	public function get_meta( $k, $s = true ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function delete_meta_data( $k ) { unset( $this->meta[ $k ] ); }
	public function save() { return $this->id; }
	public function save_meta_data() { return true; }
	public function add_order_note( $n ) { $this->notes[] = $n; }
	public $created = 0; public $paid = 0; public $refunded = 0;
	public function get_date_created() { return $this->created ? new T_Date( $this->created ) : null; }
	public function get_date_paid() { return $this->paid ? new T_Date( $this->paid ) : null; }
	public function get_total_refunded() { return $this->refunded; }
	public function get_currency() { return 'IRT'; }
	public function has_status( $s ) { return in_array( $this->status, (array) $s, true ); }
}
final class T_Date { private $t; public function __construct( $t ) { $this->t = $t; } public function getTimestamp() { return $this->t; } }

if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
if ( ! defined( 'MOBO_CORE_VERSION' ) ) { define( 'MOBO_CORE_VERSION', '10.34.77' ); }
$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-order-price-review.php';
require_once $inc . 'class-mobo-core-source-brand.php';
require $inc . 'class-mobo-core-checkout-validator.php';
require $inc . 'class-mobo-core-upgrade-coordinator.php';
require $inc . 'class-mobo-core-post-upgrade-catchup.php';
require $inc . 'class-mobo-core-request-deadline.php';

$failures = 0; $checks = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $failures++; }
}
function call( $obj, $method, ...$args ) {
	$m = new ReflectionMethod( get_class( $obj ), $method );
	$m->setAccessible( true );
	return $m->invokeArgs( $obj, $args );
}
$V   = 'Mobo_Core_Checkout_Validator';
$PR  = 'Mobo_Core_Order_Price_Review';
$src = file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' );
function mobo_item( $p, $v, $conn, $pvid, $extra = array() ) {
	return new WC_Order_Item_Product( $p, $v, 'Item ' . $p, array_merge( array(
		Mobo_Core_Checkout_Validator::ITEM_META_IDENTITY_CAPTURED => 'yes', Mobo_Core_Checkout_Validator::ITEM_META_IS_MOBO => 'yes', Mobo_Core_Checkout_Validator::ITEM_META_CONNECTION_ID => $conn,
		Mobo_Core_Checkout_Validator::ITEM_META_PRODUCT_GUID => 'pg-' . $p, Mobo_Core_Checkout_Validator::ITEM_META_VARIANT_GUID => $v ? 'vg-' . $v : '', Mobo_Core_Checkout_Validator::ITEM_META_PORTAL_PRODUCT_ID => 1000 + $p, Mobo_Core_Checkout_Validator::ITEM_META_PORTAL_VARIANT_ID => $pvid,
	), $extra ) );
}

/* ---------------- extra harness for this suite ---------------- */
$GLOBALS['orders'] = array();
function wc_get_order( $id ) { return isset( $GLOBALS['orders'][ $id ] ) ? $GLOBALS['orders'][ $id ] : false; }
/** Honours status, meta_key/meta_value, meta_compare NOT EXISTS, offset/limit (ids ascending). */
function wc_get_orders( $args ) {
	$GLOBALS['last_query'] = $args;
	$ids = array();
	foreach ( $GLOBALS['orders'] as $id => $o ) {
		if ( isset( $args['status'] ) && ! in_array( $o->status, (array) $args['status'], true ) ) { continue; }
		if ( isset( $args['meta_key'] ) ) {
			$v = $o->get_meta( $args['meta_key'] );
			if ( isset( $args['meta_compare'] ) && 'NOT EXISTS' === $args['meta_compare'] ) { if ( '' !== $v ) { continue; } }
			elseif ( isset( $args['meta_value'] ) && (string) $args['meta_value'] !== (string) $v ) { continue; }
		}
		$ids[] = $id;
	}
	sort( $ids );
	$ids = array_slice( $ids, absint( $args['offset'] ?? 0 ), isset( $args['limit'] ) ? (int) $args['limit'] : null );
	return $ids;
}
function is_user_logged_in() { return ! empty( $GLOBALS['logged_in'] ); }
function wp_generate_uuid4() { return md5( uniqid( '', true ) . mt_rand() ); } // random_bytes may be disabled (disabled-functions suite).
function wc_format_decimal( $v ) { return (string) $v; }
function sanitize_title( $t ) { return trim( preg_replace( '/[^a-z0-9_\x{0600}-\x{06FF}]+/u', '-', mb_strtolower( (string) $t, 'UTF-8' ) ), '-' ); }
$GLOBALS['products'] = array();
function wc_get_product( $id ) { return $GLOBALS['products'][ $id ] ?? null; }
function trailingslashit( $p ) { return rtrim( (string) $p, '/\\' ) . '/'; }
function wp_mkdir_p( $d ) { return is_dir( $d ) || @mkdir( $d, 0777, true ); }
$GLOBALS['upload_base'] = '';
function wp_upload_dir( $a = null, $b = false ) { return '' === $GLOBALS['upload_base'] ? array( 'basedir' => '', 'error' => 'none' ) : array( 'basedir' => $GLOBALS['upload_base'], 'error' => false ); }
final class Lock_WPDB {
	public $posts = 'wp_posts'; public $postmeta = 'wp_postmeta';
	public $prefix = 'wp_';
	public $options = 'wp_options';
	public $last_error = '';
	public function prepare( $q, ...$a ) { return $q; }
	public function esc_like( $t ) { return addcslashes( (string) $t, '_%' ); }
	public function get_col( $q ) { return array(); }
	public function get_results( $q, $o = null ) { return array(); }
	public function query( $q ) { return 0; }
	public function get_row( $q, $o = null ) { return array( 'acquired' => '1', 'cid' => 5 ); }
	public function get_var( $q ) { return false !== strpos( $q, 'IS_USED_LOCK' ) ? '5' : '1'; }
}
final class Mobo_Core_Problem_Report {
	public static $log = array();
	public static function record( $code, $args ) { self::$log[] = array( 'record', $code, (string) ( $args['object_id'] ?? '' ), absint( $args['connection_id'] ?? 0 ) ); return 1; }
	public static function resolve( $code, $key, $cid = 0 ) { self::$log[] = array( 'resolve', $code, (string) $key, absint( $cid ) ); return 1; }
}
final class Mobo_Core_Shutdown_Guard {
	public static $locks = array();
	public static function track_lock( $n, $t ) { self::$locks[ $n ] = $t; }
	public static function untrack_lock( $n ) { unset( self::$locks[ $n ] ); }
}
class Qty_Item extends WC_Order_Item_Product { public $qty = 2; public function get_quantity() { return $this->qty; } }
final class Mobo_Core_Product_Identity_Policy {
	public static function is_mobo_object_id( $id ) { return isset( $GLOBALS['owner'][ absint( $id ) ] ); }
}
$GLOBALS['wpdb'] = new Lock_WPDB();
function order_at( $id, $paid_ago, $meta = array(), $refunded = 0 ) {
	$o = new WC_Order( $id, array( mobo_item( 80, 81, 1, 981 ) ), $meta );
	$o->paid = $paid_ago > 0 ? time() - $paid_ago : 0;
	$o->created = $o->paid;
	$o->refunded = $refunded;
	return $o;
}
function q_rows() { return get_option( 'mobo_core_mobo_order_submission_queue', array() ); }
$GLOBALS['owner'] = array( 80 => 1, 81 => 1 );
$H = 3600;

/* ------------------------------------------------------------------ */
echo "\n[1] G1 one decision per old / upgrade-gap order\n";
$GLOBALS['opts'] = array();
$cv = new $V();
check( true === call( $cv, 'order_queue_row_is_legacy', array( 'orderId' => 1, 'queueToken' => 'a', 'queuedAt' => 1 ) ) && false === call( $cv, 'order_queue_row_is_legacy', array( 'orderId' => 1, 'gen' => 2 ) ), 'row without gen marker = written by 10.33.67; gen=2 = this release' );
check( 2 === substr_count( $src, "'gen'        => self::ORDER_QUEUE_ROW_GEN," ), 'this release marks both its queue rows and its recovery markers' );
check( true === call( $cv, 'upgrade_order_exceeds_auto_window', order_at( 1, 30 * $H ), 0 ) && false === call( $cv, 'upgrade_order_exceeds_auto_window', order_at( 2, 10 * $H ), 0 ), 'paid 30 h ago -> not bought automatically; paid 10 h ago -> bought' );
check( true === call( $cv, 'upgrade_order_exceeds_auto_window', order_at( 3, 0 ), time() - 30 * $H ) && false === call( $cv, 'upgrade_order_exceeds_auto_window', order_at( 4, 0 ), time() - 2 * $H ) && true === call( $cv, 'upgrade_order_exceeds_auto_window', order_at( 5, 0 ), 0 ), 'unknown order date: queue time decides; nothing known -> held (fail closed)' );
check( false === call( $cv, 'upgrade_order_exceeds_auto_window', order_at( 6, 90 * $H, array( '_mobo_order_stale_override' => array( 'at' => time() ) ) ), 0 ), 'an administrator release wins' );

/* the queue processor: 24-48 h legacy rows are no longer bought */
$GLOBALS['money_ok'] = false;
$GLOBALS['money_status'] = array( 'compatible' => false, 'code' => 'money_unit_mismatch' );
$GLOBALS['opts'] = array( 'mobo_core_mobo_order_submission_queue' => array(
	'2001' => array( 'orderId' => 2001, 'queueToken' => 't2001', 'queuedAt' => time() - 30 * $H, 'context' => array() ),
	'2002' => array( 'orderId' => 2002, 'queueToken' => 't2002', 'queuedAt' => time(), 'gen' => 2, 'context' => array() ),
	'2003' => array( 'orderId' => 2003, 'queueToken' => 't2003', 'queuedAt' => time() - 10 * $H, 'context' => array() ),
) );
$GLOBALS['orders'] = array( 2001 => order_at( 2001, 30 * $H ), 2002 => order_at( 2002, 30 * $H ), 2003 => order_at( 2003, 10 * $H ) );
$cv = new $V();
$r = $cv->process_queued_mobo_order_submissions( 5, 'test' );
$o1 = $GLOBALS['orders'][2001]; $o2 = $GLOBALS['orders'][2002]; $o3 = $GLOBALS['orders'][2003];
check( 'held_stale' === $o1->get_meta( '_mobo_order_submit_status' ) && 'stale_legacy_queued' === $o1->get_meta( '_mobo_order_last_error_code' ) && '' === $o1->get_meta( '_mobo_order_submit_attempted' ), 'legacy row, paid 30 h ago (inside the old 48 h window) -> held, no purchase attempt' );
check( ! isset( q_rows()['2001'] ), '...and its queue row is removed (one decision: held, not queued)' );
check( false !== strpos( implode( ' ', $o1->notes ), 'بیش از ۲۴ ساعت' ), '...the order note says why (24 h)' );
check( 'failed' === $o2->get_meta( '_mobo_order_submit_status' ) && 'money_contract_incompatible' === $o2->get_meta( '_mobo_order_last_error_code' ), "this release's row of the same age goes on to the purchase path (only the 48 h guard applies to it)" );
check( 'failed' === $o3->get_meta( '_mobo_order_submit_status' ) && 'money_contract_incompatible' === $o3->get_meta( '_mobo_order_last_error_code' ), 'legacy row paid 10 h ago -> normal automatic path' );
$GLOBALS['locked'] = true;
$GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array( '2004' => array( 'orderId' => 2004, 'queueToken' => 't2004', 'queuedAt' => time() - 30 * $H, 'context' => array() ) );
$GLOBALS['orders'] = array( 2004 => order_at( 2004, 30 * $H ) );
$r = $cv->process_queued_mobo_order_submissions( 5, 'test' );
check( '' === $GLOBALS['orders'][2004]->get_meta( '_mobo_order_submit_status' ) && isset( q_rows()['2004'] ) && ! empty( $r['remaining'] ), 'order lease busy -> decided later, never bought in the meantime' );
$GLOBALS['locked'] = false;

/* post-upgrade catch-up: the note is true */
$GLOBALS['opts'] = array(
	'mobo_core_db_version' => '10.34.77', 'mobo_core_103412_connection_migrated_at' => time() - 60,
	/* merge-1122 (audit-2 H4): the catch-up only handles the recorded update gap. */
	'mobo_core_upgrade_gap_started_at' => time() - 40 * $H,
	'mobo_core_mobo_order_submission_queue' => array( '2101' => array( 'orderId' => 2101, 'queueToken' => 't2101', 'queuedAt' => time() - 30 * $H, 'context' => array() ) ),
);
$GLOBALS['orders'] = array( 2101 => order_at( 2101, 30 * $H ), 2102 => order_at( 2102, 2 * $H ), 2103 => order_at( 2103, 30 * $H, array( '_mobo_order_id' => 77 ) ) );
$cr = Mobo_Core_Post_Upgrade_Catchup::run();
$c1 = $GLOBALS['orders'][2101];
check( 'held_stale' === $c1->get_meta( '_mobo_order_submit_status' ) && ! isset( q_rows()['2101'] ) && in_array( 2101, $cr['review'], true ), 'catch-up "review" (30 h): held for Send/Dismiss AND its inherited 10.33.67 queue row removed' );
check( false !== strpos( implode( ' ', $c1->notes ), 'فاصله به‌روزرسانی' ) && false === strpos( implode( ' ', $c1->notes ), 'لطفاً سفارش را دستی بررسی کنید' ), '...with the hold note (no separate, contradictory review note)' );
check( in_array( 2102, $cr['queued'], true ) && isset( q_rows()['2102'] ) && 2 === q_rows()['2102']['gen'], 'paid 2 h ago -> queued for the automatic path (row of this release)' );
check( '' === $GLOBALS['orders'][2103]->get_meta( '_mobo_order_submit_status' ) && empty( $GLOBALS['orders'][2103]->notes ) && in_array( 2103, $cr['notHeld'] ?? array(), true ), 'remote evidence -> not held, no misleading note (reconciliation path)' );

/* migration-window catch-up: a migration longer than 24 h */
$GLOBALS['money_ok'] = true;
$GLOBALS['opts'] = array( 'mobo_core_db_version' => '10.34.77', 'mobo_core_migration_order_window' => array( 'since' => time() - 40 * $H, 'until' => time() - 60, 'legacyAutoOrder' => true, 'settingsPending' => true ) );
$GLOBALS['orders'] = array( 2201 => order_at( 2201, 30 * $H ), 2202 => order_at( 2202, 1 * $H ) );
$cv = new $V();
$wr = call( $cv, 'catch_up_migration_window_orders', 1 );
check( 'held_stale' === $GLOBALS['orders'][2201]->get_meta( '_mobo_order_submit_status' ) && 'stale_upgrade_gap' === $GLOBALS['orders'][2201]->get_meta( '_mobo_order_last_error_code' ), 'window order paid 30 h ago -> held (same 24 h rule as the catch-up)' );
check( 'held_stale' !== $GLOBALS['orders'][2202]->get_meta( '_mobo_order_submit_status' ) && 'stale_upgrade_gap' !== $GLOBALS['orders'][2202]->get_meta( '_mobo_order_last_error_code' ) && 'yes' === $GLOBALS['orders'][2202]->get_meta( '_mobo_order_window_checked' ), 'window order paid 1 h ago -> not held by the 24 h rule (normal queue path and its guards)' );

/* ------------------------------------------------------------------ */
echo "\n[2] G11 shared Source account\n";
$GLOBALS['opts'] = array();
$cv = new $V();
function cart_row( $cid, $vid, $qty, $status = 'approved' ) { return array( 'id' => $cid, 'quantity' => $qty, 'product' => array( 'variant' => array( 'id' => $vid, 'status' => array( $status ) ) ) ); }
$items = array( array( 'isMoboItem' => true, 'portalVariantId' => 981, 'quantity' => 2, 'name' => 'A' ) );
$snap_extra = array( 'cart' => array( 'items' => array( cart_row( 1, 981, 2 ), cart_row( 2, 555, 1 ) ) ) );
$e = call( $cv, 'compare_mobo_snapshot_with_items', $snap_extra, $items );
check( ! empty( $e ) && true === call( $cv, 'last_compare_is_shared_cart_race' ), "another site's item in the shared cart -> race" );
$e = call( $cv, 'compare_mobo_snapshot_with_items', array( 'cart' => array( 'items' => array() ) ), $items );
check( ! empty( $e ) && true === call( $cv, 'last_compare_is_shared_cart_race' ), 'our row missing (cleared by the other site) -> race' );
$e = call( $cv, 'compare_mobo_snapshot_with_items', array( 'cart' => array( 'items' => array( cart_row( 1, 981, 5 ) ) ) ), $items );
check( ! empty( $e ) && true === call( $cv, 'last_compare_is_shared_cart_race' ), 'more of our variant than ordered (other site added it too) -> race' );
$e = call( $cv, 'compare_mobo_snapshot_with_items', array( 'cart' => array( 'items' => array( cart_row( 1, 981, 1 ) ) ) ), $items );
check( ! empty( $e ) && false === call( $cv, 'last_compare_is_shared_cart_race' ), 'less than ordered (Source capped quantity) -> real mismatch, not a race' );
$bad = cart_row( 1, 981, 2, 'unavailable' );
$e = call( $cv, 'compare_mobo_snapshot_with_items', array( 'cart' => array( 'items' => array( $bad, cart_row( 2, 555, 1 ) ) ) ), $items );
check( ! empty( $e ) && false === call( $cv, 'last_compare_is_shared_cart_race' ), 'extra row PLUS an unavailable status -> real mismatch (status is never a race)' );
$e = call( $cv, 'compare_mobo_snapshot_with_items', array( 'cart' => array( 'items' => array( cart_row( 1, 981, 2 ) ) ) ), $items );
check( empty( $e ) && false === call( $cv, 'last_compare_is_shared_cart_race' ), 'matching cart -> no error, no race' );

$path = substr( $src, strpos( $src, '$compare_errors = $this->compare_mobo_snapshot_with_items( $snapshot, $items );' . "\n\t\t\tif ( ! empty( \$compare_errors ) ) {" ), 1600 );
$path = substr( $src, strpos( $src, '$compare_errors = $this->compare_mobo_snapshot_with_items( $snapshot, $items );' . "\n\t\t\tif ( ! empty( \$compare_errors ) ) {" ), 3200 );
check( false !== strpos( $path, "defer_mobo_order_submission( \$order, 'shared_cart_race'," ) && false !== strpos( $path, '$race_defers < self::SHARED_CART_RACE_MAX_DEFERS' ) && false !== strpos( $path, "'shared_cart_race_persistent'" ) && strpos( $path, "'shared_cart_race_persistent'" ) < strpos( $path, "'cart_compare_failed'" ), 'order path: race -> bounded deferral (rebuild), then long backoff (round 3: never failed); only a real mismatch -> cart_compare_failed' );
check( 4 === Mobo_Core_Checkout_Validator::SHARED_CART_RACE_MAX_DEFERS, 'bound: 4 deferrals (backoff 1, 2, 4, 8 min) before the administrator sees it' );
$shop = substr( $src, strpos( $src, "if ( ! empty( \$compare_errors ) && \$this->last_compare_is_shared_cart_race() ) {" ), 700 );
check( false !== strpos( $shop, "mobo_cart_validation_failed_open( 'shared_cart_race'" ), 'shopper checkout: race fails open (no "item not in this order" message to the shopper)' );
check( false !== strpos( $src, "\$checkout_payload, 'cart_checkout', false );" ) && false !== strpos( $src, "'mobo_core_order_auth_required' === \$checkout->get_error_code()" ) && false !== strpos( $src, "defer_mobo_order_submission( \$order, 'checkout_auth_changed'," ), 'Checkout: no automatic re-login + resend; a login prompt defers and rebuilds the cart' );
$auth_block = substr( $src, strpos( $src, "'mobo_core_order_auth_required' === \$checkout->get_error_code()" ), 600 );
check( false !== strpos( $auth_block, 'clear_order_remote_checkpoint( $order, false );' ), '...its checkpoint is cleared (Checkout was not processed), so no false "uncertain"' );
$sweep_o = new WC_Order( 2301, array( mobo_item( 80, 81, 1, 981 ) ), array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'cart_compare_failed' ) );
check( '' === call( $cv, 'held_order_recovery_reason', $sweep_o, 1 ), 'round 3: a cart_compare_failed order (merchant told it failed) is never revived by the sweep' );
$sweep_o->meta['_mobo_order_auto_recheck_count'] = 3;
check( '' === call( $cv, 'held_order_recovery_reason', $sweep_o, 1 ), '...bounded by the sweep recheck limit' );
$sweep_o2 = new WC_Order( 2302, array( mobo_item( 80, 81, 1, 981 ) ), array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'cart_compare_failed', '_mobo_order_pending_token' => 'x' ) );
check( '' === call( $cv, 'held_order_recovery_reason', $sweep_o2, 1 ), '...never with remote-attempt evidence' );

/* ------------------------------------------------------------------ */
echo "\n[3] G13 PHP kill before Checkout\n";
$GLOBALS['upload_base'] = sys_get_temp_dir() . '/mobo-audit2-' . getmypid();
$GLOBALS['opts'] = array();
$cv = new $V();
$run_meta = array( '_mobo_order_submit_status' => 'running', '_mobo_order_submit_attempted' => 'yes', '_mobo_order_submit_attempted_at' => time() - 3600, '_mobo_order_submit_attempt_key' => 'ak1' );
check( true === call( $cv, 'attempt_never_reached_checkout', new WC_Order( 1, array(), $run_meta ) ), 'attempt key, no checkpoint, no payment fence -> provably no Checkout' );
$m = $run_meta; unset( $m['_mobo_order_submit_attempt_key'] );
check( false === call( $cv, 'attempt_never_reached_checkout', new WC_Order( 2, array(), $m ) ), '10.33.67 attempt (no attempt key, no checkpoint existed then) -> never assumed safe' );
foreach ( array( '_mobo_order_pending_stage' => 'checkout_prepared', '_mobo_order_pending_token' => 'tok', '_mobo_order_pending_remote_id' => 9, '_mobo_order_pending_shipping_id' => 3 ) as $k => $v ) {
	check( false === call( $cv, 'attempt_never_reached_checkout', new WC_Order( 3, array(), array_merge( $run_meta, array( $k => $v ) ) ) ), "checkpoint $k present -> not safe" );
}
check( false === call( $cv, 'attempt_never_reached_checkout', new WC_Order( 4, array(), array_merge( $run_meta, array( '_mobo_order_id' => 5 ) ) ) ), 'already bought -> not applicable' );
call( $cv, 'persist_order_payment_guard', 5, 'payment_inflight', array() );
check( false === call( $cv, 'attempt_never_reached_checkout', new WC_Order( 5, array(), $run_meta ), true ), 'payment fence on disk -> not safe' );
call( $cv, 'clear_order_payment_guard', 5 );

$GLOBALS['orders'] = array( 2401 => new WC_Order( 2401, array( mobo_item( 80, 81, 1, 981 ) ), $run_meta ) );
$q = call( $cv, 'quarantine_stale_queued_order_attempt', 2401 );
$s1 = $GLOBALS['orders'][2401];
check( 'deferred' === $q && 'queued' === $s1->get_meta( '_mobo_order_submit_status' ) && 'attempt_interrupted_before_checkout' === $s1->get_meta( '_mobo_order_submit_defer_reason' ) && absint( $s1->get_meta( '_mobo_order_submit_next_attempt_at' ) ) > time(), 'stale running order without checkpoint -> deferred automatically (not "uncertain")' );
check( isset( q_rows()['2401'] ) && absint( q_rows()['2401']['nextAttemptAt'] ?? 0 ) > time() && null === call( $cv, 'read_order_payment_guard', 2401 ), '...re-queued with backoff; no uncertainty fence written' );
$m = $run_meta; unset( $m['_mobo_order_submit_attempt_key'] );
$GLOBALS['orders'][2402] = new WC_Order( 2402, array( mobo_item( 80, 81, 1, 981 ) ), $m );
check( 'uncertain' === call( $cv, 'quarantine_stale_queued_order_attempt', 2402 ), '10.33.67 running order -> still "uncertain" (administrator verifies)' );
$GLOBALS['orders'][2403] = new WC_Order( 2403, array( mobo_item( 80, 81, 1, 981 ) ), array_merge( $run_meta, array( '_mobo_order_pending_stage' => 'checkout_prepared', '_mobo_order_pending_attempt_key' => 'ak1', '_mobo_order_pending_token' => 'tok' ) ) );
check( 'uncertain' === call( $cv, 'quarantine_stale_queued_order_attempt', 2403 ), 'checkout checkpoint present -> "uncertain" + reconciliation (unchanged)' );
call( $cv, 'clear_order_payment_guard', 2402 ); call( $cv, 'clear_order_payment_guard', 2403 );

/* already "uncertain" from an earlier kill */
$GLOBALS['orders'][2404] = new WC_Order( 2404, array( mobo_item( 80, 81, 1, 981 ) ), $run_meta );
call( $cv, 'mark_order_submission_uncertain', $GLOBALS['orders'][2404] );
check( 'uncertain' === $GLOBALS['orders'][2404]->get_meta( '_mobo_order_submit_status' ) && null !== call( $cv, 'read_order_payment_guard', 2404 ), 'fixture: order marked uncertain by the old quarantine (fence written)' );
check( 'deferred' === call( $cv, 'requeue_interrupted_uncertain_attempt', 2404 ) && 'queued' === $GLOBALS['orders'][2404]->get_meta( '_mobo_order_submit_status' ) && null === call( $cv, 'read_order_payment_guard', 2404 ) && '' === $GLOBALS['orders'][2404]->get_meta( '_mobo_order_requires_review' ), '...provably before Checkout -> fence cleared, review flag cleared, deferred automatically' );
$GLOBALS['orders'][2405] = new WC_Order( 2405, array( mobo_item( 80, 81, 1, 981 ) ), array_merge( $run_meta, array( '_mobo_order_submit_status' => 'uncertain', '_mobo_order_last_error_code' => 'checkout_ambiguous' ) ) );
check( 'skip' === call( $cv, 'requeue_interrupted_uncertain_attempt', 2405 ), 'other uncertainty codes are never auto-cleared' );
check( false !== strpos( $src, "if ( 'uncertain' === \$attempt_state && 'deferred' === \$this->requeue_interrupted_uncertain_attempt( \$order_id ) ) {" ), 'queue processor tries it before the reconciliation that would end in missing_identity' );
@rmdir( $GLOBALS['upload_base'] . '/mobo-core/order-payment-guards' ); @rmdir( $GLOBALS['upload_base'] . '/mobo-core' ); @rmdir( $GLOBALS['upload_base'] );
$GLOBALS['upload_base'] = '';

/* purchase time budget */
$GLOBALS['tl_calls'] = array(); $GLOBALS['tl_allowed'] = true;
call( $cv, 'start_purchase_budget' );
$rem = call( $cv, 'purchase_seconds_remaining' );
check( array( 120 ) === $GLOBALS['tl_calls'] && $rem > 118 && $rem <= 120, 'purchase start asks for 120 s; granted -> 120 s budget' );
$GLOBALS['tl_allowed'] = false; $GLOBALS['ini'] = array( 'max_execution_time' => 30 );
$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 15;
call( $cv, 'start_purchase_budget' );
$rem = call( $cv, 'purchase_seconds_remaining' );
check( $rem > 14 && $rem <= 15.5 && $rem < Mobo_Core_Checkout_Validator::PRE_CHECKOUT_MIN_SECONDS, 'refused, 30 s limit, 15 s used, order stage not first -> request-start deadline (~15 s, round 4), below the 20 s needed before Checkout' );
$GLOBALS['ini'] = array( 'max_execution_time' => 0 );
call( $cv, 'start_purchase_budget' );
check( call( $cv, 'purchase_seconds_remaining' ) > 1e6, 'no PHP limit -> unlimited' );
$GLOBALS['ini'] = array();
$guard = strpos( $src, '$purchase_remaining < self::PRE_CHECKOUT_MIN_SECONDS' );
check( false !== $guard && $guard > strpos( $src, '$balance_check = $this->wallet_balance_shortfall( $snapshot );' ) && $guard < strpos( $src, "persist_order_remote_checkpoint( \$order, 'checkout_prepared'" ) && false !== strpos( $src, "defer_mobo_order_submission( \$order, 'purchase_time_budget_low'," ), 'low budget defers right before the checkpoint/Checkout (no remote order yet)' );
check( false !== strpos( $src, "\$order = \$durable_order;\n\t\t\$this->start_purchase_budget();" ), 'budget starts with the attempt (before the lock wait, login and cart rebuild)' );
$it = new ReflectionMethod( 'Mobo_Core_Checkout_Validator', 'irreversible_timeout' );
$it->setAccessible( true );
$GLOBALS['tl_allowed'] = false; $GLOBALS['ini'] = array( 'max_execution_time' => 30 );
$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 25;
check( 15 === $it->invoke( null, 30, Mobo_Core_Checkout_Validator::CHECKOUT_TIMEOUT_FLOOR ) && 5 === $it->invoke( null, 30 ), 'Checkout timeout floor 15 s (was 5); Wallet keeps 5' );
$GLOBALS['ini'] = array(); unset( $_SERVER['REQUEST_TIME_FLOAT'] );

/* ------------------------------------------------------------------ */
echo "\n[4] G3 money-unit mismatch before payment\n";
$cv = new $V();
$sc = array( 'status' => 'all_mobo', 'connectionId' => 1, 'connectionIds' => array( 1 ) );
$GLOBALS['money_status'] = array( 'compatible' => false, 'code' => 'money_unit_mismatch' );
$g = call( $cv, 'auto_order_money_pre_payment_error', $sc );
check( is_wp_error( $g ) && 'mobo_core_checkout_money_unit_mismatch' === $g->get_error_code() && Mobo_Core_Checkout_Validator::SHOPPER_NEUTRAL_MESSAGE === $g->get_error_message(), 're-provisioned unit mismatch -> refused before payment, Persian message' );
$GLOBALS['money_status'] = array( 'compatible' => false, 'code' => 'store_money_unit_unknown' );
check( is_wp_error( call( $cv, 'auto_order_money_pre_payment_error', $sc ) ), 'store currency not a known unit -> refused before payment' );
$GLOBALS['money_status'] = array( 'compatible' => false, 'code' => 'money_contract_missing', 'requiresReprovision' => true );
check( true === call( $cv, 'auto_order_money_pre_payment_error', $sc ), 'missing / pending contract -> never blocks sales (submission defers until provisioned)' );
$GLOBALS['money_status'] = array( 'compatible' => true, 'code' => 'legacy_passthrough', 'legacyPassthrough' => true );
check( true === call( $cv, 'auto_order_money_pre_payment_error', $sc ), '10.33.67 pass-through store -> open' );
$GLOBALS['money_status'] = array( 'compatible' => false, 'code' => 'money_unit_mismatch' );
check( true === call( $cv, 'auto_order_money_pre_payment_error', array( 'status' => 'mixed', 'connectionId' => 0, 'connectionIds' => array( 1 ) ) ), 'mixed cart -> not this guard (held for review anyway)' );
check( 2 === substr_count( $src, '$error = true === $error ? $this->auto_order_money_pre_payment_error( $scope ) : $error;' ), 'classic checkout and Checkout Block both run it, only for auto-ordering Connections' );
unset( $GLOBALS['money_status'] );

/* ------------------------------------------------------------------ */
echo "\n[5] deferred meta-queue orders do not block the ones behind them\n";
$GLOBALS['money_ok'] = false;
$GLOBALS['money_status'] = array( 'compatible' => false, 'code' => 'money_unit_mismatch' );
$GLOBALS['opts'] = array( Mobo_Core_Checkout_Validator::STALE_HOLD_DONE_OPTION => array( 'at' => time() ) );
$GLOBALS['orders'] = array();
for ( $i = 2501; $i <= 2512; $i++ ) {
	$GLOBALS['orders'][ $i ] = order_at( $i, $H, array( '_mobo_order_submit_status' => 'queued', '_mobo_order_submit_next_attempt_at' => time() + 600 ) );
}
$GLOBALS['orders'][2513] = order_at( 2513, $H, array( '_mobo_order_submit_status' => 'queued' ) );
$cv = new $V();
$r = $cv->process_queued_mobo_order_submissions( 1, 'test' );
check( 'failed' === $GLOBALS['orders'][2513]->get_meta( '_mobo_order_submit_status' ), '12 deferred orders first, then a due one -> the due one is processed (was: only 2 rows read)' );
check( 'queued' === $GLOBALS['orders'][2501]->get_meta( '_mobo_order_submit_status' ), '...deferred ones keep their backoff' );
unset( $GLOBALS['money_status'] );


/* ------------------------------------------------------------------ */
echo "\n[6] #100 wall clock + stale window\n";
$it = new ReflectionMethod( 'Mobo_Core_Checkout_Validator', 'irreversible_timeout' );
$it->setAccessible( true );
$GLOBALS['tl_allowed'] = true; $GLOBALS['ini'] = array();
check( 25 === $it->invoke( null, 30, 15 ), 'set_time_limit granted: the irreversible call is still capped to 25 s wall clock' );
$GLOBALS['ini'] = array( 'request_terminate_timeout' => 30 ); $_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 10;
check( 15 === $it->invoke( null, 30, 15 ), 'readable request_terminate_timeout 30 s, 10 s used: Checkout capped to 15 s (20 s left minus 5 s margin)' );
$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 22;
check( 15 === $it->invoke( null, 30, 15 ) && 5 === $it->invoke( null, 30, 5 ), '...late: never below the floor (Checkout 15 s, Wallet 5 s); the pre-Checkout guard defers before this' );
$cv = new $V();
$GLOBALS['tl_allowed'] = true;
call( $cv, 'start_purchase_budget' );
check( call( $cv, 'purchase_seconds_remaining' ) < 9, 'purchase budget also respects the readable wall-clock limit (min of PHP and wall clock)' );
$GLOBALS['ini'] = array(); unset( $_SERVER['REQUEST_TIME_FLOAT'] ); $GLOBALS['tl_allowed'] = false;
$new_attempt = new WC_Order( 1, array(), array( '_mobo_order_submit_status' => 'running', '_mobo_order_submit_attempted' => 'yes', '_mobo_order_submit_attempted_at' => time() - 200, '_mobo_order_submit_attempt_key' => 'k' ) );
$old_attempt = new WC_Order( 2, array(), array( '_mobo_order_submit_status' => 'running', '_mobo_order_submit_attempted' => 'yes', '_mobo_order_submit_attempted_at' => time() - 200 ) );
check( 'running_stale' === call( $cv, 'get_order_submission_attempt_state', $new_attempt ) && 'running_recent' === call( $cv, 'get_order_submission_attempt_state', $old_attempt ), 'stale window 3 min for attempts of this release (10.33.67 attempts keep 10 min)' );
check( 180 === Mobo_Core_Checkout_Validator::STALE_ATTEMPT_SECONDS && false !== strpos( $src, "Mobo_Core_Shutdown_Guard::track_lock( \$lock_name, (string) \$lock_token );" ) && false !== strpos( $src, 'Mobo_Core_Shutdown_Guard::untrack_lock( $lock_name );' ), 'the per-order lease is released by the shutdown guard when the request dies on a fatal' );
$q1 = substr( $src, strpos( $src, "if ( 'running_stale' === \$attempt_state ) {" ), 900 );
check( false !== strpos( $q1, 'reconcile_uncertain_paid_order_with_cart_lock' ), 'with a checkpoint: stale -> uncertain -> immediate token/id reconciliation (no 10 min wait)' );

/* ------------------------------------------------------------------ */
echo "\n[7] #33 unverified Source Details are reported\n";
$blk = substr( $src, strpos( $src, "if ( '' === \$post_checkout['mismatch'] && empty( \$post_checkout['linesChecked'] ) && empty( \$post_checkout['totalChecked'] ) ) {" ), 900 );
$blk = substr( $blk, 0, strpos( $blk, "
			}
" ) );
check( false !== strpos( $blk, "'payment_unverified_details'" ) && false === strpos( $blk, 'return ' ), 'no lines and no total: problem payment_unverified_details recorded, payment continues' );
check( ! in_array( 'payment_unverified_details', Mobo_Core_Checkout_Validator::ORDER_PROBLEM_CODES, true ), '...not auto-resolved with the order dead ends (the owner sees how often it happens)' );
$GLOBALS['opts'] = array();
$cv = new $V();
$chk = call( $cv, 'verify_payment_details_against_snapshot', array( 'id' => 5 ), array(), array( array( 'portalVariantId' => 981, 'quantity' => 1 ) ), 0, array() );
check( false === $chk['linesChecked'] && false === $chk['totalChecked'] && '' === $chk['mismatch'], 'fixture: Details without lines/total -> unverified, no mismatch' );

/* ------------------------------------------------------------------ */
echo "\n[8] H1 completed by hand is never bought\n";
$GLOBALS['opts'] = array();
$GLOBALS['logged_in'] = true; // shop manager (round 3: front-end completions count as the gateway's)
$cv = new $V();
$p1 = order_at( 2601, 60 ); $p1->status = 'processing';
$GLOBALS['orders'] = array( 2601 => $p1 );
$cv->handle_payment_complete( 2601 );
check( '' === $p1->get_meta( '_mobo_order_paid_trigger' ), 'gateway paid -> processing: no paid trigger recorded' );
$p2 = order_at( 2602, 60 ); $p2->status = 'completed';
$GLOBALS['orders'][2602] = $p2;
$cv->handle_payment_complete( 2602 );
check( 'payment_complete' === $p2->get_meta( '_mobo_order_paid_trigger' ), 'completed AT payment time (gateway/auto-complete) -> trigger, still bought' );
$p1->status = 'completed';
$cv->handle_order_status_changed( 2601, 'processing', 'completed', $p1 );
check( 'payment_complete' === $p1->get_meta( '_mobo_order_paid_trigger' ), 'auto-complete later in the same payment request -> still the gateway completion' );
$m1 = order_at( 2603, 3600, array( '_mobo_order_submit_status' => 'queued', '_mobo_order_paid_trigger' => 'payment_complete', '_mobo_order_submit_next_attempt_at' => time() + 600 ) ); $m1->status = 'completed';
$GLOBALS['orders'][2603] = $m1;
$GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array( '2603' => array( 'orderId' => 2603, 'queueToken' => 't', 'queuedAt' => time(), 'gen' => 2, 'nextAttemptAt' => time() + 600, 'context' => array() ) );
$cv->handle_order_status_changed( 2603, 'processing', 'completed', $m1 );
check( '' === $m1->get_meta( '_mobo_order_paid_trigger' ) && 'held_completed_review' === $m1->get_meta( '_mobo_order_submit_status' ) && 'order_completed_review' === $m1->get_meta( '_mobo_order_last_error_code' ), 'deferred order completed by the merchant later -> trigger cleared, terminal review state (round 5)' );
check( ! isset( q_rows()['2603'] ) && false === call( $cv, 'order_status_allows_submission', $m1 ), '...queue row retired; the queue and the pre-Wallet check no longer accept it' );
check( false !== strpos( implode( ' ', $m1->notes ), 'ارسال به منبع' ), '...note tells the admin to use Send if it was not bought by hand' );
$r1 = new WC_Order( 2604, array( mobo_item( 80, 81, 1, 981 ) ), array( '_mobo_order_submit_status' => 'running', '_mobo_order_submit_attempted' => 'yes', '_mobo_order_submit_attempted_at' => time(), '_mobo_order_paid_trigger' => 'payment_complete' ) ); $r1->status = 'completed';
$GLOBALS['orders'][2604] = $r1;
$cv->handle_order_status_changed( 2604, 'processing', 'completed', $r1 );
check( 'running' === $r1->get_meta( '_mobo_order_submit_status' ) && '' === $r1->get_meta( '_mobo_order_paid_trigger' ), 'a running attempt is not rewritten; its pre-Wallet status check now refuses the completed order' );

/* ------------------------------------------------------------------ */
echo "\n[9] M1 aborted stays final when the order returns to processing\n";
Mobo_Core_Problem_Report::$log = array();
$GLOBALS['opts'] = array();
$a1 = new WC_Order( 2701, array( mobo_item( 80, 81, 1, 981 ) ), array( '_mobo_order_submit_status' => 'aborted', '_mobo_order_last_error_code' => 'order_not_processing' ) );
$GLOBALS['orders'] = array( 2701 => $a1 );
$cv = new $V();
$cv->handle_order_status_changed( 2701, 'on-hold', 'processing', $a1 );
check( 'aborted' === $a1->get_meta( '_mobo_order_submit_status' ) && 'yes' === $a1->get_meta( '_mobo_order_requires_review' ) && empty( q_rows() ), 'on-hold -> processing: still aborted, not queued, flagged for review' );
check( 1 === count( $a1->notes ) && in_array( array( 'record', 'order_aborted_returned', '2701', 1 ), Mobo_Core_Problem_Report::$log, true ), '...one note and one problem (order_aborted_returned, resolved with the order dead ends)' );
$cv->handle_order_status_changed( 2701, 'on-hold', 'processing', $a1 );
check( 1 === count( $a1->notes ), '...no note spam on repeated transitions' );

/* ------------------------------------------------------------------ */
echo "\n[10] M2 a lost Checkout answer is adopted only when the lines match\n";
$it2 = new Qty_Item( 80, 81, 'Item 80', mobo_item( 80, 81, 1, 981 )->meta );
$mo2 = new WC_Order( 2801, array( 7 => $it2 ) );
$cv = new $V();
$ok_details = array( 'id' => 900, 'items' => array( array( 'variant_id' => 981, 'quantity' => 2 ) ) );
check( true === call( $cv, 'remote_details_match_order_items', $mo2, $ok_details ), "same variant and quantity -> this order's remote order" );
check( false === call( $cv, 'remote_details_match_order_items', $mo2, array( 'id' => 901, 'items' => array( array( 'variant_id' => 555, 'quantity' => 2 ) ) ) ), "another site's order (other variant) -> rejected" );
check( false === call( $cv, 'remote_details_match_order_items', $mo2, array( 'id' => 902, 'items' => array( array( 'variant_id' => 981, 'quantity' => 1 ) ) ) ), 'different quantity -> rejected' );
check( false === call( $cv, 'remote_details_match_order_items', $mo2, array( 'id' => 903 ) ), 'no readable lines -> not proven (stays uncertain for the admin)' );
check( true === call( $cv, 'remote_details_match_order_items', $mo2, array( 'data' => $ok_details ) ), 'lines under data{} are read too' );
/* Live money-path finding: discovery passes the WHOLE Details JSON (reconcile_remote_order_details
 * keeps $json), and Portal.ir nests the order under "details". */
$portal_json = array( 'success' => true, 'details' => array( 'id' => 900, 'paid' => false, 'shipping_id' => null, 'items' => array( array( 'id' => 5, 'quantity' => 2, 'product' => array( 'variant' => array( 'id' => 981, 'price' => 1000000 ) ) ) ), 'total' => 2000000 ) );
check( true === call( $cv, 'remote_details_match_order_items', $mo2, $portal_json ), 'real Portal.ir Details JSON ({success, details:{items}}) with the same lines -> adopted (live: was always rejected)' );
$portal_other = $portal_json;
$portal_other['details']['items'][0]['product']['variant']['id'] = 555;
check( false === call( $cv, 'remote_details_match_order_items', $mo2, $portal_other ), "...same shape, another site's variant -> still rejected" );
$portal_qty = $portal_json;
$portal_qty['details']['items'][0]['quantity'] = 1;
check( false === call( $cv, 'remote_details_match_order_items', $mo2, $portal_qty ), '...same shape, different quantity -> still rejected' );
check( false !== strpos( $src, "if ( ! \$this->remote_details_match_order_items( \$order, \$state['details'] ?? array() ) ) {" ), 'discovery from the token alone requires the match before persisting the remote id' );

/* ------------------------------------------------------------------ */
echo "\n[10b] live money path (10.34.78): a paid remote order with other lines is never adopted\n";
$cv = new $V();
check( 'match' === call( $cv, 'remote_details_lines_verdict', $mo2, $portal_json ), 'same lines -> match' );
check( 'mismatch' === call( $cv, 'remote_details_lines_verdict', $mo2, $portal_other ), "the other site's lines -> mismatch" );
check( 'unverified' === call( $cv, 'remote_details_lines_verdict', $mo2, array( 'success' => true, 'details' => array( 'id' => 900, 'paid' => true ) ) ), 'no readable lines -> unverified (not a mismatch)' );
$mm = new WC_Order( 2811, array( 7 => $it2 ), array( '_mobo_order_submit_status' => 'uncertain', '_mobo_order_pending_remote_id' => 900172, '_mobo_order_last_error_code' => 'post_checkout_mismatch' ) );
$GLOBALS['orders'][2811] = $mm;
check( true === call( $cv, 'order_remote_lines_known_mismatch', $mm, 900172 ), 'uncertain with post_checkout_mismatch (before the marker existed) -> known mismatch' );
$mk = new WC_Order( 2812, array( 7 => $it2 ), array( '_mobo_order_remote_lines_mismatch' => 900180, '_mobo_order_last_error_code' => 'order_reconcile_payment_inconclusive' ) );
check( true === call( $cv, 'order_remote_lines_known_mismatch', $mk, 900180 ) && false === call( $cv, 'order_remote_lines_known_mismatch', $mk, 900181 ), '...the marker names that remote order only' );
$mt = new WC_Order( 2813, array( 7 => $it2 ), array( '_mobo_order_last_error_code' => 'wallet_payment_timeout' ) );
check( false === call( $cv, 'order_remote_lines_known_mismatch', $mt, 900200 ), 'a wallet timeout is not a known mismatch (pay-then-re-check still adopts it)' );
Mobo_Core_Problem_Report::$log = array();
$held = call( $cv, 'hold_paid_remote_order_mismatch', $mm, 900172, 'mismatch' );
$rec  = array_values( array_filter( Mobo_Core_Problem_Report::$log, function ( $e ) { return 'record' === $e[0] && 'order_paid_remote_mismatch' === $e[1]; } ) );
check( is_wp_error( $held ) && 'mobo_core_order_reconciliation_lines_mismatch' === $held->get_error_code(), 'paid remote order with other lines -> refused (WP_Error), not success' );
check( 'uncertain' === $mm->get_meta( '_mobo_order_submit_status' ) && '' === $mm->get_meta( '_mobo_order_id' ) && 'yes' !== $mm->get_meta( '_mobo_order_submitted' ), '...the order stays uncertain: not recorded as bought, no new Checkout' );
check( 900172 === absint( $mm->get_meta( '_mobo_order_remote_lines_mismatch' ) ) && 'paid_remote_order_mismatch' === $mm->get_meta( '_mobo_order_last_error_code' ) && 'yes' === $mm->get_meta( '_mobo_order_requires_review' ), '...marker + code + review flag' );
check( 1 === count( $rec ) && '2811' === $rec[0][2], '...problem registry: order_paid_remote_mismatch for this order' );
check( 1 === count( $mm->notes ) && false !== strpos( $mm->notes[0], 'سفارش را در منبع لغو کردم' ), '...one note telling the admin to cancel/refund it on the Source' );
call( $cv, 'hold_paid_remote_order_mismatch', $mm, 900172, 'mismatch' );
check( 1 === count( $mm->notes ), '...no note spam on the automatic re-reads' );
check( in_array( 'order_paid_remote_mismatch', Mobo_Core_Checkout_Validator::ORDER_PROBLEM_CODES, true ), '...resolved with the other order dead ends (e.g. after "I cancelled it on the Source")' );
$guard_at   = strpos( $src, "if ( 'mismatch' === \$verdict || ( 'match' !== \$verdict && \$this->order_remote_lines_known_mismatch( \$order, \$remote_id ) ) ) {" );
$success_at = strpos( $src, "\$payment_json = array( 'success' => true, 'paid' => true, 'id' => \$remote_id, 'reconciled' => true );" );
check( false !== $guard_at && false !== $success_at && $guard_at < $success_at, 'reconcile (automatic and the admin re-check) checks the lines before recording success' );
check( false !== strpos( $src, "\$order->update_meta_data( '_mobo_order_remote_lines_mismatch', absint( \$pre_payment_mobo_order_id ) );" ), 'B2-4 post_checkout_mismatch records which remote order differs' );
check( false !== strpos( $src, "if ( \$this->order_remote_lines_known_mismatch( \$order, \$pending_remote_order_id ) ) {" ), 'the order box no longer says "pay it in the Source panel" for that order' );

/* ------------------------------------------------------------------ */
echo "\n[11] M3 rejected-Checkout retries are bounded whatever reasons alternate\n";
$GLOBALS['opts'] = array();
$cv = new $V();
$m3 = new WC_Order( 2901, array( mobo_item( 80, 81, 1, 981 ) ), array() );
$GLOBALS['orders'] = array( 2901 => $m3 );
$codes = array();
foreach ( array( 'checkout_failed', 'checkout_not_success', 'checkout_failed', 'checkout_not_success' ) as $c ) {
	$res = call( $cv, 'defer_or_fail_rejected_checkout', $m3, $c, 'rejected' );
	$codes[] = $res->get_error_code();
	if ( 'checkout_failed' === $c ) { call( $cv, 'defer_mobo_order_submission', $m3, 'cart_lock_busy', 'busy' ); }
}
check( 'mobo_core_order_submission_deferred' === $codes[0] && 'mobo_core_order_submission_deferred' === $codes[1] && 'mobo_core_order_submission_deferred' === $codes[2] && 'mobo_core_order_submission_deferred' !== $codes[3], '3 automatic retries, the 4th rejection goes to the admin, despite alternating reasons and a busy lock in between' );
check( 'failed' === $m3->get_meta( '_mobo_order_submit_status' ), '...order is failed (admin Retry starts a fresh count)' );

/* ------------------------------------------------------------------ */
echo "\n[12] L3 purchase ledger\n";
$GLOBALS['upload_base'] = sys_get_temp_dir() . '/mobo-audit2-ledger-' . getmypid();
$GLOBALS['opts'] = array();
$cv = new $V();
$lo = order_at( 3001, 60 );
call( $cv, 'record_submission_in_ledger', 3001, 7001, $lo );
$file = json_decode( (string) file_get_contents( call( $cv, 'submission_ledger_path' ) ), true );
check( 7001 === call( $cv, 'ledger_mobo_order_id', 3001, $lo ) && $file['seq'] === absint( get_option( Mobo_Core_Checkout_Validator::LEDGER_SEQ_OPTION ) ) && false === call( $cv, 'restore_hold_active' ), 'entry written; database sequence equals the file (no false restore hold)' );
$reused = order_at( 3001, 10 );
check( 0 === call( $cv, 'ledger_mobo_order_id', 3001, $reused ), 'after a real restore a REUSED order id (other creation time) is not "already bought"' );
check( 7001 === call( $cv, 'ledger_mobo_order_id', 3001 ), 'without the order (legacy callers) the id alone still answers' );
call( $cv, 'record_submission_in_ledger', 3002, 7002, order_at( 3002, 60 ) );
check( 7001 === call( $cv, 'ledger_mobo_order_id', 3001, $lo ) && 7002 === call( $cv, 'ledger_mobo_order_id', 3002 ), 'a second success keeps the first entry' );
$ls = substr( $src, strpos( $src, 'private function record_submission_in_ledger(' ), 2600 );
check( strpos( $ls, 'update_option( self::LEDGER_SEQ_OPTION, $seq, false );' ) < strpos( $ls, '@rename( $tmp, $path )' ) && false !== strpos( $ls, "Mobo_Core_Lock::acquire( 'submission_ledger', 30 )" ), 'writers serialized by a lock; database sequence moves before the file' );
foreach ( glob( $GLOBALS['upload_base'] . '/mobo-core/order-payment-guards/*' ) ?: array() as $f ) { @unlink( $f ); }
@rmdir( $GLOBALS['upload_base'] . '/mobo-core/order-payment-guards' ); @rmdir( $GLOBALS['upload_base'] . '/mobo-core' ); @rmdir( $GLOBALS['upload_base'] );
$GLOBALS['upload_base'] = '';

/* ------------------------------------------------------------------ */
echo "\n[13] L4 recovery sweep and window paging\n";
$GLOBALS['opts'] = array();
$GLOBALS['orders'] = array();
for ( $i = 3101; $i <= 3112; $i++ ) {
	$GLOBALS['orders'][ $i ] = new WC_Order( $i, array( mobo_item( 80, 81, 1, 981 ) ), array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'cart_add_failed' ) );
}
$GLOBALS['orders'][3113] = new WC_Order( 3113, array( mobo_item( 80, 81, 1, 981 ) ), array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'money_contract_incompatible' ) );
$GLOBALS['money_ok'] = true;
$cv = new $V();
$s1 = call( $cv, 'maybe_run_held_order_recovery_sweep' );
unset( $GLOBALS['opts']['mobo_core_order_recovery_sweep_at_1'] );
$s2 = call( $cv, 'maybe_run_held_order_recovery_sweep' );
check( 0 === $s1['checked'] && 1 === $s2['checked'], '10 unrecoverable failed orders no longer starve the recoverable 13th (next pass pages on)' );
check( 0 === ( get_option( 'mobo_core_order_recovery_sweep_cursor_1' )['failed'] ?? -1 ), '...cursor wraps at the end' );
$GLOBALS['money_ok'] = true;
$GLOBALS['opts'] = array( 'mobo_core_db_version' => '10.34.77', 'mobo_core_migration_order_window' => array( 'since' => time() - 3 * $H, 'until' => time() - 60, 'legacyAutoOrder' => true, 'settingsPending' => true ) );
$GLOBALS['orders'] = array();
for ( $i = 3201; $i <= 3225; $i++ ) {
	$GLOBALS['orders'][ $i ] = new WC_Order( $i, array( mobo_item( 80, 81, 3201 === $i ? 2 : 1, 981 ) ) );
	$GLOBALS['orders'][ $i ]->paid = time() - $H;
}
$cv = new $V();
for ( $pass = 0; $pass < 6 && false !== get_option( 'mobo_core_migration_order_window', false ) && empty( $GLOBALS['opts']['mobo_core_migration_order_window']['conn'][1]['done'] ); $pass++ ) {
	call( $cv, 'catch_up_migration_window_orders', 1 );
}
$w = get_option( 'mobo_core_migration_order_window', false );
check( is_array( $w ) && ! empty( $w['conn'][1]['done'] ) && ! empty( $w['owners'][2] ) && 'yes' === $GLOBALS['orders'][3225]->get_meta( '_mobo_order_window_checked' ), "Connection 1 pages through all 25 window orders despite Connection 2's order on page 1 (no reset to page 1)" );
check( '' === $GLOBALS['orders'][3201]->get_meta( '_mobo_order_window_checked' ), "...Connection 2's order is left to its own pass; the window stays open for it" );

/* ------------------------------------------------------------------ */
echo "\n[14] L5 order problems under the order's Connection\n";
Mobo_Core_Problem_Report::$log = array();
$c2 = new WC_Order( 3301, array( mobo_item( 80, 81, 2, 981 ) ) );
$GLOBALS['orders'] = array( 3301 => $c2 );
$cv = new $V();
call( $cv, 'report_order_problem', $c2, 'order_failed', 'error', 't' );
call( $cv, 'resolve_order_problems', 3301 );
$cids = array_unique( array_map( function ( $e ) { return $e[3]; }, Mobo_Core_Problem_Report::$log ) );
check( array( 2 ) === array_values( $cids ), 'recorded and resolved under Connection 2 (not the effective Default)' );


/* ------------------------------------------------------------------ */
echo "\n[15] mapping audit 1: never buy a variant other than the customer's choice\n";
$VM = array( 'Mobo_Core_Checkout_Validator', 'variation_attribute_mismatch' );
check( '' === call_user_func( $VM, array( 'pa_color' => 'red', 'pa_size' => 'l' ), array( 'pa_color', 'pa_size' ), array( 'attribute_pa_color' => 'red', 'attribute_pa_size' => 'l' ) ), 'same attributes -> fine' );
check( 'mismatch:pa_color' === call_user_func( $VM, array( 'pa_color' => 'blue', 'pa_size' => 'l' ), array( 'pa_color', 'pa_size' ), array( 'attribute_pa_color' => 'red', 'attribute_pa_size' => 'l' ) ), 'sync flipped the variation to another colour -> mismatch' );
check( 'any_attribute:pa_size' === call_user_func( $VM, array( 'pa_color' => 'red', 'pa_size' => '' ), array( 'pa_color', 'pa_size' ), array( 'attribute_pa_color' => 'red' ) ), 'empty ("Any") key the parent defines -> refused' );
check( 'any_attribute:pa_material' === call_user_func( $VM, array( 'pa_color' => 'red' ), array( 'pa_color', 'pa_material' ), array( 'attribute_pa_color' => 'red' ) ), 'key missing after an attribute structure change -> refused' );
check( '' === call_user_func( $VM, array( 'size' => 'Large' ), array( 'Size' ), array( 'attribute_size' => 'large' ) ), 'custom attribute: case / label normalised' );
check( '' === call_user_func( $VM, array( 'pa_color' => 'red' ), array( 'pa_color' ), array() ), 'no recorded choice -> nothing to compare (fail open)' );

final class T_Attr { private $n; private $v; public function __construct( $n, $v ) { $this->n = $n; $this->v = $v; } public function get_name() { return $this->n; } public function get_variation() { return $this->v; } }
final class T_Var { public $a; public $p; public function __construct( $a, $p ) { $this->a = $a; $this->p = $p; } public function get_attributes() { return $this->a; } public function get_parent_id() { return $this->p; } }
final class T_Parent { public $a; public function __construct( $a ) { $this->a = $a; } public function get_attributes() { return $this->a; } }
$GLOBALS['products'] = array(
	81  => new T_Var( array( 'pa_color' => 'blue' ), 80 ),
	80  => new T_Parent( array( 'pa_color' => new T_Attr( 'pa_color', true ), 'pa_brand' => new T_Attr( 'pa_brand', false ) ) ),
	91  => new T_Var( array( 'pa_color' => 'red' ), 90 ),
	90  => new T_Parent( array( 'pa_color' => new T_Attr( 'pa_color', true ) ) ),
);
$cv = new $V();
$flip = mobo_item( 80, 81, 1, 981 ); $flip->meta['pa_color'] = 'red';
$same = mobo_item( 90, 91, 1, 991 ); $same->meta['pa_color'] = 'red';
check( 'mismatch:pa_color' === call( $cv, 'order_line_variant_mismatch', $flip ) && '' === call( $cv, 'order_line_variant_mismatch', $same ), 'order line: chosen red, variation now blue -> mismatch; unchanged line -> fine' );
$sv = call( $cv, 'auto_order_order_variant_error', new WC_Order( 3401, array( $flip ) ) );
check( is_wp_error( $sv ) && 'mobo_core_checkout_variant_changed' === $sv->get_error_code() && true === call( $cv, 'auto_order_order_variant_error', new WC_Order( 3402, array( $same ) ) ), 'Checkout Block / Store API: refused before payment with a Persian message' );
$GLOBALS['products'][81] = null;
check( '' === call( $cv, 'order_line_variant_mismatch', $flip ), 'variation unreadable -> unknown, never a false refusal' );
$GLOBALS['products'][81] = new T_Var( array( 'pa_color' => 'blue' ), 80 );
check( false !== strpos( $src, 'return true === $error ? $this->auto_order_cart_variant_error() : $error;' ) && false !== strpos( $src, 'return true === $error ? $this->auto_order_order_variant_error( $order ) : $error;' ), 'classic checkout and Checkout Block both run the guard (auto-ordering Connections)' );
$sub = substr( $src, strpos( $src, "\$variant_reason = \$this->order_line_variant_mismatch( \$variant_line );" ), 2200 );
check( false !== strpos( $sub, "fail_mobo_order_submission( \$order, 'variant_attribute_mismatch'," ) && false !== strpos( $sub, "'_mobo_order_requires_review', 'yes'" ) && false !== strpos( $sub, "report_order_problem( \$order, 'variant_attribute_mismatch'," ), 'submission: held for review + problem variant_attribute_mismatch' );
check( strpos( $src, "\$variant_reason = \$this->order_line_variant_mismatch( \$variant_line );" ) < strpos( $src, '$contact_preflight = $this->build_mobo_order_contact_payload( $order );' ), '...before the location resolver and any Source call (also on a manual retry)' );
check( in_array( 'variant_attribute_mismatch', Mobo_Core_Checkout_Validator::ORDER_PROBLEM_CODES, true ), '...resolved with the order dead ends once it moves on' );

/* ------------------------------------------------------------------ */
echo "\n[16] mapping audit 2: resolver HTTP errors defer, never fail the paid order\n";
$am_src = file_get_contents( $inc . 'class-mobo-core-address-mapping.php' );
check( false !== strpos( $am_src, "array( 'resolverError' => true )" ), 'every resolver transport/HTTP error (401/403/404/405 included) is marked resolverError' );
$h = substr( $src, strpos( $src, "if ( is_array( \$error_data ) && ! empty( \$error_data['resolverError'] ) ) {" ), 900 );
check( false !== strpos( $h, "defer_mobo_order_submission( \$order, 'location_resolver_unavailable'," ) && false !== strpos( $h, "'remoteSideEffectsStarted' => false" ), 'submission defers location_resolver_unavailable with backoff (no Source call happened)' );
check( strpos( $src, "! empty( \$error_data['resolverError'] )" ) < strpos( $src, "return \$this->fail_mobo_order_submission( \$order, 'checkout_payload_failed', \$contact_preflight->get_error_message() );" ), '...checked before the terminal checkout_payload_failed' );
Mobo_Core_Problem_Report::$log = array();
call( $cv, 'record_location_resolver_problem', new WP_Error( 'mobo_core_api_http_error', 'HTTP 401', array( 'httpStatus' => 401, 'failureClass' => 'authentication_failed' ) ) );
check( array( 'record', 'location_resolver_unavailable', 'location_resolver', 0 ) === Mobo_Core_Problem_Report::$log[0], 'site-level problem location_resolver_unavailable recorded' );
check( false !== strpos( $src, "Mobo_Core_Problem_Report::resolve( 'location_resolver_unavailable', 'location_resolver' );" ), '...resolved on the next successful resolution' );

/* ------------------------------------------------------------------ */
echo "\n[17] mapping audit 3: shipping checked before cart/Checkout\n";
require_once $inc . 'class-mobo-core-remote-shipping-methods.php';
class T_Ship { public $m; public $i; public $id; public function __construct( $m, $i, $id = 0 ) { $this->m = $m; $this->i = $i; $this->id = $id; } public function get_method_id() { return $this->m; } public function get_instance_id() { return $this->i; } public function get_name() { return 'Post'; } public function get_meta( $k, $s = true ) { return '_mobo_shipping_id' === $k ? $this->id : ''; } }
class Ship_Order extends WC_Order { public $ship = array(); public function get_items( $t = 'line_item' ) { return 'shipping' === $t ? $this->ship : $this->items; } }
$rs = new Mobo_Core_Remote_Shipping_Methods();
$so = new Ship_Order( 3501, array() ); $so->ship = array( new T_Ship( 'mobo_core_shipping', 0, 44 ) );
$GLOBALS['opts'][ Mobo_Core_Remote_Shipping_Methods::OPTION_SNAPSHOT ] = array( 'shippings' => array( array( 'id' => 44, 'title' => 'A' ), array( 'id' => 45, 'title' => 'B' ) ) );
check( true === $rs->order_shipping_submission_status( $so ), 'mapped id present in the cached Source list -> continue' );
$GLOBALS['opts'][ Mobo_Core_Remote_Shipping_Methods::OPTION_SNAPSHOT ] = array( 'shippings' => array( array( 'id' => 45, 'title' => 'B' ) ) );
$st = $rs->order_shipping_submission_status( $so );
check( is_wp_error( $st ) && 'mobo_core_shipping_config_not_available' === $st->get_error_code(), 'mapped id no longer offered by the Source -> stopped BEFORE Checkout (was: after, leaving an unpaid remote order)' );
unset( $GLOBALS['opts'][ Mobo_Core_Remote_Shipping_Methods::OPTION_SNAPSHOT ] );
check( true === $rs->order_shipping_submission_status( $so ), 'Source list not cached yet -> continue (post-Checkout check on the fresh list remains)' );
$none = new Ship_Order( 3502, array() );
$st = $rs->order_shipping_submission_status( $none );
check( is_wp_error( $st ) && 'mobo_core_shipping_method_mapping_missing' === $st->get_error_code(), 'no readable WooCommerce shipping method -> held (sell and hold), not bought blind' );
$ss = substr( $src, strpos( $src, 'private function order_shipping_mapping_status_safe(' ), 1200 );
check( false !== strpos( $ss, 'order_shipping_submission_status( $order )' ) && false !== strpos( $ss, "'mobo_core_shipping_config_not_available'" ), 'the sell-and-hold path (fix-money-live2-1122) uses it: held_shipping_mapping, re-queued once fixed' );

/* ------------------------------------------------------------------ */
echo "\n[18] mapping audit 4: location deferrals reach the Backend\n";
$lb = substr( $src, strpos( $src, "\$numeric = 'numeric_city_unknown' === sanitize_key( (string) ( \$error_data['reason'] ?? '' ) );" ), 1200 );
check( false !== strpos( $lb, "'location_numeric_city_unknown' : 'location_resolution_pending'" ) && false !== strpos( $lb, 'report_order_problem(' ), 'numeric_city_unknown and resolver-pending deferrals are recorded as order problems' );
check( in_array( 'location_numeric_city_unknown', Mobo_Core_Checkout_Validator::ORDER_PROBLEM_CODES, true ) && in_array( 'location_resolution_pending', Mobo_Core_Checkout_Validator::ORDER_PROBLEM_CODES, true ), '...and resolved once the order moves on' );

/* ------------------------------------------------------------------ */
echo "\n[19] mapping audit 5: shipping cleanup\n";
$GLOBALS['opts'] = array();
$k0 = $rs->build_legacy_wc_method_rule_option_key( 3, 'flat_rate', 7 );
$k1 = $rs->build_wc_method_rule_option_key( 3, 'flat_rate', 7, 'mobo_only' );
$k2 = $rs->build_wc_method_rule_option_key( 3, 'flat_rate', 7, 'mixed' );
$GLOBALS['opts'][ $k1 ] = '44'; $GLOBALS['opts'][ $k2 ] = '44';
check( 44 === $rs->adopt_legacy_scenario_mapping( 3, 'flat_rate', 7 ) && '44' === (string) get_option( $k0 ) && false === get_option( $k1, false ) && false === get_option( $k2, false ), 'agreeing 10.32 scenario keys adopted once, then deleted' );
$GLOBALS['opts'][ $k0 ] = '0';
check( 0 === $rs->adopt_legacy_scenario_mapping( 3, 'flat_rate', 7 ), 'an emptied mapping is never silently re-adopted' );
$GLOBALS['opts'] = array( $k1 => '44', $k2 => '45' );
check( 0 === $rs->adopt_legacy_scenario_mapping( 3, 'flat_rate', 7 ) && '44' === get_option( $k1 ), 'conflicting scenario keys: nothing adopted, kept for the admin decision' );
$ad_src = file_get_contents( $inc . 'class-mobo-core-admin.php' );
check( 2 === substr_count( $ad_src, '$manager->adopt_legacy_scenario_mapping( $zone_id, $method_id, $instance_id );' ), 'admin form and readiness report adopt the same way as runtime (they agree)' );
$ri_src = file_get_contents( $inc . 'class-mobo-core-repair-integrity.php' );
check( false !== strpos( $ri_src, 'Mobo_Core_Connection_Settings::delete( absint( $row[\'connection_id\'] ?? 0 ), $name )' ), 'repair prunes stale instance mappings in the per-Connection settings, not only the wp_options mirror' );

/* ------------------------------------------------------------------ */
echo "\n[20] a stale shipping cache does not hold paid orders for days\n";
if ( ! class_exists( 'Mobo_Core_API_Client' ) ) {
	final class Mobo_Core_API_Client {
		public static $calls = 0;
		public function get_mobo_shipping_methods() { self::$calls++; return $GLOBALS['api_shippings']; }
	}
}
$GLOBALS['opts'] = array( Mobo_Core_Remote_Shipping_Methods::OPTION_SNAPSHOT => array( 'shippings' => array( array( 'id' => 45, 'title' => 'B' ) ) ) );
$ho = new Ship_Order( 3601, array( mobo_item( 80, 81, 1, 981 ) ) ); $ho->ship = array( new T_Ship( 'mobo_core_shipping', 0, 44 ) );
$GLOBALS['orders'] = array( 3601 => $ho );
$cv = new $V();
$held = call( $cv, 'hold_if_shipping_method_unmapped', $ho );
check( is_wp_error( $held ) && 'held_shipping_mapping' === $ho->get_meta( '_mobo_order_submit_status' ) && 'mobo_core_shipping_config_not_available' === $ho->get_meta( '_mobo_order_shipping_hold_reason' ), 'mapped id missing from the cached list -> held, reason remembered' );
$GLOBALS['api_shippings'] = array( 'shippings' => array( array( 'id' => 44, 'title' => 'A' ), array( 'id' => 45, 'title' => 'B' ) ) );
Mobo_Core_API_Client::$calls = 0;
call( $cv, 'recheck_shipping_mapping_holds' );
check( 1 === Mobo_Core_API_Client::$calls && 'held_shipping_mapping' !== $ho->get_meta( '_mobo_order_submit_status' ), 'the recheck forces one cache refresh; the Source still offers the id -> hold released, order re-queued' );
$ho->meta['_mobo_order_submit_status'] = 'held_shipping_mapping';
$GLOBALS['opts'][ Mobo_Core_Checkout_Validator::SHIPPING_HOLD_INDEX_OPTION ] = array( 3601 => 'mobo_core_shipping:0' );
unset( $GLOBALS['opts']['mobo_core_shipping_hold_recheck_at'] );
call( $cv, 'recheck_shipping_mapping_holds' );
check( 1 === Mobo_Core_API_Client::$calls, '...at most one forced refresh per 10 minutes' );

echo PHP_EOL . ( $failures ? "FAILED: $failures of $checks" : "ALL $checks CHECKS PASSED" ) . PHP_EOL;
exit( $failures ? 1 : 0 );
