<?php
/**
 * 10.34.86 brand, group A: class-mobo-core-admin.php names the provisioned Source brand
 * (Mobo_Core_Source_Brand) instead of a hard-coded «موبو» in admin texts.
 *
 *  1 no «موبو» is left: the plugin's own name, menu, page titles and vendor support use
 *    neutral wording («همگام‌سازی منبع», «پلاگین», «پشتیبانی پلاگین»);
 *  2 one private brand() helper backed by Mobo_Core_Source_Brand, defined before use in every
 *    method that uses $brand, never echoed raw;
 *  3 the brand is used where expected (tab label, page title, credentials, JS confirm, ...);
 *  4 runtime: the checkout tab label follows the selected Connection's provisioned name,
 *    falls back to «منبع», and a loaded row needs no query.
 *
 * Run: php tests-dev/brand-a-test.php
 * PHP 7.4 compatible.
 */

define( 'ABSPATH', __DIR__ . '/' );

$pass = 0;
$fail = 0;
function check( $cond, $label ) {
	global $pass, $fail;
	if ( $cond ) {
		$pass++;
		echo "PASS {$label}\n";
	} else {
		$fail++;
		echo "FAIL {$label}\n";
	}
}

$inc  = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
$file = $inc . 'class-mobo-core-admin.php';
$src  = (string) file_get_contents( $file );

echo "1 no «موبو» left: the plugin's own name is neutral wording\n";
/* Owner decision (10.34.86): the plugin's own name «موبو» became neutral wording and the vendor
 * support team became «پشتیبانی پلاگین». Nothing in this file is matched, hashed or customer-facing,
 * so no «موبو» may remain at all. */
$lines = explode( "\n", $src );
$left  = array();
foreach ( $lines as $i => $line ) {
	if ( false !== strpos( $line, 'موبو' ) ) {
		$left[ $i + 1 ] = $line;
	}
}
check( array() === $left, 'no «موبو» line left: ' . implode( ', ', array_keys( $left ) ) );
$neutral = array(
	"add_menu_page(\n\t\t\t'همگام‌سازی منبع',\n\t\t\t'همگام‌سازی منبع'," => 'admin menu: neutral name',
	"'dashboard' === \$tab ? \$label . ' — همگام‌سازی منبع' : \$label," => 'submenu page titles: the tab label (overview disambiguated)',
	"\t\t\t'تنظیمات پیشرفته',\n\t\t\t'تنظیمات پیشرفته',"                  => 'advanced settings page title',
	'<span class="ab-label">همگام‌سازی منبع</span>'                          => 'admin-bar node',
	'aria-label="زبانه‌های تنظیمات"'                                        => 'settings tabs aria-label',
	'دسترسی امن پشتیبانی پلاگین بدون'                                      => 'support tab: vendor support',
	'و پشتیبانی پلاگین تأیید کرده'                                        => 'price guard help: vendor support',
	'تست تازه‌ای از سرویس مرکزی ثبت نشده'                                  => 'webhook test from the Backend',
	'<title>جزئیات محیط PHP</title>'                                        => 'PHP environment page title',
	'Cron پلاگین را هر ۱ دقیقه'                                             => 'plugin cron',
	"'Cron واقعی پلاگین'"                                                   => 'plugin cron (settings table)',
	'فقط در اجرای پس‌زمینه افزونه،'                                         => 'plugin background run',
	'افزونه هرگز کل کش سایت را پاک نمی‌کند'                                 => 'plugin cache behaviour',
	'مشخص می‌کند افزونه بعد از همگام‌سازی محصولات'                          => 'plugin cache integration',
	'از داشبورد پلاگین تمام کنید'                                           => 'plugin dashboard',
	'پاکسازی روش‌های ارسال قدیمی پلاگین کامل نشد'                           => 'legacy plugin-created shipping methods',
	'%1$d روش قدیمی پلاگین، %2$d Flat Rate'                                 => 'legacy plugin-created shipping methods (summary)',
	'%4$d Zone خالی قدیمی پلاگین حذف شد'                                    => 'legacy plugin-created zones',
	'یک Worker دیگر پلاگین'                                                 => 'plugin worker',
	'ارتقای پایگاه داده پلاگین هنوز'                                        => 'plugin database upgrade',
);
foreach ( $neutral as $needle => $label ) {
	check( 1 === substr_count( $src, $needle ), "neutral wording: {$label}" );
}
check( 2 === substr_count( $src, 'برای صف‌های پلاگین و اجرای' ), 'plugin queues (both cron help texts)' );

