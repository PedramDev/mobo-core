<?php
/**
 * Standalone test (fix-attr-hold-redesign6-1122): after a landed compare-and-delete (mutate,
 * release / after_release, the sweep), the due / ledger / Connection metas are deleted only while
 * the product is still unheld (one conditional statement), so a hold written concurrently in
 * between keeps them; the sweep re-schedules a held product that lost its due time.
 *
 * Run: php tests-dev/attribute-hold-redesign6-test.php   (PHP 7.4 and 8.x)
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

echo "1 side metas are deleted only while the product is unheld\n";
product( 100 );
$H::hold( 100, 'g100', $p, 'variants', '', 5 );
$GLOBALS['t_after_delete'] = function () use ( $H, $p ) { $H::hold( 100, 'g100', $p, 'product', '', 9 ); }; // a new hold lands right after ours was deleted
$r = $H::mutate( 100, function () { return null; } );
check( true === $r['changed'] && null !== hold( 100 ), 'our delete landed; the concurrent hold exists' );
check( '' !== get_post_meta( 100, '_mbcore_attr_recheck_due' ) && '1' === get_post_meta( 100, '_mbcore_attr_hold_conn' ), '... and keeps its due time and Connection (not wiped by the delete path)' );

product( 101 );
$H::hold( 101, 'g101', $p, 'variants', '', 5 );
$GLOBALS['t_after_delete'] = function () use ( $H, $p ) { $H::hold( 101, 'g101', $p, 'variants', '', 9 ); };
$H::release( 101, 'g101', 'test' );
check( null !== hold( 101 ) && '' !== get_post_meta( 101, '_mbcore_attr_recheck_due' ) && '1' === get_post_meta( 101, '_mbcore_attr_hold_conn' ), 'release(): a hold written right after it keeps its metas (after_release is conditional too)' );

product( 102 );
$H::hold( 102, 'g102', $p, 'variants', '', 5 );
$GLOBALS['t_meta'][102]['_mbcore_attr_gen_pages'] = '{"x":1}';
$H::release( 102, 'g102', 'test' );
check( null === hold( 102 ) && '' === get_post_meta( 102, '_mbcore_attr_recheck_due' ) && '' === get_post_meta( 102, '_mbcore_attr_hold_conn' ) && '' === get_post_meta( 102, '_mbcore_attr_gen_pages' ), 'without a concurrent hold the due / Connection / ledger metas are removed as before' );

$src_h = (string) file_get_contents( $inc . 'class-mobo-core-attribute-hold.php' );
check( 0 === preg_match( '/delete_post_meta\( \$product_id, self::(DUE|LEDGER|CONN)_META \);/', $src_h ), 'no unconditional delete of a side meta is left' );
check( false !== strpos( $src_h, 'AND 0 = ( SELECT n FROM ( SELECT COUNT(*) AS n FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ) AS held )' ), 'one conditional statement (materialized aggregate, accepted by MySQL for the same table)' );

echo "2 self-heal: a held product without its due time is scheduled again\n";
product( 103 );
$H::hold( 103, 'g103', $p, 'variants', '', 5 );
unset( $GLOBALS['t_meta'][103]['_mbcore_attr_recheck_due'] );
$H::sweep( 20 );
check( '' !== get_post_meta( 103, '_mbcore_attr_recheck_due' ) && (int) get_post_meta( 103, '_mbcore_attr_recheck_due' ) === (int) hold( 103 )['recheckDueAt'], 'the sweep restores the due meta from the hold record' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
