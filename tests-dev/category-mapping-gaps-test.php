<?php
/**
 * Standalone test (fix-category-map-1122): category-mapping gaps.
 *
 *  F1 name/parent conflict with another GUID's term: created disambiguated, one bad row never keeps
 *     the snapshot incomplete (rejected + reported), retirement still runs.
 *  F2 legacy connection_id=0 rows merged into the Default (manual_term_id kept); Default writes merge
 *     first, so the ownership migration can never hit the unique key.
 *  F3 pending recategorize selects only the effective Connection's products.
 *  F4 an empty / sharply shrunken Source list is held until confirmed; nothing retired meanwhile.
 *  F5 a manual mapping is never destroyed on read; only delete_product_cat clears it (reported).
 *  F6 "mapping required" + unmapped GUID records category_unmapped; saving the mapping resolves it.
 *  F7 per-Connection request options, Default-only term-meta fallback, connection-scoped ownership SQL,
 *     atomic manual mapping upsert, failed save is reported.
 *
 * Run: php tests-dev/category-mapping-gaps-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
require __DIR__ . '/sqlite-wpdb-stub.php';

$GLOBALS['wpdb'] = new Sqlite_Test_WPDB();
$wpdb            = $GLOBALS['wpdb'];
$wpdb->pdo->exec( "CREATE TABLE wp_mobo_category_map (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL DEFAULT 0, remote_guid TEXT NOT NULL, manual_term_id INTEGER NOT NULL DEFAULT 0, synced_term_id INTEGER NOT NULL DEFAULT 0, remote_name TEXT NOT NULL DEFAULT '', remote_slug TEXT NOT NULL DEFAULT '', remote_url TEXT NULL, parent_remote_guid TEXT NOT NULL DEFAULT '', created_at TEXT, updated_at TEXT, UNIQUE(connection_id, remote_guid))" );
$wpdb->pdo->exec( 'CREATE TABLE wp_term_taxonomy (term_taxonomy_id INTEGER PRIMARY KEY AUTOINCREMENT, term_id INTEGER, taxonomy TEXT)' );
$wpdb->pdo->exec( "CREATE TABLE wp_mobo_products (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL DEFAULT 0, woo_product_id INTEGER, product_guid TEXT DEFAULT '')" );
$wpdb->upsert_targets['wp_mobo_category_map'] = 'connection_id, remote_guid';

$GLOBALS['t_cid']          = 5;
$GLOBALS['t_owner_ready']  = false;
$GLOBALS['t_settings']     = array();
$GLOBALS['t_options']      = array( 'default_product_cat' => 1 );
$GLOBALS['t_terms']        = array();   // id => array(name, parent, slug)
$GLOBALS['t_term_meta']    = array();
$GLOBALS['t_post_meta']    = array();
$GLOBALS['t_object_terms'] = array();
$GLOBALS['t_next_term']    = 100;
$GLOBALS['t_get_term_fails'] = false;
$GLOBALS['t_problems']     = array();
$GLOBALS['t_resolved']     = array();

class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data( $code = '' ) { return $this->data; }
}
class WP_Term {
	public $term_id; public $name; public $parent; public $slug; public $taxonomy = 'product_cat';
	public function __construct( $id, $row ) { $this->term_id = $id; $this->name = $row['name']; $this->parent = $row['parent']; $this->slug = $row['slug']; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_title( $v ) { return trim( preg_replace( '/[^a-z0-9\-]+/', '-', strtolower( (string) $v ) ), '-' ); }
function apply_filters( $tag, $value ) { return $value; }
function current_time( $type, $gmt = 0 ) { return gmdate( 'Y-m-d H:i:s' ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function untrailingslashit( $v ) { return rtrim( (string) $v, '/\\' ); }
function trailingslashit( $v ) { return rtrim( (string) $v, '/\\' ) . '/'; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['t_options'][ $k ] ); return true; }
function get_term_meta( $id, $k, $single = false ) { return isset( $GLOBALS['t_term_meta'][ $id ][ $k ] ) ? $GLOBALS['t_term_meta'][ $id ][ $k ] : ''; }
function update_term_meta( $id, $k, $v ) { $GLOBALS['t_term_meta'][ $id ][ $k ] = (string) $v; return true; }
function delete_term_meta( $id, $k ) { unset( $GLOBALS['t_term_meta'][ $id ][ $k ] ); return true; }
function get_post_meta( $id, $k, $single = false ) { return isset( $GLOBALS['t_post_meta'][ $id ][ $k ] ) ? $GLOBALS['t_post_meta'][ $id ][ $k ] : ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['t_post_meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['t_post_meta'][ $id ][ $k ] ); return true; }
function wp_get_object_terms( $id, $tax, $args = array() ) { return isset( $GLOBALS['t_object_terms'][ $id ] ) ? $GLOBALS['t_object_terms'][ $id ] : array(); }
function wp_set_object_terms( $id, $terms, $tax, $append = false ) { $GLOBALS['t_object_terms'][ $id ] = array_values( array_map( 'intval', (array) $terms ) ); return $terms; }
function wp_delete_object_term_relationships( $id, $tax ) { $GLOBALS['t_object_terms'][ $id ] = array(); }
function term_exists( $term, $tax = '' ) { return isset( $GLOBALS['t_terms'][ absint( $term ) ] ) ? array( 'term_id' => absint( $term ) ) : null; }
function get_term( $id, $tax = '' ) {
	if ( $GLOBALS['t_get_term_fails'] ) { return new WP_Error( 'db', 'transient' ); }
	$id = absint( $id );
	return isset( $GLOBALS['t_terms'][ $id ] ) ? new WP_Term( $id, $GLOBALS['t_terms'][ $id ] ) : null;
}
function get_term_by( $field, $value, $tax ) {
	foreach ( $GLOBALS['t_terms'] as $id => $row ) { if ( 'slug' === $field && $row['slug'] === $value ) { return new WP_Term( $id, $row ); } }
	return false;
}
function get_terms( $args ) {
	$out = array();
	foreach ( $GLOBALS['t_terms'] as $id => $row ) {
		if ( isset( $args['meta_query'][0]['key'] ) && get_term_meta( $id, $args['meta_query'][0]['key'], true ) !== $args['meta_query'][0]['value'] ) { continue; }
		if ( isset( $args['name'] ) && $row['name'] !== $args['name'] ) { continue; }
		if ( isset( $args['parent'] ) && absint( $row['parent'] ) !== absint( $args['parent'] ) ) { continue; }
		$out[] = ( isset( $args['fields'] ) && 'ids' === $args['fields'] ) ? $id : new WP_Term( $id, $row );
	}
	return isset( $args['number'] ) && $args['number'] > 0 ? array_slice( $out, 0, $args['number'] ) : $out;
}
function t_add_term( $name, $parent = 0, $slug = '' ) {
	$id = $GLOBALS['t_next_term']++;
	$GLOBALS['t_terms'][ $id ] = array( 'name' => $name, 'parent' => $parent, 'slug' => '' !== $slug ? $slug : sanitize_title( $name ) . '-' . $id );
	$GLOBALS['wpdb']->pdo->exec( "INSERT INTO wp_term_taxonomy (term_id, taxonomy) VALUES ({$id}, 'product_cat')" );
	return $id;
}
function wp_insert_term( $name, $tax, $args = array() ) {
	$parent = absint( $args['parent'] ?? 0 );
	foreach ( $GLOBALS['t_terms'] as $id => $row ) {
		if ( $row['name'] === $name && absint( $row['parent'] ) === $parent ) {
			return new WP_Error( 'term_exists', 'A term with the name provided already exists with this parent.', $id );
		}
	}
	return array( 'term_id' => t_add_term( $name, $parent, (string) ( $args['slug'] ?? '' ) ) );
}
function wp_update_term( $id, $tax, $args ) {
	if ( ! isset( $GLOBALS['t_terms'][ $id ] ) ) { return new WP_Error( 'invalid_term', 'missing' ); }
	foreach ( $GLOBALS['t_terms'] as $other => $row ) {
		if ( $other !== $id && isset( $args['name'] ) && $row['name'] === $args['name'] && absint( $row['parent'] ) === absint( $args['parent'] ?? $GLOBALS['t_terms'][ $id ]['parent'] ) ) {
			return new WP_Error( 'duplicate_term_slug', 'duplicate' );
		}
	}
	foreach ( array( 'name', 'parent', 'slug' ) as $k ) { if ( isset( $args[ $k ] ) ) { $GLOBALS['t_terms'][ $id ][ $k ] = $args[ $k ]; } }
	return array( 'term_id' => $id );
}
function wp_delete_term( $id, $tax ) {
	unset( $GLOBALS['t_terms'][ $id ] );
	$GLOBALS['wpdb']->pdo->exec( 'DELETE FROM wp_term_taxonomy WHERE term_id = ' . absint( $id ) );
	return true;
}

class Mobo_Core_Settings {
	public static function get( $k, $d = null ) { return array_key_exists( $k, $GLOBALS['t_settings'] ) ? $GLOBALS['t_settings'][ $k ] : $d; }
	public static function update( $k, $v, $a = false ) { $GLOBALS['t_settings'][ $k ] = $v; return true; }
	public static function enabled( $k, $d = '0' ) { return '1' === (string) self::get( $k, $d ); }
}
class Mobo_Core_Connection_Context { public static function get_effective_connection_id() { return $GLOBALS['t_cid']; } }
class Mobo_Core_Connection_Repository {
	public static function get_default() { return array( 'id' => 5 ); }
	public static function connection_ownership_ready() { return $GLOBALS['t_owner_ready']; }
}
class Mobo_Core_Durable_State_Policy {
	public static function update_term_meta_verified( $id, $k, $v ) { update_term_meta( $id, $k, $v ); return (string) get_term_meta( $id, $k, true ) === (string) $v; }
}
class Mobo_Core_Problem_Report {
	public static function record( $code, $args = array() ) { $GLOBALS['t_problems'][] = array( 'code' => $code, 'guid' => (string) ( $args['remote_guid'] ?? '' ), 'cid' => absint( $args['connection_id'] ?? 0 ), 'title' => (string) ( $args['title'] ?? '' ) ); return 'id'; }
	public static function resolve( $code, $key, $cid = 0 ) { $GLOBALS['t_resolved'][] = $code . '|' . $key; return 1; }
}
class Mobo_Core_Storage_Schema { public static function table_name( $k ) { return 'wp_mobo_' . $k; } }

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-remote-identity-policy.php';
require $inc . 'class-mobo-core-category-assignment-policy.php';
require $inc . 'class-mobo-core-category-map.php';
require $inc . 'class-mobo-core-category-sync.php';
require $inc . 'class-mobo-core-recategorize-queue.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
function map_row( $cid, $guid ) {
	return $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT * FROM wp_mobo_category_map WHERE connection_id = %d AND remote_guid = %s', $cid, $guid ), ARRAY_A );
}
function problems( $code, $guid = null ) {
	return array_values( array_filter( $GLOBALS['t_problems'], static function ( $p ) use ( $code, $guid ) { return $p['code'] === $code && ( null === $guid || $p['guid'] === $guid ); } ) );
}
function reset_state() {
	$GLOBALS['wpdb']->pdo->exec( 'DELETE FROM wp_mobo_category_map' );
	$GLOBALS['t_problems'] = array();
	$GLOBALS['t_resolved'] = array();
	$GLOBALS['t_cid'] = 5;
	$GLOBALS['t_owner_ready'] = false;
	Mobo_Core_Category_Map::reset_request_state();
}

/* ---------------------------------------------------------------- F1 */
echo "F1 name/parent conflict\n";
reset_state();
$sync = new Mobo_Core_Category_Sync();
$r1 = $sync->sync_categories_payload( array( array( 'categoryGuid' => 'cat-a', 'title' => 'Shoes' ) ) );
check( ! empty( $r1['complete'] ), 'first category created, snapshot complete' );
$term_a = absint( map_row( 5, 'cat-a' )['synced_term_id'] ?? 0 );
check( $term_a > 0 && 'Shoes' === $GLOBALS['t_terms'][ $term_a ]['name'], 'term "Shoes" synced for GUID A' );

