<?php
/**
 * Batch C money: 10.33.67 pass-through for the adopted legacy Default
 * Connection, explicit-only currency conversion, Persian stop notices.
 *
 *  [1] upgrade adoption (IRR / IRHT / IRT / fresh install / 10.34.x), removal of
 *      a materialized preference, ensure_defaults never materializes it;
 *  [2] covered stores: compatible (prices raw, purchase not blocked), shipping
 *      x10 only for IRR (old filter honored); not covered: non-Default
 *      Connection, non-Toman contract, currency changed after the upgrade;
 *  [3] admin POST: the select alone is never saved; explicit enable saves +
 *      ends the pass-through (IRR then converts x10); explicit disable restores it;
 *  [4] Persian notices when price sync / auto-ordering is stopped.
 *
 * Run: php tests-dev/money-legacy-mode-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['t_options'] = array();
$GLOBALS['t_filters'] = array();
$GLOBALS['t_failures'] = 0;
$GLOBALS['t_checks']   = 0;
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function add_option( $k, $v, $d = '', $a = null ) { if ( ! array_key_exists( $k, $GLOBALS['t_options'] ) ) { $GLOBALS['t_options'][ $k ] = $v; } return true; }
function delete_option( $k ) { unset( $GLOBALS['t_options'][ $k ] ); return true; }
function apply_filters( $tag, $value, ...$args ) { return isset( $GLOBALS['t_filters'][ $tag ] ) ? call_user_func( $GLOBALS['t_filters'][ $tag ], $value, ...$args ) : $value; }
function get_woocommerce_currency() { return (string) get_option( 'woocommerce_currency', '' ); }
function wc_get_price_decimals() { return 0; }
function current_user_can( $c ) { return true; }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
class WP_Error { private $c; private $m; public function __construct( $c = '', $m = '', $d = null ) { $this->c = $c; $this->m = $m; } public function get_error_code() { return $this->c; } public function get_error_message() { return $this->m; } }
function is_wp_error( $t ) { return $t instanceof WP_Error; }
final class Mobo_Core_Settings {
	public static function get( $k, $d = '' ) { return get_option( $k, $d ); }
	public static function update( $k, $v, $a = null ) { return update_option( $k, $v ); }
	public static function defaults() { return array( 'mobo_core_money_target_preference' => 'store', 'mobo_price_type' => 'static-price' ); }
}
final class Mobo_Core_Connection_Context { public static $id = 0; public static function get_effective_connection_id() { return self::$id; } public static function get_current_connection_id() { return self::$id; } }
final class Mobo_Core_Connection_Repository {
	public static $rows = array();
	public static function get_by_id( $id ) { return self::$rows[ absint( $id ) ] ?? null; }
	public static function get_by_id_fresh( $id ) { return self::get_by_id( $id ); }
	public static function get_runtime_connection() { return self::get_by_id( Mobo_Core_Connection_Context::$id > 0 ? Mobo_Core_Connection_Context::$id : 1 ); }
	public static function list_enabled() { return array_values( array_filter( self::$rows, static function ( $r ) { return ! empty( $r['is_enabled'] ); } ) ); }
}

function t_check( $cond, $label ) {
	$GLOBALS['t_checks']++;
	echo ( $cond ? '  ok   - ' : '  FAIL - ' ) . $label . "\n";
	if ( ! $cond ) { $GLOBALS['t_failures']++; }
}
function t_same( $e, $a, $label ) { t_check( $e === $a, $label . ( $e === $a ? '' : ' (expected ' . var_export( $e, true ) . ', got ' . var_export( $a, true ) . ')' ) ); }

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-money-converter.php';
require $inc . 'class-mobo-core-money-target-settings.php';
require $inc . 'class-mobo-core-money-policy.php';
require $inc . 'class-mobo-core-money-legacy-mode.php';
require_once $inc . 'class-mobo-core-source-brand.php';
require $inc . 'class-mobo-core-migration.php';

$P = 'Mobo_Core_Money_Policy';
$L = 'Mobo_Core_Money_Legacy_Mode';
function row( $id, $default, $unit = 'IRT', $name = '' ) {
	return array( 'id' => $id, 'is_default' => $default ? 1 : 0, 'is_enabled' => 1, 'display_name' => $name, 'money_unit' => $unit, 'money_fraction_digits' => 0, 'money_price_representation' => 'major', 'money_contract_version' => 1 );
}
function reset_site( $currency, $prev = '10.33.67' ) {
	$GLOBALS['t_options'] = array( 'woocommerce_currency' => $currency );
	$GLOBALS['t_filters'] = array();
	Mobo_Core_Connection_Repository::$rows = array( 1 => row( 1, true, 'IRT', 'Default' ) );
	Mobo_Core_Connection_Context::$id = 1;
	if ( null !== $prev ) { Mobo_Core_Money_Legacy_Mode::adopt_on_upgrade( $prev ); }
}

/* ================================================================== */
echo "[1] Adoption on the forced update\n";
reset_site( 'IRR' );
t_same( true, $L::state()['active'], 'IRR store upgraded from 10.33.67: pass-through active' );
reset_site( 'IRHT' );
t_same( true, $L::state()['active'], 'IRHT (thousand Toman) store: pass-through active' );
reset_site( 'irhr' );
t_same( 'IRHR', $L::state()['storeCurrency'], 'IRHR stored upper-case' );
reset_site( 'IRT' );
t_same( false, $L::state()['active'], 'IRT store: nothing to carry forward' );
reset_site( 'IRR', '' );
t_same( array(), $L::state(), 'fresh install: no adoption (10.34.77 contract applies)' );
reset_site( 'IRR', '10.34.77' );
t_same( array(), $L::state(), 'already 10.34.x: no adoption' );
reset_site( 'IRR', null );
update_option( 'mobo_core_money_target_preference', 'store' );           // materialized by an earlier pass
$L::adopt_on_upgrade( '10.33.67' );
t_same( false, get_option( 'mobo_core_money_target_preference', false ), 'materialized preference without explicit-save marker removed' );
reset_site( 'IRR', null );
update_option( 'mobo_core_money_target_preference', 'IRR' );
update_option( $L::SAVED_AT_OPTION, time() );
$L::adopt_on_upgrade( '10.33.67' );
t_same( 'IRR', get_option( 'mobo_core_money_target_preference', false ), 'explicitly saved preference kept' );
reset_site( 'IRR', null );
$ed = new ReflectionMethod( 'Mobo_Core_Migration', 'ensure_defaults' );
$ed->setAccessible( true );
$ed->invoke( null );
t_same( false, get_option( 'mobo_core_money_target_preference', false ), 'ensure_defaults never materializes the conversion preference' );
t_same( 'static-price', get_option( 'mobo_price_type', false ), '  other defaults still materialized' );

