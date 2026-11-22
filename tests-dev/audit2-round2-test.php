<?php
/**
 * Standalone test: fix-audit2-data-1122 round 2 (independent verification #13,
 * #20, #56, #59 and regression review H2, H3, M5, M6, M8, L6, L7, L8).
 *
 * Run: php tests-dev/audit2-round2-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
$GLOBALS['t_lang']  = array();
$GLOBALS['t_terms'] = array();
$GLOBALS['t_type']  = array();
$GLOBALS['t_par']   = array();
function pll_get_post_translations( $id ) { return array(); }
function pll_get_post_language( $id ) { return isset( $GLOBALS['t_lang'][ $id ] ) ? $GLOBALS['t_lang'][ $id ] : ''; }
function pll_get_term( $id, $lang ) { return isset( $GLOBALS['t_terms'][ $lang ][ $id ] ) ? $GLOBALS['t_terms'][ $lang ][ $id ] : 0; }
function get_post_type( $id ) { return isset( $GLOBALS['t_type'][ $id ] ) ? $GLOBALS['t_type'][ $id ] : 'product'; }
function wp_get_post_parent_id( $id ) { return isset( $GLOBALS['t_par'][ $id ] ) ? $GLOBALS['t_par'][ $id ] : 0; }

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-revision-recovery.php';
require $inc . 'class-mobo-core-translation-groups.php';
require $inc . 'class-mobo-core-database-charset.php';

/** Evaluate pure static methods of a large class file into a stub class. */
function t_extract( $file, $methods, $class, $prefix = '' ) {
	$src  = (string) file_get_contents( $file );
	$body = $prefix;
	foreach ( $methods as $m ) {
		$s = strpos( $src, 'public static function ' . $m . '(' );
		$e = strpos( $src, "\n\t}\n", $s );
		$body .= substr( $src, $s, $e - $s ) . "\n\t}\n";
	}
	eval( 'class ' . $class . ' { ' . $body . ' }' );
}
t_extract( $inc . 'class-mobo-core-sync-event-store.php', array( 'is_single_page_variant_snapshot' ), 'T_ES' );
t_extract( $inc . 'class-mobo-core-product-delta.php', array( 'quarantined_skip_needs_write' ), 'T_PD' );
t_extract( $inc . 'class-mobo-core-data-health-repair.php', array( 'undo_product_ids' ), 'T_DH' );

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$R   = 'Mobo_Core_Revision_Recovery';
$now = 2000000000;
$src = function ( $f ) use ( $inc ) { return (string) file_get_contents( $inc . $f ); };
$ps  = $src( 'class-mobo-core-product-sync.php' );
$rr  = $src( 'class-mobo-core-revision-recovery.php' );

// #13 quarantine release through the API.
$hr = $src( 'class-mobo-core-health-reporter.php' );
check( false === strpos( $hr, 'array_slice( $requests, -200' ) && false !== strpos( $hr, "Mobo_Core_Revision_Recovery::request_full_snapshots( \$released, 'quarantine_released' )" ), '#13: quarantine release merges through revision recovery (no 200-row truncation)' );
check( false !== strpos( $rr, 'public static function request_full_snapshots( $guids, $reason )' ) && false !== strpos( $rr, 'self::prune_requests( $requests, $now, self::MAX_REQUESTS )' ), '#13: batched request write keeps the 5000-row map' );

