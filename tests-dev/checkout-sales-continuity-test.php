<?php
/**
 * fix-checkout-1122: checkout/order paths that could block a store's sales
 * after the forced update, made fail-open where it is money-safe.
 *
 *  [1] External validation: leftover staged NO-SEND return removed; explicit
 *      service answers still block; transport/HTTP/JSON failures fail open.
 *  [2] Price guard: cheaper (>= 50%) or within tolerance is paid; higher /
 *      implausible / unknown is held; exact decimal math; tolerance setting.
 *  [3] Optional Mobo cart validation fails open on lock/transport/session.
 *  [4] Missing Source identity: checkout continues, order flagged + recovered.
 *  [5] Ownership not yet in Custom Storage: "owner_pending", never "not Mobo";
 *      re-resolved by the recovery sweep.
 *  [6] money_contract_incompatible orders re-queued once provisioning is valid.
 *  [7] Recovery hold: audited admin release, reported in health.
 *  [8] Mixed cart: placed by default, Mobo part held for review; 'block' policy.
 *  [9] Recovery sweep guards (no remote evidence, bounded, guarded queue path).
 *
 * Run: php tests-dev/checkout-sales-continuity-test.php   (PHP 7.4 and 8.x)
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
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-order-price-review.php';
require $inc . 'class-mobo-core-checkout-validator.php';
require $inc . 'class-mobo-core-upgrade-coordinator.php';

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

/* ------------------------------------------------------------------ */
echo "\n[1] external validation (finding 1)\n";
check( false === strpos( $src, 'External Source validation is unavailable in staged NO-SEND mode.' ), 'leftover staged NO-SEND early return removed' );
$GLOBALS['opts'] = array( 'mobo_core_checkout_validation_enabled' => '1', 'mobo_core_checkout_external_validation_enabled' => '1', 'mobo_core_checkout_external_validation_url' => 'http://validator.test/check', 'mobo_core_checkout_external_error_behavior' => 'block' );
$cv = new $V();
$GLOBALS['http'] = array( array( 'code' => 200, 'body' => '{"allow":true}' ) );
check( array() === call( $cv, 'validate_external', array( array( 'portalVariantId' => 5 ) ) ) && 1 === count( $GLOBALS['http_calls'] ?? array() ), 'enabled validation really calls the service again; allow=true -> checkout continues' );
$GLOBALS['http'] = array( array( 'code' => 200, 'body' => '{"allow":false,"message":"ناموجود"}' ) );
check( array( 'ناموجود' ) === call( $cv, 'validate_external', array() ), 'explicit answer allow=false still blocks with the service message' );
$GLOBALS['http'] = array( array( 'code' => 200, 'body' => '{"items":[{"allow":false,"message":"قلم ۲ ناموجود"}]}' ) );
check( array( 'قلم ۲ ناموجود' ) === call( $cv, 'validate_external', array() ), 'explicit per-item refusal still blocks' );
$GLOBALS['http'] = array( new WP_Error( 'http_request_failed', 'timeout' ) );
check( array() === call( $cv, 'validate_external', array() ), "transport error/timeout fails open even with behaviour 'block'" );
$GLOBALS['http'] = array( array( 'code' => 503, 'body' => 'down' ) );
check( array() === call( $cv, 'validate_external', array() ), 'HTTP 503 fails open' );
$GLOBALS['http'] = array( array( 'code' => 200, 'body' => '<html>' ) );
check( array() === call( $cv, 'validate_external', array() ) && ! empty( $GLOBALS['opts']['mobo_core_checkout_external_last_fail_open_at'] ), 'unreadable answer fails open and is recorded' );
$GLOBALS['opts']['mobo_core_checkout_external_validation_enabled'] = '0';
$GLOBALS['http_calls'] = array();
check( array() === call( $cv, 'validate_external', array() ) && empty( $GLOBALS['http_calls'] ), 'disabled: no request' );

/* ------------------------------------------------------------------ */
echo "\n[2] price guard decision (finding 2)\n";
$cases = array(
	array( '125000', '125000', 0, '' ),
	array( '125000', '120000', 0, '' ),
	array( '125000', '62500', 0, '' ),
	array( '125000', '62499', 0, 'remote_too_low' ),
	array( '125000', '12500', 0, 'remote_too_low' ),
	array( '125000', '125001', 0, 'remote_higher' ),
	array( '125000', '1250000', 0, 'remote_higher' ),
	array( '125000', '128750', 3, '' ),
	array( '125000', '128751', 3, 'remote_higher' ),
	array( '125000', '137500', 20, '' ),
	array( '125000', '137500', 99, '' ),
	array( '99.5', '99.49', 0, '' ),
	array( null, '120000', 0, 'expected_unknown' ),
	array( '0', '120000', 0, 'expected_unknown' ),
	array( '125000', null, 0, 'remote_unknown' ),
	array( '1,250,000', '۱۲۵۰۰۰۰', 0, '' ),
);
foreach ( $cases as $c ) {
	$got = $PR::price_hold_reason( $c[0], $c[1], $c[2] );
	check( $c[3] === $got, sprintf( 'expected %s, Source %s, tolerance %d%% -> %s', var_export( $c[0], true ), var_export( $c[1], true ), $c[2], '' === $c[3] ? 'pay' : $c[3] ) . ( $c[3] === $got ? '' : ' (got ' . $got . ')' ) );
}
check( '1562500' === $PR::multiply_decimal( '12500', 125 ) && '12.345' === $PR::multiply_decimal( '0.12345', 100 ) && '0' === $PR::multiply_decimal( '0', 7 ), 'exact decimal multiplication (no float rounding)' );
check( '9007199254740991000' === $PR::multiply_decimal( '9007199254740991', 1000 ), 'no integer overflow on very large amounts' );
$acc = array();
$m = $PR::evaluate_lines( array( '7' => array( 'name' => 'A', 'expected' => '125000' ), '8' => array( 'name' => 'B', 'expected' => '50000' ), '9' => array( 'name' => 'C', 'expected' => '10000' ) ), array( '7' => array( '120000' ), '8' => array( '52000' ), '9' => array( '10000' ) ), 0, $acc );
check( 1 === count( $m ) && '8' === $m[0]['variantId'] && 'remote_higher' === $m[0]['reason'], 'evaluate_lines: only the more expensive line holds the order' );
check( 1 === count( $acc ) && '7' === $acc[0]['variantId'] && 'remote_lower_accepted' === $acc[0]['reason'], 'cheaper line reported as accepted difference' );
$GLOBALS['opts'] = array( $PR::OPTION_TOLERANCE_PERCENT => 50 );
check( 20 === $PR::tolerance_percent(), 'tolerance setting clamped to 20%' );
$GLOBALS['opts'] = array();
check( 0 === $PR::tolerance_percent(), 'tolerance default 0' );
check( false !== strpos( $src, 'Mobo_Core_Order_Price_Review::evaluate_lines( $expected, $remote, $tolerance, $accepted )' ), 'purchase guard uses the new decision before Checkout/Wallet' );
check( false !== strpos( $src, "'priceReviewAcknowledged'" ), 'admin resend with acknowledged fingerprint kept' );
$lines = $PR::describe_mismatches( array( array( 'variantId' => '8', 'name' => 'B', 'expected' => '50000', 'remote' => '52000', 'reason' => 'remote_higher' ) ), 'IRT' );
check( false !== strpos( $lines[0], 'بیشتر' ), 'admin note names "Source is more expensive"' );

/* price review re-check */
$cv = new $V();
$o = new WC_Order( 501, array( mobo_item( 10, 11, 1, 77 ) ), array( '_mobo_order_price_review_items' => array( array( 'variantId' => '77', 'expected' => '125000', 'remote' => '130000' ) ) ) );
check( false === call( $cv, 'price_review_now_acceptable', $o ), 'held at 130000 > 125000 and no newer synced price -> stays held' );
$GLOBALS['live_price'][11] = 124000;
check( true === call( $cv, 'price_review_now_acceptable', $o ), 'later sync: Source 124000 <= 125000 -> re-check triggers' );
$GLOBALS['live_price'][11] = 130000;
$GLOBALS['opts'][ $PR::OPTION_TOLERANCE_PERCENT ] = 5;
check( true === call( $cv, 'price_review_now_acceptable', $o ), 'tolerance raised to 5% -> 130000 acceptable for 125000' );
$GLOBALS['opts'] = array(); $GLOBALS['live_price'] = array();
$o2 = new WC_Order( 502, array( mobo_item( 10, 11, 1, 77 ) ), array( '_mobo_order_price_review_items' => array( array( 'variantId' => '77', 'expected' => '125000', 'remote' => '120000' ) ) ) );
check( true === call( $cv, 'price_review_now_acceptable', $o2 ), 'order held before the update for a CHEAPER Source price is released automatically' );

/* ------------------------------------------------------------------ */
echo "\n[3] optional Mobo cart validation fails open (finding 3)\n";
$GLOBALS['opts'] = array( 'mobo_core_checkout_mobo_cart_lock_wait_seconds' => 0 );
$GLOBALS['locked'] = true;
$cv = new $V();
$r = call( $cv, 'validate_mobo_cart_api', array( array( 'portalVariantId' => 5, 'quantity' => 1, 'name' => 'X', 'productGuid' => 'g', 'variantGuid' => '' ) ) );
check( array() === $r && 'cart_lock_failed' === ( $GLOBALS['opts']['mobo_core_checkout_mobo_cart_last_fail_open']['stage'] ?? '' ), 'shared cart lock busy -> checkout continues (recorded as fail-open)' );
$GLOBALS['locked'] = false;
foreach ( array( 'login_failed', 'cart_clear_failed', 'session_changed', 'add_transport', 'snapshot_transport', 'identity_incomplete' ) as $stage ) {
	check( false !== strpos( $src, "mobo_cart_validation_failed_open( '" . $stage . "'" ), "stage $stage fails open" );
}
check( false !== strpos( $src, "array( 'mobo_core_mobo_cart_item_unavailable', 'mobo_core_mobo_cart_add_rejected' )" ), 'explicit Source answers (unavailable / rejected) still block' );
check( false !== strpos( $src, '$compare_errors = $this->compare_mobo_snapshot_with_items( $snapshot, $items );' ), 'snapshot comparison (Source cart disagrees) still blocks' );

