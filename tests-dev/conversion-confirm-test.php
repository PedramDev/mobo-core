<?php
/**
 * 10.34.79 owner decisions:
 *  [1] the Variable -> Simple conversion (absence kind "attributes": an empty
 *      attribute set on a Variable product with live variations) is confirmed
 *      after 15 minutes plus a separate, later delivery; every other absence
 *      kind, above all variants_partial, still waits 1 hour;
 *  [2] the health report shows the checkout validation switches read-only.
 * Real Mobo_Core_Revision_Recovery::absence_confirmed() on an in-memory option
 * store with a controllable clock; the Product Sync gates are asserted.
 *
 * Run: php tests-dev/conversion-confirm-test.php   (PHP 7.4 and 8.x)
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0; $GLOBALS['o'] = array();
function ok( $c, $l ) { if ( $c ) { $GLOBALS['t_pass']++; echo "  ok   - {$l}\n"; } else { $GLOBALS['t_fail']++; echo "  FAIL - {$l}\n"; } }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['o'] ) ? $GLOBALS['o'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['o'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['o'][ $k ] ); return true; }
function apply_filters( $t, $v ) { return $v; }
final class Mobo_Core_Settings {
	public static $v = array();
	public static function get( $k, $d = null ) { return array_key_exists( $k, self::$v ) ? self::$v[ $k ] : get_option( $k, $d ); }
	public static function update( $k, $v, $a = null ) { self::$v[ $k ] = $v; return true; }
	public static function enabled( $k, $d = '0' ) { return in_array( strtolower( (string) self::get( $k, $d ) ), array( '1', 'yes', 'true', 'on' ), true ); }
}
/* The clock is driven through the stored rows: every check below moves the
 * recorded first/last observation back by the simulated elapsed time. */
$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-revision-recovery.php';
$R = 'Mobo_Core_Revision_Recovery';
function age_row( $key, $seconds ) {
	$rows = get_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, array() );
	$rows[ $key ]['first'] -= $seconds; $rows[ $key ]['last'] -= $seconds;
	update_option( Mobo_Core_Revision_Recovery::ABSENCE_OPTION, $rows );
}

echo "[1] confirmation windows\n";
ok( 900 === $R::CONVERSION_CONFIRM_AFTER && 3600 === $R::ABSENCE_CONFIRM_AFTER, 'conversion 15 min, other absences 1 h' );
ok( 900 === $R::confirm_after( 'attributes' ) && 3600 === $R::confirm_after( 'variants_partial' ) && 3600 === $R::confirm_after( 'variants' ) && 3600 === $R::confirm_after( 'simple_variant' ), 'only the attributes kind (Variable -> Simple switch) uses 15 min' );
$G = 'aaaaaaaa-0000-4000-8000-000000000001';
ok( false === $R::absence_confirmed( $G, 'attributes', 'sync-A' ), 'conversion: first delivery records, does not apply' );
age_row( 'attributes:' . $G, 14 * 60 );
ok( false === $R::absence_confirmed( $G, 'attributes', 'sync-B' ), 'conversion: a separate delivery 14 min later does not apply yet' );
age_row( 'attributes:' . $G, 2 * 60 );
ok( false === $R::absence_confirmed( $G, 'attributes', 'sync-A' ), 'conversion: the SAME delivery replayed 16 min later never confirms itself' );
ok( true === $R::absence_confirmed( $G, 'attributes', 'sync-B' ), 'conversion: a separate delivery 16 min later applies the switch' );
$P = 'aaaaaaaa-0000-4000-8000-000000000002';
ok( false === $R::absence_confirmed( $P, 'variants_partial', 'sync-A', 'S1' ), 'partial removal: first delivery records' );
age_row( 'variants_partial:' . $P, 16 * 60 );
ok( false === $R::absence_confirmed( $P, 'variants_partial', 'sync-B', 'S1' ), 'partial removal: a separate delivery 16 min later still waits (1 h)' );
age_row( 'variants_partial:' . $P, 45 * 60 );
ok( true === $R::absence_confirmed( $P, 'variants_partial', 'sync-C', 'S1' ), 'partial removal: confirmed after 1 h' );
$now = 1800000000;
ok( 'waiting' === $R::absence_decision( array( 'first' => $now - 1000, 'last' => $now - 10, 'delivery' => 'a' ), $now, 'b' ), 'pure: default wait stays 1 h (existing callers unchanged)' );
ok( 'confirmed' === $R::absence_decision( array( 'first' => $now - 1000, 'last' => $now - 10, 'delivery' => 'a' ), $now, 'b', '', 900 ), 'pure: 15 min wait confirms after 1000 s' );

