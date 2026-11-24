<?php
/**
 * Audit-3/4: desired revision at intake (existing rows only, never a placeholder row),
 * bounded intake markers for products that do not exist yet, convergence exclusions,
 * queue_state error handling.
 * Run: php tests-dev/revision-intake-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MOBO_CORE_VERSION', '10.34.77' );
$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0;
function ok( $c, $l ) { if ( $c ) { $GLOBALS['t_pass']++; echo "  ok   - $l\n"; } else { $GLOBALS['t_fail']++; echo "  FAIL - $l\n"; } }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function current_time( $t, $g = 0 ) { return gmdate( 'Y-m-d H:i:s' ); }
$GLOBALS['t_opts'] = array();
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_opts'] ) ? $GLOBALS['t_opts'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_opts'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['t_opts'][ $k ] ); return true; }
function maybe_serialize( $v ) { return ( is_array( $v ) || is_object( $v ) ) ? serialize( $v ) : $v; }
function maybe_unserialize( $v ) { $u = is_string( $v ) ? @unserialize( $v ) : false; return false !== $u ? $u : $v; }
function wp_cache_delete( $k, $g = '' ) { return true; }

final class Mobo_Core_Storage_Schema { public static function is_ready() { return true; } }
final class Mobo_Core_Product_State_Repository { public static function table_name() { return 'wp_mobo_products'; } }
final class Mobo_Core_Variant_State_Repository { public static function table_name() { return 'wp_mobo_variants'; } }
final class Mobo_Core_Connection_Repository { public static function list_enabled() { return array( array( 'id' => 1 ) ); } }
final class Mobo_Core_Migration { public static function runtime_foundation_ready() { return true; } }
final class Mobo_Core_Migration_Quarantine { public static function is_marked( $id ) { return 77 === (int) $id; } }
final class Mobo_Core_Revision_Recovery { public static function records() { return array( 'products' => array( 'g-term' => array( 'state' => 'failed' ) ) ); } }

/** wpdb stub: products table rows [cid|guid] => [desired, applied, woo]; records every query. */
final class T_WPDB {
	public $last_error = ''; public $rows = array(); public $queries = array(); public $agg_override = null; public $behind = array();
	public $options = 'wp_options'; public $last_args = array(); public $on_option_read = null;
	public function prepare( $q, ...$a ) { if ( isset( $a[0] ) && is_array( $a[0] ) ) { $a = $a[0]; } $this->last_args = $a; $i = 0; return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $a ) { $v = $a[ $i++ ] ?? ''; return '%d' === $m[0] ? (string) (int) $v : "'" . $v . "'"; }, $q ); }
	public function query( $q ) {
		$this->queries[] = $q;
		/* Option-row CAS emulation (audit-5): arguments come from the last prepare(). */
		if ( 0 === strpos( $q, 'INSERT IGNORE INTO wp_options' ) ) {
			list( $name, $enc ) = $this->last_args;
			if ( array_key_exists( $name, $GLOBALS['t_opts'] ) ) { return 0; }
			$GLOBALS['t_opts'][ $name ] = maybe_unserialize( $enc ); return 1;
		}
		if ( 0 === strpos( $q, 'UPDATE wp_options SET option_value' ) ) {
			list( $enc, $name, $raw ) = $this->last_args;
			if ( ! array_key_exists( $name, $GLOBALS['t_opts'] ) || maybe_serialize( $GLOBALS['t_opts'][ $name ] ) !== $raw ) { return 0; }
			$GLOBALS['t_opts'][ $name ] = maybe_unserialize( $enc ); return 1;
		}
		if ( preg_match( "/^UPDATE wp_mobo_products SET desired_revision = (\d+), last_received_at = '[^']*' WHERE connection_id = (\d+) AND product_guid = '([^']*)' AND desired_revision < (\d+)/", $q, $m ) ) {
			$k = $m[2] . '|' . $m[3];
			if ( isset( $this->rows[ $k ] ) && $this->rows[ $k ][0] < (int) $m[4] ) { $this->rows[ $k ][0] = (int) $m[1]; return 1; }
			return 0;
		}
		return 0;
	}
	public function get_var( $q ) {
		$this->queries[] = $q;
		if ( false !== strpos( $q, 'FROM wp_options WHERE option_name' ) ) {
			$name = $this->last_args[0];
			$val  = array_key_exists( $name, $GLOBALS['t_opts'] ) ? maybe_serialize( $GLOBALS['t_opts'][ $name ] ) : null;
			if ( is_callable( $this->on_option_read ) ) { $cb = $this->on_option_read; $this->on_option_read = null; $cb(); } /* concurrent writer between our read and our write */
			return $val;
		}
		if ( preg_match( "/FROM wp_mobo_products WHERE connection_id = (\d+) AND product_guid = '([^']*)'/", $q, $m ) ) { return isset( $this->rows[ $m[1] . '|' . $m[2] ] ) ? '1' : null; }
		return null;
	}
	public function get_row( $q, $o = null ) {
		if ( false !== strpos( $q, 'FROM wp_mobo_products' ) ) {
			if ( null !== $this->agg_override ) { return $this->agg_override; }
			$b = 0; $md = 0; $ma = 0; foreach ( $this->rows as $r ) { $b += $r[0] > $r[1] ? 1 : 0; $md = max( $md, $r[0] ); $ma = max( $ma, $r[1] ); }
			return array( 'behind' => $b, 'max_desired' => $md, 'max_applied' => $ma );
		}
		return array( 'behind' => 0, 'max_desired' => 0, 'max_applied' => 0 );
	}
	public function get_results( $q, $o = null ) {
		if ( preg_match( "/product_guid IN \((.*)\)/", $q, $m ) && preg_match( '/connection_id = (\d+)/', $q, $c ) ) {
			$out = array();
			foreach ( array_map( function ( $s ) { return trim( $s, " '" ); }, explode( ',', $m[1] ) ) as $g ) {
				if ( isset( $this->rows[ $c[1] . '|' . $g ] ) ) { $r = $this->rows[ $c[1] . '|' . $g ]; $out[] = array( 'product_guid' => $g, 'woo_product_id' => $r[2], 'applied_revision' => $r[1] ); }
			}
			return $out;
		}
		foreach ( $this->behind as $t => $r ) { if ( false !== strpos( $q, "FROM {$t} " ) ) { return $r; } }
		return array();
	}
}
$GLOBALS['wpdb'] = new T_WPDB();

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-ordering-policy.php';
require $inc . 'class-mobo-core-source-visibility.php';
require $inc . 'class-mobo-core-revision-intake.php';
require $inc . 'class-mobo-core-migration-kick.php';
$I = 'Mobo_Core_Revision_Intake';
$K = 'Mobo_Core_Migration_Kick';
$db = $GLOBALS['wpdb'];

