<?php
/**
 * The real Mobo_Core_Lock + Mobo_Core_Upgrade_Coordinator drain against a real
 * options table: an expired or dead preflight lock never makes the upgrade drain
 * report blocked-site-busy, and a preflight lease (30 s) is always shorter than
 * the smallest effective drain timeout (45 s). Own scratch database, dropped on
 * exit. Skips (exit 0) when no server is configured (see db-real-helper.php).
 *
 * Run: MOBO_TEST_DB_ENV_FILE=... php tests-dev/probe-10.33.68/drain-lock-real-test.php
 */

define( 'MOBO_TEST_REAL_LOCKS', true );
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/db-real-helper.php';
mobo_test_load( 'class-mobo-core-lock.php' );
mobo_test_load( 'class-mobo-core-upgrade-coordinator.php' );
mobo_test_load( 'class-mobo-core-upgrade-preflight.php' );

$scratch = 'mobo_preflight_drain_test_' . getmypid();
$link    = mobo_real_db_connect_or_skip( $scratch );

function put_preflight_lock( $link, $created, $heartbeat, $expires ) {
	$link->query( "DELETE FROM wp_options WHERE option_name = 'mobo_core_runtime_lock_upgrade_preflight'" );
	$payload = json_encode( array( 'token' => 'dead-run', 'created_at' => $created, 'heartbeat_at' => $heartbeat, 'expires_at' => $expires ) );
	$link->query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('mobo_core_runtime_lock_upgrade_preflight', '" . $link->real_escape_string( $payload ) . "', 'no')" );
}

try {
	$link->query( "CREATE TABLE wp_options (option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, option_name varchar(191) NOT NULL DEFAULT '', option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT 'yes', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" );
	$GLOBALS['wpdb'] = new Mobo_Test_Mysqli_Wpdb( $link );
	$GLOBALS['mobo_core_test_sapi'] = 'fpm-fcgi';

	echo "live preflight lease\n";
	$token = Mobo_Core_Lock::acquire( 'upgrade_preflight', Mobo_Core_Upgrade_Preflight::LOCK_TTL );
	mobo_assert( false !== $token, 'preflight lease acquired on the real lock table' );
	$status = Mobo_Core_Lock::get_status( 'upgrade_preflight' );
	mobo_assert( $status['remainingSeconds'] <= 30, 'lease is at most 30 s (' . $status['remainingSeconds'] . ')' );
	mobo_assert( isset( Mobo_Core_Upgrade_Coordinator::get_blocking_locks()['upgrade_preflight'] ), 'a live preflight is visible to the drain (it stops at its next check)' );
	mobo_assert( Mobo_Core_Lock::renew( 'upgrade_preflight', $token, Mobo_Core_Upgrade_Preflight::LOCK_TTL ), 'lease renews' );
	Mobo_Core_Lock::release( 'upgrade_preflight', $token );
	mobo_assert_same( array(), Mobo_Core_Upgrade_Coordinator::get_blocking_locks(), 'released lease no longer blocks' );

	echo "expired preflight lock\n";
	$now = time();
	put_preflight_lock( $link, $now - 300, $now - 280, $now - 250 );
	mobo_assert_same( array(), Mobo_Core_Upgrade_Coordinator::get_blocking_locks(), 'an expired preflight lock is not busy' );
	$barrier = Mobo_Core_Upgrade_Coordinator::activate( 'drain-test-1', 900 );
	mobo_assert( false !== $barrier, 'barrier activated' );
	$t0 = microtime( true );
	$drained = Mobo_Core_Upgrade_Coordinator::wait_for_quiescence( $barrier, 10, 900 );
	mobo_assert( true === $drained && microtime( true ) - $t0 < 2, 'drain completes at once with an expired preflight lock' );
	mobo_assert_same( false, Mobo_Core_Upgrade_Preflight::run( 'cron-web' ), 'no preflight starts while the barrier is active' );
	Mobo_Core_Upgrade_Coordinator::release( $barrier, 'completed' );

	echo "dead preflight (last renewal just before it died)\n";
	$now = time();
	put_preflight_lock( $link, $now - 27, $now - 27, $now + 3 );
	$barrier = Mobo_Core_Upgrade_Coordinator::activate( 'drain-test-2', 900 );
	$t0 = microtime( true );
	$drained = Mobo_Core_Upgrade_Coordinator::wait_for_quiescence( $barrier, 10, 900 );
	$waited = microtime( true ) - $t0;
	mobo_assert( true === $drained, 'drain completes (no blocked-site-busy) once the dead lease runs out' );
	mobo_assert( $waited < 6, sprintf( 'drain waited only the remaining lease (%.1f s)', $waited ) );
	Mobo_Core_Upgrade_Coordinator::release( $barrier, 'completed' );

	echo "worst case: dead right after a renewal, smallest drain timeout\n";
	$now = time();
	put_preflight_lock( $link, $now, $now, $now + Mobo_Core_Upgrade_Preflight::LOCK_TTL );
	$barrier = Mobo_Core_Upgrade_Coordinator::activate( 'drain-test-3', 900 );
	$t0 = microtime( true );
	$drained = Mobo_Core_Upgrade_Coordinator::wait_for_quiescence( $barrier, 45, 900 );
	$waited = microtime( true ) - $t0;
	mobo_assert( true === $drained, sprintf( 'a full 30 s dead lease still drains inside the 45 s minimum (%.1f s)', $waited ) );
	Mobo_Core_Upgrade_Coordinator::release( $barrier, 'completed' );
} finally {
	mobo_real_db_drop( $link, $scratch );
	$link->close();
}

mobo_test_finish();
