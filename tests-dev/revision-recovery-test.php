<?php
/**
 * Standalone regression test (batch A, 2026-11-22): product Revision freezes.
 *
 * 1a: a site watermark above the Backend revision silently skipped every update.
 * 1b: terminal failures of ProductUpdated/UpdateVariant froze the product.
 * 1c: same revision + different content failed closed (C3 money-contract resend).
 * R1: a product "awaiting Variants" had no timeout.
 *
 * Covers Mobo_Core_Revision_Recovery (pure rules + option bookkeeping), the
 * ordering-key priority and source-level wiring of the fences/queue/manual sync.
 *
 * Run: php tests-dev/revision-recovery-test.php
 * No WordPress, no network, no database. PHP 7.4 compatible.
 */

define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

$GLOBALS['t_options'] = array();
$GLOBALS['t_meta']    = array();
$GLOBALS['t_behind']  = array();

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { $changed = ! array_key_exists( $k, $GLOBALS['t_options'] ) || $GLOBALS['t_options'][ $k ] !== $v; $GLOBALS['t_options'][ $k ] = $v; return $changed; }
function get_post_meta( $id, $key, $single = false ) { return isset( $GLOBALS['t_meta'][ $id ][ $key ] ) ? $GLOBALS['t_meta'][ $id ][ $key ] : ''; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }

class Mobo_Core_Sync_Health {
	public static function mark_behind( $guid, $id ) { $GLOBALS['t_behind'][] = array( $guid, $id ); }
}

require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-ordering-policy.php';
require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-revision-recovery.php';

$failures = 0;
function check( $cond, $label ) {
	global $failures;
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $cond ) {
		$failures++;
	}
}

$R = 'Mobo_Core_Revision_Recovery';
$G = '11111111-2222-3333-4444-555555555555';

// --- 1. Backend reset heuristic (far below the watermark only)
check( $R::looks_like_backend_reset( 163, 100140 ), 'reset: 163 vs 100140 is a Backend reset' );
check( ! $R::looks_like_backend_reset( 163, 441 ), 'reset: 163 vs 441 is NOT a reset (ordinary stale)' );
check( ! $R::looks_like_backend_reset( 9000, 9999 ), 'reset: small relative gap is not a reset' );
check( ! $R::looks_like_backend_reset( 50, 900 ), 'reset: gap below 1000 is not a reset' );
check( ! $R::looks_like_backend_reset( 0, 100000 ), 'reset: missing revision is never a reset' );
check( ! $R::looks_like_backend_reset( 500, 400 ), 'reset: newer revision is not a reset' );

// --- 2. fence decision
check( 'apply' === $R::decide( 164, 163, false, true ), 'decide: newer revision applies' );
check( 'apply' === $R::decide( 163, 163, false, true ), 'decide: equal revision applies' );
check( 'apply' === $R::decide( 163, 441, true, true ), 'decide: authoritative applies below the watermark' );
check( 'stale' === $R::decide( 163, 441, false, true ), 'decide: non-authoritative lower revision is stale' );
check( 'reset' === $R::decide( 163, 100140, false, true ), 'decide: full snapshot far below = reset (applied + reported)' );
check( 'stale' === $R::decide( 163, 100140, false, false ), 'decide: a delta far below is still stale (answered by a full snapshot)' );

// --- 3. authoritative flag on any wrapper level
check( $R::payload_flagged_authoritative( array( 'authoritative' => true ) ), 'flag: envelope true' );
check( $R::payload_flagged_authoritative( array( 'authoritative' => '1' ) ), 'flag: string 1' );
check( $R::payload_flagged_authoritative( array( 'data' => array( 'authoritative' => true, 'data' => array() ) ) ), 'flag: page level' );
check( ! $R::payload_flagged_authoritative( array( 'authoritative' => false ) ), 'flag: false is not authoritative' );
check( ! $R::payload_flagged_authoritative( array( 'data' => array( array( 'authoritative' => true ) ) ) ), 'flag: a product item field is not the envelope flag' );
check( ! $R::is_full_snapshot( array( 'delta' => true ) ) && $R::is_full_snapshot( array( 'data' => array() ) ), 'full snapshot vs delta' );

