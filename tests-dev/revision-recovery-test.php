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
check( 0 === count( $R::requests_for_report( $now + DAY_IN_SECONDS + 60 ) ), 'report: never after 24 hours' );
check( $R::is_authoritative( array( 'data' => array( array( 'productId' => $G ) ) ), $G ), 'authoritative: a full snapshot while a request is open' );
check( ! $R::is_authoritative( array( 'delta' => true ), $G ), 'authoritative: never a delta' );
$R::record_authoritative_applied( $G, 7, 163, true, false );
$req = $R::requests();
check( empty( $req[ $G ]['answeredAt'] ) && 1 === count( $R::requests_for_report( $now ) ), '1b: the product part alone does not answer the request (variant pages may still fail)' );
check( 'recovering' === $R::records()['products'][ $G ]['state'], 'product part recorded as recovering' );
$R::record_authoritative_applied( $G, 7, 163, true );
$req = $R::requests();
check( ! empty( $req[ $G ]['answeredAt'] ), 'answered: marked by the last variant page' );
check( 0 === count( $R::requests_for_report( $now + 2 * 3600 ) ), 'answered: no longer reported' );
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
check( $R::request_is_open( array( 'at' => $now ), $now ) && ! $R::request_is_open( array( 'at' => $now - 2 * DAY_IN_SECONDS ), $now ), 'request: TTL' );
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
check( 6 === substr_count( $ps, "'stale' === \$this->revision_recovery_gate(" ), 'product sync: every revision/version fence goes through the recovery gate' );
check( false !== strpos( $ps, "Mobo_Core_Revision_Recovery::request_full_snapshot( \$product_guid, \$existing_product_id, 'equal_version_conflict' )" ), '1c: equal-version conflict requests a full snapshot' );
check( false !== strpos( $ps, '! $this->revision_recovery_authoritative() ) {' ), '1c: authoritative delivery bypasses the equal-version conflict' );
check( false !== strpos( $ps, 'Mobo_Core_Revision_Recovery::begin_admin_scope();' ) && false !== strpos( $ps, 'Mobo_Core_Revision_Recovery::end_admin_scope();' ), 'manual sync / repair run in the authoritative scope' );
check( false !== strpos( $es, "\$payload['authoritative'] = true;" ), 'queue: Backend authoritative flag is persisted' );
check( false !== strpos( $es, 'if ( $authoritative && null !== $comparison && $comparison <= 0 ) {' ), 'queue: authoritative rows are never retired as stale/replay/conflict' );
check( substr_count( $es, 'request_snapshot_after_terminal_failure(' ) >= 4, '1b: terminal failures (final, retry-now final, crash reclaim) request a full snapshot' );
check( false !== strpos( $ps, "absint( \$context['sourceRevision'] ), false );" ) && false !== strpos( $ps, '$this->update_variant_payload_is_last_page( $payload ) );' ), 'requests are answered by the last variant page, not by ProductUpdated' );
check( false !== strpos( $hr, "'revisionRecovery'" ) && false !== strpos( $hr, 'sweep_awaiting_variants()' ) && false !== strpos( $hr, "'revision-recovery-v1'" ), 'health: revisionRecovery + R1 sweep + capability' );

$hc = file_get_contents( $inc . 'class-mobo-core-health-read-cache.php' );
check( false !== strpos( $hc, '$snapshot = self::with_live_recovery_fields( $snapshot );' ) && false !== strpos( $hr, 'public static function live_recovery_fields()' ), 'health: cached snapshots carry live recovery fields' );

echo PHP_EOL . ( $failures ? "FAILED: {$failures}" : 'ALL PASS' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
