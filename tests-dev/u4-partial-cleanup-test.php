<?php
/**
 * merge-1122: batch G U4 cleanup check vs. the cleanup's own progress.
 *
 * Found live on the 8082 forced update (10.33.67 -> merge-1122): physical
 * identity cleanup deletes legacy rows in meta_id batches, so the parent's
 * product_guid row (or a variation's own variant_guid row) is already gone when
 * a later batch is checked. The proof-time comparison then reported a mismatch
 * and quarantined ~9600 of 34202 variations (sales + sync blocked).
 *
 * cleanup_identity_conflicts() must only flag a legacy value that is PRESENT and
 * differs from Custom Storage (or a missing Custom row / wrong parent), and the
 * post-fence re-probe must release such residue.
 *
 * Run: php tests-dev/u4-partial-cleanup-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['t_parent'] = array();
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function maybe_unserialize( $v ) { return $v; }
function wp_get_post_parent_id( $id ) { return $GLOBALS['t_parent'][ (int) $id ] ?? 0; }

final class Mobo_Core_Remote_Identity_Policy {
	public static function is_valid( $v ) { return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', (string) $v ); }
}

require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-storage-identity-meta-retirement.php';

$failures = 0;
function check( $cond, $label ) {
	global $failures;
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $cond ) {
		$failures++;
	}
}

$C = 'Mobo_Core_Storage_Identity_Meta_Retirement';
function set_static( $name, $value ) {
	$p = new ReflectionProperty( 'Mobo_Core_Storage_Identity_Meta_Retirement', $name );
	$p->setAccessible( true );
	$p->setValue( null, $value );
}
function conflicts( $post_id, $type ) {
	$m = new ReflectionMethod( 'Mobo_Core_Storage_Identity_Meta_Retirement', 'cleanup_identity_conflicts' );
	$m->setAccessible( true );
	return $m->invoke( null, $post_id, $type );
}
function legacy( $rows ) {
	$scope = array(); $by = array();
	foreach ( $rows as $post_id => $kv ) {
		$scope[ $post_id ] = true;
		foreach ( $kv as $k => $v ) { $by[ $post_id ][] = array( 'post_id' => $post_id, 'meta_key' => $k, 'meta_value' => $v ); }
	}
	set_static( 'proof_legacy_scope', $scope );
	set_static( 'proof_legacy_rows', $by );
}

$PG = '51b84e3f-4950-474e-80f8-f7830bf3f611';
$VG = 'f789f85d-58cb-44a3-8dc1-02bf6d11c5fc';
$OTHER = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
$GLOBALS['t_parent'] = array( 10695 => 10693 );
set_static( 'proof_product_scope', array( 10693 => true ) );
set_static( 'proof_product_rows', array( 10693 => array( 'product_guid' => $PG, 'portal_product_id' => '166998387', 'simple_variant_guid' => '', 'simple_portal_variant_id' => '0' ) ) );
set_static( 'proof_variant_scope', array( 10695 => true ) );
set_static( 'proof_variant_rows', array( 10695 => array( 'variant_guid' => $VG, 'product_guid' => $PG, 'woo_product_id' => '10693', 'portal_variant_id' => '116400069' ) ) );

// The exact live case: parent product_guid row already deleted, the variation's variant_guid rows already deleted.
legacy( array( 10695 => array( 'portal_variant_id' => '116400069', 'mobo_portal_variant_id' => '116400069', 'portal_product_id' => '166998387', 'product_guid' => $PG ), 10693 => array() ) );
check( false === conflicts( 10695, 'product_variation' ), 'live case: partially cleaned variation (parent row gone, own variant_guid gone) is not a conflict' );

legacy( array( 10695 => array( 'variant_guid' => $VG, 'product_guid' => $PG, 'portal_variant_id' => '116400069', 'portal_product_id' => '166998387' ) ) );
check( false === conflicts( 10695, 'product_variation' ), 'complete, agreeing legacy identity is not a conflict' );

legacy( array( 10695 => array( 'variant_guid' => $OTHER ) ) );
check( true === conflicts( 10695, 'product_variation' ), 'a present variant_guid that differs from Custom Storage is a conflict' );
legacy( array( 10695 => array( 'variant_guid' => $VG, '_mobo_variant_guid' => $OTHER ) ) );
check( true === conflicts( 10695, 'product_variation' ), 'disagreeing alias rows are a conflict' );
legacy( array( 10695 => array( 'product_guid' => $OTHER ) ) );
check( true === conflicts( 10695, 'product_variation' ), 'a present product_guid of another parent is a conflict' );
legacy( array( 10695 => array( 'portal_variant_id' => '999' ) ) );
check( true === conflicts( 10695, 'product_variation' ), 'a present portal_variant_id that differs is a conflict' );
legacy( array( 10695 => array( 'portal_product_id' => '1' ) ) );
check( true === conflicts( 10695, 'product_variation' ), 'a present portal_product_id that differs from the parent Custom row is a conflict' );
legacy( array( 10695 => array( 'portal_variant_id' => 'x12' ) ) );
check( true === conflicts( 10695, 'product_variation' ), 'a malformed id is a conflict (rows kept)' );

legacy( array( 10695 => array( 'portal_variant_id' => '116400069' ) ) );
$GLOBALS['t_parent'] = array( 10695 => 555 );
check( true === conflicts( 10695, 'product_variation' ), 'Custom row bound to another parent is a conflict' );
$GLOBALS['t_parent'] = array( 10695 => 10693 );
set_static( 'proof_variant_rows', array( 10695 => null ) );
check( true === conflicts( 10695, 'product_variation' ), 'no Custom row: conflict (identity would be lost)' );

// Products
legacy( array( 10693 => array( 'portal_product_id' => '166998387' ) ) );
check( false === conflicts( 10693, 'product' ), 'product whose product_guid row is already gone is not a conflict' );
legacy( array( 10693 => array( 'product_guid' => $OTHER ) ) );
check( true === conflicts( 10693, 'product' ), 'product with a different present product_guid is a conflict' );
legacy( array( 10693 => array( 'variant_guid' => $VG ) ) );
check( true === conflicts( 10693, 'product' ), 'product whose simple variant_guid differs from Custom is a conflict' );
check( false === conflicts( 1, 'page' ), 'non-product object: never a conflict' );

// Source wiring
$src = file_get_contents( __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-storage-identity-meta-retirement.php' );
check( false !== strpos( $src, "! self::cleanup_identity_conflicts( \$post_id, sanitize_key( (string) ( \$type_row['post_type'] ?? '' ) ) )" ), 'U4 cleanup batch uses the tolerant check' );
check( false !== strpos( $src, "if ( ! self::cleanup_identity_conflicts( \$post_id, \$type ) ) {\n\t\t\t\$parent_id" ), 're-probe releases agreeing residue (variation waits for a quarantined parent)' );
$pw = file_get_contents( __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-problem-wiring.php' );
check( false !== strpos( $pw, 'const QUARANTINE_ITEM_CAP = 50;' ) && false !== strpos( $pw, "'migration_objects_quarantined_many'" ), 'problem wiring: per-object quarantine items capped, site item carries the count' );

echo PHP_EOL . ( $failures ? "FAILED: {$failures}" : 'ALL PASS' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
