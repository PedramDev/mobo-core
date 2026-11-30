<?php
/**
 * 10.33.68 rename-swap installer: the full /upgrade/apply path with real files.
 * Success installs the package; every failure path leaves the previous plugin
 * folder in place. The REST protocol (request, signature, response shape) is the
 * 10.33.67 one; /upgrade/status gains only the filesystem object.
 *
 * Run: php tests-dev/probe-10.33.68/updater-swap-test.php
 */

require __DIR__ . '/bootstrap.php';
mobo_test_load( 'class-mobo-core-upgrade-preflight.php' );
mobo_test_load( 'class-mobo-core-remote-updater.php' );

$LIVE    = untrailingslashit( MOBO_CORE_PLUGIN_DIR );
$FIXTURE = $GLOBALS['mobo_test_root'] . '/fixture';
$SEC     = 'TestSecurityCode-123';
$URL     = 'http://portal.test/api/plugin-packages/mobo-core-10.34.78.zip';

$REQUIRED = array(
	'includes/class-mobo-core-rest-controller.php',
	'includes/class-mobo-core-remote-updater.php',
	'includes/class-mobo-core-portal-request-signer.php',
	'includes/class-mobo-core-upgrade-coordinator.php',
	'includes/class-mobo-core-migration.php',
);

function build_tree( $dir, $version, $extra = array() ) {
	global $REQUIRED;
	mobo_test_rmtree( $dir );
	@mkdir( $dir . '/includes', 0777, true );
	file_put_contents( $dir . '/mobo-core.php', "<?php\n/**\n * Plugin Name: Mobo Core\n * Version: {$version}\n */\n" );
	foreach ( $REQUIRED as $rel ) {
		file_put_contents( $dir . '/' . $rel, "<?php // {$version} {$rel}\n" );
	}
	foreach ( $extra as $rel => $body ) {
		@mkdir( dirname( $dir . '/' . $rel ), 0777, true );
		file_put_contents( $dir . '/' . $rel, $body );
	}
	$files = array();
	foreach ( tree_files( $dir ) as $rel => $hash ) {
		$files[ $rel ] = $hash;
	}
	file_put_contents( $dir . '/mobo-core-manifest.json', json_encode( array( 'version' => $version, 'algorithm' => 'sha256', 'generatedAt' => gmdate( 'c' ), 'files' => $files ) ) );
}
function tree_files( $dir ) {
	$out = array();
	if ( ! is_dir( $dir ) ) { return $out; }
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) {
		$rel = ltrim( str_replace( '\\', '/', substr( $f->getPathname(), strlen( $dir ) ) ), '/' );
		if ( 'mobo-core-manifest.json' !== $rel ) { $out[ $rel ] = hash_file( 'sha256', $f->getPathname() ); }
	}
	ksort( $out );
	return $out;
}
function tree_print( $dir ) {
	$all = tree_files( $dir );
	if ( is_file( $dir . '/mobo-core-manifest.json' ) ) { $all['mobo-core-manifest.json'] = hash_file( 'sha256', $dir . '/mobo-core-manifest.json' ); }
	ksort( $all );
	return hash( 'sha256', json_encode( $all ) );
}
function build_zip( $src, $zip_file ) {
	@unlink( $zip_file );
	$zip = new ZipArchive();
	$zip->open( $zip_file, ZipArchive::CREATE );
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) {
		$rel = ltrim( str_replace( '\\', '/', substr( $f->getPathname(), strlen( $src ) ) ), '/' );
		$zip->addFile( $f->getPathname(), 'mobo-core/' . $rel );
	}
	$zip->close();
}
function make_request( $zip_file, $overrides = array() ) {
	global $SEC, $URL;
	$p = array(
		'deploymentId'           => 'dep-' . substr( md5( uniqid( '', true ) ), 0, 8 ),
		'targetVersion'          => '10.34.78',
		'expectedCurrentVersion' => '10.33.68',
		'packageUrl'             => $URL,
		'packageSha256'          => hash_file( 'sha256', $zip_file ),
		'signatureVersion'       => 1,
		'downloadToken'          => str_repeat( 'a', 40 ),
		'issuedAt'               => time(),
	);
	$p = array_merge( $p, $overrides );
	$canonical = implode( "\n", array( $p['deploymentId'], $p['expectedCurrentVersion'], $p['targetVersion'], $p['packageUrl'], $p['packageSha256'], $p['downloadToken'], (string) $p['issuedAt'] ) );
	$p['requestSignature'] = hash_hmac( 'sha256', $canonical, $SEC );
	return new WP_REST_Request( 'POST', '/mobo-core/v1/upgrade/apply', $p );
}
function reset_site() {
	global $LIVE, $SEC;
	build_tree( $LIVE, '10.33.68', array( 'assets/app.js' => 'console.log(1);' ) );
	mobo_test_rmtree( MOBO_CORE_DATA_DIR . 'upgrade-backups' );
	mobo_test_rmtree( MOBO_CORE_DATA_DIR . 'upgrade-staging' );
	foreach ( mobo_test_hidden_siblings() as $s ) { mobo_test_rmtree( WP_PLUGIN_DIR . '/' . $s ); }
	$GLOBALS['mobo_test_options'] = array(
		'mobo_core_security_code'               => $SEC,
		'mobo_core_token'                       => '12345678-1234-1234-1234-123456789abc',
		'mobo_core_remote_update_allowed_hosts' => 'portal.test',
	);
	$GLOBALS['mobo_core_test_rename'] = null;
	$GLOBALS['mobo_core_test_fault']  = null;
	Mobo_Core_Lock::$held = array();
	Mobo_Core_Upgrade_Coordinator::$active = false;
	Mobo_Core_Upgrade_Coordinator::$stages = array();
	Mobo_Core_Upgrade_Coordinator::$throw_on_stage = '';
	return tree_print( $LIVE );
}
function live_version() {
	global $LIVE;
	$c = @file_get_contents( $LIVE . '/mobo-core.php' );
	return is_string( $c ) && preg_match( '/Version:\s*([0-9.]+)/', $c, $m ) ? $m[1] : '';
}
function assert_untouched( $label, $original, $result ) {
	global $LIVE;
	mobo_assert( is_wp_error( $result ) && 'mobo_core_upgrade_failed' === $result->get_error_code() && 500 === $result->get_error_data()['status'], "{$label}: 10.33.67 failure shape (mobo_core_upgrade_failed, 500)" );
	mobo_assert_same( '10.33.68', live_version(), "{$label}: previous version still live" );
	mobo_assert_same( $original, tree_print( $LIVE ), "{$label}: previous folder byte-identical" );
	mobo_assert_same( array(), mobo_test_hidden_siblings(), "{$label}: no hidden sibling left" );
	mobo_assert( ! is_dir( MOBO_CORE_DATA_DIR . 'upgrade-staging/' ) || array( '.', '..' ) === scandir( MOBO_CORE_DATA_DIR . 'upgrade-staging/' ), "{$label}: staging cleaned" );
	mobo_assert_same( 'failed', get_option( Mobo_Core_Remote_Updater::STATUS_OPTION )['status'], "{$label}: status failed" );
	mobo_assert_same( array(), Mobo_Core_Lock::$held, "{$label}: upgrade lock released" );
	mobo_assert_same( false, Mobo_Core_Upgrade_Coordinator::$active, "{$label}: barrier released" );
}

