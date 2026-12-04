<?php
/**
 * Safe automation coordinator for the full-source image refresh workflow.
 *
 * It advances one bounded workflow batch per cron/self-runner slice. Read-only
 * scans, queue creation, replacement, WebP subsize verification/repair, retry/
 * backoff and quarantine decisions are autonomous. Two administrator controls
 * are authoritative:
 * - Stop/Pause (OPTION_PAUSED) halts the workflow; workers re-check it before
 *   every queue row, deleted attachment and deleted file family.
 * - Permanent deletion (preflight collision/orphan cleanup, inline old-image
 *   deletion, Stage 7 and Stage 9) runs only after an explicit approval that is
 *   bound to the current generation (OPTION_DELETE_APPROVED); otherwise those
 *   stages wait and keep every old attachment/file.
 * A Product Repair is only a prerequisite and is never started by this workflow.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mobo_Core_Image_Refresh_Automation {

	const OPTION_ENABLED                 = 'mobo_core_image_refresh_automation_enabled';
	const OPTION_DELETE_ORPHAN_APPROVED  = 'mobo_core_image_refresh_auto_delete_orphan_approved';
	const OPTION_STARTED_AT              = 'mobo_core_image_refresh_automation_started_at';
	const OPTION_COMPLETED_AT            = 'mobo_core_image_refresh_automation_completed_at';
	const OPTION_LAST_RESULT             = 'mobo_core_image_refresh_automation_last_result';
	const OPTION_LAST_RUN_AT             = 'mobo_core_image_refresh_automation_last_run_at';
	const OPTION_LAST_TICK_STARTED_AT    = 'mobo_core_image_refresh_automation_last_tick_started_at';
	const OPTION_LAST_TICK_FINISHED_AT   = 'mobo_core_image_refresh_automation_last_tick_finished_at';
	const OPTION_LAST_TICK_SOURCE        = 'mobo_core_image_refresh_automation_last_tick_source';
	const OPTION_SUBSIZE_RETRY_COUNT     = 'mobo_core_image_refresh_subsize_retry_count';
	const OPTION_SUBSIZE_RETRY_AT        = 'mobo_core_image_refresh_subsize_retry_at';
	const OPTION_SUBSIZE_QUARANTINED     = 'mobo_core_image_refresh_subsize_quarantined';
	const OPTION_REPAIR_RETRY_COUNT      = 'mobo_core_image_refresh_repair_retry_count';
	const OPTION_REPAIR_RETRY_AT         = 'mobo_core_image_refresh_repair_retry_at';
		const OPTION_PREFLIGHT_COMPLETED_AT  = 'mobo_core_image_refresh_preflight_cleanup_completed_at';
		const OPTION_GENERATION_ID           = 'mobo_core_image_refresh_generation_id';
		const OPTION_GENERATION_STARTED_AT   = 'mobo_core_image_refresh_generation_started_at';
		const OPTION_GENERATION_STATS        = 'mobo_core_image_refresh_generation_stats';
	/** Administrator Stop/Pause flag. While '1' no tick, queue row or delete runs. */
	const OPTION_PAUSED                  = 'mobo_core_image_refresh_automation_paused';
	const OPTION_PAUSED_AT               = 'mobo_core_image_refresh_automation_paused_at';
	/**
	 * Explicit administrator approval for permanent media deletion. The value is
	 * the generation id it was granted for, so an approval never carries over to
	 * a later cycle and a stale form cannot approve a different generation.
	 */
	const OPTION_DELETE_APPROVED         = 'mobo_core_image_refresh_automation_delete_approved';

	/**
	 * 10.34.85 one-time pause. Until 10.34.85 the workflow never left step 1
	 * (it read its scan state from the wrong store), so on a site that left it
	 * on, fixing that would silently start re-downloading and converting every
	 * catalogue image weeks after the owner enabled it. The first time this
	 * build sees an enabled workflow it pauses it (the normal Stop switch) and
	 * asks the owner. DONE is written once per Connection, so a workflow the
	 * owner starts or resumes afterwards is never paused again.
	 */
	const OPTION_103485_PAUSE_DONE       = 'mobo_core_image_refresh_103485_pause_done';
	/** Set when the one-time pause stopped a running workflow (drives the notice). */
	const OPTION_103485_PAUSED_AT        = 'mobo_core_image_refresh_103485_paused_at';
	const ACTION_103485_DISMISS          = 'mobo_core_dismiss_image_refresh_103485_notice';

	/**
	 * Read one Source-scoped automation flag from durable storage, bypassing the
	 * request-local settings cache, so a Stop pressed in another request is seen
	 * between two units of work of a long-running worker request.
	 *
	 * @param string $key Option key.
	 * @param mixed  $fallback Fallback.
	 * @return mixed
	 */
	private static function fresh_setting( $key, $fallback = '' ) {
		if ( class_exists( 'Mobo_Core_Connection_Settings' ) && method_exists( 'Mobo_Core_Connection_Settings', 'forget' ) ) {
			Mobo_Core_Connection_Settings::forget( $key );
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $key, 'options' );
		}
		return Mobo_Core_Settings::get( $key, $fallback );
	}

	/**
	 * Whether the administrator stopped/paused the workflow.
	 *
	 * @param bool $fresh Bypass request-local caches.
	 * @return bool
	 */
	public static function is_paused( $fresh = false ) {
		$value = $fresh ? self::fresh_setting( self::OPTION_PAUSED, '0' ) : Mobo_Core_Settings::get( self::OPTION_PAUSED, '0' );
		return '1' === (string) $value;
	}

	/**
	 * Cooperative stop check used by the workflow and its workers between every
	 * unit of work (queue row, deleted attachment, deleted file family).
	 *
	 * @return bool
	 */
	public static function stop_requested() {
		return self::is_paused( true );
	}

	/**
	 * Whether permanent deletion is allowed for the current generation: the
	 * administrator approved it explicitly for this generation and has not
	 * paused the workflow since. Every destructive path of the workflow checks
	 * this immediately before it deletes anything.
	 *
	 * @param bool $fresh Bypass request-local caches.
	 * @return bool
	 */
	public static function destructive_cleanup_allowed( $fresh = true ) {
		if ( self::is_paused( $fresh ) ) {
			return false;
		}
		$generation = sanitize_text_field( (string) ( $fresh ? self::fresh_setting( self::OPTION_GENERATION_ID, '' ) : Mobo_Core_Settings::get( self::OPTION_GENERATION_ID, '' ) ) );
		$approved   = sanitize_text_field( (string) ( $fresh ? self::fresh_setting( self::OPTION_DELETE_APPROVED, '' ) : Mobo_Core_Settings::get( self::OPTION_DELETE_APPROVED, '' ) ) );
		return '' !== $generation && '' !== $approved && hash_equals( $generation, $approved );
	}

	/** @var string Concrete environment preflight failure for the current request. */
	private $last_environment_error = '';

	/**
	 * Return current automation status for admin and health reporting.
	 *
	 * @return array
	 */
	public static function get_status() {
		$last = Mobo_Core_Settings::get( self::OPTION_LAST_RESULT, array() );
		$last = is_array( $last ) ? $last : array();

		$tick_started  = absint( Mobo_Core_Settings::get( self::OPTION_LAST_TICK_STARTED_AT, 0 ) );
		$tick_finished = absint( Mobo_Core_Settings::get( self::OPTION_LAST_TICK_FINISHED_AT, 0 ) );
		$lock_active   = class_exists( 'Mobo_Core_Lock' ) && Mobo_Core_Lock::is_locked( 'image_refresh_automation' );
		$tick_open     = $tick_started > 0 && $tick_started > $tick_finished;
		$tick_age      = $tick_open ? max( 0, time() - $tick_started ) : 0;
		$generation_stats = Mobo_Core_Settings::get( self::OPTION_GENERATION_STATS, array() );
		$generation_stats = is_array( $generation_stats ) ? $generation_stats : array();

		return array(
			'enabled'              => Mobo_Core_Settings::enabled( self::OPTION_ENABLED, '0' ),
			'paused'               => self::is_paused(),
			'pausedAt'             => absint( Mobo_Core_Settings::get( self::OPTION_PAUSED_AT, 0 ) ),
			'deleteApproved'       => self::destructive_cleanup_allowed( false ),
			'deleteOldApproved'    => Mobo_Core_Settings::enabled( 'mobo_core_image_refresh_delete_old', '0' ),
			'deleteOrphanApproved' => Mobo_Core_Settings::enabled( self::OPTION_DELETE_ORPHAN_APPROVED, '0' ),
			'startedAt'            => absint( Mobo_Core_Settings::get( self::OPTION_STARTED_AT, 0 ) ),
			'completedAt'          => absint( Mobo_Core_Settings::get( self::OPTION_COMPLETED_AT, 0 ) ),
			'lastRunAt'            => absint( Mobo_Core_Settings::get( self::OPTION_LAST_RUN_AT, 0 ) ),
			'lastTickStartedAt'    => $tick_started,
			'lastTickFinishedAt'   => $tick_finished,
			'lastTickDuration'     => $tick_started > 0 && $tick_finished >= $tick_started ? $tick_finished - $tick_started : 0,
			'lastTickSource'       => sanitize_key( (string) Mobo_Core_Settings::get( self::OPTION_LAST_TICK_SOURCE, '' ) ),
			'batchRunning'         => $lock_active && $tick_open && $tick_age <= 240,
			'batchPossiblyStuck'   => $tick_open && $tick_age > 240,
			'currentStep'          => absint( isset( $last['step'] ) ? $last['step'] : 0 ),
			'status'               => isset( $last['status'] ) ? sanitize_key( (string) $last['status'] ) : 'idle',
			'waitingApproval'      => isset( $last['waitingApproval'] ) ? sanitize_key( (string) $last['waitingApproval'] ) : '',
				'message'              => isset( $last['message'] ) ? sanitize_text_field( (string) $last['message'] ) : '',
				'generationId'         => sanitize_text_field( (string) Mobo_Core_Settings::get( self::OPTION_GENERATION_ID, '' ) ),
				'generationStats'      => $generation_stats,
				'lastResult'           => $last,
		);
	}

	/**
	 * Start or resume automation without resetting current safe progress.
	 *
	 * @return array
	 */
	public function start( $approve_delete = false ) {
		/* An owner's Start/Resume is the decision the 10.34.85 pause asked for:
		 * mark it done first so this workflow is never paused by it later. */
		self::mark_103485_decided();

		$previous = self::get_status();

		/*
		 * One click means one durable workflow generation. A double click, browser
		 * retry, stale cached form, or duplicate admin POST must not mutate retry
		 * counters/quarantine while the active generation is still running.
		 */
		if ( ! empty( $previous['enabled'] ) && 'completed' !== ( isset( $previous['status'] ) ? $previous['status'] : '' ) ) {
			return array(
				'success'           => true,
				'status'            => 'already-running',
				'step'              => absint( isset( $previous['currentStep'] ) ? $previous['currentStep'] : 0 ),
				'needsContinuation' => true,
				'progressed'        => false,
				'message'           => 'نوسازی تصاویر از قبل در حال اجرا است و همان چرخه بدون ایجاد اجرای موازی ادامه پیدا می کند.',
			);
		}

		/* Product Repair is an independent administrator decision. Reject the start
		 * before creating a generation, resetting cleanup state or retrying queue rows. */
		$repair = $this->ensure_product_repair_ready();
		if ( empty( $repair['ready'] ) ) {
			return $this->save_result(
				array(
					'success'               => false,
					'status'                => isset( $repair['status'] ) ? sanitize_key( (string) $repair['status'] ) : 'waiting-product-repair',
					'step'                  => 0,
					'needsContinuation'     => false,
					'progressed'            => false,
					'retriedLegacyFailures' => 0,
					'message'               => isset( $repair['message'] ) ? sanitize_text_field( (string) $repair['message'] ) : 'پیش‌نیاز Repair محصولات تکمیل نشده است.',
				)
			);
		}

		if ( 'completed' === ( isset( $previous['status'] ) ? $previous['status'] : '' ) ) {
			$this->reset_for_new_cycle();
		}

		$generation_id = sanitize_text_field( (string) Mobo_Core_Settings::get( self::OPTION_GENERATION_ID, '' ) );
		if ( '' === $generation_id ) {
			$generation_id = wp_generate_uuid4();
			Mobo_Core_Settings::update( self::OPTION_GENERATION_ID, $generation_id, false );
			Mobo_Core_Settings::update( self::OPTION_GENERATION_STARTED_AT, time(), false );
			Mobo_Core_Settings::update(
				self::OPTION_GENERATION_STATS,
				array(
					'generationId'   => $generation_id,
					'freshDownloads' => 0,
					'reusedLinks'    => 0,
					'bytesBefore'    => 0,
					'bytesAfter'     => 0,
					'updatedAt'      => time(),
				),
				false
			);
		}
		Mobo_Core_Settings::update( 'mobo_core_image_refresh_force_source_reimport', '1', false );

		/* Start/Resume clears an administrator Stop. Permanent deletion is allowed
		 * only when the administrator explicitly approved it in this request; an
		 * earlier approval (possibly for another generation) is never inherited. */
		Mobo_Core_Settings::update( self::OPTION_PAUSED, '0', false );
		Mobo_Core_Settings::update( self::OPTION_PAUSED_AT, 0, false );
		if ( $approve_delete ) {
			Mobo_Core_Settings::update( self::OPTION_DELETE_APPROVED, $generation_id, false );
		} else {
			Mobo_Core_Settings::delete( self::OPTION_DELETE_APPROVED );
		}

		Mobo_Core_Settings::delete( self::OPTION_PREFLIGHT_COMPLETED_AT );
		if ( class_exists( 'Mobo_Core_Orphan_Image_Cleanup' ) ) {
			$cleanup = new Mobo_Core_Orphan_Image_Cleanup();
			$cleanup->reset( true );
		}

		$retried_legacy_failures = 0;
		if ( class_exists( 'Mobo_Core_Image_Refresh_Queue' ) && Mobo_Core_Image_Refresh_Queue::table_exists() ) {
			$refresh_queue            = new Mobo_Core_Image_Refresh_Queue();
			$retried_legacy_failures = $refresh_queue->retry_failed();
		}

		/* One click owns every workflow decision from here onward. Safe deletion is
		 * still guarded by the per-attachment/per-family audits immediately before
		 * mutation; these flags merely remove administrator approval gates. */
		Mobo_Core_Settings::update( self::OPTION_ENABLED, '1', false );
		Mobo_Core_Settings::update( self::OPTION_COMPLETED_AT, 0, false );
		/* Destructive switches stay off during replacement. The coordinator arms
		 * them only when their dedicated safety-audit stage is reached. */
		Mobo_Core_Settings::update( 'mobo_core_image_refresh_delete_old', '0', false );
		Mobo_Core_Settings::update( self::OPTION_DELETE_ORPHAN_APPROVED, '0', false );
		update_option( 'mobo_core_orphan_image_cleanup_enabled', '0', false );
		if ( absint( Mobo_Core_Settings::get( self::OPTION_STARTED_AT, 0 ) ) <= 0 ) {
			Mobo_Core_Settings::update( self::OPTION_STARTED_AT, time(), false );
		}


		return $this->save_result(
			array(
				'success'               => true,
				'status'                => 'started',
				'step'                  => 1,
				'needsContinuation'     => true,
				'progressed'            => true,
				'retriedLegacyFailures' => absint( $retried_legacy_failures ),
				'deleteApproved'        => (bool) $approve_delete,
				'message'               => ( $retried_legacy_failures > 0
					? sprintf( 'نوسازی کامل از منبع شروع شد و %d مورد قرنطینه‌شده از چرخه قبل برای تلاش تازه آزاد شد.', absint( $retried_legacy_failures ) )
					: 'نوسازی کامل شروع شد؛ تصاویر Mobo با cache-bust از منبع دوباره دریافت می‌شوند. Repair/Reconciliation خودکار نیست.' )
					. ( $approve_delete
						? ' حذف دائمی پیوست‌ها/فایل‌های قدیمیِ اثبات‌شده برای همین چرخه توسط مدیر تأیید شد.'
						: ' هیچ پیوست یا فایلی حذف نمی‌شود؛ مرحله‌های حذف تا تأیید صریح مدیر منتظر می‌مانند.' ),
			)
		);
	}

	/**
	 * Stop/Pause the workflow for real.
	 *
	 * The durable Stop flag is written first, then the workflow is disabled and
	 * every destructive switch is returned to fail-closed. run_tick() refuses to
	 * start while the flag is set, and the replacement queue, Stage 7 deletion
	 * and orphan deletion re-check it before every single unit of work, so an
	 * in-flight batch stops after at most the unit it is executing right now.
	 * Delete approval is revoked: a resumed workflow must be approved again.
	 * Progress (cursors, queue rows, generation) is kept so Resume continues.
	 *
	 * @param string $reason Optional reason (sanitized, stored in the result).
	 * @param string $status Retained for backward compatibility.
	 * @return array
	 */
	public function pause( $reason = '', $status = 'paused' ) {
		$current     = self::get_status();
		$was_running = ! empty( $current['enabled'] );

		Mobo_Core_Settings::update( self::OPTION_PAUSED, '1', false );
		Mobo_Core_Settings::update( self::OPTION_PAUSED_AT, time(), false );
		Mobo_Core_Settings::update( self::OPTION_ENABLED, '0', false );
		Mobo_Core_Settings::delete( self::OPTION_DELETE_APPROVED );
		Mobo_Core_Settings::update( 'mobo_core_image_refresh_delete_old', '0', false );
		Mobo_Core_Settings::update( self::OPTION_DELETE_ORPHAN_APPROVED, '0', false );
		update_option( 'mobo_core_orphan_image_cleanup_enabled', '0', false );

		$reason = sanitize_text_field( (string) $reason );
		return $this->save_result(
			array(
				'success'           => true,
				'status'            => 'paused',
				'step'              => absint( isset( $current['currentStep'] ) ? $current['currentStep'] : 0 ),
				'needsContinuation' => false,
				'progressed'        => false,
				'pausedAt'          => time(),
				'reason'            => $reason,
				'message'           => $was_running
					? 'نوسازی تصاویر متوقف شد. واحد کاری در حال اجرا (حداکثر یک تصویر) تمام می‌شود و پس از آن هیچ دانلود، جایگزینی یا حذفی انجام نمی‌شود. برای ادامه، «ادامه نوسازی» را بزنید؛ تأیید حذف باید دوباره داده شود.'
					: 'چرخه فعالی در حال اجرا نبود؛ پرچم توقف ثبت شد و هیچ اجرای خودکاری شروع نمی‌شود.',
			)
		);
	}

	/**
	 * 10.34.85 one-time pause for the current Connection (see OPTION_103485_*).
	 * Uses the normal Stop switch (pause()): progress is kept and «ادامه نوسازی
	 * تصاویر» resumes it. Runs at most once per Connection.
	 *
	 * @return bool True when this call paused a running workflow.
	 */
	public static function maybe_apply_103485_pause() {
		/* Cheap cached read first (admin pages call this); fresh read only before acting. */
		if ( '' !== (string) Mobo_Core_Settings::get( self::OPTION_103485_PAUSE_DONE, '' )
			|| '' !== (string) self::fresh_setting( self::OPTION_103485_PAUSE_DONE, '' ) ) {
			return false;
		}
		$enabled = in_array( strtolower( trim( (string) self::fresh_setting( self::OPTION_ENABLED, '0' ) ) ), array( '1', 'true', 'yes', 'on' ), true );
		/* Mark first: even if pausing fails half-way, a later Start is never undone. */
		Mobo_Core_Settings::update( self::OPTION_103485_PAUSE_DONE, (string) time(), false );
		if ( ! $enabled ) {
			return false;
		}
		( new self() )->pause( 'mobo-core-10.34.85-one-time-pause' );
		Mobo_Core_Settings::update( self::OPTION_103485_PAUSED_AT, time(), false );
		return true;
	}

	/** The owner decided (Start/Resume or dismiss): never pause again, hide the notice. @return void */
	public static function mark_103485_decided() {
		if ( '' === (string) self::fresh_setting( self::OPTION_103485_PAUSE_DONE, '' ) ) {
			Mobo_Core_Settings::update( self::OPTION_103485_PAUSE_DONE, (string) time(), false );
		}
		if ( absint( self::fresh_setting( self::OPTION_103485_PAUSED_AT, 0 ) ) > 0 ) {
			Mobo_Core_Settings::delete( self::OPTION_103485_PAUSED_AT );
		}
	}

	/** @return void */
	public static function register_hooks() {
		add_action( 'admin_notices', array( __CLASS__, 'render_103485_notice' ) );
		add_action( 'admin_post_' . self::ACTION_103485_DISMISS, array( __CLASS__, 'handle_103485_dismiss' ) );
	}

	/**
	 * Run $callback once per enabled Connection (or once without Connections).
	 *
	 * @param callable $callback Receives the Connection row (or array()).
	 * @return array<int,mixed> Results keyed by Connection id (0 = no repository).
	 */
	private static function for_each_connection( $callback ) {
		$out = array();
		if ( ! class_exists( 'Mobo_Core_Connection_Repository' ) || ! class_exists( 'Mobo_Core_Connection_Context' ) ) {
			$out[0] = call_user_func( $callback, array() );
			return $out;
		}
		foreach ( (array) Mobo_Core_Connection_Repository::list_enabled() as $row ) {
			$id = is_array( $row ) ? absint( $row['id'] ?? 0 ) : 0;
			if ( $id <= 0 ) {
				continue;
			}
			$out[ $id ] = Mobo_Core_Connection_Context::run(
				$id,
				static function () use ( $callback, $row ) {
					return call_user_func( $callback, $row );
				}
			);
		}
		return $out;
	}

	/**
	 * Connections whose workflow the 10.34.85 pause stopped and that still await
	 * the owner's decision. Also applies the pause on the first admin page view
	 * after the upgrade, so the notice is there before the next cron tick.
	 *
	 * @return array<int,string> Connection display names.
	 */
	public static function connections_paused_by_103485() {
		$names = array();
		foreach ( self::for_each_connection(
			static function ( $row ) {
				self::maybe_apply_103485_pause();
				if ( absint( Mobo_Core_Settings::get( self::OPTION_103485_PAUSED_AT, 0 ) ) <= 0 ) {
					return null;
				}
				$id = is_array( $row ) ? absint( $row['id'] ?? 0 ) : 0;
				return is_array( $row ) && '' !== trim( (string) ( $row['display_name'] ?? '' ) ) ? trim( (string) $row['display_name'] ) : ( $id > 0 ? 'اتصال #' . $id : '' );
			}
		) as $id => $name ) {
			if ( null !== $name ) {
				$names[ $id ] = (string) $name;
			}
		}
		return $names;
	}

	/**
	 * Owner-facing notice text (testable without output).
	 *
	 * @param array<int,string> $names Connection names.
	 * @return string
	 */
	public static function notice_103485_text( $names ) {
		$names = array_filter( array_map( 'strval', (array) $names ) );
		$scope = count( $names ) > 1 ? ' (اتصال‌ها: ' . implode( '، ', $names ) . ')' : '';
		return 'نوسازی خودکار تصاویر متوقف شد' . $scope . '؛ در این نسخه خطایی رفع شد که این فرایند را در مرحله‌ی اول نگه می‌داشت. با فعال‌سازی دوباره، تصاویر محصولات از ابتدا دوباره از منبع دانلود و به WebP تبدیل می‌شوند و فضای دیسک تا تأیید حذف تصاویر قدیمی موقتاً بیشتر می‌شود. تصمیم با شماست: برای ادامه، در «موبو ← تنظیمات پیشرفته ← نوسازی تصاویر» دکمه «ادامه نوسازی تصاویر» را بزنید؛ اگر فعلاً لازم نیست، این پیام را ببندید.';
	}

	/** admin_notices callback. @return void */
	public static function render_103485_notice() {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$names = self::connections_paused_by_103485();
		if ( empty( $names ) ) {
			return;
		}
		$tab     = admin_url( 'admin.php?page=mobo-core&view=advanced&tab=image-refresh' );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_103485_DISMISS ), self::ACTION_103485_DISMISS );
		echo '<div class="notice notice-warning"><p><strong>' . esc_html( 'موبو:' ) . '</strong> ' . esc_html( self::notice_103485_text( $names ) ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( $tab ) . '">' . esc_html( 'رفتن به «نوسازی تصاویر»' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( $dismiss ) . '">' . esc_html( 'فعلاً متوقف بماند؛ این پیام را ببند' ) . '</a></p></div>';
	}

	/** admin-post: hide the notice; the workflow stays paused until the owner resumes it. @return void */
	public static function handle_103485_dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما دسترسی لازم را ندارید.', 'mobo-core' ) );
		}
		check_admin_referer( self::ACTION_103485_DISMISS );
		self::for_each_connection(
			static function () {
				self::mark_103485_decided();
				return true;
			}
		);
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Explicit administrator approval for permanent deletion of proven old
	 * attachments/files in the CURRENT generation only.
	 *
	 * @return array
	 */
	public function approve_delete_old() {
		$current    = self::get_status();
		$generation = sanitize_text_field( (string) Mobo_Core_Settings::get( self::OPTION_GENERATION_ID, '' ) );
		if ( empty( $current['enabled'] ) || self::is_paused( true ) || '' === $generation ) {
			return array(
				'success'           => false,
				'status'            => self::is_paused() ? 'paused' : 'idle',
				'step'              => absint( isset( $current['currentStep'] ) ? $current['currentStep'] : 0 ),
				'needsContinuation' => false,
				'progressed'        => false,
				'message'           => 'چرخه فعالی برای تأیید حذف وجود ندارد (یا متوقف شده است). ابتدا نوسازی را شروع/ادامه دهید.',
			);
		}

		Mobo_Core_Settings::update( self::OPTION_DELETE_APPROVED, $generation, false );
		return $this->save_result(
			array(
				'success'           => true,
				'status'            => 'delete-approved',
				'step'              => absint( isset( $current['currentStep'] ) ? $current['currentStep'] : 0 ),
				'needsContinuation' => true,
				'progressed'        => false,
				'message'           => 'حذف دائمی پیوست‌ها و فایل‌های قدیمیِ اثبات‌شده برای همین چرخه تأیید شد. هر حذف پیش از اجرا دوباره Safety Audit می‌شود و با «توقف» بلافاصله لغو می‌شود.',
			)
		);
	}


	/**
	 * Arm Stage 7 automatic draining when the manual workflow has already reached
	 * the safe replaced-attachment deletion stage.
	 *
	 * This does not reset cursors or earlier verification state. It only converts
	 * an already-safe manual Stage 7 into the normal bounded Cron/Self Runner
	 * automation so the administrator never has to click once per batch.
	 *
	 * @return array
	 */
	public function arm_delete_old_autodrain() {
		if ( self::is_paused( true ) ) {
			return array(
				'success'           => true,
				'status'            => 'paused',
				'step'              => $this->detect_step(),
				'armed'             => false,
				'needsContinuation' => false,
				'progressed'        => false,
				'message'           => 'نوسازی تصاویر توسط مدیر متوقف شده است؛ Stage 7 فعال نشد.',
			);
		}

		if ( ! Mobo_Core_Settings::enabled( 'mobo_core_image_refresh_delete_old', '0' ) ) {
			return array(
				'success'           => true,
				'status'            => 'delete-old-disabled',
				'step'              => $this->detect_step(),
				'armed'             => false,
				'needsContinuation' => false,
				'progressed'        => false,
				'message'           => 'تنظیم حذف پیوست قدیمی خاموش است؛ Stage 7 خودکار فعال نشد.',
			);
		}

		if ( ! class_exists( 'Mobo_Core_Product_Sync' ) || ! Mobo_Core_Product_Sync::is_repair_completed() ) {
			return array(
				'success'           => false,
				'status'            => 'locked-until-repair',
				'step'              => 0,
				'armed'             => false,
				'needsContinuation' => false,
				'progressed'        => false,
				'message'           => 'ترمیم محصولات کامل نیست؛ Stage 7 خودکار فعال نشد.',
			);
		}

		$step = $this->detect_step();
		if ( 7 !== $step ) {
			$status = self::get_status();
			return array(
				'success'           => true,
				'status'            => ! empty( $status['enabled'] ) ? 'automation-already-active' : 'stage7-not-ready',
				'step'              => $step,
				'armed'             => false,
				'needsContinuation' => ! empty( $status['enabled'] ),
				'progressed'        => false,
				'message'           => 0 === $step
					? 'Stage 7 به نقطه پایدار رسیده است و ادامه خودکار لازم نیست.'
					: 'Workflow هنوز در Stage 7 امن قرار ندارد؛ وضعیت فعلی بدون تغییر حفظ شد.',
			);
		}

		Mobo_Core_Settings::update( self::OPTION_ENABLED, '1', false );
		Mobo_Core_Settings::update( self::OPTION_COMPLETED_AT, 0, false );
		if ( absint( Mobo_Core_Settings::get( self::OPTION_STARTED_AT, 0 ) ) <= 0 ) {
			Mobo_Core_Settings::update( self::OPTION_STARTED_AT, time(), false );
		}

		return $this->save_result(
			array(
				'success'           => true,
				'status'            => 'stage7-autodrain-armed',
				'step'              => 7,
				'armed'             => true,
				'needsContinuation' => true,
				'progressed'        => false,
				'message'           => 'Stage 7 خودکار فعال شد. Cursor فعلی حفظ می‌شود و Cron/Self Runner انتقال مرجع و حذف امن پیوست‌های قدیمی را batch به batch تا نقطه پایدار ادامه می‌دهد.',
			)
		);
	}

	/**
	 * Approve and resume automatic deletion of orphan raster families.
	 *
	 * @return array
	 */
	public function approve_delete_orphans() {
		/* One explicit, generation-bound approval covers every destructive stage. */
		return $this->approve_delete_old();
	}

	/**
	 * Execute one bounded automation action.
	 *
	 * @param string $source Runner source.
	 * @return array
	 */
	public function run_tick( $source = 'real-cron' ) {
		if ( class_exists( 'Mobo_Core_Upgrade_Coordinator' ) && Mobo_Core_Upgrade_Coordinator::is_active() ) {
			return array_merge( Mobo_Core_Upgrade_Coordinator::paused_result( 'image-refresh-automation' ), array( 'progressed' => false, 'needsContinuation' => false ) );
		}

		/* 10.34.85: before any work, the one-time pause of a workflow left on. */
		self::maybe_apply_103485_pause();

		if ( self::is_paused( true ) ) {
			return array(
				'success'           => true,
				'status'            => 'paused',
				'step'              => 0,
				'needsContinuation' => false,
				'progressed'        => false,
				'message'           => 'نوسازی تصاویر توسط مدیر متوقف شده است.',
			);
		}

		if ( ! Mobo_Core_Settings::enabled( self::OPTION_ENABLED, '0' ) ) {
			return array(
				'success'           => true,
				'status'            => 'disabled',
				'step'              => $this->detect_step(),
				'needsContinuation' => false,
				'progressed'        => false,
				'message'           => 'اجرای خودکار نوسازی تصاویر غیرفعال است.',
			);
		}

		/* Product Recovery owns the mutation pipeline whenever a recovery generation
		 * is pending. Image Refresh must not mutate Product/Media state ahead of it. */
		if ( class_exists( 'Mobo_Core_Recovery_Coordinator' ) && Mobo_Core_Recovery_Coordinator::recovery_pending() ) {
			return $this->save_result(
				array(
					'success'           => true,
					'status'            => 'deferred-recovery',
					'step'              => $this->detect_step(),
					'needsContinuation' => false,
					'progressed'        => false,
					'message'           => 'بازیابی محصولات در اولویت است؛ نوسازی تصاویر پس از آزاد شدن همان pipeline خودکار ادامه پیدا می کند.',
				)
			);
		}

		$pipeline_lock = class_exists( 'Mobo_Core_Recovery_Coordinator' )
			? Mobo_Core_Recovery_Coordinator::acquire( 300 )
			: '__mobo_no_pipeline_lock__';
		if ( false === $pipeline_lock ) {
			return $this->save_result(
				array(
					'success'           => true,
					'status'            => 'pipeline-locked',
					'step'              => $this->detect_step(),
					'needsContinuation' => false,
					'progressed'        => false,
					'message'           => 'یک عملیات بازیابی/گرم سازی دیگر pipeline سایت را در اختیار دارد؛ نوسازی تصاویر خودکار در اجرای بعدی ادامه پیدا می کند.',
				)
			);
		}

		/* Close the schedule-vs-start race after acquiring the shared site lease. */
		if ( class_exists( 'Mobo_Core_Recovery_Coordinator' ) && Mobo_Core_Recovery_Coordinator::recovery_pending() ) {
			Mobo_Core_Recovery_Coordinator::release( $pipeline_lock );
			return $this->save_result(
				array(
					'success'           => true,
					'status'            => 'deferred-recovery',
					'step'              => $this->detect_step(),
					'needsContinuation' => false,
					'progressed'        => false,
					'message'           => 'بازیابی محصولات همزمان زمان بندی شد؛ نوسازی تصاویر بدون overlap به اجرای بعدی منتقل شد.',
				)
			);
		}

		$lock = Mobo_Core_Lock::acquire( 'image_refresh_automation', 180 );
		if ( false === $lock ) {
			if ( class_exists( 'Mobo_Core_Recovery_Coordinator' ) ) {
				Mobo_Core_Recovery_Coordinator::release( $pipeline_lock );
			}
			return $this->save_result(
				array(
					'success'           => true,
					'status'            => 'locked',
					'step'              => $this->detect_step(),
					'needsContinuation' => false,
					'progressed'        => false,
					'message'           => 'یک اجرای دیگر نوسازی خودکار هم اکنون فعال است.',
				)
			);
		}

		$tick_started = time();
		$last_tick_telemetry_at = absint( Mobo_Core_Settings::get( self::OPTION_LAST_RUN_AT, 0 ) );
		$persist_tick_telemetry = 0 === $last_tick_telemetry_at || ( $tick_started - $last_tick_telemetry_at ) >= 5;

		/* These options are UI telemetry, not workflow checkpoints. During a tight
		 * self-runner continuation loop, persist them at most once every five
		 * seconds instead of generating four option writes for every stage pass. */
		if ( $persist_tick_telemetry ) {
			Mobo_Core_Settings::update( self::OPTION_LAST_TICK_STARTED_AT, $tick_started, false );
			Mobo_Core_Settings::update( self::OPTION_LAST_TICK_FINISHED_AT, 0, false );
			Mobo_Core_Settings::update( self::OPTION_LAST_TICK_SOURCE, sanitize_key( (string) $source ), false );
			Mobo_Core_Settings::update( self::OPTION_LAST_RUN_AT, $tick_started, false );
		}

		try {
			/* Re-check the Stop flag under the lock: Stop may have been pressed while
			 * this request was waiting for the pipeline lease. */
			$result = self::stop_requested()
				? array(
					'success'           => true,
					'status'            => 'paused',
					'step'              => 0,
					'needsContinuation' => false,
					'progressed'        => false,
					'message'           => 'نوسازی تصاویر توسط مدیر متوقف شده است.',
				)
				: $this->run_locked( sanitize_key( (string) $source ) );
		} catch ( Throwable $e ) {
			$result = $this->pause_for_error( 'یک اجرای نوسازی با خطای غیرمنتظره پایان یافت؛ چرخه فعال می ماند و خودکار دوباره تلاش می کند.', 0, 'automation-exception' );
			$result['exceptionClass'] = get_class( $e );
		} finally {
			$tick_finished = time();
			if ( $persist_tick_telemetry ) {
				Mobo_Core_Settings::update( self::OPTION_LAST_TICK_FINISHED_AT, $tick_finished, false );
			}
			Mobo_Core_Lock::release( 'image_refresh_automation', $lock );
			if ( class_exists( 'Mobo_Core_Recovery_Coordinator' ) ) {
				Mobo_Core_Recovery_Coordinator::release( $pipeline_lock );
			}
		}

		$result['source']          = sanitize_key( (string) $source );
		$result['tickStartedAt']   = $tick_started;
		$result['tickFinishedAt']  = isset( $tick_finished ) ? $tick_finished : time();
		$result['durationSeconds'] = max( 0, $result['tickFinishedAt'] - $tick_started );
		return $this->save_result( $result );
	}

	/**
	 * Run one stage while the automation lock is held.
	 *
	 * @param string $source Source.
	 * @return array
	 */
	private function run_locked( $source ) {
		$repair = $this->ensure_product_repair_ready();
		if ( empty( $repair['ready'] ) ) {
			Mobo_Core_Settings::update( self::OPTION_ENABLED, '0', false );
			return array(
				'success'           => true,
				'status'            => isset( $repair['status'] ) ? sanitize_key( (string) $repair['status'] ) : 'waiting-product-repair',
				'step'              => 0,
				'needsContinuation' => ! empty( $repair['needsContinuation'] ),
				'progressed'        => ! empty( $repair['progressed'] ),
				'message'           => isset( $repair['message'] ) ? sanitize_text_field( (string) $repair['message'] ) : 'پیش‌نیاز Repair محصولات تکمیل نشده است.',
			);
		}

		if ( ! class_exists( 'Mobo_Core_Image_Refresh_Service' ) || ! class_exists( 'Mobo_Core_Image_Refresh_Queue' ) ) {
			return $this->pause_for_error( 'اجزای نوسازی تصاویر موقتاً در دسترس نیستند؛ سیستم در اجرای بعدی دوباره تلاش می کند.', 0, 'missing-components' );
		}

		$service    = new Mobo_Core_Image_Refresh_Service();
		$queue      = new Mobo_Core_Image_Refresh_Queue();
		$scan_limit = Mobo_Core_Settings::get_int( 'mobo_core_image_refresh_scan_limit', 50, 10, 5000 );
		$preflight  = $this->run_preflight_storage_cleanup( $scan_limit );
		if ( empty( $preflight['ready'] ) ) {
			return $preflight;
		}
		$state      = $this->read_state( $queue );

		/* 1. Read-only Mobo image scan, including current WebP sources. */
		if ( empty( $state['scanComplete'] ) ) {
			$operation = $service->scan_legacy_images( $scan_limit );
			return $this->operation_result( 1, 'scan-source-images', $operation, 'بررسی تصاویر Mobo برای دریافت مجدد از منبع', empty( $operation['cycleComplete'] ) );
		}

		/* 2. Queue construction. */
		if ( empty( $state['enqueueComplete'] ) ) {
			$operation = $service->enqueue_legacy_images( $scan_limit );
			return $this->operation_result( 2, 'enqueue', $operation, 'ساخت خودکار صف نوسازی', empty( $operation['cycleComplete'] ) );
		}

		/* 3. Replacement queue. Terminal failed rows are quarantined and never block
		 * independent images. A fresh button click resets their retry budget. */
		if ( $state['pending'] > 0 ) {
			if ( $state['activeProcessing'] > 0 ) {
				return array(
					'success'           => true,
					'status'            => 'waiting-active-processor',
					'step'              => 3,
					'needsContinuation' => false,
					'progressed'        => false,
					'message'           => 'یک پردازش تصویر در حال اجراست؛ سیستم پس از آزاد شدن Worker خودکار ادامه می دهد.',
				);
			}

			if ( $state['due'] <= 0 ) {
				return array(
					'success'           => true,
					'status'            => 'waiting-retry',
					'step'              => 3,
					'needsContinuation' => false,
					'progressed'        => false,
					'message'           => sprintf( '%d تصویر در backoff خودکار است و در Cron بعدی بدون دخالت مدیر دوباره تلاش می شود.', max( $state['waitingRetry'], $state['pending'] ) ),
				);
			}

			if ( ! $this->image_environment_ready( true ) ) {
				return $this->pause_for_error( $this->image_environment_error( 'موتور WebP، uploads یا Shared Media فعلاً آماده نیست؛ هیچ داده ای تغییر نمی کند و سیستم خودکار دوباره امتحان می کند.' ), 3, 'image-environment-not-ready' );
			}

			$limit     = Mobo_Core_Settings::get_int( 'mobo_core_image_refresh_per_run', 2, 1, 20 );
			$operation = $service->process_queue( $limit );
			$after     = $queue->get_status();
			$remaining = absint( isset( $after['pending'] ) ? $after['pending'] : 0 ) > 0;
			$result    = $this->operation_result( 3, 'process-queue', $operation, 'پردازش خودکار صف نوسازی', $remaining );
			$quarantined = absint( isset( $after['failed'] ) ? $after['failed'] : 0 );
			if ( $quarantined > 0 ) {
				$result['message'] .= sprintf( ' %d مورد پس از تلاش های خودکار کافی قرنطینه شده و مانع ادامه سایر تصاویر نیست.', $quarantined );
			}
			return $result;
		}

		/* 4 and 5. WebP subsize audit/repair. Unrepairable cuts are retained and
		 * quarantined for this cycle; Stage 7 independently refuses unsafe deletion. */
		$subsize_quarantined = Mobo_Core_Settings::enabled( self::OPTION_SUBSIZE_QUARANTINED, '0' );
		$subsize_scan        = $state['subsizeScan'];
		$subsize_repair      = $state['subsizeRepair'];
		$subsize_scan_time   = absint( isset( $subsize_scan['checkedAt'] ) ? $subsize_scan['checkedAt'] : 0 );
		$subsize_repair_time = absint( isset( $subsize_repair['checkedAt'] ) ? $subsize_repair['checkedAt'] : 0 );
		$repair_complete     = $subsize_repair_time > 0 && ! empty( $subsize_repair['cycleComplete'] );
		$repair_newer        = $repair_complete && $subsize_repair_time >= $subsize_scan_time;

		if ( ! $subsize_quarantined && ( empty( $subsize_scan['cycleComplete'] ) || $repair_newer ) ) {
			$operation = $service->audit_webp_subsizes( $scan_limit, false );
			return $this->operation_result( 4, 'scan-webp-subsizes', $operation, 'اسکن خودکار سلامت برش های WebP', empty( $operation['cycleComplete'] ) );
		}

		if ( ! $subsize_quarantined ) {
			$hard_errors = absint( isset( $subsize_scan['unsupportedEditor'] ) ? $subsize_scan['unsupportedEditor'] : 0 )
				+ absint( isset( $subsize_scan['missingOriginal'] ) ? $subsize_scan['missingOriginal'] : 0 );
			if ( $hard_errors > 0 ) {
				Mobo_Core_Settings::update( self::OPTION_SUBSIZE_QUARANTINED, '1', false );
				Mobo_Core_Settings::delete( self::OPTION_SUBSIZE_RETRY_AT );
				return array(
					'success'           => true,
					'status'            => 'subsize-quarantined',
					'step'              => 5,
					'needsContinuation' => true,
					'progressed'        => true,
					'message'           => sprintf( '%d مورد برش به دلیل فایل اصلی مفقود یا موتور نامناسب برای این چرخه قرنطینه شد. فایل قدیمی/ناامن حذف نمی شود و بقیه نوسازی ادامه دارد.', $hard_errors ),
				);
			}

			if ( absint( isset( $subsize_scan['needsRepair'] ) ? $subsize_scan['needsRepair'] : 0 ) > 0 ) {
				$retry_at = absint( Mobo_Core_Settings::get( self::OPTION_SUBSIZE_RETRY_AT, 0 ) );
				if ( $retry_at > time() ) {
					return array(
						'success'           => true,
						'status'            => 'waiting-subsize-retry',
						'step'              => 5,
						'needsContinuation' => false,
						'progressed'        => false,
						'message'           => 'بازسازی بعضی برش ها در backoff خودکار است و در زمان مناسب دوباره انجام می شود.',
					);
				}

				$local_needs_repair = absint( isset( $subsize_scan['localNeedsRepair'] ) ? $subsize_scan['localNeedsRepair'] : 0 );
				if ( $local_needs_repair > 0 && ! $this->image_environment_ready( false ) ) {
					return $this->pause_for_error( $this->image_environment_error( 'موتور WebP یا uploads فعلاً برای بازسازی برش های محلی آماده نیست؛ سیستم خودکار retry می کند.' ), 5, 'image-environment-not-ready' );
				}

				$operation = $service->audit_webp_subsizes( $scan_limit, true );
				if ( ! empty( $operation['cycleComplete'] ) && absint( isset( $operation['failed'] ) ? $operation['failed'] : 0 ) > 0 ) {
					$attempt = absint( Mobo_Core_Settings::get( self::OPTION_SUBSIZE_RETRY_COUNT, 0 ) ) + 1;
					Mobo_Core_Settings::update( self::OPTION_SUBSIZE_RETRY_COUNT, $attempt, false );
					if ( $attempt >= 3 ) {
						Mobo_Core_Settings::update( self::OPTION_SUBSIZE_QUARANTINED, '1', false );
						Mobo_Core_Settings::delete( self::OPTION_SUBSIZE_RETRY_AT );
						return array(
							'success'           => true,
							'status'            => 'subsize-quarantined',
							'step'              => 5,
							'needsContinuation' => true,
							'progressed'        => true,
							'message'           => 'بعضی برش ها پس از سه چرخه تعمیر کامل نشدند و برای این چرخه قرنطینه شدند. موارد ناامن حذف نمی شوند و ادامه کار متوقف نمی شود.',
						);
					}
					$delay = Mobo_Core_Settings::get_int( 'mobo_core_image_long_retry_seconds', 21600, 3600, 604800 );
					Mobo_Core_Settings::update( self::OPTION_SUBSIZE_RETRY_AT, time() + $delay, false );
					return array(
						'success'           => true,
						'status'            => 'waiting-subsize-retry',
						'step'              => 5,
						'needsContinuation' => false,
						'progressed'        => true,
						'message'           => sprintf( 'بازسازی برخی برش ها کامل نشد؛ تلاش خودکار %d از 3 ثبت شد و بدون دخالت مدیر دوباره امتحان می شود.', $attempt ),
					);
				}
				Mobo_Core_Settings::delete( self::OPTION_SUBSIZE_RETRY_AT );
				return $this->operation_result( 5, 'repair-webp-subsizes', $operation, 'بازسازی خودکار برش های ناقص WebP', true );
			}
		}

		/* 6 and 7. Safe replaced-attachment cleanup is always autonomous. */
		$replaced_scan        = $state['replacedScan'];
		$replaced_delete      = $state['replacedDelete'];
		$replaced_scan_time   = absint( isset( $replaced_scan['checkedAt'] ) ? $replaced_scan['checkedAt'] : 0 );
		$replaced_delete_time = absint( isset( $replaced_delete['checkedAt'] ) ? $replaced_delete['checkedAt'] : 0 );
		$delete_complete      = $replaced_delete_time > 0 && ! empty( $replaced_delete['cycleComplete'] );
		$delete_newer         = $delete_complete && $replaced_delete_time >= $replaced_scan_time;
		$delete_pass_progress = absint( isset( $replaced_delete['passProgress'] )
			? $replaced_delete['passProgress']
			: absint( isset( $replaced_delete['deleted'] ) ? $replaced_delete['deleted'] : 0 )
				+ absint( isset( $replaced_delete['referenceRowsUpdated'] ) ? $replaced_delete['referenceRowsUpdated'] : 0 ) );
		$delete_needs_followup = $delete_newer && $delete_pass_progress > 0;
		$delete_stable         = $delete_newer && 0 === $delete_pass_progress;

		if ( empty( $replaced_scan['cycleComplete'] ) ) {
			$operation = $service->audit_replaced_legacy_attachments( $scan_limit, false );
			return $this->operation_result( 6, 'scan-replaced-old', $operation, 'اسکن خودکار پیوست های قدیمی جایگزین شده', empty( $operation['cycleComplete'] ) );
		}

		$replaced_ready        = absint( isset( $replaced_scan['ready'] ) ? $replaced_scan['ready'] : 0 );
		$migration_candidates  = absint( isset( $replaced_scan['migrationCandidates'] ) ? $replaced_scan['migrationCandidates'] : 0 );
		$replaced_actionable   = $replaced_ready + $migration_candidates;
		if ( $replaced_actionable > 0 && ( ! $delete_newer || $delete_needs_followup ) ) {
			if ( ! self::destructive_cleanup_allowed() ) {
				Mobo_Core_Settings::update( 'mobo_core_image_refresh_delete_old', '0', false );
				return $this->waiting_delete_approval( 7, 'delete-old', $replaced_actionable );
			}
			Mobo_Core_Settings::update( 'mobo_core_image_refresh_delete_old', '1', false );
			$operation = $service->audit_replaced_legacy_attachments( $scan_limit, true );
			$result    = $this->operation_result( 7, 'delete-replaced-old', $operation, 'انتقال مراجع و حذف خودکار و امن پیوست های قدیمی', true );
			if ( ! empty( $operation['cycleComplete'] ) && ! empty( $operation['needsAnotherPass'] ) ) {
				$result['message'] = sprintf(
					'یک گذر پاکسازی کامل شد: %d پیوست حذف و %d ردیف مرجع منتقل شد؛ گذر بعدی خودکار ادامه پیدا می کند.',
					absint( isset( $operation['deleted'] ) ? $operation['deleted'] : 0 ),
					absint( isset( $operation['referenceRowsUpdated'] ) ? $operation['referenceRowsUpdated'] : 0 )
				);
			}
			return $result;
		}

		if ( $delete_stable ) {
			/* Stage 7 converged. Keep the global destructive switch scoped to this
			 * stage so normal image replacement outside this workflow is unaffected. */
			Mobo_Core_Settings::update( 'mobo_core_image_refresh_delete_old', '0', false );
			if ( $replaced_actionable > 0 ) {
				/* Remaining rows are safety-blocked and intentionally retained. */
			}
		}

		/* 8 and 9. Orphan families: candidate classification + immediate revalidation
		 * are the authorization; there is no administrator approval gate. */
		if ( ! class_exists( 'Mobo_Core_Orphan_Image_Cleanup' ) ) {
			return $this->pause_for_error( 'ماژول پاکسازی فایل ها فعلاً در دسترس نیست؛ اجرای بعدی دوباره تلاش می کند.', 8, 'missing-orphan-cleanup' );
		}

		$cleanup            = new Mobo_Core_Orphan_Image_Cleanup();
		$orphan_status      = $cleanup->get_status();
		$orphan_scan        = isset( $orphan_status['lastScan'] ) && is_array( $orphan_status['lastScan'] ) ? $orphan_status['lastScan'] : array();
		$orphan_delete      = isset( $orphan_status['lastDelete'] ) && is_array( $orphan_status['lastDelete'] ) ? $orphan_status['lastDelete'] : array();
		$orphan_scan_time   = absint( isset( $orphan_scan['checkedAt'] ) ? $orphan_scan['checkedAt'] : 0 );
		$orphan_delete_time = absint( isset( $orphan_delete['executedAt'] ) ? $orphan_delete['executedAt'] : 0 );
		$orphan_delete_done = $orphan_delete_time > 0
			&& $orphan_delete_time >= $orphan_scan_time
			&& absint( isset( $orphan_status['actionable'] ) ? $orphan_status['actionable'] : ( isset( $orphan_status['candidate'] ) ? $orphan_status['candidate'] : 0 ) ) <= 0;

		if ( empty( $orphan_scan['cycleComplete'] ) || $orphan_delete_done ) {
			$operation = $cleanup->scan( Mobo_Core_Settings::get_int( 'mobo_core_orphan_image_scan_limit', $scan_limit, 50, 5000 ) );
			return $this->operation_result( 8, 'scan-orphan-families', $operation, 'اسکن خودکار خانواده های فایل بدون پیوست', empty( $operation['cycleComplete'] ) );
		}

		$orphan_candidates = absint( isset( $orphan_status['actionable'] ) ? $orphan_status['actionable'] : ( isset( $orphan_status['candidate'] ) ? $orphan_status['candidate'] : 0 ) );
		if ( $orphan_candidates > 0 ) {
			if ( ! self::destructive_cleanup_allowed() ) {
				Mobo_Core_Settings::update( self::OPTION_DELETE_ORPHAN_APPROVED, '0', false );
				update_option( 'mobo_core_orphan_image_cleanup_enabled', '0', false );
				return $this->waiting_delete_approval( 9, 'delete-orphans', $orphan_candidates );
			}
			Mobo_Core_Settings::update( self::OPTION_DELETE_ORPHAN_APPROVED, '1', false );
			update_option( 'mobo_core_orphan_image_cleanup_enabled', '1', false );
			$operation = $cleanup->delete_candidates( Mobo_Core_Settings::get_int( 'mobo_core_orphan_image_delete_per_run', 20, 1, 200 ) );
			$remaining = absint( isset( $operation['remainingFamilies'] ) ? $operation['remainingFamilies'] : 0 );
			return $this->operation_result( 9, 'delete-orphan-families', $operation, 'حذف خودکار و کنترل شده خانواده های بدون پیوست', $remaining > 0 );
		}

		return $this->complete();
	}

	/**
	 * Free proven collision/orphan storage before any image download, conversion or
	 * subsize generation. Candidate deletion is interleaved with the cursor scan so
	 * a full disk starts recovering after the first small batch instead of waiting
	 * for the entire media library to be scanned.
	 *
	 * @param int $scan_limit Configured workflow scan limit.
	 * @return array
	 */
	private function run_preflight_storage_cleanup( $scan_limit ) {
		if ( absint( Mobo_Core_Settings::get( self::OPTION_PREFLIGHT_COMPLETED_AT, 0 ) ) > 0 ) {
			return array( 'ready' => true, 'status' => 'preflight-complete' );
		}

		if ( ! class_exists( 'Mobo_Core_Orphan_Image_Cleanup' ) ) {
			return array(
				'ready'             => false,
				'success'           => false,
				'status'            => 'missing-preflight-cleanup',
				'step'              => 0,
				'needsContinuation' => false,
				'progressed'        => false,
				'message'           => 'ماژول پاک‌سازی اولیه تصاویر در دسترس نیست؛ نوسازی برای جلوگیری از مصرف بیشتر دیسک شروع نشد.',
			);
		}

		$cleanup   = new Mobo_Core_Orphan_Image_Cleanup();
		/* Preflight deletes collision attachments and orphan files. Without the
		 * explicit, generation-bound approval only the read-only orphan scan runs;
		 * the deletions are deferred to Stage 9, which waits for approval. */
		$may_delete = self::destructive_cleanup_allowed();
		$collision = get_option( Mobo_Core_Orphan_Image_Cleanup::INCOMPLETE_COLLISION_RESULT_OPTION, array() );
		$collision = is_array( $collision ) ? $collision : array();
		if ( $may_delete && empty( $collision['cycleComplete'] ) ) {
			$limit     = min( 5, Mobo_Core_Settings::get_int( 'mobo_core_orphan_image_delete_per_run', 20, 1, 100 ) );
			$operation = $cleanup->cleanup_incomplete_collision_attachments( $limit );
			$busy      = in_array( isset( $operation['status'] ) ? (string) $operation['status'] : '', array( 'image-queue-busy', 'image-refresh-queue-busy' ), true );
			return array(
				'ready'             => false,
				'success'           => true,
				'status'            => $busy ? 'waiting-preflight-worker' : 'preflight-collision-cleanup',
				'step'              => 0,
				'needsContinuation' => ! $busy,
				'progressed'        => ! empty( $operation['processed'] ) || ! empty( $operation['deletedAttachments'] ),
				'message'           => $busy
					? 'یک Worker تصویر فعال است؛ پاک‌سازی collision در اجرای بعدی و بدون رقابت ادامه پیدا می‌کند.'
					: sprintf(
						'پاک‌سازی اولیه Attachmentهای collision ناقص: %d بررسی، %d حذف، %s مگابایت آزاد شد.',
						absint( isset( $operation['processed'] ) ? $operation['processed'] : 0 ),
						absint( isset( $operation['deletedAttachments'] ) ? $operation['deletedAttachments'] : 0 ),
						number_format_i18n( absint( isset( $operation['deletedBytes'] ) ? $operation['deletedBytes'] : 0 ) / 1048576, 1 )
					),
				'operation'         => $operation,
			);
		}

		$status     = $cleanup->get_status();
		$actionable = absint( isset( $status['actionable'] ) ? $status['actionable'] : 0 );
		if ( $may_delete && $actionable > 0 ) {
			Mobo_Core_Settings::update( self::OPTION_DELETE_ORPHAN_APPROVED, '1', false );
			update_option( 'mobo_core_orphan_image_cleanup_enabled', '1', false );
			$operation = $cleanup->delete_candidates( Mobo_Core_Settings::get_int( 'mobo_core_orphan_image_delete_per_run', 20, 1, 100 ) );
			return array(
				'ready'             => false,
				'success'           => true,
				'status'            => 'preflight-orphan-delete',
				'step'              => 0,
				'needsContinuation' => true,
				'progressed'        => ! empty( $operation['checkedFamilies'] ),
				'message'           => sprintf(
					'پاک‌سازی اولیه فایل‌های collision بدون Attachment: %d فایل حذف و %s مگابایت آزاد شد.',
					absint( isset( $operation['deletedFiles'] ) ? $operation['deletedFiles'] : 0 ),
					number_format_i18n( absint( isset( $operation['bytes'] ) ? $operation['bytes'] : 0 ) / 1048576, 1 )
				),
				'operation'         => $operation,
			);
		}

		$scan = isset( $status['lastScan'] ) && is_array( $status['lastScan'] ) ? $status['lastScan'] : array();
		if ( empty( $scan['cycleComplete'] ) ) {
			/* A small fixed batch avoids wildcard-reference audits monopolizing the
			 * runner budget on media-heavy stores. Deletion is handled next tick before
			 * the cursor advances again. */
			$operation = $cleanup->scan( min( 50, max( 1, absint( $scan_limit ) ) ) );
			return array(
				'ready'             => false,
				'success'           => true,
				'status'            => 'preflight-orphan-scan',
				'step'              => 0,
				'needsContinuation' => true,
				'progressed'        => ! empty( $operation['processedAttachments'] ) || ! empty( $operation['cycleComplete'] ),
				'message'           => sprintf(
					'اسکن اولیه فایل‌های collision: %d Attachment بررسی و %d خانواده قابل حذف پیدا شد.',
					absint( isset( $operation['processedAttachments'] ) ? $operation['processedAttachments'] : 0 ),
					absint( isset( $operation['candidateFamilies'] ) ? $operation['candidateFamilies'] : 0 )
				),
				'operation'         => $operation,
			);
		}

		Mobo_Core_Settings::update( self::OPTION_PREFLIGHT_COMPLETED_AT, time(), false );
		Mobo_Core_Settings::update( self::OPTION_DELETE_ORPHAN_APPROVED, '0', false );
		update_option( 'mobo_core_orphan_image_cleanup_enabled', '0', false );
		return array( 'ready' => true, 'status' => 'preflight-complete' );
	}

	/**
	 * Require an already-completed Product Repair without ever starting, retrying
	 * or cancelling one from the image workflow. Product repair is an independent
	 * administrator decision; image optimization must not mutate product state.
	 *
	 * @return array
	 */
	private function ensure_product_repair_ready() {
		Mobo_Core_Settings::delete( self::OPTION_REPAIR_RETRY_COUNT );
		Mobo_Core_Settings::delete( self::OPTION_REPAIR_RETRY_AT );

		if ( class_exists( 'Mobo_Core_Product_Sync' ) && Mobo_Core_Product_Sync::is_repair_completed() ) {
			return array( 'ready' => true, 'status' => 'repair-ready', 'needsContinuation' => true, 'progressed' => false );
		}

		return array(
			'ready'             => false,
			'status'            => 'repair-required-but-not-started',
			'needsContinuation' => false,
			'progressed'        => false,
			'message'           => 'نوسازی تصاویر به Repair تکمیل‌شده نیاز دارد، اما این Workflow طبق سیاست فعلی اجازه شروع یا Retry خودکار Repair محصولات را ندارد.',
		);
	}

	/**
	 * Read workflow state needed by the coordinator.
	 *
	 * @param Mobo_Core_Image_Refresh_Queue $queue Queue.
	 * @return array
	 */
	private function read_state( Mobo_Core_Image_Refresh_Queue $queue ) {
		$status        = $queue->get_status();
		$scan          = isset( $status['lastScan'] ) && is_array( $status['lastScan'] ) ? $status['lastScan'] : array();
		$enqueue       = isset( $status['lastEnqueue'] ) && is_array( $status['lastEnqueue'] ) ? $status['lastEnqueue'] : array();
		$scan_time     = absint( isset( $scan['checkedAt'] ) ? $scan['checkedAt'] : 0 );
		$enqueue_time  = absint( isset( $enqueue['checkedAt'] ) ? $enqueue['checkedAt'] : 0 );
		$scan_cycle    = ! empty( $scan['cycleId'] ) ? sanitize_text_field( (string) $scan['cycleId'] ) : '';
		$enqueue_cycle = ! empty( $enqueue['sourceScanCycleId'] ) ? sanitize_text_field( (string) $enqueue['sourceScanCycleId'] ) : '';
		$matches       = '' !== $scan_cycle ? hash_equals( $scan_cycle, $enqueue_cycle ) : $enqueue_time >= $scan_time;

		return array(
			'status'           => $status,
			'scan'             => $scan,
			'enqueue'          => $enqueue,
			'scanComplete'     => $scan_time > 0 && ! empty( $scan['cycleComplete'] ),
			'enqueueComplete'  => $enqueue_time > 0 && ! empty( $enqueue['cycleComplete'] ) && $matches,
			'pending'          => absint( isset( $status['pending'] ) ? $status['pending'] : 0 ),
			'due'              => absint( isset( $status['due'] ) ? $status['due'] : 0 ),
			'failed'           => absint( isset( $status['failed'] ) ? $status['failed'] : 0 ),
			'activeProcessing' => absint( isset( $status['activeProcessing'] ) ? $status['activeProcessing'] : 0 ),
			'waitingRetry'     => absint( isset( $status['waitingRetry'] ) ? $status['waitingRetry'] : 0 ),
			'subsizeScan'      => $this->array_option( 'mobo_core_image_refresh_last_subsize_scan' ),
			'subsizeRepair'    => $this->array_option( 'mobo_core_image_refresh_last_subsize_repair' ),
			'replacedScan'     => $this->array_option( 'mobo_core_image_refresh_last_replaced_scan' ),
			'replacedDelete'   => $this->array_option( 'mobo_core_image_refresh_last_replaced_delete' ),
		);
	}

	/**
	 * Infer the next workflow step for status-only calls.
	 *
	 * @return int
	 */
	private function detect_step() {
		if ( absint( Mobo_Core_Settings::get( self::OPTION_PREFLIGHT_COMPLETED_AT, 0 ) ) <= 0 ) {
			return 0;
		}

		if ( ! class_exists( 'Mobo_Core_Image_Refresh_Queue' ) ) {
			return 0;
		}

		$state = $this->read_state( new Mobo_Core_Image_Refresh_Queue() );
		if ( empty( $state['scanComplete'] ) ) {
			return 1;
		}
		if ( empty( $state['enqueueComplete'] ) ) {
			return 2;
		}
		if ( $state['pending'] > 0 ) {
			return 3;
		}

		if ( Mobo_Core_Settings::enabled( self::OPTION_SUBSIZE_QUARANTINED, '0' ) ) {
			$scan   = array( 'cycleComplete' => true, 'needsRepair' => 0 );
			$repair = array();
		} else {
			$scan   = $state['subsizeScan'];
			$repair = $state['subsizeRepair'];
		}
		$scan_time   = absint( isset( $scan['checkedAt'] ) ? $scan['checkedAt'] : 0 );
		$repair_time = absint( isset( $repair['checkedAt'] ) ? $repair['checkedAt'] : 0 );
		if ( empty( $scan['cycleComplete'] ) || ( ! empty( $repair['cycleComplete'] ) && $repair_time >= $scan_time ) ) {
			return 4;
		}
		if ( absint( isset( $scan['needsRepair'] ) ? $scan['needsRepair'] : 0 ) > 0 ) {
			return 5;
		}

		$replaced_scan   = $state['replacedScan'];
		$replaced_delete = $state['replacedDelete'];
		$rs_time         = absint( isset( $replaced_scan['checkedAt'] ) ? $replaced_scan['checkedAt'] : 0 );
		$rd_time         = absint( isset( $replaced_delete['checkedAt'] ) ? $replaced_delete['checkedAt'] : 0 );
		$delete_newer    = ! empty( $replaced_delete['cycleComplete'] ) && $rd_time >= $rs_time;
		$delete_progress = absint( isset( $replaced_delete['passProgress'] )
			? $replaced_delete['passProgress']
			: absint( isset( $replaced_delete['deleted'] ) ? $replaced_delete['deleted'] : 0 )
				+ absint( isset( $replaced_delete['referenceRowsUpdated'] ) ? $replaced_delete['referenceRowsUpdated'] : 0 ) );
		if ( empty( $replaced_scan['cycleComplete'] ) ) {
			return 6;
		}
		if ( absint( isset( $replaced_scan['ready'] ) ? $replaced_scan['ready'] : 0 ) + absint( isset( $replaced_scan['migrationCandidates'] ) ? $replaced_scan['migrationCandidates'] : 0 ) > 0
			&& ( ! $delete_newer || $delete_progress > 0 ) ) {
			return 7;
		}

		if ( class_exists( 'Mobo_Core_Orphan_Image_Cleanup' ) ) {
			$cleanup = new Mobo_Core_Orphan_Image_Cleanup();
			$status  = $cleanup->get_status();
			$scan    = isset( $status['lastScan'] ) && is_array( $status['lastScan'] ) ? $status['lastScan'] : array();
			if ( empty( $scan['cycleComplete'] ) ) {
				return 8;
			}
			if ( absint( isset( $status['actionable'] ) ? $status['actionable'] : ( isset( $status['candidate'] ) ? $status['candidate'] : 0 ) ) > 0 ) {
				return 9;
			}
		}

		return 0;
	}

	/**
	 * Standard result wrapper for one bounded operation.
	 *
	 * @param int    $step Step.
	 * @param string $status Status.
	 * @param array  $operation Operation result.
	 * @param string $label Persian label.
	 * @param bool   $remaining Whether another slice is useful now.
	 * @return array
	 */
	private function operation_result( $step, $status, $operation, $label, $remaining ) {
		$operation = is_array( $operation ) ? $operation : array();
		$complete  = ! empty( $operation['cycleComplete'] );
		$message   = $label . ( $complete ? '؛ دوره این مرحله کامل شد.' : '؛ یک batch انجام شد و ادامه دارد.' );

		return array(
			'success'           => array_key_exists( 'success', $operation ) ? (bool) $operation['success'] : true,
			'status'            => sanitize_key( (string) $status ),
			'step'              => absint( $step ),
			'needsContinuation' => true,
			'remaining'         => (bool) $remaining,
			'progressed'        => true,
			'message'           => $message,
			'operation'         => $operation,
		);
	}

	/**
	 * Fail closed for the current stage and retry automatically without administrator action.
	 *
	 * @param string $message Message.
	 * @param int    $step Step.
	 * @param string $status Status.
	 * @return array
	 */
	private function pause_for_error( $message, $step, $status ) {
		/* Fail closed for the current mutation, but never strand the global workflow.
		 * Real Cron/Self Runner will retry the stage later. An administrator Stop
		 * always wins: an error inside an in-flight tick must not re-enable it. */
		if ( ! self::stop_requested() ) {
			Mobo_Core_Settings::update( self::OPTION_ENABLED, '1', false );
		}
		Mobo_Core_Settings::update( 'mobo_core_image_refresh_enabled', '0', false );

		return array(
			'success'           => false,
			'status'            => sanitize_key( (string) $status ),
			'step'              => absint( $step ),
			'needsContinuation' => false,
			'progressed'        => false,
			'message'           => sanitize_text_field( (string) $message ),
		);
	}

	/**
	 * Mark a full verified workflow complete and return all destructive switches to fail-closed defaults.
	 *
	 * @return array
	 */
	private function complete() {
		Mobo_Core_Settings::update( self::OPTION_ENABLED, '0', false );
		Mobo_Core_Settings::update( self::OPTION_DELETE_ORPHAN_APPROVED, '0', false );
		Mobo_Core_Settings::update( self::OPTION_COMPLETED_AT, time(), false );
		Mobo_Core_Settings::update( 'mobo_core_image_refresh_enabled', '0', false );
		Mobo_Core_Settings::update( 'mobo_core_image_refresh_delete_old', '0', false );
		update_option( 'mobo_core_orphan_image_cleanup_enabled', '0', false );
		/* B25: a completed generation must not keep force_source_reimport_enabled()
		 * true. Otherwise every later scan/enqueue re-queues healthy WebP images for
		 * another download (historical endless-download class). The generation id,
		 * its start time and the delete approval end with the cycle; the size stats
		 * stay for the admin report and are reset by the next start(). */
		Mobo_Core_Settings::delete( self::OPTION_GENERATION_ID );
		Mobo_Core_Settings::delete( self::OPTION_GENERATION_STARTED_AT );
		Mobo_Core_Settings::delete( self::OPTION_DELETE_APPROVED );
		Mobo_Core_Settings::update( 'mobo_core_image_refresh_force_source_reimport', '0', false );

		$stage7  = Mobo_Core_Settings::get( 'mobo_core_image_refresh_last_replaced_delete', array() );
		$stage7  = is_array( $stage7 ) ? $stage7 : array();
		$blocked = absint( isset( $stage7['blocked'] ) ? $stage7['blocked'] : 0 );
		$errors  = absint( isset( $stage7['errors'] ) ? $stage7['errors'] : 0 );
		$queue_status = class_exists( 'Mobo_Core_Image_Refresh_Queue' ) ? ( new Mobo_Core_Image_Refresh_Queue() )->get_status() : array();
		$quarantined_queue = absint( isset( $queue_status['failed'] ) ? $queue_status['failed'] : 0 );
		$subsize_quarantined = Mobo_Core_Settings::enabled( self::OPTION_SUBSIZE_QUARANTINED, '0' );
		$orphan_status = class_exists( 'Mobo_Core_Orphan_Image_Cleanup' ) ? ( new Mobo_Core_Orphan_Image_Cleanup() )->get_status() : array();
		$orphan_failed = is_array( $orphan_status ) ? absint( isset( $orphan_status['failed'] ) ? $orphan_status['failed'] : 0 ) : 0;
		$completed_with_retained = $quarantined_queue > 0 || $subsize_quarantined || $blocked > 0 || $errors > 0 || $orphan_failed > 0;
		$message = $completed_with_retained
			? 'نوسازی تصاویر به نقطه پایدار رسید، اما برخی مواردی که ایمن قابل ترمیم یا حذف نبودند عمداً حفظ شدند.'
			: 'نوسازی تصاویر به نقطه پایدار رسید و تمام تصمیم های قابل انجام خودکار انجام شد. مورد نگه‌داشته‌شده یا خطای عملیاتی شناخته‌شده‌ای باقی نمانده است.';
		if ( $quarantined_queue > 0 || $subsize_quarantined ) {
			$message .= sprintf( ' %d تصویر در صف پس از Retryهای کافی قرنطینه شد%s؛ موارد ناامن حفظ شده اند و حذف نشده اند.', $quarantined_queue, $subsize_quarantined ? ' و برخی برش های WebP نیز برای این چرخه قابل تعمیر نبودند' : '' );
		}
		if ( $blocked > 0 || $errors > 0 ) {
			$message .= sprintf( ' در آخرین گذر Stage 7، %d پیوست به دلیل Safety Audit نگه داشته شد و %d خطای عملیاتی ثبت شد؛ این موارد عمدا بدون حذف باقی مانده اند.', $blocked, $errors );
		}
		if ( $orphan_failed > 0 ) {
			$message .= sprintf( ' پاک‌سازی orphan نیز %d خانواده ناموفق را بدون حذف نگه داشت تا یک چرخه آینده دوباره آن‌ها را ارزیابی کند.', $orphan_failed );
		}

		return array(
			'success'           => true,
			'status'            => 'completed',
			'step'              => 0,
			'needsContinuation' => false,
			'progressed'        => true,
			'message'           => $message,
		);
	}

	/**
	 * Reset workflow records for a new verified cycle without touching media.
	 *
	 * @return void
	 */
	private function reset_for_new_cycle() {
		if ( class_exists( 'Mobo_Core_Image_Refresh_Queue' ) ) {
			$queue = new Mobo_Core_Image_Refresh_Queue();
			$queue->reset( false );
		}

		if ( class_exists( 'Mobo_Core_Image_Refresh_Service' ) ) {
			$service = new Mobo_Core_Image_Refresh_Service();
			$service->reset_workflow_state( false );
		}

		if ( class_exists( 'Mobo_Core_Orphan_Image_Cleanup' ) ) {
			$cleanup = new Mobo_Core_Orphan_Image_Cleanup();
			$cleanup->reset( false );
		}

		Mobo_Core_Settings::update( self::OPTION_STARTED_AT, 0, false );
		Mobo_Core_Settings::update( self::OPTION_COMPLETED_AT, 0, false );
		Mobo_Core_Settings::delete( self::OPTION_SUBSIZE_RETRY_COUNT );
		Mobo_Core_Settings::delete( self::OPTION_SUBSIZE_RETRY_AT );
		Mobo_Core_Settings::delete( self::OPTION_SUBSIZE_QUARANTINED );
		Mobo_Core_Settings::delete( self::OPTION_REPAIR_RETRY_COUNT );
		Mobo_Core_Settings::delete( self::OPTION_REPAIR_RETRY_AT );
		Mobo_Core_Settings::delete( self::OPTION_PREFLIGHT_COMPLETED_AT );
		Mobo_Core_Settings::delete( self::OPTION_GENERATION_ID );
		Mobo_Core_Settings::delete( self::OPTION_GENERATION_STARTED_AT );
		Mobo_Core_Settings::delete( self::OPTION_GENERATION_STATS );
		Mobo_Core_Settings::delete( self::OPTION_DELETE_APPROVED );
		Mobo_Core_Settings::update( 'mobo_core_image_refresh_delete_old', '0', false );
		Mobo_Core_Settings::update( self::OPTION_DELETE_ORPHAN_APPROVED, '0', false );
	}

	/**
	 * Check minimum image-processing requirements without depending on admin UI.
	 *
	 * @return bool
	 */
	private function image_environment_ready( $allow_shared_worker = false ) {
		$this->last_environment_error = '';
		$shared_configured = $allow_shared_worker
			&& class_exists( 'Mobo_Core_Shared_Media' )
			&& ( method_exists( 'Mobo_Core_Shared_Media', 'is_configured' ) ? Mobo_Core_Shared_Media::is_configured() : Mobo_Core_Shared_Media::is_enabled() );
		if ( $shared_configured && ! Mobo_Core_Shared_Media::allow_download_fallback() ) {
			/* The central media worker owns WebP generation; WordPress only reads committed files.
			 * A transient mount outage is not permission to fall back to private uploads. */
			return Mobo_Core_Shared_Media::is_enabled()
				&& version_compare( get_bloginfo( 'version' ), '5.8', '>=' )
				&& version_compare( PHP_VERSION, '7.4', '>=' );
		}

		$uploads = wp_upload_dir();
		$writable = empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) && wp_is_writable( $uploads['basedir'] );
		if ( ! $writable ) {
			$this->last_environment_error = 'پوشه uploads برای نوشتن آماده نیست.';
		}

		if ( $writable && class_exists( 'Mobo_Core_Image_Storage' ) ) {
			$storage = Mobo_Core_Image_Storage::check();
			if ( empty( $storage['ready'] ) ) {
				$writable = false;
				$this->last_environment_error = sanitize_text_field( isset( $storage['message'] ) ? (string) $storage['message'] : 'فضای ذخیره‌سازی تصویر آماده نیست.' );
			}
		}
		$wp_webp = false;
		if ( function_exists( 'wp_image_editor_supports' ) ) {
			$wp_webp = wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
		} elseif ( function_exists( 'imagewebp' ) ) {
			$wp_webp = true;
		} elseif ( class_exists( 'Imagick' ) ) {
			try {
				$wp_webp = ! empty( Imagick::queryFormats( 'WEBP' ) );
			} catch ( Throwable $e ) {
				$wp_webp = false;
			}
		}

		return version_compare( get_bloginfo( 'version' ), '5.8', '>=' )
			&& version_compare( PHP_VERSION, '7.4', '>=' )
			&& $writable
			&& (bool) $wp_webp;
	}

	/**
	 * Return the concrete storage/editor failure captured by the latest preflight.
	 *
	 * @param string $fallback Generic fallback message.
	 * @return string
	 */
	private function image_environment_error( $fallback ) {
		return '' !== $this->last_environment_error
			? $this->last_environment_error
			: sanitize_text_field( (string) $fallback );
	}

	/**
	 * Read an array option safely.
	 *
	 * @param string $name Option name.
	 * @return array
	 */
	private function array_option( $name ) {
		$name = sanitize_key( (string) $name );
		$value = class_exists( 'Mobo_Core_Settings' )
			? Mobo_Core_Settings::get( $name, array() )
			: array();
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Hold a destructive stage until the administrator approves deletion for the
	 * current generation. The workflow stays enabled (cheap no-op ticks) and does
	 * not advance past the stage, so nothing is skipped or marked complete.
	 *
	 * @param int    $step Workflow step.
	 * @param string $what delete-old|delete-orphans.
	 * @param int    $count Actionable items waiting.
	 * @return array
	 */
	private function waiting_delete_approval( $step, $what, $count ) {
		return array(
			'success'           => true,
			'status'            => 'waiting-delete-approval',
			'step'              => absint( $step ),
			'waitingApproval'   => sanitize_key( (string) $what ),
			'waitingItems'      => absint( $count ),
			'needsContinuation' => false,
			'progressed'        => false,
			'message'           => sprintf(
				'%d مورد %s آماده است، اما حذف دائمی بدون تأیید صریح مدیر انجام نمی‌شود. پس از تهیه Backup، «تأیید حذف» را بزنید یا چرخه را متوقف کنید.',
				absint( $count ),
				'delete-orphans' === $what ? 'خانواده فایل یتیم' : 'پیوست قدیمی جایگزین‌شده'
			),
		);
	}

	/**
	 * Save compact automation result.
	 *
	 * @param array $result Result.
	 * @return array
	 */
	private function save_result( $result ) {
		$result = is_array( $result ) ? $result : array();
		$result['updatedAt'] = time();
		Mobo_Core_Settings::update( self::OPTION_LAST_RESULT, $result, false );
		return $result;
	}
}
