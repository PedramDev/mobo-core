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

echo "[2] wiring\n";
$ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
ok( false !== strpos( $ps, "self::hold_absent_variations( \$missing_ids, \$parent_id, 'partial_removal_unconfirmed' );\n\t\t\t\tMobo_Core_Revision_Recovery::request_full_snapshot( \$product_guid, \$parent_id, 'variant_partial_removal_unconfirmed' );" ), 'held for the 1-hour confirmation (variants_partial) -> off sale' );
ok( false !== strpos( $ps, "self::hold_absent_variations( \$missing_ids, \$parent_id, 'daily_retire_cap' );" ), 'held by the daily retirement cap -> off sale' );
ok( false !== strpos( $ps, "self::hold_absent_variations( \$postponed, \$parent_id, ! empty( \$failed ) ? 'retirement_failed' : 'per_run_cap' );" ), 'postponed by the per-run cap or a failed retirement -> off sale' );
ok( false !== strpos( $ps, "/* Delivered by this authoritative snapshot: never held. */\n\t\t\t\tif ( class_exists( 'Mobo_Core_Variant_Absence_Hold' ) ) {\n\t\t\t\t\tMobo_Core_Variant_Absence_Hold::release( \$variation_id );" ), 'finalization releases every delivered variation' );
ok( false !== strpos( $ps, "Mobo_Core_Variant_Absence_Hold::release( absint( \$result['id'] ) );" ), 'every delivered variant (upsert_variation, any delivery) releases its hold' );
ok( false !== strpos( $ps, "if ( \$snapshot_complete ) {\n\t\t\t\t\$finalize_result = \$this->finalize_missing_variants(" ) && false !== strpos( $ps, "if ( \$topology_authoritative ) {\n\t\t\t\$expected_variant_total" ), 'holds are only set from finalization, which runs only for an authoritative complete snapshot' );
$cv = (string) file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' );
ok( false !== strpos( $cv, '/* 10.34.79: a variation the Source dropped (absence sale hold) that an order' ) && false !== strpos( $cv, "\$absence_held || 'yes' === (string) \$line_item->get_meta( self::ITEM_META_QUARANTINED, true )" ), 'an order that still reaches a held variation goes to manual review, never bought' );
$lp = (string) file_get_contents( $inc . 'class-mobo-core-variation-lifecycle-policy.php' );
ok( false !== strpos( $lp, "'_mobo_absence_sale_hold', /* 10.34.79" ), 'a restored (G4) variation never keeps the hold' );

echo "\n" . $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . ' failed (PHP ' . PHP_VERSION . ")\n";
exit( $GLOBALS['t_fail'] ? 1 : 0 );
