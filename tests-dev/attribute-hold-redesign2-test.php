<?php
/**
 * Standalone test (fix-attr-hold-redesign2-1122): review fixes of the attribute-hold redesign.
 *  1 every hold write is a compare-and-swap: a concurrent problem (which cancels a pending release)
 *    is never overwritten by a stale copy; a pending release is decided on the stored value; the
 *    sweep takes the product lock non-blocking (busy = skipped);
 *  2 the sweep handles only the current Connection's held products;
 *  4 unrelated clean events no longer defeat the backoff (held answer, 4/day cap);
 *  5 hold / taint writes are verified (false = keep the page for a retry);
 *  8 fallback-syncId page ledgers are per delivery (revision);
 *  9 legacy holds are spread over 30 min;
 * 11 holds of trashed / deleted / excluded products are dropped and their report closed;
 *  3, 6, 7, 10: wiring checks (the integration suite drives them end to end).
 *
 * Run: php tests-dev/attribute-hold-redesign2-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['t_meta']        = array();
$GLOBALS['t_snapshots']   = array();
$GLOBALS['t_resolved']    = array();
$GLOBALS['t_interfere']   = null;  // callable run once before the next CAS write of META
$GLOBALS['t_fail_key']    = '';    // meta key whose writes silently fail
$GLOBALS['t_conn']        = 1;
$GLOBALS['t_posts']       = array();
$GLOBALS['t_busy']        = array();
$GLOBALS['t_excluded']    = array();
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_cache_delete( $id, $g = '' ) { return true; }
function get_post_meta( $id, $k, $s = false ) { return $GLOBALS['t_meta'][ $id ][ $k ] ?? ''; }
function t_interfere( $k ) {
	if ( '_mbcore_attribute_hold' === $k && is_callable( $GLOBALS['t_interfere'] ) ) {
		$f = $GLOBALS['t_interfere'];
		$GLOBALS['t_interfere'] = null;
		$f();
	}
}
if ( ! function_exists( 'wp_slash' ) ) { function wp_slash( $v ) { return is_string( $v ) ? addslashes( $v ) : $v; } }
function update_post_meta( $id, $k, $v, $prev = '' ) { $v = is_string( $v ) ? stripslashes( $v ) : $v; /* like WordPress update_metadata(): the value is unslashed, the previous value is matched raw */
	t_interfere( $k );
	if ( $k === $GLOBALS['t_fail_key'] ) { return false; }
	if ( '' !== $prev && ( $GLOBALS['t_meta'][ $id ][ $k ] ?? null ) !== $prev ) { return false; }
	$GLOBALS['t_meta'][ $id ][ $k ] = $v;
	return true;
}
function add_post_meta( $id, $k, $v, $unique = false ) { $v = is_string( $v ) ? stripslashes( $v ) : $v;
	t_interfere( $k );
	if ( $k === $GLOBALS['t_fail_key'] ) { return false; }
	if ( $unique && isset( $GLOBALS['t_meta'][ $id ][ $k ] ) ) { return false; }
	$GLOBALS['t_meta'][ $id ][ $k ] = $v;
	return true;
}
function delete_post_meta( $id, $k, $v = '' ) { $v = is_string( $v ) ? stripslashes( $v ) : $v;
	t_interfere( $k );
	if ( '' !== $v && ( $GLOBALS['t_meta'][ $id ][ $k ] ?? null ) !== $v ) { return false; }
	unset( $GLOBALS['t_meta'][ $id ][ $k ] );
	return true;
}
function get_post( $id ) { return $GLOBALS['t_posts'][ $id ] ?? null; }
class Mobo_Core_Problem_Report {
	public static function record( $c, $a = array() ) { return 'id'; }
	public static function resolve( $c, $k, $cid = 0 ) { $GLOBALS['t_resolved'][] = (string) $k; return 1; }
}
class Mobo_Core_Revision_Recovery {
	public static function request_full_snapshot( $guid, $pid = 0, $reason = '', $rev = 0, $renew = false, $renew_after = 1800 ) { $GLOBALS['t_snapshots'][] = $guid; return true; }
	public static function product_guid( $pid ) { return 'g' . $pid; }
}
class Mobo_Core_Connection_Context {
	public static function get_effective_connection_id() { return $GLOBALS['t_conn']; }
}
class Mobo_Core_Product_Concurrency {
	public static function acquire_product_lock( $guid, $wait = 5, $ttl = 180 ) { return in_array( $guid, $GLOBALS['t_busy'], true ) ? false : 'lock-' . $guid; }
	public static function release_product_lock( $lock ) { return true; }
}
class Mobo_Core_Product_Exclusions {
	public static function is_local_product_excluded( $pid ) { return in_array( $pid, $GLOBALS['t_excluded'], true ); }
}
/* Minimal $wpdb for the sweep: the due query returns the held products whose due meta is due
 * and whose Connection meta is missing or the queried Connection (as the SQL does). */
