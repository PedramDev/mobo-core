<?php
/**
 * fix-coverage-money-1122: areas never reviewed before. On a forced update a
 * merchant's prices and store behaviour must not change silently.
 *
 *  [1] markup precedence: upgraded stores keep the 10.33.67 order (parent
 *      override above a variation's fixed add-on) until opt-in.
 *  [2] dynamic benefits with decimals: upgraded stores keep the digits-only
 *      reading until opt-in; detection of differing rows.
 *  [3] rounding never goes below the Source cost (rounds up instead), reported once.
 *  [4] wallet alert: unit label, automatic re-arm, retry with backoff.
 *  [5] an undecided address no longer blocks checkout (sell and hold).
 *  [6] shopper messages never name the supplier or show technical text.
 *
 * Run: php tests-dev/coverage-money-test.php   (PHP 7.4 and 8.x)
 */

require __DIR__ . '/pricing-test-stubs.php';
if ( ! defined( 'MOBO_CORE_VERSION' ) ) { define( 'MOBO_CORE_VERSION', '10.34.99' ); }
if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }
require_once $t_inc . 'class-mobo-core-product-pricing-policy.php';
require_once $t_inc . 'class-mobo-core-pricing-legacy-semantics.php';

function calc() {
	return new Mobo_Core_Price_Calculator( new Mobo_Core_Legacy_Rules() );
}
function t_semantics( $state ) {
	if ( null === $state ) {
		delete_option( Mobo_Core_Pricing_Legacy_Semantics::OPTION );
	} else {
		update_option( Mobo_Core_Pricing_Legacy_Semantics::OPTION, $state );
	}
	Mobo_Core_Pricing_Legacy_Semantics::reset_cache();
}
/** Variation 601 of parent 600: parent override +10 %, variation fixed add-on 200,000. */
function t_variation_fixture() {
	$GLOBALS['t_posts'][600] = new WP_Post( array( 'ID' => 600, 'post_type' => 'product', 'post_parent' => 0 ) );
	$GLOBALS['t_posts'][601] = new WP_Post( array( 'ID' => 601, 'post_type' => 'product_variation', 'post_parent' => 600 ) );
	$GLOBALS['t_meta'][600][ Mobo_Core_Product_Pricing_Policy::META_ENABLED ] = '1';
	$GLOBALS['t_meta'][600][ Mobo_Core_Product_Pricing_Policy::META_TYPE ]    = 'percentage';
	$GLOBALS['t_meta'][600][ Mobo_Core_Product_Pricing_Policy::META_VALUE ]   = '10';
	$GLOBALS['t_meta'][601]['mobo_additional_price'] = '200000';
	t_setting( 'mobo_price_type', 'static-price' );
	t_setting( 'global_additional_price', '0' );
}
/** $wpdb stand-in for the upgrade scan (affected variations). */
final class Scan_WPDB {
	public $postmeta = 'wp_postmeta'; public $posts = 'wp_posts'; public $options = 'wp_options'; public $prefix = 'wp_';
	public function prepare( $q, ...$a ) { return $q; }
	public function esc_like( $t ) { return $t; }
	public function get_var( $q ) { return false !== strpos( $q, 'SHOW TABLES' ) ? null : '3'; }
	public function get_col( $q ) { return false !== strpos( $q, 'DISTINCT v.ID' ) ? array( '601', '702', '803' ) : array(); }
}

echo "[1] markup precedence\n";
t_reset();
t_semantics( null );
t_variation_fixture();
$p = calc()->calculate_price_pair( 601, '1000000', null, 'variation', 600 );
t_same( 'object-additional-price', $p['policy_type'], 'fresh install: the variation fixed add-on wins (10.34 order)' );
t_same( '1200000', $p['regular_price'], '...1,000,000 + 200,000' );
t_semantics( array( 'markupPrecedence' => true ) );
$p = calc()->calculate_price_pair( 601, '1000000', null, 'variation', 600 );
t_same( 'product-percentage-override', $p['policy_type'], 'upgraded store: the parent percentage override wins (10.33.67 order)' );
t_same( '1100000', $p['regular_price'], '...1,000,000 x 1.10 - the price the merchant already had' );
t_same( array(), Mobo_Core_Pricing_Legacy_Semantics::fingerprint_fragment(), 'review 1: legacy active -> no fragment: the upgraded store keeps the identical 10.33.67 price-policy hash (no full catalog rewrite)' );
Mobo_Core_Pricing_Legacy_Semantics::opt_in( 'markupPrecedence' );
$p = calc()->calculate_price_pair( 601, '1000000', null, 'variation', 600 );
t_same( 'object-additional-price', $p['policy_type'], 'after the administrator opts in: the new order' );
$frag = Mobo_Core_Pricing_Legacy_Semantics::fingerprint_fragment();
t_check( isset( $frag['newMarkupPrecedenceAt'] ) && 1 === count( $frag ), 'review 1: the opt-in adds a marker, so the opt-in re-prices' );
t_semantics( null );
t_same( array(), Mobo_Core_Pricing_Legacy_Semantics::fingerprint_fragment(), 'fresh installs keep their historical hash (empty fragment)' );
$saved_wpdb = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new Scan_WPDB();
t_semantics( null );
Mobo_Core_Pricing_Legacy_Semantics::adopt_on_upgrade( '10.33.67' );
$st = Mobo_Core_Pricing_Legacy_Semantics::state();
t_check( ! empty( $st['markupPrecedence'] ) && 3 === $st['precedenceAffected']['count'] && array( 601, 702, 803 ) === $st['precedenceAffected']['ids'], 'upgrade from 10.33.67: legacy precedence kept, affected variations counted and listed' );
t_check( empty( $st['decimalBenefits'] ), '...no decimal rules stored -> no decimal flag' );
t_semantics( null );
Mobo_Core_Pricing_Legacy_Semantics::adopt_on_upgrade( '10.34.12' );
t_check( false === get_option( Mobo_Core_Pricing_Legacy_Semantics::OPTION, false ), 'upgrade between 10.34.x versions: nothing adopted' );
Mobo_Core_Pricing_Legacy_Semantics::adopt_on_upgrade( '' );
t_check( false === get_option( Mobo_Core_Pricing_Legacy_Semantics::OPTION, false ), 'fresh install: nothing adopted' );
update_option( Mobo_Core_Pricing_Legacy_Semantics::OPTION, array( 'markupPrecedence' => false ) );
Mobo_Core_Pricing_Legacy_Semantics::reset_cache();
Mobo_Core_Pricing_Legacy_Semantics::adopt_on_upgrade( '10.33.67' );
t_check( false === Mobo_Core_Pricing_Legacy_Semantics::legacy_markup_precedence(), 'adoption runs once (an opt-in is never undone by a later pass)' );
$GLOBALS['wpdb'] = $saved_wpdb;

echo "\n[2] decimal dynamic benefits\n";
t_same( 125.0, Mobo_Core_Pricing_Legacy_Semantics::legacy_benefit_value( '12.5' ), '10.33.67 read "12.5" as 125' );
t_same( 12.5, Mobo_Core_Pricing_Legacy_Semantics::new_benefit_value( '12.5' ), '10.34 reads "12.5" as 12.5' );
$rules = json_encode( array(
	array( 'is_active' => 'true', 'low' => 0, 'high' => 0, 'benefit_type' => 'percentage', 'benefit' => '12.5' ),
	array( 'is_active' => 'true', 'low' => 0, 'high' => 0, 'benefit_type' => 'static', 'benefit' => '50000' ),
) );
$diff = Mobo_Core_Pricing_Legacy_Semantics::differing_benefit_rows( $rules );
t_check( 1 === count( $diff ) && 0 === $diff[0]['row'] && 125.0 === $diff[0]['legacy'] && 12.5 === $diff[0]['new'], 'only the decimal row reads differently' );
$GLOBALS['wpdb'] = new Scan_WPDB();
t_reset();
$GLOBALS['wpdb'] = new Scan_WPDB();
t_semantics( null );
update_option( 'mobo_price_type', 'dynamic-price' );
update_option( 'mobo_dynamic_price', $rules );
Mobo_Core_Pricing_Legacy_Semantics::adopt_on_upgrade( '10.33.67' );
t_check( false === Mobo_Core_Pricing_Legacy_Semantics::legacy_decimal_benefits() && 1 === count( Mobo_Core_Pricing_Legacy_Semantics::state()['decimalRows'] ), 'Q23: upgraded store with a decimal rule: NO legacy reading (applied as written), the changed row recorded' );
t_same( array( 'decimalBenefitsAsWritten' => 1 ), Mobo_Core_Pricing_Legacy_Semantics::fingerprint_fragment(), 'Q23: only this store gets a hash marker -> its affected products are re-priced at once' );
$GLOBALS['wpdb'] = $saved_wpdb;
t_reset();
t_semantics( array( 'decimalBenefits' => true ) );
t_setting( 'mobo_price_type', 'dynamic-price' );
t_setting( 'mobo_dynamic_price', json_encode( array( array( 'is_active' => 'true', 'low' => 0, 'high' => 0, 'benefit_type' => 'percentage', 'benefit' => '12.5' ) ) ) );
$p = calc()->calculate_price_pair( 0, '1000000', null, 'product' );
t_same( '1125000', $p['regular_price'], 'Q23: even with an old decimal flag stored, 12.5 is 12.5 % (1,000,000 x 1.125)' );
t_check( false === Mobo_Core_Pricing_Legacy_Semantics::opt_in( 'decimalBenefits' ), 'Q23: there is no decimal opt-in any more' );
$p = calc()->calculate_price_pair( 0, '1000000', null, 'product' );
t_same( '1125000', $p['regular_price'], 'Q23: as written' );
t_semantics( null );
$p = calc()->calculate_price_pair( 0, '1000000', null, 'product' );
t_same( '1125000', $p['regular_price'], 'fresh install: correct semantics' );

