<?php
/**
 * 10.34.79 repair: leftover variations of Simple products that own (or claim)
 * the Simple product's own identity.
 *
 * Found on a customer copy: a Simple product kept a dozen live variation posts
 * from an old Variable -> Simple conversion done by an older plugin. They carried
 * the Simple product's variant GUID. 10.34.78 bound one of them as a
 * wp_mobo_variants row owning that GUID and quarantined the others as copies of
 * it; the post-fence re-probe then handed the GUID to the next leftover on every
 * cycle (endless quarantine churn), and the bound leftover stayed on sale at its
 * frozen price.
 *
 * The shared rule (Mobo_Core_Simple_Identity_Rule) now prevents the wrong
 * binding. This one-time, idempotent, resumable step cleans sites that already
 * have it (10.34.78) and finishes fresh 10.33.x upgrades (where the identity
 * proof marked those children against their Simple parent):
 *
 *  - candidates: every child variation (any status) of a product whose Custom
 *    row carries a simple identity, in every enabled Connection, scanned by child
 *    id with a durable cursor per Connection; each child is repaired under the
 *    shared per-product lock after the parent type is read again (still Simple);
 *  - a child is repaired only when its variants row, its Product Map variation
 *    row or its retained legacy identity rows name the Simple parent's own GUID
 *    or (portal product, portal variant) pair, and the parent is Simple now;
 *  - repair = exactly the state the normal Variable -> Simple conversion
 *    produces (Mobo_Core_Variation_Lifecycle_Policy::quarantine with reason
 *    authoritative-variable-to-simple: Trash, forensic identity snapshot, Product
 *    Map row removed, variant binding removed). Nothing is hard-deleted, so a
 *    later Source conversion back to Variable works as today. The retained legacy
 *    identity rows (now inside the snapshot) are removed and the migration
 *    quarantine mark is released. A re-probe is requested at the end;
 *  - the parent is never written: its simple identity, price and stock stay;
 *  - a child that cannot be repaired is held (it stays unsellable through the
 *    shared rule) and reported; the pass never blocks.
 *
 * Runs only from the locked budgeted migration slice after the database version
 * is stamped (every terminal fence active), one Connection at a time.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class Mobo_Core_Simple_Identity_Repair {

	const PENDING_OPTION = 'mobo_core_103479_simple_identity_repair_pending';
	const STATE_OPTION   = 'mobo_core_103479_simple_identity_repair_state';
	const RESULT_OPTION  = 'mobo_core_103479_simple_identity_repair_result';
	const REASON         = 'authoritative-variable-to-simple';
	const BATCH          = 25;
	const HELD_SAMPLE    = 50;
	const MAX_ERRORS     = 5;
	const MAX_PASSES     = 3;
	const MAX_BUSY       = 30;

	/** @return bool */
	public static function due() {
		return '1' === (string) get_option( self::PENDING_OPTION, '0' );
	}

	/**
	 * Arm the repair for upgrades from a build older than 10.34.79.
	 *
	 * @param string $previous_version Stored database version before this upgrade.
	 * @return void
	 */
	public static function schedule( $previous_version ) {
		$previous_version = trim( (string) $previous_version );
		if ( '' === $previous_version || version_compare( $previous_version, '10.34.79', '>=' ) ) {
			return;
		}
		if ( self::due() ) {
			return;
		}
		update_option( self::PENDING_OPTION, '1', false );
		update_option( self::STATE_OPTION, array( 'cursors' => array(), 'done' => array(), 'scheduledAt' => time(), 'from' => sanitize_text_field( $previous_version ) ), false );
	}

	/**
	 * One bounded pass over the next unfinished Connection. The caller holds the
	 * migration lock.
	 *
	 * @param int $limit Max children examined.
	 * @return array{status:string,examined:int,repaired:int,held:int}
	 */
	public static function run_batch( $limit = self::BATCH ) {
		global $wpdb;
		$out = array( 'status' => 'waiting', 'examined' => 0, 'repaired' => 0, 'held' => 0 );
		if ( ! self::due() ) {
			$out['status'] = 'not-pending';
			return $out;
		}
		/* Post-stamp only: the stamp proves every terminal retirement completed, so no
		 * proof or cleanup is running while marks are released and rows removed. */
		if ( ! defined( 'MOBO_CORE_VERSION' ) || MOBO_CORE_VERSION !== trim( (string) get_option( 'mobo_core_db_version', '' ) ) ) {
			return $out;
		}
		if ( ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready()
			|| ! class_exists( 'Mobo_Core_Storage_Identity_Meta_Retirement' ) || ! Mobo_Core_Storage_Identity_Meta_Retirement::is_fenced()
			|| ! class_exists( 'Mobo_Core_Simple_Identity_Rule' ) || ! class_exists( 'Mobo_Core_Variation_Lifecycle_Policy' ) ) {
			return $out;
		}
		$connections = self::connection_ids();
		if ( empty( $connections ) ) {
			return $out;
		}
		$state  = self::state();
		$done   = isset( $state['done'] ) && is_array( $state['done'] ) ? array_map( 'absint', $state['done'] ) : array();
		$limit  = max( 1, min( 200, absint( $limit ) ) );
		$target = 0;
		foreach ( $connections as $cid ) {
			if ( ! in_array( $cid, $done, true ) ) {
				$target = $cid;
				break;
			}
		}
		if ( $target <= 0 ) {
			/* Every enabled Connection scanned. A held child gets up to MAX_PASSES full
			 * passes (a transient failure heals itself); then it stays held (unsellable)
			 * and reported, never a loop. */
			$pass = max( 1, absint( $state['pass'] ?? 1 ) );
			if ( absint( $state['held'] ?? 0 ) > 0 && $pass < self::MAX_PASSES ) {
				$state['pass']        = $pass + 1;
				$state['cursors']     = array();
				$state['done']        = array();
				$state['held']        = 0;
				$state['heldSamples'] = array();
				update_option( self::STATE_OPTION, $state, false );
				$out['status'] = 'retry-pass';
				return $out;
			}
			self::complete( $state );
			$out['status'] = 'complete';
			return $out;
		}
		$runner = static function () use ( $target, $limit, &$state ) {
			return self::scan_connection( $target, $limit, $state );
		};
		$current = class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
		$result  = ( $current === $target || ! class_exists( 'Mobo_Core_Connection_Context' ) || ! method_exists( 'Mobo_Core_Connection_Context', 'run' ) )
			? $runner()
			: Mobo_Core_Connection_Context::run( $target, $runner );
		$state['lastRunAt'] = time();
		update_option( self::STATE_OPTION, $state, false );
		return is_array( $result ) ? $result : $out;
	}

	/** @return int[] Enabled Connections (Default first); the effective one when unknown. */
	private static function connection_ids() {
		$ids = array();
		if ( class_exists( 'Mobo_Core_Connection_Repository' ) && method_exists( 'Mobo_Core_Connection_Repository', 'list_enabled' ) ) {
			foreach ( (array) Mobo_Core_Connection_Repository::list_enabled() as $row ) {
				$id = is_array( $row ) ? absint( $row['id'] ?? 0 ) : 0;
				if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}
		}
		if ( empty( $ids ) && class_exists( 'Mobo_Core_Connection_Context' ) ) {
			$id = absint( Mobo_Core_Connection_Context::get_effective_connection_id() );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * One bounded page of one Connection (runs inside that Connection's context).
	 *
	 * @param int   $connection_id Connection.
	 * @param int   $limit         Max children examined.
	 * @param array $state         Repair state (updated in place).
	 * @return array
	 */
	private static function scan_connection( $connection_id, $limit, array &$state ) {
		global $wpdb;
		$out     = array( 'status' => 'progressed', 'connection' => $connection_id, 'examined' => 0, 'repaired' => 0, 'held' => 0 );
		$cursors = isset( $state['cursors'] ) && is_array( $state['cursors'] ) ? $state['cursors'] : array();
		$cursor  = absint( $cursors[ $connection_id ] ?? 0 );

		$products = Mobo_Core_Storage_Schema::table_name( 'products' );
		$wpdb->last_error = '';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT c.ID AS child_id, c.post_parent AS parent_id FROM {$products} p
			 INNER JOIN {$wpdb->posts} c ON c.post_parent=p.woo_product_id AND c.post_type='product_variation'
			 WHERE p.connection_id=%d AND p.woo_product_id IS NOT NULL AND p.woo_product_id>0
			   AND ( ( p.simple_variant_guid IS NOT NULL AND p.simple_variant_guid<>'' ) OR ( p.simple_portal_variant_id IS NOT NULL AND p.simple_portal_variant_id>0 ) )
			   AND c.ID>%d
			 ORDER BY c.ID ASC LIMIT %d",
			$connection_id,
			$cursor,
			$limit
		), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			$out['status'] = 'read-error';
			return $out;
		}
		if ( empty( $rows ) ) {
			$state['done']   = isset( $state['done'] ) && is_array( $state['done'] ) ? $state['done'] : array();
			$state['done'][] = $connection_id;
			$out['status']   = 'connection-done';
			return $out;
		}
		foreach ( $rows as $row ) {
			if ( class_exists( 'Mobo_Core_Request_Deadline' ) && method_exists( 'Mobo_Core_Request_Deadline', 'remaining' ) && Mobo_Core_Request_Deadline::remaining() < 3.0 ) {
				break;
			}
			$child  = absint( $row['child_id'] ?? 0 );
			$parent = absint( $row['parent_id'] ?? 0 );
			$out['examined']++;
			$outcome = self::repair_child( $child, $parent, $connection_id );
			if ( 'busy' === $outcome ) {
				/* A product writer holds the lock: defer this child to the next batch
				 * (cursor not advanced). Only a lock that stays busy for MAX_BUSY
				 * batches turns into a held (unsellable, reported) child. */
				$busy = absint( $state['busyChild'] ?? 0 ) === $child ? absint( $state['busyCount'] ?? 0 ) + 1 : 1;
				$state['busyChild'] = $child;
				$state['busyCount'] = $busy;
				if ( $busy < self::MAX_BUSY ) {
					$out['status'] = 'deferred-busy';
					break;
				}
				$outcome = self::held( $child, $parent, 'product_lock_busy', '' );
			}
			if ( 'error' === $outcome ) {
				/* A read error: stop here and retry this child on the next pass; after
				 * MAX_ERRORS passes it is held and reported instead (never a loop). */
				$errors = absint( $state['errorChild'] ?? 0 ) === $child ? absint( $state['errorCount'] ?? 0 ) + 1 : 1;
				$state['errorChild'] = $child;
				$state['errorCount'] = $errors;
				if ( $errors < self::MAX_ERRORS ) {
					$out['status'] = 'read-error';
					break;
				}
				$outcome = self::held( $child, $parent, 'read_error', '' );
			}
			unset( $state['errorChild'], $state['errorCount'], $state['busyChild'], $state['busyCount'] );
			$cursor = max( $cursor, $child );
			$state['examined'] = absint( $state['examined'] ?? 0 ) + 1;
			if ( is_array( $outcome ) ) {
				$state['held'] = absint( $state['held'] ?? 0 ) + 1;
				$samples = isset( $state['heldSamples'] ) && is_array( $state['heldSamples'] ) ? $state['heldSamples'] : array();
				if ( count( $samples ) < self::HELD_SAMPLE ) {
					$samples[] = $outcome + array( 'connection' => $connection_id );
				}
				$state['heldSamples'] = $samples;
				$out['held']++;
			} elseif ( 'repaired' === $outcome ) {
				$state['repaired'] = absint( $state['repaired'] ?? 0 ) + 1;
				$out['repaired']++;
			} elseif ( 'other' === $outcome ) {
				$state['otherLeftovers'] = absint( $state['otherLeftovers'] ?? 0 ) + 1;
			}
		}
		$cursors[ $connection_id ] = $cursor;
		$state['cursors'] = $cursors;
		return $out;
	}

	/**
	 * Examine and, when it claims the Simple parent's identity, repair one child.
	 *
	 * @param int $child         Child variation id.
	 * @param int $parent        Parent product id.
	 * @param int $connection_id Current Connection (the parent's owner).
	 * @return string|array 'repaired'|'done'|'other'|'skip'|'busy'|'error', or a held record.
	 */
	public static function repair_child( $child, $parent, $connection_id ) {
		$child  = absint( $child );
		$parent = absint( $parent );
		if ( $child <= 0 || $parent <= 0 || 'product_variation' !== get_post_type( $child ) || absint( wp_get_post_parent_id( $child ) ) !== $parent ) {
			return 'skip';
		}
		/* Cheap pre-check without the product lock: most children are not ours. */
		$pre = self::examine( $child, $parent, $connection_id );
		if ( ! is_array( $pre ) ) {
			return $pre;
		}
		/* Serialize with the normal product writers (e.g. a Simple -> Variable sync of
		 * the same product) through the shared per-product lock, as Repair Integrity
		 * does. A busy lock is not a failure: the child waits for the next batch. */
		$prow = ( new Mobo_Core_Product_State_Repository() )->get_by_woo_product_id( $parent );
		$product_guid = is_array( $prow ) ? sanitize_text_field( (string) ( $prow['product_guid'] ?? '' ) ) : '';
		if ( '' === $product_guid || ! class_exists( 'Mobo_Core_Product_Concurrency' ) ) {
			return self::held( $child, $parent, 'product_lock_unavailable', '' );
		}
		$lock = Mobo_Core_Product_Concurrency::acquire_product_lock( $product_guid, 0, 120 );
		if ( false === $lock || is_wp_error( $lock ) ) {
			return 'busy';
		}
		try {
			/* Everything is read again under the lock: the parent's raw type (never
			 * cached) and the child's evidence. A parent that is no longer Simple is
			 * left completely untouched. */
			$now = self::examine( $child, $parent, $connection_id );
			return is_array( $now ) ? self::apply_repair( $child, $parent, $connection_id, $now ) : $now;
		} finally {
			Mobo_Core_Product_Concurrency::release_product_lock( $lock );
		}
	}

	/**
	 * Read-only examination of one child.
	 *
	 * @return string|array 'done'|'other'|'skip'|'error', or the facts for apply_repair().
	 */
	private static function examine( $child, $parent, $connection_id ) {
		$evidence = self::evidence( $child, $parent, $connection_id );
		if ( null === $evidence ) {
			return 'error';
		}
		$quarantined = 'trash' === sanitize_key( (string) get_post_status( $child ) ) && '' !== trim( (string) get_post_meta( $child, '_mobo_variation_quarantine_reason', true ) );
		$marked      = class_exists( 'Mobo_Core_Migration_Quarantine' ) && Mobo_Core_Migration_Quarantine::is_marked( $child );
		/* A pass killed after step 1 resumes the remaining steps of its own repair. */
		$resumed     = $quarantined && false !== strpos( (string) get_post_meta( $child, '_mobo_variation_quarantine_context', true ), 'simple-identity-10.34.79' );
		if ( empty( $evidence['claims'] ) && ! ( $resumed && ( $marked || ! empty( $evidence['legacy'] ) ) ) ) {
			/* Not the Simple's identity: a different leftover (left to the normal
			 * conversion of the next authoritative sync), or already repaired. */
			return $quarantined ? 'done' : 'other';
		}
		$is_simple = Mobo_Core_Simple_Identity_Rule::is_simple_product( $parent );
		if ( null === $is_simple ) {
			return 'error';
		}
		if ( ! $is_simple ) {
			/* The Source made it Variable again: normal variation binding applies. */
			return 'skip';
		}
		return array( 'evidence' => $evidence, 'quarantined' => $quarantined, 'marked' => $marked );
	}

	/**
	 * Steps 1-4 for one examined child (the caller holds the product lock).
	 *
	 * @return string|array 'repaired' or a held record.
	 */
	private static function apply_repair( $child, $parent, $connection_id, $facts ) {
		global $wpdb;
		$evidence    = $facts['evidence'];
		$quarantined = ! empty( $facts['quarantined'] );
		$marked      = ! empty( $facts['marked'] );
		$product_map = class_exists( 'Mobo_Core_Product_Map' ) ? new Mobo_Core_Product_Map() : null;

		/* 1. The variable->simple quarantine state (off sale first: Trash). */
		if ( ! $quarantined ) {
			$identity = self::capture_identity( $child, $evidence );
			$result   = Mobo_Core_Variation_Lifecycle_Policy::quarantine(
				$child,
				self::REASON,
				array( 'parentId' => $parent, 'repair' => 'simple-identity-10.34.79', 'claims' => $evidence['claims'] ),
				$product_map,
				$identity
			);
			if ( is_wp_error( $result ) ) {
				return self::held( $child, $parent, 'quarantine_failed', $result->get_error_code() );
			}
		} elseif ( $product_map instanceof Mobo_Core_Product_Map && ! empty( $evidence['map'] ) && ! $product_map->delete_variation_by_post_id_verified( $child ) ) {
			return self::held( $child, $parent, 'map_cleanup_failed', '' );
		}

		/* 2. Only the wrong ownership binding: the variants row of this child. */
		$variants = Mobo_Core_Storage_Schema::table_name( 'variants' );
		$wpdb->last_error = '';
		$vrow = $wpdb->get_row( $wpdb->prepare( "SELECT id, variant_guid FROM {$variants} WHERE connection_id=%d AND woo_variation_id=%d LIMIT 1", $connection_id, $child ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			return self::held( $child, $parent, 'binding_read_failed', '' );
		}
		if ( is_array( $vrow ) && ! ( new Mobo_Core_Variant_State_Repository() )->delete_exact( absint( $vrow['id'] ?? 0 ), (string) ( $vrow['variant_guid'] ?? '' ), $child ) ) {
			return self::held( $child, $parent, 'binding_delete_failed', '' );
		}
		if ( class_exists( 'Mobo_Core_Storage_Row_Cache' ) && method_exists( 'Mobo_Core_Storage_Row_Cache', 'flush_all' ) ) {
			Mobo_Core_Storage_Row_Cache::flush_all();
		}

		/* 3. The retained legacy identity rows live on in the quarantine snapshot. */
		if ( ! empty( $evidence['legacy'] ) && ! Mobo_Core_Storage_Identity_Meta_Retirement::delete_quarantined_child_identity_rows( $child ) ) {
			return self::held( $child, $parent, 'legacy_cleanup_failed', '' );
		}

		/* 4. Release the migration-quarantine mark (no sale-guard restore: Trash stays). */
		if ( $marked ) {
			if ( class_exists( 'Mobo_Core_Quarantine_Sale_Guard' ) ) {
				update_post_meta( $child, Mobo_Core_Quarantine_Sale_Guard::META_RELEASED, 'simple_identity_repair@' . time() );
			}
			if ( ! Mobo_Core_Migration_Quarantine::unmark( $child ) ) {
				return self::held( $child, $parent, 'unmark_failed', '' );
			}
		}
		if ( class_exists( 'Mobo_Core_Logger' ) ) {
			Mobo_Core_Logger::warning( 'Leftover variation of a Simple product held the Simple product\'s own identity: moved to the variable->simple quarantine (Trash, identity snapshot kept), binding removed. The Simple product was not changed.', array( 'variationId' => $child, 'parentId' => $parent, 'claims' => $evidence['claims'] ) );
		}
		return 'repaired';
	}

	/**
	 * Which of the child's identity sources claim the parent's simple identity.
	 *
	 * @return array{claims:string[],map:bool,legacy:bool,vguid:string,legacyRows:array}|null
	 */
	private static function evidence( $child, $parent, $connection_id ) {
		global $wpdb;
		$simple = Mobo_Core_Simple_Identity_Rule::parent_simple_identity( $parent, false );
		if ( null === $simple ) {
			return null;
		}
		$claims = array();
		$vguid  = '';
		$variants = Mobo_Core_Storage_Schema::table_name( 'variants' );
		$wpdb->last_error = '';
		$vrow = $wpdb->get_row( $wpdb->prepare( "SELECT variant_guid, portal_variant_id FROM {$variants} WHERE connection_id=%d AND woo_variation_id=%d LIMIT 1", $connection_id, $child ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		if ( is_array( $vrow ) && Mobo_Core_Simple_Identity_Rule::identity_claims( $simple, (string) ( $vrow['variant_guid'] ?? '' ), absint( $vrow['portal_variant_id'] ?? 0 ), 0 ) ) {
			$claims[] = 'variants_row';
			$vguid = (string) ( $vrow['variant_guid'] ?? '' );
		}
		$map = false;
		if ( class_exists( 'Mobo_Core_Product_Map' ) && Mobo_Core_Product_Map::table_exists() ) {
			$table = Mobo_Core_Product_Map::table_name();
			$wpdb->last_error = '';
			$guids = $wpdb->get_col( $wpdb->prepare( "SELECT remote_guid FROM {$table} WHERE connection_id=%d AND wp_post_id=%d AND object_type='variation'", $connection_id, $child ) );
			if ( '' !== (string) $wpdb->last_error || ! is_array( $guids ) ) {
				return null;
			}
			foreach ( $guids as $guid ) {
				if ( Mobo_Core_Simple_Identity_Rule::identity_claims( $simple, (string) $guid, 0, 0 ) ) {
					$map = true;
					$vguid = '' !== $vguid ? $vguid : (string) $guid;
				}
			}
			if ( $map ) {
				$claims[] = 'product_map_row';
			}
		}
		$rows = Mobo_Core_Simple_Identity_Rule::raw_identity_rows( $child );
		if ( null === $rows ) {
			return null;
		}
		$legacy_guid = '';
		$legacy_pvid = 0;
		$legacy_ppid = 0;
		foreach ( $rows as $row ) {
			$key = (string) ( $row['meta_key'] ?? '' );
			$value = trim( (string) ( $row['meta_value'] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}
			if ( in_array( $key, Mobo_Core_Simple_Identity_Rule::variant_guid_keys(), true ) && Mobo_Core_Simple_Identity_Rule::identity_claims( $simple, $value, 0, 0 ) ) {
				$legacy_guid = $value;
			} elseif ( in_array( $key, Mobo_Core_Simple_Identity_Rule::portal_variant_id_keys(), true ) && preg_match( '/^[0-9]+$/', $value ) && $legacy_pvid <= 0 ) {
				$legacy_pvid = absint( $value );
			} elseif ( in_array( $key, Mobo_Core_Simple_Identity_Rule::portal_product_id_keys(), true ) && preg_match( '/^[0-9]+$/', $value ) && $legacy_ppid <= 0 ) {
				$legacy_ppid = absint( $value );
			}
		}
		$legacy = '' !== $legacy_guid || ( $legacy_pvid > 0 && Mobo_Core_Simple_Identity_Rule::identity_claims( $simple, '', $legacy_pvid, $legacy_ppid ) );
		if ( $legacy ) {
			$claims[] = 'legacy_identity';
			$vguid = '' !== $vguid ? $vguid : $legacy_guid;
		}
		return array( 'claims' => $claims, 'map' => $map, 'legacy' => ! empty( $rows ), 'vguid' => $vguid, 'legacyRows' => $rows );
	}

	/**
	 * Identity snapshot for the quarantine marker: the terminal (Custom) values
	 * plus the retained legacy rows the terminal read filter hides.
	 *
	 * @return array{owned:bool,variantGuid:string,portalId:int,snapshot:array}
	 */
	private static function capture_identity( $child, $evidence ) {
		$keys = class_exists( 'Mobo_Core_Product_Identity_Policy' )
			? Mobo_Core_Product_Identity_Policy::variation_identity_meta_keys()
			: array( 'variant_guid', 'mobo_variant_guid', '_mobo_variant_guid', 'portal_variant_id', 'mobo_portal_variant_id', '_mobo_portal_variant_id' );
		$snapshot = array();
		foreach ( $keys as $key ) {
			$values = get_post_meta( $child, $key, false );
			$snapshot[ $key ] = is_array( $values ) ? array_values( array_filter( array_map( 'strval', $values ), 'strlen' ) ) : array();
		}
		foreach ( (array) ( $evidence['legacyRows'] ?? array() ) as $row ) {
			$key = (string) ( $row['meta_key'] ?? '' );
			$value = (string) ( $row['meta_value'] ?? '' );
			if ( '' === $key || '' === trim( $value ) ) {
				continue;
			}
			if ( ! isset( $snapshot[ $key ] ) ) {
				$snapshot[ $key ] = array();
			}
			if ( ! in_array( $value, $snapshot[ $key ], true ) ) {
				$snapshot[ $key ][] = $value;
			}
		}
		$vguid = (string) ( $evidence['vguid'] ?? '' );
		if ( '' !== $vguid && empty( $snapshot['variant_guid'] ) ) {
			$snapshot['variant_guid'] = array( $vguid );
		}
		$portal = 0;
		foreach ( array( 'portal_variant_id', 'mobo_portal_variant_id', '_mobo_portal_variant_id', 'PortalVariantId' ) as $key ) {
			foreach ( (array) ( $snapshot[ $key ] ?? array() ) as $value ) {
				if ( $portal <= 0 && preg_match( '/^[0-9]+$/', trim( (string) $value ) ) ) {
					$portal = absint( $value );
				}
			}
		}
		return array( 'owned' => true, 'variantGuid' => $vguid, 'portalId' => $portal, 'snapshot' => $snapshot );
	}

	/** @return array Held record (the child stays unsellable through the shared rule). */
	private static function held( $child, $parent, $reason, $detail ) {
		if ( class_exists( 'Mobo_Core_Logger' ) ) {
			Mobo_Core_Logger::warning( 'Leftover variation of a Simple product could not be moved to the variable->simple quarantine; it stays unsellable and is reported.', array( 'variationId' => $child, 'parentId' => $parent, 'reason' => $reason, 'detail' => $detail ) );
		}
		return array( 'id' => absint( $child ), 'parent' => absint( $parent ), 'reason' => sanitize_key( (string) $reason ), 'detail' => sanitize_key( (string) $detail ) );
	}

	/** @return array */
	private static function state() {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/** @return void */
	private static function complete( $state ) {
		$state['completedAt'] = time();
		update_option( self::RESULT_OPTION, $state, false );
		delete_option( self::STATE_OPTION );
		delete_option( self::PENDING_OPTION );
		if ( class_exists( 'Mobo_Core_Migration_Quarantine' ) ) {
			Mobo_Core_Migration_Quarantine::reset_request_cache();
			Mobo_Core_Migration_Quarantine::request_reprobe();
		}
		if ( class_exists( 'Mobo_Core_Logger' ) && ( absint( $state['repaired'] ?? 0 ) > 0 || absint( $state['held'] ?? 0 ) > 0 ) ) {
			Mobo_Core_Logger::warning( '10.34.79 Simple-identity repair finished.', array( 'repaired' => absint( $state['repaired'] ?? 0 ), 'held' => absint( $state['held'] ?? 0 ), 'otherLeftovers' => absint( $state['otherLeftovers'] ?? 0 ) ) );
		}
	}
}