class T_Wpdb {
	public $postmeta = 'wp_postmeta';
	private $conn = 0;
	public function prepare( $q, ...$a ) { if ( false !== strpos( $q, 'CAST(d.meta_value' ) ) { $this->conn = (int) $a[3]; } return $q; }
	public function get_col( $q ) {
		if ( false === strpos( $q, 'CAST(d.meta_value' ) ) { return array(); }
		$out = array();
		foreach ( $GLOBALS['t_meta'] as $id => $meta ) {
			$due  = isset( $meta['_mbcore_attr_recheck_due'] ) ? (int) $meta['_mbcore_attr_recheck_due'] : null;
			$conn = $meta['_mbcore_attr_hold_conn'] ?? null;
			if ( null !== $due && $due <= time() && ( 0 === $this->conn || null === $conn || (string) $this->conn === $conn ) ) { $out[] = $id; }
		}
		return $out;
	}
}
$GLOBALS['wpdb'] = new T_Wpdb();

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-attribute-hold.php';
$H = 'Mobo_Core_Attribute_Hold';
function hold( $pid ) { $h = get_post_meta( $pid, '_mbcore_attribute_hold', true ); return '' === $h ? null : json_decode( $h, true ); }
function product( $pid, $status = 'publish' ) { $GLOBALS['t_posts'][ $pid ] = (object) array( 'ID' => $pid, 'post_type' => 'product', 'post_status' => $status ); }
function make_due( $pid ) { $h = hold( $pid ); $h['recheckDueAt'] = time() - 1; $GLOBALS['t_meta'][ $pid ]['_mbcore_attribute_hold'] = json_encode( $h ); $GLOBALS['t_meta'][ $pid ]['_mbcore_attr_recheck_due'] = (string) ( time() - 1 ); }

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$p = array( array( 'reason' => 'delimiter', 'attribute' => 'a', 'values' => array( 'x|y' ) ) );
$src_ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$src_pw = (string) file_get_contents( $inc . 'class-mobo-core-problem-wiring.php' );

