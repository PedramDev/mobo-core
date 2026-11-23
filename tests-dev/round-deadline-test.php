<?php
/**
 * fix-round-deadline-1122: image units inside a runner slice.
 *
 * Live finding (casemobilee, kick-only, 30 s / 256 MB): one kick took 27.1 s
 * on an 8 s runner budget. The image stage passed only a COUNT to
 * Image_Sync::process_queue() (up to 10 units), each unit cost ~3.1 s there
 * (img_guid attachment lookup on a 2M-row postmeta) and the download timeout
 * was up to 20 s, with no deadline check between units: N x 3 s or one slow
 * image host could push a request past 30 s.
 *
 * Now: units start only when they fit (learned per-unit estimate), the claimed
 * rest is released and stays due, and the download never waits past the slice.
 * Uses the real Image_Queue SQL (SQLite) and the real Image_Sync helpers.
 *
 * Run: php tests-dev/round-deadline-test.php   (PHP 7.4 and 8.x)
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
require __DIR__ . '/sqlite-wpdb-stub.php';

$GLOBALS['t_options'] = array();
$GLOBALS['t_now']     = time();
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
function esc_url_raw( $v ) { return trim( (string) $v ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function current_time( $type, $gmt = 0 ) { return gmdate( 'Y-m-d H:i:s', $GLOBALS['t_now'] ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function apply_filters( $hook, $value ) { return $value; }
function delete_option( $k ) { unset( $GLOBALS['t_options'][ $k ] ); return true; }
function add_filter() { return true; }
function add_action() { return true; }
final class Mobo_Core_Settings {
	public static function get( $k, $d = null ) { return get_option( $k, $d ); }
	public static function update( $k, $v, $a = false ) { return update_option( $k, $v, $a ); }
	public static function get_int( $k, $d, $min = 0, $max = PHP_INT_MAX ) { return (int) $d; }
	public static function enabled( $k, $d = '0' ) { return '1' === (string) get_option( $k, $d ); }
}
final class Mobo_Core_Connection_Context { public static function get_effective_connection_id() { return 1; } }
final class Mobo_Core_Environment { public static function on_shutdown( $cb ) { return true; } }

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-image-queue.php';
require $inc . 'class-mobo-core-image-sync.php';

$failures = 0; $checks = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $cond ) { $failures++; }
}
$S = 'Mobo_Core_Image_Sync';

echo "\n[1] units start only when they fit (a download needs at least 8 s)\n";
check( 0 === $S::units_that_fit( 4.0, 3.1, 10 ), 'kick tail (4 s left): no unit starts' );
check( 0 === $S::units_that_fit( 6.6, 3.1, 10 ), 'kick slice (6.6 s left): no unit (its download would get < 8 s and burn a retry)' );
check( 1 === $S::units_that_fit( 11.0, 3.1, 10 ), '11 s left: one unit (1 s lookup + 8 s download window + margins)' );
check( 2 === $S::units_that_fit( 25.0, 3.1, 10 ), 'real-cron slice (25 s): 2 units (each reserves a full 8 s download window), not the configured 10' );
check( 1 === $S::units_that_fit( 25.0, 3.1, 1 ), 'never more than requested' );
$old_total = 10 * 3.1;
$new_units = $S::units_that_fit( 25.0, 3.1, 10 );
check( $old_total > 30 && $new_units * 9.0 + 1.0 <= 25.0, 'old: 10 x 3.1 s = 31 s in one request; new: the units and their download windows fit inside the slice' );

echo "\n[2] downloads never wait past the slice\n";
check( 20 === $S::capped_timeout( 20, null ), 'no slice deadline (admin/webhook path): unchanged' );
check( 4 === $S::capped_timeout( 20, 6.4 ), '20 s wanted, 6.4 s left -> 4 s (2 s margin)' );
check( 15 === $S::capped_timeout( 15, 40.0 ), 'plenty of time -> unchanged' );
check( 1 === $S::capped_timeout( 20, 1.5 ), 'never below 1 s' );

echo "\n[3] learned per-unit estimate\n";
check( 3.0 === $S::item_estimate(), 'default 3 s' );
check( 3.05 === $S::next_item_estimate( 3.0, 3.1 ), 'EWMA follows the observed cost' );
check( $S::ITEM_ESTIMATE_MAX === $S::next_item_estimate( 25.0, 999 ), 'bounded above' );
check( $S::ITEM_ESTIMATE_MIN === $S::next_item_estimate( 0.5, 0 ), 'bounded below' );
update_option( $S::ITEM_ESTIMATE_OPTION, 9.0 );
check( 2 === $S::units_that_fit( 25.0, $S::item_estimate(), 10 ), 'a slow host (9 s/unit) gets fewer units per slice' );
update_option( $S::ITEM_ESTIMATE_OPTION, 3.0 );

echo "\n[4] slice deadline for every image unit (import, late import, refresh)\n";
check( true === $S::pass_unit_fits(), 'no runner slice: always allowed' );
$S::set_pass_deadline( microtime( true ) + 3.0 );
check( false === $S::pass_unit_fits(), '3 s left in the slice: the next unit does not start' );
$S::set_pass_deadline( microtime( true ) + 20.0 );
check( true === $S::pass_unit_fits(), '20 s left: it starts' );
$S::set_pass_deadline( 0 );
check( true === $S::pass_unit_fits(), 'cleared after the slice' );

echo "\n[5] a budget stop releases the claimed rest (real queue SQL)\n";
$wpdb = new Sqlite_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$wpdb->pdo->exec( "CREATE TABLE wp_mobo_image_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL DEFAULT 0, queue_key TEXT, product_id INTEGER, product_guid TEXT DEFAULT '', image_guid TEXT DEFAULT '', source_url TEXT, position_index INTEGER DEFAULT 0, attachment_id INTEGER DEFAULT 0, status TEXT DEFAULT 'pending', try_count INTEGER DEFAULT 0, next_retry_at TEXT NULL, locked_until TEXT NULL, last_error TEXT NULL, created_at TEXT, updated_at TEXT)" );
$qr = new ReflectionProperty( 'Mobo_Core_Image_Queue', 'table_exists_cache' ); $qr->setAccessible( true ); $qr->setValue( null, null );
for ( $n = 1; $n <= 5; $n++ ) {
	$ts = gmdate( 'Y-m-d H:i:s', $GLOBALS['t_now'] - 100 + $n );
	$wpdb->pdo->exec( "INSERT INTO wp_posts (ID, post_type) VALUES (" . ( 700 + $n ) . ", 'product')" );
	$wpdb->pdo->exec( "INSERT INTO wp_mobo_image_queue (connection_id, queue_key, product_id, image_guid, source_url, status, created_at, updated_at) VALUES (1, 'k$n', " . ( 700 + $n ) . ", 'g$n', 'https://img.test/g$n.webp', 'pending', '$ts', '$ts')" );
}
$queue = new Mobo_Core_Image_Queue();
$rows  = $queue->claim_due_images( 3, 300 );
check( 3 === count( $rows ), 'three rows claimed' );
/* One unit done, then the next one does not fit: the loop breaks and finally releases the claim. */
$wpdb->pdo->exec( "UPDATE wp_mobo_image_queue SET status = 'done', locked_until = NULL WHERE id = " . (int) $rows[0]['id'] );
$released = $queue->release_claimed_images( array_map( static function ( $r ) { return (int) $r['id']; }, $rows ), $rows[0]['_mobo_claim_token'] );
$pending  = (int) $wpdb->pdo->query( "SELECT COUNT(*) FROM wp_mobo_image_queue WHERE status = 'pending' AND locked_until IS NULL" )->fetchColumn();
check( 2 === $released && 4 === $pending, 'the two unstarted rows are released (no 300 s lease wait); the done row stays done' );

