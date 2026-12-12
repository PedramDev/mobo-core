<?php
/**
 * fix-audit3-money-1122: round-3/4/5/6 money review (tests [R1]-[R10]).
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
final class Mobo_Core_Order_Submission_Policy { public static function is_enabled() { return empty( $GLOBALS['auto_off'] ); } }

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
	public $payment_method = '';
	public function get_payment_method() { return $this->payment_method; }
}
final class T_Date { private $t; public function __construct( $t ) { $this->t = $t; } public function getTimestamp() { return $this->t; } }

if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
if ( ! defined( 'MOBO_CORE_VERSION' ) ) { define( 'MOBO_CORE_VERSION', '10.34.77' ); }
$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-order-price-review.php';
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

function a3_resolved( $key ) { return array_values( array_map( function ( $e ) { return $e[1]; }, array_filter( Mobo_Core_Problem_Report::$log, function ( $e ) use ( $key ) { return 'resolve' === $e[0] && $key === $e[2]; } ) ) ); }
/* ------------------------------------------------------------------ */
echo "\n[R1] item 1: a race never ends 'failed'; a failed order is never revived\n";
$GLOBALS['opts'] = array();
$cv = new $V();
$path = substr( $src, strpos( $src, '$race_reason = sanitize_key( (string) $order->get_meta( \'_mobo_order_submit_defer_reason\', true ) );' ), 3000 );
check( false !== strpos( $path, "'shared_cart_race_persistent', '" ) && false !== strpos( $path, "'minDelaySeconds' => self::CART_RACE_LONG_DELAY_SECONDS" ) && false !== strpos( $path, "report_order_problem( \$order, 'order_cart_race_persistent'," ), 'race budget spent -> long-backoff deferral + one problem report (no failure, no e-mail)' );
$race_block = substr( $path, 0, strpos( $path, "/* A deterministic mismatch" ) );
check( false === strpos( $race_block, 'fail_mobo_order_submission' ), '...the race branch never calls fail_mobo_order_submission' );
check( false !== strpos( $path, "/* A deterministic mismatch (status, bounds, quantity short) goes to review. */\n\t\t\t\treturn \$this->fail_mobo_order_submission( \$order, 'cart_compare_failed'," ), 'deterministic mismatches go to review (failed)' );
$ro = new WC_Order( 4101, array( mobo_item( 80, 81, 1, 981 ) ) );
$GLOBALS['orders'] = array( 4101 => $ro );
call( $cv, 'defer_mobo_order_submission', $ro, 'shared_cart_race_persistent', 'x', array( 'minDelaySeconds' => 1800 ) );
check( absint( $ro->get_meta( '_mobo_order_submit_next_attempt_at' ) ) >= time() + 1799, 'long backoff honoured (>= 30 min)' );
$failed = new WC_Order( 4102, array( mobo_item( 80, 81, 1, 981 ) ), array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'cart_compare_failed' ) );
check( '' === call( $cv, 'held_order_recovery_reason', $failed, 1 ), 'recovery sweep never revives cart_compare_failed' );

/* ------------------------------------------------------------------ */
echo "\n[R2] item 2: front-end completion is the gateway's; drops are never silent\n";
$GLOBALS['opts'] = array();
$GLOBALS['logged_in'] = false;
$cv = new $V();
$fo = order_at( 4201, 600 ); $fo->status = 'completed';
$GLOBALS['orders'] = array( 4201 => $fo );
$GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array( '4201' => array( 'orderId' => 4201, 'queueToken' => 't', 'queuedAt' => time(), 'gen' => 2, 'context' => array() ) );
$cv->handle_order_status_changed( 4201, 'processing', 'completed', $fo );
check( 'payment_complete' === $fo->get_meta( '_mobo_order_paid_trigger' ) && '' === $fo->get_meta( '_mobo_order_submit_status' ) && isset( q_rows()['4201'] ) && true === call( $cv, 'order_status_allows_submission', $fo ), 'completed by a front-end request (thank-you auto-complete snippet, later request) -> trigger kept, still bought' );
$GLOBALS['logged_in'] = true;
Mobo_Core_Problem_Report::$log = array();
$mo = order_at( 4202, 600 ); $mo->status = 'completed';
$GLOBALS['orders'][4202] = $mo;
$GLOBALS['opts']['mobo_core_mobo_order_submission_queue']['4202'] = array( 'orderId' => 4202, 'queueToken' => 't2', 'queuedAt' => time(), 'gen' => 2, 'context' => array() );
$cv->handle_order_status_changed( 4202, 'processing', 'completed', $mo );
check( 'held_completed_review' === $mo->get_meta( '_mobo_order_submit_status' ) && ! isset( q_rows()['4202'] ), 'shop manager completes a just-paid order (status still empty) -> terminal review, row retired (was: silently left)' );
check( in_array( array( 'record', 'order_completed_review', '4202', 1 ), Mobo_Core_Problem_Report::$log, true ) && 1 === count( $mo->notes ), '...noted + problem order_completed_review (resolved by Send/Dismiss, round 5)' );
/* the processor meets a completed order without trigger and an empty status */
$GLOBALS['logged_in'] = false;
Mobo_Core_Problem_Report::$log = array();
$GLOBALS['opts'] = array( Mobo_Core_Checkout_Validator::STALE_HOLD_DONE_OPTION => array( 'at' => time() ), 'mobo_core_mobo_order_submission_queue' => array( '4203' => array( 'orderId' => 4203, 'queueToken' => 't3', 'queuedAt' => time(), 'gen' => 2, 'context' => array() ) ) );
$do = order_at( 4203, 600 ); $do->status = 'on-hold';
$GLOBALS['orders'] = array( 4203 => $do );
$cv = new $V();
$cv->process_queued_mobo_order_submissions( 1, 'test' );
check( 'aborted' === $do->get_meta( '_mobo_order_submit_status' ) && 1 === count( $do->notes ) && in_array( array( 'record', 'order_dropped_not_processing', '4203', 1 ), Mobo_Core_Problem_Report::$log, true ), 'processor drop of a not-processing order -> aborted + note + problem (no silent drop)' );

