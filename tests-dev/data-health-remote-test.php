<?php
/**
 * 10.34.99: data health decisions from the Backend.
 * - apply_gate(): only class (b) detectors with an action, never while a scan
 *   runs, only for the scan the operator reviewed (stale scan refused);
 * - actor(): "backend:<name>", bounded, plain text; the batch type is "backend"
 *   and the store admin sees «پشتیبانی منبع‌یار: <name>»;
 * - six xsec routes (overview, findings, apply, undo, scan, step) with the
 *   machine credential check; health summary carries pendingDecision/scanId;
 * - the local preview shows Persian reason/status labels instead of raw keys.
 *
 * Run: php tests-dev/data-health-remote-test.php   (PHP 7.4 and 8.x)
 */
define( 'ABSPATH', __DIR__ . '/' );
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-data-health-remote.php';
$R = 'Mobo_Core_Data_Health_Remote';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
$b     = array( 'class' => 'b', 'action' => 'disable_variation' );
$done  = array( 'status' => 'complete', 'lastCompleteScan' => 's_abc' );
check( '' === $R::apply_gate( $b, 's_abc', $done ), 'class b, reviewed scan: allowed' );
check( 'unknown_detector' === $R::apply_gate( array(), 's_abc', $done ), 'unknown detector refused' );
check( 'not_admin_confirm' === $R::apply_gate( array( 'class' => 'c', 'action' => '' ), 's_abc', $done ), 'report-only (c) refused' );
check( 'not_admin_confirm' === $R::apply_gate( array( 'class' => 'a', 'action' => 'delete_row' ), 's_abc', $done ), 'automatic (a) not applied from the Backend' );
check( 'not_admin_confirm' === $R::apply_gate( array( 'class' => 'b', 'action' => '' ), 's_abc', $done ), 'class b without an action refused' );
check( 'scan_running' === $R::apply_gate( $b, 's_abc', array( 'status' => 'running', 'lastCompleteScan' => 's_abc' ) ), 'refused while a scan runs' );
check( 'no_scan' === $R::apply_gate( $b, '', array( 'status' => 'idle', 'lastCompleteScan' => '' ) ), 'refused before any complete scan' );
check( 'stale_scan' === $R::apply_gate( $b, 's_old', $done ), 'a newer scan than the reviewed one: refused' );
check( 'stale_scan' === $R::apply_gate( $b, '', $done ), 'missing scan id: refused' );
foreach ( array( 'unknown_detector', 'not_admin_confirm', 'scan_running', 'no_scan', 'stale_scan' ) as $code ) {
	check( isset( $R::gate_messages()[ $code ] ) && '' !== $R::gate_messages()[ $code ], "Persian message for {$code}" );
}
check( 'backend:Ali' === $R::actor( ' Ali ' ), 'actor gets the backend: prefix' );
check( 'backend:operator' === $R::actor( '' ), 'empty actor named operator' );
check( 'backend:x' === $R::actor( '<b>x</b>' ), 'actor is plain text' );
check( strlen( $R::actor( str_repeat( 'a', 200 ) ) ) === strlen( 'backend:' ) + 60, 'actor bounded to 60 characters' );
check( 'کپی با شناسه منبع یکسان؛ نسخه اصلی حفظ می‌شود' === $R::reason_label( 'duplicate_guid' ), 'duplicate_guid label' );
check( 'محصول خود فروشگاه؛ دست نمی‌خورد' === $R::reason_label( 'customer_catalog' ), 'customer_catalog label' );
check( 'some_new_reason' === $R::reason_label( 'some_new_reason' ), 'unknown reason falls back to the key' );
check( '' === $R::reason_label( '' ), 'empty reason stays empty' );

$rest = file_get_contents( $inc . 'class-mobo-core-rest-controller.php' );
$routes = array(
	'/portal/data-health'          => array( 'GET', 'get_portal_data_health' ),
	'/portal/data-health/findings' => array( 'GET', 'get_portal_data_health_findings' ),
	'/portal/data-health/apply'    => array( 'POST', 'apply_portal_data_health' ),
	'/portal/data-health/undo'     => array( 'POST', 'undo_portal_data_health' ),
	'/portal/data-health/scan'     => array( 'POST', 'scan_portal_data_health' ),
	'/portal/data-health/step'     => array( 'POST', 'step_portal_data_health' ),
);
foreach ( $routes as $path => $spec ) {
	$reg = "'{$path}',\n\t\t\tarray(\n\t\t\t\t'methods'             => '{$spec[0]}',\n\t\t\t\t'callback'            => array( \$this, '{$spec[1]}' ),\n\t\t\t\t'permission_callback' => array( \$this, 'check_security' ),";
	check( false !== strpos( $rest, $reg ), "route {$path} {$spec[0]} with check_security" );
	check( 1 === preg_match( "#'/mobo-core/v1" . preg_quote( $path, '#' ) . "'\s+=> 'xsec',#", $rest ), "route {$path} uses the xsec machine credential" );
	check( false !== strpos( $rest, "public function {$spec[1]}( \$request )" ), "callback {$spec[1]} exists" );
}
$dh = file_get_contents( $inc . 'class-mobo-core-data-health.php' );
check( false !== strpos( $dh, "( 0 === strpos( (string) \$actor, 'backend:' ) ? 'backend' : 'admin' )" ), 'batch type backend for Backend actors' );
check( false !== strpos( $dh, "'pendingDecision' => \$pending," ) && false !== strpos( $dh, "Mobo_Core_Data_Health_Store::count_open_in_scan( (string) \$state['lastCompleteScan'], 'b' )" ), 'health summary reports open admin decisions' );
check( false !== strpos( $dh, "'scanId'          => (string) \$state['lastCompleteScan']," ), 'health summary reports the scan id' );
$store = file_get_contents( $inc . 'class-mobo-core-data-health-store.php' );
check( false !== strpos( $store, "WHERE scan_id=%s AND status='open' AND repair_class=%s" ), 'pending count is one indexed COUNT' );
$admin = file_get_contents( $inc . 'class-mobo-core-data-health-admin.php' );
check( false !== strpos( $admin, 'Mobo_Core_Data_Health_Remote::reason_label( (string) $detail[\'reason\'] )' ), 'local preview shows the Persian reason' );
check( false !== strpos( $admin, 'self::finding_status_label( (string) $row[\'status\'] )' ), 'local preview shows the Persian status' );
check( false !== strpos( $admin, "return 'پشتیبانی منبع‌یار: ' . substr( \$actor, strlen( Mobo_Core_Data_Health_Remote::ACTOR_PREFIX ) );" ), 'history names the Backend operator' );
$remote = file_get_contents( $inc . 'class-mobo-core-data-health-remote.php' );
check( false !== strpos( $remote, "Mobo_Core_Data_Health::start_apply( array( \$detector ), array( 'b' ), self::actor( \$actor ) )" ), 'apply only ever passes class b to the engine' );
check( false !== strpos( $remote, "\$limit = max( 1, min( self::PAGE_MAX, absint( \$limit ) ) );" ), 'findings page size bounded' );
echo "\n{$checks} checks, {$failures} failed\n";
exit( $failures > 0 ? 1 : 0 );
