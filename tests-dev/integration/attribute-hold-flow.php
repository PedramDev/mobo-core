<?php
/**
 * Integration suite (fix-attr-hold-redesign-1122): the attribute hold, end to end, through
 * the REAL queue path (Mobo_Core_Webhook_Queue::store -> Mobo_Core_Sync_Event_Store ->
 * Mobo_Core_Webhook_Queue::process -> Product Sync), on a staging WordPress + WooCommerce.
 *
 * Run (staging only; never a production site):
 *   wp eval-file tests-dev/integration/attribute-hold-flow.php   (wp.sh <site> eval-file ...)
 * PHP 7.4 or 8.x. All inputs (incl. Persian names) live in this UTF-8 file.
 *
 * Every snapshot is delivered page by page as production-shaped webhook envelopes; the
 * queue's own deferrals and retries run (time is fast-forwarded by clearing next_retry_at;
 * recheck time by making the hold due). Scenarios: held middle page (totalCount known / 0),
 * deferrals and out-of-order pages, a completion-write failure after finalize (retry),
 * pageNumber missing, syncId missing (fallback), variable <-> simple, admin per-product
 * Repair (resync), an old redelivered ProductUpdated, an old redelivered held delta,
 * a storm of held deltas. Checked for each:
 *   (a) never sellable with bad data      (b) never blocked when clean
 *   (c) auto-release within one recheck   (d) never retire on partial data
 *   (e) bounded snapshot requests         (f) no infinite defer loop (the queue drains)
 *
 * Other pending queue rows of the site are parked for the run (next_retry_at far in the
 * future) and restored at the end (also on a fatal error).
 */

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'Mobo_Core_Attribute_Hold' ) ) {
	echo "Run with wp eval-file on a staging site with this MoboCore build.\n";
	return;
}
if ( 'staging' !== ( function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : '' ) ) {
	echo "Refusing to run: WP_ENVIRONMENT_TYPE is not 'staging'.\n";
	return;
}

global $wpdb;
$GLOBALS['ahf'] = array( 'tag' => 'ahf' . substr( md5( (string) microtime( true ) ), 0, 6 ), 'rev' => 9000, 'failures' => 0, 'checks' => 0, 'log' => array() );
$ZWNJ = "\xE2\x80\x8C";
$N    = array(
	'color'   => 'رنگ',
	'size_fa' => 'سایز',          // U+06CC
	'size_ar' => 'ساي' . 'ز',      // U+064A: collides with size_fa (same spelling)
	'red'     => 'قرمز',
	'blue'    => 'آبی',
	'green'   => 'سبز',
	'black'   => 'مشکی',
	'white'   => 'سفید',
	'gray'    => 'طوسی',
	'small'   => 'کوچک',
);

function ahf_check( $cond, $label ) {
	$GLOBALS['ahf']['checks']++;
	if ( $cond ) {
		echo "PASS {$label}\n";
	} else {
		$GLOBALS['ahf']['failures']++;
		echo "FAIL {$label}\n";
	}
}
function ahf_rev() { return ++$GLOBALS['ahf']['rev']; }
function ahf_guid( $s ) { return $GLOBALS['ahf']['tag'] . '-' . $s; }

/* ------------------------------------------------------------ payloads */
function ahf_attrs( $rows ) {
	$a = array();
	foreach ( $rows as $name => $values ) {
		$v = array();
		foreach ( $values as $value ) { $v[] = array( 'id' => md5( $name . $value ), 'value' => $value ); }
		$a[] = array( 'id' => md5( 'attr' . $name ), 'name' => $name, 'values' => $v );
	}
	return $a;
}
function ahf_variant( $pid, $key, $rows, $price = 430000, $title = '' ) {
	$attrs = array();
	foreach ( $rows as $name => $option ) { $attrs[] = array( 'name' => $name, 'option' => $option ); }
	return array( 'portalVariantId' => abs( crc32( $pid . $key ) ) % 1000000, 'variantId' => $pid . '-v-' . $key, 'productId' => $pid,
		'title' => '' !== $title ? $title : 'variant ' . $key, 'price' => $price, 'comparePrice' => null, 'stock' => 5, 'attributes' => $attrs, 'sourceStatus' => 'published', 'purchasable' => true );
}
function ahf_title( $pid ) { return 'Attribute hold flow ' . $pid; }
function ahf_pu( $pid, $rev, $attrs ) {
	return array( 'event' => 'ProductUpdated', 'sourceRevision' => $rev, 'eventId' => 'ev-' . md5( $pid . 'pu' . $rev . microtime( true ) ),
		'data' => array( 'syncId' => 'pu-' . $pid . '-' . $rev, 'schemaVersion' => '2.2', 'totalCount' => 1, 'pageNumber' => 1, 'recordPerPage' => 1, 'hasMore' => false, 'isLastPage' => true,
			'data' => array( array( 'portalProductId' => abs( crc32( $pid ) ) % 1000000, 'productId' => $pid, 'title' => ahf_title( $pid ),
				'price' => 420000, 'comparePrice' => null, 'stock' => 9, 'url' => 'http://127.0.0.1:5999/p/' . $pid,
				'attributes' => $attrs, 'images' => array(), 'imageListAuthoritative' => true, 'imageDesiredStateMode' => 'replace',
				'productCategories' => array(), 'variants' => null, 'publishedAt' => '2026-11-01T00:00:00Z',
				'sourceStatus' => 'published', 'visibility' => 'visible', 'purchasable' => true ) ) ) );
}
/** One authoritative page. $p: syncId|null (omit), page|null (omit), total, last, authoritative flag. */
function ahf_page( $pid, $rev, $attrs, $variants, $p ) {
	$data = array( 'productId' => $pid, 'totalCount' => $p['total'], 'recordPerPage' => max( 1, count( $variants ) ), 'hasMore' => ! $p['last'], 'isLastPage' => $p['last'],
		'productSourceStatus' => 'published', 'productVisibility' => 'visible', 'variantListAuthoritative' => true, 'desiredStateMode' => 'replace',
		'attributeOrderSignificant' => false, 'attributes' => $attrs, 'data' => $variants );
	if ( null !== $p['sync'] ) { $data['syncId'] = $p['sync']; }
	if ( null !== $p['page'] ) { $data['pageNumber'] = $p['page']; }
	$env = array( 'event' => 'UpdateVariant', 'sourceRevision' => $rev, 'eventId' => 'ev-' . md5( $pid . 'pg' . $rev . json_encode( $p ) . microtime( true ) ), 'data' => $data );
	if ( ! empty( $p['authoritative'] ) ) { $env['authoritative'] = true; }
	return $env;
}
/** Production single-variant webhook delta (never authoritative). */
function ahf_delta( $pid, $rev, $variants ) {
	return array( 'event' => 'UpdateVariant', 'sourceRevision' => $rev, 'eventId' => 'ev-' . md5( $pid . 'd' . $rev . microtime( true ) ),
		'data' => array( 'productId' => $pid, 'variantListAuthoritative' => false, 'totalCount' => count( $variants ), 'data' => $variants ) );
}