echo "1 CAS: a concurrent problem is never overwritten\n";
product( 10 );
$H::hold( 10, 'g10', $p, 'variants', '', 5 );
$GLOBALS['t_meta'][10]['mobo_sync_incomplete'] = '0';
$H::note_clean_page( 10, 'gen-ok', 1, true, true, 6 );
check( 'release' === $H::generation_completed( 10, array( 'syncId' => 'gen-ok', 'revision' => 6 ) ) && hold( 10 )['releasePending'] > 0, 'a clean generation records a pending release' );
$GLOBALS['t_interfere'] = function () use ( $H, $p ) { $H::hold( 10, 'g10', $p, 'variants', 'gen-bad', 7 ); }; // a held page lands meanwhile
check( false === $H::maybe_release( 10, 'g10' ), 'a held page landing between the read and the release keeps the product held ...' );
check( null !== hold( 10 ) && 0 === hold( 10 )['releasePending'], '... and its cancelled release is not written back' );
$GLOBALS['t_interfere'] = function () use ( $H, $p ) { $H::hold( 10, 'g10', $p, 'product', '', 8 ); };
$H::clean_event( 10 );
check( isset( hold( 10 )['origins']['product'] ), 'a concurrent product origin survives a clean-event write (re-read + re-apply)' );
$GLOBALS['t_interfere'] = function () use ( $H, $p ) { $H::hold( 10, 'g10', $p, 'variants', '', 9 ); };
$H::release( 10, 'g10', 'test' ); // even the unconditional delete is CAS: it re-reads, then deletes
check( null === hold( 10 ), 'an unconditional release re-reads and deletes what is stored (no stale delete)' );
product( 11 );
$H::hold( 11, 'g11', $p, 'variants', '', 5 );
$H::note_clean_page( 11, 'gen-a', 1, true, true, 6 );
$H::generation_completed( 11, array( 'syncId' => 'gen-a', 'revision' => 6 ) );
$GLOBALS['t_meta'][11]['mobo_sync_incomplete'] = '0';
$H::taint( 11, 'gen-a' ); // the releasing generation got tainted afterwards
check( false === $H::maybe_release( 11, 'g11' ) && null !== hold( 11 ), 'a pending release of a generation tainted since is not completed' );

echo "1b sweep: product lock, busy = skipped\n";
product( 12 );
$H::hold( 12, 'g12', $p, 'variants', '', 5 );
make_due( 12 );
$GLOBALS['t_busy'] = array( 'g12' );
$GLOBALS['t_snapshots'] = array();
$r = $H::sweep( 20 );
check( 1 === $r['busy'] && array() === $GLOBALS['t_snapshots'] && hold( 12 )['recheckDueAt'] <= time(), 'a product being applied is skipped (lock busy), nothing written' );
$GLOBALS['t_busy'] = array();
$r = $H::sweep( 20 );
check( in_array( 'g12', $GLOBALS['t_snapshots'], true ) && hold( 12 )['recheckDueAt'] > time(), 'next tick: requested under the lock' );

echo "2 sweep is Connection-scoped\n";
$GLOBALS['t_meta'] = array();
product( 20 );
product( 21 );
$GLOBALS['t_conn'] = 1;
$H::hold( 20, 'g20', $p, 'variants', '', 5 );
$GLOBALS['t_conn'] = 2;
$H::hold( 21, 'g21', $p, 'variants', '', 5 );
make_due( 20 );
make_due( 21 );
check( '1' === get_post_meta( 20, '_mbcore_attr_hold_conn' ) && '2' === get_post_meta( 21, '_mbcore_attr_hold_conn' ), 'the hold records its Connection' );
$GLOBALS['t_conn'] = 1;
$GLOBALS['t_snapshots'] = array();
$H::sweep( 20 );
check( array( 'g20' ) === $GLOBALS['t_snapshots'] && hold( 21 )['recheckDueAt'] <= time(), 'Connection 1 asks only for its own product; product 21 untouched (no backoff advanced)' );
$GLOBALS['t_conn'] = 2;
$H::sweep( 20 );
check( array( 'g20', 'g21' ) === $GLOBALS['t_snapshots'], 'Connection 2 asks for its own product' );
product( 22 );
$GLOBALS['t_conn'] = 2;
$H::hold( 22, 'g22', $p, 'variants', '', 5 );
make_due( 22 );
unset( $GLOBALS['t_meta'][22]['_mbcore_attr_hold_conn'] ); // a hold whose Connection meta is not there (yet)
$GLOBALS['t_conn'] = 1;
$GLOBALS['t_snapshots'] = array();
$r = $H::sweep( 20 );
check( array() === $GLOBALS['t_snapshots'] && 1 === $r['foreign'] && '2' === get_post_meta( 22, '_mbcore_attr_hold_conn' ), 'without the Connection meta the owner is resolved (and stored); another Connection never asks for it' );

