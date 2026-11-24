<?php
/**
 * fix-bought-status-1122: a bought order keeps showing as bought.
 *
 * Live (staging d0b1200): re-firing the payment hooks on an order already
 * bought at the Source (Mobo order 880000001), after its product had been
 * excluded from the custom-storage migration, turned it into
 * blocked_quarantined + requires-review. No second purchase happened.
 *
 *  [1] bought -> exclude product -> re-fire payment / status hooks: status
 *      stays "success", no review flag, nothing queued, nothing purchased;
 *  [2] every later hold / scope writer leaves a bought order untouched;
 *  [3] scope (exclusion / quarantine) still applies to an order not yet submitted;
 *  [4] an already-overwritten bought order shows as bought again (hook / heal);
 *      a real post-purchase review reason is kept.
 *
 * Harness shared with audit3-money-test.php.
 *
 * Run: php tests-dev/bought-status-lock-test.php   (PHP 7.4 and 8.x)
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

if ( ! function_exists( 'get_transient' ) ) { function get_transient( $k ) { return $GLOBALS['tr'][ $k ] ?? false; } function set_transient( $k, $v, $t = 0 ) { $GLOBALS['tr'][ $k ] = $v; return true; } function delete_transient( $k ) { unset( $GLOBALS['tr'][ $k ] ); return true; } }

$cv = new $V();
$excl = static function ( $id ) { $GLOBALS['pm'][ $id ]['_mobo_backfill_excluded_hold'] = '1'; };
$bought = static function ( $id, $extra = array() ) {
	$o = order_at( $id, 600, array_merge( array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880000001, '_mobo_order_submit_status' => 'success' ), $extra ) );
	$GLOBALS['orders'][ $id ] = $o;
	return $o;
};
$untouched = static function ( $o ) {
	return 'success' === $o->get_meta( '_mobo_order_submit_status' ) && '' === $o->get_meta( '_mobo_order_requires_review' ) && '' === $o->get_meta( '_mobo_order_scope_status' );
};

echo "[1] bought -> product excluded -> hooks re-fired\n";
$GLOBALS['opts'] = array(); $GLOBALS['orders'] = array(); $GLOBALS['http'] = array(); $GLOBALS['http_calls'] = array(); $GLOBALS['pm'] = array();
$o = $bought( 5001 );
$excl( 80 );
$scope = call( $cv, 'get_order_mobo_item_scope', $o );
check( 'quarantined' === $scope['status'], '(setup) the excluded product makes the scope "quarantined"' );
$cv->handle_order_status_changed( 5001, 'pending', 'processing', $o );
check( $untouched( $o ), 'pending -> processing re-fired: status stays success, no review, no scope status' );
$cv->mark_payment_request( 5001 );
$cv->handle_payment_complete( 5001 );
check( $untouched( $o ), 'payment complete re-fired: unchanged' );
$o->status = 'on-hold'; $cv->handle_order_status_changed( 5001, 'processing', 'on-hold', $o );
$o->status = 'processing'; $cv->handle_order_status_changed( 5001, 'on-hold', 'processing', $o );
check( $untouched( $o ), 'on-hold -> processing: unchanged' );
$o->status = 'completed'; $cv->handle_order_status_changed( 5001, 'processing', 'completed', $o );
check( $untouched( $o ), 'processing -> completed (completion rule): unchanged' );
$o->status = 'processing';
check( array() === q_rows() && empty( $GLOBALS['http_calls'] ), 'nothing queued, no Source request (no purchase)' );
try { $cv->process_queued_mobo_order_submissions( 5, 'test' ); } catch ( Throwable $e ) { unset( $e ); }
check( $untouched( $o ) && empty( $GLOBALS['http_calls'] ), 'a queue pass afterwards: still bought, nothing purchased' );

echo "\n[2] every later hold / scope writer leaves a bought order untouched\n";
$writers = array(
	array( 'mark_order_scope_unsubmittable', array( $scope, 'test' ) ),
	array( 'mark_order_scope_invalid', array( $scope, 'test' ) ),
	array( 'mark_order_as_not_mobo', array( $scope, 'test' ) ),
	array( 'hold_stale_order', array( 'max_age', 'test' ) ),
	array( 'p17_hold_no_send', array( 'test' ) ),
	array( 'hold_address_pending', array( new WP_Error( 'x', 'address pending' ) ) ),
	array( 'hold_if_shipping_method_unmapped', array() ),
	array( 'requeue_recovered_order', array( 'test', 1 ) ),
	array( 'resolve_owner_pending_items', array( 1 ) ),
	array( 'hold_completed_for_review', array( 'success', $scope ) ),
	array( 'hold_order_for_clone_review', array( 'test' ) ),
);
foreach ( $writers as $w ) {
	try { call( $cv, $w[0], $o, ...$w[1] ); } catch ( Throwable $e ) { echo '  (' . $w[0] . ' threw: ' . $e->getMessage() . ")\n"; }
	check( $untouched( $o ), $w[0] . '(): no status change, no review flag' );
}
$GLOBALS['opts'][ $V::SHIPPING_HOLD_INDEX_OPTION ] = array( 5001 => 'flat_rate' );
$GLOBALS['opts']['mobo_core_mobo_order_submission_enabled'] = '1';
$o->meta['_mobo_order_submit_status'] = $V::SHIPPING_HOLD_STATUS; // as if an earlier build had held it
try { call( $cv, 'recheck_shipping_mapping_holds' ); } catch ( Throwable $e ) { echo '  (recheck threw: ' . $e->getMessage() . ")\n"; }
check( 'held_stale' !== $o->get_meta( '_mobo_order_submit_status' ) && '' === $o->get_meta( '_mobo_order_requires_review' ), 'shipping recheck: a bought order is never turned into "ready to send" / review' );
$o->meta['_mobo_order_submit_status'] = 'success';

echo "\n[3] scope still applies to an order not yet submitted\n";
$n = order_at( 5010, 600 ); $GLOBALS['orders'][5010] = $n;
$cv->handle_order_status_changed( 5010, 'pending', 'processing', $n );
check( 'blocked_quarantined' === $n->get_meta( '_mobo_order_submit_status' ) && 'yes' === $n->get_meta( '_mobo_order_requires_review' ) && empty( $GLOBALS['http_calls'] ), 'unsubmitted order with the excluded product: blocked_quarantined + review (manual), never bought automatically' );

echo "\n[4] an already-overwritten bought order shows as bought again\n";
$c = $bought( 5020, array( '_mobo_order_submit_status' => 'blocked_quarantined', '_mobo_order_scope_status' => 'quarantined', '_mobo_order_requires_review' => 'yes' ) );
$cv->handle_order_status_changed( 5020, 'pending', 'processing', $c );
check( $untouched( $c ) && 1 === count( $c->notes ) && false !== strpos( $c->notes[0], '880000001' ), 're-fired hook on the staging-shaped order: back to success, review cleared, one note (no purchase)' );
$d = $bought( 5021, array( '_mobo_order_submit_status' => 'blocked_quarantined', '_mobo_order_requires_review' => 'yes', '_mobo_order_changed_after_submission' => array( 'what' => 'refunded', 'at' => time() ) ) );
$cv->handle_payment_complete( 5021 );
check( 'success' === $d->get_meta( '_mobo_order_submit_status' ) && 'yes' === $d->get_meta( '_mobo_order_requires_review' ), 'a real post-purchase reason (refunded after purchase) keeps its review flag; the status is restored' );
$e = $bought( 5022, array( '_mobo_order_submit_status' => 'held_address_pending', '_mobo_order_requires_review' => 'yes' ) );
$f = $bought( 5023, array( '_mobo_order_submit_status' => 'failed' ) ); // not a later-overwrite status: left alone
check( false !== get_option( $V::BOUGHT_HEAL_DONE, false ), 'the heal runs from the queue pass (cron) - it already ran once above' );
delete_option( $V::BOUGHT_HEAL_DONE );
$restored = $cv->heal_bought_statuses();
check( 1 === $restored && $untouched( $e ) && 'failed' === $f->get_meta( '_mobo_order_submit_status' ) && false !== get_option( $V::BOUGHT_HEAL_DONE, false ), 'one-time heal (cron): restores the overwritten bought order, leaves other statuses, marks done' );
check( 0 === $cv->heal_bought_statuses(), '...then a no-op' );
check( $V::is_later_overwrite_status( 'blocked_quarantined' ) && $V::is_later_overwrite_status( 'held_stale' ) && ! $V::is_later_overwrite_status( 'success' ) && ! $V::is_later_overwrite_status( 'uncertain' ), 'later-overwrite statuses: blocked_* / held_* / holds; never success / uncertain' );
check( empty( $GLOBALS['http_calls'] ), 'no Source request in the whole suite (nothing purchased)' );

echo "\n{$checks} checks, {$failures} failure(s) on PHP " . PHP_VERSION . "\n";
exit( $failures > 0 ? 1 : 0 );
