<?php
/**
 * 10.34.86 brand group B: class-mobo-core-checkout-validator.php and
 * class-mobo-core-order-price-review.php name the order's own Source brand
 * (Mobo_Core_Source_Brand) in ADMIN texts; customer-facing checkout texts keep
 * their wording (shopper_safe_message() neutralises «موبو» for the shopper).
 *
 *  [1] every «موبو» left in the two files is on the reviewed exclusion list (only
 *      matched texts, the shopper neutraliser and customer-facing cart-compare errors;
 *      the plugin's own name is neutral wording since the 10.34.86 owner decision),
 *  [2] the brand helpers exist and are used where expected; the shopper path
 *      never calls them,
 *  [3] runtime: helpers resolve the order's / scope's Connection brand.
 *
 * Run: php tests-dev/brand-b-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );

$pass = 0;
$fail = 0;
function check( $cond, $label ) {
	global $pass, $fail;
	if ( $cond ) {
		$pass++;
		echo "PASS $label\n";
	} else {
		$fail++;
		echo "FAIL $label\n";
	}
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
$cv_file = $inc . 'class-mobo-core-checkout-validator.php';
$pr_file = $inc . 'class-mobo-core-order-price-review.php';
$cv_src  = (string) file_get_contents( $cv_file );
$pr_src  = (string) file_get_contents( $pr_file );

echo "[1] remaining «موبو» are only the reviewed exclusions\n";
/* substring => reason; each is the identifying text of one kept line. */
$cv_allowed = array(
	'supplier (موبو / Mobo'                                   => 'comment: shopper_safe_message() doc',
	"\$persian     = '/(موبو|"                                 => 'regex: shopper neutraliser (matched)',
	"'سبد موبو یک آیتم ناشناخته یا ناقص دارد"                   => 'customer: compare errors reach the shopper notice',
	"'سبد موبو حاوی آیتمی است که در سبد WooCommerce"           => 'customer: compare errors reach the shopper notice',
	"' در سبد موبو وضعیت قابل تأیید ندارد.'"                   => 'customer: compare errors reach the shopper notice',
	"'محصول «%s» بعد از آماده‌سازی در سبد موبو پیدا نشد.'"     => 'customer: compare errors reach the shopper notice',
	"'تعداد محصول «%s» در سبد موبو با سبد سایت برابر نیست."    => 'customer: compare errors reach the shopper notice',
	"'محصول «%s» در موبو وضعیت قابل تایید ندارد.'"             => 'customer: compare errors reach the shopper notice',
	"'حداقل تعداد قابل خرید محصول «%s» در موبو %s است.'"       => 'customer: compare errors reach the shopper notice',
	"'حداکثر تعداد قابل خرید محصول «%s» در موبو %s است.'"      => 'customer: compare errors reach the shopper notice',
	"strpos( (string) \$error_text, 'غیرموبو' )"               => 'identifier: matcher',
	"'سفارش ترکیبی است؛ آیتم غیرموبو «%s»"                     => 'identifier: text matched by the line above',
);
/* 10.34.86 owner decision: the plugin's own name is neutral wording; nothing left here. */
$pr_allowed = array();
$scan = function ( $src, $allowed ) {
	$bad   = array();
	$kept  = 0;
	foreach ( explode( "\n", $src ) as $n => $line ) {
		if ( false === strpos( $line, 'موبو' ) ) {
			continue;
		}
		$ok = false;
		foreach ( array_keys( $allowed ) as $needle ) {
			if ( false !== strpos( $line, $needle ) ) {
				$ok = true;
				break;
			}
		}
		if ( $ok ) {
			$kept++;
		} else {
			$bad[] = ( $n + 1 ) . ': ' . trim( mb_substr( $line, 0, 140 ) );
		}
	}
	return array( $kept, $bad );
};
list( $cv_kept, $cv_bad ) = $scan( $cv_src, $cv_allowed );
list( $pr_kept, $pr_bad ) = $scan( $pr_src, $pr_allowed );
check( array() === $cv_bad, 'checkout validator: no unreviewed «موبو» left' . ( $cv_bad ? ' -> ' . implode( ' | ', $cv_bad ) : '' ) );
check( array() === $pr_bad, 'order price review: no unreviewed «موبو» left' . ( $pr_bad ? ' -> ' . implode( ' | ', $pr_bad ) : '' ) );
check( 12 === $cv_kept && count( $cv_allowed ) === $cv_kept, 'checkout validator keeps exactly the 12 reviewed lines (got ' . $cv_kept . ')' );
check( 0 === $pr_kept && false === strpos( $pr_src, 'موبو' ), 'order price review keeps no «موبو» (got ' . $pr_kept . ')' );
/* The plugin's own name became neutral wording (owner decision, 10.34.86). */
check( 0 === substr_count( $cv_src, '<strong>موبو' ) && 8 <= substr_count( $cv_src, 'notice notice-' ), 'admin notices: no «موبو:» prefix' );
check( false !== strpos( $cv_src, "sprintf( 'سفارش #%d منتظر همگام‌سازی محصول است', absint( \$order->get_id() ) )," ) && false !== strpos( $cv_src, "sprintf( 'سفارش #%d نیاز به بررسی دارد', absint( \$order->get_id() ) )," ), 'admin e-mail subjects: no «موبو:» prefix' );
check( 2 === substr_count( $cv_src, "\$out['mobo_core_mobo_order'] = 'منبع';" ) && 1 === substr_count( $cv_src, "\$columns['mobo_core_mobo_order'] = 'منبع';" ), 'orders-list column header «منبع» (legacy + HPOS); column key unchanged' );
check( false !== strpos( $cv_src, "'نام و شماره موبایل فرستنده/فروشگاه در تنظیمات افزونه کامل نیست.'" ) && false !== strpos( $cv_src, "'سیاست واحد پول افزونه در دسترس نیست؛" ), 'plugin settings / money-policy texts: neutral wording' );
check( false !== strpos( $pr_src, "esc_html( 'سفارش‌های زیر به‌دلیل اختلاف قیمت Source نیازمند بررسی دستی هستند.' )" ), 'price review notice: no «موبو:» prefix' );

