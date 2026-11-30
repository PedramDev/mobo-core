<?php
/**
 * 10.34.79: a variation an authoritative delivery no longer lists is off sale at
 * once while its retirement waits for the 1-hour confirmation (A2-11 / G4), with
 * its price and stock untouched; a delivery that lists it again releases it.
 * Real Mobo_Core_Variant_Absence_Hold and Source Visibility on stubbed WordPress;
 * the Product Sync / checkout wiring is asserted. The full flow (real
 * finalize_missing_variants) runs in simple-identity-db-test.php [8].
 *
 * Run: php tests-dev/variant-absence-hold-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0;
function ok( $c, $l ) { if ( $c ) { $GLOBALS['t_pass']++; echo "  ok   - {$l}\n"; } else { $GLOBALS['t_fail']++; echo "  FAIL - {$l}\n"; } }

$GLOBALS['posts'] = array(); $GLOBALS['meta'] = array(); $GLOBALS['transients'] = 0;
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function get_post_type( $id ) { return $GLOBALS['posts'][ $id ]['type'] ?? false; }
function get_post_status( $id ) { return $GLOBALS['posts'][ $id ]['status'] ?? false; }
function wp_get_post_parent_id( $id ) { return $GLOBALS['posts'][ $id ]['parent'] ?? 0; }
function get_post_meta( $id, $k, $single = false ) { return $GLOBALS['meta'][ $id ][ $k ] ?? ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['meta'][ $id ][ $k ] ); return true; }
function wc_delete_product_transients( $id ) { $GLOBALS['transients']++; }
$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-variant-absence-hold.php';
require $inc . 'class-mobo-core-source-visibility.php';
final class T_V { public $id; public function __construct( $id ) { $this->id = $id; } public function get_id() { return $this->id; } public function get_parent_id( $c = 'view' ) { return wp_get_post_parent_id( $this->id ); } public function get_meta( $k, $s = true, $c = 'view' ) { return get_post_meta( $this->id, $k, true ); } }
$H = 'Mobo_Core_Variant_Absence_Hold';

$GLOBALS['posts'][100] = array( 'type' => 'product', 'status' => 'publish', 'parent' => 0 );
foreach ( array( 101, 102, 103 ) as $id ) { $GLOBALS['posts'][ $id ] = array( 'type' => 'product_variation', 'status' => 'publish', 'parent' => 100 ); $GLOBALS['meta'][ $id ] = array( '_price' => '900', '_stock' => '4' ); }
$GLOBALS['posts'][104] = array( 'type' => 'product_variation', 'status' => 'trash', 'parent' => 100 );
$before = $GLOBALS['meta'];

echo "[1] hold / release\n";
ok( 2 === $H::hold( array( 102, 103, 104, 100 ), 100, 'partial_removal_unconfirmed' ), 'only live variations are held (trashed child and the parent product are skipped)' );
ok( 0 === $H::hold( array( 102, 103 ), 100, 'again' ), 'idempotent' );
ok( $H::is_held( 102 ) && $H::is_held( 103 ) && ! $H::is_held( 101 ), 'the delivered variation 101 is not held' );
ok( false === Mobo_Core_Source_Visibility::filter_purchasable( true, new T_V( 102 ) ), 'a held variation is not purchasable' );
ok( true === Mobo_Core_Source_Visibility::filter_purchasable( true, new T_V( 101 ) ), 'a delivered variation stays purchasable (the product stays on sale)' );
ok( Mobo_Core_Source_Visibility::HOLD_AVAILABILITY_TEXT === Mobo_Core_Source_Visibility::filter_availability_text( 'In stock', new T_V( 102 ) ), 'the held variation shows the temporary-hold note' );
ok( $before[102]['_price'] === $GLOBALS['meta'][102]['_price'] && $before[102]['_stock'] === $GLOBALS['meta'][102]['_stock'], 'price and stock are untouched' );
ok( $GLOBALS['transients'] > 0, 'product transients are refreshed' );
ok( true === $H::release( 102 ) && ! $H::is_held( 102 ) && true === Mobo_Core_Source_Visibility::filter_purchasable( true, new T_V( 102 ) ), 'listed again: purchasable at once' );
ok( false === $H::release( 101 ), 'release of a variation that was never held is a no-op' );
ok( $before[102] === $GLOBALS['meta'][102], 'after the release its meta equals the original exactly' );

echo "[2] delta release, trashed objects, health\n";
$H::hold( array( 101, 102, 103 ), 100, 'partial_removal_unconfirmed' );
ok( true === $H::release_if_listed( 101, null ) && ! $H::is_held( 101 ), 'a delta that lists the variant (no status stated) releases it' );
ok( true === $H::release_if_listed( 102, true ) && true === Mobo_Core_Source_Visibility::filter_purchasable( true, new T_V( 102 ) ), 'a delta that lists it as purchasable releases it: purchasable again' );
ok( false === $H::release_if_listed( 103, false ) && $H::is_held( 103 ), 'a delta that marks it inactive keeps the hold' );
$GLOBALS['posts'][103]['status'] = 'trash';
ok( ! $H::is_held( 103 ), 'a trashed variation is never reported as held' );
$GLOBALS['posts'][103]['status'] = 'publish';
final class T_WPDB { public $postmeta = 'wp_postmeta'; public $posts = 'wp_posts'; public $last_error = ''; public $rows = array(); public $fail = false; public $sql = '';
	public function prepare( $q, ...$a ) { return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $q ), $a ); }
	public function get_results( $q, $o = null ) { $this->sql = $q; if ( $this->fail ) { $this->last_error = 'x'; return array(); } $this->last_error = ''; return $this->rows; } }
$GLOBALS['wpdb'] = new T_WPDB();
define( 'ARRAY_A', 'ARRAY_A' );
$now = 1800000000;
$GLOBALS['wpdb']->rows = array( array( 'id' => 103, 'v' => 'partial_removal_unconfirmed@' . ( $now - 600 ) ), array( 'id' => 104, 'v' => 'per_run_cap@' . ( $now - 7 * 3600 ) ) );
$hp = $H::health_payload( $now );
ok( 2 === $hp['held'] && 1 === $hp['stale'] && 'warning' === $hp['status'] && 7 * 3600 === $hp['oldestAgeSeconds'] && $now - 7 * 3600 === $hp['oldestAt'], 'health: held count, oldest age, and a warning for a hold older than 6 h' );
ok( false !== strpos( $GLOBALS['wpdb']->sql, "post_type='product_variation' AND p.post_status<>'trash'" ), 'health: trashed variations are not counted' );
$GLOBALS['wpdb']->rows = array( array( 'id' => 103, 'v' => 'x@' . ( $now - 60 ) ) );
ok( 'held' === $H::health_payload( $now )['status'], 'health: a fresh hold is "held", not a warning' );
$GLOBALS['wpdb']->rows = array();
ok( 'ok' === $H::health_payload( $now )['status'] && 0 === $H::health_payload( $now )['held'], 'health: nothing held -> ok' );
$GLOBALS['wpdb']->fail = true;
ok( 'unavailable' === $H::health_payload( $now )['status'], 'health: a read error -> unavailable (never a false "ok")' );
ok( 1700000000 === $H::held_at( 'daily_retire_cap@1700000000' ) && 0 === $H::held_at( 'garbage' ), 'held_at parses the stamp' );

echo "[3] wiring\n";
$ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
ok( false !== strpos( $ps, "self::hold_absent_variations( \$missing_ids, \$parent_id, 'partial_removal_unconfirmed' );\n\t\t\t\tMobo_Core_Revision_Recovery::request_full_snapshot( \$product_guid, \$parent_id, 'variant_partial_removal_unconfirmed' );" ), 'held for the 1-hour confirmation (variants_partial) -> off sale' );
ok( false !== strpos( $ps, "self::hold_absent_variations( \$missing_ids, \$parent_id, 'daily_retire_cap' );" ), 'held by the daily retirement cap -> off sale' );
ok( false !== strpos( $ps, "self::hold_absent_variations( \$postponed, \$parent_id, 'per_run_cap' );" ) && false !== strpos( $ps, "self::hold_absent_variations( \$not_retired, \$parent_id, 'retirement_failed' );" ), 'postponed by the per-run cap -> off sale (per_run_cap); a failed retirement -> off sale (retirement_failed), separate reasons' );
ok( false !== strpos( $ps, "\$absence_releases[ \$target_id ] = array_key_exists( \$target_id, \$flag_updates ) ? \$flag_updates[ \$target_id ] : null;" ) && false !== strpos( $ps, 'Mobo_Core_Variant_Absence_Hold::release_if_listed( $released_id, $listed_purchasable );' ), 'the delta path releases every variant it delivers (unless marked inactive), after the delta is written' );
$hr = (string) file_get_contents( $inc . 'class-mobo-core-health-reporter.php' );
$db = (string) file_get_contents( $inc . 'class-mobo-core-diagnostics-bundle.php' );
ok( false !== strpos( $hr, "'variantAbsenceHold'    => class_exists( 'Mobo_Core_Variant_Absence_Hold' ) ? Mobo_Core_Variant_Absence_Hold::health_payload()" ) && false !== strpos( $db, "'variantAbsenceHold' => class_exists( 'Mobo_Core_Variant_Absence_Hold' ) ? Mobo_Core_Variant_Absence_Hold::health_payload()" ), 'health report and diagnostics bundle carry the held count' );
ok( false !== strpos( $ps, "/* Delivered by this authoritative snapshot: never held. */\n\t\t\t\tif ( class_exists( 'Mobo_Core_Variant_Absence_Hold' ) ) {\n\t\t\t\t\tMobo_Core_Variant_Absence_Hold::release( \$variation_id );" ), 'finalization releases every delivered variation' );
ok( false !== strpos( $ps, "Mobo_Core_Variant_Absence_Hold::release( absint( \$result['id'] ) );" ), 'every delivered variant (upsert_variation, any delivery) releases its hold' );
ok( false !== strpos( $ps, "if ( \$snapshot_complete ) {\n\t\t\t\t\$finalize_result = \$this->finalize_missing_variants(" ) && false !== strpos( $ps, "if ( \$topology_authoritative ) {\n\t\t\t\$expected_variant_total" ), 'holds are only set from finalization, which runs only for an authoritative complete snapshot' );
$cv = (string) file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' );
ok( false !== strpos( $cv, '/* 10.34.79: a variation the Source dropped (absence sale hold) that an order' ) && false !== strpos( $cv, "\$absence_held || 'yes' === (string) \$line_item->get_meta( self::ITEM_META_QUARANTINED, true )" ), 'an order that still reaches a held variation goes to manual review, never bought' );
$lp = (string) file_get_contents( $inc . 'class-mobo-core-variation-lifecycle-policy.php' );
ok( false !== strpos( $lp, "'_mobo_absence_sale_hold', /* 10.34.79" ), 'a restored (G4) variation never keeps the hold' );

echo "\n" . $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . ' failed (PHP ' . PHP_VERSION . ")\n";
exit( $GLOBALS['t_fail'] ? 1 : 0 );
