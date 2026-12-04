<?php
/**
 * 10.34.85 UI audit, group B: health, dashboard, cron and diagnostics.
 *
 * Run: php tests-dev/ui-audit-b-test.php   (PHP 7.4 and 8.x)
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;
function check( $label, $ok ) {
	if ( $ok ) { $GLOBALS['__pass']++; echo "  ok   - $label\n"; } else { $GLOBALS['__fail']++; echo "  FAIL - $label\n"; }
}

function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); }
function get_option( $k, $d = false ) { return $d; }

final class Mobo_Core_Settings {
	public static $o = array();
	public static $writes = 0;
	public static function get( $k, $d = null ) { return array_key_exists( $k, self::$o ) ? self::$o[ $k ] : $d; }
	public static function update( $k, $v, $autoload = null ) { self::$o[ $k ] = $v; self::$writes++; return true; }
	public static function enabled( $k, $d = '0' ) { return in_array( strtolower( (string) self::get( $k, $d ) ), array( '1', 'yes', 'true', 'on' ), true ); }
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-circuit-breaker.php';
require_once $inc . 'class-mobo-core-source-brand.php';
require $inc . 'class-mobo-core-runtime-diagnostics.php';
require $inc . 'class-mobo-core-shipping-diagnostics.php';
require $inc . 'class-mobo-core-webhook-queue.php';
require $inc . 'class-mobo-core-iran-date.php';
require $inc . 'class-mobo-core-problem-report.php';
require $inc . 'class-mobo-core-data-health-admin.php';
require $inc . 'class-mobo-core-admin.php';
$C   = 'Mobo_Core_Circuit_Breaker';
$adm = file_get_contents( $inc . 'class-mobo-core-admin.php' );

echo "[5] circuit breaker: sales lanes vs non-critical lanes\n";
check( 'sales lanes are exactly the five sales lanes', array( 'webhookQueue', 'orderSubmissions', 'parentFinalize', 'productSync', 'repriceQueue' ) === $C::sales_lanes() );
check( 'cacheWarmup / imageQueue are not sales lanes', ! $C::is_sales_lane( 'cacheWarmup' ) && ! $C::is_sales_lane( 'imageQueue' ) && $C::is_sales_lane( 'productSync' ) );
check( 'lane names are Persian', 'گرم‌کردن کش' === $C::lane_label( 'cacheWarmup' ) && 'ثبت سفارش در ' . Mobo_Core_Source_Brand::name() === $C::lane_label( 'orderSubmissions' ) );
$sum = $C::summarize( array( 'stages' => array(
	'webhookQueue' => array( 'state' => 'degraded' ),
	'productSync'  => array( 'state' => 'half-open' ),
	'cacheWarmup'  => array( 'state' => 'open' ),
	'maintenance'  => array( 'state' => 'open' ),
	'imageQueue'   => array( 'state' => 'half-open' ),
	'repriceQueue' => array( 'state' => 'closed' ),
) ) );
check( 'summary splits sales and non-critical counts', array( 'salesOpen' => 1, 'salesHalfOpen' => 1, 'otherOpen' => 2, 'otherHalfOpen' => 1 ) === $sum );

$streak = array( 'failureStreak' => 5, 'processed' => 5, 'ewmaFailPermille' => 900, 'lastFailureAt' => time() - 10 );
Mobo_Core_Settings::$o = array( 'mobo_core_runtime_diagnostics' => array( 'stages' => array(
	'cacheWarmup' => $streak, 'webhookQueue' => $streak, 'productSync' => $streak, 'maintenance' => $streak,
) ) );
$p = $C::build_profile();
check( 'disabled cache warm-up lane is reset to closed', 'closed' === $p['stages']['cacheWarmup']['state'] && 0 === $p['stages']['cacheWarmup']['failureStreak'] );
check( 'sales lane behaviour unchanged: webhookQueue degraded', 'degraded' === $p['stages']['webhookQueue']['state'] );
check( 'sales lane behaviour unchanged: productSync open', 'open' === $p['stages']['productSync']['state'] );
check( 'other non-sales lane (maintenance) still trips', 'open' === $p['stages']['maintenance']['state'] );
Mobo_Core_Settings::$o['mobo_core_cache_warmup_enabled'] = '1';
$p2 = $C::build_profile();
check( 'enabled cache warm-up lane keeps its breaker', 'open' === $p2['stages']['cacheWarmup']['state'] );

$rm = new ReflectionMethod( 'Mobo_Core_Runtime_Diagnostics', 'build_recommendations' );
$rm->setAccessible( true );
$recs = $rm->invoke( null, array( 'circuitBreakers' => array( 'stages' => array(
	'cacheWarmup'  => array( 'state' => 'open', 'reason' => 'failure-streak' ),
	'webhookQueue' => array( 'state' => 'degraded', 'reason' => 'high-failure-rate' ),
) ) ) );
$msgs = implode( "\n", array_map( static function ( $r ) { return $r['message']; }, $recs ) );
check( 'circuit recommendation is Persian (no raw stage/state/reason)', false === strpos( $msgs, 'cacheWarmup' ) && false === strpos( $msgs, 'Circuit Breaker' ) && false === strpos( $msgs, 'failure-streak' ) );
check( 'non-critical lane named «مسیر غیرحیاتی» with Persian name', false !== strpos( $msgs, 'مسیر غیرحیاتی «گرم‌کردن کش»' ) );
check( 'sales lane named «مسیر فروش»', false !== strpos( $msgs, 'مسیر فروش «صف وب‌هوک' ) );
check( 'admin boxes split sales and non-critical lanes', false !== strpos( $adm, "'مسیر فروش متوقف/کم‌ظرفیت'" ) && false !== strpos( $adm, "'مسیر غیرحیاتی متوقف'" ) && false === strpos( $adm, "'Circuit Open/Degraded'" ) );

echo "[6] last successful product update (throttled telemetry)\n";
Mobo_Core_Settings::$o = array();
Mobo_Core_Settings::$writes = 0;
$Q = 'Mobo_Core_Webhook_Queue';
check( 'first success is written', true === $Q::note_product_update_success( 1000000 ) && 1000000 === Mobo_Core_Settings::$o['mobo_core_last_product_update_at'] );
check( 'a success within 5 minutes is not written', false === $Q::note_product_update_success( 1000000 + 299 ) && 1 === Mobo_Core_Settings::$writes );
check( 'after 5 minutes it is written again', true === $Q::note_product_update_success( 1000000 + 300 ) && 2 === Mobo_Core_Settings::$writes );
check( 'a stored value from the future is corrected', true === $Q::note_product_update_success( 5 ) && 5 === Mobo_Core_Settings::$o['mobo_core_last_product_update_at'] );
$wq = file_get_contents( $inc . 'class-mobo-core-webhook-queue.php' );
check( 'written from the per-batch result save, only when events were fully applied', false !== strpos( $wq, "if ( isset( \$result['applied'] ) && absint( \$result['applied'] ) > 0 ) {\n\t\t\tself::note_product_update_success();" ) );
check( 'retired parent-wait events are not counted as applied', 2 === substr_count( $wq, '$applied++;' ) && false !== strpos( $wq, "if ( \$delete_file ) {\n\t\t\t\t\t\t\$applied++;\n\t\t\t\t\t}\n\t\t\t\t\t\$processed++;" ) );
$sv = new ReflectionMethod( $Q, 'save_process_result' );
$sv->setAccessible( true );
$qi = ( new ReflectionClass( $Q ) )->newInstanceWithoutConstructor();
Mobo_Core_Settings::$o = array();
$sv->invoke( $qi, array( 'success' => true, 'processed' => 3, 'applied' => 0, 'failed' => 0 ) );
check( 'a batch of only retired/deferred events does not move the stamp', ! isset( Mobo_Core_Settings::$o['mobo_core_last_product_update_at'] ) );
$sv->invoke( $qi, array( 'success' => true, 'processed' => 3, 'applied' => 1, 'failed' => 0 ) );
check( 'a batch with an applied event moves the stamp', isset( Mobo_Core_Settings::$o['mobo_core_last_product_update_at'] ) );
$hr = file_get_contents( $inc . 'class-mobo-core-health-reporter.php' );
check( 'health report carries lastProductUpdateAt and manualSyncStatus', false !== strpos( $hr, "'lastProductUpdateAt'" ) && false !== strpos( $hr, "'manualSyncStatus'" ) );
check( 'admin shows two honest values', false !== strpos( $adm, "'آخرین Sync کامل موفق'" ) && false !== strpos( $adm, "'آخرین تغییر ' . \$brand . ' که کامل اعمال شد'" ) && false !== strpos( $adm, "'Sync کامل در حال اجراست'" ) );
check( 'option cleared on connection reset and uninstall', false !== strpos( file_get_contents( $inc . 'class-mobo-core-connection-settings.php' ), "'mobo_core_last_product_update_at'," ) && false !== strpos( file_get_contents( dirname( $inc ) . '/uninstall.php' ), "delete_option( 'mobo_core_last_product_update_at' );" ) );

echo "[7] shipping diagnostics report survives lowercased keys\n";
$S   = 'Mobo_Core_Shipping_Diagnostics';
$now = time();
check( 'captured_at reads stored lowercase key', $now - 60 === $S::captured_at( array( 'capturedat' => $now - 60 ) ) );
check( 'captured_at reads camelCase key', $now - 61 === $S::captured_at( array( 'capturedAt' => $now - 61 ) ) );
check( 'stored (lowercase) report is not expired on read', false === $S::is_expired( array( 'capturedat' => $now - 60, 'event' => 'x' ), $now ) );
check( 'old stored (lowercase) report does expire', true === $S::is_expired( array( 'capturedat' => $now - 604800, 'event' => 'x' ), $now ) );
check( 'write throttle honours lowercase key', false === $S::should_write( array( 'capturedat' => $now - 60, 'event' => 'package_rates' ), 'package_rates', $now ) );
check( 'admin reads capture time through the helper', false !== strpos( $adm, 'Mobo_Core_Shipping_Diagnostics::captured_at( $shipping_report )' ) );

echo "[12] Repair needs_attention\n";
$sl = new ReflectionMethod( 'Mobo_Core_Admin', 'status_label' );
$sl->setAccessible( true );
$admin = ( new ReflectionClass( 'Mobo_Core_Admin' ) )->newInstanceWithoutConstructor();
check( 'needs_attention label', 'نیازمند بررسی' === $sl->invoke( $admin, 'needs_attention' ) );
$st = Mobo_Core_Admin::sync_status_error_for_display( array( 'status' => 'needs_attention', 'lastError' => 'Repair parent identity conflicts: 3 unresolved product(s).' ) );
check( 'English Repair error is shown in Persian', false !== strpos( $st['lastError'], '3 محصول تعارض' ) && false === strpos( $st['lastError'], 'Repair parent' ) );
check( 'original text kept for support', 'Repair parent identity conflicts: 3 unresolved product(s).' === $st['lastErrorCode'] );
check( 'other errors untouched', array( 'lastError' => 'x' ) === Mobo_Core_Admin::sync_status_error_for_display( array( 'lastError' => 'x' ) ) );

echo "[13] webhook credential tile\n";
$W = array( 'Mobo_Core_Admin', 'webhook_auth_tile_state' );
check( 'missing/invalid/misconfigured are failures', 'failed' === call_user_func( $W, 'missing', 0, $now ) && 'failed' === call_user_func( $W, 'invalid', 0, $now ) && 'failed' === call_user_func( $W, 'misconfigured', 0, $now ) );
check( 'recent valid test is valid', 'valid' === call_user_func( $W, 'valid', $now - 86400, $now ) );
check( 'valid test older than 7 days is stale', 'stale' === call_user_func( $W, 'valid', $now - 604800, $now ) );
check( 'unknown is untested', 'untested' === call_user_func( $W, 'unknown', 0, $now ) );
check( 'dashboard and connection tab use the same helper', 2 === substr_count( $adm, 'self::webhook_auth_tile_state( $webhook_code' ) );

echo "[14] wallet card\n";
check( 'no contradictory "never re-arms" text', false === strpos( $adm, 'حتی اگر موجودی موبو افزایش پیدا کند' ) && false === strpos( $adm, 'تا زمانی که مدیر آن را دوباره فعال کند' ) );
check( 'balance and threshold carry the unit', false !== strpos( $adm, '$last_balance = $has_balance ? number_format_i18n( (float) $status[\'lastBalance\'], 0 ) . $wallet_unit_suffix' ) );

echo "[19] image failures: recent, without deleted products\n";
$iq = file_get_contents( $inc . 'class-mobo-core-image-queue.php' );
check( 'summary counts recent failures in the same scan', false !== strpos( $iq, "SUM(CASE WHEN status = 'failed' AND updated_at >= %s AND (last_error IS NULL OR last_error <> %s) THEN 1 ELSE 0 END) AS recent_failed_count" ) );
check( 'prepare gets the window and the missing-product error', false !== strpos( $iq, "\$recent_cut,\n\t\t\t\tself::MISSING_PRODUCT_ERROR,\n\t\t\t\t\$connection_id" ) );
check( 'queue tab counts only recent failures as actionable', false !== strpos( $adm, '$actionable_failures = $webhook_actionable + ( $image_enabled ? $image_failed_recent : 0 );' ) );
check( 'old impossible instruction removed', false === strpos( $adm, 'قبل از افزایش batch size، علت failure را برطرف کنید' ) );

echo "[20] failed webhook fallback files shown apart\n";
check( 'reporter exposes the file part and its stale flag', false !== strpos( $hr, "'failedWebhookFallbackFiles'" ) && false !== strpos( $hr, "'failedWebhookFallbackFilesStale'" ) );
check( 'admin subtracts files from the current-failure box', false !== strpos( $adm, "\$failed_webhooks = max( 0, absint( isset( \$local['failedWebhookJobs'] ) ? \$local['failedWebhookJobs'] : 0 ) - \$failed_webhook_files );" ) );

echo "[21] migration-marked list rendered once\n";
check( 'render_admin_list( 50 ) appears exactly once', 1 === substr_count( $adm, 'Mobo_Core_Migration_Quarantine::render_admin_list( 50 );' ) );
$plist = substr( $adm, strpos( $adm, 'private function render_sync_health_product_list' ), 4000 );
check( '... and not inside the per-bucket list', false === strpos( substr( $plist, 0, strpos( $plist, 'private function render_legacy_image_audit_card' ) ), 'render_admin_list' ) );

echo "[22/23] cron tab\n";
check( 'locked is not a failure on the cron tab', false !== strpos( $adm, "array( 'ok', 'paused-for-upgrade', 'baseline-suspended', 'locked' ), true )\n\t\t\t&& ( empty( \$last_result['success'] )" ) );
check( 'raw statuses get Persian labels', 'متوقف تا پایان تبدیل utf8mb4 دیتابیس' === Mobo_Core_Admin::cron_result_label( 'database-unicode-blocked' ) && 'نیازمند بررسی' === Mobo_Core_Admin::cron_result_label( 'something-new' ) );
check( 'no raw status in the label', false === strpos( $adm, "'نیازمند بررسی (' . \$last_status . ')'" ) );
check( 'summary recognises the Heartbeat driver', false !== strpos( $adm, "\$driver_active = ! \$active && ! empty( \$status['driverActive'] );" ) && false !== strpos( $adm, "( \$driver_active ? 'Cron سرور تشخیص داده نشد؛ کارها با Heartbeat بک‌اند اجرا می‌شوند' : 'تشخیص داده نشده' )" ) );

echo "[24] health summary numbers\n";
check( 'sync-health boxes include needs verification', false !== strpos( $adm, "\$this->status_box( 'نیازمند راستی‌آزمایی', \$verify );" ) );
check( 'pending work shows its three parts', false !== strpos( $adm, "'کار در انتظار (وب‌هوک / تصویر / محصول در Sync)'" ) );
check( 'overdue cron wins over the internal WP-Cron note', strpos( $adm, "if ( \$cron_overdue ) {\n\t\t\t/* UI audit #24" ) < strpos( $adm, "\$cron_label = 'WP-Cron داخلی فعال است';" ) );
$da = file_get_contents( $inc . 'class-mobo-core-diagnostics-admin.php' );
check( 'error badge says what it counts', false === strpos( $da, "'%d خطا در ۲۴ ساعت'" ) && false !== strpos( $da, 'تکرار خطا/هشدار؛ دیده‌شده در ۲۴ ساعت اخیر' ) );
$pw = file_get_contents( $inc . 'class-mobo-core-problem-wiring.php' );
check( 'owner-pending sweep reads only open order statuses', false !== strpos( $pw, "'status' => self::OWNER_PENDING_OPEN_STATUSES," ) && false !== strpos( $pw, "const OWNER_PENDING_OPEN_STATUSES = array( 'processing', 'on-hold', 'pending' );" ) );
check( 'owner-pending skips and resolves cancelled/refunded orders', 2 === substr_count( $pw, '$order->has_status( self::OWNER_PENDING_CLOSED_STATUSES )' ) && false !== strpos( $pw, "const OWNER_PENDING_CLOSED_STATUSES = array( 'cancelled', 'refunded' );" ) );

echo "[25] data-health unscanned detectors\n";
$DH = 'Mobo_Core_Data_Health_Admin';
check( 'unscanned during a running scan shows «در حال بررسی»', 'در حال بررسی' === $DH::detector_count_label( array( 'done' => false, 'count' => 0 ), 'running' ) );
check( 'unscanned in a stopped scan shows «بررسی نشده»', 'بررسی نشده' === $DH::detector_count_label( array( 'done' => false, 'count' => 0 ), 'stopped' ) );
check( 'scanned detector shows its count', '7' === $DH::detector_count_label( array( 'done' => true, 'count' => 7 ), 'complete' ) );
check( 'legacy detector state without done flag shows its count', '0' === $DH::detector_count_label( array( 'count' => 0 ), 'complete' ) );

echo "[26] problems table\n";
$PR = 'Mobo_Core_Problem_Report';
check( 'lastSeenAt is shown as Jalali Tehran time', '۱۴۰۵-۰۹-۱۳ ۰۳:۳۰' === $PR::last_seen_label( '2026-12-04T00:00:00+00:00' ) );
check( 'empty lastSeenAt is a dash', '—' === $PR::last_seen_label( null ) );
$prs = file_get_contents( $inc . 'class-mobo-core-problem-report.php' );
check( 'no raw code column; repeats column', false === strpos( $prs, '<th>کد</th>' ) && false !== strpos( $prs, '<th>دفعات تکرار</th>' ) );

echo "[32] adaptive accelerated label\n";
check( 'accelerated mode has a label', false !== strpos( $adm, "'accelerated'  => 'در حال افزایش ظرفیت'," ) );

echo "\n{$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
exit( $GLOBALS['__fail'] > 0 ? 1 : 0 );
