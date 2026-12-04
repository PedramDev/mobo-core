<?php
/**
 * 10.34.86 brand, group A: class-mobo-core-admin.php names the provisioned Source brand
 * (Mobo_Core_Source_Brand) instead of a hard-coded «موبو» in admin texts.
 *
 *  1 every «موبو» left in the file is a listed exclusion (plugin/menu name, vendor support,
 *    plugin internals, Backend webhook, legacy plugin-created shipping objects);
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

echo "1 remaining «موبو» are the listed exclusions\n";
/* Distinctive fragment => reason. Each must match exactly one remaining line. */
$exclusions = array(
	"\t\t\t'موبو',\n\t\t\t'موبو',"                       => 'plugin admin menu name (page + menu title)',
	"\$label . ' موبو',"                                   => 'plugin submenu page titles',
	"'تنظیمات پیشرفته موبو',"                              => 'plugin advanced settings page title',
	'<span class="ab-label">موبو</span>'                   => 'plugin admin-bar node',
	'دسترسی امن پشتیبانی موبو'                             => 'vendor support team (ambiguous)',
	'aria-label="زبانه‌های تنظیمات موبو"'                   => 'plugin settings tabs',
	'تست تازه‌ای از موبو ثبت نشده'                          => 'webhook test from the Backend (ambiguous)',
	'فقط در اجرای پس‌زمینه موبو'                            => 'plugin background run',
	'موبو هرگز کل کش سایت را پاک نمی‌کند'                   => 'plugin cache behaviour',
	'و پشتیبانی موبو تأیید کرده'                            => 'vendor support team (ambiguous)',
	'<title>جزئیات محیط PHP - موبو</title>'                 => 'plugin page title',
	'Cron موبو را هر ۱ دقیقه'                               => 'plugin cron',
	'هر ۱ دقیقه برای صف‌های موبو و اجرای <code'             => 'plugin queues',
	'اجرای مستقیم mobo-cron.php هر ۱ دقیقه برای صف‌های موبو' => 'plugin queues',
	"'Cron واقعی موبو'"                                     => 'plugin cron',
	'مشخص می‌کند موبو بعد از همگام‌سازی محصولات'            => 'plugin cache integration',
	'<strong>خاموش:</strong> موبو هیچ پاک‌سازی کش'          => 'plugin cache integration',
	'از داشبورد موبو تمام کنید'                             => 'plugin dashboard',
	'پاکسازی روش‌های ارسال قدیمی موبو کامل نشد'             => 'legacy plugin-created shipping methods',
	'%1$d روش موبو، %2$d Flat Rate'                         => 'legacy plugin-created shipping methods/zones',
	'یک Worker دیگر موبو'                                   => 'plugin worker',
	'ارتقای پایگاه داده موبو'                               => 'plugin database upgrade',
);
$lines = explode( "\n", $src );
$left  = array();
foreach ( $lines as $i => $line ) {
	if ( false !== strpos( $line, 'موبو' ) ) {
		$left[ $i + 1 ] = $line;
	}
}
$matched = array();
foreach ( $exclusions as $fragment => $reason ) {
	$hits = array();
	foreach ( $left as $no => $line ) {
		$probe = false !== strpos( $fragment, "\n" ) ? $line . "\n" . ( $lines[ $no ] ?? '' ) : $line;
		if ( false !== strpos( $probe, $fragment ) ) {
			$hits[] = $no;
		}
	}
	check( 1 === count( $hits ), "exclusion found once ({$reason}): " . count( $hits ) );
	foreach ( $hits as $no ) {
		$matched[ $no ] = true;
		if ( false !== strpos( $fragment, "\n" ) ) {
			$matched[ $no + 1 ] = true;
		}
	}
}
$unlisted = array_diff_key( $left, $matched );
check( array() === $unlisted, 'no unlisted «موبو» line: ' . implode( ', ', array_keys( $unlisted ) ) );
check( count( $left ) <= 23, 'remaining «موبو» lines: ' . count( $left ) );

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