// --- 4. full-snapshot request lifecycle
$now = time();
check( ! $R::has_open_request( $G ), 'request: none at start' );
check( $R::request_full_snapshot( $G, 7, 'stale_product' ), 'request: written' );
check( $R::has_open_request( $G ), 'request: open' );
$first = $R::requests_for_report( $now );
check( 1 === count( $first ) && $G === $first[0]['productGuid'] && 'stale_product' === $first[0]['reason'], 'report: reported once' );
check( 1 === count( $R::requests_for_report( $now + 60 ) ), 'report: still reported a minute later (cached health snapshots)' );
check( 1 === count( $R::requests_for_report( $now + 31 * 60 ) ), 'report: reported until answered' );
check( 1 === count( $R::requests_for_report( $now + DAY_IN_SECONDS + 60 ) ), 'report: an unanswered request is durable (still reported after 24 hours)' );
/* H3: unflagged answers are authoritative only at/above the applied watermark. */
check( $R::is_authoritative( array( 'data' => array( array( 'productId' => $G ) ) ), $G, 120, 100 ), 'authoritative: a full snapshot at/above the watermark while a request is open' );
check( ! $R::is_authoritative( array( 'data' => array( array( 'productId' => $G ) ) ), $G, 90, 100 ), 'H3: an OLDER unflagged full snapshot is never authoritative' );
check( ! $R::is_authoritative( array( 'data' => array( array( 'productId' => $G ) ) ), $G ), 'H3: without a known revision (event store) an unflagged answer is not authoritative' );
check( $R::is_authoritative( array( 'authoritative' => true, 'data' => array( array( 'productId' => $G ) ) ), $G, 5, 100000 ), 'H3: a Backend-flagged reset (lower revision) still applies' );
check( ! $R::is_authoritative( array( 'delta' => true ), $G ), 'authoritative: never a delta' );
$R::record_authoritative_applied( $G, 7, 163, true, false );
$req = $R::requests();
check( empty( $req[ $G ]['answeredAt'] ) && 1 === count( $R::requests_for_report( $now ) ), '1b: the product part alone does not answer the request (variant pages may still fail)' );
check( 'recovering' === $R::records()['products'][ $G ]['state'], 'product part recorded as recovering' );
$R::record_authoritative_applied( $G, 7, 163, true );
$req = $R::requests();
check( ! empty( $req[ $G ]['answeredAt'] ), 'answered: marked by the last variant page' );
check( 0 === count( $R::requests_for_report( $now + 60 ) ), 'answered: no longer reported' );
check( $R::has_open_request( $G ), 'answered: still open for the remaining pages of the answer' );
$GLOBALS['t_options'][ $R::REQUESTS_OPTION ][ $G ]['at']         = time() - 3 * $R::ANSWER_GRACE;
$GLOBALS['t_options'][ $R::REQUESTS_OPTION ][ $G ]['answeredAt'] = time() - 2 * $R::ANSWER_GRACE;
check( ! $R::has_open_request( $G ), 'answered: closed after the grace period' );
check( ! $R::is_authoritative( array( 'data' => array() ), $G ), 'authoritative: not after the request is closed' );
$R::request_full_snapshot( $G, 7, 'stale_product' );
check( $R::has_open_request( $G ) && 1 === count( $R::requests_for_report( time() ) ), 'request: a new request re-opens and is reported' );

// --- 5. admin scopes (Manual Sync / Repair / resync) and regression allowance
check( ! $R::regression_allowed() && ! $R::in_admin_scope(), 'scope: closed by default' );
$R::begin_admin_scope();
check( $R::in_admin_scope() && $R::regression_allowed() && $R::is_authoritative( array( 'delta' => true ), '' ), 'scope: admin is authoritative and allows regression' );
$R::end_admin_scope();
check( ! $R::regression_allowed() && ! $R::in_admin_scope(), 'scope: closed again' );
$R::allow_regression();
$R::allow_regression();
$R::end_regression();
check( $R::regression_allowed(), 'regression: nested allowance' );
$R::end_regression();
$R::end_regression();
check( ! $R::regression_allowed(), 'regression: never negative' );

