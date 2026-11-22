<?php
/**
 * Standalone test: Shared Media never deletes the superseded per-site image files
 * by default, only with the administrator's generation-bound approval, and never
 * when another attachment still shares one of the files (batch E item 1).
 *
 * Run: php tests-dev/shared-media-local-copy-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['t_env']      = array();
$GLOBALS['t_approved'] = false;
$GLOBALS['t_meta']     = array();
$GLOBALS['t_shared']   = array(); // attachment ids that another row shares a file with.

function absint( $v ) { return abs( (int) $v ); }
function get_post_meta( $id, $key, $single = false ) { return isset( $GLOBALS['t_meta'][ $id ][ $key ] ) ? $GLOBALS['t_meta'][ $id ][ $key ] : ''; }
function wp_get_attachment_metadata( $id ) { return array( 'file' => get_post_meta( $id, '_wp_attached_file', true ), 'sizes' => array() ); }

class Mobo_Core_Environment {
	public static function env( $name ) { return array_key_exists( $name, $GLOBALS['t_env'] ) ? $GLOBALS['t_env'][ $name ] : false; }
}
class Mobo_Core_Image_Refresh_Automation {
	public static function destructive_cleanup_allowed( $fresh = true ) { return (bool) $GLOBALS['t_approved']; }
}
/** Minimal $wpdb: the shared-file proof's first query returns the sharing row. */
class T_Wpdb {
	public $postmeta = 'wp_postmeta';
	public $posts = 'wp_posts';
	public $last_error = '';
	private $id = 0;
	public function prepare( $sql, ...$args ) { $this->id = isset( $args[0][0] ) ? (int) $args[0][0] : 0; return $sql; }
	public function esc_like( $s ) { return $s; }
	public function get_col( $sql ) { return isset( $GLOBALS['t_shared'][ $this->id ] ) ? array( $GLOBALS['t_shared'][ $this->id ] ) : array(); }
	public function get_results( $sql, $output = null ) { return array(); }
}
$GLOBALS['wpdb'] = new T_Wpdb();

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-image-prune-queue.php';
require $inc . 'class-mobo-core-shared-media.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}

$GLOBALS['t_meta'][10]['_wp_attached_file'] = '2026/11/a.jpg';
$GLOBALS['t_meta'][11]['_wp_attached_file'] = '2026/11/b.jpg';

check( false === Mobo_Core_Shared_Media::should_delete_local_copies(), 'local-copy deletion is off by default' );
$GLOBALS['t_approved'] = true;
check( false === Mobo_Core_Shared_Media::local_copy_deletion_allowed( 10 ), 'default off even with an approved generation' );

$GLOBALS['t_env']['MOBO_CORE_SHARED_MEDIA_DELETE_LOCAL_COPIES'] = '1';
$GLOBALS['t_approved'] = false;
check( true === Mobo_Core_Shared_Media::should_delete_local_copies(), 'explicit opt-in is honoured as a preference' );
check( false === Mobo_Core_Shared_Media::local_copy_deletion_allowed( 10 ), 'opt-in without administrator approval deletes nothing' );

$GLOBALS['t_approved'] = true;
check( true === Mobo_Core_Shared_Media::local_copy_deletion_allowed( 10 ), 'opt-in + approval + unshared family may delete' );

$GLOBALS['t_shared'][11] = 99;
$reason = Mobo_Core_Image_Prune_Queue::shared_file_retention_reason( 11 );
check( false !== strpos( $reason, '#99' ), 'prune queue shared-file proof is reusable statically' );
check( false === Mobo_Core_Shared_Media::local_copy_deletion_allowed( 11 ), 'a file shared with another attachment is kept' );

$GLOBALS['t_env']['MOBO_CORE_SHARED_MEDIA_DELETE_LOCAL_COPIES'] = 'no';
check( false === Mobo_Core_Shared_Media::local_copy_deletion_allowed( 10 ), 'explicit opt-out wins' );

$src = (string) file_get_contents( $inc . 'class-mobo-core-shared-media.php' );
check( false === strpos( $src, "'MOBO_CORE_SHARED_MEDIA_DELETE_LOCAL_COPIES', true" ), 'no remaining default-true read of the deletion flag' );
check( 1 === preg_match( '/destructive_cleanup_allowed\(\)\s*\)\s*\{\s*self::delete_old_local_files/', $src ), 'approval is re-checked at the unlink boundary' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