$r2 = $sync->sync_categories_payload( array(
	array( 'categoryGuid' => 'cat-a', 'title' => 'Shoes' ),
	array( 'categoryGuid' => 'cat-b', 'title' => 'Shoes' ),
	array( 'categoryGuid' => 'cat-c' ), // GUID-only row: no title
) );
$term_b = absint( map_row( 5, 'cat-b' )['synced_term_id'] ?? 0 );
check( $term_b > 0 && $term_b !== $term_a, 'GUID B with the same name/parent got its own term (was term_id=0 forever)' );
check( isset( $GLOBALS['t_terms'][ $term_b ] ) && 'Shoes (2)' === $GLOBALS['t_terms'][ $term_b ]['name'], 'created under a disambiguated name' );
check( '1' === get_term_meta( $term_b, 'mobo_name_disambiguated', true ) && 'cat-b' === get_term_meta( $term_b, 'category_guid', true ), 'identity + disambiguation marker persisted' );
check( ! empty( $r2['complete'] ) && 0 === $r2['skipped'], 'snapshot complete although one row has no title' );
check( array( 'cat-c' ) === $r2['rejected'], 'the bad row is rejected and reported in the result' );
check( 1 === count( problems( 'category_term_conflict', 'cat-b' ) ), 'disambiguation recorded as a problem' );
$active = Mobo_Core_Settings::get( 'mobo_core_category_mapping_active_guids', array() );
check( in_array( 'cat-c', $active, true ) && in_array( 'cat-b', $active, true ), 'active list ran (rejected GUID still present, never retired)' );

