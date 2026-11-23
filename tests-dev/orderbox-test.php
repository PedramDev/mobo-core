<?php
/**
 * fix-orderbox-1122: Mobo order box without nested forms; box state after Send.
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
/* ---------------- order-box rendering stubs ---------------- */
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return (string) $s; }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function admin_url( $p = '' ) { return 'http://shop.test/wp-admin/' . $p; }
function wp_create_nonce( $a ) { return 'nonce:' . $a; }
function wp_date( $f, $t = null ) { return gmdate( $f, null === $t ? time() : $t ); }
function get_current_user_id() { return 1; }
final class Mobo_Core_Connection_Repository {
	public static function get_by_id( $id ) { return 1 === absint( $id ) ? array( 'id' => 1, 'is_enabled' => 1 ) : null; }
	public static function get_by_id_fresh( $id ) { return self::get_by_id( $id ); }
	public static function is_provisioned( $row ) { return true; }
	public static function table_exists() { return false; }
	public static function count_enabled() { return 1; }
	public static function multi_connection_runtime_ready() { return true; }
	public static function connection_ownership_ready() { return true; }
}
$GLOBALS['money_ok'] = true;
unset( $GLOBALS['money_status'] );
function box_html( $cv, $order ) {
	ob_start();
	$cv->render_order_meta_box( $order );
	return (string) ob_get_clean();
}
$GLOBALS['opts'] = array(); $GLOBALS['orders'] = array();
$cv = new $V();

