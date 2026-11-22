<?php
/**
 * Standalone test (batch E items 5 and 8b):
 *  - WPML / Polylang translations that copy product_guid are recognised as a
 *    translation group, never as duplicate copies;
 *  - the quarantine sale guard never takes a translation off sale and restores
 *    one it blocked earlier;
 *  - a re-probe-released object requests a fresh Source snapshot (Sync Health
 *    "behind") instead of staying out of stock until an unrelated update.
 *
 * Run: php tests-dev/translation-groups-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MOBO_CORE_VERSION', '10.34.77' );

$GLOBALS['t_meta']    = array();
$GLOBALS['t_status']  = array();
$GLOBALS['t_type']    = array();
$GLOBALS['t_parent']  = array();
$GLOBALS['t_options'] = array( 'mobo_core_db_version' => '10.34.77' );
$GLOBALS['t_pll']     = array(); // Polylang groups: id => [lang => id]
$GLOBALS['t_wpml']    = array(); // WPML: id => trid
$GLOBALS['t_behind']  = array();
$GLOBALS['t_quar']    = array();

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function get_post_meta( $id, $k, $s = false ) { return isset( $GLOBALS['t_meta'][ $id ][ $k ] ) ? $GLOBALS['t_meta'][ $id ][ $k ] : ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['t_meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['t_meta'][ $id ][ $k ] ); return true; }
function get_post_status( $id ) { return isset( $GLOBALS['t_status'][ $id ] ) ? $GLOBALS['t_status'][ $id ] : false; }
function get_post_type( $id ) { return isset( $GLOBALS['t_type'][ $id ] ) ? $GLOBALS['t_type'][ $id ] : false; }
function wp_get_post_parent_id( $id ) { return isset( $GLOBALS['t_parent'][ $id ] ) ? $GLOBALS['t_parent'][ $id ] : 0; }
function pll_get_post_translations( $id ) { return isset( $GLOBALS['t_pll'][ $id ] ) ? $GLOBALS['t_pll'][ $id ] : array(); }
function has_filter( $tag ) { return false; }
function apply_filters( $tag, $value, ...$args ) {
	if ( 'wpml_element_trid' === $tag ) { return isset( $GLOBALS['t_wpml'][ $args[0] ] ) ? $GLOBALS['t_wpml'][ $args[0] ] : null; }
	if ( 'wpml_get_element_translations' === $tag ) {
		$out = array();
		foreach ( $GLOBALS['t_wpml'] as $id => $trid ) { if ( $trid === $args[0] ) { $out[] = (object) array( 'element_id' => $id ); } }
		return $out;
	}
	return $value;
}

class WC_Product {
	public $id; public $vis = 'hidden';
	public function __construct( $id ) { $this->id = $id; }
	public function is_type( $t ) { return false; }
	public function get_catalog_visibility( $c = 'view' ) { return $this->vis; }
	public function set_catalog_visibility( $v ) { $this->vis = $v; $GLOBALS['t_vis'][ $this->id ] = $v; }
	public function save() { return $this->id; }
}
function wc_get_product( $id ) { return isset( $GLOBALS['t_type'][ $id ] ) ? new WC_Product( $id ) : false; }

class Mobo_Core_Migration_Quarantine {
	public static function all() { return $GLOBALS['t_quar']; }
	public static function count() { return count( $GLOBALS['t_quar'] ); }
	public static function is_marked( $id ) { return isset( $GLOBALS['t_quar'][ $id ] ); }
	public static function unmark( $id ) { unset( $GLOBALS['t_quar'][ $id ] ); return true; }
}
class Mobo_Core_Sync_Health {
	public static function mark_behind( $guid, $wp_id = 0 ) { $GLOBALS['t_behind'][] = array( $guid, $wp_id ); return true; }
}

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-translation-groups.php';
require $inc . 'class-mobo-core-quarantine-sale-guard.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$T = 'Mobo_Core_Translation_Groups';

// Polylang group 10 (fa) / 11 (en); unrelated product 12.
foreach ( array( 10, 11, 12, 20, 21, 30, 31, 40, 41 ) as $id ) { $GLOBALS['t_type'][ $id ] = 'product'; $GLOBALS['t_status'][ $id ] = 'publish'; }
$GLOBALS['t_pll'][10] = array( 'fa' => 10, 'en' => 11 );
$GLOBALS['t_pll'][11] = array( 'fa' => 10, 'en' => 11 );
check( true === $T::plugin_active(), 'multilingual plugin detected' );
check( $T::are_translations( 10, 11 ) && $T::are_translations( 11, 10 ), 'Polylang translations recognised both ways' );
check( ! $T::are_translations( 10, 12 ), 'unrelated product is not a translation' );
check( ! $T::are_translations( 10, 10 ), 'an object is not its own translation' );

// WPML group (no Polylang data for these ids): trid 7 links 20 and 21.
$GLOBALS['t_wpml'] = array( 20 => 7, 21 => 7 );
check( $T::are_translations( 20, 21 ), 'WPML trid group recognised' );

// Variations whose parents are translations (Polylang for WooCommerce).
$GLOBALS['t_type'][101] = 'product_variation'; $GLOBALS['t_parent'][101] = 10;
$GLOBALS['t_type'][111] = 'product_variation'; $GLOBALS['t_parent'][111] = 11;
check( $T::are_translations( 101, 111 ), 'variations of translated parents are translations' );

// Sale guard: a translation marked as copy by an older build is restored, not blocked.
$GLOBALS['t_meta'][11]['product_guid'] = 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa';
$GLOBALS['t_meta'][11][ Mobo_Core_Quarantine_Sale_Guard::META_BLOCKED ] = '1';
$GLOBALS['t_quar'] = array(
	11 => array( 'w' => 'identity', 'r' => 'identity_owned_by_other_object', 'd' => '#10', 'parent' => 0 ),
	12 => array( 'w' => 'identity', 'r' => 'identity_owned_by_other_object', 'd' => '#40', 'parent' => 0 ),
);
$GLOBALS['t_meta'][12] = array();
$out = Mobo_Core_Quarantine_Sale_Guard::reconcile( 10 );
check( '' === get_post_meta( 11, Mobo_Core_Quarantine_Sale_Guard::META_BLOCKED, true ), 'translation blocked by an older build is put back on sale' );
check( 1 === $out['restored'], 'restore counted' );
check( '1' === get_post_meta( 12, Mobo_Core_Quarantine_Sale_Guard::META_BLOCKED, true ), 'a genuine duplicate copy is still taken off sale' );

// Snapshot request on release (8b): product guid from meta, variation asks for its parent.
check( in_array( array( 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa', 11 ), $GLOBALS['t_behind'], true ), 'released object requests a fresh Source snapshot (Sync Health behind)' );
$GLOBALS['t_behind'] = array();
$GLOBALS['t_meta'][10]['product_guid'] = 'bbbbbbbb-2222-4222-8222-bbbbbbbbbbbb';
check( true === Mobo_Core_Quarantine_Sale_Guard::request_source_snapshot( 101 ) && array( array( 'bbbbbbbb-2222-4222-8222-bbbbbbbbbbbb', 10 ) ) === $GLOBALS['t_behind'], 'variation requests its parent product snapshot' );
check( false === Mobo_Core_Quarantine_Sale_Guard::request_source_snapshot( 999 ), 'no GUID, no request' );

$src = (string) file_get_contents( $inc . 'class-mobo-core-storage-identity-meta-retirement.php' );
check( 2 === substr_count( $src, "Mobo_Core_Translation_Groups::are_translations(\$post_id,\$owner))?'translation_of_other_object'" ), 'identity proof marks translations with a non-copy reason (product + variation)' );
check( ! in_array( 'translation_of_other_object', Mobo_Core_Quarantine_Sale_Guard::COPY_REASONS, true ), 'translation reason is never treated as a copy' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