// #20 new `at` on re-ask.
$open = array( 'at' => $now - 2000, 'reason' => 'x', 'revision' => 0 );
$row  = $R::merge_request( $open, 'awaiting_variants_timeout', 0, $now, true );
check( $now === $row['at'] && array( $now - 2000 ) === $row['history'], '#20: a re-ask after 30 min gets a NEW at (old one kept in history)' );
$row = $R::merge_request( array( 'at' => $now - 100, 'reason' => 'x' ), 'y', 0, $now, true );
check( $now - 100 === $row['at'], '#20: renewed at most every 30 min' );
$row = $R::merge_request( $open, 'y', 0, $now );
check( $now - 2000 === $row['at'], 'plain request (no re-ask) keeps its at' );
check( 'transition' === $R::awaiting_reask_decision( null, $now ), '#20: first timeout = transition (count + report once)' );
check( 'none' === $R::awaiting_reask_decision( array( 'at' => $now - 600, 'reason' => 'awaiting_variants_timeout' ), $now ), '#20: still stuck < 30 min after the ask: nothing' );
check( 'reask' === $R::awaiting_reask_decision( array( 'at' => $now - 1900, 'reason' => 'awaiting_variants_timeout' ), $now ), '#20: still stuck 30+ min: re-ask only (no counter, no new report)' );
check( false !== strpos( $rr, "self::request_full_snapshot( \$guid, 0, \$reason, 0, true ); /* #20: re-ask after a failed answer */" ) && false !== strpos( $ps, "'authoritative_answer_incomplete', 0, true" ), '#20: failed / incomplete authoritative answers re-ask with a new at' );

// #56 translations.
$pc = $src( 'class-mobo-core-product-concurrency.php' );
check( false !== strpos( $pc, 'Mobo_Core_Translation_Groups::are_translations( $post_id, $canonical )' ), '#56: a translation is not a non-canonical duplicate (reprice/recategorize apply)' );
$GLOBALS['t_lang'][7] = 'en';
$GLOBALS['t_terms']['en'] = array( 11 => 21, 12 => 22 );
check( array( 21, 22, 13 ) === Mobo_Core_Translation_Groups::map_terms_to_post_language( array( 11, 12, 13 ), 7, 'product_cat' ), '#56: category terms mapped into the translation\'s language (untranslated kept)' );
check( false !== strpos( $src( 'class-mobo-core-category-sync.php' ), 'Mobo_Core_Translation_Groups::map_terms_to_post_language( $mobo_terms, $product_id, \'product_cat\' )' ), '#56: category assignment uses it' );

// #59 undo requests a snapshot.
$GLOBALS['t_type'][31] = 'product_variation';
$GLOBALS['t_par'][31]  = 30;
check( array( 30, 40 ) === T_DH::undo_product_ids( array( 'posts' => array( 31 ), 'meta' => array( 40 => array( 'x' ), 31 => array( 'y' ) ) ) ), '#59: undo touches resolve to parent products' );
check( false !== strpos( $src( 'class-mobo-core-data-health-repair.php' ), "self::request_snapshots_after_undo( \$before['spec'] );" ) && false !== strpos( $src( 'class-mobo-core-data-health-repair.php' ), "'data_health_undo'" ), '#59: a successful undo requests a full snapshot' );

// H2 index-friendly exact joins.
$sql = Mobo_Core_Database_Charset::exact_eq_sql( 'h.product_guid', 'm.remote_guid', 'utf8mb4_unicode_520_ci' );
check( '(h.product_guid = CONVERT(m.remote_guid USING utf8mb4) COLLATE utf8mb4_unicode_520_ci AND BINARY h.product_guid = BINARY m.remote_guid)' === $sql, 'H2: indexed side compared in its own collation + BINARY exact filter' );
check( 'BINARY a = BINARY b' === Mobo_Core_Database_Charset::exact_eq_sql( 'a', 'b', '' ), 'H2: unknown collation falls back to the old exact form' );
check( 'BINARY a = BINARY b' === Mobo_Core_Database_Charset::exact_eq_sql( 'a', 'b', 'x; DROP' ), 'H2: a bad collation name is never interpolated' );
$sh = $src( 'class-mobo-core-sync-health.php' );
check( 0 === substr_count( $sh, 'AND BINARY h.product_guid = BINARY m.remote_guid"' ) && 2 === substr_count( $sh, 'self::guid_join_sql( $health_table )' ), 'H2: both sync-health joins use it' );
check( false !== strpos( $rr, 'WHERE connection_id = %d AND product_guid = %s AND BINARY product_guid = BINARY %s LIMIT 1' ), 'H2: revision recovery lookup is indexable and connection-scoped' );
check( false !== strpos( $src( 'class-mobo-core-data-health-detectors.php' ), "Mobo_Core_Database_Charset::exact_eq( 'pr.product_guid', \$products, 'product_guid', 'c.product_guid' )" ), 'H2: data-health orphan NOT EXISTS uses it' );

