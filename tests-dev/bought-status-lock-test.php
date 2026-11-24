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
 *  [4] an already-overwritten bought order shows as bought again (hook /
 *      one-pass scan, fail closed); a real post-purchase review reason is kept;
 *  [5] renewals / resubscribes never inherit the purchase state (a renewal is
 *      bought normally); duplicates are never stripped automatically (flagged,
 *      bought once after the administrator clears a proven copy); unprovable
 *      purchase meta is never bought automatically, flagged once;
 *  [6] every real review reason survives the restore;
 *  [7] the status hook judges a fresh order;
 *  [8] 10.33.67-shaped orders (no binding, no ledger file): proven by the
 *      purchase time (binding written, false flags cleared), renewal copies
 *      flagged (never stripped, never bought), imports never stripped; the
 *      walker (cursor, every submitted order, fail closed); copies keep their
 *      purchase meta (never stripped, never re-bought);
 * [10] review of 558d04a (probe): "copied" - with stripping / clearing -
 *      needs POSITIVE LOCAL PROOF of a source order in this store; anything
 *      else is at most "unproven" (verify in the Mobo panel), never stripped,
 *      never clearable, never bought automatically;
 * [16] review of f0d70d4 (probe9): the skew window is this site's UTC offset
 *      + 1 h (cap 14 h); the ledger naming a deleted order refuses; an own
 *      record is weak evidence (neutral note); twins with unregistered statuses
 *      are named; the payment guard is cleared only when it is this purchase's;
 * [15] review of bb34351 (probe8): an own record proves a "copy"-dated order
 *      only within a 14 h timezone skew, with no other order of ANY status
 *      sharing the Mobo order and no other local order in the ledger; the
 *      "previous note was wrong" note only on strong proof; trashed / cancelled
 *      others not flagged; revenue retry stamped; scan v4;
 * [14] review of 4c73489 (probe7): the scan flags BOTH orders of a shared
 *      Mobo order; notes name the Mobo order (and a local order only when it
 *      carries the same Mobo order), with copy / original wording; trashed
 *      orders share; own record proves when nobody shares; revenue records
 *      retried / gated; a direct submit never touches a bought order;
 * [13] review of 4b6e659: the "clear copied purchase data" action is REMOVED -
 *      no plugin path re-buys an order carrying purchase meta; an own revenue
 *      record never proves an order whose Mobo order is shared; the revenue
 *      ledger records only proven purchases;
 * [12] review of 810e964 (probe5): a copy source must OWN the purchase by
 *      date-independent proof; an order's own revenue record / ledger entry
 *      never lets it be "copied" (and binds it even when the id is shared);
 * [11] review of de362ef (probe4): the source needs a LOWER id; nothing is
 *      ever stripped automatically on new orders (copies are flagged, the
 *      administrator clears); never self-bound on time evidence while another
 *      order shares the Mobo order; stale flags fixed.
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
	public $created_via = 'checkout';
	public function get_created_via() { return $this->created_via; }
	public function get_meta_data() { $out = array(); foreach ( $this->meta as $k => $v ) { $out[] = (object) array( 'key' => $k, 'value' => $v ); } return $out; }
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
require $inc . 'class-mobo-core-revenue-ledger.php';
function wc_get_order_statuses() { return array( 'wc-pending' => 1, 'wc-processing' => 1, 'wc-on-hold' => 1, 'wc-completed' => 1, 'wc-cancelled' => 1, 'wc-refunded' => 1, 'wc-failed' => 1 ); }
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
function wc_get_order( $id ) { if ( isset( $GLOBALS['throw_on'][ $id ] ) ) { throw new RuntimeException( 'bad order ' . $id ); } return isset( $GLOBALS['orders'][ $id ] ) ? $GLOBALS['orders'][ $id ] : false; }
/** Honours status, meta_key/meta_value, meta_compare NOT EXISTS, offset/limit (ids ascending). */
function wc_get_orders( $args ) {
	$GLOBALS['last_query'] = $args;
	if ( ! empty( $GLOBALS['heal_fail'] ) ) { $GLOBALS['wpdb']->last_error = 'simulated failure'; return array(); }
	$ids = array();
	foreach ( $GLOBALS['orders'] as $id => $o ) {
		if ( isset( $args['status'] ) && ! in_array( $o->status, (array) $args['status'], true ) ) { continue; }
		if ( ! isset( $args['status'] ) && 'trash' === $o->status ) { continue; } // as WooCommerce: trash only when asked
		if ( isset( $args['meta_key'] ) ) {
			$v = $o->get_meta( $args['meta_key'] );
			if ( isset( $args['meta_compare'] ) && 'NOT EXISTS' === $args['meta_compare'] ) { if ( '' !== $v ) { continue; } }
			elseif ( isset( $args['meta_compare'] ) && 'LIKE' === $args['meta_compare'] ) { if ( false === strpos( (string) $v, (string) $args['meta_value'] ) ) { continue; } }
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
	public $args = array(); public $postmeta = 'wp_postmeta'; public $posts = 'wp_posts'; public $walker_sql = '';
	public function prepare( $q, ...$a ) { $this->args = ( 1 === count( $a ) && is_array( $a[0] ) ) ? $a[0] : $a; return $q; }
	public function esc_like( $t ) { return addcslashes( (string) $t, '_%' ); }
	public function get_col( $q ) {
		if ( false !== strpos( $q, "WHERE m.meta_key = '_mobo_order_id' AND m.meta_value = %s LIMIT 5" ) ) {
			if ( ! empty( $GLOBALS['heal_fail'] ) ) { $this->last_error = 'simulated failure'; return array(); }
			$ids = array();
			foreach ( $GLOBALS['orders'] as $id => $o ) { if ( (string) $o->get_meta( '_mobo_order_id' ) === (string) $this->args[0] ) { $ids[] = $id; } } // ANY status
			sort( $ids );
			return array_slice( $ids, 0, 5 );
		}
		if ( false !== strpos( $q, "SELECT DISTINCT m.post_id FROM wp_postmeta m INNER JOIN wp_posts p ON p.ID = m.post_id AND p.post_type = 'shop_order' WHERE m.meta_key = %s AND m.meta_value = %s AND m.post_id > %d" ) ) {
			$this->walker_sql = $q;
			if ( ! empty( $GLOBALS['heal_fail'] ) ) { $this->last_error = 'simulated failure'; return array(); }
			$after = (int) $this->args[2]; $limit = (int) $this->args[3]; $ids = array();
			foreach ( $GLOBALS['orders'] as $id => $o ) { if ( $id > $after && 'yes' === $o->get_meta( '_mobo_order_submitted' ) ) { $ids[] = $id; } }
			sort( $ids );
			return array_slice( $ids, 0, $limit );
		}
		return array();
	}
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
	$o = order_at( $id, 600, array_merge( array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880000001, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => $id ), $extra ) );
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
check( false !== get_option( $V::BOUGHT_HEAL_AT, false ), 'the heal runs from the queue pass (cron) - it already ran once above' );
$restored = $cv->heal_bought_statuses();
check( 0 === $restored && 'held_address_pending' === $e->get_meta( '_mobo_order_submit_status' ), 'done / throttled: nothing runs again' );
$GLOBALS['heal_fail'] = true; delete_option( $V::BOUGHT_HEAL_AT ); delete_option( $V::BOUGHT_HEAL_DONE );
check( 0 === $cv->heal_bought_statuses() && false === get_option( $V::BOUGHT_HEAL_AT, false ) && 'held_address_pending' === $e->get_meta( '_mobo_order_submit_status' ), 'a failed order read (array() + last_error): nothing changed, throttle not stamped (retried)' );
$GLOBALS['heal_fail'] = false;
$restored = $cv->heal_bought_statuses();
check( 1 === $restored && $untouched( $e ) && 'failed' === $f->get_meta( '_mobo_order_submit_status' ) && false !== get_option( $V::BOUGHT_HEAL_DONE, false ), 'scan: restores the overwritten bought order, leaves other statuses, done after one full pass' );
check( $V::is_later_overwrite_status( 'blocked_quarantined' ) && $V::is_later_overwrite_status( 'held_stale' ) && ! $V::is_later_overwrite_status( 'success' ) && ! $V::is_later_overwrite_status( 'uncertain' ), 'later-overwrite statuses: blocked_* / held_* / holds; never success / uncertain' );

echo "\n[5] renewals never inherit the purchase state; duplicates are flagged, never stripped automatically\n";
$P0 = new ReflectionMethod( $V, 'bought_proof' ); $P0->setAccessible( true );
$parent_rows = array(
	array( 'meta_key' => '_mobo_order_submitted', 'meta_value' => 'yes' ), array( 'meta_key' => '_mobo_order_id', 'meta_value' => '880000001' ),
	array( 'meta_key' => '_mobo_order_submit_status', 'meta_value' => 'success' ), array( 'meta_key' => '_mobo_order_bought_for', 'meta_value' => '5001' ),
	array( 'meta_key' => '_mobo_revenue_ledger_v1', 'meta_value' => 'x' ), array( 'meta_key' => '_billing_phone', 'meta_value' => 'kept' ),
);
$rows = $cv->strip_copied_purchase_meta_rows( $parent_rows );
check( array( '_billing_phone' ) === array_map( static function ( $r ) { return $r['meta_key']; }, $rows ), 'wcs_renewal_order_meta / wcs_resubscribe_order_meta: purchase rows dropped, others kept' );
$data = $cv->strip_copied_purchase_meta_data( array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880000001, '_mobo_revenue_calculated_at' => 1, '_billing_city' => 'x' ) );
check( array( '_billing_city' => 'x' ) === $data, 'wc_subscriptions_renewal_order_data: purchase keys dropped' );
$src_hooks = file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' );
check( false !== strpos( $src_hooks, "add_filter( 'wcs_renewal_order_meta', array( \$this, 'strip_copied_purchase_meta_rows' )" ) && false !== strpos( $src_hooks, "add_filter( 'wcs_resubscribe_order_meta'," ) && false === strpos( $src_hooks, "add_action( 'woocommerce_new_order'" ) && ! method_exists( $V, 'strip_copied_purchase_meta_on_new_order' ), 'renewal / resubscribe filters registered; NO automatic strip on new orders (removed)' );
/* A renewal made from the filtered rows is bought normally. */
$GLOBALS['opts'] = array(); $GLOBALS['pm'] = array(); $GLOBALS['http_calls'] = array();
$GLOBALS['opts']['mobo_core_mobo_order_submission_enabled'] = '1';
$ren = order_at( 5100, 60 ); foreach ( $rows as $r ) { $ren->meta[ $r['meta_key'] ] = $r['meta_value']; } $GLOBALS['orders'][5100] = $ren;
$cv->handle_order_status_changed( 5100, 'pending', 'processing', $ren );
check( isset( q_rows()['5100'] ) && '' === $ren->get_meta( '_mobo_order_requires_review' ), 'renewal copy: queued for purchase like any new order (purchased normally)' );
/* A duplicated order (plugin copies all meta) bound to a local order: never stripped automatically - flagged, bought once after the administrator clears it. */
$dup = order_at( 5101, 60, array( '_mobo_order_submitted_at' => time() - 86400, '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880000001, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 5001, '_mobo_revenue_ledger_v1' => array( 'orderId' => 5001 ), '_billing_phone' => 'kept' ) );
$GLOBALS['orders'][5101] = $dup;
check( 880000001 === $dup->get_meta( '_mobo_order_id' ) && 0 === count( $dup->notes ), 'duplicate bound to local order #5001: NOT stripped on creation' );
$cv->handle_order_status_changed( 5101, 'pending', 'processing', $dup );
check( 'copied' === $dup->get_meta( '_mobo_order_bought_unproven' ) && ! isset( q_rows()['5101'] ) && false !== strpos( implode( ' ', $dup->notes ), 'با سفارش #5001 یکی است' ) && false !== strpos( implode( ' ', $dup->notes ), 'سفارش موبو 880000001 را در پنل موبو بررسی کنید' ), '...flagged with a note naming #5001 and the Mobo order 880000001 to check in the panel' );
check( ! method_exists( $V, 'clear_copied_purchase' ) && ! method_exists( $V, 'handle_admin_clear_copied_purchase' ) && false === strpos( $src_hooks, 'mobo_core_clear_copied_purchase' ) && ! isset( q_rows()['5101'] ) && 880000001 === $dup->get_meta( '_mobo_order_id' ), '...no clear action exists (method, handler, route, button removed): the copy is never re-bought by the plugin' );
/* A copy of a pre-binding order (purchase older than the copy): stripped only with the source in this store. */
$dup2 = order_at( 5102, 60, array( '_mobo_order_submitted_at' => time() - 86400, '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880000007, '_mobo_order_submit_status' => 'success', '_mobo_revenue_ledger_v1' => array( 'orderId' => 4000 ) ) );
$GLOBALS['orders'][5102] = $dup2;
check( 880000007 === $dup2->get_meta( '_mobo_order_id' ) && 'unproven' === $P0->invoke( $cv, $dup2 ), 'copy-shaped order WITHOUT its source in this store: unproven (no positive local proof)' );
$src4000 = order_at( 4000, 86400 * 2, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880000007, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 4000 ) ); $GLOBALS['orders'][4000] = $src4000;
check( 'copied' === $P0->invoke( $cv, $dup2 ) && 880000007 === $dup2->get_meta( '_mobo_order_id' ), '...with the source order #4000 (lower id, created earlier) in this store: copied - still not stripped automatically' );
/* Nothing provable either way: never stripped, never bought automatically, flagged once. */
$leg = order_at( 5103, 60, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880000009, '_mobo_order_submit_status' => 'success' ) );
$GLOBALS['orders'][5103] = $leg;
check( 880000009 === $leg->get_meta( '_mobo_order_id' ), 'unprovable purchase meta: NOT stripped (a re-saved bought order must never be bought twice)' );
$cv->handle_order_status_changed( 5103, 'pending', 'processing', $leg );
$cv->handle_payment_complete( 5103 );
check( ! isset( q_rows()['5103'] ) && 'yes' === $leg->get_meta( '_mobo_order_requires_review' ) && 'unproven' === $leg->get_meta( '_mobo_order_bought_unproven' ) && 1 === count( $leg->notes ), '...a hook flags it for review with ONE clear note (not silent), never queued' );
/* Sync safety: a genuinely bought order re-firing new_order keeps everything. */
$own = $bought( 5104 );
check( $untouched( $own ) && 880000001 === $own->get_meta( '_mobo_order_id' ) && 0 === count( $own->notes ), 'a bought order bound to itself (sync / re-save): untouched' );
$pre = order_at( 5105, 60, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880000011, '_mobo_order_submit_status' => 'success', '_mobo_revenue_ledger_v1' => array( 'orderId' => 5105 ) ) );
$GLOBALS['orders'][5105] = $pre;
$cv->handle_order_status_changed( 5105, 'pending', 'processing', $pre );
check( 'success' === $pre->get_meta( '_mobo_order_submit_status' ) && '' === $pre->get_meta( '_mobo_order_requires_review' ), 'a pre-binding bought order proven by its own revenue record: locked silently (no false review)' );

echo "\n[6] restore keeps every real post-purchase review reason\n";
foreach ( array( '_mobo_order_post_success_hook_failed' => 'yes', '_mobo_order_status_transition_suppressed' => time() ) as $key => $val ) {
	$r = $bought( 5200 + strlen( $key ), array( '_mobo_order_submit_status' => 'blocked_quarantined', '_mobo_order_requires_review' => 'yes', $key => $val ) );
	$cv->handle_payment_complete( $r->get_id() );
	check( 'success' === $r->get_meta( '_mobo_order_submit_status' ) && 'yes' === $r->get_meta( '_mobo_order_requires_review' ), $key . ': status restored, review kept' );
}
$r = $bought( 5250, array( '_mobo_order_submit_status' => 'blocked_quarantined', '_mobo_order_requires_review' => 'yes', '_mobo_order_submission_log' => array( array( 'action' => 'order_submission_status_transition_suppressed', 'at' => time() ) ) ) );
$cv->handle_payment_complete( 5250 );
check( 'yes' === $r->get_meta( '_mobo_order_requires_review' ), 'a suppressed status transition logged by an earlier build keeps its review' );

echo "\n[7] the status hook judges a fresh order (a stale hook object never writes)\n";
$stored = $bought( 5300 );
$stale  = order_at( 5300, 600 ); // the hook's object, read before the purchase was saved
$cv->handle_order_status_changed( 5300, 'pending', 'processing', $stale );
check( $untouched( $stored ) && '' === $stale->get_meta( '_mobo_order_submit_status' ) && ! isset( q_rows()['5300'] ), 'stale object of a now-bought order: nothing written, nothing queued' );


echo "\n[8] 10.33.67-shaped orders\n";
$GLOBALS['opts']['mobo_core_mobo_order_submission_enabled'] = '1';
$legacy = static function ( $id, $created_ago, $submitted_ago, $extra = array() ) {
	$o = order_at( $id, $created_ago, array_merge( array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 770000000 + $id, '_mobo_order_submit_status' => 'success', '_mobo_order_submitted_at' => time() - $submitted_ago ), $extra ) );
	$GLOBALS['orders'][ $id ] = $o;
	return $o;
};
$v1 = $legacy( 6001, 7200, 7100 ); // processing order, bought 100 s after it was created
$cv->handle_order_status_changed( 6001, 'pending', 'processing', $v1 );
check( 'success' === $v1->get_meta( '_mobo_order_submit_status' ) && '' === $v1->get_meta( '_mobo_order_requires_review' ) && 0 === count( $v1->notes ) && 6001 === $v1->get_meta( '_mobo_order_bought_for' ), 'processing order bought by 10.33.67: proven by its purchase time, no review / note, binding written' );
$v2 = $legacy( 6002, 7200, 7000, array( '_mobo_revenue_ledger_v1' => array( 'orderId' => 6002 ) ) ); $v2->status = 'completed';
$cv->handle_payment_complete( 6002 );
check( '' === $v2->get_meta( '_mobo_order_requires_review' ) && 6002 === $v2->get_meta( '_mobo_order_bought_for' ), 'completed order (with its revenue record): proven, bound' );
$v3 = $legacy( 6003, 7200, 7000, array( '_mobo_order_submit_status' => 'blocked_quarantined', '_mobo_order_requires_review' => 'yes' ) );
$cv->handle_order_status_changed( 6003, 'pending', 'processing', $v3 );
check( 'success' === $v3->get_meta( '_mobo_order_submit_status' ) && '' === $v3->get_meta( '_mobo_order_requires_review' ), 'overwritten 10.33.67 order: restored to bought (the heal no longer refuses it)' );
$GLOBALS['orders'][5994] = order_at( 5994, 86400 * 31, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 770006004, '_mobo_order_submit_status' => 'success', '_mobo_revenue_ledger_v1' => array( 'orderId' => 5994 ) ) ); // its parent order, in this store (completed: own revenue record)
$v4 = $legacy( 6004, 600, 86400 * 30, array( '_mobo_revenue_ledger_v1' => array( 'orderId' => 6004 ) ) ); // renewal copy: meta of a purchase a month older than the copy; completed -> own revenue record
$cv->handle_order_status_changed( 6004, 'pending', 'processing', $v4 );
check( 'unproven' === $v4->get_meta( '_mobo_order_bought_unproven' ) && 'yes' === $v4->get_meta( '_mobo_order_requires_review' ) && ! isset( q_rows()['6004'] ) && 770006004 === $v4->get_meta( '_mobo_order_id' ) && '' === $v4->get_meta( '_mobo_order_bought_for' ), '10.33.67 renewal copy (purchase older than the order) that wrote its OWN revenue record: unproven (never "copied" while its own record names it), flagged, never self-bound, never cleared or bought' );
/* A false flag of the previous build is cleared once proven. */
$v5 = $legacy( 6005, 7200, 7000, array( '_mobo_order_bought_unproven' => 'copied', '_mobo_order_requires_review' => 'yes' ) );
$cv->handle_payment_complete( 6005 );
check( '' === $v5->get_meta( '_mobo_order_bought_unproven' ) && '' === $v5->get_meta( '_mobo_order_requires_review' ) && 6005 === $v5->get_meta( '_mobo_order_bought_for' ) && 1 === count( $v5->notes ) && false !== strpos( $v5->notes[0], 'پرچم بررسی خرید این سفارش برداشته شد' ) && false === strpos( $v5->notes[0], 'درست نبود' ), 'false "copied" flag of the previous build, proven by time (nothing else shares): cleared with a NEUTRAL note (never "the previous note was wrong")' );
/* Imports with new ids keep the creation date: never stripped. */
$imp = order_at( 6006, 86400 * 10, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 770006006, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 4242, '_mobo_order_submitted_at' => time() - 86400 * 10 + 300 ) );
$GLOBALS['orders'][6006] = $imp;
check( 770006006 === $imp->get_meta( '_mobo_order_id' ) && 4242 === $imp->get_meta( '_mobo_order_bought_for' ), 'import (new id, original creation date kept, binding to the old id): NOT stripped - never bought twice' );
$cv->handle_order_status_changed( 6006, 'pending', 'processing', $imp );
check( 'unproven' === $imp->get_meta( '_mobo_order_bought_unproven' ) && ! isset( q_rows()['6006'] ) && 770006006 === $imp->get_meta( '_mobo_order_id' ), '...flagged "unproven" (its bound order #4242 is not in this store), never stripped, never queued' );

