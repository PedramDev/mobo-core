<?php
/**
 * 10.33.68 upgrade readiness self-check: verdict, per-check fail/warn mapping,
 * write-probe cleanup (also when a step throws), lock, throttle, scheduling.
 *
 * Run: php tests-dev/probe-10.33.68/upgrade-preflight-test.php
 */

require __DIR__ . '/bootstrap.php';
mobo_test_load( 'class-mobo-core-upgrade-preflight.php' );

$P = 'Mobo_Core_Upgrade_Preflight';
file_put_contents( MOBO_CORE_PLUGIN_FILE, "<?php\n/**\n * Version: 10.33.68\n */\n" );

function status_of( $check ) { return $check['status']; }
/* Forget the cached result and the last attempt (a run that never stored would otherwise mean back-off). */
function reset_readiness() {
	delete_option( 'mobo_core_upgrade_readiness' );
	delete_option( 'mobo_core_upgrade_preflight_last_attempt_at' );
}

echo "verdict\n";
mobo_assert_same( 'ready', $P::compute_verdict( array( array( 'status' => 'pass' ), array( 'status' => 'pass' ) ) ), 'all pass => ready' );
mobo_assert_same( 'warning', $P::compute_verdict( array( array( 'status' => 'pass' ), array( 'status' => 'warn' ) ) ), 'warn => warning' );
mobo_assert_same( 'warning', $P::compute_verdict( array( array( 'status' => 'unknown' ), array( 'status' => 'pass' ) ) ), 'unknown => warning' );
mobo_assert_same( 'blocked', $P::compute_verdict( array( array( 'status' => 'warn' ), array( 'status' => 'fail' ), array( 'status' => 'unknown' ) ) ), 'any fail => blocked' );
mobo_assert_same( 'warning', $P::compute_verdict( array( array( 'status' => 'bogus' ) ) ), 'unexpected status counts as not pass' );
mobo_assert_same( 'ready', $P::compute_verdict( array() ), 'no checks => ready' );

echo "check mapping\n";
mobo_assert_same( 'fail', status_of( $P::evaluate_php_64bit( 4 ) ), 'php_64bit 4 => fail' );
mobo_assert_same( 'pass', status_of( $P::evaluate_php_64bit( 8 ) ), 'php_64bit 8 => pass' );
mobo_assert_same( 'fail', status_of( $P::evaluate_php_version( '7.3.33' ) ), 'php 7.3 => fail' );
mobo_assert_same( 'pass', status_of( $P::evaluate_php_version( '7.4.0' ) ), 'php 7.4.0 => pass' );
mobo_assert_same( 'fail', status_of( $P::evaluate_wp_version( '5.7.9' ) ), 'wp 5.7.9 => fail' );
mobo_assert_same( 'pass', status_of( $P::evaluate_wp_version( '5.8' ) ), 'wp 5.8 => pass' );
mobo_assert_same( 'unknown', status_of( $P::evaluate_wp_version( '' ) ), 'wp unreadable => unknown' );
mobo_assert_same( 'fail', status_of( $P::evaluate_wc_version( '' ) ), 'wc missing => fail' );
mobo_assert_same( 'fail', status_of( $P::evaluate_wc_version( '8.1.2' ) ), 'wc 8.1.2 => fail' );
mobo_assert_same( 'pass', status_of( $P::evaluate_wc_version( '8.2.0' ) ), 'wc 8.2.0 => pass' );
mobo_assert_same( 'fail', status_of( $P::evaluate_fs_direct( 'ftpext' ) ), 'fs ftpext => fail' );
mobo_assert_same( 'fail', status_of( $P::evaluate_fs_direct( '' ) ), 'fs none => fail' );
mobo_assert_same( 'pass', status_of( $P::evaluate_fs_direct( 'direct' ) ), 'fs direct => pass' );
mobo_assert_same( 'unknown', status_of( $P::evaluate_fs_owner_match( array( 'posix' => false, 'fileowner' => true, 'owner' => 1, 'uid' => null ) ) ), 'owner: no posix => unknown' );
mobo_assert_same( 'fail', status_of( $P::evaluate_fs_owner_match( array( 'posix' => true, 'fileowner' => true, 'owner' => 1000, 'uid' => 33 ) ) ), 'owner mismatch => fail' );
mobo_assert_same( 'pass', status_of( $P::evaluate_fs_owner_match( array( 'posix' => true, 'fileowner' => true, 'owner' => 33, 'uid' => 33 ) ) ), 'owner match => pass' );
mobo_assert_same( 'unknown', status_of( $P::evaluate_fs_owner_match( array( 'posix' => true, 'fileowner' => false, 'owner' => null, 'uid' => 33 ) ) ), 'owner unreadable => unknown' );
mobo_assert_same( 'fail', status_of( $P::evaluate_fs_plugin_dir_writable( true, false ) ), 'WP_PLUGIN_DIR not writable => fail' );
mobo_assert_same( 'fail', status_of( $P::evaluate_fs_plugin_dir_writable( false, true ) ), 'plugin dir not writable => fail' );
mobo_assert_same( 'pass', status_of( $P::evaluate_fs_plugin_dir_writable( true, true ) ), 'both writable => pass' );
mobo_assert_same( 'fail', status_of( $P::evaluate_fs_rename_probe( array( 'ok' => false, 'step' => 'rename' ) ) ), 'rename probe failure => fail' );
mobo_assert_same( 'pass', status_of( $P::evaluate_fs_rename_probe( array( 'ok' => true ) ) ), 'rename probe ok => pass' );