// --- 6. stale skips are recorded and reported, never silent
$G2 = 'aaaaaaaa-2222-3333-4444-555555555555';
$R::record_stale_skip( $G2, 8, 'product', 163, 441 );
$R::record_stale_skip( $G2, 8, 'product', 164, 441 );
$rec = $R::records();
check( 2 === $rec['products'][ $G2 ]['staleSkips'] && 441 === $rec['products'][ $G2 ]['watermark'] && 'stale' === $rec['products'][ $G2 ]['state'], 'stale: recorded per product' );
check( 2 === $rec['totals']['staleSkipped'], 'stale: total counted' );
check( $R::has_open_request( $G2 ), 'stale: full snapshot requested' );
$h = $R::health_payload();
check( 1 === $h['staleProducts'] && 2 === $h['totals']['staleSkipped'], 'health: stale products reported' );
$row = null;
foreach ( $h['products'] as $p ) { if ( $G2 === $p['productGuid'] ) { $row = $p; } }
check( is_array( $row ) && 164 === $row['incomingRevision'] && 441 === $row['siteWatermark'], 'health: incoming revision and site watermark' );
$R::record_authoritative_applied( $G2, 8, 164, true );
$rec = $R::records();
check( 'recovered' === $rec['products'][ $G2 ]['state'] && 164 === $rec['products'][ $G2 ]['appliedRevision'], 'recovered: applied revision recorded' );
check( 3 === $rec['totals']['watermarkResets'], 'recovered: watermark resets counted' );
$R::record_backend_reset( $G2, 8, 163, 100140 );
check( 1 === $R::records()['totals']['backendResets'] && 'reset' === $R::records()['products'][ $G2 ]['state'], 'reset: reported' );

// --- 7. terminal failures ask for a full snapshot, bounded per day
$G3 = 'bbbbbbbb-2222-3333-4444-555555555555';
for ( $i = 1; $i <= 5; $i++ ) {
	$R::record_terminal_failure( $G3, 'UpdateVariant', 'Webhook event expired.' );
	if ( 1 === $i ) {
		check( $R::has_open_request( $G3 ), 'terminal: first failure requests a full snapshot' );
	}
}
check( 5 === $R::records()['products'][ $G3 ]['terminalRequests'] && 5 === $R::records()['totals']['terminalFailures'], 'terminal: counted' );
check( $R::terminal_request_allowed( 3 ) && ! $R::terminal_request_allowed( 4 ), 'terminal: at most 3 requests per product per day' );

// --- 8. R1 timeout (pure)
$rows = array( array( 'productId' => 1, 'guid' => 'g1', 'since' => $now - 1801 ), array( 'productId' => 2, 'guid' => 'g2', 'since' => $now - 60 ), array( 'productId' => 3, 'guid' => 'g3', 'since' => 0 ) );
$out  = $R::timed_out_awaiting( $rows, $now );
check( 1 === count( $out ) && 1 === $out[0]['productId'], 'R1: only products waiting > 30 minutes time out' );

// --- 9. request rows (pure)
check( $R::request_is_open( array( 'at' => $now - 2 * DAY_IN_SECONDS ), $now ) && ! $R::request_is_open( array( 'at' => $now - 8 * DAY_IN_SECONDS ), $now ), 'request: durable for 7 days' );
check( $R::request_due_for_report( array( 'at' => $now - 1801 ), $now ), 'report: due while unanswered' );
check( $R::request_due_for_report( array( 'at' => $now - 60, 'answeredAt' => $now - 30 ), $now ) === false, 'report: never after the answer' );