echo "\n[6] wiring\n";
$src  = (string) file_get_contents( $inc . 'class-mobo-core-image-sync.php' );
$cron = (string) file_get_contents( $inc . 'class-mobo-core-cron-runner.php' );
$ref  = (string) file_get_contents( $inc . 'class-mobo-core-image-refresh-service.php' );
check( false !== strpos( $cron, '$image_sync->process_queue( $image_limit, $deadline )' ) && false !== strpos( $cron, '$image_sync->process_queue( $late_image_limit, $deadline )' ), 'both cron image stages pass the slice deadline' );
check( false !== strpos( $cron, 'Mobo_Core_Image_Sync::set_pass_deadline( $deadline, max( 0.0, $deadline - $started_at ) );' ) && false !== strpos( $cron, 'Mobo_Core_Image_Sync::set_pass_deadline( 0.0 );' ) && false !== strpos( $cron, 'return $this->run_locked_slice( $source, $lock_token, $config );' ), 'the runner sets the slice deadline for all image work and clears it in finally' );
check( false !== strpos( $src, "if ( \$this->deadline > 0 && 0 === self::units_that_fit( (float) \$this->remaining_seconds(), self::gate_estimate( self::item_estimate(), \$this->slice ), 1 ) ) {" ) && false !== strpos( $src, "\$limit = min( \$limit, \$fit );" ), 'Image_Sync checks the budget before claiming and before every unit' );
check( false !== strpos( $src, "\$args['timeout']   = self::capped_timeout( \$args['timeout'], \$remaining );" ) && false !== strpos( $src, "'timeout'            => self::capped_timeout( 15, \$this->remaining_seconds() )," ), 'both download paths cap their HTTP timeout to the slice' );
check( false !== strpos( $ref, '! Mobo_Core_Image_Sync::pass_unit_fits()' ), 'the image refresh queue checks the slice before every row' );

