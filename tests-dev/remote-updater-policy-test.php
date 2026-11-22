<?php
/**
 * Standalone tests: remote updater package-URL trust (http from the exact
 * Backend origin only), migration gate and /upgrade/apply refusal.
 *
 * Run: php tests-dev/remote-updater-policy-test.php
 * No WordPress, no network, no database (fake $wpdb).
 */

require __DIR__ . '/stubs.php';

define( 'MOBO_CORE_VERSION', '10.34.77' );
define( 'MOBO_CORE_PLUGIN_DIR', __DIR__ . '/__no_plugin_dir__/' );
define( 'DB_NAME', 'mobo_test' );

$GLOBALS['mobo_test_base_url'] = 'http://mobo.codeya.ir/';
$GLOBALS['mobo_test_security'] = 'SECRET-XSEC';

/* Fake repository: only what the updater consults. */
final class Mobo_Core_Connection_Repository {
	public static function get_runtime_base_url( $fallback = '' ) { return $GLOBALS['mobo_test_base_url']; }
	public static function get_runtime_value( $field, $fallback = '' ) {
		return 'security_code' === $field ? $GLOBALS['mobo_test_security'] : $fallback;
	}
	/* Mirrors the real G6 rule: only the explicit constant (or local env type) relaxes it, never WP_DEBUG. */
	public static function local_backend_urls_allowed() { return ! empty( $GLOBALS['mobo_test_allow_local'] ); }
}

final class Mobo_Core_Migration {
	const MIGRATION_LOCK_OPTION = 'mobo_core_migration_request_lock_v1';
}

class Mobo_Test_WPDB {
	public $prefix = 'wp_';
	public $options = 'wp_options';
	public $last_error = '';
	public $mysql_holder = null;
	public $lease = null;
	public function prepare( $query, ...$args ) {
		$i = 0;
		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $args ) {
			return "'" . addslashes( (string) ( $args[ $i++ ] ?? '' ) ) . "'";
		}, $query );
	}
	public function get_var( $sql ) {
		if ( false !== strpos( $sql, 'IS_USED_LOCK' ) ) {
			$expected = "'mobo_mig_" . substr( sha1( DB_NAME . '|wp_' ), 0, 40 ) . "'";
			return false !== strpos( $sql, $expected ) ? $this->mysql_holder : 'WRONG-LOCK-NAME';
		}
		if ( false !== strpos( $sql, 'mobo_core_migration_request_lock_v1' ) ) { return $this->lease; }
		return null;
	}
}
$GLOBALS['wpdb'] = new Mobo_Test_WPDB();

function wp_normalize_path( $p ) { return str_replace( '\\', '/', (string) $p ); }

require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-remote-updater.php';

$trusted = new ReflectionMethod( 'Mobo_Core_Remote_Updater', 'is_trusted_package_url' );
$trusted->setAccessible( true );
$is_trusted = function ( $url ) use ( $trusted ) { return $trusted->invoke( null, $url ); };

echo "package URL trust with an http Backend (no allowlist)\n";
$GLOBALS['mobo_test_base_url'] = 'http://mobo.codeya.ir/';
mobo_assert_same( true, $is_trusted( 'http://mobo.codeya.ir/api/plugin-packages/10.34.80/download' ), 'http package from the exact http Backend origin is trusted' );
mobo_assert_same( true, $is_trusted( 'http://MOBO.codeya.ir:80/api/plugin-packages/x' ), 'explicit default port / host case are the same origin' );
mobo_assert_same( false, $is_trusted( 'http://mobo.codeya.ir:8080/api/plugin-packages/x' ), 'different port rejected' );
mobo_assert_same( false, $is_trusted( 'http://evil.example/api/plugin-packages/x' ), 'other host rejected' );
mobo_assert_same( false, $is_trusted( 'http://sub.mobo.codeya.ir/api/plugin-packages/x' ), 'subdomain rejected' );
mobo_assert_same( false, $is_trusted( 'http://mobo.codeya.ir/downloads/x.zip' ), 'path without /api/plugin-packages/ rejected' );
mobo_assert_same( false, $is_trusted( 'https://mobo.codeya.ir/api/plugin-packages/x' ), 'https package is a different origin from the http Backend (exact origin rule unchanged)' );
mobo_assert_same( false, $is_trusted( 'http://user:pw@mobo.codeya.ir/api/plugin-packages/x' ), 'credentials in URL rejected' );
mobo_assert_same( false, $is_trusted( 'ftp://mobo.codeya.ir/api/plugin-packages/x' ), 'non-http(s) scheme rejected' );

