<?php
/**
 * Standalone regression test (10.34.93): one-time removal of the stock source tag
 * from variable parents (Mobo_Core_Parent_Stock_Tag_Cleanup).
 *
 * Run: php tests-dev/parent-stock-tag-cleanup-test.php
 * No WordPress, no network, no database. PHP 7.4 compatible.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MOBO_CORE_VERSION', '10.34.93' );

$GLOBALS['t_options'] = array();
$GLOBALS['t_deleted'] = array();
$GLOBALS['t_objects'] = array();

function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['t_options'][ $k ] ); return true; }
function delete_post_meta( $id, $key, $value = '' ) {
	$GLOBALS['t_deleted'][] = array( $id, $key );
	$had = isset( $GLOBALS['t_objects'][ $id ]['em'] ) || isset( $GLOBALS['t_objects'][ $id ]['pm'] );
	unset( $GLOBALS['t_objects'][ $id ]['em'], $GLOBALS['t_objects'][ $id ]['pm'] );
	return $had;
}
class T_Product {
	private $type;
	public function __construct( $type ) { $this->type = $type; }
	public function is_type( $t ) { return $t === $this->type; }
}
function wc_get_product( $id ) {
	$o = $GLOBALS['t_objects'][ $id ] ?? null;
	if ( ! $o ) {
		return false;
	}
	return new T_Product( $o['wc'] ?? ( 'product_variation' === $o['type'] ? 'variation' : 'simple' ) );
}

class Mobo_Core_Storage_Schema {
	public static $ready = true;
	public static function is_ready() { return self::$ready; }
	public static function table_name( $k ) { return 'wp_mobo_' . $k; }
}
class Mobo_Core_Migration {
	public static $pending = false;
	public static function release_repairs_pending() { return self::$pending; }
}

/** Fake $wpdb answering only the cleanup's query from $GLOBALS['t_objects']. */
class T_WPDB {
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $last_error = '';
	public $fail = false;
	public $queries = array();
	public function prepare( $sql, ...$args ) {
		$i = 0;
		return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $sql );
	}
	public function get_col( $sql ) {
		$this->queries[] = $sql;
		if ( $this->fail ) {
			$this->last_error = 'boom';
			return null;
		}
		$this->last_error = '';
		$src = false !== strpos( $sql, 'FROM wp_mobo_entity_meta' ) ? 'em' : 'pm';
		if ( ! preg_match( "/meta_key='([^']+)' AND m\\.\\w+>(\\d+).*LIMIT (\\d+)/s", $sql, $m ) ) {
			return array();
		}
		$out = array();
		foreach ( $GLOBALS['t_objects'] as $id => $o ) {
			if ( ! isset( $o[ $src ] ) || '_mobo_stock_update_source' !== $m[1] || 'product' !== $o['type'] || $id <= (int) $m[2] ) {
				continue;
			}
			if ( false !== strpos( $sql, 'EXISTS' ) && ! self::has_children( $id ) ) {
				continue;
			}
			$out[ $id ] = (string) $id;
		}
		ksort( $out );
		return array_slice( array_values( $out ), 0, (int) $m[3] );
	}
	private static function has_children( $id ) {
		foreach ( $GLOBALS['t_objects'] as $o ) {
			if ( 'product_variation' === $o['type'] && ( $o['parent'] ?? 0 ) === $id ) {
				return true;
			}
		}
		return false;
	}
}
$GLOBALS['wpdb'] = new T_WPDB();

require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-parent-stock-tag-cleanup.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) {
		echo "PASS {$label}\n";
	} else {
		$failures++;
		echo "FAIL {$label}\n";
	}
}

$C = 'Mobo_Core_Parent_Stock_Tag_Cleanup';

// --- 1. scheduling
$C::schedule( '' );
check( ! $C::due(), 'schedule: fresh install is not armed' );
$C::schedule( '10.34.93' );
check( ! $C::due(), 'schedule: 10.34.93 is not armed' );
$C::schedule( '10.34.92' );
check( $C::due() && 0 === get_option( $C::STATE_OPTION )['cursor'], 'schedule: upgrade from 10.34.92 is armed at cursor 0' );
$GLOBALS['t_options'][ $C::STATE_OPTION ]['cursor'] = 77;
$C::schedule( '10.34.80' );
check( 77 === get_option( $C::STATE_OPTION )['cursor'], 'schedule: a running pass is left alone' );
$GLOBALS['t_options'] = array( $C::RESULT_OPTION => array( 'completedAt' => 1 ) );
$C::schedule( '10.34.80' );
check( ! $C::due(), 'schedule: never armed again after it completed' );

// --- 2. gates
$GLOBALS['t_options'] = array();
$C::schedule( '10.34.92' );
$GLOBALS['t_options']['mobo_core_db_version'] = '10.34.92';
check( 'waiting-stamp' === $C::maybe_tick(), 'gate: waits for the version stamp' );
$GLOBALS['t_options']['mobo_core_db_version'] = '10.34.93';
Mobo_Core_Migration::$pending = true;
check( 'waiting-release-repairs' === $C::maybe_tick(), 'gate: waits for the release repairs' );
Mobo_Core_Migration::$pending = false;

