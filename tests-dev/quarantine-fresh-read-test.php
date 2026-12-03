<?php
/**
 * 10.34.82: Mobo_Core_Migration_Quarantine::marked_ids_fresh() (used by the stale
 * problem-row sweep) reads the real list pages past every cache, and returns null
 * when the list cannot be read in full: a DB error, or a page that exists but
 * does not decode (later pages would look unmarked).
 *
 * Run: php tests-dev/quarantine-fresh-read-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;
function check( $label, $ok ) {
	if ( $ok ) { $GLOBALS['__pass']++; echo "  ok   - $label\n"; } else { $GLOBALS['__fail']++; echo "  FAIL - $label\n"; }
}
function absint( $v ) { return abs( (int) $v ); }
$GLOBALS['opts'] = array();
$GLOBALS['cache_deletes'] = 0;
$GLOBALS['error_on'] = '';
final class Fr_WPDB { public $last_error = ''; public $prefix = 'wp_'; }
$GLOBALS['wpdb'] = new Fr_WPDB();
function get_option( $k, $d = false ) {
	if ( '' !== $GLOBALS['error_on'] && $k === $GLOBALS['error_on'] ) { $GLOBALS['wpdb']->last_error = 'Lost connection'; return $d; }
	return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d;
}
function wp_cache_delete( $k, $g = '' ) { $GLOBALS['cache_deletes']++; return true; }
function wp_cache_get( $k, $g = '' ) { return false; }
function wp_cache_set( $k, $v, $g = '' ) { return true; }

require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-migration-quarantine.php';
$Q = 'Mobo_Core_Migration_Quarantine';
$O = $Q::OPTION;
function entry() { return array( 'w' => 'identity', 'r' => 'mirror_failed', 'd' => '', 't' => 'product', 'parent' => 0, 'at' => 1, 'probes' => 0, 'probeAt' => 0, 'probe' => '' ); }

$GLOBALS['opts'][ $O ] = array( 7007 => entry(), 7365 => entry() );
$GLOBALS['opts'][ $O . '_p1' ] = array( 9135 => entry() );
check( 'reads every page', array( 7007 => true, 7365 => true, 9135 => true ) === $Q::marked_ids_fresh() );

$GLOBALS['opts'][ $O . '_p1' ] = array();
unset( $GLOBALS['opts'][ $O . '_p1' ] );
$before = $GLOBALS['cache_deletes'];
check( 'a later call sees a change made since (request cache dropped)', array( 7007 => true, 7365 => true ) === $Q::marked_ids_fresh() );
check( 'per-option caches are dropped before the read', $GLOBALS['cache_deletes'] > $before );

$GLOBALS['opts'][ $O . '_p1' ] = false; // stored but undecodable
$GLOBALS['opts'][ $O . '_p2' ] = array( 9999 => entry() );
check( 'a page that exists but does not decode: null (later pages unknown)', null === $Q::marked_ids_fresh() );
check( 'other callers keep their old behaviour (pages before it, no failure flag)', array( 7007, 7365 ) === array_keys( $Q::all() ) && false === $Q::last_read_failed() );
unset( $GLOBALS['opts'][ $O . '_p1' ], $GLOBALS['opts'][ $O . '_p2' ] );

$GLOBALS['opts'][ $O ] = 'garbage';
check( 'a first page that does not decode: null', null === $Q::marked_ids_fresh() );

unset( $GLOBALS['opts'][ $O ] );
check( 'no list at all: empty, not null', array() === $Q::marked_ids_fresh() );

$GLOBALS['opts'][ $O ] = array( 7007 => entry() );
$GLOBALS['error_on'] = $O;
check( 'database error on the read: null', null === $Q::marked_ids_fresh() );
$GLOBALS['error_on'] = '';
$GLOBALS['wpdb']->last_error = '';
check( 'after the error clears, the next read works', array( 7007 => true ) === $Q::marked_ids_fresh() );

echo "\n" . $GLOBALS['__pass'] . ' passed, ' . $GLOBALS['__fail'] . " failed\n";
exit( $GLOBALS['__fail'] > 0 ? 1 : 0 );