echo "\n[2] brand helpers used where expected; never on the shopper path\n";
foreach ( array( 'order_brand( $order = null )', 'scope_brand( $scope )', 'source_brand( $connection_id = 0 )', 'site_brand()', 'orders_brand( $order_ids )', 'captured_order_brand( $order )', 'owner_brand( $owner )' ) as $sig ) {
	check( false !== strpos( $cv_src, 'function ' . $sig ), "validator helper $sig exists" );
}
check( false !== strpos( $cv_src, 'return Mobo_Core_Source_Brand::name( absint( $connection_id ) );' ) && false !== strpos( $cv_src, 'Mobo_Core_Source_Brand::from_row( reset( $rows ) )' ), 'helpers resolve through Mobo_Core_Source_Brand (name / from_row)' );
check( false !== strpos( $cv_src, "\$owner = self::scope_brand_owner( \$this->get_order_mobo_item_scope( \$order ) );" ), "order_brand() uses the order's owning Connection (get_order_mobo_item_scope connectionId)" );
check( substr_count( $cv_src, '$this->order_brand( $' ) >= 60, 'order notes / box / retry texts use order_brand() (' . substr_count( $cv_src, '$this->order_brand( $' ) . ' calls)' );
check( substr_count( $cv_src, 'self::scope_brand( $scope )' ) >= 10, 'scope-based texts use scope_brand() (' . substr_count( $cv_src, 'self::scope_brand( $scope )' ) . ' calls)' );
check( false !== strpos( $cv_src, "private function persian_reason_label( \$code, \$fallback = null, \$order = null ) {\n\t\t\$code   = self::normalize_submission_code( \$code );\n\t\t\$b      = \$this->order_brand( \$order );" ), 'reason labels carry the order brand' );
check( false !== strpos( $cv_src, "add_action( 'add_meta_boxes', array( \$this, 'register_order_meta_box' ), 20, 2 );" ) && false !== strpos( $cv_src, "'ثبت سفارش در ' . esc_html( \$order instanceof WC_Order ? \$this->order_brand( \$order ) : self::site_brand() )," ), 'order meta box title: the edited order\'s brand, escaped' );
check( false !== strpos( $cv_src, "\$state['brand']        = \$brand;" ) && false !== strpos( $cv_src, "\$brand          = \$this->captured_order_brand( \$order ); // 10.34.86: no scope walk on the order list." ), 'admin state carries the brand; submitted orders use the cheap captured lookup' );
$fn_body = function ( $src, $name ) {
	$start = strpos( $src, 'function ' . $name . '(' );
	if ( false === $start ) {
		return '';
	}
	$end = strpos( $src, "\n\t}\n", $start );
	return substr( $src, $start, false === $end ? 0 : $end - $start );
};
foreach ( array( 'validate_cart_notices', 'validate_checkout_errors', 'shopper_safe_message', 'throw_store_api_checkout_error', 'compare_mobo_snapshot_with_items', 'validate_mobo_cart_api', 'validate_current_cart_in_connection' ) as $shopper_fn ) {
	$body = $fn_body( $cv_src, $shopper_fn );
	check( '' !== $body && false === strpos( str_replace( 'names_a_source_brand(', '', $body ), '_brand(' ), "shopper path $shopper_fn() never calls a brand helper" );
}
check( false !== strpos( $cv_src, "const SHOPPER_NEUTRAL_MESSAGE = 'این کالا در حال حاضر قابل سفارش نیست. لطفاً کمی بعد دوباره تلاش کنید یا با فروشگاه تماس بگیرید.';" ), 'neutral shopper message unchanged' );
check( false !== strpos( $pr_src, 'private static function orders_brand( $orders )' ) && false !== strpos( $pr_src, "\$subject = sprintf( '[%1\$s] سفارش #%2\$s نیازمند بررسی: اختلاف قیمت %3\$s', \$site, \$order->get_order_number(), \$brand );" ) && false !== strpos( $pr_src, "'» دکمه «بررسی کردم؛ خرید با قیمت فعلی Source» را بزنید.' )" ), 'price review: e-mail and notice use the orders\' brand' );