echo "\n[B1] no nested forms: every box action is a JS-submitted button\n";
$f = order_at( 7001, 600, array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error' => 'x', '_mobo_order_submission_log' => array( array( 'time' => time(), 'action' => 'order_submission_failed', 'context' => array() ) ) ) );
$GLOBALS['orders'][7001] = $f;
$h = box_html( $cv, $f );
$first_box = $h;
check( false === stripos( $h, '<form' ), 'failed order box: no <form> (WooCommerce wraps the box in its own order form on HPOS and legacy screens)' );
check( false !== strpos( $h, 'data-mobo-action="mobo_core_retry_mobo_order_submission"' ) && false !== strpos( $h, 'data-mobo-nonce="nonce:mobo_core_retry_mobo_order_submission_7001"' ) && false !== strpos( $h, '<button type="button" class="button button-primary" data-mobo-submit="1">ارسال مجدد به موبو</button>' ), 'Retry: action, per-order nonce (same as check_admin_referer), type=button' );
check( false !== strpos( $h, 'data-mobo-action="mobo_core_clear_mobo_order_log"' ) && false !== strpos( $h, 'data-mobo-nonce="nonce:mobo_core_clear_mobo_order_log_7001"' ), 'clear technical log: same pattern' );
check( 1 === substr_count( $h, '<script>' ), 'the submit script is printed once per page (two actions here)' );
check( false !== strpos( $h, 'document.body.appendChild(f);f.submit();' ) && false !== strpos( $h, 'b.disabled=true' ) && false !== strpos( $h, 'add("_wpnonce",box.getAttribute("data-mobo-nonce"))' ) && false !== strpos( $h, 'f.action="http:\/\/shop.test\/wp-admin\/admin-post.php"' ), 'script: temporary form on <body> (outside the order form), nonce + referer, POST to admin-post.php, button disabled after the first click' );

echo "\n[B2] held order: Send / Dismiss buttons, the box says what it waits for\n";
$hr = order_at( 7002, 600, array( '_mobo_order_submit_status' => 'held_completed_review', '_mobo_order_requires_review' => 'yes' ) ); $hr->status = 'completed';
$GLOBALS['orders'][7002] = $hr;
$h = box_html( $cv, $hr );
check( false === stripos( $h, '<form' ) && false !== strpos( $h, 'data-mobo-action="mobo_core_stale_order_send"' ) && false !== strpos( $h, 'data-mobo-nonce="nonce:mobo_core_stale_order_send_7002"' ) && false !== strpos( $h, 'data-mobo-action="mobo_core_stale_order_dismiss"' ), 'Send and Dismiss as buttons with their per-order nonces' );
check( false !== strpos( $h, 'تکمیل‌شده پیش از خرید؛ منتظر تصمیم شما' ) && false === strpos( $h, 'data-mobo-action="mobo_core_retry_mobo_order_submission"' ), 'state "completed before purchase; waits for you", no second Retry button' );
$st = call( $cv, 'get_order_admin_submission_state', order_at( 7003, 600, array( '_mobo_order_submit_status' => 'held_shipping_mapping' ) ) );
check( 'منتظر نگاشت روش ارسال' === $st['label'] && empty( $st['canRetry'] ), 'shipping-mapping hold: its own label' );

echo "\n[B3] remote-cancel confirmation without a nested form\n";
$uc = order_at( 7004, 600, array( '_mobo_order_submit_status' => 'uncertain', '_mobo_order_submit_attempted' => 'yes', '_mobo_order_pending_remote_id' => 555, '_mobo_order_pending_token' => 'tok' ) );
$GLOBALS['orders'][7004] = $uc;
$h = box_html( $cv, $uc );
check( false === stripos( $h, '<form' ) && false !== strpos( $h, 'data-mobo-action="mobo_core_confirm_remote_cancelled"' ) && false !== strpos( $h, 'data-mobo-name="remote_order_id" data-mobo-required="1"' ) && false !== strpos( $h, 'data-mobo-name="mobo_confirm" value="1" data-mobo-required="1"' ), 'remote order number + confirmation checkbox kept, collected by the script' );
check( 0 === preg_match( '/\sname="(remote_order_id|mobo_confirm)"/', $h ), '...without name= so saving the WooCommerce order never posts them' );
check( false !== strpos( $first_box, 'if(req&&!i.checked){window.alert(' ) && 0 === substr_count( $h, '<script>' ), 'required checkbox / number checked before submitting (script printed once, on the first box)' );

echo "\n[B4] after Send the box reflects the current state\n";
$sent = order_at( 7005, 600, array( '_mobo_order_submit_status' => 'stale_released', '_mobo_order_paid_trigger' => 'admin_send' ) ); $sent->status = 'completed';
$sent->meta['_mobo_order_submit_status'] = 'running'; $sent->meta['_mobo_order_submit_attempted'] = 'yes'; $sent->meta['_mobo_order_submit_attempted_at'] = time(); $sent->meta['_mobo_order_submit_attempt_key'] = 'k';
check( 'در حال ارسال' === call( $cv, 'get_order_admin_submission_state', $sent )['label'], 'completed order released with Send, purchase running -> "in progress" (was "out of submission status")' );
$sent->meta['_mobo_order_submit_status'] = 'failed'; unset( $sent->meta['_mobo_order_submit_attempted'] );
$fs = call( $cv, 'get_order_admin_submission_state', $sent );
check( 'ارسال ناموفق' === $fs['label'] && ! empty( $fs['canRetry'] ), '...failed -> "failed" with Retry' );
$bought = order_at( 7006, 600, array( '_mobo_order_submit_status' => 'stale_released', '_mobo_order_requires_review' => 'yes', '_mobo_order_stale_reason' => 'shipping_mapping_added', '_mobo_order_submit_attempt_key' => 'k' ) );
$GLOBALS['orders'][7006] = $bought;
call( $cv, 'mark_mobo_order_submission_success', $bought, 9001, 'tok', 3, array( 'paid' => true ) );
$bs = call( $cv, 'get_order_admin_submission_state', $bought );
check( '' === $bought->get_meta( '_mobo_order_requires_review' ) && 'ثبت شد #9001' === $bs['label'] && 'success' === $bs['tone'], 'bought -> review flag cleared, box says "bought #9001" (was "needs review, don\'t Retry")' );
$bought->meta['_mobo_order_post_payment_diverged'] = 'yes';
check( 'ثبت شد؛ نیازمند بررسی' === call( $cv, 'get_order_admin_submission_state', $bought )['label'], 'a real post-payment divergence still shows "needs review"' );

echo PHP_EOL . ( $failures ? "FAILED: $failures of $checks" : "ALL $checks CHECKS PASSED" ) . PHP_EOL;
exit( $failures ? 1 : 0 );