/* ------------------------------------------------------------------ */
echo "\n[4] missing Source identity (finding 4)\n";
check( false === strpos( $src, "\$errors[] = sprintf( 'محصول «%s» شناسه product_guid معتبر ندارد.', \$name );\n\t\t\t}\n\n\t\t\tif ( \$require_guid && \$variation_id > 0" ), 'checkout no longer refuses for a missing product_guid/portal_variant_id' );
check( false !== strpos( $src, "'checkout_identity_incomplete_failed_open'" ), 'missing identity at checkout is logged' );
check( false !== strpos( $src, '$error_code = self::IDENTITY_INCOMPLETE_CODE;' ) && false !== strpos( $src, "update_meta_data( '_mobo_order_requires_review', 'yes' );\n\t\t\t\t\$order->save();\n\t\t\t\t\$brand = \$this->order_brand( \$order );\n\t\t\t\t\$order->add_order_note( 'شناسه ' . \$brand . ' یک" ), 'paid order with incomplete identity is flagged for review (no remote call)' );
$cv = new $V();
$item = mobo_item( 20, 21, 1, 0, array( Mobo_Core_Checkout_Validator::ITEM_META_PRODUCT_GUID => '' ) );
$GLOBALS['owner'] = array( 20 => 1, 21 => 1 );
$o = new WC_Order( 601, array( $item ) );
check( false === call( $cv, 'refresh_incomplete_item_identity', $o ), 'identity still missing in the catalogue -> not re-sent' );
$GLOBALS['pm'][20]['product_guid'] = 'pg-20';
$GLOBALS['pm'][21]['portal_variant_id'] = '921';
check( true === call( $cv, 'refresh_incomplete_item_identity', $o ) && 'pg-20' === $item->meta[ Mobo_Core_Checkout_Validator::ITEM_META_PRODUCT_GUID ] && 921 === (int) $item->meta[ Mobo_Core_Checkout_Validator::ITEM_META_PORTAL_VARIANT_ID ], 'after sync: only the empty fields are filled, order becomes complete' );
$GLOBALS['owner'] = array( 20 => 2, 21 => 2 );
$item2 = mobo_item( 20, 21, 1, 0 );
check( false === call( $cv, 'refresh_incomplete_item_identity', new WC_Order( 602, array( $item2 ) ) ) && 0 === (int) $item2->meta[ Mobo_Core_Checkout_Validator::ITEM_META_PORTAL_VARIANT_ID ], 'owner changed since checkout -> never re-captured' );

/* ------------------------------------------------------------------ */
echo "\n[5] ownership not yet in Custom Storage (finding 5)\n";
$GLOBALS['owner'] = array(); $GLOBALS['pm'] = array( 30 => array( 'product_guid' => 'pg-30' ), 31 => array( 'portal_variant_id' => '931' ) );
$cv = new $V();
check( true === call( $cv, 'item_has_mobo_identity_hint', 30, 31 ), 'product with Mobo identity meta is recognised although no ownership row exists' );
check( false === call( $cv, 'item_has_mobo_identity_hint', 40, 0 ), 'store-owned product (no Mobo meta) is not' );
$it = new WC_Order_Item_Product( 30, 31, 'Owner pending' );
call( $cv, 'snapshot_order_line_item_identity', $it, new WC_Product( 31 ) );
check( 'no' === $it->meta[ Mobo_Core_Checkout_Validator::ITEM_META_IS_MOBO ] && 'yes' === ( $it->meta[ Mobo_Core_Checkout_Validator::ITEM_META_OWNER_PENDING ] ?? '' ), 'checkout snapshot: is_mobo=no but owner_pending=yes (was silently "not Mobo")' );
$o = new WC_Order( 701, array( $it ) );
$scope = call( $cv, 'get_order_mobo_item_scope', $o );
check( 'owner_pending' === $scope['status'] && true === call( $cv, 'order_scope_has_mobo_items', $scope ) && false === call( $cv, 'order_scope_is_submittable', $scope ), 'order scope "owner_pending": has Mobo items, not submittable (deferred), never the non-Mobo path' );
$local = new WC_Order_Item_Product( 40, 0, 'Local' );
call( $cv, 'snapshot_order_line_item_identity', $local, new WC_Product( 40 ) );
check( '' === ( $local->meta[ Mobo_Core_Checkout_Validator::ITEM_META_OWNER_PENDING ] ?? '' ) && 'non_mobo' === call( $cv, 'get_order_mobo_item_scope', new WC_Order( 702, array( $local ) ) )['status'], 'genuine store product unchanged: non_mobo' );
check( false === call( $cv, 'resolve_owner_pending_items', $o, 1 ), 'storage still without the owner -> keep waiting' );
$GLOBALS['owner'] = array( 30 => 1, 31 => 1 );
check( true === call( $cv, 'resolve_owner_pending_items', $o, 1 ) && 'yes' === $it->meta[ Mobo_Core_Checkout_Validator::ITEM_META_IS_MOBO ] && 1 === (int) $it->meta[ Mobo_Core_Checkout_Validator::ITEM_META_CONNECTION_ID ] && 931 === (int) $it->meta[ Mobo_Core_Checkout_Validator::ITEM_META_PORTAL_VARIANT_ID ] && ! isset( $it->meta[ Mobo_Core_Checkout_Validator::ITEM_META_OWNER_PENDING ] ), 'ownership row appears -> line re-captured with its owner, order submittable' );
$GLOBALS['owner'] = array( 30 => 2, 31 => 2 );
$it3 = new WC_Order_Item_Product( 30, 31, 'Other owner', array( Mobo_Core_Checkout_Validator::ITEM_META_IDENTITY_CAPTURED => 'yes', Mobo_Core_Checkout_Validator::ITEM_META_IS_MOBO => 'no', Mobo_Core_Checkout_Validator::ITEM_META_OWNER_PENDING => 'yes' ) );
check( false === call( $cv, 'resolve_owner_pending_items', new WC_Order( 703, array( $it3 ) ), 1 ) && 'no' === $it3->meta[ Mobo_Core_Checkout_Validator::ITEM_META_IS_MOBO ], 'owner is another Connection -> left for that Connection, never re-captured here' );
check( false !== strpos( $src, "'owner_pending' === \$status ) {\n\t\t\treturn 'مالکیت یک یا چند قلم (' . \$brand . ')" ), 'clear Persian note for owner_pending orders' );

/* ------------------------------------------------------------------ */
echo "\n[6] money_contract_incompatible auto-retry (finding 6) + [9] sweep guards\n";
$GLOBALS['owner'] = array();
$cv = new $V();
$failed = new WC_Order( 801, array( mobo_item( 50, 51, 1, 951 ) ), array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'money_contract_incompatible' ) );
$GLOBALS['money_ok'] = false;
check( '' === call( $cv, 'held_order_recovery_reason', $failed, 1 ), 'provisioning still missing -> stays failed' );
$GLOBALS['money_ok'] = true;
check( 'money_contract_provisioned' === call( $cv, 'held_order_recovery_reason', $failed, 1 ), 'signed provisioning arrived -> re-queue' );
foreach ( array(
	'_mobo_order_submitted'         => array( 'yes', 'already sent' ),
	'_mobo_order_pending_remote_id' => array( 123, 'remote order id evidence' ),
	'_mobo_order_pending_token'     => array( 'tok', 'remote cart token evidence' ),
) as $k => $case ) {
	$x = new WC_Order( 802, array( mobo_item( 50, 51, 1, 951 ) ), array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'money_contract_incompatible', $k => $case[0] ) );
	check( '' === call( $cv, 'held_order_recovery_reason', $x, 1 ), 'never re-queued with ' . $case[1] . ' (no double purchase)' );
}
$x = new WC_Order( 803, array( mobo_item( 50, 51, 1, 951 ) ), array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'money_contract_incompatible', '_mobo_order_auto_recheck_count' => 3 ) );
check( '' === call( $cv, 'held_order_recovery_reason', $x, 1 ), 'at most 3 automatic re-queues per order' );
$x = new WC_Order( 804, array( mobo_item( 50, 51, 1, 951 ) ), array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'money_contract_incompatible' ) );
$x->status = 'cancelled';
check( '' === call( $cv, 'held_order_recovery_reason', $x, 1 ), 'only processing orders' );
$x = new WC_Order( 805, array( mobo_item( 50, 51, 1, 951 ) ), array( '_mobo_order_submit_status' => 'failed', '_mobo_order_last_error_code' => 'source_rejected' ) );
check( '' === call( $cv, 'held_order_recovery_reason', $x, 1 ), 'other failures (e.g. Source rejection) are never retried automatically' );
check( '' === call( $cv, 'held_order_recovery_reason', $failed, 2 ), 'another Connection never re-queues it' );
$GLOBALS['money_ok'] = false;
check( false !== strpos( $src, '$queued = $this->queue_mobo_order_submission( $order, array( \'trigger\' => \'held_order_recovery\'' ), 're-queue goes through queue_mobo_order_submission() (processing, not sent, clone guard, scope, money/connection guards)' );
check( false !== strpos( $src, '$result[\'recovery\']  = $this->maybe_run_held_order_recovery_sweep();' ), 'sweep runs inside the per-Connection order queue pass' );
check( false !== strpos( $src, "( time() - \$last ) < self::RECOVERY_SWEEP_INTERVAL" ) && 300 === Mobo_Core_Checkout_Validator::RECOVERY_SWEEP_INTERVAL && 10 === Mobo_Core_Checkout_Validator::RECOVERY_SWEEP_LIMIT && 14 === Mobo_Core_Checkout_Validator::RECOVERY_SWEEP_MAX_AGE_DAYS, 'sweep throttled (5 min) and bounded (10 orders, 14 days)' );