$row = array( 'first' => $now - 1000, 'last' => $now - 10, 'delivery' => 'a' );
ok( 'waiting' === $R::absence_decision( $row, $now, '', '', 900, true ), 'strict: a delivery without id never confirms' );
ok( 'first' === $R::absence_decision( array( 'first' => $now - 5000, 'last' => $now - 10, 'delivery' => '' ), $now, 'b', '', 900, true ), 'strict: a wait started without id restarts with the first identified delivery' );
ok( 'confirmed' === $R::absence_decision( array( 'first' => $now - 5000, 'last' => $now - 10, 'delivery' => '' ), $now, 'b', '', 900, false ), 'non-strict kinds keep their behaviour' );
$G2 = 'aaaaaaaa-0000-4000-8000-000000000003';
ok( false === $R::absence_confirmed( $G2, 'attributes', '' ), 'attributes: no-id delivery starts the wait' );
age_row( 'attributes:' . $G2, 2 * 3600 );
ok( false === $R::absence_confirmed( $G2, 'attributes', '' ) && false === $R::absence_confirmed( $G2, 'attributes', 'sync-Z' ), 'attributes: no-id never confirms; the first id restarts the wait' );

echo "[2] product sync gates\n";
$ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
ok( false !== strpos( $ps, '&& ! $this->confirm_simple_conversion( $product_id, $product_guid, $sync_id ) ) {' ), 'UpdateVariant topology gate (the type switch) passes the delivery syncId through the shared gate' );
ok( false !== strpos( $ps, "Mobo_Core_Revision_Recovery::absence_confirmed( \$product_guid, 'attributes', \$this->attribute_gate_delivery )" ) && false !== strpos( $ps, "\$this->attribute_gate_delivery = sanitize_text_field( (string) \$this->get_value( \$payload, 'syncId', '' ) );" ), 'ProductUpdated attribute gate gets the ENVELOPE syncId (behaviour: simple-identity-db-test [9])' );
ok( false !== strpos( $ps, "Mobo_Core_Revision_Recovery::absence_confirmed( \$product_guid, 'variants_partial', \$sync_id, md5( implode( ',', \$missing_guids ) ) )" ), 'partial removal keeps its own (1 h) kind' );

echo "[2b] atomic Variable -> Simple, deterministic failures (behaviour: simple-identity-db-test [10])\n";
ok( false !== strpos( $ps, "if ( \$topology_authoritative && 0 === \$desired_attribute_count\n\t\t\t&& ! ( 0 === \$variant_total && empty( \$variants ) )" ) && false !== strpos( $ps, "'skippedBecause' => 'simple_conversion_inconsistent_set'" ) && false !== strpos( $ps, '$waiting_commerce = $this->apply_waiting_set_commerce( $product_id, $variants, $variant_list_authoritative && count( $variants ) === $variant_total );' ), 'an inconsistent no-attribute set (not the zero-variant snapshot) is refused before any topology mutation, applies live price/stock and is consumed' );
ok( false !== strpos( $ps, "self::hold_conversion_sale( \$product_id, (string) \$state['productGuid'], 'conversion_rolled_back' );" ) && false !== strpos( $ps, "self::hold_conversion_sale( \$product_id, \$product_guid, 'mapped_variant_missing' );" ), 'a rollback and a missing mapped variant always put the product on a temporary sale hold' );
ok( false !== strpos( $ps, "if ( \$topology_authoritative && 0 === \$desired_attribute_count && ! empty( \$variants ) && \$product instanceof WC_Product && \$product->is_type( 'variable' )" ), 'G4 uses the built attribute count (names without values are empty)' );
ok( false !== strpos( $ps, "\$this->arm_simple_conversion_rollback( \$product_id, 1 === count( \$variants ) && is_array( reset( \$variants ) ) ? \$this->extract_variant_guid( reset( \$variants ) ) : '' );" ) && false !== strpos( $ps, "\$this->rollback_simple_conversion( get_class( \$e ) . ': ' . \$e->getMessage() );" ), 'a consistent conversion is armed for rollback; exceptions and failed results roll the parent back' );
ok( false !== strpos( $ps, "throw new Mobo_Core_Deterministic_Sync_Failure( 'A variation without selection attributes cannot be written under a Variable product" ), 'a variation without selection attributes is refused before any write (deterministic)' );
require_once $inc . 'class-mobo-core-product-sync.php';
require_once $inc . 'class-mobo-core-webhook-queue.php';
$d = Mobo_Core_Webhook_Queue::processor_exception_result( new Mobo_Core_Deterministic_Sync_Failure( 'inconsistent set' ) );
$w = Mobo_Core_Webhook_Queue::processor_exception_result( new Mobo_Core_Variation_Write_Failure( 'Could not durably persist the variation crash marker before mutation.' ) );
$x = Mobo_Core_Webhook_Queue::processor_exception_result( new RuntimeException( 'token=secret' ) );
ok( true === $d['data']['nonRetryable'] && false !== strpos( $d['message'], 'inconsistent set' ), 'queue: deterministic failure -> terminal for its event, real message' );
ok( false === $w['data']['nonRetryable'] && false !== strpos( $w['message'], 'Could not durably persist' ), 'queue: durable-write failure -> retried, real message' );
ok( false === $x['data']['nonRetryable'] && false === strpos( $x['message'], 'secret' ), 'queue: other exceptions -> retried, message not logged' );