$mb = 1048576;
mobo_assert_same( 'fail', status_of( $P::evaluate_disk_free( array( 'plugins' => 40 * $mb, 'uploads' => 900 * $mb, 'temp' => 900 * $mb ), 5 * $mb ) ), 'disk below 50 MB floor => fail' );
mobo_assert_same( 'fail', status_of( $P::evaluate_disk_free( array( 'plugins' => 900 * $mb, 'uploads' => 900 * $mb, 'temp' => 70 * $mb ), 20 * $mb ) ), 'disk below 4 x tree (80 MB) => fail' );
mobo_assert_same( 'warn', status_of( $P::evaluate_disk_free( array( 'plugins' => 400 * $mb, 'uploads' => 900 * $mb, 'temp' => 900 * $mb ), 5 * $mb ) ), 'disk below 500 MB => warn' );
mobo_assert_same( 'pass', status_of( $P::evaluate_disk_free( array( 'plugins' => 900 * $mb, 'uploads' => 900 * $mb, 'temp' => 900 * $mb ), 5 * $mb ) ), 'disk plenty => pass' );
mobo_assert_same( 'unknown', status_of( $P::evaluate_disk_free( array( 'plugins' => false, 'uploads' => 900 * $mb, 'temp' => 900 * $mb ), 5 * $mb ) ), 'disk unreadable => unknown' );
mobo_assert_same( 'fail', status_of( $P::evaluate_disk_free( array( 'plugins' => false, 'uploads' => 10 * $mb, 'temp' => 900 * $mb ), 5 * $mb ) ), 'disk fail outranks unknown' );

mobo_assert_same( 'fail', status_of( $P::evaluate_db_privileges( array( 'ok' => false, 'step' => 'add_index', 'error' => 'denied' ) ) ), 'db privilege failure => fail' );
mobo_assert_same( 'pass', status_of( $P::evaluate_db_privileges( array( 'ok' => true ) ) ), 'db privileges ok => pass' );
mobo_assert_same( 'fail', status_of( $P::evaluate_db_utf8mb4( false ) ), 'no utf8mb4 => fail' );
mobo_assert_same( 'pass', status_of( $P::evaluate_db_utf8mb4( true ) ), 'utf8mb4 => pass' );
mobo_assert_same( 'warn', status_of( $P::evaluate_db_lock( false ) ), 'GET_LOCK broken => warn' );
mobo_assert_same( 'pass', status_of( $P::evaluate_db_lock( true ) ), 'GET_LOCK ok => pass' );
mobo_assert_same( 'fail', status_of( $P::evaluate_memory_limit( '128M' ) ), 'memory 128M => fail' );
mobo_assert_same( 'pass', status_of( $P::evaluate_memory_limit( '256M' ) ), 'memory 256M => pass' );
mobo_assert_same( 'pass', status_of( $P::evaluate_memory_limit( '1G' ) ), 'memory 1G => pass' );
mobo_assert_same( 'pass', status_of( $P::evaluate_memory_limit( '-1' ) ), 'memory -1 => pass' );
mobo_assert_same( 'fail', status_of( $P::evaluate_memory_limit( '262143K' ) ), 'memory just below 256M => fail' );
mobo_assert_same( 'warn', status_of( $P::evaluate_time_limit( array( 'setTimeLimit' => false, 'max' => 300 ) ) ), 'set_time_limit disabled => warn' );
mobo_assert_same( 'warn', status_of( $P::evaluate_time_limit( array( 'setTimeLimit' => true, 'max' => 30, 'raisable' => false ) ) ), '30s not raisable => warn' );
mobo_assert_same( 'pass', status_of( $P::evaluate_time_limit( array( 'setTimeLimit' => true, 'max' => 30, 'raisable' => true ) ) ), '30s raisable => pass' );
mobo_assert_same( 'pass', status_of( $P::evaluate_time_limit( array( 'setTimeLimit' => true, 'max' => 0 ) ) ), 'unlimited => pass' );
mobo_assert_same( 'pass', status_of( $P::evaluate_time_limit( array( 'setTimeLimit' => true, 'max' => 60 ) ) ), '60s => pass' );
$all = array( 'scandir' => true, 'rename' => true, 'fileowner' => true, 'set_time_limit' => true, 'ignore_user_abort' => true, 'posix_geteuid' => true );
foreach ( array( 'scandir', 'rename', 'fileowner' ) as $fn ) {
	mobo_assert_same( 'fail', status_of( $P::evaluate_disabled_functions( array_merge( $all, array( $fn => false ) ) ) ), "{$fn} disabled => fail" );
}
foreach ( array( 'set_time_limit', 'ignore_user_abort', 'posix_geteuid' ) as $fn ) {
	mobo_assert_same( 'warn', status_of( $P::evaluate_disabled_functions( array_merge( $all, array( $fn => false ) ) ) ), "{$fn} disabled => warn" );
}
mobo_assert_same( 'pass', status_of( $P::evaluate_disabled_functions( $all ) ), 'nothing disabled => pass' );
$now = 1800000000;
mobo_assert_same( 'fail', status_of( $P::evaluate_cron_progress( 0, $now ) ), 'cron never => fail' );
mobo_assert_same( 'fail', status_of( $P::evaluate_cron_progress( $now - 25 * 3600, $now ) ), 'cron 25h ago => fail' );
mobo_assert_same( 'warn', status_of( $P::evaluate_cron_progress( $now - 61 * 60, $now ) ), 'cron 61 min ago => warn' );
mobo_assert_same( 'pass', status_of( $P::evaluate_cron_progress( $now - 5 * 60, $now ) ), 'cron 5 min ago => pass' );
mobo_assert_same( 'warn', status_of( $P::evaluate_plugin_integrity( array( 'status' => 'mismatch', 'mismatched' => 2, 'sample' => array( 'a.php' ) ) ) ), 'integrity mismatch => warn' );
mobo_assert_same( 'pass', status_of( $P::evaluate_plugin_integrity( array( 'status' => 'ok', 'files' => 3 ) ) ), 'integrity ok => pass' );
mobo_assert_same( 'unknown', status_of( $P::evaluate_plugin_integrity( array( 'status' => 'missing' ) ) ), 'no manifest => unknown' );
$big = $P::evaluate_mobo_data_size( 2000001 );
mobo_assert_same( 'warn', $big['status'], 'more than 2,000,000 rows => warn' );
mobo_assert_same( '2000001', $big['value'], 'value is the row count' );
mobo_assert( false !== strpos( $big['message'], 'Estimated migration time about 5 h 34 min' ), 'message carries the estimate (' . $big['message'] . ')' );
mobo_assert_same( 'pass', status_of( $P::evaluate_mobo_data_size( 2000000 ) ), '2,000,000 rows => pass' );