echo "\n[3] rounding never below the Source cost\n";
t_reset();
t_semantics( null );
t_setting( 'mobo_price_type', 'static-price' );
t_setting( 'global_additional_price', '0' );
t_setting( 'mobo_core_price_rounding_step', 1000 );
t_setting( 'mobo_core_price_rounding_mode', 'down' );
$p = calc()->calculate_price_pair( 701, '1000500', null, 'product' );
t_same( '1001000', $p['regular_price'], 'down: 1,000,500 would become 1,000,000 (< cost 1,000,500) -> rounded up to 1,001,000' );
t_check( '' !== (string) ( $GLOBALS['t_meta'][701]['_mobo_rounding_floor_reported'] ?? '' ) && ! isset( $GLOBALS['t_options']['mobo_core_rounding_floor_reported'] ), 'review 7: a per-product meta flag (no 500-entry option rewrite)' );
$GLOBALS['t_meta'][701]['_mobo_rounding_floor_reported'] = 1;
calc()->calculate_price_pair( 701, '1000500', null, 'product' );
t_same( 1, $GLOBALS['t_meta'][701]['_mobo_rounding_floor_reported'], '...written once, not again on the next sync' );
t_setting( 'mobo_core_price_rounding_mode', 'nearest' );
$p = calc()->calculate_price_pair( 702, '1000400', null, 'product' );
t_same( '1001000', $p['regular_price'], 'nearest: 1,000,400 -> 1,000,000 would be below cost -> 1,001,000' );
t_setting( 'mobo_core_price_rounding_mode', 'down' );
t_setting( 'global_additional_price', '20000' );
$p = calc()->calculate_price_pair( 703, '1000500', null, 'product' );
t_same( '1020000', $p['regular_price'], 'down with margin: 1,020,500 -> 1,020,000 (still above cost) is kept' );
t_same( array( 1001000.0, '' ), Mobo_Core_Price_Rounding::round_pair( 1000100.0, 1000050.0, array( 'step' => 1000, 'mode' => 'up' ) ), 'callers without a floor keep the historical 2-value result' );

echo "\n[4] wallet alert\n";
$wa_src = file_get_contents( $t_inc . 'class-mobo-core-wallet-alert.php' );
require_once $t_inc . 'class-mobo-core-wallet-alert.php';
t_reset();
t_same( 'تومان', Mobo_Core_Wallet_Alert::threshold_unit_label(), 'threshold unit = the provisioned Source unit (IRT -> تومان)' );
Mobo_Core_Connection_Repository::$rows = array( 1 => t_connection_row( 1, 'IRR' ) );
t_same( 'ریال', Mobo_Core_Wallet_Alert::threshold_unit_label(), '...IRR -> ریال' );
$sched = new ReflectionMethod( 'Mobo_Core_Wallet_Alert', 'schedule_sms_retry' ); $sched->setAccessible( true );
$due   = new ReflectionMethod( 'Mobo_Core_Wallet_Alert', 'sms_retry_due' ); $due->setAccessible( true );
t_check( true === $sched->invoke( null ) && false === $due->invoke( null ), 'gateway error -> retry scheduled (15 min), not due yet' );
Mobo_Core_Settings::update( Mobo_Core_Wallet_Alert::OPTION_SMS_RETRY_AT, time() - 1 );
t_check( true === $due->invoke( null ), '...due after the backoff (the replay fence is cleared and the alert retried)' );
for ( $i = 0; $i < 3; $i++ ) { $sched->invoke( null ); }
t_check( false === $sched->invoke( null ) && false === $due->invoke( null ), 'after 4 retries: exhausted, waits for the administrator' );
t_check( false !== strpos( $wa_src, 'if ( (float) $balance > (float) $threshold ) {' ) && false !== strpos( $wa_src, "\$result['rearmed']   = true;" ), 'balance back above the threshold -> re-armed automatically' );
t_check( false === strpos( $wa_src, 'return new WP_Error( \'mobo_core_checkout' ) && false !== strpos( $wa_src, "add_action( 'mobo_core_mobo_order_submission_success'" ), 'runs only after a successful purchase - never blocks one' );

echo "\n[5] undecided address: sell and hold\n";
require_once $t_inc . 'class-mobo-core-checkout-preflight.php';
$pending = new WP_Error( 'mobo_core_location_resolution_pending', 'x', array( 'action' => 'defer', 'backendStatus' => 'pending' ) );
$called = false;
t_check( true === Mobo_Core_Checkout_Preflight::evaluate( true, function () use ( $pending, &$called ) { $called = true; return $pending; } ) && ! $called, 'checkout is never blocked by a "pending" address and makes no resolver call' );
$cv_src = file_get_contents( $t_inc . 'class-mobo-core-checkout-validator.php' );
t_check( false !== strpos( $cv_src, 'return $this->hold_address_pending( $order, $contact_preflight );' ) && false !== strpos( $cv_src, "const ADDRESS_HOLD_STATUS         = 'held_address_pending';" ), 'submission holds the paid order as held_address_pending (before any Source call)' );
$hold = substr( $cv_src, strpos( $cv_src, 'private function hold_address_pending(' ), 3200 );
t_check( false !== strpos( $hold, "'_mobo_order_requires_review', 'yes'" ) && false !== strpos( $hold, 'Mobo_Core_Address_Attention::notify(' ) && false !== strpos( $hold, 'add_order_note(' ), '...review flag, Persian note, administrator notified (notice + e-mail)' );
$re = substr( $cv_src, strpos( $cv_src, 'private function recheck_address_holds()' ), 9000 );
t_check( false !== strpos( $re, "'_mobo_order_stale_reason', 'address_resolved'" ) && false !== strpos( $re, '! $this->is_order_submission_enabled()' ) && false === strpos( $re, 'queue_mobo_order_submission' ), 'resolved later -> "ready to send" (one-click Send), never an automatic purchase' );
t_check( false !== strpos( $cv_src, "'held_refunded', self::COMPLETED_REVIEW_STATUS, self::ADDRESS_HOLD_STATUS )" ) && false !== strpos( $cv_src, "array( 'held_stale', self::COMPLETED_REVIEW_STATUS, self::ADDRESS_HOLD_STATUS ), true ) ) {\n\t\t\twp_die(" ), 'queue rows never revive it; Send/Dismiss accept it' );
t_check( false !== strpos( $re, "Mobo_Core_Problem_Report::resolve( 'location_resolution_pending'" ), 'the per-order problem resolves once the address is decided' );

echo "\n[6] shopper wording\n";
require_once $t_inc . 'class-mobo-core-checkout-validator.php';
$N = Mobo_Core_Checkout_Validator::SHOPPER_NEUTRAL_MESSAGE;
foreach ( array(
	'سبد موبو حاوی آیتمی است که در سبد WooCommerce این سفارش وجود ندارد (Variant #55).',
	'خرید کالاهای این سبد امکان‌پذیر نیست، چون واحد پول تأمین‌کننده هماهنگ نیست.',
	'Portal request could not be signed because method or URL is missing.',
	'مسیر اتصال سرویس اعتبارسنجی تغییر کرده است؛ Token نامعتبر.',
	'',
) as $raw ) {
	t_same( $N, Mobo_Core_Checkout_Validator::shopper_safe_message( $raw ), 'neutralised: ' . ( '' === $raw ? '(empty)' : mb_substr( $raw, 0, 40 ) ) );
}
t_same( 'محصول «iPhone 15» در حال حاضر موجود نیست.', Mobo_Core_Checkout_Validator::shopper_safe_message( 'محصول «iPhone 15» در حال حاضر موجود نیست.' ), 'a plain Persian message (with a Latin product name) is kept' );
t_check( false === strpos( $N, 'موبو' ) && false === strpos( $N, 'تأمین' ), 'the neutral message names no supplier' );
t_check( false !== strpos( $cv_src, "implode( ' ', \$messages ) );" ) && false === strpos( $cv_src, "implode( ' | ', \$messages ) );" ), 'no technical " | " join for the shopper' );
t_check( 2 <= substr_count( $cv_src, 'self::shopper_safe_message(' ) && false !== strpos( $cv_src, "\$message = self::shopper_safe_message( \$message );\n\t\t\tif ( function_exists( 'wc_has_notice' )" ), 'classic notices, checkout errors and Store API errors all pass the filter' );
$sw = file_get_contents( $t_inc . 'class-mobo-core-shipping-wizard.php' );
t_check( false === strpos( substr( $sw, strpos( $sw, 'private function default_block_message()' ), 300 ), 'موبو' ), 'default mixed-cart message names no supplier' );

