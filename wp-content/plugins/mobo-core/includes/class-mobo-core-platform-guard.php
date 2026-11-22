<?php
/**
 * Audit-3: sell-stop for Mobo products on an unsupported platform (32-bit PHP).
 *
 * There the plugin runtime does not load: no sync, no price updates, no automatic
 * Source orders. Mobo products would keep selling at frozen prices. In that mode
 * only this small, 32-bit-safe class runs (no migration, no runtime classes):
 *   - Mobo-owned products/variations are made not purchasable (legacy identity
 *     postmeta, which exists because the migration never ran here, and the
 *     Custom Storage / Product Map tables when they exist, e.g. a site moved to a
 *     32-bit host after migrating). Store-owned products keep selling.
 *   - A persistent Persian admin notice explains why and what to do.
 *   - A problem report is recorded once a day when the registry loads, and the
 *     platform-unsupported Health body says sales are stopped.
 *
 * PHP 7.4 compatible; no integer arithmetic beyond 32 bits.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Platform_Guard {

	const REPORT_OPTION = 'mobo_core_platform_guard_reported_at';
	const PROBLEM_CODE  = 'platform_php_32bit';

	/** @var array<int,bool> request-local Mobo ownership per post id */
	private static $cache = array();
	/** @var array<string,bool>|null request-local table existence */
	private static $tables = null;

	/** @return void */
	public static function register() {
		if ( ! function_exists( 'add_filter' ) ) {
			return;
		}
		add_filter( 'woocommerce_is_purchasable', array( __CLASS__, 'filter_purchasable' ), 99, 2 );
		add_filter( 'woocommerce_variation_is_purchasable', array( __CLASS__, 'filter_purchasable' ), 99, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'init', array( __CLASS__, 'maybe_report' ), 99 );
	}

	/**
	 * Pure: purchasable decision.
	 *
	 * @param bool $purchasable Incoming value.
	 * @param bool $is_mobo     Product or its parent is Mobo-owned.
	 * @return bool
	 */
	public static function decide( $purchasable, $is_mobo ) {
		return (bool) $purchasable && ! $is_mobo;
	}

	/**
	 * @param bool       $purchasable Incoming.
	 * @param WC_Product $product     Product or variation.
	 * @return bool
	 */
	public static function filter_purchasable( $purchasable, $product ) {
		if ( ! $purchasable || ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return $purchasable;
		}
		$id     = absint( $product->get_id() );
		$parent = method_exists( $product, 'get_parent_id' ) ? absint( $product->get_parent_id() ) : 0;
		return self::decide( $purchasable, self::is_mobo_object( $id ) || ( $parent > 0 && self::is_mobo_object( $parent ) ) );
	}

	/**
	 * Mobo ownership of one product/variation (cached per request).
	 *
	 * @param int $id Post id.
	 * @return bool
	 */
	public static function is_mobo_object( $id ) {
		$id = absint( $id );
		if ( $id <= 0 ) {
			return false;
		}
		if ( isset( self::$cache[ $id ] ) ) {
			return self::$cache[ $id ];
		}
		$mobo = self::has_legacy_identity( $id ) || self::has_custom_identity( $id );
		self::$cache[ $id ] = $mobo;
		return $mobo;
	}

	/** Legacy identity postmeta (the same keys as Mobo_Core_Product_Identity_Policy). @return bool */
	private static function has_legacy_identity( $id ) {
		foreach ( self::identity_keys() as $key => $numeric ) {
			$value = get_post_meta( $id, $key, true );
			if ( $numeric ? absint( $value ) > 0 : ( is_scalar( $value ) && '' !== trim( (string) $value ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return array<string,bool> meta key => numeric */
	public static function identity_keys() {
		if ( class_exists( 'Mobo_Core_Product_Identity_Policy' ) ) {
			$numeric = array_flip( Mobo_Core_Product_Identity_Policy::numeric_identity_meta_keys() );
			$out     = array();
			foreach ( Mobo_Core_Product_Identity_Policy::identity_meta_keys() as $key ) {
				$out[ $key ] = isset( $numeric[ $key ] );
			}
			return $out;
		}
		return array( 'product_guid' => false, 'variant_guid' => false, 'mobo_variant_guid' => false, '_mobo_variant_guid' => false, 'portal_product_id' => true, 'portal_variant_id' => true );
	}

	/** Custom Storage / Product Map rows (only tables that exist). @return bool */
	private static function has_custom_identity( $id ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}
		/* Audit-4: the Custom tables have UNIQUE indexes on the Woo id: check them
		 * first; they are authoritative once present. */
		foreach ( array( 'mobo_products' => 'woo_product_id', 'mobo_variants' => 'woo_variation_id' ) as $suffix => $column ) {
			$table = $wpdb->prefix . $suffix;
			if ( self::table_exists( $table ) && null !== $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE {$column} = %d LIMIT 1", $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table/column.
				return true;
			}
		}
		$map = $wpdb->prefix . 'mobo_product_map';
		if ( ! self::table_exists( $map ) ) {
			return false;
		}
		/* The 10.34 map index is (connection_id, wp_post_id): give it every
		 * connection id present IN THE MAP (0 and ids of removed Connections
		 * included) so it is used and nothing is missed. Unknown (10.33 map without
		 * the column, or a failed read) -> the plain wp_post_id query. */
		$cids = self::connection_ids();
		if ( null === $cids ) {
			$hit = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$map} WHERE wp_post_id = %d LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		} elseif ( empty( $cids ) ) {
			return false; /* the map is empty */
		} else {
			$in  = implode( ',', array_map( 'absint', $cids ) );
			$hit = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$map} WHERE connection_id IN ({$in}) AND wp_post_id = %d LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table, integer list.
		}
		return null !== $hit;
	}

	/** @var array<int>|null|false request-local connection ids (false = not read yet) */
	private static $connection_ids = false;

	/**
	 * Audit-5: every connection_id present in the map itself (an index-only
	 * DISTINCT on the (connection_id, ...) prefix), so rows at connection_id=0 or
	 * of a removed Connection are found too. Null = unknown (10.33 map without a
	 * connection_id column, or a failed read): caller uses the plain query.
	 * One query per request.
	 *
	 * @return array<int>|null
	 */
	private static function connection_ids() {
		global $wpdb;
		if ( false !== self::$connection_ids ) {
			return self::$connection_ids;
		}
		if ( ! self::table_exists( $wpdb->prefix . 'mobo_connections' ) ) {
			return self::$connection_ids = null; /* 10.33 map */
		}
		$map  = $wpdb->prefix . 'mobo_product_map';
		$prev = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		$ids  = $wpdb->get_col( "SELECT DISTINCT connection_id FROM {$map}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table.
		$failed = '' !== (string) $wpdb->last_error || ! is_array( $ids );
		$wpdb->suppress_errors( $prev );
		if ( $failed ) {
			return self::$connection_ids = null;
		}
		return self::$connection_ids = array_values( array_unique( array_map( 'absint', $ids ) ) );
	}

	/** @return bool */
	private static function table_exists( $table ) {
		global $wpdb;
		if ( null === self::$tables ) {
			self::$tables = array();
			$prev  = $wpdb->suppress_errors( true );
			$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'mobo_' ) . '%' ) );
			$wpdb->suppress_errors( $prev );
			foreach ( is_array( $found ) ? $found : array() as $name ) {
				self::$tables[ (string) $name ] = true;
			}
		}
		return isset( self::$tables[ $table ] );
	}

	/** Persistent notice for store managers. @return void */
	public static function render_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>موبو: فروش محصولات موبو متوقف شده است.</strong> '
			. 'نسخه PHP این هاست 32-بیتی است و افزونه موبو روی آن اجرا نمی‌شود؛ بنابراین قیمت و موجودی محصولات موبو به‌روز نمی‌شود و سفارش خودکار از منبع ثبت نمی‌شود. '
			. 'برای جلوگیری از فروش با قیمت و موجودی قدیمی، محصولات موبو قابل خرید نیستند؛ محصولات خود فروشگاه عادی فروخته می‌شوند. '
			. 'از شرکت هاست بخواهید PHP 64-بیتی فعال کند یا با پشتیبانی موبو تماس بگیرید.</p></div>';
	}

	/** Once a day: problem item when the registry loads (never fatal). @return void */
	public static function maybe_report() {
		$last = absint( get_option( self::REPORT_OPTION, 0 ) );
		if ( $last > 0 && ( time() - $last ) < DAY_IN_SECONDS ) {
			return;
		}
		update_option( self::REPORT_OPTION, time(), false );
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		try {
			Mobo_Core_Problem_Report::record(
				self::PROBLEM_CODE,
				array(
					'severity'    => 'error',
					'scope'       => 'config',
					'object_type' => 'site',
					'object_id'   => 'site',
					'title'       => 'PHP هاست 32-بیتی است؛ افزونه موبو اجرا نمی‌شود و فروش محصولات موبو متوقف شده است',
					'detail'      => 'PHP_INT_SIZE=' . PHP_INT_SIZE . '; Mobo products are not purchasable until the host runs 64-bit PHP.',
					'data'        => array( 'phpIntSize' => PHP_INT_SIZE, 'phpVersion' => PHP_VERSION ),
				)
			);
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Fields for the platform-unsupported Health body.
	 *
	 * @return array
	 */
	public static function health_fields() {
		return array(
			'moboSalesStopped' => true,
			'problems'         => array(
				array(
					'code'     => self::PROBLEM_CODE,
					'severity' => 'error',
					'title'    => 'PHP هاست 32-بیتی است؛ فروش محصولات موبو متوقف شده است',
				),
			),
		);
	}
}
