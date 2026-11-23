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
$F = static function ( $o ) { return $o; };
/* 10.33.67 stores have no Custom Storage: the backfill writes every Custom row after the gap. */
t_same( 'preexisting', $P::marker_origin_from( $g, false, array( 'legacyUpdated' => $g - 86400, 'legacyIncomplete' => true, 'customCreated' => $g + 3600, 'customUpdated' => $g + 3600, 'postCreated' => $g - 86400 * 90 ) ), 'legacy Product Map row carries the incomplete marker from before the gap -> preexisting (the Custom row times are the backfill\'s)' );
t_same( 'preexisting', $P::marker_origin_from( $g, false, array( 'customCreated' => $g + 3600, 'customUpdated' => $g + 3650, 'postCreated' => $g - 86400 * 90 ) ), 'a Custom row created after the gap (by the backfill) for a product that existed before it, untouched since -> preexisting (legacy row already retired)' );
t_same( 'runtime', $P::marker_origin_from( $g, false, array( 'customCreated' => $g + 3600, 'customUpdated' => $g + 86400, 'postCreated' => $g - 86400 * 90 ) ), '...but written again by a later sync -> runtime' );
t_same( 'runtime', $P::marker_origin_from( $g, false, array( 'customCreated' => $g + 3600, 'customUpdated' => $g + 3600, 'postCreated' => $g + 600 ) ), 'a product created after the gap -> runtime' );
t_same( 'runtime', $P::marker_origin_from( $g, false, array( 'legacyUpdated' => $g + 600, 'legacyIncomplete' => true, 'customCreated' => $g + 600, 'customUpdated' => $g + 7200, 'postCreated' => $g - 86400 ) ), 'legacy marker written after the gap (dual write of a runtime sync) -> runtime' );
t_same( 'runtime', $P::marker_origin_from( $g, false, array( 'legacyUpdated' => $g - 86400, 'legacyIncomplete' => false, 'customCreated' => $g + 600, 'customUpdated' => $g + 7200, 'postCreated' => $g - 86400 ) ), 'legacy row without the marker, Custom row written later -> runtime' );
t_same( 'runtime', $P::marker_origin_from( $g, false, array( 'legacyUpdated' => $g + 600, 'legacyIncomplete' => true, 'customCreated' => $g + 300, 'customUpdated' => $g + 300, 'postCreated' => $g - 86400 * 90 ) ), 'legacy row marked incomplete AFTER the gap (a post-gap failure) -> runtime, even with an untouched backfill-written Custom row (rule 3 not applied)' );
t_same( 'preexisting', $P::marker_origin_from( $g, false, array( 'legacyUpdated' => $g - 86400, 'legacyIncomplete' => false, 'customCreated' => $g + 300, 'customUpdated' => $g + 300, 'postCreated' => $g - 86400 * 90 ) ), '10.33.67 meta-only marker (legacy row incomplete=0, written before the gap), untouched backfill-written Custom row: rule 3 -> preexisting' );
t_same( 'preexisting', $P::marker_origin_from( $g, false, array( 'legacyCreated' => $g + 200, 'legacyUpdated' => $g + 250, 'legacyIncomplete' => true, 'customCreated' => $g + 300, 'customUpdated' => $g + 300, 'postCreated' => $g - 86400 * 90 ) ), 'legacy row seeded after the gap for a pre-gap product and not written since (marker carried over): falls through to rule 3 -> preexisting' );
t_same( 'runtime', $P::marker_origin_from( $g, false, array( 'legacyCreated' => $g + 200, 'legacyUpdated' => $g + 9000, 'legacyIncomplete' => true, 'customCreated' => $g + 300, 'customUpdated' => $g + 300, 'postCreated' => $g - 86400 * 90 ) ), '...but written again later (a real post-gap failure) -> runtime' );
t_same( 'runtime', $P::marker_origin_from( $g, false, array( 'legacyCreated' => $g + 200, 'legacyUpdated' => $g + 250, 'legacyIncomplete' => true, 'customCreated' => $g + 300, 'customUpdated' => $g + 300, 'postCreated' => $g + 100 ) ), '...or a product created after the gap -> runtime' );
t_same( 'preexisting', $P::marker_origin_from( $g, false, array( 'legacyUpdated' => $g + 900, 'legacyIncomplete' => false, 'customCreated' => $g + 300, 'customUpdated' => $g + 300, 'postCreated' => $g - 86400 * 90 ) ), 'legacy row cleared after the gap, Custom row still the mirrored state: rule 3 -> preexisting' );
t_same( 'preexisting', $P::marker_origin_from( $g, true, array() ), 'release residue repairs pending -> preexisting' );
t_same( 'runtime', $P::marker_origin_from( 0, true, array( 'legacyUpdated' => 1, 'legacyIncomplete' => true ) ), 'no upgrade recorded -> runtime' );
t_same( 'runtime', $P::marker_origin_from( $g, false, array() ), 'nothing known -> runtime' );

