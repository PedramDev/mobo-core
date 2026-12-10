<?php
/**
 * "دفتر سود" admin tab: read-only view of the immutable revenue ledger.
 *
 * Shows the same numbers the Portal reads (Mobo_Core_Revenue_Ledger::get_summary)
 * plus a newest-first list of ledger records. Nothing here writes or recalculates
 * a record; amounts are the frozen values stored when each order was completed.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Revenue_Admin {

	/** Records per list page. */
	const PER_PAGE = 25;

	/**
	 * Render the tab.
	 *
	 * @param int    $connection_id Selected Connection (0 = whole installation).
	 * @param string $base_url      Tab URL (keeps the selected Connection).
	 * @param string $brand         Source brand name for texts.
	 * @return void
	 */
	public static function render_tab( $connection_id, $base_url, $brand = 'منبع' ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! class_exists( 'Mobo_Core_Revenue_Ledger' ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( 'دفتر سود در این نسخه در دسترس نیست.' ) . '</p></div>';
			return;
		}

		// Read-only list cursor; no state is changed by this request.
		$before = isset( $_GET['before'] ) ? absint( wp_unslash( $_GET['before'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$ledger  = new Mobo_Core_Revenue_Ledger();
		$summary = $ledger->get_summary( absint( $connection_id ) );
		$list    = $ledger->list_records( absint( $connection_id ), $before, self::PER_PAGE );

		self::render_intro( $brand );
		self::render_summary( $summary );
		self::render_list( $list, $before, $base_url, $summary );
	}

	/**
	 * @param string $brand Brand.
	 * @return void
	 */
	private static function render_intro( $brand ) {
		?>
		<div class="mobo-card mobo-ux-intro-card">
			<div class="mobo-admin-card-heading">
				<div>
					<h2 class="mobo-admin-section-title">دفتر سود سفارش‌های <?php echo esc_html( $brand ); ?></h2>
					<p>برای هر سفارشی که «تکمیل‌شده» شود، سود آن یک بار حساب و ثبت می‌شود و دیگر تغییر نمی‌کند؛ حتی اگر بعداً قیمت‌ها در <?php echo esc_html( $brand ); ?> یا فروشگاه عوض شوند.</p>
				</div>
			</div>
			<ul class="mobo-profit-rules">
				<li><strong>سود ناخالص</strong> = مبلغ کالاها در سفارش مشتری (بعد از تخفیف، بدون مالیات) منهای قیمت خرید همان کالاها از <?php echo esc_html( $brand ); ?> در زمان ثبت سفارش.</li>
				<li>هزینه‌ی ارسال، مالیات، کارمزد درگاه و هزینه‌های دیگر در این حساب نیستند.</li>
				<li>فقط سفارش‌هایی ثبت می‌شوند که همه‌ی کالاهایشان از یک منبع است و با موفقیت در <?php echo esc_html( $brand ); ?> خریده شده‌اند. سفارش‌های ترکیبی یا دستی اینجا نیستند.</li>
			</ul>
		</div>
		<?php
	}

	/**
	 * @param array $summary Summary from the ledger.
	 * @return void
	 */
	private static function render_summary( $summary ) {
		$status = (string) ( $summary['summaryStatus'] ?? 'complete' );
		$last30 = is_array( $summary['last30Days'] ?? null ) ? $summary['last30Days'] : array();
		$all    = is_array( $summary['allTime'] ?? null ) ? $summary['allTime'] : array();
		$legacy = is_array( $summary['legacyUnconverted'] ?? null ) ? $summary['legacyUnconverted'] : array();

		if ( 'partial-building' === $status ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( 'جمع‌ها هنوز کامل محاسبه نشده‌اند و عددهای زیر فقط بخشی از سفارش‌ها را نشان می‌دهند. چند ثانیه بعد صفحه را دوباره باز کنید.' ) . '</p></div>';
		} elseif ( 'stale-rebuilding' === $status ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( 'جمع‌ها در حال به‌روزرسانی‌اند؛ عددهای زیر آخرین محاسبه‌ی کامل هستند.' ) . '</p></div>';
		}

		if ( empty( $all ) ) {
			?>
			<div class="mobo-card mobo-ux-primary-card">
				<h2 class="mobo-admin-section-title">هنوز سودی ثبت نشده است</h2>
				<p>اولین رکورد وقتی ثبت می‌شود که یک سفارش منبع‌یار با موفقیت در منبع خریده شود و بعد وضعیتش در ووکامرس «تکمیل‌شده» شود.</p>
			</div>
			<?php
		} else {
			self::render_period( '۳۰ روز گذشته', $last30, 'در ۳۰ روز گذشته سفارش تکمیل‌شده‌ای ثبت نشده است.' );
			self::render_period( 'از ابتدا تا امروز', $all, '' );
		}

		$legacy_count = absint( $legacy['recordCount'] ?? 0 );
		if ( $legacy_count > 0 ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				sprintf(
					'%s سفارش قدیمی پیش از اصلاح تبدیل واحد پول (ریال/تومان) ثبت شده‌اند و سودشان قابل اتکا نیست؛ این سفارش‌ها در جمع‌های بالا حساب نشده‌اند و در فهرست با برچسب مشخص شده‌اند.',
					self::num( $legacy_count )
				)
			) . '</p></div>';
		}

		$excluded_count = absint( $summary['excludedAfterCompletion']['recordCount'] ?? 0 );
		if ( $excluded_count > 0 ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html(
				sprintf(
					'%s سفارش بعد از تکمیل مسترد یا لغو شده‌اند و در جمع‌های بالا حساب نشده‌اند. اگر وضعیتشان دوباره «تکمیل‌شده» شود، دوباره حساب می‌شوند.',
					self::num( $excluded_count )
				)
			) . '</p></div>';
		}
	}

	/**
	 * One period card; one row of boxes per currency.
	 *
	 * @param string $title Period title.
	 * @param array  $rows  Finalized per-currency aggregates.
	 * @param string $empty Text when the period has no record ('' = hide card).
	 * @return void
	 */
	private static function render_period( $title, $rows, $empty ) {
		if ( empty( $rows ) && '' === $empty ) {
			return;
		}
		?>
		<div class="mobo-card mobo-ux-primary-card">
			<h2 class="mobo-admin-section-title"><?php echo esc_html( $title ); ?></h2>
			<?php if ( empty( $rows ) ) : ?>
				<p><?php echo esc_html( $empty ); ?></p>
			<?php endif; ?>
			<?php foreach ( $rows as $row ) : ?>
				<?php
				$currency = (string) ( $row['currency'] ?? '' );
				$profit   = (float) ( $row['grossProfit'] ?? 0 );
				?>
				<div class="mobo-ux-summary-grid mobo-ux-summary-grid--5 mobo-profit-grid">
					<?php self::box( 'سفارش', self::num( absint( $row['orderCount'] ?? 0 ) ) ); ?>
					<?php self::box( 'فروش کالا', self::money( $row['customerSales'] ?? 0, $currency ) ); ?>
					<?php self::box( 'خرید از منبع', self::money( $row['moboCost'] ?? 0, $currency ) ); ?>
					<?php self::box( 'سود ناخالص', self::money( $profit, $currency ), $profit < 0 ? 'is-loss' : 'is-profit' ); ?>
					<?php self::box( 'حاشیه سود', self::percent( $row['grossMarginPercent'] ?? 0 ) ); ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Newest-first ledger list with an "older" cursor link.
	 *
	 * @param array  $list     list_records() result.
	 * @param int    $before   Current cursor (0 = newest page).
	 * @param string $base_url Tab URL.
	 * @param array  $summary  Summary (for the total count).
	 * @return void
	 */
	private static function render_list( $list, $before, $base_url, $summary ) {
		$records = is_array( $list['records'] ?? null ) ? $list['records'] : array();
		$next    = absint( $list['nextBefore'] ?? 0 );
		if ( empty( $records ) && 0 === $before && empty( $list['error'] ) ) {
			return;
		}
		?>
		<div class="mobo-card mobo-ux-primary-card">
			<div class="mobo-admin-card-heading">
				<div>
					<h2 class="mobo-admin-section-title">سفارش‌ها</h2>
					<p>جدیدترین سفارش‌ها اول. مبلغ‌ها همان عددهایی هستند که هنگام تکمیل سفارش ثبت شدند.</p>
				</div>
			</div>
			<?php if ( ! empty( $list['error'] ) ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( 'خواندن فهرست سفارش‌ها از پایگاه داده ناموفق بود. صفحه را دوباره باز کنید.' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! empty( $records ) ) : ?>
				<div class="mobo-table-wrap">
					<table class="widefat striped mobo-profit-table">
						<thead>
							<tr>
								<th scope="col">سفارش</th>
								<th scope="col">تاریخ تکمیل</th>
								<th scope="col">تعداد کالا</th>
								<th scope="col">فروش کالا</th>
								<th scope="col">خرید از منبع</th>
								<th scope="col">سود ناخالص</th>
								<th scope="col">حاشیه</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $records as $r ) : ?>
								<?php self::render_row( $r ); ?>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php else : ?>
				<p><?php echo esc_html( 'سفارش قدیمی‌تری در دفتر نیست.' ); ?></p>
			<?php endif; ?>
			<div class="mobo-ux-pagination">
				<span><?php echo esc_html( sprintf( 'مجموع: %s سفارش', self::num( absint( $summary['recordCount'] ?? 0 ) + absint( $summary['legacyUnconverted']['recordCount'] ?? 0 ) + absint( $summary['excludedAfterCompletion']['recordCount'] ?? 0 ) ) ) ); ?></span>
				<div>
					<?php if ( $before > 0 ) : ?>
						<a class="button" href="<?php echo esc_url( $base_url ); ?>">جدیدترین‌ها</a>
					<?php endif; ?>
					<?php if ( $next > 0 ) : ?>
						<a class="button" href="<?php echo esc_url( add_query_arg( 'before', $next, $base_url ) ); ?>">سفارش‌های قدیمی‌تر</a>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * @param array $r Public ledger record.
	 * @return void
	 */
	private static function render_row( $r ) {
		$order_id = absint( $r['orderId'] ?? 0 );
		$currency = (string) ( $r['currency'] ?? '' );
		$profit   = (float) ( $r['grossProfit'] ?? 0 );
		$status   = sanitize_key( (string) ( $r['orderStatus'] ?? '' ) );
		$legacy   = ! empty( $r['legacyUnconverted'] );
		$excluded = class_exists( 'Mobo_Core_Revenue_Ledger' ) && method_exists( 'Mobo_Core_Revenue_Ledger', 'status_excluded' ) && Mobo_Core_Revenue_Ledger::status_excluded( $status );
		?>
		<tr>
			<td>
				<a href="<?php echo esc_url( self::order_url( $order_id ) ); ?>">#<?php echo esc_html( (string) $order_id ); ?></a>
				<?php if ( '' !== $status && 'completed' !== $status ) : ?>
					<span class="mobo-admin-badge mobo-admin-badge--warning" title="<?php echo esc_attr( $excluded ? 'سفارش بعد از تکمیل مسترد یا لغو شده؛ در جمع‌ها حساب نمی‌شود.' : 'وضعیت سفارش بعد از ثبت سود تغییر کرده است؛ سود همان عدد زمان تکمیل است.' ); ?>"><?php echo esc_html( self::status_label( $status ) ); ?></span>
				<?php endif; ?>
				<?php if ( $legacy ) : ?>
					<span class="mobo-admin-badge mobo-admin-badge--danger" title="<?php echo esc_attr( 'پیش از اصلاح تبدیل ریال/تومان ثبت شده؛ در جمع‌ها حساب نمی‌شود.' ); ?>">سود نامعتبر</span>
				<?php endif; ?>
			</td>
			<td><?php echo esc_html( self::date_label( (string) ( $r['orderCompletedAt'] ?? '' ) ) ); ?></td>
			<td><?php echo esc_html( self::num( $r['quantity'] ?? 0, 0 ) ); ?></td>
			<td><?php echo esc_html( self::money( $r['customerSales'] ?? 0, $currency ) ); ?></td>
			<td><?php echo esc_html( self::money( $r['moboCost'] ?? 0, $currency ) ); ?></td>
			<td class="<?php echo esc_attr( $legacy || $excluded ? 'is-legacy' : ( $profit < 0 ? 'is-loss' : 'is-profit' ) ); ?>"><?php echo esc_html( self::money( $profit, $currency ) ); ?></td>
			<td><?php echo esc_html( self::percent( $r['grossMarginPercent'] ?? 0 ) ); ?></td>
		</tr>
		<?php
	}

	/* =====================================================================
	 * Formatting helpers (public static so tests can check them directly).
	 * =================================================================== */

	/**
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $class Extra class.
	 * @return void
	 */
	private static function box( $label, $value, $class = '' ) {
		?>
		<div class="mobo-status-box <?php echo esc_attr( $class ); ?>"><span><?php echo esc_html( $label ); ?></span><strong><?php echo esc_html( (string) $value ); ?></strong></div>
		<?php
	}

	/**
	 * Money with the order currency's Persian unit name.
	 *
	 * @param mixed  $amount   Amount.
	 * @param string $currency ISO-like code stored on the record.
	 * @return string
	 */
	public static function money( $amount, $currency ) {
		$amount   = (float) $amount;
		$currency = strtoupper( trim( (string) $currency ) );
		$units    = array(
			'IRT'  => 'تومان',
			'IRR'  => 'ریال',
			'IRHT' => 'هزار تومان',
			'IRHR' => 'هزار ریال',
		);
		$unit     = isset( $units[ $currency ] ) ? $units[ $currency ] : ( '' !== $currency && '-' !== $currency ? $currency : '' );
		$decimals = isset( $units[ $currency ] ) ? 0 : 2;
		$text     = self::num( abs( $amount ), $decimals );
		$sign     = $amount < 0 && '' !== preg_replace( '/[^1-9]/', '', $text ) ? '−' : '';
		return trim( $sign . $text . ' ' . $unit );
	}

	/**
	 * @param mixed $value Percent value.
	 * @return string
	 */
	public static function percent( $value ) {
		return self::num( (float) $value, 1 ) . '٪';
	}

	/**
	 * @param mixed $value    Number.
	 * @param int   $decimals Decimals.
	 * @return string
	 */
	public static function num( $value, $decimals = 0 ) {
		$value = round( (float) $value, $decimals );
		return function_exists( 'number_format_i18n' ) ? number_format_i18n( $value, $decimals ) : number_format( $value, $decimals );
	}

	/**
	 * @param string $iso ISO-8601 date stored on the record.
	 * @return string
	 */
	public static function date_label( $iso ) {
		$ts = '' !== $iso ? strtotime( $iso ) : false;
		if ( false === $ts || $ts <= 0 ) {
			return '—';
		}
		if ( class_exists( 'Mobo_Core_Iran_Date' ) ) {
			return Mobo_Core_Iran_Date::format( 'Y/m/d H:i', $ts );
		}
		return function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i', $ts ) : gmdate( 'Y-m-d H:i', $ts );
	}

	/**
	 * @param string $status Order status without the wc- prefix.
	 * @return string
	 */
	private static function status_label( $status ) {
		if ( function_exists( 'wc_get_order_status_name' ) ) {
			return (string) wc_get_order_status_name( $status );
		}
		return $status;
	}

	/**
	 * Order edit screen for both order stores.
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	private static function order_url( $order_id ) {
		$util = '\\Automattic\\WooCommerce\\Utilities\\OrderUtil';
		if ( class_exists( $util ) && method_exists( $util, 'get_order_admin_edit_url' ) ) {
			return (string) call_user_func( array( $util, 'get_order_admin_edit_url' ), absint( $order_id ) );
		}
		return admin_url( 'post.php?post=' . absint( $order_id ) . '&action=edit' );
	}
}