echo "\n[8b] the walker\n";
$GLOBALS['orders'] = array(); $GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array();
$w1 = $legacy( 6101, 7200, 7000 );                                                     // proven, unbound
$GLOBALS['orders'][6090] = order_at( 6090, 86400 * 31, array( '_mobo_order_id' => 770006102, '_mobo_revenue_ledger_v1' => array( 'orderId' => 6090 ) ) );   // the copy's source, in this store, owning the purchase (own record)
$w2 = $legacy( 6102, 600, 86400 * 30 );                                                // copy
$w3 = $legacy( 6103, 7200, 7000, array( '_mobo_order_submit_status' => 'recovering' ) ); // overwritten (recovering)
$w4 = $legacy( 6104, 7200, 7000, array( '_mobo_order_submit_status' => 'not_mobo' ) );   // overwritten (not_mobo)
$n1 = order_at( 6105, 600 ); $GLOBALS['orders'][6105] = $n1;                            // never bought: not a candidate
$GLOBALS['heal_fail'] = true;
delete_option( $V::BOUGHT_HEAL_AT ); delete_option( $V::BOUGHT_HEAL_CURSOR ); delete_option( $V::BOUGHT_HEAL_DONE );
check( 0 === $cv->heal_bought_statuses() && false === get_option( $V::BOUGHT_HEAL_AT, false ) && '' === $w1->get_meta( '_mobo_order_bought_for' ), 'failed read: nothing changed, no throttle stamp, cursor unchanged' );
$GLOBALS['heal_fail'] = false;
$restored = $cv->heal_bought_statuses();
check( 2 === $restored && 'success' === $w3->get_meta( '_mobo_order_submit_status' ) && 'success' === $w4->get_meta( '_mobo_order_submit_status' ), 'restores every later-overwrite status (recovering, not_mobo included)' );
check( 6101 === $w1->get_meta( '_mobo_order_bought_for' ) && 'copied' === $w2->get_meta( '_mobo_order_bought_unproven' ) && 770006102 === $w2->get_meta( '_mobo_order_id' ) && '' === $n1->get_meta( '_mobo_order_bought_unproven' ), 'binding backfilled for proven orders; the copy flagged (not stripped); never-bought orders untouched' );
check( false !== strpos( $GLOBALS['wpdb']->walker_sql, 'm.post_id > %d ORDER BY m.post_id ASC LIMIT %d' ) && false !== strpos( $GLOBALS['wpdb']->walker_sql, "p.post_type = 'shop_order'" ), 'query: submitted SHOP ORDERS by id > cursor (no OFFSET), no status filter that could starve' );
check( false !== get_option( $V::BOUGHT_HEAL_DONE, false ) && false === get_option( $V::BOUGHT_HEAL_CURSOR, false ), 'one full pass: done (it stops)' );

