<?php
/**
 * Standalone test (fix-products-list-1122): WooCommerce admin Products list.
 *  1 filter: «همه محصولات», «همه اتصال‌ها», one «اتصال: <name>» per Connection, «غیر موبویی»;
 *    a Connection filter restricts by the durable owner (Custom Storage after the fence; the
 *    pricing owner rule before it); unknown ids are ignored; names fall back to the host;
 *  2 state badge: the owning Connection's name, owner rows batch-loaded once per page;
 *  3 price row action review fixes: owner from the durable row (pre-fence), AJAX failures
 *    reported, pending error / exhausted state shown, decimals as written, precedence label
 *    and modal text follow the legacy flag, fence-aware precedence bookkeeping, per-Connection
 *    sweeper throttle + cursor, family reprice skips members without a Source price.
 *
 * Run: php tests-dev/products-list-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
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
function wp_get_post_parent_id( $id ) { return 0; }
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
class Mobo_Core_Storage_Schema { public static function is_ready() { return true; } public static function table_name( $t ) { return 'wp_mobo_' . $t; } }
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
class Mobo_Core_Reprice_Queue { public function reprice_product_family_locked( $id ) { return new WP_Error( 'x', 'Stored Mobo source price is invalid for object 99.' ); } }
class Mobo_Core_Settings { public static function get( $k, $d = '' ) { return 'mobo_price_type' === $k ? ( 2 === $GLOBALS['t_current_conn'] ? 'static-percentage' : 'static-price' ) : ( 'global_additional_percentage' === $k ? '25' : $d ); } }

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-product-state-repository.php';
require $inc . 'class-mobo-core-product-pricing-policy.php';
require $inc . 'class-mobo-core-pricing-legacy-semantics.php';
require $inc . 'class-mobo-core-admin.php';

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

echo "1 filter options and values\n";
$a = admin();
ob_start();
$a->render_mobo_product_source_filter( 'product', 'top' );
$html = ob_get_clean();
preg_match_all( '/<option value="([^"]*)"[^>]*>([^<]*(?:<[^o][^<]*)*)<\/option>/u', $html, $m );
$options = array_combine( $m[1], array_map( 'trim', $m[2] ) );
check( array( '', 'mobo', 'connection_1', 'connection_2', 'connection_3', 'non_mobo' ) === array_keys( $options ), 'options: all products, all Connections, one per Connection, non-Mobo' );
check( 'اتصال: shop-one.example' === $options['connection_1'], 'the legacy placeholder name falls back to the Source host (www stripped)' );
check( 'اتصال: فروشگاه دوم' === $options['connection_2'] && false === strpos( $html, '<b>' ), 'the display name is used, sanitized and escaped' );
check( 'اتصال: اتصال #3 (غیرفعال)' === $options['connection_3'], 'no name / host / source: "اتصال #id", disabled marked' );
$_GET['mobo_core_product_source'] = 'connection_2';
check( 'connection_2' === call( admin(), 'get_product_source_filter_value' ), 'a known Connection filter is accepted' );
$_GET['mobo_core_product_source'] = 'connection_99';
check( '' === call( admin(), 'get_product_source_filter_value' ), 'an unknown Connection id is ignored (unfiltered list)' );

echo "1b WHERE: owner-scoped\n";
$q = new WP_Query( array( 'post_type' => 'product' ) );
$_GET['mobo_core_product_source'] = 'connection_2';
$w = admin()->filter_product_list_where( ' AND 1=1', $q );
check( false !== strpos( $w, 'wp_mobo_products AS mobo_identity_custom' ) && false !== strpos( $w, 'mobo_identity_custom.connection_id = 2' ) && false !== strpos( $w, "mobo_identity_custom.product_guid <> ''" ) && false === strpos( $w, 'wp_postmeta' ), 'after the fence: the Custom-Storage owner row of that Connection, never postmeta' );
$_GET['mobo_core_product_source'] = 'mobo';
$w = admin()->filter_product_list_where( ' AND 1=1', $q );
check( false === strpos( $w, 'connection_id' ) && false !== strpos( $w, ' AND EXISTS (SELECT 1 FROM wp_mobo_products' ), '"all Connections" keeps the previous Mobo filter' );
$GLOBALS['t_fenced'] = false;
$_GET['mobo_core_product_source'] = 'connection_2';
$w = admin()->filter_product_list_where( ' AND 1=1', $q );
check( false !== strpos( $w, 'mobo_identity_pm' ) && false !== strpos( $w, 'mobo_owner.connection_id = 2' ) && false === strpos( $w, 'mobo_owner_any' ), 'before the fence: identity (postmeta) AND the durable owner row; no fallback for a non-default Connection' );
$GLOBALS['t_ownership_ready'] = false;
$_GET['mobo_core_product_source'] = 'connection_1';
$w = admin()->filter_product_list_where( ' AND 1=1', $q );
check( false !== strpos( $w, 'mobo_owner.connection_id = 1' ) && false !== strpos( $w, 'NOT EXISTS (SELECT 1 FROM wp_mobo_products AS mobo_owner_any' ), 'ownership unpublished: the fallback Connection also gets Mobo products without an owner row (same rule as the pricing owner)' );
$GLOBALS['t_ownership_ready'] = true;
$GLOBALS['t_fenced'] = true;
unset( $_GET['mobo_core_product_source'] );

echo "2 badges: Connection name, batch-loaded once\n";
$GLOBALS['t_rows'] = array( 10 => row( 10, 1, 'g10' ), 11 => row( 11, 2, 'g11' ), 12 => row( 12, 9, 'g12' ) );
foreach ( array( 10, 11, 12, 13 ) as $id ) { $GLOBALS['t_posts'][ $id ] = new WP_Post( $id ); }
$GLOBALS['wp_query'] = new WP_Query( array( 'post_type' => 'product' ) );
$GLOBALS['wp_query']->posts = array( $GLOBALS['t_posts'][10], $GLOBALS['t_posts'][11], $GLOBALS['t_posts'][12], $GLOBALS['t_posts'][13] );
$GLOBALS['t_queries'] = array();
Mobo_Core_Storage_Row_Cache::$d = array();
$a = admin();
$states = array();
foreach ( array( 10, 11, 12, 13 ) as $id ) { $states[ $id ] = $a->add_mobo_product_post_state( array(), $GLOBALS['t_posts'][ $id ] ); }
$owner_queries = array_filter( $GLOBALS['t_queries'], function ( $q ) { return is_string( $q ) && false !== strpos( $q, 'wp_mobo_products' ); } );
$conn_queries  = array_filter( $GLOBALS['t_queries'], function ( $q ) { return in_array( $q, array( 'list_all', 'get_by_id' ), true ); } );
check( 1 === count( $owner_queries ) && false !== strpos( reset( $owner_queries ), 'IN (10,11,12,13)' ), 'one owner query for the whole page (no per-row queries): ' . count( $owner_queries ) );
check( 1 === count( $conn_queries ), 'one Connection query for every owner on the page' );
check( false !== strpos( $states[10]['mobo_core_product'], 'shop-one.example' ) && false !== strpos( $states[10]['mobo_core_product'], 'title="محصول متصل به منبع — اتصال مالک: shop-one.example"' ), 'single-Connection-style product: its Connection name with the tooltip kept (placeholder name: «منبع» brand fallback)' );
check( false !== strpos( $states[11]['mobo_core_product'], 'فروشگاه دوم' ) && false === strpos( $states[11]['mobo_core_product'], '<b>' ), 'Connection 2 product: its own name, escaped' );
check( false !== strpos( $states[12]['mobo_core_product'], '> منبع</span>' ) && isset( $states[12]['mobo_core_connection_unavailable'] ), 'unknown owner Connection: «منبع» plus «اتصال آماده نیست»' );
check( array() === $states[13], 'a non-Mobo product gets no badge' );
$GLOBALS['t_rows'][33] = row( 33, 2, 'g33' );
$GLOBALS['t_posts'][33] = new WP_Post( 33 );
$s33 = admin()->add_mobo_product_post_state( array(), $GLOBALS['t_posts'][33] );
check( isset( $s33['mobo_core_excluded'] ) && false !== strpos( $s33['mobo_core_product'], 'فروشگاه دوم' ), '«مستثنا از همگام‌سازی» stays next to the name' );

echo "3 price row action review\n";
/* Pre-fence: the owner comes from the durable owner row, not the admin's current Connection. */
$GLOBALS['t_fenced'] = false;
$GLOBALS['t_legacy_identity'] = array( 11 => true );
$ctx = call( admin(), 'product_list_product_context', 11 );
check( 2 === $ctx['ownerId'] && 'فروشگاه دوم' === $ctx['connectionLabel'], 'before the fence a product of Connection 2 is owned by 2 (was the admin default 1, so its request failed the owner check)' );
check( 2 === Mobo_Core_Product_Pricing_Policy::owner_connection_id( 11 ), '... the same owner the pricing request resolves' );
$GLOBALS['t_fenced'] = true;

