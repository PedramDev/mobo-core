<?php
/**
 * Standalone test (fix-attr-guard3-1122): a product that sold before the update must never get
 * stuck unsellable because of the new attribute hold.
 *  - simple-product path: a complete authoritative simple snapshot releases a variants hold;
 *  - a hold set from a delta requests a full snapshot (throttled 30 min); the snapshot's complete
 *    clean generation releases it; a clean delta during the hold re-requests (throttled);
 *  - product + variants holds: a clean ProductUpdated releases the product origin and requests
 *    the snapshot that can release the variants origin;
 *  - page 2 held, then page 1 redelivered: the generation stays held (no retirement, no release);
 *  - durable-write failures are a typed exception (incl. "Could not refresh variation mapping metadata.").
 *
 * Run: php tests-dev/attribute-guard3-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['t_meta']      = array();
$GLOBALS['t_snapshots'] = array();
function sanitize_title( $v ) { return trim( preg_replace( '/[^\p{L}\p{N}_-]+/u', '-', mb_strtolower( (string) $v, 'UTF-8' ) ), '-' ); }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function get_post_meta( $id, $k, $s = false ) { return $GLOBALS['t_meta'][ $id ][ $k ] ?? ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['t_meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['t_meta'][ $id ][ $k ] ); return true; }
class Mobo_Core_Problem_Report {
	public static function record( $c, $a = array() ) { return 'id'; }
	public static function resolve( $c, $k, $cid = 0 ) { return 1; }
}
class Mobo_Core_Revision_Recovery {
	public static function request_full_snapshot( $guid, $pid = 0, $reason = '', $rev = 0, $renew = false ) { $GLOBALS['t_snapshots'][] = $reason . ( $renew ? '+renew' : '' ); return true; }
}

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-variation-identity-policy.php';
require $inc . 'class-mobo-core-product-sync.php';
$ps = ( new ReflectionClass( 'Mobo_Core_Product_Sync' ) )->newInstanceWithoutConstructor();
function call( $name, ...$args ) {
	global $ps;
	$m = new ReflectionMethod( 'Mobo_Core_Product_Sync', $name );
	$m->setAccessible( true );
	return $m->invoke( $m->isStatic() ? null : $ps, ...$args );
}
function hold( $pid ) { $h = get_post_meta( $pid, '_mbcore_attribute_hold', true ); return '' === $h ? null : json_decode( $h, true ); }
function age_snapshot_request( $pid, $seconds ) {
	$h = hold( $pid );
	$h['snapshotRequestedAt'] = time() - $seconds;
	update_post_meta( $pid, '_mbcore_attribute_hold', json_encode( $h ) );
}

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$collision = array( array( 'reason' => 'delimiter', 'attribute' => 'a', 'values' => array( 'x|y' ) ) );
$src = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );

echo "1 simple-product path\n";
$simple_block = substr( $src, strpos( $src, '$authoritative_simple_snapshot = $topology_authoritative' ), 9000 );
$clear  = strpos( $simple_block, 'if ( ! $this->clear_seen_variants( $product_guid, $sync_id ) ) {' );
$rel    = strpos( $simple_block, "\$this->release_attribute_hold( \$product_id, 'variants', \$product_guid, false );" );
$return = strpos( $simple_block, "'شناسه قابل خرید محصول ساده بروزرسانی شد.'" );
check( false !== $clear && false !== $rel && false !== $return && $clear < $rel && $rel < $return, 'the authoritative simple snapshot releases a variants hold after clear_seen_variants (before its early return)' );
call( 'hold_attribute_problems', 20, 'g20', $collision, 'variants', 'gen-S', 1 );
check( false === call( 'generation_was_held', 20, 'gen-T' ) && true === call( 'release_attribute_hold', 20, 'variants', 'g20', false ) && null === hold( 20 ), 'a later clean simple snapshot (new generation) releases it: product sellable again' );

echo "2 delta hold -> requested snapshot -> release\n";
$GLOBALS['t_snapshots'] = array();
call( 'hold_attribute_problems', 21, 'g21', $collision, 'variants', '', 1 );   // hold from a delta (no sync id)
check( array( 'attribute_hold_pending+renew' ) === $GLOBALS['t_snapshots'], 'a delta hold requests a full snapshot (renewed)' );
call( 'hold_attribute_problems', 21, 'g21', $collision, 'variants', '', 1 );
check( 1 === count( $GLOBALS['t_snapshots'] ), 'throttled: a second delta hold within 30 min does not request again' );
check( false === call( 'request_hold_snapshot', 21, 'g21' ), 'a clean delta inside the 30 min window does not request again' );
age_snapshot_request( 21, 1801 );
check( true === call( 'request_hold_snapshot', 21, 'g21' ) && 2 === count( $GLOBALS['t_snapshots'] ), 'after 30 min a clean delta during the hold re-requests' );
check( false === call( 'generation_was_held', 21, 'snap-1' ) && true === call( 'release_attribute_hold', 21, 'variants', 'g21', false ) && null === hold( 21 ), 'the requested snapshot (complete clean generation) releases the hold' );
check( false !== strpos( $src, "\$this->request_hold_snapshot( \$product_id, \$product_guid );\n\t\t}" ) || false !== strpos( $src, "} else {\n\t\t\t/* A clean delta never releases a variants hold; it asks (throttled) for the\n\t\t\t * full snapshot that can. */\n\t\t\t\$this->request_hold_snapshot( \$product_id, \$product_guid );" ), 'a clean non-authoritative page during a hold calls request_hold_snapshot' );

