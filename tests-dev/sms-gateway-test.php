<?php
/**
 * Standalone test (10.34.88, owner decision): order SMS and the wallet alert
 * work without Persian WooCommerce SMS through the built-in pattern gateway
 * (Kavenegar, sms.ir, IPPanel Edge, Melipayamak, FarazSMS). When a provider is
 * selected it always wins; pattern sends only; one request per recipient; the
 * order one-shot fence is unchanged; the API key never leaks.
 *
 * Run: php tests-dev/sms-gateway-test.php
 * No WordPress, no network, no database.
 */

require __DIR__ . '/stubs.php';

function wp_specialchars_decode( $s, $q = 0 ) { return (string) $s; }
function get_bloginfo( $k ) { return 'فروشگاه تست'; }
function home_url( $p = '' ) { return 'https://shop.test/'; }

/* Scripted HTTP. */
$GLOBALS['t_http_calls']     = array();
$GLOBALS['t_http_responses'] = array();
function wp_remote_post( $url, $args ) {
	$GLOBALS['t_http_calls'][] = array( 'url' => $url, 'args' => $args );
	return empty( $GLOBALS['t_http_responses'] ) ? new WP_Error( 'http_request_failed', 'no scripted response' ) : array_shift( $GLOBALS['t_http_responses'] );
}
function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? $r['code'] : 0; }
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? $r['body'] : ''; }
function t_resp( $code, $body ) { return array( 'code' => $code, 'body' => is_string( $body ) ? $body : json_encode( $body, JSON_UNESCAPED_UNICODE ) ); }
function t_reset_http() { $GLOBALS['t_http_calls'] = array(); $GLOBALS['t_http_responses'] = array(); }

/* Persian WooCommerce SMS spy: must never be used while a provider is selected. */
$GLOBALS['t_pwsms_calls'] = 0;
class T_PWSMS {
	public function send_sms( $args ) { $GLOBALS['t_pwsms_calls']++; return true; }
}
function PWSMS() { return new T_PWSMS(); }