/* ------------------------------------------------------------------ */
echo "\n[7] recovery hold release (finding 7)\n";
$UC = 'Mobo_Core_Upgrade_Coordinator';
$GLOBALS['opts'] = array( $UC::RECOVERY_HOLD_OPTION => array( 'status' => 'rollback-unverified', 'deploymentId' => 'd1', 'failedAt' => 1700000000 ) );
check( true === $UC::should_block_lock( 'shared_mobo_cart' ), 'hold blocks Source order locks (unchanged)' );
$st = $UC::get_status();
check( true === $st['manualRecoveryHold'] && true === $st['sourceOrdersBlocked'] && 1700000000 === $st['manualRecoveryHoldSince'], 'health/REST status reports the hold, since when, and that Source orders are blocked' );
$r = $UC::release_recovery_hold( 7 );
$audit = $GLOBALS['opts'][ $UC::RELEASE_AUDIT_OPTION ] ?? array();
check( true === $r && ! isset( $GLOBALS['opts'][ $UC::RECOVERY_HOLD_OPTION ] ) && 7 === $audit['userId'] && 'd1' === $audit['hold']['deploymentId'], 'admin release removes the hold and writes an audit record' );
check( false === $UC::should_block_lock( 'shared_mobo_cart' ) && $UC::get_status()['lastHoldReleasedAt'] > 0, 'locks work again; release time visible in status' );
check( is_wp_error( $UC::release_recovery_hold( 7 ) ), 'no hold -> nothing to release' );
$ucs = file_get_contents( $inc . 'class-mobo-core-upgrade-coordinator.php' );
check( false !== strpos( $ucs, "check_admin_referer( self::RELEASE_ACTION )" ) && false !== strpos( $ucs, "current_user_can( 'manage_options' )" ) && false !== strpos( $ucs, "mobo_confirm_release" ), 'release requires manage_options, nonce and an explicit confirmation' );
check( false !== strpos( $ucs, 'فقط وقتی آزاد کنید که مطمئن هستید فایل‌های افزونه سالم و کامل است' ), 'clear Persian warning' );

/* ------------------------------------------------------------------ */
echo "\n[8] mixed cart (finding 8)\n";
$GLOBALS['opts'] = array();
$cv = new $V();
$mixed = array( 'status' => 'mixed', 'connectionIds' => array( 1 ) );
check( true === call( $cv, 'auto_order_scope_pre_payment_error', $mixed ), "default policy 'review': mixed cart is paid" );
$GLOBALS['opts']['mobo_core_mixed_cart_policy'] = 'block';
check( is_wp_error( call( $cv, 'auto_order_scope_pre_payment_error', $mixed ) ), "policy 'block': refused before payment (pre-1122 behaviour)" );
$GLOBALS['opts'] = array();
check( true === call( $cv, 'auto_order_scope_pre_payment_error', array( 'status' => 'multi_connection', 'connectionIds' => array( 1, 2 ) ) ), 'multi-Connection cart is paid (owner 2026-12-12: never block sales)' );
$GLOBALS['opts']['mobo_core_mixed_cart_policy'] = 'block';
check( true === call( $cv, 'auto_order_scope_pre_payment_error', array( 'status' => 'multi_connection', 'connectionIds' => array( 1, 2 ) ) ), "multi-Connection cart is paid even with the mixed policy 'block'" );
$GLOBALS['opts']['mobo_core_mixed_cart_policy'] = 'review';
check( false === call( $cv, 'order_scope_is_submittable', array( 'status' => 'multi_connection', 'connectionIds' => array( 1, 2 ), 'connectionId' => 0 ) ), 'multi-Connection order is never submitted automatically (no split, no partial purchase)' );
$GLOBALS['owner'] = array( 60 => 1, 61 => 1 );
$mo = new WC_Order( 901, array( mobo_item( 60, 61, 1, 961 ), new WC_Order_Item_Product( 40, 0, 'Local', array( Mobo_Core_Checkout_Validator::ITEM_META_IDENTITY_CAPTURED => 'yes', Mobo_Core_Checkout_Validator::ITEM_META_IS_MOBO => 'no' ) ) ) );
$ms = call( $cv, 'get_order_mobo_item_scope', $mo );
check( 'mixed' === $ms['status'] && false === call( $cv, 'order_scope_is_submittable', $ms ), 'mixed order is never submitted automatically (no partial purchase)' );
check( false !== strpos( $src, "array( 'multi_connection', 'invalid', 'quarantined', 'owner_pending', 'mixed' )" ), 'mixed order is flagged for manual review' );

/* ------------------------------------------------------------------ */
echo "\n[10] orders paid during the plugin database migration (finding 5, live-found window)\n";
$boot = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/mobo-core.php' );
check( false !== strpos( $boot, "MOBO_CORE_VERSION !== \$current_db_version && '' !== \$current_db_version && false === get_option( 'mobo_core_migration_order_window', false )" ), 'bootstrap records the migration window once (version change on an existing install only)' );
check( false !== strpos( $boot, "'legacyAutoOrder' =>" ) && false !== strpos( $boot, "'settingsPending' => \$connection_settings_contract_pending" ), 'window remembers the pre-upgrade auto-order switch and whether the settings cutover is pending' );
$sweep = substr( $src, strpos( $src, 'private function maybe_run_held_order_recovery_sweep()' ), strpos( $src, 'private function held_order_recovery_reason(' ) - strpos( $src, 'private function maybe_run_held_order_recovery_sweep()' ) );
check( false === strpos( $sweep, "'meta_query'" ) && false !== strpos( $sweep, "'meta_key'     => '_mobo_order_submit_status'" ), 'recovery queries avoid meta_query (silently ignored by the legacy posts order store)' );
check( strpos( $sweep, 'catch_up_migration_window_orders( $connection_id )' ) < strpos( $sweep, 'RECOVERY_SWEEP_INTERVAL' ), 'window catch-up is not delayed by the 5-minute sweep throttle' );

if ( ! defined( 'MOBO_CORE_VERSION' ) ) { define( 'MOBO_CORE_VERSION', '10.34.77' ); }
$GLOBALS['orders'] = array();
function wc_get_order( $id ) { return isset( $GLOBALS['orders'][ $id ] ) ? $GLOBALS['orders'][ $id ] : false; }
function wc_get_orders( $args ) { $GLOBALS['last_query'] = $args; return array_keys( $GLOBALS['orders'] ); }
$GLOBALS['owner'] = array( 70 => 1, 71 => 1 );
$GLOBALS['money_ok'] = false;
$GLOBALS['opts'] = array( 'mobo_core_db_version' => '10.33.67', 'mobo_core_migration_order_window' => array( 'since' => time() - 600, 'legacyAutoOrder' => true, 'settingsPending' => true ) );
$cv = new $V();
$GLOBALS['orders'] = array( 1101 => new WC_Order( 1101, array( new WC_Order_Item_Product( 70, 71, 'Window order' ) ) ) );
$r = call( $cv, 'catch_up_migration_window_orders', 1 );
check( 0 === $r['checked'] && isset( $GLOBALS['opts']['mobo_core_migration_order_window'] ), 'migration still running -> waits (window kept)' );
$GLOBALS['opts']['mobo_core_db_version'] = '10.34.77';
$r = call( $cv, 'catch_up_migration_window_orders', 1 );
$wo = $GLOBALS['orders'][1101];
check( 1 === $r['checked'] && 'failed' === $wo->get_meta( '_mobo_order_submit_status' ) && 'money_contract_incompatible' === $wo->get_meta( '_mobo_order_last_error_code' ), 'after migration: the uncaptured window order is picked up; no signed money contract yet -> failed/money_contract_incompatible (auto-retried once provisioned)' );
check( 'yes' === $wo->get_meta( '_mobo_order_window_checked' ) && ! empty( $GLOBALS['opts']['mobo_core_migration_order_window']['until'] ), 'order marked as handled; window closed at the first post-migration pass' );
check( isset( $GLOBALS['last_query']['date_created'] ) && false !== strpos( (string) $GLOBALS['last_query']['date_created'], '...' ), 'only orders created inside the window are read' );
$GLOBALS['orders'] = array();
call( $cv, 'catch_up_migration_window_orders', 1 );
check( isset( $GLOBALS['opts']['mobo_core_migration_order_window'] ) && ! empty( $GLOBALS['opts']['mobo_core_migration_order_window']['conn'][1]['final'] ) && 0 === $GLOBALS['opts']['mobo_core_migration_order_window']['conn'][1]['cursor'], 'end of the window: one final re-scan from the start before closing (per-Connection cursor)' );
call( $cv, 'catch_up_migration_window_orders', 1 );
check( ! isset( $GLOBALS['opts']['mobo_core_migration_order_window'] ), 'nothing left in the window -> marker removed' );
$GLOBALS['opts']['mobo_core_migration_order_window'] = array( 'since' => time() - 600, 'legacyAutoOrder' => false, 'settingsPending' => true );
$GLOBALS['orders'] = array( 1102 => new WC_Order( 1102, array( new WC_Order_Item_Product( 70, 71, 'Auto order was off' ) ) ) );
call( $cv, 'catch_up_migration_window_orders', 1 );
check( '' === $GLOBALS['orders'][1102]->get_meta( '_mobo_order_submit_status' ) && ! isset( $GLOBALS['opts']['mobo_core_migration_order_window'] ), 'auto order was off before the upgrade -> nothing is queued retroactively' );
$GLOBALS['opts']['mobo_core_migration_order_window'] = array( 'since' => time() - 600, 'legacyAutoOrder' => true, 'settingsPending' => true );
$GLOBALS['orders'] = array( 1103 => new WC_Order( 1103, array( new WC_Order_Item_Product( 70, 71, 'Already sent' ) ), array( '_mobo_order_submitted' => 'yes' ) ) );
call( $cv, 'catch_up_migration_window_orders', 1 );
check( '' === $GLOBALS['orders'][1103]->get_meta( '_mobo_order_submit_status' ) && 'skip' === $GLOBALS['orders'][1103]->get_meta( '_mobo_order_window_checked' ), 'an order with remote evidence is never queued again' );