echo "\n[7] independent review of the coverage code\n";
$mg = file_get_contents( $t_inc . 'class-mobo-core-migration.php' );
$act = substr( $mg, strpos( $mg, 'public static function activate()' ), 16000 );
$p_money = strpos( $act, 'Mobo_Core_Money_Legacy_Mode::adopt_on_upgrade( $previous_version );' );
$p_price = strpos( $act, 'Mobo_Core_Pricing_Legacy_Semantics::adopt_on_upgrade( $previous_version );' );
$p_final = strpos( $act, 'self::finalize_database_version(' );
t_check( false !== $p_money && false !== $p_price && $p_money < $p_price && $p_price < $p_final, 'review 2: a manual upgrade (activate) adopts money then pricing semantics from the pre-activation version, before the version stamp' );
final class Zero_WPDB {
	public $postmeta = 'wp_postmeta'; public $posts = 'wp_posts'; public $options = 'wp_options'; public $prefix = 'wp_';
	public $count = 0;
	public function prepare( $q, ...$a ) { return $q; }
	public function esc_like( $t ) { return $t; }
	public function get_var( $q ) { return false !== strpos( $q, 'SHOW TABLES' ) ? null : (string) $this->count; }
	public function get_col( $q ) { return $this->count > 0 && false !== strpos( $q, 'DISTINCT v.ID' ) ? array( '910' ) : array(); }
}
$saved_wpdb = $GLOBALS['wpdb'];
$zw = new Zero_WPDB();
$GLOBALS['wpdb'] = $zw;
t_reset();
$GLOBALS['wpdb'] = $zw;
t_semantics( null );
Mobo_Core_Pricing_Legacy_Semantics::adopt_on_upgrade( '10.33.67' );
t_check( false === Mobo_Core_Pricing_Legacy_Semantics::legacy_markup_precedence() && '10.33.67' === Mobo_Core_Pricing_Legacy_Semantics::state()['from'], 'review 3: nothing affected at the upgrade -> precedence flag not set (store recorded as upgraded)' );
$zw->count = 1;
Mobo_Core_Pricing_Legacy_Semantics::mark_dirty( 1, 910, 'mobo_additional_price' );
Mobo_Core_Pricing_Legacy_Semantics::maybe_reevaluate( true );
t_check( false === Mobo_Core_Pricing_Legacy_Semantics::legacy_markup_precedence(), 'review2 2: adopted with nothing affected -> new semantics for good; a later add-on under an override never switches it back' );
Mobo_Core_Pricing_Legacy_Semantics::opt_in( 'markupPrecedence' );
$zw->count = 5;
Mobo_Core_Pricing_Legacy_Semantics::maybe_reevaluate( true );
t_check( false === Mobo_Core_Pricing_Legacy_Semantics::legacy_markup_precedence(), '...after an opt-in it is never re-flagged' );
$GLOBALS['wpdb'] = $saved_wpdb;
$ls = file_get_contents( $t_inc . 'class-mobo-core-pricing-legacy-semantics.php' );
t_check( false !== strpos( $ls, "v.post_type IN ('product_variation','product')" ) && false !== strpos( $ls, "IF( v.post_type = 'product_variation', v.post_parent, v.ID )" ), 'review 3: simple products with an add-on and their own override are counted too' );
$cv2 = file_get_contents( $t_inc . 'class-mobo-core-checkout-validator.php' );
$wrap = substr( $cv2, strpos( $cv2, 'public function process_queued_mobo_order_submissions(' ), 700 );
t_check( strpos( $wrap, 'process_queued_mobo_order_submissions_inner( $limit, $source )' ) < strpos( $wrap, '$this->recheck_address_holds();' ), 'review 4: the address recheck runs after the submission queue' );
$rah = substr( $cv2, strpos( $cv2, 'private function recheck_address_holds()' ), 5000 );
$rah = substr( $cv2, strpos( $cv2, 'private function recheck_address_holds()' ), 9000 );
t_check( false !== strpos( $rah, 'if ( $calls >= 5 || microtime( true ) - $started > 10.0 ) {' ) && false !== strpos( $rah, "\$args['timeout'] = min( 5," ) && false !== strpos( $rah, "remove_filter( 'http_request_args', \$cap, 999 );" ) && false !== strpos( $rah, 'if ( $has_php_limit && class_exists( \'Mobo_Core_Request_Deadline\' ) && ! Mobo_Core_Request_Deadline::has_time( 7.0 ) ) {' ), '...at most 5 resolver calls, 5 s timeout, 10 s total, request deadline only when PHP has a limit (CLI: 10 s cap only)' );
t_check( false !== strpos( $rah, 'continue; // Review 5: still held, just not processing now - keep the entry.' ), 'review 5: an address-held order out of processing keeps its index entry' );
$wa2 = file_get_contents( $t_inc . 'class-mobo-core-wallet-alert.php' );
$pre = substr( $wa2, strpos( $wa2, 'if ( $notified ) {' ), 900 );
t_check( false === strpos( $pre, 'self::clear_delivery_fence();' ) && 1 === substr_count( $wa2, 'if ( $fence_at > 0 && self::sms_retry_due() ) {' ), 'review 6a: the replay fence is cleared only inside the delivery lock' );
$re = substr( $wa2, strpos( $wa2, 'public static function rearm()' ), 1400 );
t_check( false !== strpos( $re, 'Mobo_Core_Settings::delete( self::OPTION_SMS_RETRY_COUNT );' ), 'review 6b: re-arm resets the retry budget' );
t_same( 'محصول «Wallet Case Sourcebook» در حال حاضر موجود نیست.', Mobo_Core_Checkout_Validator::shopper_safe_message( 'محصول «Wallet Case Sourcebook» در حال حاضر موجود نیست.' ), 'review 8: product names inside «» are never inspected' );
t_same( 'کیف پول Sourcebook موجود نیست.', Mobo_Core_Checkout_Validator::shopper_safe_message( 'کیف پول Sourcebook موجود نیست.' ), '...Latin words only match as whole words' );
t_same( Mobo_Core_Checkout_Validator::SHOPPER_NEUTRAL_MESSAGE, Mobo_Core_Checkout_Validator::shopper_safe_message( 'خطای api در ثبت سفارش.' ), '...a whole technical word is still neutralised' );
t_same( Mobo_Core_Checkout_Validator::SHOPPER_NEUTRAL_MESSAGE, Mobo_Core_Checkout_Validator::shopper_safe_message( 'محصول «X» در موبو موجود نیست.' ), '...supplier name outside «» is still neutralised' );
$sw2 = file_get_contents( $t_inc . 'class-mobo-core-shipping-wizard.php' );
t_check( false !== strpos( $sw2, "if ( 'محصولات موبو و سایر محصولات فروشگاه باید در دو سفارش جداگانه ثبت شوند.' === \$message ) {" ), 'review 8: a stored old default mixed-cart message is migrated; a custom one is kept' );

echo "\n[8] second independent review\n";
final class Err_WPDB {
	public $postmeta = 'wp_postmeta'; public $posts = 'wp_posts'; public $options = 'wp_options'; public $prefix = 'wp_';
	public $last_error = ''; public $fail = true; public $count = 0;
	public function prepare( $q, ...$a ) { return $q; }
	public function esc_like( $t ) { return $t; }
	public function get_var( $q ) { if ( false !== strpos( $q, 'SHOW TABLES' ) ) { return null; } if ( $this->fail ) { $this->last_error = 'Table locked'; return null; } return (string) $this->count; }
	public function get_col( $q ) { return array(); }
}
$saved_wpdb = $GLOBALS['wpdb'];
$ew = new Err_WPDB();
$GLOBALS['wpdb'] = $ew;
t_reset();
$GLOBALS['wpdb'] = $ew;
t_semantics( null );
Mobo_Core_Pricing_Legacy_Semantics::adopt_on_upgrade( '10.33.67' );
$st = Mobo_Core_Pricing_Legacy_Semantics::state();
t_check( true === $st['markupPrecedence'] && 1 === $st['dirty'], 'review2 1: COUNT query error at the upgrade -> legacy kept (fail safe) and re-evaluation scheduled' );
Mobo_Core_Pricing_Legacy_Semantics::maybe_reevaluate( true );
t_check( true === Mobo_Core_Pricing_Legacy_Semantics::legacy_markup_precedence() && 1 === Mobo_Core_Pricing_Legacy_Semantics::state()['dirty'], '...still failing -> unchanged, retried later' );
$ew->fail = false; $ew->count = 0;
Mobo_Core_Pricing_Legacy_Semantics::maybe_reevaluate( true );
t_check( false === Mobo_Core_Pricing_Legacy_Semantics::legacy_markup_precedence(), '...query works and nothing is affected -> cleared' );
t_semantics( array( 'from' => '10.33.67', 'markupPrecedence' => true, 'precedenceAffected' => array( 'count' => 2 ) ) );
$ew->count = 2;
Mobo_Core_Pricing_Legacy_Semantics::maybe_reevaluate( true );
t_check( true === Mobo_Core_Pricing_Legacy_Semantics::legacy_markup_precedence(), '...still affected -> legacy kept' );
$GLOBALS['wpdb'] = $saved_wpdb;
t_semantics( null );
$miss = Mobo_Core_Pricing_Legacy_Semantics::precedence_affected_products( 5 );
t_check( true === $miss['error'] || class_exists( 'Mobo_Core_Product_Pricing_Policy' ), 'a missing pricing-policy class / wpdb is an error, never "0 affected"' );
$cv3 = file_get_contents( $t_inc . 'class-mobo-core-checkout-validator.php' );
t_check( false !== strpos( $cv3, "\$this->forget_held_order_indexes( absint( \$order_id ) );" ) && false !== strpos( $cv3, "array( 'cancelled', 'refunded', 'failed', 'trash' )" ), 'review2 3: cancelled/refunded orders leave the held lists at once; cancelled/refunded/failed/trashed entries are dropped by both rechecks' );
$ra3 = substr( $cv3, strpos( $cv3, 'private function recheck_address_holds()' ), 9000 );
t_check( strpos( $ra3, 'continue; // Review 5: still held, just not processing now - keep the entry.' ) < strpos( $ra3, '$calls++;' ), '...skipped entries do not use the 5 resolver-call slots' );
$ok = new ReflectionMethod( 'Mobo_Core_Checkout_Validator', 'order_is_gone' ); $ok->setAccessible( true );
t_check( true === $ok->invoke( null, null ), '...a missing order counts as gone' );
t_check( false !== strpos( $cv3, "in_array( (string) \$completed_order->get_meta( '_mobo_order_paid_trigger', true ), array( 'payment_complete', 'admin_send' ), true );" ) && false !== strpos( $cv3, "( 'processing' !== \$current_status && ! \$expected_completed )" ), 'review2 5: an order completed by the gateway or released with Send is "bought", not "needs review"' );
require_once $t_inc . 'class-mobo-core-revenue-ledger.php';
$rl = ( new ReflectionClass( 'Mobo_Core_Revenue_Ledger' ) )->newInstanceWithoutConstructor();
$lc = new ReflectionMethod( 'Mobo_Core_Revenue_Ledger', 'legacy_cost_unit_differs' ); $lc->setAccessible( true );
Mobo_Core_Connection_Repository::$rows = array();
t_check( false === $lc->invoke( $rl, array( 'connectionId' => 9, 'currency' => 'IRT' ) ), 'review2 6: unknown Connection unit, no stored unit (10.33.x record) -> kept as it is' );
t_check( true === $lc->invoke( $rl, array( 'connectionId' => 9, 'currency' => 'IRT', 'costSourceUnit' => 'IRR' ) ), '...stored unit differs from the order currency -> legacy' );
t_check( false === $lc->invoke( $rl, array( 'connectionId' => 9, 'currency' => 'IRT', 'costSourceUnit' => 'IRT' ) ), '...same stored unit -> counted normally' );
t_check( true === $lc->invoke( $rl, array( 'connectionId' => 9, 'currency' => 'IRT', 'costSourceUnit' => 'MIXED' ) ), '...mixed units -> legacy' );
t_reset();
$hits = new ReflectionProperty( 'Mobo_Core_Price_Calculator', 'rounding_floor_hits' ); $hits->setAccessible( true );
$hits->setValue( null, array( 11, 12 ) );
Mobo_Core_Price_Calculator::flush_rounding_floor_report();
$hits->setValue( null, array( 13 ) );
Mobo_Core_Price_Calculator::flush_rounding_floor_report();
t_same( 3, $GLOBALS['t_options']['mobo_core_rounding_floor_total']['count'], 'review2 6: rounding-floor report keeps a running total across runs' );