/* AJAX: a failed apply is not reported as applied/queued. */
$GLOBALS['t_meta'][11] = array( 'product_guid' => 'g11' );
$_POST = array( 'product_id' => '11', 'mode' => 'custom', 'value' => '12.5', 'nonce' => 'x' );
try {
	admin()->handle_ajax_save_product_pricing_override();
	$json = null;
} catch ( T_Json $e ) {
	$json = $e;
}
check( $json instanceof T_Json && false === $json->ok && 409 === $json->status && false !== strpos( $json->data['message'], 'دوباره خودکار تلاش می‌شود' ) && false !== strpos( $json->data['message'], 'قیمت منبع ذخیره‌شده برای مورد 99' ) && false !== strpos( $json->data['technical'], 'source price is invalid' ), 'a failed reprice answers an error with the reason and the retry (it said "queued" / "applied to 0")' );
$src_admin = (string) file_get_contents( $inc . 'class-mobo-core-admin.php' );
check( false !== strpos( $src_admin, "if ( empty( \$result['success'] ) ) {" ), 'the handler branches on the apply result' );

/* Pending error and exhausted requests are visible. */
$GLOBALS['t_meta'][11] = array( '_mobo_pricing_override_pending' => '{"token":"t","mode":"custom","value":"5","connectionId":2}', '_mobo_pricing_override_pending_error' => 'Stored Mobo source price is missing for object 99.', '_mobo_pricing_override_attempts' => '2' );
$st = Mobo_Core_Product_Pricing_Policy::get_parent_state( 11 );
check( true === $st['pending'] && false !== strpos( $st['pendingError'], 'source price is missing' ) && '' === $st['error'], 'a pending request carries its last apply error' );
$GLOBALS['t_meta'][11]['_mobo_pricing_override_attempts'] = '8';
$st = Mobo_Core_Product_Pricing_Policy::get_parent_state( 11 );
check( false === $st['pending'] && false !== strpos( $st['error'], 'source price is missing' ), 'an exhausted request is an error, no longer "pending" forever' );
$GLOBALS['t_posts'][11] = new WP_Post( 11 );
$s11 = admin()->add_mobo_product_post_state( array(), $GLOBALS['t_posts'][11] );
check( isset( $s11['mobo_core_pricing_error'] ) && ! isset( $s11['mobo_core_pricing_pending'] ), '... and the list shows «خطای سیاست قیمت» instead of «در صف»' );
$GLOBALS['t_meta'][11] = array();

