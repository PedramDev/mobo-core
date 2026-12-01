<?php
/**
 * Standalone test (G4): variations are never retired from a partial list on the
 * first read; confirmation needs a separate delivery at least 1 hour later; a
 * cumulative daily cap applies; the empty-attributes hold also covers
 * UpdateVariant; a returning variant gets its old variation (same ID) back.
 *
 * Run: php tests-dev/variant-retirement-guard-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['t_meta']   = array();
$GLOBALS['t_status'] = array();

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function maybe_unserialize( $v ) { return $v; }
function get_post_meta( $id, $k, $single = false ) {
	$v = isset( $GLOBALS['t_meta'][ $id ][ $k ] ) ? $GLOBALS['t_meta'][ $id ][ $k ] : ( $single ? '' : array() );
	return $single ? ( is_array( $v ) ? ( $v[0] ?? '' ) : $v ) : ( is_array( $v ) ? $v : array( $v ) );
}
function update_post_meta( $id, $k, $v ) { $GLOBALS['t_meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['t_meta'][ $id ][ $k ] ); return true; }
function add_post_meta( $id, $k, $v, $u = false ) { $cur = isset( $GLOBALS['t_meta'][ $id ][ $k ] ) && is_array( $GLOBALS['t_meta'][ $id ][ $k ] ) ? $GLOBALS['t_meta'][ $id ][ $k ] : array(); $cur[] = $v; $GLOBALS['t_meta'][ $id ][ $k ] = $cur; return true; }
function get_post_status( $id ) { return isset( $GLOBALS['t_status'][ $id ] ) ? $GLOBALS['t_status'][ $id ] : false; }
function wp_untrash_post( $id ) { $GLOBALS['t_status'][ $id ] = 'draft'; return true; }
function wp_update_post( $a ) { $GLOBALS['t_status'][ $a['ID'] ] = $a['post_status']; return $a['ID']; }
class T_Wpdb {
	public $posts = 'wp_posts'; public $postmeta = 'wp_postmeta';
	public function prepare( $sql, ...$a ) { return $sql; }
	public function esc_like( $s ) { return $s; }
	public function get_col( $sql ) { return array( 501 ); }
}
$GLOBALS['wpdb'] = new T_Wpdb();

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-revision-recovery.php';
require $inc . 'class-mobo-core-variation-lifecycle-policy.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$R   = 'Mobo_Core_Revision_Recovery';
$now = 2000000000;

// Ratio guard.
check( $R::partial_removal_needs_confirmation( 50, 40 ), '50 -> 10 (40 missing) is held for confirmation' );
check( ! $R::partial_removal_needs_confirmation( 50, 5 ), '5 of 50 missing (10%) is a normal removal' );
check( $R::partial_removal_needs_confirmation( 3, 1 ), '1 of 3 missing (33%) is held' );
check( ! $R::partial_removal_needs_confirmation( 10, 3 ), '3 of 10 (30%) is not above the threshold' );

// Confirmation: separate delivery, at least 1 hour, same missing set.
$row = array( 'first' => $now - 7200, 'last' => $now - 7200, 'delivery' => 'sync-A', 'sig' => 'S1' );
check( 'waiting' === $R::absence_decision( $row, $now, 'sync-A', 'S1' ), 'same delivery 2 h later never confirms itself' );
check( 'confirmed' === $R::absence_decision( $row, $now, 'sync-B', 'S1' ), 'separate delivery >= 1 h later confirms' );
check( 'waiting' === $R::absence_decision( array( 'first' => $now - 600, 'last' => $now - 600, 'delivery' => 'sync-A', 'sig' => 'S1' ), $now, 'sync-B', 'S1' ), "the plugin's own ~10 min snapshot answer does not confirm" );
check( 'first' === $R::absence_decision( $row, $now, 'sync-B', 'S2' ), 'a different missing set restarts the observation' );
check( 3600 === $R::ABSENCE_CONFIRM_AFTER, 'empty-list confirmation is 1 hour too' );

// Daily cap.
check( 25 === $R::daily_retire_remaining( '', '2026-11-22' ), 'fresh day: full budget' );
check( 5 === $R::daily_retire_remaining( '2026-11-22:20', '2026-11-22' ), 'budget is cumulative across runs' );
check( 0 === $R::daily_retire_remaining( '2026-11-22:30', '2026-11-22' ), 'cap reached: nothing more today' );
check( 25 === $R::daily_retire_remaining( '2026-11-21:25', '2026-11-22' ), 'next day resets the budget' );

// Returning variant restore.
$V = 'Mobo_Core_Variation_Lifecycle_Policy';
$GLOBALS['t_status'][501] = 'trash';
$GLOBALS['t_meta'][501] = array(
	'_wp_trash_meta_status'               => 'publish',
	'_mobo_variation_quarantine_reason'   => 'authoritative-variant-removed',
	'_mobo_variation_previous_identity'   => json_encode( array( 'variant_guid' => array( 'AAAAAAAA-1111-4111-8111-AAAAAAAAAAAA' ), 'portal_variant_id' => array( '777' ) ) ),
);
check( 501 === $V::find_retired( 40, 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa' ), 'retired variation found by its previous identity (case-insensitive)' );
check( 0 === $V::find_retired( 40, 'bbbbbbbb-2222-4222-8222-bbbbbbbbbbbb' ), 'another GUID does not match' );
check( true === $V::restore_retired( 501 ), 'restore succeeds' );
check( 'publish' === get_post_status( 501 ), 'restored to its previous status (not WordPress draft)' );
check( in_array( 'AAAAAAAA-1111-4111-8111-AAAAAAAAAAAA', (array) get_post_meta( 501, 'variant_guid', false ), true ) && in_array( '777', (array) get_post_meta( 501, 'portal_variant_id', false ), true ), 'identity meta restored from the snapshot' );
check( '' === get_post_meta( 501, '_mobo_variation_quarantine_reason', true ), 'quarantine markers removed' );

// Wiring (source contracts).
$ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
check( false !== strpos( $ps, "Mobo_Core_Revision_Recovery::partial_removal_needs_confirmation( \$live_owned, count( \$missing_ids ) )" ), 'finalize classifies first and applies the ratio guard' );
check( false !== strpos( $ps, "absence_confirmed( \$product_guid, 'variants_partial', \$sync_id," ), 'partial removal confirmed per delivery (syncId) and missing-set signature' );
check( false !== strpos( $ps, 'Mobo_Core_Revision_Recovery::retire_budget( $parent_id )' ) && false !== strpos( $ps, 'Mobo_Core_Revision_Recovery::record_retired( $parent_id, $quarantined )' ), 'cumulative daily cap enforced and recorded' );
check( false !== strpos( $ps, "'retirementCapped' => true" ) && false !== strpos( $ps, "'deferSeconds' => 300" ), 'per-run cap defers instead of an immediate retry' );
check( false !== strpos( $ps, "'needFullSnapshot'     => '' !== \$retirement_held || ! empty( \$retirement_held_attr ) || ! empty( \$attribute_hold_generation )," ), 'held/capped retirement (or a tainted generation) never answers the request' );
check( 2 === substr_count( $ps, "absence_confirmed( \$product_guid, 'variants', \$sync_id )" ), 'empty-list confirmations carry the delivery id' );
check( false !== strpos( $ps, "absence_confirmed( (string) \$product_guid, 'attributes', (string) \$delivery )" ) && false !== strpos( $ps, '&& ! $this->confirm_simple_conversion( $product_id, $product_guid, $sync_id ) ) {' ), 'empty-attributes hold now also in UpdateVariant (10.34.79: through the shared Variable -> Simple gate)' );
check( false !== strpos( $ps, 'Mobo_Core_Variation_Lifecycle_Policy::find_retired( $parent_id, $variant_guid )' ), 'returning variant restored before a new variation is created' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