/* ------------------------------------------------------------------ */
echo "\n[R3] items 3/4/6: a new mapping never buys automatically\n";
if ( ! class_exists( 'Mobo_Core_Remote_Shipping_Methods' ) ) {
	eval( 'final class Mobo_Core_Remote_Shipping_Methods { public function order_shipping_submission_status( $o ) { return $GLOBALS["ship_map"]; } public function order_shipping_mapping_status( $o ) { return $GLOBALS["ship_map"]; } }' );
}
$GLOBALS['ship_map'] = true;
Mobo_Core_Problem_Report::$log = array();
$h1 = order_at( 4301, 3600, array( '_mobo_order_submit_status' => 'held_shipping_mapping', '_mobo_order_requires_review' => 'yes' ) );
$h2 = order_at( 4302, 3600, array( '_mobo_order_submit_status' => 'held_shipping_mapping' ) ); $h2->status = 'completed';
$GLOBALS['orders'] = array( 4301 => $h1, 4302 => $h2 );
$GLOBALS['opts'] = array( Mobo_Core_Checkout_Validator::SHIPPING_HOLD_INDEX_OPTION => array( 4301 => 'flat_rate:3', 4302 => 'flat_rate:3' ) );
$GLOBALS['auto_off'] = true;
$cv = new $V();
call( $cv, 'recheck_shipping_mapping_holds' );
check( 'held_shipping_mapping' === $h1->get_meta( '_mobo_order_submit_status' ), 'automatic ordering off -> nothing is prepared' );
unset( $GLOBALS['auto_off'] );
call( $cv, 'recheck_shipping_mapping_holds' );
check( 'held_stale' === $h1->get_meta( '_mobo_order_submit_status' ) && 'shipping_mapping_added' === $h1->get_meta( '_mobo_order_stale_reason' ) && 'shipping_mapping_ready' === $h1->get_meta( '_mobo_order_last_error_code' ), 'mapping appears -> "ready to send" (Send/Dismiss), not re-queued' );
check( empty( q_rows() ) && isset( get_option( Mobo_Core_Checkout_Validator::STALE_INDEX_OPTION )[4301] ) && 'flat_rate:3' === ( get_option( Mobo_Core_Checkout_Validator::SHIPPING_READY_INDEX_OPTION )[4301] ?? '' ), '...no queue row; listed for Send/Dismiss' );
check( false !== strpos( implode( ' ', $h1->notes ), 'خرید خودکار انجام نمی‌شود' ), '...Persian note: not bought automatically, choose Send or Dismiss' );
check( 'held_shipping_mapping' === $h2->get_meta( '_mobo_order_submit_status' ) && isset( get_option( Mobo_Core_Checkout_Validator::SHIPPING_HOLD_INDEX_OPTION )[4302] ) && ! isset( get_option( Mobo_Core_Checkout_Validator::SHIPPING_READY_INDEX_OPTION )[4302] ), 'completed held order is skipped (left as is; review 5: its entry stays while it is still held)' );
$h2->meta['_mobo_order_submit_status'] = 'held_completed_review';
unset( $GLOBALS['opts']['mobo_core_shipping_hold_recheck_at'] );
call( $cv, 'recheck_shipping_mapping_holds' );
check( ! isset( get_option( Mobo_Core_Checkout_Validator::SHIPPING_HOLD_INDEX_OPTION )[4302] ), '...it leaves the index once its hold status changes (completion -> the one rule)' );
check( ! in_array( 'shipping_mapping_missing', a3_resolved( 'flat_rate:3' ), true ), 'problem stays open while an order awaits Send/Dismiss' );
$h1->meta['_mobo_order_submit_status'] = 'stale_released';
call( $cv, 'forget_stale_index', 4301 );
check( in_array( 'shipping_mapping_missing', a3_resolved( 'flat_rate:3' ), true ), '...resolved when nothing is held or awaiting' );
$rs = substr( $src, strpos( $src, "\$order->update_meta_data( '_mobo_order_stale_reason', 'shipping_mapping_added' );" ), 3600 );
check( strpos( $rs, '$order->save();' ) < strpos( $rs, '$fresh = wc_get_order( absint( $order_id ) );' ) && strpos( $rs, "'held_stale' !== sanitize_key" ) < strpos( $rs, 'unset( $index[ $order_id ] );' ), 'item 4: next state saved and re-read before the hold index forgets the order' );
/* rotation */
$GLOBALS['ship_map'] = new WP_Error( 'mobo_core_shipping_method_mapping_missing', 'x' );
$GLOBALS['orders'] = array(); $idx = array();
for ( $i = 4400; $i < 4460; $i++ ) { $GLOBALS['orders'][ $i ] = order_at( $i, 3600, array( '_mobo_order_submit_status' => 'held_shipping_mapping' ) ); $idx[ $i ] = 'm:1'; }
$GLOBALS['opts'] = array( Mobo_Core_Checkout_Validator::SHIPPING_HOLD_INDEX_OPTION => $idx );
call( $cv, 'recheck_shipping_mapping_holds' );
$c1 = get_option( 'mobo_core_shipping_hold_after' );
unset( $GLOBALS['opts']['mobo_core_shipping_hold_recheck_at'] );
call( $cv, 'recheck_shipping_mapping_holds' );
$c2 = get_option( 'mobo_core_shipping_hold_after' );
unset( $GLOBALS['opts']['mobo_core_shipping_hold_recheck_at'] );
call( $cv, 'recheck_shipping_mapping_holds' );
check( 4449 === $c1 && 4459 === $c2 && 4449 === get_option( 'mobo_core_shipping_hold_after' ), 'item 6: 60 held orders -> pass 1 reads #4400-4449, pass 2 #4450-4459, pass 3 wraps (rotation by order id)' );

