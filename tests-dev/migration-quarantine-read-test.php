<?php
/**
 * Migration_Quarantine::all() fails closed on a failed read: wpdb hides a
 * failed get_option() (the default comes back; only last_error tells, and only
 * for the latest query). A failed read is flagged (last_read_failed()) and
 * never cached, so a later caller (the backfill family heal) cannot take an
 * empty list for "no marks" and resolve notices of products still off sale.
 *
 * Run: php tests-dev/migration-quarantine-read-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['checks'] = 0; $GLOBALS['fails'] = 0;
function t_check( $c, $l ) { $GLOBALS['checks']++; if ( $c ) { echo "  ok   - {$l}\n"; return; } $GLOBALS['fails']++; echo "  FAIL - {$l}\n"; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
final class Read_WPDB { public $last_error = ''; }
$GLOBALS['wpdb'] = new Read_WPDB();
$GLOBALS['o']    = array();
$GLOBALS['fail'] = array();
$GLOBALS['reads'] = 0;
$GLOBALS['cache'] = array();
function wp_cache_get( $k, $g = '' ) { return $GLOBALS['cache'][ $g . ':' . $k ] ?? false; }
function wp_cache_set( $k, $v, $g = '' ) { $GLOBALS['cache'][ $g . ':' . $k ] = $v; return true; }
$GLOBALS['writes'] = array();
function update_option( $n, $v, $a = null ) { $GLOBALS['writes'][] = $n; $GLOBALS['o'][ $n ] = $v; return true; }
function delete_option( $n ) { $GLOBALS['writes'][] = 'delete:' . $n; unset( $GLOBALS['o'][ $n ] ); return true; }
function get_post_type( $id ) { return 'product'; }
function get_post_status( $id ) { return 'publish'; }
function sanitize_text_field( $t ) { return trim( (string) $t ); }
function get_option( $name, $default = false ) {
	$GLOBALS['reads']++;
	if ( ! empty( $GLOBALS['fail'][ $name ] ) ) {
		$GLOBALS['wpdb']->last_error = 'simulated failure';
		/* As WordPress: a lookup that returned nothing is cached as "does not exist". */
		$no = wp_cache_get( 'notoptions', 'options' ); $no = is_array( $no ) ? $no : array(); $no[ $name ] = true; wp_cache_set( 'notoptions', $no, 'options' );
		return $default;
	}
	$GLOBALS['wpdb']->last_error = ''; // wpdb::flush() on every query
	return array_key_exists( $name, $GLOBALS['o'] ) ? $GLOBALS['o'][ $name ] : $default;
}
require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-migration-quarantine.php';
$Q = 'Mobo_Core_Migration_Quarantine';
$GLOBALS['o'][ $Q::OPTION ] = array( 101 => array( 'w' => 'backfill', 'r' => 'x' ), 102 => array( 'w' => 'identity', 'r' => 'y' ) );

echo "[1] a failed read is flagged and not cached\n";
$Q::reset_request_cache();
$GLOBALS['fail'][ $Q::OPTION ] = true;
$items = $Q::all();
t_check( array() === $items && true === $Q::last_read_failed(), 'failed read: empty result, last_read_failed() = true' );
$GLOBALS['fail'] = array();
$GLOBALS['wpdb']->last_error = ''; // later, unrelated queries succeed: last_error alone no longer tells
$items = $Q::all();
t_check( 2 === count( $items ) && false === $Q::last_read_failed(), 'the empty result was NOT cached: the next call reads again and gets both marks' );
$reads = $GLOBALS['reads'];
$Q::all();
t_check( $reads === $GLOBALS['reads'], 'a successful read is cached for the request' );
t_check( $Q::is_marked( 101 ) && ! $Q::is_marked( 999 ), 'is_marked() from the good read' );

echo "\n[2] a failed later page is a failed read too\n";
$Q::reset_request_cache();
$GLOBALS['o'][ $Q::OPTION . '_p1' ] = array( 103 => array( 'w' => 'backfill' ) );
$page = new ReflectionMethod( $Q, 'page_option' ); $page->setAccessible( true );
$p1 = $page->invoke( null, 1 );
$GLOBALS['o'][ $p1 ] = array( 103 => array( 'w' => 'backfill' ) );
$GLOBALS['fail'][ $p1 ] = true;
$items = $Q::all();
t_check( true === $Q::last_read_failed(), 'page 1 failed: flagged (partial list never trusted)' );
$GLOBALS['fail'] = array();
t_check( 3 === count( $Q::all() ) && false === $Q::last_read_failed(), '...and not cached: the next read has all three' );

echo "\n[2b] notoptions and writers after a failed read\n";
$Q::reset_request_cache();
$GLOBALS['fail'][ $Q::OPTION ] = true;
$Q::all();
$no = wp_cache_get( 'notoptions', 'options' );
t_check( ! isset( $no[ $Q::OPTION ] ), 'a failed read is removed from notoptions (the next read asks the database again)' );
$GLOBALS['writes'] = array();
t_check( false === $Q::mark( 555, 'backfill', 'x' ) && false === $Q::unmark( 101 ) && array() === $GLOBALS['writes'], 'mark() / unmark() after a failed read: refused, NOTHING written (marks never overwritten with a partial list)' );
$GLOBALS['fail'] = array();
$Q::reset_request_cache();
t_check( true === $Q::unmark( 102 ) && ! isset( $Q::all()[102] ) && isset( $Q::all()[101] ), '...after a good read they work (other marks kept)' );

echo "\n[3] callers check the flag\n";
$bf = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-storage-backfill.php' );
t_check( 2 <= substr_count( $bf, 'Mobo_Core_Migration_Quarantine::last_read_failed()' ), 'the backfill family heal and the cleanup conversion check last_read_failed()' );
$mq = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-migration-quarantine.php' );
$rp = substr( $mq, strpos( $mq, 'public static function run_reprobe_batch(' ), 900 );
$ps = substr( $mq, strpos( $mq, 'private static function persist_items(' ), 300 );
t_check( false !== strpos( $rp, "if ( self::\$read_failed ) { \$out['errors']++; return \$out; }" ) && false !== strpos( $ps, 'if ( self::$read_failed ) {' ), 'run_reprobe_batch() probes nothing and persist_items() writes nothing after a failed read' );

echo "\n" . $GLOBALS['checks'] . ' checks, ' . $GLOBALS['fails'] . ' failure(s) on PHP ' . PHP_VERSION . "\n";
exit( $GLOBALS['fails'] > 0 ? 1 : 0 );