/* Decimals as written; precedence label follows the legacy flag. */
check( 0.5 === Mobo_Core_Product_Pricing_Policy::positive_amount( '0.5' ) && 1500.5 === Mobo_Core_Product_Pricing_Policy::positive_amount( '1500.5' ) && null === Mobo_Core_Product_Pricing_Policy::positive_amount( '0' ) && null === Mobo_Core_Product_Pricing_Policy::positive_amount( 'x' ), 'a fixed add-on is read as written (0.5 and 1500.5 kept)' );
/* Entered in the variation UI (marker): a legacy stored "0.5" keeps the absint reading (products-list2). */
$GLOBALS['t_meta'][40] = array( 'mobo_additional_price' => '0.5', 'mobo_additional_price_as_written' => '0.5' );
$GLOBALS['t_rows'][40] = row( 40, 1, 'g40' );
check( 'object-additional-price' === Mobo_Core_Product_Pricing_Policy::effective_policy_type( 40 ), 'a 0.5 add-on entered in the UI counts as an add-on' );
$GLOBALS['t_meta'][40] += array( '_mobo_pricing_override_enabled' => '1', '_mobo_pricing_override_type' => 'percentage', '_mobo_pricing_override_value' => '12.5' );
check( 'object-additional-price' === Mobo_Core_Product_Pricing_Policy::effective_policy_type( 40 ), 'new precedence: the add-on wins over the percentage' );
$GLOBALS['t_options']['mobo_core_pricing_legacy_semantics_v1'] = array( 'from' => '10.33.67', 'markupPrecedence' => true );
Mobo_Core_Pricing_Legacy_Semantics::reset_cache();
check( Mobo_Core_Pricing_Legacy_Semantics::legacy_markup_precedence() && 'product-percentage-override' === Mobo_Core_Product_Pricing_Policy::effective_policy_type( 40 ), 'legacy precedence: the percentage wins, as in the calculator (no label flip-flop)' );
$src_calc = (string) file_get_contents( $inc . 'class-mobo-core-price-calculator.php' );
check( false !== strpos( $src_calc, 'Mobo_Core_Product_Pricing_Policy::object_additional_price( $object_id )' ), 'the calculator reads the add-on with the same rule' );
ob_start();
$GLOBALS['_GET']['post_type'] = 'product';
function wp_create_nonce( $a ) { return 'n'; }
admin()->render_product_pricing_override_modal();
$modal = ob_get_clean();
check( false !== strpos( $modal, 'سود ثابت واریانت‌ها هم نادیده گرفته می‌شود' ) && false === strpos( $modal, 'به‌جز واریانت‌هایی' ), 'modal text under the legacy precedence says the percentage also covers add-on variations' );
$GLOBALS['t_options']['mobo_core_pricing_legacy_semantics_v1'] = array();
Mobo_Core_Pricing_Legacy_Semantics::reset_cache();
ob_start();
admin()->render_product_pricing_override_modal();
$modal = ob_get_clean();
check( false !== strpos( $modal, 'به‌جز واریانت‌هایی که سود اختصاصی خودشان را دارند' ), '... and under the new precedence it excludes them' );
$norm = new ReflectionMethod( 'Mobo_Core_Product_Pricing_Policy', 'normalize_percentage' );
$norm->setAccessible( true );
check( '12.5' === $norm->invoke( null, '12.5' ) && '7' === $norm->invoke( null, '7.0000' ), 'custom percentage stored without trailing zeros (badge showed +12.5000%)' );