echo "\n[9] owner decision Q23: benefits apply as written\n";
$P = array( 'Mobo_Core_Dynamic_Price_Rules', 'parse_benefit' );
foreach ( array(
	array( '50,000', 'static', 50000.0, false ),
	array( '۵۰٬۰۰۰', 'static', 50000.0, false ),
	array( '٥٠،٠٠٠', 'static', 50000.0, false ),
	array( '1 250 000', 'static', 1250000.0, false ),
	array( '12.5', 'percentage', 12.5, false ),
	array( '۱۲٫۵', 'percentage', 12.5, false ),
	array( '12,5', 'percentage', 125.0, false ),
	array( '50.000', 'static', 50000.0, true ),
	array( '50.000', 'percentage', 50.0, false ),
	array( '1.250.000', 'static', 1250000.0, false ),
	array( '12.50', 'static', 12.5, false ),
	array( 'abc', 'static', 0.0, false ),
	array( 50000, 'static', 50000.0, false ),
) as $c ) {
	$r = call_user_func( $P, $c[0], $c[1] );
	t_check( abs( $r['value'] - $c[2] ) < 0.000001 && $c[3] === $r['ambiguous'], sprintf( '"%s" (%s) -> %s%s', $c[0], $c[1], $c[2], $c[3] ? ' (ambiguous, reported once)' : '' ) );
}
t_reset();
t_semantics( null );
t_setting( 'mobo_price_type', 'dynamic-price' );
t_setting( 'mobo_dynamic_price', json_encode( array( array( 'is_active' => 'true', 'low' => 0, 'high' => 0, 'benefit_type' => 'static', 'benefit' => '50.000' ) ) ) );
$p = calc()->calculate_price_pair( 0, '1000000', null, 'product' );
t_same( '1050000', $p['regular_price'], 'static "50.000" -> +50,000' );
t_check( isset( $GLOBALS['t_options']['mobo_core_ambiguous_benefits_reported']['50.000'] ), '...reported once as ambiguous' );
t_setting( 'mobo_dynamic_price', json_encode( array( array( 'is_active' => 'true', 'low' => 0, 'high' => 0, 'benefit_type' => 'static', 'benefit' => '۵۰٬۰۰۰' ) ) ) );
$p = calc()->calculate_price_pair( 0, '1000000', null, 'product' );
t_same( '1050000', $p['regular_price'], 'static "۵۰٬۰۰۰" -> +50,000 (was +0 in 10.33.67: Persian digits were stripped)' );
t_setting( 'mobo_dynamic_price', json_encode( array( array( 'is_active' => 'true', 'low' => 0, 'high' => 0, 'benefit_type' => 'percentage', 'benefit' => '۱۲٫۵' ) ) ) );
$p = calc()->calculate_price_pair( 0, '1000000', null, 'product' );
t_same( '1125000', $p['regular_price'], 'percentage "۱۲٫۵" -> 12.5 %' );
t_same( 'درصد سود قاعده‌ی 12.5٪ قبلاً به‌اشتباه 125٪ اعمال می‌شد؛ از این نسخه همان 12.5٪ اعمال می‌شود', Mobo_Core_Pricing_Legacy_Semantics::benefit_change_text( array( 'type' => 'percentage', 'legacy' => 125.0, 'new' => 12.5 ) ), 'Persian notice/problem text for a changed percentage rule' );
$rows = Mobo_Core_Pricing_Legacy_Semantics::differing_benefit_rows( json_encode( array(
	array( 'is_active' => 'true', 'benefit_type' => 'static', 'benefit' => '50,000' ),
	array( 'is_active' => 'true', 'benefit_type' => 'static', 'benefit' => '50.000' ),
	array( 'is_active' => 'true', 'benefit_type' => 'percentage', 'benefit' => '12.5' ),
	array( 'is_active' => 'true', 'benefit_type' => 'static', 'benefit' => '۵۰٬۰۰۰' ),
) ) );
t_check( 2 === count( $rows ) && 2 === $rows[0]['row'] && 3 === $rows[1]['row'], 'only rules whose amount really changes are announced ("12.5" and "۵۰٬۰۰۰"; "50,000" and "50.000" stay 50,000)' );
$saved_wpdb = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new Zero_WPDB();
t_reset();
$GLOBALS['wpdb'] = new Zero_WPDB();
t_semantics( null );
update_option( 'mobo_dynamic_price', json_encode( array( array( 'benefit_type' => 'static', 'benefit' => '50000' ) ) ) );
Mobo_Core_Pricing_Legacy_Semantics::adopt_on_upgrade( '10.33.67' );
t_same( array(), Mobo_Core_Pricing_Legacy_Semantics::fingerprint_fragment(), 'upgraded store without such rules keeps the identical hash (no catalog rewrite)' );
$GLOBALS['wpdb'] = $saved_wpdb;
$ls3 = file_get_contents( $t_inc . 'class-mobo-core-pricing-legacy-semantics.php' );
t_check( false === strpos( $ls3, 'مثل نسخه قبل، فقط ارقام خوانده می‌شود' ) && false !== strpos( $ls3, "add_action( 'admin_post_' . self::ACTION_DISMISS_BENEFIT" ), 'decimal opt-in text removed; one-time notice with a close button' );
$ad3 = file_get_contents( $t_inc . 'class-mobo-core-admin.php' );
t_check( 2 === substr_count( $ad3, 'Mobo_Core_Dynamic_Price_Rules::parse_benefit( $row[\'benefit\']' ), 'the rule editor saves/validates benefits with the same parser' );

echo "\n[10] hold rechecks rotate by order id, not by position\n";
$R = array( 'Mobo_Core_Checkout_Validator', 'hold_rotation_slice' );
$idx = array();
foreach ( array( 105, 101, 110, 103, 120, 108 ) as $id ) { $idx[ $id ] = time(); } // insertion order != id order
t_same( array( 101, 103, 105 ), call_user_func( $R, $idx, 0, 3 ), 'first pass: the smallest ids' );
t_same( array( 108, 110, 120 ), call_user_func( $R, $idx, 105, 3 ), 'next pass: the ids after the last one visited' );
t_same( array( 101, 103, 105 ), call_user_func( $R, $idx, 120, 3 ), 'after the largest id the rotation wraps' );
/* Removed entries do not shift anything: pass 1 visits 101,103,105 and drops 101 and 103. */
$after = 105; unset( $idx[101], $idx[103] );
t_same( array( 108, 110, 120 ), call_user_func( $R, $idx, $after, 3 ), 'entries removed in a pass do not make the next ones wait (positional cursor skipped 108 and 110 here)' );
/* A pass that stops before visiting anything keeps its start. */
$cv_rot = file_get_contents( $t_inc . 'class-mobo-core-checkout-validator.php' );
$ra4 = substr( $cv_rot, strpos( $cv_rot, 'private function recheck_address_holds()' ), 9000 );
t_check( strpos( $ra4, '$visited++;' ) < strpos( $ra4, '$last_id = absint( $order_id );' ) && false !== strpos( $ra4, "if ( \$last_id > 0 ) {\n\t\t\tupdate_option( 'mobo_core_address_hold_after', \$last_id, false );" ) && false === strpos( $ra4, 'max( 1, $visited )' ), 'address recheck: the next start is the last order actually visited; a pass that visited nothing keeps its start' );
t_same( array( 108, 110, 120 ), call_user_func( $R, $idx, $after, 3 ), '...so the same orders come first again (none skipped)' );
t_check( false === strpos( $cv_rot, 'hold_recheck_cursor' ), 'no positional cursor is left in either recheck' );
/* Every order is visited within ceil(n/size) passes, whatever is removed meanwhile. */
$idx = array(); for ( $i = 1; $i <= 23; $i++ ) { $idx[ 1000 + $i * 7 ] = 1; }
$seen = array(); $after = 0;
for ( $pass = 0; $pass < 5; $pass++ ) {
	$sl = call_user_func( $R, $idx, $after, 5 );
	foreach ( $sl as $id ) { $seen[ $id ] = true; if ( 0 === $id % 2 ) { unset( $idx[ $id ] ); } }
	$after = end( $sl );
}
t_same( 23, count( $seen ), '23 held orders, 5 per pass, even ids removed as they are visited: all 23 are visited in 5 passes' );
t_same( array(), call_user_func( $R, array(), 0, 50 ), 'empty index: nothing to visit' );

