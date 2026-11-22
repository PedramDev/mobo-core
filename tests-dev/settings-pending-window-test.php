<?php
/**
 * Audit-2 G2: Connection settings while the settings contract (103413) is pending.
 * Loads the real Mobo_Core_Connection_Settings against an in-memory settings table
 * and wp_options, and checks:
 *   - a missing durable row reads the legacy 10.33.x value, not the code default;
 *   - writes in the window do not overwrite the legacy original (no mirror) and
 *     record the window start;
 *   - 103413 (migrate_legacy_options) replaces window rows with the legacy value,
 *     keeps rows written before the window, and consumes the window;
 *   - after the contract completes, reads/writes behave as before (mirror on);
 *   - the admin settings save refuses until runtime_foundation_ready();
 *   - kick pass selection (audit-2 G10).
 * Run: php tests-dev/settings-pending-window-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MOBO_CORE_CONNECTION_SETTINGS_CONTRACT_VERSION', '5' );
$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0;
function mobo_assert( $c, $l ) { if ( $c ) { $GLOBALS['t_pass']++; echo "  ok   - $l\n"; } else { $GLOBALS['t_fail']++; echo "  FAIL - $l\n"; } }
function absint( $v ) { return abs( (int) $v ); }
function maybe_serialize( $v ) { return ( is_array( $v ) || is_object( $v ) ) ? serialize( $v ) : $v; }
function maybe_unserialize( $v ) { if ( is_string( $v ) && preg_match( '/^(a|O|s|i|b):/', $v ) ) { $u = @unserialize( $v ); if ( false !== $u || 'b:0;' === $v ) { return $u; } } return $v; }
function current_time( $t, $gmt = 0 ) { return gmdate( 'Y-m-d H:i:s', $GLOBALS['t_now'] ); }
function time_now() { return $GLOBALS['t_now']; }
$GLOBALS['t_now'] = 1800000000;
$GLOBALS['t_opts'] = array();
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_opts'] ) ? $GLOBALS['t_opts'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_opts'][ $k ] = $v; return true; }
function add_option( $k, $v, $d = '', $a = null ) { if ( array_key_exists( $k, $GLOBALS['t_opts'] ) ) { return false; } $GLOBALS['t_opts'][ $k ] = $GLOBALS['t_now']; return true; }
function delete_option( $k ) { unset( $GLOBALS['t_opts'][ $k ] ); return true; }
function wp_cache_delete( $k, $g = '' ) { return true; }

final class Mobo_Core_Table_Cache { public static function exists( $t ) { return true; } }
final class Mobo_Core_Storage_Schema { public static function table_name( $n ) { return 'wp_mobo_' . $n; } }
final class Mobo_Core_Settings { public static function defaults() { return array( 'global_additional_percentage' => '0', 'mobo_core_price_rounding_step' => '0', 'mobo_core_mobo_order_submission_enabled' => '0' ); } }
final class Mobo_Core_Connection_Repository {
	public static function get_by_id( $id ) { return 1 === (int) $id ? array( 'id' => 1, 'is_default' => 1 ) : array( 'id' => (int) $id, 'is_default' => 0 ); }
	public static function get_default() { return array( 'id' => 1, 'is_default' => 1 ); }
	public static function list_enabled() { return array( self::get_default() ); }
}

/** In-memory wpdb: settings table rows [cid|key] => [value, updated_at]; wp_options from t_opts. */
final class Fake_WPDB {
	public $options = 'wp_options'; public $prefix = 'wp_'; public $last_error = ''; public $rows = array();
	public function prepare( $q, ...$a ) { if ( isset( $a[0] ) && is_array( $a[0] ) ) { $a = $a[0]; } $i = 0; return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $a ) { $v = $a[ $i++ ] ?? ''; return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'"; }, $q ); }
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	private function arg( $q, $n ) { preg_match_all( "/'((?:[^'\\\\]|\\\\.)*)'|\\b(\\d+)\\b/", $q, $m ); return $m; }
	public function get_var( $q ) {
		if ( preg_match( "/FROM wp_mobo_connection_settings WHERE connection_id ?= ?(\\d+) AND setting_key ?= ?'([^']*)'/", $q, $m ) ) {
			$r = $this->rows[ $m[1] . '|' . $m[2] ] ?? null;
			if ( null === $r ) { return null; }
			return false !== strpos( $q, 'SELECT id' ) ? '1' : $r[0];
		}
		if ( preg_match( "/FROM wp_options WHERE option_name = '([^']*)'/", $q, $m ) ) { return array_key_exists( $m[1], $GLOBALS['t_opts'] ) ? '1' : null; }
		return null;
	}
	public function get_row( $q, $o = null ) {
		if ( preg_match( "/FROM wp_mobo_connection_settings WHERE connection_id = (\\d+) AND setting_key = '([^']*)'/", $q, $m ) ) {
			$r = $this->rows[ $m[1] . '|' . $m[2] ] ?? null;
			return null === $r ? null : array( 'id' => 1, 'updated_at' => $r[1] );
		}
		return null;
	}
	public function get_col( $q ) { return array(); }
	public function query( $q ) {
		if ( preg_match( "/INSERT INTO wp_mobo_connection_settings .* VALUES \\((\\d+),'([^']*)','((?:[^'\\\\]|\\\\.)*)','([^']*)','([^']*)'\\)/s", $q, $m ) ) {
			$this->rows[ $m[1] . '|' . $m[2] ] = array( stripslashes( $m[3] ), $m[5] );
			return 1;
		}
		return 0;
	}
}
$GLOBALS['wpdb'] = new Fake_WPDB();
require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-connection-settings.php';
$S = 'Mobo_Core_Connection_Settings';
$scoped = array_keys( $S::scoped_keys() );
$k_markup = in_array( 'global_additional_percentage', $scoped, true ) ? 'global_additional_percentage' : $scoped[0];
$k_round  = in_array( 'mobo_core_price_rounding_step', $scoped, true ) ? 'mobo_core_price_rounding_step' : $scoped[1];

echo "[pure]\n";
$win = 1800000000;
mobo_assert( true === $S::prefer_legacy_over_window_row( gmdate( 'Y-m-d H:i:s', $win + 5 ), $win, true, true ), 'row written inside the window -> legacy wins' );
mobo_assert( false === $S::prefer_legacy_over_window_row( gmdate( 'Y-m-d H:i:s', $win - 600 ), $win, true, true ), 'row written before the window -> kept' );
mobo_assert( false === $S::prefer_legacy_over_window_row( gmdate( 'Y-m-d H:i:s', $win + 5 ), 0, true, true ), 'no window recorded -> kept' );
mobo_assert( false === $S::prefer_legacy_over_window_row( gmdate( 'Y-m-d H:i:s', $win + 5 ), $win, false, true ), 'no legacy row -> kept' );
mobo_assert( false === $S::prefer_legacy_over_window_row( gmdate( 'Y-m-d H:i:s', $win + 5 ), $win, true, false ), 'heavy runtime state key (not mirrored) -> kept' );

echo "\n[pending contract: 103412 done, 103413 not yet]\n";
$GLOBALS['t_opts'] = array( $k_markup => '35', $k_round => '1000', 'mobo_core_connection_settings_contract_version' => '4' );
mobo_assert( true === $S::contract_pending(), 'contract pending' );
mobo_assert( '35' === (string) $S::get( 1, $k_markup, '0' ), 'missing row reads the legacy 10.33 value (35), not the code default (0)' );
mobo_assert( '1000' === (string) $S::get_option( $k_round, '0', 1 ), '  via get_option() too' );
mobo_assert( '0' === (string) $S::get( 2, $k_markup, '0' ), '  a non-Default Connection never inherits the legacy value' );
/* A default written during the window (e.g. a save before the guard / any runtime write). */
$GLOBALS['t_now'] = $win + 10;
$S::clear_cache();
mobo_assert( true === $S::set( 1, $k_markup, '0' ), 'write in the window succeeds' );
mobo_assert( '35' === (string) $GLOBALS['t_opts'][ $k_markup ], '  ... but does NOT overwrite the legacy original (no mirror while pending)' );
mobo_assert( $win + 10 === (int) ( $GLOBALS['t_opts'][ $S::PENDING_WINDOW_OPTION ] ?? 0 ), '  ... and records the window start' );
/* A row written BEFORE the window (older durable value, e.g. previous contract revision). */
$GLOBALS['wpdb']->rows[ '1|' . $k_round ] = array( '500', gmdate( 'Y-m-d H:i:s', $win - 3600 ) );

echo "\n[103413 runs]\n";
$S::clear_cache();
mobo_assert( true === $S::migrate_legacy_options( 1 ), 'migrate_legacy_options succeeds' );
mobo_assert( '35' === (string) $GLOBALS['wpdb']->rows[ '1|' . $k_markup ][0], 'window row replaced by the legacy value (35): the real markup survives' );
mobo_assert( '500' === (string) $GLOBALS['wpdb']->rows[ '1|' . $k_round ][0], 'row written before the window kept (500)' );
mobo_assert( ! array_key_exists( $S::PENDING_WINDOW_OPTION, $GLOBALS['t_opts'] ), 'window consumed' );

echo "\n[contract complete]\n";
$GLOBALS['t_opts']['mobo_core_connection_settings_contract_version'] = '5';
$S::clear_cache();
mobo_assert( false === $S::contract_pending(), 'contract no longer pending' );
mobo_assert( true === $S::set( 1, $k_markup, '40' ) && '40' === (string) $GLOBALS['t_opts'][ $k_markup ], 'writes mirror to the legacy copy again (G4 rollback safety)' );
mobo_assert( ! array_key_exists( $S::PENDING_WINDOW_OPTION, $GLOBALS['t_opts'] ), 'no new window after completion' );
unset( $GLOBALS['wpdb']->rows[ '1|mobo_core_mobo_order_submission_enabled' ] );
$S::clear_cache();
$GLOBALS['t_opts']['mobo_core_mobo_order_submission_enabled'] = '1';
mobo_assert( 'dflt' === $S::get( 1, 'mobo_core_mobo_order_submission_enabled', 'dflt' ) || ! in_array( 'mobo_core_mobo_order_submission_enabled', $scoped, true ), 'after completion a missing row is a real "missing" (caller default), as before' );

echo "\n[wiring]\n";
$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
$admin = (string) file_get_contents( $inc . 'class-mobo-core-admin.php' );
$p = strpos( $admin, 'public function handle_save_settings' );
$body = substr( $admin, $p, 2600 );
mobo_assert( false !== strpos( $body, '! Mobo_Core_Migration::runtime_foundation_ready()' ) && false !== strpos( $body, 'هیچ تغییری ذخیره نشد' ) && strpos( $body, 'runtime_foundation_ready' ) < strpos( $body, 'validate_pricing_post' ), 'settings save refuses (Persian notice) before any write until the foundation is ready' );
require $inc . 'class-mobo-core-migration-kick.php';
$K = 'Mobo_Core_Migration_Kick';
mobo_assert( 'migration' === $K::decide_pass( true, false, true ), 'kick: runtime prerequisites missing -> migration-only pass' );
mobo_assert( 'runner' === $K::decide_pass( true, true, false ), 'kick: migration pending but runtime ready -> runner pass (migration share + queues)' );
mobo_assert( 'runner' === $K::decide_pass( false, true, true ), 'kick: stamped, queue/revisions pending -> runner pass (G10: drains without cron/loopback)' );
mobo_assert( 'none' === $K::decide_pass( false, true, false ), 'kick: nothing pending -> no work (complete)' );
$health = (string) file_get_contents( $inc . 'class-mobo-core-health-reporter.php' );
mobo_assert( false !== strpos( $health, "'revisionConvergence'   => class_exists( 'Mobo_Core_Migration_Kick' ) ? Mobo_Core_Migration_Kick::revision_convergence()" ), 'health reports desired/applied revision convergence' );
$live = substr( $health, strpos( $health, 'public static function live_recovery_fields()' ), 900 );
mobo_assert( false !== strpos( $live, "\$fields['revisionConvergence'] = Mobo_Core_Migration_Kick::revision_convergence();" ), '  ... live on cached /health snapshots too (overlay), not only on a full refresh' );

echo "\n" . $GLOBALS['t_pass'] . ' assertions passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
