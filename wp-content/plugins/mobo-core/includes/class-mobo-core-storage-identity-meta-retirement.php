<?php
/**
 * Terminal Product/Variation identity-postmeta retirement.
 *
 * 10.33.95 makes custom Product/Variant tables the sole runtime authority for
 * Mobo identity. Legacy identity postmeta is copied/proven before a redundant
 * durable fence is published, then physically removed in bounded batches after
 * a grace period. New identity mutations after the fence are written directly
 * to Custom Storage and can never recreate retired postmeta.
 *
 * Order-item identity snapshots and forensic/quarantine metadata are out of
 * scope. PHP 7.4 compatible.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
final class Mobo_Core_Storage_Identity_Meta_Retirement {
	const TARGET_VERSION = '10.33.95';
	const WORKER_NAME = 'storage_identity_meta_retirement_v1';
	const FENCE_VERSION = 1;
	const FENCE_OPTION = 'mobo_core_identity_meta_terminal_fence_v1';
	const PROOF_BATCH = 100;
	const CLEANUP_BATCH = 200;
	const GRACE_SECONDS = 120;

	/** @var bool|null */
	private static $fenced = null;

	/** Negative fence reads are reused this long per request (see is_fenced()). */
	const NEGATIVE_FENCE_TTL = 5;

	/** @var float microtime of the last negative (unfenced) state read; 0 = none. */
	private static $negative_fence_at = 0.0;

	/** @var float microtime of the last "fenced but not complete" read (is_physically_retired()); 0 = none. */
	private static $incomplete_at = 0.0;

	/** @var bool Request-local cache: terminal zero-residue was already proven. */
	private static $zero_residue_verified = false;

	/** @var array<int,int> Scoped authoritative-Legacy read bypass depth by Connection for migration snapshots only. */
	private static $legacy_read_bypass_depth = array();

	/** Bounded proof-batch snapshots; never durable and never authoritative beyond the current batch. */
	private static $proof_legacy_scope = array();
	private static $proof_legacy_rows = array();
	private static $proof_legacy_first = array();
	private static $proof_product_scope = array();
	private static $proof_product_rows = array();
	private static $proof_variant_scope = array();
	private static $proof_variant_rows = array();
	private static $proof_map_scope = array();
	private static $proof_map_rows = array();

	/** @return array<string,string> */
	public static function managed_keys() {
		return array(
			'product_guid' => 'product_guid',
			'variant_guid' => 'variant_guid',
			'mobo_variant_guid' => 'variant_guid',
			'_mobo_variant_guid' => 'variant_guid',
			'portal_product_id' => 'portal_product_id',
			'mobo_portal_product_id' => 'portal_product_id',
			'_mobo_portal_product_id' => 'portal_product_id',
			'PortalProductId' => 'portal_product_id',
			'portal_variant_id' => 'portal_variant_id',
			'mobo_portal_variant_id' => 'portal_variant_id',
			'_mobo_portal_variant_id' => 'portal_variant_id',
			'PortalVariantId' => 'portal_variant_id',
		);
	}

	/** @return bool */
	public static function key_applies_to_object( $object_id, $meta_key ) {
		$object_id = absint( $object_id );
		if ( $object_id <= 0 || ! isset( self::managed_keys()[ (string) $meta_key ] ) ) { return false; }
		return in_array( get_post_type( $object_id ), array( 'product', 'product_variation' ), true );
	}

	/** Active durable Connection for request-local bypass isolation. @return int */
	private static function connection_id() {
		return class_exists( 'Mobo_Core_Connection_Context' ) ? absint( Mobo_Core_Connection_Context::get_effective_connection_id() ) : 0;
	}

	/** Default Connection that owns installation-global Legacy identity. @return int */
	private static function default_connection_id() {
		if ( ! class_exists( 'Mobo_Core_Connection_Repository' ) ) { return 0; }
		$default = Mobo_Core_Connection_Repository::get_default();
		return is_array( $default ) ? absint( $default['id'] ?? 0 ) : 0;
	}

	/** Current Connection's authoritative-Legacy bypass depth. @return int */
	private static function legacy_read_bypass_depth() {
		$connection_id = self::connection_id();
		return isset( self::$legacy_read_bypass_depth[ $connection_id ] ) ? absint( self::$legacy_read_bypass_depth[ $connection_id ] ) : 0;
	}

	/** Enter a scoped authoritative-Legacy read bypass for Storage Bridge migration snapshots. @return void */
	public static function begin_legacy_read_bypass() {
		$connection_id = self::connection_id();
		self::$legacy_read_bypass_depth[ $connection_id ] = self::legacy_read_bypass_depth() + 1;
	}

	/** Leave one scoped authoritative-Legacy read bypass. @return void */
	public static function end_legacy_read_bypass() {
		$connection_id = self::connection_id();
		$depth = max( 0, self::legacy_read_bypass_depth() - 1 );
		if ( $depth > 0 ) { self::$legacy_read_bypass_depth[ $connection_id ] = $depth; }
		else { unset( self::$legacy_read_bypass_depth[ $connection_id ] ); }
	}

	/** Whether terminal identity read interception is temporarily bypassed for an authoritative Legacy snapshot. @return bool */
	public static function is_legacy_read_bypassed() { return self::legacy_read_bypass_depth() > 0; }

	/** @return bool */
	public static function is_fenced() {
		if ( true === self::$fenced ) { return false !== apply_filters( 'mobo_core_identity_meta_terminal_fence_active', true ); }
		$option_fence = self::FENCE_VERSION === absint( get_option( self::FENCE_OPTION, 0 ) );
		$version_fence = version_compare( (string) get_option( 'mobo_core_db_version', '0' ), self::TARGET_VERSION, '>=' );
		if ( $option_fence || $version_fence ) {
			self::$fenced = true;
			return false !== apply_filters( 'mobo_core_identity_meta_terminal_fence_active', true );
		}
		/* Runtime-30s: before the fence every meta read asked this and re-read the
		 * runtime row (the most frequent query in the 30 s timeouts). Reuse a negative
		 * answer for NEGATIVE_FENCE_TTL seconds; persist_state()/reset_request_cache()
		 * invalidate it and read errors are never cached. */
		$negative_now = microtime( true );
		if ( self::negative_fence_fresh( self::$negative_fence_at, $negative_now ) ) {
			return false;
		}
		$state = self::load_state();
		$active = ! empty( $state['fenceActive'] ) && self::FENCE_VERSION === absint( isset( $state['fenceVersion'] ) ? $state['fenceVersion'] : 0 );
		if ( $active ) {
			self::$fenced = true;
			update_option( self::FENCE_OPTION, self::FENCE_VERSION, false );
		}
		if ( ! $active && empty( $state['__stateLoadError'] ) ) {
			self::$negative_fence_at = $negative_now;
		}
		return $active && false !== apply_filters( 'mobo_core_identity_meta_terminal_fence_active', true );
	}


	/**
	 * Whether runtime identity lookups must use Connection-owned custom storage.
	 *
	 * Multi-Connection cannot safely fall back to global wp_postmeta because two
	 * Sources may legitimately reuse the same remote GUID. This predicate is
	 * intentionally broader than the irreversible retirement fence: it changes
	 * lookup authority only, not whether legacy meta is physically writable/readable
	 * for rollback or migration purposes.
	 *
	 * @return bool
	 */
	public static function must_use_custom_reads() {
		if ( self::is_fenced() ) {
			return true;
		}
		if ( ! class_exists( 'Mobo_Core_Connection_Repository' ) || ! Mobo_Core_Connection_Repository::table_exists() ) {
			return false;
		}

		/* Legacy identity postmeta predates durable Connection ownership and may be
		 * consulted only by the enabled Default Connection. A non-Default explicit
		 * owner must use Connection-scoped Custom Storage even when it is the only
		 * enabled Connection (for example after Default is disabled). */
		if ( class_exists( 'Mobo_Core_Connection_Context' ) ) {
			$connection_id = absint( Mobo_Core_Connection_Context::get_effective_connection_id() );
			$row = $connection_id > 0 ? Mobo_Core_Connection_Repository::get_by_id( $connection_id ) : null;
			if ( ! is_array( $row ) || empty( $row['is_enabled'] ) || empty( $row['is_default'] ) ) {
				return true;
			}
		}

		/* Even Default must avoid global GUID/postmeta lookup once another Source is
		 * enabled because provider identities may legitimately collide. */
		return Mobo_Core_Connection_Repository::count_enabled() > 1;
	}

	/** @return void */
	/**
	 * Pure (unit tested): may a negative fence read from $cached_at be reused at $now?
	 *
	 * @param float $cached_at microtime of the negative read (0 = none).
	 * @param float $now       microtime.
	 * @return bool
	 */
	public static function negative_fence_fresh( $cached_at, $now ) {
		$cached_at = (float) $cached_at;
		$age       = (float) $now - $cached_at;
		return $cached_at > 0 && $age >= 0 && $age < self::NEGATIVE_FENCE_TTL;
	}

	public static function reset_request_cache() { self::$negative_fence_at = 0.0; self::$incomplete_at = 0.0; self::$fenced = null; self::$zero_residue_verified = false; self::$legacy_read_bypass_depth = array(); self::reset_proof_batch_cache(); }


	/** @return int */
	private static function proof_batch_size() { return class_exists( 'Mobo_Core_Migration' ) && Mobo_Core_Migration::is_accelerated_context() ? 500 : self::PROOF_BATCH; }
	/** @return int */
	private static function cleanup_batch_size() { return class_exists( 'Mobo_Core_Migration' ) && Mobo_Core_Migration::is_accelerated_context() ? 2000 : self::CLEANUP_BATCH; }

	/** @return array */
	public static function get_status() {
		$state = self::load_state();
		unset( $state['__persistedStateJson'], $state['__stateLoadError'] );
		$state['workerName'] = self::WORKER_NAME;
		$state['targetVersion'] = self::TARGET_VERSION;
		$state['fenced'] = self::is_fenced();
		$state['managedKeys'] = array_keys( self::managed_keys() );
		$state['scope'] = 'product/product_variation identity postmeta only; order-item snapshots retained';
		return $state;
	}

	/** @return bool */
	public static function run_migration_step() {
		if ( class_exists( 'Mobo_Core_Migration' ) && ! Mobo_Core_Migration::accelerated_slice_lock_is_valid() ) { return false; }
		if ( ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready() || (string) get_option( Mobo_Core_Storage_Schema::VERSION_OPTION, '' ) !== Mobo_Core_Storage_Schema::VERSION ) { return false; }
		if ( ! class_exists( 'Mobo_Core_Storage_Operational_Meta_Retirement' ) || ! Mobo_Core_Storage_Operational_Meta_Retirement::is_physically_retired() ) { return false; }
		if ( ! class_exists( 'Mobo_Core_Product_Map' ) || ! Mobo_Core_Product_Map::table_exists() || absint( get_option( 'mobo_core_product_map_seed_completed_at', 0 ) ) <= 0 ) { return false; }

		$state = self::load_state();
		if ( ! empty( $state['__stateLoadError'] ) ) { return false; }
		if ( self::is_fenced() && empty( $state['fenceActive'] ) ) {
			$state['fenceActive'] = true; $state['fenceVersion'] = self::FENCE_VERSION; $state['fenceActivatedAt'] = time(); $state['status'] = 'fence-state-recovered'; $state['lastError'] = '';
			if ( ! self::persist_state( $state ) ) { return false; }
		}
		if ( ! empty( $state['complete'] ) ) {
			$late_residue=self::has_physical_residue();if(null===$late_residue){return false;}if(!$late_residue){self::$zero_residue_verified=true;return true;}
			$state['complete']=false;$state['status']='late-residue-recovery';$state['physicalResidue']=null;$state['lastError']='';
			if(!self::persist_state($state)){return false;}$state=self::load_state();if(!empty($state['__stateLoadError'])){return false;}
		}

		if ( empty( $state['fenceActive'] ) ) {
			/* Identity postmeta is installation-global physical state; an unscoped
			 * proof could combine identities from independent Sources.
			 * 10.34.77 hardening: additional Connections no longer block the Default
			 * Connection's retirement. Objects durably owned by another Connection are
			 * excluded from proof/cleanup (foreign_exclusion_sql), which is sound once
			 * the ownership migration has attributed every row; wait for that proof. */
			if ( class_exists( 'Mobo_Core_Migration_Quarantine' ) && ! Mobo_Core_Migration_Quarantine::retirement_topology_allowed() ) {
				$state['status'] = 'waiting-connection-ownership';
				$state['blockers'] = array( 'multi_connection_ownership_pending' => 1 );
				$state['lastError'] = '';
				self::persist_state( $state );
				return false;
			}
			/* Duplicate products sharing one GUID: point Custom Storage and the
			 * Product Map at the canonical product BEFORE the per-object proof, so
			 * the walk order (ascending ID) can never make a copy the owner. Once. */
			if ( empty( $state['canonicalized'] ) && 0 === absint( $state['proofCursor'] ?? 0 ) ) {
				$canon = self::canonicalize_duplicate_groups();
				$state = self::load_state();
				if ( ! empty( $state['__stateLoadError'] ) ) { return false; }
				$state['canonicalGroups'] = absint( $state['canonicalGroups'] ?? 0 ) + absint( $canon['groups'] ); $state['canonicalRepointed'] = absint( $state['canonicalRepointed'] ?? 0 ) + absint( $canon['repointed'] );
				/* Audit L2: bounded passes with a GUID cursor; done only after the last page. */
				if ( empty( $canon['complete'] ) ) {
					$state['status'] = 'canonicalizing'; $state['lastError'] = '';
					self::persist_state( $state );
					return false;
				}
				delete_option( self::CANONICAL_CURSOR_OPTION );
				$state['canonicalized'] = true;
				$state['status'] = 'canonicalized'; $state['lastError'] = '';
				self::persist_state( $state );
				return false;
			}
			$proof = self::advance_exact_proof( $state );
			if ( ! $proof['complete'] ) { return false; }
			/* Collapse exact duplicates / mark unresolvable objects in bounded passes. */
			$normalized = self::normalize_global_blockers();
			if ( ! empty( $normalized['progress'] ) ) {
				$state = self::load_state(); $state['status'] = 'normalizing'; $state['lastError'] = ''; $state['blockers'] = array();
				$state['dedupedGroups'] = absint( $state['dedupedGroups'] ?? 0 ) + absint( $normalized['deduped'] ?? 0 );
				$state['dedupedRows'] = absint( $state['dedupedRows'] ?? 0 ) + absint( $normalized['rowsRemoved'] ?? 0 );
				$state['markedObjects'] = absint( $state['markedObjects'] ?? 0 ) + absint( $normalized['marked'] ?? 0 );
				self::persist_state( $state );
				return false;
			}
			$blockers = ! empty( $normalized['blockers'] ) ? $normalized['blockers'] : self::global_blockers();
			if ( ! empty( $blockers ) ) {
				$state = self::load_state(); $state['status'] = 'blocked'; $state['blockers'] = $blockers; $state['lastError'] = sanitize_key( (string) key( $blockers ) ); self::persist_state( $state ); return false;
			}
			/* Audit #85: objects modified since the proof started (behind the cursor)
			 * are re-checked; a mismatch is marked, never deleted unproven. */
			$mod_state = self::load_state();
			if ( ! empty( $mod_state['__stateLoadError'] ) ) { return false; }
			$mod_done = self::reprobe_modified_since_proof( $mod_state );
			self::persist_state( $mod_state );
			if ( true !== $mod_done ) { return false; }
			/* Batch G U4: rows written after the last proof page (normalization can take
			 * several requests) are proven before the fence, not deleted unproven. */
			$final_proof = self::advance_exact_proof( self::load_state() );
			if ( empty( $final_proof['complete'] ) ) { return false; }
			self::activate_fence();
			return false;
		}

		$fenced_at = absint( isset( $state['fenceActivatedAt'] ) ? $state['fenceActivatedAt'] : 0 );
		if ( $fenced_at <= 0 ) { self::record_state_error( $state, 'fence_timestamp_missing', 'blocked' ); return false; }
		if ( time() < $fenced_at + self::GRACE_SECONDS ) {
			$state['status'] = 'fenced-grace'; $state['graceRemainingSeconds'] = max( 0, $fenced_at + self::GRACE_SECONDS - time() ); self::persist_state( $state ); return false;
		}
		$cleaned = self::cleanup_one_batch( absint( $state['cleanupCursor'] ?? 0 ) );
		if ( false === $cleaned ) { self::record_state_error( self::load_state(), 'physical_cleanup_failed', 'cleanup-error' ); return false; }
		if ( absint( $cleaned['deleted'] ?? 0 ) > 0 ) {
			$state = self::load_state(); $state['status'] = 'physical-cleanup'; $state['graceRemainingSeconds'] = 0; $state['cleanedRows'] = absint( isset( $state['cleanedRows'] ) ? $state['cleanedRows'] : 0 ) + absint( $cleaned['deleted'] ); $state['cleanupCursor'] = max( absint( $state['cleanupCursor'] ?? 0 ), absint( $cleaned['cursor'] ?? 0 ) ); if ( ! self::persist_state( $state ) ) { return false; } return false;
		}
		$residue = self::physical_residue_count();
		if ( null === $residue || $residue > 0 ) { $state=self::load_state();$state['status']='residue-proof-failed';$state['physicalResidue']=null===$residue?-1:$residue;if($residue>0){$state['cleanupCursor']=0;}self::persist_state($state);return false; }
		$state=self::load_state();$state['status']='physical-retirement-complete';$state['graceRemainingSeconds']=0;$state['complete']=true;$state['completedAt']=time();$state['physicalResidue']=0;$state['lastError']='';if(!self::persist_state($state,true)){return false;}self::$zero_residue_verified=true;return true;
	}

	/** get_post_metadata filter. @return mixed */
	public static function filter_read( $check, $object_id, $meta_key, $single = false ) {
		if ( self::is_legacy_read_bypassed() || null !== $check || ! self::is_fenced() || ! self::key_applies_to_object( $object_id, $meta_key ) ) { return $check; }
		$current = self::terminal_current( $object_id, $meta_key );
		if ( empty( $current['present'] ) ) { return $single ? '' : array(); }
		/* Return a one-item array for present single values. get_metadata_raw()
		 * unwraps it, while metadata_exists() sees a truthy array even for valid
		 * false-y values such as '', '0' or false. */
		return array( $current['value'] );
	}

	/** pre_add_post_metadata filter. @return mixed */
	public static function filter_add( $check, $object_id, $meta_key, $meta_value, $unique = false ) {
		unset( $unique );
		if ( null !== $check || ! self::is_fenced() || ! self::key_applies_to_object( $object_id, $meta_key ) ) { return $check; }
		$current = self::terminal_current( $object_id, $meta_key );
		if ( ! empty( $current['present'] ) ) { return false; }
		return self::terminal_set( $object_id, $meta_key, $meta_value );
	}

	/** pre_update_post_metadata filter. @return mixed */
	public static function filter_update( $check, $object_id, $meta_key, $meta_value, $prev_value = '' ) {
		if ( null !== $check || ! self::is_fenced() || ! self::key_applies_to_object( $object_id, $meta_key ) ) { return $check; }
		$current = self::terminal_current( $object_id, $meta_key );
		if ( '' !== (string) $prev_value && ( ! $current['present'] || (string) $current['value'] !== (string) $prev_value ) ) { return false; }
		return self::terminal_set( $object_id, $meta_key, $meta_value );
	}

	/** pre_delete_post_metadata filter. @return mixed */
	public static function filter_delete( $check, $object_id, $meta_key, $meta_value = '', $delete_all = false ) {
		if ( null !== $check || ! self::is_fenced() ) { return $check; }
		if ( $delete_all && isset( self::managed_keys()[ (string) $meta_key ] ) ) { return false; }
		if ( ! self::key_applies_to_object( $object_id, $meta_key ) ) { return $check; }
		$current = self::terminal_current( $object_id, $meta_key );
		if ( '' !== (string) $meta_value && ( ! $current['present'] || (string) $current['value'] !== (string) $meta_value ) ) { return false; }
		$type = get_post_type( $object_id ); $family = self::managed_keys()[ (string) $meta_key ];
		if ( 'product' === $type && in_array( $family, array( 'variant_guid','portal_variant_id' ), true ) ) {
			$repo = new Mobo_Core_Product_State_Repository();
			return 'variant_guid' === $family ? $repo->terminal_set_simple_identity( $object_id, '', null ) : $repo->terminal_set_simple_identity( $object_id, null, 0 );
		}
		if ( 'trash' === get_post_status( $object_id ) ) {
			/* Trashed Product identity is retained in Custom Storage for Repair recovery. */
			return 'product_variation' === $type ? ( new Mobo_Core_Variant_State_Repository() )->delete_by_woo_id( $object_id ) : false;
		}
		/* Core ownership identity on a live object is never generically deletable. */
		return false;
	}

	/** @return array{present:bool,value:mixed} */
	private static function terminal_current( $object_id, $meta_key ) {
		$object_id=absint($object_id);$meta_key=(string)$meta_key;$family=self::managed_keys()[$meta_key]??'';$type=get_post_type($object_id);
		if('product'===$type){$row=(new Mobo_Core_Product_State_Repository())->get_by_woo_product_id($object_id);if(!is_array($row)){return array('present'=>false,'value'=>'');}
			if('product_guid'===$family){$v=sanitize_text_field((string)($row['product_guid']??''));return array('present'=>Mobo_Core_Remote_Identity_Policy::is_valid($v),'value'=>$v);}
			if('portal_product_id'===$family){$v=absint($row['portal_product_id']??0);return array('present'=>$v>0,'value'=>$v);}
			if('variant_guid'===$family){$v=sanitize_text_field((string)($row['simple_variant_guid']??''));return array('present'=>Mobo_Core_Remote_Identity_Policy::is_valid($v),'value'=>$v);}
			$v=absint($row['simple_portal_variant_id']??0);return array('present'=>$v>0,'value'=>$v);
		}
		if('product_variation'===$type){$vrow=(new Mobo_Core_Variant_State_Repository())->get_by_woo_variation_id($object_id);
			/* A Mobo parent does not own every merchant-created child. Project parent
			 * identity only for a Variation bound in this Connection's Custom Storage. */
			if(!is_array($vrow)){return array('present'=>false,'value'=>'');}
			$parent=absint(wp_get_post_parent_id($object_id));$prow=$parent>0?(new Mobo_Core_Product_State_Repository())->get_by_woo_product_id($parent):null;
			if('product_guid'===$family){$v=sanitize_text_field((string)($vrow['product_guid']??''));return array('present'=>Mobo_Core_Remote_Identity_Policy::is_valid($v),'value'=>$v);}
			if('portal_product_id'===$family){$v=is_array($prow)?absint($prow['portal_product_id']??0):0;return array('present'=>$v>0,'value'=>$v);}
			if('variant_guid'===$family){$v=is_array($vrow)?sanitize_text_field((string)($vrow['variant_guid']??'')):'';return array('present'=>Mobo_Core_Remote_Identity_Policy::is_valid($v),'value'=>$v);}
			$v=is_array($vrow)?absint($vrow['portal_variant_id']??0):0;return array('present'=>$v>0,'value'=>$v);
		}
		return array('present'=>false,'value'=>'');
	}

	/** @return bool */
	private static function terminal_set( $object_id, $meta_key, $meta_value ) {
		$object_id=absint($object_id);$family=self::managed_keys()[(string)$meta_key]??'';$type=get_post_type($object_id);
		if('product'===$type){$repo=new Mobo_Core_Product_State_Repository();
			if('product_guid'===$family){$guid=sanitize_text_field((string)$meta_value);return Mobo_Core_Remote_Identity_Policy::is_valid($guid)&&$repo->terminal_bind_product($object_id,$guid);}
			if('portal_product_id'===$family){$id=absint($meta_value);return $id>0&&$repo->terminal_set_portal_product_id($object_id,$id);}
			if('variant_guid'===$family){$guid=sanitize_text_field((string)$meta_value);return Mobo_Core_Remote_Identity_Policy::is_valid($guid)&&$repo->terminal_set_simple_identity($object_id,$guid,null);}
			$id=absint($meta_value);return $id>0&&$repo->terminal_set_simple_identity($object_id,null,$id);
		}
		if('product_variation'===$type){$parent=absint(wp_get_post_parent_id($object_id));if($parent<=0){return false;}$prepo=new Mobo_Core_Product_State_Repository();$prow=$prepo->get_by_woo_product_id($parent);if(!is_array($prow)){return false;}$product_guid=sanitize_text_field((string)($prow['product_guid']??''));if(!Mobo_Core_Remote_Identity_Policy::is_valid($product_guid)){return false;}$vrepo=new Mobo_Core_Variant_State_Repository();
			if('variant_guid'===$family){$guid=sanitize_text_field((string)$meta_value);return Mobo_Core_Remote_Identity_Policy::is_valid($guid)&&$vrepo->terminal_bind_variant($object_id,$parent,$guid,$product_guid);}
			if('product_guid'===$family){return sanitize_text_field((string)$meta_value)===$product_guid;}
			if('portal_product_id'===$family){$id=absint($meta_value);if($id<=0){return false;}$current=absint($prow['portal_product_id']??0);return $current===$id||($current<=0&&$prepo->terminal_set_portal_product_id($parent,$id));}
			$id=absint($meta_value);return $id>0&&$vrepo->terminal_set_portal_variant_id($object_id,$id);
		}
		return false;
	}

	/**
	 * One bounded identity proof page.
	 *
	 * 10.34.77 hardening: deterministic per-object data problems (malformed or
	 * conflicting identity, missing GUIDs, a GUID already owned by a different Woo
	 * object such as a WooCommerce "Duplicate product" copy) no longer park the
	 * whole worker. The object is marked via Mobo_Core_Migration_Quarantine, keeps
	 * its legacy rows untouched and the page continues. Read errors still fail the
	 * step and are retried; mirror/verify failures are retried FAILURE_THRESHOLD
	 * times before the object is marked.
	 *
	 * @return array{complete:bool}
	 */
	private static function advance_exact_proof( $state ) {
		global $wpdb;$cursor=absint($state['proofCursor']??0);if(0===$cursor&&empty($state['proofStartedAt'])){$state['proofStartedAt']=time();}$keys=array_keys(self::managed_keys());$ph=implode(',',array_fill(0,count($keys),'%s'));$args=array_merge(array($cursor),$keys,array(self::proof_batch_size()));
		/* Objects owned by another Connection are never adopted into the Default Connection. */
		$excl=class_exists('Mobo_Core_Migration_Quarantine')?Mobo_Core_Migration_Quarantine::foreign_exclusion_sql('pm.post_id'):'';
		$rows=$wpdb->get_col($wpdb->prepare("SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE pm.post_id>%d AND p.post_type IN ('product','product_variation') AND pm.meta_key IN ({$ph}){$excl} ORDER BY pm.post_id ASC LIMIT %d",$args));
		if(''!==(string)$wpdb->last_error){self::record_state_error($state,'proof_query_failed','proof-error');return array('complete'=>false);}if(empty($rows)){$state['proofComplete']=true;$state['status']='proof-complete';$state['lastError']='';self::persist_state($state);return array('complete'=>true);}

		/* Snapshot the bounded proof page (plus Variation parents) with set-based reads.
		 * These caches are request-local only: durable correctness still comes from the
		 * same mirrors, CAS checkpoint and terminal proofs, so any kill simply replays. */
		$proof_post_ids=array_values(array_unique(array_filter(array_map('absint',$rows))));
		if(!self::prime_proof_batch_cache($proof_post_ids)){self::record_state_error($state,'proof_batch_prefetch_failed','proof-error');return array('complete'=>false);}

		$recovered=0;$custom_recovered=0;$map_recovered=0;$stale_trashed_variation_residues=0;$proof_noops=0;$proof_mirrors=0;$proof_marked=0;
		foreach($rows as $post_id){
			$post_id=absint($post_id);$cursor=max($cursor,$post_id);$type=get_post_type($post_id);$status=sanitize_key((string)get_post_status($post_id));
			if('auto-draft'===$status){continue;}
			if(class_exists('Mobo_Core_Migration_Quarantine')&&Mobo_Core_Migration_Quarantine::is_marked($post_id)){continue;}
			if(null===self::legacy_rows_for_post($post_id)){self::record_state_error($state,'identity_rows_read_'.$post_id,'proof-error');return array('complete'=>false);}
			if(self::object_has_malformed_identity($post_id)){
				if(self::proof_mark($post_id,'malformed_identity','',$proof_marked)){continue;}
				self::record_state_error($state,'malformed_identity_'.$post_id,'proof-blocked');return array('complete'=>false);
			}
			$identity=self::resolve_proof_identity($post_id,$type);$identity_status=sanitize_key((string)($identity['status']??''));
			if('error'===$identity_status){self::record_state_error($state,'identity_recovery_read_'.$post_id,'proof-error');return array('complete'=>false);}
			if('conflict'===$identity_status){
				if(self::proof_mark($post_id,'identity_conflict','',$proof_marked)){continue;}
				self::record_state_error($state,('product'===$type?'product_identity_conflict_':'variation_identity_conflict_').$post_id,'proof-blocked');return array('complete'=>false);
			}
			if('product'===$type){
				$guid=sanitize_text_field((string)($identity['guid']??''));
				if(!Mobo_Core_Remote_Identity_Policy::is_valid($guid)){
					if(self::proof_mark($post_id,'missing_identity','product_guid',$proof_marked)){continue;}
					self::record_state_error($state,'product_guid_missing_'.$post_id,'proof-blocked');return array('complete'=>false);
				}
				/* Most objects were already materialized by Operational/backfill. Verify the
				 * set-based snapshot first and avoid replaying the heavyweight legacy bridge
				 * when Custom identity is already exact. A mismatch still uses the original
				 * mirror + fresh-read verification path. */
				if(!self::object_matches_custom($post_id,$type,$guid,'')){
					/* Never let a legacy copy steal a GUID that Custom Storage or the Product
					 * Map already binds to a different Woo object (the Custom upsert would
					 * otherwise rebind ownership to this copy). */
					$owner=self::guid_owned_by_other_object('product',$guid,$post_id);
					if(null===$owner){self::record_state_error($state,'identity_owner_read_'.$post_id,'proof-error');return array('complete'=>false);}
					if($owner>0){
						/* E5: a WPML/Polylang translation shares the GUID by design: keep its rows, no copy. */
						$owner_reason=(class_exists('Mobo_Core_Translation_Groups')&&Mobo_Core_Translation_Groups::are_translations($post_id,$owner))?'translation_of_other_object':'identity_owned_by_other_object';
						if(self::proof_mark($post_id,$owner_reason,'#'.$owner,$proof_marked)){continue;}
						self::record_state_error($state,'product_identity_conflict_'.$post_id,'proof-blocked');return array('complete'=>false);
					}
					$mirrored=Mobo_Core_Storage_Bridge::mirror_product_legacy_state($guid,$post_id,null);
					if($mirrored){self::invalidate_product_state_cache($post_id);$mirrored=self::object_matches_custom($post_id,$type,$guid,'');}
					if(!$mirrored){
						if(self::proof_failure_mark($post_id,'product_identity_proof_'.$post_id,$proof_marked,$state)){continue;}
						self::record_state_error($state,'product_identity_proof_'.$post_id,'proof-error');return array('complete'=>false);
					}
					$proof_mirrors++;self::repoint_map_from_dormant_owner('product',$guid,$post_id);
				}else{$proof_noops++;}
				if(!empty($identity['recovered'])){$recovered++;if('map'===(string)($identity['recovered_source']??'')){$map_recovered++;}else{$custom_recovered++;}}
				if(class_exists('Mobo_Core_Migration_Quarantine')){Mobo_Core_Migration_Quarantine::clear_failure($post_id);}
			}
			elseif('product_variation'===$type){
				$guid=sanitize_text_field((string)($identity['guid']??''));$product_guid=sanitize_text_field((string)($identity['parent_guid']??''));
				if(!Mobo_Core_Remote_Identity_Policy::is_valid($guid)){
					if('trash'===$status&&'missing'===$identity_status){
						$stale_status=self::trashed_variation_parent_only_residue_status($post_id);
						if('error'===$stale_status){self::record_state_error($state,'trash_variation_residue_read_'.$post_id,'proof-error');return array('complete'=>false);}
						if('stale'===$stale_status){$stale_trashed_variation_residues++;continue;}
						if('conflict'===$stale_status){
							if(self::proof_mark($post_id,'identity_conflict','trash',$proof_marked)){continue;}
							self::record_state_error($state,'variation_identity_conflict_'.$post_id,'proof-blocked');return array('complete'=>false);
						}
					}
					if(self::proof_mark($post_id,'missing_identity','variant_guid',$proof_marked)){continue;}
					self::record_state_error($state,'variation_guid_missing_'.$post_id,'proof-blocked');return array('complete'=>false);
				}
				if('parent-missing'===$identity_status||!Mobo_Core_Remote_Identity_Policy::is_valid($product_guid)){
					if(self::proof_mark($post_id,'parent_identity_missing','',$proof_marked)){continue;}
					self::record_state_error($state,'variation_parent_guid_missing_'.$post_id,'proof-blocked');return array('complete'=>false);
				}
				$parent_id=absint(wp_get_post_parent_id($post_id));
				if($parent_id>0&&class_exists('Mobo_Core_Migration_Quarantine')&&Mobo_Core_Migration_Quarantine::is_marked($parent_id)){
					if(self::proof_mark($post_id,'parent_quarantined','#'.$parent_id,$proof_marked)){continue;}
					self::record_state_error($state,'variation_parent_identity_conflict_'.$post_id,'proof-blocked');return array('complete'=>false);
				}
				/* The parent may be materialized by ensure_variation_parent_custom(); guard it
				 * against stealing exactly like a Product. */
				if($parent_id>0&&!self::object_matches_custom($parent_id,'product',$product_guid,'')){
					$parent_owner=self::guid_owned_by_other_object('product',$product_guid,$parent_id);
					if(null===$parent_owner){self::record_state_error($state,'identity_owner_read_'.$post_id,'proof-error');return array('complete'=>false);}
					if($parent_owner>0){
						if(self::proof_mark($post_id,'parent_identity_conflict','#'.$parent_owner,$proof_marked)){continue;}
						self::record_state_error($state,'variation_parent_identity_conflict_'.$post_id,'proof-blocked');return array('complete'=>false);
					}
				}
				$parent_custom=self::ensure_variation_parent_custom($post_id,$product_guid);
				if('conflict'===$parent_custom){
					if(self::proof_mark($post_id,'parent_identity_conflict','',$proof_marked)){continue;}
					self::record_state_error($state,'variation_parent_identity_conflict_'.$post_id,'proof-blocked');return array('complete'=>false);
				}
				if('ok'!==$parent_custom){
					if(self::proof_failure_mark($post_id,'variation_parent_identity_proof_'.$post_id,$proof_marked,$state)){continue;}
					self::record_state_error($state,'variation_parent_identity_proof_'.$post_id,'proof-error');return array('complete'=>false);
				}
				if(!self::object_matches_custom($post_id,$type,$guid,$product_guid)){
					$owner=self::guid_owned_by_other_object('variation',$guid,$post_id);
					if(null===$owner){self::record_state_error($state,'identity_owner_read_'.$post_id,'proof-error');return array('complete'=>false);}
					if($owner>0){
						/* E5: a WPML/Polylang translation shares the GUID by design: keep its rows, no copy. */
						$owner_reason=(class_exists('Mobo_Core_Translation_Groups')&&Mobo_Core_Translation_Groups::are_translations($post_id,$owner))?'translation_of_other_object':'identity_owned_by_other_object';
						if(self::proof_mark($post_id,$owner_reason,'#'.$owner,$proof_marked)){continue;}
						self::record_state_error($state,'variation_identity_conflict_'.$post_id,'proof-blocked');return array('complete'=>false);
					}
					$mirrored=Mobo_Core_Storage_Bridge::mirror_variant_legacy_state($guid,$post_id,$product_guid,null);
					if($mirrored){self::invalidate_variant_state_cache($post_id);$mirrored=self::object_matches_custom($post_id,$type,$guid,$product_guid);}
					if(!$mirrored){
						if(self::proof_failure_mark($post_id,'variation_identity_proof_'.$post_id,$proof_marked,$state)){continue;}
						self::record_state_error($state,'variation_identity_proof_'.$post_id,'proof-error');return array('complete'=>false);
					}
					$proof_mirrors++;self::repoint_map_from_dormant_owner('variation',$guid,$post_id,$product_guid);
				}else{$proof_noops++;}
				if(!empty($identity['recovered'])){$recovered++;if('map'===(string)($identity['recovered_source']??'')){$map_recovered++;}else{$custom_recovered++;}}
				if(class_exists('Mobo_Core_Migration_Quarantine')){Mobo_Core_Migration_Quarantine::clear_failure($post_id);}
			}
		}
		$state['proofCursor']=$cursor;$state['status']='proof-running';$state['lastError']='';if($recovered>0){$state['durableIdentityRecoveries']=absint($state['durableIdentityRecoveries']??0)+$recovered;}if($custom_recovered>0){$state['customIdentityRecoveries']=absint($state['customIdentityRecoveries']??0)+$custom_recovered;}if($map_recovered>0){$state['mapIdentityRecoveries']=absint($state['mapIdentityRecoveries']??0)+$map_recovered;}if($stale_trashed_variation_residues>0){$state['staleTrashedVariationResidues']=absint($state['staleTrashedVariationResidues']??0)+$stale_trashed_variation_residues;}if($proof_noops>0){$state['proofNoopVerified']=absint($state['proofNoopVerified']??0)+$proof_noops;}if($proof_mirrors>0){$state['proofMirrorWrites']=absint($state['proofMirrorWrites']??0)+$proof_mirrors;}if($proof_marked>0){$state['markedObjects']=absint($state['markedObjects']??0)+$proof_marked;}self::persist_state($state);return array('complete'=>false);
	}

	/** Mark one deterministic proof problem. @return bool False when marking is unavailable/full. */
	private static function proof_mark( $post_id, $reason, $detail, &$marked ) {
		if ( ! class_exists( 'Mobo_Core_Migration_Quarantine' ) || ! Mobo_Core_Migration_Quarantine::mark( $post_id, 'identity', $reason, $detail ) ) { return false; }
		$marked++;
		return true;
	}

	/**
	 * Count a mirror/verify failure; mark only after the retry threshold.
	 *
	 * 10.34.80: consecutive failures of the same object are also counted in this
	 * worker's own CAS-persisted state (failObject / failCount). On evelo (10.34.79)
	 * the shared option counter of the blocking object was found back at 1 after
	 * hours of failing runs, so the object was never marked and the proof never moved
	 * past it. Either counter reaching the threshold now marks the object.
	 *
	 * @return bool
	 */
	private static function proof_failure_mark( $post_id, $code, &$marked, &$state ) {
		if ( ! class_exists( 'Mobo_Core_Migration_Quarantine' ) ) { return false; }
		$post_id = absint( $post_id );
		$same = absint( $state['failObject'] ?? 0 ) === $post_id;
		$state['failObject'] = $post_id;
		$state['failCount'] = $same ? absint( $state['failCount'] ?? 0 ) + 1 : 1;
		$reached = Mobo_Core_Migration_Quarantine::record_failure( $post_id );
		if ( ! $reached && ! Mobo_Core_Migration_Quarantine::failure_threshold_reached( $state['failCount'] ) ) { return false; }
		if ( ! self::proof_mark( $post_id, 'mirror_failed', $code, $marked ) ) { return false; }
		unset( $state['failObject'], $state['failCount'] );
		return true;
	}

	/**
	 * Return the id of a different Woo object that already owns this GUID in the
	 * Default Connection's Custom Storage or Product Map, 0 when none, null on a
	 * read error.
	 *
	 * @param string $kind    product|variation.
	 * @param string $guid    Remote GUID.
	 * @param int    $post_id Object being proven.
	 * @return int|null
	 */
	private static function guid_owned_by_other_object( $kind, $guid, $post_id ) {
		global $wpdb;
		$post_id = absint( $post_id ); $guid = sanitize_text_field( (string) $guid );
		if ( ! Mobo_Core_Remote_Identity_Policy::is_valid( $guid ) ) { return 0; }
		if ( 'product' !== $kind ) {
			/* 10.34.79 shared rule: while the parent is Simple, its own identity (GUID or
			 * the (portal product, portal variant) pair) outranks this child variation.
			 * The Simple parent is reported as the owner, so leftover children of an old
			 * Variable shape are marked against it and never bound (no churn). */
			$simple_owner = self::simple_parent_owner( $post_id, $guid );
			if ( null === $simple_owner ) { return null; }
			if ( $simple_owner > 0 ) { return $simple_owner; }
		}
		$wpdb->last_error = '';
		if ( 'product' === $kind ) {
			$row = ( new Mobo_Core_Product_State_Repository() )->get_by_guid( $guid );
			if ( '' !== (string) $wpdb->last_error ) { return null; }
			$owner = is_array( $row ) ? absint( $row['woo_product_id'] ?? 0 ) : 0;
		} else {
			$row = ( new Mobo_Core_Variant_State_Repository() )->get_by_guid( $guid );
			if ( '' !== (string) $wpdb->last_error ) { return null; }
			$owner = is_array( $row ) ? absint( $row['woo_variation_id'] ?? 0 ) : 0;
		}
		/* A trashed/draft owner, or one the canonical ranking puts below the candidate
		 * (published > has orders > variations > map/custom row > lowest ID), is no
		 * ownership evidence against the candidate. */
		$yields = class_exists( 'Mobo_Core_Canonical_Product_Policy' );
		if ( $owner > 0 && $owner !== $post_id && ! ( $yields && Mobo_Core_Canonical_Product_Policy::takes_over( $post_id, $owner ) ) ) { return $owner; }
		$map_connection = self::default_connection_id();
		if ( $map_connection <= 0 || ! class_exists( 'Mobo_Core_Product_Map' ) || ! Mobo_Core_Product_Map::table_exists() ) { return 0; }
		$table = Mobo_Core_Product_Map::table_name();
		$object_type = 'product' === $kind ? Mobo_Core_Product_Map::TYPE_PRODUCT : Mobo_Core_Product_Map::TYPE_VARIATION;
		$wpdb->last_error = '';
		$mapped = $wpdb->get_var( $wpdb->prepare( "SELECT wp_post_id FROM {$table} WHERE connection_id=%d AND remote_guid=%s AND object_type=%s LIMIT 1", $map_connection, $guid, $object_type ) );
		if ( '' !== (string) $wpdb->last_error ) { return null; }
		$mapped = absint( $mapped );
		/* Only a live mapped owner counts; a stale map row to a deleted post is not ownership evidence. */
		if ( $mapped > 0 && $mapped !== $post_id && in_array( get_post_type( $mapped ), array( 'product', 'product_variation' ), true )
			&& ! ( $yields && Mobo_Core_Canonical_Product_Policy::takes_over( $post_id, $mapped ) ) ) { return $mapped; }
		return 0;
	}

	/**
	 * 10.34.79: the Simple parent that owns this child variation's identity claim
	 * (Mobo_Core_Simple_Identity_Rule), using the child's resolved GUID and its own
	 * legacy (portal product, portal variant) pair. Legacy parent postmeta counts
	 * too: the proof may meet a child before its parent's Custom row is complete.
	 *
	 * @param int    $post_id Child variation id.
	 * @param string $guid    Resolved variant GUID.
	 * @return int|null Parent id, 0 when the rule does not apply, null on a read error.
	 */
	private static function simple_parent_owner( $post_id, $guid ) {
		if ( ! class_exists( 'Mobo_Core_Simple_Identity_Rule' ) ) { return 0; }
		$post_id = absint( $post_id );
		if ( $post_id <= 0 || 'product_variation' !== get_post_type( $post_id ) ) { return 0; }
		$portal_variant_id = self::family_int( $post_id, array( 'portal_variant_id', 'mobo_portal_variant_id', '_mobo_portal_variant_id', 'PortalVariantId' ) );
		$portal_product_id = self::family_int( $post_id, array( 'portal_product_id', 'mobo_portal_product_id', '_mobo_portal_product_id', 'PortalProductId' ) );
		if ( $portal_variant_id <= 0 ) {
			$vrow = self::proof_variant_state_row( $post_id );
			$portal_variant_id = is_array( $vrow ) ? absint( $vrow['portal_variant_id'] ?? 0 ) : 0;
		}
		return Mobo_Core_Simple_Identity_Rule::simple_owner_of_child( $post_id, (string) $guid, $portal_variant_id, $portal_product_id, 0, true );
	}

	/**
	 * 10.34.79 repair support: remove the physical legacy identity rows of a child
	 * variation that is already in the variable->simple quarantine state (Trash +
	 * quarantine marker with its identity snapshot). Anything else is refused.
	 *
	 * @param int $post_id Variation id.
	 * @return bool
	 */
	public static function delete_quarantined_child_identity_rows( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id <= 0 || 'product_variation' !== get_post_type( $post_id ) || 'trash' !== sanitize_key( (string) get_post_status( $post_id ) ) ) { return false; }
		if ( '' === trim( (string) get_post_meta( $post_id, '_mobo_variation_quarantine_reason', true ) ) ) { return false; }
		return self::delete_legacy_identity_rows( $post_id );
	}

	/**
	 * Pre-proof canonicalization of duplicate products (one GUID on several Woo
	 * products). For each group the canonical product is chosen by
	 * Mobo_Core_Canonical_Product_Policy; the Custom Storage product row and the
	 * Product Map row are re-pointed to it by CAS, and so are the variant rows of
	 * its variations (matched by variant GUID). A group whose canonical already
	 * owns a different identity is left alone (the per-object proof decides).
	 * Nothing is deleted; copies are then marked by the normal proof.
	 *
	 * @return array{groups:int,repointed:int}
	 */
	const CANONICAL_CURSOR_OPTION = 'mobo_core_identity_canonical_cursor';
	const CANONICAL_PAGE          = 100;
	const CANONICAL_BUDGET        = 5.0;

	private static function canonicalize_duplicate_groups() {
		global $wpdb;
		$out = array( 'groups' => 0, 'repointed' => 0, 'complete' => true );
		$cid = self::default_connection_id();
		if ( $cid <= 0 || ! class_exists( 'Mobo_Core_Canonical_Product_Policy' ) || ! class_exists( 'Mobo_Core_Storage_Schema' ) || ! Mobo_Core_Storage_Schema::is_ready() ) { return $out; }
		/* Audit L2: one bounded page per pass (GUID cursor) under a wall-clock budget. */
		$started = microtime( true );
		$after   = (string) get_option( self::CANONICAL_CURSOR_OPTION, '' );
		$wpdb->last_error = '';
		$groups = $wpdb->get_results( $wpdb->prepare(
			"SELECT pm.meta_value AS guid, GROUP_CONCAT(DISTINCT p.ID ORDER BY p.ID) AS ids FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID=pm.post_id
			 WHERE pm.meta_key='product_guid' AND pm.meta_value<>'' AND pm.meta_value>%s AND p.post_type='product' AND p.post_status<>'auto-draft'
			 GROUP BY pm.meta_value HAVING COUNT(DISTINCT p.ID)>1 ORDER BY pm.meta_value ASC LIMIT %d",
			$after, self::CANONICAL_PAGE
		), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) { $out['complete'] = false; return $out; }
		if ( ! is_array( $groups ) || empty( $groups ) ) { return $out; }
		$out['complete'] = count( $groups ) < self::CANONICAL_PAGE;
		$cp  = Mobo_Core_Storage_Schema::table_name( 'products' );
		$cv  = Mobo_Core_Storage_Schema::table_name( 'variants' );
		$map = class_exists( 'Mobo_Core_Product_Map' ) && Mobo_Core_Product_Map::table_exists() ? Mobo_Core_Product_Map::table_name() : '';
		$now = current_time( 'mysql', true );
		foreach ( $groups as $group ) {
			$guid = sanitize_text_field( (string) $group['guid'] );
			if ( ( microtime( true ) - $started ) > self::CANONICAL_BUDGET || ( class_exists( 'Mobo_Core_Request_Deadline' ) && Mobo_Core_Request_Deadline::remaining() < 3.0 ) ) {
				$out['complete'] = false; /* resume after the last finished GUID */
				break;
			}
			update_option( self::CANONICAL_CURSOR_OPTION, (string) $group['guid'], false );
			if ( ! Mobo_Core_Remote_Identity_Policy::is_valid( $guid ) ) { continue; }
			$ids       = array_values( array_filter( array_map( 'absint', explode( ',', (string) $group['ids'] ) ) ) );
			$canonical = Mobo_Core_Canonical_Product_Policy::best( $ids );
			if ( $canonical <= 0 ) { continue; }
			$out['groups']++;
			/* Canonical must not already be bound to a different product identity. */
			$foreign = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$cp} WHERE woo_product_id=%d AND NOT (connection_id=%d AND product_guid=%s) LIMIT 1", $canonical, $cid, $guid ) );
			if ( $foreign ) { continue; }
			$owner = absint( $wpdb->get_var( $wpdb->prepare( "SELECT woo_product_id FROM {$cp} WHERE connection_id=%d AND product_guid=%s LIMIT 1", $cid, $guid ) ) );
			if ( $owner > 0 && $owner !== $canonical && in_array( $owner, $ids, true ) ) {
				$out['repointed'] += absint( $wpdb->query( $wpdb->prepare( "UPDATE {$cp} SET woo_product_id=%d, updated_at=%s WHERE connection_id=%d AND product_guid=%s AND woo_product_id=%d", $canonical, $now, $cid, $guid, $owner ) ) );
			}
			if ( '' !== $map ) {
				$mapped = absint( $wpdb->get_var( $wpdb->prepare( "SELECT wp_post_id FROM {$map} WHERE connection_id=%d AND remote_guid=%s AND object_type='product' LIMIT 1", $cid, $guid ) ) );
				$canon_mapped_elsewhere = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$map} WHERE connection_id=%d AND wp_post_id=%d AND object_type='product' AND remote_guid<>%s LIMIT 1", $cid, $canonical, $guid ) );
				if ( $mapped > 0 && $mapped !== $canonical && in_array( $mapped, $ids, true ) && ! $canon_mapped_elsewhere ) {
					$out['repointed'] += absint( $wpdb->query( $wpdb->prepare( "UPDATE {$map} SET wp_post_id=%d, updated_at=%s WHERE connection_id=%d AND remote_guid=%s AND object_type='product' AND wp_post_id=%d", $canonical, $now, $cid, $guid, $mapped ) ) );
				}
			}
			/* Variations of the canonical take their variant identities back from copies. */
			$children = $wpdb->get_results( $wpdb->prepare(
				"SELECT v.ID, vm.meta_value AS vguid FROM {$wpdb->posts} v INNER JOIN {$wpdb->postmeta} vm ON vm.post_id=v.ID AND vm.meta_key='variant_guid' AND vm.meta_value<>''
				 WHERE v.post_parent=%d AND v.post_type='product_variation' AND v.post_status IN ('publish','private')",
				$canonical
			), ARRAY_A );
			foreach ( is_array( $children ) ? $children : array() as $child ) {
				$vid   = absint( $child['ID'] );
				$vguid = sanitize_text_field( (string) $child['vguid'] );
				if ( $vid <= 0 || ! Mobo_Core_Remote_Identity_Policy::is_valid( $vguid ) ) { continue; }
				/* 10.34.79: a leftover child of a Simple canonical never takes the Simple's identity. */
				if ( class_exists( 'Mobo_Core_Simple_Identity_Rule' ) && 0 !== Mobo_Core_Simple_Identity_Rule::simple_owner_of_child( $vid, $vguid, 0, 0, $canonical, true ) ) { continue; }
				$v_owner = absint( $wpdb->get_var( $wpdb->prepare( "SELECT woo_variation_id FROM {$cv} WHERE connection_id=%d AND variant_guid=%s LIMIT 1", $cid, $vguid ) ) );
				$v_owner_parent = $v_owner > 0 ? absint( wp_get_post_parent_id( $v_owner ) ) : 0;
				$v_bound = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$cv} WHERE woo_variation_id=%d AND NOT (connection_id=%d AND variant_guid=%s) LIMIT 1", $vid, $cid, $vguid ) );
				if ( $v_owner > 0 && $v_owner !== $vid && in_array( $v_owner_parent, $ids, true ) && $v_owner_parent !== $canonical && ! $v_bound ) {
					$out['repointed'] += absint( $wpdb->query( $wpdb->prepare( "UPDATE {$cv} SET woo_variation_id=%d, woo_product_id=%d, updated_at=%s WHERE connection_id=%d AND variant_guid=%s AND woo_variation_id=%d", $vid, $canonical, $now, $cid, $vguid, $v_owner ) ) );
				}
				if ( '' !== $map ) {
					$vm_owner = absint( $wpdb->get_var( $wpdb->prepare( "SELECT wp_post_id FROM {$map} WHERE connection_id=%d AND remote_guid=%s AND object_type='variation' LIMIT 1", $cid, $vguid ) ) );
					$vm_parent = $vm_owner > 0 ? absint( wp_get_post_parent_id( $vm_owner ) ) : 0;
					if ( $vm_owner > 0 && $vm_owner !== $vid && in_array( $vm_parent, $ids, true ) && $vm_parent !== $canonical ) {
						$out['repointed'] += absint( $wpdb->query( $wpdb->prepare( "UPDATE {$map} SET wp_post_id=%d, updated_at=%s WHERE connection_id=%d AND remote_guid=%s AND object_type='variation' AND wp_post_id=%d", $vid, $now, $cid, $vguid, $vm_owner ) ) );
					}
				}
			}
		}
		if ( $out['repointed'] > 0 ) {
			if ( class_exists( 'Mobo_Core_Storage_Row_Cache' ) && method_exists( 'Mobo_Core_Storage_Row_Cache', 'flush_all' ) ) { Mobo_Core_Storage_Row_Cache::flush_all(); }
			if ( class_exists( 'Mobo_Core_Logger' ) ) { Mobo_Core_Logger::warning( 'Duplicate products: Custom Storage / Product Map re-pointed to the canonical product before the identity proof.', $out ); }
		}
		return $out;
	}

	/**
	 * After a live object took an identity over from a dormant (trash/draft) one,
	 * re-point the Product Map row too so Custom Storage and the map agree.
	 * Only a row that still points at a dormant post is changed.
	 *
	 * @param string $kind product|variation.
	 * @param string $guid Remote GUID.
	 * @param int    $post_id Live owner.
	 * @param string $parent_guid Parent GUID for variations.
	 * @return void
	 */
	private static function repoint_map_from_dormant_owner( $kind, $guid, $post_id, $parent_guid = '' ) {
		global $wpdb;
		if ( ! class_exists( 'Mobo_Core_Canonical_Product_Policy' ) || ! class_exists( 'Mobo_Core_Product_Map' ) || ! Mobo_Core_Product_Map::table_exists() ) { return; }
		$map_connection = self::default_connection_id();
		if ( $map_connection <= 0 ) { return; }
		$table       = Mobo_Core_Product_Map::table_name();
		$object_type = 'product' === $kind ? Mobo_Core_Product_Map::TYPE_PRODUCT : Mobo_Core_Product_Map::TYPE_VARIATION;
		$mapped      = absint( $wpdb->get_var( $wpdb->prepare( "SELECT wp_post_id FROM {$table} WHERE connection_id=%d AND remote_guid=%s AND object_type=%s LIMIT 1", $map_connection, $guid, $object_type ) ) );
		if ( $mapped <= 0 || $mapped === absint( $post_id ) || ! Mobo_Core_Canonical_Product_Policy::takes_over( $post_id, $mapped ) ) { return; }
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET wp_post_id=%d, updated_at=%s WHERE connection_id=%d AND remote_guid=%s AND object_type=%s AND wp_post_id=%d", absint( $post_id ), current_time( 'mysql', true ), $map_connection, $guid, $object_type, $mapped ) );
		if ( class_exists( 'Mobo_Core_Logger' ) ) {
			Mobo_Core_Logger::warning( 'Canonical product took a Source identity over from a lower-ranked duplicate.', array( 'guid' => $guid, 'from' => $mapped, 'to' => absint( $post_id ), 'kind' => $kind, 'parentGuid' => (string) $parent_guid ) );
		}
	}

	/**
	 * Resolve one proof identity from every already-durable source without inventing
	 * identifiers. Missing legacy GUIDs may be recovered only from the Custom row
	 * bound to the exact Woo object ID; any disagreement remains fail-closed.
	 * @return array{status:string,guid:string,parent_guid:string,recovered:bool}
	 */
	private static function resolve_proof_identity( $post_id, $type ) {
		global $wpdb;$post_id=absint($post_id);$type=sanitize_key((string)$type);$guid_candidates=array();$parent_candidates=array();$legacy_guid='';$custom_guid=false;$map_guid=false;
		if('product'===$type){
			$legacy_guid=self::legacy_scalar($post_id,'product_guid');if(Mobo_Core_Remote_Identity_Policy::is_valid($legacy_guid)){$guid_candidates[]=$legacy_guid;}
			$wpdb->last_error='';$row=self::proof_product_state_row($post_id);if(''!==(string)$wpdb->last_error){return array('status'=>'error','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}
			if(is_array($row)){if(absint($row['woo_product_id']??0)!==$post_id){return array('status'=>'conflict','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}$custom=sanitize_text_field((string)($row['product_guid']??''));if(Mobo_Core_Remote_Identity_Policy::is_valid($custom)){$guid_candidates[]=$custom;$custom_guid=true;}}
			$mapped=self::exact_map_identity($post_id,Mobo_Core_Product_Map::TYPE_PRODUCT);if('error'===$mapped['status']){return array('status'=>'error','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}if('conflict'===$mapped['status']){return array('status'=>'conflict','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}if('ok'===$mapped['status']){$guid_candidates[]=(string)$mapped['guid'];$map_guid=true;}
		}else{
			if('product_variation'!==$type){return array('status'=>'missing','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}
			$parent=absint(wp_get_post_parent_id($post_id));if($parent<=0||'product'!==get_post_type($parent)){return array('status'=>'parent-missing','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}
			$legacy_guid=self::family_guid($post_id,array('variant_guid','mobo_variant_guid','_mobo_variant_guid'));if(Mobo_Core_Remote_Identity_Policy::is_valid($legacy_guid)){$guid_candidates[]=$legacy_guid;}
			$parent_legacy=self::legacy_scalar($parent,'product_guid');if(Mobo_Core_Remote_Identity_Policy::is_valid($parent_legacy)){$parent_candidates[]=$parent_legacy;}
			$stored_parent=self::legacy_scalar($post_id,'product_guid');if(Mobo_Core_Remote_Identity_Policy::is_valid($stored_parent)){$parent_candidates[]=$stored_parent;}
			$wpdb->last_error='';$vrow=self::proof_variant_state_row($post_id);if(''!==(string)$wpdb->last_error){return array('status'=>'error','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}
			if(is_array($vrow)){if(absint($vrow['woo_variation_id']??0)!==$post_id||absint($vrow['woo_product_id']??0)!==$parent){return array('status'=>'conflict','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}$vg=sanitize_text_field((string)($vrow['variant_guid']??''));$pg=sanitize_text_field((string)($vrow['product_guid']??''));if(Mobo_Core_Remote_Identity_Policy::is_valid($vg)){$guid_candidates[]=$vg;$custom_guid=true;}if(Mobo_Core_Remote_Identity_Policy::is_valid($pg)){$parent_candidates[]=$pg;}}
			$wpdb->last_error='';$prow=self::proof_product_state_row($parent);if(''!==(string)$wpdb->last_error){return array('status'=>'error','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}
			if(is_array($prow)){if(absint($prow['woo_product_id']??0)!==$parent){return array('status'=>'conflict','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}$pg=sanitize_text_field((string)($prow['product_guid']??''));if(Mobo_Core_Remote_Identity_Policy::is_valid($pg)){$parent_candidates[]=$pg;}}
			$mapped=self::exact_map_identity($post_id,Mobo_Core_Product_Map::TYPE_VARIATION);if('error'===$mapped['status']){return array('status'=>'error','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}if('conflict'===$mapped['status']){return array('status'=>'conflict','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}if('ok'===$mapped['status']){$guid_candidates[]=(string)$mapped['guid'];$map_guid=true;if(''!==(string)$mapped['parent_guid']){$parent_candidates[]=(string)$mapped['parent_guid'];}}
			$parent_mapped=self::exact_map_identity($parent,Mobo_Core_Product_Map::TYPE_PRODUCT);if('error'===$parent_mapped['status']){return array('status'=>'error','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}if('conflict'===$parent_mapped['status']){return array('status'=>'conflict','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}if('ok'===$parent_mapped['status']){$parent_candidates[]=(string)$parent_mapped['guid'];}
		}
		$guid_candidates=array_values(array_unique(array_filter(array_map('strval',$guid_candidates))));$parent_candidates=array_values(array_unique(array_filter(array_map('strval',$parent_candidates))));
		if(count($guid_candidates)>1||count($parent_candidates)>1){return array('status'=>'conflict','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}
		if(empty($guid_candidates)){return array('status'=>'missing','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}
		if('product_variation'===$type&&empty($parent_candidates)){return array('status'=>'parent-missing','guid'=>'','parent_guid'=>'','recovered'=>false,'recovered_source'=>'');}
		$guid=(string)$guid_candidates[0];$parent_guid='product_variation'===$type?(string)$parent_candidates[0]:'';$recovered=!Mobo_Core_Remote_Identity_Policy::is_valid($legacy_guid);$source=$recovered?($custom_guid?'custom':($map_guid?'map':'')):'';
		return array('status'=>'ok','guid'=>$guid,'parent_guid'=>$parent_guid,'recovered'=>$recovered,'recovered_source'=>$source);
	}

	/**
	 * Read a Product Map identity bound to one exact Woo object ID. The map owns
	 * uniqueness by remote GUID, not by wp_post_id, so migration accepts it only
	 * when the reverse binding is singular. Multiple rows, malformed GUIDs, or a
	 * malformed Variation parent GUID are durable ambiguity and remain fail-closed.
	 * @return array{status:string,guid:string,parent_guid:string}
	 */
	private static function exact_map_identity( $post_id, $object_type ) {
		global $wpdb;$post_id=absint($post_id);$object_type=sanitize_key((string)$object_type);
		if($post_id<=0||!class_exists('Mobo_Core_Product_Map')||!Mobo_Core_Product_Map::table_exists()){return array('status'=>'missing','guid'=>'','parent_guid'=>'');}
		if(!in_array($object_type,array(Mobo_Core_Product_Map::TYPE_PRODUCT,Mobo_Core_Product_Map::TYPE_VARIATION),true)){return array('status'=>'conflict','guid'=>'','parent_guid'=>'');}
		$connection_id=self::default_connection_id();if($connection_id<=0){return array('status'=>'missing','guid'=>'','parent_guid'=>'');}
		$table=Mobo_Core_Product_Map::table_name();
		if(isset(self::$proof_map_scope[$post_id])){$rows=self::$proof_map_rows[$post_id.'|'.$object_type]??array();}
		else{$wpdb->last_error='';$rows=$wpdb->get_results($wpdb->prepare("SELECT remote_guid,parent_remote_guid,wp_post_id,object_type FROM {$table} WHERE connection_id=%d AND wp_post_id=%d AND object_type=%s ORDER BY id ASC LIMIT 2",$connection_id,$post_id,$object_type),ARRAY_A);if(''!==(string)$wpdb->last_error||!is_array($rows)){return array('status'=>'error','guid'=>'','parent_guid'=>'');}}
		if(empty($rows)){return array('status'=>'missing','guid'=>'','parent_guid'=>'');}
		if(1!==count($rows)){return array('status'=>'conflict','guid'=>'','parent_guid'=>'');}
		$row=$rows[0];if(absint($row['wp_post_id']??0)!==$post_id||sanitize_key((string)($row['object_type']??''))!==$object_type){return array('status'=>'conflict','guid'=>'','parent_guid'=>'');}
		$guid=sanitize_text_field((string)($row['remote_guid']??''));if(!Mobo_Core_Remote_Identity_Policy::is_valid($guid)){return array('status'=>'conflict','guid'=>'','parent_guid'=>'');}
		$parent_guid=sanitize_text_field((string)($row['parent_remote_guid']??''));if(Mobo_Core_Product_Map::TYPE_VARIATION===$object_type&&''!==$parent_guid&&!Mobo_Core_Remote_Identity_Policy::is_valid($parent_guid)){return array('status'=>'conflict','guid'=>'','parent_guid'=>'');}
		return array('status'=>'ok','guid'=>$guid,'parent_guid'=>Mobo_Core_Product_Map::TYPE_VARIATION===$object_type?$parent_guid:'');
	}


	/**
	 * Recognize a trashed Woo Variation that never had durable Variation identity
	 * of its own and only retains a stale copy of its parent Product identity.
	 *
	 * This is intentionally narrower than "trash means ignorable". The residue is
	 * skippable only when there is no Variant State row, no Variation Product Map
	 * binding, no non-empty Variant GUID/Portal Variant ID metadata, and every
	 * surviving Product-level identity value agrees with a singular durable parent
	 * Product identity proven by Product State and/or Product Map. Any ambiguity or disagreement remains fail-closed.
	 *
	 * @return string stale|not-stale|conflict|error
	 */
	private static function trashed_variation_parent_only_residue_status( $post_id ) {
		global $wpdb;$post_id=absint($post_id);
		if($post_id<=0||'product_variation'!==get_post_type($post_id)||'trash'!==sanitize_key((string)get_post_status($post_id))){return 'not-stale';}
		$parent=absint(wp_get_post_parent_id($post_id));if($parent<=0||'product'!==get_post_type($parent)){return 'not-stale';}
		$wpdb->last_error='';$vrow=self::proof_variant_state_row($post_id);if(''!==(string)$wpdb->last_error){return 'error';}if(is_array($vrow)){return 'not-stale';}
		$mapped=self::exact_map_identity($post_id,Mobo_Core_Product_Map::TYPE_VARIATION);if('error'===$mapped['status']){return 'error';}if('conflict'===$mapped['status']){return 'conflict';}if('ok'===$mapped['status']){return 'not-stale';}
		/* Parent identity may already be in Product State, or it may still exist only
		 * in the durable Product Map while Product State backfill has not reached the
		 * parent yet. Accept either durable source, but only when all available parent
		 * evidence agrees exactly. This keeps trash-residue handling fail-closed while
		 * avoiding a false dependency on Product State backfill ordering. */
		if('publish'!==sanitize_key((string)get_post_status($parent))){return 'not-stale';}
		$parent_guid_candidates=array();$parent_portal_candidates=array();$has_durable_parent_identity=false;
		$wpdb->last_error='';$prow=self::proof_product_state_row($parent);if(''!==(string)$wpdb->last_error){return 'error';}
		if(is_array($prow)){if(absint($prow['woo_product_id']??0)!==$parent){return 'conflict';}$state_guid=sanitize_text_field((string)($prow['product_guid']??''));if(!Mobo_Core_Remote_Identity_Policy::is_valid($state_guid)){return 'conflict';}$parent_guid_candidates[]=$state_guid;$state_portal_id=absint($prow['portal_product_id']??0);if($state_portal_id>0){$parent_portal_candidates[]=$state_portal_id;}$has_durable_parent_identity=true;}
		$parent_mapped=self::exact_map_identity($parent,Mobo_Core_Product_Map::TYPE_PRODUCT);if('error'===$parent_mapped['status']){return 'error';}if('conflict'===$parent_mapped['status']){return 'conflict';}if('ok'===$parent_mapped['status']){$parent_guid_candidates[]=(string)$parent_mapped['guid'];$has_durable_parent_identity=true;}
		$parent_identity_keys=array('product_guid','portal_product_id','mobo_portal_product_id','_mobo_portal_product_id','PortalProductId');$parent_rows=self::legacy_rows_for_post($parent);if(null===$parent_rows){return 'error';}
		foreach($parent_rows as $parent_row){$parent_key=(string)($parent_row['meta_key']??'');if(!in_array($parent_key,$parent_identity_keys,true)){continue;}$parent_raw=trim((string)maybe_unserialize($parent_row['meta_value']??''));if(''===$parent_raw){continue;}if('product_guid'===$parent_key){$parent_legacy_guid=sanitize_text_field($parent_raw);if(!Mobo_Core_Remote_Identity_Policy::is_valid($parent_legacy_guid)){return 'conflict';}$parent_guid_candidates[]=$parent_legacy_guid;continue;}if(!preg_match('/^[0-9]+$/',$parent_raw)||absint($parent_raw)<=0){return 'conflict';}$parent_portal_candidates[]=absint($parent_raw);}
		$parent_guid_candidates=array_values(array_unique(array_filter(array_map('strval',$parent_guid_candidates))));$parent_portal_candidates=array_values(array_unique(array_map('absint',$parent_portal_candidates)));
		if(!$has_durable_parent_identity||1!==count($parent_guid_candidates)||count($parent_portal_candidates)>1){return 'conflict';}
		$parent_guid=(string)$parent_guid_candidates[0];$parent_portal_id=1===count($parent_portal_candidates)?absint($parent_portal_candidates[0]):0;
		$rows=self::legacy_rows_for_post($post_id);if(null===$rows){return 'error';}
		$saw_parent_identity=false;
		foreach($rows as $row){$key=(string)($row['meta_key']??'');$family=self::managed_keys()[$key]??'';$raw=trim((string)maybe_unserialize($row['meta_value']??''));if(''===$raw){continue;}
			if(in_array($family,array('variant_guid','portal_variant_id'),true)){return 'not-stale';}
			if('product_guid'===$family){$value=sanitize_text_field($raw);if(!Mobo_Core_Remote_Identity_Policy::is_valid($value)||$value!==$parent_guid){return 'conflict';}$saw_parent_identity=true;continue;}
			if('portal_product_id'===$family){if(!preg_match('/^[0-9]+$/',$raw)||absint($raw)<=0||$parent_portal_id<=0||absint($raw)!==$parent_portal_id){return 'conflict';}$saw_parent_identity=true;continue;}
			return 'conflict';
		}
		return $saw_parent_identity?'stale':'not-stale';
	}

	/**
	 * Materialize and verify the parent Product State before proving a live Variation.
	 *
	 * Proof scans Woo objects by post ID, so a Variation may be visited before its
	 * parent Product. A valid Variant State can therefore exist while Parent Product
	 * State has not yet been mirrored. Resolve the parent against all durable evidence,
	 * require exact agreement with the Variation's resolved parent GUID, then use the
	 * normal Product bridge and parity check. No provisional parity exception is used.
	 *
	 * @return string ok|conflict|error
	 */
	private static function ensure_variation_parent_custom( $variation_id, $resolved_product_guid ) {
		$variation_id=absint($variation_id);$resolved_product_guid=sanitize_text_field((string)$resolved_product_guid);
		if($variation_id<=0||'product_variation'!==get_post_type($variation_id)||!Mobo_Core_Remote_Identity_Policy::is_valid($resolved_product_guid)){return 'conflict';}
		$parent=absint(wp_get_post_parent_id($variation_id));if($parent<=0||'product'!==get_post_type($parent)){return 'conflict';}
		$parent_identity=self::resolve_proof_identity($parent,'product');$status=sanitize_key((string)($parent_identity['status']??''));
		if('error'===$status){return 'error';}if('ok'!==$status){return 'conflict';}
		$parent_guid=sanitize_text_field((string)($parent_identity['guid']??''));if(!Mobo_Core_Remote_Identity_Policy::is_valid($parent_guid)||$parent_guid!==$resolved_product_guid){return 'conflict';}
		/* Parent Product may already be exact in the page snapshot. Do not replay the
		 * full Product bridge for every Variation unless recovery is actually needed. */
		if(self::object_matches_custom($parent,'product',$parent_guid,'')){return 'ok';}
		if(!Mobo_Core_Storage_Bridge::mirror_product_legacy_state($parent_guid,$parent,null)){return 'error';}
		self::invalidate_product_state_cache($parent);
		return self::object_matches_custom($parent,'product',$parent_guid,'')?'ok':'error';
	}

	/** @return bool */
	private static function object_matches_custom( $post_id, $type, $resolved_guid = '', $resolved_parent_guid = '' ) {
		if('product'===$type){$row=self::proof_product_state_row($post_id);if(!is_array($row)){return false;}$guid=Mobo_Core_Remote_Identity_Policy::is_valid($resolved_guid)?sanitize_text_field((string)$resolved_guid):self::legacy_scalar($post_id,'product_guid');if((string)($row['product_guid']??'')!==$guid){return false;}$pid=self::family_int($post_id,array('portal_product_id','mobo_portal_product_id','_mobo_portal_product_id','PortalProductId'));if($pid>0&&absint($row['portal_product_id']??0)!==$pid){return false;}$vg=self::family_guid($post_id,array('variant_guid','mobo_variant_guid','_mobo_variant_guid'));$vid=self::family_int($post_id,array('portal_variant_id','mobo_portal_variant_id','_mobo_portal_variant_id','PortalVariantId'));if(''!==$vg&&(string)($row['simple_variant_guid']??'')!==$vg){return false;}if($vid>0&&absint($row['simple_portal_variant_id']??0)!==$vid){return false;}return true;}
		$row=self::proof_variant_state_row($post_id);if(!is_array($row)){return false;}$vg=Mobo_Core_Remote_Identity_Policy::is_valid($resolved_guid)?sanitize_text_field((string)$resolved_guid):self::family_guid($post_id,array('variant_guid','mobo_variant_guid','_mobo_variant_guid'));$pid=self::family_int($post_id,array('portal_variant_id','mobo_portal_variant_id','_mobo_portal_variant_id','PortalVariantId'));$parent=absint(wp_get_post_parent_id($post_id));$pg=Mobo_Core_Remote_Identity_Policy::is_valid($resolved_parent_guid)?sanitize_text_field((string)$resolved_parent_guid):($parent>0?self::legacy_scalar($parent,'product_guid'):'');$stored_pg=self::legacy_scalar($post_id,'product_guid');if(''!==$stored_pg&&$stored_pg!==$pg){return false;}if((string)($row['variant_guid']??'')!==$vg||(string)($row['product_guid']??'')!==$pg||absint($row['woo_product_id']??0)!==$parent){return false;}if($pid>0&&absint($row['portal_variant_id']??0)!==$pid){return false;}$ppid=self::family_int($post_id,array('portal_product_id','mobo_portal_product_id','_mobo_portal_product_id','PortalProductId'));if($ppid>0){$prow=self::proof_product_state_row($parent);if(!is_array($prow)||absint($prow['portal_product_id']??0)!==$ppid){return false;}}return true;
	}

	/**
	 * Bounded normalization before the global identity proof: collapse exact
	 * duplicate identity rows, mark objects whose duplicate rows disagree and
	 * objects whose alias keys carry different values.
	 *
	 * @return array{progress:bool,deduped:int,rowsRemoved:int,marked:int,blockers:array}
	 */
	private static function normalize_global_blockers() {
		$out = array( 'progress' => false, 'deduped' => 0, 'rowsRemoved' => 0, 'marked' => 0, 'blockers' => array() );
		if ( ! class_exists( 'Mobo_Core_Migration_Quarantine' ) ) { return $out; }
		$limit = class_exists( 'Mobo_Core_Migration' ) && Mobo_Core_Migration::is_accelerated_context() ? 200 : 50;
		$dedupe = Mobo_Core_Migration_Quarantine::dedupe_exact_duplicate_meta( array_keys( self::managed_keys() ), 'identity', $limit );
		if ( '' !== $dedupe['error'] ) { $out['blockers'] = array( 'duplicate_normalization_error' => 1 ); return $out; }
		if ( ! empty( $dedupe['full'] ) ) { $out['blockers'] = array( 'quarantine_capacity_reached' => 1 ); return $out; }
		$out['deduped'] = $dedupe['deduped']; $out['rowsRemoved'] = $dedupe['rowsRemoved']; $out['marked'] = $dedupe['marked'];
		if ( $dedupe['deduped'] > 0 || $dedupe['marked'] > 0 || ! empty( $dedupe['more'] ) ) { $out['progress'] = true; return $out; }
		foreach ( array( array( 'variant_guid', 'mobo_variant_guid', '_mobo_variant_guid' ), array( 'portal_product_id', 'mobo_portal_product_id', '_mobo_portal_product_id', 'PortalProductId' ), array( 'portal_variant_id', 'mobo_portal_variant_id', '_mobo_portal_variant_id', 'PortalVariantId' ) ) as $family ) {
			$ids = self::find_conflicting_alias_objects( $family, $limit );
			if ( null === $ids ) { $out['blockers'] = array( 'alias_conflict_query_error' => 1 ); return $out; }
			foreach ( $ids as $post_id ) {
				if ( ! Mobo_Core_Migration_Quarantine::mark( $post_id, 'identity', 'alias_conflict', $family[0] ) ) { $out['blockers'] = array( 'quarantine_capacity_reached' => 1 ); return $out; }
				$out['marked']++; $out['progress'] = true;
			}
		}
		return $out;
	}

	/** @return int[]|null */
	private static function find_conflicting_alias_objects( $keys, $limit ) {
		global $wpdb;$ph=implode(',',array_fill(0,count($keys),'%s'));$excl=self::retirement_exclusion_sql();
		$sql="SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE p.post_type IN ('product','product_variation') AND pm.meta_key IN ({$ph}) AND TRIM(pm.meta_value)<>''{$excl} GROUP BY pm.post_id HAVING COUNT(DISTINCT TRIM(pm.meta_value))>1 ORDER BY pm.post_id ASC LIMIT %d";
		$wpdb->last_error='';$ids=$wpdb->get_col($wpdb->prepare($sql,array_merge($keys,array(max(1,absint($limit))))));
		if(''!==(string)$wpdb->last_error||!is_array($ids)){return null;}
		return array_values(array_filter(array_map('absint',$ids)));
	}

	/** @return array<string,int> */
	private static function global_blockers() {
		global $wpdb;$out=array();$keys=array_keys(self::managed_keys());$ph=implode(',',array_fill(0,count($keys),'%s'));$excl=self::retirement_exclusion_sql();
		$wpdb->last_error='';$dup=$wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE p.post_type IN ('product','product_variation') AND pm.meta_key IN ({$ph}){$excl} GROUP BY pm.post_id,pm.meta_key HAVING COUNT(*)>1 LIMIT 1",$keys));if(''!==(string)$wpdb->last_error){return array('duplicate_query_error'=>1);}if(null!==$dup){$out['duplicate_identity_meta']=1;}
		/* Alias families must not disagree. Healthy databases stop at the first conflict. */
		foreach(array(array('variant_guid','mobo_variant_guid','_mobo_variant_guid'),array('portal_product_id','mobo_portal_product_id','_mobo_portal_product_id','PortalProductId'),array('portal_variant_id','mobo_portal_variant_id','_mobo_portal_variant_id','PortalVariantId')) as $family){$conf=self::has_conflicting_alias_object($family);if(null===$conf){$out['alias_conflict_query_error']=1;break;}if($conf){$out['conflicting_identity_aliases']=1;break;}}
		return $out;
	}

	/** @return bool|null */
	private static function has_conflicting_alias_object( $keys ) {
		global $wpdb;$ph=implode(',',array_fill(0,count($keys),'%s'));$excl=self::retirement_exclusion_sql();$sql="SELECT 1 FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE p.post_type IN ('product','product_variation') AND pm.meta_key IN ({$ph}) AND TRIM(pm.meta_value)<>''{$excl} GROUP BY pm.post_id HAVING COUNT(DISTINCT TRIM(pm.meta_value))>1 LIMIT 1";$wpdb->last_error='';$hit=$wpdb->get_var($wpdb->prepare($sql,$keys));return ''!==(string)$wpdb->last_error?null:null!==$hit;
	}

	/**
	 * Cleanup/residue scope exclusion: marked objects keep their (never proven)
	 * legacy rows and objects owned by another Connection are not the Default
	 * Connection's to delete. The marked count is reported separately.
	 *
	 * @return string
	 */
	private static function retirement_exclusion_sql() {
		return class_exists( 'Mobo_Core_Migration_Quarantine' ) ? Mobo_Core_Migration_Quarantine::exclusion_sql( 'pm.post_id' ) : '';
	}

	/**
	 * Post-fence re-probe of one marked object (only after the DB version is
	 * stamped, under the migration lock, in the Default Connection context).
	 *
	 * The object is cleared when it no longer carries legacy identity rows, or
	 * when its legacy identity is consistent and Custom Storage holds exactly the
	 * same identity for this Woo object (e.g. after Repair, after the conflicting
	 * copy was deleted, or after a transient mirror failure). In the last case the
	 * terminal (non-stealing) Custom bind API is used to fill only missing values;
	 * existing Custom values are never overwritten. Only then are the redundant
	 * legacy identity rows of this object removed.
	 *
	 * @param int $post_id Woo object id.
	 * @return string clear|keep|error
	 */
	public static function reprobe_quarantined_object( $post_id ) {
		global $wpdb;
		$post_id = absint( $post_id );
		if ( $post_id <= 0 || ! self::is_fenced() ) { return 'keep'; }
		self::reset_proof_batch_cache();
		$rows = self::legacy_rows_for_post( $post_id );
		if ( null === $rows ) { return 'error'; }
		if ( empty( $rows ) ) { return 'clear'; }
		$type = get_post_type( $post_id );
		if ( ! in_array( $type, array( 'product', 'product_variation' ), true ) ) { return 'clear'; }
		if ( self::object_has_malformed_identity( $post_id ) ) { return 'keep'; }
		/* merge-1122: residue of an object whose cleanup was interrupted by the U4
		 * check (its own or its parent's rows partly deleted). Every remaining legacy
		 * value agrees with Custom Storage, so the rows are redundant: release. A
		 * variation waits while its parent is still quarantined. */
		if ( ! self::cleanup_identity_conflicts( $post_id, $type ) ) {
			$parent_id = 'product_variation' === $type ? absint( wp_get_post_parent_id( $post_id ) ) : 0;
			if ( $parent_id <= 0 || ! class_exists( 'Mobo_Core_Migration_Quarantine' ) || ! Mobo_Core_Migration_Quarantine::is_marked( $parent_id ) ) {
				$expected = self::cleanup_expected_identity( $post_id, $type );
				if ( is_array( $expected ) ) {
					if ( 'product' === $type ) {
						self::repoint_map_from_dormant_owner( 'product', $expected['product_guid'], $post_id );
					} else {
						self::repoint_map_from_dormant_owner( 'variation', $expected['variant_guid'], $post_id, $expected['product_guid'] );
					}
				}
				return self::delete_legacy_identity_rows( $post_id ) ? 'clear' : 'error';
			}
		}
		$identity = self::resolve_proof_identity( $post_id, $type );
		$status = sanitize_key( (string) ( $identity['status'] ?? '' ) );
		if ( 'error' === $status ) { return 'error'; }
		if ( 'product_variation' === $type && 'missing' === $status && 'trash' === sanitize_key( (string) get_post_status( $post_id ) ) ) {
			$stale = self::trashed_variation_parent_only_residue_status( $post_id );
			if ( 'error' === $stale ) { return 'error'; }
			if ( 'stale' === $stale ) { return self::delete_legacy_identity_rows( $post_id ) ? 'clear' : 'error'; }
		}
		if ( 'ok' !== $status ) { return 'keep'; }
		$guid = sanitize_text_field( (string) ( $identity['guid'] ?? '' ) );
		if ( 'product' === $type ) {
			if ( ! self::object_matches_custom( $post_id, 'product', $guid, '' ) ) {
				$owner = self::guid_owned_by_other_object( 'product', $guid, $post_id );
				if ( null === $owner ) { return 'error'; }
				if ( $owner > 0 ) { return 'keep'; }
				$repo = new Mobo_Core_Product_State_Repository();
				if ( ! $repo->terminal_bind_product( $post_id, $guid ) ) { return 'keep'; }
				$row = $repo->get_by_woo_product_id( $post_id );
				if ( ! is_array( $row ) ) { return 'keep'; }
				$pid = self::family_int( $post_id, array( 'portal_product_id', 'mobo_portal_product_id', '_mobo_portal_product_id', 'PortalProductId' ) );
				if ( $pid > 0 && absint( $row['portal_product_id'] ?? 0 ) <= 0 ) { $repo->terminal_set_portal_product_id( $post_id, $pid ); }
				$vg = self::family_guid( $post_id, array( 'variant_guid', 'mobo_variant_guid', '_mobo_variant_guid' ) );
				$vid = self::family_int( $post_id, array( 'portal_variant_id', 'mobo_portal_variant_id', '_mobo_portal_variant_id', 'PortalVariantId' ) );
				$set_vg = ( '' !== $vg && '' === (string) ( $row['simple_variant_guid'] ?? '' ) ) ? $vg : null;
				$set_vid = ( $vid > 0 && absint( $row['simple_portal_variant_id'] ?? 0 ) <= 0 ) ? $vid : null;
				if ( null !== $set_vg || null !== $set_vid ) { $repo->terminal_set_simple_identity( $post_id, $set_vg, $set_vid ); }
				self::invalidate_product_state_cache( $post_id );
				if ( ! self::object_matches_custom( $post_id, 'product', $guid, '' ) ) { return 'keep'; }
			}
			self::repoint_map_from_dormant_owner( 'product', $guid, $post_id );
			return self::delete_legacy_identity_rows( $post_id ) ? 'clear' : 'error';
		}
		$product_guid = sanitize_text_field( (string) ( $identity['parent_guid'] ?? '' ) );
		$parent = absint( wp_get_post_parent_id( $post_id ) );
		if ( $parent <= 0 || ! Mobo_Core_Remote_Identity_Policy::is_valid( $product_guid ) ) { return 'keep'; }
		if ( class_exists( 'Mobo_Core_Migration_Quarantine' ) && Mobo_Core_Migration_Quarantine::is_marked( $parent ) ) { return 'keep'; }
		$prow = ( new Mobo_Core_Product_State_Repository() )->get_by_woo_product_id( $parent );
		if ( ! is_array( $prow ) || (string) ( $prow['product_guid'] ?? '' ) !== $product_guid ) { return 'keep'; }
		if ( ! self::object_matches_custom( $post_id, 'product_variation', $guid, $product_guid ) ) {
			$owner = self::guid_owned_by_other_object( 'variation', $guid, $post_id );
			if ( null === $owner ) { return 'error'; }
			if ( $owner > 0 ) { return 'keep'; }
			$vrepo = new Mobo_Core_Variant_State_Repository();
			if ( ! $vrepo->terminal_bind_variant( $post_id, $parent, $guid, $product_guid ) ) { return 'keep'; }
			$vrow = $vrepo->get_by_woo_variation_id( $post_id );
			$vid = self::family_int( $post_id, array( 'portal_variant_id', 'mobo_portal_variant_id', '_mobo_portal_variant_id', 'PortalVariantId' ) );
			if ( is_array( $vrow ) && $vid > 0 && absint( $vrow['portal_variant_id'] ?? 0 ) <= 0 ) { $vrepo->terminal_set_portal_variant_id( $post_id, $vid ); }
			self::invalidate_variant_state_cache( $post_id );
			if ( ! self::object_matches_custom( $post_id, 'product_variation', $guid, $product_guid ) ) { return 'keep'; }
		}
		self::repoint_map_from_dormant_owner( 'variation', $guid, $post_id, $product_guid );
		return self::delete_legacy_identity_rows( $post_id ) ? 'clear' : 'error';
	}

	/** Remove this object's (now redundant) legacy identity rows. @return bool */
	private static function delete_legacy_identity_rows( $post_id ) {
		global $wpdb;$post_id=absint($post_id);if($post_id<=0){return false;}$keys=array_keys(self::managed_keys());$ph=implode(',',array_fill(0,count($keys),'%s'));
		$wpdb->last_error='';$deleted=$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN ({$ph})",array_merge(array($post_id),$keys)));
		if(false===$deleted||''!==(string)$wpdb->last_error){return false;}wp_cache_delete($post_id,'post_meta');return true;
	}

	/** @return bool */
	private static function activate_fence() {
		$state=self::load_state();if(!empty($state['__stateLoadError'])){return false;}update_option(self::FENCE_OPTION,self::FENCE_VERSION,false);if(self::FENCE_VERSION!==absint(get_option(self::FENCE_OPTION,0))){self::record_state_error($state,'fence_marker_write_failed','fence-error');return false;}$state['fenceActive']=true;$state['fenceVersion']=self::FENCE_VERSION;$state['fenceActivatedAt']=time();$state['status']='fenced-grace';$state['blockers']=array();$state['lastError']='';if(!self::persist_state($state)){self::$fenced=true;return false;}self::$fenced=true;return true;
	}

	/** Cursor-based physical cleanup; a failed/stale checkpoint can only replay, never skip. @return array|false */
	private static function cleanup_one_batch( $cursor ) {
		global $wpdb;$cursor=absint($cursor);$keys=array_keys(self::managed_keys());$ph=implode(',',array_fill(0,count($keys),'%s'));$args=array_merge(array($cursor),$keys,array(self::cleanup_batch_size()));$excl=self::retirement_exclusion_sql();$wpdb->last_error='';$rows=$wpdb->get_results($wpdb->prepare("SELECT pm.meta_id,pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE pm.meta_id>%d AND p.post_type IN ('product','product_variation') AND pm.meta_key IN ({$ph}){$excl} ORDER BY pm.meta_id ASC LIMIT %d",$args),ARRAY_A);if(''!==(string)$wpdb->last_error){return false;}if(empty($rows)){return array('deleted'=>0,'cursor'=>$cursor);}$ids=array();$posts=array();$next=$cursor;$skip=self::cleanup_mismatched_posts($rows);if(null===$skip){return false;}foreach($rows as $row){$id=absint($row['meta_id']??0);$post_id=absint($row['post_id']??0);if($id>0){$next=max($next,$id);}if($post_id>0&&isset($skip[$post_id])){continue;}if($id>0){$ids[]=$id;}if($post_id>0){$posts[$post_id]=true;}}$ids=array_values(array_filter($ids));if(empty($ids)){return array('deleted'=>0,'cursor'=>$next,'skipped'=>count($skip));}$idph=implode(',',array_fill(0,count($ids),'%d'));$wpdb->last_error='';$deleted=$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE meta_id IN ({$idph})",$ids));if(false===$deleted||''!==(string)$wpdb->last_error){return false;}foreach(array_keys($posts) as $post_id){wp_cache_delete($post_id,'post_meta');}return array('deleted'=>absint($deleted),'cursor'=>$next);
	}

	/**
	 * Batch G U4: objects in this cleanup batch whose legacy identity no longer
	 * matches Custom Storage (written/updated after the proof). Their rows are kept
	 * and the object is quarantined for the existing post-fence re-probe instead of
	 * losing identity. Null on a read error (fail closed: no delete this batch).
	 *
	 * @param array $rows meta_id/post_id rows of the batch.
	 * @return array<int,bool>|null
	 */
	private static function cleanup_mismatched_posts( $rows ) {
		global $wpdb;
		$posts = array();
		foreach ( (array) $rows as $row ) {
			$post_id = absint( $row['post_id'] ?? 0 );
			if ( $post_id > 0 ) { $posts[ $post_id ] = true; }
		}
		if ( empty( $posts ) ) { return array(); }
		$ids = array_keys( $posts );
		self::prime_proof_batch_cache( $ids );
		$ph = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$wpdb->last_error = '';
		$types = $wpdb->get_results( $wpdb->prepare( "SELECT ID,post_type FROM {$wpdb->posts} WHERE ID IN ({$ph})", $ids ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error || ! is_array( $types ) ) { self::reset_proof_batch_cache(); return null; }
		$skip = array(); $marked = 0;
		foreach ( $types as $type_row ) {
			$post_id = absint( $type_row['ID'] ?? 0 );
			if ( $post_id <= 0 || ! self::cleanup_identity_conflicts( $post_id, sanitize_key( (string) ( $type_row['post_type'] ?? '' ) ) ) ) { continue; }
			$skip[ $post_id ] = true;
			self::proof_mark( $post_id, 'cleanup_identity_mismatch', 'legacy identity differs from Custom Storage at cleanup', $marked );
		}
		self::reset_proof_batch_cache();
		return $skip;
	}

	/**
	 * merge-1122: U4 cleanup check that tolerates the cleanup's own progress.
	 * Physical cleanup deletes legacy rows in meta_id batches, so when a batch is
	 * checked an object's own other identity rows, or its parent's product_guid,
	 * may already be gone. Comparing against that partial legacy state (as the
	 * proof-time object_matches_custom() does) quarantined almost every
	 * variation of a store. Here only a legacy value that is PRESENT and differs
	 * from Custom Storage is a conflict; a missing Custom row, a Custom row bound
	 * to another parent, or an unreadable state still is (fail closed: rows kept).
	 *
	 * @param int    $post_id Woo object id.
	 * @param string $type    product|product_variation.
	 * @return bool true = conflict (keep the rows, quarantine).
	 */
	private static function cleanup_identity_conflicts( $post_id, $type ) {
		$post_id = absint( $post_id );
		$expected = self::cleanup_expected_identity( $post_id, $type );
		if ( null === $expected ) { return true; }
		if ( false === $expected ) { return false; }
		$rows = self::legacy_rows_for_post( $post_id );
		if ( null === $rows ) { return true; }
		$map = self::managed_keys();
		foreach ( $rows as $row ) {
			$field = $map[ (string) ( $row['meta_key'] ?? '' ) ] ?? '';
			if ( '' === $field ) { continue; }
			$value = $row['meta_value'] ?? '';
			$value = is_scalar( $value ) ? trim( sanitize_text_field( (string) maybe_unserialize( $value ) ) ) : '#non-scalar';
			if ( '' === $value ) { continue; }
			$want = (string) ( $expected[ $field ] ?? '' );
			if ( 'portal_product_id' === $field || 'portal_variant_id' === $field ) {
				if ( ! preg_match( '/^[0-9]+$/', $value ) ) { return true; }
				if ( 0 === absint( $value ) ) { continue; }
				if ( (string) absint( $value ) !== $want ) { return true; }
				continue;
			}
			if ( $value !== $want ) { return true; }
		}
		return false;
	}

	/**
	 * Custom Storage identity a legacy row of this object must agree with.
	 * Null = no usable Custom row (conflict); false = not a product object.
	 *
	 * @return array<string,string>|null|false
	 */
	private static function cleanup_expected_identity( $post_id, $type ) {
		if ( 'product' === $type ) {
			$row = self::proof_product_state_row( $post_id );
			if ( ! is_array( $row ) || ! Mobo_Core_Remote_Identity_Policy::is_valid( (string) ( $row['product_guid'] ?? '' ) ) ) { return null; }
			return array(
				'product_guid'      => (string) $row['product_guid'],
				'variant_guid'      => (string) ( $row['simple_variant_guid'] ?? '' ),
				'portal_product_id' => (string) absint( $row['portal_product_id'] ?? 0 ),
				'portal_variant_id' => (string) absint( $row['simple_portal_variant_id'] ?? 0 ),
			);
		}
		if ( 'product_variation' !== $type ) { return false; }
		$row = self::proof_variant_state_row( $post_id );
		if ( ! is_array( $row ) || ! Mobo_Core_Remote_Identity_Policy::is_valid( (string) ( $row['variant_guid'] ?? '' ) ) || ! Mobo_Core_Remote_Identity_Policy::is_valid( (string) ( $row['product_guid'] ?? '' ) ) ) { return null; }
		$parent = absint( wp_get_post_parent_id( $post_id ) );
		if ( $parent <= 0 || absint( $row['woo_product_id'] ?? 0 ) !== $parent ) { return null; }
		$prow = self::proof_product_state_row( $parent );
		return array(
			'product_guid'      => (string) $row['product_guid'],
			'variant_guid'      => (string) $row['variant_guid'],
			'portal_variant_id' => (string) absint( $row['portal_variant_id'] ?? 0 ),
			'portal_product_id' => is_array( $prow ) ? (string) absint( $prow['portal_product_id'] ?? 0 ) : '0',
		);
	}

	const MOD_REPROBE_BATCH = 200;

	/**
	 * Audit #85: re-check objects whose post was modified since the proof started
	 * (the cursor-based final proof only sees rows after the cursor). Bounded, with
	 * a (post_modified_gmt, ID) cursor kept in the state. Mismatches are marked.
	 *
	 * @param array $state Worker state (cursor fields updated in place).
	 * @return bool|null True when no modified object is left, false to continue, null on error.
	 */
	private static function reprobe_modified_since_proof( &$state ) {
		global $wpdb;
		$since = absint( $state['proofStartedAt'] ?? 0 );
		if ( $since <= 0 ) { $since = time() - 7 * DAY_IN_SECONDS; } /* proof started before this build recorded it */
		$after_mod = (string) ( $state['modReprobeAt'] ?? gmdate( 'Y-m-d H:i:s', $since - 1 ) );
		$after_id  = absint( $state['modReprobeId'] ?? 0 );
		/* Objects owned by another Connection are not this worker's. */
		$excl = class_exists( 'Mobo_Core_Migration_Quarantine' ) ? Mobo_Core_Migration_Quarantine::foreign_exclusion_sql( 'ID' ) : '';
		$wpdb->last_error = '';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT ID, post_type, post_modified_gmt FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND ( post_modified_gmt > %s OR ( post_modified_gmt = %s AND ID > %d ) ){$excl} ORDER BY post_modified_gmt ASC, ID ASC LIMIT %d",
			$after_mod, $after_mod, $after_id, self::MOD_REPROBE_BATCH
		), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) { return null; }
		if ( empty( $rows ) ) { return true; }
		$ids = array_map( 'absint', wp_list_pluck( $rows, 'ID' ) );
		self::prime_proof_batch_cache( $ids );
		$marked = 0;
		foreach ( $rows as $row ) {
			$post_id = absint( $row['ID'] );
			$state['modReprobeAt'] = (string) $row['post_modified_gmt'];
			$state['modReprobeId'] = $post_id;
			if ( class_exists( 'Mobo_Core_Migration_Quarantine' ) && Mobo_Core_Migration_Quarantine::is_marked( $post_id ) ) { continue; }
			/* Store-owned products (no Mobo identity) have no Custom row by design. */
			if ( ! class_exists( 'Mobo_Core_Product_Identity_Policy' ) || ! Mobo_Core_Product_Identity_Policy::is_mobo_object_id( $post_id ) ) { continue; }
			if ( self::object_matches_custom( $post_id, sanitize_key( (string) $row['post_type'] ) ) ) { continue; }
			self::proof_mark( $post_id, 'modified_after_proof', 'legacy identity changed after the proof page and differs from Custom Storage', $marked );
		}
		self::reset_proof_batch_cache();
		$state['modifiedReprobeMarked'] = absint( $state['modifiedReprobeMarked'] ?? 0 ) + $marked;
		return count( $rows ) < self::MOD_REPROBE_BATCH;
	}

	/** Fast boolean residue probe used by prerequisite/complete gates. @return bool|null */
	private static function has_physical_residue() {
		global $wpdb;$keys=array_keys(self::managed_keys());$ph=implode(',',array_fill(0,count($keys),'%s'));$excl=self::retirement_exclusion_sql();$wpdb->last_error='';$hit=$wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE p.post_type IN ('product','product_variation') AND pm.meta_key IN ({$ph}){$excl} LIMIT 1",$keys));if(''!==(string)$wpdb->last_error){return null;}return null!==$hit;
	}

	/** Durable terminal prerequisite with request-local zero-residue caching. @return bool */
	public static function is_physically_retired() {
		if(!self::is_fenced()){return false;}$incomplete_now=microtime(true);if(self::negative_fence_fresh(self::$incomplete_at,$incomplete_now)){return false;}$state=self::load_state();if(empty($state['complete'])){if(empty($state['__stateLoadError'])){self::$incomplete_at=$incomplete_now;}return false;}if(self::$zero_residue_verified){return true;}$has=self::has_physical_residue();if(null===$has||$has){return false;}self::$zero_residue_verified=true;return true;
	}

	/** @return int|null */
	public static function physical_residue_count() {
		global $wpdb;$keys=array_keys(self::managed_keys());$ph=implode(',',array_fill(0,count($keys),'%s'));$excl=self::retirement_exclusion_sql();$wpdb->last_error='';$count=$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE p.post_type IN ('product','product_variation') AND pm.meta_key IN ({$ph}){$excl}",$keys));return ''!==(string)$wpdb->last_error?null:absint($count);
	}

	/** Reset request-local proof snapshot. @return void */
	private static function reset_proof_batch_cache() {
		self::$proof_legacy_scope=array();self::$proof_legacy_rows=array();self::$proof_legacy_first=array();self::$proof_product_scope=array();self::$proof_product_rows=array();self::$proof_variant_scope=array();self::$proof_variant_rows=array();self::$proof_map_scope=array();self::$proof_map_rows=array();
	}

	/** Set-based snapshot for one bounded proof page plus its parents. @return bool */
	private static function prime_proof_batch_cache( $post_ids ) {
		global $wpdb;self::reset_proof_batch_cache();$post_ids=array_values(array_unique(array_filter(array_map('absint',(array)$post_ids))));if(empty($post_ids)){return true;}
		if(function_exists('_prime_post_caches')){_prime_post_caches($post_ids,false,false);}
		$parents=array();foreach($post_ids as $post_id){if('product_variation'===get_post_type($post_id)){$parent=absint(wp_get_post_parent_id($post_id));if($parent>0){$parents[$parent]=true;}}}
		$scope=array_values(array_unique(array_merge($post_ids,array_keys($parents))));if(function_exists('_prime_post_caches')&&!empty($parents)){_prime_post_caches(array_keys($parents),false,false);}/* Do not prime the full WordPress postmeta cache here. Identity proof already snapshots only the managed keys below; retaining full meta for dozens of pages in one accelerated request caused unbounded request memory growth on large catalogs. */
		foreach($scope as $id){self::$proof_legacy_scope[$id]=true;self::$proof_product_scope[$id]=true;self::$proof_variant_scope[$id]=true;}
		$keys=array_keys(self::managed_keys());$idph=implode(',',array_fill(0,count($scope),'%d'));$keyph=implode(',',array_fill(0,count($keys),'%s'));$args=array_merge($scope,$keys);$wpdb->last_error='';
		$rows=$wpdb->get_results($wpdb->prepare("SELECT post_id,meta_id,meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$idph}) AND meta_key IN ({$keyph}) ORDER BY post_id ASC,meta_id ASC",$args),ARRAY_A);if(''!==(string)$wpdb->last_error||!is_array($rows)){return false;}
		foreach($rows as $row){$id=absint($row['post_id']??0);$key=(string)($row['meta_key']??'');if($id<=0||''===$key){continue;}self::$proof_legacy_rows[$id][]=$row;if(!isset(self::$proof_legacy_first[$id])||!array_key_exists($key,self::$proof_legacy_first[$id])){self::$proof_legacy_first[$id][$key]=$row['meta_value']??'';}}
		$connection_id=self::connection_id();if($connection_id<=0){return false;}
		$pt=Mobo_Core_Storage_Schema::table_name('products');$wpdb->last_error='';$prows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$pt} WHERE connection_id=%d AND woo_product_id IN ({$idph})",array_merge(array($connection_id),$scope)),ARRAY_A);if(''!==(string)$wpdb->last_error||!is_array($prows)){return false;}foreach($prows as $row){$id=absint($row['woo_product_id']??0);if($id>0){self::$proof_product_rows[$id]=$row;}}
		$vt=Mobo_Core_Storage_Schema::table_name('variants');$wpdb->last_error='';$vrows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$vt} WHERE connection_id=%d AND woo_variation_id IN ({$idph})",array_merge(array($connection_id),$scope)),ARRAY_A);if(''!==(string)$wpdb->last_error||!is_array($vrows)){return false;}foreach($vrows as $row){$id=absint($row['woo_variation_id']??0);if($id>0){self::$proof_variant_rows[$id]=$row;}}
		$map_connection_id=self::default_connection_id();if($map_connection_id<=0){return false;}$map=Mobo_Core_Product_Map::table_name();$wpdb->last_error='';$mrows=$wpdb->get_results($wpdb->prepare("SELECT id,remote_guid,parent_remote_guid,wp_post_id,object_type FROM {$map} WHERE connection_id=%d AND wp_post_id IN ({$idph}) AND object_type IN ('product','variation') ORDER BY id ASC",array_merge(array($map_connection_id),$scope)),ARRAY_A);if(''!==(string)$wpdb->last_error||!is_array($mrows)){return false;}foreach($scope as $id){self::$proof_map_scope[$id]=true;}foreach($mrows as $row){$id=absint($row['wp_post_id']??0);$type=sanitize_key((string)($row['object_type']??''));if($id>0&&''!==$type){self::$proof_map_rows[$id.'|'.$type][]=$row;}}
		return true;
	}

	/** @return array|null */
	private static function proof_product_state_row( $post_id ) {$post_id=absint($post_id);if(isset(self::$proof_product_scope[$post_id])){return self::$proof_product_rows[$post_id]??null;}return (new Mobo_Core_Product_State_Repository())->get_by_woo_product_id($post_id);}
	/** @return array|null */
	private static function proof_variant_state_row( $post_id ) {$post_id=absint($post_id);if(isset(self::$proof_variant_scope[$post_id])){return self::$proof_variant_rows[$post_id]??null;}return (new Mobo_Core_Variant_State_Repository())->get_by_woo_variation_id($post_id);}
	/** After a mirror, force verification to read the newly persisted row. @return void */
	private static function invalidate_product_state_cache( $post_id ) {$post_id=absint($post_id);unset(self::$proof_product_scope[$post_id],self::$proof_product_rows[$post_id]);}
	/** @return void */
	private static function invalidate_variant_state_cache( $post_id ) {$post_id=absint($post_id);unset(self::$proof_variant_scope[$post_id],self::$proof_variant_rows[$post_id]);}

	/** @return array|null */
	private static function legacy_rows_for_post( $post_id ) {
		global $wpdb;$post_id=absint($post_id);if(isset(self::$proof_legacy_scope[$post_id])){return self::$proof_legacy_rows[$post_id]??array();}$keys=array_keys(self::managed_keys());$ph=implode(',',array_fill(0,count($keys),'%s'));$args=array_merge(array($post_id),$keys);$wpdb->last_error='';$rows=$wpdb->get_results($wpdb->prepare("SELECT post_id,meta_id,meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN ({$ph}) ORDER BY meta_id ASC",$args),ARRAY_A);return ''!==(string)$wpdb->last_error||!is_array($rows)?null:$rows;
	}

	/** @return string */
	private static function legacy_scalar( $post_id, $key ) {global $wpdb;$post_id=absint($post_id);$key=(string)$key;if(isset(self::$proof_legacy_scope[$post_id])){$v=self::$proof_legacy_first[$post_id][$key]??'';return is_scalar($v)?sanitize_text_field((string)maybe_unserialize($v)):'';}$wpdb->last_error='';$v=$wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s ORDER BY meta_id ASC LIMIT 1",$post_id,$key));return is_scalar($v)?sanitize_text_field((string)maybe_unserialize($v)):'';}
	/** @return string */
	private static function family_guid( $post_id, $keys ) {foreach($keys as $key){$v=self::legacy_scalar($post_id,$key);if(Mobo_Core_Remote_Identity_Policy::is_valid($v)){return $v;}}return '';}
	/** @return int */
	private static function family_int( $post_id, $keys ) {foreach($keys as $key){$v=self::legacy_scalar($post_id,$key);if(preg_match('/^[0-9]+$/',$v)&&absint($v)>0){return absint($v);}}return 0;}

	/** Reject non-empty legacy identity values that cannot be represented canonically. @return bool */
	private static function object_has_malformed_identity( $post_id ) {
		$rows=self::legacy_rows_for_post($post_id);if(null===$rows){return true;}foreach($rows as $row){$key=(string)($row['meta_key']??'');$raw=trim((string)maybe_unserialize($row['meta_value']??''));if(''===$raw){continue;}$family=self::managed_keys()[$key]??'';if(in_array($family,array('product_guid','variant_guid'),true)){if(!Mobo_Core_Remote_Identity_Policy::is_valid(sanitize_text_field($raw))){return true;}}elseif(in_array($family,array('portal_product_id','portal_variant_id'),true)){if(!preg_match('/^[0-9]+$/',$raw)||absint($raw)<=0){return true;}}}return false;
	}

	/** @return array */
	private static function load_state() {
		global $wpdb;
		$base=array('status'=>'pending','proofCursor'=>0,'proofComplete'=>false,'cleanupCursor'=>0,'fenceActive'=>false,'fenceVersion'=>0,'fenceActivatedAt'=>0,'cleanedRows'=>0,'physicalResidue'=>null,'complete'=>false,'lastError'=>'','blockers'=>array(),'stateRevision'=>0,'__persistedStateJson'=>null,'__stateLoadError'=>false);
		if(!class_exists('Mobo_Core_Storage_Schema')||!Mobo_Core_Storage_Schema::is_ready()){return $base;}
		$table=Mobo_Core_Storage_Schema::table_name('runtime');$wpdb->last_error='';
		$row=$wpdb->get_row($wpdb->prepare("SELECT state_json FROM {$table} WHERE connection_id=0 AND worker_name=%s LIMIT 1",self::WORKER_NAME),ARRAY_A);
		if(''!==trim((string)$wpdb->last_error)){$base['__stateLoadError']=true;return $base;}
		if(!is_array($row)){return $base;}
		$json=(string)($row['state_json']??'');$base['__persistedStateJson']=$json;
		$decoded=json_decode($json,true);if(!is_array($decoded)){$base['__stateLoadError']=true;return $base;}
		$out=array_merge($base,$decoded);$out['__persistedStateJson']=$json;$out['__stateLoadError']=false;return $out;
	}
	/** CAS-persist worker state so stale lock owners cannot overwrite newer progress. @return bool */
	private static function persist_state( $state, $finished = false ) {
		self::$negative_fence_at = 0.0;
		self::$incomplete_at = 0.0;
		if ( class_exists( 'Mobo_Core_Migration' ) && ! Mobo_Core_Migration::accelerated_slice_lock_is_valid() ) { return false; }
		if ( ! empty( $state['__stateLoadError'] ) ) { return false; }
		global $wpdb;if(!class_exists('Mobo_Core_Storage_Schema')||!Mobo_Core_Storage_Schema::is_ready()){return false;}
		$table=Mobo_Core_Storage_Schema::table_name('runtime');$now=current_time('mysql',true);$expected_raw=$state['__persistedStateJson']??null;
		unset($state['__persistedStateJson'],$state['__stateLoadError']);$state['stateRevision']=absint($state['stateRevision']??0)+1;
		$json=wp_json_encode($state);if(!is_string($json)){return false;}$finished_at=$finished?$now:'';$cursor=(string)absint($state['proofCursor']??0);$error=sanitize_key((string)($state['lastError']??''));
		if(null===$expected_raw){$sql="INSERT IGNORE INTO {$table} (connection_id,worker_name,last_started_at,last_finished_at,last_cursor,consecutive_failures,circuit_state,last_error_code,state_json,created_at,updated_at) VALUES (0,%s,%s,NULLIF(%s,''),%s,0,'closed',%s,%s,%s,%s)";return 1===absint($wpdb->query($wpdb->prepare($sql,self::WORKER_NAME,$now,$finished_at,$cursor,$error,$json,$now,$now)));}
		$sql="UPDATE {$table} SET last_started_at=%s,last_finished_at=IF(%s='',last_finished_at,%s),last_cursor=%s,last_error_code=%s,state_json=%s,updated_at=%s WHERE connection_id=0 AND worker_name=%s AND BINARY state_json=BINARY %s";
		return 1===absint($wpdb->query($wpdb->prepare($sql,$now,$finished_at,$finished_at,$cursor,$error,$json,$now,self::WORKER_NAME,(string)$expected_raw)));
	}

	/** @return void */
	private static function record_state_error( $state, $error, $status ) { $state['status']=sanitize_key((string)$status);$state['lastError']=sanitize_key((string)$error);self::persist_state($state); }
}
