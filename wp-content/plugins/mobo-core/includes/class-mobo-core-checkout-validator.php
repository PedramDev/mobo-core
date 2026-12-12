<?php
/**
 * Checkout / pre-purchase validation.
 *
 * HPOS-safe: this class validates WooCommerce cart items only. It does not
 * writes WooCommerce order meta only via WC_Order CRUD APIs.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mobo_Core_Checkout_Validator {

	const ORDER_RECOVERY_OPTION_PREFIX = 'mobo_core_mobo_order_recovery_'; // legacy migration source only
	const ORDER_QUEUE_TYPE            = 'order_submission';
	const ORDER_RECOVERY_QUEUE_TYPE   = 'order_recovery';

	/* Immutable order-line identity snapshot. Order submission must not depend on
	 * the live WooCommerce catalogue after checkout has created the order. */
	const ITEM_META_IDENTITY_CAPTURED = '_mobo_identity_captured';
	const ITEM_META_IS_MOBO           = '_mobo_identity_is_mobo';
	const ITEM_META_PRODUCT_GUID      = '_mobo_identity_product_guid';
	const ITEM_META_VARIANT_GUID      = '_mobo_identity_variant_guid';
	const ITEM_META_PORTAL_PRODUCT_ID = '_mobo_identity_portal_product_id';
	const ITEM_META_PORTAL_VARIANT_ID = '_mobo_identity_portal_variant_id';
	const ITEM_META_SKU               = '_mobo_identity_sku';
	const ITEM_META_CAPTURED_AT       = '_mobo_identity_captured_at';
	const ITEM_META_CONNECTION_ID     = '_mobo_identity_connection_id';
	/** M4: item was a Mobo product held in migration quarantine when ordered. */
	const ITEM_META_QUARANTINED       = '_mobo_identity_quarantined';
	/**
	 * fix-checkout-1122: item carried Mobo identity meta but its Custom Storage
	 * ownership row was not available yet (storage not ready / not backfilled).
	 * Never treated as "not Mobo": the order is deferred/held and re-resolved.
	 */
	const ITEM_META_OWNER_PENDING     = '_mobo_identity_owner_pending';
	/** Submission failure code: a Mobo line has no complete Source identity yet. */
	const IDENTITY_INCOMPLETE_CODE    = 'mobo_identity_incomplete';
	/** Held orders re-checked automatically (recovery sweep), per run. */
	const RECOVERY_SWEEP_LIMIT        = 10;
	/** Seconds between recovery sweeps per Connection. */
	const RECOVERY_SWEEP_INTERVAL     = 300;
	/** Only orders created within this window are re-checked automatically. */
	const RECOVERY_SWEEP_MAX_AGE_DAYS = 14;
	/** Per-Connection setting: never buy automatically an order older than this (hours). */
	const OPTION_MAX_AUTO_AGE_HOURS   = 'mobo_core_order_auto_submit_max_age_hours';
	const DEFAULT_MAX_AUTO_AGE_HOURS  = 48;
	/** One-time hold at upgrade: legacy "queued" orders older than this (seconds). */
	const LEGACY_QUEUED_HOLD_AGE      = 86400;
	/** G1: order-queue rows written by this release carry gen=2; rows without it were written by 10.33.67. */
	const ORDER_QUEUE_ROW_GEN         = 2;
	/** G11: bounded deferrals of a shared-Source-cart race (extra/missing rows) before cart_compare_failed. */
	const SHARED_CART_RACE_MAX_DEFERS = 4;
	/** G13: PHP time limit requested at purchase start, minimum time left before Checkout, Checkout timeout floor. */
	const PURCHASE_TIME_LIMIT_SECONDS = 120;
	const PRE_CHECKOUT_MIN_SECONDS    = 20;
	const CHECKOUT_TIMEOUT_FLOOR      = 15;
	/** #100: wall-clock cap of one irreversible call (FPM request_terminate_timeout / proxy limits count network wait). */
	const IRREVERSIBLE_WALL_CAP_SECONDS = 25;
	/** #100: an attempt of this release is stale after this long (the per-order lease still protects a live one). */
	const STALE_ATTEMPT_SECONDS       = 180;
	/** M3: automatic retries of an explicitly rejected Checkout, whatever reasons came in between. */
	const CHECKOUT_REJECT_MAX_RETRIES = 3;
	const STALE_HOLD_DONE_OPTION      = 'mobo_core_legacy_stale_queue_hold_v1';
	const STALE_INDEX_OPTION          = 'mobo_core_stale_held_orders';
	/** Orders held because their WooCommerce shipping method has no Source mapping (order id => method key). */
	const SHIPPING_HOLD_INDEX_OPTION  = 'mobo_core_shipping_mapping_held_orders';
	const SHIPPING_HOLD_STATUS        = 'held_shipping_mapping';
	/** Round 3 item 3: orders whose shipping mapping appeared; they wait for Send/Dismiss (order id => method). */
	const SHIPPING_READY_INDEX_OPTION = 'mobo_core_shipping_mapping_ready_orders';
	/** Round 4 item 1: a front-end completion counts as the gateway's only this soon after payment. */
	const GATEWAY_COMPLETION_WINDOW   = 1800;
	/** Round 5: terminal review state of an order completed while its Mobo purchase was not finished. */
	const COMPLETED_REVIEW_STATUS     = 'held_completed_review';
	/** Owner 2026-12-12: pay-later (cash on delivery) order waiting for the shop's approval. */
	const UNPAID_REVIEW_STATUS        = 'held_unpaid_review';
	/** Coverage audit 5: paid order whose address the central resolver has not decided yet (sell and hold). */
	const ADDRESS_HOLD_STATUS         = 'held_address_pending';
	const ADDRESS_HOLD_INDEX_OPTION   = 'mobo_core_address_pending_held_orders';
	/** Round 3 item 1: backoff once the shared-cart race budget is spent (no failure, no e-mail). */
	const CART_RACE_LONG_DELAY_SECONDS = 1800;
	/** Round 3 item 5: report after this many consecutive purchase-time-budget deferrals. */
	const BUDGET_STARVED_REPORT_AFTER = 3;
	/** B2-5: purchase ledger kept OUTSIDE the database (restore detector). */
	const LEDGER_FILE                 = 'submission-ledger.json';
	const LEDGER_SEQ_OPTION           = 'mobo_core_submission_ledger_seq';
	const RESTORE_HOLD_OPTION         = 'mobo_core_restore_detected_hold';
	/** Problem-registry codes of order dead ends (resolved together when the order moves on). */
	const ORDER_PROBLEM_CODES = array( 'order_uncertain_unpaid', 'order_failed', 'order_price_review_held', 'order_blocked_clone', 'order_held_stale', 'order_blocked_scope', 'order_aborted_returned', 'variant_attribute_mismatch', 'location_resolution_pending', 'location_numeric_city_unknown', 'order_cart_race_persistent', 'order_completed_manually', 'order_dropped_not_processing', 'order_purchase_budget_starved', 'order_completed_review', 'order_paid_remote_mismatch', 'order_purchase_meta_unproven' );
	const LEDGER_MAX_ORDERS           = 1000;

	/**
	 * Internal immutable line-item identity keys. These values are required for
	 * fail-closed order ownership after checkout, but are never customer-facing
	 * order attributes and must stay hidden from formatted WooCommerce item meta.
	 *
	 * @return string[]
	 */
	public static function get_internal_order_item_meta_keys() {
		return array(
			self::ITEM_META_IDENTITY_CAPTURED,
			self::ITEM_META_IS_MOBO,
			self::ITEM_META_PRODUCT_GUID,
			self::ITEM_META_VARIANT_GUID,
			self::ITEM_META_PORTAL_PRODUCT_ID,
			self::ITEM_META_PORTAL_VARIANT_ID,
			self::ITEM_META_SKU,
			self::ITEM_META_CAPTURED_AT,
			self::ITEM_META_CONNECTION_ID,
		);
	}

	/**
	 * Debug request id, shared by all events generated during the same PHP request.
	 *
	 * @var string|null
	 */
	private $debug_request_id = null;

	/** @var Mobo_Core_Provider_Interface|null Request-local provider resolved from the active Connection Source. */
	private $provider = null;

	/** @var string Source key used to populate the request-local provider cache. */
	private $provider_source_key = '';

	/** @var string Active shared Mobo cart runtime-lock token. */
	private $active_mobo_cart_lock_token = '';

	/** @var int Active shared Mobo cart lock TTL. */
	private $active_mobo_cart_lock_ttl = 60;

	/** 10.34.87: mixed-order Source shipping id fixed on the order when its purchase starts. */
	const ORDER_META_MIXED_SHIPPING_ID = '_mobo_order_mixed_shipping_id';

	/** @var int 10.34.87: order id an administrator is retrying; its old mixed hold is lifted. */
	private $admin_mixed_release_order_id = 0;

	/**
	 * True only after the current shared-cart lease has proven the remote cart
	 * empty. Every add-to-cart mutation is fail-closed unless this rebuild gate
	 * was opened by clear_shared_mobo_cart() under the same runtime lock.
	 *
	 * @var bool
	 */
	private $shared_mobo_cart_rebuild_ready = false;

	/** @var string Active per-order submission lock name. */
	private $active_order_submission_lock_name = '';

	/** @var string Active per-order submission lock token. */
	private $active_order_submission_lock_token = '';

	/** @var int Active per-order submission lock TTL. */
	private $active_order_submission_lock_ttl = 900;

	/** @var string Request-local digest of the admitted server-provisioned route.
	 * Never persist the digest or any credential from the Connection row to an order. */
	private $active_order_route_fingerprint = '';
	/** @var int Owner of the active order's admitted route. */
	private $active_order_route_connection_id = 0;
	/** @var array<int,int> 10.34.86: owning Connection id per order id, for admin brand texts (request-local). */
	private $order_brand_connection_ids = array();

	/** @var array<string,string> 10.34.86: orders_brand() per order-id list. */
	private $orders_brand_cache = array();

	/** PERF04: a bounded recovery read must never be interpreted as an empty queue on SQL/corruption failure. */
	private $order_recovery_read_failed = false;
	/** @var array<int,bool> M9: Store API orders already validated in this request (order id => true). */
	private $store_api_validated_order_ids = array();
	/** @var array|null Held order-queue advisory lock: name + owning MySQL CONNECTION_ID(). */
	private $active_order_queue_lock = null;

	/**
	 * Register validation hooks.
	 *
	 * @return void
	 */

	/**
	 * Disposable NO-SEND preview; install only on isolated disposable WAMP, never production.
	 * This barrier cannot authorize a provider dispatch, regardless of filters,
	 * authentication, Woo status, a persisted PREPARED row, or local exceptions.
	 */
	private static function p17_blocked( $boundary ) {
		return new WP_Error( 'mobo_p17_no_send_staged', 'Disposable staged: remote side effects are disabled.', array(
			'boundary' => (string) $boundary,
			'purchase_allowed' => false,
			'provider_calls_permitted' => 0,
			'requestMayHaveReachedServer' => false,
			'productionSendAuthorized' => false,
		) );
	}

	/** Operational candidate sink: explicit caller method, unchanged WP response/error semantics. */
	private function production_candidate_transport( $method, $url, array $args ) {
		$args['method'] = $method;
		$response = wp_remote_request( $url, $args );
		/* Source failures feed the support error log (path only, never the query,
		 * headers or body). The response itself is returned unchanged. */
		if ( class_exists( 'Mobo_Core_Error_Log' ) ) {
			if ( is_wp_error( $response ) ) {
				Mobo_Core_Error_Log::capture_wp_error( 'source', $response, array( 'method' => (string) $method, 'endpoint' => (string) $url ) );
			} elseif ( function_exists( 'wp_remote_retrieve_response_code' ) && absint( wp_remote_retrieve_response_code( $response ) ) >= 500 ) {
				Mobo_Core_Error_Log::capture( 'warning', 'source.http_' . absint( wp_remote_retrieve_response_code( $response ) ), 'Source returned HTTP ' . absint( wp_remote_retrieve_response_code( $response ) ) . '.', array( 'method' => (string) $method, 'endpoint' => Mobo_Core_Error_Log::endpoint_path( $url ), 'status' => absint( wp_remote_retrieve_response_code( $response ) ) ) );
			}
		}
		return $response;
	}

	/**
	 * INTEGRATION-04: local-only discovery fingerprint, not a Source quote.
	 * Freeze the exact Woo item identity, variant attributes, quantities,
	 * monetary fields, and local address *before* invoking any remote Location
	 * Resolver. The digest is deliberately not an authorization token.
	 * Never persist the PII snapshot; persist only its SHA-256 fingerprint.
	 * A post-Location, Source-verified snapshot MUST use a distinct, versioned
	 * authorization protocol in the later production implementation.
	 */
	private function p17_local_intent_fingerprint( $order, $scope, $items ) {
		if ( ! $order instanceof WC_Order || ! is_array( $scope ) || ! is_array( $items )
			|| absint( $order->get_id() ) < 1 || absint( $scope['connectionId'] ?? 0 ) < 1 || empty( $items ) ) {
			return new WP_Error( 'mobo_p17_local_intent_unverifiable', 'Local order scope cannot be frozen.' );
		}
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item_id => $line ) {
			if ( ! $line instanceof WC_Order_Item_Product ) {
				return new WP_Error( 'mobo_p17_local_intent_unverifiable', 'Order line cannot be frozen.' );
			}
			$meta = array();
			foreach ( $line->get_meta_data() as $field ) {
				if ( ! is_object( $field ) || ! method_exists( $field, 'get_data' ) ) {
					return new WP_Error( 'mobo_p17_local_intent_unverifiable', 'Variant attributes cannot be frozen.' );
				}
				$meta[] = $field->get_data();
			}
			usort( $meta, function ( $a, $b ) { return strcmp( (string) ( $a['id'] ?? 0 ), (string) ( $b['id'] ?? 0 ) ); } );
			$lines[] = array(
				'itemId' => absint( $item_id ),
				'productId' => absint( $line->get_product_id() ),
				'variationId' => absint( $line->get_variation_id() ),
				'quantity' => wc_format_decimal( $line->get_quantity(), 6 ),
				'subtotal' => wc_format_decimal( $line->get_subtotal(), 6 ),
				'total' => wc_format_decimal( $line->get_total(), 6 ),
				'subtotalTax' => wc_format_decimal( $line->get_subtotal_tax(), 6 ),
				'totalTax' => wc_format_decimal( $line->get_total_tax(), 6 ),
				'attributesAndIdentityMeta' => $meta,
			);
		}
		usort( $lines, function ( $a, $b ) { return $a['itemId'] <=> $b['itemId']; } );
		$extra = array();
		foreach ( array( 'shipping', 'fee', 'coupon', 'tax' ) as $type ) {
			$extra[ $type ] = array();
			foreach ( $order->get_items( $type ) as $line ) {
				if ( ! is_object( $line ) || ! method_exists( $line, 'get_data' ) ) {
					return new WP_Error( 'mobo_p17_local_intent_unverifiable', 'Order charges cannot be frozen.' );
				}
				$extra[ $type ][] = $line->get_data();
			}
		}
		$payload = array(
			'contract' => 'P17_LOCAL_ORDER_INTENT_V1_NOT_SOURCE_VERIFIED',
			'orderId' => absint( $order->get_id() ),
			'connectionId' => absint( $scope['connectionId'] ),
			'currency' => (string) $order->get_currency(),
			'orderTotal' => wc_format_decimal( $order->get_total(), 6 ),
			'paymentMethod' => (string) $order->get_payment_method(),
			'localBilling' => $order->get_address( 'billing' ),
			'localShipping' => $order->get_address( 'shipping' ),
			'items' => $items,
			'lines' => $lines,
			'otherOrderLines' => $extra,
		);
		$encoded = wp_json_encode( $payload );
		if ( ! is_string( $encoded ) || '' === $encoded ) {
			return new WP_Error( 'mobo_p17_local_intent_unverifiable', 'Local order fingerprint could not be encoded.' );
		}
		return hash( 'sha256', $encoded );
	}

	/**
	 * INTEGRATION-05, STAGED ONLY. Reading an immutable, local order intent
	 * must not depend on successful remote Source provisioning. Nevertheless,
	 * the exact locally owned Connection must still exist and be enabled;
	 * neither a missing row nor the Default Connection may be substituted.
	 *
	 * This is NOT a purchase-route check: no Provider or Wallet operation may
	 * rely on it. The normal get_fresh_order_route_fingerprint() gate remains
	 * mandatory for any production mutation.
	 */
	private function p17_local_owner_exists_for_no_send( $connection_id ) {
		$connection_id = absint( $connection_id );
		if ( $connection_id <= 0 || ! class_exists( 'Mobo_Core_Connection_Repository' )
			|| ! method_exists( 'Mobo_Core_Connection_Repository', 'get_by_id_fresh' ) ) {
			return false;
		}
		$owner = Mobo_Core_Connection_Repository::get_by_id_fresh( $connection_id );
		return is_array( $owner )
			&& $connection_id === absint( $owner['id'] ?? 0 )
			&& ! empty( $owner['is_enabled'] );
	}

	/**
	 * I07 disposable-only WooCommerce safety: a NO-SEND intent must not
	 * remain in processing/fulfilment. Only PROCESSING may move to ON-HOLD.
	 * Never reopen cancelled/refunded orders or demote completed orders.
	 * Status change is Woo CRUD / HPOS-safe. The processing->on-hold hook
	 * cannot enqueue because the normal submission hook only accepts new
	 * status=processing. This marker is NOT a Source quote or purchase grant.
	 */
	private function p17_hold_no_send( $order, $reason ) {
		if ( ! $order instanceof WC_Order || $this->bought_order_locked( $order, 'p17_hold' ) ) {
			return false;
		}
		$staged_hold = defined( 'MOBO_CORE_PUBLISH_STAGED_NO_SEND' ) && MOBO_CORE_PUBLISH_STAGED_NO_SEND;
		$order->update_meta_data( '_mobo_order_submit_status', 'held_no_send' );
		$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
		$order->update_meta_data( '_mobo_order_last_error_code', $reason );
		$order->update_meta_data( '_mobo_order_last_error', 'سفارش برای بررسی نگه داشته شد؛ هیچ خرید یا برداشت کیف پول انجام نشد.' );
		$staged_mail_guard = null;
		if ( $staged_hold && 'processing' === (string) $order->get_status() ) {
			/* Disposable-only: suppress mail ONLY during this order's status save.
			 * Do not leak the global WP filter into subsequent operations. */
			if ( function_exists( 'add_filter' ) && function_exists( 'remove_filter' ) ) {
				$staged_mail_guard = static function ( $preempt ) { return true; };
				add_filter( 'pre_wp_mail', $staged_mail_guard, PHP_INT_MAX, 1 );
			}
		}
		try {
			if ( $staged_hold && 'processing' === (string) $order->get_status() ) {
				$order->set_status( 'on-hold', 'ارسال به ' . $this->order_brand( $order ) . ' در نسخه آزمایشی مسدود است؛ سفارش برای بررسی نگه داشته شد.' );
			}
			$saved_id = absint( $order->save() );
		} finally {
			if ( null !== $staged_mail_guard ) {
				remove_filter( 'pre_wp_mail', $staged_mail_guard, PHP_INT_MAX );
			}
		}
		return $saved_id === absint( $order->get_id() )
			&& ( ! $staged_hold || 'on-hold' === (string) $order->get_status() );
	}

	/**
	 * P17 staged Outbox PREPARED-only wiring. The genuine pinned Store itself
	 * returns purchase_allowed=false and provider_calls_permitted=0.
	 * This function ALWAYS returns an error, even when prepare_intent succeeds.
	 * No DDL, no migration, no authorization, no provider or wallet invocation.
	 */
	private function p17_prepare_outbox_no_send( $order, $scope, $business_snapshot ) {
		$order_id = is_object( $order ) && method_exists( $order, 'get_id' ) ? absint( $order->get_id() ) : 0;
		$connection_id = is_array( $scope ) && isset( $scope['connectionId'] ) ? absint( $scope['connectionId'] ) : 0;
		$fingerprint = is_array( $business_snapshot ) && isset( $business_snapshot['fingerprint'] ) && is_string( $business_snapshot['fingerprint'] )
			? $business_snapshot['fingerprint'] : '';
		if ( 0 === $order_id || 0 === $connection_id || ! preg_match( '/^[a-f0-9]{64}$/D', $fingerprint ) ) {
			$this->p17_hold_no_send( $order, 'staged_outbox_scope_unverified' );
			return self::p17_blocked( 'invalid_outbox_scope' );
		}
		if ( ! class_exists( 'Mobo_Core_Purchase_Outbox_Store' ) || ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			$this->p17_hold_no_send( $order, 'staged_outbox_store_unavailable' );
			return self::p17_blocked( 'outbox_store_unavailable' );
		}
		$frozen = array(
			'status' => 'FROZEN_NOT_AUTHORIZED',
			'order_id' => $order_id,
			'connection_id' => (string) $connection_id,
			'generation' => 1, // P17 no-send discovery only; production generation model NOT defined.
			'payload_fingerprint' => $fingerprint,
			'idempotency_key' => 'mobo1_' . hash( 'sha256', 'p17-no-send' . "\0" . $order_id . "\0" . $connection_id . "\0" . $fingerprint ),
			'purchase_allowed' => false,
			'provider_calls_permitted' => 0,
		);
		$store = new Mobo_Core_Purchase_Outbox_Store( $GLOBALS['wpdb'] );
		$result = $store->prepare_intent( $frozen );
		/* A PREPARED or pre-existing row is NOT Source verification and does not
		 * authorize purchase. Every other status remains held for review. */
		$outbox_status = is_array( $result ) && isset( $result['status'] ) && is_string( $result['status'] ) ? $result['status'] : 'UNVERIFIED';
		$known_durable = in_array( $outbox_status, array( 'PREPARED_DURABLE_NOT_AUTHORIZED', 'EXISTING_DURABLE_NOT_AUTHORIZED' ), true );
		$saved_hold = $this->p17_hold_no_send( $order, $known_durable ? 'staged_outbox_no_send' : 'staged_outbox_unverified' );
		$error = self::p17_blocked( 'outbox_prepared_but_dispatch_forbidden' );
		// Do not expose credentials, raw request bodies, or DB error strings.
		return new WP_Error( $error->get_error_code(), $error->get_error_message(), array(
			'boundary' => 'outbox_prepared_but_dispatch_forbidden',
			'wooHoldSaved' => $saved_hold,
			'outboxStatus' => $outbox_status,
			'purchase_allowed' => false,
			'provider_calls_permitted' => 0,
			'requestMayHaveReachedServer' => false,
			'productionSendAuthorized' => false,
		) );
	}

	public function init() {
		add_action( 'woocommerce_check_cart_items', array( $this, 'validate_cart_notices' ), 20 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_checkout_errors' ), 20, 2 );
		/* M9: Checkout Block / Store API. update_order_meta also fires on GET (checkout
		 * page load with a draft order) and on PUT/PATCH draft updates, so it only freezes
		 * line-item identity. The blocking pre-payment validation runs once on the place
		 * order POST, against the address submitted in that request, and throws a Store
		 * API RouteException (HTTP 400 + Persian message) instead of a plain Exception
		 * (HTTP 500). order_processed is a fallback for builds that skipped the request
		 * hook. */
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'snapshot_store_api_draft_order' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate_store_api_checkout_request' ), 30, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'validate_store_api_checkout_order' ), 3, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'handle_order_status_changed' ), 20, 4 );
		/* B2-2: a gateway/auto-complete plugin can move pending -> completed without
		 * ever passing "processing"; payment completion is the business trigger. */
		add_action( 'woocommerce_pre_payment_complete', array( $this, 'mark_payment_request' ), 1, 1 );
		add_action( 'woocommerce_payment_complete', array( $this, 'handle_payment_complete' ), 20, 1 );
		/* A renewal / resubscribe never inherits the original's purchase state (it
		 * would look bought and never be bought). Other copies are NEVER stripped
		 * automatically (split / merge / edit-by-recreate plugins and repeated
		 * imports share the Mobo order legitimately): they are flagged with a note
		 * and never re-bought by the plugin. */
		add_filter( 'wcs_renewal_order_meta', array( $this, 'strip_copied_purchase_meta_rows' ), 10, 1 );
		add_filter( 'wcs_resubscribe_order_meta', array( $this, 'strip_copied_purchase_meta_rows' ), 10, 1 );
		add_filter( 'wc_subscriptions_renewal_order_data', array( $this, 'strip_copied_purchase_meta_data' ), 10, 1 );
		add_filter( 'wc_subscriptions_resubscribe_order_data', array( $this, 'strip_copied_purchase_meta_data' ), 10, 1 );
		/* B2-11: refund after submission -> review + cancel note. */
		add_action( 'woocommerce_order_refunded', array( $this, 'handle_order_refunded' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'capture_checkout_line_item_identity' ), 5, 4 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'capture_processed_order_identity' ), 5, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'capture_store_api_processed_order_identity' ), 4, 1 );
		add_action( 'mobo_core_process_queued_mobo_orders', array( $this, 'handle_scheduled_queued_order_submissions' ), 10, 0 );
		add_action( 'mobo_core_queue_mobo_order_submission', array( $this, 'handle_scheduled_order_queue' ), 10, 2 );

		if ( is_admin() ) {
			add_action( 'admin_post_mobo_core_retry_mobo_order_submission', array( $this, 'handle_admin_retry_mobo_order_submission' ) );
			add_action( 'admin_post_mobo_core_confirm_remote_cancelled', array( $this, 'handle_admin_confirm_remote_cancelled' ) );
			add_action( 'admin_post_mobo_core_clear_mobo_order_log', array( $this, 'handle_admin_clear_mobo_order_log' ) );
			add_action( 'add_meta_boxes', array( $this, 'register_order_meta_box' ), 20, 2 );
			add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_legacy_order_column' ), 30 );
			add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_legacy_order_column' ), 30, 2 );
			add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_hpos_order_column' ), 30 );
			add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_hpos_order_column' ), 30, 2 );
			if ( class_exists( 'Mobo_Core_Order_Price_Review' ) ) {
				Mobo_Core_Order_Price_Review::register_admin_hooks();
			}
			add_action( 'admin_notices', array( $this, 'render_stale_held_orders_notice' ) );
			add_action( 'admin_notices', array( $this, 'render_address_hold_notice' ) );
			add_action( 'admin_post_mobo_core_stale_order_send', array( $this, 'handle_admin_stale_order_send' ) );
			add_action( 'admin_post_mobo_core_stale_order_dismiss', array( $this, 'handle_admin_stale_order_dismiss' ) );
			add_action( 'admin_notices', array( $this, 'render_restore_hold_notice' ) );
			add_action( 'admin_notices', array( $this, 'render_order_attention_notice' ) );
			add_action( 'admin_notices', array( $this, 'render_shipping_hold_notice' ) );
			add_action( 'admin_post_mobo_core_release_restore_hold', array( $this, 'handle_admin_release_restore_hold' ) );
			if ( class_exists( 'Mobo_Core_Address_Attention' ) ) {
				Mobo_Core_Address_Attention::register_admin_hooks();
			}
		}
		/*
		 * Single shared Mobo cart mode: do not mirror live WooCommerce cart
		 * add/update/delete operations to Mobo. The shared Mobo cart is rebuilt
		 * only during checkout validation and automatic order submission.
		 */
	}

	/**
	 * Freeze the Mobo identity of a line item while WooCommerce is building the order.
	 *
	 * @param WC_Order_Item_Product $item Cart-derived order item.
	 * @param string                $cart_item_key Cart item key.
	 * @param array                 $values Cart item values.
	 * @param WC_Order              $order Order being created.
	 * @return void
	 */
	public function capture_checkout_line_item_identity( $item, $cart_item_key, $values, $order ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WooCommerce hook signature.
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return;
		}

		$product = isset( $values['data'] ) && $values['data'] instanceof WC_Product ? $values['data'] : $item->get_product();
		$this->snapshot_order_line_item_identity( $item, $product );
	}

	/**
	 * Classic checkout fallback: persist identity snapshots after the order exists.
	 *
	 * @param int      $order_id Order ID.
	 * @param array    $posted_data Checkout data.
	 * @param WC_Order $order Order object.
	 * @return void
	 */
	public function capture_processed_order_identity( $order_id, $posted_data = array(), $order = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WooCommerce hook signature.
		if ( ! $order instanceof WC_Order && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( absint( $order_id ) );
		}
		$this->snapshot_order_line_item_identities( $order );
	}

	/**
	 * Store API / Checkout Block fallback.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function capture_store_api_processed_order_identity( $order ) {
		$this->snapshot_order_line_item_identities( $order );
	}

	/**
	 * Persist missing line-item identity snapshots and verify they survive WC CRUD.
	 *
	 * @param WC_Order|null $order Order.
	 * @return void
	 */
	private function snapshot_order_line_item_identities( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$changed = false;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			if ( 'yes' === (string) $item->get_meta( self::ITEM_META_IDENTITY_CAPTURED, true ) ) {
				continue;
			}
			$this->snapshot_order_line_item_identity( $item, $item->get_product() );
			$item_id = absint( $item->save() );
			if ( $item_id > 0 ) {
				$changed = true;
			}
		}
		if ( $changed ) {
			$order->save();
		}
	}

	/**
	 * Freeze one line item's catalogue identity. Both Mobo and non-Mobo results are
	 * stored so later catalogue changes cannot retroactively change order ownership.
	 *
	 * @param WC_Order_Item_Product $item Order item.
	 * @param WC_Product|null       $product Live product when available.
	 * @return void
	 */
	private function snapshot_order_line_item_identity( $item, $product = null ) {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return;
		}

		$product_id   = absint( $item->get_product_id() );
		$variation_id = absint( $item->get_variation_id() );
		$wc_id        = $product instanceof WC_Product ? absint( $product->get_id() ) : ( $variation_id > 0 ? $variation_id : $product_id );
		$parent_id    = $product_id > 0 ? $product_id : $wc_id;
		$connection_id = $this->resolve_woo_item_connection_id( $parent_id, $variation_id );
		$current_connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		if ( $connection_id > 0 && class_exists( 'Mobo_Core_Connection_Context' ) && $current_connection_id !== $connection_id ) {
			Mobo_Core_Connection_Context::run( $connection_id, function () use ( $item, $product ) { $this->snapshot_order_line_item_identity( $item, $product ); } );
			return;
		}
		/* Terminal ownership is authoritative. Identity compatibility values are
		 * meaningful only after Custom Storage proves the owning Connection. */
		$is_mobo = $connection_id > 0;
		$product_guid = $is_mobo ? $this->get_remote_product_guid( $parent_id, $wc_id ) : '';
		$variant_guid = $is_mobo ? $this->get_variant_guid( $variation_id, $wc_id ) : '';
		$portal_product_id = $is_mobo ? $this->get_portal_product_id( $parent_id, $wc_id ) : 0;
		$portal_variant_id = $is_mobo ? $this->get_portal_variant_id( $variation_id, $wc_id ) : 0;

		$item->update_meta_data( self::ITEM_META_IDENTITY_CAPTURED, 'yes' );
		$item->update_meta_data( self::ITEM_META_IS_MOBO, $is_mobo ? 'yes' : 'no' );
		$item->update_meta_data( self::ITEM_META_CAPTURED_AT, time() );
		$item->update_meta_data( self::ITEM_META_PRODUCT_GUID, $is_mobo ? $product_guid : '' );
		$item->update_meta_data( self::ITEM_META_VARIANT_GUID, $is_mobo ? $variant_guid : '' );
		$item->update_meta_data( self::ITEM_META_PORTAL_PRODUCT_ID, $is_mobo ? $portal_product_id : 0 );
		$item->update_meta_data( self::ITEM_META_PORTAL_VARIANT_ID, $is_mobo ? $portal_variant_id : 0 );
		$item->update_meta_data( self::ITEM_META_SKU, $product instanceof WC_Product ? sanitize_text_field( (string) $product->get_sku() ) : '' );
		$item->update_meta_data( self::ITEM_META_CONNECTION_ID, $is_mobo ? $connection_id : 0 );
		if ( $this->is_backfill_excluded_object( $product_id, $variation_id ) || ( ! $is_mobo && $this->is_quarantined_mobo_line_item( $item ) ) ) {
			/* Excluded from the custom-storage migration (off sale): an order that
			 * reached it anyway (REST / admin-created orders skip is_purchasable)
			 * goes to manual review, never to an automatic Source purchase. */
			$item->update_meta_data( self::ITEM_META_QUARANTINED, 'yes' );
		} elseif ( ! $is_mobo && $this->item_has_mobo_identity_hint( $parent_id, $variation_id ) ) {
			$item->update_meta_data( self::ITEM_META_OWNER_PENDING, 'yes' );
		}
		/* 10.34.79: a variation the Source dropped (absence sale hold) that an order
		 * still reached (REST / admin orders skip is_purchasable) goes to manual review. */
		if ( $variation_id > 0 && class_exists( 'Mobo_Core_Variant_Absence_Hold' ) && Mobo_Core_Variant_Absence_Hold::is_held( $variation_id ) ) {
			$item->update_meta_data( self::ITEM_META_QUARANTINED, 'yes' );
		}
		/* 10.34.79: a product on the Variable -> Simple conversion sale hold (REST /
		 * admin orders skip is_purchasable) goes to manual review as well. */
		if ( self::conversion_hold_blocks_line( $product_id, $variation_id ) ) {
			$item->update_meta_data( self::ITEM_META_QUARANTINED, 'yes' );
		}
	}

	/**
	 * fix-checkout-1122: the product carries Mobo identity postmeta although no
	 * Custom Storage ownership row proves its owner (storage not ready, or the
	 * ownership backfill has not reached it yet, e.g. right after migration).
	 * This never grants ownership; it only stops the item from being frozen as
	 * "not Mobo" (a paid order that would never be bought from the Source).
	 *
	 * @param int $product_id Parent product ID.
	 * @param int $variation_id Variation ID.
	 * @return bool
	 */
	private function item_has_mobo_identity_hint( $product_id, $variation_id = 0 ) {
		$product_id   = absint( $product_id );
		$variation_id = absint( $variation_id );
		if ( $product_id <= 0 && $variation_id <= 0 ) {
			return false;
		}
		if ( class_exists( 'Mobo_Core_Product_Exclusions' ) && method_exists( 'Mobo_Core_Product_Exclusions', 'is_local_product_excluded' )
			&& $product_id > 0 && Mobo_Core_Product_Exclusions::is_local_product_excluded( $product_id, false ) ) {
			return false; // Explicitly excluded locally: a store-owned product.
		}
		$parent = $product_id > 0 ? $product_id : $variation_id;
		return '' !== $this->get_remote_product_guid( $parent, $variation_id > 0 ? $variation_id : $parent )
			|| $this->get_portal_variant_id( $variation_id, $parent ) > 0;
	}

	/** @return bool Whether an order line was frozen with an unresolved Mobo owner. */
	private function is_owner_pending_line_item( $item ) {
		return $item instanceof WC_Order_Item_Product && 'yes' === (string) $item->get_meta( self::ITEM_META_OWNER_PENDING, true );
	}

	/**
	 * 10.34.79: the product (or the variation's parent) is on the Variable -> Simple
	 * conversion sale hold.
	 *
	 * @param int $product_id   Product id.
	 * @param int $variation_id Variation id.
	 * @return bool
	 */
	public static function conversion_hold_blocks_line( $product_id, $variation_id = 0 ) {
		$key = '_mobo_conversion_sale_hold';
		if ( ! function_exists( 'get_post_meta' ) ) {
			return false;
		}
		foreach ( array_filter( array( absint( $variation_id ), absint( $product_id ) ) ) as $id ) {
			if ( '' !== (string) get_post_meta( $id, $key, true ) ) {
				return true;
			}
		}
		$parent = absint( $variation_id ) > 0 && function_exists( 'wp_get_post_parent_id' ) ? absint( wp_get_post_parent_id( absint( $variation_id ) ) ) : 0;
		return $parent > 0 && '' !== (string) get_post_meta( $parent, $key, true );
	}

	/**
	 * M4: a Mobo-owned product/variation held in migration quarantine has no
	 * Custom ownership row, so it looks "non-Mobo". It must never be silently
	 * skipped: such orders go to manual review instead.
	 *
	 * @param WC_Order_Item_Product $item Order item.
	 * @return bool
	 */
	private function is_quarantined_mobo_line_item( $item ) {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return false;
		}
		if ( 'yes' === (string) $item->get_meta( self::ITEM_META_QUARANTINED, true ) ) {
			return true;
		}
		if ( $this->is_backfill_excluded_object( absint( $item->get_product_id() ), absint( $item->get_variation_id() ) ) ) {
			return true;
		}
		if ( ! class_exists( 'Mobo_Core_Migration_Quarantine' ) || Mobo_Core_Migration_Quarantine::count() <= 0 ) {
			return false;
		}
		$variation_id = absint( $item->get_variation_id() );
		$product_id   = absint( $item->get_product_id() );
		return ( $variation_id > 0 && Mobo_Core_Migration_Quarantine::is_marked( $variation_id ) )
			|| ( $product_id > 0 && Mobo_Core_Migration_Quarantine::is_marked( $product_id ) );
	}

	/**
	 * The product, the variation or the variation's parent carries the backfill
	 * exclusion hold (Mobo_Core_Quarantine_Sale_Guard::hold_excluded()).
	 *
	 * @param int $product_id   Product id.
	 * @param int $variation_id Variation id.
	 * @return bool
	 */
	private function is_backfill_excluded_object( $product_id, $variation_id = 0 ) {
		if ( ! function_exists( 'get_post_meta' ) ) {
			return false;
		}
		$key = class_exists( 'Mobo_Core_Quarantine_Sale_Guard' ) && defined( 'Mobo_Core_Quarantine_Sale_Guard::META_EXCLUDED_HOLD' ) ? Mobo_Core_Quarantine_Sale_Guard::META_EXCLUDED_HOLD : '_mobo_backfill_excluded_hold';
		$ids = array( absint( $variation_id ), absint( $product_id ) );
		if ( absint( $variation_id ) > 0 && function_exists( 'wp_get_post_parent_id' ) ) {
			$ids[] = absint( wp_get_post_parent_id( absint( $variation_id ) ) );
		}
		foreach ( array_unique( array_filter( $ids ) ) as $id ) {
			if ( '1' === (string) get_post_meta( $id, $key, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Read immutable identity when available; otherwise derive a legacy live view.
	 *
	 * @param WC_Order_Item_Product $item Order item.
	 * @param WC_Product|null       $product Product.
	 * @return array
	 */
	private function get_order_line_item_identity( $item, $product = null ) {
		$out = array(
			'captured'        => false,
			'isMobo'          => false,
			'productGuid'     => '',
			'variantGuid'     => '',
			'portalProductId' => 0,
			'portalVariantId' => 0,
			'sku'             => '',
			'connectionId'    => 0,
		);
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return $out;
		}

		if ( 'yes' === (string) $item->get_meta( self::ITEM_META_IDENTITY_CAPTURED, true ) ) {
			$out['captured']        = true;
			$out['isMobo']          = 'yes' === (string) $item->get_meta( self::ITEM_META_IS_MOBO, true );
			$out['productGuid']     = sanitize_text_field( (string) $item->get_meta( self::ITEM_META_PRODUCT_GUID, true ) );
			$out['variantGuid']     = sanitize_text_field( (string) $item->get_meta( self::ITEM_META_VARIANT_GUID, true ) );
			$out['portalProductId'] = absint( $item->get_meta( self::ITEM_META_PORTAL_PRODUCT_ID, true ) );
			$out['portalVariantId'] = absint( $item->get_meta( self::ITEM_META_PORTAL_VARIANT_ID, true ) );
			$out['sku']             = sanitize_text_field( (string) $item->get_meta( self::ITEM_META_SKU, true ) );
			$out['connectionId']    = absint( $item->get_meta( self::ITEM_META_CONNECTION_ID, true ) );
			return $out;
		}

		$product_id   = absint( $item->get_product_id() );
		$variation_id = absint( $item->get_variation_id() );
		$wc_id        = $product instanceof WC_Product ? absint( $product->get_id() ) : ( $variation_id > 0 ? $variation_id : $product_id );
		$parent_id    = $product_id > 0 ? $product_id : $wc_id;
		$owner_connection_id = $this->resolve_woo_item_connection_id( $parent_id, $variation_id );
		$current_connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		if ( $owner_connection_id > 0 && class_exists( 'Mobo_Core_Connection_Context' ) && $current_connection_id !== $owner_connection_id ) {
			return Mobo_Core_Connection_Context::run( $owner_connection_id, function () use ( $item, $product ) { return $this->get_order_line_item_identity( $item, $product ); } );
		}
		$out['connectionId'] = $owner_connection_id;
		$out['isMobo']       = $owner_connection_id > 0;
		if ( $out['isMobo'] ) {
			$out['productGuid']     = $this->get_remote_product_guid( $parent_id, $wc_id );
			$out['variantGuid']     = $this->get_variant_guid( $variation_id, $wc_id );
			$out['portalProductId'] = $this->get_portal_product_id( $parent_id, $wc_id );
			$out['portalVariantId'] = $this->get_portal_variant_id( $variation_id, $wc_id );
		}
		$out['sku'] = $product instanceof WC_Product ? sanitize_text_field( (string) $product->get_sku() ) : '';
		return $out;
	}

	/** Resolve the globally-owned Connection for one Woo line item. @return int */
	private function resolve_woo_item_connection_id( $product_id, $variation_id = 0 ) {
		$product_id   = absint( $product_id );
		$variation_id = absint( $variation_id );
		$product_owner_id = 0;
		$variation_owner_id = 0;
		if ( class_exists( 'Mobo_Core_Storage_Schema' ) && Mobo_Core_Storage_Schema::is_ready() ) {
			if ( $variation_id > 0 && class_exists( 'Mobo_Core_Variant_State_Repository' ) ) {
				$row = ( new Mobo_Core_Variant_State_Repository() )->get_owner_by_woo_variation_id( $variation_id );
				$variation_owner_id = is_array( $row ) ? absint( $row['connection_id'] ?? 0 ) : 0;
			}
			if ( $product_id > 0 && class_exists( 'Mobo_Core_Product_State_Repository' ) ) {
				$row = ( new Mobo_Core_Product_State_Repository() )->get_owner_by_woo_product_id( $product_id );
				$product_owner_id = is_array( $row ) ? absint( $row['connection_id'] ?? 0 ) : 0;
			}
		}
		if ( $variation_owner_id > 0 && $product_owner_id > 0 && $variation_owner_id !== $product_owner_id ) { return 0; }
		$owner = $variation_owner_id > 0 ? $variation_owner_id : $product_owner_id;
		if ( $owner <= 0 ) {
			/* #65: in the pre-migration gap there are no Custom Storage owner rows
			 * yet (the retirement backfill writes them), so a Mobo item would pass
			 * checkout without Mobo stock/price validation. Before the stamp only,
			 * fall back to the legacy Product Map. */
			$owner = self::pre_stamp_legacy_owner( $product_id, $variation_id );
		}
		return $owner;
	}

	/**
	 * #65: owner Connection of a Mobo item from the legacy Product Map, only while
	 * the database is not stamped yet (pre-migration gap). Its connection_id column
	 * is added by the migration; without it (a 10.33.x table, single Connection)
	 * the Default Connection owns every mapped object. 0 = not Mobo / unknown.
	 *
	 * @param int $product_id Product ID.
	 * @param int $variation_id Variation ID.
	 * @return int
	 */
	/** @var array<string,int> M7: request-local owner cache (ids => owner). */
	private static $pre_stamp_owner_cache = array();
	/** @var array|null M7: request-local table facts (exists, has connection_id). */
	private static $pre_stamp_table_facts = null;

	/**
	 * Pure (M7): whether the legacy Product Map may decide ownership.
	 *
	 * @param bool $unstamped      DB version not stamped.
	 * @param bool $adoption       Upgrade from 10.33.x (legacy adoption context).
	 * @param bool $excluded       Product locally excluded by the merchant.
	 * @param bool $has_identity   The object still carries Mobo identity meta (not detached).
	 * @return bool
	 */
	public static function pre_stamp_fallback_allowed( $unstamped, $adoption, $excluded, $has_identity ) {
		return $unstamped && $adoption && ! $excluded && $has_identity;
	}

	private static function pre_stamp_legacy_owner( $product_id, $variation_id ) {
		global $wpdb;
		if ( ! defined( 'MOBO_CORE_VERSION' ) || MOBO_CORE_VERSION === trim( (string) get_option( 'mobo_core_db_version', '' ) ) ) {
			return 0;
		}
		if ( ! class_exists( 'Mobo_Core_Product_Map' ) || ! method_exists( 'Mobo_Core_Product_Map', 'table_name' ) ) {
			return 0;
		}
		$cache_key = absint( $product_id ) . ':' . absint( $variation_id );
		if ( array_key_exists( $cache_key, self::$pre_stamp_owner_cache ) ) {
			return self::$pre_stamp_owner_cache[ $cache_key ];
		}
		/* M7: only the 10.33.x -> 10.34 adoption window (not every future update),
		 * never a locally excluded or detached product. */
		$adoption = class_exists( 'Mobo_Core_Connection_Repository' ) && method_exists( 'Mobo_Core_Connection_Repository', 'is_legacy_adoption_context' ) && Mobo_Core_Connection_Repository::is_legacy_adoption_context();
		$excluded = class_exists( 'Mobo_Core_Product_Exclusions' ) && method_exists( 'Mobo_Core_Product_Exclusions', 'is_local_product_excluded' ) && absint( $product_id ) > 0 && Mobo_Core_Product_Exclusions::is_local_product_excluded( absint( $product_id ), false );
		$identity = class_exists( 'Mobo_Core_Product_Identity_Policy' ) && ( ( absint( $variation_id ) > 0 && Mobo_Core_Product_Identity_Policy::is_mobo_object_id( absint( $variation_id ) ) ) || ( absint( $product_id ) > 0 && Mobo_Core_Product_Identity_Policy::is_mobo_object_id( absint( $product_id ) ) ) );
		if ( ! self::pre_stamp_fallback_allowed( true, $adoption, $excluded, $identity ) ) {
			self::$pre_stamp_owner_cache[ $cache_key ] = 0;
			return 0;
		}
		self::$pre_stamp_owner_cache[ $cache_key ] = 0;
		$table = Mobo_Core_Product_Map::table_name();
		$prev  = $wpdb->suppress_errors( true );
		try {
			if ( null === self::$pre_stamp_table_facts ) {
				$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
				self::$pre_stamp_table_facts = array(
					'exists' => $exists,
					'column' => $exists && (bool) $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'connection_id'" ),
				);
			}
			if ( empty( self::$pre_stamp_table_facts['exists'] ) ) {
				return 0;
			}
			$ids = array_values( array_filter( array( absint( $variation_id ), absint( $product_id ) ) ) );
			if ( empty( $ids ) ) {
				return 0;
			}
			$in          = implode( ',', array_map( 'absint', $ids ) );
			$has_column  = ! empty( self::$pre_stamp_table_facts['column'] );
			if ( $has_column ) {
				$owners = array_values( array_unique( array_filter( array_map( 'absint', (array) $wpdb->get_col( "SELECT DISTINCT connection_id FROM {$table} WHERE wp_post_id IN ({$in})" ) ) ) ) );
				if ( 1 === count( $owners ) ) {
					self::$pre_stamp_owner_cache[ $cache_key ] = $owners[0];
					return $owners[0];
				}
				if ( count( $owners ) > 1 ) {
					return 0; /* ambiguous: never guess */
				}
			}
			$mapped = absint( $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE wp_post_id IN ({$in})" ) );
			if ( $mapped <= 0 || ! class_exists( 'Mobo_Core_Connection_Repository' ) ) {
				return 0;
			}
			$default = Mobo_Core_Connection_Repository::get_default();
			self::$pre_stamp_owner_cache[ $cache_key ] = is_array( $default ) ? absint( $default['id'] ?? 0 ) : 0;
			return self::$pre_stamp_owner_cache[ $cache_key ];
		} catch ( Throwable $e ) {
			return 0;
		} finally {
			$wpdb->suppress_errors( $prev );
		}
	}

	/**
	 * Validate cart and add WooCommerce notices.
	 *
	 * @return void
	 */
	public function validate_cart_notices() {
		if ( ! $this->has_active_checkout_validation_checks_for_current_cart() ) {
			return;
		}

		/*
		 * Keep Mobo cart notices out of checkout rendering and checkout Ajax.
		 * WooCommerce persists notices in the customer session; an error notice
		 * created on the initial checkout page load can still be present when
		 * update_order_review calculates shipping rates. Some shipping methods then
		 * return no rates even though their zone and method are configured correctly.
		 *
		 * Therefore, cart-page notices are allowed only on the cart page. Checkout
		 * blocking remains in woocommerce_after_checkout_validation when the customer
		 * actually submits the order.
		 */
		if ( ! ( function_exists( 'is_cart' ) && is_cart() ) || $this->is_checkout_order_review_ajax_request() ) {
			return;
		}

		$result = $this->validate_current_cart( $this->should_run_external_validation_now() );

		if ( ! empty( $result['success'] ) ) {
			return;
		}

		foreach ( $result['errors'] as $message ) {
			$message = sanitize_text_field( (string) $message );

			if ( '' === $message ) {
				continue;
			}

			$message = self::shopper_safe_message( $message );
			if ( function_exists( 'wc_has_notice' ) && wc_has_notice( $message, 'error' ) ) {
				continue;
			}

			wc_add_notice( $message, 'error' );
		}
	}

	/**
	 * Validate checkout and add errors to WooCommerce/WP_Error object.
	 *
	 * @param array    $data Checkout data.
	 * @param WP_Error $errors Error object.
	 * @return void
	 */
	public function validate_checkout_errors( $data, $errors ) {
		if ( ! ( $errors instanceof WP_Error ) ) {
			return;
		}

		/* HARDEN10 financial boundary: automatic Mobo submission is all-or-nothing.
		 * Reject a mixed, multi-Connection or ownership-ambiguous cart before the
		 * payment gateway can create an otherwise-paid order that policy will later
		 * refuse to submit remotely. Optional remote/cart validation switches remain
		 * independent and are not forced on by this scope preflight. */
		$scope_error = $this->validate_auto_order_cart_scope_pre_payment();
		if ( is_wp_error( $scope_error ) ) {
			$errors->add( 'mobo_core_checkout_order_scope', self::shopper_safe_message( $scope_error->get_error_message() ) );
			return;
		}

		/* B6: unmapped shipping method / unresolvable destination are rejected before
		 * payment for Mobo-only auto-order carts (fails open on our outage). */
		if ( empty( $errors->get_error_codes() ) ) {
			$destination_error = $this->validate_auto_order_destination_pre_payment( is_array( $data ) ? $data : array(), null );
			if ( is_wp_error( $destination_error ) ) {
				$errors->add( 'mobo_core_checkout_destination', sanitize_text_field( (string) $destination_error->get_error_message() ) );
				return;
			}
		}

		if ( ! $this->has_active_checkout_validation_checks_for_current_cart() ) {
			return;
		}

		$result = $this->validate_current_cart( true );

		if ( ! empty( $result['success'] ) ) {
			return;
		}

		foreach ( $result['errors'] as $message ) {
			$message = sanitize_text_field( (string) $message );

			if ( '' === $message ) {
				continue;
			}

			$message = self::shopper_safe_message( $message );
			if ( ! in_array( $message, $errors->get_error_messages( 'mobo_core_checkout_validation' ), true ) ) {
				$errors->add( 'mobo_core_checkout_validation', $message );
			}
		}
	}


	/**
	 * Store API draft-order hook (GET checkout load, PUT/PATCH draft updates and the
	 * POST itself). Never validates or throws: it only freezes line-item ownership
	 * before any payment can run, even when validation toggles are off.
	 *
	 * @param WC_Order $order Draft checkout order.
	 * @return void
	 */
	public function snapshot_store_api_draft_order( $order ) {
		$this->snapshot_order_line_item_identities( $order );
	}

	/**
	 * Place-order POST: validate the order using the address submitted in THIS
	 * request (not a stale session/customer address).
	 *
	 * @param WC_Order        $order Draft checkout order.
	 * @param WP_REST_Request $request Store API request.
	 * @return void
	 * @throws Exception Store API RouteException (HTTP 400) when validation fails.
	 */
	public function validate_store_api_checkout_request( $order, $request = null ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$method = is_object( $request ) && method_exists( $request, 'get_method' ) ? strtoupper( (string) $request->get_method() ) : '';
		if ( 'POST' !== $method ) {
			return; /* Draft updates (PUT/PATCH) never block; only placing the order does. */
		}
		$this->snapshot_order_line_item_identities( $order );
		$this->store_api_validated_order_ids[ absint( $order->get_id() ) ] = true;
		$this->run_store_api_pre_payment_validation( $order, $this->store_api_submitted_destination( $request ) );
	}

	/**
	 * Checkout Block / Store API fallback (woocommerce_store_api_checkout_order_processed,
	 * POST only, after WooCommerce applied the submitted addresses). Skipped when the
	 * request hook already validated this order.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 * @throws Exception Store API RouteException (HTTP 400) when validation fails.
	 */
	public function validate_store_api_checkout_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$this->snapshot_order_line_item_identities( $order );
		$order_id = absint( $order->get_id() );
		if ( isset( $this->store_api_validated_order_ids[ $order_id ] ) ) {
			return;
		}
		$this->store_api_validated_order_ids[ $order_id ] = true;
		$this->run_store_api_pre_payment_validation( $order, null );
	}

	/**
	 * Shared Store API pre-payment validation.
	 *
	 * @param WC_Order   $order Order.
	 * @param array|null $destination Submitted country/state/city, or null to use the order.
	 * @return void
	 * @throws Exception Store API RouteException (HTTP 400) when validation fails.
	 */
	private function run_store_api_pre_payment_validation( $order, $destination ) {
		$scope_error = $this->validate_auto_order_order_scope_pre_payment( $order );
		if ( is_wp_error( $scope_error ) ) {
			$this->throw_store_api_checkout_error( 'mobo_core_checkout_order_scope', $scope_error->get_error_message() );
		}

		$destination_error = $this->validate_auto_order_destination_pre_payment( array(), $order, $destination );
		if ( is_wp_error( $destination_error ) ) {
			$this->throw_store_api_checkout_error( 'mobo_core_checkout_destination', $destination_error->get_error_message() );
		}

		if ( ! $this->has_active_checkout_validation_checks_for_current_cart() ) {
			return;
		}

		$result = $this->validate_current_cart( true );
		if ( ! empty( $result['success'] ) ) {
			return;
		}

		$messages = isset( $result['errors'] ) && is_array( $result['errors'] ) ? $result['errors'] : array();
		$messages = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'shopper_safe_message' ), $messages ) ) ) );
		/* Coverage audit 6: no technical " | " join for the shopper. */
		$this->throw_store_api_checkout_error( 'mobo_core_checkout_validation', implode( ' ', $messages ) );
	}

	/**
	 * Destination (country/state/city) the order will be submitted with, read from
	 * the Store API request body. Mirrors get_order_address_group_for_mobo(): the
	 * shipping address when complete, otherwise billing.
	 *
	 * @param WP_REST_Request|null $request Request.
	 * @return array|null Null when the request carries no usable address.
	 */
	private function store_api_submitted_destination( $request ) {
		if ( ! is_object( $request ) ) {
			return null;
		}
		$params = method_exists( $request, 'get_json_params' ) ? $request->get_json_params() : null;
		if ( ! is_array( $params ) || ( ! isset( $params['shipping_address'] ) && ! isset( $params['billing_address'] ) ) ) {
			$params = method_exists( $request, 'get_params' ) ? $request->get_params() : array();
		}
		$params = is_array( $params ) ? $params : array();
		$read   = static function ( $group ) use ( $params ) {
			$raw = isset( $params[ $group ] ) && is_array( $params[ $group ] ) ? $params[ $group ] : array();
			$out = array();
			foreach ( array( 'country', 'state', 'city', 'address_1' ) as $key ) {
				$out[ $key ] = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? sanitize_text_field( (string) $raw[ $key ] ) : '';
			}
			return $out;
		};
		$shipping = $read( 'shipping_address' );
		$billing  = $read( 'billing_address' );
		if ( '' !== $shipping['country'] && '' !== $shipping['state'] && '' !== $shipping['city'] && '' !== $shipping['address_1'] ) {
			$group = $shipping;
		} elseif ( '' !== $billing['country'] || '' !== $billing['state'] || '' !== $billing['city'] ) {
			$group = $billing;
		} else {
			return null;
		}
		return array( 'country' => $group['country'], 'state' => $group['state'], 'city' => $group['city'] );
	}

	/**
	 * Stop a Store API checkout with HTTP 400 and a shopper-facing Persian message.
	 * A plain Exception would become HTTP 500 "woocommerce_rest_unknown_server_error".
	 *
	 * @param string $code Error code.
	 * @param string $message Message.
	 * @return void
	 * @throws Exception Always.
	 */
	/** Coverage audit 6: neutral Persian text shown to a shopper instead of technical/Source wording. */
	const SHOPPER_NEUTRAL_MESSAGE = 'این کالا در حال حاضر قابل سفارش نیست. لطفاً کمی بعد دوباره تلاش کنید یا با فروشگاه تماس بگیرید.';

	/**
	 * 10.34.86: admin texts now carry the provisioned Source brand; a shopper
	 * message must never name it (nor the neutral fallback word).
	 *
	 * @param string $probe Message without «product names».
	 * @return bool
	 */
	private static function names_a_source_brand( $probe ) {
		static $names = null;
		if ( null === $names ) {
			$names = array( 'منبع' );
			if ( class_exists( 'Mobo_Core_Source_Brand' ) && class_exists( 'Mobo_Core_Connection_Repository' ) && method_exists( 'Mobo_Core_Connection_Repository', 'list_enabled' ) ) {
				try {
					$rows = Mobo_Core_Connection_Repository::list_enabled();
					foreach ( is_array( $rows ) ? $rows : array() as $row ) {
						$name = Mobo_Core_Source_Brand::from_row( $row );
						if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name ) ) >= 2 ) {
							$names[] = $name;
						}
					}
				} catch ( Throwable $e ) {
					unset( $e );
				}
			}
			$squashed = array();
			foreach ( $names as $name ) {
				$key = self::squash_brand_text( $name );
				if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $key ) : strlen( $key ) ) >= 2 ) {
					$squashed[ $key ] = true;
				}
			}
			$names = array_keys( $squashed );
		}
		$probe = self::squash_brand_text( $probe );
		foreach ( $names as $name ) {
			if ( false !== strpos( $probe, $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Spelling-insensitive form for brand matching: lower case, no spaces,
	 * zero-width (non-)joiners or tatweel, Arabic ي/ك/ى as Persian ی/ک
	 * (H86-1: «گریفینتست» must match «گریفین‌تست»).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function squash_brand_text( $text ) {
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
		$text = strtr( $text, array( 'ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک' ) );
		return (string) preg_replace( '/[\s\x{200B}-\x{200F}\x{0640}\x{FEFF}]+/u', '', $text );
	}

	/**
	 * Coverage audit 6: a message that reaches the shopper never names the
	 * supplier (موبو / Mobo / تأمین‌کننده / supplier / Source / Portal), never
	 * shows raw English or technical text (variant ids, HTTP, API). Such text is
	 * replaced by the neutral message; the original stays in the debug log.
	 *
	 * @param mixed $message Message.
	 * @return string
	 */
	public static function shopper_safe_message( $message ) {
		$message = trim( sanitize_text_field( (string) $message ) );
		if ( '' === $message ) {
			return self::SHOPPER_NEUTRAL_MESSAGE;
		}
		/* Review 8: product names (inside «») are never inspected, and Latin words
		 * only match as whole words ("Sourcebook", "Wallet case" stay intact). */
		$probe       = preg_replace( '/«[^»]*»/u', '', $message );
		$persian     = '/(موبو|تأمین[\x{200C}\s]?کننده|تامین[\x{200C}\s]?کننده)/u';
		$latin       = '/\b(mobo|supplier|source|portal|variant\s*#|https?|api|endpoint|webhook|token|x-sec)\b/i';
		$has_persian = 1 === preg_match( '/[\x{0600}-\x{06FF}]/u', $message );
		if ( ! $has_persian || 1 === preg_match( $persian, (string) $probe ) || 1 === preg_match( $latin, (string) $probe ) || self::names_a_source_brand( (string) $probe ) ) {
			if ( class_exists( 'Mobo_Core_Error_Log' ) && method_exists( 'Mobo_Core_Error_Log', 'capture' ) ) {
				Mobo_Core_Error_Log::capture( 'notice', 'checkout.shopper_message_neutralized', 'A technical checkout message was replaced by the neutral shopper text.', array( 'original' => function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 300 ) : substr( $message, 0, 300 ) ) );
			}
			return self::SHOPPER_NEUTRAL_MESSAGE;
		}
		return $message;
	}

	private function throw_store_api_checkout_error( $code, $message ) {
		$message = self::shopper_safe_message( $message );
		$route_exception = 'Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException';
		if ( class_exists( $route_exception ) ) {
			throw new $route_exception( sanitize_key( (string) $code ), $message, 400 );
		}
		throw new Exception( $message, 400 );
	}

	/**
	 * Return last validation status for admin UI / health.
	 *
	 * @return array
	 */
	public function get_last_status() {
		$result = Mobo_Core_Settings::get( 'mobo_core_checkout_last_validation_result', array() );

		if ( ! is_array( $result ) ) {
			$result = array();
		}

		$master_enabled = $this->is_enabled();
		$mobo_cart_raw = $this->is_mobo_cart_validation_enabled();
		$auto_order_enabled = Mobo_Core_Order_Submission_Policy::is_enabled();
		$local_stock_raw = Mobo_Core_Settings::enabled( 'mobo_core_checkout_local_stock_check_enabled', '0' );
		$external_raw    = Mobo_Core_Settings::enabled( 'mobo_core_checkout_external_validation_enabled', '0' );

		$mobo_cart_enabled   = $master_enabled && $mobo_cart_raw;
		$local_stock_enabled = $master_enabled && $local_stock_raw;
		$external_enabled    = $master_enabled && $external_raw;
		$runtime_enabled     = $auto_order_enabled || $mobo_cart_enabled || $local_stock_enabled || $external_enabled;

		if ( ! $mobo_cart_enabled && ! $auto_order_enabled ) {
			delete_option( 'mobo_core_shared_mobo_cart_lock' );
		}

		return array(
			'enabled'           => $master_enabled,
			'runtimeEnabled'    => $runtime_enabled,
			'localStockEnabled' => $local_stock_enabled,
			'moboCartEnabled'   => $mobo_cart_enabled,
			'moboCartForcedByAutoOrder' => false,
			'autoOrderEnabled'  => $auto_order_enabled,
			'external'          => $external_enabled,
			'rawLocalStockEnabled' => $local_stock_raw,
			'rawMoboCartEnabled'   => $mobo_cart_raw,
			'rawExternalEnabled'   => $external_raw,
			'lastAttemptAt'    => absint( Mobo_Core_Settings::get( 'mobo_core_checkout_last_validation_attempt_at', 0 ) ),
			'lastSuccessAt'    => absint( Mobo_Core_Settings::get( 'mobo_core_checkout_last_validation_success_at', 0 ) ),
			'lastMoboLoginAt'  => absint( Mobo_Core_Settings::get( 'mobo_core_checkout_mobo_login_success_at', 0 ) ),
			'lastMoboCartAt'   => absint( Mobo_Core_Settings::get( 'mobo_core_checkout_mobo_cart_success_at', 0 ) ),
			'lastResult'       => $result,
		);
	}

	/**
	 * Test Mobo login from admin settings.
	 *
	 * @return true|WP_Error
	 */
	public function test_mobo_login() {
		$owns_lock = false;
		$lock      = sanitize_text_field( (string) $this->active_mobo_cart_lock_token );

		if ( '' === $lock ) {
			$lock = $this->acquire_mobo_cart_lock( 'admin_login_test' );
			if ( is_wp_error( $lock ) ) {
				Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_login_test_at', time(), false );
				Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_login_test_result', 'ناموفق', false );
				Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_login_test_error', 'Login check lock unavailable [' . substr( sanitize_key( (string) $lock->get_error_code() ), 0, 64 ) . '].', false );
				return $lock;
			}
			$owns_lock = true;
		}

		try {
			$this->clear_mobo_cookie_jar();
			$result = $this->ensure_mobo_authenticated( true );

			Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_login_test_at', time(), false );

			if ( is_wp_error( $result ) ) {
				Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_login_test_result', 'ناموفق', false );
				Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_login_test_error', 'Login check failed [' . substr( sanitize_key( (string) $result->get_error_code() ), 0, 64 ) . '].', false );
				return $result;
			}

			Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_login_test_result', 'موفق', false );
			Mobo_Core_Settings::delete( 'mobo_core_checkout_mobo_login_test_error' );
			return true;
		} finally {
			if ( $owns_lock ) {
				$this->release_mobo_cart_lock( $lock );
			}
		}
	}


	/**
	 * Read the authenticated Mobo wallet balance.
	 *
	 * Uses the same option-backed userauth cookie jar as checkout/order submission,
	 * so no browser cookie is stored or hard-coded in Mobo Core.
	 *
	 * Expected payload: {"success":true,"amount":1564009}
	 *
	 * @return int|float|WP_Error
	 */
	public function get_mobo_wallet_balance() {

		$owns_lock = false;
		$lock      = sanitize_text_field( (string) $this->active_mobo_cart_lock_token );

		if ( '' === $lock ) {
			$lock = $this->acquire_mobo_cart_lock( 'wallet_balance' );
			if ( is_wp_error( $lock ) ) {
				return $lock;
			}
			$owns_lock = true;
		}

		try {
			$auth = $this->ensure_mobo_authenticated( false );
			if ( is_wp_error( $auth ) ) {
				return $auth;
			}

			$path     = $this->get_provider_endpoint( 'wallet_balance' );
			if ( '' === $path ) { return new WP_Error( 'mobo_core_provider_wallet_unsupported', 'The active Source provider does not support wallet balance.' ); }
			$response = $this->mobo_request( 'GET', $path, null );

			if ( $this->is_auth_error_response( $response ) ) {
				$auth = $this->ensure_mobo_authenticated( true );
				if ( is_wp_error( $auth ) ) {
					return $auth;
				}
				$response = $this->mobo_request( 'GET', $path, null );
			}

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = absint( wp_remote_retrieve_response_code( $response ) );
			if ( $code < 200 || $code >= 300 ) {
				return new WP_Error( 'mobo_core_wallet_balance_http_error', 'Mobo wallet balance returned HTTP ' . $code . '.' );
			}

			/* CP34: preserve the original JSON numeric literal from the HTTP body
			 * before json_decode can silently round it. Display-only; never an
			 * authorization to debit Wallet or purchase from the Provider. */
			$raw_wallet_response = (string) wp_remote_retrieve_body( $response );
			$observation = Mobo_Core_Wallet_Balance_Observation::inspect_raw_response( $raw_wallet_response );
			if ( 'RESPONSE_NOT_SUCCESS' === $observation['status'] ) {
				$message = 'Mobo wallet balance response was not successful.';
				return new WP_Error( 'mobo_core_wallet_balance_not_success', $message );
			}
			if ( in_array( $observation['status'], array( 'INVALID_RAW_RESPONSE', 'INVALID_RESPONSE_ENVELOPE', 'DUPLICATE_WIRE_FIELD' ), true ) ) {
				return new WP_Error( 'mobo_core_wallet_balance_json_error', 'Mobo wallet balance JSON response failed wire verification.' );
			}
			if ( 'MISSING_AMOUNT' === $observation['status'] ) {
				return new WP_Error( 'mobo_core_wallet_balance_missing_amount', 'Mobo wallet balance response did not include an amount.' );
			}
			if ( 'INVALID_SUCCESS_ACKNOWLEDGEMENT' === $observation['status'] ) {
				return new WP_Error( 'mobo_core_wallet_balance_invalid_success_ack', 'Mobo wallet balance response success acknowledgement is malformed.' );
			}
			if ( 'DISPLAY_ONLY_UNVERIFIED_UNIT' !== $observation['status'] ) {
				return new WP_Error( 'mobo_core_wallet_balance_invalid_amount', 'Mobo wallet balance amount is not safely representable.' );
			}
			return $observation['balance'];
		} finally {
			if ( $owns_lock ) {
				$this->release_mobo_cart_lock( $lock );
			}
		}
	}

	/**
	 * Validate the active cart.
	 *
	 * @param bool $include_external Include external/API validation.
	 * @return array
	 */
	public function validate_current_cart( $include_external = true ) {
		$connection_ids = $this->get_current_cart_mobo_connection_ids();
		if ( 1 === count( $connection_ids ) && class_exists( 'Mobo_Core_Connection_Context' ) ) {
			$connection_id = absint( reset( $connection_ids ) );
			return Mobo_Core_Connection_Context::run( $connection_id, function () use ( $include_external, $connection_id ) { return $this->validate_current_cart_in_connection( $include_external, $connection_id ); } );
		}

		/* A cart spanning multiple Sources has no single shared remote account/cart.
		 * Validate each Source-owned subset inside its own Connection context instead
		 * of skipping configured pre-purchase checks or probing the Default Connection.
		 * Automatic order submission remains independently fail-closed for the final
		 * multi-Connection order. */
		if ( count( $connection_ids ) > 1 ) {
			$errors = array();
			$items  = array();
			$parts  = array();
			foreach ( $connection_ids as $connection_id ) {
				$connection_id = absint( $connection_id );
				if ( $connection_id <= 0 || ! class_exists( 'Mobo_Core_Connection_Context' ) ) {
					continue;
				}
				$part = Mobo_Core_Connection_Context::run( $connection_id, function () use ( $include_external, $connection_id ) {
					return $this->validate_current_cart_in_connection( $include_external, $connection_id );
				} );
				if ( is_array( $part ) ) {
					$parts[ $connection_id ] = $part;
					if ( isset( $part['errors'] ) && is_array( $part['errors'] ) ) {
						$errors = array_merge( $errors, $part['errors'] );
					}
					if ( isset( $part['meta']['items'] ) && is_array( $part['meta']['items'] ) ) {
						$items = array_merge( $items, $part['meta']['items'] );
					}
				}
			}
			$errors = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $errors ) ) ) );
			return $this->result( empty( $errors ), $errors, array( 'items' => $items, 'connectionIds' => $connection_ids, 'connectionResults' => $parts ) );
		}

		return $this->validate_current_cart_in_connection( $include_external, 0 );
	}

	/** Validate the active cart inside its owning Connection context. @return array */
	private function validate_current_cart_in_connection( $include_external = true, $target_connection_id = 0 ) {
		$errors = array();
		$items  = $this->build_cart_items_payload( $errors, $target_connection_id );

		if ( empty( $items ) && empty( $errors ) ) {
			return $this->result( true, array(), array( 'items' => array() ) );
		}

		if ( $include_external && $this->is_mobo_cart_validation_effective() ) {
			$mobo_errors = $this->validate_mobo_cart_api( $items );

			if ( ! empty( $mobo_errors ) ) {
				$errors = array_merge( $errors, $mobo_errors );
			}
		}

		$external_errors = ( $include_external && $this->is_external_validation_effective() ) ? $this->validate_external( $items ) : array();

		if ( ! empty( $external_errors ) ) {
			$errors = array_merge( $errors, $external_errors );
		}

		$core_errors = is_array( $errors ) ? array_values( $errors ) : array();
		$filtered_errors = apply_filters( 'mobo_core_checkout_validation_errors', $core_errors, $items );
		$filtered_errors = is_array( $filtered_errors ) ? $filtered_errors : array();

		/* Automatic Mobo purchase makes the built-in preflight a financial safety
		 * boundary. Third-party filters may add diagnostics, but must not accidentally
		 * erase a core Mobo/cart validation failure and let payment continue. Preserve
		 * historical filter replacement semantics when auto-order is disabled. */
		/* Core validation errors are a customer-safety boundary whenever the merchant
		 * enabled the corresponding check. Third-party filters may add diagnostics or
		 * stricter validation, but they must never erase built-in failures. */
		$errors = array_merge( $core_errors, $filtered_errors );

		$sanitized_errors = array();
		foreach ( $errors as $error ) {
			if ( ! is_scalar( $error ) ) {
				continue;
			}
			$error = sanitize_text_field( (string) $error );
			if ( '' !== $error ) {
				$sanitized_errors[] = $error;
			}
		}
		$errors = array_values( array_unique( $sanitized_errors ) );

		return $this->result( empty( $errors ), $errors, array( 'items' => $items ) );
	}

	/** Return unique Connection owners represented by Mobo items in the live cart. @return array<int,int> */
	private function get_current_cart_mobo_connection_ids() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) { return array(); }
		$cart = WC()->cart->get_cart();
		if ( ! is_array( $cart ) ) { return array(); }
		$ids = array();
		foreach ( $cart as $cart_item ) {
			$product_id = absint( isset( $cart_item['product_id'] ) ? $cart_item['product_id'] : 0 );
			$variation_id = absint( isset( $cart_item['variation_id'] ) ? $cart_item['variation_id'] : 0 );
			$id = $this->resolve_woo_item_connection_id( $product_id, $variation_id );
			if ( $id > 0 ) { $ids[ $id ] = $id; }
		}
		return array_values( $ids );
	}

	/** Evaluate validation switches in the owning Connection rather than Default. @return bool */
	private function has_active_checkout_validation_checks_for_current_cart() {
		$ids = $this->get_current_cart_mobo_connection_ids();
		if ( empty( $ids ) ) { return false; }
		foreach ( $ids as $id ) {
			$active = class_exists( 'Mobo_Core_Connection_Context' )
				? Mobo_Core_Connection_Context::run( $id, function () { return $this->has_active_checkout_validation_checks(); } )
				: $this->has_active_checkout_validation_checks();
			if ( $active ) { return true; }
		}
		return false;
	}


	/**
	 * Classify the live WooCommerce cart for the automatic-order all-or-nothing
	 * pre-payment boundary. This intentionally performs no remote request.
	 *
	 * @return array
	 */
	private function get_current_cart_order_scope() {
		$scope = array(
			'status'        => 'empty',
			'total'         => 0,
			'mobo'          => 0,
			'nonMobo'       => 0,
			'invalid'       => 0,
			'connectionId'  => 0,
			'connectionIds' => array(),
		);
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) { return $scope; }
		$cart = WC()->cart->get_cart();
		if ( ! is_array( $cart ) ) { return $scope; }
		$connections = array();
		foreach ( $cart as $cart_item ) {
			if ( ! is_array( $cart_item ) ) { $scope['invalid']++; $scope['total']++; continue; }
			$product_id   = absint( isset( $cart_item['product_id'] ) ? $cart_item['product_id'] : 0 );
			$variation_id = absint( isset( $cart_item['variation_id'] ) ? $cart_item['variation_id'] : 0 );
			$scope['total']++;
			if ( $product_id <= 0 && $variation_id <= 0 ) { $scope['invalid']++; continue; }
			$connection_id = $this->resolve_woo_item_connection_id( $product_id, $variation_id );
			if ( $connection_id > 0 ) {
				$scope['mobo']++;
				$connections[ $connection_id ] = true;
			} else {
				$scope['nonMobo']++;
			}
		}
		$scope['connectionIds'] = array_values( array_map( 'absint', array_keys( $connections ) ) );
		if ( 1 === count( $scope['connectionIds'] ) ) { $scope['connectionId'] = absint( $scope['connectionIds'][0] ); }
		if ( $scope['total'] <= 0 ) {
			$scope['status'] = 'empty';
		} elseif ( $scope['invalid'] > 0 ) {
			$scope['status'] = 'invalid';
		} elseif ( $scope['nonMobo'] > 0 && $scope['mobo'] > 0 ) {
			$scope['status'] = 'mixed';
		} elseif ( count( $scope['connectionIds'] ) > 1 ) {
			$scope['status'] = 'multi_connection';
		} elseif ( $scope['mobo'] > 0 ) {
			$scope['status'] = 'all_mobo';
		} else {
			$scope['status'] = 'non_mobo';
		}
		return $scope;
	}

	/**
	 * Whether automatic submission is enabled for at least one Mobo owner that is
	 * actually represented by this checkout. An unrelated enabled Connection must
	 * never make an otherwise non-Mobo cart fail.
	 *
	 * @param array $connection_ids Cart/order owner ids.
	 * @return bool
	 */
	private function auto_order_enabled_for_connection_ids( $connection_ids ) {
		if ( ! class_exists( 'Mobo_Core_Order_Submission_Policy' ) ) { return false; }
		$connection_ids = is_array( $connection_ids ) ? array_values( array_unique( array_filter( array_map( 'absint', $connection_ids ) ) ) ) : array();
		foreach ( $connection_ids as $connection_id ) {
			$enabled = class_exists( 'Mobo_Core_Connection_Context' )
				? Mobo_Core_Connection_Context::run( $connection_id, function () { return Mobo_Core_Order_Submission_Policy::is_enabled(); } )
				: Mobo_Core_Order_Submission_Policy::is_enabled();
			if ( $enabled ) { return true; }
		}
		return false;
	}

	/** Build the customer-safe error for a pre-payment automatic-order scope block. */
	private function auto_order_scope_pre_payment_error( $scope ) {
		$status = sanitize_key( (string) ( is_array( $scope ) && isset( $scope['status'] ) ? $scope['status'] : 'invalid' ) );
		/* fix-checkout-1122 (owner rule: never block sales): a mixed cart is placed
		 * and paid normally; nothing of it is bought from the Source automatically
		 * (no partial purchase) and the order is held for manual review. A
		 * Connection may opt back into the old pre-payment refusal. */
		if ( 'mixed' === $status && ! $this->mixed_cart_blocked_for_connection_ids( is_array( $scope['connectionIds'] ?? null ) ? $scope['connectionIds'] : array() ) ) {
			return true;
		}
		if ( 'mixed' === $status ) {
			return new WP_Error( 'mobo_core_checkout_mixed_order_blocked', 'امکان پرداخت یکجای کالاهای این سبد وجود ندارد. لطفاً کالاها را در دو سفارش جداگانه ثبت کنید.' );
		}
		/* Owner 2026-12-12 (never block sales): a cart with items of more than one
		 * Connection (Source) is placed and paid normally, like a mixed cart. Nothing
		 * of it is bought automatically (no split order, no partial purchase); the
		 * paid order is held for manual review and reported (order_blocked_scope). */
		if ( 'multi_connection' === $status ) {
			return true;
		}
		if ( 'invalid' === $status ) {
			return new WP_Error( 'mobo_core_checkout_owner_ambiguous', 'یکی از کالاهای سبد در حال حاضر قابل سفارش نیست. لطفاً آن را از سبد حذف کنید و دوباره تلاش کنید.' );
		}
		return true;
	}

	/**
	 * Mixed-cart policy of the Connections in the cart: 'review' (default) places
	 * the order and holds the Mobo part; 'block' refuses payment (pre-1122).
	 *
	 * @param int[] $connection_ids Connection ids.
	 * @return bool True when any of them still blocks mixed carts.
	 */
	private function mixed_cart_blocked_for_connection_ids( $connection_ids ) {
		$connection_ids = array_values( array_unique( array_filter( array_map( 'absint', is_array( $connection_ids ) ? $connection_ids : array() ) ) ) );
		$read = static function () {
			return class_exists( 'Mobo_Core_Settings' ) && 'block' === sanitize_key( (string) Mobo_Core_Settings::get( 'mobo_core_mixed_cart_policy', 'review' ) );
		};
		if ( empty( $connection_ids ) || ! class_exists( 'Mobo_Core_Connection_Context' ) ) {
			return $read();
		}
		foreach ( $connection_ids as $connection_id ) {
			if ( Mobo_Core_Connection_Context::run( $connection_id, $read ) ) {
				return true;
			}
		}
		return false;
	}

	/** Classic checkout pre-payment all-or-nothing automatic-order guard. */
	private function validate_auto_order_cart_scope_pre_payment() {
		$scope = $this->get_current_cart_order_scope();
		if ( ! $this->auto_order_enabled_for_connection_ids( $scope['connectionIds'] ?? array() ) ) { return true; }
		$error = $this->auto_order_scope_pre_payment_error( $scope );
		$error = true === $error ? $this->auto_order_money_pre_payment_error( $scope ) : $error;
		return true === $error ? $this->auto_order_cart_variant_error() : $error;
	}

	/**
	 * G3: a Mobo-only cart of an auto-ordering Connection whose re-provisioned
	 * Source money unit no longer matches the store is refused BEFORE payment:
	 * submission would fail money_contract_incompatible after the shopper paid.
	 * Only an actual unit mismatch blocks (never a missing/pending contract, never
	 * the 10.33.67 pass-through, never our own evaluation failure).
	 *
	 * @param array $scope Cart/order scope.
	 * @return true|WP_Error
	 */
	private function auto_order_money_pre_payment_error( $scope ) {
		try {
			$connection_id = absint( is_array( $scope ) ? ( $scope['connectionId'] ?? 0 ) : 0 );
			if ( 'all_mobo' !== ( is_array( $scope ) ? ( $scope['status'] ?? '' ) : '' ) || $connection_id <= 0 || ! class_exists( 'Mobo_Core_Money_Policy' ) ) {
				return true;
			}
			if ( ! apply_filters( 'mobo_core_block_checkout_on_money_unit_mismatch', true, $connection_id ) ) {
				return true;
			}
			$status = Mobo_Core_Money_Policy::compatibility_status( $connection_id, false );
			if ( ! empty( $status['compatible'] ) || ! in_array( (string) ( $status['code'] ?? '' ), array( 'money_unit_mismatch', 'store_money_unit_unknown' ), true ) ) {
				return true;
			}
			if ( class_exists( 'Mobo_Core_Error_Log' ) && method_exists( 'Mobo_Core_Error_Log', 'capture' ) ) {
				Mobo_Core_Error_Log::capture( 'warning', 'checkout.money_unit_mismatch_blocked', 'Mobo items refused before payment: Source money unit differs from the store.', array( 'connectionId' => $connection_id, 'code' => (string) $status['code'] ) );
			}
			return new WP_Error( 'mobo_core_checkout_money_unit_mismatch', self::SHOPPER_NEUTRAL_MESSAGE );
		} catch ( Throwable $e ) {
			return true;
		}
	}

	/**
	 * B6 pre-payment destination guard for a Mobo-only cart/order whose single owning
	 * Connection submits orders automatically. Runs inside that Connection. Any
	 * failure to evaluate allows checkout (see Mobo_Core_Checkout_Preflight).
	 *
	 * @param array         $data Classic posted data.
	 * @param WC_Order|null $order Store API draft order, null for classic checkout.
	 * @return true|WP_Error
	 */
	private function validate_auto_order_destination_pre_payment( $data, $order, $submitted_destination = null ) {
		if ( ! class_exists( 'Mobo_Core_Checkout_Preflight' ) ) {
			return true;
		}
		try {
			$scope = $order instanceof WC_Order ? $this->get_order_mobo_item_scope( $order ) : $this->get_current_cart_order_scope();
			$connection_id = absint( $scope['connectionId'] ?? 0 );
			if ( 'all_mobo' !== ( $scope['status'] ?? '' ) || $connection_id <= 0 || ! $this->auto_order_enabled_for_connection_ids( array( $connection_id ) ) ) {
				return true;
			}
			$run = function () use ( $data, $order, $submitted_destination ) {
				if ( $order instanceof WC_Order && is_array( $submitted_destination ) && method_exists( 'Mobo_Core_Checkout_Preflight', 'validate_order_destination_values' ) ) {
					/* M9: the address submitted with the place-order request. */
					return Mobo_Core_Checkout_Preflight::validate_order_destination_values( $order, $submitted_destination );
				}
				return $order instanceof WC_Order
					? Mobo_Core_Checkout_Preflight::validate_order( $order, $this->get_order_address_group_for_mobo( $order ) )
					: Mobo_Core_Checkout_Preflight::validate_checkout_data( $data );
			};
			$result = class_exists( 'Mobo_Core_Connection_Context' ) ? Mobo_Core_Connection_Context::run( $connection_id, $run ) : $run();
			return is_wp_error( $result ) ? $result : true;
		} catch ( Throwable $e ) {
			return true;
		}
	}

	/** Checkout Block/Store API equivalent using the already-frozen order identity. */
	private function validate_auto_order_order_scope_pre_payment( $order ) {
		$scope = $this->get_order_mobo_item_scope( $order );
		if ( ! $this->auto_order_enabled_for_connection_ids( $scope['connectionIds'] ?? array() ) ) { return true; }
		$error = $this->auto_order_scope_pre_payment_error( $scope );
		$error = true === $error ? $this->auto_order_money_pre_payment_error( $scope ) : $error;
		return true === $error ? $this->auto_order_order_variant_error( $order ) : $error;
	}

	/**
	 * Decide whether the Mobo cart API should run for the current request.
	 *
	 * In single shared Mobo cart mode, live WooCommerce cart actions must not write
	 * to Mobo. The shared remote cart is touched only during checkout validation
	 * and later during automatic order submission.
	 *
	 * @return bool
	 */
	private function should_run_external_validation_now() {
		/*
		 * Cart/checkout page notices should remain local-only. The shared Mobo cart
		 * is rebuilt only from woocommerce_after_checkout_validation, i.e. when the
		 * customer actually submits checkout.
		 */
		return false;
	}

	/**
	 * Detect WooCommerce Ajax order-review refresh.
	 *
	 * This request recalculates totals and shipping methods while the customer is
	 * editing checkout fields. Mobo validation must not add cart error notices in
	 * this pass; otherwise shipping plugins may return no rates even though their
	 * zone and method are configured correctly.
	 *
	 * @return bool
	 */
	private function is_checkout_order_review_ajax_request() {
		$is_ajax = ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || ( defined( 'DOING_AJAX' ) && DOING_AJAX );

		$wc_ajax = '';
		// Read-only request routing inspection; WooCommerce validates action-specific nonces.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		if ( isset( $_GET['wc-ajax'] ) ) {
			$wc_ajax = sanitize_key( wp_unslash( $_GET['wc-ajax'] ) );
		} elseif ( isset( $_POST['wc-ajax'] ) ) {
			$wc_ajax = sanitize_key( wp_unslash( $_POST['wc-ajax'] ) );
		}

		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';

		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		return ( $is_ajax && 'update_order_review' === $wc_ajax ) || 'woocommerce_update_order_review' === $action;
	}

	/**
	 * Detect WooCommerce cart quantity/update submissions.
	 *
	 * @return bool
	 */
	private function is_woocommerce_cart_update_request() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		if ( 'POST' !== $method ) {
			return false;
		}

		$keys = array( 'update_cart', 'woocommerce-cart-nonce', '_wpnonce' );

		// Presence check only; no request value is trusted or persisted here.
		foreach ( $keys as $key ) {
			if ( isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				return true;
			}
		}

		return false;
	}

	/**
	 * Check plugin-level enable flag.
	 *
	 * @return bool
	 */
	private function is_enabled() {
		return Mobo_Core_Settings::enabled( 'mobo_core_checkout_validation_enabled', '0' );
	}

	/**
	 * Dedicated Mobo cart API validation flag.
	 *
	 * @return bool
	 */
	private function is_mobo_cart_validation_enabled() {
		return Mobo_Core_Settings::enabled( 'mobo_core_checkout_mobo_cart_validation_enabled', '0' );
	}

	/**
	 * Master switch aware local stock flag.
	 *
	 * @return bool
	 */
	private function is_local_stock_check_effective() {
		return $this->is_enabled() && Mobo_Core_Settings::enabled( 'mobo_core_checkout_local_stock_check_enabled', '0' );
	}

	/**
	 * Master switch aware Mobo cart validation flag.
	 *
	 * @return bool
	 */
	private function is_mobo_cart_validation_effective() {
		/* S1: a clone/staging copy must not clear/rebuild the original site's shared
		 * Source cart during its own checkout; its orders are held for review. */
		if ( $this->clone_guard_blocks_purchase() ) {
			return false;
		}
		/*
		 * Remote Mobo-cart validation is an optional pre-payment checkout check.
		 * Automatic order submission performs its own mandatory authenticated
		 * clear/rebuild/compare immediately before creating the Mobo order, so it
		 * must not force this shared remote cart mutation into customer checkout.
		 * Keeping the two boundaries separate prevents a transient Mobo cart/session
		 * problem from blocking WooCommerce checkout when the merchant deliberately
		 * left this optional validation disabled.
		 */
		return $this->is_enabled() && $this->is_mobo_cart_validation_enabled();
	}

	/**
	 * Master switch aware external validation flag.
	 *
	 * @return bool
	 */
	private function is_external_validation_effective() {
		return $this->is_enabled() && Mobo_Core_Settings::enabled( 'mobo_core_checkout_external_validation_enabled', '0' );
	}

	/**
	 * Whether any pre-purchase validation should run on cart/checkout.
	 *
	 * The master switch alone must not change checkout behavior. At least one
	 * concrete validation mode must also be enabled.
	 *
	 * @return bool
	 */
	private function has_active_checkout_validation_checks() {
		return $this->is_local_stock_check_effective()
			|| $this->is_mobo_cart_validation_effective()
			|| $this->is_external_validation_effective();
	}

	/**
	 * Build sanitized cart item payload and local validation errors.
	 *
	 * @param array $errors Output errors.
	 * @return array
	 */
	private function build_cart_items_payload( &$errors, $target_connection_id = 0 ) {
		$errors = is_array( $errors ) ? $errors : array();

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return array();
		}

		$cart = WC()->cart->get_cart();

		if ( ! is_array( $cart ) || empty( $cart ) ) {
			return array();
		}

		/*
		 * These rules are intentionally hard-forced for Mobo checkout safety.
		 * They are not optional UI settings anymore.
		 */
		$only_mobo_products = true;
		/* Purchase eligibility is independent from sync convergence. Identity and authoritative cart/stock validation remain fail-closed. */
		$block_incomplete   = false;
		$require_guid       = true;
		$check_stock        = $this->is_local_stock_check_effective() && ! $this->is_mobo_cart_validation_effective();

		$items = array();

		foreach ( $cart as $cart_key => $cart_item ) {
			$product = isset( $cart_item['data'] ) ? $cart_item['data'] : null;

			if ( ! $product instanceof WC_Product ) {
				$errors[] = 'یکی از آیتم‌های سبد خرید معتبر نیست. لطفاً سبد خرید را بروزرسانی کنید.';
				continue;
			}

			$product_id   = absint( $product->get_id() );
			$variation_id = absint( isset( $cart_item['variation_id'] ) ? $cart_item['variation_id'] : 0 );
			$parent_id    = absint( isset( $cart_item['product_id'] ) ? $cart_item['product_id'] : 0 );
			$quantity     = isset( $cart_item['quantity'] ) ? (float) $cart_item['quantity'] : 0;

			if ( $parent_id <= 0 ) {
				$parent_id = $product_id;
			}

			$connection_id = $this->resolve_woo_item_connection_id( $parent_id, $variation_id );
			$target_connection_id = absint( $target_connection_id );
			if ( $target_connection_id > 0 && $connection_id > 0 && $connection_id !== $target_connection_id ) {
				/* Multi-Connection validation is intentionally partitioned by durable owner. */
				continue;
			}
			$current_connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
			if ( $connection_id > 0 && $current_connection_id > 0 && $connection_id !== $current_connection_id ) {
				$errors[] = 'یکی از کالاهای سبد در حال حاضر قابل سفارش نیست. لطفاً چند دقیقه بعد دوباره تلاش کنید.';
				continue;
			}

			/* Terminal Custom Storage ownership is the authority for whether an item is
			 * Mobo-owned. Compatibility meta may expose identity values, but stale/legacy
			 * postmeta alone must never resurrect Mobo checkout ownership. */
			$is_mobo_item = $connection_id > 0;
			if ( $only_mobo_products && ! $is_mobo_item ) {
				continue;
			}

			$product_guid      = $this->get_remote_product_guid( $parent_id, $product_id );
			$variant_guid      = $this->get_variant_guid( $variation_id, $product_id );
			$portal_product_id = $this->get_portal_product_id( $parent_id, $product_id );
			$portal_variant_id = $this->get_portal_variant_id( $variation_id, $product_id );

			$name = wp_strip_all_tags( $product->get_name() );

			/* fix-checkout-1122: a missing Source identity (product_guid,
			 * variant_guid, portal_variant_id) is a catalogue/sync gap, not a reason
			 * to refuse the customer. Checkout continues; the paid order is held for
			 * review ("mobo_identity_incomplete") and re-sent automatically once a
			 * later sync completes the identity. Nothing is bought without it. */
			if ( ( $require_guid && '' === $product_guid ) || ( $require_guid && $variation_id > 0 && '' === $variant_guid ) || $portal_variant_id <= 0 ) {
				$this->debug_log( 'checkout_identity_incomplete_failed_open', array( 'productId' => $parent_id, 'variationId' => $variation_id, 'productGuid' => '' !== $product_guid, 'variantGuid' => '' !== $variant_guid, 'portalVariantId' => $portal_variant_id > 0 ) );
			}

			if ( $block_incomplete && $this->is_sync_incomplete( $parent_id, $variation_id ) ) {
				$errors[] = sprintf( 'همگام‌سازی محصول «%s» هنوز کامل نشده است. چند دقیقه بعد دوباره تلاش کنید.', $name );
			}

			if ( $this->is_apply_stuck( $parent_id, $variation_id ) ) {
				$errors[] = sprintf( 'همگام‌سازی محصول «%s» هنوز کامل نشده است. چند دقیقه بعد دوباره تلاش کنید.', $name );
			}

			if ( $check_stock ) {
				if ( ! $product->is_purchasable() ) {
					$errors[] = sprintf( 'محصول «%s» در حال حاضر قابل خرید نیست.', $name );
				}

				if ( ! $product->is_in_stock() ) {
					$errors[] = sprintf( 'محصول «%s» در حال حاضر موجود نیست.', $name );
				} elseif ( $product->managing_stock() && method_exists( $product, 'has_enough_stock' ) && ! $product->has_enough_stock( $quantity ) ) {
					$errors[] = sprintf( 'موجودی محصول «%s» برای تعداد انتخاب‌شده کافی نیست.', $name );
				}
			}

			$items[] = array(
				'cartKey'          => sanitize_text_field( (string) $cart_key ),
				'productId'        => $parent_id,
				'variationId'      => $variation_id,
				'wcProductId'      => $product_id,
				'quantity'         => $quantity,
				'sku'              => sanitize_text_field( (string) $product->get_sku() ),
				'name'             => $name,
				'productGuid'      => $product_guid,
				'variantGuid'      => $variant_guid,
				'portalProductId'  => $portal_product_id,
				'portalVariantId'  => $portal_variant_id,
				'isMoboItem'       => $is_mobo_item,
				'connectionId'     => $connection_id,
				'price'            => wc_format_decimal( $product->get_price(), wc_get_price_decimals() ),
				'stockQuantity'    => null === $product->get_stock_quantity() ? null : (float) $product->get_stock_quantity(),
				'stockStatus'      => sanitize_key( (string) $product->get_stock_status() ),
				'syncIncomplete'   => $this->is_sync_incomplete( $parent_id, $variation_id ),
			);
		}

		return $items;
	}

	/**
	 * Validate cart items against the Mobo storefront cart API.
	 *
	 * Single shared Mobo cart mode:
	 * - Do not mirror live WooCommerce cart changes.
	 * - During checkout validation, acquire a global lock.
	 * - Clear the one shared Mobo cart.
	 * - Rebuild it from the current WooCommerce cart.
	 * - Fetch a snapshot and compare variant/quantity.
	 *
	 * @param array $items Cart items.
	 * @return array Error messages.
	 */
	private function validate_mobo_cart_api( $items ) {
		$errors = array();

		if ( empty( $items ) ) {
			return $errors;
		}

		$aggregate_errors = array();
		$remote_items     = $this->aggregate_mobo_items_by_variant( $items, $aggregate_errors );
		if ( ! empty( $aggregate_errors ) ) {
			/* fix-checkout-1122: an item without a purchasable Source id cannot be
			 * checked remotely; the paid order is flagged for review instead. */
			return $this->mobo_cart_validation_failed_open( 'identity_incomplete', implode( ' | ', $aggregate_errors ) );
		}

		Mobo_Core_Settings::update( 'mobo_core_checkout_last_validation_attempt_at', time(), false );
		$this->debug_log( 'shared_cart_validation_start', array( 'itemCount' => count( $items ), 'cartUpdate' => $this->is_woocommerce_cart_update_request() ) );

		$lock = $this->acquire_mobo_cart_lock( 'checkout_validation' );

		if ( is_wp_error( $lock ) ) {
			$this->debug_log( 'shared_cart_lock_failed', array( 'error' => $lock->get_error_message() ) );
			$this->store_mobo_validation_result( false, 0, 'cart_lock_failed', $lock->get_error_message(), array() );
			return $this->mobo_cart_validation_failed_open( 'cart_lock_failed', $lock->get_error_code() );
		}

		$results = array();

		try {
			$auth = $this->ensure_mobo_authenticated( false );

			if ( is_wp_error( $auth ) ) {
				$this->debug_log( 'shared_cart_login_failed', array( 'error' => $auth->get_error_message() ) );
				$this->store_mobo_validation_result( false, 0, 'login_failed', $auth->get_error_message(), array() );
				return $this->mobo_cart_validation_failed_open( 'login_failed', $auth->get_error_code() );
			}

			$clear = $this->clear_shared_mobo_cart();

			if ( is_wp_error( $clear ) ) {
				$this->debug_log( 'shared_cart_clear_failed', array( 'error' => $clear->get_error_message() ) );
				$this->store_mobo_validation_result( false, 0, 'cart_clear_failed', $clear->get_error_message(), array() );
				return $this->mobo_cart_validation_failed_open( 'cart_clear_failed', $clear->get_error_code() );
			}

			foreach ( $remote_items as $item ) {

				$portal_variant_id = isset( $item['portalVariantId'] ) ? absint( $item['portalVariantId'] ) : 0;
				$name              = isset( $item['name'] ) ? sanitize_text_field( (string) $item['name'] ) : 'محصول';
				$quantity          = isset( $item['quantity'] ) ? (float) $item['quantity'] : 0;

				if ( $portal_variant_id <= 0 ) {
					$this->shared_mobo_cart_rebuild_ready = false;
					return $this->mobo_cart_validation_failed_open( 'identity_incomplete', 'portal_variant_id' );
				}

				$this->debug_log( 'shared_cart_add_item_start', array( 'portalVariantId' => $portal_variant_id, 'quantity' => $quantity ) );
				$response = $this->add_mobo_cart_item_by_variant( $portal_variant_id, $quantity );

				if ( $this->is_auth_error_response( $response ) ) {
					/*
					 * Never re-authenticate and retry an individual Add in-place. Authentication
					 * can switch the remote cart/session, which invalidates the preceding Clear.
					 * The next validation attempt must restart the whole Clear -> Add All flow.
					 */
					$this->shared_mobo_cart_rebuild_ready = false;
					$this->debug_log( 'shared_cart_add_auth_changed_rebuild_required', array( 'portalVariantId' => $portal_variant_id ) );
					/* The purchase itself always restarts from a full Clear -> Add All. */
					return $this->mobo_cart_validation_failed_open( 'session_changed', 'add' );
				}

				$code      = is_wp_error( $response ) ? 0 : absint( wp_remote_retrieve_response_code( $response ) );
				$add_check = $this->validate_mobo_cart_add_response( $response, $portal_variant_id, $name );
				$results[] = array(
					'portalVariantId' => $portal_variant_id,
					'quantity'        => $quantity,
					'status'          => $code,
					'error'           => is_wp_error( $add_check ) ? $add_check->get_error_message() : '',
				);

				$this->debug_log( 'shared_cart_add_item_result', array(
					'portalVariantId' => $portal_variant_id,
					'quantity'        => $quantity,
					'httpStatus'      => $code,
					'error'           => is_wp_error( $add_check ) ? $add_check->get_error_message() : '',
				) );

				if ( is_wp_error( $add_check ) ) {
					/* Only an explicit Source answer (unavailable / rejected) blocks the
					 * sale; transport errors, 5xx and unreadable answers fail open. */
					if ( ! in_array( $add_check->get_error_code(), array( 'mobo_core_mobo_cart_item_unavailable', 'mobo_core_mobo_cart_add_rejected' ), true ) ) {
						$this->shared_mobo_cart_rebuild_ready = false;
						return $this->mobo_cart_validation_failed_open( 'add_transport', $add_check->get_error_code() );
					}
					/* Shopper sees plain Persian; the Source's own text/code stays in the log. */
					$this->debug_log( 'shared_cart_add_refused', array( 'portalVariantId' => $portal_variant_id, 'code' => $add_check->get_error_code() ) );
					$errors[] = sprintf( 'کالای «%s» در حال حاضر موجود نیست یا قابل سفارش نیست. لطفاً آن را از سبد حذف کنید.', $name );
				}
			}

			if ( empty( $errors ) ) {
				/* update=true is the authoritative storefront refresh used before checkout. */
				$snapshot = $this->get_mobo_cart_snapshot_json( true );

				if ( $this->is_auth_error_response( $snapshot ) ) {
					$this->shared_mobo_cart_rebuild_ready = false;
					$this->debug_log( 'shared_cart_snapshot_auth_changed_rebuild_required', array() );
					return $this->mobo_cart_validation_failed_open( 'session_changed', 'snapshot' );
				} elseif ( is_wp_error( $snapshot ) ) {
					$this->debug_log( 'shared_cart_snapshot_failed', array( 'error' => $snapshot->get_error_message() ) );
					return $this->mobo_cart_validation_failed_open( 'snapshot_transport', $snapshot->get_error_code() );
				} else {
					$compare_errors = $this->compare_mobo_snapshot_with_items( $snapshot, $items );

					if ( ! empty( $compare_errors ) && $this->last_compare_is_shared_cart_race() ) {
						/* G11: another site on the same Source account changed the shared
						 * cart between our rebuild and the snapshot. Not the shopper's
						 * problem: never block the sale; the paid order rebuilds the cart. */
						$this->shared_mobo_cart_rebuild_ready = false;
						return $this->mobo_cart_validation_failed_open( 'shared_cart_race', implode( ',', array_unique( $this->last_compare_kinds ) ) );
					}
					if ( ! empty( $compare_errors ) ) {
						$errors = array_merge( $errors, $compare_errors );
					} else {
						/* Rebuild is complete; no later add may reuse this clear proof. */
						$this->shared_mobo_cart_rebuild_ready = false;
					}
				}
			}

			$this->store_mobo_validation_result( empty( $errors ), empty( $errors ) ? 200 : 0, 'shared_cart_validation', empty( $errors ) ? 'OK' : 'Shared Mobo cart validation failed.', $results );
			$this->debug_log( 'shared_cart_validation_finish', array( 'success' => empty( $errors ), 'errorCount' => count( $errors ), 'resultCount' => count( $results ) ) );

			if ( empty( $errors ) ) {
				Mobo_Core_Settings::update( 'mobo_core_checkout_last_validation_success_at', time(), false );
				Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_cart_success_at', time(), false );
			}

			return $errors;
		} finally {
			$this->release_mobo_cart_lock( $lock );
		}
	}

	/**
	 * fix-checkout-1122: optional pre-purchase Mobo cart validation could not
	 * reach a decision (lock busy, upgrade barrier, login/transport/timeout,
	 * session change, missing Source id). Never block the sale for that: the
	 * paid order goes through the normal submission path, which rebuilds the
	 * Source cart from scratch and re-checks stock/price before any payment.
	 *
	 * @param string $stage Stage key.
	 * @param string $detail Error code/detail (no secrets).
	 * @return array Always empty (allow).
	 */
	private function mobo_cart_validation_failed_open( $stage, $detail = '' ) {
		$stage = sanitize_key( (string) $stage );
		$this->debug_log( 'shared_cart_validation_failed_open', array( 'stage' => $stage, 'detail' => sanitize_text_field( (string) $detail ) ) );
		if ( class_exists( 'Mobo_Core_Error_Log' ) && method_exists( 'Mobo_Core_Error_Log', 'capture' ) ) {
			Mobo_Core_Error_Log::capture( 'warning', 'checkout.mobo_cart_validation_failed_open', 'Mobo cart validation could not decide; checkout continued.', array( 'stage' => $stage ) );
		}
		Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_cart_last_fail_open', array( 'at' => time(), 'stage' => $stage ), false );
		return array();
	}

	/**
	 * Acquire a global lock for the one shared Mobo cart.
	 *
	 * @param string $purpose Lock purpose.
	 * @return string|WP_Error Lock token or error.
	 */
	private function acquire_mobo_cart_lock( $purpose = 'checkout' ) {
		$started_at = time();
		$wait       = Mobo_Core_Settings::get_int( 'mobo_core_checkout_mobo_cart_lock_wait_seconds', 15, 0, 45 );
		$configured_ttl = Mobo_Core_Settings::get_int( 'mobo_core_checkout_mobo_cart_lock_ttl_seconds', 60, 15, 300 );
		/* One remote request must never outlive the lease that protects the shared cart. */
		$ttl = max( $configured_ttl, min( 600, $this->get_mobo_timeout() + 30 ) );

		/* Remove the pre-10.33.25 option lock. It is no longer authoritative. */
		delete_option( 'mobo_core_shared_mobo_cart_lock' );

		if ( ! class_exists( 'Mobo_Core_Lock' ) ) {
			return new WP_Error( 'mobo_core_shared_cart_lock_unavailable', 'Runtime lock service is unavailable.' );
		}

		do {
			$token = Mobo_Core_Lock::acquire( 'shared_mobo_cart', $ttl );
			if ( false !== $token ) {
				$this->active_mobo_cart_lock_token = sanitize_text_field( (string) $token );
				$this->active_mobo_cart_lock_ttl   = $ttl;
				/* A new lease never inherits proof that a previous rebuild started empty. */
				$this->shared_mobo_cart_rebuild_ready = false;

				/* Credential changes request a cookie reset without mutating the shared
				 * session underneath an active checkout. Apply that reset only after this
				 * request owns the same cart/session lease. */
				if ( '1' === (string) Mobo_Core_Settings::get( 'mobo_core_checkout_mobo_cookie_reset_pending', '0' ) ) {
					Mobo_Core_Settings::delete( 'mobo_core_checkout_mobo_cookie_jar' );
					/* Settings::get() replaces a null fallback with the registered default
					 * (array()), so "null !==" was always true: the reset never completed
					 * and every purchase/cart validation after a credential change was
					 * deferred as cart_lock_busy forever (found live with the Source
					 * double). Cleared means: no cookie left in the jar. */
					$jar_after_reset = Mobo_Core_Settings::get( 'mobo_core_checkout_mobo_cookie_jar', array() );
					/* A reset that keeps failing is reported (problem registry) after 30 min. */
					$reset_conn  = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
					$reset_since = 'mobo_core_checkout_mobo_cookie_reset_failing_since_' . $reset_conn;
					if ( ! empty( $jar_after_reset ) ) {
						Mobo_Core_Lock::release( 'shared_mobo_cart', $this->active_mobo_cart_lock_token );
						$this->active_mobo_cart_lock_token = '';
						$failing_since = absint( get_option( $reset_since, 0 ) );
						if ( $failing_since <= 0 ) {
							$failing_since = time();
							update_option( $reset_since, $failing_since, false );
						}
						if ( time() - $failing_since >= 1800 && class_exists( 'Mobo_Core_Problem_Report' ) ) {
							Mobo_Core_Problem_Report::record( 'source_cookie_reset_stuck', array(
								'severity'    => 'error',
								'scope'       => 'config',
								'object_type' => 'connection',
								'object_id'   => $reset_conn,
								'title'       => 'ورود دوباره به حساب منبع پس از تغییر نام کاربری/رمز انجام نمی‌شود؛ ثبت خودکار سفارش‌ها متوقف است',
								'detail'      => 'Shared Source session reset requested by a credential change keeps failing: the cookie jar could not be cleared.',
								'data'        => array( 'failingMinutes' => (int) floor( ( time() - $failing_since ) / 60 ) ),
							) );
						}
						return new WP_Error( 'mobo_core_shared_cart_cookie_reset_failed', 'Shared Mobo session reset is pending because the cookie jar could not be cleared.' );
					}
					Mobo_Core_Settings::delete( 'mobo_core_checkout_mobo_cookie_reset_pending' );
					delete_option( $reset_since );
					if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
						Mobo_Core_Problem_Report::resolve( 'source_cookie_reset_stuck', $reset_conn );
					}
				}

				$this->debug_log( 'shared_cart_lock_acquired', array( 'purpose' => $purpose, 'ttl' => $ttl, 'waited' => time() - $started_at ) );
				return $this->active_mobo_cart_lock_token;
			}

			if ( class_exists( 'Mobo_Core_Upgrade_Coordinator' ) && Mobo_Core_Upgrade_Coordinator::is_active() ) {
				return new WP_Error( 'mobo_core_shared_cart_upgrade_barrier', 'Mobo cart work is paused for plugin upgrade.' );
			}

			if ( ( time() - $started_at ) >= $wait ) {
				break;
			}
			Mobo_Core_Environment::sleep_us( 250000 );
		} while ( true );

		return new WP_Error( 'mobo_core_shared_cart_locked', 'Shared Mobo cart is locked by another checkout.' );
	}

	/**
	 * Renew the active shared-cart lease before a remote side effect.
	 *
	 * @return true|WP_Error
	 */
	private function renew_active_mobo_cart_lock() {
		if ( '' !== (string) $this->active_order_submission_lock_token ) {
			if (
				! class_exists( 'Mobo_Core_Lock' )
				|| ! Mobo_Core_Lock::renew(
					(string) $this->active_order_submission_lock_name,
					(string) $this->active_order_submission_lock_token,
					max( 60, absint( $this->active_order_submission_lock_ttl ) )
				)
			) {
				$this->debug_log( 'order_submission_lock_lost', array( 'lockName' => $this->active_order_submission_lock_name ) );
				return new WP_Error( 'mobo_core_order_submission_lock_lost', 'Order submission lock ownership was lost; remote mutation was stopped.' );
			}
		}

		$token = sanitize_text_field( (string) $this->active_mobo_cart_lock_token );
		if ( '' === $token ) {
			return true;
		}
		if ( ! class_exists( 'Mobo_Core_Lock' ) || ! Mobo_Core_Lock::renew( 'shared_mobo_cart', $token, max( 15, absint( $this->active_mobo_cart_lock_ttl ) ) ) ) {
			$this->debug_log( 'shared_cart_lock_lost', array() );
			return new WP_Error( 'mobo_core_shared_cart_lock_lost', 'Shared Mobo cart lock ownership was lost; remote cart mutation was stopped.' );
		}
		return true;
	}

	/**
	 * Release the global shared Mobo cart lock.
	 *
	 * @param string $token Lock token.
	 * @return void
	 */
	private function release_mobo_cart_lock( $token ) {
		$token = sanitize_text_field( (string) $token );
		if ( '' !== $token && class_exists( 'Mobo_Core_Lock' ) ) {
			Mobo_Core_Lock::release( 'shared_mobo_cart', $token );
		}
		if ( '' !== $this->active_mobo_cart_lock_token && hash_equals( (string) $this->active_mobo_cart_lock_token, $token ) ) {
			$this->active_mobo_cart_lock_token = '';
		}
		/* Never allow a later add to reuse clear-proof from a released lease. */
		$this->shared_mobo_cart_rebuild_ready = false;
		$this->debug_log( 'shared_cart_lock_released', array() );
	}

	/**
	 * Clear all rows from the one shared Mobo cart.
	 *
	 * @return true|WP_Error
	 */
	private function clear_shared_mobo_cart() {

		/* Clear proof is per-attempt: close the add gate until emptiness is proven. */
		$this->shared_mobo_cart_rebuild_ready = false;

		if ( ! $this->provider_uses_replace_cart_sync() ) {
			return new WP_Error( 'mobo_core_provider_cart_strategy_unsupported', 'The active Source provider does not support replace/rebuild cart synchronization.' );
		}
		$this->debug_log( 'shared_cart_clear_start', array() );

		/*
		 * The storefront cart endpoint can briefly expose the pre-DELETE snapshot
		 * unless it is explicitly refreshed with update=true. Older builds verified
		 * deletion through update=false and could therefore block checkout even after
		 * Mobo had already accepted the DELETE. Keep the safety invariant (the remote
		 * cart must be proven empty), but converge through a few bounded authoritative
		 * passes instead of treating a transient/stale read as permanent failure.
		 */
		$max_passes    = 3;
		$deleted_count = 0;

		for ( $pass = 1; $pass <= $max_passes; $pass++ ) {
			$snapshot = $this->get_mobo_cart_snapshot_json( true );

			if ( $this->is_auth_error_response( $snapshot ) ) {
				$auth = $this->ensure_mobo_authenticated( true );
				if ( is_wp_error( $auth ) ) {
					return $auth;
				}
				$snapshot = $this->get_mobo_cart_snapshot_json( true );
			}
			if ( $this->is_auth_error_response( $snapshot ) ) {
				return new WP_Error( 'mobo_core_shared_cart_verify_auth_failed', 'احراز هویت ' . self::source_brand( 0 ) . ' هنگام آماده‌سازی سبد معتبر نبود؛ خرید متوقف شد.' );
			}
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}

			$items = $this->parse_mobo_snapshot_items( $snapshot );
			$this->debug_log( 'shared_cart_clear_pass', array( 'pass' => $pass, 'itemCount' => count( $items ) ) );

			if ( empty( $items ) ) {
				$this->set_mobo_cart_item_map( array() );
				$this->shared_mobo_cart_rebuild_ready = true;
				$this->debug_log( 'shared_cart_clear_finish', array( 'deletedCount' => $deleted_count, 'passes' => $pass ) );
				return true;
			}

			foreach ( $items as $item ) {
				$cart_item_id = isset( $item['cartItemId'] ) ? absint( $item['cartItemId'] ) : 0;
				$variant_id   = isset( $item['portalVariantId'] ) ? absint( $item['portalVariantId'] ) : 0;

				/* A malformed stale row is removable only when its cart-row ID is valid. */
				if ( $cart_item_id <= 0 ) {
					return new WP_Error( 'mobo_core_shared_cart_malformed_item', 'سبد ' . self::source_brand( 0 ) . ' یک آیتم بدون شناسه معتبر Cart دارد و پاک‌سازی امن آن ممکن نیست.' );
				}

				$this->debug_log( 'shared_cart_delete_existing', array( 'pass' => $pass, 'cartItemId' => $cart_item_id, 'portalVariantId' => $variant_id, 'schemaValid' => ! empty( $item['schemaValid'] ) ) );
				$clear_path = $this->get_provider_endpoint( 'cart_clear_item', array( 'cart_item_id' => $cart_item_id ) );
				if ( '' === $clear_path ) { return new WP_Error( 'mobo_core_provider_cart_clear_unsupported', 'The active Source provider cannot clear the remote cart safely.' ); }
				$response = $this->mobo_request( 'DELETE', $clear_path, null );

				if ( $this->is_auth_error_response( $response ) ) {
					$auth = $this->ensure_mobo_authenticated( true );
					if ( is_wp_error( $auth ) ) {
						return $auth;
					}
					$response = $this->mobo_request( 'DELETE', $clear_path, null );
				}

				if ( is_wp_error( $response ) ) {
					/* A transport failure after DELETE is ambiguous: the request may have
					 * reached Mobo. Do not fail yet; the authoritative pass below decides
					 * whether this row really survived. */
					$this->debug_log( 'shared_cart_delete_ambiguous', array( 'pass' => $pass, 'cartItemId' => $cart_item_id, 'error' => $response->get_error_message() ) );
					continue;
				}

				$code = absint( wp_remote_retrieve_response_code( $response ) );
				if ( $code >= 200 && $code < 300 ) {
					$deleted_count++;
					continue;
				}

				/* 404/410 are idempotent-delete outcomes. Other HTTP failures are also
				 * resolved by the next authoritative snapshot: if the row disappeared,
				 * checkout may safely continue; if it remains, the next pass retries it. */
				$this->debug_log( 'shared_cart_delete_http_ambiguous', array( 'pass' => $pass, 'cartItemId' => $cart_item_id, 'httpStatus' => $code ) );
			}

			/* Do not verify through update=false: that can be a stale pre-DELETE view. */
			$verify = $this->get_mobo_cart_snapshot_json( true );
			if ( $this->is_auth_error_response( $verify ) ) {
				$auth = $this->ensure_mobo_authenticated( true );
				if ( is_wp_error( $auth ) ) {
					return $auth;
				}
				$verify = $this->get_mobo_cart_snapshot_json( true );
			}
			if ( $this->is_auth_error_response( $verify ) ) {
				return new WP_Error( 'mobo_core_shared_cart_verify_auth_failed', 'احراز هویت ' . self::source_brand( 0 ) . ' هنگام تأیید خالی بودن سبد معتبر نبود؛ خرید متوقف شد.' );
			}
			if ( is_wp_error( $verify ) ) {
				return $verify;
			}

			$leftovers = $this->parse_mobo_snapshot_items( $verify );
			if ( empty( $leftovers ) ) {
				$this->set_mobo_cart_item_map( array() );
				$this->shared_mobo_cart_rebuild_ready = true;
				$this->debug_log( 'shared_cart_clear_finish', array( 'deletedCount' => $deleted_count, 'passes' => $pass ) );
				return true;
			}

			$this->debug_log( 'shared_cart_clear_retry', array( 'pass' => $pass, 'leftoverCount' => count( $leftovers ) ) );

			/* Give an eventually-consistent remote cart a short bounded window to
			 * publish the DELETE before the next authoritative pass. Worst-case
			 * added latency is 450ms and is used only when rows still appear. */
			if ( $pass < $max_passes && function_exists( 'usleep' ) ) {
				usleep( 150000 * $pass );
			}
		}

		return new WP_Error(
			'mobo_core_shared_cart_not_empty_after_clear',
			'سبد مشترک ' . self::source_brand( 0 ) . ' بعد از چند تلاش و بروزرسانی مستقیم هنوز خالی نیست؛ خرید برای جلوگیری از اضافه‌شدن آیتم ناخواسته متوقف شد.'
		);
	}

	/**
	 * Add one MoboCore variant to the shared Mobo cart.
	 *
	 * @param int   $portal_variant_id MoboCore variant ID.
	 * @param float         $quantity Quantity.
	 * @param WC_Order|null $order Optional order for durable request logging.
	 * @return array|WP_Error
	 */
	private function add_mobo_cart_item_by_variant( $portal_variant_id, $quantity, $order = null ) {

		$portal_variant_id = absint( $portal_variant_id );
		$quantity          = max( 0, (float) $quantity );

		if ( $portal_variant_id <= 0 ) {
			return new WP_Error( 'mobo_core_invalid_portal_variant_id', 'Invalid portal_variant_id.' );
		}

		/*
		 * Deterministic replace/rebuild invariant: no POST /cart is legal until the
		 * current shared-cart lease has read the authoritative remote cart, removed
		 * every existing row and proven it empty. This makes Clear -> Add All a
		 * runtime rule instead of only a call-site convention.
		 */
		if ( ! $this->shared_mobo_cart_rebuild_ready || '' === sanitize_text_field( (string) $this->active_mobo_cart_lock_token ) ) {
			return new WP_Error(
				'mobo_core_shared_cart_clear_required_before_add',
				'Remote cart add was blocked because the cart was not proven empty under the active shared-cart lock.'
			);
		}

		$provider = $this->get_mobo_provider();
		$path = $this->get_provider_endpoint( 'cart_add' );
		if ( ! $provider instanceof Mobo_Core_Provider_Interface || '' === $path ) {
			return new WP_Error( 'mobo_core_provider_cart_add_unsupported', 'The active Source provider does not support cart rebuild.' );
		}

		$payload  = $provider->build_cart_add_payload( $portal_variant_id, $quantity );
		$response = $this->mobo_request( 'POST', $path, $payload );

		/*
		 * Cart Add intentionally bypasses order_mobo_request()'s generic auth retry.
		 * Re-authentication may bind a different remote cart, so only a complete
		 * rebuild beginning with clear_shared_mobo_cart() may retry this mutation.
		 */
		if ( $order instanceof WC_Order ) {
			$this->append_order_log( $order, 'cart_add_item', array(
				'method'     => 'POST',
				'path'       => $this->sanitize_mobo_log_path( $path ),
				'httpStatus' => is_wp_error( $response ) ? 0 : absint( wp_remote_retrieve_response_code( $response ) ),
				'cookieJar'  => $this->mask_cookie_jar( $this->get_mobo_cookie_jar() ),
				'payload'    => $this->sanitize_order_log_value( $payload ),
				'response'   => is_wp_error( $response ) ? array( 'error' => $response->get_error_message() ) : $this->sanitize_order_response_body( wp_remote_retrieve_body( $response ) ),
			) );
		}

		return $response;
	}

	/**
	 * Fetch and decode the shared Mobo cart snapshot.
	 *
	 * @return array|WP_Error
	 */

	/**
	 * Validate the semantic result of POST /cart, not only HTTP 200.
	 *
	 * @param array|WP_Error $response HTTP response.
	 * @param int            $portal_variant_id Requested variant.
	 * @param string         $name Product name.
	 * @return true|WP_Error
	 */
	private function validate_mobo_cart_add_response( $response, $portal_variant_id, $name = '' ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = absint( wp_remote_retrieve_response_code( $response ) );
		$name = sanitize_text_field( (string) $name );

		if ( 400 === $code ) {
			return new WP_Error(
				'mobo_core_mobo_cart_item_unavailable',
				sprintf( 'آیتم «%s» در سایت ناموجود است.', '' !== $name ? $name : (string) absint( $portal_variant_id ) )
			);
		}

		if ( 200 !== $code ) {
			return new WP_Error(
				'mobo_core_mobo_cart_add_http_failed',
				sprintf( 'آیتم «%1$s» در سبد %3$s ثبت نشد. HTTP %2$d', '' !== $name ? $name : (string) absint( $portal_variant_id ), $code, self::source_brand( 0 ) )
			);
		}

		$raw = trim( (string) wp_remote_retrieve_body( $response ) );

		if ( '' === $raw ) {
			return true;
		}

		$json = json_decode( $raw, true );

		if ( ! is_array( $json ) ) {
			return new WP_Error( 'mobo_core_mobo_cart_add_invalid_json', 'پاسخ افزودن محصول به سبد ' . self::source_brand( 0 ) . ' JSON معتبر نبود.' );
		}

		if ( array_key_exists( 'success', $json ) && ! $this->to_bool( $json['success'] ) ) {
			$message = $this->first_non_empty_scalar(
				array(
					isset( $json['description'] ) ? $json['description'] : '',
					isset( $json['message'] ) ? $json['message'] : '',
					self::source_brand( 0 ) . ' افزودن محصول به سبد را رد کرد.',
				)
			);
			return new WP_Error( 'mobo_core_mobo_cart_add_rejected', sanitize_text_field( $message ) );
		}

		$returned_variant_id = 0;
		if ( isset( $json['product']['variant'] ) && is_array( $json['product']['variant'] ) && array_key_exists( 'id', $json['product']['variant'] ) ) {
			$returned_variant_id = $this->parse_positive_integer_id( $json['product']['variant']['id'] );
			if ( $returned_variant_id <= 0 ) {
				return new WP_Error( 'mobo_core_mobo_cart_add_invalid_variant_id', 'پاسخ افزودن محصول به سبد ' . self::source_brand( 0 ) . ' شناسه Variant معتبر نداشت.' );
			}
		}

		if ( $returned_variant_id > 0 && $returned_variant_id !== absint( $portal_variant_id ) ) {
			return new WP_Error( 'mobo_core_mobo_cart_add_variant_mismatch', 'شناسه Variant برگشتی ' . self::source_brand( 0 ) . ' با محصول درخواستی برابر نیست.' );
		}

		return true;
	}

	private function first_non_empty_scalar( $values ) {
		foreach ( (array) $values as $value ) {
			if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				return (string) $value;
			}
		}
		return '';
	}

	/**
	 * Parse a remote identifier without PHP's permissive numeric coercion.
	 * Accept JSON integers or digit-only decimal strings that fit in PHP_INT_MAX.
	 * Floats (including scientific-notation JSON), mixed strings, and overflow fail closed.
	 *
	 * @param mixed $value Remote identifier.
	 * @return int
	 */
	private function parse_positive_integer_id( $value ) {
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

	private function get_mobo_cart_snapshot_json( $update = false ) {
		$response = $this->refresh_mobo_cart_snapshot( $update );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( $this->is_auth_error_response( $response ) ) {
			return $response;
		}

		$raw  = (string) wp_remote_retrieve_body( $response );
		$json = json_decode( $raw, true );

		return $this->normalize_mobo_cart_snapshot_json( $json );
	}

	/**
	 * Normalize the storefront cart snapshot schema without weakening validation.
	 *
	 * Mobo currently serializes an empty cart as `cart: null` on some responses,
	 * while a populated cart is an object containing `items`. Treat only explicit
	 * empty representations as an empty items array. Missing cart keys and malformed
	 * non-empty structures still fail closed.
	 *
	 * @param mixed $json Decoded response body.
	 * @return array|WP_Error
	 */
	private function normalize_mobo_cart_snapshot_json( $json ) {
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'mobo_core_mobo_cart_snapshot_json_error', 'Mobo cart snapshot response was not valid JSON.' );
		}

		if ( ! array_key_exists( 'cart', $json ) ) {
			return new WP_Error( 'mobo_core_mobo_cart_snapshot_schema_error', 'Mobo cart snapshot did not contain a cart field.' );
		}

		/* An explicitly null/empty cart is the storefront API representation of an
		 * empty basket. This is materially different from a missing cart key. */
		if ( null === $json['cart'] || ( is_array( $json['cart'] ) && empty( $json['cart'] ) ) ) {
			$this->debug_log( 'snapshot_empty_schema_normalized', array(
				'shape' => null === $json['cart'] ? 'cart_null' : 'cart_empty',
			) );
			$json['cart'] = array( 'items' => array() );
			return $json;
		}

		if ( ! is_array( $json['cart'] ) ) {
			return new WP_Error( 'mobo_core_mobo_cart_snapshot_schema_error', 'Mobo cart snapshot did not contain a valid cart object.' );
		}

		if ( ! array_key_exists( 'items', $json['cart'] ) ) {
			return new WP_Error( 'mobo_core_mobo_cart_snapshot_schema_error', 'Mobo cart snapshot did not contain an items field.' );
		}

		if ( null === $json['cart']['items'] ) {
			$this->debug_log( 'snapshot_empty_schema_normalized', array( 'shape' => 'items_null' ) );
			$json['cart']['items'] = array();
		}

		if ( ! is_array( $json['cart']['items'] ) ) {
			return new WP_Error( 'mobo_core_mobo_cart_snapshot_schema_error', 'Mobo cart snapshot did not contain a valid items array.' );
		}

		return $json;
	}

	/**
	 * Parse Mobo cart snapshot items to a compact structure.
	 *
	 * @param array $json Snapshot JSON.
	 * @return array
	 */
	private function parse_mobo_snapshot_items( $json ) {
		$out   = array();
		$items = array();

		if ( isset( $json['cart']['items'] ) && is_array( $json['cart']['items'] ) ) {
			$items = $json['cart']['items'];
		}

		foreach ( $items as $cart_item ) {
			if ( ! is_array( $cart_item ) ) {
				/* Preserve malformed rows as invalid entries. Callers must fail closed
				 * instead of mistaking a partially unreadable remote cart for an empty one. */
				$out[] = array(
					'cartItemId'      => 0,
					'portalVariantId' => 0,
					'quantity'        => 0.0,
					'min'             => null,
					'max'             => null,
					'status'          => array(),
					'schemaValid'     => false,
				);
				continue;
			}

			$schema_valid = true;
			$cart_item_id = array_key_exists( 'id', $cart_item ) ? $this->parse_positive_integer_id( $cart_item['id'] ) : 0;
			if ( $cart_item_id <= 0 ) {
				$schema_valid = false;
			}

			$variant_id = 0;
			$status     = array();
			$variant    = array();
			if ( isset( $cart_item['product'] ) && is_array( $cart_item['product'] ) && isset( $cart_item['product']['variant'] ) && is_array( $cart_item['product']['variant'] ) ) {
				$variant = $cart_item['product']['variant'];
				$variant_id = array_key_exists( 'id', $variant ) ? $this->parse_positive_integer_id( $variant['id'] ) : 0;
				if ( $variant_id <= 0 ) {
					$schema_valid = false;
				}
			} else {
				$schema_valid = false;
			}

			$quantity = 0.0;
			if ( isset( $cart_item['quantity'] ) && is_scalar( $cart_item['quantity'] ) && is_numeric( $cart_item['quantity'] ) ) {
				$quantity = (float) $cart_item['quantity'];
				if ( ! is_finite( $quantity ) || $quantity < 0 ) {
					$schema_valid = false;
					$quantity = 0.0;
				}
			} else {
				$schema_valid = false;
			}

			$minimum = null;
			if ( array_key_exists( 'min', $variant ) && null !== $variant['min'] ) {
				if ( is_scalar( $variant['min'] ) && is_numeric( $variant['min'] ) ) {
					$minimum = (float) $variant['min'];
					if ( ! is_finite( $minimum ) || $minimum < 0 ) {
						$schema_valid = false;
						$minimum = null;
					}
				} else {
					$schema_valid = false;
				}
			}

			$maximum = null;
			if ( array_key_exists( 'max', $variant ) && null !== $variant['max'] ) {
				if ( is_scalar( $variant['max'] ) && is_numeric( $variant['max'] ) ) {
					$maximum = (float) $variant['max'];
					if ( ! is_finite( $maximum ) || $maximum < 0 ) {
						$schema_valid = false;
						$maximum = null;
					}
				} else {
					$schema_valid = false;
				}
			}

			if ( array_key_exists( 'status', $variant ) ) {
				if ( ! is_array( $variant['status'] ) ) {
					$schema_valid = false;
				} else {
					foreach ( $variant['status'] as $status_value ) {
						if ( ! is_scalar( $status_value ) ) {
							$schema_valid = false;
							continue;
						}
						$status[] = sanitize_key( (string) $status_value );
					}
				}
			}

			if ( $cart_item_id <= 0 || $variant_id <= 0 ) {
				$schema_valid = false;
			}

			$out[] = array(
				'cartItemId'      => $cart_item_id,
				'portalVariantId' => $variant_id,
				'quantity'        => $quantity,
				'min'             => $minimum,
				'max'             => $maximum,
				'status'          => $status,
				'schemaValid'     => $schema_valid,
			);
		}

		return $out;
	}

	/**
	 * Compare the rebuilt Mobo cart snapshot against WooCommerce cart items.
	 *
	 * @param array $snapshot Snapshot JSON.
	 * @param array $items Woo items.
	 * @return array Error messages.
	 */
	private function compare_mobo_snapshot_with_items( $snapshot, $items ) {
		$errors   = array();
		$this->last_compare_kinds = array();
		$remote   = array();
		$parsed   = $this->parse_mobo_snapshot_items( $snapshot );
		$expected = array();
		$names    = array();

		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( empty( $item['isMoboItem'] ) ) {
				continue;
			}
			$variant_id = absint( isset( $item['portalVariantId'] ) ? $item['portalVariantId'] : 0 );
			$quantity   = isset( $item['quantity'] ) ? (float) $item['quantity'] : 0.0;
			if ( $variant_id <= 0 ) {
				continue;
			}
			$key = (string) $variant_id;
			$expected[ $key ] = isset( $expected[ $key ] ) ? $expected[ $key ] + $quantity : $quantity;
			if ( ! isset( $names[ $key ] ) ) {
				$names[ $key ] = isset( $item['name'] ) ? sanitize_text_field( (string) $item['name'] ) : 'محصول';
			}
		}

		foreach ( $parsed as $row ) {
			$variant_id = isset( $row['portalVariantId'] ) ? absint( $row['portalVariantId'] ) : 0;
			$cart_id    = isset( $row['cartItemId'] ) ? absint( $row['cartItemId'] ) : 0;
			if ( empty( $row['schemaValid'] ) || $variant_id <= 0 || $cart_id <= 0 ) {
				$this->last_compare_kinds[] = 'schema';
				$errors[] = 'سبد منبع یک آیتم ناشناخته یا ناقص دارد؛ خرید برای جلوگیری از ارسال آیتم اشتباه متوقف شد.';
				continue;
			}
			$key = (string) $variant_id;
			if ( ! isset( $expected[ $key ] ) ) {
				$this->last_compare_kinds[] = 'extra';
				$errors[] = 'سبد منبع حاوی آیتمی است که در سبد WooCommerce این سفارش وجود ندارد (Variant #' . $variant_id . ').';
				continue;
			}

			/* Validate every duplicate row independently. Keeping only the first row's
			 * status used to let a later unavailable/malformed state disappear during
			 * aggregation. */
			$row_status = isset( $row['status'] ) && is_array( $row['status'] ) ? $row['status'] : array();
			if ( ! empty( $row_status ) && ! in_array( 'approved', $row_status, true ) ) {
				$this->last_compare_kinds[] = 'status';
				$errors[] = 'یکی از ردیف‌های Variant #' . $variant_id . ' در سبد منبع وضعیت قابل تأیید ندارد.';
			}

			if ( ! isset( $remote[ $key ] ) ) {
				$remote[ $key ] = $row;
				$remote[ $key ]['quantity'] = isset( $row['quantity'] ) ? (float) $row['quantity'] : 0.0;
			} else {
				/* If Mobo returns duplicate rows for one variant, compare the total and
				 * retain the strictest usable bounds from every row. */
				$remote[ $key ]['quantity'] += isset( $row['quantity'] ) ? (float) $row['quantity'] : 0.0;
				$remote[ $key ]['duplicateRows'] = absint( isset( $remote[ $key ]['duplicateRows'] ) ? $remote[ $key ]['duplicateRows'] : 1 ) + 1;

				$row_min = isset( $row['min'] ) && null !== $row['min'] ? (float) $row['min'] : null;
				$old_min = isset( $remote[ $key ]['min'] ) && null !== $remote[ $key ]['min'] ? (float) $remote[ $key ]['min'] : null;
				if ( null !== $row_min ) {
					$remote[ $key ]['min'] = null === $old_min ? $row_min : max( $old_min, $row_min );
				}

				$row_max = isset( $row['max'] ) && null !== $row['max'] ? (float) $row['max'] : null;
				$old_max = isset( $remote[ $key ]['max'] ) && null !== $remote[ $key ]['max'] ? (float) $remote[ $key ]['max'] : null;
				if ( null !== $row_max && $row_max > 0 ) {
					$remote[ $key ]['max'] = null === $old_max || $old_max <= 0 ? $row_max : min( $old_max, $row_max );
				}
			}
		}

		foreach ( $expected as $key => $expected_qty ) {
			$name = isset( $names[ $key ] ) ? $names[ $key ] : 'محصول';
			if ( ! isset( $remote[ $key ] ) ) {
				$this->last_compare_kinds[] = 'missing';
				$errors[] = sprintf( 'محصول «%s» بعد از آماده‌سازی در سبد منبع پیدا نشد.', $name );
				continue;
			}

			$remote_qty = isset( $remote[ $key ]['quantity'] ) ? (float) $remote[ $key ]['quantity'] : 0.0;
			if ( abs( $remote_qty - (float) $expected_qty ) > 0.0001 ) {
				$this->last_compare_kinds[] = $remote_qty > (float) $expected_qty ? 'quantity_extra' : 'quantity_short';
				$errors[] = sprintf( 'تعداد محصول «%s» در سبد منبع با سبد سایت برابر نیست. تعداد درخواستی: %s، تعداد منبع: %s', $name, wc_format_decimal( $expected_qty ), wc_format_decimal( $remote_qty ) );
			}

			$status = isset( $remote[ $key ]['status'] ) && is_array( $remote[ $key ]['status'] ) ? $remote[ $key ]['status'] : array();
			if ( ! empty( $status ) && ! in_array( 'approved', $status, true ) ) {
				$this->last_compare_kinds[] = 'status';
				$errors[] = sprintf( 'محصول «%s» در منبع وضعیت قابل تایید ندارد.', $name );
			}
			$minimum = isset( $remote[ $key ]['min'] ) && null !== $remote[ $key ]['min'] ? (float) $remote[ $key ]['min'] : null;
			$maximum = isset( $remote[ $key ]['max'] ) && null !== $remote[ $key ]['max'] ? (float) $remote[ $key ]['max'] : null;
			if ( null !== $minimum && $minimum > 0 && (float) $expected_qty < $minimum ) {
				$this->last_compare_kinds[] = 'bounds';
				$errors[] = sprintf( 'حداقل تعداد قابل خرید محصول «%s» در منبع %s است.', $name, wc_format_decimal( $minimum ) );
			}
			if ( null !== $maximum && $maximum > 0 && (float) $expected_qty > $maximum ) {
				$this->last_compare_kinds[] = 'bounds';
				$errors[] = sprintf( 'حداکثر تعداد قابل خرید محصول «%s» در منبع %s است.', $name, wc_format_decimal( $maximum ) );
			}
		}

		$this->debug_log( 'shared_cart_snapshot_compared', array( 'expected' => $expected, 'remoteCount' => count( $remote ), 'parsedRows' => count( $parsed ), 'errorCount' => count( $errors ) ) );
		return array_values( array_unique( $errors ) );
	}

		/**
	 * Ensure Mobo session is authenticated.
	 *
	 * @param bool $force Force login.
	 * @return true|WP_Error
	 */
	private function ensure_mobo_authenticated( $force = false ) {

		$route = $this->fresh_checkout_route_preflight();
		if ( is_wp_error( $route ) ) { return $route; }
		if ( '' === $this->get_mobo_site_url() ) {
			return new WP_Error( 'mobo_core_source_checkout_unavailable', 'The active Mobo source does not define a checkout storefront URL.' );
		}
		$username = trim( (string) Mobo_Core_Settings::get( 'mobo_core_checkout_mobo_username', '' ) );
		$password = (string) Mobo_Core_Settings::get( 'mobo_core_checkout_mobo_password', '' );

		if ( '' === $username || '' === $password ) {
			return new WP_Error( 'mobo_core_mobo_credentials_missing', 'Mobo username or password is missing.' );
		}

		$provider = $this->get_mobo_provider();
		if ( ! $provider instanceof Mobo_Core_Provider_Interface ) {
			return new WP_Error( 'mobo_core_provider_unavailable', 'No supported provider is bound to the active Connection Source.' );
		}
		$preflight_path = $this->get_provider_endpoint( 'auth_preflight' );
		$login_path = $this->get_provider_endpoint( 'auth_login' );
		$auth_cookie_name = sanitize_key( (string) $provider->get_auth_cookie_name() );
		if ( '' === $preflight_path || '' === $login_path || '' === $auth_cookie_name ) {
			return new WP_Error( 'mobo_core_provider_auth_unsupported', 'The active Source provider does not support storefront authentication.' );
		}

		$jar = $this->get_mobo_cookie_jar();
		if ( ! $force && ! empty( $jar[ $auth_cookie_name ] ) ) {
			$this->debug_log( 'login_reuse_cookie', array( 'provider' => $provider->get_key(), 'cookieJar' => $this->mask_cookie_jar( $jar ) ) );
			return true;
		}

		$jar = array();
		$this->debug_log( 'login_start', array( 'force' => $force, 'username' => $username, 'provider' => $provider->get_key() ) );

		$lease = $this->renew_active_mobo_cart_lock();
		if ( is_wp_error( $lease ) ) {
			return $lease;
		}

		$route = $this->fresh_checkout_route_preflight();
		if ( is_wp_error( $route ) ) { return $route; }
		$dependency_check = class_exists( 'Mobo_Core_Network_Resilience' ) ? Mobo_Core_Network_Resilience::before_request( 'provider_storefront' ) : true;
		if ( is_wp_error( $dependency_check ) ) { return $dependency_check; }
		$pre = $this->production_candidate_transport(
			'GET',
			$this->mobo_url( $preflight_path ),
			array(
				'timeout'     => $this->get_mobo_timeout(),
				'redirection' => 3,
				'sslverify'   => (bool) apply_filters( 'mobo_core_http_sslverify', true, 'checkout_validator' ),
				'headers'     => array(
					'Accept'     => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
					'User-Agent' => 'MoboCore-CheckoutValidator/' . ( defined( 'MOBO_CORE_VERSION' ) ? MOBO_CORE_VERSION : '1.0' ),
				),
			)
		);

		if ( is_wp_error( $pre ) && class_exists( 'Mobo_Core_Network_Resilience' ) ) {
			Mobo_Core_Network_Resilience::record_failure( 'provider_storefront', Mobo_Core_Network_Resilience::classify_transport_error( $pre ) );
		} elseif ( ! is_wp_error( $pre ) ) {
			$pre_code = absint( wp_remote_retrieve_response_code( $pre ) );
			if ( $pre_code >= 400 ) {
				$this->record_storefront_http_status( $pre_code, (string) wp_remote_retrieve_header( $pre, 'retry-after' ) );
			}
			$jar = $this->merge_cookie_jar_from_response( $jar, $pre );
		}

		$lease = $this->renew_active_mobo_cart_lock();
		if ( is_wp_error( $lease ) ) {
			return $lease;
		}

		$route = $this->fresh_checkout_route_preflight();
		if ( is_wp_error( $route ) ) { return $route; }
		$dependency_check = class_exists( 'Mobo_Core_Network_Resilience' ) ? Mobo_Core_Network_Resilience::before_request( 'provider_storefront' ) : true;
		if ( is_wp_error( $dependency_check ) ) { return $dependency_check; }
		$response = $this->production_candidate_transport(
			'POST',
			$this->mobo_url( $login_path ),
			array(
				'timeout'     => $this->get_mobo_timeout(),
				'redirection' => 0,
				'sslverify'   => (bool) apply_filters( 'mobo_core_http_sslverify', true, 'checkout_validator' ),
				'headers'     => array(
					'Accept'       => 'application/json, text/plain, */*',
					'Content-Type' => 'application/json; charset=utf-8',
					'Origin'       => untrailingslashit( $this->get_mobo_site_url() ),
					'Referer'      => trailingslashit( $this->get_mobo_site_url() ) . ltrim( $preflight_path, '/' ),
					'User-Agent'   => 'MoboCore-CheckoutValidator/' . ( defined( 'MOBO_CORE_VERSION' ) ? MOBO_CORE_VERSION : '1.0' ),
					'Cookie'       => $this->cookie_header( $jar ),
				),
				'body'        => wp_json_encode(
					$provider->build_login_payload( $username, $password ),
					JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->debug_log( 'login_wp_error', array( 'errorCode' => sanitize_key( (string) $response->get_error_code() ) ) );
			if ( class_exists( 'Mobo_Core_Network_Resilience' ) ) {
				$failure = Mobo_Core_Network_Resilience::classify_transport_error( $response );
				Mobo_Core_Network_Resilience::record_failure( 'provider_storefront', $failure );
				return Mobo_Core_Network_Resilience::to_wp_error( 'mobo_core_mobo_login_transport_error', 'Mobo storefront authentication transport failed.', $failure, array( 'requestMayHaveReachedServer' => true ) );
			}
			return new WP_Error( 'mobo_core_mobo_login_transport_error', 'Mobo storefront authentication transport failed.', array( 'transportCode' => sanitize_key( (string) $response->get_error_code() ), 'requestMayHaveReachedServer' => true ) );
		}

		$code = absint( wp_remote_retrieve_response_code( $response ) );

		if ( $code < 200 || $code >= 300 ) {
			$this->debug_log( 'login_http_error', array( 'httpStatus' => $code ) );
			if ( class_exists( 'Mobo_Core_Network_Resilience' ) ) {
				$failure = Mobo_Core_Network_Resilience::classify_http_status( $code, (string) wp_remote_retrieve_header( $response, 'retry-after' ) );
				Mobo_Core_Network_Resilience::record_failure( 'provider_storefront', $failure );
				return Mobo_Core_Network_Resilience::to_wp_error( 'mobo_core_mobo_login_http_error', 'Mobo storefront authentication was rejected.', $failure, array( 'requestMayHaveReachedServer' => true ) );
			}
			return new WP_Error( 'mobo_core_mobo_login_http_error', 'Mobo login failed with HTTP status ' . $code );
		}
		if ( class_exists( 'Mobo_Core_Network_Resilience' ) ) { Mobo_Core_Network_Resilience::record_success( 'provider_storefront' ); }

		$jar = $this->merge_cookie_jar_from_response( $jar, $response );

		if ( empty( $jar[ $auth_cookie_name ] ) ) {
			$this->debug_log( 'login_missing_userauth', array( 'cookieJar' => $this->mask_cookie_jar( $jar ) ) );
			return new WP_Error( 'mobo_core_mobo_login_missing_cookie', 'Mobo login response did not return userauth cookie.' );
		}

		if ( ! $this->set_mobo_cookie_jar( $jar ) ) {
			return new WP_Error( 'mobo_core_mobo_cookie_persist_failed', 'Mobo login succeeded but the shared session cookie could not be persisted locally.' );
		}
		$this->debug_log( 'login_success', array( 'httpStatus' => $code, 'cookieJar' => $this->mask_cookie_jar( $jar ) ) );
		Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_login_success_at', time(), false );

		return true;
	}

	/**
	 * Make an authenticated Mobo API request.
	 *
	 * Cookies returned by Mobo, including cart/userauth, are merged back into the
	 * plugin cookie jar so later calls stay in the same storefront session.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path Path.
	 * @param array|null $payload JSON payload. Null means no request body, used for GET.
	 * @return array|WP_Error
	 */
	private function mobo_request( $method, $path, $payload = array() ) {

		$path = (string) $path;
		if ( '' === trim( $path ) ) {
			return new WP_Error( 'mobo_core_provider_operation_unsupported', 'The active Source provider does not expose the requested remote operation.' );
		}
		if ( '' === $this->get_mobo_site_url() ) {
			return new WP_Error( 'mobo_core_source_checkout_unavailable', 'The active Mobo source does not define a checkout storefront URL.' );
		}
		$lease = $this->renew_active_mobo_cart_lock();
		if ( is_wp_error( $lease ) ) {
			return $lease;
		}
		/* The order lock is not a provisioning lock. Re-read the actual route
		 * before every outbound request: a request-local cached row could otherwise
		 * combine a cart prepared for Source A with a new Source B's wallet route. */
		$route = $this->fresh_checkout_route_preflight();
		if ( is_wp_error( $route ) ) { return $route; }

		$jar     = $this->get_mobo_cookie_jar();
		$cart_page_path = $this->get_provider_endpoint( 'cart_page' );
		$headers = array(
			'Accept'     => 'application/json, text/plain, */*',
			'Origin'     => untrailingslashit( $this->get_mobo_site_url() ),
			'Referer'    => trailingslashit( $this->get_mobo_site_url() ) . ltrim( '' !== $cart_page_path ? $cart_page_path : '/', '/' ),
			'User-Agent' => 'MoboCore-CheckoutValidator/' . ( defined( 'MOBO_CORE_VERSION' ) ? MOBO_CORE_VERSION : '1.0' ),
			'Cookie'     => $this->cookie_header( $jar ),
		);

		$args = array(
			'method'      => strtoupper( (string) $method ),
			'timeout'     => $this->get_mobo_timeout(),
			'redirection' => 0,
			'sslverify'   => (bool) apply_filters( 'mobo_core_http_sslverify', true, 'checkout_validator' ),
			'headers'     => $headers,
		);

		if ( null !== $payload ) {
			$body = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

			if ( false === $body ) {
				return new WP_Error( 'mobo_core_mobo_json_error', 'Could not encode Mobo request payload.' );
			}

			$args['headers']['Content-Type'] = 'application/json; charset=utf-8';
			$args['body']                    = $body;
		}

		$this->debug_log( 'api_request', array( 'method' => strtoupper( (string) $method ), 'path' => $this->sanitize_mobo_log_path( $path ), 'payload' => $this->sanitize_debug_payload( $payload ), 'cookieJar' => $this->mask_cookie_jar( $jar ) ) );

		/* Keep the pre-send fence as close to the transport as possible. */
		$route = $this->fresh_checkout_route_preflight();
		if ( is_wp_error( $route ) ) { return $route; }
		/* Live money-path finding: the one positive-only reconciliation read right
		 * after an ambiguous Checkout/Wallet answer must not be refused by the
		 * circuit that very timeout opened (a 2xx closes it again). */
		$dependency_check = ( $this->reconcile_read_bypass && 'GET' === strtoupper( (string) $method ) )
			? true
			: ( class_exists( 'Mobo_Core_Network_Resilience' ) ? Mobo_Core_Network_Resilience::before_request( 'provider_storefront' ) : true );
		if ( is_wp_error( $dependency_check ) ) { return $dependency_check; }
		$response = $this->production_candidate_transport( $args['method'], $this->mobo_url( $path ), $args );

		if ( is_wp_error( $response ) ) {
			/* The WordPress transport message may contain URL/query/cookie/credentials.
			 * Preserve uncertainty for Wallet, but never persist or return raw text. */
			$transport_code = sanitize_key( (string) $response->get_error_code() );
			$this->debug_log( 'api_response_error', array( 'method' => strtoupper( (string) $method ), 'path' => $this->sanitize_mobo_log_path( $path ), 'errorCode' => $transport_code ) );
			if ( class_exists( 'Mobo_Core_Network_Resilience' ) ) {
				$failure = Mobo_Core_Network_Resilience::classify_transport_error( $response );
				Mobo_Core_Network_Resilience::record_failure( 'provider_storefront', $failure );
				return Mobo_Core_Network_Resilience::to_wp_error( 'mobo_core_mobo_transport_error', 'Mobo storefront HTTP transport failed.', $failure, array( 'requestMayHaveReachedServer' => true ) );
			}
			return new WP_Error( 'mobo_core_mobo_transport_error', 'Mobo storefront HTTP transport failed.', array( 'transportCode' => $transport_code, 'requestMayHaveReachedServer' => true ) );
		}

		if ( ! is_wp_error( $response ) ) {
			$response_code = absint( wp_remote_retrieve_response_code( $response ) );
			$this->record_storefront_http_status( $response_code, (string) wp_remote_retrieve_header( $response, 'retry-after' ) );
			$jar = $this->merge_cookie_jar_from_response( $jar, $response );
			if ( ! $this->set_mobo_cookie_jar( $jar ) ) {
				$this->debug_log( 'api_cookie_persist_failed', array( 'method' => strtoupper( (string) $method ), 'path' => $this->sanitize_mobo_log_path( $path ) ) );
				return new WP_Error(
					'mobo_core_mobo_cookie_persist_failed',
					'Mobo responded but the shared session cookie state could not be persisted locally.',
					array( 'requestMayHaveReachedServer' => true, 'path' => $this->sanitize_mobo_log_path( $path ) )
				);
			}
			$this->debug_log( 'api_response', array( 'method' => strtoupper( (string) $method ), 'path' => $this->sanitize_mobo_log_path( $path ), 'httpStatus' => absint( wp_remote_retrieve_response_code( $response ) ), 'cookieJar' => $this->mask_cookie_jar( $jar ) ) );
		}

		return $response;
	}

	/**
	 * B2-1: feed the storefront circuit only with dependency failures. 5xx, 408
	 * and 429 open it; a 2xx/3xx closes it; other 4xx answers (an unavailable
	 * item, an expired session, a rejected request) are normal business replies
	 * of a reachable Source and neither open nor close it, so one shopper's 400
	 * can never make every paid order of the next minutes fail.
	 *
	 * @param int    $code HTTP status.
	 * @param string $retry_after Retry-After header.
	 * @return void
	 */
	private function record_storefront_http_status( $code, $retry_after = '' ) {
		if ( ! class_exists( 'Mobo_Core_Network_Resilience' ) ) {
			return;
		}
		$code = absint( $code );
		if ( $code >= 200 && $code < 400 ) {
			Mobo_Core_Network_Resilience::record_success( 'provider_storefront' );
		} elseif ( $code >= 500 || 408 === $code || 429 === $code ) {
			Mobo_Core_Network_Resilience::record_failure( 'provider_storefront', Mobo_Core_Network_Resilience::classify_http_status( $code, (string) $retry_after ) );
		}
	}

	/**
	 * Optional generic external validation.
	 *
	 * @param array $items Cart item payload.
	 * @return array Errors.
	 */
	private function validate_external( $items ) {
		/* fix-checkout-1122: a leftover staged NO-SEND early return refused every
		 * checkout of sites that carried this optional feature over from 10.33.67.
		 * Only an explicit answer of the validation service may block a checkout;
		 * transport errors, timeouts and unreadable answers fail open (logged). */
		if ( ! $this->is_external_validation_effective() ) {
			return array();
		}

		$url = trim( (string) Mobo_Core_Settings::get( 'mobo_core_checkout_external_validation_url', '' ) );
		$url = apply_filters( 'mobo_core_checkout_validation_external_url', $url, $items );

		if ( '' === $url ) {
			return array();
		}

		$payload = array(
			'siteUrl'   => home_url( '/' ),
			'cartHash'  => function_exists( 'WC' ) && WC()->cart ? WC()->cart->get_cart_hash() : '',
			'currency'  => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'items'     => $items,
			'timestamp' => time(),
		);

		$payload = apply_filters( 'mobo_core_checkout_validation_payload', $payload, $items );

		if ( ! is_array( $payload ) ) {
			$payload = array( 'items' => $items );
		}

		$timeout = Mobo_Core_Settings::get_int( 'mobo_core_checkout_external_timeout_seconds', 3, 1, 10 );
		$body    = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( false === $body ) {
			return $this->external_error_result( 'خطا در آماده‌سازی اطلاعات اعتبارسنجی خرید.' );
		}

		$headers = array(
			'Accept'       => 'application/json',
			'Content-Type' => 'application/json; charset=utf-8',
		);

		/* The generic validation URL may intentionally point to a third-party service.
		 * Portal credentials must never follow that configurable URL. Attach Token/X-SEC
		 * only when the destination is exactly the configured Portal API origin. */
		$portal_validation_fingerprint = '';
		$portal_validation_owner_id = 0;
		if ( $this->external_validation_uses_portal_origin( $url ) ) {
			$security_source = Mobo_Core_Settings::get( 'mobo_core_security_code', '' );
			$token_source = Mobo_Core_Settings::get( 'mobo_core_token', '' );
			if ( class_exists( 'Mobo_Core_Connection_Repository' ) && Mobo_Core_Connection_Repository::table_exists() ) {
				$portal_validation_owner_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
				$portal_validation_fingerprint = $this->get_fresh_order_route_fingerprint( $portal_validation_owner_id );
				$fresh_owner = Mobo_Core_Connection_Repository::get_by_id_fresh( $portal_validation_owner_id );
				$fresh_portal_url = is_array( $fresh_owner )
					? Mobo_Core_Connection_Repository::resolve_api_base_url( (string) ( $fresh_owner['api_base_url'] ?? '' ) )
					: '';
				if ( '' === $portal_validation_fingerprint || ! is_array( $fresh_owner )
					|| ! $this->external_validation_uses_portal_origin( $url, $fresh_portal_url ) ) {
					return $this->external_error_result( 'مسیر اتصال سرویس اعتبارسنجی تغییر کرده است؛ درخواست ارسال نشد.' );
				}
				$security_source = (string) $fresh_owner['security_code'];
				$token_source = (string) $fresh_owner['license_token'];
			}
			$security_code = Mobo_Core_Settings::normalize_security_code( $security_source );
			if ( '' !== $security_code ) {
				if ( ! Mobo_Core_Settings::is_valid_security_code( $security_code ) ) {
					return $this->external_error_result( Mobo_Core_Settings::get_security_code_validation_error( $security_code ) );
				}

				$headers['X-SEC'] = $security_code;
			}

			$token = trim( (string) $token_source );
			if ( '' !== $token ) {
				$headers['Token'] = $token;
			}

			$signed_headers = Mobo_Core_Portal_Request_Signer::sign_headers( 'POST', $url, $body, $headers );
			if ( is_wp_error( $signed_headers ) ) {
				return $this->external_error_result( $signed_headers->get_error_message() );
			}
			$headers = $signed_headers;
		}

		if ( '' !== $portal_validation_fingerprint ) {
			$current_fingerprint = $this->get_fresh_order_route_fingerprint( $portal_validation_owner_id );
			if ( '' === $current_fingerprint || ! hash_equals( $portal_validation_fingerprint, $current_fingerprint ) ) {
				return $this->external_error_result( 'مسیر اتصال سرویس اعتبارسنجی پیش از ارسال تغییر کرد.' );
			}
		}
		$response = $this->production_candidate_transport(
			'POST',
			esc_url_raw( $url ),
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
				'sslverify'   => (bool) apply_filters( 'mobo_core_http_sslverify', true, 'checkout_validator' ),
				'headers'     => $headers,
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->external_transport_failure( 'transport', 0 );
		}

		$code = absint( wp_remote_retrieve_response_code( $response ) );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$json = json_decode( $raw, true );

		if ( $code < 200 || $code >= 300 || ! is_array( $json ) ) {
			return $this->external_transport_failure( $code < 200 || $code >= 300 ? 'http_status' : 'invalid_json', $code );
		}

		$json = apply_filters( 'mobo_core_checkout_validation_external_response', $json, $items, $payload );

		if ( ! is_array( $json ) ) {
			$json = array();
		}

		return $this->extract_external_errors( $json );
	}

	/**
	 * Whether a configurable validation endpoint is the exact Portal API origin.
	 *
	 * @param string $url Validation URL.
	 * @return bool
	 */
	private function external_validation_uses_portal_origin( $url, $portal_override = '' ) {
		$portal = '' !== trim( (string) $portal_override ) ? (string) $portal_override : apply_filters( 'mobo_core_api_base_url', '' );
		if ( ! is_string( $portal ) || '' === trim( $portal ) ) {
			$portal = (string) Mobo_Core_Settings::get( 'mobo_core_api_base_url', '' );
		}

		$target_parts = wp_parse_url( esc_url_raw( trim( (string) $url ) ) );
		$portal_parts = wp_parse_url( esc_url_raw( trim( (string) $portal ) ) );
		if ( ! is_array( $target_parts ) || ! is_array( $portal_parts ) ) {
			return false;
		}

		$target_scheme = isset( $target_parts['scheme'] ) ? strtolower( (string) $target_parts['scheme'] ) : '';
		$portal_scheme = isset( $portal_parts['scheme'] ) ? strtolower( (string) $portal_parts['scheme'] ) : '';
		$target_host   = isset( $target_parts['host'] ) ? strtolower( rtrim( (string) $target_parts['host'], '.' ) ) : '';
		$portal_host   = isset( $portal_parts['host'] ) ? strtolower( rtrim( (string) $portal_parts['host'], '.' ) ) : '';
		if ( '' === $target_scheme || '' === $portal_scheme || '' === $target_host || '' === $portal_host ) {
			return false;
		}
		if ( $target_scheme !== $portal_scheme || $target_host !== $portal_host ) {
			return false;
		}

		$target_port = isset( $target_parts['port'] ) ? absint( $target_parts['port'] ) : ( 'https' === $target_scheme ? 443 : ( 'http' === $target_scheme ? 80 : 0 ) );
		$portal_port = isset( $portal_parts['port'] ) ? absint( $portal_parts['port'] ) : ( 'https' === $portal_scheme ? 443 : ( 'http' === $portal_scheme ? 80 : 0 ) );
		return $target_port > 0 && $target_port === $portal_port;
	}

	/**
	 * External validation error behavior.
	 *
	 * @param string $message Error message.
	 * @return array
	 */
	/**
	 * External validation service unreachable or unreadable: never block the
	 * sale (owner rule). Recorded for support diagnostics only.
	 *
	 * @param string $reason transport|http_status|invalid_json.
	 * @param int    $code HTTP status (0 when none).
	 * @return array Always empty (allow).
	 */
	private function external_transport_failure( $reason, $code = 0 ) {
		$reason = sanitize_key( (string) $reason );
		$this->debug_log( 'external_validation_failed_open', array( 'reason' => $reason, 'httpStatus' => absint( $code ) ) );
		if ( class_exists( 'Mobo_Core_Error_Log' ) && method_exists( 'Mobo_Core_Error_Log', 'capture' ) ) {
			Mobo_Core_Error_Log::capture( 'warning', 'checkout.external_validation_failed_open', 'External checkout validation was unavailable; checkout continued.', array( 'reason' => $reason, 'status' => absint( $code ) ) );
		}
		Mobo_Core_Settings::update( 'mobo_core_checkout_external_last_fail_open_at', time(), false );
		return array();
	}

	private function external_error_result( $message ) {
		$behavior = sanitize_key( (string) Mobo_Core_Settings::get( 'mobo_core_checkout_external_error_behavior', 'allow' ) );

		if ( 'block' !== $behavior ) {
			return array();
		}

		return array( sanitize_text_field( (string) $message ) );
	}

	/**
	 * Parse external API response.
	 *
	 * @param array $json Response.
	 * @return array
	 */
	private function extract_external_errors( $json ) {
		$errors = array();

		if ( isset( $json['errors'] ) && is_array( $json['errors'] ) ) {
			foreach ( $json['errors'] as $error ) {
				if ( is_string( $error ) && '' !== trim( $error ) ) {
					$errors[] = $error;
				} elseif ( is_array( $error ) && ! empty( $error['message'] ) ) {
					$errors[] = $error['message'];
				}
			}
		}

		$allow = null;

		if ( array_key_exists( 'allow', $json ) ) {
			$allow = $this->to_bool( $json['allow'] );
		} elseif ( array_key_exists( 'success', $json ) ) {
			$allow = $this->to_bool( $json['success'] );
		}

		if ( false === $allow ) {
			$errors[] = ! empty( $json['message'] ) ? $json['message'] : 'امکان ثبت سفارش برای یک یا چند محصول وجود ندارد.';
		}

		if ( isset( $json['items'] ) && is_array( $json['items'] ) ) {
			foreach ( $json['items'] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}

				if ( array_key_exists( 'allow', $item ) && ! $this->to_bool( $item['allow'] ) ) {
					$errors[] = ! empty( $item['message'] ) ? $item['message'] : 'یکی از محصولات سبد خرید قابل ثبت نیست.';
				}
			}
		}

		return array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $errors ) ) ) );
	}

	/**
	 * Get parent product GUID with fallback.
	 *
	 * @param int $parent_id Parent product ID.
	 * @param int $product_id Actual WC product ID.
	 * @return string
	 */
	private function get_remote_product_guid( $parent_id, $product_id ) {
		$parent_id  = absint( $parent_id );
		$product_id = absint( $product_id );

		$guid = $parent_id > 0 ? sanitize_text_field( (string) get_post_meta( $parent_id, 'product_guid', true ) ) : '';

		if ( '' === $guid && $product_id > 0 ) {
			$guid = sanitize_text_field( (string) get_post_meta( $product_id, 'product_guid', true ) );
		}

		return $guid;
	}

	/**
	 * Get saved variant GUID for variable or simple Mobo products.
	 *
	 * @param int $variation_id Variation ID.
	 * @param int $product_id Product/variation ID fallback.
	 * @return string
	 */
	private function get_variant_guid( $variation_id, $product_id ) {
		$keys = array( 'variant_guid', 'mobo_variant_guid', '_mobo_variant_guid' );
		$ids  = array_values( array_unique( array_filter( array( absint( $variation_id ), absint( $product_id ) ) ) ) );
		foreach ( $ids as $id ) {
			foreach ( $keys as $key ) {
				$value = sanitize_text_field( (string) get_post_meta( $id, $key, true ) );
				if ( '' !== $value ) {
					return $value;
				}
			}
		}
		return '';
	}

	/**
	 * Get saved MoboCore product ID.
	 *
	 * @param int $parent_id Parent product ID.
	 * @param int $product_id Actual product ID.
	 * @return int
	 */
	private function get_portal_product_id( $parent_id, $product_id ) {
		$keys = array( 'portal_product_id', 'mobo_portal_product_id', '_mobo_portal_product_id' );
		$ids  = array( absint( $parent_id ), absint( $product_id ) );

		foreach ( $ids as $id ) {
			if ( $id <= 0 ) {
				continue;
			}

			foreach ( $keys as $key ) {
				$value = get_post_meta( $id, $key, true );

				if ( '' !== (string) $value && is_numeric( $value ) ) {
					return absint( $value );
				}
			}
		}

		return 0;
	}

	/**
	 * Get saved MoboCore variant ID.
	 *
	 * @param int $variation_id Variation ID.
	 * @param int $product_id Product ID.
	 * @return int
	 */
	private function get_portal_variant_id( $variation_id, $product_id ) {
		$keys = array( 'portal_variant_id', 'mobo_portal_variant_id', '_mobo_portal_variant_id' );
		$ids  = array( absint( $variation_id ), absint( $product_id ) );

		/* 10.34.79 shared rule: a leftover variation of a Simple Mobo product never
		 * resolves a Source variant (neither its own nor the parent's): the line keeps
		 * an incomplete identity and the paid order is held for review, never bought. */
		if ( absint( $variation_id ) > 0 && class_exists( 'Mobo_Core_Simple_Identity_Rule' ) && Mobo_Core_Simple_Identity_Rule::is_leftover_child_of_simple( absint( $variation_id ) ) ) {
			return 0;
		}

		foreach ( $ids as $id ) {
			if ( $id <= 0 ) {
				continue;
			}

			foreach ( $keys as $key ) {
				$value = get_post_meta( $id, $key, true );

				if ( '' !== (string) $value && is_numeric( $value ) ) {
					return absint( $value );
				}
			}
		}

		return 0;
	}

	/**
	 * Check incomplete sync meta.
	 *
	 * @param int $parent_id Parent ID.
	 * @param int $variation_id Variation ID.
	 * @return bool
	 */
	/** G9: the product's last apply died halfway (crash marker older than N minutes). */
	private function is_apply_stuck( $parent_id, $variation_id ) {
		if ( ! class_exists( 'Mobo_Core_Delta_Inflight' ) || ! method_exists( 'Mobo_Core_Delta_Inflight', 'is_stuck' ) ) {
			return false;
		}
		return Mobo_Core_Delta_Inflight::is_stuck( absint( $variation_id ) > 0 ? absint( $variation_id ) : absint( $parent_id ) );
	}

	private function is_sync_incomplete( $parent_id, $variation_id ) {
		$parent_id    = absint( $parent_id );
		$variation_id = absint( $variation_id );

		if ( $parent_id > 0 && '1' === (string) get_post_meta( $parent_id, 'mobo_sync_incomplete', true ) ) {
			return true;
		}

		if ( $variation_id > 0 && '1' === (string) get_post_meta( $variation_id, 'mobo_sync_incomplete', true ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Store Mobo validation result for admin UI.
	 *
	 * @param bool   $success Success.
	 * @param int    $status HTTP status.
	 * @param string $code Code.
	 * @param string $message Message.
	 * @param array  $items Items.
	 * @return void
	 */
	private function store_mobo_validation_result( $success, $status, $code, $message, $items ) {
		Mobo_Core_Settings::update(
			'mobo_core_checkout_last_validation_result',
			array(
				'success' => (bool) $success,
				'status'  => absint( $status ),
				'code'    => sanitize_text_field( (string) $code ),
				'message' => sanitize_text_field( (string) $message ),
				'items'   => is_array( $items ) ? $items : array(),
			),
			false
		);
	}

	/**
	 * Build standard result.
	 *
	 * @param bool  $success Success.
	 * @param array $errors Errors.
	 * @param array $data Extra data.
	 * @return array
	 */
	private function result( $success, $errors, $data = array() ) {
		return array(
			'success' => (bool) $success,
			'errors'  => is_array( $errors ) ? $errors : array(),
			'data'    => is_array( $data ) ? $data : array(),
		);
	}

	/**
	 * Convert value to bool.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private function to_bool( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}

		return in_array( strtolower( (string) $value ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * Parse an explicit boolean acknowledgement without treating unknown values as false.
	 * Financial response fields use this tri-state parser so null/pending/garbage can
	 * never reopen automatic Wallet retry after an irreversible request.
	 *
	 * @param mixed $value Value.
	 * @return array{known:bool,value:bool}
	 */
	private function parse_explicit_boolean( $value ) {
		if ( is_bool( $value ) ) {
			return array( 'known' => true, 'value' => $value );
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			$number = (float) $value;
			if ( is_finite( $number ) && ( 0.0 === $number || 1.0 === $number ) ) {
				return array( 'known' => true, 'value' => 1.0 === $number );
			}
			return array( 'known' => false, 'value' => false );
		}

		if ( is_string( $value ) ) {
			$normalized = strtolower( trim( $value ) );
			if ( in_array( $normalized, array( '1', 'true', 'yes', 'on' ), true ) ) {
				return array( 'known' => true, 'value' => true );
			}
			if ( in_array( $normalized, array( '0', 'false', 'no', 'off' ), true ) ) {
				return array( 'known' => true, 'value' => false );
			}
		}

		return array( 'known' => false, 'value' => false );
	}

	/**
	 * Is response an authentication error?
	 *
	 * @param mixed $response Response.
	 * @return bool
	 */
	private function is_auth_error_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = absint( wp_remote_retrieve_response_code( $response ) );

		if ( in_array( $code, array( 401, 403 ), true ) ) {
			return true;
		}

		/*
		 * Mobo sometimes returns HTTP 400 for an expired/guest session at
		 * /cart/checkout instead of a formal 401/403. Detect that message so
		 * the request layer can force-login and retry.
		 */
		if ( 400 === $code ) {
			$raw  = (string) wp_remote_retrieve_body( $response );
			$json = json_decode( $raw, true );
			$text = $raw;

			if ( is_array( $json ) ) {
				$text = wp_json_encode( $json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}

			$text = is_string( $text ) ? $text : '';

			if ( false !== strpos( $text, 'وارد وب' ) || false !== strpos( $text, 'کاربران وب' ) || false !== stripos( $text, 'login' ) || false !== stripos( $text, 'signin' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve the internal provider adapter from the active provisioned Connection.
	 *
	 * Provider choice is server-owned and is never editable by the customer.
	 *
	 * @return Mobo_Core_Provider_Interface|null
	 */
	private function get_mobo_provider() {
		if ( ! class_exists( 'Mobo_Core_Connection_Repository' ) || ! class_exists( 'Mobo_Core_Provider_Registry' ) ) {
			return null;
		}
		$connection = Mobo_Core_Connection_Repository::get_runtime_connection();
		if ( ! is_array( $connection ) || ! Mobo_Core_Connection_Repository::is_provisioned( $connection ) ) {
			$this->provider = null;
			$this->provider_source_key = '';
			return null;
		}
		$provider_key = Mobo_Core_Provider_Registry::normalize_key( $connection['provider_key'] ?? '' );
		if ( '' === $provider_key ) {
			$this->provider = null;
			$this->provider_source_key = '';
			return null;
		}
		if ( $this->provider instanceof Mobo_Core_Provider_Interface && hash_equals( $this->provider_source_key, $provider_key ) ) {
			return $this->provider;
		}
		$this->provider = Mobo_Core_Provider_Registry::get( $provider_key );
		$this->provider_source_key = $provider_key;
		return $this->provider instanceof Mobo_Core_Provider_Interface ? $this->provider : null;
	}

	/** Resolve one provider protocol endpoint. @return string */
	private function get_provider_endpoint( $operation, $args = array() ) {
		$provider = $this->get_mobo_provider();
		if ( ! $provider instanceof Mobo_Core_Provider_Interface ) { return ''; }
		return (string) $provider->get_endpoint( $operation, is_array( $args ) ? $args : array() );
	}

	/**
	 * Mobo checkout uses deterministic replace/rebuild cart synchronization.
	 * Incremental update/delete operations are intentionally not part of the
	 * provider contract.
	 *
	 * @return bool
	 */
	private function provider_uses_replace_cart_sync() {
		$provider = $this->get_mobo_provider();
		return $provider instanceof Mobo_Core_Provider_Interface
			&& 'replace' === sanitize_key( (string) $provider->get_cart_sync_strategy() );
	}

	/**
	 * Mobo site URL.
	 *
	 * @return string
	 */
	private function get_mobo_site_url() {
		if ( class_exists( 'Mobo_Core_Connection_Repository' ) ) {
			return Mobo_Core_Connection_Repository::get_runtime_source_site_url( '' );
		}
		return '';
	}

	/**
	 * Build full Mobo URL.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private function mobo_url( $path ) {
		$site_url = $this->get_mobo_site_url();
		return '' !== $site_url ? $site_url . '/' . ltrim( (string) $path, '/' ) : '';
	}

	/**
	 * Mobo API timeout.
	 *
	 * @return int
	 */
	private function get_mobo_timeout() {
		$timeout = Mobo_Core_Settings::get_int( 'mobo_core_checkout_mobo_timeout_seconds', 8, 2, 20 );
		/* B2-6: Checkout and Wallet are irreversible; a short client timeout turns
		 * a slow but successful call into an "uncertain" order. */
		if ( ! $this->irreversible_request ) {
			return $timeout;
		}
		return self::irreversible_timeout( max( $timeout, 30 ), 'cart_checkout' === $this->irreversible_step ? self::CHECKOUT_TIMEOUT_FLOOR : 5 );
	}

	/**
	 * Live money-path finding: with max_execution_time = 30 (common on shared
	 * hosts, wall clock on Windows / FastCGI request timeouts) a slow Checkout
	 * killed PHP in the middle of the irreversible call, leaving the order
	 * "running" until the 10 min stale quarantine. Extend the PHP limit before
	 * Checkout/Wallet; when the host refuses set_time_limit(), keep the call
	 * inside the remaining request budget minus a margin for the reconciliation
	 * that follows an ambiguous answer.
	 *
	 * @param int $want Desired timeout seconds.
	 * @return int
	 */
	private static function irreversible_timeout( $want, $floor = 5 ) {
		$floor = max( 1, absint( $floor ) );
		$want  = max( $floor, absint( $want ) );
		/* #100: set_time_limit() does not stop an FPM request_terminate_timeout or a
		 * proxy wall clock, and on Linux max_execution_time ignores network wait.
		 * Cap the call to a conservative wall-clock budget. */
		$want = max( $floor, min( $want, self::IRREVERSIBLE_WALL_CAP_SECONDS ) );
		$wall = self::wall_clock_remaining();
		if ( null !== $wall ) {
			$want = max( $floor, min( $want, (int) floor( $wall - 5.0 ) ) );
		}
		if ( class_exists( 'Mobo_Core_Environment' ) && Mobo_Core_Environment::try_set_time_limit( $want + 90 ) ) {
			return $want;
		}
		$limit = class_exists( 'Mobo_Core_Environment' ) ? absint( Mobo_Core_Environment::ini( 'max_execution_time', '0' ) ) : 0;
		if ( $limit <= 0 ) {
			return $want;
		}
		$started   = self::$purchase_started_at > 0 ? self::$purchase_started_at : ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- numeric server timestamp.
		$remaining = ( $started + $limit ) - microtime( true ) - 10.0;
		return max( $floor, min( $want, (int) floor( $remaining ) ) );
	}

	/**
	 * Live money-path finding (two sites on one Source account): a Checkout that
	 * the Source explicitly rejects (non-ambiguous 4xx, or success=false) created
	 * no remote order - the checkpoint is already cleared, exactly as before a
	 * manual retry. Another site's cart rebuild on the shared Source cart causes
	 * exactly this, so retry automatically with backoff (3 times) before the order
	 * goes to the administrator as failed.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $code Code.
	 * @param string   $message Source message.
	 * @return WP_Error
	 */
	private function defer_or_fail_rejected_checkout( $order, $code, $message ) {
		$code = sanitize_key( (string) $code );
		/* M3: a dedicated per-order counter - the deferral counter resets whenever
		 * the reason changes (checkout_failed <-> checkout_not_success, a busy cart
		 * lock in between), which made this retry unbounded. */
		$count = absint( $order->get_meta( '_mobo_order_checkout_reject_count', true ) );
		$order->update_meta_data( '_mobo_order_checkout_reject_count', $count + 1 );
		$order->save_meta_data();
		if ( $count < self::CHECKOUT_REJECT_MAX_RETRIES ) {
			return $this->defer_mobo_order_submission( $order, $code, 'منبع ثبت سفارش را نپذیرفت؛ سفارشی در منبع ساخته نشد و خرید خودکار دوباره امتحان می‌شود: ' . sanitize_text_field( (string) $message ), array( 'remoteSideEffectsStarted' => true, 'checkoutRejected' => true ) );
		}
		return $this->fail_mobo_order_submission( $order, $code, $message );
	}

	/** @var array<int,bool> H1: orders whose payment completed in this request. */
	private static $paid_in_request = array();

	/**
	 * Round 3 item 2: whether a logged-in user who can edit shop orders makes the
	 * current change.
	 *
	 * @return bool
	 */
	private function completion_by_shop_manager() {
		return function_exists( 'is_user_logged_in' ) && function_exists( 'current_user_can' ) && is_user_logged_in() && current_user_can( 'edit_shop_orders' );
	}

	/**
	 * Round 4 item 1: a later processing -> completed is the GATEWAY's (the order
	 * stays bought automatically) only when ALL hold:
	 *   - a front-end request: not cron/Action Scheduler, not WP-CLI, not REST,
	 *     not wp-admin, and not a shop manager;
	 *   - paid within the last 30 minutes;
	 *   - nothing decided yet (submit status '' or queued).
	 * Courier plugins, "auto-complete after N days", CLI and cron completions keep
	 * the H1 abort (the merchant may have bought the order by hand).
	 *
	 * @param WC_Order|null $order Order.
	 * @return bool
	 */
	private function completion_is_gateways( $order ) {
		if ( ! $order instanceof WC_Order || $this->completion_by_shop_manager() ) {
			return false;
		}
		if ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'is_admin' ) && is_admin() ) ) {
			return false;
		}
		$paid = method_exists( $order, 'get_date_paid' ) ? $order->get_date_paid() : null;
		$paid = is_object( $paid ) && method_exists( $paid, 'getTimestamp' ) ? (int) $paid->getTimestamp() : 0;
		if ( $paid <= 0 || time() - $paid > self::GATEWAY_COMPLETION_WINDOW ) {
			return false;
		}
		return in_array( sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) ), array( '', 'queued' ), true );
	}

	/**
	 * Round 5: woocommerce_pre_payment_complete fires BEFORE the paid status is
	 * saved, so an auto-complete hooked on order_status_processing or on
	 * woocommerce_payment_complete (any priority) is still inside the payment
	 * request when the completion reaches handle_order_status_changed().
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	public function mark_payment_request( $order_id ) {
		if ( absint( $order_id ) > 0 ) {
			self::$paid_in_request[ absint( $order_id ) ] = true;
		}
	}

	/**
	 * Round 5 - ONE rule for an order that becomes "completed" while its Mobo
	 * purchase is not finished (any non-sent submit status):
	 *   0. auto-order OFF for its Connection, or a non-submittable / mixed scope:
	 *      do nothing at all (round 4 #2);
	 *   a. gateway completion -> bought normally (paid trigger): inside the
	 *      payment request, OR a front-end request (not admin/ajax, REST, cron,
	 *      CLI, not a shop manager) paid within 30 min with status '' / queued;
	 *   b. anything else (cron, CLI, REST, wp-admin, shop manager, late, or any
	 *      other pending status) -> never bought automatically, now or later:
	 *      queue row removed, terminal held_completed_review, Persian note,
	 *      review flag, problem, Send/Dismiss for the administrator.
	 * An attempt already running is left to its own pre-Wallet status check
	 * (only the trigger is set or cleared). Final decisions stay untouched.
	 *
	 * @param int $order_id Order.
	 * @return void
	 */
	private function decide_completion( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null;
		if ( $this->bought_order_locked( $order, 'completion' ) ) {
			$this->restore_bought_status( $order, 'completion' );
			return;
		}
		if ( ! $order instanceof WC_Order || $this->order_was_already_sent_to_mobo( $order ) ) {
			return;
		}
		$status = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
		if ( in_array( $status, array( 'aborted', 'dismissed_stale', 'not_mobo', 'blocked_clone', self::COMPLETED_REVIEW_STATUS, self::UNPAID_REVIEW_STATUS ), true ) ) {
			return; // Already a final decision for automation.
		}
		/* Round 6 item 1: the gateway decision comes first and sets the paid trigger
		 * whatever auto-order reads right now (a read failure or a brief switch-off
		 * must not turn a paid gateway completion into a later abort). */
		$gateway = isset( self::$paid_in_request[ absint( $order_id ) ] ) || $this->completion_is_gateways( $order );
		$scope   = $this->get_order_mobo_item_scope( $order );
		if ( 'none' !== $this->get_order_submission_attempt_state( $order ) ) {
			if ( $gateway ) {
				$order->update_meta_data( '_mobo_order_paid_trigger', 'payment_complete' );
			} else {
				$order->delete_meta_data( '_mobo_order_paid_trigger' );
			}
			$order->save_meta_data();
			return;
		}
		if ( $gateway ) {
			if ( '' === (string) $order->get_meta( '_mobo_order_paid_trigger', true ) ) {
				$order->update_meta_data( '_mobo_order_paid_trigger', 'payment_complete' );
				$order->save_meta_data();
			}
			return;
		}
		/* Round 6 item 2: not the gateway's -> a stale payment_complete trigger
		 * (e.g. set at payment time) never lets this completion be bought. */
		if ( 'payment_complete' === (string) $order->get_meta( '_mobo_order_paid_trigger', true ) ) {
			$order->delete_meta_data( '_mobo_order_paid_trigger' );
			$order->save_meta_data();
		}
		if ( ! $this->order_scope_is_submittable( $scope ) || ! $this->auto_order_enabled_for_connection_ids( array( absint( $scope['connectionId'] ?? 0 ) ) ) ) {
			return; // 0: automation cannot buy it anyway; nothing to stop or announce.
		}
		$this->hold_completed_for_review( $order, $status, $scope );
	}

	/**
	 * Round 5 (b): terminal review state, never revived by any sweep; only the
	 * administrator's explicit Send buys it.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $previous Previous submit status.
	 * @param array    $scope Item scope.
	 * @return void
	 */
	private function hold_completed_for_review( $order, $previous, $scope ) {
		if ( $this->bought_order_locked( $order, 'completed_review' ) ) {
			return;
		}
		$order_id = absint( $order->get_id() );
		$order->delete_meta_data( '_mobo_order_paid_trigger' );
		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$this->clear_order_defer_backoff_meta( $order );
		$order->update_meta_data( '_mobo_order_submit_status', self::COMPLETED_REVIEW_STATUS );
		$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
		$order->update_meta_data( '_mobo_order_last_error_code', 'order_completed_review' );
		$order->update_meta_data( '_mobo_order_last_error', 'Order was completed before its Mobo purchase finished; never bought automatically.' );
		$order->update_meta_data( '_mobo_order_stale_held_at', time() );
		$order->save_meta_data();
		$brand = self::scope_brand( $scope );
		$order->add_order_note( 'این سفارش پیش از تمام شدن خرید از ' . $brand . ' «تکمیل‌شده» شد (احتمالاً پس از ارسال یا خرید دستی). برای جلوگیری از خرید دوباره، خرید خودکار از ' . $brand . ' انجام نمی‌شود و بعداً هم خودکار انجام نخواهد شد. اگر هنوز در ' . $brand . ' ثبت نشده، از اعلان بالای پیشخوان «ارسال به ' . $brand . '» را بزنید؛ وگرنه «رد (ارسال نشود)».' );
		$this->append_order_log( $order, 'order_completed_review', array( 'previousStatus' => $previous ) );
		$this->bump_order_outcome_counter( 'aborted' );
		$this->report_order_problem( $order, 'order_completed_review', 'warn', 'سفارش پیش از خرید از ' . $brand . ' «تکمیل‌شده» شد؛ منتظر «ارسال به ' . $brand . '» یا «رد (ارسال نشود)» مدیر است', 'Order completed before its Mobo purchase finished; awaiting an administrator Send/Dismiss.', array() );
		$stale = get_option( self::STALE_INDEX_OPTION, array() );
		$stale = is_array( $stale ) ? $stale : array();
		$stale[ $order_id ] = time();
		if ( count( $stale ) > 100 ) {
			asort( $stale );
			$stale = array_slice( $stale, -100, null, true );
		}
		update_option( self::STALE_INDEX_OPTION, $stale, false );
		$connection_id = absint( $scope['connectionId'] ?? 0 );
		$run           = function () use ( $order_id ) {
			return $this->remove_order_queue_rows_for_order( $order_id );
		};
		if ( $connection_id > 0 && class_exists( 'Mobo_Core_Connection_Context' ) ) {
			Mobo_Core_Connection_Context::run( $connection_id, $run );
		} else {
			$run();
		}
	}

	/**
	 * Owner 2026-12-12: payment methods whose orders reach "processing" before the
	 * customer pays (cash on delivery). Such an order never spends the Source
	 * wallet automatically: a fake order would otherwise be bought and returned.
	 *
	 * @param string $method WooCommerce payment method id.
	 * @return bool
	 */
	public static function is_pay_later_method( $method ) {
		$method = sanitize_key( (string) $method );
		if ( '' === $method ) {
			return false;
		}
		$methods = apply_filters( 'mobo_core_pay_later_payment_methods', array( 'cod' ) );
		return in_array( $method, array_map( 'sanitize_key', (array) $methods ), true );
	}

	/**
	 * Whether this order waits for the shop's approval before any Source purchase:
	 * a pay-later order the administrator has not approved (Send / Retry).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function order_needs_unpaid_approval( $order ) {
		if ( ! $order instanceof WC_Order || ! method_exists( $order, 'get_payment_method' ) ) {
			return false;
		}
		if ( ! self::is_pay_later_method( (string) $order->get_payment_method() ) ) {
			return false;
		}
		/* Owner 2026-12-12: the shop decides (setting, default ON); off = bought like a paid order. */
		if ( class_exists( 'Mobo_Core_Settings' ) && ! Mobo_Core_Settings::enabled( 'mobo_core_pay_later_requires_approval', '1' ) ) {
			return false;
		}
		return empty( $order->get_meta( '_mobo_order_unpaid_approved', true ) );
	}

	/**
	 * The administrator's explicit Send / Retry is the shop's approval of a
	 * pay-later order. Callers check capability and nonce.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private function approve_unpaid_order_by_admin( $order ) {
		if ( ! $order instanceof WC_Order || ! method_exists( $order, 'get_payment_method' ) || ! self::is_pay_later_method( (string) $order->get_payment_method() ) ) {
			return;
		}
		$order->update_meta_data( '_mobo_order_unpaid_approved', array( 'userId' => get_current_user_id(), 'at' => time() ) );
		$order->save_meta_data();
	}

	/**
	 * Owner 2026-12-12: hold a pay-later order for the shop's approval. Same
	 * Send / Dismiss list and order-screen buttons as the other held orders;
	 * nothing is bought until the administrator sends it. An attempt already in
	 * flight is never touched.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $scope Item scope.
	 * @param string   $source Where the hold was decided.
	 * @return bool Whether the order is (now) held.
	 */
	private function hold_unpaid_for_review( $order, $scope, $source ) {
		if ( ! $order instanceof WC_Order || $this->bought_order_locked( $order, 'unpaid_review' ) || $this->order_was_already_sent_to_mobo( $order ) ) {
			return false;
		}
		if ( 'none' !== $this->get_order_submission_attempt_state( $order ) ) {
			return false;
		}
		$order_id = absint( $order->get_id() );
		if ( self::UNPAID_REVIEW_STATUS === sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) ) ) {
			return true;
		}
		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$this->clear_order_defer_backoff_meta( $order );
		$order->update_meta_data( '_mobo_order_submit_status', self::UNPAID_REVIEW_STATUS );
		$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
		$order->update_meta_data( '_mobo_order_last_error_code', 'order_unpaid_review' );
		$order->update_meta_data( '_mobo_order_last_error', 'Pay-later order (not paid yet); bought only after the shop approves it.' );
		$order->update_meta_data( '_mobo_order_stale_held_at', time() );
		$order->save_meta_data();
		$brand = self::scope_brand( $scope );
		$order->add_order_note( 'این سفارش «پرداخت در محل» است و هنوز پرداخت نشده. برای جلوگیری از خرید با سفارش جعلی، خرید از ' . $brand . ' تا تأیید شما انجام نمی‌شود. اگر سفارش واقعی است (مثلاً با مشتری تماس گرفته‌اید)، «ارسال به ' . $brand . '» را بزنید؛ اگر جعلی یا لغوشده است، «رد (ارسال نشود)».' );
		$this->append_order_log( $order, 'order_unpaid_review', array( 'source' => sanitize_key( (string) $source ), 'paymentMethod' => sanitize_key( (string) $order->get_payment_method() ) ) );
		$this->report_order_problem( $order, 'order_unpaid_review', 'info', 'سفارش پرداخت در محل منتظر تأیید مدیر فروشگاه برای خرید از ' . $brand . ' است', 'Pay-later order waiting for the shop to approve the Source purchase.', array( 'source' => sanitize_key( (string) $source ) ) );
		$stale = get_option( self::STALE_INDEX_OPTION, array() );
		$stale = is_array( $stale ) ? $stale : array();
		$stale[ $order_id ] = time();
		if ( count( $stale ) > 100 ) {
			asort( $stale );
			$stale = array_slice( $stale, -100, null, true );
		}
		update_option( self::STALE_INDEX_OPTION, $stale, false );
		$connection_id = absint( $scope['connectionId'] ?? 0 );
		$run           = function () use ( $order_id ) {
			return $this->remove_order_queue_rows_for_order( $order_id );
		};
		if ( $connection_id > 0 && class_exists( 'Mobo_Core_Connection_Context' ) ) {
			Mobo_Core_Connection_Context::run( $connection_id, $run );
		} else {
			$run();
		}
		return true;
	}

	/** @var bool B2-6: the current Source request is Checkout or Wallet payment. */
	private $irreversible_request = false;
	/** Step of the irreversible request in flight (cart_checkout|cart_payment_wallet). */
	private $irreversible_step = '';
	/** G13: absolute microtime by which this purchase must be done (0 = no PHP limit). */
	private $purchase_deadline = 0.0;
	/** G11: kinds of the last cart comparison mismatches (extra|missing|quantity_extra|quantity_short|status|bounds|schema). */
	private $last_compare_kinds = array();

	/** @var bool Positive-only reconciliation read after an ambiguous irreversible call. */
	private $reconcile_read_bypass = false;

	/**
	 * Run one positive-only reconciliation read (GET) past the storefront circuit.
	 *
	 * @param callable $read Read.
	 * @return mixed
	 */
	private function positive_reconcile_read( $read ) {
		$previous = $this->reconcile_read_bypass;
		$this->reconcile_read_bypass = true;
		try {
			return call_user_func( $read );
		} finally {
			$this->reconcile_read_bypass = $previous;
		}
	}

	/**
	 * Get the shared Mobo cookie jar.
	 *
	 * In single shared cart mode, the Mobo account and Mobo cart are shared. The
	 * cookie jar is therefore option-backed and guarded by a global cart lock during
	 * checkout validation/order submission.
	 *
	 * @return array
	 */
	private function get_mobo_cookie_jar() {
		$jar = Mobo_Core_Settings::get( 'mobo_core_checkout_mobo_cookie_jar', array() );

		return is_array( $jar ) ? $jar : array();
	}

	/**
	 * Persist the shared Mobo cookie jar.
	 *
	 * @param array $jar Cookie jar.
	 * @return bool
	 */
	private function set_mobo_cookie_jar( $jar ) {
		$jar = is_array( $jar ) ? $jar : array();
		Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_cookie_jar', $jar, false );
		$stored = Mobo_Core_Settings::get( 'mobo_core_checkout_mobo_cookie_jar', array() );
		return is_array( $stored ) && $stored === $jar;
	}

	/**
	 * Clear the shared Mobo cookie jar.
	 *
	 * @return void
	 */
	private function clear_mobo_cookie_jar() {
		Mobo_Core_Settings::delete( 'mobo_core_checkout_mobo_cookie_jar' );
	}

	/**
	 * Merge Set-Cookie headers into jar.
	 *
	 * @param array $jar Cookie jar.
	 * @param array $response HTTP response.
	 * @return array
	 */
	private function merge_cookie_jar_from_response( $jar, $response ) {
		if ( ! is_array( $jar ) ) {
			$jar = array();
		}

		$cookies = wp_remote_retrieve_cookies( $response );

		if ( is_array( $cookies ) ) {
			foreach ( $cookies as $cookie ) {
				if ( is_object( $cookie ) && method_exists( $cookie, 'getName' ) && method_exists( $cookie, 'getValue' ) ) {
					$name  = $this->sanitize_cookie_name( (string) $cookie->getName() );
					$value = sanitize_text_field( (string) $cookie->getValue() );

					if ( '' !== $name && '' !== $value ) {
						$jar[ $name ] = $value;
					}
				}
			}
		}

		$set_cookie = wp_remote_retrieve_header( $response, 'set-cookie' );

		if ( ! empty( $set_cookie ) ) {
			$headers = is_array( $set_cookie ) ? $set_cookie : array( $set_cookie );

			foreach ( $headers as $header ) {
				$first = trim( strtok( (string) $header, ';' ) );

				if ( false === strpos( $first, '=' ) ) {
					continue;
				}

				list( $name, $value ) = array_map( 'trim', explode( '=', $first, 2 ) );
				$name  = $this->sanitize_cookie_name( $name );
				$value = sanitize_text_field( $value );

				if ( '' !== $name && '' !== $value ) {
					$jar[ $name ] = $value;
				}
			}
		}

		return $jar;
	}


	/**
	 * Preserve cookie name case while stripping invalid characters.
	 *
	 * @param string $name Cookie name.
	 * @return string
	 */
	private function sanitize_cookie_name( $name ) {
		$name = trim( (string) $name );
		$name = preg_replace( '/[^A-Za-z0-9_\-]/', '', $name );

		return is_string( $name ) ? $name : '';
	}

	/**
	 * Build Cookie header.
	 *
	 * @param array $jar Cookie jar.
	 * @return string
	 */
	private function cookie_header( $jar ) {
		if ( ! is_array( $jar ) || empty( $jar ) ) {
			return '';
		}

		$parts = array();

		foreach ( $jar as $name => $value ) {
			$name  = $this->sanitize_cookie_name( (string) $name );
			$value = sanitize_text_field( (string) $value );

			if ( '' !== $name && '' !== $value ) {
				$parts[] = $name . '=' . $value;
			}
		}

		return implode( '; ', $parts );
	}

	/**
	 * Fetch the authoritative Mobo cart snapshot and rebuild the variant => cart line map.
	 *
	 * This must run after every successful POST/PUT because Mobo's quantity update
	 * endpoint needs cart.items[].id, not the MoboCore variant ID.
	 *
	 * @return array|WP_Error
	 */
	private function refresh_mobo_cart_snapshot( $update = false ) {
		$update = (bool) $update;
		$this->debug_log( 'snapshot_request', array( 'update' => $update ) );
		$path = $this->get_provider_endpoint( 'cart_snapshot', array( 'update' => (bool) $update ) );
		if ( '' === $path ) { return new WP_Error( 'mobo_core_provider_cart_snapshot_unsupported', 'The active Source provider does not expose a cart snapshot.' ); }
		$response = $this->mobo_request( 'GET', $path, null );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( $this->is_auth_error_response( $response ) ) {
			return $response;
		}

		$code = absint( wp_remote_retrieve_response_code( $response ) );

		if ( 200 !== $code ) {
			return new WP_Error( 'mobo_core_mobo_cart_snapshot_http_error', 'Mobo cart snapshot failed with HTTP status ' . $code );
		}

		$raw  = (string) wp_remote_retrieve_body( $response );
		$json = json_decode( $raw, true );

		if ( ! is_array( $json ) ) {
			return new WP_Error( 'mobo_core_mobo_cart_snapshot_json_error', 'Mobo cart snapshot response was not valid JSON.' );
		}

		$this->store_mobo_cart_item_map_from_snapshot( $json );
		$this->debug_log( 'snapshot_success', array( 'itemCount' => isset( $json['cart']['items'] ) && is_array( $json['cart']['items'] ) ? count( $json['cart']['items'] ) : 0 ) );
		Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_cart_snapshot_at', time(), false );

		return $response;
	}

	/**
	 * Store variant => cart item ID map from GET /cart response.
	 *
	 * @param array $json Decoded snapshot.
	 * @return void
	 */
	private function store_mobo_cart_item_map_from_snapshot( $json ) {
		$map   = array();
		$items = array();

		if ( isset( $json['cart']['items'] ) && is_array( $json['cart']['items'] ) ) {
			$items = $json['cart']['items'];
		}

		foreach ( $items as $cart_item ) {
			if ( ! is_array( $cart_item ) ) {
				continue;
			}

			$cart_item_id = isset( $cart_item['id'] ) ? $this->parse_positive_integer_id( $cart_item['id'] ) : 0;
			$variant_id   = 0;

			if ( isset( $cart_item['product'] ) && is_array( $cart_item['product'] ) && isset( $cart_item['product']['variant'] ) && is_array( $cart_item['product']['variant'] ) && isset( $cart_item['product']['variant']['id'] ) ) {
				$variant_id = $this->parse_positive_integer_id( $cart_item['product']['variant']['id'] );
			}

			if ( $cart_item_id <= 0 || $variant_id <= 0 ) {
				continue;
			}

			$quantity = null;
			if ( isset( $cart_item['quantity'] ) && is_numeric( $cart_item['quantity'] ) ) {
				$parsed_quantity = (float) $cart_item['quantity'];
				if ( is_finite( $parsed_quantity ) && $parsed_quantity >= 0 ) {
					$quantity = $parsed_quantity;
				}
			}

			$map[ (string) $variant_id ] = array(
				'cartItemId' => $cart_item_id,
				'quantity'   => $quantity,
				'updatedAt'  => time(),
			);
		}

		$this->set_mobo_cart_item_map( $map );
		$this->debug_log( 'cart_map_updated', array( 'map' => $map, 'mapCount' => count( $map ) ) );
		Mobo_Core_Settings::update( 'mobo_core_checkout_mobo_cart_item_map_count', count( $map ), false );
	}

	/**
	 * Get cart item ID for a MoboCore variant ID from current WooCommerce session.
	 *
	 * @param int $portal_variant_id MoboCore variant ID.
	 * @return int
	 */
	private function get_mobo_cart_item_id_for_variant( $portal_variant_id ) {
		$portal_variant_id = absint( $portal_variant_id );

		if ( $portal_variant_id <= 0 ) {
			return 0;
		}

		$map = $this->get_mobo_cart_item_map();
		$key = (string) $portal_variant_id;

		if ( ! isset( $map[ $key ] ) || ! is_array( $map[ $key ] ) ) {
			return 0;
		}

		return isset( $map[ $key ]['cartItemId'] ) ? absint( $map[ $key ]['cartItemId'] ) : 0;
	}

	/**
	 * Remove stale cart item ID mapping for a MoboCore variant.
	 *
	 * @param int $portal_variant_id MoboCore variant ID.
	 * @return void
	 */
	private function remove_mobo_cart_item_id_for_variant( $portal_variant_id ) {
		$portal_variant_id = absint( $portal_variant_id );

		if ( $portal_variant_id <= 0 ) {
			return;
		}

		$map = $this->get_mobo_cart_item_map();
		unset( $map[ (string) $portal_variant_id ] );
		$this->set_mobo_cart_item_map( $map );
	}

	/**
	 * Read current variant => cart item ID map.
	 *
	 * @return array
	 */
	private function get_mobo_cart_item_map() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return array();
		}

		$map = WC()->session->get( 'mobo_core_mobo_cart_item_map', array() );

		return is_array( $map ) ? $map : array();
	}

	/**
	 * Persist current variant => cart item ID map.
	 *
	 * @param array $map Map.
	 * @return void
	 */
	private function set_mobo_cart_item_map( $map ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		WC()->session->set( 'mobo_core_mobo_cart_item_map', is_array( $map ) ? $map : array() );
	}



	/**
	 * Legacy checkout debug option is a pre-Connection global artifact. Only the
	 * enabled Default Connection may read/migrate/delete it during rollback-safe
	 * fallback. Additional Connections fail closed when the event store is absent.
	 *
	 * @return bool
	 */
	private function legacy_mobo_debug_option_allowed() {
		if ( ! class_exists( 'Mobo_Core_Connection_Repository' ) || ! Mobo_Core_Connection_Repository::table_exists() ) {
			return true;
		}
		$runtime = Mobo_Core_Connection_Repository::get_runtime_connection();
		return is_array( $runtime ) && ! empty( $runtime['is_default'] );
	}

	/**
	 * Return recent Mobo cart debug log entries for admin UI.
	 *
	 * @return array
	 */
	public function get_mobo_debug_log() {
		if ( class_exists( 'Mobo_Core_Event_Store' ) && Mobo_Core_Event_Store::is_available() ) {
			if ( $this->legacy_mobo_debug_option_allowed() && ( ! class_exists( 'Mobo_Core_Large_Runtime_Storage' ) || Mobo_Core_Large_Runtime_Storage::legacy_fallback_allowed() ) ) { Mobo_Core_Event_Store::migrate_option_log( 'mobo_core_checkout_mobo_debug_log', 'checkout_debug', 500 ); }
			return Mobo_Core_Event_Store::latest( 'checkout_debug', 500 );
		}
		if ( ! $this->legacy_mobo_debug_option_allowed() || ( class_exists( 'Mobo_Core_Large_Runtime_Storage' ) && ! Mobo_Core_Large_Runtime_Storage::legacy_fallback_allowed() ) ) { return array(); }
		$legacy = get_option( 'mobo_core_checkout_mobo_debug_log', array() );
		return is_array( $legacy ) ? array_slice( $legacy, 0, 500 ) : array();
	}

	/**
	 * Clear Mobo cart debug log.
	 *
	 * @return void
	 */
	public function clear_mobo_debug_log() {
		if ( class_exists( 'Mobo_Core_Event_Store' ) ) {
			Mobo_Core_Event_Store::clear( 'checkout_debug' );
		}
		if ( $this->legacy_mobo_debug_option_allowed() ) {
			delete_option( 'mobo_core_checkout_mobo_debug_log' );
		}
	}

	/**
	 * Store a small sanitized debug event for Mobo cart synchronization.
	 *
	 * @param string $action Action name.
	 * @param array  $context Context.
	 * @return void
	 */
	private function debug_log( $action, $context = array() ) {
		if ( ! Mobo_Core_Settings::enabled( 'mobo_core_checkout_mobo_debug_enabled', '0' ) ) {
			return;
		}

		$session_meta = $this->get_debug_session_meta();

		$entry = array(
			'time'        => time(),
			'action'      => sanitize_key( (string) $action ),
			'session'     => isset( $session_meta['session'] ) ? $session_meta['session'] : $this->get_debug_session_id(),
			'sessionMeta' => $session_meta,
			'context'     => $this->sanitize_debug_context( is_array( $context ) ? $context : array() ),
			'requestId'   => $this->get_debug_request_id(),
			'uri'         => isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) ) : '',
		);

		if ( class_exists( 'Mobo_Core_Event_Store' ) && Mobo_Core_Event_Store::is_available() ) {
			Mobo_Core_Event_Store::append( 'checkout_debug', $entry, 500 );
			return;
		}
		if ( ! $this->legacy_mobo_debug_option_allowed() || ( class_exists( 'Mobo_Core_Large_Runtime_Storage' ) && ! Mobo_Core_Large_Runtime_Storage::legacy_fallback_allowed() ) ) { return; }
		$legacy = get_option( 'mobo_core_checkout_mobo_debug_log', array() );
		$legacy = is_array( $legacy ) ? $legacy : array();
		array_unshift( $legacy, $entry );
		$legacy = array_slice( $legacy, 0, 500 );
		if ( class_exists( 'Mobo_Core_Durable_State_Policy' ) ) {
			Mobo_Core_Durable_State_Policy::update_option_verified( 'mobo_core_checkout_mobo_debug_log', $legacy, false );
		} else {
			update_option( 'mobo_core_checkout_mobo_debug_log', $legacy, false );
		}
	}

	/**
	 * Return one request id for all debug events generated during the current PHP request.
	 *
	 * @return string
	 */
	private function get_debug_request_id() {
		if ( null === $this->debug_request_id ) {
			$this->debug_request_id = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'mobo_', true );
		}

		return $this->debug_request_id;
	}

	/**
	 * Return non-secret session metadata for debugging concurrent carts.
	 *
	 * @return array
	 */
	private function get_debug_session_meta() {
		$source          = '';
		$source_type     = 'unknown';
		$woo_customer_id = '';
		$session_cookie  = '';

		if ( function_exists( 'WC' ) && WC()->session && method_exists( WC()->session, 'get_customer_id' ) ) {
			$woo_customer_id = (string) WC()->session->get_customer_id();
		}

		if ( function_exists( 'WC' ) && WC()->session && method_exists( WC()->session, 'get_session_cookie' ) ) {
			$cookie = WC()->session->get_session_cookie();

			if ( is_array( $cookie ) && isset( $cookie[0] ) ) {
				$session_cookie = (string) $cookie[0];
			}
		}

		if ( '' !== $session_cookie ) {
			$source      = $session_cookie;
			$source_type = 'wc_session_cookie';
		} elseif ( '' !== $woo_customer_id ) {
			$source      = $woo_customer_id;
			$source_type = 'wc_customer_id';
		} else {
			$source      = is_admin() ? 'admin' : 'unknown';
			$source_type = is_admin() ? 'admin' : 'fallback';
		}

		return array(
			'session'            => substr( hash( 'sha256', $source ), 0, 12 ),
			'sourceType'         => $source_type,
			'wpUserId'           => function_exists( 'get_current_user_id' ) ? absint( get_current_user_id() ) : 0,
			'wooCustomerIdHash'  => '' !== $woo_customer_id ? substr( hash( 'sha256', $woo_customer_id ), 0, 12 ) : '',
			'wcSessionHash'      => '' !== $session_cookie ? substr( hash( 'sha256', $session_cookie ), 0, 12 ) : '',
			'wcCartHash'         => $this->get_debug_wc_cart_hash(),
			'wcCartItemCount'    => $this->get_debug_wc_cart_item_count(),
			'isAdmin'            => is_admin(),
		);
	}

	/**
	 * Return a stable non-secret identifier for the current WooCommerce session.
	 *
	 * @return string
	 */
	private function get_debug_session_id() {
		$meta = $this->get_debug_session_meta();

		return isset( $meta['session'] ) ? (string) $meta['session'] : 'unknown';
	}

	/**
	 * Return a hash of current WooCommerce cart contents for debug comparison.
	 *
	 * @return string
	 */
	private function get_debug_wc_cart_hash() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return '';
		}

		$parts = array();

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$product_id   = isset( $cart_item['product_id'] ) ? absint( $cart_item['product_id'] ) : 0;
			$variation_id = isset( $cart_item['variation_id'] ) ? absint( $cart_item['variation_id'] ) : 0;
			$quantity     = isset( $cart_item['quantity'] ) ? (float) $cart_item['quantity'] : 0;

			$parts[] = $product_id . ':' . $variation_id . ':' . $quantity;
		}

		sort( $parts );

		return empty( $parts ) ? '' : substr( hash( 'sha256', implode( '|', $parts ) ), 0, 12 );
	}

	/**
	 * Return current WooCommerce cart item count.
	 *
	 * @return int
	 */
	private function get_debug_wc_cart_item_count() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0;
		}

		return absint( WC()->cart->get_cart_contents_count() );
	}

	/**
	 * Mask Mobo cookies before storing debug data.
	 *
	 * @param array $jar Cookie jar.
	 * @return array
	 */
	private function mask_cookie_jar( $jar ) {
		$result = array();

		if ( ! is_array( $jar ) ) {
			return $result;
		}

		foreach ( $jar as $name => $value ) {
			$name  = $this->sanitize_cookie_name( (string) $name );
			$value = (string) $value;

			if ( '' === $name || '' === $value ) {
				continue;
			}

			$result[ $name ] = array(
				'hash'   => substr( hash( 'sha256', $value ), 0, 12 ),
				'length' => strlen( $value ),
			);
		}

		return $result;
	}

	/**
	 * Sanitize an API payload for debug logging.
	 *
	 * @param mixed $payload Payload.
	 * @return mixed
	 */
	private function sanitize_debug_payload( $payload ) {
		if ( null === $payload ) {
			return null;
		}

		if ( ! is_array( $payload ) ) {
			return sanitize_text_field( (string) $payload );
		}

		$allowed = array();

		foreach ( array( 'quantity', 'variant_id' ) as $key ) {
			if ( isset( $payload[ $key ] ) ) {
				$allowed[ $key ] = is_numeric( $payload[ $key ] ) ? (float) $payload[ $key ] : sanitize_text_field( (string) $payload[ $key ] );
			}
		}

		return $allowed;
	}

	/**
	 * Recursively sanitize debug context.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private function sanitize_debug_context( $value ) {
		if ( is_array( $value ) ) {
			$out = array();

			foreach ( $value as $key => $item ) {
				$key = is_string( $key ) ? sanitize_key( $key ) : absint( $key );

				if ( $this->is_sensitive_log_key( $key ) ) {
					$out[ $key ] = '[masked]';
					continue;
				}

				$out[ $key ] = $this->sanitize_debug_context( $item );
			}

			return $out;
		}

		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			return $value;
		}

		$value = sanitize_text_field( (string) $value );

		if ( strlen( $value ) > 300 ) {
			$value = substr( $value, 0, 300 ) . '...';
		}

		return $value;
	}


	/**
	 * Submit WooCommerce orders to Mobo once they enter processing.
	 *
	 * @param int       $order_id Order ID.
	 * @param string    $old_status Old status without wc- prefix.
	 * @param string    $new_status New status without wc- prefix.
	 * @param WC_Order  $order Order object.
	 * @return void
	 */
	public function handle_order_status_changed( $order_id, $old_status, $new_status, $order = null ) {
		if ( in_array( (string) $new_status, array( 'cancelled', 'refunded' ), true ) ) {
			$this->flag_sent_order_changed_after_submission( $order_id, (string) $new_status );
			/* Review2 3: nothing is to be bought: out of the held lists and notices. */
			$this->forget_held_order_indexes( absint( $order_id ) );
			/* Nothing is to be bought any more: its open dead ends are moot. */
			$this->resolve_order_problems( absint( $order_id ) );
			return;
		}
		if ( 'completed' === (string) $new_status ) {
			/* Round 6 item 2: pending -> completed inside the payment request is
			 * handled by handle_payment_complete(); every other completion (also
			 * pending -> completed by hand) goes through the one rule. */
			if ( 'pending' !== (string) $old_status || ! isset( self::$paid_in_request[ absint( $order_id ) ] ) ) {
				$this->decide_completion( absint( $order_id ) );
			}
			return;
		}
		if ( 'processing' !== (string) $new_status || 'completed' === (string) $old_status ) {
			return;
		}

		$order_object = $order instanceof WC_Order ? $order : ( function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null );
		/* A stale hook object could write blocked_* over a success saved meanwhile:
		 * judge (and write) on a fresh read. */
		$fresh_object = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null;
		if ( $fresh_object instanceof WC_Order ) {
			$order_object = $fresh_object;
		}
		/* Bought lock: a re-fired hook on a bought order never re-evaluates its
		 * scope (exclusion / quarantine / owner) nor flags it for review. */
		if ( $this->bought_order_locked( $order_object, 'status_processing' ) ) {
			$this->restore_bought_status( $order_object, 'status_processing' );
			return;
		}
		if ( $order_object instanceof WC_Order && in_array( sanitize_key( (string) $order_object->get_meta( '_mobo_order_submit_status', true ) ), array( self::COMPLETED_REVIEW_STATUS, self::UNPAID_REVIEW_STATUS ), true ) ) {
			return; // Round 5: back to processing never revives it; only the admin's Send.
		}
		/* M1: "aborted" stays final for automation when the order returns to
		 * processing (on-hold -> bought by hand -> processing is common). The
		 * administrator is told and uses Retry if it still has to be bought. */
		if ( $order_object instanceof WC_Order && 'aborted' === sanitize_key( (string) $order_object->get_meta( '_mobo_order_submit_status', true ) )
			&& ! $this->order_was_already_sent_to_mobo( $order_object ) ) {
			if ( '' === (string) $order_object->get_meta( '_mobo_order_aborted_return_noted', true ) ) {
				$order_object->update_meta_data( '_mobo_order_aborted_return_noted', time() );
				$order_object->update_meta_data( '_mobo_order_requires_review', 'yes' );
				$order_object->save_meta_data();
				$brand = $this->order_brand( $order_object );
				$order_object->add_order_note( 'سفارش دوباره به «در حال انجام» برگشت، اما پیش‌تر پیش از خرید از ' . $brand . ' متوقف شده بود. برای جلوگیری از خرید دوباره (اگر در این فاصله دستی ثبت شده باشد) خرید خودکار انجام نمی‌شود؛ اگر هنوز در ' . $brand . ' ثبت نشده، «ارسال مجدد به ' . $brand . '» را بزنید.' );
				$this->report_order_problem( $order_object, 'order_aborted_returned', 'warn', 'سفارش متوقف‌شده دوباره «در حال انجام» شد و منتظر «ارسال مجدد به ' . $brand . '» مدیر است', 'Aborted order returned to processing; automatic purchase stays off until an administrator retries.', array() );
			}
			return;
		}
		$scope        = $this->get_order_mobo_item_scope( $order_object );

		if ( 'invalid' === sanitize_key( (string) ( isset( $scope['status'] ) ? $scope['status'] : '' ) ) ) {
			/* Unknown legacy ownership must never be guessed. Keep this order completely
			 * outside remote submission and leave an informational note only. */
			$this->add_unsubmittable_order_note( absint( $order_id ), $scope, 'status_processing_invalid_scope' );
			return;
		}

		if ( ! $this->order_scope_has_mobo_items( $scope ) ) {
			$this->add_non_mobo_order_note( absint( $order_id ), $scope, 'status_processing' );
			return;
		}

		/* Mixed Mobo/non-Mobo orders and all-Mobo orders spanning more than one
		 * Connection are intentionally fail-closed. Split-order behavior is not
		 * implemented and no partial remote purchase is allowed. */
		if ( ! $this->order_scope_is_submittable( $scope ) ) {
			$held_status = sanitize_key( (string) ( $scope['status'] ?? '' ) );
			$hold_relevant = 'quarantined' === $held_status
				|| ( 'mixed' === $held_status && $this->auto_order_enabled_for_connection_ids( $scope['connectionIds'] ?? array() ) )
				/* Owner 2026-12-12: a multi-Connection cart is now paid (never block sales);
				 * the paid order is held for manual review like a mixed one. */
				|| ( 'multi_connection' === $held_status && $this->auto_order_enabled_for_connection_ids( $scope['connectionIds'] ?? array() ) )
				|| ( 'owner_pending' === $held_status && class_exists( 'Mobo_Core_Order_Submission_Policy' ) && Mobo_Core_Order_Submission_Policy::is_enabled() );
			if ( $hold_relevant && $order_object instanceof WC_Order ) {
				/* M4 / fix-checkout-1122: manual-review path (meta only; the order row is
				 * not re-saved here). owner_pending is re-resolved automatically by the
				 * recovery sweep once Custom Storage proves the owner. */
				$order_object->update_meta_data( '_mobo_order_scope_status', $held_status );
				$order_object->update_meta_data( '_mobo_order_submit_status', 'blocked_' . $held_status );
				$order_object->update_meta_data( '_mobo_order_requires_review', 'yes' );
				if ( 'owner_pending' === $held_status ) {
					$order_object->update_meta_data( '_mobo_order_owner_pending_since', time() );
				}
				$order_object->save_meta_data();
				/* Hold AND report: a held mixed/multi-Connection order reaches the problem
				 * registry (health/diagnostics), not only a private order note. */
				if ( in_array( $held_status, array( 'mixed', 'multi_connection' ), true ) ) {
					$this->report_order_problem(
						$order_object,
						'order_blocked_scope',
						'warn',
						'سفارش به‌صورت خودکار قابل خرید از ' . self::scope_brand( $scope ) . ' نیست (ترکیبی/چند منبع/قرنطینه/نامشخص) و نیاز به ثبت دستی دارد',
						'Order scope not automatically submittable: ' . $held_status,
						array( 'scopeStatus' => $held_status, 'source' => 'status_processing' )
					);
				}
			}
			$this->add_unsubmittable_order_note( absint( $order_id ), $scope, 'status_processing' );
			return;
		}

		$connection_id = absint( isset( $scope['connectionId'] ) ? $scope['connectionId'] : 0 );
		if ( $connection_id <= 0 || ! class_exists( 'Mobo_Core_Connection_Context' ) ) {
			$this->add_unsubmittable_order_note( absint( $order_id ), $scope, 'status_processing_missing_connection_context' );
			return;
		}
		/* Owner 2026-12-12: cash on delivery is not paid yet; a fake order must never
		 * spend the Source wallet. Held for the shop's Send (auto-order on only; the
		 * queue processor holds it too if auto-order is switched on later). */
		if ( $this->order_needs_unpaid_approval( $order_object ) && $this->auto_order_enabled_for_connection_ids( array( $connection_id ) ) ) {
			$this->hold_unpaid_for_review( $order_object, $scope, 'status_processing' );
			return;
		}

		/* Read the Source-owned enable flag and persist the queue under the order's
		 * owning Connection. Checkout/status hooks otherwise have no explicit Source
		 * context and would silently enqueue Connection B work into Default/A. */
		Mobo_Core_Connection_Context::run(
			$connection_id,
			function () use ( $order_id, $old_status, $new_status, $connection_id ) {
				if ( class_exists( 'Mobo_Core_Connection_Settings' ) && method_exists( 'Mobo_Core_Connection_Settings', 'consume_read_failure' ) ) {
					Mobo_Core_Connection_Settings::consume_read_failure();
				}
				if ( ! $this->is_order_submission_enabled() ) {
					/* B2-9: the switch could not be READ (DB error): keep a durable queue
					 * entry anyway; the processor re-reads the switch before any purchase. */
					if ( class_exists( 'Mobo_Core_Connection_Settings' ) && method_exists( 'Mobo_Core_Connection_Settings', 'consume_read_failure' ) && Mobo_Core_Connection_Settings::consume_read_failure() ) {
						$this->queue_mobo_order_id_for_later( absint( $order_id ), array( 'trigger' => 'status_processing_settings_read_failed', 'connectionId' => $connection_id ) );
					}
					return;
				}
				if ( $this->clone_guard_blocks_purchase() ) {
					/* S1: never queue a real Source purchase from a clone/staging copy. */
					$this->hold_order_for_clone_review( absint( $order_id ), 'status_processing' );
					return;
				}
				$this->queue_mobo_order_id_for_later(
					absint( $order_id ),
					array(
						'trigger'      => 'status_processing',
						'oldStatus'    => $old_status,
						'newStatus'    => $new_status,
						'connectionId' => $connection_id,
					)
				);
			}
		);
	}

	/**
	 * B2-2: statuses in which an automatic purchase may run. "processing" as
	 * before; "completed" only when a payment (woocommerce_payment_complete)
	 * completed the order and it was never sent - never a manual completion by
	 * the administrator, which may follow a purchase made by hand.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function order_status_allows_submission( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		$status = sanitize_key( (string) $order->get_status() );
		if ( 'processing' === $status ) {
			return true;
		}
		return 'completed' === $status && in_array( (string) $order->get_meta( '_mobo_order_paid_trigger', true ), array( 'payment_complete', 'admin_send' ), true );
	}

	/**
	 * woocommerce_payment_complete: queue a paid Mobo order whatever status the
	 * gateway or an auto-complete plugin chose (processing or completed).
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function handle_payment_complete( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null;
		if ( $this->bought_order_locked( $order, 'payment_complete' ) ) {
			$this->restore_bought_status( $order, 'payment_complete' );
			return;
		}
		if ( ! $order instanceof WC_Order || $this->order_was_already_sent_to_mobo( $order ) ) {
			return;
		}
		self::$paid_in_request[ absint( $order_id ) ] = true;
		/* H1: the trigger lets a "completed" order be bought ONLY when the gateway or
		 * an auto-complete plugin completed it at payment time. A later completion
		 * is the merchant's (see handle_order_status_changed). */
		if ( 'completed' === sanitize_key( (string) $order->get_status() ) && '' === (string) $order->get_meta( '_mobo_order_paid_trigger', true ) ) {
			$order->update_meta_data( '_mobo_order_paid_trigger', 'payment_complete' );
			$order->save_meta_data();
		}
		if ( 'completed' !== sanitize_key( (string) $order->get_status() ) || '' !== (string) $order->get_meta( '_mobo_order_submit_status', true ) ) {
			return; // processing: the status hook queues it; a known state is never overwritten.
		}
		/* pending -> completed straight away: the status hook never saw "processing". */
		$this->handle_order_status_changed( absint( $order_id ), 'pending', 'processing', $order );
	}

	/**
	 * B2-11: an order already bought at the Source was cancelled/refunded in
	 * WooCommerce: the Source order must be cancelled by hand.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $what cancelled|refunded|partially_refunded.
	 * @return void
	 */
	private function flag_sent_order_changed_after_submission( $order_id, $what ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null;
		if ( ! $order instanceof WC_Order || ! $this->order_was_already_sent_to_mobo( $order ) ) {
			return;
		}
		$labels = array( 'cancelled' => 'لغو شد', 'refunded' => 'به‌طور کامل مسترد شد', 'partially_refunded' => 'بخشی از آن مسترد شد' );
		$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
		$order->update_meta_data( '_mobo_order_changed_after_submission', array( 'what' => sanitize_key( $what ), 'at' => time() ) );
		$order->save_meta_data();
		$order->add_order_note( sprintf( 'این سفارش قبلاً در %3$s ثبت و پرداخت شده بود (Mobo Order ID: %1$s) و اکنون در ووکامرس %2$s. سفارش %3$s خودکار لغو نمی‌شود؛ در صورت نیاز آن را در %3$s لغو یا اصلاح کنید.', esc_html( (string) $order->get_meta( '_mobo_order_id', true ) ), isset( $labels[ $what ] ) ? $labels[ $what ] : $what, $this->order_brand( $order ) ) );
	}

	/**
	 * woocommerce_order_refunded.
	 *
	 * @param int $order_id Order ID.
	 * @param int $refund_id Refund ID.
	 * @return void
	 */
	public function handle_order_refunded( $order_id, $refund_id = 0 ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null;
		if ( $order instanceof WC_Order && 'refunded' !== sanitize_key( (string) $order->get_status() ) ) {
			$this->flag_sent_order_changed_after_submission( $order_id, 'partially_refunded' );
		}
	}

	/**
	 * Scheduled callback that only puts an order id into the option-backed queue.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $context Context.
	 * @return void
	 */
	public function handle_scheduled_order_queue( $order_id, $context = array() ) {
		$order_id = absint( $order_id );
		$order = $order_id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		$scope = $this->get_order_mobo_item_scope( $order );
		if ( ! $this->order_scope_is_submittable( $scope ) || ! class_exists( 'Mobo_Core_Connection_Context' ) ) {
			if ( $order_id > 0 && $this->order_scope_has_mobo_items( $scope ) ) { $this->add_unsubmittable_order_note( $order_id, $scope, 'scheduled_queue' ); }
			return;
		}
		$connection_id = absint( $scope['connectionId'] );
		Mobo_Core_Connection_Context::run(
			$connection_id,
			function () use ( $order_id, $context, $connection_id ) {
				if ( ! $this->is_order_submission_enabled() ) { return; }
				$context = is_array( $context ) ? $context : array();
				$context['connectionId'] = $connection_id;
				$next_attempt_at = isset( $context['nextAttemptAt'] ) ? absint( $context['nextAttemptAt'] ) : 0;
				unset( $context['nextAttemptAt'] );
				$this->queue_mobo_order_id_for_later( $order_id, $context, $next_attempt_at > time() ? $next_attempt_at : 0 );
			}
		);
	}

	/**
	 * WP-Cron callback. The same queue is also processed by the plugin real cron.
	 *
	 * @return void
	 */
	public function handle_scheduled_queued_order_submissions() {
		$this->process_queued_mobo_order_submissions( 1, 'wp-cron' );
	}

	/**
	 * Queue an order id without touching the WooCommerce order row.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $context Context.
	 * @param int   $next_attempt_at Optional epoch before which the row is not claimable (deferral backoff).
	 * @return bool
	 */
	private function queue_mobo_order_id_for_later( $order_id, $context = array(), $next_attempt_at = 0 ) {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 ) {
			return false;
		}
		$next_attempt_at = absint( $next_attempt_at );

		$token = str_replace( '-', '', wp_generate_uuid4() );
		$locked = $this->with_order_queue_state_lock(
			function () use ( $order_id, $context, $token, $next_attempt_at ) {
				$item = array(
					'orderId'    => $order_id,
					'queueToken' => $token,
					'queuedAt'   => time(),
					'gen'        => self::ORDER_QUEUE_ROW_GEN,
					'context'    => $this->sanitize_order_log_value( is_array( $context ) ? $context : array() ),
				);
				if ( $next_attempt_at > 0 ) {
					/* Mirrored into the indexed available_at column by the row store. */
					$item['nextAttemptAt'] = $next_attempt_at;
				}
				if ( class_exists( 'Mobo_Core_Work_Queue_Store' ) && Mobo_Core_Work_Queue_Store::is_available() ) {
					return $this->primary_order_row_store_ready()
						&& $this->order_queue_lock_still_owned()
						&& Mobo_Core_Work_Queue_Store::put( self::ORDER_QUEUE_TYPE, (string) $order_id, $item );
				}
				$queue = $this->get_option_backed_order_queue();
				$queue[ (string) $order_id ] = $item;
				if ( ! $this->order_queue_lock_still_owned() ) { return false; }
				return $this->save_option_backed_order_queue( $queue );
			}
		);

		if ( true !== $locked ) {
			/*
			 * Do not depend on WP-Cron for durability. Sites commonly disable WP-Cron
			 * and run only Mobo's Real Cron/Self Runner. A unique recovery option can
			 * be discovered by that runner without touching the WC_Order during the
			 * status-transition hook and without a shared read-modify-write race.
			 */
			$persisted = $this->persist_order_queue_recovery_marker( $order_id, $context, $token, $next_attempt_at );
			if ( function_exists( 'wp_schedule_single_event' ) ) {
				$scheduled_context = is_array( $context ) ? $context : array();
				if ( $next_attempt_at > 0 ) { $scheduled_context['nextAttemptAt'] = $next_attempt_at; }
				wp_schedule_single_event( time() + 10, 'mobo_core_queue_mobo_order_submission', array( $order_id, $scheduled_context ) );
			}
			if ( $persisted && class_exists( 'Mobo_Core_Self_Runner' ) ) {
				Mobo_Core_Self_Runner::kick( 'order-submission-recovery', false );
			}
			return $persisted;
		}

		if ( class_exists( 'Mobo_Core_Self_Runner' ) ) {
			Mobo_Core_Self_Runner::kick( 'order-submission-queued', false );
		}

		return true;
	}

	/** Legacy wp_options order-queue fallback is safe only for a single enabled Connection. @return bool */
	private function legacy_order_queue_fallback_allowed() {
		if ( class_exists( 'Mobo_Core_Large_Runtime_Storage' ) && ! Mobo_Core_Large_Runtime_Storage::legacy_fallback_allowed() ) { return false; }
		if ( class_exists( 'Mobo_Core_Connection_Context' ) && method_exists( 'Mobo_Core_Connection_Context', 'legacy_default_owner_allowed' ) && ! Mobo_Core_Connection_Context::legacy_default_owner_allowed() ) { return false; }
		if ( class_exists( 'Mobo_Core_Connection_Repository' ) && Mobo_Core_Connection_Repository::table_exists() && Mobo_Core_Connection_Repository::count_enabled() > 1 ) { return false; }
		return true;
	}

	/**
	 * PERF06: keep terminal Default-only legacy import ahead of direct primary
	 * row operations. Incomplete cutover is never interpreted as an empty queue.
	 */
	private function primary_order_row_store_ready() {
		if ( ! class_exists( 'Mobo_Core_Work_Queue_Store' ) || ! Mobo_Core_Work_Queue_Store::is_available() ) { return false; }
		if ( ( ! class_exists( 'Mobo_Core_Large_Runtime_Storage' ) || Mobo_Core_Large_Runtime_Storage::legacy_fallback_allowed() )
			&& ! Mobo_Core_Work_Queue_Store::migrate_option_map( 'mobo_core_mobo_order_submission_queue', self::ORDER_QUEUE_TYPE ) ) { return false; }
		return true;
	}

	/**
	 * Persist an independent recovery marker when the shared queue lock is busy.
	 *
	 * @param int    $order_id Order ID.
	 * @param array  $context Context.
	 * @param string $token Queue token.
	 * @return bool
	 */
	private function persist_order_queue_recovery_marker( $order_id, $context, $token, $next_attempt_at = 0 ) {
		$order_id = absint( $order_id );
		$token    = preg_replace( '/[^a-zA-Z0-9]/', '', (string) $token );
		if ( $order_id <= 0 || '' === $token ) {
			return false;
		}

		$key = $order_id . '_' . substr( strtolower( $token ), 0, 24 );
		$value = array(
			'orderId'    => $order_id,
			'queueToken' => $token,
			'queuedAt'   => time(),
			'gen'        => self::ORDER_QUEUE_ROW_GEN,
			'context'    => $this->sanitize_order_log_value( is_array( $context ) ? $context : array() ),
		);
		if ( absint( $next_attempt_at ) > 0 ) {
			$value['nextAttemptAt'] = absint( $next_attempt_at );
		}

		if ( class_exists( 'Mobo_Core_Work_Queue_Store' ) && Mobo_Core_Work_Queue_Store::is_available() ) {
			return Mobo_Core_Work_Queue_Store::put( self::ORDER_RECOVERY_QUEUE_TYPE, $key, $value );
		}
		if ( ! $this->legacy_order_queue_fallback_allowed() ) { return false; }
		$option = self::ORDER_RECOVERY_OPTION_PREFIX . $key;
		return class_exists( 'Mobo_Core_Durable_State_Policy' )
			? Mobo_Core_Durable_State_Policy::update_option_verified( $option, $value, false )
			: update_option( $option, $value, false );
	}

	/**
	 * Read a bounded set of independent order recovery markers.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	private function get_order_queue_recovery_items( $limit ) {
		$limit = max( 1, min( 10, absint( $limit ) ) );
		$this->order_recovery_read_failed = false;
		if ( ! class_exists( 'Mobo_Core_Work_Queue_Store' ) || ! Mobo_Core_Work_Queue_Store::is_available() ) {
			if ( ! $this->legacy_order_queue_fallback_allowed() ) { return array(); }
			global $wpdb;
			$like  = $wpdb->esc_like( self::ORDER_RECOVERY_OPTION_PREFIX ) . '%';
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d", $like, $limit ) );
			$out   = array();
			foreach ( is_array( $names ) ? $names : array() as $name ) {
				$item = get_option( $name, array() );
				$order_id = is_array( $item ) && isset( $item['orderId'] ) ? absint( $item['orderId'] ) : 0;
				if ( $order_id <= 0 ) { delete_option( $name ); continue; }
				if ( isset( $item['nextAttemptAt'] ) && absint( $item['nextAttemptAt'] ) > time() ) { continue; } // Deferral backoff.
				$out[] = array(
					'queueKey' => null, 'queueToken' => '',
					'recoveryKey' => substr( (string) $name, strlen( self::ORDER_RECOVERY_OPTION_PREFIX ) ),
					'orderId' => $order_id,
					'context' => isset( $item['context'] ) && is_array( $item['context'] ) ? $item['context'] : array(),
					'legacyRow' => $this->order_queue_row_is_legacy( $item ),
					'queuedAt'  => isset( $item['queuedAt'] ) ? absint( $item['queuedAt'] ) : 0,
				);
			}
			return $out;
		}
		/* Migrate any pre-10.33.92 independent recovery options before reading rows. */
		if ( class_exists( 'Mobo_Core_State_Store' ) && ( ! class_exists( 'Mobo_Core_Large_Runtime_Storage' ) || Mobo_Core_Large_Runtime_Storage::legacy_fallback_allowed() ) ) {
			Mobo_Core_State_Store::migrate_option_prefix( self::ORDER_RECOVERY_OPTION_PREFIX, 10000 );
			foreach ( Mobo_Core_State_Store::list_prefix( self::ORDER_RECOVERY_OPTION_PREFIX, 10000 ) as $legacy_key => $legacy_item ) {
				if ( ! is_array( $legacy_item ) || empty( $legacy_item['orderId'] ) ) {
					Mobo_Core_State_Store::delete( $legacy_key );
					continue;
				}
				$key = substr( $legacy_key, strlen( self::ORDER_RECOVERY_OPTION_PREFIX ) );
				if ( Mobo_Core_Work_Queue_Store::put( self::ORDER_RECOVERY_QUEUE_TYPE, $key, $legacy_item ) ) {
					Mobo_Core_State_Store::delete( $legacy_key );
				}
			}
		}
		/* PERF04: only the requested page is loaded/decoded. Do not process a partial
		 * page when any row on it has failed the digest/payload check. Only due rows
		 * (available_at reached) are read so a backed-off marker cannot block later ones. */
		$page = Mobo_Core_Work_Queue_Store::first_due_rows_checked( self::ORDER_RECOVERY_QUEUE_TYPE, $limit );
		$this->order_recovery_read_failed = 'ok' !== $page['status'];
		if ( $this->order_recovery_read_failed ) {
			return array();
		}
		$out  = array();
		foreach ( $page['rows'] as $key => $row ) {
			$item = $row['payload'];
			$order_id = is_array( $item ) && isset( $item['orderId'] ) ? absint( $item['orderId'] ) : 0;
			if ( $order_id <= 0 ) {
				Mobo_Core_Work_Queue_Store::delete_key_if_hash( self::ORDER_RECOVERY_QUEUE_TYPE, $key, $row['payload_hash'] );
				continue;
			}
			$out[] = array(
				'queueKey'       => null,
				'queueToken'     => '',
				'recoveryKey'    => (string) $key,
				'recoveryHash'   => (string) $row['payload_hash'],
				'orderId'        => $order_id,
				'context'        => isset( $item['context'] ) && is_array( $item['context'] ) ? $item['context'] : array(),
				'legacyRow'      => $this->order_queue_row_is_legacy( $item ),
				'queuedAt'       => isset( $item['queuedAt'] ) ? absint( $item['queuedAt'] ) : 0,
			);
		}
		return $out;
	}

	/**
	 * Remove the exact durable marker(s) owned by one queue snapshot.
	 *
	 * @param array $queue_item Queue item.
	 * @return void
	 */
	private function cleanup_order_queue_item( $queue_item ) {
		if ( ! is_array( $queue_item ) ) {
			return;
		}
		if ( array_key_exists( 'queueKey', $queue_item ) && null !== $queue_item['queueKey'] ) {
			$this->remove_order_queue_item_if_token_matches( $queue_item['queueKey'], isset( $queue_item['queueToken'] ) ? $queue_item['queueToken'] : '', isset( $queue_item['queueHash'] ) ? $queue_item['queueHash'] : '' );
		}
		if ( ! empty( $queue_item['recoveryKey'] ) ) {
			$recovery_key = (string) $queue_item['recoveryKey'];
			if ( class_exists( 'Mobo_Core_Work_Queue_Store' ) && Mobo_Core_Work_Queue_Store::is_available() ) {
				/* Never erase an emergency marker that was re-enqueued after this
				 * snapshot was read. Its exact payload hash is the cleanup preimage. */
				if ( ! empty( $queue_item['recoveryHash'] ) ) {
					Mobo_Core_Work_Queue_Store::delete_key_if_hash( self::ORDER_RECOVERY_QUEUE_TYPE, $recovery_key, $queue_item['recoveryHash'] );
				}
			} elseif ( $this->legacy_order_queue_fallback_allowed() ) {
				Mobo_Core_Settings::delete( self::ORDER_RECOVERY_OPTION_PREFIX . $recovery_key );
			}
		}
	}

	/**
	 * Execute a very short queue-state mutation under a runtime lock.
	 *
	 * @param callable $callback Callback.
	 * @return mixed|false
	 */
	private function with_order_queue_state_lock( $callback ) {
		if ( ! is_callable( $callback ) ) {
			return false;
		}

		/*
		 * Queue persistence is a millisecond-scale state mutation, not runtime work.
		 * It must remain writable while an upgrade barrier is draining workers, otherwise
		 * an order status transition can be lost before the new plugin version starts.
		 * A connection-scoped MySQL/MariaDB advisory lock gives us atomic read-modify-write
		 * without participating in Mobo_Core_Lock's upgrade barrier.
		 */
		global $wpdb;
		$connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		if ( $connection_id <= 0 ) { return false; }
		$db_name   = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
		$lock_name = 'mobo_order_q_' . substr( hash( 'sha256', $db_name . '|' . (string) $wpdb->prefix . '|' . $connection_id ), 0, 40 );
		/* GET_LOCK() belongs to the MySQL session. wpdb silently reconnects after
		 * "server has gone away" (wait_timeout, proxy idle kill, max_allowed_packet),
		 * and the new session no longer owns the lock while another worker may take
		 * it. Record the owning CONNECTION_ID() with the acquisition and re-prove it
		 * with IS_USED_LOCK() before every queue write and after the callback. */
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d) AS acquired, CONNECTION_ID() AS cid', $lock_name, 2 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic option queue guard.
		$acquired = is_array( $row ) && array_key_exists( 'acquired', $row ) ? (string) $row['acquired'] : '';
		$owner    = is_array( $row ) && isset( $row['cid'] ) ? absint( $row['cid'] ) : 0;
		if ( '1' !== $acquired ) {
			return false;
		}
		if ( $owner <= 0 ) {
			/* Ownership cannot be proven later: never run the queue mutation. */
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the unprovable guard.
			return false;
		}

		$previous_lock = $this->active_order_queue_lock;
		$this->active_order_queue_lock = array( 'name' => $lock_name, 'cid' => $owner );
		try {
			$result = call_user_func( $callback );
			if ( ! $this->order_queue_lock_still_owned() ) {
				/* A reconnect happened during the mutation: report failure so callers
				 * fall back to their durable recovery path instead of assuming the
				 * read-modify-write was exclusive. */
				return false;
			}
			return $result;
		} finally {
			if ( $this->order_queue_lock_still_owned() ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the connection-scoped queue guard.
			}
			$this->active_order_queue_lock = $previous_lock;
		}
	}

	/**
	 * Whether this request's MySQL session still owns the held order-queue lock.
	 * False after a silent wpdb reconnect (new CONNECTION_ID()) or when no lock is
	 * held. Never throws; any read failure counts as lost ownership.
	 *
	 * @return bool
	 */
	private function order_queue_lock_still_owned() {
		global $wpdb;
		$lock = $this->active_order_queue_lock;
		if ( ! is_array( $lock ) || empty( $lock['name'] ) || absint( $lock['cid'] ?? 0 ) <= 0 || ! is_object( $wpdb ) ) {
			return false;
		}
		$holder = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', (string) $lock['name'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Ownership proof for the queue guard.
		$owned  = null !== $holder && '' !== (string) $holder && absint( $holder ) === absint( $lock['cid'] );
		if ( ! $owned ) {
			$this->debug_log( 'order_queue_lock_lost', array( 'expectedConnection' => absint( $lock['cid'] ), 'holder' => null === $holder ? 'none' : absint( $holder ) ) );
		}
		return $owned;
	}

	/**
	 * Stable token for a queue snapshot, including pre-token legacy rows.
	 *
	 * @param mixed  $item Queue item.
	 * @param string $key Queue key.
	 * @return string
	 */
	private function order_queue_item_token( $item, $key ) {
		if ( is_array( $item ) && ! empty( $item['queueToken'] ) ) {
			return sanitize_text_field( (string) $item['queueToken'] );
		}
		$encoded = wp_json_encode( array( 'key' => (string) $key, 'item' => $item ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return 'legacy-' . sha1( false === $encoded ? serialize( $item ) : $encoded );
	}

	/**
	 * Remove only the exact queue snapshot processed by this worker.
	 * A concurrent re-enqueue of the same order receives a new token and is preserved.
	 *
	 * @param string|int $key Queue key.
	 * @param string     $expected_token Snapshot token.
	 * @return bool
	 */
	private function remove_order_queue_item_if_token_matches( $key, $expected_token, $snapshot_hash = '' ) {
		$key            = (string) $key;
		$expected_token = sanitize_text_field( (string) $expected_token );
		if ( '' === $key || '' === $expected_token ) { return false; }

		$result = $this->with_order_queue_state_lock(
			function () use ( $key, $expected_token, $snapshot_hash ) {
				if ( class_exists( 'Mobo_Core_Work_Queue_Store' ) && Mobo_Core_Work_Queue_Store::is_available() ) {
					if ( ! $this->primary_order_row_store_ready() ) { return false; }
					$read = Mobo_Core_Work_Queue_Store::read_one_checked( self::ORDER_QUEUE_TYPE, $key );
					if ( 'missing' === $read['status'] ) { return true; }
					if ( 'ok' !== $read['status'] ) { return false; }
					$current_token = $this->order_queue_item_token( $read['row']['payload'], $key );
					if ( ! hash_equals( $expected_token, $current_token ) ) { return false; }
					$hash = (string) $read['row']['payload_hash'];
					if ( '' !== $snapshot_hash && ! hash_equals( (string) $snapshot_hash, $hash ) ) { return false; }
					if ( ! $this->order_queue_lock_still_owned() ) { return false; }
					return Mobo_Core_Work_Queue_Store::delete_key_if_hash( self::ORDER_QUEUE_TYPE, $key, $hash );
				}
				$queue = $this->get_option_backed_order_queue();
				if ( ! array_key_exists( $key, $queue ) ) { return true; }
				$current_token = $this->order_queue_item_token( $queue[ $key ], $key );
				if ( ! hash_equals( $expected_token, $current_token ) ) { return false; }
				unset( $queue[ $key ] );
				if ( ! $this->order_queue_lock_still_owned() ) { return false; }
				return $this->save_option_backed_order_queue( $queue );
			}
		);
		return true === $result;
	}

	/**
	 * Read the option-backed queue.
	 *
	 * @return array
	 */
	private function get_option_backed_order_queue() {
		if ( class_exists( 'Mobo_Core_Work_Queue_Store' ) && Mobo_Core_Work_Queue_Store::is_available() ) {
			if ( ! class_exists( 'Mobo_Core_Large_Runtime_Storage' ) || Mobo_Core_Large_Runtime_Storage::legacy_fallback_allowed() ) { Mobo_Core_Work_Queue_Store::migrate_option_map( 'mobo_core_mobo_order_submission_queue', self::ORDER_QUEUE_TYPE ); }
			return Mobo_Core_Work_Queue_Store::load_map( self::ORDER_QUEUE_TYPE );
		}
		if ( ! $this->legacy_order_queue_fallback_allowed() ) { return array(); }
		$legacy = get_option( 'mobo_core_mobo_order_submission_queue', array() );
		return is_array( $legacy ) ? $legacy : array();
	}

	/**
	 * Persist the option-backed queue.
	 *
	 * @param array $queue Queue.
	 * @return bool
	 */
	private function save_option_backed_order_queue( $queue ) {
		$queue = is_array( $queue ) ? $queue : array();
		if ( class_exists( 'Mobo_Core_Work_Queue_Store' ) && Mobo_Core_Work_Queue_Store::is_available() ) {
			return Mobo_Core_Work_Queue_Store::replace_map( self::ORDER_QUEUE_TYPE, $queue );
		}
		if ( ! $this->legacy_order_queue_fallback_allowed() ) { return false; }
		return class_exists( 'Mobo_Core_Durable_State_Policy' )
			? Mobo_Core_Durable_State_Policy::update_option_verified( 'mobo_core_mobo_order_submission_queue', $queue, false )
			: update_option( 'mobo_core_mobo_order_submission_queue', $queue, false );
	}

	/**
	 * Queue an order for async Mobo submission.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $context Context.
	 * @return bool|WP_Error
	 */
	private function queue_mobo_order_submission( $order, $context = array() ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_invalid_order', 'Invalid WooCommerce order.' );
		}

		if ( ! $this->order_status_allows_submission( $order ) ) {
			return new WP_Error( 'mobo_core_order_not_processing', 'Order is not processing.' );
		}

		if ( $this->order_was_already_sent_to_mobo( $order ) ) {
			return false;
		}

		if ( $this->clone_guard_blocks_purchase() ) {
			$this->hold_order_for_clone_review( $order, 'queue_request' );
			return new WP_Error( 'mobo_core_clone_guard_blocked', Mobo_Core_Clone_Guard::blocked_message() );
		}

		$scope = $this->get_order_mobo_item_scope( $order );
		if ( ! $this->order_scope_has_mobo_items( $scope ) ) {
			$this->mark_order_as_not_mobo( $order, $scope, 'queue_request' );
			return new WP_Error( 'mobo_core_order_not_mobo', 'این سفارش مربوط به ' . self::scope_brand( $scope ) . ' نیست.' );
		}
		if ( ! $this->order_scope_is_submittable( $scope ) ) {
			$this->mark_order_scope_unsubmittable( $order, $scope, 'queue_request' );
			return new WP_Error( 'mobo_core_order_scope_not_submittable', 'این سفارش طبق سیاست فعلی قابل ارسال خودکار به ' . self::scope_brand( $scope ) . ' نیست.' );
		}
		$connection_block_reason = $this->get_order_submission_connection_block_reason( $scope );
		if ( '' !== $connection_block_reason ) {
			$this->append_order_log( $order, 'order_submission_money_or_connection_blocked', array(
				'reason' => $connection_block_reason,
				'connectionId' => absint( $scope['connectionId'] ?? 0 ),
			) );
			return new WP_Error( 'mobo_core_order_connection_blocked', $connection_block_reason );
		}

		$status = (string) $order->get_meta( '_mobo_order_submit_status', true );
		if ( in_array( $status, array( 'queued', 'running', 'uncertain' ), true ) ) {
			return false;
		}
		if ( $this->order_needs_unpaid_approval( $order ) ) {
			$this->hold_unpaid_for_review( $order, $scope, sanitize_key( (string) ( $context['trigger'] ?? 'queue_request' ) ) );
			return new WP_Error( 'mobo_core_order_unpaid_needs_approval', 'این سفارش پرداخت در محل است و تا تأیید مدیر فروشگاه از ' . self::scope_brand( $scope ) . ' خریده نمی‌شود.' );
		}

		$order->update_meta_data( '_mobo_order_submit_queued', 'yes' );
		$order->update_meta_data( '_mobo_order_submit_queued_at', time() );
		$order->update_meta_data( '_mobo_order_submit_status', 'queued' );
		$order->update_meta_data( '_mobo_order_submit_context', $this->sanitize_order_log_value( $context ) );
		$order->delete_meta_data( '_mobo_order_last_error_code' );
		$order->delete_meta_data( '_mobo_order_last_error' );
		$order->save();
		$this->resolve_order_problems( $order );

		$this->append_order_log( $order, 'order_submission_queued', array( 'context' => $context ) );

		if ( class_exists( 'Mobo_Core_Self_Runner' ) ) {
			Mobo_Core_Self_Runner::kick( 'order-submission-queued', false );
		}

		return true;
	}

	/**
	 * fix-checkout-1122: bounded recovery of paid orders that automation parked
	 * for reasons that can clear by themselves. Runs inside the owning
	 * Connection, at most every RECOVERY_SWEEP_INTERVAL seconds, for orders of the
	 * last RECOVERY_SWEEP_MAX_AGE_DAYS days:
	 *  - failed "money_contract_incompatible" once signed provisioning arrived;
	 *  - failed "mobo_identity_incomplete" once a sync completed the identity;
	 *  - blocked_owner_pending once Custom Storage proves the owner;
	 *  - price_review once the synced Source price is acceptable again.
	 * Money safety: an order is re-queued only when no remote attempt evidence
	 * exists (attempt state "none", not already sent) and through
	 * queue_mobo_order_submission(), which re-applies every submission guard;
	 * the purchase itself re-checks the Source cart and price before Wallet.
	 * Each order is re-queued at most MAX_AUTO_RECHECKS times.
	 *
	 * @return array{checked:int,requeued:int}
	 */
	private function maybe_run_held_order_recovery_sweep() {
		$out = array( 'checked' => 0, 'requeued' => 0 );
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_order' ) ) {
			return $out;
		}
		$connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		if ( $this->clone_guard_blocks_purchase() ) {
			return $out;
		}
		/* Paid orders from the migration window are caught up on every pass while
		 * the window marker exists (bounded, deleted when done), not throttled. */
		if ( false !== get_option( 'mobo_core_migration_order_window', false ) ) {
			$out['migrationWindow'] = $this->catch_up_migration_window_orders( $connection_id );
		}
		$marker = 'mobo_core_order_recovery_sweep_at_' . $connection_id;
		$last   = absint( get_option( $marker, 0 ) );
		if ( $last > 0 && ( time() - $last ) < self::RECOVERY_SWEEP_INTERVAL ) {
			return $out;
		}
		update_option( $marker, time(), false );
		/* meta_key/meta_value (not meta_query): supported by HPOS and by the
		 * legacy posts order store, which silently ignores meta_query. */
		$ids = array();
		/* L4: a per-status cursor pages past orders that cannot be recovered (yet),
		 * so they no longer starve newer recoverable ones; it wraps at the end. */
		$cursor_option = 'mobo_core_order_recovery_sweep_cursor_' . $connection_id;
		$cursors       = get_option( $cursor_option, array() );
		$cursors       = is_array( $cursors ) ? $cursors : array();
		foreach ( array( 'failed', 'price_review', 'blocked_owner_pending' ) as $held_status ) {
			$offset = absint( $cursors[ $held_status ] ?? 0 );
			$found  = wc_get_orders(
				array(
					'limit'        => self::RECOVERY_SWEEP_LIMIT,
					'offset'       => $offset,
					'status'       => array( 'processing' ),
					'date_created' => '>' . ( time() - min( self::RECOVERY_SWEEP_MAX_AGE_DAYS * DAY_IN_SECONDS, $this->max_auto_submit_age_seconds() ) ),
					'meta_key'     => '_mobo_order_submit_status', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded, throttled recovery lookup.
					'meta_value'   => $held_status, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- bounded, throttled recovery lookup.
					'orderby'      => 'date',
					'order'        => 'ASC',
					'return'       => 'ids',
				)
			);
			$found = is_array( $found ) ? $found : array();
			$cursors[ $held_status ] = count( $found ) < self::RECOVERY_SWEEP_LIMIT ? 0 : $offset + count( $found );
			$ids = array_merge( $ids, $found );
		}
		update_option( $cursor_option, $cursors, false );
		foreach ( $ids as $order_id ) {
			if ( $out['checked'] >= self::RECOVERY_SWEEP_LIMIT ) {
				break;
			}
			$order = wc_get_order( absint( $order_id ) );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$reason = $this->held_order_recovery_reason( $order, $connection_id );
			if ( '' === $reason ) {
				continue;
			}
			$out['checked']++;
			if ( $this->requeue_recovered_order( $order, $reason, $connection_id ) ) {
				$out['requeued']++;
			}
		}
		return $out;
	}

	/**
	 * fix-checkout-1122: orders paid while the plugin database migration was
	 * still running were not queued (the per-Connection settings that carry the
	 * auto-order switch did not exist yet, so the checkout/order hooks were not
	 * active). After the migration, queue exactly those orders once - only when
	 * auto order was on in the pre-upgrade settings and only for orders created
	 * inside the recorded window, never older orders. Every queue guard applies.
	 *
	 * @param int $connection_id Current Connection.
	 * @return array{checked:int,queued:int,held:int}
	 */
	private function catch_up_migration_window_orders( $connection_id ) {
		$out    = array( 'checked' => 0, 'queued' => 0, 'held' => 0 );
		$window = get_option( 'mobo_core_migration_order_window', false );
		if ( ! is_array( $window ) || ! defined( 'MOBO_CORE_VERSION' ) || MOBO_CORE_VERSION !== (string) get_option( 'mobo_core_db_version', '' ) ) {
			return $out; // No window, or the migration has not finished yet.
		}
		if ( empty( $window['until'] ) ) {
			$window['until'] = time();
			update_option( 'mobo_core_migration_order_window', $window, false );
		}
		$since = absint( $window['since'] ?? 0 );
		$until = absint( $window['until'] );
		if ( empty( $window['legacyAutoOrder'] ) || empty( $window['settingsPending'] ) || $since <= 0 || time() - $until > 7 * DAY_IN_SECONDS ) {
			delete_option( 'mobo_core_migration_order_window' );
			return $out;
		}
		/* The window is short: page through its processing orders by date and
		 * filter in PHP (portable across HPOS and the legacy posts store). */
		/* L4: per-Connection cursor. A foreign order no longer resets a shared
		 * cursor (multi-Connection sites looped on page 1); the window closes when
		 * this Connection and every owner seen in it finished. */
		$cid   = absint( $connection_id );
		$conn  = isset( $window['conn'][ $cid ] ) && is_array( $window['conn'][ $cid ] )
			? $window['conn'][ $cid ]
			: array( 'cursor' => absint( $window['cursor'] ?? 0 ), 'final' => ! empty( $window['final'] ) );
		if ( ! empty( $conn['done'] ) ) {
			return $out;
		}
		$cursor  = absint( $conn['cursor'] ?? 0 );
		$page    = wc_get_orders(
			array(
				'limit'        => self::RECOVERY_SWEEP_LIMIT * 2,
				'offset'       => $cursor,
				'status'       => array( 'processing' ),
				'date_created' => ( $since - 120 ) . '...' . ( $until + 120 ),
				'orderby'      => 'ID',
				'order'        => 'ASC',
				'return'       => 'ids',
			)
		);
		$page = is_array( $page ) ? $page : array();
		if ( empty( $page ) ) {
			if ( empty( $conn['final'] ) && $cursor > 0 ) {
				/* One last scan from the start: orders leaving "processing" while we
				 * paged can shift offsets; handled orders carry a marker anyway. */
				$conn['cursor'] = 0;
				$conn['final']  = true;
				$window['conn'][ $cid ] = $conn;
				update_option( 'mobo_core_migration_order_window', $window, false );
				return $out;
			}
			$conn['done']           = true;
			$window['conn'][ $cid ] = $conn;
			$owners                 = array_keys( isset( $window['owners'] ) && is_array( $window['owners'] ) ? $window['owners'] : array() );
			$owners[]               = $cid;
			foreach ( array_unique( array_map( 'absint', $owners ) ) as $owner_id ) {
				if ( empty( $window['conn'][ $owner_id ]['done'] ) ) {
					update_option( 'mobo_core_migration_order_window', $window, false );
					return $out; // Another owner's pass still has to read the window.
				}
			}
			delete_option( 'mobo_core_migration_order_window' );
			return $out;
		}
		$conn['cursor']         = $cursor + count( $page );
		$window['conn'][ $cid ] = $conn;
		update_option( 'mobo_core_migration_order_window', $window, false );
		foreach ( $page as $order_id ) {
			$order = wc_get_order( absint( $order_id ) );
			if ( ! $order instanceof WC_Order || '' !== (string) $order->get_meta( '_mobo_order_submit_status', true ) || '' !== (string) $order->get_meta( '_mobo_order_window_checked', true ) ) {
				continue;
			}
			if ( $this->order_was_already_sent_to_mobo( $order ) || 'none' !== $this->get_order_submission_attempt_state( $order ) ) {
				if ( $order instanceof WC_Order ) {
					$order->update_meta_data( '_mobo_order_window_checked', 'skip' );
					$order->save();
				}
				continue;
			}
			$scope = $this->get_order_mobo_item_scope( $order );
			if ( ! $this->order_scope_has_mobo_items( $scope ) ) {
				$order->update_meta_data( '_mobo_order_window_checked', 'not_mobo' );
				$order->save();
				continue;
			}
			$owner = absint( $scope['connectionId'] ?? 0 );
			if ( $owner > 0 && $owner !== absint( $connection_id ) ) {
				/* The owning Connection's pass handles it with its own cursor. */
				$window['owners'][ $owner ] = true;
				update_option( 'mobo_core_migration_order_window', $window, false );
				continue;
			}
			$out['checked']++;
			$order->update_meta_data( '_mobo_order_window_checked', 'yes' );
			$order->save();
			if ( ! $this->order_scope_is_submittable( $scope ) ) {
				$this->mark_order_scope_unsubmittable( $order, $scope, 'migration_window_catchup' );
				$out['held']++;
				continue;
			}
			/* G1: a migration that ran longer than 24 h must not buy orders the
			 * post-upgrade catch-up reports as "no automatic purchase". */
			if ( $this->upgrade_order_exceeds_auto_window( $order, $since ) ) {
				$this->hold_upgrade_order_locked( absint( $order->get_id() ), 'upgrade_gap', 'migration_window_catchup' );
				$out['held']++;
				continue;
			}
			$queued = $this->queue_mobo_order_submission( $order, array( 'trigger' => 'migration_window_catchup', 'connectionId' => absint( $connection_id ) ) );
			if ( true === $queued ) {
				$this->queue_mobo_order_id_for_later( absint( $order->get_id() ), array( 'trigger' => 'migration_window_catchup', 'connectionId' => absint( $connection_id ) ) );
				$brand = $this->order_brand( $order );
				$order->add_order_note( 'این سفارش هنگام به‌روزرسانی پایگاه داده افزونه ثبت شد و در آن لحظه وارد صف ' . $brand . ' نشد. پس از پایان به‌روزرسانی، افزونه آن را یک بار در صف ثبت در ' . $brand . ' قرار داد (همه کنترل‌های قیمت و موجودی پیش از پرداخت اجرا می‌شود).' );
				$out['queued']++;
				continue;
			}
			$out['held']++;
			$fresh = wc_get_order( absint( $order->get_id() ) );
			if ( ! $fresh instanceof WC_Order || '' !== (string) $fresh->get_meta( '_mobo_order_submit_status', true ) ) {
				continue; // The guard already recorded a state (e.g. clone review).
			}
			$money = class_exists( 'Mobo_Core_Money_Policy' ) ? Mobo_Core_Money_Policy::assert_compatible( $connection_id, true ) : true;
			if ( is_wp_error( $money ) ) {
				/* Re-sent automatically once signed provisioning arrives (finding 6). */
				$this->fail_mobo_order_submission( $fresh, 'money_contract_incompatible', $money->get_error_message() );
				continue;
			}
			$fresh->update_meta_data( '_mobo_order_submit_status', 'blocked_window_catchup' );
			$fresh->update_meta_data( '_mobo_order_requires_review', 'yes' );
			$fresh->save();
			$fresh->add_order_note( 'این سفارش هنگام به‌روزرسانی افزونه ثبت شد و بعد از آن هم به‌صورت خودکار قابل ارسال به ' . $this->order_brand( $fresh ) . ' نبود: ' . ( is_wp_error( $queued ) ? $queued->get_error_message() : 'شرایط ارسال برقرار نیست' ) . ' لطفاً بررسی و در صورت نیاز ارسال مجدد کنید.' );
		}
		return $out;
	}

	/** @return int Per-Connection maximum age (seconds) of an automatically bought order. */
	private function max_auto_submit_age_seconds() {
		return 3600 * Mobo_Core_Settings::get_int( self::OPTION_MAX_AUTO_AGE_HOURS, self::DEFAULT_MAX_AUTO_AGE_HOURS, 1, 720 );
	}

	/**
	 * Order age reference: payment time, else creation time.
	 *
	 * @param WC_Order $order Order.
	 * @return int Unix time (0 when unknown).
	 */
	private function order_age_reference( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return 0;
		}
		foreach ( array( 'get_date_paid', 'get_date_created' ) as $getter ) {
			if ( method_exists( $order, $getter ) ) {
				$date = $order->{$getter}();
				if ( is_object( $date ) && method_exists( $date, 'getTimestamp' ) && $date->getTimestamp() > 0 ) {
					return (int) $date->getTimestamp();
				}
			}
		}
		return 0;
	}

	/**
	 * Whether an order is too old to be bought automatically. An unknown age
	 * counts as too old (fail closed to the administrator, never to a purchase).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function order_exceeds_auto_submit_age( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return true;
		}
		$override = $order->get_meta( '_mobo_order_stale_override', true );
		if ( is_array( $override ) && ! empty( $override['at'] ) ) {
			return false; // An administrator explicitly released this order.
		}
		$reference = $this->order_age_reference( $order );
		return $reference <= 0 || ( time() - $reference ) > $this->max_auto_submit_age_seconds();
	}

	/**
	 * Hold one order for the administrator instead of buying it automatically.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $reason max_age|legacy_queued.
	 * @param string   $source Caller.
	 * @return void
	 */
	private function hold_stale_order( $order, $reason, $source = '' ) {
		if ( ! $order instanceof WC_Order || $this->bought_order_locked( $order, 'hold_stale' ) ) {
			return;
		}
		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$order->update_meta_data( '_mobo_order_submit_status', 'held_stale' );
		$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
		$order->update_meta_data( '_mobo_order_last_error_code', 'stale_' . sanitize_key( (string) $reason ) );
		$brand = $this->order_brand( $order );
		$order->update_meta_data( '_mobo_order_last_error', 'سفارش برای ارسال خودکار به ' . $brand . ' قدیمی است و برای تأیید مدیر نگه داشته شد.' );
		$order->update_meta_data( '_mobo_order_stale_held_at', time() );
		$order->save();
		$order->add_order_note(
			( 'legacy_queued' === $reason
				? 'این سفارش از نسخه قبلی افزونه بیش از ۲۴ ساعت در صف ارسال به ' . $brand . ' مانده بود.'
				: ( 'upgrade_gap' === $reason
					? 'این سفارش در فاصله به‌روزرسانی افزونه ثبت شد و تا پایان به‌روزرسانی بیش از ۲۴ ساعت از پرداخت آن گذشته بود.'
					: 'این سفارش از حد مجاز سن برای خرید خودکار (' . absint( $this->max_auto_submit_age_seconds() / 3600 ) . ' ساعت) قدیمی‌تر است.' ) )
			. ' برای جلوگیری از خرید دوباره (اگر قبلاً دستی در ' . $brand . ' ثبت شده باشد) خرید خودکار انجام نشد. از اعلان بالای پیشخوان یا کادر «ثبت سفارش در ' . $brand . '» همین سفارش، «ارسال به ' . $brand . '» یا «رد (ارسال نشود)» را انتخاب کنید.'
		);
		$this->append_order_log( $order, 'order_held_stale', array( 'reason' => $reason, 'source' => sanitize_key( (string) $source ), 'ageReference' => $this->order_age_reference( $order ) ) );
		$this->report_order_problem(
			$order,
			'order_held_stale',
			'warn',
			'سفارش قدیمی برای خرید خودکار نگه داشته شد و منتظر «ارسال به ' . $brand . '» یا «رد (ارسال نشود)» مدیر است',
			'Order older than the automatic purchase age limit; held for an administrator decision.',
			array( 'reason' => sanitize_key( (string) $reason ), 'source' => sanitize_key( (string) $source ), 'maxAgeHours' => absint( $this->max_auto_submit_age_seconds() / 3600 ) )
		);
		$index = get_option( self::STALE_INDEX_OPTION, array() );
		$index = is_array( $index ) ? $index : array();
		$index[ absint( $order->get_id() ) ] = time();
		if ( count( $index ) > 100 ) {
			asort( $index );
			$index = array_slice( $index, -100, null, true );
		}
		update_option( self::STALE_INDEX_OPTION, $index, false );
	}

	/**
	 * G1: whether a queue row was written by 10.33.67 (no generation marker).
	 *
	 * @param mixed $item Queue payload.
	 * @return bool
	 */
	private function order_queue_row_is_legacy( $item ) {
		return is_array( $item ) && absint( $item['gen'] ?? 0 ) < self::ORDER_QUEUE_ROW_GEN;
	}

	/**
	 * G1: the one upgrade rule shared by every path (legacy queue row, one-time
	 * hold, post-upgrade catch-up, migration-window catch-up): an order paid more
	 * than 24 h ago (payment time, else creation time, else the queue time) is not
	 * bought automatically. Unknown age counts as too old. An administrator's
	 * explicit release wins.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $queued_at Queue time fallback.
	 * @return bool
	 */
	private function upgrade_order_exceeds_auto_window( $order, $queued_at = 0 ) {
		if ( ! $order instanceof WC_Order ) {
			return true;
		}
		$override = $order->get_meta( '_mobo_order_stale_override', true );
		if ( is_array( $override ) && ! empty( $override['at'] ) ) {
			return false;
		}
		$reference = $this->order_age_reference( $order );
		$reference = $reference > 0 ? $reference : absint( $queued_at );
		return $reference <= 0 || ( time() - $reference ) > self::LEGACY_QUEUED_HOLD_AGE;
	}

	/**
	 * G1: remove every primary/option queue row of one order (any token). Used
	 * only once the order is held: a held order must not stay queued. Recovery
	 * markers are retired by the queue processor (held_stale is terminal there).
	 *
	 * @param int $order_id Order.
	 * @return bool
	 */
	private function remove_order_queue_rows_for_order( $order_id ) {
		global $wpdb;
		$key = (string) absint( $order_id );
		if ( '0' === $key || ! is_object( $wpdb ) ) {
			return false;
		}
		$result = $this->with_order_queue_state_lock(
			function () use ( $key ) {
				if ( class_exists( 'Mobo_Core_Work_Queue_Store' ) && Mobo_Core_Work_Queue_Store::is_available() ) {
					if ( ! $this->primary_order_row_store_ready() ) { return false; }
					$read = Mobo_Core_Work_Queue_Store::read_one_checked( self::ORDER_QUEUE_TYPE, $key );
					if ( 'missing' === $read['status'] ) { return true; }
					if ( 'ok' !== $read['status'] || ! $this->order_queue_lock_still_owned() ) { return false; }
					return Mobo_Core_Work_Queue_Store::delete_key_if_hash( self::ORDER_QUEUE_TYPE, $key, (string) $read['row']['payload_hash'] );
				}
				$queue = $this->get_option_backed_order_queue();
				if ( ! array_key_exists( $key, $queue ) ) { return true; }
				unset( $queue[ $key ] );
				if ( ! $this->order_queue_lock_still_owned() ) { return false; }
				return $this->save_option_backed_order_queue( $queue );
			}
		);
		return true === $result;
	}

	/**
	 * G1: hold one order for the administrator AND remove its queue rows, under
	 * the per-order submission lease (never races a live purchase attempt).
	 *
	 * @param int    $order_id Order.
	 * @param string $reason legacy_queued|upgrade_gap.
	 * @param string $source Caller.
	 * @return bool|string True when held (or already held), 'busy'/'skip' otherwise.
	 */
	private function hold_upgrade_order_locked( $order_id, $reason, $source ) {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return 'skip';
		}
		$lock_name = 'order_submission_' . $order_id;
		$token     = class_exists( 'Mobo_Core_Lock' ) ? Mobo_Core_Lock::acquire( $lock_name, 60 ) : false;
		if ( false === $token ) {
			return 'busy';
		}
		try {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order || $this->order_was_already_sent_to_mobo( $order ) || 'none' !== $this->get_order_submission_attempt_state( $order ) ) {
				return 'skip'; // Remote evidence or gone: reconciliation, never a hold-then-buy.
			}
			$status = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
			if ( 'held_stale' !== $status && ! in_array( $status, array( 'dismissed_stale', 'stale_released', self::UNPAID_REVIEW_STATUS ), true ) ) {
				$this->hold_stale_order( $order, $reason, $source );
			}
			if ( 'stale_released' === $status ) {
				return 'skip'; // The administrator already decided to send it.
			}
			$this->remove_order_queue_rows_for_order( $order_id );
			return true;
		} finally {
			Mobo_Core_Lock::release( $lock_name, $token );
		}
	}

	/**
	 * G1 (post-upgrade catch-up): hold an order the catch-up reports as "no
	 * automatic purchase", inside its owning Connection, and remove its queue row
	 * so the note is true. Remote evidence is never held (reconciliation path).
	 *
	 * @param int    $order_id Order.
	 * @param string $source Caller.
	 * @return bool True when the order is held.
	 */
	public function hold_order_for_upgrade_review( $order_id, $source = 'post_upgrade_catchup' ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null;
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		$scope         = $this->get_order_mobo_item_scope( $order );
		$connection_id = absint( $scope['connectionId'] ?? 0 );
		$run           = function () use ( $order_id, $source ) {
			return $this->hold_upgrade_order_locked( absint( $order_id ), 'upgrade_gap', sanitize_key( (string) $source ) );
		};
		$held = $connection_id > 0 && class_exists( 'Mobo_Core_Connection_Context' ) ? Mobo_Core_Connection_Context::run( $connection_id, $run ) : $run();
		return true === $held;
	}

	/**
	 * One-time hold at upgrade: orders still "queued" by the previous release for
	 * more than 24 h (queued time, or the order date when missing) are never bought
	 * automatically; the administrator decides per order. Bounded per pass.
	 *
	 * @return array{held:int,done:bool}
	 */
	private function maybe_hold_legacy_stale_queued_orders() {
		$out = array( 'held' => 0, 'done' => true );
		if ( false !== get_option( self::STALE_HOLD_DONE_OPTION, false ) || ! function_exists( 'wc_get_orders' ) ) {
			return $out;
		}
		$ids = wc_get_orders(
			array(
				'limit'      => 50,
				'status'     => array( 'processing', 'on-hold', 'pending' ),
				'meta_key'   => '_mobo_order_submit_status', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time bounded upgrade scan.
				'meta_value' => 'queued', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one-time bounded upgrade scan.
				'orderby'    => 'date',
				'order'      => 'ASC',
				'return'     => 'ids',
			)
		);
		$ids  = is_array( $ids ) ? $ids : array();
		$seen = 0;
		foreach ( $ids as $order_id ) {
			$order = wc_get_order( absint( $order_id ) );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$queued_at = absint( $order->get_meta( '_mobo_order_submit_queued_at', true ) );
			$reference = $queued_at > 0 ? $queued_at : $this->order_age_reference( $order );
			if ( $reference > 0 && ( time() - $reference ) <= self::LEGACY_QUEUED_HOLD_AGE ) {
				$seen++;
				continue; // Recent: the normal path (with the max-age guard) handles it.
			}
			if ( $this->order_was_already_sent_to_mobo( $order ) || 'none' !== $this->get_order_submission_attempt_state( $order ) ) {
				continue; // Remote evidence: reconciliation path, never a new purchase.
			}
			if ( true === $this->hold_upgrade_order_locked( absint( $order_id ), 'legacy_queued', 'upgrade_one_time_hold' ) ) {
				$out['held']++;
			} else {
				$seen++; // Busy: keep the one-time pass open, decide again later.
			}
		}
		/* All remaining "queued" orders are recent (or none left): done. */
		if ( count( $ids ) < 50 || $seen + $out['held'] === 0 || $seen === count( $ids ) ) {
			update_option( self::STALE_HOLD_DONE_OPTION, array( 'at' => time() ), false );
		} else {
			$out['done'] = false;
		}
		return $out;
	}

	/** wp-admin notice listing orders held for being too old (manage_woocommerce). */
	public function render_stale_held_orders_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$index = get_option( self::STALE_INDEX_OPTION, array() );
		if ( ! is_array( $index ) || empty( $index ) ) {
			return;
		}
		$rows        = array();
		$ship_rows   = array();
		$review_rows = array();
		$unpaid_rows = array();
		$list_ids    = array( 'rows' => array(), 'ship_rows' => array(), 'review_rows' => array(), 'unpaid_rows' => array() );
		foreach ( array_slice( array_keys( $index ), 0, 15 ) as $order_id ) {
			$order = wc_get_order( absint( $order_id ) );
			$held_status = $order instanceof WC_Order ? sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) ) : '';
			if ( ! $order instanceof WC_Order || ! in_array( $held_status, array( 'held_stale', self::COMPLETED_REVIEW_STATUS, self::UNPAID_REVIEW_STATUS ), true ) ) {
				unset( $index[ $order_id ] );
				continue;
			}
			$form = static function ( $action, $label, $class, $confirm ) use ( $order_id ) {
				return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');">'
					. '<input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="order_id" value="' . absint( $order_id ) . '">'
					. wp_nonce_field( $action . '_' . absint( $order_id ), '_wpnonce', true, false )
					. '<button type="submit" class="button ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
			};
			$row_list = self::UNPAID_REVIEW_STATUS === $held_status ? 'unpaid_rows' : ( self::COMPLETED_REVIEW_STATUS === $held_status ? 'review_rows' : ( 'shipping_mapping_added' === sanitize_key( (string) $order->get_meta( '_mobo_order_stale_reason', true ) ) ? 'ship_rows' : 'rows' ) );
			$list_ids[ $row_list ][] = absint( $order_id );
			$row_brand     = $this->order_brand( $order );
			${$row_list}[] = '<li><a href="' . esc_url( $order->get_edit_order_url() ) . '">سفارش #' . absint( $order_id ) . '</a> ('
				. esc_html( function_exists( 'wc_format_datetime' ) && $order->get_date_created() ? wc_format_datetime( $order->get_date_created() ) : '' ) . ') '
				. $form( 'mobo_core_stale_order_send', 'ارسال به ' . $row_brand, 'button-primary', 'مطمئن هستید این سفارش قبلاً دستی در ' . $row_brand . ' ثبت نشده و اکنون باید خرید شود؟' ) . ' '
				. $form( 'mobo_core_stale_order_dismiss', 'رد (ارسال نشود)', '', 'این سفارش هرگز خودکار به ' . $row_brand . ' ارسال نمی‌شود. ادامه می‌دهید؟' ) . '</li>';
		}
		update_option( self::STALE_INDEX_OPTION, $index, false );
		if ( ! empty( $unpaid_rows ) ) {
			$b = esc_html( $this->orders_brand( $list_ids['unpaid_rows'] ) );
			echo '<div class="notice notice-warning"><p><strong>سفارش‌های «پرداخت در محل» منتظر تأیید شما هستند.</strong> این سفارش‌ها هنوز پرداخت نشده‌اند. برای جلوگیری از خرید با سفارش جعلی، خرید از ' . $b . ' بدون تأیید شما انجام نمی‌شود. اگر سفارش واقعی است (مثلاً با مشتری تماس گرفته‌اید)، «ارسال به ' . $b . '» را بزنید؛ اگر جعلی یا لغوشده است، «رد (ارسال نشود)».</p><ul>' . implode( '', $unpaid_rows ) . '</ul></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rows escaped above.
		}
		if ( ! empty( $review_rows ) ) {
			$b = esc_html( $this->orders_brand( $list_ids['review_rows'] ) );
			echo '<div class="notice notice-warning"><p><strong>سفارش‌هایی پیش از خرید از ' . $b . ' «تکمیل‌شده» شدند.</strong> خرید خودکار برای این سفارش‌ها انجام نمی‌شود. اگر آن‌ها را دستی در ' . $b . ' ثبت کرده‌اید «رد (ارسال نشود)» را بزنید؛ در غیر این صورت «ارسال به ' . $b . '» را بزنید.</p><ul>' . implode( '', $review_rows ) . '</ul></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rows escaped above.
		}
		if ( ! empty( $ship_rows ) ) {
			$b = esc_html( $this->orders_brand( $list_ids['ship_rows'] ) );
			echo '<div class="notice notice-warning"><p><strong>نگاشت اضافه شد؛ سفارش‌های نگه‌داشته‌شده را بررسی و ارسال کنید.</strong> این سفارش‌ها به‌دلیل نگاشت‌نشدن روش ارسال نگه داشته شده بودند. اگر در این فاصله آن‌ها را دستی در ' . $b . ' ثبت کرده‌اید «رد (ارسال نشود)» را بزنید؛ در غیر این صورت «ارسال به ' . $b . '» را بزنید. هیچ خریدی بدون تأیید شما انجام نمی‌شود.</p><ul>' . implode( '', $ship_rows ) . '</ul></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rows escaped above.
		}
		if ( empty( $rows ) ) {
			return;
		}
		$b = esc_html( $this->orders_brand( $list_ids['rows'] ) );
		echo '<div class="notice notice-warning"><p><strong>سفارش‌های قدیمی برای ارسال خودکار نگه داشته شدند.</strong> این سفارش‌ها مدت زیادی منتظر ارسال به ' . $b . ' بوده‌اند (مثلاً از قبل از به‌روزرسانی). اگر قبلاً آن‌ها را دستی در ' . $b . ' ثبت کرده‌اید «رد (ارسال نشود)» را بزنید؛ در غیر این صورت «ارسال به ' . $b . '» را بزنید. هیچ خریدی بدون تأیید شما انجام نمی‌شود.</p><ul>' . implode( '', $rows ) . '</ul></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rows and brand escaped above.
	}

	/** admin-post: administrator releases one held old order for purchase. */
	public function handle_admin_stale_order_send() {
		$order = $this->stale_order_from_admin_request( 'mobo_core_stale_order_send' );
		$this->release_held_order_by_admin( $order, 'admin_stale_release' );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Explicit administrator Send of a held_stale / held_completed_review order
	 * (notice, order screen, or Retry). Callers check capability and nonce.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $trigger Trigger label.
	 * @return true|WP_Error|false Queue result.
	 */
	private function release_held_order_by_admin( $order, $trigger ) {
		$this->approve_unpaid_order_by_admin( $order );
		$order->update_meta_data( '_mobo_order_stale_override', array( 'userId' => get_current_user_id(), 'at' => time() ) );
		if ( 'completed' === sanitize_key( (string) $order->get_status() ) ) {
			/* Round 5: an explicit administrator Send may buy a completed order. */
			$order->update_meta_data( '_mobo_order_paid_trigger', 'admin_send' );
		}
		$order->update_meta_data( '_mobo_order_submit_status', 'stale_released' );
		$order->delete_meta_data( '_mobo_order_requires_review' );
		$order->save();
		$this->forget_stale_index( absint( $order->get_id() ) );
		$this->resolve_order_problems( $order );
		$scope         = $this->get_order_mobo_item_scope( $order );
		$connection_id = absint( $scope['connectionId'] ?? 0 );
		$run           = function () use ( $order, $connection_id, $trigger ) {
			$queued = $this->queue_mobo_order_submission( $order, array( 'trigger' => sanitize_key( (string) $trigger ), 'userId' => get_current_user_id(), 'connectionId' => $connection_id ) );
			if ( true === $queued ) {
				$this->queue_mobo_order_id_for_later( absint( $order->get_id() ), array( 'trigger' => sanitize_key( (string) $trigger ), 'connectionId' => $connection_id ) );
			}
			return $queued;
		};
		$queued = $connection_id > 0 && class_exists( 'Mobo_Core_Connection_Context' ) ? Mobo_Core_Connection_Context::run( $connection_id, $run ) : $run();
		$fresh  = wc_get_order( absint( $order->get_id() ) );
		if ( $fresh instanceof WC_Order ) {
			$fresh->add_order_note( true === $queued
				? 'مدیر سفارش نگه‌داشته‌شده را برای خرید از ' . self::scope_brand( $scope ) . ' تأیید کرد؛ سفارش در صف ثبت قرار گرفت.'
				: 'مدیر سفارش نگه‌داشته‌شده را تأیید کرد، اما در صف قرار نگرفت: ' . ( is_wp_error( $queued ) ? $this->persian_submission_message( $queued->get_error_code(), $queued->get_error_message(), $fresh ) : 'شرایط ارسال برقرار نیست' ) );
			$this->append_order_log( $fresh, 'admin_stale_order_send', array( 'userId' => get_current_user_id(), 'queued' => true === $queued, 'trigger' => sanitize_key( (string) $trigger ) ) );
		}
		return $queued;
	}

	/** admin-post: administrator confirms the held old order must never be bought automatically. */
	public function handle_admin_stale_order_dismiss() {
		$order = $this->stale_order_from_admin_request( 'mobo_core_stale_order_dismiss' );
		$order->update_meta_data( '_mobo_order_submit_status', 'dismissed_stale' );
		$order->delete_meta_data( '_mobo_order_requires_review' );
		$order->save();
		$order->add_order_note( 'مدیر اعلام کرد این سفارش قدیمی نباید خودکار به ' . $this->order_brand( $order ) . ' ارسال شود (مثلاً قبلاً دستی ثبت شده است).' );
		$this->append_order_log( $order, 'admin_stale_order_dismiss', array( 'userId' => get_current_user_id() ) );
		$this->forget_stale_index( absint( $order->get_id() ) );
		$this->resolve_order_problems( $order );
		if ( class_exists( 'Mobo_Core_Address_Attention' ) ) {
			Mobo_Core_Address_Attention::clear( absint( $order->get_id() ) ); // UI audit 17: refused: the address notice is moot.
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/** @return WC_Order Validated held order of an admin-post request (dies otherwise). */
	private function stale_order_from_admin_request( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی کافی ندارید.', '', array( 'response' => 403 ) );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		check_admin_referer( $action . '_' . $order_id );
		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof WC_Order || ! in_array( sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) ), array( 'held_stale', self::COMPLETED_REVIEW_STATUS, self::ADDRESS_HOLD_STATUS, self::UNPAID_REVIEW_STATUS ), true ) ) {
			wp_die( 'این سفارش در وضعیت «نگه‌داشته‌شده به‌دلیل قدیمی بودن» نیست.', '', array( 'response' => 409, 'back_link' => true ) );
		}
		return $order;
	}

	/** Remove one order from the held-old-orders notice index. */
	private function forget_stale_index( $order_id ) {
		$index = get_option( self::STALE_INDEX_OPTION, array() );
		if ( is_array( $index ) && isset( $index[ $order_id ] ) ) {
			unset( $index[ $order_id ] );
			update_option( self::STALE_INDEX_OPTION, $index, false );
		}
		$ready = get_option( self::SHIPPING_READY_INDEX_OPTION, array() );
		if ( is_array( $ready ) && isset( $ready[ $order_id ] ) ) {
			$method = (string) $ready[ $order_id ];
			unset( $ready[ $order_id ] );
			update_option( self::SHIPPING_READY_INDEX_OPTION, $ready, false );
			$this->resolve_shipping_mapping_problems( array( $method ) );
		}
	}

	/**
	 * Why a held order may be re-queued now ('' = not yet / never automatically).
	 *
	 * @param WC_Order $order Order.
	 * @param int      $connection_id Current Connection.
	 * @return string
	 */
	private function held_order_recovery_reason( $order, $connection_id ) {
		if ( ! $order instanceof WC_Order || 'processing' !== sanitize_key( (string) $order->get_status() ) ) {
			return '';
		}
		if ( $this->order_was_already_sent_to_mobo( $order ) || 'none' !== $this->get_order_submission_attempt_state( $order ) ) {
			return '';
		}
		$max = class_exists( 'Mobo_Core_Order_Price_Review' ) ? Mobo_Core_Order_Price_Review::MAX_AUTO_RECHECKS : 3;
		if ( absint( $order->get_meta( '_mobo_order_auto_recheck_count', true ) ) >= $max ) {
			return '';
		}
		$status = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
		$code   = sanitize_key( (string) $order->get_meta( '_mobo_order_last_error_code', true ) );

		if ( 'blocked_owner_pending' === $status ) {
			return $this->resolve_owner_pending_items( $order, $connection_id ) ? 'owner_resolved' : '';
		}

		$scope = $this->get_order_mobo_item_scope( $order );
		if ( ! $this->order_scope_is_submittable( $scope ) || absint( $scope['connectionId'] ) !== absint( $connection_id ) ) {
			return '';
		}

		if ( 'failed' === $status && 'money_contract_incompatible' === $code ) {
			if ( ! class_exists( 'Mobo_Core_Money_Policy' ) ) {
				return '';
			}
			return is_wp_error( Mobo_Core_Money_Policy::assert_compatible( $connection_id, true ) ) ? '' : 'money_contract_provisioned';
		}
		/* Round 3 item 1: cart_compare_failed is NOT revived: the merchant was told
		 * the order failed (and may have bought it by hand). Races never reach
		 * "failed" any more; only deterministic mismatches do, and those need review. */
		if ( 'failed' === $status && self::IDENTITY_INCOMPLETE_CODE === $code ) {
			return $this->refresh_incomplete_item_identity( $order ) ? 'identity_completed' : '';
		}
		if ( Mobo_Core_Order_Price_Review::STATUS === $status && class_exists( 'Mobo_Core_Order_Price_Review' ) ) {
			return $this->price_review_now_acceptable( $order ) ? 'price_acceptable' : '';
		}
		return '';
	}

	/**
	 * Owner-pending lines: resolve the owner from Custom Storage now. Only when
	 * every pending line resolves to the current Connection are those lines
	 * re-captured (their captured identity was empty) and the flag cleared.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $connection_id Current Connection.
	 * @return bool Whether the order became submittable for this Connection.
	 */
	private function resolve_owner_pending_items( $order, $connection_id ) {
		if ( $this->bought_order_locked( $order, 'owner_pending' ) ) {
			return false;
		}
		$pending = array();
		foreach ( $order->get_items( 'line_item' ) as $line_item ) {
			if ( ! $this->is_owner_pending_line_item( $line_item ) ) {
				continue;
			}
			$owner = $this->resolve_woo_item_connection_id( absint( $line_item->get_product_id() ), absint( $line_item->get_variation_id() ) );
			if ( $owner <= 0 || $owner !== absint( $connection_id ) ) {
				return false;
			}
			$pending[] = $line_item;
		}
		if ( empty( $pending ) ) {
			return false;
		}
		foreach ( $pending as $line_item ) {
			$this->snapshot_order_line_item_identity( $line_item, $line_item->get_product() );
			$line_item->delete_meta_data( self::ITEM_META_OWNER_PENDING );
			$line_item->save();
		}
		$scope = $this->get_order_mobo_item_scope( $order );
		if ( $this->order_scope_is_submittable( $scope ) && absint( $scope['connectionId'] ) === absint( $connection_id ) ) {
			$order->delete_meta_data( '_mobo_order_scope_status' );
			return true;
		}
		/* Now mixed/multi-Connection: keep it with the administrator. */
		$order->update_meta_data( '_mobo_order_submit_status', 'blocked_' . sanitize_key( (string) $scope['status'] ) );
		$order->update_meta_data( '_mobo_order_scope_status', sanitize_key( (string) $scope['status'] ) );
		$order->save();
		return false;
	}

	/**
	 * Fill only the EMPTY identity fields of captured Mobo lines from the
	 * current catalogue, when the line's owner is unchanged.
	 *
	 * @param WC_Order $order Order.
	 * @return bool Whether every Mobo line now has a complete identity.
	 */
	private function refresh_incomplete_item_identity( $order ) {
		$complete = true;
		foreach ( $order->get_items( 'line_item' ) as $line_item ) {
			$identity = $this->get_order_line_item_identity( $line_item, $line_item->get_product() );
			if ( empty( $identity['isMobo'] ) || empty( $identity['captured'] ) ) {
				continue;
			}
			$product_id   = absint( $line_item->get_product_id() );
			$variation_id = absint( $line_item->get_variation_id() );
			$owner        = $this->resolve_woo_item_connection_id( $product_id, $variation_id );
			if ( $owner <= 0 || $owner !== absint( $identity['connectionId'] ) ) {
				$complete = false;
				continue;
			}
			$wc_id   = $variation_id > 0 ? $variation_id : $product_id;
			$changed = false;
			if ( '' === (string) $identity['productGuid'] ) {
				$value = $this->get_remote_product_guid( $product_id, $wc_id );
				if ( '' !== $value ) { $line_item->update_meta_data( self::ITEM_META_PRODUCT_GUID, $value ); $identity['productGuid'] = $value; $changed = true; }
			}
			if ( $variation_id > 0 && '' === (string) $identity['variantGuid'] ) {
				$value = $this->get_variant_guid( $variation_id, $wc_id );
				if ( '' !== $value ) { $line_item->update_meta_data( self::ITEM_META_VARIANT_GUID, $value ); $identity['variantGuid'] = $value; $changed = true; }
			}
			if ( absint( $identity['portalProductId'] ) <= 0 ) {
				$value = $this->get_portal_product_id( $product_id, $wc_id );
				if ( $value > 0 ) { $line_item->update_meta_data( self::ITEM_META_PORTAL_PRODUCT_ID, $value ); $changed = true; }
			}
			if ( absint( $identity['portalVariantId'] ) <= 0 ) {
				$value = $this->get_portal_variant_id( $variation_id, $wc_id );
				if ( $value > 0 ) { $line_item->update_meta_data( self::ITEM_META_PORTAL_VARIANT_ID, $value ); $identity['portalVariantId'] = $value; $changed = true; }
			}
			if ( $changed ) {
				$line_item->save();
			}
			if ( '' === (string) $identity['productGuid'] || absint( $identity['portalVariantId'] ) <= 0 || ( $variation_id > 0 && '' === (string) $identity['variantGuid'] ) ) {
				$complete = false;
			}
		}
		return $complete;
	}

	/**
	 * A held price-review order is re-checked when, for every held line, the
	 * current synced Source price (or, if none, the Source price seen at hold
	 * time) is acceptable under price_hold_reason(). This is only the trigger:
	 * the purchase compares the live Source cart again before any payment.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function price_review_now_acceptable( $order ) {
		$held = $order->get_meta( '_mobo_order_price_review_items', true );
		if ( ! is_array( $held ) || empty( $held ) ) {
			return false;
		}
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $line_item ) {
			$identity = $this->get_order_line_item_identity( $line_item, $line_item->get_product() );
			$key      = (string) absint( $identity['portalVariantId'] ?? 0 );
			if ( '0' !== $key ) {
				$lines[ $key ] = $line_item;
			}
		}
		$tolerance = Mobo_Core_Order_Price_Review::tolerance_percent();
		foreach ( $held as $row ) {
			$key      = (string) ( is_array( $row ) && isset( $row['variantId'] ) ? $row['variantId'] : '' );
			$expected = is_array( $row ) && isset( $row['expected'] ) ? $row['expected'] : null;
			$candidate = is_array( $row ) && isset( $row['remote'] ) ? $row['remote'] : null;
			if ( isset( $lines[ $key ] ) && class_exists( 'Mobo_Core_Money_Policy' ) ) {
				$live = Mobo_Core_Money_Policy::get_mobo_api_price( absint( $lines[ $key ]->get_variation_id() ), absint( $lines[ $key ]->get_product_id() ) );
				if ( null !== $live ) {
					$candidate = Mobo_Core_Order_Price_Review::canonical_decimal( (float) $live );
				}
			}
			if ( '' !== Mobo_Core_Order_Price_Review::price_hold_reason( $expected, $candidate, $tolerance ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Re-queue one recovered order through the normal guarded queue path.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $reason Recovery reason.
	 * @param int      $connection_id Connection.
	 * @return bool
	 */
	private function requeue_recovered_order( $order, $reason, $connection_id ) {
		if ( $this->bought_order_locked( $order, 'requeue_recovered' ) ) {
			return false;
		}
		$previous_status = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
		$count           = absint( $order->get_meta( '_mobo_order_auto_recheck_count', true ) ) + 1;
		/* The queue guard refuses failed/price_review orders: reset only the
		 * automation summary (attempt evidence was proven absent above). */
		$order->update_meta_data( '_mobo_order_submit_status', 'recovering' );
		$order->update_meta_data( '_mobo_order_auto_recheck_count', $count );
		$order->update_meta_data( '_mobo_order_last_auto_recheck', array( 'reason' => sanitize_key( $reason ), 'from' => $previous_status, 'at' => time() ) );
		if ( Mobo_Core_Order_Price_Review::STATUS === $previous_status ) {
			$order->update_meta_data( '_mobo_order_price_review_cleared_from', Mobo_Core_Order_Price_Review::STATUS );
		}
		$order->save();
		$queued = $this->queue_mobo_order_submission( $order, array( 'trigger' => 'held_order_recovery', 'reason' => sanitize_key( $reason ), 'connectionId' => absint( $connection_id ) ) );
		if ( true !== $queued ) {
			/* A guard refused it: restore the parked state for the administrator. */
			$fresh = wc_get_order( absint( $order->get_id() ) );
			if ( $fresh instanceof WC_Order && 'recovering' === sanitize_key( (string) $fresh->get_meta( '_mobo_order_submit_status', true ) ) ) {
				$fresh->update_meta_data( '_mobo_order_submit_status', $previous_status );
				$fresh->save();
			}
			return false;
		}
		$this->queue_mobo_order_id_for_later( absint( $order->get_id() ), array( 'trigger' => 'held_order_recovery', 'reason' => sanitize_key( $reason ), 'connectionId' => absint( $connection_id ) ) );
		$fresh = wc_get_order( absint( $order->get_id() ) );
		if ( $fresh instanceof WC_Order ) {
			$fresh->delete_meta_data( '_mobo_order_requires_review' );
			$fresh->save();
			$brand  = self::source_brand( absint( $connection_id ) );
			$labels = array(
				'money_contract_provisioned' => 'قرارداد پولی اتصال (Provisioning) اکنون معتبر است',
				'identity_completed'         => 'شناسه اقلام در ' . $brand . ' با همگام‌سازی کامل شد',
				'owner_resolved'             => 'مالکیت اقلام (' . $brand . ') در ذخیره‌سازی ثبت شد',
				'price_acceptable'           => 'قیمت همگام‌شده Source اکنون در محدوده مجاز است',
			);
			$fresh->add_order_note( 'بررسی خودکار: ' . ( isset( $labels[ $reason ] ) ? $labels[ $reason ] : $reason ) . '؛ سفارش دوباره در صف ثبت در ' . $brand . ' قرار گرفت (تلاش خودکار ' . $count . '). پیش از هر پرداخت، سبد و قیمت Source دوباره کنترل می‌شود.' );
			$this->append_order_log( $fresh, 'held_order_requeued_automatically', array( 'reason' => $reason, 'from' => $previous_status, 'count' => $count ) );
		}
		return true;
	}

	/**
	 * Process queued Mobo order submissions. Used by real cron and WP-Cron.
	 *
	 * @param int    $limit Limit.
	 * @param string $source Source.
	 * @return array
	 */
	public function process_queued_mobo_order_submissions( $limit = 1, $source = 'real-cron' ) {
		/* Review 4: paid orders first; the address recheck (network) runs after the
		 * submission queue, bounded by the runner budget. */
		try {
			return $this->process_queued_mobo_order_submissions_inner( $limit, $source );
		} finally {
			try {
				$this->recheck_address_holds();
			} catch ( Throwable $e ) {
				unset( $e );
			}
			try {
				$this->heal_bought_statuses();
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}
	}

	/** Bought-status walker: throttle, id cursor, done after one full pass. */
	const BOUGHT_HEAL_AT       = 'mobo_core_bought_status_heal_at';
	const BOUGHT_HEAL_CURSOR   = 'mobo_core_bought_status_heal_after_v4';
	const BOUGHT_HEAL_DONE     = 'mobo_core_bought_status_scan_done_v5'; // v5: test stores that ran a v4 build re-scan once.
	const BOUGHT_HEAL_INTERVAL = 600;
	const BOUGHT_HEAL_PAGE     = 200;

	/**
	 * One full pass (resumable, every 10 min, 200 per pass) over EVERY submitted
	 * order by id (id > cursor): bindings written for proven orders of earlier
	 * builds, false unproven flags cleared, copies with a local source flagged
	 * (never stripped, never bought), overwritten statuses restored. Done after
	 * the pass (the bought lock stops new overwrites; hooks restore any left).
	 * Fail closed: a failed read changes nothing; one bad order is skipped
	 * (the cursor moves past it); deadline-aware.
	 *
	 * @param bool $force Ignore the throttle.
	 * @return int Restored.
	 */
	public function heal_bought_statuses( $force = false ) {
		if ( false !== get_option( self::BOUGHT_HEAL_DONE, false ) ) {
			return 0;
		}
		foreach ( array( 'mobo_core_bought_status_heal_after', 'mobo_core_bought_status_heal_offset' ) as $old_cursor ) {
			if ( false !== get_option( $old_cursor, false ) ) {
				delete_option( $old_cursor ); // An older build's cursor never shortens this pass.
			}
		}
		$last = absint( get_option( self::BOUGHT_HEAL_AT, 0 ) );
		if ( ! $force && $last > 0 && time() - $last < self::BOUGHT_HEAL_INTERVAL ) {
			return 0;
		}
		$after = absint( get_option( self::BOUGHT_HEAL_CURSOR, 0 ) );
		$ids   = $this->submitted_order_ids_after( $after, self::BOUGHT_HEAL_PAGE );
		if ( null === $ids ) {
			return 0; // Unknown: no throttle stamp, cursor unchanged, nothing changed.
		}
		$restored = 0;
		foreach ( $ids as $id ) {
			if ( class_exists( 'Mobo_Core_Request_Deadline' ) && method_exists( 'Mobo_Core_Request_Deadline', 'has_time' ) && ! Mobo_Core_Request_Deadline::has_time( 2.0 ) ) {
				update_option( self::BOUGHT_HEAL_CURSOR, $after, false );
				return $restored; // Continues on the next pass.
			}
			$after = max( $after, absint( $id ) );
			try {
				$order = wc_get_order( absint( $id ) );
				if ( ! $order instanceof WC_Order ) {
					continue;
				}
				$proof = $this->bought_proof( $order );
				if ( 'copied' === $proof ) {
					$this->flag_unproven_bought( $order, 'copied', 'bought_scan' );
					$this->flag_shared_orders( $order );
				} elseif ( 'unproven' === $proof && ! self::$proof_lookup_failed && 'copied' === (string) $order->get_meta( '_mobo_order_bought_unproven', true ) ) {
					$this->reclassify_stale_copied( $order );
				} elseif ( 'unproven' === $proof && ! self::$proof_lookup_failed ) {
					/* A shared Mobo order (10.33.67-era copy of an unbound parent):
					 * never left showing "success" silently - both orders are flagged. */
					$others = $this->other_orders_with_same_mobo_id( $order );
					if ( null !== $others && $others > 0 ) {
						$this->flag_unproven_bought( $order, 'unproven', 'bought_scan' );
						$this->flag_shared_orders( $order );
					} elseif ( 0 === $others && ( 'copy' === $this->purchase_time_verdict( $order ) || $this->ledger_names_other_order( $order ) ) ) {
						/* Alone, but its purchase time reads as a copy or the ledger names another
						 * (deleted) order: flagged for review now, not at its next status change. */
						$this->flag_unproven_bought( $order, 'unproven', 'bought_scan' );
					}
				} elseif ( 'proven' === $proof ) {
					if ( $this->restore_bought_status( $order, 'bought_heal' ) ) {
						$restored++;
					}
					$this->retry_revenue_record( $order );
				}
			} catch ( Throwable $e ) {
				if ( class_exists( 'Mobo_Core_Logger' ) ) {
					Mobo_Core_Logger::warning( 'Bought-status scan skipped one order after an error.', array( 'orderId' => absint( $id ), 'error' => substr( $e->getMessage(), 0, 200 ) ) );
				}
			}
		}
		if ( count( $ids ) < self::BOUGHT_HEAL_PAGE ) {
			update_option( self::BOUGHT_HEAL_DONE, time(), false );
			delete_option( self::BOUGHT_HEAL_CURSOR );
			delete_option( 'mobo_core_bought_status_heal_offset' );
		} else {
			update_option( self::BOUGHT_HEAL_CURSOR, $after, false );
		}
		update_option( self::BOUGHT_HEAL_AT, time(), false );
		return $restored;
	}

	/**
	 * Flag every OTHER order carrying this order's Mobo order that is not
	 * proven (the other half of a shared pair). Fail closed on lookups.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private function flag_shared_orders( $order ) {
		$order_id = absint( $order->get_id() );
		$ids      = $this->all_order_ids_with_mobo_id( absint( $order->get_meta( '_mobo_order_id', true ) ) );
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$id = absint( $id );
			if ( $id <= 0 || $id === $order_id ) {
				continue;
			}
			$other = function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null;
			if ( ! $other instanceof WC_Order || ! $this->order_was_already_sent_to_mobo( $other ) || '' !== (string) $other->get_meta( '_mobo_order_bought_unproven', true )
				|| in_array( sanitize_key( (string) $other->get_status() ), array( 'trash', 'cancelled' ), true ) ) {
				continue; // A trashed / cancelled other is not flagged itself (less noise).
			}
			$proof = $this->bought_proof( $other );
			if ( 'proven' !== $proof && ! self::$proof_lookup_failed ) {
				$this->flag_unproven_bought( $other, $proof, 'bought_scan_shared' );
			}
		}
	}

	/**
	 * A completed order that is proven now but got no revenue record (it was
	 * unproven at completion: a shared id, a lookup failure, a time skew):
	 * the revenue ledger is asked again.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private function retry_revenue_record( $order ) {
		if ( ! class_exists( 'Mobo_Core_Revenue_Ledger' ) || ! method_exists( $order, 'has_status' ) || ! $order->has_status( 'completed' ) ) {
			return;
		}
		/* The ledger's own test: a record counts only when it names THIS order
		 * (a copied record does not). */
		if ( self::revenue_record_names( $order, absint( $order->get_id() ) ) ) {
			return;
		}
		$last = absint( $order->get_meta( '_mobo_order_revenue_retry_at', true ) );
		if ( $last > 0 && time() - $last < 21600 ) {
			return; // Retried recently: no scope / snapshot work on every hook.
		}
		$order->update_meta_data( '_mobo_order_revenue_retry_at', time() );
		$order->save_meta_data();
		try {
			( new Mobo_Core_Revenue_Ledger() )->record_order_if_eligible( $order );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Submitted order ids after an id (order meta _mobo_order_submitted = yes),
	 * ascending, read from the active order store. Fail closed.
	 *
	 * @return int[]|null Null when the read failed.
	 */
	private function submitted_order_ids_after( $after, $limit ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return null;
		}
		$hpos = class_exists( 'Mobo_Core_Revenue_Ledger' ) && method_exists( 'Mobo_Core_Revenue_Ledger', 'hpos_meta_table' ) ? (string) Mobo_Core_Revenue_Ledger::hpos_meta_table() : '';
		if ( '' !== $hpos ) {
			$store  = '\\Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore';
			$orders = class_exists( $store ) && method_exists( $store, 'get_orders_table_name' ) ? (string) call_user_func( array( $store, 'get_orders_table_name' ) ) : $wpdb->prefix . 'wc_orders';
			$sql    = "SELECT DISTINCT m.order_id FROM {$hpos} m INNER JOIN {$orders} o ON o.id = m.order_id AND o.type = 'shop_order' WHERE m.meta_key = %s AND m.meta_value = %s AND m.order_id > %d ORDER BY m.order_id ASC LIMIT %d";
		} else {
			$sql = "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'shop_order' WHERE m.meta_key = %s AND m.meta_value = %s AND m.post_id > %d ORDER BY m.post_id ASC LIMIT %d";
		}
		$wpdb->last_error = '';
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, '_mobo_order_submitted', 'yes', absint( $after ), max( 1, absint( $limit ) ) ) );
		if ( '' !== (string) $wpdb->last_error || ! is_array( $ids ) ) {
			return null;
		}
		return array_values( array_filter( array_map( 'absint', $ids ) ) );
	}

	/** Queue pass proper (see process_queued_mobo_order_submissions()). */
	private function process_queued_mobo_order_submissions_inner( $limit = 1, $source = 'real-cron' ) {
		$this->recheck_shipping_mapping_holds();
		$limit = max( 1, min( 5, absint( $limit ) ) );

		$result = array(
			'status'    => 'ok',
			'source'    => sanitize_key( (string) $source ),
			'processed' => 0,
			'success'   => 0,
			'failed'    => 0,
			'skipped'   => 0,
			'remaining' => false,
		);

		if ( ! $this->is_order_submission_enabled() || ! function_exists( 'wc_get_order' ) ) {
			$result['status'] = 'disabled';
			return $result;
		}

		/* B2-5: a database restored from a backup would make already-bought orders
		 * look unsent. Pause every automatic purchase until an administrator checks. */
		if ( $this->restore_hold_active() ) {
			$result['status']    = 'restore_hold';
			$result['remaining'] = true;
			return $result;
		}

		try {
			$result['staleHold'] = $this->maybe_hold_legacy_stale_queued_orders();
			$result['recovery']  = $this->maybe_run_held_order_recovery_sweep();
		} catch ( Throwable $e ) {
			$result['recovery'] = array( 'error' => get_class( $e ) );
		}

		$row_mode = class_exists( 'Mobo_Core_Work_Queue_Store' ) && Mobo_Core_Work_Queue_Store::is_available();
		$primary_page_full = false;
		$primary_hashes = array();
		if ( $row_mode ) {
			if ( ! $this->primary_order_row_store_ready() ) {
				$result['status'] = 'queue-read-failed';
				$result['remaining'] = true;
				return $result;
			}
			/* PERF06: inspect a bounded page. A full page may conceal an
			 * additional primary row: never promote a recovery marker or legacy
			 * Woo lookup ahead of an unseen owner-scoped primary queue record.
			 * Only DUE rows are read (available_at NULL/reached, ordered by
			 * available_at, id): a deferred order with backoff can no longer keep
			 * its old id at the head and block every later paid order. */
			$page_size = max( 16, $limit + 1 );
			$page = Mobo_Core_Work_Queue_Store::first_due_rows_checked( self::ORDER_QUEUE_TYPE, $page_size );
			if ( 'ok' !== $page['status'] ) {
				$result['status'] = 'queue-read-failed';
				$result['remaining'] = true;
				return $result;
			}
			$primary_page_full = count( $page['rows'] ) >= $page_size;
			$queue = array();
			foreach ( $page['rows'] as $key => $row ) {
				$queue[ $key ] = $row['payload'];
				$primary_hashes[ $key ] = $row['payload_hash'];
			}
		} else {
			$queue = $this->get_option_backed_order_queue();
		}
		$queue_items = array();
		foreach ( $queue as $key => $item ) {
			$order_id = is_array( $item ) && isset( $item['orderId'] ) ? absint( $item['orderId'] ) : absint( $key );
			if ( $order_id <= 0 ) {
				$removed = $this->remove_order_queue_item_if_token_matches( $key, $this->order_queue_item_token( $item, $key ), isset( $primary_hashes[ $key ] ) ? $primary_hashes[ $key ] : '' );
				if ( ! $removed ) { $result['remaining'] = true; }
				continue;
			}
			if ( ! $row_mode && is_array( $item ) && isset( $item['nextAttemptAt'] ) && absint( $item['nextAttemptAt'] ) > time() ) {
				continue; // Option-backed fallback: honor the same deferral backoff as available_at.
			}
			$queue_items[] = array(
				'queueKey'       => $key,
				'queueToken'     => $this->order_queue_item_token( $item, $key ),
				'queueHash'      => isset( $primary_hashes[ $key ] ) ? $primary_hashes[ $key ] : '',
				'recoveryOption' => '',
				'orderId'        => $order_id,
				'context'        => is_array( $item ) && isset( $item['context'] ) && is_array( $item['context'] ) ? $item['context'] : array(),
				'legacyRow'      => $this->order_queue_row_is_legacy( $item ),
				'queuedAt'       => is_array( $item ) && isset( $item['queuedAt'] ) ? absint( $item['queuedAt'] ) : 0,
			);
		}
		if ( $primary_page_full ) { $result['remaining'] = true; }

		$seen_order_ids = array();
		foreach ( $queue_items as $item ) {
			$seen_id = absint( isset( $item['orderId'] ) ? $item['orderId'] : 0 );
			if ( $seen_id > 0 ) {
				$seen_order_ids[ $seen_id ] = true;
			}
		}
		$recovery_items = ( ! $primary_page_full && count( $queue_items ) < $limit )
			? $this->get_order_queue_recovery_items( $limit + 1 )
			: array();
		if ( $this->order_recovery_read_failed ) {
			$result['status'] = 'queue-read-failed';
			$result['remaining'] = true;
			return $result;
		}
		foreach ( $recovery_items as $recovery_item ) {
			$recovery_order_id = absint( isset( $recovery_item['orderId'] ) ? $recovery_item['orderId'] : 0 );
			if ( $recovery_order_id > 0 && isset( $seen_order_ids[ $recovery_order_id ] ) ) {
				/* The shared queue now contains this order; its emergency marker is redundant. */
				$this->cleanup_order_queue_item( $recovery_item );
				continue;
			}
			if ( $row_mode && $recovery_order_id > 0 ) {
				/* The primary page now holds only due rows, so a backed-off primary row
				 * is not in $seen_order_ids. It is still authoritative (it carries the
				 * deferral backoff); the emergency marker must not bypass it. */
				$primary_read = Mobo_Core_Work_Queue_Store::read_one_checked( self::ORDER_QUEUE_TYPE, (string) $recovery_order_id );
				if ( 'ok' === $primary_read['status'] ) {
					$this->cleanup_order_queue_item( $recovery_item );
					continue;
				}
				if ( 'missing' !== $primary_read['status'] ) {
					$result['remaining'] = true;
					continue;
				}
			}
			if ( $recovery_order_id > 0 ) {
				$seen_order_ids[ $recovery_order_id ] = true;
			}
			$queue_items[] = $recovery_item;
		}

		if ( count( $queue_items ) > $limit ) {
			$result['remaining'] = true;
			$queue_items = array_slice( $queue_items, 0, $limit );
		}

		if ( empty( $queue_items ) && ! $primary_page_full && function_exists( 'wc_get_orders' ) ) {
			/* Item 5: deferred orders keep meta status "queued" with a future
			 * next-attempt time. Page past them (bounded) so they cannot block the
			 * due orders behind them. */
			$legacy_page_size = max( 10, $limit + 1 );
			$legacy_offset    = 0;
			for ( $legacy_page = 0; $legacy_page < 5; $legacy_page++ ) {
				$legacy_orders = wc_get_orders(
					array(
						'limit'      => $legacy_page_size,
						'offset'     => $legacy_offset,
						'status'     => array( 'processing' ),
						'meta_key'   => '_mobo_order_submit_status', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Legacy bounded fallback queue lookup.
						'meta_value' => 'queued', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Legacy bounded fallback queue lookup.
						'orderby'    => 'date',
						'order'      => 'ASC',
						'return'     => 'ids',
					)
				);
				if ( ! is_array( $legacy_orders ) || empty( $legacy_orders ) ) {
					break;
				}
				foreach ( $legacy_orders as $legacy_order_id ) {
					/* A deferred order keeps meta status "queued". Never let this legacy
					 * meta lookup bypass its backoff or its authoritative primary row. */
					$legacy_order = wc_get_order( absint( $legacy_order_id ) );
					if ( $legacy_order instanceof WC_Order && absint( $legacy_order->get_meta( '_mobo_order_submit_next_attempt_at', true ) ) > time() ) {
						continue;
					}
					if ( $row_mode ) {
						$legacy_primary = Mobo_Core_Work_Queue_Store::read_one_checked( self::ORDER_QUEUE_TYPE, (string) absint( $legacy_order_id ) );
						if ( 'missing' !== $legacy_primary['status'] ) {
							continue;
						}
					}
					if ( count( $queue_items ) >= $limit ) {
						$result['remaining'] = true;
						break 2;
					}
					$queue_items[] = array(
						'queueKey'       => null,
						'queueToken'     => '',
						'recoveryOption' => '',
						'orderId'        => absint( $legacy_order_id ),
						'context'        => array( 'legacyMetaQueue' => true ),
					);
				}
				if ( count( $legacy_orders ) < $legacy_page_size ) {
					break;
				}
				$legacy_offset += $legacy_page_size;
				if ( 4 === $legacy_page ) {
					$result['remaining'] = true; // More pages than one pass may read.
				}
			}
		}

		if ( empty( $queue_items ) ) {
			$result['status'] = $result['remaining'] ? 'waiting' : 'empty';
			return $result;
		}

		foreach ( $queue_items as $queue_item ) {
			/* The setting can be disabled while a batch of up to five orders is already
			 * running. Re-check it before every order so a mid-batch admin change is
			 * respected without consuming/removing the durable queue entry. */
			if ( ! $this->is_order_submission_enabled() ) {
				$result['status']    = 'disabled';
				$result['remaining'] = true;
				break;
			}

			$order_id = absint( $queue_item['orderId'] );
			$order    = wc_get_order( $order_id );

			if ( ! $order instanceof WC_Order ) {
				$result['skipped']++;
				$this->cleanup_order_queue_item( $queue_item );
				continue;
			}

			if ( $this->order_was_already_sent_to_mobo( $order ) ) {
				$result['skipped']++;
				$this->cleanup_order_queue_item( $queue_item );
				continue;
			}

			/* S1: on a clone/staging copy (or an un-reprovisioned domain move) no queued,
			 * running or uncertain order copied from the original may reach the Source,
			 * not even for reconciliation. Hold it for manual review and retire the
			 * queue marker so a later re-provisioning cannot silently replay it. */
			if ( $this->clone_guard_blocks_purchase() ) {
				$this->hold_order_for_clone_review( $order, 'queue_processor' );
				$result['skipped']++;
				$result['status'] = 'clone_guard_blocked';
				$this->cleanup_order_queue_item( $queue_item );
				continue;
			}

			if ( ! $this->order_status_allows_submission( $order ) ) {
				$nonprocessing_attempt_state = $this->get_order_submission_attempt_state( $order );
				if ( 'running_recent' === $nonprocessing_attempt_state ) {
					/* The remote payment may be live: do not overwrite running with
					 * aborted from another worker's stale order snapshot. */
					$result['skipped']++;
					$result['remaining'] = true;
					continue;
				}
				if ( 'running_stale' === $nonprocessing_attempt_state ) {
					$quarantined = $this->quarantine_stale_queued_order_attempt( $order_id );
					if ( 'uncertain' === $quarantined ) {
						$fresh_uncertain = wc_get_order( $order_id );
						$reconciled = $fresh_uncertain instanceof WC_Order ? $this->reconcile_uncertain_paid_order_with_cart_lock( $fresh_uncertain ) : false;
						if ( true === $reconciled ) { $result['success']++; } else { $result['skipped']++; }
						$this->cleanup_order_queue_item( $queue_item );
					} elseif ( 'already_sent' === $quarantined ) {
						$result['skipped']++;
						$this->cleanup_order_queue_item( $queue_item );
					} else {
						$result['skipped']++;
						$result['remaining'] = true;
					}
					continue;
				}
				if ( 'uncertain' === $nonprocessing_attempt_state ) {
					$reconciled = $this->reconcile_uncertain_paid_order_with_cart_lock( $order );
					if ( true === $reconciled ) { $result['success']++; } else { $result['skipped']++; }
					$this->cleanup_order_queue_item( $queue_item );
					continue;
				}
				/* A cancelled/refunded/on-hold order must not remain visually "queued" after
				 * its durable queue marker is removed. Record a terminal pre-payment abort. */
				$drop_status = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
				$drop_scope  = $this->get_order_mobo_item_scope( $order );
				if ( 'completed' === sanitize_key( (string) $order->get_status() ) && in_array( $drop_status, array( '', 'queued' ), true ) && $this->order_scope_is_submittable( $drop_scope ) ) {
					/* Round 6 item 1: a completed order is held for Send/Dismiss
					 * (Retry acts as Send), never left as a bare abort. */
					$this->hold_completed_for_review( $order, $drop_status, $drop_scope );
				} elseif ( 'queued' === $drop_status || ( '' === $drop_status && $this->order_scope_has_mobo_items( $drop_scope ) ) ) {
					$order->delete_meta_data( '_mobo_order_submit_queued' );
					$order->delete_meta_data( '_mobo_order_submit_context' );
					$order->delete_meta_data( '_mobo_order_submit_attempted' );
					$order->delete_meta_data( '_mobo_order_submit_attempted_at' );
					$this->bump_order_outcome_counter( 'aborted' );
					$order->update_meta_data( '_mobo_order_submit_status', 'aborted' );
					$order->update_meta_data( '_mobo_order_last_error_code', 'order_not_processing' );
					$order->update_meta_data( '_mobo_order_last_error', 'Order left processing before Mobo submission started.' );
					$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
					$order->save();
					$this->append_order_log( $order, 'queued_order_aborted_not_processing', array( 'status' => sanitize_key( (string) $order->get_status() ) ) );
					/* Round 3 item 2: never a silent drop. */
					$brand = $this->order_brand( $order );
					$order->add_order_note( sprintf( 'سفارش پیش از شروع خرید از %2$s از وضعیت «در حال انجام» خارج شد (وضعیت فعلی: %1$s)؛ خرید خودکار انجام نشد. اگر هنوز باید از %2$s خریده شود، «ارسال مجدد به %2$s» را بزنید.', function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( (string) $order->get_status() ) : sanitize_key( (string) $order->get_status() ), $brand ) );
					$this->report_order_problem( $order, 'order_dropped_not_processing', 'warn', 'سفارش پیش از خرید از ' . $brand . ' از «در حال انجام» خارج شد؛ خرید خودکار انجام نشد', 'Order left processing before the Mobo purchase started.', array( 'wooStatus' => sanitize_key( (string) $order->get_status() ), 'previousStatus' => $drop_status ) );
				}
				$result['skipped']++;
				$this->cleanup_order_queue_item( $queue_item );
				continue;
			}

			/* A historical failed/aborted purchase must never be revived just
			 * because an old recovery row survived a crash or a queue rewrite.
			 * Only a separately authorized administrator action may retry it.
			 * A price-review order is terminal for automation in the same way. */
			$durable_submit_status = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
			if ( self::SHIPPING_HOLD_STATUS === $durable_submit_status ) {
				/* Becomes "ready to send" (Send/Dismiss) once the mapping exists; never re-bought automatically. */
				$result['skipped']++;
				$this->cleanup_order_queue_item( $queue_item );
				continue;
			}
			if ( in_array( $durable_submit_status, array( 'failed', 'aborted', 'price_review', 'blocked_clone', 'held_stale', 'dismissed_stale', 'held_refunded', self::COMPLETED_REVIEW_STATUS, self::ADDRESS_HOLD_STATUS, self::UNPAID_REVIEW_STATUS ), true ) ) {
				$result['skipped']++;
				$this->cleanup_order_queue_item( $queue_item );
				continue;
			}
			$attempt_state = $this->get_order_submission_attempt_state( $order );
			if ( 'running_recent' === $attempt_state ) {
				/* The original request may still be alive. Never overlap a second purchase attempt. */
				$result['skipped']++;
				$result['remaining'] = true;
				continue;
			}
			if ( 'running_stale' === $attempt_state ) {
				$quarantined = $this->quarantine_stale_queued_order_attempt( $order_id );
				if ( 'uncertain' === $quarantined ) {
					$fresh_uncertain = wc_get_order( $order_id );
					$reconciled = $fresh_uncertain instanceof WC_Order ? $this->reconcile_uncertain_paid_order_with_cart_lock( $fresh_uncertain ) : false;
					if ( true === $reconciled ) { $result['success']++; } else { $result['skipped']++; }
					$this->cleanup_order_queue_item( $queue_item );
				} elseif ( 'already_sent' === $quarantined ) {
					$result['skipped']++;
					$this->cleanup_order_queue_item( $queue_item );
				} else {
					$result['skipped']++;
					$result['remaining'] = true;
				}
				continue;
			}
			if ( 'uncertain' === $attempt_state && 'deferred' === $this->requeue_interrupted_uncertain_attempt( $order_id ) ) {
				/* G13: an "uncertain" order that provably never reached Checkout. */
				$result['skipped']++;
				$result['remaining'] = true;
				continue;
			}
			if ( 'uncertain' === $attempt_state ) {
				$reconciled = $this->reconcile_uncertain_paid_order_with_cart_lock( $order );
				if ( true === $reconciled ) { $result['success']++; } else { $result['skipped']++; }
				$this->cleanup_order_queue_item( $queue_item );
				/* B2-6: a breaker window or a busy cart lock must not end the
				 * (read-only) reconciliation for good: retry with backoff, bounded. */
				if ( true !== $reconciled ) {
					$this->schedule_uncertain_reconciliation_retry( $order, $reconciled );
				}
				continue;
			}

			$scope = $this->get_order_mobo_item_scope( $order );
			if ( 'invalid' === sanitize_key( (string) ( isset( $scope['status'] ) ? $scope['status'] : '' ) ) ) {
				$result['skipped']++;
				$this->mark_order_scope_invalid( $order, $scope, 'queue_processor' );
				$this->cleanup_order_queue_item( $queue_item );
				continue;
			}
			if ( ! $this->order_scope_has_mobo_items( $scope ) ) {
				$result['skipped']++;
				$this->mark_order_as_not_mobo( $order, $scope, 'queue_processor' );
				$this->cleanup_order_queue_item( $queue_item );
				continue;
			}
			if ( ! $this->order_scope_is_submittable( $scope ) ) {
				$result['skipped']++;
				$this->mark_order_scope_unsubmittable( $order, $scope, 'queue_processor' );
				$this->cleanup_order_queue_item( $queue_item );
				continue;
			}
			if ( 'none' === $attempt_state && $this->order_needs_unpaid_approval( $order ) ) {
				$result['skipped']++;
				$this->hold_unpaid_for_review( $order, $scope, 'queue_processor' );
				$this->cleanup_order_queue_item( $queue_item );
				continue;
			}
			$current_connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
			if ( $current_connection_id <= 0 || $current_connection_id !== absint( $scope['connectionId'] ) ) {
				/* Never mutate another Connection's Woo order state from this worker. A
				 * correctly scoped work-queue row cannot reach this branch; legacy/global
				 * evidence is left intact for the owning Connection to consume. */
				$result['skipped']++;
				$result['remaining'] = true;
				continue;
			}

			/* G1: a row queued by 10.33.67 (no order meta, no gen marker) older than
			 * 24 h is never bought automatically: held for the administrator with its
			 * queue row removed - the same single decision the post-upgrade catch-up
			 * and the one-time hold make for the same order. */
			if ( ! empty( $queue_item['legacyRow'] ) && $this->upgrade_order_exceeds_auto_window( $order, absint( $queue_item['queuedAt'] ?? 0 ) ) ) {
				$held = $this->hold_upgrade_order_locked( $order_id, 'legacy_queued', 'queue_processor_legacy_row' );
				$result['skipped']++;
				if ( true === $held ) {
					$this->cleanup_order_queue_item( $queue_item );
				} else {
					$result['remaining'] = true; // Busy/changed: decide again later, never buy now.
				}
				continue;
			}

			$context = is_array( $queue_item['context'] ) ? $queue_item['context'] : array();
			$context['connectionId'] = $current_connection_id;
			$context['processor'] = $source;

			$result['processed']++;
			/* Correlate every purchase step (eligibility, checkout, wallet, details) of
			 * this order; record the outcome for the remote diagnostics bundle. */
			$order_scope   = class_exists( 'Mobo_Core_Correlation' ) ? Mobo_Core_Correlation::push( 'order', $order_id ) : 0;
			$order_started = microtime( true );
			try {
				try {
					$submit = $this->submit_order_to_mobo( $order, $context );
				} catch ( Throwable $submit_error ) {
					$submit = $this->handle_order_submission_exception( $order_id, $queue_item, $submit_error );
				}
				if ( class_exists( 'Mobo_Core_Error_Log' ) ) {
					Mobo_Core_Error_Log::record_event( 'order', (string) $order_id, true === $submit ? 'submitted' : ( is_wp_error( $submit ) ? (string) $submit->get_error_code() : 'not_submitted' ), (int) round( ( microtime( true ) - $order_started ) * 1000 ) );
					if ( is_wp_error( $submit ) && ! in_array( $submit->get_error_code(), array( 'mobo_core_order_submission_busy', 'mobo_core_order_submission_deferred', 'mobo_core_order_submission_superseded', 'mobo_core_order_not_processing' ), true ) ) {
						Mobo_Core_Error_Log::capture_wp_error( 'order', $submit, array( 'orderId' => $order_id ) );
					}
				}
			} finally {
				if ( $order_scope > 0 ) {
					Mobo_Core_Correlation::pop( $order_scope );
				}
			}

			if ( is_wp_error( $submit ) && in_array( $submit->get_error_code(), array( 'mobo_core_order_submission_busy', 'mobo_core_order_submission_lock_unavailable', 'mobo_core_order_submission_state_persist_failed', 'mobo_core_order_submission_deferred' ), true ) ) {
				$result['skipped']++;
				$result['remaining'] = true;
				/* B2-8: a busy/locked row gets a short backoff instead of staying at
				 * the head of the due page (deferrals already carry their own). */
				if ( 'mobo_core_order_submission_deferred' !== $submit->get_error_code() ) {
					$this->queue_mobo_order_id_for_later( $order_id, is_array( $queue_item['context'] ) ? $queue_item['context'] : array(), time() + 60 );
				}
				continue;
			}
			if ( is_wp_error( $submit ) && 'mobo_core_order_submission_uncertain' === $submit->get_error_code() ) {
				/* Keep the exact queue row for one later positive-only reconciliation pass.
				 * The next pass never replays Checkout/Wallet: the uncertain-state branch
				 * above only performs GET Details reconciliation, then retires the row. */
				$result['skipped']++;
				$result['remaining'] = true;
				continue;
			}

			$this->cleanup_order_queue_item( $queue_item );

			/* Price review: queue row retired above, so later paid orders proceed. */
			if ( is_wp_error( $submit ) && in_array( $submit->get_error_code(), array( 'mobo_core_order_submission_shipping_hold', 'mobo_core_order_submission_address_hold' ), true ) ) {
				$result['skipped']++;
				continue;
			}
			if ( is_wp_error( $submit ) && in_array( $submit->get_error_code(), array( 'mobo_core_order_submission_superseded', 'mobo_core_order_submission_uncertain', 'mobo_core_order_submission_aborted', 'mobo_core_order_not_processing', 'mobo_core_order_submission_price_review', 'mobo_core_order_submission_stale_hold' ), true ) ) {
				$result['skipped']++;
				continue;
			}

			if ( true === $submit ) {
				$result['success']++;
				$completed_order = wc_get_order( $order_id );
				if ( $completed_order instanceof WC_Order ) {
					$purchase_fingerprint = sanitize_text_field( (string) $completed_order->get_meta( '_mobo_order_purchase_business_fingerprint', true ) );
					if ( '' !== $purchase_fingerprint ) {
						$this->mark_post_payment_order_divergence( $order_id, array( 'fingerprint' => $purchase_fingerprint ) );
						$completed_order = wc_get_order( $order_id );
					}
				}
				$post_payment_diverged = $completed_order instanceof WC_Order && 'yes' === (string) $completed_order->get_meta( '_mobo_order_post_payment_diverged', true );
				$current_status        = $completed_order instanceof WC_Order ? sanitize_key( (string) $completed_order->get_status() ) : '';

				/* Never overwrite a cancellation/on-hold/completion that raced with the remote
				 * Wallet call. Mobo success is durable, but local status must be preserved and
				 * reviewed instead of being silently forced back to processing/completed. */
				/* Review2 5: an order that was already "completed" when its purchase
				 * started - released by the administrator (admin_send) or completed by
				 * the gateway (payment_complete) - is simply bought, not a race. */
				$expected_completed = 'completed' === $current_status && $completed_order instanceof WC_Order
					&& in_array( (string) $completed_order->get_meta( '_mobo_order_paid_trigger', true ), array( 'payment_complete', 'admin_send' ), true );
				if ( $completed_order instanceof WC_Order && ( $post_payment_diverged || ( 'processing' !== $current_status && ! $expected_completed ) ) ) {
					$completed_order->update_meta_data( '_mobo_order_requires_review', 'yes' );
					$completed_order->update_meta_data( '_mobo_order_status_transition_suppressed', time() );
					$completed_order->save();
					$this->append_order_log(
						$completed_order,
						'order_submission_status_transition_suppressed',
						array( 'status' => $current_status, 'postPaymentDiverged' => $post_payment_diverged )
					);
				} elseif (
					$completed_order instanceof WC_Order
					&& 'all_mobo' === (string) $scope['status']
					&& Mobo_Core_Settings::enabled( 'mobo_core_mobo_order_auto_complete_enabled', '1' )
				) {
					$brand = self::scope_brand( $scope );
					$completed_order->update_status( 'completed', 'همه اقلام سفارش از ' . $brand . ' بودند؛ سفارش با موفقیت در ' . $brand . ' ثبت شد و وضعیت به تکمیل شده تغییر کرد.', true );
				}
			} else {
				$result['failed']++;
			}
		}

		/* PERF06: end-of-batch continuation must not re-materialize the full
		 * primary queue. A count failure is an error, not an empty queue. */
		/* Only DUE rows ask for an immediate continuation; backed-off rows are
		 * picked up by a later runner pass once available_at is reached. */
		if ( $row_mode ) {
			$primary_counts = Mobo_Core_Work_Queue_Store::pending_due_counts_strict( self::ORDER_QUEUE_TYPE );
			$primary_count  = is_array( $primary_counts ) ? absint( $primary_counts['due'] ) : -1;
		} else {
			$primary_count = 0;
			foreach ( $this->get_option_backed_order_queue() as $option_item ) {
				if ( ! is_array( $option_item ) || ! isset( $option_item['nextAttemptAt'] ) || absint( $option_item['nextAttemptAt'] ) <= time() ) {
					$primary_count++;
				}
			}
		}
		if ( $primary_count < 0 ) {
			$result['status'] = 'queue-read-failed';
			$result['remaining'] = true;
			return $result;
		}
		if ( $primary_count > 0 || ! empty( $this->get_order_queue_recovery_items( 1 ) ) ) {
			$result['remaining'] = true;
		}
		if ( $this->order_recovery_read_failed ) {
			$result['status'] = 'queue-read-failed';
			$result['remaining'] = true;
		}
		return $result;
	}

	private function is_order_submission_enabled() {
		return Mobo_Core_Order_Submission_Policy::is_enabled();
	}

	private function order_was_already_sent_to_mobo( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return true;
		}

		$submitted = (string) $order->get_meta( '_mobo_order_submitted', true );
		$mobo_id   = absint( $order->get_meta( '_mobo_order_id', true ) );

		return 'yes' === $submitted || $mobo_id > 0;
	}

	/**
	 * Bought lock: once an order has a confirmed Source purchase, no later hook,
	 * sweep or scope / hold evaluation may change its purchase status or flag it
	 * for review (the purchase itself, cancel/refund notes and the admin's own
	 * actions are separate paths).
	 *
	 * @param mixed  $order  Order.
	 * @param string $source Caller (log only).
	 * @return bool True when the order is bought and must not be touched.
	 */
	private function bought_order_locked( $order, $source = '' ) {
		if ( ! $order instanceof WC_Order || ! $this->order_was_already_sent_to_mobo( $order ) ) {
			return false;
		}
		$proof = $this->bought_proof( $order );
		if ( 'unproven' === $proof && ! self::$proof_lookup_failed && 'copied' === (string) $order->get_meta( '_mobo_order_bought_unproven', true ) ) {
			$this->reclassify_stale_copied( $order );
		}
		if ( 'proven' !== $proof && ! self::$proof_lookup_failed ) {
			/* Purchase meta that does not belong to THIS order (copied by a renewal /
			 * duplication plugin, or unprovable): never bought automatically (no
			 * double purchase), never silent - the administrator is told. */
			$this->flag_unproven_bought( $order, $proof, $source );
		} elseif ( 'proven' === $proof ) {
			$this->retry_revenue_record( $order );
			if ( class_exists( 'Mobo_Core_Logger' ) && method_exists( 'Mobo_Core_Logger', 'debug' ) ) {
				Mobo_Core_Logger::debug( 'Bought order left untouched by a later hook.', array( 'orderId' => absint( $order->get_id() ), 'source' => sanitize_key( (string) $source ) ) );
			}
		}
		return true;
	}

	/** Meta binding a recorded purchase to the order it was made for. */
	const META_BOUGHT_FOR = '_mobo_order_bought_for';

	/**
	 * Whether the purchase meta on an order belongs to THIS order:
	 *  - proven:   _mobo_order_bought_for is this order's id; or (no binding:
	 *              orders bought before it existed, e.g. by 10.33.67) the purchase
	 *              ledger maps this order id to the same Mobo order, or the
	 *              purchase was recorded AFTER this order was created
	 *              (_mobo_order_submitted_at >= date_created - 60 s; a copy is
	 *              always created after the original was bought), or - with no
	 *              time evidence - the revenue record names this order id.
	 *              A proven unbound order gets its binding written now.
	 *              Time / record evidence never self-binds while another order
	 *              shares the Mobo order (only the purchase binding or the
	 *              ledger prove a shared Mobo order).
	 *  - copied:   POSITIVE LOCAL PROOF of a source (local_copy_source(): a lower
	 *              id order of this store that owns the purchase independently of
	 *              any date) and the binding names it, or the purchase predates
	 *              this order - never when this order's own revenue record or the
	 *              purchase ledger names this order, never for an import;
	 *  - unproven: everything else (the administrator verifies in the Mobo panel).
	 * "copied" only chooses the note text. Copies and unproven orders are
	 * flagged; no plugin path (automatic or manual) re-buys an order that
	 * carries purchase meta.
	 *
	 * @param WC_Order $order Order.
	 * @return string proven|copied|unproven
	 */
	private function bought_proof( $order ) {
		self::$proof_lookup_failed = false;
		$order_id = absint( $order->get_id() );
		$bound    = absint( $order->get_meta( self::META_BOUGHT_FOR, true ) );
		$mobo_id  = absint( $order->get_meta( '_mobo_order_id', true ) );
		if ( $bound > 0 && $bound === $order_id ) {
			if ( '' !== (string) $order->get_meta( '_mobo_order_bought_unproven', true ) ) {
				$this->clear_false_unproven( $order ); // A flag left by an earlier build / a busy lock at binding time.
			}
			return 'proven';
		}
		if ( $bound > 0 ) {
			/* Bound to another order: "copied" only with POSITIVE LOCAL PROOF - that
			 * order exists in this store, owns the purchase and has a lower id.
			 * Otherwise (an import from another store, a deleted source) at most
			 * unproven: verified by the administrator, never cleared. */
			return $this->copied_or_unproven( $order );
		}
		if ( $mobo_id > 0 && $this->ledger_mobo_order_id( $order_id, $order ) === $mobo_id ) {
			return $this->bind_proven_purchase( $order, 'ledger' );
		}
		$time = $this->purchase_time_verdict( $order );
		if ( 'copy' === $time ) {
			return $this->copied_or_unproven( $order );
		}
		if ( 'original' === $time || self::revenue_record_names( $order, $order_id ) ) {
			/* Never self-bind on time / record evidence while ANY other order of
			 * this store carries the same Mobo order (a duplicate within the
			 * tolerance, meta copied onto an OLDER order, a completed copy whose
			 * revenue record an earlier build wrote): unproven, flagged - only
			 * the purchase binding or the ledger prove a shared Mobo order.
			 * The ledger naming ANOTHER order (existing or permanently deleted)
			 * outranks time / record evidence: this order did not buy it. */
			if ( $mobo_id > 0 && $this->ledger_names_other_order( $order ) ) {
				return 'unproven';
			}
			$others = $this->other_orders_with_same_mobo_id( $order );
			if ( null === $others ) {
				return 'unproven'; // Lookup failed: no binding now (not flagged, see bought_order_locked()).
			}
			return $others > 0 ? 'unproven' : $this->bind_proven_purchase( $order, 'original' === $time ? 'time' : 'record' );
		}
		return 'unproven';
	}

	/**
	 * "copied" only with positive local proof of a source, and never when this
	 * order's own revenue record or the purchase ledger names this order (it
	 * owns the purchase whatever its dates say); never for an import.
	 *
	 * @param WC_Order $order Order.
	 * @return string copied|unproven
	 */
	private function copied_or_unproven( $order ) {
		$order_id = absint( $order->get_id() );
		$mobo_id  = absint( $order->get_meta( '_mobo_order_id', true ) );
		if ( self::revenue_record_names( $order, $order_id ) && absint( $order->get_meta( self::META_BOUGHT_FOR, true ) ) <= 0 ) {
			/* Its own record proves a "copy"-dated order only as a TIMEZONE skew:
			 * the purchase at most 14 h (the largest UTC offset) before the order's
			 * creation, NO other order of any status carries the Mobo order, and
			 * the purchase ledger names no other local order for it. A 10.33.67-era
			 * copy whose source was deleted carries a false own record (no proof
			 * gate then) and a purchase days before it - it stays unproven. */
			$skew = self::order_created_timestamp( $order ) - ( is_numeric( $order->get_meta( '_mobo_order_submitted_at', true ) ) ? absint( $order->get_meta( '_mobo_order_submitted_at', true ) ) : 0 );
			if ( $skew > self::allowed_timezone_skew() || $this->ledger_names_other_order( $order ) ) {
				return 'unproven';
			}
			$others = $this->other_orders_with_same_mobo_id( $order );
			return 0 === $others ? $this->bind_proven_purchase( $order, 'record_skew' ) : 'unproven';
		}
		if ( self::revenue_record_names( $order, $order_id ) || ( $mobo_id > 0 && $this->ledger_mobo_order_id( $order_id, $order ) === $mobo_id ) ) {
			return 'unproven';
		}
		return null !== $this->local_copy_source( $order ) && ! self::created_by_import( $order ) ? 'copied' : 'unproven';
	}

	/** Largest timezone offset (UTC+14): the cap of the skew an own record may explain. */
	const MAX_TIMEZONE_SKEW = 50400;

	/**
	 * The skew (seconds) an own record may explain: this site's absolute UTC
	 * offset plus one hour, capped at 14 h (10.33.67 stored local time as GMT
	 * on some sites - the offset of THIS site, not any timezone).
	 *
	 * @return int
	 */
	public static function allowed_timezone_skew() {
		$offset = 0;
		if ( function_exists( 'wp_timezone' ) ) {
			try {
				$offset = (int) wp_timezone()->getOffset( new DateTime( 'now', new DateTimeZone( 'UTC' ) ) );
			} catch ( Throwable $e ) {
				$offset = 0;
			}
		} elseif ( function_exists( 'get_option' ) ) {
			$offset = (int) round( (float) get_option( 'gmt_offset', 0 ) * 3600 );
		}
		/* A genuine skew is (local - UTC) and is negative west of UTC, where it never
		 * reaches this bound: only a positive offset widens the window. */
		return (int) min( self::MAX_TIMEZONE_SKEW, max( 0, $offset ) + 3600 );
	}

	/**
	 * Clears an order's payment guard only when it belongs to the order's recorded
	 * purchase (same Mobo order) or the purchase is proven; a guard of an unproven /
	 * copied order is left for review.
	 */
	private function clear_payment_guard_if_owned( $order ) {
		$order_id = absint( $order->get_id() );
		$guard    = $this->read_order_payment_guard( $order_id );
		if ( ! is_array( $guard ) ) {
			return;
		}
		$context    = isset( $guard['context'] ) && is_array( $guard['context'] ) ? $guard['context'] : array();
		$guard_mobo = absint( $context['moboOrderId'] ?? ( $guard['moboOrderId'] ?? 0 ) );
		if ( ( $guard_mobo > 0 && $guard_mobo === absint( $order->get_meta( '_mobo_order_id', true ) ) ) || 'proven' === $this->bought_proof( $order ) ) {
			$this->clear_order_payment_guard( $order_id );
		}
	}

	/** @return bool The purchase ledger maps this order's Mobo order to a DIFFERENT order id (deleted ones included). */
	private function ledger_names_other_order( $order ) {
		$mobo_id = absint( $order->get_meta( '_mobo_order_id', true ) );
		if ( $mobo_id <= 0 ) {
			return false;
		}
		$ledger = $this->read_submission_ledger();
		foreach ( (array) ( $ledger['orders'] ?? array() ) as $key => $mapped ) {
			if ( absint( $mapped ) === $mobo_id && absint( $key ) !== absint( $order->get_id() ) ) {
				return true; // Another order (existing or permanently deleted) bought this Mobo order.
			}
		}
		return false;
	}

	/** @return bool The order's revenue-ledger record names this order id. */
	private static function revenue_record_names( $order, $order_id ) {
		$record = $order->get_meta( '_mobo_revenue_ledger_v1', true );
		return is_array( $record ) && absint( $record['orderId'] ?? 0 ) > 0 && absint( $record['orderId'] ) === absint( $order_id );
	}

	/**
	 * Date-independent proof that an order owns its purchase: bound to itself,
	 * the purchase ledger maps it to its Mobo order, or its revenue record names it.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function owns_purchase_independently( $order ) {
		$order_id = absint( $order->get_id() );
		$mobo_id  = absint( $order->get_meta( '_mobo_order_id', true ) );
		return absint( $order->get_meta( self::META_BOUGHT_FOR, true ) ) === $order_id
			|| ( $mobo_id > 0 && $this->ledger_mobo_order_id( $order_id, $order ) === $mobo_id )
			|| self::revenue_record_names( $order, $order_id );
	}

	/**
	 * Whether the Mobo purchase recorded on an order is proven to be THIS
	 * order's (the revenue ledger records only those). Fail closed.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function purchase_proven( $order ) {
		static $instance = null;
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		if ( null === $instance ) {
			$instance = new self();
		}
		try {
			return 'proven' === $instance->bought_proof( $order );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/** @var bool The last bought_proof() could not complete a lookup (a DB error, not evidence). */
	private static $proof_lookup_failed = false;

	/**
	 * Positive local proof of a copy: another order IN THIS STORE with a lower
	 * id, the same _mobo_order_id, an earlier creation date when both are
	 * known, that OWNS the purchase by date-independent proof (bound to itself,
	 * ledger, or its own revenue record) - and, when this order is bound,
	 * exactly the bound order.
	 *
	 * @param WC_Order $order Order.
	 * @return int|null Source order id, or null (none / unknown).
	 */
	private function local_copy_source( $order ) {
		$order_id = absint( $order->get_id() );
		$mobo_id  = absint( $order->get_meta( '_mobo_order_id', true ) );
		$bound    = absint( $order->get_meta( self::META_BOUGHT_FOR, true ) );
		if ( $mobo_id <= 0 ) {
			return null;
		}
		$candidates = array();
		if ( $bound > 0 && $bound !== $order_id ) {
			$candidates = array( $bound );
		} else {
			$ids = $this->all_order_ids_with_mobo_id( $mobo_id );
			if ( null === $ids ) {
				return null;
			}
			$candidates = $ids;
		}
		$created = self::order_created_timestamp( $order );
		foreach ( $candidates as $candidate_id ) {
			$candidate_id = absint( $candidate_id );
			if ( $candidate_id <= 0 || $candidate_id === $order_id ) {
				continue;
			}
			$source = function_exists( 'wc_get_order' ) ? wc_get_order( $candidate_id ) : null;
			if ( ! $source instanceof WC_Order || absint( $source->get_meta( '_mobo_order_id', true ) ) !== $mobo_id ) {
				continue;
			}
			/* The candidate must own the purchase by DATE-INDEPENDENT proof; one
			 * whose binding or record names THIS order carries this order's copied
			 * meta (merge into an older order) and is never the source. */
			$names_this = absint( $source->get_meta( self::META_BOUGHT_FOR, true ) ) === $order_id || self::revenue_record_names( $source, $order_id );
			if ( $names_this || ! $this->owns_purchase_independently( $source ) ) {
				continue;
			}
			$source_created = self::order_created_timestamp( $source );
			/* Ids are immutable and only grow: the source must have a lower id, and
			 * (when both dates are known) an earlier creation date too - an edited
			 * date or a timezone skew can never turn the genuine order into a copy. */
			$earlier        = $candidate_id < $order_id && ( $source_created <= 0 || $created <= 0 || $source_created < $created );
			if ( $earlier ) {
				return $candidate_id;
			}
		}
		return null;
	}

	/** @return int|null How many OTHER orders carry the same Mobo order (null = lookup failed). */
	private function other_orders_with_same_mobo_id( $order ) {
		$mobo_id = absint( $order->get_meta( '_mobo_order_id', true ) );
		if ( $mobo_id <= 0 ) {
			return 0;
		}
		$all = $this->all_order_ids_with_mobo_id( $mobo_id );
		if ( null === $all ) {
			return null;
		}
		return count( array_diff( $all, array( absint( $order->get_id() ) ) ) );
	}

	/**
	 * Every shop order carrying this Mobo order: the order lookup (registered
	 * statuses + trash) united with the status-free direct meta query.
	 *
	 * @param int $mobo_id Mobo order id.
	 * @return int[]|null Ascending; null when a lookup failed.
	 */
	private function all_order_ids_with_mobo_id( $mobo_id ) {
		$ids = $this->order_ids_with_mobo_id( $mobo_id );
		$raw = $this->order_ids_with_mobo_id_any_status( $mobo_id );
		if ( null === $ids || null === $raw ) {
			return null;
		}
		$all = array_values( array_unique( array_merge( $ids, $raw ) ) );
		sort( $all );
		return $all;
	}

	/**
	 * Shop orders carrying this Mobo order, read directly from order meta with
	 * NO status filter (an unregistered status such as "shipped" left by a
	 * deactivated plugin still counts). Fail closed.
	 *
	 * @param int $mobo_id Mobo order id.
	 * @return int[]|null Null when the read failed.
	 */
	private function order_ids_with_mobo_id_any_status( $mobo_id ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) ) {
			return array();
		}
		$hpos = class_exists( 'Mobo_Core_Revenue_Ledger' ) && method_exists( 'Mobo_Core_Revenue_Ledger', 'hpos_meta_table' ) ? (string) Mobo_Core_Revenue_Ledger::hpos_meta_table() : '';
		if ( '' !== $hpos ) {
			$store  = '\\Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore';
			$orders = class_exists( $store ) && method_exists( $store, 'get_orders_table_name' ) ? (string) call_user_func( array( $store, 'get_orders_table_name' ) ) : $wpdb->prefix . 'wc_orders';
			$sql    = "SELECT DISTINCT m.order_id FROM {$hpos} m INNER JOIN {$orders} o ON o.id = m.order_id AND o.type = 'shop_order' WHERE m.meta_key = '_mobo_order_id' AND m.meta_value = %s LIMIT 5";
		} else {
			$sql = "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'shop_order' WHERE m.meta_key = '_mobo_order_id' AND m.meta_value = %s LIMIT 5";
		}
		$wpdb->last_error = '';
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, (string) absint( $mobo_id ) ) );
		if ( '' !== (string) $wpdb->last_error || ! is_array( $ids ) ) {
			self::$proof_lookup_failed = true;
			return null;
		}
		return array_values( array_filter( array_map( 'absint', $ids ) ) );
	}

	/** @return int[]|null Up to 3 order ids carrying this Mobo order id (ascending); null = lookup failed. */
	private function order_ids_with_mobo_id( $mobo_id ) {
		global $wpdb;
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		if ( isset( $wpdb ) && is_object( $wpdb ) ) {
			$wpdb->last_error = '';
		}
		/* Every status, TRASH included: a copy whose source was trashed must not
		 * look like the only order carrying the purchase. */
		$statuses = function_exists( 'wc_get_order_statuses' ) ? array_map( static function ( $k ) { return 0 === strpos( (string) $k, 'wc-' ) ? substr( (string) $k, 3 ) : (string) $k; }, array_keys( (array) wc_get_order_statuses() ) ) : array();
		$args     = array(
			'limit'      => 3,
			'return'     => 'ids',
			'orderby'    => 'ID',
			'order'      => 'ASC',
			'meta_key'   => '_mobo_order_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one bounded lookup.
			'meta_value' => (string) absint( $mobo_id ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		);
		if ( ! empty( $statuses ) ) {
			$args['status'] = array_values( array_unique( array_merge( $statuses, array( 'trash' ) ) ) );
		}
		$ids = wc_get_orders( $args );
		if ( ( isset( $wpdb ) && is_object( $wpdb ) && '' !== (string) $wpdb->last_error ) || ! is_array( $ids ) ) {
			self::$proof_lookup_failed = true;
			return null;
		}
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Pure-ish: when the recorded purchase happened relative to this order.
	 *
	 * @param WC_Order $order Order.
	 * @return string original (recorded after the order was created) | copy (before) | unknown
	 */
	private function purchase_time_verdict( $order ) {
		return self::purchase_time_verdict_with( $order->get_meta( '_mobo_order_submitted_at', true ), self::order_created_timestamp( $order ) );
	}

	/** @return bool The order was created by an import (its purchase may be genuine: never stripped). */
	private static function created_by_import( $order ) {
		$via = method_exists( $order, 'get_created_via' ) ? sanitize_key( (string) $order->get_created_via() ) : '';
		return '' !== $via && false !== strpos( $via, 'import' );
	}

	/** Pure: see purchase_time_verdict(). @return string */
	public static function purchase_time_verdict_with( $submitted_at, $created_at ) {
		/* A non-Unix value (absint('2024-05-01 ...') = 2024) or a far future one
		 * is no evidence. */
		$submitted_at = is_numeric( $submitted_at ) ? absint( $submitted_at ) : 0;
		$created_at   = absint( $created_at );
		if ( $submitted_at < 1000000000 || $submitted_at > time() + 86400 || $created_at <= 0 ) {
			return 'unknown';
		}
		return $submitted_at + 60 >= $created_at ? 'original' : 'copy';
	}

	/**
	 * Write the binding of a proven unbound purchase; clear a false unproven flag.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $basis ledger (strong: the "previous note was wrong" note) |
	 *                        time | record | record_skew (weak: the flag clears
	 *                        with a neutral note - nothing else carries the Mobo
	 *                        order now).
	 * @return string 'proven'
	 */
	private function bind_proven_purchase( $order, $basis = 'time' ) {
		$order->update_meta_data( self::META_BOUGHT_FOR, absint( $order->get_id() ) );
		$this->clear_false_unproven( $order, false, $basis );
		$order->save_meta_data();
		return 'proven';
	}

	/**
	 * An order flagged "copied / unproven" by an earlier build is proven now:
	 * drop the flag, resolve its problem, drop the review flag unless a real
	 * post-purchase reason remains, and correct the note.
	 *
	 * @param WC_Order $order Order.
	 * @param bool     $save  Save the meta now.
	 * @return bool Cleared.
	 */
	private function clear_false_unproven( $order, $save = true, $basis = 'binding' ) {
		if ( '' === (string) $order->get_meta( '_mobo_order_bought_unproven', true ) ) {
			return false;
		}
		$claimed = false;
		$this->with_order_flag_lock(
			$order,
			static function ( $fresh ) use ( &$claimed ) {
				$claimed = '' !== (string) $fresh->get_meta( '_mobo_order_bought_unproven', true );
				if ( $claimed ) {
					$fresh->delete_meta_data( '_mobo_order_bought_unproven' );
					$fresh->save_meta_data();
				}
			}
		);
		if ( ! $claimed ) {
			return false; // Already cleared by a concurrent request: no second note.
		}
		$order->delete_meta_data( '_mobo_order_bought_unproven' );
		if ( ! $this->real_review_reason( $order ) && ! self::is_later_overwrite_status( (string) $order->get_meta( '_mobo_order_submit_status', true ) ) ) {
			$order->delete_meta_data( '_mobo_order_requires_review' );
		}
		if ( $save ) {
			$order->save_meta_data();
		}
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::resolve( 'order_purchase_meta_unproven', absint( $order->get_id() ) );
		}
		if ( in_array( $basis, array( 'binding', 'ledger' ), true ) ) {
			$order->add_order_note( sprintf( 'یادداشت قبلی درباره کپی‌شده/اثبات‌نشده بودن اطلاعات خرید این سفارش درست نبود: خرید آن (Mobo Order ID: %d) برای همین سفارش ثبت شده است.', absint( $order->get_meta( '_mobo_order_id', true ) ) ) );
		} else {
			$order->add_order_note( sprintf( 'پرچم بررسی خرید این سفارش برداشته شد: اکنون هیچ سفارش دیگری در این فروشگاه سفارش %2$s %1$d را ندارد و زمان یا رکورد خرید با همین سفارش جور است.', absint( $order->get_meta( '_mobo_order_id', true ) ), $this->order_brand( $order ) ) );
		}
		$this->append_order_log( $order, 'order_bought_unproven_cleared', array() );
		return true;
	}

	/** @return bool A real post-purchase reason for review remains on the order. */
	private function real_review_reason( $order ) {
		return ! empty( $order->get_meta( '_mobo_order_changed_after_submission', true ) )
			|| 'yes' === (string) $order->get_meta( '_mobo_order_post_payment_diverged', true )
			|| ! empty( $order->get_meta( '_mobo_order_remote_lines_mismatch', true ) )
			|| 'yes' === (string) $order->get_meta( '_mobo_order_post_success_hook_failed', true )
			|| ! empty( $order->get_meta( '_mobo_order_status_transition_suppressed', true ) )
			|| $this->order_log_has( $order, 'order_submission_status_transition_suppressed' );
	}

	/** Review + one clear note for purchase meta that does not belong to this order. */
	private function flag_unproven_bought( $order, $proof, $source = '' ) {
		if ( in_array( sanitize_key( (string) $order->get_status() ), array( 'cancelled', 'refunded', 'failed', 'trash' ), true ) ) {
			return; // Nothing is to be bought: no flag.
		}
		$this->with_order_flag_lock(
			$order,
			function ( $fresh ) use ( $order, $proof, $source ) {
				if ( '' !== (string) $fresh->get_meta( '_mobo_order_bought_unproven', true ) ) {
					return; // Told once (checked under the lock, on a fresh read).
				}
				foreach ( array( $fresh, $order ) as $target ) {
					$target->update_meta_data( '_mobo_order_bought_unproven', $proof );
					$target->update_meta_data( '_mobo_order_requires_review', 'yes' );
				}
				$fresh->save_meta_data();
				$mobo_id = absint( $fresh->get_meta( '_mobo_order_id', true ) );
				$src     = $this->shared_purchase_order( $fresh, $proof );
				$fresh->add_order_note( $this->shared_purchase_note( $fresh, $proof, $src ) );
				$this->append_order_log( $fresh, 'order_bought_unproven', array( 'proof' => sanitize_key( (string) $proof ), 'source' => sanitize_key( (string) $source ), 'copySource' => $src ) );
				$this->report_order_problem( $fresh, 'order_purchase_meta_unproven', 'warn', sprintf( 'اطلاعات خرید %1$s روی این سفارش ثابت نمی‌شود؛ سفارش %1$s را در پنل بررسی کنید', $this->order_brand( $fresh ) ), 'Purchase meta on the order is copied (local source) or cannot be proven locally; never bought automatically.', array( 'proof' => sanitize_key( (string) $proof ), 'moboOrderId' => $mobo_id ) );
			}
		);
	}

	/**
	 * The other order this purchase data is shared with (for the note): the
	 * local copy source, the bound order, or another order carrying the same
	 * Mobo order (0 = none known).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $proof copied|unproven.
	 * @return int
	 */
	private function shared_purchase_order( $order, $proof ) {
		$order_id = absint( $order->get_id() );
		$src      = 'copied' === $proof ? absint( $this->local_copy_source( $order ) ) : 0;
		$bound    = absint( $order->get_meta( self::META_BOUGHT_FOR, true ) );
		if ( $src <= 0 && $bound > 0 && $bound !== $order_id && function_exists( 'wc_get_order' ) ) {
			$bound_order = wc_get_order( $bound );
			if ( $bound_order instanceof WC_Order && absint( $bound_order->get_meta( '_mobo_order_id', true ) ) === absint( $order->get_meta( '_mobo_order_id', true ) ) ) {
				$src = $bound; // Only an order of THIS store carrying the SAME Mobo order is named (an import's old-store id never).
			}
		}
		if ( $src <= 0 ) {
			$ids = $this->all_order_ids_with_mobo_id( absint( $order->get_meta( '_mobo_order_id', true ) ) );
			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				if ( absint( $id ) !== $order_id ) {
					$src = absint( $id );
					break;
				}
			}
		}
		return $src;
	}

	/**
	 * The note for an order whose purchase data is shared / unprovable (no
	 * plugin path re-buys it). Always names the Mobo order; names the other
	 * order only when it is of this store and carries the same Mobo order;
	 * wording differs for a likely copy, a likely original and an unclear pair.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $proof copied|unproven.
	 * @return string
	 */
	private function shared_purchase_note( $order, $proof, $other = null ) {
		$mobo_id = absint( $order->get_meta( '_mobo_order_id', true ) );
		$other   = null === $other ? $this->shared_purchase_order( $order, $proof ) : absint( $other );
		$brand   = $this->order_brand( $order );
		$tail    = sprintf( ' سفارش %2$s %1$d را در پنل %2$s بررسی کنید و اگر این سفارش واقعاً جدا است، در صورت نیاز سفارش جدید ثبت کنید.', $mobo_id, $brand );
		if ( $other <= 0 ) {
			return sprintf( 'داده‌ی خرید این سفارش (سفارش %2$s %1$d) از داده‌های این فروشگاه ثابت نمی‌شود و خودکار خریده نمی‌شود.', $mobo_id, $brand ) . $tail;
		}
		if ( 'copied' === $proof ) {
			return sprintf( 'داده‌ی خرید این سفارش (سفارش %3$s %1$d) با سفارش #%2$d یکی است و به نظر می‌رسد این سفارش کپی #%2$d است؛ خودکار خریده نمی‌شود.', $mobo_id, $other, $brand ) . $tail;
		}
		if ( $other < absint( $order->get_id() ) && 'copy' === $this->purchase_time_verdict( $order ) ) {
			return sprintf( 'داده‌ی خرید این سفارش (سفارش %3$s %1$d) با سفارش #%2$d یکی است و به نظر می‌رسد این سفارش کپی #%2$d است (خرید پیش از ساخته شدن این سفارش ثبت شده)؛ خودکار خریده نمی‌شود.', $mobo_id, $other, $brand ) . $tail;
		}
		$other_order = function_exists( 'wc_get_order' ) ? wc_get_order( $other ) : null;
		if ( $other_order instanceof WC_Order && in_array( sanitize_key( (string) $other_order->get_status() ), array( 'trash', 'cancelled' ), true ) ) {
			return sprintf( 'داده‌ی خرید این سفارش (سفارش %3$s %1$d) با سفارش #%2$d (در سطل زباله یا لغوشده) یکی است و خودکار خریده نمی‌شود. حذف دائمی #%2$d یا بررسی سفارش %3$s %1$d در پنل %3$s این وضعیت را برطرف می‌کند (پس از حذف، با به‌روزرسانی بعدی این سفارش یا باز کردن دوباره همین صفحه).', $mobo_id, $other, $brand );
		}
		if ( $other > absint( $order->get_id() ) && 'original' === $this->purchase_time_verdict( $order ) && $this->owns_purchase_independently( $order ) ) {
			return sprintf( 'داده‌ی خرید این سفارش (سفارش %3$s %1$d) با سفارش #%2$d یکی است؛ این سفارش به احتمال زیاد سفارش اصلی است و #%2$d کپی آن. این سفارش خودکار دوباره خریده نمی‌شود.', $mobo_id, $other, $brand ) . $tail;
		}
		return sprintf( 'داده‌ی خرید این سفارش (سفارش %3$s %1$d) با سفارش #%2$d یکی است و خودکار خریده نمی‌شود؛ معلوم نیست کدام‌یک سفارش اصلی است.', $mobo_id, $other, $brand ) . $tail;
	}

	/**
	 * A "copied" flag of an earlier build whose current proof is only
	 * "unproven": the flag becomes unproven, with a correcting note.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private function reclassify_stale_copied( $order ) {
		$this->with_order_flag_lock(
			$order,
			function ( $fresh ) use ( $order ) {
				if ( 'copied' !== (string) $fresh->get_meta( '_mobo_order_bought_unproven', true ) ) {
					return;
				}
				foreach ( array( $fresh, $order ) as $target ) {
					$target->update_meta_data( '_mobo_order_bought_unproven', 'unproven' );
				}
				$fresh->save_meta_data();
				$fresh->add_order_note( 'اصلاح یادداشت قبلی: ' . $this->shared_purchase_note( $fresh, 'unproven' ) );
				$this->append_order_log( $fresh, 'order_bought_copied_reclassified', array() );
			}
		);
	}

	/**
	 * Run a told-once check-and-write under a per-order lock on a fresh read
	 * (two concurrent hooks never both flag / clear). Busy lock: skipped.
	 *
	 * @param WC_Order $order Order.
	 * @param callable $fn    function( WC_Order $fresh ).
	 * @return void
	 */
	private function with_order_flag_lock( $order, $fn ) {
		$name  = 'order_bought_flag_' . absint( $order->get_id() );
		$token = class_exists( 'Mobo_Core_Lock' ) ? Mobo_Core_Lock::acquire( $name, 30 ) : 'none';
		if ( false === $token ) {
			return;
		}
		try {
			$fresh = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order->get_id() ) ) : null;
			$fn( $fresh instanceof WC_Order ? $fresh : $order );
		} finally {
			if ( class_exists( 'Mobo_Core_Lock' ) && 'none' !== $token ) {
				Mobo_Core_Lock::release( $name, $token );
			}
		}
	}

	/** Meta key prefixes of the purchase state (never copied to another order). */
	const COPY_STRIP_PREFIXES = array( '_mobo_order_', '_mobo_revenue_' );

	/** @return bool A meta key belongs to the purchase state. */
	public static function is_purchase_meta_key( $key ) {
		foreach ( self::COPY_STRIP_PREFIXES as $prefix ) {
			if ( 0 === strpos( (string) $key, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * wcs_renewal_order_meta / wcs_resubscribe_order_meta: rows to copy
	 * (array of array{meta_key, meta_value}) without the purchase state.
	 *
	 * @param mixed $meta Rows.
	 * @return mixed
	 */
	public function strip_copied_purchase_meta_rows( $meta ) {
		if ( ! is_array( $meta ) ) {
			return $meta;
		}
		return array_values( array_filter( $meta, static function ( $row ) {
			$key = is_array( $row ) ? (string) ( $row['meta_key'] ?? '' ) : ( is_object( $row ) && isset( $row->meta_key ) ? (string) $row->meta_key : '' );
			return ! self::is_purchase_meta_key( $key );
		} ) );
	}

	/**
	 * wc_subscriptions_renewal_order_data / ..._resubscribe_order_data: the data
	 * map (meta key => value) without the purchase state.
	 *
	 * @param mixed $data Data.
	 * @return mixed
	 */
	public function strip_copied_purchase_meta_data( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		foreach ( array_keys( $data ) as $key ) {
			if ( self::is_purchase_meta_key( $key ) ) {
				unset( $data[ $key ] );
			}
		}
		return $data;
	}

	/**
	 * A bought order (success recorded: submitted + Mobo order id) whose purchase
	 * status was later overwritten by a hold / scope evaluation (before the
	 * bought lock) shows as bought again. Review stays when a real post-purchase
	 * reason exists (changed after submission, divergence, line mismatch).
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $source Caller.
	 * @return bool Restored.
	 */
	private function restore_bought_status( $order, $source = '' ) {
		if ( ! $order instanceof WC_Order || 'yes' !== (string) $order->get_meta( '_mobo_order_submitted', true ) || absint( $order->get_meta( '_mobo_order_id', true ) ) <= 0 ) {
			return false;
		}
		if ( 'proven' !== $this->bought_proof( $order ) ) {
			return false; // Never restore a copied / unprovable purchase to "bought".
		}
		$status = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
		if ( 'success' === $status || ! self::is_later_overwrite_status( $status ) ) {
			return false;
		}
		$order->update_meta_data( '_mobo_order_submit_status', 'success' );
		$order->delete_meta_data( '_mobo_order_scope_status' );
		$order->delete_meta_data( '_mobo_order_owner_pending_since' );
		$real_reason = $this->real_review_reason( $order ) || ! empty( $order->get_meta( '_mobo_order_bought_unproven', true ) );
		if ( ! $real_reason ) {
			$order->delete_meta_data( '_mobo_order_requires_review' );
		}
		$order->save_meta_data();
		$brand = $this->order_brand( $order );
		$order->add_order_note( sprintf( 'وضعیت خرید این سفارش (خریداری‌شده در %3$s، Mobo Order ID: %1$d) پس از خرید به‌اشتباه به «%2$s» تغییر کرده بود و به «خریداری‌شده» برگردانده شد. خرید دوباره‌ای انجام نشد.', absint( $order->get_meta( '_mobo_order_id', true ) ), self::persian_submit_status_label( $status, $brand ), $brand ) );
		$this->append_order_log( $order, 'order_bought_status_restored', array( 'from' => $status, 'source' => sanitize_key( (string) $source ) ) );
		return true;
	}

	/** @return bool The order's submission log has an entry with this action (pre-meta review reasons). */
	private function order_log_has( $order, $action ) {
		$log = $order->get_meta( '_mobo_order_submission_log', true );
		foreach ( is_array( $log ) ? $log : array() as $entry ) {
			if ( is_array( $entry ) && (string) ( $entry['action'] ?? '' ) === (string) $action ) {
				return true;
			}
		}
		return false;
	}

	/** Pure: purchase statuses that only a later hold / scope evaluation writes. @return bool */
	public static function is_later_overwrite_status( $status ) {
		$status = sanitize_key( (string) $status );
		return 0 === strpos( $status, 'blocked_' ) || 0 === strpos( $status, 'held_' )
			|| in_array( $status, array( 'recovering', 'not_mobo', self::ADDRESS_HOLD_STATUS, self::SHIPPING_HOLD_STATUS, self::COMPLETED_REVIEW_STATUS ), true );
	}

	/**
	 * Classify a previous one-shot submission attempt without guessing that it succeeded.
	 *
	 * @param WC_Order $order Order.
	 * @return string none|running_recent|running_stale|uncertain
	 */
	private function get_order_submission_attempt_state( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return 'uncertain';
		}
		$status = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
		if ( 'uncertain' === $status ) {
			return 'uncertain';
		}
		if ( 'running' !== $status || 'yes' !== (string) $order->get_meta( '_mobo_order_submit_attempted', true ) ) {
			/* A partial/older recovery record is not evidence of a fresh attempt.
			 * Preserve confirmed success, but never lose remote-attempt evidence
			 * merely because the summary status/attempted flag is missing. */
			if ( $this->order_was_already_sent_to_mobo( $order ) ) {
				return 'none';
			}
			if ( 'running' === $status
				|| absint( $order->get_meta( '_mobo_order_pending_remote_id', true ) ) > 0
				|| absint( $order->get_meta( '_mobo_order_pending_shipping_id', true ) ) > 0 ) {
				return 'uncertain';
			}
			foreach ( array( '_mobo_order_pending_stage', '_mobo_order_pending_attempt_key', '_mobo_order_pending_token', '_mobo_order_pending_token_sha256' ) as $key ) {
				$checkpoint = $order->get_meta( $key, true );
				if ( is_string( $checkpoint ) ? '' !== trim( $checkpoint ) : ! empty( $checkpoint ) ) {
					return 'uncertain';
				}
			}
			return 'none';
		}
		$attempted_at = absint( $order->get_meta( '_mobo_order_submit_attempted_at', true ) );
		/* #100: an attempt of this release (attempt key) is checkpointed and capped
		 * (25 s per irreversible call), so 3 minutes is enough; the per-order lease
		 * still makes the quarantine wait for a live worker. 10.33.67 attempts keep 10 min. */
		$default_stale = '' !== trim( (string) $order->get_meta( '_mobo_order_submit_attempt_key', true ) ) ? self::STALE_ATTEMPT_SECONDS : 600;
		$stale_after  = max( 120, absint( apply_filters( 'mobo_core_order_submission_uncertain_after_seconds', $default_stale, $order->get_id() ) ) );
		return $attempted_at > 0 && ( time() - $attempted_at ) < $stale_after ? 'running_recent' : 'running_stale';
	}

	/**
	 * A request may have created/paid the remote order before local success was saved.
	 * Automatic retry is unsafe; require an explicit admin verification/retry.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $code    Diagnostic code.
	 * @param string   $message Safe operator-facing message.
	 * @param array    $context Optional log context.
	 * @return WP_Error|void
	 */
	private function mark_order_submission_uncertain( $order, $code = 'submission_state_uncertain', $message = '', $context = array() ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$code = sanitize_key( (string) $code );
		if ( '' === $code ) {
			$code = 'submission_state_uncertain';
		}
		$brand   = $this->order_brand( $order );
		$message = sanitize_text_field( (string) $message );
		if ( '' === $message ) {
			$message = 'نتیجه آخرین تلاش ارسال به ' . $brand . ' نامشخص است. قبل از ارسال مجدد، وجود سفارش در ' . $brand . ' بررسی شود.';
		}
		$context = is_array( $context ) ? $context : array();

		$detail  = $message;
		$message = $this->persian_submission_message( $code, $message, $order );
		$already = 'uncertain' === sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
		$this->persist_order_payment_guard(
			absint( $order->get_id() ),
			'uncertain',
			array(
				'code'        => $code,
				'attemptedAt' => absint( $order->get_meta( '_mobo_order_submit_attempted_at', true ) ),
			)
		);
		$order->update_meta_data( '_mobo_order_submit_status', 'uncertain' );
		$order->update_meta_data( '_mobo_order_last_error_code', $code );
		$order->update_meta_data( '_mobo_order_last_error', $message );
		$order->update_meta_data( '_mobo_order_uncertain_at', time() );
		$order->update_meta_data( '_mobo_order_last_error_detail', $detail );
		$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$order->save();
		if ( ! $already ) {
			$order->add_order_note( sprintf(
				'نتیجه آخرین تلاش ثبت سفارش در %3$s نامشخص است: %1$s برای جلوگیری از سفارش تکراری، تلاش خودکار متوقف شد. ابتدا سفارش را در پنل %3$s بررسی کنید، سپس در صورت نیاز در کادر «ثبت سفارش در %3$s» دکمه «%2$s» را بزنید.',
				$message,
				absint( $order->get_meta( '_mobo_order_pending_remote_id', true ) ) > 0 ? 'بررسی دوباره پرداخت در ' . $brand : 'تأیید عدم ثبت در ' . $brand . ' و ارسال مجدد',
				$brand
			) );
			$this->record_order_outcome( $order, 'uncertain', $code, $message );
			$this->append_order_log(
				$order,
				'order_submission_uncertain',
				array_merge(
					array(
						'attemptedAt' => absint( $order->get_meta( '_mobo_order_submit_attempted_at', true ) ),
						'code'        => $code,
					),
					$context
				)
			);
		}

		return new WP_Error( 'mobo_core_order_submission_uncertain', $message, array( 'reason' => $code ) );
	}


	/** Generate a durable logical identity for one remote purchase attempt. */
	private function generate_order_submission_attempt_key( $order_id ) {
		$order_id = absint( $order_id );
		$uuid = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'mobo-', true );
		return hash( 'sha256', $order_id . '|' . (string) $uuid . '|' . microtime( true ) );
	}

	/**
	 * Persist positive remote-order evidence before any later stage can fail.
	 * The opaque cart token is private Woo order metadata; logs only expose hashes.
	 */
	private function persist_order_remote_checkpoint( $order, $stage, $token = '', $remote_order_id = 0, $shipping_id = 0, $business_fingerprint = '' ) {
		if ( ! $order instanceof WC_Order ) { return false; }
		$stage = sanitize_key( (string) $stage );
		$token = $this->parse_mobo_cart_token( $token );
		$remote_order_id = absint( $remote_order_id );
		$shipping_id = absint( $shipping_id );
		$attempt_key = sanitize_text_field( (string) $order->get_meta( '_mobo_order_submit_attempt_key', true ) );
		if ( '' === $stage || '' === $attempt_key ) { return false; }

		$order->update_meta_data( '_mobo_order_pending_stage', $stage );
		$order->update_meta_data( '_mobo_order_pending_attempt_key', $attempt_key );
		$order->update_meta_data( '_mobo_order_pending_updated_at', time() );
		if ( '' !== $token ) {
			$order->update_meta_data( '_mobo_order_pending_token', $token );
			$order->update_meta_data( '_mobo_order_pending_token_sha256', hash( 'sha256', $token ) );
		}
		if ( $remote_order_id > 0 ) { $order->update_meta_data( '_mobo_order_pending_remote_id', $remote_order_id ); }
		if ( $shipping_id > 0 ) { $order->update_meta_data( '_mobo_order_pending_shipping_id', $shipping_id ); }
		if ( '' !== (string) $business_fingerprint ) { $order->update_meta_data( '_mobo_order_pending_business_fingerprint', sanitize_text_field( (string) $business_fingerprint ) ); }
		$saved_id = absint( $order->save() );
		if ( $saved_id <= 0 ) { return false; }
		$fresh = wc_get_order( $saved_id );
		if ( ! $fresh instanceof WC_Order ) { return false; }
		if ( $stage !== sanitize_key( (string) $fresh->get_meta( '_mobo_order_pending_stage', true ) ) ) { return false; }
		if ( ! hash_equals( $attempt_key, sanitize_text_field( (string) $fresh->get_meta( '_mobo_order_pending_attempt_key', true ) ) ) ) { return false; }
		if ( '' !== $token && ! hash_equals( hash( 'sha256', $token ), sanitize_text_field( (string) $fresh->get_meta( '_mobo_order_pending_token_sha256', true ) ) ) ) { return false; }
		if ( $remote_order_id > 0 && $remote_order_id !== absint( $fresh->get_meta( '_mobo_order_pending_remote_id', true ) ) ) { return false; }
		if ( $shipping_id > 0 && $shipping_id !== absint( $fresh->get_meta( '_mobo_order_pending_shipping_id', true ) ) ) { return false; }
		return true;
	}

	private function clear_order_remote_checkpoint( $order, $clear_attempt_key = false ) {
		if ( ! $order instanceof WC_Order ) { return false; }
		foreach ( array( '_mobo_order_pending_stage', '_mobo_order_pending_attempt_key', '_mobo_order_pending_updated_at', '_mobo_order_pending_token', '_mobo_order_pending_token_sha256', '_mobo_order_pending_remote_id', '_mobo_order_pending_shipping_id', '_mobo_order_pending_business_fingerprint' ) as $key ) {
			$order->delete_meta_data( $key );
		}
		if ( $clear_attempt_key ) { $order->delete_meta_data( '_mobo_order_submit_attempt_key' ); }
		$order_id = absint( $order->save() );
		if ( $order_id <= 0 ) { return false; }
		$fresh = wc_get_order( $order_id );
		if ( ! $fresh instanceof WC_Order ) { return false; }
		return '' === (string) $fresh->get_meta( '_mobo_order_pending_stage', true )
			&& '' === (string) $fresh->get_meta( '_mobo_order_pending_token', true )
			&& 0 === absint( $fresh->get_meta( '_mobo_order_pending_remote_id', true ) );
	}

	private function order_request_error_is_ambiguous( $error ) {
		if ( ! is_wp_error( $error ) ) { return false; }
		$data = $error->get_error_data();
		if ( is_array( $data ) && ! empty( $data['requestMayHaveReachedServer'] ) ) { return true; }
		if ( 'mobo_core_http_error' === (string) $error->get_error_code() ) {
			$status = is_array( $data ) && isset( $data['httpStatus'] ) ? absint( $data['httpStatus'] ) : 0;
			return 0 === $status || 408 === $status || 409 === $status || 425 === $status || 429 === $status || $status >= 500;
		}
		return 'mobo_core_mobo_transport_error' === (string) $error->get_error_code();
	}

	/** Positive-only reconciliation. Missing/negative evidence never proves safe replay. */
	private function reconcile_remote_order_details( $order, $token, $expected_order_id = 0 ) {
		$token = $this->parse_mobo_cart_token( $token );
		if ( ! $order instanceof WC_Order || '' === $token ) {
			return new WP_Error( 'mobo_core_order_reconciliation_missing_token', 'Remote order reconciliation has no durable cart token.' );
		}
		$response = $this->order_mobo_request( $order, 'GET', $this->get_provider_endpoint( 'cart_details', array( 'token' => $token ) ), null, 'order_reconcile_details' );
		if ( is_wp_error( $response ) ) { return $response; }
		$json = $this->decode_mobo_response_json( $response );
		if ( is_wp_error( $json ) ) { return $json; }
		$provider = $this->get_mobo_provider();
		if ( ! $provider instanceof Mobo_Core_Provider_Interface || ! method_exists( $provider, 'interpret_order_reconciliation_details' ) ) {
			return new WP_Error( 'mobo_core_order_reconciliation_unsupported', 'The active provider cannot interpret remote order reconciliation evidence.' );
		}
		$state = $provider->interpret_order_reconciliation_details( $json, absint( $expected_order_id ) );
		if ( ! is_array( $state ) || empty( $state['remoteOrderPresent'] ) || empty( $state['idMatches'] ) || absint( $state['remoteOrderId'] ?? 0 ) <= 0 ) {
			return new WP_Error( 'mobo_core_order_reconciliation_inconclusive', 'Remote order details did not positively prove the expected order.' );
		}
		$state['details'] = is_array( $json ) ? $json : array();
		return $state;
	}

	/**
	 * Re-queue a read-only reconciliation of an uncertain order: 2, 4, 8 ... 60
	 * minutes, at most 8 times. It never sends Checkout or Wallet.
	 *
	 * @param WC_Order $order Order.
	 * @param mixed    $result Last reconciliation result.
	 * @return void
	 */
	private function schedule_uncertain_reconciliation_retry( $order, $result ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$fresh = wc_get_order( absint( $order->get_id() ) );
		if ( ! $fresh instanceof WC_Order || 'uncertain' !== $this->get_order_submission_attempt_state( $fresh ) ) {
			return;
		}
		$attempts = absint( $fresh->get_meta( '_mobo_order_reconcile_attempts', true ) ) + 1;
		$fresh->update_meta_data( '_mobo_order_reconcile_attempts', $attempts );
		$fresh->save_meta_data();
		if ( $attempts > 8 ) {
			if ( 9 === $attempts ) {
				$fresh->update_meta_data( '_mobo_order_requires_review', 'yes' );
				$fresh->save_meta_data();
				$brand = $this->order_brand( $fresh );
				$fresh->add_order_note( 'تطبیق خودکار وضعیت این سفارش با ' . $brand . ' پس از چند تلاش نتیجه قطعی نداد. لطفاً سفارش را در ' . $brand . ' بررسی کنید.' );
			}
			return;
		}
		$delay = min( 3600, 60 * (int) pow( 2, $attempts ) );
		$this->queue_mobo_order_id_for_later( absint( $fresh->get_id() ), array( 'trigger' => 'uncertain_reconcile', 'attempt' => $attempts, 'lastResult' => is_wp_error( $result ) ? $result->get_error_code() : 'inconclusive' ), time() + $delay );
	}

	/**
	 * B2-6: read-only discovery of the remote order created by a Checkout whose
	 * answer was lost (token known, id unknown). Persists the id on success.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $token Cart token.
	 * @return int Remote order id (0 when not proven).
	 */
	private function discover_remote_order_id_from_token( $order, $token ) {
		$state = $this->reconcile_remote_order_details( $order, $token, 0 );
		if ( is_wp_error( $state ) || absint( $state['remoteOrderId'] ?? 0 ) <= 0 ) {
			return 0;
		}
		/* M2: with no expected id any details.id is accepted. On a shared Source
		 * account that may be another site's order: require its lines and
		 * quantities to equal this order's Mobo items before adopting it. */
		if ( ! $this->remote_details_match_order_items( $order, $state['details'] ?? array() ) ) {
			$this->append_order_log( $order, 'remote_order_discovery_rejected', array( 'moboOrderId' => absint( $state['remoteOrderId'] ), 'reason' => 'lines_unverified_or_different' ) );
			return 0;
		}
		$remote_id = absint( $state['remoteOrderId'] );
		$order->update_meta_data( '_mobo_order_pending_remote_id', $remote_id );
		$order->save();
		$order->add_order_note( 'سفارشی که پاسخ ایجاد آن در ' . $this->order_brand( $order ) . ' از دست رفته بود با شناسه سبد پیدا شد (Mobo Order ID: ' . $remote_id . '). سفارش تازه‌ای ساخته نمی‌شود.' );
		$this->append_order_log( $order, 'remote_order_discovered_from_token', array( 'moboOrderId' => $remote_id ) );
		return $remote_id;
	}

	/**
	 * M2: the remote order's lines (variant + quantity) equal this order's Mobo
	 * items. No readable lines = not proven.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $details Source order Details.
	 * @return bool
	 */
	private function remote_details_match_order_items( $order, $details ) {
		return 'match' === $this->remote_details_lines_verdict( $order, $details );
	}

	/**
	 * The remote order's lines compared with this order's Mobo items:
	 * 'match', 'mismatch' (readable lines that differ) or 'unverified' (no
	 * readable lines, or this order's items cannot be built).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $details Source order Details.
	 * @return string
	 */
	private function remote_details_lines_verdict( $order, $details ) {
		$details = is_array( $details ) ? $details : array();
		$errors  = array();
		$items   = $this->build_order_items_payload( $order, $errors );
		if ( empty( $items ) || ! empty( $errors ) ) {
			return 'unverified';
		}
		$aggregate_errors = array();
		$items = $this->aggregate_mobo_items_by_variant( $items, $aggregate_errors );
		if ( ! empty( $aggregate_errors ) ) {
			return 'unverified';
		}
		/* Live money-path finding: reconcile_remote_order_details() keeps the whole
		 * JSON, and Portal.ir puts the order under "details" ({success, details:
		 * {id, items, ...}}). Without that candidate no real discovery could ever
		 * be verified, so every lost Checkout answer stayed uncertain. */
		$candidates = array(
			isset( $details['details'] ) && is_array( $details['details'] ) ? $details['details'] : null,
			$details,
			isset( $details['data'] ) && is_array( $details['data'] ) ? $details['data'] : null,
		);
		foreach ( $candidates as $candidate ) {
			if ( ! is_array( $candidate ) ) {
				continue;
			}
			$check = $this->verify_payment_details_against_snapshot( $candidate, array(), $items, 0, array() );
			if ( ! empty( $check['linesChecked'] ) ) {
				return '' === $check['mismatch'] ? 'match' : 'mismatch';
			}
		}
		return 'unverified';
	}

	/**
	 * The pending remote order of this order is already known to hold other
	 * lines (B2-4 post_checkout_mismatch: on a shared Source account another
	 * site's cart was checked out under this order).
	 *
	 * @param WC_Order $order Order.
	 * @param int      $remote_id Remote order id.
	 * @return bool
	 */
	private function order_remote_lines_known_mismatch( $order, $remote_id ) {
		$remote_id = absint( $remote_id );
		if ( ! $order instanceof WC_Order || $remote_id <= 0 ) {
			return false;
		}
		if ( $remote_id === absint( $order->get_meta( '_mobo_order_remote_lines_mismatch', true ) ) ) {
			return true;
		}
		/* Orders that went uncertain before the marker existed. */
		return in_array( sanitize_key( (string) $order->get_meta( '_mobo_order_last_error_code', true ) ), array( 'post_checkout_mismatch', 'paid_remote_order_mismatch' ), true );
	}

	/**
	 * A paid remote order whose lines are not this order's lines: never adopted
	 * as this order's purchase. The order stays uncertain (no new Checkout), the
	 * administrator is told to cancel/refund it on the Source, and the problem
	 * registry gets order_paid_remote_mismatch.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $remote_id Remote order id.
	 * @param string   $verdict Lines verdict.
	 * @return WP_Error
	 */
	private function hold_paid_remote_order_mismatch( $order, $remote_id, $verdict ) {
		$remote_id = absint( $remote_id );
		$brand     = $this->order_brand( $order );
		$message   = sprintf( 'سفارش %2$s #%1$d پرداخت شده است اما اقلام آن با این سفارش یکسان نیست؛ این سفارش خریداری‌شده ثبت نشد.', $remote_id, $brand );
		$order->update_meta_data( '_mobo_order_remote_lines_mismatch', $remote_id );
		$order->update_meta_data( '_mobo_order_last_error_code', 'paid_remote_order_mismatch' );
		$order->update_meta_data( '_mobo_order_last_error', $message );
		$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
		$noted = $remote_id === absint( $order->get_meta( '_mobo_order_paid_mismatch_noted', true ) );
		$order->update_meta_data( '_mobo_order_paid_mismatch_noted', $remote_id );
		$order->save();
		if ( ! $noted ) {
			$order->add_order_note( $message . sprintf( ' سفارش %1$s را در پنل %1$s لغو یا استرداد کنید، سپس «سفارش را در %1$s لغو کردم» را بزنید تا خرید درست انجام شود.', $brand ) );
			$this->append_order_log( $order, 'order_reconcile_rejected_lines', array( 'moboOrderId' => $remote_id, 'verdict' => sanitize_key( (string) $verdict ) ) );
		}
		$this->report_order_problem(
			$order,
			'order_paid_remote_mismatch',
			'error',
			'سفارش ' . $brand . ' پرداخت شد اما اقلام آن با سفارش فروشگاه یکسان نیست',
			'A paid Source order holds other lines than this order; it was not recorded as this order\'s purchase.',
			array( 'moboOrderId' => $remote_id, 'verdict' => sanitize_key( (string) $verdict ) )
		);
		return new WP_Error( 'mobo_core_order_reconciliation_lines_mismatch', 'The remote order is paid but its lines are not this order\'s lines; it was not adopted.', array( 'remoteOrderId' => $remote_id ) );
	}

	/**
	 * Heal an uncertain local state only when Provider details positively prove that
	 * the exact known remote order is paid. It never treats paid=false/missing as
	 * proof that another Wallet POST is safe.
	 */
	private function reconcile_uncertain_paid_order( $order ) {
		if ( ! $order instanceof WC_Order ) { return new WP_Error( 'mobo_core_invalid_order', 'Invalid WooCommerce order.' ); }
		$token = $this->parse_mobo_cart_token( $order->get_meta( '_mobo_order_pending_token', true ) );
		$remote_id = absint( $order->get_meta( '_mobo_order_pending_remote_id', true ) );
		$shipping_id = absint( $order->get_meta( '_mobo_order_pending_shipping_id', true ) );
		if ( '' !== $token && $remote_id <= 0 ) {
			/* B2-6: a Checkout timeout leaves only the cart token. Discover the
			 * remote order id from cart_details?token (read-only) and persist it. */
			$remote_id = $this->discover_remote_order_id_from_token( $order, $token );
		}
		if ( '' === $token || $remote_id <= 0 ) {
			return new WP_Error( 'mobo_core_order_reconciliation_missing_identity', 'No durable remote order identity is available for automatic reconciliation.' );
		}
		$state = $this->reconcile_remote_order_details( $order, $token, $remote_id );
		if ( is_wp_error( $state ) ) { return $state; }
		if ( empty( $state['paidKnown'] ) || empty( $state['paid'] ) ) {
			return new WP_Error( 'mobo_core_order_reconciliation_payment_inconclusive', 'The remote order exists, but paid=true was not positively proven. Automatic replay remains blocked.', array( 'remoteOrderId' => $remote_id ) );
		}
		/* Live money-path finding (release 10.34.78, two sites on one Source account):
		 * B2-4 leaves an order uncertain when the remote order holds the OTHER site's
		 * cart. The order box then said "pay it in the Source panel and re-check", and
		 * paid=true alone adopted it: the order was recorded as bought with someone
		 * else's items. paid=true counts only for this order's lines; a remote order
		 * already known to differ needs readable, equal lines. */
		$verdict = $this->remote_details_lines_verdict( $order, $state['details'] ?? array() );
		if ( 'mismatch' === $verdict || ( 'match' !== $verdict && $this->order_remote_lines_known_mismatch( $order, $remote_id ) ) ) {
			return $this->hold_paid_remote_order_mismatch( $order, $remote_id, $verdict );
		}
		$payment_json = array( 'success' => true, 'paid' => true, 'id' => $remote_id, 'reconciled' => true );
		if ( ! $this->mark_mobo_order_submission_success( $order, $remote_id, $token, $shipping_id, $payment_json ) ) {
			return new WP_Error( 'mobo_core_order_reconciliation_local_commit_failed', 'Remote paid order was proven but local success could not be committed durably.' );
		}
		$this->clear_order_payment_guard( absint( $order->get_id() ) );
		$fresh = wc_get_order( absint( $order->get_id() ) );
		if ( $fresh instanceof WC_Order ) {
			$fresh->update_meta_data( '_mobo_order_reconciled_at', time() );
			$fresh->update_meta_data( '_mobo_order_reconciled', 'yes' );
			$fresh->save();
			$this->append_order_log( $fresh, 'order_submission_reconciled_paid', array( 'moboOrderId' => $remote_id ) );
		}
		return true;
	}

	/** Run positive-only reconciliation while owning the shared Provider session. */
	private function reconcile_uncertain_paid_order_with_cart_lock( $order ) {
		if ( ! $order instanceof WC_Order || ! class_exists( 'Mobo_Core_Lock' ) ) { return new WP_Error( 'mobo_core_invalid_order', 'Invalid WooCommerce order or lock service unavailable.' ); }
		$order_id = absint( $order->get_id() );
		$order_lock_name = 'order_submission_' . $order_id;
		$order_lock_ttl = max( 120, absint( apply_filters( 'mobo_core_order_reconciliation_lock_ttl', 300, $order_id ) ) );
		$order_lock_token = Mobo_Core_Lock::acquire( $order_lock_name, $order_lock_ttl );
		if ( false === $order_lock_token ) { return new WP_Error( 'mobo_core_order_submission_busy', 'Another request owns this order submission/reconciliation.' ); }
		$this->active_order_submission_lock_name = $order_lock_name;
		$this->active_order_submission_lock_token = sanitize_text_field( (string) $order_lock_token );
		$this->active_order_submission_lock_ttl = $order_lock_ttl;
		$lock = $this->acquire_mobo_cart_lock( 'order_reconcile_' . $order_id );
		if ( is_wp_error( $lock ) ) {
			Mobo_Core_Lock::release( $order_lock_name, $order_lock_token );
			$this->active_order_submission_lock_name = '';
			$this->active_order_submission_lock_token = '';
			return $lock;
		}
		$result = null;
		try {
			$fresh = wc_get_order( $order_id );
			if ( ! $fresh instanceof WC_Order || $this->order_was_already_sent_to_mobo( $fresh ) ) {
				/* Already-sent is a terminal no-op, not a newly reconciled transition.
				 * Returning a distinct value prevents post-success listeners from being
				 * fired a second time by a stale queue/admin reconciliation request. */
				$result = $fresh instanceof WC_Order ? 'already_sent' : new WP_Error( 'mobo_core_invalid_order', 'Order disappeared before reconciliation.' );
			} else {
				$auth = $this->ensure_mobo_authenticated( true );
				$result = is_wp_error( $auth ) ? $auth : $this->reconcile_uncertain_paid_order( $fresh );
			}
		} finally {
			$this->release_mobo_cart_lock( $lock );
			Mobo_Core_Lock::release( $order_lock_name, $order_lock_token );
			$this->active_order_submission_lock_name = '';
			$this->active_order_submission_lock_token = '';
		}
		if ( true === $result ) {
			$fresh = wc_get_order( $order_id );
			if ( $fresh instanceof WC_Order ) {
				$fingerprint = sanitize_text_field( (string) $fresh->get_meta( '_mobo_order_purchase_business_fingerprint', true ) );
				if ( '' !== $fingerprint ) {
					$this->mark_post_payment_order_divergence( $order_id, array( 'fingerprint' => $fingerprint ) );
					$fresh = wc_get_order( $order_id );
				}
				$mobo_order_id = $fresh instanceof WC_Order ? absint( $fresh->get_meta( '_mobo_order_id', true ) ) : 0;
				if ( $mobo_order_id > 0 ) {
					$reconcile_payment = array( 'success' => true, 'paid' => true, 'id' => $mobo_order_id, 'reconciled' => true );
					/* Secondary post-success listeners can themselves have side effects.
					 * Fence the reconciled dispatch durably before invoking them so a stale
					 * queue/admin request cannot replay those listeners after local success.
					 * Listener failure is review-only, matching the normal purchase path. */
					if ( 'yes' !== sanitize_key( (string) $fresh->get_meta( '_mobo_order_reconcile_post_success_dispatched', true ) ) ) {
						$fresh->update_meta_data( '_mobo_order_reconcile_post_success_dispatched', 'yes' );
						$fresh->update_meta_data( '_mobo_order_reconcile_post_success_dispatched_at', time() );
						$fresh->save();
						try {
							do_action( 'mobo_core_mobo_order_submission_success', $order_id, $mobo_order_id, $reconcile_payment );
						} catch ( Throwable $post_success_error ) {
							$fresh = wc_get_order( $order_id );
							if ( $fresh instanceof WC_Order ) {
								$fresh->update_meta_data( '_mobo_order_post_success_hook_failed', 'yes' );
								$fresh->update_meta_data( '_mobo_order_requires_review', 'yes' );
								$fresh->save();
							}
						}
					}
				}
			}
		}
		return $result;
	}


	/**
	 * Private filesystem directory for payment uncertainty fences.
	 *
	 * These small JSON files are intentionally independent of the WordPress database.
	 * Their sole purpose is preventing an automatic second Wallet Payment when MySQL
	 * fails exactly after the irreversible remote request may have reached Mobo.
	 *
	 * @return string
	 */
	/**
	 * G13: proof that an attempt of THIS release never sent Checkout. The durable
	 * checkout_prepared checkpoint is written (and verified) before the Checkout
	 * POST, the payment fence before Wallet. 10.33.67 attempts carry no attempt key
	 * (that release had no checkpoint) and never qualify.
	 *
	 * @param WC_Order $order Order.
	 * @param bool     $allow_uncertain_fence Accept the fence written by mark_order_submission_uncertain().
	 * @return bool
	 */
	private function attempt_never_reached_checkout( $order, $allow_uncertain_fence = false ) {
		if ( ! $order instanceof WC_Order || $this->order_was_already_sent_to_mobo( $order ) ) {
			return false;
		}
		if ( '' === trim( (string) $order->get_meta( '_mobo_order_submit_attempt_key', true ) ) ) {
			return false;
		}
		foreach ( array( '_mobo_order_pending_stage', '_mobo_order_pending_attempt_key', '_mobo_order_pending_token', '_mobo_order_pending_token_sha256' ) as $key ) {
			$value = $order->get_meta( $key, true );
			if ( is_string( $value ) ? '' !== trim( $value ) : ! empty( $value ) ) {
				return false;
			}
		}
		if ( absint( $order->get_meta( '_mobo_order_pending_remote_id', true ) ) > 0 || absint( $order->get_meta( '_mobo_order_pending_shipping_id', true ) ) > 0 ) {
			return false;
		}
		$order_id = absint( $order->get_id() );
		if ( $this->ledger_mobo_order_id( $order_id, $order ) > 0 ) {
			return false;
		}
		$fence = $this->read_order_payment_guard( $order_id );
		if ( null === $fence ) {
			return true;
		}
		return $allow_uncertain_fence
			&& 'uncertain' === sanitize_key( (string) ( $fence['state'] ?? '' ) )
			&& 'submission_state_uncertain' === sanitize_key( (string) ( $fence['context']['code'] ?? '' ) );
	}

	/**
	 * G13: an order already marked "uncertain" by a stale-attempt quarantine
	 * (code submission_state_uncertain) that provably never reached Checkout is
	 * deferred automatically instead of waiting for an administrator.
	 *
	 * @param int $order_id Order.
	 * @return string deferred|busy|skip
	 */
	private function requeue_interrupted_uncertain_attempt( $order_id ) {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 || ! class_exists( 'Mobo_Core_Lock' ) || ! function_exists( 'wc_get_order' ) ) {
			return 'skip';
		}
		$lock_name = 'order_submission_' . $order_id;
		$token     = Mobo_Core_Lock::acquire( $lock_name, 60 );
		if ( false === $token ) {
			return 'busy';
		}
		try {
			$fresh = wc_get_order( $order_id );
			if ( ! $fresh instanceof WC_Order
				|| 'uncertain' !== sanitize_key( (string) $fresh->get_meta( '_mobo_order_submit_status', true ) )
				|| 'submission_state_uncertain' !== sanitize_key( (string) $fresh->get_meta( '_mobo_order_last_error_code', true ) )
				|| ! $this->attempt_never_reached_checkout( $fresh, true ) ) {
				return 'skip';
			}
			if ( ! $this->clear_order_payment_guard( $order_id ) ) {
				return 'skip';
			}
			$fresh->delete_meta_data( '_mobo_order_requires_review' );
			$fresh->delete_meta_data( '_mobo_order_uncertain_at' );
			$fresh->save();
			$this->resolve_order_problems( $fresh );
			$this->append_order_log( $fresh, 'uncertain_attempt_requeued_no_checkpoint', array() );
			$this->defer_mobo_order_submission( $fresh, 'attempt_interrupted_before_checkout', sprintf( 'تلاش قبلی پیش از ارسال درخواست ثبت سفارش به %1$s متوقف شد؛ سفارشی در %1$s ساخته نشده است و ارسال خودکار دوباره انجام می‌شود.', $this->order_brand( $fresh ) ), array( 'remoteSideEffectsStarted' => false ) );
			return 'deferred';
		} finally {
			Mobo_Core_Lock::release( $lock_name, $token );
		}
	}

	/**
	 * #100: seconds left before a readable wall-clock request limit
	 * (request_terminate_timeout), null when none is readable.
	 *
	 * @return float|null
	 */
	private static function wall_clock_remaining() {
		$limit = class_exists( 'Mobo_Core_Environment' ) ? absint( Mobo_Core_Environment::ini( 'request_terminate_timeout', '0' ) ) : 0;
		if ( $limit <= 0 ) {
			return null;
		}
		$now   = microtime( true );
		$raw   = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? $_SERVER['REQUEST_TIME_FLOAT'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- numeric server timestamp, validated below.
		$start = class_exists( 'Mobo_Core_Request_Deadline' ) ? Mobo_Core_Request_Deadline::resolve_request_start( $raw, $now ) : null;
		return ( null === $start ? $now : (float) $start ) + $limit - $now;
	}

	/** G13: request a PHP time limit at purchase start and remember the deadline. */
	private function start_purchase_budget() {
		$now = microtime( true );
		self::$purchase_started_at = 0.0;
		if ( class_exists( 'Mobo_Core_Environment' ) && Mobo_Core_Environment::try_set_time_limit( self::PURCHASE_TIME_LIMIT_SECONDS ) ) {
			$this->purchase_deadline = $now + self::PURCHASE_TIME_LIMIT_SECONDS;
			return;
		}
		$limit = class_exists( 'Mobo_Core_Environment' ) ? absint( Mobo_Core_Environment::ini( 'max_execution_time', '0' ) ) : 0;
		if ( $limit <= 0 ) {
			$this->purchase_deadline = 0.0; // No PHP limit.
			return;
		}
		/* Round 4 item 4: counted from the purchase start only when the order stage
		 * ran FIRST in this runner request (nothing heavy before it). After a
		 * webhook pass the CPU it used counts against max_execution_time, so the
		 * request start stays the conservative reference. */
		if ( self::$order_stage_first ) {
			$this->purchase_deadline = $now + $limit;
			self::$purchase_started_at = $now;
			/* Round 6 item 3: only the FIRST purchase of the request starts fresh;
			 * the next one must count the time the first used. */
			self::$order_stage_first = false;
			return;
		}
		$raw   = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? $_SERVER['REQUEST_TIME_FLOAT'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- numeric server timestamp, validated below.
		$start = class_exists( 'Mobo_Core_Request_Deadline' ) ? Mobo_Core_Request_Deadline::resolve_request_start( $raw, $now ) : null;
		$this->purchase_deadline = ( null === $start ? $now : (float) $start ) + $limit;
	}

	/** @var bool Round 4 item 4: the runner ran the order stage before any other stage. */
	private static $order_stage_first = false;

	/**
	 * Round 4 item 4: the cron runner tells whether the order stage runs first.
	 *
	 * @param bool $first First stage of the request.
	 * @return void
	 */
	public static function set_order_stage_first( $first ) {
		self::$order_stage_first = (bool) $first;
	}

	/** @var float Round 3 item 5: start of the current purchase when set_time_limit() was refused (0 = n/a). */
	private static $purchase_started_at = 0.0;

	/** @return float Seconds left for this purchase (PHP_INT_MAX when unlimited). */
	private function purchase_seconds_remaining() {
		$php  = $this->purchase_deadline > 0 ? $this->purchase_deadline - microtime( true ) : (float) PHP_INT_MAX;
		$wall = self::wall_clock_remaining();
		return null === $wall ? $php : min( $php, $wall );
	}

	/**
	 * Mapping audit 1: pure decision whether a chosen variation still is the
	 * variant the customer chose. Keys without the "attribute_" prefix.
	 *
	 * @param array $variation_attrs Current attributes of the variation (key => value, '' = Any).
	 * @param array $parent_keys     Variation attributes the parent defines.
	 * @param array $chosen          Customer's choice (key => value); missing keys are not compared.
	 * @return string '' when it matches, else any_attribute:<key> | mismatch:<key>.
	 */
	public static function variation_attribute_mismatch( $variation_attrs, $parent_keys, $chosen ) {
		$norm = static function ( $list ) {
			$out = array();
			foreach ( is_array( $list ) ? $list : array() as $k => $v ) {
				$key = sanitize_title( preg_replace( '/^attribute_/', '', (string) $k ) );
				if ( '' !== $key ) {
					$out[ $key ] = is_scalar( $v ) ? trim( (string) $v ) : '';
				}
			}
			return $out;
		};
		$attrs  = $norm( $variation_attrs );
		$chosen = $norm( $chosen );
		foreach ( is_array( $parent_keys ) ? $parent_keys : array() as $parent_key ) {
			$key = sanitize_title( preg_replace( '/^attribute_/', '', (string) $parent_key ) );
			if ( '' !== $key && '' === ( $attrs[ $key ] ?? '' ) ) {
				return 'any_attribute:' . $key; // "Any" or missing key: not one defined Source variant.
			}
		}
		foreach ( $attrs as $key => $value ) {
			if ( '' !== $value && isset( $chosen[ $key ] ) && '' !== $chosen[ $key ] && sanitize_title( $chosen[ $key ] ) !== sanitize_title( $value ) ) {
				return 'mismatch:' . $key;
			}
		}
		return '';
	}

	/**
	 * Current attributes of a variation and the parent's variation attribute
	 * keys. Null when it cannot be read (callers fail open).
	 *
	 * @param int $variation_id Variation.
	 * @param int $parent_id Parent.
	 * @return array{attrs:array,parentKeys:array}|null
	 */
	private function variation_attribute_context( $variation_id, $parent_id ) {
		if ( $variation_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$variation = wc_get_product( absint( $variation_id ) );
		if ( ! is_object( $variation ) || ! method_exists( $variation, 'get_attributes' ) ) {
			return null;
		}
		$attrs = $variation->get_attributes();
		if ( ! is_array( $attrs ) ) {
			return null;
		}
		$parent_id = $parent_id > 0 ? $parent_id : ( method_exists( $variation, 'get_parent_id' ) ? absint( $variation->get_parent_id() ) : 0 );
		$parent    = $parent_id > 0 ? wc_get_product( $parent_id ) : null;
		$keys      = array();
		if ( is_object( $parent ) && method_exists( $parent, 'get_attributes' ) ) {
			foreach ( (array) $parent->get_attributes() as $name => $attribute ) {
				$is_variation = is_object( $attribute ) && method_exists( $attribute, 'get_variation' ) ? (bool) $attribute->get_variation() : false;
				if ( $is_variation ) {
					$keys[] = is_object( $attribute ) && method_exists( $attribute, 'get_name' ) ? (string) $attribute->get_name() : (string) $name;
				}
			}
		}
		return array( 'attrs' => $attrs, 'parentKeys' => $keys );
	}

	/**
	 * Mismatch reason of one order line ('' = fine or unknown).
	 *
	 * @param WC_Order_Item_Product $item Line.
	 * @return string
	 */
	private function order_line_variant_mismatch( $item ) {
		try {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_variation_id' ) ) {
				return '';
			}
			$context = $this->variation_attribute_context( absint( $item->get_variation_id() ), method_exists( $item, 'get_product_id' ) ? absint( $item->get_product_id() ) : 0 );
			if ( null === $context ) {
				return '';
			}
			$chosen = array();
			foreach ( array_merge( array_keys( $context['attrs'] ), $context['parentKeys'] ) as $key ) {
				$meta_key = sanitize_title( preg_replace( '/^attribute_/', '', (string) $key ) );
				$value    = method_exists( $item, 'get_meta' ) ? $item->get_meta( $meta_key, true ) : '';
				if ( '' !== (string) $value ) {
					$chosen[ $meta_key ] = (string) $value;
				}
			}
			return self::variation_attribute_mismatch( $context['attrs'], $context['parentKeys'], $chosen );
		} catch ( Throwable $e ) {
			return '';
		}
	}

	/** Mapping audit 2: one site-level problem while the central resolver gives no usable answer. */
	private function record_location_resolver_problem( $error ) {
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) || ! is_wp_error( $error ) ) {
			return;
		}
		$data = $error->get_error_data();
		Mobo_Core_Problem_Report::record(
			'location_resolver_unavailable',
			array(
				'severity'    => 'error',
				'scope'       => 'site',
				'object_type' => 'site',
				'object_id'   => 'location_resolver',
				'title'       => 'سرویس مرکزی تطبیق آدرس پاسخ قابل استفاده نمی‌دهد؛ سفارش‌های پرداخت‌شده منتظر می‌مانند',
				'detail'      => sanitize_text_field( (string) $error->get_error_code() . ': ' . $error->get_error_message() ),
				'data'        => array( 'code' => sanitize_key( (string) $error->get_error_code() ), 'httpStatus' => is_array( $data ) ? absint( $data['httpStatus'] ?? ( $data['status'] ?? 0 ) ) : 0, 'failureClass' => is_array( $data ) ? sanitize_key( (string) ( $data['failureClass'] ?? '' ) ) : '' ),
			)
		);
	}

	/** Customer-facing refusal for a changed variation. */
	private function variant_changed_error( $name ) {
		return new WP_Error( 'mobo_core_checkout_variant_changed', sprintf( 'گزینه انتخاب‌شده برای «%s» دیگر با این کالا یکسان نیست. لطفاً آن را از سبد حذف کنید و دوباره از صفحه محصول انتخاب کنید.', sanitize_text_field( (string) $name ) ) );
	}

	/** Classic checkout: every Mobo cart line must still be the chosen variant. @return true|WP_Error */
	private function auto_order_cart_variant_error() {
		try {
			if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
				return true;
			}
			foreach ( (array) WC()->cart->get_cart() as $cart_item ) {
				$variation_id = absint( $cart_item['variation_id'] ?? 0 );
				$parent_id    = absint( $cart_item['product_id'] ?? 0 );
				if ( $variation_id <= 0 || $this->resolve_woo_item_connection_id( $parent_id, $variation_id ) <= 0 ) {
					continue;
				}
				$context = $this->variation_attribute_context( $variation_id, $parent_id );
				if ( null === $context ) {
					continue;
				}
				$chosen = isset( $cart_item['variation'] ) && is_array( $cart_item['variation'] ) ? $cart_item['variation'] : array();
				if ( '' !== self::variation_attribute_mismatch( $context['attrs'], $context['parentKeys'], $chosen ) ) {
					$product = $cart_item['data'] ?? null;
					return $this->variant_changed_error( is_object( $product ) && method_exists( $product, 'get_name' ) ? $product->get_name() : '' );
				}
			}
		} catch ( Throwable $e ) {
			return true;
		}
		return true;
	}

	/** Checkout Block / Store API: same check on the draft order lines. @return true|WP_Error */
	private function auto_order_order_variant_error( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return true;
		}
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $this->is_mobo_order_line( $item ) ) {
				continue;
			}
			if ( '' !== $this->order_line_variant_mismatch( $item ) ) {
				return $this->variant_changed_error( method_exists( $item, 'get_name' ) ? $item->get_name() : '' );
			}
		}
		return true;
	}

	/** @return bool Whether an order line is a Mobo line (captured identity or Custom Storage owner). */
	private function is_mobo_order_line( $item ) {
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
			return false;
		}
		if ( 'yes' === (string) $item->get_meta( self::ITEM_META_IS_MOBO, true ) ) {
			return true;
		}
		$variation = method_exists( $item, 'get_variation_id' ) ? absint( $item->get_variation_id() ) : 0;
		$parent    = method_exists( $item, 'get_product_id' ) ? absint( $item->get_product_id() ) : 0;
		return $variation > 0 && $this->resolve_woo_item_connection_id( $parent, $variation ) > 0;
	}

	/** G11: whether the last cart comparison failed only on rows another site can cause. */
	private function last_compare_is_shared_cart_race() {
		$kinds = array_unique( $this->last_compare_kinds );
		return ! empty( $kinds ) && array() === array_diff( $kinds, array( 'extra', 'missing', 'quantity_extra' ) );
	}

	/**
	 * Quarantine a stale running order only after acquiring the SAME per-order
	 * lease used by the purchasing worker. A second cron pass must never overwrite
	 * a live Wallet success using an old WC_Order object. Unknown lock/DB state
	 * leaves the queue intact; cleanup is allowed only after durable re-read.
	 *
	 * @return string uncertain|already_sent|busy|changed|persist_failed
	 */
	private function quarantine_stale_queued_order_attempt( $order_id ) {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 || ! class_exists( 'Mobo_Core_Lock' ) || ! function_exists( 'wc_get_order' ) ) {
			return 'busy';
		}
		$lock_name = 'order_submission_' . $order_id;
		$token = Mobo_Core_Lock::acquire( $lock_name, 60 );
		if ( false === $token ) { return 'busy'; }
		try {
			$fresh = wc_get_order( $order_id );
			if ( ! $fresh instanceof WC_Order ) { return 'changed'; }
			if ( $this->order_was_already_sent_to_mobo( $fresh ) ) { return 'already_sent'; }
			$status = $this->get_order_submission_attempt_state( $fresh );
			if ( 'uncertain' === $status ) { return 'uncertain'; }
			if ( 'running_stale' !== $status ) { return 'changed'; }
			if ( $this->attempt_never_reached_checkout( $fresh ) ) {
				/* G13: killed before Checkout (no checkpoint, no payment fence): no
				 * remote order can exist. Retry automatically instead of "uncertain". */
				$this->append_order_log( $fresh, 'stale_attempt_requeued_no_checkpoint', array() );
				$this->defer_mobo_order_submission( $fresh, 'attempt_interrupted_before_checkout', sprintf( 'تلاش قبلی پیش از ارسال درخواست ثبت سفارش به %1$s متوقف شد؛ سفارشی در %1$s ساخته نشده است و ارسال خودکار دوباره انجام می‌شود.', $this->order_brand( $fresh ) ), array( 'remoteSideEffectsStarted' => false ) );
				return 'deferred';
			}
			$this->mark_order_submission_uncertain( $fresh );
			$verified = wc_get_order( $order_id );
			if ( ! $verified instanceof WC_Order ) { return 'persist_failed'; }
			if ( $this->order_was_already_sent_to_mobo( $verified ) ) { return 'already_sent'; }
			return 'uncertain' === sanitize_key( (string) $verified->get_meta( '_mobo_order_submit_status', true ) )
				? 'uncertain' : 'persist_failed';
		} finally {
			Mobo_Core_Lock::release( $lock_name, $token );
		}
	}

	/** @return string Ledger path ('' when the private directory is unavailable). */
	private function submission_ledger_path() {
		$dir = $this->order_payment_guard_dir();
		return '' === $dir ? '' : trailingslashit( $dir ) . self::LEDGER_FILE;
	}

	/** @return array{seq:int,orders:array<string,int>} Ledger read from the file. */
	private function read_submission_ledger() {
		$path = $this->submission_ledger_path();
		$data = '' !== $path && is_file( $path ) ? json_decode( (string) @file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- DB-independent ledger.
		$data = is_array( $data ) ? $data : array();
		return array(
			'seq'     => absint( $data['seq'] ?? 0 ),
			'orders'  => isset( $data['orders'] ) && is_array( $data['orders'] ) ? array_map( 'absint', $data['orders'] ) : array(),
			'created' => isset( $data['created'] ) && is_array( $data['created'] ) ? array_map( 'absint', $data['created'] ) : array(),
		);
	}

	/**
	 * Mobo order id recorded for a Woo order in the ledger (0 = not recorded).
	 * L3: an entry also keys the order's creation time; after a real restore a
	 * REUSED order id (different creation time) is not "already bought".
	 *
	 * @param int           $order_id Order id.
	 * @param WC_Order|null $order Order (for the creation-time key).
	 * @return int
	 */
	private function ledger_mobo_order_id( $order_id, $order = null ) {
		$ledger = $this->read_submission_ledger();
		$key    = (string) absint( $order_id );
		$mobo   = absint( $ledger['orders'][ $key ] ?? 0 );
		if ( $mobo > 0 && $order instanceof WC_Order && isset( $ledger['created'][ $key ] ) ) {
			$created = self::order_created_timestamp( $order );
			if ( $created > 0 && absint( $ledger['created'][ $key ] ) > 0 && $created !== absint( $ledger['created'][ $key ] ) ) {
				return 0;
			}
		}
		return $mobo;
	}

	/** @return int Creation time of an order (0 = unknown). */
	private static function order_created_timestamp( $order ) {
		if ( $order instanceof WC_Order && method_exists( $order, 'get_date_created' ) ) {
			$date = $order->get_date_created();
			if ( is_object( $date ) && method_exists( $date, 'getTimestamp' ) ) {
				return absint( $date->getTimestamp() );
			}
		}
		return 0;
	}

	/**
	 * Append one successful purchase to the ledger (file first, then the DB
	 * sequence). Best effort: a failure never undoes a completed purchase.
	 *
	 * @param int $order_id Woo order.
	 * @param int $mobo_order_id Source order.
	 * @return void
	 */
	private function record_submission_in_ledger( $order_id, $mobo_order_id, $order = null ) {
		$path = $this->submission_ledger_path();
		if ( '' === $path ) {
			return;
		}
		/* L3: serialize writers (two concurrent successes no longer overwrite each
		 * other's entry); best effort - a busy lock never blocks a completed purchase. */
		$lock_token = false;
		if ( class_exists( 'Mobo_Core_Lock' ) ) {
			for ( $i = 0; $i < 10 && false === $lock_token; $i++ ) {
				$lock_token = Mobo_Core_Lock::acquire( 'submission_ledger', 30 );
				if ( false === $lock_token && class_exists( 'Mobo_Core_Environment' ) ) {
					Mobo_Core_Environment::sleep_us( 100000 );
				}
			}
		}
		try {
			$ledger = $this->read_submission_ledger();
			$seq    = max( $ledger['seq'], absint( get_option( self::LEDGER_SEQ_OPTION, 0 ) ) ) + 1;
			$key    = (string) absint( $order_id );
			$ledger['orders'][ $key ]  = absint( $mobo_order_id );
			$ledger['created'][ $key ] = self::order_created_timestamp( $order );
			if ( count( $ledger['orders'] ) > self::LEDGER_MAX_ORDERS ) {
				$ledger['orders']  = array_slice( $ledger['orders'], -self::LEDGER_MAX_ORDERS, null, true );
				$ledger['created'] = array_intersect_key( $ledger['created'], $ledger['orders'] );
			}
			/* L3: the database sequence moves FIRST. A reader between the two writes
			 * sees db >= file (never a false restore hold); a failed file write only
			 * leaves the database ahead, which is not a restore signal. */
			update_option( self::LEDGER_SEQ_OPTION, $seq, false );
			$json = wp_json_encode( array( 'seq' => $seq, 'at' => time(), 'orders' => $ledger['orders'], 'created' => $ledger['created'] ) );
			$tmp  = $path . '.tmp-' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
			if ( ! ( is_string( $json ) && false !== @file_put_contents( $tmp, $json, LOCK_EX ) && @rename( $tmp, $path ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions -- DB-independent ledger.
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- temp cleanup.
			}
		} finally {
			if ( false !== $lock_token ) {
				Mobo_Core_Lock::release( 'submission_ledger', $lock_token );
			}
		}
	}

	/**
	 * Restore detector: the file ledger is ahead of the database sequence, so
	 * the database is older than the last purchase (restored from a backup).
	 * Records a hold the administrator must release.
	 *
	 * @return bool
	 */
	private function restore_hold_active() {
		if ( false !== get_option( self::RESTORE_HOLD_OPTION, false ) ) {
			return true;
		}
		$ledger = $this->read_submission_ledger();
		$db_seq = absint( get_option( self::LEDGER_SEQ_OPTION, 0 ) );
		if ( $ledger['seq'] > 0 && $ledger['seq'] > $db_seq ) {
			update_option( self::RESTORE_HOLD_OPTION, array( 'fileSeq' => $ledger['seq'], 'dbSeq' => $db_seq, 'at' => time() ), false );
			if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
				Mobo_Core_Problem_Report::record(
					'order_restore_hold',
					array(
						'severity'    => 'error',
						'scope'       => 'queue',
						'object_type' => 'site',
						'title'       => 'خرید خودکار از ' . self::site_brand() . ' متوقف شد: پایگاه داده احتمالاً از نسخه پشتیبان بازگردانی شده است',
						'detail'      => 'Purchase ledger file is ahead of the database; automatic Source purchases paused until an administrator releases the hold.',
						'data'        => array( 'fileSeq' => absint( $ledger['seq'] ), 'dbSeq' => $db_seq ),
					)
				);
			}
			if ( class_exists( 'Mobo_Core_Logger' ) ) {
				Mobo_Core_Logger::warning( 'Purchase ledger is ahead of the database (file ' . $ledger['seq'] . ' / DB ' . $db_seq . '): automatic Source purchases paused.' );
			}
			return true;
		}
		return false;
	}

	/** wp-admin notice + release for the restore hold (manage_woocommerce). */
	public function render_restore_hold_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$hold = get_option( self::RESTORE_HOLD_OPTION, false );
		if ( false === $hold ) {
			return;
		}
		$b = esc_html( self::site_brand() );
		echo '<div class="notice notice-error"><p><strong>خرید خودکار از ' . $b . ' متوقف شد.</strong> دفتر خرید خارج از پایگاه داده جلوتر از پایگاه داده است؛ احتمالاً پایگاه داده از نسخه پشتیبان بازگردانی شده و برخی سفارش‌هایی که قبلاً در ' . $b . ' خریده شده‌اند دوباره «ارسال‌نشده» دیده می‌شوند. سفارش‌های ثبت‌شده در آن دفتر هرگز دوباره خریده نمی‌شوند. پس از بررسی سفارش‌های در صف، توقف را آزاد کنید.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="mobo_core_release_restore_hold">';
		wp_nonce_field( 'mobo_core_release_restore_hold' );
		echo '<p><label><input type="checkbox" name="mobo_confirm" value="1" required> سفارش‌های در صف را بررسی کردم.</label> <button type="submit" class="button button-primary">ادامه خرید خودکار</button></p></form></div>';
	}

	/** admin-post: release the restore hold (the DB sequence catches up with the file). */
	public function handle_admin_release_restore_hold() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی کافی ندارید.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'mobo_core_release_restore_hold' );
		if ( empty( $_POST['mobo_confirm'] ) ) {
			wp_die( 'برای ادامه باید گزینه تأیید را انتخاب کنید.', '', array( 'response' => 400, 'back_link' => true ) );
		}
		$ledger = $this->read_submission_ledger();
		update_option( self::LEDGER_SEQ_OPTION, $ledger['seq'], false );
		delete_option( self::RESTORE_HOLD_OPTION );
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::resolve( 'order_restore_hold', 'site' );
		}
		if ( class_exists( 'Mobo_Core_Logger' ) ) {
			Mobo_Core_Logger::warning( 'Restore hold released by user #' . get_current_user_id() . '.' );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	private function order_payment_guard_dir() {
		$uploads = wp_upload_dir( null, false );
		$base    = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
		if ( '' === $base || ! empty( $uploads['error'] ) ) {
			return '';
		}

		$dir = trailingslashit( $base ) . 'mobo-core/order-payment-guards';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		/* Best-effort web-server denial. The file names contain only order IDs and the
		 * JSON body contains no Mobo token/password, but they still represent private
		 * operational state and should never be served publicly. */
		$index = trailingslashit( $dir ) . 'index.php';
		if ( ! is_file( $index ) ) {
			@file_put_contents( $index, "<?php\n// Silence is golden.\n", LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Emergency DB-independent payment fence.
		}
		$htaccess = trailingslashit( $dir ) . '.htaccess';
		if ( ! is_file( $htaccess ) ) {
			@file_put_contents( $htaccess, "Deny from all\n", LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Best-effort private directory protection.
		}

		return $dir;
	}

	/**
	 * @param int $order_id Order ID.
	 * @return string
	 */
	private function order_payment_guard_path( $order_id ) {
		$dir = $this->order_payment_guard_dir();
		return '' === $dir ? '' : trailingslashit( $dir ) . 'order-' . absint( $order_id ) . '.json';
	}

	/**
	 * Atomically persist a DB-independent payment fence.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $state State label.
	 * @param array  $context Non-secret diagnostic context.
	 * @return bool
	 */
	private function persist_order_payment_guard( $order_id, $state, $context = array() ) {
		$order_id = absint( $order_id );
		$path     = $this->order_payment_guard_path( $order_id );
		if ( $order_id <= 0 || '' === $path ) {
			return false;
		}

		$payload = array(
			'orderId'   => $order_id,
			'state'     => sanitize_key( (string) $state ),
			'createdAt' => time(),
			'context'   => $this->sanitize_order_log_value( is_array( $context ) ? $context : array() ),
		);
		$json = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			return false;
		}

		$tmp = $path . '.tmp-' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 16 );
		$written = @file_put_contents( $tmp, $json, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Must remain independent of DB/WordPress options.
		if ( false === $written || $written !== strlen( $json ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup failed temp fence only.
			return false;
		}

		if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-directory commit is required.
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup failed temp fence only.
			return false;
		}

		clearstatcache( true, $path );
		return is_file( $path ) && filesize( $path ) === strlen( $json );
	}

	/**
	 * @param int $order_id Order ID.
	 * @return array|null
	 */
	private function read_order_payment_guard( $order_id ) {
		$path = $this->order_payment_guard_path( $order_id );
		if ( '' === $path || ! is_file( $path ) ) {
			return null;
		}
		$raw = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Private DB-independent fence.
		$json = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $json ) || absint( isset( $json['orderId'] ) ? $json['orderId'] : 0 ) !== absint( $order_id ) ) {
			/* Corrupt marker is safer to treat as uncertain than to silently remove. */
			return array( 'orderId' => absint( $order_id ), 'state' => 'corrupt' );
		}
		return $json;
	}

	/**
	 * @param int $order_id Order ID.
	 * @return bool True when no guard remains.
	 */
	private function clear_order_payment_guard( $order_id ) {
		$path = $this->order_payment_guard_path( $order_id );
		if ( '' === $path || ! is_file( $path ) ) {
			return true;
		}
		@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete is verified by postcondition below.
		clearstatcache( true, $path );
		return ! is_file( $path );
	}

	/**
	 * 10.34.86: Source brand name of the order's owning Connection, plain text, for
	 * ADMIN-facing texts only (order notes, order meta box, admin notices/e-mails,
	 * problem reports). Customer-facing texts never use it. Escape at output.
	 *
	 * @param WC_Order|null $order Order (null or unknown owner: site_brand()).
	 * @return string
	 */
	private function order_brand( $order = null ) {
		if ( ! $order instanceof WC_Order || self::is_single_source_site() ) {
			return self::owner_brand( 0 );
		}
		$order_id = absint( $order->get_id() );
		if ( $order_id > 0 && isset( $this->order_brand_connection_ids[ $order_id ] ) ) {
			return self::owner_brand( $this->order_brand_connection_ids[ $order_id ] );
		}
		/* A label must never break the caller (some run after a Source payment). */
		try {
			$owner = self::scope_brand_owner( $this->get_order_mobo_item_scope( $order ) );
		} catch ( Throwable $e ) {
			unset( $e );
			return self::owner_brand( 0 );
		}
		if ( $order_id > 0 && 0 !== $owner ) {
			$this->order_brand_connection_ids[ $order_id ] = $owner;
		}
		return self::owner_brand( $owner );
	}

	/**
	 * 10.34.86: brand of the Connection that owns an order scope (admin texts).
	 *
	 * @param array $scope Scope from get_order_mobo_item_scope().
	 * @return string
	 */
	private static function scope_brand( $scope ) {
		return self::owner_brand( self::scope_brand_owner( $scope ) );
	}

	/** Brand for an owner id from scope_brand_owner(): >0 that Connection, -1 neutral word, 0 site_brand(). */
	private static function owner_brand( $owner ) {
		$owner = (int) $owner;
		return 0 === $owner ? self::site_brand() : self::source_brand( $owner );
	}

	/** Owner id for scope_brand(): the single owning Connection, -1 for several, 0 unknown. */
	private static function scope_brand_owner( $scope ) {
		$ids = is_array( $scope ) && is_array( $scope['connectionIds'] ?? null ) ? $scope['connectionIds'] : array();
		if ( count( $ids ) > 1 ) {
			return -1; // Several Sources: neutral word.
		}
		return is_array( $scope ) ? absint( $scope['connectionId'] ?? 0 ) : 0;
	}

	/**
	 * 10.34.86: brand of one Connection for admin texts (0 = effective Connection,
	 * -1 = several/unknown Sources: the neutral fallback word).
	 *
	 * @param int $connection_id Connection id.
	 * @return string
	 */
	private static function source_brand( $connection_id = 0 ) {
		$fallback = class_exists( 'Mobo_Core_Source_Brand' ) ? Mobo_Core_Source_Brand::FALLBACK : 'منبع';
		if ( (int) $connection_id < 0 || ! class_exists( 'Mobo_Core_Source_Brand' ) ) {
			return $fallback;
		}
		return Mobo_Core_Source_Brand::name( absint( $connection_id ) );
	}

	/**
	 * 10.34.86: brand for an admin text about several orders: the owning
	 * Connection's brand when they all share one, else the neutral word.
	 *
	 * @param int[] $order_ids Order ids.
	 * @return string
	 */
	private function orders_brand( $order_ids ) {
		if ( self::is_single_source_site() ) {
			return self::owner_brand( 0 );
		}
		$order_ids = array_slice( array_map( 'absint', (array) $order_ids ), 0, 20 );
		$key       = implode( ',', $order_ids );
		if ( isset( $this->orders_brand_cache[ $key ] ) ) {
			return $this->orders_brand_cache[ $key ];
		}
		/* Captured line-item owners only: an admin notice must not run the full
		 * order scope walk for every listed order on every admin page. */
		$owners = array();
		foreach ( $order_ids as $order_id ) {
			$order = ( $order_id > 0 && function_exists( 'wc_get_order' ) ) ? wc_get_order( $order_id ) : null;
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$owners[ $this->captured_order_owner( $order ) ] = true;
		}
		$brand = 1 === count( $owners ) ? self::owner_brand( (int) key( $owners ) ) : self::owner_brand( empty( $owners ) ? 0 : -1 );
		$this->orders_brand_cache[ $key ] = $brand;
		return $brand;
	}

	/**
	 * 10.34.86: true when at most one Connection is enabled, so every admin label
	 * names the same Source and no order needs to be inspected for it.
	 *
	 * @return bool
	 */
	private static function is_single_source_site() {
		static $single = null;
		if ( null === $single ) {
			$single = true;
			if ( class_exists( 'Mobo_Core_Connection_Repository' ) && method_exists( 'Mobo_Core_Connection_Repository', 'list_enabled' ) ) {
				try {
					$rows   = Mobo_Core_Connection_Repository::list_enabled();
					$single = ! is_array( $rows ) || count( $rows ) <= 1;
				} catch ( Throwable $e ) {
					unset( $e );
				}
			}
		}
		return $single;
	}

	/**
	 * 10.34.86: brand for a site-wide admin text (not about one order): the only
	 * enabled Connection's brand, else the neutral word.
	 *
	 * @return string
	 */
	private static function site_brand() {
		static $brand = null;
		if ( null !== $brand ) {
			return $brand;
		}
		$brand = self::source_brand( -1 );
		if ( class_exists( 'Mobo_Core_Source_Brand' ) && class_exists( 'Mobo_Core_Connection_Repository' ) && method_exists( 'Mobo_Core_Connection_Repository', 'list_enabled' ) ) {
			$rows = Mobo_Core_Connection_Repository::list_enabled();
			if ( is_array( $rows ) && 1 === count( $rows ) ) {
				$brand = Mobo_Core_Source_Brand::from_row( reset( $rows ) );
			}
		}
		return $brand;
	}

	/**
	 * 10.34.86: cheap brand for an already submitted order (order list / box):
	 * the Connection captured on its line items at checkout, without the full
	 * scope walk. One captured owner: its brand; none or several: site_brand().
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function captured_order_brand( $order ) {
		if ( self::is_single_source_site() ) {
			return self::owner_brand( 0 );
		}
		return self::owner_brand( $this->captured_order_owner( $order ) );
	}

	/**
	 * Owner Connection captured on an order's line items: id, -1 for several, 0 unknown.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	private function captured_order_owner( $order ) {
		$owners = array();
		if ( $order instanceof WC_Order ) {
			foreach ( $order->get_items( 'line_item' ) as $line_item ) {
				$owner = is_object( $line_item ) && method_exists( $line_item, 'get_meta' ) ? absint( $line_item->get_meta( self::ITEM_META_CONNECTION_ID, true ) ) : 0;
				if ( $owner > 0 ) {
					$owners[ $owner ] = true;
				}
			}
		}
		return 1 === count( $owners ) ? (int) key( $owners ) : ( empty( $owners ) ? 0 : -1 );
	}

	/**
	 * Inspect order line items and decide how much of the order belongs to Mobo.
	 *
	 * Only all-Mobo orders owned by exactly one Connection may enter remote
	 * submission. Mixed and multi-Connection orders are classified here so callers
	 * can fail closed without partial purchasing.
	 *
	 * @param WC_Order|null $order Order object.
	 * @return array
	 */
	private function get_order_mobo_item_scope( $order ) {
		$scope = array(
			'status'        => 'invalid',
			'total'         => 0,
			'mobo'          => 0,
			'nonMobo'       => 0,
			'invalid'       => 0,
			'connectionId'  => 0,
			'connectionIds' => array(),
			'nonMoboNames'  => array(),
			'quarantined'   => 0,
			'ownerPending'  => 0,
		);

		if ( ! $order instanceof WC_Order ) { return $scope; }

		$connections = array();
		foreach ( $order->get_items( 'line_item' ) as $line_item ) {
			if ( ! $line_item instanceof WC_Order_Item_Product ) { continue; }
			$scope['total']++;
			$product  = $line_item->get_product();
			$name     = wp_strip_all_tags( $line_item->get_name() );
			$identity = $this->get_order_line_item_identity( $line_item, $product );

			/* Quarantined / backfill-excluded first: an excluded object can still be
			 * Mobo-owned (ownership row) but must never be bought automatically. */
			/* 10.34.79: a variation the Source dropped (absence hold) is never bought either. */
			$absence_held = ( absint( $line_item->get_variation_id() ) > 0 && class_exists( 'Mobo_Core_Variant_Absence_Hold' ) && Mobo_Core_Variant_Absence_Hold::is_held( absint( $line_item->get_variation_id() ) ) )
				|| self::conversion_hold_blocks_line( absint( $line_item->get_product_id() ), absint( $line_item->get_variation_id() ) );
			if ( $absence_held || 'yes' === (string) $line_item->get_meta( self::ITEM_META_QUARANTINED, true ) || $this->is_backfill_excluded_object( absint( $line_item->get_product_id() ), absint( $line_item->get_variation_id() ) ) ) {
				$scope['quarantined']++;
				$scope['nonMoboNames'][] = '' !== $name ? $name : 'محصول ' . self::source_brand( -1 ) . ' در قرنطینه';
				continue;
			}

			if ( ! empty( $identity['isMobo'] ) ) {
				$connection_id = absint( $identity['connectionId'] ?? 0 );
				if ( $connection_id <= 0 ) {
					$scope['invalid']++;
					$scope['nonMoboNames'][] = '' !== $name ? $name : 'محصول ' . self::source_brand( -1 ) . ' با مالک نامشخص';
					continue;
				}
				$scope['mobo']++;
				$connections[ $connection_id ] = true;
				continue;
			}

			if ( $this->is_quarantined_mobo_line_item( $line_item ) ) {
				$scope['quarantined']++;
				$scope['nonMoboNames'][] = '' !== $name ? $name : 'محصول ' . self::source_brand( -1 ) . ' در قرنطینه';
				continue;
			}
			if ( $this->is_owner_pending_line_item( $line_item ) ) {
				$scope['ownerPending']++;
				$scope['nonMoboNames'][] = '' !== $name ? $name : 'محصول ' . self::source_brand( -1 ) . ' با مالکیت ثبت‌نشده';
				continue;
			}
			if ( ! $product instanceof WC_Product && empty( $identity['captured'] ) ) {
				$scope['invalid']++;
				$scope['nonMoboNames'][] = '' !== $name ? $name : 'محصول نامشخص';
				continue;
			}
			$scope['nonMobo']++;
			$scope['nonMoboNames'][] = '' !== $name ? $name : 'محصول';
		}

		$scope['connectionIds'] = array_values( array_map( 'absint', array_keys( $connections ) ) );
		if ( 1 === count( $scope['connectionIds'] ) ) { $scope['connectionId'] = absint( $scope['connectionIds'][0] ); }

		if ( $scope['total'] <= 0 ) {
			$scope['status'] = 'empty';
		} elseif ( $scope['invalid'] > 0 ) {
			$scope['status'] = 'invalid';
		} elseif ( $scope['quarantined'] > 0 ) {
			$scope['status'] = 'quarantined'; // Never submitted automatically; manual review (M4).
		} elseif ( $scope['ownerPending'] > 0 ) {
			$scope['status'] = 'owner_pending'; // Deferred: re-resolved by the recovery sweep.
		} elseif ( $scope['nonMobo'] > 0 && $scope['mobo'] > 0 ) {
			$scope['status'] = 'mixed';
		} elseif ( $scope['nonMobo'] > 0 && $scope['mobo'] <= 0 ) {
			$scope['status'] = 'non_mobo';
		} elseif ( count( $scope['connectionIds'] ) > 1 ) {
			$scope['status'] = 'multi_connection';
		} else {
			$scope['status'] = 'all_mobo';
		}

		/* 10.34.87 (owner decision): a mixed order of ONE Connection is bought (its
		 * Source lines only) when the shop mapped its WooCommerce shipping method in
		 * the mixed-order mapping. An order already held as mixed stays held; only an
		 * administrator retry lifts that hold. */
		$scope['mixedShippingId'] = 0;
		$scope['mixedHeld']       = false;
		$scope['mixedFrozen']     = false;
		if ( 'mixed' === $scope['status'] && 1 === count( $scope['connectionIds'] ) ) {
			/* Review 87-1: once a purchase started, its approval is fixed on the order,
			 * so later mapping/policy changes cannot strand a remote order. */
			$frozen = absint( method_exists( $order, 'get_meta' ) ? $order->get_meta( self::ORDER_META_MIXED_SHIPPING_ID, true ) : 0 );
			if ( $frozen > 0 ) {
				$scope['mixedShippingId'] = $frozen;
				$scope['mixedFrozen']     = true;
			} else {
				$scope['mixedShippingId'] = $this->order_mixed_shipping_id( $order, absint( $scope['connectionId'] ) );
				$scope['mixedHeld']       = 'blocked_mixed' === sanitize_key( (string) ( method_exists( $order, 'get_meta' ) ? $order->get_meta( '_mobo_order_submit_status', true ) : '' ) )
					&& absint( $order->get_id() ) !== absint( $this->admin_mixed_release_order_id );
			}
		}

		$scope['nonMoboNames'] = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $scope['nonMoboNames'] ) ) ) );
		return $scope;
	}

	/**
	 * Determine whether a single order line item is mapped to Mobo.
	 *
	 * @param WC_Order_Item_Product $line_item Order item.
	 * @param WC_Product            $product Product object.
	 * @return bool
	 */
	private function is_order_line_item_mobo( $line_item, $product = null ) {
		if ( ! $line_item instanceof WC_Order_Item_Product ) {
			return false;
		}
		$identity = $this->get_order_line_item_identity( $line_item, $product );
		return ! empty( $identity['isMobo'] );
	}

	/**
	 * True when the order contains at least one Mobo item.
	 *
	 * This helper only reports presence. It does not mean the order may be submitted:
	 * mixed orders and multi-Connection orders are blocked by order_scope_is_submittable().
	 *
	 * @param array $scope Scope from get_order_mobo_item_scope().
	 * @return bool
	 */
	private function order_scope_has_mobo_items( $scope ) {
		/* Quarantined items are Mobo-owned: route them to the unsubmittable/review
		 * path instead of the silent "not a Mobo order" path (M4). */
		return is_array( $scope ) && ( ( isset( $scope['mobo'] ) && absint( $scope['mobo'] ) > 0 ) || absint( $scope['quarantined'] ?? 0 ) > 0 || absint( $scope['ownerPending'] ?? 0 ) > 0 );
	}

	/**
	 * Only an order owned by exactly one Connection may mutate a remote Source:
	 * an all-Mobo order, or (10.34.87) a mixed order whose Source lines the shop
	 * chose to buy through the mixed-order shipping mapping.
	 */
	private function order_scope_is_submittable( $scope ) {
		if ( ! is_array( $scope ) || absint( $scope['connectionId'] ?? 0 ) <= 0
			|| 1 !== count( is_array( $scope['connectionIds'] ?? null ) ? $scope['connectionIds'] : array() ) ) {
			return false;
		}
		$status = sanitize_key( (string) ( $scope['status'] ?? '' ) );
		if ( 'all_mobo' === $status ) {
			return true;
		}
		return 'mixed' === $status && $this->mixed_scope_purchase_allowed( $scope );
	}

	/** Whether a single-Connection mixed scope may be bought (Source lines only). */
	private function mixed_scope_purchase_allowed( $scope ) {
		if ( is_array( $scope ) && 'mixed' === sanitize_key( (string) ( $scope['status'] ?? '' ) ) && ! empty( $scope['mixedFrozen'] )
			&& absint( $scope['mixedShippingId'] ?? 0 ) > 0 && absint( $scope['connectionId'] ?? 0 ) > 0 ) {
			return true; // The purchase already started under this approval.
		}
		return is_array( $scope )
			&& 'mixed' === sanitize_key( (string) ( $scope['status'] ?? '' ) )
			&& absint( $scope['mixedShippingId'] ?? 0 ) > 0
			&& empty( $scope['mixedHeld'] )
			&& absint( $scope['connectionId'] ?? 0 ) > 0
			&& ! $this->mixed_cart_blocked_for_connection_ids( array( absint( $scope['connectionId'] ) ) );
	}

	/**
	 * Mixed-order Source shipping id mapped for the order's WooCommerce shipping
	 * method, read in the owning Connection's settings. 0 = not mapped (hold).
	 *
	 * @param WC_Order $order Order.
	 * @param int      $connection_id Owning Connection.
	 * @return int
	 */
	private function order_mixed_shipping_id( $order, $connection_id ) {
		if ( ! $order instanceof WC_Order || absint( $connection_id ) <= 0 || ! class_exists( 'Mobo_Core_Remote_Shipping_Methods' ) || ! class_exists( 'Mobo_Core_Connection_Context' ) ) {
			return 0;
		}
		try {
			return absint( Mobo_Core_Connection_Context::run( absint( $connection_id ), function () use ( $order ) {
				return ( new Mobo_Core_Remote_Shipping_Methods() )->get_order_mixed_shipping_id( $order );
			} ) );
		} catch ( Throwable $e ) {
			return 0; // Unreadable mapping: hold, never buy.
		}
	}

	/**
	 * Add a non-Mobo informational note without entering the Mobo queue.
	 *
	 * @param int    $order_id Order ID.
	 * @param array  $scope Scope.
	 * @param string $source Source key.
	 * @return void
	 */
	private function add_non_mobo_order_note( $order_id, $scope, $source = '' ) {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 ) {
			return;
		}

		$transient_key = 'mobo_core_non_mobo_note_' . $order_id . '_' . sanitize_key( (string) $source );
		if ( get_transient( $transient_key ) ) {
			return;
		}

		$message = $this->build_non_mobo_order_message( $scope );

		if ( function_exists( 'wc_create_order_note' ) ) {
			wc_create_order_note( $order_id, $message, false, true );
		} elseif ( function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order ) {
				$order->add_order_note( $message );
			}
		}

		set_transient( $transient_key, '1', DAY_IN_SECONDS );
	}

	/**
	 * Add a note from status/scheduled hooks without saving the WC_Order row.
	 * This is used for expected fail-closed scopes where remote mutation is forbidden.
	 */
	private function add_unsubmittable_order_note( $order_id, $scope, $source = '' ) {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 ) { return; }
		$status = sanitize_key( (string) ( is_array( $scope ) && isset( $scope['status'] ) ? $scope['status'] : 'invalid' ) );
		$transient_key = 'mobo_core_unsubmittable_note_' . $order_id . '_' . $status . '_' . sanitize_key( (string) $source );
		if ( get_transient( $transient_key ) ) { return; }
		$message = $this->build_unsubmittable_order_message( $scope );
		if ( function_exists( 'wc_create_order_note' ) ) {
			wc_create_order_note( $order_id, $message, false, true );
		}
		set_transient( $transient_key, '1', DAY_IN_SECONDS );
	}

	/** Persist a terminal local block for a scope that must never mutate Mobo. */
	private function mark_order_scope_unsubmittable( $order, $scope, $source = '' ) {
		if ( ! $order instanceof WC_Order ) { return; }
		if ( $this->bought_order_locked( $order, 'scope_unsubmittable' ) ) { return; } // Scope applies only before submission.
		$status = sanitize_key( (string) ( is_array( $scope ) && isset( $scope['status'] ) ? $scope['status'] : 'invalid' ) );
		$message = $this->build_unsubmittable_order_message( $scope );
		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$order->delete_meta_data( '_mobo_order_submit_attempted' );
		$order->delete_meta_data( '_mobo_order_submit_attempted_at' );
		$order->update_meta_data( '_mobo_order_scope_status', $status );
		$order->update_meta_data( '_mobo_order_submit_status', 'blocked_' . $status );
		$order->update_meta_data( '_mobo_order_last_error_code', 'order_scope_' . $status );
		$order->update_meta_data( '_mobo_order_last_error', $message );
		if ( 'owner_pending' !== $status ) { /* owner_pending resolves itself (recovery sweep) */
			$this->report_order_problem(
				$order,
				'order_blocked_scope',
				'quarantined' === $status ? 'error' : 'warn',
				'سفارش به‌صورت خودکار قابل خرید از ' . self::scope_brand( $scope ) . ' نیست (ترکیبی/چند منبع/قرنطینه/نامشخص) و نیاز به ثبت دستی دارد',
				'Order scope not automatically submittable: ' . $status,
				array( 'scopeStatus' => $status, 'source' => sanitize_key( (string) $source ) )
			);
		}
		if ( in_array( $status, array( 'multi_connection', 'invalid', 'quarantined', 'owner_pending', 'mixed' ), true ) ) {
			$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
		}
		if ( 'owner_pending' === $status && '' === (string) $order->get_meta( '_mobo_order_owner_pending_since', true ) ) {
			$order->update_meta_data( '_mobo_order_owner_pending_since', time() );
		}
		$order->save();
		$order->add_order_note( $message );
		$this->append_order_log( $order, 'order_submission_blocked_scope', array( 'source' => sanitize_key( (string) $source ), 'scope' => $scope ) );
	}

	/** @return bool Whether the S1 clone guard currently refuses Source purchases. */
	private function clone_guard_blocks_purchase() {
		return class_exists( 'Mobo_Core_Clone_Guard' ) && Mobo_Core_Clone_Guard::is_purchase_blocked();
	}

	/**
	 * S1: hold one paid order for manual review because this installation is a
	 * suspected clone/staging copy (or a domain move that was not re-provisioned).
	 * Nothing is sent to the Source. Running/uncertain/sent evidence copied from
	 * the original site is never overwritten; only an idle/queued status becomes
	 * the terminal "blocked_clone" (only an administrator retry can submit it).
	 *
	 * @param WC_Order|int $order Order or id.
	 * @param string       $source Caller.
	 * @return bool Whether a hold was recorded.
	 */
	private function hold_order_for_clone_review( $order, $source = '' ) {
		if ( ! $order instanceof WC_Order ) {
			$order = absint( $order ) > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order ) ) : null;
		}
		if ( ! $order instanceof WC_Order || ! class_exists( 'Mobo_Core_Clone_Guard' ) || $this->bought_order_locked( $order, 'clone_review' ) ) {
			return false;
		}
		if ( 'yes' === (string) $order->get_meta( Mobo_Core_Clone_Guard::ORDER_META_BLOCKED, true ) ) {
			return false; /* Already held: no duplicate notes on every worker pass. */
		}
		$status = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
		$order->update_meta_data( Mobo_Core_Clone_Guard::ORDER_META_BLOCKED, 'yes' );
		$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
		if ( in_array( $status, array( '', 'queued' ), true ) ) {
			$order->delete_meta_data( '_mobo_order_submit_queued' );
			$order->delete_meta_data( '_mobo_order_submit_context' );
			$order->update_meta_data( '_mobo_order_submit_status', Mobo_Core_Clone_Guard::SUBMIT_STATUS );
		}
		$order->update_meta_data( '_mobo_order_last_error_code', Mobo_Core_Clone_Guard::ERROR_CODE );
		$order->update_meta_data( '_mobo_order_last_error', Mobo_Core_Clone_Guard::blocked_message() );
		$order->save();
		$order->add_order_note( Mobo_Core_Clone_Guard::order_note() );
		$this->append_order_log( $order, 'order_submission_blocked_clone_guard', array(
			'source'  => sanitize_key( (string) $source ),
			'status'  => $status,
			'reasons' => Mobo_Core_Clone_Guard::health_payload()['reasons'],
		) );
		$this->report_order_problem(
			$order,
			'order_blocked_clone',
			'error',
			'سایت کپی/انتقال‌یافته تشخیص داده شد؛ خرید خودکار این سفارش متوقف شد',
			'Clone guard: this site looks like a copy of another site; automatic Source purchases are blocked.',
			array( 'source' => sanitize_key( (string) $source ), 'previousStatus' => $status )
		);
		return true;
	}

	/** Human-readable explanation for the current fail-closed order policy. */
	private function build_unsubmittable_order_message( $scope ) {
		$status = sanitize_key( (string) ( is_array( $scope ) && isset( $scope['status'] ) ? $scope['status'] : 'invalid' ) );
		$brand  = self::scope_brand( $scope );
		$connection_count = count( is_array( $scope['connectionIds'] ?? null ) ? $scope['connectionIds'] : array() );
		if ( 'multi_connection' === $status || ( 'mixed' === $status && $connection_count > 1 ) ) {
			/* Items of more than one Source (optionally with the store's own items):
			 * never bought automatically, no mapping or button changes that. */
			if ( ! $this->auto_order_enabled_for_connection_ids( $scope['connectionIds'] ?? array() ) ) {
				return 'این سفارش شامل محصولات بیش از یک منبع است. خرید خودکار برای این منابع خاموش است؛ کالاهای هر منبع را دستی از همان منبع سفارش دهید.';
			}
			return 'این سفارش شامل محصولات بیش از یک منبع است. سفارش ثبت و پرداخت شد، اما هیچ بخشی از آن به‌صورت خودکار خریده نشد (خرید نیمه‌کاره انجام نمی‌شود) و برای ثبت دستی نزد هر منبع نگه داشته شد. هیچ خرید یا برداشتی از کیف پول انجام نشد.';
		}
		if ( 'mixed' === $status ) {
			if ( absint( $scope['mixedShippingId'] ?? 0 ) > 0 && ! empty( $scope['mixedHeld'] ) && ! $this->mixed_cart_blocked_for_connection_ids( array( absint( $scope['connectionId'] ?? 0 ) ) ) ) {
				return 'این سفارش شامل محصول ' . $brand . ' و محصولات دیگر است و پیش از انتخاب «نگاشت سفارش ترکیبی» برای بررسی دستی نگه داشته شده بود؛ خودکار خریده نمی‌شود. اگر بخش ' . $brand . ' آن را دستی نخریده‌اید، «ارسال به ' . $brand . '» را بزنید تا فقط کالاهای ' . $brand . ' خریده شوند. هیچ خرید یا برداشتی از کیف پول انجام نشده است.';
			}
			if ( $this->mixed_cart_blocked_for_connection_ids( array( absint( $scope['connectionId'] ?? 0 ) ) ) ) {
				return 'این سفارش شامل محصول ' . $brand . ' و محصولات دیگر است. سبد ترکیبی روی «متوقف شود» تنظیم شده، پس بخش ' . $brand . ' خودکار خریده نشد و سفارش برای بررسی و ثبت دستی نگه داشته شد. هیچ خرید یا برداشتی از کیف پول انجام نشد.';
			}
			return 'این سفارش شامل محصول ' . $brand . ' و محصولات دیگر است. سفارش ثبت شد، اما بخش ' . $brand . ' به‌صورت خودکار خریده نشد و برای بررسی و ثبت دستی نگه داشته شد، چون برای روش ارسال این سفارش در «نگاشت سفارش ترکیبی» روش ارسالی انتخاب نشده است. هیچ خرید یا برداشتی از کیف پول انجام نشد. با انتخاب نگاشت، سفارش‌های ترکیبی بعدی خودکار خریده می‌شوند و برای همین سفارش هم دکمه «ارسال به ' . $brand . '» نمایش داده می‌شود.';
		}
		if ( 'owner_pending' === $status ) {
			return 'مالکیت یک یا چند قلم (' . $brand . ') هنوز در ذخیره‌سازی افزونه ثبت نشده است (مثلاً بلافاصله بعد از به‌روزرسانی). خریدی انجام نشد؛ افزونه هر چند دقیقه دوباره بررسی می‌کند و به‌محض ثبت مالکیت، سفارش خودکار ارسال می‌شود. محصول(ها): ' . implode( '، ', array_slice( is_array( $scope['nonMoboNames'] ?? null ) ? $scope['nonMoboNames'] : array(), 0, 5 ) );
		}
		if ( 'invalid' === $status ) {
			return 'ارسال سفارش به ' . $brand . ' متوقف شد چون مالکیت حداقل یک آیتم سفارش قابل اثبات نیست.';
		}
		if ( 'quarantined' === $status ) {
			return 'این سفارش شامل محصول ' . $brand . ' است که در قرنطینه مهاجرت قرار دارد؛ سفارش به‌صورت خودکار به ' . $brand . ' ارسال نشد و نیاز به بررسی و ثبت دستی دارد. محصول(ها): ' . implode( '، ', array_slice( is_array( $scope['nonMoboNames'] ?? null ) ? $scope['nonMoboNames'] : array(), 0, 5 ) );
		}
		return 'این سفارش طبق سیاست فعلی برای ارسال خودکار به ' . $brand . ' معتبر نیست.';
	}

	/**
	 * Fail closed when a legacy order contains an uncaptured line whose product no
	 * longer exists. Its Mobo/non-Mobo ownership cannot be reconstructed safely from
	 * the order row alone, so partial remote purchase is forbidden.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $scope Scope.
	 * @param string   $source Source key.
	 * @return void
	 */
	private function mark_order_scope_invalid( $order, $scope, $source = '' ) {
		if ( ! $order instanceof WC_Order || $this->bought_order_locked( $order, 'scope_invalid' ) ) {
			return;
		}

		$names = is_array( $scope ) && isset( $scope['nonMoboNames'] ) && is_array( $scope['nonMoboNames'] )
			? array_slice( array_values( array_filter( array_map( 'sanitize_text_field', $scope['nonMoboNames'] ) ) ), 0, 5 )
			: array();
		$brand   = self::scope_brand( $scope );
		$message = 'ارسال سفارش به ' . $brand . ' متوقف شد چون حداقل یک آیتم قدیمی سفارش دیگر Product/Variation قابل خواندن ندارد و قبل از این نسخه هویت آن در ' . $brand . ' روی Order Item ذخیره نشده بود. برای جلوگیری از خرید ناقص، سفارش نیاز به بررسی دارد.';
		if ( ! empty( $names ) ) {
			$message .= ' آیتم‌های نامشخص: ' . implode( '، ', $names );
		}

		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$order->delete_meta_data( '_mobo_order_submit_attempted' );
		$order->delete_meta_data( '_mobo_order_submit_attempted_at' );
		$order->update_meta_data( '_mobo_order_submit_status', 'blocked_invalid_scope' );
		$order->update_meta_data( '_mobo_order_last_error_code', 'legacy_order_item_identity_missing' );
		$order->update_meta_data( '_mobo_order_last_error', $message );
		$this->report_order_problem(
			$order,
			'order_blocked_scope',
			'warn',
			'سفارش به‌صورت خودکار قابل خرید از ' . $brand . ' نیست (ترکیبی/چند منبع/قرنطینه/نامشخص) و نیاز به ثبت دستی دارد',
			'Legacy order item without a readable product and without a stored Mobo identity.',
			array( 'scopeStatus' => 'invalid_legacy_item', 'source' => sanitize_key( (string) $source ) )
		);
		$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
		$order->save();
		$order->add_order_note( $message );
		$this->append_order_log( $order, 'order_submission_blocked_invalid_scope', array( 'source' => sanitize_key( (string) $source ), 'scope' => $scope ) );
	}

	/**
	 * Mark old queued/retry attempts as not related to Mobo.
	 *
	 * This is not called from the status-change hook, so saving order meta here is
	 * safe and gives the admin column/meta box a clear state.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $scope Scope.
	 * @param string   $source Source key.
	 * @return void
	 */
	private function mark_order_as_not_mobo( $order, $scope, $source = '' ) {
		if ( ! $order instanceof WC_Order || $this->bought_order_locked( $order, 'not_mobo' ) ) {
			return;
		}

		$message = $this->build_non_mobo_order_message( $scope );
		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$order->delete_meta_data( '_mobo_order_submit_attempted' );
		$order->delete_meta_data( '_mobo_order_submit_attempted_at' );
		$order->update_meta_data( '_mobo_order_submit_status', 'not_mobo' );
		$order->update_meta_data( '_mobo_order_last_error_code', 'not_mobo_order' );
		$order->update_meta_data( '_mobo_order_last_error', $message );
		$order->save();
		$order->add_order_note( $message );
		$this->append_order_log( $order, 'order_submission_skipped_not_mobo', array( 'source' => $source, 'scope' => $scope ) );
	}

	/**
	 * Build the exact admin-facing message for non-Mobo/mixed orders.
	 *
	 * @param array $scope Scope.
	 * @return string
	 */
	private function build_non_mobo_order_message( $scope ) {
		$status = is_array( $scope ) && isset( $scope['status'] ) ? sanitize_key( (string) $scope['status'] ) : 'invalid';
		$names  = is_array( $scope ) && isset( $scope['nonMoboNames'] ) && is_array( $scope['nonMoboNames'] ) ? $scope['nonMoboNames'] : array();
		$names  = array_slice( array_values( array_filter( array_map( 'sanitize_text_field', $names ) ) ), 0, 5 );

		$brand   = self::scope_brand( $scope );
		$message = 'این سفارش مربوط به ' . $brand . ' نیست و وارد صف ارسال برای ' . $brand . ' نشد.';

		if ( 'mixed' === $status ) {
			$message .= ' سفارش ترکیبی است و همه آیتم‌ها از ' . $brand . ' نیستند.';
		} elseif ( 'non_mobo' === $status ) {
			$message .= ' هیچ آیتم معتبری از ' . $brand . ' در سفارش پیدا نشد.';
		} elseif ( 'empty' === $status ) {
			$message .= ' هیچ آیتم قابل بررسی در سفارش وجود ندارد.';
		}

		if ( ! empty( $names ) ) {
			$message .= ' آیتم‌های خارج از ' . $brand . ': ' . implode( '، ', $names );
		}

		return $message;
	}

	/**
	 * Submit an order to Mobo through the shared cart checkout flow.
	 *
	 * This is intentionally one-shot per WooCommerce order. The attempted flag is
	 * saved before remote calls to prevent duplicate Mobo orders if callbacks or
	 * status transitions fire more than once.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $context Context.
	 * @return true|WP_Error
	 */
	private function submit_order_to_mobo( $order, $context = array() ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_invalid_order', 'Invalid WooCommerce order.' );
		}
		$scope = $this->get_order_mobo_item_scope( $order );
		if ( ! $this->order_scope_has_mobo_items( $scope ) ) {
			$this->mark_order_as_not_mobo( $order, $scope, 'submit_entry' );
			return new WP_Error( 'mobo_core_order_not_mobo', 'این سفارش محصول ' . self::scope_brand( $scope ) . ' ندارد.' );
		}
		if ( ! $this->order_scope_is_submittable( $scope ) ) {
			$this->mark_order_scope_unsubmittable( $order, $scope, 'submit_entry' );
			return new WP_Error( 'mobo_core_order_scope_not_submittable', 'این سفارش طبق سیاست فعلی قابل ارسال خودکار به ' . self::scope_brand( $scope ) . ' نیست.' );
		}
		$connection_id = absint( $scope['connectionId'] );
		if ( $connection_id <= 0 || ! class_exists( 'Mobo_Core_Connection_Context' ) ) {
			return new WP_Error( 'mobo_core_order_connection_context_missing', 'Order Source context is unavailable.' );
		}
		return Mobo_Core_Connection_Context::run(
			$connection_id,
			function () use ( $order, $context, $connection_id ) {
				$context = is_array( $context ) ? $context : array();
				$context['connectionId'] = $connection_id;
				return $this->submit_order_to_mobo_in_connection( $order, $context, $connection_id );
			}
		);
	}

	/** Execute the one-shot purchase while the owning Connection context is active. */
	/**
	 * Compare the server-owned route without relying on request-local Connection caches.
	 * Covers disable/delete/reprovision between remote cart preparation and Wallet.
	 * No raw credentials or route are written into order meta/diagnostic logs.
	 * This check narrows the race; it is not a transactional disable/HTTP barrier.
	 *
	 * @return string SHA-256 digest or empty string if the owner is not eligible.
	 */
	/**
	 * Shared-cart and admin-login HTTP must observe the same durable owner that
	 * populated their request-local URL/provider/cookie context. A disabled or
	 * reprovisioned Source cannot be silently replaced by Default. This is a
	 * pre-send fence, NOT a cross-process HTTP cancellation protocol.
	 * @return true|WP_Error
	 */
	private function fresh_checkout_route_preflight() {
		/* S1: a clone/staging copy or an un-reprovisioned domain move never talks to
		 * the Source (login, shared cart, checkout, Wallet, balance). Every outbound
		 * Source request passes through this fence, so it is the hard backstop for
		 * the entry-point holds below. */
		if ( class_exists( 'Mobo_Core_Clone_Guard' ) && Mobo_Core_Clone_Guard::is_purchase_blocked() ) {
			return Mobo_Core_Clone_Guard::blocked_error();
		}
		if ( ! class_exists( 'Mobo_Core_Connection_Repository' ) || ! Mobo_Core_Connection_Repository::table_exists() ) {
			return true; // Only for pre-Connection-table upgrade compatibility.
		}
		$id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		$fresh = $id > 0 ? Mobo_Core_Connection_Repository::get_by_id_fresh( $id ) : null;
		$cached = Mobo_Core_Connection_Repository::get_runtime_connection();
		$valid = $id > 0 && is_array( $fresh ) && is_array( $cached )
			&& absint( $cached['id'] ?? 0 ) === $id
			&& ! empty( $fresh['is_enabled'] )
			&& Mobo_Core_Connection_Repository::is_provisioned( $fresh );
		if ( $valid ) {
			foreach ( array( 'provider_key', 'source_key', 'source_site_url', 'api_base_url', 'connection_key', 'license_token', 'security_code', 'money_unit', 'money_fraction_digits', 'money_price_representation', 'money_contract_version' ) as $field ) {
				if ( ! hash_equals( (string) ( $cached[ $field ] ?? '' ), (string) ( $fresh[ $field ] ?? '' ) ) ) {
					$valid = false;
					break;
				}
			}
		}
		if ( $valid && '' !== $this->active_order_route_fingerprint ) {
			$valid = $id === absint( $this->active_order_route_connection_id ) && $this->active_order_route_is_current();
		}
		return $valid ? true : new WP_Error( 'mobo_core_order_connection_changed', 'Connection routing changed before the remote request; it was not sent.', array( 'requestMayHaveReachedServer' => false ) );
	}

	private function get_fresh_order_route_fingerprint( $connection_id ) {
		$connection_id = absint( $connection_id );
		if ( $connection_id <= 0 || ! class_exists( 'Mobo_Core_Connection_Repository' )
			|| ! method_exists( 'Mobo_Core_Connection_Repository', 'get_by_id_fresh' ) ) {
			return '';
		}
		$row = Mobo_Core_Connection_Repository::get_by_id_fresh( $connection_id );
		if ( ! is_array( $row ) || empty( $row['is_enabled'] )
			|| ! Mobo_Core_Connection_Repository::is_provisioned( $row ) ) {
			return '';
		}
		$parts = array( (string) $connection_id );
		foreach ( array( 'provider_key', 'source_key', 'source_site_url', 'api_base_url', 'connection_key', 'license_token', 'security_code', 'money_unit', 'money_fraction_digits', 'money_price_representation', 'money_contract_version' ) as $field ) {
			$parts[] = isset( $row[ $field ] ) ? (string) $row[ $field ] : '';
		}
		$encoded = wp_json_encode( $parts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $encoded ) && '' !== $encoded ? hash( 'sha256', $encoded ) : '';
	}

	/** Return true only while the current attempt still owns its original live route. */
	private function active_order_route_is_current() {
		$expected = (string) $this->active_order_route_fingerprint;
		$id = absint( $this->active_order_route_connection_id );
		if ( '' === $expected || $id <= 0 ) { return false; }
		$current = $this->get_fresh_order_route_fingerprint( $id );
		return '' !== $current && hash_equals( $expected, $current );
	}

	private function submit_order_to_mobo_in_connection( $order, $context, $expected_connection_id ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_invalid_order', 'Invalid WooCommerce order.' );
		}
		$expected_connection_id = absint( $expected_connection_id );
		$current_connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		if ( $expected_connection_id <= 0 || $current_connection_id !== $expected_connection_id ) {
			return new WP_Error( 'mobo_core_order_connection_context_mismatch', 'Order Source context does not match the active Connection.' );
		}

		$order_id = absint( $order->get_id() );
		if ( $this->clone_guard_blocks_purchase() ) {
			/* S1 entry fence for every purchase path (queue worker, admin retry, CLI). */
			$this->hold_order_for_clone_review( $order, 'submit_entry' );
			return new WP_Error( 'mobo_core_clone_guard_blocked', Mobo_Core_Clone_Guard::blocked_message(), array( 'requestMayHaveReachedServer' => false ) );
		}
		if ( $order_id <= 0 || ! class_exists( 'Mobo_Core_Lock' ) ) {
			return new WP_Error( 'mobo_core_order_submission_lock_unavailable', 'Per-order submission lock is unavailable.' );
		}

		$observed_status       = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
		$observed_attempted_at = absint( $order->get_meta( '_mobo_order_submit_attempted_at', true ) );
		$lock_name             = 'order_submission_' . $order_id;
		$lock_ttl              = max( 300, absint( apply_filters( 'mobo_core_order_submission_lock_ttl', 900, $order_id ) ) );
		$lock_token            = Mobo_Core_Lock::acquire( $lock_name, $lock_ttl );

		if ( false === $lock_token ) {
			return new WP_Error( 'mobo_core_order_submission_busy', 'Another request already owns this WooCommerce order submission.' );
		}

		$this->active_order_submission_lock_name  = $lock_name;
		$this->active_order_submission_lock_token = sanitize_text_field( (string) $lock_token );
		if ( class_exists( 'Mobo_Core_Shutdown_Guard' ) ) {
			/* #100: a fatal (time limit) releases the lease, so the stale quarantine and
			 * reconciliation do not wait for the lease TTL. */
			Mobo_Core_Shutdown_Guard::track_lock( $lock_name, (string) $lock_token );
		}
		$this->active_order_submission_lock_ttl   = $lock_ttl;

		try {
			/* Right after the lock, before any money / route check can write defer
			 * or failure meta: an order carrying purchase meta is never touched. */
			$early = wc_get_order( $order_id );
			if ( $early instanceof WC_Order && $this->order_was_already_sent_to_mobo( $early ) ) {
				/* A payment guard is cleared only when it belongs to this order's
				 * recorded purchase (same Mobo order) or the purchase is proven; a
				 * guard of an unproven / copied order is left for review. */
				$this->clear_payment_guard_if_owned( $early );
				return new WP_Error( 'mobo_core_order_submission_superseded', 'این سفارش داده‌ی خرید ' . self::source_brand( $expected_connection_id ) . ' دارد؛ هیچ خرید یا تغییری انجام نشد.', array( 'reason' => 'already_sent' ) );
			}
			if ( ! class_exists( 'Mobo_Core_Money_Policy' ) ) {
				return $this->fail_mobo_order_submission( $order, 'money_policy_unavailable', 'Monetary compatibility policy is unavailable; order was not sent.' );
			}
			$staged_no_send = defined( 'MOBO_CORE_PUBLISH_STAGED_NO_SEND' ) && MOBO_CORE_PUBLISH_STAGED_NO_SEND;
			/* Store the LOCAL observation without making any assertion about remote
			 * provisioning. The production execution MUST retain Source money and
			 * fresh-route gates; no staged PREPARED record may authorize sending. */
			if ( $staged_no_send ) {
				if ( ! $this->p17_local_owner_exists_for_no_send( $expected_connection_id ) ) {
					$this->p17_hold_no_send( $order, 'staged_local_connection_missing_or_disabled' );
					return self::p17_blocked( 'staged_local_owner_unavailable' );
				}
			} else {
				$money_compatibility = Mobo_Core_Money_Policy::assert_compatible( $expected_connection_id, true );
				if ( is_wp_error( $money_compatibility ) ) {
					/* Batch B item 6: a missing/unsigned money contract right after the
					 * update is "not provisioned yet": defer with backoff (the webhook
					 * queue does the same) until the Backend re-provisions. A real unit
					 * incompatibility stays a terminal failure for the administrator. */
					$money_status = method_exists( 'Mobo_Core_Money_Policy', 'compatibility_status' ) ? Mobo_Core_Money_Policy::compatibility_status( $expected_connection_id, true ) : array();
					if ( ! empty( $money_status['requiresReprovision'] ) ) {
						return $this->defer_mobo_order_submission( $order, 'money_contract_pending', 'قرارداد پولی اتصال هنوز از پنل ' . self::source_brand( $expected_connection_id ) . ' ارسال نشده است (بعد از به‌روزرسانی، اتصال باید دوباره Provision شود). خریدی انجام نشد؛ پس از دریافت آن، سفارش خودکار ارسال می‌شود.' );
					}
					return $this->fail_mobo_order_submission(
						$order,
						'money_contract_incompatible',
						$money_compatibility->get_error_message()
					);
				}
			}
			/* Immutable Woo order unit must match the local shop even for NO-SEND.
			 * Neither IRR/IRT exchange nor Source money claims are inferred here. */
			$order_unit = Mobo_Core_Money_Policy::normalize_unit( $order->get_currency() );
			if ( '' === $order_unit || $order_unit !== Mobo_Core_Money_Policy::store_unit() ) {
				if ( $staged_no_send ) {
					$this->p17_hold_no_send( $order, 'staged_order_currency_mismatch' );
					return self::p17_blocked( 'staged_order_currency_mismatch' );
				}
				return $this->fail_mobo_order_submission( $order, 'order_currency_mismatch', 'ارز ثبت‌شده روی سفارش با ارز فعلی فروشگاه یکسان نیست؛ خرید از ' . self::source_brand( $expected_connection_id ) . ' متوقف شد.' );
			}
			if ( ! $staged_no_send ) {
				$route_fingerprint = $this->get_fresh_order_route_fingerprint( $expected_connection_id );
				if ( '' === $route_fingerprint ) {
					/* No blind default-Source fallback and no remote side effects.
					 * Deferred WITH backoff (B2-8: the bare error kept the row due). */
					return $this->defer_mobo_order_submission( $order, 'connection_not_provisioned', 'اتصال این سفارش غیرفعال است یا هنوز Provision نشده است؛ خریدی انجام نشد و سفارش بعداً خودکار دوباره تلاش می‌شود.' );
				}
				$this->active_order_route_connection_id = $expected_connection_id;
				$this->active_order_route_fingerprint   = $route_fingerprint;
			}

			$fresh = wc_get_order( $order_id );
			if ( ! $fresh instanceof WC_Order ) {
				return new WP_Error( 'mobo_core_invalid_order', 'WooCommerce order disappeared before submission.' );
			}

			if ( $this->order_was_already_sent_to_mobo( $fresh ) ) {
				$this->clear_payment_guard_if_owned( $fresh );
				/* B2-10: a second runner must not report its own success (false
				 * review flag, duplicate "completed" status/e-mail). */
				return new WP_Error( 'mobo_core_order_submission_superseded', 'این سفارش هم‌زمان توسط اجرای دیگری در ' . self::source_brand( $expected_connection_id ) . ' ثبت شد.', array( 'reason' => 'already_sent' ) );
			}

			$fresh_status       = sanitize_key( (string) $fresh->get_meta( '_mobo_order_submit_status', true ) );
			$fresh_attempted_at = absint( $fresh->get_meta( '_mobo_order_submit_attempted_at', true ) );
			$explicit_admin_retry = 'admin_manual_retry' === sanitize_key( (string) ( isset( $context['trigger'] ) ? $context['trigger'] : '' ) );
			$verified_absent      = ! empty( $context['verifiedAbsentInMobo'] );
			$payment_guard        = $this->read_order_payment_guard( $order_id );

			/* A filesystem guard is the independent safety lane for the narrow case where
			 * Mobo may have handled Wallet Payment but WooCommerce could not persist the
			 * uncertain/success state because the database failed at the same boundary. */
			if ( is_array( $payment_guard ) && ! ( $explicit_admin_retry && $verified_absent ) ) {
				/* B2-8: record the state on the order (review flag, admin retry with
				 * "verified absent" available) instead of a silent, endless uncertain. */
				if ( 'uncertain' !== $fresh_status ) {
					return $this->mark_order_submission_uncertain( $fresh, 'payment_guard_present', 'یک قفل ایمنی پرداخت از تلاش قبلی (خارج از پایگاه داده) باقی مانده است؛ ممکن است پرداخت قبلاً انجام شده باشد. سفارش را در ' . self::source_brand( $expected_connection_id ) . ' بررسی کنید.' );
				}
				return new WP_Error( 'mobo_core_order_submission_uncertain', 'A previous payment attempt has a durable uncertainty guard and must be verified before retry.' );
			}

			/* Every entry point must honor recovery evidence, not just the queue
			 * consumer. Owning a new lease does not retire an older remote attempt. */
			$attempt_state = $this->get_order_submission_attempt_state( $fresh );
			if ( in_array( $attempt_state, array( 'uncertain', 'running_recent', 'running_stale' ), true ) && ! ( $explicit_admin_retry && $verified_absent ) ) {
				return new WP_Error( 'mobo_core_order_submission_uncertain', 'A previous submission attempt is running or uncertain and must be verified before retry.' );
			}

			/* A different request may have completed a failed/uncertain attempt between
			 * the caller reading the order and acquiring this per-order lease. Never let
			 * that stale caller become an implicit second retry. Explicit admin retry
			 * clears the attempt metadata before entering this wrapper, so its observed
			 * generation still matches the durable one. */
			if ( $fresh_attempted_at !== $observed_attempted_at || $fresh_status !== $observed_status ) {
				return new WP_Error( 'mobo_core_order_submission_superseded', 'The order submission state changed while this request was waiting; stale retry was suppressed.' );
			}

			if ( $explicit_admin_retry ) {
				$pending_remote_id = absint( $fresh->get_meta( '_mobo_order_pending_remote_id', true ) );
				if ( $pending_remote_id > 0 ) {
					return new WP_Error( 'mobo_core_order_submission_uncertain', 'A durable remote order ID exists; manual absence override cannot start a second Checkout.' );
				}
				if ( $verified_absent && ! $this->clear_order_payment_guard( $order_id ) ) {
					return new WP_Error( 'mobo_core_order_payment_guard_clear_failed', 'The durable payment uncertainty guard could not be cleared after verification.' );
				}
				if ( $verified_absent && ! $this->clear_order_remote_checkpoint( $fresh, true ) ) {
					return new WP_Error( 'mobo_core_order_remote_checkpoint_clear_failed', 'The remote-attempt checkpoint could not be retired after verified absence.' );
				}
				$fresh = wc_get_order( $order_id );
				if ( ! $fresh instanceof WC_Order ) { return new WP_Error( 'mobo_core_invalid_order', 'Order disappeared after retry checkpoint cleanup.' ); }

				/* Reset retry state only after this request owns the per-order lease. If an
				 * upgrade barrier or another worker owns the order, the previous durable
				 * failed/uncertain state must remain intact. */
				$fresh->delete_meta_data( '_mobo_order_submit_attempted' );
				$fresh->delete_meta_data( '_mobo_order_submit_attempted_at' );
				$fresh->delete_meta_data( '_mobo_order_submit_attempt_key' );
				$fresh->delete_meta_data( '_mobo_order_submit_queued' );
				$fresh->delete_meta_data( '_mobo_order_submit_queued_at' );
				$fresh->delete_meta_data( '_mobo_order_submit_context' );
				$fresh->delete_meta_data( '_mobo_order_submit_status' );
				$fresh->delete_meta_data( '_mobo_order_last_error_code' );
				$fresh->delete_meta_data( '_mobo_order_last_error' );
				$fresh->delete_meta_data( '_mobo_order_failed_at' );
				$fresh->delete_meta_data( '_mobo_order_uncertain_at' );
				if ( 'yes' === (string) $fresh->get_meta( '_mobo_order_clone_blocked', true ) ) {
					/* The administrator reviewed an S1 clone hold on the re-provisioned site. */
					$fresh->delete_meta_data( '_mobo_order_clone_blocked' );
					$fresh->delete_meta_data( '_mobo_order_requires_review' );
				}
				$this->clear_order_defer_backoff_meta( $fresh );
				$fresh->save();
			}

			return $this->submit_order_to_mobo_owned( $fresh, is_array( $context ) ? $context : array() );
		} finally {
			/* No route snapshot may survive this order's lease or bleed into the
			 * next order processed by the same validator instance. */
			$this->active_order_route_fingerprint = '';
			$this->active_order_route_connection_id = 0;
			Mobo_Core_Lock::release( $lock_name, $lock_token );
			if ( class_exists( 'Mobo_Core_Shutdown_Guard' ) ) {
				Mobo_Core_Shutdown_Guard::untrack_lock( $lock_name );
			}
			$this->active_order_submission_lock_name  = '';
			$this->active_order_submission_lock_token = '';
		}
	}

	private function submit_order_to_mobo_owned( $order, $context = array() ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_invalid_order', 'Invalid WooCommerce order.' );
		}

		$order_id = $order->get_id();
		if ( ! $this->order_status_allows_submission( $order ) ) {
			return new WP_Error( 'mobo_core_order_not_processing', 'Order is not processing.' );
		}
		$scope    = $this->get_order_mobo_item_scope( $order );

		if ( 'invalid' === sanitize_key( (string) ( isset( $scope['status'] ) ? $scope['status'] : '' ) ) ) {
			$this->mark_order_scope_invalid( $order, $scope, 'submit_guard' );
			return new WP_Error( 'mobo_core_order_scope_invalid', 'سفارش یک آیتم قدیمی با هویت نامشخص دارد؛ خرید ناقص در ' . $this->order_brand( $order ) . ' متوقف شد.' );
		}

		if ( ! $this->order_scope_has_mobo_items( $scope ) ) {
			$this->mark_order_as_not_mobo( $order, $scope, 'submit_guard' );
			return new WP_Error( 'mobo_core_order_not_mobo', 'این سفارش محصول ' . $this->order_brand( $order ) . ' ندارد.' );
		}
		if ( ! $this->order_scope_is_submittable( $scope ) ) {
			$this->mark_order_scope_unsubmittable( $order, $scope, 'submit_guard' );
			return new WP_Error( 'mobo_core_order_scope_not_submittable', 'این سفارش طبق سیاست فعلی قابل ارسال خودکار به ' . $this->order_brand( $order ) . ' نیست.' );
		}
		$current_connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		if ( $current_connection_id <= 0 || $current_connection_id !== absint( $scope['connectionId'] ) ) {
			return new WP_Error( 'mobo_core_order_connection_context_mismatch', 'Order Source context changed before remote submission.' );
		}

		/* Never buy automatically an order older than the per-Connection limit:
		 * it may already have been fulfilled by hand at the Source. Only an
		 * explicit administrator action (retry or "send" on the held notice)
		 * may submit it. */
		$trigger = sanitize_key( (string) ( is_array( $context ) && isset( $context['trigger'] ) ? $context['trigger'] : '' ) );
		/* B2-5: the DB-independent ledger proves this order was already bought
		 * (database restored from a backup). Never buy it again, not even manually. */
		$ledger_mobo_id = $this->ledger_mobo_order_id( absint( $order->get_id() ), $order );
		if ( $ledger_mobo_id > 0 ) {
			return $this->mark_order_submission_uncertain(
				$order,
				'already_bought_per_ledger',
				'طبق دفتر خرید خارج از پایگاه داده، این سفارش قبلاً در ' . $this->order_brand( $order ) . ' خریده شده است (Mobo Order ID: ' . $ledger_mobo_id . '). احتمالاً پایگاه داده از نسخه پشتیبان بازگردانی شده است؛ خرید دوباره انجام نشد.',
				array( 'moboOrderId' => $ledger_mobo_id )
			);
		}
		/* B2-3: a (partly) refunded order is never bought automatically; the
		 * administrator decides (a manual retry buys the net quantity). */
		if ( 'admin_manual_retry' !== $trigger && method_exists( $order, 'get_total_refunded' ) && (float) $order->get_total_refunded() > 0 ) {
			$order->update_meta_data( '_mobo_order_submit_status', 'held_refunded' );
			$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
			$order->update_meta_data( '_mobo_order_last_error_code', 'order_refunded' );
			$order->update_meta_data( '_mobo_order_last_error', 'بخشی از سفارش مسترد شده است؛ خرید خودکار انجام نشد.' );
			$order->save();
			$order->add_order_note( 'بخشی از این سفارش در ووکامرس مسترد شده است؛ خرید خودکار از ' . $this->order_brand( $order ) . ' انجام نشد. پس از بررسی، با «ارسال به ' . $this->order_brand( $order ) . '» فقط تعداد باقی‌مانده (بعد از استرداد) خریده می‌شود.' );
			return new WP_Error( 'mobo_core_order_submission_stale_hold', 'سفارش مسترد شده و برای بررسی مدیر نگه داشته شد.' );
		}
		if ( 'admin_manual_retry' !== $trigger && $this->order_exceeds_auto_submit_age( $order ) ) {
			$this->hold_stale_order( $order, 'max_age', $trigger );
			return new WP_Error( 'mobo_core_order_submission_stale_hold', 'سفارش از حد سن ارسال خودکار قدیمی‌تر است و برای تأیید مدیر نگه داشته شد.' );
		}

		$attempted_at = time();
		$attempt_key = $this->generate_order_submission_attempt_key( $order_id );
		$order->update_meta_data( '_mobo_order_submit_attempted', 'yes' );
		$order->update_meta_data( '_mobo_order_submit_attempted_at', $attempted_at );
		$order->update_meta_data( '_mobo_order_submit_attempt_key', $attempt_key );
		$order->update_meta_data( '_mobo_order_submit_status', 'running' );
		if ( 'mixed' === sanitize_key( (string) ( $scope['status'] ?? '' ) ) && absint( $scope['mixedShippingId'] ?? 0 ) > 0 ) {
			$order->update_meta_data( self::ORDER_META_MIXED_SHIPPING_ID, absint( $scope['mixedShippingId'] ) );
		}
		$order->delete_meta_data( '_mobo_order_last_error' );
		$saved_id = absint( $order->save() );
		if ( $saved_id <= 0 ) {
			return new WP_Error( 'mobo_core_order_submission_state_persist_failed', 'Order submission was not started because the local running state could not be persisted.' );
		}

		/* This is the safety boundary before any Mobo side effect. A database failure
		 * must never let Cart/Checkout/Wallet Payment start without durable local
		 * evidence that the WooCommerce order already owns an in-flight attempt. */
		$durable_order = wc_get_order( $saved_id );
		if ( ! $durable_order instanceof WC_Order
			|| 'yes' !== (string) $durable_order->get_meta( '_mobo_order_submit_attempted', true )
			|| 'running' !== sanitize_key( (string) $durable_order->get_meta( '_mobo_order_submit_status', true ) )
			|| absint( $durable_order->get_meta( '_mobo_order_submit_attempted_at', true ) ) !== $attempted_at
			|| ! hash_equals( $attempt_key, sanitize_text_field( (string) $durable_order->get_meta( '_mobo_order_submit_attempt_key', true ) ) )
		) {
			return new WP_Error( 'mobo_core_order_submission_state_persist_failed', 'Order submission was not started because the durable running checkpoint could not be verified.' );
		}
		$order = $durable_order;
		$this->start_purchase_budget();

		$this->append_order_log( $order, 'order_submission_start', array( 'orderId' => $order_id, 'context' => $context ) );

		$errors = array();
		$items  = $this->build_order_items_payload( $order, $errors );

		if ( empty( $items ) && empty( $errors ) ) {
			$errors[] = 'سفارش هیچ آیتم قابل ارسال به ' . $this->order_brand( $order ) . ' ندارد.';
		}

		if ( empty( $errors ) ) {
			$aggregate_errors = array();
			$items = $this->aggregate_mobo_items_by_variant( $items, $aggregate_errors );
			if ( ! empty( $aggregate_errors ) ) {
				$errors = array_merge( $errors, $aggregate_errors );
			}
		}

		/* Mapping audit 1: never buy a variant different from the one the customer
		 * chose (variation attributes changed after the order, or an "Any" key left
		 * by an attribute structure change). Applies to a manual retry too. */
		if ( empty( $errors ) ) {
			foreach ( $order->get_items( 'line_item' ) as $variant_line ) {
				if ( ! $this->is_mobo_order_line( $variant_line ) ) {
					continue;
				}
				$variant_reason = $this->order_line_variant_mismatch( $variant_line );
				if ( '' === $variant_reason ) {
					continue;
				}
				$failed = $this->fail_mobo_order_submission( $order, 'variant_attribute_mismatch', 'تنوع (variation) یک قلم این سفارش دیگر با گزینه‌ای که مشتری انتخاب کرده یکسان نیست (' . $variant_reason . ')؛ خریدی از ' . $this->order_brand( $order ) . ' انجام نشد.' );
				$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
				$order->save();
				$order->add_order_note( 'ویژگی‌های تنوع یکی از اقلام این سفارش بعد از ثبت سفارش تغییر کرده یا مبهم («هر») شده است (' . $variant_reason . '). برای جلوگیری از خرید کالای اشتباه، خرید خودکار از ' . $this->order_brand( $order ) . ' انجام نشد؛ تنوع محصول را بررسی و سپس «ارسال مجدد به ' . $this->order_brand( $order ) . '» را بزنید یا سفارش را دستی در ' . $this->order_brand( $order ) . ' ثبت کنید.' );
				$this->report_order_problem( $order, 'variant_attribute_mismatch', 'error', 'تنوع یک قلم سفارش با انتخاب مشتری یکسان نیست؛ خرید خودکار متوقف شد', 'Variation attributes differ from the customer choice: ' . $variant_reason, array( 'reason' => $variant_reason, 'variationId' => method_exists( $variant_line, 'get_variation_id' ) ? absint( $variant_line->get_variation_id() ) : 0 ) );
				return $failed;
			}
		}

		if ( ! empty( $errors ) ) {
			$error_code = 'local_validation_failed';
			foreach ( $errors as $error_text ) {
				if ( false !== strpos( (string) $error_text, 'محصول خود فروشگاه است و اجازه ارسال جزئی' ) ) {
					$error_code = 'non_mobo_items_in_order';
					break;
				}
			}
			if ( 'local_validation_failed' === $error_code ) {
				foreach ( $errors as $error_text ) {
					if ( preg_match( '/product_guid|variant_guid|portal_variant_id/', (string) $error_text ) ) {
						$error_code = self::IDENTITY_INCOMPLETE_CODE;
						break;
					}
				}
			}

			$failed = $this->fail_mobo_order_submission( $order, $error_code, implode( ' | ', $errors ) );
			if ( self::IDENTITY_INCOMPLETE_CODE === $error_code ) {
				/* No remote call happened. Held for review; the recovery sweep re-sends
				 * it once a later product sync completes the Source identity. */
				$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
				$order->save();
				$brand = $this->order_brand( $order );
				$order->add_order_note( 'شناسه ' . $brand . ' یک یا چند قلم هنوز همگام نشده است. خریدی انجام نشد'
					. ( $this->identity_incomplete_retry_seconds_left( $order ) > 0
						? '؛ پس از همگام‌سازی محصول، سفارش خودکار دوباره ارسال می‌شود، یا می‌توانید «ارسال مجدد به ' . $brand . '» را بزنید.'
						: ' و تلاش خودکار دیگری برای این سفارش انجام نمی‌شود؛ پس از همگام‌سازی محصول «ارسال مجدد به ' . $brand . '» را بزنید.' ) );
			}
			return $failed;
		}

		/* INTEGRATION-04: the staged path must freeze a strictly local order
		 * intent BEFORE any remote Location Resolver, cart or Provider access.
		 * This is NOT a Source-verified business quote or a send authorization. */
		if ( defined( 'MOBO_CORE_PUBLISH_STAGED_NO_SEND' ) && MOBO_CORE_PUBLISH_STAGED_NO_SEND ) {
			$local_fingerprint = $this->p17_local_intent_fingerprint( $order, $scope, $items );
			if ( is_wp_error( $local_fingerprint ) ) {
				$this->p17_hold_no_send( $order, 'staged_local_intent_unverifiable' );
				return self::p17_blocked( 'local_intent_unverifiable' );
			}
			return $this->p17_prepare_outbox_no_send( $order, $scope, array( 'fingerprint' => $local_fingerprint ) );
		}

		/*
		 * Resolve and validate the checkout contact before touching the shared Mobo
		 * session/cart. Local mapping errors must fail without remote side effects.
		 */
		$contact_preflight = $this->build_mobo_order_contact_payload( $order );
		if ( is_wp_error( $contact_preflight ) ) {
			$this->append_order_log( $order, 'order_submission_address_preflight_failed', array(
				'code'    => $contact_preflight->get_error_code(),
				'message' => $contact_preflight->get_error_message(),
				'data'    => $contact_preflight->get_error_data(),
			) );
			$error_data = $contact_preflight->get_error_data();
			if ( is_array( $error_data ) && ! empty( $error_data['resolverError'] ) ) {
				/* Mapping audit 2: the central resolver gave no explicit resolved/pending
				 * answer (401/403 licence, 404/405, any HTTP or transport error). Nothing
				 * was sent to the Source: defer with backoff, never fail the paid order. */
				$this->record_location_resolver_problem( $contact_preflight );
				return $this->defer_mobo_order_submission( $order, 'location_resolver_unavailable', 'سرویس مرکزی تطبیق آدرس پاسخ قابل استفاده نداد (' . sanitize_key( (string) $contact_preflight->get_error_code() ) . ')؛ هیچ درخواستی به منبع ارسال نشد و سفارش بعداً خودکار دوباره امتحان می‌شود.', array( 'remoteSideEffectsStarted' => false ) );
			}
			if ( is_array( $error_data ) && 'defer' === sanitize_key( (string) ( $error_data['action'] ?? '' ) ) ) {
				/* Mapping audit 4: visible to the Backend per order, not only locally. */
				$numeric = 'numeric_city_unknown' === sanitize_key( (string) ( $error_data['reason'] ?? '' ) );
				$this->report_order_problem(
					$order,
					$numeric ? 'location_numeric_city_unknown' : 'location_resolution_pending',
					'warn',
					$numeric ? 'شهر سفارش به‌صورت کد عددی نامعلوم ذخیره شده؛ خرید تا اصلاح آدرس منتظر می‌ماند' : 'آدرس سفارش هنوز در Resolver مرکزی تعیین تکلیف نشده؛ خرید منتظر می‌ماند',
					sanitize_text_field( $contact_preflight->get_error_message() ),
					array( 'reason' => sanitize_key( (string) ( $error_data['reason'] ?? '' ) ), 'backendStatus' => sanitize_key( (string) ( $error_data['backendStatus'] ?? '' ) ) )
				);
				/* Coverage audit 5 (owner rule: never block sales; hold and report): an
				 * explicit "pending" answer or an unprovable numeric city holds the paid
				 * order for the administrator; once the Backend resolves / approves the
				 * address it becomes "ready to send" (one-click Send). Other deferrals
				 * (incomplete Backend identity, integration missing) keep the backoff. */
				if ( $numeric || 'pending' === sanitize_key( (string) ( $error_data['backendStatus'] ?? '' ) ) || 'mobo_core_location_resolution_pending' === $contact_preflight->get_error_code() ) {
					return $this->hold_address_pending( $order, $contact_preflight );
				}
				return $this->defer_mobo_order_submission( $order, 'location_resolution_pending', $contact_preflight->get_error_message(), array( 'remoteSideEffectsStarted' => false ) );
			}
			/* B2-1 (found live): the location resolver / Backend being unreachable
			 * (transport error, 5xx, 408/429, network backoff) is an outage, not a bad
			 * address: defer with backoff. No Source call has happened yet. */
			if ( $this->preflight_error_is_outage( $contact_preflight ) ) {
				return $this->defer_mobo_order_submission( $order, 'location_service_unavailable', 'سرویس تطبیق آدرس در دسترس نبود: ' . $contact_preflight->get_error_code(), array( 'remoteSideEffectsStarted' => false ) );
			}
			return $this->fail_mobo_order_submission( $order, 'checkout_payload_failed', $contact_preflight->get_error_message() );
		}

		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			Mobo_Core_Problem_Report::resolve( 'location_resolver_unavailable', 'location_resolver' );
		}
		$address_fingerprint = $this->order_address_fingerprint( $order );

		/* Owner decision 2026-11-22 (sell and hold): checkout no longer refuses an
		 * unmapped shipping method; the paid order is held here, before any Source
		 * call, and re-queued automatically once the mapping exists. */
		$shipping_hold = $this->hold_if_shipping_method_unmapped( $order );
		if ( true !== $shipping_hold ) {
			return $shipping_hold;
		}

		if ( ! $this->provider_uses_replace_cart_sync() ) {
			return $this->fail_mobo_order_submission( $order, 'provider_cart_strategy_unsupported', 'The active Source provider does not support deterministic replace/rebuild cart synchronization.' );
		}

		$business_snapshot = $this->build_order_submission_business_snapshot( $order, $items, $contact_preflight );
		if ( is_wp_error( $business_snapshot ) ) {
			return $this->fail_mobo_order_submission( $order, 'business_snapshot_failed', $business_snapshot->get_error_message() );
		}

		/* Operational candidate: continue into the existing guarded submission lifecycle. */

		$lock = $this->acquire_mobo_cart_lock( 'order_submission_' . $order_id );
		if ( is_wp_error( $lock ) ) {
			if ( in_array( $lock->get_error_code(), array( 'mobo_core_shared_cart_locked', 'mobo_core_shared_cart_upgrade_barrier' ), true ) ) {
				return $this->defer_mobo_order_submission( $order, 'cart_lock_busy', $lock->get_error_message(), array( 'remoteSideEffectsStarted' => false ) );
			}
			return $this->defer_mobo_order_submission( $order, 'cart_lock_busy', 'سبد مشترک ' . $this->order_brand( $order ) . ' در حال استفاده بود: ' . $lock->get_error_code() );
		}

		try {
			/*
			 * Order submission must always start from a fresh authenticated Mobo
			 * session. A stale option-backed userauth may still allow guest cart
			 * operations, but /cart/checkout rejects it with HTTP 400 and the
			 * Persian "please sign in" message. Force login here so the shared
			 * cart is rebuilt under the authenticated account before checkout.
			 */
			$auth = $this->ensure_mobo_authenticated( true );
			if ( is_wp_error( $auth ) ) {
				return $this->defer_mobo_order_submission( $order, 'login_failed', 'ورود به حساب ' . $this->order_brand( $order ) . ' انجام نشد: ' . $auth->get_error_code() );
			}
			$this->append_order_log( $order, 'order_submission_login_success', array( 'cookieJar' => $this->mask_cookie_jar( $this->get_mobo_cookie_jar() ) ) );

			$clear = $this->clear_shared_mobo_cart();
			if ( is_wp_error( $clear ) ) {
				return $this->defer_mobo_order_submission( $order, 'cart_clear_failed', 'پاک‌سازی سبد ' . $this->order_brand( $order ) . ' انجام نشد: ' . $clear->get_error_code() );
			}

			foreach ( $items as $item ) {
				$portal_variant_id = isset( $item['portalVariantId'] ) ? absint( $item['portalVariantId'] ) : 0;
				$quantity          = isset( $item['quantity'] ) ? (float) $item['quantity'] : 0;
				$name              = isset( $item['name'] ) ? sanitize_text_field( (string) $item['name'] ) : 'محصول';

				$response  = $this->add_mobo_cart_item_by_variant( $portal_variant_id, $quantity, $order );
				if ( $this->is_auth_error_response( $response ) ) {
					$this->shared_mobo_cart_rebuild_ready = false;
					return $this->defer_mobo_order_submission(
						$order,
						'cart_rebuild_auth_changed',
						'Mobo authentication changed during cart rebuild; the complete Clear -> Add All sequence will be restarted before any checkout/payment step.',
						array( 'remoteSideEffectsStarted' => true, 'portalVariantId' => $portal_variant_id )
					);
				}
				$add_check = $this->validate_mobo_cart_add_response( $response, $portal_variant_id, $name );

				if ( is_wp_error( $add_check ) ) {
					/* Only an explicit Source answer is terminal; transport/5xx/unreadable defers. */
					if ( ! in_array( $add_check->get_error_code(), array( 'mobo_core_mobo_cart_item_unavailable', 'mobo_core_mobo_cart_add_rejected', 'mobo_core_mobo_cart_add_variant_mismatch', 'mobo_core_mobo_cart_add_invalid_variant_id' ), true ) ) {
						return $this->defer_mobo_order_submission( $order, 'cart_add_transport', 'افزودن کالا به سبد ' . $this->order_brand( $order ) . ' انجام نشد: ' . $add_check->get_error_code() );
					}
					return $this->fail_mobo_order_submission( $order, 'cart_add_failed', $add_check->get_error_message() );
				}
			}

			/* Provider storefront cart flow may require refresh with update=true. */
			$snapshot = $this->get_mobo_cart_snapshot_json( true );
			if ( $this->is_auth_error_response( $snapshot ) ) {
				$this->shared_mobo_cart_rebuild_ready = false;
				return $this->defer_mobo_order_submission(
					$order,
					'cart_rebuild_verify_auth_changed',
					'Mobo authentication changed before final cart verification; the complete Clear -> Add All sequence will be restarted.',
					array( 'remoteSideEffectsStarted' => true )
				);
			}
			if ( is_wp_error( $snapshot ) ) {
				return $this->defer_mobo_order_submission( $order, 'cart_snapshot_failed', 'خواندن سبد ' . $this->order_brand( $order ) . ' انجام نشد: ' . $snapshot->get_error_code() );
			}

			$compare_errors = $this->compare_mobo_snapshot_with_items( $snapshot, $items );
			if ( ! empty( $compare_errors ) ) {
				/* G11: extra/missing rows on a shared Source account are a race with
				 * another site, not a bad order: defer (bounded) and rebuild the whole
				 * cart (Clear -> Add All) on the next attempt. No Checkout was sent. */
				$race_reason = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_defer_reason', true ) );
				$race_defers = 'shared_cart_race' === $race_reason ? absint( $order->get_meta( '_mobo_order_submit_defer_count', true ) ) : 0;
				if ( $this->last_compare_is_shared_cart_race() ) {
					$this->shared_mobo_cart_rebuild_ready = false;
					if ( 'shared_cart_race_persistent' !== $race_reason && $race_defers < self::SHARED_CART_RACE_MAX_DEFERS ) {
						return $this->defer_mobo_order_submission( $order, 'shared_cart_race', 'سبد مشترک ' . $this->order_brand( $order ) . ' هم‌زمان تغییر کرد (احتمالاً فروشگاه دیگری روی همین حساب ' . $this->order_brand( $order ) . ')؛ سبد از نو ساخته و دوباره امتحان می‌شود. ' . implode( ' | ', $compare_errors ), array( 'remoteSideEffectsStarted' => true, 'kinds' => array_values( array_unique( $this->last_compare_kinds ) ) ) );
					}
					/* Round 3 item 1: the race budget is spent. Never "failed" (that tells
					 * the merchant to act, and a later revival could buy twice): keep
					 * deferring with a long backoff (the 48 h age limit still applies)
					 * and report a problem once. */
					if ( 'shared_cart_race_persistent' !== $race_reason ) {
						$this->report_order_problem( $order, 'order_cart_race_persistent', 'warn', 'سبد مشترک ' . $this->order_brand( $order ) . ' مدام توسط فروشگاه دیگری روی همین حساب تغییر می‌کند؛ خرید این سفارش با فاصله طولانی دوباره امتحان می‌شود', 'Shared Source cart keeps changing (race budget spent); long backoff.', array( 'kinds' => array_values( array_unique( $this->last_compare_kinds ) ) ) );
					}
					return $this->defer_mobo_order_submission( $order, 'shared_cart_race_persistent', 'سبد مشترک ' . $this->order_brand( $order ) . ' مدام توسط فروشگاه دیگری روی همین حساب ' . $this->order_brand( $order ) . ' تغییر می‌کند؛ سفارشی ساخته نشد و خرید با فاصله طولانی‌تر دوباره امتحان می‌شود.', array( 'remoteSideEffectsStarted' => true, 'minDelaySeconds' => self::CART_RACE_LONG_DELAY_SECONDS ) );
				}
				/* A deterministic mismatch (status, bounds, quantity short) goes to review. */
				return $this->fail_mobo_order_submission( $order, 'cart_compare_failed', implode( ' | ', $compare_errors ) );
			}
			/* The final authoritative snapshot seals this Clear -> Add All rebuild. */
			$this->shared_mobo_cart_rebuild_ready = false;

			/* Per-line, per-unit Source price guard. Stops BEFORE Checkout creates a
			 * remote order and long before Wallet; shipping is never compared. */
			$price_guard = $this->enforce_source_price_match_before_checkout( $order, $snapshot, $context );
			if ( true !== $price_guard ) {
				return $price_guard;
			}

			/* B2-7: never create a remote order the Wallet cannot pay (paid=false after
			 * Checkout was a dead end). Read-only; defers only when clearly short. */
			$balance_check = $this->wallet_balance_shortfall( $snapshot );
			$this->append_order_log( $order, 'wallet_balance_precheck', $balance_check );
			$this->report_wallet_balance_check( $balance_check );
			if ( ! empty( $balance_check['short'] ) ) {
				return $this->defer_mobo_order_submission( $order, 'wallet_balance_insufficient', 'موجودی کیف پول ' . $this->order_brand( $order ) . ' برای این سفارش کافی نیست؛ سفارشی در ' . $this->order_brand( $order ) . ' ساخته نشد و پس از شارژ کیف پول خودکار دوباره امتحان می‌شود.' );
			}

			/* G13: never start the irreversible Checkout without time to finish it. */
			$purchase_remaining = $this->purchase_seconds_remaining();
			if ( $purchase_remaining < self::PRE_CHECKOUT_MIN_SECONDS ) {
				$this->shared_mobo_cart_rebuild_ready = false;
				$budget_defers = 'purchase_time_budget_low' === sanitize_key( (string) $order->get_meta( '_mobo_order_submit_defer_reason', true ) ) ? absint( $order->get_meta( '_mobo_order_submit_defer_count', true ) ) : 0;
				if ( $budget_defers + 1 === self::BUDGET_STARVED_REPORT_AFTER ) {
					/* Round 3 item 5: repeated starvation is reported once, not silent. */
					$this->report_order_problem( $order, 'order_purchase_budget_starved', 'warn', 'زمان درخواست‌ها برای ثبت امن این سفارش در ' . $this->order_brand( $order ) . ' چند بار پشت سر هم کافی نبود', 'Purchase deferred repeatedly: not enough request time before Checkout.', array( 'deferrals' => $budget_defers + 1, 'remainingSeconds' => max( 0, (int) floor( $purchase_remaining ) ) ) );
				}
				return $this->defer_mobo_order_submission( $order, 'purchase_time_budget_low', sprintf( 'زمان باقی‌مانده این درخواست برای ثبت امن سفارش کافی نبود (%1$d ثانیه)؛ سفارشی در %2$s ساخته نشد و در درخواست بعدی دوباره امتحان می‌شود.', max( 0, (int) floor( $purchase_remaining ) ), $this->order_brand( $order ) ), array( 'remoteSideEffectsStarted' => true ) );
			}

			$checkout_payload = $this->build_mobo_checkout_payload( $order, $snapshot, $contact_preflight );
			if ( is_wp_error( $checkout_payload ) ) {
				return $this->fail_mobo_order_submission( $order, 'checkout_payload_failed', $checkout_payload->get_error_message() );
			}

			$token = isset( $checkout_payload['token'] ) && is_scalar( $checkout_payload['token'] ) ? $this->parse_mobo_cart_token( $checkout_payload['token'] ) : '';
			if ( '' === $token ) {
				return $this->fail_mobo_order_submission( $order, 'checkout_token_missing', 'Mobo checkout token is missing.' );
			}
			$business_fingerprint = isset( $business_snapshot['fingerprint'] ) ? sanitize_text_field( (string) $business_snapshot['fingerprint'] ) : '';
			if ( ! $this->persist_order_remote_checkpoint( $order, 'checkout_prepared', $token, 0, 0, $business_fingerprint ) ) {
				return $this->fail_mobo_order_submission( $order, 'checkout_checkpoint_persist_failed', 'Checkout was not sent because the durable remote-attempt checkpoint could not be verified.' );
			}

			/* G11: no automatic re-login + resend for Checkout. On a shared Source
			 * account the re-logged session may hold another site's cart. */
			$checkout = $this->order_mobo_request( $order, 'POST', $this->get_provider_endpoint( 'cart_checkout' ), $checkout_payload, 'cart_checkout', false );
			$checkout_needs_positive_reconcile = false;
			if ( is_wp_error( $checkout ) && 'mobo_core_order_auth_required' === $checkout->get_error_code() ) {
				/* The Source answered with a login prompt: Checkout was not processed
				 * (the same reading the old auth retry relied on). Rebuild from scratch. */
				$this->clear_order_remote_checkpoint( $order, false );
				$this->shared_mobo_cart_rebuild_ready = false;
				return $this->defer_mobo_order_submission( $order, 'checkout_auth_changed', 'نشست ' . $this->order_brand( $order ) . ' هنگام ثبت سفارش منقضی یا عوض شد؛ سفارشی در ' . $this->order_brand( $order ) . ' ساخته نشد و سبد از نو ساخته و دوباره امتحان می‌شود.', array( 'remoteSideEffectsStarted' => true ) );
			}
			if ( is_wp_error( $checkout ) ) {
				if ( ! $this->order_request_error_is_ambiguous( $checkout ) ) {
					$this->clear_order_remote_checkpoint( $order, false );
					return $this->defer_or_fail_rejected_checkout( $order, 'checkout_failed', $checkout->get_error_message() );
				}
				$checkout_needs_positive_reconcile = true;
			}

			if ( ! is_wp_error( $checkout ) ) {
				$checkout_code = absint( wp_remote_retrieve_response_code( $checkout ) );
				if ( 200 !== $checkout_code ) {
					$checkout_needs_positive_reconcile = true;
				}

				/* Preserve historical empty-200 compatibility. Malformed non-empty 2xx is
				 * ambiguous because Checkout may already have created the remote order. */
				$checkout_raw = trim( (string) wp_remote_retrieve_body( $checkout ) );
				if ( '' !== $checkout_raw ) {
					$checkout_json = json_decode( $checkout_raw, true );
					if ( ! is_array( $checkout_json ) ) {
						$checkout_needs_positive_reconcile = true;
					} elseif ( array_key_exists( 'success', $checkout_json ) && ! $this->to_bool( $checkout_json['success'] ) ) {
						$message = $this->first_non_empty_scalar( array(
							isset( $checkout_json['description'] ) ? $checkout_json['description'] : '',
							isset( $checkout_json['message'] ) ? $checkout_json['message'] : '',
							'Mobo checkout explicitly rejected the order.',
						) );
						$this->clear_order_remote_checkpoint( $order, false );
						return $this->defer_or_fail_rejected_checkout( $order, 'checkout_not_success', sanitize_text_field( $message ) );
					}
				}
			}

			$details_json = $checkout_needs_positive_reconcile
				? $this->positive_reconcile_read( function () use ( $order, $token ) { return $this->get_mobo_order_details( $order, $token ); } )
				: $this->get_mobo_order_details( $order, $token );
			if ( is_wp_error( $details_json ) ) {
				return $this->mark_order_submission_uncertain(
					$order,
					$checkout_needs_positive_reconcile ? 'checkout_result_uncertain' : 'checkout_committed_details_unavailable',
					'Checkout may have created a remote order, but its durable identity could not be positively reconciled. Automatic resubmission is blocked.',
					array( 'remoteStage' => 'checkout', 'tokenSha256' => hash( 'sha256', $token ) )
				);
			}

			$details = isset( $details_json['details'] ) && is_array( $details_json['details'] ) ? $details_json['details'] : array();
			$details_mobo_order_id = array_key_exists( 'id', $details ) ? $this->parse_positive_integer_id( $details['id'] ) : 0;
			if ( empty( $details ) || $details_mobo_order_id <= 0 ) {
				return $this->mark_order_submission_uncertain(
					$order,
					'checkout_reconciliation_inconclusive',
					'Checkout returned or may have returned successfully, but Details did not positively expose a remote order ID. Automatic replay is blocked.',
					array( 'remoteStage' => 'checkout', 'tokenSha256' => hash( 'sha256', $token ) )
				);
			}
			if ( ! $this->persist_order_remote_checkpoint( $order, 'remote_order_known', $token, $details_mobo_order_id, 0, $business_fingerprint ) ) {
				return $this->mark_order_submission_uncertain( $order, 'remote_order_checkpoint_failed', 'A remote Mobo order exists, but its identity could not be committed locally. Automatic replay is blocked.', array( 'moboOrderId' => $details_mobo_order_id ) );
			}
			if ( $checkout_needs_positive_reconcile ) {
				$this->append_order_log( $order, 'checkout_positive_reconciliation', array( 'moboOrderId' => $details_mobo_order_id ) );
			}

			$shippings_json = $this->get_mobo_order_shippings( $order, $token );
			if ( is_wp_error( $shippings_json ) ) {
				return $this->mark_order_submission_uncertain( $order, 'remote_order_shipping_options_unavailable', 'The remote order exists but shipping options could not be retrieved. Automatic replay from Checkout is blocked.', array( 'moboOrderId' => $details_mobo_order_id ) );
			}

			$shipping_id = $this->resolve_mobo_shipping_id( $order, $shippings_json );
			if ( is_wp_error( $shipping_id ) ) {
				return $this->mark_order_submission_uncertain( $order, 'remote_order_shipping_resolution_failed', 'The remote order exists but its shipping method could not be resolved safely. Automatic replay from Checkout is blocked.', array( 'moboOrderId' => $details_mobo_order_id ) );
			}

			$shipping_payload = $this->build_mobo_order_stage_payload( $details, $shipping_id, 'wallet', null );
			$shipping = $this->order_mobo_request( $order, 'POST', $this->get_provider_endpoint( 'cart_shipping' ), $shipping_payload, 'cart_shipping' );
			if ( is_wp_error( $shipping ) ) {
				return $this->mark_order_submission_uncertain( $order, 'remote_order_shipping_request_uncertain', 'The remote order already exists, but the Shipping mutation was not positively acknowledged. Automatic Checkout replay is blocked.', array( 'moboOrderId' => $details_mobo_order_id ) );
			}

			$shipping_json = $this->decode_mobo_response_json( $shipping );
			if ( is_wp_error( $shipping_json ) ) {
				return $this->mark_order_submission_uncertain( $order, 'remote_order_shipping_response_unreadable', 'The remote order already exists and Shipping returned an unreadable response. Automatic Checkout replay is blocked.', array( 'moboOrderId' => $details_mobo_order_id ) );
			}
			if ( isset( $shipping_json['success'] ) && ! $this->to_bool( $shipping_json['success'] ) ) {
				return $this->mark_order_submission_uncertain( $order, 'remote_order_shipping_rejected', isset( $shipping_json['description'] ) ? sanitize_text_field( (string) $shipping_json['description'] ) : 'The remote order exists but Shipping was rejected; automatic Checkout replay is blocked.', array( 'moboOrderId' => $details_mobo_order_id ) );
			}

			$payment_details = isset( $shipping_json['details'] ) && is_array( $shipping_json['details'] ) ? $shipping_json['details'] : $details;
			$details_mobo_order_id = array_key_exists( 'id', $details ) ? $this->parse_positive_integer_id( $details['id'] ) : 0;
			$shipping_mobo_order_id = array_key_exists( 'id', $payment_details ) ? $this->parse_positive_integer_id( $payment_details['id'] ) : 0;
			if ( $details_mobo_order_id > 0 && $shipping_mobo_order_id > 0 && $details_mobo_order_id !== $shipping_mobo_order_id ) {
				return $this->mark_order_submission_uncertain( $order, 'mobo_order_id_changed_before_payment', 'Remote order identity changed between Details and Shipping. Wallet was not started and automatic Checkout replay is blocked.', array( 'detailsMoboOrderId' => $details_mobo_order_id, 'shippingMoboOrderId' => $shipping_mobo_order_id ) );
			}
			$pre_payment_mobo_order_id = $shipping_mobo_order_id > 0 ? $shipping_mobo_order_id : $details_mobo_order_id;
			if ( $pre_payment_mobo_order_id <= 0 ) {
				return $this->mark_order_submission_uncertain( $order, 'mobo_order_id_missing_before_payment', 'A remote Checkout exists but its order ID is not provable before Wallet. Automatic replay is blocked.' );
			}
			if ( ! $this->persist_order_remote_checkpoint( $order, 'shipping_applied', $token, $pre_payment_mobo_order_id, $shipping_id, $business_fingerprint ) ) {
				return $this->mark_order_submission_uncertain( $order, 'pre_payment_checkpoint_failed', 'The remote order exists, but its pre-payment checkpoint could not be persisted. Wallet was not sent and automatic Checkout replay is blocked.', array( 'moboOrderId' => $pre_payment_mobo_order_id ) );
			}

			/* Re-read the WooCommerce order at the last reversible boundary. An admin,
			 * payment callback, stock plugin, or customer-side workflow may have changed
			 * status/items/address/shipping while the remote cart was being prepared. */
			$final_guard = $this->validate_order_before_wallet_payment( $order_id, $business_snapshot, $shipping_id, $shippings_json, $contact_preflight, $address_fingerprint );
			if ( is_wp_error( $final_guard ) ) {
				/* A remote order already exists. Even though Wallet has not started,
				 * rebuilding Checkout on a later automatic attempt could create a second
				 * remote order. Quarantine the attempt instead of returning retryable. */
				return $this->mark_order_submission_uncertain(
					$order,
					$final_guard->get_error_code(),
					$final_guard->get_error_message(),
					array( 'remoteSideEffectsStarted' => true, 'moboOrderId' => $pre_payment_mobo_order_id, 'remoteStage' => 'pre_payment_guard' )
				);
			}
			$order = $final_guard;
			if ( ! $this->active_order_route_is_current() ) {
				return $this->mark_order_submission_uncertain( $order, 'order_connection_changed_before_payment', 'Connection routing changed after a remote order was created. Wallet was not sent; automatic Checkout replay is blocked.', array( 'remoteSideEffectsStarted' => true, 'moboOrderId' => $pre_payment_mobo_order_id ) );
			}
			/* B2-4: the Wallet pays whatever the remote order contains. The Source cart
			 * is shared per Source account (other sites/sessions can touch it between
			 * our verified snapshot and Checkout), so compare the order about to be paid
			 * with the verified snapshot. On any mismatch: uncertain, Wallet NOT sent. */
			$post_checkout = $this->verify_payment_details_against_snapshot( $payment_details, $snapshot, $items, $shipping_id, $shippings_json );
			$this->append_order_log( $order, 'post_checkout_verification', $post_checkout );
			if ( '' === $post_checkout['mismatch'] && empty( $post_checkout['linesChecked'] ) && empty( $post_checkout['totalChecked'] ) ) {
				/* #33: the Source Details carry neither lines nor a total. Payment goes on
				 * (owner: no new block on unknown Source formats) but the owner sees how
				 * often it happens. Not an order dead end: never auto-resolved. */
				$this->report_order_problem(
					$order,
					'payment_unverified_details',
					'warn',
					'جزئیات سفارش منبع نه اقلام داشت نه مبلغ کل؛ پرداخت بدون مقایسه با سبد تأییدشده انجام شد',
					'Source order Details had no lines and no total; payment proceeded unverified.',
					array( 'moboOrderId' => absint( $pre_payment_mobo_order_id ) )
				);
			}
			if ( '' !== $post_checkout['mismatch'] ) {
				/* Remember which remote order differs: it must never be paid for this
				 * order nor adopted by a later re-check (see reconcile_uncertain_paid_order). */
				$order->update_meta_data( '_mobo_order_remote_lines_mismatch', absint( $pre_payment_mobo_order_id ) );
				return $this->mark_order_submission_uncertain(
					$order,
					'post_checkout_mismatch',
					'سفارش ساخته‌شده در ' . $this->order_brand( $order ) . ' با سبد تأییدشده یکسان نیست (' . $post_checkout['mismatch'] . '). پرداخت از کیف پول انجام نشد. این سفارش ' . $this->order_brand( $order ) . ' را در پنل ' . $this->order_brand( $order ) . ' پرداخت نکنید؛ آن را در ' . $this->order_brand( $order ) . ' لغو کنید و «سفارش را در ' . $this->order_brand( $order ) . ' لغو کردم» را بزنید.',
					array( 'remoteSideEffectsStarted' => true, 'moboOrderId' => $pre_payment_mobo_order_id, 'remoteStage' => 'post_checkout_check' )
				);
			}
			$payment_payload = $this->build_mobo_order_stage_payload( $payment_details, $shipping_id, 'wallet', null );

			/* Persist an out-of-database fence immediately before the irreversible Wallet
			 * Payment POST. If MySQL dies after Mobo receives the request, the next PHP
			 * process still has durable evidence that automatic retry is unsafe. */
			if ( ! $this->persist_order_payment_guard( $order_id, 'payment_inflight', array( 'attemptedAt' => $attempted_at, 'moboOrderId' => $pre_payment_mobo_order_id, 'attemptKey' => sanitize_text_field( (string) $order->get_meta( '_mobo_order_submit_attempt_key', true ) ) ) ) ) {
				return $this->mark_order_submission_uncertain( $order, 'payment_guard_persist_failed', 'A remote order exists but the independent pre-payment fence could not be persisted. Wallet was not sent; automatic Checkout replay is blocked.', array( 'moboOrderId' => $pre_payment_mobo_order_id ) );
			}
			if ( ! $this->persist_order_remote_checkpoint( $order, 'payment_inflight', $token, $pre_payment_mobo_order_id, $shipping_id, $business_fingerprint ) ) {
				return $this->mark_order_submission_uncertain( $order, 'payment_checkpoint_persist_failed', 'The remote order exists but the payment checkpoint could not be committed. Wallet was not sent; automatic replay is blocked.', array( 'moboOrderId' => $pre_payment_mobo_order_id ) );
			}

			/* Never replay the irreversible wallet call after an auth-shaped response.
			 * Any non-successful acknowledgement is handled below as uncertain unless
			 * Mobo explicitly proves that the wallet was not charged. */
			$payment = $this->order_mobo_request( $order, 'POST', $this->get_provider_endpoint( 'cart_wallet_payment' ), $payment_payload, 'cart_payment_wallet', false );
			$payment_json = null;
			if ( is_wp_error( $payment ) ) {
				if ( 'mobo_core_order_connection_changed' === $payment->get_error_code() ) {
					if ( ! $this->clear_order_payment_guard( $order_id ) ) {
						return $this->mark_order_submission_uncertain( $order, 'payment_guard_clear_failed', 'The payment was not sent, but its filesystem guard could not be retired safely.' );
					}
					return $this->mark_order_submission_uncertain( $order, 'order_connection_changed_before_wallet_request', 'The remote order exists but routing changed before Wallet was sent. Automatic Checkout replay is blocked.', array( 'moboOrderId' => $pre_payment_mobo_order_id ) );
				}
				if ( $this->payment_error_is_ambiguous( $payment ) ) {
					$reconcile = $this->positive_reconcile_read( function () use ( $order, $token, $pre_payment_mobo_order_id ) { return $this->reconcile_remote_order_details( $order, $token, $pre_payment_mobo_order_id ); } );
					if ( ! is_wp_error( $reconcile ) && ! empty( $reconcile['paidKnown'] ) && ! empty( $reconcile['paid'] ) ) {
						$payment_json = array( 'success' => true, 'paid' => true, 'id' => $pre_payment_mobo_order_id, 'reconciled' => true );
						$this->append_order_log( $order, 'wallet_positive_reconciliation', array( 'moboOrderId' => $pre_payment_mobo_order_id ) );
					} else {
						return $this->mark_order_submission_uncertain( $order, 'payment_result_uncertain', 'Wallet may have reached Mobo and paid=true could not be positively reconciled. Automatic replay remains blocked.', array( 'moboOrderId' => $pre_payment_mobo_order_id ) );
					}
				} else {
					/* Even a definite local/pre-request Wallet error occurs after the remote
					 * order exists. Do not rebuild Checkout automatically. */
					$this->clear_order_payment_guard( $order_id );
					return $this->mark_order_submission_uncertain( $order, 'payment_not_sent_remote_order_exists', $payment->get_error_message(), array( 'moboOrderId' => $pre_payment_mobo_order_id ) );
				}
			}

			if ( null === $payment_json ) {
				$payment_json = $this->decode_mobo_response_json( $payment );
				if ( is_wp_error( $payment_json ) ) {
					$reconcile = $this->positive_reconcile_read( function () use ( $order, $token, $pre_payment_mobo_order_id ) { return $this->reconcile_remote_order_details( $order, $token, $pre_payment_mobo_order_id ); } );
					if ( ! is_wp_error( $reconcile ) && ! empty( $reconcile['paidKnown'] ) && ! empty( $reconcile['paid'] ) ) {
						$payment_json = array( 'success' => true, 'paid' => true, 'id' => $pre_payment_mobo_order_id, 'reconciled' => true );
						$this->append_order_log( $order, 'wallet_unreadable_response_reconciled', array( 'moboOrderId' => $pre_payment_mobo_order_id ) );
					} else {
						return $this->mark_order_submission_uncertain( $order, 'payment_response_unreadable', 'Wallet returned an unreadable response and paid=true could not be positively reconciled. Automatic replay remains blocked.', array( 'moboOrderId' => $pre_payment_mobo_order_id ) );
					}
				}
			}

			$payment_success_state = array_key_exists( 'success', $payment_json )
				? $this->parse_explicit_boolean( $payment_json['success'] )
				: array( 'known' => false, 'value' => false );
			$payment_paid_state = array_key_exists( 'paid', $payment_json )
				? $this->parse_explicit_boolean( $payment_json['paid'] )
				: array( 'known' => false, 'value' => false );
			$payment_success_known = ! empty( $payment_success_state['known'] );
			$payment_paid_known    = ! empty( $payment_paid_state['known'] );
			$payment_success       = $payment_success_known && ! empty( $payment_success_state['value'] );
			$payment_paid          = $payment_paid_known && ! empty( $payment_paid_state['value'] );

			/* If the irreversible payment response chooses to echo an order ID, it must
			 * agree with the strictly validated pre-payment ID. A mismatch/malformed ID
			 * after Wallet is uncertainty, never a retryable local failure. */
			$payment_order_id_present = false;
			$payment_order_id = 0;
			if ( array_key_exists( 'id', $payment_json ) ) {
				$payment_order_id_present = true;
				$payment_order_id = $this->parse_positive_integer_id( $payment_json['id'] );
			} elseif ( isset( $payment_json['details'] ) && is_array( $payment_json['details'] ) && array_key_exists( 'id', $payment_json['details'] ) ) {
				$payment_order_id_present = true;
				$payment_order_id = $this->parse_positive_integer_id( $payment_json['details']['id'] );
			}
			if ( $payment_order_id_present && ( $payment_order_id <= 0 || $payment_order_id !== $pre_payment_mobo_order_id ) ) {
				return $this->mark_order_submission_uncertain(
					$order,
					'payment_order_id_mismatch',
					'پاسخ Wallet شناسه سفارش معتبر و سازگار با سفارش ' . $this->order_brand( $order ) . ' قبل از پرداخت برنگرداند. برای جلوگیری از پرداخت تکراری، تلاش خودکار متوقف شد.',
					array( 'prePaymentMoboOrderId' => $pre_payment_mobo_order_id, 'paymentMoboOrderId' => $payment_order_id )
				);
			}

			/* Even an explicit paid=false is not proof that creating a second remote
			 * order is safe: Checkout already produced a durable remote identity.
			 * Values such as null, "pending", arrays, or arbitrary numerics are even
			 * less conclusive. All of these remain quarantined from Checkout replay. */
			if ( $payment_paid_known && ! $payment_paid ) {
				$this->clear_order_payment_guard( $order_id );
				return $this->mark_order_submission_uncertain(
					$order,
					'payment_not_paid_remote_order_exists',
					isset( $payment_json['description'] ) ? sanitize_text_field( (string) $payment_json['description'] ) : 'Mobo explicitly reported paid=false, but the remote order already exists. Automatic Checkout replay is blocked.',
					array( 'moboOrderId' => $pre_payment_mobo_order_id )
				);
			}

			if ( ! $payment_success_known || ! $payment_paid_known || ! $payment_success || ! $payment_paid ) {
				$reconcile = $this->positive_reconcile_read( function () use ( $order, $token, $pre_payment_mobo_order_id ) { return $this->reconcile_remote_order_details( $order, $token, $pre_payment_mobo_order_id ); } );
				if ( ! is_wp_error( $reconcile ) && ! empty( $reconcile['paidKnown'] ) && ! empty( $reconcile['paid'] ) ) {
					$payment_json = array( 'success' => true, 'paid' => true, 'id' => $pre_payment_mobo_order_id, 'reconciled' => true );
					$payment_success_known = true;
					$payment_paid_known = true;
					$payment_success = true;
					$payment_paid = true;
					$this->append_order_log( $order, 'wallet_incomplete_ack_reconciled', array( 'moboOrderId' => $pre_payment_mobo_order_id ) );
				} else {
					return $this->mark_order_submission_uncertain(
						$order,
						'payment_ack_incomplete',
						'Wallet acknowledgement was incomplete and paid=true could not be positively reconciled. Automatic replay remains blocked.',
						array( 'moboOrderId' => $pre_payment_mobo_order_id, 'response' => $this->sanitize_order_log_value( $payment_json ) )
					);
				}
			}

			$mobo_order_id = $pre_payment_mobo_order_id;
			if ( ! $this->mark_mobo_order_submission_success( $order, $mobo_order_id, $token, $shipping_id, $payment_json ) ) {
				/* The remote order ID is known, so this is not a safe retryable failure.
				 * Re-save the same object as uncertain; its pending meta still contains the
				 * known Mobo order ID/token, giving the local database a second chance to
				 * retain evidence that prevents a duplicate purchase. */
				return $this->mark_order_submission_uncertain(
					$order,
					'local_success_commit_failed',
					'پرداخت و سفارش در ' . $this->order_brand( $order ) . ' موفق بود، اما ثبت durable وضعیت موفقیت در WooCommerce تأیید نشد. سفارش ' . $this->order_brand( $order ) . ' موجود است؛ این سفارش را دوباره به ' . $this->order_brand( $order ) . ' ارسال نکنید و ابتدا وضعیت محلی را بررسی کنید.',
					array( 'moboOrderId' => $mobo_order_id )
				);
			}

			/* A mutation can still race in the narrow window between the final pre-payment
			 * check and the Wallet acknowledgement. The Mobo purchase must remain durable
			 * (never retry it), but flag any changed Woo business state for manual review
			 * and suppress automatic Woo status transitions below. */
			$this->mark_post_payment_order_divergence( $order_id, $business_snapshot );

			/* Local success is now durable, so a leftover filesystem fence is stale and
			 * can be removed. Failure to remove it is safe: durable success is checked
			 * before the guard on the next request and will retire it then. */
			$this->clear_order_payment_guard( $order_id );

			/*
			 * The remote purchase is complete at this point. Release the shared cart/session
			 * before best-effort post-purchase listeners run: wallet monitoring may create a
			 * separate validator instance and re-authenticate the shared cookie jar. Holding
			 * the cart lease across that hook would either deadlock the listener or let it
			 * mutate the shared session without owning the lease.
			 */
			$this->release_mobo_cart_lock( $lock );
			$lock = '';

			/* The purchase is already durable in Mobo and WooCommerce. A secondary
			 * listener (wallet alert, revenue bookkeeping, SMS, or a third-party hook)
			 * must never turn that success into a retryable purchase failure. */
			try {
				do_action( 'mobo_core_mobo_order_submission_success', $order_id, $mobo_order_id, $payment_json );
			} catch ( Throwable $post_success_error ) {
				$fresh_after_hook = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
				if ( $fresh_after_hook instanceof WC_Order ) {
					$fresh_after_hook->update_meta_data( '_mobo_order_post_success_hook_failed', 'yes' );
					$fresh_after_hook->update_meta_data( '_mobo_order_requires_review', 'yes' );
					$fresh_after_hook->save();
					$this->append_order_log(
						$fresh_after_hook,
						'post_success_hook_failed',
						array(
							'exceptionClass' => get_class( $post_success_error ),
							'messageBytes'   => strlen( (string) $post_success_error->getMessage() ),
							'messageSha256'  => hash( 'sha256', (string) $post_success_error->getMessage() ),
						)
					);
				}
			}

			/* A post-success listener can itself mutate items/address/status. Recheck the
			 * paid order after all listeners, while keeping any earlier divergence sticky. */
			$this->mark_post_payment_order_divergence( $order_id, $business_snapshot );

			return true;
		} finally {
			if ( '' !== sanitize_text_field( (string) $lock ) ) {
				$this->release_mobo_cart_lock( $lock );
			}
		}
	}

	private function build_order_items_payload( $order, &$errors ) {
		$errors = is_array( $errors ) ? $errors : array();
		$items  = array();
		$mixed_allowed = null; // 10.34.87: computed only when a non-Source line is met.

		foreach ( $order->get_items( 'line_item' ) as $item_id => $line_item ) {
			if ( ! $line_item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product      = $line_item->get_product();
			$product_id   = absint( $line_item->get_product_id() );
			$variation_id = absint( $line_item->get_variation_id() );
			$wc_id        = $product instanceof WC_Product ? absint( $product->get_id() ) : ( $variation_id > 0 ? $variation_id : $product_id );
			/* B2-3: net of refunded units (get_qty_refunded_for_item() is negative). */
			$quantity     = (float) $line_item->get_quantity() + ( method_exists( $order, 'get_qty_refunded_for_item' ) ? (float) $order->get_qty_refunded_for_item( $item_id ) : 0.0 );
			if ( $quantity <= 0 ) {
				continue; // Fully refunded line: nothing to buy.
			}
			$parent_id    = $product_id > 0 ? $product_id : $wc_id;
			$identity     = $this->get_order_line_item_identity( $line_item, $product );
			$name         = wp_strip_all_tags( $line_item->get_name() );

			if ( empty( $identity['isMobo'] ) ) {
				if ( null === $mixed_allowed ) {
					$mixed_allowed = $this->mixed_scope_purchase_allowed( $this->get_order_mobo_item_scope( $order ) );
				}
				if ( $mixed_allowed && $this->resolve_woo_item_connection_id( $product_id, $variation_id ) <= 0 ) {
					continue; // Approved mixed order: the shop ships its own products.
				}
				if ( $mixed_allowed ) {
					/* Review 87-4: a line recorded as the shop's but now owned by a Source is
					 * never silently left out; the order goes to the administrator. */
					$errors[] = sprintf( 'آیتم «%s» در زمان سفارش محصول فروشگاه ثبت شده اما اکنون مالک منبع دارد؛ سفارش ترکیبی برای بررسی دستی نگه داشته شد.', $name );
					continue;
				}
				$errors[] = sprintf( 'سفارش ترکیبی است؛ آیتم «%s» محصول خود فروشگاه است و اجازه ارسال جزئی سفارش به منبع را نمی‌دهد.', $name );
				continue;
			}
			$current_connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
			$item_connection_id = absint( isset( $identity['connectionId'] ) ? $identity['connectionId'] : 0 );
			if ( $current_connection_id <= 0 || $item_connection_id <= 0 || $item_connection_id !== $current_connection_id ) {
				$errors[] = sprintf( 'مالکیت منبع آیتم «%s» با Connection فعال سفارش سازگار نیست.', $name );
				continue;
			}

			$product_guid      = sanitize_text_field( (string) $identity['productGuid'] );
			$variant_guid      = sanitize_text_field( (string) $identity['variantGuid'] );
			$portal_product_id = absint( $identity['portalProductId'] );
			$portal_variant_id = absint( $identity['portalVariantId'] );

			if ( $quantity <= 0 || ! is_finite( $quantity ) ) {
				$errors[] = sprintf( 'تعداد محصول «%s» در سفارش معتبر نیست.', $name );
			}
			if ( '' === $product_guid ) {
				$errors[] = sprintf( 'محصول «%s» شناسه product_guid معتبر ندارد.', $name );
			}
			if ( $variation_id > 0 && '' === $variant_guid ) {
				$errors[] = sprintf( 'تنوع انتخاب‌شده برای محصول «%s» شناسه variant_guid معتبر ندارد.', $name );
			}
			if ( $portal_variant_id <= 0 ) {
				$errors[] = $variation_id > 0
					? sprintf( 'تنوع انتخاب‌شده برای محصول «%s» شناسه portal_variant_id معتبر ندارد.', $name )
					: sprintf( 'محصول ساده «%1$s» شناسه قابل خرید %2$s (portal_variant_id) ندارد؛ محصول را دوباره همگام‌سازی کنید.', $name, $this->order_brand( $order ) );
			}

			/* New orders use their immutable checkout snapshot. Legacy orders still need
			 * the live sync-completeness fence because their identity was never frozen. */
			if ( empty( $identity['captured'] ) && $product instanceof WC_Product && $this->is_sync_incomplete( $parent_id, $variation_id ) ) {
				$errors[] = sprintf( 'همگام‌سازی محصول «%s» هنوز کامل نشده است.', $name );
			}

			$items[] = array(
				'cartKey'         => 'order_item_' . absint( $item_id ),
				'orderItemId'     => absint( $item_id ),
				'productId'       => $parent_id,
				'variationId'     => $variation_id,
				'wcProductId'     => $wc_id,
				'quantity'        => $quantity,
				'sku'             => '' !== (string) $identity['sku'] ? sanitize_text_field( (string) $identity['sku'] ) : ( $product instanceof WC_Product ? sanitize_text_field( (string) $product->get_sku() ) : '' ),
				'name'            => $name,
				'productGuid'     => $product_guid,
				'variantGuid'     => $variant_guid,
				'portalProductId' => $portal_product_id,
				'portalVariantId' => $portal_variant_id,
				'isMoboItem'      => true,
				'identityFrozen'  => ! empty( $identity['captured'] ),
			);
		}

		return empty( $errors ) ? $items : array();
	}

	/**
	 * Collapse multiple WooCommerce rows of the same Mobo variant into one remote
	 * cart mutation. Add-ons can legitimately split one variation into multiple
	 * cart/order rows; Mobo's shared cart must receive the summed quantity once.
	 *
	 * @param array $items Mobo item payloads.
	 * @param array $errors Output errors.
	 * @return array
	 */
	private function aggregate_mobo_items_by_variant( $items, &$errors ) {
		$errors = is_array( $errors ) ? $errors : array();
		$grouped = array();

		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( ! is_array( $item ) || empty( $item['isMoboItem'] ) ) {
				continue;
			}
			$variant_id = absint( isset( $item['portalVariantId'] ) ? $item['portalVariantId'] : 0 );
			$quantity   = isset( $item['quantity'] ) ? (float) $item['quantity'] : 0.0;
			$name       = isset( $item['name'] ) ? sanitize_text_field( (string) $item['name'] ) : 'محصول';
			if ( $variant_id <= 0 || $quantity <= 0 || ! is_finite( $quantity ) ) {
				$errors[] = sprintf( 'شناسه یا تعداد قابل ارسال برای محصول «%s» معتبر نیست.', $name );
				continue;
			}

			$key = (string) $variant_id;
			if ( ! isset( $grouped[ $key ] ) ) {
				$grouped[ $key ] = $item;
				$grouped[ $key ]['quantity'] = $quantity;
				$grouped[ $key ]['sourceRows'] = 1;
				continue;
			}

			foreach ( array( 'productGuid', 'variantGuid' ) as $identity_key ) {
				$left  = sanitize_text_field( (string) ( isset( $grouped[ $key ][ $identity_key ] ) ? $grouped[ $key ][ $identity_key ] : '' ) );
				$right = sanitize_text_field( (string) ( isset( $item[ $identity_key ] ) ? $item[ $identity_key ] : '' ) );
				if ( '' !== $left && '' !== $right && ! hash_equals( $left, $right ) ) {
					$errors[] = 'دو آیتم سفارش با یک portal_variant_id به شناسه‌های متفاوت ' . self::source_brand( 0 ) . ' اشاره می‌کنند؛ ارسال برای جلوگیری از خرید اشتباه متوقف شد.';
					continue 2;
				}
			}
			$grouped[ $key ]['quantity'] += $quantity;
			$grouped[ $key ]['sourceRows'] = absint( $grouped[ $key ]['sourceRows'] ) + 1;
		}

		return empty( $errors ) ? array_values( $grouped ) : array();
	}

	/**
	 * Parse the opaque Mobo cart token without coercing arrays/objects or allowing
	 * control characters into the checkout/details URL flow.
	 *
	 * @param mixed $value Remote cart token.
	 * @return string
	 */
	private function parse_mobo_cart_token( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$token = trim( (string) $value );
		if ( '' === $token || strlen( $token ) > 1024 || preg_match( '/[\\x00-\\x1F\\x7F]/', $token ) ) {
			return '';
		}
		return $token;
	}

	private function build_mobo_checkout_payload( $order, $snapshot, $contact = null ) {
		if ( ! isset( $snapshot['cart'] ) || ! is_array( $snapshot['cart'] ) ) {
			return new WP_Error( 'mobo_core_cart_snapshot_missing', 'Mobo cart snapshot does not contain cart.' );
		}

		$cart  = $snapshot['cart'];
		$token = array_key_exists( 'token', $cart ) ? $this->parse_mobo_cart_token( $cart['token'] ) : '';
		if ( '' === $token ) {
			return new WP_Error( 'mobo_core_cart_token_invalid', 'Mobo cart token is missing or malformed.' );
		}
		$cart['token'] = $token;

		if ( ! is_array( $contact ) ) {
			$contact = $this->build_mobo_order_contact_payload( $order );
		}
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		$provider = $this->get_mobo_provider();
		if ( ! $provider instanceof Mobo_Core_Provider_Interface ) {
			return new WP_Error( 'mobo_core_provider_unavailable', 'No supported provider is bound to the active Connection Source.' );
		}
		/* Contact field naming (e.g. Portal.ir's recipient name in `phone` and
		 * recipient mobile in `email`) is provider contract knowledge: see
		 * Mobo_Core_Provider_Portal::build_order_contact_payload(). */
		foreach ( (array) $provider->build_order_contact_payload( $contact ) as $field => $value ) {
			$cart[ $field ] = $value;
		}
		$location_fields = $provider->build_order_location_payload( isset( $contact['resolvedLocation'] ) ? $contact['resolvedLocation'] : array() );
		if ( is_wp_error( $location_fields ) ) {
			return $location_fields;
		}
		foreach ( is_array( $location_fields ) ? $location_fields : array() as $field => $value ) {
			$cart[ $field ] = $value;
		}

		return $cart;
	}

	private function build_mobo_order_contact_payload( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_invalid_order', 'Invalid WooCommerce order.' );
		}

		$sender_name   = trim( (string) Mobo_Core_Settings::get( 'mobo_core_mobo_order_sender_name', '' ) );
		$sender_mobile = trim( (string) Mobo_Core_Settings::get( 'mobo_core_mobo_order_sender_mobile', '' ) );

		if ( '' === $sender_name || '' === $sender_mobile ) {
			return new WP_Error( 'mobo_core_sender_missing', 'نام و شماره موبایل فرستنده/فروشگاه در تنظیمات افزونه کامل نیست.' );
		}

		$billing_name = trim( $order->get_formatted_billing_full_name() );
		if ( '' === $billing_name ) {
			$billing_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}
		$billing_mobile = trim( (string) $order->get_billing_phone() );

		$group = $this->get_order_address_group_for_mobo( $order );
		$recipient_name   = $billing_name;
		$recipient_mobile = $billing_mobile;
		if ( 'shipping' === $group ) {
			$shipping_name = method_exists( $order, 'get_formatted_shipping_full_name' ) ? trim( (string) $order->get_formatted_shipping_full_name() ) : '';
			if ( '' === $shipping_name ) {
				$shipping_name = trim( (string) $order->get_shipping_first_name() . ' ' . (string) $order->get_shipping_last_name() );
			}
			if ( '' !== $shipping_name ) {
				$recipient_name = $shipping_name;
			}
			$shipping_phone = method_exists( $order, 'get_shipping_phone' ) ? trim( (string) $order->get_shipping_phone() ) : '';
			if ( '' !== $shipping_phone ) {
				$recipient_mobile = $shipping_phone;
			}
		}
		if ( '' === $recipient_mobile ) {
			$recipient_mobile = $this->order_recipient_mobile_fallback( $order, $group );
		}
		/* A5: normalize before sending (Persian/Arabic digits, separators, +98/0098). */
		$recipient_mobile = Mobo_Core_Address_Normalizer::phone( $recipient_mobile );
		$recipient_name   = Mobo_Core_Address_Normalizer::text( $recipient_name );

		if ( ! class_exists( 'Mobo_Core_Address_Mapping' ) ) {
			return new WP_Error( 'mobo_core_location_resolver_unavailable', 'Central location resolver integration is unavailable.', array( 'action' => 'defer' ) );
		}
		$address_mapping = new Mobo_Core_Address_Mapping();
		if ( ! method_exists( $address_mapping, 'resolve_order_group_via_backend' ) ) {
			return new WP_Error( 'mobo_core_location_resolver_unavailable', 'Central location resolver integration is unavailable.', array( 'action' => 'defer' ) );
		}
		$resolved = $address_mapping->resolve_order_group_via_backend( $order, $group );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		if ( method_exists( $address_mapping, 'write_order_group_location_meta' ) ) {
			$address_mapping->write_order_group_location_meta( $order, $group, $resolved );
		}
		$country_id = absint( $resolved['countryId'] ?? 0 );
		$state_id   = absint( $resolved['stateId'] ?? 0 );
		$city_id    = absint( $resolved['cityId'] ?? 0 );

		$address_1 = 'shipping' === $group ? $order->get_shipping_address_1() : $order->get_billing_address_1();
		$address_2 = 'shipping' === $group ? $order->get_shipping_address_2() : $order->get_billing_address_2();
		$postcode  = Mobo_Core_Address_Normalizer::postcode( 'shipping' === $group ? $order->get_shipping_postcode() : $order->get_billing_postcode() );
		$address   = Mobo_Core_Address_Normalizer::text( trim( trim( (string) $address_1 ) . ' ' . trim( (string) $address_2 ) ) );

		if ( '' === $recipient_name ) {
			return new WP_Error( 'mobo_core_recipient_name_missing', 'نام گیرنده برای ثبت سفارش در ' . $this->order_brand( $order ) . ' خالی است.' );
		}
		if ( '' === $recipient_mobile ) {
			return new WP_Error( 'mobo_core_recipient_mobile_missing', 'شماره موبایل گیرنده برای ثبت سفارش در ' . $this->order_brand( $order ) . ' خالی است.' );
		}
		if ( '' === $address ) {
			return new WP_Error( 'mobo_core_recipient_address_missing', 'آدرس گیرنده برای ثبت سفارش در ' . $this->order_brand( $order ) . ' خالی است.' );
		}

		return array(
			'senderName'      => sanitize_text_field( $sender_name ),
			'senderMobile'    => sanitize_text_field( $sender_mobile ),
			'billingName'     => sanitize_text_field( $recipient_name ),
			'billingMobile'   => sanitize_text_field( $recipient_mobile ),
			'recipientName'   => sanitize_text_field( $recipient_name ),
			'recipientMobile' => sanitize_text_field( $recipient_mobile ),
			'addressGroup'    => sanitize_key( $group ),
			'zipcode'         => sanitize_text_field( (string) $postcode ),
			'address'         => sanitize_text_field( $address ),
			'countryId'       => $country_id,
			'stateId'         => $state_id,
			'cityId'          => $city_id,
			'countryExternalId' => sanitize_text_field( (string) ( $resolved['countryExternalId'] ?? '' ) ),
			'stateExternalId'   => sanitize_text_field( (string) ( $resolved['stateExternalId'] ?? '' ) ),
			'cityExternalId'    => sanitize_text_field( (string) ( $resolved['cityExternalId'] ?? '' ) ),
			'resolvedLocation'  => $resolved,
			'latitude'        => $this->order_meta_float_or_null( $order, '_mobo_' . $group . '_city_latitude' ),
			'longitude'       => $this->order_meta_float_or_null( $order, '_mobo_' . $group . '_city_longitude' ),
		);
	}

	/**
	 * Recipient mobile when the standard billing/shipping phone is empty. Only keys
	 * that unambiguously hold the customer's mobile are read:
	 * - order meta _{group}_mobile / _billing_mobile (the "mobile" field that Iranian
	 *   checkout-field editors add next to the core fields);
	 * - Digits (digits_phone user meta of the order's customer, E.164 e.g. +98912...).
	 * Anything else must be mapped explicitly with the mobo_core_order_recipient_mobile filter.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $group billing|shipping.
	 * @return string
	 */
	private function order_recipient_mobile_fallback( $order, $group ) {
		$mobile = '';
		$keys   = array_unique( array( '_' . $group . '_mobile', '_billing_mobile' ) );
		foreach ( $keys as $key ) {
			$value = trim( sanitize_text_field( (string) $order->get_meta( $key, true ) ) );
			if ( '' !== $value ) {
				$mobile = $value;
				break;
			}
		}
		$customer_id = method_exists( $order, 'get_customer_id' ) ? absint( $order->get_customer_id() ) : 0;
		if ( '' === $mobile && $customer_id > 0 && function_exists( 'get_user_meta' ) ) {
			$mobile = trim( sanitize_text_field( (string) get_user_meta( $customer_id, 'digits_phone', true ) ) );
		}
		$filtered = apply_filters( 'mobo_core_order_recipient_mobile', $mobile, $order, $group );
		return is_scalar( $filtered ) ? trim( sanitize_text_field( (string) $filtered ) ) : $mobile;
	}

	/**
	 * Freeze the business meaning of the WooCommerce order for the duration of one
	 * remote purchase attempt. Volatile technical metadata is deliberately excluded.
	 *
	 * @param WC_Order   $order Order.
	 * @param array|null $items Optional pre-built/aggregated Mobo items.
	 * @param array|null $contact Optional pre-built contact payload.
	 * @return array|WP_Error
	 */
	private function build_order_submission_business_snapshot( $order, $items = null, $contact = null ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_invalid_order', 'Invalid WooCommerce order.' );
		}

		if ( null === $items ) {
			$item_errors = array();
			$items = $this->build_order_items_payload( $order, $item_errors );
			if ( ! empty( $item_errors ) ) {
				return new WP_Error( 'mobo_core_final_item_validation_failed', implode( ' | ', $item_errors ) );
			}
			$aggregate_errors = array();
			$items = $this->aggregate_mobo_items_by_variant( $items, $aggregate_errors );
			if ( ! empty( $aggregate_errors ) ) {
				return new WP_Error( 'mobo_core_final_item_aggregation_failed', implode( ' | ', $aggregate_errors ) );
			}
		}

		if ( null === $contact ) {
			$contact = $this->build_mobo_order_contact_payload( $order );
		}
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		$normalized_items = array();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			$normalized_items[] = array(
				'portalVariantId' => absint( isset( $item['portalVariantId'] ) ? $item['portalVariantId'] : 0 ),
				'productGuid'     => sanitize_text_field( (string) ( isset( $item['productGuid'] ) ? $item['productGuid'] : '' ) ),
				'variantGuid'     => sanitize_text_field( (string) ( isset( $item['variantGuid'] ) ? $item['variantGuid'] : '' ) ),
				'quantity'        => wc_format_decimal( isset( $item['quantity'] ) ? $item['quantity'] : 0, 6 ),
			);
		}
		usort( $normalized_items, function ( $a, $b ) {
			return absint( $a['portalVariantId'] ) <=> absint( $b['portalVariantId'] );
		} );

		/* Fingerprint the complete Woo line-item structure too, not only the subset
		 * sent to Mobo. A non-Mobo line added/removed from a mixed order while the
		 * supplier cart is being prepared still changes the business meaning of the
		 * paid Woo order and must force a fresh preflight before Wallet. */
		$order_lines = array();
		foreach ( $order->get_items( 'line_item' ) as $line_item_id => $line_item ) {
			if ( ! $line_item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$order_lines[] = array(
				'itemId'      => absint( $line_item_id ),
				'productId'   => absint( $line_item->get_product_id() ),
				'variationId' => absint( $line_item->get_variation_id() ),
				'quantity'    => wc_format_decimal( $line_item->get_quantity(), 6 ),
				'subtotal'    => wc_format_decimal( $line_item->get_subtotal(), 6 ),
				'total'       => wc_format_decimal( $line_item->get_total(), 6 ),
				'subtotalTax' => wc_format_decimal( $line_item->get_subtotal_tax(), 6 ),
				'totalTax'    => wc_format_decimal( $line_item->get_total_tax(), 6 ),
			);
		}
		usort( $order_lines, function ( $a, $b ) {
			return absint( $a['itemId'] ) <=> absint( $b['itemId'] );
		} );

		$shipping_lines = array();
		foreach ( $order->get_items( 'shipping' ) as $shipping_item ) {
			$shipping_lines[] = array(
				'itemId'         => method_exists( $shipping_item, 'get_id' ) ? absint( $shipping_item->get_id() ) : 0,
				'methodId'       => method_exists( $shipping_item, 'get_method_id' ) ? sanitize_key( (string) $shipping_item->get_method_id() ) : '',
				'instanceId'     => method_exists( $shipping_item, 'get_instance_id' ) ? absint( $shipping_item->get_instance_id() ) : 0,
				'moboShippingId' => method_exists( $shipping_item, 'get_meta' ) ? absint( $shipping_item->get_meta( '_mobo_shipping_id', true ) ) : 0,
				'total'          => method_exists( $shipping_item, 'get_total' ) ? wc_format_decimal( $shipping_item->get_total(), 6 ) : '0',
				'totalTax'       => method_exists( $shipping_item, 'get_total_tax' ) ? wc_format_decimal( $shipping_item->get_total_tax(), 6 ) : '0',
			);
		}
		usort( $shipping_lines, function ( $a, $b ) {
			return strcmp( wp_json_encode( $a ), wp_json_encode( $b ) );
		} );

		/* Fees/coupons/tax rows can be edited without necessarily producing a unique
		 * order total (for example, equal-and-opposite fee/coupon changes). Fingerprint
		 * their business structure so a semantically changed paid order cannot slip
		 * through merely because aggregate totals happen to remain equal. */
		$fee_lines = array();
		foreach ( $order->get_items( 'fee' ) as $fee_item ) {
			$fee_lines[] = array(
				'itemId'   => method_exists( $fee_item, 'get_id' ) ? absint( $fee_item->get_id() ) : 0,
				'name'     => method_exists( $fee_item, 'get_name' ) ? sanitize_text_field( (string) $fee_item->get_name() ) : '',
				'taxClass' => method_exists( $fee_item, 'get_tax_class' ) ? sanitize_key( (string) $fee_item->get_tax_class() ) : '',
				'total'    => method_exists( $fee_item, 'get_total' ) ? wc_format_decimal( $fee_item->get_total(), 6 ) : '0',
				'totalTax' => method_exists( $fee_item, 'get_total_tax' ) ? wc_format_decimal( $fee_item->get_total_tax(), 6 ) : '0',
			);
		}
		usort( $fee_lines, function ( $a, $b ) {
			return strcmp( wp_json_encode( $a ), wp_json_encode( $b ) );
		} );

		$coupon_lines = array();
		foreach ( $order->get_items( 'coupon' ) as $coupon_item ) {
			$coupon_lines[] = array(
				'itemId'      => method_exists( $coupon_item, 'get_id' ) ? absint( $coupon_item->get_id() ) : 0,
				'code'        => method_exists( $coupon_item, 'get_code' ) ? sanitize_text_field( (string) $coupon_item->get_code() ) : '',
				'discount'    => method_exists( $coupon_item, 'get_discount' ) ? wc_format_decimal( $coupon_item->get_discount(), 6 ) : '0',
				'discountTax' => method_exists( $coupon_item, 'get_discount_tax' ) ? wc_format_decimal( $coupon_item->get_discount_tax(), 6 ) : '0',
			);
		}
		usort( $coupon_lines, function ( $a, $b ) {
			return strcmp( wp_json_encode( $a ), wp_json_encode( $b ) );
		} );

		$tax_lines = array();
		foreach ( $order->get_items( 'tax' ) as $tax_item ) {
			$tax_lines[] = array(
				'itemId'      => method_exists( $tax_item, 'get_id' ) ? absint( $tax_item->get_id() ) : 0,
				'rateId'      => method_exists( $tax_item, 'get_rate_id' ) ? absint( $tax_item->get_rate_id() ) : 0,
				'label'       => method_exists( $tax_item, 'get_label' ) ? sanitize_text_field( (string) $tax_item->get_label() ) : '',
				'taxTotal'    => method_exists( $tax_item, 'get_tax_total' ) ? wc_format_decimal( $tax_item->get_tax_total(), 6 ) : '0',
				'shippingTax' => method_exists( $tax_item, 'get_shipping_tax_total' ) ? wc_format_decimal( $tax_item->get_shipping_tax_total(), 6 ) : '0',
			);
		}
		usort( $tax_lines, function ( $a, $b ) {
			return strcmp( wp_json_encode( $a ), wp_json_encode( $b ) );
		} );

		$contact_snapshot = array(
			'senderName'      => sanitize_text_field( (string) $contact['senderName'] ),
			'senderMobile'    => sanitize_text_field( (string) $contact['senderMobile'] ),
			'recipientName'   => sanitize_text_field( (string) ( isset( $contact['recipientName'] ) ? $contact['recipientName'] : $contact['billingName'] ) ),
			'recipientMobile' => sanitize_text_field( (string) ( isset( $contact['recipientMobile'] ) ? $contact['recipientMobile'] : $contact['billingMobile'] ) ),
			'addressGroup'    => sanitize_key( (string) ( isset( $contact['addressGroup'] ) ? $contact['addressGroup'] : '' ) ),
			'zipcode'         => sanitize_text_field( (string) $contact['zipcode'] ),
			'address'         => sanitize_text_field( (string) $contact['address'] ),
			'countryExternalId' => sanitize_text_field( (string) ( $contact['countryExternalId'] ?? '' ) ),
			'stateExternalId'   => sanitize_text_field( (string) ( $contact['stateExternalId'] ?? '' ) ),
			'cityExternalId'    => sanitize_text_field( (string) ( $contact['cityExternalId'] ?? '' ) ),
			'countryId'       => absint( $contact['countryId'] ),
			'stateId'         => absint( $contact['stateId'] ),
			'cityId'          => absint( $contact['cityId'] ),
			'latitude'        => isset( $contact['latitude'] ) && is_numeric( $contact['latitude'] ) ? (float) $contact['latitude'] : null,
			'longitude'       => isset( $contact['longitude'] ) && is_numeric( $contact['longitude'] ) ? (float) $contact['longitude'] : null,
		);

		/* Detect account/config changes while a remote purchase is in flight without
		 * persisting the username/password themselves in the order snapshot. */
		$mobo_username = (string) Mobo_Core_Settings::get( 'mobo_core_checkout_mobo_username', '' );
		$mobo_password = (string) Mobo_Core_Settings::get( 'mobo_core_checkout_mobo_password', '' );
		$mobo_config_fingerprint = hash( 'sha256', untrailingslashit( $this->get_mobo_site_url() ) . "\0" . $mobo_username . "\0" . $mobo_password );

		$payload = array(
			'orderId'               => absint( $order->get_id() ),
			'status'                => sanitize_key( (string) $order->get_status() ),
			'items'                 => $normalized_items,
			'orderLines'            => $order_lines,
			'contact'               => $contact_snapshot,
			'shippingLines'         => $shipping_lines,
			'feeLines'              => $fee_lines,
			'couponLines'           => $coupon_lines,
			'taxLines'              => $tax_lines,
			'financial'             => array(
				'currency'       => sanitize_text_field( (string) $order->get_currency() ),
				'orderTotal'     => wc_format_decimal( $order->get_total(), 6 ),
				'totalTax'       => wc_format_decimal( $order->get_total_tax(), 6 ),
				'shippingTotal'  => wc_format_decimal( $order->get_shipping_total(), 6 ),
				'shippingTax'    => wc_format_decimal( $order->get_shipping_tax(), 6 ),
				'discountTotal'  => wc_format_decimal( $order->get_discount_total(), 6 ),
				'discountTax'    => wc_format_decimal( $order->get_discount_tax(), 6 ),
				'totalRefunded'  => wc_format_decimal( $order->get_total_refunded(), 6 ),
				'paymentMethod'  => sanitize_key( (string) $order->get_payment_method() ),
			),
			'moboConfigFingerprint' => $mobo_config_fingerprint,
		);
		$encoded = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			return new WP_Error( 'mobo_core_business_snapshot_json_failed', 'Could not encode WooCommerce order business snapshot.' );
		}
		$payload['fingerprint'] = hash( 'sha256', $encoded );
		return $payload;
	}

	/**
	 * Final safety check immediately before the irreversible wallet call.
	 *
	 * @return WC_Order|WP_Error
	 */
	private function validate_order_before_wallet_payment( $order_id, $expected_snapshot, $expected_shipping_id, $shippings_json, $contact_preflight = null, $address_fingerprint = '' ) {

		/* Auto-order may be switched off while this worker is preparing the remote cart.
		 * The shared-cart work is reversible; Wallet Payment is not. Pause at this last
		 * boundary and leave the order durably queued until the merchant enables it again. */
		if ( ! $this->is_order_submission_enabled() ) {
			return new WP_Error(
				'mobo_core_order_submission_disabled_before_payment',
				'ثبت خودکار سفارش در ' . self::source_brand( 0 ) . ' هنگام آماده‌سازی سفارش غیرفعال شد؛ Wallet اجرا نشد و سفارش برای ادامه احتمالی در صف باقی ماند.',
				array( 'action' => 'defer' )
			);
		}

		$fresh = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null;
		if ( ! $fresh instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_final_order_missing', 'سفارش WooCommerce قبل از پرداخت در ' . self::source_brand( 0 ) . ' دیگر قابل خواندن نیست.', array( 'action' => 'fail' ) );
		}
		if ( ! $this->order_status_allows_submission( $fresh ) ) {
			return new WP_Error( 'mobo_core_final_order_status_changed', 'وضعیت سفارش WooCommerce قبل از پرداخت در ' . $this->order_brand( $fresh ) . ' از «در حال انجام» خارج شد؛ پرداخت در ' . $this->order_brand( $fresh ) . ' متوقف شد.', array( 'action' => 'abort', 'status' => $fresh->get_status() ) );
		}
		/* Owner 2026-12-12: last boundary for a pay-later order the shop has not approved. */
		if ( $this->order_needs_unpaid_approval( $fresh ) ) {
			return new WP_Error( 'mobo_core_final_order_unpaid', 'سفارش پرداخت در محل هنوز تأیید مدیر فروشگاه را ندارد؛ پرداخت در ' . $this->order_brand( $fresh ) . ' انجام نشد. پس از اطمینان از سفارش، «ارسال مجدد به ' . $this->order_brand( $fresh ) . '» را بزنید.', array( 'action' => 'abort' ) );
		}

		/* Last irreversible boundary: neither a Store currency switch nor a
		 * changed signed Source monetary contract may reach Wallet unnoticed. */
		$current_connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		$final_money = class_exists( 'Mobo_Core_Money_Policy' ) && $current_connection_id > 0
			? Mobo_Core_Money_Policy::assert_compatible( $current_connection_id, true )
			: new WP_Error( 'mobo_core_money_context_missing', 'Order monetary Connection is unavailable.' );
		if ( is_wp_error( $final_money ) || ! class_exists( 'Mobo_Core_Money_Policy' ) || '' === Mobo_Core_Money_Policy::normalize_unit( $fresh->get_currency() )
			|| Mobo_Core_Money_Policy::normalize_unit( $fresh->get_currency() ) !== Mobo_Core_Money_Policy::store_unit() ) {
			return new WP_Error( 'mobo_core_final_order_currency_changed', 'ارز سفارش یا قرارداد Source قبل از پرداخت در ' . $this->order_brand( $fresh ) . ' تغییر کرده است؛ Wallet اجرا نمی‌شود.', array( 'action' => 'abort' ) );
		}

		/* B2-7: the address did not change since the pre-Checkout preflight -> reuse
		 * its resolved location (no second resolver call at the last boundary; an
		 * outage there stranded orders whose remote order already exists). Any
		 * address change still rebuilds the contact (and changes the fingerprint). */
		$reuse_contact    = is_array( $contact_preflight ) && '' !== (string) $address_fingerprint && hash_equals( (string) $address_fingerprint, $this->order_address_fingerprint( $fresh ) );
		$current_snapshot = $this->build_order_submission_business_snapshot( $fresh, null, $reuse_contact ? $contact_preflight : null );
		if ( is_wp_error( $current_snapshot ) ) {
			return new WP_Error( 'mobo_core_final_order_validation_failed', $current_snapshot->get_error_message(), array( 'action' => 'fail', 'originalCode' => $current_snapshot->get_error_code() ) );
		}
		$expected_fingerprint = is_array( $expected_snapshot ) && isset( $expected_snapshot['fingerprint'] ) ? sanitize_text_field( (string) $expected_snapshot['fingerprint'] ) : '';
		$current_fingerprint  = isset( $current_snapshot['fingerprint'] ) ? sanitize_text_field( (string) $current_snapshot['fingerprint'] ) : '';
		if ( '' === $expected_fingerprint || '' === $current_fingerprint || ! hash_equals( $expected_fingerprint, $current_fingerprint ) ) {
			return new WP_Error( 'mobo_core_order_changed_before_payment', 'اقلام، تعداد، مبالغ/روش پرداخت، گیرنده، آدرس یا روش ارسال سفارش هنگام آماده‌سازی در ' . $this->order_brand( $fresh ) . ' تغییر کرد؛ پرداخت انجام نشد و سفارش با داده تازه دوباره در صف قرار گرفت.', array( 'action' => 'defer' ) );
		}

		$current_shipping_id = $this->resolve_mobo_shipping_id( $fresh, is_array( $shippings_json ) ? $shippings_json : array() );
		if ( is_wp_error( $current_shipping_id ) ) {
			return new WP_Error( 'mobo_core_final_shipping_resolve_failed', $current_shipping_id->get_error_message(), array( 'action' => 'fail', 'originalCode' => $current_shipping_id->get_error_code() ) );
		}
		if ( absint( $current_shipping_id ) !== absint( $expected_shipping_id ) ) {
			return new WP_Error( 'mobo_core_shipping_changed_before_payment', 'نگاشت روش ارسال WooCommerce به ' . $this->order_brand( $fresh ) . ' هنگام آماده‌سازی سفارش تغییر کرد؛ پرداخت انجام نشد و سفارش دوباره در صف قرار گرفت.', array( 'action' => 'defer' ) );
		}

		return $fresh;
	}

	private function get_order_address_group_for_mobo( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return 'billing';
		}

		$shipping_country = method_exists( $order, 'get_shipping_country' ) ? trim( (string) $order->get_shipping_country() ) : '';
		$shipping_state   = method_exists( $order, 'get_shipping_state' ) ? trim( (string) $order->get_shipping_state() ) : '';
		$shipping_city    = method_exists( $order, 'get_shipping_city' ) ? trim( (string) $order->get_shipping_city() ) : '';
		$shipping_address = method_exists( $order, 'get_shipping_address_1' ) ? trim( (string) $order->get_shipping_address_1() ) : '';

		/*
		 * WooCommerce may keep only a default shipping country/state even when the
		 * customer did not enable a separate shipping address. Selecting shipping
		 * merely because one field is populated makes a complete billing address
		 * unusable. Use shipping only when its required address fields are complete.
		 */
		if ( '' !== $shipping_country && '' !== $shipping_state && '' !== $shipping_city && '' !== $shipping_address ) {
			return 'shipping';
		}

		return 'billing';
	}

	private function order_meta_float_or_null( $order, $key ) {
		$value = $order->get_meta( $key, true );
		return is_numeric( $value ) ? (float) $value : null;
	}

	private function get_mobo_order_details( $order, $token ) {
		$response = $this->order_mobo_request( $order, 'GET', $this->get_provider_endpoint( 'cart_details', array( 'token' => (string) $token ) ), null, 'cart_details' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$json = $this->decode_mobo_response_json( $response );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		if ( isset( $json['success'] ) && ! $this->to_bool( $json['success'] ) ) {
			return new WP_Error( 'mobo_core_details_not_success', 'Mobo details response success=false.' );
		}
		return $json;
	}

	private function get_mobo_order_shippings( $order, $token ) {
		$response = $this->order_mobo_request( $order, 'GET', $this->get_provider_endpoint( 'cart_shippings', array( 'token' => (string) $token ) ), null, 'cart_shippings' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$json = $this->decode_mobo_response_json( $response );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		if ( isset( $json['success'] ) && ! $this->to_bool( $json['success'] ) ) {
			return new WP_Error( 'mobo_core_shippings_not_success', 'Mobo shippings response success=false.' );
		}
		return $json;
	}

	private function resolve_mobo_shipping_id( $order, $shippings_json ) {
		$shippings = isset( $shippings_json['shippings'] ) && is_array( $shippings_json['shippings'] ) ? $shippings_json['shippings'] : array();

		if ( class_exists( 'Mobo_Core_Remote_Shipping_Methods' ) ) {
			$manager = new Mobo_Core_Remote_Shipping_Methods();
			$result  = $manager->resolve_shipping_id_for_order( $order, $shippings );
			if ( ! is_wp_error( $result ) ) {
				return absint( $result );
			}
			return $result;
		}

		$shipping_id = Mobo_Core_Settings::get_int( 'mobo_core_mobo_order_shipping_id', 148395514, 1, PHP_INT_MAX );
		if ( empty( $shippings ) ) {
			return $shipping_id;
		}

		foreach ( $shippings as $shipping ) {
			$remote_shipping_id = is_array( $shipping ) && array_key_exists( 'id', $shipping )
				? $this->parse_positive_integer_id( $shipping['id'] )
				: 0;
			if ( $remote_shipping_id > 0 && $remote_shipping_id === $shipping_id ) {
				return $shipping_id;
			}
		}

		return new WP_Error( 'mobo_core_shipping_id_not_available', 'شناسه روش ارسال انتخاب‌شده در لیست روش‌های ارسال ' . $this->order_brand( $order ) . ' موجود نیست: ' . $shipping_id );
	}

	private function build_mobo_order_stage_payload( $details, $shipping_id, $mode, $gateway_id ) {
		$provider = $this->get_mobo_provider();
		if ( $provider instanceof Mobo_Core_Provider_Interface ) {
			return $provider->build_order_stage_payload( $details, $shipping_id, $mode, $gateway_id );
		}
		$payload = is_array( $details ) ? $details : array();
		$payload['shipping_id'] = absint( $shipping_id );
		$payload['mode']        = sanitize_key( (string) $mode );
		$payload['gateway_id']  = null === $gateway_id ? null : absint( $gateway_id );
		return $payload;
	}

	private function order_mobo_request( $order, $method, $path, $payload, $step, $allow_auth_retry = true ) {

		$this->irreversible_request = in_array( (string) $step, array( 'cart_checkout', 'cart_payment_wallet' ), true );
		$this->irreversible_step    = $this->irreversible_request ? (string) $step : '';
		try {
			$response = $this->order_mobo_request_inner( $order, $method, $path, $payload, $step, $allow_auth_retry );
		} finally {
			$this->irreversible_request = false;
			$this->irreversible_step    = '';
		}
		return $response;
	}

	private function order_mobo_request_inner( $order, $method, $path, $payload, $step, $allow_auth_retry = true ) {

		$response = $this->mobo_request( $method, $path, $payload );
		if ( $allow_auth_retry && $this->is_auth_error_response( $response ) ) {
			$this->append_order_log( $order, $step . '_auth_retry', array(
				'httpStatus' => is_wp_error( $response ) ? 0 : absint( wp_remote_retrieve_response_code( $response ) ),
				'response'   => is_wp_error( $response ) ? array( 'error' => $response->get_error_message() ) : $this->sanitize_order_response_body( wp_remote_retrieve_body( $response ) ),
			) );
			$auth = $this->ensure_mobo_authenticated( true );
			if ( is_wp_error( $auth ) ) {
				$this->append_order_log( $order, $step . '_auth_failed', array( 'error' => $auth->get_error_message() ) );
				return new WP_Error(
					'mobo_core_order_auth_retry_failed',
					$auth->get_error_message(),
					array(
						'originalCode'            => $auth->get_error_code(),
						'requestMayHaveReachedServer' => false,
					)
				);
			}
			$this->append_order_log( $order, $step . '_auth_success', array( 'cookieJar' => $this->mask_cookie_jar( $this->get_mobo_cookie_jar() ) ) );
			$response = $this->mobo_request( $method, $path, $payload );
		}

		$this->append_order_log( $order, $step, array(
			'method'     => strtoupper( (string) $method ),
			'path'       => $this->sanitize_mobo_log_path( $path ),
			'httpStatus' => is_wp_error( $response ) ? 0 : absint( wp_remote_retrieve_response_code( $response ) ),
			'cookieJar'  => $this->mask_cookie_jar( $this->get_mobo_cookie_jar() ),
			'payload'    => $this->sanitize_order_log_value( $payload ),
			'response'   => is_wp_error( $response ) ? array( 'error' => $response->get_error_message() ) : $this->sanitize_order_response_body( wp_remote_retrieve_body( $response ) ),
		) );

		if ( ! $allow_auth_retry && $this->is_auth_error_response( $response ) ) {
			return new WP_Error(
				'mobo_core_order_auth_required',
				'Mobo session requires a new login; the request was not processed.',
				array(
					'httpStatus'                  => absint( wp_remote_retrieve_response_code( $response ) ),
					'requestMayHaveReachedServer' => false,
				)
			);
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = absint( wp_remote_retrieve_response_code( $response ) );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'mobo_core_http_error',
				'Mobo API returned HTTP ' . $code . ' for ' . $this->sanitize_mobo_log_path( $path ),
				array(
					'httpStatus' => $code,
					'path'       => $this->sanitize_mobo_log_path( $path ),
				)
			);
		}

		return $response;
	}

	/**
	 * Decide whether a payment error can safely be retried automatically.
	 * Transport failures and server-side/timeout-style responses occur after the
	 * irreversible payment request may have reached Mobo, so they are ambiguous.
	 *
	 * @param WP_Error $error Payment request error.
	 * @return bool
	 */
	private function payment_error_is_ambiguous( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}

		$error_code = (string) $error->get_error_code();
		if ( in_array( $error_code, array( 'mobo_core_shared_cart_lock_lost', 'mobo_core_order_submission_lock_lost', 'mobo_core_shared_cart_lock_unavailable', 'mobo_core_shared_cart_upgrade_barrier', 'mobo_core_mobo_json_error', 'mobo_core_mobo_credentials_missing', 'mobo_core_mobo_login_http_error', 'mobo_core_mobo_login_missing_cookie', 'mobo_core_order_auth_retry_failed', 'mobo_core_clone_guard_blocked' ), true ) ) {
			return false;
		}

		if ( 'mobo_core_http_error' === $error_code ) {
			/* This classifier is called only after the irreversible Wallet POST. An
			 * HTTP error page/status is not proof that Mobo did not charge the wallet.
			 * Automatic replay is therefore forbidden for every non-2xx status. */
			return true;
		}

		/* A raw HTTP transport error means WordPress cannot prove whether Mobo handled the POST. */
		return true;
	}

	private function decode_mobo_response_json( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$raw  = (string) wp_remote_retrieve_body( $response );
		$json = json_decode( $raw, true );

		if ( ! is_array( $json ) ) {
			return new WP_Error( 'mobo_core_response_json_error', 'Mobo response was not valid JSON.' );
		}

		return $json;
	}

	/**
	 * Detect a WooCommerce business-state change that happened after the last
	 * reversible guard but before/while Mobo Wallet Payment completed. The remote
	 * purchase stays successful; this flag only prevents silent local divergence.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $expected_snapshot Snapshot immediately before remote work.
	 * @return bool True when divergence (or inability to verify) was recorded.
	 */
	private function mark_post_payment_order_divergence( $order_id, $expected_snapshot ) {
		$fresh = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null;
		if ( ! $fresh instanceof WC_Order ) {
			return true;
		}

		$expected_fingerprint = is_array( $expected_snapshot ) && isset( $expected_snapshot['fingerprint'] ) ? sanitize_text_field( (string) $expected_snapshot['fingerprint'] ) : '';
		$current_snapshot     = $this->build_order_submission_business_snapshot( $fresh );
		$current_fingerprint  = is_array( $current_snapshot ) && isset( $current_snapshot['fingerprint'] ) ? sanitize_text_field( (string) $current_snapshot['fingerprint'] ) : '';
		$reason               = '';

		if ( is_wp_error( $current_snapshot ) ) {
			$reason = 'post_payment_snapshot_failed:' . sanitize_key( (string) $current_snapshot->get_error_code() );
		} elseif ( '' === $expected_fingerprint || '' === $current_fingerprint ) {
			$reason = 'post_payment_fingerprint_missing';
		} elseif ( ! hash_equals( $expected_fingerprint, $current_fingerprint ) ) {
			$reason = 'order_changed_after_final_guard';
		}

		$fresh->update_meta_data( '_mobo_order_purchase_business_fingerprint', $expected_fingerprint );
		$already_diverged = 'yes' === (string) $fresh->get_meta( '_mobo_order_post_payment_diverged', true );
		if ( '' === $reason ) {
			/* Post-payment divergence is sticky evidence. If a concurrent actor briefly
			 * changed the order and later changed it back, a later clean fingerprint must
			 * not erase the fact that manual review was already required. Likewise, do
			 * not clear the generic review flag owned by post-success hook failures. */
			$fresh->save();
			return $already_diverged;
		}

		$fresh->update_meta_data( '_mobo_order_post_payment_diverged', 'yes' );
		$fresh->update_meta_data( '_mobo_order_post_payment_diverged_at', time() );
		$fresh->update_meta_data( '_mobo_order_post_payment_divergence_reason', sanitize_key( $reason ) );
		$fresh->update_meta_data( '_mobo_order_requires_review', 'yes' );
		$fresh->save();
		$brand = $this->order_brand( $fresh );
		$fresh->add_order_note( 'هشدار: سفارش در ' . $brand . ' پرداخت و ثبت شد، اما وضعیت تجاری سفارش WooCommerce در فاصله بسیار کوتاه مرحله پرداخت تغییر کرده یا قابل تأیید نبود. این سفارش را دوباره به ' . $brand . ' ارسال نکنید؛ اقلام، تعداد، آدرس و روش ارسال با سفارش ' . $brand . ' تطبیق داده شوند.' );
		$this->append_order_log(
			$fresh,
			'order_post_payment_divergence',
			array(
				'reason'              => $reason,
				'expectedFingerprint' => $expected_fingerprint,
				'currentFingerprint'  => $current_fingerprint,
				'currentStatus'       => sanitize_key( (string) $fresh->get_status() ),
			)
		);
		return true;
	}

	private function mark_mobo_order_submission_success( $order, $mobo_order_id, $token, $shipping_id, $payment_json ) {
		if ( ! $order instanceof WC_Order || absint( $mobo_order_id ) <= 0 ) {
			return false;
		}

		$this->resolve_order_problems( $order );
		$order->update_meta_data( '_mobo_order_submitted', 'yes' );
		$order->update_meta_data( '_mobo_order_submit_status', 'success' );
		/* Orderbox defect 2: holds/reviews before the purchase are settled by it;
		 * a later post-payment divergence keeps its own flag. */
		$order->delete_meta_data( '_mobo_order_requires_review' );
		$order->delete_meta_data( '_mobo_order_stale_reason' );
		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$order->update_meta_data( '_mobo_order_submitted_at', time() );
		$order->update_meta_data( '_mobo_order_id', absint( $mobo_order_id ) );
		$order->update_meta_data( self::META_BOUGHT_FOR, absint( $order->get_id() ) ); // A copy carries another order's id.
		$order->update_meta_data( '_mobo_order_token', sanitize_text_field( (string) $token ) );
		$order->update_meta_data( '_mobo_order_shipping_id', absint( $shipping_id ) );
		$order->update_meta_data( '_mobo_order_paid', ! empty( $payment_json['paid'] ) && $this->to_bool( $payment_json['paid'] ) ? 'yes' : 'no' );
		$pending_business_fingerprint = sanitize_text_field( (string) $order->get_meta( '_mobo_order_pending_business_fingerprint', true ) );
		if ( '' !== $pending_business_fingerprint ) { $order->update_meta_data( '_mobo_order_purchase_business_fingerprint', $pending_business_fingerprint ); }
		$order->delete_meta_data( '_mobo_order_last_error_code' );
		$order->delete_meta_data( '_mobo_order_last_error' );
		$order->delete_meta_data( '_mobo_order_failed_at' );
		$order->delete_meta_data( '_mobo_order_uncertain_at' );
		$this->clear_order_defer_backoff_meta( $order );
		foreach ( array( '_mobo_order_pending_stage', '_mobo_order_pending_attempt_key', '_mobo_order_pending_updated_at', '_mobo_order_pending_token', '_mobo_order_pending_token_sha256', '_mobo_order_pending_remote_id', '_mobo_order_pending_shipping_id', '_mobo_order_pending_business_fingerprint' ) as $pending_key ) {
			$order->delete_meta_data( $pending_key );
		}
		$saved_id = absint( $order->save() );
		if ( $saved_id <= 0 ) {
			return false;
		}

		$fresh = wc_get_order( $saved_id );
		if ( ! $fresh instanceof WC_Order
			|| 'yes' !== (string) $fresh->get_meta( '_mobo_order_submitted', true )
			|| absint( $fresh->get_meta( '_mobo_order_id', true ) ) !== absint( $mobo_order_id )
		) {
			return false;
		}

		$this->record_submission_in_ledger( absint( $fresh->get_id() ), absint( $mobo_order_id ), $fresh );
		$fresh->add_order_note( sprintf( 'اقلام سفارش با موفقیت در %2$s ثبت شدند. Mobo Order ID: %1$s', absint( $mobo_order_id ), $this->order_brand( $fresh ) ) );
		$fresh_scope = $this->get_order_mobo_item_scope( $fresh );
		if ( 'mixed' === sanitize_key( (string) ( $fresh_scope['status'] ?? '' ) ) ) {
			$fresh->add_order_note( sprintf( 'سفارش ترکیبی: فقط اقلام %1$s از %1$s خریده شد و به آدرس مشتری ارسال می‌شود. بقیه اقلام را خودتان ارسال کنید؛ وضعیت سفارش «در حال انجام» می‌ماند.', self::scope_brand( $fresh_scope ) ) );
		}
		$this->append_order_log( $fresh, 'order_submission_success', array( 'moboOrderId' => absint( $mobo_order_id ), 'shippingId' => absint( $shipping_id ) ) );
		return true;
	}

	/**
	 * B2-4: compare the remote order (Details after Shipping) with the verified
	 * Source cart snapshot before Wallet. Checks whatever the response exposes:
	 *  - lines (variant, quantity, unit price): the variant set and quantities
	 *    must equal the order's Mobo items; no unit price may exceed the verified
	 *    snapshot price;
	 *  - total: must not exceed the verified cart total plus the chosen
	 *    shipping option's price (only when both are readable).
	 *
	 * @return array{linesChecked:bool,totalChecked:bool,mismatch:string}
	 */
	private function verify_payment_details_against_snapshot( $details, $snapshot, $items, $shipping_id, $shippings_json ) {
		$out     = array( 'linesChecked' => false, 'totalChecked' => false, 'mismatch' => '' );
		$details = is_array( $details ) ? $details : array();
		$expected_qty = array();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			$key = (string) absint( isset( $item['portalVariantId'] ) ? $item['portalVariantId'] : 0 );
			if ( '0' !== $key ) {
				$expected_qty[ $key ] = ( isset( $expected_qty[ $key ] ) ? $expected_qty[ $key ] : 0.0 ) + (float) ( isset( $item['quantity'] ) ? $item['quantity'] : 0 );
			}
		}
		$snapshot_price = array();
		$snapshot_rows  = isset( $snapshot['cart']['items'] ) && is_array( $snapshot['cart']['items'] ) ? $snapshot['cart']['items'] : array();
		foreach ( $snapshot_rows as $row ) {
			$vid = self::detail_row_variant_id( $row );
			if ( $vid > 0 && class_exists( 'Mobo_Core_Order_Price_Review' ) ) {
				$price = Mobo_Core_Order_Price_Review::extract_remote_unit_price( $row );
				if ( null !== $price['price'] ) {
					$snapshot_price[ (string) $vid ] = $price['price'];
				}
			}
		}

		$lines = array();
		foreach ( array( 'items', 'order_items', 'orderItems', 'products', 'lines' ) as $key ) {
			if ( isset( $details[ $key ] ) && is_array( $details[ $key ] ) && ! empty( $details[ $key ] ) ) {
				$lines = $details[ $key ];
				break;
			}
		}
		if ( empty( $lines ) && isset( $details['cart']['items'] ) && is_array( $details['cart']['items'] ) ) {
			$lines = $details['cart']['items'];
		}
		if ( ! empty( $lines ) ) {
			$out['linesChecked'] = true;
			$seen = array();
			foreach ( $lines as $row ) {
				$vid = self::detail_row_variant_id( $row );
				if ( $vid <= 0 ) {
					$out['mismatch'] = 'unreadable_line';
					return $out;
				}
				$key = (string) $vid;
				$qty = 0.0;
				foreach ( array( 'quantity', 'count', 'qty' ) as $qk ) {
					if ( is_array( $row ) && isset( $row[ $qk ] ) && is_numeric( $row[ $qk ] ) ) {
						$qty = (float) $row[ $qk ];
						break;
					}
				}
				$seen[ $key ] = ( isset( $seen[ $key ] ) ? $seen[ $key ] : 0.0 ) + $qty;
				if ( class_exists( 'Mobo_Core_Order_Price_Review' ) && isset( $snapshot_price[ $key ] ) ) {
					$price = Mobo_Core_Order_Price_Review::extract_remote_unit_price( $row );
					if ( null !== $price['price'] && ! Mobo_Core_Order_Price_Review::decimal_lte( $price['price'], $snapshot_price[ $key ] ) ) {
						$out['mismatch'] = 'price_increased:' . $key;
						return $out;
					}
				}
			}
			ksort( $seen );
			ksort( $expected_qty );
			if ( array_keys( $seen ) !== array_keys( $expected_qty ) ) {
				$out['mismatch'] = 'items_differ';
				return $out;
			}
			foreach ( $expected_qty as $key => $qty ) {
				if ( abs( $seen[ $key ] - $qty ) > 0.0001 ) {
					$out['mismatch'] = 'quantity_differs:' . $key;
					return $out;
				}
			}
		}

		$detail_total   = self::first_money_value( $details, array( 'total', 'total_price', 'totalPrice', 'payable', 'payable_price', 'payablePrice', 'final_price', 'finalPrice', 'amount' ) );
		$cart           = isset( $snapshot['cart'] ) && is_array( $snapshot['cart'] ) ? $snapshot['cart'] : array();
		$snapshot_total = self::first_money_value( $cart, array( 'total', 'total_price', 'totalPrice', 'payable', 'payable_price', 'payablePrice', 'final_price', 'finalPrice', 'amount' ) );
		$shipping_price = null;
		foreach ( self::shipping_option_rows( $shippings_json ) as $option ) {
			if ( is_array( $option ) && isset( $option['id'] ) && absint( $option['id'] ) === absint( $shipping_id ) ) {
				$shipping_price = self::first_money_value( $option, array( 'price', 'cost', 'amount', 'shipping_price', 'shippingPrice' ) );
				break;
			}
		}
		if ( null !== $detail_total && null !== $snapshot_total && null !== $shipping_price && class_exists( 'Mobo_Core_Order_Price_Review' ) ) {
			$out['totalChecked'] = true;
			$bound = Mobo_Core_Order_Price_Review::canonical_decimal( (string) ( (float) $snapshot_total + (float) $shipping_price ) );
			if ( null !== $bound && ! Mobo_Core_Order_Price_Review::decimal_lte( $detail_total, $bound ) ) {
				$out['mismatch'] = 'total_exceeds_verified_cart_plus_shipping';
			}
		}
		return $out;
	}

	/** Variant id of one cart/Details row (several known shapes). @return int */
	private static function detail_row_variant_id( $row ) {
		if ( ! is_array( $row ) ) {
			return 0;
		}
		foreach ( array( array( 'product', 'variant', 'id' ), array( 'variant', 'id' ), array( 'variant_id' ), array( 'variantId' ), array( 'portal_variant_id' ) ) as $path ) {
			$value = $row;
			foreach ( $path as $segment ) {
				$value = is_array( $value ) && array_key_exists( $segment, $value ) ? $value[ $segment ] : null;
			}
			if ( is_scalar( $value ) && preg_match( '/^[1-9][0-9]{0,18}$/', (string) $value ) ) {
				return (int) $value;
			}
		}
		return 0;
	}

	/** First readable canonical money value among keys. @return string|null */
	private static function first_money_value( $container, $keys ) {
		if ( ! is_array( $container ) || ! class_exists( 'Mobo_Core_Order_Price_Review' ) ) {
			return null;
		}
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $container ) && is_scalar( $container[ $key ] ) && '' !== (string) $container[ $key ] ) {
				$value = Mobo_Core_Order_Price_Review::canonical_decimal( $container[ $key ] );
				if ( null !== $value ) {
					return $value;
				}
			}
		}
		return null;
	}

	/** Shipping option rows of a Shippings response. @return array */
	private static function shipping_option_rows( $json ) {
		if ( ! is_array( $json ) ) {
			return array();
		}
		foreach ( array( 'shippings', 'shipping_methods', 'items', 'data', 'details' ) as $key ) {
			if ( isset( $json[ $key ] ) && is_array( $json[ $key ] ) ) {
				return array_values( $json[ $key ] );
			}
		}
		return array_values( array_filter( $json, 'is_array' ) );
	}

	/**
	 * Whether a pre-purchase dependency error is an outage (retry later) rather
	 * than a definitive answer: transport/timeout, network backoff, retryable
	 * failure class, or HTTP 5xx/408/429.
	 *
	 * @param WP_Error $error Error.
	 * @return bool
	 */
	private function preflight_error_is_outage( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$code = strtolower( (string) $error->get_error_code() );
		foreach ( array( 'backoff', 'transport', 'http_request_failed', 'timeout', 'unavailable', 'upstream' ) as $needle ) {
			if ( false !== strpos( $code, $needle ) ) {
				return true;
			}
		}
		$data = $error->get_error_data();
		if ( is_array( $data ) ) {
			if ( ! empty( $data['retryable'] ) || in_array( (string) ( $data['failureClass'] ?? '' ), array( 'timeout', 'upstream_failure', 'rate_limited', 'transport_failure', 'connection_failed', 'dns_failure' ), true ) ) {
				return true;
			}
			foreach ( array( 'status', 'httpStatus', 'http_status' ) as $key ) {
				$status = absint( $data[ $key ] ?? 0 );
				if ( $status >= 500 || 408 === $status || 429 === $status ) {
					return true;
				}
			}
		}
		return 1 === preg_match( '/\bHTTP (5\d\d|408|429)\b/', (string) $error->get_error_message() );
	}

	/**
	 * Lookup key of a submission code: WP_Error codes carry the internal
	 * "mobo_core_" prefix, the Persian tables are keyed without it.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	private static function normalize_submission_code( $code ) {
		$code = sanitize_key( (string) $code );
		return 0 === strpos( $code, 'mobo_core_' ) ? substr( $code, 10 ) : $code;
	}

	/**
	 * Persian label of a submission outcome code (admin notes/order box). Only
	 * Persian text: the raw code stays in the order's technical details
	 * (_mobo_order_last_error_code / log), never in the main text.
	 *
	 * @param string        $code Code.
	 * @param string        $detail Original message (may be English).
	 * @param WC_Order|null $order Order (10.34.86: its Connection's brand in the label).
	 * @return string
	 */
	private function persian_submission_message( $code, $detail = '', $order = null ) {
		$code           = self::normalize_submission_code( $code );
		$detail         = sanitize_text_field( (string) $detail );
		$label          = $this->persian_reason_label( $code, null, $order );
		$persian_detail = '' !== $detail && preg_match( '/[\x{0600}-\x{06FF}]/u', $detail ) && false === strpos( $detail, $label ) ? ' — ' . $detail : '';
		return $label . $persian_detail;
	}

	/**
	 * Persian label of one submission / deferral reason code, with a safe
	 * Persian fallback for unknown codes (UI audit 2/16).
	 *
	 * @param string        $code Code (with or without the mobo_core_ prefix).
	 * @param string|null   $fallback Label for unknown codes (null: generic).
	 * @param WC_Order|null $order Order (10.34.86: its Connection's brand).
	 * @return string
	 */
	private function persian_reason_label( $code, $fallback = null, $order = null ) {
		$code   = self::normalize_submission_code( $code );
		$b      = $this->order_brand( $order );
		$labels = array(
			'money_policy_unavailable'                => 'کنترل واحد پول در دسترس نیست',
			'order_currency_mismatch'                 => 'ارز سفارش با ارز فعلی فروشگاه یکسان نیست',
			'money_contract_incompatible'             => 'قرارداد پولی اتصال با فروشگاه سازگار نیست',
			'money_contract_pending'                  => 'قرارداد پولی اتصال هنوز از پنل ' . $b . ' دریافت نشده است',
			'connection_not_provisioned'              => 'اتصال این سفارش غیرفعال است یا Provision نشده است',
			'checkout_payload_failed'                 => 'اطلاعات لازم برای ثبت سفارش (فرستنده، گیرنده یا آدرس) کامل نیست',
			'provider_cart_strategy_unsupported'      => 'منبع از بازسازی امن سبد پشتیبانی نمی‌کند',
			'business_snapshot_failed'                => 'ثبت تصویر قبل از خرید سفارش انجام نشد',
			'cart_lock_busy'                          => 'سبد مشترک ' . $b . ' در حال استفاده بود',
			'location_resolver_unavailable'           => 'سرویس مرکزی تطبیق آدرس پاسخ قابل استفاده نداد',
			'variant_attribute_mismatch'              => 'تنوع قلم سفارش با انتخاب مشتری یکسان نیست',
			'shared_cart_race_persistent'             => 'سبد مشترک ' . $b . ' مدام توسط فروشگاه دیگری تغییر می‌کند',
			'shared_cart_race'                        => 'سبد مشترک ' . $b . ' هم‌زمان توسط فروشگاه دیگری روی همین حساب تغییر کرد',
			'checkout_auth_changed'                   => 'نشست ' . $b . ' هنگام ثبت سفارش عوض شد',
			'purchase_time_budget_low'                => 'زمان این درخواست برای ثبت امن سفارش کافی نبود',
			'attempt_interrupted_before_checkout'     => 'تلاش قبلی پیش از ثبت سفارش در ' . $b . ' متوقف شد',
			'money_unit_checkout_blocked'             => 'واحد پول منبع با فروشگاه یکسان نیست',
			'login_failed'                            => 'ورود به حساب ' . $b . ' انجام نشد',
			'cart_clear_failed'                       => 'پاک‌سازی سبد ' . $b . ' انجام نشد',
			'cart_add_transport'                      => 'افزودن کالا به سبد ' . $b . ' به‌دلیل خطای ارتباط انجام نشد',
			'cart_add_failed'                         => $b . ' افزودن کالا به سبد را رد کرد (احتمالاً ناموجود)',
			'cart_snapshot_failed'                    => 'خواندن سبد ' . $b . ' انجام نشد',
			'cart_compare_failed'                     => 'سبد ' . $b . ' با سفارش یکسان نبود',
			'checkout_token_missing'                  => 'شناسه سبد ' . $b . ' دریافت نشد',
			'checkout_checkpoint_persist_failed'      => 'ذخیره وضعیت قبل از ثبت سفارش انجام نشد',
			'checkout_failed'                         => 'ثبت سفارش در ' . $b . ' انجام نشد',
			'checkout_not_success'                    => $b . ' ثبت سفارش را رد کرد',
			'local_validation_failed'                 => 'اطلاعات اقلام سفارش برای ارسال کامل نیست',
			'non_mobo_items_in_order'                 => 'سفارش کالای خارج از ' . $b . ' دارد',
			'mobo_identity_incomplete'                => 'شناسه اقلام در ' . $b . ' هنوز همگام نشده است',
			'price_guard_unavailable'                 => 'کنترل قیمت در دسترس نیست',
			'location_resolution_pending'             => 'آدرس سفارش هنوز با شهرهای ' . $b . ' تطبیق داده نشده است',
			'location_service_unavailable'            => 'سرویس تطبیق آدرس موقتاً در دسترس نبود',
			'checkout_result_uncertain'               => 'پاسخ ثبت سفارش در ' . $b . ' دریافت نشد',
			'checkout_committed_details_unavailable'  => 'سفارش احتمالاً در ' . $b . ' ساخته شد ولی جزئیات آن خوانده نشد',
			'checkout_reconciliation_inconclusive'    => 'شناسه سفارش ' . $b . ' از پاسخ قابل تشخیص نبود',
			'remote_order_checkpoint_failed'          => 'شناسه سفارش ' . $b . ' به‌صورت پایدار ذخیره نشد',
			'remote_order_shipping_options_unavailable' => 'روش‌های ارسال سفارش ' . $b . ' خوانده نشد',
			'remote_order_shipping_resolution_failed' => 'روش ارسال ' . $b . ' قابل انتخاب نبود',
			'remote_order_shipping_request_uncertain' => 'ثبت روش ارسال در ' . $b . ' تأیید نشد',
			'remote_order_shipping_response_unreadable' => 'پاسخ ثبت روش ارسال قابل خواندن نبود',
			'remote_order_shipping_rejected'          => $b . ' روش ارسال را رد کرد',
			'mobo_order_id_changed_before_payment'    => 'شناسه سفارش ' . $b . ' پیش از پرداخت تغییر کرد',
			'mobo_order_id_missing_before_payment'    => 'شناسه سفارش ' . $b . ' پیش از پرداخت مشخص نبود',
			'pre_payment_checkpoint_failed'           => 'ذخیره وضعیت پیش از پرداخت انجام نشد',
			'order_connection_changed_before_payment' => 'اتصال سفارش پیش از پرداخت تغییر کرد',
			'payment_guard_persist_failed'            => 'قفل ایمنی پیش از پرداخت ذخیره نشد',
			'payment_checkpoint_persist_failed'       => 'ذخیره وضعیت پرداخت انجام نشد',
			'post_checkout_mismatch'                  => 'سفارش ساخته‌شده در ' . $b . ' با سبد تأییدشده یکسان نیست',
			'paid_remote_order_mismatch'              => 'سفارش ' . $b . ' پرداخت شده اما اقلام آن با این سفارش یکسان نیست',
			'already_bought_per_ledger'               => 'این سفارش طبق دفتر خرید قبلاً خریده شده است',
			'payment_guard_present'                   => 'قفل ایمنی پرداخت از تلاش قبلی باقی مانده است',
			'submission_state_uncertain'              => 'نتیجه آخرین تلاش نامشخص است',
			'order_not_processing'                    => 'سفارش در وضعیت «در حال انجام» نیست',
			'wallet_balance_insufficient'             => 'موجودی کیف پول ' . $b . ' برای این سفارش کافی نیست',
			'invalid_order'                           => 'سفارش پیدا نشد',
			'order_not_mobo'                          => 'این سفارش محصول ' . $b . ' ندارد',
			'order_scope_not_submittable'             => 'این سفارش طبق تنظیمات فعلی قابل ارسال به ' . $b . ' نیست',
			'order_scope_invalid'                     => 'هویت یک قلم سفارش در ' . $b . ' نامشخص است',
			'order_connection_context_missing'        => 'اتصال مالک این سفارش در دسترس نیست',
			'order_connection_context_mismatch'       => 'اتصال مالک این سفارش با اتصال فعال یکسان نیست',
			'order_connection_changed'                => 'تنظیمات اتصال هنگام ثبت سفارش تغییر کرد',
			'clone_guard_blocked'                     => 'این سایت نسخه کپی/staging تشخیص داده شده و خرید از ' . $b . ' متوقف است',
			'order_submission_busy'                   => 'یک تلاش دیگر هم‌زمان در حال ثبت همین سفارش است',
			'order_submission_lock_unavailable'       => 'قفل ایمنی ثبت سفارش در دسترس نبود',
			'order_submission_lock_lost'              => 'قفل ایمنی ثبت سفارش از دست رفت',
			'order_submission_superseded'             => 'وضعیت سفارش هم‌زمان توسط اجرای دیگری تغییر کرد',
			'order_submission_uncertain'              => 'نتیجه تلاش قبلی نامشخص است و باید پیش از ارسال دوباره در پنل ' . $b . ' بررسی شود',
			'order_submission_state_persist_failed'   => 'ذخیره وضعیت سفارش انجام نشد',
			'order_submission_stale_hold'             => 'سفارش برای تصمیم مدیر نگه داشته شد',
			'order_submission_address_hold'           => 'سفارش تا روشن شدن آدرس نگه داشته شد',
			'order_submission_shipping_hold'          => 'سفارش تا نگاشت روش ارسال نگه داشته شد',
			'order_submission_deferred'               => 'ثبت سفارش موقتاً به تعویق افتاد',
			'order_submission_price_review'           => 'سفارش برای بررسی اختلاف قیمت نگه داشته شد',
			'order_submission_aborted'                => 'ثبت سفارش پیش از پرداخت متوقف شد',
			'order_submission_failed'                 => 'ثبت سفارش در ' . $b . ' ناموفق بود',
			'order_payment_guard_clear_failed'        => 'قفل ایمنی پرداخت پاک نشد',
			'order_remote_checkpoint_clear_failed'    => 'وضعیت تلاش قبلی در ' . $b . ' پاک نشد',
		);
		if ( isset( $labels[ $code ] ) ) {
			return $labels[ $code ];
		}
		if ( null !== $fallback ) {
			return (string) $fallback;
		}
		return 0 === strpos( $code, 'payment' ) ? 'نتیجه پرداخت کیف پول ' . $b . ' نامشخص است' : 'خطا در ثبت سفارش در ' . $b;
	}

	/**
	 * Persian label of a stored _mobo_order_submit_status (UI audit 16), with a
	 * safe Persian fallback; never the raw key in owner-facing text.
	 *
	 * @param string $status Stored status.
	 * @param string $brand  10.34.86: the order's Source brand ('' = site_brand()).
	 * @return string
	 */
	private static function persian_submit_status_label( $status, $brand = '' ) {
		$status = sanitize_key( (string) $status );
		$labels = array(
			'queued'                      => 'در صف ارسال',
			'running'                     => 'در حال ارسال',
			'recovering'                  => 'در حال بازیابی',
			'success'                     => 'خریداری‌شده',
			'failed'                      => 'ارسال ناموفق',
			'aborted'                     => 'متوقف‌شده پیش از پرداخت',
			'uncertain'                   => 'نتیجه نامشخص',
			'price_review'                => 'نیازمند بررسی اختلاف قیمت',
			'stale_released'              => 'تأییدشده برای ارسال',
			'dismissed_stale'             => 'ردشده توسط مدیر',
			'not_mobo'                    => 'خارج از ' . ( '' !== (string) $brand ? (string) $brand : self::site_brand() ),
			'blocked_clone'               => 'نگه‌داشته (سایت کپی)',
			'held_stale'                  => 'نگه‌داشته برای تصمیم مدیر',
			self::COMPLETED_REVIEW_STATUS => 'تکمیل‌شده پیش از خرید',
			self::UNPAID_REVIEW_STATUS    => 'پرداخت در محل؛ منتظر تأیید',
			self::ADDRESS_HOLD_STATUS     => 'منتظر تعیین تکلیف آدرس',
			self::SHIPPING_HOLD_STATUS    => 'منتظر نگاشت روش ارسال',
			'held_refunded'               => 'نگه‌داشته (بازپرداخت‌شده)',
			'held_no_send'                => 'نگه‌داشته در نسخه آزمایشی',
		);
		if ( isset( $labels[ $status ] ) ) {
			return $labels[ $status ];
		}
		if ( 0 === strpos( $status, 'blocked_' ) ) {
			return 'مسدود برای ارسال';
		}
		return 0 === strpos( $status, 'held_' ) ? 'نگه‌داشته برای بررسی' : 'وضعیت نامشخص';
	}

	/** Owner-facing date/time: Jalali, Tehran time (Mobo_Core_Iran_Date). */
	private static function admin_datetime_label( $timestamp ) {
		$timestamp = absint( $timestamp );
		if ( class_exists( 'Mobo_Core_Iran_Date' ) ) {
			return Mobo_Core_Iran_Date::format( 'Y/m/d H:i', $timestamp );
		}
		return function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i', $timestamp ) : gmdate( 'Y-m-d H:i', $timestamp ) . ' UTC';
	}

	/**
	 * UI audit 2: order note for an administrator Send/Retry that returned an
	 * error. A price review always writes its own note; a deferral only for a
	 * new reason (defer count 1), so a repeated or exception deferral gets a
	 * short note here. Existing purchase data is not reported as a failure.
	 *
	 * @param WP_Error      $error Result.
	 * @param WC_Order|null $order Fresh order (defer count), optional.
	 * @return string Note ('' = none).
	 */
	private function admin_retry_outcome_note( $error, $order = null ) {
		if ( ! is_wp_error( $error ) ) {
			return '';
		}
		$code = self::normalize_submission_code( $error->get_error_code() );
		$data = $error->get_error_data();
		if ( 'order_submission_price_review' === $code ) {
			return '';
		}
		if ( 'order_submission_deferred' === $code ) {
			$next = is_array( $data ) ? absint( $data['nextAttemptAt'] ?? 0 ) : 0;
			if ( $next <= 0 ) {
				return sprintf( 'ارسال دستی به %1$s به تعویق افتاد؛ وضعیت فعلی را در کادر «ثبت سفارش در %1$s» ببینید.', $this->order_brand( $order ) );
			}
			if ( $order instanceof WC_Order && 1 === absint( $order->get_meta( '_mobo_order_submit_defer_count', true ) ) ) {
				return ''; // defer_mobo_order_submission() already wrote the note for this new reason.
			}
			return sprintf(
				'ارسال دستی به %3$s موقتاً به تعویق افتاد: %1$s. تلاش بعدی خودکار حدود %2$s انجام می‌شود.',
				$this->persian_reason_label( (string) ( $data['reason'] ?? '' ), 'علت موقت', $order ),
				self::admin_datetime_label( $next ),
				$this->order_brand( $order )
			);
		}
		if ( 'order_submission_superseded' === $code ) {
			return is_array( $data ) && 'already_sent' === (string) ( $data['reason'] ?? '' )
				? sprintf( 'ارسال دستی اجرا نشد: داده‌ی خرید %1$s برای این سفارش ثبت شده است و خرید دوباره‌ای انجام نشد. سفارش %1$s را در پنل %1$s بررسی کنید.', $this->order_brand( $order ) )
				: 'ارسال دستی اجرا نشد: وضعیت سفارش هم‌زمان تغییر کرد و برای جلوگیری از خرید تکراری این درخواست کنار گذاشته شد. صفحه را تازه کنید و وضعیت فعلی را ببینید.';
		}
		return 'ارسال دستی به ' . $this->order_brand( $order ) . ' انجام نشد: ' . $this->persian_submission_message( $code, $error->get_error_message(), $order );
	}

	/**
	 * UI audit 4: "this order costs Y in Mobo" from the order's last wallet
	 * pre-check log entry ('' when unknown), in the Connection's Source unit.
	 * The wallet balance itself is not shown: its unit is not verified (the
	 * pre-check compares balance x 10 < cart total). No API call.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $connection_id Owning Connection.
	 * @return string
	 */
	private function wallet_shortfall_amounts_text( $order, $connection_id ) {
		if ( ! $order instanceof WC_Order || ! class_exists( 'Mobo_Core_Order_Price_Review' ) ) {
			return '';
		}
		$log   = $order->get_meta( '_mobo_order_submission_log', true );
		$check = array();
		foreach ( array_reverse( is_array( $log ) ? $log : array() ) as $entry ) {
			if ( is_array( $entry ) && 'wallet_balance_precheck' === (string) ( $entry['action'] ?? '' ) ) {
				$check = isset( $entry['context'] ) && is_array( $entry['context'] ) ? $entry['context'] : array();
				break;
			}
		}
		$needed = Mobo_Core_Order_Price_Review::format_amount( $check['carttotal'] ?? ( $check['cartTotal'] ?? '' ) );
		$unit   = '';
		if ( class_exists( 'Mobo_Core_Money_Policy' ) && method_exists( 'Mobo_Core_Money_Policy', 'get_source_contract' ) && $connection_id > 0 ) {
			$contract = Mobo_Core_Money_Policy::get_source_contract( absint( $connection_id ) );
			$unit     = Mobo_Core_Order_Price_Review::unit_label( is_array( $contract ) ? (string) ( $contract['unit'] ?? '' ) : '' );
		}
		if ( '' === $needed || '' === $unit ) {
			return ''; // An amount without its known unit could mislead the top-up.
		}
		return sprintf( 'مبلغ این سفارش در %3$s: %1$s %2$s.', $needed, $unit, self::source_brand( $connection_id ) );
	}

	/**
	 * UI audit 18: seconds left in which the held order recovery sweep would
	 * still re-send a "mobo_identity_incomplete" order (0 = it will not).
	 * Mirrors the sweep: processing, no remote attempt / purchase data, under
	 * MAX_AUTO_RECHECKS, created inside the sweep window (unknown date = no),
	 * automatic ordering on for the order's own Connection, no restore hold,
	 * no clone guard.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	private function identity_incomplete_retry_seconds_left( $order ) {
		if ( ! $order instanceof WC_Order || 'processing' !== sanitize_key( (string) $order->get_status() ) ) {
			return 0;
		}
		if ( $this->order_was_already_sent_to_mobo( $order ) || 'none' !== $this->get_order_submission_attempt_state( $order ) ) {
			return 0;
		}
		$max = class_exists( 'Mobo_Core_Order_Price_Review' ) ? Mobo_Core_Order_Price_Review::MAX_AUTO_RECHECKS : 3;
		if ( absint( $order->get_meta( '_mobo_order_auto_recheck_count', true ) ) >= $max ) {
			return 0;
		}
		$created = method_exists( $order, 'get_date_created' ) ? $order->get_date_created() : null;
		$created = is_object( $created ) && method_exists( $created, 'getTimestamp' ) ? (int) $created->getTimestamp() : 0;
		if ( $created <= 0 || $this->clone_guard_blocks_purchase() ) {
			return 0;
		}
		$scope         = $this->get_order_mobo_item_scope( $order );
		$connection_id = absint( $scope['connectionId'] ?? 0 );
		if ( $connection_id <= 0 || ! $this->order_scope_is_submittable( $scope ) ) {
			return 0;
		}
		$run = function () use ( $created ) {
			if ( ! $this->is_order_submission_enabled() || $this->restore_hold_active() ) {
				return 0;
			}
			$window = min( self::RECOVERY_SWEEP_MAX_AGE_DAYS * DAY_IN_SECONDS, $this->max_auto_submit_age_seconds() );
			return max( 0, $window - ( time() - $created ) );
		};
		return absint( class_exists( 'Mobo_Core_Connection_Context' ) ? Mobo_Core_Connection_Context::run( $connection_id, $run ) : $run() );
	}

	/** Persian duration ("6 ساعت" / "3 روز"), rounded up. */
	private static function persian_duration_label( $seconds ) {
		$seconds = absint( $seconds );
		return $seconds < 2 * DAY_IN_SECONDS
			? max( 1, (int) ceil( $seconds / 3600 ) ) . ' ساعت'
			: (int) ceil( $seconds / DAY_IN_SECONDS ) . ' روز';
	}

	/** Diagnostics counter of submission outcomes (health + admin). */
	private function bump_order_outcome_counter( $kind ) {
		$counters = get_option( 'mobo_core_order_outcome_counters', array() );
		$counters = is_array( $counters ) ? $counters : array();
		$kind     = sanitize_key( (string) $kind );
		$counters[ $kind ] = absint( $counters[ $kind ] ?? 0 ) + 1;
		$counters[ $kind . 'LastAt' ] = time();
		update_option( 'mobo_core_order_outcome_counters', $counters, false );
	}

	/**
	 * Owner requirement (problem registry): order dead ends are reported to the
	 * Backend health payload. Order id and technical codes only - never names,
	 * addresses, phones or e-mails.
	 *
	 * @param WC_Order|int $order Order.
	 * @param string       $code Problem code.
	 * @param string       $severity info|warn|error.
	 * @param string       $title Persian title.
	 * @param string       $detail Technical detail (redacted by the registry too).
	 * @param array        $data Extra technical data.
	 * @return void
	 */
	private function report_order_problem( $order, $code, $severity, $title, $detail = '', $data = array() ) {
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		$order_id = $order instanceof WC_Order ? absint( $order->get_id() ) : absint( $order );
		if ( $order_id <= 0 ) {
			return;
		}
		/* L5: under the order's Connection, the same one resolve_order_problems() uses. */
		$object = $order instanceof WC_Order ? $order : ( function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null );
		$scope  = $object instanceof WC_Order ? $this->get_order_mobo_item_scope( $object ) : array();
		Mobo_Core_Problem_Report::record(
			$code,
			array(
				'severity'      => $severity,
				'scope'         => 'order',
				'object_type'   => 'order',
				'object_id'     => $order_id,
				'connection_id' => absint( $scope['connectionId'] ?? 0 ),
				'title'       => $title,
				'detail'      => $detail,
				'data'        => array_merge( array( 'orderId' => $order_id ), is_array( $data ) ? $data : array() ),
			)
		);
	}

	/**
	 * The order left its dead end (sent, re-queued, dismissed, cancelled): its
	 * open order problems are resolved.
	 *
	 * @param WC_Order|int $order Order.
	 * @return void
	 */
	private function resolve_order_problems( $order ) {
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		$order_id = $order instanceof WC_Order ? absint( $order->get_id() ) : absint( $order );
		if ( $order_id <= 0 ) {
			return;
		}
		/* L5: problems are recorded under the order's Connection (the purchase runs
		 * in its context); resolve them there, not under the effective one. */
		$object = $order instanceof WC_Order ? $order : ( function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null );
		$scope  = $object instanceof WC_Order ? $this->get_order_mobo_item_scope( $object ) : array();
		$cid    = absint( $scope['connectionId'] ?? 0 );
		foreach ( self::ORDER_PROBLEM_CODES as $code ) {
			Mobo_Core_Problem_Report::resolve( $code, $order_id, $cid );
		}
	}

	/**
	 * B2-7: fingerprint of the WooCommerce address fields the Source contact is
	 * built from. Unchanged fingerprint = the location resolved before Checkout is
	 * still valid at the last pre-Wallet boundary (no second resolver call).
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function order_address_fingerprint( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return '';
		}
		$fields = array();
		foreach ( array( 'billing', 'shipping' ) as $group ) {
			foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone', 'email' ) as $field ) {
				$method = 'get_' . $group . '_' . $field;
				$fields[ $group . '_' . $field ] = method_exists( $order, $method ) ? (string) $order->$method() : '';
			}
		}
		return hash( 'sha256', (string) wp_json_encode( $fields ) );
	}

	/**
	 * B2-7: a Wallet without enough balance answers paid=false only AFTER Checkout
	 * created the remote order. Read the balance before Checkout. The balance unit
	 * is not verified (display-only observation), so only a shortfall under either
	 * Rial/Toman reading (balance x 10 < cart total) counts as short; any read
	 * problem never blocks a purchase.
	 *
	 * @param array $snapshot Verified Source cart snapshot.
	 * @return array{checked:bool,short:bool,balance:?string,cartTotal:?string,reason:string}
	 */
	private function wallet_balance_shortfall( $snapshot ) {
		$out = array( 'checked' => false, 'short' => false, 'balance' => null, 'cartTotal' => null, 'reason' => '' );
		if ( ! apply_filters( 'mobo_core_wallet_balance_precheck_enabled', true ) ) {
			$out['reason'] = 'disabled';
			return $out;
		}
		$cart  = is_array( $snapshot ) && isset( $snapshot['cart'] ) && is_array( $snapshot['cart'] ) ? $snapshot['cart'] : array();
		$total = self::first_money_value( $cart, array( 'total', 'total_price', 'totalPrice', 'payable', 'payable_price', 'payablePrice', 'final_price', 'finalPrice', 'amount' ) );
		if ( null === $total ) {
			$out['reason'] = 'cart_total_unreadable';
			return $out;
		}
		$out['cartTotal'] = (string) $total;
		try {
			$balance = $this->get_mobo_wallet_balance();
		} catch ( Throwable $e ) {
			$out['reason'] = 'balance_exception';
			return $out;
		}
		if ( is_wp_error( $balance ) ) {
			$out['reason'] = sanitize_key( (string) $balance->get_error_code() );
			return $out;
		}
		if ( ! is_numeric( $balance ) ) {
			$out['reason'] = 'balance_unreadable';
			return $out;
		}
		$out['checked'] = true;
		$out['balance'] = (string) $balance;
		$out['short']   = ( (float) $balance * 10 ) < (float) $total;
		return $out;
	}

	/** Problem registry: Source wallet too low to buy paid orders (site-level). */
	private function report_wallet_balance_check( $check ) {
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) || ! is_array( $check ) || empty( $check['checked'] ) ) {
			return;
		}
		if ( empty( $check['short'] ) ) {
			Mobo_Core_Problem_Report::resolve( 'wallet_balance_low', 'site' );
			return;
		}
		Mobo_Core_Problem_Report::record(
			'wallet_balance_low',
			array(
				'severity'    => 'error',
				'scope'       => 'config',
				'object_type' => 'site',
				'title'       => 'موجودی کیف پول ' . self::source_brand( 0 ) . ' برای خرید سفارش‌های پرداخت‌شده کافی نیست',
				'detail'      => 'Source wallet balance is below the verified cart total; orders are deferred before Checkout.',
				'data'        => array( 'balance' => $check['balance'], 'cartTotal' => $check['cartTotal'] ),
			)
		);
	}

	/**
	 * B2-7: the administrator confirms the existing remote order was cancelled on
	 * the Source. Only then may a new Checkout happen (normal retry afterwards).
	 * The typed remote order id must equal the durable one.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $typed_remote_id Remote order id typed by the administrator.
	 * @param int      $user_id Administrator.
	 * @return true|WP_Error
	 */
	private function confirm_remote_order_cancelled( $order, $typed_remote_id, $user_id ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_invalid_order', 'سفارش پیدا نشد.' );
		}
		if ( $this->order_was_already_sent_to_mobo( $order ) ) {
			return new WP_Error( 'mobo_core_order_already_sent', 'این سفارش در ' . $this->order_brand( $order ) . ' ثبت و پرداخت شده است؛ تأیید لغو انجام نشد.' );
		}
		$remote_id = absint( $order->get_meta( '_mobo_order_pending_remote_id', true ) );
		$state     = $this->get_order_submission_attempt_state( $order );
		if ( $remote_id <= 0 || ! in_array( $state, array( 'uncertain', 'running_stale' ), true ) ) {
			return new WP_Error( 'mobo_core_no_remote_order_to_cancel', 'برای این سفارش سفارش معلقی در ' . $this->order_brand( $order ) . ' ثبت نشده است.' );
		}
		if ( absint( $typed_remote_id ) !== $remote_id ) {
			return new WP_Error( 'mobo_core_remote_id_mismatch', 'شماره سفارش واردشده با سفارش ' . $this->order_brand( $order ) . ' این سفارش یکسان نیست.' );
		}
		if ( ! $this->clear_order_payment_guard( absint( $order->get_id() ) ) ) {
			return new WP_Error( 'mobo_core_order_payment_guard_clear_failed', 'نشانگر پرداخت این سفارش پاک نشد؛ دوباره امتحان کنید.' );
		}
		$order->update_meta_data( '_mobo_order_remote_cancelled', array( 'remoteOrderId' => $remote_id, 'userId' => absint( $user_id ), 'at' => time() ) );
		if ( ! $this->clear_order_remote_checkpoint( $order, true ) ) {
			return new WP_Error( 'mobo_core_order_remote_checkpoint_clear_failed', 'وضعیت سفارش قبلی ' . $this->order_brand( $order ) . ' پاک نشد؛ دوباره امتحان کنید.' );
		}
		$fresh = wc_get_order( absint( $order->get_id() ) );
		$fresh = $fresh instanceof WC_Order ? $fresh : $order;
		$fresh->delete_meta_data( '_mobo_order_submit_attempted' );
		$fresh->delete_meta_data( '_mobo_order_submit_attempted_at' );
		$fresh->update_meta_data( '_mobo_order_submit_status', 'failed' );
		$fresh->update_meta_data( '_mobo_order_last_error_code', 'remote_order_cancelled_by_admin' );
		$brand = $this->order_brand( $fresh );
		$fresh->update_meta_data( '_mobo_order_last_error', sprintf( 'مدیر تأیید کرد سفارش %2$s #%1$d در %2$s لغو شده است. برای خرید دوباره «ارسال مجدد به %2$s» را بزنید.', $remote_id, $brand ) );
		$fresh->save();
		$fresh->add_order_note( sprintf( 'مدیر (کاربر #%1$d) تأیید کرد سفارش %3$s #%2$d در پنل %3$s لغو شده است. سفارش تازه‌ای به‌صورت خودکار ساخته نمی‌شود؛ در صورت نیاز «ارسال مجدد به %3$s» را بزنید.', absint( $user_id ), $remote_id, $brand ) );
		/* The uncertain attempt kept its queue row for a reconciliation pass; while it
		 * exists the order box shows "in queue" and refuses the retry (found live). */
		$retired = $this->retire_order_queue_row( absint( $fresh->get_id() ) );
		$this->append_order_log( $fresh, 'admin_confirmed_remote_order_cancelled', array( 'remoteOrderId' => $remote_id, 'userId' => absint( $user_id ), 'queueRowRetired' => $retired ) );
		$this->resolve_order_problems( $fresh );
		return true;
	}

	/**
	 * Remove the order's queue row (the current token is re-read under the queue lock).
	 *
	 * @param int $order_id Order id.
	 * @return bool True when no row is left.
	 */
	private function retire_order_queue_row( $order_id ) {
		global $wpdb;
		$key = (string) absint( $order_id );
		if ( '0' === $key || ! is_object( $wpdb ) ) {
			return false;
		}
		if ( class_exists( 'Mobo_Core_Work_Queue_Store' ) && Mobo_Core_Work_Queue_Store::is_available() ) {
			$read = Mobo_Core_Work_Queue_Store::read_one_checked( self::ORDER_QUEUE_TYPE, $key );
			if ( 'missing' === $read['status'] ) {
				return true;
			}
			$token = 'ok' === $read['status'] ? $this->order_queue_item_token( $read['row']['payload'], $key ) : '';
		} else {
			$queue = $this->get_option_backed_order_queue();
			if ( ! array_key_exists( $key, $queue ) ) {
				return true;
			}
			$token = $this->order_queue_item_token( $queue[ $key ], $key );
		}
		return '' !== $token && $this->remove_order_queue_item_if_token_matches( $key, $token );
	}

	/** admin-post: "I cancelled remote order #X on the Source" (manage_woocommerce, per-order nonce, typed id + confirmation). */
	public function handle_admin_confirm_remote_cancelled() {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		if ( $order_id <= 0 || ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_shop_order', $order_id ) ) {
			wp_die( esc_html__( 'شما دسترسی لازم را ندارید.', 'mobo-core' ) );
		}
		check_admin_referer( 'mobo_core_confirm_remote_cancelled_' . $order_id );
		$order = wc_get_order( $order_id );
		if ( empty( $_POST['mobo_confirm'] ) ) {
			wp_die( esc_html( 'برای ادامه باید گزینه تأیید را انتخاب کنید.' ), '', array( 'response' => 400, 'back_link' => true ) );
		}
		$typed  = isset( $_POST['remote_order_id'] ) ? absint( wp_unslash( $_POST['remote_order_id'] ) ) : 0;
		$result = $this->confirm_remote_order_cancelled( $order, $typed, get_current_user_id() );
		if ( is_wp_error( $result ) && $order instanceof WC_Order ) {
			$order->add_order_note( 'تأیید لغو سفارش ' . $this->order_brand( $order ) . ' انجام نشد: ' . $result->get_error_message() );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : ( $order instanceof WC_Order ? $order->get_edit_order_url() : admin_url( 'edit.php?post_type=shop_order' ) ) );
		exit;
	}

	/**
	 * B2-8 poison row: an exception thrown while one order is processed must never
	 * stop the queue for every later paid order. A few retries with backoff; an
	 * attempt that already started is left to the stale/uncertain reconciliation;
	 * otherwise the order goes to the administrator as failed.
	 *
	 * @param int       $order_id Order id.
	 * @param array     $queue_item Queue row.
	 * @param Throwable $error Exception.
	 * @return WP_Error
	 */
	private function handle_order_submission_exception( $order_id, $queue_item, $error ) {
		$class = is_object( $error ) ? get_class( $error ) : 'Throwable';
		if ( class_exists( 'Mobo_Core_Logger' ) ) {
			Mobo_Core_Logger::error( 'Order submission raised ' . $class . ' for order #' . absint( $order_id ) . '; the queue continues.' );
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null;
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_order_submission_failed', 'Order disappeared after a processing exception.' );
		}
		$count = absint( $order->get_meta( '_mobo_order_submit_exception_count', true ) ) + 1;
		$order->update_meta_data( '_mobo_order_submit_exception_count', $count );
		$order->update_meta_data( '_mobo_order_last_exception', array( 'class' => sanitize_text_field( $class ), 'at' => time() ) );
		$order->save_meta_data();
		$this->append_order_log( $order, 'order_submission_exception', array( 'exceptionClass' => $class, 'count' => $count ) );
		$context = is_array( $queue_item ) && isset( $queue_item['context'] ) && is_array( $queue_item['context'] ) ? $queue_item['context'] : array();
		if ( 'none' !== $this->get_order_submission_attempt_state( $order ) ) {
			/* The attempt may have touched the Source: never replay it here. The
			 * running-stale quarantine + positive-only reconciliation take over. */
			$this->queue_mobo_order_id_for_later( absint( $order_id ), $context, time() + 300 );
			return new WP_Error( 'mobo_core_order_submission_deferred', 'Processing exception after the attempt started; left to reconciliation.' );
		}
		if ( $count < 3 ) {
			$this->queue_mobo_order_id_for_later( absint( $order_id ), $context, time() + 300 * $count );
			return new WP_Error( 'mobo_core_order_submission_deferred', 'Processing exception; retried later with backoff.' );
		}
		return $this->fail_mobo_order_submission( $order, 'order_processing_exception', sprintf( 'پردازش این سفارش %d بار با خطای داخلی (%s) متوقف شد؛ برای اینکه صف سفارش‌های دیگر متوقف نشود کنار گذاشته شد.', $count, $class ) );
	}

	/**
	 * Sell and hold (owner decision 2026-11-22): the order's WooCommerce shipping
	 * method has no Source mapping -> hold it for review BEFORE any Source call
	 * (Persian note, admin notice, shipping_mapping_missing problem per Connection
	 * and method). Any failure to evaluate lets the normal flow continue.
	 *
	 * @param WC_Order $order Order.
	 * @return true|WP_Error
	 */
	private function hold_if_shipping_method_unmapped( $order ) {
		if ( $this->bought_order_locked( $order, 'shipping_hold' ) ) {
			return true; // Nothing to hold: already bought.
		}
		$status = $this->order_shipping_mapping_status_safe( $order );
		if ( ! is_wp_error( $status ) ) {
			return true;
		}
		$method = $this->order_shipping_method_key( $order );
		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$order->delete_meta_data( '_mobo_order_submit_attempted' );
		$order->delete_meta_data( '_mobo_order_submit_attempted_at' );
		$this->clear_order_defer_backoff_meta( $order );
		$order->update_meta_data( '_mobo_order_submit_status', self::SHIPPING_HOLD_STATUS );
		$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
		$order->update_meta_data( '_mobo_order_last_error_code', 'shipping_mapping_missing' );
		$order->update_meta_data( '_mobo_order_last_error', sanitize_text_field( $status->get_error_message() ) );
		$order->update_meta_data( '_mobo_order_shipping_hold_reason', sanitize_key( (string) $status->get_error_code() ) );
		$order->save();
		$first = '' === (string) $order->get_meta( '_mobo_order_shipping_hold_noted', true );
		if ( $first ) {
			$order->add_order_note( sanitize_text_field( $status->get_error_message() ) . sprintf( ' سفارش ثبت شد، اما تا تعیین روش ارسال معادل در %1$s، خرید خودکار از %1$s انجام نمی‌شود و سفارش برای بررسی نگه داشته شد. پس از افزودن این نگاشت در تنظیمات ارسال افزونه، سفارش (اگر هنوز «در حال انجام» باشد) برای تأیید شما «آماده ارسال» می‌شود و از اعلان پیشخوان «ارسال به %1$s» یا «رد (ارسال نشود)» را انتخاب می‌کنید؛ خرید خودکار انجام نمی‌شود.', $this->order_brand( $order ) ) );
			$order->update_meta_data( '_mobo_order_shipping_hold_noted', time() );
			$order->save_meta_data();
		}
		$this->append_order_log( $order, 'order_held_shipping_mapping_missing', array( 'method' => $method ) );
		$index = get_option( self::SHIPPING_HOLD_INDEX_OPTION, array() );
		$index = is_array( $index ) ? $index : array();
		$index[ absint( $order->get_id() ) ] = $method;
		if ( count( $index ) > 200 ) {
			$index = array_slice( $index, -200, null, true );
		}
		update_option( self::SHIPPING_HOLD_INDEX_OPTION, $index, false );
		if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
			$held = array_keys( array_filter( $index, function ( $m ) use ( $method ) { return $m === $method; } ) );
			Mobo_Core_Problem_Report::record(
				'shipping_mapping_missing',
				array(
					'severity'    => 'error',
					'scope'       => 'config',
					'object_type' => 'shipping_method',
					'object_id'   => $method,
					'title'       => 'روش ارسال ووکامرس به روش ارسال ' . $this->order_brand( $order ) . ' نگاشت نشده است؛ سفارش‌های پرداخت‌شده برای بررسی نگه داشته می‌شوند',
					'detail'      => sanitize_text_field( $status->get_error_message() ),
					'data'        => array( 'method' => $method, 'heldOrders' => count( $held ), 'orderIds' => array_slice( array_map( 'absint', $held ), -20 ) ),
				)
			);
		}
		return new WP_Error( 'mobo_core_order_submission_shipping_hold', sanitize_text_field( $status->get_error_message() ) );
	}

	/** @return true|WP_Error Mapping status of the order's shipping method (true when it cannot be evaluated). */
	private function order_shipping_mapping_status_safe( $order ) {
		if ( ! $order instanceof WC_Order || ! class_exists( 'Mobo_Core_Remote_Shipping_Methods' ) ) {
			return true;
		}
		try {
			$shipping = new Mobo_Core_Remote_Shipping_Methods();
			/* Mapping audit 3: method context + mapping + id present in the cached
			 * Source list, all BEFORE cart/Checkout (was: resolved after Checkout). */
			$status = method_exists( $shipping, 'order_shipping_submission_status' ) ? $shipping->order_shipping_submission_status( $order ) : $shipping->order_shipping_mapping_status( $order );
		} catch ( Throwable $e ) {
			return true;
		}
		return is_wp_error( $status ) && in_array( $status->get_error_code(), array( 'mobo_core_shipping_method_mapping_missing', 'mobo_core_shipping_config_not_available' ), true ) ? $status : true;
	}

	/** Stable key of the order's WooCommerce shipping method: "<method_id>:<instance_id>". */
	private function order_shipping_method_key( $order ) {
		foreach ( $order instanceof WC_Order ? $order->get_items( 'shipping' ) : array() as $item ) {
			$method   = method_exists( $item, 'get_method_id' ) ? sanitize_key( (string) $item->get_method_id() ) : '';
			$instance = method_exists( $item, 'get_instance_id' ) ? absint( $item->get_instance_id() ) : 0;
			if ( '' !== $method ) {
				return $method . ':' . $instance;
			}
		}
		return 'unknown:0';
	}

	/**
	 * Held orders whose shipping method is mapped now are re-queued through the
	 * normal guarded path (age limit, refunds, scope, clone guard ...). Orders no
	 * longer processing simply leave the index. Throttled to once a minute.
	 *
	 * @return int Orders re-queued.
	 */
	private function recheck_shipping_mapping_holds() {
		$index = get_option( self::SHIPPING_HOLD_INDEX_OPTION, array() );
		if ( ! is_array( $index ) || empty( $index ) || ! function_exists( 'wc_get_order' ) ) {
			return 0;
		}
		/* Round 3 item 3: automatic ordering switched off -> nothing to prepare. */
		if ( ! $this->is_order_submission_enabled() ) {
			return 0;
		}
		$last = absint( get_option( 'mobo_core_shipping_hold_recheck_at', 0 ) );
		if ( $last > 0 && time() - $last < 60 ) {
			return 0;
		}
		update_option( 'mobo_core_shipping_hold_recheck_at', time(), false );
		/* Round 3 item 6: rotate through the whole index, 50 per pass, by a stable
		 * key (the order id after the last one visited), never by position. This
		 * pass visits its whole slice, so its last id is the next start. */
		$slice = self::hold_rotation_slice( $index, get_option( 'mobo_core_shipping_hold_after', 0 ), 50 );
		if ( ! empty( $slice ) ) {
			update_option( 'mobo_core_shipping_hold_after', (int) end( $slice ), false );
		}
		$ready_index = get_option( self::SHIPPING_READY_INDEX_OPTION, array() );
		$ready_index = is_array( $ready_index ) ? $ready_index : array();
		$ready     = 0;
		$touched   = array();
		$refreshed = false;
		foreach ( $slice as $order_id ) {
			$method = (string) $index[ $order_id ];
			$order  = wc_get_order( absint( $order_id ) );
			if ( ! $order instanceof WC_Order || self::SHIPPING_HOLD_STATUS !== sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) ) || self::order_is_gone( $order ) || $this->bought_order_locked( $order, 'shipping_recheck' ) ) {
				unset( $index[ $order_id ] );
				$touched[ $method ] = true;
				continue;
			}
			if ( ! $this->order_status_allows_submission( $order ) ) {
				/* Review 5: still held_shipping_mapping, just not purchasable now
				 * (e.g. on-hold): keep the entry and skip it; it leaves the index when
				 * its hold status changes (a completion goes through the one rule). */
				continue;
			}
			if ( ! $refreshed && 'mobo_core_shipping_config_not_available' === sanitize_key( (string) $order->get_meta( '_mobo_order_shipping_hold_reason', true ) ) ) {
				/* Held only because the mapped id is missing from the CACHED Source
				 * list: a stale cache must not hold paid orders until the next
				 * scheduled refresh (up to 168 h). One forced refresh, 10 min apart. */
				$refreshed = true;
				$this->refresh_shipping_cache_for_holds();
			}
			if ( is_wp_error( $this->order_shipping_mapping_status_safe( $order ) ) ) {
				continue;
			}
			/* Round 3 items 3 + 4: the mapping exists now, but the order is NEVER
			 * bought automatically - the merchant may have fulfilled it by hand while
			 * it was held. It becomes "ready to send" (Send / Dismiss). The next state
			 * is saved and re-read before the hold index forgets the order. */
			$order->update_meta_data( '_mobo_order_submit_status', 'held_stale' );
			$order->update_meta_data( '_mobo_order_stale_reason', 'shipping_mapping_added' );
			$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
			$order->update_meta_data( '_mobo_order_last_error_code', 'shipping_mapping_ready' );
			$order->update_meta_data( '_mobo_order_last_error', 'نگاشت روش ارسال اضافه شد؛ سفارش منتظر تأیید مدیر برای ارسال به ' . $this->order_brand( $order ) . ' است.' );
			$order->update_meta_data( '_mobo_order_stale_held_at', time() );
			$order->save();
			$fresh = wc_get_order( absint( $order_id ) );
			if ( ! $fresh instanceof WC_Order || 'held_stale' !== sanitize_key( (string) $fresh->get_meta( '_mobo_order_submit_status', true ) ) ) {
				continue; // Not durable: stays in the hold index for the next pass.
			}
			$fresh->add_order_note( sprintf( 'نگاشت روش ارسال این سفارش اضافه شد. چون ممکن است در این فاصله سفارش را دستی در %1$s ثبت کرده باشید، خرید خودکار انجام نمی‌شود؛ از اعلان بالای پیشخوان «ارسال به %1$s» یا «رد (ارسال نشود)» را انتخاب کنید.', $this->order_brand( $fresh ) ) );
			$this->append_order_log( $fresh, 'order_shipping_hold_ready_to_send', array( 'method' => $method ) );
			$stale = get_option( self::STALE_INDEX_OPTION, array() );
			$stale = is_array( $stale ) ? $stale : array();
			$stale[ absint( $order_id ) ] = time();
			if ( count( $stale ) > 100 ) {
				asort( $stale );
				$stale = array_slice( $stale, -100, null, true );
			}
			update_option( self::STALE_INDEX_OPTION, $stale, false );
			$ready_index[ absint( $order_id ) ] = $method;
			unset( $index[ $order_id ] );
			$touched[ $method ] = true;
			$ready++;
		}
		update_option( self::SHIPPING_HOLD_INDEX_OPTION, $index, false );
		update_option( self::SHIPPING_READY_INDEX_OPTION, $ready_index, false );
		$this->resolve_shipping_mapping_problems( array_keys( $touched ) );
		return $ready;
	}

	/**
	 * Round 3 item 3: shipping_mapping_missing is resolved for a method only when
	 * no order is held for it AND none waits for Send/Dismiss.
	 *
	 * @param string[] $methods Methods to check.
	 * @return void
	 */
	private function resolve_shipping_mapping_problems( $methods ) {
		$held  = get_option( self::SHIPPING_HOLD_INDEX_OPTION, array() );
		$held  = is_array( $held ) ? $held : array();
		$ready = get_option( self::SHIPPING_READY_INDEX_OPTION, array() );
		$ready = is_array( $ready ) ? $ready : array();
		$changed = false;
		foreach ( $ready as $order_id => $method ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null;
			if ( ! $order instanceof WC_Order || 'held_stale' !== sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) ) ) {
				unset( $ready[ $order_id ] );
				$methods[] = (string) $method;
				$changed   = true;
			}
		}
		if ( $changed ) {
			update_option( self::SHIPPING_READY_INDEX_OPTION, $ready, false );
		}
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		$waiting = array_merge( array_map( 'strval', $held ), array_map( 'strval', $ready ) );
		foreach ( array_unique( array_map( 'strval', $methods ) ) as $method ) {
			if ( '' !== $method && ! in_array( $method, $waiting, true ) ) {
				Mobo_Core_Problem_Report::resolve( 'shipping_mapping_missing', $method );
			}
		}
	}

	/** Bounded forced refresh of the cached Source shipping list (once per 10 minutes). @return bool Whether it ran. */
	private function refresh_shipping_cache_for_holds() {
		$last = absint( get_option( 'mobo_core_shipping_hold_cache_refresh_at', 0 ) );
		if ( ( $last > 0 && time() - $last < 600 ) || ! class_exists( 'Mobo_Core_Remote_Shipping_Methods' ) ) {
			return false;
		}
		update_option( 'mobo_core_shipping_hold_cache_refresh_at', time(), false );
		try {
			( new Mobo_Core_Remote_Shipping_Methods() )->sync_now( 'shipping_hold_recheck', true );
		} catch ( Throwable $e ) {
			return false;
		}
		return true;
	}

	/**
	 * Coverage audit 5: hold a paid order whose address is not decided yet,
	 * before any Source call. Persian note, review flag, admin notice + e-mail
	 * (address attention), order problem; re-checked automatically.
	 *
	 * @param WC_Order $order Order.
	 * @param WP_Error $error Resolver answer.
	 * @return WP_Error
	 */
	private function hold_address_pending( $order, $error ) {
		if ( $this->bought_order_locked( $order, 'address_hold' ) ) {
			return $error; // Nothing to hold: already bought.
		}
		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$order->delete_meta_data( '_mobo_order_submit_attempted' );
		$order->delete_meta_data( '_mobo_order_submit_attempted_at' );
		$this->clear_order_defer_backoff_meta( $order );
		$order->update_meta_data( '_mobo_order_submit_status', self::ADDRESS_HOLD_STATUS );
		$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
		$order->update_meta_data( '_mobo_order_last_error_code', 'location_resolution_pending' );
		$order->update_meta_data( '_mobo_order_last_error', sanitize_text_field( $error->get_error_message() ) );
		$order->save();
		$data    = $error->get_error_data();
		$numeric = is_array( $data ) && 'numeric_city_unknown' === sanitize_key( (string) ( $data['reason'] ?? '' ) );
		if ( '' === (string) $order->get_meta( '_mobo_order_address_hold_noted', true ) ) {
			$order->add_order_note( ( $numeric
				? 'شهر این سفارش به‌صورت کد عددی ذخیره شده و قابل تشخیص نیست.'
				: 'آدرس این سفارش هنوز در سامانه مرکزی تطبیق آدرس تعیین تکلیف نشده است.' )
				. sprintf( ' سفارش ثبت و پرداخت شده، اما خرید از %1$s تا روشن شدن آدرس نگه داشته شد. پس از اصلاح آدرس سفارش یا تأیید آن در پنل مرکزی، سفارش «آماده ارسال» می‌شود و با یک کلیک «ارسال به %1$s» خریده می‌شود.', $this->order_brand( $order ) ) );
			$order->update_meta_data( '_mobo_order_address_hold_noted', time() );
			$order->save_meta_data();
			if ( class_exists( 'Mobo_Core_Address_Attention' ) ) {
				Mobo_Core_Address_Attention::notify( $order, sanitize_text_field( $error->get_error_message() ) );
			}
		}
		$this->append_order_log( $order, 'order_held_address_pending', array( 'reason' => $numeric ? 'numeric_city_unknown' : 'pending' ) );
		$index = get_option( self::ADDRESS_HOLD_INDEX_OPTION, array() );
		$index = is_array( $index ) ? $index : array();
		$index[ absint( $order->get_id() ) ] = time();
		if ( count( $index ) > 500 ) {
			$index = array_slice( $index, -500, null, true );
		}
		update_option( self::ADDRESS_HOLD_INDEX_OPTION, $index, false );
		return new WP_Error( 'mobo_core_order_submission_address_hold', sanitize_text_field( $error->get_error_message() ) );
	}

	/**
	 * Coverage audit 5: re-check held addresses (throttled, rotating, auto-order
	 * respected). A resolved address makes the order "ready to send" - never an
	 * automatic purchase, the administrator clicks Send once.
	 *
	 * @return int Orders made ready.
	 */
	private function recheck_address_holds() {
		$index = get_option( self::ADDRESS_HOLD_INDEX_OPTION, array() );
		if ( ! is_array( $index ) || empty( $index ) || ! function_exists( 'wc_get_order' ) || ! $this->is_order_submission_enabled() || ! class_exists( 'Mobo_Core_Address_Mapping' ) ) {
			return 0;
		}
		$last = absint( get_option( 'mobo_core_address_hold_recheck_at', 0 ) );
		if ( $last > 0 && time() - $last < 300 ) {
			return 0;
		}
		update_option( 'mobo_core_address_hold_recheck_at', time(), false );
		/* Review 4: at most 5 resolver calls per pass, 5 s each, never past the
		 * runner budget (the queue pass already ran). Review2 3/4: entries that are
		 * skipped (not purchasable now) or dropped do not use the 5 call slots; at
		 * most 50 entries are visited and the whole recheck takes at most 10 s. */
		$slice   = self::hold_rotation_slice( $index, get_option( 'mobo_core_address_hold_after', 0 ), 50 );
		$visited = 0;
		$last_id = 0;
		$calls   = 0;
		$started = microtime( true );
		$has_php_limit = class_exists( 'Mobo_Core_Environment' ) && absint( Mobo_Core_Environment::ini( 'max_execution_time', '0' ) ) > 0;
		$ready   = 0;
		$cap     = static function ( $args ) {
			$args['timeout'] = min( 5, isset( $args['timeout'] ) ? (float) $args['timeout'] : 5 );
			return $args;
		};
		add_filter( 'http_request_args', $cap, 999 );
		try {
		foreach ( $slice as $order_id ) {
			if ( $calls >= 5 || microtime( true ) - $started > 10.0 ) {
				break;
			}
			/* No PHP time limit (CLI): only the 10 s cap applies. */
			if ( $has_php_limit && class_exists( 'Mobo_Core_Request_Deadline' ) && ! Mobo_Core_Request_Deadline::has_time( 7.0 ) ) {
				break;
			}
			$visited++;
			$last_id = absint( $order_id );
			$order = wc_get_order( absint( $order_id ) );
			if ( ! $order instanceof WC_Order || self::ADDRESS_HOLD_STATUS !== sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) ) || self::order_is_gone( $order ) || $this->bought_order_locked( $order, 'address_recheck' ) ) {
				unset( $index[ $order_id ] );
				continue;
			}
			if ( ! $this->order_status_allows_submission( $order ) ) {
				continue; // Review 5: still held, just not processing now - keep the entry.
			}
			$calls++;
			$scope         = $this->get_order_mobo_item_scope( $order );
			$connection_id = absint( $scope['connectionId'] ?? 0 );
			$run           = function () use ( $order ) {
				$mapping = new Mobo_Core_Address_Mapping();
				return $mapping->resolve_order_group_via_backend( $order, $this->get_order_address_group_for_mobo( $order ) );
			};
			try {
				$resolved = $connection_id > 0 && class_exists( 'Mobo_Core_Connection_Context' ) ? Mobo_Core_Connection_Context::run( $connection_id, $run ) : $run();
			} catch ( Throwable $e ) {
				continue;
			}
			if ( ! is_array( $resolved ) ) {
				continue; // Still pending / unreachable: stays held.
			}
			$order->update_meta_data( '_mobo_order_submit_status', 'held_stale' );
			$order->update_meta_data( '_mobo_order_stale_reason', 'address_resolved' );
			$order->update_meta_data( '_mobo_order_last_error_code', 'address_resolved_ready' );
			$order->update_meta_data( '_mobo_order_last_error', 'آدرس سفارش تعیین تکلیف شد؛ سفارش منتظر «ارسال به ' . $this->order_brand( $order ) . '» توسط مدیر است.' );
			$order->update_meta_data( '_mobo_order_stale_held_at', time() );
			$order->save();
			$fresh = wc_get_order( absint( $order_id ) );
			if ( ! $fresh instanceof WC_Order || 'held_stale' !== sanitize_key( (string) $fresh->get_meta( '_mobo_order_submit_status', true ) ) ) {
				continue;
			}
			$fresh->add_order_note( sprintf( 'آدرس این سفارش اکنون تعیین تکلیف شده است. از اعلان بالای پیشخوان یا کادر «ثبت سفارش در %1$s» همین سفارش «ارسال به %1$s» را بزنید؛ اگر در این فاصله دستی ثبت کرده‌اید «رد (ارسال نشود)».', $this->order_brand( $fresh ) ) );
			$stale = get_option( self::STALE_INDEX_OPTION, array() );
			$stale = is_array( $stale ) ? $stale : array();
			$stale[ absint( $order_id ) ] = time();
			if ( count( $stale ) > 100 ) {
				asort( $stale );
				$stale = array_slice( $stale, -100, null, true );
			}
			update_option( self::STALE_INDEX_OPTION, $stale, false );
			if ( class_exists( 'Mobo_Core_Problem_Report' ) ) {
				Mobo_Core_Problem_Report::resolve( 'location_resolution_pending', absint( $order_id ), $connection_id );
				Mobo_Core_Problem_Report::resolve( 'location_numeric_city_unknown', absint( $order_id ), $connection_id );
			}
			if ( class_exists( 'Mobo_Core_Address_Attention' ) ) {
				Mobo_Core_Address_Attention::clear( absint( $order_id ) ); // UI audit 17: address resolved.
			}
			unset( $index[ $order_id ] );
			$ready++;
		}
		} finally {
			remove_filter( 'http_request_args', $cap, 999 );
		}
		/* Rotate by order id: the next pass starts after the last order actually
		 * visited. A pass that stopped before visiting anything keeps its start, so
		 * no entry is skipped; removed entries do not shift anything. */
		if ( $last_id > 0 ) {
			update_option( 'mobo_core_address_hold_after', $last_id, false );
		}
		update_option( self::ADDRESS_HOLD_INDEX_OPTION, $index, false );
		return $ready;
	}

	/**
	 * Hold rechecks rotate by a stable key: up to $size order ids (ascending) after
	 * $after; when none is left the rotation wraps to the smallest id. Positions are
	 * never used, so entries removed from the index cannot make others wait longer.
	 *
	 * @param array $index Hold index keyed by order id.
	 * @param mixed $after Last order id visited by the previous pass (0 = start).
	 * @param int   $size  Slice size.
	 * @return array<int,int>
	 */
	public static function hold_rotation_slice( $index, $after, $size ) {
		if ( ! is_array( $index ) || empty( $index ) ) {
			return array();
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', array_keys( $index ) ) ) ) );
		sort( $ids, SORT_NUMERIC );
		$after = absint( $after );
		$tail  = array();
		foreach ( $ids as $id ) {
			if ( $id > $after ) {
				$tail[] = $id;
			}
		}
		if ( empty( $tail ) ) {
			$tail = $ids;
		}
		return array_slice( $tail, 0, max( 1, (int) $size ) );
	}

	/** Review2 3: a cancelled / refunded / failed / trashed order leaves every held list. */
	private static function order_is_gone( $order ) {
		return ! $order instanceof WC_Order || in_array( sanitize_key( (string) $order->get_status() ), array( 'cancelled', 'refunded', 'failed', 'trash' ), true );
	}

	/** Review2 3: drop one order from the shipping/address hold indexes (cancelled/refunded). */
	private function forget_held_order_indexes( $order_id ) {
		$order_id = absint( $order_id );
		foreach ( array( self::SHIPPING_HOLD_INDEX_OPTION, self::ADDRESS_HOLD_INDEX_OPTION ) as $option ) {
			$index = get_option( $option, array() );
			if ( is_array( $index ) && isset( $index[ $order_id ] ) ) {
				$method = $index[ $order_id ];
				unset( $index[ $order_id ] );
				update_option( $option, $index, false );
				if ( self::SHIPPING_HOLD_INDEX_OPTION === $option && is_string( $method ) ) {
					$this->resolve_shipping_mapping_problems( array( $method ) );
				}
			}
		}
		$this->forget_stale_index( $order_id );
		if ( class_exists( 'Mobo_Core_Address_Attention' ) ) {
			Mobo_Core_Address_Attention::clear( $order_id ); // UI audit 17: cancelled/refunded: nothing to map any more.
		}
	}

	/** wp-admin notice: paid orders held while their address is undecided (manage_woocommerce). */
	public function render_address_hold_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$index = get_option( self::ADDRESS_HOLD_INDEX_OPTION, array() );
		if ( ! is_array( $index ) || empty( $index ) ) {
			return;
		}
		$links = array();
		foreach ( array_slice( array_keys( $index ), 0, 10 ) as $order_id ) {
			$order = wc_get_order( absint( $order_id ) );
			if ( $order instanceof WC_Order ) {
				$links[] = '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . absint( $order_id ) . '</a>';
			}
		}
		echo '<div class="notice notice-warning"><p><strong>' . count( $index ) . ' سفارش پرداخت‌شده تا روشن شدن آدرس نگه داشته شد.</strong> آدرس این سفارش‌ها در سامانه مرکزی تطبیق آدرس هنوز تعیین تکلیف نشده است. آدرس سفارش را اصلاح کنید یا آن را در پنل مرکزی تأیید کنید؛ سپس سفارش «آماده ارسال» می‌شود و با یک کلیک خریده می‌شود. فروش متوقف نشده است. ' . implode( '، ', $links ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	}

	/** wp-admin notice: paid orders held because a shipping method has no Source mapping (manage_woocommerce). */
	public function render_shipping_hold_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$index = get_option( self::SHIPPING_HOLD_INDEX_OPTION, array() );
		if ( ! is_array( $index ) || empty( $index ) ) {
			return;
		}
		$links = array();
		foreach ( array_slice( array_keys( $index ), 0, 10 ) as $order_id ) {
			$order = wc_get_order( absint( $order_id ) );
			if ( $order instanceof WC_Order ) {
				$links[] = '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . absint( $order_id ) . '</a>';
			}
		}
		echo '<div class="notice notice-warning"><p><strong>' . count( $index ) . ' سفارش پرداخت‌شده به‌دلیل نگاشت‌نشدن روش ارسال به ' . esc_html( $this->orders_brand( array_keys( $index ) ) ) . ' نگه داشته شد.</strong> روش ارسال ووکامرس این سفارش‌ها در تنظیمات ارسال افزونه به هیچ روش ارسال ' . esc_html( $this->orders_brand( array_keys( $index ) ) ) . ' وصل نشده است. پس از افزودن نگاشت، این سفارش‌ها برای تأیید شما «آماده ارسال» می‌شوند؛ هیچ خریدی بدون تأیید شما انجام نمی‌شود. ' . implode( '، ', $links ) . '</p></div>';
	}

	/**
	 * B2-1: failed/uncertain outcome: counter, admin notice index and one
	 * Persian e-mail per order to the site administrator.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $kind failed|uncertain.
	 * @param string   $code Code.
	 * @param string   $message Persian message.
	 * @return void
	 */
	private function record_order_outcome( $order, $kind, $code, $message ) {
		$this->bump_order_outcome_counter( $kind );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$uncertain = 'uncertain' === $kind;
		$this->report_order_problem(
			$order,
			$uncertain ? 'order_uncertain_unpaid' : 'order_failed',
			'error',
			$uncertain ? 'نتیجه ثبت/پرداخت سفارش در ' . $this->order_brand( $order ) . ' نامشخص است؛ ارسال خودکار متوقف شد' : 'ثبت سفارش پرداخت‌شده در ' . $this->order_brand( $order ) . ' ناموفق ماند',
			(string) $message,
			array(
				'errorCode'   => sanitize_key( (string) $code ),
				'wooStatus'   => sanitize_key( (string) $order->get_status() ),
				'attemptedAt' => absint( $order->get_meta( '_mobo_order_submit_attempted_at', true ) ),
			)
		);
		$index = get_option( 'mobo_core_order_attention_index', array() );
		$index = is_array( $index ) ? $index : array();
		$index[ absint( $order->get_id() ) ] = array( 'kind' => sanitize_key( $kind ), 'code' => sanitize_key( (string) $code ), 'at' => time() );
		if ( count( $index ) > 50 ) {
			$index = array_slice( $index, -50, null, true );
		}
		update_option( 'mobo_core_order_attention_index', $index, false );
		if ( '' !== (string) $order->get_meta( '_mobo_order_alert_mailed', true ) || ! function_exists( 'wp_mail' ) ) {
			return;
		}
		$order->update_meta_data( '_mobo_order_alert_mailed', time() );
		$order->save_meta_data();
		$to = (string) get_option( 'admin_email', '' );
		/* UI audit 18: the one e-mail still goes out at failure time; while the
		 * recovery sweep will re-send an incomplete item identity it says so,
		 * with the real deadline, instead of "failed". */
		$retry_left = ! $uncertain && self::IDENTITY_INCOMPLETE_CODE === sanitize_key( (string) $code ) ? $this->identity_incomplete_retry_seconds_left( $order ) : 0;
		if ( '' !== $to && $retry_left > 0 ) {
			wp_mail(
				$to,
				sprintf( 'سفارش #%d منتظر همگام‌سازی محصول است', absint( $order->get_id() ) ),
				sprintf( "سفارش #%1\$d هنوز در %4\$s ثبت نشده است، چون شناسه %4\$s یک یا چند قلم آن هنوز همگام نشده است. خریدی انجام نشد.
افزونه پس از همگام‌سازی محصول خودکار دوباره تلاش می‌کند؛ اگر تا حدود %2\$s دیگر خریده نشد، سفارش را بررسی کنید.

سفارش در پیشخوان ووکامرس: %3\$s", absint( $order->get_id() ), self::persian_duration_label( $retry_left ), $order->get_edit_order_url(), $this->order_brand( $order ) )
			);
		} elseif ( '' !== $to ) {
			wp_mail(
				$to,
				sprintf( 'سفارش #%d نیاز به بررسی دارد', absint( $order->get_id() ) ),
				sprintf( "ثبت خودکار سفارش #%1\$d در %5\$s %2\$s.
%3\$s

لطفاً از پیشخوان ووکامرس سفارش را بررسی کنید: %4\$s", absint( $order->get_id() ), 'uncertain' === $kind ? 'نتیجه نامشخص دارد' : 'ناموفق بود', $message, $order->get_edit_order_url(), $this->order_brand( $order ) )
			);
		}
	}

	/** wp-admin notice: paid orders that failed / are uncertain (manage_woocommerce). */
	public function render_order_attention_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$index = get_option( 'mobo_core_order_attention_index', array() );
		if ( ! is_array( $index ) || empty( $index ) ) {
			return;
		}
		$open      = array();
		$cancelled = array();
		foreach ( $index as $order_id => $row ) {
			$order = wc_get_order( absint( $order_id ) );
			$state = $order instanceof WC_Order ? sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) ) : '';
			if ( in_array( $state, array( 'failed', 'uncertain' ), true ) && 'processing' === sanitize_key( (string) $order->get_status() ) ) {
				/* UI audit 18: "I cancelled it in Mobo" is the administrator's own
				 * decision, not a failure - but the paid order is still unbought:
				 * listed separately until it is bought, cancelled or refunded. */
				if ( 'remote_order_cancelled_by_admin' === sanitize_key( (string) $order->get_meta( '_mobo_order_last_error_code', true ) ) ) {
					$cancelled[ $order_id ] = $order;
				} else {
					$open[ $order_id ] = $order;
				}
			} else {
				unset( $index[ $order_id ] );
			}
		}
		update_option( 'mobo_core_order_attention_index', $index, false );
		$links = static function ( $orders ) {
			$out = array();
			foreach ( array_slice( $orders, 0, 10, true ) as $order_id => $order ) {
				$out[] = '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . absint( $order_id ) . '</a>';
			}
			return implode( '، ', $out );
		};
		if ( ! empty( $open ) ) {
			echo '<div class="notice notice-error"><p><strong>' . count( $open ) . ' سفارش پرداخت‌شده در ' . esc_html( $this->orders_brand( array_keys( $open ) ) ) . ' ثبت نشده یا نتیجه نامشخص دارد.</strong> ' . $links( $open ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- links escaped above.
		}
		if ( ! empty( $cancelled ) ) {
			$cb = esc_html( $this->orders_brand( array_keys( $cancelled ) ) );
			echo '<div class="notice notice-warning"><p><strong>' . count( $cancelled ) . ' سفارش پرداخت‌شده که سفارش ' . $cb . ' آن لغو شد هنوز خریده نشده است.</strong> سفارش در ' . $cb . ' لغو شد؛ از کادر «ثبت سفارش در ' . $cb . '» «ارسال مجدد به ' . $cb . '» را بزنید یا سفارش ووکامرس را لغو کنید. ' . $links( $cancelled ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- links escaped above.
		}
	}

	/**
	 * Put a safe-to-retry submission back in the durable queue. This method is only
	 * valid before Wallet Payment has started.
	 *
	 * @return WP_Error
	 */
	private function defer_mobo_order_submission( $order, $code, $message, $context = array() ) {
		$message = sanitize_text_field( (string) $message );
		$code    = sanitize_key( (string) $code );
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_order_submission_deferred', $message );
		}

		/* Bounded exponential backoff per consecutive deferral reason (1m..1h).
		 * The row keeps its id but becomes unclaimable until available_at, so it
		 * can no longer block later paid orders of the same Connection. */
		$previous_reason = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_defer_reason', true ) );
		$defer_count     = $previous_reason === $code ? absint( $order->get_meta( '_mobo_order_submit_defer_count', true ) ) + 1 : 1;
		$delay           = class_exists( 'Mobo_Core_Order_Price_Review' ) ? Mobo_Core_Order_Price_Review::defer_backoff_seconds( $defer_count ) : 60;
		if ( is_array( $context ) && ! empty( $context['minDelaySeconds'] ) ) {
			$delay = max( $delay, absint( $context['minDelaySeconds'] ) );
		}
		$next_attempt_at = time() + $delay;

		$order->delete_meta_data( '_mobo_order_submit_attempted' );
		$order->delete_meta_data( '_mobo_order_submit_attempted_at' );
		$order->update_meta_data( '_mobo_order_submit_queued', 'yes' );
		$order->update_meta_data( '_mobo_order_submit_queued_at', time() );
		$order->update_meta_data( '_mobo_order_submit_status', 'queued' );
		$order->update_meta_data( '_mobo_order_submit_context', array( 'trigger' => 'automatic_defer', 'reason' => $code ) );
		$order->update_meta_data( '_mobo_order_last_error_code', $code );
		$order->update_meta_data( '_mobo_order_last_error', $message );
		$order->update_meta_data( '_mobo_order_submit_defer_reason', $code );
		$order->update_meta_data( '_mobo_order_submit_defer_count', $defer_count );
		$order->update_meta_data( '_mobo_order_submit_next_attempt_at', $next_attempt_at );
		if ( 1 === $defer_count || absint( $order->get_meta( '_mobo_order_submit_defer_first_at', true ) ) <= 0 ) {
			$order->update_meta_data( '_mobo_order_submit_defer_first_at', time() );
		}
		$order->delete_meta_data( '_mobo_order_failed_at' );
		$order->save();

		/* B7: an unresolvable address must not stay silent forever. Escalate once
		 * (note + one email + admin notice); retries continue with backoff. */
		if ( 'location_resolution_pending' === $code && class_exists( 'Mobo_Core_Address_Attention' )
			&& Mobo_Core_Address_Attention::should_notify( $defer_count, absint( $order->get_meta( '_mobo_order_submit_defer_first_at', true ) ), time(), '' !== (string) $order->get_meta( Mobo_Core_Address_Attention::META_NOTIFIED_AT, true ) ) ) {
			Mobo_Core_Address_Attention::notify( $order, $message );
		}

		if ( 1 === $defer_count ) {
			/* One note per (new) reason keeps the reason visible without hourly note spam. */
			$order->add_order_note( sprintf(
				'ثبت خودکار سفارش در %3$s موقتاً به تعویق افتاد: %1$s تلاش بعدی به‌صورت خودکار حدود %2$s انجام می‌شود و در صورت تکرار، فاصله تلاش‌ها تا حداکثر یک ساعت افزایش می‌یابد. سفارش‌های بعدی منتظر این سفارش نمی‌مانند.',
				rtrim( $this->persian_submission_message( $code, $message, $order ), '.' ) . '.',
				self::admin_datetime_label( $next_attempt_at ),
				$this->order_brand( $order )
			) );
		}
		$this->append_order_log( $order, 'order_submission_deferred', array_merge( array( 'code' => $code, 'message' => $message, 'deferCount' => $defer_count, 'delaySeconds' => $delay, 'nextAttemptAt' => $next_attempt_at ), is_array( $context ) ? $context : array() ) );
		$this->bump_order_outcome_counter( 'deferred' );
		$this->queue_mobo_order_id_for_later( absint( $order->get_id() ), array( 'trigger' => 'automatic_defer', 'reason' => $code ), $next_attempt_at );
		return new WP_Error( 'mobo_core_order_submission_deferred', $message, array( 'reason' => $code, 'nextAttemptAt' => $next_attempt_at ) );
	}

	/** Forget deferral backoff state once an attempt reaches a non-deferred outcome (caller saves). */
	private function clear_order_defer_backoff_meta( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$order->delete_meta_data( '_mobo_order_submit_defer_reason' );
		$order->delete_meta_data( '_mobo_order_submit_defer_count' );
		$order->delete_meta_data( '_mobo_order_submit_next_attempt_at' );
		$order->delete_meta_data( '_mobo_order_submit_defer_first_at' );
		$order->delete_meta_data( '_mobo_order_checkout_reject_count' );
		if ( class_exists( 'Mobo_Core_Address_Attention' ) ) {
			$order->delete_meta_data( Mobo_Core_Address_Attention::META_NOTIFIED_AT );
			Mobo_Core_Address_Attention::clear( absint( $order->get_id() ) );
		}
	}

	/**
	 * Expected Source per-unit price of every Mobo order line, keyed by portal
	 * variant id, in the Connection's Source money unit.
	 *
	 * Priority: the immutable checkout snapshot of the synced Source price
	 * (_mobo_revenue_source_unit_cost, captured from mobo_api_price when the
	 * customer ordered), then the currently synced mobo_api_price of the
	 * variation (or the simple product). Both are raw Source amounts, so they
	 * share the Source unit with the Source cart. Lines of one variant that
	 * disagree, or have no synced price, yield null (= mismatch, fail closed).
	 *
	 * @return array variantKey => array{name:string, expected:?string, origin:string}
	 */
	private function build_expected_source_unit_prices( $order ) {
		$out = array();
		if ( ! $order instanceof WC_Order || ! class_exists( 'Mobo_Core_Order_Price_Review' ) ) {
			return $out;
		}
		$snapshot_key = class_exists( 'Mobo_Core_Revenue_Ledger' ) && defined( 'Mobo_Core_Revenue_Ledger::ITEM_META_SOURCE_UNIT_COST' )
			? Mobo_Core_Revenue_Ledger::ITEM_META_SOURCE_UNIT_COST
			: '_mobo_revenue_source_unit_cost';
		foreach ( $order->get_items( 'line_item' ) as $line_item ) {
			if ( ! $line_item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product    = $line_item->get_product();
			$identity   = $this->get_order_line_item_identity( $line_item, $product );
			$variant_id = absint( isset( $identity['portalVariantId'] ) ? $identity['portalVariantId'] : 0 );
			if ( $variant_id <= 0 || empty( $identity['isMobo'] ) ) {
				continue; // 10.34.87: a mixed order's own products are never priced against the Source.
			}
			$origin   = 'checkout_snapshot';
			$expected = Mobo_Core_Order_Price_Review::canonical_decimal( (string) $line_item->get_meta( $snapshot_key, true ) );
			if ( null === $expected && class_exists( 'Mobo_Core_Money_Policy' ) ) {
				$origin = 'synced_mobo_api_price';
				$live   = Mobo_Core_Money_Policy::get_mobo_api_price( absint( $line_item->get_variation_id() ), absint( $line_item->get_product_id() ) );
				$expected = null === $live ? null : Mobo_Core_Order_Price_Review::canonical_decimal( (float) $live );
			}
			if ( null === $expected ) {
				$origin = 'unknown';
			}
			$key = (string) $variant_id;
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array( 'name' => wp_strip_all_tags( $line_item->get_name() ), 'expected' => $expected, 'origin' => $origin );
			} elseif ( $out[ $key ]['expected'] !== $expected ) {
				$out[ $key ]['expected'] = null;
				$out[ $key ]['origin']   = 'ambiguous';
			}
		}
		return $out;
	}

	/**
	 * Per-unit Source prices of the rebuilt Source cart, converted to $target_unit.
	 *
	 * @return array variantKey => list<?string>
	 */
	private function build_remote_source_unit_prices( $snapshot, $target_unit, &$fields ) {
		$fields = array();
		$out    = array();
		if ( ! class_exists( 'Mobo_Core_Order_Price_Review' ) ) {
			return $out;
		}
		$declared = Mobo_Core_Order_Price_Review::extract_snapshot_unit( $snapshot );
		$unit     = '' !== $declared ? $declared : $target_unit;
		$rows     = isset( $snapshot['cart']['items'] ) && is_array( $snapshot['cart']['items'] ) ? $snapshot['cart']['items'] : array();
		foreach ( $rows as $cart_item ) {
			$variant_id = is_array( $cart_item ) && isset( $cart_item['product']['variant'] ) && is_array( $cart_item['product']['variant'] ) && array_key_exists( 'id', $cart_item['product']['variant'] )
				? $this->parse_positive_integer_id( $cart_item['product']['variant']['id'] )
				: 0;
			if ( $variant_id <= 0 ) {
				continue; // Unknown rows already fail the existing cart comparison.
			}
			$price = Mobo_Core_Order_Price_Review::extract_remote_unit_price( $cart_item );
			$fields[ (string) $variant_id ] = $price['field'];
			$out[ (string) $variant_id ][]  = null === $price['price'] ? null : Mobo_Core_Order_Price_Review::convert_unit( $price['price'], $unit, $target_unit );
		}
		return $out;
	}

	/**
	 * Owner decision: the wallet must never pay a Source price that differs from
	 * the price the plugin expects. Runs after the cart rebuild was verified and
	 * BEFORE Checkout, so no remote order exists and no Wallet call happened.
	 * The filled Source cart is intentionally left as is (no destructive call).
	 *
	 * @return true|WP_Error
	 */
	private function enforce_source_price_match_before_checkout( $order, $snapshot, $context ) {
		if ( ! class_exists( 'Mobo_Core_Order_Price_Review' ) ) {
			return $this->fail_mobo_order_submission( $order, 'price_guard_unavailable', 'کنترل قیمت Source در دسترس نیست؛ خرید خودکار برای جلوگیری از پرداخت با قیمت نامعلوم متوقف شد.' );
		}
		/* Per-Connection kill-switch (default ON) for Sources whose cart price format differs. */
		if ( ! Mobo_Core_Order_Price_Review::guard_enabled() ) {
			$this->append_order_log( $order, 'source_price_check_disabled', array( 'setting' => Mobo_Core_Order_Price_Review::OPTION_GUARD_ENABLED ) );
			return true;
		}
		$connection_id = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		$contract      = class_exists( 'Mobo_Core_Money_Policy' ) ? Mobo_Core_Money_Policy::get_source_contract( $connection_id, true ) : array( 'unit' => '' );
		$unit          = Mobo_Core_Order_Price_Review::normalize_unit( isset( $contract['unit'] ) ? $contract['unit'] : '' );

		$fields     = array();
		$accepted   = array();
		$tolerance  = Mobo_Core_Order_Price_Review::tolerance_percent();
		$expected   = $this->build_expected_source_unit_prices( $order );
		$remote     = $this->build_remote_source_unit_prices( $snapshot, $unit, $fields );
		/* Cheaper (>= 50%) or within the per-Connection tolerance is paid
		 * automatically; a higher or implausible Source price is held. */
		$mismatches = '' === $unit ? array() : Mobo_Core_Order_Price_Review::evaluate_lines( $expected, $remote, $tolerance, $accepted );
		if ( '' === $unit ) {
			foreach ( $expected as $key => $line ) {
				$mismatches[] = array( 'variantId' => (string) $key, 'name' => $line['name'], 'expected' => $line['expected'], 'remote' => null, 'reason' => 'source_unit_unknown' );
			}
		}
		$origins = array();
		foreach ( $expected as $key => $line ) {
			$origins[ $key ] = $line['origin'];
		}

		if ( empty( $mismatches ) ) {
			$this->append_order_log( $order, 'source_price_check_passed', array( 'unit' => $unit, 'lines' => count( $expected ), 'expectedOrigin' => $origins, 'remoteField' => $fields, 'tolerancePercent' => $tolerance, 'acceptedDifferences' => $accepted ) );
			if ( ! empty( $accepted ) ) {
				$order->add_order_note( "قیمت Source با قیمت مورد انتظار متفاوت بود ولی در محدوده مجاز است (ارزان‌تر، یا گران‌تر تا {$tolerance}٪)؛ خرید خودکار ادامه یافت.\n" . implode( "\n", Mobo_Core_Order_Price_Review::describe_mismatches( $accepted, $unit ) ) );
			}
			if ( Mobo_Core_Order_Price_Review::STATUS === sanitize_key( (string) $order->get_meta( '_mobo_order_price_review_cleared_from', true ) ) ) {
				Mobo_Core_Order_Price_Review::unregister_order( absint( $order->get_id() ) );
			}
			return true;
		}

		$fingerprint  = Mobo_Core_Order_Price_Review::mismatch_fingerprint( $mismatches );
		$acknowledged = is_array( $context )
			&& 'admin_manual_retry' === sanitize_key( (string) ( isset( $context['trigger'] ) ? $context['trigger'] : '' ) )
			&& ! empty( $context['priceReviewAcknowledged'] )
			&& hash_equals( (string) $context['priceReviewAcknowledged'], $fingerprint );
		if ( $acknowledged ) {
			/* The administrator explicitly reviewed exactly these Source prices. */
			$this->append_order_log( $order, 'source_price_difference_accepted_by_admin', array( 'unit' => $unit, 'mismatches' => $mismatches, 'userId' => absint( isset( $context['userId'] ) ? $context['userId'] : 0 ) ) );
			$order->add_order_note( 'مدیر اختلاف قیمت Source را بررسی و تأیید کرد؛ خرید با قیمت فعلی Source ادامه یافت.' );
			return true;
		}

		return $this->mark_order_price_review( $order, $mismatches, $unit, $fingerprint, $origins, $fields );
	}

	/**
	 * Terminal-for-automation state "needs manual review: price difference".
	 * It is not "queued"/"running"/"uncertain", so the queue row is retired and
	 * the admin Retry button (with its existing safety checks) stays available.
	 *
	 * @return WP_Error
	 */
	private function mark_order_price_review( $order, $mismatches, $unit, $fingerprint, $origins = array(), $fields = array() ) {
		$message = 'نیازمند بررسی دستی: قیمت Source از قیمت مورد انتظار بیشتر است یا قابل اطمینان نیست؛ پرداخت از کیف پول انجام نشد.';
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_order_submission_price_review', $message );
		}
		$lines  = Mobo_Core_Order_Price_Review::describe_mismatches( $mismatches, $unit );
		$stored = array();
		foreach ( is_array( $mismatches ) ? $mismatches : array() as $row ) {
			$stored[] = array(
				'variantId' => sanitize_text_field( (string) ( isset( $row['variantId'] ) ? $row['variantId'] : '' ) ),
				'name'      => sanitize_text_field( (string) ( isset( $row['name'] ) ? $row['name'] : '' ) ),
				'expected'  => isset( $row['expected'] ) && null !== $row['expected'] ? sanitize_text_field( (string) $row['expected'] ) : null,
				'remote'    => isset( $row['remote'] ) && null !== $row['remote'] ? sanitize_text_field( (string) $row['remote'] ) : null,
				'reason'    => sanitize_key( (string) ( isset( $row['reason'] ) ? $row['reason'] : '' ) ),
			);
		}

		$order->delete_meta_data( '_mobo_order_submit_attempted' );
		$order->delete_meta_data( '_mobo_order_submit_attempted_at' );
		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$this->clear_order_defer_backoff_meta( $order );
		$order->update_meta_data( '_mobo_order_submit_status', Mobo_Core_Order_Price_Review::STATUS );
		$order->update_meta_data( '_mobo_order_last_error_code', 'source_price_mismatch' );
		$order->update_meta_data( '_mobo_order_last_error', $message );
		$order->update_meta_data( '_mobo_order_price_review_at', time() );
		$order->update_meta_data( '_mobo_order_price_review_unit', $unit );
		$order->update_meta_data( '_mobo_order_price_review_items', $stored );
		$order->update_meta_data( '_mobo_order_price_review_fingerprint', $fingerprint );
		$order->save();

		$order->add_order_note(
			'خرید خودکار از ' . $this->order_brand( $order ) . ' متوقف شد: قیمت Source برای اقلام زیر بیشتر از قیمت مورد انتظار افزونه (یا غیرعادی/نامشخص) است. پرداخت از کیف پول انجام نشد و سفارشی در ' . $this->order_brand( $order ) . " ثبت نشد (سبد Source دست‌نخورده باقی ماند).\n"
			. implode( "\n", $lines )
			. "\nپس از بررسی، در کادر «ثبت سفارش در " . $this->order_brand( $order ) . "» دکمه «بررسی کردم؛ خرید با قیمت فعلی Source» را بزنید تا خرید با همین قیمت‌های Source انجام شود. اگر همگام‌سازی بعدی قیمت را قابل قبول کند، افزونه سفارش را خودکار دوباره بررسی می‌کند."
		);
		$this->append_order_log( $order, 'order_submission_price_review', array( 'unit' => $unit, 'mismatches' => $mismatches, 'expectedOrigin' => $origins, 'remoteField' => $fields ) );

		Mobo_Core_Order_Price_Review::register_order( absint( $order->get_id() ) );
		$variant_ids = array();
		$reasons     = array();
		foreach ( $stored as $row ) {
			$variant_ids[] = $row['variantId'];
			$reasons[]     = $row['reason'];
		}
		$this->report_order_problem(
			$order,
			'order_price_review_held',
			'warn',
			'خرید خودکار سفارش به‌دلیل قیمت بالاتر یا نامطمئن Source برای بررسی مدیر نگه داشته شد',
			'Source price above the expected price (or not trustworthy); no wallet payment was made.',
			array(
				'unit'       => sanitize_key( (string) $unit ),
				'lines'      => count( $stored ),
				'variantIds' => array_slice( $variant_ids, 0, 20 ),
				'reasons'    => array_values( array_unique( array_filter( $reasons ) ) ),
			)
		);
		$mailed = Mobo_Core_Order_Price_Review::send_admin_email_once( $order, $mismatches, $unit );
		$this->append_order_log( $order, 'order_price_review_admin_email', array( 'sent' => $mailed ) );

		return new WP_Error( 'mobo_core_order_submission_price_review', $message, array( 'reason' => 'source_price_mismatch' ) );
	}

	/**
	 * Stop a purchase when the WooCommerce order becomes ineligible before payment.
	 * Remote cart/checkout preparation may have happened, but Wallet Payment has not.
	 *
	 * @return WP_Error
	 */
	private function abort_mobo_order_submission_before_payment( $order, $code, $message ) {
		$message = sanitize_text_field( (string) $message );
		$code    = sanitize_key( (string) $code );
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mobo_core_order_submission_aborted', $message );
		}

		$order->delete_meta_data( '_mobo_order_submit_attempted' );
		$order->delete_meta_data( '_mobo_order_submit_attempted_at' );
		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$order->update_meta_data( '_mobo_order_submit_status', 'aborted' );
		$order->update_meta_data( '_mobo_order_last_error_code', $code );
		$order->update_meta_data( '_mobo_order_last_error', $message );
		$this->clear_order_defer_backoff_meta( $order );
		$order->save();
		$order->add_order_note( 'پرداخت سفارش در ' . $this->order_brand( $order ) . ' قبل از مرحله Wallet متوقف شد: ' . $message );
		$this->append_order_log( $order, 'order_submission_aborted_before_payment', array( 'code' => $code, 'message' => $message ) );
		return new WP_Error( 'mobo_core_order_submission_aborted', $message, array( 'reason' => $code ) );
	}

	private function fail_mobo_order_submission( $order, $code, $message ) {
		$detail  = sanitize_text_field( (string) $message );
		$message = $this->persian_submission_message( $code, $detail, $order );
		$order->update_meta_data( '_mobo_order_submit_status', 'failed' );
		$order->delete_meta_data( '_mobo_order_submit_queued' );
		$order->delete_meta_data( '_mobo_order_submit_context' );
		$order->update_meta_data( '_mobo_order_last_error_code', sanitize_key( (string) $code ) );
		$order->update_meta_data( '_mobo_order_last_error', $message );
		$order->update_meta_data( '_mobo_order_last_error_detail', $detail );
		$order->update_meta_data( '_mobo_order_failed_at', time() );
		$this->clear_order_defer_backoff_meta( $order );
		$order->save();
		$order->add_order_note( 'ثبت سفارش در ' . $this->order_brand( $order ) . ' ناموفق بود: ' . $message );
		$this->append_order_log( $order, 'order_submission_failed', array( 'code' => $code, 'message' => $detail ) );
		$this->record_order_outcome( $order, 'failed', $code, $message );
		return new WP_Error( 'mobo_core_order_submission_failed', $message );
	}

	private function append_order_log( $order, $action, $context = array() ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$log = $order->get_meta( '_mobo_order_submission_log', true );
		if ( ! is_array( $log ) ) {
			$log = array();
		}

		$log[] = array(
			'time'    => time(),
			'date'    => function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i:s' ) : gmdate( 'Y-m-d H:i:s' ),
			'action'  => sanitize_key( (string) $action ),
			'context' => $this->sanitize_order_log_value( $context ),
		);

		if ( count( $log ) > 80 ) {
			$log = array_slice( $log, -80 );
		}

		$order->update_meta_data( '_mobo_order_submission_log', $log );
		$order->save();
	}

	/**
	 * Keep endpoint diagnostics without persisting query-string secrets such as the
	 * checkout token used by details/shippings requests.
	 *
	 * @param mixed $path Relative Mobo API path.
	 * @return string
	 */
	private function sanitize_mobo_log_path( $path ) {
		$path = (string) $path;
		$parts = explode( '?', $path, 2 );
		$base = sanitize_text_field( (string) $parts[0] );
		if ( count( $parts ) < 2 || '' === trim( (string) $parts[1] ) ) {
			return $base;
		}

		/* The query is never required for support diagnosis; endpoint + HTTP status are
		 * sufficient. Dropping the entire query also protects future secret parameters. */
		return $base . '?[query-masked]';
	}

	private function sanitize_order_response_body( $body ) {
		$body = (string) $body;
		$json = json_decode( $body, true );
		if ( is_array( $json ) ) {
			return $this->sanitize_order_log_value( $json );
		}

		/* HTML/plain-text error pages can contain reflected request data, usernames,
		 * addresses or gateway/session details with no keys available for redaction.
		 * Persist only bounded diagnostics, never the raw non-JSON body. */
		return array(
			'nonJsonBodyOmitted' => true,
			'bytes'              => strlen( $body ),
			'sha256'             => hash( 'sha256', $body ),
		);
	}

	/**
	 * Whether a normalized log key may contain credentials or replayable secrets.
	 *
	 * @param mixed $key Key.
	 * @return bool
	 */
	private function is_sensitive_log_key( $key ) {
		$key = is_string( $key ) ? sanitize_key( $key ) : '';
		return in_array(
			$key,
			array( 'password', 'username', 'userauth', 'csrf', 'csrftoken', 'csrf_token', 'cookie', 'cart', 'token', 'authorization', 'x-sec', 'x_sec', 'securitycode', 'security_code', 'package_token', 'sendername', 'sendermobile', 'billingname', 'billingmobile', 'recipientname', 'recipientmobile', 'name', 'mobile', 'phone', 'email', 'address', 'address1', 'address2', 'zipcode', 'postcode' ),
			true
		);
	}

	private function sanitize_order_log_value( $value ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $key => $item ) {
				$clean_key = is_string( $key ) ? sanitize_key( (string) $key ) : absint( $key );
				if ( $this->is_sensitive_log_key( $clean_key ) ) {
					$out[ $clean_key ] = '[masked]';
				} else {
					$out[ $clean_key ] = $this->sanitize_order_log_value( $item );
				}
			}
			return $out;
		}

		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			return $value;
		}

		$value = sanitize_text_field( (string) $value );
		return strlen( $value ) > 2000 ? substr( $value, 0, 2000 ) . '...' : $value;
	}

	public function register_order_meta_box( $screen = '', $object = null ) {
		$order = null !== $object ? $this->resolve_admin_order_object( $object ) : null;
		add_meta_box(
			'mobo_core_order_submission_box',
			'ثبت سفارش در ' . esc_html( $order instanceof WC_Order ? $this->order_brand( $order ) : self::site_brand() ),
			array( $this, 'render_order_meta_box' ),
			array( 'shop_order', 'woocommerce_page_wc-orders' ),
			'side',
			'high'
		);
	}

	public function handle_admin_retry_mobo_order_submission() {
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $request_method ) {
			wp_die( esc_html__( 'این عملیات فقط با درخواست امن POST مجاز است.', 'mobo-core' ), '', array( 'response' => 405 ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		/* A manual Retry can spend the merchant's Source wallet: require the store
		 * management capability (shop managers have it) in addition to the per-order
		 * edit capability, and keep the per-order nonce. */
		if ( $order_id <= 0 || ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_shop_order', $order_id ) ) {
			wp_die( esc_html__( 'شما دسترسی لازم را ندارید.', 'mobo-core' ) );
		}

		check_admin_referer( 'mobo_core_retry_mobo_order_submission_' . $order_id );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=shop_order' ) );
			exit;
		}
		$brand = $this->order_brand( $order ); // 10.34.86: owning Connection's brand for the admin notes below.

		if ( 'yes' === (string) $order->get_meta( '_mobo_order_submitted', true ) || '' !== (string) $order->get_meta( '_mobo_order_id', true ) ) {
			$order->add_order_note( 'ارسال مجدد به ' . $brand . ' انجام نشد، چون این سفارش قبلاً در ' . $brand . ' ثبت شده است.' );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
			exit;
		}

		/* UI audit 1: "Dismiss (never send)" is final. The administrator said the
		 * order must not be bought (often: already bought by hand) - a stale page
		 * or a replayed request must not buy it a second time. */
		if ( 'dismissed_stale' === sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) ) ) {
			$order->add_order_note( 'ارسال به ' . $brand . ' انجام نشد: این سفارش قبلاً با «رد (ارسال نشود)» رد شده است و افزونه آن را به ' . $brand . ' ارسال نمی‌کند. اگر هنوز باید خریده شود، آن را مستقیم در پنل ' . $brand . ' ثبت کنید.' );
			$this->append_order_log( $order, 'admin_manual_retry_refused_dismissed', array( 'userId' => get_current_user_id() ) );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
			exit;
		}

		/* Round 6 item 4: for a held order Retry is the administrator's Send (same
		 * capability + nonce checks above), so a held order never loses its Send. */
		if ( in_array( sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) ), array( 'held_stale', self::COMPLETED_REVIEW_STATUS, self::ADDRESS_HOLD_STATUS, self::UNPAID_REVIEW_STATUS ), true ) ) {
			$this->release_held_order_by_admin( $order, 'admin_retry_as_send' );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
			exit;
		}

		if ( ! $this->order_status_allows_submission( $order ) ) {
			$order->add_order_note( 'ارسال به ' . $brand . ' انجام نشد، چون سفارش در وضعیت درحال انجام نیست.' );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
			exit;
		}

		if ( $this->clone_guard_blocks_purchase() ) {
			$order->add_order_note( 'ارسال دستی به ' . $brand . ' انجام نشد. ' . Mobo_Core_Clone_Guard::blocked_message() );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
			exit;
		}

		$attempt_state    = $this->get_order_submission_attempt_state( $order );
		$submit_status    = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
		$verified_absent  = isset( $_POST['verified_absent'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['verified_absent'] ) );
		$currently_queued = 'queued' === $submit_status || $this->is_order_id_in_option_queue( $order_id );
		$pending_remote_id = absint( $order->get_meta( '_mobo_order_pending_remote_id', true ) );
		$pending_token = $this->parse_mobo_cart_token( $order->get_meta( '_mobo_order_pending_token', true ) );

		/* A known remote order with an unproven payment keeps a queue row only for
		 * read-only reconciliation; the administrator's re-check is the same read
		 * (never a new Checkout), so it is allowed while that row exists. */
		$recheck_only = $pending_remote_id > 0 && '' !== $pending_token && in_array( $attempt_state, array( 'running_stale', 'uncertain' ), true );
		if ( 'running_recent' === $attempt_state || ( $currently_queued && ! $recheck_only ) ) {
			$order->add_order_note( 'ارسال مجدد به ' . $brand . ' انجام نشد، چون تلاش قبلی هنوز در حال اجرا یا در صف است.' );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
			exit;
		}

		/* 10.34.87: the administrator's retry is the only way to lift an old mixed hold. */
		$this->admin_mixed_release_order_id = absint( $order_id );
		$scope = $this->get_order_mobo_item_scope( $order );
		if ( 'invalid' === sanitize_key( (string) ( isset( $scope['status'] ) ? $scope['status'] : '' ) ) ) {
			$this->mark_order_scope_invalid( $order, $scope, 'admin_manual_retry' );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
			exit;
		}
		if ( ! $this->order_scope_has_mobo_items( $scope ) ) {
			$this->mark_order_as_not_mobo( $order, $scope, 'admin_manual_retry' );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
			exit;
		}
		if ( ! $this->order_scope_is_submittable( $scope ) ) {
			$this->mark_order_scope_unsubmittable( $order, $scope, 'admin_manual_retry' );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
			exit;
		}

		$connection_block_reason = $this->get_order_submission_connection_block_reason( $scope );
		if ( '' !== $connection_block_reason ) {
			$order->add_order_note( 'ارسال دستی به ' . $brand . ' انجام نشد: ' . $connection_block_reason );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
			exit;
		}

		if ( in_array( $attempt_state, array( 'running_stale', 'uncertain' ), true ) ) {
			if ( $pending_remote_id > 0 && '' !== $pending_token && class_exists( 'Mobo_Core_Connection_Context' ) ) {
				$connection_id = absint( isset( $scope['connectionId'] ) ? $scope['connectionId'] : 0 );
				$reconciled = $connection_id > 0 ? Mobo_Core_Connection_Context::run( $connection_id, function () use ( $order ) { return $this->positive_reconcile_read( function () use ( $order ) { return $this->reconcile_uncertain_paid_order_with_cart_lock( $order ); } ); } ) : new WP_Error( 'mobo_core_order_connection_context_missing', 'Order Source context is unavailable.' );
				if ( true === $reconciled ) {
					$order = wc_get_order( $order_id );
					if ( $order instanceof WC_Order ) { $order->add_order_note( 'وضعیت مبهم با استعلام مثبت از ' . $brand . ' بازیابی شد؛ سفارش قبلی پرداخت‌شده بود و ارسال دوباره انجام نشد.' ); }
					wp_safe_redirect( wp_get_referer() ? wp_get_referer() : ( $order instanceof WC_Order ? $order->get_edit_order_url() : admin_url( 'edit.php?post_type=shop_order' ) ) );
					exit;
				}
				if ( is_wp_error( $reconciled ) && 'mobo_core_order_reconciliation_lines_mismatch' === $reconciled->get_error_code() ) {
					/* hold_paid_remote_order_mismatch() already wrote the note. */
					wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
					exit;
				}
				if ( $this->order_remote_lines_known_mismatch( $order, $pending_remote_id ) ) {
					$order->add_order_note( sprintf( 'سفارش %2$s #%1$d اقلامی متفاوت با این سفارش دارد و پرداخت نشده است؛ خرید تازه‌ای انجام نشد. آن را در پنل %2$s پرداخت نکنید؛ در %2$s لغو کنید و «سفارش را در %2$s لغو کردم» را بزنید.', $pending_remote_id, $brand ) );
					wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
					exit;
				}
				$order->add_order_note( sprintf( 'سفارش %2$s #%1$d وجود دارد اما پرداخت آن در %2$s تأیید نشد؛ خرید تازه‌ای انجام نشد. یا آن را در پنل %2$s پرداخت کنید و دوباره «بررسی دوباره پرداخت در %2$s» را بزنید، یا آن را در %2$s لغو کنید و «سفارش را در %2$s لغو کردم» را بزنید.', $pending_remote_id, $brand ) );
				wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
				exit;
			}
			/* B2-6: only a cart token survived (Checkout answer lost). Before an
			 * administrator's "verified absent" retry may run a NEW Checkout, look the
			 * remote order up by that token; if it exists, never create a second one. */
			if ( $pending_remote_id <= 0 && '' !== $pending_token && class_exists( 'Mobo_Core_Connection_Context' ) ) {
				$connection_id = absint( isset( $scope['connectionId'] ) ? $scope['connectionId'] : 0 );
				$discovered    = $connection_id > 0 ? Mobo_Core_Connection_Context::run( $connection_id, function () use ( $order ) { return $this->reconcile_uncertain_paid_order_with_cart_lock( $order ); } ) : null;
				$order         = wc_get_order( $order_id );
				if ( true === $discovered || ( $order instanceof WC_Order && absint( $order->get_meta( '_mobo_order_pending_remote_id', true ) ) > 0 ) ) {
					if ( $order instanceof WC_Order ) {
						$order->add_order_note( true === $discovered ? 'سفارش قبلی با شناسه سبد در ' . $brand . ' پیدا شد و پرداخت آن تأیید شد؛ ارسال دوباره لازم نیست.' : 'سفارش قبلی با شناسه سبد در ' . $brand . ' پیدا شد ولی پرداخت آن تأیید نشد. سفارش تازه ساخته نشد؛ یا آن را در پنل ' . $brand . ' پرداخت کنید و «بررسی دوباره پرداخت در ' . $brand . '» را بزنید، یا آن را در ' . $brand . ' لغو کنید و «سفارش را در ' . $brand . ' لغو کردم» را بزنید.' );
					}
					wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=shop_order' ) );
					exit;
				}
				if ( ! $order instanceof WC_Order ) {
					wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=shop_order' ) );
					exit;
				}
			}
			if ( ! $verified_absent ) {
				$order->add_order_note( 'ارسال دوباره انجام نشد: نتیجه تلاش قبلی معلوم نیست و شناسه‌ای برای استعلام از ' . $brand . ' ثبت نشده است. ابتدا در پنل ' . $brand . ' بررسی کنید که سفارشی ساخته یا پرداخت نشده باشد، سپس دکمه «تأیید عدم ثبت در ' . $brand . ' و ارسال مجدد» را بزنید.' );
				wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
				exit;
			}
		}

		/* Retrying a price-review order is the administrator's explicit acceptance of
		 * exactly the Source prices that were reviewed. If the Source price changed
		 * again since then, the guard stops once more with a fresh review. */
		$retry_context = array( 'trigger' => 'admin_manual_retry', 'userId' => get_current_user_id(), 'verifiedAbsentInMobo' => $verified_absent );
		if ( 'price_review' === $submit_status ) {
			$retry_context['priceReviewAcknowledged'] = sanitize_text_field( (string) $order->get_meta( '_mobo_order_price_review_fingerprint', true ) );
		}

		$this->append_order_log(
			$order,
			'admin_manual_retry_requested',
			array(
				'userId'                 => get_current_user_id(),
				'previousAttemptState'   => $attempt_state,
				'verifiedAbsentInMobo'   => $verified_absent,
				'priceReviewAcknowledged' => 'price_review' === $submit_status,
			)
		);
		$this->approve_unpaid_order_by_admin( $order ); // Owner 2026-12-12: the administrator's Retry approves a pay-later order.
		$result = $this->submit_order_to_mobo( $order, $retry_context );

		if ( true === $result ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order ) {
				$purchase_fingerprint = sanitize_text_field( (string) $order->get_meta( '_mobo_order_purchase_business_fingerprint', true ) );
				if ( '' !== $purchase_fingerprint ) {
					$this->mark_post_payment_order_divergence( $order_id, array( 'fingerprint' => $purchase_fingerprint ) );
					$order = wc_get_order( $order_id );
				}
				if ( ! $order instanceof WC_Order ) {
					wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=shop_order' ) );
					exit;
				}
				$post_payment_diverged = 'yes' === (string) $order->get_meta( '_mobo_order_post_payment_diverged', true );
				$current_status        = sanitize_key( (string) $order->get_status() );

				if ( $post_payment_diverged || 'processing' !== $current_status ) {
					$order->update_meta_data( '_mobo_order_requires_review', 'yes' );
					$order->save();
					$this->append_order_log(
						$order,
						'admin_retry_status_transition_suppressed',
						array(
							'wooStatus'           => $current_status,
							'postPaymentDiverged' => $post_payment_diverged,
						)
					);
				} elseif (
					'all_mobo' === (string) $scope['status']
					&& Mobo_Core_Settings::enabled( 'mobo_core_mobo_order_auto_complete_enabled', '1' )
				) {
					$order->update_status( 'completed', 'همه اقلام سفارش از ' . $brand . ' بودند؛ سفارش با موفقیت در ' . $brand . ' ثبت شد و وضعیت به تکمیل شده تغییر کرد.', true );
				}
			}
		} elseif ( is_wp_error( $result ) ) {
			/* B2-10: an admin retry that stops before any writer recorded a state
			 * (busy, superseded, context change) still tells the administrator why. */
			$fresh_order = wc_get_order( $order_id );
			if ( $fresh_order instanceof WC_Order ) {
				$retry_note = $this->admin_retry_outcome_note( $result, $fresh_order );
				if ( '' !== $retry_note ) {
					$fresh_order->add_order_note( $retry_note );
				}
				$this->append_order_log( $fresh_order, 'admin_manual_retry_outcome', array( 'code' => sanitize_key( (string) $result->get_error_code() ) ) );
			}
		}

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : $order->get_edit_order_url() );
		exit;
	}

	public function handle_admin_clear_mobo_order_log() {
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $request_method ) {
			wp_die( esc_html__( 'این عملیات فقط با درخواست امن POST مجاز است.', 'mobo-core' ), '', array( 'response' => 405 ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		if ( $order_id <= 0 || ! current_user_can( 'edit_shop_order', $order_id ) ) {
			wp_die( esc_html__( 'شما دسترسی لازم را ندارید.', 'mobo-core' ) );
		}

		check_admin_referer( 'mobo_core_clear_mobo_order_log_' . $order_id );
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			$order->delete_meta_data( '_mobo_order_submission_log' );
			$order->save();
		}

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=shop_order' ) );
		exit;
	}

	/** Return an operator-facing reason when the order owner's Connection cannot mutate runtime state. */
	private function get_order_submission_connection_block_reason( $scope ) {
		$connection_id = is_array( $scope ) && isset( $scope['connectionId'] ) ? absint( $scope['connectionId'] ) : 0;
		if ( $connection_id <= 0 || ! class_exists( 'Mobo_Core_Connection_Repository' ) ) {
			return 'اتصال مالک این سفارش قابل تشخیص نیست؛ ارسال به ' . self::scope_brand( $scope ) . ' متوقف است.';
		}
		$connection = Mobo_Core_Connection_Repository::get_by_id( $connection_id );
		if ( ! is_array( $connection ) ) {
			return 'اتصال مالک این سفارش دیگر در دسترس نیست؛ ارسال به ' . self::source_brand( -1 ) . ' متوقف است.';
		}
		if ( empty( $connection['is_enabled'] ) ) {
			return 'اتصال مالک این سفارش غیرفعال است. ابتدا وضعیت Connection را بررسی کنید.';
		}
		if ( ! Mobo_Core_Connection_Repository::is_provisioned( $connection ) ) {
			return 'اتصال مالک این سفارش هنوز Provision نشده است. ابتدا صفحه «اتصال و لایسنس» را تکمیل/بررسی کنید.';
		}
		if ( ! class_exists( 'Mobo_Core_Money_Policy' ) ) {
			return 'سیاست واحد پول افزونه در دسترس نیست؛ ارسال سفارش Fail-Closed متوقف شده است.';
		}
		$money_status = Mobo_Core_Money_Policy::compatibility_status( $connection_id, true );
		if ( empty( $money_status['compatible'] ) ) {
			$source_unit = sanitize_text_field( (string) ( $money_status['sourceUnit'] ?? '' ) );
			$store_unit = sanitize_text_field( (string) ( $money_status['storeUnit'] ?? '' ) );
			if ( '' !== $source_unit && '' !== $store_unit ) {
				return sprintf( 'واحد پول Source (%s) با واحد پول WooCommerce (%s) سازگار نیست؛ ارسال سفارش متوقف است.', $source_unit, $store_unit );
			}
			return 'قرارداد واحد پول این Connection ناقص است؛ Backend باید Connection را مجدداً Provision کند.';
		}
		static $multi_runtime_ready = null;
		if ( null === $multi_runtime_ready ) {
			$multi_runtime_ready = Mobo_Core_Connection_Repository::multi_connection_runtime_ready();
		}
		if ( ! $multi_runtime_ready ) {
			return 'مالکیت Multi-Connection هنوز برای runtime آماده نیست؛ ارسال سفارش Fail-Closed باقی می‌ماند.';
		}
		return '';
	}

	/**
	 * Build one authoritative administrator-facing state for Order List and Order Detail.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function get_order_admin_submission_state( $order ) {
		$state = array(
			'label'                  => '—',
			'message'                => '',
			'tone'                   => 'neutral',
			'canRetry'               => false,
			'requiresVerifiedAbsent' => false,
			'retryLabel'             => 'ارسال به ' . self::site_brand(),
			'scope'                  => array(),
			'brand'                  => self::site_brand(),
		);
		if ( ! $order instanceof WC_Order ) {
			return $state;
		}

		$requires_review       = 'yes' === (string) $order->get_meta( '_mobo_order_requires_review', true );
		$post_payment_diverged = 'yes' === (string) $order->get_meta( '_mobo_order_post_payment_diverged', true );
		$submitted             = 'yes' === (string) $order->get_meta( '_mobo_order_submitted', true );
		$mobo_order_id         = absint( $order->get_meta( '_mobo_order_id', true ) );

		/* Submitted orders do not need a fresh catalogue/scope walk merely to render
		 * the order list. Their durable remote-success/review evidence is authoritative. */
		if ( $submitted || $mobo_order_id > 0 ) {
			$brand          = $this->captured_order_brand( $order ); // 10.34.86: no scope walk on the order list.
			$state['brand'] = $brand;
			if ( '' !== (string) $order->get_meta( '_mobo_order_bought_unproven', true ) ) {
				/* UI audit 3: purchase data that may belong to another order is not "bought". */
				$state['label']   = 'خرید این سفارش ثابت نشده؛ بررسی کنید';
				$state['tone']    = 'error';
				$state['message'] = 'داده‌ی خرید ' . $brand . ' روی این سفارش ثابت نمی‌شود (ممکن است از سفارش دیگری کپی شده باشد). افزونه این سفارش را خودکار نمی‌خرد؛ سفارش ' . $brand . ' را در پنل ' . $brand . ' بررسی کنید.';
				return $state;
			}
			if ( $requires_review || $post_payment_diverged ) {
				$state['label']   = 'ثبت شد؛ نیازمند بررسی';
				$state['tone']    = 'warning';
				$state['message'] = $post_payment_diverged
					? 'سفارش/پرداخت در ' . $brand . ' ثبت شده است، اما وضعیت تجاری WooCommerce پس از مرز پرداخت تغییر کرده یا قابل تأیید نبوده است. این سفارش را دوباره به ' . $brand . ' ارسال نکنید؛ اقلام، تعداد، آدرس و روش ارسال را با سفارش ' . $brand . ' تطبیق دهید.'
					: 'سفارش در ' . $brand . ' ثبت شده است اما یک وضعیت پس از ثبت نیازمند بررسی مدیر است. این سفارش را دوباره به ' . $brand . ' ارسال نکنید و جزئیات فنی/یادداشت‌های سفارش را بررسی کنید.';
			} else {
				$state['label']   = $mobo_order_id > 0 ? 'ثبت شد #' . $mobo_order_id : 'ثبت شد';
				$state['tone']    = 'success';
				$state['message'] = 'این سفارش در ' . $brand . ' ثبت شده است و ارسال مجدد مجاز نیست.';
			}
			return $state;
		}

		$scope                 = $this->get_order_mobo_item_scope( $order );
		$scope_status          = sanitize_key( (string) ( isset( $scope['status'] ) ? $scope['status'] : 'invalid' ) );
		$submit_status         = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
		$attempt_state         = $this->get_order_submission_attempt_state( $order );
		$currently_queued      = 'queued' === $submit_status || $this->is_order_id_in_option_queue( $order->get_id() );
		$last_error            = sanitize_text_field( (string) $order->get_meta( '_mobo_order_last_error', true ) );
		$state['scope']        = $scope;
		$brand                 = self::scope_brand( $scope ); // 10.34.86: owning Connection's brand.
		$state['brand']        = $brand;
		$state['retryLabel']   = 'ارسال به ' . $brand;

		/* UI audit 1: final "never send" decisions. No send button: the manual
		 * send handler refuses dismissed_stale as well (double-purchase guard). */
		$no_send_labels = array(
			'dismissed_stale' => array( 'رد شده توسط مدیر؛ به ' . $brand . ' ارسال نمی‌شود', 'neutral', 'مدیر با «رد (ارسال نشود)» اعلام کرده این سفارش نباید از ' . $brand . ' خریده شود (مثلاً قبلاً دستی در ' . $brand . ' ثبت شده است). افزونه آن را به ' . $brand . ' ارسال نمی‌کند، نه خودکار و نه با دکمه. اگر هنوز باید خریده شود، آن را مستقیم در پنل ' . $brand . ' ثبت کنید.' ),
			'held_no_send'    => array( 'نگه‌داشته در نسخه آزمایشی؛ به ' . $brand . ' ارسال نمی‌شود', 'warning', 'ارسال سفارش به ' . $brand . ' در این نسخه آزمایشی افزونه غیرفعال است. سفارش برای بررسی نگه داشته شد و هیچ خرید یا برداشتی از کیف پول ' . $brand . ' انجام نشد.' ),
		);
		if ( isset( $no_send_labels[ $submit_status ] ) ) {
			$state['label']   = $no_send_labels[ $submit_status ][0];
			$state['tone']    = $no_send_labels[ $submit_status ][1];
			$state['message'] = $no_send_labels[ $submit_status ][2];
			return $state;
		}

		if ( 'invalid' === $scope_status ) {
			$state['label']   = 'هویت نامشخص؛ نیازمند بررسی';
			$state['tone']    = 'error';
			$state['message'] = $this->build_unsubmittable_order_message( $scope );
			return $state;
		}
		if ( ! $this->order_scope_has_mobo_items( $scope ) ) {
			$state['label']   = 'مربوط به ' . $brand . ' نیست';
			$state['message'] = 'این سفارش آیتم قابل ارسال به ' . $brand . ' ندارد و هیچ عملیات ارسال به ' . $brand . ' برای آن لازم نیست.';
			return $state;
		}
		if ( 'mixed' === $scope_status && ! empty( $scope['mixedHeld'] ) && absint( $scope['mixedShippingId'] ?? 0 ) > 0
			&& ! $this->mixed_cart_blocked_for_connection_ids( array( absint( $scope['connectionId'] ?? 0 ) ) )
			&& $this->order_status_allows_submission( $order ) && ! $currently_queued && 'running_recent' !== $attempt_state ) {
			/* Review 87-2: an order held as mixed before its mapping existed is bought
			 * only when the administrator presses the button. */
			$state['label']       = 'ترکیبی؛ منتظر تصمیم شما';
			$state['tone']        = 'warning';
			$state['message']     = 'این سفارش ترکیبی پیش از انتخاب «نگاشت سفارش ترکیبی» برای بررسی نگه داشته شده بود و خودکار خریده نمی‌شود. اگر بخش ' . $brand . ' آن را دستی نخریده‌اید، «ارسال به ' . $brand . '» را بزنید تا فقط کالاهای ' . $brand . ' خریده شوند.';
			$state['canRetry']    = true;
			$state['confirmText'] = 'مطمئن هستید بخش ' . $brand . ' این سفارش قبلاً دستی خریده نشده است؟ فقط کالاهای ' . $brand . ' خریده و به آدرس مشتری ارسال می‌شوند.';
			return $state;
		}
		if ( ! $this->order_scope_is_submittable( $scope ) ) {
			$state['label']   = 'multi_connection' === $scope_status ? 'چند اتصال؛ ارسال نمی‌شود' : ( 'mixed' === $scope_status ? 'ترکیبی؛ برای بررسی دستی نگه داشته شد' : 'ارسال مسدود است' );
			$state['tone']    = in_array( $scope_status, array( 'multi_connection', 'invalid' ), true ) ? 'error' : 'warning';
			$state['message'] = $this->build_unsubmittable_order_message( $scope );
			return $state;
		}

		if ( $this->clone_guard_blocks_purchase() ) {
			$state['label']   = 'سایت کپی/staging؛ خرید متوقف';
			$state['tone']    = 'error';
			$state['message'] = Mobo_Core_Clone_Guard::blocked_message();
			return $state;
		}

		$connection_block_reason = $this->get_order_submission_connection_block_reason( $scope );
		if ( '' !== $connection_block_reason ) {
			$state['label']   = 'اتصال مالک آماده نیست';
			$state['tone']    = 'error';
			$state['message'] = $connection_block_reason;
			return $state;
		}

		if ( 'blocked_clone' === $submit_status && 'processing' === sanitize_key( (string) $order->get_status() ) && ! in_array( $attempt_state, array( 'running_recent', 'running_stale', 'uncertain' ), true ) ) {
			$state['label']      = 'نگه‌داشته‌شده (سایت کپی)؛ نیازمند بررسی';
			$state['tone']       = 'warning';
			$state['message']    = 'این سفارش زمانی پرداخت شد که سایت نسخه کپی یا دامنه آن تغییرکرده تشخیص داده شده بود و خودکار ارسال نشد. پیش از ارسال دستی بررسی کنید که این سفارش قبلاً از سایت اصلی در ' . $brand . ' ثبت نشده باشد.';
			$state['canRetry']   = true;
			$state['retryLabel'] = 'بررسی کردم؛ ارسال دستی به ' . $brand;
			return $state;
		}

		/* Orderbox defect 2: held orders say what they wait for; their Send / Dismiss
		 * buttons are rendered next to this state (no second Retry button). */
		$held_labels = array(
			'held_stale'                  => array( 'منتظر تصمیم شما: ارسال یا رد', 'این سفارش برای خرید خودکار نگه داشته شد. اگر قبلاً دستی در ' . $brand . ' ثبت نشده، «ارسال به ' . $brand . '» را بزنید؛ وگرنه «رد (ارسال نشود)».' ),
			self::UNPAID_REVIEW_STATUS    => array( 'پرداخت در محل؛ منتظر تأیید شما', 'این سفارش هنوز پرداخت نشده و برای جلوگیری از خرید با سفارش جعلی، خودکار از ' . $brand . ' خریده نمی‌شود. اگر سفارش واقعی است «ارسال به ' . $brand . '» را بزنید؛ وگرنه «رد (ارسال نشود)».' ),
			self::COMPLETED_REVIEW_STATUS => array( 'تکمیل‌شده پیش از خرید؛ منتظر تصمیم شما', 'سفارش پیش از تمام شدن خرید از ' . $brand . ' «تکمیل‌شده» شد و خودکار خریده نمی‌شود. «ارسال به ' . $brand . '» یا «رد (ارسال نشود)» را انتخاب کنید.' ),
			/* UI audit 17: Send is allowed here (the purchase re-checks the address
			 * and holds the order again if it is still undecided); say so. */
			self::ADDRESS_HOLD_STATUS     => array( 'منتظر تعیین تکلیف آدرس', 'آدرس این سفارش هنوز در سامانه مرکزی تطبیق آدرس تعیین تکلیف نشده است و خودکار خریده نمی‌شود. پس از اصلاح آدرس سفارش یا تأیید آن در پنل مرکزی، «ارسال به ' . $brand . '» را بزنید؛ اگر آدرس هنوز تعیین تکلیف نشده باشد، خریدی انجام نمی‌شود و سفارش دوباره نگه داشته می‌شود. اگر این سفارش نباید از ' . $brand . ' خریده شود، «رد (ارسال نشود)» را بزنید.' ),
			self::SHIPPING_HOLD_STATUS    => array( 'منتظر نگاشت روش ارسال', 'روش ارسال این سفارش به روش ارسال ' . $brand . ' نگاشت نشده است. پس از افزودن نگاشت، سفارش آماده ارسال می‌شود.' ),
		);
		if ( isset( $held_labels[ $submit_status ] ) && ! in_array( $attempt_state, array( 'running_recent', 'running_stale', 'uncertain' ), true ) ) {
			$state['label']   = $held_labels[ $submit_status ][0];
			$state['tone']    = 'warning';
			$state['message'] = $held_labels[ $submit_status ][1];
			return $state;
		}

		/* A completed order the administrator released (admin_send) or the gateway
		 * completed (payment_complete) is still eligible: same rule as the purchase. */
		if ( ! $this->order_status_allows_submission( $order ) ) {
			$state['label']   = 'خارج از وضعیت ارسال';
			$state['message'] = 'ارسال سفارش به ' . $brand . ' فقط زمانی مجاز است که سفارش WooCommerce در وضعیت «در حال انجام (processing)» باشد.';
			return $state;
		}

		if ( 'running_recent' === $attempt_state ) {
			$state['label']   = 'در حال ارسال';
			$state['tone']    = 'info';
			$state['message'] = 'یک تلاش ارسال هنوز در حال اجرا است. برای جلوگیری از سفارش تکراری، تا پایان آن دکمه ارسال نمایش داده نمی‌شود.';
			return $state;
		}
		$pending_remote_order_id = absint( $order->get_meta( '_mobo_order_pending_remote_id', true ) );
		if ( in_array( $attempt_state, array( 'running_stale', 'uncertain' ), true ) && $pending_remote_order_id > 0 ) {
			/* B2-7: a remote order exists but its payment is not proven. Two exits
			 * (shown even while its reconciliation-only queue row exists):
			 * pay it on the Source and re-check, or cancel it there and confirm. */
			$state['label']         = 'سفارش ' . $brand . ' ساخته شد؛ پرداخت تأیید نشد';
			$state['tone']          = 'error';
			$state['message']       = sprintf( 'سفارش %2$s #%1$d ساخته شده اما پرداخت آن تأیید نشده است (مثلاً موجودی کیف پول کافی نبود). خرید تازه‌ای خودکار انجام نمی‌شود. یا این سفارش را در پنل %2$s پرداخت کنید و «بررسی دوباره پرداخت در %2$s» را بزنید، یا آن را در %2$s لغو کنید و «سفارش را در %2$s لغو کردم» را بزنید.', $pending_remote_order_id, $brand );
			$state['canRetry']      = true;
			$state['retryLabel']    = 'بررسی دوباره پرداخت در ' . $brand;
			$state['confirmText']   = sprintf( 'وضعیت پرداخت سفارش %2$s #%1$d دوباره استعلام شود؟ (خرید تازه‌ای انجام نمی‌شود)', $pending_remote_order_id, $brand );
			$state['remoteOrderId'] = $pending_remote_order_id;
			if ( $this->order_remote_lines_known_mismatch( $order, $pending_remote_order_id ) ) {
				/* That remote order holds other lines (shared Source cart): paying it
				 * would buy someone else's items for this customer. */
				$state['label']       = 'سفارش ' . $brand . ' با اقلام دیگری ساخته شد';
				$state['message']     = sprintf( 'سفارش %2$s #%1$d اقلامی متفاوت با این سفارش دارد (سبد مشترک %2$s هم‌زمان توسط سایت یا کاربر دیگری تغییر کرد). آن را در پنل %2$s پرداخت نکنید؛ در %2$s لغو کنید و «سفارش را در %2$s لغو کردم» را بزنید تا خرید درست انجام شود. خرید تازه‌ای خودکار انجام نمی‌شود.', $pending_remote_order_id, $brand );
				$state['retryLabel']  = 'بررسی دوباره در ' . $brand;
				$state['confirmText'] = sprintf( 'وضعیت سفارش %2$s #%1$d دوباره استعلام شود؟ (خرید تازه‌ای انجام نمی‌شود و این سفارش %2$s به نام این سفارش ثبت نمی‌شود)', $pending_remote_order_id, $brand );
			}
			return $state;
		}
		if ( $currently_queued ) {
			$state['label']   = 'در صف ارسال';
			$state['tone']    = 'info';
			$state['message'] = 'سفارش در صف پردازش ' . $brand . ' قرار دارد. تا تعیین نتیجه صف، دکمه ارسال نمایش داده نمی‌شود.';
			$next_attempt_at  = absint( $order->get_meta( '_mobo_order_submit_next_attempt_at', true ) );
			if ( $next_attempt_at > time() ) {
				$defer_reason = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_defer_reason', true ) );
				if ( 'wallet_balance_insufficient' === $defer_reason ) {
					/* UI audit 4: the merchant has to act (top up the wallet). */
					$state['label']   = 'منتظر شارژ کیف پول ' . $brand;
					$state['tone']    = 'warning';
					$state['message'] = trim( 'موجودی کیف پول ' . $brand . ' برای خرید این سفارش کافی نبود؛ سفارشی در ' . $brand . ' ساخته نشد و مبلغی برداشت نشد. ' . $this->wallet_shortfall_amounts_text( $order, absint( $scope['connectionId'] ?? 0 ) ) )
						. sprintf( ' کیف پول %2$s را شارژ کنید؛ تلاش بعدی خودکار حدود %1$s انجام می‌شود.', self::admin_datetime_label( $next_attempt_at ), $brand );
					return $state;
				}
				$state['label']    = 'در صف؛ تلاش مجدد خودکار';
				$state['message'] .= sprintf(
					' ارسال موقتاً به تعویق افتاده است (علت: %s، تلاش %s). %sتلاش بعدی حدود %s؛ سفارش‌های دیگر منتظر این سفارش نمی‌مانند.',
					$this->persian_reason_label( $defer_reason, 'علت موقت', $order ),
					absint( $order->get_meta( '_mobo_order_submit_defer_count', true ) ),
					preg_match( '/[\x{0600}-\x{06FF}]/u', $last_error ) ? $last_error . ' ' : '',
					self::admin_datetime_label( $next_attempt_at )
				);
			}
			return $state;
		}
		if ( in_array( $attempt_state, array( 'running_stale', 'uncertain' ), true ) ) {
			$state['label']                  = 'نتیجه نامشخص؛ بررسی در ' . $brand;
			$state['tone']                   = 'error';
			$state['message']                = 'ممکن است تلاش قبلی در ' . $brand . ' سفارش یا پرداخت ایجاد کرده باشد. پیش از زدن «تأیید عدم ثبت در ' . $brand . ' و ارسال مجدد»، وجود سفارش/پرداخت را در پنل ' . $brand . ' بررسی کنید.';
			$state['canRetry']               = true;
			$state['requiresVerifiedAbsent'] = true;
			$state['retryLabel']             = 'تأیید عدم ثبت در ' . $brand . ' و ارسال مجدد';
			return $state;
		}

		if ( 'failed' === $submit_status ) {
			$last_code = sanitize_key( (string) $order->get_meta( '_mobo_order_last_error_code', true ) );
			if ( 'remote_order_cancelled_by_admin' === $last_code ) {
				/* UI audit 18: the administrator cancelled the unpaid Mobo order; not a failure. */
				$state['label']      = 'سفارش ' . $brand . ' لغو شد؛ آماده خرید دوباره';
				$state['message']    = '' !== $last_error ? $last_error : 'مدیر تأیید کرد سفارش قبلی ' . $brand . ' لغو شده است. برای خرید دوباره «ارسال مجدد به ' . $brand . '» را بزنید.';
				$state['canRetry']   = true;
				$state['retryLabel'] = 'ارسال مجدد به ' . $brand;
				return $state;
			}
			$retry_left = self::IDENTITY_INCOMPLETE_CODE === $last_code ? $this->identity_incomplete_retry_seconds_left( $order ) : 0;
			if ( $retry_left > 0 ) {
				$state['label']      = 'منتظر همگام‌سازی محصول؛ تلاش خودکار';
				$state['tone']       = 'warning';
				$state['message']    = sprintf( 'شناسه %2$s یک یا چند قلم این سفارش هنوز همگام نشده است و خریدی انجام نشد. پس از همگام‌سازی محصول، سفارش خودکار دوباره ارسال می‌شود؛ اگر تا حدود %1$s دیگر خریده نشد بررسی کنید. اگر محصول را همگام کرده‌اید می‌توانید «ارسال مجدد به %2$s» را بزنید.', self::persian_duration_label( $retry_left ), $brand );
				$state['canRetry']   = true;
				$state['retryLabel'] = 'ارسال مجدد به ' . $brand;
				return $state;
			}
			$state['label']      = 'ارسال ناموفق';
			$state['tone']       = 'error';
			$state['message']    = '' !== $last_error ? 'آخرین تلاش ناموفق بود: ' . $last_error : 'آخرین تلاش ارسال ناموفق بود. جزئیات فنی را بررسی کنید و پس از رفع علت «ارسال مجدد به ' . $brand . '» را بزنید.';
			$state['canRetry']   = true;
			$state['retryLabel'] = 'ارسال مجدد به ' . $brand;
			return $state;
		}
		if ( 'price_review' === $submit_status ) {
			$review_items = $order->get_meta( '_mobo_order_price_review_items', true );
			$review_lines = class_exists( 'Mobo_Core_Order_Price_Review' )
				? Mobo_Core_Order_Price_Review::describe_mismatches( is_array( $review_items ) ? $review_items : array(), (string) $order->get_meta( '_mobo_order_price_review_unit', true ) )
				: array();
			$state['label']       = 'نیازمند بررسی: اختلاف قیمت';
			$state['tone']        = 'warning';
			$state['message']     = 'قیمت Source با قیمت مورد انتظار افزونه تفاوت داشت؛ خرید خودکار و پرداخت از کیف پول انجام نشد. ' . implode( ' ', $review_lines );
			$state['canRetry']    = true;
			$state['retryLabel']  = 'بررسی کردم؛ خرید با قیمت فعلی Source';
			$state['confirmText'] = 'قیمت‌های فعلی Source را بررسی کرده‌اید و خرید از کیف پول ' . $brand . ' با همین قیمت‌ها انجام شود؟ اگر قیمت Source دوباره تغییر کرده باشد، خرید مجدداً برای بررسی متوقف می‌شود.';
			return $state;
		}
		if ( 'aborted' === $submit_status ) {
			$state['label']      = 'ارسال قبل از پرداخت متوقف شد';
			$state['tone']       = 'warning';
			$state['message']    = '' !== $last_error ? $last_error : 'تلاش قبلی پیش از پرداخت از کیف پول ' . $brand . ' متوقف شد. اگر علت برطرف شده است، «ارسال مجدد به ' . $brand . '» را بزنید.';
			$state['canRetry']   = true;
			$state['retryLabel'] = 'ارسال مجدد به ' . $brand;
			return $state;
		}

		$state['label']      = 'آماده ارسال';
		$state['message']    = 'همه اقلام این سفارش از ' . $brand . ' است، سفارش متعلق به یک Connection و در وضعیت processing است. ارسال دستی در صورت نیاز مجاز است.';
		$state['canRetry']   = true;
		$state['retryLabel'] = 'ارسال به ' . $brand;
		return $state;
	}

	/** Render a POST-only submission action after the same fail-closed state classification used by the list. */
	private function render_admin_order_action_form( $order_id, $state ) {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 || ! is_array( $state ) || empty( $state['canRetry'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$verified_absent = ! empty( $state['requiresVerifiedAbsent'] );
		$brand           = isset( $state['brand'] ) && '' !== (string) $state['brand'] ? (string) $state['brand'] : self::site_brand();
		$confirm = $verified_absent
			? 'تأیید می‌کنم در ' . $brand . ' بررسی کرده‌ام و این سفارش/پرداخت ایجاد نشده است. ارسال مجدد انجام شود؟'
			: ( ! empty( $state['confirmText'] ) ? (string) $state['confirmText'] : 'ارسال این سفارش به ' . $brand . ' انجام شود؟' );
		$this->render_box_action(
			'mobo_core_retry_mobo_order_submission',
			$order_id,
			(string) $state['retryLabel'],
			'button button-primary',
			$confirm,
			$verified_absent ? array( 'verified_absent' => '1' ) : array()
		);
		if ( ! empty( $state['remoteOrderId'] ) ) {
			$inner  = '<p><label>شماره سفارش ' . esc_html( $brand ) . ' که لغو کردید: <input type="number" data-mobo-name="remote_order_id" data-mobo-required="1" min="1" style="width:9em"></label></p>';
			$inner .= '<p><label><input type="checkbox" data-mobo-name="mobo_confirm" value="1" data-mobo-required="1"> سفارش ' . esc_html( $brand ) . ' #' . esc_html( (string) absint( $state['remoteOrderId'] ) ) . ' را در پنل ' . esc_html( $brand ) . ' لغو کردم (اگر پرداخت شده بود، بازگشت وجه آن را در ' . esc_html( $brand ) . ' پیگیری می‌کنم).</label></p>';
			$this->render_box_action( 'mobo_core_confirm_remote_cancelled', $order_id, 'سفارش را در ' . $brand . ' لغو کردم', 'button', '', array(), $inner );
		}
	}

	/** @var bool The order-box submit script was printed on this page. */
	private static $box_script_printed = false;

	/**
	 * Order-box action WITHOUT a nested <form>. The Mobo box sits inside
	 * WooCommerce's order form (HPOS and legacy post screens); browsers drop a
	 * nested form, so the old box buttons never reached the plugin. The button
	 * builds a temporary form appended to <body> (outside the order form) and
	 * POSTs to admin-post.php with the same action, per-order nonce and referer;
	 * the handlers keep their capability/nonce checks. The button disables itself
	 * after the first click (double-click protection).
	 *
	 * @param string $action admin-post action.
	 * @param int    $order_id Order.
	 * @param string $label Button label.
	 * @param string $class Button classes.
	 * @param string $confirm Confirmation text ('' = none).
	 * @param array  $fields Extra hidden fields.
	 * @param string $inner_html Extra inputs (data-mobo-name instead of name, so the
	 *                           order form never submits them).
	 * @return void
	 */
	private function render_box_action( $action, $order_id, $label, $class, $confirm = '', $fields = array(), $inner_html = '' ) {
		$order_id = absint( $order_id );
		echo '<div class="mobo-box-action" style="margin-top:10px;" data-mobo-action="' . esc_attr( sanitize_key( (string) $action ) ) . '" data-mobo-order="' . esc_attr( (string) $order_id ) . '" data-mobo-nonce="' . esc_attr( wp_create_nonce( sanitize_key( (string) $action ) . '_' . $order_id ) ) . '" data-mobo-confirm="' . esc_attr( (string) $confirm ) . '" data-mobo-fields="' . esc_attr( (string) wp_json_encode( is_array( $fields ) ? $fields : array() ) ) . '">';
		echo $inner_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts by the callers.
		echo '<button type="button" class="' . esc_attr( (string) $class ) . '" data-mobo-submit="1">' . esc_html( (string) $label ) . '</button>';
		echo '</div>';
		$this->print_box_action_script();
	}

	/** Print the order-box submit script once per page. */
	private function print_box_action_script() {
		if ( self::$box_script_printed ) {
			return;
		}
		self::$box_script_printed = true;
		$url = wp_json_encode( admin_url( 'admin-post.php' ) );
		$required = wp_json_encode( 'لطفاً همه موارد لازم را تکمیل و تأیید کنید.' );
		echo '<script>(function(){if(window.moboBoxActions){return;}window.moboBoxActions=true;'
			. 'document.addEventListener("click",function(e){var b=e.target&&e.target.closest?e.target.closest("[data-mobo-submit]"):null;if(!b){return;}e.preventDefault();'
			. 'var box=b.closest(".mobo-box-action");if(!box||b.disabled){return;}'
			. 'var c=box.getAttribute("data-mobo-confirm");if(c&&!window.confirm(c)){return;}'
			. 'var f=document.createElement("form");f.method="post";f.action=' . $url . ';f.style.display="none";'
			. 'var add=function(n,v){var i=document.createElement("input");i.type="hidden";i.name=n;i.value=v;f.appendChild(i);};'
			. 'add("action",box.getAttribute("data-mobo-action"));add("order_id",box.getAttribute("data-mobo-order"));add("_wpnonce",box.getAttribute("data-mobo-nonce"));add("_wp_http_referer",window.location.pathname+window.location.search);'
			. 'var extra={};try{extra=JSON.parse(box.getAttribute("data-mobo-fields")||"{}");}catch(x){extra={};}'
			. 'Object.keys(extra).forEach(function(k){add(k,extra[k]);});'
			. 'var inputs=box.querySelectorAll("[data-mobo-name]");for(var k=0;k<inputs.length;k++){var i=inputs[k];var req="1"===i.getAttribute("data-mobo-required");'
			. 'if("checkbox"===i.type){if(req&&!i.checked){window.alert(' . $required . ');return;}if(i.checked){add(i.getAttribute("data-mobo-name"),i.value);}}'
			. 'else{if(req&&""===String(i.value).trim()){window.alert(' . $required . ');i.focus();return;}add(i.getAttribute("data-mobo-name"),i.value);}}'
			. 'b.disabled=true;b.setAttribute("aria-busy","true");document.body.appendChild(f);f.submit();});})();</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static script, JSON-encoded values.
	}

	/**
	 * Round 6 item 4: Send / Dismiss on the order screen for held_stale and
	 * held_completed_review (the admin notice lists only the newest ones).
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private function render_held_order_actions( $order ) {
		if ( ! $order instanceof WC_Order || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$status = sanitize_key( (string) $order->get_meta( '_mobo_order_submit_status', true ) );
		if ( ! in_array( $status, array( 'held_stale', self::COMPLETED_REVIEW_STATUS, self::ADDRESS_HOLD_STATUS, self::UNPAID_REVIEW_STATUS ), true ) ) {
			return;
		}
		$order_id = absint( $order->get_id() );
		$brand    = $this->order_brand( $order );
		echo '<p><strong>' . esc_html( self::UNPAID_REVIEW_STATUS === $status ? 'این سفارش «پرداخت در محل» است، هنوز پرداخت نشده و منتظر تأیید شما برای خرید از ' . $brand . ' است.' : ( self::COMPLETED_REVIEW_STATUS === $status ? 'این سفارش پیش از خرید از ' . $brand . ' «تکمیل‌شده» شد و منتظر تصمیم شماست.' : 'این سفارش برای خرید خودکار نگه داشته شد و منتظر تصمیم شماست.' ) ) . '</strong></p>';
		foreach ( array(
			array( 'mobo_core_stale_order_send', 'ارسال به ' . $brand, 'button button-primary', 'مطمئن هستید این سفارش قبلاً دستی در ' . $brand . ' ثبت نشده و اکنون باید خرید شود؟' ),
			array( 'mobo_core_stale_order_dismiss', 'رد (ارسال نشود)', 'button', 'این سفارش هرگز خودکار به ' . $brand . ' ارسال نمی‌شود. ادامه می‌دهید؟' ),
		) as $action ) {
			$this->render_box_action( $action[0], $order_id, $action[1], $action[2], $action[3] );
		}
	}

	public function render_order_meta_box( $object ) {
		$order = $this->resolve_admin_order_object( $object );
		if ( ! $order instanceof WC_Order ) {
			echo '<p>سفارش پیدا نشد.</p>';
			return;
		}

		$order_id    = $order->get_id();
		if ( '' !== (string) $order->get_meta( '_mobo_order_bought_unproven', true ) && $this->order_was_already_sent_to_mobo( $order ) ) {
			/* UI audit 3: before the state label, so the label matches the flag. */
			$this->bought_proof( $order ); // Re-run now: a deleted twin clears the flag on this page view.
		}
		$state       = $this->get_order_admin_submission_state( $order );
		$log         = $order->get_meta( '_mobo_order_submission_log', true );
		$log_array   = is_array( $log ) ? $log : array();
		$copy        = wp_json_encode( $log_array, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$last_entry  = ! empty( $log_array ) ? end( $log_array ) : array();
		$last_action = is_array( $last_entry ) && isset( $last_entry['action'] ) ? (string) $last_entry['action'] : '—';
		$last_http   = '—';
		if ( is_array( $last_entry ) && isset( $last_entry['context'] ) && is_array( $last_entry['context'] ) && isset( $last_entry['context']['httpstatus'] ) ) {
			$last_http = (string) $last_entry['context']['httpstatus'];
		}

		echo '<div id="mobo-order-admin-state">';
		$brand = isset( $state['brand'] ) && '' !== (string) $state['brand'] ? (string) $state['brand'] : $this->order_brand( $order );
		echo '<p><strong>' . esc_html( 'وضعیت ' . $brand . ':' ) . '</strong> ' . esc_html( (string) $state['label'] ) . '</p>';
		if ( '' !== (string) $state['message'] ) {
			echo '<p>' . esc_html( (string) $state['message'] ) . '</p>';
		}
		if ( ! empty( $state['requiresVerifiedAbsent'] ) ) {
			echo '<p><strong>اقدام لازم:</strong> ' . esc_html( 'پیش از زدن «تأیید عدم ثبت در ' . $brand . ' و ارسال مجدد»، سفارش/پرداخت را در پنل ' . $brand . ' جستجو کنید.' ) . ' ارسال دوباره بدون این بررسی می‌تواند سفارش تکراری ایجاد کند.</p>';
		}
		$this->render_admin_order_action_form( $order_id, $state );
		$this->render_held_order_actions( $order );
		if ( '' !== (string) $order->get_meta( '_mobo_order_bought_unproven', true ) ) {
			/* Information only: no plugin path re-buys an order carrying purchase meta. */
			echo '<p><strong>' . esc_html( $this->shared_purchase_note( $order, (string) $order->get_meta( '_mobo_order_bought_unproven', true ) ) ) . '</strong></p>';
		}

		echo '<details style="margin-top:12px;">';
		echo '<summary style="cursor:pointer;font-weight:600;">جزئیات فنی</summary>';
		echo '<div style="margin-top:10px;">';
		echo '<p><strong>Mobo Order ID:</strong> ' . esc_html( (string) $order->get_meta( '_mobo_order_id', true ) ) . '</p>';
		$stored_token = (string) $order->get_meta( '_mobo_order_token', true );
		$masked_token = '' === $stored_token ? '—' : ( strlen( $stored_token ) <= 6 ? '••••••' : '••••••' . substr( $stored_token, -6 ) );
		echo '<p><strong>توکن سفارش (ماسک‌شده):</strong> ' . esc_html( $masked_token ) . '</p>';
		echo '<p><strong>کد وضعیت/خطا:</strong> ' . esc_html( (string) $order->get_meta( '_mobo_order_last_error_code', true ) ) . '</p>';
		echo '<p><strong>آخرین پیام:</strong> ' . esc_html( (string) $order->get_meta( '_mobo_order_last_error', true ) ) . '</p>';
		echo '<p><strong>آخرین مرحله لاگ:</strong> ' . esc_html( $last_action ) . ' / HTTP: ' . esc_html( $last_http ) . '</p>';
		if ( ! empty( $log_array ) ) {
			echo '<textarea readonly onclick="this.select();" style="width:100%;min-height:220px;font-family:monospace;font-size:11px;direction:ltr;">' . esc_textarea( $copy ) . '</textarea>';
			echo '<p class="description">این لاگ برای پشتیبانی است. فیلدهای حساس شناخته‌شده ماسک می‌شوند و body غیر JSON به‌صورت خام ذخیره نمی‌شود. پاک‌کردن لاگ، وضعیت ارسال/Retry guard یا شناسه سفارش ' . esc_html( $brand ) . ' را تغییر نمی‌دهد.</p>';
			$this->render_box_action( 'mobo_core_clear_mobo_order_log', $order_id, 'پاک کردن لاگ فنی', 'button', 'فقط لاگ فنی این سفارش پاک شود؟ وضعیت ارسال و guardهای ایمنی حفظ می‌شوند.' );
		} else {
			echo '<p class="description">' . esc_html( 'برای این سفارش هنوز لاگ فنی ' . $brand . ' ثبت نشده است.' ) . '</p>';
		}
		echo '</div></details></div>';
	}

	public function add_legacy_order_column( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out['mobo_core_mobo_order'] = 'منبع';
			}
		}
		if ( ! isset( $out['mobo_core_mobo_order'] ) ) {
			$out['mobo_core_mobo_order'] = 'منبع';
		}
		return $out;
	}

	public function render_legacy_order_column( $column, $post_id ) {
		if ( 'mobo_core_mobo_order' !== $column ) {
			return;
		}
		$order = wc_get_order( $post_id );
		echo esc_html( $order instanceof WC_Order ? $this->get_order_mobo_submission_label( $order ) : '—' );
	}

	public function add_hpos_order_column( $columns ) {
		$columns['mobo_core_mobo_order'] = 'منبع';
		return $columns;
	}

	public function render_hpos_order_column( $column, $order ) {
		if ( 'mobo_core_mobo_order' !== $column ) {
			return;
		}
		$order = $this->resolve_admin_order_object( $order );
		echo esc_html( $order instanceof WC_Order ? $this->get_order_mobo_submission_label( $order ) : '—' );
	}

	private function resolve_admin_order_object( $object ) {
		if ( $object instanceof WC_Order ) {
			return $object;
		}
		if ( is_object( $object ) && isset( $object->ID ) ) {
			return wc_get_order( absint( $object->ID ) );
		}
		if ( is_numeric( $object ) ) {
			return wc_get_order( absint( $object ) );
		}
		// Read-only order-screen lookup; authorization is enforced by the surrounding admin screen.
		if ( isset( $_GET['id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return wc_get_order( absint( wp_unslash( $_GET['id'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( isset( $_GET['post'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return wc_get_order( absint( wp_unslash( $_GET['post'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		return null;
	}

	private function is_order_id_in_option_queue( $order_id ) {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 ) {
			return false;
		}
		/* B2-10: the queue store is per Connection; probe the ORDER's Connection,
		 * not the admin page's (Default) context. */
		static $in_owner_context = false;
		if ( ! $in_owner_context && class_exists( 'Mobo_Core_Connection_Context' ) && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $order_id );
			$owner = $order instanceof WC_Order ? absint( $this->get_order_mobo_item_scope( $order )['connectionId'] ?? 0 ) : 0;
			if ( $owner > 0 && $owner !== absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) ) {
				$in_owner_context = true;
				try {
					return (bool) Mobo_Core_Connection_Context::run( $owner, function () use ( $order_id ) { return $this->is_order_id_in_option_queue( $order_id ); } );
				} finally {
					$in_owner_context = false;
				}
			}
		}
		if ( class_exists( 'Mobo_Core_Work_Queue_Store' ) && Mobo_Core_Work_Queue_Store::is_available() ) {
			/* This probe also gates administrator manual Retry. SQL/cutover failure
			 * means UNKNOWN, never 'not queued' (which could allow another payment). */
			if ( ! $this->primary_order_row_store_ready() ) { return true; }
			$read = Mobo_Core_Work_Queue_Store::read_one_checked( self::ORDER_QUEUE_TYPE, (string) $order_id );
			return 'missing' !== $read['status'];
		}
		$queue = $this->get_option_backed_order_queue();
		return isset( $queue[ (string) $order_id ] );
	}

	private function get_order_mobo_submission_label( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return '—';
		}
		$state = $this->get_order_admin_submission_state( $order );
		return isset( $state['label'] ) ? sanitize_text_field( (string) $state['label'] ) : '—';
	}


}
