<?php
/**
 * Coordinates a safe in-place Mobo Core plugin upgrade.
 *
 * The upgrade barrier prevents new queue/sync workers from starting while an
 * upgrade is draining active work. Existing workers are not force-unlocked;
 * they stop at their next safe boundary and release their own leases.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mobo_Core_Upgrade_Coordinator {

	const BARRIER_LOCK = 'plugin_upgrade_barrier';
	const STATE_OPTION = 'mobo_core_upgrade_barrier_state';
	const AUDIT_OPTION = 'mobo_core_last_upgrade_barrier_audit';
	/** Persistent fail-closed marker when filesystem rollback cannot be verified. */
	const RECOVERY_HOLD_OPTION = 'mobo_core_upgrade_manual_recovery_hold';
	const DEFAULT_TTL_SECONDS = 900;
	const MAX_BARRIER_TTL_SECONDS = 7200; // Long database DDL may need a wider protected boundary.
	const DEFAULT_DRAIN_TIMEOUT_SECONDS = 120;
	const DEFAULT_RETRY_AFTER_SECONDS = 60;
	/** fix-checkout-1122: administrator release of an unverified-rollback hold. */
	const RELEASE_ACTION        = 'mobo_core_release_recovery_hold';
	const RELEASE_AUDIT_OPTION  = 'mobo_core_upgrade_recovery_hold_release_audit';

	/**
	 * Locks required by the updater itself and therefore exempt from the barrier.
	 *
	 * @param string $name Lock name.
	 * @return bool
	 */
	public static function is_exempt_lock( $name ) {
		$name = sanitize_key( (string) $name );

		return in_array(
			$name,
			array(
				'remote_plugin_upgrade',
				'database_unicode_migration_step',
				self::BARRIER_LOCK,
			),
			true
		);
	}

	/**
	 * Whether acquisition of a runtime lock must be rejected during upgrade.
	 *
	 * @param string $name Lock name.
	 * @return bool
	 */
	public static function should_block_lock( $name ) {
		$name = sanitize_key( (string) $name );

		if ( false !== get_option( self::RECOVERY_HOLD_OPTION, false )
			&& ! in_array( $name, array( 'remote_plugin_upgrade', self::BARRIER_LOCK ), true ) ) {
			return true;
		}
		if ( '' === $name || self::is_exempt_lock( $name ) ) {
			return false;
		}

		/* A failed filesystem rollback is not made safe merely by expiry of the
		 * temporary upgrade lease. Allow only the existing updater/barrier recovery
		 * locks; ordinary worker mutation remains blocked until verified recovery. */
		return self::is_active();
	}

	/**
	 * Activate the global upgrade barrier.
	 *
	 * @param string $deployment_id Deployment identifier.
	 * @param int    $ttl_seconds Barrier lease TTL.
	 * @return string|false Barrier token or false.
	 */
	public static function activate( $deployment_id, $ttl_seconds = self::DEFAULT_TTL_SECONDS ) {
		$deployment_id = sanitize_text_field( (string) $deployment_id );
		$ttl_seconds    = max( 120, min( self::MAX_BARRIER_TTL_SECONDS, absint( $ttl_seconds ) ) );
		$token          = Mobo_Core_Lock::acquire( self::BARRIER_LOCK, $ttl_seconds );

		if ( false === $token ) {
			return false;
		}

		$now = time();
		self::write_state(
			array(
				'active'           => true,
				'barrierTokenHash' => hash( 'sha256', (string) $token ),
				'status'           => 'draining',
				'deploymentId'     => $deployment_id,
				'activatedAt'      => $now,
				'lastRenewedAt'    => $now,
				'expiresAt'        => $now + $ttl_seconds,
				'drainStartedAt'   => $now,
				'drainCompletedAt' => 0,
				'blockingLocks'    => array(),
				'retryAfter'       => self::DEFAULT_RETRY_AFTER_SECONDS,
			)
		);

		/* A non-blocking self-runner request can own worker_dispatcher before its
		 * HTTP request actually reaches WordPress. That handoff is not live work.
		 * Cancel only the exact unchanged pre-claim lease; a concurrent claim/renew
		 * changes the lease snapshot and therefore cannot be deleted here. */
		if ( class_exists( 'Mobo_Core_Self_Runner' ) && method_exists( 'Mobo_Core_Self_Runner', 'cancel_pending_handoff_for_upgrade' ) ) {
			$handoff = Mobo_Core_Self_Runner::cancel_pending_handoff_for_upgrade( $now );
			$state = self::read_state();
			$state['dispatchHandoffDrain'] = is_array( $handoff ) ? $handoff : array();
			self::write_state( $state );
		}

		return $token;
	}

	/**
	 * Renew the global barrier while download/install work is still active.
	 *
	 * @param string $token Barrier token.
	 * @param int    $ttl_seconds Lease TTL.
	 * @return bool
	 */
	public static function renew( $token, $ttl_seconds = self::DEFAULT_TTL_SECONDS ) {
		$ttl_seconds = max( 120, min( self::MAX_BARRIER_TTL_SECONDS, absint( $ttl_seconds ) ) );
		$renewed     = Mobo_Core_Lock::renew( self::BARRIER_LOCK, $token, $ttl_seconds );

		if ( ! $renewed ) {
			return false;
		}

		$state                  = self::read_state();
		$state['active']        = true;
		$state['lastRenewedAt'] = time();
		$state['expiresAt']     = time() + $ttl_seconds;
		self::write_state( $state );

		return true;
	}

	/**
	 * Move the barrier lifecycle to a named stage while preserving ownership.
	 *
	 * @param string $token Barrier token.
	 * @param string $stage Lifecycle stage.
	 * @param array  $details Optional bounded diagnostics.
	 * @return bool
	 */
	public static function mark_stage( $token, $stage, $details = array() ) {
		$stage = sanitize_key( (string) $stage );
		if ( '' === $stage || ! self::renew( $token, self::DEFAULT_TTL_SECONDS ) ) {
			return false;
		}

		$state           = self::read_state();
		$state['active'] = true;
		$state['status'] = $stage;
		$now             = time();

		if ( 'drained' === $stage && empty( $state['drainCompletedAt'] ) ) {
			$state['drainCompletedAt'] = $now;
		} elseif ( 'backing-up' === $stage && empty( $state['backupStartedAt'] ) ) {
			$state['backupStartedAt'] = $now;
		} elseif ( 'installing' === $stage && empty( $state['installStartedAt'] ) ) {
			$state['installStartedAt'] = $now;
		} elseif ( 'verifying' === $stage && empty( $state['verifyStartedAt'] ) ) {
			$state['verifyStartedAt'] = $now;
		}

		if ( isset( $details['lastError'] ) ) {
			$state['lastError'] = sanitize_text_field( (string) $details['lastError'] );
		}
		self::write_state( $state );

		return true;
	}

	/**
	 * Release the barrier and allow queues to resume from their stored cursors.
	 *
	 * @param string $token Barrier token.
	 * @return bool
	 */
	public static function release( $token, $result = 'released', $details = array() ) {
		$state = self::read_state();
		$released = Mobo_Core_Lock::release( self::BARRIER_LOCK, $token );

		if ( $released ) {
			$released_at = time();
			$lock = class_exists( 'Mobo_Core_Lock' ) ? Mobo_Core_Lock::get_status( self::BARRIER_LOCK ) : array();
			$audit = array(
				'deploymentId'     => isset( $state['deploymentId'] ) ? sanitize_text_field( (string) $state['deploymentId'] ) : '',
				'result'           => sanitize_key( (string) $result ),
				'activatedAt'      => isset( $state['activatedAt'] ) ? absint( $state['activatedAt'] ) : 0,
				'drainStartedAt'   => isset( $state['drainStartedAt'] ) ? absint( $state['drainStartedAt'] ) : 0,
				'drainCompletedAt' => isset( $state['drainCompletedAt'] ) ? absint( $state['drainCompletedAt'] ) : 0,
				'backupStartedAt'  => isset( $state['backupStartedAt'] ) ? absint( $state['backupStartedAt'] ) : 0,
				'installStartedAt' => isset( $state['installStartedAt'] ) ? absint( $state['installStartedAt'] ) : 0,
				'verifyStartedAt'  => isset( $state['verifyStartedAt'] ) ? absint( $state['verifyStartedAt'] ) : 0,
				'releasedAt'       => $released_at,
				'lastStage'        => isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : '',
				'blockingLocks'    => isset( $state['blockingLocks'] ) && is_array( $state['blockingLocks'] ) ? $state['blockingLocks'] : array(),
				'lock'             => is_array( $lock ) ? $lock : array(),
				'lastError'        => isset( $details['lastError'] ) ? sanitize_text_field( (string) $details['lastError'] ) : '',
			);
			update_option( self::AUDIT_OPTION, $audit, false );
			/* Another updater may acquire the barrier immediately after this owner
			 * releases its lease. Do not blindly delete the new owner's diagnostics.
			 * The random token hash distinguishes same-second retry deployments. */
			if ( isset( $state['barrierTokenHash'] ) && hash_equals( (string) $state['barrierTokenHash'], hash( 'sha256', (string) $token ) ) ) {
				self::delete_state_if_unchanged( $state );
			}
		}

		return $released;
	}

	/**
	 * Whether the barrier currently owns a live lease.
	 *
	 * @return bool
	 */
	public static function is_active() {
		$active = class_exists( 'Mobo_Core_Lock' ) && Mobo_Core_Lock::is_locked( self::BARRIER_LOCK );
		/* Do not delete stale diagnostics here. A concurrent new owner may acquire
		 * and write its state between our lock inspection and delete_option(). */

		return $active;
	}

	/**
	 * Wait until all non-upgrade runtime leases have drained.
	 *
	 * Stale leases are naturally removed by Mobo_Core_Lock::get_active_locks().
	 * Live leases are never force released.
	 *
	 * @param string $barrier_token Barrier token.
	 * @param int    $timeout_seconds Maximum wait.
	 * @param int    $ttl_seconds Barrier TTL.
	 * @return true|WP_Error
	 */
	public static function wait_for_quiescence( $barrier_token, $timeout_seconds = self::DEFAULT_DRAIN_TIMEOUT_SECONDS, $ttl_seconds = self::DEFAULT_TTL_SECONDS ) {
		$timeout_seconds = max( 10, min( 300, absint( $timeout_seconds ) ) );
		$deadline        = microtime( true ) + $timeout_seconds;
		$last_locks      = array();

		$state = self::read_state();
		$state['drainTimeoutSeconds'] = $timeout_seconds;
		self::write_state( $state );

		do {
			if ( ! self::renew( $barrier_token, $ttl_seconds ) ) {
				return new WP_Error(
					'mobo_core_upgrade_barrier_lost',
					'Upgrade barrier ownership was lost before the site became idle.',
					array(
						'status'     => 409,
						'retryAfter' => self::DEFAULT_RETRY_AFTER_SECONDS,
					)
				);
			}

			$last_locks = self::get_blocking_locks();
			$state      = self::read_state();
			$state['status']        = empty( $last_locks ) ? 'drained' : 'draining';
			$state['blockingLocks'] = $last_locks;
			if ( empty( $last_locks ) ) {
				$state['drainCompletedAt'] = time();
			}
			self::write_state( $state );

			if ( empty( $last_locks ) ) {
				return true;
			}

			Mobo_Core_Environment::sleep_us( 250000 );
		} while ( microtime( true ) < $deadline );

		return new WP_Error(
			'mobo_core_upgrade_site_busy',
			'Site workers did not reach an idle boundary before the upgrade drain timeout.',
			array(
				'status'        => 423,
				'retryAfter'    => self::DEFAULT_RETRY_AFTER_SECONDS,
				'activeLocks'   => $last_locks,
				'barrierStatus' => self::get_status(),
			)
		);
	}

	/**
	 * Return active non-upgrade lock names and bounded diagnostics.
	 *
	 * @return array
	 */
	public static function get_blocking_locks() {
		$active = class_exists( 'Mobo_Core_Lock' ) ? Mobo_Core_Lock::get_active_locks() : array();
		$result = array();

		foreach ( $active as $name => $status ) {
			$name = sanitize_key( (string) $name );
			if ( '' === $name || self::is_exempt_lock( $name ) ) {
				continue;
			}

			$result[ $name ] = array(
				'acquiredAt'       => isset( $status['acquiredAt'] ) ? absint( $status['acquiredAt'] ) : 0,
				'lastHeartbeatAt'  => isset( $status['lastHeartbeatAt'] ) ? absint( $status['lastHeartbeatAt'] ) : 0,
				'expiresAt'        => isset( $status['expiresAt'] ) ? absint( $status['expiresAt'] ) : 0,
				'remainingSeconds' => isset( $status['remainingSeconds'] ) ? absint( $status['remainingSeconds'] ) : 0,
			);
		}

		ksort( $result );
		return $result;
	}

	/**
	 * Compact barrier status for REST/health responses.
	 *
	 * @return array
	 */
	public static function get_status() {
		$active = self::is_active();
		$state  = self::read_state();
		$lock   = class_exists( 'Mobo_Core_Lock' ) ? Mobo_Core_Lock::get_status( self::BARRIER_LOCK ) : array();
		$recovery_hold = false !== get_option( self::RECOVERY_HOLD_OPTION, false );

		$audit = get_option( self::AUDIT_OPTION, array() );
		if ( ! is_array( $audit ) ) {
			$audit = array();
		}
		/* Historic releases stored raw exception strings in lastAudit. Retain
		 * the local record but do not relay unreviewed text to REST/Health. */
		if ( ! empty( $audit['lastError'] ) ) {
			$audit['lastError'] = 'Upgrade attempt failed; original diagnostics withheld.';
		}

		$hold_value   = $recovery_hold ? get_option( self::RECOVERY_HOLD_OPTION, array() ) : array();
		$release_audit = get_option( self::RELEASE_AUDIT_OPTION, array() );
		return array(
			'active'           => $active,
			'manualRecoveryHold' => $recovery_hold,
			/* fix-checkout-1122: while held, no queue/sync/Source order runs. */
			'manualRecoveryHoldSince' => is_array( $hold_value ) && isset( $hold_value['failedAt'] ) ? absint( $hold_value['failedAt'] ) : 0,
			'sourceOrdersBlocked' => $recovery_hold,
			'lastHoldReleasedAt' => is_array( $release_audit ) && isset( $release_audit['releasedAt'] ) ? absint( $release_audit['releasedAt'] ) : 0,
			'status'           => $active ? ( isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : 'active' ) : ( $recovery_hold ? 'manual-recovery-required' : 'inactive' ),
			'deploymentId'     => isset( $state['deploymentId'] ) ? sanitize_text_field( (string) $state['deploymentId'] ) : '',
			'activatedAt'      => isset( $state['activatedAt'] ) ? absint( $state['activatedAt'] ) : 0,
			'lastRenewedAt'    => isset( $state['lastRenewedAt'] ) ? absint( $state['lastRenewedAt'] ) : 0,
			'drainStartedAt'   => isset( $state['drainStartedAt'] ) ? absint( $state['drainStartedAt'] ) : 0,
			'drainCompletedAt' => isset( $state['drainCompletedAt'] ) ? absint( $state['drainCompletedAt'] ) : 0,
			'backupStartedAt'  => isset( $state['backupStartedAt'] ) ? absint( $state['backupStartedAt'] ) : 0,
			'installStartedAt' => isset( $state['installStartedAt'] ) ? absint( $state['installStartedAt'] ) : 0,
			'verifyStartedAt'  => isset( $state['verifyStartedAt'] ) ? absint( $state['verifyStartedAt'] ) : 0,
			'retryAfter'       => isset( $state['retryAfter'] ) ? absint( $state['retryAfter'] ) : self::DEFAULT_RETRY_AFTER_SECONDS,
			'drainTimeoutSeconds' => isset( $state['drainTimeoutSeconds'] ) ? absint( $state['drainTimeoutSeconds'] ) : 0,
			'dispatchHandoffDrain' => isset( $state['dispatchHandoffDrain'] ) && is_array( $state['dispatchHandoffDrain'] ) ? $state['dispatchHandoffDrain'] : array(),
			'blockingLocks'    => $active ? self::get_blocking_locks() : array(),
			'lock'             => is_array( $lock ) ? $lock : array(),
			'lastAudit'        => $audit,
		);
	}

	/**
	 * Release the unverified-rollback hold on an administrator's explicit
	 * decision. Audited; never touches an active upgrade barrier.
	 *
	 * @param int $user_id Administrator.
	 * @return true|WP_Error
	 */
	public static function release_recovery_hold( $user_id ) {
		$hold = get_option( self::RECOVERY_HOLD_OPTION, false );
		if ( false === $hold ) {
			return new WP_Error( 'mobo_core_recovery_hold_absent', 'No recovery hold is active.' );
		}
		if ( self::is_active() ) {
			return new WP_Error( 'mobo_core_recovery_hold_upgrade_active', 'An upgrade is running; the hold cannot be released now.' );
		}
		delete_option( self::RECOVERY_HOLD_OPTION );
		wp_cache_delete( self::RECOVERY_HOLD_OPTION, 'options' );
		if ( false !== get_option( self::RECOVERY_HOLD_OPTION, false ) ) {
			return new WP_Error( 'mobo_core_recovery_hold_delete_failed', 'The recovery hold could not be removed.' );
		}
		$integrity = class_exists( 'Mobo_Core_Remote_Updater' ) && method_exists( 'Mobo_Core_Remote_Updater', 'get_build_integrity_status' )
			? Mobo_Core_Remote_Updater::get_build_integrity_status( true )
			: array();
		update_option(
			self::RELEASE_AUDIT_OPTION,
			array(
				'releasedAt'      => time(),
				'userId'          => absint( $user_id ),
				'hold'            => is_array( $hold ) ? array_intersect_key( $hold, array_flip( array( 'status', 'deploymentId', 'failedAt' ) ) ) : array(),
				'buildIntegrityOk' => ! empty( $integrity['ready'] ),
				'version'         => defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '',
			),
			false
		);
		if ( class_exists( 'Mobo_Core_Logger' ) ) {
			Mobo_Core_Logger::warning( 'Upgrade recovery hold released manually by user #' . absint( $user_id ) . '.' );
		}
		return true;
	}

	/** wp-admin hooks for the recovery-hold notice and its release action. */
	public static function register_admin_hooks() {
		add_action( 'admin_notices', array( __CLASS__, 'render_recovery_hold_notice' ) );
		add_action( 'admin_post_' . self::RELEASE_ACTION, array( __CLASS__, 'handle_release_recovery_hold' ) );
	}

	/** Persian warning + one-click release (manage_options only). */
	public static function render_recovery_hold_notice() {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		/* The hold means plugin files may be incomplete: never let the brand lookup break the notice. */
		$brand = 'منبع';
		try {
			if ( class_exists( 'Mobo_Core_Source_Brand' ) ) {
				$brand = Mobo_Core_Source_Brand::name();
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
		if ( isset( $_GET['mobo_recovery_hold_released'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			echo '<div class="notice notice-success"><p>توقف ایمنی به‌روزرسانی آزاد شد؛ صف‌ها و ثبت سفارش در ' . esc_html( $brand ) . ' از اجرای بعدی ادامه پیدا می‌کنند.</p></div>';
		}
		$hold = get_option( self::RECOVERY_HOLD_OPTION, false );
		if ( false === $hold ) {
			return;
		}
		$since     = is_array( $hold ) && ! empty( $hold['failedAt'] ) ? absint( $hold['failedAt'] ) : 0;
		$integrity = class_exists( 'Mobo_Core_Remote_Updater' ) && method_exists( 'Mobo_Core_Remote_Updater', 'get_build_integrity_status' )
			? Mobo_Core_Remote_Updater::get_build_integrity_status()
			: array();
		$ok        = ! empty( $integrity['ready'] );
		echo '<div class="notice notice-error"><p><strong>موبو: همگام‌سازی و ثبت سفارش در ' . esc_html( $brand ) . ' متوقف است.</strong></p>';
		echo '<p>به‌روزرسانی قبلی افزونه ناموفق بود و بازگردانی خودکار (Rollback) آن تأیید نشد' . ( $since > 0 ? ' (' . esc_html( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i', $since ) : gmdate( 'Y-m-d H:i', $since ) ) . ')' : '' ) . '. برای جلوگیری از کار با فایل‌های ناقص، افزونه همه صف‌ها و خرید خودکار از ' . esc_html( $brand ) . ' را متوقف کرده است؛ سفارش‌های پرداخت‌شده تا آزادسازی در ' . esc_html( $brand ) . ' ثبت نمی‌شوند.</p>';
		echo '<p>' . ( $ok
			? 'بررسی فعلی فایل‌ها: <strong>فایل‌های نصب‌شده با فهرست امضاشده این نسخه مطابقت دارد.</strong>'
			: 'بررسی فعلی فایل‌ها: <strong style="color:#b32d2e">سالم بودن فایل‌های نصب‌شده تأیید نشد.</strong> بهتر است ابتدا افزونه را دستی دوباره نصب کنید یا با پشتیبانی موبو تماس بگیرید.' ) . '</p>';
		echo '<p><strong>هشدار:</strong> فقط وقتی آزاد کنید که مطمئن هستید فایل‌های افزونه سالم و کامل است (مثلاً افزونه را دستی دوباره نصب کرده‌اید یا پشتیبانی موبو تأیید کرده است). آزادسازی با فایل‌های ناقص می‌تواند باعث خطا در همگام‌سازی یا ثبت سفارش شود. این اقدام ثبت و گزارش می‌شود.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::RELEASE_ACTION ) . '">';
		wp_nonce_field( self::RELEASE_ACTION );
		echo '<p><label><input type="checkbox" name="mobo_confirm_release" value="1" required> متوجه هستم و می‌خواهم توقف را آزاد کنم.</label> ';
		echo '<button type="submit" class="button button-primary">آزادسازی توقف و ادامه کار</button></p></form></div>';
	}

	/** admin-post handler for the release button. */
	public static function handle_release_recovery_hold() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'دسترسی کافی ندارید.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::RELEASE_ACTION );
		if ( empty( $_POST['mobo_confirm_release'] ) ) {
			wp_die( 'برای آزادسازی باید گزینه تأیید را انتخاب کنید.', '', array( 'response' => 400, 'back_link' => true ) );
		}
		$result = self::release_recovery_hold( get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( 'آزادسازی انجام نشد: ' . $result->get_error_message() ), '', array( 'response' => 409, 'back_link' => true ) );
		}
		wp_safe_redirect( add_query_arg( 'mobo_recovery_hold_released', '1', wp_get_referer() ? wp_get_referer() : admin_url() ) );
		exit;
	}

	/**
	 * Standard response for work deferred by the upgrade barrier.
	 *
	 * @param string $context Worker context.
	 * @return array
	 */
	public static function paused_result( $context = 'worker' ) {
		return array(
			'success'           => true,
			'status'            => 'paused-for-upgrade',
			'context'           => sanitize_key( (string) $context ),
			'message'           => 'Work is temporarily paused while the plugin upgrade reaches a safe filesystem boundary.',
			'retryAfter'        => self::DEFAULT_RETRY_AFTER_SECONDS,
			'needsContinuation' => false,
			'upgradeBarrier'    => self::get_status(),
		);
	}

	/**
	 * @return array
	 */
	private static function read_state() {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * @param array $state State.
	 * @return void
	 */
	private static function write_state( $state ) {
		update_option( self::STATE_OPTION, is_array( $state ) ? $state : array(), false );
	}

	/** Compare-and-delete only this exact barrier-state snapshot. */
	private static function delete_state_if_unchanged( $expected ) {
		global $wpdb;
		if ( ! is_array( $expected ) || empty( $expected['barrierTokenHash'] ) ) { return false; }
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::STATE_OPTION ) );
		if ( ! is_string( $raw ) || ! hash_equals( (string) maybe_serialize( $expected ), $raw ) ) { return false; }
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = BINARY %s", self::STATE_OPTION, $raw ) );
		if ( 1 === $deleted ) {
			wp_cache_delete( self::STATE_OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			return true;
		}
		return false;
	}
}
