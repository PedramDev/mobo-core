<?php
/**
 * Admin page "بازیابی Revision": products the Revision fence skipped, Backend
 * resets, and new products stuck waiting for their Variants (R1). Per product the
 * admin can reset the Revision and ask the Backend for an authoritative full
 * snapshot ("resync"), or release a product stuck waiting for its Variants.
 *
 * All actions are local: they write the product's watermarks/flags and the open
 * full-snapshot request that the Backend reads on its next health pull.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Revision_Recovery_Admin {

	const PAGE_SLUG = 'mobo-core-revision-recovery';

	/** @var bool */
	private static $initialized = false;

	public static function init() {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ), 30 );
		add_action( 'admin_post_mobo_core_resync_product', array( __CLASS__, 'handle_resync' ) );
		add_action( 'admin_post_mobo_core_release_awaiting_product', array( __CLASS__, 'handle_release' ) );
	}

	public static function register_page() {
		add_submenu_page(
			class_exists( 'Mobo_Core_Admin' ) ? Mobo_Core_Admin::MENU_SLUG : 'mobo-core',
			'بازیابی Revision محصولات موبو',
			'بازیابی Revision',
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Reset one product's ordering watermarks (product + variations, all storages,
	 * Custom Storage fence included) and ask the Backend for an authoritative full
	 * snapshot of it. Nothing is deleted or hidden.
	 *
	 * @param int $product_id Local product ID.
	 * @return array{success:bool,message:string}
	 */
	public static function resync_product( $product_id ) {
		$product_id = absint( $product_id );
		$post       = $product_id > 0 ? get_post( $product_id ) : null;
		if ( ! $post || 'product' !== $post->post_type ) {
			return array( 'success' => false, 'message' => 'محصول پیدا نشد.' );
		}
		$guid = Mobo_Core_Revision_Recovery::product_guid( $product_id );
		if ( '' === $guid ) {
			return array( 'success' => false, 'message' => 'این محصول به موبو متصل نیست (شناسه موبو ندارد).' );
		}
		$ok = self::reset_watermarks( $product_id );
		Mobo_Core_Revision_Recovery::request_full_snapshot( $guid, $product_id, 'admin_resync' );
		return array(
			'success' => $ok,
			'message' => $ok
				? 'Revision محصول صفر شد و درخواست Snapshot کامل ثبت شد؛ Backend در بررسی سلامت بعدی (معمولاً چند دقیقه) محصول را کامل دوباره می‌فرستد.'
				: 'درخواست Snapshot کامل ثبت شد، اما صفر کردن Revision همه ردیف‌ها تأیید نشد؛ Snapshot کامل Backend همچنان اعمال می‌شود.',
		);
	}

	/** @return bool */
	public static function reset_watermarks( $product_id ) {
		$product_id = absint( $product_id );
		$ok         = true;
		$ids        = array( $product_id );
		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product && method_exists( $product, 'get_children' ) ) {
				$ids = array_merge( $ids, array_map( 'absint', (array) $product->get_children() ) );
			}
		}
		Mobo_Core_Revision_Recovery::allow_regression();
		try {
			foreach ( $ids as $id ) {
				$keys = $id === $product_id
					? array( '_mobo_product_seen_revision', '_mobo_product_applied_revision', '_mobo_variant_seen_revision', '_mobo_variant_applied_revision' )
					: array( '_mobo_variant_seen_revision', '_mobo_variant_applied_revision' );
				foreach ( $keys as $key ) {
					if ( '' === (string) get_post_meta( $id, $key, true ) ) {
						continue;
					}
					update_post_meta( $id, $key, '0' );
					wp_cache_delete( $id, 'post_meta' );
					$ok = $ok && 0 === absint( get_post_meta( $id, $key, true ) );
				}
				foreach ( array( '_mobo_product_seen_event_version', '_mobo_product_applied_event_version', '_mobo_variant_seen_event_version', '_mobo_variant_applied_event_version' ) as $key ) {
					if ( '' !== (string) get_post_meta( $id, $key, true ) ) {
						delete_post_meta( $id, $key );
					}
				}
			}
		} finally {
			Mobo_Core_Revision_Recovery::end_regression();
		}
		return $ok;
	}

	/**
	 * Release a product stuck "awaiting Variants" (R1). Stock is restored only when
	 * the product already has a purchasable topology; otherwise it stays out of
	 * stock until its Variants arrive (money-safe). A full snapshot is requested too.
	 *
	 * @return array{success:bool,message:string}
	 */
	public static function release_awaiting( $product_id ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 || ! class_exists( 'Mobo_Core_Source_Visibility' ) ) {
			return array( 'success' => false, 'message' => 'محصول پیدا نشد.' );
		}
		$released = Mobo_Core_Source_Visibility::release_awaiting_variants( $product_id );
		$guid     = Mobo_Core_Revision_Recovery::product_guid( $product_id );
		if ( '' !== $guid ) {
			Mobo_Core_Revision_Recovery::request_full_snapshot( $guid, $product_id, 'admin_release_awaiting' );
		}
		return array(
			'success' => (bool) $released,
			'message' => $released
				? 'محصول از حالت «در انتظار تنوع‌ها» خارج شد. اگر تنوع قابل فروش نداشته باشد ناموجود می‌ماند تا Snapshot کامل برسد.'
				: 'این محصول در حالت «در انتظار تنوع‌ها» نبود.',
		);
	}

	public static function handle_resync() {
		self::guard( 'mobo_core_resync_product' );
		$result = self::resync_product( isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0 );
		self::redirect( $result );
	}

	public static function handle_release() {
		self::guard( 'mobo_core_release_awaiting_product' );
		$result = self::release_awaiting( isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0 );
		self::redirect( $result );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'شما دسترسی لازم را ندارید.', 'mobo-core' ) );
		}
		check_admin_referer( $action, 'mobo_core_nonce' );
	}

	private static function redirect( $result ) {
		$url = add_query_arg(
			array(
				'page'         => self::PAGE_SLUG,
				'mobo_message' => rawurlencode( sanitize_text_field( (string) $result['message'] ) ),
				'mobo_type'    => ! empty( $result['success'] ) ? 'success' : 'error',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	private static function button( $action, $product_id, $label ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action, 'mobo_core_nonce' );
		echo '<input type="hidden" name="product_id" value="' . esc_attr( absint( $product_id ) ) . '">';
		submit_button( $label, 'secondary small', '', false );
		echo '</form> ';
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$health = Mobo_Core_Revision_Recovery::health_payload();
		$labels = array(
			'stale'     => 'رد شده به‌خاطر Revision قدیمی؛ Snapshot کامل درخواست شد',
			'reset'     => 'ریست Backend تشخیص داده و اعمال شد',
			'recovering'=> 'بخش محصول اعمال شد؛ در انتظار تنوع‌ها',
			'recovered' => 'با Snapshot معتبر بازیابی شد',
			'failed'    => 'خطای نهایی؛ Snapshot کامل درخواست شد',
		);
		echo '<div class="wrap" dir="rtl"><h1>بازیابی Revision محصولات</h1>';
		if ( isset( $_GET['mobo_message'] ) ) {
			$type = isset( $_GET['mobo_type'] ) && 'error' === $_GET['mobo_type'] ? 'error' : 'success';
			echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( sanitize_text_field( rawurldecode( wp_unslash( $_GET['mobo_message'] ) ) ) ) . '</p></div>';
		}
		echo '<p>اگر محصولی با وجود تغییر در منبع به‌روز نمی‌شود، «همگام‌سازی دوباره» Revision آن را صفر می‌کند و از Backend یک Snapshot کامل معتبر می‌خواهد. هیچ داده‌ای حذف یا مخفی نمی‌شود.</p>';
		$t = $health['totals'];
		printf(
			'<p>رد شده: %d &nbsp;|&nbsp; ریست Backend: %d &nbsp;|&nbsp; ریست Revision: %d &nbsp;|&nbsp; خطای نهایی: %d &nbsp;|&nbsp; محصولات در انتظار تنوع: %d</p>',
			absint( $t['staleSkipped'] ),
			absint( $t['backendResets'] ),
			absint( $t['watermarkResets'] ),
			absint( $t['terminalFailures'] ),
			absint( $health['awaitingVariants'] )
		);

		echo '<h2>محصولات در انتظار تنوع‌ها بیش از ۳۰ دقیقه</h2>';
		if ( empty( $health['awaitingVariantsTimedOut'] ) ) {
			echo '<p>موردی نیست.</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>محصول</th><th>از</th><th>عملیات</th></tr></thead><tbody>';
			foreach ( $health['awaitingVariantsTimedOut'] as $row ) {
				$id = absint( $row['productId'] );
				echo '<tr><td>' . esc_html( get_the_title( $id ) ) . ' (#' . esc_html( $id ) . ')</td><td>' . esc_html( $row['since'] ) . '</td><td>';
				self::button( 'mobo_core_resync_product', $id, 'همگام‌سازی دوباره' );
				self::button( 'mobo_core_release_awaiting_product', $id, 'آزادسازی' );
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h2>محصولات با مشکل Revision</h2>';
		if ( empty( $health['products'] ) ) {
			echo '<p>موردی نیست.</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>محصول</th><th>وضعیت</th><th>Revision رسیده</th><th>Revision سایت</th><th>Revision اعمال‌شده</th><th>دفعات رد</th><th>عملیات</th></tr></thead><tbody>';
			foreach ( $health['products'] as $row ) {
				$id = absint( $row['productId'] );
				$state = isset( $labels[ $row['state'] ] ) ? $labels[ $row['state'] ] : $row['state'];
				echo '<tr><td>' . ( $id > 0 ? esc_html( get_the_title( $id ) ) . ' (#' . esc_html( $id ) . ')' : esc_html( $row['productGuid'] ) ) . '</td>';
				echo '<td>' . esc_html( $state ) . '</td><td>' . esc_html( $row['incomingRevision'] ) . '</td><td>' . esc_html( $row['siteWatermark'] ) . '</td><td>' . esc_html( $row['appliedRevision'] ) . '</td><td>' . esc_html( $row['staleSkips'] ) . '</td><td>';
				if ( $id > 0 ) {
					self::button( 'mobo_core_resync_product', $id, 'همگام‌سازی دوباره' );
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}
}
