<?php
/**
 * Batch C: queue backlogs inherited from 10.33.67 after the forced update.
 *
 *  [1] one-time chunked dedupe of the pending event backlog through the exact
 *      enqueue merge rule (authoritative full-variant snapshots, single variant,
 *      single product); unsafe groups (newer version on an older row, equal
 *      version with another payload, non-coalescible) untouched; processing /
 *      failed / done never changed; high-water mark; one-time; deadline/resume;
 *  [2] "Retry failed webhooks" extends expires_at like the automatic retry;
 *  [3] health counts only recent, not expired, actionable failures;
 *  [4] Action Scheduler health counts are limited to group mobo-core (+7 days
 *      for failed);
 *  [5] image rows stuck in 'processing' without a lease are reclaimed;
 *  [6] ownership adoption UPDATE is chunked; legacy cron cleanup also removes
 *      events scheduled with arguments and keeps the live order-submission hook.
 *
 * Real plugin SQL against SQLite (sqlite-wpdb-stub.php).
 * Run: php tests-dev/queue-backlog-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['t_options'] = array();
$GLOBALS['t_failures'] = 0;
$GLOBALS['t_checks']   = 0;
$GLOBALS['t_as_args']  = array();
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function current_time( $type, $gmt = 0 ) { return gmdate( 'Y-m-d H:i:s' ); }
function wp_generate_uuid4() { return sprintf( '%08x-0000-4000-8000-%012x', mt_rand(), mt_rand() ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t_options'] ) ? $GLOBALS['t_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['t_options'][ $k ] ); return true; }
function apply_filters( $tag, $v ) { return $v; }
function wp_clear_scheduled_hook( $hook, $args = array() ) {
	$cron = get_option( 'cron', array() );
	$key  = md5( serialize( $args ) );
	foreach ( $cron as $ts => $events ) {
		if ( is_array( $events ) && isset( $events[ $hook ][ $key ] ) ) {
			unset( $cron[ $ts ][ $hook ][ $key ] );
			if ( empty( $cron[ $ts ][ $hook ] ) ) { unset( $cron[ $ts ][ $hook ] ); }
			if ( empty( $cron[ $ts ] ) ) { unset( $cron[ $ts ] ); }
		}
	}
	update_option( 'cron', $cron );
}
function as_get_scheduled_actions( $args, $return = 'ids' ) { $GLOBALS['t_as_args'][] = $args; return array( 1, 2 ); }
class WP_Error { private $c; public function __construct( $c = '', $m = '' ) { $this->c = $c; } public function get_error_code() { return $this->c; } }
function is_wp_error( $t ) { return $t instanceof WP_Error; }
final class Mobo_Core_Connection_Context { public static function get_effective_connection_id() { return 1; } }
final class Mobo_Core_Settings {
	public static function get_int( $k, $d, $min = 0, $max = PHP_INT_MAX ) { return (int) $d; }
	public static function get( $k, $d = '' ) { return $d; }
}
final class Mobo_Core_Logger { public static function error( $m, $c = array() ) {} public static function warning( $m, $c = array() ) {} }

function t_check( $cond, $label ) {
	$GLOBALS['t_checks']++;
	echo ( $cond ? '  ok   - ' : '  FAIL - ' ) . $label . "\n";
	if ( ! $cond ) { $GLOBALS['t_failures']++; }
}
function t_same( $e, $a, $label ) { t_check( $e === $a, $label . ( $e === $a ? '' : ' (expected ' . var_export( $e, true ) . ', got ' . var_export( $a, true ) . ')' ) ); }

require __DIR__ . '/sqlite-wpdb-stub.php';
$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-environment.php';
require $inc . 'class-mobo-core-request-deadline.php';
require $inc . 'class-mobo-core-ordering-policy.php';
require $inc . 'class-mobo-core-product-delta.php';
require $inc . 'class-mobo-core-sync-event-store.php';
require $inc . 'class-mobo-core-image-queue.php';
require $inc . 'class-mobo-core-health-reporter.php';
require $inc . 'class-mobo-core-maintenance.php';
require $inc . 'class-mobo-core-migration.php';

$wpdb = new Sqlite_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$wpdb->pdo->exec( "CREATE TABLE wp_mobo_sync_events (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL DEFAULT 0, event_uuid TEXT NOT NULL, remote_event_id TEXT NOT NULL DEFAULT '', event_type TEXT NOT NULL, entity_type TEXT NOT NULL DEFAULT '', entity_guid TEXT NOT NULL DEFAULT '', sync_id TEXT NOT NULL DEFAULT '', event_version TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'pending', try_count INTEGER NOT NULL DEFAULT 0, next_retry_at TEXT NULL, locked_until TEXT NULL, claim_token TEXT NOT NULL DEFAULT '', expires_at TEXT NULL, payload_json TEXT NOT NULL DEFAULT '{}', progress_json TEXT NULL, last_error TEXT NULL, source TEXT NOT NULL DEFAULT 'webhook', created_at TEXT NOT NULL, updated_at TEXT NOT NULL)" );

$store = new Mobo_Core_Sync_Event_Store();

function t_fresh_deadline() {
	$now = microtime( true );
	Mobo_Core_Request_Deadline::reset( array( 'start' => $now, 'limit' => 30, 'budget' => 24.0, 'deadline' => $now + 24.0 ) );
}
function t_ev( $fields ) {
	global $wpdb;
	static $n = 0;
	$n++;
	$now = gmdate( 'Y-m-d H:i:s' );
	$row = array_merge( array( 'connection_id' => 1, 'event_uuid' => 'u-' . $n, 'event_type' => 'ProductUpdated', 'entity_type' => 'product', 'entity_guid' => 'g-' . $n, 'status' => 'pending', 'payload_json' => '{}', 'created_at' => $now, 'updated_at' => $now ), $fields );
	$wpdb->insert( 'wp_mobo_sync_events', $row );
	return (int) $wpdb->insert_id;
}
function t_status( $id ) { global $wpdb; $r = $wpdb->row( 'wp_mobo_sync_events', $id ); return isset( $r['status'] ) ? $r['status'] : ''; }
function t_pending( $guid ) { global $wpdb; return (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_mobo_sync_events WHERE status='pending' AND entity_guid='" . $guid . "'" ); }
function t_reset() { global $wpdb; $wpdb->pdo->exec( 'DELETE FROM wp_mobo_sync_events' ); $GLOBALS['t_options'] = array(); }
function auth_payload( $rev, $extra = array() ) { return json_encode( array_merge( array( 'productId' => 'P', 'variantListAuthoritative' => true, 'desiredStateMode' => 'replace', 'variants' => array( array( 'id' => 'V1', 'price' => $rev ), array( 'id' => 'V2', 'price' => $rev ) ) ), $extra ) ); }
function var_payload( $vid, $price ) { return json_encode( array( 'productId' => 'P', 'variants' => array( array( 'variantId' => $vid, 'price' => $price ) ) ) ); }

/* ================================================================== */
echo "[1] One-time backlog dedupe through the enqueue merge rule\n";
t_reset();
t_fresh_deadline();
/* A: authoritative full-variant snapshots of one product, versions 10 < 11 < 12. */
$a1 = t_ev( array( 'event_type' => 'UpdateVariant', 'entity_type' => 'product', 'entity_guid' => 'A', 'event_version' => '10', 'payload_json' => auth_payload( 10 ) ) );
$a2 = t_ev( array( 'event_type' => 'UpdateVariant', 'entity_type' => 'product', 'entity_guid' => 'A', 'event_version' => '11', 'payload_json' => auth_payload( 11 ) ) );
$a3 = t_ev( array( 'event_type' => 'UpdateVariant', 'entity_type' => 'product', 'entity_guid' => 'A', 'event_version' => '12', 'payload_json' => auth_payload( 12 ) ) );
/* B: single-variant UpdateVariant without versions (arrival order). */
$b1 = t_ev( array( 'event_type' => 'UpdateVariant', 'entity_type' => 'variant', 'entity_guid' => 'B', 'payload_json' => var_payload( 'B', 1 ) ) );
$b2 = t_ev( array( 'event_type' => 'UpdateVariant', 'entity_type' => 'variant', 'entity_guid' => 'B', 'payload_json' => var_payload( 'B', 2 ) ) );
/* C: an OLDER row carries the NEWER version -> untouched. */
$c1 = t_ev( array( 'entity_guid' => 'C', 'event_version' => '9', 'payload_json' => '{"data":{"id":"C","price":9}}' ) );
$c2 = t_ev( array( 'entity_guid' => 'C', 'event_version' => '5', 'payload_json' => '{"data":{"id":"C","price":5}}' ) );
/* D: equal version, different payload -> untouched (enqueue would fail the row). */
$d1 = t_ev( array( 'entity_guid' => 'D', 'event_version' => '7', 'payload_json' => '{"data":{"id":"D","price":1}}' ) );
$d2 = t_ev( array( 'entity_guid' => 'D', 'event_version' => '7', 'payload_json' => '{"data":{"id":"D","price":2}}' ) );
/* E: product-keyed UpdateVariant WITHOUT the authoritative flag -> not coalescible. */
$e1 = t_ev( array( 'event_type' => 'UpdateVariant', 'entity_type' => 'product', 'entity_guid' => 'E', 'event_version' => '1', 'payload_json' => var_payload( 'E1', 1 ) ) );
$e2 = t_ev( array( 'event_type' => 'UpdateVariant', 'entity_type' => 'product', 'entity_guid' => 'E', 'event_version' => '2', 'payload_json' => var_payload( 'E2', 2 ) ) );
/* F: single product ProductUpdated with a processing and a failed older row. */
$f0 = t_ev( array( 'entity_guid' => 'F', 'event_version' => '1', 'status' => 'processing', 'locked_until' => gmdate( 'Y-m-d H:i:s', time() + 300 ), 'payload_json' => '{"data":{"id":"F"}}' ) );
$f1 = t_ev( array( 'entity_guid' => 'F', 'event_version' => '2', 'status' => 'failed', 'payload_json' => '{"data":{"id":"F","x":2}}' ) );
$f2 = t_ev( array( 'entity_guid' => 'F', 'event_version' => '3', 'payload_json' => '{"data":{"id":"F","x":3}}' ) );
$f3 = t_ev( array( 'entity_guid' => 'F', 'event_version' => '4', 'payload_json' => '{"data":{"id":"F","x":4}}' ) );
/* G: equal version and equivalent payload (replay of the older pending row). */
$g1 = t_ev( array( 'entity_guid' => 'G', 'event_version' => '3', 'payload_json' => '{"data":{"id":"G","p":1}}' ) );
$g2 = t_ev( array( 'entity_guid' => 'G', 'event_version' => '3', 'payload_json' => '{"data":{"id":"G","p":1}}' ) );
/* H: product delta -> never coalesced. */
$h1 = t_ev( array( 'entity_guid' => 'H', 'event_version' => '1', 'payload_json' => '{"delta":true,"data":{"id":"H"}}' ) );
$h2 = t_ev( array( 'entity_guid' => 'H', 'event_version' => '2', 'payload_json' => '{"delta":true,"data":{"id":"H"}}' ) );

