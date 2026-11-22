<?php
/**
 * Audit-3: sell-stop for Mobo products on 32-bit PHP (simulated via
 * MOBO_CORE_SIMULATE_32BIT_PHP). Run: php tests-dev/platform-guard-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MOBO_CORE_SIMULATE_32BIT_PHP', true );
$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0;
function ok( $c, $l ) { if ( $c ) { $GLOBALS['t_pass']++; echo "  ok   - $l\n"; } else { $GLOBALS['t_fail']++; echo "  FAIL - $l\n"; } }
function absint( $v ) { return abs( (int) $v ); }
$GLOBALS['t_meta'] = array();
function get_post_meta( $id, $k, $single = true ) { return $GLOBALS['t_meta'][ $id ][ $k ] ?? ''; }
$GLOBALS['t_filters'] = array(); $GLOBALS['t_actions'] = array();
function add_filter( $h, $cb, $p = 10, $a = 1 ) { $GLOBALS['t_filters'][ $h ][] = $cb; return true; }
function add_action( $h, $cb, $p = 10, $a = 1 ) { $GLOBALS['t_actions'][ $h ][] = $cb; return true; }
$GLOBALS['t_opts'] = array();
function get_option( $k, $d = false ) { return $GLOBALS['t_opts'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_opts'][ $k ] = $v; return true; }

final class T_WPDB {
	public $prefix = 'wp_'; public $tables = array(); public $rows = array(); public $queries = 0;
	public function suppress_errors( $s = true ) { return false; }
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function prepare( $q, ...$a ) { $i = 0; return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $a ) { $v = $a[ $i++ ]; return '%d' === $m[0] ? (string) (int) $v : "'" . $v . "'"; }, $q ); }
	public $last_q = ''; public $map_cids = array( '1', '0' ); public $distinct_fails = false; public $last_error = '';
	public function get_col( $q ) { $this->queries++; if ( false !== strpos( $q, 'SELECT DISTINCT connection_id FROM wp_mobo_product_map' ) ) { if ( $this->distinct_fails ) { $this->last_error = 'boom'; return null; } return $this->map_cids; } return $this->tables; }
	public function get_var( $q ) { $this->queries++; $this->last_q = $q; foreach ( $this->rows as $table => $ids ) { foreach ( $ids as $id ) { if ( false !== strpos( $q, "FROM {$table} " ) && preg_match( '/= ' . $id . ' LIMIT/', $q ) ) { return '1'; } } } return null; }
}
$GLOBALS['wpdb'] = new T_WPDB();
final class T_Product { public $id; public $parent; public function __construct( $id, $parent = 0 ) { $this->id = $id; $this->parent = $parent; } public function get_id() { return $this->id; } public function get_parent_id() { return $this->parent; } }

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-product-identity-policy.php';
require $inc . 'class-mobo-core-dependencies.php';
require $inc . 'class-mobo-core-platform-guard.php';
$G = 'Mobo_Core_Platform_Guard';
$D = 'Mobo_Core_Dependencies';

echo "[simulation hook]\n";
ok( false === $D::platform_requirements_met(), 'MOBO_CORE_SIMULATE_32BIT_PHP forces the unsupported (32-bit) mode' );
$body = $D::platform_unsupported_payload( '/health' );
ok( false === $body['php64'] && 4 === $body['phpIntSize'] && true === $body['simulated'], 'health body reports php64:false (simulated)' );
ok( true === $body['moboSalesStopped'] && 'platform_php_32bit' === $body['problems'][0]['code'], 'health body says Mobo product sales are stopped, with the problem item' );

echo "\n[purchasable]\n";
ok( true === $G::decide( true, false ) && false === $G::decide( true, true ) && false === $G::decide( false, false ), 'pure decision' );
$GLOBALS['t_meta'] = array(
	10 => array( 'product_guid' => 'g-10' ),          // Mobo variable parent (legacy meta)
	11 => array(),                                    // its variation, no own meta
	12 => array( 'variant_guid' => 'v-12' ),          // Mobo variation with own meta
	20 => array( '_sku' => 'LOCAL' ),                 // store-owned simple
	21 => array( 'portal_product_id' => '0' ),        // zero numeric id: not identity
	30 => array( 'portal_product_id' => '445' ),      // numeric identity
);
ok( false === $G::filter_purchasable( true, new T_Product( 10 ) ), 'Mobo product (legacy product_guid) -> not purchasable' );
ok( false === $G::filter_purchasable( true, new T_Product( 11, 10 ) ), 'variation of a Mobo parent -> not purchasable' );
ok( false === $G::filter_purchasable( true, new T_Product( 12, 99 ) ), 'variation with its own variant_guid -> not purchasable' );
ok( false === $G::filter_purchasable( true, new T_Product( 30 ) ), 'numeric portal id identity -> not purchasable' );
ok( true === $G::filter_purchasable( true, new T_Product( 20 ) ), 'store-owned product keeps selling' );
ok( true === $G::filter_purchasable( true, new T_Product( 21 ) ), '  portal id 0 is not identity: still sells' );
ok( false === $G::filter_purchasable( false, new T_Product( 20 ) ), 'never makes anything purchasable that was not' );
$q = $GLOBALS['wpdb']->queries;
ok( 1 === $q, 'no Mobo tables exist -> one SHOW TABLES per request, no per-product table queries (' . $q . ')' );

echo "\n[custom tables: site moved to 32-bit after migrating]\n";
$r = new ReflectionClass( $G );
foreach ( array( 'cache' => array(), 'tables' => null ) as $prop => $val ) { $pp = $r->getProperty( $prop ); $pp->setAccessible( true ); $pp->setValue( null, $val ); }
$GLOBALS['wpdb']->tables = array( 'wp_mobo_product_map', 'wp_mobo_products', 'wp_mobo_variants' );
$GLOBALS['wpdb']->rows   = array( 'wp_mobo_products' => array( 40 ), 'wp_mobo_variants' => array( 41 ) );
$GLOBALS['t_meta'][40] = array(); $GLOBALS['t_meta'][41] = array(); $GLOBALS['t_meta'][42] = array();
ok( false === $G::filter_purchasable( true, new T_Product( 40 ) ), 'no legacy meta but a Custom Storage product row -> not purchasable' );
ok( false === $G::filter_purchasable( true, new T_Product( 41, 0 ) ), 'Custom Storage variation row -> not purchasable' );
ok( true === $G::filter_purchasable( true, new T_Product( 42 ) ), 'no row anywhere -> sells' );
$before = $GLOBALS['wpdb']->queries; $G::filter_purchasable( true, new T_Product( 42 ) );
ok( $GLOBALS['wpdb']->queries === $before, 'ownership cached per request' );

/* Audit-4: map-only ownership uses the (connection_id, wp_post_id) index. */
foreach ( array( 'cache' => array(), 'tables' => null, 'connection_ids' => false ) as $prop => $val ) { $pp = $r->getProperty( $prop ); $pp->setAccessible( true ); $pp->setValue( null, $val ); }
$GLOBALS['wpdb']->tables = array( 'wp_mobo_product_map', 'wp_mobo_products', 'wp_mobo_variants', 'wp_mobo_connections' );
$GLOBALS['wpdb']->rows   = array( 'wp_mobo_product_map' => array( 50 ) );
$GLOBALS['t_meta'][50] = array();
ok( false === $G::filter_purchasable( true, new T_Product( 50 ) ) && false !== strpos( $GLOBALS['wpdb']->last_q, 'connection_id IN (1,0) AND wp_post_id = 50' ), 'map-only ownership found with connection_id IN (...) (indexed lookup over every connection id in the map, 0 included)' );
foreach ( array( 'cache' => array(), 'tables' => null, 'connection_ids' => false ) as $prop => $val ) { $pp = $r->getProperty( $prop ); $pp->setAccessible( true ); $pp->setValue( null, $val ); }
$GLOBALS['wpdb']->distinct_fails = true;
ok( false === $G::filter_purchasable( true, new T_Product( 50 ) ) && false !== strpos( $GLOBALS['wpdb']->last_q, 'WHERE wp_post_id = 50' ) && false === strpos( $GLOBALS['wpdb']->last_q, 'connection_id IN' ), 'connection ids unreadable -> plain wp_post_id query: a Mobo product is never left purchasable' );
$GLOBALS['wpdb']->distinct_fails = false; $GLOBALS['wpdb']->last_error = '';