/* Mobo_Core_Upgrade_Coordinator::$throw_on_stage simulates any failure after the swap. */

/* Target package. */
build_tree( $FIXTURE . '/src', '10.34.78', array( 'includes/class-mobo-core-new.php' => '<?php // new', 'assets/app.js' => 'console.log(2);' ) );
$ZIP = $FIXTURE . '/mobo-core-10.34.78.zip';
build_zip( $FIXTURE . '/src', $ZIP );
$GLOBALS['mobo_test_http_file'] = $ZIP;
$TARGET_PRINT = tree_print( $FIXTURE . '/src' );

echo "status: filesystem object, 10.33.67 keys kept\n";
reset_site();
$status = Mobo_Core_Remote_Updater::get_status();
foreach ( array( 'success', 'status', 'currentVersion', 'buildFingerprint', 'deploymentId', 'fromVersion', 'targetVersion', 'startedAt', 'completedAt', 'lastError', 'rollbackReady', 'upgradeBarrier' ) as $k ) {
	mobo_assert( array_key_exists( $k, $status ), "status keeps {$k}" );
}
mobo_assert_same( array( 'method', 'direct', 'fileOwnerMatch', 'pluginDirWritable' ), array_keys( $status['filesystem'] ), 'filesystem keys (10.34.78 shape)' );
mobo_assert_same( 'direct', $status['filesystem']['method'], 'filesystem.method' );
mobo_assert_same( true, $status['filesystem']['direct'], 'filesystem.direct' );
mobo_assert_same( true, $status['filesystem']['pluginDirWritable'], 'filesystem.pluginDirWritable' );
mobo_assert( null === $status['filesystem']['fileOwnerMatch'] || is_bool( $status['filesystem']['fileOwnerMatch'] ), 'filesystem.fileOwnerMatch bool|null' );
$GLOBALS['mobo_test_fs_method'] = 'ftpext';
mobo_assert_same( false, Mobo_Core_Remote_Updater::get_status()['filesystem']['direct'], 'non-direct method reported' );
unset( $GLOBALS['mobo_test_fs_method'] );

