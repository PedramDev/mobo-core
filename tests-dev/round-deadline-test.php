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

echo "\n[1] units start only when they fit\n";
check( 0 === $S::units_that_fit( 4.0, 3.1, 10 ), 'kick tail (4 s left, 3.1 s/unit): no unit starts' );
check( 1 === $S::units_that_fit( 6.6, 3.1, 10 ), 'kick slice (6.6 s left): one unit' );
check( 6 === $S::units_that_fit( 25.0, 3.1, 10 ), 'real-cron slice (25 s): 6 units (each reserves at least a 3 s download window + margin), not the configured 10' );
check( 3 === $S::units_that_fit( 25.0, 3.1, 3 ), 'never more than requested' );
check( 0 === $S::units_that_fit( 4.9, 0.6, 5 ), 'even a fast host needs room for a minimal download (lookup + 3 s + 2 s margin)' );
/* The 27 s kick: 8 s budget, the old stage could run its whole count. */
$old_total = 10 * 3.1;
$new_units = $S::units_that_fit( 6.6, 3.1, 10 );
check( $old_total > 30 && $new_units * 3.1 + 1.0 <= 6.6, 'old: 10 x 3.1 s = 31 s in one request; new: the units fit inside the slice' );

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

echo "\n[7] review: the learned estimate can never freeze image work\n";
check( 10.0 === $S::ITEM_ESTIMATE_MAX, 'estimate capped at 10 s (was 25 s, above a ~24 s request deadline)' );
update_option( $S::ITEM_ESTIMATE_OPTION, 25.0 );
check( 10.0 === $S::item_estimate(), 'a stored legacy 25 s estimate reads as 10 s' );
check( 4.0 === $S::gate_estimate( 10.0, 8.0 ) && 3.1 === $S::gate_estimate( 3.1, 24.0 ) && 10.0 === $S::gate_estimate( 10.0, 24.0 ) && 12.0 === $S::gate_estimate( 12.0, 0 ), 'gate = min(estimate, max(4 s, half the slice))' );
/* The reported freeze: per-connection slice ~10 s, ~6 s left at the image stage. */
check( 0 === $S::units_that_fit( 6.0, 25.0, 1 ), 'old gate with a 25 s estimate: no unit ever starts (and the estimate never updates)' );
check( 1 === $S::units_that_fit( 6.0, $S::gate_estimate( $S::item_estimate(), 10.0 ), 1 ), 'new gate: one unit starts in the same slice' );
/* Model of successive passes on a slow host: degraded slices of 6 s with 4.5 s left at the
 * stage (the gate cannot start a unit), real cost 3 s. Every no-start pass decays (x0.8). */
update_option( $S::ITEM_ESTIMATE_OPTION, 10.0 );
$started_at_pass = 0;
for ( $pass = 1; $pass <= 12; $pass++ ) {
	$slice = $pass <= 3 ? 6.0 : 10.0;   /* degradation ends after 3 slices */
	$room  = $pass <= 3 ? 4.5 : 6.0;
	if ( $S::units_that_fit( $room, $S::gate_estimate( $S::item_estimate(), $slice ), 1 ) > 0 ) {
		update_option( $S::ITEM_ESTIMATE_OPTION, $S::next_item_estimate( $S::item_estimate(), 3.0 ) );
		if ( 0 === $started_at_pass ) { $started_at_pass = $pass; }
	} else {
		$S::decay_item_estimate();
	}
}
check( $started_at_pass > 0 && $started_at_pass <= 4, 'an estimate above the slice recovers: a unit starts as soon as a slice has room (pass ' . $started_at_pass . ')' );
check( $S::item_estimate() < 3.5, 'and the estimate converges to the real cost (~3 s, now ' . $S::item_estimate() . ')' );
update_option( $S::ITEM_ESTIMATE_OPTION, 4.0 );
check( 3.2 === $S::decay_item_estimate() && 3.2 === $S::item_estimate(), 'decay is x0.8, persisted' );
update_option( $S::ITEM_ESTIMATE_OPTION, 0.55 );
check( $S::ITEM_ESTIMATE_MIN === $S::decay_item_estimate(), 'decay never below the minimum' );
update_option( $S::ITEM_ESTIMATE_OPTION, 3.0 );
$S::set_pass_deadline( microtime( true ) + 6.0, 8.0 );
update_option( $S::ITEM_ESTIMATE_OPTION, 10.0 );
check( true === $S::pass_unit_fits(), 'refresh queue gate: a 10 s estimate in an 8 s slice with 6 s left still starts one row' );
$S::set_pass_deadline( 0 );
update_option( $S::ITEM_ESTIMATE_OPTION, 3.0 );
$src = (string) file_get_contents( $inc . 'class-mobo-core-image-sync.php' );
$ref = (string) file_get_contents( $inc . 'class-mobo-core-image-refresh-service.php' );
check( 2 === substr_count( $src, 'self::decay_item_estimate()' ) && false !== strpos( $ref, 'Mobo_Core_Image_Sync::decay_item_estimate();' ), 'every no-start path decays (pre-claim, in-loop stop, refresh queue)' );
$loop = substr( $src, strpos( $src, 'if ( $processed >= $limit ) {' ), 200 );
check( false !== strpos( $loop, '$units_started++;' ), 'units_started counts only after the per-pass limit check' );
$cron = (string) file_get_contents( $inc . 'class-mobo-core-cron-runner.php' );
check( false !== strpos( $cron, 'Mobo_Core_Image_Sync::set_pass_deadline( $deadline, max( 0.0, $deadline - $started_at ) );' ), 'the runner passes the slice length for the gate' );

echo PHP_EOL . $checks . ' checks, ' . $failures . ' failure(s) on PHP ' . PHP_VERSION . PHP_EOL;
exit( 0 === $failures ? 0 : 1 );
