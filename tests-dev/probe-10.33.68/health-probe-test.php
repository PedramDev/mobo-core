<?php
/**
 * 10.33.68 health reporting: phpIntSize / capabilities / upgradeReadiness are
 * added (live report and cached snapshots), /health never runs the probes and
 * only requests a run when the cache is missing or older than 26 h.
 *
 * Run: php tests-dev/probe-10.33.68/health-probe-test.php
 */

require __DIR__ . '/bootstrap.php';
mobo_test_load( 'class-mobo-core-upgrade-preflight.php' );
mobo_test_load( 'class-mobo-core-health-reporter.php' );
mobo_test_load( 'class-mobo-core-health-read-cache.php' );

$plugin = dirname( __DIR__, 2 ) . '/wp-content/plugins/mobo-core/';
$db     = $GLOBALS['wpdb'];

function probe_activity() {
	return array( count( $GLOBALS['wpdb']->queries ), mobo_test_hidden_siblings() );
}

echo "never ran\n";
$before = probe_activity();
$fields = Mobo_Core_Health_Reporter::upgrade_preflight_fields();
mobo_assert_same( array( 'phpIntSize', 'capabilities', 'upgradeReadiness' ), array_keys( $fields ), 'the three top-level fields' );
mobo_assert_same( PHP_INT_SIZE, $fields['phpIntSize'], 'phpIntSize' );
mobo_assert_same( array( 'upgradePreflightV1' => true, 'safeSwapInstallV1' => true ), $fields['capabilities'], 'capabilities' );
mobo_assert_same( null, $fields['upgradeReadiness'], 'upgradeReadiness is null before the first run' );
mobo_assert_same( $before, probe_activity(), 'no DB statement, no scratch dir' );
mobo_assert( absint( get_option( 'mobo_core_upgrade_preflight_due_at', 0 ) ) >= time() - 2, 'a run was requested' );
mobo_assert_same( 1, count( $GLOBALS['mobo_test_cron'] ), 'single cron event scheduled' );
$fields = Mobo_Core_Health_Reporter::upgrade_preflight_fields();
mobo_assert_same( 1, count( $GLOBALS['mobo_test_cron'] ), 'repeated /health does not add events' );
mobo_assert_same( false, get_option( 'mobo_core_upgrade_readiness', false ), 'health never wrote a readiness result' );

echo "fresh cache\n";
$cached = array(
	'schema' => 1, 'pluginVersion' => '10.33.68', 'targetSeries' => '10.34',
	'checkedAt' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 3600 ), 'durationMs' => 840, 'verdict' => 'ready',
	'checks' => array( array( 'id' => 'php_64bit', 'status' => 'pass', 'value' => '8', 'required' => '8', 'message' => 'PHP is 64-bit' ) ),
);
$GLOBALS['mobo_test_options'] = array( 'mobo_core_upgrade_readiness' => $cached );
$GLOBALS['mobo_test_cron']    = array();
$before = probe_activity();
$fields = Mobo_Core_Health_Reporter::upgrade_preflight_fields();
mobo_assert_same( $cached, $fields['upgradeReadiness'], 'cached object is returned as is' );
mobo_assert_same( false, get_option( 'mobo_core_upgrade_preflight_due_at', false ), '1 h old: no run requested' );
mobo_assert_same( array(), $GLOBALS['mobo_test_cron'], '1 h old: no event' );
mobo_assert_same( $before, probe_activity(), 'no probe' );

echo "stale cache (27 h)\n";
$cached['checkedAt'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 27 * 3600 );
update_option( 'mobo_core_upgrade_readiness', $cached, false );
$fields = Mobo_Core_Health_Reporter::upgrade_preflight_fields();
mobo_assert_same( $cached, $fields['upgradeReadiness'], 'stale object still reported' );
mobo_assert( absint( get_option( 'mobo_core_upgrade_preflight_due_at', 0 ) ) > 0, 'older than 26 h: run requested' );
mobo_assert_same( 1, count( $GLOBALS['mobo_test_cron'] ), 'older than 26 h: event scheduled' );
mobo_assert_same( $before, probe_activity(), 'still no probe from /health' );
$cached['checkedAt'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 25 * 3600 );
$GLOBALS['mobo_test_options'] = array( 'mobo_core_upgrade_readiness' => $cached );
$GLOBALS['mobo_test_cron']    = array();
Mobo_Core_Health_Reporter::upgrade_preflight_fields();
mobo_assert_same( false, get_option( 'mobo_core_upgrade_preflight_due_at', false ), '25 h old: no request from /health' );

