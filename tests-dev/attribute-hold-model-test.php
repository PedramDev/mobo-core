<?php
/**
 * Standalone test (fix-attr-hold-redesign-1122): the attribute-hold state machine
 * (Mobo_Core_Attribute_Hold pure helpers) without WordPress.
 *  - legacy formats read as a variants origin; old page marks become generation taints;
 *  - backoff 30 min -> 1 h -> ... -> 24 h; held events never ask, they only push the recheck out;
 *  - a clean event makes the recheck due within minutes (never sooner than 10 min after the
 *    previous request); at most 24 requests per product per day, whatever the event storm;
 *  - page ledger: distinct page numbers, out of order, missing pageNumber, single page;
 *  - release decision: taint, held retirement, older revision, page evidence; release_ready
 *    waits for the completion marker and the product origin;
 *  - the snapshot request renews its `at` after $renew_after (recheck) instead of 30 min.
 *
 * Run: php tests-dev/attribute-hold-model-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-attribute-hold.php';
require $inc . 'class-mobo-core-revision-recovery.php';
$H = 'Mobo_Core_Attribute_Hold';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$t0 = 1700000000;

echo "1 legacy formats\n";
$h = $H::normalize( array( 'reasons' => array( 'delimiter' ), 'at' => $t0 - 100 ), $t0 );
check( isset( $h['origins']['variants'] ) && ! isset( $h['origins']['product'] ), 'a pre-origins hold is a variants origin (needs a clean complete generation)' );
$h = $H::normalize( array( 'reasons' => array( 'x' ), 'at' => $t0, 'origin' => 'product' ), $t0 );
check( array( 'variants' ) === array_keys( $h['origins'] ), 'even one that said origin=product (intermediate build): variants' );
$h = $H::normalize( array( 'origins' => array( 'legacy' => array( 'reasons' => array( 'a' ), 'at' => 5 ), 'product' => array( 'reasons' => array( 'b' ), 'at' => 6 ) ) ), $t0 );
check( isset( $h['origins']['variants'], $h['origins']['product'] ) && ! isset( $h['origins']['legacy'] ), 'a "legacy" origin becomes variants, a product origin stays' );
$h = $H::normalize( array( 'origins' => array( 'variants' => array( 'reasons' => array( 'a' ), 'at' => 5 ) ), 'heldPages' => array( 'gen-A' => array( 2 ), 'no-sync-id-g' => array( 3 ) ), 'heldSyncIds' => array( 'old-gen' ), 'snapshotRequestedAt' => $t0 - 60 ), $t0 );
check( array( 'gen-A', 'no-sync-id-g', 'old-gen' ) === $h['_taints'], 'guard3/4 page marks become generation taints (never dropped)' );
check( $t0 - 60 === $h['lastRequestAt'] && $h['recheckDueAt'] >= $t0 + $H::CLEAN_DELAY && $h['recheckDueAt'] <= $t0 + $H::CLEAN_DELAY + $H::LEGACY_JITTER, 'old snapshotRequestedAt is kept; an unscheduled old hold is rechecked soon (spread over 30 min)' );
check( null === $H::normalize( null, $t0 ) && isset( $H::normalize( false, $t0 )['origins']['variants'] ), 'no meta = no hold; an unreadable value is still a (variants) hold' );

echo "2 backoff and held events\n";
check( array( 1800, 3600, 7200, 14400, 28800, 57600, 86400, 86400 ) === array_map( array( $H, 'interval' ), range( 0, 7 ) ), 'intervals 30 min -> 1 h -> 2 h -> ... capped at 24 h' );
$h = $H::on_problem( null, 'variants', array( 'delimiter' ), 'gen-1', 500, 'g1', $t0 );
check( $t0 + 1800 === $h['recheckDueAt'] && 0 === $h['backoffStep'] && 'gen-1' === $h['lastProblemSyncId'] && 500 === $h['lastProblemRevision'] && 'g1' === $h['guid'], 'a new hold: first recheck in 30 min, held generation and revision remembered' );
$h2 = $H::on_problem( $h, 'variants', array( 'delimiter' ), '', 400, '', $t0 + 600 );
check( $t0 + 600 + 1800 === $h2['recheckDueAt'] && 500 === $h2['lastProblemRevision'] && 'gen-1' === $h2['lastProblemSyncId'], 'a held event pushes the recheck out (never asks); the revision only grows' );
$h3 = $H::after_request( $h2, $t0 + 3000 );
check( 1 === $h3['backoffStep'] && $t0 + 3000 + 3600 === $h3['recheckDueAt'] && array( $t0 + 3000 ) === $h3['requests'], 'a recheck request doubles the next interval' );
$h3['releasePending'] = $t0;
check( 0 === $H::on_problem( $h3, 'variants', array( 'x' ), '', 0, '', $t0 + 3100 )['releasePending'], 'a new variants problem cancels a pending release' );
check( $t0 === $H::on_problem( $h3, 'product', array( 'x' ), '', 0, '', $t0 + 3100 )['releasePending'], 'a product problem does not (the product origin blocks the release on its own)' );

echo "3 clean events\n";
$c = $H::on_clean_event( $h3, $t0 + 3200 );
check( 0 === $c['backoffStep'] && $t0 + 3000 + $H::MIN_GAP === $c['recheckDueAt'], 'clean event 200 s after a request: recheck 10 min after that request (min gap)' );
$c = $H::on_clean_event( $h3, $t0 + 9000 );
check( $c['recheckDueAt'] <= $t0 + 9000 + $H::CLEAN_DELAY, 'clean event long after: recheck within 2 min (an overdue one stays due now)' );
$far = $h3;
$far['recheckDueAt'] = $t0 + 9000 + 86400;
$c = $H::on_clean_event( $far, $t0 + 9000 );
check( $t0 + 9000 + $H::CLEAN_DELAY === $c['recheckDueAt'], 'a recheck backed off to 24 h comes back to 2 min after a clean event' );
$c2 = $H::on_clean_event( $c, $t0 + 9060 );
check( $c['recheckDueAt'] === $c2['recheckDueAt'], 'a second clean event a minute later does not push it out' );

echo "4 bounded requests\n";
function simulate( $H, $t0, $seconds, $clean_every, $held_every ) {
	$h        = $H::on_problem( null, 'variants', array( 'x' ), 'gen', 1, 'g', $t0 );
	$requests = 0;
	for ( $t = $t0; $t < $t0 + $seconds; $t += 60 ) {
		if ( $clean_every > 0 && 0 === ( ( $t - $t0 ) / 60 ) % $clean_every ) {
			$h = $H::on_clean_event( $h, $t );
		}
		if ( $held_every > 0 && 0 === ( ( $t - $t0 ) / 60 ) % $held_every ) {
			$h = $H::on_problem( $h, 'variants', array( 'x' ), '', 1, '', $t );
		}
		if ( $h['recheckDueAt'] <= $t ) {
			$h = $H::after_request( $h, $t );
			$requests++;
		}
	}
	return $requests;
}
$quiet = simulate( $H, $t0, 3 * 86400, 0, 0 );
check( $quiet >= 6 && $quiet <= 9, "no events for 3 days: {$quiet} requests (30m,1h,2h,4h,8h,16h,24h,...)" );
$held = simulate( $H, $t0, 86400, 0, 5 );
check( $held <= 2, "a held event every 5 min for a day: {$held} requests (held events never ask)" );
$storm = simulate( $H, $t0, 86400, 1, 0 );
check( $storm <= 7 + $H::CLEAN_DAILY_CAP && $storm >= $H::CLEAN_DAILY_CAP, "a clean event every minute for a day: {$storm} requests (backoff + at most 4 brought forward by clean events)" );
$storm3 = simulate( $H, $t0, 3 * 86400, 1, 0 );
check( $storm3 <= 3 * ( 7 + $H::CLEAN_DAILY_CAP ), "... over 3 days: {$storm3} requests" );

echo "5 page ledger\n";
$L = array();
$L = $H::ledger_note( $L, 'gen', 3, true, false, $t0 );
$L = $H::ledger_note( $L, 'gen', 1, false, false, $t0 );
check( 'incomplete' === $H::ledger_complete( $L, 'gen' ), 'pages 3 (last) and 1: incomplete (page 2 missing)' );
$L = $H::ledger_note( $L, 'gen', 2, false, false, $t0 );
check( 'ok' === $H::ledger_complete( $L, 'gen' ), 'pages 1..3 in any order: complete' );
$L2 = $H::ledger_note( $H::ledger_note( array(), 'g2', 0, false, false, $t0 ), 'g2', 0, true, false, $t0 );
check( 'missing_page_number' === $H::ledger_complete( $L2, 'g2' ), 'multi-page snapshot without pageNumber: never a release, ask again' );
check( 'ok' === $H::ledger_complete( $H::ledger_note( array(), 'g3', 0, true, true, $t0 ), 'g3' ), 'a single-page snapshot without pageNumber is complete' );
check( 'incomplete' === $H::ledger_complete( $H::ledger_note( array(), 'g4', 1, false, false, $t0 ), 'g4' ) && 'incomplete' === $H::ledger_complete( array(), 'nope' ), 'no last page / no ledger: incomplete' );
$big = array();
for ( $i = 0; $i < 12; $i++ ) { $big = $H::ledger_note( $big, 'gen-' . $i, 1, true, false, $t0 ); }
check( $H::LEDGER_MAX === count( $big ) && isset( $big['gen-11'] ) && ! isset( $big['gen-0'] ), 'ledger bounded (newest kept)' );

echo "6 taints\n";
$T = array();
for ( $i = 0; $i < 40; $i++ ) { $T = $H::taint_add( $T, 'gen-' . $i, $t0 + $i ); }
check( $H::TAINT_MAX === count( $T ) && isset( $T['gen-39'] ) && ! isset( $T['gen-0'] ), 'taint list bounded to 32 (oldest generations evicted, never by age)' );
check( $H::is_fallback_sync( 'no-sync-id-abc' ) && ! $H::is_fallback_sync( 'gen-1' ), 'fallback syncId recognized' );

echo "7 release decision\n";
$h = $H::on_problem( null, 'variants', array( 'x' ), 'gen-1', 500, 'g', $t0 );
check( 'release' === $H::release_decision( $h, array( 'tainted' => false, 'retirementHeld' => false, 'evidence' => 'ok', 'revision' => 600 ) ), 'complete clean newer generation: release' );
check( 'none' === $H::release_decision( $h, array( 'tainted' => true, 'evidence' => 'ok', 'revision' => 600 ) ), 'tainted generation: never' );
check( 'none' === $H::release_decision( $h, array( 'retirementHeld' => true, 'evidence' => 'ok', 'revision' => 600 ) ), 'retirement held / capped: no release (stale duplicate would stay sellable)' );
check( 'request_again' === $H::release_decision( $h, array( 'evidence' => 'ok', 'revision' => 400 ) ), 'older than the held event: no release, ask again' );
check( 'release' === $H::release_decision( $h, array( 'evidence' => 'ok', 'revision' => 400, 'adminScope' => true ) ), 'an admin Manual Sync / Repair generation (fetched live) may release even with a lower revision' );
$hr = $H::on_problem( null, 'variants', array( 'x' ), 'gen-1', 50000, 'g', $t0 );
check( 'release' === $H::release_decision( $hr, array( 'evidence' => 'ok', 'revision' => 30 ) ), 'a Backend reset (revision far below the held one) never keeps the product held forever' );
check( 'request_again' === $H::release_decision( $h, array( 'evidence' => 'missing_page_number', 'revision' => 600 ) ) && 'request_again' === $H::release_decision( $h, array( 'evidence' => 'incomplete', 'revision' => 0 ) ), 'no page evidence: ask again' );
$p = $H::on_problem( null, 'product', array( 'x' ), '', 0, 'g', $t0 );
check( 'none' === $H::release_decision( $p, array( 'evidence' => 'ok' ) ), 'a product-only hold is not released by a generation' );
$h['releasePending'] = $t0;
check( true === $H::release_ready( $h, '0' ) && true === $H::release_ready( $h, '' ), 'pending + completion marker clear: release' );
check( false === $H::release_ready( $h, '1' ), 'completion marker set: wait' );
$h['origins']['product'] = array( 'reasons' => array( 'x' ), 'at' => $t0 );
check( false === $H::release_ready( $h, '0' ), 'a product origin still blocks' );

echo "8 snapshot request renewal\n";
$row = Mobo_Core_Revision_Recovery::merge_request( array( 'at' => $t0, 'reason' => 'x', 'revision' => 0 ), 'attribute_hold_recheck', 700, $t0 + 300, true, 60 );
check( $t0 + 300 === $row['at'] && 700 === $row['revision'], 'recheck renews `at` after 60 s (the Backend dedupes on it) with the minimum revision' );
$row = Mobo_Core_Revision_Recovery::merge_request( array( 'at' => $t0, 'reason' => 'x', 'revision' => 0 ), 'other', 0, $t0 + 300, true );
check( $t0 === $row['at'], 'other callers keep the 30 min renewal' );
check( true === Mobo_Core_Revision_Recovery::request_covered( array( 'revision' => 700 ), 700 ) && false === Mobo_Core_Revision_Recovery::request_covered( array( 'revision' => 700 ), 650 ), 'an answer older than the held event does not answer the request' );

echo "9 wiring (Product Sync / cron)\n";
$ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$cr = (string) file_get_contents( $inc . 'class-mobo-core-cron-runner.php' );
$m_hold   = strpos( $ps, '$parent_attribute_problems = $this->product_attribute_problems( $product_data );' );
$m_upsert = false !== $m_hold ? strpos( $ps, '$product_id = $this->upsert_parent_product( $product_data, true );', $m_hold ) : false;
$m_clean  = false !== $m_upsert ? strpos( $ps, 'Mobo_Core_Attribute_Hold::product_clean( $product_id, $product_guid, false );', $m_upsert ) : false;
check( false !== $m_hold && false !== $m_upsert && false !== $m_clean && $m_upsert - $m_hold < 3000, 'Manual Sync / Repair parent: checked before the parent write, released after it (D4)' );
$pu_rev  = strpos( $ps, "'Product revision watermark could not be persisted; mutation was deferred.'" );
$pu_hold = strpos( $ps, "\$this->hold_attribute_problems( \$existing_product_id, \$product_guid, \$attribute_problems, 'product', '', \$source_revision ) )" );
$pu_up   = false !== $pu_hold ? strpos( $ps, '$product_id = $this->upsert_parent_product( $product_data, true );', $pu_hold ) : false;
$pu_rel  = false !== $pu_up ? strpos( $ps, 'Mobo_Core_Attribute_Hold::product_clean( $product_id, $product_guid );', $pu_up ) : false;
check( false !== $pu_rev && false !== $pu_hold && $pu_rev < $pu_hold && false !== $pu_rel, 'ProductUpdated: checked AFTER the stale/ordering checks, released after the product write (D4)' );
$d_stale = strpos( $ps, '$delta_stale = $this->delta_variant_payload_is_fully_stale( $product_id, $variants, $source_version, $source_revision );' );
$d_page  = strpos( $ps, '$page_problems     = $this->variant_page_attribute_problems( $desired_attributes, $variants );' );
$d_mark  = strpos( $ps, "'Authoritative Variant topology crash marker could not be persisted before mutation.'" );
check( false !== $d_stale && false !== $d_page && false !== $d_mark && $d_stale < $d_page && $d_page < $d_mark, 'delta stale check -> attribute check -> crash marker (D7)' );
check( 1 === substr_count( $ps, '$page_problems = $this->variant_rows_attribute_problems( $variants );' ) && false === strpos( $ps, 'Mobo_Core_Variation_Identity_Policy::value_problems( $page_values' ), 'unwritable rows are checked before any write; the dead value check is gone (D11)' );
check( false !== strpos( $ps, '$this->rollback_page_markers_after_hold( $product_id, $product_guid, $completion_marker_before );' ), 'an identity-failure hold rolls back the markers its page set (D11)' );
check( false !== strpos( $ps, '} elseif ( $is_last_page && ! $attribute_hold_generation && ! $generation_already_finalized ) {' ), 'a tainted generation (or a finalized one re-run) never waits as incomplete (D2/D3)' );
check( false !== strpos( $ps, 'if ( 0 === $skipped && $authoritative_snapshot_incomplete && $this->incomplete_defer_exhausted( $product_id, $sync_id ) ) {' ), 'an incomplete last page waits a bounded number of times (no infinite defer)' );
check( false !== strpos( $cr, '$round[\'attributeHoldSweep\'] = Mobo_Core_Attribute_Hold::sweep( Mobo_Core_Attribute_Hold::SWEEP_LIMIT );' ), 'the cron runner sweeps held products every invocation (D1)' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
