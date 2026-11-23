<?php
/**
 * Standalone test (fix-attr-hold-redesign5-1122):
 *  1 a parked hold (trashed product) is un-parked by every path out of the Trash: trashed_post
 *    (after the status change: a failed trash never parks), transition_post_status out of 'trash'
 *    (WC REST, WP-CLI, bulk editors, wp_untrash_post), and a sweep step for restores that fire no
 *    hook (direct SQL);
 *  2 mutate(): a landed compare-and-delete is the success (no re-read / re-apply).
 *
 * Run: php tests-dev/attribute-hold-redesign5-test.php   (PHP 7.4 and 8.x)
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
$GLOBALS['t_after']     = null;  // callable run once right after the next successful CAS UPDATE
$GLOBALS['t_after_delete'] = null; // callable run once right after the next successful CAS DELETE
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
function update_post_meta( $id, $k, $v, $prev = '' ) {
	t_interfere( $k );
	if ( '' !== $prev && isset( $GLOBALS['t_meta'][ $id ][ $k ] ) && $GLOBALS['t_meta'][ $id ][ $k ] !== $prev ) { return false; }
	$GLOBALS['t_meta'][ $id ][ $k ] = $v;
	return true;
}
function add_post_meta( $id, $k, $v, $unique = false ) {
	t_interfere( $k );
	if ( $unique && isset( $GLOBALS['t_meta'][ $id ][ $k ] ) ) { return false; }
	$GLOBALS['t_meta'][ $id ][ $k ] = $v;
	return true;
}
function delete_post_meta( $id, $k, $v = '' ) {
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
			if ( is_callable( $GLOBALS['t_after'] ) ) { $f = $GLOBALS['t_after']; $GLOBALS['t_after'] = null; $f(); }
			return 1;
		}
		if ( 0 === strpos( $q, 'DELETE' ) && false !== strpos( $q, 'BINARY meta_value = %s' ) ) {
			list( $pid, $key, $old ) = $a;
			t_interfere( $key );
			$GLOBALS['t_cas_sql']++;
			$cur = $GLOBALS['t_meta'][ $pid ][ $key ] ?? null;
			if ( null === $cur || $cur !== $old ) { return 0; }
			unset( $GLOBALS['t_meta'][ $pid ][ $key ] );
			if ( is_callable( $GLOBALS['t_after_delete'] ) ) { $f = $GLOBALS['t_after_delete']; $GLOBALS['t_after_delete'] = null; $f(); }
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

echo "1 parked holds are un-parked by every path out of the Trash\n";
product( 80 );
$H::hold( 80, 'g80', $p, 'variants', '', 5 );
$due0 = get_post_meta( 80, '_mbcore_attr_recheck_due' );
$H::handle_post_trashed( 80 );                                  // trashed_post for a trash that did not happen
check( $due0 === get_post_meta( 80, '_mbcore_attr_recheck_due' ), 'a live product (failed trash) is never parked: trashed_post fires after the status change' );
product( 80, 'trash' );
$H::handle_post_trashed( 80 );
check( (string) $H::PARKED_DUE === get_post_meta( 80, '_mbcore_attr_recheck_due' ), 'trashed: parked' );
product( 80, 'publish' );                                       // WC REST PUT status=publish / wp post update
$t0 = time();
$H::handle_status_transition( 'publish', 'trash', $GLOBALS['t_posts'][80] );
$due = (int) get_post_meta( 80, '_mbcore_attr_recheck_due' );
check( null !== hold( 80 ) && $due >= $t0 + $H::CLEAN_DELAY && $due < $H::PARKED_DUE && $due === (int) hold( 80 )['recheckDueAt'], 'a status change out of the Trash (any path) keeps the hold and schedules a recheck soon' );
product( 80, 'trash' );
$H::handle_post_trashed( 80 );
product( 80, 'publish' );
$H::handle_status_transition( 'draft', 'publish', $GLOBALS['t_posts'][80] );
$H::handle_status_transition( 'trash', 'trash', $GLOBALS['t_posts'][80] );
check( (string) $H::PARKED_DUE === get_post_meta( 80, '_mbcore_attr_recheck_due' ), 'other transitions do nothing' );
product( 81, 'publish', 'post' );
$GLOBALS['t_meta'][81]['_mbcore_attribute_hold'] = '{"x":1}';
$GLOBALS['t_meta'][81]['_mbcore_attr_recheck_due'] = (string) $H::PARKED_DUE;
$H::handle_status_transition( 'publish', 'trash', $GLOBALS['t_posts'][81] );
check( (string) $H::PARKED_DUE === get_post_meta( 81, '_mbcore_attr_recheck_due' ), 'other post types are ignored' );
unset( $GLOBALS['t_meta'][81], $GLOBALS['t_posts'][81], $GLOBALS['t_meta'][80] ); // 80 (parked, published) is not part of 1b

echo "1b sweep un-parks holds restored without any hook\n";
foreach ( array( 82, 83, 84 ) as $id ) { product( $id, 'trash' ); $H::hold( $id, 'g' . $id, $p, 'variants', '', 5 ); $H::handle_post_trashed( $id ); }
product( 82, 'publish' );                                       // restored by direct SQL
product( 84, 'draft' );
$GLOBALS['t_meta'][84]['_mbcore_attr_hold_conn'] = '2';          // another Connection's
reset_out();
$r = $H::sweep( 20 );
$d82 = (int) get_post_meta( 82, '_mbcore_attr_recheck_due' );
check( 1 === $r['unparked'] && $d82 < $H::PARKED_DUE && $d82 >= time() + $H::CLEAN_DELAY - 2 && null !== hold( 82 ), 'a parked hold whose post left the Trash is rescheduled soon, still held' );
check( (string) $H::PARKED_DUE === get_post_meta( 83, '_mbcore_attr_recheck_due' ) && null !== hold( 83 ), 'a product still in the Trash stays parked' );
check( (string) $H::PARKED_DUE === get_post_meta( 84, '_mbcore_attr_recheck_due' ), "another Connection's restored product is left to its own sweep" );
check( array() === $GLOBALS['t_snapshots'], '... and nothing is asked before the rescheduled time' );
$src_h = (string) file_get_contents( $inc . 'class-mobo-core-attribute-hold.php' );
$sw    = method_body( $src_h, 'sweep' );
check( false !== strpos( $sw, 'max( 1, (int) ceil( $limit / 4 ) )' ) && strpos( $sw, '$restored = $wpdb->get_col(' ) < strpos( $sw, 'ORDER BY CAST(d.meta_value AS UNSIGNED) ASC' ), 'the un-park step has its own budget, ahead of the due queue (never starved)' );
check( false !== strpos( $src_mc, "add_action( 'trashed_post', array( 'Mobo_Core_Attribute_Hold', 'handle_post_trashed' ), 10, 1 );" )
	&& false !== strpos( $src_mc, "'transition_post_status'," )
	&& false !== strpos( $src_mc, 'Mobo_Core_Attribute_Hold::handle_status_transition( $new_status, $old_status, $post );' )
	&& false === strpos( $src_mc, "add_action( 'wp_trash_post', array( 'Mobo_Core_Attribute_Hold'" ), 'hooks: trashed_post parks, transition_post_status out of the Trash un-parks (wp_trash_post no longer used)' );

echo "2 a landed compare-and-delete is the success\n";
product( 90 );
$H::hold( 90, 'g90', $p, 'variants', '', 5 );
$calls = 0;
$GLOBALS['t_after_delete'] = function () use ( $H, $p ) { $H::hold( 90, 'g90', $p, 'product', '', 9 ); }; // a new hold right after the delete
$r = $H::mutate( 90, function ( $h ) use ( &$calls ) { $calls++; return null; } );
check( 1 === $calls && true === $r['ok'] && true === $r['changed'] && null === $r['hold'], 'the delete is not re-read and re-applied after it landed' );
check( null !== hold( 90 ) && isset( hold( 90 )['origins']['product'] ), '... so the hold written right after it survives' );
$calls = 0;
$GLOBALS['t_interfere'] = function () use ( $H, $p ) { $H::hold( 90, 'g90', $p, 'variants', '', 10 ); };
$r = $H::mutate( 90, function ( $h ) use ( &$calls ) { $calls++; return null; } );
check( 2 === $calls && null === hold( 90 ) && true === $r['changed'], 'a failed delete (changed meanwhile) re-reads and deletes what is stored' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
