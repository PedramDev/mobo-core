<?php
/**
 * Standalone test (batch E item 6): Missing Image Recovery only uses the
 * Source item whose GUID matches the requested product. It never falls back to
 * "the first item" or to an item without a GUID (another product's images).
 *
 * Run: php tests-dev/missing-image-recovery-guid-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['t_response'] = array();

function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function get_post_type( $id ) { return 5 === (int) $id ? 'product' : false; }
class WP_Error {
	private $code;
	public function __construct( $code, $message = '' ) { $this->code = $code; }
	public function get_error_code() { return $this->code; }
}
class WC_Product {
	public function get_image_id() { return 0; }
	public function get_gallery_image_ids() { return array(); }
}
function wc_get_product( $id ) { return 5 === (int) $id ? new WC_Product() : false; }
class Mobo_Core_Settings {
	public static function enabled( $key, $default = '0' ) { return true; }
}
class Mobo_Core_API_Client {
	public function get_product_by_guid( $guid, $sync_id = '' ) { return $GLOBALS['t_response']; }
}

$inc = __DIR__ . '/../wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-payload-field-policy.php';
require $inc . 'class-mobo-core-missing-image-recovery.php';

$failures = 0;
$checks   = 0;
function check( $cond, $label ) {
	global $failures, $checks;
	$checks++;
	if ( $cond ) { echo "PASS {$label}\n"; } else { $failures++; echo "FAIL {$label}\n"; }
}

$recovery = new Mobo_Core_Missing_Image_Recovery();
$want     = 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa';
$other    = 'bbbbbbbb-2222-4222-8222-bbbbbbbbbbbb';
$code = function ( $response ) use ( $recovery, $want ) {
	$GLOBALS['t_response'] = $response;
	$r = $recovery->recover_product( 5, $want, 'test' );
	return is_wp_error( $r ) ? $r->get_error_code() : 'ok';
};

check( 'mobo_core_missing_image_recovery_product_missing' === $code( array( 'data' => array( array( 'productId' => $other, 'images' => array( 'x' ) ) ) ) ), 'another product\'s item is never used (no first-item fallback)' );
check( 'mobo_core_missing_image_recovery_product_missing' === $code( array( 'data' => array( array( 'images' => array( 'x' ) ) ) ) ), 'an item without a GUID is never used' );
check( 'mobo_core_missing_image_recovery_product_missing' === $code( array( 'data' => array( array( 'productId' => '', 'id' => '', 'images' => array( 'x' ) ) ) ) ), 'an item with empty GUID fields is never used' );

$src = (string) file_get_contents( $inc . 'class-mobo-core-missing-image-recovery.php' );
check( false === strpos( $src, '$item = $items[0];' ), 'first-item fallback removed' );
check( 1 === preg_match( "/'' !== \\\$candidate_guid && '' !== \\(string\\) \\\$product_guid && strtolower\\( \\\$candidate_guid \\) === strtolower\\( \\(string\\) \\\$product_guid \\)/", $src ), 'exact (case-insensitive) GUID match required' );

echo "{$checks} checks, {$failures} failure(s)\n";
exit( $failures > 0 ? 1 : 0 );
