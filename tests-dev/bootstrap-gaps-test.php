<?php
/**
 * Standalone test: batch G post-upgrade bootstrap gaps (10.33.x -> 10.34.77).
 *  G1 legacy Default Connection identity adoption + provisioning may overwrite it
 *  G2 bounded runtime foundation on admin/REST + one-time order catch-up classification
 *  G3 revenue-ledger backfill: runner-only, skips owned orders, one pass
 *  G4 legacy wp_options kept/mirrored for rollback; U6 legacy fallback before durable storage
 *  G5 32-bit PHP: read-only platform-unsupported routes
 *  G6 WP_DEBUG no longer relaxes Backend/package host checks; dead reset call fixed
 *
 * Run: php tests-dev/bootstrap-gaps-test.php   (no WordPress, no DB, no network; PHP 7.4+)
 */

require __DIR__ . '/stubs.php';

define( 'MOBO_CORE_VERSION', '10.34.77' );
define( 'WP_DEBUG', true ); // G6: must NOT relax anything by itself.
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['t_env'] = 'production';
function wp_get_environment_type() { return $GLOBALS['t_env']; }
function delete_option( $name ) { unset( $GLOBALS['mobo_test_options'][ $name ] ); return true; }
function add_action( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['t_actions'][ $tag ][] = $cb; return true; }
function current_user_can( $cap ) { return true; }
function wp_list_pluck( $list, $field ) { return array_map( function ( $r ) use ( $field ) { return is_array( $r ) ? ( $r[ $field ] ?? null ) : null; }, (array) $list ); }

class Fake_WPDB {
	public $prefix = 'wp_';
	public $options = 'wp_options';
	public $postmeta = 'wp_postmeta';
	public $last_error = '';
	public function prepare( $q, ...$a ) { return $q; }
	public function get_var( $q ) { return null; } // every SHOW TABLES -> missing
	public function get_row( $q, $o = null ) { return null; }
	public function get_results( $q, $o = null ) { return array(); }
	public function get_col( $q ) { return array(); }
	public function esc_like( $t ) { return $t; }
	public function query( $q ) { return 0; }
}
$GLOBALS['wpdb'] = new Fake_WPDB();

