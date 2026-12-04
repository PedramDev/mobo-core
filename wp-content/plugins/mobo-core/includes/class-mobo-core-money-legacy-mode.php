<?php
/**
 * 10.33.67 money compatibility for the adopted legacy Default Connection.
 *
 * 10.33.67 wrote the raw Source (Toman) price through the merchant's own price
 * rules whatever the WooCommerce currency was (IRT, IRR, IRHT, IRHR or a custom
 * code), multiplied only shipping amounts by 10 for IRR, and never blocked a
 * purchase because of the currency. 10.34.77 requires the store unit to equal the
 * signed Source unit, so after the forced update such stores either stopped
 * syncing prices and submitting orders, or (with a conversion preference) got
 * prices multiplied by 10 although many had already compensated with their own
 * markup (~900%).
 *
 * Safest carry-forward: when an install is upgraded from < 10.34 with a store
 * currency other than IRT, its Default Connection keeps exactly the 10.33.67
 * semantics (raw prices, shipping x10 only for IRR, no mismatch block) until the
 * administrator EXPLICITLY enables currency conversion. Nothing is re-priced by the
 * upgrade. The pass-through ends by itself when the WooCommerce currency changes
 * (then the 10.34.77 currency-change guard and Reprice apply), when the Source
 * contract is not Toman, or for any non-Default Connection.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Money_Legacy_Mode {

	const OPTION          = 'mobo_core_money_legacy_mode_v1';
	const SAVED_AT_OPTION = 'mobo_core_money_target_preference_saved_at';
	const LEGACY_SOURCE_UNIT = 'IRT';

	/** @return string Raw WooCommerce currency option, upper-case (WooCommerce may not be loaded yet). */
	public static function raw_store_currency() {
		return strtoupper( trim( (string) get_option( 'woocommerce_currency', '' ) ) );
	}

	/** @return array */
	public static function state() {
		$raw = get_option( self::OPTION, array() );
		return is_array( $raw ) ? $raw : array();
	}

	/** @return bool Whether this install was adopted with a non-IRT store currency. */
	public static function adopted() {
		$state = self::state();
		return isset( $state['storeCurrency'] ) && '' !== (string) $state['storeCurrency'];
	}

	/**
	 * Called by the migration on every pass of an upgrade (idempotent, once).
	 *
	 * @param string $previous_version Stored plugin DB version before this release.
	 * @return void
	 */
	public static function adopt_on_upgrade( $previous_version ) {
		$previous_version = trim( (string) $previous_version );
		if ( '' === $previous_version || version_compare( $previous_version, '10.34.0', '>=' ) ) {
			return;
		}
		/* The conversion preference did not exist in 10.33.x. A value without an
		 * explicit-save marker was materialized by an earlier pass of this same
		 * upgrade (old ensure_defaults) and must not count as an opt-in. */
		if ( false !== get_option( 'mobo_core_money_target_preference', false ) && false === get_option( self::SAVED_AT_OPTION, false ) ) {
			delete_option( 'mobo_core_money_target_preference' );
		}
		if ( false !== get_option( self::OPTION, false ) ) {
			return;
		}
		$currency = self::raw_store_currency();
		$unit     = class_exists( 'Mobo_Core_Money_Policy' ) ? Mobo_Core_Money_Policy::normalize_unit( $currency ) : $currency;
		$active   = '' !== $currency && self::LEGACY_SOURCE_UNIT !== $unit;
		update_option(
			self::OPTION,
			array(
				'active'        => $active,
				'storeCurrency' => $active ? $currency : '',
				'adoptedFrom'   => $previous_version,
				'adoptedAt'     => time(),
				'endedAt'       => 0,
				'endReason'     => '',
			),
			false
		);
	}

	/**
	 * Whether the 10.33.67 pass-through applies to this Connection row now.
	 *
	 * @param mixed $row Connection row.
	 * @return bool
	 */
	public static function covers_row( $row ) {
		$state = self::state();
		if ( empty( $state['active'] ) || '' === (string) ( $state['storeCurrency'] ?? '' ) ) {
			return false;
		}
		if ( ! is_array( $row ) || empty( $row['is_default'] ) || empty( $row['is_enabled'] ) ) {
			return false;
		}
		if ( ! class_exists( 'Mobo_Core_Money_Policy' ) || ! Mobo_Core_Money_Policy::connection_row_has_contract( $row )
			|| self::LEGACY_SOURCE_UNIT !== Mobo_Core_Money_Policy::normalize_unit( $row['money_unit'] ?? '' ) ) {
			return false;
		}
		return self::raw_store_currency() === (string) $state['storeCurrency'];
	}

	/** @return float 10.33.67 shipping multiplier (x10 only for IRR), old filter honored. */
	public static function shipping_multiplier() {
		$currency   = self::raw_store_currency();
		$unit       = class_exists( 'Mobo_Core_Money_Policy' ) ? Mobo_Core_Money_Policy::normalize_unit( $currency ) : $currency;
		$multiplier = 'IRR' === $unit ? 10.0 : 1.0;
		if ( function_exists( 'apply_filters' ) ) {
			$multiplier = (float) apply_filters( 'mobo_core_shipping_source_to_store_multiplier', $multiplier, $currency );
		}
		return is_finite( $multiplier ) && $multiplier > 0 ? $multiplier : 1.0;
	}

	/** The administrator explicitly enabled conversion: 10.34.77 semantics from now on. @return void */
	public static function end_by_admin( $reason ) {
		$state = self::state();
		if ( empty( $state ) || empty( $state['active'] ) ) {
			return;
		}
		$state['active']    = false;
		$state['endedAt']   = time();
		$state['endReason'] = sanitize_key( (string) $reason );
		update_option( self::OPTION, $state, false );
	}

	/** The administrator explicitly disabled conversion again: restore the 10.33.67 behavior if adopted. @return bool */
	public static function reactivate_by_admin() {
		$state = self::state();
		if ( empty( $state['storeCurrency'] ) ) {
			return false;
		}
		$state['active']    = true;
		$state['endedAt']   = 0;
		$state['endReason'] = '';
		update_option( self::OPTION, $state, false );
		return true;
	}

	/**
	 * Apply the "destination currency" part of a Connection-tab POST. The select
	 * alone is never saved: conversion changes prices, so it needs the explicit
	 * enable checkbox (with a browser confirmation) or the explicit disable box.
	 *
	 * @param array $post Unslashed POST.
	 * @return array{changed:bool,error:string,message:string}
	 */
	public static function apply_admin_post( array $post ) {
		$out    = array( 'changed' => false, 'error' => '', 'message' => '' );
		$enable = ! empty( $post['mobo_core_money_conversion_enable'] );
		$disable = ! empty( $post['mobo_core_money_conversion_disable'] );
		if ( $enable && $disable ) {
			$out['error'] = 'فعال‌سازی و غیرفعال‌سازی تبدیل ارز هم‌زمان انتخاب شده است؛ هیچ تنظیمی ذخیره نشد.';
			return $out;
		}
		if ( $enable ) {
			$preference = isset( $post['mobo_core_money_target_preference'] ) ? (string) $post['mobo_core_money_target_preference'] : '';
			if ( ! class_exists( 'Mobo_Core_Money_Target_Settings' ) || ! Mobo_Core_Money_Target_Settings::valid_preference( $preference ) ) {
				$out['error'] = 'ارز مقصد انتخاب‌شده معتبر نیست؛ هیچ تنظیمی ذخیره نشد.';
				return $out;
			}
			if ( class_exists( 'Mobo_Core_Settings' ) && method_exists( 'Mobo_Core_Settings', 'update' ) ) {
				Mobo_Core_Settings::update( Mobo_Core_Money_Target_Settings::OPTION, $preference, false );
			} else {
				update_option( Mobo_Core_Money_Target_Settings::OPTION, $preference, false );
			}
			if ( (string) get_option( Mobo_Core_Money_Target_Settings::OPTION, '' ) !== $preference ) {
				$out['error'] = 'ذخیره ارز مقصد تأیید نشد؛ قیمت‌ها تغییر نکردند.';
				return $out;
			}
			update_option( self::SAVED_AT_OPTION, time(), false );
			self::end_by_admin( 'conversion_enabled' );
			$out['changed'] = true;
			$out['message'] = 'تبدیل ارز فعال شد. برای اعمال روی قیمت‌های فعلی، Reprice را از ابتدا اجرا کنید.';
			return $out;
		}
		if ( $disable ) {
			if ( class_exists( 'Mobo_Core_Money_Target_Settings' ) ) {
				delete_option( Mobo_Core_Money_Target_Settings::OPTION );
			}
			delete_option( self::SAVED_AT_OPTION );
			$restored       = self::reactivate_by_admin();
			$out['changed'] = true;
			$out['message'] = $restored
				? 'تبدیل ارز غیرفعال شد؛ رفتار نسخه 10.33.67 (قیمت خام منبع، بدون تبدیل) دوباره برقرار است.'
				: 'تبدیل ارز غیرفعال شد. اگر واحد پول فروشگاه با منبع یکسان نباشد، همگام‌سازی قیمت و ثبت خودکار سفارش متوقف می‌ماند.';
		}
		return $out;
	}

	/** @return bool Whether an explicit admin opt-in to conversion exists. */
	public static function conversion_explicitly_enabled() {
		return false !== get_option( self::SAVED_AT_OPTION, false )
			&& class_exists( 'Mobo_Core_Money_Target_Settings' )
			&& null !== get_option( Mobo_Core_Money_Target_Settings::OPTION, null );
	}

	/** @return array Counts/flags only for the Backend. */
	public static function health_payload() {
		$state = self::state();
		return array(
			'adopted'             => self::adopted(),
			'active'              => ! empty( $state['active'] ),
			'storeCurrency'       => (string) ( $state['storeCurrency'] ?? '' ),
			'currentCurrency'     => self::raw_store_currency(),
			'adoptedFrom'         => (string) ( $state['adoptedFrom'] ?? '' ),
			'endReason'           => (string) ( $state['endReason'] ?? '' ),
			'conversionEnabled'   => self::conversion_explicitly_enabled(),
		);
	}

	/** @return void */
	public static function register_hooks() {
		add_action( 'admin_notices', array( __CLASS__, 'render_admin_notice' ) );
	}

	/**
	 * Persian notice whenever price sync or Mobo auto-ordering is stopped by the
	 * currency, plus a short info line on Mobo pages while the 10.33.67
	 * compatibility is active.
	 *
	 * @return void
	 */
	public static function render_admin_notice() {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) || ! class_exists( 'Mobo_Core_Money_Policy' ) || ! class_exists( 'Mobo_Core_Connection_Repository' ) ) {
			return;
		}
		foreach ( self::notices() as $notice ) {
			printf( '<div class="notice notice-%1$s"><p><strong>%2$s</strong> %3$s</p></div>', esc_attr( $notice['type'] ), esc_html( 'موبو:' ), esc_html( $notice['text'] ) );
		}
	}

	/**
	 * Notices to show (testable without output).
	 *
	 * @return array<int,array{type:string,text:string}>
	 */
	public static function notices() {
		$out = array();
		foreach ( Mobo_Core_Connection_Repository::list_enabled() as $row ) {
			$id     = absint( $row['id'] ?? 0 );
			$status = Mobo_Core_Money_Policy::compatibility_status( $id, true );
			$name   = '' !== (string) ( $row['display_name'] ?? '' ) ? (string) $row['display_name'] : 'اتصال #' . $id;
			$brand  = Mobo_Core_Source_Brand::from_row( $row );
			if ( ! empty( $status['legacyPassthrough'] ) ) {
				/* Neutral info: this is the 10.33.67 behaviour the store has been selling
				 * with. The store number always equals the number the Source API sends,
				 * so it is never a reason on its own to enable conversion (doing so on a
				 * store that already sells at correct prices would make them 10x wrong). */
				$out[] = array( 'type' => 'info', 'text' => sprintf( '%1$s: واحد پول فروشگاه «%2$s» و واحد اعلام‌شده‌ی منبع «%3$s» است. مثل نسخه 10.33.67، عدد قیمتی که منبع می‌فرستد بدون تبدیل به‌عنوان قیمت پایه در فروشگاه نوشته می‌شود و سفارش‌ها مثل قبل ارسال می‌شوند. برای اطمینان، قیمت یک محصول را در فروشگاه با قیمت همان محصول در پنل %4$s مقایسه کنید. اگر مطمئن نیستید، پیش از تغییر هر تنظیمی با پشتیبانی موبو تماس بگیرید.', $name, self::unit_label( (string) $status['storeUnit'] ), self::unit_label( (string) $status['sourceUnit'] ), $brand ) );
				continue;
			}
			if ( ! empty( $status['compatible'] ) || ! in_array( (string) $status['code'], array( 'money_unit_mismatch', 'store_money_unit_unknown' ), true ) ) {
				continue;
			}
			$store_label  = self::unit_label( '' !== (string) $status['storeUnit'] ? (string) $status['storeUnit'] : strtoupper( self::raw_store_currency() ) );
			$source_label = self::unit_label( (string) $status['sourceUnit'] );
			$pricing_ok   = ! is_wp_error( Mobo_Core_Money_Policy::pricing_conversion_context( $id ) );
			$out[] = array(
				'type' => 'error',
				'text' => $pricing_ok
					? sprintf( '%s: قیمت‌ها با تبدیل ارز (%s به %s) همگام می‌شوند، اما ثبت خودکار سفارش در منبع به‌دلیل یکسان نبودن واحد پول متوقف است.', $name, $source_label, $store_label )
					: sprintf( '%1$s: همگام‌سازی قیمت و ثبت خودکار سفارش در %5$s متوقف است، چون واحد پول فروشگاه (%2$s) با واحد منبع (%3$s) یکسان نیست. واحد پول WooCommerce را %4$s کنید یا در صفحه «اتصال و لایسنس» تبدیل ارز را صریحاً فعال کنید (قیمت‌ها تغییر می‌کنند؛ قواعد قیمت خود را بازبینی کنید).', $name, $store_label, $source_label, $source_label, $brand ),
			);
		}
		return $out;
	}

	/**
	 * Persian unit name (تومان/ریال …); an unknown code is returned as is.
	 *
	 * @param string $unit Unit code.
	 * @return string
	 */
	public static function unit_label( $unit ) {
		$unit   = strtoupper( trim( (string) $unit ) );
		$labels = array( 'IRT' => 'تومان', 'IRR' => 'ریال', 'IRHT' => 'هزار تومان', 'IRHR' => 'هزار ریال' );
		return isset( $labels[ $unit ] ) ? $labels[ $unit ] : $unit;
	}
}