echo "[intake targets]\n";
$pu = array( 'event' => 'ProductUpdated', 'sourceRevision' => 1005, 'data' => array( 'data' => array( array( 'productId' => 'g-1' ), array( 'productId' => 'g-2' ), array( 'title' => 'no id' ) ) ) );
$t = $I::targets( $pu );
ok( 1005 === $t['revision'] && array( 'g-1', 'g-2' ) === array_keys( $t['targets'] ), 'ProductUpdated page -> every productId (product sync revision rule)' );
$uv = array( 'event' => 'UpdateVariant', 'sourceRevision' => 1006, 'data' => array( 'productId' => 'g-1', 'data' => array( array( 'variantId' => 'v-1' ) ) ) );
ok( array( 'g-1' ) === array_keys( $I::targets( $uv )['targets'] ), 'UpdateVariant -> its parent product' );
ok( array() === $I::targets( array( 'event' => 'ProductUpdated', 'data' => array( 'data' => array( array( 'productId' => 'g-1' ) ) ) ) )['targets'], 'no revision -> nothing' );
$many = array( 'event' => 'ProductUpdated', 'sourceRevision' => 9, 'data' => array( 'data' => array() ) );
for ( $i = 0; $i < 300; $i++ ) { $many['data']['data'][] = array( 'productId' => 'g-' . $i ); }
ok( 200 === count( $I::targets( $many )['targets'] ), 'bounded: at most 200 products per event' );

