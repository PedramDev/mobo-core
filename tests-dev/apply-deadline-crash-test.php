<?php
/**
 * Standalone test (G9): a variant page pauses before the request deadline and
 * resumes at its next variation without spending an attempt; a killed page
 * resumes from its durable checkpoint and a variation that killed the request
 * twice is skipped (no endless crash loop); a pull starts only with enough
 * request time; a product whose crash marker is older than N minutes is not sold.
 *
 * Run: php tests-dev/apply-deadline-crash-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['t_meta']   = array();
$GLOBALS['t_parent'] = array();
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function get_post_meta( $id, $k, $single = false ) { return isset( $GLOBALS['t_meta'][ $id ][ $k ] ) ? $GLOBALS['t_meta'][ $id ][ $k ] : ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['t_meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['t_meta'][ $id ][ $k ] ); return true; }
function wp_get_post_parent_id( $id ) { return isset( $GLOBALS['t_parent'][ $id ] ) ? $GLOBALS['t_parent'][ $id ] : 0; }

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-delta-inflight.php';

/** Evaluate one pure static method of a large class file into a stub class. */
function t_extract( $file, $signature, $class ) {
	$src   = (string) file_get_contents( $file );
	$start = strpos( $src, $signature );
	$end   = strpos( $src, "\n\t}\n", $start );
	eval( 'class ' . $class . ' { ' . substr( $src, $start, $end - $start ) . "\n\t}\n}" );
}
t_extract( $inc . 'class-mobo-core-product-sync.php', 'public static function variant_resume_plan', 'T_PS' );
t_extract( $inc . 'class-mobo-core-webhook-queue.php', 'public static function pull_may_start', 'T_WQ' );

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}

// Resume plan.
$p = T_PS::variant_resume_plan( '', 'K1', 0, false );
check( 0 === $p['offset'] && -1 === $p['poison'] && 5 === $p['interval'], 'fresh page starts at 0, checkpoint every 5 variations' );
$p = T_PS::variant_resume_plan( '', 'K1', 37, false );
check( 37 === $p['offset'], 'a page paused for time resumes at its queued offset' );
$p = T_PS::variant_resume_plan( json_encode( array( 'k' => 'K1', 'o' => 40, 'n' => 0 ) ), 'K1', 0, true );
check( 40 === $p['offset'] && 1 === $p['restarts'] && 1 === $p['interval'] && -1 === $p['poison'], 'killed page resumes from its checkpoint and pinpoints (checkpoint every variation)' );
$p = T_PS::variant_resume_plan( json_encode( array( 'k' => 'K1', 'o' => 42, 'n' => 1 ) ), 'K1', 0, true );
check( 42 === $p['poison'] && 42 === $p['offset'], 'second kill at the same variation: that variation is skipped' );
$p = T_PS::variant_resume_plan( json_encode( array( 'k' => 'K1', 'o' => 42, 'n' => 1 ) ), 'K1', 0, false );
check( 42 === $p['offset'] && -1 === $p['poison'] && 0 === $p['restarts'], 'a normal return (not a kill) never skips a variation' );
$p = T_PS::variant_resume_plan( json_encode( array( 'k' => 'OTHER', 'o' => 42, 'n' => 5 ) ), 'K1', 0, true );
check( 0 === $p['offset'] && -1 === $p['poison'], 'checkpoint of another page (or another snapshot) is ignored' );
$p = T_PS::variant_resume_plan( '{bad', 'K1', 0, true );
check( 0 === $p['offset'], 'malformed checkpoint is ignored' );