// --- 10. ordering keys: the Backend revision wins over a product "version" field
$P = 'Mobo_Core_Ordering_Policy';
check( 163 === $P::extract_numeric_revision_from_sources( array( 'version' => '99999999' ), array( 'eventVersion' => '163' ) ), 'ordering: wrapper eventVersion beats item version' );
check( 163 === $P::extract_numeric_revision_from_sources( array( 'sourceRevision' => '163', 'version' => '9' ), array() ), 'ordering: item sourceRevision first' );
check( 77 === $P::extract_numeric_revision_from_sources( array( 'version' => '77' ), array() ), 'ordering: version still used when nothing explicit exists' );
check( '163' === $P::extract_version_from_sources( array( 'version' => '2026-01-01T00:00:00Z' ), array( '_moboEventVersion' => '163' ) ), 'ordering: version string priority' );

// --- 11. source wiring (fences, queue, manual sync, health)
$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
$ps  = file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$es  = file_get_contents( $inc . 'class-mobo-core-sync-event-store.php' );
$ws  = file_get_contents( $inc . 'class-mobo-core-storage-postmeta-write-suppression.php' );
$hr  = file_get_contents( $inc . 'class-mobo-core-health-reporter.php' );
check( 3 === substr_count( $ws, 'revision_regression_allowed()' ), 'fence: product and variant CAS honour the regression allowance' );
check( false === strpos( $ws, "if ( \$revision < \$current ) { return array( 'status'=>'conflict'" ), 'fence: no unconditional product regression refusal left' );
check( 8 === substr_count( $ps, "'stale' === \$this->revision_recovery_gate(" ), 'product sync: every revision/version fence goes through the recovery gate (incl. the delta check before the attribute check)' );
check( false !== strpos( $ps, "Mobo_Core_Revision_Recovery::request_full_snapshot( \$product_guid, \$existing_product_id, 'equal_version_conflict' )" ), '1c: equal-version conflict requests a full snapshot' );
check( false !== strpos( $ps, '! $this->revision_recovery_authoritative() ) {' ), '1c: authoritative delivery bypasses the equal-version conflict' );
check( false !== strpos( $ps, 'Mobo_Core_Revision_Recovery::begin_admin_scope();' ) && false !== strpos( $ps, 'Mobo_Core_Revision_Recovery::end_admin_scope();' ), 'manual sync / repair run in the authoritative scope' );
check( false === strpos( $es, "\$payload['authoritative'] = true;" ) && $R::payload_flagged_authoritative( array( 'authoritative' => true, 'data' => array() ) ), 'queue: the Backend flag arrives inside the stored data page (no queue change needed)' );
check( false !== strpos( $es, 'if ( $authoritative && null !== $comparison && $comparison <= 0 ) {' ), 'queue: authoritative rows are never retired as stale/replay/conflict' );
$wq = file_get_contents( $inc . 'class-mobo-core-webhook-queue.php' );
$rr = file_get_contents( $inc . 'class-mobo-core-revision-recovery.php' );
check( 3 === substr_count( $wq, 'after_terminal_failure(' ) && false !== strpos( $rr, 'public static function after_queue_failure(' ), '1b: expired / final failures (queue) hand over to after_queue_failure' );
check( false !== strpos( $rr, 'superseded-by-terminal-newest' ) && false !== strpos( $rr, "update_post_meta( \$product_id, 'mobo_sync_incomplete', '1' )" ), '1b: older pending rows superseded, product marked for convergence' );
check( false === strpos( $es, 'request_snapshot_after_terminal_failure' ), 'queue file: terminal-failure hooks live in the queue runner, not in the store' );
check( false !== strpos( $es, 'private function payload_supersedes_delta(' ) && 2 === substr_count( $es, '$this->payload_supersedes_delta( $new_payload, $old_payload_json )' ), 'A2-3: a pending delta is never superseded by a payload without the full variant set' );
check( false !== strpos( $ps, "absint( \$context['sourceRevision'] ), \$this->product_updated_completes_simple( \$item_l6, \$result, absint( \$context['productId'] ) ) );" ) && false !== strpos( $ps, '$this->update_variant_payload_is_last_page( $payload ) );' ), 'requests are answered by the last variant page, not by ProductUpdated (L6: except a complete Simple product)' );
check( false !== strpos( $hr, "'revisionRecovery'" ) && false !== strpos( $hr, 'sweep_awaiting_variants()' ) && false !== strpos( file_get_contents( $inc . 'class-mobo-core-webhook-batch.php' ), "'revision-recovery-v1'" ), 'health: revisionRecovery + R1 sweep + capability (gated list in Mobo_Core_Webhook_Batch)' );

