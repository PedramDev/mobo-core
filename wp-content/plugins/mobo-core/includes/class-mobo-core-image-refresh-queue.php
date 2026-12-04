<?php
/**
 * Controlled queue for replacing legacy Mobo jpg/png attachments with WebP.
 *
 * This queue is intentionally separate from wp_mobo_image_queue because refresh
 * jobs have a destructive cleanup phase. Old files are never removed until a
 * new attachment is imported, the product points to the new attachment, and the
 * old attachment is proven unused elsewhere.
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
class Mobo_Core_Image_Refresh_Queue {

	/** @var bool The last transition's write failed (see last_write_failed()). */
	private $write_failed = false;

	/**
	 * Return table name.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;

		return $wpdb->prefix . 'mobo_image_refresh_queue';
	}

	/** @return int */
	private static function connection_id() {
		return class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
	}

	/**
	 * Create/update table schema.
	 *
	 * @return void
	 */
	public static function create_table() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table           = self::table_name();
		$charset_collate = Mobo_Core_Database_Charset::schema_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			connection_id bigint(20) unsigned NOT NULL DEFAULT 0,
			queue_key varchar(191) NOT NULL,
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			product_guid varchar(191) NOT NULL DEFAULT '',
			image_guid varchar(191) NOT NULL DEFAULT '',
			old_attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
			new_attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
			old_file_path text NULL,
			old_mime_type varchar(80) NOT NULL DEFAULT '',
			old_file_size bigint(20) unsigned NOT NULL DEFAULT 0,
			new_source_url text NULL,
			status varchar(24) NOT NULL DEFAULT 'pending',
			try_count int(10) unsigned NOT NULL DEFAULT 0,
			next_retry_at datetime NULL,
			locked_until datetime NULL,
			last_error text NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY queue_key (connection_id, queue_key),
			KEY product_status (connection_id, product_id, status, next_retry_at),
			KEY image_guid (connection_id, image_guid(160)),
			KEY old_attachment_id (connection_id, old_attachment_id),
			KEY new_attachment_id (connection_id, new_attachment_id),
			KEY status_retry_id (connection_id, status, next_retry_at, id),
			KEY locked_until (connection_id, locked_until),
			KEY status_locked_id (connection_id, status, locked_until, id),
			KEY status_updated_id (connection_id, status, updated_at, id)
		) {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Check whether table exists.
	 *
	 * @return bool
	 */
	public static function table_exists() {
		global $wpdb;

		$table = self::table_name();
		if ( class_exists( 'Mobo_Core_Table_Cache' ) ) {
			return Mobo_Core_Table_Cache::exists( $table );
		}

		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/**
	 * Add/update one refresh job.
	 *
	 * @param array $job Job data.
	 * @return bool
	 */
	public function enqueue( $job ) {
		$result = $this->enqueue_with_result( $job );

		return ! empty( $result['success'] );
	}

	/**
	 * Add/update one refresh job and report whether it was newly queued,
	 * re-queued, already pending, or already completed.
	 *
	 * @param array $job Job data.
	 * @return array
	 */
	public function enqueue_with_result( $job ) {
		global $wpdb;
		$connection_id = self::connection_id();

		if ( $connection_id <= 0 || ! self::table_exists() || ! is_array( $job ) ) {
			return array( 'success' => false, 'action' => 'invalid' );
		}

		$product_id        = absint( isset( $job['product_id'] ) ? $job['product_id'] : 0 );
		$image_guid        = sanitize_text_field( (string) ( isset( $job['image_guid'] ) ? $job['image_guid'] : '' ) );
		$old_attachment_id = absint( isset( $job['old_attachment_id'] ) ? $job['old_attachment_id'] : 0 );
		$new_source_url    = esc_url_raw( (string) ( isset( $job['new_source_url'] ) ? $job['new_source_url'] : '' ) );

		if ( $product_id <= 0 || '' === $image_guid || $old_attachment_id <= 0 || '' === $new_source_url ) {
			return array( 'success' => false, 'action' => 'invalid' );
		}

		$table = self::table_name();
		$now   = current_time( 'mysql', true );
		$key   = $this->queue_key( $product_id, $image_guid, $old_attachment_id );
		$data  = array(
			'connection_id'    => $connection_id,
			'queue_key'         => $key,
			'product_id'        => $product_id,
			'product_guid'      => sanitize_text_field( (string) ( isset( $job['product_guid'] ) ? $job['product_guid'] : '' ) ),
			'image_guid'        => $image_guid,
			'old_attachment_id' => $old_attachment_id,
			'old_file_path'     => sanitize_text_field( (string) ( isset( $job['old_file_path'] ) ? $job['old_file_path'] : '' ) ),
			'old_mime_type'     => sanitize_text_field( (string) ( isset( $job['old_mime_type'] ) ? $job['old_mime_type'] : '' ) ),
			'old_file_size'     => absint( isset( $job['old_file_size'] ) ? $job['old_file_size'] : 0 ),
			'new_source_url'    => $new_source_url,
			'updated_at'        => $now,
		);

		$existing = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, status, new_attachment_id, new_source_url FROM {$table} WHERE connection_id = %d AND queue_key = %s LIMIT 1", $connection_id, $key ),
			ARRAY_A
		);

		/* Before 10.33.24 queue_key preserved GUID casing. Canonical identity is now
		 * case-insensitive, so adopt/migrate the legacy row instead of creating a
		 * second refresh job when Portal changes only GUID letter casing. */
		if ( ! is_array( $existing ) ) {
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, status, new_attachment_id, new_source_url FROM {$table}
					 WHERE connection_id = %d AND product_id = %d AND old_attachment_id = %d AND LOWER(image_guid) = LOWER(%s)
					 ORDER BY id ASC LIMIT 1",
					$connection_id,
					$product_id,
					$old_attachment_id,
					$image_guid
				),
				ARRAY_A
			);
		}

		if ( is_array( $existing ) ) {
			$id                  = absint( $existing['id'] );
			$status              = sanitize_key( (string) $existing['status'] );
			$existing_source_url = esc_url_raw( (string) ( isset( $existing['new_source_url'] ) ? $existing['new_source_url'] : '' ) );
			$source_changed      = ! hash_equals( $existing_source_url, $new_source_url );

			if ( 'done' === $status && ! $source_changed ) {
				$new_attachment_id = absint( isset( $existing['new_attachment_id'] ) ? $existing['new_attachment_id'] : 0 );
				if ( $this->completed_job_is_still_converged( $product_id, $image_guid, $old_attachment_id, $new_attachment_id, $new_source_url ) ) {
					$updated = $wpdb->update( $table, $data, array( 'id' => $id, 'connection_id' => $connection_id ) );
					return array(
						'success' => false !== $updated,
						'action'  => false !== $updated ? 'already_done' : 'failed',
						'id'      => $id,
					);
				}
				/* Storage/product drift invalidates a historical done row. */
				$status = 'stale_done';
			}

			if ( 'processing' === $status ) {
				/*
				 * Never steal an active lease. If the source changed, supersede only the
				 * desired identity. The old worker's guarded commit will fail and the
				 * row will become claimable again when its short lease expires.
				 */
				if ( $source_changed ) {
					$data['new_attachment_id'] = 0;
					$data['try_count']         = 0;
					$data['next_retry_at']     = null;
					$data['last_error']        = null;
				}
				$updated = $wpdb->update( $table, $data, array( 'id' => $id, 'connection_id' => $connection_id ) );
				return array(
					'success' => false !== $updated,
					'action'  => false !== $updated ? ( $source_changed ? 'superseded_processing' : 'already_queued' ) : 'failed',
					'id'      => $id,
				);
			}

			if ( 'pending' === $status && ! $source_changed ) {
				$updated = $wpdb->update( $table, $data, array( 'id' => $id, 'connection_id' => $connection_id ) );
				return array(
					'success' => false !== $updated,
					'action'  => false !== $updated ? 'already_queued' : 'failed',
					'id'      => $id,
				);
			}

			/* A changed source must never inherit done/failed/backoff state. */
			$data['new_attachment_id'] = 0;
			$data['status']            = 'pending';
			$data['try_count']         = 0;
			$data['next_retry_at']     = null;
			$data['locked_until']      = null;
			$data['last_error']        = null;
			$updated                   = $wpdb->update( $table, $data, array( 'id' => $id, 'connection_id' => $connection_id ) );

			return array(
				'success' => false !== $updated,
				'action'  => false !== $updated ? ( $source_changed ? 'source_changed_requeued' : 'requeued' ) : 'failed',
				'id'      => $id,
			);
		}

		$data['new_attachment_id'] = 0;
		$data['status']            = 'pending';
		$data['try_count']         = 0;
		$data['next_retry_at']     = null;
		$data['locked_until']      = null;
		$data['last_error']        = null;
		$data['created_at']        = $now;
		$inserted                  = $wpdb->insert( $table, $data );

		return array(
			'success' => false !== $inserted,
			'action'  => false !== $inserted ? 'inserted' : 'failed',
			'id'      => false !== $inserted ? absint( $wpdb->insert_id ) : 0,
		);
	}

	/**
	 * A historical done row is only an optimization hint. Verify the replacement
	 * still exists on disk and the product still references it before skipping a
	 * newly discovered legacy-image job.
	 *
	 * @return bool
	 */
	private function completed_job_is_still_converged( $product_id, $image_guid, $old_attachment_id, $new_attachment_id, $new_source_url ) {
		$product_id        = absint( $product_id );
		$image_guid        = strtolower( trim( sanitize_text_field( (string) $image_guid ) ) );
		$old_attachment_id = absint( $old_attachment_id );
		$new_attachment_id = absint( $new_attachment_id );
		$new_source_url    = esc_url_raw( (string) $new_source_url );
		if ( $product_id <= 0 || $new_attachment_id <= 0 || 'attachment' !== get_post_type( $new_attachment_id ) ) {
			return false;
		}

		if ( ! $this->attachment_payload_is_healthy( $new_attachment_id ) ) {
			return false;
		}

		$stored_source = esc_url_raw( (string) get_post_meta( $new_attachment_id, 'mobo_source_url', true ) );
		$stored_guid   = sanitize_text_field( (string) get_post_meta( $new_attachment_id, 'image_guid', true ) );
		if ( '' === $stored_guid ) {
			$stored_guid = sanitize_text_field( (string) get_post_meta( $new_attachment_id, 'img_guid', true ) );
		}
		if ( '' === $stored_guid && class_exists( 'Mobo_Core_Shared_Media' ) && Mobo_Core_Shared_Media::is_shared_attachment( $new_attachment_id ) ) {
			$stored_guid = sanitize_text_field( (string) get_post_meta( $new_attachment_id, '_mobo_shared_media_image_id', true ) );
		}
		if ( '' === $image_guid || '' === $new_source_url || '' === $stored_guid || '' === $stored_source
			|| ! hash_equals( strtolower( trim( $stored_guid ) ), $image_guid )
			|| ! hash_equals( $stored_source, $new_source_url ) ) {
			return false;
		}

		if ( ! function_exists( 'wc_get_product' ) ) {
			return false;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product ) {
			return false;
		}

		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $product->get_gallery_image_ids() ) ) ) );
		$image_id = absint( $product->get_image_id() );
		if ( $image_id > 0 ) {
			$ids[] = $image_id;
		}
		$ids = array_values( array_unique( $ids ) );

		return in_array( $new_attachment_id, $ids, true )
			&& ( $old_attachment_id <= 0 || ! in_array( $old_attachment_id, $ids, true ) );
	}

	/** @return bool */
	private function attachment_payload_is_healthy( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}

		/* Historical done rows must pass the same deep storage gate as current image
		 * sync. Checking only the original file (or shallow Shared Media existence)
		 * lets broken thumbnails/stale metadata survive forever as already_done. */
		if ( class_exists( 'Mobo_Core_Image_Refresh_Service' ) ) {
			$service = new Mobo_Core_Image_Refresh_Service();
			if ( method_exists( $service, 'inspect_webp_attachment_health' ) ) {
				$health = $service->inspect_webp_attachment_health( $attachment_id );
				return ! empty( $health['healthy'] );
			}
		}

		/* Compatibility fallback for partial/older class loading: remain conservative. */
		if ( class_exists( 'Mobo_Core_Shared_Media' ) && Mobo_Core_Shared_Media::is_shared_attachment( $attachment_id ) ) {
			if ( ! method_exists( 'Mobo_Core_Shared_Media', 'attachment_health' ) ) {
				return false;
			}
			$health = Mobo_Core_Shared_Media::attachment_health( $attachment_id, true );
			return ! empty( $health['healthy'] );
		}

		$file = get_attached_file( $attachment_id );
		$file = is_string( $file ) ? $file : '';
		if ( '' === $file || ! is_file( $file ) || 'webp' !== strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) || 'image/webp' !== strtolower( (string) get_post_mime_type( $attachment_id ) ) ) {
			return false;
		}
		$size = @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrent deletion means the completed job is stale.
		if ( false === $size || $size <= 0 ) {
			return false;
		}
		if ( function_exists( 'wp_get_image_mime' ) && 'image/webp' !== strtolower( (string) wp_get_image_mime( $file ) ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Get due jobs.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public function get_due_jobs( $limit ) {
		global $wpdb;
		$connection_id = self::connection_id();

		$limit = max( 1, min( 50, absint( $limit ) ) );

		if ( $connection_id <= 0 || ! self::table_exists() ) {
			return array();
		}

		$table = self::table_name();
		$now   = current_time( 'mysql', true );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				WHERE connection_id = %d AND (
					(status = 'pending' AND (next_retry_at IS NULL OR next_retry_at <= %s))
					OR (status = 'processing' AND locked_until IS NOT NULL AND locked_until < %s)
				)
				ORDER BY updated_at ASC, id ASC
				LIMIT %d",
				$connection_id,
				$now,
				$now,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Lock a job.
	 *
	 * @param int $id Row ID.
	 * @param int $ttl TTL seconds.
	 * @return bool
	 */
	public function lock( $id, $ttl = 120 ) {
		return '' !== $this->lock_with_token( $id, $ttl );
	}

	/**
	 * Claim one refresh row and return the exact persisted lease token.
	 *
	 * @param int $id Row ID.
	 * @param int $ttl TTL seconds.
	 * @return string Empty string on failure.
	 */
	public function lock_with_token( $id, $ttl = 120 ) {
		global $wpdb;
		$connection_id = self::connection_id();
		$id = absint( $id );
		if ( $connection_id <= 0 || $id <= 0 || ! self::table_exists() ) { return ''; }
		$table = self::table_name();
		$now   = current_time( 'mysql', true );
		$until = gmdate( 'Y-m-d H:i:s', time() + max( 30, absint( $ttl ) ) );
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'processing', locked_until = %s, updated_at = %s WHERE connection_id = %d AND id = %d AND (status = 'pending' OR (status = 'processing' AND locked_until IS NOT NULL AND locked_until < %s))", $until, $now, $connection_id, $id, $now ) );
		$this->write_failed = false === $updated;
		if ( 1 !== absint( $updated ) ) { return ''; }
		$persisted = sanitize_text_field( (string) $wpdb->get_var( $wpdb->prepare( "SELECT locked_until FROM {$table} WHERE connection_id = %d AND id = %d AND status = 'processing' LIMIT 1", $connection_id, $id ) ) );
		return ( '' !== $persisted && hash_equals( $until, $persisted ) ) ? $persisted : '';
	}

	/**
	 * Persist a refresh attempt before download/editor work can hit a fatal host
	 * boundary. This lets stale-lease recovery eventually quarantine the row.
	 *
	 * @return bool
	 */
	public function begin_attempt_if_current( $id, $try_count, $product_id, $image_guid, $old_attachment_id, $new_source_url, $claim_token = '' ) {
		global $wpdb;
		$connection_id = self::connection_id();
		$id                = absint( $id );
		$try_count         = max( 1, absint( $try_count ) );
		$product_id        = absint( $product_id );
		$image_guid        = sanitize_text_field( (string) $image_guid );
		$old_attachment_id = absint( $old_attachment_id );
		$new_source_url    = esc_url_raw( (string) $new_source_url );
		$claim_token       = sanitize_text_field( (string) $claim_token );
		if ( $connection_id <= 0 || $id <= 0 || $product_id <= 0 || '' === $image_guid || $old_attachment_id <= 0 || '' === $new_source_url || ! self::table_exists() ) { return false; }
		$table = self::table_name();
		$lease_sql = '' !== $claim_token ? ' AND locked_until = %s' : '';
		$args = array( $try_count, current_time( 'mysql', true ), $connection_id, $id, $try_count, $product_id, $image_guid, $old_attachment_id, $new_source_url );
		if ( '' !== $claim_token ) { $args[] = $claim_token; }
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET try_count = %d, updated_at = %s WHERE connection_id = %d AND id = %d AND status = 'processing' AND try_count < %d AND product_id = %d AND image_guid = %s AND old_attachment_id = %d AND BINARY new_source_url = BINARY %s{$lease_sql}", $args ) );
		$this->write_failed = false === $updated;
		return 1 === absint( $updated );
	}

	/**
	 * Mark done.
	 *
	 * @param int    $id Row ID.
	 * @param int    $new_attachment_id New attachment ID.
	 * @param string $note Optional note.
	 * @return void
	 */
	public function mark_done( $id, $new_attachment_id, $note = '' ) {
		$this->update_status(
			$id,
			'done',
			array(
				'new_attachment_id' => absint( $new_attachment_id ),
				'next_retry_at'     => null,
				'locked_until'      => null,
				'last_error'        => sanitize_text_field( (string) $note ),
			)
		);
	}

	/**
	 * Check whether an active row still represents the identity claimed by a worker.
	 *
	 * @return bool
	 */
	public function is_current_identity( $id, $product_id, $image_guid, $old_attachment_id, $new_source_url, $claim_token = '' ) {
		global $wpdb;
		$connection_id = self::connection_id();
		$id                = absint( $id );
		$product_id        = absint( $product_id );
		$image_guid        = sanitize_text_field( (string) $image_guid );
		$old_attachment_id = absint( $old_attachment_id );
		$new_source_url    = esc_url_raw( (string) $new_source_url );
		$claim_token       = sanitize_text_field( (string) $claim_token );
		if ( $connection_id <= 0 || $id <= 0 || $product_id <= 0 || '' === $image_guid || $old_attachment_id <= 0 || '' === $new_source_url || ! self::table_exists() ) { return false; }
		$table = self::table_name();
		$lease_sql = '' !== $claim_token ? ' AND locked_until = %s' : '';
		$args = array( $connection_id, $id, $product_id, $image_guid, $old_attachment_id, $new_source_url );
		if ( '' !== $claim_token ) { $args[] = $claim_token; }
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE connection_id = %d AND id = %d AND status = 'processing' AND product_id = %d AND image_guid = %s AND old_attachment_id = %d AND BINARY new_source_url = BINARY %s{$lease_sql} LIMIT 1", $args ) );
		return absint( $found ) === $id;
	}

	/**
	 * Complete a refresh only if its desired source identity was not superseded.
	 *
	 * @return bool
	 */
	/**
	 * Release a processing lease when enqueue() superseded the claimed source.
	 * This makes the new desired state immediately due instead of hiding it behind
	 * the old worker TTL.
	 *
	 * @return bool
	 */
	public function release_if_superseded( $id, $product_id, $image_guid, $old_attachment_id, $new_source_url, $claim_token = '' ) {
		global $wpdb;
		$connection_id = self::connection_id();
		$id                = absint( $id );
		$product_id        = absint( $product_id );
		$image_guid        = sanitize_text_field( (string) $image_guid );
		$old_attachment_id = absint( $old_attachment_id );
		$new_source_url    = esc_url_raw( (string) $new_source_url );
		$claim_token       = sanitize_text_field( (string) $claim_token );
		if ( $connection_id <= 0 || $id <= 0 || $product_id <= 0 || '' === $image_guid || $old_attachment_id <= 0 || '' === $new_source_url || ! self::table_exists() ) { return false; }
		$table = self::table_name();
		$lease_sql = '' !== $claim_token ? ' AND locked_until = %s' : '';
		$args = array( current_time( 'mysql', true ), $connection_id, $id, $product_id, $image_guid, $old_attachment_id, $new_source_url );
		if ( '' !== $claim_token ) { $args[] = $claim_token; }
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', locked_until = NULL, next_retry_at = NULL, updated_at = %s WHERE connection_id = %d AND id = %d AND status = 'processing' AND NOT (product_id = %d AND image_guid = %s AND old_attachment_id = %d AND BINARY new_source_url = BINARY %s){$lease_sql}", $args ) );
		$this->write_failed = false === $updated;
		return 1 === absint( $updated );
	}

	public function mark_done_if_current( $id, $new_attachment_id, $note, $product_id, $image_guid, $old_attachment_id, $new_source_url, $claim_token = '' ) {
		global $wpdb;
		$connection_id = self::connection_id();
		$id                = absint( $id );
		$new_attachment_id = absint( $new_attachment_id );
		$product_id        = absint( $product_id );
		$image_guid        = sanitize_text_field( (string) $image_guid );
		$old_attachment_id = absint( $old_attachment_id );
		$new_source_url    = esc_url_raw( (string) $new_source_url );
		$claim_token       = sanitize_text_field( (string) $claim_token );
		if ( $connection_id <= 0 || $id <= 0 || $new_attachment_id <= 0 || $product_id <= 0 || '' === $image_guid || $old_attachment_id <= 0 || '' === $new_source_url || ! self::table_exists() ) { return false; }
		$table = self::table_name();
		$lease_sql = '' !== $claim_token ? ' AND locked_until = %s' : '';
		$args = array( $new_attachment_id, sanitize_text_field( (string) $note ), current_time( 'mysql', true ), $connection_id, $id, $product_id, $image_guid, $old_attachment_id, $new_source_url );
		if ( '' !== $claim_token ) { $args[] = $claim_token; }
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'done', new_attachment_id = %d, next_retry_at = NULL, locked_until = NULL, last_error = %s, updated_at = %s WHERE connection_id = %d AND id = %d AND status = 'processing' AND product_id = %d AND image_guid = %s AND old_attachment_id = %d AND BINARY new_source_url = BINARY %s{$lease_sql}", $args ) );
		$this->write_failed = false === $updated;
		return 1 === absint( $updated );
	}

	/**
	 * Mark skipped.
	 *
	 * @param int    $id Row ID.
	 * @param string $message Message.
	 * @return void
	 */
	public function mark_skipped( $id, $message ) {
		$this->update_status(
			$id,
			'skipped',
			array(
				'next_retry_at' => null,
				'locked_until'  => null,
				'last_error'    => sanitize_text_field( (string) $message ),
			)
		);
	}

	/**
	 * Mark retry/failure.
	 *
	 * @param int    $id Row ID.
	 * @param string $message Error message.
	 * @param int    $try_count Try count.
	 * @param bool   $final_failed Whether final failed.
	 * @return void
	 */
	public function mark_failure( $id, $message, $try_count, $final_failed = false ) {
		$try_count = absint( $try_count );
		$total_try_limit = Mobo_Core_Settings::get_int( 'mobo_core_image_refresh_total_try_limit', 12, 3, 50 );
		$final_failed = (bool) $final_failed || $try_count >= $total_try_limit;
		$status    = $final_failed ? 'failed' : 'pending';
		$delay     = null;

		if ( ! $final_failed ) {
			$fast_tries = Mobo_Core_Settings::get_int( 'mobo_core_image_refresh_max_try', 5, 1, 20 );
			if ( $try_count <= $fast_tries ) {
				$delay = min( 1800, max( 60, $try_count * Mobo_Core_Settings::get_int( 'mobo_core_image_refresh_retry_base_seconds', 120, 30, 1800 ) ) );
			} else {
				/* Later recoverable attempts use a long backoff until the bounded quarantine limit. */
				$delay = Mobo_Core_Settings::get_int( 'mobo_core_image_long_retry_seconds', 21600, 3600, 604800 );
			}

			$jitter_max = max( 1, (int) floor( $delay / 10 ) );
			$delay     += absint( absint( $id ) + ( $try_count * 41 ) ) % $jitter_max;
		}

		$this->update_status(
			$id,
			$status,
			array(
				'try_count'     => absint( $try_count ),
				'next_retry_at' => null === $delay ? null : gmdate( 'Y-m-d H:i:s', time() + $delay ),
				'locked_until'  => null,
				'last_error'    => sanitize_text_field( (string) $message ),
			)
		);
	}

	/**
	 * Guarded refresh failure transition for an in-flight worker.
	 *
	 * @return bool
	 */
	/**
	 * R5: return a row whose download was deferred by the per-host image cap or
	 * a throttling response; the begun attempt is given back.
	 *
	 * @param int    $id Row ID.
	 * @param int    $until Unix time of the next eligible attempt.
	 * @param int    $attempted_try_count Try count written by begin_attempt_if_current().
	 * @param string $message Diagnostic message.
	 * @param string $claim_token Exact persisted claim token.
	 * @return bool
	 */
	public function defer_attempt_until( $id, $until, $attempted_try_count, $message, $claim_token ) {
		global $wpdb;
		$connection_id       = self::connection_id();
		$id                  = absint( $id );
		$until               = max( time() + 1, absint( $until ) );
		$attempted_try_count = max( 1, absint( $attempted_try_count ) );
		$claim_token         = sanitize_text_field( (string) $claim_token );
		if ( $connection_id <= 0 || $id <= 0 || '' === $claim_token || ! self::table_exists() ) { return false; }
		$table   = self::table_name();
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', try_count = %d, next_retry_at = %s, locked_until = NULL, last_error = %s, updated_at = %s WHERE connection_id = %d AND id = %d AND status = 'processing' AND try_count = %d AND locked_until = %s", $attempted_try_count - 1, gmdate( 'Y-m-d H:i:s', $until ), substr( sanitize_text_field( (string) $message ), 0, 1000 ), current_time( 'mysql', true ), $connection_id, $id, $attempted_try_count, $claim_token ) );
		$this->write_failed = false === $updated;
		return 1 === absint( $updated );
	}

	public function mark_failure_if_current( $id, $message, $try_count, $final_failed, $product_id, $image_guid, $old_attachment_id, $new_source_url, $claim_token = '' ) {
		global $wpdb;
		$connection_id = self::connection_id();
		$id                = absint( $id );
		$product_id        = absint( $product_id );
		$image_guid        = sanitize_text_field( (string) $image_guid );
		$old_attachment_id = absint( $old_attachment_id );
		$new_source_url    = esc_url_raw( (string) $new_source_url );
		$try_count         = max( 1, absint( $try_count ) );
		$claim_token       = sanitize_text_field( (string) $claim_token );
		if ( $connection_id <= 0 || $id <= 0 || $product_id <= 0 || '' === $image_guid || $old_attachment_id <= 0 || '' === $new_source_url || ! self::table_exists() ) { return false; }
		$total_try_limit = Mobo_Core_Settings::get_int( 'mobo_core_image_refresh_total_try_limit', 12, 3, 50 );
		$final_failed = (bool) $final_failed || $try_count >= $total_try_limit;
		$status = $final_failed ? 'failed' : 'pending';
		$delay = null;
		if ( ! $final_failed ) {
			$fast_tries = Mobo_Core_Settings::get_int( 'mobo_core_image_refresh_max_try', 5, 1, 20 );
			$delay = $try_count <= $fast_tries ? min( 1800, max( 60, $try_count * Mobo_Core_Settings::get_int( 'mobo_core_image_refresh_retry_base_seconds', 120, 30, 1800 ) ) ) : Mobo_Core_Settings::get_int( 'mobo_core_image_long_retry_seconds', 21600, 3600, 604800 );
			$delay += absint( $id + ( $try_count * 41 ) ) % max( 1, (int) floor( $delay / 10 ) );
		}
		$table = self::table_name();
		$now = current_time( 'mysql', true );
		$message = sanitize_text_field( (string) $message );
		$lease_sql = '' !== $claim_token ? ' AND locked_until = %s' : '';
		if ( null === $delay ) {
			$args = array( $status, $try_count, $message, $now, $connection_id, $id, $product_id, $image_guid, $old_attachment_id, $new_source_url );
			if ( '' !== $claim_token ) { $args[] = $claim_token; }
			$sql = "UPDATE {$table} SET status = %s, try_count = %d, next_retry_at = NULL, locked_until = NULL, last_error = %s, updated_at = %s WHERE connection_id = %d AND id = %d AND status = 'processing' AND product_id = %d AND image_guid = %s AND old_attachment_id = %d AND BINARY new_source_url = BINARY %s{$lease_sql}";
		} else {
			$args = array( $status, $try_count, gmdate( 'Y-m-d H:i:s', time() + $delay ), $message, $now, $connection_id, $id, $product_id, $image_guid, $old_attachment_id, $new_source_url );
			if ( '' !== $claim_token ) { $args[] = $claim_token; }
			$sql = "UPDATE {$table} SET status = %s, try_count = %d, next_retry_at = %s, locked_until = NULL, last_error = %s, updated_at = %s WHERE connection_id = %d AND id = %d AND status = 'processing' AND product_id = %d AND image_guid = %s AND old_attachment_id = %d AND BINARY new_source_url = BINARY %s{$lease_sql}";
		}
		$updated = $wpdb->query( $wpdb->prepare( $sql, $args ) );
		$this->write_failed = false === $updated;
		return 1 === absint( $updated );
	}

	/**
	 * Guarded skipped transition.
	 *
	 * @return bool
	 */
	public function mark_skipped_if_current( $id, $message, $product_id, $image_guid, $old_attachment_id, $new_source_url, $claim_token = '' ) {
		global $wpdb;
		$connection_id = self::connection_id();
		$id                = absint( $id );
		$product_id        = absint( $product_id );
		$image_guid        = sanitize_text_field( (string) $image_guid );
		$old_attachment_id = absint( $old_attachment_id );
		$new_source_url    = esc_url_raw( (string) $new_source_url );
		$claim_token       = sanitize_text_field( (string) $claim_token );
		if ( $connection_id <= 0 || $id <= 0 || $product_id <= 0 || '' === $image_guid || $old_attachment_id <= 0 || '' === $new_source_url || ! self::table_exists() ) { return false; }
		$table = self::table_name();
		$lease_sql = '' !== $claim_token ? ' AND locked_until = %s' : '';
		$args = array( sanitize_text_field( (string) $message ), current_time( 'mysql', true ), $connection_id, $id, $product_id, $image_guid, $old_attachment_id, $new_source_url );
		if ( '' !== $claim_token ) { $args[] = $claim_token; }
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'skipped', next_retry_at = NULL, locked_until = NULL, last_error = %s, updated_at = %s WHERE connection_id = %d AND id = %d AND status = 'processing' AND product_id = %d AND image_guid = %s AND old_attachment_id = %d AND BINARY new_source_url = BINARY %s{$lease_sql}", $args ) );
		$this->write_failed = false === $updated;
		return 1 === absint( $updated );
	}

	/**
	 * Reset failed rows back to pending.
	 *
	 * @return int
	 */
	public function retry_failed() {
		global $wpdb;
		$connection_id = self::connection_id();

		if ( $connection_id <= 0 || ! self::table_exists() ) {
			return 0;
		}

		$table = self::table_name();
		$now   = current_time( 'mysql', true );

		return absint(
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table}
					SET status = 'pending', try_count = 0, next_retry_at = NULL, locked_until = NULL, updated_at = %s
					WHERE connection_id = %d AND status = 'failed'",
					$now,
					$connection_id
				)
			)
		);
	}

	/**
	 * Clear queue rows.
	 *
	 * @param bool $only_done Clear only done/skipped rows.
	 * @return int
	 */
	public function reset( $only_done = false ) {
		global $wpdb;
		$connection_id = self::connection_id();

		if ( $connection_id <= 0 || ! self::table_exists() ) {
			return 0;
		}

		$table = self::table_name();

		if ( $only_done ) {
			return absint( $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE connection_id = %d AND status IN ('done', 'skipped')", $connection_id ) ) );
		}

		return absint( $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE connection_id = %d", $connection_id ) ) );
	}

	/**
	 * Count due jobs.
	 *
	 * @return int
	 */
	public function count_due() {
		global $wpdb;
		$connection_id = self::connection_id();

		if ( $connection_id <= 0 || ! self::table_exists() ) {
			return 0;
		}

		$table = self::table_name();
		$now   = current_time( 'mysql', true );

		return absint(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table}
					WHERE connection_id = %d AND ((status = 'pending' AND (next_retry_at IS NULL OR next_retry_at <= %s))
					OR (status = 'processing' AND locked_until IS NOT NULL AND locked_until < %s))",
					$connection_id,
					$now,
					$now
				)
			)
		);
	}

	/**
	 * Get status counters.
	 *
	 * @return array
	 */
	public function get_status() {
		$pending_count    = $this->count_by_statuses( array( 'pending' ) );
		$processing_count = $this->count_by_statuses( array( 'processing' ) );

		$automation_active = Mobo_Core_Settings::enabled( 'mobo_core_image_refresh_automation_enabled', '0' )
			|| Mobo_Core_Settings::enabled( 'mobo_core_image_refresh_enabled', '0' );

		return array(
			/* The refresh capability is always available; this flag is no longer a manual prerequisite. */
			'enabled'          => true,
			'automationActive' => $automation_active,
			'pending'          => $pending_count + $processing_count,
			'pendingRows'      => $pending_count,
			'processing'       => $processing_count,
			'activeProcessing' => $this->count_active_processing(),
			'waitingRetry'     => $this->count_waiting_retry(),
			'due'              => $this->count_due(),
			'done'             => $this->count_by_statuses( array( 'done' ) ),
			'skipped'          => $this->count_by_statuses( array( 'skipped' ) ),
			'failed'           => $this->count_by_statuses( array( 'failed' ) ),
			'scanCursor'       => absint( self::read_service_state( 'mobo_core_image_refresh_scan_cursor', 0 ) ),
			'enqueueCursor'    => absint( self::read_service_state( 'mobo_core_image_refresh_enqueue_cursor', 0 ) ),
			'lastResult'       => self::read_service_state( 'mobo_core_image_refresh_last_result', array() ),
			'lastScan'         => self::read_service_state( 'mobo_core_image_refresh_last_scan', array() ),
			'lastEnqueue'      => self::read_service_state( 'mobo_core_image_refresh_last_enqueue', array() ),
		);
	}

	/**
	 * Read scan/enqueue state where Mobo_Core_Image_Refresh_Service writes it:
	 * Mobo_Core_Settings (the per-Connection settings table). 10.34.77 switched
	 * this reader to Mobo_Core_State_Store, which nothing writes, so the
	 * automation never saw a finished scan and repeated step 1 forever. The
	 * State Store stays a fallback only for a value that is missing in Settings.
	 *
	 * @param string $key      Option key.
	 * @param mixed  $fallback Default (0 for cursors, array() for results).
	 * @return mixed
	 */
	public static function read_service_state( $key, $fallback ) {
		$value = class_exists( 'Mobo_Core_Settings' ) ? Mobo_Core_Settings::get( $key, null ) : null;
		if ( null === $value || '' === $value || array() === $value ) {
			$value = class_exists( 'Mobo_Core_State_Store' ) ? Mobo_Core_State_Store::get( $key, null ) : null;
		}
		if ( null === $value || '' === $value ) {
			return $fallback;
		}
		if ( is_array( $fallback ) && ! is_array( $value ) ) {
			return $fallback;
		}
		return $value;
	}

	/**
	 * Count rows that are currently owned by a live processor.
	 *
	 * @return int
	 */
	public function count_active_processing() {
		global $wpdb;
		$connection_id = self::connection_id();

		if ( $connection_id <= 0 || ! self::table_exists() ) {
			return 0;
		}

		$table = self::table_name();
		$now   = current_time( 'mysql', true );

		return absint(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table}
					WHERE connection_id = %d AND status = 'processing'
					AND locked_until IS NOT NULL
					AND locked_until >= %s",
					$connection_id,
					$now
				)
			)
		);
	}

	/**
	 * Count pending rows whose retry time has not arrived yet.
	 *
	 * @return int
	 */
	public function count_waiting_retry() {
		global $wpdb;
		$connection_id = self::connection_id();

		if ( $connection_id <= 0 || ! self::table_exists() ) {
			return 0;
		}

		$table = self::table_name();
		$now   = current_time( 'mysql', true );

		return absint(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table}
					WHERE connection_id = %d AND status = 'pending'
					AND next_retry_at IS NOT NULL
					AND next_retry_at > %s",
					$connection_id,
					$now
				)
			)
		);
	}

	/**
	 * Get recent rows for admin diagnostics.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public function get_recent_rows( $limit = 20 ) {
		global $wpdb;
		$connection_id = self::connection_id();

		$limit = max( 1, min( 100, absint( $limit ) ) );

		if ( $connection_id <= 0 || ! self::table_exists() ) {
			return array();
		}

		$table = self::table_name();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE connection_id = %d ORDER BY updated_at DESC, id DESC LIMIT %d",
				$connection_id,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Update status and fields.
	 *
	 * @param int    $id Row ID.
	 * @param string $status Status.
	 * @param array  $fields Extra fields.
	 * @return void
	 */
	private function update_status( $id, $status, $fields = array() ) {
		global $wpdb;
		$connection_id = self::connection_id();

		$id = absint( $id );

		if ( $connection_id <= 0 || $id <= 0 || ! self::table_exists() ) {
			return false;
		}

		$data = array_merge(
			array(
				'status'     => sanitize_key( (string) $status ),
				'updated_at' => current_time( 'mysql', true ),
			),
			is_array( $fields ) ? $fields : array()
		);

		$formats = array();

		foreach ( $data as $key => $value ) {
			if ( in_array( $key, array( 'new_attachment_id', 'try_count' ), true ) ) {
				$formats[] = '%d';
			} else {
				$formats[] = '%s';
			}
		}

		$updated            = $wpdb->update( self::table_name(), $data, array( 'id' => $id, 'connection_id' => $connection_id ), $formats, array( '%d', '%d' ) );
		$this->write_failed = false === $updated;
		return false !== $updated;
	}

	/**
	 * Whether the last queue transition failed to write (disk full, DB error) as
	 * opposed to matching no row (superseded / lease lost). Workers stop the
	 * batch instead of treating the row as superseded and continuing.
	 *
	 * @return bool
	 */
	public function last_write_failed() {
		return $this->write_failed;
	}

	/**
	 * Count rows by statuses.
	 *
	 * @param array $statuses Statuses.
	 * @return int
	 */
	private function count_by_statuses( $statuses ) {
		global $wpdb;
		$connection_id = self::connection_id();

		if ( $connection_id <= 0 || ! self::table_exists() ) {
			return 0;
		}

		$statuses = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $statuses ) ) ) );

		if ( empty( $statuses ) ) {
			return 0;
		}

		$table = self::table_name();
		$total = 0;

		foreach ( $statuses as $status ) {
			$total += absint(
				$wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$table} WHERE connection_id = %d AND status = %s",
						$connection_id,
						$status
					)
				)
			);
		}

		return $total;
	}

	/**
	 * Build queue key.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $image_guid Image GUID.
	 * @param int    $old_attachment_id Old attachment ID.
	 * @return string
	 */
	private function queue_key( $product_id, $image_guid, $old_attachment_id ) {
		$image_guid = strtolower( trim( sanitize_text_field( (string) $image_guid ) ) );
		return md5( absint( $product_id ) . '|' . $image_guid . '|' . absint( $old_attachment_id ) );
	}
}
