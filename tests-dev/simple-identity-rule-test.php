<?php
/**
 * 10.34.79 shared Simple-identity rule (no database server needed).
 *
 * While a product is Simple, its own identity (simple_variant_guid and the
 * (portal_product_id, simple_portal_variant_id) pair) outranks any child
 * variation post. Real Mobo_Core_Simple_Identity_Rule, the real Product/Variant
 * State repositories, Source Visibility and Checkout Validator guards on an
 * in-memory SQLite $wpdb; wiring of every enforcement point (identity proof,
 * re-probe, backfill, operational proof, canonicalization, repositories,
 * purchasable filter, checkout identity, 10.34.79 migration step) is asserted.
 * The full flows (proof, repair, conversion cycle) run in
 * simple-identity-db-test.php against a real MySQL/MariaDB scratch database.
 *
 * Run: php tests-dev/simple-identity-rule-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
require_once __DIR__ . '/sqlite-wpdb-stub.php';

$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0;
function ok( $c, $l ) { if ( $c ) { $GLOBALS['t_pass']++; echo "  ok   - {$l}\n"; } else { $GLOBALS['t_fail']++; echo "  FAIL - {$l}\n"; } }
function same( $e, $a, $l ) { ok( $e === $a, $l . ( $e === $a ? '' : ' (expected ' . var_export( $e, true ) . ', got ' . var_export( $a, true ) . ')' ) ); }

function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function current_time( $t, $g = 0 ) { return gmdate( 'Y-m-d H:i:s' ); }
function apply_filters( $t, $v ) { return $v; }
function add_filter() { return true; }
function wp_cache_get( $k, $g = '' ) { return false; }
function wp_cache_set( $k, $v, $g = '' ) { return true; }
function get_post_type( $id ) { return $GLOBALS['wpdb']->get_var( 'SELECT post_type FROM wp_posts WHERE ID=' . (int) $id ) ?: false; }
function wp_get_post_parent_id( $id ) { return (int) $GLOBALS['wpdb']->get_var( 'SELECT post_parent FROM wp_posts WHERE ID=' . (int) $id ); }
function get_post_meta( $id, $key, $single = false ) { $v = $GLOBALS['wpdb']->get_col( 'SELECT meta_value FROM wp_postmeta WHERE post_id=' . (int) $id . " AND meta_key='" . $key . "' ORDER BY meta_id" ); return $single ? ( $v[0] ?? '' ) : $v; }

final class Mobo_Core_Storage_Schema { public static function is_ready() { return true; } public static function table_name( $k ) { return 'wp_mobo_' . $k; } }
final class Mobo_Core_Connection_Context { public static function get_effective_connection_id() { return 1; } }
final class Mobo_Core_Storage_Identity_Meta_Retirement { public static $fenced = false; public static function is_fenced() { return self::$fenced; } }

$wpdb = new Sqlite_Test_WPDB();
$wpdb->term_relationships = 'wp_term_relationships'; $wpdb->term_taxonomy = 'wp_term_taxonomy'; $wpdb->terms = 'wp_terms';
$GLOBALS['wpdb'] = $wpdb;
$wpdb->pdo->exec( 'ALTER TABLE wp_posts ADD COLUMN post_parent INTEGER DEFAULT 0' );
$wpdb->pdo->exec( 'CREATE TABLE wp_terms (term_id INTEGER PRIMARY KEY, slug TEXT)' );
$wpdb->pdo->exec( 'CREATE TABLE wp_term_taxonomy (term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy TEXT)' );
$wpdb->pdo->exec( 'CREATE TABLE wp_term_relationships (object_id INTEGER, term_taxonomy_id INTEGER)' );
$wpdb->pdo->exec( "INSERT INTO wp_terms VALUES (1,'simple'),(2,'variable'),(3,'grouped')" );
$wpdb->pdo->exec( "INSERT INTO wp_term_taxonomy VALUES (1,1,'product_type'),(2,2,'product_type'),(3,3,'product_type')" );
$wpdb->pdo->exec( 'CREATE TABLE wp_mobo_products (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER, product_guid TEXT, woo_product_id INTEGER, portal_product_id INTEGER, simple_variant_guid TEXT, simple_portal_variant_id INTEGER, created_at TEXT, updated_at TEXT)' );
$wpdb->pdo->exec( 'CREATE TABLE wp_mobo_variants (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER, variant_guid TEXT, product_guid TEXT, woo_variation_id INTEGER UNIQUE, woo_product_id INTEGER, portal_variant_id INTEGER, created_at TEXT, updated_at TEXT, UNIQUE(connection_id, variant_guid))' );
$wpdb->upsert_targets['wp_mobo_variants'] = 'connection_id, variant_guid';

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
foreach ( array( 'remote-identity-policy', 'storage-row-cache', 'product-state-repository', 'variant-state-repository', 'simple-identity-rule', 'source-visibility', 'checkout-validator' ) as $f ) {
	require_once $inc . 'class-mobo-core-' . $f . '.php';
}
$R = 'Mobo_Core_Simple_Identity_Rule';
function post( $id, $type, $parent = 0, $product_type = '' ) {
	$GLOBALS['wpdb']->pdo->exec( sprintf( "INSERT INTO wp_posts (ID, post_type, post_status, post_parent) VALUES (%d, '%s', 'publish', %d)", $id, $type, $parent ) );
	if ( '' !== $product_type ) { $GLOBALS['wpdb']->pdo->exec( sprintf( 'INSERT INTO wp_term_relationships VALUES (%d, %d)', $id, array( 'simple' => 1, 'variable' => 2, 'grouped' => 3 )[ $product_type ] ) ); }
}
function meta( $id, $kv ) { foreach ( $kv as $k => $v ) { $GLOBALS['wpdb']->pdo->exec( sprintf( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (%d, '%s', '%s')", $id, $k, $v ) ); } }
function flush_cache() { Mobo_Core_Storage_Row_Cache::flush_all(); }

$VG = '8a306312-0b6e-4d2b-9c51-6f2a3e1d7c40'; $PG = '51b84e3f-4950-474e-80f8-f7830bf3f611';

echo "[1] pure claim: GUID or the (portal product, portal variant) pair\n";
$simple = array( 'guids' => array( strtolower( $VG ) ), 'portal_product_ids' => array( 169942304 ), 'portal_variant_ids' => array( 111914739 ) );
same( true, $R::identity_claims( $simple, $VG ), 'the Simple GUID is claimed' );
same( true, $R::identity_claims( $simple, strtoupper( $VG ) ), 'case-insensitively' );
same( true, $R::identity_claims( $simple, '', 111914739, 0 ), 'portal variant id with the parent\'s portal product (child id 0 = parent\'s)' );
same( true, $R::identity_claims( $simple, '', 111914739, 169942304 ), 'the explicit pair' );
same( false, $R::identity_claims( $simple, '', 111914739, 5 ), 'same variant id, other portal product: not the pair' );
same( false, $R::identity_claims( array( 'guids' => array(), 'portal_product_ids' => array(), 'portal_variant_ids' => array( 111914739 ) ), '', 111914739, 0 ), 'variant id without a known portal product never forms the pair' );
same( false, $R::identity_claims( $simple, 'ffffffff-0000-4000-8000-000000000000', 0, 0 ), 'another GUID' );
same( false, $R::identity_claims( $simple, '', 0, 169942304 ), 'portal product id alone' );
same( false, $R::identity_claims( null, $VG ), 'no simple identity' );

echo "[2] owner of a child claim\n";
post( 11293, 'product', 0, 'simple' ); meta( 11293, array( 'product_guid' => $PG, 'variant_guid' => $VG, 'portal_product_id' => '169942304', 'portal_variant_id' => '111914739' ) );
post( 98775, 'product_variation', 11293 ); meta( 98775, array( 'variant_guid' => $VG ) );
post( 600, 'product', 0, 'variable' ); meta( 600, array( 'variant_guid' => 'eeeeeeee-0000-4000-8000-000000000600' ) ); /* stale simple identity on a Variable parent */
post( 601, 'product_variation', 600 );
post( 700, 'product' ); meta( 700, array( 'variant_guid' => 'eeeeeeee-0000-4000-8000-000000000700' ) ); /* no product_type term: WooCommerce Simple */
post( 701, 'product_variation', 700 );
same( 11293, $R::simple_owner_of_child( 98775, $VG ), 'pre-fence (auto): legacy parent meta claims -> the Simple parent' );
Mobo_Core_Storage_Identity_Meta_Retirement::$fenced = true;
same( 0, $R::simple_owner_of_child( 98775, $VG ), 'post-fence (auto): legacy is retired; no Custom row yet -> no claim' );
same( 11293, $R::simple_owner_of_child( 98775, $VG, 0, 0, 0, true ), 'explicit legacy read (migration proof) still claims' );
$wpdb->pdo->exec( "INSERT INTO wp_mobo_products (connection_id, product_guid, woo_product_id, portal_product_id, simple_variant_guid, simple_portal_variant_id) VALUES (1, '{$PG}', 11293, 169942304, '{$VG}', 111914739)" );
flush_cache();
same( 11293, $R::simple_owner_of_child( 98775, $VG ), 'post-fence: the Custom simple identity claims' );
same( 11293, $R::simple_owner_of_child( 98775, '', 111914739 ), 'post-fence: the Custom pair claims' );
same( 0, $R::simple_owner_of_child( 601, 'eeeeeeee-0000-4000-8000-000000000600', 0, 0, 0, true ), 'a Variable parent never claims (even with a stale simple identity)' );
same( 700, $R::simple_owner_of_child( 701, 'eeeeeeee-0000-4000-8000-000000000700', 0, 0, 0, true ), 'a product without a product_type term is Simple for WooCommerce' );
same( 0, $R::simple_owner_of_child( 11293, $VG ), 'a product is not its own child' );
$wpdb->fail_pattern = '/wp_term_relationships/';
same( null, $R::simple_owner_of_child( 98775, $VG ), 'type read error: null (fail closed)' );
$wpdb->fail_pattern = '';
$wpdb->fail_pattern = '/FROM wp_mobo_products/'; flush_cache();
same( null, $R::simple_owner_of_child( 98775, $VG ), 'Custom read error: null (fail closed)' );
$wpdb->fail_pattern = ''; flush_cache();