echo "success: swap installs the package\n";
$original = reset_site();
$kicks = Mobo_Core_Self_Runner::$kicks;
$result = Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) );
mobo_assert( is_array( $result ), 'apply succeeded' . ( is_wp_error( $result ) ? ' (' . $result->get_error_message() . ')' : '' ) );
mobo_assert_same( array( 'success', 'status', 'deploymentId', 'previousVersion', 'installedVersion', 'buildFingerprint', 'restartRequired', 'queuesResumable' ), is_array( $result ) ? array_keys( $result ) : array(), 'response shape unchanged' );
mobo_assert_same( '10.34.78', live_version(), 'target version live' );
mobo_assert_same( $TARGET_PRINT, tree_print( $LIVE ), 'live tree equals the package' );
mobo_assert_same( array(), mobo_test_hidden_siblings(), 'previous folder removed after verification, no sibling left' );
mobo_assert_same( $original, tree_print( MOBO_CORE_DATA_DIR . 'upgrade-backups/latest/mobo-core' ), 'copy backup of the previous version kept (rollbackReady)' );
mobo_assert_same( 'completed', get_option( Mobo_Core_Remote_Updater::STATUS_OPTION )['status'], 'status completed' );
mobo_assert_same( array( 'drained', 'backing-up', 'installing', 'verifying', 'completed' ), Mobo_Core_Upgrade_Coordinator::$stages, 'barrier stages unchanged' );
mobo_assert_same( $kicks + 1, Mobo_Core_Self_Runner::$kicks, 'self runner kicked after release (unchanged)' );

echo "failure before any change\n";
$original = reset_site();
$GLOBALS['mobo_test_http_file'] = '';
assert_untouched( 'download fails', $original, Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) ) );
$GLOBALS['mobo_test_http_file'] = $ZIP;

$original = reset_site();
$bad = $FIXTURE . '/bad.zip';
build_tree( $FIXTURE . '/badsrc', '10.34.78' );
file_put_contents( $FIXTURE . '/badsrc/includes/class-mobo-core-migration.php', '<?php // tampered' );
build_zip( $FIXTURE . '/badsrc', $bad );
$GLOBALS['mobo_test_http_file'] = $bad;
assert_untouched( 'manifest hash mismatch', $original, Mobo_Core_Remote_Updater::apply( make_request( $bad ) ) );
$GLOBALS['mobo_test_http_file'] = $ZIP;

$original = reset_site();
$GLOBALS['mobo_core_test_rename'] = function ( $from, $to ) { return false === strpos( $from, '.mobo-core-probe-' ); };
$r = Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) );
assert_untouched( 'filesystem preflight rename probe fails', $original, $r );
mobo_assert( false !== strpos( $r->get_error_message(), 'refused before any change' ), 'preflight message' );
mobo_assert( ! in_array( 'drained', Mobo_Core_Upgrade_Coordinator::$stages, true ), 'preflight failure happens before draining' );

$original = reset_site();
$GLOBALS['mobo_core_test_fault'] = function ( $p ) { if ( 'swap.before_copy' === $p ) { throw new RuntimeException( 'disk full while staging' ); } };
assert_untouched( 'staging copy throws', $original, Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) ) );