echo "package URL trust with an https Backend\n";
$GLOBALS['mobo_test_base_url'] = 'https://mobo.codeya.ir/';
mobo_assert_same( true, $is_trusted( 'https://mobo.codeya.ir/api/plugin-packages/x' ), 'https package from https Backend still trusted' );
mobo_assert_same( false, $is_trusted( 'http://mobo.codeya.ir/api/plugin-packages/x' ), 'http package is NOT trusted when the Backend is https (no downgrade)' );

echo "package URL trust without a Backend URL\n";
$GLOBALS['mobo_test_base_url'] = '';
mobo_assert_same( false, $is_trusted( 'http://mobo.codeya.ir/api/plugin-packages/x' ), 'no Backend URL => nothing trusted' );

echo "administrator allowlist never widens plain http\n";
$GLOBALS['mobo_test_base_url'] = 'http://mobo.codeya.ir/';
$GLOBALS['mobo_test_options']['mobo_core_remote_update_allowed_hosts'] = 'cdn.example.com';
mobo_assert_same( true, $is_trusted( 'https://cdn.example.com/api/plugin-packages/x' ), 'https allowlisted host keeps working' );
mobo_assert_same( false, $is_trusted( 'http://cdn.example.com/api/plugin-packages/x' ), 'http allowlisted host still rejected' );
mobo_assert_same( true, $is_trusted( 'http://mobo.codeya.ir/api/plugin-packages/x' ), 'http exact Backend origin trusted even with an allowlist' );
unset( $GLOBALS['mobo_test_options']['mobo_core_remote_update_allowed_hosts'] );

echo "migration gate\n";
$wpdb = $GLOBALS['wpdb'];
$GLOBALS['mobo_test_options']['mobo_core_db_version'] = '10.34.77';
$gate = Mobo_Core_Remote_Updater::get_migration_gate_status();
mobo_assert( 'complete' === $gate['state'] && true === $gate['upgradeAllowed'] && false === $gate['inProgress'], 'db version current and no lock => complete' );
$GLOBALS['mobo_test_options']['mobo_core_db_version'] = '10.33.67';
$gate = Mobo_Core_Remote_Updater::get_migration_gate_status();
mobo_assert( 'pending' === $gate['state'] && false === $gate['upgradeAllowed'] && '10.33.67' === $gate['dbVersion'], 'db version behind => pending, not allowed' );
$GLOBALS['mobo_test_options']['mobo_core_db_version'] = '10.34.77';
$wpdb->mysql_holder = '4242';
$gate = Mobo_Core_Remote_Updater::get_migration_gate_status();
mobo_assert( 'running' === $gate['state'] && 'mysql' === $gate['lockKind'], 'GET_LOCK held (same name as Mobo_Core_Migration) => running' );
$wpdb->mysql_holder = null;
$wpdb->lease = json_encode( array( 'owner' => 'x', 'expiresAt' => time() + 60 ) );
$gate = Mobo_Core_Remote_Updater::get_migration_gate_status();
mobo_assert( 'running' === $gate['state'] && 'option' === $gate['lockKind'], 'live fallback option lease => running' );
$wpdb->lease = json_encode( array( 'owner' => 'x', 'expiresAt' => time() - 60 ) );
$gate = Mobo_Core_Remote_Updater::get_migration_gate_status();
mobo_assert( 'complete' === $gate['state'], 'expired fallback lease is ignored' );
$wpdb->lease = 'garbage';
$gate = Mobo_Core_Remote_Updater::get_migration_gate_status();
mobo_assert( 'running' === $gate['state'], 'undecodable lease fails closed (held)' );
$wpdb->lease = null;