echo "\n[11] Q23 follow-up: robust benefit forms, active dynamic rows only, one re-price, raw editor input\n";
$P = array( 'Mobo_Core_Dynamic_Price_Rules', 'parse_benefit' );
foreach ( array(
	array( '12/5', 'percentage', 12.5, '' ),
	array( '۱۲/۵', 'percentage', 12.5, '' ),
	array( '12%', 'percentage', 12.0, '' ),
	array( '۱۲٪', 'percentage', 12.0, '' ),
	array( '50000 تومان', 'static', 50000.0, '' ),
	array( '۵۰٬۰۰۰ ریال', 'static', 50000.0, '' ),
	array( 'IRT 50,000', 'static', 50000.0, '' ),
	array( '50.000 تومان', 'static', 50000.0, '' ),
	array( '-5', 'percentage', 0.0, 'negative' ),
	array( '−5', 'static', 0.0, 'negative' ),
	array( -5, 'static', 0.0, 'negative' ),
	array( '12/5', 'static', 125.0, 'unrecognized' ),
	array( '12.5.1', 'percentage', 1251.0, 'unrecognized' ),
	array( '50000ت', 'static', 50000.0, 'unrecognized' ),
	array( '12.5', 'percentage', 12.5, '' ),
	array( '', 'static', 0.0, '' ),
) as $c ) {
	$r = call_user_func( $P, $c[0], $c[1] );
	t_check( abs( $r['value'] - $c[2] ) < 0.000001 && $c[3] === $r['problem'], sprintf( '"%s" (%s) -> %s%s', $c[0], $c[1], $c[2], '' !== $c[3] ? ' + problem ' . $c[3] : '' ) );
}
t_same( 5.0, Mobo_Core_Pricing_Legacy_Semantics::legacy_benefit_value( '-5' ), '(10.33.67 read "-5" as 5; now 0 with a problem: a benefit is never negative)' );
t_reset();
t_semantics( null );
t_setting( 'mobo_price_type', 'dynamic-price' );
t_setting( 'mobo_dynamic_price', json_encode( array( array( 'is_active' => 'true', 'low' => 0, 'high' => 0, 'benefit_type' => 'percentage', 'benefit' => '12/5' ) ) ) );
$p = calc()->calculate_price_pair( 0, '1000000', null, 'product' );
t_same( '1125000', $p['regular_price'], 'calculator: percentage "12/5" -> 12.5 % (was 0 % = base price)' );
t_setting( 'mobo_dynamic_price', json_encode( array( array( 'is_active' => 'true', 'low' => 0, 'high' => 0, 'benefit_type' => 'static', 'benefit' => '50000ت' ) ) ) );
$p = calc()->calculate_price_pair( 0, '1000000', null, 'product' );
t_same( '1050000', $p['regular_price'], 'calculator: leftover character -> digits-only value (+50,000), never 0' );
t_check( isset( $GLOBALS['t_options']['mobo_core_ambiguous_benefits_reported']['50000ت|unrecognized'] ), '...reported once (pricing_rule_benefit_unrecognized)' );
t_setting( 'mobo_dynamic_price', json_encode( array( array( 'is_active' => 'true', 'low' => 0, 'high' => 0, 'benefit_type' => 'static', 'benefit' => '-5000' ) ) ) );
$p = calc()->calculate_price_pair( 0, '1000000', null, 'product' );
t_same( '1000000', $p['regular_price'], 'calculator: negative -> 0 (never below the base price)' );
t_check( isset( $GLOBALS['t_options']['mobo_core_ambiguous_benefits_reported']['-5000|negative'] ), '...reported once (pricing_rule_benefit_negative)' );
$cs = file_get_contents( $t_inc . 'class-mobo-core-price-calculator.php' );
t_check( false !== strpos( $cs, "'negative'          => array( 'pricing_rule_benefit_negative'" ) && false !== strpos( $cs, "'unrecognized'      => array( 'pricing_rule_benefit_unrecognized'" ), '...both problem codes exist' );

/* differing rows: only active rows */
$rows = Mobo_Core_Pricing_Legacy_Semantics::differing_benefit_rows( json_encode( array(
	array( 'is_active' => 'false', 'benefit_type' => 'percentage', 'benefit' => '12.5' ),
	array( 'is_active' => 'true', 'benefit_type' => 'percentage', 'benefit' => '7.5' ),
) ) );
t_check( 1 === count( $rows ) && 1 === $rows[0]['row'], 'an inactive decimal row is not announced (prices nothing); row numbers stay the editor rows' );

/* scopes: installation not dynamic, a Connection dynamic, a Connection inheriting */
final class Scope_WPDB {
	public $postmeta = 'wp_postmeta'; public $posts = 'wp_posts'; public $options = 'wp_options'; public $prefix = 'wp_';
	public $last_error = ''; public $rows = array();
	public function prepare( $q, ...$a ) { return $q; }
	public function esc_like( $t ) { return $t; }
	public function get_var( $q ) { return false !== strpos( $q, 'SHOW TABLES' ) ? 'wp_mobo_connection_settings' : '0'; }
	public function get_col( $q ) { return array(); }
	public function get_results( $q, $o = null ) { return false !== strpos( $q, 'connection_id, setting_key, setting_value' ) ? $this->rows : array(); }
}
$decimal_rules = json_encode( array( array( 'is_active' => 'true', 'low' => 0, 'high' => 0, 'benefit_type' => 'percentage', 'benefit' => '12.5' ) ) );
$adopt = static function ( $install_type, $rows ) use ( $decimal_rules ) {
	$saved = $GLOBALS['wpdb'];
	t_reset();
	$sw = new Scope_WPDB(); $sw->rows = $rows;
	$GLOBALS['wpdb'] = $sw;
	t_semantics( null );
	update_option( 'mobo_price_type', $install_type );
	update_option( 'mobo_dynamic_price', $decimal_rules );
	Mobo_Core_Pricing_Legacy_Semantics::adopt_on_upgrade( '10.33.67' );
	$GLOBALS['wpdb'] = $saved;
	return Mobo_Core_Pricing_Legacy_Semantics::state();
};
$st = $adopt( 'static-price', array() );
t_check( empty( $st['decimalRows'] ) && empty( $st['repricePending'] ) && array() === Mobo_Core_Pricing_Legacy_Semantics::fingerprint_fragment(), 'store not on dynamic pricing with leftover decimal rows: no marker, no re-price (identical hash)' );
$st = $adopt( 'static-price', array(
	array( 'connection_id' => 2, 'setting_key' => 'mobo_price_type', 'setting_value' => 'dynamic-price' ),
	array( 'connection_id' => 2, 'setting_key' => 'mobo_dynamic_price', 'setting_value' => json_encode( array( array( 'is_active' => 'true', 'benefit_type' => 'percentage', 'benefit' => '7.5' ) ) ) ),
	array( 'connection_id' => 3, 'setting_key' => 'mobo_price_type', 'setting_value' => 'static-price' ),
	array( 'connection_id' => 3, 'setting_key' => 'mobo_dynamic_price', 'setting_value' => json_encode( array( array( 'is_active' => 'true', 'benefit_type' => 'percentage', 'benefit' => '9.5' ) ) ) ),
) );
t_check( 1 === count( $st['decimalRows'] ) && '7.5' === $st['decimalRows'][0]['benefit'], '...a Connection on dynamic pricing counts; a Connection on static pricing does not' );
$st = $adopt( 'dynamic-price', array(
	array( 'connection_id' => 4, 'setting_key' => 'mobo_dynamic_price', 'setting_value' => json_encode( array( array( 'is_active' => 'true', 'benefit_type' => 'percentage', 'benefit' => '3.5' ) ) ) ),
) );
t_check( 2 === count( $st['decimalRows'] ), '...a Connection without its own price type follows the installation (dynamic here)' );

/* one Reprice run, started by the cron runner (see [12]) - never at adoption */
final class Mobo_Core_Reprice_Queue {
	public static $starts = array(); public static $result = array( 'success' => true ); public static $running_current = false;
	public function start( $source = 'admin' ) { self::$starts[] = array( $source, Mobo_Core_Connection_Context::$id ); return self::$result; }
	public function running_generation_current() { return self::$running_current; }
}
final class Mobo_Core_Lock {
	public static $held = array();
	public static function acquire( $name, $ttl = 30 ) { if ( isset( self::$held[ $name ] ) && self::$held[ $name ] > time() ) { return false; } self::$held[ $name ] = time() + $ttl; return 'tok'; }
	public static function release( $name, $token ) { unset( self::$held[ $name ] ); return true; }
}
final class Mobo_Core_Migration { public static $ready = false; public static $writes = true; public static function normal_runtime_ready( &$reason = null ) { return self::$ready; } public static function connection_scoped_writes_allowed() { return self::$writes; } }
final class Mobo_Core_Storage_Schema { public static $ready = false; public static function is_ready() { return self::$ready; } public static function table_name( $k ) { return ''; } }
Mobo_Core_Reprice_Queue::$starts = array();
$st = $adopt( 'static-price', array() );
t_same( array(), Mobo_Core_Reprice_Queue::$starts, 'unaffected upgraded store: no Reprice run' );
$st = $adopt( 'dynamic-price', array() );
t_check( array() === Mobo_Core_Reprice_Queue::$starts && ! empty( $st['repricePending'] ), 'affected store: adoption only records "re-price pending" (tables/Connections do not exist yet at adoption)' );

