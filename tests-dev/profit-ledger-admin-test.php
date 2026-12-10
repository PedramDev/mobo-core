<?php
/**
 * "دفتر سود" admin tab (owner request 2026-12-10): Mobo_Core_Revenue_Admin
 * renders the revenue ledger read-only in every state without PHP notices.
 *
 *  [1] no record yet: an explanation, no table, no pager;
 *  [2] records: 30-day and all-time cards, Persian money units, loss marked,
 *      order links, refunded and legacy badges, "older" pager with the cursor;
 *  [3] summary still building / stale: an info notice; legacy records: a warning;
 *  [4] list read failure: an error notice (never a silent empty ledger);
 *  [5] every value is escaped (a hostile currency code cannot inject markup);
 *  [6] money / percent formatting; no output without manage_options;
 *  [7] wiring: the tab is in the manager navigation, allowed, styled and dispatched
 *      with the selected Connection.
 *
 * Run: php tests-dev/profit-ledger-admin-test.php   (no WordPress, no DB, no network)
 */

error_reporting( E_ALL );
set_error_handler( function ( $no, $str, $file, $line ) { throw new ErrorException( $str . ' @' . basename( $file ) . ':' . $line, 0, $no, $file, $line ); } );
define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['can'] = true;
function current_user_can( $c ) { return $GLOBALS['can']; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function wp_unslash( $v ) { return $v; }
function admin_url( $p = '' ) { return 'http://shop.test/wp-admin/' . $p; }
function add_query_arg( $k, $v, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . rawurlencode( $k ) . '=' . rawurlencode( (string) $v ); }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); }
function wc_get_order_status_name( $s ) { $m = array( 'refunded' => 'مسترد شده', 'cancelled' => 'لغو شده' ); return isset( $m[ $s ] ) ? $m[ $s ] : $s; }
final class Mobo_Core_Iran_Date { public static function format( $f, $t ) { return 'IR:' . gmdate( 'Y-m-d', (int) $t ); } }

/* Fake ledger: the tab only reads get_summary() and list_records(). */
final class Mobo_Core_Revenue_Ledger {
	public static $summary = array();
	public static $list = array();
	public static $calls = array();
	public function get_summary( $c = 0 ) { self::$calls[] = array( 'summary', $c ); return self::$summary; }
	public function list_records( $c = 0, $before = 0, $limit = 25 ) { self::$calls[] = array( 'list', $c, $before, $limit ); return self::$list; }
	public static function status_excluded( $s ) { return in_array( $s, array( 'refunded', 'cancelled' ), true ); }
}

require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-revenue-admin.php';

$failures = 0; $count = 0;
function mobo_assert( $cond, $label ) { global $failures, $count; $count++; echo ( $cond ? '  ok   - ' : '  FAIL - ' ) . $label . "\n"; if ( ! $cond ) { $failures++; } }
function render( $conn = 7, $before = null ) {
	if ( null === $before ) { unset( $_GET['before'] ); } else { $_GET['before'] = (string) $before; }
	Mobo_Core_Revenue_Ledger::$calls = array();
	ob_start();
	Mobo_Core_Revenue_Admin::render_tab( $conn, 'http://shop.test/wp-admin/admin.php?page=mobo-core&tab=profit', 'موبوتست' );
	return ob_get_clean();
}
function agg( $cur, $orders, $sales, $cost ) {
	$p = $sales - $cost;
	return array( 'currency' => $cur, 'orderCount' => $orders, 'itemCount' => $orders, 'quantity' => $orders, 'customerSales' => $sales, 'customerTax' => 0, 'moboCost' => $cost, 'grossProfit' => $p, 'grossMarginPercent' => $sales > 0 ? round( $p / $sales * 100, 2 ) : 0 );
}
function row( $id, $sales, $cost, $extra = array() ) {
	return array_merge( array( 'orderId' => $id, 'moboOrderId' => 9000 + $id, 'connectionId' => 7, 'currency' => 'IRT', 'itemCount' => 1, 'quantity' => 2, 'customerSales' => $sales, 'moboCost' => $cost, 'grossProfit' => $sales - $cost, 'grossMarginPercent' => round( ( $sales - $cost ) / $sales * 100, 2 ), 'orderCompletedAt' => '2026-12-01T10:00:00+00:00', 'calculatedAt' => '2026-12-01T10:00:00+00:00', 'customerTax' => 0, 'orderStatus' => 'completed', 'legacyUnconverted' => false ), $extra );
}
$empty_summary = array( 'summaryStatus' => 'complete', 'recordCount' => 0, 'allTime' => array(), 'last30Days' => array(), 'recent' => array(), 'legacyUnconverted' => array( 'recordCount' => 0, 'totals' => array() ) );

