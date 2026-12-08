<?php
/**
 * Data health from the Backend (10.34.99).
 *
 * The Backend operator sees the same data health table as the store admin and
 * can decide the «با تأیید مدیر» (class b) repairs remotely. Rules:
 *  - only class (b) detectors can be applied from the Backend; report-only (c)
 *    never, and automatic (a) repairs keep running by themselves;
 *  - an apply names the scan the operator looked at; when the site has scanned
 *    again since, the apply is refused (the operator must look at the new list);
 *  - every item is re-checked and backed up by the existing repair engine, and
 *    a batch can be undone (same engine as the local admin page);
 *  - the operator name is recorded in the batch history the store admin sees.
 * All routes use the Backend machine credential (xsec), like Sync/Repair.
 *
 * @package MoboCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mobo_Core_Data_Health_Remote {

	/** Rows per findings page (bounded). */
	const PAGE_MAX = 100;

	/** Seconds of work one remote request may do (the rest continues by cron/step). */
	const SLICE_SECONDS = 6.0;

	/** Prefix of a Backend actor in the batch history. */
	const ACTOR_PREFIX = 'backend:';

	/**
	 * Persian labels for finding reasons (shared with the local preview).
	 *
	 * @return array<string,string>
	 */
	public static function reason_labels() {
		return array(
			'duplicate_guid'                         => 'کپی با شناسه منبع یکسان؛ نسخه اصلی حفظ می‌شود',
			'duplicate_attribute_set'                => 'تنوع تکراری با ویژگی‌های یکسان؛ تنوع نگاشت‌شده حفظ می‌شود',
			'customer_catalog'                       => 'محصول خود فروشگاه؛ دست نمی‌خورد',
			'ambiguous_attribute_duplicates'         => 'مبهم: بیش از یک تنوع نگاشت‌شده؛ فقط گزارش',
			'no_authoritative_owner'                 => 'هیچ نسخه‌ای صاحب نگاشت نیست؛ فقط گزارش',
			'several_owners'                         => 'چند نسخه صاحب نگاشت‌اند؛ فقط گزارش',
			'parent_missing'                         => 'محصول مادر وجود ندارد',
			'parent_not_product'                     => 'والد این تنوع محصول نیست',
			'parent_in_trash'                        => 'محصول مادر در زباله‌دان است',
			'missing_post'                           => 'محصول حذف شده است',
			'wrong_post_type'                        => 'نوع پست نادرست',
			'product_type_missing'                   => 'نوع محصول تعیین نشده',
			'product_type_multiple'                  => 'چند نوع برای یک محصول',
			'variations_under_non_variable_parent'   => 'تنوع زیر محصول غیرمتغیر',
			'variable_without_published_variations'  => 'محصول متغیر بدون تنوع فعال',
			'unique_guid_without_map'                => 'شناسه یکتا بدون نگاشت',
			'title_question_marks'                   => 'عنوان خراب‌شده به «????»',
			'term_question_marks'                    => 'نام خراب‌شده به «????»',
			'success_time_inside_migration_window'   => 'زمان آخرین Sync در بازه Migration ثبت شده',
			'shared_physical_file'                   => 'فایل مشترک با پیوست دیگر',
			'product_missing'                        => 'محصول وجود ندارد',
			'processing_without_live_claim'          => 'گیرکرده در حالت «در حال پردازش»',
			'object_missing'                         => 'شیء وجود ندارد',
			'mobo_variation_in_stock_without_price'  => 'موجود ولی بدون قیمت',
			'mobo_product_in_trash'                  => 'محصول منبع در زباله‌دان',
			'migration_not_completed'                => 'Migration تمام نشده',
			'managed_stock_without_quantity'         => 'مدیریت موجودی بدون تعداد',
			'invalid_stock_status'                   => 'وضعیت موجودی نامعتبر',
			'lock_expired'                           => 'قفل منقضی‌شده',
			'legacy_residue_after_identity_fence'    => 'باقیمانده شناسه قدیمی',
			'duplicate_meta_rows'                    => 'ردیف‌های تکراری قیمت/موجودی/SKU',
			'custom_storage_not_ready'               => 'ذخیره‌سازی جدید آماده نیست',
			'covered_by_duplicate_detector'          => 'زیر «تکراری‌ها» حل می‌شود',
			'attribute_twin_needs_source'            => 'نیاز به داده منبع',
			'attachment_missing'                     => 'پیوست وجود ندارد',
		);
	}

	/**
	 * @param string $reason Reason key.
	 * @return string Persian label, the quarantine label, or the key itself.
	 */
	public static function reason_label( $reason ) {
		$reason = sanitize_key( (string) $reason );
		if ( '' === $reason ) {
			return '';
		}
		$labels = self::reason_labels();
		if ( isset( $labels[ $reason ] ) ) {
			return $labels[ $reason ];
		}
		if ( class_exists( 'Mobo_Core_Migration_Quarantine' ) && method_exists( 'Mobo_Core_Migration_Quarantine', 'reason_label' ) ) {
			return (string) Mobo_Core_Migration_Quarantine::reason_label( $reason );
		}
		return $reason;
	}

	/**
	 * @param string $actor Raw operator name from the Backend.
	 * @return string "backend:<name>" (bounded, plain text).
	 */
	public static function actor( $actor ) {
		$name = trim( sanitize_text_field( (string) $actor ) );
		if ( function_exists( 'mb_substr' ) ) {
			$name = mb_substr( $name, 0, 60 );
		} else {
			$name = substr( $name, 0, 60 );
		}
		return self::ACTOR_PREFIX . ( '' !== $name ? $name : 'operator' );
	}

	/**
	 * Pure gate for a Backend apply.
	 *
	 * @param array  $def        Detector definition (or empty when unknown).
	 * @param string $scan_id    Scan the operator looked at.
	 * @param array  $state      Current data health state.
	 * @return string '' when allowed, otherwise an error code.
	 */
	public static function apply_gate( array $def, $scan_id, array $state ) {
		if ( empty( $def ) ) {
			return 'unknown_detector';
		}
		if ( 'b' !== ( isset( $def['class'] ) ? $def['class'] : '' ) || '' === (string) ( isset( $def['action'] ) ? $def['action'] : '' ) ) {
			return 'not_admin_confirm';
		}
		if ( 'running' === ( isset( $state['status'] ) ? $state['status'] : '' ) ) {
			return 'scan_running';
		}
		$last = (string) ( isset( $state['lastCompleteScan'] ) ? $state['lastCompleteScan'] : '' );
		if ( '' === $last ) {
			return 'no_scan';
		}
		if ( '' === (string) $scan_id || ! hash_equals( $last, (string) $scan_id ) ) {
			return 'stale_scan';
		}
		return '';
	}

	/** @return array<string,string> Persian messages for apply_gate() codes. */
	public static function gate_messages() {
		return array(
			'unknown_detector'  => 'این مورد در این نسخه افزونه وجود ندارد.',
			'not_admin_confirm' => 'فقط موارد «با تأیید مدیر» از Backend قابل اعمال‌اند.',
			'scan_running'      => 'بررسی داده در حال اجراست؛ بعد از پایان آن فهرست تازه را ببینید.',
			'no_scan'           => 'هنوز بررسی کاملی انجام نشده است.',
			'stale_scan'        => 'سایت بعد از دیدن این فهرست دوباره بررسی شده است؛ فهرست تازه را ببینید و دوباره تأیید کنید.',
		);
	}

	/**
	 * Full table for the Backend: detectors with counts, open decisions, recent
	 * batches and the current job. Reads options plus one COUNT per class-(b)
	 * detector that has findings.
	 *
	 * @return array
	 */
	public static function overview() {
		$state   = Mobo_Core_Data_Health::get_state();
		$job     = Mobo_Core_Data_Health::get_job();
		$defs    = Mobo_Core_Data_Health_Detectors::definitions();
		$scan    = (string) $state['lastCompleteScan'];
		$running = 'running' === $state['status'];
		$classes = Mobo_Core_Data_Health_Admin::class_labels();
		$groups  = Mobo_Core_Data_Health_Admin::group_labels();
		$rows    = array();
		foreach ( $defs as $id => $def ) {
			$d     = isset( $state['detectors'][ $id ] ) && is_array( $state['detectors'][ $id ] ) ? $state['detectors'][ $id ] : null;
			$count = is_array( $d ) ? absint( $d['count'] ) : 0;
			$open  = 0;
			if ( ! $running && is_array( $d ) && 'b' === $def['class'] && $count > 0 && '' !== $scan ) {
				$open = Mobo_Core_Data_Health_Store::count_findings( $scan, $id, 'open', 'b' );
			}
			$rows[] = array(
				'id'         => (string) $id,
				'group'      => (string) $def['group'],
				'groupLabel' => isset( $groups[ $def['group'] ] ) ? $groups[ $def['group'] ] : (string) $def['group'],
				'class'      => (string) $def['class'],
				'classLabel' => isset( $classes[ $def['class'] ] ) ? $classes[ $def['class'] ] : (string) $def['class'],
				'risk'       => (string) $def['risk'],
				'label'      => (string) $def['label'],
				'fix'        => (string) $def['fix'],
				'scanned'    => is_array( $d ),
				'done'       => is_array( $d ) && ! empty( $d['done'] ),
				'count'      => $count,
				'groups'     => is_array( $d ) ? absint( $d['groups'] ) : 0,
				'reportOnly' => is_array( $d ) ? absint( isset( $d['byClass']['c'] ) ? $d['byClass']['c'] : 0 ) : 0,
				'open'       => $open,
				'error'      => is_array( $d ) ? (string) $d['error'] : '',
				'note'       => is_array( $d ) ? (string) $d['note'] : '',
			);
		}
		$batches = array();
		foreach ( array_slice( Mobo_Core_Data_Health::get_batches(), 0, 15 ) as $batch ) {
			$status    = isset( $batch['status'] ) ? (string) $batch['status'] : '';
			$applied   = absint( isset( $batch['applied'] ) ? $batch['applied'] : 0 );
			$batches[] = array(
				'id'        => (string) ( isset( $batch['id'] ) ? $batch['id'] : '' ),
				'type'      => (string) ( isset( $batch['type'] ) ? $batch['type'] : '' ),
				'actor'     => (string) ( isset( $batch['actor'] ) ? $batch['actor'] : '' ),
				'detectors' => array_values( array_map( 'strval', isset( $batch['detectors'] ) ? (array) $batch['detectors'] : array() ) ),
				'createdAt' => ! empty( $batch['createdAt'] ) ? gmdate( 'c', absint( $batch['createdAt'] ) ) : '',
				'status'    => $status,
				'applied'   => $applied,
				'undone'    => absint( isset( $batch['undone'] ) ? $batch['undone'] : 0 ),
				'conflicts' => absint( isset( $batch['conflicts'] ) ? $batch['conflicts'] : 0 ),
				'undoable'  => in_array( $status, array( 'applied', 'partially_undone', 'failed' ), true ) && $applied > 0,
			);
		}
		$summary = Mobo_Core_Data_Health::health_summary();
		return array(
			'version'        => 1,
			'scanId'         => $scan,
			'status'         => (string) $state['status'],
			'progressPct'    => absint( $summary['progressPct'] ),
			'lastCompleteAt' => (string) $summary['lastCompleteAt'],
			'blocked'        => Mobo_Core_Data_Health::repairs_blocked_reason(),
			'autoRepair'     => (bool) $summary['autoRepair'],
			'storageReady'   => (bool) $summary['storageReady'],
			'job'            => array(
				'type'      => (string) $job['type'],
				'status'    => (string) $job['status'],
				'batchId'   => (string) $job['batchId'],
				'applied'   => absint( $job['applied'] ),
				'undone'    => absint( $job['undone'] ),
				'skipped'   => absint( $job['skipped'] ),
				'failed'    => absint( $job['failed'] ),
				'conflicts' => absint( $job['conflicts'] ),
			),
			'detectors'      => $rows,
			'batches'        => $batches,
		);
	}

	/**
	 * One page of findings of the last complete scan, with object labels.
	 *
	 * @param string $detector Detector id.
	 * @param int    $after    Last finding id of the previous page.
	 * @param int    $limit    Page size.
	 * @return array|WP_Error
	 */
	public static function findings( $detector, $after, $limit ) {
		$detector = sanitize_key( (string) $detector );
		$defs     = Mobo_Core_Data_Health_Detectors::definitions();
		if ( ! isset( $defs[ $detector ] ) ) {
			return new WP_Error( 'mobo_core_data_health_unknown_detector', self::gate_messages()['unknown_detector'], array( 'status' => 404 ) );
		}
		$state = Mobo_Core_Data_Health::get_state();
		$scan  = (string) $state['lastCompleteScan'];
		$limit = max( 1, min( self::PAGE_MAX, absint( $limit ) ) );
		$rows  = '' === $scan ? array() : Mobo_Core_Data_Health_Store::findings_page( $scan, $detector, absint( $after ), $limit, '' );
		if ( false === $rows ) {
			return new WP_Error( 'mobo_core_data_health_store_unavailable', 'فهرست جزئیات در دسترس نیست (جدول نتایج ساخته نشده است).', array( 'status' => 503 ) );
		}
		$ids = array();
		foreach ( $rows as $row ) {
			$ids[] = absint( $row['object_id'] );
			$ids[] = absint( $row['canonical_id'] );
		}
		$ids = array_values( array_filter( array_unique( $ids ) ) );
		if ( ! empty( $ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, false );
		}
		$classes = Mobo_Core_Data_Health_Admin::class_labels();
		$out     = array();
		$last    = absint( $after );
		foreach ( $rows as $row ) {
			$last   = absint( $row['id'] );
			$detail = json_decode( (string) $row['detail'], true );
			$detail = is_array( $detail ) ? $detail : array();
			$reason = isset( $detail['reason'] ) ? sanitize_key( (string) $detail['reason'] ) : '';
			$out[]  = array(
				'id'          => $last,
				'object'      => self::object_info( absint( $row['object_id'] ), (string) $row['object_ref'] ),
				'canonical'   => absint( $row['canonical_id'] ) > 0 ? self::object_info( absint( $row['canonical_id'] ), '' ) : null,
				'reason'      => $reason,
				'reasonLabel' => self::reason_label( $reason ),
				'class'       => (string) $row['repair_class'],
				'classLabel'  => isset( $classes[ $row['repair_class'] ] ) ? $classes[ $row['repair_class'] ] : (string) $row['repair_class'],
				'status'      => (string) $row['status'],
			);
		}
		return array(
			'scanId'    => $scan,
			'detector'  => $detector,
			'label'     => (string) $defs[ $detector ]['label'],
			'fix'       => (string) $defs[ $detector ]['fix'],
			'class'     => (string) $defs[ $detector ]['class'],
			'open'      => ( 'b' === $defs[ $detector ]['class'] && '' !== $scan ) ? Mobo_Core_Data_Health_Store::count_findings( $scan, $detector, 'open', 'b' ) : 0,
			'items'     => $out,
			'nextAfter' => count( $rows ) >= $limit ? $last : 0,
		);
	}

	/**
	 * @param int    $id  Post id.
	 * @param string $ref Fallback reference (rows without a post).
	 * @return array
	 */
	private static function object_info( $id, $ref ) {
		$id   = absint( $id );
		$post = $id > 0 && function_exists( 'get_post' ) ? get_post( $id ) : null;
		if ( ! $post ) {
			return array( 'id' => $id, 'ref' => (string) $ref, 'exists' => false, 'title' => '', 'type' => '', 'status' => '', 'editUrl' => '' );
		}
		$title = function_exists( 'wp_html_excerpt' ) ? wp_html_excerpt( (string) $post->post_title, 90, '…' ) : (string) $post->post_title;
		$edit  = (int) ( 'product_variation' === $post->post_type ? $post->post_parent : $id );
		return array(
			'id'      => $id,
			'ref'     => (string) $ref,
			'exists'  => true,
			'title'   => $title,
			'type'    => (string) $post->post_type,
			'status'  => (string) $post->post_status,
			'editUrl' => $edit > 0 && function_exists( 'admin_url' ) ? admin_url( 'post.php?post=' . $edit . '&action=edit' ) : '',
		);
	}

	/**
	 * Apply one class-(b) detector of the scan the operator reviewed.
	 *
	 * @param string $detector Detector id.
	 * @param string $scan_id  Scan id shown to the operator.
	 * @param string $actor    Operator name.
	 * @return array|WP_Error
	 */
	public static function apply( $detector, $scan_id, $actor ) {
		$detector = sanitize_key( (string) $detector );
		$defs     = Mobo_Core_Data_Health_Detectors::definitions();
		$gate     = self::apply_gate( isset( $defs[ $detector ] ) ? $defs[ $detector ] : array(), sanitize_text_field( (string) $scan_id ), Mobo_Core_Data_Health::get_state() );
		if ( '' !== $gate ) {
			return new WP_Error( 'mobo_core_data_health_' . $gate, self::gate_messages()[ $gate ], array( 'status' => 409 ) );
		}
		$job = Mobo_Core_Data_Health::start_apply( array( $detector ), array( 'b' ), self::actor( $actor ) );
		if ( is_wp_error( $job ) ) {
			return new WP_Error( $job->get_error_code(), $job->get_error_message(), array( 'status' => 409 ) );
		}
		self::log( 'apply', array( 'detector' => $detector, 'actor' => self::actor( $actor ) ) );
		Mobo_Core_Data_Health::run_slice( self::SLICE_SECONDS );
		return self::overview();
	}

	/**
	 * Undo one batch.
	 *
	 * @param string $batch_id Batch.
	 * @param string $actor    Operator name.
	 * @return array|WP_Error
	 */
	public static function undo( $batch_id, $actor ) {
		$job = Mobo_Core_Data_Health::start_undo( sanitize_text_field( (string) $batch_id ), self::actor( $actor ) );
		if ( is_wp_error( $job ) ) {
			return new WP_Error( $job->get_error_code(), $job->get_error_message(), array( 'status' => 409 ) );
		}
		self::log( 'undo', array( 'batch' => sanitize_text_field( (string) $batch_id ), 'actor' => self::actor( $actor ) ) );
		Mobo_Core_Data_Health::run_slice( self::SLICE_SECONDS );
		return self::overview();
	}

	/**
	 * Start a fresh read-only scan («بررسی دوباره»).
	 *
	 * @param string $actor Operator name.
	 * @return array|WP_Error
	 */
	public static function scan( $actor ) {
		$state = Mobo_Core_Data_Health::start_scan( 'backend' );
		if ( is_wp_error( $state ) ) {
			return new WP_Error( $state->get_error_code(), $state->get_error_message(), array( 'status' => 409 ) );
		}
		self::log( 'scan', array( 'actor' => self::actor( $actor ) ) );
		Mobo_Core_Data_Health::run_slice( self::SLICE_SECONDS );
		return self::overview();
	}

	/**
	 * One bounded slice while the Backend page is open (like the local page).
	 *
	 * @return array
	 */
	public static function step() {
		Mobo_Core_Data_Health::run_slice( self::SLICE_SECONDS );
		return self::overview();
	}

	/**
	 * @param string $what    Action.
	 * @param array  $context Non-secret context.
	 * @return void
	 */
	private static function log( $what, array $context ) {
		if ( class_exists( 'Mobo_Core_Logger' ) ) {
			Mobo_Core_Logger::warning( 'Data health action from the Backend: ' . sanitize_key( (string) $what ), $context );
		}
	}
}
