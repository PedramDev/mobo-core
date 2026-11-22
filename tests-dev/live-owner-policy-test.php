<?php
/**
 * Standalone test (batch E addition): after a WooCommerce "Duplicate" the live
 * copy must not be taken off sale because the trashed/draft original still holds
 * the Source GUID. A dormant owner is not ownership evidence against a live one.
 *
 * Run: php tests-dev/live-owner-policy-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MOBO_CORE_VERSION', '10.34.77' );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['t_status']  = array();
$GLOBALS['t_type']    = array();
$GLOBALS['t_parent']  = array();
$GLOBALS['t_meta']    = array();
$GLOBALS['t_options'] = array( 'mobo_core_db_version' => '10.34.77' );
$GLOBALS['t_quar']    = array();
$GLOBALS['t_reprobe'] = 0;

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function get_post_status( $id ) { return isset( $GLOBALS['t_status'][ $id ] ) ? $GLOBALS['t_status'][ $id ] : false; }
function get_post_type( $id ) { return isset( $GLOBALS['t_type'][ $id ] ) ? $GLOBALS['t_type'][ $id ] : false; }
function wp_get_post_parent_id( $id ) { return isset( $GLOBALS['t_parent'][ $id ] ) ? $GLOBALS['t_parent'][ $id ] : 0; }
function get_post_meta( $id, $k, $s = false ) { return isset( $GLOBALS['t_meta'][ $id ][ $k ] ) ? $GLOBALS['t_meta'][ $id ][ $k ] : ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['t_meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['t_meta'][ $id ][ $k ] ); return true; }
class WC_Product {
	public $id;
	public function __construct( $id ) { $this->id = $id; }
	public function is_type( $t ) { return false; }
	public function get_catalog_visibility( $c = 'view' ) { return 'visible'; }
	public function set_catalog_visibility( $v ) {}
	public function save() { return $this->id; }
}
function wc_get_product( $id ) { return isset( $GLOBALS['t_type'][ $id ] ) ? new WC_Product( $id ) : false; }
class Mobo_Core_Migration_Quarantine {
	public static function all() { return $GLOBALS['t_quar']; }
	public static function request_reprobe() { $GLOBALS['t_reprobe']++; }
}

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-live-owner-policy.php';
require $inc . 'class-mobo-core-canonical-product-policy.php';
require $inc . 'class-mobo-core-quarantine-sale-guard.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$P = 'Mobo_Core_Live_Owner_Policy';

check( 'live' === $P::classify( 'publish' ) && 'live' === $P::classify( 'private' ), 'publish/private are live' );
check( 'dormant' === $P::classify( 'trash' ) && 'dormant' === $P::classify( 'draft' ), 'trash/draft are dormant' );
check( 'dormant' === $P::classify( 'publish', 'trash' ), 'a variation under a trashed parent is dormant' );
check( 'other' === $P::classify( 'inherit' ), 'unknown status is neither' );

$set = function ( $id, $status, $type = 'product', $parent = 0 ) {
	$GLOBALS['t_status'][ $id ] = $status; $GLOBALS['t_type'][ $id ] = $type; $GLOBALS['t_parent'][ $id ] = $parent;
};
$set( 10, 'trash' ); $set( 11, 'publish' );   // trashed original, live duplicate
$set( 20, 'draft' ); $set( 21, 'publish' );   // draft original
$set( 30, 'publish' ); $set( 31, 'publish' ); // both live
$set( 40, 'trash' ); $set( 41, 'trash' );     // both dormant
check( $P::owner_yields_to( 10, 11 ), 'trashed original yields to the live copy' );
check( $P::owner_yields_to( 20, 21 ), 'draft original yields to the live copy' );
check( ! $P::owner_yields_to( 30, 31 ), 'a live owner never yields' );
check( ! $P::owner_yields_to( 40, 41 ), 'dormant candidate gets nothing' );
check( ! $P::owner_yields_to( 999, 11 ), 'missing owner is not "dormant" (M12 handles deleted owners)' );
$set( 50, 'publish' ); $set( 51, 'publish', 'product_variation', 10 ); $set( 52, 'publish', 'product_variation', 11 );
check( $P::owner_yields_to( 51, 52 ), 'variation under a trashed parent yields to one under the live parent' );

/* Both live with equal rank keys: the canonical ranking keeps the owner. */
Mobo_Core_Canonical_Product_Policy::prime_rank_key( 30, array( 'published' => 2, 'row' => 1 ) );
Mobo_Core_Canonical_Product_Policy::prime_rank_key( 31, array( 'published' => 2 ) );
// Sale guard: live copy owned by a trashed original is not taken off sale; a re-probe is requested.
$GLOBALS['t_quar'] = array(
	11 => array( 'w' => 'identity', 'r' => 'identity_owned_by_other_object', 'd' => '#10', 'parent' => 0 ),
	31 => array( 'w' => 'identity', 'r' => 'identity_owned_by_other_object', 'd' => '#30', 'parent' => 0 ),
);
Mobo_Core_Quarantine_Sale_Guard::reconcile( 10 );
check( '' === get_post_meta( 11, Mobo_Core_Quarantine_Sale_Guard::META_BLOCKED, true ), 'live copy of a trashed original is NOT taken off sale' );
check( 1 === $GLOBALS['t_reprobe'], 're-probe requested so the live copy takes the identity over' );
check( '1' === get_post_meta( 31, Mobo_Core_Quarantine_Sale_Guard::META_BLOCKED, true ), 'a copy of a live original is still taken off sale' );
Mobo_Core_Quarantine_Sale_Guard::reconcile( 10 );
check( 1 === $GLOBALS['t_reprobe'], 're-probe request is throttled (hourly)' );

$ret = (string) file_get_contents( $inc . 'class-mobo-core-storage-identity-meta-retirement.php' );
check( 3 === substr_count( $ret, 'Mobo_Core_Canonical_Product_Policy::takes_over( $post_id,' ), 'identity proof ignores dormant owners via takes_over (Custom row + Product Map + map re-point guard)' );
check( 7 === substr_count( $ret, 'repoint_map_from_dormant_owner(' ), 'map re-pointed after takeover (proof + re-probe + merge-1122 residue release, product + variation)' );
$repo = (string) file_get_contents( $inc . 'class-mobo-core-product-state-repository.php' );
check( false !== strpos( $repo, 'Mobo_Core_Canonical_Product_Policy::takes_over( $woo_product_id, $stale_owner )' ), 'terminal bind (re-probe) may take a GUID over from a dormant owner' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
