<?php
/**
 * #97 (merge-1122): every give-up point records a Mobo_Core_Problem_Report item
 * and resolves it when the condition clears. Covers Mobo_Core_Problem_Wiring
 * (direct points, site conditions, throttle) with a recording registry stub, and
 * the source wiring of each point, the crash-reclaim hook (#4), the pre-stamp
 * legacy owner fallback of the checkout validator (#65) and the BINARY GUID joins
 * of Sync Health (#86).
 *
 * Run: php tests-dev/problem-wiring-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['t_options'] = array();
$GLOBALS['t_calls']   = array();

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function get_post_type( $id ) { return 77 === (int) $id ? 'product_variation' : 'product'; }

final class Mobo_Core_Problem_Report {
	public static function record( $code, $args = array() ) { $GLOBALS['t_calls'][] = array( 'record', $code, $args ); return 'id'; }
	public static function resolve( $code, $key, $cid = 0 ) { $GLOBALS['t_calls'][] = array( 'resolve', $code, (string) $key ); return 1; }
	public static function open_items( $limit = 100 ) { return array(); }
}

require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-problem-wiring.php';

$failures = 0;
function check( $cond, $label ) {
	global $failures;
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $cond ) {
		$failures++;
	}
}
function calls() { $c = $GLOBALS['t_calls']; $GLOBALS['t_calls'] = array(); return $c; }
function has_call( $calls, $type, $code, $key = null ) {
	foreach ( $calls as $c ) {
		if ( $c[0] === $type && $c[1] === $code && ( null === $key || ( 'resolve' === $type ? $c[2] === (string) $key : ( ( $c[2]['remote_guid'] ?? '' ) === $key || ( $c[2]['object_id'] ?? '' ) === (string) $key ) ) ) ) {
			return true;
		}
	}
	return false;
}

$W = 'Mobo_Core_Problem_Wiring';
$G = '11111111-2222-3333-4444-555555555555';

// --- direct points record with the right code / object, and resolve on recovery
$W::terminal_webhook( $G, 42, 'UpdateVariant', 'Webhook event expired.' );
$c = calls();
check( has_call( $c, 'record', 'webhook_event_terminal', $G ) && 'queue' === $c[0][2]['scope'] && '42' === $c[0][2]['object_id'], 'terminal webhook: webhook_event_terminal (queue, product GUID + id)' );
$W::awaiting_timeout( $G, 42 );
check( has_call( calls(), 'record', 'awaiting_variants_timeout', '42' ), 'R1 timeout: awaiting_variants_timeout' );
$W::awaiting_released( 42 );
check( has_call( calls(), 'resolve', 'awaiting_variants_timeout', '42' ), 'R1: resolved on release' );
$W::absence_held( $G, 'variants' );
$c = calls();
check( has_call( $c, 'record', 'variant_absence_unconfirmed', $G ) && 'info' === $c[0][2]['severity'], 'absence hold: variant_absence_unconfirmed (info)' );
$W::absence_cleared( $G );
check( has_call( calls(), 'resolve', 'variant_absence_unconfirmed', $G ), 'absence: resolved when cleared / confirmed' );
$W::inherited_run_frozen( array( array( 'guid' => $G, 'productId' => 42 ), array( 'guid' => 'g2', 'productId' => 0 ) ), 'frozen at X' );
$c = calls();
check( 2 === count( $c ) && has_call( $c, 'record', 'inherited_run_frozen', $G ) && has_call( $c, 'record', 'inherited_run_frozen', 'g2' ) && false !== strpos( $c[0][2]['detail'], 'frozen at X' ), 'inherited run: inherited_run_frozen per product with the last error' );
$W::product_recovered( $G, 42 );
$c = calls();
check( has_call( $c, 'resolve', 'webhook_event_terminal', $G ) && has_call( $c, 'resolve', 'inherited_run_frozen', '42' ) && has_call( $c, 'resolve', 'variant_absence_unconfirmed', $G ), 'recovered product resolves terminal / inherited / absence items' );
$W::quarantine_marked( 77, 'identity_owned_by_other_object', '#12' );
$c = calls();
check( has_call( $c, 'record', 'migration_object_quarantined', '77' ) && 'variation' === $c[0][2]['object_type'] && 'migration' === $c[0][2]['scope'], 'quarantine mark: migration_object_quarantined' );
$W::quarantine_released( 77 );
check( has_call( calls(), 'resolve', 'migration_object_quarantined', '77' ), 'quarantine: resolved on unmark' );

// --- site conditions: record while true, resolve when false
$W::site_condition( 'site_clone_blocked', true, array( 'severity' => 'error', 'title' => 'x' ) );
$c = calls();
check( has_call( $c, 'record', 'site_clone_blocked' ) && 'site' === $c[0][2]['object_id'] && 'config' === $c[0][2]['scope'], 'site condition: recorded while true' );
$W::site_condition( 'site_clone_blocked', false, array() );
check( has_call( calls(), 'resolve', 'site_clone_blocked', 'site' ), 'site condition: resolved when false' );

// --- sweep throttle
$GLOBALS['t_options'][ $W::SWEEP_OPTION ] = time();
check( false === $W::sweep(), 'sweep: throttled (10 min)' );

// --- source wiring of every point
$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
$rr  = file_get_contents( $inc . 'class-mobo-core-revision-recovery.php' );
$ps  = file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
$sv  = file_get_contents( $inc . 'class-mobo-core-source-visibility.php' );
$mq  = file_get_contents( $inc . 'class-mobo-core-migration-quarantine.php' );
$hr  = file_get_contents( $inc . 'class-mobo-core-health-reporter.php' );
$es  = file_get_contents( $inc . 'class-mobo-core-sync-event-store.php' );
$cv  = file_get_contents( $inc . 'class-mobo-core-checkout-validator.php' );
$sh  = file_get_contents( $inc . 'class-mobo-core-sync-health.php' );
$pw  = file_get_contents( $inc . 'class-mobo-core-problem-wiring.php' );
check( false !== strpos( $rr, 'Mobo_Core_Problem_Wiring::terminal_webhook(' ), 'wired: terminal webhook failure (after_queue_failure: expired, final, crash reclaim)' );
check( 2 === substr_count( $rr, 'Mobo_Core_Problem_Wiring::product_recovered(' ), 'wired: recovery on answered requests (authoritative + covering snapshot)' );
check( false !== strpos( $rr, 'Mobo_Core_Problem_Wiring::awaiting_timeout(' ) && false !== strpos( $sv, 'Mobo_Core_Problem_Wiring::awaiting_released(' ), 'wired: R1 timeout + release' );
check( false !== strpos( $rr, 'Mobo_Core_Problem_Wiring::absence_held(' ) && 2 === substr_count( $rr, 'Mobo_Core_Problem_Wiring::absence_cleared(' ), 'wired: absence holds (held / confirmed / cleared)' );
check( false !== strpos( $ps, 'Mobo_Core_Problem_Wiring::inherited_run_frozen( $frozen' ) && false === strpos( $ps, '// PROBLEM-REPORT:' ), 'wired: inherited-run expiry (marker replaced)' );
check( false !== strpos( $mq, 'Mobo_Core_Problem_Wiring::quarantine_marked(' ) && false !== strpos( $mq, 'Mobo_Core_Problem_Wiring::quarantine_released(' ), 'wired: migration quarantine mark / unmark' );
check( false !== strpos( $hr, 'Mobo_Core_Problem_Wiring::sweep();' ), 'wired: throttled sweep from the health report' );
foreach ( array( 'money_pricing_stopped', 'store_currency_reprice_pending', 'site_clone_blocked', 'migration_blocked', 'product_sync_incomplete', 'data_health_unrepaired', 'image_failed_permanently', 'order_owner_pending_stale' ) as $code ) {
	check( false !== strpos( $pw, "'" . $code . "'" ), 'swept condition present: ' . $code );
}
check( false !== strpos( $es, 'Mobo_Core_Revision_Recovery::after_queue_failure( absint( $stale[\'id\'] ) );' ) && false !== strpos( $es, '$crash_failed = $wpdb->query(' ), '#4: crash-reclaim terminal path hands over to after_queue_failure' );
check( false !== strpos( $cv, '$owner = self::pre_stamp_legacy_owner( $product_id, $variation_id );' ) && false !== strpos( $cv, "SHOW COLUMNS FROM {\$table} LIKE 'connection_id'" ) && false !== strpos( $cv, 'MOBO_CORE_VERSION === trim( (string) get_option( \'mobo_core_db_version\', \'\' ) )' ), '#65: pre-stamp legacy Product Map owner fallback (gap only, ambiguous never guessed)' );
/* H2: still exact (BINARY filter), now also index-friendly via exact_eq(). */
check( 2 === substr_count( $sh, 'self::guid_join_sql( $health_table )' ) && false !== strpos( $sh, "Mobo_Core_Database_Charset::exact_eq( 'h.product_guid', \$health_table, 'product_guid', 'm.remote_guid' )" ) && false === strpos( $sh, 'AND h.product_guid = m.remote_guid' ), '#86: Sync Health GUID joins compare BINARY (H2: plus an indexable equality)' );

echo PHP_EOL . ( $failures ? "FAILED: {$failures}" : 'ALL PASS' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