echo "failure during the swap\n";
$original = reset_site();
$GLOBALS['mobo_core_test_rename'] = function ( $from, $to ) use ( $LIVE ) { return ! ( $from === $LIVE && false !== strpos( $to, '.mobo-core-previous-' ) ); };
assert_untouched( 'live folder cannot be moved aside', $original, Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) ) );

$original = reset_site();
$GLOBALS['mobo_core_test_rename'] = function ( $from, $to ) { return false === strpos( $from, '.mobo-core-incoming-' ); };
assert_untouched( 'new folder cannot be moved in (aside renamed back)', $original, Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) ) );

$original = reset_site();
$GLOBALS['mobo_test_put_back_attempts'] = 0;
$GLOBALS['mobo_core_test_rename'] = function ( $from, $to ) use ( $LIVE ) {
	if ( false !== strpos( $from, '.mobo-core-incoming-' ) ) { return false; }
	if ( false !== strpos( $from, '.mobo-core-previous-' ) && $to === $LIVE ) {
		return ++$GLOBALS['mobo_test_put_back_attempts'] > 1; // first put-back fails, rollback retries
	}
	return true;
};
assert_untouched( 'move-in and first put-back fail, rollback renames back', $original, Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) ) );
mobo_assert_same( 2, $GLOBALS['mobo_test_put_back_attempts'], 'rollback retried the rename' );

echo "failure after the swap\n";
$original = reset_site();
Mobo_Core_Upgrade_Coordinator::$throw_on_stage = 'verifying';
$r = Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) );
assert_untouched( 'failure after swap: previous folder renamed back', $original, $r );
mobo_assert( false === strpos( $r->get_error_message(), 'Rollback failed' ), 'rollback reported as successful' );

$original = reset_site();
Mobo_Core_Upgrade_Coordinator::$throw_on_stage = 'verifying';
$GLOBALS['mobo_core_test_rename'] = function ( $from, $to ) use ( $LIVE ) { return ! ( false !== strpos( $from, '.mobo-core-previous-' ) && $to === $LIVE ); };
$r = Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) );
mobo_assert( is_wp_error( $r ) && 500 === $r->get_error_data()['status'], 'rename-back fails: failure shape' );
mobo_assert_same( '10.33.68', live_version(), 'rename-back fails: backup restored by rename' );
mobo_assert_same( $original, tree_print( $LIVE ), 'rename-back fails: restored folder byte-identical' );
$left = mobo_test_hidden_siblings();
mobo_assert( 1 === count( $left ) && 0 === strpos( $left[0], '.mobo-core-previous-' ), 'only the untouched previous copy is kept aside' );
mobo_assert_same( $original, tree_print( WP_PLUGIN_DIR . '/' . $left[0] ), 'kept previous copy is intact' );

$original = reset_site();
Mobo_Core_Upgrade_Coordinator::$throw_on_stage = 'verifying';
$GLOBALS['mobo_core_test_rename'] = function ( $from, $to ) use ( $LIVE ) {
	return ! ( $to === $LIVE && ( false !== strpos( $from, '.mobo-core-previous-' ) || false !== strpos( $from, '.mobo-core-restore-' ) ) );
};
$r = Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) );
mobo_assert( is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'Rollback failed' ), 'every rollback rename fails: reported' );
mobo_assert( is_file( $LIVE . '/mobo-core.php' ), 'every rollback rename fails: a plugin folder is still in place' );
$kept = array_values( array_filter( mobo_test_hidden_siblings(), function ( $s ) { return 0 === strpos( $s, '.mobo-core-previous-' ); } ) );
mobo_assert( 1 === count( $kept ) && $original === tree_print( WP_PLUGIN_DIR . '/' . $kept[0] ), 'every rollback rename fails: previous folder never deleted' );