echo "[2c] one gate for every Variable -> Simple path (behaviour: simple-identity-db-test [12])\n";
ok( false !== strpos( $ps, "'variable' === Mobo_Core_Simple_Identity_Rule::raw_product_type( \$product_id )\n\t\t\t&& empty( \$this->conversion_gate_confirmed[ \$product_id ] ) ) {\n\t\t\treturn new WP_Error( 'mobo_core_simple_conversion_unconfirmed'" ), 'force_product_simple_if_needed refuses a Variable product without the gate of this event' );
ok( 3 <= substr_count( $ps, '$this->confirm_simple_conversion( $product_id, $product_guid' ) && false !== strpos( $ps, "\$this->confirm_simple_conversion( \$product_id, \$product_guid, sanitize_text_field( (string) \$this->get_value( \$payload, 'syncId', '' ) ) )" ) && false !== strpos( $ps, "\$this->confirm_simple_conversion( \$product_id, \$product_guid, (string) \$state['syncId'] )" ), 'UpdateVariant, ProductUpdated and Manual Sync switches all call the shared gate' );
$hc = (string) file_get_contents( $inc . 'class-mobo-core-health-read-cache.php' );
ok( false !== strpos( $hc, "if ( (string) ( \$snapshot['buildId'] ?? '' ) !== self::current_build_id() ) {" ) && false !== strpos( $hc, "'buildId'       => self::current_build_id()," ), 'health snapshot cached by another build of the same version is answered live (pluginBuildFingerprint per build)' );
$hrp = (string) file_get_contents( $inc . 'class-mobo-core-health-reporter.php' );
ok( false !== strpos( $hrp, "'conversionSaleHold'    => class_exists( 'Mobo_Core_Variant_Absence_Hold' ) ? Mobo_Core_Variant_Absence_Hold::conversion_hold_health_payload()" ), 'health report carries conversionSaleHold next to variantAbsenceHold' );
ok( false !== strpos( $hrp, "'conversionWaiting'     => class_exists( 'Mobo_Core_Variant_Absence_Hold' ) ? Mobo_Core_Variant_Absence_Hold::conversion_waiting_health_payload()" ) && 4 === substr_count( $ps, 'self::record_conversion_waiting( $product_id, array(' ), 'health report carries conversionWaiting; every waiting path (PU, UV x2, Manual Sync) records it with its first wait time' );
ok( false !== strpos( $hrp, 'Mobo_Core_Revision_Recovery::sweep_conversion_waiting();' ), 'every health report (the transport of full-snapshot requests) runs the waiting-conversion re-ask sweep' );

echo "[3] checkout validation in the health report (read-only)\n";
require $inc . 'class-mobo-core-health-reporter.php';
$p = Mobo_Core_Health_Reporter::checkout_validation_payload();
ok( false === $p['masterEnabled'] && false === $p['sourceCartValidationEnabled'] && false === $p['sourceCartValidationEffective'], 'fresh install defaults: master OFF, Source cart validation OFF (reported, not changed)' );
Mobo_Core_Settings::$v = array( 'mobo_core_checkout_validation_enabled' => '1', 'mobo_core_checkout_mobo_cart_validation_enabled' => '1' );
$p = Mobo_Core_Health_Reporter::checkout_validation_payload();
ok( true === $p['masterEnabled'] && true === $p['sourceCartValidationEnabled'] && true === $p['sourceCartValidationEffective'] && false === $p['cloneGuardBlocksPurchase'], 'both ON: effective ON' );
Mobo_Core_Settings::$v = array( 'mobo_core_checkout_validation_enabled' => '0', 'mobo_core_checkout_mobo_cart_validation_enabled' => '1' );
ok( false === Mobo_Core_Health_Reporter::checkout_validation_payload()['sourceCartValidationEffective'], 'cart ON but master OFF: not effective' );
ok( Mobo_Core_Settings::$v === array( 'mobo_core_checkout_validation_enabled' => '0', 'mobo_core_checkout_mobo_cart_validation_enabled' => '1' ), 'the health read writes nothing' );
$hr = (string) file_get_contents( $inc . 'class-mobo-core-health-reporter.php' );
ok( false !== strpos( $hr, "'checkoutValidation'    => self::checkout_validation_payload()," ), 'health report carries checkoutValidation' );

echo "\n" . $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . ' failed (PHP ' . PHP_VERSION . ")\n";
exit( $GLOBALS['t_fail'] ? 1 : 0 );