echo "\n[8c] no clear action: a copy stays flagged and is never re-bought\n";
$GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array();
$cv->handle_order_status_changed( 6102, 'pending', 'processing', $w2 );
check( ! method_exists( $V, 'clear_copied_purchase' ) && 'copied' === $w2->get_meta( '_mobo_order_bought_unproven' ) && 770006102 === $w2->get_meta( '_mobo_order_id' ) && ! isset( q_rows()['6102'] ), 'the copy keeps its purchase meta and flag; nothing queues it (no automatic or manual re-buy path)' );
check( false === strpos( $src_hooks, 'پاک کردن اطلاعات خرید کپی‌شده' ) && false === strpos( $src_hooks, "admin_post_mobo_core_clear_copied_purchase" ), 'no button / route / note text for clearing remains' );

echo "\n[9] env-matrix-b rules (306b601 live cases)\n";
$GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array();
$P_ = new ReflectionMethod( $V, 'bought_proof' ); $P_->setAccessible( true );
/* (a) late copy: created AFTER the original (#1541) was bought; carries the source's submitted_at AND bought_for = 1541. */
$GLOBALS['orders'][1541] = order_at( 1541, 86400 * 5, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880001541, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 1541 ) );
$late = order_at( 7001, 600, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880001541, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 1541, '_mobo_order_submitted_at' => time() + 120 ) );
$GLOBALS['orders'][7001] = $late;
check( 'copied' === $P_->invoke( $cv, $late ), 'late copy with bought_for = another order: copied - submitted_at (even after this order\'s creation) never overrides the binding' );
$cv->handle_order_status_changed( 7001, 'pending', 'processing', $late );
check( 'copied' === $late->get_meta( '_mobo_order_bought_unproven' ) && ! isset( q_rows()['7001'] ) && empty( $GLOBALS['http_calls'] ), '...flagged, never bought automatically' );
/* (b) 10.33.67 processing order: no bought_for, submitted_at after its creation -> proven. */
$p67 = order_at( 7002, 7200, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880007002, '_mobo_order_submit_status' => 'success', '_mobo_order_submitted_at' => time() - 7000 ) );
$GLOBALS['orders'][7002] = $p67;
check( 'proven' === $P_->invoke( $cv, $p67 ) && 7002 === $p67->get_meta( '_mobo_order_bought_for' ), '10.33.67 processing order (no bought_for, submitted_at >= created - 60 s): proven, binding written' );
/* (c) 10.33.67 renewal copy: no bought_for, submitted_at before its creation -> copied. */
$GLOBALS['orders'][6993] = order_at( 6993, 86400 * 31, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880007000, '_mobo_order_submit_status' => 'success', '_mobo_revenue_ledger_v1' => array( 'orderId' => 6993 ) ) );
$r67 = order_at( 7003, 600, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880007000, '_mobo_order_submit_status' => 'success', '_mobo_order_submitted_at' => time() - 86400 * 30 ) );
$GLOBALS['orders'][7003] = $r67;
check( 'copied' === $P_->invoke( $cv, $r67 ), '10.33.67 renewal copy (no bought_for, submitted_at < created - 60 s): copied' );
$cv->handle_order_status_changed( 7003, 'pending', 'processing', $r67 );
check( 'copied' === $r67->get_meta( '_mobo_order_bought_unproven' ) && ! isset( q_rows()['7003'] ), '...flagged, never bought automatically' );
$t0 = time() - 86400;
check( 'original' === $V::purchase_time_verdict_with( $t0, $t0 + 60 ) && 'copy' === $V::purchase_time_verdict_with( $t0, $t0 + 61 ) && 'unknown' === $V::purchase_time_verdict_with( 0, $t0 + 61 ), 'the 60 s tolerance boundary' );
/* (d) import with a new id: submitted_at < date_created (import time), created_via import, binding to the old id. */
$imp2 = order_at( 7004, 600, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880000999, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 999, '_mobo_order_submitted_at' => time() - 86400 * 90 ) );
$imp2->created_via = 'import';
$GLOBALS['orders'][7004] = $imp2;
check( 880000999 === $imp2->get_meta( '_mobo_order_id' ) && 999 === $imp2->get_meta( '_mobo_order_bought_for' ) && 0 === count( $imp2->notes ), 'import with a new id (created_via import): purchase meta kept' );
$cv->handle_order_status_changed( 7004, 'pending', 'processing', $imp2 );
check( 'unproven' === $imp2->get_meta( '_mobo_order_bought_unproven' ) && 'yes' === $imp2->get_meta( '_mobo_order_requires_review' ) && ! isset( q_rows()['7004'] ), '...only flagged "unproven" for review, never bought automatically (never bought twice)' );
/* the same shape NOT from an import, created after the purchase: a real copy - flagged, never stripped automatically */
$GLOBALS['orders'][999] = order_at( 999, 86400 * 91, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880000999, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 999 ) );
$cp = order_at( 7005, 600, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 880000999, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 999, '_mobo_order_submitted_at' => time() - 86400 * 90 ) );
$GLOBALS['orders'][7005] = $cp;
$cv->handle_order_status_changed( 7005, 'pending', 'processing', $cp );
check( 880000999 === $cp->get_meta( '_mobo_order_id' ) && 'copied' === $cp->get_meta( '_mobo_order_bought_unproven' ) && ! isset( q_rows()['7005'] ), '(control) the same shape from a duplication plugin: copied, flagged, never stripped automatically' );