/* ================================================================== */
echo "\n[2] Covered stores keep the 10.33.67 behavior\n";
reset_site( 'IRR' );
$st = $P::compatibility_status( 1, true );
t_same( true, $st['compatible'], 'IRR + IRT contract (Default): compatible' );
t_same( 'legacy_passthrough', $st['code'], '  code legacy_passthrough' );
t_same( true, $P::assert_compatible( 1, true ), 'purchase/wallet gate (assert_compatible) not blocked' );
t_same( true, $P::assert_pricing_compatible( 1 ), 'pricing gate not blocked' );
t_same( 123456.0, $P::source_amount_to_store_amount( '123456' ), 'prices stay raw (no x10) like 10.33.67' );
t_same( 150000.0, $P::shipping_source_to_store( '15000', 1 ), 'shipping x10 for IRR like 10.33.67' );
t_same( 15000.0, $P::shipping_store_to_source( 150000, 1 ), '  and back /10' );
$GLOBALS['t_filters']['mobo_core_shipping_source_to_store_multiplier'] = static function ( $m ) { return 1.0; };
t_same( 15000.0, $P::shipping_source_to_store( '15000', 1 ), '  old shipping multiplier filter still honored' );
reset_site( 'IRHT' );
t_same( true, $P::compatibility_status( 1, true )['compatible'], 'IRHT store: compatible' );
t_same( 15000.0, $P::shipping_source_to_store( '15000', 1 ), '  shipping x1 for IRHT like 10.33.67' );
t_same( true, $P::compatibility_status_for_row( Mobo_Core_Connection_Repository::$rows[1] )['compatible'], '  row-based status agrees' );

reset_site( 'IRR' );
Mobo_Core_Connection_Repository::$rows[2] = row( 2, false, 'IRT', 'Second' );
t_same( 'money_unit_mismatch', $P::compatibility_status( 2, true )['code'], 'non-Default Connection: 10.34.77 contract (mismatch)' );
Mobo_Core_Connection_Repository::$rows[1]['money_unit'] = 'IRR';
update_option( 'woocommerce_currency', 'IRHT' );
t_same( false, $P::compatibility_status( 1, true )['compatible'], 'non-Toman Source contract: not covered' );
reset_site( 'IRR' );
update_option( 'woocommerce_currency', 'IRHT' );
t_same( false, $P::compatibility_status( 1, true )['compatible'], 'currency changed after the upgrade: pass-through ends (currency guard / Reprice apply)' );
reset_site( 'IRR', '' );
t_same( 'money_unit_mismatch', $P::compatibility_status( 1, true )['code'], 'fresh IRR install: mismatch (fail closed until explicit conversion)' );
t_same( 'mobo_core_money_price_conversion_not_enabled', $P::pricing_conversion_context( 1 )->get_error_code(), '  pricing needs an explicit conversion choice' );