/* --------------------------------------------------------------- queue */
function ahf_enqueue( $env ) {
	$r = ( new Mobo_Core_Webhook_Queue() )->store( $env, $GLOBALS['ahf']['cid'] );
	if ( is_wp_error( $r ) || ! is_string( $r ) || 0 !== strpos( $r, 'event:' ) ) {
		ahf_check( false, 'enqueue ' . $env['event'] . ': ' . ( is_wp_error( $r ) ? $r->get_error_code() : wp_json_encode( $r ) ) );
		return 0;
	}
	return absint( substr( $r, 6 ) );
}
/** Drain our rows through the real processor; fast-forward deferrals; count them. */
/** Each queue pass runs like a fresh cron request (the request deadline is per request). */
function ahf_new_request() {
	$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
	$_SERVER['REQUEST_TIME']       = time();
	if ( class_exists( 'Mobo_Core_Request_Deadline' ) ) {
		foreach ( array( 'memo' => null, 'fallback_start' => null, 'stage_deadline' => 0.0 ) as $prop => $value ) {
			if ( property_exists( 'Mobo_Core_Request_Deadline', $prop ) ) {
				$r = new ReflectionProperty( 'Mobo_Core_Request_Deadline', $prop );
				$r->setAccessible( true );
				$r->setValue( null, $value );
			}
		}
	}
}
function ahf_failed_count() {
	global $wpdb;
	$t = Mobo_Core_Sync_Event_Store::table_name();
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE status = 'failed' AND payload_json LIKE %s", '%' . $wpdb->esc_like( $GLOBALS['ahf']['tag'] ) . '%' ) );
}
function ahf_drain( $max_passes = 60, $failed_before = 0 ) {
	global $wpdb;
	$t      = Mobo_Core_Sync_Event_Store::table_name();
	$like   = '%' . $wpdb->esc_like( $GLOBALS['ahf']['tag'] ) . '%';
	$defers = array();
	$passes = 0;
	$waited = 0;
	for ( ; $passes < $max_passes; $passes++ ) {
		wp_cache_flush();
		ahf_new_request();
		$res = ( new Mobo_Core_Webhook_Queue() )->process( 20, 50 );
		if ( 'locked' === ( $res['status'] ?? '' ) && $waited < 300 ) {
			/* A site worker woken before this run still owns the queue lease: wait. */
			$waited++;
			$passes--;
			sleep( 1 );
			continue;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, next_retry_at FROM {$t} WHERE status IN ('pending','processing') AND payload_json LIKE %s", $like ), ARRAY_A );
		if ( empty( $rows ) ) {
			break;
		}
		foreach ( $rows as $row ) {
			if ( null !== $row['next_retry_at'] ) {
				$defers[ $row['id'] ] = ( $defers[ $row['id'] ] ?? 0 ) + 1;
			}
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET next_retry_at = NULL, locked_until = NULL WHERE status = 'pending' AND payload_json LIKE %s", $like ) );
	}
	$failed = ahf_failed_count() - $failed_before;
	return array( 'passes' => $passes, 'drained' => $passes < $max_passes, 'maxDefers' => empty( $defers ) ? 0 : max( $defers ), 'failed' => $failed );
}
function ahf_send( $events, $label, $allow_failed = 0 ) {
	$failed_before = ahf_failed_count();
	foreach ( $events as $env ) { ahf_enqueue( $env ); }
	$d = ahf_drain( 60, $failed_before );
	ahf_check( $d['drained'] && $d['maxDefers'] <= Mobo_Core_Product_Sync::INCOMPLETE_DEFER_MAX + 1 && $d['failed'] <= $allow_failed, "(f) {$label}: queue drained in {$d['passes']} passes, max {$d['maxDefers']} deferrals, {$d['failed']} failed" );
	return $d;
}

/* --------------------------------------------------------------- state */
function ahf_pid( $guid ) {
	$sync = new Mobo_Core_Product_Sync();
	$m    = new ReflectionMethod( $sync, 'find_product_id_by_guid' );
	$m->setAccessible( true );
	return absint( $m->invoke( $sync, $guid ) );
}
/** Retire the queue rows of one test product (marks them done). */
function ahf_retire( $guid ) {
	global $wpdb;
	$t = Mobo_Core_Sync_Event_Store::table_name();
	$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'done', next_retry_at = NULL WHERE status IN ('pending','processing') AND payload_json LIKE %s", '%' . $wpdb->esc_like( '"productId":"' . $guid . '"' ) . '%' ) );
}
function ahf_pid_variation( $variant_guid ) {
	$sync = new Mobo_Core_Product_Sync();
	$m    = new ReflectionMethod( $sync, 'find_variation_id_by_guid' );
	$m->setAccessible( true );
	return absint( $m->invoke( $sync, $variant_guid ) );
}
function ahf_state( $guid ) {
	wp_cache_flush();
	$id = ahf_pid( $guid );
	$s  = array( 'id' => $id, 'hold' => null, 'sellable' => false, 'variations' => 0, 'purchasableVariations' => 0, 'type' => '' );
	if ( $id <= 0 ) { return $s; }
	$p = wc_get_product( $id );
	$s['type'] = $p ? $p->get_type() : '';
	$raw       = (string) get_post_meta( $id, '_mbcore_attribute_hold', true );
	$s['hold'] = '' === $raw ? null : json_decode( $raw, true );
	if ( $p && $p->is_type( 'variable' ) ) {
		foreach ( $p->get_children() as $kid ) {
			$v = wc_get_product( $kid );
			if ( $v && 'publish' === get_post_status( $kid ) ) {
				$s['variations']++;
				if ( $v->is_purchasable() && $v->is_in_stock() ) { $s['purchasableVariations']++; }
			}
		}
		$s['sellable'] = $s['purchasableVariations'] > 0;
	} elseif ( $p ) {
		$s['sellable'] = $p->is_purchasable() && $p->is_in_stock();
	}
	$s['marker']  = (string) get_post_meta( $id, 'mobo_sync_incomplete', true );
	$s['taints']  = array_keys( Mobo_Core_Attribute_Hold::taints( $id ) );
	$s['attrs']   = array_map( static function ( $row ) { return is_array( $row ) ? (string) ( $row['name'] ?? '' ) : ''; }, array_values( (array) get_post_meta( $id, '_product_attributes', true ) ) );
	return $s;
}
function ahf_requests( $guid ) {
	$r = Mobo_Core_Revision_Recovery::requests();
	return isset( $r[ $guid ] ) && is_array( $r[ $guid ] ) ? $r[ $guid ] : null;
}
function ahf_report_open( $guid ) {
	global $wpdb;
	$t = Mobo_Core_Problem_Report::table_name();
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE code = 'product_attribute_hold' AND status = 'open' AND remote_guid = %s", $guid ) );
}
/** Time passes until the hold's recheck is due; one cron sweep runs. */
function ahf_recheck( $guid ) {
	$id   = ahf_pid( $guid );
	$hold = Mobo_Core_Attribute_Hold::read( $id );
	if ( null === $hold ) { return array( 'requested' => 0, 'released' => 0 ); }
	$hold['recheckDueAt'] = time() - 1;
	Mobo_Core_Attribute_Hold::write( $id, $hold );
	return Mobo_Core_Attribute_Hold::sweep( 100 );
}
function ahf_minutes_pass( $guid, $seconds ) {
	/* Shift the hold's clock back (as if $seconds passed): request/problem times. */
	$id   = ahf_pid( $guid );
	$hold = Mobo_Core_Attribute_Hold::read( $id );
	if ( null === $hold ) { return; }
	foreach ( array( 'heldAt', 'at', 'lastProblemAt', 'lastRequestAt', 'recheckDueAt' ) as $k ) {
		if ( ! empty( $hold[ $k ] ) ) { $hold[ $k ] -= $seconds; }
	}
	$hold['requests'] = array_map( static function ( $t ) use ( $seconds ) { return $t - $seconds; }, (array) $hold['requests'] );
	Mobo_Core_Attribute_Hold::write( $id, $hold );
}

/* ---------------------------------------------------------------- park */
$t_events = Mobo_Core_Sync_Event_Store::table_name();
$parked   = array_map( 'absint', (array) $wpdb->get_col( "SELECT id FROM {$t_events} WHERE status IN ('pending','processing')" ) );
$park_file = WP_CONTENT_DIR . '/ahf-parked.json';
file_put_contents( $park_file, wp_json_encode( $parked ) );
if ( ! empty( $parked ) ) {
	$wpdb->query( "UPDATE {$t_events} SET next_retry_at = '2099-01-01 00:00:00' WHERE id IN (" . implode( ',', $parked ) . ')' );
}
$GLOBALS['ahf']['started'] = current_time( 'mysql', true );
register_shutdown_function(
	static function () use ( $parked, $t_events, $park_file ) {
		global $wpdb;
		if ( ! empty( $parked ) ) {
			$wpdb->query( "UPDATE {$t_events} SET next_retry_at = NULL WHERE id IN (" . implode( ',', $parked ) . ") AND next_retry_at = '2099-01-01 00:00:00'" );
		}
		@unlink( $park_file );
	}
);
/* Every event runs in THIS process (this PHP version) and no request leaves it. */
require __DIR__ . '/attribute-hold-backend-stub.php';
$default = Mobo_Core_Connection_Repository::get_default();
$GLOBALS['ahf']['cid'] = absint( $default['id'] ?? 0 );
echo 'tag ' . $GLOBALS['ahf']['tag'] . ', PHP ' . PHP_VERSION . ', parked ' . count( $parked ) . " foreign rows\n";

Mobo_Core_Connection_Context::run(
	$GLOBALS['ahf']['cid'],
	static function () use ( $N ) {
		$clean  = ahf_attrs( array( $N['color'] => array( $N['red'], $N['blue'], $N['green'], $N['black'], $N['white'], $N['gray'] ) ) );
		$bad    = ahf_attrs( array( $N['color'] => array( $N['red'], $N['blue'], $N['green'], $N['black'], $N['white'], $N['gray'] ), $N['size_fa'] => array( $N['small'] ), $N['size_ar'] => array( $N['small'] ) ) );
		$colors = array( $N['red'], $N['blue'], $N['green'], $N['black'], $N['white'], $N['gray'] );
		/* six variants in three pages of two */
		$pages  = function ( $p, $price = 430000 ) use ( $N, $colors ) {
			$out = array();
			foreach ( array_chunk( $colors, 2 ) as $i => $pair ) {
				$out[] = array( ahf_variant( $p, 'c' . ( 2 * $i ), array( $N['color'] => $pair[0] ), $price ), ahf_variant( $p, 'c' . ( 2 * $i + 1 ), array( $N['color'] => $pair[1] ), $price ) );
			}
			return $out;
		};
		$bad_page = function ( $p ) use ( $N, $colors ) {
			return array( ahf_variant( $p, 'c2', array( $N['color'] => $colors[2], $N['size_fa'] => $N['small'] ) ), ahf_variant( $p, 'c3', array( $N['color'] => $colors[3], $N['size_ar'] => $N['small'] ) ) );
		};
		/* A whole snapshot: 3 pages, syncId, pageNumbers; $order = page delivery order; $mid = replacement for page 2. */
		$snapshot = function ( $p, $attrs, $opts = array() ) use ( $pages ) {
			$o    = array_merge( array( 'sync' => 'gen-' . $p . '-' . wp_generate_password( 6, false ), 'total' => 6, 'order' => array( 1, 2, 3 ), 'mid' => null, 'midAttrs' => null, 'noPage' => false, 'noSync' => false, 'authoritative' => false, 'pages' => null ), $opts );
			$rev  = ahf_rev();
			$list = null !== $o['pages'] ? $o['pages'] : $pages( $p );
			$n    = count( $list );
			$evs  = array();
			foreach ( $o['order'] as $page ) {
				if ( $page > $n ) { continue; }
				$variants = 2 === $page && null !== $o['mid'] ? $o['mid'] : $list[ $page - 1 ];
				$a        = 2 === $page && null !== $o['midAttrs'] ? $o['midAttrs'] : $attrs;
				$evs[]    = ahf_page( $p, $rev, $a, $variants, array( 'sync' => $o['noSync'] ? null : $o['sync'], 'page' => $o['noPage'] ? null : $page, 'total' => $o['total'], 'last' => $page === $n, 'authoritative' => $o['authoritative'] ) );
			}
			return $evs;
		};
		$create = function ( $p ) use ( $clean, $snapshot ) {
			ahf_send( array( ahf_pu( $p, ahf_rev(), $clean ) ), 'create ' . $p );
			ahf_send( $snapshot( $p, $clean ), 'initial snapshot ' . $p );
			$s = ahf_state( $p );
			ahf_check( $s['id'] > 0 && null === $s['hold'] && $s['sellable'] && 6 === $s['variations'], "(b) {$p}: created clean, sellable, 6 variations" );
			return $s;
		};

		/* ---- S1 held middle page, totalCount known; fix 5 min later -> sellable without Repair */
		echo "\nS1 held middle page (totalCount 6), fix on the Source 5 min later\n";
		$p = ahf_guid( 's1' );
		$create( $p );
		ahf_send( $snapshot( $p, $clean, array( 'mid' => $bad_page( $p ), 'midAttrs' => $bad ) ), 'S1 generation with a held page 2' );
		$s = ahf_state( $p );
		ahf_check( null !== $s['hold'] && ! $s['sellable'], '(a) S1: held, not sellable' );
		ahf_check( 6 === $s['variations'] && '1' !== $s['marker'], '(d) S1: no variation retired, no incomplete marker because of the hold' );
		ahf_check( ! in_array( $N['size_ar'], $s['attrs'], true ), '(a) S1: the colliding attribute was never merged' );
		ahf_check( null === ahf_requests( $p ) || 'attribute_hold_recheck' !== ( ahf_requests( $p )['reason'] ?? '' ), '(e) S1: the held pages asked for nothing themselves' );
		ahf_minutes_pass( $p, 300 );
		ahf_send( array( ahf_delta( $p, ahf_rev(), array( ahf_variant( $p, 'c0', array( $N['color'] => $N['red'] ), 431000 ) ) ) ), 'S1 clean delta after the fix' );
		$s = ahf_state( $p );
		ahf_check( null !== $s['hold'] && $s['hold']['recheckDueAt'] <= time() + Mobo_Core_Attribute_Hold::CLEAN_DELAY + 5, '(c) S1: the clean event makes the recheck due within 2 minutes' );
		$sw = ahf_recheck( $p );
		$rq = ahf_requests( $p );
		ahf_check( $sw['requested'] >= 1 && is_array( $rq ) && 'attribute_hold_recheck' === $rq['reason'] && absint( $rq['revision'] ) > 0, '(c) S1: one cron sweep sends the recheck (full snapshot, minimum revision = held event)' );
		ahf_send( $snapshot( $p, $clean ), 'S1 Backend answers with the fixed snapshot' );
		$s = ahf_state( $p );
		ahf_check( null === $s['hold'] && $s['sellable'] && 6 === $s['variations'] && 0 === ahf_report_open( $p ), '(c) S1: released by the answer, sellable without Repair, report closed' );

		/* ---- S2 held middle page, totalCount 0 */
		echo "\nS2 held middle page with totalCount 0\n";
		$p = ahf_guid( 's2' );
		$create( $p );
		ahf_send( $snapshot( $p, $clean, array( 'total' => 0, 'mid' => $bad_page( $p ), 'midAttrs' => $bad ) ), 'S2 generation (totalCount 0) with a held page 2' );
		$s = ahf_state( $p );
		ahf_check( null !== $s['hold'] && ! $s['sellable'] && 6 === $s['variations'], '(a)(d) S2: held; the last page with totalCount 0 retired nothing' );
		ahf_recheck( $p );
		ahf_send( $snapshot( $p, $clean, array( 'total' => 0 ) ), 'S2 fixed snapshot (totalCount 0)' );
		$s = ahf_state( $p );
		ahf_check( null === $s['hold'] && $s['sellable'] && 6 === $s['variations'], '(c) S2: a complete clean generation (pages 1..3) releases it' );

		/* ---- S3 out-of-order pages with deferrals */
		echo "\nS3 out-of-order answer pages (last page first, then 1, 2)\n";
		$p = ahf_guid( 's3' );
		$create( $p );
		ahf_send( array( ahf_delta( $p, ahf_rev(), $bad_page( $p ) ) ), 'S3 held delta' );
		ahf_check( null !== ahf_state( $p )['hold'], '(a) S3: held by a delta' );
		ahf_recheck( $p );
		ahf_send( $snapshot( $p, $clean, array( 'order' => array( 3, 1, 2 ) ) ), 'S3 answer pages 3,1,2' );
		$s = ahf_state( $p );
		ahf_check( null === $s['hold'] && $s['sellable'] && 6 === $s['variations'] && '1' !== $s['marker'], '(c) S3: released whatever page came last; completion marker clear' );

		/* ---- S4 completion-write failure after finalize (crash-like), retried by the queue */
		echo "\nS4 completion marker write fails once after finalize\n";
		$p = ahf_guid( 's4' );
		$create( $p );
		ahf_send( array( ahf_delta( $p, ahf_rev(), $bad_page( $p ) ) ), 'S4 held delta' );
		ahf_recheck( $p );
		$id    = ahf_pid( $p );
		$armed  = array( 'on' => true, 'fired' => 0 );
		/* A crash between finalize and the completion writes: the completion marker
		 * write of the last page throws once (the queue's failure/retry path runs). */
		$inject = static function ( $check, $object_id, $meta_key, $meta_value ) use ( &$armed, $id ) {
			if ( $armed['on'] && absint( $object_id ) === $id && 'mobo_sync_incomplete' === $meta_key && '0' === (string) $meta_value ) {
				$armed['on'] = false;
				$armed['fired']++;
				throw new RuntimeException( 'ahf injected crash between finalize and the completion marker' );
			}
			return $check;
		};
		add_filter( 'update_post_metadata', $inject, 1, 4 );
		$d = ahf_send( $snapshot( $p, $clean ), 'S4 answer (3 pages) with an injected crash on the last page', 1 );
		remove_filter( 'update_post_metadata', $inject, 1 );
		ahf_check( null !== ahf_state( $p )['hold'] || 1 === $armed['fired'], 'S4: state right after the crash recorded' );
		/* The queue retries the failed page (a fresh attempt) until it completes. */
		$retry = ahf_drain( 60, ahf_failed_count() );
		$s = ahf_state( $p );
		ahf_check( 1 === $armed['fired'], 'S4: the completion-marker failure was injected once' );
		ahf_check( null === $s['hold'] && $s['sellable'] && '1' !== $s['marker'], '(c)(f) S4: the queue retry completes and releases (no stuck hold, no defer loop)' );

		/* ---- S5 pageNumber missing on a multi-page answer */
		echo "\nS5 multi-page answer without pageNumber\n";
		$p = ahf_guid( 's5' );
		$create( $p );
		ahf_send( array( ahf_delta( $p, ahf_rev(), $bad_page( $p ) ) ), 'S5 held delta' );
		ahf_recheck( $p );
		/* The queue itself rejects the later pages: same revision, same product, no page number
		 * to tell them apart ("equal event version carried a conflicting payload"). */
		$d5 = ahf_send( $snapshot( $p, $clean, array( 'noPage' => true ) ), 'S5 answer without pageNumber (the queue rejects its later pages)', 2 );
		$s = ahf_state( $p );
		ahf_check( null !== $s['hold'] && ! $s['sellable'] && 6 === $s['variations'], '(a)(d) S5: never released from a multi-page snapshot without page numbers' );
		ahf_check( $s['hold']['recheckDueAt'] <= time() + Mobo_Core_Attribute_Hold::MIN_GAP + 5, 'S5: asked again soon' );
		ahf_recheck( $p );
		ahf_send( $snapshot( $p, $clean ), 'S5 proper answer' );
		ahf_check( null === ahf_state( $p )['hold'], '(c) S5: released by the next complete snapshot' );

		/* ---- S6 syncId missing (fallback), held page 3; later the snapshot has 2 pages */
		echo "\nS6 syncId missing: held page 3, later a 2-page snapshot\n";
		$p = ahf_guid( 's6' );
		$create( $p );
		$list = $pages( $p );
		$held3 = array( $list[0], $list[1], $bad_page( $p ) );
		ahf_send( $snapshot( $p, $clean, array( 'noSync' => true, 'pages' => $held3, 'order' => array( 1, 2 ) ) ), 'S6 pages 1-2 (no syncId)' );
		ahf_send( array( ahf_page( $p, ahf_rev(), $bad, $bad_page( $p ), array( 'sync' => null, 'page' => 3, 'total' => 6, 'last' => true ) ) ), 'S6 page 3 held (no syncId)' );
		$s = ahf_state( $p );
		ahf_check( null !== $s['hold'] && 6 === $s['variations'] && in_array( 'no-sync-id-' . $p, $s['taints'], true ), '(a)(d) S6: held; fallback generation tainted; nothing retired' );
		ahf_recheck( $p );
		/* The Source now pages the same six variants as 2 pages of 3 (no syncId). */
		$two = array(
			array( ahf_variant( $p, 'c0', array( $N['color'] => $N['red'] ) ), ahf_variant( $p, 'c1', array( $N['color'] => $N['blue'] ) ), ahf_variant( $p, 'c2', array( $N['color'] => $N['green'] ) ) ),
			array( ahf_variant( $p, 'c3', array( $N['color'] => $N['black'] ) ), ahf_variant( $p, 'c4', array( $N['color'] => $N['white'] ) ), ahf_variant( $p, 'c5', array( $N['color'] => $N['gray'] ) ) ),
		);
		ahf_send( $snapshot( $p, $clean, array( 'noSync' => true, 'pages' => $two, 'total' => 6 ) ), 'S6 answer: 2 pages of 3, no syncId' );
		$s = ahf_state( $p );
		ahf_check( null === $s['hold'] && $s['sellable'] && ! in_array( 'no-sync-id-' . $p, $s['taints'], true ), '(c) S6: a clean pass over pages 1..2 lifts the fallback taint and releases (never stuck)' );

		/* ---- S7 variable -> simple (merchant removes the attribute), and simple -> variable with a problem */
		echo "\nS7 variable <-> simple\n";
		$p = ahf_guid( 's7' );
		$create( $p );
		ahf_send( array( ahf_delta( $p, ahf_rev(), $bad_page( $p ) ) ), 'S7 held delta' );
		$only = array( ahf_variant( $p, 'only', array(), 433000, ahf_title( $p ) ) );
		ahf_recheck( $p );
		/* Pre-existing (not the hold): before G4's 1 h confirmation the one variant without
		 * attributes cannot be written to the variable parent; that page retries and may end
		 * failed (bounded by the queue's max tries). Allowed here; reported as a follow-up. */
		ahf_send( array( ahf_page( $p, ahf_rev(), array(), $only, array( 'sync' => 'gen-s7a', 'page' => 1, 'total' => 1, 'last' => true ) ) ), 'S7 first simple snapshot (G4 waits for a confirming delivery)', 1 );
		$s = ahf_state( $p );
		ahf_check( null !== $s['hold'] && 'variable' === $s['type'] && 6 === $s['variations'], '(a)(d) S7: unconfirmed empty attributes: still held, nothing converted or retired' );
		$abs = get_option( 'mobo_core_absence_confirmations', array() );
		foreach ( array( 'attributes:' . $p, 'variants:' . $p ) as $k ) {
			if ( isset( $abs[ $k ] ) ) { $abs[ $k ]['first'] -= 7200; $abs[ $k ]['last'] -= 7200; }
		}
		update_option( 'mobo_core_absence_confirmations', $abs, false );
		ahf_recheck( $p );
		ahf_send( array( ahf_page( $p, ahf_rev(), array(), $only, array( 'sync' => 'gen-s7b', 'page' => 1, 'total' => 1, 'last' => true ) ) ), 'S7 confirming simple snapshot 1 h later' );
		$s = ahf_state( $p );
		ahf_check( null === $s['hold'] && 'simple' === $s['type'] && $s['sellable'], '(c) S7: converted to simple and released' );
		ahf_send( array( ahf_page( $p, ahf_rev(), $bad, $bad_page( $p ), array( 'sync' => 'gen-s7c', 'page' => 1, 'total' => 2, 'last' => true ) ) ), 'S7 back to variable with a collision' );
		$s = ahf_state( $p );
		ahf_check( null !== $s['hold'] && ! $s['sellable'] && 'simple' === $s['type'], '(a) S7: simple -> variable with a problem is held, the simple product is not changed or sold' );

		/* ---- S8 admin per-product Repair (resync) */
		echo "\nS8 admin Repair (per-product resync)\n";
		$p = ahf_guid( 's8' );
		$create( $p );
		ahf_send( $snapshot( $p, $clean, array( 'mid' => $bad_page( $p ), 'midAttrs' => $bad ) ), 'S8 held page 2' );
		$res = Mobo_Core_Revision_Recovery_Admin::resync_product( ahf_pid( $p ) );
		$rq  = ahf_requests( $p );
		ahf_check( ! empty( $res['success'] ) && is_array( $rq ), 'S8: the admin resync asks for a full snapshot' );
		ahf_send( $snapshot( $p, $clean, array( 'authoritative' => true ) ), 'S8 authoritative answer' );
		ahf_check( null === ahf_state( $p )['hold'] && ahf_state( $p )['sellable'], '(c) S8: released by the Repair answer' );

		/* ---- S9 old redelivered ProductUpdated never re-holds a fixed product */
		echo "\nS9 old redelivered ProductUpdated\n";
		$p = ahf_guid( 's9' );
		$create( $p );
		$bad_rows = ahf_attrs( array( $N['size_fa'] => array( $N['small'] ), $N['size_ar'] => array( $N['small'] ) ) );
		$old_rev  = ahf_rev();
		ahf_send( array( ahf_pu( $p, $old_rev, $bad_rows ) ), 'S9 ProductUpdated with colliding rows' );
		$s = ahf_state( $p );
		ahf_check( null !== $s['hold'] && isset( $s['hold']['origins']['product'] ) && ! $s['sellable'], '(a) S9: product origin held, not sellable' );
		ahf_check( $s['hold']['recheckDueAt'] > time(), 'S9: a product origin schedules a recheck' );
		ahf_send( array( ahf_pu( $p, ahf_rev(), $clean ) ), 'S9 fixed ProductUpdated' );
		ahf_check( null === ahf_state( $p )['hold'] && ahf_state( $p )['sellable'], '(c) S9: released by the clean ProductUpdated' );
		ahf_send( array( ahf_pu( $p, $old_rev, $bad_rows ) ), 'S9 old held ProductUpdated redelivered' );
		$s = ahf_state( $p );
		ahf_check( null === $s['hold'] && $s['sellable'], '(b) S9: the old redelivery is stale-skipped and never re-holds the fixed product' );

		/* ---- S10 old redelivered held delta (stale before the attribute check) */
		echo "\nS10 old held delta redelivered after a newer snapshot\n";
		$p = ahf_guid( 's10' );
		$create( $p );
		$old = ahf_delta( $p, $GLOBALS['ahf']['rev'] - 5, $bad_page( $p ) );
		ahf_send( $snapshot( $p, $clean ), 'S10 newer clean snapshot' );
		ahf_send( array( $old ), 'S10 old colliding delta' );
		$s = ahf_state( $p );
		ahf_check( null === $s['hold'] && $s['sellable'], '(b) S10: a stale delta never holds a product' );

		/* ---- S11 storm of held deltas: bounded requests */
		echo "\nS11 storm of held deltas\n";
		$p = ahf_guid( 's11' );
		$create( $p );
		$storm = array();
		for ( $i = 0; $i < 8; $i++ ) { $storm[] = ahf_delta( $p, ahf_rev(), $bad_page( $p ) ); }
		ahf_send( $storm, 'S11 eight held deltas' );
		$s  = ahf_state( $p );
		$rq = ahf_requests( $p );
		ahf_check( null !== $s['hold'] && 0 === count( $s['hold']['requests'] ) && ( null === $rq || 'attribute_hold_recheck' !== ( $rq['reason'] ?? '' ) ), '(e) S11: eight held deltas sent no snapshot request' );
		$sw = ahf_recheck( $p );
		$s  = ahf_state( $p );
		ahf_check( 1 === count( $s['hold']['requests'] ) && $s['hold']['recheckDueAt'] >= time() + 3500, '(e) S11: one due sweep = one request, next one backed off to 1 h' );
		$sw2 = Mobo_Core_Attribute_Hold::sweep( 100 );
		ahf_check( 1 === count( ahf_state( $p )['hold']['requests'] ), '(e) S11: an immediate second sweep sends nothing' );

		/* ---- S12 incomplete variant (identity) held before any write */
		echo "\nS12 a variant without a desired attribute is held before any write\n";
		$p = ahf_guid( 's12' );
		$create( $p );
		$two_attrs = ahf_attrs( array( $N['color'] => array( $N['red'], $N['blue'] ), $N['size_fa'] => array( $N['small'] ) ) );
		$incomplete = array(
			ahf_variant( $p, 'c0', array( $N['color'] => $N['red'], $N['size_fa'] => $N['small'] ), 999000 ),
			ahf_variant( $p, 'c1', array( $N['color'] => $N['blue'] ), 999000 ),
		);
		ahf_send( array( ahf_page( $p, ahf_rev(), $two_attrs, $incomplete, array( 'sync' => 'gen-s12', 'page' => 1, 'total' => 2, 'last' => true ) ) ), 'S12 page with an incomplete variant' );
		$s = ahf_state( $p );
		$c0 = wc_get_product( ahf_pid_variation( $p . '-v-c0' ) );
		ahf_check( null !== $s['hold'] && ! $s['sellable'] && 6 === $s['variations'] && '1' !== $s['marker'], '(a)(d) S12: held, nothing retired, no crash marker left' );
		ahf_check( $c0 && 999000.0 !== (float) $c0->get_regular_price() && ! in_array( $N['size_fa'], $s['attrs'], true ), '(a) S12: nothing of the page was written (no price, no new attribute)' );

		/* ---- S13 shapes that were never held stay unheld */
		echo "\nS13 variant without GUID / simple product with an empty-option row\n";
		$p = ahf_guid( 's13' );
		$create( $p );
		$list = $pages( $p, 432000 );
		$noguid = ahf_variant( $p, 'x', array( $N['color'] => $N['red'] ) );
		$noguid['variantId'] = '';
		$noguid['portalVariantId'] = 0;
		$list[2][] = $noguid;
		/* Pre-existing contract for this shape: the variant without GUID is skipped and the
		 * page is kept for a retry (skipped > 0). Only "never a hold" is asserted; its rows
		 * are then retired so the queue stays clean for the next scenarios. */
		foreach ( $snapshot( $p, $clean, array( 'pages' => $list, 'total' => 7 ) ) as $env ) { ahf_enqueue( $env ); }
		for ( $i = 0; $i < 6; $i++ ) { ahf_new_request(); ( new Mobo_Core_Webhook_Queue() )->process( 20, 50 ); }
		ahf_check( null === ahf_state( $p )['hold'] && 6 === ahf_state( $p )['variations'], '(b) S13: a variant without GUID is skipped as before, never a hold' );
		ahf_retire( $p );
		$q = ahf_guid( 's13s' );
		ahf_send( array( ahf_pu( $q, ahf_rev(), $clean ) ), 'S13 create the product' );
		ahf_send( array( ahf_page( $q, ahf_rev(), array(), array( ahf_variant( $q, 'only', array(), 433000, ahf_title( $q ) ) ), array( 'sync' => 'gen-s13s', 'page' => 1, 'total' => 1, 'last' => true ) ) ), 'S13 simple snapshot' );
		$empty_row = ahf_variant( $q, 'only', array(), 434000, ahf_title( $q ) );
		$empty_row['attributes'] = array( array( 'name' => $N['color'], 'option' => '' ) );
		ahf_send( array( ahf_delta( $q, ahf_rev(), array( $empty_row ) ) ), 'S13 simple delta with an empty-option row' );
		$s = ahf_state( $q );
		ahf_check( null === $s['hold'] && 'simple' === $s['type'] && $s['sellable'], '(b) S13: the simple single variant with an empty-option row is applied as before, never a hold' );

		/* ---- S14 a held last page of an answer does not re-ask outside the backoff */
		echo "\nS14 held last page of a recheck answer\n";
		$p = ahf_guid( 's14' );
		$create( $p );
		ahf_send( array( ahf_delta( $p, ahf_rev(), $bad_page( $p ) ) ), 'S14 held delta' );
		ahf_recheck( $p );
		$before = ahf_requests( $p );
		$list = $pages( $p );
		$list[2] = $bad_page( $p );
		ahf_send( $snapshot( $p, $clean, array( 'pages' => $list, 'authoritative' => true ) ), 'S14 answer whose last page is held' );
		$after = ahf_requests( $p );
		ahf_check( is_array( $before ) && is_array( $after ) && 'attribute_hold_recheck' === $after['reason'] && (int) $after['at'] === (int) $before['at'], '(e) S14: no authoritative_answer_incomplete re-ask; the hold recheck keeps owning the request' );
		ahf_check( null !== ahf_state( $p )['hold'] && 6 === ahf_state( $p )['variations'], '(a)(d) S14: still held, nothing retired' );

		/* ---- S15 a held MIDDLE page of an answer: the clean last page neither re-asks nor resets the backoff */
		echo "\nS15 held middle page of a recheck answer, clean last page\n";
		$p = ahf_guid( 's15' );
		$create( $p );
		ahf_send( array( ahf_delta( $p, ahf_rev(), $bad_page( $p ) ) ), 'S15 held delta' );
		ahf_recheck( $p );
		$before = ahf_requests( $p );
		ahf_send( $snapshot( $p, $clean, array( 'mid' => $bad_page( $p ), 'midAttrs' => $bad, 'authoritative' => true ) ), 'S15 answer whose page 2 is held (pages 1, 3 clean)' );
		$after = ahf_requests( $p );
		$s     = ahf_state( $p );
		ahf_check( is_array( $before ) && is_array( $after ) && 'attribute_hold_recheck' === $after['reason'] && (int) $after['at'] === (int) $before['at'], '(e) S15: the clean last page sent no authoritative_answer_incomplete re-ask' );
		ahf_check( null !== $s['hold'] && 1 === (int) $s['hold']['answerHeld'] && 6 === $s['variations'], '(a)(d) S15: still held; the clean pages did not count as a clean answer' );
		$due = (int) $s['hold']['recheckDueAt'];
		ahf_send( array( ahf_delta( $p, ahf_rev(), array( ahf_variant( $p, 'c0', array( $N['color'] => $N['red'] ), 431500 ) ) ) ), 'S15 unrelated clean delta' );
		$s = ahf_state( $p );
		ahf_check( (int) $s['hold']['recheckDueAt'] === $due && 0 === (int) $s['hold']['dueByClean'], '(e) S15: a clean event after the held answer does not reset the backoff' );

		/* ---- S16 a merchant-trashed variant duplicating another's selection never holds the product */
		echo "\nS16 merchant-trashed variant with a duplicate selection\n";
		$p = ahf_guid( 's16' );
		$create( $p );
		$trashed = ahf_pid_variation( $p . '-v-c1' );
		wp_trash_post( $trashed );
		$list = $pages( $p );
		$list[0][1] = ahf_variant( $p, 'c1', array( $N['color'] => $N['red'] ) ); // same selection as c0
		foreach ( $snapshot( $p, $clean, array( 'pages' => $list ) ) as $env ) { ahf_enqueue( $env ); }
		for ( $i = 0; $i < 6; $i++ ) { ahf_new_request(); ( new Mobo_Core_Webhook_Queue() )->process( 20, 50 ); }
		$s = ahf_state( $p );
		ahf_check( 'trash' === get_post_status( $trashed ) && null === $s['hold'] && 0 === ahf_report_open( $p ), '(b) S16: the trashed variant (kept in Trash) is not checked: no hold, no report' );
		ahf_retire( $p );

		/* ---- S17 trash keeps the hold (restore reschedules), a permanent delete / exclusion drops it */
		echo "\nS17 a held product is trashed, restored, deleted / excluded\n";
		$p = ahf_guid( 's17' );
		$create( $p );
		ahf_send( array( ahf_delta( $p, ahf_rev(), $bad_page( $p ) ) ), 'S17 held delta' );
		$id = ahf_pid( $p );
		ahf_check( null !== ahf_state( $p )['hold'] && 1 === ahf_report_open( $p ), 'S17: held and reported' );
		wp_trash_post( $id );
		wp_cache_flush();
		ahf_check( '' !== (string) get_post_meta( $id, '_mbcore_attribute_hold', true ) && (string) Mobo_Core_Attribute_Hold::PARKED_DUE === (string) get_post_meta( $id, '_mbcore_attr_recheck_due', true ) && 1 === ahf_report_open( $p ), '(a) S17: trashing keeps the hold and its report; the recheck is parked' );
		wp_untrash_post( $id );
		wp_cache_flush();
		$due = (int) get_post_meta( $id, '_mbcore_attr_recheck_due', true );
		ahf_check( '' !== (string) get_post_meta( $id, '_mbcore_attribute_hold', true ) && ! ahf_state( $p )['sellable'] && $due > time() && $due <= time() + Mobo_Core_Attribute_Hold::CLEAN_DELAY + Mobo_Core_Attribute_Hold::MIN_GAP, '(a) S17: restored: still held (not sellable), a recheck scheduled soon' );
		wp_delete_post( $id, true );
		wp_cache_flush();
		ahf_check( 0 === ahf_report_open( $p ), '(b) S17: a permanent delete drops the hold and closes the report' );
		$q = ahf_guid( 's17x' );
		$create( $q );
		ahf_send( array( ahf_delta( $q, ahf_rev(), $bad_page( $q ) ) ), 'S17 held delta (exclusion case)' );
		$prev = Mobo_Core_Settings::get( 'mobo_core_excluded_product_urls', '' );
		try {
			Mobo_Core_Settings::update( 'mobo_core_excluded_product_urls', trim( (string) $prev . "\n" . 'http://127.0.0.1:5999/p/' . $q ), false );
			wp_cache_flush();
			ahf_check( null === ahf_state( $q )['hold'] && 0 === ahf_report_open( $q ), '(b) S17: excluding a held product drops its hold immediately' );
		} finally {
			Mobo_Core_Settings::update( 'mobo_core_excluded_product_urls', $prev, false );
		}
	}
);

ahf_check( array() === $GLOBALS['ahf_backend_refused'], 'no flow needed another Backend call (' . implode( ', ', array_unique( $GLOBALS['ahf_backend_refused'] ) ) . ')' );
echo "\n{$GLOBALS['ahf']['checks']} checks, {$GLOBALS['ahf']['failures']} failures\n";
exit( $GLOBALS['ahf']['failures'] > 0 ? 1 : 0 );