echo "plugin integrity against a real manifest\n";
$root = MOBO_CORE_PLUGIN_DIR;
file_put_contents( $root . 'includes/a.php', '<?php // a' );
$manifest = array( 'version' => '10.33.68', 'algorithm' => 'sha256', 'files' => array(
	'mobo-core.php'  => hash_file( 'sha256', $root . 'mobo-core.php' ),
	'includes/a.php' => hash_file( 'sha256', $root . 'includes/a.php' ),
) );
file_put_contents( $root . 'mobo-core-manifest.json', json_encode( $manifest ) );
mobo_assert_same( 'ok', $P::verify_manifest( $root, '10.33.68' )['status'], 'clean tree verifies' );
file_put_contents( $root . 'includes/a.php', '<?php // changed' );
$v = $P::verify_manifest( $root, '10.33.68' );
mobo_assert_same( 'mismatch', $v['status'], 'edited file is detected' );
mobo_assert_same( array( 'includes/a.php' ), $v['sample'], 'sample names the file' );
file_put_contents( $root . 'includes/a.php', '<?php // a' );

echo "fs rename probe cleans up\n";
$r = $P::probe_rename( WP_PLUGIN_DIR );
mobo_assert( true === $r['ok'] && false === $r['leftover'], 'probe passes and leaves nothing' );
mobo_assert_same( array(), mobo_test_hidden_siblings(), 'no scratch dir in WP_PLUGIN_DIR' );
foreach ( array( 'rename_probe.mkdir', 'rename_probe.write', 'rename_probe.rename', 'rename_probe.delete' ) as $point ) {
	$GLOBALS['mobo_core_test_fault'] = function ( $p ) use ( $point ) {
		if ( $p === $point ) { throw new RuntimeException( 'boom at ' . $p ); }
	};
	$r = $P::probe_rename( WP_PLUGIN_DIR );
	$GLOBALS['mobo_core_test_fault'] = null;
	mobo_assert( false === $r['ok'] && false === $r['leftover'] && false !== strpos( $r['error'], 'boom' ), "throw at {$point}: fail reported, nothing left" );
	mobo_assert_same( array(), mobo_test_hidden_siblings(), "throw at {$point}: plugins dir clean" );
}

