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
function wp_generate_uuid4() { return md5( uniqid( '', true ) . mt_rand() ); } // random_bytes may be disabled (disabled-functions suite).
function wc_format_decimal( $v ) { return (string) $v; }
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
check( false !== strpos( $path, "defer_mobo_order_submission( \$order, 'shared_cart_race'," ) && false !== strpos( $path, '$race_defers < self::SHARED_CART_RACE_MAX_DEFERS' ) && strpos( $path, "'shared_cart_race'," ) < strpos( $path, "'cart_compare_failed'" ), 'order path: race -> bounded deferral (rebuild); beyond the bound or a real mismatch -> cart_compare_failed' );
check( 4 === Mobo_Core_Checkout_Validator::SHARED_CART_RACE_MAX_DEFERS, 'bound: 4 deferrals (backoff 1, 2, 4, 8 min) before the administrator sees it' );
$shop = substr( $src, strpos( $src, "if ( ! empty( \$compare_errors ) && \$this->last_compare_is_shared_cart_race() ) {" ), 700 );
check( false !== strpos( $shop, "mobo_cart_validation_failed_open( 'shared_cart_race'" ), 'shopper checkout: race fails open (no "item not in this order" message to the shopper)' );
check( false !== strpos( $src, "\$checkout_payload, 'cart_checkout', false );" ) && false !== strpos( $src, "'mobo_core_order_auth_required' === \$checkout->get_error_code()" ) && false !== strpos( $src, "defer_mobo_order_submission( \$order, 'checkout_auth_changed'," ), 'Checkout: no automatic re-login + resend; a login prompt defers and rebuilds the cart' );
$auth_block = substr( $src, strpos( $src, "'mobo_core_order_auth_required' === \$checkout->get_error_code()" ), 600 );
check( false !== strpos( $auth_block, 'clear_order_remote_checkpoint( $order, false );' ), '...its checkpoint is cleared (Checkout was not processed), so no false "uncertain"' );
$sweep_o = new WC_Order( 2301, array( mobo_item( 80, 81, 1, 981 ) ), array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'cart_compare_failed' ) );
check( 'cart_compare_retry' === call( $cv, 'held_order_recovery_reason', $sweep_o, 1 ), 'recovery sweep re-checks cart_compare_failed orders (failed before Checkout)' );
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
check( $rem > 14 && $rem <= 15.5 && $rem < Mobo_Core_Checkout_Validator::PRE_CHECKOUT_MIN_SECONDS, 'refused, 30 s limit, 15 s used -> ~15 s left, below the 20 s needed before Checkout' );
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
check( is_wp_error( $g ) && 'mobo_core_checkout_money_unit_mismatch' === $g->get_error_code() && false !== strpos( $g->get_error_message(), 'واحد پول' ), 're-provisioned unit mismatch -> refused before payment, Persian message' );
$GLOBALS['money_status'] = array( 'compatible' => false, 'code' => 'store_money_unit_unknown' );
check( is_wp_error( call( $cv, 'auto_order_money_pre_payment_error', $sc ) ), 'store currency not a known unit -> refused before payment' );
$GLOBALS['money_status'] = array( 'compatible' => false, 'code' => 'money_contract_missing', 'requiresReprovision' => true );
check( true === call( $cv, 'auto_order_money_pre_payment_error', $sc ), 'missing / pending contract -> never blocks sales (submission defers until provisioned)' );
$GLOBALS['money_status'] = array( 'compatible' => true, 'code' => 'legacy_passthrough', 'legacyPassthrough' => true );
check( true === call( $cv, 'auto_order_money_pre_payment_error', $sc ), '10.33.67 pass-through store -> open' );
$GLOBALS['money_status'] = array( 'compatible' => false, 'code' => 'money_unit_mismatch' );
check( true === call( $cv, 'auto_order_money_pre_payment_error', array( 'status' => 'mixed', 'connectionId' => 0, 'connectionIds' => array( 1 ) ) ), 'mixed cart -> not this guard (held for review anyway)' );
check( false !== strpos( $src, "return true === \$error ? \$this->auto_order_money_pre_payment_error( \$scope ) : \$error;" ) && 2 === substr_count( $src, 'auto_order_money_pre_payment_error( $scope ) : $error;' ), 'classic checkout and Checkout Block both run it, only for auto-ordering Connections' );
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

echo PHP_EOL . ( $failures ? "FAILED: $failures of $checks" : "ALL $checks CHECKS PASSED" ) . PHP_EOL;
exit( $failures ? 1 : 0 );
