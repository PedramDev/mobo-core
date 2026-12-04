<?php
/**
 * Standalone test (fix-products-list2-1122):
 *  1 the skipped count of a family reprice reaches the AJAX answer;
 *  2 stored variation add-ons whose decimal reading differs from the 10.33.67 absint() reading
 *    keep the absint semantics (no silent price change on a forced update) and are reported
 *    once; decimals entered in the variation UI after the update are applied as written;
 *  3 the Products-list filter fallback without Custom Storage matches the owner rule.
 *
 * Run: php tests-dev/products-list2-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MOBO_CORE_VERSION', '10.34.78' );
$GLOBALS['t_storage_ready'] = true;
$GLOBALS['t_reprice_result'] = array();
$GLOBALS['t_reports'] = array();
$GLOBALS['t_addon_rows'] = array();
$GLOBALS['t_meta']    = array();   // post meta: [id][key] => value
$GLOBALS['t_options'] = array();
$GLOBALS['t_posts']   = array();
$GLOBALS['t_fenced']  = true;
$GLOBALS['t_conns']   = array();
$GLOBALS['t_rows']    = array();   // mobo_products rows by woo_product_id
$GLOBALS['t_queries'] = array();
$GLOBALS['t_current_conn'] = 0;
$GLOBALS['t_effective_conn'] = 1;
$GLOBALS['t_ownership_ready'] = true;
$GLOBALS['t_legacy_identity'] = array(); // pre-fence Mobo identity by post id
$GLOBALS['t_entity_authoritative'] = false;

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
function wp_unslash( $v ) { return $v; }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); }
function esc_js( $v ) { return addslashes( (string) $v ); }
function selected( $a, $b ) { if ( (string) $a === (string) $b ) { echo ' selected="selected"'; } }
function disabled( $c ) { if ( $c ) { echo ' disabled="disabled"'; } }
function wp_parse_url( $url, $c = -1 ) { return parse_url( $url, $c ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function is_admin() { return true; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function get_post_meta( $id, $k = '', $s = false ) { $v = $GLOBALS['t_meta'][ $id ][ $k ] ?? ''; return $s ? $v : ( '' === $v ? array() : array( $v ) ); }
function update_post_meta( $id, $k, $v ) { $GLOBALS['t_meta'][ $id ][ $k ] = (string) $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['t_meta'][ $id ][ $k ] ); return true; }
function get_post_type( $id ) { return isset( $GLOBALS['t_posts'][ $id ] ) ? $GLOBALS['t_posts'][ $id ]->post_type : false; }
function wp_get_post_parent_id( $id ) { return 80 === (int) $id ? 70 : 0; }
function get_the_title( $id ) { return 'P' . $id; }
function current_user_can( $c, $id = 0 ) { return true; }
function wc_format_decimal( $n, $dp = false, $trim = false ) { $s = false === $dp ? (string) $n : number_format( (float) $n, (int) $dp, '.', '' ); if ( $trim && false !== strpos( $s, '.' ) ) { $s = rtrim( rtrim( $s, '0' ), '.' ); } return $s; }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function check_ajax_referer( $a, $b ) { return true; }
function wp_send_json_error( $data = null, $status = null ) { throw new T_Json( false, $data, $status ); }
function wp_send_json_success( $data = null ) { throw new T_Json( true, $data, 200 ); }
class T_Json extends Exception { public $ok; public $data; public $status; public function __construct( $ok, $data, $status ) { parent::__construct( 'json' ); $this->ok = $ok; $this->data = $data; $this->status = $status; } }
class WP_Error { private $m; public function __construct( $c = '', $m = '' ) { $this->m = $m; } public function get_error_message() { return $this->m; } }
class WP_Post { public $ID; public $post_type; public $post_status = 'publish'; public function __construct( $id, $type = 'product' ) { $this->ID = $id; $this->post_type = $type; } }
class WP_Query { public $posts = array(); private $vars; public function __construct( $vars = array() ) { $this->vars = $vars; } public function is_main_query() { return true; } public function get( $k ) { return $this->vars[ $k ] ?? ''; } }

class T_Wpdb {
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $last_error = '';
	public function prepare( $q, ...$a ) { if ( 1 === count( $a ) && is_array( $a[0] ) ) { $a = $a[0]; } foreach ( $a as $v ) { $q = preg_replace( '/%[dsf]/', is_int( $v ) ? (string) $v : "'" . addslashes( (string) $v ) . "'", $q, 1 ); } return $q; }
	public function get_results( $q, $o = null ) {
		$GLOBALS['t_queries'][] = $q;
		if ( false !== strpos( $q, "meta_key = 'mobo_additional_price' AND meta_value <> '' AND meta_value NOT REGEXP" ) ) {
			$after = preg_match( '/> (\d+) ORDER BY/', $q, $m1 ) ? (int) $m1[1] : 0;
			$limit = preg_match( '/LIMIT (\d+)/', $q, $m2 ) ? (int) $m2[1] : 1000;
			return array_slice( array_values( array_filter( $GLOBALS['t_addon_rows'], static function ( $r ) use ( $after ) { return (int) $r['object_id'] > $after; } ) ), 0, $limit );
		}
		if ( preg_match( '/FROM wp_mobo_products WHERE woo_product_id IN \(([0-9,]+)\)/', $q, $m ) ) {
			$out = array();
			foreach ( explode( ',', $m[1] ) as $id ) { if ( isset( $GLOBALS['t_rows'][ (int) $id ] ) ) { $out[] = $GLOBALS['t_rows'][ (int) $id ]; } }
			return $out;
		}
		return array();
	}
	public function get_row( $q, $o = null ) {
		$GLOBALS['t_queries'][] = $q;
		if ( preg_match( '/FROM wp_mobo_products WHERE woo_product_id=([0-9]+)/', $q, $m ) ) { return $GLOBALS['t_rows'][ (int) $m[1] ] ?? null; }
		return null;
	}
	public function get_col( $q ) { $GLOBALS['t_queries'][] = $q; return array(); }
	public function get_var( $q ) { $GLOBALS['t_queries'][] = $q; return '0'; }
}
$GLOBALS['wpdb'] = new T_Wpdb();

class Mobo_Core_Storage_Identity_Meta_Retirement { public static function is_fenced() { return $GLOBALS['t_fenced']; } }
class Mobo_Core_Storage_Schema { public static function is_ready() { return $GLOBALS['t_storage_ready']; } public static function table_name( $t ) { return 'wp_mobo_' . $t; } }
class Mobo_Core_Storage_Row_Cache {
	public static $d = array();
	public static function get( $b, $k, &$hit = false ) { $hit = isset( self::$d[ $b ] ) && array_key_exists( $k, self::$d[ $b ] ); return $hit ? self::$d[ $b ][ $k ] : null; }
	public static function set( $b, $k, $v, $o = 0 ) { self::$d[ $b ][ $k ] = $v; }
	public static function register_table( $b, $t ) {}
}
class Mobo_Core_Storage_Entity_Meta_Retirement {
	public static function is_authoritative() { return $GLOBALS['t_entity_authoritative']; }
	public static function is_managed_key( $k ) { return 0 === strpos( $k, 'mobo_' ) || 0 === strpos( $k, '_mobo_' ); }
	public static function table_name() { return 'wp_mobo_entity_meta'; }
}
class Mobo_Core_Connection_Repository {
	const DEFAULT_NAME = 'Default Connection';
	public static function table_exists() { return true; }
	public static function list_all() { $GLOBALS['t_queries'][] = 'list_all'; return array_values( $GLOBALS['t_conns'] ); }
	public static function get_by_id( $id ) { $GLOBALS['t_queries'][] = 'get_by_id'; return $GLOBALS['t_conns'][ $id ] ?? null; }
	public static function is_provisioned( $row ) { return is_array( $row ) && '' !== (string) ( $row['source_key'] ?? '' ); }
	public static function multi_connection_runtime_ready() { return true; }
	public static function connection_ownership_ready() { return $GLOBALS['t_ownership_ready']; }
}
class Mobo_Core_Connection_Context {
	public static function run( $id, $fn ) { $prev = $GLOBALS['t_current_conn']; $GLOBALS['t_current_conn'] = $id; try { return $fn(); } finally { $GLOBALS['t_current_conn'] = $prev; } }
	public static function get_effective_connection_id() { return $GLOBALS['t_current_conn'] > 0 ? $GLOBALS['t_current_conn'] : $GLOBALS['t_effective_conn']; }
	public static function get_current_connection_id() { return $GLOBALS['t_current_conn']; }
	public static function set_current_connection_id( $id ) { $GLOBALS['t_current_conn'] = $id; }
}
class Mobo_Core_Product_Identity_Policy {
	public static function is_mobo_object_id( $id ) { return $GLOBALS['t_fenced'] ? isset( $GLOBALS['t_rows'][ $id ] ) : ! empty( $GLOBALS['t_legacy_identity'][ $id ] ); }
	public static function identity_meta_keys() { return array( 'product_guid', 'portal_product_id' ); }
	public static function numeric_identity_meta_keys() { return array( 'portal_product_id' ); }
}
class Mobo_Core_Product_Exclusions { public static function is_local_product_excluded( $id, $r = true ) { return 33 === (int) $id; } }
function maybe_serialize( $v ) { return is_array( $v ) || is_object( $v ) ? serialize( $v ) : $v; }
function add_post_meta( $id, $k, $v, $u = false ) { $GLOBALS['t_meta'][ $id ][ $k ] = (string) $v; return true; }
function wp_next_scheduled( $h, $a = array() ) { return false; }
function wp_schedule_single_event( $t, $h, $a = array(), $e = false ) { return true; }
function wp_generate_uuid4() { return 'uuid-' . mt_rand(); }
class Mobo_Core_Product_Concurrency { public static function acquire_product_lock( $g, $w = 0, $t = 180 ) { return 'lock'; } public static function release_product_lock( $l ) { return true; } }
class Mobo_Core_Reprice_Queue { public function reprice_product_family_locked( $id ) { return $GLOBALS['t_reprice_result']; } public function reprice_object_now( $id ) { return array( 'updated' => true ); } }
class Mobo_Core_Problem_Report { public static function record( $code, $a = array() ) { $GLOBALS['t_reports'][ $code ] = $a; return 'id'; } public static function resolve( $c, $k ) { return 1; } }
class Mobo_Core_Migration { public static function normal_runtime_ready( &$r = null ) { return true; } }
function delete_option( $k ) { unset( $GLOBALS['t_options'][ $k ] ); return true; }
function wp_verify_nonce( $n, $a ) { return true; }
function wp_doing_ajax() { return false; }
function clean_post_cache( $id ) {}
function woocommerce_wp_text_input( $f ) { echo '<input name="' . $f['name'] . '" value="' . $f['value'] . '" step="' . $f['custom_attributes']['step'] . '"><span>' . esc_html( $f['description'] ) . '</span>'; }
class Mobo_Core_Settings { public static function get( $k, $d = '' ) { return 'mobo_price_type' === $k ? ( 2 === $GLOBALS['t_current_conn'] ? 'static-percentage' : 'static-price' ) : ( 'global_additional_percentage' === $k ? '25' : $d ); } }

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-product-state-repository.php';
require $inc . 'class-mobo-core-product-pricing-policy.php';
require $inc . 'class-mobo-core-pricing-legacy-semantics.php';
require $inc . 'class-mobo-core-admin.php';
require $inc . 'class-mobo-core-variation-fields.php';
require_once $inc . 'class-mobo-core-source-brand.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
function admin() { return ( new ReflectionClass( 'Mobo_Core_Admin' ) )->newInstanceWithoutConstructor(); }
function call( $obj, $method, ...$args ) { $m = new ReflectionMethod( $obj, $method ); $m->setAccessible( true ); return $m->invokeArgs( $obj, $args ); }
function row( $woo, $conn, $guid ) { return array( 'id' => $woo, 'woo_product_id' => $woo, 'connection_id' => $conn, 'product_guid' => $guid, 'portal_product_id' => 0, 'simple_variant_guid' => '', 'simple_portal_variant_id' => 0 ); }

$GLOBALS['t_conns'] = array(
	1 => array( 'id' => 1, 'display_name' => 'Default Connection', 'source_key' => 'mobomobo', 'source_site_url' => 'https://www.Shop-One.example/', 'is_enabled' => 1 ),
	2 => array( 'id' => 2, 'display_name' => 'فروشگاه <b>دوم</b>', 'source_key' => 'second', 'source_site_url' => 'https://second.example/', 'is_enabled' => 1 ),
	3 => array( 'id' => 3, 'display_name' => '', 'source_key' => '', 'source_site_url' => '', 'is_enabled' => 0 ),
);

echo "1 skipped members reach the AJAX answer\n";
$GLOBALS['t_rows'][11] = row( 11, 2, 'g11' );
$GLOBALS['t_posts'][11] = new WP_Post( 11 );
$GLOBALS['t_meta'][11] = array( 'product_guid' => 'g11' );
$GLOBALS['t_reprice_result'] = array( 'success' => true, 'status' => 'applied', 'processed' => 1, 'updated' => 1, 'skipped' => 2 );
$_POST = array( 'product_id' => '11', 'mode' => 'custom', 'value' => '10', 'nonce' => 'x' );
$r = Mobo_Core_Connection_Context::run( 2, static function () { return Mobo_Core_Product_Pricing_Policy::request( 11, 'custom', '9' ); } );
check( 2 === ( $r['skipped'] ?? null ) && 1 === $r['processed'], 'apply_pending_request passes the skipped count through (it was dropped)' );
try { admin()->handle_ajax_save_product_pricing_override(); $json = null; } catch ( T_Json $e ) { $json = $e; }
check( $json instanceof T_Json && $json->ok && false !== strpos( $json->data['message'], 'روی 1 مورد' ) && false !== strpos( $json->data['message'], '2 مورد' ), 'the admin sees "applied to 1" and "2 left untouched": ' . ( $json ? $json->data['message'] : '' ) );

echo "2 legacy add-on values keep the 10.33.67 reading\n";
$R = function ( $raw, $marker = '' ) { return Mobo_Core_Product_Pricing_Policy::additional_price_reading( $raw, $marker ); };
check( 5.0 === $R( '5' )['value'] && ! $R( '5' )['legacy'] && 1500.0 === $R( '1500.0' )['value'] && ! $R( '1500.0' )['legacy'], 'integers (and "1500.0") read the same both ways' );
check( null === $R( '0.5' )['value'] && $R( '0.5' )['legacy'], '"0.5" stored before: no add-on, as 10.33.67 (not a 0.5 add-on replacing the markup)' );
check( 5.0 === $R( '-5' )['value'] && $R( '-5' )['legacy'], '"-5": add-on 5, as absint() read it (not a fallback to the parent/global rule)' );
check( 1.0 === $R( '1,500' )['value'] && $R( '1,500' )['legacy'], '"1,500": add-on 1, as absint() read it' );
check( 1500.0 === $R( '1500.5' )['value'] && $R( '1500.5' )['legacy'], '"1500.5" stored before: 1500' );
check( null === $R( 'abc' )['value'] && ! $R( 'abc' )['legacy'] && null === $R( '' )['value'], 'text / empty: no add-on either way' );
check( 0.5 === $R( '0.5', '0.5' )['value'] && $R( '0.5', '0.5' )['asWritten'] && 1500.5 === $R( '1500.5', '1500.5' )['value'], 'a decimal written by the variation UI after the update is applied as written' );
check( null === $R( '0.5', '0.7' )['value'] && $R( '0.5', '0.7' )['legacy'], 'a value changed by something else since (marker mismatch) keeps the legacy reading' );
$GLOBALS['t_rows'][70] = row( 70, 1, 'g70' );
$GLOBALS['t_meta'][70] = array( 'mobo_additional_price' => '0.5', '_mobo_pricing_override_enabled' => '1', '_mobo_pricing_override_type' => 'percentage', '_mobo_pricing_override_value' => '10' );
check( null === Mobo_Core_Product_Pricing_Policy::object_additional_price( 70 ) && 'product-percentage-override' === Mobo_Core_Product_Pricing_Policy::effective_policy_type( 70 ), 'legacy "0.5": the percentage override applies, as before the update' );
$GLOBALS['t_meta'][70]['mobo_additional_price_as_written'] = '0.5';
check( 0.5 === Mobo_Core_Product_Pricing_Policy::object_additional_price( 70 ) && 'object-additional-price' === Mobo_Core_Product_Pricing_Policy::effective_policy_type( 70 ), '"0.5" entered in the UI: a 0.5 add-on' );
$src_calc = (string) file_get_contents( $inc . 'class-mobo-core-price-calculator.php' );
check( false !== strpos( $src_calc, 'return Mobo_Core_Product_Pricing_Policy::object_additional_price( $object_id );' ), 'the calculator uses the same reading' );

echo "2b the variation UI accepts decimals and marks them\n";
$N = function ( $v ) { return Mobo_Core_Variation_Fields::normalize_additional_price( $v ); };
check( '1500.5' === $N( '1500.50' ) && '0.5' === $N( '.5' ) && '7' === $N( '7.0' ) && '12' === $N( '012' ) && '0.0001' === $N( '0.0001' ), 'decimals accepted and normalized (trailing / leading zeros)' );
check( null === $N( '-5' ) && null === $N( '1,500' ) && null === $N( '1.23456' ) && null === $N( '0' ) && null === $N( '0.00' ) && null === $N( 'abc' ) && null === $N( '1e3' ), 'sign, separators, >4 decimals, zero and text refused' );
$vf = new Mobo_Core_Variation_Fields();
$cache = new ReflectionProperty( $vf, 'context_cache' );
$cache->setAccessible( true );
$cache->setValue( $vf, array( 80 => array( 'available' => true, 'isMobo' => true, 'parentId' => 70, 'excluded' => false, 'mutationReady' => true, 'connectionLabel' => '' ) ) );
$GLOBALS['t_posts'][80] = new WP_Post( 80, 'product_variation' );
$GLOBALS['t_meta'][80] = array();
$_POST = array( 'woocommerce_meta_nonce' => 'n', 'mobo_additional_price' => array( 0 => '1500.50' ) );
$vf->save_additional_price_field( 80, 0 );
check( '1500.5' === get_post_meta( 80, 'mobo_additional_price', true ) && '1500.5' === get_post_meta( 80, 'mobo_additional_price_as_written', true ) && 1500.5 === Mobo_Core_Product_Pricing_Policy::object_additional_price( 80 ), 'saving 1500.50 stores 1500.5 with its marker; it is applied as written' );
$_POST['mobo_additional_price'][0] = '';
$vf->save_additional_price_field( 80, 0 );
check( '' === get_post_meta( 80, 'mobo_additional_price', true ) && '' === get_post_meta( 80, 'mobo_additional_price_as_written', true ), 'clearing removes the value and its marker' );
$GLOBALS['t_meta'][80] = array( 'mobo_additional_price' => '0.5' ); /* stored before the update */
ob_start();
$vf->render_additional_price_field( 0, array(), $GLOBALS['t_posts'][80] );
$field = ob_get_clean();
check( false !== strpos( $field, 'value=""' ) && false !== strpos( $field, 'مانند نسخه‌ی قبل بدون سود اختصاصی' ), 'a legacy "0.5" is shown as applied (empty) with a note, so an unrelated variation save keeps its price' );
$GLOBALS['t_meta'][80] = array( 'mobo_additional_price' => '-5' );
ob_start();
$vf->render_additional_price_field( 0, array(), $GLOBALS['t_posts'][80] );
$field = ob_get_clean();
check( false !== strpos( $field, 'value="5"' ) && false !== strpos( $field, 'step="any"' ), 'a legacy "-5" is shown as 5 (its applied value); the field takes decimals' );