echo "[3] repositories refuse; Variable binding unchanged\n";
$vrepo = new Mobo_Core_Variant_State_Repository();
same( false, $vrepo->terminal_bind_variant( 98775, 11293, $VG, $PG ), 'terminal_bind_variant refuses the Simple GUID on a child' );
same( false, $vrepo->upsert_identity( $VG, $PG, 98775, 11293, 0 ), 'upsert_identity refuses it' );
same( false, $vrepo->mirror_legacy_state( $VG, $PG, 98775, 11293, 0, 0, 0, '', false ), 'mirror_legacy_state refuses it' );
same( '0', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_mobo_variants' ), 'nothing written' );
$wpdb->fail_pattern = '/wp_term_relationships/';
same( false, $vrepo->upsert_identity( $VG, $PG, 98775, 11293, 0 ), 'a read error refuses too' );
$wpdb->fail_pattern = '';
post( 800, 'product', 0, 'variable' ); post( 801, 'product_variation', 800 );
$wpdb->pdo->exec( "INSERT INTO wp_mobo_products (connection_id, product_guid, woo_product_id) VALUES (1, 'dddddddd-0000-4000-8000-000000000800', 800)" ); flush_cache();
same( true, $vrepo->terminal_bind_variant( 801, 800, 'dddddddd-0000-4000-8000-000000000801', 'dddddddd-0000-4000-8000-000000000800' ), 'a Variable product\'s variation binds as before' );
same( true, $vrepo->terminal_set_portal_variant_id( 801, 4242 ), '...and takes its portal variant id' );

echo "[4] never sold: purchasable filter and checkout identity\n";
final class T_P { private $id; private $parent; public function __construct( $id, $parent ) { $this->id = $id; $this->parent = $parent; } public function get_id() { return $this->id; } public function get_parent_id( $c = 'view' ) { return $this->parent; } }
flush_cache();
same( true, $R::is_leftover_child_of_simple( 98775 ), 'a variation of a Simple Mobo product with its own identity is a leftover' );
same( false, $R::is_leftover_child_of_simple( 801 ), 'a variation of a Variable product is not' );
same( false, $R::is_leftover_child_of_simple( 601 ), 'a Variable parent with a stale simple identity: not a leftover' );
same( false, $R::is_leftover_child_of_simple( 11293 ), 'the Simple product itself is not' );
same( true, Mobo_Core_Source_Visibility::leftover_simple_child_blocks( new T_P( 98775, 11293 ) ), 'Source Visibility: the leftover is not purchasable' );
same( false, Mobo_Core_Source_Visibility::leftover_simple_child_blocks( new T_P( 801, 800 ) ), 'Source Visibility: a Variable variation stays purchasable' );
same( false, Mobo_Core_Source_Visibility::leftover_simple_child_blocks( new T_P( 11293, 0 ) ), 'Source Visibility: a Simple product stays purchasable' );
same( false, Mobo_Core_Source_Visibility::filter_purchasable( true, new T_P( 98775, 11293 ) ), 'filter_purchasable(true, leftover) = false' );
$cv = ( new ReflectionClass( 'Mobo_Core_Checkout_Validator' ) )->newInstanceWithoutConstructor();
$gp = new ReflectionMethod( 'Mobo_Core_Checkout_Validator', 'get_portal_variant_id' ); $gp->setAccessible( true );
meta( 98775, array( 'portal_variant_id' => '111914739' ) );
same( 0, $gp->invoke( $cv, 98775, 11293 ), 'checkout: a leftover line resolves no Source variant (own or parent fallback)' );
same( 111914739, $gp->invoke( $cv, 0, 11293 ), 'checkout: the Simple product line resolves its portal variant' );
meta( 801, array( 'portal_variant_id' => '4242' ) );
same( 4242, $gp->invoke( $cv, 801, 801 ), 'checkout: a Variable variation line resolves its own portal variant' );

echo "[5] wiring\n";
$src = static function ( $f ) use ( $inc ) { return (string) file_get_contents( $inc . $f ); };
$ret = $src( 'class-mobo-core-storage-identity-meta-retirement.php' );
ok( false !== strpos( $ret, "if ( 'product' !== \$kind ) {\n\t\t\t/* 10.34.79 shared rule" ) && false !== strpos( $ret, '$simple_owner = self::simple_parent_owner( $post_id, $guid );' ), 'guid_owned_by_other_object(variation) reports the Simple parent first (proof :521 and re-probe use it)' );
ok( false !== strpos( $ret, "Mobo_Core_Simple_Identity_Rule::simple_owner_of_child( \$vid, \$vguid, 0, 0, \$canonical, true ) ) { continue; }" ), 'canonicalization never repoints a Simple canonical\'s leftover child' );
ok( false !== strpos( $ret, 'public static function delete_quarantined_child_identity_rows(' ), 'repair helper removes legacy rows only of a quarantined child' );
$bf = $src( 'class-mobo-core-storage-backfill.php' );
ok( false !== strpos( $bf, "\$result['simpleOwned'] = absint( \$result['simpleOwned'] ?? 0 ) + 1;" ), 'backfill skips (never blocks on) a Simple-owned map row' );
$op = $src( 'class-mobo-core-storage-operational-meta-retirement.php' );
ok( false !== strpos( $op, "Mobo_Core_Migration_Quarantine::mark(\$post_id,'operational','identity_owned_by_other_object','#'.\$simple_owner)" ), 'operational proof marks a Simple-owned map row against the parent' );
$vr = $src( 'class-mobo-core-variant-state-repository.php' );
ok( 4 === substr_count( $vr, 'if ( $this->simple_parent_refuses(' ), 'variant repository: upsert / mirror / terminal bind / portal id all refuse' );
$lp = $src( 'class-mobo-core-variation-lifecycle-policy.php' );
ok( false !== strpos( $lp, 'public static function quarantine( $variation_id, $reason, $context = array(), $product_map = null, $identity = null )' ), 'lifecycle quarantine accepts a pre-captured identity (default unchanged)' );
$ps = $src( 'class-mobo-core-product-sync.php' );
ok( false !== strpos( $ps, "\$retired = \$this->quarantine_variation( \$variation_id, 'authoritative-variable-to-simple', array( 'parentId' => \$product_id ) );" ), 'the normal Variable->Simple conversion still quarantines with the same reason' );
$mg = $src( 'class-mobo-core-migration.php' );
ok( 2 === substr_count( $mg, 'self::apply_103479_simple_identity_repair_schedule( $' ), 'migration arms the repair on activate() and maybe_run()' );
ok( false !== strpos( $mg, "|| ( class_exists( 'Mobo_Core_Simple_Identity_Repair' ) && Mobo_Core_Simple_Identity_Repair::due() )" ) && false !== strpos( $mg, 'self::run_103479_simple_identity_repair();' ), 'the repair is a deferred release repair of the locked slice' );
$rp = $src( 'class-mobo-core-simple-identity-repair.php' );
ok( false !== strpos( $rp, 'Mobo_Core_Product_Concurrency::acquire_product_lock( $product_guid, 0, 120 )' ) && false !== strpos( $rp, "return 'busy';" ) && false !== strpos( $rp, '$now = self::examine( $child, $parent, $connection_id );' ), 'L1: repair takes the product lock, defers on busy, re-examines under the lock' );
ok( false !== strpos( $rp, 'Mobo_Core_Connection_Repository::list_enabled()' ) && false !== strpos( $rp, "\$cursors[ \$connection_id ] = \$cursor;" ), 'L2: repair scans every enabled Connection with a cursor each' );
$rl = $src( 'class-mobo-core-simple-identity-rule.php' );
ok( false !== strpos( $rl, '->get_owner_by_woo_product_id( $parent_id )' ) && false === strpos( $rl, '$type_cache' ), 'L2/L3: storefront guard reads the owning Connection; no type cache' );
ok( false !== strpos( $rp, "version_compare( \$previous_version, '10.34.79', '>=' )" ) && false !== strpos( $rp, "const REASON         = 'authoritative-variable-to-simple';" ), 'repair: armed below 10.34.79, same quarantine reason as the conversion' );
$main = (string) file_get_contents( __DIR__ . '/../wp-content/plugins/mobo-core/mobo-core.php' );
$readme = (string) file_get_contents( __DIR__ . '/../wp-content/plugins/mobo-core/readme.txt' );
preg_match( "/define\\( 'MOBO_CORE_VERSION', '([0-9.]+)' \\);/", $main, $m1 ); preg_match( '/^ \* Version: ([0-9.]+)$/m', $main, $m2 ); preg_match( '/^Stable tag: ([0-9.]+)$/m', $readme, $m3 );
ok( '' !== ( $m1[1] ?? '' ) && ( $m1[1] ?? '' ) === ( $m2[1] ?? '' ) && ( $m1[1] ?? '' ) === ( $m3[1] ?? '' ) && version_compare( $m1[1], '10.34.79', '>=' ), 'the header, MOBO_CORE_VERSION and the readme stable tag agree, at 10.34.79 or later' );
ok( file_exists( __DIR__ . '/../wp-content/plugins/mobo-core/docs/releases/RELEASE_10.34.79.md' ) && false !== strpos( $readme, '= 10.34.79 =' ), 'release notes and changelog entry exist' );

echo "\n" . $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . ' failed (PHP ' . PHP_VERSION . ")\n";
exit( $GLOBALS['t_fail'] ? 1 : 0 );
