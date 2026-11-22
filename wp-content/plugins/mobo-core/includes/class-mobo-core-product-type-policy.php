<?php
/**
 * Durable WooCommerce product-type transition policy.
 *
 * Product type is owned by WooCommerce CRUD. Mobo must not pre-write the
 * product_type taxonomy before WC_Product::save(), because doing so hides the
 * old type from WooCommerce and suppresses its product-type transition hook.
 *
 * This policy performs the typed CRUD save, refreshes the WordPress/WooCommerce
 * read boundary, and verifies raw taxonomy, factory resolution and the freshly
 * loaded product class before a caller may acknowledge convergence.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Product_Type_Policy {

	/**
	 * Convert a product to Variable through WooCommerce CRUD and verify durability.
	 *
	 * @param int $product_id Product ID.
	 * @return WC_Product_Variable|WP_Error
	 */
	public static function to_variable( $product_id ) {
		return self::transition( $product_id, 'variable', false );
	}

	/**
	 * Convert a product to Simple while preserving existing variation posts.
	 *
	 * Variation ownership/quarantine is deliberately outside this policy. The
	 * caller must preflight/retire Mobo-owned children first. The scoped WooCommerce
	 * filter only prevents the type-change hook from hard-deleting the remaining
	 * quarantined/manual children during the typed CRUD save.
	 *
	 * @param int $product_id Product ID.
	 * @return WC_Product_Simple|WP_Error
	 */
	public static function to_simple_preserving_variations( $product_id ) {
		return self::transition( $product_id, 'simple', true );
	}

	/**
	 * Execute one canonical WooCommerce product-type transition.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $target_type simple|variable.
	 * @param bool   $preserve_variations Preserve child posts on Variable->Simple.
	 * @return WC_Product|WP_Error
	 */
	private static function transition( $product_id, $target_type, $preserve_variations ) {
		$product_id  = absint( $product_id );
		$target_type = sanitize_key( (string) $target_type );

		if ( $product_id <= 0 || ! in_array( $target_type, array( 'simple', 'variable' ), true ) ) {
			return new WP_Error( 'mobo_core_product_type_transition_invalid', 'WooCommerce product type transition request is invalid.' );
		}
		if ( ! class_exists( 'WC_Product_Factory' ) || ! class_exists( 'WC_Product_Simple' ) || ! class_exists( 'WC_Product_Variable' ) ) {
			return new WP_Error( 'mobo_core_product_type_transition_unavailable', 'WooCommerce product type services are unavailable.' );
		}

		self::refresh_read_boundary( $product_id );
		$before_type = sanitize_key( (string) WC_Product_Factory::get_product_type( $product_id ) );

		/* If storage already advertises the target type, still prove all three read
		 * boundaries. This self-heals a stale request-local product instance without
		 * performing an unnecessary second save. */
		if ( $before_type === $target_type ) {
			$verified = self::verify_transition( $product_id, $target_type, $before_type, $product_id );
			if ( is_wp_error( $verified ) ) {
				return $verified;
			}
			return $verified;
		}

		$preserve_filter = null;
		if ( $preserve_variations && 'variable' === $before_type && 'simple' === $target_type ) {
			$preserve_filter = static function( $delete_variations, $candidate, $from, $to ) use ( $product_id ) {
				if ( $candidate instanceof WC_Product
					&& absint( $candidate->get_id() ) === $product_id
					&& 'variable' === (string) $from
					&& 'simple' === (string) $to
				) {
					return false;
				}
				return $delete_variations;
			};
			add_filter( 'woocommerce_delete_variations_on_product_type_change', $preserve_filter, PHP_INT_MAX, 4 );
		}

		$saved_id = 0;
		try {
			$typed    = 'variable' === $target_type ? new WC_Product_Variable( $product_id ) : new WC_Product_Simple( $product_id );
			/* A2-4: a variable parent is never stock-managed at parent level; the
			 * former Simple product's quantity must not become the parent stock. */
			if ( 'variable' === $target_type && class_exists( 'Mobo_Core_Source_Visibility' ) ) {
				Mobo_Core_Source_Visibility::make_variable_parent_unmanaged( $typed );
			}
			$saved_id = absint( $typed->save() );
		} catch ( Throwable $e ) {
			$code = 'variable' === $target_type ? 'mobo_core_variable_product_save_exception' : 'mobo_core_simple_product_save_exception';
			return new WP_Error(
				$code,
				'WooCommerce ' . $target_type . ' product conversion threw an exception: ' . $e->getMessage(),
				array(
					'productId'  => $product_id,
					'beforeType' => $before_type,
					'targetType' => $target_type,
				)
			);
		} finally {
			if ( null !== $preserve_filter ) {
				remove_filter( 'woocommerce_delete_variations_on_product_type_change', $preserve_filter, PHP_INT_MAX );
			}
		}

		self::refresh_read_boundary( $product_id );
		$verified = self::verify_transition( $product_id, $target_type, $before_type, $saved_id );
		if ( is_wp_error( $verified ) && in_array( $verified->get_error_code(), array( 'mobo_core_variable_product_save_failed', 'mobo_core_simple_product_save_failed' ), true ) ) {
			$verified = self::repair_and_reverify( $product_id, $target_type, $before_type, $saved_id, $verified );
		}
		if ( ! is_wp_error( $verified ) && class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::resolve( 'product_type_not_persisted', $product_id );
		}
		return $verified;
	}

	/**
	 * Batch H bug 1: one targeted repair after a failed read-back, then a final
	 * verification. WooCommerce ignores the result of its own
	 * wp_set_object_terms() in update_version_and_type(), so a failed term write
	 * leaves the old type behind silently.
	 *  - raw taxonomy wrong: write the product_type term once more (checked);
	 *  - raw taxonomy right but factory/class wrong: drop WooCommerce's cached
	 *    type and re-read;
	 *  - still wrong while the raw term is right: a filter on
	 *    woocommerce_product_type_query / woocommerce_product_class overrides
	 *    the type -> reported as a plugin conflict, naming the callbacks.
	 * Every failure is logged with its full evidence.
	 *
	 * @param int      $product_id Product ID.
	 * @param string   $target_type Target type.
	 * @param string   $before_type Type before mutation.
	 * @param int      $saved_id CRUD save return.
	 * @param WP_Error $failure First verification failure.
	 * @return WC_Product|WP_Error
	 */
	private static function repair_and_reverify( $product_id, $target_type, $before_type, $saved_id, $failure ) {
		global $wpdb;
		$data      = (array) $failure->get_error_data();
		$raw_types = isset( $data['rawTypes'] ) && is_array( $data['rawTypes'] ) ? $data['rawTypes'] : array();
		$repair    = array( 'action' => '', 'termResult' => '', 'dbError' => '' );

		if ( array( $target_type ) !== $raw_types ) {
			$repair['action'] = 'rewrite_product_type_term';
			$result           = wp_set_object_terms( $product_id, $target_type, 'product_type', false );
			$repair['termResult'] = is_wp_error( $result ) ? 'wp_error:' . $result->get_error_code() : 'ok';
			$repair['dbError']    = isset( $wpdb ) && is_object( $wpdb ) ? substr( (string) $wpdb->last_error, 0, 200 ) : '';
		} else {
			$repair['action'] = 'invalidate_product_type_cache';
		}
		self::refresh_read_boundary( $product_id );
		if ( class_exists( 'WC_Cache_Helper' ) && is_callable( array( 'WC_Cache_Helper', 'invalidate_cache_group' ) ) ) {
			WC_Cache_Helper::invalidate_cache_group( 'products' );
		}
		if ( function_exists( 'wp_cache_delete' ) && class_exists( 'WC_Cache_Helper' ) && is_callable( array( 'WC_Cache_Helper', 'get_cache_prefix' ) ) ) {
			wp_cache_delete( WC_Cache_Helper::get_cache_prefix( 'product_' . $product_id ) . '_type_' . $product_id, 'products' );
		}

		$verified = self::verify_transition( $product_id, $target_type, $before_type, $product_id );
		if ( ! is_wp_error( $verified ) ) {
			self::log( 'warning', 'WooCommerce product type for #' . $product_id . ' did not persist on the first save; repaired (' . $repair['action'] . ').', array_merge( $data, array( 'repair' => $repair ) ) );
			return $verified;
		}

		$final        = (array) $verified->get_error_data();
		$final_raw    = isset( $final['rawTypes'] ) && is_array( $final['rawTypes'] ) ? $final['rawTypes'] : array();
		$conflicts    = self::type_filter_callbacks();
		$is_conflict  = array( $target_type ) === $final_raw && ( $final['factoryType'] ?? '' ) !== $target_type && ! empty( $conflicts );
		$evidence     = array_merge(
			$final,
			array(
				'firstAttempt'    => $data,
				'repair'          => $repair,
				'dbError'         => $repair['dbError'],
				'filterCallbacks' => $conflicts,
				'pluginConflict'  => $is_conflict,
			)
		);
		$summary = 'raw=' . implode( '|', $final_raw ) . ' factory=' . ( $final['factoryType'] ?? '' ) . ' class=' . ( $final['freshClass'] ?? '' ) . ' saved=' . absint( $final['savedId'] ?? 0 ) . ( '' !== $repair['dbError'] ? ' db=' . $repair['dbError'] : '' ) . ( 'ok' !== $repair['termResult'] && '' !== $repair['termResult'] ? ' term=' . $repair['termResult'] : '' );
		$message = $verified->get_error_message() . ' [' . $summary . ']';
		if ( $is_conflict ) {
			$message .= ' تداخل افزونه: نوع محصول در پایگاه داده درست است اما یک افزونه دیگر آن را هنگام خواندن تغییر می‌دهد (' . implode( '، ', array_slice( $conflicts, 0, 3 ) ) . '). آن افزونه را بررسی یا غیرفعال کنید.';
		}
		self::log( 'error', 'WooCommerce product type transition failed for #' . $product_id . ' after repair: ' . $summary, $evidence );
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::record(
				'product_type_not_persisted',
				array(
					'severity'    => 'error',
					'scope'       => $is_conflict ? 'plugin_conflict' : 'product',
					'object_type' => 'product',
					'object_id'   => $product_id,
					'title'       => $is_conflict ? 'نوع محصول متغیر توسط افزونه دیگری به «ساده» تغییر داده می‌شود' : 'تبدیل محصول به متغیر در ووکامرس ذخیره نشد',
					'detail'      => $message,
					'data'        => array(
						'targetType'      => $target_type,
						'beforeType'      => $before_type,
						'rawTypes'        => $final_raw,
						'factoryType'     => (string) ( $final['factoryType'] ?? '' ),
						'freshClass'      => (string) ( $final['freshClass'] ?? '' ),
						'savedId'         => absint( $final['savedId'] ?? 0 ),
						'dbError'         => $repair['dbError'],
						'termResult'      => $repair['termResult'],
						'repairAction'    => $repair['action'],
						'filterCallbacks' => array_slice( $conflicts, 0, 10 ),
					),
				)
			);
		}
		return new WP_Error( $verified->get_error_code(), $message, $evidence );
	}

	/**
	 * Third-party callbacks on the filters that can override a product's type.
	 *
	 * @return string[] "function" or "Class::method" names.
	 */
	public static function type_filter_callbacks() {
		global $wp_filter;
		$names = array();
		foreach ( array( 'woocommerce_product_type_query', 'woocommerce_product_class' ) as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) || ! is_object( $wp_filter[ $hook ] ) || ! isset( $wp_filter[ $hook ]->callbacks ) ) {
				continue;
			}
			foreach ( (array) $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( (array) $callbacks as $callback ) {
					$fn = isset( $callback['function'] ) ? $callback['function'] : null;
					if ( is_string( $fn ) ) {
						$names[] = $hook . ':' . $fn;
					} elseif ( is_array( $fn ) && 2 === count( $fn ) ) {
						$names[] = $hook . ':' . ( is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0] ) . '::' . (string) $fn[1];
					} elseif ( $fn instanceof Closure ) {
						$ref     = new ReflectionFunction( $fn );
						$names[] = $hook . ':closure@' . basename( (string) $ref->getFileName() ) . ':' . $ref->getStartLine();
					}
				}
			}
		}
		return array_values( array_unique( $names ) );
	}

	/** Logger bridge (no-op when the Logger is unavailable). */
	private static function log( $level, $message, $context ) {
		if ( ! class_exists( 'Mobo_Core_Logger' ) ) {
			return;
		}
		if ( 'warning' === $level && method_exists( 'Mobo_Core_Logger', 'warning' ) ) {
			Mobo_Core_Logger::warning( $message, $context );
		} elseif ( method_exists( 'Mobo_Core_Logger', 'error' ) ) {
			Mobo_Core_Logger::error( $message, $context );
		}
	}

	/**
	 * Verify raw taxonomy, WooCommerce factory type and fresh product class.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $target_type Target type.
	 * @param string $before_type Type before mutation.
	 * @param int    $saved_id CRUD save return value.
	 * @return WC_Product|WP_Error
	 */
	private static function verify_transition( $product_id, $target_type, $before_type, $saved_id ) {
		$raw_types = wp_get_object_terms( $product_id, 'product_type', array( 'fields' => 'slugs' ) );
		if ( is_wp_error( $raw_types ) ) {
			return new WP_Error(
				'mobo_core_product_type_readback_failed',
				'WooCommerce product type taxonomy could not be read back after conversion: ' . $raw_types->get_error_message(),
				array( 'productId' => $product_id, 'beforeType' => $before_type, 'targetType' => $target_type, 'savedId' => absint( $saved_id ) )
			);
		}

		$raw_types = array_values( array_unique( array_filter( array_map( 'sanitize_key', is_array( $raw_types ) ? $raw_types : array() ) ) ) );
		sort( $raw_types, SORT_STRING );
		$factory_type = sanitize_key( (string) WC_Product_Factory::get_product_type( $product_id ) );
		$fresh        = wc_get_product( $product_id );
		$class_ok     = 'variable' === $target_type
			? $fresh instanceof WC_Product_Variable
			: ( $fresh instanceof WC_Product_Simple && ! $fresh instanceof WC_Product_Variable );

		if ( absint( $saved_id ) !== $product_id
			|| array( $target_type ) !== $raw_types
			|| $factory_type !== $target_type
			|| ! $class_ok
		) {
			$code = 'variable' === $target_type ? 'mobo_core_variable_product_save_failed' : 'mobo_core_simple_product_save_failed';
			$message = 'variable' === $target_type
				? 'WooCommerce variable product could not be durably saved after type conversion.'
				: 'WooCommerce simple product conversion did not persist successfully.';
			return new WP_Error(
				$code,
				$message,
				array(
					'productId'   => $product_id,
					'beforeType'  => $before_type,
					'targetType'  => $target_type,
					'savedId'     => absint( $saved_id ),
					'rawTypes'    => $raw_types,
					'factoryType' => $factory_type,
					'freshClass'  => is_object( $fresh ) ? get_class( $fresh ) : '',
				)
			);
		}

		return $fresh;
	}

	/**
	 * Clear the supported WordPress/WooCommerce read boundary before verification.
	 *
	 * WooCommerce 10.5+ may keep WC_Product instances in a request-local cache.
	 * clean_post_cache() participates in its public invalidation hook, while the
	 * term/cache-group invalidation below protects older WooCommerce versions too.
	 *
	 * @param int $product_id Product ID.
	 * @return void
	 */
	private static function refresh_read_boundary( $product_id ) {
		$product_id = absint( $product_id );
		if ( $product_id <= 0 ) {
			return;
		}

		clean_object_term_cache( $product_id, 'product' );
		clean_post_cache( $product_id );
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $product_id );
		}
		if ( class_exists( 'WC_Cache_Helper' ) && is_callable( array( 'WC_Cache_Helper', 'invalidate_cache_group' ) ) ) {
			WC_Cache_Helper::invalidate_cache_group( 'product_' . $product_id );
		}
	}
}
