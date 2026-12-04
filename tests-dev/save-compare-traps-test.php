<?php
/**
 * 10.34.84: values WordPress/WooCommerce store differently from what the sync wrote
 * must not fail the after-save check or cause a save on every sync
 * (reports/ISSUES-SAVE-COMPARE-FA.md, ISSUE-1..9).
 *
 * Run: php tests-dev/save-compare-traps-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;
function check( $label, $ok ) {
	if ( $ok ) { $GLOBALS['__pass']++; echo "  ok   - $label\n"; } else { $GLOBALS['__fail']++; echo "  FAIL - $label\n"; }
}

$GLOBALS['__options'] = array();
function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['__options'] ) ? $GLOBALS['__options'][ $key ] : $default; }

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-stock-policy.php';
require $inc . 'class-mobo-core-product-sync.php';
$P = 'Mobo_Core_Stock_Policy';
$S = 'Mobo_Core_Product_Sync';

echo "[ISSUE-1] out-of-stock threshold\n";
$managed = function ( $qty ) { return array( 'manage' => true, 'qty' => $qty, 'status' => $qty > 0 ? 'instock' : 'outofstock' ); };
check( 'threshold 0: qty 1 is instock', 'instock' === $P::woo_status( $managed( 1 ), 0 ) );
check( 'threshold 2: qty 2 is saved outofstock (as WooCommerce does)', 'outofstock' === $P::woo_status( $managed( 2 ), 2 ) );
check( 'threshold 2: qty 3 is instock', 'instock' === $P::woo_status( $managed( 3 ), 2 ) );
check( 'qty 0 is always outofstock', 'outofstock' === $P::woo_status( $managed( 0 ), 0 ) );
check( 'unmanaged state keeps its status', 'instock' === $P::woo_status( array( 'manage' => false, 'qty' => null, 'status' => 'instock' ), 5 ) );
$wc_saved = array( 'manage' => true, 'qty' => 2, 'status' => 'outofstock', 'backorders' => 'no' );
check( 'props WooCommerce saved under threshold 2 match the desired qty 2', $P::props_match( $wc_saved, $managed( 2 ), 2 ) );
check( 'the same props do not match with threshold 0 (still detected as wrong)', ! $P::props_match( $wc_saved, $managed( 2 ), 0 ) );
check( 'instock with qty 2 under threshold 2 is not a match (WooCommerce would change it)', ! $P::props_match( array( 'manage' => true, 'qty' => 2, 'status' => 'instock', 'backorders' => 'no' ), $managed( 2 ), 2 ) );
check( 'a quantity change is still a change', ! $P::props_match( $wc_saved, $managed( 3 ), 2 ) );
$GLOBALS['__options']['woocommerce_notify_no_stock_amount'] = '2';
check( 'threshold is read from the store option when not given', $P::props_match( $wc_saved, $managed( 2 ) ) );
$GLOBALS['__options']['woocommerce_notify_no_stock_amount'] = '-2';
check( 'negative option behaves like WooCommerce absint()', 2 === $P::out_of_stock_threshold() );
unset( $GLOBALS['__options']['woocommerce_notify_no_stock_amount'] );
check( 'missing option = 0', 0 === $P::out_of_stock_threshold() );
$vis = file_get_contents( $inc . 'class-mobo-core-source-visibility.php' );
check( 'set_stock_props writes the status WooCommerce keeps', false !== strpos( $vis, '$status = Mobo_Core_Stock_Policy::woo_status( $state );' ) && false !== strpos( $vis, '$product->set_stock_status( $status );' ) );

echo "[ISSUE-2] persisted ('edit') values in compares\n";
$src = file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
check( 'price compare uses edit context', false !== strpos( $src, "wc_format_decimal( \$object->get_regular_price( 'edit' ) ) !== wc_format_decimal( \$pair['regular_price'] )" ) && false !== strpos( $src, "wc_format_decimal( \$object->get_sale_price( 'edit' ) ) !== wc_format_decimal( \$pair['sale_price'] )" ) );
check( 'no view-context price/stock getter left in product sync', 0 === preg_match( '/->get_(regular_price|sale_price|stock_status|stock_quantity|manage_stock|backorders)\(\s*\)/', $src ) );
check( 'no view-context get_name() in a title compare', 0 === preg_match( '/stored_title_matches\( \$\w+->get_name\(\s*\)/', $src ) );

echo "[ISSUE-3] variation title is compared with WooCommerce's generated title\n";
check( 'variation no-op check uses the generated title', false !== strpos( $src, '$generated = self::woo_variation_title( $variation );' ) && false !== strpos( $src, 'self::stored_title_matches( $variation->get_name( \'edit\' ), $generated )' ) );
check( 'probe class file exists and extends the WooCommerce variation data store', false !== strpos( (string) file_get_contents( $inc . 'class-mobo-core-variation-title-probe.php' ), 'class Mobo_Core_Variation_Title_Probe extends WC_Product_Variation_Data_Store_CPT' ) );
$m = new ReflectionMethod( $S, 'woo_variation_title' );
$m->setAccessible( true );
check( 'without WooCommerce the generated title is unknown (compare skipped, no fatal)', null === $m->invoke( null, new stdClass() ) );

echo "[ISSUE-4] description written once per Source text\n";
$h = md5( 'desc \\ x' );
check( 'fingerprint = source hash | md5(stored)', $h . '|' . md5( 'desc  x' ) === $S::description_write_fingerprint( $h, 'desc  x' ) );
check( 'another stored text gives another fingerprint (manual edit is rewritten)', $S::description_write_fingerprint( $h, 'desc  x' ) !== $S::description_write_fingerprint( $h, 'edited' ) );
check( 'a description write that did not land is not recorded (retried next sync)', false !== strpos( $src, "if ( is_string( \$after ) && ( \$after !== \$stored || \$after === \$description ) ) {" ) );
check( 'description path checks the fingerprint before saving and records it after', false !== strpos( $src, "self::description_write_fingerprint( \$source_hash, \$stored ) === (string) \$product->get_meta( self::META_DESCRIPTION_APPLIED, true, 'edit' )" ) && false !== strpos( $src, 'update_post_meta( $product_id, self::META_DESCRIPTION_APPLIED, self::description_write_fingerprint( $source_hash, $after ) );' ) );

echo "[ISSUE-5] truncated unique slug\n";
class Fake_Slug_Product { public $slug; public $id; function __construct( $s, $i ) { $this->slug = $s; $this->id = $i; } function get_slug( $c = 'view' ) { return $this->slug; } function get_id() { return $this->id; } }
$GLOBALS['__unique'] = '';
function wp_unique_post_slug( $slug, $id, $status, $type, $parent ) { return $GLOBALS['__unique']; }
function get_post_status( $id ) { return 'publish'; }
if ( ! function_exists( 'absint' ) ) { function absint( $v ) { return abs( (int) $v ); } }
function wp_get_post_parent_id( $id ) { return 0; }
$sync = ( new ReflectionClass( $S ) )->newInstanceWithoutConstructor();
$match = new ReflectionMethod( $S, 'product_slug_matches_expected' );
$match->setAccessible( true );
$expected = str_repeat( '%d9%85', 33 ) . '-a54';
$truncated = substr( $expected, 0, 186 ) . '-2';
$GLOBALS['__unique'] = $truncated;
check( 'a WordPress-truncated "x…-2" that wp_unique_post_slug() returns is converged', true === $match->invoke( $sync, new Fake_Slug_Product( $truncated, 5 ), $expected ) );
$GLOBALS['__unique'] = $expected;
check( 'once the slug is free again the truncated one is a change', false === $match->invoke( $sync, new Fake_Slug_Product( $truncated, 5 ), $expected ) );
$GLOBALS['__unique'] = 'other';
check( 'a slug without a -N suffix is a change', false === $match->invoke( $sync, new Fake_Slug_Product( 'other', 5 ), $expected ) );
$GLOBALS['__unique'] = 'x-2';
check( 'the plain "x-2" case still converges', true === $match->invoke( $sync, new Fake_Slug_Product( 'x-2', 5 ), 'x' ) );
check( 'identical slug matches', true === $match->invoke( $sync, new Fake_Slug_Product( 'x', 5 ), 'x' ) );

echo "[ISSUE-6] category URLs keep percent-encoded octets\n";
$cs  = file_get_contents( $inc . 'class-mobo-core-category-sync.php' );
$cm  = file_get_contents( $inc . 'class-mobo-core-category-map.php' );
check( 'category sync slug_from_url no longer uses sanitize_text_field', false !== strpos( $cs, '$url = Mobo_Core_Product_Exclusions::sanitize_source_url( $url ); /* 10.34.84' ) );
check( 'category map slug_from_url no longer uses sanitize_text_field', false !== strpos( $cm, '$url = Mobo_Core_Product_Exclusions::sanitize_source_url( $url ); /* 10.34.84' ) );
check( 'no URL passes through sanitize_text_field in category code', 0 === preg_match( '/sanitize_text_field\( \(string\) \$(url|remote_url) \)|sanitize_text_field\( \(string\) get_term_meta\( \$term_id, \'mobo_category_url\'/', $cs . $cm ) );
require $inc . 'class-mobo-core-product-exclusions.php';
$enc = 'https://src.ir/product-category/%D9%85%D9%88%D8%A8%D8%A7%DB%8C%D9%84/';
check( 'sanitize_source_url keeps %XX', $enc === Mobo_Core_Product_Exclusions::sanitize_source_url( $enc ) );
$root = getenv( 'MOBO_TEST_WP_ROOT' ) ?: 'C:/MOBO-WORK/staging/sites/griffinstore/';
$root = rtrim( str_replace( '\\', '/', $root ), '/' ) . '/';
if ( is_file( $root . 'wp-includes/formatting.php' ) && is_file( $root . 'wp-includes/http.php' ) ) {
	if ( ! defined( 'WPINC' ) ) { define( 'WPINC', 'wp-includes' ); }
	if ( ! function_exists( 'str_starts_with' ) ) { function str_starts_with( $h, $n ) { return '' === $n || 0 === strpos( $h, $n ); } }
	if ( ! function_exists( 'str_contains' ) ) { function str_contains( $h, $n ) { return '' === $n || false !== strpos( $h, $n ); } }
	require_once $root . 'wp-includes/plugin.php';
	require_once $root . 'wp-includes/formatting.php';
	require_once $root . 'wp-includes/http.php';
	if ( ! function_exists( '_wp_can_use_pcre_u' ) ) { function _wp_can_use_pcre_u( $set = null ) { return true; } }
	if ( is_file( $root . 'wp-includes/compat-utf8.php' ) ) { require_once $root . 'wp-includes/compat-utf8.php'; }
	if ( is_file( $root . 'wp-includes/utf8.php' ) ) { require_once $root . 'wp-includes/utf8.php'; }
	$GLOBALS['__options']['blog_charset'] = 'UTF-8';
	if ( ! function_exists( 'is_utf8_charset' ) ) { function is_utf8_charset( $c = null ) { return true; } }
	if ( ! function_exists( 'mbstring_binary_safe_encoding' ) ) { function mbstring_binary_safe_encoding( $reset = false ) {} }
	if ( ! function_exists( 'reset_mbstring_encoding' ) ) { function reset_mbstring_encoding() {} }
	if ( ! function_exists( 'seems_utf8' ) && function_exists( 'wp_is_valid_utf8' ) ) { function seems_utf8( $s ) { return wp_is_valid_utf8( $s ); } }
	if ( ! function_exists( 'get_locale' ) ) { function get_locale() { return 'fa_IR'; } }
	add_filter( 'sanitize_title', 'sanitize_title_with_dashes', 10, 3 );
	require $inc . 'class-mobo-core-category-sync.php';
	$cat = ( new ReflectionClass( 'Mobo_Core_Category_Sync' ) )->newInstanceWithoutConstructor();
	$slug = new ReflectionMethod( 'Mobo_Core_Category_Sync', 'slug_from_url' );
	$slug->setAccessible( true );
	$got = $slug->invoke( $cat, $enc );
	check( 'percent-encoded Persian URL gives its own slug, not "product-category": ' . $got, '%d9%85%d9%88%d8%a8%d8%a7%db%8c%d9%84' === $got );
	check( 'the same category as plain Persian gives the same slug', $got === $slug->invoke( $cat, 'https://src.ir/product-category/موبایل/' ) );
	check( 'ASCII URL unchanged', 'phones' === $slug->invoke( $cat, '/product-category/phones/' ) );
} elseif ( getenv( 'MOBO_TEST_WP_ROOT' ) ) {
	check( 'MOBO_TEST_WP_ROOT is set but holds no WordPress tree: ' . $root, false );
} else {
	echo "  skip - no WordPress tree at $root (set MOBO_TEST_WP_ROOT)\n";
}

echo "[ISSUE-7] future publish date\n";
check( 'a publishedAt 60 s or more ahead (WordPress would schedule it) is neither written nor recorded', 1 === preg_match( '/\$future = \(int\) \$timestamp > time\(\) \+ 50;[^
]*
		if \( \$future \) \{
[^
]*
			return;/', $src ) );

echo "[ISSUE-8] meta compare\n";
check( '12 equals "12"', $S::meta_values_equal( '12', 12 ) );
check( '"0012" differs from "12"', ! $S::meta_values_equal( '0012', '12' ) );
check( '"1e3" differs from "1000"', ! $S::meta_values_equal( '1e3', '1000' ) );
check( 'null equals ""', $S::meta_values_equal( null, '' ) );
check( 'arrays compare as before', $S::meta_values_equal( array( 'a' => 1 ), array( 'a' => '1' ) ) );
check( 'no loose scalar compare left in the meta helpers', false === strpos( $src, 'if ( $current == $value )' ) );

echo "[ISSUE-9] JSON meta is slashed\n";
$all = '';
foreach ( glob( $inc . '*.php' ) as $f ) { $all .= file_get_contents( $f ); }
check( 'no update_post_meta( …, wp_json_encode( … ) ) without wp_slash', 0 === preg_match( '/update_post_meta\([^;]*,\s*wp_json_encode\(/', $all ) );

echo "\n" . $GLOBALS['__pass'] . ' passed, ' . $GLOBALS['__fail'] . " failed\n";
exit( $GLOBALS['__fail'] > 0 ? 1 : 0 );