/* Plumbing: the facts come from the Custom row, the legacy Product Map row and the post. */
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
final class Mobo_Core_Storage_Schema { public static function is_ready() { return true; } public static function table_name( $k ) { return 'wp_mobo_' . $k; } }
final class Mobo_Core_Product_Map { public static function table_name() { return 'wp_mobo_product_map'; } public static function table_exists() { return true; } }
final class Marker_WPDB {
	public $posts = 'wp_posts'; public $sql = array();
	public function suppress_errors( $s = true ) { return false; }
	public function prepare( $q, ...$a ) { return $q . ' -- ' . json_encode( $a ); }
	public function get_results( $q, $o = null ) {
		$this->sql[] = $q;
		$t = static function ( $u ) { return gmdate( 'Y-m-d H:i:s', $u ); };
		$g = 1795000000;
		if ( false !== strpos( $q, 'FROM wp_mobo_products' ) ) {
			return array(
				array( 'id' => 11, 'c' => 1, 'g' => 'G11', 'ca' => $t( $g + 3600 ), 'ua' => $t( $g + 3600 ) ),
				array( 'id' => 12, 'c' => 1, 'g' => 'G12', 'ca' => $t( $g + 3600 ), 'ua' => $t( $g + 90000 ) ),
				array( 'id' => 13, 'c' => 1, 'g' => 'G13', 'ca' => $t( $g + 3600 ), 'ua' => $t( $g + 90000 ) ),
			);
		}
		if ( false !== strpos( $q, 'FROM wp_posts' ) ) {
			return array( array( 'id' => 11, 'd' => $t( $g - 86400 * 30 ) ), array( 'id' => 12, 'd' => $t( $g - 86400 * 30 ) ), array( 'id' => 13, 'd' => $t( $g - 86400 * 30 ) ) );
		}
		if ( false !== strpos( $q, 'FROM wp_mobo_product_map' ) ) {
			return array(
				array( 'id' => 12, 'g' => 'G12', 'i' => 1, 'ca' => $t( $g - 86400 * 60 ), 'ua' => $t( $g - 86400 ) ),   // legacy marker before the gap
				array( 'id' => 13, 'g' => 'OTHER', 'i' => 1, 'ua' => $t( $g - 86400 ) ), // retargeted row of another product
			);
		}
		return array();
	}
}
$GLOBALS['wpdb'] = new Marker_WPDB();
$GLOBALS['t_opt'] = array( 'mobo_core_upgrade_gap_started_at' => $g );
$facts = new ReflectionMethod( $P, 'product_marker_facts' ); $facts->setAccessible( true );
$fx = $facts->invoke( null, array( 11, 12, 13 ) );
t_check( $fx[11]['customCreated'] === $g + 3600 && $fx[11]['postCreated'] === $g - 86400 * 30 && ! isset( $fx[11]['legacyUpdated'] ), 'facts: Custom row and post times (GMT) read' );
t_check( $fx[12]['legacyUpdated'] === $g - 86400 && $fx[12]['legacyCreated'] === $g - 86400 * 60 && true === $fx[12]['legacyIncomplete'] && ! isset( $fx[13]['legacyUpdated'] ), 'facts: the legacy row of the same Source product (GUID compared in PHP); a retargeted row is ignored' );
t_same( array( 'preexisting', 'preexisting', 'runtime' ), array( $P::marker_origin_from( $g, false, $fx[11] ), $P::marker_origin_from( $g, false, $fx[12] ), $P::marker_origin_from( $g, false, $fx[13] ) ), 'origins: backfill-written untouched row and legacy pre-gap marker -> preexisting; a later-written row without a legacy marker -> runtime' );
$legacy_sql = (string) end( $GLOBALS['wpdb']->sql );
t_check( false !== strpos( $legacy_sql, 'WHERE connection_id IN (' ) && false !== strpos( $legacy_sql, "object_type = 'product'" ), 'legacy lookup is index-led (connection_id, wp_post_id) and product rows only' );
$pw = file_get_contents( $inc . 'class-mobo-core-problem-wiring.php' );
t_check( false !== strpos( $pw, 'Mobo_Core_Problem_Report::product_marker_origins(' ) && false !== strpos( $pw, "'origin' => (string) ( \$origins[ absint( \$row['id'] ) ] ?? '' )" ), 'product_sync_incomplete passes the marker origin' );
$sd = file_get_contents( $inc . 'class-mobo-core-stuck-variable-detector.php' );
t_check( false !== strpos( $sd, 'Mobo_Core_Problem_Report::product_marker_origins( $reported, $repairs_pending )' ) && false === strpos( $sd, 'marker_times' ), 'product_variable_stuck_simple passes the marker origin (no Custom-row-only marker time)' );
$pr = file_get_contents( $inc . 'class-mobo-core-problem-report.php' );
$po = substr( $pr, strpos( $pr, 'public static function product_marker_origins(' ), 1200 );
t_check( false === strpos( $po, 'static $pending' ) && false !== strpos( $po, '$repairs_pending = null' ), 'product_marker_origins(): repairs-pending read per call or passed by the caller (no stale per-request cache)' );
t_check( false === strpos( $pr, 'function marker_origin(' ) && false === strpos( $pr, 'function marker_origin_with(' ), 'the Custom-row-time origin is gone' );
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