/* ------------------------------------------------------------------ */
echo "\n[11] maximum age of an automatic purchase + one-time hold of legacy queued orders\n";
final class T_Date { private $t; public function __construct( $t ) { $this->t = $t; } public function getTimestamp() { return $this->t; } }
class Aged_Order extends WC_Order {
	public $created = 0; public $paid = 0;
	public function get_date_created() { return $this->created ? new T_Date( $this->created ) : null; }
	public function get_date_paid() { return $this->paid ? new T_Date( $this->paid ) : null; }
}
function aged( $id, $created, $paid = 0, $meta = array() ) {
	$o = new Aged_Order( $id, array( mobo_item( 80, 81, 1, 981 ) ), $meta );
	$o->created = $created; $o->paid = $paid;
	return $o;
}
$GLOBALS['opts'] = array();
$cv = new $V();
check( 48 === Mobo_Core_Checkout_Validator::DEFAULT_MAX_AUTO_AGE_HOURS && 48 * 3600 === call( $cv, 'max_auto_submit_age_seconds' ), 'safe default: 48 h' );
check( false === call( $cv, 'order_exceeds_auto_submit_age', aged( 1201, time() - 3600 ) ), 'order of 1 h -> bought automatically' );
check( true === call( $cv, 'order_exceeds_auto_submit_age', aged( 1202, time() - 49 * 3600 ) ), 'order of 49 h -> never bought automatically' );
check( false === call( $cv, 'order_exceeds_auto_submit_age', aged( 1203, time() - 90 * 3600, time() - 3600 ) ), 'age counts from payment when paid later (created 90 h ago, paid 1 h ago)' );
check( true === call( $cv, 'order_exceeds_auto_submit_age', aged( 1204, 0 ) ), 'unknown age -> held (fails closed to the administrator)' );
check( false === call( $cv, 'order_exceeds_auto_submit_age', aged( 1205, time() - 200 * 3600, 0, array( '_mobo_order_stale_override' => array( 'userId' => 1, 'at' => time() ) ) ) ), 'administrator release overrides the age limit' );
$GLOBALS['opts'][ Mobo_Core_Checkout_Validator::OPTION_MAX_AUTO_AGE_HOURS ] = 2000;
check( 720 * 3600 === call( $cv, 'max_auto_submit_age_seconds' ), 'setting clamped to 30 days' );
$GLOBALS['opts'] = array();

$h = aged( 1210, time() - 60 * 3600, 0, array( '_mobo_order_submit_status' => 'queued', '_mobo_order_submit_queued' => 'yes' ) );
call( $cv, 'hold_stale_order', $h, 'max_age', 'test' );
check( 'held_stale' === $h->get_meta( '_mobo_order_submit_status' ) && 'yes' === $h->get_meta( '_mobo_order_requires_review' ) && '' === $h->get_meta( '_mobo_order_submit_queued' ) && isset( $GLOBALS['opts'][ Mobo_Core_Checkout_Validator::STALE_INDEX_OPTION ][1210] ), 'hold: status held_stale, review flag, queue marker removed, listed in the admin notice' );

$GLOBALS['orders'] = array(
	1301 => aged( 1301, time() - 72 * 3600, 0, array( '_mobo_order_submit_status' => 'queued', '_mobo_order_submit_queued_at' => time() - 30 * 3600 ) ),
	1302 => aged( 1302, time() - 72 * 3600, 0, array( '_mobo_order_submit_status' => 'queued', '_mobo_order_submit_queued_at' => time() - 3600 ) ),
	1303 => aged( 1303, time() - 50 * 3600, 0, array( '_mobo_order_submit_status' => 'queued' ) ),
	1304 => aged( 1304, time() - 72 * 3600, 0, array( '_mobo_order_submit_status' => 'queued', '_mobo_order_pending_remote_id' => 55 ) ),
	1305 => aged( 1305, time() - 72 * 3600, 0, array( '_mobo_order_submit_status' => 'queued', '_mobo_order_submitted' => 'yes' ) ),
);
$r = call( $cv, 'maybe_hold_legacy_stale_queued_orders' );
check( 'held_stale' === $GLOBALS['orders'][1301]->get_meta( '_mobo_order_submit_status' ), 'legacy order queued 30 h ago -> held' );
check( 'queued' === $GLOBALS['orders'][1302]->get_meta( '_mobo_order_submit_status' ), 'queued 1 h ago -> left to the normal path (still under the age guard)' );
check( 'held_stale' === $GLOBALS['orders'][1303]->get_meta( '_mobo_order_submit_status' ), 'no queued time -> order date (50 h) decides -> held' );
check( 'queued' === $GLOBALS['orders'][1304]->get_meta( '_mobo_order_submit_status' ) && 'queued' === $GLOBALS['orders'][1305]->get_meta( '_mobo_order_submit_status' ), 'orders with remote evidence / already sent are left to reconciliation (never a new purchase)' );
check( 2 === $r['held'] && false !== get_option( Mobo_Core_Checkout_Validator::STALE_HOLD_DONE_OPTION, false ), 'one-time: marked done after the scan' );
$GLOBALS['orders'][1306] = aged( 1306, time() - 99 * 3600, 0, array( '_mobo_order_submit_status' => 'queued' ) );
$r = call( $cv, 'maybe_hold_legacy_stale_queued_orders' );
check( 0 === $r['held'] && 'queued' === $GLOBALS['orders'][1306]->get_meta( '_mobo_order_submit_status' ), 'never runs twice (later orders are handled by the age guard at submission)' );

check( false !== strpos( $src, "if ( 'admin_manual_retry' !== \$trigger && \$this->order_exceeds_auto_submit_age( \$order ) ) {" ) && strpos( $src, 'order_exceeds_auto_submit_age( $order ) ) {' ) < strpos( $src, "\$order->update_meta_data( '_mobo_order_submit_status', 'running' );" ), 'age guard sits in submit_order_to_mobo() before the running checkpoint: every automatic path (queue, legacy meta queue, recovery sweep, migration/update catch-ups) is covered' );
check( false !== strpos( $src, "array( 'failed', 'aborted', 'price_review', 'blocked_clone', 'held_stale', 'dismissed_stale', 'held_refunded', self::COMPLETED_REVIEW_STATUS, self::ADDRESS_HOLD_STATUS, self::UNPAID_REVIEW_STATUS )" ), 'processor never revives held/dismissed old orders (or completed-review orders) from a queue row' );
check( false !== strpos( $src, "min( self::RECOVERY_SWEEP_MAX_AGE_DAYS * DAY_IN_SECONDS, \$this->max_auto_submit_age_seconds() )" ), 'recovery sweep never looks past the age limit' );
check( false !== strpos( $src, "check_admin_referer( \$action . '_' . \$order_id );" ) && false !== strpos( $src, "current_user_can( 'manage_woocommerce' )" ) && false !== strpos( $src, "'_mobo_order_stale_override', array( 'userId' => get_current_user_id(), 'at' => time() )" ), 'admin send/dismiss: capability, per-order nonce, audited override' );

/* ------------------------------------------------------------------ */
echo "\n[12] batch B2: money and lost-purchase paths\n";
final class Mobo_Core_Network_Resilience {
	public static $calls = array();
	public static function record_failure( $d, $f ) { self::$calls[] = 'failure:' . ( $f['status'] ?? '' ); return true; }
	public static function record_success( $d ) { self::$calls[] = 'success'; return true; }
	public static function classify_http_status( $code, $ra = '' ) { return array( 'status' => $code ); }
}
$cv = new $V();
foreach ( array( 400 => array(), 401 => array(), 404 => array(), 409 => array(), 500 => array( 'failure:500' ), 503 => array( 'failure:503' ), 429 => array( 'failure:429' ), 408 => array( 'failure:408' ), 200 => array( 'success' ) ) as $code => $want ) {
	Mobo_Core_Network_Resilience::$calls = array();
	call( $cv, 'record_storefront_http_status', $code, '' );
	check( $want === Mobo_Core_Network_Resilience::$calls, "B2-1: HTTP $code -> " . ( empty( $want ) ? 'circuit untouched (normal business reply)' : implode( ',', $want ) ) );
}
foreach ( array( 'login_failed', 'cart_clear_failed', 'cart_snapshot_failed', 'cart_lock_busy', 'cart_add_transport', 'money_contract_pending', 'connection_not_provisioned' ) as $c ) {
	check( false !== strpos( $src, "defer_mobo_order_submission( \$order, '$c'" ), "B2-1/item 6: $c is deferred with backoff, never terminal 'failed'" );
}
foreach ( array( 'login_failed', 'cart_clear_failed', 'cart_snapshot_failed', 'cart_lock_failed' ) as $c ) {
	check( false === strpos( $src, "fail_mobo_order_submission( \$order, '$c'" ), "B2-1: no terminal failure for $c" );
}
check( strpos( $src, "'cart_snapshot_failed', 'خواندن" ) < strpos( $src, "persist_order_remote_checkpoint( \$order, 'checkout_prepared'" ), 'every new deferral happens before the first remote checkpoint (no Source order can exist yet)' );
check( false !== strpos( $src, "if ( ! empty( \$money_status['requiresReprovision'] ) ) {" ), 'item 6: only a not-yet-provisioned contract defers; a real unit incompatibility still fails for the administrator' );

$m = call( $cv, 'persian_submission_message', 'login_failed', 'Mobo storefront HTTP transport failed.' );
check( 'ورود به حساب منبع انجام نشد' === $m, 'admin text: Persian label only (UI audit 2: raw code stays in the technical details), English detail kept out of the note (' . $m . ')' );
$m = call( $cv, 'persian_submission_message', 'order_currency_mismatch', 'ارز ثبت‌شده روی سفارش با ارز فعلی فروشگاه یکسان نیست؛ خرید موبو متوقف شد.' );
check( false === strpos( $m, 'order_currency_mismatch' ) && false !== strpos( $m, ' — ' ), 'a Persian detail is appended' );
check( 'خطا در ثبت سفارش در منبع' === call( $cv, 'persian_submission_message', 'something_new', '' ), 'unknown codes still get a Persian label (no raw code)' );