echo "H2: stalled / blocked pending migration no longer blocks a hotfix\n";
$GLOBALS['mobo_test_options']['mobo_core_db_version'] = '10.33.67';
unset( $GLOBALS['mobo_test_options'][ Mobo_Core_Remote_Updater::MIGRATION_PROGRESS_OPTION ] );
$t0 = time();
$p = Mobo_Core_Remote_Updater::observe_migration_progress( $t0 );
mobo_assert( $t0 === $p['lastProgressAt'] && 0 === $p['stalledForSeconds'], 'first observation records progress time' );
$p = Mobo_Core_Remote_Updater::observe_migration_progress( $t0 + 600 );
mobo_assert( $t0 === $p['lastProgressAt'] && 600 === $p['stalledForSeconds'], 'unchanged fingerprint accumulates stall time' );
$gate = Mobo_Core_Remote_Updater::get_migration_gate_status();
mobo_assert( 'pending' === $gate['state'] && false === $gate['upgradeAllowed'], 'recent progress => still pending, refused' );
mobo_assert_same( true, Mobo_Core_Remote_Updater::migration_gate_refuses( $gate, false ), 'progressing pending migration refuses apply' );
$GLOBALS['mobo_test_options'][ Mobo_Core_Remote_Updater::MIGRATION_PROGRESS_OPTION ]['since'] = time() - 1801;
$gate = Mobo_Core_Remote_Updater::get_migration_gate_status();
mobo_assert( 'stalled' === $gate['state'] && true === $gate['stalled'] && true === $gate['upgradeAllowed'], 'no progress for 30 min and lock free => stalled, upgrade allowed' );
mobo_assert_same( false, Mobo_Core_Remote_Updater::migration_gate_refuses( $gate, false ), 'stalled migration does not refuse apply (no allowPendingMigration needed)' );
$wpdb->mysql_holder = '77';
$gate = Mobo_Core_Remote_Updater::get_migration_gate_status();
mobo_assert( 'running' === $gate['state'] && false === $gate['upgradeAllowed'] && false === $gate['stalled'], 'stalled but lock held (slice running) => running, refused' );
mobo_assert_same( true, Mobo_Core_Remote_Updater::migration_gate_refuses( $gate, true ), 'held lock refuses even with allowPendingMigration' );
$wpdb->mysql_holder = null;
$GLOBALS['mobo_test_options']['mobo_core_db_version'] = '10.34.10';
$gate = Mobo_Core_Remote_Updater::get_migration_gate_status();
mobo_assert( 'pending' === $gate['state'] && 0 === $gate['stalledForSeconds'], 'progress (db_version changed) resets the stall clock' );
$GLOBALS['mobo_test_options']['mobo_core_schema_last_error'] = 'CREATE command denied';
$gate = Mobo_Core_Remote_Updater::get_migration_gate_status();
mobo_assert( 'blocked' === $gate['state'] && 'schema-error' === $gate['blockedReason'] && true === $gate['upgradeAllowed'], 'blocked (schema error) with free lock => upgrade allowed immediately' );
unset( $GLOBALS['mobo_test_options']['mobo_core_schema_last_error'] );
mobo_assert_same( false, Mobo_Core_Remote_Updater::migration_gate_refuses( array( 'lockHeld' => false, 'dbVersionMatches' => false ), true ), 'explicit allowPendingMigration still honoured' );
mobo_assert_same( 1800, Mobo_Core_Remote_Updater::migration_stall_seconds(), 'default stall window is 30 minutes' );
unset( $GLOBALS['mobo_test_options'][ Mobo_Core_Remote_Updater::MIGRATION_PROGRESS_OPTION ] );