$hc = file_get_contents( $inc . 'class-mobo-core-health-read-cache.php' );
check( false !== strpos( $hc, '$snapshot = self::with_live_recovery_fields( $snapshot );' ) && false !== strpos( $hr, 'public static function live_recovery_fields()' ), 'health: cached snapshots carry live recovery fields' );

// --- 12. request map = durable "full snapshot needed" (stable at, revision coverage, pruning)
$m = $R::merge_request( null, 'stale_product', 170, 1000 );
check( 1000 === $m['at'] && 170 === $m['revision'], 'request: new row' );
$m2 = $R::merge_request( $m, 'terminal_updatevariant', 160, 1500 );
check( 1000 === $m2['at'] && 170 === $m2['revision'] && 'terminal_updatevariant' === $m2['reason'], 'request: at stays stable while open, revision only grows' );
$m3 = $R::merge_request( array( 'at' => 1000, 'answeredAt' => 1200 ), 'x', 5, 1500 );
check( 1500 === $m3['at'], 'request: a new request after the answer gets a new at' );
check( $R::request_covered( array( 'revision' => 170 ), 170 ) && ! $R::request_covered( array( 'revision' => 170 ), 169 ) && $R::request_covered( array( 'revision' => 0 ), 1 ), 'request: answered only at a revision >= the requested one' );
$pr = $R::prune_requests( array( 'a' => array( 'at' => $now - 100, 'answeredAt' => $now - 50 ), 'b' => array( 'at' => $now - 5000, 'answeredAt' => $now - 4000 ), 'c' => array( 'at' => $now - 8 * DAY_IN_SECONDS ), 'd' => array( 'at' => $now - 10 ) ), $now );
check( isset( $pr['a'], $pr['d'] ) && ! isset( $pr['b'] ) && ! isset( $pr['c'] ), 'request: answered rows removed after the grace, very old rows dropped' );
$G4 = 'cccccccc-2222-3333-4444-555555555555';
$R::request_full_snapshot( $G4, 0, 'stale_product', 200 );
check( ! $R::answer_if_covered( $G4, 199 ) && $R::answer_if_covered( $G4, 200 ), 'request: an ordinary full snapshot at a covering revision answers it' );
$GLOBALS['t_options'][ $R::REQUESTS_OPTION ][ $G4 ]['answeredAt'] = time() - 4000;
$GLOBALS['t_options'][ $R::REQUESTS_OPTION ][ $G4 ]['at']         = time() - 5000;
$R::request_full_snapshot( $G4, 0, 'stale_product', 300 );
$R::record_authoritative_applied( $G4, 0, 250, false, true );
$listed = 0;
foreach ( $R::requests_for_report( time() ) as $row ) { if ( $G4 === $row['productGuid'] ) { $listed++; } }
check( $R::has_open_request( $G4 ) && 1 === $listed, 'request: an authoritative snapshot below the requested revision does not answer it' );
check( $R::open_request_count() >= 1, 'health: open requests counted (not converged)' );

// --- 13. absence confirmation (A2-1 / A2-11)
check( 'first' === $R::absence_decision( null, $now ), 'absence: first empty read' );
check( 'waiting' === $R::absence_decision( array( 'first' => $now - 3000, 'last' => $now - 300 ), $now ), 'absence: a second read within 1 hour does not confirm (G4)' );
check( 'confirmed' === $R::absence_decision( array( 'first' => $now - 3601, 'last' => $now - 60 ), $now ), 'absence: confirmed by a read at least 1 hour later (G4)' );
check( 'first' === $R::absence_decision( array( 'first' => $now - 9 * DAY_IN_SECONDS, 'last' => $now - 8 * DAY_IN_SECONDS ), $now ), 'absence: a very old first read starts over' );
check( false === $R::absence_confirmed( $G4, 'variants' ) && false === $R::absence_confirmed( $G4, 'variants' ), 'absence: two immediate empty reads never confirm' );
$GLOBALS['t_options'][ $R::ABSENCE_OPTION ][ 'variants:' . $G4 ]['first'] = time() - 3700;
check( true === $R::absence_confirmed( $G4, 'variants' ), 'absence: confirmed after 1 hour (G4)' );
$R::clear_absence( $G4, 'variants' );
check( false === $R::absence_confirmed( $G4, 'variants' ), 'absence: a non-empty read clears it' );