echo "\n[10] review of 558d04a: positive local proof (probe scenarios)\n";
$GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array();
/* P1: store migration import, new id, date kept, created_via 'checkout', bound to the OLD store's id (not here). */
$mig = order_at( 8001, 86400 * 10, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 990001, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 123, '_mobo_order_submitted_at' => time() - 86400 * 10 + 200 ) );
$GLOBALS['orders'][8001] = $mig;
check( 'unproven' === $P_->invoke( $cv, $mig ) && 990001 === $mig->get_meta( '_mobo_order_id' ), 'P1 import bound to a non-local id: unproven, NOT stripped' );
$cv->handle_order_status_changed( 8001, 'pending', 'processing', $mig );
check( ! isset( q_rows()['8001'] ) && 990001 === $mig->get_meta( '_mobo_order_id' ), 'P1 ...never queued (no double purchase)' );
$note = implode( ' ', $mig->notes );
check( false !== strpos( $note, 'داده‌ی خرید این سفارش (سفارش موبو 990001) از داده‌های این فروشگاه ثابت نمی‌شود و خودکار خریده نمی‌شود' ) && false === strpos( $note, '#123' ) && false === strpos( $note, 'خریده نشده است' ), 'P1 ...the note never names the old store\'s order #123 and never says "this was not bought"' );
/* P2: REST import, dates reset to the import time, created_via 'rest-api', bound to the old id. */
$mig2 = order_at( 8002, 30, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 990002, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 124, '_mobo_order_submitted_at' => time() - 86400 * 40 ) );
$mig2->created_via = 'rest-api'; $GLOBALS['orders'][8002] = $mig2;
$cv->handle_order_status_changed( 8002, 'pending', 'processing', $mig2 );
check( 990002 === $mig2->get_meta( '_mobo_order_id' ) && ! isset( q_rows()['8002'] ) && 'unproven' === $mig2->get_meta( '_mobo_order_bought_unproven' ), 'P2 REST import with reset dates: NOT stripped, never queued, flagged unproven' );
/* P3: a duplicate made 30 s after the purchase of an UNBOUND 10.33.67 order that is in this store. */
$orig = order_at( 8030, 120, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 990003, '_mobo_order_submit_status' => 'success', '_mobo_order_submitted_at' => time() - 60 ) ); $GLOBALS['orders'][8030] = $orig;
$dupw = order_at( 8031, 30, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 990003, '_mobo_order_submit_status' => 'success', '_mobo_order_submitted_at' => time() - 60 ) ); $GLOBALS['orders'][8031] = $dupw;
check( 'unproven' === $P_->invoke( $cv, $dupw ) && '' === $dupw->get_meta( '_mobo_order_bought_for' ), 'P3 duplicate within 60 s: NOT self-bound (another order carries the same Mobo order)' );
check( 'unproven' === $P_->invoke( $cv, $orig ) && '' === $orig->get_meta( '_mobo_order_bought_for' ), 'P3 ...nor the original on time evidence while the Mobo order is shared (the administrator decides)' );
/* P4: genuine 10.33.67 order whose date_created reads 3.5 h later (GMT stored local) and no other order with its Mobo order. */
$tz = order_at( 8004, 3600, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 990004, '_mobo_order_submit_status' => 'success', '_mobo_order_submitted_at' => time() - 3600 - 12600 + 100 ) ); $GLOBALS['orders'][8004] = $tz;
check( 'unproven' === $P_->invoke( $cv, $tz ) && 990004 === $tz->get_meta( '_mobo_order_id' ), 'P4 time-anomaly 10.33.67 order: unproven (no local source)' );
/* P5: non-Unix / future submitted_at is no evidence. */
check( 'unknown' === $V::purchase_time_verdict_with( '2024-05-01 10:00:00', time() - 86400 * 100 ) && 'unknown' === $V::purchase_time_verdict_with( 2024, time() ) && 'unknown' === $V::purchase_time_verdict_with( time() + 86400 * 3, time() ), 'P5 a string / non-Unix / far-future submitted_at reads as unknown (not a copy)' );
/* A local late copy: copied (note text), never re-bought by the plugin. */
$GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array();
$GLOBALS['orders'][8100] = order_at( 8100, 86400 * 3, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 990100, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 8100 ) );
$lc = order_at( 8101, 600, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 990100, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 8100, '_mobo_order_submitted_at' => time() - 86400 * 3 ) ); $GLOBALS['orders'][8101] = $lc;
check( 'copied' === $P_->invoke( $cv, $lc ), 'local late copy (bound to #8100 in this store, same Mobo order, created earlier): copied' );
$cv->handle_order_status_changed( 8101, 'pending', 'processing', $lc );
check( false !== strpos( implode( ' ', $lc->notes ), '#8100' ) && ! isset( q_rows()['8101'] ), '...flagged with the local source #8100 in the note, not queued' );
$cv->handle_payment_complete( 8101 );
check( array() === q_rows() && 990100 === $lc->get_meta( '_mobo_order_id' ), '...never queued by any hook, purchase meta kept (the administrator places a new order in the Mobo panel if it is really separate)' );
/* The walker: one bad order is skipped, cancelled copies are not flagged, done after the pass. */
$GLOBALS['orders'] = array(); delete_option( $V::BOUGHT_HEAL_DONE ); delete_option( $V::BOUGHT_HEAL_AT ); delete_option( $V::BOUGHT_HEAL_CURSOR );
$GLOBALS['orders'][9000] = order_at( 9000, 86400 * 9, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 990900, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 9000 ) );
$bad = $legacy( 9001, 7200, 7000 ); $GLOBALS['throw_on'][9001] = true;
$cc  = order_at( 9002, 600, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 990900, '_mobo_order_submit_status' => 'success', '_mobo_order_bought_for' => 9000 ) ); $cc->status = 'cancelled'; $GLOBALS['orders'][9002] = $cc;
$ok3 = $legacy( 9003, 7200, 7000 );
$cv->heal_bought_statuses();
unset( $GLOBALS['throw_on'][9001] );
check( 9003 === $ok3->get_meta( '_mobo_order_bought_for' ) && false !== get_option( $V::BOUGHT_HEAL_DONE, false ), 'walker: an order that throws is skipped and the cursor moves past it (the rest is processed, the pass completes)' );
check( '' === $cc->get_meta( '_mobo_order_bought_unproven' ), 'walker: a cancelled copy is not flagged' );
/* Told once, atomically: a busy lock skips; two calls give one note. */
$tw = order_at( 9100, 600, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 991000, '_mobo_order_submit_status' => 'success' ) ); $GLOBALS['orders'][9100] = $tw;
$GLOBALS['locked'] = true;
call( $cv, 'flag_unproven_bought', $tw, 'unproven', 'test' );
check( '' === $tw->get_meta( '_mobo_order_bought_unproven' ) && 0 === count( $tw->notes ), 'flag under a busy lock: skipped (a concurrent request owns it)' );
$GLOBALS['locked'] = false;
call( $cv, 'flag_unproven_bought', $tw, 'unproven', 'test' );
call( $cv, 'flag_unproven_bought', $tw, 'unproven', 'test' );
check( 'unproven' === $tw->get_meta( '_mobo_order_bought_unproven' ) && 1 === count( $tw->notes ), 'two flags: one note (checked under the lock on a fresh read)' );
$bf = file_get_contents( $inc . 'class-mobo-core-storage-backfill.php' );
check( false !== strpos( $bf, "WHERE connection_id = %d AND parent_remote_guid = %s AND object_type = %s LIMIT 5000', null !== self::\$scope_override ? self::\$scope_override : self::connection_id()" ), 'item 9: the family lookup of a pruned list uses that list\'s Connection (0 included)' );


