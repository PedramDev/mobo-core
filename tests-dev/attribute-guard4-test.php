<?php
/**
 * Standalone test (fix-attr-guard4-1122): attribute-hold page marks can never block a product forever,
 * every remaining variants hold asks for the snapshot that can release it, and the release follows
 * the final completion writes.
 *  - the clean authoritative LAST page drops marks of pages beyond it (fallback syncId, fewer pages);
 *  - a clean page 1 (or a clean last page) clears a previous-format page-0 mark;
 *  - marks older than 7 days are dropped (heldPagesAt, else the variants origin time);
 *  - an authoritative-page hold and a clean ProductUpdated with only a variants origin request a
 *    snapshot (throttled 30 min);
 *  - the simple-path and variable-finalize releases run after the watermark / Product Map /
 *    completion marker writes.
 *
 * Run: php tests-dev/attribute-guard4-test.php   (PHP 7.4 and 8.x)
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
	public static function request_full_snapshot( $guid, $pid = 0, $reason = '', $rev = 0, $renew = false ) { $GLOBALS['t_snapshots'][] = $guid . ':' . $reason . ( $renew ? '+renew' : '' ); return true; }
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
function set_hold( $pid, $h ) { update_post_meta( $pid, '_mbcore_attribute_hold', json_encode( $h ) ); }

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$collision = array( array( 'reason' => 'delimiter', 'attribute' => 'a', 'values' => array( 'x|y' ) ) );
$src       = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$day       = 86400;

echo "1 fallback syncId: stale marks beyond the last page\n";
$fb = 'no-sync-id-g30';
call( 'hold_attribute_problems', 30, 'g30', $collision, 'variants', $fb, 3 );   // page 3 of 3 held
call( 'clear_held_page', 30, $fb, 1, false );                                  // later snapshot: page 1 of 2, clean
check( true === call( 'generation_was_held', 30, $fb ), 'a clean non-last page 1 keeps the page-3 mark' );
call( 'clear_held_page', 30, $fb, 2, true );                                   // page 2 is now the LAST page, clean
check( false === call( 'generation_was_held', 30, $fb ), 'the clean last page 2 drops the page-3 mark: finalize can complete and release' );
check( null !== hold( 30 ) && isset( hold( 30 )['origins']['variants'] ), 'dropping marks never releases the hold itself (only finalize does)' );
check( array() === hold( 30 )['heldPages'] && array() === hold( 30 )['heldPagesAt'], 'heldPages and heldPagesAt are emptied together' );
call( 'hold_attribute_problems', 31, 'g31', $collision, 'variants', 'gen-L', 1 );
call( 'clear_held_page', 31, 'gen-L', 2, true );
check( true === call( 'generation_was_held', 31, 'gen-L' ), 'the clean last page never drops a mark BELOW it (held page 1 stays held)' );
call( 'hold_attribute_problems', 32, 'g32', $collision, 'variants', 'gen-M', 2 );
call( 'hold_attribute_problems', 32, 'g32', $collision, 'variants', 'gen-M', 4 );
call( 'clear_held_page', 32, 'gen-M', 3, true );
check( array( 2 ) === hold( 32 )['heldPages']['gen-M'], 'last page 3: page 4 dropped, page 2 kept' );
call( 'clear_held_page', 32, 'other-gen', 3, true );
check( array( 2 ) === hold( 32 )['heldPages']['gen-M'], 'a last page of another generation touches no mark of this one' );

echo "2 previous-format page-0 mark\n";
set_hold( 33, array( 'origins' => array( 'variants' => array( 'reasons' => array( 'x' ), 'at' => time() ) ), 'heldSyncIds' => array( 'old-gen' ) ) );
call( 'clear_held_page', 33, 'old-gen', 2, false );
check( true === call( 'generation_was_held', 33, 'old-gen' ), 'a clean non-last page 2 keeps the page-0 mark' );
call( 'clear_held_page', 33, 'old-gen', 1, false );
check( false === call( 'generation_was_held', 33, 'old-gen' ), 'a clean page 1 clears the page-0 mark' );
set_hold( 34, array( 'origins' => array( 'variants' => array( 'reasons' => array( 'x' ), 'at' => time() ) ), 'heldSyncIds' => array( 'old-gen' ) ) );
call( 'clear_held_page', 34, 'old-gen', 3, true );
check( false === call( 'generation_was_held', 34, 'old-gen' ), 'a clean last page clears the page-0 mark too' );

echo "3 marks age out after 7 days\n";
call( 'hold_attribute_problems', 35, 'g35', $collision, 'variants', 'gen-A', 2 );
$h = hold( 35 );
check( isset( $h['heldPagesAt']['gen-A'] ) && abs( time() - $h['heldPagesAt']['gen-A'] ) < 5, 'marking a page stores its time (heldPagesAt)' );
$h['heldPagesAt']['gen-A'] = time() - 6 * $day;
set_hold( 35, $h );
check( true === call( 'generation_was_held', 35, 'gen-A' ), 'a 6-day-old mark still blocks finalize' );
$h['heldPagesAt']['gen-A'] = time() - 7 * $day - 60;
set_hold( 35, $h );
check( false === call( 'generation_was_held', 35, 'gen-A' ), 'a mark older than 7 days no longer blocks finalize' );
check( isset( hold( 35 )['origins']['variants'] ), 'aging a mark out never releases the hold itself' );
set_hold( 36, array( 'origins' => array( 'variants' => array( 'reasons' => array( 'x' ), 'at' => time() - 8 * $day ) ), 'heldPages' => array( 'gen-B' => array( 1 ) ) ) );
check( false === call( 'generation_was_held', 36, 'gen-B' ), 'a guard3 mark (no heldPagesAt) ages by the variants origin time' );
set_hold( 37, array( 'origins' => array( 'variants' => array( 'reasons' => array( 'x' ), 'at' => time() - 8 * $day ) ), 'heldSyncIds' => array( 'old-gen' ) ) );
check( false === call( 'generation_was_held', 37, 'old-gen' ), 'an old previous-format page-0 mark ages out as well' );
call( 'hold_attribute_problems', 38, 'g38', $collision, 'variants', 'gen-C', 1 );
$h = hold( 38 );
$h['heldPagesAt']['gen-C'] = time() - 8 * $day;
set_hold( 38, $h );
call( 'hold_attribute_problems', 38, 'g38', $collision, 'variants', 'gen-C', 1 );   // the page is still broken: re-held
check( true === call( 'generation_was_held', 38, 'gen-C' ), 'a page that is still broken is re-marked with a fresh time' );

echo "4 every remaining variants hold asks for a snapshot (throttled)\n";
$GLOBALS['t_snapshots'] = array();
call( 'hold_attribute_problems', 40, 'g40', $collision, 'variants', 'gen-P', 1 );   // authoritative page hold
check( array( 'g40:attribute_hold_pending+renew' ) === $GLOBALS['t_snapshots'], 'a hold set by an authoritative page requests a full snapshot' );
call( 'hold_attribute_problems', 40, 'g40', $collision, 'variants', 'gen-P', 2 );
check( 1 === count( $GLOBALS['t_snapshots'] ), 'throttled: the next held page within 30 min does not request again' );
$h = hold( 40 );
$h['snapshotRequestedAt'] = time() - 1801;
set_hold( 40, $h );
check( false === call( 'release_attribute_hold', 40, 'product', 'g40', true ), 'a clean ProductUpdated with only a variants origin releases nothing ...' );
check( array( 'g40:attribute_hold_pending+renew', 'g40:attribute_hold_pending+renew' ) === $GLOBALS['t_snapshots'], '... but asks for the snapshot that can (the early `! $touched` return)' );
check( false === call( 'release_attribute_hold', 40, 'product', 'g40', true ) && 2 === count( $GLOBALS['t_snapshots'] ), 'a second clean ProductUpdated within 30 min: throttled' );
check( true === call( 'release_attribute_hold', 40, 'variants', 'g40', false ) && null === hold( 40 ) && 2 === count( $GLOBALS['t_snapshots'] ), 'the complete generation releases it without another request (no loop)' );
call( 'hold_attribute_problems', 41, 'g41', $collision, 'product' );
$GLOBALS['t_snapshots'] = array();
check( false === call( 'release_attribute_hold', 41, 'variants', 'g41', false ) && array() === $GLOBALS['t_snapshots'], 'a product-only hold requests no hold snapshot (a ProductUpdated releases it)' );
check( false === call( 'release_attribute_hold', 42, 'product', 'g42', true ) && array() === $GLOBALS['t_snapshots'], 'no hold at all: no request' );
$pre = substr( $src, strpos( $src, '$page_problems = $this->variant_page_attribute_problems( $desired_attributes, $variants );' ), 2600 );
check( false !== strpos( $pre, "\$this->clear_held_page( \$product_id, \$sync_id, \$page_number, \$page_is_last );" ) && false !== strpos( $pre, '$page_is_last = null === $is_last_page ? ! $this->to_bool( $has_more ) : $this->to_bool( $is_last_page );' ), 'the clean authoritative page tells clear_held_page whether it is the last page' );

echo "5 release after the final completion writes\n";
$simple = substr( $src, strpos( $src, '$authoritative_simple_snapshot = $topology_authoritative' ), 9000 );
$s_flag = strpos( $simple, '$simple_release_hold = ! $this->generation_was_held( $product_id, $sync_id );' );
$s_wm   = strpos( $simple, "persist_ordering_watermarks( \$product_id, 'variant', \$source_version, \$source_revision, true )" );
$s_map  = strpos( $simple, 'if ( ! $this->upsert_product_map( $product_guid, $product_id, false ) ) {' );
$s_done = strpos( $simple, "persist_post_meta_verified( \$product_id, 'mobo_sync_incomplete', '0' )" );
$s_rel  = strpos( $simple, "\$this->release_attribute_hold( \$product_id, 'variants', \$product_guid, false );" );
check( false !== $s_flag && false !== $s_wm && false !== $s_map && false !== $s_done && false !== $s_rel && $s_flag < $s_wm && $s_wm < $s_map && $s_map < $s_done && $s_done < $s_rel, 'simple path: decided after the page check, released after watermark -> Product Map -> completion marker' );
check( false !== strpos( substr( $simple, $s_rel - 200, 200 ), 'if ( ! empty( $simple_release_hold ) ) {' ), 'simple path: the release is guarded by the decision flag' );
$fin_at  = strpos( $src, '$finalize_result = $this->finalize_missing_variants( $product, $product_guid, $sync_id );' );
$fin_end = strpos( $src, "'Authoritative variation seen-set could not be cleared durably after finalization; event will retry idempotently.'", $fin_at );
$fin     = substr( $src, $fin_at, $fin_end - $fin_at );
check( false === strpos( $fin, 'release_attribute_hold(' ) && false !== strpos( $fin, '$release_variants_hold = ! $generation_held;' ), 'variable finalize only decides; it does not release' );
$tail_at = strpos( $src, '/* Ordering evidence is part of the completion commit.', $fin_end );
$tail    = substr( $src, $tail_at, 2600 );
$t_wm    = strpos( $tail, "persist_ordering_watermarks( \$product_id, 'variant', \$source_version, \$source_revision, true )" );
$t_map   = strpos( $tail, 'if ( ! $this->upsert_product_map( $product_guid, $product_id, false ) ) {' );
$t_done  = strpos( $tail, "persist_post_meta_verified( \$product_id, 'mobo_sync_incomplete', '0' )" );
$t_rel   = strpos( $tail, "if ( ! empty( \$release_variants_hold ) ) {\n\t\t\t\t\$this->release_attribute_hold( \$product_id, 'variants', \$product_guid, false );" );
check( false !== $tail_at && false !== $t_wm && false !== $t_map && false !== $t_done && false !== $t_rel && $t_wm < $t_map && $t_map < $t_done && $t_done < $t_rel, 'variable path: released after watermark -> Product Map -> completion marker on the last page' );
$defer = strpos( $src, 'if ( ! empty( $release_variants_hold ) && ( $skipped > 0 || ! $is_last_page ) ) {' );
$defer_ret = strpos( $src, 'if ( $skipped > 0 || $authoritative_snapshot_incomplete ) {' );
check( false !== $defer && false !== $defer_ret && $defer < $defer_ret && $defer_ret < $tail_at && false !== strpos( substr( $src, $defer, 400 ), '$this->request_hold_snapshot( $product_id, $product_guid );' ), 'a finalized generation that cannot reach the completion writes keeps the hold and requests the snapshot' );
check( 3 === substr_count( $src, '$this->release_attribute_hold(' ), 'still exactly three release call sites (simple, variable, ProductUpdated)' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