echo "\n[7] the learned estimate can never freeze image work\n";
check( 10.0 === $S::ITEM_ESTIMATE_MAX, 'estimate capped at 10 s' );
update_option( $S::ITEM_ESTIMATE_OPTION, 25.0 );
check( 10.0 === $S::item_estimate(), 'a stored legacy 25 s estimate reads as 10 s' );
check( 4.0 === $S::gate_estimate( 10.0, 8.0 ) && 3.1 === $S::gate_estimate( 3.1, 24.0 ) && 10.0 === $S::gate_estimate( 10.0, 24.0 ) && 12.0 === $S::gate_estimate( 12.0, 0 ), 'gate = min(estimate, max(4 s, half the slice))' );
check( 0 === $S::units_that_fit( 11.0, 25.0, 1 ), 'old: a 25 s estimate never starts a unit (and never updates)' );
check( 1 === $S::units_that_fit( 11.0, $S::gate_estimate( $S::item_estimate(), 12.0 ), 1 ), 'now: one unit starts in a 12 s slice with 11 s left' );
update_option( $S::ITEM_ESTIMATE_OPTION, 4.0 );
check( 3.2 === $S::decay_item_estimate() && 3.2 === $S::item_estimate(), 'decay is x0.8, persisted' );
update_option( $S::ITEM_ESTIMATE_OPTION, 0.55 );
check( $S::ITEM_ESTIMATE_MIN === $S::decay_item_estimate(), 'decay never below the minimum' );
update_option( $S::ITEM_ESTIMATE_OPTION, 10.0 );
$S::set_pass_deadline( microtime( true ) + 12.0, 14.0 );
check( true === $S::pass_unit_fits(), 'refresh queue gate: a 10 s estimate in a 14 s slice with 12 s left starts one row' );
$S::set_pass_deadline( 0 );

echo "\n[8] final review: decay only when the estimate blocks, at most once per slice\n";
/* decay2 #3: decay only when the floor would admit a unit and the estimate refuses it
 * (a fast lookup host: floor 9 s, estimate 10 s). */