echo "[1] no record yet\n";
Mobo_Core_Revenue_Ledger::$summary = $empty_summary;
Mobo_Core_Revenue_Ledger::$list = array( 'records' => array(), 'nextBefore' => 0, 'error' => false );
$h = render();
mobo_assert( false !== strpos( $h, 'هنوز سودی ثبت نشده است' ), 'empty ledger explains when the first record appears' );
mobo_assert( false === strpos( $h, '<table' ) && false === strpos( $h, 'سفارش‌های قدیمی‌تر' ), 'no table and no pager when empty' );
mobo_assert( false !== strpos( $h, 'سود ناخالص</strong> =' ) && false !== strpos( $h, 'هزینه‌ی ارسال، مالیات' ), 'the rule (what profit means, what is not in it) is shown' );
mobo_assert( array( array( 'summary', 7 ), array( 'list', 7, 0, 25 ) ) === Mobo_Core_Revenue_Ledger::$calls, 'reads the selected Connection, newest page of 25' );

echo "[2] records\n";
Mobo_Core_Revenue_Ledger::$summary = array(
	'summaryStatus' => 'complete', 'recordCount' => 3,
	'allTime' => array( agg( 'IRT', 3, 2300000, 2050000 ) ),
	'last30Days' => array( agg( 'IRT', 2, 1500000, 1350000 ) ),
	'legacyUnconverted' => array( 'recordCount' => 0, 'totals' => array() ),
);
Mobo_Core_Revenue_Ledger::$list = array(
	'records' => array(
		row( 312, 1000000, 800000 ),
		row( 311, 500000, 550000 ),
		row( 305, 800000, 700000, array( 'orderStatus' => 'refunded' ) ),
	),
	'nextBefore' => 305, 'error' => false,
);
$h = render();
mobo_assert( false !== strpos( $h, '۳۰ روز گذشته' ) && false !== strpos( $h, 'از ابتدا تا امروز' ), 'both periods are shown' );
mobo_assert( false !== strpos( $h, '2,300,000 تومان' ) && false !== strpos( $h, '250,000 تومان' ), 'all-time sales and profit in toman' );
mobo_assert( false !== strpos( $h, '10.9٪' ), 'all-time margin as a percent' );
mobo_assert( false !== strpos( $h, '−50,000 تومان' ) && false !== strpos( $h, 'class="is-loss"' ), 'a loss is shown negative and marked' );
mobo_assert( 3 === substr_count( $h, 'post.php?post=' ), 'each order links to its edit screen' );
mobo_assert( false !== strpos( $h, 'مسترد شده' ), 'an order refunded after completion carries its status badge' );
mobo_assert( 1 === substr_count( $h, 'class="is-legacy"' ) && false !== strpos( $h, 'در جمع‌ها حساب نمی‌شود' ), 'the refunded row has its profit struck through and says it is not counted' );
mobo_assert( false !== strpos( $h, 'tab=profit&amp;before=305' ), 'the older-orders link continues below the last order shown' );
mobo_assert( false === strpos( $h, 'جدیدترین‌ها' ), 'no back-to-newest link on the first page' );
mobo_assert( false !== strpos( $h, 'IR:2026-12-01' ), 'completion date in the Iranian calendar helper' );
mobo_assert( false !== strpos( $h, 'مجموع: 3 سفارش' ), 'total record count shown' );
$h2 = render( 7, 305 );
mobo_assert( false !== strpos( $h2, 'جدیدترین‌ها' ) && array( 'list', 7, 305, 25 ) === Mobo_Core_Revenue_Ledger::$calls[1], 'a later page passes the cursor and offers the way back' );

echo "[3] building / stale / legacy\n";
Mobo_Core_Revenue_Ledger::$summary['summaryStatus'] = 'partial-building';
mobo_assert( false !== strpos( render(), 'هنوز کامل محاسبه نشده‌اند' ), 'partial summary is announced' );
Mobo_Core_Revenue_Ledger::$summary['summaryStatus'] = 'stale-rebuilding';
mobo_assert( false !== strpos( render(), 'آخرین محاسبه‌ی کامل' ), 'stale summary is announced' );
Mobo_Core_Revenue_Ledger::$summary['summaryStatus'] = 'complete';
Mobo_Core_Revenue_Ledger::$summary['legacyUnconverted']['recordCount'] = 2;
Mobo_Core_Revenue_Ledger::$list['records'][] = row( 290, 2000000, 15000000, array( 'legacyUnconverted' => true ) );
$h = render();
mobo_assert( false !== strpos( $h, '2 سفارش قدیمی' ) && false !== strpos( $h, 'notice-warning' ), 'legacy records get a warning with their count' );
mobo_assert( false !== strpos( $h, 'سود نامعتبر' ) && false !== strpos( $h, 'class="is-legacy"' ), 'a legacy row is labelled and its profit struck through' );
mobo_assert( false !== strpos( $h, 'مجموع: 5 سفارش' ), 'total includes legacy records' );
Mobo_Core_Revenue_Ledger::$summary['excludedAfterCompletion'] = array( 'recordCount' => 1, 'statuses' => array( 'refunded', 'cancelled' ) );
$h = render();
mobo_assert( false !== strpos( $h, '1 سفارش بعد از تکمیل مسترد یا لغو شده‌اند' ), 'refunded/cancelled orders left out of the totals are explained' );
mobo_assert( false !== strpos( $h, 'مجموع: 6 سفارش' ), 'total includes the excluded orders (they stay in the list)' );
mobo_assert( false === strpos( $h, '<button' ) && false === strpos( $h, '<form' ) && false === strpos( $h, '<input' ), 'read-only page: no button, form or input' );