echo "/upgrade/apply refuses during migration (retryable 423)\n";
class Mobo_Test_Request {
	private $params;
	public function __construct( $params ) { $this->params = $params; }
	public function get_json_params() { return $this->params; }
}
function mobo_signed_apply_params( $extra = array() ) {
	$p = array(
		'deploymentId' => 'dep-1', 'targetVersion' => '10.34.80', 'expectedCurrentVersion' => '10.34.77',
		'packageUrl' => 'http://mobo.codeya.ir/api/plugin-packages/10.34.80/download',
		'packageSha256' => str_repeat( 'a', 64 ), 'downloadToken' => str_repeat( 'b', 40 ),
		'issuedAt' => time(), 'signatureVersion' => 1,
	);
	$canonical = implode( "\n", array( $p['deploymentId'], $p['expectedCurrentVersion'], $p['targetVersion'], $p['packageUrl'], $p['packageSha256'], $p['downloadToken'], (string) $p['issuedAt'] ) );
	$p['requestSignature'] = hash_hmac( 'sha256', $canonical, $GLOBALS['mobo_test_security'] );
	return array_merge( $p, $extra );
}
$GLOBALS['mobo_test_base_url'] = 'http://mobo.codeya.ir/';
$GLOBALS['mobo_test_options']['mobo_core_db_version'] = '10.33.67';
$result = Mobo_Core_Remote_Updater::apply( new Mobo_Test_Request( mobo_signed_apply_params() ) );
mobo_assert_error( 'mobo_core_upgrade_migration_in_progress', $result, 'signed http apply is refused while db version is behind' );
$data = is_wp_error( $result ) ? $result->get_error_data() : array();
mobo_assert( 423 === ( $data['status'] ?? 0 ) && ( $data['retryAfter'] ?? 0 ) > 0 && 'migration_in_progress' === ( $data['reason'] ?? '' ), 'refusal is 423 + retryAfter + reason=migration_in_progress' );

$GLOBALS['mobo_test_options']['mobo_core_db_version'] = '10.34.77';
$wpdb->mysql_holder = '99';
$result = Mobo_Core_Remote_Updater::apply( new Mobo_Test_Request( mobo_signed_apply_params( array( 'allowPendingMigration' => true ) ) ) );
mobo_assert_error( 'mobo_core_upgrade_migration_in_progress', $result, 'held migration lock refuses even with allowPendingMigration' );
$wpdb->mysql_holder = null;

$tampered = mobo_signed_apply_params();
$tampered['packageUrl'] = 'http://evil.example/api/plugin-packages/10.34.80/download';
$result = Mobo_Core_Remote_Updater::apply( new Mobo_Test_Request( $tampered ) );
mobo_assert_error( 'mobo_core_upgrade_signature_invalid', $result, 'HMAC signature still covers packageUrl' );

$GLOBALS['mobo_test_options']['mobo_core_db_version'] = '10.34.77';
$down = mobo_signed_apply_params();
$down['targetVersion'] = '10.34.70';
$canonical = implode( "\n", array( $down['deploymentId'], $down['expectedCurrentVersion'], $down['targetVersion'], $down['packageUrl'], $down['packageSha256'], $down['downloadToken'], (string) $down['issuedAt'] ) );
$down['requestSignature'] = hash_hmac( 'sha256', $canonical, $GLOBALS['mobo_test_security'] );
$result = Mobo_Core_Remote_Updater::apply( new Mobo_Test_Request( $down ) );
mobo_assert_error( 'mobo_core_upgrade_downgrade_rejected', $result, 'downgrade rejection unchanged' );