echo "4 backoff: unrelated clean events\n";
$t0 = 1700000000;
$h  = $H::on_problem( null, 'variants', array( 'x' ), 'gen', 5, 'g', $t0 );
$h  = $H::after_request( $h, $t0 + 1800 );
$h  = $H::on_problem( $h, 'variants', array( 'x' ), 'gen2', 6, 'g', $t0 + 2000 ); // the answer came back held
$due = $h['recheckDueAt'];
$c  = $H::on_clean_event( $h, $t0 + 3000 );
check( 1 === $h['answerHeld'] && $due === $c['recheckDueAt'], 'after a held answer a clean event does not bring the recheck forward' );
$c2 = $H::on_clean_event( $H::on_clean_answer( $h ), $t0 + 3000 );
check( $c2['recheckDueAt'] < $due && 1 === $c2['dueByClean'], 'a clean answer re-enables it' );
$h = $H::on_problem( null, 'variants', array( 'x' ), 'gen', 5, 'g', $t0 );
$requests = 0;
for ( $t = $t0; $t < $t0 + 86400; $t += 60 ) {
	$h = $H::on_clean_event( $h, $t );
	if ( $h['recheckDueAt'] <= $t ) { $h = $H::after_request( $h, $t ); $requests++; }
}
check( count( $h['cleanRequests'] ) <= $H::CLEAN_DAILY_CAP && $requests <= 7 + $H::CLEAN_DAILY_CAP, "a clean event every minute: {$requests} requests/day, " . count( $h['cleanRequests'] ) . ' brought forward (cap 4)' );

echo "5 verified writes\n";
$GLOBALS['t_meta'] = array();
product( 30 );
$GLOBALS['t_fail_key'] = '_mbcore_attr_tainted_gens';
check( false === $H::hold( 30, 'g30', $p, 'variants', 'gen-x', 5 ), 'a taint that does not stick: hold() reports failure (the page is kept)' );
$GLOBALS['t_fail_key'] = '_mbcore_attribute_hold';
check( false === $H::hold( 31, 'g31', $p, 'variants', '', 5 ), 'a hold that does not stick: failure' );
$GLOBALS['t_fail_key'] = '';
check( true === $H::hold( 32, 'g32', $p, 'variants', 'gen-y', 5 ) && $H::is_tainted( 32, 'gen-y' ), 'normal case: stored and tainted' );
check( true === $H::hold( 0, 'g-new', $p, 'product' ), 'a not-yet-created product is only reported (nothing to store)' );

echo "8 fallback ledgers per delivery\n";
$fb = 'no-sync-id-g33';
$H::hold( 33, 'g33', $p, 'variants', $fb, 5 );
$H::note_clean_page( 33, $fb, 1, false, false, 100 );
$H::note_clean_page( 33, $fb, 2, true, false, 101 ); // another delivery's last page
check( false === $H::generation_finalizable( 33, $fb, 101 ) && false === $H::generation_finalizable( 33, $fb, 100 ), 'pages of different deliveries never complete each other' );
$H::note_clean_page( 33, $fb, 1, false, false, 101 );
check( true === $H::generation_finalizable( 33, $fb, 101 ), 'all pages of ONE delivery since the problem lift the fallback taint' );
check( false !== strpos( $src_ps, 'Mobo_Core_Attribute_Hold::note_clean_page( $product_id, $sync_id, 1, true, true, $source_revision );' ), 'the authoritative simple snapshot writes the page ledger too' );

echo "9 legacy jitter\n";
$a = $H::normalize( array( 'reasons' => array( 'x' ), 'at' => 1 ), $t0 );
$b = $H::normalize( array( 'reasons' => array( 'y' ), 'at' => 2 ), $t0 );
check( $a['recheckDueAt'] >= $t0 + $H::CLEAN_DELAY && $a['recheckDueAt'] <= $t0 + $H::CLEAN_DELAY + $H::LEGACY_JITTER && $a['recheckDueAt'] === $H::normalize( array( 'reasons' => array( 'x' ), 'at' => 1 ), $t0 )['recheckDueAt'], 'legacy holds are due within 2 min + 0..30 min, stable per record' );
check( $a['recheckDueAt'] !== $b['recheckDueAt'], 'different records spread out' );