echo "\n2 helper and scope\n";
check( 1 === substr_count( $src, 'private function brand( $connection = 0 ) {' ), 'one private brand() helper' );
check( false !== strpos( $src, 'Mobo_Core_Source_Brand::name( $connection_id > 0 ? $connection_id : $this->current_admin_connection_id() )' ), 'helper: selected admin Connection by default' );
check( false !== strpos( $src, 'return Mobo_Core_Source_Brand::from_row( $connection );' ), 'helper: a loaded row is used without a query' );
check( 0 === preg_match( '/echo\s+\$brand\b/', $src ) && 0 === preg_match( '/<\?php\s+echo\s+\$brand/', $src ), 'brand never echoed raw' );
/* Every method using $brand defines it first. */
$method_re = '/^\t(?:(?:public|private|protected)\s+)?(static\s+)?function\s+(\w+)/';
$current   = null;
$methods   = array();
foreach ( $lines as $line ) {
	if ( preg_match( $method_re, $line, $m ) ) {
		$current             = $m[2];
		$methods[ $current ] = array( 'static' => '' !== $m[1], 'defined' => false, 'used_before' => false, 'used' => false );
		continue;
	}
	if ( null === $current || false === strpos( $line, '$brand' ) ) {
		continue;
	}
	if ( preg_match( '/\$brand\s*=[^=]/', $line ) ) {
		$methods[ $current ]['defined'] = true;
	} elseif ( ! $methods[ $current ]['defined'] ) {
		$methods[ $current ]['used_before'] = true;
	}
	$methods[ $current ]['used'] = true;
}
$bad = array();
$users = 0;
foreach ( $methods as $name => $info ) {
	if ( ! $info['used'] ) {
		continue;
	}
	$users++;
	if ( $info['static'] || $info['used_before'] || ! $info['defined'] ) {
		$bad[] = $name;
	}
}
check( array() === $bad, 'every method using $brand defines it first (non-static): ' . implode( ', ', $bad ) );
check( $users >= 25, "methods using the brand: {$users}" );