echo "\n[3] runtime: the order's / scope's Connection brand\n";
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
final class Mobo_Core_Source_Brand {
	const FALLBACK = 'منبع';
	public static $names = array( 7 => 'دیجی‌شاپ', 8 => 'کالاسرا', 1 => 'پیش‌فرض' );
	public static function name( $id = 0 ) { $id = (int) $id; return isset( self::$names[ $id ] ) ? self::$names[ $id ] : self::FALLBACK; }
	public static function from_row( $row ) { return is_array( $row ) && '' !== (string) ( $row['display_name'] ?? '' ) ? (string) $row['display_name'] : self::FALLBACK; }
}
final class Mobo_Core_Connection_Repository {
	public static function list_enabled() { return array( array( 'id' => 7, 'display_name' => 'دیجی‌شاپ' ), array( 'id' => 8, 'display_name' => 'کالاسرا' ) ); }
}
class WC_Order {
	public $id; public $items;
	public function __construct( $id, $items = array() ) { $this->id = $id; $this->items = $items; }
	public function get_id() { return $this->id; }
	public function get_items( $type = '' ) { return $this->items; }
}
class T_Item {
	public $meta;
	public function __construct( $meta ) { $this->meta = $meta; }
	public function get_meta( $k, $single = true ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
}
require $cv_file;
require $pr_file;
$V   = 'Mobo_Core_Checkout_Validator';
$rc  = new ReflectionClass( $V );
$cv  = $rc->newInstanceWithoutConstructor();
$call = function ( $method, ...$args ) use ( $rc, $cv ) {
	$m = $rc->getMethod( $method );
	$m->setAccessible( true );
	return $m->isStatic() ? $m->invokeArgs( null, $args ) : $m->invokeArgs( $cv, $args );
};
check( 'دیجی‌شاپ' === $call( 'source_brand', 7 ), 'source_brand(7): that Connection\'s brand' );
check( 'منبع' === $call( 'source_brand', -1 ), 'source_brand(-1): neutral word' );
check( 'دیجی‌شاپ' === $call( 'scope_brand', array( 'connectionId' => 7, 'connectionIds' => array( 7 ) ) ), 'scope of one Connection -> its brand' );
check( 'منبع' === $call( 'scope_brand', array( 'connectionId' => 0, 'connectionIds' => array( 7, 8 ) ) ), 'multi-Connection scope -> neutral word (never one Source\'s name)' );
check( 'منبع' === $call( 'scope_brand', array( 'connectionId' => 0, 'connectionIds' => array() ) ), 'unknown owner with two enabled Connections -> neutral word (site_brand)' );
check( false === $call( 'is_single_source_site' ), 'two enabled Connections: labels inspect the order owner' );
check( $V::SHOPPER_NEUTRAL_MESSAGE === $V::shopper_safe_message( 'سبد کالاسرا با سفارش یکی نیست.' ) && $V::SHOPPER_NEUTRAL_MESSAGE === $V::shopper_safe_message( 'خطای منبع در ثبت سبد.' ), 'shopper never sees a provisioned brand name or the fallback word' );
check( 'سبد خرید شما به‌روز شد.' === $V::shopper_safe_message( 'سبد خرید شما به‌روز شد.' ), 'a neutral Persian shopper text passes unchanged' );
check( $V::SHOPPER_NEUTRAL_MESSAGE === $V::shopper_safe_message( 'سبد دیجیشاپ خالی است.' ) && $V::SHOPPER_NEUTRAL_MESSAGE === $V::shopper_safe_message( 'سبد دیجی شاپ خالی است.' ) && $V::SHOPPER_NEUTRAL_MESSAGE === $V::shopper_safe_message( 'سبد ديجي‌شاپ خالی است.' ), 'H86-1: brand without ZWNJ, with a space, or with Arabic ي is still neutralised' );
check( 'محصول «دیجی‌شاپ پرو» موجود شد.' === $V::shopper_safe_message( 'محصول «دیجی‌شاپ پرو» موجود شد.' ), 'a brand-like product name inside «» is not inspected' );
$p = $rc->getProperty( 'order_brand_connection_ids' );
$p->setAccessible( true );
$p->setValue( $cv, array( 55 => 7 ) );
$o55 = new WC_Order( 55 );
check( 'دیجی‌شاپ' === $call( 'order_brand', $o55 ), "order_brand(): the order's owning Connection" );
$o56 = new WC_Order( 56, array( new T_Item( array( $V::ITEM_META_CONNECTION_ID => 8 ) ), new T_Item( array( $V::ITEM_META_CONNECTION_ID => 8 ) ) ) );
check( 'کالاسرا' === $call( 'captured_order_brand', $o56 ), 'captured_order_brand(): Connection captured on the line items' );
$o57 = new WC_Order( 57, array( new T_Item( array( $V::ITEM_META_CONNECTION_ID => 7 ) ), new T_Item( array( $V::ITEM_META_CONNECTION_ID => 8 ) ) ) );
check( 'منبع' === $call( 'captured_order_brand', $o57 ), 'captured_order_brand(): two owners -> neutral word' );
check( 'ورود به حساب دیجی‌شاپ انجام نشد' === $call( 'persian_reason_label', 'mobo_core_login_failed', null, $o55 ), 'reason label names the order\'s brand' );
check( 'ورود به حساب دیجی‌شاپ انجام نشد' === $call( 'persian_submission_message', 'login_failed', 'Mobo storefront HTTP transport failed.', $o55 ), 'submission message names the order\'s brand, English detail dropped' );
$mixed = $call( 'build_unsubmittable_order_message', array( 'status' => 'mixed', 'connectionId' => 7, 'connectionIds' => array( 7 ) ) );
check( false !== strpos( $mixed, 'محصول دیجی‌شاپ' ) && false === strpos( $mixed, 'موبو' ), 'mixed-order admin message names the brand, not «موبو»' );
check( $V::SHOPPER_NEUTRAL_MESSAGE === $V::shopper_safe_message( 'محصول «X» در موبو وضعیت قابل تایید ندارد.' ), 'shopper still never sees a supplier name (kept «موبو» is neutralised)' );
$rp = new ReflectionMethod( 'Mobo_Core_Order_Price_Review', 'orders_brand' );
$rp->setAccessible( true );
check( 'کالاسرا' === $rp->invoke( null, array( $o56 ) ) && 'منبع' === $rp->invoke( null, array( $o56, new WC_Order( 58, array( new T_Item( array( $V::ITEM_META_CONNECTION_ID => 7 ) ) ) ) ) ), 'price review: one owner -> its brand, two -> neutral word' );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