echo "db privilege probe always drops the scratch table\n";
$db = new Mobo_Test_Wpdb();
$r  = $P::probe_db_privileges( $db );
mobo_assert( true === $r['ok'] && false === $r['leftover'], 'happy path ok' );
mobo_assert_same( array(), $db->tables, 'no table left' );
$touched = array();
foreach ( $db->writes() as $q ) {
	if ( preg_match( '/(TABLE|ALTER TABLE)\s+(IF EXISTS\s+)?`([^`]+)`/i', $q, $m ) ) { $touched[ $m[3] ] = true; }
}
mobo_assert_same( array( 'wp_mobo_preflight_probe' => true ), $touched, 'only the scratch table is ever written' );
$create = '';
foreach ( $db->queries as $q ) { if ( 0 === strpos( ltrim( $q ), 'CREATE TABLE' ) ) { $create = $q; } }
mobo_assert( false !== strpos( $create, 'ENGINE=InnoDB' ) && false !== strpos( $create, 'utf8mb4' ) && false !== strpos( $create, 'varchar(191)' ) && false !== strpos( $create, 'probe_guid(180)' ), 'CREATE is utf8mb4 InnoDB with VARCHAR(191) + composite keys' );
foreach ( array( 'create' => '/^\s*CREATE TABLE/', 'add_index' => '/ADD INDEX/', 'drop_index' => '/DROP INDEX/', 'drop_table' => '/^DROP TABLE `/' ) as $step => $re ) {
	$db = new Mobo_Test_Wpdb();
	$db->fail_on = array( $re => 'denied for ' . $step );
	$r = $P::probe_db_privileges( $db );
	mobo_assert( false === $r['ok'] && $step === $r['step'] && false !== strpos( $r['error'], 'denied' ), "failure at {$step} reported" );
	mobo_assert_same( array(), $db->tables, "failure at {$step}: table dropped" );

	$db = new Mobo_Test_Wpdb();
	$db->throw_on = array( $re => 'thrown at ' . $step );
	$r = $P::probe_db_privileges( $db );
	mobo_assert( false === $r['ok'] && false !== strpos( $r['error'], 'thrown' ), "throw at {$step} reported" );
	mobo_assert( empty( $db->tables ) || 'drop_table' === $step, "throw at {$step}: table dropped" );
}
$db = new Mobo_Test_Wpdb();
$GLOBALS['mobo_core_test_fault'] = function ( $p ) { if ( 'db_probe.drop_index' === $p ) { throw new RuntimeException( 'fault' ); } };
$r = $P::probe_db_privileges( $db );
$GLOBALS['mobo_core_test_fault'] = null;
mobo_assert( false === $r['ok'] && array() === $db->tables && false === $r['leftover'], 'fault between ALTERs: table dropped in finally' );
$db = new Mobo_Test_Wpdb();
$db->fail_on = array( '/^\s*DROP TABLE/' => 'cannot drop' );
$r = $P::probe_db_privileges( $db );
mobo_assert( false === $r['ok'] && 'drop_table' === $r['step'] && true === $r['leftover'], 'an undroppable table is reported as fail + leftover' );
mobo_assert( false !== strpos( $P::evaluate_db_privileges( $r )['message'], 'could not be dropped' ), 'leftover is named in the message' );

echo "db lock probe\n";
$db = new Mobo_Test_Wpdb();
mobo_assert_same( true, $P::probe_db_lock( $db ), 'GET_LOCK 1 => works' );
mobo_assert( false !== strpos( implode( "\n", $db->queries ), 'RELEASE_LOCK' ), 'lock released' );
$db->get_lock = '0';
mobo_assert_same( false, $P::probe_db_lock( $db ), 'GET_LOCK 0 => not working' );

echo "data size count\n";
$db = new Mobo_Test_Wpdb();
$db->count = 2500000;
mobo_assert_same( 2500000, $P::count_mobo_postmeta_rows( $db ), 'count read' );
$sql = end( $db->queries );
mobo_assert( false !== strpos( $sql, "'product','product_variation'" ) && false !== strpos( $sql, "'\\\\_mobo\\\\_%'" ) && false !== strpos( $sql, "'PortalVariantId'" ), 'count covers _mobo_/mobo_ + identity keys on products/variations' );
$db->fail_on = array( '/COUNT/' => 'timeout' );
mobo_assert_same( null, $P::count_mobo_postmeta_rows( $db ), 'count error => null (unknown)' );

echo "full run: every id, contract shape, isolation\n";
$GLOBALS['wpdb'] = new Mobo_Test_Wpdb();
update_option( 'mobo_core_real_cron_last_hit_at', time() - 120 );
$result = $P::run( 'test' );
mobo_assert( is_array( $result ), 'run returned a result' );
mobo_assert_same( $P::check_ids(), array_map( function ( $c ) { return $c['id']; }, $result['checks'] ), 'all 18 ids, in order' );
mobo_assert_same( 18, count( $result['checks'] ), '18 checks' );
mobo_assert( 1 === preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $result['checkedAt'] ), 'checkedAt is UTC ISO-8601 with Z' );
mobo_assert_same( array( 'schema', 'pluginVersion', 'targetSeries', 'checkedAt', 'durationMs', 'sapi', 'runContext', 'verdict', 'checks' ), array_keys( $result ), 'top-level keys' );
mobo_assert_same( '10.34', $result['targetSeries'], 'targetSeries' );
$shape_ok = true;
foreach ( $result['checks'] as $c ) {
	$shape_ok = $shape_ok && array( 'id', 'status', 'value', 'required', 'message' ) === array_keys( $c )
		&& in_array( $c['status'], array( 'pass', 'warn', 'fail', 'unknown' ), true )
		&& strlen( $c['value'] ) <= 200 && strlen( $c['required'] ) <= 200 && strlen( $c['message'] ) <= 200;
}
mobo_assert( $shape_ok, 'every check has the contract shape and short strings' );
mobo_assert_same( $P::compute_verdict( $result['checks'] ), $result['verdict'], 'verdict matches the checks' );
mobo_assert_same( $result, get_option( 'mobo_core_upgrade_readiness' ), 'result cached in mobo_core_upgrade_readiness' );
mobo_assert_same( false, $GLOBALS['mobo_test_autoload']['mobo_core_upgrade_readiness'], 'cache option is autoload no' );
mobo_assert_same( array(), mobo_test_hidden_siblings(), 'no scratch dir after a run' );
mobo_assert_same( array(), $GLOBALS['wpdb']->tables, 'no scratch table after a run' );
mobo_assert_same( array(), Mobo_Core_Lock::$held, 'preflight lock released' );
$checks = array();
foreach ( $result['checks'] as $c ) { $checks[ $c['id'] ] = $c; }
mobo_assert_same( 'pass', $checks['fs_rename_probe']['status'], 'live rename probe passes in the harness' );
mobo_assert_same( 'pass', $checks['db_privileges']['status'], 'db probe passes on the fake db' );
mobo_assert_same( 'pass', $checks['cron_progress']['status'], 'cron 2 min ago passes' );
mobo_assert_same( 'pass', $checks['plugin_integrity']['status'], 'integrity passes' );

