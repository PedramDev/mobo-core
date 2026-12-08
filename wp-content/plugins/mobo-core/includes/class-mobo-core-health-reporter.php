<?php
/**
 * Customer-side WordPress health reporter.
 *
 * Builds a compact site-health snapshot for Portal pull requests.
 * Automatic outbound reports are disabled; Portal reads /health directly.
 * The legacy manual send action remains available for diagnostics only.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mobo_Core_Health_Reporter {

	/**
	 * Build a health report compatible with MoboCore WordPressSiteHealthReportDto.
	 *
	 * @param bool $non_blocking Avoid optional network probes and full-catalog
	 *                           structure scans for wp-admin/Portal health pulls.
	 * @param bool $include_license_token Return the full License Token. Only
	 *                           X-SEC-authenticated Backend responses pass true
	 *                           (Portal uses it for license/domain diagnostics);
	 *                           every other consumer gets a last-4 mask.
	 * @return array
	 */
	public function build_report( $non_blocking = false, $include_license_token = false ) {
		$started_at  = microtime( true );
		$sync_status = $this->get_sync_status();
		$queue_stats = $this->get_webhook_queue_stats();
		$image_stats = $this->get_image_queue_stats();
		try {
			$disk = $this->get_disk_stats( ! $non_blocking );
		} catch ( Throwable $error ) {
			$disk = $this->get_unavailable_disk_stats( 'بررسی فضای ذخیره‌سازی در دسترس نیست.' );
		}
		$cron_status  = Mobo_Core_Cron_Runner::get_status();
		$self_status  = class_exists( 'Mobo_Core_Self_Runner' ) ? Mobo_Core_Self_Runner::get_status() : array();
		$logs         = $this->get_log_stats();
		$cache        = $this->get_cache_stats();
		$cache_purge  = class_exists( 'Mobo_Core_Cache_Purger' ) ? Mobo_Core_Cache_Purger::get_health_status() : array();
		$wp_memory    = $this->get_wordpress_memory_stats();
		$environment  = $this->get_environment_stats();
		$webhook_auth = class_exists( 'Mobo_Core_Webhook_Auth_Status' ) ? Mobo_Core_Webhook_Auth_Status::get_status() : array();
		$runtime_diagnostics = class_exists( 'Mobo_Core_Runtime_Diagnostics' ) ? Mobo_Core_Runtime_Diagnostics::get_health_status() : array();

		$last_self_run     = isset( $self_status['lastRunAt'] ) ? absint( $self_status['lastRunAt'] ) : 0;
		$last_cron_hit     = isset( $cron_status['lastHitAt'] ) ? absint( $cron_status['lastHitAt'] ) : 0;
		/* B2: the most recent driver wins; a stale (or disabled) self-runner timestamp
		 * must never mask a recent real cron hit (Backend Warning => webhook throttling). */
		$self_enabled      = ! empty( $self_status['enabled'] );
		$cron_activity     = method_exists( 'Mobo_Core_Cron_Runner', 'resolve_cron_activity' )
			? Mobo_Core_Cron_Runner::resolve_cron_activity( $last_self_run, $last_cron_hit, absint( $cron_status['lastDriverRunAt'] ?? 0 ), (string) ( $cron_status['lastDriverSource'] ?? '' ), time(), $self_enabled )
			: array(
				'mode'   => $last_cron_hit > 0 ? 'real_cron' : 'not_detected',
				'lastAt' => max( $last_cron_hit, absint( $cron_status['lastDriverRunAt'] ?? 0 ) ),
			);
		$last_sync_success = $this->get_last_sync_success_timestamp( $sync_status );
		$last_error        = $this->resolve_last_error( $sync_status, $cron_status );

		$license_token = class_exists( 'Mobo_Core_Connection_Repository' )
			? (string) Mobo_Core_Connection_Repository::get_runtime_value( 'license_token', get_option( 'mobo_core_token', '' ) )
			: (string) get_option( 'mobo_core_token', '' );
		$license_token = trim( $license_token );
		$support       = self::support_access_payload();

		$plugin_db_version      = sanitize_text_field( (string) get_option( 'mobo_core_db_version', '' ) );
		$schema_version         = sanitize_text_field( (string) get_option( 'mobo_core_schema_version', '' ) );
		$schema_last_error      = sanitize_text_field( (string) get_option( 'mobo_core_schema_last_error', '' ) );
		$schema_last_error_at   = absint( get_option( 'mobo_core_schema_last_error_at', 0 ) );
		$current_plugin_version = defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '';
		$database_unicode = class_exists( 'Mobo_Core_Database_Charset' )
			? Mobo_Core_Database_Charset::get_status( false )
			: array( 'ready' => false, 'message' => 'Database Unicode checker is unavailable.' );
		$database_unicode_migration = class_exists( 'Mobo_Core_Database_Unicode_Migration' )
			? Mobo_Core_Database_Unicode_Migration::get_status()
			: array( 'status' => 'unavailable', 'active' => false, 'needsContinuation' => false );
		$database_schema_ready  = '' !== $current_plugin_version
			&& $plugin_db_version === $current_plugin_version
			&& $schema_version === $current_plugin_version
			&& '' === $schema_last_error
			&& ! empty( $database_unicode['ready'] );
		$custom_storage = array(
			'requestedMode' => class_exists( 'Mobo_Core_Storage_Mode' ) ? Mobo_Core_Storage_Mode::requested() : 'legacy',
			'effectiveMode' => class_exists( 'Mobo_Core_Storage_Mode' ) ? Mobo_Core_Storage_Mode::effective() : 'legacy',
			'rolloutPhase'  => class_exists( 'Mobo_Core_Storage_Mode' ) ? Mobo_Core_Storage_Mode::rollout_phase() : 'legacy',
			'schemaReady'   => class_exists( 'Mobo_Core_Storage_Schema' ) ? Mobo_Core_Storage_Schema::is_ready() : false,
			'schemaVersion' => sanitize_text_field( (string) get_option( 'mobo_core_storage_schema_version', '' ) ),
			'backfill'      => class_exists( 'Mobo_Core_Storage_Backfill' ) ? Mobo_Core_Storage_Backfill::get_status() : array( 'status' => 'unavailable' ),
			'parity'        => class_exists( 'Mobo_Core_Storage_Parity' ) ? Mobo_Core_Storage_Parity::get_status() : array( 'enabled' => false ),
			'stateParity'   => class_exists( 'Mobo_Core_Storage_State_Parity' ) ? Mobo_Core_Storage_State_Parity::get_status() : array( 'enabled' => false ),
			'primaryRead'   => class_exists( 'Mobo_Core_Storage_Primary_Read' ) ? Mobo_Core_Storage_Primary_Read::get_status() : array( 'enabled' => false, 'totalFallbacks' => 0 ),
			'metaCommitBridge'=> class_exists( 'Mobo_Core_Storage_Meta_Commit_Bridge' ) ? Mobo_Core_Storage_Meta_Commit_Bridge::get_status() : array( 'enabled' => false, 'pendingEntities' => 0, 'maxPendingEntities' => 100 ),
			'reconciliation'=> class_exists( 'Mobo_Core_Storage_Reconciler' ) ? Mobo_Core_Storage_Reconciler::get_status() : array( 'status' => 'unavailable' ),
			'promotionGate' => class_exists( 'Mobo_Core_Storage_Promotion_Gate' ) ? Mobo_Core_Storage_Promotion_Gate::get_status() : array( 'eligible' => false, 'status' => 'unavailable' ),
			'primaryUsage'  => class_exists( 'Mobo_Core_Storage_Primary_Usage' ) ? Mobo_Core_Storage_Primary_Usage::get_status() : array( 'identityHits' => 0, 'stateHits' => 0 ),
			'customOnlyGate'=> class_exists( 'Mobo_Core_Storage_Custom_Only_Gate' ) ? Mobo_Core_Storage_Custom_Only_Gate::get_status() : array( 'eligible' => false, 'status' => 'unavailable' ),
			'legacyDependency'=> class_exists( 'Mobo_Core_Storage_Legacy_Dependency' ) ? Mobo_Core_Storage_Legacy_Dependency::get_status() : array( 'readDependencyCount'=>0, 'legacyWriteCount'=>0 ),
			'legacyRetirementGate'=> class_exists( 'Mobo_Core_Storage_Legacy_Retirement_Gate' ) ? Mobo_Core_Storage_Legacy_Retirement_Gate::get_status() : array( 'eligible'=>false, 'status'=>'unavailable' ),
			'legacyWriteSuppression'=> class_exists( 'Mobo_Core_Storage_Legacy_Write_Suppression' ) ? Mobo_Core_Storage_Legacy_Write_Suppression::get_status() : array( 'requested'=>'off', 'effective'=>'off', 'suppressedProductMapWrites'=>0, 'emergencyFallbacks'=>0 ),
			'postmetaSuppressionReadiness'=> class_exists( 'Mobo_Core_Storage_Postmeta_Suppression_Readiness' ) ? Mobo_Core_Storage_Postmeta_Suppression_Readiness::get_status() : array( 'eligible'=>false, 'allEligible'=>false, 'status'=>'unavailable', 'eligibleKeys'=>array() ),
			'postmetaWriteSuppression'=> class_exists( 'Mobo_Core_Storage_Postmeta_Write_Suppression' ) ? Mobo_Core_Storage_Postmeta_Write_Suppression::get_status() : array( 'safeKeys'=>array(), 'requestedKeys'=>array(), 'request'=>array(), 'metrics'=>array() ),
			'operationalMetaRetirement'=> class_exists( 'Mobo_Core_Storage_Operational_Meta_Retirement' ) ? Mobo_Core_Storage_Operational_Meta_Retirement::get_status() : array( 'fenced'=>false, 'complete'=>false, 'status'=>'unavailable', 'physicalResidue'=>null ),
			'identityMetaRetirement'=> class_exists( 'Mobo_Core_Storage_Identity_Meta_Retirement' ) ? Mobo_Core_Storage_Identity_Meta_Retirement::get_status() : array( 'fenced'=>false, 'complete'=>false, 'status'=>'unavailable', 'physicalResidue'=>null, 'managedKeys'=>array() ),
			'entityMetaRetirement'=> class_exists( 'Mobo_Core_Storage_Entity_Meta_Retirement' ) ? Mobo_Core_Storage_Entity_Meta_Retirement::get_status() : array( 'fenced'=>false, 'complete'=>false, 'status'=>'unavailable', 'physicalResidue'=>null ),
			'retirementFinalizer'=> class_exists( 'Mobo_Core_Storage_Retirement_Finalizer' ) ? Mobo_Core_Storage_Retirement_Finalizer::get_status() : array( 'logicalRetirementComplete'=>false, 'status'=>'unavailable', 'physicalDeletionAllowed'=>false ),
		);

		return self::privacy_filter( array(
			'siteUrl'               => home_url( '/' ),
			'licenseToken'          => $include_license_token ? $license_token : self::mask_secret( $license_token ),
			'licenseTokenLast4'     => self::mask_secret( $license_token ),
			'pluginVersion'         => defined( 'MOBO_CORE_VERSION' ) ? MOBO_CORE_VERSION : '',
			'pluginBuildFingerprint'=> class_exists( 'Mobo_Core_Remote_Updater' ) ? Mobo_Core_Remote_Updater::get_build_fingerprint() : '',
			'capabilities'          => self::capabilities(),
			'needFullSnapshotProducts' => self::full_snapshot_requests(),
			/* Batch A: stale skips, Backend resets, watermark resets and products stuck
			 * waiting for Variants (R1), so the Backend can show and repair them. */
			'revisionRecovery'      => self::revision_recovery(),
			'webhookCredential'      => $webhook_auth,
			'moneyContract'          => class_exists( 'Mobo_Core_Money_Policy' ) ? Mobo_Core_Money_Policy::compatibility_status( 0, true ) : array( 'compatible' => false, 'code' => 'money_policy_unavailable', 'requiresReprovision' => true ),
			/* 10.33.67 money pass-through for non-Toman stores (flags only). */
			'moneyLegacyMode'        => class_exists( 'Mobo_Core_Money_Legacy_Mode' ) ? Mobo_Core_Money_Legacy_Mode::health_payload() : null,
			'licenseInstallation'   => class_exists( 'Mobo_Core_Portal_Request_Signer' ) ? Mobo_Core_Portal_Request_Signer::get_status() : array( 'identityReady' => false, 'opensslAvailable' => function_exists( 'openssl_sign' ) ),
			/* S1: clone/staging copy or un-reprovisioned domain move. While true, Source
			 * purchases and wallet payments are refused locally; the Backend should flag
			 * the installation and must not treat it as the original site. */
			'cloneSuspected'        => class_exists( 'Mobo_Core_Clone_Guard' ) ? Mobo_Core_Clone_Guard::is_clone_suspected() : false,
			'siteBinding'           => class_exists( 'Mobo_Core_Clone_Guard' ) ? Mobo_Core_Clone_Guard::health_payload() : array( 'cloneSuspected' => false, 'purchaseBlocked' => false, 'bound' => false ),
			'wordpressVersion'      => get_bloginfo( 'version' ),
			'phpVersion'            => PHP_VERSION,
			'wooCommerceVersion'    => $this->get_woocommerce_version(),
			'webServerSoftware'     => $environment['web_server'],
			'serverName'            => $environment['server_name'],
			'databaseVersion'       => $environment['database_version'],
			'pluginDatabaseVersion' => $plugin_db_version,
			'databaseSchemaVersion' => $schema_version,
			'databaseSchemaReady'   => $database_schema_ready,
			'databaseSchemaLastError' => $schema_last_error,
			'databaseSchemaLastErrorAt' => $this->format_timestamp( $schema_last_error_at ),
			'databaseUnicode'       => $database_unicode,
			'databaseUnicodeMigration' => $database_unicode_migration,
			/* Per-column four-byte support + transparent replacement counters. */
			'databaseUnicodeGuard'  => class_exists( 'Mobo_Core_Unicode_Guard' ) ? Mobo_Core_Unicode_Guard::health_payload() : array( 'status' => 'unavailable' ),
			'customStorage'         => $custom_storage,
			/* 10.34.77: migration progress plus objects marked (quarantined) during
			 * terminal retirement, so the Backend can see partial/blocked sites. Options
			 * only; no catalog scan. */
			'databaseMigration'     => class_exists( 'Mobo_Core_Migration_Quarantine' ) ? Mobo_Core_Migration_Quarantine::health_payload() : array( 'status' => 'unavailable' ),
			/* 10.34.79: variations off sale because an authoritative delivery dropped
			 * them and their removal waits; warning when a hold is older than 6 h. */
			'variantAbsenceHold'    => class_exists( 'Mobo_Core_Variant_Absence_Hold' ) ? Mobo_Core_Variant_Absence_Hold::health_payload() : array( 'status' => 'unavailable' ),
			/* 10.34.79: products held because their Variable -> Simple state is not
			 * trustworthy (rollback / mapped variant missing); warning after 6 h. */
			'conversionSaleHold'    => class_exists( 'Mobo_Core_Variant_Absence_Hold' ) ? Mobo_Core_Variant_Absence_Hold::conversion_hold_health_payload() : array( 'status' => 'unavailable' ),
			'conversionWaiting'     => class_exists( 'Mobo_Core_Variant_Absence_Hold' ) ? Mobo_Core_Variant_Absence_Hold::conversion_waiting_health_payload() : array( 'status' => 'unavailable' ),
			/* 10.34.79: read-only checkout validation switches, so the owner can see per
			 * site whether the order-time Source cart check is ON. */
			'checkoutValidation'    => self::checkout_validation_payload(),
			/* Support access: what the customer must fix before support can help.
			 * Never contains passwords, tokens or the hosting username. */
			'supportAccess'         => $support['supportAccess'],
			'sourceAccount'         => $support['sourceAccount'],
			'hostingAccess'         => $support['hostingAccess'],
			'readiness'             => $support['readiness'],
			'activeTheme'           => $environment['active_theme'],
			'activePluginsCount'    => $environment['active_plugins_count'],
			'opCacheEnabled'        => $environment['opcache_enabled'],

			'wpDebug'               => defined( 'WP_DEBUG' ) ? (bool) WP_DEBUG : false,
			'wpDebugLog'            => defined( 'WP_DEBUG_LOG' ) ? (bool) WP_DEBUG_LOG : false,
			// Effective value: WordPress defines WP_DEBUG_DISPLAY = true itself when wp-config.php does not set it, and it
			// only turns display_errors on while WP_DEBUG is on (wp_debug_mode). The raw constant alone is a false alarm.
			'wpDebugDisplay'        => self::debug_display_effective(),
			'debugLogPath'          => $logs['debug_log_path'],
			'debugLogSizeBytes'     => $logs['debug_log_size_bytes'],
			'phpErrorLogPath'       => $logs['php_error_log_path'],
			'phpErrorLogSizeBytes'  => $logs['php_error_log_size_bytes'],
			'objectCacheEnabled'    => $cache['object_cache_enabled'],
			'advancedCacheEnabled'  => $cache['advanced_cache_enabled'],
			'pageCacheDetected'     => $cache['page_cache_detected'],
			'cacheSystem'           => $cache['cache_system'],
			'cachePlugins'          => $cache['cache_plugins'],
			'cachePurge'            => $cache_purge,
			'runtimeDiagnostics'     => $runtime_diagnostics,

			'phpMemoryLimitRaw'     => Mobo_Core_Environment::ini( 'memory_limit' ),
			'phpMemoryLimitBytes'   => $this->parse_size_to_bytes( Mobo_Core_Environment::ini( 'memory_limit' ) ),
			'phpMemoryUsageBytes'   => Mobo_Core_Environment::memory_usage( true ),
			'phpMemoryPeakUsageBytes'=> Mobo_Core_Environment::memory_peak( true ),
			'phpMaxExecutionTime'   => absint( Mobo_Core_Environment::ini( 'max_execution_time', '0' ) ),
			'phpUploadMaxFilesize'  => Mobo_Core_Environment::ini( 'upload_max_filesize' ),
			'phpPostMaxSize'        => Mobo_Core_Environment::ini( 'post_max_size' ),
			'wpMemoryLimitRaw'      => $wp_memory['wp_memory_limit_raw'],
			'wpMemoryLimitBytes'    => $wp_memory['wp_memory_limit_bytes'],
			'wpMaxMemoryLimitRaw'   => $wp_memory['wp_max_memory_limit_raw'],
			'wpMaxMemoryLimitBytes' => $wp_memory['wp_max_memory_limit_bytes'],

			// Account-level quota fields. Legacy disk* values remain null when only
			// the underlying server filesystem capacity is visible to PHP.
			'diskFreeBytes'              => $disk['free'],
			'diskTotalBytes'             => $disk['total'],
			'diskFreePercent'            => $disk['percent'],
			'diskMetricScope'            => $disk['metric_scope'],
			'diskMetricSource'           => $disk['metric_source'],
			'diskMetricNote'             => $disk['metric_note'],
			'accountDiskQuotaAvailable'  => $disk['account_available'],
			'accountDiskQuotaUnlimited'  => $disk['account_unlimited'],
			'accountDiskUsedBytes'       => $disk['account_used'],
			'accountDiskQuotaBytes'      => $disk['account_limit'],
			'accountDiskFreeBytes'       => $disk['account_free'],
			'accountDiskFreePercent'     => $disk['account_free_percent'],
			'accountDiskUnderLimit'      => $disk['account_under_limit'],
			'accountInodesUsed'          => $disk['account_inodes_used'],
			'accountInodesLimit'         => $disk['account_inodes_limit'],
			'accountInodesFree'          => $disk['account_inodes_free'],
			'accountInodesFreePercent'   => $disk['account_inodes_percent'],
			'accountUnderInodeLimit'     => $disk['account_under_inode_limit'],
			'accountQuotaError'          => $disk['quota_error'],
			'filesystemDiskFreeBytes'    => $disk['filesystem_free'],
			'filesystemDiskTotalBytes'   => $disk['filesystem_total'],
			'filesystemDiskFreePercent' => $disk['filesystem_percent'],
			'storageWriteProbeOk'        => isset( $disk['write_probe']['ok'] ) ? (bool) $disk['write_probe']['ok'] : null,
			'storageWriteProbeStatus'    => isset( $disk['write_probe']['status'] ) ? sanitize_key( (string) $disk['write_probe']['status'] ) : 'unavailable',
			'storageWriteProbeError'     => isset( $disk['write_probe']['error'] ) ? sanitize_text_field( (string) $disk['write_probe']['error'] ) : '',
			'storageWriteProbeCheckedAt' => isset( $disk['write_probe']['checked_at'] ) ? $this->format_timestamp( absint( $disk['write_probe']['checked_at'] ) ) : null,
			'storageWriteProbeBytes'     => isset( $disk['write_probe']['bytes'] ) ? absint( $disk['write_probe']['bytes'] ) : 0,

			'cronMode'              => (string) $cron_activity['mode'],
			'cronRunner'            => class_exists( 'Mobo_Core_Cron_Runner' ) ? Mobo_Core_Cron_Runner::get_health_status() : array(),
			'networkDependencies'  => class_exists( 'Mobo_Core_Network_Resilience' ) ? Mobo_Core_Network_Resilience::get_status() : array(),
			'portalHeartbeat'       => array(
				'lastAttemptAt'       => absint( Mobo_Core_Settings::get( 'mobo_core_portal_heartbeat_last_attempt_at', 0 ) ),
				'lastSuccessAt'       => absint( Mobo_Core_Settings::get( 'mobo_core_portal_heartbeat_last_success_at', 0 ) ),
				'secondsSinceSuccess' => absint( Mobo_Core_Settings::get( 'mobo_core_portal_heartbeat_last_success_at', 0 ) ) > 0
					? max( 0, time() - absint( Mobo_Core_Settings::get( 'mobo_core_portal_heartbeat_last_success_at', 0 ) ) )
					: 0,
				'lastResult'          => Mobo_Core_Settings::get( 'mobo_core_portal_heartbeat_last_result', array() ),
			),
			/* Converge-page: never classify inside a Health build (it runs in Backend
			 * requests and in the runner's priority refresh): the last complete
			 * snapshot plus the paged-refresh progress, or 'pending'. */
			'syncHealth'            => class_exists( 'Mobo_Core_Sync_Health' ) ? ( method_exists( 'Mobo_Core_Sync_Health', 'get_operational_snapshot_or_pending' ) ? Mobo_Core_Sync_Health::get_operational_snapshot_or_pending( 15 ) : Mobo_Core_Sync_Health::get_dashboard_status() ) : array(),
			'postUpgradeConvergence' => self::post_upgrade_convergence_status(),
			'syncStatus'            => $sync_status,
			'remoteControl'          => class_exists( 'Mobo_Core_Remote_Control' ) ? Mobo_Core_Remote_Control::get_status() : array(),
			/* Compact self-diagnosis of admin jobs for the Backend support page. */
			'jobs'                   => $this->get_jobs_health(),
			/* Host capability probe (cached daily) + small error-log summary; the full
			 * bundle is served on demand by POST /support/diagnostics. */
			'environment'            => array( 'capabilities' => $this->get_environment_capabilities() ),
			'diagnosticsSummary'     => $this->get_diagnostics_summary(),
			/* Problems the plugin could not fix (owner requirement, schemaVersion 1). */
			'problems'               => $this->get_problem_reports(),
			/* fix-checkout-1122 B2-1: counters of automatic purchase outcomes. */
			'orderSubmissionOutcomes' => get_option( 'mobo_core_order_outcome_counters', array() ),
			'orderRestoreHold'        => false !== get_option( 'mobo_core_restore_detected_hold', false ),
			'storeCurrencyChange'    => class_exists( 'Mobo_Core_Store_Currency_Guard' ) ? Mobo_Core_Store_Currency_Guard::health_payload() : array( 'pending' => false ),
			'settingsSnapshot'       => Mobo_Core_Settings::get_portal_settings_metadata(),
			'upgradeBarrier'        => class_exists( 'Mobo_Core_Upgrade_Coordinator' ) ? Mobo_Core_Upgrade_Coordinator::get_status() : array( 'active' => false, 'status' => 'unavailable' ),
			/* Most recent driver run (real cron, enabled self-runner, Backend heartbeat
			 * or another driver); heartbeat-only sites are not reported as "never". */
			'lastCronHitAt'         => $this->format_timestamp( absint( $cron_activity['lastAt'] ) ),
			'lastSyncSuccessAt'     => $this->format_timestamp( $last_sync_success ),
			/* UI audit #6: manual Sync state, so a running/stopped Sync is not shown as "never". */
			'manualSyncStatus'      => is_array( $sync_status ) ? sanitize_key( (string) ( $sync_status['status'] ?? '' ) ) : '',
			'lastProductUpdateAt'   => $this->format_timestamp( absint( Mobo_Core_Settings::get( 'mobo_core_last_product_update_at', 0 ) ) ),
			'lastWebhookSuccessAt'  => $this->format_timestamp( $this->get_last_webhook_success_timestamp( $cron_status ) ),

			'pendingWebhookJobs'    => $queue_stats['pending'],
			'failedWebhookJobs'     => $queue_stats['failed'],
			'failedWebhookFallbackFiles'      => isset( $queue_stats['failedFiles'] ) ? absint( $queue_stats['failedFiles'] ) : 0,
			'failedWebhookFallbackFilesStale' => ! empty( $queue_stats['failedFilesStale'] ),
			'oldestWebhookPendingAt'=> isset( $queue_stats['oldestPendingAt'] ) ? (string) $queue_stats['oldestPendingAt'] : '',
			/* Audit-2 G10: desired vs applied Source revision (converged vs queued). */
			'revisionConvergence'   => class_exists( 'Mobo_Core_Migration_Kick' ) ? Mobo_Core_Migration_Kick::revision_convergence() : array( 'available' => false ),
			'pendingImageJobs'      => $image_stats['pending'],
			'attachingImageJobs'    => isset( $image_stats['attaching'] ) ? absint( $image_stats['attaching'] ) : 0,
			'failedImageJobs'       => $image_stats['failed'],
			/* UI audit #19: failures of the last 7 days, without deleted-product rows. */
			'failedImageJobsRecent' => isset( $image_stats['recentFailed'] ) ? absint( $image_stats['recentFailed'] ) : 0,
			'oldestImagePendingAt'  => isset( $image_stats['oldestPendingAt'] ) ? (string) $image_stats['oldestPendingAt'] : '',
			'nextImageRetryAt'      => isset( $image_stats['nextRetryAt'] ) ? (string) $image_stats['nextRetryAt'] : '',
			'pendingSyncJobs'       => $this->get_pending_sync_jobs( $sync_status ),
			'actionSchedulerPastDue'=> $this->get_action_scheduler_past_due_count(),
			'actionSchedulerFailed' => $this->get_action_scheduler_failed_count(),

			'disableWpCronDefined'   => defined( 'DISABLE_WP_CRON' ),
			'wpCronDisabled'         => defined( 'DISABLE_WP_CRON' ) && true === DISABLE_WP_CRON,
			'imageProcessing'        => $this->get_image_processing_stats( ! $non_blocking ),
			/* Read-only legacy JPG/PNG cleanup estimate (option read only, no scan). */
			'legacyImages'           => class_exists( 'Mobo_Core_Legacy_Image_Audit' ) ? Mobo_Core_Legacy_Image_Audit::health_summary() : null,
			/* Corrupted-data scanner: counts per corruption class only (option read, no scan, no IDs). */
			'dataHealth'             => class_exists( 'Mobo_Core_Data_Health' ) ? Mobo_Core_Data_Health::health_summary() : null,
			'phpInfoSummary'         => $this->get_php_info_summary(),

			'lastError'             => $last_error,
			'healthReportMode'      => $non_blocking ? 'non-blocking' : 'full',
			'healthReportDurationMs'=> (int) round( ( microtime( true ) - $started_at ) * 1000 ),
		) );
	}

	/**
	 * Coverage audit (privacy): free text in the Health payload can carry customer
	 * data or secrets (error messages, heartbeat answers, upload errors), and
	 * absolute server paths reveal the hosting account layout. Free text goes
	 * through Mobo_Core_Error_Log::scrub_text(); paths become ABSPATH-relative or
	 * a short hash plus the file name.
	 *
	 * @param array $data Health data.
	 * @return array
	 */
	public static function privacy_filter( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		foreach ( array( 'lastError', 'storageWriteProbeError' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$data[ $key ] = self::privacy_text( $data[ $key ] );
			}
		}
		foreach ( array( 'uploadsError', 'writeProbeError' ) as $key ) {
			if ( isset( $data['imageProcessing'][ $key ] ) && is_string( $data['imageProcessing'][ $key ] ) ) {
				$data['imageProcessing'][ $key ] = self::privacy_text( $data['imageProcessing'][ $key ] );
			}
		}
		if ( isset( $data['portalHeartbeat']['lastResult'] ) ) {
			$data['portalHeartbeat']['lastResult'] = self::privacy_deep( $data['portalHeartbeat']['lastResult'] );
		}
		foreach ( array( 'supportAccess', 'sourceAccount', 'hostingAccess', 'readiness' ) as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$data[ $key ] = self::privacy_deep( $data[ $key ] );
			}
		}
		foreach ( array( 'debugLogPath', 'phpErrorLogPath' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$data[ $key ] = self::privacy_path( $data[ $key ] );
			}
		}
		if ( isset( $data['phpInfoSummary']['iniFile'] ) && is_string( $data['phpInfoSummary']['iniFile'] ) ) {
			$data['phpInfoSummary']['iniFile'] = self::privacy_path( $data['phpInfoSummary']['iniFile'] );
		}
		return $data;
	}

	/** @param string $text Free text. @return string */
	public static function privacy_text( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return '';
		}
		$text = class_exists( 'Mobo_Core_Error_Log' ) ? Mobo_Core_Error_Log::scrub_text( $text ) : $text;
		return self::privacy_paths_in_text( $text );
	}

	/** @param mixed $value Value. @return mixed Strings scrubbed (depth-bounded). */
	private static function privacy_deep( $value, $depth = 0 ) {
		if ( is_string( $value ) ) {
			return self::privacy_text( $value );
		}
		if ( is_array( $value ) && $depth < 6 ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::privacy_deep( $v, $depth + 1 );
			}
		}
		return $value;
	}

	/**
	 * Pure: an absolute server path in a privacy-safe form. Inside the WordPress
	 * root -> "ABSPATH/<relative>"; elsewhere -> "[path:<hash12>]/<basename>".
	 *
	 * @param string      $path Path.
	 * @param string|null $root WordPress root (tests); null = ABSPATH.
	 * @return string
	 */
	public static function privacy_path( $path, $root = null ) {
		$path = trim( (string) $path );
		if ( '' === $path ) {
			return '';
		}
		$norm = str_replace( '\\', '/', $path );
		$root = null === $root ? ( defined( 'ABSPATH' ) ? (string) ABSPATH : '' ) : (string) $root;
		$root = rtrim( str_replace( '\\', '/', $root ), '/' );
		if ( '' !== $root && 0 === stripos( $norm, $root . '/' ) ) {
			return 'ABSPATH/' . ltrim( substr( $norm, strlen( $root ) + 1 ), '/' );
		}
		$base = basename( $norm );
		return '[path:' . substr( hash( 'sha256', $norm ), 0, 12 ) . ']' . ( '' !== $base && $base !== $norm ? '/' . $base : '' );
	}

	/** Replace absolute paths embedded in free text (PHP error messages). @return string */
	private static function privacy_paths_in_text( $text ) {
		return (string) preg_replace_callback(
			'#(?<![A-Za-z0-9:/])(?:[A-Za-z]:[\\\\/]|/(?:home|var|srv|usr|opt|tmp|www|data|mnt|Users)[\\\\/])[^\s"\'<>,;)]+#',
			static function ( $m ) {
				return self::privacy_path( $m[0] );
			},
			(string) $text
		);
	}

	/**
	 * jobs.reprice {status, progressPct, lastProgressAt, stalledReason, lastError}.
	 * Never throws into the report.
	 *
	 * @return array
	 */
	private function get_jobs_health() {
		$jobs = array();
		try {
			$jobs['reprice'] = class_exists( 'Mobo_Core_Reprice_Queue' )
				? ( new Mobo_Core_Reprice_Queue() )->health_payload()
				: array( 'status' => 'unavailable' );
		} catch ( Throwable $e ) {
			$jobs['reprice'] = array( 'status' => 'unavailable', 'error' => sanitize_key( get_class( $e ) ) );
		}
		try {
			$jobs['recategorize'] = class_exists( 'Mobo_Core_Recategorize_Queue' )
				? ( new Mobo_Core_Recategorize_Queue() )->health_payload()
				: array( 'status' => 'unavailable' );
		} catch ( Throwable $e ) {
			$jobs['recategorize'] = array( 'status' => 'unavailable', 'error' => sanitize_key( get_class( $e ) ) );
		}
		try {
			if ( class_exists( 'Mobo_Core_Job_Diagnostics' ) && class_exists( 'Mobo_Core_Product_Sync' ) ) {
				$sync    = ( new Mobo_Core_Product_Sync() )->get_manual_sync_status();
				$current = Mobo_Core_Job_Diagnostics::manual_sync_job( $sync );
				foreach ( array( 'sync', 'repair' ) as $job ) {
					$is_current   = $job === $current;
					$jobs[ $job ] = Mobo_Core_Job_Diagnostics::health_payload_for(
						$job,
						$is_current ? (string) ( $sync['status'] ?? 'idle' ) : 'idle',
						$is_current ? absint( $sync['processedProducts'] ?? 0 ) : 0,
						$is_current ? absint( $sync['productTotalCount'] ?? 0 ) : 0,
						Mobo_Core_Job_Diagnostics::MANUAL_SYNC_LOCK
					);
				}
			}
		} catch ( Throwable $e ) {
			$jobs['sync'] = array( 'status' => 'unavailable', 'error' => sanitize_key( get_class( $e ) ) );
		}
		return $jobs;
	}

	/**
	 * environment.capabilities (daily cached probe). Never throws.
	 *
	 * @return array
	 */
	private function get_environment_capabilities() {
		try {
			return class_exists( 'Mobo_Core_Environment_Probe' ) ? Mobo_Core_Environment_Probe::get() : array();
		} catch ( Throwable $e ) {
			return array( 'error' => sanitize_key( get_class( $e ) ) );
		}
	}

	/**
	 * Health section "problems": open items of Mobo_Core_Problem_Report
	 * (at most 200 most recent + byCode counts for all). Never throws.
	 *
	 * @return array
	 */
	private function get_problem_reports() {
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return array( 'schemaVersion' => 1, 'generatedAt' => gmdate( 'c' ), 'totalOpen' => 0, 'byCode' => array(), 'items' => array() );
		}
		return Mobo_Core_Problem_Report::health_payload();
	}

	/**
	 * diagnosticsSummary {errors24h, lastErrorAt, lastErrorCode, topErrors, disabledFunctionsImpact}.
	 *
	 * @return array
	 */
	private function get_diagnostics_summary() {
		try {
			$impact = class_exists( 'Mobo_Core_Environment_Probe' ) ? Mobo_Core_Environment_Probe::impact_summary() : array();
			return class_exists( 'Mobo_Core_Error_Log' ) ? Mobo_Core_Error_Log::summary( $impact ) : array( 'errors24h' => 0, 'lastErrorAt' => null, 'lastErrorCode' => '', 'topErrors' => array(), 'disabledFunctionsImpact' => $impact, 'lastFatalAt' => null, 'lastFatalCode' => '', 'lastSeenByLevel' => array(), 'codesLastSeen' => array() );
		} catch ( Throwable $e ) {
			return array( 'errors24h' => 0, 'lastErrorAt' => null, 'lastErrorCode' => '', 'topErrors' => array(), 'disabledFunctionsImpact' => array(), 'lastFatalAt' => null, 'lastFatalCode' => '', 'lastSeenByLevel' => array(), 'codesLastSeen' => array(), 'error' => sanitize_key( get_class( $e ) ) );
		}
	}

	/**
	 * Legacy compatibility method. No outbound request is performed.
	 *
	 * @param string $source Source label.
	 * @param bool   $force Retained for backward compatibility.
	 * @return array
	 */
	public function send_report( $source = 'real-cron', $force = false ) {
		return array(
			'success' => true,
			'status'  => 'portal-pull-only',
			'message' => 'ارسال گزارش سلامت غیرفعال است؛ Portal گزارش را مستقیماً از endpoint سلامت دریافت می‌کند.',
		);
	}

	/**
	 * Whether WordPress shows PHP errors to visitors because of its debug constants: WP_DEBUG_DISPLAY is defined true
	 * by WordPress itself (wp_initial_constants) when wp-config.php does not set it, but wp_debug_mode() applies it only
	 * while WP_DEBUG is on. A php.ini display_errors setting is not a WordPress debug constant and is not reported here.
	 *
	 * @param mixed $debug   WP_DEBUG value (null = read the constant).
	 * @param mixed $display WP_DEBUG_DISPLAY value (null = read the constant).
	 * @return bool
	 */
	public static function debug_display_effective( $debug = null, $display = null ) {
		if ( null === $debug ) {
			$debug = defined( 'WP_DEBUG' ) ? WP_DEBUG : false;
		}
		if ( null === $display ) {
			$display = defined( 'WP_DEBUG_DISPLAY' ) ? WP_DEBUG_DISPLAY : false;
		}
		return (bool) $debug && (bool) $display;
	}

	/**
	 * Support access health objects (supportAccess, sourceAccount, hostingAccess,
	 * readiness). Options/file-hash only; never throws into the health report.
	 *
	 * @return array
	 */
	public static function support_access_payload() {
		$fallback = array(
			'supportAccess' => array( 'status' => 'not_granted', 'user' => '', 'grantedAt' => null, 'expiresAt' => null, 'pendingRequest' => false ),
			'sourceAccount' => array( 'status' => 'unknown', 'checkedAt' => null, 'message' => 'وضعیت حساب منبع در دسترس نیست.', 'walletLow' => null ),
			'hostingAccess' => array( 'status' => 'not_provided', 'panelType' => null, 'panelUrl' => null, 'submittedAt' => null ),
			'readiness'     => array(),
		);
		if ( ! class_exists( 'Mobo_Core_Support_Access' ) ) {
			return $fallback;
		}
		$out = $fallback;
		foreach ( array(
			'supportAccess' => 'health_support_access',
			'sourceAccount' => 'health_source_account',
			'hostingAccess' => 'health_hosting_access',
			'readiness'     => 'health_readiness',
		) as $key => $method ) {
			try {
				$out[ $key ] = call_user_func( array( 'Mobo_Core_Support_Access', $method ) );
			} catch ( Throwable $error ) {
				$out[ $key ] = $fallback[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Delta/batch capabilities advertised to the Backend.
	 *
	 * @return array
	 */
	public static function capabilities() {
		/* Same gated list as the REST handshake: nothing is advertised while the
		 * runner is migration-only, otherwise the Backend starts delta/batch
		 * delivery this site cannot apply yet. */
		return class_exists( 'Mobo_Core_Webhook_Batch' ) ? Mobo_Core_Webhook_Batch::capabilities() : array();
	}

	/**
	 * Batch A: the product-recovery fields of the Health body, computed live (cheap:
	 * two options + the awaiting-Variants query). Overlaid on cached snapshots.
	 *
	 * @return array
	 */
	public static function live_recovery_fields() {
		$fields = array();
		if ( class_exists( 'Mobo_Core_Revision_Recovery' ) ) {
			$fields['needFullSnapshotProducts'] = self::full_snapshot_requests();
			$fields['revisionRecovery']         = self::revision_recovery();
		}
		/* Audit-2 G10: converged vs queued must be live, not from a deferred snapshot
		 * (cheap: two aggregate reads on the revision_due index). */
		if ( class_exists( 'Mobo_Core_Migration_Kick' ) ) {
			$fields['revisionConvergence'] = Mobo_Core_Migration_Kick::revision_convergence();
			/* Audit-3: the Backend gates on these; never from a deferred snapshot.
			 * Audit-4: queue counts without a second convergence computation. */
			foreach ( Mobo_Core_Migration_Kick::live_queue_counts() as $key => $value ) {
				$fields[ $key ] = $value;
			}
		}
		return $fields;
	}

	/**
	 * Converge-page: post-upgrade convergence progress (options only), reported
	 * separately from the migration state.
	 *
	 * @return array
	 */
	public static function post_upgrade_convergence_status() {
		$progress = get_option( 'mobo_core_103473_post_upgrade_convergence_progress', array() );
		return array(
			'pending'        => '1' === (string) get_option( 'mobo_core_103473_post_upgrade_convergence_pending', '0' ),
			'deferredReason' => sanitize_key( (string) get_option( 'mobo_core_103473_post_upgrade_convergence_deferred_reason', '' ) ),
			'scan'           => class_exists( 'Mobo_Core_Sync_Health' ) && method_exists( 'Mobo_Core_Sync_Health', 'scan_progress' ) ? Mobo_Core_Sync_Health::scan_progress( 'conv' ) : array(),
			'progressAt'     => is_array( $progress ) ? absint( $progress['at'] ?? 0 ) : 0,
			'startedAt'      => absint( get_option( 'mobo_core_103473_post_upgrade_convergence_start_at', 0 ) ),
		);
	}

	/**
	 * Health freshness (10.34.78): the gate fields the Backend decides on, live,
	 * for a cached Health body. A busy runner can defer the full snapshot refresh
	 * for a long time; the rollout canary must still see the migration finish.
	 * Cheap: options, one IS_USED_LOCK, one Connection row. Build/rollback
	 * verdicts come from the cached body of the same plugin version.
	 *
	 * @param array $cached Cached Health data (body['data']).
	 * @return array
	 */
	public static function live_gate_fields( $cached ) {
		$cached = is_array( $cached ) ? $cached : array();
		$fields = array();
		$db_version     = sanitize_text_field( (string) get_option( 'mobo_core_db_version', '' ) );
		$schema_version = sanitize_text_field( (string) get_option( 'mobo_core_schema_version', '' ) );
		$schema_error   = sanitize_text_field( (string) get_option( 'mobo_core_schema_last_error', '' ) );
		$code_version   = defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '';
		$fields['pluginVersion']         = $code_version;
		$fields['pluginDatabaseVersion'] = $db_version;
		$fields['databaseSchemaVersion'] = $schema_version;
		$fields['databaseSchemaLastError'] = $schema_error;
		$fields['databaseSchemaReady']   = '' !== $code_version && $db_version === $code_version && $schema_version === $code_version
			&& '' === $schema_error && ! empty( $cached['databaseUnicode']['ready'] );
		try {
			if ( class_exists( 'Mobo_Core_Migration_Quarantine' ) ) {
				$dm        = isset( $cached['databaseMigration'] ) && is_array( $cached['databaseMigration'] ) ? $cached['databaseMigration'] : array();
				$readiness = null;
				if ( array_key_exists( 'buildIntegrity', $dm ) && array_key_exists( 'rollbackReady', $dm )
					&& class_exists( 'Mobo_Core_Remote_Updater' ) && method_exists( 'Mobo_Core_Remote_Updater', 'upgrade_readiness_with' ) ) {
					$readiness = Mobo_Core_Remote_Updater::upgrade_readiness_with( ! empty( $dm['buildIntegrity'] ), ! empty( $dm['rollbackReady'] ) );
				}
				$fields['databaseMigration'] = Mobo_Core_Migration_Quarantine::health_payload( $readiness );
			}
		} catch ( Throwable $e ) {
			unset( $e ); /* keep the cached object */
		}
		$fields['postUpgradeConvergence'] = self::post_upgrade_convergence_status();
		try {
			if ( class_exists( 'Mobo_Core_Money_Policy' ) ) {
				$fields['moneyContract'] = Mobo_Core_Money_Policy::compatibility_status( 0, true );
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
		try {
			if ( class_exists( 'Mobo_Core_Clone_Guard' ) ) {
				$fields['cloneSuspected'] = Mobo_Core_Clone_Guard::is_clone_suspected();
				$fields['siteBinding']    = Mobo_Core_Clone_Guard::health_payload();
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
		return $fields;
	}

	/** @return array */
	private static function revision_recovery() {
		if ( ! class_exists( 'Mobo_Core_Revision_Recovery' ) ) {
			return array();
		}
		try {
			return Mobo_Core_Revision_Recovery::health_payload();
		} catch ( Throwable $e ) {
			return array( 'error' => 'unavailable' );
		}
	}

	/**
	 * Product GUIDs whose delta could not be applied locally (bounded list), so the
	 * Backend can send full snapshots for deltas that were resolved from the queue.
	 *
	 * @return array
	 */
	private static function full_snapshot_requests() {
		if ( ! class_exists( 'Mobo_Core_Settings' ) ) {
			return array();
		}
		$requests = Mobo_Core_Settings::get( 'mobo_core_delta_full_snapshot_requests', array() );
		if ( ! is_array( $requests ) ) {
			$requests = array();
		}
		/* M6: deltas accepted for quarantined products were not applied; once the
		 * product is released, ask the Backend for ONE full snapshot. */
		if ( class_exists( 'Mobo_Core_Product_Delta' ) && class_exists( 'Mobo_Core_Migration_Quarantine' ) ) {
			$split = Mobo_Core_Product_Delta::split_released_quarantine_skips(
				Mobo_Core_Settings::get( Mobo_Core_Product_Delta::QUARANTINED_SKIPS_OPTION, array() ),
				array( 'Mobo_Core_Migration_Quarantine', 'is_marked' )
			);
			if ( ! empty( $split['released'] ) ) {
				/* #13: through the revision-recovery API (locked merge, up to 5000 rows);
				 * never rewrite or truncate the shared request map here. */
				$released = array_keys( $split['released'] );
				$stored   = class_exists( 'Mobo_Core_Revision_Recovery' ) && method_exists( 'Mobo_Core_Revision_Recovery', 'request_full_snapshots' )
					? Mobo_Core_Revision_Recovery::request_full_snapshots( $released, 'quarantine_released' )
					: false;
				if ( $stored ) {
					Mobo_Core_Settings::update( Mobo_Core_Product_Delta::QUARANTINED_SKIPS_OPTION, $split['remaining'], false );
					$requests = Mobo_Core_Settings::get( 'mobo_core_delta_full_snapshot_requests', array() );
					$requests = is_array( $requests ) ? $requests : array();
				}
			}
		}
		if ( class_exists( 'Mobo_Core_Revision_Recovery' ) ) {
			/* Batch A: R1 timeout sweep, then report each open request once (again
			 * after 30 minutes while unanswered) instead of on every report for 24h. */
			try {
				Mobo_Core_Revision_Recovery::sweep_awaiting_variants();
			} catch ( Throwable $e ) {
				unset( $e );
			}
			/* 10.34.79: a waiting Variable -> Simple switch re-asks its full snapshot
			 * once the confirmation window has passed (bounded retries). */
			try {
				if ( method_exists( 'Mobo_Core_Revision_Recovery', 'sweep_conversion_waiting' ) ) {
					Mobo_Core_Revision_Recovery::sweep_conversion_waiting();
				}
			} catch ( Throwable $e ) {
				unset( $e );
			}
			/* #97: give-up conditions -> problem reports (throttled, resolves cleared ones). */
			if ( class_exists( 'Mobo_Core_Problem_Wiring' ) ) {
				Mobo_Core_Problem_Wiring::sweep();
			}
			return Mobo_Core_Revision_Recovery::requests_for_report( time() );
		}
		$cutoff = time() - DAY_IN_SECONDS;
		$out    = array();
		foreach ( $requests as $guid => $row ) {
			$at = is_array( $row ) && isset( $row['at'] ) ? absint( $row['at'] ) : 0;
			if ( $at >= $cutoff ) {
				$out[] = array( 'productGuid' => (string) $guid, 'reason' => is_array( $row ) && isset( $row['reason'] ) ? (string) $row['reason'] : '', 'at' => gmdate( 'c', $at ) );
			}
		}
		return array_slice( $out, -200 );
	}

	/**
	 * Mask a secret to its last four characters ("****abcd"); '' stays ''.
	 *
	 * @param string $value Secret.
	 * @return string
	 */
	public static function mask_secret( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) { return ''; }
		return strlen( $value ) <= 4 ? '****' : '****' . substr( $value, -4 );
	}

	/**
	 * Return current local health status for REST /health.
	 *
	 * @param bool $include_license_token See build_report().
	 * @return array
	 */
	public function get_local_status( $include_license_token = false ) {
		return array(
			'success'       => true,
			'status'        => 'ok',
			'pluginVersion' => defined( 'MOBO_CORE_VERSION' ) ? MOBO_CORE_VERSION : '',
			'capabilities'  => self::capabilities(),
			'pluginBuildFingerprint' => class_exists( 'Mobo_Core_Remote_Updater' ) ? Mobo_Core_Remote_Updater::get_build_fingerprint() : '',
			'siteTime'      => gmdate( 'c' ),
			'data'          => $this->build_report( true, (bool) $include_license_token ),
			'lastReport'    => $this->get_last_report_status(),
		);
	}

	/**
	 * Get last report status for UI.
	 *
	 * @return array
	 */
	public function get_last_report_status() {
		$last_result = Mobo_Core_Settings::get( 'mobo_core_health_last_report_result', array() );

		if ( ! is_array( $last_result ) ) {
			$last_result = array();
		}

		return array(
			'enabled'       => false,
			'deliveryMode'  => 'portal-pull',
			'reportUrl'     => '',
			'lastAttemptAt' => absint( Mobo_Core_Settings::get( 'mobo_core_health_last_report_attempt_at', 0 ) ),
			'lastSuccessAt' => absint( Mobo_Core_Settings::get( 'mobo_core_health_last_report_success_at', 0 ) ),
			'lastResult'    => array(),
			'message'       => 'Portal گزارش سلامت را مستقیماً از endpoint افزونه دریافت می‌کند.',
		);
	}

	/**
	 * Save result and timestamps.
	 *
	 * @param array $result Result.
	 * @return array
	 */
	private function save_result( $result ) {
		$result['updatedAt'] = time();
		Mobo_Core_Settings::update( 'mobo_core_health_last_report_result', $result, false );

		if ( ! empty( $result['success'] ) && 'sent' === ( isset( $result['status'] ) ? $result['status'] : '' ) ) {
			Mobo_Core_Settings::update( 'mobo_core_health_last_report_success_at', time(), false );
		}

		return $result;
	}

	/**
	 * Resolve MoboCore health report URL.
	 *
	 * @return string
	 */
	private function get_report_url() {
		$base_url = class_exists( 'Mobo_Core_Connection_Repository' ) ? (string) Mobo_Core_Connection_Repository::get_runtime_base_url( '' ) : '';
		if ( '' === trim( (string) $base_url ) ) {
			$base_url = apply_filters( 'mobo_core_api_base_url', '' );
		}

		if ( '' === trim( (string) $base_url ) ) {
			$base_url = (string) Mobo_Core_Settings::get( 'mobo_core_api_base_url', '' );
		}

		if ( '' === trim( (string) $base_url ) ) {
			return '';
		}

		return trailingslashit( esc_url_raw( $base_url ) ) . 'api/site-health/report';
	}


	/**
	 * Return a compact, non-secret PHP/runtime summary suitable for health reports.
	 * Raw phpinfo output is intentionally never sent.
	 *
	 * @return array
	 */
	private function get_php_info_summary() {
		$extensions = get_loaded_extensions();
		sort( $extensions, SORT_NATURAL | SORT_FLAG_CASE );

		return array(
			'sapi'               => PHP_SAPI,
			'os'                 => PHP_OS_FAMILY,
			'iniFile'            => Mobo_Core_Environment::ini_file(),
			'memoryLimit'        => Mobo_Core_Environment::ini( 'memory_limit' ),
			'maxExecutionTime'   => Mobo_Core_Environment::ini( 'max_execution_time' ),
			'maxInputVars'       => Mobo_Core_Environment::ini( 'max_input_vars' ),
			'postMaxSize'        => Mobo_Core_Environment::ini( 'post_max_size' ),
			'uploadMaxFilesize'  => Mobo_Core_Environment::ini( 'upload_max_filesize' ),
			'extensions'         => array_values( $extensions ),
		);
	}

	/**
	 * Detect the active WordPress image stack and WebP support.
	 *
	 * @return array
	 */
	private function get_image_processing_stats( $allow_write_probe = true ) {
		$gd_loaded       = extension_loaded( 'gd' );
		$gd_webp         = $gd_loaded && function_exists( 'imagewebp' );
		$imagick_loaded  = extension_loaded( 'imagick' ) && class_exists( 'Imagick' );
		$imagick_webp    = false;

		if ( $imagick_loaded ) {
			try {
				$formats = Imagick::queryFormats( 'WEBP' );
				$imagick_webp = ! empty( $formats );
			} catch ( Throwable $error ) {
				$imagick_webp = false;
			}
		}

		$wp_webp = function_exists( 'wp_image_editor_supports' ) ? wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ) : ( $gd_webp || $imagick_webp );
		$uploads = wp_upload_dir();
		$probe   = $this->get_storage_write_probe( $allow_write_probe );
		$automation = class_exists( 'Mobo_Core_Image_Refresh_Automation' ) ? Mobo_Core_Image_Refresh_Automation::get_status() : array();

		$uploads_writable = empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) && wp_is_writable( $uploads['basedir'] );
		$uploads_error    = ! empty( $uploads['error'] ) ? (string) $uploads['error'] : '';
		if ( $uploads_writable && isset( $probe['ok'] ) && false === (bool) $probe['ok'] ) {
			$uploads_writable = false;
			$uploads_error    = isset( $probe['error'] ) && '' !== trim( (string) $probe['error'] )
				? (string) $probe['error']
				: 'آزمون نوشتن واقعی در uploads ناموفق بود.';
		}

		return array(
			'gdLoaded'          => $gd_loaded,
			'gdWebp'            => $gd_webp,
			'imagickLoaded'     => $imagick_loaded,
			'imagickWebp'       => $imagick_webp,
			'wordpressWebp'     => (bool) $wp_webp,
			'uploadsWritable'   => $uploads_writable,
			'uploadsError'      => sanitize_text_field( $uploads_error ),
			/* Review (decay2) #1: slices in a row with due images and no started unit. */
			'importStarvedSlices' => class_exists( 'Mobo_Core_Image_Sync' ) && method_exists( 'Mobo_Core_Image_Sync', 'starved_state' ) ? Mobo_Core_Image_Sync::starved_state()['slices'] : 0,
			'writeProbeOk'      => isset( $probe['ok'] ) ? (bool) $probe['ok'] : null,
			'writeProbeStatus'  => isset( $probe['status'] ) ? sanitize_key( (string) $probe['status'] ) : 'unavailable',
			'writeProbeError'   => isset( $probe['error'] ) ? sanitize_text_field( (string) $probe['error'] ) : '',
			'refreshAutomationEnabled'         => ! empty( $automation['enabled'] ),
			'refreshAutomationPaused'          => ! empty( $automation['paused'] ),
			'refreshAutomationDeleteApproved'  => ! empty( $automation['deleteApproved'] ),
			'refreshAutomationStep'            => absint( isset( $automation['currentStep'] ) ? $automation['currentStep'] : 0 ),
			'refreshAutomationStatus'          => isset( $automation['status'] ) ? sanitize_key( (string) $automation['status'] ) : 'idle',
			'refreshAutomationWaitingApproval' => isset( $automation['waitingApproval'] ) ? sanitize_key( (string) $automation['waitingApproval'] ) : '',
			'refreshAutomationLastRunAt'        => absint( isset( $automation['lastRunAt'] ) ? $automation['lastRunAt'] : 0 ),
			'refreshAutomationMessage'          => isset( $automation['message'] ) ? sanitize_text_field( (string) $automation['message'] ) : '',
		);
	}

	/**
	 * @return array
	 */
	private function get_sync_status() {
		$sync = new Mobo_Core_Product_Sync();
		return $sync->get_manual_sync_status();
	}

	/**
	 * @param array $sync_status Sync status.
	 * @return int
	 */
	private function get_last_sync_success_timestamp( $sync_status ) {
		if ( ! is_array( $sync_status ) ) {
			return 0;
		}

		if ( ! empty( $sync_status['isDone'] ) && ! empty( $sync_status['completedAt'] ) ) {
			return absint( $sync_status['completedAt'] );
		}

		return absint( Mobo_Core_Settings::get( 'mobo_core_last_sync_success_at', 0 ) );
	}

	/**
	 * @param array $cron_status Cron status.
	 * @return int
	 */
	private function get_last_webhook_success_timestamp( $cron_status ) {
		if ( ! is_array( $cron_status ) || empty( $cron_status['lastResult'] ) || ! is_array( $cron_status['lastResult'] ) ) {
			return 0;
		}

		return $this->extract_webhook_success_timestamp_from_runner_result( $cron_status['lastResult'] );
	}

	/**
	 * Resolve webhook-success evidence from single- or multi-Connection runner results.
	 *
	 * @param array $result Runner result.
	 * @return int
	 */
	private function extract_webhook_success_timestamp_from_runner_result( $result ) {
		if ( ! is_array( $result ) ) {
			return 0;
		}

		$latest = 0;
		if ( ! empty( $result['success'] ) && ! empty( $result['webhookQueue'] ) && is_array( $result['webhookQueue'] ) ) {
			$status = isset( $result['webhookQueue']['status'] ) ? sanitize_key( (string) $result['webhookQueue']['status'] ) : '';
			if ( in_array( $status, array( 'processed', 'empty' ), true ) ) {
				$latest = isset( $result['executedAt'] ) ? absint( $result['executedAt'] ) : 0;
			}
		}

		if ( isset( $result['connections'] ) && is_array( $result['connections'] ) ) {
			foreach ( $result['connections'] as $connection_result ) {
				if ( ! is_array( $connection_result ) || empty( $connection_result['result'] ) || ! is_array( $connection_result['result'] ) ) {
					continue;
				}
				$latest = max(
					$latest,
					$this->extract_webhook_success_timestamp_from_runner_result( $connection_result['result'] )
				);
			}
		}

		return $latest;
	}

	/**
	 * @return array
	 */

	/**
	 * Get image queue stats.
	 *
	 * @return array
	 */
	private function get_image_queue_stats() {
		$empty = array( 'pending' => 0, 'attaching' => 0, 'failed' => 0, 'recentFailed' => 0, 'due' => 0, 'nextRetryAt' => '', 'oldestPendingAt' => '' );
		if ( ! class_exists( 'Mobo_Core_Image_Queue' ) || ! Mobo_Core_Image_Queue::table_exists() ) {
			return $empty;
		}

		$summaries = array();
		if ( class_exists( 'Mobo_Core_Connection_Repository' ) && class_exists( 'Mobo_Core_Connection_Context' ) ) {
			foreach ( Mobo_Core_Connection_Repository::list_enabled() as $connection ) {
				$connection_id = is_array( $connection ) ? absint( $connection['id'] ?? 0 ) : 0;
				if ( $connection_id <= 0 ) {
					continue;
				}
				$summaries[] = Mobo_Core_Connection_Context::run(
					$connection_id,
					static function () {
						$queue = new Mobo_Core_Image_Queue();
						return $queue->get_summary();
					}
				);
			}
		}

		if ( empty( $summaries ) ) {
			$queue = new Mobo_Core_Image_Queue();
			$summaries[] = $queue->get_summary();
		}

		$result = $empty;
		foreach ( $summaries as $summary ) {
			if ( ! is_array( $summary ) ) {
				continue;
			}
			$result['pending']   += absint( isset( $summary['pending'] ) ? $summary['pending'] : 0 );
			$result['attaching'] += absint( isset( $summary['attaching'] ) ? $summary['attaching'] : 0 );
			$result['failed']    += absint( isset( $summary['failed'] ) ? $summary['failed'] : 0 );
			$result['recentFailed'] += absint( isset( $summary['recentFailed'] ) ? $summary['recentFailed'] : 0 );
			$result['due']       += absint( isset( $summary['due'] ) ? $summary['due'] : 0 );

			$oldest = isset( $summary['oldestPendingAt'] ) ? (string) $summary['oldestPendingAt'] : '';
			if ( '' !== $oldest && ( '' === $result['oldestPendingAt'] || strcmp( $oldest, $result['oldestPendingAt'] ) < 0 ) ) {
				$result['oldestPendingAt'] = $oldest;
			}

			$retry = isset( $summary['nextRetryAt'] ) ? (string) $summary['nextRetryAt'] : '';
			if ( '' !== $retry && ( '' === $result['nextRetryAt'] || strcmp( $retry, $result['nextRetryAt'] ) < 0 ) ) {
				$result['nextRetryAt'] = $retry;
			}
		}

		return $result;
	}

	private function get_webhook_queue_stats() {
		$pending   = 0;
		$failed    = 0;
		$oldest_at = '';

		if ( class_exists( 'Mobo_Core_Sync_Event_Store' ) && Mobo_Core_Sync_Event_Store::table_exists() ) {
			$summaries = array();

			if ( class_exists( 'Mobo_Core_Connection_Repository' ) && class_exists( 'Mobo_Core_Connection_Context' ) ) {
				foreach ( Mobo_Core_Connection_Repository::list_enabled() as $connection ) {
					$connection_id = is_array( $connection ) ? absint( $connection['id'] ?? 0 ) : 0;
					if ( $connection_id <= 0 ) {
						continue;
					}
					$summaries[] = Mobo_Core_Connection_Context::run(
						$connection_id,
						static function () {
							$event_store = new Mobo_Core_Sync_Event_Store();
							return $event_store->get_summary();
						}
					);
				}
			}

			if ( empty( $summaries ) ) {
				$event_store = new Mobo_Core_Sync_Event_Store();
				$summaries[] = $event_store->get_summary();
			}

			foreach ( $summaries as $summary ) {
				if ( ! is_array( $summary ) ) {
					continue;
				}
				$pending += absint( isset( $summary['pendingCount'] ) ? $summary['pendingCount'] : 0 );
				/* Current failures only: actionable, recent and not expired. Inherited
				 * 10.33.67 history (old/expired/superseded rows) is not a delivery
				 * health problem; it stays visible in the admin queue view. */
				$failed  += absint( isset( $summary['recentActionableFailedCount'] ) ? $summary['recentActionableFailedCount'] : ( isset( $summary['actionableFailedCount'] ) ? $summary['actionableFailedCount'] : ( isset( $summary['failedCount'] ) ? $summary['failedCount'] : 0 ) ) );

				$candidate = isset( $summary['oldestPendingAt'] ) ? (string) $summary['oldestPendingAt'] : '';
				if ( '' !== $candidate && ( '' === $oldest_at || strcmp( $candidate, $oldest_at ) < 0 ) ) {
					$oldest_at = $candidate;
				}
			}
		}

		/* MOBO-HEALTH-SYNC-LICENSE-HARDENING-r1: legacy file counts are collected in background. */
		$failed_files       = 0;
		$failed_files_stale = false;
		if ( class_exists( 'Mobo_Core_Health_Read_Cache' ) ) {
			$mobo_legacy_webhook = Mobo_Core_Health_Read_Cache::get_legacy_webhook_file_stats();
			$failed_files        = isset( $mobo_legacy_webhook['failed'] ) ? absint( $mobo_legacy_webhook['failed'] ) : 0;
			$failed_files_stale  = ! empty( $mobo_legacy_webhook['stale'] );
			$pending += isset( $mobo_legacy_webhook['pending'] ) ? absint( $mobo_legacy_webhook['pending'] ) : 0;
			$failed  += $failed_files;
		}

		return array(
			'pending'         => $pending,
			'failed'          => $failed,
			/* UI audit #20: the part of "failed" that is fallback files kept for
			 * up to 30 days, so the admin can show it apart from current events. */
			'failedFiles'      => $failed_files,
			'failedFilesStale' => $failed_files_stale,
			'oldestPendingAt' => $oldest_at,
		);
	}

	/**
	 * @param array $sync_status Sync status.
	 * @return int
	 */
	private function get_pending_sync_jobs( $sync_status ) {
		if ( ! is_array( $sync_status ) || empty( $sync_status['isRunning'] ) ) {
			return 0;
		}

		$remaining = isset( $sync_status['remainingProducts'] ) ? absint( $sync_status['remainingProducts'] ) : 0;
		$queued    = isset( $sync_status['queuedProducts'] ) ? absint( $sync_status['queuedProducts'] ) : 0;

		return max( 1, $remaining + $queued );
	}

	/**
	 * @return array
	 */
	private function get_log_stats() {
		$debug_path = $this->resolve_debug_log_path();
		$error_path = Mobo_Core_Environment::ini( 'error_log' );

		return array(
			'debug_log_path'          => $debug_path,
			'debug_log_size_bytes'    => $this->safe_file_size( $debug_path ),
			'php_error_log_path'      => $error_path,
			'php_error_log_size_bytes'=> $this->safe_file_size( $error_path ),
		);
	}

	/**
	 * @return string
	 */
	private function resolve_debug_log_path() {
		if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && '' !== trim( WP_DEBUG_LOG ) ) {
			return (string) WP_DEBUG_LOG;
		}

		return trailingslashit( WP_CONTENT_DIR ) . 'debug.log';
	}

	/**
	 * @param string $path File path.
	 * @return int|null
	 */
	private function safe_file_size( $path ) {
		$path = (string) $path;

		if ( '' === trim( $path ) || ! file_exists( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		$size = @filesize( $path );
		return false === $size ? null : (int) $size;
	}

	/**
	 * @return array
	 */
	private function get_wordpress_memory_stats() {
		$wp_memory     = defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : '';
		$wp_max_memory = defined( 'WP_MAX_MEMORY_LIMIT' ) ? (string) WP_MAX_MEMORY_LIMIT : '';

		return array(
			'wp_memory_limit_raw'       => $wp_memory,
			'wp_memory_limit_bytes'     => $this->parse_size_to_bytes( $wp_memory ),
			'wp_max_memory_limit_raw'   => $wp_max_memory,
			'wp_max_memory_limit_bytes' => $this->parse_size_to_bytes( $wp_max_memory ),
		);
	}

	/**
	 * @return array
	 */
	private function get_environment_stats() {
		global $wpdb;

		$theme = wp_get_theme();
		$active_plugins = (array) get_option( 'active_plugins', array() );

		return array(
			'web_server'           => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'server_name'          => isset( $_SERVER['SERVER_NAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_NAME'] ) ) : '',
			'database_version'     => is_object( $wpdb ) && method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : '',
			'active_theme'         => $theme && $theme->exists() ? $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) : '',
			'active_plugins_count' => count( $active_plugins ),
			'opcache_enabled'      => function_exists( 'opcache_get_status' ) ? (bool) @opcache_get_status( false ) : null,
		);
	}

	/**
	 * @return array
	 */
	private function get_cache_stats() {
		$active_plugins = (array) get_option( 'active_plugins', array() );
		$cache_plugins  = array();

		$known = array(
			'litespeed-cache/litespeed-cache.php'       => 'LiteSpeed Cache',
			'wp-rocket/wp-rocket.php'                   => 'WP Rocket',
			'w3-total-cache/w3-total-cache.php'         => 'W3 Total Cache',
			'wp-super-cache/wp-cache.php'               => 'WP Super Cache',
			'wp-fastest-cache/wpFastestCache.php'       => 'WP Fastest Cache',
			'autoptimize/autoptimize.php'               => 'Autoptimize',
			'sg-cachepress/sg-cachepress.php'           => 'SiteGround Optimizer',
			'cache-enabler/cache-enabler.php'           => 'Cache Enabler',
			'breeze/breeze.php'                         => 'Breeze',
			'redis-cache/redis-cache.php'               => 'Redis Object Cache',
		);

		foreach ( $known as $plugin_file => $label ) {
			if ( in_array( $plugin_file, $active_plugins, true ) ) {
				$cache_plugins[] = $label;
			}
		}

		$advanced_cache = file_exists( WP_CONTENT_DIR . '/advanced-cache.php' );
		$object_cache   = wp_using_ext_object_cache();

		$cache_system = 'none';
		if ( ! empty( $cache_plugins ) ) {
			$cache_system = implode( ', ', $cache_plugins );
		} elseif ( $advanced_cache ) {
			$cache_system = 'advanced-cache.php';
		} elseif ( $object_cache ) {
			$cache_system = 'external-object-cache';
		}

		return array(
			'object_cache_enabled'   => $object_cache,
			'advanced_cache_enabled' => $advanced_cache,
			'page_cache_detected'    => $advanced_cache || ! empty( $cache_plugins ),
			'cache_system'           => $cache_system,
			'cache_plugins'          => $cache_plugins,
		);
	}

	/**
	 * @param string $value Size string.
	 * @return int|null
	 */
	private function parse_size_to_bytes( $value ) {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			return null;
		}

		$unit = strtolower( substr( $value, -1 ) );
		$number = (float) $value;

		switch ( $unit ) {
			case 'g':
				$number *= 1024;
				// no break
			case 'm':
				$number *= 1024;
				// no break
			case 'k':
				$number *= 1024;
				break;
		}

		return $number > 0 ? (int) round( $number ) : null;
	}

	/**
	 * Return storage statistics without confusing server filesystem capacity with
	 * the hosting account quota. The legacy disk* fields are populated only when
	 * an account-level quota is known. Filesystem capacity is reported separately.
	 *
	 * @return array
	 */
	private function get_disk_stats( $allow_remote_quota = true ) {
		try {
			return $this->build_disk_stats( $allow_remote_quota );
		} catch ( Throwable $error ) {
			return $this->get_unavailable_disk_stats( 'بررسی فضای ذخیره‌سازی در دسترس نیست.' );
		}
	}

	/**
	 * Build storage statistics. All callers use get_disk_stats(), which provides
	 * the final Throwable boundary for the Site Health endpoint.
	 *
	 * @return array
	 */
	private function build_disk_stats( $allow_remote_quota = true ) {
		$filesystem_free    = $this->safe_disk_free_space( ABSPATH );
		$filesystem_total   = $this->safe_disk_total_space( ABSPATH );
		$filesystem_percent = null;

		if ( null !== $filesystem_free && null !== $filesystem_total && $filesystem_total > 0 ) {
			$filesystem_percent = round( ( $filesystem_free / $filesystem_total ) * 100, 2 );
		}

		try {
			$quota = $this->get_hosting_quota_stats( $allow_remote_quota );
		} catch ( Throwable $error ) {
			$quota = $this->get_unavailable_quota_stats( 'بررسی سهمیه اکانت در دسترس نیست.' );
		}

		try {
			$probe = $this->get_storage_write_probe( $allow_remote_quota );
		} catch ( Throwable $error ) {
			$probe = $this->get_unavailable_write_probe( 'آزمون نوشتن در uploads در دسترس نیست.' );
		}

		$metric_scope  = 'filesystem_only';
		$metric_source = 'php_disk_functions';
		$metric_note   = 'این مقدار ظرفیت Filesystem سرور است و سهمیه اکانت هاست محسوب نمی‌شود.';
		$free          = null;
		$total         = null;
		$percent       = null;

		if ( ! empty( $quota['available'] ) ) {
			$metric_source = isset( $quota['source'] ) ? sanitize_key( (string) $quota['source'] ) : 'hosting_quota';

			if ( ! empty( $quota['unlimited'] ) ) {
				$metric_scope = 'account_unlimited';
				$metric_note  = 'سهمیه اکانت هاست نامحدود گزارش شده است.';
			} else {
				$metric_scope = 'account_quota';
				$metric_note  = 'مقادیر دیسک از سهمیه اکانت هاست محاسبه شده‌اند.';
				$free         = isset( $quota['free'] ) ? $quota['free'] : null;
				$total        = isset( $quota['limit'] ) ? $quota['limit'] : null;
				$percent      = isset( $quota['free_percent'] ) ? $quota['free_percent'] : null;
			}
		} elseif ( null === $filesystem_free && null === $filesystem_total ) {
			$metric_scope  = 'unavailable';
			$metric_source = 'unavailable';
			$metric_note   = 'اطلاعات سهمیه اکانت و ظرفیت Filesystem در دسترس PHP نیست.';
		}

		return array(
			// Backward-compatible fields. Deliberately null without account quota.
			'free'                     => $free,
			'total'                    => $total,
			'percent'                  => $percent,
			'metric_scope'             => $metric_scope,
			'metric_source'            => $metric_source,
			'metric_note'              => $metric_note,
			'account_available'        => ! empty( $quota['available'] ),
			'account_unlimited'        => ! empty( $quota['unlimited'] ),
			'account_used'             => isset( $quota['used'] ) ? $quota['used'] : null,
			'account_limit'            => isset( $quota['limit'] ) ? $quota['limit'] : null,
			'account_free'             => isset( $quota['free'] ) ? $quota['free'] : null,
			'account_free_percent'     => isset( $quota['free_percent'] ) ? $quota['free_percent'] : null,
			'account_under_limit'      => isset( $quota['under_limit'] ) ? $quota['under_limit'] : null,
			'account_inodes_used'      => isset( $quota['inodes_used'] ) ? $quota['inodes_used'] : null,
			'account_inodes_limit'     => isset( $quota['inodes_limit'] ) ? $quota['inodes_limit'] : null,
			'account_inodes_free'      => isset( $quota['inodes_free'] ) ? $quota['inodes_free'] : null,
			'account_inodes_percent'   => isset( $quota['inodes_free_percent'] ) ? $quota['inodes_free_percent'] : null,
			'account_under_inode_limit'=> isset( $quota['under_inode_limit'] ) ? $quota['under_inode_limit'] : null,
			'quota_error'              => isset( $quota['error'] ) ? sanitize_text_field( (string) $quota['error'] ) : '',
			'filesystem_free'          => $filesystem_free,
			'filesystem_total'         => $filesystem_total,
			'filesystem_percent'       => $filesystem_percent,
			'write_probe'              => $probe,
		);
	}

	/**
	 * Resolve account-level hosting quota data.
	 *
	 * Integrations may provide data through the mobo_core_hosting_quota_stats
	 * filter. cPanel UAPI is also supported when the following wp-config.php
	 * constants are explicitly configured: MOBO_CORE_CPANEL_QUOTA_URL,
	 * MOBO_CORE_CPANEL_USERNAME and MOBO_CORE_CPANEL_API_TOKEN.
	 *
	 * @return array
	 */
	private function get_hosting_quota_stats( $allow_remote = true ) {
		try {
			$filtered = apply_filters( 'mobo_core_hosting_quota_stats', null, ABSPATH );
			if ( is_array( $filtered ) ) {
				$normalized = $this->normalize_hosting_quota_stats( $filtered, 'filter' );
				if ( ! empty( $normalized['available'] ) ) {
					return $normalized;
				}
			}

			if (
				! defined( 'MOBO_CORE_CPANEL_QUOTA_URL' ) ||
				! defined( 'MOBO_CORE_CPANEL_USERNAME' ) ||
				! defined( 'MOBO_CORE_CPANEL_API_TOKEN' )
			) {
				return array(
					'available' => false,
					'source'    => 'none',
					'error'     => '',
				);
			}

			$url      = trim( (string) MOBO_CORE_CPANEL_QUOTA_URL );
			$username = trim( (string) MOBO_CORE_CPANEL_USERNAME );
			$token    = trim( (string) MOBO_CORE_CPANEL_API_TOKEN );

			if ( '' === $url || '' === $username || '' === $token ) {
				return array(
					'available' => false,
					'source'    => 'cpanel_uapi',
					'error'     => 'تنظیمات cPanel UAPI ناقص است.',
				);
			}

			if ( false === strpos( $url, '/execute/' ) ) {
				$url = untrailingslashit( $url ) . '/execute/Quota/get_quota_info';
			}

			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || 'https' !== strtolower( (string) $parts['scheme'] ) ) {
				return array(
					'available' => false,
					'source'    => 'cpanel_uapi',
					'error'     => 'آدرس cPanel UAPI باید یک URL معتبر HTTPS باشد.',
				);
			}

			$cache_key = 'mobo_core_cpanel_quota_' . md5( strtolower( $url . '|' . $username ) );
			$cached    = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}

			/* Optional cPanel quota lookup must never block wp-admin or Portal health. */
			if ( ! $allow_remote ) {
				return array(
					'available' => false,
					'source'    => 'cpanel_uapi_deferred',
					'error'     => '',
				);
			}

			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => 8,
					'redirection' => 0,
					'sslverify'   => true,
					'headers'     => array(
						'Accept'        => 'application/json',
						'Authorization' => 'cpanel ' . $username . ':' . $token,
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				$result = array(
					'available' => false,
					'source'    => 'cpanel_uapi',
					'error'     => 'اتصال به cPanel UAPI ناموفق بود. (' . sanitize_key( (string) $response->get_error_code() ) . ')',
				);
				set_transient( $cache_key, $result, 5 * MINUTE_IN_SECONDS );
				return $result;
			}

			$status_code = absint( wp_remote_retrieve_response_code( $response ) );
			$body        = json_decode( (string) wp_remote_retrieve_body( $response ), true );

			if ( 200 !== $status_code || ! is_array( $body ) || empty( $body['status'] ) || empty( $body['data'] ) || ! is_array( $body['data'] ) ) {
				$result = array(
					'available' => false,
					'source'    => 'cpanel_uapi',
					'error'     => 'پاسخ معتبر سهمیه از cPanel UAPI دریافت نشد. HTTP ' . $status_code,
				);
				set_transient( $cache_key, $result, 5 * MINUTE_IN_SECONDS );
				return $result;
			}

			$data = $body['data'];
			$raw  = array(
				'used'              => $this->megabytes_to_bytes( isset( $data['megabytes_used'] ) ? $data['megabytes_used'] : null ),
				'limit'             => $this->megabytes_to_bytes( isset( $data['megabyte_limit'] ) ? $data['megabyte_limit'] : null ),
				'free'              => $this->megabytes_to_bytes( isset( $data['megabytes_remain'] ) ? $data['megabytes_remain'] : null ),
				'unlimited'         => isset( $data['megabyte_limit'] ) && is_numeric( $data['megabyte_limit'] ) && (float) $data['megabyte_limit'] <= 0,
				'under_limit'       => isset( $data['under_megabyte_limit'] ) ? (bool) absint( $data['under_megabyte_limit'] ) : null,
				'inodes_used'       => isset( $data['inodes_used'] ) && is_numeric( $data['inodes_used'] ) ? (int) $data['inodes_used'] : null,
				'inodes_limit'      => isset( $data['inode_limit'] ) && is_numeric( $data['inode_limit'] ) ? (int) $data['inode_limit'] : null,
				'inodes_free'       => isset( $data['inodes_remain'] ) && is_numeric( $data['inodes_remain'] ) ? (int) $data['inodes_remain'] : null,
				'under_inode_limit' => isset( $data['under_inode_limit'] ) ? (bool) absint( $data['under_inode_limit'] ) : null,
			);

			$result = $this->normalize_hosting_quota_stats( $raw, 'cpanel_uapi' );
			set_transient( $cache_key, $result, 10 * MINUTE_IN_SECONDS );

			return $result;
		} catch ( Throwable $error ) {
			return $this->get_unavailable_quota_stats( 'بررسی سهمیه اکانت در دسترس نیست.' );
		}
	}

	/**
	 * Normalize quota values from filters or cPanel.
	 *
	 * @param array  $stats  Raw stats.
	 * @param string $source Source name.
	 * @return array
	 */
	private function normalize_hosting_quota_stats( $stats, $source ) {
		$used      = isset( $stats['used'] ) && is_numeric( $stats['used'] ) ? max( 0, (int) $stats['used'] ) : null;
		$limit     = isset( $stats['limit'] ) && is_numeric( $stats['limit'] ) ? max( 0, (int) $stats['limit'] ) : null;
		$free      = isset( $stats['free'] ) && is_numeric( $stats['free'] ) ? max( 0, (int) $stats['free'] ) : null;
		$unlimited = ! empty( $stats['unlimited'] );

		if ( ! $unlimited && null !== $limit && $limit > 0 ) {
			if ( null === $free && null !== $used ) {
				$free = max( 0, $limit - $used );
			}
			if ( null === $used && null !== $free ) {
				$used = max( 0, $limit - $free );
			}
		}

		$free_percent = null;
		if ( ! $unlimited && null !== $limit && $limit > 0 && null !== $free ) {
			$free_percent = round( min( 100, max( 0, ( $free / $limit ) * 100 ) ), 2 );
		}

		$inodes_used  = isset( $stats['inodes_used'] ) && is_numeric( $stats['inodes_used'] ) ? max( 0, (int) $stats['inodes_used'] ) : null;
		$inodes_limit = isset( $stats['inodes_limit'] ) && is_numeric( $stats['inodes_limit'] ) ? max( 0, (int) $stats['inodes_limit'] ) : null;
		$inodes_free  = isset( $stats['inodes_free'] ) && is_numeric( $stats['inodes_free'] ) ? max( 0, (int) $stats['inodes_free'] ) : null;

		if ( null !== $inodes_limit && $inodes_limit > 0 ) {
			if ( null === $inodes_free && null !== $inodes_used ) {
				$inodes_free = max( 0, $inodes_limit - $inodes_used );
			}
			if ( null === $inodes_used && null !== $inodes_free ) {
				$inodes_used = max( 0, $inodes_limit - $inodes_free );
			}
		}

		$inodes_free_percent = null;
		if ( null !== $inodes_limit && $inodes_limit > 0 && null !== $inodes_free ) {
			$inodes_free_percent = round( min( 100, max( 0, ( $inodes_free / $inodes_limit ) * 100 ) ), 2 );
		}

		$available = $unlimited || ( null !== $limit && $limit > 0 );

		return array(
			'available'           => $available,
			'source'              => sanitize_key( (string) $source ),
			'used'                => $used,
			'limit'               => $limit,
			'free'                => $free,
			'free_percent'        => $free_percent,
			'unlimited'           => $unlimited,
			'under_limit'         => isset( $stats['under_limit'] ) ? (bool) $stats['under_limit'] : ( $available && ! $unlimited && null !== $free ? $free > 0 : null ),
			'inodes_used'         => $inodes_used,
			'inodes_limit'        => $inodes_limit,
			'inodes_free'         => $inodes_free,
			'inodes_free_percent' => $inodes_free_percent,
			'under_inode_limit'   => isset( $stats['under_inode_limit'] ) ? (bool) $stats['under_inode_limit'] : ( null !== $inodes_limit && $inodes_limit > 0 && null !== $inodes_free ? $inodes_free > 0 : null ),
			'error'               => isset( $stats['error'] ) ? sanitize_text_field( (string) $stats['error'] ) : '',
		);
	}

	/**
	 * Perform a real, cached write test inside uploads. is_writable() may still
	 * return true after a hosting account has exhausted its byte or inode quota.
	 *
	 * @return array
	 */
	private function get_storage_write_probe( $allow_live_probe = true ) {
		$probe_filename = '';

		try {
			$cache_key = 'mobo_core_storage_write_probe_v1';
			$cached    = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}

			if ( ! $allow_live_probe ) {
				return array(
					'ok'         => null,
					'status'     => 'deferred',
					'error'      => '',
					'checked_at' => 0,
					'bytes'      => 0,
					'path'       => '',
				);
			}

			$checked_at = time();
			$bytes      = 64 * 1024;
			$uploads    = wp_upload_dir();
			$basedir    = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
			$result     = array(
				'ok'         => false,
				'status'     => 'failed',
				'error'      => '',
				'checked_at' => $checked_at,
				'bytes'      => $bytes,
				'path'       => $basedir,
			);

			if ( ! empty( $uploads['error'] ) ) {
				$result['error'] = sanitize_text_field( (string) $uploads['error'] );
				set_transient( $cache_key, $result, 5 * MINUTE_IN_SECONDS );
				return $result;
			}

			if ( '' === $basedir || ( ! is_dir( $basedir ) && ! wp_mkdir_p( $basedir ) ) ) {
				$result['error'] = 'پوشه uploads وجود ندارد یا قابل ایجاد نیست.';
				set_transient( $cache_key, $result, 5 * MINUTE_IN_SECONDS );
				return $result;
			}

			if ( ! wp_is_writable( $basedir ) ) {
				$result['error'] = 'پوشه uploads بر اساس مجوزهای Filesystem قابل نوشتن نیست.';
				set_transient( $cache_key, $result, 5 * MINUTE_IN_SECONDS );
				return $result;
			}

			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$filesystem = new WP_Filesystem_Direct( null );
			$filename       = trailingslashit( $basedir ) . '.mobo-core-write-probe-' . wp_generate_password( 12, false, false ) . '.tmp';
			$probe_filename = $filename;
			$payload        = str_repeat( 'M', $bytes );

			if ( function_exists( 'error_clear_last' ) ) {
				error_clear_last();
			}

			$written_ok = $filesystem->put_contents( $filename, $payload, FS_CHMOD_FILE );
			$actual_size = $written_ok ? $filesystem->size( $filename ) : false;
			$deleted     = $written_ok ? $filesystem->delete( $filename, false, 'f' ) : false;
			$probe_filename = $deleted ? '' : $filename;

			if ( $written_ok && false !== $actual_size && (int) $actual_size >= $bytes ) {
				$result['ok']     = true;
				$result['status'] = $deleted ? 'ok' : 'ok_cleanup_failed';
				if ( ! $deleted ) {
					$result['error'] = 'نوشتن موفق بود اما حذف فایل آزمایشی ناموفق بود.';
				}
			} else {
				$result['error'] = $this->get_last_php_error_message( 'نوشتن واقعی در uploads کامل نشد؛ سهمیه دیسک، inode یا مجوز نوشتن را بررسی کنید.' );
			}

			set_transient( $cache_key, $result, $result['ok'] ? 10 * MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
			return $result;
		} catch ( Throwable $error ) {
			try {
				if ( '' !== $probe_filename ) {
					wp_delete_file( $probe_filename );
				}
			} catch ( Throwable $cleanup_error ) {
				// Cleanup must never make Site Health fail.
			}

			return $this->get_unavailable_write_probe( 'آزمون نوشتن در uploads در دسترس نیست.' );
		}
	}

	/**
	 * Return a stable account-quota fallback without exposing exception details.
	 *
	 * @param string $message Public diagnostic message.
	 * @return array
	 */
	private function get_unavailable_quota_stats( $message ) {
		return array(
			'available' => false,
			'source'    => 'unavailable',
			'error'     => (string) $message,
		);
	}

	/**
	 * Return a stable storage write-probe fallback.
	 *
	 * @param string $message Public diagnostic message.
	 * @return array
	 */
	private function get_unavailable_write_probe( $message ) {
		return array(
			'ok'         => null,
			'status'     => 'unavailable',
			'error'      => (string) $message,
			'checked_at' => time(),
			'bytes'      => 0,
			'path'       => '',
		);
	}

	/**
	 * Return a complete storage fallback so Site Health remains available even
	 * when a hosting integration, filter, filesystem function or write probe
	 * throws an unexpected Throwable.
	 *
	 * @param string $message Public diagnostic message.
	 * @return array
	 */
	private function get_unavailable_disk_stats( $message ) {
		return array(
			'free'                      => null,
			'total'                     => null,
			'percent'                   => null,
			'metric_scope'              => 'unavailable',
			'metric_source'             => 'unavailable',
			'metric_note'               => (string) $message,
			'account_available'         => false,
			'account_unlimited'         => false,
			'account_used'              => null,
			'account_limit'             => null,
			'account_free'              => null,
			'account_free_percent'      => null,
			'account_under_limit'       => null,
			'account_inodes_used'       => null,
			'account_inodes_limit'      => null,
			'account_inodes_free'       => null,
			'account_inodes_percent'    => null,
			'account_under_inode_limit' => null,
			'quota_error'               => (string) $message,
			'filesystem_free'           => null,
			'filesystem_total'          => null,
			'filesystem_percent'        => null,
			'write_probe'               => $this->get_unavailable_write_probe( $message ),
		);
	}

	/**
	 * @param mixed $megabytes Megabytes.
	 * @return int|null
	 */
	private function megabytes_to_bytes( $megabytes ) {
		if ( ! is_numeric( $megabytes ) ) {
			return null;
		}

		return (int) round( max( 0, (float) $megabytes ) * 1024 * 1024 );
	}

	/**
	 * @param string $fallback Fallback message.
	 * @return string
	 */
	private function get_last_php_error_message( $fallback ) {
		$error = error_get_last();
		if ( is_array( $error ) && ! empty( $error['message'] ) ) {
			return sanitize_text_field( (string) $error['message'] );
		}

		return sanitize_text_field( (string) $fallback );
	}

	/**
	 * @param string $path Path.
	 * @return int|null
	 */
	private function safe_disk_free_space( $path ) {
		try {
			if ( ! function_exists( 'disk_free_space' ) ) {
				return null;
			}

			$value = @disk_free_space( $path );

			return false === $value ? null : (int) $value;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * @param string $path Path.
	 * @return int|null
	 */
	private function safe_disk_total_space( $path ) {
		try {
			if ( ! function_exists( 'disk_total_space' ) ) {
				return null;
			}

			$value = @disk_total_space( $path );

			return false === $value ? null : (int) $value;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * @return int|null
	 */
	private function get_action_scheduler_past_due_count() {
		return $this->get_action_scheduler_count( 'pending', true );
	}

	/**
	 * @return int|null
	 */
	private function get_action_scheduler_failed_count() {
		return $this->get_action_scheduler_count( 'failed', false );
	}

	/**
	 * Count Action Scheduler actions if available. Returns null when unavailable.
	 *
	 * @param string $status Action status.
	 * @param bool   $past_due Whether to only count scheduled actions in the past.
	 * @return int|null
	 */
	private function get_action_scheduler_count( $status, $past_due ) {
		if ( class_exists( 'Mobo_Core_Health_Read_Cache' ) && ! Mobo_Core_Health_Read_Cache::is_refreshing() ) {
			return Mobo_Core_Health_Read_Cache::get_action_scheduler_count_snapshot( $status, $past_due );
		}
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return null;
		}

		/* Only Mobo's own Action Scheduler group counts: failures of WooCommerce,
		 * other plugins or inherited history must not lower Mobo's delivery health.
		 * Failed actions are never purged, so only the last 7 days count. */
		$args = array(
			'status'   => $status,
			'group'    => 'mobo-core',
			'per_page' => 50,
		);

		if ( $past_due ) {
			$args['date']         = gmdate( 'Y-m-d H:i:s' );
			$args['date_compare'] = '<=';
		} elseif ( 'failed' === $status ) {
			$args['date']         = gmdate( 'Y-m-d H:i:s', time() - 7 * 86400 );
			$args['date_compare'] = '>=';
		}

		try {
			$actions = as_get_scheduled_actions( $args, 'ids' );
		} catch ( Exception $exception ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				Mobo_Core_Logger::error( 'Mobo Core health Action Scheduler count failed with an internal exception.' );
			}

			return null;
		}

		if ( ! is_array( $actions ) ) {
			return null;
		}

		return count( $actions );
	}

	/**
	 * @return string
	 */
	private function get_woocommerce_version() {
		if ( defined( 'WC_VERSION' ) ) {
			return (string) WC_VERSION;
		}

		if ( function_exists( 'WC' ) && is_object( WC() ) && isset( WC()->version ) ) {
			return (string) WC()->version;
		}

		return '';
	}

	/**
	 * @param array $sync_status Sync status.
	 * @param array $cron_status Cron status.
	 * @return string|null
	 */
	private function resolve_last_error( $sync_status, $cron_status ) {
		if ( is_array( $sync_status ) && ! empty( $sync_status['lastError'] ) ) {
			return sanitize_text_field( (string) $sync_status['lastError'] );
		}

		if ( is_array( $cron_status ) && ! empty( $cron_status['lastResult'] ) && is_array( $cron_status['lastResult'] ) ) {
			$result = $cron_status['lastResult'];
			if ( empty( $result['success'] ) && ! empty( $result['message'] ) ) {
				return sanitize_text_field( (string) $result['message'] );
			}
		}

		$health_result = Mobo_Core_Settings::get( 'mobo_core_health_last_report_result', array() );
		if ( is_array( $health_result ) && empty( $health_result['success'] ) && ! empty( $health_result['message'] ) ) {
			return sanitize_text_field( (string) $health_result['message'] );
		}

		return null;
	}

	/**
	 * @param int $timestamp Timestamp.
	 * @return string|null
	 */
	/**
	 * 10.34.79: read-only view of the checkout validation switches (no writes).
	 * sourceCartValidationEffective mirrors
	 * Mobo_Core_Checkout_Validator::is_mobo_cart_validation_effective(): master
	 * switch AND Source cart validation AND not a suspected clone.
	 *
	 * @return array
	 */
	public static function checkout_validation_payload() {
		if ( ! class_exists( 'Mobo_Core_Settings' ) ) {
			return array( 'status' => 'unavailable' );
		}
		$master = Mobo_Core_Settings::enabled( 'mobo_core_checkout_validation_enabled', '0' );
		$cart   = Mobo_Core_Settings::enabled( 'mobo_core_checkout_mobo_cart_validation_enabled', '0' );
		$clone  = class_exists( 'Mobo_Core_Clone_Guard' ) && Mobo_Core_Clone_Guard::is_purchase_blocked();
		return array(
			'masterEnabled'                 => $master,
			'sourceCartValidationEnabled'   => $cart,
			'sourceCartValidationEffective' => $master && $cart && ! $clone,
			'localStockCheckEnabled'        => $master && Mobo_Core_Settings::enabled( 'mobo_core_checkout_local_stock_check_enabled', '0' ),
			'externalValidationEnabled'     => $master && Mobo_Core_Settings::enabled( 'mobo_core_checkout_external_validation_enabled', '0' ),
			'cloneGuardBlocksPurchase'      => $clone,
		);
	}

	private function format_timestamp( $timestamp ) {
		$timestamp = absint( $timestamp );

		if ( $timestamp <= 0 ) {
			return null;
		}

		return gmdate( 'c', $timestamp );
	}

	/**
	 * @param string $value Value.
	 * @param int    $max Max length.
	 * @return string
	 */
	private function trim_string( $value, $max ) {
		$value = (string) $value;

		if ( strlen( $value ) <= $max ) {
			return $value;
		}

		return substr( $value, 0, $max ) . '...';
	}
}