update_option( $S::LOOKUP_ESTIMATE_OPTION, 0.01 );
check( false === $S::estimate_blocks( 6.0, 24.0, 10.0 ), 'refused late in the slice (6 s left): the floor blocks, not the estimate -> no decay' );
check( true === $S::estimate_blocks( 10.5, 24.0, 10.0 ), 'floor admits (9 s) but the 10 s estimate refuses -> decay' );
check( false === $S::estimate_blocks( 20.0, 24.0, 10.0 ), 'it fits -> no decay' );
update_option( $S::ITEM_ESTIMATE_OPTION, 10.0 );
$S::set_pass_deadline( microtime( true ) + 20.0, 24.0 );
$d1 = $S::maybe_decay_item_estimate( 10.5, 24.0 );
$d2 = $S::maybe_decay_item_estimate( 10.5, 24.0 );
check( true === $d1 && false === $d2 && 8.0 === $S::item_estimate(), 'at most one decay per slice' );
$S::set_pass_deadline( microtime( true ) + 20.0, 24.0 );
check( false === $S::maybe_decay_item_estimate( 10.5, 24.0 ), 'a new slice: the decayed 8 s estimate no longer blocks -> no further decay' );
update_option( $S::ITEM_ESTIMATE_OPTION, 10.0 );
$S::set_pass_deadline( microtime( true ) + 20.0, 24.0 );
check( true === $S::maybe_decay_item_estimate( 10.5, 24.0 ), 'a new slice where the estimate blocks again may decay again' );
$S::set_pass_deadline( 0 );
update_option( $S::LOOKUP_ESTIMATE_OPTION, 1.0 );
/* Model: real unit time 10 s, 24 s slices; the image stage is reached with varying time left
 * (image stages run late). Compare the old rule (decay on every refused pass) with the new one. */
$arrivals = array( 20, 6, 14, 3, 24, 9, 18, 5, 22, 7, 16, 4, 24, 11, 19, 2, 21, 8, 13, 6 );
$run = static function ( $new_rule ) use ( $S, $arrivals ) {
	update_option( $S::ITEM_ESTIMATE_OPTION, 10.0 );
	$min_after = 99.0; $started = 0; $low_start = 0;
	foreach ( $arrivals as $rem ) {
		$rem = (float) $rem;
		$S::set_pass_deadline( microtime( true ) + 100, 24.0 ); /* resets the once-per-slice flag */
		$any = false;
		while ( $S::units_that_fit( $rem, $S::gate_estimate( $S::item_estimate(), 24.0 ), 1 ) > 0 ) {
			if ( $S::capped_timeout( 15, $rem ) < $S::MIN_DOWNLOAD_SECONDS ) { $low_start++; }
			$rem -= 10.0; $started++; $any = true;
			$min_after = min( $min_after, $rem );
			update_option( $S::ITEM_ESTIMATE_OPTION, $S::next_item_estimate( $S::item_estimate(), 10.0 ) );
		}
		if ( ! $any ) {
			if ( $new_rule ) { $S::maybe_decay_item_estimate( $rem, 24.0 ); } else { $S::decay_item_estimate(); }
		}
	}
	$S::set_pass_deadline( 0 );
	return array( 'est' => $S::item_estimate(), 'min_after' => $min_after, 'started' => $started, 'low' => $low_start );
};
$old = $run( false );
$new = $run( true );
check( $new['est'] >= 9.0, 'new rule: the estimate stays near the real unit time across 20 slices (' . $new['est'] . ' s)' );
check( $old['est'] < $new['est'], '  (the old rule drifted lower: ' . $old['est'] . ' s)' );
check( 0 === $new['low'] && $new['min_after'] >= 0.0, 'no unit starts with a download timeout below 8 s, and none overruns the slice (min left after a unit: ' . $new['min_after'] . ' s)' );
check( $new['started'] > 0, '  units still run whenever there is room (' . $new['started'] . ' units)' );
check( 7 === $S::capped_timeout( 15, 9.5 ) && 8 === $S::capped_timeout( 15, 10.5 ), 'download floor arithmetic: 9.5 s left -> 7 s (deferred), 10.5 s left -> 8 s (sent)' );
update_option( $S::ITEM_ESTIMATE_OPTION, 3.0 );

