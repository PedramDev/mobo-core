<?php
/**
 * Remote category GUID to local WooCommerce category map.
 *
 * This table is a safe layer over legacy term meta:
 * - category_guid on product_cat terms remains supported.
 * - manual mappings are preferred only during product assignment.
 * - category sync always updates the synced term, not the manually mapped term.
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
class Mobo_Core_Category_Map {

	/** @return int */
	private function connection_id() {
		return class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
	}

	/** @return bool */
	private function is_default_connection() {
		if ( ! class_exists( 'Mobo_Core_Connection_Repository' ) ) { return false; }
		$default = Mobo_Core_Connection_Repository::get_default();
		return is_array( $default ) && absint( $default['id'] ?? 0 ) === $this->connection_id();
	}

	/**
	 * True when the effective Connection is the Default one (legacy term-meta
	 * identity belongs to it). Without a Connection registry (single-Source
	 * legacy install) every lookup is the Default's.
	 *
	 * @return bool
	 */
	public static function current_connection_is_default() {
		if ( ! class_exists( 'Mobo_Core_Connection_Repository' ) || ! class_exists( 'Mobo_Core_Connection_Context' ) ) {
			return true;
		}
		$default = Mobo_Core_Connection_Repository::get_default();
		return is_array( $default ) && absint( $default['id'] ?? 0 ) > 0
			&& absint( $default['id'] ) === absint( Mobo_Core_Connection_Context::get_effective_connection_id() );
	}

	/** Category Problem_Report codes (all recorded per Source category GUID). */
	const PROBLEM_UNMAPPED              = 'category_unmapped';
	const PROBLEM_MANUAL_TERM_MISSING   = 'category_manual_mapping_missing';
	const PROBLEM_MANUAL_TERM_REMOVED   = 'category_manual_mapping_removed';
	const PROBLEM_TERM_CONFLICT         = 'category_term_conflict';
	const PROBLEM_SNAPSHOT_HELD         = 'category_snapshot_held';

	/** @var array Request-local problem dedupe (code|connection|guid). */
	private static $problems_recorded = array();

	/**
	 * Record a category problem once per request (never throws).
	 *
	 * @param string $code Problem code.
	 * @param string $guid Source category GUID ('' = connection-wide).
	 * @param string $title Short Persian title.
	 * @param string $detail Technical detail.
	 * @param array  $data Extra data.
	 * @param int    $connection_id Connection (0 = effective).
	 * @return void
	 */
	public static function record_problem( $code, $guid, $title, $detail = '', $data = array(), $connection_id = 0 ) {
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) ) {
			return;
		}
		$guid = sanitize_text_field( (string) $guid );
		$key  = $code . '|' . absint( $connection_id ) . '|' . $guid;
		if ( isset( self::$problems_recorded[ $key ] ) ) {
			return;
		}
		self::$problems_recorded[ $key ] = true;
		try {
			$args = array(
				'severity'    => 'warn',
				'scope'       => 'config',
				'object_type' => 'category',
				'remote_guid' => $guid,
				'object_id'   => '' === $guid ? 'categories' : '',
				'title'       => $title,
				'detail'      => $detail,
				'data'        => is_array( $data ) ? $data : array(),
			);
			if ( absint( $connection_id ) > 0 ) {
				$args['connection_id'] = absint( $connection_id );
			}
			Mobo_Core_Problem_Report::record( $code, $args );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Resolve an open category problem (never throws).
	 *
	 * @param string $code Problem code.
	 * @param string $guid GUID or 'categories'.
	 * @param int    $connection_id Connection (0 = effective).
	 * @return void
	 */
	public static function resolve_problem( $code, $guid, $connection_id = 0 ) {
		if ( ! class_exists( 'Mobo_Core_Problem_Report' ) || '' === (string) $guid ) {
			return;
		}
		unset( self::$problems_recorded[ $code . '|' . absint( $connection_id ) . '|' . (string) $guid ] );
		try {
			Mobo_Core_Problem_Report::resolve( $code, (string) $guid, absint( $connection_id ) );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/** @var bool Request-local: legacy connection_id=0 rows cannot collide with this Connection's writes. */
	private static $writes_unblocked = false;

	/**
	 * Category-map writes are safe only when no legacy connection_id=0 row can be
	 * duplicated by them: a Default write while such rows exist would insert a
	 * second row for the same GUID and the ownership migration's
	 * UPDATE ... SET connection_id = Default would then hit the unique key on every
	 * pass (ownership never becomes ready). So: ownership ready, or a
	 * non-Default Connection (its own connection_id never collides), or no legacy
	 * rows left; otherwise the Default first adopts/merges the legacy rows.
	 *
	 * @return bool False when the legacy rows could not be adopted (write refused).
	 */
	private function ensure_writable() {
		global $wpdb;
		if ( self::$writes_unblocked ) {
			return true;
		}
		if ( class_exists( 'Mobo_Core_Connection_Repository' ) && method_exists( 'Mobo_Core_Connection_Repository', 'connection_ownership_ready' )
			&& Mobo_Core_Connection_Repository::connection_ownership_ready() ) {
			self::$writes_unblocked = true;
			return true;
		}
		if ( ! $this->is_default_connection() ) {
			return true;
		}
		$table = self::table_name();
		$wpdb->last_error = '';
		$unowned = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE connection_id = 0" );
		if ( '' !== trim( (string) $wpdb->last_error ) ) {
			return false;
		}
		if ( 0 === absint( $unowned ) || self::merge_unowned_rows( $this->connection_id() ) ) {
			self::$writes_unblocked = true;
			return true;
		}
		return false;
	}

	/**
	 * Adopt legacy connection_id=0 rows into <paramref name="$target_connection_id"/>
	 * (the Default Connection). Rows whose GUID the target already owns cannot be
	 * moved (unique key): UPDATE IGNORE leaves them at 0 and they are merged into the
	 * target row instead, the target's own non-empty values winning and the legacy
	 * manual_term_id kept when the target has none, then the redundant 0-row is
	 * deleted. Idempotent; bounded per call.
	 *
	 * @param int $target_connection_id Default Connection id.
	 * @param int $limit Max leftover rows merged per call.
	 * @return bool True when no connection_id=0 row is left.
	 */
	public static function merge_unowned_rows( $target_connection_id, $limit = 500 ) {
		global $wpdb;
		$target = absint( $target_connection_id );
		if ( $target <= 0 || ! self::table_exists() ) {
			return false;
		}
		$table = self::table_name();
		do {
			$moved = $wpdb->query( $wpdb->prepare( "UPDATE IGNORE {$table} SET connection_id = %d WHERE connection_id = 0 LIMIT %d", $target, 1000 ) );
			if ( false === $moved ) {
				return false;
			}
		} while ( absint( $moved ) >= 1000 );

		$wpdb->last_error = '';
		$leftovers = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, remote_guid, manual_term_id, synced_term_id, remote_name, remote_slug, remote_url, parent_remote_guid FROM {$table} WHERE connection_id = 0 ORDER BY id ASC LIMIT %d",
				max( 1, absint( $limit ) )
			),
			ARRAY_A
		);
		if ( '' !== trim( (string) $wpdb->last_error ) || ! is_array( $leftovers ) ) {
			return false;
		}
		foreach ( $leftovers as $row ) {
			$merged = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET
						manual_term_id = IF(manual_term_id = 0, %d, manual_term_id),
						synced_term_id = IF(synced_term_id = 0, %d, synced_term_id),
						remote_name = IF(remote_name = '', %s, remote_name),
						remote_slug = IF(remote_slug = '', %s, remote_slug),
						remote_url = IF(remote_url IS NULL OR remote_url = '', %s, remote_url),
						parent_remote_guid = IF(parent_remote_guid = '', %s, parent_remote_guid)
					WHERE connection_id = %d AND remote_guid = %s",
					absint( $row['manual_term_id'] ?? 0 ),
					absint( $row['synced_term_id'] ?? 0 ),
					(string) ( $row['remote_name'] ?? '' ),
					(string) ( $row['remote_slug'] ?? '' ),
					(string) ( $row['remote_url'] ?? '' ),
					(string) ( $row['parent_remote_guid'] ?? '' ),
					$target,
					(string) ( $row['remote_guid'] ?? '' )
				)
			);
			if ( false === $merged ) {
				return false;
			}
			if ( 0 === absint( $merged ) ) {
				/* No target row (moved concurrently?): adopt this one directly next pass. */
				continue;
			}
			if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE connection_id = 0 AND id = %d", absint( $row['id'] ) ) ) ) {
				return false;
			}
		}
		$wpdb->last_error = '';
		$left = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE connection_id = 0" );
		return '' === trim( (string) $wpdb->last_error ) && 0 === absint( $left );
	}

	/**
	 * F4 base: this Connection's rows with a synced term (active synced categories).
	 *
	 * @return int
	 */
	public function count_synced_rows() {
		global $wpdb;
		$connection_id = $this->connection_id();
		if ( $connection_id <= 0 || ! self::table_exists() ) {
			return 0;
		}
		$table = self::table_name();
		return absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE connection_id = %d AND synced_term_id > 0", $connection_id ) ) );
	}

	/**
	 * True when another Connection's map row owns this term (synced or manual).
	 *
	 * @param int $term_id Term id.
	 * @return bool
	 */
	public function term_owned_by_other_connection( $term_id ) {
		global $wpdb;
		$term_id = absint( $term_id );
		if ( $term_id <= 0 || ! self::table_exists() ) {
			return false;
		}
		$table = self::table_name();
		$wpdb->last_error = '';
		$owner = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE connection_id <> %d AND connection_id <> 0 AND ( synced_term_id = %d OR manual_term_id = %d ) LIMIT 1", $this->connection_id(), $term_id, $term_id ) );
		/* A read failure is treated as owned: never adopt on uncertain evidence. */
		return '' !== trim( (string) $wpdb->last_error ) || ! empty( $owner );
	}

	/**
	 * A manually mapped term is gone for sure only when term_taxonomy has no
	 * product_cat row AND the read itself succeeded (a transient DB error or an
	 * object-cache miss must never be read as "deleted").
	 *
	 * @param int $term_id Term id.
	 * @return bool
	 */
	private function term_confirmed_missing( $term_id ) {
		global $wpdb;
		$term_id = absint( $term_id );
		if ( $term_id <= 0 || ! isset( $wpdb->term_taxonomy ) ) {
			return false;
		}
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = 'product_cat' LIMIT 1", $term_id ) );
		if ( '' !== trim( (string) $wpdb->last_error ) ) {
			return false;
		}
		return null === $found || '' === (string) $found;
	}

	/**
	 * delete_product_cat hook: the merchant deleted a WooCommerce category. Manual
	 * mappings that pointed at it (any Connection) are cleared here, and only here,
	 * and each is reported so the merchant can map the Source category again.
	 *
	 * @param int $term_id Deleted term id.
	 * @return int Cleared mappings.
	 */
	public static function on_product_cat_deleted( $term_id ) {
		global $wpdb;
		$term_id = absint( $term_id );
		if ( $term_id <= 0 || ! self::table_exists() ) {
			return 0;
		}
		$table = self::table_name();
		$wpdb->last_error = '';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, connection_id, remote_guid, remote_name FROM {$table} WHERE manual_term_id = %d", $term_id ), ARRAY_A );
		if ( '' !== trim( (string) $wpdb->last_error ) || ! is_array( $rows ) || empty( $rows ) ) {
			return 0;
		}
		$cleared = 0;
		foreach ( $rows as $row ) {
			$done = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET manual_term_id = 0, updated_at = %s WHERE id = %d AND manual_term_id = %d", current_time( 'mysql', true ), absint( $row['id'] ), $term_id ) );
			if ( false === $done || 1 !== absint( $done ) ) {
				continue;
			}
			$cleared++;
			self::record_problem(
				self::PROBLEM_MANUAL_TERM_REMOVED,
				(string) $row['remote_guid'],
				'دسته‌بندی ووکامرسی که این دسته منبع به آن نگاشت شده بود حذف شد؛ نگاشت را دوباره انجام دهید',
				'Deleted product_cat term ' . $term_id . ' was the manual mapping of Source category "' . sanitize_text_field( (string) ( $row['remote_name'] ?? '' ) ) . '".',
				array( 'termId' => $term_id ),
				absint( $row['connection_id'] )
			);
		}
		return $cleared;
	}

	/** Test seam: forget request-local caches (writes gate, problem dedupe). */
	public static function reset_request_state() {
		self::$writes_unblocked = false;
		self::$problems_recorded = array();
		self::$table_exists_cache = null;
	}

	/** @var bool|null Request-local table existence cache. */
	private static $table_exists_cache = null;

	/** @var array Request-local GUID/column lookup cache, including misses. */
	private $term_lookup_cache = array();

	/** @var array Request-local product_cat existence cache by term ID. */
	private $term_exists_cache = array();

	/**
	 * Return table name.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;

		return $wpdb->prefix . 'mobo_category_map';
	}

	/**
	 * Create/update table schema.
	 *
	 * @return void
	 */
	public static function create_table() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table = self::table_name();
		$charset_collate = Mobo_Core_Database_Charset::schema_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			connection_id bigint(20) unsigned NOT NULL DEFAULT 0,
			remote_guid varchar(191) NOT NULL,
			manual_term_id bigint(20) unsigned NOT NULL DEFAULT 0,
			synced_term_id bigint(20) unsigned NOT NULL DEFAULT 0,
			remote_name varchar(255) NOT NULL DEFAULT '',
			remote_slug varchar(191) NOT NULL DEFAULT '',
			remote_url text NULL,
			parent_remote_guid varchar(191) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY remote_guid (connection_id, remote_guid(180)),
			KEY manual_term_id (connection_id, manual_term_id),
			KEY synced_term_id (connection_id, synced_term_id),
			KEY parent_remote_guid (connection_id, parent_remote_guid(180))
		) {$charset_collate};";

		dbDelta( $sql );
		self::$table_exists_cache = null;
	}

	/**
	 * Check whether table exists.
	 *
	 * @return bool
	 */
	public static function table_exists() {
		global $wpdb;

		if ( null !== self::$table_exists_cache ) {
			return (bool) self::$table_exists_cache;
		}

		$table = self::table_name();
		self::$table_exists_cache = ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
		return (bool) self::$table_exists_cache;
	}

	/**
	 * Get manually mapped local term ID.
	 *
	 * @param string $guid Remote category GUID.
	 * @return int
	 */
	public function get_manual_term_id( $guid ) {
		return $this->get_term_id_by_column( $guid, 'manual_term_id', true );
	}


	/**
	 * Get manually mapped local term ID using GUID identifiers only.
	 *
	 * URL/path/slug are stored for display and diagnostics, not identity.
	 *
	 * @param array $identifiers Candidate remote GUID identifiers.
	 * @return int
	 */
	public function get_manual_term_id_by_identifiers( $identifiers ) {
		return $this->get_term_id_by_identifiers( $identifiers, 'manual_term_id', true );
	}

	/**
	 * Get synced local term ID.
	 *
	 * @param string $guid Remote category GUID.
	 * @return int
	 */
	public function get_synced_term_id( $guid ) {
		return $this->get_term_id_by_column( $guid, 'synced_term_id', false );
	}


	/**
	 * Get synced local term ID using GUID identifiers only.
	 *
	 * @param array $identifiers Candidate remote GUID identifiers.
	 * @return int
	 */
	public function get_synced_term_id_by_identifiers( $identifiers ) {
		return $this->get_term_id_by_identifiers( $identifiers, 'synced_term_id', false );
	}

	/**
	 * Get best assignment term: manual first, synced fallback.
	 *
	 * @param string $guid Remote category GUID.
	 * @return array
	 */
	public function resolve_assignment_term( $guid ) {
		$manual = $this->get_manual_term_id( $guid );

		if ( $manual > 0 ) {
			return array(
				'term_id' => $manual,
				'source'  => 'mapped',
			);
		}

		$synced = $this->get_synced_term_id( $guid );

		if ( $synced > 0 ) {
			return array(
				'term_id' => $synced,
				'source'  => 'synced',
			);
		}

		return array(
			'term_id' => 0,
			'source'  => 'missing',
		);
	}


	/**
	 * Get best assignment term using GUID identifiers: manual first, synced fallback.
	 *
	 * @param array $identifiers Candidate remote GUID identifiers.
	 * @return array
	 */
	public function resolve_assignment_term_by_identifiers( $identifiers ) {
		$manual = $this->get_manual_term_id_by_identifiers( $identifiers );

		if ( $manual > 0 ) {
			return array(
				'term_id' => $manual,
				'source'  => 'mapped',
			);
		}

		$synced = $this->get_synced_term_id_by_identifiers( $identifiers );

		if ( $synced > 0 ) {
			return array(
				'term_id' => $synced,
				'source'  => 'synced',
			);
		}

		return array(
			'term_id' => 0,
			'source'  => 'missing',
		);
	}


	/**
	 * Upsert remote category metadata for mapping only.
	 *
	 * This must not create, update, or assign WooCommerce product_cat terms.
	 * It only prepares rows in the mapping table so the admin can choose
	 * local categories before product sync.
	 *
	 * @param string $guid Remote GUID.
	 * @param string $name Remote name.
	 * @param string $url Remote URL/path.
	 * @param string $parent_guid Parent remote GUID.
	 * @return array
	 */
	public function upsert_remote_category_for_mapping( $guid, $name = '', $url = '', $parent_guid = '' ) {
		global $wpdb;
		$connection_id = $this->connection_id();

		$guid = sanitize_text_field( (string) $guid );

		if ( $connection_id <= 0 || '' === $guid || ! self::table_exists() || ! $this->ensure_writable() ) {
			return array(
				'success' => false,
				'created' => false,
			);
		}

		$now                = current_time( 'mysql', true );
		$table              = self::table_name();
		$remote_name        = sanitize_text_field( (string) $name );
		$remote_url         = Mobo_Core_Product_Exclusions::sanitize_source_url( $url );
		$remote_slug        = sanitize_title( $this->slug_from_url( $remote_url ) );
		$parent_remote_guid = sanitize_text_field( (string) $parent_guid );

		/*
		 * Empty metadata means "preserve what is already known", not "write the
		 * value seen by an earlier SELECT". Perform the merge inside the atomic
		 * upsert so a partial product payload cannot replay a stale metadata
		 * snapshot over a newer category payload that committed concurrently.
		 * Manual/synced term ownership is intentionally untouched on duplicate.
		 */
		$query = "INSERT INTO {$table}
			(connection_id, remote_guid, manual_term_id, synced_term_id, remote_name, remote_slug, remote_url, parent_remote_guid, created_at, updated_at)
			VALUES (%d, %s, 0, 0, %s, %s, %s, %s, %s, %s)
			ON DUPLICATE KEY UPDATE
				remote_name = IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid) AND VALUES(remote_name) = '', remote_name, IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid), VALUES(remote_name), remote_name)),
				remote_slug = IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid) AND VALUES(remote_slug) = '', remote_slug, IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid), VALUES(remote_slug), remote_slug)),
				remote_url = IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid) AND VALUES(remote_url) = '', remote_url, IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid), VALUES(remote_url), remote_url)),
				parent_remote_guid = IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid) AND VALUES(parent_remote_guid) = '', parent_remote_guid, IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid), VALUES(parent_remote_guid), parent_remote_guid)),
				updated_at = IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid) AND VALUES(updated_at) > updated_at, VALUES(updated_at), updated_at)";

		$updated = $wpdb->query(
			$wpdb->prepare(
				$query, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query structure is static and only values are variable.
				$connection_id,
				$guid,
				$remote_name,
				$remote_slug,
				$remote_url,
				$parent_remote_guid,
				$now,
				$now
			)
		);

		if ( false === $updated ) {
			return array(
				'success' => false,
				'created' => false,
			);
		}

		/*
		 * Verify only fields this payload explicitly owns. Empty fields are
		 * preserve-intent and may legitimately contain a newer concurrent value.
		 */
		$expected = array( 'remote_guid' => $guid );
		if ( '' !== $remote_name ) {
			$expected['remote_name'] = $remote_name;
		}
		if ( '' !== $remote_slug ) {
			$expected['remote_slug'] = $remote_slug;
		}
		if ( '' !== $remote_url ) {
			$expected['remote_url'] = $remote_url;
		}
		if ( '' !== $parent_remote_guid ) {
			$expected['parent_remote_guid'] = $parent_remote_guid;
		}

		$success = $this->verify_mapping_row( $guid, $expected );

		return array(
			'success' => $success,
			'created' => $success && 1 === (int) $updated,
		);
	}

	/**
	 * Upsert synced category metadata. Manual mapping is preserved.
	 *
	 * @param string $guid Remote GUID.
	 * @param int    $synced_term_id Synced Woo term ID.
	 * @param string $name Remote name.
	 * @param string $url Remote URL/path.
	 * @param string $parent_guid Parent remote GUID.
	 * @return bool
	 */
	public function upsert_synced_category( $guid, $synced_term_id, $name = '', $url = '', $parent_guid = '' ) {
		global $wpdb;
		$connection_id = $this->connection_id();

		$guid           = sanitize_text_field( (string) $guid );
		$synced_term_id = absint( $synced_term_id );

		if ( $connection_id <= 0 || '' === $guid || $synced_term_id <= 0 || ! self::table_exists() || ! $this->ensure_writable() ) {
			return false;
		}

		$now                = current_time( 'mysql', true );
		$table              = self::table_name();
		$remote_name        = sanitize_text_field( (string) $name );
		$remote_url         = Mobo_Core_Product_Exclusions::sanitize_source_url( $url );
		$remote_slug        = sanitize_title( $this->slug_from_url( $remote_url ) );
		$parent_remote_guid = sanitize_text_field( (string) $parent_guid );

		/*
		 * synced_term_id belongs to this sync write, while empty metadata fields
		 * mean preserve-current. Merge those fields atomically in MySQL so an old
		 * partial payload cannot clobber fresher category metadata read after it.
		 * Manual mapping remains untouched on duplicate.
		 */
		$query = "INSERT INTO {$table}
			(connection_id, remote_guid, manual_term_id, synced_term_id, remote_name, remote_slug, remote_url, parent_remote_guid, created_at, updated_at)
			VALUES (%d, %s, 0, %d, %s, %s, %s, %s, %s, %s)
			ON DUPLICATE KEY UPDATE
				synced_term_id = IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid), VALUES(synced_term_id), synced_term_id),
				remote_name = IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid) AND VALUES(remote_name) = '', remote_name, IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid), VALUES(remote_name), remote_name)),
				remote_slug = IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid) AND VALUES(remote_slug) = '', remote_slug, IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid), VALUES(remote_slug), remote_slug)),
				remote_url = IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid) AND VALUES(remote_url) = '', remote_url, IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid), VALUES(remote_url), remote_url)),
				parent_remote_guid = IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid) AND VALUES(parent_remote_guid) = '', parent_remote_guid, IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid), VALUES(parent_remote_guid), parent_remote_guid)),
				updated_at = IF(connection_id=VALUES(connection_id) AND remote_guid=VALUES(remote_guid) AND VALUES(updated_at) > updated_at, VALUES(updated_at), updated_at)";

		$updated = $wpdb->query(
			$wpdb->prepare(
				$query, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query structure is static and only values are variable.
				$connection_id,
				$guid,
				$synced_term_id,
				$remote_name,
				$remote_slug,
				$remote_url,
				$parent_remote_guid,
				$now,
				$now
			)
		);

		if ( false === $updated ) {
			return false;
		}

		$expected = array(
			'remote_guid'    => $guid,
			'synced_term_id' => $synced_term_id,
		);
		if ( '' !== $remote_name ) {
			$expected['remote_name'] = $remote_name;
		}
		if ( '' !== $remote_slug ) {
			$expected['remote_slug'] = $remote_slug;
		}
		if ( '' !== $remote_url ) {
			$expected['remote_url'] = $remote_url;
		}
		if ( '' !== $parent_remote_guid ) {
			$expected['parent_remote_guid'] = $parent_remote_guid;
		}

		$success = $this->verify_mapping_row( $guid, $expected );
		if ( $success ) {
			$this->term_lookup_cache[ $connection_id . '|synced_term_id|' . $guid ] = $synced_term_id;
		}
		return $success;
	}

	/**
	 * Update manual mapping. 0 clears manual mapping and keeps synced fallback.
	 *
	 * @param string $guid Remote GUID.
	 * @param int    $term_id Local Woo product_cat term ID.
	 * @return bool
	 */
	public function update_manual_mapping( $guid, $term_id ) {
		global $wpdb;
		$connection_id = $this->connection_id();

		$guid    = sanitize_text_field( (string) $guid );
		$term_id = absint( $term_id );

		if ( $connection_id <= 0 || '' === $guid || ! self::table_exists() ) {
			return false;
		}

		/* A mapping to a term that does not exist (deleted meanwhile, or unreadable)
		 * is a failed save, never a silent "clear the existing mapping". */
		if ( $term_id > 0 && ! $this->term_exists( $term_id ) ) {
			return false;
		}

		if ( ! $this->ensure_writable() ) {
			return false;
		}

		$now   = current_time( 'mysql', true );
		$table = self::table_name();

		/* One atomic upsert (was SELECT then INSERT: two concurrent saves of a new GUID
		 * raced into a duplicate-key failure). Synced ownership and metadata are kept. */
		$success = false !== $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table}
					(connection_id, remote_guid, manual_term_id, synced_term_id, remote_name, remote_slug, remote_url, parent_remote_guid, created_at, updated_at)
					VALUES (%d, %s, %d, 0, '', '', '', '', %s, %s)
					ON DUPLICATE KEY UPDATE manual_term_id = VALUES(manual_term_id), updated_at = VALUES(updated_at)",
				$connection_id,
				$guid,
				$term_id,
				$now,
				$now
			)
		);

		if ( $success ) {
			$success = $this->verify_mapping_row(
				$guid,
				array(
					'manual_term_id' => $term_id,
				)
			);
		}
		if ( $success ) {
			$this->term_lookup_cache[ $connection_id . '|manual_term_id|' . $guid ] = $term_id;
			if ( $term_id > 0 ) {
				self::resolve_problem( self::PROBLEM_UNMAPPED, $guid );
				self::resolve_problem( self::PROBLEM_MANUAL_TERM_MISSING, $guid );
				self::resolve_problem( self::PROBLEM_MANUAL_TERM_REMOVED, $guid );
			}
		}
		return $success;
	}

	/**
	 * Verify a category-map write by reading the canonical row back from MySQL.
	 *
	 * A successful wpdb write call only proves that MySQL accepted the statement;
	 * it does not prove that the row now contains the identity/mapping state this
	 * request intends to advertise to product assignment and admin mapping code.
	 *
	 * @param string $guid Remote category GUID.
	 * @param array  $expected Expected persisted columns (subset is allowed).
	 * @return bool
	 */
	private function verify_mapping_row( $guid, $expected ) {
		global $wpdb;
		$connection_id = $this->connection_id();

		$guid = sanitize_text_field( (string) $guid );
		if ( $connection_id <= 0 || '' === $guid || ! is_array( $expected ) || empty( $expected ) || ! self::table_exists() ) {
			return false;
		}

		$allowed = array(
			'remote_guid',
			'manual_term_id',
			'synced_term_id',
			'remote_name',
			'remote_slug',
			'remote_url',
			'parent_remote_guid',
		);
		$columns = array_values( array_intersect( array_keys( $expected ), $allowed ) );
		if ( empty( $columns ) ) {
			return false;
		}

		$select_columns = array_unique( array_merge( array( 'connection_id', 'remote_guid' ), $columns ) );
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT ' . implode( ', ', $select_columns ) . ' FROM ' . self::table_name() . ' WHERE connection_id=%d AND remote_guid = %s LIMIT 1',
				$connection_id,
				$guid
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) || absint( $row['connection_id'] ?? 0 ) !== $connection_id || ! isset( $row['remote_guid'] ) || $guid !== (string) $row['remote_guid'] ) {
			return false;
		}

		foreach ( $columns as $column ) {
			if ( ! array_key_exists( $column, $row ) ) {
				return false;
			}
			if ( in_array( $column, array( 'manual_term_id', 'synced_term_id' ), true ) ) {
				if ( absint( $row[ $column ] ) !== absint( $expected[ $column ] ) ) {
					return false;
				}
			} elseif ( (string) $row[ $column ] !== (string) $expected[ $column ] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Retire synced ownership for remote categories absent from one complete
	 * authoritative snapshot. Manual mappings are preserved. Local terms are not
	 * deleted; they are marked retired so historical/customer taxonomy state is
	 * never destructively removed by snapshot absence alone.
	 *
	 * @param array $present_guids Remote GUIDs present in the complete snapshot.
	 * @return array
	 */
	public function retire_absent_remote_categories( $present_guids ) {
		global $wpdb;
		$connection_id = $this->connection_id();
		if ( $connection_id <= 0 || ! self::table_exists() ) { return array( 'retired' => 0, 'failed' => 0 ); }
		$present = array();
		foreach ( is_array( $present_guids ) ? $present_guids : array() as $guid ) {
			$guid = sanitize_text_field( (string) $guid );
			if ( '' !== $guid ) { $present[ $guid ] = true; }
		}
		$table = self::table_name();
		$wpdb->last_error = '';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, remote_guid, manual_term_id, synced_term_id FROM {$table} WHERE connection_id=%d AND synced_term_id > 0 ORDER BY id ASC", $connection_id ), ARRAY_A );
		if ( '' !== trim( (string) $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array( 'retired' => 0, 'failed' => 1, 'readFailed' => true );
		}
		$retired = 0; $failed = 0;
		foreach ( $rows as $row ) {
			$guid = sanitize_text_field( (string) ( $row['remote_guid'] ?? '' ) );
			if ( '' === $guid || isset( $present[ $guid ] ) ) { continue; }
			$term_id = absint( $row['synced_term_id'] ?? 0 );
			if ( $term_id <= 0 ) { continue; }
			/* Compare-and-clear: an overlapping ProductUpdated may already have
			 * re-established a newer synced term for this exact map row. Never erase it
			 * using an outdated SELECT result. */
			$updated = $wpdb->update(
				$table,
				array( 'synced_term_id' => 0, 'updated_at' => current_time( 'mysql', true ) ),
				array( 'connection_id' => $connection_id, 'id' => absint( $row['id'] ), 'synced_term_id' => $term_id ),
				array( '%d', '%s' ),
				array( '%d', '%d', '%d' )
			);
			if ( false === $updated ) { $failed++; continue; }
			if ( 1 !== absint( $updated ) ) { continue; }

			/* Never mark a term retired when any Connection currently owns it.
			 * Marking happens AFTER the successful CAS, not before it, to avoid
			 * retiring a row whose concurrent upsert won the comparison. */
			if ( $this->term_exists( $term_id ) ) {
				$wpdb->last_error = '';
				$live_owner = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE synced_term_id=%d LIMIT 1", $term_id ) );
				if ( '' !== trim( (string) $wpdb->last_error ) ) { $failed++; continue; }
				if ( ! $live_owner ) {
					$current_guid = sanitize_text_field( (string) get_term_meta( $term_id, 'category_guid', true ) );
					if ( '' !== $current_guid && hash_equals( $guid, $current_guid ) ) {
						if ( '1' !== (string) get_term_meta( $term_id, 'mobo_category_retired', true ) ) {
							update_term_meta( $term_id, 'mobo_category_retired', '1' );
							if ( '1' !== (string) get_term_meta( $term_id, 'mobo_category_retired', true ) ) { $failed++; continue; }
						}
						/* Close the marker-vs-reappearance window: if a concurrent
						 * ProductUpdated reactivated the term after our first owner read,
						 * the retired marker must not hide its newly committed map row. */
						$wpdb->last_error = '';
						$reactivated = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE synced_term_id=%d LIMIT 1", $term_id ) );
						if ( '' !== trim( (string) $wpdb->last_error ) ) { $failed++; continue; }
						if ( $reactivated ) {
							update_term_meta( $term_id, 'mobo_category_retired', '0' );
							if ( '0' !== (string) get_term_meta( $term_id, 'mobo_category_retired', true ) ) { $failed++; continue; }
						}
					}
				}
			}

			$this->term_lookup_cache[ $connection_id . '|synced_term_id|' . $guid ] = 0;
			$retired++;
		}
		return array( 'retired' => $retired, 'failed' => $failed );
	}

	/**
	 * List mappings for admin UI.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public function list_mappings( $limit = 500 ) {
		global $wpdb;
		$connection_id = $this->connection_id();

		$limit = max( 1, min( 2000, absint( $limit ) ) );

		if ( ! self::table_exists() ) {
			return array();
		}

		$table = self::table_name();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE connection_id=%d ORDER BY remote_name ASC, id ASC LIMIT %d",
				$connection_id,
				$limit
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		foreach ( $rows as $index => $row ) {
			$manual_id = absint( isset( $row['manual_term_id'] ) ? $row['manual_term_id'] : 0 );
			$synced_id = absint( isset( $row['synced_term_id'] ) ? $row['synced_term_id'] : 0 );

			$rows[ $index ]['manual_term_name'] = $manual_id > 0 ? $this->get_term_name( $manual_id ) : '';
			$rows[ $index ]['synced_term_name'] = $synced_id > 0 ? $this->get_term_name( $synced_id ) : '';
		}

		return $rows;
	}

	/**
	 * Seed one legacy category mapping without overwriting an existing canonical row.
	 *
	 * Legacy term meta is bootstrap evidence only. It must not elect a canonical term
	 * when the same remote GUID exists on more than one product_cat term, and it must
	 * never overwrite a row already established by normal sync or manual mapping.
	 * INSERT IGNORE closes the race with a concurrent category-sync writer: whichever
	 * writer establishes the unique remote_guid first wins, and this legacy path never
	 * rewrites that winner afterwards.
	 *
	 * @param string $guid Remote category GUID.
	 * @param int    $term_id Local product_cat term ID.
	 * @return bool True when safely inserted, preserved, or intentionally skipped.
	 */
	private function seed_legacy_category_if_safe( $guid, $term_id ) {
		global $wpdb;
		$connection_id = $this->connection_id();

		$guid    = sanitize_text_field( (string) $guid );
		$term_id = absint( $term_id );
		if ( $connection_id <= 0 || ! $this->is_default_connection() || '' === $guid || $term_id <= 0 || ! self::table_exists() || ! $this->ensure_writable() ) {
			return false;
		}

		$term = get_term( $term_id, 'product_cat' );
		if ( ! $term instanceof WP_Term || is_wp_error( $term ) ) {
			return true;
		}

		$current_guid = sanitize_text_field( (string) get_term_meta( $term_id, 'category_guid', true ) );
		if ( '' === $current_guid || ! hash_equals( $guid, $current_guid ) ) {
			return true;
		}

		$table = self::table_name();

		/* Existing rows are durable/current evidence and are preserved exactly. */
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, manual_term_id, synced_term_id FROM {$table} WHERE connection_id=%d AND remote_guid = %s LIMIT 1",
				$connection_id,
				$guid
			),
			ARRAY_A
		);
		if ( is_array( $existing ) ) {
			return true;
		}

		$live_count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT t.term_id)
				FROM {$wpdb->terms} t
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = 'product_cat'
				INNER JOIN {$wpdb->termmeta} gm ON gm.term_id = t.term_id AND gm.meta_key = 'category_guid'
				WHERE gm.meta_value = %s",
				$guid
			)
		);
		if ( null === $live_count ) {
			return false;
		}

		/* Ambiguous legacy identity is intentionally skipped; Repair/sync owns election. */
		if ( 1 !== absint( $live_count ) ) {
			return true;
		}

		$remote_name        = sanitize_text_field( (string) $term->name );
		$remote_url         = Mobo_Core_Product_Exclusions::sanitize_source_url( get_term_meta( $term_id, 'mobo_category_url', true ) );
		$remote_slug        = sanitize_title( $this->slug_from_url( $remote_url ) );
		$parent_remote_guid = sanitize_text_field( (string) get_term_meta( $term_id, 'mobo_parent_category_guid', true ) );
		$now                = current_time( 'mysql', true );

		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table}
				(connection_id, remote_guid, manual_term_id, synced_term_id, remote_name, remote_slug, remote_url, parent_remote_guid, created_at, updated_at)
				VALUES (%d, %s, 0, %d, %s, %s, %s, %s, %s, %s)",
				$connection_id,
				$guid,
				$term_id,
				$remote_name,
				$remote_slug,
				$remote_url,
				$parent_remote_guid,
				$now,
				$now
			)
		);
		if ( false === $inserted ) {
			return false;
		}

		$persisted = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT manual_term_id, synced_term_id, remote_name, remote_slug, remote_url, parent_remote_guid FROM {$table} WHERE connection_id=%d AND remote_guid = %s LIMIT 1",
				$connection_id,
				$guid
			),
			ARRAY_A
		);
		if ( ! is_array( $persisted ) ) {
			return false;
		}

		/* If our INSERT won, require exact read-back. Concurrent winners are preserved. */
		if ( absint( $inserted ) > 0
			&& ( 0 !== absint( $persisted['manual_term_id'] ?? 0 )
				|| $term_id !== absint( $persisted['synced_term_id'] ?? 0 )
				|| $remote_name !== (string) ( $persisted['remote_name'] ?? '' )
				|| $remote_slug !== (string) ( $persisted['remote_slug'] ?? '' )
				|| $remote_url !== (string) ( $persisted['remote_url'] ?? '' )
				|| $parent_remote_guid !== (string) ( $persisted['parent_remote_guid'] ?? '' ) ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Seed map from legacy term meta category_guid.
	 *
	 * @param int $limit Max rows.
	 * @return array
	 */
	public function seed_from_legacy_term_meta( $limit = 500 ) {
		global $wpdb;

		$limit = max( 50, min( 2000, absint( $limit ) ) );

		if ( ! $this->is_default_connection() || ! self::table_exists() ) {
			return array( 'categories' => 0 );
		}

		$cursor = absint( get_option( 'mobo_core_category_map_cursor', 0 ) );

		$sql = $wpdb->prepare(
			"SELECT t.term_id, t.name, t.slug, guid_meta.meta_value AS remote_guid,
				url_meta.meta_value AS remote_url,
				parent_meta.meta_value AS parent_remote_guid
			FROM {$wpdb->terms} t
			INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = 'product_cat'
			INNER JOIN {$wpdb->termmeta} guid_meta ON guid_meta.term_id = t.term_id AND guid_meta.meta_key = 'category_guid'
			LEFT JOIN {$wpdb->termmeta} url_meta ON url_meta.term_id = t.term_id AND url_meta.meta_key = 'mobo_category_url'
			LEFT JOIN {$wpdb->termmeta} parent_meta ON parent_meta.term_id = t.term_id AND parent_meta.meta_key = 'mobo_parent_category_guid'
			WHERE t.term_id > %d
			AND guid_meta.meta_value <> ''
			ORDER BY t.term_id ASC
			LIMIT %d",
			$cursor,
			$limit
		);

		$query_result = $wpdb->query( $sql );
		if ( false === $query_result ) {
			return array(
				'categories' => 0,
				'stalled'    => true,
				'error'      => 'Category Map legacy seed database read failed; cursor and completion remain retryable.',
				'cursor'     => $cursor,
			);
		}

		if ( ! is_array( $wpdb->last_result ) ) {
			return array(
				'categories' => 0,
				'stalled'    => true,
				'error'      => 'Category Map legacy seed result could not be read; cursor and completion remain retryable.',
				'cursor'     => $cursor,
			);
		}

		$rows = array();
		foreach ( $wpdb->last_result as $row ) {
			if ( is_object( $row ) ) {
				$rows[] = get_object_vars( $row );
			} elseif ( is_array( $row ) ) {
				$rows[] = $row;
			}
		}

		if ( empty( $rows ) ) {
			update_option( 'mobo_core_category_map_seed_completed_at', time(), false );
			return array(
				'categories' => 0,
				'stalled'    => false,
				'error'      => '',
				'cursor'     => $cursor,
			);
		}

		$count   = 0;
		$last    = $cursor;
		$stalled = false;
		$error   = '';

		foreach ( $rows as $row ) {
			$term_id = absint( $row['term_id'] );
			$guid    = sanitize_text_field( (string) $row['remote_guid'] );

			if ( $term_id <= 0 || '' === $guid ) {
				$last = max( $last, $term_id );
				continue;
			}

			if ( ! $this->seed_legacy_category_if_safe( $guid, $term_id ) ) {
				$stalled = true;
				$error   = 'Category Map legacy seed stalled because safe bootstrap persistence could not be proven.';
				break;
			}

			$count++;
			$last = max( $last, $term_id );
		}

		update_option( 'mobo_core_category_map_cursor', $last, false );

		return array(
			'categories' => $count,
			'stalled'    => $stalled,
			'error'      => $error,
			'cursor'     => $last,
		);
	}


	/**
	 * Get term ID by GUID identifiers and validate existence.
	 *
	 * GUID is the only valid remote identity. URL/path/slug are stored only for
	 * display and diagnostics; they must never be used to match a category.
	 *
	 * @param array  $identifiers Candidate identifiers.
	 * @param string $column manual_term_id or synced_term_id.
	 * @param bool   $clear_stale Clear stale manual mapping.
	 * @return int
	 */
	private function get_term_id_by_identifiers( $identifiers, $column, $clear_stale ) {
		$column = sanitize_key( (string) $column );

		if ( ! in_array( $column, array( 'manual_term_id', 'synced_term_id' ), true ) || ! self::table_exists() ) {
			return 0;
		}

		$normalized = $this->normalize_identifiers( $identifiers );

		if ( empty( $normalized['values'] ) ) {
			return 0;
		}

		foreach ( $normalized['values'] as $identifier ) {
			$term_id = $this->get_term_id_by_column( $identifier, $column, $clear_stale );
			if ( $term_id > 0 ) {
				return $term_id;
			}
		}

		return 0;
	}

	/**
	 * Validate a map row term ID and optionally clear stale mappings.
	 *
	 * Kept for backward compatibility with older code paths, but GUID-only
	 * matching above does not query URL/path/slug rows.
	 *
	 * @param mixed  $row Row.
	 * @param string $column Column name.
	 * @param bool   $clear_stale Clear stale values.
	 * @return int
	 */
	private function validate_identifier_row( $row, $column, $clear_stale ) {
		global $wpdb;

		if ( ! is_array( $row ) || empty( $row['term_id'] ) ) {
			return 0;
		}

		$term_id = absint( $row['term_id'] );

		if ( $term_id <= 0 ) {
			return 0;
		}

		if ( $this->term_exists( $term_id ) ) {
			return $term_id;
		}

		/* Manual mappings are cleared only by the delete_product_cat hook; synced ones
		 * only when the term is confirmed gone (never on a transient read failure). */
		if ( 'manual_term_id' === $column ) {
			$this->report_missing_manual_term( isset( $row['remote_guid'] ) ? (string) $row['remote_guid'] : '', $term_id );
			return 0;
		}

		if ( $clear_stale && ! empty( $row['id'] ) && $this->term_confirmed_missing( $term_id ) ) {
			$clear_result = $this->clear_stale_term_id_if_unchanged( absint( $row['id'] ), $column, $term_id );
			if ( 1 !== $clear_result ) {
				$current_term_id = $this->read_current_term_id_by_row( absint( $row['id'] ), $column );
				if ( $current_term_id > 0 && $this->term_exists( $current_term_id ) ) {
					return $current_term_id;
				}
			}
		}

		return 0;
	}

	/**
	 * Clear a stale term mapping only if the observed value is still unchanged.
	 *
	 * @param int    $row_id Map row ID.
	 * @param string $column manual_term_id or synced_term_id.
	 * @param int    $term_id Stale term ID observed by the lookup.
	 * @return int|false Number of updated rows, or false on SQL failure.
	 */
	private function clear_stale_term_id_if_unchanged( $row_id, $column, $term_id ) {
		global $wpdb;
		$connection_id = $this->connection_id();

		$row_id  = absint( $row_id );
		$column  = sanitize_key( (string) $column );
		$term_id = absint( $term_id );

		if ( $row_id <= 0 || $term_id <= 0 || ! in_array( $column, array( 'manual_term_id', 'synced_term_id' ), true ) || ! self::table_exists() ) {
			return false;
		}

		$table = self::table_name();
		$sql   = 'manual_term_id' === $column
			? "UPDATE {$table} SET manual_term_id = 0, updated_at = %s WHERE connection_id=%d AND id = %d AND manual_term_id = %d"
			: "UPDATE {$table} SET synced_term_id = 0, updated_at = %s WHERE connection_id=%d AND id = %d AND synced_term_id = %d";

		return $wpdb->query(
			$wpdb->prepare(
				$sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL is selected from two fixed internal statements above.
				current_time( 'mysql', true ),
				$connection_id,
				$row_id,
				$term_id
			)
		);
	}

	/**
	 * Re-read a term mapping after a compare-and-clear miss.
	 *
	 * @param int    $row_id Map row ID.
	 * @param string $column manual_term_id or synced_term_id.
	 * @return int
	 */
	private function read_current_term_id_by_row( $row_id, $column ) {
		global $wpdb;
		$connection_id = $this->connection_id();

		$row_id = absint( $row_id );
		$column = sanitize_key( (string) $column );

		if ( $row_id <= 0 || ! in_array( $column, array( 'manual_term_id', 'synced_term_id' ), true ) || ! self::table_exists() ) {
			return 0;
		}

		$table = self::table_name();
		$sql   = 'manual_term_id' === $column
			? "SELECT manual_term_id FROM {$table} WHERE connection_id=%d AND id = %d LIMIT 1"
			: "SELECT synced_term_id FROM {$table} WHERE connection_id=%d AND id = %d LIMIT 1";

		return absint(
			$wpdb->get_var(
				$wpdb->prepare( $sql, $connection_id, $row_id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL is selected from two fixed internal statements above.
			)
		);
	}

	/**
	 * Normalize GUID identifiers.
	 *
	 * URL/path/slug are intentionally ignored here. They are presentation or
	 * routing values, not durable identity keys.
	 *
	 * @param mixed $identifiers Identifiers.
	 * @return array
	 */
	private function normalize_identifiers( $identifiers ) {
		if ( ! is_array( $identifiers ) ) {
			$identifiers = array( $identifiers );
		}

		$values = array();

		foreach ( $identifiers as $identifier ) {
			$identifier = sanitize_text_field( (string) $identifier );
			$identifier = trim( $identifier );

			if ( '' === $identifier || ! $this->is_remote_guid_value( $identifier ) ) {
				continue;
			}

			$values[] = $identifier;
		}

		$values = array_values( array_unique( array_filter( $values ) ) );

		return array(
			'values' => $values,
			'slugs'  => array(),
		);
	}

	/**
	 * Check whether a value is usable as a remote GUID.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private function is_remote_guid_value( $value ) {
	return Mobo_Core_Remote_Identity_Policy::is_valid( $value );
}

	/**
	 * Get term ID by table column and validate existence.
	 *
	 * @param string $guid Remote category GUID.
	 * @param string $column Column name.
	 * @param bool   $clear_stale Clear stale value.
	 * @return int
	 */
	private function get_term_id_by_column( $guid, $column, $clear_stale ) {
		global $wpdb;
		$connection_id = $this->connection_id();

		$guid   = sanitize_text_field( (string) $guid );
		$column = sanitize_key( (string) $column );

		if ( '' === $guid || ! in_array( $column, array( 'manual_term_id', 'synced_term_id' ), true ) || ! self::table_exists() ) {
			return 0;
		}

		$cache_key = $connection_id . '|' . $column . '|' . $guid;
		if ( array_key_exists( $cache_key, $this->term_lookup_cache ) ) {
			return absint( $this->term_lookup_cache[ $cache_key ] );
		}

		$table = self::table_name();
		$sql   = 'manual_term_id' === $column
			? "SELECT id, manual_term_id AS term_id FROM {$table} WHERE connection_id=%d AND remote_guid = %s LIMIT 1"
			: "SELECT id, synced_term_id AS term_id FROM {$table} WHERE connection_id=%d AND remote_guid = %s LIMIT 1";
		$row   = $wpdb->get_row(
			$wpdb->prepare( $sql, $connection_id, $guid ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL is selected from two fixed internal statements above.
			ARRAY_A
		);

		if ( ! is_array( $row ) || empty( $row['term_id'] ) ) {
			return 0;
		}

		$term_id = absint( $row['term_id'] );

		if ( $term_id <= 0 ) {
			$this->term_lookup_cache[ $cache_key ] = 0;
			return 0;
		}

		if ( ! $this->term_exists( $term_id ) ) {
			/* F5: a manual mapping is never destroyed on read. A missing term (merchant
			 * deleted it, or get_term() failed transiently) only makes this lookup miss;
			 * a confirmed-missing term is reported, and the delete_product_cat hook is
			 * the only place that clears manual_term_id. */
			if ( 'manual_term_id' === $column ) {
				$this->report_missing_manual_term( $guid, $term_id );
				return 0;
			}
			if ( $clear_stale && $this->term_confirmed_missing( $term_id ) ) {
				$clear_result = $this->clear_stale_term_id_if_unchanged( absint( $row['id'] ), $column, $term_id );
				if ( 1 !== $clear_result ) {
					$current_term_id = $this->read_current_term_id_by_row( absint( $row['id'] ), $column );
					if ( $current_term_id > 0 && $this->term_exists( $current_term_id ) ) {
						$this->term_lookup_cache[ $cache_key ] = $current_term_id;
						return $current_term_id;
					}
				}
			}

			$this->term_lookup_cache[ $cache_key ] = 0;
			return 0;
		}

		$this->term_lookup_cache[ $cache_key ] = $term_id;
		return $term_id;
	}

	/**
	 * Report (never clear) a manual mapping whose term is confirmed gone.
	 *
	 * @param string $guid Source category GUID.
	 * @param int    $term_id Mapped term id.
	 * @return void
	 */
	private function report_missing_manual_term( $guid, $term_id ) {
		if ( '' === (string) $guid || ! $this->term_confirmed_missing( $term_id ) ) {
			return;
		}
		self::record_problem(
			self::PROBLEM_MANUAL_TERM_MISSING,
			(string) $guid,
			'دسته‌بندی ووکامرسی نگاشت‌شده برای این دسته منبع وجود ندارد؛ نگاشت را بررسی کنید',
			'Manual mapping points to product_cat term ' . absint( $term_id ) . ', which no longer exists. The mapping was kept; map the category again.',
			array( 'termId' => absint( $term_id ) )
		);
	}

	/**
	 * Check term exists as product_cat.
	 *
	 * @param int $term_id Term ID.
	 * @return bool
	 */
	private function term_exists( $term_id ) {
		$term_id = absint( $term_id );

		if ( $term_id <= 0 ) {
			return false;
		}
		if ( array_key_exists( $term_id, $this->term_exists_cache ) ) {
			return (bool) $this->term_exists_cache[ $term_id ];
		}

		$term = get_term( $term_id, 'product_cat' );
		$this->term_exists_cache[ $term_id ] = ( $term instanceof WP_Term && ! is_wp_error( $term ) );
		return (bool) $this->term_exists_cache[ $term_id ];
	}

	/**
	 * Get term name.
	 *
	 * @param int $term_id Term ID.
	 * @return string
	 */
	private function get_term_name( $term_id ) {
		$term = get_term( absint( $term_id ), 'product_cat' );

		if ( ! $term instanceof WP_Term || is_wp_error( $term ) ) {
			return '';
		}

		return $term->name;
	}

	/**
	 * Slug from remote URL/path.
	 *
	 * @param string $url URL/path.
	 * @return string
	 */
	private function slug_from_url( $url ) {
		$url = Mobo_Core_Product_Exclusions::sanitize_source_url( $url ); /* 10.34.84: keeps %XX octets */
		$url = trim( $url );

		if ( '' === $url ) {
			return '';
		}

		$path = wp_parse_url( $url, PHP_URL_PATH );

		if ( ! is_string( $path ) || '' === $path ) {
			$path = $url;
		}

		$path  = trim( $path, '/' );
		$parts = array_filter( explode( '/', $path ) );

		if ( empty( $parts ) ) {
			return '';
		}

		$last = end( $parts );

		return sanitize_title( $last );
	}
}
