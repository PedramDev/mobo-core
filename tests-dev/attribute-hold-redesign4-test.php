<?php
/**
 * Standalone test (fix-attr-hold-redesign4-1122):
 *  1 a trashed held product keeps its hold (restore never makes it sellable with the held data);
 *    its rechecks are parked while trashed; a restore schedules a recheck soon; only a permanent
 *    delete releases;
 *  2 CAS: byte-exact compare (BINARY meta_value); a landed swap is the success (no re-read and
 *    re-apply on a newer value); only a failed swap re-reads.
 *
 * Run: php tests-dev/attribute-hold-redesign4-test.php   (PHP 7.4 and 8.x)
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

echo "1 trash keeps the hold; restore schedules a recheck; delete releases\n";
product( 60 );
$H::hold( 60, 'g60', $p, 'variants', '', 5 );
make_due( 60 );
reset_out();
product( 60, 'trash' );
$H::handle_post_trashed( 60 );                                 // wp_trash_post
check( null !== hold( 60 ) && array() === $GLOBALS['t_resolved'], 'a trashed held product keeps its hold and its report' );
check( (string) $H::PARKED_DUE === get_post_meta( 60, '_mbcore_attr_recheck_due' ), '... and its recheck is parked' );
$r = $H::sweep( 20 );
check( array() === $GLOBALS['t_snapshots'] && null !== hold( 60 ) && 0 === $r['dropped'], 'the sweep neither rechecks nor drops it while trashed' );
product( 60, 'draft' );
$t0 = time();
$H::handle_post_untrashed( 60 );                               // untrashed_post
$h = hold( 60 );
$due = (int) get_post_meta( 60, '_mbcore_attr_recheck_due' );
check( null !== $h && $due === (int) $h['recheckDueAt'] && $due >= $t0 + $H::CLEAN_DELAY && $due <= time() + $H::CLEAN_DELAY + $H::MIN_GAP, 'restored: still held (never sellable with the held data), a recheck scheduled soon' );
make_due( 60 );
$H::sweep( 20 );
check( in_array( 'g60', $GLOBALS['t_snapshots'], true ), '... which the sweep sends once due' );
product( 61 );
$H::hold( 61, 'g61', $p, 'variants', '', 5 );
$GLOBALS['t_meta'][61]['_mbcore_attribute_hold'] = json_encode( array_merge( hold( 61 ), array( 'lastRequestAt' => time() ) ) );
product( 61, 'trash' );
$H::handle_post_trashed( 61 );
product( 61, 'draft' );
$H::handle_post_untrashed( 61 );
check( (int) hold( 61 )['recheckDueAt'] >= time() + $H::MIN_GAP - 2, 'a restore never asks sooner than MIN_GAP after the previous request' );
product( 62 );
$H::hold( 62, 'g62', $p, 'variants', '', 5 );
make_due( 62 );
product( 62, 'trash' );                                         // trashed without the hook (e.g. by SQL)
reset_out();
$r = $H::sweep( 20 );
check( 1 === $r['parked'] && array() === $GLOBALS['t_snapshots'] && null !== hold( 62 ) && (string) $H::PARKED_DUE === get_post_meta( 62, '_mbcore_attr_recheck_due' ), 'a due trashed product found by the sweep is parked, not asked for, not dropped' );
$H::handle_post_removed( 62 );                                 // before_delete_post (emptied from the Trash)
check( null === hold( 62 ) && in_array( 'g62', $GLOBALS['t_resolved'], true ) && '' === get_post_meta( 62, '_mbcore_attr_recheck_due' ), 'deleting it permanently releases the hold and closes the report' );
check( false !== strpos( $src_mc, "add_action( 'trashed_post', array( 'Mobo_Core_Attribute_Hold', 'handle_post_trashed' ), 10, 1 );" )
	&& false !== strpos( $src_mc, 'Mobo_Core_Attribute_Hold::handle_status_transition( $new_status, $old_status, $post );' )
	&& false !== strpos( $src_mc, "add_action( 'before_delete_post', array( 'Mobo_Core_Attribute_Hold', 'handle_post_removed' ), 10, 1 );" )
	&& false === strpos( $src_mc, "add_action( 'wp_trash_post', array( 'Mobo_Core_Attribute_Hold', 'handle_post_removed' )" ), 'hooks: trash parks, restore reschedules, only a permanent delete releases' );

echo "2 CAS details\n";
$src_h = (string) file_get_contents( $inc . 'class-mobo-core-attribute-hold.php' );
check( false !== strpos( $src_h, 'SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = %s' )
	&& false !== strpos( $src_h, 'DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = %s' ), 'the compare is byte-exact (BINARY meta_value; utf8mb4_unicode_ci ignores case)' );
product( 70 );
$H::hold( 70, 'g70', $p, 'variants', '', 5 );
$calls = 0;
$GLOBALS['t_after'] = function () { $GLOBALS['t_meta'][70]['_mbcore_attribute_hold'] = str_replace( '"backoffStep":7', '"backoffStep":8', $GLOBALS['t_meta'][70]['_mbcore_attribute_hold'] ); };
$r = $H::mutate( 70, function ( $h ) use ( &$calls ) { $calls++; if ( null === $h ) { return false; } $h['backoffStep'] = 7; return $h; } );
check( 1 === $calls && true === $r['ok'] && 7 === $r['hold']['backoffStep'], 'a landed swap is the success: the mutator is not re-applied on a value changed right after it' );
check( 8 === hold( 70 )['backoffStep'], '... and the newer concurrent value is left as it is' );
$calls = 0;
$GLOBALS['t_interfere'] = function () { $GLOBALS['t_meta'][70]['_mbcore_attribute_hold'] = str_replace( '"backoffStep":8', '"backoffStep":2', $GLOBALS['t_meta'][70]['_mbcore_attribute_hold'] ); };
$r = $H::mutate( 70, function ( $h ) use ( &$calls ) { $calls++; $h['backoffStep'] = (int) $h['backoffStep'] + 1; return $h; } );
check( 2 === $calls && 3 === hold( 70 )['backoffStep'], 'a failed swap re-reads and re-applies on the value stored meanwhile' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