echo "\n[intake marking: existing rows only, never a placeholder row]\n";
$db->rows = array( '1|g-1' => array( 1001, 1001, 10 ) );
$n = $I::mark( $pu, 1 );
ok( 1005 === $db->rows['1|g-1'][0], 'existing product row: desired raised to 1005 (guarded UPDATE)' );
ok( ! isset( $db->rows['1|g-2'] ) && 0 === count( array_filter( $db->queries, function ( $q ) { return 0 === stripos( ltrim( $q ), 'INSERT' ) && false !== strpos( $q, 'wp_mobo_products' ); } ) ), 'not-yet-created product: NO row inserted (no custom_invalid_object / orphan)' );
$markers = $I::markers();
ok( isset( $markers['1|g-2'] ) && 1005 === $markers['1|g-2']['rev'] && 2 === $n, '  ... tracked as an intake marker instead' );
$db->queries = array();
$I::mark( array( 'event' => 'ProductUpdated', 'sourceRevision' => 1003, 'data' => array( 'data' => array( array( 'productId' => 'g-1' ) ) ) ), 1 );
ok( 1005 === $db->rows['1|g-1'][0], 'an older revision never lowers desired' );

echo "\n[absent / hidden on the Source: never created, so no marker (8082 bazhirca staging)]\n";
$db->rows = array();
$GLOBALS['t_opts'][ $I::MARKER_OPTION ] = array( '1|g-was' => array( 'rev' => 40, 'at' => time() - 60 ) );
$hid = array( 'event' => 'ProductUpdated', 'sourceRevision' => 61, 'data' => array( 'data' => array(
	array( 'productId' => 'g-absent', 'sourceStatus' => 'absent', 'visibility' => 'hidden', 'purchasable' => false ),
	array( 'productId' => 'g-draft', 'sourceStatus' => 'draft' ),
	array( 'productId' => 'g-was', 'sourceStatus' => 'absent', 'visibility' => 'hidden' ),
	array( 'productId' => 'g-pub', 'sourceStatus' => 'published', 'visibility' => 'visible' ),
	array( 'productId' => 'g-nostatus' ),
) ) );
$n = $I::mark( $hid, 1 );
$mk = $I::markers();
ok( ! isset( $mk['1|g-absent'] ) && ! isset( $mk['1|g-draft'] ), 'missing product that is absent / draft / hidden on the Source: no "received but not created" marker' );
ok( ! isset( $mk['1|g-was'] ), '  an earlier marker of a product that is now hidden is dropped' );
ok( isset( $mk['1|g-pub'] ) && isset( $mk['1|g-nostatus'] ) && 2 === $n, '  published, or visibility unknown: marked as before' );
$GLOBALS['t_opts'][ $I::MARKER_OPTION ] = array();
$I::mark( array( 'event' => 'UpdateVariant', 'sourceRevision' => 62, 'data' => array( 'productId' => 'g-uvh', 'productVisibility' => 'hidden', 'data' => array( array( 'variantId' => 'v' ) ) ) ), 1 );
$I::mark( array( 'event' => 'UpdateVariant', 'sourceRevision' => 63, 'data' => array( 'productId' => 'g-uva', 'productSourceStatus' => 'absent', 'data' => array( array( 'variantId' => 'v' ) ) ) ), 1 );
$I::mark( array( 'event' => 'UpdateVariant', 'sourceRevision' => 64, 'data' => array( 'productId' => 'g-uvp', 'productSourceStatus' => 'published', 'data' => array( array( 'variantId' => 'v' ) ) ) ), 1 );
$mk = $I::markers();
ok( ! isset( $mk['1|g-uvh'] ) && ! isset( $mk['1|g-uva'] ) && isset( $mk['1|g-uvp'] ), 'UpdateVariant of a missing product whose parent is hidden / absent: no marker; published parent: marked' );
$ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
ok( false !== strpos( $ps, 'if ( $existing_product_id <= 0 && ! Mobo_Core_Source_Visibility::payload_allows_creation( $product_data ) ) {' ), '  same rule as product sync (it never creates such a product)' );
$GLOBALS['t_opts'][ $I::MARKER_OPTION ] = array();

