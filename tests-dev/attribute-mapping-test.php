<?php
/**
 * Standalone test (mapping audit): colliding attribute values are held, never
 * merged; signature adoption needs exact canonical values and an unowned
 * sibling; variations are not sold while the attribute structure rebuilds;
 * "|" / entity / 4-byte values are held or normalized; a GUID rebind drops the
 * stale portalVariantId. (Real WordPress sanitize_title is exercised by the live
 * check; here a stub reproduces its lossy parts: ZWNJ dropped, x for the
 * multiplication sign, case folded, spaces to dashes.)
 *
 * Run: php tests-dev/attribute-mapping-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
function sanitize_title( $v ) {
	$v = str_replace( array( "\xE2\x80\x8C", "\xE2\x80\x8D" ), '', (string) $v ); // ZWNJ / ZWJ dropped
	$v = str_replace( "\xC3\x97", 'x', $v );                                      // × -> x
	$v = mb_strtolower( $v, 'UTF-8' );
	$v = preg_replace( '/[^\p{L}\p{N}\s_-]+/u', '', $v );                           // punctuation dropped
	return trim( preg_replace( '/[\s-]+/u', '-', $v ), '-' );
}
function wp_json_encode( $v ) { return json_encode( $v ); }

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-variation-identity-policy.php';
$P = 'Mobo_Core_Variation_Identity_Policy';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}

$zwnj  = "سفید\xE2\x80\x8Cمات";
$plain = 'سفیدمات';
check( $P::attribute_signature( array( 'رنگ' => $zwnj ) ) === $P::attribute_signature( array( 'رنگ' => $plain ) ), 'premise: the lossy signature merges ZWNJ / no-ZWNJ values' );
check( $P::canonical_value( $zwnj ) !== $P::canonical_value( $plain ), '#1: canonical value keeps ZWNJ' );
check( $P::canonical_value( '30×40' ) !== $P::canonical_value( '30x40' ), '#1: canonical value keeps x vs ×' );
check( 'A & B' === $P::canonical_value( 'A &amp; B' ) && 'a b' === $P::canonical_value( "  a\xC2\xA0 b " ), '#3: entities decoded, NBSP/whitespace normalized' );

$p = $P::value_problems( array( 'color' => array( $zwnj, $plain, 'آبی' ) ) );
check( 1 === count( $p ) && 'collision' === $p[0]['reason'] && 2 === count( $p[0]['values'] ), '#1: ZWNJ collision detected (held, not merged)' );
$p = $P::value_problems( array( 'size' => array( '30×40', '30x40' ) ) );
check( 1 === count( $p ) && 'collision' === $p[0]['reason'], '#1: × / x collision detected' );
check( array() === $P::value_problems( array( 'color' => array( 'Red', 'Blue', 'آبی' ) ) ), 'distinct values: no problem' );
check( array() === $P::value_problems( array( 'color' => array( 'Red', 'red' ) ) ), 'case-only duplicates are left to the existing duplicate validation' );
$p = $P::value_problems( array( 'size' => array( 'S|M' ) ) );
check( 1 === count( $p ) && 'delimiter' === $p[0]['reason'], '#3: a value with "|" is held (WooCommerce splits it)' );
$emoji = "Red \xF0\x9F\x94\xB4";
check( array() === $P::value_problems( array( 'color' => array( $emoji ) ), true ), '#3: 4-byte value fine on utf8mb4' );
$p = $P::value_problems( array( 'color' => array( $emoji ) ), false );
check( 1 === count( $p ) && 'supplementary' === $p[0]['reason'], '#3: 4-byte value held on utf8mb3 until the Unicode migration' );
check( array( 'color' => 'A & B' ) === $P::canonical_map( array( 'attribute_Color' => 'A &amp; B' ) ), 'canonical map keys = sanitize_title, values canonical' );

// Wiring.
$ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$sv = (string) file_get_contents( $inc . 'class-mobo-core-source-visibility.php' );
$vr = (string) file_get_contents( $inc . 'class-mobo-core-variant-state-repository.php' );
check( false !== strpos( $ps, 'return $candidate > 0 && $this->signature_adoption_allowed( $candidate, $data ) ? $candidate : 0;' ), '#1: signature match goes through the adoption guard' );
check( false !== strpos( $ps, 'Mobo_Core_Variation_Identity_Policy::canonical_map( $stored ) !== Mobo_Core_Variation_Identity_Policy::canonical_map( $incoming )' ), '#1: adoption needs exact canonical values' );
check( false !== strpos( $ps, 'in_array( $owner_guid, $this->current_page_variant_guids, true )' ) && false !== strpos( $ps, 'absint( $this->find_variation_id_by_guid( $owner_guid ) ) !== $candidate' ), '#1: never adopt a sibling owned by a live variant (page or identity row)' );
check( 5 === substr_count( $ps, 'hold_attribute_problems(' ), '#1/#3: held in ProductUpdated and UpdateVariant (+ attribute-guard pre-check and identity-failure routing)' );
$ah = (string) file_get_contents( $inc . 'class-mobo-core-attribute-hold.php' );
check( false !== strpos( $ah, "const REPORT_CODE = 'product_attribute_hold';" ) && false !== strpos( $ps, "'skippedBecause' => 'attribute_hold'" ), '#1/#3: problem report (Mobo_Core_Attribute_Hold) + held page never answers' );
check( 3 === substr_count( $ps, '$this->hold_structure_rebuild( $product_id, $product_guid ); /* mapping audit #2 */' ) && 2 === substr_count( $ps, '$this->release_structure_rebuild( $product_id ); /* mapping audit #2 */' ), '#2: structure change holds variation sales until the rebuild completes' );
check( false !== strpos( $sv, 'self::attribute_hold_blocks( $product )' ) && false !== strpos( $sv, "'_mbcore_attr_structure_hold'" ), '#2: storefront blocks the held variations' );
check( false !== strpos( $ps, 'html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, \'UTF-8\' );' ), '#3: entity values decoded once for parent and variation' );
check( false !== strpos( $ps, "\$rebound_from !== strtolower( \$variant_guid ) && \$this->extract_portal_variant_id( \$data ) <= 0" ) && false !== strpos( $vr, 'SET variant_guid=%s,portal_variant_id=0,updated_at=%s' ), '#4: GUID rebind drops the stale portalVariantId (post meta + Custom row)' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