echo "2c one-time report of the legacy values\n";
$GLOBALS['t_options']['mobo_core_db_version'] = MOBO_CORE_VERSION;
$GLOBALS['t_addon_rows'] = array( array( 'object_id' => 81, 'meta_value' => '0.5' ), array( 'object_id' => 82, 'meta_value' => '-5' ), array( 'object_id' => 83, 'meta_value' => '1500.5' ), array( 'object_id' => 84, 'meta_value' => '1500.0' ) );
$GLOBALS['t_meta'][83] = array( 'mobo_additional_price_as_written' => '1500.5' ); /* entered in the UI */
$GLOBALS['t_reports'] = array();
$res = Mobo_Core_Pricing_Legacy_Semantics::maybe_report_legacy_add_ons();
$rep = $GLOBALS['t_reports']['legacy_additional_price_value'] ?? null;
check( 'reported' === $res['status'] && 2 === $res['count'] && is_array( $rep ) && array( 81, 82 ) === array_column( $rep['data']['items'], 'id' ), 'the report lists the values that keep the legacy reading (not UI-entered, not "1500.0")' );
check( false !== strpos( $rep['detail'], '#81: «0.5» → بدون سود اختصاصی' ) && false !== strpos( $rep['detail'], '#82: «-5» → 5' ), '... each with what is applied' );
$GLOBALS['t_reports'] = array();
check( 'done' === Mobo_Core_Pricing_Legacy_Semantics::maybe_report_legacy_add_ons()['status'] && array() === $GLOBALS['t_reports'], 'it runs once' );
delete_option( 'mobo_core_legacy_addon_report_v1' );
$GLOBALS['t_options']['mobo_core_db_version'] = 'older';
check( 'not-ready' === Mobo_Core_Pricing_Legacy_Semantics::maybe_report_legacy_add_ons()['status'], 'never while the upgrade migration is still running' );
$GLOBALS['t_entity_authoritative'] = true;
$GLOBALS['t_options']['mobo_core_db_version'] = MOBO_CORE_VERSION;
$GLOBALS['t_queries'] = array();
Mobo_Core_Pricing_Legacy_Semantics::maybe_report_legacy_add_ons();
check( false !== strpos( implode( "\n", array_filter( $GLOBALS['t_queries'], 'is_string' ) ), "FROM wp_mobo_entity_meta WHERE meta_key = 'mobo_additional_price'" ), 'after the entity-meta fence it scans Custom Storage' );
$GLOBALS['t_entity_authoritative'] = false;
/* Paged until complete (no longer stops at the first 1000 rows). */
delete_option( 'mobo_core_legacy_addon_report_v1' ); delete_option( 'mobo_core_legacy_addon_report_v1_progress' );
$GLOBALS['t_addon_rows'] = array( array( 'object_id' => 91, 'meta_value' => '0.5' ), array( 'object_id' => 92, 'meta_value' => '1.0' ), array( 'object_id' => 93, 'meta_value' => '-5' ), array( 'object_id' => 94, 'meta_value' => '2.5' ), array( 'object_id' => 95, 'meta_value' => '7.5' ) );
$GLOBALS['t_reports'] = array();
$r1 = Mobo_Core_Pricing_Legacy_Semantics::maybe_report_legacy_add_ons( 2 );
$r2 = Mobo_Core_Pricing_Legacy_Semantics::maybe_report_legacy_add_ons( 2 );
check( 'partial' === $r1['status'] && 'partial' === $r2['status'] && array() === $GLOBALS['t_reports'] && false === get_option( 'mobo_core_legacy_addon_report_v1', false ), 'paged (2 rows per call): partial, partial - nothing reported or marked done yet' );
$r3 = Mobo_Core_Pricing_Legacy_Semantics::maybe_report_legacy_add_ons( 2 );
$rep = $GLOBALS['t_reports']['legacy_additional_price_value'] ?? null;
check( 'reported' === $r3['status'] && 4 === $r3['count'] && is_array( $rep ) && array( 91, 93, 94, 95 ) === array_column( $rep['data']['items'], 'id' ), 'the last page reports ALL legacy values across the pages (count 4) and marks done' );

echo "3 filter fallback without Custom Storage\n";
$GLOBALS['t_storage_ready'] = false;
$GLOBALS['t_ownership_ready'] = true;
$pred = call( admin(), 'product_list_owner_predicate_sql', 1 );
$pred2 = call( admin(), 'product_list_owner_predicate_sql', 2 );
check( '1=1' === $pred && '1=0' === $pred2, 'no Custom Storage: the fallback Connection owns every Mobo product, like the badge and the pricing owner (ownership readiness not consulted)' );
$GLOBALS['t_storage_ready'] = true;

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