/* rule editor: raw POST text goes to the parser */
$ad4 = file_get_contents( $t_inc . 'class-mobo-core-admin.php' );
$cl  = substr( $ad4, strpos( $ad4, 'private function collect_dynamic_price_rows_from_post' ), 3600 );
t_check( false === strpos( $cl, 'wc_format_decimal( $benefit_values[ $i ] )' ) && false !== strpos( $cl, "Mobo_Core_Dynamic_Price_Rules::parse_benefit( \$benefit_raw, \$benefit_type )['value']" ) && false !== strpos( $cl, "'benefit'      => \$benefit," ), 'rule editor: the raw text is parsed ("۵۰٬۰۰۰" saved as 50000, "50.000" as 50000), not wc_format_decimal + float' );

echo "\n[12] review of asis2: cron-driven re-price, no restart of a current run, unclear benefits flagged\n";
/* A 10.33.67-shaped upgrade, the administrator never opens wp-admin. */
Mobo_Core_Connection_Repository::$rows = array( 1 => t_connection_row( 1, 'IRT' ), 7 => t_connection_row( 7, 'IRT' ) );
Mobo_Core_Reprice_Queue::$starts = array(); Mobo_Core_Reprice_Queue::$result = array( 'success' => true ); Mobo_Core_Reprice_Queue::$running_current = false;
Mobo_Core_Lock::$held = array(); Mobo_Core_Migration::$ready = false; Mobo_Core_Storage_Schema::$ready = false;
$st = $adopt( 'dynamic-price', array() );
t_check( array() === Mobo_Core_Reprice_Queue::$starts && ! empty( $st['repricePending'] ), 'upgrade: adoption starts nothing, "re-price pending" persisted' );
$cron = static function () { return Mobo_Core_Pricing_Legacy_Semantics::maybe_queue_reprice(); }; // the runner's pricing self-healing call
update_option( 'mobo_core_db_version', '10.33.67' );
Mobo_Core_Migration::$ready = true; Mobo_Core_Storage_Schema::$ready = true;
t_check( false === $cron() && array() === Mobo_Core_Reprice_Queue::$starts && ! empty( Mobo_Core_Pricing_Legacy_Semantics::state()['repricePending'] ), 'release blocker: migration not completed (db_version 10.33.67) -> nothing started even with runtime + storage ready, still pending' );
update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
Mobo_Core_Migration::$ready = false; Mobo_Core_Storage_Schema::$ready = false;
t_check( false === $cron() && array() === Mobo_Core_Reprice_Queue::$starts && ! empty( Mobo_Core_Pricing_Legacy_Semantics::state()['repricePending'] ), 'cron while the runtime is not ready: nothing started, still pending' );
Mobo_Core_Migration::$ready = true;
t_check( false === $cron() && array() === Mobo_Core_Reprice_Queue::$starts, '...runtime ready but custom storage not ready: nothing started, no attempt used' );
Mobo_Core_Storage_Schema::$ready = true;
Mobo_Core_Reprice_Queue::$result = array( 'success' => false, 'status' => 'db-read-failed' );
t_check( false === $cron() && 1 === count( Mobo_Core_Reprice_Queue::$starts ) && ! empty( Mobo_Core_Pricing_Legacy_Semantics::state()['repricePending'] ), 'cron: Reprice could not start -> "pending" kept (persisted until a real start)' );
Mobo_Core_Reprice_Queue::$result = array( 'success' => true );
t_check( false === $cron() && 1 === count( Mobo_Core_Reprice_Queue::$starts ), '...the next attempt waits 10 minutes (atomic lease, shared by every request)' );
Mobo_Core_Lock::$held = array(); // 10 minutes later
Mobo_Core_Connection_Context::$id = 7; // the runner may be in another Connection's context
$ok = $cron();
Mobo_Core_Connection_Context::$id = 1;
$st = Mobo_Core_Pricing_Legacy_Semantics::state();
t_check( true === $ok && 2 === count( Mobo_Core_Reprice_Queue::$starts ) && array( 'pricing_semantics', 1 ) === Mobo_Core_Reprice_Queue::$starts[1] && empty( $st['repricePending'] ) && ! empty( $st['repriceQueuedAt'] ), 'cron: the Reprice run starts in the Default Connection context, with no admin visit' );
Mobo_Core_Lock::$held = array();
t_check( false === $cron() && 2 === count( Mobo_Core_Reprice_Queue::$starts ), '...and only once' );
/* An administrator's run for the current policy is never restarted. */
Mobo_Core_Reprice_Queue::$starts = array(); Mobo_Core_Lock::$held = array();
$st = $adopt( 'dynamic-price', array() );
update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
Mobo_Core_Reprice_Queue::$running_current = true;
t_check( false === $cron() && array() === Mobo_Core_Reprice_Queue::$starts && 'already-running' === Mobo_Core_Pricing_Legacy_Semantics::state()['repriceOutcome'] && ! empty( Mobo_Core_Pricing_Legacy_Semantics::state()['repriceQueuedAt'] ), 'a running Reprice for the current policy is kept (not restarted) and counts as the re-price' );
Mobo_Core_Reprice_Queue::$running_current = false;
$rq = file_get_contents( $t_inc . 'class-mobo-core-reprice-queue.php' );
t_check( false !== strpos( $rq, "return 'running' === (string) ( \$state['status'] ?? '' ) && \$this->generation_matches_current_policy( \$state );" ), '...running = status running with a matching policy fingerprint' );
/* Concurrency: two requests in the same second -> one attempt. */
Mobo_Core_Reprice_Queue::$starts = array(); Mobo_Core_Lock::$held = array();
$st = $adopt( 'dynamic-price', array() );
update_option( 'mobo_core_db_version', MOBO_CORE_VERSION );
Mobo_Core_Reprice_Queue::$result = array( 'success' => false, 'status' => 'locked' );
$cron(); Mobo_Core_Pricing_Legacy_Semantics::reset_cache(); $cron();
t_same( 1, count( Mobo_Core_Reprice_Queue::$starts ), 'two concurrent attempts -> one Reprice start (the attempt marker is an atomic lease, not a read-then-write option)' );
Mobo_Core_Reprice_Queue::$result = array( 'success' => true );
Mobo_Core_Migration::$ready = false; Mobo_Core_Storage_Schema::$ready = false;
/* Wiring. */
$ls5 = file_get_contents( $t_inc . 'class-mobo-core-pricing-legacy-semantics.php' );
$ad5 = substr( $ls5, strpos( $ls5, 'public static function adopt_on_upgrade(' ), 3000 );
t_check( false === strpos( $ad5, 'self::maybe_queue_reprice();' ), 'adoption no longer calls the Reprice queue' );
$cr5  = file_get_contents( $t_inc . 'class-mobo-core-cron-runner.php' );
$heal = substr( $cr5, strpos( $cr5, '/* Pricing self-healing (cheap; once per invocation)' ), 4000 );
t_check( false !== strpos( $heal, "\$round['pricingSemanticsReprice'] = Mobo_Core_Pricing_Legacy_Semantics::maybe_queue_reprice();" ) && strpos( $heal, 'maybe_queue_reprice' ) < strpos( $heal, '/* Reprice queue. */' ), 'the runner\'s pricing self-healing starts it, before the Reprice stage of the same invocation' );
$mq = substr( $ls5, strpos( $ls5, 'public static function maybe_queue_reprice()' ), 2500 );
t_check( false !== strpos( $mq, "MOBO_CORE_VERSION !== trim( (string) get_option( 'mobo_core_db_version', '' ) )" ) && false !== strpos( $mq, 'Mobo_Core_Migration::normal_runtime_ready()' ) && false !== strpos( $mq, 'Mobo_Core_Storage_Schema::is_ready()' ) && false !== strpos( $mq, 'Mobo_Core_Connection_Context::run(' ), '...gated on the normal runtime and storage, run in the Default Connection context' );

