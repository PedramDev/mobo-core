<?php
/**
 * Uninstall cleanup.
 *
 * Important:
 * Business data and legacy customer settings are intentionally preserved.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/*
 * This component operates on Mobo Core's internal queue/map tables. Direct
 * database access is required for atomic batching and cursor updates; table
 * identifiers are generated internally and all external values are prepared.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}


/**
 * Return the WordPress filesystem implementation used by uninstall cleanup.
 *
 * @return WP_Filesystem_Base|null
 */
function mobo_core_uninstall_filesystem() {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	global $wp_filesystem;

	if ( function_exists( 'WP_Filesystem' ) && WP_Filesystem() && is_object( $wp_filesystem ) ) {
		return $wp_filesystem;
	}

	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
	return new WP_Filesystem_Direct( false );
}

/**
 * Remove Mobo Core runtime state while preserving business data.
 *
 * @return void
 */
function mobo_core_uninstall_runtime_state() {
	/* The WordPress database handle is function-scoped. Declare it before the
	 * first warmup-admission cleanup query, not halfway through uninstall. */
	global $wpdb;

	/*
	 * Remove runtime sync state.
	 */
	delete_option( 'mobo_core_sync_state' );
	/* Coverage audit: mobo_core_db_version is kept; deleting it makes a reinstall
	 * re-run old migration steps on existing tables. */
	delete_option( 'mobo_core_schema_version' );

	/*
	 * Remove runtime/chunking options introduced by v2.
	 * Legacy business settings are preserved.
	 */
	delete_option( 'mobo_core_sync_time_budget_seconds' );
	delete_option( 'mobo_core_webhook_files_per_run' );
	delete_option( 'mobo_core_webhook_max_try' );
	delete_option( 'mobo_core_webhook_expire_days' );
	delete_option( 'mobo_core_products_per_page' );
	delete_option( 'mobo_core_variants_per_page' );
	delete_option( 'mobo_core_images_per_run' );
	delete_option( 'mobo_core_missing_variants_behavior' );
	/* Coverage audit: mobo_core_cron_token is kept; deleting it breaks the HTTP
	 * cron URL the host's cron job already calls. */
	delete_option( 'mobo_core_real_cron_last_hit_at' );
	delete_option( 'mobo_core_real_cron_previous_hit_at' );
	delete_option( 'mobo_core_real_cron_last_success_at' );
	delete_option( 'mobo_core_real_cron_last_result' );
	delete_option( 'mobo_core_real_cron_last_scheduler_result' );
	delete_option( 'mobo_core_runtime_diagnostics' );
	delete_option( 'mobo_core_checkout_mobo_cookie_jar' );
	delete_option( 'mobo_core_checkout_mobo_cookie_reset_pending' );
	delete_option( 'mobo_core_checkout_mobo_debug_log' );
	/* UX63: do not discard an unfinished UX61 bounded importer source. The old
	 * Order/Parent options are transitional durable business queues until their
	 * destination-table import has completed and atomically retired each source.
	 * Removing them on uninstall can lose all items beyond the last 100-row slice. */
	delete_option( 'mobo_core_cache_warmup_queue' );
	delete_option( 'mobo_core_cache_warmup_request_started_at' );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $wpdb->esc_like( 'mobo_core_warmup_admission_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- uninstall cleanup.
	/* Support diagnostics: error ring buffer, recent events, integrity cache, capability probe. */
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $wpdb->esc_like( 'mobo_core_diag_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- uninstall cleanup.
	delete_option( 'mobo_core_env_capabilities' );
	/* Preserve mobo_core_parent_finalize_queue until verified migration. */
	delete_option( 'mobo_core_reprice_state' );
	delete_option( 'mobo_core_recategorize_state' );
	delete_option( 'mobo_core_real_cron_time_budget_seconds' );
	delete_option( 'mobo_core_real_cron_max_sync_steps' );
	delete_option( 'mobo_core_real_cron_max_rounds' );
	delete_option( 'mobo_core_real_cron_safety_margin_seconds' );
	delete_option( 'mobo_core_real_cron_lock_ttl_seconds' );
	delete_option( 'mobo_core_real_cron_expected_interval_seconds' );
	delete_option( 'mobo_core_real_cron_process_webhooks' );
	delete_option( 'mobo_core_adaptive_execution_enabled' );
	delete_option( 'mobo_core_process_webhook_on_receive' );
	delete_option( 'mobo_core_heartbeat_time_budget_seconds' );
	delete_option( 'mobo_core_heartbeat_max_rounds' );
	delete_option( 'mobo_core_heartbeat_remote_timeout_seconds' );
	delete_option( 'mobo_core_portal_heartbeat_last_attempt_at' );
	delete_option( 'mobo_core_portal_heartbeat_last_success_at' );
	delete_option( 'mobo_core_portal_heartbeat_last_result' );
	delete_option( 'mobo_core_webhook_auth_status' );
	/* A failed verified rollback leaves a persistent recovery hold. Keep its
	 * evidence and status over an uninstall/reinstall cycle, rather than masking
	 * the unsafe filesystem state as a fresh, resumable installation. */
	if ( false === get_option( 'mobo_core_upgrade_manual_recovery_hold', false ) ) {
		delete_option( 'mobo_core_remote_upgrade_status' );
		delete_option( 'mobo_core_remote_upgrade_history' );
		delete_option( 'mobo_core_upgrade_barrier_state' );
	}
	delete_option( 'mobo_core_upgrade_drain_timeout_seconds' );
	delete_option( 'mobo_core_remote_update_allowed_hosts' );
	delete_option( 'mobo_core_webhook_queue_last_attempt_at' );
	delete_option( 'mobo_core_webhook_queue_last_success_at' );
	delete_option( 'mobo_core_last_product_update_at' );
	delete_option( 'mobo_core_webhook_queue_last_activity_at' );
	delete_option( 'mobo_core_webhook_queue_last_result' );
	delete_option( 'mobo_core_city_assets_status' );
	delete_option( 'mobo_core_pw_options_last_check_at' );
	delete_option( 'mobo_core_pw_options_last_enforced' );
	delete_option( 'mobo_core_image_refresh_automation_enabled' );
	delete_option( 'mobo_core_image_refresh_auto_delete_old_approved' );
	delete_option( 'mobo_core_image_refresh_auto_delete_orphan_approved' );
	delete_option( 'mobo_core_image_refresh_automation_started_at' );
	delete_option( 'mobo_core_image_refresh_automation_completed_at' );
	delete_option( 'mobo_core_image_refresh_automation_last_result' );
	delete_option( 'mobo_core_image_refresh_automation_last_run_at' );
	delete_option( 'mobo_core_image_refresh_automation_last_tick_started_at' );
	delete_option( 'mobo_core_image_refresh_automation_last_tick_finished_at' );
	delete_option( 'mobo_core_image_refresh_automation_last_tick_source' );
	delete_option( 'mobo_core_image_prune_legacy_seed_state' );
	delete_option( 'mobo_core_103171_lock_cleanup_result' );
	delete_option( 'mobo_core_103171_lock_cleanup_at' );
	delete_option( 'mobo_core_category_placeholder_repair_pending' );
	delete_option( 'mobo_core_category_placeholder_repair_result' );
	delete_option( 'mobo_core_category_placeholder_repair_at' );
	delete_option( 'mobo_core_cache_purge_last_result' );
	delete_option( 'mobo_core_cache_purge_archives_on_product_update' );
	delete_option( 'mobo_core_cache_archive_purge_interval_minutes' );
	delete_option( 'mobo_core_cache_archive_purge_queue' );
	delete_option( 'mobo_core_cache_archive_purge_last_result' );
	delete_option( 'mobo_core_cache_integration_mode' );
	delete_option( 'mobo_core_cache_purge_burst_window' );
	delete_option( 'mobo_core_auto_reconciliation_enabled' );
	delete_option( 'mobo_core_reconciliation_fast_interval' );
	delete_option( 'mobo_core_reconciliation_products_per_run' );
	delete_option( 'mobo_core_reconciliation_variation_batch' );
	delete_option( 'mobo_core_reconciliation_deep_schedule' );
	delete_option( 'mobo_core_reconciliation_state' );
	delete_option( 'mobo_core_reconciliation_revision' );
	delete_option( 'mobo_core_reconciliation_fallback_cursor' );
	delete_option( 'mobo_core_reconciliation_last_check_at' );
	delete_option( 'mobo_core_reconciliation_last_success_at' );
	delete_option( 'mobo_core_reconciliation_last_deep_at' );
	delete_option( 'mobo_core_reconciliation_last_result' );
	delete_option( 'mobo_core_reconciliation_changes_endpoint' );
	delete_option( 'mobo_core_sync_changes_endpoint_preference' );
	delete_option( 'mobo_core_sync_changes_endpoint_retry_after' );
	delete_option( 'mobo_core_sync_changes_endpoint_base_fingerprint' );
	delete_transient( 'mobo_core_pw_options_enforced_notice' );

	/*
	 * Generated checkout city files are runtime assets, not business data.
	 */
	$upload = wp_upload_dir( null, false );
	$filesystem = mobo_core_uninstall_filesystem();
	if ( $filesystem && empty( $upload['error'] ) && ! empty( $upload['basedir'] ) ) {
		$base_dir = trailingslashit( (string) $upload['basedir'] );
		$asset_dirs = array(
			$base_dir . 'mobo-core-public/assets/',
			$base_dir . 'mobo-core/assets/', // Legacy private location used before 10.31.56.
		);
		foreach ( $asset_dirs as $asset_dir ) {
			foreach ( array( 'iran_cities.js', 'iran_cities.min.js', 'index.html', '.htaccess' ) as $asset_name ) {
				$asset_path = $asset_dir . $asset_name;
				if ( $filesystem->exists( $asset_path ) ) {
					$filesystem->delete( $asset_path, false, 'f' );
				}
			}
			if ( $filesystem->is_dir( $asset_dir ) ) {
				$filesystem->rmdir( untrailingslashit( $asset_dir ), false );
			}
		}
		$public_root = $base_dir . 'mobo-core-public/';
		if ( $filesystem->is_dir( $public_root ) ) {
			$filesystem->rmdir( untrailingslashit( $public_root ), false );
		}
	}

	/*
	 * Remove old v2 beta option if it exists.
	 */
	delete_option( 'mobo_core_enable_wp_cron' );
	/* Legacy image scan state and the per-image reimport ledger. */
	delete_option( 'mobo_core_legacy_image_audit_state' );
	delete_option( 'mobo_core_legacy_image_audit_stop' );
	delete_option( 'mobo_core_legacy_image_audit_content_refs' );
	delete_option( 'mobo_core_legacy_image_audit_hits' );
	delete_option( 'mobo_core_legacy_image_cleanup_deleted_total' );
	delete_option( 'mobo_core_image_reimport_ledger' );
	/* Data health scanner state (its findings/backup tables are kept, like other Mobo tables). */
	foreach ( array( 'mobo_core_data_health_state', 'mobo_core_data_health_job', 'mobo_core_data_health_batches', 'mobo_core_data_health_stop', 'mobo_core_data_health_auto_repair', 'mobo_core_data_health_daily_scan', 'mobo_core_data_health_schema' ) as $mobo_dh_option ) {
		delete_option( $mobo_dh_option );
	}
	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( 'mobo_core_data_health_tick' );
		wp_clear_scheduled_hook( 'mobo_core_data_health_tick', array( 'continue' ) );
	}

	/*
	 * Remove temporary seen-variant options and legacy image scan candidate chunks.
	 */
	$prefix          = $wpdb->esc_like( 'mobo_seen_variants_' ) . '%';
	$option_names = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$prefix,
			$wpdb->esc_like( 'mobo_core_legacy_image_audit_cand_' ) . '%'
		)
	);

	if ( is_array( $option_names ) ) {
		foreach ( $option_names as $option_name ) {
			delete_option( $option_name );
		}
	}

	/* Preserve unresolved Order recovery markers: UX56 treats ambiguous remote
	 * payment as durable evidence, not disposable runtime cache. Remove expired
	 * current locks by exact-byte CAS only; never force-release a live worker's
	 * token during concurrent uninstall. Legacy transient locks can be removed. */
	$current_lock_prefix = $wpdb->esc_like( 'mobo_core_runtime_lock_' ) . '%';
	$lock_prefix         = $wpdb->esc_like( '_transient_mobo_core_lock_' ) . '%';
	$timeout_prefix      = $wpdb->esc_like( '_transient_timeout_mobo_core_lock_' ) . '%';

	$transient_names = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$current_lock_prefix,
			$lock_prefix,
			$timeout_prefix
		)
	);

	if ( is_array( $transient_names ) ) {
		foreach ( $transient_names as $transient_name ) {
			if ( 0 === strpos( (string) $transient_name, 'mobo_core_runtime_lock_' ) ) {
				$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $transient_name ) );
				$payload = is_string( $raw ) ? json_decode( $raw, true ) : null;
				if ( ! is_array( $payload ) || absint( $payload['expires_at'] ?? 0 ) > time() ) {
					continue;
				}
				$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = BINARY %s", $transient_name, $raw ) );
				if ( 1 === $deleted ) {
					wp_cache_delete( $transient_name, 'options' );
					wp_cache_delete( 'notoptions', 'options' );
				}
				continue;
			}
			delete_option( $transient_name );
		}
	}

	/*
	 * Do NOT delete:
	 *
	 * - WooCommerce products
	 * - WooCommerce variations
	 * - WooCommerce categories
	 * - WooCommerce images
	 * - product_guid
	 * - variant_guid
	 * - category_guid
	 * - image_guid
	 * - img_guid
	 * - attribute_guid
	 * - mobo_additional_price
	 * - mobo_default_category_id
	 * - global_product_auto_stock
	 * - global_product_auto_price
	 * - global_product_auto_title
	 * - global_product_auto_caption
	 * - global_product_auto_compare_price
	 * - global_product_auto_slug
	 * - global_update_categories
	 * - global_update_images
	 * - mobo_price_type
	 * - global_additional_price
	 * - global_additional_percentage
	 * - mobo_dynamic_price
	 * - mobo_core_security_code
	 * - mobo_core_api_base_url
	 * - mobo_core_token
	 * - mobo_core_only_in_stock
	 * - mobo_core_security_code
	 * - mobo_core_api_base_url
	 * - custom Mobo Core tables; resume/map data is preserved intentionally
	 */
}

