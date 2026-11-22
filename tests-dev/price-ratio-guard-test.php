<?php
/**
 * Standalone test (G3): an implausible Source price jump (above x5 / below /5 of
 * the last applied price, or a fleet-shaped jump) keeps the old price; the
 * product is non-purchasable only when the old price would sell below the new
 * cost; the next consistent read or an admin releases the hold.
 *
 * Run: php tests-dev/price-ratio-guard-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
function absint( $v ) { return abs( (int) $v ); }

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
$src = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$body = '';
foreach ( array( 'const PRICE_RATIO_LIMIT', 'const PRICE_CONFIRM_AFTER', 'const PRICE_FLEET_COUNT', 'const PRICE_FLEET_WINDOW' ) as $const ) {
	$s = strpos( $src, $const );
	$body .= substr( $src, $s, strpos( $src, ";\n", $s ) - $s + 1 ) . "\n";
}
foreach ( array( 'price_same', 'price_jump_bucket', 'price_fleet_update', 'price_ratio_decision', 'price_hold_below_cost' ) as $fn ) {
	$s = strpos( $src, 'public static function ' . $fn . '(' );
	$e = strpos( $src, "\n\t}\n", $s );
	$body .= substr( $src, $s, $e - $s ) . "\n\t}\n";
}
eval( 'class T_PS { ' . $body . ' }' );

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$P   = 'T_PS';
$now = 2000000000;

// Ratio guard.
check( 'apply' === $P::price_ratio_decision( 100000, 130000, null, $now ), '+30 % is applied' );
check( 'apply' === $P::price_ratio_decision( 100000, 450000, null, $now ), 'x4.5 is applied (below the limit)' );
check( 'hold' === $P::price_ratio_decision( 100000, 1000000, null, $now ), 'x10 (Rial/Toman slip) is held' );
check( 'hold' === $P::price_ratio_decision( 100000, 10000, null, $now ), '/10 is held' );
check( 'hold' === $P::price_ratio_decision( 100000, 200000, null, $now, true ), 'a fleet-shaped x2 jump is held' );
check( 'apply' === $P::price_ratio_decision( 0, 1000000, null, $now ), 'no applied price yet: nothing to compare' );

// Release.
$hold = array( 'price' => '1000000', 'at' => $now - 30 );
check( 'hold' === $P::price_ratio_decision( 100000, 1000000, $hold, $now ), 'the same read again within 60 s does not confirm' );
$hold['at'] = $now - 120;
check( 'release' === $P::price_ratio_decision( 100000, 1000000, $hold, $now ), 'the next consistent read (>= 60 s later) releases and applies' );
check( 'release' === $P::price_ratio_decision( 100000, 100500, $hold, $now ), 'the Source back at the applied price releases the hold' );
check( 'hold' === $P::price_ratio_decision( 100000, 2000000, $hold, $now ), 'a different implausible price keeps holding' );
check( 'release' === $P::price_ratio_decision( 100000, 130000, $hold, $now ), 'a plausible new price releases and applies' );
check( 'release' === $P::price_ratio_decision( 100000, 1000000, array( 'price' => '1000000', 'at' => $now, 'approved' => '1000000' ), $now ), 'admin approval releases immediately' );

// Below cost.
check( $P::price_hold_below_cost( 130000, 1000000 ), 'held old sell price under the new cost: not purchasable' );
check( ! $P::price_hold_below_cost( 130000, 10000 ), 'a price drop held: keeps selling (not below cost)' );

// Fleet window.
$w = array();
$fleet = false;
for ( $i = 0; $i < 19; $i++ ) {
	list( $w, $fleet ) = $P::price_fleet_update( $w, $P::price_jump_bucket( 100, 200 ), $now );
}
check( ! $fleet, '19 objects x2 in 15 min: not yet fleet-shaped' );
list( $w, $fleet ) = $P::price_fleet_update( $w, $P::price_jump_bucket( 100, 201 ), $now );
check( $fleet, 'the 20th object with the same ratio is fleet-shaped' );
list( $w2, $fleet2 ) = $P::price_fleet_update( $w, $P::price_jump_bucket( 100, 200 ), $now + 1000 );
check( ! $fleet2, 'the window expires after 15 minutes' );
check( '' === $P::price_jump_bucket( 100, 150 ), 'ordinary moves are not counted' );

// Wiring.
$sv = (string) file_get_contents( $inc . 'class-mobo-core-source-visibility.php' );
$mc = (string) file_get_contents( $inc . '../mobo-core.php' );
check( false !== strpos( $src, '$this->price_ratio_hold( $product, $object_id, $raw_price, $raw_compare_price, $pair, $context )' ) && strpos( $src, '$this->price_ratio_hold( $product' ) < strpos( $src, "\$source_changed = \$this->update_product_meta_if_changed( \$product, 'mobo_api_price'" ), 'guard runs before the Source price meta (baseline) moves' );
check( false !== strpos( $src, "const PRICE_HOLD_PROBLEM = 'price_ratio_hold';" ) && false !== strpos( $src, "request_full_snapshot( \$guid, \$parent_id > 0 ? \$parent_id : \$object_id, 'price_ratio_hold' )" ), 'problem price_ratio_hold raised and the next read requested' );
check( false !== strpos( $src, 'if ( $this->price_held_in_apply ) {' ), 'a held price never answers a snapshot request' );
check( false !== strpos( $src, 'return false; /* G3: a held price is decided on the full path (price guard) */' ), 'held objects skip the no-op fast path (so a consistent read reaches the guard)' );
check( false !== strpos( $sv, 'Mobo_Core_Product_Sync::price_hold_blocks(' ), 'below-cost hold is not purchasable' );
check( false !== strpos( $mc, "'mobo_core_approve_price_hold'" ), 'admin approval action registered' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
