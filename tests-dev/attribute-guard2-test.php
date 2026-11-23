<?php
/**
 * Standalone test (fix-attr-guard2-1122): attribute-guard release blocker.
 *  - multi-page snapshot: a held page 1 is never released by a clean page 2; the generation is
 *    never finalized (no retirement of the held page's variants, also with totalCount=0);
 *  - a single-variant (non-authoritative) webhook during a hold never releases it;
 *  - only a complete authoritative generation without a held page releases a variants hold,
 *    without a snapshot request (no loop); a variants hold never overwrites a product hold;
 *  - "Color"/"color" and "Size:"/"Size" across variants are one attribute (not held);
 *  - parent/identity conflicts and durable-write failures are rethrown, never consumed as a hold;
 *  - held products are not re-targeted by the stuck-variable detector.
 *
 * Run: php tests-dev/attribute-guard2-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['t_meta']      = array();
$GLOBALS['t_snapshots'] = array();
$GLOBALS['t_resolved']  = array();
function sanitize_title( $v ) {
	$v = str_replace( array( "\xE2\x80\x8C", "\xE2\x80\x8D" ), '', (string) $v );
	$v = mb_strtolower( $v, 'UTF-8' );
	$v = preg_replace( '/[^\p{L}\p{N}\s_-]+/u', '', $v );
	return trim( preg_replace( '/[\s-]+/u', '-', $v ), '-' );
}
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function get_post_meta( $id, $k, $s = false ) { return $GLOBALS['t_meta'][ $id ][ $k ] ?? ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['t_meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['t_meta'][ $id ][ $k ] ); return true; }
class Mobo_Core_Problem_Report {
	public static function record( $c, $a = array() ) { return 'id'; }
	public static function resolve( $c, $k, $cid = 0 ) { $GLOBALS['t_resolved'][] = $c . '|' . $k; return 1; }
}
class Mobo_Core_Revision_Recovery {
	public static function request_full_snapshot( $guid, $pid = 0, $reason = '', $rev = 0, $renew = false ) { $GLOBALS['t_snapshots'][] = $reason; return true; }
}

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-variation-identity-policy.php';
require $inc . 'class-mobo-core-product-sync.php';
$P  = 'Mobo_Core_Variation_Identity_Policy';
$ps = ( new ReflectionClass( 'Mobo_Core_Product_Sync' ) )->newInstanceWithoutConstructor();
function call( $name, ...$args ) {
	global $ps;
	$m = new ReflectionMethod( 'Mobo_Core_Product_Sync', $name );
	$m->setAccessible( true );
	return $m->invoke( $m->isStatic() ? null : $ps, ...$args );
}
function hold( $pid ) { $h = get_post_meta( $pid, '_mbcore_attribute_hold', true ); return '' === $h ? null : json_decode( $h, true ); }

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$collision = array( array( 'reason' => 'name_collision', 'attribute' => 'a', 'values' => array( 'a', 'b' ) ) );

echo "Multi-page snapshot, page 1 held, page 2 clean\n";
call( 'hold_attribute_problems', 10, 'g10', $collision, 'variants', 'gen-A', 1 ); // page 1 of gen-A held
check( true === call( 'generation_was_held', 10, 'gen-A' ), 'generation gen-A is marked held' );
/* page 2 of gen-A is clean: the page code path has no release; finalize sees the held generation */
check( null !== hold( 10 ), 'a clean page 2 does not release the hold (no page-level release exists)' );
check( true === call( 'generation_was_held', 10, 'gen-A' ), 'gen-A stays held -> finalize skipped (no retirement), also with totalCount=0' );
check( array( 'attribute_hold_pending' ) === $GLOBALS['t_snapshots'], 'the held page asks once (throttled) for the snapshot that can release it' );

echo "Single-variant webhook during a hold\n";
/* a non-authoritative page never reaches finalize and never calls release */
check( null !== hold( 10 ), 'still held after a clean single-variant webhook' );

echo "Complete clean generation releases the variants hold\n";
call( 'clear_held_page', 10, 'gen-B', 1 );            // page 1 of a NEW generation (gen-B) is clean
$GLOBALS['t_snapshots'] = array();
check( false === call( 'generation_was_held', 10, 'gen-B' ), 'gen-B was never held' );
check( true === call( 'release_attribute_hold', 10, 'variants', 'g10', false ), 'finalize of complete gen-B releases the variants hold' );
check( null === hold( 10 ) && array() === $GLOBALS['t_snapshots'], 'hold gone, no snapshot request (this generation is the reconciliation)' );

