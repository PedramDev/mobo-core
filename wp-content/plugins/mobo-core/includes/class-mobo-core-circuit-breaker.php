<?php
/**
 * Cross-request failure isolation for runner stages.
 *
 * Circuit state is derived from the bounded runtime diagnostics option and is
 * persisted only as part of that same once-per-request diagnostics write.
 * Critical webhook/order lanes degrade instead of being fully skipped.
 *
 * PHP 7.4 compatible.
 *
 * @package MoboCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Circuit_Breaker {

	const BASE_COOLDOWN_SECONDS = 60;
	const MAX_COOLDOWN_SECONDS  = 900;

	/** Build circuit state for the current request. */
	public static function build_profile() {
		$diagnostics = Mobo_Core_Settings::get( 'mobo_core_runtime_diagnostics', array() );
		$diagnostics = is_array( $diagnostics ) ? $diagnostics : array();
		$stages      = isset( $diagnostics['stages'] ) && is_array( $diagnostics['stages'] ) ? $diagnostics['stages'] : array();
		$previous    = isset( $diagnostics['circuitBreakers'] ) && is_array( $diagnostics['circuitBreakers'] ) ? $diagnostics['circuitBreakers'] : array();
		$previous_stages = isset( $previous['stages'] ) && is_array( $previous['stages'] ) ? $previous['stages'] : array();
		$now = time();

		$tracked = array(
			'webhookQueue', 'orderSubmissions', 'parentFinalize', 'imageQueue',
			'imageRefreshQueue', 'productSync', 'repriceQueue',
			'recategorizeQueue', 'cacheWarmup', 'maintenance',
		);
		$result = array(
			'generatedAt' => $now,
			'openCount'   => 0,
			'halfOpenCount' => 0,
			'stages'      => array(),
		);

		foreach ( $tracked as $stage ) {
			$metric = isset( $stages[ $stage ] ) && is_array( $stages[ $stage ] ) ? $stages[ $stage ] : array();
			$old    = isset( $previous_stages[ $stage ] ) && is_array( $previous_stages[ $stage ] ) ? $previous_stages[ $stage ] : array();
			$failure_streak = absint( isset( $metric['failureStreak'] ) ? $metric['failureStreak'] : 0 );
			$fail_permille  = absint( isset( $metric['ewmaFailPermille'] ) ? $metric['ewmaFailPermille'] : ( isset( $metric['recentFailPermille'] ) ? $metric['recentFailPermille'] : 0 ) );
			$processed      = absint( isset( $metric['processed'] ) ? $metric['processed'] : 0 );
			$last_failure   = absint( isset( $metric['lastFailureAt'] ) ? $metric['lastFailureAt'] : 0 );
			$old_state      = isset( $old['state'] ) ? sanitize_key( (string) $old['state'] ) : 'closed';
			$open_count     = absint( isset( $old['openCount'] ) ? $old['openCount'] : 0 );
			$open_until     = absint( isset( $old['openUntil'] ) ? $old['openUntil'] : 0 );
			$critical       = in_array( $stage, array( 'webhookQueue', 'orderSubmissions' ), true );

			// A switched-off feature lane never runs, so its old failure streak
			// would otherwise stay "open" until the 24h diagnostics window rolls.
			if ( self::lane_feature_disabled( $stage ) ) {
				$failure_streak = 0;
				$fail_permille  = 0;
				$old_state      = 'closed';
				$open_count     = 0;
				$open_until     = 0;
			}

			$trip = $failure_streak >= 3 || ( $processed >= 3 && $fail_permille >= 600 );
			$state = 'closed';
			$reason = 'healthy';

			if ( in_array( $old_state, array( 'open', 'degraded' ), true ) && $open_until > $now ) {
				$state  = $critical ? 'degraded' : 'open';
				$reason = 'cooldown-active';
			} elseif ( in_array( $old_state, array( 'open', 'degraded' ), true ) && $open_until > 0 && $open_until <= $now ) {
				$state  = 'half-open';
				$reason = 'probe-after-cooldown';
			} elseif ( $trip ) {
				$open_count++;
				$cooldown = min( self::MAX_COOLDOWN_SECONDS, self::BASE_COOLDOWN_SECONDS * (int) pow( 2, min( 4, max( 0, $open_count - 1 ) ) ) );
				$open_until = $now + $cooldown;
				$state  = $critical ? 'degraded' : 'open';
				$reason = $failure_streak >= 3 ? 'failure-streak' : 'high-failure-rate';
			} elseif ( 'half-open' === $old_state && $failure_streak > 0 && $last_failure > 0 ) {
				$open_count++;
				$cooldown = min( self::MAX_COOLDOWN_SECONDS, self::BASE_COOLDOWN_SECONDS * (int) pow( 2, min( 4, max( 0, $open_count - 1 ) ) ) );
				$open_until = $now + $cooldown;
				$state  = $critical ? 'degraded' : 'open';
				$reason = 'half-open-probe-failed';
			} else {
				$open_until = 0;
				if ( 0 === $failure_streak && $fail_permille < 100 ) {
					$open_count = 0;
				}
			}

			if ( 'open' === $state || 'degraded' === $state ) {
				$result['openCount']++;
			} elseif ( 'half-open' === $state ) {
				$result['halfOpenCount']++;
			}

			$result['stages'][ $stage ] = array(
				'state'              => $state,
				'reason'             => $reason,
				'critical'           => $critical,
				'openCount'          => $open_count,
				'openUntil'          => $open_until,
				'failureStreak'      => $failure_streak,
				'failurePermille'    => $fail_permille,
				'lastFailureAt'      => $last_failure,
			);
		}

		return $result;
	}

	/** Lanes whose failure can delay sales, orders, prices or stock. */
	public static function sales_lanes() {
		return array( 'webhookQueue', 'orderSubmissions', 'parentFinalize', 'productSync', 'repriceQueue' );
	}

	/** Whether a stage is a sales lane (counted as critical in the admin). */
	public static function is_sales_lane( $stage ) {
		return in_array( (string) $stage, self::sales_lanes(), true );
	}

	/** Whether an optional (non-sales) lane is switched off by its own setting. */
	public static function lane_feature_disabled( $stage ) {
		if ( 'cacheWarmup' === $stage && class_exists( 'Mobo_Core_Settings' ) && method_exists( 'Mobo_Core_Settings', 'enabled' ) ) {
			return ! Mobo_Core_Settings::enabled( 'mobo_core_cache_warmup_enabled', '0' );
		}
		return false;
	}

	/** Persian owner-facing name of a lane. */
	public static function lane_label( $stage ) {
		$brand  = Mobo_Core_Source_Brand::name();
		$labels = array(
			'webhookQueue'      => 'صف وب‌هوک (به‌روزرسانی از ' . $brand . ')',
			'orderSubmissions'  => 'ثبت سفارش در ' . $brand,
			'parentFinalize'    => 'تکمیل محصولات متغیر',
			'productSync'       => 'همگام‌سازی محصولات',
			'repriceQueue'      => 'به‌روزرسانی قیمت‌ها',
			'imageQueue'        => 'صف تصاویر',
			'imageRefreshQueue' => 'نوسازی تصاویر',
			'recategorizeQueue' => 'دسته‌بندی دوباره',
			'cacheWarmup'       => 'گرم‌کردن کش',
			'maintenance'       => 'نگهداری دوره‌ای',
		);
		$stage = (string) $stage;
		return isset( $labels[ $stage ] ) ? $labels[ $stage ] : $stage;
	}

	/** Persian label of a circuit state. */
	public static function state_label( $state ) {
		$labels = array(
			'closed'    => 'عادی',
			'open'      => 'موقتاً متوقف',
			'degraded'  => 'با ظرفیت کم',
			'half-open' => 'در حال آزمایش دوباره',
		);
		$state = (string) $state;
		return isset( $labels[ $state ] ) ? $labels[ $state ] : $state;
	}

	/** Persian label of a circuit reason. */
	public static function reason_label( $reason ) {
		$labels = array(
			'healthy'                => 'سالم',
			'cooldown-active'        => 'در زمان استراحت پس از خطاهای پیاپی',
			'probe-after-cooldown'   => 'آزمایش دوباره پس از استراحت',
			'failure-streak'         => 'چند اجرای پیاپی ناموفق',
			'high-failure-rate'      => 'نرخ خطای بالا',
			'half-open-probe-failed' => 'آزمایش دوباره ناموفق بود',
		);
		$reason = (string) $reason;
		return isset( $labels[ $reason ] ) ? $labels[ $reason ] : 'نامشخص';
	}

	/**
	 * Split a stored profile into sales and non-critical counts (display only).
	 *
	 * @return array{salesOpen:int,salesHalfOpen:int,otherOpen:int,otherHalfOpen:int}
	 */
	public static function summarize( $profile ) {
		$profile = is_array( $profile ) ? $profile : array();
		$stages  = isset( $profile['stages'] ) && is_array( $profile['stages'] ) ? $profile['stages'] : array();
		$out     = array( 'salesOpen' => 0, 'salesHalfOpen' => 0, 'otherOpen' => 0, 'otherHalfOpen' => 0 );
		foreach ( $stages as $stage => $item ) {
			$state  = is_array( $item ) && isset( $item['state'] ) ? (string) $item['state'] : 'closed';
			$prefix = self::is_sales_lane( $stage ) ? 'sales' : 'other';
			if ( 'open' === $state || 'degraded' === $state ) {
				$out[ $prefix . 'Open' ]++;
			} elseif ( 'half-open' === $state ) {
				$out[ $prefix . 'HalfOpen' ]++;
			}
		}
		return $out;
	}

	/** Whether a non-critical stage must be skipped in this request. */
	public static function should_skip( $profile, $stage ) {
		$profile = is_array( $profile ) ? $profile : array();
		$item = isset( $profile['stages'][ $stage ] ) && is_array( $profile['stages'][ $stage ] ) ? $profile['stages'][ $stage ] : array();
		return 'open' === ( isset( $item['state'] ) ? sanitize_key( (string) $item['state'] ) : 'closed' );
	}

	/** Whether the stage should run as a single conservative probe. */
	public static function is_probe( $profile, $stage ) {
		$profile = is_array( $profile ) ? $profile : array();
		$item = isset( $profile['stages'][ $stage ] ) && is_array( $profile['stages'][ $stage ] ) ? $profile['stages'][ $stage ] : array();
		return 'half-open' === ( isset( $item['state'] ) ? sanitize_key( (string) $item['state'] ) : 'closed' );
	}

	/** Critical lanes in degraded state keep running with reduced capacity. */
	public static function is_degraded( $profile, $stage ) {
		$profile = is_array( $profile ) ? $profile : array();
		$item = isset( $profile['stages'][ $stage ] ) && is_array( $profile['stages'][ $stage ] ) ? $profile['stages'][ $stage ] : array();
		return 'degraded' === ( isset( $item['state'] ) ? sanitize_key( (string) $item['state'] ) : 'closed' );
	}
}