$res = $store->maybe_dedupe_pending_backlog( microtime( true ) + 10 );
$st  = Mobo_Core_Sync_Event_Store::backlog_dedupe_status();
t_same( 'done', $res['status'], 'pass completes in one slice' );
t_same( array( 'done', 'done', 'pending' ), array( t_status( $a1 ), t_status( $a2 ), t_status( $a3 ) ), 'authoritative snapshots: only the newest (v12) stays pending' );
$prog = json_decode( (string) $wpdb->get_var( "SELECT progress_json FROM wp_mobo_sync_events WHERE id={$a1}" ), true );
$t_ok_reason = is_array( $prog ) && ! empty( $prog['superseded'] ) && 'newer-desired-state' === $prog['reason'];
t_check( $t_ok_reason, '  superseded rows carry the same forensic progress as enqueue coalescing' );
t_same( array( 'done', 'pending' ), array( t_status( $b1 ), t_status( $b2 ) ), 'single-variant events: arrival-order merge' );
t_same( array( 'pending', 'pending' ), array( t_status( $c1 ), t_status( $c2 ) ), 'older row with newer version: group untouched' );
t_same( array( 'pending', 'pending' ), array( t_status( $d1 ), t_status( $d2 ) ), 'equal version + different payload: untouched (no new failed row)' );
t_same( array( 'pending', 'pending' ), array( t_status( $e1 ), t_status( $e2 ) ), 'non-authoritative product-keyed UpdateVariant: untouched' );
t_same( array( 'processing', 'failed', 'done', 'pending' ), array( t_status( $f0 ), t_status( $f1 ), t_status( $f2 ), t_status( $f3 ) ), 'processing and failed rows are never changed; pending v3 superseded by v4' );
t_same( 1, t_pending( 'G' ), 'equivalent replay: one pending row left' );
t_same( array( 'pending', 'pending' ), array( t_status( $h1 ), t_status( $h2 ) ), 'product-delta rows: untouched' );
t_same( 5, (int) $st['merged'], 'merged count: 2 (A) + 1 (B) + 1 (F) + 1 (G)' );
t_check( (int) $st['skipped'] >= 3, '  unsafe groups recorded as skipped' );

