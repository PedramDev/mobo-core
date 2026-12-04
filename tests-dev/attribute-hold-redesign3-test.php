<?php
/**
 * Standalone test (fix-attr-hold-redesign3-1122): remaining review items of the attribute hold.
 *  1 per-variant checks of a variants page skip variants that never reach upsert (no GUID,
 *    merchant-trashed); the desired attribute rows stay checked (source check; the
 *    integration suite drives it end to end);
 *  2 a held multi-page answer neither re-asks (authoritative_answer_incomplete) nor resets the
 *    backoff: only a complete, untainted generation is a clean answer;
 *  3 the hold CAS is a real compare-and-swap ($wpdb UPDATE / DELETE WHERE meta_value, rows
 *    affected): a hold released meanwhile is never resurrected; the sweep converts legacy
 *    holds and drops gone products under the product lock;
 *  4 trashed / deleted / excluded products drop their hold immediately; the sweep also
 *    selects held products whose post is trashed or missing.
 *
 * Run: php tests-dev/attribute-hold-redesign3-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['t_meta']      = array();
$GLOBALS['t_snapshots'] = array();
$GLOBALS['t_resolved']  = array();
$GLOBALS['t_interfere'] = null;  // callable run once before the next CAS write of META
$GLOBALS['t_conn']      = 1;
$GLOBALS['t_posts']     = array();
$GLOBALS['t_busy']      = array();
$GLOBALS['t_excluded']  = array();
$GLOBALS['t_cas_sql']   = 0;     // CAS writes that went through $wpdb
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
/* WordPress semantics: with a previous value and no row for the key at all, update_metadata ADDS it. */
if ( ! function_exists( 'wp_slash' ) ) { function wp_slash( $v ) { return is_string( $v ) ? addslashes( $v ) : $v; } }
function update_post_meta( $id, $k, $v, $prev = '' ) { $v = is_string( $v ) ? stripslashes( $v ) : $v; /* like WordPress update_metadata(): the value is unslashed, the previous value is matched raw */
	t_interfere( $k );
	if ( '' !== $prev && isset( $GLOBALS['t_meta'][ $id ][ $k ] ) && $GLOBALS['t_meta'][ $id ][ $k ] !== $prev ) { return false; }
	$GLOBALS['t_meta'][ $id ][ $k ] = $v;
	return true;
}
function add_post_meta( $id, $k, $v, $unique = false ) { $v = is_string( $v ) ? stripslashes( $v ) : $v;
	t_interfere( $k );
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
/* $wpdb: the sweep queries (due, legacy, gone), the exclusion scan, and the CAS UPDATE / DELETE
 * (WHERE post_id, meta_key, meta_value; returns the rows affected). */
class T_Wpdb {
	public $postmeta = 'wp_postmeta';
	public $posts    = 'wp_posts';
	private $args    = array();
	public function prepare( $q, ...$a ) { $this->args[ $q ] = ( 1 === count( $a ) && is_array( $a[0] ) ) ? array_values( $a[0] ) : $a; return $q; }
	private function conn_ok( $meta, $conn ) {
		$c = $meta['_mbcore_attr_hold_conn'] ?? null;
		return 0 === $conn || null === $c || (string) $conn === $c;
	}
	public function get_col( $q ) {
		$a   = $this->args[ $q ] ?? array();
		$out = array();
		foreach ( $GLOBALS['t_meta'] as $id => $meta ) {
			$held = '' !== ( $meta['_mbcore_attribute_hold'] ?? '' );
			if ( false !== strpos( $q, 'CAST(d.meta_value' ) ) {
				$due = isset( $meta['_mbcore_attr_recheck_due'] ) ? (int) $meta['_mbcore_attr_recheck_due'] : null;
				if ( null !== $due && $due <= time() && $this->conn_ok( $meta, (int) $a[3] ) ) { $out[] = $id; }
			} elseif ( false !== strpos( $q, "p.post_status <> 'trash'" ) ) { /* parked holds restored by any path */
				$post = $GLOBALS['t_posts'][ $id ] ?? null;
				if ( (string) $a[2] === ( $meta['_mbcore_attr_recheck_due'] ?? '' ) && null !== $post && 'trash' !== $post->post_status && $this->conn_ok( $meta, (int) $a[3] ) ) { $out[] = $id; }
			} elseif ( false !== strpos( $q, 'p.ID IS NULL AND' ) ) { /* gone: post missing */
				$post = $GLOBALS['t_posts'][ $id ] ?? null;
				if ( $held && null === $post && $this->conn_ok( $meta, (int) $a[2] ) ) { $out[] = $id; }
			} elseif ( false !== strpos( $q, 'd.meta_id IS NULL' ) ) {
				if ( $held && ! isset( $meta['_mbcore_attr_recheck_due'] ) ) { $out[] = $id; }
			} elseif ( false !== strpos( $q, 'c.meta_id IS NULL' ) ) { /* exclusion scan */
				if ( $held && $this->conn_ok( $meta, (int) $a[2] ) ) { $out[] = $id; }
			}
		}
		return $out;
	}
	/* CAS statements (byte-exact compare, as BINARY meta_value = %s does). */
	public function query( $q ) {
		$a = $this->args[ $q ] ?? array();
		if ( false !== strpos( $q, 'AND 0 = ( SELECT n FROM' ) ) { /* side metas, only while unheld */
			$pid  = (int) $a[0];
			$hkey = $a[ count( $a ) - 1 ];
			if ( '' !== ( $GLOBALS['t_meta'][ $pid ][ $hkey ] ?? '' ) ) { return 0; }
			$n = 0;
			foreach ( array_slice( $a, 1, count( $a ) - 3 ) as $key ) {
				if ( isset( $GLOBALS['t_meta'][ $pid ][ $key ] ) ) { unset( $GLOBALS['t_meta'][ $pid ][ $key ] ); $n++; }
			}
			return $n;
		}
		if ( 0 === strpos( $q, 'UPDATE' ) && false !== strpos( $q, 'BINARY meta_value = %s' ) ) {
			list( $new, $pid, $key, $old ) = $a;
			t_interfere( $key );
			$GLOBALS['t_cas_sql']++;
			$cur = $GLOBALS['t_meta'][ $pid ][ $key ] ?? null;
			if ( null === $cur || $cur !== $old ) { return 0; }
			$GLOBALS['t_meta'][ $pid ][ $key ] = $new;
			return 1;
		}
		if ( 0 === strpos( $q, 'DELETE' ) && false !== strpos( $q, 'BINARY meta_value = %s' ) ) {
			list( $pid, $key, $old ) = $a;
			t_interfere( $key );
			$GLOBALS['t_cas_sql']++;
			$cur = $GLOBALS['t_meta'][ $pid ][ $key ] ?? null;
			if ( null === $cur || $cur !== $old ) { return 0; }
			unset( $GLOBALS['t_meta'][ $pid ][ $key ] );
			return 1;
		}
		return false;
	}
}
$GLOBALS['wpdb'] = new T_Wpdb();

$root = __DIR__ . '/../wp-content/plugins/mobo-core/';
$inc  = $root . 'includes/';
require $inc . 'class-mobo-core-attribute-hold.php';
$H = 'Mobo_Core_Attribute_Hold';
function hold( $pid ) { $h = get_post_meta( $pid, '_mbcore_attribute_hold', true ); return '' === $h ? null : json_decode( $h, true ); }
function product( $pid, $status = 'publish', $type = 'product' ) { $GLOBALS['t_posts'][ $pid ] = (object) array( 'ID' => $pid, 'post_type' => $type, 'post_status' => $status ); }
function make_due( $pid ) { $h = hold( $pid ); $h['recheckDueAt'] = time() - 1; $GLOBALS['t_meta'][ $pid ]['_mbcore_attribute_hold'] = json_encode( $h ); $GLOBALS['t_meta'][ $pid ]['_mbcore_attr_recheck_due'] = (string) ( time() - 1 ); }
function reset_out() { $GLOBALS['t_snapshots'] = array(); $GLOBALS['t_resolved'] = array(); }
/** The body of one method of a source file. */
function method_body( $src, $name ) {
	$start = strpos( $src, 'function ' . $name . '(' );
	if ( false === $start ) { return ''; }
	$next = strpos( $src, "\n\t/**", $start );
	return substr( $src, $start, false === $next ? 6000 : $next - $start );
}

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$p      = array( array( 'reason' => 'delimiter', 'attribute' => 'a', 'values' => array( 'x|y' ) ) );
$src_ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$src_st = (string) file_get_contents( $inc . 'class-mobo-core-settings.php' );
$src_mc = (string) file_get_contents( $root . 'mobo-core.php' );

echo "1 per-variant checks only for variants that reach upsert\n";
$vp = method_body( $src_ps, 'variant_page_attribute_problems' );
check( false !== strpos( $vp, 'if ( ! is_array( $variant ) || ! $this->variant_reaches_upsert( $variant ) ) {' ), 'the per-variant loop (names, values, duplicate selections) skips no-GUID / merchant-trashed variants' );
check( false !== strpos( $vp, '$problems   = $this->attribute_rows_problems( is_array( $desired_attributes ) ? $desired_attributes : array() );' )
	&& strpos( $vp, 'attribute_rows_problems(' ) < strpos( $vp, 'variant_reaches_upsert' ), 'the desired attribute rows stay checked unfiltered' );

echo "2 a held multi-page answer: no re-ask, no backoff reset\n";
$fr = method_body( $src_ps, 'finish_revision_recovery' );
check( false !== strpos( $fr, 'Mobo_Core_Attribute_Hold::exists( $product_id )' ) && false !== strpos( $fr, "&& '' !== \$guid && ! \$attribute_held ) {" ), 'the authoritative_answer_incomplete re-ask is skipped while the product is attribute-held' );
product( 10 );
$H::hold( 10, 'g10', $p, 'variants', '', 5 );
$H::request_recheck( 10, hold( 10 ) );                       // a recheck was sent ...
$H::hold( 10, 'g10', $p, 'variants', 'gen-a', 6 );           // ... page 1 of its answer is held
$due = hold( 10 )['recheckDueAt'];
$H::note_clean_page( 10, 'gen-a', 2, true, false, 6 );       // page 2 (last) is clean
check( 1 === hold( 10 )['answerHeld'], 'a clean page of a held answer is not a clean answer (answerHeld stays)' );
$H::clean_event( 10 );
check( $due === hold( 10 )['recheckDueAt'] && 0 === hold( 10 )['dueByClean'], '... so a clean event after it does not reset the backoff' );
$H::generation_completed( 10, array( 'syncId' => 'gen-a', 'tainted' => $H::is_tainted( 10, 'gen-a' ), 'revision' => 6 ) );
check( 1 === hold( 10 )['answerHeld'], 'the tainted generation completing is not a clean answer either' );
$H::generation_completed( 10, array( 'syncId' => 'gen-b', 'tainted' => false, 'revision' => 7, 'evidence' => 'incomplete' ) );
check( 1 === hold( 10 )['answerHeld'], 'incomplete page evidence is not a clean answer' );
$H::generation_completed( 10, array( 'syncId' => 'gen-c', 'tainted' => false, 'revision' => 5, 'evidence' => 'ok' ) );
check( 1 === hold( 10 )['answerHeld'], 'a complete generation older than the held event is not a clean answer' );
$H::note_clean_page( 10, 'gen-d', 1, false, false, 8 );
$H::note_clean_page( 10, 'gen-d', 2, true, false, 8 );
check( 'release' === $H::generation_completed( 10, array( 'syncId' => 'gen-d', 'tainted' => false, 'revision' => 8 ) ) && 0 === hold( 10 )['answerHeld'], 'a complete, untainted generation is the clean answer (answerHeld cleared, release pending)' );

echo "3 real CAS: never resurrect a released hold\n";
product( 20 );
$H::hold( 20, 'g20', $p, 'variants', '', 5 );
$sql0 = $GLOBALS['t_cas_sql'];
$GLOBALS['t_interfere'] = function () { unset( $GLOBALS['t_meta'][20]['_mbcore_attribute_hold'] ); }; // released concurrently
$r = $H::mutate( 20, function ( $h ) { if ( null === $h ) { return false; } $h['backoffStep'] = 3; return $h; } );
check( null === hold( 20 ) && false === $r['changed'] && $GLOBALS['t_cas_sql'] > $sql0, 'a hold deleted between the read and the write is not re-added from the stale copy ($wpdb UPDATE, 0 rows)' );
$H::hold( 21, 'g21', $p, 'variants', '', 5 );
product( 21 );
$GLOBALS['t_interfere'] = function () use ( $H, $p ) { $H::hold( 21, 'g21', $p, 'product', '', 9 ); };
$H::clean_event( 21 );
check( isset( hold( 21 )['origins']['product'] ) && isset( hold( 21 )['origins']['variants'] ), 'a concurrent change: 0 rows, re-read, re-applied (no lost origin)' );
$GLOBALS['t_interfere'] = function () use ( $H, $p ) { $H::hold( 21, 'g21', $p, 'variants', '', 10 ); };
$H::release( 21, 'g21', 'test' );
check( null === hold( 21 ), 'the release is a compare-and-delete that re-reads on a concurrent change' );
$H::taint( 22, 'gen-t1' );
$GLOBALS['t_interfere'] = null;
$H::taint( 22, 'gen-t2' );
check( $H::is_tainted( 22, 'gen-t1' ) && $H::is_tainted( 22, 'gen-t2' ), 'taint list writes use the same CAS (both taints kept)' );
$H::untaint( 22, 'gen-t1' );
check( ! $H::is_tainted( 22, 'gen-t1' ) && $H::is_tainted( 22, 'gen-t2' ), 'untaint by CAS' );

echo "3b sweep: legacy conversion and gone-product drop under the product lock\n";
product( 30 );
$legacy = json_encode( array( 'reasons' => array( 'delimiter' ), 'at' => time() - 7200, 'guid' => 'g30' ) );
$GLOBALS['t_meta'][30]['_mbcore_attribute_hold'] = $legacy;
$GLOBALS['t_busy'] = array( 'g30' );
$r = $H::sweep( 20 );
check( 1 === $r['busy'] && $legacy === get_post_meta( 30, '_mbcore_attribute_hold' ), 'a legacy hold of a product being applied is not rewritten (lock busy)' );
$GLOBALS['t_busy'] = array();
$H::sweep( 20 );
$c = json_decode( get_post_meta( 30, '_mbcore_attribute_hold' ), true );
check( is_array( $c ) && isset( $c['recheckDueAt'] ) && '' !== get_post_meta( 30, '_mbcore_attr_recheck_due' ), 'next tick: converted canonically and scheduled under the lock' );
product( 31 );
$H::hold( 31, 'g31', $p, 'variants', '', 5 );
make_due( 31 );
product( 31, 'trash' );
$GLOBALS['t_busy'] = array( 'g31' );
reset_out();
$r = $H::sweep( 20 );
check( 1 === $r['busy'] && 0 === $r['dropped'] && null !== hold( 31 ), 'a trashed product being applied is not touched outside its lock' );
$GLOBALS['t_busy'] = array();
$r = $H::sweep( 20 );
check( 1 === $r['parked'] && null !== hold( 31 ), 'next tick: a trashed product keeps its hold, its recheck parked under the lock (redesign4)' );
$src_h = (string) file_get_contents( $inc . 'class-mobo-core-attribute-hold.php' );
$sw    = method_body( $src_h, 'sweep' );
check( strpos( $sw, 'acquire_product_lock' ) < strpos( $sw, '$hold = self::read( $product_id );' ) && strpos( $sw, 'acquire_product_lock' ) < strpos( $sw, "self::release( \$product_id, \$guid, 'product_gone' );" ), 'read() and release() run only after the lock is taken' );

echo "4 trashed / deleted / excluded: dropped immediately\n";
foreach ( array( 40, 41, 42, 43 ) as $id ) { product( $id ); $H::hold( $id, 'g' . $id, $p, 'variants', '', 5 ); }
reset_out();
$H::handle_post_removed( 40 );   // before_delete_post
$H::handle_post_removed( 41 );   // before_delete_post
check( null === hold( 40 ) && null === hold( 41 ) && in_array( 'g40', $GLOBALS['t_resolved'], true ) && in_array( 'g41', $GLOBALS['t_resolved'], true ), 'a held product deleted drops its hold now and closes its report' );
check( '' === get_post_meta( 40, '_mbcore_attr_recheck_due' ) && '' === get_post_meta( 41, '_mbcore_attr_hold_conn' ), '... with its recheck schedule' );
product( 44, 'publish', 'post' );
$GLOBALS['t_meta'][44]['_mbcore_attribute_hold'] = '{"x":1}';
$H::handle_post_removed( 44 );
$H::handle_post_removed( 45 );   // unknown post
check( '{"x":1}' === get_post_meta( 44, '_mbcore_attribute_hold' ), 'other post types are ignored' );
unset( $GLOBALS['t_meta'][44] );
$GLOBALS['t_meta'][43]['_mbcore_attr_hold_conn'] = '2';  // another Connection's product
$GLOBALS['t_excluded'] = array( 42, 43 );
reset_out();
$dropped = $H::handle_exclusions_changed();
check( 1 === $dropped && null === hold( 42 ) && in_array( 'g42', $GLOBALS['t_resolved'], true ), 'an exclusion change drops the holds of now-excluded products' );
check( null !== hold( 43 ), "another Connection's held product is left to its own Connection" );
check( false !== strpos( $src_st, "if ( \$changed && 'mobo_core_excluded_product_urls' === \$key && function_exists( 'do_action' ) ) {" )
	&& 2 === substr_count( $src_st, 'self::maybe_signal_exclusions( $key, ' ), 'Mobo_Core_Settings signals exclusion changes (update and delete; the list is Connection-scoped, option hooks miss it)' );
check( false !== strpos( $src_mc, "add_action( 'trashed_post', array( 'Mobo_Core_Attribute_Hold', 'handle_post_trashed' ), 10, 1 );" )
	&& false !== strpos( $src_mc, "add_action( 'before_delete_post', array( 'Mobo_Core_Attribute_Hold', 'handle_post_removed' ), 10, 1 );" )
	&& false !== strpos( $src_mc, "add_action( 'mobo_core_product_exclusions_changed', array( 'Mobo_Core_Attribute_Hold', 'handle_exclusions_changed' ), 10, 0 );" ), 'the hooks are registered' );

echo "4b sweep selects missing held products (not only due ones); trashed ones keep the hold\n";
foreach ( array( 50, 51, 52 ) as $id ) { product( $id ); $H::hold( $id, 'g' . $id, $p, 'variants', '', 5 ); }
product( 50, 'trash' );
unset( $GLOBALS['t_posts'][51] );                        // deleted without the hook
$GLOBALS['t_meta'][52]['_mbcore_attr_hold_conn'] = '2';
product( 52, 'trash' );
reset_out();
$r = $H::sweep( 20 );
check( null !== hold( 50 ) && null === hold( 51 ) && 1 === $r['dropped'] && array() === $GLOBALS['t_snapshots'], 'a held product whose post is missing is dropped though not due; a trashed one keeps its hold' );
check( null !== hold( 52 ), "another Connection's trashed product is left to its own sweep" );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
