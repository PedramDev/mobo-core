<?php
/**
 * Price calculator.
 *
 * Mirrors legacy set_variant_prices() behavior:
 *
 * 1. Base:
 *    price        = API price
 *    comparePrice = API comparePrice
 *
 * 2. If comparePrice exists and global_product_auto_compare_price = 1:
 *    regular_price = comparePrice
 *    sale_price    = price
 *
 * 3. Otherwise:
 *    regular_price = price
 *    sale_price    = empty
 *
 * 4. If mobo_additional_price exists on the current variation/object:
 *    regular/sale + mobo_additional_price
 *    every parent/global pricing rule is skipped. This is the highest-priority
 *    Mobo pricing override.
 *
 * 5. Otherwise, if a parent-level product percentage override is enabled:
 *    regular/sale * (1 + percentage / 100).
 *
 * 6. Otherwise mobo_price_type is used:
 *    - static-price      => + global_additional_price
 *    - static-percentage => * (1 + global_additional_percentage / 100)
 *    - dynamic-price     => first active matching condition from mobo_dynamic_price
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mobo_Core_Price_Calculator {

	/**
	 * Legacy rules.
	 *
	 * @var Mobo_Core_Legacy_Rules
	 */
	private $rules;

	/**
	 * Constructor.
	 *
	 * @param Mobo_Core_Legacy_Rules $rules Legacy rules.
	 */
	public function __construct( Mobo_Core_Legacy_Rules $rules ) {
		$this->rules = $rules;
	}

	/**
	 * Calculate regular and sale prices for a product or variation.
	 *
	 * @param int    $object_id Product/variation ID. Can be 0 for new objects.
	 * @param mixed  $price API price.
	 * @param mixed  $compare_price API comparePrice.
	 * @param string $context Context: product|variation.
	 * @return array
	 */
	public function calculate_price_pair( $object_id, $price, $compare_price, $context, $parent_id = 0 ) {
		/* B2/B15: a missing (null/empty), zero or negative Source price means the
		 * Source has no sellable price. The object must become NOT purchasable
		 * (empty WooCommerce price) until a valid price arrives. It must never be
		 * sold at 0, at "markup only", or at a stale previous price. */
		if ( self::is_unavailable_source_price( $price ) ) {
			return self::unavailable_price_pair( null === $price || '' === $price ? 'source-price-missing' : 'source-price-not-positive' );
		}
		if ( self::is_unavailable_source_price( $compare_price ) ) {
			$compare_price = null;
		}

		if ( ! class_exists( 'Mobo_Core_Money_Policy' ) ) {
			return $this->invalid_price_pair( 'Mobo monetary policy is unavailable.' );
		}
		$money_compatibility = Mobo_Core_Money_Policy::assert_compatible();
		if ( is_wp_error( $money_compatibility ) ) {
			// Only an explicit store-currency choice can enable a mismatch bridge.
			// Other monetary errors retain the V1 fail-closed behavior.
			if ( 'mobo_core_money_unit_mismatch' !== $money_compatibility->get_error_code() ) {
				return $this->invalid_price_pair( $money_compatibility->get_error_message() );
			}
			$pricing_context = Mobo_Core_Money_Policy::pricing_conversion_context();
			if ( is_wp_error( $pricing_context ) ) {
				return $this->invalid_price_pair( $pricing_context->get_error_message() );
			}
			if ( ! class_exists( 'Mobo_Core_Money_Price_Input_Plan' ) ) {
				return $this->invalid_price_pair( 'Price input currency conversion is unavailable.' );
			}
			$plan = Mobo_Core_Money_Price_Input_Plan::prepare(
				$price, $compare_price, $pricing_context['id'], $pricing_context['row'],
				$pricing_context['store'], $pricing_context['preference'], $pricing_context['digits'],
				Mobo_Core_Money_Price_Input_Plan::ROUNDING_UP
			);
			if ( empty( $plan['ok'] ) ) {
				return $this->invalid_price_pair( 'Price input conversion rejected: ' . sanitize_key( (string) ( $plan['code'] ?? 'unknown' ) ) );
			}
			// Source amounts and their postmeta are not changed. All downstream fixed
			// margins/thresholds are evaluated in WooCommerce store currency.
			$store_price = (string) $plan['price'];
			$store_compare = $plan['comparePrice'];
			$pair = $this->calculate_prevalidated_price_pair(
				$object_id, $store_price, $store_compare, $context, $parent_id,
				(float) $store_price, null === $store_compare ? null : (float) $store_compare
			);
			if ( empty( $pair['error'] ) && empty( $pair['unavailable'] ) ) {
				$pair['money_source_unit'] = (string) $plan['sourceUnit'];
				$pair['money_store_unit'] = (string) $plan['targetUnit'];
				$pair['money_converted_once'] = true;
				$pair['money_store_price']    = $store_price; /* G3: cost basis in store currency */
			}
			return $pair;
		}
		$price_valid = Mobo_Core_Money_Policy::validate_source_amount( $price );
		if ( is_wp_error( $price_valid ) ) {
			return $this->invalid_price_pair( $price_valid->get_error_message() );
		}
		$normalized_price = Mobo_Core_Money_Policy::normalize_source_number( $price );
		if ( null === $normalized_price ) {
			return $this->invalid_price_pair( 'API price is present but is not a valid numeric value.' );
		}

		$normalized_compare_price = null;
		if ( null !== $compare_price && '' !== $compare_price ) {
			$compare_valid = Mobo_Core_Money_Policy::validate_source_amount( $compare_price );
			if ( is_wp_error( $compare_valid ) ) {
				return $this->invalid_price_pair( $compare_valid->get_error_message() );
			}
			$normalized_compare_price = Mobo_Core_Money_Policy::normalize_source_number( $compare_price );
			if ( null === $normalized_compare_price ) {
				return $this->invalid_price_pair( 'API comparePrice is present but is not a valid numeric value.' );
			}
		}

        return $this->calculate_prevalidated_price_pair(
            $object_id, $price, $compare_price, $context, $parent_id,
            $normalized_price, $normalized_compare_price
        );
    }

    /**
     * STAGED ONLY: preview the legacy markup and comparePrice calculation using
     * exact, owner-verified store-currency INPUTS. This is NOT invoked from Sync,
     * Reprice, Shipping, Checkout, or any hook. V1 calculate_price_pair() keeps
     * its original strict mismatch gate until all financial boundaries are proven.
     */
    public function preview_converted_price_pair( $object_id, $price, $compare_price,
        $context, $parent_id, $owner_connection_id, $connection_row,
        $woo_currency, $target_preference, $woo_digits ) {
        if ( ! class_exists( 'Mobo_Core_Money_Price_Input_Plan' ) ) {
            return $this->invalid_price_pair( 'Conversion input planner is unavailable.' );
        }
        $plan = Mobo_Core_Money_Price_Input_Plan::prepare(
            $price, $compare_price, $owner_connection_id, $connection_row,
            $woo_currency, $target_preference, $woo_digits
        );
        if ( empty( $plan['ok'] ) || ! empty( $plan['runtimeEnabled'] ) ) {
            return $this->invalid_price_pair( 'Staged conversion input rejected: ' . (string) ( $plan['code'] ?? 'unknown' ) );
        }
        // Values are canonical integer strings from the exact converter.
        // The existing profit/threshold algorithm expects WooCommerce units.
        $store_price = (string) $plan['price'];
        $store_compare = $plan['comparePrice'];
        $preview = $this->calculate_prevalidated_price_pair(
            $object_id, $store_price, $store_compare, $context, $parent_id,
            (float) $store_price, null === $store_compare ? null : (float) $store_compare
        );
        $preview['preview_only'] = true;
        $preview['source_unit'] = (string) $plan['sourceUnit'];
        $preview['store_unit'] = (string) $plan['targetUnit'];
        $preview['runtime_enabled'] = false;
        return $preview;
    }

    /** Reuse the canonical pricing algorithm; no duplicated markup rules. */
    private function calculate_prevalidated_price_pair( $object_id, $price, $compare_price,
        $context, $parent_id, $normalized_price, $normalized_compare_price ) {
		$options = $this->rules->get_options();

		$auto_compare = isset( $options['global_product_auto_compare_price'] )
			? (string) $options['global_product_auto_compare_price']
			: '0';

		/* C3: keep Source precision. The historical intval() silently truncated
		 * decimal Source prices (19.99 -> 19) in the same-unit path. Integer prices
		 * produce exactly the same output as before. */
		if ( null === $normalized_price || (float) $normalized_price <= 0 ) {
			return self::unavailable_price_pair( 'source-price-not-positive' );
		}
		$base_price   = (float) $normalized_price;
		$regular_base = $base_price;
		$sale_base    = '';
		/* Coverage audit 3: the cost basis (Source price in store units) is the
		 * floor rounding may never cross. */
		$this->cost_basis       = $base_price;
		$this->cost_basis_object = absint( $object_id );

		if ( null !== $compare_price && '' !== $compare_price && '1' === $auto_compare ) {
			/*
			 * WooCommerce requires a sale price to be strictly lower than the
			 * regular price. A source comparePrice that is equal to or below the
			 * source price is not a valid sale reference; treating it as regular
			 * would produce sale >= regular and WooCommerce will normalize the sale
			 * away during save, making our durable postcondition impossible.
			 *
			 * Fail-safe interpretation: only a strictly higher comparePrice creates
			 * a sale pair. Otherwise the source price remains the ordinary regular/
			 * active price and sale is empty.
			 */
			if ( $normalized_compare_price > $normalized_price ) {
				$regular_base = (float) $normalized_compare_price;
				$sale_base    = $base_price;
			}
		}

		$product_override = class_exists( 'Mobo_Core_Product_Pricing_Policy' )
			? Mobo_Core_Product_Pricing_Policy::resolve_for_object( $object_id, $parent_id, $context )
			: array( 'enabled' => false );
		if ( ! empty( $product_override['error'] ) ) {
			return $this->invalid_price_pair( 'Mobo product pricing override identity is ambiguous: ' . sanitize_text_field( (string) $product_override['error'] ) );
		}

		/* Coverage audit 1: a store upgraded from 10.33.x keeps the 10.33.67
		 * precedence (parent percentage override above the variation's fixed
		 * add-on) until an administrator opts in; a forced update must not
		 * re-price silently. */
		$legacy_precedence = class_exists( 'Mobo_Core_Pricing_Legacy_Semantics' ) && Mobo_Core_Pricing_Legacy_Semantics::legacy_markup_precedence();
		if ( $legacy_precedence && ! empty( $product_override['enabled'] ) ) {
			$percentage = isset( $product_override['value'] ) && is_numeric( $product_override['value'] ) ? (float) $product_override['value'] : 0.0;
			$factor = 1 + ( $percentage / 100 );
			return $this->format_pair(
				(float) $regular_base * $factor,
				'' !== $sale_base ? (float) $sale_base * $factor : '',
				$price,
				$compare_price,
				$options,
				'product-percentage-override',
				$context
			);
		}

		/* A variation/object-specific fixed profit is the strongest valid pricing
		 * intent. Identity/ownership ambiguity still fails closed before any price
		 * mutation, but this value wins over parent and global pricing rules. */
		$additional_price = $this->get_object_additional_price( $object_id );

		if ( null !== $additional_price ) {
			$regular_price = (float) $regular_base + $additional_price;
			$sale_price    = '';

			if ( '' !== $sale_base ) {
				$sale_price = (float) $sale_base + $additional_price;
			}

			return $this->format_pair(
				$regular_price,
				$sale_price,
				$price,
				$compare_price,
				$options,
				'object-additional-price',
				$context
			);
		}

		/* Parent-level custom pricing is below a variation-specific fixed profit, but
		 * above the global pricing policy. */
		if ( ! empty( $product_override['enabled'] ) ) {
			$percentage = isset( $product_override['value'] ) && is_numeric( $product_override['value'] ) ? (float) $product_override['value'] : 0.0;
			$factor = 1 + ( $percentage / 100 );
			$regular_price = (float) $regular_base * $factor;
			$sale_price = '';
			if ( '' !== $sale_base ) {
				$sale_price = (float) $sale_base * $factor;
			}
			return $this->format_pair(
				$regular_price,
				$sale_price,
				$price,
				$compare_price,
				$options,
				'product-percentage-override',
				$context
			);
		}

		$price_type = isset( $options['mobo_price_type'] )
			? sanitize_key( (string) $options['mobo_price_type'] )
			: 'static-price';

		switch ( $price_type ) {
			default:
			case 'static-price':
				return $this->calculate_static_price_pair(
					$regular_base,
					$sale_base,
					$price,
					$compare_price,
					$options,
					$context
				);

			case 'static-percentage':
				return $this->calculate_static_percentage_pair(
					$regular_base,
					$sale_base,
					$price,
					$compare_price,
					$options,
					$context
				);

			case 'dynamic-price':
				return $this->calculate_dynamic_price_pair(
					$regular_base,
					$sale_base,
					$price,
					$compare_price,
					$options,
					$context
				);
		}
	}

	/**
	 * Legacy static-price:
	 * regular/sale + global_additional_price.
	 *
	 * @param int        $regular_base Regular base.
	 * @param int|string $sale_base Sale base or empty.
	 * @param mixed      $raw_price Raw API price.
	 * @param mixed      $raw_compare_price Raw API compare price.
	 * @param array      $options Options.
	 * @param string     $context Context.
	 * @return array
	 */
	private function calculate_static_price_pair( $regular_base, $sale_base, $raw_price, $raw_compare_price, $options, $context ) {
		$static_price = isset( $options['global_additional_price'] )
			? intval( $options['global_additional_price'] )
			: 0;

		$regular_price = (float) $regular_base + $static_price;
		$sale_price    = '';

		if ( '' !== $sale_base ) {
			$sale_price = (float) $sale_base + $static_price;
		}

		return $this->format_pair(
			$regular_price,
			$sale_price,
			$raw_price,
			$raw_compare_price,
			$options,
			'static-price',
			$context
		);
	}

	/**
	 * Static percentage:
	 * regular/sale * (1 + percentage / 100)
	 *
	 * Examples:
	 * 20  => 1.20
	 * 50  => 1.50
	 * 100 => 2.00
	 *
	 * @param int        $regular_base Regular base.
	 * @param int|string $sale_base Sale base or empty.
	 * @param mixed      $raw_price Raw API price.
	 * @param mixed      $raw_compare_price Raw API compare price.
	 * @param array      $options Options.
	 * @param string     $context Context.
	 * @return array
	 */
	private function calculate_static_percentage_pair( $regular_base, $sale_base, $raw_price, $raw_compare_price, $options, $context ) {
		$percentage = isset( $options['global_additional_percentage'] )
			? wc_format_decimal( $options['global_additional_percentage'] )
			: '0';

		$percentage = is_numeric( $percentage ) ? (float) $percentage : 0.0;

		if ( $percentage < 0 ) {
			$percentage = 0.0;
		}

		$factor = 1 + ( $percentage / 100 );

		$regular_price = (float) $regular_base * $factor;
		$sale_price    = '';

		if ( '' !== $sale_base ) {
			$sale_price = (float) $sale_base * $factor;
		}

		return $this->format_pair(
			$regular_price,
			$sale_price,
			$raw_price,
			$raw_compare_price,
			$options,
			'static-percentage',
			$context
		);
	}

	/**
	 * Legacy dynamic-price:
	 * Check conditions against raw API price, not comparePrice.
	 * First active matching condition wins.
	 *
	 * mobo_dynamic_price JSON shape:
	 * [
	 *   {
	 *     "is_active": "true",
	 *     "low": "100000",
	 *     "high": "500000",
	 *     "benefit_type": "static",
	 *     "benefit": "50000"
	 *   }
	 * ]
	 *
	 * benefit_type:
	 * - static     => + benefit
	 * - percentage => * floatval('1.' . benefit)
	 *
	 * @param int        $regular_base Regular base.
	 * @param int|string $sale_base Sale base or empty.
	 * @param mixed      $raw_price Raw API price.
	 * @param mixed      $raw_compare_price Raw API compare price.
	 * @param array      $options Options.
	 * @param string     $context Context.
	 * @return array
	 */
	private function calculate_dynamic_price_pair( $regular_base, $sale_base, $raw_price, $raw_compare_price, $options, $context ) {
		$conditions_json = isset( $options['mobo_dynamic_price'] )
			? (string) $options['mobo_dynamic_price']
			: '';

		$conditions = json_decode( $conditions_json, true );

		if ( ! is_array( $conditions ) ) {
			return $this->format_pair(
				$regular_base,
				$sale_base,
				$raw_price,
				$raw_compare_price,
				$options,
				'dynamic-price-no-match',
				$context
			);
		}

		/* Range selection keeps the historical integer semantics: rows are
		 * contiguous integers (next.low = previous.high + 1), a high of 0 means
		 * "no upper limit" and the first active matching row wins. */
		$api_price     = intval( $raw_price );
		$regular_price = (float) $regular_base;
		$sale_price    = $sale_base;
		$applied_type  = 'dynamic-price';

		$condition = class_exists( 'Mobo_Core_Dynamic_Price_Rules' ) ? Mobo_Core_Dynamic_Price_Rules::match( $conditions, $api_price ) : null;
		if ( null === $condition && class_exists( 'Mobo_Core_Dynamic_Price_Rules' ) ) {
			/* B12: a gap (disabled row, capped last row) must not silently sell at
			 * cost. Fall back to the base markup: the nearest active rule. */
			$condition    = Mobo_Core_Dynamic_Price_Rules::fallback( $conditions, $api_price );
			$applied_type = 'dynamic-price-fallback';
		}

		if ( is_array( $condition ) ) {
			$benefit_type = isset( $condition['benefit_type'] )
				? sanitize_key( (string) $condition['benefit_type'] )
				: 'static';

			/* Owner decision Q23: the benefit applies exactly as written, for every
			 * store (the 10.33.67 digits-only reading is gone). */
			$parsed        = Mobo_Core_Dynamic_Price_Rules::parse_benefit( isset( $condition['benefit'] ) ? $condition['benefit'] : '0', $benefit_type );
			$benefit_value = (float) $parsed['value'];
			if ( ! empty( $parsed['ambiguous'] ) ) {
				self::report_ambiguous_benefit( (string) $condition['benefit'] );
			}
			if ( ! empty( $parsed['problem'] ) ) {
				self::report_benefit_problem( (string) $condition['benefit'], (string) $parsed['problem'], $benefit_value, $benefit_type );
			}

			if ( 'static' === $benefit_type ) {
				$regular_price = (float) $regular_base + $benefit_value;

				if ( '' !== $sale_base ) {
					$sale_price = (float) $sale_base + $benefit_value;
				}
			} else {
				$factor = 1 + ( $benefit_value / 100 );

				$regular_price = (float) $regular_base * $factor;

				if ( '' !== $sale_base ) {
					$sale_price = (float) $sale_base * $factor;
				}
			}

			return $this->format_pair(
				$regular_price,
				$sale_price,
				$raw_price,
				$raw_compare_price,
				$options,
				$applied_type,
				$context
			);
		}

		return $this->format_pair(
			$regular_price,
			$sale_price,
			$raw_price,
			$raw_compare_price,
			$options,
			'dynamic-price-no-match',
			$context
		);
	}

	/**
	 * Get per-product/per-variation additional price.
	 *
	 * Legacy meta:
	 * mobo_additional_price
	 *
	 * If this value exists and is greater than zero,
	 * global pricing rules must not be applied.
	 *
	 * @param int $object_id Product/variation ID.
	 * @return int|null
	 */
	/**
	 * Q23: a static benefit like "50.000" was read as 50000 (thousands) - report
	 * it once per distinct value so the merchant can write it unambiguously.
	 *
	 * @param string $raw Stored benefit.
	 * @return void
	 */
	private static function report_ambiguous_benefit( $raw ) {
		$key  = substr( sanitize_text_field( (string) $raw ), 0, 32 );
		$done = get_option( 'mobo_core_ambiguous_benefits_reported', array() );
		$done = is_array( $done ) ? $done : array();
		if ( isset( $done[ $key ] ) || count( $done ) >= 50 ) {
			return;
		}
		$done[ $key ] = time();
		update_option( 'mobo_core_ambiguous_benefits_reported', $done, false );
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::record(
				'pricing_rule_benefit_ambiguous',
				array(
					'severity'    => 'warn',
					'scope'       => 'config',
					'object_type' => 'site',
					'object_id'   => 'benefit_' . md5( $key ),
					'title'       => sprintf( 'سود ثابت «%s» در قیمت‌گذاری پویا مبهم است و %s در نظر گرفته شد؛ لطفاً آن را بدون نقطه بنویسید', $key, number_format( (float) str_replace( '.', '', $key ) ) ),
					'detail'      => 'Static benefit with three digits after a single dot was read as thousands.',
					'data'        => array( 'benefit' => $key ),
				)
			);
		}
	}

	/**
	 * A benefit that could not be read exactly as written: negative (applied as
	 * 0) or with leftover characters (applied as its digits, the 10.33.67
	 * reading). Reported once per distinct value.
	 *
	 * @param string $raw     Stored benefit.
	 * @param string $problem negative|unrecognized|percent_separator|unit_mismatch.
	 * @param float  $applied Value applied.
	 * @param string $type    static|percentage.
	 * @return void
	 */
	/** Exact value for messages: 12.5 stays "12.5" (number_format() would show 13). */
	public static function format_benefit_number( $value ) {
		$value = (float) $value;
		if ( abs( $value - round( $value ) ) < 0.000001 ) {
			return number_format( $value );
		}
		return rtrim( rtrim( number_format( $value, 4, '.', ',' ), '0' ), '.' );
	}

	private static function report_benefit_problem( $raw, $problem, $applied, $type = 'static' ) {
		$key  = substr( sanitize_text_field( (string) $raw ), 0, 32 ) . '|' . sanitize_key( (string) $problem );
		$done = get_option( 'mobo_core_ambiguous_benefits_reported', array() );
		$done = is_array( $done ) ? $done : array();
		if ( isset( $done[ $key ] ) || count( $done ) >= 50 ) {
			return;
		}
		$done[ $key ] = time();
		update_option( 'mobo_core_ambiguous_benefits_reported', $done, false );
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		$shown   = substr( sanitize_text_field( (string) $raw ), 0, 32 );
		$applied_text = self::format_benefit_number( $applied ) . ( 'percentage' === $type ? '٪' : '' );
		$catalog = array(
			'negative'          => array( 'pricing_rule_benefit_negative', sprintf( 'سود «%s» در قیمت‌گذاری پویا منفی است و ۰ در نظر گرفته شد (سود هرگز منفی اعمال نمی‌شود)؛ لطفاً آن را اصلاح کنید', $shown ), 'Negative dynamic-price benefit applied as 0.' ),
			'unrecognized'      => array( 'pricing_rule_benefit_unrecognized', sprintf( 'سود «%s» در قیمت‌گذاری پویا کاراکتر ناشناخته دارد و مثل نسخه قبل %s در نظر گرفته شد؛ لطفاً آن را فقط با عدد بنویسید', $shown, $applied_text ), 'Dynamic-price benefit with leftover characters applied as its digits (10.33.67 reading).' ),
			'percent_separator' => array( 'pricing_rule_benefit_ambiguous', sprintf( 'سود درصدی «%s» مبهم است و مثل نسخه قبل %s در نظر گرفته شد؛ اگر منظور عدد اعشاری است آن را با نقطه بنویسید (مثلاً 12.5)', $shown, $applied_text ), 'Percentage benefit with a separator followed by 1-2 digits kept the 10.33.67 reading.' ),
			'unit_mismatch'     => array( 'pricing_rule_benefit_unit_mismatch', sprintf( 'واحد سود «%s» با نوع قاعده (%s) نمی‌خواند؛ %s در نظر گرفته شد. نوع قاعده یا مقدار را اصلاح کنید', $shown, 'percentage' === $type ? 'درصدی' : 'مبلغ ثابت', $applied_text ), 'Dynamic-price benefit unit does not match the rule type.' ),
		);
		$entry = isset( $catalog[ $problem ] ) ? $catalog[ $problem ] : $catalog['unrecognized'];
		Mobo_Core_Problem_Report::record(
			$entry[0],
			array(
				'severity'    => 'warn',
				'scope'       => 'config',
				'object_type' => 'site',
				'object_id'   => 'benefit_' . md5( $key ),
				'title'       => $entry[1],
				'detail'      => $entry[2],
				'data'        => array( 'benefit' => $shown, 'problem' => sanitize_key( (string) $problem ), 'applied' => (float) $applied ),
			)
		);
	}

	/** @var float Coverage audit 3: cost basis of the price being calculated. */
	private $cost_basis = 0.0;
	/** @var int Object whose price is being calculated. */
	private $cost_basis_object = 0;

	/**
	 * Coverage audit 3: once per product, report that rounding was pushed up to
	 * stay at or above the Source cost.
	 *
	 * @param int $object_id Product/variation.
	 * @return void
	 */
	private static function report_rounding_floor( $object_id ) {
		$object_id = absint( $object_id );
		if ( $object_id <= 0 ) {
			return;
		}
		/* Review 7: a per-product meta flag (written once) instead of rewriting a
		 * 500-entry option per product; one aggregated site report per run. */
		if ( '' !== (string) get_post_meta( $object_id, '_mobo_rounding_floor_reported', true ) ) {
			return;
		}
		update_post_meta( $object_id, '_mobo_rounding_floor_reported', time() );
		self::$rounding_floor_hits[] = $object_id;
		if ( 1 === count( self::$rounding_floor_hits ) ) {
			if ( class_exists( 'Mobo_Core_Environment' ) && method_exists( 'Mobo_Core_Environment', 'on_shutdown' ) ) {
				Mobo_Core_Environment::on_shutdown( array( __CLASS__, 'flush_rounding_floor_report' ) );
			} else {
				self::flush_rounding_floor_report(); // No shutdown wrapper (disabled-function safe): report now.
			}
		}
	}

	/** @var int[] Products floored in this request (review 7). */
	private static $rounding_floor_hits = array();

	/** One aggregated problem report per request (count + sample). */
	public static function flush_rounding_floor_report() {
		if ( empty( self::$rounding_floor_hits ) ) {
			return;
		}
		$hits = array_values( array_unique( array_map( 'absint', self::$rounding_floor_hits ) ) );
		self::$rounding_floor_hits = array();
		/* Review2 6: a running total across runs (each product counted once - its
		 * meta flag is written once); the sample keeps the latest ids. */
		$total = get_option( 'mobo_core_rounding_floor_total', array() );
		$total = is_array( $total ) ? $total : array();
		$total['count']  = absint( $total['count'] ?? 0 ) + count( $hits );
		$total['sample'] = array_slice( array_values( array_unique( array_merge( $hits, array_map( 'absint', (array) ( $total['sample'] ?? array() ) ) ) ) ), 0, 20 );
		update_option( 'mobo_core_rounding_floor_total', $total, false );
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		Mobo_Core_Problem_Report::record(
			'price_rounding_below_cost',
			array(
				'severity'    => 'info',
				'scope'       => 'config',
				'object_type' => 'site',
				'object_id'   => 'price_rounding',
				'title'       => 'گرد کردن قیمت به پایین، قیمت برخی محصولات را کمتر از قیمت خرید از منبع می‌کرد؛ قیمت آن‌ها به بالا گرد شد',
				'detail'      => 'Rounding down/nearest would have priced below the Source cost; rounded up instead.',
				'data'        => array( 'count' => $total['count'], 'lastRun' => count( $hits ), 'sample' => $total['sample'] ),
			)
		);
	}

	private function get_object_additional_price( $object_id ) {
		$object_id = absint( $object_id );

		if ( $object_id <= 0 ) {
			return null;
		}

		/* A decimal entered in the variation UI after the update is applied as written;
		 * an older stored value keeps its 10.33.67 (absint) reading, so a forced update
		 * never changes its price silently (see additional_price_reading()). */
		if ( class_exists( 'Mobo_Core_Product_Pricing_Policy' ) && method_exists( 'Mobo_Core_Product_Pricing_Policy', 'object_additional_price' ) ) {
			return Mobo_Core_Product_Pricing_Policy::object_additional_price( $object_id );
		}
		$legacy = absint( get_post_meta( $object_id, 'mobo_additional_price', true ) );
		return $legacy > 0 ? (float) $legacy : null;
	}

	/**
	 * Format and filter price pair.
	 *
	 * @param mixed  $regular_price Regular price.
	 * @param mixed  $sale_price Sale price or empty.
	 * @param mixed  $raw_price Raw API price.
	 * @param mixed  $raw_compare_price Raw compare price.
	 * @param array  $options Legacy options.
	 * @param string $price_type Applied price type.
	 * @param string $context Context.
	 * @return array
	 */
	private function format_pair( $regular_price, $sale_price, $raw_price, $raw_compare_price, $options, $price_type, $context ) {
		$regular_price = is_numeric( $regular_price ) ? max( 0, (float) $regular_price ) : null;
		$sale_price    = is_numeric( $sale_price ) ? max( 0, (float) $sale_price ) : '';

		/* B11: optional rounding after markup, in store currency. The default
		 * ("none") keeps the historical output unchanged. */
		if ( class_exists( 'Mobo_Core_Price_Rounding' ) ) {
			$rounded       = Mobo_Core_Price_Rounding::round_pair( $regular_price, $sale_price, null, $this->cost_basis );
			$regular_price = $rounded[0];
			$sale_price    = $rounded[1];
			if ( ! empty( $rounded[2] ) ) {
				self::report_rounding_floor( $this->cost_basis_object );
			}
		}

		/* E4: rounding (or a tiny converted amount) must never hand WooCommerce a
		 * zero price, which it sells for free. A non-positive sale is dropped; a
		 * non-positive regular price makes the object unavailable (visible, data
		 * kept, not purchasable), exactly like a missing Source price. */
		if ( null !== $regular_price && $regular_price <= 0 ) {
			return self::unavailable_price_pair( 'calculated-price-not-positive' );
		}
		if ( '' !== $sale_price && (float) $sale_price <= 0 ) {
			$sale_price = '';
		}

		$pair = array(
			'regular_price' => null === $regular_price ? null : wc_format_decimal( $regular_price ),
			'sale_price'    => '' === $sale_price ? '' : wc_format_decimal( $sale_price ),
			'error'         => '',
			'policy_type'   => sanitize_key( (string) $price_type ),
		);

		/**
		 * Final compatibility filter.
		 *
		 * @param array  $pair Pair with regular_price and sale_price.
		 * @param mixed  $raw_price Raw API price.
		 * @param mixed  $raw_compare_price Raw API compare price.
		 * @param array  $options Legacy options.
		 * @param string $price_type Applied price type.
		 * @param string $context Context.
		 */
		$filtered_pair = apply_filters(
			'mobo_core_calculated_price_pair',
			$pair,
			$raw_price,
			$raw_compare_price,
			$options,
			$price_type,
			$context
		);

		$final_pair = ! is_array( $filtered_pair )
			? $pair
			: array(
				'regular_price' => array_key_exists( 'regular_price', $filtered_pair ) ? $filtered_pair['regular_price'] : $pair['regular_price'],
				'sale_price'    => array_key_exists( 'sale_price', $filtered_pair ) ? $filtered_pair['sale_price'] : $pair['sale_price'],
				'error'         => isset( $filtered_pair['error'] ) ? sanitize_text_field( (string) $filtered_pair['error'] ) : '',
				'policy_type'   => $pair['policy_type'],
			);

		/* E4: the same zero-price guard applies to whatever a filter returned. */
		if ( empty( $final_pair['error'] ) && null !== $final_pair['regular_price'] && '' !== (string) $final_pair['regular_price']
			&& is_numeric( $final_pair['regular_price'] ) && (float) $final_pair['regular_price'] <= 0 ) {
			return self::unavailable_price_pair( 'calculated-price-not-positive' );
		}
		if ( empty( $final_pair['error'] ) && '' !== (string) $final_pair['sale_price']
			&& is_numeric( $final_pair['sale_price'] ) && (float) $final_pair['sale_price'] <= 0 ) {
			$final_pair['sale_price'] = '';
		}

		/*
		 * Compatibility filters are allowed to modify the pair, but the final pair
		 * must still satisfy WooCommerce's durable sale invariant.
		 */
		if ( empty( $final_pair['error'] )
			&& '' !== (string) $final_pair['sale_price']
			&& null !== $final_pair['regular_price']
			&& is_numeric( $final_pair['sale_price'] )
			&& is_numeric( $final_pair['regular_price'] )
			&& (float) $final_pair['sale_price'] >= (float) $final_pair['regular_price']
		) {
			$final_pair['error'] = 'Calculated WooCommerce sale price must be strictly lower than regular price.';
		}

		return $final_pair;
	}

	/**
	 * Normalize a source numeric field without allowing arbitrary text to become 0.
	 *
	 * @param mixed $value Source numeric value.
	 * @return float|null
	 */
	private function normalize_source_number( $value ) {
		return class_exists( 'Mobo_Core_Money_Policy' )
			? Mobo_Core_Money_Policy::normalize_source_number( $value )
			: null;
	}

	/**
	 * Whether a raw Source price means "no sellable price": null, empty, a
	 * numeric zero or a numeric negative value. Malformed text is NOT treated as
	 * unavailable; it remains a fail-closed validation error.
	 *
	 * @param mixed $value Raw Source price.
	 * @return bool
	 */
	public static function is_unavailable_source_price( $value ) {
		if ( null === $value ) {
			return true;
		}
		if ( is_bool( $value ) || ! is_scalar( $value ) ) {
			return false;
		}
		$raw = trim( str_replace( array( "\xC2\xA0", ' ' ), '', (string) $value ) );
		if ( '' === $raw ) {
			return true;
		}
		$candidate = str_replace( ',', '.', $raw );
		if ( ! is_numeric( $candidate ) ) {
			return false;
		}
		return (float) $candidate <= 0;
	}

	/**
	 * Pair that clears every WooCommerce price: the object stays visible but is
	 * not purchasable (WooCommerce requires a non-empty price to sell).
	 *
	 * @param string $reason Reason code.
	 * @return array
	 */
	public static function unavailable_price_pair( $reason = 'source-price-missing' ) {
		return array(
			'regular_price'      => '',
			'sale_price'         => '',
			'error'              => '',
			'unavailable'        => true,
			'unavailable_reason' => sanitize_key( (string) $reason ),
			'policy_type'        => 'source-price-unavailable',
		);
	}

	/** @return array */
	private function invalid_price_pair( $message ) {
		return array(
			'regular_price' => null,
			'sale_price'    => '',
			'error'         => sanitize_text_field( (string) $message ),
		);
	}
}