$GLOBALS['wpdb']->throw_has_cap = true;
reset_readiness();
$result = $P::run( 'test' );
$checks = array();
foreach ( $result['checks'] as $c ) { $checks[ $c['id'] ] = $c; }
mobo_assert_same( 'unknown', $checks['db_utf8mb4']['status'], 'a throwing check becomes unknown' );
mobo_assert( false !== strpos( $checks['db_utf8mb4']['message'], 'has_cap exploded' ), 'unknown carries the error message' );
mobo_assert_same( 18, count( $result['checks'] ), 'the other checks still ran' );
mobo_assert( 'blocked' !== $result['verdict'] || in_array( 'fail', array_map( 'status_of', $result['checks'] ), true ), 'verdict not blocked by an unknown alone' );
$GLOBALS['wpdb']->throw_has_cap = false;

echo "lock, barrier\n";
Mobo_Core_Lock::$held['upgrade_preflight'] = 'someone-else';
mobo_assert_same( false, $P::run( 'test' ), 'a held preflight lock => no overlapping run' );
unset( Mobo_Core_Lock::$held['upgrade_preflight'] );
Mobo_Core_Upgrade_Coordinator::$active = true;
$before = count( $GLOBALS['wpdb']->queries );
mobo_assert_same( false, $P::run( 'test' ), 'active upgrade barrier => no run' );
mobo_assert_same( $before, count( $GLOBALS['wpdb']->queries ), 'barrier: no DB probe at all' );
Mobo_Core_Upgrade_Coordinator::$active = false;

echo "on-demand throttle\n";
reset_readiness();
$first = $P::run_on_demand();
mobo_assert( is_array( $first ) && false === $first['throttled'], 'first on-demand run executes' );
$queries = count( $GLOBALS['wpdb']->queries );
$second = $P::run_on_demand();
mobo_assert( true === $second['throttled'], 'second call within 10 min is throttled' );
mobo_assert_same( $first['checkedAt'], $second['checkedAt'], 'throttled call returns the cached object' );
mobo_assert_same( $queries, count( $GLOBALS['wpdb']->queries ), 'throttled call runs no probe' );
$cached = get_option( 'mobo_core_upgrade_readiness' );
$cached['checkedAt'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 9 * 60 );
update_option( 'mobo_core_upgrade_readiness', $cached, false );
mobo_assert( true === $P::run_on_demand()['throttled'], '9 min old => still throttled' );
$cached['checkedAt'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 11 * 60 );
update_option( 'mobo_core_upgrade_readiness', $cached, false );
$third = $P::run_on_demand();
mobo_assert( false === $third['throttled'] && $third['checkedAt'] !== $cached['checkedAt'], '11 min old => runs again' );
mobo_assert( ! isset( get_option( 'mobo_core_upgrade_readiness' )['throttled'] ), 'throttled flag is not stored in the cache' );
$cached['checkedAt'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 11 * 60 );
update_option( 'mobo_core_upgrade_readiness', $cached, false );
Mobo_Core_Lock::$held['upgrade_preflight'] = 'other';
$busy = $P::run_on_demand();
mobo_assert( is_array( $busy ) && true === $busy['throttled'], 'busy with a cache => cached, throttled' );
reset_readiness();
$busy = $P::run_on_demand();
mobo_assert( is_wp_error( $busy ) && 423 === $busy->get_error_data()['status'], 'busy without a cache => 423' );
unset( Mobo_Core_Lock::$held['upgrade_preflight'] );