echo "\n[11] review of de362ef (probe4)\n";
$GLOBALS['opts']['mobo_core_mobo_order_submission_enabled'] = '1';
$q4 = static function () { $GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array(); };
$mk = static function ( $id, $created_ago, $meta, $via = 'checkout', $status = 'processing' ) { $o = order_at( $id, $created_ago, $meta ); $o->created_via = $via; $o->status = $status; $GLOBALS['orders'][ $id ] = $o; return $o; };
$fire = static function ( $o ) use ( $cv ) { $cv->handle_order_status_changed( $o->get_id(), 'pending', 'processing', $o ); $cv->handle_payment_complete( $o->get_id() ); };
$kept = static function ( $o ) { return 'yes' === $o->get_meta( '_mobo_order_submitted' ); };
$clr = static function ( $o ) { return method_exists( 'Mobo_Core_Checkout_Validator', 'clear_copied_purchase' ); }; // removed: never clearable
$pf  = static function ( $o ) use ( $P_, $cv ) { return $P_->invoke( $cv, $o ); };
$qd  = static function ( $id ) { return isset( q_rows()[ (string) $id ] ); };
$S = array( '_mobo_order_submitted' => 'yes', '_mobo_order_submit_status' => 'success' );
/* S2b: a 10.33.67 order REST-imported twice (dates reset) - the second shares the Mobo order with the first. */
$q4();
$i1 = $mk( 120, 40, $S + array( '_mobo_order_id' => 5003, '_mobo_order_submitted_at' => time() - 86400 * 40 ), 'rest-api' ); $fire( $i1 );
$i2 = $mk( 121, 20, $S + array( '_mobo_order_id' => 5003, '_mobo_order_submitted_at' => time() - 86400 * 40 ), 'rest-api' ); $fire( $i2 );
check( $kept( $i1 ) && $kept( $i2 ) && ! $qd( 120 ) && ! $qd( 121 ) && 'unproven' === $pf( $i2 ) && 'unproven' === $pf( $i1 ) && ! $clr( $i2 ), 'S2b repeated REST import: nothing stripped or bought again; both unproven (the first owns nothing provable), no clear' );
/* S4: duplicate within 60 s of an unbound order: both unproven, neither clearable, nothing bought. */
$q4();
$a4 = $mk( 140, 100, $S + array( '_mobo_order_id' => 5005, '_mobo_order_submitted_at' => time() - 60 ) );
$b4 = $mk( 141, 30, $S + array( '_mobo_order_id' => 5005, '_mobo_order_submitted_at' => time() - 60 ) ); $fire( $b4 );
check( 'unproven' === $pf( $b4 ) && 'unproven' === $pf( $a4 ) && '' === $b4->get_meta( '_mobo_order_bought_for' ) && ! $clr( $b4 ) && ! $qd( 141 ), 'S4 duplicate within 60 s: neither self-bound, no clear, nothing bought' );
/* S5: local late copy (meta copied after creation): copied, cleared once, then its own purchase makes it proven. */
$q4();
$src5 = $mk( 150, 86400 * 3, $S + array( '_mobo_order_id' => 5006, '_mobo_order_bought_for' => 150, '_mobo_order_submitted_at' => time() - 86400 * 3 + 50 ) );
$c5 = $mk( 151, 600, array() ); $c5->meta = array_merge( $c5->meta, $src5->meta ); $fire( $c5 );
check( 'copied' === $pf( $c5 ) && 'copied' === $c5->get_meta( '_mobo_order_bought_unproven' ) && ! $qd( 151 ), 'S5 local late copy: copied, flagged, not bought automatically' );
check( ! $clr( $c5 ) && array() === q_rows() && $kept( $c5 ), 'S5 ...no clear action: purchase meta kept, nothing queued' );
$c5->meta = array_merge( $c5->meta, $S + array( '_mobo_order_id' => 5106, '_mobo_order_bought_for' => 151, '_mobo_order_submitted_at' => time() ) );
$q4(); $fire( $c5 );
check( 'proven' === $pf( $c5 ) && ! $clr( $c5 ) && ! $qd( 151 ) && 'proven' === $pf( $src5 ) && ! $clr( $src5 ), 'S5 ...after its own purchase: proven, never clearable / re-queued; the source stays proven' );
/* S6a: early copy of a current-build order (bound to the source, within 60 s), meta present at creation. */
$q4();
$s6 = $mk( 160, 200, $S + array( '_mobo_order_id' => 5007, '_mobo_order_bought_for' => 160, '_mobo_order_submitted_at' => time() - 100 ) );
$e6 = $mk( 161, 60, $s6->meta ); $fire( $e6 );
check( $kept( $e6 ) && 'copied' === $e6->get_meta( '_mobo_order_bought_unproven' ) && ! $qd( 161 ), 'S6a early copy: NOT stripped automatically, flagged copied, not bought' );
check( ! $clr( $e6 ) && array() === q_rows(), 'S6a ...never re-bought by the plugin (no clear action)' );
/* S6b: early copy of an UNBOUND 10.33.67 order within 60 s: unproven, not clearable. */
$q4();
$s6b = $mk( 162, 200, $S + array( '_mobo_order_id' => 5008, '_mobo_order_submitted_at' => time() - 100 ) );
$e6b = $mk( 163, 60, $s6b->meta ); $fire( $e6b );
check( 'unproven' === $pf( $e6b ) && $kept( $e6b ) && ! $clr( $e6b ) && ! $qd( 163 ), 'S6b early copy of an unbound order: unproven, no clear, not bought' );
/* S6c/d: 10.33.67 renewal (parent local) with the meta present / copied after creation. */
$q4();
$par = $mk( 164, 86400 * 31, $S + array( '_mobo_order_id' => 5009, '_mobo_order_submitted_at' => time() - 86400 * 31 + 30, '_mobo_revenue_ledger_v1' => array( 'orderId' => 164 ) ), 'checkout', 'completed' );
$ren6 = $mk( 165, 30, $par->meta, 'subscription' ); $fire( $ren6 );
check( $kept( $ren6 ) && 'copied' === $pf( $ren6 ) && ! $qd( 165 ), 'S6c legacy renewal with the parent\'s meta: copied, not stripped, not bought automatically' );
check( 'unproven' === $pf( $par ) && '' === $par->get_meta( '_mobo_order_bought_for' ), 'S6c ...the parent is NOT self-bound while the renewal shares its Mobo order (an own revenue record never proves a shared Mobo order)' );
$ren7 = $mk( 166, 30, array(), 'subscription' ); $ren7->meta = $par->meta; unset( $ren7->meta['_mobo_order_bought_for'] ); $fire( $ren7 );
check( 'copied' === $pf( $ren7 ) && ! $clr( $ren7 ) && ! $qd( 166 ), 'S6d renewal with meta copied after creation: copied, flagged, never re-bought by the plugin' );
/* S7: genuine orders are never clearable. */
$q4();
$g1 = $mk( 170, 600, $S + array( '_mobo_order_id' => 5010, '_mobo_order_bought_for' => 170, '_mobo_order_submitted_at' => time() - 500 ) );
$g2 = $mk( 171, 7200, $S + array( '_mobo_order_id' => 5011, '_mobo_order_submitted_at' => time() - 7000 ) );
$g3 = $mk( 172, 7200, $S + array( '_mobo_order_id' => 5012, '_mobo_revenue_ledger_v1' => array( 'orderId' => 172 ) ), 'checkout', 'completed' );
$g4 = $mk( 173, 7200, $S + array( '_mobo_order_id' => 5013 ) );
foreach ( array( $g1, $g2, $g3, $g4 ) as $g ) { $fire( $g ); }
check( array( 'proven', 'proven', 'proven', 'unproven' ) === array( $pf( $g1 ), $pf( $g2 ), $pf( $g3 ), $pf( $g4 ) ) && ! $clr( $g1 ) && ! $clr( $g2 ) && ! $clr( $g3 ) && ! $clr( $g4 ) && array() === q_rows(), 'S7 genuine orders: proven (or unproven without evidence), never clearable, nothing queued' );
/* S7b: genuine 10.33.67 order whose date was edited LATER, with a local copy created in between. */
$q4();
$ga = $mk( 180, 86400 * 60, $S + array( '_mobo_order_id' => 5020, '_mobo_order_submitted_at' => time() - 86400 * 60 + 100 ), 'checkout', 'completed' );
$gc = $mk( 190, 86400 * 30, $ga->meta, 'subscription', 'completed' );
$ga->created = time() - 86400 * 5; $ga->status = 'processing'; $fire( $ga );
check( 'copied' !== $pf( $ga ) && ! $clr( $ga ) && ! $qd( 180 ) && false === strpos( implode( ' ', $ga->notes ), 'کپی شده' ), 'S7b genuine order with an edited date: NEVER "copied" (its copy #190 has a higher id), never called a copy, never bought again' );
/* S8: split-order plugin child carrying the parent's meta and binding: flagged copied with the split warning, never stripped / bought automatically. */
$q4();
$sp = $mk( 200, 86400, $S + array( '_mobo_order_id' => 5030, '_mobo_order_bought_for' => 200, '_mobo_order_submitted_at' => time() - 86400 + 60 ) );
$ch = $mk( 201, 60, $sp->meta, 'admin' ); $fire( $ch );
check( $kept( $ch ) && ! $qd( 201 ) && false !== strpos( implode( ' ', $ch->notes ), 'با سفارش #200 یکی است و به نظر می‌رسد این سفارش کپی #200 است' ), 'S8 split child: never stripped or bought; the note says it looks like a copy of #200' );
/* S9: meta copied onto an OLDER order: neither self-binds. */
$q4();
$old9 = $mk( 210, 7200, array() );
$gen9 = $mk( 211, 3600, $S + array( '_mobo_order_id' => 5040, '_mobo_order_submitted_at' => time() - 3500 ) );
$old9->meta = $gen9->meta; $fire( $old9 ); $fire( $gen9 );
check( 'unproven' === $pf( $old9 ) && '' === $old9->get_meta( '_mobo_order_bought_for' ) && 'unproven' === $pf( $gen9 ), 'S9 meta copied onto an older order: neither self-bound (shared Mobo order -> unproven)' );
/* S10: a false flag left while the lock was busy at binding time is cleared by the next proof. */
$q4();
$ff = $mk( 220, 7200, $S + array( '_mobo_order_id' => 5050, '_mobo_order_submitted_at' => time() - 7000, '_mobo_order_bought_unproven' => 'copied', '_mobo_order_requires_review' => 'yes' ) );
$GLOBALS['locked'] = true; $p1 = $pf( $ff ); $GLOBALS['locked'] = false;
check( 'proven' === $p1 && 220 === $ff->get_meta( '_mobo_order_bought_for' ) && 'copied' === $ff->get_meta( '_mobo_order_bought_unproven' ), 'S10 (setup) lock busy at binding time: bound, flag still there' );
$fire( $ff );
check( '' === $ff->get_meta( '_mobo_order_bought_unproven' ) && '' === $ff->get_meta( '_mobo_order_requires_review' ), 'S10 ...the next proof (self-bound branch) clears the false flag and the review' );
/* Stale "copied" flag of an earlier build whose proof is now unproven: reclassified with a correcting note. */
$st = $mk( 225, 3600, $S + array( '_mobo_order_id' => 5055, '_mobo_order_bought_for' => 4444, '_mobo_order_bought_unproven' => 'copied', '_mobo_order_requires_review' => 'yes' ) );
$fire( $st );
check( 'unproven' === $st->get_meta( '_mobo_order_bought_unproven' ) && 1 === count( $st->notes ) && false !== strpos( $st->notes[0], 'اصلاح یادداشت قبلی: داده‌ی خرید این سفارش (سفارش موبو 5055) از داده‌های این فروشگاه ثابت نمی‌شود' ) && ! $clr( $st ), 'stale "copied" flag (bound order not in this store): reclassified unproven, correcting note' );
/* S11: a lookup failure is no evidence: nothing stripped, flagged or cleared. */
$q4();
$s11 = $mk( 230, 86400 * 31, $S + array( '_mobo_order_id' => 5060, '_mobo_order_submitted_at' => time() - 86400 * 31 + 30 ) );
$c11 = $mk( 231, 30, $s11->meta );
$GLOBALS['heal_fail'] = true; $fire( $c11 ); $r11 = $clr( $c11 ); $GLOBALS['heal_fail'] = false;
check( $kept( $c11 ) && '' === $c11->get_meta( '_mobo_order_bought_unproven' ) && ! $r11 && ! $qd( 231 ), 'S11 lookup failure: nothing stripped, flagged or cleared, nothing bought' );


echo "\n[12] review of 810e964 (probe5)\n";
$D6 = 86400;
/* H: genuine unbound order G; a merge plugin copied its meta onto an OLDER order L; the admin edits G's date later. */
$q4();
$oldH = $mk( 1070, 10 * $D6, array() );
$genH = $mk( 1071, 5 * $D6, $S + array( '_mobo_order_id' => 9170, '_mobo_order_submitted_at' => time() - 5 * $D6 + 40 ) );
$oldH->meta = $genH->meta; $fire( $oldH ); $fire( $genH );
$genH->created = time() - 2 * $D6;
check( 'copied' !== $pf( $genH ) && ! $clr( $genH ) && ! $qd( 1071 ), 'H genuine order + its meta on an older order + an edited date: never "copied" (the older order owns nothing provable), no clear, never bought again' );
check( 'unproven' === $pf( $oldH ) && ! $clr( $oldH ) && ! $qd( 1070 ), 'H ...the older carrier is unproven too, not clearable' );
/* H2: the same, and G's OWN revenue record names G. */
$q4();
$oldH2 = $mk( 1072, 10 * $D6, array() );
$genH2 = $mk( 1073, 5 * $D6, $S + array( '_mobo_order_id' => 9172, '_mobo_order_submitted_at' => time() - 5 * $D6 + 40, '_mobo_revenue_ledger_v1' => array( 'orderId' => 1073 ) ) );
$oldH2->meta = $genH2->meta;
$genH2->created = time() - 2 * $D6;
$cv->handle_order_status_changed( 1073, 'pending', 'processing', $genH2 );
check( 'copied' !== $pf( $genH2 ) && ! $clr( $genH2 ) && ! $qd( 1073 ) && false === strpos( implode( ' ', $genH2->notes ), 'کپی شده است' ), 'H2 genuine order whose own revenue record names it: never "copied" (no copy note), no clear, never bought again' );
check( 'unproven' === $pf( $oldH2 ) && ! $clr( $oldH2 ), 'H2 ...the older carrier (its record names the genuine order) is never a source and not clearable' );
/* H3: own record + shared id + time evidence "original": bound as proven (item 3). */
$q4();
$genH3 = $mk( 1075, 5 * $D6, $S + array( '_mobo_order_id' => 9175, '_mobo_order_submitted_at' => time() - 5 * $D6 + 40, '_mobo_revenue_ledger_v1' => array( 'orderId' => 1075 ) ) );
$cpyH3 = $mk( 1076, 1 * $D6, $genH3->meta ); // a copy carrying the genuine order's record
check( 'unproven' === $pf( $genH3 ) && '' === $genH3->get_meta( '_mobo_order_bought_for' ), 'H3 own revenue record + shared Mobo order: NOT self-bound (only the purchase binding / ledger prove a shared Mobo order)' );
check( 'copied' === $pf( $cpyH3 ) && '' === $cpyH3->get_meta( '_mobo_order_bought_for' ), 'H3 ...the copy (carrying the source\'s record) never passes: copied' );
/* I: timezone-skewed genuine 10.33.67 order + an OLDER order carrying the same Mobo id. */
$q4();
$oldI = $mk( 1080, 10 * $D6, array() );
$tzI  = $mk( 1081, 3600, $S + array( '_mobo_order_id' => 9180, '_mobo_order_submitted_at' => time() - 3600 - 12600 + 100 ) );
$oldI->meta = $tzI->meta;
check( 'copied' !== $pf( $tzI ) && ! $clr( $tzI ) && ! $qd( 1081 ), 'I timezone-skewed genuine order with an older carrier: never "copied", no clear, never bought again' );
check( 'mobo_core_bought_status_scan_done_v5' === $V::BOUGHT_HEAL_DONE, 'the scan option is v5 (test stores that ran a v4 build re-scan once)' );


