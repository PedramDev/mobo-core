<?php
/**
 * Standalone test (G3): an implausible Source price jump (above x5 / below /5 of
 * the last applied price, or a fleet-shaped jump) keeps the old price; the
 * product is non-purchasable only when the old price would sell below the new
 * cost; audit3: only an admin, the Source returning / a plausible price, or a
 * money-contract re-provision releases it (never a re-read of the same price).
 *
 * Run: php tests-dev/price-ratio-guard-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
function absint( $v ) { return abs( (int) $v ); }

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
$src = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$body = '';
foreach ( array( 'const PRICE_RATIO_LIMIT', 'const PRICE_CONFIRM_AFTER', 'const PRICE_FLEET_COUNT', 'const PRICE_FLEET_WINDOW', 'const PRICE_CONTRACT_GRACE' ) as $const ) {
	$s = strpos( $src, $const );
	$body .= substr( $src, $s, strpos( $src, ";\n", $s ) - $s + 1 ) . "\n";
}
foreach ( array( 'price_same', 'price_jump_bucket', 'price_fleet_update', 'price_ratio_decision', 'price_hold_below_cost', 'price_contract_state', 'price_hold_needs_notice' ) as $fn ) {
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
check( 'hold' === $P::price_ratio_decision( 100000, 1000000, $hold, $now ), 'audit3: the same price re-read 2 min later does NOT release (Rial/Toman slip resent)' );
$fleet_hold = array( 'price' => '50000', 'at' => $now - 3600, 'fleet' => true );
check( 'hold' === $P::price_ratio_decision( 100000, 50000, $fleet_hold, $now ), 'audit3: a fleet-shaped hold is not released by any number of re-reads' );
check( 'hold' === $P::price_ratio_decision( 100000, 10000, array( 'price' => '10000', 'at' => $now - 86400 ), $now ), 'audit3: a /10 hold is still held a day later' );
check( 'release' === $P::price_ratio_decision( 100000, 10000, array( 'price' => '10000', 'at' => $now ), $now, false, true ), 'audit3: a money-contract re-provision releases it' );
check( 'apply' === $P::price_ratio_decision( 100000, 10000, null, $now, true, true ), 'audit3: within the re-provision window a unit shift applies' );
list( $st, $recent ) = $P::price_contract_state( null, 3, $now );
check( ! $recent && 3 === $st['version'], 'audit3: first sight of the contract is not a change' );
list( $st, $recent ) = $P::price_contract_state( $st, 4, $now );
check( $recent && $now === $st['changedAt'], 'audit3: a new contract version is a re-provision' );
list( , $recent ) = $P::price_contract_state( $st, 4, $now + 2 * 86400 );
check( ! $recent, 'audit3: the re-provision window ends after 24 h' );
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
check( false === strpos( $src, 'price_held_in_apply' ), 'audit4: a held price no longer keeps the snapshot request open (the hold is tracked on its own)' );

// Audit4: a held product read 20 times -> 1 snapshot request and 1 problem record.
$hold = null; $notices = 0;
for ( $read = 0; $read < 20; $read++ ) {
	if ( 'hold' !== $P::price_ratio_decision( 100000, 10000, $hold, $now + $read * 1800 ) ) { break; }
	if ( $P::price_hold_needs_notice( $hold, 10000, false ) ) { $notices++; }
	$hold = array( 'price' => '10000', 'at' => is_array( $hold ) ? $hold['at'] : $now, 'block' => false, 'kept' => 0 );
}
check( 20 === $read && 1 === $notices, 'audit4: 20 re-reads of a held price -> 1 snapshot request + 1 problem (' . $notices . ')' );
check( $P::price_hold_needs_notice( array( 'price' => '10000', 'block' => false ), 20000, false ), 'audit4: a NEW different held price is evaluated and notified again' );
check( ! $P::price_hold_needs_notice( array( 'price' => '10000', 'block' => false, 'kept' => 123 ), 10000, true ), 'audit4: a kept hold with the same price stays quiet (no snapshot, no report)' );
check( $P::price_hold_needs_notice( array( 'price' => '10000', 'block' => false ), 10000, true ), 'audit4: a hold that newly blocks sales is reported once' );
check( false !== strpos( $src, "if ( ! self::price_hold_needs_notice( \$hold, \$incoming, \$block ) ) {" ), 'audit4: snapshot request + problem record only on a notice' );
check( false !== strpos( $src, "Mobo_Core_Problem_Report::resolve( self::PRICE_HOLD_PROBLEM, (string) \$object_id );\n\t\t}\n\t\treturn true;\n\t}\n\n\t/**\n\t * Audit3 #1 admin: open price holds" ), 'audit4: keep resolves the problem' );
check( false !== strpos( $src, 'return false; /* G3: a held price is decided on the full path (price guard) */' ), 'held objects skip the no-op fast path (so a consistent read reaches the guard)' );
check( false !== strpos( $sv, 'Mobo_Core_Product_Sync::price_hold_blocks(' ), 'below-cost hold is not purchasable' );
check( false !== strpos( $mc, "'mobo_core_approve_price_hold'" ), 'admin approval action registered' );
$ad = (string) file_get_contents( $inc . 'class-mobo-core-revision-recovery-admin.php' );
check( false !== strpos( $ad, "add_action( 'admin_post_mobo_core_price_holds'" ) && false !== strpos( $ad, 'self::render_price_holds();' ) && false !== strpos( $ad, "name=\"fleet_action\" value=\"approve\"" ), 'audit3: admin screen lists holds with per-product and fleet-wide approve / keep' );
check( false !== strpos( $src, 'public static function keep_price_hold( $object_id )' ) && false !== strpos( $src, 'public static function price_holds( $limit = 500 )' ), 'audit3: keep + list API' );
$rr = (string) file_get_contents( $inc . 'class-mobo-core-revision-recovery.php' );
check( false !== strpos( $rr, 'array_key_exists( $option, $alloptions )' ), 'audit3 #2: alloptions dropped only for a still-autoloaded option' );
check( false !== strpos( $src, "if ( '' === \$retirement_held ) {\n\t\t\t\t\t/* Audit3 #3" ), 'audit3 #3: rebuild sale block kept while retirement is held' );

// Audit3: problem titles are cut without splitting a UTF-8 character (a byte
// cut made the strict INSERT fail and the problem was silently never recorded).
$prs = (string) file_get_contents( $inc . 'class-mobo-core-problem-report.php' );
$cs  = strpos( $prs, 'public static function cut(' );
eval( 'class T_PR { ' . substr( $prs, $cs, strpos( $prs, "\n\t}\n", $cs ) - $cs ) . "\n\t}\n}" );
$long = str_repeat( 'جهش غیرعادی قیمت منبع؛ ', 20 );
$cut  = T_PR::cut( $long, 190 );
check( strlen( $cut ) <= 190 && strlen( $cut ) >= 180 && 1 === preg_match( '//u', $cut ), 'audit3: problem title cut stays valid UTF-8 within 190 bytes' );
check( false !== strpos( $prs, "self::cut( sanitize_text_field( (string) ( \$args['title'] ?? \$code ) ), 190 )" ), 'audit3: build_row uses the safe cut' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