/* One-time: rows arriving later are left to enqueue's own coalescing. */
$late1 = t_ev( array( 'entity_guid' => 'L', 'event_version' => '1', 'payload_json' => '{"data":{"id":"L"}}' ) );
$late2 = t_ev( array( 'entity_guid' => 'L', 'event_version' => '2', 'payload_json' => '{"data":{"id":"L","v":2}}' ) );
$res   = $store->maybe_dedupe_pending_backlog( microtime( true ) + 10 );
t_same( 'done', $res['status'], 'second call: already done' );
t_same( 2, t_pending( 'L' ), '  and changes nothing anymore' );

/* High-water mark: groups whose rows all arrived after the first run are ignored. */
t_reset();
$x1 = t_ev( array( 'entity_guid' => 'X', 'event_version' => '1', 'payload_json' => '{"data":{"id":"X"}}' ) );
$res = $store->maybe_dedupe_pending_backlog( microtime( true ) - 1 ); // records the high-water mark only
$x2 = t_ev( array( 'entity_guid' => 'X', 'event_version' => '2', 'payload_json' => '{"data":{"id":"X","v":2}}' ) );
$x3 = t_ev( array( 'entity_guid' => 'X', 'event_version' => '3', 'payload_json' => '{"data":{"id":"X","v":3}}' ) );
$res = $store->maybe_dedupe_pending_backlog( microtime( true ) + 10 );
t_same( 3, t_pending( 'X' ), 'rows above the recorded high-water mark are not touched by the backlog pass' );