/* ------------------------------------------------------------------ */
echo "\n[R4] item 5: purchase time budget\n";
$cv = new $V();
$GLOBALS['tl_allowed'] = false; $GLOBALS['ini'] = array( 'max_execution_time' => 30 );
$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 25;
call( $cv, 'start_purchase_budget' );
$rem = call( $cv, 'purchase_seconds_remaining' );
check( $rem > 4 && $rem <= 5.5, 'round 4: order stage NOT first (after a webhook pass) -> request-start deadline (~5 s left of 30)' );
Mobo_Core_Checkout_Validator::set_order_stage_first( true );
call( $cv, 'start_purchase_budget' );
$rem = call( $cv, 'purchase_seconds_remaining' );
check( $rem > 29 && $rem <= 30.5, 'order stage ran first in the request -> counted from the purchase start (~30 s)' );
$it = new ReflectionMethod( 'Mobo_Core_Checkout_Validator', 'irreversible_timeout' );
$it->setAccessible( true );
check( in_array( $it->invoke( null, 30, 15 ), array( 19, 20 ), true ), '...the Checkout timeout counts from the purchase start too (30 - 10 s margin, capped)' );
Mobo_Core_Checkout_Validator::set_order_stage_first( false );
$GLOBALS['ini'] = array(); unset( $_SERVER['REQUEST_TIME_FLOAT'] );
$bg = substr( $src, strpos( $src, '$purchase_remaining < self::PRE_CHECKOUT_MIN_SECONDS' ), 1400 );
check( false !== strpos( $bg, '$budget_defers + 1 === self::BUDGET_STARVED_REPORT_AFTER' ) && false !== strpos( $bg, "'order_purchase_budget_starved'" ), 'reported once after 3 consecutive budget deferrals' );
$cr = file_get_contents( $inc . 'class-mobo-core-cron-runner.php' );
$round = substr( $cr, strpos( $cr, 'private function run_one_round(' ), 3000 );
check( false !== strpos( $round, '$orders_first = $this->paid_orders_due_now();' ) && strpos( $round, '$orders_first = $this->paid_orders_due_now();' ) < strpos( $round, '/* Webhook queue. */' ), 'runner: a due paid order runs before the webhook pass' );
check( 2 === substr_count( $cr, 'run_order_submission_stage( $source, $deadline, $config, $lock_token, $lock_renewals, $round, $disabled_stages' ) && false !== strpos( $cr, 'if ( ! $orders_first && ! $this->run_order_submission_stage(' ), '...and only once per round (the usual slot is skipped then)' );
check( false !== strpos( $cr, '$disabled_stages, $first_slice ) ) {' ) && false !== strpos( $cr, '$first_slice = ! self::$round_ran_in_request;' ) && false !== strpos( $cr, 'Mobo_Core_Checkout_Validator::set_order_stage_first( $first );' ), 'round 5: "first" only for the first round of the PHP request (any Connection); flag reset afterwards' );