// --- 3. end to end: 450 variable parents (300 in entity meta, 150 legacy postmeta)
$objects = array();
for ( $i = 1; $i <= 450; $i++ ) {
	$pid             = 1000 + $i * 10;
	$objects[ $pid ] = array( 'type' => 'product', 'wc' => 'variable', ( $i <= 300 ? 'em' : 'pm' ) => 'api-stock' );
	$objects[ $pid + 1 ] = array( 'type' => 'product_variation', 'parent' => $pid, 'em' => 'api-unlimited-stock' );
}
/* Simple product with its own tag: must keep it. */
$objects[ 500 ] = array( 'type' => 'product', 'wc' => 'simple', 'em' => 'api-stock' );
/* Tagged product with variation children that WooCommerce does not load as variable: skipped. */
$objects[ 600 ] = array( 'type' => 'product', 'wc' => 'simple', 'em' => 'api-stock' );
$objects[ 601 ] = array( 'type' => 'product_variation', 'parent' => 600 );
$GLOBALS['t_objects'] = $objects;

check( 'running' === $C::maybe_tick(), 'tick 1: running (200 of 451 candidates)' );
check( 'throttled' === $C::maybe_tick(), 'tick: throttled within TICK_INTERVAL' );
check( 2990 === get_option( $C::STATE_OPTION )['cursor'], 'tick 1: cursor at the 200th candidate (600, 1010..2990)' );
$status = $C::tick( time() );
check( 'running' === $status, 'tick 2: running' );
$status = $C::tick( time() );
check( 'complete' === $status, 'tick 3: complete' );
$res = get_option( $C::RESULT_OPTION );
check( is_array( $res ) && 450 === $res['removed'] && 1 === $res['skipped'], 'result: 450 removed, 1 skipped (not variable)' );
check( ! $C::due() && false === get_option( $C::STATE_OPTION, false ), 'result: pending and state options removed' );

$left_parents = 0;
foreach ( $GLOBALS['t_objects'] as $id => $o ) {
	if ( 'product' === $o['type'] && 'variable' === ( $o['wc'] ?? '' ) && ( isset( $o['em'] ) || isset( $o['pm'] ) ) ) {
		$left_parents++;
	}
}
check( 0 === $left_parents, 'data: no variable parent keeps the tag (entity meta and postmeta)' );
check( 'api-unlimited-stock' === $GLOBALS['t_objects'][1011]['em'], 'data: variation tags are untouched' );
check( 'api-stock' === $GLOBALS['t_objects'][500]['em'], 'data: simple product tag is untouched' );
check( 'api-stock' === $GLOBALS['t_objects'][600]['em'], 'data: product not loaded as variable is untouched' );
$keys = array_unique( array_map( function ( $d ) { return $d[1]; }, $GLOBALS['t_deleted'] ) );
check( array( '_mobo_stock_update_source' ) === array_values( $keys ), 'data: only the stock tag key is ever deleted' );
check( 'not-pending' === $C::maybe_tick(), 'done: further ticks are no-ops' );

// --- 4. read error keeps the cursor
$GLOBALS['t_options'] = array( 'mobo_core_db_version' => '10.34.93' );
$C::schedule( '10.34.92' );
$GLOBALS['wpdb']->fail = true;
check( 'read-error' === $C::tick( time() ) && $C::due() && 0 === get_option( $C::STATE_OPTION )['cursor'], 'read error: nothing changes, still pending' );
$GLOBALS['wpdb']->fail = false;

// --- 5. without the entity meta table only postmeta is read
Mobo_Core_Storage_Schema::$ready = false;
$GLOBALS['wpdb']->queries = array();
$C::tick( time() );
check( 1 === count( $GLOBALS['wpdb']->queries ) && false !== strpos( $GLOBALS['wpdb']->queries[0], 'FROM wp_postmeta' ), 'schema not ready: postmeta only' );
Mobo_Core_Storage_Schema::$ready = true;

// --- 6. wiring
$base = __DIR__ . '/../wp-content/plugins/mobo-core/';
$mig  = file_get_contents( $base . 'includes/class-mobo-core-migration.php' );
check( 2 === substr_count( $mig, 'self::apply_103493_parent_stock_tag_cleanup_schedule(' ), 'wiring: scheduled on both upgrade paths' );
check( false !== strpos( $mig, "'parentStockTags' => class_exists( 'Mobo_Core_Parent_Stock_Tag_Cleanup' )" ), 'wiring: diagnostics summary' );
$cron = file_get_contents( $base . 'includes/class-mobo-core-cron-runner.php' );
check( false !== strpos( $cron, "Mobo_Core_Parent_Stock_Tag_Cleanup::maybe_tick()" ) && false !== strpos( $cron, "'parent-stock-tag-cleanup-exception'" ), 'wiring: cron runner tick with exception guard' );
$src = file_get_contents( $base . 'includes/class-mobo-core-parent-stock-tag-cleanup.php' );
check( false === strpos( $src, 'set_stock' ) && false === strpos( $src, '_stock_status' ) && false === strpos( $src, '_manage_stock' ) && false === strpos( $src, 'update_post_meta' ), 'safety: never writes stock or any meta' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
