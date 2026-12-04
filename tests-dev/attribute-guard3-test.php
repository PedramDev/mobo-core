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
 * Updated for the attribute-hold redesign (fix-attr-hold-redesign-1122): no page marks; a held
 * page taints its generation, held events never ask, the cron recheck asks with backoff, a complete
 * clean generation records a pending release that completes once the completion marker is clear.
 *
 * Run: php tests-dev/attribute-guard3-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['t_meta']      = array();
$GLOBALS['t_snapshots'] = array();
function sanitize_title( $v ) { return trim( preg_replace( '/[^\p{L}\p{N}_-]+/u', '-', mb_strtolower( (string) $v, 'UTF-8' ) ), '-' ); }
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
	public static function resolve( $c, $k, $cid = 0 ) { return 1; }
}
class Mobo_Core_Revision_Recovery {
	public static function request_full_snapshot( $guid, $pid = 0, $reason = '', $rev = 0, $renew = false, $renew_after = 1800 ) { $GLOBALS['t_snapshots'][] = $reason . ( $renew ? '+renew' : '' ) . ( $rev > 0 ? '@' . $rev : '' ); return true; }
}

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-variation-identity-policy.php';
require $inc . 'class-mobo-core-product-sync.php';
require $inc . 'class-mobo-core-attribute-hold.php';
$H  = 'Mobo_Core_Attribute_Hold';
$ps = ( new ReflectionClass( 'Mobo_Core_Product_Sync' ) )->newInstanceWithoutConstructor();
function call( $name, ...$args ) {
	global $ps;
	$m = new ReflectionMethod( 'Mobo_Core_Product_Sync', $name );
	$m->setAccessible( true );
	return $m->invoke( $m->isStatic() ? null : $ps, ...$args );
}
function hold( $pid ) { $h = get_post_meta( $pid, '_mbcore_attribute_hold', true ); return '' === $h ? null : json_decode( $h, true ); }
function make_due( $pid ) {
	$h = hold( $pid );
	$h['recheckDueAt'] = time() - 1;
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
$simple_block = substr( $src, strpos( $src, '$authoritative_simple_snapshot = $topology_authoritative' ), 12000 ); /* 10.34.85: wider window */
$clear  = strpos( $simple_block, 'if ( ! $this->clear_seen_variants( $product_guid, $sync_id ) ) {' );
$pend   = strpos( $simple_block, "Mobo_Core_Attribute_Hold::generation_completed( \$product_id, array( 'syncId' => \$sync_id, 'tainted' => false, 'retirementHeld' => false, 'revision' => \$source_revision, 'evidence' => 'ok', 'adminScope' =>" );
$marker = strpos( $simple_block, "persist_post_meta_verified( \$product_id, 'mobo_sync_incomplete', '0' )" );
$rel    = strpos( $simple_block, 'Mobo_Core_Attribute_Hold::maybe_release( $product_id, $product_guid );' );
$return = strpos( $simple_block, "'شناسه قابل خرید محصول ساده بروزرسانی شد.'" );
check( false !== $clear && false !== $pend && false !== $marker && false !== $rel && false !== $return && $clear < $pend && $pend < $marker && $marker < $rel && $rel < $return, 'the authoritative simple snapshot records the release, then releases after the completion marker (before its early return)' );
call( 'hold_attribute_problems', 20, 'g20', $collision, 'variants', 'gen-S', 10 );
update_post_meta( 20, 'mobo_sync_incomplete', '0' );
check( true === $H::generation_finalizable( 20, 'gen-T' ) && 'release' === $H::generation_completed( 20, array( 'syncId' => 'gen-T', 'evidence' => 'ok', 'revision' => 11 ) ) && true === $H::maybe_release( 20, 'g20' ) && null === hold( 20 ), 'a later clean simple snapshot (new generation) releases it: product sellable again' );

echo "2 delta hold -> recheck -> release\n";
$GLOBALS['t_snapshots'] = array();
call( 'hold_attribute_problems', 21, 'g21', $collision, 'variants', '', 700 );   // hold from a delta (no sync id), revision 700
check( array() === $GLOBALS['t_snapshots'] && hold( 21 )['recheckDueAt'] >= time() + 1700, 'a held delta never asks itself; the first recheck is due in 30 min' );
call( 'hold_attribute_problems', 21, 'g21', $collision, 'variants', '', 700 );
check( array() === $GLOBALS['t_snapshots'], 'a second held delta does not ask either' );
make_due( 21 );
check( true === $H::request_recheck( 21, hold( 21 ) ) && array( 'attribute_hold_recheck+renew@700' ) === $GLOBALS['t_snapshots'], 'the due recheck asks for a renewed full snapshot at the held revision' );
check( 1 === hold( 21 )['backoffStep'] && hold( 21 )['recheckDueAt'] >= time() + 3500, 'next recheck backed off to 1 h' );
$H::note_clean_page( 21, 'snap-1', 1, true, true );
update_post_meta( 21, 'mobo_sync_incomplete', '0' );
check( 'request_again' === $H::generation_completed( 21, array( 'syncId' => 'snap-1', 'revision' => 650 ) ) && null !== hold( 21 ), 'an answer older than the held delta never releases it (ask again)' );
check( 'release' === $H::generation_completed( 21, array( 'syncId' => 'snap-1', 'revision' => 700 ) ) && true === $H::maybe_release( 21, 'g21' ) && null === hold( 21 ), 'the requested snapshot (complete clean generation) releases the hold' );
check( false !== strpos( $src, "if ( ( ! \$topology_authoritative || \$page_multi_unnumbered ) && Mobo_Core_Attribute_Hold::exists( \$product_id ) ) {" ) && false !== strpos( $src, 'Mobo_Core_Attribute_Hold::clean_event( $product_id );' ), 'a clean non-authoritative page (or an unnumbered multi-page one) during a hold is a clean event (recheck within minutes)' );

echo "3 product + variants holds, clean ProductUpdated\n";
$GLOBALS['t_snapshots'] = array();
call( 'hold_attribute_problems', 22, 'g22', $collision, 'product' );
call( 'hold_attribute_problems', 22, 'g22', $collision, 'variants', 'gen-P', 5 );
check( array() === $GLOBALS['t_snapshots'] && hold( 22 )['recheckDueAt'] > time(), 'authoritative and product holds schedule the recheck (never ask themselves)' );
check( false === $H::product_clean( 22, 'g22' ) && isset( hold( 22 )['origins']['variants'] ) && ! isset( hold( 22 )['origins']['product'] ), 'a clean ProductUpdated releases the product origin, the variants origin stays ...' );
check( hold( 22 )['recheckDueAt'] <= time() + $H::CLEAN_DELAY, '... and the recheck that can release it is due within minutes' );
$H::note_clean_page( 22, 'gen-Q', 1, false, false );
$H::note_clean_page( 22, 'gen-Q', 2, true, false );
update_post_meta( 22, 'mobo_sync_incomplete', '0' );
check( 'release' === $H::generation_completed( 22, array( 'syncId' => 'gen-Q' ) ) && true === $H::maybe_release( 22, 'g22' ) && null === hold( 22 ), 'the snapshot releases the rest: sellable without manual Repair' );

echo "4 page 2 held, page 1 redelivered\n";
call( 'hold_attribute_problems', 23, 'g23', $collision, 'variants', 'gen-M', 5 );
$H::note_clean_page( 23, 'gen-M', 1, false, false );                        // page 1 retried / redelivered, clean
$H::note_clean_page( 23, 'gen-M', 2, true, false );                         // page 2 redelivered clean
check( false === $H::generation_finalizable( 23, 'gen-M' ) && null !== hold( 23 ), 'a generation with a held page is never finalized, whatever is redelivered (no retirement, no release)' );
update_post_meta( 24, '_mbcore_attribute_hold', json_encode( array( 'origins' => array( 'variants' => array( 'reasons' => array( 'x' ), 'at' => 1 ) ), 'heldSyncIds' => array( 'old-gen' ), 'heldPages' => array( 'gen-N' => array( 2 ) ) ) ) );
$H::read( 24 );
check( false === $H::generation_finalizable( 24, 'old-gen' ) && false === $H::generation_finalizable( 24, 'gen-N' ) && ! isset( hold( 24 )['heldPages'] ), 'reading an intermediate-build hold turns its page marks into taints (never finalized, never expire)' );
$skip = strpos( $src, '$attribute_hold_generation = ! Mobo_Core_Attribute_Hold::generation_finalizable( $product_id, $sync_id, $source_revision );' );
$fin  = strpos( $src, '$finalize_result = $this->finalize_missing_variants( $product, $product_guid, $sync_id );' );
check( false !== $skip && false !== $fin && $skip < $fin, 'finalize consults the generation taint first' );

echo "5 typed write failure\n";
check( class_exists( 'Mobo_Core_Variation_Write_Failure' ) && is_subclass_of( 'Mobo_Core_Variation_Write_Failure', 'RuntimeException' ), 'Mobo_Core_Variation_Write_Failure exists (RuntimeException subclass)' );
check( true === call( 'is_durable_write_failure', new Mobo_Core_Variation_Write_Failure( 'anything' ) ), 'the typed exception is a write failure whatever its message' );
check( true === call( 'is_durable_write_failure', new RuntimeException( 'Could not refresh variation mapping metadata.' ) ), '"Could not refresh variation mapping metadata." is a write failure' );
check( false !== strpos( $src, "throw new Mobo_Core_Variation_Write_Failure( 'Could not refresh variation mapping metadata.' );" ) && 0 === substr_count( $src, "throw new RuntimeException( 'Could not verify variation identity/source bookkeeping after WooCommerce save.' );" ), 'upsert_variation throws the typed failure' );
check( false === call( 'is_durable_write_failure', new RuntimeException( 'Incomplete Mobo variant attributes. Missing: x' ) ), 'an attribute completeness failure is not a write failure' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
