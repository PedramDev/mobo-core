<?php
/**
 * UI-fix group A (orders and checkout), MoboCore 10.34.85 UI/text audit items
 * 1, 2, 3, 4, 15, 16, 17, 18. Harness copied from orderbox-test.php.
 *
 * Run: php tests-dev/ui-audit-a-test.php   (PHP 7.4 and 8.x)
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
	public static function get_source_contract( $id = 0, $f = false ) { return array( 'unit' => 'IRT' ); }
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
	public function get_edit_order_url() { return 'http://shop.test/wp-admin/post.php?post=' . $this->id . '&action=edit'; }
	public function get_order_number() { return (string) $this->id; }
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
$GLOBALS['mails'] = array();
function wp_mail( $to, $subject, $body ) { $GLOBALS['mails'][] = array( $to, $subject, $body ); return true; }
function sanitize_email( $e ) { return trim( (string) $e ); }
function get_bloginfo( $k = '' ) { return 'Shop'; }
function wp_specialchars_decode( $s, $q = null ) { return (string) $s; }
require $inc . 'class-mobo-core-address-attention.php';
require $inc . 'class-mobo-core-iran-date.php';
$cv  = new $V();
$AA  = 'Mobo_Core_Address_Attention';
$src = file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' );
$adm = file_get_contents( $inc . 'class-mobo-core-admin.php' );
$prs = file_get_contents( $inc . 'class-mobo-core-order-price-review.php' );
$state = function ( $order ) use ( $cv ) { return call( $cv, 'get_order_admin_submission_state', $order ); };
$retry_btn = 'data-mobo-action="mobo_core_retry_mobo_order_submission"';

echo "\n[1] dismissed_stale / held_no_send: own label, no send button, server-side refusal\n";
$d = order_at( 8001, 600, array( '_mobo_order_submit_status' => 'dismissed_stale' ) );
$GLOBALS['orders'][8001] = $d;
$s = $state( $d );
check( 'رد شده توسط مدیر؛ به منبع ارسال نمی‌شود' === $s['label'] && empty( $s['canRetry'] ), 'dismissed: "refused by the administrator; not sent", canRetry off (was "ready to send" + send button)' );
$h = box_html( $cv, $d );
check( false === strpos( $h, $retry_btn ) && false === strpos( $h, 'mobo_core_stale_order_send' ) && false === strpos( $h, 'آماده ارسال' ), 'dismissed box: no send / retry / held buttons, no "ready to send"' );
$d->status = 'completed';
check( 'رد شده توسط مدیر؛ به منبع ارسال نمی‌شود' === $state( $d )['label'], 'dismissed completed order: same label (not "out of submission status")' );
$n = order_at( 8002, 600, array( '_mobo_order_submit_status' => 'held_no_send' ) );
$s = $state( $n );
check( false !== strpos( $s['label'], 'نسخه آزمایشی' ) && empty( $s['canRetry'] ) && 'warning' === $s['tone'], 'held_no_send: own "test build" label, warning, no send button' );
$hp = strpos( $src, 'public function handle_admin_retry_mobo_order_submission()' );
$rf = strpos( $src, "'admin_manual_retry_refused_dismissed'", $hp );
$sb = strpos( $src, '$result = $this->submit_order_to_mobo( $order, $retry_context );', $hp );
check( false !== $rf && false !== $sb && $rf < $sb && false !== strpos( substr( $src, $hp, $rf - $hp ), "if ( 'dismissed_stale' === sanitize_key( (string) \$order->get_meta( '_mobo_order_submit_status', true ) ) ) {" ), 'manual send handler refuses dismissed_stale before any purchase call' );
check( false !== strpos( $src, "'ارسال به ' . \$brand . ' انجام نشد: این سفارش قبلاً با «رد (ارسال نشود)» رد شده است" ), '...with a Persian order note' );
check( false !== strpos( $src, "'dismissed_stale', 'held_refunded'" ), 'automatic queue still skips dismissed_stale (unchanged)' );

echo "\n[2] mobo_core_ prefix normalised; no failure note for concurrent purchase / deferral / price review\n";
check( 'یک تلاش دیگر هم‌زمان در حال ثبت همین سفارش است' === call( $cv, 'persian_submission_message', 'mobo_core_order_submission_busy', 'Another request already owns this WooCommerce order submission.' ), 'prefixed WP_Error code finds its Persian label (was the generic fallback); English detail dropped' );
check( 'ورود به حساب منبع انجام نشد' === call( $cv, 'persian_submission_message', 'mobo_core_login_failed', '' ), 'prefix stripped for table keys too' );
$m = call( $cv, 'persian_submission_message', 'mobo_core_order_not_processing', 'Order is not processing.' );
check( false === strpos( $m, 'Order is not processing' ) && false !== strpos( $m, 'در حال انجام' ), 'release note no longer prints "Order is not processing." (' . $m . ')' );
$note = call( $cv, 'admin_retry_outcome_note', new WP_Error( 'mobo_core_order_submission_superseded', 'این سفارش هم‌زمان توسط اجرای دیگری در موبو ثبت شد.', array( 'reason' => 'already_sent' ) ) );
check( false === strpos( $note, 'ارسال دستی به منبع انجام نشد' ) && false === strpos( $note, 'خطا' ) && false !== strpos( $note, 'داده‌ی خرید منبع برای این سفارش ثبت شده است' ) && false === strpos( $note, 'اجرای دیگری' ), 'superseded/already_sent: non-failure note that only claims purchase data exists (L3)' );
$note = call( $cv, 'admin_retry_outcome_note', new WP_Error( 'mobo_core_order_submission_superseded', 'The order submission state changed while this request was waiting; stale retry was suppressed.' ) );
check( false === strpos( $note, 'suppressed' ) && false !== strpos( $note, 'هم‌زمان تغییر کرد' ), 'superseded (state changed): Persian, no English' );
$dn = time() + 600;
$dfo = order_at( 8020, 600, array( '_mobo_order_submit_defer_count' => 1 ) );
check( '' === call( $cv, 'admin_retry_outcome_note', new WP_Error( 'mobo_core_order_submission_deferred', 'x', array( 'reason' => 'cart_lock_busy', 'nextAttemptAt' => $dn ) ), $dfo ), 'deferred for a new reason: no extra note (the deferral wrote its own)' );
$dfo->meta['_mobo_order_submit_defer_count'] = 2;
$note = call( $cv, 'admin_retry_outcome_note', new WP_Error( 'mobo_core_order_submission_deferred', 'x', array( 'reason' => 'cart_lock_busy', 'nextAttemptAt' => $dn ) ), $dfo );
check( false !== strpos( $note, 'به تعویق افتاد' ) && false !== strpos( $note, 'سبد مشترک منبع در حال استفاده بود' ) && false !== strpos( $note, Mobo_Core_Iran_Date::format( 'Y/m/d H:i', $dn ) ) && false === strpos( $note, 'انجام نشد' ), 'L2: repeated deferral after a manual Send gets a short Persian note (reason + Jalali time)' );
$note = call( $cv, 'admin_retry_outcome_note', new WP_Error( 'mobo_core_order_submission_deferred', 'Processing exception; retried later with backoff.' ), $dfo );
check( false !== strpos( $note, 'به تعویق افتاد' ) && false === strpos( $note, 'Processing' ), 'L2: exception deferral (no defer note written) gets a Persian note' );
check( '' === call( $cv, 'admin_retry_outcome_note', new WP_Error( 'mobo_core_order_submission_price_review', 'x' ) ), 'price review: no extra "failed" note' );
$note = call( $cv, 'admin_retry_outcome_note', new WP_Error( 'mobo_core_order_submission_busy', 'Another request already owns this WooCommerce order submission.' ) );
check( 0 === strpos( $note, 'ارسال دستی به منبع انجام نشد: ' ) && false === strpos( $note, 'mobo_core' ) && false === strpos( $note, '(' ), 'real refusal: Persian note without the raw code' );

echo "\n[3] unproven purchase data: error label in list column and box\n";
$u = order_at( 8003, 600, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 9100, '_mobo_order_requires_review' => 'yes', '_mobo_order_bought_unproven' => 'unproven' ) );
$s = $state( $u );
check( 'خرید این سفارش ثابت نشده؛ بررسی کنید' === $s['label'] && 'error' === $s['tone'] && empty( $s['canRetry'] ), 'unproven first: "purchase not proven; check" (was "bought; needs review")' );
check( 'خرید این سفارش ثابت نشده؛ بررسی کنید' === call( $cv, 'get_order_mobo_submission_label', $u ), '...same text in the order-list column' );
unset( $u->meta['_mobo_order_bought_unproven'] );
check( 'ثبت شد؛ نیازمند بررسی' === $state( $u )['label'], 'without the flag the review label is unchanged' );

echo "\n[4] wallet shortfall: own warning label with amounts; dashboard counts a low balance\n";
$w = order_at( 8004, 600, array(
	'_mobo_order_submit_status' => 'queued', '_mobo_order_submit_next_attempt_at' => time() + 600,
	'_mobo_order_submit_defer_reason' => 'wallet_balance_insufficient', '_mobo_order_submit_defer_count' => 3,
	'_mobo_order_last_error' => 'موجودی کیف پول موبو برای این سفارش کافی نیست.',
	'_mobo_order_submission_log' => array( array( 'time' => time(), 'action' => 'wallet_balance_precheck', 'context' => array( 'checked' => true, 'short' => true, 'balance' => '120000', 'carttotal' => '3500000' ) ) ),
) );
$s = $state( $w );
check( 'منتظر شارژ کیف پول منبع' === $s['label'] && 'warning' === $s['tone'] && empty( $s['canRetry'] ), 'wallet deferral: "waiting for a Mobo wallet top-up", warning (was blue "queued; automatic retry")' );
check( false !== strpos( $s['message'], '3,500,000 تومان' ) && false === strpos( $s['message'], '120,000' ) && false === strpos( $s['message'], '1,200,000' ) && false === strpos( $s['message'], 'wallet_balance_insufficient' ), 'M3: order amount with its unit; the unverified-unit balance is not printed (fixture: 120,000 x 10 < 3,500,000), no raw key' );
unset( $w->meta['_mobo_order_submission_log'] );
$s = $state( $w );
check( 'منتظر شارژ کیف پول منبع' === $s['label'] && false === strpos( $s['message'], 'مبلغ این سفارش' ), 'no pre-check entry: label kept, amounts left out' );
check( false !== strpos( $adm, '$wallet_low            = $wallet_runtime_ready && ! empty( $wallet_status[\'enabled\'] ) && ! empty( $wallet_status[\'hasBalance\'] )' ) && false !== strpos( $adm, "|| \$wallet_low );" ), 'dashboard "nothing needs review": stored balance <= alert threshold is an issue (saved status, no API call)' );

echo "\n[15] texts quote the real button labels\n";
foreach ( array( 'Retry نکنید', 'قبل از هر Retry', 'Retry دستی', 'Retry در دسترس نیست', 'گزینه ارسال مجدد', '«رد»', '«ارسال مجدد»' ) as $bad ) {
	check( false === strpos( $src, $bad ), "checkout validator: no \"$bad\"" );
}
check( 2 === substr_count( $prs, '«بررسی کردم؛ خرید با قیمت فعلی Source»' ) && false === strpos( $prs, 'ارسال مجدد را انجام دهید' ), 'price-review notice and e-mail name the real button' );
check( false !== strpos( $src, 'دکمه «بررسی کردم؛ خرید با قیمت فعلی Source» را بزنید تا خرید با همین قیمت‌های Source انجام شود' ), 'price-review order note names the real button' );
$uc = order_at( 8005, 600, array( '_mobo_order_submit_status' => 'uncertain', '_mobo_order_submit_attempted' => 'yes' ) );
$s = $state( $uc );
check( false !== strpos( $s['message'], '«' . $s['retryLabel'] . '»' ), 'uncertain box text quotes its own button «' . $s['retryLabel'] . '»' );

echo "\n[16] Persian reason / status labels and Jalali Tehran time\n";
$next = time() + 900;
$q = order_at( 8006, 600, array( '_mobo_order_submit_status' => 'queued', '_mobo_order_submit_next_attempt_at' => $next, '_mobo_order_submit_defer_reason' => 'cart_lock_busy', '_mobo_order_submit_defer_count' => 2, '_mobo_order_last_error' => 'Shared cart busy' ) );
$s = $state( $q );
check( 'در صف؛ تلاش مجدد خودکار' === $s['label'] && false !== strpos( $s['message'], 'سبد مشترک منبع در حال استفاده بود' ) && false === strpos( $s['message'], 'cart_lock_busy' ) && false === strpos( $s['message'], 'Shared cart busy' ), 'deferral reason in Persian, no raw key / English detail' );
check( false !== strpos( $s['message'], Mobo_Core_Iran_Date::format( 'Y/m/d H:i', $next ) ) && false === strpos( $s['message'], gmdate( 'Y-m-d', $next ) ), 'next attempt time is Jalali/Tehran (Mobo_Core_Iran_Date)' );
$q->meta['_mobo_order_submit_defer_reason'] = 'something_unknown';
check( false !== strpos( $state( $q )['message'], 'علت موقت' ), 'unknown deferral reason: safe Persian fallback' );
check( 'نگه‌داشته برای تصمیم مدیر' === call( $cv, 'persian_submit_status_label', 'held_stale' ) && 'مسدود برای ارسال' === call( $cv, 'persian_submit_status_label', 'blocked_multi_connection' ) && 'وضعیت نامشخص' === call( $cv, 'persian_submit_status_label', 'zzz' ), 'stored status labels in Persian with a safe fallback' );
check( false !== strpos( $src, "self::persian_submit_status_label( \$status, \$brand ), \$brand ) );" ) && false !== strpos( $src, "self::admin_datetime_label( \$next_attempt_at ),\n\t\t\t\t\$this->order_brand( \$order )\n\t\t\t) );" ), 'bought-status restore note and deferral note use the helpers' );

echo "\n[17] address hold: text matches the buttons; the address notice clears\n";
$a = order_at( 8007, 600, array( '_mobo_order_submit_status' => 'held_address_pending', '_mobo_order_requires_review' => 'yes' ) );
$GLOBALS['orders'][8007] = $a;
$s = $state( $a );
$h = box_html( $cv, $a );
check( false !== strpos( $s['message'], '«ارسال به منبع»' ) && false !== strpos( $s['message'], '«رد (ارسال نشود)»' ) && false !== strpos( $h, 'mobo_core_stale_order_send' ) && false !== strpos( $h, 'mobo_core_stale_order_dismiss' ), 'label text names the two buttons the box shows (Send stays allowed)' );
check( $AA::still_needed( $a ), 'held address order: still needs the notice' );
$c = order_at( 8008, 600, array( '_mobo_order_submit_status' => 'held_address_pending' ) ); $c->status = 'cancelled';
$b = order_at( 8009, 600, array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 77 ) );
$r = order_at( 8010, 600, array( '_mobo_order_submit_status' => 'dismissed_stale' ) );
$v = order_at( 8011, 600, array( '_mobo_order_submit_status' => 'held_stale', '_mobo_order_stale_reason' => 'address_resolved' ) );
check( ! $AA::still_needed( $c ) && ! $AA::still_needed( $b ) && ! $AA::still_needed( $r ) && ! $AA::still_needed( $v ) && ! $AA::still_needed( false ), 'cancelled / bought / refused / resolved / deleted: notice no longer needed' );
$GLOBALS['orders'][8008] = $c; $GLOBALS['orders'][8009] = $b; $GLOBALS['orders'][8010] = $r; $GLOBALS['orders'][8011] = $v;
update_option( $AA::OPTION, array( 8007 => array( 'number' => '8007' ), 8008 => array(), 8009 => array(), 8010 => array(), 8011 => array(), 8099 => array() ) );
ob_start(); $AA::render_admin_notice(); $notice = ob_get_clean();
check( array( 8007 ) === array_keys( $AA::get_list() ) && false !== strpos( $notice, '#8007' ) && false === strpos( $notice, '#8008' ), 'notice prunes stale entries (also from earlier builds) and lists only #8007' );
update_option( $AA::OPTION, array( 8007 => array() ) );
call( $cv, 'forget_held_order_indexes', 8007 );
check( array() === $AA::get_list(), 'cancel/refund path (forget_held_order_indexes) clears the address notice' );
check( false !== strpos( $src, "\$this->resolve_order_problems( \$order );\n\t\tif ( class_exists( 'Mobo_Core_Address_Attention' ) ) {\n\t\t\tMobo_Core_Address_Attention::clear( absint( \$order->get_id() ) ); // UI audit 17: refused" ) && false !== strpos( $src, 'Mobo_Core_Address_Attention::clear( absint( $order_id ) ); // UI audit 17: address resolved.' ), 'Dismiss and the resolved re-check clear it too' );

echo "\n[18] owner-cancelled Mobo order: neutral and listed apart; identity e-mail sent at failure time, worded truthfully\n";
$x = order_at( 8012, 600, array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'remote_order_cancelled_by_admin', '_mobo_order_last_error' => 'مدیر تأیید کرد سفارش موبو #55 در موبو لغو شده است. برای خرید دوباره «ارسال مجدد به موبو» را بزنید.' ) );
$GLOBALS['orders'][8012] = $x;
$s = $state( $x );
check( 'سفارش منبع لغو شد؛ آماده خرید دوباره' === $s['label'] && 'neutral' === $s['tone'] && ! empty( $s['canRetry'] ) && 'ارسال مجدد به منبع' === $s['retryLabel'], 'owner-cancelled: neutral label, buy-again button kept (was red "failed")' );
$f = order_at( 8013, 600, array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'login_failed' ) );
$GLOBALS['orders'][8013] = $f;
update_option( 'mobo_core_order_attention_index', array( 8012 => array( 'kind' => 'uncertain' ), 8013 => array( 'kind' => 'failed' ) ) );
ob_start(); call( $cv, 'render_order_attention_notice' ); $notice = ob_get_clean();
$parts = explode( '<div class="notice notice-warning">', $notice );
check( 2 === count( $parts ) && false !== strpos( $parts[0], '#8013' ) && false === strpos( $parts[0], '#8012' ), 'red "unbought" notice lists the real failure only' );
check( false !== strpos( $parts[1], '#8012' ) && false !== strpos( $parts[1], 'لغو شد' ) && false !== strpos( $parts[1], 'سفارش ووکامرس را لغو کنید' ), 'M2: owner-cancelled order stays listed, in a separate softer notice' );
check( array( 8012, 8013 ) === array_keys( get_option( 'mobo_core_order_attention_index' ) ), '...and stays in the index' );
$x->status = 'cancelled';
ob_start(); call( $cv, 'render_order_attention_notice' ); $notice = ob_get_clean();
check( false === strpos( $notice, '#8012' ) && array( 8013 ) === array_keys( get_option( 'mobo_core_order_attention_index' ) ), '...until the WooCommerce order is cancelled (or bought / refunded)' );
update_option( 'admin_email', 'owner@shop.test' );
$i = order_at( 8014, 600, array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'mobo_identity_incomplete' ) );
$GLOBALS['mails'] = array();
call( $cv, 'record_order_outcome', $i, 'failed', 'mobo_identity_incomplete', 'شناسه موبوی اقلام هنوز همگام نشده است' );
check( 1 === count( $GLOBALS['mails'] ) && '' !== $i->get_meta( '_mobo_order_alert_mailed' ), 'M1: identity incomplete: the one e-mail is sent at failure time (not suppressed)' );
check( false !== strpos( $GLOBALS['mails'][0][2], 'همگام‌سازی محصول' ) && false !== strpos( $GLOBALS['mails'][0][2], 'خودکار دوباره تلاش می‌کند' ) && false !== strpos( $GLOBALS['mails'][0][2], 'ساعت دیگر خریده نشد' ) && false === strpos( $GLOBALS['mails'][0][2], 'ناموفق بود' ), '...worded "waiting for product sync; retried automatically; check if not bought within N hours"' );
$win = 3600 * Mobo_Core_Settings::get_int( Mobo_Core_Checkout_Validator::OPTION_MAX_AUTO_AGE_HOURS, Mobo_Core_Checkout_Validator::DEFAULT_MAX_AUTO_AGE_HOURS, 1, 720 );
$win = min( 14 * 86400, $win );
check( false !== strpos( $GLOBALS['mails'][0][2], call( $cv, 'persian_duration_label', $win - 600 ) ), '...with the real remaining sweep window (' . call( $cv, 'persian_duration_label', $win - 600 ) . ')' );
$s = $state( $i );
check( 'منتظر همگام‌سازی محصول؛ تلاش خودکار' === $s['label'] && false !== strpos( $s['message'], call( $cv, 'persian_duration_label', $win - 600 ) ), 'box: "waiting for product sync; automatic retry" with the deadline' );
$i->meta['_mobo_order_auto_recheck_count'] = 3;
check( 'ارسال ناموفق' === $state( $i )['label'], 'auto-retries used up: no auto-retry promise ("failed")' );
$i->meta['_mobo_order_auto_recheck_count'] = 0;
$i->created = 0;
check( 'ارسال ناموفق' === $state( $i )['label'], 'unknown creation date: not retrying (sweep queries date_created)' );
$i->created = time() - 600; $i->paid = time() - 30 * 86400;
check( 'منتظر همگام‌سازی محصول؛ تلاش خودکار' === $state( $i )['label'], 'window counted from date_created, not the paid date' );
$GLOBALS['auto_off'] = true;
check( 'ارسال ناموفق' === $state( $i )['label'], 'automatic ordering off for the order\'s Connection: not retrying' );
$GLOBALS['auto_off'] = false;
update_option( Mobo_Core_Checkout_Validator::RESTORE_HOLD_OPTION, array( 'at' => time() ) );
check( 'ارسال ناموفق' === $state( $i )['label'], 'restore hold active: not retrying' );
delete_option( Mobo_Core_Checkout_Validator::RESTORE_HOLD_OPTION );
$o = order_at( 8015, 30 * 86400, array( '_mobo_order_submit_status' => 'failed' ) );
$GLOBALS['mails'] = array();
call( $cv, 'record_order_outcome', $o, 'failed', 'mobo_identity_incomplete', 'x' );
check( 1 === count( $GLOBALS['mails'] ) && false !== strpos( $GLOBALS['mails'][0][2], 'ناموفق بود' ), 'order older than the recovery window: plain "failed" e-mail' );
$GLOBALS['mails'] = array();
call( $cv, 'record_order_outcome', order_at( 8016, 600, array() ), 'failed', 'login_failed', 'x' );
check( 1 === count( $GLOBALS['mails'] ) && false !== strpos( $GLOBALS['mails'][0][2], 'ناموفق بود' ), 'other failures: unchanged "failed" e-mail' );

echo PHP_EOL . ( $failures ? "FAILED: $failures of $checks" : "ALL $checks CHECKS PASSED" ) . PHP_EOL;
exit( $failures ? 1 : 0 );