echo "protocol guards unchanged\n";
$original = reset_site();
$req = make_request( $ZIP );
$params = $req->get_json_params();
$params['requestSignature'] = str_repeat( '0', 64 );
$r = Mobo_Core_Remote_Updater::apply( new WP_REST_Request( 'POST', '', $params ) );
mobo_assert( is_wp_error( $r ) && 'mobo_core_upgrade_signature_invalid' === $r->get_error_code() && 401 === $r->get_error_data()['status'], 'bad HMAC => 401 signature_invalid' );
$r = Mobo_Core_Remote_Updater::apply( make_request( $ZIP, array( 'expectedCurrentVersion' => '10.33.67' ) ) );
mobo_assert( is_wp_error( $r ) && 'mobo_core_upgrade_version_mismatch' === $r->get_error_code() && 409 === $r->get_error_data()['status'], 'wrong source version => 409' );
$r = Mobo_Core_Remote_Updater::apply( make_request( $ZIP, array( 'targetVersion' => '10.33.60' ) ) );
mobo_assert( is_wp_error( $r ) && 'mobo_core_upgrade_downgrade_rejected' === $r->get_error_code(), 'downgrade rejected' );
Mobo_Core_Lock::$held['remote_plugin_upgrade'] = 'other';
$r = Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) );
mobo_assert( is_wp_error( $r ) && 'mobo_core_upgrade_locked' === $r->get_error_code() && 423 === $r->get_error_data()['status'], 'held lock => 423' );
mobo_assert_same( $original, tree_print( $LIVE ), 'guards never touch files' );

echo "L3: updater probe names, L2: fileOwnerMatch\n";
$original = reset_site();
$seen = array();
$GLOBALS['mobo_core_test_rename'] = function ( $from, $to ) use ( &$seen ) { $seen[] = array( basename( $from ), basename( $to ) ); return true; };
Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) );
$GLOBALS['mobo_core_test_rename'] = null;
$cleanup_re = '/^\.mobo-core-(previous|incoming|restore|probe|new)-[0-9]{14}-[a-f0-9]{8}$/';
$probe_pair = array();
foreach ( $seen as $pair ) { if ( 0 === strpos( $pair[0], '.mobo-core-probe-' ) ) { $probe_pair = $pair; } }
mobo_assert( 2 === count( $probe_pair ) && 1 === preg_match( $cleanup_re, $probe_pair[0] ) && 1 === preg_match( $cleanup_re, $probe_pair[1] ) && $probe_pair[0] !== $probe_pair[1], 'preflight probe dir and its rename target both match the cleanup pattern (' . implode( ' -> ', $probe_pair ) . ')' );
$all_ok = true;
foreach ( $seen as $pair ) {
	foreach ( $pair as $name ) {
		$all_ok = $all_ok && ( 'mobo-core' === $name || 1 === preg_match( $cleanup_re, $name ) );
	}
}
mobo_assert( $all_ok, 'every hidden sibling the updater renames matches the cleanup pattern' );
reset_site();
if ( ! function_exists( 'posix_geteuid' ) ) {
	mobo_assert_same( null, Mobo_Core_Remote_Updater::filesystem_status()['fileOwnerMatch'], 'no posix: fileOwnerMatch null (no getmyuid fallback)' );
	function posix_geteuid() { return (int) fileowner( MOBO_CORE_PLUGIN_FILE ); }
	mobo_assert_same( true, Mobo_Core_Remote_Updater::filesystem_status()['fileOwnerMatch'], 'posix available and owner matches: true' );
}
$src = file_get_contents( dirname( __DIR__, 2 ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-remote-updater.php' );
mobo_assert( false === strpos( $src, 'getmyuid' ) && false !== strpos( $src, "self::can( 'posix_geteuid' )" ), 'filesystem_status gates posix_geteuid through can()' );

echo "B3: no incoming copy left after a failure past the aside rename\n";
foreach ( array( 'swap.before_incoming', 'swap.before_aside' ) as $point ) {
	$original = reset_site();
	$GLOBALS['mobo_core_test_fault'] = function ( $p ) use ( $point ) { if ( $point === $p ) { throw new RuntimeException( 'killed at ' . $p ); } };
	assert_untouched( "throw at {$point}", $original, Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) ) );
}