echo "\n[registration + wiring]\n";
$G::register();
ok( isset( $GLOBALS['t_filters']['woocommerce_is_purchasable'] ) && isset( $GLOBALS['t_filters']['woocommerce_variation_is_purchasable'] ), 'both purchasable filters registered' );
ok( isset( $GLOBALS['t_actions']['admin_notices'] ) && isset( $GLOBALS['t_actions']['init'] ), 'admin notice + daily problem report registered' );
$main = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/mobo-core.php' );
$a = strpos( $main, "if ( ! Mobo_Core_Dependencies::platform_requirements_met() ) {" );
$b = strpos( $main, 'Mobo_Core_Platform_Guard::register();', $a );
$c = strpos( $main, 'return;', $a );
ok( false !== $a && false !== $b && $b < $c, 'mobo-core.php registers the guard in the unsupported branch before returning' );
$src = (string) file_get_contents( $inc . 'class-mobo-core-platform-guard.php' );
ok( false !== strpos( $src, 'PHP 64-بیتی' ) && false !== strpos( $src, "'platform_php_32bit'" ) && false !== strpos( $src, 'catch ( Throwable $e )' ), 'Persian notice; problem item recorded defensively' );

/* Live finding (a3 simulation): the Health read cache answered 200 "ok" from a snapshot
 * stored before the host became unsupported, hiding platform-unsupported. */
$rc = (string) file_get_contents( $inc . 'class-mobo-core-health-read-cache.php' );
$sv = substr( $rc, strpos( $rc, 'public static function serve_health_snapshot' ), 700 );
$cp = substr( $rc, strpos( $rc, 'public static function capture_health_snapshot' ), 300 );
ok( false !== strpos( $sv, 'if ( self::platform_unsupported() ) {' ) && false !== strpos( $cp, 'if ( self::platform_unsupported() ) {' ), 'health read cache neither serves nor stores snapshots in unsupported mode' );

echo "\n" . $GLOBALS['t_pass'] . ' assertions passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