// Crash-loop bound: 3 reclaims are enough to get past one poison variation.
$cp     = '';
$reclaims = 0;
$poison = 7; // the variation that kills PHP
$offset_done = -1;
for ( $claim = 1; $claim <= 4; $claim++ ) {
	$killed = $claim > 1;
	$plan   = T_PS::variant_resume_plan( $cp, 'K1', 0, $killed );
	if ( $plan['offset'] > 0 || $plan['restarts'] > 0 ) {
		$cp = json_encode( array( 'k' => 'K1', 'o' => $plan['offset'], 'n' => $plan['restarts'] ) );
	}
	$processed = 0;
	$died      = false;
	for ( $i = $plan['offset']; $i < 20; $i++ ) {
		if ( $i === $plan['poison'] ) { continue; }
		if ( $processed > 0 && 0 === $processed % $plan['interval'] ) {
			$cp = json_encode( array( 'k' => 'K1', 'o' => $i, 'n' => 0 ) );
		}
		$processed++;
		if ( $i === $poison ) { $died = true; break; }
	}
	if ( ! $died ) { $offset_done = $claim; break; }
	$reclaims++;
}
check( 4 === $offset_done && 3 === $reclaims, 'one oversized/poison variation: page completes on the 4th claim (3 reclaims, the store limit)' );

// Pull start.
check( ! T_WQ::pull_may_start( 5.0, 8 ), 'no pull with 5 s of request time left' );
check( T_WQ::pull_may_start( 12.0, 8 ), 'pull with 12 s left' );

// Stuck marker / sales block.
$D   = 'Mobo_Core_Delta_Inflight';
$now = 2000000000;
check( $D::value_is_stuck( ( $now - 700 ) . '|G|0', '', $now, 600 ), 'apply marker older than 10 min is stuck' );
check( ! $D::value_is_stuck( ( $now - 100 ) . '|G|0', '', $now, 600 ), 'a live apply (fresh heartbeat) is not stuck' );
check( $D::value_is_stuck( '', '5|' . ( $now - 900 ) . '|G', $now, 600 ), 'a leftover delta marker older than 10 min is stuck too' );
check( ! $D::value_is_stuck( '', '', $now, 600 ), 'no marker: not stuck' );
check( null === $D::parse_apply( 'garbage' ) && true === $D::parse_apply( '123|G|1' )['requested'], 'heartbeat parse' );
$GLOBALS['t_meta'][10][ $D::APPLY_KEY ] = ( time() - 3600 ) . '|G|1';
$GLOBALS['t_parent'][11] = 10;
check( $D::is_stuck( 11 ), 'a variation of a stuck parent is not sold' );
$D::apply_clear( 10 );
check( ! $D::is_stuck( 11 ), 'a completed apply releases it' );
$D::apply_touch( 10, 'G' );
check( ! $D::is_stuck( 10 ), 'a fresh heartbeat does not block' );
check( 600 === $D::stuck_after_seconds(), 'default threshold 10 minutes' );

// Wiring (source contracts).
$ps = (string) file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$wq = (string) file_get_contents( $inc . 'class-mobo-core-webhook-queue.php' );
$sv = (string) file_get_contents( $inc . 'class-mobo-core-source-visibility.php' );
$cv = (string) file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' );
check( false !== strpos( $ps, "'variantResumeOffset' => \$variant_index," ) && false !== strpos( $ps, "'deleteFile'          => false," ), 'deadline pause returns progress (deleteFile false = no attempt spent)' );
check( false !== strpos( $ps, 'if ( $queue_context && $processed_run > 0 ) {' ), 'at least one variation per run (no zero-progress loop)' );
check( false !== strpos( $wq, "\$payload['_moboVariantOffset'] = absint( \$result['data']['variantResumeOffset'] );" ), 'queue keeps the resume offset in the stored payload' );
check( false !== strpos( $wq, 'self::pull_may_start( $request_left,' ), 'pull starts only with enough request time' );
check( 2 === substr_count( $ps, '$inflight_id = $this->apply_inflight_begin( $product_guid );' ) && 2 === substr_count( $ps, '$this->apply_inflight_end( $inflight_id );' ), 'heartbeat around both full apply paths (cleared in finally; a kill leaves it)' );
check( false !== strpos( $ps, "Mobo_Core_Delta_Inflight::stale_applies( time() )" ), 'sweep reports killed applies (incomplete + snapshot request + problem report)' );
check( false !== strpos( $sv, 'self::apply_stuck( $product )' ), 'storefront: stuck product not purchasable' );
check( false !== strpos( $cv, '$this->is_apply_stuck( $parent_id, $variation_id )' ), 'checkout: stuck product refused' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