/* B2-4 post-Checkout verification */
$items_v = array( array( 'portalVariantId' => 77, 'quantity' => 2 ), array( 'portalVariantId' => 78, 'quantity' => 1 ) );
$snap    = array( 'cart' => array( 'total' => '300000', 'items' => array( array( 'product' => array( 'variant' => array( 'id' => 77, 'price' => '100000' ) ), 'quantity' => 2 ), array( 'product' => array( 'variant' => array( 'id' => 78, 'price' => '100000' ) ), 'quantity' => 1 ) ) ) );
$ship    = array( 'shippings' => array( array( 'id' => 5, 'price' => '20000' ) ) );
$line    = static function ( $vid, $qty, $price ) { return array( 'product' => array( 'variant' => array( 'id' => $vid, 'price' => $price ) ), 'quantity' => $qty ); };
$ok      = call( $cv, 'verify_payment_details_against_snapshot', array( 'total' => '320000', 'items' => array( $line( 77, 2, '100000' ), $line( 78, 1, '100000' ) ) ), $snap, $items_v, 5, $ship );
check( '' === $ok['mismatch'] && $ok['linesChecked'] && $ok['totalChecked'], 'identical lines, total = cart + shipping -> pay' );
$r = call( $cv, 'verify_payment_details_against_snapshot', array( 'items' => array( $line( 77, 3, '100000' ), $line( 78, 1, '100000' ) ) ), $snap, $items_v, 5, $ship );
check( 0 === strpos( $r['mismatch'], 'quantity_differs' ), 'shared-cart interference: quantity changed -> Wallet not sent' );
$r = call( $cv, 'verify_payment_details_against_snapshot', array( 'items' => array( $line( 77, 2, '100000' ), $line( 78, 1, '100000' ), $line( 99, 1, '5000' ) ) ), $snap, $items_v, 5, $ship );
check( 'items_differ' === $r['mismatch'], 'foreign item added to the shared cart -> Wallet not sent' );
$r = call( $cv, 'verify_payment_details_against_snapshot', array( 'items' => array( $line( 77, 2, '110000' ), $line( 78, 1, '100000' ) ) ), $snap, $items_v, 5, $ship );
check( 0 === strpos( $r['mismatch'], 'price_increased' ), 're-priced at Checkout -> Wallet not sent' );
$r = call( $cv, 'verify_payment_details_against_snapshot', array( 'items' => array( $line( 77, 2, '90000' ), $line( 78, 1, '100000' ) ) ), $snap, $items_v, 5, $ship );
check( '' === $r['mismatch'], 'cheaper at Checkout -> pay' );
$r = call( $cv, 'verify_payment_details_against_snapshot', array( 'total' => '350001' ), $snap, $items_v, 5, $ship );
check( 'total_exceeds_verified_cart_plus_shipping' === $r['mismatch'], 'total above cart + shipping -> Wallet not sent' );
$r = call( $cv, 'verify_payment_details_against_snapshot', array( 'id' => 9 ), $snap, $items_v, 5, $ship );
check( '' === $r['mismatch'] && ! $r['linesChecked'] && ! $r['totalChecked'], 'Details without lines/total: nothing to compare (logged as unverified)' );
check( strpos( $src, 'verify_payment_details_against_snapshot( $payment_details, $snapshot, $items, $shipping_id, $shippings_json )' ) < strpos( $src, "'cart_wallet_payment' ), \$payment_payload" ), 'check runs before the Wallet POST' );

/* B2-5 restore detector */
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mobo-cb-' . getmypid();
@mkdir( $tmp );
function wp_upload_dir( $a = null, $b = false ) { return array( 'basedir' => $GLOBALS['tmpdir'], 'error' => false ); }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
function trailingslashit( $s ) { return rtrim( $s, '/\\' ) . '/'; }
function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
$GLOBALS['tmpdir'] = $tmp;
$GLOBALS['opts'] = array();
$cv = new $V();
call( $cv, 'record_submission_in_ledger', 4001, 9001 );
call( $cv, 'record_submission_in_ledger', 4002, 9002 );
check( 9001 === call( $cv, 'ledger_mobo_order_id', 4001 ) && 2 === (int) $GLOBALS['opts'][ Mobo_Core_Checkout_Validator::LEDGER_SEQ_OPTION ], 'successful purchases are written to the ledger outside the database (and the DB sequence)' );
check( false === call( $cv, 'restore_hold_active' ), 'database in step with the ledger -> no hold' );
$GLOBALS['opts'][ Mobo_Core_Checkout_Validator::LEDGER_SEQ_OPTION ] = 1; // DB restored from an older backup
check( true === call( $cv, 'restore_hold_active' ) && false !== get_option( Mobo_Core_Checkout_Validator::RESTORE_HOLD_OPTION, false ), 'database behind the ledger (restored from backup) -> all automatic purchases paused' );
check( false !== strpos( $src, "\$result['status']    = 'restore_hold';" ) && false !== strpos( $src, "'already_bought_per_ledger'" ), 'processor pauses; an order recorded in the ledger is never bought again (not even by a manual retry)' );
array_map( 'unlink', glob( $tmp . '/mobo-core/order-payment-guards/*' ) ?: array() );

/* B2-2 paid statuses */
$po = new WC_Order( 4101, array() );
$po->status = 'completed';
check( false === call( $cv, 'order_status_allows_submission', $po ), 'completed by the administrator (manual) -> never auto-bought' );
$po->meta['_mobo_order_paid_trigger'] = 'payment_complete';
check( true === call( $cv, 'order_status_allows_submission', $po ), 'completed by a payment (auto-complete plugin) and never sent -> bought' );
$po->status = 'processing';
check( true === call( $cv, 'order_status_allows_submission', $po ), 'processing -> bought (unchanged)' );
check( false !== strpos( $src, "add_action( 'woocommerce_payment_complete', array( \$this, 'handle_payment_complete' ), 20, 1 );" ), 'queued on woocommerce_payment_complete' );
check( false !== strpos( $src, "'aborted' === sanitize_key( (string) \$order_object->get_meta( '_mobo_order_submit_status', true ) )" ), 'a return to processing clears "aborted" (no remote evidence only)' );

/* B2-3 refunds */
check( false !== strpos( $src, "(float) \$line_item->get_quantity() + ( method_exists( \$order, 'get_qty_refunded_for_item' ) ? (float) \$order->get_qty_refunded_for_item( \$item_id ) : 0.0 )" ), 'purchase quantity is net of refunded units' );
check( false !== strpos( $src, "(float) \$order->get_total_refunded() > 0" ) && strpos( $src, 'get_total_refunded() > 0' ) < strpos( $src, "\$order->update_meta_data( '_mobo_order_submit_status', 'running' );" ), 'a (partly) refunded order is held for review before any purchase (automatic triggers)' );

/* B2-6 .. 11 wiring */
check( false !== strpos( $src, 'return self::irreversible_timeout( max( $timeout, 30 ), ' ), 'B2-6: Checkout/Wallet use a >= 30 s timeout' );
check( false !== strpos( $src, '$remote_id = $this->discover_remote_order_id_from_token( $order, $token );' ), 'B2-6: token-only uncertain orders discover the remote id (read-only)' );
check( false !== strpos( $src, '$this->schedule_uncertain_reconciliation_retry( $order, $reconciled );' ), 'B2-6: reconciliation retried with backoff after a breaker window, bounded' );
check( false !== strpos( $src, "if ( \$pending_remote_id <= 0 && '' !== \$pending_token && class_exists( 'Mobo_Core_Connection_Context' ) ) {" ), 'B2-6: admin "verified absent" retry looks the order up by token before any new Checkout' );
check( false !== strpos( $src, "'payment_guard_present'" ), 'B2-8: a leftover payment guard marks the order uncertain (retry button) instead of an endless silent uncertain' );
check( false !== strpos( $src, "time() + 60 );\n\t\t\t\t}\n\t\t\t\tcontinue;" ), 'B2-8: busy rows get a backoff and stop holding the head of the queue' );
check( false !== strpos( file_get_contents( $inc . 'class-mobo-core-connection-settings.php' ), 'self::$last_read_failed = true;' ) && false !== strpos( $src, "'status_processing_settings_read_failed'" ), 'B2-9: a settings read error is not cached as "off"; the order keeps a queue entry' );
check( false !== strpos( $src, "'mobo_core_order_submission_superseded', 'این سفارش هم‌زمان توسط اجرای دیگری در ' . self::source_brand( \$expected_connection_id ) . ' ثبت شد.'" ), 'B2-10: a second runner no longer reports success' );
check( false !== strpos( $src, "'ارسال دستی به ' . \$this->order_brand( \$order ) . ' انجام نشد: ' . \$this->persian_submission_message(" ), 'B2-10: admin retry errors leave a note' );
check( false !== strpos( $src, "static \$in_owner_context = false;" ), "B2-10: admin \"in queue\" check uses the order's Connection" );
check( false !== strpos( $src, "add_action( 'woocommerce_order_refunded', array( \$this, 'handle_order_refunded' ), 20, 2 );" ) && false !== strpos( $src, "'cancelled', 'refunded' ), true ) ) {\n\t\t\t\$this->flag_sent_order_changed_after_submission(" ), 'B2-11: cancel/refund after submission -> review flag + cancel note' );
check( false !== strpos( file_get_contents( $inc . 'class-mobo-core-health-reporter.php' ), "'orderSubmissionOutcomes' => get_option( 'mobo_core_order_outcome_counters', array() )" ), 'B2-1: outcome counters reported in health' );
/* found live: the address/location preflight (Backend) answering 503 made the order terminal "failed" */
check( true === call( $cv, 'preflight_error_is_outage', new WP_Error( 'mobo_core_payload_http_error', 'Portal API POST returned HTTP 503.' ) ), 'location service HTTP 503 -> outage (deferred)' );
check( true === call( $cv, 'preflight_error_is_outage', new WP_Error( 'mobo_core_dependency_backoff', 'x' ) ) && true === call( $cv, 'preflight_error_is_outage', new WP_Error( 'x', 'y', array( 'status' => 429 ) ) ), 'network backoff / 429 -> outage' );
check( false === call( $cv, 'preflight_error_is_outage', new WP_Error( 'mobo_core_order_city_unmapped', 'شهر سفارش نگاشت نشده است.' ) ) && false === call( $cv, 'preflight_error_is_outage', new WP_Error( 'x', 'Portal API POST returned HTTP 400.' ) ), 'a definitive address problem / 400 stays a failure for the administrator' );
check( false !== strpos( $src, "defer_mobo_order_submission( \$order, 'location_service_unavailable'" ), 'outage of the location service defers with backoff' );

