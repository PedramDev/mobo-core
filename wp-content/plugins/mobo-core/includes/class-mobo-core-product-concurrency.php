<?php
/**
 * Product-level concurrency and duplicate GUID helpers.
 *
 * Protects product writes from running concurrently across repair/manual sync,
 * webhook queue, reprice and recategorize workers. Also provides lightweight
 * duplicate product detection for product_guid collisions.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/*
 * This component operates on Mobo Core's internal queue/map tables. Direct
 * database access is required for atomic batching and cursor updates; table
 * identifiers are generated internally and all external values are prepared.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
class Mobo_Core_Product_Concurrency {

	/** Active Source owner for Source-scoped locks and duplicate checks. */
	private static function connection_id() {
		return class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
	}

	/**
	 * Acquire a product GUID lock.
	 *
	 * Uses MySQL GET_LOCK when available because it is atomic. Falls back to the
	 * Mobo runtime lease helper if the database does not support named locks.
	 *
	 * @param string $product_guid Product GUID.
	 * @param int    $wait_seconds Maximum wait seconds for MySQL lock.
	 * @param int    $ttl_seconds Fallback runtime lease TTL.
	 * @return array|false Lock token array or false.
	 */
	public static function acquire_product_lock( $product_guid, $wait_seconds = 5, $ttl_seconds = 180 ) {
		global $wpdb;

		$product_guid = sanitize_text_field( (string) $product_guid );

		if ( '' === $product_guid ) {
			return false;
		}

		$wait_seconds = max( 0, min( 10, absint( $wait_seconds ) ) );
		$ttl_seconds  = max( 30, absint( $ttl_seconds ) );
		$mysql_name   = self::mysql_lock_name( $product_guid );
		$runtime_name = self::fallback_lock_name( $product_guid );
		$runtime_token = class_exists( 'Mobo_Core_Lock' )
			? Mobo_Core_Lock::acquire( $runtime_name, $ttl_seconds )
			: false;

		/*
		 * Every product write owns an observable runtime lease, even when MySQL
		 * GET_LOCK is available. The upgrade coordinator can therefore wait for
		 * active product writes to finish instead of replacing files underneath
		 * an unobservable named MySQL lock.
		 */
		if ( false === $runtime_token ) {
			return false;
		}

		if ( $wpdb instanceof wpdb ) {
			$previous_suppress = $wpdb->suppress_errors( true );

			/*
			 * The atomic runtime lease above already serializes current Mobo writers.
			 * Waiting again inside GET_LOCK only burns the bounded runner budget when
			 * a stale/long-lived connection still owns the named lock. Fail fast and
			 * let the queue defer instead of blocking this PHP worker for up to 5s.
			 */
			$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $mysql_name ) );
			$wpdb->suppress_errors( $previous_suppress );

			if ( '1' === (string) $result ) {
				self::track_for_fatal( $runtime_name, $runtime_token );
				return array(
					'type'        => 'mysql-runtime',
					'name'        => $mysql_name,
					'runtimeName' => $runtime_name,
					'token'       => $runtime_token,
				);
			}

			/* A supported MySQL lock is busy; do not fall through to runtime-only. */
			if ( '0' === (string) $result ) {
				Mobo_Core_Lock::release( $runtime_name, $runtime_token );
				return false;
			}
		}

		/* Database does not support named locks; the runtime lease remains valid. */
		self::track_for_fatal( $runtime_name, $runtime_token );
		return array(
			'type'  => 'runtime',
			'name'  => $runtime_name,
			'token' => $runtime_token,
		);
	}

	/**
	 * Renew the observable runtime lease for a product lock.
	 *
	 * MySQL GET_LOCK keeps write serialization even for long operations, but the
	 * plugin upgrade barrier observes the runtime lease. Long variant pages must
	 * therefore heartbeat that lease so an upgrade never mistakes live product
	 * mutation for a drained site.
	 *
	 * @param array|false $lock Lock token array.
	 * @param int         $ttl_seconds Lease TTL from now.
	 * @return bool
	 */
	public static function renew_product_lock( $lock, $ttl_seconds = 180 ) {
		if ( ! is_array( $lock ) || empty( $lock['type'] ) || empty( $lock['name'] ) || empty( $lock['token'] ) || ! class_exists( 'Mobo_Core_Lock' ) ) {
			return false;
		}

		$runtime_name = 'mysql-runtime' === $lock['type'] && ! empty( $lock['runtimeName'] )
			? sanitize_key( (string) $lock['runtimeName'] )
			: sanitize_key( (string) $lock['name'] );

		if ( '' === $runtime_name ) {
			return false;
		}

		return Mobo_Core_Lock::renew(
			$runtime_name,
			sanitize_text_field( (string) $lock['token'] ),
			max( 30, absint( $ttl_seconds ) )
		);
	}

	/**
	 * Release a product GUID lock.
	 *
	 * @param array|false $lock Lock token.
	 * @return void
	 */
	/**
	 * Batch H: a fatal error/OOM inside one product's save used to leave its
	 * product lock held for the full TTL (180 s), so every following attempt
	 * saw "being processed elsewhere" and the per-product fatal counter of the
	 * manual sync never advanced. The shutdown guard releases it instead (the
	 * MySQL named lock ends with the connection anyway).
	 *
	 * @param string $name Runtime lock name.
	 * @param string $token Token.
	 * @return void
	 */
	private static function track_for_fatal( $name, $token ) {
		if ( class_exists( 'Mobo_Core_Shutdown_Guard', false ) && '' !== (string) $token ) {
			Mobo_Core_Shutdown_Guard::track_lock( (string) $name, (string) $token );
		}
	}

	public static function release_product_lock( $lock ) {
		global $wpdb;

		if ( ! is_array( $lock ) || empty( $lock['type'] ) || empty( $lock['name'] ) ) {
			return;
		}

		if ( 'mysql-runtime' === $lock['type'] && $wpdb instanceof wpdb ) {
			$previous_suppress = $wpdb->suppress_errors( true );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', sanitize_text_field( (string) $lock['name'] ) ) );
			$wpdb->suppress_errors( $previous_suppress );
		}

		if ( in_array( $lock['type'], array( 'runtime', 'transient', 'mysql-runtime' ), true ) && class_exists( 'Mobo_Core_Lock' ) && ! empty( $lock['token'] ) ) {
			$runtime_name = 'mysql-runtime' === $lock['type'] && ! empty( $lock['runtimeName'] )
				? sanitize_key( (string) $lock['runtimeName'] )
				: sanitize_key( (string) $lock['name'] );
			Mobo_Core_Lock::release( $runtime_name, sanitize_text_field( (string) $lock['token'] ) );
			if ( class_exists( 'Mobo_Core_Shutdown_Guard', false ) ) {
				Mobo_Core_Shutdown_Guard::untrack_lock( $runtime_name );
			}
		}
	}

	/**
	 * Whether another request currently owns the observable product runtime lease.
	 *
	 * This is a non-owning preflight used by webhook workers before pulling a
	 * remote payload. It never replaces acquire_product_lock(); it only avoids
	 * network work that would immediately be deferred afterwards.
	 *
	 * @param string $product_guid Product GUID.
	 * @return bool
	 */
	public static function is_product_lock_busy( $product_guid ) {
		$product_guid = sanitize_text_field( (string) $product_guid );

		if ( '' === $product_guid || ! class_exists( 'Mobo_Core_Lock' ) ) {
			return false;
		}

		return Mobo_Core_Lock::is_locked( self::fallback_lock_name( $product_guid ) );
	}

	/**
	 * Check if manual/repair sync is currently working on this product GUID.
	 *
	 * @param string $product_guid Product GUID.
	 * @return bool
	 */
	public static function is_manual_sync_busy_for_product( $product_guid ) {
		$product_guid = sanitize_text_field( (string) $product_guid );

		if ( '' === $product_guid ) {
			return false;
		}

		$state = ( class_exists( 'Mobo_Core_State_Store' ) && Mobo_Core_State_Store::is_available() )
			? Mobo_Core_State_Store::get( 'sync_state', array() )
			: ( ( ! class_exists( 'Mobo_Core_Large_Runtime_Storage' ) || Mobo_Core_Large_Runtime_Storage::legacy_fallback_allowed() )
				? get_option( 'mobo_core_sync_state', array() )
				: array() );

		if ( ! is_array( $state ) ) {
			return false;
		}

		$status = isset( $state['status'] ) ? sanitize_key( (string) $state['status'] ) : '';

		if ( ! in_array( $status, array( 'running', 'waiting_for_portal' ), true ) ) {
			return false;
		}

		$current_guid = isset( $state['currentProductGuid'] ) ? sanitize_text_field( (string) $state['currentProductGuid'] ) : '';

		if ( $current_guid !== $product_guid ) {
			return false;
		}

		$updated_at = isset( $state['updatedAt'] ) ? absint( $state['updatedAt'] ) : 0;

		/* B27: a state without a heartbeat (updatedAt = 0) is stale, not busy.
		 * Treating it as busy pinned Reprice/Recategorize on this product forever. */
		return self::sync_heartbeat_is_fresh( $updated_at, time() );
	}

	/**
	 * Whether a manual-sync heartbeat proves an active worker.
	 *
	 * @param int $updated_at Heartbeat timestamp (0 = none).
	 * @param int $now        Current time.
	 * @return bool
	 */
	public static function sync_heartbeat_is_fresh( $updated_at, $now ) {
		$updated_at = absint( $updated_at );
		if ( $updated_at <= 0 ) {
			return false;
		}
		$age = absint( $now ) - $updated_at;
		return $age >= -300 && $age < HOUR_IN_SECONDS;
	}

	/**
	 * Build a standard defer result for webhook processing.
	 *
	 * @param string $product_guid Product GUID.
	 * @param string $reason Reason code.
	 * @param int    $seconds Retry delay.
	 * @return array
	 */
	public static function defer_result( $product_guid, $reason, $seconds = 30 ) {
		$product_guid = sanitize_text_field( (string) $product_guid );
		$reason       = sanitize_key( (string) $reason );
		$seconds      = max( 15, min( 300, absint( $seconds ) ) );

		return array(
			'success' => true,
			'message' => 'این محصول همزمان در مسیر دیگری در حال پردازش است؛ رویداد برای تلاش بعدی نگه داشته شد.',
			'data'    => array(
				'deleteFile'          => false,
				'deferSeconds'        => $seconds,
				'productGuid'         => $product_guid,
				'waitingForProduct'   => true,
				'waitingReason'       => $reason,
			),
		);
	}

	/**
	 * Return product IDs that share one product_guid. Every status except trash and
	 * auto-draft counts as existing: a product made `future` by publishedAt (or in a
	 * custom status) must not be invisible, or the next event creates a duplicate.
	 *
	 * @param string $product_guid Product GUID.
	 * @return int[]
	 */
	public static function get_product_ids_by_guid( $product_guid ) {
		global $wpdb;

		$product_guid = sanitize_text_field( (string) $product_guid );

		if ( '' === $product_guid ) {
			return array();
		}

		if ( class_exists( 'Mobo_Core_Storage_Identity_Meta_Retirement' ) && Mobo_Core_Storage_Identity_Meta_Retirement::must_use_custom_reads() ) {
			$table = Mobo_Core_Storage_Schema::table_name( 'products' );
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT p.ID
					FROM {$wpdb->posts} p
					INNER JOIN {$table} c ON c.woo_product_id = p.ID
					WHERE p.post_type = 'product'
					AND p.post_status NOT IN ('trash','auto-draft')
					AND c.connection_id = %d
					AND c.product_guid = %s
					ORDER BY p.ID ASC",
					self::connection_id(),
					$product_guid
				)
			);
		} else {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT p.ID
					FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
					WHERE p.post_type = 'product'
					AND p.post_status NOT IN ('trash','auto-draft')
					AND pm.meta_key = 'product_guid'
					AND pm.meta_value = %s
					ORDER BY p.ID ASC",
					$product_guid
				)
			);
		}

		return is_array( $ids ) ? array_values( array_filter( array_map( 'absint', $ids ) ) ) : array();
	}

	/**
	 * Choose canonical product ID for a GUID without mutating durable map state.
	 *
	 * Canonical resolution is used by read/check paths as well as write paths.
	 * It must therefore remain side-effect free. Callers that intentionally own
	 * the product write contract may persist a mapping separately, with the real
	 * durability evidence available to that write path.
	 *
	 * @param string $product_guid Product GUID.
	 * @param int    $preferred_id Preferred product ID, usually from map table.
	 * @return int
	 */
	public static function get_canonical_product_id( $product_guid, $preferred_id = 0 ) {
		$product_guid = sanitize_text_field( (string) $product_guid );
		$preferred_id = absint( $preferred_id );

		if ( '' === $product_guid ) {
			return 0;
		}

		$ids = self::get_product_ids_by_guid( $product_guid );

		if ( empty( $ids ) ) {
			return 0;
		}

		if ( 1 === count( $ids ) ) {
			return absint( $ids[0] );
		}
		/* Same canonical rule as the identity proof: published > has orders >
		 * variations > map/custom row > lowest ID (the map target gets its row credit). */
		if ( class_exists( 'Mobo_Core_Canonical_Product_Policy' ) ) {
			return absint( Mobo_Core_Canonical_Product_Policy::best( $ids ) );
		}
		if ( $preferred_id > 0 && in_array( $preferred_id, $ids, true ) ) {
			return $preferred_id;
		}

		return absint( $ids[0] );
	}

	/**
	 * Check whether a product is an active duplicate but not canonical.
	 *
	 * @param int $post_id Product ID.
	 * @return bool
	 */
	public static function is_non_canonical_product( $post_id ) {
		$post_id = absint( $post_id );

		if ( $post_id <= 0 ) {
			return false;
		}

		$product_guid = sanitize_text_field( (string) get_post_meta( $post_id, 'product_guid', true ) );

		if ( '' === $product_guid ) {
			return false;
		}

		$canonical = self::get_canonical_product_id( $product_guid, 0 );

		if ( $canonical > 0 && $canonical !== $post_id && class_exists( 'Mobo_Core_Translation_Groups' )
			&& Mobo_Core_Translation_Groups::are_translations( $post_id, $canonical ) ) {
			return false; /* #56: a WPML/Polylang translation is repriced/recategorized like its original */
		}

		return $canonical > 0 && $canonical !== $post_id;
	}

	/**
	 * Count unresolved product_guid groups with more than one local product.
	 *
	 * Products that an administrator already quarantined as duplicate are kept in
	 * WordPress for reversibility, but they are no longer an active dashboard
	 * incident. Excluding the explicit quarantine marker keeps the warning tied to
	 * current work instead of historical/resolved duplicates.
	 *
	 * @return int
	 */
	public static function count_duplicate_product_groups() {
		global $wpdb;

		if ( class_exists( 'Mobo_Core_Storage_Identity_Meta_Retirement' ) && Mobo_Core_Storage_Identity_Meta_Retirement::must_use_custom_reads() ) {
			$table = Mobo_Core_Storage_Schema::table_name( 'products' );
			/* M8: after the identity migration a duplicate copy has no Custom row; it is
			 * visible only as a quarantined object owned by another product. */
			$quarantined_groups = class_exists( 'Mobo_Core_Quarantine_Sale_Guard' ) ? Mobo_Core_Quarantine_Sale_Guard::count_duplicate_groups() : 0;
			return $quarantined_groups + absint(
				$wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM (
							SELECT c.product_guid
							FROM {$wpdb->posts} p
							INNER JOIN {$table} c ON c.woo_product_id = p.ID
							LEFT JOIN {$wpdb->postmeta} q ON q.post_id = p.ID AND q.meta_key = '_mobo_duplicate_quarantined' AND q.meta_value = '1' AND p.post_status = 'draft'
							WHERE c.connection_id = %d
							AND p.post_type = 'product'
							AND p.post_status NOT IN ('trash','auto-draft')
							AND c.product_guid <> ''
							AND q.post_id IS NULL
							GROUP BY c.product_guid
							HAVING COUNT(DISTINCT p.ID) > 1
						) x",
						self::connection_id()
					)
				)
			);
		}

		return absint(
			$wpdb->get_var(
				"SELECT COUNT(*) FROM (
					SELECT pm.meta_value
					FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
					LEFT JOIN {$wpdb->postmeta} q ON q.post_id = p.ID AND q.meta_key = '_mobo_duplicate_quarantined' AND q.meta_value = '1' AND p.post_status = 'draft'
					WHERE p.post_type = 'product'
					AND p.post_status NOT IN ('trash','auto-draft')
					AND pm.meta_key = 'product_guid'
					AND pm.meta_value <> ''
					AND q.post_id IS NULL
					GROUP BY pm.meta_value
					HAVING COUNT(DISTINCT p.ID) > 1
				) x"
			)
		);
	}

	/**
	 * Return unresolved duplicate groups for admin diagnostics/remediation.
	 *
	 * Explicitly quarantined products are excluded. They still exist in WordPress
	 * and remain reversible, but should not keep an already-resolved dashboard
	 * warning alive.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public static function get_duplicate_product_groups( $limit = 10 ) {
		global $wpdb;

		$limit = max( 1, min( 50, absint( $limit ) ) );

		if ( class_exists( 'Mobo_Core_Storage_Identity_Meta_Retirement' ) && Mobo_Core_Storage_Identity_Meta_Retirement::must_use_custom_reads() ) {
			$table = Mobo_Core_Storage_Schema::table_name( 'products' );
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.product_guid AS product_guid, COUNT(DISTINCT p.ID) AS product_count, GROUP_CONCAT(DISTINCT p.ID ORDER BY p.ID ASC) AS ids
					FROM {$wpdb->posts} p
					INNER JOIN {$table} c ON c.woo_product_id = p.ID
					LEFT JOIN {$wpdb->postmeta} q ON q.post_id = p.ID AND q.meta_key = '_mobo_duplicate_quarantined' AND q.meta_value = '1' AND p.post_status = 'draft'
					WHERE c.connection_id = %d
					AND p.post_type = 'product'
					AND p.post_status NOT IN ('trash','auto-draft')
					AND c.product_guid <> ''
					AND q.post_id IS NULL
					GROUP BY c.product_guid
					HAVING COUNT(DISTINCT p.ID) > 1
					ORDER BY MAX(p.ID) DESC
					LIMIT %d",
					self::connection_id(),
					$limit
				),
				ARRAY_A
			);
			/* M8: post-migration quarantined copies, grouped by their canonical owner. */
			if ( class_exists( 'Mobo_Core_Quarantine_Sale_Guard' ) ) {
				$rows = is_array( $rows ) ? $rows : array();
				$room = $limit - count( $rows );
				if ( $room > 0 ) {
					$rows = array_merge( $rows, Mobo_Core_Quarantine_Sale_Guard::duplicate_groups( $room ) );
				}
			}
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT pm.meta_value AS product_guid, COUNT(DISTINCT p.ID) AS product_count, GROUP_CONCAT(DISTINCT p.ID ORDER BY p.ID ASC) AS ids
					FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
					LEFT JOIN {$wpdb->postmeta} q ON q.post_id = p.ID AND q.meta_key = '_mobo_duplicate_quarantined' AND q.meta_value = '1' AND p.post_status = 'draft'
					WHERE p.post_type = 'product'
					AND p.post_status NOT IN ('trash','auto-draft')
					AND pm.meta_key = 'product_guid'
					AND pm.meta_value <> ''
					AND q.post_id IS NULL
					GROUP BY pm.meta_value
					HAVING COUNT(DISTINCT p.ID) > 1
					ORDER BY MAX(p.ID) DESC
					LIMIT %d",
					$limit
				),
				ARRAY_A
			);
		}

		return is_array( $rows ) ? $rows : array();
	}


	/**
	 * Move non-canonical duplicate products to draft so they stop showing in shop.
	 *
	 * This is intentionally reversible. It does not delete products, variations,
	 * images or metadata.
	 *
	 * @param int $limit_groups Max duplicate GUID groups to process.
	 * @return array
	 */
	public static function quarantine_duplicate_products( $limit_groups = 50 ) {
		$groups = self::get_duplicate_product_groups( $limit_groups );
		$result = array(
			'groups'      => 0,
			'quarantined' => 0,
			'skipped'     => 0,
			'items'       => array(),
		);

		if ( empty( $groups ) ) {
			return $result;
		}

		$map = class_exists( 'Mobo_Core_Product_Map' ) ? new Mobo_Core_Product_Map() : null;

		foreach ( $groups as $group ) {
			$product_guid = isset( $group['product_guid'] ) ? sanitize_text_field( (string) $group['product_guid'] ) : '';

			if ( '' === $product_guid && absint( $group['canonical_id'] ?? 0 ) <= 0 ) {
				continue;
			}

			$ids = array_values( array_filter( array_map( 'absint', explode( ',', (string) ( $group['ids'] ?? '' ) ) ) ) );
			/* M8: a quarantine group names the proven canonical owner explicitly. */
			$explicit_id  = absint( $group['canonical_id'] ?? 0 );
			$preferred_id = $explicit_id > 0 && in_array( $explicit_id, $ids, true )
				? $explicit_id
				: ( $map instanceof Mobo_Core_Product_Map ? absint( $map->get_product_id( $product_guid ) ) : 0 );
			$canonical_id = $preferred_id > 0 && in_array( $preferred_id, $ids, true )
				? $preferred_id
				: ( ! empty( $ids ) ? absint( $ids[0] ) : 0 );

			if ( $canonical_id <= 0 || count( $ids ) < 2 ) {
				$result['skipped']++;
				continue;
			}

			$result['groups']++;

			foreach ( $ids as $product_id ) {
				$product_id = absint( $product_id );

				if ( $product_id <= 0 || $product_id === $canonical_id ) {
					continue;
				}

				$post = get_post( $product_id );

				if ( ! ( $post instanceof WP_Post ) || 'product' !== $post->post_type ) {
					$result['skipped']++;
					continue;
				}

				$updated = wp_update_post(
					array(
						'ID'          => $product_id,
						'post_status' => 'draft',
					),
					true
				);

				if ( is_wp_error( $updated ) || absint( $updated ) !== $product_id || 'draft' !== (string) get_post_status( $product_id ) ) {
					$result['skipped']++;
					continue;
				}

				update_post_meta( $product_id, '_mobo_duplicate_quarantined', '1' );
				update_post_meta( $product_id, '_mobo_duplicate_canonical_product_id', $canonical_id );
				update_post_meta( $product_id, '_mobo_duplicate_quarantined_at', gmdate( 'c' ) );

				$result['quarantined']++;
				$result['items'][] = array(
					'productGuid' => $product_guid,
					'keptId'      => $canonical_id,
					'draftId'     => $product_id,
				);
			}
		}

		return $result;
	}

	/**
	 * Build MySQL lock name within MySQL's 64-byte lock name practical limit.
	 *
	 * @param string $product_guid Product GUID.
	 * @return string
	 */
	private static function mysql_lock_name( $product_guid ) {
		global $wpdb;

		$prefix = isset( $wpdb->prefix ) ? sanitize_key( (string) $wpdb->prefix ) : 'wp_';

		return substr( 'mobo:' . $prefix . ':c' . self::connection_id() . ':product:' . md5( strtolower( trim( sanitize_text_field( (string) $product_guid ) ) ) ), 0, 64 );
	}

	/**
	 * Fallback runtime lock name.
	 *
	 * @param string $product_guid Product GUID.
	 * @return string
	 */
	private static function fallback_lock_name( $product_guid ) {
		return 'product_c' . self::connection_id() . '_' . md5( strtolower( trim( sanitize_text_field( (string) $product_guid ) ) ) );
	}
}