class WC_Order_Item_Product {
	public $name; public $qty; public $mobo;
	public function __construct( $name, $qty, $mobo ) { $this->name = $name; $this->qty = $qty; $this->mobo = $mobo; }
	public function get_product() { return null; }
	public function get_product_id() { return $this->mobo ? 1 : 2; }
	public function get_variation_id() { return 0; }
	public function get_name() { return $this->name; }
	public function get_quantity() { return $this->qty; }
	public function get_meta( $k, $s = true ) { return ''; }
}
class WC_Order {
	public $id = 501; public $meta = array(); public $notes = array(); public $items = array();
	public $phone = '0912 345 6789';
	public function get_id() { return $this->id; }
	public function get_order_number() { return (string) $this->id; }
	public function get_items( $t = 'line_item' ) { return $this->items; }
	public function get_meta( $k, $s = true ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function delete_meta_data( $k ) { unset( $this->meta[ $k ] ); }
	public function save() { return $this->id; }
	public function add_order_note( $n ) { $this->notes[] = $n; }
	public function get_billing_phone() { return $this->phone; }
	public function get_billing_first_name() { return 'علی'; }
	public function get_billing_last_name() { return 'رضایی'; }
	public function get_total() { return 1250000; }
	public function get_status() { return 'processing'; }
	public function get_shipping_method() { return 'پست'; }
}
$GLOBALS['t_order'] = null;
function wc_get_order( $id ) { return $GLOBALS['t_order']; }
final class Mobo_Core_Connection_Context {
	public static $id = 7;
	public static function get_effective_connection_id() { return self::$id; }
}
final class Mobo_Core_Connection_Repository {
	public static function get_by_id( $id ) { return 7 === (int) $id ? array( 'id' => 7, 'display_name' => 'فروشگاه دوم' ) : null; }
}
final class Mobo_Core_Product_Identity_Policy {
	public static function is_mobo_product( $p, $pid, $vid ) { return 1 === (int) $pid; }
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-sms-gateway.php';
require $inc . 'class-mobo-core-sms-notifications.php';

$G = 'Mobo_Core_SMS_Gateway';
function t_opts( $o ) {
	foreach ( array( 'provider', 'secret', 'username', 'sender' ) as $k ) {
		unset( $GLOBALS['mobo_test_options'][ 'mobo_core_sms_gateway_' . $k ] );
	}
	foreach ( $o as $k => $v ) {
		$GLOBALS['mobo_test_options'][ 'mobo_core_sms_gateway_' . $k ] = $v;
	}
}
const T_KEY = 'SeCrEtKeY-123/xyz';

echo "1 template parsing and rendering\n";
$p = $G::parse_pattern_template( "pattern:abc123\norder:{order_id}\n\nname : {customer_name}\n" );
mobo_assert( ! is_wp_error( $p ) && 'abc123' === $p['code'] && array( 'order' => '{order_id}', 'name' => '{customer_name}' ) === $p['vars'], 'pattern line and name:value lines parsed' );
mobo_assert_error( $G::ERR_PATTERN, $G::parse_pattern_template( "order:{order_id}" ), 'missing pattern line refused' );
mobo_assert_error( $G::ERR_PATTERN, $G::parse_pattern_template( "pattern:1\nسلام {order_id}" ), 'plain-text line refused (pattern only)' );
mobo_assert_error( $G::ERR_PATTERN, $G::parse_pattern_template( "pattern:1\na:1\na:2" ), 'duplicate variable refused' );
mobo_assert_error( $G::ERR_PATTERN, $G::parse_pattern_template( "pattern:1\npattern:2" ), 'two pattern lines refused' );
$v = $G::render_vars( array( 'a' => '{order_id}', 'b' => "  \u{200C}", 'c' => "x\ny" ), array( '{order_id}' => '77' ) );
mobo_assert( array( 'a' => '77', 'b' => '-', 'c' => 'x y' ) === $v, 'placeholders replaced; empty/zero-width value -> "-"; newline flattened' );
mobo_assert_error( $G::ERR_PLACEHOLDER, $G::render_vars( array( 'a' => '{nope}' ), array() ), 'unknown placeholder refused' );
$v = $G::render_vars( array( 'n' => '{customer_name}', 'u' => '{Order_ID}' ), array( '{customer_name}' => 'علی {VIP} {site_url}', '{order_id}' => '9', '{site_url}' => 'https://x/' ) );
mobo_assert( ! is_wp_error( $v ) && 'علی {VIP} {site_url}' === $v['n'] && '9' === $v['u'], 'review: braces in customer data do not block or expand (single pass); tags are case-insensitive' );

echo "2 readiness\n";
t_opts( array() );
mobo_assert( ! $G::selected(), 'nothing selected by default' );
mobo_assert_error( $G::ERR_NOT_READY, $G::prepare( array( '09123456789' ), 'p', array( 'token' => 'x' ) ), 'prepare refuses when no provider' );
t_opts( array( 'provider' => 'kavenegar' ) );
mobo_assert( $G::selected() && ! $G::is_ready() && array( 'کلید API' ) === $G::missing_settings(), 'provider without key: selected, not ready' );
t_opts( array( 'provider' => 'farazsms', 'secret' => T_KEY ) );
mobo_assert( ! $G::is_ready() && in_array( 'شماره خط ارسال', $G::missing_settings(), true ), 'FarazSMS needs a sending line' );
t_opts( array( 'provider' => 'melipayamak', 'secret' => T_KEY ) );
mobo_assert( in_array( 'نام کاربری پنل', $G::missing_settings(), true ), 'Melipayamak needs a username' );
t_opts( array( 'provider' => 'bogus', 'secret' => T_KEY ) );
mobo_assert( ! $G::selected(), 'unknown provider value is ignored' );

echo "3 request shapes\n";
t_opts( array( 'provider' => 'kavenegar', 'secret' => T_KEY ) );
$r = $G::prepare( array( '09123456789', '09351111111' ), 'order-paid', array( 'token' => '501', 'token10' => 'علی رضایی' ) );
mobo_assert( is_array( $r ) && 2 === count( $r ), 'one request per recipient' );
mobo_assert( 'https://api.kavenegar.com/v1/' . rawurlencode( T_KEY ) . '/verify/lookup.json' === $r[0]['url'], 'Kavenegar: key in path' );
mobo_assert( array( 'receptor' => '09123456789', 'template' => 'order-paid', 'token' => '501', 'token10' => 'علی رضایی' ) === $r[0]['args']['body'] && 15 === $r[0]['args']['timeout'], 'Kavenegar: form body, 15s timeout' );
mobo_assert_error( $G::ERR_VALUE, $G::prepare( array( '09123456789' ), 'p', array( 'token' => 'علی رضایی' ) ), 'Kavenegar: space in token refused' );
mobo_assert_error( $G::ERR_PATTERN, $G::prepare( array( '09123456789' ), 'p', array( 'token' => '1', 'name' => 'x' ) ), 'Kavenegar: only token names' );
mobo_assert_error( $G::ERR_PATTERN, $G::prepare( array( '09123456789' ), 'p', array( 'token2' => '1' ) ), 'Kavenegar: token required' );

t_opts( array( 'provider' => 'smsir', 'secret' => T_KEY ) );
$r = $G::prepare( array( '09123456789' ), '123456', array( 'Code' => '12345' ) );
$b = json_decode( $r[0]['args']['body'], true );
mobo_assert( 'https://api.sms.ir/v1/send/verify' === $r[0]['url'] && T_KEY === $r[0]['args']['headers']['x-api-key'], 'sms.ir: endpoint and x-api-key' );
mobo_assert( array( 'mobile' => '9123456789', 'templateId' => 123456, 'parameters' => array( array( 'name' => 'Code', 'value' => '12345' ) ) ) === $b, 'sms.ir: 10-digit mobile, int templateId, parameters list' );
mobo_assert_error( $G::ERR_VALUE, $G::prepare( array( '09123456789' ), '1', array( 'a' => str_repeat( 'ب', 26 ) ) ), 'sms.ir: value over 25 chars refused' );
mobo_assert_error( $G::ERR_PATTERN, $G::prepare( array( '09123456789' ), 'abc', array() ), 'sms.ir: non-numeric template refused' );

t_opts( array( 'provider' => 'ippanel_edge', 'secret' => T_KEY, 'sender' => '3000505' ) );
$r = $G::prepare( array( '09123456789' ), 'pat1', array( 'name' => 'علی' ) );
$b = json_decode( $r[0]['args']['body'], true );
mobo_assert( 'https://edge.ippanel.com/v1/api/send' === $r[0]['url'] && T_KEY === $r[0]['args']['headers']['Authorization'], 'IPPanel Edge: endpoint, raw key in Authorization' );
mobo_assert( array( 'sending_type' => 'pattern', 'from_number' => '+983000505', 'code' => 'pat1', 'recipients' => array( '+989123456789' ), 'params' => array( 'name' => 'علی' ) ) === $b, 'IPPanel Edge: E.164 sender and recipient, params object' );
mobo_assert( '+983000505' === $G::e164( '03000505' ) && '+983000505' === $G::e164( '983000505' ) && '+983000505' === $G::e164( '+983000505' ), 'E.164 conversion' );

t_opts( array( 'provider' => 'melipayamak', 'secret' => T_KEY, 'username' => 'shop' ) );
$r = $G::prepare( array( '09123456789' ), '4521', array( 'x' => 'علی', 'y' => '501' ) );
mobo_assert( 'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber' === $r[0]['url'] && array( 'username' => 'shop', 'password' => T_KEY, 'text' => 'علی;501', 'to' => '09123456789', 'bodyId' => 4521 ) === $r[0]['args']['body'], 'Melipayamak: form, values joined with ; in order' );
mobo_assert_error( $G::ERR_VALUE, $G::prepare( array( '09123456789' ), '1', array( 'x' => 'a;b' ) ), 'Melipayamak: ";" in value refused' );

t_opts( array( 'provider' => 'farazsms', 'secret' => T_KEY, 'sender' => '۳۰۰۰۵۰۵' ) );
$r = $G::prepare( array( '09123456789' ), 'SJ3FgPrE0C', array( 'var1' => '1' ) );
$b = json_decode( $r[0]['args']['body'], true );
mobo_assert( 'https://api.iranpayamak.com/ws/v1/sms/pattern' === $r[0]['url'] && T_KEY === $r[0]['args']['headers']['Api-Key'], 'FarazSMS: endpoint and Api-Key header' );
mobo_assert( array( 'code' => 'SJ3FgPrE0C', 'recipient' => '09123456789', 'attributes' => array( 'var1' => '1' ), 'line_number' => '3000505', 'number_format' => 'english' ) === $b, 'FarazSMS: attributes object, line digits, number_format english' );
mobo_assert( false !== strpos( $G::prepare( array( '09123456789' ), 'P', array() )[0]['args']['body'], '"attributes":{}' ), 'FarazSMS: no variables -> attributes {} (object, not [])' );
mobo_assert_error( $G::ERR_PATTERN, $G::prepare( array( '09123456789' ), 'P', array( 'نام' => 'x' ) ), 'FarazSMS: non-English variable name refused' );
t_opts( array( 'provider' => 'farazsms', 'secret' => T_KEY, 'sender' => '+983000505' ) );
mobo_assert_error( $G::ERR_NOT_READY, $G::prepare( array( '09123456789' ), 'P', array() ), 'review: FarazSMS line with + is refused, not rewritten' );
$o = $G::interpret( 'farazsms', t_resp( 201, array( 'status' => 'success', 'warnings' => array( array( 'message' => array( 'a', 'b' ), 'remedy' => array( 'c' ) ) ) ) ) );
mobo_assert( $o['ok'] && 'a b — c' === $o['warnings'][0], 'review: array warning fields are flattened (no notice)' );
t_opts( array( 'provider' => 'farazsms', 'secret' => T_KEY, 'sender' => '3000505' ) );
mobo_assert_error( $G::ERR_RECIPIENT, $G::prepare( array( '0212345678' ), 'P', array() ), 'non-mobile recipient refused' );

echo "4 responses\n";
mobo_assert( $G::interpret( 'kavenegar', t_resp( 200, array( 'return' => array( 'status' => 200 ) ) ) )['ok'], 'Kavenegar success' );
$o = $G::interpret( 'kavenegar', t_resp( 401, array( 'return' => array( 'status' => 401, 'message' => 'bad key ' . T_KEY ) ) ) );
mobo_assert( ! $o['ok'] && false === strpos( $o['reason'], T_KEY ) && false !== strpos( $o['reason'], '[redacted]' ), 'Kavenegar failure; echoed key redacted' );
t_opts( array( 'provider' => 'kavenegar', 'secret' => T_KEY ) );
$o = $G::interpret( 'kavenegar', new WP_Error( 'x', 'cURL error 6: https://api.kavenegar.com/v1/' . rawurlencode( T_KEY ) . '/verify' ) );
mobo_assert( ! $o['ok'] && false === strpos( $o['reason'], rawurlencode( T_KEY ) ) && false === strpos( $o['reason'], T_KEY ), 'transport error text with the key URL is redacted' );
mobo_assert( $G::interpret( 'smsir', t_resp( 200, array( 'status' => 1, 'message' => 'موفق', 'data' => array( 'messageId' => 5 ) ) ) )['ok'], 'sms.ir success (status 1)' );
mobo_assert( ! $G::interpret( 'smsir', t_resp( 400, array( 'status' => 113, 'message' => 'قالب یافت نشد' ) ) )['ok'], 'sms.ir failure' );
mobo_assert( $G::interpret( 'ippanel_edge', t_resp( 200, array( 'meta' => array( 'status' => true ) ) ) )['ok'], 'IPPanel success (meta.status true)' );
mobo_assert( ! $G::interpret( 'ippanel_edge', t_resp( 200, array( 'meta' => array( 'status' => 'true' ) ) ) )['ok'], 'IPPanel: string "true" is not success' );
mobo_assert( $G::interpret( 'melipayamak', t_resp( 200, array( 'Value' => '1234567890123456789', 'RetStatus' => 1 ) ) )['ok'], 'Melipayamak success (long recId)' );
mobo_assert( ! $G::interpret( 'melipayamak', t_resp( 200, array( 'Value' => '-110', 'StrRetStatus' => 'Error' ) ) )['ok'], 'Melipayamak short error value is a failure' );
$o = $G::interpret( 'farazsms', t_resp( 201, array( 'status' => 'success', 'data' => 9, 'warnings' => array( array( 'code' => 'service_pattern_on_non_service_line', 'message' => 'خط خدماتی نیست', 'remedy' => 'از خط خدماتی استفاده کنید' ) ) ) ) );
mobo_assert( $o['ok'] && 1 === count( $o['warnings'] ) && false !== strpos( $o['warnings'][0], 'خط خدماتی نیست' ), 'FarazSMS 201 success with warning surfaced' );
$o = $G::interpret( 'farazsms', t_resp( 422, array( 'status' => 'error', 'message' => 'invalid', 'data' => array( 'line_number' => array( 'line number صحیح نمی باشد' ) ) ) ) );
mobo_assert( ! $o['ok'] && false !== strpos( $o['reason'], 'line number' ), 'FarazSMS 422 shows the field error' );
mobo_assert( ! $G::interpret( 'farazsms', t_resp( 200, array( 'status' => 'error' ) ) )['ok'], 'FarazSMS 2xx with status error is a failure' );

echo "5 order SMS through the built-in gateway\n";
$GLOBALS['mobo_test_options']['mobo_core_sms_notifications_enabled'] = '1';
$GLOBALS['mobo_test_options']['mobo_core_sms_mixed_enabled']         = '1';
$GLOBALS['mobo_test_options']['mobo_core_sms_mixed_recipients']      = "{customer_mobile}\n09351111111";
$GLOBALS['mobo_test_options']['mobo_core_sms_mixed_template']        = "pattern:SJ3\norder:{order_number}\nname:{customer_name}\nprice:{price}\ntype:{mobo_order_type}";
t_opts( array( 'provider' => 'farazsms', 'secret' => T_KEY, 'sender' => '3000505' ) );
function t_new_order() {
	$o = new WC_Order();
	$o->items = array( new WC_Order_Item_Product( 'گوشی', 1, true ), new WC_Order_Item_Product( 'قاب', 2, false ) );
	$GLOBALS['t_order'] = $o;
	return $o;
}
$sms = new Mobo_Core_SMS_Notifications();

t_reset_http();
$order = t_new_order();
$GLOBALS['t_http_responses'] = array( t_resp( 201, array( 'status' => 'success', 'data' => 1 ) ), t_resp( 201, array( 'status' => 'success', 'data' => 2 ) ) );
$res = $sms->maybe_send_for_order( $order );
mobo_assert( true === $res, 'mixed order SMS accepted for both recipients' );
mobo_assert( 2 === count( $GLOBALS['t_http_calls'] ) && 0 === $GLOBALS['t_pwsms_calls'], 'two provider calls, Persian WooCommerce SMS never called' );
$b1 = json_decode( $GLOBALS['t_http_calls'][0]['args']['body'], true );
mobo_assert( '09123456789' === $b1['recipient'] && array( 'order' => '501', 'name' => 'علی رضایی', 'price' => '1,250,000', 'type' => 'mixed' ) === $b1['attributes'], 'customer mobile normalized; order values rendered' );
mobo_assert( '' !== $order->get_meta( Mobo_Core_SMS_Notifications::META_SENT_PREFIX . 'mixed' ) && '' === $order->get_meta( Mobo_Core_SMS_Notifications::META_FENCE_PREFIX . 'mixed' ), 'sent marker set, fence cleared' );
t_reset_http();
mobo_assert( false === $sms->maybe_send_for_order( $order ) && 0 === count( $GLOBALS['t_http_calls'] ), 'second run sends nothing (one-shot)' );

t_reset_http();
$order = t_new_order();
$GLOBALS['mobo_test_options']['mobo_core_sms_mixed_template'] = "pattern:SJ3\norder:{order_number}\nx:{unknown_tag}";
$res = $sms->maybe_send_for_order( $order );
mobo_assert_error( $G::ERR_PLACEHOLDER, $res, 'unknown placeholder: refused' );
mobo_assert( 0 === count( $GLOBALS['t_http_calls'] ) && '' === $order->get_meta( Mobo_Core_SMS_Notifications::META_FENCE_PREFIX . 'mixed' ), 'refused before the fence: no call, no fence (a fixed template can still send)' );
mobo_assert( false !== strpos( implode( ' ', $order->notes ), '{unknown_tag}' ), 'order note names the unknown placeholder' );

t_reset_http();
$order = t_new_order();
$GLOBALS['mobo_test_options']['mobo_core_sms_mixed_template'] = "pattern:SJ3\norder:{order_number}";
$GLOBALS['t_http_responses'] = array( t_resp( 201, array( 'status' => 'success', 'data' => 1 ) ), new WP_Error( 'http_request_failed', 'timeout' ) );
$res = $sms->maybe_send_for_order( $order );
mobo_assert_error( 'mobo_core_sms_send_failed', $res, 'partial acceptance is a failure' );
mobo_assert( 2 === count( $GLOBALS['t_http_calls'] ), 'every recipient attempted once' );
mobo_assert( '' !== $order->get_meta( Mobo_Core_SMS_Notifications::META_FENCE_PREFIX . 'mixed' ) && '' === $order->get_meta( Mobo_Core_SMS_Notifications::META_SENT_PREFIX . 'mixed' ), 'fence kept, no sent marker (no automatic replay)' );
$note = end( $order->notes );
mobo_assert( false !== strpos( $note, '09123456789' ) && false !== strpos( $note, 'نامشخص' ) && false === strpos( $note, T_KEY ), 'note lists accepted and uncertain numbers, never the key' );
t_reset_http();
mobo_assert( false === $sms->maybe_send_for_order( $order ) && 0 === count( $GLOBALS['t_http_calls'] ), 'fenced order is not replayed' );

t_reset_http();
$order = t_new_order();
t_opts( array( 'provider' => 'farazsms', 'secret' => T_KEY ) ); // sender missing
$res = $sms->maybe_send_for_order( $order );
mobo_assert_error( $G::ERR_NOT_READY, $res, 'selected but incomplete provider: not ready' );
mobo_assert( 0 === count( $GLOBALS['t_http_calls'] ) && 0 === $GLOBALS['t_pwsms_calls'], 'no silent fallback to Persian WooCommerce SMS' );

t_reset_http();
$order = t_new_order();
t_opts( array() ); // built-in gateway off -> old PWSMS path
$GLOBALS['mobo_test_options']['mobo_core_sms_mixed_template'] = 'سفارش {order_id}';
$res = $sms->maybe_send_for_order( $order );
mobo_assert( true === $res && 1 === $GLOBALS['t_pwsms_calls'] && 0 === count( $GLOBALS['t_http_calls'] ), 'gateway off: Persian WooCommerce SMS path unchanged' );

echo "6 wallet alert and admin test send\n";
t_opts( array( 'provider' => 'kavenegar', 'secret' => T_KEY ) );
$GLOBALS['mobo_test_options']['mobo_core_wallet_alert_recipients'] = '09121112222';
$GLOBALS['mobo_test_options']['mobo_core_wallet_alert_template']   = "pattern:low\ntoken:{mobo_wallet_balance}\ntoken2:{mobo_wallet_threshold}\ntoken10:{connection_name}";
t_reset_http();
$GLOBALS['t_http_responses'] = array( t_resp( 200, array( 'return' => array( 'status' => 200 ) ) ) );
$res = $sms->send_wallet_balance_alert( 150000, 200000, 0 );
mobo_assert( true === $res && 1 === count( $GLOBALS['t_http_calls'] ), 'wallet alert sent through Kavenegar' );
mobo_assert( '150000' === $GLOBALS['t_http_calls'][0]['args']['body']['token'] && '200000' === $GLOBALS['t_http_calls'][0]['args']['body']['token2'], 'wallet values rendered' );
mobo_assert( 'فروشگاه دوم' === $GLOBALS['t_http_calls'][0]['args']['body']['token10'], 'owner request: {connection_name} names the low-balance Connection' );
Mobo_Core_Connection_Context::$id = 9;
t_reset_http();
$GLOBALS['t_http_responses'] = array( t_resp( 200, array( 'return' => array( 'status' => 200 ) ) ) );
$sms->send_wallet_balance_alert( 1, 2, 0 );
mobo_assert( 'اتصال #9' === $GLOBALS['t_http_calls'][0]['args']['body']['token10'], '{connection_name} falls back to the Connection number' );
Mobo_Core_Connection_Context::$id = 7;
$sms_src_all = file_get_contents( $inc . 'class-mobo-core-sms-notifications.php' );
mobo_assert( 2 === substr_count( $sms_src_all, "'{connection_name}'                 => \$this->wallet_connection_name()," ), '{connection_name} exists in both the built-in and the Persian WooCommerce SMS wallet paths' );
$GLOBALS['mobo_test_options']['mobo_core_wallet_alert_template'] = "pattern:low\ntoken:{mobo_wallet_balance_formatted} تومان";
t_reset_http();
$res = $sms->send_wallet_balance_alert( 150000, 200000, 0 );
mobo_assert_error( $G::ERR_VALUE, $res, 'wallet: invalid value is a pre-dispatch error' );
mobo_assert( 0 === count( $GLOBALS['t_http_calls'] ), 'nothing sent' );
$wallet_src = file_get_contents( $inc . 'class-mobo-core-wallet-alert.php' );
foreach ( array( 'not_ready' => $G::ERR_NOT_READY, 'pattern' => $G::ERR_PATTERN, 'placeholder' => $G::ERR_PLACEHOLDER, 'value' => $G::ERR_VALUE, 'recipient' => $G::ERR_RECIPIENT ) as $label => $code ) {
	mobo_assert( false !== strpos( $wallet_src, "'" . $code . "'" ), 'wallet treats ' . $label . ' as pre-dispatch (fence cleared, retry safe)' );
}
t_reset_http();
$GLOBALS['t_http_responses'] = array( t_resp( 200, array( 'return' => array( 'status' => 200 ) ) ) );
$GLOBALS['mobo_test_options']['mobo_core_sms_mixed_template'] = "pattern:SJ3\ntoken:{order_number}\ntoken10:{customer_name}";
$res = $sms->send_test_for_scenario( 'mixed', '۰۹۱۲۰۰۰۰۰۰۱' );
mobo_assert( is_array( $res ) && $res['ok'] && '09120000001' === $GLOBALS['t_http_calls'][0]['args']['body']['receptor'] && '1001' === $GLOBALS['t_http_calls'][0]['args']['body']['token'], 'admin test send uses sample values and the test number' );
mobo_assert_error( $G::ERR_RECIPIENT, $sms->send_test_for_scenario( 'mixed', '123' ), 'admin test send refuses an invalid number' );

echo "7 source guards\n";
$admin = file_get_contents( $inc . 'class-mobo-core-admin.php' );
mobo_assert( false !== strpos( $admin, 'name="mobo_core_sms_gateway_secret" value=""' ), 'admin never prints the stored key' );
mobo_assert( false === strpos( $admin, 'افزایش موجودی یا تغییر حد هشدار، ارسال را خودکار re-arm نمی‌کند' ) && false !== strpos( $admin, 'وقتی موجودی دوباره بالاتر برود، هشدار خودکار برای دفعه بعد آماده می‌شود' ), 'UI: wallet text matches the automatic re-arm above the threshold' );
$notif_src = file_get_contents( $inc . 'class-mobo-core-sms-notifications.php' );
mobo_assert( false !== strpos( $notif_src, "'{connection_name}'                 => 'نام اتصالی که موجودی‌اش کم است'" ) && false !== strpos( $admin, 'Mobo_Core_SMS_Notifications::internal_wallet_tag_help()' ), 'UI: {connection_name} documented in the template guide and offered in the editor' );
mobo_assert( false === strpos( $admin, 'خطای یا نتیجه نامطمئن' ) && false === strpos( $admin, 'تست مستقیم transport' ), 'UI: old typo and jargon removed' );
mobo_assert( false !== strpos( $admin, "admin_post_mobo_core_test_order_sms" ) && false !== strpos( $admin, "check_admin_referer( 'mobo_core_test_order_sms' )" ), 'test send handler registered and nonce-checked' );
$settings = file_get_contents( $inc . 'class-mobo-core-settings.php' );
mobo_assert( false !== strpos( $settings, "'mobo_core_sms_gateway_secret'" ) && false !== strpos( $settings, "strpos( \$key, 'secret' )" ), 'key setting name contains "secret" so the Portal snapshot excludes it' );
$conn = file_get_contents( $inc . 'class-mobo-core-connection-settings.php' );
mobo_assert( false === strpos( $conn, 'mobo_core_sms_gateway_' ), 'gateway settings are site-wide (not per Connection)' );
$gw = file_get_contents( $inc . 'class-mobo-core-sms-gateway.php' );
mobo_assert( false === strpos( $gw, 'error_log' ) && false === strpos( $gw, 'Mobo_Core_Error_Log' ), 'gateway writes no logs' );

mobo_finish();
