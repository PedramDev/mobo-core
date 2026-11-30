<?php
/**
 * Secure Portal-driven self updater for Mobo Core.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mobo_Core_Remote_Updater {

	const STATUS_OPTION = 'mobo_core_remote_upgrade_status';
	const HISTORY_OPTION = 'mobo_core_remote_upgrade_history';
	const MAX_PACKAGE_BYTES = 52428800; // 50 MiB.

	/**
	 * Return compact deployment state.
	 *
	 * @return array
	 */
	public static function get_status() {
		$status = get_option( self::STATUS_OPTION, array() );
		if ( ! is_array( $status ) ) {
			$status = array();
		}

		return array(
			'success'        => true,
			'status'         => isset( $status['status'] ) ? sanitize_key( (string) $status['status'] ) : 'idle',
			'currentVersion' => defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '',
			'buildFingerprint' => self::get_build_fingerprint(),
			'deploymentId'   => isset( $status['deploymentId'] ) ? sanitize_text_field( (string) $status['deploymentId'] ) : '',
			'fromVersion'    => isset( $status['fromVersion'] ) ? sanitize_text_field( (string) $status['fromVersion'] ) : '',
			'targetVersion'  => isset( $status['targetVersion'] ) ? sanitize_text_field( (string) $status['targetVersion'] ) : '',
			'startedAt'      => isset( $status['startedAt'] ) ? sanitize_text_field( (string) $status['startedAt'] ) : '',
			'completedAt'    => isset( $status['completedAt'] ) ? sanitize_text_field( (string) $status['completedAt'] ) : '',
			'lastError'      => isset( $status['lastError'] ) ? sanitize_text_field( (string) $status['lastError'] ) : '',
			'rollbackReady'  => is_dir( self::backup_plugin_dir() ),
			/* 10.33.68: same shape as 10.34.78; the Backend skips hosts where an in-place swap is unsafe. */
			'filesystem'     => self::filesystem_status(),
			'upgradeBarrier' => class_exists( 'Mobo_Core_Upgrade_Coordinator' ) ? Mobo_Core_Upgrade_Coordinator::get_status() : array( 'active' => false, 'status' => 'unavailable' ),
		);
	}

	/**
	 * Apply one verified plugin package supplied by Portal.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function apply( $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			return new WP_Error( 'mobo_core_upgrade_invalid_payload', 'Invalid JSON payload.', array( 'status' => 400 ) );
		}

		$deployment_id = self::clean_identifier( isset( $params['deploymentId'] ) ? $params['deploymentId'] : '' );
		$target_version = self::clean_version( isset( $params['targetVersion'] ) ? $params['targetVersion'] : '' );
		$expected_current = self::clean_version( isset( $params['expectedCurrentVersion'] ) ? $params['expectedCurrentVersion'] : '' );
		$package_url = isset( $params['packageUrl'] ) ? esc_url_raw( (string) $params['packageUrl'] ) : '';
		$package_sha256 = isset( $params['packageSha256'] ) ? strtolower( trim( (string) $params['packageSha256'] ) ) : '';
		$target_build_fingerprint = isset( $params['targetBuildFingerprint'] ) ? strtolower( trim( (string) $params['targetBuildFingerprint'] ) ) : '';
		$signature_version = isset( $params['signatureVersion'] ) ? absint( $params['signatureVersion'] ) : 1;
		$download_token = isset( $params['downloadToken'] ) ? trim( (string) $params['downloadToken'] ) : '';
		$issued_at = isset( $params['issuedAt'] ) ? absint( $params['issuedAt'] ) : 0;
		$request_signature = isset( $params['requestSignature'] ) ? strtolower( trim( (string) $params['requestSignature'] ) ) : '';

		if ( '' === $deployment_id || '' === $target_version || '' === $package_url || ! preg_match( '/^[a-f0-9]{64}$/', $package_sha256 ) ) {
			return new WP_Error( 'mobo_core_upgrade_missing_fields', 'deploymentId, targetVersion, packageUrl and packageSha256 are required.', array( 'status' => 400 ) );
		}

		if ( strlen( $download_token ) < 32 || strlen( $download_token ) > 512 ) {
			return new WP_Error( 'mobo_core_upgrade_invalid_token', 'Package download token is invalid.', array( 'status' => 400 ) );
		}

		if ( ! self::verify_portal_signature( $deployment_id, $expected_current, $target_version, $target_build_fingerprint, $package_url, $package_sha256, $download_token, $issued_at, $request_signature, $signature_version ) ) {
			return new WP_Error( 'mobo_core_upgrade_signature_invalid', 'Portal deployment signature is invalid or expired.', array( 'status' => 401 ) );
		}

		if ( ! self::is_trusted_package_url( $package_url ) ) {
			return new WP_Error( 'mobo_core_upgrade_untrusted_url', 'Package URL does not match the secure Portal package endpoint policy.', array( 'status' => 400 ) );
		}

		$current_version = defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '';
		if ( '' !== $expected_current && ! hash_equals( $expected_current, $current_version ) ) {
			return new WP_Error(
				'mobo_core_upgrade_version_mismatch',
				'Installed version does not match the requested source version.',
				array(
					'status' => 409,
					'currentVersion' => $current_version,
					'expectedCurrentVersion' => $expected_current,
				)
			);
		}

		$version_comparison = version_compare( $target_version, $current_version );
		$current_build_fingerprint = self::get_build_fingerprint();
		if ( $version_comparison < 0 ) {
			return new WP_Error(
				'mobo_core_upgrade_downgrade_rejected',
				'Target version is older than the installed version.',
				array( 'status' => 409, 'currentVersion' => $current_version, 'buildFingerprint' => $current_build_fingerprint )
			);
		}
		if ( 0 === $version_comparison ) {
			if ( 2 !== $signature_version || ! preg_match( '/^[a-f0-9]{64}$/', $target_build_fingerprint ) ) {
				return new WP_Error(
					'mobo_core_upgrade_same_version_requires_build_identity',
					'Same-version deployment requires signed build identity protocol v2.',
					array( 'status' => 409, 'currentVersion' => $current_version, 'buildFingerprint' => $current_build_fingerprint )
				);
			}
			if ( preg_match( '/^[a-f0-9]{64}$/', $current_build_fingerprint ) && hash_equals( $target_build_fingerprint, $current_build_fingerprint ) ) {
				return array(
					'success'          => true,
					'status'           => 'already-current-build',
					'deploymentId'     => $deployment_id,
					'previousVersion'  => $current_version,
					'installedVersion' => $current_version,
					'buildFingerprint' => $current_build_fingerprint,
					'restartRequired'  => false,
					'queuesResumable'  => true,
				);
			}
		}

		/* 10.33.68 (ported from 10.34.78): copy_tree()/backup/rollback enumerate
		 * directories with scandir(); fail closed before touching any file when the
		 * host disabled it. */
		if ( ! self::can( 'scandir' ) ) {
			return new WP_Error( 'mobo_core_upgrade_host_unsupported', 'The host disabled scandir(); remote upgrade cannot run safely.', array( 'status' => 409, 'reason' => 'scandir_disabled' ) );
		}

		$lock = Mobo_Core_Lock::acquire( 'remote_plugin_upgrade', 900 );
		if ( false === $lock ) {
			return new WP_Error( 'mobo_core_upgrade_locked', 'Another plugin upgrade is already running.', array( 'status' => 423, 'retryAfter' => 60 ) );
		}

		/* Remove >1 h old .mobo-core-incoming-* copies a killed run left behind
		 * (frees disk before the preflight disk check). Best effort. */
		try {
			self::cleanup_stale_siblings( true );
		} catch ( Throwable $cleanup_error ) {
			unset( $cleanup_error );
		}

		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- remote deployment must survive hosts with a short default execution limit.
			@set_time_limit( 360 );
		}

		$tmp_file = '';
		$staging_dir = '';
		$backup_created = false;
		$destination_touched = false;
		$swap = array();
		$barrier_token = false;
		$barrier_activated = false;
		$barrier_result = 'not-started';
		$barrier_error = '';

		self::write_status(
			array(
				'status'        => 'downloading',
				'deploymentId'  => $deployment_id,
				'fromVersion'   => $current_version,
				'targetVersion' => $target_version,
				'startedAt'     => gmdate( 'c' ),
				'completedAt'   => '',
				'lastError'     => '',
			)
		);

		try {
			/* Download and fully validate before pausing site workers. */
			$tmp_file = self::download_package( $package_url, $download_token );
			if ( is_wp_error( $tmp_file ) ) {
				throw new RuntimeException( $tmp_file->get_error_message() );
			}

			$actual_sha256 = hash_file( 'sha256', $tmp_file );
			if ( ! is_string( $actual_sha256 ) || ! hash_equals( $package_sha256, strtolower( $actual_sha256 ) ) ) {
				throw new RuntimeException( 'Downloaded package SHA-256 does not match the Portal release.' );
			}

			self::update_status_stage( 'validating' );
			$validation = self::validate_package( $tmp_file, $target_version, $deployment_id, $target_build_fingerprint );
			if ( is_wp_error( $validation ) ) {
				throw new RuntimeException( $validation->get_error_message() );
			}
			$staging_dir = isset( $validation['stagingDir'] ) ? (string) $validation['stagingDir'] : '';

			/* 10.33.68 (ported from 10.34.78): prove the plugin directory can be
			 * swapped and that there is disk room BEFORE pausing site workers; such a
			 * host is refused untouched instead of failing half-way. */
			$filesystem_preflight = self::filesystem_preflight();
			if ( is_wp_error( $filesystem_preflight ) ) {
				throw new RuntimeException( $filesystem_preflight->get_error_message() );
			}

			self::update_status_stage( 'draining' );
			$barrier_token = class_exists( 'Mobo_Core_Upgrade_Coordinator' )
				? Mobo_Core_Upgrade_Coordinator::activate( $deployment_id, 900 )
				: false;
			if ( false === $barrier_token ) {
				$busy = array(
					'status'        => 'blocked-site-busy',
					'deploymentId'  => $deployment_id,
					'fromVersion'   => $current_version,
					'targetVersion' => $target_version,
					'startedAt'     => self::current_status_value( 'startedAt' ),
					'completedAt'   => gmdate( 'c' ),
					'lastError'     => 'Another upgrade barrier is already active.',
				);
				self::write_status( $busy );
				return new WP_Error( 'mobo_core_upgrade_barrier_locked', $busy['lastError'], array( 'status' => 423, 'retryAfter' => 60 ) );
			}
			$barrier_activated = true;
			$barrier_result = 'draining';

			$drain_timeout = self::resolve_effective_drain_timeout();
			$drained = Mobo_Core_Upgrade_Coordinator::wait_for_quiescence( $barrier_token, $drain_timeout, 900 );
			if ( is_wp_error( $drained ) ) {
				$data = $drained->get_error_data();
				$data = is_array( $data ) ? $data : array();
				$drain_message = self::with_blocking_lock_summary( $drained->get_error_message(), isset( $data['activeLocks'] ) ? $data['activeLocks'] : array() );
				$blocked = array(
					'status'        => 'blocked-site-busy',
					'deploymentId'  => $deployment_id,
					'fromVersion'   => $current_version,
					'targetVersion' => $target_version,
					'startedAt'     => self::current_status_value( 'startedAt' ),
					'completedAt'   => gmdate( 'c' ),
					'lastError'     => sanitize_text_field( $drain_message ),
				);
				self::write_status( $blocked );
				$barrier_result = 'blocked-site-busy';
				$barrier_error  = $blocked['lastError'];
				return new WP_Error(
					$drained->get_error_code(),
					$drain_message,
					array_merge(
						$data,
						array(
							'status'        => isset( $data['status'] ) ? absint( $data['status'] ) : 423,
							'retryAfter'    => isset( $data['retryAfter'] ) ? absint( $data['retryAfter'] ) : 60,
							'currentVersion'=> $current_version,
						)
					)
				);
			}

			$barrier_result = 'drained';
			Mobo_Core_Upgrade_Coordinator::mark_stage( $barrier_token, 'drained' );

			if ( ! Mobo_Core_Lock::renew( 'remote_plugin_upgrade', $lock, 900 ) || ! Mobo_Core_Upgrade_Coordinator::renew( $barrier_token, 900 ) ) {
				$lease_message = 'Upgrade lease was lost before filesystem replacement.';
				$barrier_result = 'failed';
				$barrier_error  = $lease_message;
				Mobo_Core_Upgrade_Coordinator::mark_stage( $barrier_token, 'failed', array( 'lastError' => $lease_message ) );
				$failed = array(
					'status'        => 'failed',
					'deploymentId'  => $deployment_id,
					'fromVersion'   => $current_version,
					'targetVersion' => $target_version,
					'startedAt'     => self::current_status_value( 'startedAt' ),
					'completedAt'   => gmdate( 'c' ),
					'lastError'     => $lease_message,
				);
				self::write_status( $failed );
				self::append_history( $failed );
				return new WP_Error( 'mobo_core_upgrade_lease_lost', $lease_message, array( 'status' => 409, 'retryAfter' => 60 ) );
			}

			self::update_status_stage( 'backing-up' );
			$barrier_result = 'backing-up';
			Mobo_Core_Upgrade_Coordinator::mark_stage( $barrier_token, 'backing-up' );
			$backup = self::create_backup();
			if ( is_wp_error( $backup ) ) {
				throw new RuntimeException( $backup->get_error_message() );
			}
			$backup_created = true;

			if ( ! Mobo_Core_Lock::renew( 'remote_plugin_upgrade', $lock, 900 ) || ! Mobo_Core_Upgrade_Coordinator::renew( $barrier_token, 900 ) ) {
				throw new RuntimeException( 'Upgrade lease was lost after backup and before plugin installation.' );
			}

			self::update_status_stage( 'installing' );
			$barrier_result = 'installing';
			Mobo_Core_Upgrade_Coordinator::mark_stage( $barrier_token, 'installing' );
			/* 10.33.68: unpacked tree next to the live folder, swap by rename; the
			 * previous folder stays aside until the new one is verified. */
			$installed = self::swap_install_from_staging( $staging_dir, $target_version, $destination_touched, $swap );
			if ( is_wp_error( $installed ) ) {
				throw new RuntimeException( $installed->get_error_message() );
			}

			self::update_status_stage( 'verifying' );
			$barrier_result = 'verifying';
			Mobo_Core_Upgrade_Coordinator::mark_stage( $barrier_token, 'verifying' );

			$disk_version = self::read_disk_plugin_version();
			if ( ! hash_equals( $target_version, $disk_version ) ) {
				throw new RuntimeException( 'Installed files do not report the requested target version.' );
			}
			$disk_build_fingerprint = self::get_build_fingerprint();
			if ( '' !== $target_build_fingerprint && ! hash_equals( $target_build_fingerprint, $disk_build_fingerprint ) ) {
				throw new RuntimeException( 'Installed files do not report the requested target build fingerprint.' );
			}

			$completed = array(
				'status'        => 'completed',
				'deploymentId'  => $deployment_id,
				'fromVersion'   => $current_version,
				'targetVersion' => $target_version,
				'targetBuildFingerprint' => $disk_build_fingerprint,
				'startedAt'     => self::current_status_value( 'startedAt' ),
				'completedAt'   => gmdate( 'c' ),
				'lastError'     => '',
			);
			self::write_status( $completed );
			self::append_history( $completed );
			$barrier_result = 'completed';
			Mobo_Core_Upgrade_Coordinator::mark_stage( $barrier_token, 'completed' );
			self::discard_swap_aside( $swap );
			$swap = array();

			return array(
				'success'          => true,
				'status'           => 'completed',
				'deploymentId'     => $deployment_id,
				'previousVersion'  => $current_version,
				'installedVersion' => $disk_version,
				'buildFingerprint' => $disk_build_fingerprint,
				'restartRequired'  => false,
				'queuesResumable'  => true,
			);
		} catch ( Throwable $e ) {
			$rollback_error = '';
			if ( $destination_touched ) {
				/* 10.33.68: put the untouched previous folder back by rename; the
				 * copy-based backup is only the fallback. */
				try {
					$rollback = self::rollback_swap( $swap );
				} catch ( Throwable $rollback_exception ) {
					$rollback = new WP_Error( 'mobo_core_upgrade_rollback_exception', $rollback_exception->getMessage() );
				}
				if ( is_wp_error( $rollback ) && $backup_created ) {
					try {
						$rollback = self::restore_backup();
					} catch ( Throwable $restore_exception ) {
						$rollback = new WP_Error( 'mobo_core_upgrade_restore_exception', $restore_exception->getMessage() );
					}
				}
				if ( is_wp_error( $rollback ) ) {
					$rollback_error = ' Rollback failed: ' . $rollback->get_error_message();
				}
			} else {
				/* The live tree was never moved; drop a staged copy if one exists. */
				self::discard_swap_incoming( $swap );
			}

			$message = sanitize_text_field( $e->getMessage() . $rollback_error );
			$barrier_result = 'failed';
			$barrier_error  = $message;
			if ( $barrier_activated && false !== $barrier_token && class_exists( 'Mobo_Core_Upgrade_Coordinator' ) ) {
				Mobo_Core_Upgrade_Coordinator::mark_stage( $barrier_token, 'failed', array( 'lastError' => $message ) );
			}
			$failed = array(
				'status'        => 'failed',
				'deploymentId'  => $deployment_id,
				'fromVersion'   => $current_version,
				'targetVersion' => $target_version,
				'startedAt'     => self::current_status_value( 'startedAt' ),
				'completedAt'   => gmdate( 'c' ),
				'lastError'     => $message,
			);
			self::write_status( $failed );
			self::append_history( $failed );

			return new WP_Error( 'mobo_core_upgrade_failed', $message, array( 'status' => 500 ) );
		} finally {
			if ( is_string( $tmp_file ) && '' !== $tmp_file && is_file( $tmp_file ) ) {
				wp_delete_file( $tmp_file );
			}
			if ( '' !== $staging_dir && is_dir( $staging_dir ) ) {
				self::delete_tree( $staging_dir );
			}
			if ( $barrier_activated && false !== $barrier_token && class_exists( 'Mobo_Core_Upgrade_Coordinator' ) ) {
				Mobo_Core_Upgrade_Coordinator::release(
					$barrier_token,
					$barrier_result,
					array( 'lastError' => $barrier_error )
				);
			}
			Mobo_Core_Lock::release( 'remote_plugin_upgrade', $lock );

			/* Resume preserved queue/sync cursors after the barrier is gone. */
			if ( $barrier_activated && class_exists( 'Mobo_Core_Self_Runner' ) ) {
				try {
					Mobo_Core_Self_Runner::kick( 'plugin-upgrade-release', true );
				} catch ( Throwable $ignored ) {
					// The next real cron/heartbeat will resume work.
				}
			}
		}
	}


	/**
	 * Resolve the drain timeout with enough headroom for configured blocking Mobo
	 * HTTP calls. This does not wait for lease TTLs; live workers still need to
	 * release at a safe boundary and the existing hard cap remains 300 seconds.
	 *
	 * @return int
	 */
	private static function resolve_effective_drain_timeout() {
		$configured = class_exists( 'Mobo_Core_Settings' )
			? Mobo_Core_Settings::get_int( 'mobo_core_upgrade_drain_timeout_seconds', 120, 15, 300 )
			: 120;

		if ( ! class_exists( 'Mobo_Core_Settings' ) ) {
			return max( 15, min( 300, absint( $configured ) ) );
		}

		$api_timeout      = Mobo_Core_Settings::get_int( 'mobo_core_api_request_timeout_seconds', 60, 5, 180 );
		$payload_timeout  = Mobo_Core_Settings::get_int( 'mobo_core_payload_pull_timeout_seconds', 60, 5, 180 );
		$checkout_timeout = Mobo_Core_Settings::get_int( 'mobo_core_checkout_mobo_timeout_seconds', 8, 2, 20 );
		$blocking_timeout = max( 15, $api_timeout, $payload_timeout, $checkout_timeout );
		$minimum_safe     = min( 300, $blocking_timeout + 30 );

		return min( 300, max( absint( $configured ), $minimum_safe ) );
	}

	/**
	 * Add bounded lock diagnostics to a retryable busy-upgrade error.
	 *
	 * @param string $message Base message.
	 * @param array  $locks Blocking lock map.
	 * @return string
	 */
	private static function with_blocking_lock_summary( $message, $locks ) {
		$message = sanitize_text_field( (string) $message );
		if ( ! is_array( $locks ) || empty( $locks ) ) {
			return $message;
		}

		$parts = array();
		foreach ( array_slice( $locks, 0, 5, true ) as $name => $status ) {
			$name = sanitize_key( (string) $name );
			if ( '' === $name ) {
				continue;
			}
			$remaining = is_array( $status ) && isset( $status['remainingSeconds'] ) ? absint( $status['remainingSeconds'] ) : 0;
			$parts[] = $remaining > 0 ? $name . ' (' . $remaining . 's)' : $name;
		}

		if ( empty( $parts ) ) {
			return $message;
		}

		return $message . ' Blocking locks: ' . implode( ', ', $parts ) . '.';
	}

	private static function download_package( $url, $token ) {
		$license_token = trim( (string) get_option( 'mobo_core_token', '' ) );
		if ( '' === $license_token ) {
			return new WP_Error( 'mobo_core_upgrade_missing_license_token', 'کد لایسنس برای دانلود بسته Deploy ثبت نشده است.' );
		}
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $license_token ) ) {
			return new WP_Error( 'mobo_core_upgrade_invalid_license_token', 'ساختار کد لایسنس برای دانلود بسته Deploy معتبر نیست.' );
		}
		if ( ! self::is_trusted_package_url( $url ) ) {
			return new WP_Error( 'mobo_core_upgrade_untrusted_redirect', 'Package URL is outside the trusted package policy.' );
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp = wp_tempnam( 'mobo-core-update.zip' );
		if ( ! $tmp ) {
			return new WP_Error( 'mobo_core_upgrade_temp_failed', 'Could not create a temporary package file.' );
		}

		$initial_url = esc_url_raw( (string) $url );
		$current_url = $initial_url;
		$response    = null;
		for ( $redirects = 0; $redirects <= 3; $redirects++ ) {
			@file_put_contents( $tmp, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temp stream target must be truncated between manually validated redirects.
			$headers = array(
				'Accept'                => 'application/zip, application/octet-stream',
				'Token'                 => $license_token,
				'X-Mobo-Package-Token'  => $token,
				'Cache-Control'          => 'no-store',
				'X-Mobo-Plugin-Version'  => defined( 'MOBO_CORE_VERSION' ) ? MOBO_CORE_VERSION : '',
			);
			$headers = Mobo_Core_Portal_Request_Signer::sign_headers( 'GET', $current_url, '', $headers );
			if ( is_wp_error( $headers ) ) {
				wp_delete_file( $tmp );
				return $headers;
			}

			$response = wp_remote_get(
				$current_url,
				array(
					'timeout'             => 90,
					'redirection'         => 0,
					'sslverify'           => true,
					'stream'              => true,
					'filename'            => $tmp,
					'limit_response_size' => self::MAX_PACKAGE_BYTES,
					'headers'             => $headers,
				)
			);

			if ( is_wp_error( $response ) ) {
				wp_delete_file( $tmp );
				return $response;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( ! in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				break;
			}
			if ( $redirects >= 3 ) {
				wp_delete_file( $tmp );
				return new WP_Error( 'mobo_core_upgrade_too_many_redirects', 'Portal package endpoint exceeded the redirect limit.' );
			}
			$next = self::resolve_package_redirect_url( $current_url, wp_remote_retrieve_header( $response, 'location' ) );
			if ( is_wp_error( $next ) || ! self::is_trusted_package_url( $next ) || ! self::same_url_origin( $initial_url, $next ) ) {
				wp_delete_file( $tmp );
				return is_wp_error( $next ) ? $next : new WP_Error( 'mobo_core_upgrade_untrusted_redirect', 'Package redirect left the trusted package origin.' );
			}
			$current_url = $next;
		}

		$code = is_array( $response ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
		if ( 200 !== $code ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'mobo_core_upgrade_download_http', 'Portal package endpoint returned HTTP ' . $code . '.' );
		}
		$size = is_file( $tmp ) ? filesize( $tmp ) : 0;
		if ( ! $size || $size > self::MAX_PACKAGE_BYTES ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'mobo_core_upgrade_package_size', 'Downloaded package is empty or exceeds 50 MiB.' );
		}
		return $tmp;
	}

	private static function resolve_package_redirect_url( $current_url, $location ) {
		$location = trim( (string) $location );
		if ( '' === $location ) {
			return new WP_Error( 'mobo_core_upgrade_redirect_location_missing', 'Package redirect did not include a Location header.' );
		}
		if ( preg_match( '#^https?://#i', $location ) ) {
			return esc_url_raw( $location );
		}
		$parts = wp_parse_url( $current_url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return new WP_Error( 'mobo_core_upgrade_redirect_base_invalid', 'Package redirect base URL is invalid.' );
		}
		$port   = isset( $parts['port'] ) ? ':' . absint( $parts['port'] ) : '';
		$origin = $parts['scheme'] . '://' . $parts['host'] . $port;
		if ( 0 === strpos( $location, '/' ) ) {
			return esc_url_raw( $origin . $location );
		}
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$dir  = preg_replace( '#/[^/]*$#', '/', $path );
		return esc_url_raw( $origin . $dir . $location );
	}

	private static function same_url_origin( $a, $b ) {
		$pa = wp_parse_url( $a );
		$pb = wp_parse_url( $b );
		if ( ! is_array( $pa ) || ! is_array( $pb ) || empty( $pa['scheme'] ) || empty( $pa['host'] ) || empty( $pb['scheme'] ) || empty( $pb['host'] ) ) {
			return false;
		}
		$sa = strtolower( (string) $pa['scheme'] );
		$sb = strtolower( (string) $pb['scheme'] );
		$ha = strtolower( rtrim( (string) $pa['host'], '.' ) );
		$hb = strtolower( rtrim( (string) $pb['host'], '.' ) );
		$porta = isset( $pa['port'] ) ? absint( $pa['port'] ) : ( 'https' === $sa ? 443 : 80 );
		$portb = isset( $pb['port'] ) ? absint( $pb['port'] ) : ( 'https' === $sb ? 443 : 80 );
		return $sa === $sb && $ha === $hb && $porta === $portb;
	}

	/**
	 * Initialize the only filesystem mode suitable for unattended REST upgrades.
	 * FTP/SSH credential prompts cannot be completed by a background deployment.
	 *
	 * @return true|WP_Error
	 */
	private static function initialize_direct_filesystem() {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		global $wp_filesystem;
		if ( is_object( $wp_filesystem ) ) {
			return true;
		}

		$force_direct = static function () {
			return 'direct';
		};
		add_filter( 'filesystem_method', $force_direct, PHP_INT_MAX );
		$initialized = WP_Filesystem( array(), ABSPATH, true );
		remove_filter( 'filesystem_method', $force_direct, PHP_INT_MAX );

		if ( ! $initialized || ! is_object( $wp_filesystem ) ) {
			return new WP_Error(
				'mobo_core_upgrade_filesystem',
				'Could not access filesystem. PHP must have direct write access to wp-content and the plugin directory.'
			);
		}

		if ( ! $wp_filesystem->is_writable( WP_CONTENT_DIR ) || ! $wp_filesystem->is_writable( WP_PLUGIN_DIR ) ) {
			return new WP_Error(
				'mobo_core_upgrade_filesystem_not_writable',
				'WordPress content or plugin directory is not writable by PHP.'
			);
		}

		return true;
	}

	private static function validate_package( $zip_file, $target_version, $deployment_id, $target_build_fingerprint = '' ) {
		$filesystem = self::initialize_direct_filesystem();
		if ( is_wp_error( $filesystem ) ) {
			return $filesystem;
		}

		$staging = trailingslashit( MOBO_CORE_DATA_DIR ) . 'upgrade-staging/' . sanitize_file_name( $deployment_id );
		self::delete_tree( $staging );
		if ( ! wp_mkdir_p( $staging ) ) {
			return new WP_Error( 'mobo_core_upgrade_staging_failed', 'Could not create the validation directory.' );
		}

		$result = unzip_file( $zip_file, $staging );
		if ( is_wp_error( $result ) ) {
			self::delete_tree( $staging );
			return $result;
		}

		$main_file = trailingslashit( $staging ) . 'mobo-core/mobo-core.php';
		if ( ! is_file( $main_file ) ) {
			self::delete_tree( $staging );
			return new WP_Error( 'mobo_core_upgrade_invalid_layout', 'Package must contain mobo-core/mobo-core.php.' );
		}

		$version = self::read_header_version( $main_file );
		if ( '' === $version || ! hash_equals( $target_version, $version ) ) {
			self::delete_tree( $staging );
			return new WP_Error( 'mobo_core_upgrade_version_invalid', 'Package plugin header does not match targetVersion.' );
		}

		$required_files = array(
			'mobo-core/includes/class-mobo-core-rest-controller.php',
			'mobo-core/includes/class-mobo-core-remote-updater.php',
			'mobo-core/includes/class-mobo-core-portal-request-signer.php',
			'mobo-core/includes/class-mobo-core-upgrade-coordinator.php',
			'mobo-core/includes/class-mobo-core-migration.php',
			'mobo-core/mobo-core-manifest.json',
		);
		foreach ( $required_files as $relative ) {
			if ( ! is_file( trailingslashit( $staging ) . $relative ) ) {
				self::delete_tree( $staging );
				return new WP_Error( 'mobo_core_upgrade_required_file_missing', 'Package is missing required file: ' . $relative );
			}
		}

		$manifest_validation = self::validate_manifest( $staging, $version );
		if ( is_wp_error( $manifest_validation ) ) {
			self::delete_tree( $staging );
			return $manifest_validation;
		}
		if ( '' !== $target_build_fingerprint && ! hash_equals( $target_build_fingerprint, $manifest_validation ) ) {
			self::delete_tree( $staging );
			return new WP_Error( 'mobo_core_upgrade_build_fingerprint_mismatch', 'Plugin package build fingerprint does not match targetBuildFingerprint.' );
		}

		return array( 'stagingDir' => $staging, 'version' => $version, 'buildFingerprint' => $manifest_validation );
	}

	private static function validate_manifest( $staging, $expected_version ) {
		return self::inspect_manifest_root( trailingslashit( $staging ) . 'mobo-core', $expected_version );
	}

	/**
	 * Verify one plugin tree against its own manifest (version, every hash, no
	 * symlinks, no untracked files). Same rules validate_package() has applied
	 * since 10.33.67; also used on the copy staged next to the live plugin.
	 *
	 * @param string $plugin_root      Plugin root (contains mobo-core.php).
	 * @param string $expected_version Expected version.
	 * @return string|WP_Error Build fingerprint.
	 */
	private static function inspect_manifest_root( $plugin_root, $expected_version ) {
		$plugin_root = untrailingslashit( (string) $plugin_root );
		$manifest_file = trailingslashit( $plugin_root ) . 'mobo-core-manifest.json';
		$raw = @file_get_contents( $manifest_file );
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return new WP_Error( 'mobo_core_upgrade_manifest_missing', 'Plugin package manifest could not be read.' );
		}

		$manifest = json_decode( $raw, true );
		if ( ! is_array( $manifest ) ||
			empty( $manifest['files'] ) ||
			! is_array( $manifest['files'] ) ||
			'sha256' !== strtolower( isset( $manifest['algorithm'] ) ? (string) $manifest['algorithm'] : '' ) ||
			! hash_equals( $expected_version, self::clean_version( isset( $manifest['version'] ) ? $manifest['version'] : '' ) ) ) {
			return new WP_Error( 'mobo_core_upgrade_manifest_invalid', 'Plugin package manifest is invalid or does not match targetVersion.' );
		}

		$tracked = array();
		foreach ( $manifest['files'] as $relative => $expected_hash ) {
			$relative = str_replace( '\\', '/', trim( (string) $relative ) );
			$expected_hash = strtolower( trim( (string) $expected_hash ) );
			if ( '' === $relative ||
				0 === strpos( $relative, '/' ) ||
				false !== strpos( $relative, '../' ) ||
				! preg_match( '/^[a-f0-9]{64}$/', $expected_hash ) ) {
				return new WP_Error( 'mobo_core_upgrade_manifest_entry_invalid', 'Plugin manifest contains an unsafe or invalid entry.' );
			}

			$file = trailingslashit( $plugin_root ) . $relative;
			if ( is_link( $file ) ) {
				return new WP_Error( 'mobo_core_upgrade_symlink_rejected', 'Plugin package must not contain symbolic links: ' . sanitize_text_field( $relative ) );
			}
			$real_root = realpath( $plugin_root );
			$real_file = realpath( $file );

			if ( false !== $real_root ) {
				$real_root = trailingslashit( wp_normalize_path( $real_root ) );
			}

			if ( false !== $real_file ) {
				$real_file = wp_normalize_path( $real_file );
			}

			if (
				false === $real_root ||
				false === $real_file ||
				0 !== strpos( $real_file, $real_root ) ||
				! is_file( $real_file )
			) {
				return new WP_Error( 'mobo_core_upgrade_manifest_file_missing', 'Plugin manifest references a missing file: ' . sanitize_text_field( $relative ) );
			}

			$actual_hash = hash_file( 'sha256', $real_file );
			if ( ! is_string( $actual_hash ) || ! hash_equals( $expected_hash, strtolower( $actual_hash ) ) ) {
				return new WP_Error( 'mobo_core_upgrade_manifest_hash_mismatch', 'Plugin file hash does not match manifest: ' . sanitize_text_field( $relative ) );
			}
			$tracked[ $relative ] = true;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $plugin_root, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::LEAVES_ONLY
		);
		foreach ( $iterator as $file_info ) {
			if ( $file_info->isLink() ) {
				return new WP_Error( 'mobo_core_upgrade_symlink_rejected', 'Plugin package contains a symbolic link, which is not allowed.' );
			}
			if ( ! $file_info->isFile() ) {
				continue;
			}
			$absolute = str_replace( '\\', '/', $file_info->getPathname() );
			$root = trailingslashit( str_replace( '\\', '/', $plugin_root ) );
			$relative = ltrim( substr( $absolute, strlen( $root ) ), '/' );
			if ( 'mobo-core-manifest.json' === $relative ) {
				continue;
			}
			if ( ! isset( $tracked[ $relative ] ) ) {
				return new WP_Error( 'mobo_core_upgrade_manifest_untracked_file', 'Plugin package contains an untracked file: ' . sanitize_text_field( $relative ) );
			}
		}

		return self::build_fingerprint_from_files( $manifest['files'] );
	}

	/**
	 * Whether a PHP function can be called (function_exists and not listed in
	 * disable_functions / the Suhosin blacklist).
	 *
	 * @param string $function Function name.
	 * @return bool
	 */
	private static function can( $function ) {
		if ( class_exists( 'Mobo_Core_Upgrade_Preflight' ) ) {
			return Mobo_Core_Upgrade_Preflight::can( $function );
		}
		$function = strtolower( (string) $function );
		$disabled = function_exists( 'ini_get' ) ? array_map( 'trim', explode( ',', strtolower( (string) @ini_get( 'disable_functions' ) ) ) ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return function_exists( $function ) && ! in_array( $function, $disabled, true );
	}

	/**
	 * Hidden sibling directory of the live plugin tree (same parent, so rename()
	 * stays on one filesystem; get_plugins() skips dot-directories). The name
	 * matches the 10.34.78 stale-sibling cleanup pattern.
	 *
	 * @param string $purpose incoming|previous|restore|probe|new.
	 * @return string
	 */
	private static function sibling_dir( $purpose ) {
		$live = untrailingslashit( MOBO_CORE_PLUGIN_DIR );
		return trailingslashit( dirname( $live ) ) . '.mobo-core-' . sanitize_key( (string) $purpose ) . '-' . gmdate( 'YmdHis' ) . '-' . substr( md5( uniqid( '', true ) ), 0, 8 );
	}

	/**
	 * Before draining: the plugin directory and its parent are writable, PHP can
	 * create and rename a directory next to the live plugin, and there is room
	 * for the staged copy and the backup (free >= max(3 x plugin tree, 20 MB) in
	 * wp-content/plugins and in the Mobo data directory). Ported from 10.34.78.
	 *
	 * @return true|WP_Error
	 */
	private static function filesystem_preflight() {
		$live   = untrailingslashit( MOBO_CORE_PLUGIN_DIR );
		$parent = dirname( $live );
		if ( ! is_dir( $live ) || ! is_writable( $parent ) || ! is_writable( $live ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
			return new WP_Error( 'mobo_core_upgrade_filesystem_not_writable', 'The plugin directory is not writable by PHP; remote upgrade was refused before any change.' );
		}
		if ( ! self::can( 'rename' ) ) {
			return new WP_Error( 'mobo_core_upgrade_filesystem_rename_failed', 'The host disabled rename(); remote upgrade was refused before any change.' );
		}
		/* Both names match the stale-sibling cleanup pattern, so a leftover is removed. */
		$probe = self::sibling_dir( 'probe' );
		$moved = self::sibling_dir( 'probe' );
		while ( $moved === $probe ) {
			$moved = self::sibling_dir( 'probe' );
		}
		$ok    = @mkdir( $probe, 0755 ) && self::fs_rename( $probe, $moved ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		@rmdir( $probe ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( $moved ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		if ( ! $ok ) {
			return new WP_Error( 'mobo_core_upgrade_filesystem_rename_failed', 'PHP cannot create/rename directories in wp-content/plugins; remote upgrade was refused before any change.' );
		}

		$need = max( 3 * max( 1, self::tree_bytes( $live ) ), 20 * 1024 * 1024 );
		foreach ( array( $parent, MOBO_CORE_DATA_DIR ) as $path ) {
			$free = self::can( 'disk_free_space' ) && file_exists( $path ) ? @disk_free_space( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $free && (float) $free < (float) $need ) {
				return new WP_Error( 'mobo_core_upgrade_low_disk', 'Not enough free disk space for the staged plugin copy and backup; remote upgrade was refused before any change.' );
			}
		}
		return true;
	}

	/**
	 * Filesystem facts for /upgrade/status (no paths). Same shape as 10.34.78.
	 *
	 * @return array
	 */
	public static function filesystem_status() {
		$method = '';
		if ( defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			if ( function_exists( 'get_filesystem_method' ) ) {
				$method = (string) get_filesystem_method( array(), WP_PLUGIN_DIR, true );
			}
		}
		/* null = unknown: without a callable posix_geteuid() there is no meaningful
		 * effective uid (the script-owner uid is not it), and a PHP 7.4 disabled
		 * function can still pass function_exists() and warn into the JSON. */
		$owner_match = null;
		if ( self::can( 'fileowner' ) && self::can( 'posix_geteuid' ) && defined( 'MOBO_CORE_PLUGIN_FILE' ) ) {
			$owner = @fileowner( MOBO_CORE_PLUGIN_FILE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$uid   = @posix_geteuid(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $owner && is_int( $uid ) ) {
				$owner_match = (int) $owner === $uid;
			}
		}
		$live = untrailingslashit( MOBO_CORE_PLUGIN_DIR );
		return array(
			'method'            => $method,
			'direct'            => 'direct' === $method,
			'fileOwnerMatch'    => $owner_match,
			'pluginDirWritable' => is_dir( $live ) && is_writable( $live ) && is_writable( dirname( $live ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
		);
	}

	/**
	 * Copy the validated package next to the live tree, verify the copy against
	 * its manifest, then swap by rename. The previous tree is kept aside (see
	 * $swap) until apply() verified the new one; rollback_swap() renames it back.
	 *
	 * @param string $staging_dir         validate_package() staging dir (contains mobo-core/).
	 * @param string $target_version      Expected version.
	 * @param bool   $destination_touched Set true only once the live tree was renamed.
	 * @param array  $swap                Receives live/aside paths once the live tree moved.
	 * @return true|WP_Error
	 */
	private static function swap_install_from_staging( $staging_dir, $target_version, &$destination_touched, &$swap ) {
		$source = trailingslashit( (string) $staging_dir ) . 'mobo-core';
		if ( '' === (string) $staging_dir || ! is_file( $source . '/mobo-core.php' ) ) {
			return new WP_Error( 'mobo_core_upgrade_staging_missing', 'Validated package staging directory is missing.' );
		}
		$incoming = self::sibling_dir( 'incoming' );
		$swap     = array( 'incoming' => $incoming );
		self::fault( 'swap.before_copy' );
		if ( ! self::copy_tree( $source, $incoming ) ) {
			self::delete_tree( $incoming );
			return new WP_Error( 'mobo_core_upgrade_install_failed', 'Could not stage the new plugin files next to the live plugin.' );
		}
		$check = self::inspect_manifest_root( $incoming, self::clean_version( $target_version ) );
		if ( is_wp_error( $check ) ) {
			self::delete_tree( $incoming );
			return new WP_Error( 'mobo_core_upgrade_install_failed', 'Staged plugin files failed manifest verification: ' . sanitize_text_field( $check->get_error_message() ) );
		}

		self::preload_runtime_classes();
		$live  = untrailingslashit( MOBO_CORE_PLUGIN_DIR );
		$aside = self::sibling_dir( 'previous' );
		self::fault( 'swap.before_aside' );
		if ( ! self::fs_rename( $live, $aside ) ) {
			self::delete_tree( $incoming );
			return new WP_Error( 'mobo_core_upgrade_swap_failed', 'Could not move the current plugin directory aside; nothing was changed.' );
		}
		$destination_touched = true;
		$swap = array( 'live' => $live, 'aside' => $aside, 'incoming' => $incoming );

		self::fault( 'swap.before_incoming' );
		if ( ! self::fs_rename( $incoming, $live ) ) {
			if ( self::fs_rename( $aside, $live ) ) {
				$destination_touched = false;
				$swap = array( 'incoming' => $incoming );
				self::delete_tree( $incoming );
			}
			/* Otherwise keep the incoming copy until rollback_swap() has confirmed the
			 * previous tree is live again; it deletes it then. */
			return new WP_Error( 'mobo_core_upgrade_swap_failed', 'Could not move the new plugin directory into place; the previous directory was put back.' );
		}
		self::invalidate_opcache_tree( $live );
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( true );
		}
		return true;
	}

	/**
	 * Undo a swap: move the new tree out and rename the untouched previous tree
	 * back into place.
	 *
	 * @param array $swap live/aside paths from swap_install_from_staging().
	 * @return true|WP_Error
	 */
	private static function rollback_swap( $swap ) {
		$live  = is_array( $swap ) && ! empty( $swap['live'] ) ? (string) $swap['live'] : '';
		$aside = is_array( $swap ) && ! empty( $swap['aside'] ) ? (string) $swap['aside'] : '';
		if ( '' === $live || '' === $aside || ! is_file( $aside . '/mobo-core.php' ) ) {
			return new WP_Error( 'mobo_core_upgrade_rollback_unavailable', 'The previous plugin directory is not available for a rename rollback.' );
		}
		$failed = '';
		self::fault( 'rollback.before_failed_aside' );
		if ( file_exists( $live ) ) {
			$failed = self::sibling_dir( 'new' );
			if ( ! self::fs_rename( $live, $failed ) ) {
				return new WP_Error( 'mobo_core_upgrade_rollback_failed', 'Could not move the new plugin directory out of place.' );
			}
		}
		self::fault( 'rollback.before_restore' );
		if ( ! self::fs_rename( $aside, $live ) ) {
			if ( '' !== $failed ) {
				self::fs_rename( $failed, $live );
			}
			return new WP_Error( 'mobo_core_upgrade_rollback_failed', 'Could not rename the previous plugin directory back into place.' );
		}
		self::invalidate_opcache_tree( $live );
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( true );
		}
		if ( '' !== $failed ) {
			self::delete_tree( $failed );
		}
		if ( self::previous_tree_is_live( $live, $aside ) ) {
			self::discard_swap_incoming( $swap );
		}
		return true;
	}

	/**
	 * Whether the untouched previous tree is back in place as the live plugin:
	 * the aside path is gone and the live header reports the running version.
	 *
	 * @param string $live  Live plugin directory.
	 * @param string $aside Path the previous tree was kept at.
	 * @return bool
	 */
	private static function previous_tree_is_live( $live, $aside ) {
		clearstatcache();
		$running = defined( 'MOBO_CORE_VERSION' ) ? self::clean_version( MOBO_CORE_VERSION ) : '';
		return '' !== $running
			&& ! file_exists( $aside )
			&& is_file( $live . '/mobo-core.php' )
			&& $running === self::read_header_version( $live . '/mobo-core.php' );
	}

	/**
	 * Delete the staged .mobo-core-incoming-* copy recorded in $swap (never any
	 * other path, never the live tree).
	 *
	 * @param array $swap Swap state.
	 * @return void
	 */
	private static function discard_swap_incoming( $swap ) {
		$incoming = is_array( $swap ) && ! empty( $swap['incoming'] ) ? (string) $swap['incoming'] : '';
		if ( '' === $incoming || ! self::is_sibling_name( basename( $incoming ), 'incoming' )
			|| untrailingslashit( $incoming ) === untrailingslashit( MOBO_CORE_PLUGIN_DIR ) || ! file_exists( $incoming ) ) {
			return;
		}
		try {
			self::delete_tree( $incoming );
		} catch ( Throwable $e ) {
			unset( $e ); // cleanup_stale_siblings() removes it after an hour.
		}
	}

	/**
	 * @param string $name    Directory name.
	 * @param string $purpose incoming|previous|restore|probe|new.
	 * @return bool
	 */
	public static function is_sibling_name( $name, $purpose ) {
		return 1 === preg_match( '/^\.mobo-core-' . preg_quote( (string) $purpose, '/' ) . '-[0-9]{14}-[a-f0-9]{8}$/', (string) $name );
	}

	/**
	 * Remove .mobo-core-incoming-* copies older than one hour that a killed run
	 * left next to the live plugin. Never touches the live tree or any
	 * .mobo-core-previous-* copy, and does nothing while the live tree is missing
	 * or another request holds the upgrade lock / barrier.
	 *
	 * @param bool     $own_upgrade_lock The caller holds remote_plugin_upgrade.
	 * @param int|null $now              Now.
	 * @return int Directories removed.
	 */
	public static function cleanup_stale_siblings( $own_upgrade_lock = false, $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$live = untrailingslashit( MOBO_CORE_PLUGIN_DIR );
		if ( ! is_file( $live . '/mobo-core.php' ) || ! function_exists( 'glob' ) ) {
			return 0;
		}
		if ( ! $own_upgrade_lock ) {
			if ( class_exists( 'Mobo_Core_Upgrade_Coordinator' ) && Mobo_Core_Upgrade_Coordinator::is_active() ) {
				return 0;
			}
			if ( class_exists( 'Mobo_Core_Lock' ) ) {
				$upgrade = Mobo_Core_Lock::get_status( 'remote_plugin_upgrade' );
				if ( ! empty( $upgrade['active'] ) ) {
					return 0;
				}
			}
		}
		$removed = 0;
		$found   = glob( dirname( $live ) . '/.mobo-core-incoming-*', GLOB_ONLYDIR );
		foreach ( is_array( $found ) ? $found : array() as $dir ) {
			$dir = untrailingslashit( str_replace( '\\', '/', $dir ) );
			if ( $dir === $live || ! self::is_sibling_name( basename( $dir ), 'incoming' ) ) {
				continue;
			}
			$mtime = @filemtime( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $mtime || ( $now - (int) $mtime ) < HOUR_IN_SECONDS ) {
				continue;
			}
			self::delete_tree( $dir );
			clearstatcache();
			if ( ! file_exists( $dir ) ) {
				$removed++;
			}
		}
		return $removed;
	}

	/**
	 * After a verified install: remove the previous tree kept aside.
	 *
	 * @param array $swap live/aside paths.
	 * @return void
	 */
	private static function discard_swap_aside( $swap ) {
		$aside = is_array( $swap ) && ! empty( $swap['aside'] ) ? (string) $swap['aside'] : '';
		if ( '' !== $aside && is_dir( $aside ) && 0 === strpos( basename( $aside ), '.mobo-core-previous-' ) ) {
			try {
				self::delete_tree( $aside );
			} catch ( Throwable $e ) {
				unset( $e ); // A leftover hidden sibling is harmless; 10.34.78 removes stale ones.
			}
		}
	}

	/**
	 * Load the classes the rest of this request needs before the live tree is
	 * swapped, so it keeps running consistent (old) code.
	 *
	 * @return void
	 */
	private static function preload_runtime_classes() {
		foreach ( array( 'Mobo_Core_Upgrade_Coordinator', 'Mobo_Core_Lock', 'Mobo_Core_Settings', 'Mobo_Core_Self_Runner', 'Mobo_Core_Logger' ) as $class ) {
			class_exists( $class );
		}
	}

	/**
	 * Drop stale bytecode of a swapped tree.
	 *
	 * @param string $root Root.
	 * @return void
	 */
	private static function invalidate_opcache_tree( $root ) {
		if ( ! function_exists( 'opcache_invalidate' ) ) {
			return;
		}
		try {
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( $file->isFile() && 'php' === strtolower( pathinfo( $file->getFilename(), PATHINFO_EXTENSION ) ) ) {
					@opcache_invalidate( $file->getPathname(), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
		} catch ( Exception $e ) {
			unset( $e );
		}
	}

	/**
	 * Size of a directory tree in bytes (never throws).
	 *
	 * @param string $root Root.
	 * @return int
	 */
	private static function tree_bytes( $root ) {
		$bytes = 0;
		try {
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$bytes += (int) $file->getSize();
				}
			}
		} catch ( Exception $e ) {
			unset( $e );
		}
		return $bytes;
	}

	/**
	 * rename() with a test-only fault seam (inert unless MOBO_CORE_TEST_FAULTS).
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return bool
	 */
	private static function fs_rename( $from, $to ) {
		if ( defined( 'MOBO_CORE_TEST_FAULTS' ) && MOBO_CORE_TEST_FAULTS
			&& isset( $GLOBALS['mobo_core_test_rename'] ) && is_callable( $GLOBALS['mobo_core_test_rename'] )
			&& false === call_user_func( $GLOBALS['mobo_core_test_rename'], (string) $from, (string) $to ) ) {
			return false;
		}
		return @rename( $from, $to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
	}

	/**
	 * Test-only fault injection (inert unless MOBO_CORE_TEST_FAULTS is defined).
	 *
	 * @param string $point Fault point.
	 * @return void
	 */
	private static function fault( $point ) {
		if ( defined( 'MOBO_CORE_TEST_FAULTS' ) && MOBO_CORE_TEST_FAULTS
			&& isset( $GLOBALS['mobo_core_test_fault'] ) && is_callable( $GLOBALS['mobo_core_test_fault'] ) ) {
			call_user_func( $GLOBALS['mobo_core_test_fault'], (string) $point );
		}
	}

	private static function create_backup() {
		$source = untrailingslashit( MOBO_CORE_PLUGIN_DIR );
		$backup_root = self::backup_root();
		$backup = self::backup_plugin_dir();

		self::delete_tree( $backup_root );
		if ( ! wp_mkdir_p( $backup_root ) ) {
			return new WP_Error( 'mobo_core_upgrade_backup_dir', 'Could not create plugin backup directory.' );
		}
		if ( ! self::copy_tree( $source, $backup ) ) {
			self::delete_tree( $backup_root );
			return new WP_Error( 'mobo_core_upgrade_backup_failed', 'Could not create a complete local plugin backup.' );
		}

		return true;
	}

	/**
	 * Fallback rollback from the copy-based backup. 10.33.68: the backup is
	 * copied next to the live tree first and swapped in by rename, so the live
	 * tree is never deleted before a complete replacement exists.
	 *
	 * @return true|WP_Error
	 */
	private static function restore_backup() {
		$backup = self::backup_plugin_dir();
		$destination = untrailingslashit( MOBO_CORE_PLUGIN_DIR );
		if ( ! is_dir( $backup ) ) {
			return new WP_Error( 'mobo_core_upgrade_backup_missing', 'Local rollback backup is missing.' );
		}

		$incoming = self::sibling_dir( 'restore' );
		if ( ! self::copy_tree( $backup, $incoming ) || '' === self::read_header_version( $incoming . '/mobo-core.php' ) ) {
			self::delete_tree( $incoming );
			return new WP_Error( 'mobo_core_upgrade_restore_failed', 'Could not restore the previous plugin files.' );
		}
		$aside    = self::sibling_dir( 'new' );
		$had_live = file_exists( $destination );
		if ( $had_live && ! self::fs_rename( $destination, $aside ) ) {
			self::delete_tree( $incoming );
			return new WP_Error( 'mobo_core_upgrade_restore_failed', 'Could not move the failed plugin directory aside for restore.' );
		}
		if ( ! self::fs_rename( $incoming, $destination ) ) {
			if ( $had_live ) {
				self::fs_rename( $aside, $destination );
			}
			self::delete_tree( $incoming );
			return new WP_Error( 'mobo_core_upgrade_restore_failed', 'Could not move the restored plugin directory into place.' );
		}
		self::invalidate_opcache_tree( $destination );
		if ( $had_live ) {
			self::delete_tree( $aside );
		}
		return true;
	}

	private static function copy_tree( $source, $destination ) {
		if ( is_link( $source ) ) {
			return false;
		}
		if ( is_file( $source ) ) {
			$parent = dirname( $destination );
			if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
				return false;
			}
			return copy( $source, $destination );
		}
		if ( ! is_dir( $source ) ) {
			return false;
		}
		if ( ! is_dir( $destination ) && ! wp_mkdir_p( $destination ) ) {
			return false;
		}
		$items = scandir( $source );
		if ( false === $items ) {
			return false;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			if ( ! self::copy_tree( $source . DIRECTORY_SEPARATOR . $item, $destination . DIRECTORY_SEPARATOR . $item ) ) {
				return false;
			}
		}
		return true;
	}

	private static function delete_tree( $path ) {
		if ( '' === $path || '/' === $path || ! file_exists( $path ) ) {
			return;
		}

		$filesystem = self::initialize_direct_filesystem();
		if ( is_wp_error( $filesystem ) ) {
			return;
		}

		global $wp_filesystem;
		if ( is_object( $wp_filesystem ) ) {
			$wp_filesystem->delete( $path, true );
		}
	}

	private static function verify_portal_signature( $deployment_id, $expected_current, $target_version, $target_build_fingerprint, $package_url, $package_sha256, $download_token, $issued_at, $provided_signature, $signature_version = 1 ) {
		if ( $issued_at <= 0 || abs( time() - $issued_at ) > 300 || ! preg_match( '/^[a-f0-9]{64}$/', $provided_signature ) ) {
			return false;
		}
		if ( 1 !== $signature_version && 2 !== $signature_version ) {
			return false;
		}
		if ( 2 === $signature_version && ! preg_match( '/^[a-f0-9]{64}$/', $target_build_fingerprint ) ) {
			return false;
		}

		$security_code = Mobo_Core_Settings::normalize_security_code( get_option( 'mobo_core_security_code', '' ) );
		if ( '' === $security_code ) {
			return false;
		}

		$parts = array(
			$deployment_id,
			$expected_current,
			$target_version,
		);
		if ( 2 === $signature_version ) {
			$parts[] = $target_build_fingerprint;
		}
		$parts[] = $package_url;
		$parts[] = $package_sha256;
		$parts[] = $download_token;
		$parts[] = (string) $issued_at;
		$canonical = implode( "\n", $parts );
		$expected_signature = hash_hmac( 'sha256', $canonical, $security_code );
		return hash_equals( $expected_signature, $provided_signature );
	}

	/**
	 * Stable installed-build identity derived only from the manifest file map.
	 * generatedAt and ZIP bytes are deliberately excluded.
	 *
	 * @return string Lowercase SHA-256 hex, or empty when unavailable.
	 */
	public static function get_build_fingerprint() {
		$manifest_file = untrailingslashit( MOBO_CORE_PLUGIN_DIR ) . '/mobo-core-manifest.json';
		$raw = @file_get_contents( $manifest_file );
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return '';
		}
		$manifest = json_decode( $raw, true );
		if ( ! is_array( $manifest ) || empty( $manifest['files'] ) || ! is_array( $manifest['files'] ) ) {
			return '';
		}
		return self::build_fingerprint_from_files( $manifest['files'] );
	}

	/**
	 * @param array $files Manifest files map.
	 * @return string
	 */
	private static function build_fingerprint_from_files( $files ) {
		if ( ! is_array( $files ) || empty( $files ) ) {
			return '';
		}
		$normalized = array();
		foreach ( $files as $relative => $hash ) {
			$relative = str_replace( '\\', '/', trim( (string) $relative ) );
			$hash = strtolower( trim( (string) $hash ) );
			if ( '' === $relative || 0 === strpos( $relative, '/' ) || false !== strpos( $relative, '../' ) || ! preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
				return '';
			}
			$normalized[ $relative ] = $hash;
		}
		ksort( $normalized, SORT_STRING );
		$canonical = '';
		foreach ( $normalized as $relative => $hash ) {
			$canonical .= $relative . '=' . $hash . "\n";
		}
		return hash( 'sha256', $canonical );
	}

	private static function is_trusted_package_url( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || empty( $parts['path'] ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		if ( 'http' !== strtolower( (string) $parts['scheme'] ) && ! ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
			return false;
		}
		if ( false === strpos( (string) $parts['path'], '/api/plugin-packages/' ) ) {
			return false;
		}

		$configured_hosts = get_option( 'mobo_core_remote_update_allowed_hosts', '' );
		$allowed = is_string( $configured_hosts ) ? preg_split( '/[\s,;]+/', $configured_hosts ) : array();
		$allowed = apply_filters( 'mobo_core_remote_update_allowed_hosts', is_array( $allowed ) ? $allowed : array() );
		$allowed = array_values( array_unique( array_filter( array_map( 'strtolower', is_array( $allowed ) ? $allowed : array() ) ) ) );

		if ( empty( $allowed ) ) {
			$api_base = apply_filters( 'mobo_core_api_base_url', '' );
			if ( ! is_string( $api_base ) || '' === trim( $api_base ) ) {
				$api_base = (string) Mobo_Core_Settings::get( 'mobo_core_api_base_url', '' );
			}

			/* License/package credentials are sent to this URL. With no explicit
			 * administrator allowlist, require the exact Portal origin, including
			 * scheme and effective port—not merely the same hostname. */
			return '' !== trim( $api_base ) && self::same_url_origin( $api_base, $url );
		}

		return in_array( strtolower( (string) $parts['host'] ), $allowed, true );
	}

	private static function read_disk_plugin_version() {
		return self::read_header_version( untrailingslashit( MOBO_CORE_PLUGIN_DIR ) . '/mobo-core.php' );
	}

	private static function read_header_version( $file ) {
		$contents = @file_get_contents( $file, false, null, 0, 8192 );
		if ( ! is_string( $contents ) ) {
			return '';
		}
		if ( preg_match( '/^[ \t\/*#@]*Version:\s*([^\r\n]+)/mi', $contents, $matches ) ) {
			return self::clean_version( trim( $matches[1] ) );
		}
		return '';
	}

	private static function clean_version( $value ) {
		$value = trim( (string) $value );
		return preg_match( '/^[0-9]+(?:\.[0-9]+){1,3}$/', $value ) ? $value : '';
	}

	private static function clean_identifier( $value ) {
		$value = sanitize_text_field( (string) $value );
		return ( '' !== $value && strlen( $value ) <= 128 && preg_match( '/^[A-Za-z0-9._:-]+$/', $value ) ) ? $value : '';
	}

	private static function write_status( $status ) {
		update_option( self::STATUS_OPTION, is_array( $status ) ? $status : array(), false );
	}

	private static function update_status_stage( $stage ) {
		$status = get_option( self::STATUS_OPTION, array() );
		if ( ! is_array( $status ) ) {
			$status = array();
		}
		$status['status'] = sanitize_key( $stage );
		self::write_status( $status );
	}

	private static function current_status_value( $key ) {
		$status = get_option( self::STATUS_OPTION, array() );
		return is_array( $status ) && isset( $status[ $key ] ) ? sanitize_text_field( (string) $status[ $key ] ) : '';
	}

	private static function append_history( $item ) {
		$history = get_option( self::HISTORY_OPTION, array() );
		if ( ! is_array( $history ) ) {
			$history = array();
		}
		array_unshift( $history, $item );
		$history = array_slice( $history, 0, 20 );
		update_option( self::HISTORY_OPTION, $history, false );
	}

	private static function backup_root() {
		return trailingslashit( MOBO_CORE_DATA_DIR ) . 'upgrade-backups/latest';
	}

	private static function backup_plugin_dir() {
		return trailingslashit( self::backup_root() ) . 'mobo-core';
	}
}