/**
 * Revoke support access on uninstall: the plugin-managed support user keeps
 * its account (authorship) but loses its role, password, sessions and
 * Application Passwords, and every pending one-time login token is removed.
 *
 * @return void
 */
function mobo_core_uninstall_revoke_support_access() {
	global $wpdb;
	$user_ids = get_users( array( 'meta_key' => '_mobo_core_support_user', 'meta_value' => '1', 'fields' => 'ID', 'number' => 10 ) );
	$state    = get_option( 'mobo_core_support_access_state', array() );
	foreach ( (array) $user_ids as $user_id ) {
		$user_id = absint( $user_id );
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			continue;
		}
		wp_set_password( bin2hex( random_bytes( 24 ) ) . wp_generate_password( 16, true, true ), $user_id );
		$user = get_userdata( $user_id );
		if ( $user ) {
			$user->set_role( '' );
		}
		if ( class_exists( 'WP_Session_Tokens' ) ) {
			WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		}
		if ( class_exists( 'WP_Application_Passwords' ) && method_exists( 'WP_Application_Passwords', 'delete_all_application_passwords' ) ) {
			WP_Application_Passwords::delete_all_application_passwords( $user_id );
		}
	}
	if ( is_array( $state ) && ! empty( $state ) ) {
		$state['status']  = 'revoked';
		$state['endedAt'] = time();
		$state['endedBy'] = 'uninstall';
		update_option( 'mobo_core_support_access_state', $state, true );
	}
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'mobo_core_support_lt_' ) . '%' ) );
	delete_option( 'mobo_core_support_login_token_index' );
}

mobo_core_uninstall_revoke_support_access();
mobo_core_uninstall_runtime_state();