/* Deadline / resume on many groups. */
t_reset();
for ( $g = 0; $g < 140; $g++ ) {
	t_ev( array( 'entity_guid' => 'R' . $g, 'event_version' => '1', 'payload_json' => '{"data":{"id":"R' . $g . '"}}' ) );
	t_ev( array( 'entity_guid' => 'R' . $g, 'event_version' => '2', 'payload_json' => '{"data":{"id":"R' . $g . '","v":2}}' ) );
}
$res = $store->maybe_dedupe_pending_backlog( microtime( true ) - 1 );
t_same( 0, $res['merged'], 'expired slice deadline: no group processed' );
$slices = 0;
do {
	t_fresh_deadline();
	$res = $store->maybe_dedupe_pending_backlog( microtime( true ) + 0.02 );
	$slices++;
} while ( 'done' !== $res['status'] && $slices < 500 );
$st = Mobo_Core_Sync_Event_Store::backlog_dedupe_status();
t_check( $slices > 1, 'tiny slices: work split across ' . $slices . ' calls' );
t_same( 140, (int) $st['merged'], '  and resumes to the complete result (140 rows merged)' );
t_same( 140, (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_mobo_sync_events WHERE status='pending'" ), '  one pending row per entity left' );
Mobo_Core_Request_Deadline::reset( array( 'start' => microtime( true ) - 30, 'limit' => 30, 'budget' => 24, 'deadline' => microtime( true ) - 1 ) );
t_reset();
t_ev( array( 'entity_guid' => 'Z', 'event_version' => '1', 'payload_json' => '{"data":{"id":"Z"}}' ) );
t_ev( array( 'entity_guid' => 'Z', 'event_version' => '2', 'payload_json' => '{"data":{"id":"Z","v":2}}' ) );
$store->maybe_dedupe_pending_backlog( microtime( true ) + 10 );
t_same( 2, t_pending( 'Z' ), 'request deadline already passed: nothing merged' );
t_fresh_deadline();

/* Enqueue rule itself: authoritative snapshot is coalescible, plain product UpdateVariant is not. */
$m = new ReflectionMethod( 'Mobo_Core_Sync_Event_Store', 'is_coalescible_entity_event' );
$m->setAccessible( true );
t_same( true, $m->invoke( $store, 'UpdateVariant', 'product', 'P', json_decode( auth_payload( 1 ), true ) ), 'enqueue rule: authoritative full-variant snapshot is coalescible' );
t_same( false, $m->invoke( $store, 'UpdateVariant', 'product', 'P', json_decode( var_payload( 'V', 1 ), true ) ), 'enqueue rule: delta-style product UpdateVariant stays non-coalescible' );
t_same( false, $m->invoke( $store, 'UpdateVariant', 'product', 'P', json_decode( auth_payload( 1, array( 'variantListAuthoritative' => false ) ), true ) ), 'enqueue rule: explicit false is respected' );

/* ================================================================== */
echo "\n[2] Retry failed webhooks re-arms expired rows with a fresh expiry\n";
t_reset();
$old = gmdate( 'Y-m-d H:i:s', time() - 40 * 86400 );
$r1  = t_ev( array( 'entity_guid' => 'S', 'status' => 'failed', 'try_count' => 5, 'expires_at' => $old, 'last_error' => 'Webhook event expired.', 'created_at' => $old, 'updated_at' => $old ) );
$n   = $store->retry_failed_events( 100 );
$row = $wpdb->row( 'wp_mobo_sync_events', $r1 );
t_same( 1, $n, 'one row re-armed' );
t_same( 'pending', $row['status'], '  status pending' );
t_check( Mobo_Core_Sync_Event_Store::utc_timestamp( $row['expires_at'], 0 ) > time() + 86400, '  expires_at extended into the future (not failed again as expired)' );
t_same( '0', (string) $row['try_count'], '  attempts reset' );

/* ================================================================== */
echo "\n[3] Health counts only current failures\n";
t_reset();
$ten = gmdate( 'Y-m-d H:i:s', time() - 10 * 86400 );
$fut = gmdate( 'Y-m-d H:i:s', time() + 86400 );
$past = gmdate( 'Y-m-d H:i:s', time() - 60 );
t_ev( array( 'entity_guid' => 'H1', 'status' => 'failed', 'updated_at' => gmdate( 'Y-m-d H:i:s' ), 'expires_at' => $fut ) );           // recent, live
t_ev( array( 'entity_guid' => 'H2', 'status' => 'failed', 'updated_at' => $ten, 'created_at' => $ten, 'expires_at' => $fut ) );         // old
t_ev( array( 'entity_guid' => 'H3', 'status' => 'failed', 'updated_at' => gmdate( 'Y-m-d H:i:s' ), 'expires_at' => $past ) );          // expired
t_ev( array( 'entity_guid' => 'H4', 'status' => 'failed', 'event_version' => '1', 'updated_at' => gmdate( 'Y-m-d H:i:s' ), 'expires_at' => $fut ) );
t_ev( array( 'entity_guid' => 'H4', 'status' => 'done', 'event_version' => '2' ) );                                                   // H4 superseded
$sum = $store->get_summary( true );
t_same( 4, (int) $sum['failedCount'], 'failed history: 4 rows' );
t_same( 3, (int) $sum['actionableFailedCount'], 'actionable (not superseded): 3' );
t_same( 1, (int) $sum['recentActionableFailedCount'], 'recent + not expired + actionable: 1 (reported to the Backend)' );
$rep = ( new ReflectionClass( 'Mobo_Core_Health_Reporter' ) )->newInstanceWithoutConstructor();
$qs  = new ReflectionMethod( 'Mobo_Core_Health_Reporter', 'get_webhook_queue_stats' );
$qs->setAccessible( true );
$stats = $qs->invoke( $rep );
t_same( 1, (int) $stats['failed'], 'health failedWebhookJobs uses the recent count' );

/* ================================================================== */
echo "\n[4] Action Scheduler health counts: group mobo-core only\n";
$as = new ReflectionMethod( 'Mobo_Core_Health_Reporter', 'get_action_scheduler_count' );
$as->setAccessible( true );
$GLOBALS['t_as_args'] = array();
$as->invoke( $rep, 'failed', false );
$as->invoke( $rep, 'pending', true );
$failed_args  = $GLOBALS['t_as_args'][0];
$pastdue_args = $GLOBALS['t_as_args'][1];
t_same( 'mobo-core', isset( $failed_args['group'] ) ? $failed_args['group'] : '', 'failed count filtered by group mobo-core' );
t_same( '>=', isset( $failed_args['date_compare'] ) ? $failed_args['date_compare'] : '', '  failed count limited to the last 7 days' );
t_check( isset( $failed_args['date'] ) && strtotime( $failed_args['date'] . ' UTC' ) < time() - 6 * 86400, '  window starts 7 days ago' );
t_same( 'mobo-core', isset( $pastdue_args['group'] ) ? $pastdue_args['group'] : '', 'past-due count filtered by group mobo-core' );
t_same( '<=', isset( $pastdue_args['date_compare'] ) ? $pastdue_args['date_compare'] : '', '  past-due keeps date <= now' );

/* ================================================================== */
echo "\n[5] Image rows stuck in processing without a lease are reclaimed\n";
$wpdb->pdo->exec( "DROP TABLE wp_posts" );
$wpdb->pdo->exec( "CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT DEFAULT 'product', post_status TEXT DEFAULT 'publish', post_parent INTEGER DEFAULT 0)" );
$wpdb->pdo->exec( "CREATE TABLE wp_mobo_image_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL DEFAULT 0, queue_key TEXT, product_id INTEGER, product_guid TEXT DEFAULT '', image_guid TEXT DEFAULT '', source_url TEXT, position_index INTEGER DEFAULT 0, attachment_id INTEGER DEFAULT 0, status TEXT DEFAULT 'pending', try_count INTEGER DEFAULT 0, next_retry_at TEXT NULL, locked_until TEXT NULL, last_error TEXT NULL, created_at TEXT, updated_at TEXT)" );
$wpdb->insert( 'wp_posts', array( 'ID' => 10, 'post_type' => 'product' ) );
$wpdb->insert( 'wp_postmeta', array( 'post_id' => 10, 'meta_key' => '_thumbnail_id', 'meta_value' => '99' ) );
$stale = gmdate( 'Y-m-d H:i:s', time() - 3600 );
$fresh = gmdate( 'Y-m-d H:i:s', time() - 60 );
foreach ( array( array( 'k1', null, $stale ), array( 'k2', null, $fresh ), array( 'k3', gmdate( 'Y-m-d H:i:s', time() + 600 ), $stale ) ) as $r ) {
	$wpdb->insert( 'wp_mobo_image_queue', array( 'connection_id' => 1, 'queue_key' => $r[0], 'product_id' => 10, 'source_url' => 'http://127.0.0.1/' . $r[0], 'status' => 'processing', 'locked_until' => $r[1], 'created_at' => $stale, 'updated_at' => $r[2] ) );
}
$iq      = new Mobo_Core_Image_Queue();
$claimed = $iq->claim_due_images( 10, 120 );
$keys    = array();
foreach ( $claimed as $c ) { $keys[] = (string) $wpdb->get_var( 'SELECT queue_key FROM wp_mobo_image_queue WHERE id=' . (int) $c['id'] ); }
t_same( array( 'k1' ), $keys, 'only the lease-less row older than 15 min is claimed again' );
t_same( 'processing', (string) $wpdb->get_var( "SELECT status FROM wp_mobo_image_queue WHERE queue_key='k2'" ), '  a recent lease-less row is left alone' );
t_check( null === $wpdb->get_var( "SELECT locked_until FROM wp_mobo_image_queue WHERE queue_key='k2'" ), '  ... untouched' );
t_check( (string) $wpdb->get_var( "SELECT locked_until FROM wp_mobo_image_queue WHERE queue_key='k1'" ) > gmdate( 'Y-m-d H:i:s' ), '  reclaimed row now has a live lease' );

/* ================================================================== */
echo "\n[6] Migration: chunked ownership adoption, arg-agnostic cron cleanup\n";
$wpdb->pdo->exec( "CREATE TABLE wp_own (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER NOT NULL DEFAULT 0)" );
for ( $i = 0; $i < 30; $i++ ) { $wpdb->insert( 'wp_own', array( 'connection_id' => 0 ) ); }
$wpdb->insert( 'wp_own', array( 'connection_id' => 7 ) );
$ch = new ReflectionMethod( 'Mobo_Core_Migration', 'assign_unowned_rows_chunked' );
$ch->setAccessible( true );
t_fresh_deadline();
t_same( true, $ch->invoke( null, '`wp_own`', 'wp_own', 3 ), 'chunked adoption completes' );
t_same( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_own WHERE connection_id=0' ), '  no unowned rows left' );
t_same( 1, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_own WHERE connection_id=7' ), '  rows of another Connection untouched' );
$wpdb->fail_pattern = '/UPDATE `wp_own`/';
$wpdb->insert( 'wp_own', array( 'connection_id' => 0 ) );
t_same( false, $ch->invoke( null, '`wp_own`', 'wp_own', 3 ), 'a failed UPDATE fails the pass (retried next request)' );
$wpdb->fail_pattern = '';
t_check( false !== strpos( (string) get_option( 'mobo_core_103414_connection_ownership_error', '' ), 'wp_own' ), '  error recorded for the runner' );
$src = file_get_contents( $inc . 'class-mobo-core-migration.php' );
t_check( 1 === preg_match( '/SET connection_id = %d WHERE connection_id = 0 (ORDER BY id )?LIMIT %d/', $src ) && 0 === preg_match( '/SET connection_id = %d WHERE connection_id = 0"/', $src ), '  no unbounded ownership UPDATE remains' );

$GLOBALS['t_options']['cron'] = array(
	time() + 60  => array(
		'mobo_core_webhook_cron'               => array( md5( serialize( array( 'x' ) ) ) => array( 'schedule' => false, 'args' => array( 'x' ) ) ),
		'mobo_core_queue_mobo_order_submission' => array( md5( serialize( array( 5, array() ) ) ) => array( 'schedule' => false, 'args' => array( 5, array() ) ) ),
		'woocommerce_cleanup_sessions'          => array( md5( serialize( array() ) ) => array( 'schedule' => 'daily', 'args' => array() ) ),
	),
	time() + 120 => array(
		'mobo_core_sync_cron' => array( md5( serialize( array() ) ) => array( 'schedule' => 'hourly', 'args' => array() ) ),
	),
	'version' => 2,
);
$cl = new ReflectionMethod( 'Mobo_Core_Migration', 'clear_legacy_cron_hooks' );
$cl->setAccessible( true );
$cl->invoke( null );
$hooks = array();
foreach ( get_option( 'cron' ) as $ts => $events ) { if ( is_array( $events ) ) { $hooks = array_merge( $hooks, array_keys( $events ) ); } }
sort( $hooks );
t_same( array( 'mobo_core_queue_mobo_order_submission', 'woocommerce_cleanup_sessions' ), $hooks, 'legacy hooks removed even with arguments; live order fallback and other plugins kept' );
t_check( ! in_array( 'mobo_core_queue_mobo_order_submission', Mobo_Core_Maintenance::mobo_cron_hooks(), true ), 'maintenance no longer deletes the live order-submission fallback hook' );

echo "\n" . $GLOBALS['t_checks'] . ' checks, ' . $GLOBALS['t_failures'] . ' failure(s) on PHP ' . PHP_VERSION . "\n";
exit( $GLOBALS['t_failures'] > 0 ? 1 : 0 );