/* Legacy precedence bookkeeping after the entity-meta fence. */
$GLOBALS['t_entity_authoritative'] = true;
$GLOBALS['t_queries'] = array();
Mobo_Core_Pricing_Legacy_Semantics::precedence_affected_products( 5 );
$sql = implode( "\n", array_filter( $GLOBALS['t_queries'], 'is_string' ) );
check( false !== strpos( $sql, 'FROM wp_mobo_entity_meta add_on' ) && false !== strpos( $sql, 'INNER JOIN wp_mobo_entity_meta ov ON ov.woo_object_id' ) && false === strpos( $sql, 'wp_postmeta' ), 'after the fence the affected-products query reads Custom Storage (wp_postmeta returned 0 and cleared the flag)' );
$GLOBALS['t_entity_authoritative'] = false;
$GLOBALS['t_queries'] = array();
Mobo_Core_Pricing_Legacy_Semantics::precedence_affected_products( 5 );
check( false !== strpos( implode( "\n", array_filter( $GLOBALS['t_queries'], 'is_string' ) ), 'FROM wp_postmeta add_on' ), 'before the fence it reads wp_postmeta as before' );
$GLOBALS['t_options']['mobo_core_pricing_legacy_semantics_v1'] = array( 'from' => '10.33.67', 'markupPrecedence' => true, 'dirty' => 0 );
Mobo_Core_Pricing_Legacy_Semantics::reset_cache();
$GLOBALS['t_meta'][41] = array();
$GLOBALS['t_posts'][41] = new WP_Post( 41 );
$wa = new ReflectionMethod( 'Mobo_Core_Product_Pricing_Policy', 'write_active_state' );
$wa->setAccessible( true );
$wa->invoke( null, 41, 'custom', '10' );
check( 1 === $GLOBALS['t_options']['mobo_core_pricing_legacy_semantics_v1']['dirty'], 'saving an override marks the precedence state dirty itself (the fence fires no post-meta hook)' );
$src_vf = (string) file_get_contents( $inc . 'class-mobo-core-variation-fields.php' );
check( 2 === substr_count( $src_vf, 'Mobo_Core_Pricing_Legacy_Semantics::note_precedence_input_changed()' ), 'the variation add-on save and delete do too' );

/* Sweeper: per-Connection throttle and cursor. */
$GLOBALS['t_options'] = array();
$GLOBALS['t_current_conn'] = 1;
Mobo_Core_Product_Pricing_Policy::sweep_stuck_requests( 20 );
$GLOBALS['t_current_conn'] = 2;
$r2 = Mobo_Core_Product_Pricing_Policy::sweep_stuck_requests( 20 );
$GLOBALS['t_current_conn'] = 0;
check( 'ok' === $r2['status'] && isset( $GLOBALS['t_options']['mobo_core_pricing_override_last_sweep_at_1'], $GLOBALS['t_options']['mobo_core_pricing_override_last_sweep_at_2'] ), 'the second Connection sweeps in the same invocation (own throttle; it was always "skipped-not-due")' );
$sql = Mobo_Core_Product_Pricing_Policy::pending_candidates_sql( 20, false, 500 );
check( false !== strpos( $sql, 'post_id > 500' ) && false !== strpos( $sql, 'ORDER BY post_id ASC' ), 'candidates are paged by a cursor (exhausted / foreign rows no longer hide the rest)' );
check( false !== strpos( Mobo_Core_Product_Pricing_Policy::pending_candidates_sql( 20, true, 7 ), 'woo_object_id > 7' ), '... also from Custom Storage after the fence' );

/* Family reprice: a member without a stored Source price no longer blocks the family. */
$src_rq = (string) file_get_contents( $inc . 'class-mobo-core-reprice-queue.php' );
check( false !== strpos( $src_rq, "unset( \$targets[ \$index ] );\n\t\t\t\t\$preflight_skipped++;" ) && false === strpos( $src_rq, 'mobo_core_family_reprice_source_missing' ), 'members without a Source price are skipped like reprice_object_locked() does' );
check( false !== strpos( $src_rq, "'processed' => max( 0, count( \$targets ) - \$object_skipped ), 'updated' => \$updated, 'skipped' => \$preflight_skipped + \$object_skipped" ), 'processed counts priced members only; skipped ones are reported' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