echo "scheduling\n";
$GLOBALS['mobo_test_options'] = array();
$GLOBALS['mobo_test_cron']    = array();
mobo_assert_same( true, $P::schedule_after_upgrade(), 'first schedule after upgrade' );
$due = get_option( 'mobo_core_upgrade_preflight_due_at' );
mobo_assert( $due >= time() + 115 && $due <= time() + 125, 'due about 2 minutes later' );
mobo_assert_same( 1, count( $GLOBALS['mobo_test_cron'] ), 'one single cron event' );
mobo_assert_same( 'mobo_core_upgrade_preflight_event', $GLOBALS['mobo_test_cron'][0]['hook'], 'event hook' );
mobo_assert_same( false, $P::schedule_after_upgrade(), 'second call for the same version is a no-op' );
mobo_assert_same( true, $P::schedule_after_upgrade( true ), 'activation forces a new schedule' );
mobo_assert_same( 1, count( $GLOBALS['mobo_test_cron'] ), 'still a single cron event' );
mobo_assert_same( false, $P::is_due(), 'not due before 2 minutes' );
mobo_assert_same( array( 'status' => 'not-due' ), $P::run_due( 'real-cron', microtime( true ) + 30 ), 'runner: not due' );
mobo_assert_same( true, $P::is_due( time() + 121 ), 'due after 2 minutes' );
update_option( 'mobo_core_upgrade_preflight_due_at', time() - 1, false );
mobo_assert_same( array( 'status' => 'deferred-budget' ), $P::run_due( 'real-cron', microtime( true ) + 5 ), 'runner with < 10 s budget defers' );
$ran = $P::run_due( 'real-cron', microtime( true ) + 30 );
mobo_assert_same( 'ran', $ran['status'], 'runner with budget runs' );
mobo_assert_same( false, get_option( 'mobo_core_upgrade_preflight_due_at' ), 'due marker cleared after a run' );
mobo_assert_same( false, $P::is_due(), 'fresh result => not due' );
$cached = get_option( 'mobo_core_upgrade_readiness' );
$cached['checkedAt'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 86401 );
update_option( 'mobo_core_upgrade_readiness', $cached, false );
mobo_assert_same( true, $P::is_due(), 'older than 24 h => due (daily)' );
reset_readiness();
mobo_assert_same( true, $P::is_due(), 'never ran and nothing scheduled => due' );

echo "M1: only web PHP computes a result\n";
foreach ( array( 'cli' => false, 'phpdbg' => false, 'embed' => false, 'cli-server' => false, 'fpm-fcgi' => true, 'apache2handler' => true, 'cgi-fcgi' => true, 'litespeed' => true ) as $sapi => $web ) {
	mobo_assert_same( $web, $P::is_web_sapi( $sapi ), "is_web_sapi({$sapi})" );
}
$GLOBALS['mobo_test_options'] = array( 'mobo_core_security_code' => 'Sec-Code_42', 'mobo_core_real_cron_last_hit_at' => time() );
$GLOBALS['mobo_test_cron']    = array();
$GLOBALS['mobo_test_posts']   = array();
$GLOBALS['wpdb']              = new Mobo_Test_Wpdb();
$GLOBALS['mobo_core_test_sapi'] = 'cli';
$queries = count( $GLOBALS['wpdb']->queries );
mobo_assert_same( false, $P::run( 'cron-web' ), 'CLI: run() refuses' );
mobo_assert_same( $queries, count( $GLOBALS['wpdb']->queries ), 'CLI: no probe statement' );
mobo_assert_same( array(), mobo_test_hidden_siblings(), 'CLI: no scratch dir' );
mobo_assert_same( false, get_option( 'mobo_core_upgrade_readiness', false ), 'CLI: nothing stored' );
mobo_assert_same( false, get_option( 'mobo_core_upgrade_preflight_last_attempt_at', false ), 'CLI: no attempt recorded' );
$busy = $P::run_on_demand( 'rest' );
mobo_assert( is_wp_error( $busy ), 'CLI on-demand (e.g. WP-CLI REST) computes nothing' );

$P::schedule_after_upgrade( true );
update_option( 'mobo_core_upgrade_preflight_due_at', time() - 1, false );
$r = $P::run_due( 'real-cron', microtime( true ) + 30 );
mobo_assert_same( 'loopback-requested', $r['status'], 'CLI cron with a due run asks web PHP via loopback' );
mobo_assert_same( 1, count( $GLOBALS['mobo_test_posts'] ), 'exactly one loopback POST' );
$post = $GLOBALS['mobo_test_posts'][0];
mobo_assert_same( 'http://example.test/wp-json/mobo-core/v1/upgrade/preflight', $post['url'], 'loopback targets the own /upgrade/preflight' );
mobo_assert_same( false, $post['args']['blocking'], 'loopback is non-blocking' );
mobo_assert( $post['args']['timeout'] <= 1, 'loopback has a short timeout' );
mobo_assert_same( 'Sec-Code_42', $post['args']['headers']['X-SEC'], 'authenticated with the stored X-SEC code (check_security)' );
mobo_assert_same( '1', $post['args']['headers']['X-Mobo-Preflight-Loopback'], 'marked as loopback' );
mobo_assert( false === strpos( json_encode( $r ), 'Sec-Code_42' ), 'the secret is not in the returned status' );
mobo_assert( absint( get_option( 'mobo_core_upgrade_preflight_due_at', 0 ) ) > 0, 'due marker kept for the next web chance' );
mobo_assert_same( false, get_option( 'mobo_core_upgrade_readiness', false ), 'still nothing stored from CLI' );
mobo_assert_same( 'loopback-throttled', $P::run_due( 'real-cron', 0.0 )['status'], 'second CLI tick within 10 min: no second loopback' );
mobo_assert_same( 1, count( $GLOBALS['mobo_test_posts'] ), 'still one loopback POST' );
update_option( 'mobo_core_upgrade_preflight_loopback_at', time() - 601, false );
$GLOBALS['mobo_test_options']['mobo_core_security_code'] = '';
mobo_assert_same( 'loopback-no-credential', $P::run_due( 'real-cron', 0.0 )['status'], 'no stored security code: no loopback' );
$GLOBALS['mobo_test_options']['mobo_core_security_code'] = 'Sec-Code_42';

