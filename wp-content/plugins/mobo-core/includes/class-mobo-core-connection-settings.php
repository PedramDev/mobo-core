<?php
/**
 * Durable per-Connection source/business settings.
 *
 * Global worker/infrastructure tuning and the current License architecture are
 * deliberately excluded. Source/business configuration reads through this
 * repository. wp_options is migration input only: once the Default Connection is
 * seeded, scoped settings are retired from wp_options and this table is the sole
 * runtime source of truth for every Connection, including Default.
 *
 * PHP 7.4 compatible.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class Mobo_Core_Connection_Settings {

	/** G4: keep legacy wp_options copies of the Default Connection settings (rollback to 10.33.67). */
	const KEEP_LEGACY_OPTIONS = true;

	/**
	 * Legacy rows that are heavy runtime state, not configuration. The 10.33.93
	 * large-runtime cutover moves them to custom tables and its strict proof
	 * requires the wp_options row to be gone before the DB version can stamp, so
	 * they are never kept or mirrored (a kept copy blocked the upgrade forever).
	 */
	const LEGACY_MIRROR_EXCLUDED_KEYS = array( 'mobo_core_address_mapping_data' );

	/**
	 * Audit-2 G2: first write to durable settings while the settings contract was
	 * still pending (103412 done, 103413 not yet). 103413 prefers the legacy value
	 * for rows written at/after this moment, so code defaults written in that window
	 * can never replace the store's real markup/rounding/auto-order values.
	 */
	const PENDING_WINDOW_OPTION = 'mobo_core_settings_pending_window_since';
	const LEGACY_MIRROR_EXCLUDED_PREFIXES = array( 'mobo_core_mobo_order_recovery_' );

	/** @var array<string,mixed> */
	private static $cache = array();

	/**
	 * Request-local negative cache. Missing rows must be cached independently
	 * from the caller-provided fallback; otherwise a sentinel/fallback object
	 * can leak into a later read that supplied a different fallback.
	 *
	 * @var array<string,bool>
	 */
	private static $missing_cache = array();

	/** @return string */
	public static function table_name() {
		global $wpdb;
		if ( class_exists( 'Mobo_Core_Storage_Schema' ) ) {
			$table = Mobo_Core_Storage_Schema::table_name( 'connection_settings' );
			if ( '' !== $table ) { return $table; }
		}
		return $wpdb->prefix . 'mobo_connection_settings';
	}

	/** @return bool */
	public static function table_exists() {
		global $wpdb;
		$table = self::table_name();
		if ( class_exists( 'Mobo_Core_Table_Cache' ) ) {
			/* Was an uncached SHOW TABLES on every call (hottest query of a cron slice). */
			return Mobo_Core_Table_Cache::exists( $table );
		}
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return (string) $found === (string) $table;
	}

	/**
	 * Exact Source-dependent settings contract.
	 *
	 * Do not add installation infrastructure (Cron budgets, logging, DB versions)
	 * or the current License token here. Credentials used by the backend transport
	 * remain columns on mobo_connections.
	 *
	 * @return array<string,bool>
	 */
	public static function scoped_keys() {
		$keys = array(
			// Product/filter/update policy.
			'mobo_core_only_in_stock',
			'global_product_auto_stock',
			'global_product_auto_price',
			'global_product_auto_title',
			'global_product_auto_compare_price',
			'global_product_auto_slug',
			'global_update_categories',
			'global_update_images',
			'global_product_auto_description',
			'mobo_core_category_mapping_enabled',
			'mobo_core_category_mapping_required',
			'mobo_default_category_id',
			'mobo_price_type',
			'global_additional_price',
			'global_additional_percentage',
			'mobo_dynamic_price',
			'mobo_core_price_rounding_step',
			'mobo_core_price_rounding_mode',
			'mobo_core_excluded_product_urls',
			'mobo_core_excluded_product_guid_urls',
			'mobo_core_missing_variants_behavior',
			'mobo_core_categories_refresh_interval_hours',
			'mobo_core_categories_last_sync_at',
			'mobo_core_categories_mapping_loaded_at',
			'mobo_core_category_mapping_active_guids',
			'mobo_core_category_mapping_active_snapshot_at',
			'mobo_core_repair_completed_at',
			'mobo_core_repair_last_sync_id',
			'mobo_core_sync_changes_endpoint_preference',
			'mobo_core_sync_changes_endpoint_retry_after',
			'mobo_core_sync_changes_endpoint_base_fingerprint',
			'mobo_core_webhook_queue_last_attempt_at',
			'mobo_core_webhook_queue_last_success_at',
			'mobo_core_webhook_queue_last_activity_at',
			'mobo_core_webhook_queue_last_result',
			'mobo_core_portal_webhook_delivery_status',
			'mobo_core_portal_webhook_delivery_status_at',
			'mobo_core_webhook_auth_status',
			'mobo_core_last_payload_pull_error',
			'mobo_core_last_payload_pull_error_at',

			// Source-scoped Health / heartbeat refresh state.
			'mobo_core_health_snapshot_refresh_requested_at',
			'mobo_core_health_snapshot_last_background_success_at',
			'mobo_core_health_snapshot_last_success_at',
			'mobo_core_health_snapshot_last_error',
			'mobo_core_sync_health_snapshot_refresh_requested_at',
			'mobo_core_sync_health_snapshot_refresh_requested_limit',
			'mobo_core_sync_health_snapshot_last_background_success_at',
			'mobo_core_sync_health_snapshot_last_success_at',
			'mobo_core_sync_health_snapshot_last_error',
			'mobo_core_portal_heartbeat_last_attempt_at',
			'mobo_core_portal_heartbeat_last_success_at',
			'mobo_core_portal_heartbeat_last_result',
			'mobo_core_health_last_report_attempt_at',
			'mobo_core_health_last_report_success_at',
			'mobo_core_health_last_report_result',
			'mobo_core_last_sync_success_at',
			'mobo_core_last_product_update_at',
			'mobo_core_runtime_diagnostics',

			// Source account / checkout / remote cart.
			'mobo_core_checkout_mobo_username',
			'mobo_core_checkout_mobo_password',
			'mobo_core_checkout_mobo_cookie_jar',
			'mobo_core_checkout_mobo_cookie_reset_pending',
			'mobo_core_checkout_mobo_login_success_at',
			'mobo_core_checkout_mobo_cart_success_at',
			'mobo_core_checkout_mobo_cart_snapshot_at',
			'mobo_core_checkout_mobo_cart_item_map_count',
			'mobo_core_checkout_mobo_cart_delete_success_at',
			'mobo_core_checkout_mobo_cart_delete_last_result',
			'mobo_core_checkout_mobo_login_test_at',
			'mobo_core_checkout_mobo_login_test_result',
			'mobo_core_checkout_mobo_login_test_error',
			'mobo_core_checkout_last_validation_attempt_at',
			'mobo_core_checkout_last_validation_success_at',
			'mobo_core_checkout_last_validation_result',
			'mobo_core_checkout_mobo_cart_validation_enabled',
			'mobo_core_checkout_validation_enabled',
			'mobo_core_checkout_validate_only_mobo_products',
			'mobo_core_checkout_require_remote_guid',
			'mobo_core_checkout_block_incomplete_sync',
			'mobo_core_checkout_local_stock_check_enabled',
			'mobo_core_checkout_mobo_debug_enabled',
			'mobo_core_checkout_external_validation_enabled',
			'mobo_core_checkout_external_validation_url',
			'mobo_core_checkout_external_error_behavior',
			'mobo_core_checkout_mobo_timeout_seconds',
			'mobo_core_checkout_mobo_cart_lock_wait_seconds',
			'mobo_core_checkout_mobo_cart_lock_ttl_seconds',
			'mobo_core_checkout_external_timeout_seconds',

			// Purchase/order submission and Source shipping account policy.
			'mobo_core_mobo_order_submission_enabled',
			'mobo_core_mobo_order_auto_complete_enabled',
			'mobo_core_source_price_guard_enabled',
			'mobo_core_source_price_tolerance_percent',
			'mobo_core_mixed_cart_policy',
			'mobo_core_order_auto_submit_max_age_hours',
			'mobo_core_mobo_order_sender_name',
			'mobo_core_mobo_order_sender_mobile',
			'mobo_core_mobo_order_shipping_id',
			'mobo_core_mobo_shipping_package_enabled',
			'mobo_core_mobo_shipping_class_id',
			'mobo_core_mobo_shipping_use_api_price',
			'mobo_core_automatic_shipping_enabled',
			'mobo_core_automatic_shipping_last_run_at',
			'mobo_core_automatic_shipping_last_result',
			'mobo_core_automatic_shipping_managed_zones',
			'mobo_core_automatic_shipping_managed_instances',
			'mobo_core_shipping_mapping_only_policy_version',
			'mobo_core_shipping_mapping_only_last_cleanup',
			'mobo_core_shipping_wizard_completed',
			'mobo_core_shipping_fulfillment_profile',
			'mobo_core_shipping_store_location_mode',
			'mobo_core_shipping_mixed_fulfillment_shipping_id',
			'mobo_core_shipping_store_rate_mode',
			'mobo_core_shipping_store_rate_title',
			'mobo_core_shipping_store_rate_cost',
			'mobo_core_shipping_store_fallback_instances',
			'mobo_core_shipping_store_existing_mirror_instances',
			'mobo_core_remote_shipping_methods_snapshot',
			'mobo_core_remote_shipping_methods_changed_at',
			'mobo_core_remote_shipping_methods_last_attempt_at',
			'mobo_core_remote_shipping_methods_last_success_at',
			'mobo_core_remote_shipping_methods_last_error',

			// Source-specific address mapping/catalog.
			'mobo_core_address_mapping_enabled',
			'mobo_core_address_manual_mapping',
			'mobo_core_address_mapping_data',
			'mobo_core_address_mapping_last_attempt_at',
			'mobo_core_address_mapping_last_success_at',
			'mobo_core_address_mapping_last_error',
			'mobo_core_city_assets_status',

			// Source wallet/account monitoring state.
			'mobo_core_wallet_alert_enabled',
			'mobo_core_wallet_alert_threshold',
			'mobo_core_wallet_alert_recipients',
			'mobo_core_wallet_alert_template',
			'mobo_core_wallet_alert_armed',
			'mobo_core_wallet_alert_last_balance',
			'mobo_core_wallet_alert_last_check_at',
			'mobo_core_wallet_alert_last_error',
			'mobo_core_wallet_alert_last_sent_at',
			// Actual durable keys used by Mobo_Core_Wallet_Alert.
			'mobo_core_wallet_last_balance',
			'mobo_core_wallet_last_checked_at',
			'mobo_core_wallet_last_error',
			'mobo_core_wallet_last_order_id',
			'mobo_core_wallet_alert_notified',
			'mobo_core_wallet_alert_notified_at',
			'mobo_core_wallet_alert_notified_balance',
			'mobo_core_wallet_alert_delivery_fence_at',
			'mobo_core_wallet_sms_last_attempt_at',
			'mobo_core_wallet_sms_last_success_at',
			'mobo_core_wallet_sms_last_error',
			'mobo_core_wallet_sms_last_result',
			'mobo_core_wallet_test_sms_last_attempt_at',
			'mobo_core_wallet_test_sms_last_success_at',
			'mobo_core_wallet_test_sms_last_error',
			'mobo_core_wallet_test_sms_last_result',
		);
		return array_fill_keys( $keys, true );
	}

	/** Dynamic Source-owned option families. @return array<int,string> */
	public static function scoped_prefixes() {
		return array(
			'mobo_core_wc_shipping_method_map_',
			'mobo_core_shipping_allowed_ids_',
			'mobo_core_mobo_order_recovery_',
			'mobo_core_image_refresh_',
			'mobo_core_image_subsize_',
			'mobo_core_image_replaced_',
		);
	}

	/**
	 * Whether a boolean option is enabled for at least one enabled Connection.
	 *
	 * This is intentionally an aggregate bootstrap helper only. Source-owned
	 * runtime work must still execute inside an explicit Connection context.
	 *
	 * @param string $key Option key.
	 * @param mixed  $fallback Fallback value.
	 * @return bool
	 */
	public static function any_enabled_boolean( $key, $fallback = '0' ) {
		$key = (string) $key;
		if ( ! self::is_scoped_key( $key ) ) {
			return self::value_is_enabled( get_option( $key, $fallback ) );
		}
		if ( ! self::table_exists() || ! class_exists( 'Mobo_Core_Connection_Repository' ) ) {
			return self::value_is_enabled( self::legacy_fallback( $key, $fallback, 0 ) );
		}
		$rows = Mobo_Core_Connection_Repository::list_enabled();
		if ( empty( $rows ) ) {
			return self::value_is_enabled( self::legacy_fallback( $key, $fallback, 0 ) );
		}
		foreach ( $rows as $row ) {
			$id = is_array( $row ) ? absint( $row['id'] ?? 0 ) : 0;
			if ( $id > 0 && self::value_is_enabled( self::get_option( $key, $fallback, $id ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Batch G U6: between the 10.34.77 file swap and the migration creating the
	 * Connection Settings table / Default row, scoped reads used to return the
	 * caller default (usually "off"): order submission, checkout scope,
	 * destination preflight and line-item identity capture silently disappeared.
	 * In that window (and only then) read the 10.33.x wp_options value, which
	 * this release keeps (G4). A non-Default Connection never inherits it.
	 *
	 * @param string $key           Scoped key.
	 * @param mixed  $fallback      Caller default.
	 * @param int    $connection_id Resolved Connection id (0 = none).
	 * @return mixed
	 */
	public static function legacy_fallback( $key, $fallback, $connection_id = 0 ) {
		$id = absint( $connection_id );
		if ( $id > 0 && self::table_exists() && ! self::is_default_connection( $id ) ) { return $fallback; }
		return get_option( (string) $key, $fallback );
	}

	/**
	 * Audit-2 G2: the durable settings contract (103413) has not completed yet.
	 *
	 * @return bool
	 */
	public static function contract_pending() {
		if ( ! defined( 'MOBO_CORE_CONNECTION_SETTINGS_CONTRACT_VERSION' ) ) { return false; }
		return (string) MOBO_CORE_CONNECTION_SETTINGS_CONTRACT_VERSION !== (string) get_option( 'mobo_core_connection_settings_contract_version', '' );
	}

	/**
	 * Pure: whether 103413 must replace an existing durable row with the legacy value.
	 *
	 * @param string $row_updated_at  Row updated_at (UTC mysql) or ''.
	 * @param int    $window_since    PENDING_WINDOW_OPTION (0 = no write in the window).
	 * @param bool   $legacy_present  A legacy wp_options row exists.
	 * @param bool   $mirror_allowed  Key is configuration (legacy_mirror_allowed()).
	 * @return bool
	 */
	public static function prefer_legacy_over_window_row( $row_updated_at, $window_since, $legacy_present, $mirror_allowed ) {
		$window_since = absint( $window_since );
		if ( $window_since <= 0 || ! $legacy_present || ! $mirror_allowed ) { return false; }
		$updated = strtotime( (string) $row_updated_at . ' UTC' );
		/* Unknown timestamp inside a known window: the legacy value is the safe one. */
		return false === $updated || $updated >= $window_since - 1;
	}

	/** @return bool */
	private static function value_is_enabled( $value ) {
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/** @return bool */
	public static function is_scoped_key( $key ) {
		$key  = (string) $key;
		$keys = self::scoped_keys();
		if ( isset( $keys[ $key ] ) ) { return true; }
		foreach ( self::scoped_prefixes() as $prefix ) {
			if ( 0 === strpos( $key, $prefix ) ) { return true; }
		}
		return false;
	}

	/** @return int */
	public static function effective_connection_id( $connection_id = 0 ) {
		$id = absint( $connection_id );
		if ( $id > 0 ) { return $id; }
		if ( class_exists( 'Mobo_Core_Connection_Context' ) ) {
			$id = Mobo_Core_Connection_Context::get_effective_connection_id();
			if ( $id > 0 ) { return $id; }
		}
		if ( class_exists( 'Mobo_Core_Connection_Repository' ) ) {
			$row = Mobo_Core_Connection_Repository::get_default();
			return is_array( $row ) ? absint( $row['id'] ?? 0 ) : 0;
		}
		return 0;
	}

	/** @return bool */
	public static function is_default_connection( $connection_id ) {
		$id = absint( $connection_id );
		if ( $id <= 0 || ! class_exists( 'Mobo_Core_Connection_Repository' ) ) { return false; }
		$row = Mobo_Core_Connection_Repository::get_by_id( $id );
		return is_array( $row ) && 1 === absint( $row['is_default'] ?? 0 );
	}

	/** @return mixed */
	/** @var bool B2-9: the last read in this request hit a database error. */
	private static $last_read_failed = false;

	/** Whether a read failed since the last reset (and reset the flag). @return bool */
	public static function consume_read_failure() {
		$failed = self::$last_read_failed;
		self::$last_read_failed = false;
		return $failed;
	}

	public static function get( $connection_id, $key, $fallback = null ) {
		global $wpdb;
		$id  = self::effective_connection_id( $connection_id );
		$key = (string) $key;
		if ( ! self::is_scoped_key( $key ) ) { return $fallback; }
		if ( $id <= 0 || ! self::table_exists() ) { return self::legacy_fallback( $key, $fallback, $id ); }
		$cache_key = $id . '|' . $key;
		if ( array_key_exists( $cache_key, self::$cache ) ) { return self::$cache[ $cache_key ]; }
		if ( isset( self::$missing_cache[ $cache_key ] ) ) { return $fallback; }
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT setting_value FROM ' . self::table_name() . ' WHERE connection_id = %d AND setting_key = %s LIMIT 1', $id, $key ) );
		if ( null === $value ) {
			/* B2-9: a failed read is UNKNOWN, not "missing": never cache it, and let
			 * callers that must not lose work (order queueing) detect it. */
			if ( ! empty( $wpdb->last_error ) ) {
				self::$last_read_failed = true;
				return $fallback;
			}
			if ( self::contract_pending() ) {
				/* Audit-2 G2: row not copied yet (103413 pending): the 10.33.x value,
				 * not the code default. Not cached; 103413 may land mid-request. */
				return self::legacy_fallback( $key, $fallback, $id );
			}
			self::$missing_cache[ $cache_key ] = true;
			return $fallback;
		}
		unset( self::$missing_cache[ $cache_key ] );
		self::$cache[ $cache_key ] = maybe_unserialize( $value );
		return self::$cache[ $cache_key ];
	}

	/**
	 * Drop one request-local cached value so the next read hits durable storage.
	 * Used for cooperative Stop flags that another request may change while a
	 * long-running worker request is in progress.
	 *
	 * @param string $key Setting key.
	 * @param int    $connection_id Connection (0 = effective).
	 * @return void
	 */
	public static function forget( $key, $connection_id = 0 ) {
		$id = self::effective_connection_id( $connection_id );
		if ( $id <= 0 ) { return; }
		$cache_key = $id . '|' . (string) $key;
		unset( self::$cache[ $cache_key ], self::$missing_cache[ $cache_key ] );
	}

	/** Whether a durable scoped row exists for one Connection. @return bool */
	public static function has( $connection_id, $key ) {
		global $wpdb;
		$id  = self::effective_connection_id( $connection_id );
		$key = (string) $key;
		if ( $id <= 0 || ! self::is_scoped_key( $key ) || ! self::table_exists() ) { return false; }
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table_name() . ' WHERE connection_id = %d AND setting_key = %s LIMIT 1', $id, $key ) );
		return null !== $exists;
	}

	/**
	 * Runtime option-compatible read.
	 *
	 * Scoped settings never read wp_options. Legacy rows are migration input only;
	 * absence of durable storage/ownership fails closed to the caller fallback.
	 *
	 * @return mixed
	 */
	public static function get_option( $key, $fallback = null, $connection_id = 0 ) {
		$key = (string) $key;
		if ( ! self::is_scoped_key( $key ) ) { return get_option( $key, $fallback ); }
		$id = self::effective_connection_id( $connection_id );
		if ( $id <= 0 || ! self::table_exists() ) { return self::legacy_fallback( $key, $fallback, $id ); }
		return self::get( $id, $key, $fallback );
	}

	/** @return bool */
	public static function set( $connection_id, $key, $value ) {
		global $wpdb;
		$id  = self::effective_connection_id( $connection_id );
		$key = (string) $key;
		if ( $id <= 0 || ! self::is_scoped_key( $key ) || ! self::table_exists() ) { return false; }
		$encoded = maybe_serialize( $value );
		$now = current_time( 'mysql', true );
		$sql = $wpdb->prepare(
			'INSERT INTO ' . self::table_name() . ' (connection_id,setting_key,setting_value,created_at,updated_at) VALUES (%d,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)',
			$id, $key, $encoded, $now, $now
		);
		$pending = self::contract_pending();
		if ( $pending && false === get_option( self::PENDING_WINDOW_OPTION, false ) ) {
			add_option( self::PENDING_WINDOW_OPTION, time(), '', 'no' );
		}
		$result = $wpdb->query( $sql );
		if ( false === $result ) { return false; }
		$cache_key = $id . '|' . $key;
		unset( self::$missing_cache[ $cache_key ] );
		self::$cache[ $cache_key ] = $value;
		if ( ! $pending ) {
			/* Audit-2 G2: never overwrite the legacy original before 103413 used it. */
			self::mirror_legacy_option( $id, $key, $value, false );
		}
		return true;
	}

	/**
	 * Batch G G4: keep the Default Connection's legacy wp_options copy current, so
	 * a manual reinstall of 10.33.67 (which reads only wp_options) keeps the store's
	 * real pricing/order settings instead of selling at cost with everything off.
	 * Runtime reads of scoped keys still use durable Connection storage only.
	 *
	 * @param int    $connection_id Connection id.
	 * @param string $key           Scoped key.
	 * @param mixed  $value         Value.
	 * @param bool   $delete        Delete instead of update.
	 * @return void
	 */
	private static function mirror_legacy_option( $connection_id, $key, $value, $delete ) {
		if ( ! self::KEEP_LEGACY_OPTIONS || ! self::is_default_connection( $connection_id ) ) { return; }
		if ( ! self::legacy_mirror_allowed( $key ) ) { return; }
		if ( $delete ) {
			delete_option( (string) $key );
		} else {
			update_option( (string) $key, $value, false );
		}
	}

	/**
	 * Whether a legacy option is rollback configuration (kept + mirrored) rather
	 * than heavy runtime state retired by the large-runtime cutover.
	 *
	 * @param string $key Option name.
	 * @return bool
	 */
	public static function legacy_mirror_allowed( $key ) {
		$key = (string) $key;
		if ( in_array( $key, self::LEGACY_MIRROR_EXCLUDED_KEYS, true ) ) { return false; }
		foreach ( self::LEGACY_MIRROR_EXCLUDED_PREFIXES as $prefix ) {
			if ( 0 === strpos( $key, $prefix ) ) { return false; }
		}
		return true;
	}

	/**
	 * Option-compatible write. Scoped settings are authoritative in durable
	 * Connection storage; the Default Connection's legacy wp_options copy is only a
	 * rollback mirror (G4) and is never read while durable storage exists.
	 *
	 * @return bool
	 */
	public static function update_option( $key, $value, $autoload = false, $connection_id = 0 ) {
		$key = (string) $key;
		if ( ! self::is_scoped_key( $key ) ) { return update_option( $key, $value, $autoload ); }
		$id = self::effective_connection_id( $connection_id );
		return $id > 0 && self::set( $id, $key, $value );
	}

	/** @return bool */
	public static function delete( $connection_id, $key ) {
		global $wpdb;
		$id = self::effective_connection_id( $connection_id );
		$key = (string) $key;
		if ( $id <= 0 || ! self::is_scoped_key( $key ) || ! self::table_exists() ) { return false; }
		$result = $wpdb->delete( self::table_name(), array( 'connection_id' => $id, 'setting_key' => $key ), array( '%d', '%s' ) );
		$cache_key = $id . '|' . $key;
		unset( self::$cache[ $cache_key ] );
		if ( false !== $result ) { self::$missing_cache[ $cache_key ] = true; self::mirror_legacy_option( $id, $key, null, true ); }
		return false !== $result;
	}

	/** @return bool */
	public static function delete_option( $key, $connection_id = 0 ) {
		$id = self::effective_connection_id( $connection_id );
		if ( ! self::is_scoped_key( $key ) ) { return delete_option( $key ); }
		return $id > 0 && self::delete( $id, $key );
	}

	/** Remove every durable Source-owned setting for one Connection. @return bool */
	public static function delete_all_for_connection( $connection_id ) {
		global $wpdb;
		$id = absint( $connection_id );
		if ( $id <= 0 || ! self::table_exists() ) { return false; }
		$result = $wpdb->delete( self::table_name(), array( 'connection_id' => $id ), array( '%d' ) );
		$prefix = $id . '|';
		foreach ( array_keys( self::$cache ) as $cache_key ) {
			if ( 0 === strpos( (string) $cache_key, $prefix ) ) { unset( self::$cache[ $cache_key ] ); }
		}
		foreach ( array_keys( self::$missing_cache ) as $cache_key ) {
			if ( 0 === strpos( (string) $cache_key, $prefix ) ) { unset( self::$missing_cache[ $cache_key ] ); }
		}
		return false !== $result;
	}

	/** Request-local cache reset. @return void */
	public static function clear_cache() {
		self::$cache = array();
		self::$missing_cache = array();
	}

	/**
	 * Seed only missing rows from current effective legacy options.
	 * Safe to retry without overwriting later Connection-specific changes.
	 *
	 * @return bool
	 */
	public static function migrate_legacy_options( $connection_id ) {
		global $wpdb;
		$id = absint( $connection_id );
		if ( $id <= 0 || ! self::table_exists() ) { return false; }
		$defaults = Mobo_Core_Settings::defaults();
		$window   = self::is_default_connection( $id ) ? absint( get_option( self::PENDING_WINDOW_OPTION, 0 ) ) : 0;
		foreach ( array_keys( self::scoped_keys() ) as $key ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, updated_at FROM ' . self::table_name() . ' WHERE connection_id = %d AND setting_key = %s LIMIT 1', $id, $key ), ARRAY_A );
			if ( is_array( $row ) ) {
				/* Audit-2 G2: a row written during the pending window (e.g. defaults
				 * saved before 103413 ran) yields to the 10.33.x original. */
				if ( $window > 0 ) {
					$legacy_present = null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $key ) );
					if ( self::prefer_legacy_over_window_row( (string) ( $row['updated_at'] ?? '' ), $window, $legacy_present, self::legacy_mirror_allowed( $key ) ) ) {
						wp_cache_delete( $key, 'options' );
						if ( ! self::set( $id, $key, get_option( $key, null ) ) ) { return false; }
					}
				}
				continue;
			}
			$fallback = array_key_exists( $key, $defaults ) ? $defaults[ $key ] : null;
			if ( ! self::set( $id, $key, get_option( $key, $fallback ) ) ) { return false; }
		}
		if ( ! self::migrate_dynamic_legacy_options( $id ) ) { return false; }
		/* The window is consumed; 103413 sets the contract marker right after. */
		delete_option( self::PENDING_WINDOW_OPTION );
		return true;
	}

	/**
	 * Policy keys every Connection must own explicitly: product/update switches,
	 * category mapping, pricing and order-automation policy.
	 *
	 * @return array<int,string>
	 */
	public static function policy_seed_keys() {
		return array(
			'mobo_core_only_in_stock',
			'global_product_auto_stock',
			'global_product_auto_price',
			'global_product_auto_title',
			'global_product_auto_compare_price',
			'global_product_auto_slug',
			'global_update_categories',
			'global_update_images',
			'global_product_auto_description',
			'mobo_core_category_mapping_enabled',
			'mobo_core_category_mapping_required',
			'mobo_default_category_id',
			'mobo_price_type',
			'global_additional_price',
			'global_additional_percentage',
			'mobo_dynamic_price',
			'mobo_core_price_rounding_step',
			'mobo_core_price_rounding_mode',
			'mobo_core_missing_variants_behavior',
			'mobo_core_mobo_order_submission_enabled',
			'mobo_core_mobo_order_auto_complete_enabled',
		);
	}

	/**
	 * Values a new Connection is initialized with: the documented defaults()
	 * (what runtime already uses when a row is absent), never another
	 * Connection's wp_options, plus explicit overrides.
	 *
	 * @param array $overrides key => value.
	 * @return array<string,mixed>
	 */
	public static function new_connection_seed_values( $overrides = array() ) {
		$defaults = class_exists( 'Mobo_Core_Settings' ) ? Mobo_Core_Settings::defaults() : array();
		$values = array();
		foreach ( self::policy_seed_keys() as $key ) {
			if ( array_key_exists( $key, $defaults ) ) {
				$values[ $key ] = $defaults[ $key ];
			}
		}
		foreach ( is_array( $overrides ) ? $overrides : array() as $key => $value ) {
			if ( self::is_scoped_key( (string) $key ) ) {
				$values[ (string) $key ] = $value;
			}
		}
		return $values;
	}

	/**
	 * B1: seed missing policy rows for a Connection so the admin UI and the
	 * runtime read the same explicit values. Existing rows are never touched.
	 *
	 * @param int   $connection_id Connection id.
	 * @param array $overrides     key => value.
	 * @return bool
	 */
	public static function seed_policy_defaults( $connection_id, $overrides = array() ) {
		$id = absint( $connection_id );
		if ( $id <= 0 || ! self::table_exists() ) { return false; }
		foreach ( self::new_connection_seed_values( $overrides ) as $key => $value ) {
			if ( self::has( $id, $key ) ) { continue; }
			if ( ! self::set( $id, $key, $value ) ) { return false; }
		}
		return true;
	}

	/** Migrate currently existing dynamic Source-owned options to Default. @return bool */
	public static function migrate_dynamic_legacy_options( $connection_id ) {
		global $wpdb;
		$id = absint( $connection_id );
		if ( $id <= 0 || ! self::table_exists() ) { return false; }
		foreach ( self::scoped_prefixes() as $prefix ) {
			$like = $wpdb->esc_like( $prefix ) . '%';
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC", $like ) );
			foreach ( is_array( $names ) ? $names : array() as $key ) {
				$key = (string) $key;
				$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table_name() . ' WHERE connection_id=%d AND setting_key=%s LIMIT 1', $id, $key ) );
				if ( null !== $exists ) { continue; }
				if ( ! self::set( $id, $key, get_option( $key, null ) ) ) { return false; }
			}
		}
		return true;
	}

	/**
	 * Existing legacy scoped option rows, including dynamic families.
	 * Migration/diagnostics only; runtime must never read these as authority.
	 *
	 * @return array<int,string>
	 */
	public static function legacy_option_names() {
		global $wpdb;
		if ( ! isset( $wpdb->options ) ) { return array(); }
		$names = array();
		$fixed = array_keys( self::scoped_keys() );
		if ( ! empty( $fixed ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $fixed ), '%s' ) );
			$sql = $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name IN ($placeholders)", $fixed );
			$rows = $wpdb->get_col( $sql );
			foreach ( is_array( $rows ) ? $rows : array() as $name ) { $names[] = (string) $name; }
		}
		foreach ( self::scoped_prefixes() as $prefix ) {
			$like = $wpdb->esc_like( $prefix ) . '%';
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
			foreach ( is_array( $rows ) ? $rows : array() as $name ) { $names[] = (string) $name; }
		}
		$names = array_values( array_unique( array_filter( $names, 'strlen' ) ) );
		sort( $names, SORT_STRING );
		return $names;
	}

	/**
	 * Terminally retire legacy scoped wp_options after durable adoption.
	 *
	 * Every legacy row must already have a durable Default Connection row. Cleanup
	 * is retry-safe: if deletion/proof fails, the contract marker is not advanced.
	 *
	 * @return bool
	 */
	public static function retire_legacy_options( $connection_id ) {
		global $wpdb;
		$id = absint( $connection_id );
		if ( $id <= 0 || ! self::table_exists() || ! self::is_default_connection( $id ) ) { return false; }
		$legacy = self::legacy_option_names();
		foreach ( $legacy as $key ) {
			$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table_name() . ' WHERE connection_id=%d AND setting_key=%s LIMIT 1', $id, $key ) );
			if ( null === $exists ) { return false; }
		}
		/* G4: rollback safety. Every legacy row is proven to have its durable copy
		 * above; the wp_options copies are KEPT in this release (and mirrored on
		 * Default writes) so a manual reinstall of 10.33.67 does not fall back to
		 * defaults (sell at cost, everything off). Runtime never reads them while
		 * durable storage exists. */
		if ( ! self::KEEP_LEGACY_OPTIONS ) {
			foreach ( $legacy as $key ) {
				delete_option( $key );
			}
			self::clear_cache();
			return array() === self::legacy_option_names();
		}
		/* Heavy runtime state is retired exactly as before G4. */
		foreach ( $legacy as $key ) {
			if ( ! self::legacy_mirror_allowed( $key ) ) { delete_option( $key ); }
		}
		self::clear_cache();
		foreach ( self::legacy_option_names() as $key ) {
			if ( ! self::legacy_mirror_allowed( $key ) ) { return false; }
		}
		return true;
	}

}