/* Parser: unclear benefits are flagged, never applied silently. */
$P = array( 'Mobo_Core_Dynamic_Price_Rules', 'parse_benefit' );
foreach ( array(
	array( '12,5', 'percentage', 125.0, 'percent_separator' ),
	array( '۱۲٬۵', 'percentage', 125.0, 'percent_separator' ),
	array( '7،25', 'percentage', 725.0, 'percent_separator' ),
	array( '1,250', 'percentage', 1250.0, '' ),
	array( '5%', 'static', 5.0, 'unit_mismatch' ),
	array( '12 تومان', 'percentage', 12.0, 'unit_mismatch' ),
	array( '12%', 'percentage', 12.0, '' ),
	array( '50000 تومان', 'static', 50000.0, '' ),
	array( "\u{2010}5", 'static', 0.0, 'negative' ),
	array( "\u{2013}5", 'percentage', 0.0, 'negative' ),
	array( "\u{2014}5", 'static', 0.0, 'negative' ),
	array( "\u{2015}5", 'static', 0.0, 'negative' ),
	array( "\u{FE63}5", 'static', 0.0, 'negative' ),
	array( "\u{FF0D}5", 'static', 0.0, 'negative' ),
) as $c ) {
	$r = call_user_func( $P, $c[0], $c[1] );
	t_check( abs( $r['value'] - $c[2] ) < 0.000001 && $c[3] === $r['problem'], sprintf( '"%s" (%s) -> %s%s', $c[0], $c[1], $c[2], '' !== $c[3] ? ' + problem ' . $c[3] : '' ) );
}
t_reset();
t_semantics( null );
t_setting( 'mobo_price_type', 'dynamic-price' );
t_setting( 'mobo_dynamic_price', json_encode( array( array( 'is_active' => 'true', 'low' => 0, 'high' => 0, 'benefit_type' => 'percentage', 'benefit' => '12,5' ) ) ) );
$p = calc()->calculate_price_pair( 0, '1000000', null, 'product' );
t_check( '2250000' === $p['regular_price'] && isset( $GLOBALS['t_options']['mobo_core_ambiguous_benefits_reported']['12,5|percent_separator'] ), 'calculator: percentage "12,5" keeps the 10.33.67 reading (125 %, the price the store already had) and raises a problem' );
t_setting( 'mobo_dynamic_price', json_encode( array( array( 'is_active' => 'true', 'low' => 0, 'high' => 0, 'benefit_type' => 'static', 'benefit' => '5%' ) ) ) );
$p = calc()->calculate_price_pair( 0, '1000000', null, 'product' );
t_check( '1000005' === $p['regular_price'] && isset( $GLOBALS['t_options']['mobo_core_ambiguous_benefits_reported']['5%|unit_mismatch'] ), 'calculator: "5%" in a fixed-amount row -> +5 applied as written, unit mismatch reported' );
$cs5 = file_get_contents( $t_inc . 'class-mobo-core-price-calculator.php' );
t_check( false !== strpos( $cs5, "'pricing_rule_benefit_unit_mismatch'" ) && false !== strpos( $cs5, "'percent_separator' => array( 'pricing_rule_benefit_ambiguous'" ), '...problem codes for both' );
/* Rule editor: an unclear benefit refuses the save with the row and reason. */
$adm5 = file_get_contents( $t_inc . 'class-mobo-core-admin.php' );
$vp   = substr( $adm5, strpos( $adm5, 'private function validate_pricing_post()' ), 800 );
t_check( false !== strpos( $vp, 'array_merge( $this->dynamic_benefit_input_problems(),' ), 'rule editor: unclear benefits join the blocking validation (the saved rules stay in force)' );
if ( ! function_exists( 'wp_unslash' ) ) { function wp_unslash( $v ) { return $v; } }
$m0 = strpos( $adm5, '	private function dynamic_benefit_input_problems() {' );
$m1 = strpos( $adm5, "\n\t}\n", $m0 ) + 4;
eval( 'final class T_Admin_Probe { ' . str_replace( 'private function dynamic_benefit_input_problems', 'public function dynamic_benefit_input_problems', substr( $adm5, $m0, $m1 - $m0 ) ) . ' }' );
$_POST = array(
	'mobo_dynamic_low'          => array( '0', '1000001', '', '2000001', '3000001', '4000001', '5000001' ),
	'mobo_dynamic_high'         => array( '1000000', '2000000', '', '3000000', '4000000', '5000000', '' ),
	'mobo_dynamic_benefit_type' => array( 'percentage', 'static', 'static', 'static', 'percentage', 'static', 'percentage' ),
	'mobo_dynamic_benefit'      => array( '12,5', '50.000', '', '5%', '12.5', '-5', '۱۲٫۵' ),
);
$errs = ( new T_Admin_Probe() )->dynamic_benefit_input_problems();
$_POST = array();
t_check( 4 === count( $errs ) && 0 === strpos( $errs[0], 'ردیف 1: سود درصدی «12,5» مبهم است' ) && 0 === strpos( $errs[1], 'ردیف 2: سود «50.000» مبهم است' ) && 0 === strpos( $errs[2], 'ردیف 3: واحد سود «5%»' ) && 0 === strpos( $errs[3], 'ردیف 5: سود «-5» منفی است' ), 'rule editor: "12,5" %, "50.000", "5%" fixed and "-5" are refused with their row (empty rows skipped); "12.5" and "۱۲٫۵" pass' );

echo "\n[13] review of asis3: exact decimals in messages, admin actions gated during the upgrade window\n";
t_same( '12.5', Mobo_Core_Price_Calculator::format_benefit_number( 12.5 ), 'benefit messages show 12.5 (number_format() showed 13)' );
t_same( '7.25', Mobo_Core_Price_Calculator::format_benefit_number( 7.25 ), '...7.25 stays 7.25' );
t_same( '1,250,000', Mobo_Core_Price_Calculator::format_benefit_number( 1250000 ), '...whole amounts keep thousands separators' );
$cs6 = file_get_contents( $t_inc . 'class-mobo-core-price-calculator.php' );
t_check( false !== strpos( $cs6, "\$applied_text = self::format_benefit_number( \$applied )" ) && false === strpos( $cs6, 'number_format( (float) $applied )' ), '...used for every benefit problem message' );
/* Admin guard (behaviour, real method source). */
$adm6 = file_get_contents( $t_inc . 'class-mobo-core-admin.php' );
$g0 = strpos( $adm6, '	const CONNECTION_SCOPED_ADMIN_ACTIONS = array(' );
$g1 = strpos( $adm6, "\n\t}\n", strpos( $adm6, 'public function guard_connection_scoped_admin_actions()' ) ) + 4;
if ( ! function_exists( 'wp_unslash' ) ) { function wp_unslash( $v ) { return $v; } }
if ( ! function_exists( 'wp_doing_ajax' ) ) { function wp_doing_ajax() { return ! empty( $GLOBALS['t_ajax'] ); } }
if ( ! function_exists( 'esc_html' ) ) { function esc_html( $t ) { return $t; } }
if ( ! function_exists( 'wp_die' ) ) { function wp_die( $m = '', $t = '', $a = array() ) { throw new RuntimeException( 'die:' . ( $a['response'] ?? 0 ) . ':' . $m ); } }
if ( ! function_exists( 'wp_send_json_error' ) ) { function wp_send_json_error( $d = null, $code = null ) { throw new RuntimeException( 'json:' . $code . ':' . ( $d['status'] ?? '' ) ); } }
eval( 'final class T_Admin_Guard_Probe { ' . substr( $adm6, $g0, $g1 - $g0 ) . ' }' );
$probe = static function ( $action, $writes, $ajax = false ) {
	$_REQUEST = array( 'action' => $action ); Mobo_Core_Migration::$writes = $writes; $GLOBALS['t_ajax'] = $ajax;
	try { ( new T_Admin_Guard_Probe() )->guard_connection_scoped_admin_actions(); return 'pass'; } catch ( RuntimeException $e ) { return $e->getMessage(); } finally { $_REQUEST = array(); $GLOBALS['t_ajax'] = false; }
};
t_check( 0 === strpos( $probe( 'mobo_core_start_sync', false ), 'die:409:ارتقای پایگاه داده موبو هنوز در حال انجام است' ), 'upgrade window: manual sync start refused (409, Persian reason) before any handler runs' );
foreach ( array( 'mobo_core_start_repair', 'mobo_core_sync_categories', 'mobo_core_start_reprice', 'mobo_core_data_health_apply', 'mobo_core_resync_product', 'mobo_core_price_holds', 'mobo_core_reset_reprice', 'mobo_core_reset_recategorize' ) as $act ) {
	t_check( 0 === strpos( $probe( $act, false ), 'die:409:' ), '...refused: ' . $act );
}
t_same( 'json:409:upgrade-in-progress', $probe( 'mobo_core_save_product_pricing_override', false, true ), '...AJAX pricing override refused with JSON 409' );
foreach ( array( 'mobo_core_stale_order_send', 'mobo_core_retry_mobo_order_submission', 'mobo_core_cancel_sync', 'mobo_core_save_settings', 'mobo_core_support_grant' ) as $act ) {
	t_same( 'pass', $probe( $act, false ), 'never blocked during the window: ' . $act );
}
t_same( 'pass', $probe( 'mobo_core_start_sync', true ), 'after the migration (or ownership proven): manual sync allowed' );
Mobo_Core_Migration::$writes = true;
t_check( false !== strpos( $adm6, "add_action( 'admin_init', array( \$this, 'guard_connection_scoped_admin_actions' ), 0 );" ), '...registered on admin_init priority 0 (admin-post and admin-ajax)' );
t_check( false !== strpos( $adm6, "\$admin_fallback['stopReason'] = 'upgrade-in-progress';" ) && false !== strpos( $adm6, "\$image_queue_result['status'] = 'upgrade-in-progress';" ) && false !== strpos( $adm6, 'if ( $is_stale && self::connection_scoped_writes_allowed() ) {' ), 'status polls do no inline sync / image / Reprice work during the window' );

echo "\n[14] review of conflict2: remaining admin gaps in the upgrade window\n";
t_same( 'json:409:upgrade-in-progress', $probe( 'mobo_core_data_health_step', false, true ), 'data-health AJAX step (it continues an apply job) refused with JSON 409' );
t_same( 'pass', $probe( 'mobo_core_data_health_step', true, true ), '...allowed after the migration' );
Mobo_Core_Migration::$writes = true;
$rq7 = file_get_contents( $t_inc . 'class-mobo-core-recategorize-queue.php' );
$sp7 = substr( $rq7, strpos( $rq7, 'public static function maybe_start_pending_reapply(' ), 900 );
t_check( false !== strpos( $sp7, '! Mobo_Core_Migration::connection_scoped_writes_allowed()' ) && false !== strpos( $sp7, 'update_option( self::DEFERRED_REAPPLY_OPTION,' ) && false !== strpos( $sp7, "'upgrade-in-progress'" ), 'category-mapping save during the window: the mapping is saved, the Recategorize re-apply is deferred (not started)' );
$cr7 = file_get_contents( $t_inc . 'class-mobo-core-cron-runner.php' );
t_check( false !== strpos( $cr7, "\$round['deferredCategoryReapply'] = Mobo_Core_Recategorize_Queue::maybe_start_deferred_reapply();" ), '...and the cron runner starts the deferred re-apply once writes are allowed' );