/* ------------------------------------------------------------------ */
echo "\n[R5] round 4 item 1: only a front-end completion right after payment is the gateway's\n";
function wp_doing_cron() { return ! empty( $GLOBALS['doing_cron'] ); }
function is_admin() { return ! empty( $GLOBALS['is_admin'] ); }
$GLOBALS['logged_in'] = false;
$GLOBALS['opts'] = array();
$cv = new $V();
$g1 = order_at( 4501, 600 );
check( true === call( $cv, 'completion_is_gateways', $g1 ), 'front-end request, paid 10 min ago, nothing decided -> gateway completion' );
check( false === call( $cv, 'completion_is_gateways', order_at( 4502, 7200 ) ), 'paid 2 h ago ("auto-complete after N days" plugin) -> not the gateway' );
$GLOBALS['doing_cron'] = true;
check( false === call( $cv, 'completion_is_gateways', $g1 ), 'cron / Action Scheduler -> not the gateway' );
$GLOBALS['doing_cron'] = false; $GLOBALS['is_admin'] = true;
check( false === call( $cv, 'completion_is_gateways', $g1 ), 'wp-admin request -> not the gateway' );
$GLOBALS['is_admin'] = false;
check( false === call( $cv, 'completion_is_gateways', order_at( 4503, 600, array( '_mobo_order_submit_status' => 'failed' ) ) ), 'already decided (failed / deferred states) -> not the gateway' );
$GLOBALS['logged_in'] = true;
check( false === call( $cv, 'completion_is_gateways', $g1 ), 'shop manager -> not the gateway' );
$GLOBALS['logged_in'] = false;
check( false !== strpos( $src, "( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST )" ), 'WP-CLI and REST requests are excluded too' );
/* a courier plugin completes a deferred order 2 h after payment from cron */
$GLOBALS['doing_cron'] = true;
$co = order_at( 4504, 7200, array( '_mobo_order_submit_status' => 'queued' ) ); $co->status = 'completed';
$GLOBALS['orders'] = array( 4504 => $co );
$GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array( '4504' => array( 'orderId' => 4504, 'queueToken' => 't', 'queuedAt' => time(), 'gen' => 2, 'context' => array() ) );
$cv->handle_order_status_changed( 4504, 'processing', 'completed', $co );
check( '' === $co->get_meta( '_mobo_order_paid_trigger' ) && 'held_completed_review' === $co->get_meta( '_mobo_order_submit_status' ) && ! isset( q_rows()['4504'] ), 'cron completion of a deferred order -> terminal review, never bought again' );
$GLOBALS['doing_cron'] = false;

/* ------------------------------------------------------------------ */
echo "\n[R6] round 4 item 2: abort only when an automatic purchase could still happen\n";
$GLOBALS['logged_in'] = true;
$GLOBALS['auto_off'] = true;
$GLOBALS['opts'] = array();
$off = order_at( 4601, 600 ); $off->status = 'completed';
$GLOBALS['orders'] = array( 4601 => $off );
$cv = new $V();
$cv->handle_order_status_changed( 4601, 'processing', 'completed', $off );
check( '' === $off->get_meta( '_mobo_order_submit_status' ) && empty( $off->notes ), 'auto-order off, no queue row -> nothing aborted, no note, no problem' );
unset( $GLOBALS['auto_off'] );
$GLOBALS['opts']['mobo_core_order_auto_submit_enabled'] = '1';
$on = order_at( 4602, 600 ); $on->status = 'completed';
$GLOBALS['orders'][4602] = $on;
$GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array( '4602' => array( 'orderId' => 4602, 'queueToken' => 't', 'queuedAt' => time(), 'gen' => 2, 'context' => array() ) );
$cv->handle_order_status_changed( 4602, 'processing', 'completed', $on );
check( 'held_completed_review' === $on->get_meta( '_mobo_order_submit_status' ) && 1 === count( $on->notes ), 'auto-order on, shop manager completion -> terminal review + note' );
$mix = new WC_Order( 4603, array( mobo_item( 80, 81, 1, 981 ), new WC_Order_Item_Product( 40, 0, 'Local', array( Mobo_Core_Checkout_Validator::ITEM_META_IDENTITY_CAPTURED => 'yes', Mobo_Core_Checkout_Validator::ITEM_META_IS_MOBO => 'no' ) ) ) ); $mix->status = 'completed';
$GLOBALS['orders'][4603] = $mix;
$cv->handle_order_status_changed( 4603, 'processing', 'completed', $mix );
check( '' === $mix->get_meta( '_mobo_order_submit_status' ) && empty( $mix->notes ), 'mixed (unsubmittable) order without a queue row -> untouched' );
check( false === strpos( substr( $src, strpos( $src, 'private function handle_manual_completion(' ), 4000 ), "report_order_problem( \$order, 'order_completed_manually'" ), 'no never-resolving order_completed_manually problem any more' );

/* ------------------------------------------------------------------ */
echo "\n[R7] round 4 item 3: hold recheck uses the purchase status rule\n";
$GLOBALS['logged_in'] = false;
$GLOBALS['ship_map'] = true;
$gw = order_at( 4701, 600, array( '_mobo_order_submit_status' => 'held_shipping_mapping', '_mobo_order_paid_trigger' => 'payment_complete' ) ); $gw->status = 'completed';
$mh = order_at( 4702, 600, array( '_mobo_order_submit_status' => 'held_shipping_mapping' ) ); $mh->status = 'completed';
$GLOBALS['orders'] = array( 4701 => $gw, 4702 => $mh );
$GLOBALS['opts'] = array( Mobo_Core_Checkout_Validator::SHIPPING_HOLD_INDEX_OPTION => array( 4701 => 'm:1', 4702 => 'm:1' ) );
$cv = new $V();
call( $cv, 'recheck_shipping_mapping_holds' );
check( 'held_stale' === $gw->get_meta( '_mobo_order_submit_status' ), 'gateway-completed paid order (trigger) stays in the workflow -> ready to send' );
check( 'held_shipping_mapping' === $mh->get_meta( '_mobo_order_submit_status' ) && isset( get_option( Mobo_Core_Checkout_Validator::SHIPPING_HOLD_INDEX_OPTION )[4702] ), 'completed without trigger -> not made ready; review 5: the entry stays while the order is still held' );

