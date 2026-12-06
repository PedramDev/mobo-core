<?php
/**
 * 10.34.93: one-time removal of the stock source tag from variable parents.
 *
 * A variable parent has no stock of its own: since 10.34.91 apply_api_stock()
 * makes it unmanaged and removes '_mobo_stock_update_source', and since 10.34.92
 * the product no-op path does the same. Parents tagged by older builds keep the
 * tag until a full product payload reaches them, and deltas usually reach only
 * the variations (griffin after 10.34.92: 1205 parents still tagged api-stock).
 * Nothing reads the tag on a variable parent, so it is wrong diagnostics only.
 *
 * This step walks the products that carry the tag and own variations, in id
 * order with a durable cursor, BATCH per tick, and deletes the tag through
 * delete_post_meta() (the storage layer clears wp_mobo_entity_meta and legacy
 * postmeta). Only the tag is deleted: never stock, status or any other meta. A
 * product WooCommerce does not load as variable is left alone.
 *
 * Runs from the real cron runner after the stamp and after the release repairs.
 * Option-gated no-op once done. PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class Mobo_Core_Parent_Stock_Tag_Cleanup {

	const PENDING_OPTION = 'mobo_core_103493_parent_stock_tag_cleanup_pending';
	const STATE_OPTION   = 'mobo_core_103493_parent_stock_tag_cleanup_state';
	const RESULT_OPTION  = 'mobo_core_103493_parent_stock_tag_cleanup_result';
	const SOURCE_META    = '_mobo_stock_update_source';
	const BATCH          = 200;
	const TICK_INTERVAL  = 60;

	/** @return bool */
	public static function due() {
		return '1' === (string) get_option( self::PENDING_OPTION, '0' );
	}

	/**
	 * Arm the cleanup for upgrades from a build older than 10.34.93. A fresh install
	 * has no tags from older builds; a finished pass never runs again.
	 *
	 * @param string $previous_version Stored database version before this upgrade.
	 * @return void
	 */
	public static function schedule( $previous_version ) {
		$previous_version = trim( (string) $previous_version );
		if ( '' === $previous_version || version_compare( $previous_version, '10.34.93', '>=' ) ) {
			return;
		}
		if ( is_array( get_option( self::RESULT_OPTION, false ) ) || self::due() ) {
			return;
		}
		update_option( self::STATE_OPTION, array(
			'cursor'      => 0,
			'removed'     => 0,
			'skipped'     => 0,
			'scheduledAt' => time(),
			'lastTickAt'  => 0,
			'from'        => sanitize_text_field( $previous_version ),
		), false );
		update_option( self::PENDING_OPTION, '1', false );
	}

	/**
	 * One throttled tick from the real cron runner.
	 *
	 * @return string Status.
	 */
	public static function maybe_tick() {
		if ( ! self::due() ) {
			return 'not-pending';
		}
		if ( ! defined( 'MOBO_CORE_VERSION' ) || MOBO_CORE_VERSION !== trim( (string) get_option( 'mobo_core_db_version', '' ) ) ) {
			return 'waiting-stamp';
		}
		if ( class_exists( 'Mobo_Core_Migration' ) && method_exists( 'Mobo_Core_Migration', 'release_repairs_pending' ) && Mobo_Core_Migration::release_repairs_pending() ) {
			return 'waiting-release-repairs';
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			return 'unavailable';
		}
		$state = self::state();
		$now   = time();
		if ( $now - absint( $state['lastTickAt'] ?? 0 ) < self::TICK_INTERVAL ) {
			return 'throttled';
		}
		$state['lastTickAt'] = $now;
		update_option( self::STATE_OPTION, $state, false );
		return self::tick( $now );
	}

	/**
	 * One bounded step (no throttle). Public for tests.
	 *
	 * @param int $now Now.
	 * @return string Status.
	 */
	public static function tick( $now ) {
		if ( ! self::due() ) {
			return 'not-pending';
		}
		$state = self::state();
		$ids   = self::next_parents( absint( $state['cursor'] ?? 0 ), self::BATCH );
		if ( null === $ids ) {
			return 'read-error';
		}
		foreach ( $ids as $id ) {
			$state['cursor'] = $id;
			$product         = wc_get_product( $id );
			if ( ! $product || ! $product->is_type( 'variable' ) ) {
				$state['skipped'] = absint( $state['skipped'] ?? 0 ) + 1;
				continue;
			}
			if ( delete_post_meta( $id, self::SOURCE_META ) ) {
				$state['removed'] = absint( $state['removed'] ?? 0 ) + 1;
			}
		}
		if ( count( $ids ) < self::BATCH ) {
			$state['completedAt'] = absint( $now );
			update_option( self::RESULT_OPTION, $state, false );
			delete_option( self::STATE_OPTION );
			delete_option( self::PENDING_OPTION );
			if ( class_exists( 'Mobo_Core_Logger' ) && absint( $state['removed'] ) > 0 ) {
				Mobo_Core_Logger::warning( '10.34.93 variable-parent stock tag cleanup finished.', array(
					'removed' => absint( $state['removed'] ),
					'skipped' => absint( $state['skipped'] ?? 0 ),
				) );
			}
			return 'complete';
		}
		update_option( self::STATE_OPTION, $state, false );
		return 'running';
	}

	/**
	 * Next products (id > cursor) that carry the tag and own variations.
	 *
	 * @param int $cursor Last id handled.
	 * @param int $limit  Max ids.
	 * @return int[]|null Null on a read error.
	 */
	private static function next_parents( $cursor, $limit ) {
		global $wpdb;
		$ids = array();
		foreach ( self::tagged_sources() as $source ) {
			$wpdb->last_error = '';
			$rows = $wpdb->get_col( $wpdb->prepare(
				"SELECT DISTINCT m.{$source['id']} FROM {$source['table']} m
				 INNER JOIN {$wpdb->posts} o ON o.ID=m.{$source['id']} AND o.post_type='product'
				 WHERE m.meta_key=%s AND m.{$source['id']}>%d
				   AND EXISTS ( SELECT 1 FROM {$wpdb->posts} c WHERE c.post_parent=o.ID AND c.post_type='product_variation' )
				 ORDER BY m.{$source['id']} ASC LIMIT %d",
				self::SOURCE_META,
				absint( $cursor ),
				absint( $limit )
			) );
			if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
				return null;
			}
			foreach ( $rows as $id ) {
				$id = absint( $id );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}
		ksort( $ids );
		return array_slice( array_values( $ids ), 0, absint( $limit ) );
	}

	/**
	 * Where the tag lives: the Mobo entity meta table and, on sites not moved yet,
	 * postmeta.
	 *
	 * @return array[] table, id column.
	 */
	private static function tagged_sources() {
		global $wpdb;
		$sources = array();
		if ( class_exists( 'Mobo_Core_Storage_Schema' ) && Mobo_Core_Storage_Schema::is_ready() ) {
			$table = Mobo_Core_Storage_Schema::table_name( 'entity_meta' );
			if ( $table ) {
				$sources[] = array( 'table' => $table, 'id' => 'woo_object_id' );
			}
		}
		$sources[] = array( 'table' => $wpdb->postmeta, 'id' => 'post_id' );
		return $sources;
	}

	/**
	 * Counts-only progress for diagnostics.
	 *
	 * @return array
	 */
	public static function summary() {
		$pending = self::due();
		$data    = $pending ? self::state() : get_option( self::RESULT_OPTION, array() );
		$data    = is_array( $data ) ? $data : array();
		return array(
			'pending'     => $pending,
			'removed'     => absint( $data['removed'] ?? 0 ),
			'skipped'     => absint( $data['skipped'] ?? 0 ),
			'completedAt' => absint( $data['completedAt'] ?? 0 ),
		);
	}

	/** @return array */
	private static function state() {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}
}