/* ------------------------------------------------------------------ */
echo "\n[13] problem registry: order dead ends reported (order id only) and resolved\n";
/** Recording stand-in (the real registry is covered by problem-report-test.php). */
final class Mobo_Core_Problem_Report {
	public static $log = array();
	public static function record( $code, $args ) { self::$log[] = array( 'record', $code, $args ); return sha1( $code ); }
	public static function resolve( $code, $key, $cid = 0 ) { self::$log[] = array( 'resolve', $code, (string) $key ); return 1; }
	public static function records( $code ) { return array_values( array_filter( self::$log, function ( $e ) use ( $code ) { return 'record' === $e[0] && $code === $e[1]; } ) ); }
	public static function resolved( $key ) { return array_values( array_map( function ( $e ) { return $e[1]; }, array_filter( self::$log, function ( $e ) use ( $key ) { return 'resolve' === $e[0] && (string) $key === $e[2]; } ) ) ); }
}
Mobo_Core_Problem_Report::$log = array(); // the class is hoisted: earlier sections recorded too
$GLOBALS['opts'] = array();
$cv = new $V();
$pii_keys = '/name|phone|mobile|email|address|city|postcode|billing|shipping|customer|recipient/i';
$no_pii = function ( $args ) use ( $pii_keys ) {
	foreach ( array_keys( $args['data'] ) as $k ) {
		if ( preg_match( $pii_keys, $k ) ) { return false; }
	}
	return true;
};
$o = new WC_Order( 5001, array( mobo_item( 80, 81, 1, 981 ) ), array( '_mobo_order_submit_attempted_at' => 1700000000 ) );
call( $cv, 'record_order_outcome', $o, 'uncertain', 'checkout_timeout', 'timeout' );
$r = Mobo_Core_Problem_Report::records( 'order_uncertain_unpaid' );
check( 1 === count( $r ) && 'order' === $r[0][2]['scope'] && 'order' === $r[0][2]['object_type'] && 5001 === $r[0][2]['object_id'] && 'error' === $r[0][2]['severity'], 'uncertain outcome -> order_uncertain_unpaid (error, scope order, object = order id)' );
check( 5001 === $r[0][2]['data']['orderId'] && 'checkout_timeout' === $r[0][2]['data']['errorCode'] && $no_pii( $r[0][2] ), '...data: order id + technical code only, no personal keys' );
call( $cv, 'record_order_outcome', new WC_Order( 5002, array() ), 'failed', 'wallet_insufficient', 'x' );
check( 1 === count( Mobo_Core_Problem_Report::records( 'order_failed' ) ) && 5002 === Mobo_Core_Problem_Report::records( 'order_failed' )[0][2]['object_id'], 'terminal failure -> order_failed' );

$h = aged( 5003, time() - 60 * 3600, 0, array( '_mobo_order_submit_status' => 'queued' ) );
call( $cv, 'hold_stale_order', $h, 'max_age', 'test' );
$r = Mobo_Core_Problem_Report::records( 'order_held_stale' );
check( 1 === count( $r ) && 5003 === $r[0][2]['object_id'] && 'warn' === $r[0][2]['severity'] && 'max_age' === $r[0][2]['data']['reason'], 'old order held -> order_held_stale (warn)' );

if ( ! function_exists( 'wp_mail' ) ) { function wp_mail() { return true; } }
if ( ! function_exists( 'get_bloginfo' ) ) { function get_bloginfo( $k = '' ) { return 'shop'; } }
$po = new WC_Order( 5004, array() );
try {
	call( $cv, 'mark_order_price_review', $po, array( array( 'variantId' => '981', 'name' => 'Shirt for Ali 09121234567', 'expected' => '100', 'remote' => '150', 'reason' => 'higher' ) ), 'IRT', 'fp' );
} catch ( Throwable $e ) { /* notice/e-mail helpers of the stand-in environment are not under test */ }
$r = Mobo_Core_Problem_Report::records( 'order_price_review_held' );
check( 1 === count( $r ) && 5004 === $r[0][2]['object_id'] && array( '981' ) === $r[0][2]['data']['variantIds'] && array( 'higher' ) === $r[0][2]['data']['reasons'] && false === strpos( json_encode( $r[0][2] ), 'Ali' ), 'price review held -> order_price_review_held (variant ids + reasons, no item names)' );

unset( $GLOBALS['opts'][ Mobo_Core_Checkout_Validator::RESTORE_HOLD_OPTION ] );
call( $cv, 'record_submission_in_ledger', 5005, 9005 );
$GLOBALS['opts'][ Mobo_Core_Checkout_Validator::LEDGER_SEQ_OPTION ] = 0;
call( $cv, 'restore_hold_active' );
$r = Mobo_Core_Problem_Report::records( 'order_restore_hold' );
check( 1 === count( $r ) && 'site' === $r[0][2]['object_type'] && 'queue' === $r[0][2]['scope'] && ! isset( $r[0][2]['object_id'] ), 'restore hold -> order_restore_hold (site-level, scope queue)' );
call( $cv, 'restore_hold_active' );
check( 1 === count( Mobo_Core_Problem_Report::records( 'order_restore_hold' ) ), '...recorded once when the hold starts, not on every worker pass' );
array_map( 'unlink', glob( $tmp . '/mobo-core/order-payment-guards/*' ) ?: array() );

Mobo_Core_Problem_Report::$log = array();
call( $cv, 'resolve_order_problems', 5001 );
check( Mobo_Core_Checkout_Validator::ORDER_PROBLEM_CODES === Mobo_Core_Problem_Report::resolved( '5001' ) && 17 === count( Mobo_Core_Checkout_Validator::ORDER_PROBLEM_CODES ), 'resolve_order_problems() resolves every order code for that order id' );
check( false !== strpos( $src, "\t\t\$this->resolve_order_problems( \$order );\n\t\t\$order->update_meta_data( '_mobo_order_submitted', 'yes' );" ), 'resolved when the order is bought (success)' );
check( false !== strpos( $src, "\$order->delete_meta_data( '_mobo_order_last_error' );\n\t\t\$order->save();\n\t\t\$this->resolve_order_problems( \$order );" ), 'resolved when the order is queued again (admin retry, price re-check, stale release, owner proven)' );
check( 2 === substr_count( $src, "\$this->forget_stale_index( absint( \$order->get_id() ) );\n\t\t\$this->resolve_order_problems( \$order );" ), 'resolved when the administrator sends or dismisses a held old order' );
check( false !== strpos( $src, "\$this->resolve_order_problems( absint( \$order_id ) );\n\t\t\treturn;" ), 'resolved when the order is cancelled/refunded' );
check( false !== strpos( $src, "Mobo_Core_Problem_Report::resolve( 'order_restore_hold', 'site' );" ), 'restore hold resolved when the administrator releases it' );
check( false !== strpos( $src, "'order_blocked_clone'," ) && false !== strpos( $src, "'order_blocked_scope'," ), 'clone-guard and blocked-scope (mixed/multi/quarantine/invalid) holds reported too' );

/* ------------------------------------------------------------------ */
echo "\n[14] B2-7 remote order exists but unpaid; B2-8 poison rows\n";
function pcall( $obj, $method, ...$args ) {
	$m = new ReflectionMethod( 'Mobo_Core_Checkout_Validator', $method );
	$m->setAccessible( true );
	return $m->invokeArgs( $obj, $args );
}
class Addr_Order extends WC_Order {
	public $city = 'Tehran'; public $addr = 'Street 1';
	public function get_billing_city() { return $this->city; }
	public function get_billing_address_1() { return $this->addr; }
}
$ao = new Addr_Order( 6001, array() );
$fp1 = call( $cv, 'order_address_fingerprint', $ao );
$ao->addr = 'Street 2';
check( 64 === strlen( $fp1 ) && $fp1 !== call( $cv, 'order_address_fingerprint', $ao ), 'address fingerprint changes when the address changes' );
check( false !== strpos( $src, '$reuse_contact    = is_array( $contact_preflight ) && \'\' !== (string) $address_fingerprint && hash_equals( (string) $address_fingerprint, $this->order_address_fingerprint( $fresh ) );' )
	&& false !== strpos( $src, '$this->validate_order_before_wallet_payment( $order_id, $business_snapshot, $shipping_id, $shippings_json, $contact_preflight, $address_fingerprint );' ),
	'final pre-Wallet check reuses the pre-Checkout location when the address is unchanged (no second resolver call)' );

class Balance_CV extends Mobo_Core_Checkout_Validator {
	public $bal = null;
	public function get_mobo_wallet_balance() { if ( $this->bal instanceof Exception ) { throw $this->bal; } return $this->bal; }
}
$GLOBALS['opts'] = array();
$bcv  = new Balance_CV();
$snap = array( 'cart' => array( 'total' => '1000000' ) );
Mobo_Core_Problem_Report::$log = array();
$bcv->bal = 50000;
$r = pcall( $bcv, 'wallet_balance_shortfall', $snap );
check( $r['checked'] && $r['short'], 'balance clearly short under either unit reading (50,000 x 10 < 1,000,000) -> short' );
pcall( $bcv, 'report_wallet_balance_check', $r );
check( 1 === count( Mobo_Core_Problem_Report::records( 'wallet_balance_low' ) ) && 'site' === Mobo_Core_Problem_Report::records( 'wallet_balance_low' )[0][2]['object_type'], '...reported once as wallet_balance_low (site-level)' );
$bcv->bal = 150000;
$r = pcall( $bcv, 'wallet_balance_shortfall', $snap );
check( $r['checked'] && ! $r['short'], 'balance that may suffice in the other unit (150,000) -> not short (the unit is unverified; never block a sale on a guess)' );
pcall( $bcv, 'report_wallet_balance_check', $r );
check( in_array( 'wallet_balance_low', Mobo_Core_Problem_Report::resolved( 'site' ), true ), '...and wallet_balance_low resolved' );
$bcv->bal = new WP_Error( 'mobo_core_wallet_balance_http_error', 'x' );
$r1 = pcall( $bcv, 'wallet_balance_shortfall', $snap );
$bcv->bal = new RuntimeException( 'boom' );
$r2 = pcall( $bcv, 'wallet_balance_shortfall', $snap );
$bcv->bal = 1;
$r3 = pcall( $bcv, 'wallet_balance_shortfall', array( 'cart' => array() ) );
check( ! $r1['short'] && ! $r1['checked'] && ! $r2['short'] && 'balance_exception' === $r2['reason'] && ! $r3['short'] && 'cart_total_unreadable' === $r3['reason'], 'balance read error / exception / unreadable cart total -> never blocks the purchase' );
check( strpos( $src, "\$balance_check = \$this->wallet_balance_shortfall( \$snapshot );" ) > strpos( $src, '$price_guard = $this->enforce_source_price_match_before_checkout(' )
	&& strpos( $src, "\$balance_check = \$this->wallet_balance_shortfall( \$snapshot );" ) < strpos( $src, "persist_order_remote_checkpoint( \$order, 'checkout_prepared'" )
	&& false !== strpos( $src, "defer_mobo_order_submission( \$order, 'wallet_balance_insufficient'," ), 'short balance defers BEFORE Checkout (no remote order is created)' );