// --- 14. A2 source wiring
$sv = file_get_contents( $inc . 'class-mobo-core-source-visibility.php' );
$tp = file_get_contents( $inc . 'class-mobo-core-product-type-policy.php' );
$sh = file_get_contents( $inc . 'class-mobo-core-sync-health.php' );
check( false !== strpos( $ps, "absence_confirmed( \$product_guid, 'simple_variant' )" ) && false !== strpos( $ps, "'unconfirmed' === \$mode" ) && false !== strpos( $ps, "array_key_exists( 'productFound', \$response )" ), 'A2-1: empty / unknown simple probe never zeroes or clears identity unconfirmed' );
check( false !== strpos( $ps, "absence_confirmed( \$product_guid, 'variants', \$sync_id )" ), 'A2-1: an empty variable snapshot never retires all variations unconfirmed (G4: per delivery)' );
check( false !== strpos( $ps, "apply_filters( 'mobo_core_missing_variants_quarantine_cap', 25 )" ) && false !== strpos( $ps, "'mobo_core_missing_variants_capped'" ), 'A2-2: per-run quarantine cap' );
check( false !== strpos( $sv, 'public static function make_variable_parent_unmanaged(' ) && false !== strpos( $tp, 'make_variable_parent_unmanaged( $typed )' ) && false !== strpos( $ps, 'make_variable_parent_unmanaged( $product );' ), 'A2-4: variable parents never stock-managed (apply, delta, conversion, overlay)' );
check( false !== strpos( $ps, 'Mobo_Core_Quarantine_Sale_Guard::is_copy_entry( $entry )' ), 'A2-5: commerce deltas reach live quarantined owners; copies stay skipped' );
check( false !== strpos( $ps, "'_mobo_variant_seen_revision', true ) ) > absint( \$target['revision'] )" ) && false !== strpos( $ps, '$simple_variant_revision' ), 'A2-6: one comparable revision for a Simple product (delta + UpdateVariant)' );
check( false !== strpos( $ps, "'delta_stage_environment'" ) && false !== strpos( $ps, "record_delta_full_snapshot_request( \$guid, \$product_id, 'delta_validation_failed' )" ), 'A2-7: phase-1 rejects request a full snapshot; environment errors retry' );
check( false !== strpos( $sh, "! \$ignore_targeted_recovery_owner && class_exists( 'Mobo_Core_Health_Read_Cache' )" ) && false !== strpos( $hc, "\$result['snapshotGeneratedAt'] = \$generated;" ), 'A2-8: owner-ignoring results never cached; decisions reject old snapshots' );
check( false !== strpos( $ps, "'product_updated_without_data'" ), 'A2-9: an empty ProductUpdated is never acknowledged as applied' );
check( false !== strpos( $ps, "if ( ! empty( \$data['needFullSnapshot'] ) || ! empty( \$data['absenceUnconfirmed'] ) ) {" ) && false !== strpos( $ps, "'skippedBecause' => 'variant_absence_unconfirmed'" ), 'A2-1: an empty authoritative snapshot is held before any topology change and never answers a request' );
check( false !== strpos( $ps, '$simple_turning_multi' ), 'A2-10: a Simple product turning multi-variant is blocked until the handoff' );
check( false !== strpos( $ps, "'empty_attributes_unconfirmed'" ), 'A2-11: [] attributes are held on a variable product with live variations' );
check( false !== strpos( $ps, 'self::sync_state_started_by_current_build( $durable_raw )' ) && false !== strpos( $ps, 'self::inherited_run_is_frozen( $durable_raw, time() )' ) && 2 === substr_count( $ps, "'startedPluginVersion'         => defined( 'MOBO_CORE_VERSION' )" ), 'inherited pre-upgrade Sync/Repair expires before the post-upgrade convergence' );

