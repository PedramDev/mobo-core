<?php
/**
 * uninstall.php removes the 10.33.68 readiness state, its cron event and the
 * probe's scratch table {prefix}mobo_preflight_probe (left by a killed run).
 *
 * Run: php tests-dev/probe-10.33.68/uninstall-test.php
 */

require __DIR__ . '/bootstrap.php';
define( 'WP_UNINSTALL_PLUGIN', 'mobo-core/mobo-core.php' );
$GLOBALS['mobo_test_cleared_hooks'] = array();
function wp_clear_scheduled_hook( $hook ) { $GLOBALS['mobo_test_cleared_hooks'][] = $hook; return 0; }
function esc_sql( $v ) { return addslashes( (string) $v ); }

$db = $GLOBALS['wpdb'];
$db->tables['wp_mobo_preflight_probe'] = true;
$db->tables['wp_mobo_product_map']     = true;
foreach ( array( 'mobo_core_upgrade_readiness', 'mobo_core_upgrade_preflight_due_at', 'mobo_core_upgrade_preflight_scheduled_for', 'mobo_core_upgrade_preflight_last_attempt_at', 'mobo_core_upgrade_preflight_last_finish_at', 'mobo_core_upgrade_preflight_loopback_at' ) as $o ) {
	update_option( $o, 1 );
}

require dirname( __DIR__, 2 ) . '/wp-content/plugins/mobo-core/uninstall.php';

mobo_assert( ! isset( $db->tables['wp_mobo_preflight_probe'] ), 'scratch table dropped' );
mobo_assert( isset( $db->tables['wp_mobo_product_map'] ), 'business tables are kept' );
foreach ( array( 'mobo_core_upgrade_readiness', 'mobo_core_upgrade_preflight_due_at', 'mobo_core_upgrade_preflight_scheduled_for', 'mobo_core_upgrade_preflight_last_attempt_at', 'mobo_core_upgrade_preflight_last_finish_at', 'mobo_core_upgrade_preflight_loopback_at' ) as $o ) {
	mobo_assert_same( false, get_option( $o, false ), "{$o} deleted" );
}
mobo_assert( in_array( 'mobo_core_upgrade_preflight_event', $GLOBALS['mobo_test_cleared_hooks'], true ), 'single cron event cleared' );
$drops = array_values( array_filter( $db->writes(), function ( $q ) { return 0 === stripos( ltrim( $q ), 'DROP' ); } ) );
mobo_assert_same( array( 'DROP TABLE IF EXISTS `wp_mobo_preflight_probe`' ), $drops, 'the only DROP is the scratch table' );

mobo_test_finish();