echo "11 trashed / deleted / excluded products\n";
$GLOBALS['t_meta'] = array();
$GLOBALS['t_resolved'] = array();
$GLOBALS['t_conn'] = 1;
foreach ( array( 40, 41, 42 ) as $id ) { product( $id ); $H::hold( $id, 'g' . $id, $p, 'variants', '', 5 ); make_due( $id ); }
product( 40, 'trash' );
unset( $GLOBALS['t_posts'][41] );
$GLOBALS['t_excluded'] = array( 42 );
$GLOBALS['t_snapshots'] = array();
$r = $H::sweep( 20 );
check( 2 === $r['dropped'] && null === hold( 41 ) && null === hold( 42 ) && array() === $GLOBALS['t_snapshots'], 'deleted / excluded: their holds are dropped, never rechecked' );
check( in_array( 'g41', $GLOBALS['t_resolved'], true ) && in_array( 'g42', $GLOBALS['t_resolved'], true ), 'and their reports closed' );
check( null !== hold( 40 ) && 1 === $r['parked'] && ! in_array( 'g40', $GLOBALS['t_resolved'], true ), 'trashed (redesign4): the hold stays (a restore is never sellable with the held data), rechecks parked' );

echo "3 6 7 10 wiring\n";
$gap  = strpos( $src_ps, "Mobo_Core_Revision_Recovery::snapshot_gap( (string) \$state['guid'], \$sync_id, \$page, ! self::result_completes_snapshot( \$data ) );" );
$held = strpos( $src_ps, "if ( isset( \$data['skippedBecause'] ) && 'attribute_hold' === (string) \$data['skippedBecause'] ) {" );
$ask  = strpos( $src_ps, "'authoritative_answer_incomplete', 0, true );" );
check( false !== $gap && false !== $held && false !== $ask && $gap < $held && $held < $ask, '3: a held page returns before the authoritative_answer_incomplete re-ask' );
$pre  = strpos( $src_ps, '$page_problems = $this->variant_completeness_problems( $desired_attributes, $variants );' );
$mark = strpos( $src_ps, "'Authoritative Variant topology crash marker could not be persisted before mutation.'" );
check( false !== $pre && false !== $mark && $pre < $mark, '6: completeness is checked against the desired attributes before the crash marker' );
check( false !== strpos( $src_ps, '$page_wrote = $parent_mutated || $updated > 0 || $unchanged > 0 || $resume[\'offset\'] > 0;' ) && false !== strpos( $src_ps, "if ( ! \$page_wrote ) {\n\t\t\t\t\t\$this->rollback_page_markers_after_hold(" ), '6: markers are restored only when the page wrote nothing' );
check( false !== strpos( $src_pw, "AND NOT EXISTS ( SELECT 1 FROM {\$wpdb->postmeta} h WHERE h.post_id = woo_product_id AND h.meta_key = '_mbcore_attribute_hold' AND h.meta_value <> '' )" ), '7: no product_sync_incomplete report for a held product' );
check( false !== strpos( $src_ps, 'if ( ! is_array( $variant ) || ! $this->variant_reaches_upsert( $variant ) ) {' ) && false !== strpos( $src_ps, 'if ( empty( $page_problems ) && ! $page_simple_candidate ) {' ), '10: no-GUID / merchant-trashed variants and the simple single variant are not row-checked' );
check( 4 === substr_count( $src_ps, 'if ( ! $this->hold_attribute_problems(' ) && false !== strpos( $src_ps, "throw new RuntimeException( 'Attribute hold could not be stored durably.' );" ), '5: every hold site keeps the event when the hold did not stick' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