$r3 = $sync->sync_categories_payload( array( array( 'categoryGuid' => 'cat-a', 'title' => 'Shoes' ), array( 'categoryGuid' => 'cat-b', 'title' => 'Shoes' ) ) );
check( ! empty( $r3['complete'] ) && 'Shoes (2)' === $GLOBALS['t_terms'][ $term_b ]['name'], 'next snapshot keeps the disambiguated term, complete' );
check( array( 'cat-a', 'cat-b' ) === Mobo_Core_Settings::get( 'mobo_core_category_mapping_active_guids' ), 'active list follows the complete snapshot again (rejected GUID gone once absent)' );

$GLOBALS['t_term_meta'][ $term_b ]['mobo_sync_incomplete'] = '1';
$r4 = $sync->upsert_category( array( 'categoryGuid' => 'cat-b', 'title' => 'Shoes' ) );
check( empty( $r4['incomplete'] ) && 'Shoes (2)' === $GLOBALS['t_terms'][ $term_b ]['name'], 'incomplete-repair path keeps the disambiguated name (no perpetual conflict)' );

/* ---------------------------------------------------------------- F2 */
echo "F2 legacy connection_id=0 rows\n";
reset_state();
$now = gmdate( 'Y-m-d H:i:s' );
$wpdb->pdo->exec( "INSERT INTO wp_mobo_category_map (connection_id, remote_guid, manual_term_id, synced_term_id, remote_name, created_at, updated_at) VALUES (0, 'g-x', 7, 0, 'Legacy X', '{$now}', '{$now}'), (5, 'g-x', 0, 9, '', '{$now}', '{$now}'), (0, 'g-y', 3, 4, 'Y', '{$now}', '{$now}'), (5, 'g-z', 8, 2, 'Z', '{$now}', '{$now}'), (0, 'g-z', 6, 0, 'Legacy Z', '{$now}', '{$now}')" );
check( true === Mobo_Core_Category_Map::merge_unowned_rows( 5 ), 'merge reports no unowned row left' );
check( '0' === (string) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_mobo_category_map WHERE connection_id = 0' ), 'no connection_id=0 rows remain (ownership UPDATE can no longer hit the unique key)' );
$x = map_row( 5, 'g-x' );
check( 7 === absint( $x['manual_term_id'] ) && 9 === absint( $x['synced_term_id'] ) && 'Legacy X' === $x['remote_name'], 'collision merged: legacy manual_term_id kept, Default synced kept, empty name filled' );
$z = map_row( 5, 'g-z' );
check( 8 === absint( $z['manual_term_id'] ) && 'Z' === $z['remote_name'], 'Default row\'s own manual mapping wins over the legacy one' );
check( 3 === absint( map_row( 5, 'g-y' )['manual_term_id'] ?? 0 ), 'non-colliding legacy row adopted as is' );
check( true === Mobo_Core_Category_Map::merge_unowned_rows( 5 ), 'idempotent' );

reset_state();
$wpdb->pdo->exec( "INSERT INTO wp_mobo_category_map (connection_id, remote_guid, manual_term_id, synced_term_id, created_at, updated_at) VALUES (0, 'g-w', 3, 0, '{$now}', '{$now}')" );
$keep_term = t_add_term( 'Mapped W' );
$map = new Mobo_Core_Category_Map();
check( true === $map->update_manual_mapping( 'g-w', $keep_term ), 'Default mapping save while legacy rows exist succeeds' );
check( '1' === (string) $wpdb->get_var( "SELECT COUNT(*) FROM wp_mobo_category_map WHERE remote_guid = 'g-w'" ) && $keep_term === absint( map_row( 5, 'g-w' )['manual_term_id'] ?? 0 ), 'no duplicate row: the legacy row was merged first, then updated' );

reset_state();
$wpdb->pdo->exec( "INSERT INTO wp_mobo_category_map (connection_id, remote_guid, manual_term_id, synced_term_id, created_at, updated_at) VALUES (0, 'g-v', 3, 0, '{$now}', '{$now}')" );
$GLOBALS['t_cid'] = 6;
check( true === $map->update_manual_mapping( 'g-v', $keep_term ), 'a non-Default Connection writes its own row' );
check( 1 === absint( $wpdb->get_var( "SELECT COUNT(*) FROM wp_mobo_category_map WHERE connection_id = 0 AND remote_guid = 'g-v'" ) ), 'and leaves the legacy row to the Default / migration' );
$src = file_get_contents( $inc . 'class-mobo-core-migration.php' );
check( false !== strpos( $src, 'Mobo_Core_Category_Map::merge_unowned_rows( $default_id )' ), 'ownership migration merges the category map before assigning connection ids' );

/* ---------------------------------------------------------------- F3 */
echo "F3 pending recategorize per Connection\n";
reset_state();
$wpdb->pdo->exec( "INSERT INTO wp_posts (ID, post_type, post_status) VALUES (501, 'product', 'publish'), (502, 'product', 'publish'), (503, 'product', 'publish')" );
foreach ( array( 501, 502, 503 ) as $pid ) {
	$wpdb->pdo->exec( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES ({$pid}, 'mobo_category_fallback_pending', '1')" );
}
$wpdb->pdo->exec( "INSERT INTO wp_mobo_products (connection_id, woo_product_id, product_guid) VALUES (5, 501, 'p1'), (6, 502, 'p2'), (5, 503, 'p3')" );
$queue = new Mobo_Core_Recategorize_Queue();
$mode  = new ReflectionProperty( $queue, 'mode' );
$mode->setAccessible( true );
$mode->setValue( $queue, Mobo_Core_Recategorize_Queue::MODE_PENDING );
$count = new ReflectionMethod( $queue, 'count_items' );
$count->setAccessible( true );
$next  = new ReflectionMethod( $queue, 'get_next_item_ids' );
$next->setAccessible( true );
check( 2 === $count->invoke( $queue ), 'Connection 5 counts only its two pending products' );
check( array( 501, 503 ) === $next->invoke( $queue, 0, 50 ), 'Connection 5 selects only its own pending products' );
$GLOBALS['t_cid'] = 6;
check( array( 502 ) === $next->invoke( $queue, 0, 50 ), 'Connection 6 selects only product 502' );

/* ---------------------------------------------------------------- F4 */
echo "F4 empty / shrunken Source list\n";
reset_state();
check( Mobo_Core_Category_Sync::is_suspicious_shrink( 1, 0 ), 'empty list with an active category is suspicious' );
check( ! Mobo_Core_Category_Sync::is_suspicious_shrink( 0, 0 ), 'empty list with nothing active is fine' );
check( Mobo_Core_Category_Sync::is_suspicious_shrink( 40, 10 ) && ! Mobo_Core_Category_Sync::is_suspicious_shrink( 40, 25 ), 'sharp drop (>50 % of >=20) held; moderate drop applied' );
check( ! Mobo_Core_Category_Sync::is_suspicious_shrink( 10, 2 ), 'small catalogs only hold an empty list' );

$GLOBALS['t_settings']['mobo_core_category_mapping_active_guids'] = array( 'cat-a', 'cat-b' );
$sync = new Mobo_Core_Category_Sync();
$synced_before = absint( $wpdb->get_var( 'SELECT COUNT(*) FROM wp_mobo_category_map WHERE synced_term_id > 0' ) );
$wpdb->pdo->exec( "INSERT INTO wp_mobo_category_map (connection_id, remote_guid, synced_term_id, created_at, updated_at) VALUES (5, 'cat-a', {$term_a}, '{$now}', '{$now}'), (5, 'cat-b', {$term_b}, '{$now}', '{$now}')" );
$empty = $sync->sync_categories_payload( array( 'data' => array() ) );
check( empty( $empty['complete'] ) && ! empty( $empty['held'] ), 'empty snapshot with active categories is held (not complete)' );
check( 2 === absint( $wpdb->get_var( 'SELECT COUNT(*) FROM wp_mobo_category_map WHERE synced_term_id > 0' ) ), 'nothing retired' );
check( array( 'cat-a', 'cat-b' ) === Mobo_Core_Settings::get( 'mobo_core_category_mapping_active_guids' ), 'active list unchanged' );
check( 1 === count( problems( 'category_snapshot_held' ) ), 'held snapshot reported' );
$mapping_only = $sync->load_categories_for_mapping_payload( array( 'data' => array() ) );
check( empty( $mapping_only['complete'] ) && ! empty( $mapping_only['held'] ), 'mapping-only load of an empty list is held too' );
$hold_option = 'mobo_core_category_snapshot_shrink_hold_c5';
$GLOBALS['t_options'][ $hold_option ]['first_at'] = time() - 601;
$confirmed = $sync->sync_categories_payload( array( 'data' => array() ) );
check( ! empty( $confirmed['complete'] ) && 2 === $confirmed['retired'], 'the same list confirmed >= 10 min later is applied (retired by absence)' );
check( in_array( 'category_snapshot_held|categories', $GLOBALS['t_resolved'], true ), 'held-snapshot problem resolved' );
$admin_src = file_get_contents( $inc . 'class-mobo-core-admin.php' );
check( false !== strpos( $admin_src, "if ( \$active_snapshot_at > 0 && ! empty( \$active_set ) ) {" ), 'admin mapping list is not filtered by an empty active set' );

/* ---------------------------------------------------------------- F5 */
echo "F5 manual mapping never destroyed on read\n";
reset_state();
$manual = t_add_term( 'Merchant Shoes' );
$map    = new Mobo_Core_Category_Map();
check( $map->update_manual_mapping( 'g-m', $manual ), 'manual mapping saved' );
$GLOBALS['t_get_term_fails'] = true;
$map2 = new Mobo_Core_Category_Map();
check( 0 === $map2->get_manual_term_id( 'g-m' ), 'transient get_term failure: lookup misses ...' );
$GLOBALS['t_get_term_fails'] = false;
check( $manual === absint( map_row( 5, 'g-m' )['manual_term_id'] ), '... but the mapping is kept' );
check( 0 === count( problems( 'category_manual_mapping_missing' ) ), 'no problem for an unconfirmed (transient) miss' );

unset( $GLOBALS['t_terms'][ $manual ] ); // gone from the object cache view AND from term_taxonomy
$wpdb->pdo->exec( 'DELETE FROM wp_term_taxonomy WHERE term_id = ' . $manual );
$map3 = new Mobo_Core_Category_Map();
check( 0 === $map3->get_manual_term_id( 'g-m' ) && $manual === absint( map_row( 5, 'g-m' )['manual_term_id'] ), 'confirmed-missing term: mapping still not cleared on read' );
check( 1 === count( problems( 'category_manual_mapping_missing', 'g-m' ) ), 'confirmed-missing term reported' );
check( 1 === Mobo_Core_Category_Map::on_product_cat_deleted( $manual ), 'delete_product_cat hook clears the mapping' );
check( 0 === absint( map_row( 5, 'g-m' )['manual_term_id'] ) && 1 === count( problems( 'category_manual_mapping_removed', 'g-m' ) ), 'cleared and reported' );
$main_src = file_get_contents( dirname( $inc ) . '/mobo-core.php' );
check( false !== strpos( $main_src, "add_action( 'delete_product_cat', 'mobo_core_category_map_term_deleted', 10, 1 );" ), 'hook registered at bootstrap' );

$kept = t_add_term( 'Kept' );
check( $map->update_manual_mapping( 'g-k', $kept ), 'mapping to an existing term saved' );
check( false === $map->update_manual_mapping( 'g-k', 999999 ), 'mapping to a missing term is a failed save ...' );
check( $kept === absint( map_row( 5, 'g-k' )['manual_term_id'] ), '... and never silently clears the existing mapping' );

/* ---------------------------------------------------------------- F6 */
echo "F6 mapping required + unmapped category\n";
reset_state();
$GLOBALS['t_settings']['mobo_core_category_mapping_enabled']  = '1';
$GLOBALS['t_settings']['mobo_core_category_mapping_required'] = '1';
$sync = new Mobo_Core_Category_Sync();
$res  = $sync->assign_product_categories( 701, array( array( 'categoryGuid' => 'g-unmapped' ) ), true, true );
check( 'mapping-required-missing' === $res['source'], 'product left in its fallback category' );
check( 1 === count( problems( 'category_unmapped', 'g-unmapped' ) ), 'category_unmapped recorded for the GUID' );
$sync->assign_product_categories( 702, array( array( 'categoryGuid' => 'g-unmapped' ) ), true, true );
check( 1 === count( problems( 'category_unmapped', 'g-unmapped' ) ), 'recorded once per GUID per request' );
$target = t_add_term( 'Target' );
( new Mobo_Core_Category_Map() )->update_manual_mapping( 'g-unmapped', $target );
check( in_array( 'category_unmapped|g-unmapped', $GLOBALS['t_resolved'], true ), 'saving the mapping resolves it' );
$GLOBALS['t_settings']['mobo_core_category_mapping_required'] = '0';

/* ---------------------------------------------------------------- F7 */
echo "F7 per-Connection state and scoping\n";
reset_state();
unset( $GLOBALS['t_options']['mobo_core_category_sync_request_c5'], $GLOBALS['t_options']['mobo_core_category_sync_request_c6'] );
$GLOBALS['t_options']['mobo_core_category_sync_request'] = array( 'at' => time() - 100, 'guids' => array( 'legacy' ) );
check( array( 'legacy' ) === ( Mobo_Core_Category_Sync::get_category_sync_request()['guids'] ?? null ), 'Default reads a request written by an older build' );
$GLOBALS['t_cid'] = 6;
check( array() === Mobo_Core_Category_Sync::get_category_sync_request(), 'another Connection does not see the Default\'s request' );
Mobo_Core_Category_Sync::request_category_sync( array( 'g6' ) );
check( isset( $GLOBALS['t_options']['mobo_core_category_sync_request_c6'] ), 'request stored per Connection' );
Mobo_Core_Category_Sync::mark_early_refresh_attempt();
check( Mobo_Core_Category_Sync::early_refresh_attempt_at() > 0 && ! isset( $GLOBALS['t_options']['mobo_core_category_early_refresh_attempt_at'] ), 'early refresh attempt stored per Connection' );
$GLOBALS['t_cid'] = 5;
check( 0 === Mobo_Core_Category_Sync::early_refresh_attempt_at(), 'Default has its own early refresh timer' );
Mobo_Core_Category_Sync::clear_category_sync_request( time() );
check( ! isset( $GLOBALS['t_options']['mobo_core_category_sync_request'] ) && isset( $GLOBALS['t_options']['mobo_core_category_sync_request_c6'] ), 'clearing the Default request leaves Connection 6\'s' );
$ps_src = file_get_contents( $inc . 'class-mobo-core-product-sync.php' );
check( false === strpos( $ps_src, "get_option( 'mobo_core_category_early_refresh_attempt_at'" ), 'product sync no longer uses the global early-refresh option' );

$legacy_term = t_add_term( 'Legacy GUID term' );
update_term_meta( $legacy_term, 'category_guid', 'g-legacy' );
$GLOBALS['t_cid'] = 6;
check( 0 === ( new Mobo_Core_Category_Sync() )->find_term_id_by_guid( 'g-legacy' ), 'non-Default Connection never adopts a term by legacy GUID meta' );
$GLOBALS['t_cid'] = 5;
$wpdb->pdo->exec( "INSERT INTO wp_mobo_category_map (connection_id, remote_guid, synced_term_id, created_at, updated_at) VALUES (6, 'g-legacy', {$legacy_term}, '{$now}', '{$now}')" );
check( 0 === ( new Mobo_Core_Category_Sync() )->find_term_id_by_guid( 'g-legacy' ), 'Default does not adopt a term another Connection owns' );
$wpdb->pdo->exec( "DELETE FROM wp_mobo_category_map WHERE connection_id = 6" );
check( $legacy_term === ( new Mobo_Core_Category_Sync() )->find_term_id_by_guid( 'g-legacy' ), 'Default still resolves legacy GUID meta' );

$other_term = t_add_term( 'Other connection manual' );
$wpdb->pdo->exec( "INSERT INTO wp_mobo_category_map (connection_id, remote_guid, manual_term_id, created_at, updated_at) VALUES (6, 'g-other', {$other_term}, '{$now}', '{$now}')" );
$owned = new ReflectionMethod( 'Mobo_Core_Category_Sync', 'mobo_owned_category_ids' );
$owned->setAccessible( true );
check( ! in_array( $other_term, $owned->invoke( new Mobo_Core_Category_Sync(), 801, array( $other_term ) ), true ), 'a term mapped only by another Connection is not Mobo-owned here (merchant category kept)' );

$cm_src = file_get_contents( $inc . 'class-mobo-core-category-map.php' );
check( false !== strpos( $cm_src, 'ON DUPLICATE KEY UPDATE manual_term_id = VALUES(manual_term_id)' ) && false === strpos( $cm_src, "SELECT id FROM {\$table} WHERE connection_id=%d AND remote_guid = %s LIMIT 1\",\n\t\t\t\t\$connection_id,\n\t\t\t\t\$guid\n\t\t\t)\n\t\t);\n\n\t\tif ( \$existing_id )" ), 'manual mapping is one atomic upsert (no SELECT-then-INSERT race)' );
check( false !== strpos( $admin_src, '$this->category_mapping_save_failures[] = $remote_guid;' ), 'admin mapping save collects failures and reports them' );

echo "\n{$checks} checks, {$failures} failures\n";
exit( $failures > 0 ? 1 : 0 );