class WP_REST_Request_Stub {
	private $h;
	public function __construct( $h ) { $this->h = $h; }
	public function get_header( $k ) { return $this->h[ strtolower( $k ) ] ?? ''; }
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
$main = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/mobo-core.php';
require $inc . 'class-mobo-core-connection-repository.php';
require $inc . 'class-mobo-core-connection-settings.php';
require $inc . 'class-mobo-core-dependencies.php';
require $inc . 'class-mobo-core-post-upgrade-catchup.php';
require $inc . 'class-mobo-core-revenue-ledger.php';
$R = 'Mobo_Core_Connection_Repository';

echo "[G1] legacy Default Connection identity adoption\n";
mobo_assert_same( array(), $R::legacy_adoption_identity( false ), 'fresh install / finished upgrade: no adoption' );
$id = $R::legacy_adoption_identity( true );
mobo_assert_same( array( 'mobomobo', 'portal.ir', 'https://mobomobo.ir/' ), array( $id['source_key'], $id['provider_key'], $id['source_site_url'] ), '10.33.x identity = Backend provisioning profile (mobomobo / portal.ir / https://mobomobo.ir)' );
mobo_assert_same( array( 'IRT', 0, 'major', 1 ), array( $id['money_unit'], $id['money_fraction_digits'], $id['money_price_representation'], $id['money_contract_version'] ), '  money contract IRT/0/major/v1' );
update_option( 'mobo_core_checkout_mobo_site_url', 'https://shop.example-source.ir' );
mobo_assert_same( 'https://shop.example-source.ir/', $R::legacy_adoption_identity( true )['source_site_url'], '  the old checkout site URL option wins when it is a valid http(s) URL' );
update_option( 'mobo_core_checkout_mobo_site_url', 'javascript:alert(1)' );
mobo_assert_same( 'https://mobomobo.ir/', $R::legacy_adoption_identity( true )['source_site_url'], '  an invalid option falls back to the 10.33.67 default' );
update_option( 'mobo_core_db_version', '10.33.67' );
mobo_assert( $R::is_legacy_adoption_context(), '10.33.67 db version = adoption context' );
update_option( 'mobo_core_connection_binding_source_7', 'legacy_adopted' );
mobo_assert( $R::is_legacy_adopted( 7 ) && ! $R::is_legacy_adopted( 8 ), 'binding source marks only the adopted Connection' );
$src = (string) file_get_contents( $inc . 'class-mobo-core-connection-repository.php' );
mobo_assert( false !== strpos( $src, "WHERE id = %d AND is_default = 1 AND source_key = '' AND provider_key = '' AND money_contract_version = 0" ), 'adoption is a CAS on an empty Default row only (provisioning that won the race stays)' );
mobo_assert( false !== strpos( $src, "(%d = 1 OR source_key = '' OR BINARY source_key = BINARY %s)" ) && false !== strpos( $src, '$current_source = $legacy_adopted ?' ), 'signed provisioning may overwrite a legacy_adopted identity' );
mobo_assert( false !== strpos( $src, "self::BINDING_SOURCE_OPTION_PREFIX . absint( \$row['id'] ?? 0 ), 'provision'" ), '  and records bindingSource=provision afterwards' );
mobo_assert( false === strpos( substr( $src, strpos( $src, 'function adopt_legacy_identity' ), 2500 ), 'bind_current_site' ), 'adoption never touches the clone-guard site binding' );

echo "\n[G2] bounded foundation + one-time order catch-up\n";
$C = 'Mobo_Core_Post_Upgrade_Catchup';
$now = 1800000000;
$gap0 = $now - 4 * 86400;
mobo_assert_same( 'queue', $C::classify( $now - 3600, $now, true, false, $gap0 ), 'processing Mobo order from the gap, 1 h old -> queued for automatic submission' );
mobo_assert_same( 'review', $C::classify( $now - 2 * 86400, $now, true, false, $gap0 ), '  2 days old -> admin review, never auto-buy' );
mobo_assert_same( 'skip', $C::classify( $now - 40 * 86400, $now, true, false, $now - 50 * 86400 ), '  older than 30 days -> ignored' );
mobo_assert_same( 'skip', $C::classify( $now - 3600, $now, true, true ), '  already has a submit status -> untouched' );
mobo_assert_same( 'skip', $C::classify( $now - 3600, $now, false, false ), '  no Mobo item -> untouched' );
/* Live a3 finding: a gap checkout captured its Mobo item as "not Mobo" (no Custom Storage owner yet). */
$gap = $now - 600;
mobo_assert( true === $C::is_stale_gap_negative( 'yes', 'no', 0, $now - 300, $gap, true ), 'gap checkout captured "not Mobo" for a product that is Mobo-owned now -> re-resolved' );
mobo_assert( false === $C::is_stale_gap_negative( 'yes', 'no', 0, $now - 900, $gap, true ), '  negative captured BEFORE the gap (10.33.67) -> kept' );
mobo_assert( false === $C::is_stale_gap_negative( 'yes', 'no', 0, $now - 300, $gap, false ), '  product still not Mobo -> kept' );
mobo_assert( false === $C::is_stale_gap_negative( 'yes', 'yes', 1, $now - 300, $gap, true ), '  positive capture -> kept' );
mobo_assert( false === $C::is_stale_gap_negative( 'yes', 'no', 0, $now - 300, 0, true ), '  no gap marker (fresh install) -> kept' );
$cu_src = (string) file_get_contents( $inc . 'class-mobo-core-post-upgrade-catchup.php' );
mobo_assert( false !== strpos( $cu_src, "MOBO_CORE_VERSION === trim( (string) get_option( 'mobo_core_db_version', '' ) )" ), 'catch-up waits for the stamp (an order placed between a pre-stamp catch-up and the stamp was missed)' );
$main_src0 = (string) file_get_contents( $main );
mobo_assert( false !== strpos( $main_src0, "update_option( 'mobo_core_upgrade_gap_started_at', time(), false );" ) && false !== strpos( $main_src0, "if ( MOBO_CORE_VERSION !== \$current_db_version && '' !== \$current_db_version && ( false === get_option( 'mobo_core_upgrade_gap_started_at', false ) || MOBO_CORE_VERSION !== (string) get_option( 'mobo_core_upgrade_gap_version', '' ) ) ) {" ), 'gap start recorded on the first request of each upgrade, the mobo-cron.php bootstrap included (per target version; not on fresh installs)' );
$mig_src0 = (string) file_get_contents( $inc . 'class-mobo-core-migration.php' );
mobo_assert( false !== strpos( $mig_src0, "return MOBO_CORE_VERSION === trim( (string) get_option( 'mobo_core_db_version', '' ) )\n\t\t\t&& MOBO_CORE_VERSION !== (string) get_option( 'mobo_core_current_backup_done_version', '' )" ), 'U2 backup only on the first healthy (stamped) boot' );
$main_src = (string) file_get_contents( $main );
mobo_assert( false !== strpos( $main_src, "( \$mobo_admin_page || \$mobo_backend_rest ) && method_exists( 'Mobo_Core_Migration', 'ensure_runtime_foundation_bounded' )" ), 'admin pages and Backend REST routes build the Connection foundation before the first cron (audit L1: not shopper Store API)' );
$mig_src = (string) file_get_contents( $inc . 'class-mobo-core-migration.php' );
$fpos = strpos( $mig_src, 'function ensure_runtime_foundation_bounded' );
$fbody = substr( $mig_src, $fpos, 2600 );
mobo_assert( false !== $fpos && false !== strpos( $fbody, 'acquire_migration_request_lock()' ) && false !== strpos( $fbody, 'release_migration_request_lock( $token )' ) && false !== strpos( $fbody, 'pass_deadline' ), '  foundation runs under the migration mutex with a deadline' );
mobo_assert( false !== strpos( $fbody, 'migrate_103412_connection_foundation()' ) && false !== strpos( $fbody, 'migrate_103414_connection_ownership_once()' ) && false === strpos( $fbody, 'maybe_run()' ), '  only the 103412-103414 foundation steps, never the full pipeline' );

echo "\n[U5] collation-safe GUID joins (tracker #86)\n";
$guid_join = '/(BINARY\s+)?[a-z]+\.(product_guid|variant_guid|remote_guid)\s*=\s*(BINARY\s+)?[a-z]+\.(product_guid|variant_guid|remote_guid)/';
$binary_joins = 0; $plain_joins = array();
foreach ( glob( $inc . '*.php' ) as $f ) {
	if ( ! preg_match_all( $guid_join, (string) file_get_contents( $f ), $mm, PREG_SET_ORDER ) ) { continue; }
	foreach ( $mm as $m ) {
		if ( '' !== trim( $m[1] ) && '' !== trim( $m[3] ) ) { $binary_joins++; } else { $plain_joins[] = basename( $f ); }
	}
}
/* sync-health.php belongs to the revision batch (health reads, not on the stamp path). */
$plain_outside_owner = array_values( array_diff( $plain_joins, array( 'class-mobo-core-sync-health.php' ) ) );
mobo_assert( $binary_joins >= 10 && array() === $plain_outside_owner, 'every Map<->Custom GUID join on the promotion/reconcile/retirement (stamp) path compares BINARY (' . $binary_joins . ' joins; plain: ' . implode( ',', $plain_outside_owner ) . ')' );
foreach ( array( 'class-mobo-core-storage-promotion-gate.php', 'class-mobo-core-storage-reconciler.php', 'class-mobo-core-storage-operational-meta-retirement.php' ) as $f ) {
	mobo_assert( false !== strpos( (string) file_get_contents( $inc . $f ), 'BINARY ' ), '  ' . $f . ' uses BINARY GUID comparisons' );
}

echo "\n[G3] revenue-ledger backfill\n";
$L = 'Mobo_Core_Revenue_Ledger';
$sql_hpos = $L::backfill_candidate_sql( 'hpos', 'wp_wc_orders_meta' );
$sql_post = $L::backfill_candidate_sql( 'postmeta', '' );
mobo_assert( false !== strpos( $sql_hpos['select'], "NOT EXISTS (SELECT 1 FROM wp_wc_orders_meta o WHERE o.order_id=v.order_id AND o.meta_key='_mobo_revenue_connection_id'" ) && false !== strpos( $sql_post['select'], 'NOT EXISTS (SELECT 1 FROM wp_postmeta o' ), 'orders that already have an owner are skipped without being loaded (both phases)' );
$rpos = strpos( $mig_src, 'public static function run_deferred_repairs' );
$rbody = substr( $mig_src, $rpos, 2200 );
mobo_assert( false === strpos( $rbody, '->backfill_legacy_connection_ownership(' ), 'no backfill on storefront init (run_deferred_repairs)' );
mobo_assert( false !== strpos( $mig_src, "absint( get_option( 'mobo_core_103412_connection_migrated_at', 0 ) ) > 0" ) && false !== strpos( $mig_src, 'run_103477_revenue_ledger_backfill_step()' ), '  runner-only step, gated on the 103412 Connection foundation' );
$led_src = (string) file_get_contents( $inc . 'class-mobo-core-revenue-ledger.php' );
mobo_assert( false !== strpos( $led_src, "\$result['remaining']=0;" ) && false !== strpos( $led_src, "'complete-with-blocked'" ), '  one pass: blocked ids are reported, the pass is not restarted forever' );

echo "\n[G4/U6] legacy wp_options: kept for rollback, read before durable storage exists\n";
$S = 'Mobo_Core_Connection_Settings';
mobo_assert( true === $S::KEEP_LEGACY_OPTIONS, 'legacy wp_options copies are kept in this release' );
update_option( 'mobo_core_mobo_order_submission_enabled', '1' );
mobo_assert_same( '1', $S::get_option( 'mobo_core_mobo_order_submission_enabled', '0' ), 'no Connection Settings table yet: scoped read returns the 10.33.x value, not the default "0"' );
mobo_assert( $S::any_enabled_boolean( 'mobo_core_mobo_order_submission_enabled', '0' ), '  any_enabled_boolean() too (checkout validator registers on storefront)' );
mobo_assert_same( 'x', $S::legacy_fallback( 'mobo_core_missing_key', 'x', 0 ), '  missing legacy value -> caller default' );
$set_src = (string) file_get_contents( $inc . 'class-mobo-core-connection-settings.php' );
$retire = substr( $set_src, strpos( $set_src, 'public static function retire_legacy_options' ), 1800 );
mobo_assert( false !== strpos( $retire, 'if ( ! self::KEEP_LEGACY_OPTIONS ) {' ) && false !== strpos( $set_src, 'self::mirror_legacy_option( $id, $key, $value, false );' ), 'retirement no longer deletes them; Default writes are mirrored' );
/* Live upgrade regression (a3): a kept copy of heavy runtime state blocked the 10.33.93 cutover proof forever. */
mobo_assert( false === $S::legacy_mirror_allowed( 'mobo_core_address_mapping_data' ), 'address mapping data (heavy state, cutover-owned) is never kept/mirrored' );
mobo_assert( false === $S::legacy_mirror_allowed( 'mobo_core_mobo_order_recovery_123' ), 'order-recovery queue markers are never kept/mirrored' );
mobo_assert( true === $S::legacy_mirror_allowed( 'mobo_core_price_margin_percent' ) && true === $S::legacy_mirror_allowed( 'mobo_core_mobo_order_submission_enabled' ), 'configuration keys stay mirrored for rollback' );
$mig_src_g4 = (string) file_get_contents( $inc . 'class-mobo-core-migration.php' );
preg_match( '/\$fixed = array\((.*?)\);/s', $mig_src_g4, $fx );
$cutover_keys = isset( $fx[1] ) ? array_map( function ( $s ) { return trim( $s, " \t\n\r'" ); }, array_filter( array_map( 'trim', explode( ',', $fx[1] ) ) ) ) : array();
$kept_heavy = array_values( array_filter( $cutover_keys, function ( $k ) use ( $S ) { return '' !== $k && $S::is_scoped_key( $k ) && $S::legacy_mirror_allowed( $k ); } ) );
mobo_assert( count( $cutover_keys ) >= 8 && array() === $kept_heavy, 'no key the strict large-runtime cutover requires gone is kept by G4 (' . implode( ',', $kept_heavy ) . ')' );

echo "\n[G5] 32-bit PHP: read-only routes instead of 404\n";
$D = 'Mobo_Core_Dependencies';
$hp = $D::platform_unsupported_payload( '/health' );
$up = $D::platform_unsupported_payload( '/upgrade/status' );
mobo_assert( 'platform-unsupported' === $hp['status'] && array_key_exists( 'php64', $hp ) && '10.34.77' === $hp['pluginVersion'] && ! isset( $hp['upgradeAllowed'] ), 'health body: platform-unsupported, php64 flag, version, no secrets' );
mobo_assert( false === $up['upgradeAllowed'], 'upgrade/status body: upgradeAllowed=false' );
update_option( 'mobo_core_security_code', 'XSEC-123' );
mobo_assert( is_wp_error( $D::platform_route_permission( new WP_REST_Request_Stub( array() ) ) ), 'routes require X-SEC (none -> 401)' );
mobo_assert( is_wp_error( $D::platform_route_permission( new WP_REST_Request_Stub( array( 'x-sec' => 'wrong' ) ) ) ), '  wrong X-SEC -> 401' );
mobo_assert( true === $D::platform_route_permission( new WP_REST_Request_Stub( array( 'x-sec' => 'XSEC-123' ) ) ), '  legacy X-SEC accepted' );
mobo_assert( false !== strpos( $main_src, 'Mobo_Core_Dependencies::register_platform_unsupported_routes();' ), 'bootstrap registers them in the 32-bit branch' );

echo "\n[G6] WP_DEBUG does not relax host checks\n";
$GLOBALS['t_env'] = 'production';
mobo_assert( false === $R::local_backend_urls_allowed(), 'WP_DEBUG=true on a production site: local/private Backend URLs stay refused' );
$GLOBALS['t_env'] = 'local';
mobo_assert( true === $R::local_backend_urls_allowed(), '  explicit local environment type: allowed' );
$GLOBALS['t_env'] = 'production';
$upd_src = (string) file_get_contents( $inc . 'class-mobo-core-remote-updater.php' );
mobo_assert( false === strpos( $upd_src, "defined( 'WP_DEBUG' ) && WP_DEBUG && 'http' === \$scheme" ), 'package host check no longer trusts WP_DEBUG' );
$op_src = (string) file_get_contents( $inc . 'class-mobo-core-storage-operational-meta-retirement.php' );
mobo_assert( false === strpos( $op_src, "Mobo_Core_Storage_Primary_State_Read::reset_request_state()" ) && false !== strpos( $op_src, "Mobo_Core_Storage_Primary_State_Read::reset_request_cache();" ), 'non-existent reset_request_state() call replaced by reset_request_cache()' );
$cron_src = (string) file_get_contents( $inc . 'class-mobo-core-cron-runner.php' );
mobo_assert( false !== strpos( $cron_src, "if ( ! self::is_local_test_environment() ) {\n\t\t\treturn false;" ), 'test-only cron pause option is inert outside local hosts' );

mobo_finish();
