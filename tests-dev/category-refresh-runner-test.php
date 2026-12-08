<?php
/**
 * 10.34.97: the runner refreshes the Source category list itself.
 * - category_refresh_gate(): needs >= 6 s of runner time and 15 min since the
 *   last real attempt of the Connection;
 * - the step runs once per invocation (round 1), never during a Sync/Repair, only
 *   after the database version is stamped, and delegates the due decision to
 *   Product_Sync::ensure_categories_synced_if_due (interval / early request /
 *   automatic on-off / mapping-only);
 * - only a real attempt (not "not due") is recorded, per Connection.
 *
 * Run: php tests-dev/category-refresh-runner-test.php   (PHP 7.4 and 8.x)
 */
define( 'ABSPATH', __DIR__ . '/' );
function absint( $v ) { return abs( (int) $v ); }
$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-cron-runner.php';
$R = 'Mobo_Core_Cron_Runner';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$t0 = 1700000000;

check( '' === $R::category_refresh_gate( $t0, 0, 10.0 ), 'never tried + time left: allowed' );
check( 'no-time' === $R::category_refresh_gate( $t0, 0, 5.9 ), 'less than 6 s left: skipped' );
check( 'throttled' === $R::category_refresh_gate( $t0, $t0 - 899, 20.0 ), 'a real attempt 899 s ago: throttled' );
check( '' === $R::category_refresh_gate( $t0, $t0 - 900, 20.0 ), 'a real attempt 900 s ago: allowed again' );

$src   = file_get_contents( $inc . 'class-mobo-core-cron-runner.php' );
$round = substr( $src, strpos( $src, 'private function run_one_round(' ) );
$step  = substr( $round, strpos( $round, "\$round['categoryRefresh']" ) - 420, 520 );
check( false !== strpos( $round, "\$round['categoryRefresh'] = \$this->maybe_refresh_categories( \$deadline );" ), 'run_one_round calls the category refresh step' );
check( false !== strpos( $step, '1 === absint( $round_number )' ), '...once per invocation (round 1)' );
check( false !== strpos( $step, '! $this->sync_state_is_running()' ), '...never during a Sync/Repair' );
check( false !== strpos( $step, "MOBO_CORE_VERSION === trim( (string) get_option( 'mobo_core_db_version', '' ) )" ), '...only after the database version is stamped' );
check( false !== strpos( $step, "! isset( \$disabled_stages['categoryRefresh'] )" ), '...and can be disabled like a stage' );

$m = substr( $src, strpos( $src, 'private function maybe_refresh_categories(' ), 2600 );
check( false !== strpos( $m, '->ensure_categories_synced_if_due(' ) && false !== strpos( $m, ', false );' ), 'delegates the due decision, never forced' );
check( false !== strpos( $m, "'mobo_core_category_refresh_attempt_at_' . \$connection_id" ), 'attempt time is per Connection' );
check( false !== strpos( $m, "if ( ! \$skipped ) {\n\t\t\tupdate_option( \$option, \$now, false );" ), 'only a real attempt is recorded (not-due stays cheap)' );
check( false !== strpos( $m, 'catch ( Throwable $e )' ), 'never throws into the runner' );

/* The due logic it relies on still honours the mapping-only early refresh. */
$ps = file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$e  = substr( $ps, strpos( $ps, 'public function ensure_categories_synced_if_due(' ), 3500 );
check( false !== strpos( $e, 'return $this->preload_categories_for_mapping( $sync_id );' ), 'automatic categories off + early request: mapping list only (no WooCommerce term)' );
check( false !== strpos( $e, "'reason'   => 'disabled'" ) && false !== strpos( $e, "'skipped'  => true" ), 'automatic off without a request: skipped (no Source call)' );
check( false !== strpos( $e, "'reason'         => 'not-due'" ), 'interval not elapsed: skipped (no Source call)' );

echo "{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