/* ------------------------------------------------------------------ */
echo "\n[R8] round 4 item 5: docblocks sit on their functions\n";
check( false !== strpos( $src, " * @return bool\n\t */\n\tprivate function completion_by_shop_manager() {" ) && false !== strpos( $src, " * @return void\n\t */\n\tprivate function decide_completion( \$order_id ) {" ), 'validator: completion_by_shop_manager / decide_completion docblocks on their functions' );
check( false !== strpos( $cr, " * @return bool False when the round must stop (prepare_stage refused).\n\t */\n\tprivate function run_order_submission_stage(" ) && false !== strpos( $cr, " * @return array\n\t */\n\tprivate function run_one_round(" ) && false === strpos( $cr, "\t */\n\t/**\n\t * Customer order submission stage" ), 'runner: run_one_round / run_order_submission_stage docblocks restored' );

/* ------------------------------------------------------------------ */
echo "\n[R9] round 5: one completion rule, every branch\n";
$GLOBALS['logged_in'] = false; $GLOBALS['doing_cron'] = false; $GLOBALS['is_admin'] = false;
unset( $GLOBALS['auto_off'] );
function r9_order( $id, $paid_ago, $meta = array() ) {
	$o = order_at( $id, $paid_ago, $meta );
	$GLOBALS['orders'][ $id ] = $o;
	$GLOBALS['opts']['mobo_core_mobo_order_submission_queue'][ (string) $id ] = array( 'orderId' => $id, 'queueToken' => 't' . $id, 'queuedAt' => time(), 'gen' => 2, 'context' => array() );
	return $o;
}
$GLOBALS['opts'] = array(); $GLOBALS['orders'] = array();
$cv = new $V();
check( false !== strpos( $src, "add_action( 'woocommerce_pre_payment_complete', array( \$this, 'mark_payment_request' ), 1, 1 );" ), 'payment request marked on woocommerce_pre_payment_complete (before the paid status is saved)' );
/* (a1) auto-complete hooked on order_status_processing: completes before woocommerce_payment_complete runs */
$a1 = r9_order( 4901, 5 );
$cv->mark_payment_request( 4901 );
$a1->status = 'completed';
$cv->handle_order_status_changed( 4901, 'processing', 'completed', $a1 );
$cv->handle_payment_complete( 4901 );
check( 'payment_complete' === $a1->get_meta( '_mobo_order_paid_trigger' ) && '' === $a1->get_meta( '_mobo_order_submit_status' ) && isset( q_rows()['4901'] ), 'auto-complete on order_status_processing (inside the payment request) -> bought normally (was: aborted silently)' );
/* (a2) auto-complete on woocommerce_payment_complete priority 10 (< 20) */
$a2 = r9_order( 4902, 5 );
$cv->mark_payment_request( 4902 );
$a2->status = 'completed';
$cv->handle_order_status_changed( 4902, 'processing', 'completed', $a2 );
check( 'payment_complete' === $a2->get_meta( '_mobo_order_paid_trigger' ) && isset( q_rows()['4902'] ), 'auto-complete on woocommerce_payment_complete priority 10 -> bought normally' );
/* (a3) thank-you page completion in a later front-end request */
$a3 = r9_order( 4903, 600 ); $a3->status = 'completed';
$cv->handle_order_status_changed( 4903, 'processing', 'completed', $a3 );
check( 'payment_complete' === $a3->get_meta( '_mobo_order_paid_trigger' ) && true === call( $cv, 'order_status_allows_submission', $a3 ), 'thank-you page completion (front-end, 10 min after payment) -> bought normally' );
/* (b) cron / admin / shop manager / late */
Mobo_Core_Problem_Report::$log = array();
$GLOBALS['doing_cron'] = true;
$b1 = r9_order( 4911, 600 ); $b1->status = 'completed';
$cv->handle_order_status_changed( 4911, 'processing', 'completed', $b1 );
$GLOBALS['doing_cron'] = false;
check( 'held_completed_review' === $b1->get_meta( '_mobo_order_submit_status' ) && 'yes' === $b1->get_meta( '_mobo_order_requires_review' ) && ! isset( q_rows()['4911'] ) && 1 === count( $b1->notes ), 'cron completion -> terminal review: row removed, review flag, one Persian note' );
check( in_array( array( 'record', 'order_completed_review', '4911', 1 ), Mobo_Core_Problem_Report::$log, true ) && isset( get_option( Mobo_Core_Checkout_Validator::STALE_INDEX_OPTION )[4911] ), '...problem (order id only) and listed for Send/Dismiss' );
$GLOBALS['is_admin'] = true;
$b2 = r9_order( 4912, 600 ); $b2->status = 'completed';
$cv->handle_order_status_changed( 4912, 'processing', 'completed', $b2 );
$GLOBALS['is_admin'] = false;
check( 'held_completed_review' === $b2->get_meta( '_mobo_order_submit_status' ), 'wp-admin / admin-ajax completion -> terminal review' );
$b3 = r9_order( 4913, 7200 ); $b3->status = 'completed';
$cv->handle_order_status_changed( 4913, 'processing', 'completed', $b3 );
check( 'held_completed_review' === $b3->get_meta( '_mobo_order_submit_status' ), 'front-end completion 2 h after payment -> terminal review' );
check( false !== strpos( $src, "( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST )" ), 'WP-CLI and REST completions take the same path (not a gateway completion)' );
/* owner_pending -> completed -> processing */
$op = r9_order( 4921, 600, array( '_mobo_order_submit_status' => 'blocked_owner_pending', '_mobo_order_requires_review' => 'yes' ) ); $op->status = 'completed';
$cv->handle_order_status_changed( 4921, 'processing', 'completed', $op );
check( 'held_completed_review' === $op->get_meta( '_mobo_order_submit_status' ), 'blocked_owner_pending + front-end completion right after payment -> review (only status \'\'/queued can be the gateway\'s)' );
$op->status = 'processing';
unset( $GLOBALS['opts']['mobo_core_mobo_order_submission_queue']['4921'] );
$cv->handle_order_status_changed( 4921, 'completed', 'processing', $op );
$cv->handle_order_status_changed( 4921, 'on-hold', 'processing', $op );
check( 'held_completed_review' === $op->get_meta( '_mobo_order_submit_status' ) && ! isset( q_rows()['4921'] ), '...back to processing: never re-queued' );
check( '' === call( $cv, 'held_order_recovery_reason', $op, 1 ), '...no sweep revives it (owner-pending recovery, price recheck)' );
foreach ( array( 'failed', 'price_review' ) as $k => $st ) {
	$x = r9_order( 4931 + $k, 600, array( '_mobo_order_submit_status' => $st ) ); $x->status = 'completed';
	$cv->handle_order_status_changed( 4931 + $k, 'processing', 'completed', $x );
	check( 'held_completed_review' === $x->get_meta( '_mobo_order_submit_status' ), "status {$st} + completion -> review (never revived later)" );
}
/* only an explicit Send buys it */
$b1->meta['_mobo_order_paid_trigger'] = 'admin_send';
check( true === call( $cv, 'order_status_allows_submission', $b1 ) && false !== strpos( $src, "\$order->update_meta_data( '_mobo_order_paid_trigger', 'admin_send' );" ), "administrator Send of a completed review order sets an explicit trigger the purchase accepts" );
check( false !== strpos( $src, "array( 'held_stale', self::COMPLETED_REVIEW_STATUS, self::ADDRESS_HOLD_STATUS, self::UNPAID_REVIEW_STATUS ), true ) ) {\n\t\t\twp_die(" ), 'Send/Dismiss accept the review state' );
/* auto-order off: nothing at all */
$GLOBALS['auto_off'] = true;
Mobo_Core_Problem_Report::$log = array();
$GLOBALS['logged_in'] = true;
$off = order_at( 4941, 600 ); $off->status = 'completed'; $GLOBALS['orders'][4941] = $off;
$cv->handle_order_status_changed( 4941, 'processing', 'completed', $off );
check( '' === $off->get_meta( '_mobo_order_submit_status' ) && empty( $off->notes ) && empty( Mobo_Core_Problem_Report::$log ), 'auto-order off -> no abort, no note, no problem' );
unset( $GLOBALS['auto_off'] ); $GLOBALS['logged_in'] = false;