echo "\n[13] review of 4b6e659: no clear action; own record never proves a shared Mobo order; revenue ledger\n";
$q4();
/* A genuine order G and a COMPLETED copy L that an earlier build gave its own revenue record. */
$G = $mk( 1100, 5 * $D6, $S + array( '_mobo_order_id' => 9200, '_mobo_order_bought_for' => 1100, '_mobo_order_submitted_at' => time() - 5 * $D6 + 30 ) );
$L = $mk( 1101, 2 * $D6, $S + array( '_mobo_order_id' => 9200, '_mobo_order_submitted_at' => time() - 5 * $D6 + 30, '_mobo_revenue_ledger_v1' => array( 'orderId' => 1101 ) ), 'checkout', 'completed' );
$fire( $L );
check( 'proven' === $pf( $G ) && 'proven' !== $pf( $L ) && '' === $L->get_meta( '_mobo_order_bought_for' ) && '' !== $L->get_meta( '_mobo_order_bought_unproven' ) && ! $qd( 1101 ), 'a completed copy with its own (false) revenue record stays flagged, never self-bound, never bought; the genuine bound order stays proven' );
check( false === strpos( implode( ' ', $L->notes ), 'درست نبود' ), '...no "cleared / earlier note was wrong" note on it' );
/* The same shape without a time anomaly: own record + shared id + no time evidence -> unproven. */
$L2 = $mk( 1103, 2 * $D6, $S + array( '_mobo_order_id' => 9200, '_mobo_revenue_ledger_v1' => array( 'orderId' => 1103 ) ), 'checkout', 'completed' );
check( 'unproven' === $pf( $L2 ) && '' === $L2->get_meta( '_mobo_order_bought_for' ), 'own record + shared Mobo order + no time evidence: unproven' );
/* An own record alone proves the purchase when no other order shares the Mobo order. */
$U = $mk( 1104, 2 * $D6, $S + array( '_mobo_order_id' => 9201, '_mobo_revenue_ledger_v1' => array( 'orderId' => 1104 ) ), 'checkout', 'completed' );
check( 'proven' === $pf( $U ) && 1104 === $U->get_meta( '_mobo_order_bought_for' ), 'own record, Mobo order not shared: proven and bound' );
/* Revenue ledger: records only proven purchases. */
check( true === $V::purchase_proven( $G ) && false === $V::purchase_proven( $L2 ) && false === $V::purchase_proven( null ), 'purchase_proven(): genuine order yes, completed copy no, fail closed' );
$rl = file_get_contents( $inc . 'class-mobo-core-revenue-ledger.php' );
$gate = strpos( $rl, 'Mobo_Core_Checkout_Validator::purchase_proven( $order )' );
$write = strpos( $rl, '$order->update_meta_data( self::META_LEDGER_RECORD, $record );' );
check( false !== $gate && false !== $write && $gate < $write && false !== strpos( $rl, "'mobo_core_revenue_purchase_unproven'" ), 'record_order_if_eligible(): the revenue record is written only after purchase_proven() (no new false "own" records)' );
/* A WooCommerce Subscriptions renewal is bought once. */
$q4();
$wcsP = $mk( 1110, 30 * $D6, $S + array( '_mobo_order_id' => 9210, '_mobo_order_bought_for' => 1110 ), 'checkout', 'completed' );
$rrows = $cv->strip_copied_purchase_meta_rows( array( array( 'meta_key' => '_mobo_order_submitted', 'meta_value' => 'yes' ), array( 'meta_key' => '_mobo_order_id', 'meta_value' => '9210' ), array( 'meta_key' => '_mobo_order_bought_for', 'meta_value' => '1110' ), array( 'meta_key' => '_billing_phone', 'meta_value' => 'x' ) ) );
$wcsR = $mk( 1111, 30, array(), 'subscription' ); foreach ( $rrows as $r ) { $wcsR->meta[ $r['meta_key'] ] = $r['meta_value']; }
$fire( $wcsR ); $fire( $wcsR );
check( 1 === count( q_rows() ) && $qd( 1111 ) && '' === $wcsR->get_meta( '_mobo_order_bought_unproven' ), 'WCS renewal (filters drop the purchase meta): bought normally, queued exactly once' );


echo "\n[14] review of 4c73489 (probe7)\n";
$GLOBALS['money_ok'] = true;
$scan7 = static function () use ( $cv, $V ) { delete_option( $V::BOUGHT_HEAL_DONE ); delete_option( $V::BOUGHT_HEAL_AT ); delete_option( $V::BOUGHT_HEAL_CURSOR ); return $cv->heal_bought_statuses( true ); };
$RL = new Mobo_Core_Revenue_Ledger();
$gate7 = static function ( $o ) use ( $RL ) {
	$o->status = 'completed';
	try { $r = $RL->record_order_if_eligible( $o ); } catch ( Throwable $e ) { return 'PAST_GATE'; }
	if ( is_wp_error( $r ) ) { return 'mobo_core_revenue_purchase_unproven' === $r->get_error_code() ? 'BLOCKED' : 'PAST_GATE'; }
	return 'RECORDED';
};
/* (1) scan only, no hooks after the update: a 10.33.67-era pair (unbound genuine + copy) - both flagged. */
$GLOBALS['orders'] = array(); $q4();
$pg = $mk( 1200, 30 * $D6, $S + array( '_mobo_order_id' => 9300, '_mobo_order_submitted_at' => time() - 30 * $D6 + 30 ) );
$pc = $mk( 1201, 3 * $D6, $pg->meta, 'admin' );
$scan7();
check( 'unproven' === $pg->get_meta( '_mobo_order_bought_unproven' ) && '' !== $pc->get_meta( '_mobo_order_bought_unproven' ) && 'yes' === $pg->get_meta( '_mobo_order_requires_review' ) && 'yes' === $pc->get_meta( '_mobo_order_requires_review' ) && ! $qd( 1200 ) && ! $qd( 1201 ), '(1) scan only: BOTH orders of a shared Mobo order are flagged (no silent "success"), nothing bought' );
/* (3) notes: Mobo id in every variant; copy / original wording; a bound order named only if it carries the same Mobo order. */
check( false !== strpos( implode( ' ', $pg->notes ), 'سفارش موبو 9300' ) && false !== strpos( implode( ' ', $pc->notes ), 'سفارش موبو 9300' ), '(3) both notes name Mobo order 9300' );
check( false !== strpos( implode( ' ', $pg->notes ), 'معلوم نیست کدام‌یک سفارش اصلی است' ) && false !== strpos( implode( ' ', $pc->notes ), 'به نظر می‌رسد این سفارش کپی #1200 است' ), '(3) the likely copy gets the copy wording; an unbound original that owns nothing provable gets the "unclear" wording' );
$GLOBALS['orders'][124] = order_at( 124, 90 * $D6, array() ); // a local order #124 with NO Mobo purchase
$im = $mk( 1210, 30, $S + array( '_mobo_order_id' => 9310, '_mobo_order_bought_for' => 124, '_mobo_order_submitted_at' => time() - 40 * $D6 ), 'rest-api' );
$fire( $im );
check( false === strpos( implode( ' ', $im->notes ), '#124' ) && false !== strpos( implode( ' ', $im->notes ), 'سفارش موبو 9310' ), '(3) an import bound to old id 124: the unrelated local #124 (no same Mobo order) is never named' );
/* (6) a trashed source still shares the Mobo order: the copy is not silently proven. */
$GLOBALS['orders'] = array(); $q4();
$tsrc = $mk( 1220, 30 * $D6, $S + array( '_mobo_order_id' => 9320 ), 'checkout', 'trash' );
$tcpy = $mk( 1221, 3 * $D6, $S + array( '_mobo_order_id' => 9320, '_mobo_revenue_ledger_v1' => array( 'orderId' => 1221 ) ), 'admin', 'completed' );
$fire( $tcpy );
check( 'proven' !== $pf( $tcpy ) && '' === $tcpy->get_meta( '_mobo_order_bought_for' ) && '' !== $tcpy->get_meta( '_mobo_order_bought_unproven' ), '(6) completed copy with an own record, source TRASHED: not proven, flagged' );
/* (5) own record + time skew + nobody shares: proven and bound (site timezone +3:30). */
$GLOBALS['opts']['gmt_offset'] = 3.5;
$sk = $mk( 1230, 3600, $S + array( '_mobo_order_id' => 9330, '_mobo_order_submitted_at' => time() - 3600 - 12600 + 100, '_mobo_revenue_ledger_v1' => array( 'orderId' => 1230 ) ), 'checkout', 'completed' );
check( 'proven' === $pf( $sk ) && 1230 === $sk->get_meta( '_mobo_order_bought_for' ), '(5) time-skewed genuine order with its own record, nobody shares: proven and bound' );
/* (4) revenue: unproven at completion (lookup failure) -> no record; once proven the scan / hook retries. */
$GLOBALS['orders'] = array(); $q4();
$rv = $mk( 1240, 5 * $D6, $S + array( '_mobo_order_id' => 9340, '_mobo_order_submitted_at' => time() - 5 * $D6 + 40 ), 'checkout', 'completed' );
$GLOBALS['heal_fail'] = true; $g1 = $gate7( $rv ); $GLOBALS['heal_fail'] = false;
check( 'BLOCKED' === $g1 && '' === $rv->get_meta( '_mobo_order_bought_for' ), '(4) lookup failure at completion: no revenue record, no binding (fail closed)' );
$attempts = array();
$scan7();
check( 1240 === $rv->get_meta( '_mobo_order_bought_for' ) && 'BLOCKED' !== $gate7( $rv ), '(4) the scan proves it later and the revenue record is no longer blocked (retried by the scan / hooks)' );
$vsrc = file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' );
check( false !== strpos( $vsrc, "( new Mobo_Core_Revenue_Ledger() )->record_order_if_eligible( \$order );" ) && 2 <= substr_count( $vsrc, '$this->retry_revenue_record( $order );' ), '(4) record_order_if_eligible is retried from the scan and from the hooks for completed, now-proven orders without a record' );
/* revenue ledger: an existing record copied from another order, or an earlier build's "own" record on an unproven order, is not accepted. */
$GLOBALS['orders'] = array(); $q4();
$rs = $mk( 1250, 30 * $D6, $S + array( '_mobo_order_id' => 9350, '_mobo_revenue_ledger_v1' => array( 'orderId' => 1250 ) ), 'checkout', 'completed' );
$rc = $mk( 1251, 3600, $rs->meta, 'admin', 'completed' );
$rf = $mk( 1252, 2 * $D6, $S + array( '_mobo_order_id' => 9350, '_mobo_revenue_ledger_v1' => array( 'orderId' => 1252 ) ), 'checkout', 'completed' );
check( 'BLOCKED' === $gate7( $rc ) && 'BLOCKED' === $gate7( $rf ), 'revenue ledger: a copied record (names another order) and a false "own" record on an unproven order are not confirmed' );
/* (8) a direct submit on an order carrying purchase meta: refused right after the lock, no defer / failure meta written. */
$GLOBALS['orders'] = array(); $q4();
$GLOBALS['money_ok'] = false; // would otherwise write money_contract defer / failure meta
$bo = $mk( 1260, 5 * $D6, $S + array( '_mobo_order_id' => 9360, '_mobo_order_bought_for' => 1260 ) );
$before = $bo->meta;
$r8 = call( $cv, 'submit_order_to_mobo', $bo, array( 'trigger' => 'admin_manual_retry', 'verifiedAbsentInMobo' => true ) );
check( is_wp_error( $r8 ) && 'mobo_core_order_submission_superseded' === $r8->get_error_code() && $before === $bo->meta && empty( $GLOBALS['http_calls'] ), '(8) direct submit on a bought order: refused right after the lock, no meta written, no Source request' );
$GLOBALS['money_ok'] = true;
$hdr = substr( file_get_contents( __FILE__ ), 0, 2500 );
check( false === stripos( $vsrc, 'clear copied' ) && false === stripos( $hdr, "administrator's" ), '(7) no leftover comment about the removed action (validator, test header)' );


