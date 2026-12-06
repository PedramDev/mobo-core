<?php
/**
 * 10.34.86 group C: admin texts in the remaining plugin files name the provisioned
 * Source brand (Mobo_Core_Source_Brand) instead of a hard-coded «موبو».
 *
 * Proves:
 *   - no «موبو» is left in group C files except the listed exclusions (stored /
 *     compared identifiers, Portal-hashed labels, dead code, customer-facing SMS
 *     labels); the plugin's own name, menu paths, notice prefixes and the vendor
 *     support team use neutral wording (owner decision, 10.34.86);
 *   - the brand call is used where the texts were replaced;
 *   - a few label builders really show the Connection's brand.
 *
 * Run: php tests-dev/brand-c-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;
function check( $label, $ok ) {
	if ( $ok ) { $GLOBALS['__pass']++; echo "  ok   - $label\n"; } else { $GLOBALS['__fail']++; echo "  FAIL - $label\n"; }
}
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }

/* Effective Connection #7, provisioned as «دیجی‌کالا تست». */
class Mobo_Core_Connection_Context {
	public static function get_effective_connection_id() { return 7; }
	public static function get_current_connection_id() { return 7; }
}
class Mobo_Core_Connection_Repository {
	public static function get_by_id( $id ) {
		return 7 === (int) $id ? array( 'id' => 7, 'display_name' => 'دیجی‌کالا تست' ) : null;
	}
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
$M   = 'موبو';

/* ------------------------------------------------------------------ */
echo "[1] no «موبو» left outside the listed exclusions\n";

/* 10.34.86 owner decision: the plugin's own name «موبو» is neutral wording («همگام‌سازی منبع»,
 * «پلاگین», «این افزونه»), the vendor support team is «پشتیبانی پلاگین». What remains is only
 * matched/stored identifiers, Portal-hashed labels, undecided customer-facing texts and dead code. */

/* Whole files left as they are (reason in the value). */
$whole_file = array(
	'class-mobo-core-shipping-wizard.php' => 'retired: never instantiated, apply() returns early; 646 is a compared old default',
);

/* Exact substrings left on purpose, per file; each must still exist (exact list). */
$allowed = array(
	'class-mobo-core-automatic-shipping.php' => array(
		"'محصولات موبو'", "'ایران - ارسال موبو'",              /* identifiers stored in the DB and compared */
		'به Zone موبو منتقل', '%1$d روش موبو در', 'Instance موبو جدید', 'Instance موبو بروزرسانی', /* unreachable legacy installer */
		'برای محصولات غیرموبویی', 'کلاس مجازی محصولات موبو', "'روش ارسال موبو #'", /* only called by the unreachable installer */
	),
	'class-mobo-core-settings.php'           => array(
		"'محصولات موبو و سایر محصولات فروشگاه باید در دو سفارش جداگانه ثبت شوند.'", /* old default, compared in shipping-wizard */
		"'ثبت خودکار سفارش موبو',", "'نگاشت آدرس موبو',",                          /* Portal settings labels feed settingsHash */
	),
	'class-mobo-core-sms-notifications.php'  => array(), /* 10.34.87: SMS order-type labels use the brand (owner decision) */
	'class-wc-mobo-core-shipping-method.php' => array( "'روش ارسال قدیمی موبو (غیرفعال)'", "'روش ارسال قدیمی موبو'" ), /* retired method */
);
$other_groups = array(
	'class-mobo-core-admin.php', 'class-mobo-core-checkout-validator.php',
	'class-mobo-core-order-price-review.php', 'class-mobo-core-source-brand.php',
);
$files = glob( $inc . '*.php' );
$files[] = dirname( $inc ) . '/mobo-core.php';
$leftover = array();
$missing  = array();
foreach ( $files as $path ) {
	$base = basename( $path );
	if ( in_array( $base, $other_groups, true ) || isset( $whole_file[ $base ] ) ) {
		continue;
	}
	$src   = (string) file_get_contents( $path );
	$strip = isset( $allowed[ $base ] ) ? $allowed[ $base ] : array();
	foreach ( $strip as $needle ) {
		if ( 1 !== substr_count( $src, $needle ) ) {
			$missing[] = $base . ': ' . $needle;
		}
	}
	if ( false === strpos( $src, $M ) ) {
		continue;
	}
	$rest = str_replace( $strip, '', $src );
	foreach ( explode( "\n", $rest ) as $i => $line ) {
		if ( false !== strpos( $line, $M ) ) {
			$leftover[] = $base . ':' . ( $i + 1 );
		}
	}
}
check( 'no unlisted «موبو» in group C files' . ( $leftover ? ' (' . implode( ', ', $leftover ) . ')' : '' ), empty( $leftover ) );
check( 'every listed exclusion still exists exactly once' . ( $missing ? ' (' . implode( ' | ', $missing ) . ')' : '' ), empty( $missing ) );
foreach ( $whole_file as $base => $why ) {
	check( "whole-file exclusion still exists: $base", file_exists( $inc . $base ) );
}
$sw_src = (string) file_get_contents( $inc . 'class-mobo-core-shipping-wizard.php' );
check( 'shipping wizard (dead code) keeps exactly its 10 old lines', 10 === count( preg_grep( '/موبو/u', explode( "\n", $sw_src ) ) ) );

/* Neutral wording now used for the plugin's own name and the vendor support team. */
$neutral = array(
	'class-mobo-core-support-access.php'          => array( "const DISPLAY_NAME   = 'پشتیبانی پلاگین';", "'افزونه نتوانست با حساب منبع شما وارد شود.'" ),
	'class-mobo-core-support-admin.php'           => array( '<strong>افزونه نتوانست با حساب منبع شما وارد شود.', 'ارسال امن برای پشتیبانی پلاگین' ),
	'class-mobo-core-rest-controller.php'         => array( '<title>ورود پشتیبانی پلاگین</title>', 'از پشتیبانی پلاگین لینک جدید بخواهید' ),
	'class-mobo-core-store-currency-guard.php'    => array( "'رفتن به «همگام‌سازی منبع ← قیمت‌گذاری»'" ),
	'class-mobo-core-image-refresh-automation.php' => array( '«همگام‌سازی منبع ← تنظیمات پیشرفته ← نوسازی تصاویر»' ),
	'class-mobo-core-product-sync.php'            => array( 'نگه‌داشتن: همگام‌سازی منبع ← بازیابی Revision' ),
	'class-mobo-core-clone-guard.php'             => array( 'هنگام اتصال مرکزی (%s)', 'از پنل مدیریت مرکزی دوباره Provision' ),
	'class-mobo-core-problem-report.php'          => array( 'برای پنل مدیریت مرکزی هم گزارش' ),
	'class-mobo-core-platform-guard.php'          => array( '<strong>فروش محصولات منبع متوقف شده است.</strong>', 'یا با پشتیبانی پلاگین تماس بگیرید' ),
	'class-mobo-core-sms-notifications.php'       => array( "'ارسال پیامک سفارش انجام نشد" ),
	'class-mobo-core-money-legacy-mode.php'       => array( "'<div class=\"notice notice-%1\$s\"><p>%2\$s</p></div>', esc_attr( \$notice['type'] ), esc_html( \$notice['text'] )" ),
	'class-mobo-core-upgrade-coordinator.php'     => array( '<strong>همگام‌سازی و ثبت سفارش در ' ),
);
foreach ( $neutral as $base => $needles ) {
	$src = (string) file_get_contents( $inc . $base );
	foreach ( $needles as $needle ) {
		check( "neutral wording in $base: " . mb_substr( $needle, 0, 50 ), false !== strpos( $src, $needle ) );
	}
}
$main = (string) file_get_contents( dirname( $inc ) . '/mobo-core.php' );
check( 'plugin action link and network-activation message are neutral', false !== strpos( $main, '" dir="rtl">تنظیمات</a>' ) && false !== strpos( $main, "'این افزونه برای شبکه (Network Activate)" ) && false !== strpos( $main, 'Plugin Name: Mobo Core' ) );
$prefix_left = array();
foreach ( $files as $path ) {
	$src = (string) file_get_contents( $path );
	if ( preg_match( '/[\'">]\s*موبو(کور)?:/u', $src ) || false !== strpos( $src, 'موبوکور' ) ) {
		$prefix_left[] = basename( $path );
	}
}
check( 'no «موبو:» / «موبوکور» prefix left in any plugin file' . ( $prefix_left ? ' (' . implode( ', ', $prefix_left ) . ')' : '' ), empty( $prefix_left ) );

/* ------------------------------------------------------------------ */
echo "[2] the brand call is used where texts were replaced\n";
$expect = array(
	'class-mobo-core-remote-shipping-methods.php' => 14,
	'class-mobo-core-support-access.php'   => 2,
	'class-mobo-core-support-admin.php'    => 2,
	'class-mobo-core-automatic-shipping.php' => 1,
	'class-mobo-core-migration-quarantine.php' => 1,
	'class-mobo-core-upgrade-coordinator.php' => 1,
	'class-mobo-core-variation-fields.php' => 2,
	'class-mobo-core-data-health-detectors.php' => 1,
	'class-mobo-core-store-currency-guard.php' => 1,
	'class-mobo-core-clone-guard.php'      => 1,
	'class-mobo-core-revision-recovery-admin.php' => 2,
	'class-mobo-core-money-legacy-mode.php' => 1,
	'class-mobo-core-stuck-variable-detector.php' => 2,
	'class-mobo-core-product-sync.php'     => 1,
	'class-mobo-core-data-health-admin.php' => 1,
	'class-mobo-core-circuit-breaker.php'  => 1,
	'class-mobo-core-problem-wiring.php'   => 1,
);
foreach ( $expect as $base => $min ) {
	$n = substr_count( (string) file_get_contents( $inc . $base ), 'Mobo_Core_Source_Brand::' );
	check( "$base uses Mobo_Core_Source_Brand ($n >= $min)", $n >= $min );
}
$rs = (string) file_get_contents( $inc . 'class-mobo-core-remote-shipping-methods.php' );
$sites = substr_count( $rs, ', $title, $zone_id, Mobo_Core_Source_Brand::name() )' )
	+ substr_count( $rs, ', absint( $zone_id ), Mobo_Core_Source_Brand::name() )' )
	+ substr_count( $rs, "\$zone_id,\n\t\t\t\t\tMobo_Core_Source_Brand::name()\n" );
check( "shipping mapping message: all 4 call sites pass the brand as %3\$s ($sites)", 4 === substr_count( $rs, 'هیچ روش ارسال %3$s نگاشت نشده است.' ) && 4 === $sites );
$sa = (string) file_get_contents( $inc . 'class-mobo-core-support-admin.php' );
check( 'support tab: Source account brand is escaped and uses the checked (default) Connection', 2 === substr_count( $sa, 'esc_html( Mobo_Core_Source_Brand::name( Mobo_Core_Support_Access::default_connection_id() ) )' ) );
$uc = (string) file_get_contents( $inc . 'class-mobo-core-upgrade-coordinator.php' );
check( 'recovery-hold notice: brand lookup cannot break the notice and is escaped', false !== strpos( $uc, "\$brand = 'منبع';\n\t\ttry {" ) && 4 === substr_count( $uc, 'esc_html( $brand )' ) );
$vf = (string) file_get_contents( $inc . 'class-mobo-core-variation-fields.php' );
check( 'variation field: label brand escaped, owner Connection used', false !== strpos( $vf, "'سود اختصاصی ' . esc_html( Mobo_Core_Source_Brand::name( absint( \$context['ownerId'] ?? 0 ) ) ) . ' (مبلغ)'" ) );
$sv = (string) file_get_contents( $inc . 'class-mobo-core-stuck-variable-detector.php' );
check( 'stuck-variable problem title uses the product\'s owning Connection', false !== strpos( $sv, 'Mobo_Core_Source_Brand::name( absint( $cids[ $id ] ?? 0 ) )' ) );
$ml = (string) file_get_contents( $inc . 'class-mobo-core-money-legacy-mode.php' );
check( 'money notices: brand of the row being reported', false !== strpos( $ml, '$brand  = Mobo_Core_Source_Brand::from_row( $row );' ) );
$sms = (string) file_get_contents( $inc . 'class-mobo-core-sms-notifications.php' );
check( 'SMS order-type labels name the brand (10.34.87 owner decision; 10.34.88 adds 2 order-context calls)', false !== strpos( $sms, "'mobo_only' => 'سفارش فقط محصولات ' . \$brand," ) && false !== strpos( $sms, 'Mobo_Core_Source_Brand::name( 1 === count( $ids )' ) && 6 === substr_count( $sms, 'get_scenario_label( $scenario, $order )' ) );

/* ------------------------------------------------------------------ */
echo "[3] label builders show the Connection's brand\n";
require $inc . 'class-mobo-core-source-brand.php';
require $inc . 'class-mobo-core-circuit-breaker.php';
require $inc . 'class-mobo-core-data-health-detectors.php';
require $inc . 'class-mobo-core-migration-quarantine.php';
$brand = Mobo_Core_Source_Brand::name();
check( 'stub brand resolved', 'دیجی‌کالا تست' === $brand );
check( 'circuit lane label', 'ثبت سفارش در دیجی‌کالا تست' === Mobo_Core_Circuit_Breaker::lane_label( 'orderSubmissions' ) && 'صف وب‌هوک (به‌روزرسانی از دیجی‌کالا تست)' === Mobo_Core_Circuit_Breaker::lane_label( 'webhookQueue' ) );
$defs = Mobo_Core_Data_Health_Detectors::definitions();
check( 'data health detector labels', 'محصول تکراری با شناسه دیجی‌کالا تست یکسان' === $defs['dup_product_guid']['label'] && 'محصول دیجی‌کالا تست در زباله‌دان' === $defs['trashed_mobo_products']['label'] );
$all = '';
foreach ( $defs as $d ) { $all .= $d['label'] . $d['fix']; }
check( 'no detector label/fix names «موبو»', false === strpos( $all, $M ) );
$rl = Mobo_Core_Migration_Quarantine::reason_labels();
check( 'quarantine reason labels', 'شناسه دیجی‌کالا تست ناسازگار' === $rl['identity_conflict'] && false === strpos( implode( ' ', $rl ), $M ) );

echo "\n" . $GLOBALS['__pass'] . ' passed, ' . $GLOBALS['__fail'] . " failed\n";
exit( $GLOBALS['__fail'] > 0 ? 1 : 0 );
