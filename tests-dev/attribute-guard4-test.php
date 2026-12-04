<?php
/**
 * Standalone test (fix-attr-guard4-1122, rewritten for fix-attr-hold-redesign-1122).
 *
 * guard4 tried to un-stick per-page held marks (drop marks above the last page, clear page 0,
 * age marks out after 7 days). The redesign removes per-page marks: a held page TAINTS its
 * generation; a tainted generation is never finalized and its taint never ages out; the shared
 * fallback syncId is untainted only by a clean pass over all its pages. This file keeps guard4's
 * scenarios and checks the redesigned answers:
 *  - fallback syncId, held page 3, the snapshot later has 2 pages: a clean pass over pages 1..2
 *    lifts the taint (never stuck), a partial pass does not;
 *  - previous-format marks (heldSyncIds / page 0 / heldPages) become taints, not cleared by a page;
 *  - no age-out: an old taint still blocks finalize (the 7-day TTL let finalize retire a held page);
 *  - every variants/product hold has a scheduled recheck; a clean ProductUpdated with only a
 *    variants origin makes it due within minutes (no `! $touched` dead end);
 *  - the release runs after the watermark / Product Map / completion marker writes, on the last
 *    page, the next delivery or the cron sweep.
 *
 * Run: php tests-dev/attribute-guard4-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['t_meta']      = array();
$GLOBALS['t_snapshots'] = array();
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
	public static $resolved = array();
	public static function record( $c, $a = array() ) { return 'id'; }
	public static function resolve( $c, $k, $cid = 0 ) { self::$resolved[] = $k; return 1; }
}
class Mobo_Core_Revision_Recovery {
	public static function request_full_snapshot( $guid, $pid = 0, $reason = '', $rev = 0, $renew = false, $renew_after = 1800 ) { $GLOBALS['t_snapshots'][] = $guid . ':' . $reason; return true; }
}

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-attribute-hold.php';
$H = 'Mobo_Core_Attribute_Hold';
function hold( $pid ) { $h = get_post_meta( $pid, '_mbcore_attribute_hold', true ); return '' === $h ? null : json_decode( $h, true ); }

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$collision = array( array( 'reason' => 'delimiter', 'attribute' => 'a', 'values' => array( 'x|y' ) ) );
$src       = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );

echo "1 fallback syncId: held page 3, the snapshot later has 2 pages\n";
$fb = 'no-sync-id-g30';
$H::hold( 30, 'g30', $collision, 'variants', $fb, 10 );                      // page 3 of 3 held
$H::note_clean_page( 30, $fb, 1, false, false );                              // later snapshot: page 1 of 2, clean
check( false === $H::generation_finalizable( 30, $fb ), 'a clean page 1 alone keeps the generation tainted' );
$H::note_clean_page( 30, $fb, 2, true, false );                               // page 2 is now the LAST page, clean
check( true === $H::generation_finalizable( 30, $fb ), 'a clean pass over pages 1..2 lifts the taint: finalize can complete and release (never stuck)' );
check( null !== hold( 30 ) && isset( hold( 30 )['origins']['variants'] ), 'lifting a taint never releases the hold itself (only a complete generation does)' );
$H::hold( 30, 'g30', $collision, 'variants', $fb, 11 );                       // problem again
check( false === $H::generation_finalizable( 30, $fb ) && array() === ( $H::ledger( 30 )[ $fb ]['pages'] ?? array() ), 'a new problem re-taints and restarts the clean pass' );
$H::hold( 31, 'g31', $collision, 'variants', 'gen-L', 10 );
$H::note_clean_page( 31, 'gen-L', 1, false, false );
$H::note_clean_page( 31, 'gen-L', 2, true, false );
check( false === $H::generation_finalizable( 31, 'gen-L' ), 'a real syncId stays tainted whatever is redelivered (a new generation is needed)' );

echo "2 previous-format marks become taints\n";
update_post_meta( 33, '_mbcore_attribute_hold', json_encode( array( 'origins' => array( 'variants' => array( 'reasons' => array( 'x' ), 'at' => time() ) ), 'heldSyncIds' => array( 'old-gen' ), 'heldPages' => array( 'gen-P' => array( 0, 2 ) ), 'heldPagesAt' => array( 'gen-P' => time() - 9 * DAY_IN_SECONDS ) ) ) );
$H::read( 33 );
$H::note_clean_page( 33, 'old-gen', 1, true, true );
check( false === $H::generation_finalizable( 33, 'old-gen' ) && false === $H::generation_finalizable( 33, 'gen-P' ), 'heldSyncIds / page-0 / heldPages marks are taints: no clean page clears them' );
check( ! isset( hold( 33 )['heldPages'] ) && ! isset( hold( 33 )['heldSyncIds'] ) && ! isset( hold( 33 )['heldPagesAt'] ), 'the old mark fields are gone after the first read' );

echo "3 no age-out\n";
$H::hold( 35, 'g35', $collision, 'variants', 'gen-A', 10 );
$taints = json_decode( get_post_meta( 35, '_mbcore_attr_tainted_gens', true ), true );
$taints['gen-A'] = time() - 30 * DAY_IN_SECONDS;
update_post_meta( 35, '_mbcore_attr_tainted_gens', json_encode( $taints ) );
check( false === $H::generation_finalizable( 35, 'gen-A' ), 'a 30-day-old taint still blocks finalize (no retirement of the held page, ever)' );
check( false !== strpos( $src, "update_post_meta( \$product_id, '_mobo_missing_variants_finalize_reason', 'attribute_hold_in_generation' );" ), 'finalize records why it was skipped' );

echo "4 every hold has a scheduled recheck\n";
$GLOBALS['t_snapshots'] = array();
$H::hold( 40, 'g40', $collision, 'variants', 'gen-P', 10 );
check( array() === $GLOBALS['t_snapshots'] && hold( 40 )['recheckDueAt'] > time() && '' !== get_post_meta( 40, '_mbcore_attr_recheck_due', true ), 'an authoritative-page hold schedules a recheck (DUE meta for the cron sweep)' );
$H::hold( 41, 'g41', $collision, 'product', '', 10 );
check( hold( 41 )['recheckDueAt'] > time(), 'a product-origin hold schedules a recheck too' );
$h = hold( 40 );
$h['recheckDueAt'] = time() + 20000;
update_post_meta( 40, '_mbcore_attribute_hold', json_encode( $h ) );
check( false === $H::product_clean( 40, 'g40' ) && hold( 40 )['recheckDueAt'] <= time() + $H::CLEAN_DELAY, 'a clean ProductUpdated with only a variants origin makes the recheck due within minutes' );
check( false === $H::product_clean( 42, 'g42' ) && null === hold( 42 ), 'no hold at all: nothing happens' );

echo "5 release after the completion writes\n";
$fin_at  = strpos( $src, '$finalize_result = $this->finalize_missing_variants( $product, $product_guid, $sync_id );' );
$clear   = strpos( $src, "'Authoritative variation seen-set could not be cleared durably after finalization; event will retry idempotently.'", $fin_at );
$fin     = substr( $src, $fin_at, $clear - $fin_at );
check( false === strpos( $fin, 'maybe_release(' ) && false !== strpos( $fin, "Mobo_Core_Attribute_Hold::generation_completed( \$product_id, array( 'syncId' => \$sync_id, 'tainted' => false, 'retirementHeld' => '' !== \$retirement_held, 'revision' => \$source_revision, 'adminScope' =>" ), 'variable finalize records the pending release (before the seen-set is cleared), it does not release' );
$tail_at = strpos( $src, '/* Ordering evidence is part of the completion commit.', $clear );
$tail    = substr( $src, $tail_at, 2800 );
$t_wm    = strpos( $tail, "persist_ordering_watermarks( \$product_id, 'variant', \$source_version, \$source_revision, true )" );
$t_map   = strpos( $tail, 'if ( ! $this->upsert_product_map( $product_guid, $product_id, false ) ) {' );
$t_done  = strpos( $tail, "persist_post_meta_verified( \$product_id, 'mobo_sync_incomplete', '0' )" );
$t_rel   = strpos( $tail, 'Mobo_Core_Attribute_Hold::maybe_release( $product_id, $product_guid );' );
check( false !== $tail_at && false !== $t_wm && false !== $t_map && false !== $t_done && false !== $t_rel && $t_wm < $t_map && $t_map < $t_done && $t_done < $t_rel, 'released after watermark -> Product Map -> completion marker' );
update_post_meta( 50, 'mobo_sync_incomplete', '1' );
$H::hold( 50, 'g50', $collision, 'variants', '', 10 );
$H::note_clean_page( 50, 'gen-R', 1, true, true );
$H::generation_completed( 50, array( 'syncId' => 'gen-R', 'revision' => 12 ) );
check( false === $H::maybe_release( 50, 'g50' ) && hold( 50 )['releasePending'] > 0, 'a crash before the completion marker: the pending release survives' );
update_post_meta( 50, 'mobo_sync_incomplete', '0' );
Mobo_Core_Problem_Report::$resolved = array();
check( true === $H::maybe_release( 50, 'g50' ) && null === hold( 50 ) && in_array( 'g50', Mobo_Core_Problem_Report::$resolved, true ), 'the next delivery (or cron sweep) completes it once the marker is clear; the report is closed by GUID' );
check( '' === get_post_meta( 50, '_mbcore_attr_recheck_due', true ) && '' === get_post_meta( 50, '_mbcore_attr_gen_pages', true ), 'released: no recheck, no ledger left' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
