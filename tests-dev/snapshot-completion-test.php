<?php
/**
 * Standalone test (G6): a partly applied full resend is never recorded as
 * answered. A page kept for retry / skipped / held leaves a gap in its snapshot;
 * the last page of a snapshot with a gap does not answer the request; a failed
 * page followed only by other pages of the SAME snapshot is still requested and
 * reported.
 *
 * Run: php tests-dev/snapshot-completion-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-revision-recovery.php';

/* result_completes_snapshot() is a pure static on the (large) product-sync
 * class: evaluate just that method. */
$ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$start = strpos( $ps, 'public static function result_completes_snapshot' );
$end   = strpos( $ps, "\n\t}\n", $start );
eval( 'class T_PS { ' . substr( $ps, $start, $end - $start ) . "\n\t}\n}" );

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$R = 'Mobo_Core_Revision_Recovery';

// What a complete page looks like.
check( T_PS::result_completes_snapshot( array( 'deleteFile' => true ) ), 'a fully applied page completes' );
check( T_PS::result_completes_snapshot( array() ), 'no flags: complete' );
check( ! T_PS::result_completes_snapshot( array( 'deleteFile' => false ) ), 'deleteFile false (page kept for retry) is incomplete' );
foreach ( array( 'skipped', 'authoritativeSnapshotIncomplete', 'needFullSnapshot', 'absenceUnconfirmed', 'retirementCapped', 'retirementHeld' ) as $flag ) {
	check( ! T_PS::result_completes_snapshot( array( 'deleteFile' => true, $flag => true ) ), "{$flag} is incomplete" );
}
check( T_PS::result_completes_snapshot( array( 'deleteFile' => true, 'retirementHeld' => '' ) ), 'empty retirementHeld is fine' );
check( ! T_PS::result_completes_snapshot( array( 'deleteFile' => true, 'healthSkipped' => true, 'skippedBecause' => 'parent_trashed' ) ), 'Lower: last variant page skipped because the owner is a trashed copy never answers' );
check( ! T_PS::result_completes_snapshot( array( 'deleteFile' => true, 'healthSkipped' => true, 'skippedBecause' => 'product_trashed' ) ), 'Lower: product skipped as trashed never answers' );

// Gap map.
$now  = 2000000000;
$g    = 'AAAA-1';
$rows = $R::snapshot_gap_update( array(), $g, 'sync-1', 'v2', true, $now );
check( $R::gap_open( $rows, $g, 'sync-1' ), 'page 2 kept for retry opens a gap' );
check( ! $R::gap_open( $rows, $g, 'sync-2' ), 'the gap belongs to its own snapshot only' );
$rows2 = $R::snapshot_gap_update( $rows, $g, 'sync-1', 'v3', false, $now );
check( $R::gap_open( $rows2, $g, 'sync-1' ), 'a complete last page does not close another page\'s gap' );
$rows3 = $R::snapshot_gap_update( $rows2, $g, 'sync-1', 'v2', false, $now );
check( ! $R::gap_open( $rows3, $g, 'sync-1' ) && ! isset( $rows3[ $g ] ), 'the retried page completing closes the gap' );
$rows4 = $R::snapshot_gap_update( $rows, $g, 'sync-2', 'v1', true, $now );
check( ! $R::gap_open( $rows4, $g, 'sync-1' ) && $R::gap_open( $rows4, $g, 'sync-2' ), 'a newer snapshot replaces the old gap' );
$rows5 = $R::snapshot_gap_update( $rows, $g, 'sync-0', 'v1', false, $now );
check( $rows5 === $rows, 'a complete page of another snapshot changes nothing' );
$old = $R::snapshot_gap_update( array(), 'OLD', 'sync-x', 'p', true, $now - 3 * DAY_IN_SECONDS );
$pr  = $R::snapshot_gap_update( $old, $g, 'sync-1', 'v1', true, $now );
check( ! isset( $pr['OLD'] ), 'gaps older than 2 days are pruned' );

// Same snapshot rule (after_queue_failure).
check( 'S1' === $R::payload_sync_id( '{"syncId":"S1","pageNumber":2}' ), 'syncId read from payload' );
check( 'S1' === $R::payload_sync_id( '{"SyncId":"S1"}' ), 'SyncId (Pascal case) read too' );
check( '' === $R::payload_sync_id( '{"pageNumber":2}' ), 'no syncId: empty' );
check( $R::all_same_snapshot( 'S1', array( 'S1', 'S1' ) ), 'newer rows that are other pages of the same snapshot' );
check( ! $R::all_same_snapshot( 'S1', array( 'S1', 'S2' ) ), 'a newer delivery among them: supersede rule as before' );
check( ! $R::all_same_snapshot( '', array( '' ) ), 'unknown syncId never counts as same snapshot' );

// Wiring (source contracts).
$rr = (string) file_get_contents( $inc . 'class-mobo-core-revision-recovery.php' );
check( false !== strpos( $ps, '$answer = (bool) $answer && self::result_completes_snapshot( $data );' ), 'authoritative apply answers only when the page completed' );
check( false !== strpos( $ps, "\$state['guid'] && self::result_completes_snapshot( \$data ) ) {" ), 'non-authoritative answer_if_covered also needs a complete page' );
check( false !== strpos( $ps, 'Mobo_Core_Revision_Recovery::snapshot_has_gap( (string) $state[\'guid\'], $sync_id )' ), 'last page of a snapshot with a gap does not answer' );
check( false !== strpos( $ps, "snapshot_gap( (string) \$state['guid'], \$sync_id, \$page, true );" ), 'failed page result marks a gap' );
check( false !== strpos( $rr, 'self::all_same_snapshot( $failed_sync,' ) && false !== strpos( $rr, 'self::snapshot_gap( $guid, $failed_sync, $failed_page, true );' ), 'terminal failure followed by same-snapshot pages still marks, requests and reports' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