echo "[4] read failure\n";
Mobo_Core_Revenue_Ledger::$list = array( 'records' => array(), 'nextBefore' => 0, 'error' => true );
$h = render();
mobo_assert( false !== strpos( $h, 'خواندن فهرست سفارش‌ها از پایگاه داده ناموفق بود' ), 'a failed list read is shown as an error' );

echo "[5] escaping\n";
Mobo_Core_Revenue_Ledger::$summary['allTime'] = array( agg( '<script>x</script>', 1, 10, 5 ) );
Mobo_Core_Revenue_Ledger::$list = array( 'records' => array( row( 1, 10, 5, array( 'currency' => '<img src=x onerror=1>', 'orderStatus' => '<b>x' ) ) ), 'nextBefore' => 0, 'error' => false );
$h = render();
mobo_assert( false === strpos( $h, '<script>' ) && false === strpos( $h, '<img' ) && false === strpos( $h, '<b>x' ), 'hostile values never reach the page as markup' );

echo "[6] formatting and capability\n";
mobo_assert( '1,250,000 تومان' === Mobo_Core_Revenue_Admin::money( 1250000.4, 'IRT' ), 'toman, no decimals' );
mobo_assert( '12,500,000 ریال' === Mobo_Core_Revenue_Admin::money( 12500000, 'irr' ), 'rial, case-insensitive code' );
mobo_assert( '−3,000 تومان' === Mobo_Core_Revenue_Admin::money( -3000, 'IRT' ), 'negative amount' );
mobo_assert( '0 تومان' === Mobo_Core_Revenue_Admin::money( -0.2, 'IRT' ), 'a rounding-zero loss is not shown as minus zero' );
mobo_assert( '12.50 USD' === Mobo_Core_Revenue_Admin::money( 12.5, 'USD' ), 'unknown currency keeps its code and two decimals' );
mobo_assert( '12.50' === Mobo_Core_Revenue_Admin::money( 12.5, '-' ), 'no currency code: number only' );
mobo_assert( '-7.3٪' === Mobo_Core_Revenue_Admin::percent( -7.25 ) || '-7.2٪' === Mobo_Core_Revenue_Admin::percent( -7.25 ), 'percent with one decimal' );
mobo_assert( '—' === Mobo_Core_Revenue_Admin::date_label( '' ) && '—' === Mobo_Core_Revenue_Admin::date_label( 'not a date' ), 'missing or bad date shows a dash' );
$GLOBALS['can'] = false;
mobo_assert( '' === render(), 'nothing without manage_options' );
$GLOBALS['can'] = true;

echo "[7] wiring in the admin\n";
$src = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-admin.php' );
mobo_assert( 1 === preg_match( "/'pricing'\s*=> 'قیمت‌گذاری',\s*'profit'\s*=> 'دفتر سود',/u", $src ), 'manager navigation lists «دفتر سود» right after pricing (side menu and admin bar use the same list)' );
mobo_assert( 1 === preg_match( "/\\\$allowed_tabs = array\([^;]*'profit',/s", $src ), 'profit is an allowed tab' );
mobo_assert( 1 === preg_match( "/\\\$remaining_tabs = array\([^;]*'profit'/", $src ), 'profit tab loads the shared page styles' );
mobo_assert( false !== strpos( $src, "Mobo_Core_Revenue_Admin::render_tab( \$this->current_admin_connection_id(), \$this->admin_page_url( array( 'tab' => 'profit' ) ), \$brand )" ), 'dispatch passes the selected Connection and a tab URL that keeps it' );
mobo_assert( 1 === preg_match( "/'profit'\s*=> array\( 'دفتر سود',/u", $src ), 'the tab has a page title' );
$css = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/assets/admin/css/pages/remaining.css' );
mobo_assert( false !== strpos( $css, '.mobo-profit-table td.is-loss' ) && false !== strpos( $css, '.mobo-admin--profit .notice.inline' ), 'tab styles present and scoped' );

echo "\n" . ( $failures ? "FAILED {$failures} of {$count}" : "PASS: {$count} checks" ) . "\n";
exit( $failures ? 1 : 0 );