/* "I cancelled remote order #X on the Source" */
$GLOBALS['opts'] = array();
$uo = new WC_Order( 6101, array( mobo_item( 80, 81, 1, 981 ) ), array( '_mobo_order_submit_status' => 'uncertain', '_mobo_order_pending_remote_id' => 777, '_mobo_order_pending_token' => 'tok', '_mobo_order_pending_stage' => 'shipping_applied', '_mobo_order_submit_attempted' => 'yes' ) );
$GLOBALS['orders'][6101] = $uo;
$box = substr( $src, strpos( $src, '$pending_remote_order_id = absint( $order->get_meta( \'_mobo_order_pending_remote_id\', true ) );' ), 4000 );
$box = substr( $box, 0, strpos( $box, 'return $state;' ) );
check( false !== strpos( $box, "\$state['remoteOrderId'] = \$pending_remote_order_id;" ) && false !== strpos( $box, "'بررسی دوباره پرداخت در ' . \$brand" ) && false === strpos( $box, "requiresVerifiedAbsent'] = true" ), 'order box: remote order unpaid -> "re-check payment" + "I cancelled it on the Source" (no misleading "verified absent" retry)' );
check( false !== strpos( $src, "\$this->render_box_action( 'mobo_core_confirm_remote_cancelled', \$order_id," ) && false !== strpos( $src, 'data-mobo-name="remote_order_id" data-mobo-required="1"' ) && false !== strpos( $src, 'data-mobo-name="mobo_confirm" value="1" data-mobo-required="1"' ), 'cancel action asks for the remote order number and a confirmation (no nested form)' );
$bad = call( $cv, 'confirm_remote_order_cancelled', $uo, 778, 1 );
check( is_wp_error( $bad ) && 'mobo_core_remote_id_mismatch' === $bad->get_error_code() && 777 === absint( $uo->get_meta( '_mobo_order_pending_remote_id' ) ), 'typed remote id must equal the durable one (nothing changes otherwise)' );
Mobo_Core_Problem_Report::$log = array();
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
$GLOBALS['wpdb'] = new Lock_WPDB();
$GLOBALS['opts']['mobo_core_mobo_order_submission_queue'] = array( '6101' => array( 'orderId' => 6101, 'queueToken' => 'tok6101', 'queuedAt' => time(), 'context' => array() ) );
$ok = call( $cv, 'confirm_remote_order_cancelled', $uo, 777, 1 );
check( ! isset( get_option( 'mobo_core_mobo_order_submission_queue', array() )['6101'] ), '...its leftover queue row is retired, so the order box offers the retry at once (found live)' );
unset( $GLOBALS['wpdb'] );
check( true === $ok && 'failed' === $uo->get_meta( '_mobo_order_submit_status' ) && '' === $uo->get_meta( '_mobo_order_pending_remote_id' ) && '' === $uo->get_meta( '_mobo_order_pending_token' ) && 777 === $uo->get_meta( '_mobo_order_remote_cancelled' )['remoteOrderId'], 'confirmed: remote identity retired (audited), order is "failed" so the normal retry may buy it again' );
check( 'none' === call( $cv, 'get_order_submission_attempt_state', $uo ) && in_array( 'order_uncertain_unpaid', Mobo_Core_Problem_Report::resolved( '6101' ), true ), '...attempt state cleared; the open problem is resolved' );
$sent = new WC_Order( 6102, array(), array( '_mobo_order_submitted' => 'yes', '_mobo_order_id' => 5, '_mobo_order_pending_remote_id' => 5 ) );
check( is_wp_error( call( $cv, 'confirm_remote_order_cancelled', $sent, 5, 1 ) ), 'never for an order already bought and paid' );
check( false !== strpos( $src, "add_action( 'admin_post_mobo_core_confirm_remote_cancelled', array( \$this, 'handle_admin_confirm_remote_cancelled' ) );" ) && false !== strpos( $src, "check_admin_referer( 'mobo_core_confirm_remote_cancelled_' . \$order_id );" ) && false !== strpos( $src, "if ( empty( \$_POST['mobo_confirm'] ) ) {" ), 'admin action: manage_woocommerce + per-order nonce + confirmation checkbox' );
check( false === strpos( $src, 'override کند' ) && false === strpos( $src, 'remote identity قابل reconciliation' ), 'misleading jargon notes replaced by the two ways out' );

/* poison rows */
$GLOBALS['opts'] = array();
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
/** Advisory-lock stand-in for the queue state lock (GET_LOCK / IS_USED_LOCK / RELEASE_LOCK). */
final class Lock_WPDB {
	public $prefix = 'wp_';
	public function prepare( $q, ...$a ) { return $q; }
	public function get_row( $q, $o = null ) { return array( 'acquired' => '1', 'cid' => 5 ); }
	public function get_var( $q ) { return false !== strpos( $q, 'IS_USED_LOCK' ) ? '5' : '1'; }
}
$GLOBALS['wpdb'] = new Lock_WPDB();
$po = new WC_Order( 6201, array() );
$GLOBALS['orders'][6201] = $po;
$e1 = call( $cv, 'handle_order_submission_exception', 6201, array( 'context' => array() ), new RuntimeException( 'bad data' ) );
$e2 = call( $cv, 'handle_order_submission_exception', 6201, array( 'context' => array() ), new RuntimeException( 'bad data' ) );
check( 'mobo_core_order_submission_deferred' === $e1->get_error_code() && 'mobo_core_order_submission_deferred' === $e2->get_error_code() && 2 === $po->get_meta( '_mobo_order_submit_exception_count' ), 'an exception while processing one order -> retried later with backoff (the queue goes on)' );
$e3 = call( $cv, 'handle_order_submission_exception', 6201, array( 'context' => array() ), new RuntimeException( 'bad data' ) );
check( 'mobo_core_order_submission_failed' === $e3->get_error_code() && 'failed' === $po->get_meta( '_mobo_order_submit_status' ) && 'order_processing_exception' === $po->get_meta( '_mobo_order_last_error_code' ), '3rd exception -> order goes to the administrator as failed (poison row retired)' );
$ro = new WC_Order( 6202, array(), array( '_mobo_order_submit_status' => 'running', '_mobo_order_submit_attempted' => 'yes', '_mobo_order_submit_attempted_at' => time() ) );
$GLOBALS['orders'][6202] = $ro;
for ( $i = 0; $i < 4; $i++ ) { $er = call( $cv, 'handle_order_submission_exception', 6202, array(), new RuntimeException( 'x' ) ); }
check( 'mobo_core_order_submission_deferred' === $er->get_error_code() && 'running' === $ro->get_meta( '_mobo_order_submit_status' ), 'an attempt that already started is never failed/replayed here (left to stale quarantine + reconciliation)' );
unset( $GLOBALS['wpdb'] );
check( isset( get_option( 'mobo_core_mobo_order_submission_queue', array() )['6201'] ), 'retried rows are put back in the queue with a later due time' );
check( false !== strpos( $src, "} catch ( Throwable \$submit_error ) {\n\t\t\t\t\t\$submit = \$this->handle_order_submission_exception( \$order_id, \$queue_item, \$submit_error );" ), 'queue processor catches a Throwable per order' );


/* ------------------------------------------------------------------ */
echo "
[15] live money-path findings: PHP time budget for Checkout/Wallet; rejected Checkout retried
";
$it = new ReflectionMethod( 'Mobo_Core_Checkout_Validator', 'irreversible_timeout' );
$it->setAccessible( true );
$GLOBALS['tl_allowed'] = true; $GLOBALS['tl_calls'] = array(); $GLOBALS['ini'] = array( 'max_execution_time' => 30 );
check( 25 === $it->invoke( null, 30 ) && array( 115 ) === $GLOBALS['tl_calls'], 'set_time_limit allowed: PHP limit extended before the call; the call itself is capped to a 25 s wall clock (audit #100)' );
$GLOBALS['tl_allowed'] = false;
$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
check( in_array( $it->invoke( null, 30 ), array( 19, 20 ), true ), 'set_time_limit refused, 30 s PHP limit, request just started: Checkout timeout capped to 20 s (10 s left to reconcile)' );
$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 25;
check( 5 === $it->invoke( null, 30 ), '...late in the request: never below 5 s' );
$GLOBALS['ini'] = array( 'max_execution_time' => 0 );
check( 25 === $it->invoke( null, 30 ), 'no PHP limit: still the 25 s wall-clock cap (audit #100)' );

$GLOBALS['opts'] = array();
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
$GLOBALS['wpdb'] = new Lock_WPDB();
$ro = new WC_Order( 6301, array( mobo_item( 80, 81, 1, 981 ) ) );
$GLOBALS['orders'][6301] = $ro;
$codes = array();
for ( $i = 0; $i < 4; $i++ ) { $codes[] = call( $cv, 'defer_or_fail_rejected_checkout', $ro, 'checkout_failed', 'cart is not valid' )->get_error_code(); }
unset( $GLOBALS['wpdb'] );
check( array( 'mobo_core_order_submission_deferred', 'mobo_core_order_submission_deferred', 'mobo_core_order_submission_deferred', 'mobo_core_order_submission_failed' ) === $codes, 'Checkout explicitly rejected (no remote order): deferred 3 times with backoff, then failed for the administrator' );
check( 'failed' === $ro->get_meta( '_mobo_order_submit_status' ) && 'checkout_failed' === $ro->get_meta( '_mobo_order_last_error_code' ), '...final state is the old terminal failure' );
check( 2 === substr_count( $src, 'return $this->defer_or_fail_rejected_checkout( $order, ' ) && false === strpos( $src, "fail_mobo_order_submission( \$order, 'checkout_failed'" ), 'both Checkout rejection paths (HTTP 4xx, success=false) use it' );


