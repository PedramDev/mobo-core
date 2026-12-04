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
 * Updated for the attribute-hold redesign (fix-attr-hold-redesign-1122): generation taints,
 * page ledger, release-pending + release after the completion marker, recheck by cron.
 *
 * Run: php tests-dev/attribute-guard2-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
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
if ( ! function_exists( 'wp_slash' ) ) { function wp_slash( $v ) { return is_string( $v ) ? addslashes( $v ) : $v; } }
function update_post_meta( $id, $k, $v, $prev = '' ) { $v = is_string( $v ) ? stripslashes( $v ) : $v; /* like WordPress update_metadata(): the value is unslashed, the previous value is matched raw */ if ( '' !== $prev && ( $GLOBALS['t_meta'][ $id ][ $k ] ?? null ) !== $prev ) { return false; } $GLOBALS['t_meta'][ $id ][ $k ] = $v; return true; }
function add_post_meta( $id, $k, $v, $unique = false ) { $v = is_string( $v ) ? stripslashes( $v ) : $v; if ( $unique && isset( $GLOBALS['t_meta'][ $id ][ $k ] ) ) { return false; } $GLOBALS['t_meta'][ $id ][ $k ] = $v; return true; }
function wp_cache_delete( $id, $g = '' ) { return true; }
function delete_post_meta( $id, $k, $v = '' ) { $v = is_string( $v ) ? stripslashes( $v ) : $v; if ( '' !== $v && ( $GLOBALS['t_meta'][ $id ][ $k ] ?? null ) !== $v ) { return false; } unset( $GLOBALS['t_meta'][ $id ][ $k ] ); return true; }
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
require $inc . 'class-mobo-core-attribute-hold.php';
$H  = 'Mobo_Core_Attribute_Hold';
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
call( 'hold_attribute_problems', 10, 'g10', $collision, 'variants', 'gen-A', 100 ); // page 1 of gen-A held
check( false === $H::generation_finalizable( 10, 'gen-A' ), 'generation gen-A is tainted' );
$H::note_clean_page( 10, 'gen-A', 2, true, false );                                // page 2 of gen-A is clean (last)
check( null !== hold( 10 ), 'a clean page 2 does not release the hold (no page-level release exists)' );
check( false === $H::generation_finalizable( 10, 'gen-A' ), 'gen-A stays tainted -> never finalized (no retirement), also with totalCount=0' );
check( array() === $GLOBALS['t_snapshots'] && hold( 10 )['recheckDueAt'] > time(), 'a held page never asks itself: the recheck is scheduled (cron, backoff)' );

echo "Single-variant webhook during a hold\n";
$H::clean_event( 10 );                                                               // clean delta
check( null !== hold( 10 ) && hold( 10 )['recheckDueAt'] <= time() + $H::CLEAN_DELAY, 'still held after a clean single-variant webhook; the recheck is due within minutes' );

echo "Complete clean generation releases the variants hold\n";
$H::note_clean_page( 10, 'gen-B', 1, true, true );                                 // NEW generation gen-B, one page, clean
$GLOBALS['t_snapshots'] = array();
check( true === $H::generation_finalizable( 10, 'gen-B' ), 'gen-B was never tainted' );
check( 'release' === $H::generation_completed( 10, array( 'syncId' => 'gen-B', 'revision' => 200 ) ) && null !== hold( 10 ), 'finalize of complete gen-B records a pending release (the hold stays until the completion marker is clear)' );
update_post_meta( 10, 'mobo_sync_incomplete', '1' );
check( false === $H::maybe_release( 10, 'g10' ) && null !== hold( 10 ), 'not while the completion marker is set' );
update_post_meta( 10, 'mobo_sync_incomplete', '0' );
check( true === $H::maybe_release( 10, 'g10' ) && null === hold( 10 ) && array() === $GLOBALS['t_snapshots'], 'released once the marker is clear; no snapshot request (this generation is the reconciliation)' );
check( false === $H::generation_finalizable( 10, 'gen-A' ), 'the release does not wipe the taint of gen-A (a late page of it still never finalizes)' );

echo "Fallback syncId: the taint lifts only after a clean pass over all pages\n";
call( 'hold_attribute_problems', 11, 'g11', $collision, 'variants', 'no-sync-id-g11', 100 );
$H::note_clean_page( 11, 'no-sync-id-g11', 1, false, false );
check( false === $H::generation_finalizable( 11, 'no-sync-id-g11' ), 'one clean page after the problem: still tainted' );
$H::note_clean_page( 11, 'no-sync-id-g11', 2, true, false );
check( true === $H::generation_finalizable( 11, 'no-sync-id-g11' ) && null !== hold( 11 ), 'pages 1..2 clean since the problem: the generation may finalize again (the hold stays until released)' );

echo "Product and variants origins coexist\n";
call( 'hold_attribute_problems', 12, 'g12', $collision, 'product' );
call( 'hold_attribute_problems', 12, 'g12', $collision, 'variants', 'gen-C' );
$h = hold( 12 );
check( isset( $h['origins']['product'], $h['origins']['variants'] ), 'a variants hold does not overwrite the product hold' );
$H::note_clean_page( 12, 'gen-D', 1, true, true );
update_post_meta( 12, 'mobo_sync_incomplete', '0' );
check( 'release' === $H::generation_completed( 12, array( 'syncId' => 'gen-D' ) ) && false === $H::maybe_release( 12, 'g12' ) && isset( hold( 12 )['origins']['product'] ), 'a clean generation leaves the product hold (still not sold)' );
check( true === $H::product_clean( 12, 'g12' ) && null === hold( 12 ), 'the clean ProductUpdated then releases the product origin and completes the pending variants release' );
$GLOBALS['t_snapshots'] = array();
call( 'hold_attribute_problems', 14, 'g14', $collision, 'product' );
check( true === $H::product_clean( 14, 'g14' ) && null === hold( 14 ) && array( 'attribute_hold_released' ) === $GLOBALS['t_snapshots'], 'a clean ProductUpdated releases a product-only hold and asks for a full snapshot once' );
$GLOBALS['t_meta'][13]['_mbcore_attribute_hold'] = wp_json_encode( array( 'reasons' => array( 'collision' ), 'at' => 1 ) ); // pre-origins hold
check( false === $H::product_clean( 13, 'g13' ) && isset( hold( 13 )['origins']['variants'] ), 'a hold from an older build is a variants hold: a clean ProductUpdated never releases it' );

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
$pre    = strpos( $src, '$page_problems     = $this->variant_page_attribute_problems( $desired_attributes, $variants );' );
$marker = strpos( $src, "'Authoritative Variant topology crash marker could not be persisted before mutation.'" );
check( false !== $pre && false !== $marker && $pre < $marker, 'held pages return before the topology crash marker (no lingering mobo_sync_incomplete=1)' );
$skip     = strpos( $src, '$attribute_hold_generation = ! Mobo_Core_Attribute_Hold::generation_finalizable( $product_id, $sync_id, $source_revision );' );
$finalize = strpos( $src, '$finalize_result = $this->finalize_missing_variants( $product, $product_guid, $sync_id );' );
check( false !== $skip && false !== $finalize && $skip < $finalize, 'a held generation is never finalized (no retirement)' );
$det = (string) file_get_contents( $inc . 'class-mobo-core-stuck-variable-detector.php' );
check( false !== strpos( $det, "h.meta_key = '_mbcore_attribute_hold' AND h.meta_value <> ''" ), 'held products are not re-targeted by the stuck-variable detector' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