echo "\n3 brand used where expected\n";
$expect = array(
	"'checkout'      => 'سفارش ' . \$brand,"                                                   => 'advanced-tab label',
	"'checkout'    => array( 'سفارش ' . \$brand, "                                             => 'checkout page title',
	"'pricing'     => array( 'قیمت‌گذاری', 'مدیریت سیاست‌ها و قواعد قیمت‌گذاری محصولات ' . \$brand . '.' )" => 'pricing page subtitle',
	'<label for="mobo_core_checkout_mobo_site_url">آدرس سایت <?php echo esc_html( $brand ); ?></label>' => 'Source site URL label',
	'<label for="mobo_core_checkout_mobo_username">نام کاربری <?php echo esc_html( $brand ); ?></label>' => 'Source username label',
	'<label for="mobo_core_checkout_mobo_password">رمز عبور <?php echo esc_html( $brand ); ?></label>' => 'Source password label',
	"esc_attr( 'رمز عبور ' . \$brand . ' را وارد کنید' )"                                       => 'password placeholder escaped',
	"esc_html( 'برای فعال شدن قابلیت‌های وابسته به ' . \$brand . '، رمز عبور لازم است.' )"    => 'password help escaped',
	"!window.confirm(<?php echo wp_json_encode( 'تبدیل ارز فعال شود؟ قیمت محصولات ' . \$brand" => 'JS confirm via wp_json_encode',
	"data-placeholder=\"<?php echo esc_attr( 'یک روش ارسال ' . \$brand . ' انتخاب کنید' ); ?>\"" => 'select placeholder escaped',
	">قیمت‌گذاری %8\$s</a>',"                                                                    => 'row action label from the owner brand',
	"\$this->bool_field( 'ثبت خودکار سفارش در ' . \$brand, 'mobo_core_mobo_order_submission_enabled' );" => 'auto-order toggle',
	"\$this->status_box( 'بررسی سبد ' . \$brand, \$cart_enabled ? 'روشن' : 'خاموش' );"         => 'cart check status box',
	"\$this->redirect_with_message( 'تست ورود به ' . \$brand . ' موفق بود.', 'success', 'checkout' );" => 'login test message',
	"\$result['issues'][] = 'نام کاربری و رمز عبور ' . \$brand . ' برای ثبت سفارش خودکار لازم است.';" => 'readiness issue',
	"\$this->status_box( 'آخرین تغییر ' . \$brand . ' که کامل اعمال شد', "                    => 'health status box',
	"'mobo_only' => 'سفارش فقط محصولات ' . \$brand,"                                           => 'SMS scenario label',
);
foreach ( $expect as $needle => $label ) {
	check( false !== strpos( $src, $needle ), $label );
}
check( false !== strpos( $src, "\$brand       = \$this->brand( is_array( \$context['owner'] ?? null ) ? \$context['owner'] : array() );" ), 'product badge: owner row brand (batch-loaded)' );
check( 2 === substr_count( $src, "'%1\$d شناسه محصول %2\$s هم‌زمان" ) + substr_count( $src, "'سیاست قیمت‌گذاری ذخیره شد و روی %1\$d مورد از %2\$s اعمال شد.'" ), 'brand passed as a sprintf argument, not inside the format' );
/* Identifiers untouched. */
foreach ( array( "'mobo_core_checkout_mobo_cart_validation_enabled'", "'mobo_core_mobo_order_submission_enabled'", "'non_mobo'  =>", "data-mobo-ui-message=\"mobo-login-off\"", 'mobo_core_tool_test_mobo_login' ) as $id ) {
	check( false !== strpos( $src, $id ), "identifier kept: {$id}" );
}

echo "\n4 runtime\n";
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
function add_action() { return true; }
function add_filter() { return true; }
class Mobo_Core_Connection_Repository {
	public static $rows = array();
	public static $queries = 0;
	public static function get_by_id( $id ) { self::$queries++; return self::$rows[ $id ] ?? null; }
}
class Mobo_Core_Connection_Context {
	public static $id = 0;
	public static function get_effective_connection_id() { return self::$id; }
}
require $inc . 'class-mobo-core-source-brand.php';
require $file;

$admin = ( new ReflectionClass( 'Mobo_Core_Admin' ) )->newInstanceWithoutConstructor();
$nav   = new ReflectionMethod( 'Mobo_Core_Admin', 'get_advanced_navigation_items' );
$nav->setAccessible( true );
$brand = new ReflectionMethod( 'Mobo_Core_Admin', 'brand' );
$brand->setAccessible( true );

Mobo_Core_Connection_Repository::$rows = array(
	4 => array( 'id' => 4, 'display_name' => 'فروشگاه <b>نمونه</b>' ),
	5 => array( 'id' => 5, 'display_name' => 'Default Connection' ),
);
Mobo_Core_Connection_Context::$id = 4;
Mobo_Core_Source_Brand::reset_cache();
$items = $nav->invoke( $admin );
check( 'سفارش فروشگاه نمونه' === $items['checkout'], 'checkout tab label uses the selected Connection brand (sanitized): ' . $items['checkout'] );
Mobo_Core_Connection_Context::$id = 5;
Mobo_Core_Source_Brand::reset_cache();
$items = $nav->invoke( $admin );
check( 'سفارش منبع' === $items['checkout'], 'placeholder name falls back to «منبع»: ' . $items['checkout'] );
Mobo_Core_Connection_Repository::$queries = 0;
check( 'برند ردیف' === $brand->invoke( $admin, array( 'display_name' => 'برند ردیف' ) ) && 0 === Mobo_Core_Connection_Repository::$queries, 'a loaded row gives its brand without a query' );
check( 'منبع' === $brand->invoke( $admin, array() ), 'unknown owner row gives «منبع»' );
Mobo_Core_Source_Brand::reset_cache();
check( 'فروشگاه نمونه' === $brand->invoke( $admin, 4 ), 'explicit Connection id wins over the selected one' );

echo "\n{$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
