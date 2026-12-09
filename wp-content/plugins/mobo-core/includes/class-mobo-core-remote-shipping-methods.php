<?php
/**
 * Complete Mobo shipping contract and WooCommerce shipping context.
 *
 * The contract is cached for native automatic rates, administrator visibility,
 * and shipping_id mapping. A shipping-only package copy can use the Mobo API
 * price/class without changing catalog, cart, checkout, or order totals.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mobo_Core_Remote_Shipping_Methods {

	const OPTION_SNAPSHOT       = 'mobo_core_remote_shipping_methods_snapshot';
	const OPTION_CHANGED_AT     = 'mobo_core_remote_shipping_methods_changed_at';
	const OPTION_LAST_ATTEMPT   = 'mobo_core_remote_shipping_methods_last_attempt_at';
	const OPTION_LAST_SUCCESS   = 'mobo_core_remote_shipping_methods_last_success_at';
	const OPTION_LAST_ERROR     = 'mobo_core_remote_shipping_methods_last_error';

	/**
	 * Bootstrap the optional shipping-only package context.
	 *
	 * Native Mobo rate registration is owned by Mobo_Core_Automatic_Shipping.
	 *
	 * @return void
	 */
	public function init() {
		// Mapping-only policy: the remote catalog never changes WooCommerce checkout packages or rates.
	}

	/**
	 * Sync remote methods from MoboCore if due.
	 *
	 * @param string $source Source name.
	 * @param bool   $force Force sync.
	 * @return array
	 */
	public function maybe_sync_if_due( $source = 'cron', $force = false ) {
		if ( ! $this->is_shipping_runtime_enabled() && ! $force ) {
			return array( 'success' => true, 'status' => 'disabled', 'message' => 'Mobo shipping runtime is disabled.' );
		}

		$interval_hours = Mobo_Core_Settings::get_int( 'mobo_core_remote_shipping_sync_interval_hours', 1, 1, 168 );
		$last_success   = absint( Mobo_Core_Settings::get( self::OPTION_LAST_SUCCESS, 0 ) );

		if ( ! $force && $last_success > 0 && ( time() - $last_success ) < ( $interval_hours * HOUR_IN_SECONDS ) ) {
			return array(
				'success'    => true,
				'status'     => 'fresh',
				'lastSyncAt' => $last_success,
				'message'    => 'Mobo shipping methods cache is fresh.',
			);
		}

		return $this->sync_now( $source, $force );
	}

	/**
	 * Force sync remote methods from MoboCore.
	 *
	 * @param string $source Source name.
	 * @param bool   $force Force the local refresh cadence only; Portal rebuild is administrator-only.
	 * @return array
	 */
	public function sync_now( $source = 'manual', $force = true ) {
		Mobo_Core_Settings::update( self::OPTION_LAST_ATTEMPT, time(), false );

		/* Microsecond local HTTP-start fence. A webhook can commit within the same
		 * wall-clock second; second precision would let the older GET overwrite it. */
		$request_started_at = (int) floor( microtime( true ) * 1000000 );
		$api                = new Mobo_Core_API_Client();
		$result             = method_exists( $api, 'get_mobo_shipping_methods' ) ? $api->get_mobo_shipping_methods() : new WP_Error( 'mobo_core_missing_shipping_api', 'MoboCore shipping-methods API is not available in this plugin build.' );

		if ( is_wp_error( $result ) ) {
			/* Do not persist opaque upstream URL/token/response text as diagnostics. */
			$error_code = sanitize_key( (string) $result->get_error_code() );
			$message = 'Remote shipping request failed (' . substr( $error_code, 0, 64 ) . ').';
			Mobo_Core_Settings::update( self::OPTION_LAST_ERROR, $message, false );
			return array( 'success' => false, 'status' => 'failed', 'message' => $message );
		}

		$stored = $this->store_snapshot( $result, $source, $request_started_at );
		if ( empty( $stored['success'] ) ) {
			Mobo_Core_Settings::update( self::OPTION_LAST_ERROR, isset( $stored['message'] ) ? $stored['message'] : 'Invalid Mobo shipping-methods payload.', false );
			return $stored;
		}

		Mobo_Core_Settings::update( self::OPTION_LAST_SUCCESS, time(), false );
		Mobo_Core_Settings::delete( self::OPTION_LAST_ERROR );

		return array(
			'success' => true,
			'status'  => isset( $stored['status'] ) ? sanitize_key( (string) $stored['status'] ) : 'ok',
			'count'   => isset( $stored['count'] ) ? absint( $stored['count'] ) : count( $this->get_methods() ),
			'message' => 'stale-ignored' === ( isset( $stored['status'] ) ? $stored['status'] : '' ) ? 'A newer Mobo shipping snapshot was already stored; the late response was ignored.' : 'Mobo shipping methods synced from MoboCore.',
		);
	}

	/**
	 * Store webhook or API shipping snapshot.
	 *
	 * @param array  $payload Payload.
	 * @param string $source Source name.
	 * @param int    $request_started_at Local request start time for stale-response protection.
	 * @return array
	 */
	public function store_snapshot( $payload, $source = 'webhook', $request_started_at = 0 ) {
		if ( ! is_array( $payload ) ) {
			return array( 'success' => false, 'status' => 'invalid', 'message' => 'Mobo shipping methods payload is invalid.' );
		}

		global $wpdb;
		$db_name   = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
		$connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		$lock_name = 'mobo_ship_' . substr( hash( 'sha256', $db_name . '|' . (string) $wpdb->prefix . '|' . $connection_id ), 0, 40 );
		$acquired  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 3 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic authoritative snapshot replacement.
		if ( '1' !== (string) $acquired ) {
			return array( 'success' => false, 'status' => 'busy', 'message' => 'Mobo shipping snapshot is being updated by another request.' );
		}

		try {
			$data        = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : $payload;
		$raw_methods = null;

		if ( array_key_exists( 'shippings', $data ) && is_array( $data['shippings'] ) ) {
			$raw_methods = $data['shippings'];
		} elseif ( array_key_exists( 'methods', $data ) && is_array( $data['methods'] ) ) {
			$raw_methods = $data['methods'];
		} elseif ( array_key_exists( 'shippings', $payload ) && is_array( $payload['shippings'] ) ) {
			$raw_methods = $payload['shippings'];
		}

		/* Missing collection is malformed; an explicit empty collection is a valid
		 * authoritative state meaning Mobo currently exposes no active methods. */
		if ( ! is_array( $raw_methods ) ) {
			return array( 'success' => false, 'status' => 'invalid', 'message' => 'Mobo shipping methods payload is missing an explicit methods collection.' );
		}


		/* Backwards-compatible additive money metadata from Backend. Never
		 * interpret tariffs as WooCurrency when Source declaration conflicts with
		 * this Connection's signed provisioning contract. Check before any write. */
		// New deployments must not silently accept a half-present money
		// declaration. Only fully legacy payloads may omit both fields.
		$has_money_unit = array_key_exists( 'money_unit', $data );
		$has_money_version = array_key_exists( 'money_contract_version', $data );
		if ( $has_money_unit !== $has_money_version ) {
			return array( 'success' => false, 'status' => 'money-contract-partial', 'message' => 'Shipping monetary metadata is incomplete.' );
		}
		if ( $has_money_version && null === $data['money_contract_version'] ) {
			return array( 'success' => false, 'status' => 'money-version-missing', 'message' => 'Shipping money contract version is missing.' );
		}
		if ( $has_money_unit ) {
			$declared_unit = class_exists( 'Mobo_Core_Money_Policy' )
				? Mobo_Core_Money_Policy::normalize_unit( $data['money_unit'] ) : '';
			$signed = class_exists( 'Mobo_Core_Money_Policy' )
				? Mobo_Core_Money_Policy::get_source_contract( $connection_id ) : array();
			if ( '' === $declared_unit || empty( $signed['unit'] ) || $declared_unit !== $signed['unit'] ) {
				return array( 'success' => false, 'status' => 'money-unit-mismatch', 'message' => 'Shipping Source money unit differs from signed Connection provisioning.' );
			}
		}

 		if ( array_key_exists( 'money_contract_version', $data ) && null !== $data['money_contract_version'] ) {
			$declared_version = class_exists( 'Mobo_Core_Money_Policy' )
				? Mobo_Core_Money_Policy::normalize_contract_version( $data['money_contract_version'] ) : 0;
			$signed_version = class_exists( 'Mobo_Core_Money_Policy' )
				? Mobo_Core_Money_Policy::get_source_contract( $connection_id ) : array();
			if ( $declared_version <= 0 || $declared_version !== (int) ( $signed_version['contractVersion'] ?? 0 ) ) {
				return array( 'success' => false, 'status' => 'money-version-mismatch', 'message' => 'Shipping money contract version differs from signed Connection provisioning.' );
			}
		}

		// Fractional scale/representation are additive and checked when
		// supplied; new Backend versions publish both. Unknown units cannot
		// mutate the cached shipping catalog.
		if ( array_key_exists( 'money_fraction_digits', $data ) || array_key_exists( 'money_price_representation', $data ) ) {
			$signed = class_exists( 'Mobo_Core_Money_Policy' )
				? Mobo_Core_Money_Policy::get_source_contract( $connection_id ) : array();
			$digits = array_key_exists( 'money_fraction_digits', $data ) && class_exists( 'Mobo_Core_Money_Policy' )
				? Mobo_Core_Money_Policy::normalize_fraction_digits( $data['money_fraction_digits'] ) : -1;
			$representation = array_key_exists( 'money_price_representation', $data ) && class_exists( 'Mobo_Core_Money_Policy' )
				? Mobo_Core_Money_Policy::normalize_representation( $data['money_price_representation'] ) : '';
			if ( ! $has_money_unit || ! $has_money_version || $digits < 0
				|| $digits !== (int) ( $signed['fractionDigits'] ?? -1 )
				|| '' === $representation || $representation !== (string) ( $signed['priceRepresentation'] ?? '' ) ) {
				return array( 'success' => false, 'status' => 'money-shape-mismatch', 'message' => 'Shipping monetary precision or representation does not match Connection provisioning.' );
			}
		}

		$seen_method_ids = array();
		foreach ( $raw_methods as $raw_method ) {
			if ( ! is_array( $raw_method ) ) {
				return array( 'success' => false, 'status' => 'invalid', 'message' => 'Mobo shipping methods payload contains a malformed method row.' );
			}
			$id = array_key_exists( 'id', $raw_method )
				? $this->parse_remote_positive_integer_id( $raw_method['id'] )
				: ( array_key_exists( 'Id', $raw_method ) ? $this->parse_remote_positive_integer_id( $raw_method['Id'] ) : 0 );
			if ( $id <= 0 || isset( $seen_method_ids[ $id ] ) ) {
				return array( 'success' => false, 'status' => 'invalid', 'message' => 'Mobo shipping methods payload contains a missing, malformed, or duplicate method identity.' );
			}
			if ( ! $this->remote_shipping_method_shape_is_safe( $raw_method ) ) {
				return array( 'success' => false, 'status' => 'invalid', 'message' => 'Mobo shipping methods payload contains malformed restrictions, status, or numeric bounds.' );
			}
			$seen_method_ids[ $id ] = true;
		}

		$methods = $this->normalize_methods( $raw_methods );

		$changed_at_raw = array_key_exists( 'changedAt', $data ) ? $data['changedAt'] : ( array_key_exists( 'changedAt', $payload ) ? $payload['changedAt'] : null );
		$changed_explicit = null !== $changed_at_raw && '' !== trim( (string) $changed_at_raw );
		$changed_at       = $changed_explicit ? $this->parse_changed_at( $changed_at_raw ) : time();
		if ( $changed_explicit && $changed_at <= 0 ) {
			return array( 'success' => false, 'status' => 'invalid', 'message' => 'Mobo shipping methods changedAt value is invalid.' );
		}

		$current = Mobo_Core_Settings::get( self::OPTION_SNAPSHOT, array() );
		$current = is_array( $current ) ? $current : array();
		$current_changed_at       = absint( isset( $current['changedAt'] ) ? $current['changedAt'] : 0 );
		$current_changed_explicit = ! empty( $current['changedAtExplicit'] );
		$current_synced_at        = absint( isset( $current['syncedAt'] ) ? $current['syncedAt'] : 0 );
		$current_synced_us        = isset( $current['syncedAtUs'] ) ? absint( $current['syncedAtUs'] ) : ( $current_synced_at * 1000000 );
		/* Public store_snapshot() previously accepted seconds. Preserve legacy callers
		 * while using microseconds for UX57 HTTP-origin snapshots. */
		$request_started_at       = (float) $request_started_at;
		$request_started_us       = $request_started_at > 100000000000 ? (int) $request_started_at : ( absint( $request_started_at ) * 1000000 );

		if ( $changed_explicit && $current_changed_explicit && $current_changed_at > 0 && $changed_at < $current_changed_at ) {
			return array( 'success' => true, 'status' => 'stale-ignored', 'count' => count( isset( $current['shippings'] ) && is_array( $current['shippings'] ) ? $current['shippings'] : array() ) );
		}
		/* A newer commit must beat an in-flight API response whether or not the
		 * response supplies changedAt. Compare actual arrival generations, not
		 * second-resolution syncedAt (or mixed source/Provider timestamps). */
		if ( $request_started_us > 0 && $current_synced_us > $request_started_us ) {
			return array( 'success' => true, 'status' => 'stale-ignored', 'count' => count( isset( $current['shippings'] ) && is_array( $current['shippings'] ) ? $current['shippings'] : array() ) );
		}

		$snapshot = array(
			'success'           => true,
			'source'            => sanitize_key( (string) $source ),
			'syncedAt'          => time(),
			'syncedAtUs'        => (int) floor( microtime( true ) * 1000000 ),
			'changedAt'         => $changed_at,
			'changedAtExplicit' => $changed_explicit,
			'shippings'         => $methods,
		);

			Mobo_Core_Settings::update( self::OPTION_SNAPSHOT, $snapshot, false );
			$stored_snapshot = Mobo_Core_Settings::get( self::OPTION_SNAPSHOT, array() );
			if ( ! is_array( $stored_snapshot ) || $stored_snapshot !== $snapshot ) {
				return array( 'success' => false, 'status' => 'storage-failed', 'message' => 'Could not persist the Mobo shipping methods snapshot.' );
			}

			Mobo_Core_Settings::update( self::OPTION_CHANGED_AT, $changed_at, false );
			if ( absint( Mobo_Core_Settings::get( self::OPTION_CHANGED_AT, 0 ) ) !== absint( $changed_at ) ) {
				return array( 'success' => false, 'status' => 'storage-failed', 'message' => 'Could not persist the Mobo shipping methods revision.' );
			}

			return array( 'success' => true, 'status' => 'stored', 'count' => count( $methods ) );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release authoritative snapshot guard.
		}
	}

	/**
	 * Get normalized active remote shipping methods.
	 *
	 * @return array
	 */
	public function get_methods() {
		$snapshot = Mobo_Core_Settings::get( self::OPTION_SNAPSHOT, array() );
		$methods  = isset( $snapshot['shippings'] ) && is_array( $snapshot['shippings'] ) ? $snapshot['shippings'] : array();
		return $this->normalize_methods( $methods );
	}

	/**
	 * Get status for admin UI.
	 *
	 * @return array
	 */
	public function get_status() {
		$methods = $this->get_methods();
		return array(
			'checkoutActive'       => Mobo_Core_Settings::enabled( 'mobo_core_automatic_shipping_enabled', '0' ),
			'orderSubmission'      => $this->is_order_submission_enabled(),
			'shippingPackage'      => Mobo_Core_Settings::enabled( 'mobo_core_mobo_shipping_package_enabled', '0' ),
			'shippingClassId'      => Mobo_Core_Settings::get_int( 'mobo_core_mobo_shipping_class_id', 0, 0, PHP_INT_MAX ),
			'usesMoboApiPrice'     => Mobo_Core_Settings::enabled( 'mobo_core_mobo_shipping_use_api_price', '1' ),
			'count'                => count( $methods ),
			'lastAttemptAt'        => absint( Mobo_Core_Settings::get( self::OPTION_LAST_ATTEMPT, 0 ) ),
			'lastSuccessAt'        => absint( Mobo_Core_Settings::get( self::OPTION_LAST_SUCCESS, 0 ) ),
			'lastChangedAt'        => absint( Mobo_Core_Settings::get( self::OPTION_CHANGED_AT, 0 ) ),
			'lastError'            => (string) Mobo_Core_Settings::get( self::OPTION_LAST_ERROR, '' ),
			'rules'                => $this->get_rules(),
			'wordpressTime'        => $this->get_wordpress_time_status(),
		);
	}

	/**
	 * Prepare a shipping-only copy of WooCommerce packages for Mobo products.
	 *
	 * Product/catalog/order prices are never changed. Only the package passed to
	 * WooCommerce shipping methods is adjusted so class/subtotal rules can use
	 * the original Mobo API price stored in mobo_api_price.
	 *
	 * @param array $packages Shipping packages.
	 * @return array
	 */
	public function filter_cart_shipping_packages( $packages ) {
		if ( ! is_array( $packages ) || ! Mobo_Core_Settings::enabled( 'mobo_core_mobo_shipping_package_enabled', '0' ) ) {
			return $packages;
		}
		if ( ! class_exists( 'Mobo_Core_Money_Policy' ) || ! Mobo_Core_Money_Policy::shipping_currency_ready() ) {
			/* Never reinterpret Source prices under a mismatched WooCommerce unit.
			 * Leave WooCommerce's original package untouched and let health/admin
			 * surface the provisioning/configuration fault. */
			return $packages;
		}

		$class_id     = Mobo_Core_Settings::get_int( 'mobo_core_mobo_shipping_class_id', 0, 0, PHP_INT_MAX );
		$use_api_price = Mobo_Core_Settings::enabled( 'mobo_core_mobo_shipping_use_api_price', '1' );

		foreach ( $packages as $package_index => $package ) {
			if ( ! is_array( $package ) || empty( $package['contents'] ) || ! is_array( $package['contents'] ) ) {
				continue;
			}

			$contents_cost = 0.0;
			$mobo_count    = 0;
			foreach ( $package['contents'] as $item_key => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}

				$product      = isset( $item['data'] ) && $item['data'] instanceof WC_Product ? $item['data'] : null;
				$product_id   = isset( $item['product_id'] ) ? absint( $item['product_id'] ) : ( $product ? absint( $product->get_id() ) : 0 );
				$variation_id = isset( $item['variation_id'] ) ? absint( $item['variation_id'] ) : 0;

				if ( ! $this->is_mobo_product( $product, $product_id, $variation_id ) ) {
					$contents_cost += isset( $item['line_total'] ) ? (float) $item['line_total'] : 0.0;
					continue;
				}

				$mobo_count++;
				$line_total = isset( $item['line_total'] ) ? (float) $item['line_total'] : 0.0;
				$api_price  = $use_api_price ? Mobo_Core_Money_Policy::get_mobo_api_price( $variation_id, $product_id ) : null;

				$shipping_api_price = null !== $api_price ? Mobo_Core_Money_Policy::shipping_source_to_store( $api_price ) : null;
				if ( null !== $shipping_api_price ) {
					$quantity   = isset( $item['quantity'] ) ? max( 0.0, (float) $item['quantity'] ) : 0.0;
					$line_total = $shipping_api_price * $quantity;
					$packages[ $package_index ]['contents'][ $item_key ]['line_subtotal'] = $line_total;
					$packages[ $package_index ]['contents'][ $item_key ]['line_total']    = $line_total;
				}

				if ( $product ) {
					$shipping_product = clone $product;
					if ( $class_id > 0 && method_exists( $shipping_product, 'set_shipping_class_id' ) ) {
						$shipping_product->set_shipping_class_id( $class_id );
					}
					if ( null !== $shipping_api_price && method_exists( $shipping_product, 'set_price' ) ) {
						$shipping_product->set_price( $shipping_api_price );
					}
					$packages[ $package_index ]['contents'][ $item_key ]['data'] = $shipping_product;
				}

				$contents_cost += $line_total;
			}

			$packages[ $package_index ]['contents_cost'] = $contents_cost;
			$packages[ $package_index ]['mobo_core_shipping_context'] = array(
				'moboItemCount' => $mobo_count,
				'classId'       => $class_id,
				'usesApiPrice'  => $use_api_price,
			);
		}

		return $packages;
	}

	/**
	 * Compatibility method. Mobo rates are no longer injected into WooCommerce.
	 *
	 * @param array $rates WooCommerce rates.
	 * @param array $package Package.
	 * @return array
	 */
	public function filter_package_rates( $rates, $package ) {
		return $rates;
	}

	/**
	 * Resolve Mobo shipping_id for a WC order.
	 *
	 * WooCommerce owns checkout shipping-rate display. For automatic Mobo order
	 * submission, the shipping method selected by the customer in WooCommerce is
	 * mapped to exactly one Mobo shipping_id.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $available_shippings Fresh shipping methods returned by Mobo for this cart.
	 * @return int|WP_Error
	 */
	public function resolve_shipping_id_for_order( $order, $available_shippings = array() ) {
		$scenario = $this->classify_order( $order );
		if ( 'non_mobo_only' === $scenario ) {
			return new WP_Error( 'mobo_core_shipping_not_needed', sprintf( 'این سفارش محصول %1$s ندارد و نیازی به روش ارسال %1$s نیست.', Mobo_Core_Source_Brand::name() ) );
		}
		$mixed = 'mixed' === $scenario;
		if ( $mixed && $this->get_order_mixed_shipping_id( $order ) <= 0 ) {
			/* 10.34.87: a mixed order is bought only through its own mixed mapping. */
			return new WP_Error( 'mobo_core_shipping_mixed_order_blocked', sprintf( 'برای روش ارسال این سفارش ترکیبی، روش ارسال %1$s در «نگاشت سفارش ترکیبی» انتخاب نشده است؛ بخش %1$s خودکار خریده نمی‌شود.', Mobo_Core_Source_Brand::name() ) );
		}

		$available = $this->normalize_methods( $available_shippings );
		if ( empty( $available ) ) {
			return new WP_Error( 'mobo_core_shipping_methods_not_available', sprintf( '%s برای این سبد خرید هیچ روش ارسالی برنگرداند.', Mobo_Core_Source_Brand::name() ) );
		}
		$available_by_id = array();
		foreach ( $available as $method ) {
			$available_by_id[ absint( $method['id'] ) ] = $method;
		}

		$wc_method = $this->get_order_wc_shipping_method_context( $order );
		if ( is_wp_error( $wc_method ) ) {
			return $wc_method;
		}

		// Backward compatibility for orders already created by 10.32.x: if the
		// only stored shipping line is the retired Mobo custom method, honor its
		// captured shipping_id. New orders can never enter this branch because the
		// custom method is no longer registered.
		$legacy_mobo_id = absint( isset( $wc_method['moboShippingId'] ) ? $wc_method['moboShippingId'] : 0 );
		if ( 'mobo_core_shipping' === $wc_method['methodId'] && $legacy_mobo_id > 0 && isset( $available_by_id[ $legacy_mobo_id ] ) ) {
			return $legacy_mobo_id;
		}

		$zone_id = $this->determine_order_shipping_zone_id( $order );
		$mapped  = $mixed
			? array( 'shippingId' => $this->get_order_mixed_shipping_id( $order ), 'zoneId' => $zone_id ) // H87-1: the id saved at purchase start wins.
			: $this->get_mapped_mobo_shipping_id_for_wc_method( $zone_id, $wc_method['methodId'], $wc_method['instanceId'] );
		$id      = absint( isset( $mapped['shippingId'] ) ? $mapped['shippingId'] : 0 );
		$zone_id = absint( isset( $mapped['zoneId'] ) ? $mapped['zoneId'] : $zone_id );

		if ( $id <= 0 ) {
			return new WP_Error(
				'mobo_core_shipping_method_mapping_missing',
				sprintf(
					'برای روش ارسال ووکامرس «%1$s» در منطقه ارسال #%2$s هیچ روش ارسال %3$s نگاشت نشده است.',
					isset( $wc_method['title'] ) ? $wc_method['title'] : $wc_method['methodId'],
					$zone_id,
					Mobo_Core_Source_Brand::name()
				)
			);
		}

		if ( isset( $available_by_id[ $id ] ) ) {
			return $id;
		}
		return new WP_Error(
			'mobo_core_shipping_config_not_available',
			sprintf( 'روش ارسال %1$s نگاشت‌شده برای روش ارسال انتخابی ووکامرس، در لیست روش‌های ارسال فعلی %1$s موجود نیست: %2$d', Mobo_Core_Source_Brand::name(), $id )
		);
	}

	/**
	 * Pre-payment (classic checkout): does every shipping rate the shopper selected
	 * have a Source mapping? Uses the same mapping lookup as resolve_shipping_id_for_order().
	 * Anything that cannot be evaluated returns true (fail open).
	 *
	 * @return true|WP_Error
	 */
	public function checkout_shipping_mapping_status() {
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! is_callable( array( WC(), 'shipping' ) ) || ! WC()->shipping() ) {
			return true;
		}
		$chosen   = WC()->session->get( 'chosen_shipping_methods', array() );
		$chosen   = is_array( $chosen ) ? $chosen : array();
		$packages = WC()->shipping()->get_packages();
		foreach ( is_array( $packages ) ? $packages : array() as $index => $package ) {
			$rate_id = isset( $chosen[ $index ] ) ? (string) $chosen[ $index ] : '';
			if ( '' === $rate_id || ! is_array( $package ) || empty( $package['rates'][ $rate_id ] ) || ! is_object( $package['rates'][ $rate_id ] ) ) {
				continue;
			}
			$rate        = $package['rates'][ $rate_id ];
			$method_id   = method_exists( $rate, 'get_method_id' ) ? sanitize_key( (string) $rate->get_method_id() ) : '';
			$instance_id = method_exists( $rate, 'get_instance_id' ) ? absint( $rate->get_instance_id() ) : 0;
			if ( '' === $method_id || 'mobo_core_shipping' === $method_id ) {
				continue;
			}
			$zone    = class_exists( 'WC_Shipping_Zones' ) ? WC_Shipping_Zones::get_zone_matching_package( $package ) : null;
			$zone_id = $zone && method_exists( $zone, 'get_id' ) ? absint( $zone->get_id() ) : 0;
			$mapped  = $this->get_mapped_mobo_shipping_id_for_wc_method( $zone_id, $method_id, $instance_id );
			if ( absint( isset( $mapped['shippingId'] ) ? $mapped['shippingId'] : 0 ) <= 0 ) {
				$title = method_exists( $rate, 'get_label' ) ? sanitize_text_field( (string) $rate->get_label() ) : $method_id;
				return new WP_Error( 'mobo_core_shipping_method_mapping_missing', sprintf( 'برای روش ارسال ووکامرس «%1$s» در منطقه ارسال #%2$s هیچ روش ارسال %3$s نگاشت نشده است.', $title, $zone_id, Mobo_Core_Source_Brand::name() ) );
			}
		}
		return true;
	}

	/**
	 * Pre-payment (Checkout Block / Store API draft order) mapping check. Only a
	 * definite missing mapping is reported; ambiguity or a missing shipping line is
	 * left to the post-payment path (fail open).
	 *
	 * @param WC_Order $order Order.
	 * @return true|WP_Error
	 */
	public function order_shipping_mapping_status( $order ) {
		$wc_method = $this->get_order_wc_shipping_method_context( $order );
		if ( is_wp_error( $wc_method ) || 'mobo_core_shipping' === $wc_method['methodId'] ) {
			return true;
		}
		$zone_id = $this->determine_order_shipping_zone_id( $order );
		$mapped  = $this->get_mapped_mobo_shipping_id_for_wc_method( $zone_id, $wc_method['methodId'], $wc_method['instanceId'] );
		if ( absint( isset( $mapped['shippingId'] ) ? $mapped['shippingId'] : 0 ) <= 0 ) {
			return new WP_Error( 'mobo_core_shipping_method_mapping_missing', sprintf( 'برای روش ارسال ووکامرس «%1$s» در منطقه ارسال #%2$s هیچ روش ارسال %3$s نگاشت نشده است.', $wc_method['title'], absint( $zone_id ), Mobo_Core_Source_Brand::name() ) );
		}
		return true;
	}

	/**
	 * Mapping audit 3: submission-time shipping status, BEFORE any Source call:
	 * the order's WooCommerce method must be readable, mapped, and the mapped id
	 * must be in the cached Source list (when that list is known). The fresh
	 * per-cart list is still checked after Checkout.
	 *
	 * @param WC_Order $order Order.
	 * @return true|WP_Error mobo_core_shipping_method_mapping_missing | mobo_core_shipping_config_not_available.
	 */
	public function order_shipping_submission_status( $order ) {
		$wc_method = $this->get_order_wc_shipping_method_context( $order );
		if ( is_wp_error( $wc_method ) ) {
			return new WP_Error( 'mobo_core_shipping_method_mapping_missing', 'روش ارسال ووکامرس این سفارش قابل تشخیص نیست: ' . sanitize_text_field( $wc_method->get_error_message() ) );
		}
		$mixed = 'mixed' === $this->classify_order( $order );
		if ( 'mobo_core_shipping' === $wc_method['methodId'] && ! $mixed ) {
			$id = absint( $wc_method['moboShippingId'] ?? 0 );
		} else {
			$zone_id = $this->determine_order_shipping_zone_id( $order );
			$mapped  = $mixed
				? array( 'shippingId' => $this->get_order_mixed_shipping_id( $order ) ) // H87-1: the id saved at purchase start wins.
				: $this->get_mapped_mobo_shipping_id_for_wc_method( $zone_id, $wc_method['methodId'], $wc_method['instanceId'] );
			$id      = absint( isset( $mapped['shippingId'] ) ? $mapped['shippingId'] : 0 );
			if ( $id <= 0 ) {
				return new WP_Error( 'mobo_core_shipping_method_mapping_missing', sprintf( 'برای روش ارسال ووکامرس «%1$s» در منطقه ارسال #%2$s هیچ روش ارسال %3$s نگاشت نشده است.', $wc_method['title'], absint( $zone_id ), Mobo_Core_Source_Brand::name() ) );
			}
		}
		$known = $this->get_methods();
		if ( $id > 0 && ! empty( $known ) ) {
			foreach ( $known as $method ) {
				if ( absint( $method['id'] ?? 0 ) === $id ) {
					return true;
				}
			}
			return new WP_Error( 'mobo_core_shipping_config_not_available', sprintf( 'روش ارسال %3$s نگاشت‌شده (#%1$d) برای روش ارسال «%2$s» در فهرست فعلی روش‌های ارسال %3$s وجود ندارد؛ نگاشت ارسال را به‌روز کنید.', $id, $wc_method['title'], Mobo_Core_Source_Brand::name() ) );
		}
		return true;
	}

	/**
	 * Mapping audit 5: adopt agreeing 10.32 scenario mappings once into the
	 * scenario-less key, and delete the scenario keys as soon as the scenario-less
	 * key exists, so an emptied mapping is never silently re-adopted. Shared by
	 * runtime, the admin form and the readiness report.
	 *
	 * @param int    $zone_id Zone.
	 * @param string $method_id Method.
	 * @param int    $instance_id Instance.
	 * @return int Mapped Source shipping id of the scenario-less key (0 = none).
	 */
	public function adopt_legacy_scenario_mapping( $zone_id, $method_id, $instance_id ) {
		$key = $this->build_legacy_wc_method_rule_option_key( $zone_id, $method_id, $instance_id );
		$id  = absint( Mobo_Core_Settings::get( $key, 0 ) );
		$legacy_keys = array();
		$legacy_ids  = array();
		foreach ( array( 'mobo_only', 'mixed' ) as $legacy_scenario ) {
			$legacy_key = $this->build_wc_method_rule_option_key( $zone_id, $method_id, $instance_id, $legacy_scenario );
			$legacy_id  = absint( Mobo_Core_Settings::get( $legacy_key, 0 ) );
			if ( $legacy_id > 0 ) {
				$legacy_keys[] = $legacy_key;
				$legacy_ids[]  = $legacy_id;
			}
		}
		if ( empty( $legacy_keys ) ) {
			return $id;
		}
		$legacy_ids = array_values( array_unique( $legacy_ids ) );
		if ( $id <= 0 && 1 === count( $legacy_ids ) ) {
			$id = absint( $legacy_ids[0] );
			Mobo_Core_Settings::update( $key, (string) $id, false );
		}
		if ( $id > 0 && absint( Mobo_Core_Settings::get( $key, 0 ) ) === $id ) {
			foreach ( $legacy_keys as $legacy_key ) {
				Mobo_Core_Settings::delete( $legacy_key );
			}
		}
		return $id;
	}

	/**
	 * Get configured shipping rules for admin/debug.
	 *
	 * @return array
	 */
	public function get_rules() {
		$rules = array();
		foreach ( $this->get_scenarios() as $key => $label ) {
			$rules[ $key ] = array( 'label' => $label );
		}
		return $rules;
	}

	/**
	 * Legacy scenario definitions retained only for migration/diagnostics. Current automatic submission accepts only all-Mobo orders owned by one Connection.
	 *
	 * @return array
	 */
	public function get_scenarios() {
		// Kept only for reading legacy saved options from pre-10.33.0 builds.
		$brand = Mobo_Core_Source_Brand::name();
		return array(
			'mobo_only' => 'سفارش فقط محصولات ' . $brand,
			'mixed'     => 'سفارش ترکیبی ' . $brand . ' و غیر ' . $brand,
		);
	}

	/**
	 * Old UI modes kept only for backward compatibility with older saved options.
	 *
	 * @return array
	 */
	public function get_rule_modes() {
		return array(
			'woocommerce' => 'نمایش روش ارسال با WooCommerce',
		);
	}

	/**
	 * Build option key for a WooCommerce shipping-method to Mobo shipping-method rule.
	 *
	 * @param int    $zone_id WooCommerce shipping zone ID.
	 * @param string $method_id WooCommerce shipping method ID.
	 * @param int    $instance_id WooCommerce shipping method instance ID.
	 * @return string
	 */
	public function build_wc_method_rule_option_key( $zone_id, $method_id, $instance_id, $scenario = 'mobo_only' ) {
		$scenario    = $this->sanitize_scenario( $scenario );
		$zone_id     = absint( $zone_id );
		$method_id   = sanitize_key( (string) $method_id );
		$instance_id = absint( $instance_id );

		if ( '' === $method_id ) {
			$method_id = 'unknown';
		}

		return 'mobo_core_wc_shipping_method_map_' . $scenario . '_zone_' . $zone_id . '_' . $method_id . '_' . $instance_id;
	}

	/**
	 * Build the legacy scenario-less WooCommerce shipping-method mapping key.
	 *
	 * @param int    $zone_id WooCommerce shipping zone ID.
	 * @param string $method_id WooCommerce shipping method ID.
	 * @param int    $instance_id WooCommerce shipping method instance ID.
	 * @return string
	 */
	public function build_legacy_wc_method_rule_option_key( $zone_id, $method_id, $instance_id ) {
		$zone_id     = absint( $zone_id );
		$method_id   = sanitize_key( (string) $method_id );
		$instance_id = absint( $instance_id );

		if ( '' === $method_id ) {
			$method_id = 'unknown';
		}

		return 'mobo_core_wc_shipping_method_map_zone_' . $zone_id . '_' . $method_id . '_' . $instance_id;
	}

	/**
	 * Get mapped Mobo shipping ID for a WooCommerce method instance.
	 *
	 * @param int    $zone_id WooCommerce shipping zone ID.
	 * @param string $method_id WooCommerce method ID.
	 * @param int    $instance_id WooCommerce method instance ID.
	 * @return array
	 */
	private function get_mapped_mobo_shipping_id_for_wc_method( $zone_id, $method_id, $instance_id ) {
		$zone_id     = absint( $zone_id );
		$method_id   = sanitize_key( (string) $method_id );
		$instance_id = absint( $instance_id );

		// Safe migration from 10.32.x: reuse old scenario mappings only when they
		// agree (or only one side was configured); conflicting mappings require an
		// explicit administrator choice. Scenario keys are deleted once adopted.
		$id = $this->adopt_legacy_scenario_mapping( $zone_id, $method_id, $instance_id );
		if ( $id > 0 ) {
			return array( 'shippingId' => $id, 'zoneId' => $zone_id );
		}

		// WooCommerce order shipping items do not persist the matched Zone ID.
		// Instance IDs are globally unique, so scan other known zones as fallback.
		foreach ( $this->get_known_wc_shipping_zone_ids() as $candidate_zone_id ) {
			$candidate_zone_id = absint( $candidate_zone_id );
			if ( $candidate_zone_id === $zone_id ) {
				continue;
			}
			$candidate_key = $this->build_legacy_wc_method_rule_option_key( $candidate_zone_id, $method_id, $instance_id );
			$candidate_id  = absint( Mobo_Core_Settings::get( $candidate_key, 0 ) );
			if ( $candidate_id > 0 ) {
				return array( 'shippingId' => $candidate_id, 'zoneId' => $candidate_zone_id );
			}
		}
		return array( 'shippingId' => 0, 'zoneId' => $zone_id );
	}

	/**
	 * 10.34.87 mixed-order mapping key: the Source shipping id used when an order
	 * has this Connection's items plus the shop's own products. A different name
	 * from the retired 10.32 `_mixed_zone_` keys, which adopt_legacy_scenario_mapping()
	 * deletes. 0 or absent = do not buy; hold for manual review.
	 *
	 * @param int    $zone_id WooCommerce shipping zone ID.
	 * @param string $method_id WooCommerce shipping method ID.
	 * @param int    $instance_id WooCommerce shipping method instance ID.
	 * @return string
	 */
	public function build_mixed_wc_method_rule_option_key( $zone_id, $method_id, $instance_id ) {
		$method_id = sanitize_key( (string) $method_id );
		return 'mobo_core_wc_shipping_method_map_mixedsrc_zone_' . absint( $zone_id ) . '_' . ( '' === $method_id ? 'unknown' : $method_id ) . '_' . absint( $instance_id );
	}

	/**
	 * Mixed-order mapping of a WooCommerce method instance (same zone fallback as
	 * the single-source mapping; no legacy adoption).
	 *
	 * @param int    $zone_id WooCommerce shipping zone ID.
	 * @param string $method_id WooCommerce method ID.
	 * @param int    $instance_id WooCommerce method instance ID.
	 * @return array
	 */
	private function get_mapped_mixed_shipping_id_for_wc_method( $zone_id, $method_id, $instance_id ) {
		$zone_id     = absint( $zone_id );
		$method_id   = sanitize_key( (string) $method_id );
		$instance_id = absint( $instance_id );
		$id = absint( Mobo_Core_Settings::get( $this->build_mixed_wc_method_rule_option_key( $zone_id, $method_id, $instance_id ), 0 ) );
		if ( $id > 0 ) {
			return array( 'shippingId' => $id, 'zoneId' => $zone_id );
		}
		foreach ( $this->get_known_wc_shipping_zone_ids() as $candidate_zone_id ) {
			$candidate_zone_id = absint( $candidate_zone_id );
			if ( $candidate_zone_id === $zone_id ) {
				continue;
			}
			$candidate_id = absint( Mobo_Core_Settings::get( $this->build_mixed_wc_method_rule_option_key( $candidate_zone_id, $method_id, $instance_id ), 0 ) );
			if ( $candidate_id > 0 ) {
				return array( 'shippingId' => $candidate_id, 'zoneId' => $candidate_zone_id );
			}
		}
		return array( 'shippingId' => 0, 'zoneId' => $zone_id );
	}

	/**
	 * Mixed-order Source shipping id configured for the order's WooCommerce shipping
	 * method, read in the current Connection context. 0 = no mixed mapping (hold),
	 * including an unreadable shipping line or the retired custom Mobo method.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	public function get_order_mixed_shipping_id( $order ) {
		/* Review 87-1: the id fixed on the order when its purchase started wins, so a
		 * later mapping change cannot change or strand an in-flight purchase. */
		$frozen = is_object( $order ) && method_exists( $order, 'get_meta' ) ? absint( $order->get_meta( '_mobo_order_mixed_shipping_id', true ) ) : 0;
		if ( $frozen > 0 ) {
			return $frozen;
		}
		$wc_method = $this->get_order_wc_shipping_method_context( $order );
		if ( is_wp_error( $wc_method ) || 'mobo_core_shipping' === $wc_method['methodId'] ) {
			return 0;
		}
		$mapped = $this->get_mapped_mixed_shipping_id_for_wc_method( $this->determine_order_shipping_zone_id( $order ), $wc_method['methodId'], $wc_method['instanceId'] );
		return absint( isset( $mapped['shippingId'] ) ? $mapped['shippingId'] : 0 );
	}

	/**
	 * Get WooCommerce shipping zone IDs for mapping fallback.
	 *
	 * @return array
	 */
	private function get_known_wc_shipping_zone_ids() {
		$zone_ids = array();
		if ( class_exists( 'WC_Shipping_Zones' ) ) {
			$raw_zones = WC_Shipping_Zones::get_zones();
			if ( is_array( $raw_zones ) ) {
				foreach ( $raw_zones as $zone_data ) {
					$zone_id = 0;
					if ( is_array( $zone_data ) ) {
						$zone_id = isset( $zone_data['id'] ) ? absint( $zone_data['id'] ) : ( isset( $zone_data['zone_id'] ) ? absint( $zone_data['zone_id'] ) : 0 );
					} elseif ( is_object( $zone_data ) && isset( $zone_data->id ) ) {
						$zone_id = absint( $zone_data->id );
					}
					if ( $zone_id > 0 ) {
						$zone_ids[] = $zone_id;
					}
				}
			}
		}

		$zone_ids[] = 0;
		return array_values( array_unique( array_map( 'absint', $zone_ids ) ) );
	}

	/**
	 * Build option key for a scenario/state/time-slot rule.
	 *
	 * @param string $scenario mobo_only|mixed.
	 * @param int    $state_id Mobo state ID.
	 * @param string $slot before12|after12.
	 * @return string
	 */
	public function build_state_rule_option_key( $scenario, $state_id, $slot ) {
		$scenario = $this->sanitize_scenario( $scenario );
		$state_id = absint( $state_id );
		$slot     = $this->sanitize_time_slot( $slot );
		return 'mobo_core_shipping_allowed_ids_' . $scenario . '_state_' . $state_id . '_' . $slot;
	}

	/**
	 * Get selected IDs for a state/time-slot rule.
	 *
	 * @param string $scenario Scenario.
	 * @param int    $state_id Mobo state ID.
	 * @param string $slot Slot.
	 * @return array
	 */
	public function get_allowed_ids_for_state_slot( $scenario, $state_id, $slot ) {
		$ids = $this->parse_allowed_ids_option( $this->build_state_rule_option_key( $scenario, $state_id, $slot ) );
		if ( empty( $ids ) ) {
			return array();
		}

		// The admin UI intentionally allows only one Mobo shipping method per state/time slot.
		// Older saved multi-select values are tolerated, but only the first one is used.
		return array( absint( $ids[0] ) );
	}

	/**
	 * Get current WordPress time slot.
	 *
	 * This must use the site's configured timezone directly. Do not combine
	 * current_time( 'timestamp' ) with wp_date(), because current_time() can
	 * already include the site offset and wp_date() applies the site timezone
	 * again.
	 *
	 * @return string before12|after12
	 */
	public function get_current_time_slot() {
		$now  = $this->get_wordpress_datetime();
		$hour = (int) $now->format( 'G' );
		return $hour < 12 ? 'before12' : 'after12';
	}

	/**
	 * Time slot labels.
	 *
	 * @return array
	 */
	public function get_time_slots() {
		return array(
			'before12' => 'قبل از ساعت ۱۲',
			'after12'  => 'بعد از ساعت ۱۲',
		);
	}

	/**
	 * Get one time-slot label.
	 *
	 * @param string $slot Slot.
	 * @return string
	 */
	public function get_time_slot_label( $slot ) {
		$slots = $this->get_time_slots();
		$slot  = $this->sanitize_time_slot( $slot );
		return isset( $slots[ $slot ] ) ? $slots[ $slot ] : $slot;
	}

	/**
	 * WordPress clock status for admin UI.
	 *
	 * @return array
	 */
	public function get_wordpress_time_status() {
		$now      = $this->get_wordpress_datetime();
		$timezone = $now->getTimezone() ? $now->getTimezone()->getName() : '—';
		$slot     = $this->get_current_time_slot();

		return array(
			'timestamp' => $now->getTimestamp(),
			'time'      => $now->format( 'Y-m-d H:i:s' ),
			'timezone'  => $timezone,
			'slot'      => $slot,
			'slotLabel' => $this->get_time_slot_label( $slot ),
		);
	}

	/**
	 * Get the current DateTime in the WordPress site timezone.
	 *
	 * @return DateTimeImmutable
	 */
	private function get_wordpress_datetime() {
		if ( function_exists( 'current_datetime' ) ) {
			$now = current_datetime();
			if ( $now instanceof DateTimeImmutable ) {
				return $now;
			}
		}

		$timezone = function_exists( 'wp_timezone' ) ? wp_timezone() : null;
		return new DateTimeImmutable( 'now', $timezone instanceof DateTimeZone ? $timezone : null );
	}

	private function resolve_order_mobo_location_context( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_invalid_order', 'Invalid WooCommerce order.' );
		}
		if ( ! class_exists( 'Mobo_Core_Address_Mapping' ) ) {
			return new WP_Error( 'mobo_core_address_mapping_missing', 'ماژول نگاشت آدرس ' . Mobo_Core_Source_Brand::name() . ' در دسترس نیست.' );
		}

		$group = $this->get_order_address_group_for_mobo( $order );
		$mapper = new Mobo_Core_Address_Mapping();
		if ( ! method_exists( $mapper, 'resolve_order_group' ) ) {
			return new WP_Error( 'mobo_core_address_mapping_missing_method', 'نگاشت آدرس سفارش قابل استفاده نیست.' );
		}

		$resolved = $mapper->resolve_order_group( $order, $group );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$country_id = absint( isset( $resolved['countryId'] ) ? $resolved['countryId'] : 0 );
		$state_id   = absint( isset( $resolved['stateId'] ) ? $resolved['stateId'] : 0 );
		$city_id    = absint( isset( $resolved['cityId'] ) ? $resolved['cityId'] : 0 );

		if ( $country_id <= 0 || $state_id <= 0 || $city_id <= 0 ) {
			return new WP_Error( 'mobo_core_address_mapping_incomplete', sprintf( 'شناسه کشور، استان یا شهر %1$s برای این سفارش کامل نیست. نگاشت کشور و استان و وضعیت فایل شهرهای %1$s را بررسی کنید. ثبت سفارش در %1$s متوقف شد.', Mobo_Core_Source_Brand::name() ) );
		}

		return array(
			'group'     => $group,
			'countryId' => $country_id,
			'stateId'   => $state_id,
			'cityId'    => $city_id,
		);
	}

	private function get_order_address_group_for_mobo( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return 'billing';
		}

		$shipping_country = method_exists( $order, 'get_shipping_country' ) ? trim( (string) $order->get_shipping_country() ) : '';
		$shipping_state   = method_exists( $order, 'get_shipping_state' ) ? trim( (string) $order->get_shipping_state() ) : '';
		$shipping_city    = method_exists( $order, 'get_shipping_city' ) ? trim( (string) $order->get_shipping_city() ) : '';
		$shipping_address = method_exists( $order, 'get_shipping_address_1' ) ? trim( (string) $order->get_shipping_address_1() ) : '';

		/* Keep address ownership identical to checkout payload construction. A default
		 * shipping country/state alone must not make shipping mapping use a partial
		 * destination while the Mobo checkout payload correctly falls back to billing. */
		if ( '' !== $shipping_country && '' !== $shipping_state && '' !== $shipping_city && '' !== $shipping_address ) {
			return 'shipping';
		}
		return 'billing';
	}

	/**
	 * Get the WooCommerce shipping method stored on the order.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	private function get_order_wc_shipping_method_context( $order ) {
		if ( ! $order || ! method_exists( $order, 'get_items' ) ) {
			return new WP_Error( 'mobo_core_invalid_order', 'Invalid WooCommerce order.' );
		}

		$real_methods   = array();
		$legacy_methods = array();
		foreach ( $order->get_items( 'shipping' ) as $shipping_item ) {
			$method_id   = method_exists( $shipping_item, 'get_method_id' ) ? sanitize_key( (string) $shipping_item->get_method_id() ) : '';
			$instance_id = method_exists( $shipping_item, 'get_instance_id' ) ? absint( $shipping_item->get_instance_id() ) : 0;
			$title       = method_exists( $shipping_item, 'get_name' ) ? sanitize_text_field( (string) $shipping_item->get_name() ) : '';
			$mobo_shipping_id = method_exists( $shipping_item, 'get_meta' ) ? absint( $shipping_item->get_meta( '_mobo_shipping_id', true ) ) : 0;
			if ( '' === $method_id ) {
				continue;
			}

			$context = array(
				'methodId'       => $method_id,
				'instanceId'     => $instance_id,
				'title'          => '' !== $title ? $title : $method_id,
				'moboShippingId' => $mobo_shipping_id,
			);
			$key = $method_id . ':' . $instance_id . ':' . $mobo_shipping_id;

			/* Mapping-only policy: retired Mobo shipping lines are legacy evidence only. */
			if ( 'mobo_core_shipping' === $method_id || $mobo_shipping_id > 0 ) {
				$legacy_methods[ $key ] = $context;
			} else {
				$real_methods[ $method_id . ':' . $instance_id ] = $context;
			}
		}

		/* Mobo accepts one shipping_id for the whole remote order. Silently choosing the
		 * first WooCommerce package would buy the order with an arbitrary delivery mode. */
		if ( count( $real_methods ) > 1 ) {
			return new WP_Error( 'mobo_core_wc_shipping_method_ambiguous', 'این سفارش بیش از یک روش ارسال WooCommerce دارد و نمی‌توان یک shipping_id واحد ' . Mobo_Core_Source_Brand::name() . ' را با اطمینان انتخاب کرد.' );
		}
		if ( 1 === count( $real_methods ) ) {
			return reset( $real_methods );
		}
		if ( count( $legacy_methods ) > 1 ) {
			return new WP_Error( 'mobo_core_wc_shipping_method_ambiguous', 'سفارش قدیمی بیش از یک روش ارسال ' . Mobo_Core_Source_Brand::name() . ' دارد و انتخاب خودکار امن نیست.' );
		}
		if ( 1 === count( $legacy_methods ) ) {
			return reset( $legacy_methods );
		}

		return new WP_Error( 'mobo_core_wc_shipping_method_missing', 'در سفارش ووکامرس هیچ روش ارسالی ثبت نشده است؛ بنابراین shipping_id ' . Mobo_Core_Source_Brand::name() . ' قابل انتخاب نیست.' );
	}

	/**
	 * Determine the WooCommerce shipping zone that matches the order destination.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	private function determine_order_shipping_zone_id( $order ) {
		if ( ! class_exists( 'WC_Shipping_Zones' ) || ! $order instanceof WC_Order ) {
			return 0;
		}

		$group = $this->get_order_address_group_for_mobo( $order );
		$destination = array(
			'country'   => 'shipping' === $group ? $order->get_shipping_country() : $order->get_billing_country(),
			'state'     => 'shipping' === $group ? $order->get_shipping_state() : $order->get_billing_state(),
			'postcode'  => 'shipping' === $group ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
			'city'      => 'shipping' === $group ? $order->get_shipping_city() : $order->get_billing_city(),
			'address'   => 'shipping' === $group ? $order->get_shipping_address_1() : $order->get_billing_address_1(),
			'address_2' => 'shipping' === $group ? $order->get_shipping_address_2() : $order->get_billing_address_2(),
		);

		$package = array(
			'destination' => $destination,
			'contents'    => array(),
			'contents_cost' => 0,
			'applied_coupons' => array(),
		);

		$zone = WC_Shipping_Zones::get_zone_matching_package( $package );
		if ( $zone && method_exists( $zone, 'get_id' ) ) {
			return absint( $zone->get_id() );
		}

		return 0;
	}

	private function parse_allowed_ids_option( $key ) {
		$value = Mobo_Core_Settings::get( $key, '' );
		if ( is_array( $value ) ) {
			$parts = $value;
		} else {
			$parts = preg_split( '/[\s,]+/', (string) $value );
		}

		$ids = array();
		foreach ( $parts as $part ) {
			$id = absint( $part );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	private function classify_order( $order ) {
		$mobo = 0;
		$non  = 0;
		if ( ! $order || ! method_exists( $order, 'get_items' ) ) {
			return 'non_mobo_only';
		}
		foreach ( $order->get_items( 'line_item' ) as $line_item ) {
			if ( ! $line_item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product = $line_item->get_product();
			$product_id = absint( $line_item->get_product_id() );
			$variation_id = absint( $line_item->get_variation_id() );
			$captured = 'yes' === (string) $line_item->get_meta( '_mobo_identity_captured', true );
			$is_mobo  = $captured
				? 'yes' === (string) $line_item->get_meta( '_mobo_identity_is_mobo', true )
				: $this->is_mobo_product( $product, $product_id, $variation_id );
			if ( $is_mobo ) {
				$mobo++;
			} else {
				$non++;
			}
		}
		return $this->scenario_from_counts( $mobo, $non );
	}

	private function scenario_from_counts( $mobo, $non ) {
		if ( $mobo > 0 && $non > 0 ) {
			return 'mixed';
		}
		if ( $mobo > 0 ) {
			return 'mobo_only';
		}
		return 'non_mobo_only';
	}

	private function is_mobo_product( $product, $product_id, $variation_id ) {
	return Mobo_Core_Product_Identity_Policy::is_mobo_product( $product, $product_id, $variation_id );
}

	/**
	 * Parse an upstream changedAt value into a Unix timestamp.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	private function parse_changed_at( $value ) {
		if ( is_numeric( $value ) ) {
			return absint( $value );
		}
		$timestamp = ( class_exists( 'Mobo_Core_Environment' ) ? Mobo_Core_Environment::utc_strtotime( (string) $value ) : strtotime( (string) $value ) );
		return false === $timestamp ? 0 : absint( $timestamp );
	}

	/**
	 * Strictly parse an ID coming from Mobo. Do not let strings such as "123abc"
	 * silently become 123 and accidentally satisfy a configured shipping mapping.
	 *
	 * @param mixed $value Remote ID.
	 * @return int
	 */
	private function parse_remote_positive_integer_id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		if ( ! is_string( $value ) ) {
			return 0;
		}
		$value = trim( $value );
		if ( '' === $value || ! preg_match( '/^[0-9]+$/', $value ) ) {
			return 0;
		}
		$value = ltrim( $value, '0' );
		if ( '' === $value ) {
			return 0;
		}
		$max = (string) PHP_INT_MAX;
		if ( strlen( $value ) > strlen( $max ) || ( strlen( $value ) === strlen( $max ) && strcmp( $value, $max ) > 0 ) ) {
			return 0;
		}
		$id = (int) $value;
		return $id > 0 ? $id : 0;
	}

	/**
	 * Validate an authoritative shipping row before it can replace the last known-good snapshot.
	 * Invalid restrictions must fail the whole snapshot: silently dropping a bad state/city list
	 * could otherwise broaden a restricted method into an unrestricted one.
	 *
	 * @param array $method Raw remote method.
	 * @return bool
	 */
	private function remote_shipping_method_shape_is_safe( $method ) {
		if ( isset( $method['status'] ) && is_array( $method['status'] ) ) {
			foreach ( $method['status'] as $status ) {
				if ( ! is_scalar( $status ) ) {
					return false;
				}
			}
		} elseif ( isset( $method['status'] ) && ! is_scalar( $method['status'] ) ) {
			return false;
		}

		/* The Source sends JSON null for "no restriction"; normalize_methods() already
		 * reads null as an empty list, so null is accepted like an absent key. Only a
		 * present non-list value is malformed. */
		foreach ( array( 'countries', 'states', 'cities' ) as $location_key ) {
			if ( ! array_key_exists( $location_key, $method ) || null === $method[ $location_key ] ) {
				continue;
			}
			if ( ! is_array( $method[ $location_key ] ) ) {
				return false;
			}
			foreach ( $method[ $location_key ] as $location ) {
				if ( ! is_array( $location ) ) {
					return false;
				}
				if ( array_key_exists( 'id', $location ) && $this->parse_remote_positive_integer_id( $location['id'] ) <= 0 ) {
					return false;
				}
				if ( ! array_key_exists( 'id', $location ) && ( ! isset( $location['name'] ) || ! is_scalar( $location['name'] ) || '' === trim( (string) $location['name'] ) ) ) {
					return false;
				}
			}
		}

		$numeric_keys = array( 'minimum_weight', 'maximum_weight', 'minimum_subtotal', 'maximum_subtotal', 'minimum_cost', 'maximum_cost', 'round_cost', 'cost' );
		foreach ( $numeric_keys as $numeric_key ) {
			if ( array_key_exists( $numeric_key, $method ) && ! $this->remote_nullable_number_is_safe( $method[ $numeric_key ] ) ) {
				return false;
			}
		}

		if ( array_key_exists( 'rules', $method ) && null !== $method['rules'] ) {
			if ( ! is_array( $method['rules'] ) ) {
				return false;
			}
			foreach ( $method['rules'] as $rule ) {
				if ( ! is_array( $rule ) ) {
					return false;
				}
				foreach ( array( 'minimum_weight', 'maximum_weight', 'minimum_subtotal', 'maximum_subtotal', 'cost' ) as $numeric_key ) {
					if ( array_key_exists( $numeric_key, $rule ) && ! $this->remote_nullable_number_is_safe( $rule[ $numeric_key ] ) ) {
						return false;
					}
				}
			}
		}

		return true;
	}

	/**
	 * Accept null/blank or a finite numeric value from Mobo.
	 *
	 * @param mixed $value Remote numeric field.
	 * @return bool
	 */
	private function remote_nullable_number_is_safe( $value ) {
		if ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
			return true;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return is_finite( (float) $value );
		}
		if ( ! is_string( $value ) ) {
			return false;
		}
		$value = trim( $value );
		/* Remote shipping amounts/bounds are plain decimal strings. Do not accept
		 * scientific notation such as "1e3" and silently reinterpret it. */
		if ( ! preg_match( '/^[+-]?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)$/D', $value ) ) {
			return false;
		}
		return is_finite( (float) $value );
	}

	private function normalize_methods( $methods ) {
		if ( ! is_array( $methods ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $methods as $method ) {
			if ( ! is_array( $method ) ) {
				continue;
			}

			$id = array_key_exists( 'id', $method )
				? $this->parse_remote_positive_integer_id( $method['id'] )
				: ( array_key_exists( 'Id', $method ) ? $this->parse_remote_positive_integer_id( $method['Id'] ) : 0 );
			if ( $id <= 0 ) {
				continue;
			}

			$title    = isset( $method['title'] ) ? (string) $method['title'] : ( isset( $method['Title'] ) ? (string) $method['Title'] : '' );
			$type     = isset( $method['type'] ) ? (string) $method['type'] : ( isset( $method['Type'] ) ? (string) $method['Type'] : '' );
			$desc     = isset( $method['description'] ) ? $method['description'] : ( isset( $method['Description'] ) ? $method['Description'] : null );
			$cost     = array_key_exists( 'cost', $method ) ? $method['cost'] : ( array_key_exists( 'Cost', $method ) ? $method['Cost'] : null );
			if ( isset( $method['status'] ) && is_array( $method['status'] ) ) {
				$status = array_values( array_filter( array_map( 'sanitize_key', $method['status'] ) ) );
			} elseif ( isset( $method['status'] ) && '' !== trim( (string) $method['status'] ) ) {
				$status = array( sanitize_key( (string) $method['status'] ) );
			} else {
				$status = array( 'approved' );
			}
			$rules    = isset( $method['rules'] ) && is_array( $method['rules'] ) ? $this->normalize_shipping_rules( $method['rules'] ) : array();

			if ( in_array( 'suspended', $status, true ) || ( ! empty( $status ) && ! in_array( 'approved', $status, true ) ) ) {
				continue;
			}

			$normalized[ $id ] = array(
				'id'               => $id,
				'type'             => sanitize_key( $type ),
				'status'           => $status,
				'title'            => sanitize_text_field( '' !== $title ? $title : ( 'Mobo shipping #' . $id ) ),
				'description'      => is_null( $desc ) ? '' : sanitize_textarea_field( (string) $desc ),
				'minimum_weight'   => $this->nullable_number( isset( $method['minimum_weight'] ) ? $method['minimum_weight'] : null ),
				'maximum_weight'   => $this->nullable_number( isset( $method['maximum_weight'] ) ? $method['maximum_weight'] : null ),
				'minimum_subtotal' => $this->nullable_number( isset( $method['minimum_subtotal'] ) ? $method['minimum_subtotal'] : null ),
				'maximum_subtotal' => $this->nullable_number( isset( $method['maximum_subtotal'] ) ? $method['maximum_subtotal'] : null ),
				'minimum_cost'     => $this->nullable_number( isset( $method['minimum_cost'] ) ? $method['minimum_cost'] : null ),
				'maximum_cost'     => $this->nullable_number( isset( $method['maximum_cost'] ) ? $method['maximum_cost'] : null ),
				'round_cost'       => $this->nullable_number( isset( $method['round_cost'] ) ? $method['round_cost'] : null ),
				'cost'             => $this->nullable_number( $cost ),
				'position'         => isset( $method['position'] ) ? intval( $method['position'] ) : PHP_INT_MAX,
				'countries'        => $this->normalize_location_items( isset( $method['countries'] ) ? $method['countries'] : array() ),
				'states'           => $this->normalize_location_items( isset( $method['states'] ) ? $method['states'] : array() ),
				'cities'           => $this->normalize_location_items( isset( $method['cities'] ) ? $method['cities'] : array() ),
				'rules'            => $rules,
				'created'          => isset( $method['created'] ) && is_array( $method['created'] ) ? $method['created'] : array(),
			);
		}

		uasort( $normalized, function( $a, $b ) {
			if ( $a['position'] === $b['position'] ) {
				return $a['id'] <=> $b['id'];
			}
			return $a['position'] <=> $b['position'];
		} );

		return array_values( $normalized );
	}

	private function normalize_shipping_rules( $rules ) {
		$normalized = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$normalized[] = array(
				'minimum_weight'   => $this->nullable_number( isset( $rule['minimum_weight'] ) ? $rule['minimum_weight'] : null ),
				'maximum_weight'   => $this->nullable_number( isset( $rule['maximum_weight'] ) ? $rule['maximum_weight'] : null ),
				'minimum_subtotal' => $this->nullable_number( isset( $rule['minimum_subtotal'] ) ? $rule['minimum_subtotal'] : null ),
				'maximum_subtotal' => $this->nullable_number( isset( $rule['maximum_subtotal'] ) ? $rule['maximum_subtotal'] : null ),
				'cost'             => $this->nullable_number( isset( $rule['cost'] ) ? $rule['cost'] : null ),
			);
		}
		return $normalized;
	}

	private function normalize_location_items( $items ) {
		if ( ! is_array( $items ) ) {
			return array();
		}
		$normalized = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$normalized[] = array(
				'id'        => isset( $item['id'] ) ? $this->parse_remote_positive_integer_id( $item['id'] ) : 0,
				'name'      => isset( $item['name'] ) ? sanitize_text_field( (string) $item['name'] ) : '',
				'latitude'  => $this->nullable_number( isset( $item['latitude'] ) ? $item['latitude'] : null ),
				'longitude' => $this->nullable_number( isset( $item['longitude'] ) ? $item['longitude'] : null ),
			);
		}
		return $normalized;
	}

	private function nullable_number( $value ) {
		if ( ! $this->remote_nullable_number_is_safe( $value ) || null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
			return null;
		}
		$number = (float) $value;
		return is_finite( $number ) ? $number : null;
	}

	private function is_shipping_runtime_enabled() {
		return Mobo_Core_Order_Submission_Policy::is_shipping_runtime_enabled();
	}

	private function sanitize_scenario( $scenario ) {
		$scenario = sanitize_key( (string) $scenario );
		return array_key_exists( $scenario, $this->get_scenarios() ) ? $scenario : 'mobo_only';
	}

	private function sanitize_time_slot( $slot ) {
		$slot = sanitize_key( (string) $slot );
		return in_array( $slot, array( 'before12', 'after12' ), true ) ? $slot : 'before12';
	}

	private function is_order_submission_enabled() {
		return Mobo_Core_Order_Submission_Policy::is_enabled();
	}
}
