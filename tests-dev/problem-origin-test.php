<?php
/**
 * Problem origin (Backend soak): pre-existing data problems reported only after
 * the upgrade must not count as new regressions.
 *
 *  - Mobo_Core_Problem_Report::origin_for(): explicit origin wins; scope
 *    'migration', codes migration_* / storage_backfill_* and the known
 *    migration codes -> 'migration'; everything else 'runtime';
 *  - every reported item carries a top-level 'origin';
 *  - Mobo_Core_Attribute_Hold::problem_origin_with(): a hold on a product that
 *    existed before the upgrade, found within 14 days after it (the
 *    post-upgrade resend) -> 'preexisting'; otherwise 'runtime';
 *  - product_sync_incomplete / product_variable_stuck_simple: 'preexisting' when
 *    the marker predates the upgrade gap or the release residue repairs are
 *    still pending (marker_origin_with);
 *  - the origin is frozen at first sight while the item is open;
 *  - the upgrade-gap start is reset per target version.
 *
 * Run: php tests-dev/problem-origin-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['checks'] = 0; $GLOBALS['fails'] = 0;
function t_check( $c, $l ) { $GLOBALS['checks']++; if ( $c ) { echo "  ok   - {$l}\n"; return; } $GLOBALS['fails']++; echo "  FAIL - {$l}\n"; }
function t_same( $e, $a, $l ) { t_check( $e === $a, $l . ( $e === $a ? '' : ' (expected ' . var_export( $e, true ) . ', got ' . var_export( $a, true ) . ')' ) ); }
if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); } }
if ( ! function_exists( 'absint' ) ) { function absint( $v ) { return abs( (int) $v ); } }
if ( ! function_exists( 'sanitize_text_field' ) ) { function sanitize_text_field( $t ) { return trim( (string) $t ); } }

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require_once $inc . 'class-mobo-core-problem-report.php';
require_once $inc . 'class-mobo-core-attribute-hold.php';
$P = 'Mobo_Core_Problem_Report';

echo "[1] Problem_Report::origin_for()\n";
t_same( 'migration', $P::origin_for( 'migration_objects_quarantined_many', 'migration' ), 'migration_objects_quarantined_many (pre-existing quarantined objects in the snapshot) -> migration' );
t_same( 'migration', $P::origin_for( 'migration_object_quarantined', 'migration' ), 'migration_object_quarantined -> migration' );
t_same( 'migration', $P::origin_for( 'migration_blocked', 'migration' ), 'migration_blocked -> migration' );
t_same( 'migration', $P::origin_for( 'storage_backfill_blocked', 'storage' ), 'storage_backfill_blocked -> migration' );
t_same( 'migration', $P::origin_for( 'connection_ownership_conflict', 'storage' ), 'connection_ownership_conflict -> migration' );
t_same( 'migration', $P::origin_for( 'pricing_rule_benefit_as_written', 'config' ), 'pricing_rule_benefit_as_written -> migration' );
t_same( 'migration', $P::origin_for( 'pricing_rule_semantics_changed', 'config' ), 'pricing_rule_semantics_changed -> migration' );
t_same( 'migration', $P::origin_for( 'inherited_run_frozen', 'product' ), 'inherited_run_frozen (products of an expired pre-upgrade Sync) -> migration' );
t_same( 'migration', $P::origin_for( 'storage_backfill_excluded', 'storage' ), 'storage_backfill_excluded (off sale after an exclusion) -> migration' );
t_same( 'migration', $P::origin_for( 'intake_placeholder_cleanup_failed', 'queue' ), 'intake_placeholder_cleanup_failed -> migration' );
t_same( 'migration', $P::origin_for( 'backfill_degraded', 'storage' ), 'backfill_degraded -> migration' );
t_same( 'runtime', $P::origin_for( 'webhook_event_failed', 'queue' ), 'webhook_event_failed -> runtime' );
t_same( 'runtime', $P::origin_for( 'product_attribute_hold', 'product' ), 'product_attribute_hold without an explicit origin -> runtime' );
t_same( 'preexisting', $P::origin_for( 'product_attribute_hold', 'product', 'preexisting' ), 'an explicit origin wins (preexisting)' );
t_same( 'runtime', $P::origin_for( 'migration_blocked', 'migration', 'runtime' ), '...also against the defaults' );
t_same( 'migration', $P::origin_for( 'migration_blocked', 'migration', 'bogus' ), 'an invalid explicit origin falls back to the default' );

echo "\n[2] stored and reported\n";
$row = $P::build_row( 'product_attribute_hold', array( 'severity' => 'error', 'scope' => 'product', 'object_id' => '28498', 'origin' => 'preexisting', 'data' => array( 'reasons' => array( 'x' ), 'origin' => 'variants' ) ) );
$data = json_decode( $row['data_json'], true );
t_check( 'preexisting' === $data['_origin'] && 'variants' === $data['origin'], 'build_row(): origin stored as data._origin (first key); the hold\'s own data.origin is untouched' );
$to_item = new ReflectionMethod( $P, 'row_to_item' ); $to_item->setAccessible( true );
if ( ! function_exists( 'get_option' ) ) { function get_option( $n, $d = false ) { return $d; } }
$item = null;
try {
	$item = $to_item->invoke( null, array_merge( $row, array( 'attempts' => 1, 'first_seen_at' => '2026-11-23 10:00:00', 'last_seen_at' => '2026-11-23 10:00:00', 'status' => 'open', 'resolved_at' => null ) ) );
} catch ( Throwable $e ) {
	$item = null;
}
if ( is_array( $item ) ) {
	t_same( 'preexisting', $item['origin'], 'reported item: top-level origin' );
	$old = $to_item->invoke( null, array_merge( $row, array( 'code' => 'migration_objects_quarantined_many', 'scope' => 'migration', 'data_json' => '{"count":125}', 'attempts' => 1, 'first_seen_at' => null, 'last_seen_at' => null, 'status' => 'open', 'resolved_at' => null ) ) );
	t_same( 'migration', $old['origin'], 'an item stored before this release (no _origin) gets the default origin' );
} else {
	$src = file_get_contents( $inc . 'class-mobo-core-problem-report.php' );
	t_check( false !== strpos( $src, "'origin'       => is_array( \$data ) && in_array( (string) ( \$data['_origin'] ?? '' ), self::ORIGINS, true )" ), 'reported item: top-level origin (source check)' );
}

echo "\n[3] attribute holds found by the post-upgrade resend\n";
$H   = 'Mobo_Core_Attribute_Hold';
$gap = 1795000000;
t_same( 'preexisting', $H::problem_origin_with( $gap, $gap - 86400 * 300, $gap + 3600 ), 'existing product (created before the upgrade), hold found 1 h after the upgrade -> preexisting' );
t_same( 'preexisting', $H::problem_origin_with( $gap, $gap - 1, $gap + 13 * 86400 ), '...13 days after -> preexisting' );
t_same( 'runtime', $H::problem_origin_with( $gap, $gap - 86400, $gap + 15 * 86400 ), '...15 days after -> runtime' );
t_same( 'runtime', $H::problem_origin_with( $gap, $gap + 60, $gap + 3600 ), 'a product created after the upgrade -> runtime' );
t_same( 'runtime', $H::problem_origin_with( 0, $gap - 86400, $gap ), 'no upgrade recorded -> runtime' );
$hs = file_get_contents( $inc . 'class-mobo-core-attribute-hold.php' );
t_check( false !== strpos( $hs, "'origin'      => self::problem_origin( \$product_id )," ), 'the attribute-hold problem passes that origin' );

echo "\n[4] incomplete / stuck-simple markers\n";
$g = 1795000000;
$at = static function ( $t ) { return gmdate( 'Y-m-d H:i:s', $t ); };
t_same( 'preexisting', $P::marker_origin_with( $g, $at( $g - 86400 ), false ), 'marker older than the upgrade gap -> preexisting' );
t_same( 'runtime', $P::marker_origin_with( $g, $at( $g + 600 ), false ), 'marker set after the gap, repairs done -> runtime' );
t_same( 'preexisting', $P::marker_origin_with( $g, $at( $g + 600 ), true ), 'marker after the gap but the release residue repairs are still pending -> preexisting' );
t_same( 'runtime', $P::marker_origin_with( 0, $at( $g - 86400 ), true ), 'no upgrade recorded -> runtime' );
t_same( 'runtime', $P::marker_origin_with( $g, '', false ), 'unknown marker time, repairs done -> runtime' );
$pw = file_get_contents( $inc . 'class-mobo-core-problem-wiring.php' );
t_check( false !== strpos( $pw, 'SELECT woo_product_id id, product_guid g, updated_at u FROM {$table} WHERE sync_incomplete = 1' ) && false !== strpos( $pw, "'origin' => method_exists( 'Mobo_Core_Problem_Report', 'marker_origin' ) ? Mobo_Core_Problem_Report::marker_origin( (string) ( \$row['u'] ?? '' ) )" ), 'product_sync_incomplete passes the marker origin' );
$sd = file_get_contents( $inc . 'class-mobo-core-stuck-variable-detector.php' );
t_check( false !== strpos( $sd, "Mobo_Core_Problem_Report::marker_origin( (string) ( \$markers[ absint( \$id ) ] ?? '' ) )" ) && false !== strpos( $sd, '$markers = self::marker_times( $reported );' ), 'product_variable_stuck_simple passes the marker origin' );
$mg = file_get_contents( $inc . 'class-mobo-core-migration.php' );
t_check( false !== strpos( $mg, 'public static function release_repairs_pending() {' ), 'Migration::release_repairs_pending() (the residue finalizer state) is public' );

echo "\n[5] origin frozen at first sight\n";
final class Origin_WPDB {
	public $stored = null; public $last = '';
	public function suppress_errors( $s = true ) { return false; }
	public function prepare( $q, ...$a ) { $this->last = $q; return $q; }
	public function get_var( $q ) { return $this->stored; }
}
$GLOBALS['wpdb'] = new Origin_WPDB();
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $v ) { return json_encode( $v ); } }
$keep = new ReflectionMethod( $P, 'keep_first_origin' ); $keep->setAccessible( true );
$new  = $P::encode_data( array( '_origin' => 'runtime', 'n' => 2 ) );
$GLOBALS['wpdb']->stored = $P::encode_data( array( '_origin' => 'preexisting', 'n' => 1 ) );
$out = json_decode( $keep->invoke( null, 'id1', $new ), true );
t_check( 'preexisting' === $out['_origin'] && 2 === $out['n'], 'an update of an OPEN item keeps the stored origin (preexisting stays preexisting), the data is refreshed' );
t_check( false !== strpos( $GLOBALS['wpdb']->last, "status = 'open'" ), '...only an open item freezes it (a resolved item that comes back is a new sighting)' );
$GLOBALS['wpdb']->stored = null;
t_same( 'runtime', json_decode( $keep->invoke( null, 'id1', $new ), true )['_origin'], 'first sight: the computed origin is stored' );
$GLOBALS['wpdb']->stored = '{"n":1}';
t_same( 'runtime', json_decode( $keep->invoke( null, 'id1', $new ), true )['_origin'], 'a stored item without an origin (older release): the computed origin' );
$src = file_get_contents( $inc . 'class-mobo-core-problem-report.php' );
t_check( false !== strpos( $src, "\$row['data_json'] = self::keep_first_origin( \$row['id'], \$row['data_json'] );" ), 'record() applies it before the upsert' );
t_check( false !== strpos( $src, 'public static function resolve_code( $code ) {' ) && false !== strpos( $src, "SET status = 'resolved', resolved_at = %s WHERE code = %s AND status = 'open'" ), 'resolve_code() resolves every open item of a code (one-time cleanup)' );

echo "\n[6] upgrade gap per target version\n";
$core = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/mobo-core.php' );
t_check( false !== strpos( $core, "MOBO_CORE_VERSION !== (string) get_option( 'mobo_core_upgrade_gap_version', '' )" ) && false !== strpos( $core, "update_option( 'mobo_core_upgrade_gap_started_at', time(), false );" ) && false !== strpos( $core, "update_option( 'mobo_core_upgrade_gap_version', MOBO_CORE_VERSION, false );" ), 'mobo_core_upgrade_gap_started_at is reset when the target version changes (not only the first time)' );
t_check( false !== strpos( $core, "false === get_option( 'mobo_core_post_upgrade_order_catchup_done', false )" ) && false !== strpos( $core, 'if ( ! $mobo_core_gap_keep ) {' ), '...but kept while the one-time order catch-up of an open earlier gap is pending (never shrinks its window)' );

echo "\n" . $GLOBALS['checks'] . ' checks, ' . $GLOBALS['fails'] . ' failure(s) on PHP ' . PHP_VERSION . "\n";
exit( $GLOBALS['fails'] > 0 ? 1 : 0 );
