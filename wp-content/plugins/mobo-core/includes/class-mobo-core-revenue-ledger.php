<?php
/**
 * Immutable Mobo revenue ledger stored on WooCommerce orders.
 *
 * Source cost is frozen before/at successful Mobo submission. One immutable
 * financial record is created when the WooCommerce order reaches completed.
 * Only successfully submitted all-Mobo / single-Connection orders are eligible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mobo_Core_Revenue_Ledger {

	const LEDGER_VERSION = 1;

	const META_LEDGER_VERSION = '_mobo_revenue_ledger_version';
	const META_LEDGER_RECORD  = '_mobo_revenue_ledger_v1';
	const META_CALCULATED_AT  = '_mobo_revenue_calculated_at';
	const META_CONNECTION_ID  = '_mobo_revenue_connection_id';

	const ITEM_META_SOURCE_UNIT_COST   = '_mobo_revenue_source_unit_cost';
	const ITEM_META_SOURCE_SNAPSHOT_AT = '_mobo_revenue_source_snapshot_at';
	const ITEM_META_SOURCE_UNIT        = '_mobo_revenue_source_unit';

	const OPTION_REVISION = 'mobo_core_revenue_ledger_revision';
	const OPTION_CACHE    = 'mobo_core_revenue_summary_cache_v2'; // v2 (10.34.101): refunded/cancelled orders left out of the totals; old caches ignored.

	/** Bounded summary: resumable build state per scope (keyset cursor + partial aggregates). */
	const OPTION_BUILD = 'mobo_core_revenue_summary_build_v2';

	/** A complete summary is rebuilt after this long (the 30-day window ages; new records are applied incrementally). */
	const SUMMARY_TTL_SECONDS = 21600;

	/** Wall-clock budget of one summary build slice inside a REST request. */
	const BUILD_BUDGET_SECONDS = 3.0;

	/** Ledger rows read per keyset page (no order objects are loaded). */
	const BUILD_PAGE_SIZE = 200;

	const RECENT_KEEP = 10;

	/**
	 * Internal line-item metadata must remain stored for immutable revenue
	 * calculations, but it must never leak into order screens, customer order
	 * details, emails, or invoice plugins that use WooCommerce formatted meta.
	 *
	 * @return string[]
	 */
	public static function get_hidden_item_meta_keys() {
		$identity_keys = method_exists( 'Mobo_Core_Checkout_Validator', 'get_internal_order_item_meta_keys' )
			? Mobo_Core_Checkout_Validator::get_internal_order_item_meta_keys()
			: array(
				'_mobo_identity_captured',
				'_mobo_identity_is_mobo',
				'_mobo_identity_product_guid',
				'_mobo_identity_variant_guid',
				'_mobo_identity_portal_product_id',
				'_mobo_identity_portal_variant_id',
				'_mobo_identity_sku',
				'_mobo_identity_captured_at',
				'_mobo_identity_connection_id',
			);

		return array_values(
			array_unique(
				array_merge(
					array( self::ITEM_META_SOURCE_UNIT_COST, self::ITEM_META_SOURCE_SNAPSHOT_AT, self::ITEM_META_SOURCE_UNIT ),
					$identity_keys
				)
			)
		);
	}

	/**
	 * Hide the revenue snapshot fields in WooCommerce's admin order-item meta UI.
	 * Raw metadata remains available to the ledger through WC_Order_Item::get_meta().
	 *
	 * @param string[] $hidden_meta Existing hidden item-meta keys.
	 * @return string[]
	 */
	public static function hide_internal_order_item_meta( $hidden_meta ) {
		$hidden_meta = is_array( $hidden_meta ) ? $hidden_meta : array();
		return array_values( array_unique( array_merge( $hidden_meta, self::get_hidden_item_meta_keys() ) ) );
	}

	/**
	 * Remove internal revenue fields from display-oriented formatted item meta.
	 * This covers storefront order details, emails, and invoice/PDF integrations
	 * that consume WC_Order_Item::get_formatted_meta_data().
	 *
	 * @param array         $formatted_meta Formatted WC_Meta_Data objects.
	 * @param WC_Order_Item $item           Order item being formatted.
	 * @return array
	 */
	public static function filter_internal_formatted_item_meta( $formatted_meta, $item = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by WooCommerce filter signature.
		if ( ! is_array( $formatted_meta ) || empty( $formatted_meta ) ) {
			return $formatted_meta;
		}

		$hidden = array_fill_keys( self::get_hidden_item_meta_keys(), true );

		foreach ( $formatted_meta as $index => $meta ) {
			$key = '';
			if ( is_object( $meta ) && isset( $meta->key ) ) {
				$key = (string) $meta->key;
			} elseif ( is_array( $meta ) && isset( $meta['key'] ) ) {
				$key = (string) $meta['key'];
			}

			if ( '' !== $key && isset( $hidden[ $key ] ) ) {
				unset( $formatted_meta[ $index ] );
			}
		}

		return array_values( $formatted_meta );
	}

	public function capture_checkout_line_item_source_cost( $item, $cart_item_key, $values, $order ) {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return;
		}

		$product = isset( $values['data'] ) && $values['data'] instanceof WC_Product
			? $values['data']
			: $item->get_product();
		$identity = $this->get_line_item_identity( $item, $product, true );

		if ( empty( $identity['known'] ) || empty( $identity['isMobo'] ) || absint( $identity['connectionId'] ?? 0 ) <= 0 ) {
			return;
		}

		$connection_id = absint( $identity['connectionId'] );
		$callback = function () use ( $item, $product, $connection_id ) {
			$cost = $this->get_source_unit_cost(
				absint( $item->get_product_id() ),
				absint( $item->get_variation_id() ),
				$product
			);
			if ( null !== $cost ) {
				$this->persist_item_cost_snapshot( $item, $cost, $connection_id );
			}
		};

		$current_connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		if ( class_exists( 'Mobo_Core_Connection_Context' ) && $current_connection_id !== $connection_id ) {
			Mobo_Core_Connection_Context::run( $connection_id, $callback );
			return;
		}
		$callback();
	}

	public function handle_mobo_order_submission_success( $order_id, $mobo_order_id = 0, $payment_json = array() ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$this->snapshot_missing_source_costs( $order );

		if ( $order->has_status( 'completed' ) ) {
			$this->record_order_if_eligible( $order );
		}
	}

	public function handle_order_completed( $order_id, $order = null ) {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( absint( $order_id ) );
		}

		if ( $order instanceof WC_Order ) {
			$this->record_order_if_eligible( $order );
		}
	}

	/**
	 * Order statuses whose ledger record stays stored (immutable) but is not counted
	 * in the totals: the order was refunded or cancelled after completion (owner
	 * decision 2026-12-10). Moving the order back to completed counts it again.
	 *
	 * @return string[] Statuses without the wc- prefix.
	 */
	public static function excluded_statuses() {
		return array( 'refunded', 'cancelled' );
	}

	/**
	 * @param string $status Order status with or without the wc- prefix.
	 * @return bool
	 */
	public static function status_excluded( $status ) {
		$status = strtolower( preg_replace( '/^wc-/', '', trim( (string) $status ) ) );
		return in_array( $status, self::excluded_statuses(), true );
	}

	/**
	 * A ledger order entering or leaving a refunded/cancelled status changes the
	 * totals: the cached summaries are dropped and rebuilt (bounded) on next read.
	 *
	 * @param int    $order_id Order id.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 * @param mixed  $order    Order.
	 * @return void
	 */
	public function handle_order_status_changed( $order_id, $from, $to, $order = null ) {
		if ( self::status_excluded( $from ) === self::status_excluded( $to ) ) {
			return;
		}
		if ( ! $order instanceof WC_Order ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null;
		}
		if ( ! $order instanceof WC_Order || '' === (string) $order->get_meta( self::META_LEDGER_VERSION, true ) ) {
			return;
		}
		$this->invalidate_summary_cache();
	}

	public function snapshot_missing_source_costs( $order ) {
		$result = array(
			'snapshotted' => 0,
			'missing'     => 0,
			'moboItems'   => 0,
		);

		if ( ! $order instanceof WC_Order ) {
			return $result;
		}

		$changed = false;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();
			$identity = $this->get_line_item_identity( $item, $product, true );
			if ( empty( $identity['known'] ) || empty( $identity['isMobo'] ) ) {
				continue;
			}

			$result['moboItems']++;
			$connection_id = absint( $identity['connectionId'] ?? 0 );
			if ( $connection_id <= 0 ) {
				$result['missing']++;
				continue;
			}

			if ( null !== $this->get_item_cost_snapshot( $item ) ) {
				continue;
			}

			if ( ! $product instanceof WC_Product ) {
				$result['missing']++;
				continue;
			}

			$cost_callback = function () use ( $item, $product ) {
				return $this->get_source_unit_cost(
					absint( $item->get_product_id() ),
					absint( $item->get_variation_id() ),
					$product
				);
			};
			$current_connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
			$cost = class_exists( 'Mobo_Core_Connection_Context' ) && $current_connection_id !== $connection_id
				? Mobo_Core_Connection_Context::run( $connection_id, $cost_callback )
				: $cost_callback();

			if ( null === $cost ) {
				$result['missing']++;
				continue;
			}

			$this->persist_item_cost_snapshot( $item, $cost, $connection_id );
			$item_id = absint( $item->save() );
			$stored_cost = $item_id > 0 && function_exists( 'wc_get_order_item_meta' )
				? wc_get_order_item_meta( $item_id, self::ITEM_META_SOURCE_UNIT_COST, true )
				: '';
			$stored_at = $item_id > 0 && function_exists( 'wc_get_order_item_meta' )
				? wc_get_order_item_meta( $item_id, self::ITEM_META_SOURCE_SNAPSHOT_AT, true )
				: '';
			if ( $item_id <= 0 || '' === (string) $stored_cost || ! is_numeric( $stored_cost ) || absint( $stored_at ) <= 0 ) {
				$result['missing']++;
				continue;
			}
			$result['snapshotted']++;
			$changed = true;
		}

		if ( $changed ) {
			$order->save();
		}

		return $result;
	}

	public function record_order_if_eligible( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_revenue_invalid_order', 'Revenue ledger requires a valid WooCommerce order.' );
		}

		$existing = $order->get_meta( self::META_LEDGER_RECORD, true );
		$proven = ! class_exists( 'Mobo_Core_Checkout_Validator' ) || ! method_exists( 'Mobo_Core_Checkout_Validator', 'purchase_proven' ) || Mobo_Core_Checkout_Validator::purchase_proven( $order );
		if ( is_array( $existing ) && ! empty( $existing ) && absint( $existing['orderId'] ?? 0 ) === absint( $order->get_id() ) ) {
			if ( ! $proven ) {
				/* An "own" record an earlier build wrote on an order whose purchase is
				 * not proven (a completed copy): not confirmed as a valid record. */
				return new WP_Error( 'mobo_core_revenue_purchase_unproven', 'The revenue record on this order was written by an earlier build, but its Mobo purchase data is not proven to be its own.' );
			}
			return $existing;
		}
		/* A record copied from another order (duplication plugin) is not this
		 * order's: it goes through the proof gate below like a missing one. */

		if ( ! $order->has_status( 'completed' ) ) {
			return new WP_Error( 'mobo_core_revenue_order_not_completed', 'Revenue ledger is created only for completed WooCommerce orders.' );
		}

		if (
			'yes' !== (string) $order->get_meta( '_mobo_order_submitted', true )
			|| absint( $order->get_meta( '_mobo_order_id', true ) ) <= 0
		) {
			return new WP_Error( 'mobo_core_revenue_not_mobo_order', 'Order has no successful Mobo submission.' );
		}

		/* Only a purchase proven to be THIS order's gets a revenue record: a
		 * completed copy carrying another order's purchase data must never get an
		 * "own" record (it would later read as proof of a purchase it never had). */
		if ( ! $proven ) {
			return new WP_Error( 'mobo_core_revenue_purchase_unproven', 'The Mobo purchase data on this order is not proven to be its own (copied or unprovable); no revenue record.' );
		}

		$order_id = absint( $order->get_id() );
		$lock = class_exists( 'Mobo_Core_Lock' )
			? Mobo_Core_Lock::acquire( 'revenue_order_' . $order_id, 30 )
			: false;

		if ( class_exists( 'Mobo_Core_Lock' ) && false === $lock ) {
			return new WP_Error( 'mobo_core_revenue_order_locked', 'Revenue calculation is already running for this order.' );
		}

		try {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				return new WP_Error( 'mobo_core_revenue_order_missing', 'Order disappeared before revenue calculation.' );
			}

			$existing = $order->get_meta( self::META_LEDGER_RECORD, true );
			if ( is_array( $existing ) && ! empty( $existing ) && absint( $existing['orderId'] ?? 0 ) === $order_id ) {
				return $existing;
			}

			$scope = $this->resolve_order_connection_scope( $order, false );
			if ( is_wp_error( $scope ) ) {
				return $scope;
			}
			$connection_id = absint( $scope['connectionId'] ?? 0 );

			$snapshot = $this->snapshot_missing_source_costs( $order );
			if ( absint( $snapshot['moboItems'] ) <= 0 ) {
				return new WP_Error( 'mobo_core_revenue_no_mobo_items', 'Completed order contains no Mobo line item.' );
			}
			if ( absint( $snapshot['missing'] ) > 0 ) {
				return new WP_Error(
					'mobo_core_revenue_source_cost_missing',
					sprintf( 'Source cost snapshot is missing for %d Mobo order item(s).', absint( $snapshot['missing'] ) )
				);
			}

			$item_count = 0;
			$quantity = 0.0;
			$customer_sales = 0.0;
			$customer_tax = 0.0;
			$mobo_cost = 0.0;
			$source_units = array();

			foreach ( $order->get_items( 'line_item' ) as $item ) {
				if ( ! $item instanceof WC_Order_Item_Product ) {
					continue;
				}

				$identity = $this->get_line_item_identity( $item, $item->get_product(), false );
				if ( empty( $identity['known'] ) || empty( $identity['isMobo'] ) || absint( $identity['connectionId'] ?? 0 ) !== $connection_id ) {
					return new WP_Error( 'mobo_core_revenue_order_scope_changed', 'Immutable order ownership no longer matches the revenue ledger Connection.' );
				}

				$unit_cost = $this->get_item_cost_snapshot( $item );
				if ( null === $unit_cost ) {
					return new WP_Error( 'mobo_core_revenue_source_cost_missing', 'A Mobo line item has no immutable source cost snapshot.' );
				}
				/* C4: the snapshot is in the Source unit; the sale is in the order
				 * currency. Legacy snapshots without a stored unit use the owning
				 * Connection's current Source contract unit. */
				$source_unit = (string) $item->get_meta( self::ITEM_META_SOURCE_UNIT, true );
				if ( '' === $source_unit ) {
					$source_unit = $this->source_unit_for_connection( $connection_id );
				}
				$source_units[ strtoupper( sanitize_text_field( $source_unit ) ) ] = true;
				$unit_cost = self::convert_cost_to_order_currency( $unit_cost, $source_unit, (string) $order->get_currency() );
				if ( null === $unit_cost ) {
					return new WP_Error( 'mobo_core_revenue_currency_unconvertible', 'Source cost unit cannot be converted to the order currency.' );
				}

				$line_quantity = max( 0, (float) $item->get_quantity() );
				$item_count++;
				$quantity += $line_quantity;
				$customer_sales += (float) $item->get_total();
				$customer_tax += (float) $item->get_total_tax();
				$mobo_cost += $unit_cost * $line_quantity;
			}

			$gross_profit = $customer_sales - $mobo_cost;
			$margin = $customer_sales > 0 ? ( $gross_profit / $customer_sales ) * 100 : 0.0;
			$date_completed = $order->get_date_completed();
			$completed_at = $date_completed instanceof WC_DateTime ? $date_completed->getTimestamp() : time();
			$calculated_at = time();

			$record = array(
				'schemaVersion'        => self::LEDGER_VERSION,
				'orderId'              => $order_id,
				'moboOrderId'          => absint( $order->get_meta( '_mobo_order_id', true ) ),
				'connectionId'         => $connection_id,
				'currency'             => strtoupper( sanitize_text_field( (string) $order->get_currency() ) ),
				'itemCount'            => $item_count,
				'quantity'             => $this->round_number( $quantity ),
				'customerSales'        => $this->round_number( $customer_sales ),
				'customerTax'          => $this->round_number( $customer_tax ),
				'moboCost'             => $this->round_number( $mobo_cost ),
				'grossProfit'          => $this->round_number( $gross_profit ),
				'grossMarginPercent'   => $this->round_number( $margin ),
				'orderCompletedAt'     => gmdate( 'c', $completed_at ),
				'orderCompletedAtUnix' => $completed_at,
				'calculatedAt'         => gmdate( 'c', $calculated_at ),
				'calculatedAtUnix'     => $calculated_at,
				'costBasis'            => 'mobo-api-price-snapshot',
				/* moboCost is in costUnit (the order currency), converted from costSourceUnit.
				 * Records without costConverted (10.33.x) hold an unconverted Source-unit
				 * cost and are reported separately by the summary. */
				'costUnit'             => strtoupper( sanitize_text_field( (string) $order->get_currency() ) ),
				'costSourceUnit'       => 1 === count( $source_units ) ? (string) array_key_first( $source_units ) : 'MIXED',
				'costConverted'        => true,
			);

			$order->update_meta_data( self::META_LEDGER_VERSION, (string) self::LEDGER_VERSION );
			$order->update_meta_data( self::META_LEDGER_RECORD, $record );
			$order->update_meta_data( self::META_CALCULATED_AT, $calculated_at );
			$order->update_meta_data( self::META_CONNECTION_ID, $connection_id );
			$saved_order_id = absint( $order->save() );
			if ( $saved_order_id !== $order_id ) {
				return new WP_Error( 'mobo_core_revenue_ledger_persist_failed', 'Revenue ledger could not be persisted on the WooCommerce order.' );
			}

			$fresh_order = wc_get_order( $order_id );
			$fresh_record = $fresh_order instanceof WC_Order ? $fresh_order->get_meta( self::META_LEDGER_RECORD, true ) : null;
			if ( ! $fresh_order instanceof WC_Order
				|| ! is_array( $fresh_record )
				|| absint( isset( $fresh_record['orderId'] ) ? $fresh_record['orderId'] : 0 ) !== $order_id
				|| absint( $fresh_order->get_meta( self::META_LEDGER_VERSION, true ) ) !== self::LEDGER_VERSION
				|| absint( $fresh_order->get_meta( self::META_CALCULATED_AT, true ) ) !== $calculated_at
				|| absint( $fresh_order->get_meta( self::META_CONNECTION_ID, true ) ) !== $connection_id
				|| absint( $fresh_record['connectionId'] ?? 0 ) !== $connection_id
			) {
				return new WP_Error( 'mobo_core_revenue_ledger_postcondition_failed', 'Revenue ledger save failed its durable post-write verification.' );
			}

			/* Incremental: the new record is added to the cached summaries (and to a
			 * build in progress that already passed this order) instead of dropping the
			 * cache, which forced a full rebuild on the next summary request. */
			$this->apply_record_to_summary_cache( $fresh_record );
			do_action( 'mobo_core_revenue_ledger_recorded', $order_id, $fresh_record );

			return $fresh_record;
		} finally {
			if ( class_exists( 'Mobo_Core_Lock' ) && false !== $lock ) {
				Mobo_Core_Lock::release( 'revenue_order_' . $order_id, $lock );
			}
		}
	}

	/**
	 * Backfill Connection ownership for pre-Multi-Connection immutable ledgers.
	 *
	 * Financial fields are never recalculated. Only missing ownership metadata is
	 * enriched, and only when ownership is provable from durable evidence:
	 * - embedded ledger Connection id;
	 * - order-level revenue Connection id;
	 * - one unambiguous immutable line-item Connection id; or
	 * - a single Connection installation (the historical pre-Multi-Connection case).
	 *
	 * Ambiguous/multi-Connection evidence is preserved fail-closed.
	 *
	 * @param int $limit Maximum candidate orders to inspect.
	 * @return array
	 */
	public function backfill_legacy_connection_ownership( $limit = 100 ) {
		global $wpdb;
		$limit = max( 1, min( 500, absint( $limit ) ) );
		$result = array( 'status'=>'ok','inspected'=>0,'updated'=>0,'blocked'=>0,'remaining'=>0,'blockedIds'=>array() );
		if ( ! function_exists( 'wc_get_order' ) || ! class_exists( 'Mobo_Core_Connection_Repository' ) ) {
			$result['status']='unavailable'; return $result;
		}
		$connections = Mobo_Core_Connection_Repository::list_all();
		$connections = is_array($connections)?$connections:array(); $known=array();
		foreach($connections as $row){$id=absint(is_array($row)?($row['id']??0):0);if($id>0){$known[$id]=true;}}
		$sole_connection_id = 1===count($known)?(int)array_key_first($known):0;

		/* Pre-HPOS ledgers can survive only in wp_postmeta even when current order
		 * authority is HPOS. Discover that durable legacy evidence directly, then
		 * perform every mutation and postcondition through WooCommerce CRUD. */
		$cursor = absint( get_option( 'mobo_core_103477_revenue_ledger_backfill_cursor', 0 ) );
		$blocked_ids = get_option( 'mobo_core_103477_revenue_ledger_backfill_blocked_ids', array() );
		$blocked_ids = is_array($blocked_ids)?array_values(array_unique(array_filter(array_map('absint',$blocked_ids)))):array();
		/* HPOS authoritative with compatibility sync off: ledgers written after the
		 * switch exist only in the HPOS meta table. A second phase walks that table
		 * (order_id cursor) after wp_postmeta is exhausted. */
		$hpos_meta_table = self::hpos_meta_table();
		$phase = sanitize_key( (string) get_option( 'mobo_core_103477_revenue_ledger_backfill_phase', 'postmeta' ) );
		if ( 'hpos' !== $phase || '' === $hpos_meta_table ) {
			$phase = 'postmeta';
		}
		$scan = self::backfill_candidate_sql( $phase, $hpos_meta_table );
		$wpdb->last_error = '';
		$ids = $wpdb->get_col( $wpdb->prepare( $scan['select'], self::META_LEDGER_RECORD, self::META_LEDGER_VERSION, (string)self::LEDGER_VERSION, $cursor, $limit ) );
		if ( '' !== trim( (string) $wpdb->last_error ) || ! is_array( $ids ) ) {
			$result['status'] = 'read-failed'; $result['remaining'] = 1; return $result;
		}
		$ids=is_array($ids)?array_values(array_filter(array_map('absint',$ids))):array();
		$last_cursor=$cursor;

		foreach($ids as $order_id){
			$result['inspected']++; $last_cursor=max($last_cursor,$order_id);
			$order=wc_get_order($order_id); if(!$order instanceof WC_Order){$blocked_ids[]=$order_id;continue;}
			$order_record=$order->get_meta(self::META_LEDGER_RECORD,true);
			$legacy_record=get_post_meta($order_id,self::META_LEDGER_RECORD,true);
			$order_record=is_array($order_record)?$order_record:array(); $legacy_record=is_array($legacy_record)?$legacy_record:array();
			$record=!empty($order_record)?$order_record:$legacy_record;
			if(empty($record)||absint($record['schemaVersion']??0)!==self::LEDGER_VERSION||absint($record['orderId']??0)!==$order_id){$blocked_ids[]=$order_id;continue;}
			if(!empty($order_record)&&!empty($legacy_record)){
				$a=$order_record;$b=$legacy_record;unset($a['connectionId'],$b['connectionId']);
				if(maybe_serialize($a)!==maybe_serialize($b)){$blocked_ids[]=$order_id;continue;}
			}
			$evidence=array(); $embedded=absint($record['connectionId']??0); if($embedded>0)$evidence[$embedded]=true;
			$order_owner=absint($order->get_meta(self::META_CONNECTION_ID,true)); if($order_owner>0)$evidence[$order_owner]=true;
			foreach($order->get_items('line_item') as $item){if(!is_object($item)||!method_exists($item,'get_meta'))continue;$cid=absint($item->get_meta('_mobo_identity_connection_id',true));if($cid>0)$evidence[$cid]=true;}
			if(count($evidence)>1){$blocked_ids[]=$order_id;continue;}
			$connection_id=1===count($evidence)?(int)array_key_first($evidence):$sole_connection_id;
			if($connection_id<=0||!isset($known[$connection_id])){$blocked_ids[]=$order_id;continue;}
			$already_embedded=absint($record['connectionId']??0)===$connection_id;
			$already_owner=absint($order->get_meta(self::META_CONNECTION_ID,true))===$connection_id;
			$record['connectionId']=$connection_id;
			$order->update_meta_data(self::META_LEDGER_RECORD,$record); $order->update_meta_data(self::META_CONNECTION_ID,$connection_id);
			$saved=absint($order->save()); if($saved!==$order_id){$blocked_ids[]=$order_id;continue;}
			/* Enrich the legacy shadow too when it exists. This is ownership metadata
			 * only; immutable financial values are byte-for-byte preserved above. */
			if(!empty($legacy_record)){update_post_meta($order_id,self::META_LEDGER_RECORD,$record);update_post_meta($order_id,self::META_CONNECTION_ID,$connection_id);}
			$fresh=wc_get_order($order_id);$fresh_record=$fresh instanceof WC_Order?$fresh->get_meta(self::META_LEDGER_RECORD,true):null;
			$legacy_fresh=get_post_meta($order_id,self::META_LEDGER_RECORD,true);
			if(!$fresh instanceof WC_Order||absint($fresh->get_meta(self::META_CONNECTION_ID,true))!==$connection_id||!is_array($fresh_record)||absint($fresh_record['connectionId']??0)!==$connection_id||(!empty($legacy_record)&&(!is_array($legacy_fresh)||absint($legacy_fresh['connectionId']??0)!==$connection_id))){$blocked_ids[]=$order_id;continue;}
			$blocked_ids=array_values(array_diff($blocked_ids,array($order_id))); if(!$already_embedded||!$already_owner)$result['updated']++;
		}
		update_option('mobo_core_103477_revenue_ledger_backfill_cursor',$last_cursor,false);
		$more=absint($wpdb->get_var($wpdb->prepare($scan['more'],self::META_LEDGER_VERSION,(string)self::LEDGER_VERSION,$last_cursor)));
		$blocked_ids=array_values(array_unique(array_filter(array_map('absint',$blocked_ids)))); update_option('mobo_core_103477_revenue_ledger_backfill_blocked_ids',$blocked_ids,false);
		if($more>0){$result['remaining']=1;}
		elseif('postmeta'===$phase&&''!==$hpos_meta_table){
			/* wp_postmeta exhausted; continue with the HPOS-only ledgers. */
			update_option('mobo_core_103477_revenue_ledger_backfill_phase','hpos',false);
			delete_option('mobo_core_103477_revenue_ledger_backfill_cursor');
			$result['remaining']=1;
		}
		else{
			/* G3: one pass only. Blocked ids are reported (blockedIds) for admin review;
			 * they no longer keep the pass pending, which restarted it from 0 forever. */
			delete_option('mobo_core_103477_revenue_ledger_backfill_cursor');delete_option('mobo_core_103477_revenue_ledger_backfill_phase');$result['remaining']=0;
			$result['status']=empty($blocked_ids)?'complete':'complete-with-blocked';
		}
		$result['blocked']=count($blocked_ids);$result['blockedIds']=array_slice($blocked_ids,0,25);if($result['remaining']>0&&$result['updated']===0)$result['status']='blocked';
		if($result['updated']>0)$this->invalidate_summary_cache(); return $result;
	}


	/**
	 * HPOS order meta table when HPOS is the authoritative order store ('' otherwise).
	 *
	 * @return string
	 */
	public static function hpos_meta_table() {
		global $wpdb;
		$util = '\\Automattic\\WooCommerce\\Utilities\\OrderUtil';
		if ( ! class_exists( $util ) || ! method_exists( $util, 'custom_orders_table_usage_is_enabled' ) || ! call_user_func( array( $util, 'custom_orders_table_usage_is_enabled' ) ) ) {
			return '';
		}
		$store = '\\Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore';
		if ( class_exists( $store ) && method_exists( $store, 'get_meta_table_name' ) ) {
			return (string) call_user_func( array( $store, 'get_meta_table_name' ) );
		}
		return $wpdb->prefix . 'wc_orders_meta';
	}

	/**
	 * Pure: candidate discovery SQL for one backfill phase.
	 *
	 * @param string $phase postmeta|hpos.
	 * @param string $hpos_meta_table HPOS meta table.
	 * @return array{select:string,more:string}
	 */
	public static function backfill_candidate_sql( $phase, $hpos_meta_table ) {
		global $wpdb;
		if ( 'hpos' === $phase && '' !== (string) $hpos_meta_table ) {
			$t = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $hpos_meta_table );
			/* G3: orders that already have an owner are skipped without loading them. */
			$owned = "NOT EXISTS (SELECT 1 FROM {$t} o WHERE o.order_id=v.order_id AND o.meta_key='" . self::META_CONNECTION_ID . "' AND o.meta_value<>'' AND o.meta_value<>'0')";
			return array(
				'select' => "SELECT DISTINCT v.order_id FROM {$t} v INNER JOIN {$t} r ON r.order_id=v.order_id AND r.meta_key=%s WHERE v.meta_key=%s AND v.meta_value=%s AND {$owned} AND v.order_id>%d ORDER BY v.order_id ASC LIMIT %d",
				'more'   => "SELECT MIN(v.order_id) FROM {$t} v WHERE v.meta_key=%s AND v.meta_value=%s AND {$owned} AND v.order_id>%d",
			);
		}
		$owned = "NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} o WHERE o.post_id=v.post_id AND o.meta_key='" . self::META_CONNECTION_ID . "' AND o.meta_value<>'' AND o.meta_value<>'0')";
		return array(
			'select' => "SELECT DISTINCT v.post_id FROM {$wpdb->postmeta} v INNER JOIN {$wpdb->postmeta} r ON r.post_id=v.post_id AND r.meta_key=%s WHERE v.meta_key=%s AND v.meta_value=%s AND {$owned} AND v.post_id>%d ORDER BY v.post_id ASC LIMIT %d",
			'more'   => "SELECT MIN(v.post_id) FROM {$wpdb->postmeta} v WHERE v.meta_key=%s AND v.meta_value=%s AND {$owned} AND v.post_id>%d",
		);
	}

	/**
	 * Build a revenue summary. A positive Connection id scopes every record to the
	 * authenticated owner; zero preserves the historical installation-wide helper
	 * for internal/backward-compatible callers only.
	 *
	 * @param int $connection_id Optional owner scope.
	 * @return array
	 */
	public function get_summary( $connection_id = 0 ) {
		$connection_id = absint( $connection_id );
		$revision = absint( get_option( self::OPTION_REVISION, 0 ) );
		$scope_key = $connection_id > 0 ? 'connection:' . $connection_id : 'all';
		$cache = $this->read_summary_cache();
		$entry = isset( $cache['entries'][ $scope_key ] ) && is_array( $cache['entries'][ $scope_key ] ) ? $cache['entries'][ $scope_key ] : null;
		$fresh = null !== $entry && absint( $cache['revision'] ) === $revision && ( time() - absint( $entry['builtAt'] ?? 0 ) ) < self::SUMMARY_TTL_SECONDS;

		$status = 'complete';
		$progress = null;
		if ( $fresh ) {
			$state = $entry['state'];
		} else {
			/* Bounded: at most BUILD_BUDGET_SECONDS of keyset pages per request; the
			 * build resumes on the next request. Until it completes the last complete
			 * summary is served (stale), or the partial aggregate when there is none. */
			$built = $this->build_summary_bounded( $connection_id, $scope_key, $revision );
			if ( $built['complete'] ) {
				$state = $built['state'];
				if ( absint( $cache['revision'] ) !== $revision ) {
					$cache = array( 'revision' => $revision, 'entries' => array() );
				}
				$cache['entries'][ $scope_key ] = array( 'state' => $state, 'builtAt' => time() );
				update_option( self::OPTION_CACHE, $cache, false );
			} elseif ( null !== $entry ) {
				$state = $entry['state'];
				$status = 'stale-rebuilding';
				$progress = $built['progress'];
			} else {
				$state = $built['state'];
				$status = 'partial-building';
				$progress = $built['progress'];
			}
		}

		$summary = $this->finalize_state( $state );
		$summary['summaryStatus'] = $status;
		if ( null !== $progress ) {
			$summary['buildProgress'] = $progress;
		}
		$summary['generatedAt'] = gmdate( 'c' );
		$summary['pluginVersion'] = defined( 'MOBO_CORE_VERSION' ) ? MOBO_CORE_VERSION : '';
		$summary['scope'] = $connection_id > 0 ? 'connection' : 'installation';
		$summary['connectionId'] = $connection_id;
		return $summary;
	}

	/**
	 * Pure: wc_get_orders() args for one page of ledger-bearing orders.
	 *
	 * Uses the top-level meta_key/meta_value shortcut, which BOTH order stores
	 * honour (HPOS OrdersTableQuery remaps meta_key/meta_value into its meta
	 * query; the CPT store passes them to WP_Query). A nested 'meta_query' is
	 * dropped by the CPT store (WC_Data_Store_WP::get_wp_query_args skips it and
	 * WC >= 9.2 logs _doing_it_wrong), so on posts storage the summary used to
	 * load EVERY shop_order object inside one REST request (envA T12, HPOS off).
	 *
	 * @param int $limit Page size.
	 * @param int $page  1-based page.
	 * @return array
	 */
	public static function summary_query_args( $limit, $page ) {
		return array(
			'type'       => 'shop_order',
			'limit'      => max( 1, absint( $limit ) ),
			'page'       => max( 1, absint( $page ) ),
			'return'     => 'ids',
			'orderby'    => 'ID',
			'order'      => 'ASC',
			'meta_key'   => self::META_LEDGER_VERSION, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded, paged; portable across CPT and HPOS.
			'meta_value' => (string) self::LEDGER_VERSION, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
		);
	}

	/** @return array{revision:int,entries:array} */
	private function read_summary_cache() {
		$cache = get_option( self::OPTION_CACHE, array() );
		if ( ! is_array( $cache ) || ! isset( $cache['entries'] ) || ! is_array( $cache['entries'] ) ) {
			return array( 'revision' => -1, 'entries' => array() );
		}
		$cache['revision'] = isset( $cache['revision'] ) ? (int) $cache['revision'] : -1;
		return $cache;
	}

	/** @return array Empty internal (unfinalized) summary state. */
	private function empty_state() {
		return array(
			'cutoff'      => time() - ( 30 * DAY_IN_SECONDS ),
			'recordCount' => 0,
			'allTime'     => array(),
			'last30'      => array(),
			'recent'      => array(),
			'legacyCount' => 0,
			'legacy'      => array(),
			'excludedCount' => 0,
		);
	}

	/**
	 * Add one ledger record to an internal summary state. A record without
	 * costConverted (10.33.x, and 10.34 builds that converted but did not flag it)
	 * goes to the legacy section only when its Source unit differs from the order
	 * currency, i.e. when an unconverted cost would actually be wrong. Same unit
	 * (IRT -> IRT, most stores) or an unknown unit counts normally.
	 *
	 * @param array $state State (by reference).
	 * @param array $record Ledger record.
	 * @return void
	 */
	private function add_record_to_state( &$state, $record ) {
		if ( empty( $record['costConverted'] ) && $this->legacy_cost_unit_differs( $record ) ) {
			$state['legacyCount']++;
			$this->aggregate_record( $state['legacy'], $record );
			return;
		}
		$state['recordCount']++;
		$this->aggregate_record( $state['allTime'], $record );
		if ( absint( $record['orderCompletedAtUnix'] ?? 0 ) >= absint( $state['cutoff'] ) ) {
			$this->aggregate_record( $state['last30'], $record );
		}
		$state['recent'][] = $this->public_recent_record( $record ) + array( 'calculatedAtUnix' => absint( $record['calculatedAtUnix'] ?? 0 ) );
		usort(
			$state['recent'],
			static function ( $a, $b ) {
				$a_ts = absint( $a['calculatedAtUnix'] ?? 0 );
				$b_ts = absint( $b['calculatedAtUnix'] ?? 0 );
				if ( $a_ts === $b_ts ) {
					return absint( $b['orderId'] ?? 0 ) <=> absint( $a['orderId'] ?? 0 );
				}
				return $b_ts <=> $a_ts;
			}
		);
		$state['recent'] = array_slice( $state['recent'], 0, self::RECENT_KEEP );
	}

	/** @var array Request-local Connection id => Source money unit. */
	private $source_unit_cache = array();

	/**
	 * A flagless (pre-costConverted) record holds a possibly unconverted cost: it
	 * is wrong only when the Source unit of its Connection needs a conversion to the
	 * order currency (e.g. Source IRR, order IRT).
	 *
	 * Review2 6: when the Connection's unit is unknown (e.g. not provisioned any
	 * more), the record's own costSourceUnit decides: a different unit (or MIXED)
	 * is legacy; no stored unit (10.33.x records) keeps the record as it is -
	 * counted normally, never guessed as converted or unconverted.
	 *
	 * @param array $record Ledger record.
	 * @return bool
	 */
	private function legacy_cost_unit_differs( $record ) {
		$connection_id = absint( $record['connectionId'] ?? 0 );
		if ( ! array_key_exists( $connection_id, $this->source_unit_cache ) ) {
			$this->source_unit_cache[ $connection_id ] = (string) $this->source_unit_for_connection( $connection_id );
		}
		$unit = $this->source_unit_cache[ $connection_id ];
		if ( '' === trim( $unit ) ) {
			$unit = strtoupper( trim( (string) ( $record['costSourceUnit'] ?? '' ) ) );
			if ( '' === $unit ) {
				return false;
			}
			if ( 'MIXED' === $unit ) {
				return true;
			}
		}
		$one = self::convert_cost_to_order_currency( 1.0, $unit, (string) ( $record['currency'] ?? '' ) );
		return null === $one || abs( (float) $one - 1.0 ) > 0.000001;
	}

	/** @return array Public summary of an internal state. */
	private function finalize_state( $state ) {
		$recent = array();
		foreach ( is_array( $state['recent'] ?? null ) ? $state['recent'] : array() as $row ) {
			unset( $row['calculatedAtUnix'] );
			$recent[] = $row;
		}
		return array(
			'ledgerVersion'     => self::LEDGER_VERSION,
			'recordCount'       => absint( $state['recordCount'] ?? 0 ),
			'allTime'           => $this->finalize_aggregate( is_array( $state['allTime'] ?? null ) ? $state['allTime'] : array() ),
			'last30Days'        => $this->finalize_aggregate( is_array( $state['last30'] ?? null ) ? $state['last30'] : array() ),
			'recent'            => $recent,
			/* 10.33.x records: moboCost is an unconverted Source-unit amount (unit unknown
			 * at write time), so it is reported apart from the converted totals. */
			'legacyUnconverted' => array(
				'recordCount' => absint( $state['legacyCount'] ?? 0 ),
				'totals'      => $this->finalize_aggregate( is_array( $state['legacy'] ?? null ) ? $state['legacy'] : array() ),
				'note'        => 'Recorded before cost conversion while the Source money unit differs from the order currency: moboCost is in the Source unit and grossProfit is wrong. Not included in allTime/last30Days.',
			),
			/* Records kept (immutable) but not counted: the order is now refunded or cancelled. */
			'excludedAfterCompletion' => array(
				'recordCount' => absint( $state['excludedCount'] ?? 0 ),
				'statuses'    => self::excluded_statuses(),
			),
		);
	}

	/**
	 * One bounded slice of a summary build: keyset pages of ledger meta rows read
	 * directly with SQL (no WC_Order is loaded), resumed from OPTION_BUILD.
	 *
	 * @param int    $connection_id Scope (0 = installation).
	 * @param string $scope_key Scope key.
	 * @param int    $revision Ledger revision.
	 * @return array{complete:bool,state:array,progress:array}
	 */
	private function build_summary_bounded( $connection_id, $scope_key, $revision ) {
		$builds = get_option( self::OPTION_BUILD, array() );
		$builds = is_array( $builds ) ? $builds : array();
		$build = isset( $builds[ $scope_key ] ) && is_array( $builds[ $scope_key ] ) ? $builds[ $scope_key ] : null;
		if ( null === $build || absint( $build['revision'] ?? -1 ) !== absint( $revision ) || ! isset( $build['state'] ) || ! is_array( $build['state'] ) ) {
			$build = array( 'revision' => absint( $revision ), 'cursor' => 0, 'state' => $this->empty_state(), 'startedAt' => time() );
		}
		$deadline = microtime( true ) + self::BUILD_BUDGET_SECONDS;
		$complete = false;
		do {
			$rows = $this->read_ledger_page( absint( $build['cursor'] ), self::BUILD_PAGE_SIZE );
			if ( null === $rows ) {
				break; /* read failure: keep the cursor, retry next request */
			}
			foreach ( $rows as $row ) {
				$order_id = absint( $row['order_id'] ?? 0 );
				if ( $order_id <= absint( $build['cursor'] ) ) {
					continue;
				}
				$build['cursor'] = $order_id;
				$record = function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $row['record'] ?? '' ) : @unserialize( (string) ( $row['record'] ?? '' ) ); // phpcs:ignore
				/* A record copied onto another order (duplication plugin) is not this
				 * order's and is not counted: the original order already counts it. */
				if ( ! is_array( $record ) || empty( $record ) || absint( $record['orderId'] ?? 0 ) !== $order_id ) {
					continue;
				}
				if ( $connection_id > 0 ) {
					$owner = $this->record_owner_from_row( $record, $row );
					if ( $owner !== $connection_id ) {
						continue;
					}
					if ( absint( $record['connectionId'] ?? 0 ) <= 0 ) {
						$record['connectionId'] = $owner;
					}
				}
				if ( self::status_excluded( (string) ( $row['order_status'] ?? '' ) ) ) {
					$build['state']['excludedCount'] = absint( $build['state']['excludedCount'] ?? 0 ) + 1;
					continue;
				}
				$this->add_record_to_state( $build['state'], $record );
			}
			if ( count( $rows ) < self::BUILD_PAGE_SIZE ) {
				$complete = true;
				break;
			}
		} while ( microtime( true ) < $deadline );

		if ( $complete ) {
			unset( $builds[ $scope_key ] );
		} else {
			$builds[ $scope_key ] = $build;
		}
		update_option( self::OPTION_BUILD, $builds, false );
		return array(
			'complete' => $complete,
			'state'    => $build['state'],
			'progress' => array( 'lastOrderId' => absint( $build['cursor'] ), 'startedAt' => gmdate( 'c', absint( $build['startedAt'] ?? time() ) ) ),
		);
	}

	/**
	 * Keyset page of ledger rows (order id, serialized record, order owner meta) from
	 * the authoritative order store. Trashed orders and other order types excluded.
	 *
	 * @param int  $after_id Exclusive order id cursor (with $descending: rows BELOW it; 0 = from the newest).
	 * @param int  $limit Page size.
	 * @param bool $descending Newest first (admin ledger list) instead of the summary's oldest first.
	 * @return array|null Rows, or null on a read failure.
	 */
	private function read_ledger_page( $after_id, $limit, $descending = false ) {
		global $wpdb;
		$hpos = self::hpos_meta_table();
		$wpdb->last_error = '';
		$cmp    = $descending ? '<' : '>';
		$dir    = $descending ? 'DESC' : 'ASC';
		$cursor = absint( $after_id );
		if ( $descending && $cursor <= 0 ) {
			$cursor = PHP_INT_MAX;
		}
		if ( '' !== $hpos ) {
			$meta   = preg_replace( '/[^A-Za-z0-9_]/', '', $hpos );
			$store  = '\\Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore';
			$orders = class_exists( $store ) && method_exists( $store, 'get_orders_table_name' ) ? (string) call_user_func( array( $store, 'get_orders_table_name' ) ) : $wpdb->prefix . 'wc_orders';
			$orders = preg_replace( '/[^A-Za-z0-9_]/', '', $orders );
			$sql = "SELECT r.order_id AS order_id, r.meta_value AS record, p.status AS order_status,
					(SELECT MAX(o.meta_value) FROM {$meta} o WHERE o.order_id = r.order_id AND o.meta_key = %s) AS owner
				FROM {$meta} r
				INNER JOIN {$meta} v ON v.order_id = r.order_id AND v.meta_key = %s AND v.meta_value = %s
				INNER JOIN {$orders} p ON p.id = r.order_id AND p.type = 'shop_order' AND p.status <> 'trash'
				WHERE r.meta_key = %s AND r.order_id {$cmp} %d
				ORDER BY r.order_id {$dir}
				LIMIT %d";
		} else {
			$sql = "SELECT r.post_id AS order_id, r.meta_value AS record, p.post_status AS order_status,
					(SELECT MAX(o.meta_value) FROM {$wpdb->postmeta} o WHERE o.post_id = r.post_id AND o.meta_key = %s) AS owner
				FROM {$wpdb->postmeta} r
				INNER JOIN {$wpdb->postmeta} v ON v.post_id = r.post_id AND v.meta_key = %s AND v.meta_value = %s
				INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id AND p.post_type = 'shop_order' AND p.post_status <> 'trash'
				WHERE r.meta_key = %s AND r.post_id {$cmp} %d
				ORDER BY r.post_id {$dir}
				LIMIT %d";
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, self::META_CONNECTION_ID, self::META_LEDGER_VERSION, (string) self::LEDGER_VERSION, self::META_LEDGER_RECORD, $cursor, max( 1, absint( $limit ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names are internal and sanitized; direction/operator are fixed literals.
			ARRAY_A
		);
		if ( '' !== trim( (string) $wpdb->last_error ) || ! is_array( $rows ) ) {
			return null;
		}
		return $rows;
	}

	/** Wall-clock budget of one admin ledger list page. */
	const LIST_BUDGET_SECONDS = 2.0;

	/**
	 * Newest-first page of ledger records for the admin "دفتر سود" tab. Read-only:
	 * reads the same immutable ledger rows as the summary (no order object unless a
	 * pre-ownership record needs its owner resolved) and writes nothing.
	 *
	 * @param int $connection_id Scope (0 = installation).
	 * @param int $before_id Only orders with a lower id (0 = from the newest).
	 * @param int $limit Records per page (1..100).
	 * @return array{records:array,nextBefore:int,error:bool}
	 */
	public function list_records( $connection_id = 0, $before_id = 0, $limit = 25 ) {
		$connection_id = absint( $connection_id );
		$limit         = max( 1, min( 100, absint( $limit ) ) );
		$cursor        = absint( $before_id );
		$records       = array();
		$more          = true;
		$deadline      = microtime( true ) + self::LIST_BUDGET_SECONDS;
		$page_size     = max( $limit, 50 );
		do {
			$rows = $this->read_ledger_page( $cursor, $page_size, true );
			if ( null === $rows ) {
				return array( 'records' => $records, 'nextBefore' => 0, 'error' => true );
			}
			foreach ( $rows as $row ) {
				$order_id = absint( $row['order_id'] ?? 0 );
				if ( $order_id <= 0 || ( $cursor > 0 && $order_id >= $cursor ) ) {
					continue;
				}
				$cursor = $order_id;
				$record = function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $row['record'] ?? '' ) : @unserialize( (string) ( $row['record'] ?? '' ) ); // phpcs:ignore
				if ( ! is_array( $record ) || empty( $record ) || absint( $record['orderId'] ?? 0 ) !== $order_id ) {
					continue; /* not this order's record (e.g. copied by a duplication plugin) */
				}
				if ( $connection_id > 0 ) {
					$owner = $this->record_owner_from_row( $record, $row );
					if ( $owner !== $connection_id ) {
						continue;
					}
					if ( absint( $record['connectionId'] ?? 0 ) <= 0 ) {
						$record['connectionId'] = $owner;
					}
				}
				$public                      = $this->public_recent_record( $record );
				$public['customerTax']       = (float) ( $record['customerTax'] ?? 0 );
				$public['orderStatus']       = sanitize_key( preg_replace( '/^wc-/', '', (string) ( $row['order_status'] ?? '' ) ) );
				$public['legacyUnconverted'] = empty( $record['costConverted'] ) && $this->legacy_cost_unit_differs( $record );
				$records[]                   = $public;
				if ( count( $records ) >= $limit ) {
					break 2;
				}
			}
			if ( count( $rows ) < $page_size ) {
				$more = false;
				break;
			}
		} while ( microtime( true ) < $deadline );

		/* Page full or time budget used: older rows may remain, and the next page
		 * continues below the last row read (nothing skipped or repeated). */
		return array(
			'records'    => $records,
			'nextBefore' => $more && $cursor > 0 ? $cursor : 0,
			'error'      => false,
		);
	}

	/**
	 * Owner of a ledger row without loading the order when the record or the order
	 * owner meta proves it (pre-UX28 records without either fall back to the order).
	 *
	 * @param array $record Record.
	 * @param array $row Ledger row.
	 * @return int
	 */
	private function record_owner_from_row( $record, $row ) {
		$owner = absint( $record['connectionId'] ?? 0 );
		if ( $owner > 0 ) {
			return $owner;
		}
		$owner = absint( $row['owner'] ?? 0 );
		if ( $owner > 0 ) {
			return $owner;
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $row['order_id'] ?? 0 ) ) : null;
		return $order instanceof WC_Order ? $this->resolve_record_connection_id( $record, $order ) : 0;
	}

	/**
	 * Incremental summary maintenance for a NEW record: add it to every cached
	 * complete summary of its scopes, and to builds in progress that already passed
	 * this order id (later orders are read by the build itself).
	 *
	 * @param array $record New ledger record.
	 * @return void
	 */
	private function apply_record_to_summary_cache( $record ) {
		if ( ! is_array( $record ) || empty( $record ) ) {
			return;
		}
		$revision = absint( get_option( self::OPTION_REVISION, 0 ) );
		$scopes = array( 'all' => true );
		$owner = absint( $record['connectionId'] ?? 0 );
		if ( $owner > 0 ) {
			$scopes[ 'connection:' . $owner ] = true;
		}
		$cache = $this->read_summary_cache();
		if ( absint( $cache['revision'] ) === $revision && ! empty( $cache['entries'] ) ) {
			foreach ( $cache['entries'] as $scope => $entry ) {
				if ( isset( $scopes[ $scope ] ) && is_array( $entry ) && isset( $entry['state'] ) && is_array( $entry['state'] ) ) {
					$this->add_record_to_state( $cache['entries'][ $scope ]['state'], $record );
				}
			}
			update_option( self::OPTION_CACHE, $cache, false );
		}
		$builds = get_option( self::OPTION_BUILD, array() );
		if ( is_array( $builds ) && ! empty( $builds ) ) {
			$order_id = absint( $record['orderId'] ?? 0 );
			foreach ( $builds as $scope => $build ) {
				if ( isset( $scopes[ $scope ] ) && is_array( $build ) && absint( $build['revision'] ?? -1 ) === $revision
					&& $order_id > 0 && $order_id <= absint( $build['cursor'] ?? 0 ) && isset( $build['state'] ) && is_array( $build['state'] ) ) {
					$this->add_record_to_state( $builds[ $scope ]['state'], $record );
				}
			}
			update_option( self::OPTION_BUILD, $builds, false );
		}
	}

	private function aggregate_record( &$buckets, $record ) {
		$currency = isset( $record['currency'] ) && '' !== trim( (string) $record['currency'] )
			? strtoupper( sanitize_text_field( (string) $record['currency'] ) )
			: '-';

		if ( ! isset( $buckets[ $currency ] ) ) {
			$buckets[ $currency ] = array(
				'currency'      => $currency,
				'orderCount'    => 0,
				'itemCount'     => 0,
				'quantity'      => 0.0,
				'customerSales' => 0.0,
				'customerTax'   => 0.0,
				'moboCost'      => 0.0,
				'grossProfit'   => 0.0,
			);
		}

		$buckets[ $currency ]['orderCount']++;
		$buckets[ $currency ]['itemCount'] += absint( isset( $record['itemCount'] ) ? $record['itemCount'] : 0 );
		$buckets[ $currency ]['quantity'] += (float) ( isset( $record['quantity'] ) ? $record['quantity'] : 0 );
		$buckets[ $currency ]['customerSales'] += (float) ( isset( $record['customerSales'] ) ? $record['customerSales'] : 0 );
		$buckets[ $currency ]['customerTax'] += (float) ( isset( $record['customerTax'] ) ? $record['customerTax'] : 0 );
		$buckets[ $currency ]['moboCost'] += (float) ( isset( $record['moboCost'] ) ? $record['moboCost'] : 0 );
		$buckets[ $currency ]['grossProfit'] += (float) ( isset( $record['grossProfit'] ) ? $record['grossProfit'] : 0 );
	}

	private function finalize_aggregate( $buckets ) {
		$rows = array();
		foreach ( $buckets as $row ) {
			$sales = (float) $row['customerSales'];
			$profit = (float) $row['grossProfit'];
			$row['quantity'] = $this->round_number( $row['quantity'] );
			$row['customerSales'] = $this->round_number( $sales );
			$row['customerTax'] = $this->round_number( $row['customerTax'] );
			$row['moboCost'] = $this->round_number( $row['moboCost'] );
			$row['grossProfit'] = $this->round_number( $profit );
			$row['grossMarginPercent'] = $this->round_number( $sales > 0 ? ( $profit / $sales ) * 100 : 0 );
			$rows[] = $row;
		}

		usort(
			$rows,
			function ( $a, $b ) {
				return strcmp( (string) $a['currency'], (string) $b['currency'] );
			}
		);

		return array_values( $rows );
	}

	private function public_recent_record( $record ) {
		return array(
			'orderId'            => absint( isset( $record['orderId'] ) ? $record['orderId'] : 0 ),
			'moboOrderId'        => absint( isset( $record['moboOrderId'] ) ? $record['moboOrderId'] : 0 ),
			'connectionId'       => absint( isset( $record['connectionId'] ) ? $record['connectionId'] : 0 ),
			'currency'           => isset( $record['currency'] ) ? (string) $record['currency'] : '-',
			'itemCount'          => absint( isset( $record['itemCount'] ) ? $record['itemCount'] : 0 ),
			'quantity'           => (float) ( isset( $record['quantity'] ) ? $record['quantity'] : 0 ),
			'customerSales'      => (float) ( isset( $record['customerSales'] ) ? $record['customerSales'] : 0 ),
			'moboCost'           => (float) ( isset( $record['moboCost'] ) ? $record['moboCost'] : 0 ),
			'grossProfit'        => (float) ( isset( $record['grossProfit'] ) ? $record['grossProfit'] : 0 ),
			'grossMarginPercent' => (float) ( isset( $record['grossMarginPercent'] ) ? $record['grossMarginPercent'] : 0 ),
			'orderCompletedAt'   => isset( $record['orderCompletedAt'] ) ? (string) $record['orderCompletedAt'] : '',
			'calculatedAt'       => isset( $record['calculatedAt'] ) ? (string) $record['calculatedAt'] : '',
		);
	}

	private function persist_item_cost_snapshot( $item, $cost, $connection_id = 0 ) {
		$item->update_meta_data( self::ITEM_META_SOURCE_UNIT_COST, wc_format_decimal( $cost, 6 ) );
		$item->update_meta_data( self::ITEM_META_SOURCE_SNAPSHOT_AT, time() );
		/* C4: the snapshot is in the SOURCE unit; remember which one. */
		$unit = $this->source_unit_for_connection( $connection_id );
		if ( '' !== $unit ) {
			$item->update_meta_data( self::ITEM_META_SOURCE_UNIT, $unit );
		}
	}

	/** Source monetary unit of a Connection ('' when unknown). */
	private function source_unit_for_connection( $connection_id ) {
		if ( ! class_exists( 'Mobo_Core_Money_Policy' ) ) {
			return '';
		}
		$contract = Mobo_Core_Money_Policy::get_source_contract( absint( $connection_id ) );
		return is_array( $contract ) ? (string) $contract['unit'] : '';
	}

	/**
	 * C4: convert a Source-unit cost into the order currency before subtracting
	 * it from the sale. Example: Source IRR, order IRT, cost 10,000,000 IRR ->
	 * 1,000,000 IRT (not 10,000,000 IRT, which produced a -733% margin).
	 *
	 * @param float  $cost           Unit cost in the Source unit.
	 * @param string $source_unit    Source unit ('' = unknown: unchanged).
	 * @param string $order_currency WooCommerce order currency.
	 * @return float|null Null when the pair cannot be converted.
	 */
	public static function convert_cost_to_order_currency( $cost, $source_unit, $order_currency ) {
		$cost = max( 0, (float) $cost );
		$normalize = static function ( $unit ) {
			if ( class_exists( 'Mobo_Core_Money_Policy' ) ) {
				return Mobo_Core_Money_Policy::normalize_unit( $unit );
			}
			$unit = strtoupper( trim( (string) $unit ) );
			return in_array( $unit, array( 'TOMAN', 'TOMANS' ), true ) ? 'IRT' : $unit;
		};
		$from = $normalize( $source_unit );
		$to = $normalize( $order_currency );
		if ( '' === $from || '' === $to || $from === $to ) {
			return $cost;
		}
		if ( ! class_exists( 'Mobo_Core_Money_Converter' ) ) {
			return null;
		}
		$pair = Mobo_Core_Money_Converter::pair_definition( $from, $to );
		if ( empty( $pair['supported'] ) || null === $pair['exponent'] ) {
			return null;
		}
		return round( $cost * pow( 10, (int) $pair['exponent'] ), 6 );
	}

	private function get_item_cost_snapshot( $item ) {
		$value = $item->get_meta( self::ITEM_META_SOURCE_UNIT_COST, true );
		if ( '' === (string) $value || ! is_numeric( $value ) ) {
			return null;
		}
		return max( 0, (float) $value );
	}

	private function get_source_unit_cost( $product_id, $variation_id, $product = null ) {
		$ids = array_values( array_unique( array_filter( array( absint( $variation_id ), absint( $product_id ) ) ) ) );

		if ( $product instanceof WC_Product ) {
			$ids[] = absint( $product->get_id() );
			if ( $product->is_type( 'variation' ) ) {
				$ids[] = absint( $product->get_parent_id() );
			}
			$ids = array_values( array_unique( array_filter( $ids ) ) );
		}

		foreach ( $ids as $id ) {
			$value = get_post_meta( $id, 'mobo_api_price', true );
			if ( '' !== (string) $value && is_numeric( $value ) ) {
				return max( 0, (float) $value );
			}
		}

		return null;
	}

	/**
	 * Resolve immutable/current line ownership without inheriting the ambient
	 * Connection. Captured order-item metadata wins; live Product ownership is a
	 * checkout-time compatibility fallback only and is never used for ledger scope.
	 *
	 * @return array{known:bool,isMobo:bool,connectionId:int}
	 */
	private function get_line_item_identity( $item, $product = null, $allow_live_fallback = false ) {
		$out = array( 'known' => false, 'isMobo' => false, 'connectionId' => 0 );
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return $out;
		}

		if ( 'yes' === (string) $item->get_meta( '_mobo_identity_captured', true ) ) {
			$out['known'] = true;
			$out['isMobo'] = 'yes' === (string) $item->get_meta( '_mobo_identity_is_mobo', true );
			$out['connectionId'] = absint( $item->get_meta( '_mobo_identity_connection_id', true ) );
			return $out;
		}

		if ( ! $allow_live_fallback || ! $product instanceof WC_Product ) {
			return $out;
		}

		$product_id = absint( $item->get_product_id() );
		$variation_id = absint( $item->get_variation_id() );
		$connection_id = $this->resolve_product_owner_connection_id( $product_id, $variation_id );
		$out['known'] = class_exists( 'Mobo_Core_Storage_Schema' ) && Mobo_Core_Storage_Schema::is_ready();
		$out['isMobo'] = $connection_id > 0;
		$out['connectionId'] = $connection_id;
		return $out;
	}

	/** Resolve installation-global Product/Variation ownership. @return int */
	private function resolve_product_owner_connection_id( $product_id, $variation_id = 0 ) {
		$product_id = absint( $product_id );
		$variation_id = absint( $variation_id );
		if ( ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready() ) {
			return 0;
		}

		$product_owner = 0;
		$variation_owner = 0;
		if ( $product_id > 0 && class_exists( 'Mobo_Core_Product_State_Repository' ) ) {
			$row = ( new Mobo_Core_Product_State_Repository() )->get_owner_by_woo_product_id( $product_id );
			$product_owner = is_array( $row ) ? absint( $row['connection_id'] ?? 0 ) : 0;
		}
		if ( $variation_id > 0 && class_exists( 'Mobo_Core_Variant_State_Repository' ) ) {
			$row = ( new Mobo_Core_Variant_State_Repository() )->get_owner_by_woo_variation_id( $variation_id );
			$variation_owner = is_array( $row ) ? absint( $row['connection_id'] ?? 0 ) : 0;
		}

		if ( $product_owner > 0 && $variation_owner > 0 && $product_owner !== $variation_owner ) {
			return 0;
		}
		return $variation_owner > 0 ? $variation_owner : $product_owner;
	}

	/**
	 * Revenue is valid only for the same all-Mobo/single-Connection ownership
	 * invariant required by automatic submission. Ledger creation never guesses
	 * ownership from the current catalogue when immutable line snapshots are absent.
	 *
	 * @return array|WP_Error
	 */
	private function resolve_order_connection_scope( $order, $allow_live_fallback = false ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_revenue_invalid_order_scope', 'Revenue ownership requires a valid WooCommerce order.' );
		}

		$connection_id = 0;
		$mobo_items = 0;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$identity = $this->get_line_item_identity( $item, $item->get_product(), $allow_live_fallback );
			if ( empty( $identity['known'] ) ) {
				return new WP_Error( 'mobo_core_revenue_identity_unavailable', 'Immutable Mobo line-item ownership is unavailable.' );
			}
			if ( empty( $identity['isMobo'] ) ) {
				return new WP_Error( 'mobo_core_revenue_mixed_order_rejected', 'Mixed/non-Mobo orders are not eligible for the Mobo revenue ledger.' );
			}
			$item_connection_id = absint( $identity['connectionId'] ?? 0 );
			if ( $item_connection_id <= 0 ) {
				return new WP_Error( 'mobo_core_revenue_connection_unknown', 'Mobo line-item Connection ownership is unavailable.' );
			}
			if ( $connection_id > 0 && $connection_id !== $item_connection_id ) {
				return new WP_Error( 'mobo_core_revenue_multi_connection_rejected', 'Multi-Connection orders are not eligible for the Mobo revenue ledger.' );
			}
			$connection_id = $item_connection_id;
			$mobo_items++;
		}

		if ( $mobo_items <= 0 || $connection_id <= 0 ) {
			return new WP_Error( 'mobo_core_revenue_no_mobo_items', 'Completed order contains no immutable Mobo line item.' );
		}

		return array( 'connectionId' => $connection_id, 'moboItems' => $mobo_items );
	}

	/** Resolve one immutable ledger record owner without cross-Connection guessing. @return int */
	private function resolve_record_connection_id( $record, $order ) {
		$connection_id = absint( is_array( $record ) ? ( $record['connectionId'] ?? 0 ) : 0 );
		if ( $connection_id > 0 ) {
			return $connection_id;
		}
		if ( $order instanceof WC_Order ) {
			$connection_id = absint( $order->get_meta( self::META_CONNECTION_ID, true ) );
			if ( $connection_id > 0 ) {
				return $connection_id;
			}
			$scope = $this->resolve_order_connection_scope( $order, false );
			if ( ! is_wp_error( $scope ) ) {
				return absint( $scope['connectionId'] ?? 0 );
			}
		}
		return 0;
	}

	private function invalidate_summary_cache() {
		update_option( self::OPTION_REVISION, absint( get_option( self::OPTION_REVISION, 0 ) ) + 1, false );
		delete_option( self::OPTION_CACHE );
		delete_option( self::OPTION_BUILD );
	}

	private function round_number( $value ) {
		return round( (float) $value, 6 );
	}
}