/* ------------------------------------------------------------------ */
function get_current_user_id() { return 1; }
echo "\n[R10] round 6: gateway first, pending->completed, first purchase only, Send everywhere\n";
$GLOBALS['logged_in'] = false; $GLOBALS['doing_cron'] = false; $GLOBALS['is_admin'] = false;
$GLOBALS['opts'] = array(); $GLOBALS['orders'] = array();
$cv = new $V();
/* item 1: gateway completion while auto-order reads OFF still records the trigger */
$GLOBALS['auto_off'] = true;
$g = r9_order( 5001, 300 ); $g->status = 'completed';
$cv->mark_payment_request( 5001 );
$cv->handle_order_status_changed( 5001, 'processing', 'completed', $g );
check( 'payment_complete' === $g->get_meta( '_mobo_order_paid_trigger' ) && true === call( $cv, 'order_status_allows_submission', $g ), 'gateway completion while auto-order reads off -> paid trigger set anyway (bought once it reads on)' );
$n = r9_order( 5002, 300, array( '_mobo_order_paid_trigger' => 'payment_complete' ) ); $n->status = 'completed';
$GLOBALS['doing_cron'] = true;
$cv->handle_order_status_changed( 5002, 'processing', 'completed', $n );
$GLOBALS['doing_cron'] = false;
check( '' === $n->get_meta( '_mobo_order_paid_trigger' ) && '' === $n->get_meta( '_mobo_order_submit_status' ) && empty( $n->notes ), 'auto-order off + cron completion -> stale payment_complete trigger cleared, otherwise nothing (step 0)' );
unset( $GLOBALS['auto_off'] );
/* item 2: pending -> completed */
$GLOBALS['logged_in'] = true;
$pm_order = r9_order( 5003, 300 ); $pm_order->status = 'completed';
$cv->handle_order_status_changed( 5003, 'pending', 'completed', $pm_order );
check( 'held_completed_review' === $pm_order->get_meta( '_mobo_order_submit_status' ), 'pending -> completed by a shop manager (not the payment request) -> the one rule: review' );
$GLOBALS['logged_in'] = false;
$pr = r9_order( 5004, 5 ); $pr->status = 'completed';
$cv->mark_payment_request( 5004 );
$cv->handle_order_status_changed( 5004, 'pending', 'completed', $pr );
check( '' === $pr->get_meta( '_mobo_order_submit_status' ) && isset( q_rows()['5004'] ), 'pending -> completed inside the payment request -> left to handle_payment_complete (bought)' );
/* item 1b: the processor holds a completed order instead of aborting it */
$GLOBALS['opts'] = array( Mobo_Core_Checkout_Validator::STALE_HOLD_DONE_OPTION => array( 'at' => time() ) );
$GLOBALS['orders'] = array();
$pc = r9_order( 5005, 300 ); $pc->status = 'completed';
$cv = new $V();
$cv->process_queued_mobo_order_submissions( 1, 'test' );
check( 'held_completed_review' === $pc->get_meta( '_mobo_order_submit_status' ) && isset( get_option( Mobo_Core_Checkout_Validator::STALE_INDEX_OPTION )[5005] ), 'processor meets a completed order without trigger -> held_completed_review with Send/Dismiss (not a bare abort)' );
/* item 3: only the first purchase of the request starts from a fresh budget */
$GLOBALS['tl_allowed'] = false; $GLOBALS['ini'] = array( 'max_execution_time' => 30 );
$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 25;
Mobo_Core_Checkout_Validator::set_order_stage_first( true );
call( $cv, 'start_purchase_budget' );
$first = call( $cv, 'purchase_seconds_remaining' );
call( $cv, 'start_purchase_budget' );
$second = call( $cv, 'purchase_seconds_remaining' );
check( $first > 29 && $second < 6, 'first purchase: ~30 s from its start; second purchase in the same request: request-start deadline (~5 s)' );
Mobo_Core_Checkout_Validator::set_order_stage_first( false );
$GLOBALS['ini'] = array(); unset( $_SERVER['REQUEST_TIME_FLOAT'] );
/* item 4: Send from the order screen / Retry */
$GLOBALS['opts'] = array();
$hr = r9_order( 5006, 300, array( '_mobo_order_submit_status' => 'held_completed_review', '_mobo_order_requires_review' => 'yes' ) ); $hr->status = 'completed';
unset( $GLOBALS['opts']['mobo_core_mobo_order_submission_queue']['5006'] );
$GLOBALS['opts'][ Mobo_Core_Checkout_Validator::STALE_INDEX_OPTION ] = array( 5006 => time() );
Mobo_Core_Problem_Report::$log = array();
$cv = new $V();
call( $cv, 'release_held_order_by_admin', $hr, 'admin_retry_as_send' );
check( 'admin_send' === $hr->get_meta( '_mobo_order_paid_trigger' ) && ! isset( get_option( Mobo_Core_Checkout_Validator::STALE_INDEX_OPTION )[5006] ) && in_array( array( 'resolve', 'order_completed_review', '5006', 1 ), Mobo_Core_Problem_Report::$log, true ), 'administrator Send (shared by notice, order screen and Retry): explicit trigger, out of the held list, problem resolved' );
$retry = substr( $src, strpos( $src, 'public function handle_admin_retry_mobo_order_submission()' ), 3200 );
check( false !== strpos( $retry, "\$this->release_held_order_by_admin( \$order, 'admin_retry_as_send' );" ) && strpos( $retry, "check_admin_referer( 'mobo_core_retry_mobo_order_submission_' . \$order_id );" ) < strpos( $retry, 'release_held_order_by_admin' ) && strpos( $retry, "current_user_can( 'manage_woocommerce' )" ) < strpos( $retry, 'release_held_order_by_admin' ), 'Retry acts as Send for held orders, after the capability and nonce checks' );
check( false !== strpos( $src, '$this->render_held_order_actions( $order );' ) && false !== strpos( $src, '$this->render_box_action( $action[0], $order_id, $action[1], $action[2], $action[3] );' ), 'order edit screen shows Send/Dismiss for held_stale and held_completed_review (manage_woocommerce, per-order nonce; no nested form)' );