echo "\n[9] wiring\n";
$src = (string) file_get_contents( $inc . 'class-mobo-core-image-sync.php' );
$ref = (string) file_get_contents( $inc . 'class-mobo-core-image-refresh-service.php' );
$cron = (string) file_get_contents( $inc . 'class-mobo-core-cron-runner.php' );
check( 0 === substr_count( $src, '					self::decay_item_estimate();' ) && 3 === substr_count( $src, 'self::maybe_decay_item_estimate( ' ) && false !== strpos( $ref, 'Mobo_Core_Image_Sync::maybe_decay_for_pass();' ), 'every no-start path uses the conditional, once-per-slice decay' );
$pre = substr( $src, strpos( $src, 'if ( $fit <= 0 ) {' ), 400 );
check( false !== strpos( $pre, '$queue->has_due()' ) && strpos( $pre, '$queue->has_due()' ) < strpos( $pre, 'maybe_decay_item_estimate' ), 'pre-claim: decays only after confirming rows are due' );
check( false !== strpos( $src, 'self::$decayed_in_slice = false; /* a new slice (or none) */' ), 'the once-per-slice flag resets with every slice' );
check( false !== strpos( $src, 'if ( null !== $slice_left && self::capped_timeout( 15, $slice_left ) < self::download_floor() ) {' ) && false !== strpos( $src, '$this->rate_deferred_until = time() + 1;' ), 'a download that would get < 8 s is deferred without consuming a retry (attempt given back)' );
$unit = strpos( $src, '/* Review (decay2) #4: a real unit starts only here' );
check( false !== $unit && $unit > strpos( $src, '! $queue->begin_attempt_if_current( $id, $try_count, $product_id, $image_guid, $url, $claim_token ) ) {' ) && false !== strpos( $src, '$unit_seconds / $units_started' ), 'units are counted and timed only after begin_attempt_if_current succeeds (host breaker, rate gate, attempt misses are not units)' );
check( false !== strpos( $src, '/* Review (decay2) #4: a deferred download is not a unit. */' ), '  ... and a deferred download undoes its count' );
check( false !== strpos( $cron, 'Mobo_Core_Image_Sync::set_pass_deadline( $deadline, max( 0.0, $deadline - $started_at ) );' ), 'the runner passes the slice length' );
$yield = substr( $cron, strpos( $cron, 'if ( $urgent_webhook_yield ) {' ), 400 );
check( false !== strpos( $yield, 'Mobo_Core_Request_Deadline::set_stage_deadline( $deadline );' ), 'the webhook-yield early return restores the slice deadline' );

echo "\n[10] decay2: images never starve on short slices\n";
check( array( 'slices' => 1, 'since' => 1000 ) === $S::next_starved_state( array( 'slices' => 0, 'since' => 0 ), 0, true, 1000 ), 'a slice with due images and no unit counts' );
check( array( 'slices' => 3, 'since' => 1000 ) === $S::next_starved_state( array( 'slices' => 2, 'since' => 1000 ), 0, true, 1300 ), '  ... keeps the first "since"' );
check( array( 'slices' => 0, 'since' => 0 ) === $S::next_starved_state( array( 'slices' => 5, 'since' => 1000 ), 1, true, 1300 ), 'any started unit resets it' );
check( array( 'slices' => 0, 'since' => 0 ) === $S::next_starved_state( array( 'slices' => 5, 'since' => 1000 ), 0, false, 1300 ), 'no backlog: not starved' );
/* end_slice() over the real queue (two due rows left from [5]). */
delete_option( $S::STARVED_OPTION_PREFIX . '1' );
for ( $i = 0; $i < 3; $i++ ) { $S::set_pass_deadline( microtime( true ) + 8.0, 8.0 ); $S::end_slice(); }
check( 3 === $S::starved_state()['slices'] && true === $S::import_starved(), 'three kick slices with due images and no unit -> starved' );
$S::set_pass_deadline( microtime( true ) + 7.9, 8.0 );
check( true === $S::starved_mode_active(), 'the next slice runs in starved mode' );
check( 5.0 === $S::download_floor() && 1.5 === $S::http_margin(), '  one unit with the old 5 s download floor' );
check( 1 === $S::units_that_fit( 7.9, 3.0, 5 ), '  a kick slice (7.9 s left) starts exactly one unit' );
check( 5 === $S::capped_timeout( 15, 6.9 ), '  its download gets 5 s after a 1 s lookup' );
$sp = new ReflectionProperty( $S, 'slice_units_started' ); $sp->setAccessible( true ); $sp->setValue( null, 1 );
check( 8.0 === $S::download_floor() && 0 === $S::units_that_fit( 7.9, 3.0, 5 ), '  after that unit the normal 8 s floor applies again' );
$S::end_slice();
check( 0 === $S::starved_state()['slices'] && false === $S::import_starved(), 'a started unit clears the starvation' );
$S::set_pass_deadline( 0 );
check( false === $S::starved_mode_active(), 'starved mode ends with the slice' );
check( 0 === $S::units_that_fit( 7.9, 3.0, 5 ), 'not starved: a kick slice starts no unit (8 s floor)' );