echo "\n[15] review of bb34351 (probe8)\n";
$GLOBALS['money_ok'] = true;
/* #301: a 10.33.67-era copy with a false own record, its source PERMANENTLY deleted (purchase 27 days before it). */
$GLOBALS['orders'] = array(); $q4();
$c301 = $mk( 301, 3 * $D6, $S + array( '_mobo_order_id' => 9401, '_mobo_order_submitted_at' => time() - 30 * $D6 + 30, '_mobo_revenue_ledger_v1' => array( 'orderId' => 301 ) ), 'admin', 'completed' );
check( 'unproven' === $pf( $c301 ) && '' === $c301->get_meta( '_mobo_order_bought_for' ), '#301 copy with a false own record, source deleted (skew 27 d > 14 h): unproven, never bound' );
/* #302: the same, flagged by an earlier build: the flag stays, no "previous note was wrong". */
$c302 = $mk( 302, 3 * $D6, $S + array( '_mobo_order_id' => 9402, '_mobo_order_submitted_at' => time() - 30 * $D6 + 30, '_mobo_revenue_ledger_v1' => array( 'orderId' => 302 ), '_mobo_order_bought_unproven' => 'unproven', '_mobo_order_requires_review' => 'yes' ), 'admin', 'completed' );
$fire( $c302 );
check( 'unproven' === $c302->get_meta( '_mobo_order_bought_unproven' ) && 'yes' === $c302->get_meta( '_mobo_order_requires_review' ) && false === strpos( implode( ' ', $c302->notes ), 'درست نبود' ), '#302 earlier flag kept, review kept, no "previous note was wrong"' );
/* #311: source still there but with an UNREGISTERED status ("shipped"): it shares the Mobo order. */
$s310 = $mk( 310, 30 * $D6, $S + array( '_mobo_order_id' => 9403, '_mobo_order_submitted_at' => time() - 30 * $D6 + 30 ), 'checkout', 'shipped' );
$c311 = $mk( 311, 3 * $D6, $S + array( '_mobo_order_id' => 9403, '_mobo_order_submitted_at' => time() - 30 * $D6 + 30, '_mobo_revenue_ledger_v1' => array( 'orderId' => 311 ) ), 'admin', 'completed' );
check( 'unproven' === $pf( $c311 ) && '' === $c311->get_meta( '_mobo_order_bought_for' ), '#311 source with an unregistered status counts (direct, status-free meta query): unproven' );
/* #320: a genuine time-skewed (3.5 h) order with its own record, unshared: proven, strong correction note allowed. */
$g320 = $mk( 320, 3600, $S + array( '_mobo_order_id' => 9404, '_mobo_order_submitted_at' => time() - 3600 - 12600 + 100, '_mobo_revenue_ledger_v1' => array( 'orderId' => 320 ), '_mobo_order_bought_unproven' => 'unproven', '_mobo_order_requires_review' => 'yes' ), 'checkout', 'completed' );
check( 'proven' === $pf( $g320 ) && 320 === $g320->get_meta( '_mobo_order_bought_for' ) && '' === $g320->get_meta( '_mobo_order_bought_unproven' ) && false === strpos( implode( ' ', $g320->notes ), 'درست نبود' ) && false !== strpos( implode( ' ', $g320->notes ), 'پرچم بررسی خرید این سفارش برداشته شد' ), '#320 3.5 h skew on a +3:30 site, own record, unshared: proven and bound - an own record is weak evidence: NEUTRAL note (never "the previous note was wrong")' );
/* The 14 h bound itself. */
$GLOBALS['opts']['gmt_offset'] = 3.5; $lim = 12600 + 3600;
$b1 = $mk( 330, 3600, $S + array( '_mobo_order_id' => 9405, '_mobo_order_submitted_at' => time() - 3600 - $lim + 10, '_mobo_revenue_ledger_v1' => array( 'orderId' => 330 ) ), 'checkout', 'completed' );
$b2 = $mk( 331, 3600, $S + array( '_mobo_order_id' => 9406, '_mobo_order_submitted_at' => time() - 3600 - $lim - 10, '_mobo_revenue_ledger_v1' => array( 'orderId' => 331 ) ), 'checkout', 'completed' );
check( 16200 === $V::allowed_timezone_skew() && 'proven' === $pf( $b1 ) && 'unproven' === $pf( $b2 ), 'skew bound on a +3:30 site: offset + 1 h = 16200 s; 10 s inside -> proven; 10 s outside -> unproven' );
/* The purchase ledger names a DIFFERENT local order for the Mobo id: refused. */
$GLOBALS['upload_base'] = sys_get_temp_dir() . '/mobo_b9_' . getmypid(); @mkdir( $GLOBALS['upload_base'], 0777, true );
$lp = new ReflectionMethod( $V, 'submission_ledger_path' ); $lp->setAccessible( true ); $path = $lp->invoke( $cv ); @mkdir( dirname( $path ), 0777, true );
$GLOBALS['orders'][340] = order_at( 340, 40 * $D6, array() ); // the local order the ledger names (meta gone)
file_put_contents( $path, json_encode( array( 'seq' => 1, 'orders' => array( '340' => 9407 ), 'created' => array() ) ) );
$lg = $mk( 341, 3600, $S + array( '_mobo_order_id' => 9407, '_mobo_order_submitted_at' => time() - 3600 - 7200, '_mobo_revenue_ledger_v1' => array( 'orderId' => 341 ) ), 'checkout', 'completed' );
check( 'unproven' === $pf( $lg ) && '' === $lg->get_meta( '_mobo_order_bought_for' ), 'the purchase ledger names another local order (#340) for this Mobo order: own record refused' );
unset( $GLOBALS['orders'][340] ); // permanently deleted: the ledger still names it
$lg2 = $mk( 342, 3600, $S + array( '_mobo_order_id' => 9407, '_mobo_order_submitted_at' => time() - 3600 - 7200, '_mobo_revenue_ledger_v1' => array( 'orderId' => 342 ) ), 'checkout', 'completed' );
unset( $GLOBALS['orders'][341] );
check( 'unproven' === $pf( $lg2 ), 'the ledger naming a PERMANENTLY DELETED order (#340) still refuses the own record' );
@unlink( $path ); $GLOBALS['upload_base'] = '';
/* (3) a genuine order sharing only with a TRASHED copy: the copy is not flagged itself; the note explains. */
$GLOBALS['orders'] = array(); $q4();
$tg = $mk( 350, 30 * $D6, $S + array( '_mobo_order_id' => 9410, '_mobo_order_submitted_at' => time() - 30 * $D6 + 30 ) );
$tt = $mk( 351, 3 * $D6, $tg->meta, 'admin', 'trash' );
$scan7();
check( 'unproven' === $tg->get_meta( '_mobo_order_bought_unproven' ) && '' === $tt->get_meta( '_mobo_order_bought_unproven' ) && 0 === count( $tt->notes ), '(3) genuine order sharing only with a trashed copy: it stays unproven (flagged); the trashed copy is not flagged / noted' );
check( false !== strpos( implode( ' ', $tg->notes ), 'حذف دائمی #351 یا بررسی سفارش موبو 9410 در پنل موبو این وضعیت را برطرف می‌کند (پس از حذف، با به‌روزرسانی بعدی این سفارش یا باز کردن دوباره همین صفحه)' ), '(3) ...its note explains: permanently deleting #351 (effective after the next order update / page view) or checking Mobo order 9410 resolves it' );
/* (4) "likely original" only when the order owns the purchase independently (own record) and the time says original. */
$GLOBALS['orders'] = array(); $q4();
$lo = $mk( 360, 30 * $D6, $S + array( '_mobo_order_id' => 9420, '_mobo_order_submitted_at' => time() - 30 * $D6 + 30, '_mobo_revenue_ledger_v1' => array( 'orderId' => 360 ) ), 'checkout', 'completed' );
$lc2 = $mk( 361, 3 * $D6, $S + array( '_mobo_order_id' => 9420, '_mobo_order_submitted_at' => time() - 30 * $D6 + 30 ), 'admin' );
$scan7();
check( false !== strpos( implode( ' ', $lo->notes ), 'به احتمال زیاد سفارش اصلی است و #361 کپی آن' ), '(4) own record + time "original": the "likely original" wording' );
/* (5) revenue retry: the ledger's own test + a per-order stamp (no work on every hook). */
$GLOBALS['orders'] = array(); $q4();
$rr = $mk( 370, 5 * $D6, $S + array( '_mobo_order_id' => 9430, '_mobo_order_bought_for' => 370, '_mobo_revenue_ledger_v1' => array( 'orderId' => 999 ) ), 'checkout', 'completed' ); // a COPIED record
$rt = new ReflectionMethod( $V, 'retry_revenue_record' ); $rt->setAccessible( true );
$rt->invoke( $cv, $rr ); $t1 = $rr->get_meta( '_mobo_order_revenue_retry_at' );
$rt->invoke( $cv, $rr ); $t2 = $rr->get_meta( '_mobo_order_revenue_retry_at' );
check( $t1 > 0 && $t1 === $t2, '(5) a copied record does not count as "has record" (retried); the retry is stamped and not redone within 6 h' );
/* (6) the early return clears the payment guard too. */
$GLOBALS['upload_base'] = sys_get_temp_dir() . '/mobo_b10g_' . getmypid(); @mkdir( $GLOBALS['upload_base'], 0777, true );
$gp = new ReflectionMethod( $V, 'order_payment_guard_path' ); $gp->setAccessible( true );
$GLOBALS['orders'] = array(); $q4();
$gb = $mk( 380, 5 * $D6, $S + array( '_mobo_order_id' => 9440, '_mobo_order_bought_for' => 380 ) );
$path380 = $gp->invoke( $cv, 380 ); @mkdir( dirname( $path380 ), 0777, true );
file_put_contents( $path380, json_encode( array( 'orderId' => 380, 'state' => 'payment_inflight', 'context' => array( 'moboOrderId' => 9440 ) ) ) );
call( $cv, 'submit_order_to_mobo', $gb, array( 'trigger' => 'admin_manual_retry', 'verifiedAbsentInMobo' => true ) );
check( ! is_file( $path380 ), '(6) the early "already sent" return clears the guard of THIS purchase (same Mobo order / proven)' );
$GLOBALS['upload_base'] = '';
update_option( 'mobo_core_bought_status_heal_after', 999999 ); $scan7();
check( false === get_option( 'mobo_core_bought_status_heal_after', false ), '(2) a dev v3 cursor is deleted by the v4 scan (it never shortens the pass)' );


