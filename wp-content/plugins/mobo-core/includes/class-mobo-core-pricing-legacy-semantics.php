<?php
/**
 * Coverage audit 1 + 2: a forced update must not change a merchant's prices
 * silently. Two pricing semantics changed between 10.33.67 and 10.34.x:
 *
 *  - markup precedence: 10.33.67 let the parent's percentage override win over a
 *    variation's fixed add-on (mobo_additional_price); 10.34 reversed it;
 *  - dynamic-price benefits: 10.33.67 stripped every non-digit ("12.5" -> 125 %).
 *
 * Markup precedence: a store upgraded from 10.33.x keeps the 10.33.67 order
 * (flagged) until an administrator explicitly opts in (open owner question).
 *
 * Benefits (owner decision Q23): applied exactly as written for EVERY store.
 * An upgraded store whose stored rules read differently gets a one-time Persian
 * notice + problem per rule, and its price-policy hash gets a marker so the
 * affected products are re-priced at once; other stores keep the identical hash.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Pricing_Legacy_Semantics {

	const OPTION        = 'mobo_core_pricing_legacy_semantics_v1';
	const ACTION_OPT_IN = 'mobo_core_pricing_semantics_opt_in';
	const PROBLEM_CODE  = 'pricing_rule_semantics_changed';
	const KIND_PRECEDENCE = 'markupPrecedence';
	const KIND_DECIMAL    = 'decimalBenefits';
	const ACTION_DISMISS_BENEFIT = 'mobo_core_pricing_benefit_notice_dismiss';

	/** @var array|null */
	private static $state = null;

	/** @return array Stored state (empty for fresh installs). */
	public static function state() {
		if ( null === self::$state ) {
			$value       = get_option( self::OPTION, array() );
			self::$state = is_array( $value ) ? $value : array();
		}
		return self::$state;
	}

	/** Test hook. */
	public static function reset_cache() {
		self::$state = null;
	}

	/** @return bool 10.33.67 markup precedence (parent override above a variation add-on). */
	public static function legacy_markup_precedence() {
		$state = self::state();
		return ! empty( $state[ self::KIND_PRECEDENCE ] );
	}

	/** Q23: benefits always apply as written (kept for callers; always false). */
	public static function legacy_decimal_benefits() {
		return false;
	}

	/**
	 * Pure: the 10.33.67 interpretation of a dynamic-price benefit.
	 *
	 * @param mixed $raw Stored benefit.
	 * @return float
	 */
	public static function legacy_benefit_value( $raw ) {
		$digits = preg_replace( '/[^0-9]/', '', (string) $raw );
		return '' === $digits ? 0.0 : (float) $digits;
	}

	/**
	 * Pure: the 10.34 interpretation (decimal).
	 *
	 * @param mixed $raw Stored benefit.
	 * @return float
	 */
	public static function new_benefit_value( $raw, $type = 'static' ) {
		if ( class_exists( 'Mobo_Core_Dynamic_Price_Rules' ) && method_exists( 'Mobo_Core_Dynamic_Price_Rules', 'parse_benefit' ) ) {
			$parsed = Mobo_Core_Dynamic_Price_Rules::parse_benefit( $raw, $type );
			return (float) $parsed['value'];
		}
		$value = function_exists( 'wc_format_decimal' ) ? wc_format_decimal( (string) $raw, false ) : trim( (string) $raw );
		return is_numeric( $value ) ? max( 0.0, (float) $value ) : 0.0;
	}

	/**
	 * Pure: ACTIVE dynamic-price rows whose benefit reads differently under the
	 * two semantics (an inactive row prices nothing).
	 *
	 * @param string $json mobo_dynamic_price JSON.
	 * @return array<int,array{row:int,benefit:string,legacy:float,new:float,type:string}>
	 */
	public static function differing_benefit_rows( $json ) {
		$rows = json_decode( (string) $json, true );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $index => $row ) {
			if ( ! is_array( $row ) || ! isset( $row['benefit'] ) ) {
				continue;
			}
			if ( ! isset( $row['is_active'] ) || 'true' !== strtolower( trim( (string) $row['is_active'] ) ) ) {
				continue;
			}
			$legacy = self::legacy_benefit_value( $row['benefit'] );
			$new    = self::new_benefit_value( $row['benefit'], sanitize_key( (string) ( $row['benefit_type'] ?? 'static' ) ) );
			if ( abs( $legacy - $new ) > 0.000001 ) {
				$out[] = array(
					'row'     => (int) $index,
					'benefit' => substr( sanitize_text_field( (string) $row['benefit'] ), 0, 32 ),
					'legacy'  => $legacy,
					'new'     => $new,
					'type'    => sanitize_key( (string) ( $row['benefit_type'] ?? 'static' ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Variations whose price depends on the precedence: a fixed add-on on the
	 * variation AND an enabled percentage override on its parent.
	 *
	 * @param int $limit Ids returned.
	 * @return array{count:int,ids:int[]}
	 */
	public static function precedence_affected_products( $limit = 50 ) {
		global $wpdb;
		/* Review2 1: an unknown result is an ERROR, never "nothing affected". */
		$out = array( 'count' => 0, 'ids' => array(), 'error' => true );
		if ( ! is_object( $wpdb ) || ! class_exists( 'Mobo_Core_Product_Pricing_Policy' ) ) {
			return $out;
		}
		/* Review 3: resolve_for_object() applies the override to the variation's
		 * parent AND to a simple product itself: both kinds are affected.
		 * After the entity-meta fence both keys live in Custom Storage, not wp_postmeta:
		 * reading wp_postmeta there returned 0 (no error) and cleared the flag. */
		$add_on_src = self::meta_source( 'mobo_additional_price' );
		$enabled_src = self::meta_source( Mobo_Core_Product_Pricing_Policy::META_ENABLED );
		$sql_from = "FROM {$add_on_src['table']} add_on
			INNER JOIN {$wpdb->posts} v ON v.ID = add_on.{$add_on_src['id']} AND v.post_type IN ('product_variation','product')
			INNER JOIN {$enabled_src['table']} ov ON ov.{$enabled_src['id']} = IF( v.post_type = 'product_variation', v.post_parent, v.ID ) AND ov.meta_key = %s AND ov.meta_value IN ('1','yes')
			WHERE add_on.meta_key = 'mobo_additional_price' AND add_on.meta_value <> '' AND add_on.meta_value <> '0'";
		$wpdb->last_error = '';
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT v.ID) ' . $sql_from, Mobo_Core_Product_Pricing_Policy::META_ENABLED ) );
		if ( null === $count || ! is_numeric( $count ) || '' !== trim( (string) ( $wpdb->last_error ?? '' ) ) ) {
			return $out;
		}
		$ids   = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT v.ID ' . $sql_from . ' ORDER BY v.ID ASC LIMIT %d', Mobo_Core_Product_Pricing_Policy::META_ENABLED, max( 1, absint( $limit ) ) ) );
		$out['count'] = absint( $count );
		$out['ids']   = array_map( 'absint', is_array( $ids ) ? $ids : array() );
		$out['error'] = false;
		return $out;
	}

	/**
	 * Every stored mobo_dynamic_price value that actually prices products: the
	 * installation option and each Connection's settings row, only in a scope
	 * whose mobo_price_type is dynamic-price. A Connection without its own price
	 * type follows the installation option (the 10.33.x value it inherits).
	 *
	 * @return string[]
	 */
	private static function stored_dynamic_rules() {
		global $wpdb;
		$install_type = sanitize_key( (string) get_option( 'mobo_price_type', 'static-price' ) );
		$values       = array();
		if ( 'dynamic-price' === $install_type ) {
			$values[] = (string) get_option( 'mobo_dynamic_price', '[]' );
		}
		if ( is_object( $wpdb ) && class_exists( 'Mobo_Core_Connection_Settings' ) && Mobo_Core_Connection_Settings::table_exists() ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT connection_id, setting_key, setting_value FROM ' . Mobo_Core_Connection_Settings::table_name() . ' WHERE setting_key IN (%s,%s) LIMIT 200', 'mobo_dynamic_price', 'mobo_price_type' ), ARRAY_A );
			$scopes = array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				if ( is_array( $row ) && isset( $row['connection_id'], $row['setting_key'] ) ) {
					$scopes[ absint( $row['connection_id'] ) ][ (string) $row['setting_key'] ] = maybe_unserialize( $row['setting_value'] ?? '' );
				}
			}
			foreach ( $scopes as $scope ) {
				if ( ! isset( $scope['mobo_dynamic_price'] ) ) {
					continue;
				}
				$type = isset( $scope['mobo_price_type'] ) ? sanitize_key( (string) $scope['mobo_price_type'] ) : $install_type;
				if ( 'dynamic-price' === $type ) {
					$values[] = (string) $scope['mobo_dynamic_price'];
				}
			}
		}
		return array_values( array_unique( $values ) );
	}

	/** Atomic attempt marker for the decimal re-price (one try per 10 min, all requests). */
	const REPRICE_ATTEMPT_LOCK = 'pricing_semantics_reprice';

	/**
	 * Q23 follow-up: an upgraded store whose active dynamic rules now read
	 * differently re-prices its catalog once through the existing Reprice queue
	 * (otherwise it shows mixed prices until the next full Source sync).
	 *
	 * Started by the cron runner's pricing self-healing (no admin visit needed),
	 * never at adoption: adoption runs before tables, Connections and storage
	 * exist. Runs only when the normal runtime and the custom storage are ready,
	 * in the Default Connection context. "Pending" stays persisted until a run
	 * really starts. A run already in progress for the current policy is not
	 * restarted. One attempt per 10 minutes across concurrent requests (atomic
	 * lease, deliberately not released). Never for unaffected stores.
	 *
	 * @return bool Whether a Reprice run was started now.
	 */
	public static function maybe_queue_reprice() {
		$state = self::state();
		if ( empty( $state['repricePending'] ) || ! empty( $state['repriceQueuedAt'] ) || empty( $state['decimalRows'] ) ) {
			return false;
		}
		/* Release blocker (live repro): never before the migration has COMPLETED -
		 * a Reprice during the upgrade window raced the Connection ownership step. */
		if ( ! defined( 'MOBO_CORE_VERSION' ) || MOBO_CORE_VERSION !== trim( (string) get_option( 'mobo_core_db_version', '' ) ) ) {
			return false;
		}
		if ( ! class_exists( 'Mobo_Core_Migration' ) || ! Mobo_Core_Migration::normal_runtime_ready()
			|| ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready()
			|| ! class_exists( 'Mobo_Core_Reprice_Queue' ) || ! class_exists( 'Mobo_Core_Lock' ) || ! class_exists( 'Mobo_Core_Connection_Context' ) ) {
			return false;
		}
		$default_id = self::default_connection_id();
		if ( $default_id <= 0 ) {
			return false;
		}
		if ( false === Mobo_Core_Lock::acquire( self::REPRICE_ATTEMPT_LOCK, 600 ) ) {
			return false;
		}
		$outcome = 'failed';
		try {
			$outcome = (string) Mobo_Core_Connection_Context::run(
				$default_id,
				static function () {
					$queue = new Mobo_Core_Reprice_Queue();
					if ( method_exists( $queue, 'running_generation_current' ) && $queue->running_generation_current() ) {
						return 'already-running';
					}
					$result = $queue->start( 'pricing_semantics' );
					return is_array( $result ) && ! empty( $result['success'] ) ? 'started' : 'failed';
				}
			);
		} catch ( Throwable $e ) {
			$outcome = 'failed';
		}
		$state                   = self::state();
		$state['repriceTriedAt'] = time();
		$state['repriceOutcome'] = $outcome;
		if ( 'started' === $outcome || 'already-running' === $outcome ) {
			$state['repriceQueuedAt'] = time();
			$state['repricePending']  = 0;
		}
		update_option( self::OPTION, $state, false );
		self::$state = $state;
		return 'started' === $outcome;
	}

	/** @return int Default Connection id (0 = unknown). */
	private static function default_connection_id() {
		if ( ! class_exists( 'Mobo_Core_Connection_Repository' ) ) {
			return 0;
		}
		$default = Mobo_Core_Connection_Repository::get_default();
		if ( ! is_array( $default ) && method_exists( 'Mobo_Core_Connection_Repository', 'get_default_any' ) ) {
			$default = Mobo_Core_Connection_Repository::get_default_any();
		}
		return is_array( $default ) ? absint( $default['id'] ?? 0 ) : 0;
	}

	/**
	 * Once, when a store is upgraded from 10.33.x: keep the 10.33.67 pricing
	 * semantics (flagged) and report what depends on them.
	 *
	 * @param string $previous_version mobo_core_db_version before this upgrade.
	 * @return void
	 */
	public static function adopt_on_upgrade( $previous_version ) {
		$previous_version = trim( (string) $previous_version );
		if ( '' === $previous_version || version_compare( $previous_version, '10.34', '>=' ) || false !== get_option( self::OPTION, false ) ) {
			return;
		}
		$differing = array();
		foreach ( self::stored_dynamic_rules() as $json ) {
			$differing = array_merge( $differing, self::differing_benefit_rows( $json ) );
		}
		$affected = self::precedence_affected_products( 50 );
		$unknown  = ! empty( $affected['error'] );
		$state    = array(
			/* Review 3: only when something actually depends on the precedence.
			 * Review2 1: an unknown count keeps the 10.33.67 order (fail safe) and is
			 * re-evaluated later; it never silently re-prices. */
			self::KIND_PRECEDENCE => $unknown || absint( $affected['count'] ) > 0,
			'dirty'               => $unknown ? 1 : 0,
			/* Q23: no legacy benefit reading any more; the rows that change are
			 * announced once and re-priced (hash marker). */
			self::KIND_DECIMAL    => false,
			'from'                => sanitize_text_field( $previous_version ),
			'adoptedAt'           => time(),
			'precedenceAffected'  => $affected,
			'decimalRows'         => array_slice( $differing, 0, 20 ),
			/* Q23 follow-up: affected stores re-price once (Reprice queue). */
			'repricePending'      => empty( $differing ) ? 0 : 1,
		);
		update_option( self::OPTION, $state, false );
		self::$state = $state;
		self::report();
		/* The re-price itself starts from the cron runner once the runtime is
		 * ready (tables/Connections do not exist yet at this point). */
	}

	/** One-time scan state of the legacy add-on values (own option: never the adoption marker). */
	const ADDON_REPORT_OPTION = 'mobo_core_legacy_addon_report_v1';
	const ADDON_PROBLEM_CODE  = 'legacy_additional_price_value';

	/**
	 * Once: find stored variation add-ons (mobo_additional_price) whose decimal reading
	 * differs from the 10.33.67 absint() reading ("0.5", "-5", "1,500", "1500.5", text)
	 * and that were not written by the variation UI after the update. They keep the
	 * absint reading (prices unchanged); one problem report lists them so the
	 * administrator can re-enter the intended value. Retried later on a read error.
	 *
	 * @param int $limit Rows examined.
	 * @return array{status:string,count?:int}
	 */
	public static function maybe_report_legacy_add_ons( $limit = 1000 ) {
		global $wpdb;
		$done = get_option( self::ADDON_REPORT_OPTION, array() );
		if ( is_array( $done ) && ! empty( $done['reportedAt'] ) ) {
			return array( 'status' => 'done' );
		}
		if ( ! is_object( $wpdb ) || ! class_exists( 'Mobo_Core_Product_Pricing_Policy' ) || ! method_exists( 'Mobo_Core_Product_Pricing_Policy', 'additional_price_reading' ) ) {
			return array( 'status' => 'unavailable' );
		}
		/* Same gate as maybe_queue_reprice(): never while the upgrade migration (entity
		 * meta move included) is still running, or the scan could miss rows and finish. */
		if ( ! defined( 'MOBO_CORE_VERSION' ) || MOBO_CORE_VERSION !== trim( (string) get_option( 'mobo_core_db_version', '' ) )
			|| ! class_exists( 'Mobo_Core_Migration' ) || ! Mobo_Core_Migration::normal_runtime_ready() ) {
			return array( 'status' => 'not-ready' );
		}
		$src   = self::meta_source( Mobo_Core_Product_Pricing_Policy::META_ADDITIONAL_PRICE );
		$limit = max( 1, min( 5000, absint( $limit ) ) );
		/* Paged by object id until complete (progress kept between calls). */
		$progress = get_option( self::ADDON_REPORT_OPTION . '_progress', array() );
		$progress = is_array( $progress ) ? $progress : array();
		$after    = absint( $progress['after'] ?? 0 );
		$total    = absint( $progress['count'] ?? 0 );
		$items    = isset( $progress['sample'] ) && is_array( $progress['sample'] ) ? $progress['sample'] : array();
		$wpdb->last_error = '';
		/* Plain digit strings read the same both ways; only the rest can differ. */
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$src['id']} AS object_id, meta_value FROM {$src['table']} WHERE meta_key = %s AND meta_value <> '' AND meta_value NOT REGEXP '^[0-9]+$' AND {$src['id']} > %d ORDER BY {$src['id']} ASC LIMIT %d",
				Mobo_Core_Product_Pricing_Policy::META_ADDITIONAL_PRICE,
				$after,
				$limit
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== trim( (string) ( $wpdb->last_error ?? '' ) ) ) {
			return array( 'status' => 'read-failed' );
		}
		foreach ( $rows as $row ) {
			$after = max( $after, absint( $row['object_id'] ?? 0 ) );
		}
		$page_items = array();
		foreach ( $rows as $row ) {
			$object_id = absint( $row['object_id'] ?? 0 );
			$raw       = (string) ( $row['meta_value'] ?? '' );
			$reading   = Mobo_Core_Product_Pricing_Policy::additional_price_reading( $raw, get_post_meta( $object_id, Mobo_Core_Product_Pricing_Policy::META_ADDITIONAL_PRICE_AS_WRITTEN, true ) );
			if ( $object_id > 0 && ! empty( $reading['legacy'] ) ) {
				$page_items[] = array( 'id' => $object_id, 'stored' => sanitize_text_field( $raw ), 'applied' => null === $reading['value'] ? 0 : absint( $reading['value'] ) );
			}
		}
		$total += count( $page_items );
		$items  = array_slice( array_merge( $items, $page_items ), 0, 50 );
		if ( count( $rows ) >= $limit ) {
			update_option( self::ADDON_REPORT_OPTION . '_progress', array( 'after' => $after, 'count' => $total, 'sample' => $items ), false );
			return array( 'status' => 'partial', 'count' => $total );
		}
		delete_option( self::ADDON_REPORT_OPTION . '_progress' );
		if ( $total > 0 && class_exists( 'Mobo_Core_Problem_Report' ) ) {
			$sample = array_slice( $items, 0, 50 );
			Mobo_Core_Problem_Report::record(
				self::ADDON_PROBLEM_CODE,
				array(
					'severity'    => 'warn',
					'scope'       => 'config',
					'object_type' => 'site',
					'object_id'   => 'legacy_additional_price',
					'title'       => sprintf( 'سود اختصاصی %d واریانت با مقداری غیر از عدد صحیح ذخیره شده است؛ برای ثابت ماندن قیمت‌ها مانند نسخه قبل (عدد صحیح) خوانده می‌شود. مقدار مورد نظر را در خود واریانت دوباره وارد کنید', $total ),
					'detail'      => implode(
						' | ',
						array_map(
							static function ( $item ) {
								return '#' . $item['id'] . ': «' . $item['stored'] . '» → ' . ( $item['applied'] > 0 ? $item['applied'] : 'بدون سود اختصاصی' );
							},
							array_slice( $sample, 0, 15 )
						)
					),
					'data'        => array( 'count' => $total, 'items' => $sample ),
				)
			);
		}
		update_option( self::ADDON_REPORT_OPTION, array( 'reportedAt' => time(), 'count' => $total ), false );
		return array( 'status' => 'reported', 'count' => $total );
	}

	/** Problem report while a legacy semantics with affected data is active. */
	public static function report() {
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		$state = self::state();
		$precedence = ! empty( $state[ self::KIND_PRECEDENCE ] ) && absint( $state['precedenceAffected']['count'] ?? 0 ) > 0;
		$decimal    = false;
		self::report_benefits_as_written();
		if ( ! $precedence ) {
			Mobo_Core_Problem_Report::resolve( self::PROBLEM_CODE, 'pricing_semantics' );
			return;
		}
		Mobo_Core_Problem_Report::record(
			self::PROBLEM_CODE,
			array(
				'severity'    => 'warn',
				'scope'       => 'config',
				'object_type' => 'site',
				'object_id'   => 'pricing_semantics',
				'title'       => 'ترتیب سود نسخه قبل برای قیمت‌های فعلی حفظ شد؛ برای استفاده از رفتار جدید، تأیید مدیر لازم است',
				'detail'      => 'Pricing semantics changed in 10.34; the store keeps the 10.33.67 behaviour until an administrator opts in.',
				'data'        => array(
					'markupPrecedence'   => $precedence,
					'affectedProducts'   => absint( $state['precedenceAffected']['count'] ?? 0 ),
					'affectedProductIds' => array_slice( array_map( 'absint', (array) ( $state['precedenceAffected']['ids'] ?? array() ) ), 0, 20 ),
					'decimalBenefits'    => $decimal,
					'decimalRows'        => count( (array) ( $state['decimalRows'] ?? array() ) ),
				),
			)
		);
	}

	/**
	 * Administrator opt-in to one new semantics. Prices follow on the next
	 * Source update or Reprice (the semantics are part of the pricing hash).
	 *
	 * @param string $kind markupPrecedence|decimalBenefits.
	 * @return bool
	 */
	public static function opt_in( $kind ) {
		if ( self::KIND_PRECEDENCE !== $kind ) { // Q23: no decimal opt-in any more.
			return false;
		}
		$state          = self::state();
		$state[ $kind ] = false;
		$state[ $kind . 'OptedInAt' ] = time();
		update_option( self::OPTION, $state, false );
		self::$state = $state;
		self::report();
		return true;
	}

	/**
	 * Price-policy hash fragment. Review 1: while the 10.33.67 semantics are
	 * active the prices equal 10.33.67's, so the hash must equal 10.33.67's too
	 * (no fragment - otherwise every product misses its fast-skip on the first
	 * sync: a full catalog rewrite with identical prices on every store). Only an
	 * explicit opt-in adds a marker, so the opt-in re-prices.
	 *
	 * @return array
	 */
	public static function fingerprint_fragment() {
		$state = self::state();
		$out   = array();
		$at    = absint( $state[ self::KIND_PRECEDENCE . 'OptedInAt' ] ?? 0 );
		if ( $at > 0 && empty( $state[ self::KIND_PRECEDENCE ] ) ) {
			$out['newMarkupPrecedenceAt'] = $at;
		}
		/* Q23: only a store whose stored rules read differently now gets a marker,
		 * so exactly its affected products are re-priced at once; every other
		 * store keeps the identical hash (no catalog rewrite). */
		if ( ! empty( $state['decimalRows'] ) ) {
			$out['decimalBenefitsAsWritten'] = 1;
		}
		return $out;
	}

	/** @return string Persian line for one changed rule (Q23). */
	public static function benefit_change_text( $row ) {
		$fmt = static function ( $v ) {
			$v = (float) $v;
			return abs( $v - round( $v ) ) < 0.000001 ? number_format( $v ) : rtrim( rtrim( number_format( $v, 4, '.', ',' ), '0' ), '.' );
		};
		if ( 'percentage' === ( $row['type'] ?? '' ) ) {
			return sprintf( 'درصد سود قاعده‌ی %s٪ قبلاً به‌اشتباه %s٪ اعمال می‌شد؛ از این نسخه همان %s٪ اعمال می‌شود', $fmt( $row['new'] ?? 0 ), $fmt( $row['legacy'] ?? 0 ), $fmt( $row['new'] ?? 0 ) );
		}
		return sprintf( 'سود ثابت قاعده‌ی %s قبلاً به‌اشتباه %s اعمال می‌شد؛ از این نسخه همان %s اعمال می‌شود', $fmt( $row['new'] ?? 0 ), $fmt( $row['legacy'] ?? 0 ), $fmt( $row['new'] ?? 0 ) );
	}

	/** Q23: one problem per changed rule (stable object id), recorded once. */
	private static function report_benefits_as_written() {
		$state = self::state();
		$rows  = (array) ( $state['decimalRows'] ?? array() );
		if ( empty( $rows ) || ! empty( $state['decimalReportedAt'] ) || ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		foreach ( $rows as $row ) {
			Mobo_Core_Problem_Report::record(
				'pricing_rule_benefit_as_written',
				array(
					'severity'    => 'info',
					'scope'       => 'config',
					'object_type' => 'site',
					'object_id'   => 'benefit_row_' . absint( $row['row'] ?? 0 ) . '_' . md5( (string) ( $row['benefit'] ?? '' ) ),
					'title'       => self::benefit_change_text( $row ),
					'detail'      => 'Dynamic-price benefit now applies as written (owner decision Q23).',
					'data'        => array( 'row' => absint( $row['row'] ?? 0 ), 'benefit' => (string) ( $row['benefit'] ?? '' ), 'previously' => (float) ( $row['legacy'] ?? 0 ), 'now' => (float) ( $row['new'] ?? 0 ) ),
				)
			);
		}
		$state['decimalReportedAt'] = time();
		update_option( self::OPTION, $state, false );
		self::$state = $state;
	}

	/**
	 * Table holding a product meta key: Custom Storage (entity meta) once the entity-meta
	 * fence is authoritative for the key, wp_postmeta before.
	 *
	 * @param string $meta_key Key.
	 * @return array{table:string,id:string}
	 */
	private static function meta_source( $meta_key ) {
		global $wpdb;
		if ( class_exists( 'Mobo_Core_Storage_Entity_Meta_Retirement' )
			&& Mobo_Core_Storage_Entity_Meta_Retirement::is_authoritative()
			&& Mobo_Core_Storage_Entity_Meta_Retirement::is_managed_key( $meta_key ) ) {
			$table = preg_replace( '/[^A-Za-z0-9_]/', '', (string) Mobo_Core_Storage_Entity_Meta_Retirement::table_name() );
			if ( '' !== $table ) {
				return array( 'table' => $table, 'id' => 'woo_object_id' );
			}
		}
		return array( 'table' => $wpdb->postmeta, 'id' => 'post_id' );
	}

	/** Review 3: a product's add-on/override changed -> re-evaluate later (cheap flag). */
	public static function mark_dirty( $meta_id, $object_id, $meta_key ) {
		if ( in_array( (string) $meta_key, array( 'mobo_additional_price', 'mobo_core_pricing_override_enabled', '_mobo_pricing_override_enabled' ), true ) ) {
			self::note_precedence_input_changed();
		}
	}

	/**
	 * A variation add-on or a parent percentage override was written. Called by the
	 * writers themselves too: after the entity-meta fence those writes are served by
	 * Custom Storage and fire no added/updated/deleted_post_meta hook.
	 *
	 * @return void
	 */
	public static function note_precedence_input_changed() {
		$state = self::state();
		if ( ! empty( $state['from'] ) && ! empty( $state[ self::KIND_PRECEDENCE ] ) && empty( $state[ self::KIND_PRECEDENCE . 'OptedInAt' ] ) && empty( $state['dirty'] ) ) {
			$state['dirty'] = 1;
			update_option( self::OPTION, $state, false );
			self::$state = $state;
		}
	}

	/**
	 * Review 3: on an upgraded store that has not opted in, the precedence flag
	 * follows the data (set while something is affected). At most every 10 min.
	 *
	 * @param bool $force Ignore the throttle.
	 * @return void
	 */
	public static function maybe_reevaluate( $force = false ) {
		$state = self::state();
		if ( empty( $state['from'] ) || ! empty( $state[ self::KIND_PRECEDENCE . 'OptedInAt' ] ) || empty( $state[ self::KIND_PRECEDENCE ] ) ) {
			return; // Review2 2: nothing to clear (it is never set again).
		}
		if ( ! $force && ( empty( $state['dirty'] ) || time() - absint( $state['reevaluatedAt'] ?? 0 ) < 600 ) ) {
			return;
		}
		$affected                = self::precedence_affected_products( 50 );
		$state['reevaluatedAt']  = time();
		if ( ! empty( $affected['error'] ) ) {
			/* Review2 1: unknown -> keep the flag, try again later. */
			$state['dirty'] = 1;
			update_option( self::OPTION, $state, false );
			self::$state = $state;
			return;
		}
		/* Review2 2: re-evaluation only CLEARS the flag (nothing affected any more).
		 * It never sets it: a store adopted with nothing affected runs the new
		 * semantics for good, so a later add-on under an override can never switch
		 * an existing price back at the next Source change. */
		if ( 0 === absint( $affected['count'] ) ) {
			$state[ self::KIND_PRECEDENCE ] = false;
		}
		$state['precedenceAffected'] = $affected;
		$state['dirty']              = 0;
		update_option( self::OPTION, $state, false );
		self::$state = $state;
		self::report();
	}

	public static function register_hooks() {
		add_action( 'admin_notices', array( __CLASS__, 'render_admin_notice' ) );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'mark_dirty' ), 10, 3 );
		}
		add_action( 'admin_post_' . self::ACTION_OPT_IN, array( __CLASS__, 'handle_opt_in' ) );
		add_action( 'admin_post_' . self::ACTION_DISMISS_BENEFIT, array( __CLASS__, 'handle_dismiss_benefit_notice' ) );
	}

	/** Persian admin notice with an explicit opt-in per semantics. */
	public static function render_admin_notice() {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::maybe_reevaluate();
		self::maybe_queue_reprice();
		$state = self::state();
		$items = array();
		$count = absint( $state['precedenceAffected']['count'] ?? 0 );
		if ( ! empty( $state[ self::KIND_PRECEDENCE ] ) && $count > 0 ) {
			$ids = array_slice( array_map( 'absint', (array) ( $state['precedenceAffected']['ids'] ?? array() ) ), 0, 10 );
			$items[ self::KIND_PRECEDENCE ] = sprintf( 'برای %d تنوع، هم «سود ثابت تنوع» و هم «درصد سفارشی محصول مادر» تعریف شده است. مثل نسخه قبل، درصد محصول مادر اعمال می‌شود (شناسه‌ها: %s). در نسخه جدید سود ثابت تنوع اولویت دارد.', $count, implode( '، ', $ids ) );
		}
		self::render_benefit_notice( $state );
		if ( empty( $items ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>موبو: قیمت‌های فعلی شما بدون تغییر ماند.</strong> رفتار قیمت‌گذاری در این نسخه تغییر کرده است. تا وقتی شما تأیید نکنید، رفتار نسخه قبل حفظ می‌شود:</p><ul>';
		foreach ( $items as $kind => $text ) {
			echo '<li>' . esc_html( $text ) . ' <form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" onsubmit="return confirm(' . esc_attr( wp_json_encode( 'با این کار قیمت این محصولات در به‌روزرسانی بعدی تغییر می‌کند. ادامه می‌دهید؟' ) ) . ');">'
				. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_OPT_IN ) . '"><input type="hidden" name="kind" value="' . esc_attr( $kind ) . '">'
				. wp_nonce_field( self::ACTION_OPT_IN . '_' . $kind, '_wpnonce', true, false )
				. '<button type="submit" class="button">استفاده از رفتار جدید</button></form></li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Q23: one-time notice (until the administrator closes it) listing each rule
	 * whose benefit now applies as written.
	 *
	 * @param array $state State.
	 * @return void
	 */
	private static function render_benefit_notice( $state ) {
		$rows = (array) ( $state['decimalRows'] ?? array() );
		if ( empty( $rows ) || ! empty( $state['decimalNoticeDismissedAt'] ) ) {
			return;
		}
		echo '<div class="notice notice-info"><p><strong>موبو: قیمت‌گذاری پویا اصلاح شد.</strong></p><ul>';
		foreach ( array_slice( $rows, 0, 10 ) as $row ) {
			echo '<li>' . esc_html( self::benefit_change_text( $row ) ) . '</li>';
		}
		echo '</ul><p>قیمت محصولات مربوط در اولین اجرای همگام‌سازی یا بازقیمت‌گذاری به‌روز می‌شود.</p>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION_DISMISS_BENEFIT ) . '">'
			. wp_nonce_field( self::ACTION_DISMISS_BENEFIT, '_wpnonce', true, false )
			. '<button type="submit" class="button">متوجه شدم</button></form></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	}

	/** admin-post: close the one-time benefit notice. */
	public static function handle_dismiss_benefit_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی کافی ندارید.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_DISMISS_BENEFIT );
		$state = self::state();
		$state['decimalNoticeDismissedAt'] = time();
		update_option( self::OPTION, $state, false );
		self::$state = $state;
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/** admin-post: explicit opt-in (manage_woocommerce + nonce). */
	public static function handle_opt_in() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی کافی ندارید.', '', array( 'response' => 403 ) );
		}
		$kind = isset( $_POST['kind'] ) ? sanitize_text_field( wp_unslash( $_POST['kind'] ) ) : '';
		check_admin_referer( self::ACTION_OPT_IN . '_' . $kind );
		self::opt_in( $kind );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