echo "\n[11] decay2: the gate reserves the lookup\n";
check( 1 === $S::units_that_fit( 13.0, 3.1, 1, 8.0, 2.0, 3.0 ) && 0 === $S::units_that_fit( 12.0, 3.1, 1, 8.0, 2.0, 3.0 ), 'a 3 s lookup host needs 13 s (lookup + 8 s download + margins), not 10 s' );
check( 3.0 === $S::next_lookup_estimate( 1.0, 5.0 ) && $S::LOOKUP_ESTIMATE_MAX === $S::next_lookup_estimate( 6.0, 99 ), 'lookup estimate: EWMA, capped' );
check( false !== strpos( $src, '$this->lookup_sum += microtime( true ) - $this->resolve_t0;' ) && false !== strpos( $src, 'self::next_lookup_estimate( self::lookup_estimate(), $this->lookup_sum / $this->lookup_n )' ), 'the lookup time is measured up to the download point and learned' );

echo "\n[12] decay2: wiring\n";
check( false !== strpos( $cron, "self::set_stage( 'image-starved-first' );" ) && false !== strpos( $cron, '$aggregate[\'imageStarvedFirst\'] = $starved_sync->process_queue( 1, $deadline );' ), 'starved mode runs the image stage first with the full slice' );
check( false !== strpos( $cron, 'Mobo_Core_Image_Sync::end_slice(); /* review (decay2) #1: starvation tracking */' ), 'every slice updates the starvation state' );
$fin = substr( $cron, strpos( $cron, '			} finally {
				if ( method_exists( \'Mobo_Core_Request_Deadline\', \'set_stage_deadline\' ) ) {' ), 300 );
check( false !== strpos( $fin, 'Mobo_Core_Request_Deadline::set_stage_deadline( $deadline ); /* decay2 #5 */' ), 'the product stage restores the slice deadline in finally' );
$kick = (string) file_get_contents( $inc . 'class-mobo-core-migration-kick.php' );
check( false !== strpos( $kick, 'const BUDGET_IMAGE_STARVED = 14;' ) && false !== strpos( $kick, 'min( self::kick_budget_cap(), floor( Mobo_Core_Request_Deadline::remaining() - 1.0 ) )' ), 'kick-only hosts: a 14 s runner pass while images starve' );
check( false !== strpos( $kick, '|| $state[\'convergencePending\'] || $state[\'imagesDue\'] ||' ),'kick: due images are runner work (a kick-only host keeps importing after the webhook queue drained)' );
check( false !== strpos( $src, "'image_import_starved'," ) && false !== strpos( $src, "Mobo_Core_Problem_Report::resolve( 'image_import_starved', 'site' );" ), 'a persisting starvation raises image_import_starved; recovery resolves it' );
check( false !== strpos( $src, 'if ( $attachment_id <= 0 && $this->last_rate_deferral_until() > 0 ) {
				break;
			}' ), 'direct image path: a deferred download stops the chunk without counting the image' );

echo PHP_EOL . $checks . ' checks, ' . $failures . ' failure(s) on PHP ' . PHP_VERSION . PHP_EOL;
exit( 0 === $failures ? 0 : 1 );