/* ------------------------------------------------------------------ */
echo "\n[R21] owner 2026-12-12: cash on delivery is held for the shop's approval\n";
$GLOBALS['opts'] = array(); $GLOBALS['orders'] = array(); unset( $GLOBALS['auto_off'] );
$GLOBALS['opts']['mobo_core_order_auto_submit_enabled'] = '1';
Mobo_Core_Problem_Report::$log = array();
$cv = new $V();
check( $V::is_pay_later_method( 'cod' ) && ! $V::is_pay_later_method( 'zarinpal' ) && ! $V::is_pay_later_method( '' ) && ! $V::is_pay_later_method( 'bacs' ), 'pay-later methods: cod only by default (bacs/cheque wait on-hold until the shop marks them processing)' );
$cod = order_at( 6101, 60 ); $cod->payment_method = 'cod';
$GLOBALS['orders'][6101] = $cod;
$GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array( '6101' => array( 'orderId' => 6101, 'queueToken' => 't', 'queuedAt' => time(), 'gen' => 2, 'context' => array() ) );
$cv->handle_order_status_changed( 6101, 'pending', 'processing', $cod );
check( 'held_unpaid_review' === $cod->get_meta( '_mobo_order_submit_status' ) && 'yes' === $cod->get_meta( '_mobo_order_requires_review' ) && ! isset( q_rows()['6101'] ), 'COD order entering processing -> held_unpaid_review, review flag, queue row removed' );
check( 1 === count( $cod->notes ) && false !== strpos( $cod->notes[0], 'پرداخت در محل' ) && isset( get_option( $V::STALE_INDEX_OPTION )[6101] ), 'one Persian note and listed in the Send/Dismiss notice' );
$cv->handle_order_status_changed( 6101, 'on-hold', 'processing', $cod );
check( 1 === count( $cod->notes ) && 'held_unpaid_review' === $cod->get_meta( '_mobo_order_submit_status' ), 'back to processing never revives it (no second note, still held)' );
$qbody = substr( $src, strpos( $src, 'private function queue_mobo_order_submission(' ), 4200 );
check( false !== strpos( $qbody, 'if ( $this->order_needs_unpaid_approval( $order ) ) {' ) && strpos( $qbody, 'order_needs_unpaid_approval' ) < strpos( $qbody, "update_meta_data( '_mobo_order_submit_queued', 'yes' )" ), 'recovery / catch-up / Send queue path refuses an unapproved COD order before it is queued' );
$cod->status = 'completed';
$cv->handle_order_status_changed( 6101, 'processing', 'completed', $cod );
check( 'held_unpaid_review' === $cod->get_meta( '_mobo_order_submit_status' ), 'shop completes it after delivery -> stays held (never bought automatically)' );
$cod->status = 'processing';
call( $cv, 'release_held_order_by_admin', $cod, 'admin_stale_release' );
$approved = $cod->get_meta( '_mobo_order_unpaid_approved' );
check( is_array( $approved ) && 1 === $approved['userId'] && ! call( $cv, 'order_needs_unpaid_approval', $cod ) && ! isset( get_option( $V::STALE_INDEX_OPTION )[6101] ), 'administrator Send approves it: approval recorded, out of the held list' );
check( in_array( array( 'resolve', 'order_unpaid_review', '6101', 1 ), Mobo_Core_Problem_Report::$log, true ) || 'held_unpaid_review' !== $cod->get_meta( '_mobo_order_submit_status' ), 'after Send the order leaves the held state' );
$on = order_at( 6102, 60 ); $on->payment_method = 'zarinpal';
check( ! call( $cv, 'order_needs_unpaid_approval', $on ), 'online-paid order needs no approval (bought as before)' );
$sw = order_at( 6105, 60 ); $sw->payment_method = 'cod';
check( call( $cv, 'order_needs_unpaid_approval', $sw ), 'setting absent -> default ON: COD needs approval' );
$GLOBALS['opts']['mobo_core_pay_later_requires_approval'] = '0';
check( ! call( $cv, 'order_needs_unpaid_approval', $sw ), 'shop switched the setting off -> COD bought like a paid order' );
$GLOBALS['opts']['mobo_core_pay_later_requires_approval'] = '1';
check( call( $cv, 'order_needs_unpaid_approval', $sw ), 'setting on -> COD waits for approval' );
unset( $GLOBALS['opts']['mobo_core_pay_later_requires_approval'] );
check( true === call( $cv, 'hold_unpaid_for_review', $cod2 = order_at( 6103, 60, array( '_mobo_order_submit_status' => 'held_unpaid_review' ) ), array( 'connectionId' => 1 ), 't' ) && empty( $cod2->notes ), 'holding twice is a no-op (no duplicate note)' );
$fin = substr( $src, strpos( $src, 'private function validate_order_before_wallet_payment(' ), 2600 );
check( false !== strpos( $fin, 'order_needs_unpaid_approval( $fresh )' ) && false !== strpos( $fin, "'mobo_core_final_order_unpaid'" ), 'last boundary before Wallet refuses an unapproved COD order' );
$proc = substr( $src, strpos( $src, "mark_order_scope_unsubmittable( \$order, \$scope, 'queue_processor' );" ), 600 );
check( false !== strpos( $proc, "'none' === \$attempt_state && \$this->order_needs_unpaid_approval( \$order )" ), 'queue processor holds an unapproved COD order (only when no attempt is in flight)' );
$retry = substr( $src, strpos( $src, 'public function handle_admin_retry_mobo_order_submission()' ), 20000 );
check( strpos( $retry, '$this->approve_unpaid_order_by_admin( $order );' ) < strpos( $retry, '$result = $this->submit_order_to_mobo( $order, $retry_context );' ) && strpos( $retry, "check_admin_referer( 'mobo_core_retry_mobo_order_submission_' . \$order_id );" ) < strpos( $retry, 'approve_unpaid_order_by_admin' ), 'manual Retry approves a COD order only after the capability and nonce checks' );
$GLOBALS['auto_off'] = true;
$off = order_at( 6104, 60 ); $off->payment_method = 'cod'; $GLOBALS['orders'][6104] = $off;
$cv->handle_order_status_changed( 6104, 'pending', 'processing', $off );
check( 'held_unpaid_review' !== $off->get_meta( '_mobo_order_submit_status' ) && empty( $off->notes ), 'auto-order off: no hold notice (nothing would be bought; the processor holds it if auto-order is switched on later)' );
unset( $GLOBALS['auto_off'] );

echo PHP_EOL . ( $failures ? "FAILED: $failures of $checks" : "ALL $checks CHECKS PASSED" ) . PHP_EOL;
exit( $failures ? 1 : 0 );