/* ------------------------------------------------------------------ */
echo "\n[16] live money-path findings (2): reconciliation read past the circuit; re-check while queued\n";
$flag = new ReflectionProperty( 'Mobo_Core_Checkout_Validator', 'reconcile_read_bypass' );
$flag->setAccessible( true );
$seen = null;
$ret = call( $cv, 'positive_reconcile_read', function () use ( $flag, $cv, &$seen ) { $seen = $flag->getValue( $cv ); return 'read'; } );
check( 'read' === $ret && true === $seen && false === $flag->getValue( $cv ), 'positive_reconcile_read: bypass only during the read, restored afterwards' );
try { call( $cv, 'positive_reconcile_read', function () { throw new RuntimeException( 'x' ); } ); } catch ( RuntimeException $e ) { /* expected */ }
check( false === $flag->getValue( $cv ), '...also restored when the read throws' );
check( false !== strpos( $src, "( \$this->reconcile_read_bypass && 'GET' === strtoupper( (string) \$method ) )" ), 'bypass applies to GET reads only (never to Checkout/Shipping/Wallet POSTs)' );
check( false !== strpos( $src, "? \$this->positive_reconcile_read( function () use ( \$order, \$token ) { return \$this->get_mobo_order_details( \$order, \$token ); } )" ) && 3 === substr_count( $src, '$reconcile = $this->positive_reconcile_read( function () use ( $order, $token, $pre_payment_mobo_order_id )' ), 'used for the Details read after an ambiguous Checkout and the reads after an ambiguous Wallet answer' );
$p_remote = strpos( $src, "if ( in_array( \$attempt_state, array( 'running_stale', 'uncertain' ), true ) && \$pending_remote_order_id > 0 ) {" );
$p_queued = strpos( $src, "if ( \$currently_queued ) {\n\t\t\t\$state['label']   = 'در صف ارسال';" );
check( false !== $p_remote && false !== $p_queued && $p_remote < $p_queued, 'order box: "re-check payment / cancelled on the Source" shown even while the reconciliation row exists' );
check( false !== strpos( $src, "if ( 'running_recent' === \$attempt_state || ( \$currently_queued && ! \$recheck_only ) ) {" ), 'retry handler: read-only re-check of a known remote order allowed while queued (new purchases still refused)' );

/* ------------------------------------------------------------------ */
echo "\n[17] sell and hold: unmapped shipping method (owner decision 2026-11-22)\n";
eval( 'final class Mobo_Core_Remote_Shipping_Methods { public function order_shipping_mapping_status( $o ) { return $GLOBALS["ship_map"]; } }' );
$GLOBALS['ship_map'] = new WP_Error( 'mobo_core_shipping_method_mapping_missing', 'برای روش ارسال ووکامرس «ارسال رایگان» در منطقه ارسال #1 هیچ روش ارسال موبویی نگاشت نشده است.' );
$GLOBALS['opts'] = array();
Mobo_Core_Problem_Report::$log = array();
$so = new WC_Order( 6401, array( mobo_item( 80, 81, 1, 981 ) ), array( '_mobo_order_submit_status' => 'queued', '_mobo_order_submit_queued' => 'yes' ) );
$GLOBALS['orders'][6401] = $so;
$r = call( $cv, 'hold_if_shipping_method_unmapped', $so );
$rec = Mobo_Core_Problem_Report::records( 'shipping_mapping_missing' );
check( is_wp_error( $r ) && 'mobo_core_order_submission_shipping_hold' === $r->get_error_code() && 'held_shipping_mapping' === $so->get_meta( '_mobo_order_submit_status' ) && 'yes' === $so->get_meta( '_mobo_order_requires_review' ) && '' === $so->get_meta( '_mobo_order_submit_queued' ), 'unmapped shipping method at submission -> held for review (not failed), queue marker removed' );
check( 1 === count( $so->notes ) && false !== strpos( $so->notes[0], 'ارسال رایگان' ) && 'shipping_mapping_missing' === $so->get_meta( '_mobo_order_last_error_code' ), 'Persian order note names the shipping method' );
check( 1 === count( $rec ) && 'shipping_method' === $rec[0][2]['object_type'] && 'unknown:0' === $rec[0][2]['object_id'] && array( 6401 ) === $rec[0][2]['data']['orderIds'], 'shipping_mapping_missing reported per method (order ids only)' );
check( isset( $GLOBALS['opts'][ Mobo_Core_Checkout_Validator::SHIPPING_HOLD_INDEX_OPTION ][6401] ), 'listed for the admin notice and the automatic re-check' );
call( $cv, 'hold_if_shipping_method_unmapped', $so );
check( 1 === count( $so->notes ), 'a second pass does not repeat the note' );
$GLOBALS['ship_map'] = true;
check( true === call( $cv, 'hold_if_shipping_method_unmapped', new WC_Order( 6402, array( mobo_item( 80, 81, 1, 981 ) ) ) ), 'mapped method -> no hold' );

/* the mapping is added: the throttled re-check releases the hold and resolves the problem */
Mobo_Core_Problem_Report::$log = array();
$GLOBALS['opts']['mobo_core_shipping_hold_recheck_at'] = time() - 120;
call( $cv, 'recheck_shipping_mapping_holds' );
check( ! isset( $GLOBALS['opts'][ Mobo_Core_Checkout_Validator::SHIPPING_HOLD_INDEX_OPTION ][6401] ) && 'held_stale' === $so->get_meta( '_mobo_order_submit_status' ) && 'shipping_mapping_added' === $so->get_meta( '_mobo_order_stale_reason' ) && 'yes' === $so->get_meta( '_mobo_order_requires_review' ), 'mapping added -> NOT re-bought automatically (round 3): ready to send, Send/Dismiss by the admin' );
check( ! in_array( 'shipping_mapping_missing', Mobo_Core_Problem_Report::resolved( 'unknown:0' ), true ), '...problem stays open while the order awaits Send/Dismiss' );
$so->meta['_mobo_order_submit_status'] = 'dismissed_stale';
call( $cv, 'forget_stale_index', 6401 );
check( in_array( 'shipping_mapping_missing', Mobo_Core_Problem_Report::resolved( 'unknown:0' ), true ), '...resolved once no order of that method is held or awaiting' );
$GLOBALS['opts'][ Mobo_Core_Checkout_Validator::SHIPPING_HOLD_INDEX_OPTION ] = array( 6401 => 'unknown:0' );
$GLOBALS['opts']['mobo_core_shipping_hold_recheck_at'] = time();
Mobo_Core_Problem_Report::$log = array();
call( $cv, 'recheck_shipping_mapping_holds' );
check( empty( Mobo_Core_Problem_Report::$log ), 're-check throttled to once a minute' );
check( strpos( $src, '$shipping_hold = $this->hold_if_shipping_method_unmapped( $order );' ) < strpos( $src, "\$lock = \$this->acquire_mobo_cart_lock( 'order_submission_' . \$order_id );" ), 'hold decided before the cart lock / any Source call (no remote order can exist)' );
check( false !== strpos( $src, "if ( self::SHIPPING_HOLD_STATUS === \$durable_submit_status ) {" ) && false !== strpos( $src, "\$this->recheck_shipping_mapping_holds();" ), 'queue rows never revive a held order; the queue pass re-checks the holds' );

/* ------------------------------------------------------------------ */
echo "\n[8b] multi-Connection order (owner 2026-12-12): paid, never bought, held AND reported\n";
$GLOBALS['opts'] = array();
$cv = new $V();
$GLOBALS['owner'] = array( 70 => 1, 71 => 1, 80 => 2, 81 => 2 );
$two = new WC_Order( 7701, array( mobo_item( 70, 71, 1, 971 ), mobo_item( 80, 81, 2, 981 ) ) );
$GLOBALS['orders'][7701] = $two;
$ts = call( $cv, 'get_order_mobo_item_scope', $two );
check( 'multi_connection' === $ts['status'] && array( 1, 2 ) === $ts['connectionIds'], 'two Sources in one order -> scope multi_connection (built from the real line items)' );
check( false === call( $cv, 'order_scope_is_submittable', $ts ), 'a real multi-Connection scope is never submittable (no split, no partial purchase)' );
check( true === call( $cv, 'auto_order_scope_pre_payment_error', $ts ), 'checkout of that cart is not refused before payment' );
if ( ! function_exists( 'get_transient' ) ) { function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; } }
if ( ! function_exists( 'set_transient' ) ) { function set_transient( $k, $v, $t = 0 ) { $GLOBALS['transients'][ $k ] = $v; return true; } }
if ( ! function_exists( 'wc_create_order_note' ) ) { function wc_create_order_note( $id, $note, $c = false, $s = false ) { $GLOBALS['order_notes'][ $id ][] = $note; return 1; } }
Mobo_Core_Problem_Report::$log = array();
$cv->handle_order_status_changed( 7701, 'pending', 'processing', $two );
check( 'blocked_multi_connection' === $two->get_meta( '_mobo_order_submit_status' ) && 'yes' === $two->get_meta( '_mobo_order_requires_review' ), 'paid order is marked held for manual review on the status hook' );
$blocked = Mobo_Core_Problem_Report::records( 'order_blocked_scope' );
check( 1 === count( $blocked ) && 7701 === $blocked[0][2]['object_id'] && 'multi_connection' === $blocked[0][2]['data']['scopeStatus'], 'held order is reported to the problem registry (order id only)' );
check( empty( $two->get_meta( '_mobo_order_submit_queued' ) ), 'nothing is queued for purchase' );
$msg = call( $cv, 'build_unsubmittable_order_message', $ts );
check( false !== strpos( $msg, 'بیش از یک منبع' ) && false !== strpos( $msg, 'هیچ خرید یا برداشتی از کیف پول انجام نشد' ) && false === strpos( $msg, 'نگاشت' ), 'admin note: two Sources, nothing bought, no mapping advice' );
$mixed_two = $ts; $mixed_two['status'] = 'mixed'; $mixed_two['mixedShippingId'] = 0;
check( false !== strpos( call( $cv, 'build_unsubmittable_order_message', $mixed_two ), 'بیش از یک منبع' ), 'two Sources + own items: the two-Source note, not the mixed-mapping advice' );

echo PHP_EOL . ( $failures ? "FAILED: $failures of $checks" : "ALL $checks CHECKS PASSED" ) . PHP_EOL;
exit( $failures ? 1 : 0 );
