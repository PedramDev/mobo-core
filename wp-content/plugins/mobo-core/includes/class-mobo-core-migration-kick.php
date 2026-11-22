<?php
/**
 * Batch G: Backend-authorized migration kick.
 *
 * POST /mobo-core/v1/migration/kick lets the Backend start the database
 * migration right after /upgrade/apply without the site's cron token.
 *
 * Authentication (X-SEC header, optional X-Mobo-Webhook-Id):
 *   1. When the Connection table exists: the X-SEC of the enabled Default
 *      Connection (installation controller), via authenticate_inbound().
 *   2. Otherwise, or while that store cannot authenticate yet: the legacy
 *      10.33.67 credential (wp_options mobo_core_security_code, the only inbound
 *      secret 10.33.67 had; it had no WebHookId), accepted ONLY while the new
 *      version is not stamped and the Default Connection has not been rebound
 *      by signed provisioning.
 *
 * Work: at most one bounded, migration-only runner pass (<= 8 s) under the same
 * worker lease as /cron/run, rate-limited to one per 20 s per site (atomic
 * option slot). The response carries the migration state.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Migration_Kick {

	const ROUTE         = '/migration/kick';
	const RATE_OPTION   = 'mobo_core_migration_kick_slot';
	const MIN_INTERVAL  = 20;
	const BUDGET        = 8;
	const LEGACY_OPTION = 'mobo_core_security_code';

	/**
	 * Pure: whether the legacy 10.33.67 X-SEC may authenticate a kick.
	 *
	 * @param string $db_version     mobo_core_db_version.
	 * @param string $code_version   MOBO_CORE_VERSION.
	 * @param string $binding_source Default Connection binding source ('' when none).
	 * @return bool
	 */
	public static function legacy_xsec_allowed( $db_version, $code_version, $binding_source ) {
		return '' !== trim( (string) $code_version )
			&& trim( (string) $db_version ) !== trim( (string) $code_version )
			&& 'provision' !== (string) $binding_source;
	}

	/**
	 * Pure: seconds until the next kick is allowed (0 = this request owns the slot).
	 *
	 * @param string $stored Stored slot value "<unix>:<token>".
	 * @param string $token  This request's token.
	 * @param int    $now    Now.
	 * @return int
	 */
	public static function retry_after( $stored, $token, $now ) {
		$stored = (string) $stored;
		if ( '' !== $stored && '' !== (string) $token && hash_equals( $stored, (string) $token ) ) {
			return 0;
		}
		$parts = explode( ':', $stored, 2 );
		$last  = absint( $parts[0] );
		return max( 1, min( self::MIN_INTERVAL, $last + self::MIN_INTERVAL - absint( $now ) ) );
	}

	/** @return void */
	public static function register_route() {
		register_rest_route(
			'mobo-core/v1',
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public static function permission( $request ) {
		$provided   = is_object( $request ) && method_exists( $request, 'get_header' ) ? (string) $request->get_header( 'X-SEC' ) : '';
		$webhook_id = is_object( $request ) && method_exists( $request, 'get_header' ) ? (string) $request->get_header( 'X-Mobo-Webhook-Id' ) : '';
		return self::authorize( $provided, $webhook_id );
	}

	/**
	 * Authenticate a kick credential (also used by the REST auth-error filter).
	 *
	 * @param string $provided   X-SEC.
	 * @param string $webhook_id X-Mobo-Webhook-Id ('' allowed).
	 * @return bool|WP_Error
	 */
	public static function authorize( $provided, $webhook_id = '' ) {
		$provided = trim( class_exists( 'Mobo_Core_Settings' ) ? Mobo_Core_Settings::normalize_security_code( $provided ) : (string) $provided );
		if ( '' === $provided ) {
			return new WP_Error( 'mobo_core_security_missing', 'X-SEC is required.', array( 'status' => 401 ) );
		}
		if ( class_exists( 'Mobo_Core_Connection_Context' ) ) {
			Mobo_Core_Connection_Context::clear();
		}

		$binding = '';
		$repo    = class_exists( 'Mobo_Core_Connection_Repository' ) && Mobo_Core_Connection_Repository::table_exists();
		if ( $repo ) {
			$connection = Mobo_Core_Connection_Repository::authenticate_inbound( (string) $webhook_id, $provided );
			$controller = Mobo_Core_Connection_Repository::get_default_fresh();
			if ( is_array( $connection ) && ! is_wp_error( $connection ) ) {
				if ( is_array( $controller ) && absint( $connection['id'] ?? 0 ) === absint( $controller['id'] ?? 0 ) ) {
					return true;
				}
				return new WP_Error( 'mobo_core_installation_scope_forbidden', 'This route is restricted to the installation controller Connection.', array( 'status' => 403 ) );
			}
			if ( is_array( $controller ) && method_exists( 'Mobo_Core_Connection_Repository', 'binding_source' ) ) {
				$binding = (string) Mobo_Core_Connection_Repository::binding_source( absint( $controller['id'] ?? 0 ) );
			}
		}

		$code_version = defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '';
		if ( self::legacy_xsec_allowed( (string) get_option( 'mobo_core_db_version', '' ), $code_version, $binding ) ) {
			$legacy = (string) get_option( self::LEGACY_OPTION, '' );
			$legacy = trim( class_exists( 'Mobo_Core_Settings' ) ? Mobo_Core_Settings::normalize_security_code( $legacy ) : $legacy );
			if ( '' !== $legacy && hash_equals( $legacy, $provided ) ) {
				return true;
			}
		}
		return new WP_Error( 'mobo_core_unauthorized', 'Unauthorized.', array( 'status' => 401 ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( $request ) {
		$now   = time();
		$retry = self::claim_slot( $now );
		if ( $retry > 0 ) {
			return self::response( 429, array( 'success' => false, 'status' => 'rate-limited', 'retryAfter' => $retry, 'migration' => self::state() ), $retry );
		}
		if ( ! class_exists( 'Mobo_Core_Migration' ) ) {
			return self::response( 503, array( 'success' => false, 'status' => 'migration-unavailable', 'migration' => self::state() ), self::MIN_INTERVAL );
		}
		if ( ! Mobo_Core_Migration::needs_budgeted_migration_slice() ) {
			return self::response( 200, array( 'success' => true, 'status' => 'complete', 'migration' => self::state() ) );
		}

		$claim = class_exists( 'Mobo_Core_Self_Runner' ) ? Mobo_Core_Self_Runner::claim_worker_request( '' ) : array( 'success' => true, 'token' => '' );
		if ( empty( $claim['success'] ) ) {
			return self::response( 423, array( 'success' => false, 'status' => 'runner-busy', 'retryAfter' => self::MIN_INTERVAL, 'migration' => self::state() ), self::MIN_INTERVAL );
		}
		$token  = isset( $claim['token'] ) ? (string) $claim['token'] : '';
		$budget = class_exists( 'Mobo_Core_Request_Deadline' )
			? (int) max( 2, min( self::BUDGET, floor( Mobo_Core_Request_Deadline::remaining() - 1.0 ) ) )
			: self::BUDGET;
		try {
			$slice = Mobo_Core_Migration::run_budgeted_slice( 'backend-kick', $budget, 200 );
		} finally {
			if ( '' !== $token && class_exists( 'Mobo_Core_Self_Runner' ) ) {
				Mobo_Core_Self_Runner::release_worker_request( $token );
			}
		}
		$slice = is_array( $slice ) ? $slice : array();
		$body  = array(
			'success'   => ! empty( $slice['success'] ),
			'status'    => 'kicked',
			'pass'      => self::compact_pass( $slice ),
			'migration' => self::state(),
		);
		/* Continue in the background only after real progress (same rule as cron). */
		if ( ! empty( $slice['needsContinuation'] ) && 'progressed' === (string) ( $slice['status'] ?? '' ) && class_exists( 'Mobo_Core_Self_Runner' ) ) {
			$kick = Mobo_Core_Self_Runner::kick( 'backend-kick-continuation', true );
			$body['continuation'] = is_array( $kick ) ? sanitize_key( (string) ( $kick['status'] ?? '' ) ) : '';
		}
		return self::response( 200, $body );
	}

	/**
	 * Atomically claim the per-site kick slot.
	 *
	 * @param int $now Now.
	 * @return int 0 when claimed, else seconds to wait.
	 */
	private static function claim_slot( $now ) {
		global $wpdb;
		$token = absint( $now ) . ':' . ( function_exists( 'wp_generate_password' ) ? wp_generate_password( 12, false, false ) : (string) wp_rand() );
		$sql   = $wpdb->prepare(
			"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')
			 ON DUPLICATE KEY UPDATE option_value = IF( CAST( SUBSTRING_INDEX( option_value, ':', 1 ) AS UNSIGNED ) <= %d OR CAST( SUBSTRING_INDEX( option_value, ':', 1 ) AS UNSIGNED ) > %d, VALUES( option_value ), option_value )",
			self::RATE_OPTION,
			$token,
			absint( $now ) - self::MIN_INTERVAL,
			absint( $now ) + 300
		);
		$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::RATE_OPTION, 'options' );
		}
		$stored = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::RATE_OPTION ) );
		return self::retry_after( $stored, $token, $now );
	}

	/** @param array $slice Runner result. @return array */
	private static function compact_pass( $slice ) {
		$workers = array();
		foreach ( (array) ( $slice['workers'] ?? array() ) as $name => $worker ) {
			if ( is_array( $worker ) ) {
				$workers[ sanitize_key( (string) $name ) ] = sanitize_key( (string) ( $worker['status'] ?? '' ) );
			}
		}
		return array(
			'status'            => sanitize_key( (string) ( $slice['status'] ?? '' ) ),
			'needsContinuation' => ! empty( $slice['needsContinuation'] ),
			'elapsedMs'         => absint( $slice['elapsedMs'] ?? 0 ),
			'iterations'        => absint( $slice['iterations'] ?? 0 ),
			'workers'           => $workers,
		);
	}

	/**
	 * Read-only migration state for the Backend.
	 *
	 * @return array
	 */
	public static function state() {
		$db_version = trim( (string) get_option( 'mobo_core_db_version', '' ) );
		$code       = defined( 'MOBO_CORE_VERSION' ) ? (string) MOBO_CORE_VERSION : '';
		$state      = array(
			'codeVersion'       => $code,
			'dbVersion'         => $db_version,
			'stamped'           => '' !== $code && $code === $db_version,
			'complete'          => false,
			'connectionStorage' => class_exists( 'Mobo_Core_Connection_Repository' ) && Mobo_Core_Connection_Repository::table_exists(),
			'foundationReady'   => false,
			'runtimeReady'      => false,
			'runtimeReason'     => '',
		);
		try {
			if ( class_exists( 'Mobo_Core_Migration' ) ) {
				$state['complete']        = ! Mobo_Core_Migration::needs_budgeted_migration_slice();
				$state['foundationReady'] = Mobo_Core_Migration::runtime_foundation_ready();
				$reason                   = '';
				$state['runtimeReady']    = (bool) Mobo_Core_Migration::normal_runtime_ready( $reason );
				$state['runtimeReason']   = sanitize_key( (string) $reason );
			}
		} catch ( Throwable $e ) {
			$state['error'] = sanitize_text_field( get_class( $e ) );
		}
		return $state;
	}

	/**
	 * @param int   $code        HTTP status.
	 * @param array $body        Body.
	 * @param int   $retry_after Retry-After seconds (0 = none).
	 * @return WP_REST_Response
	 */
	private static function response( $code, $body, $retry_after = 0 ) {
		$response = new WP_REST_Response( $body, $code );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		if ( $retry_after > 0 ) {
			$response->header( 'Retry-After', (string) absint( $retry_after ) );
		}
		return $response;
	}
}