// --- 15. inherited pre-upgrade run: products preserved before it expires
if ( ! defined( 'MOBO_CORE_VERSION' ) ) {
	define( 'MOBO_CORE_VERSION', '10.34.77' );
}
require_once $inc . 'class-mobo-core-product-sync.php';
$PS   = 'Mobo_Core_Product_Sync';
$refs = $PS::inherited_run_product_refs(
	array( 'currentProductGuid' => 'g-cur', 'currentProductId' => 5, 'productQueue' => array( array( 'productId' => 'g-q1' ), array( 'productId' => 'g-cur' ), 'junk', array(), array( 'productId' => 'g-q2' ) ) ),
	function ( $item ) { return isset( $item['productId'] ) ? $item['productId'] : ''; }
);
check( 3 === count( $refs ) && 'g-cur' === $refs[0]['guid'] && 5 === $refs[0]['productId'] && 'g-q1' === $refs[1]['guid'] && 'g-q2' === $refs[2]['guid'], 'inherited run: frozen product first, then every product left in the queue (deduped)' );
check( 1 === count( $PS::inherited_run_product_refs( array( 'currentProductId' => 9 ), function () { return ''; } ) ), 'inherited run: a frozen product known only by local ID is kept' );
check( 2 === count( $PS::inherited_run_product_refs( array( 'productQueue' => array( array( 'productId' => 'a' ), array( 'productId' => 'b' ), array( 'productId' => 'c' ) ) ), function ( $i ) { return $i['productId']; }, 2 ) ), 'inherited run: bounded' );
check( ! $PS::sync_state_started_by_current_build( array( 'status' => 'running' ) ) && ! $PS::sync_state_started_by_current_build( array( 'startedPluginVersion' => '10.33.67' ) ) && $PS::sync_state_started_by_current_build( array( 'startedPluginVersion' => MOBO_CORE_VERSION ) ), 'inherited run: detected by a missing / other startedPluginVersion' );
/* G12: the expiry moved into expire_inherited_run(), shared by the runner pass
 * and the targeted convergence start. */
$exp = substr( $ps, strpos( $ps, 'private function expire_inherited_run( $current_state ) {' ), 4200 );
check( false !== strpos( $exp, '$frozen = $this->preserve_inherited_run_products( $current_state );' ) && strpos( $exp, 'preserve_inherited_run_products' ) < strpos( $exp, "'cancelled'" ), 'inherited run: products preserved BEFORE the run is cancelled' );
check( false !== strpos( $exp, "\$error  = (string) ( \$current_state['lastError'] ?? '' );" ) && false !== strpos( $exp, "\$current_state['inheritedLastError']      = \$error;" ) && false === strpos( $exp, "\$current_state['lastError']               = ''" ), 'inherited run: lastError kept (inheritedLastError), never discarded' );
check( false !== strpos( $exp, 'Mobo_Core_Problem_Wiring::inherited_run_frozen( $frozen' ) && false !== strpos( $exp, 'update_option( \'mobo_core_inherited_run_expired\', $inherited, false );' ) && false !== strpos( $ps, '\'inheritedLastError\'           => isset( $inherited )' ), 'inherited run: problem report wired; diagnosis kept in an option and in the new targeted state' );
check( false !== strpos( $ps, "request_full_snapshots( \$request_guids, 'inherited_run_frozen' )" ) &&false !== strpos( $ps, "\$this->persist_post_meta_verified( \$product_id, 'mobo_sync_incomplete', '1' );\n\t\t\t\t}\n\t\t\t\tif ( '' !== \$guid ) {\n\t\t\t\t\t\$this->upsert_product_map( \$guid, \$product_id, true );" ), 'inherited run: products marked incomplete (convergence) and requested (durable flag)' );

echo PHP_EOL . ( $failures ? "FAILED: {$failures}" : 'ALL PASS' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