$original = reset_site();
$GLOBALS['mobo_core_test_fault']  = function ( $p ) { if ( 'swap.before_incoming' === $p ) { throw new RuntimeException( 'killed' ); } };
$GLOBALS['mobo_core_test_rename'] = function ( $from, $to ) use ( $LIVE ) { return ! ( false !== strpos( $from, '.mobo-core-previous-' ) && $to === $LIVE ); };
$r = Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) );
$GLOBALS['mobo_core_test_fault'] = $GLOBALS['mobo_core_test_rename'] = null;
mobo_assert_same( '10.33.68', live_version(), 'rename-back fails: previous version restored from the backup' );
mobo_assert_same( $original, tree_print( $LIVE ), 'restored folder byte-identical' );
$left = mobo_test_hidden_siblings();
$incoming = array_values( array_filter( $left, function ( $s ) { return 0 === strpos( $s, '.mobo-core-incoming-' ); } ) );
$previous = array_values( array_filter( $left, function ( $s ) { return 0 === strpos( $s, '.mobo-core-previous-' ); } ) );
mobo_assert( 1 === count( $incoming ), 'previous tree not confirmed back by rename: incoming copy is not deleted' );
mobo_assert( 1 === count( $previous ) && $original === tree_print( WP_PLUGIN_DIR . '/' . $previous[0] ), 'untouched previous copy kept' );

echo "B3: stale incoming cleanup\n";
mobo_assert_same( 0, Mobo_Core_Remote_Updater::cleanup_stale_siblings(), 'fresh (< 1 h) incoming copy is left alone' );
$inc_dir  = WP_PLUGIN_DIR . '/' . $incoming[0];
$prev_dir = WP_PLUGIN_DIR . '/' . $previous[0];
touch( $inc_dir, time() - 7200 );
touch( $prev_dir, time() - 7200 );
$odd = WP_PLUGIN_DIR . '/.mobo-core-incoming-not-ours';
mkdir( $odd );
touch( $odd, time() - 7200 );
Mobo_Core_Lock::$held['remote_plugin_upgrade'] = 'other-request';
mobo_assert_same( 0, Mobo_Core_Remote_Updater::cleanup_stale_siblings(), 'another request holds the upgrade lock: nothing removed' );
unset( Mobo_Core_Lock::$held['remote_plugin_upgrade'] );
Mobo_Core_Upgrade_Coordinator::$active = true;
mobo_assert_same( 0, Mobo_Core_Remote_Updater::cleanup_stale_siblings(), 'upgrade barrier active: nothing removed' );
Mobo_Core_Upgrade_Coordinator::$active = false;
$moved_live = WP_PLUGIN_DIR . '/live-away';
rename( $LIVE, $moved_live );
mobo_assert_same( 0, Mobo_Core_Remote_Updater::cleanup_stale_siblings(), 'live folder missing: nothing removed' );
mobo_assert( is_dir( $inc_dir ) && is_dir( $prev_dir ), 'live folder missing: incoming and previous both kept' );
rename( $moved_live, $LIVE );
mobo_assert_same( 1, Mobo_Core_Remote_Updater::cleanup_stale_siblings(), 'old incoming copy removed' );
mobo_assert( ! is_dir( $inc_dir ), 'incoming copy gone' );
mobo_assert( is_dir( $prev_dir ) && $original === tree_print( $prev_dir ), '.mobo-core-previous-* is never touched' );
mobo_assert( is_dir( $odd ), 'a non-matching name is never touched' );
mobo_assert_same( $original, tree_print( $LIVE ), 'live folder untouched by the cleanup' );
mobo_test_rmtree( $odd );

echo "B3: apply() and the preflight run the cleanup\n";
$original = reset_site();
$stale = WP_PLUGIN_DIR . '/.mobo-core-incoming-20260101000000-0badc0de';
mkdir( $stale . '/includes', 0777, true );
file_put_contents( $stale . '/mobo-core.php', 'x' );
touch( $stale, time() - 7200 );
$r = Mobo_Core_Remote_Updater::apply( make_request( $ZIP ) );
mobo_assert( is_array( $r ) && ! is_dir( $stale ), 'apply() removes an old incoming copy before installing' );
mobo_assert_same( array(), mobo_test_hidden_siblings(), 'nothing left after the install' );
$original = reset_site();
mkdir( $stale );
touch( $stale, time() - 7200 );
$GLOBALS['wpdb'] = new Mobo_Test_Wpdb();
$GLOBALS['mobo_core_test_sapi'] = 'fpm-fcgi';
Mobo_Core_Upgrade_Preflight::run( 'rest' );
mobo_assert( ! is_dir( $stale ), 'the readiness run removes an old incoming copy' );
mobo_assert_same( $original, tree_print( $LIVE ), 'readiness run leaves the live folder alone' );

mobo_test_finish();