echo "\n[batch G U1/U2] swap safety, fix-forward\n";
$U = 'Mobo_Core_Remote_Updater';
foreach ( array( 'error_log', 'includes/error_log', '.user.ini', 'php_errorlog', 'error_log.1', 'assets/.DS_Store', 'Thumbs.db' ) as $benign ) {
	mobo_assert( true === $U::is_benign_untracked_file( $benign ), 'U2: benign untracked file tolerated: ' . $benign );
}
foreach ( array( 'evil.php', 'includes/shell.phtml', '.htaccess', 'x.phar', 'error_log.php', 'readme.txt', 'includes/new-class.inc', '../outside' ) as $bad ) {
	mobo_assert( false === $U::is_benign_untracked_file( $bad ), 'U2: still a tamper finding: ' . $bad );
}
/* Real tree: manifest-valid + benign leftover passes; an executable leftover fails. */
$tmp = sys_get_temp_dir() . '/mobo-u2-' . getmypid();
@mkdir( $tmp . '/includes', 0777, true );
file_put_contents( $tmp . '/mobo-core.php', "<?php\n/* Version: 10.34.77 */\n" );
file_put_contents( $tmp . '/includes/a.php', "<?php // a\n" );
$manifest = array( 'version' => '10.34.77', 'algorithm' => 'sha256', 'files' => array(
	'mobo-core.php'   => hash_file( 'sha256', $tmp . '/mobo-core.php' ),
	'includes/a.php'  => hash_file( 'sha256', $tmp . '/includes/a.php' ),
) );
file_put_contents( $tmp . '/mobo-core-manifest.json', json_encode( $manifest ) );
file_put_contents( $tmp . '/error_log', 'PHP Notice: something' );
$inspect = new ReflectionMethod( $U, 'inspect_manifest_root' );
$inspect->setAccessible( true );
$ok = $inspect->invoke( null, $tmp, '10.34.77' );
mobo_assert( is_array( $ok ) && array( 'error_log' ) === $ok['benignUntracked'], 'U2: a stray error_log no longer blocks the integrity check (and is reported)' );
file_put_contents( $tmp . '/includes/backdoor.php', '<?php system($_GET["c"]);' );
$bad = $inspect->invoke( null, $tmp, '10.34.77' );
mobo_assert( is_wp_error( $bad ) && 'mobo_core_upgrade_manifest_untracked_file' === $bad->get_error_code(), 'U2: an untracked PHP file is still rejected' );
@unlink( $tmp . '/includes/backdoor.php' );
file_put_contents( $tmp . '/includes/a.php', "<?php // tampered\n" );
$tampered = $inspect->invoke( null, $tmp, '10.34.77' );
mobo_assert( is_wp_error( $tampered ) && 'mobo_core_upgrade_manifest_hash_mismatch' === $tampered->get_error_code(), 'U2: a modified tracked file is still rejected' );
foreach ( array( '/includes/a.php', '/mobo-core.php', '/mobo-core-manifest.json', '/error_log' ) as $f ) { @unlink( $tmp . $f ); }
@rmdir( $tmp . '/includes' ); @rmdir( $tmp );
/* Preflight refuses before draining when the plugin directory cannot be swapped. */
$pre = new ReflectionMethod( $U, 'filesystem_preflight' );
$pre->setAccessible( true );
$refused = $pre->invoke( null );
mobo_assert( is_wp_error( $refused ) && 0 === strpos( $refused->get_error_code(), 'mobo_core_upgrade_filesystem_' ), 'U1: unwritable/missing plugin dir -> refused by the preflight (before draining)' );
$upd_src = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-remote-updater.php' );
mobo_assert( strpos( $upd_src, '$filesystem_preflight = self::filesystem_preflight();' ) < strpos( $upd_src, "self::update_status_stage( 'draining' );" ), 'U1: preflight runs before the drain stage' );
mobo_assert( false === strpos( $upd_src, '$destination_touched = true;' . "\n\t\t\t" . '$installed = self::install_package( $tmp_file );' ) && false !== strpos( $upd_src, '$installed = self::swap_install_from_staging( $staging_dir, $target_version, $destination_touched );' ), 'U1: destination_touched is set only at the real rename (swap), not before install' );
mobo_assert( false !== strpos( $upd_src, '$swapped = self::rename_swap( $incoming, $destination );' ) && false === strpos( $upd_src, "self::delete_tree( \$destination );\n\t\tif ( ! self::copy_tree( \$backup, \$destination ) )" ), 'U1: restore = verified copy + rename swap (no delete-then-copy of the live tree)' );
mobo_assert( false !== strpos( $upd_src, "'upgradeAllowed' => ( ! empty( \$build_integrity['ready'] ) || ! empty( \$rollback_integrity['ready'] ) )" ) && false !== strpos( $upd_src, "'filesystem'     => self::filesystem_status()," ), 'U1/U2: upgrade status exposes upgradeAllowed + filesystem method/owner' );

echo "\n[batch G G6] WP_DEBUG does not relax the package origin\n";
if ( ! defined( 'WP_DEBUG' ) ) { define( 'WP_DEBUG', true ); }
$GLOBALS['mobo_test_base_url'] = 'http://mobo.codeya.ir/';
update_option( 'mobo_core_remote_update_allowed_hosts', '' );
mobo_assert_same( false, $is_trusted( 'http://evil.example/api/plugin-packages/x' ), 'G6: WP_DEBUG on -> foreign http package host still rejected' );
mobo_assert_same( true, $is_trusted( 'http://mobo.codeya.ir/api/plugin-packages/x' ), 'G6: WP_DEBUG on -> exact Backend origin still works' );
mobo_assert( false === strpos( $upd_src, "defined( 'WP_DEBUG' ) && WP_DEBUG" ), 'G6: the updater no longer branches on WP_DEBUG' );

mobo_finish();
