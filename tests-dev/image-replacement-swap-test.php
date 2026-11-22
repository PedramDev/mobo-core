<?php
/**
 * Standalone test (batch E item 2): when an image's source changes, the product
 * keeps showing the previous attachment at that position until the replacement
 * is downloaded; only then is it swapped and the old one handed to the durable
 * (approval-gated) cleanup list. A first image that failed terminally no longer
 * leaves the product without a featured image.
 *
 * Run: php tests-dev/image-replacement-swap-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['t_meta']  = array();
$GLOBALS['t_posts'] = array(); // id => post_type
$GLOBALS['t_rows']  = array();
$GLOBALS['t_file']  = tempnam( sys_get_temp_dir(), 'mobo' ) . '.jpg';
file_put_contents( $GLOBALS['t_file'], 'x' );

function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function esc_url_raw( $v ) { return (string) $v; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function get_post( $id ) { return 50 === (int) $id ? (object) array( "ID" => 50 ) : null; }
function get_post_type( $id ) { return isset( $GLOBALS['t_posts'][ $id ] ) ? $GLOBALS['t_posts'][ $id ] : false; }
function get_post_meta( $id, $k, $single = false ) { return isset( $GLOBALS['t_meta'][ $id ][ $k ] ) ? $GLOBALS['t_meta'][ $id ][ $k ] : ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['t_meta'][ $id ][ $k ] = $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['t_meta'][ $id ][ $k ] ); return true; }
function get_attached_file( $id ) { return $GLOBALS['t_file']; }
function wp_get_image_mime( $f ) { return 'image/jpeg'; }
function get_post_mime_type( $id ) { return 'image/jpeg'; }
function wc_delete_product_transients( $id ) {}
function apply_filters( $tag, $value ) { return $value; }
function clean_post_cache( $id ) {}

class WC_Product {
	public $image = 0; public $gallery = array(); public $saves = 0;
	public function get_image_id() { return $this->image; }
	public function set_image_id( $id ) { $this->image = (int) $id; }
	public function get_gallery_image_ids() { return $this->gallery; }
	public function set_gallery_image_ids( $ids ) { $this->gallery = array_values( $ids ); }
	public function save() { $this->saves++; return 50; }
}
$GLOBALS['t_product'] = new WC_Product();
function wc_get_product( $id ) { return 50 === (int) $id ? $GLOBALS['t_product'] : false; }

class Mobo_Core_Image_Queue {
	public static function table_exists() { return true; }
	public function get_ordered_rows_for_product( $product_id ) { return $GLOBALS['t_rows']; }
	public function get_done_attachment_ids_for_product( $product_id ) { return array(); }
}

require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-image-sync.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}
function row( $guid, $pos, $status, $att ) {
	return array( 'id' => $pos + 1, 'image_guid' => $guid, 'source_url' => 'https://img.test/' . $guid . '.jpg', 'position_index' => $pos, 'attachment_id' => $att, 'status' => $status, 'try_count' => 0 );
}

$sync   = new Mobo_Core_Image_Sync();
$link   = new ReflectionMethod( $sync, 'sync_woocommerce_product_image_objects_from_queue_locked' );
$link->setAccessible( true );
$rem    = new ReflectionMethod( $sync, 'remember_superseded_images' );
$rem->setAccessible( true );
$queue  = new Mobo_Core_Image_Queue();
$p      = $GLOBALS['t_product'];
$META   = Mobo_Core_Image_Sync::META_SUPERSEDED_IMAGES;
foreach ( array( 100, 101, 102, 200 ) as $id ) { $GLOBALS['t_posts'][ $id ] = 'attachment'; }

// Source of image A (position 0, featured #100) changed; replacement not downloaded yet.
$p->image = 100; $p->gallery = array( 101 );
$rem->invoke( $sync, 50, array( 'supersededByGuid' => array( 'GUID-A' => 100 ) ) );
$rem->invoke( $sync, 50, array( 'supersededByGuid' => array( 'guid-a' => 999 ) ) );
check( array( 'guid-a' => 100 ) === get_post_meta( 50, $META, true ), 'first displayed attachment per GUID is remembered (case-insensitive)' );

$GLOBALS['t_rows'] = array( row( 'guid-a', 0, 'pending', 0 ), row( 'guid-b', 1, 'done', 101 ) );
check( true === $link->invoke( $sync, 50, $queue ), 'linkage succeeds while the replacement is pending' );
check( 100 === $p->image && array( 101 ) === $p->gallery, 'old featured image stays until its replacement is ready' );
check( array( 'guid-a' => 100 ) === get_post_meta( 50, $META, true ), 'superseded record kept while replacement is pending' );

// Replacement failed transiently and is re-queued: still the old image.
$GLOBALS['t_rows'] = array( row( 'guid-a', 0, 'failed', 0 ), row( 'guid-b', 1, 'done', 101 ) );
$link->invoke( $sync, 50, $queue );
check( 100 === $p->image, 'a failed replacement never blanks the position (old image kept)' );

// Replacement done: swap and release the old one to the durable cleanup list.
$GLOBALS['t_rows'] = array( row( 'guid-a', 0, 'done', 200 ), row( 'guid-b', 1, 'done', 101 ) );
$link->invoke( $sync, 50, $queue );
check( 200 === $p->image && array( 101 ) === $p->gallery, 'swap happens once the replacement is done' );
check( '' === get_post_meta( 50, $META, true ), 'superseded record cleared after the swap' );
check( in_array( 100, (array) get_post_meta( 50, '_mobo_pruned_cleanup_pending', true ), true ), 'old attachment handed to the approval-gated cleanup list (not deleted here)' );

// Terminal first-image failure with no previous image: promote the first available.
$GLOBALS['t_meta'][50] = array();
$p->image = 0; $p->gallery = array();
$GLOBALS['t_rows'] = array( row( 'guid-c', 0, 'failed', 0 ), row( 'guid-d', 1, 'done', 101 ), row( 'guid-e', 2, 'done', 102 ) );
$link->invoke( $sync, 50, $queue );
check( 101 === $p->image && array( 102 ) === $p->gallery, 'first available image is promoted when the first image failed terminally' );

// First image merely pending (no previous image): unchanged gallery-only behaviour.
$p->image = 0; $p->gallery = array();
$GLOBALS['t_rows'] = array( row( 'guid-c', 0, 'pending', 0 ), row( 'guid-d', 1, 'done', 101 ) );
$link->invoke( $sync, 50, $queue );
check( 0 === $p->image && array( 101 ) === $p->gallery, 'pending first image still avoids a featured-image flip' );

// The previous attachment was deleted meanwhile: nothing stale is linked.
$GLOBALS['t_meta'][50][ $META ] = array( 'guid-c' => 300 );
$p->image = 0; $p->gallery = array();
$link->invoke( $sync, 50, $queue );
check( 0 === $p->image && array( 101 ) === $p->gallery, 'a vanished previous attachment is not linked' );

// Image removed from the desired state while superseded: released for cleanup.
$GLOBALS['t_meta'][50] = array( $META => array( 'guid-z' => 102 ) );
$p->image = 101; $p->gallery = array();
$GLOBALS['t_rows'] = array( row( 'guid-d', 0, 'done', 101 ) );
$link->invoke( $sync, 50, $queue );
check( '' === get_post_meta( 50, $META, true ) && in_array( 102, (array) get_post_meta( 50, '_mobo_pruned_cleanup_pending', true ), true ), 'superseded image whose GUID left the desired state is released to cleanup' );

// E9: explicit empty image list is held until confirmed.
$hold = new ReflectionMethod( $sync, 'hold_explicit_empty_images' );
$hold->setAccessible( true );
$EMPTY = Mobo_Core_Image_Sync::META_EMPTY_SEEN_AT;
$GLOBALS['t_meta'][50] = array();
$p->image = 101; $p->gallery = array( 102 );
$GLOBALS['t_rows'] = array( row( 'guid-d', 0, 'done', 101 ) );
check( true === $hold->invoke( $sync, 50 ), 'first explicit empty image list is held (gallery kept)' );
check( true === $hold->invoke( $sync, 50 ), 'immediate repeat is still held' );
update_post_meta( 50, $EMPTY, time() - Mobo_Core_Image_Sync::EMPTY_CONFIRM_SECONDS - 5 );
check( false === $hold->invoke( $sync, 50 ) && '' === get_post_meta( 50, $EMPTY, true ), 'later confirming empty snapshot is applied' );
$p->image = 0; $p->gallery = array();
$GLOBALS['t_rows'] = array();
check( false === $hold->invoke( $sync, 50 ), 'nothing linked and no queue rows: nothing to hold' );
$isrc = (string) file_get_contents( __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-image-sync.php' );
$g    = strpos( $isrc, 'private function process_images_guarded' );
check( false !== $g && strpos( $isrc, 'hold_explicit_empty_images( $product_id )', $g ) < strpos( $isrc, 'process_images_with_queue( $product_id, $images, $limit, $blocking_override )', $g ), 'hold runs before either path enqueues or prunes' );

$src = (string) file_get_contents( __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-image-queue.php' );
check( false !== strpos( $src, "'supersededByGuid'" ), 'image queue reports source-changed attachments separately' );

@unlink( $GLOBALS['t_file'] );
echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