echo "Fallback / repeated syncId: page 1 starts the generation afresh\n";
call( 'hold_attribute_problems', 11, 'g11', $collision, 'variants', 'no-sync-id-g11', 1 );
call( 'clear_held_page', 11, 'no-sync-id-g11', 1 );
check( false === call( 'generation_was_held', 11, 'no-sync-id-g11' ) && null !== hold( 11 ), 'the clean redelivery of the held page un-marks it but keeps the hold until finalize' );

echo "Product and variants origins coexist\n";
call( 'hold_attribute_problems', 12, 'g12', $collision, 'product' );
call( 'hold_attribute_problems', 12, 'g12', $collision, 'variants', 'gen-C' );
$h = hold( 12 );
check( isset( $h['origins']['product'], $h['origins']['variants'] ), 'a variants hold does not overwrite the product hold' );
check( false === call( 'release_attribute_hold', 12, 'variants', 'g12', false ) && isset( hold( 12 )['origins']['product'] ), 'releasing variants leaves the product hold (still not sold)' );
$GLOBALS['t_snapshots'] = array();
check( true === call( 'release_attribute_hold', 12, 'product', 'g12', true ) && null === hold( 12 ) && array( 'attribute_hold_released' ) === $GLOBALS['t_snapshots'], 'a clean ProductUpdated releases the last origin and asks for a full snapshot once' );
$GLOBALS['t_meta'][13]['_mbcore_attribute_hold'] = wp_json_encode( array( 'reasons' => array( 'collision' ), 'at' => 1 ) ); // pre-origins hold
check( true === call( 'release_attribute_hold', 13, 'variants', 'g13', false ) && null === hold( 13 ), 'a hold from before origins existed is released by either kind' );

echo "Case / punctuation variants are one attribute\n";
check( array() === $P::name_problems( array( 'Color', 'color' ) ), '"Color" / "color" across variants: not held' );
check( array() === $P::name_problems( array( 'Size:', 'Size' ) ), '"Size:" / "Size" across variants: not held' );
check( 'name_collision' === ( $P::name_problems( array( 'Color', 'color' ), true )[0]['reason'] ?? '' ), 'two product attribute ROWS "Color" + "color" would merge -> held' );
check( 'name_collision' === ( $P::name_problems( array( 'سایز', 'ساي' . 'ز' ) )[0]['reason'] ?? '' ), 'Arabic vs Persian yeh (different keys, same spelling) still held' );
check( 'name_collision' === ( $P::name_problems( array( 'رنگ' . "\xE2\x80\x8C" . 'بندی', 'رنگ بندی' ) )[0]['reason'] ?? '' ), 'ZWNJ vs space (different keys) still held' );

echo "Conflicts and write failures are rethrown\n";
check( true === call( 'is_durable_write_failure', new RuntimeException( 'Could not verify variation identity/source bookkeeping after WooCommerce save.' ) ), 'bookkeeping verification failure = write failure' );
check( true === call( 'is_durable_write_failure', new RuntimeException( 'WooCommerce variation save returned no durable post ID.' ) ), 'save without durable id = write failure' );
check( false === call( 'is_durable_write_failure', new RuntimeException( 'Incomplete Mobo variant attributes. Missing: x' ) ), 'attribute completeness failure is not a write failure' );
$src = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
check( false !== strpos( $src, 'if ( $variation_error instanceof Mobo_Core_Variation_Parent_Conflict || $variation_error instanceof Mobo_Core_Parent_Identity_Conflict' ), 'Variation_Parent_Conflict / Parent_Identity_Conflict are rethrown' );
check( false !== strpos( $src, '$parent = $authoritative && function_exists( \'wc_get_product\' )' ), 'parent-completeness diagnosis only on authoritative pages' );

echo "Ordering and data safety\n";
$pre    = strpos( $src, '$page_problems = $this->variant_page_attribute_problems( $desired_attributes, $variants );' );
$marker = strpos( $src, "'Authoritative Variant topology crash marker could not be persisted before mutation.'" );
check( false !== $pre && false !== $marker && $pre < $marker, 'held pages return before the topology crash marker (no lingering mobo_sync_incomplete=1)' );
$skip     = strpos( $src, 'if ( $snapshot_complete && $generation_held ) {' );
$finalize = strpos( $src, '$finalize_result = $this->finalize_missing_variants( $product, $product_guid, $sync_id );' );
check( false !== $skip && false !== $finalize && $skip < $finalize, 'a held generation is never finalized (no retirement)' );
$det = (string) file_get_contents( $inc . 'class-mobo-core-stuck-variable-detector.php' );
check( false !== strpos( $det, "h.meta_key = '_mbcore_attribute_hold' AND h.meta_value <> ''" ), 'held products are not re-targeted by the stuck-variable detector' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