echo "\n[15] review of the backfill quarantine: deferred re-apply kept until it starts; GUID fallback after identity retirement\n";
$rq8 = file_get_contents( $t_inc . 'class-mobo-core-recategorize-queue.php' );
$sp8 = substr( $rq8, strpos( $rq8, 'public static function maybe_start_pending_reapply(' ), 3200 );
t_check( false !== strpos( $sp8, "Mobo_Core_Lock::acquire( 'recategorize_queue_worker', 30 );" ) && false === strpos( substr( $sp8, 0, strpos( $sp8, '$queue = new self();' ) ), 'delete_option( self::DEFERRED_REAPPLY_OPTION )' ), 'the deferral is no longer cleared before the lock (a busy lock keeps it)' );
t_check( false !== strpos( $sp8, "if ( \$ok ) {\n\t\t\t\tdelete_option( self::DEFERRED_REAPPLY_OPTION ); // Only once the run has started." ) && 3 === substr_count( $sp8, 'delete_option( self::DEFERRED_REAPPLY_OPTION )' ), '...cleared only when resolved: started, already running, or nothing pending' );
$doc8 = substr( $rq8, strpos( $rq8, 'public static function maybe_start_pending_reapply(' ) - 700, 700 );
t_check( false !== strpos( $doc8, 'Start a targeted re-apply for products' ) && false !== strpos( $doc8, '@param string $source Source label.' ), 'its docblock is attached to the method again' );
$mg8 = file_get_contents( $t_inc . 'class-mobo-core-migration.php' );
$va8 = substr( $mg8, strpos( $mg8, 'private static function ownership_object_validity(' ), 2600 );
t_check( false !== strpos( $va8, 'Mobo_Core_Storage_Identity_Meta_Retirement::is_fenced()' ) && false !== strpos( $va8, 'self::ownership_custom_guid( $id,' ) && false !== strpos( $mg8, "\$column = \$variation ? 'variant_guid' : 'product_guid';" ), 'conflict scoring reads the GUID from the Custom identity tables once identity meta is retired (fenced)' );
$bf8 = file_get_contents( $t_inc . 'class-mobo-core-storage-backfill.php' );
$pp8 = substr( $bf8, strpos( $bf8, 'private static function persist_progress(' ) - 900, 900 );
t_check( false !== strpos( $pp8, 'Persist the durable backfill cursor and status.' ) && false === strpos( $pp8, 'Process at most one ordered legacy-map batch.' ), 'backfill: persist_progress has its own docblock; process_batch has the batch docblock' );

echo "\n[16] migration status snapshot: progress moves only when something progresses\n";
require_once $t_inc . 'class-mobo-core-migration-quarantine.php';
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $v ) { return json_encode( $v ); } }
$MQ = 'Mobo_Core_Migration_Quarantine';
delete_option( $MQ::STATUS_OPTION );
$MQ::save_status_snapshot( array( 'databaseVersion' => '10.33.67', 'workers' => array( 'operational' => array( 'status' => 'waiting-backfill' ) ) ) );
$s1 = $MQ::status_snapshot();
$o = $s1; $o['progressAt'] = 1000; $o['updatedAt'] = 1000; update_option( $MQ::STATUS_OPTION, $o );
$MQ::save_status_snapshot( array( 'databaseVersion' => '10.33.67', 'workers' => array( 'operational' => array( 'status' => 'waiting-backfill' ) ) ) );
$s2 = $MQ::status_snapshot();
t_check( 1000 === $s2['progressAt'] && 1000 === $s2['updatedAt'] && $s2['lastRunAt'] > 1000, 'an identical run keeps progressAt/updatedAt (MigrationStalled can fire); lastRunAt shows liveness' );
$MQ::save_status_snapshot( array( 'databaseVersion' => '10.33.67', 'workers' => array( 'operational' => array( 'status' => 'proving' ) ) ) );
$s3 = $MQ::status_snapshot();
t_check( $s3['progressAt'] > 1000 && $s3['updatedAt'] === $s3['progressAt'], 'a changed phase moves progressAt (and updatedAt)' );
$a = $MQ::progress_fingerprint( array( 'backfill' => array( 'status' => 'retry', 'cursor' => 5, 'attempts' => 1, 'nextRetryAt' => 100 ) ) );
$b = $MQ::progress_fingerprint( array( 'backfill' => array( 'status' => 'retry', 'cursor' => 5, 'attempts' => 4, 'nextRetryAt' => 900 ) ) );
$c = $MQ::progress_fingerprint( array( 'backfill' => array( 'status' => 'retry', 'cursor' => 6, 'attempts' => 1, 'nextRetryAt' => 100 ) ) );
t_check( $a === $b && $a !== $c, 'retries (attempts / nextRetryAt) are not progress; a moved backfill cursor is' );
$mq9 = file_get_contents( $t_inc . 'class-mobo-core-migration-quarantine.php' );
t_check( false !== strpos( $mq9, "'systemic'    => absint( \$health['systemic'] ?? 0 )," ) && false !== strpos( $mq9, "'nextRetryAt' => absint( \$health['nextRetryAt'] ?? 0 )," ), 'the snapshot carries backfill {status, systemic, blocked, quarantined, gaps, cursor, attempts, nextRetryAt}' );
$mg9 = file_get_contents( $t_inc . 'class-mobo-core-migration.php' );
$cg9 = substr( $mg9, strpos( $mg9, 'private static function ownership_custom_guid(' ), 1400 );
t_check( false !== strpos( $cg9, 'WHERE {$woo} = %d LIMIT 1' ) && false === strpos( $cg9, 'get_by_woo_' ) && false === strpos( $cg9, 'cached_row' ), 'ownership GUID fallback: a direct owner read by Woo id (no current-Connection lookup, no request cache)' );

echo "\n[17] review of 1e28af7: verification rule and retained-legacy reads\n";
require_once $t_inc . 'class-mobo-core-storage-bridge.php';
$BR = 'Mobo_Core_Storage_Bridge';
$snap = array( 'product_seen_revision' => 10, 'product_applied_revision' => 10, 'variant_seen_revision' => 4, 'variant_applied_revision' => 4, 'product_source_hash' => 'abc', 'sync_incomplete_meta' => false, 'meta_presence' => array( 'product_seen_revision' => true, 'product_applied_revision' => true, 'variant_seen_revision' => true, 'variant_applied_revision' => true ) );
$row  = array( 'product_seen_revision' => 10, 'product_applied_revision' => 10, 'variant_seen_revision' => 4, 'variant_applied_revision' => 4, 'product_source_hash' => 'abc', 'sync_incomplete_meta' => 0, 'product_seen_revision_present' => 1, 'product_applied_revision_present' => 1, 'variant_seen_revision_present' => 1, 'variant_applied_revision_present' => 1 );
t_check( true === $BR::row_covers_snapshot( $row, $snap, 'product' ), 'equal watermarks, same hash/flag/presence -> covered' );
$zero = array_merge( $row, array( 'product_seen_revision' => 0, 'product_applied_revision' => 0, 'variant_seen_revision' => 0, 'variant_applied_revision' => 0, 'product_source_hash' => '' ) );
t_check( false === $BR::row_covers_snapshot( $zero, $snap, 'product' ), 'HIGH: a row mirrored from EMPTY post-fence reads (zeros) does not cover the real legacy values -> not pruned' );
t_check( false === $BR::row_covers_snapshot( array_merge( $row, array( 'product_source_hash' => 'zzz' ) ), $snap, 'product' ), 'equal watermarks, different hash -> not covered' );
t_check( false === $BR::row_covers_snapshot( array_merge( $row, array( 'sync_incomplete_meta' => 1 ) ), $snap, 'product' ), 'equal watermarks, different incomplete flag -> not covered' );
t_check( true === $BR::row_covers_snapshot( array_merge( $row, array( 'product_seen_revision' => 11, 'product_source_hash' => 'new' ) ), $snap, 'product' ), 'a newer Custom row (dominating watermark) covers stale legacy values' );
t_check( false === $BR::row_covers_snapshot( null, $snap, 'product' ), 'no Custom row -> not covered' );
$vs = array( 'variant_seen_revision' => 3, 'variant_applied_revision' => 3, 'variant_source_hash' => 'h', 'sync_incomplete_meta' => true, 'meta_presence' => array() );
t_check( true === $BR::row_covers_snapshot( array( 'variant_seen_revision' => 3, 'variant_applied_revision' => 3, 'variant_source_hash' => 'h', 'sync_incomplete_meta' => 1 ), $vs, 'variation' ) && false === $BR::row_covers_snapshot( array( 'variant_seen_revision' => 2, 'variant_applied_revision' => 3, 'variant_source_hash' => 'h', 'sync_incomplete_meta' => 1 ), $vs, 'variation' ), 'variations: same rule on the variant watermarks/hash' );
update_option( Mobo_Core_Migration_Quarantine::OPTION, array( 777 => array( 'w' => 'backfill', 'r' => 'mirror_failed' ) ) );
$rq = new ReflectionProperty( 'Mobo_Core_Migration_Quarantine', 'items' ); $rq->setAccessible( true ); $rq->setValue( null, null );
t_check( true === Mobo_Core_Migration_Quarantine::retains_legacy( 777 ) && false === Mobo_Core_Migration_Quarantine::retains_legacy( 778 ), 'retains_legacy(): true only for marked (quarantined) posts' );
$rq->setValue( null, null );

t_done();
