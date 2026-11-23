<?php
/**
 * Standalone test (batch E duplicates): canonical ranking among products that
 * share one Source GUID, plus the lookup/lock/Duplicate fixes that created
 * duplicates in the first place.
 *
 * Run: php tests-dev/canonical-duplicate-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['t_status'] = array();
$GLOBALS['t_type']   = array();
$GLOBALS['t_parent'] = array();
$GLOBALS['t_filters'] = array();

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function get_post_status( $id ) { return isset( $GLOBALS['t_status'][ $id ] ) ? $GLOBALS['t_status'][ $id ] : false; }
function get_post_type( $id ) { return isset( $GLOBALS['t_type'][ $id ] ) ? $GLOBALS['t_type'][ $id ] : false; }
function wp_get_post_parent_id( $id ) { return isset( $GLOBALS['t_parent'][ $id ] ) ? $GLOBALS['t_parent'][ $id ] : 0; }
function add_filter( $tag, $cb, $p = 10, $a = 1 ) { $GLOBALS['t_filters'][ $tag ] = $cb; return true; }

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-live-owner-policy.php';
require $inc . 'class-mobo-core-canonical-product-policy.php';
require $inc . 'class-mobo-core-duplicate-guard.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$C = 'Mobo_Core_Canonical_Product_Policy';
$k = function ( $id, $published, $orders, $variations, $row ) {
	return array( 'published' => $published, 'orders' => $orders, 'variations' => $variations, 'row' => $row, 'id' => $id );
};

// Pure ranking order: published > orders > variations > row > lowest id.
check( $C::compare_keys( $k( 9, 2, 0, 0, 0 ), $k( 1, 1, 1, 9, 1 ) ) < 0, 'published beats everything below it' );
check( $C::compare_keys( $k( 9, 2, 1, 0, 0 ), $k( 1, 2, 0, 9, 1 ) ) < 0, 'has orders beats variations/row/id' );
check( $C::compare_keys( $k( 9, 2, 1, 5, 0 ), $k( 1, 2, 1, 4, 1 ) ) < 0, 'more identity-bearing variations beats row/id' );
check( $C::compare_keys( $k( 9, 2, 1, 5, 1 ), $k( 1, 2, 1, 5, 0 ) ) < 0, 'map/custom row beats lower id' );
check( $C::compare_keys( $k( 1, 2, 1, 5, 1 ), $k( 9, 2, 1, 5, 1 ) ) < 0, 'lowest id breaks the final tie' );

// The customer case: one GUID on 5 products; the map points at the newest copy.
foreach ( array( 100, 101, 102, 103, 104 ) as $id ) { $GLOBALS['t_type'][ $id ] = 'product'; $GLOBALS['t_status'][ $id ] = 'publish'; }
$C::prime_rank_key( 100, $k( 100, 2, 1, 3, 0 ) ); // original: published, has orders
$C::prime_rank_key( 101, $k( 101, 2, 0, 3, 0 ) );
$C::prime_rank_key( 102, $k( 102, 0, 0, 3, 0 ) ); // draft copy
$C::prime_rank_key( 103, $k( 103, 2, 0, 3, 0 ) );
$C::prime_rank_key( 104, $k( 104, 2, 0, 3, 1 ) ); // newest copy, map target
check( 100 === $C::best( array( 104, 103, 102, 101, 100 ) ), 'original with orders is canonical even when the map points at the newest copy' );
check( $C::takes_over( 100, 104 ), 'canonical takes the identity over from the mapped newest copy' );
check( ! $C::takes_over( 104, 100 ), 'a copy never takes it from the canonical' );
check( ! $C::takes_over( 101, 104 ), 'without orders the map/custom row decides (no churn between equal copies)' );

// Variations follow their parents.
$GLOBALS['t_type'][201] = 'product_variation'; $GLOBALS['t_parent'][201] = 100; $GLOBALS['t_status'][201] = 'publish';
$GLOBALS['t_type'][205] = 'product_variation'; $GLOBALS['t_parent'][205] = 104; $GLOBALS['t_status'][205] = 'publish';
check( $C::takes_over( 201, 205 ) && ! $C::takes_over( 205, 201 ), 'variation under the canonical parent takes its variant identity over' );

// Dormant rule still applies.
$GLOBALS['t_type'][300] = 'product'; $GLOBALS['t_status'][300] = 'trash';
$GLOBALS['t_type'][301] = 'product'; $GLOBALS['t_status'][301] = 'publish';
$C::prime_rank_key( 300, $k( 300, 0, 1, 9, 1 ) );
$C::prime_rank_key( 301, $k( 301, 2, 0, 0, 0 ) );
check( $C::takes_over( 301, 300 ), 'live product takes over from a trashed original even if it had orders' );

// Duplicate guard: WooCommerce "Duplicate" no longer copies identity.
Mobo_Core_Duplicate_Guard::init();
$cb = $GLOBALS['t_filters']['woocommerce_duplicate_product_exclude_meta'] ?? null;
$ex = is_callable( $cb ) ? call_user_func( $cb, array( '_existing' ), array() ) : array();
foreach ( array( 'product_guid', 'variant_guid', '_mobo_variant_guid', 'portal_product_id', '_mobo_portal_variant_id', 'PortalProductId' ) as $key ) {
	check( in_array( $key, $ex, true ), "Duplicate excludes {$key}" );
}
check( in_array( '_existing', $ex, true ), 'existing exclusions are kept' );
foreach ( array( '_mobo_backfill_excluded_hold', '_mobo_quarantine_sale_blocked', '_mobo_quarantine_prev_visibility', '_mobo_quarantine_released' ) as $key ) {
	check( in_array( $key, $ex, true ), "Duplicate excludes the sale hold {$key} (no permanent hold / false review on the copy)" );
}

// Lookup gap, lock name case, shared canonical rule (source contracts).
$cc = (string) file_get_contents( $inc . 'class-mobo-core-product-concurrency.php' );
check( false === strpos( $cc, "post_status IN ('publish','draft','private','pending')" ), 'GUID lookup no longer ignores future/custom-status products' );
check( substr_count( $cc, "post_status NOT IN ('trash','auto-draft')" ) >= 2, 'every status except trash/auto-draft counts as existing' );
check( 2 === substr_count( $cc, 'md5( strtolower( trim( sanitize_text_field( (string) $product_guid ) ) ) )' ), 'both product lock names use the lowercased GUID' );
check( false !== strpos( $cc, 'Mobo_Core_Canonical_Product_Policy::best( $ids )' ), 'reprice/recategorize/product sync canonical uses the same ranking' );
$ret = (string) file_get_contents( $inc . 'class-mobo-core-storage-identity-meta-retirement.php' );
$a = strpos( $ret, 'self::canonicalize_duplicate_groups()' );
$b = strpos( $ret, '$proof = self::advance_exact_proof( $state );' );
check( false !== $a && false !== $b && $a < $b, 'duplicate groups are canonicalized before the identity proof runs' );
check( 3 === substr_count( $ret, 'Mobo_Core_Canonical_Product_Policy::takes_over( $post_id,' ), 'identity proof uses the canonical ranking (Custom row, map owner, map re-point)' );
$main = (string) file_get_contents( __DIR__ . '/../wp-content/plugins/mobo-core/mobo-core.php' );
check( false !== strpos( $main, 'Mobo_Core_Duplicate_Guard::init();' ), 'Duplicate guard is registered on every request' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