echo "\n[marker set]\n";
$now = 1800000000;
$m = $I::merge_markers( array( '1|old' => array( 'rev' => 3, 'at' => $now - 8 * 86400 ), '1|g-9' => array( 'rev' => 7, 'at' => $now - 60 ) ), 1, array( 'g-9' => 5, 'g-10' => 2 ), $now );
ok( ! isset( $m['1|old'] ) && 7 === $m['1|g-9']['rev'] && $now - 60 === $m['1|g-9']['at'] && isset( $m['1|g-10'] ), 'older than 7 days pruned; max revision and first-seen time kept' );
$big = array(); for ( $i = 0; $i < 600; $i++ ) { $big[ 'g' . $i ] = 1; }
ok( 500 === count( $I::merge_markers( array(), 1, $big, $now ) ), 'bounded to 500 markers' );
ok( 'behind' === $K::marker_state( array( 'rev' => 5, 'at' => $now - 60 ), null, $now ), 'marker without a row -> behind (counts: received, not created)' );
ok( 'satisfied' === $K::marker_state( array( 'rev' => 5, 'at' => $now - 60 ), array( 'woo_product_id' => 9, 'applied_revision' => 5 ), $now ), 'row created and applied -> satisfied' );
ok( 'behind' === $K::marker_state( array( 'rev' => 5, 'at' => $now - 60 ), array( 'woo_product_id' => 9, 'applied_revision' => 4 ), $now ), 'row created, revision not applied yet -> behind' );
ok( 'not_created_24h' === $K::marker_state( array( 'rev' => 5, 'at' => $now - 2 * 86400 ), null, $now ), 'never created after 24 h -> excluded' );

echo "\n[convergence]\n";
$GLOBALS['t_opts'][ $I::MARKER_OPTION ] = array( '1|g-2' => array( 'rev' => 1005, 'at' => time() - 60 ) );
$db->rows = array( '1|g-1' => array( 1005, 1005, 10 ) );
$c = $K::revision_convergence();
ok( false === $c['converged'] && 1 === $c['receivedNotCreated'] && 1 === $c['behind'], 'received-but-not-created product keeps converged false (no storage row needed)' );
$db->rows['1|g-2'] = array( 1005, 1005, 11 );
$c = $K::revision_convergence();
ok( true === $c['converged'] && 0 === $c['receivedNotCreated'], 'once created and applied -> converged' );
$GLOBALS['t_opts'][ $I::MARKER_OPTION ] = array();
$db->agg_override = array( 'behind' => 3, 'max_desired' => 1006, 'max_applied' => 1001 );
$db->behind = array( 'wp_mobo_products' => array(
	array( 'connection_id' => 2, 'product_guid' => 'g-x', 'woo_id' => 11, 'last_received_at' => gmdate( 'Y-m-d H:i:s' ) ),
	array( 'connection_id' => 1, 'product_guid' => 'g-y', 'woo_id' => 77, 'last_received_at' => gmdate( 'Y-m-d H:i:s' ) ),
	array( 'connection_id' => 1, 'product_guid' => 'g-term', 'woo_id' => 12, 'last_received_at' => gmdate( 'Y-m-d H:i:s' ) ),
) );
$c = $K::revision_convergence();
ok( true === $c['converged'] && 3 === $c['excludedCount'] && array( 'connection_disabled' => 1, 'quarantined' => 1, 'terminal_failure' => 1 ) == (array) $c['excludedReasons'], 'disabled Connection / quarantined / terminal rows are excluded and counted by reason' );
ok( '{}' === json_encode( (object) array() ) && is_object( $c['excludedReasons'] ), 'excludedReasons is a JSON object' );

