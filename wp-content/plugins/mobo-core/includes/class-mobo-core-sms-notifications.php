<?php
/**
 * Mobo order-type SMS notifications through Persian WooCommerce SMS.
 *
 * This class does not implement SMS gateways itself. It delegates sending to
 * Persian WooCommerce SMS via PWSMS()->send_sms(), so the active gateway and
 * pattern support remain owned by that plugin.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mobo_Core_SMS_Notifications {

	const META_SENT_PREFIX  = '_mobo_core_sms_notification_sent_';
	const META_FENCE_PREFIX = '_mobo_core_sms_notification_fence_';

	/**
	 * Bootstrap hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'handle_checkout_order_processed' ), 99, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'handle_store_api_checkout_order_processed' ), 99, 1 );
	}

	/**
	 * Classic checkout hook.
	 *
	 * @param int      $order_id Order ID.
	 * @param array    $posted_data Posted checkout data.
	 * @param WC_Order $order Order object.
	 * @return void
	 */
	public function handle_checkout_order_processed( $order_id, $posted_data = array(), $order = null ) {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}

		$this->maybe_send_for_order( $order );
	}

	/**
	 * Block checkout hook.
	 *
	 * @param WC_Order $order Order object.
	 * @return void
	 */
	public function handle_store_api_checkout_order_processed( $order ) {
		$this->maybe_send_for_order( $order );
	}

	/**
	 * Send configured notification once for the order type.
	 *
	 * @param WC_Order|false $order Order.
	 * @return bool|WP_Error
	 */
	public function maybe_send_for_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_sms_invalid_order', 'Invalid WooCommerce order.' );
		}

		if ( ! Mobo_Core_Settings::enabled( 'mobo_core_sms_notifications_enabled', '0' ) ) {
			return false;
		}

		$order_id  = absint( $order->get_id() );
		$lock_name = 'order_sms_' . $order_id;
		$lock      = class_exists( 'Mobo_Core_Lock' ) ? Mobo_Core_Lock::acquire( $lock_name, 180 ) : 'no-lock';

		if ( false === $lock ) {
			/* Another checkout hook/request owns the one-shot decision for this order. */
			return false;
		}

		try {
			/*
			 * Re-read after taking the lease so a parallel Classic/Blocks hook cannot
			 * make the sent-meta check against a stale WC_Order object.
			 */
			$fresh_order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
			if ( $fresh_order instanceof WC_Order ) {
				$order = $fresh_order;
			}

			$scenario = $this->classify_order( $order );
			$config   = $this->get_scenario_config( $scenario );

			if ( empty( $config['enabled'] ) ) {
				return false;
			}

			$sent_meta_key  = self::META_SENT_PREFIX . $scenario;
			$fence_meta_key = self::META_FENCE_PREFIX . $scenario;
			if ( $order->get_meta( $sent_meta_key ) ) {
				return false;
			}
			if ( $order->get_meta( $fence_meta_key ) ) {
				/* A previous attempt crossed (or was about to cross) the remote side-effect
				 * boundary. Never auto-replay an order SMS whose durable outcome is not
				 * provably clean. */
				return false;
			}

			$client = $this->get_pwsms_client();
			if ( is_wp_error( $client ) ) {
				$this->add_order_note( $order, 'ارسال پیامک سفارش انجام نشد؛ پیکربندی درگاه در دسترس نیست [' . substr( sanitize_key( (string) $client->get_error_code() ), 0, 64 ) . '].' );
				return $client;
			}

			$recipients = $this->normalize_recipients( $config['recipients'], $order, $client );
			$template   = trim( (string) $config['template'] );

			if ( empty( $recipients ) ) {
				$this->add_order_note( $order, 'ارسال پیامک سفارش انجام نشد: برای نوع سفارش «' . $this->get_scenario_label( $scenario, $order ) . '» شماره گیرنده معتبر تنظیم نشده است.' );
				return new WP_Error( 'mobo_core_sms_empty_recipients', 'SMS recipients are empty or invalid after normalization.' );
			}

			if ( '' === $template ) {
				$this->add_order_note( $order, 'ارسال پیامک سفارش انجام نشد: برای نوع سفارش «' . $this->get_scenario_label( $scenario, $order ) . '» متن/الگوی پیامک تنظیم نشده است.' );
				return new WP_Error( 'mobo_core_sms_empty_template', 'SMS template is empty.' );
			}

			$message = $this->render_template( $template, $order, $scenario, $client );
			if ( is_wp_error( $message ) ) {
				$this->add_order_note( $order, 'ارسال پیامک سفارش انجام نشد؛ آماده‌سازی متن ناموفق بود [' . substr( sanitize_key( (string) $message->get_error_code() ), 0, 64 ) . '].' );
				return $message;
			}
			if ( '' === trim( $message ) ) {
				$this->add_order_note( $order, 'ارسال پیامک سفارش انجام نشد: خروجی متن/الگوی پیامک خالی شد.' );
				return new WP_Error( 'mobo_core_sms_empty_message', 'Rendered SMS message is empty.' );
			}

			/* Persist a replay fence before the gateway call. A local persistence failure
			 * means no remote SMS side effect is allowed. */
			try {
				$order->update_meta_data( $fence_meta_key, current_time( 'mysql' ) );
				$order->save();
				$fence_check = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
				if ( ! $fence_check instanceof WC_Order || ! $fence_check->get_meta( $fence_meta_key ) ) {
					return new WP_Error( 'mobo_core_sms_fence_write_failed', 'SMS was not sent because the durable order replay fence could not be verified.' );
				}
				$order = $fence_check;
			} catch ( Throwable $e ) {
				return new WP_Error( 'mobo_core_sms_fence_write_exception', 'SMS was not sent because the durable order replay fence could not be stored.' );
			}

			$send = $this->dispatch_sms( $client, $recipients, $message, $order->get_id(), 'mobo_core_sms_send_failed' );
			if ( is_wp_error( $send ) ) {
				$this->add_order_note( $order, 'ارسال پیامک سفارش ناموفق/نامطمئن بود؛ تکرار خودکار متوقف شد [' . substr( sanitize_key( (string) $send->get_error_code() ), 0, 64 ) . '].' );
				return $send;
			}

			try {
				$order->update_meta_data( $sent_meta_key, current_time( 'mysql' ) );
				$order->delete_meta_data( $fence_meta_key );
				$order->save();
			} catch ( Throwable $e ) {
				/* The already-persisted fence intentionally remains in storage. */
				return new WP_Error( 'mobo_core_sms_success_commit_uncertain', 'SMS gateway accepted the request, but the final sent marker could not be committed. Automatic replay remains blocked.' );
			}
			$this->add_order_note( $order, 'پیامک برای نوع سفارش «' . $this->get_scenario_label( $scenario, $order ) . '» به این شماره ها توسط درگاه پذیرفته شد: ' . implode( ', ', $recipients ) );
			return true;
		} finally {
			if ( class_exists( 'Mobo_Core_Lock' ) && 'no-lock' !== $lock ) {
				Mobo_Core_Lock::release( $lock_name, $lock );
			}
		}
	}

	/**
	 * Scenario labels.
	 *
	 * @return array
	 */
	public function get_scenarios( $brand = '' ) {
		/* 10.34.87 (owner decision): labels name the Source brand. */
		$brand = trim( (string) $brand );
		if ( '' === $brand ) {
			$brand = class_exists( 'Mobo_Core_Source_Brand' ) ? Mobo_Core_Source_Brand::name() : 'منبع';
		}
		return array(
			'non_mobo'  => 'سفارش بدون محصول ' . $brand,
			'mobo_only' => 'سفارش فقط محصولات ' . $brand,
			'mixed'     => 'سفارش ترکیبی ' . $brand . ' و سایر محصولات',
		);
	}

	/**
	 * Get scenario label.
	 *
	 * @param string $scenario Scenario.
	 * @return string
	 */
	public function get_scenario_label( $scenario, $order = null ) {
		$scenarios = $this->get_scenarios( $order instanceof WC_Order ? $this->order_brand( $order ) : '' );
		return isset( $scenarios[ $scenario ] ) ? $scenarios[ $scenario ] : (string) $scenario;
	}

	/**
	 * Brand of the Source that owns the order's Source items (from the identity
	 * captured at checkout); the neutral word when they belong to several Sources.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function order_brand( $order ) {
		if ( ! class_exists( 'Mobo_Core_Source_Brand' ) ) {
			return 'منبع';
		}
		$ids = array();
		if ( $order instanceof WC_Order && method_exists( $order, 'get_items' ) ) {
			foreach ( $order->get_items( 'line_item' ) as $line_item ) {
				if ( ! $line_item instanceof WC_Order_Item_Product || 'yes' !== (string) $line_item->get_meta( '_mobo_identity_is_mobo', true ) ) {
					continue;
				}
				$id = absint( $line_item->get_meta( '_mobo_identity_connection_id', true ) );
				if ( $id > 0 ) {
					$ids[ $id ] = true;
				}
			}
		}
		if ( count( $ids ) > 1 ) {
			return Mobo_Core_Source_Brand::FALLBACK;
		}
		return Mobo_Core_Source_Brand::name( 1 === count( $ids ) ? (int) key( $ids ) : 0 );
	}

	/**
	 * Read one scenario config.
	 *
	 * @param string $scenario Scenario.
	 * @return array
	 */
	public function get_scenario_config( $scenario ) {
		$scenario = $this->sanitize_scenario( $scenario );

		return array(
			'enabled'    => Mobo_Core_Settings::enabled( 'mobo_core_sms_' . $scenario . '_enabled', '0' ),
			'recipients' => (string) Mobo_Core_Settings::get( 'mobo_core_sms_' . $scenario . '_recipients', '' ),
			'template'   => (string) Mobo_Core_Settings::get( 'mobo_core_sms_' . $scenario . '_template', '' ),
		);
	}

	/**
	 * Classify order by Mobo product presence.
	 *
	 * @param WC_Order $order Order.
	 * @return string non_mobo|mobo_only|mixed
	 */
	public function classify_order( $order ) {
		$mobo = 0;
		$non  = 0;

		if ( ! $order instanceof WC_Order || ! method_exists( $order, 'get_items' ) ) {
			return 'non_mobo';
		}

		foreach ( $order->get_items( 'line_item' ) as $line_item ) {
			if ( ! $line_item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product      = $line_item->get_product();
			$product_id   = absint( $line_item->get_product_id() );
			$variation_id = absint( $line_item->get_variation_id() );

			if ( $this->is_mobo_product( $product, $product_id, $variation_id ) ) {
				$mobo++;
			} else {
				$non++;
			}
		}

		if ( $mobo > 0 && $non > 0 ) {
			return 'mixed';
		}

		if ( $mobo > 0 ) {
			return 'mobo_only';
		}

		return 'non_mobo';
	}

	/**
	 * Detect product imported/synced from Mobo.
	 *
	 * @param WC_Product|false $product Product.
	 * @param int              $product_id Parent product ID.
	 * @param int              $variation_id Variation ID.
	 * @return bool
	 */
	private function is_mobo_product( $product, $product_id, $variation_id ) {
	return Mobo_Core_Product_Identity_Policy::is_mobo_product( $product, $product_id, $variation_id );
}

	/**
	 * Send the dedicated one-shot Mobo wallet low-balance alert.
	 *
	 * This alert is configured independently from order-type notifications so a
	 * store can disable customer/order SMS while still monitoring its Mobo wallet.
	 *
	 * @param int|float $balance Current Mobo wallet balance.
	 * @param int|float $threshold Configured low-balance threshold.
	 * @param int       $order_id WooCommerce order that triggered the balance check.
	 * @return true|WP_Error
	 */
	public function send_wallet_balance_alert( $balance, $threshold, $order_id = 0 ) {
		$client = $this->get_pwsms_client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}

		$recipients = $this->normalize_recipients( (string) Mobo_Core_Settings::get( 'mobo_core_wallet_alert_recipients', '' ), null, $client );
		$template   = trim( (string) Mobo_Core_Settings::get( 'mobo_core_wallet_alert_template', '' ) );

		if ( empty( $recipients ) ) {
			return new WP_Error( 'mobo_core_wallet_sms_empty_recipients', 'No valid Mobo wallet alert recipient remains after mobile normalization/validation.' );
		}

		if ( '' === $template ) {
			return new WP_Error( 'mobo_core_wallet_sms_empty_template', 'Mobo wallet alert template is empty.' );
		}

		$message = $template;
		$order = $order_id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : false;
		if ( $order instanceof WC_Order && method_exists( $client, 'replace_short_codes' ) ) {
			try {
				$status  = method_exists( $order, 'get_status' ) ? $order->get_status() : 'created';
				$message = $client->replace_short_codes( $message, $status, $order );
			} catch ( Throwable $e ) {
				return new WP_Error( 'mobo_core_wallet_sms_template_exception', 'Persian WooCommerce SMS shortcode rendering failed.' );
			}
		}

		$custom_tags = array(
			'{mobo_wallet_balance}'             => (string) $balance,
			'{mobo_wallet_balance_formatted}'   => number_format_i18n( (float) $balance, 0 ),
			'{mobo_wallet_threshold}'           => (string) $threshold,
			'{mobo_wallet_threshold_formatted}' => number_format_i18n( (float) $threshold, 0 ),
			'{site_name}'                       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'{site_url}'                        => home_url( '/' ),
		);

		$message = str_ireplace( array_keys( $custom_tags ), array_values( $custom_tags ), $message );
		if ( '' === trim( $message ) ) {
			return new WP_Error( 'mobo_core_wallet_sms_empty_message', 'Rendered Mobo wallet alert message is empty.' );
		}

		return $this->dispatch_sms( $client, $recipients, $message, absint( $order_id ), 'mobo_core_wallet_sms_send_failed' );
	}

	/**
	 * Render template through PWSMS shortcodes plus Mobo-specific placeholders.
	 *
	 * @param string   $template Template.
	 * @param WC_Order $order Order.
	 * @param string   $scenario Scenario.
	 * @return string|WP_Error
	 */
	private function render_template( $template, $order, $scenario, $client = null ) {
		$message = $template;
		$status  = method_exists( $order, 'get_status' ) ? $order->get_status() : 'created';

		if ( is_object( $client ) && method_exists( $client, 'replace_short_codes' ) ) {
			try {
				$message = $client->replace_short_codes( $message, $status, $order );
			} catch ( Throwable $e ) {
				return new WP_Error( 'mobo_core_sms_template_exception', 'Persian WooCommerce SMS shortcode rendering failed.' );
			}
		}

		$counts = $this->count_mobo_and_non_mobo_items( $order );
		$custom_tags = array(
			'{mobo_order_type}'       => $scenario,
			'{mobo_order_type_label}' => $this->get_scenario_label( $scenario, $order ),
			'{mobo_items_count}'      => (string) $counts['mobo'],
			'{non_mobo_items_count}'  => (string) $counts['non'],
		);

		return str_ireplace( array_keys( $custom_tags ), array_values( $custom_tags ), $message );
	}

	/**
	 * Count Mobo/non-Mobo line items.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function count_mobo_and_non_mobo_items( $order ) {
		$counts = array( 'mobo' => 0, 'non' => 0 );
		if ( ! $order instanceof WC_Order ) {
			return $counts;
		}

		foreach ( $order->get_items( 'line_item' ) as $line_item ) {
			if ( ! $line_item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product      = $line_item->get_product();
			$product_id   = absint( $line_item->get_product_id() );
			$variation_id = absint( $line_item->get_variation_id() );
			if ( $this->is_mobo_product( $product, $product_id, $variation_id ) ) {
				$counts['mobo']++;
			} else {
				$counts['non']++;
			}
		}

		return $counts;
	}

	/**
	 * Normalize recipients; supports static numbers and {customer_mobile}.
	 *
	 * @param string   $raw Raw recipients.
	 * @param WC_Order|null $order Order.
	 * @param object|null   $client PWSMS helper.
	 * @return array
	 */
	private function normalize_recipients( $raw, $order, $client = null ) {
		/* The billing phone is normalized BEFORE substitution: "0912 345 6789",
		 * "+98 912-345-6789" or Persian digits used to be split on whitespace into
		 * invalid pieces and the customer got no SMS. */
		$customer = $this->normalize_mobile_number( $this->get_order_billing_phone( $order ) );
		$raw = str_ireplace(
			array( '{customer_mobile}', '{billing_phone}', '{phone}', '{mobile}' ),
			array( $customer, $customer, $customer, $customer ),
			(string) $raw
		);

		$valid = array();

		foreach ( self::split_recipient_candidates( $raw ) as $part ) {
			$mobile = $this->normalize_mobile_number( (string) $part );
			if ( '' === $mobile ) {
				continue;
			}

			$is_valid = false;
			if ( is_object( $client ) && method_exists( $client, 'validate_mobile' ) ) {
				try {
					$validated = $client->validate_mobile( $mobile );
					$is_valid = ! is_wp_error( $validated ) && (bool) $validated;
				} catch ( Throwable $e ) {
					// A broken validator must not fatal the checkout/wallet hook. Fall back to a bounded format check.
					$is_valid = $this->is_plausible_mobile_number( $mobile );
				}
			} else {
				$is_valid = $this->is_plausible_mobile_number( $mobile );
			}

			if ( $is_valid ) {
				$valid[] = $mobile;
			}
		}

		return array_values( array_unique( $valid ) );
	}

	/**
	 * Resolve the Persian WooCommerce SMS helper without allowing third-party
	 * bootstrap exceptions to escape into checkout or the wallet-order hook.
	 *
	 * @return object|WP_Error
	 */
	private function get_pwsms_client() {
		if ( ! function_exists( 'PWSMS' ) ) {
			return new WP_Error( 'mobo_core_sms_pwsms_missing', 'Persian WooCommerce SMS is not active or PWSMS() is unavailable.' );
		}

		try {
			$client = PWSMS();
		} catch ( Throwable $e ) {
			return new WP_Error( 'mobo_core_sms_pwsms_bootstrap_exception', 'Persian WooCommerce SMS bootstrap failed.' );
		}

		if ( ! is_object( $client ) || ! method_exists( $client, 'send_sms' ) ) {
			return new WP_Error( 'mobo_core_sms_pwsms_missing', 'Persian WooCommerce SMS send_sms() API is unavailable.' );
		}

		return $client;
	}

	/**
	 * Dispatch through PWSMS with a stable error contract across gateways.
	 *
	 * @param object $client PWSMS helper.
	 * @param array  $recipients Normalized recipients.
	 * @param string $message Message/template payload.
	 * @param int    $post_id Order/post context.
	 * @param string $error_code WP_Error code on failure.
	 * @return true|WP_Error
	 */
	private function dispatch_sms( $client, $recipients, $message, $post_id, $error_code ) {
		try {
			$result = $client->send_sms(
				array(
					'type'    => 4,
					'post_id' => absint( $post_id ),
					'mobile'  => array_values( $recipients ),
					'message' => (string) $message,
				)
			);
		} catch ( Throwable $e ) {
			return new WP_Error( $error_code . '_exception', 'SMS gateway threw an exception; delivery outcome is unverified.' );
		}

		if ( is_wp_error( $result ) ) {
			return new WP_Error( $error_code, 'SMS gateway returned an error; delivery outcome is unverified.' );
		}

		if ( $this->is_successful_send_result( $result ) ) {
			return true;
		}

		return new WP_Error( $error_code, 'SMS gateway did not acknowledge successful delivery; outcome is unverified.' );
	}

	/**
	 * Accommodate stable success shapes used by SMS helpers/gateway adapters.
	 * Do not treat arbitrary non-empty strings as success because many gateways
	 * return their error text as a string.
	 *
	 * @param mixed $result Raw send result.
	 * @return bool
	 */
	private function is_successful_send_result( $result ) {
		if ( true === $result || 1 === $result || '1' === $result ) {
			return true;
		}

		if ( is_array( $result ) ) {
			if ( isset( $result['success'] ) && in_array( $result['success'], array( true, 1, '1' ), true ) ) {
				return true;
			}
			if ( isset( $result['status'] ) && in_array( strtolower( (string) $result['status'] ), array( 'success', 'sent', 'ok' ), true ) ) {
				return true;
			}
		}

		if ( is_object( $result ) ) {
			if ( isset( $result->success ) && in_array( $result->success, array( true, 1, '1' ), true ) ) {
				return true;
			}
			if ( isset( $result->status ) && in_array( strtolower( (string) $result->status ), array( 'success', 'sent', 'ok' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Produce an admin-safe bounded error description from a gateway result.
	 *
	 * @param mixed $result Raw send result.
	 * @return string
	 */
	private function describe_send_result( $result ) {
		if ( false === $result ) {
			return 'SMS gateway returned false.';
		}
		if ( null === $result ) {
			return 'SMS gateway returned null.';
		}

		if ( is_scalar( $result ) ) {
			$text = (string) $result;
		} else {
			$text = wp_json_encode( $result );
		}
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			$text = 'SMS gateway returned an unrecognized failure result.';
		}

		$text = sanitize_text_field( $text );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 500 ) : substr( $text, 0, 500 );
	}

	/**
	 * Recipient list split: only "," "،" ";" and newlines separate recipients, so a
	 * number written with spaces stays one number. Backward compatibility: a chunk
	 * that is not one valid mobile but whose whitespace-separated pieces are (an
	 * older space-separated list) is still split on whitespace.
	 *
	 * @param string $raw Raw recipient text (after substitution).
	 * @return array
	 */
	public static function split_recipient_candidates( $raw ) {
		$out = array();
		foreach ( preg_split( '/[,،;\r\n]+/u', (string) $raw ) as $chunk ) {
			$chunk = trim( (string) $chunk );
			if ( '' === $chunk ) {
				continue;
			}
			$pieces = preg_split( '/\s+/u', $chunk );
			if ( count( $pieces ) > 1 && ! self::looks_like_one_mobile( $chunk ) ) {
				$all_valid = true;
				foreach ( $pieces as $piece ) {
					if ( ! self::looks_like_one_mobile( $piece ) ) {
						$all_valid = false;
						break;
					}
				}
				if ( $all_valid ) {
					foreach ( $pieces as $piece ) {
						$out[] = $piece;
					}
					continue;
				}
			}
			$out[] = $chunk;
		}
		return $out;
	}

	/** @return bool True when the text normalizes to one Iranian mobile number. */
	private static function looks_like_one_mobile( $text ) {
		return (bool) preg_match( '/^09[0-9]{9}$/', self::normalize_mobile_static( $text ) );
	}

	/**
	 * Normalize Persian/Arabic digits and common Iranian mobile prefixes.
	 *
	 * @param string $mobile Raw mobile.
	 * @return string
	 */
	public static function normalize_mobile_static( $mobile ) {
		$mobile = strtr(
			trim( (string) $mobile ),
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
				'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
				'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			)
		);
		$mobile = preg_replace( '/[^0-9+]/', '', $mobile );
		$mobile = is_string( $mobile ) ? $mobile : '';

		if ( 0 === strpos( $mobile, '0098' ) && 14 === strlen( $mobile ) ) {
			$mobile = '0' . substr( $mobile, 4 );
		} elseif ( 0 === strpos( $mobile, '+98' ) && 13 === strlen( $mobile ) ) {
			$mobile = '0' . substr( $mobile, 3 );
		} elseif ( 0 === strpos( $mobile, '98' ) && 12 === strlen( $mobile ) ) {
			$mobile = '0' . substr( $mobile, 2 );
		} elseif ( 10 === strlen( $mobile ) && '9' === substr( $mobile, 0, 1 ) ) {
			$mobile = '0' . $mobile;
		}

		return $mobile;
	}

	/**
	 * Normalize Persian/Arabic digits and common Iranian mobile prefixes.
	 *
	 * @param string $mobile Raw mobile.
	 * @return string
	 */
	private function normalize_mobile_number( $mobile ) {
		return self::normalize_mobile_static( $mobile );
	}

	/**
	 * Bounded fallback when a third-party mobile validator is unavailable/broken.
	 *
	 * @param string $mobile Mobile.
	 * @return bool
	 */
	private function is_plausible_mobile_number( $mobile ) {
		return (bool) preg_match( '/^09[0-9]{9}$/', (string) $mobile );
	}

	/**
	 * Get billing phone.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_order_billing_phone( $order ) {
		if ( $order instanceof WC_Order && method_exists( $order, 'get_billing_phone' ) ) {
			return (string) $order->get_billing_phone();
		}

		return '';
	}

	/**
	 * Sanitize scenario key.
	 *
	 * @param string $scenario Scenario.
	 * @return string
	 */
	private function sanitize_scenario( $scenario ) {
		$scenario = sanitize_key( (string) $scenario );
		return array_key_exists( $scenario, $this->get_scenarios() ) ? $scenario : 'non_mobo';
	}

	/**
	 * Add order note safely.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $message Message.
	 * @return void
	 */
	private function add_order_note( $order, $message ) {
		if ( $order instanceof WC_Order && method_exists( $order, 'add_order_note' ) ) {
			$order->add_order_note( $message );
		}
	}
}