echo "3 product + variants holds, clean ProductUpdated\n";
$GLOBALS['t_snapshots'] = array();
call( 'hold_attribute_problems', 22, 'g22', $collision, 'product' );
call( 'hold_attribute_problems', 22, 'g22', $collision, 'variants', 'gen-P', 1 );
check( array( 'attribute_hold_pending+renew' ) === $GLOBALS['t_snapshots'], 'an authoritative-page variants hold also requests the snapshot (guard4)' );
age_snapshot_request( 22, 1801 );
check( false === call( 'release_attribute_hold', 22, 'product', 'g22', true ), 'a clean ProductUpdated leaves the variants origin (still held) ...' );
check( 2 === count( $GLOBALS['t_snapshots'] ), '... and requests the full snapshot that can release it' );
check( true === call( 'release_attribute_hold', 22, 'variants', 'g22', false ) && null === hold( 22 ), 'the snapshot releases the rest: sellable without manual Repair' );

echo "4 page 2 held, page 1 redelivered\n";
call( 'hold_attribute_problems', 23, 'g23', $collision, 'variants', 'gen-M', 2 );
call( 'clear_held_page', 23, 'gen-M', 1 );                                   // page 1 retried / redelivered, clean
check( true === call( 'generation_was_held', 23, 'gen-M' ), 'page 1 does not erase page 2\'s held mark: no finalize (no retirement), no release' );
call( 'clear_held_page', 23, 'gen-M', 2 );                                   // page 2 redelivered clean
check( false === call( 'generation_was_held', 23, 'gen-M' ) && null !== hold( 23 ), 'only the clean redelivery of page 2 clears it (hold stays until finalize)' );
update_post_meta( 24, '_mbcore_attribute_hold', json_encode( array( 'origins' => array( 'variants' => array( 'reasons' => array( 'x' ), 'at' => 1 ) ), 'heldSyncIds' => array( 'old-gen' ) ) ) );
call( 'clear_held_page', 24, 'old-gen', 1 );
check( false === call( 'generation_was_held', 24, 'old-gen' ), 'a previous-format generation mark (heldSyncIds = page 0) is cleared by a clean page 1 (guard4)' );
$skip = strpos( $src, 'if ( $snapshot_complete && $generation_held ) {' );
$fin  = strpos( $src, '$finalize_result = $this->finalize_missing_variants( $product, $product_guid, $sync_id );' );
check( false !== $skip && false !== $fin && $skip < $fin, 'finalize consults the per-page held marks first' );

echo "5 typed write failure\n";
check( class_exists( 'Mobo_Core_Variation_Write_Failure' ) && is_subclass_of( 'Mobo_Core_Variation_Write_Failure', 'RuntimeException' ), 'Mobo_Core_Variation_Write_Failure exists (RuntimeException subclass)' );
check( true === call( 'is_durable_write_failure', new Mobo_Core_Variation_Write_Failure( 'anything' ) ), 'the typed exception is a write failure whatever its message' );
check( true === call( 'is_durable_write_failure', new RuntimeException( 'Could not refresh variation mapping metadata.' ) ), '"Could not refresh variation mapping metadata." is a write failure' );
check( false !== strpos( $src, "throw new Mobo_Core_Variation_Write_Failure( 'Could not refresh variation mapping metadata.' );" ) && 0 === substr_count( $src, "throw new RuntimeException( 'Could not verify variation identity/source bookkeeping after WooCommerce save.' );" ), 'upsert_variation throws the typed failure' );
check( false === call( 'is_durable_write_failure', new RuntimeException( 'Incomplete Mobo variant attributes. Missing: x' ) ), 'an attribute completeness failure is not a write failure' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