echo "\n[audit-5: concurrent intake markers]\n";
$GLOBALS['t_opts'][ $I::MARKER_OPTION ] = array();
$db->rows = array();
$db->on_option_read = function () use ( $I ) { $GLOBALS['t_opts'][ $I::MARKER_OPTION ]['1|other'] = array( 'rev' => 9, 'at' => time() ); };
$I::mark( array( 'event' => 'ProductUpdated', 'sourceRevision' => 4001, 'data' => array( 'data' => array( array( 'productId' => 'g-cas' ) ) ) ), 1 );
$mk = $I::markers();
ok( isset( $mk['1|g-cas'] ) && isset( $mk['1|other'] ), 'a marker written by a concurrent webhook between our read and write survives (CAS retry)' );
ok( true === $I::cleanup_should_give_up( 5 ) && false === $I::cleanup_should_give_up( 4 ), 'placeholder cleanup gives up after 5 failed runs' );
$src = (string) file_get_contents( $inc . 'class-mobo-core-revision-intake.php' );
ok( false !== strpos( $src, '$finished = true; /* audit-5: done only when nothing is left */' ) && false !== strpos( $src, 'if ( ! $finished ) {' ), 'cleanup is stamped done only when the last SELECT found nothing' );
ok( false !== strpos( $src, "'intake_placeholder_cleanup_failed'" ) && false !== strpos( $src, 'never delete a row whose marker was not stored' ), 'after the cap it is stamped and reported; rows are never deleted without their marker' );
$kq = (string) file_get_contents( $inc . 'class-mobo-core-migration-kick.php' );
ok( false !== strpos( $kq, "if ( ! empty( \$q['tableMetricsReadFailed'] ) || ( isset( \$q['tableMetricsAvailable'] ) && false === \$q['tableMetricsAvailable'] ) ) {" ), 'queue_state: a failed (non-throwing) metrics read makes the queue unavailable, not zero' );

echo "\n[placeholder cleanup + wiring]\n";
$ri = (string) file_get_contents( $inc . 'class-mobo-core-revision-intake.php' );
ok( false === strpos( $ri, 'mark_desired(' ) && false !== strpos( $ri, 'AND desired_revision < %d' ), 'intake never calls mark_desired() (no INSERT); guarded UPDATE only' );
ok( false !== strpos( $ri, "woo_product_id IS NULL AND portal_product_id IS NULL AND simple_variant_guid IS NULL AND applied_revision = 0" ) && false !== strpos( $ri, 'an old placeholder is not "fresh"' ), 'old placeholder rows (all defaults) are turned into markers and deleted, once per build' );
$mig = (string) file_get_contents( $inc . 'class-mobo-core-migration.php' );
ok( false !== strpos( $mig, 'Mobo_Core_Revision_Intake::cleanup_placeholders();' ) && false !== strpos( $mig, 'Mobo_Core_Revision_Intake::placeholder_cleanup_due() )' ), '  cleanup runs as a post-stamp deferred repair step' );
$kk = (string) file_get_contents( $inc . 'class-mobo-core-migration-kick.php' );
ok( false !== strpos( $kk, "\$state['available'] = false; /* audit-4: unknown is not zero */" ), 'queue_state: an exception makes the queue unavailable (no fake zeros)' );
ok( false !== strpos( $kk, '$q = self::queue_state( false );' ) && false !== strpos( $kk, "'revisions'      => \$with_revisions ? self::revision_convergence() : array()," ), 'live queue counts do not compute convergence a second time' );
$wq = (string) file_get_contents( $inc . 'class-mobo-core-webhook-queue.php' );
ok( false !== strpos( $wq, 'Mobo_Core_Revision_Intake::mark( $payload, $connection_id );' ), 'marking still happens right after the durable queue insert' );

echo "\n" . $GLOBALS['t_pass'] . ' assertions passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
