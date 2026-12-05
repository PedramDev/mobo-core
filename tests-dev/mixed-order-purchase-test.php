<?php
/**
 * Standalone test (10.34.87, owner decision): a mixed order (one Connection's
 * items + the shop's own products) is bought automatically, Source lines only,
 * when the shop mapped the order's WooCommerce shipping method in the mixed-order
 * mapping. Default (no mapping), the 'block' policy, multi-Connection orders and
 * orders already held as mixed stay with the administrator.
 *
 * Run: php tests-dev/mixed-order-purchase-test.php
 * No WordPress, no network, no database.
 */

require __DIR__ . '/stubs.php';

function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function get_post_meta( $id, $key, $single = false ) { return ''; }
function wp_get_post_parent_id( $id ) { return 0; }

class WC_Product {
	public function get_id() { return 1; }
	public function get_sku() { return "SKU"; }
}
class WC_Order_Item_Product {
	public $meta = array();
	public $product_id;
	public $variation_id;
	public $name;
	public function __construct( $product_id, $variation_id, $name, $meta = array() ) {
		$this->product_id = $product_id; $this->variation_id = $variation_id; $this->name = $name; $this->meta = $meta;
	}
	public function get_meta( $key, $single = true ) { return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function get_product_id() { return $this->product_id; }
	public function get_variation_id() { return $this->variation_id; }
	public function get_product() { return new WC_Product(); }
	public function get_name() { return $this->name; }
	public function get_quantity() { return 1; }
}
class WC_Order {
	public $items = array();
	public $meta = array();
	public $id = 900;
	public function get_items( $type = 'line_item' ) { return $this->items; }
	public function get_meta( $key, $single = true ) { return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : ''; }
	public function get_id() { return $this->id; }
}
final class Mobo_Core_Connection_Context {
	public static $current = 0;
	public static $policy = array(); // connection id => mixed_cart_policy
	public static function run( $id, $cb ) {
		$prev = self::$current; self::$current = (int) $id;
		$GLOBALS['mobo_test_options']['mobo_core_mixed_cart_policy'] = self::$policy[ (int) $id ] ?? 'review';
		try { return $cb(); } finally { self::$current = $prev; }
	}
	public static function get_effective_connection_id() { return self::$current; }
}
/* Live ownership rows (Custom Storage). */
$GLOBALS['t_live_owner'] = array();
final class Mobo_Core_Storage_Schema { public static function is_ready() { return true; } }
final class Mobo_Core_Product_State_Repository {
	public function get_owner_by_woo_product_id( $id ) { $o = $GLOBALS['t_live_owner'][ (int) $id ] ?? 0; return $o > 0 ? array( 'connection_id' => $o ) : null; }
}
/* Mixed mapping per Connection: the real lookup is in Mobo_Core_Remote_Shipping_Methods. */
final class Mobo_Core_Remote_Shipping_Methods {
	public static $mixed = array(); // connection id => Source shipping id
	public function get_order_mixed_shipping_id( $order ) { return (int) ( self::$mixed[ Mobo_Core_Connection_Context::$current ] ?? 0 ); }
}

require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-checkout-validator.php';

$class     = new ReflectionClass( 'Mobo_Core_Checkout_Validator' );
$validator = $class->newInstanceWithoutConstructor();
$m = function ( $name ) use ( $class ) { $r = $class->getMethod( $name ); $r->setAccessible( true ); return $r; };
$scope_of    = $m( 'get_order_mobo_item_scope' );
$submittable = $m( 'order_scope_is_submittable' );
$payload     = $m( 'build_order_items_payload' );
$release     = $class->getProperty( 'admin_mixed_release_order_id' );
$release->setAccessible( true );

$V = 'Mobo_Core_Checkout_Validator';
$own = array( $V::ITEM_META_IDENTITY_CAPTURED => 'yes', $V::ITEM_META_IS_MOBO => 'no' );
$src = function ( $connection, $variant ) use ( $V ) {
	return array(
		$V::ITEM_META_IDENTITY_CAPTURED   => 'yes',
		$V::ITEM_META_IS_MOBO             => 'yes',
		$V::ITEM_META_CONNECTION_ID       => $connection,
		$V::ITEM_META_PRODUCT_GUID        => 'pg-' . $variant,
		$V::ITEM_META_PORTAL_PRODUCT_ID   => 10 + $variant,
		$V::ITEM_META_PORTAL_VARIANT_ID   => $variant,
	);
};
$order = new WC_Order();
$order->items = array( 11 => new WC_Order_Item_Product( 60, 0, 'Source hat', $src( 1, 501 ) ), 12 => new WC_Order_Item_Product( 70, 0, 'Shop mug', $own ) );

echo "Default: no mixed mapping => held (unchanged behaviour)\n";
Mobo_Core_Remote_Shipping_Methods::$mixed = array();
$scope = $scope_of->invoke( $validator, $order );
mobo_assert( 'mixed' === $scope['status'] && 0 === $scope['mixedShippingId'], 'mixed scope, no mapped id' );
mobo_assert_same( false, $submittable->invoke( $validator, $scope ), 'not bought without a mixed mapping' );
$errors = array();
$items  = Mobo_Core_Connection_Context::run( 1, function () use ( $payload, $validator, $order, &$errors ) { return $payload->invokeArgs( $validator, array( $order, &$errors ) ); } );
mobo_assert( array() === $items && 1 === count( $errors ), 'payload refuses the shop line (no partial purchase)' );

echo "Mixed mapping set => Source lines only\n";
Mobo_Core_Remote_Shipping_Methods::$mixed = array( 1 => 7 );
$scope = $scope_of->invoke( $validator, $order );
mobo_assert( 7 === $scope['mixedShippingId'] && false === $scope['mixedHeld'], 'mapped id read in the owning Connection' );
mobo_assert_same( true, $submittable->invoke( $validator, $scope ), 'mixed order is submittable' );
$errors = array();
$items  = Mobo_Core_Connection_Context::run( 1, function () use ( $payload, $validator, $order, &$errors ) { return $payload->invokeArgs( $validator, array( $order, &$errors ) ); } );
mobo_assert( array() === $errors && 1 === count( $items ) && 501 === $items[0]['portalVariantId'] && 11 === $items[0]['orderItemId'], 'payload holds only the Source line' );

echo "Mapping of another Connection does not count\n";
Mobo_Core_Remote_Shipping_Methods::$mixed = array( 2 => 7 );
mobo_assert_same( false, $submittable->invoke( $validator, $scope_of->invoke( $validator, $order ) ), 'only the owner Connection mapping releases the order' );
Mobo_Core_Remote_Shipping_Methods::$mixed = array( 1 => 7 );

echo "'block' mixed-cart policy wins\n";
Mobo_Core_Connection_Context::$policy = array( 1 => 'block' );
mobo_assert_same( false, $submittable->invoke( $validator, $scope_of->invoke( $validator, $order ) ), 'block policy: not bought' );
Mobo_Core_Connection_Context::$policy = array();

echo "Order already held as mixed stays held; administrator retry lifts it\n";
$order->meta['_mobo_order_submit_status'] = 'blocked_mixed';
$scope = $scope_of->invoke( $validator, $order );
mobo_assert( true === $scope['mixedHeld'] && false === $submittable->invoke( $validator, $scope ), 'old hold kept even after the mapping is set' );
$errors = array();
$items  = Mobo_Core_Connection_Context::run( 1, function () use ( $payload, $validator, $order, &$errors ) { return $payload->invokeArgs( $validator, array( $order, &$errors ) ); } );
mobo_assert( array() === $items && ! empty( $errors ), 'held order: payload still refuses' );
$release->setValue( $validator, 900 );
mobo_assert_same( true, $submittable->invoke( $validator, $scope_of->invoke( $validator, $order ) ), 'administrator retry of this order: submittable' );
$release->setValue( $validator, 901 );
mobo_assert_same( false, $submittable->invoke( $validator, $scope_of->invoke( $validator, $order ) ), 'retry of another order does not lift this hold' );
$release->setValue( $validator, 0 );
$order->meta = array();

echo "Multi-Connection stays held\n";
$order->items[13] = new WC_Order_Item_Product( 80, 0, 'Other source cap', $src( 2, 777 ) );
Mobo_Core_Remote_Shipping_Methods::$mixed = array( 1 => 7, 2 => 8 );
$scope = $scope_of->invoke( $validator, $order );
mobo_assert( 'mixed' === $scope['status'] && 0 === $scope['mixedShippingId'] && false === $submittable->invoke( $validator, $scope ), 'two Connections + shop line: never bought' );
unset( $order->items[12] );
$scope = $scope_of->invoke( $validator, $order );
mobo_assert( 'multi_connection' === $scope['status'] && false === $submittable->invoke( $validator, $scope ), 'two Connections only: never bought' );

echo "All-Source order unchanged\n";
$order->items = array( 11 => new WC_Order_Item_Product( 60, 0, 'Source hat', $src( 1, 501 ) ) );
Mobo_Core_Remote_Shipping_Methods::$mixed = array();
$scope = $scope_of->invoke( $validator, $order );
mobo_assert( 'all_mobo' === $scope['status'] && true === $submittable->invoke( $validator, $scope ), 'all-Source order still submittable without any mixed mapping' );

echo "Review 87-1: approval fixed on the order once the purchase started\n";
$order->items = array( 11 => new WC_Order_Item_Product( 60, 0, 'Source hat', $src( 1, 501 ) ), 12 => new WC_Order_Item_Product( 70, 0, 'Shop mug', $own ) );
$order->meta = array( $V::ORDER_META_MIXED_SHIPPING_ID => 7, '_mobo_order_submit_status' => 'running' );
Mobo_Core_Remote_Shipping_Methods::$mixed = array(); // mapping cleared mid-flight
Mobo_Core_Connection_Context::$policy = array( 1 => 'block' ); // and policy switched to block
$scope = $scope_of->invoke( $validator, $order );
mobo_assert( 7 === $scope['mixedShippingId'] && true === $scope['mixedFrozen'] && true === $submittable->invoke( $validator, $scope ), 'in-flight purchase keeps its approval and shipping id' );
$errors = array();
$items  = Mobo_Core_Connection_Context::run( 1, function () use ( $payload, $validator, $order, &$errors ) { return $payload->invokeArgs( $validator, array( $order, &$errors ) ); } );
mobo_assert( array() === $errors && 1 === count( $items ), 'payload (reconcile / pre-Wallet / divergence) still Source lines only' );
$order->meta = array( '_mobo_order_submit_status' => 'blocked_mixed', $V::ORDER_META_MIXED_SHIPPING_ID => 7 );
mobo_assert_same( true, $submittable->invoke( $validator, $scope_of->invoke( $validator, $order ) ), 'a later blocked_mixed write cannot strand an in-flight purchase' );
Mobo_Core_Connection_Context::$policy = array();
$order->meta = array();

echo "Review 87-4: a line recorded as the shop's but now Source-owned holds the order\n";
Mobo_Core_Remote_Shipping_Methods::$mixed = array( 1 => 7 );
$GLOBALS['t_live_owner'] = array( 70 => 1 );
$errors = array();
$items  = Mobo_Core_Connection_Context::run( 1, function () use ( $payload, $validator, $order, &$errors ) { return $payload->invokeArgs( $validator, array( $order, &$errors ) ); } );
mobo_assert( array() === $items && 1 === count( $errors ), 'never silently left out: payload refuses' );
$GLOBALS['t_live_owner'] = array();
$errors = array();
$items  = Mobo_Core_Connection_Context::run( 1, function () use ( $payload, $validator, $order, &$errors ) { return $payload->invokeArgs( $validator, array( $order, &$errors ) ); } );
mobo_assert( array() === $errors && 1 === count( $items ), 'with no live Source owner the shop line is skipped' );

echo "Wiring (static)\n";
$cv  = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-checkout-validator.php' );
$rsm = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-remote-shipping-methods.php' );
$adm = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-admin.php' );
$rep = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-repair-integrity.php' );
mobo_assert( false !== strpos( $rsm, "'mobo_core_wc_shipping_method_map_mixedsrc_zone_'" ) && false === strpos( $rsm, "'mixedsrc' =>" ), 'new key family, not the retired _mixed_zone_ keys that legacy adoption deletes' );
mobo_assert( 2 === substr_count( $rsm, "array( 'shippingId' => \$this->get_order_mixed_shipping_id( \$order )" ), 'H87-1: resolve and submission status take the mixed id through get_order_mixed_shipping_id() (saved id first)' );
$getter = substr( $rsm, strpos( $rsm, 'public function get_order_mixed_shipping_id( $order )' ), 900 );
mobo_assert( false !== strpos( $getter, "get_meta( '_mobo_order_mixed_shipping_id', true )" ) && strpos( $getter, 'if ( $frozen > 0 )' ) < strpos( $getter, 'get_order_wc_shipping_method_context' ), 'the saved id is returned before any live mapping read' );
mobo_assert( "_mobo_order_mixed_shipping_id" === $V::ORDER_META_MIXED_SHIPPING_ID, 'validator and shipping class use the same order meta key' );
mobo_assert( false !== strpos( $cv, "'all_mobo' === (string) \$scope['status']\n\t\t\t\t\t&& Mobo_Core_Settings::enabled( 'mobo_core_mobo_order_auto_complete_enabled'" ), 'auto-complete stays all-Source only (mixed stays processing)' );
mobo_assert( false !== strpos( $cv, "if ( \$variant_id <= 0 || empty( \$identity['isMobo'] ) ) {" ), 'shop products are never priced against the Source' );
mobo_assert( false !== strpos( $adm, "map_(?:mixedsrc_)?zone_" ) && false !== strpos( $adm, "'خرید نشود؛ برای بررسی دستی نگه داشته شود'" ), 'admin saves the key; empty choice means hold' );
mobo_assert( 2 === substr_count( $rep, "map_mixedsrc_zone_%'" ), 'repair prunes stale mixed mappings (options and per-Connection table)' );

mobo_finish();
