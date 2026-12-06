<?php
/**
 * Standalone test (10.34.89, owner request "simpler SMS page"): the pattern
 * editor (one "pattern code" field plus variable rows) renders the saved
 * "pattern:CODE / name:value" text and builds the same text on save, so the
 * sending code is unchanged. The SMS page renders in every state without
 * notices, keeps four cards and never prints the API key.
 *
 * Run: php tests-dev/sms-editor-test.php
 * No WordPress, no network, no database.
 */

error_reporting( E_ALL );
set_error_handler( function ( $no, $str, $file, $line ) { throw new ErrorException( $str . ' @' . basename( $file ) . ':' . $line, 0, $no, $file, $line ); } );
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['opts'] = array();
class WP_Error { private $c; private $m; public function __construct( $c = '', $m = '' ) { $this->c = $c; $this->m = $m; } public function get_error_code() { return $this->c; } public function get_error_message() { return $this->m; } }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) { return (string) $s; }
function wp_kses_post( $s ) { return $s; }
function selected( $a, $b, $echo = true ) { $r = (string) $a === (string) $b ? ' selected="selected"' : ''; if ( $echo ) { echo $r; } return $r; }
function checked( $a, $b = true, $echo = true ) { $r = (string) $a === (string) $b ? ' checked="checked"' : ''; if ( $echo ) { echo $r; } return $r; }
function disabled( $a, $b = true, $echo = true ) { $r = $a === $b ? ' disabled' : ''; if ( $echo ) { echo $r; } return $r; }
function wp_nonce_field( $a = '', $b = '' ) { echo '<input type="hidden" name="_wpnonce">'; }
function submit_button( $t = '', $type = '', $name = '', $wrap = true ) { echo '<button>' . esc_html( $t ) . '</button>'; }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
function wp_unslash( $v ) { return $v; }
function absint( $v ) { return abs( (int) $v ); }
function admin_url( $p = '' ) { return 'http://shop.test/wp-admin/' . $p; }
function wp_specialchars_decode( $s, $q = 0 ) { return $s; }
function get_bloginfo( $k ) { return 'shop'; }
function home_url( $p = '' ) { return 'http://shop.test/'; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function apply_filters( $t, $v ) { return $v; }
final class Mobo_Core_Settings {
	public static function get( $k, $d = '' ) { return get_option( $k, $d ); }
	public static function enabled( $k, $d = '0' ) { return '1' === (string) get_option( $k, $d ); }
	public static function get_int( $k, $d = 0, $min = 0, $max = PHP_INT_MAX ) { return (int) get_option( $k, $d ); }
	public static function defaults() { return array(); }
}
final class Mobo_Core_Iran_Date { public static function format( $f, $t ) { return gmdate( $f, (int) $t ); } }
final class Mobo_Core_Source_Brand { const FALLBACK = 'منبع'; public static function name( $id = 0 ) { return 'موبوتست'; } }
final class Mobo_Core_Wallet_Alert {
	public static $status = array();
	public static function get_status() { return self::$status; }
	public static function threshold_unit_label() { return 'تومان'; }
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-sms-gateway.php';
require $inc . 'class-mobo-core-sms-notifications.php';
require $inc . 'class-mobo-core-admin.php';

$failures = 0;
$count    = 0;
function mobo_assert( $cond, $label ) {
	global $failures, $count;
	$count++;
	if ( $cond ) {
		echo "  ok   - $label\n";
	} else {
		$failures++;
		echo "  FAIL - $label\n";
	}
}

$ref   = new ReflectionClass( 'Mobo_Core_Admin' );
$admin = $ref->newInstanceWithoutConstructor();
function call_private( $name, array $args ) {
	global $ref, $admin;
	$m = $ref->getMethod( $name );
	$m->setAccessible( true );
	ob_start();
	$ret = $m->invokeArgs( $admin, $args );
	$out = ob_get_clean();
	return array( $ret, $out );
}
$tags = Mobo_Core_SMS_Notifications::internal_order_tag_help();

echo "1 editor renders the saved pattern\n";
list( , $html ) = call_private( 'render_sms_template_editor', array( 'k', "pattern:777\norder:{order_number}\nname:{first_name} {last_name}", $tags ) );
mobo_assert( false !== strpos( $html, 'name="k_pcode" dir="ltr" placeholder="کد الگو در پنل" value="777"' ), 'pattern code goes into its own field' );
mobo_assert( 2 === substr_count( $html, 'name="k_pname[]"' ), 'one row per variable' );
mobo_assert( false !== strpos( $html, 'value="order">' ) && false !== strpos( $html, '<option value="{order_number}"  selected="selected">' ), 'a single placeholder is picked in the list' );
mobo_assert( false !== strpos( $html, '<option value="__custom"  selected="selected">' ) && false !== strpos( $html, 'value="{first_name} {last_name}" data-mobo-sms-custom' ), 'a combined value is shown as free text' );
mobo_assert( false === strpos( $html, 'k_plegacy' ), 'a valid pattern is not flagged as old text' );
mobo_assert( false !== strpos( $html, '<textarea name="k"' ), 'the plain text box is still there for Persian WooCommerce SMS' );

list( , $html ) = call_private( 'render_sms_template_editor', array( 'k', 'سفارش {order_id} ثبت شد', $tags ) );
mobo_assert( false !== strpos( $html, 'name="k_plegacy" value="1"' ) && false !== strpos( $html, 'شکل الگو ندارد' ), 'old non-pattern text is flagged and explained' );
mobo_assert( 1 === substr_count( $html, 'name="k_pname[]"' ) && false !== strpos( $html, 'value="" data-mobo-sms-custom' ), 'an empty editor shows one empty row' );

list( , $html ) = call_private( 'render_sms_template_editor', array( 'k', '', $tags ) );
mobo_assert( false === strpos( $html, 'k_plegacy' ) && 1 === substr_count( $html, 'name="k_pname[]"' ), 'an empty template shows one empty row and no warning' );

echo "2 save builds the same text\n";
$_POST = array(
	'k_pcode'   => ' 777 ',
	'k_pname'   => array( 'order', '', 'na:me', 'x', 'y' ),
	'k_pval'    => array( '{order_number}', '{price}', '__custom', '{not_a_tag}', '{price}' ),
	'k_pcustom' => array( 'ignored', '', '{first_name} {last_name}', '', '' ),
);
list( $built ) = call_private( 'sms_pattern_template_from_post', array( 'k', $tags ) );
mobo_assert( "pattern:777\norder:{order_number}\nname:{first_name} {last_name}\nx:\ny:{price}" === $built, 'code, rows in order, free text, nameless row skipped, colon removed, unknown value emptied' );
$parsed = Mobo_Core_SMS_Gateway::parse_pattern_template( $built );
mobo_assert( is_array( $parsed ) && '777' === $parsed['code'] && array( 'order', 'name', 'x', 'y' ) === array_keys( $parsed['vars'] ), 'the built text parses back to the same pattern' );

list( , $html ) = call_private( 'render_sms_template_editor', array( 'k', $built, $tags ) );
$_POST = array( 'k_pcode' => '777', 'k_pname' => array(), 'k_pval' => array(), 'k_pcustom' => array() );
preg_match_all( '/name="k_pname\[\]"[^>]*value="([^"]*)"/', $html, $m );
mobo_assert( array( 'order', 'name', 'x', 'y' ) === $m[1], 'render after save shows the same rows' );

$_POST = array( 'k_pcode' => '', 'k_pname' => array( '' ), 'k_pval' => array( '{price}' ), 'k_pcustom' => array( '' ), 'k_plegacy' => '1' );
list( $built ) = call_private( 'sms_pattern_template_from_post', array( 'k', $tags ) );
mobo_assert( null === $built, 'an empty editor over old text keeps the old text' );

$_POST = array( 'k_pcode' => '', 'k_pname' => array( '' ), 'k_pval' => array( '{price}' ), 'k_pcustom' => array( '' ) );
list( $built ) = call_private( 'sms_pattern_template_from_post', array( 'k', $tags ) );
mobo_assert( '' === $built, 'clearing a pattern clears the template' );

$_POST = array( 'k' => 'plain' );
list( $built ) = call_private( 'sms_pattern_template_from_post', array( 'k', $tags ) );
mobo_assert( null === $built, 'no editor posted: the plain text box is used' );

$_POST = array( 'k_pcode' => '1', 'k_pname' => 'notarray', 'k_pval' => array( array( 'x' ) ) );
list( $built ) = call_private( 'sms_pattern_template_from_post', array( 'k', $tags ) );
mobo_assert( 'pattern:1' === $built, 'malformed posted fields are ignored safely' );

echo "3 the page renders in every state\n";
$base = array( 'mobo_core_sms_notifications_enabled' => '1', 'mobo_core_sms_mixed_enabled' => '1', 'mobo_core_sms_mixed_recipients' => "{customer_mobile}\n09120000000", 'mobo_core_sms_mixed_template' => "pattern:X\na:{order_id}", 'mobo_core_wallet_alert_template' => "pattern:W\nshop:{connection_name}", 'mobo_core_wallet_alert_recipients' => '09120000001' );
$states = array(
	'faraz'      => array( 'mobo_core_sms_gateway_provider' => 'farazsms', 'mobo_core_sms_gateway_secret' => 'SECRET-KEY-123', 'mobo_core_sms_gateway_sender' => '3000505' ),
	'incomplete' => array( 'mobo_core_sms_gateway_provider' => 'melipayamak' ),
	'pwsms'      => array(),
);
foreach ( $states as $state => $extra ) {
	$GLOBALS['opts'] = $base + $extra;
	Mobo_Core_Wallet_Alert::$status = array( 'enabled' => true, 'supported' => true, 'runtimeReady' => true, 'threshold' => 500000, 'notified' => 'incomplete' === $state, 'uncertain' => 'pwsms' === $state, 'testSmsLastAttemptAt' => 1700000000, 'testSmsLastResult' => 'sent' );
	try {
		list( , $html ) = call_private( 'render_sms_tab', array() );
		$ok = true;
	} catch ( Throwable $e ) {
		$ok   = false;
		$html = '';
		echo '    ' . $e->getMessage() . "\n";
	}
	mobo_assert( $ok, "renders without notices: $state" );
	mobo_assert( false === strpos( $html, 'SECRET-KEY-123' ), "never prints the API key: $state" );
	mobo_assert( false !== strpos( $html, 'سرویس پیامک <span' ) && false !== strpos( $html, 'پیامک سفارش <span' ) && false !== strpos( $html, 'هشدار کیف پول <span' ) && false !== strpos( $html, 'راهنمای الگو و شورت‌کدها' ), "four cards: $state" );
	mobo_assert( 1 === substr_count( $html, 'name="mobo_core_sms_mixed_template_pcode"' ) && 1 === substr_count( $html, 'name="mobo_core_wallet_alert_template_pcode"' ), "pattern editor for order and wallet: $state" );
	mobo_assert( false !== strpos( $html, 'value="{customer_mobile}, 09120000000"' ), "recipients shown on one line: $state" );
	mobo_assert( false === strpos( $html, '<details class="mobo-admin-details mobo-ux-secondary-details"' ), "settings are not hidden behind a collapsed block: $state" );
}
$GLOBALS['opts'] = $base + $states['faraz'];
Mobo_Core_Wallet_Alert::$status = array( 'enabled' => true, 'supported' => true, 'runtimeReady' => true, 'notified' => true );
list( , $html ) = call_private( 'render_sms_tab', array() );
mobo_assert( false !== strpos( $html, 'form="mobo-sms-test-order"' ) && false !== strpos( $html, '<form id="mobo-sms-test-order"' ), 'order test sits in the order card and posts its own form' );
mobo_assert( false !== strpos( $html, 'form="mobo-sms-test-wallet"' ) && false !== strpos( $html, 'form="mobo-sms-rearm-wallet"' ), 'wallet test and re-arm sit in the wallet card' );
mobo_assert( 3 === substr_count( $html, '<form id="mobo-sms-' ) && 4 === substr_count( $html, '<form ' ), 'one settings form plus three small forms, none nested' );
$settings_form = substr( $html, strpos( $html, '<form method="post"' ), strpos( $html, '</form>' ) - strpos( $html, '<form method="post"' ) );
mobo_assert( false === strpos( $settings_form, 'name="action" value="mobo_core_test' ), 'the settings form carries no test action' );

$src = file_get_contents( $inc . 'class-mobo-core-admin.php' );
$start = strpos( $src, 'private function render_sms_tab()' );
$end   = strpos( $src, 'private function render_unicode_conversion_panel' );
$page  = substr( $src, $start, $end - $start );
foreach ( array( 'runtime', 'Provider', 'one-shot', 'fence', 'Transport', 'master' ) as $word ) {
	mobo_assert( false === strpos( $page, $word . ' ' ) || false !== strpos( $page, '* ' . $word ), "no jargon on the page: $word" );
}

echo "\n$count assertions, $failures failures (PHP " . PHP_VERSION . ")\n";
exit( $failures ? 1 : 0 );
