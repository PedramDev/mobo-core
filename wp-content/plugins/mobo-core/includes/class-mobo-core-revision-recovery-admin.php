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
		add_action( 'admin_post_mobo_core_price_holds', array( __CLASS__, 'handle_price_holds' ) );
	}

	/**
	 * Audit3 #1: approve (apply the new Source price) or keep (old price stays)
	 * held prices: one product, the selected ones, or every fleet-shaped hold.
	 *
	 * @param string $op  approve|keep.
	 * @param int[]  $ids Object ids.
	 * @return array{success:bool,message:string}
	 */
	public static function apply_price_hold_decision( $op, $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
		if ( empty( $ids ) || ! in_array( $op, array( 'approve', 'keep' ), true ) || ! class_exists( 'Mobo_Core_Product_Sync' ) ) {
			return array( 'success' => false, 'message' => 'هیچ محصولی انتخاب نشد.' );
		}
		$done   = 0;
		$failed = 0;
		$sync   = new Mobo_Core_Product_Sync();
		foreach ( $ids as $id ) {
			try {
				$ok = 'approve' === $op ? $sync->approve_price_hold( $id ) : Mobo_Core_Product_Sync::keep_price_hold( $id );
			} catch ( Throwable $e ) {
				$ok = false;
			}
			$ok ? $done++ : $failed++;
		}
		$verb = 'approve' === $op ? 'قیمت جدید منبع برای %d محصول اعمال شد' : 'قیمت قبلی %d محصول نگه داشته شد';
		return array(
			'success' => $done > 0,
			'message' => sprintf( $verb, $done ) . ( $failed > 0 ? sprintf( '؛ %d مورد ناموفق بود (جزئیات در گزارش مشکلات).', $failed ) : '.' ),
		);
	}

	public static function handle_price_holds() {
		self::guard( 'mobo_core_price_holds' );
		$op  = '';
		$ids = array();
		if ( isset( $_POST['row_action'] ) ) {
			$parts = explode( ':', sanitize_text_field( wp_unslash( $_POST['row_action'] ) ), 2 );
			$op    = sanitize_key( $parts[0] );
			$ids   = array( absint( isset( $parts[1] ) ? $parts[1] : 0 ) );
		} elseif ( isset( $_POST['fleet_action'] ) ) {
			$op = sanitize_key( wp_unslash( $_POST['fleet_action'] ) );
			foreach ( Mobo_Core_Product_Sync::price_holds( 2000 ) as $hold ) {
				if ( ! empty( $hold['fleet'] ) ) {
					$ids[] = absint( $hold['objectId'] );
				}
			}
		} else {
			$op  = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
			$ids = isset( $_POST['hold_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['hold_ids'] ) ) : array();
		}
		self::redirect( self::apply_price_hold_decision( $op, $ids ) );
	}

	/** Audit3 #1 (pure): human ratio label, e.g. "÷10" / "×10". @return string */
	public static function ratio_label( $previous, $incoming ) {
		$previous = (float) $previous;
		$incoming = (float) $incoming;
		if ( $previous <= 0 || $incoming <= 0 ) {
			return '-';
		}
		$ratio = $incoming / $previous;
		return $ratio >= 1 ? '×' . rtrim( rtrim( number_format( $ratio, 2, '.', '' ), '0' ), '.' ) : '÷' . rtrim( rtrim( number_format( 1 / $ratio, 2, '.', '' ), '0' ), '.' );
	}

	/** Audit3 #1: the held-prices section. */
	private static function render_price_holds() {
		if ( ! class_exists( 'Mobo_Core_Product_Sync' ) || ! method_exists( 'Mobo_Core_Product_Sync', 'price_holds' ) ) {
			return;
		}
		$holds = Mobo_Core_Product_Sync::price_holds( 500 );
		echo '<h2 id="mobo-price-holds">قیمت‌های نگه‌داشته‌شده</h2>';
		echo '<p>وقتی قیمت یک محصول در منبع ناگهان بیش از ۵ برابر بالا یا پایین می‌رود، یا قیمت تعداد زیادی محصول هم‌زمان با یک نسبت ثابت تغییر می‌کند (مثلاً اشتباه ریال/تومان)، افزونه قیمت جدید را اعمال نمی‌کند و قیمت قبلی را نگه می‌دارد. ارسال دوباره همان قیمت از منبع این حالت را آزاد نمی‌کند. اگر قیمت جدید درست است «تأیید قیمت جدید» را بزنید؛ اگر اشتباه است «نگه‌داشتن قیمت قبلی» را بزنید. اگر نگه‌داشتن قیمت قبلی به معنی فروش زیر قیمت تمام‌شده باشد، فروش آن محصول تا تصمیم شما بسته می‌ماند. اتصال دوباره و ثبت مجدد واحد پول منبع هم این حالت را آزاد می‌کند.</p>';
		if ( empty( $holds ) ) {
			echo '<p>موردی نیست.</p>';
			return;
		}
		$fleet = count( array_filter( $holds, function ( $h ) { return ! empty( $h['fleet'] ); } ) );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="mobo_core_price_holds">';
		wp_nonce_field( 'mobo_core_price_holds', 'mobo_core_nonce' );
		if ( $fleet > 0 ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( '%d قیمت به‌عنوان تغییر گروهی (هم‌زمان و با نسبت یکسان) نگه داشته شده است.', $fleet ) ) . ' ';
			echo '<button type="submit" class="button button-primary" name="fleet_action" value="approve">تأیید قیمت جدید برای همه تغییرات گروهی</button> ';
			echo '<button type="submit" class="button" name="fleet_action" value="keep">نگه‌داشتن قیمت قبلی برای همه تغییرات گروهی</button></p></div>';
		}
		echo '<table class="widefat striped"><thead><tr><th></th><th>محصول</th><th>قیمت قبلی منبع</th><th>قیمت جدید منبع</th><th>نسبت</th><th>قیمت فعلی فروشگاه</th><th>نوع</th><th>فروش</th><th>از</th><th>عملیات</th></tr></thead><tbody>';
		foreach ( $holds as $hold ) {
			$id      = absint( $hold['objectId'] );
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
			$parent  = $product && method_exists( $product, 'get_parent_id' ) ? absint( $product->get_parent_id() ) : 0;
			$title   = get_the_title( $parent > 0 ? $parent : $id ) . ( $parent > 0 ? ' — ' . ( $product ? $product->get_name() : '' ) : '' );
			echo '<tr><td><input type="checkbox" name="hold_ids[]" value="' . esc_attr( $id ) . '"></td>';
			echo '<td><a href="' . esc_url( (string) get_edit_post_link( $parent > 0 ? $parent : $id ) ) . '">' . esc_html( $title ) . '</a> (#' . esc_html( $id ) . ')</td>';
			echo '<td>' . esc_html( (string) $hold['previous'] ) . '</td><td>' . esc_html( (string) $hold['price'] ) . '</td>';
			echo '<td>' . esc_html( self::ratio_label( $hold['previous'], $hold['price'] ) ) . '</td>';
			echo '<td>' . esc_html( $product ? (string) $product->get_price( 'edit' ) : '-' ) . '</td>';
			echo '<td>' . ( ! empty( $hold['fleet'] ) ? 'تغییر گروهی' : 'جهش تکی' ) . ( ! empty( $hold['kept'] ) ? '، نگه‌داشته‌شده توسط مدیر' : '' ) . '</td>';
			echo '<td>' . ( ! empty( $hold['block'] ) ? 'بسته (زیر قیمت تمام‌شده)' : 'باز' ) . '</td>';
			echo '<td>' . esc_html( ! empty( $hold['at'] ) ? wp_date( 'Y-m-d H:i', absint( $hold['at'] ) ) : '-' ) . '</td><td>';
			echo '<button type="submit" class="button button-small button-primary" name="row_action" value="approve:' . esc_attr( $id ) . '">تأیید قیمت جدید</button> ';
			echo '<button type="submit" class="button button-small" name="row_action" value="keep:' . esc_attr( $id ) . '">نگه‌داشتن قیمت قبلی</button>';
			echo '</td></tr>';
		}
		echo '</tbody></table><p><select name="bulk_action"><option value="approve">تأیید قیمت جدید برای انتخاب‌شده‌ها</option><option value="keep">نگه‌داشتن قیمت قبلی برای انتخاب‌شده‌ها</option></select> ';
		echo '<button type="submit" class="button">اجرا</button></p></form>';
	}

	public static function register_page() {
		add_submenu_page(
			class_exists( 'Mobo_Core_Admin' ) ? Mobo_Core_Admin::MENU_SLUG : 'mobo-core',
			'بازیابی Revision محصولات ' . Mobo_Core_Source_Brand::name(),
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
			return array( 'success' => false, 'message' => sprintf( 'این محصول به %1$s متصل نیست (شناسه %1$s ندارد).', Mobo_Core_Source_Brand::name() ) );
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

		self::render_price_holds();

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