// H3.
check( $R::unflagged_answer_authoritative( 100, 100 ) && ! $R::unflagged_answer_authoritative( 99, 100 ), 'H3: an unflagged answer never moves a watermark down' );
check( false !== strpos( $rr, "max( absint( \$incoming ), absint( \$watermark ) ) );" ), 'H3: the request stores the revision the answer must reach' );
check( false !== strpos( $rr, '! self::has_unanswered_request( $guid )' ), 'H3: no grace window in is_authoritative' );

// M5.
check( T_ES::is_single_page_variant_snapshot( array( 'pageNumber' => 1, 'isLastPage' => true ) ), 'M5: single-page snapshot coalesces' );
check( ! T_ES::is_single_page_variant_snapshot( array( 'pageNumber' => 1, 'isLastPage' => false ) ), 'M5: page 1 of many never supersedes' );
check( ! T_ES::is_single_page_variant_snapshot( array( 'pageNumber' => 2, 'isLastPage' => true ) ), 'M5: last page of many never supersedes page 1' );
check( ! T_ES::is_single_page_variant_snapshot( array( 'pageNumber' => 1, 'hasMore' => true ) ), 'M5: hasMore = multi-page' );
check( false !== strpos( $src( 'class-mobo-core-sync-event-store.php' ), '&& self::is_single_page_variant_snapshot( $payload );' ), 'M5: wired into the coalescing rule' );

// M6 (G4 redesign).
check( false !== strpos( $ps, "'mobo_core_missing_variants_capped' === \$finalize_code" ) && false !== strpos( $ps, "'deleteFile' => false, 'deferSeconds' => 300" ), 'M6: per-run retire cap = partial progress (no attempt spent), not a retryable error' );

// M8.
check( false !== strpos( $ps, "'inheritedRunActive' => true" ), 'M8: a healthy inherited run is not cancelled' );

// L6.
check( false !== strpos( $ps, 'private function product_updated_completes_simple( $item, $result, $product_id )' ) && false !== strpos( $ps, "\$product->is_type( 'simple' )" ), 'L6: a complete Simple apply answers its request' );

// L7.
check( false !== strpos( $src( 'class-mobo-core-sync-event-store.php' ), 'public static function invalidate_summary_cache()' ), 'L7: summary cache invalidation is callable from revision recovery' );
$sv = $src( 'class-mobo-core-stuck-variable-detector.php' );
check( false !== strpos( $sv, "\$ids   = array_slice( \$cached['ids'], 0, 10 );" ) && false === strpos( $sv, 'self::find( 10 )' ), 'L7: admin notice uses the cached IDs (no query per wp-admin page)' );

// L8.
check( T_PD::quarantined_skip_needs_write( null, 5, $now ), 'L8: first skip is written' );
check( ! T_PD::quarantined_skip_needs_write( array( 'productId' => 5, 'at' => $now - 600 ), 5, $now ), 'L8: repeat skip within an hour is coalesced (no option rewrite)' );
check( T_PD::quarantined_skip_needs_write( array( 'productId' => 5, 'at' => $now - 4000 ), 5, $now ), 'L8: refreshed after an hour' );
check( false !== strpos( $src( 'class-mobo-core-product-delta.php' ), 'const QUARANTINED_SKIPS_MAX = 2000;' ), 'L8: capped at 2000 rows' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