$GLOBALS['mobo_core_test_sapi'] = 'fpm-fcgi';
$looped = $P::run_on_demand( 'loopback' );
mobo_assert( is_array( $looped ) && 'loopback' === $looped['runContext'] && 'fpm-fcgi' === $looped['sapi'], 'the loopback request runs in web PHP: sapi fpm-fcgi, runContext loopback' );
mobo_assert_same( false, get_option( 'mobo_core_upgrade_preflight_due_at', false ), 'due marker cleared by the web run' );
$GLOBALS['mobo_core_test_sapi'] = 'cli';
$cached = get_option( 'mobo_core_upgrade_readiness' );
$cached['checkedAt'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 90000 );
update_option( 'mobo_core_upgrade_readiness', $cached, false );
update_option( 'mobo_core_upgrade_preflight_loopback_at', time() - 601, false );
mobo_assert_same( 'loopback-requested', $P::run_due( 'real-cron', 0.0 )['status'], 'daily run from CLI: loopback again' );
$GLOBALS['mobo_core_test_sapi'] = 'apache2handler';
reset_readiness();
$r = $P::run_due( 'real-cron', microtime( true ) + 30 );
mobo_assert_same( 'cron-web', get_option( 'mobo_core_upgrade_readiness' )['runContext'], 'runner in web PHP: runContext cron-web' );
mobo_assert_same( 'apache2handler', get_option( 'mobo_core_upgrade_readiness' )['sapi'], 'sapi recorded' );
reset_readiness();
mobo_assert_same( 'rest', $P::run_on_demand( 'rest' )['runContext'], 'Backend call: runContext rest' );
$GLOBALS['mobo_core_test_sapi'] = 'fpm-fcgi';
$rest_src = file_get_contents( dirname( __DIR__, 2 ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-rest-controller.php' );
mobo_assert( false !== strpos( $rest_src, "get_header( 'X-Mobo-Preflight-Loopback' )" ) && false !== strpos( $rest_src, 'run_on_demand( $context )' ), 'REST handler passes the loopback context' );

echo "M2: back-off after an unfinished run\n";
reset_readiness();
delete_option( 'mobo_core_upgrade_preflight_due_at' );
$GLOBALS['mobo_core_test_fault'] = function ( $p ) { if ( 'check.before.disk_free' === $p ) { throw new RuntimeException( 'simulated kill' ); } };
$threw = false;
try { $P::run( 'cron-web' ); } catch ( RuntimeException $e ) { $threw = true; }
$GLOBALS['mobo_core_test_fault'] = null;
mobo_assert( $threw, 'a run dies half-way' );
mobo_assert_same( array(), Mobo_Core_Lock::$held, 'its lock is released' );
mobo_assert_same( array(), mobo_test_hidden_siblings(), 'its fs probe already cleaned up' );
mobo_assert( absint( get_option( 'mobo_core_upgrade_preflight_last_attempt_at', 0 ) ) >= time() - 2, 'last_attempt_at recorded at start' );
$left = $P::backoff_remaining();
mobo_assert( $left > 1790 && $left <= 1800, '30-minute back-off (' . $left . ' s left)' );
mobo_assert_same( false, $P::is_due(), 'not due during back-off' );
mobo_assert_same( array( 'status' => 'not-due' ), $P::run_due( 'real-cron', microtime( true ) + 30 ), 'runner does not retry during back-off' );
$od = $P::run_on_demand( 'rest' );
mobo_assert( is_wp_error( $od ) && $od->get_error_data()['retryAfter'] > 1700, 'on-demand during back-off: 423 with retryAfter' );
update_option( 'mobo_core_upgrade_preflight_last_attempt_at', time() - 1801, false );
mobo_assert_same( true, $P::is_due(), 'due again after 30 minutes' );
mobo_assert_same( 'ran', $P::run_due( 'real-cron', microtime( true ) + 30 )['status'], 'and it runs' );
mobo_assert_same( 0, $P::backoff_remaining(), 'a finished run clears the back-off' );

echo "M2: lease renewed between checks, barrier stops the run\n";
reset_readiness();
Mobo_Core_Lock::$renewals = 0;
$P::run( 'rest' );
mobo_assert_same( 18, Mobo_Core_Lock::$renewals, 'lease renewed before each of the 18 checks' );
mobo_assert( $P::LOCK_TTL <= 30 && $P::LOCK_TTL < 45, 'lease TTL (' . $P::LOCK_TTL . ' s) below the smallest effective drain timeout (45 s)' );
reset_readiness();
$GLOBALS['wpdb'] = new Mobo_Test_Wpdb();
$GLOBALS['mobo_core_test_fault'] = function ( $p ) { if ( 'check.before.db_privileges' === $p ) { Mobo_Core_Upgrade_Coordinator::$active = true; } };
$r = $P::run( 'cron-web' );
$GLOBALS['mobo_core_test_fault'] = null;
mobo_assert_same( false, $r, 'barrier activated mid-run: run stops' );
mobo_assert_same( array(), Mobo_Core_Lock::$held, 'barrier stop releases the preflight lock at once' );
mobo_assert_same( false, get_option( 'mobo_core_upgrade_readiness', false ), 'barrier stop stores nothing' );
mobo_assert_same( array(), mobo_test_hidden_siblings(), 'barrier stop: no scratch dir' );
mobo_assert_same( 0, count( $GLOBALS['wpdb']->writes() ), 'barrier stop: the DB probe never started' );
Mobo_Core_Upgrade_Coordinator::$active = false;
reset_readiness();
$GLOBALS['mobo_core_test_fault'] = function ( $p ) { if ( 'check.before.fs_direct' === $p ) { Mobo_Core_Lock::$held['upgrade_preflight'] = 'stolen'; } };
mobo_assert_same( false, $P::run( 'rest' ), 'lease lost mid-run: run stops' );
$GLOBALS['mobo_core_test_fault'] = null;
Mobo_Core_Lock::$held = array();

echo "M2: bounded COUNT on MariaDB and MySQL\n";
$db = new Mobo_Test_Wpdb();
$db->server_info = '10.6.18-MariaDB-log';
$P::count_mobo_postmeta_rows( $db );
mobo_assert( 0 === strpos( ltrim( end( $db->queries ) ), 'SET STATEMENT max_statement_time=20 FOR SELECT COUNT(*)' ), 'MariaDB: SET STATEMENT max_statement_time=20 FOR SELECT' );
$db = new Mobo_Test_Wpdb();
$db->server_info = '8.0.36';
$P::count_mobo_postmeta_rows( $db );
mobo_assert( 0 === strpos( ltrim( end( $db->queries ) ), 'SELECT /*+ MAX_EXECUTION_TIME(20000) */ COUNT(*)' ), 'MySQL: MAX_EXECUTION_TIME hint' );
$GLOBALS['wpdb'] = new Mobo_Test_Wpdb();
$GLOBALS['wpdb']->fail_on = array( '/COUNT\(\*\)/' => 'Query execution was interrupted (max_statement_time exceeded)' );
$m = new ReflectionMethod( $P, 'check_mobo_data_size' );
$m->setAccessible( true );
$c = $m->invoke( null );
mobo_assert( 'unknown' === $c['status'] && 'timeout' === $c['value'] && false !== strpos( $c['message'], 'exceeded 20 s' ), 'COUNT timeout => unknown with a message (' . $c['message'] . ')' );
$GLOBALS['wpdb']->fail_on = array( '/COUNT\(\*\)/' => 'Query execution was interrupted, maximum statement execution time exceeded' );
mobo_assert_same( 'timeout', $m->invoke( null )['value'], 'MySQL 3024 timeout recognised' );
$GLOBALS['wpdb']->fail_on = array( '/COUNT\(\*\)/' => 'Table is marked as crashed' );
$c = $m->invoke( null );
mobo_assert( 'unknown' === $c['status'] && '' === $c['value'] && false !== strpos( $c['message'], 'crashed' ), 'other COUNT error => unknown with the error' );
$GLOBALS['wpdb'] = new Mobo_Test_Wpdb();

echo "L3: probe folder names match the stale-sibling cleanup pattern\n";
$names = array();
$GLOBALS['mobo_core_test_fault'] = function ( $p ) use ( &$names ) { if ( 'rename_probe.delete' === $p ) { $names = array_merge( $names, mobo_test_hidden_siblings() ); } };
$P::probe_rename( WP_PLUGIN_DIR );
$GLOBALS['mobo_core_test_fault'] = null;
$cleanup_re = '/^\.mobo-core-(previous|incoming|restore|probe|new)-[0-9]{14}-[a-f0-9]{8}$/';
mobo_assert( 1 === count( $names ) && 1 === preg_match( $cleanup_re, $names[0] ), 'renamed probe dir matches the 10.34.78 cleanup pattern (' . implode( ',', $names ) . ')' );
$names = array();
$GLOBALS['mobo_core_test_fault'] = function ( $p ) use ( &$names ) { if ( 'rename_probe.rename' === $p ) { $names = array_merge( $names, mobo_test_hidden_siblings() ); } };
$P::probe_rename( WP_PLUGIN_DIR );
$GLOBALS['mobo_core_test_fault'] = null;
mobo_assert( 1 === count( $names ) && 1 === preg_match( $cleanup_re, $names[0] ), 'first probe dir matches the cleanup pattern' );
$old_empty = WP_PLUGIN_DIR . '/.mobo-core-probe-20260101000000-abcdef01';
$old_full  = WP_PLUGIN_DIR . '/.mobo-core-probe-20260101000000-abcdef02';
$fresh     = WP_PLUGIN_DIR . '/' . $P::probe_dir_name();
mkdir( $old_empty );
file_put_contents( $old_empty . '/probe.txt', 'x' );
mkdir( $old_full );
file_put_contents( $old_full . '/other.bin', 'keep' );
mkdir( $fresh );
touch( $old_empty, time() - 7200 );
touch( $old_full, time() - 7200 );
$m = new ReflectionMethod( $P, 'cleanup_stale_probe_dirs' );
$m->setAccessible( true );
$m->invoke( null, WP_PLUGIN_DIR );
mobo_assert( ! is_dir( $old_empty ), 'stale probe dir (only probe.txt, > 1 h) removed' );
mobo_assert( is_dir( $old_full ), 'a probe-named dir holding other files is never deleted' );
mobo_assert( is_dir( $fresh ), 'a fresh probe dir (another run in progress) is left alone' );
mobo_test_rmtree( $old_full );
mobo_test_rmtree( $fresh );

mobo_test_finish();