echo "cached health snapshot carries the fields\n";
$GLOBALS['mobo_test_options'][ Mobo_Core_Health_Read_Cache::REST_SNAPSHOT_OPTION ] = array(
	'schemaVersion' => 2,
	'generatedAt'   => time() - 10,
	'status'        => 200,
	'headers'       => array(),
	'body'          => array( 'success' => true, 'status' => 'ok', 'pluginVersion' => '10.33.67', 'data' => array( 'pluginVersion' => '10.33.67' ) ),
);
$response = Mobo_Core_Health_Read_Cache::serve_health_snapshot( null, new WP_REST_Request( 'GET', '/mobo-core/v1/health' ), '/mobo-core/v1/health', null );
mobo_assert( $response instanceof WP_REST_Response, 'snapshot served' );
$body = $response->get_data();
mobo_assert_same( $cached, $body['upgradeReadiness'], 'top-level upgradeReadiness from the current cache' );
mobo_assert_same( $cached, $body['data']['upgradeReadiness'], 'data.upgradeReadiness too' );
mobo_assert_same( PHP_INT_SIZE, $body['phpIntSize'], 'top-level phpIntSize' );
mobo_assert_same( true, $body['data']['capabilities']['safeSwapInstallV1'], 'data.capabilities' );
mobo_assert_same( '10.33.67', $body['pluginVersion'], 'the rest of the snapshot is untouched' );
mobo_assert_same( $before, probe_activity(), 'serving a snapshot runs no probe' );
$post = Mobo_Core_Health_Read_Cache::serve_health_snapshot( null, new WP_REST_Request( 'POST', '/mobo-core/v1/upgrade/preflight' ), '', null );
mobo_assert_same( null, $post, 'the preflight route is never answered from the health snapshot' );

echo "wiring (source)\n";
$reporter = file_get_contents( $plugin . 'includes/class-mobo-core-health-reporter.php' );
mobo_assert_same( 2, substr_count( $reporter, ') + self::upgrade_preflight_fields();' ), 'build_report and get_local_status both append the fields' );
mobo_assert( false === strpos( $reporter, 'Mobo_Core_Upgrade_Preflight::run' ), 'the reporter never calls a run' );
$rest = file_get_contents( $plugin . 'includes/class-mobo-core-rest-controller.php' );
mobo_assert( 1 === preg_match( "#'/upgrade/preflight',\s*array\(\s*'methods'\s*=> 'POST',\s*'callback'\s*=> array\( \\\$this, 'run_upgrade_preflight' \),\s*'permission_callback' => array\( \\\$this, 'check_security' \)#", $rest ), 'POST /upgrade/preflight uses check_security' );
mobo_assert( 1 === preg_match( "#public function get_health\( \\\$request \) \{\s*\\\$reporter = new Mobo_Core_Health_Reporter\(\);\s*return rest_ensure_response\( \\\$reporter->get_local_status\(\) \);#", $rest ), '/health handler unchanged (cache read only)' );
$runner = file_get_contents( $plugin . 'includes/class-mobo-core-cron-runner.php' );
mobo_assert( false !== strpos( $runner, "Mobo_Core_Upgrade_Preflight::run_due( 'real-cron', \$deadline )" ), 'real-cron runner drives due runs with its deadline' );
$main = file_get_contents( $plugin . 'mobo-core.php' );
mobo_assert( false !== strpos( $main, "add_action( 'mobo_core_upgrade_preflight_event', array( 'Mobo_Core_Upgrade_Preflight', 'handle_cron_event' ) );" ), 'single cron event hook registered' );
mobo_assert( false !== strpos( $main, 'Mobo_Core_Upgrade_Preflight::schedule_after_upgrade( true );' ), 'activation schedules a run' );
mobo_assert( 1 === preg_match( '/Mobo_Core_Migration::maybe_run\(\);\s*\/\*[^*]*\*\/\s*try \{\s*Mobo_Core_Upgrade_Preflight::schedule_after_upgrade\(\);/', $main ), 'version change schedules a run' );

mobo_test_finish();
