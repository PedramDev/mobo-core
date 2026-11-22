<?php
/**
 * Standalone test (batch E item 3): Product Sync only replaces Mobo-owned
 * product categories, keeps current Mobo terms while Source GUIDs are
 * unresolved, never removes merchant-added categories, and holds an
 * authoritative empty category list until a later snapshot confirms it.
 *
 * Run: php tests-dev/category-ownership-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['t_terms']     = array(); // product_id => term ids
$GLOBALS['t_term_meta'] = array(); // term_id => meta
$GLOBALS['t_meta']      = array();
$GLOBALS['t_options']   = array( 'default_product_cat' => 1 );
$GLOBALS['t_now']       = 1000000;

function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function is_wp_error( $v ) { return false; }
function apply_filters( $tag, $value ) { return $value; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function get_post_meta( $id, $k, $single = false ) { return isset( $GLOBALS['t_meta'][ $id ][ $k ] ) ? $GLOBALS['t_meta'][ $id ][ $k ] : ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['t_meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['t_meta'][ $id ][ $k ] ); return true; }
function get_term_meta( $id, $k, $single = false ) { return isset( $GLOBALS['t_term_meta'][ $id ][ $k ] ) ? $GLOBALS['t_term_meta'][ $id ][ $k ] : ''; }
function wp_get_object_terms( $id, $tax, $args = array() ) { return isset( $GLOBALS['t_terms'][ $id ] ) ? $GLOBALS['t_terms'][ $id ] : array(); }
function wp_set_object_terms( $id, $terms, $tax, $append = false ) { $GLOBALS['t_terms'][ $id ] = array_values( array_map( 'intval', $terms ) ); return $terms; }
function wp_delete_object_term_relationships( $id, $tax ) { $GLOBALS['t_terms'][ $id ] = array(); }

class Mobo_Core_Category_Assignment_Policy {
	public static function default_term_id() { return 15; }
	public static function uncategorized_term_id() { return 1; }
}

require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-category-sync.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}

$cs   = new Mobo_Core_Category_Sync();
$set  = new ReflectionMethod( $cs, 'set_product_categories_if_changed' );
$set->setAccessible( true );
$hold = new ReflectionMethod( $cs, 'hold_explicit_empty_categories' );
$hold->setAccessible( true );
$assign = function ( $terms, $keep = false ) use ( $cs, $set ) {
	$err = '';
	$args = array( 7, $terms, &$err, $keep );
	$set->invokeArgs( $cs, $args );
	$cache = new ReflectionProperty( $cs, 'product_category_ids_cache' );
	$cache->setAccessible( true );
	$cache->setValue( $cs, array() );
	$t = $GLOBALS['t_terms'][7];
	sort( $t );
	return $t;
};

// Terms 20/21 carry Source GUIDs (Mobo-owned); 30 is a merchant-made "Sale" category.
$GLOBALS['t_term_meta'][20]['category_guid'] = 'g-20';
$GLOBALS['t_term_meta'][21]['category_guid'] = 'g-21';
$GLOBALS['t_terms'][7] = array( 20, 30 );

check( array( 21, 30 ) === $assign( array( 21 ) ), 'Mobo term replaced, merchant-added term kept' );
check( array( 21 ) === get_post_meta( 7, Mobo_Core_Category_Sync::META_ASSIGNED_TERMS, true ), 'assigned Mobo terms are recorded as ownership' );

// A GUID that maps to no term yet: keep the current Mobo terms, add the resolved one.
$GLOBALS['t_terms'][7] = array( 21, 30 );
check( array( 20, 21, 30 ) === $assign( array( 20 ), true ), 'unresolved Source GUIDs keep current Mobo terms (nothing dropped)' );

// Once everything resolves, the stale Mobo term goes, the merchant term stays.
check( array( 20, 30 ) === $assign( array( 20 ) ), 'fully resolved snapshot replaces only Mobo-owned terms' );

// A Mobo-assigned term without GUID meta (manual mapping target) is still recognised via the record.
$GLOBALS['t_terms'][7] = array( 40, 30 );
update_post_meta( 7, Mobo_Core_Category_Sync::META_ASSIGNED_TERMS, array( 40 ) );
check( array( 20, 30 ) === $assign( array( 20 ) ), 'previously assigned (mapped) term is Mobo-owned via the ownership record' );

// WooCommerce's bootstrap Uncategorized is dropped once a real category exists.
$GLOBALS['t_terms'][7] = array( 1 );
delete_post_meta( 7, Mobo_Core_Category_Sync::META_ASSIGNED_TERMS );
check( array( 20 ) === $assign( array( 20 ) ), 'bootstrap default category does not linger next to real categories' );

// Explicit empty is held on first sight and inside the window, then confirmed.
$GLOBALS['t_meta'][7] = array();
check( true === $hold->invoke( $cs, 7 ), 'first authoritative empty category list is held' );
check( true === $hold->invoke( $cs, 7 ), 'immediate repeat (replay/burst) is still held' );
update_post_meta( 7, Mobo_Core_Category_Sync::META_EMPTY_SEEN_AT, time() - Mobo_Core_Category_Sync::EMPTY_CONFIRM_SECONDS - 5 );
check( false === $hold->invoke( $cs, 7 ), 'empty list confirmed by a later snapshot after the window' );
check( '' === get_post_meta( 7, Mobo_Core_Category_Sync::META_EMPTY_SEEN_AT, true ), 'confirmation clears the hold marker' );

// A confirmed empty list still removes only Mobo terms.
$GLOBALS['t_terms'][7] = array( 20, 30 );
check( array( 30 ) === $assign( array() ), 'confirmed empty list removes Mobo terms but keeps merchant terms' );

// Pure merge contract.
check( array( 5, 9 ) === Mobo_Core_Category_Sync::merge_category_terms( array( 5 ), array( 3, 9 ), array( 3 ), array(), 1 ), 'merge: owned stale dropped, merchant kept' );
check( array( 1 ) === Mobo_Core_Category_Sync::merge_category_terms( array( 1 ), array( 1 ), array( 1 ), array(), 1 ), 'merge: Mobo may still assign the default category explicitly' );

$src = (string) file_get_contents( __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-category-sync.php' );
check( false !== strpos( $src, "'api-explicit-empty-held'" ), 'sync path reports a held empty category list' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