echo "\n[16] review of f0d70d4 (probe9)\n";
/* (4) the skew window follows the site's offset (cap 14 h). */
$GLOBALS['opts']['gmt_offset'] = 0;   $w0  = $V::allowed_timezone_skew();
$GLOBALS['opts']['gmt_offset'] = -5;  $w5  = $V::allowed_timezone_skew();
$GLOBALS['opts']['gmt_offset'] = 14;  $w14 = $V::allowed_timezone_skew();
$GLOBALS['opts']['gmt_offset'] = 3.5;
check( 3600 === $w0 && 3600 === $w5 && 50400 === $w14, '(4) window = max(0, site UTC offset) + 1 h, capped at 14 h (UTC: 1 h; UTC-5: 1 h; UTC+14: 14 h)' );
$GLOBALS['opts']['gmt_offset'] = 0;
$GLOBALS['orders'] = array(); $q4();
$z = $mk( 1300, 3600, $S + array( '_mobo_order_id' => 9500, '_mobo_order_submitted_at' => time() - 3600 - 12600, '_mobo_revenue_ledger_v1' => array( 'orderId' => 1300 ) ), 'checkout', 'completed' );
check( 'unproven' === $pf( $z ), '(4) a 3.5 h skew on a UTC site is outside its window: unproven' );
$GLOBALS['opts']['gmt_offset'] = 3.5;
/* (5) twins with unregistered statuses are found and named. */
$GLOBALS['orders'] = array(); $q4();
$us = $mk( 1310, 30 * $D6, $S + array( '_mobo_order_id' => 9510, '_mobo_order_submitted_at' => time() - 30 * $D6 + 30, '_mobo_revenue_ledger_v1' => array( 'orderId' => 1310 ) ), 'checkout', 'shipped' );
$uc = $mk( 1311, 3 * $D6, $us->meta, 'admin' );
check( 'copied' === $pf( $uc ), '(5) a copy whose source has an unregistered status ("shipped") is recognised: copied (union of both lookups)' );
$fire( $uc );
check( false !== strpos( implode( ' ', $uc->notes ), 'به نظر می‌رسد این سفارش کپی #1310 است' ), '(5) ...and its note names #1310' );
/* (7) a guard of an UNPROVEN order whose Mobo order does not match is left for review. */
$GLOBALS['upload_base'] = sys_get_temp_dir() . '/mobo_b10h_' . getmypid(); @mkdir( $GLOBALS['upload_base'], 0777, true );
$gp2 = new ReflectionMethod( $V, 'order_payment_guard_path' ); $gp2->setAccessible( true );
$un = $mk( 1320, 1 * $D6, $S + array( '_mobo_order_id' => 9520 ) );
$path1320 = $gp2->invoke( $cv, 1320 ); @mkdir( dirname( $path1320 ), 0777, true );
file_put_contents( $path1320, json_encode( array( 'orderId' => 1320, 'state' => 'payment_inflight', 'context' => array( 'moboOrderId' => 7777 ) ) ) );
$r7 = call( $cv, 'submit_order_to_mobo', $un, array( 'trigger' => 'admin_manual_retry', 'verifiedAbsentInMobo' => true ) );
check( is_wp_error( $r7 ) && is_file( $path1320 ), '(7) unproven order whose payment guard names another Mobo order (7777): refused, the guard is LEFT for review' );
@unlink( $path1320 ); $GLOBALS['upload_base'] = '';
/* (6) the admin box re-runs the proof: a deleted twin clears the flag on the page view. */
$GLOBALS['orders'] = array(); $q4();
$ab = $mk( 1330, 30 * $D6, $S + array( '_mobo_order_id' => 9530, '_mobo_order_submitted_at' => time() - 30 * $D6 + 30 ) );
$at = $mk( 1331, 3 * $D6, $ab->meta, 'admin', 'trash' );
$scan7();
check( 'unproven' === $ab->get_meta( '_mobo_order_bought_unproven' ), '(6) (setup) flagged while the trashed twin exists' );
unset( $GLOBALS['orders'][1331] ); // permanently deleted
$vsrc6 = file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' );
$rb = substr( $vsrc6, strpos( $vsrc6, 'Re-run now: a deleted twin clears the flag on this page view.' ) - 300, 600 );
$pf( $ab );
check( '' === $ab->get_meta( '_mobo_order_bought_unproven' ) && false !== strpos( $rb, '$this->bought_proof( $order );' ), '(6) after the twin is deleted the proof clears the flag; the admin box re-runs it on view' );

/* (11) the ledger naming a deleted order outranks time / record evidence (no submitted_at, a non-Unix one, an 'original' time). */
$GLOBALS['orders'] = array(); $q4();
$GLOBALS['upload_base'] = sys_get_temp_dir() . '/mobo_b11_' . getmypid(); @mkdir( $GLOBALS['upload_base'], 0777, true );
$lp11 = new ReflectionMethod( $V, 'submission_ledger_path' ); $lp11->setAccessible( true ); $path11 = $lp11->invoke( $cv ); @mkdir( dirname( $path11 ), 0777, true );
file_put_contents( $path11, json_encode( array( 'seq' => 1, 'orders' => array( '1400' => 9600 ), 'created' => array() ) ) ); // #1400 bought 9600, then permanently deleted
$n1 = $mk( 1402, 2 * $D6, $S + array( '_mobo_order_id' => 9600 ) );
check( 'unproven' === $pf( $n1 ) && '' === $n1->get_meta( '_mobo_order_bought_for' ), '(11) no submitted_at, the ledger names deleted #1400: unproven, not bound' );
unset( $GLOBALS['orders'][1402] );
$n2 = $mk( 1403, 2 * $D6, $S + array( '_mobo_order_id' => 9600, '_mobo_order_submitted_at' => 'yesterday' ) );
check( 'unproven' === $pf( $n2 ), '(11) non-Unix submitted_at, the ledger names deleted #1400: unproven' );
unset( $GLOBALS['orders'][1403] );
$n3 = $mk( 1404, 2 * $D6, $S + array( '_mobo_order_id' => 9600, '_mobo_order_submitted_at' => time() - 2 * $D6 + 30 ) );
check( 'unproven' === $pf( $n3 ) && '' === $n3->get_meta( '_mobo_order_bought_for' ), '(11) an \'original\' purchase time, the ledger names deleted #1400: unproven, not bound' );
/* (12) the scan flags a lonely order the ledger does not name as its buyer. */
delete_option( '_unused_' ); $n3->delete_meta_data( '_mobo_order_bought_unproven' );
$scan7();
check( 'unproven' === $n3->get_meta( '_mobo_order_bought_unproven' ), '(12) the scan flags a lonely order whose Mobo order the ledger gives to deleted #1400' );
/* (13) the late already-sent check keeps the guard of an unproven order whose guard names another Mobo order. */
$gp13 = new ReflectionMethod( $V, 'order_payment_guard_path' ); $gp13->setAccessible( true );
$rc13 = new ReflectionMethod( $V, 'clear_payment_guard_if_owned' ); $rc13->setAccessible( true );
$p1404 = $gp13->invoke( $cv, 1404 ); @mkdir( dirname( $p1404 ), 0777, true );
file_put_contents( $p1404, json_encode( array( 'orderId' => 1404, 'state' => 'payment_inflight', 'context' => array( 'moboOrderId' => 7777 ) ) ) );
$rc13->invoke( $cv, $n3 );
$kept13 = is_file( $p1404 );
file_put_contents( $p1404, json_encode( array( 'orderId' => 1404, 'state' => 'payment_inflight', 'context' => array( 'moboOrderId' => 9600 ) ) ) );
$rc13->invoke( $cv, $n3 );
check( $kept13 && ! is_file( $p1404 ), '(13) shared guard rule: another Mobo order -> kept; the same Mobo order -> cleared' );
file_put_contents( $p1404, json_encode( array( 'orderId' => 1404, 'state' => 'payment_inflight', 'context' => 'broken' ) ) );
$rc13->invoke( $cv, $n3 );
check( is_file( $p1404 ), '(13) a string guard context gives no warning and keeps the guard of an unproven order' );
$vsrc13 = file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' );
check( 2 === substr_count( $vsrc13, '$this->clear_payment_guard_if_owned(' ) && false === strpos( $vsrc13, "already_sent_to_mobo( \$fresh ) ) {\n\t\t\t\t\$this->clear_order_payment_guard(" ), '(13) both already-sent returns use the shared guard rule' );
@unlink( $p1404 ); @unlink( $path11 ); $GLOBALS['upload_base'] = '';

check( empty( $GLOBALS['http_calls'] ), 'no Source request in the whole suite (nothing purchased)' );

echo "\n{$checks} checks, {$failures} failure(s) on PHP " . PHP_VERSION . "\n";
exit( $failures > 0 ? 1 : 0 );