/* ================================================================== */
echo "\n[3] Admin: conversion only through the explicit checkbox\n";
reset_site( 'IRR' );
$r = $L::apply_admin_post( array( 'mobo_core_money_target_preference' => 'store' ) );
t_same( false, $r['changed'], 'saving the Connection form (token change) with the select posted changes nothing' );
t_same( false, get_option( 'mobo_core_money_target_preference', false ), '  no preference written' );
t_same( true, $L::state()['active'], '  pass-through still active' );
$r = $L::apply_admin_post( array( 'mobo_core_money_conversion_enable' => '1', 'mobo_core_money_target_preference' => 'bogus' ) );
t_check( '' !== $r['error'] && false === get_option( 'mobo_core_money_target_preference', false ), 'invalid destination with enable: rejected, nothing written' );
$r = $L::apply_admin_post( array( 'mobo_core_money_conversion_enable' => '1', 'mobo_core_money_target_preference' => 'store' ) );
t_same( true, $r['changed'], 'explicit enable saves the preference' );
t_check( false !== get_option( $L::SAVED_AT_OPTION, false ), '  explicit-save marker recorded' );
t_same( false, $L::state()['active'], '  pass-through ended (conversion_enabled)' );
t_same( 'money_unit_mismatch', $P::compatibility_status( 1, true )['code'], '  purchase/wallet now follow the strict contract' );
t_same( 150000.0, $P::shipping_source_to_store( '15000', 1 ), '  shipping converts IRT->IRR through the opted-in bridge' );
t_check( ! is_wp_error( $P::pricing_conversion_context( 1 ) ), '  pricing conversion context active (x10 conversion)' );
$r = $L::apply_admin_post( array( 'mobo_core_money_conversion_enable' => '1', 'mobo_core_money_conversion_disable' => '1', 'mobo_core_money_target_preference' => 'store' ) );
t_check( '' !== $r['error'], 'enable + disable together: rejected' );
$r = $L::apply_admin_post( array( 'mobo_core_money_conversion_disable' => '1' ) );
t_same( true, $r['changed'], 'explicit disable removes the preference' );
t_same( false, get_option( 'mobo_core_money_target_preference', false ), '  preference gone' );
t_same( true, $L::state()['active'], '  10.33.67 pass-through restored' );
t_same( 'legacy_passthrough', $P::compatibility_status( 1, true )['code'], '  compatible again' );
$admin = file_get_contents( $inc . 'class-mobo-core-admin.php' );
t_check( false === strpos( $admin, 'فقط پیش‌نمایش' ) && false === strpos( $admin, 'تبدیل مبالغ Shipping و خرید Provider هنوز فعال نیست' ) && false !== strpos( $admin, 'mobo_core_money_conversion_enable' ), 'admin texts no longer claim "preview only" / shipping inactive; explicit checkbox present' );

/* ================================================================== */
echo "\n[4] Persian notices when currency stops price sync or auto-ordering\n";
reset_site( 'IRR', '' );
$n = $L::notices();
t_check( 1 === count( $n ) && 'error' === $n[0]['type'] && false !== strpos( $n[0]['text'], 'همگام‌سازی قیمت و ثبت خودکار سفارش در Default متوقف است' ), 'mismatch without conversion: error notice (sync + ordering stopped)' );
update_option( 'mobo_core_money_target_preference', 'store' );
update_option( $L::SAVED_AT_OPTION, time() );
$n = $L::notices();
t_check( 1 === count( $n ) && false !== strpos( $n[0]['text'], 'ثبت خودکار سفارش در منبع' ) && false === strpos( $n[0]['text'], 'همگام‌سازی قیمت و' ), 'conversion enabled: notice says only auto-ordering is stopped' );
reset_site( 'IRR' );
$n = $L::notices();
t_check( 1 === count( $n ) && 'info' === $n[0]['type'] && false !== strpos( $n[0]['text'], '10.33.67' ) && false !== strpos( $n[0]['text'], 'پنل Default' ) && false === strpos( $n[0]['text'], 'IRR' ) && false === strpos( $n[0]['text'], 'تبدیل ارز' ), 'pass-through active: neutral info notice (Persian unit names, compare with the Mobo panel, no push to enable conversion)' );
reset_site( 'IRT' );
t_same( array(), $L::notices(), 'IRT store: no notice' );
$h = $L::health_payload();
t_check( array_key_exists( 'active', $h ) && array_key_exists( 'conversionEnabled', $h ) && array_key_exists( 'currentCurrency', $h ), 'health payload flags present' );

echo "\n" . $GLOBALS['t_checks'] . ' checks, ' . $GLOBALS['t_failures'] . ' failure(s) on PHP ' . PHP_VERSION . "\n";
exit( $GLOBALS['t_failures'] > 0 ? 1 : 0 );
