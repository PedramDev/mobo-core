<?php
/**
 * Standalone test (fix-attr-guard-1122): variant attribute guard.
 *  - Persian attribute names that collide (ZWNJ vs space, Arabic vs Persian yeh/kaf,
 *    spacing, WooCommerce-key collision) are held, never merged;
 *  - a name that sanitizes to empty is held and never built as a nameless attribute;
 *  - duplicate selections are held (they used to fail identity verification x5);
 *  - identity failures caused by attribute problems go straight to the hold;
 *  - a clean event releases the hold (by origin) and requests a full snapshot.
 *  (Release mechanics: redesigned in fix-attr-hold-redesign-1122, see attribute-hold-model-test.php
 *   and the integration suite tests-dev/integration/attribute-hold-flow.php.)
 *
 * All Persian inputs are in this UTF-8 source file (never shell arguments).
 * Run: php tests-dev/attribute-guard-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
/* Same WordPress-faithful sanitize_title as attribute-mapping-test.php: ZWNJ/ZWJ dropped, punctuation dropped. */
function sanitize_title( $v ) {
	$v = str_replace( array( "\xE2\x80\x8C", "\xE2\x80\x8D" ), '', (string) $v );
	$v = str_replace( "\xC3\x97", 'x', $v );
	$v = mb_strtolower( $v, 'UTF-8' );
	$v = preg_replace( '/[^\p{L}\p{N}\s_-]+/u', '', $v );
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
function reasons( $problems ) {
	return array_values( array_unique( array_map( static function ( $p ) { return $p['reason']; }, $problems ) ) );
}

$zwnj        = "\xE2\x80\x8C";
$color_zwnj  = 'رنگ' . $zwnj . 'بندی';      // رنگ‌بندی
$color_space = 'رنگ بندی';
$color_join  = 'رنگبندی';
$size_fa     = 'سایز';                       // Persian yeh U+06CC
$size_ar     = "ساي" . 'ز';                  // Arabic yeh U+064A
$quality_fa  = 'کیفیت';                      // Persian keheh U+06A9
$quality_ar  = "\xD9\x83" . 'یفیت';          // Arabic kaf U+0643
$fabric_1    = 'جنس پارچه';
$fabric_2    = 'جنس  پارچه';                 // double space

echo "Persian name collisions (finding 4)\n";
check( array() === $P::name_problems( array( $color_zwnj, $color_join ) ), 'ZWNJ vs joined across variants: same WooCommerce key = same attribute (not held)' );
check( 'name_collision' === ( $P::name_problems( array( $color_zwnj, $color_join ), true )[0]['reason'] ?? '' ), 'ZWNJ vs joined as two product attribute rows: WooCommerce would merge them -> held' );
check( 'name_collision' === ( $P::name_problems( array( $color_zwnj, $color_space ) )[0]['reason'] ?? '' ), 'ZWNJ vs space: same spelling -> held' );
check( 'name_collision' === ( $P::name_problems( array( $size_fa, $size_ar ) )[0]['reason'] ?? '' ), 'Arabic vs Persian yeh -> held' );
check( 'name_collision' === ( $P::name_problems( array( $quality_fa, $quality_ar ) )[0]['reason'] ?? '' ), 'Arabic vs Persian kaf -> held' );
check( 'name_collision' === ( $P::name_problems( array( $fabric_1, $fabric_2 ), true )[0]['reason'] ?? '' ), 'spacing-only difference in two product attribute rows -> held' );
check( array() === $P::name_problems( array( $fabric_1, $fabric_2 ) ), 'the same name repeated across variants is fine' );
check( array() === $P::name_problems( array( 'رنگ', $size_fa, $quality_fa, 'Color' ) ), 'distinct names: no problem' );
check( $P::name_fold_key( $size_ar ) === $P::name_fold_key( $size_fa ) && $P::name_fold_key( $color_zwnj ) === $P::name_fold_key( $color_space ), 'fold key equates the spellings' );
check( $P::name_fold_key( 'سایز۲' ) === $P::name_fold_key( 'سایز2' ), 'Persian digits fold to Latin' );

echo "Nameless attributes (finding 2)\n";
check( array( 'empty_name' ) === reasons( $P::name_problems( array( '!!!' ) ) ), 'a name that sanitizes to empty -> held' );
check( array( 'empty_name' ) === reasons( $P::name_problems( array( '؟؟' ) ) ), 'Persian punctuation-only name -> held' );
check( array( 'empty_name' ) === reasons( $P::name_problems( array( 'رنگ', '***' ) ) ), 'reported next to a valid name' );

echo "Duplicate selections (finding 1)\n";
$dup = $P::duplicate_selection_problems( array( 'v1' => array( 'color' => 'red', 'size' => 'm' ), 'v2' => array( 'size' => 'm', 'color' => 'red' ), 'v3' => array( 'color' => 'blue', 'size' => 'm' ) ) );
check( 1 === count( $dup ) && 'duplicate_selection' === $dup[0]['reason'] && array( 'v1', 'v2' ) === $dup[0]['values'], 'two variants with the same selection -> held' );
check( array() === $P::duplicate_selection_problems( array( 'v1' => array( 'c' => 'a' ), 'v2' => array( 'c' => 'b' ) ) ), 'distinct selections are fine' );

echo "Product Sync wiring\n";
$ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$ah   = (string) file_get_contents( $inc . 'class-mobo-core-attribute-hold.php' );
$pre  = strpos( $ps, '$page_problems     = $this->variant_page_attribute_problems( $desired_attributes, $variants );' );
$topo = strpos( $ps, '$structure_changed = $this->product_attribute_structure_changed( $product, $desired_attributes );' );
check( false !== $pre && false !== $topo && $pre < $topo, 'page pre-check runs before any parent attribute/topology mutation (no nameless merge)' );
check( 2 === substr_count( $ps, 'Mobo_Core_Attribute_Hold::generation_completed( $product_id, array(' ) && 2 === substr_count( $ps, 'Mobo_Core_Attribute_Hold::maybe_release( $product_id, $product_guid );' ), 'a variants hold is released only by a complete authoritative generation (variable finalize or simple snapshot): pending at finalize, released after the completion writes' );
check( false !== strpos( $ps, 'Mobo_Core_Attribute_Hold::product_clean( $product_id, $product_guid );' ) && false !== strpos( $ps, 'Mobo_Core_Attribute_Hold::product_clean( $product_id, $product_guid, false );' ), 'a clean ProductUpdated (and Manual Sync/Repair parent) releases a product hold' );
check( false !== strpos( $ah, "Mobo_Core_Revision_Recovery::request_full_snapshot( (string) \$product_guid, absint( \$product_id ), 'attribute_hold_released' );" ), 'a product-origin release requests a full snapshot so the variants reconcile' );
check( false !== strpos( $ah, "\$hold['origins'][ \$origin ] = array( 'reasons' =>" ) && false !== strpos( $ah, "unset( \$hold['origins']['product'] );" ), 'origins are kept side by side; a release removes only its own origin' );
check( false !== strpos( $ps, '} catch ( RuntimeException $variation_error ) {' ) && false !== strpos( $ps, '$identity_problems = $this->identity_failure_attribute_problems( $product_id, $variant_data, $desired_attributes, $variants, $topology_authoritative );' ) && false !== strpos( $ps, 'throw $variation_error;' ), 'identity failures from attribute problems go to the hold; others rethrow (normal retry)' );
check( 2 === substr_count( $ps, "if ( '' === \$name || '' === sanitize_title( \$name ) ) {" ), 'both attribute builders refuse a nameless attribute' );
check( false !== strpos( $ps, "Mobo_Core_Variation_Identity_Policy::name_problems( \$names, true )" ) && false !== strpos( $ps, "Mobo_Core_Variation_Identity_Policy::duplicate_selection_problems( \$selections )" ), 'product rows and variant pages check names and duplicate selections' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
