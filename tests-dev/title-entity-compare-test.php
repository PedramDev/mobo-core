<?php
/**
 * 10.34.83: a stored product/variation title is compared to the source title with
 * HTML character references decoded. In cron/webhook requests WordPress kses
 * stores "&" as "&amp;", so the raw compare failed every post-write check
 * (live store: «آویز M&M’s (کدa0167)» stuck after 130 attempts; 541 titles with &amp;).
 *
 * Uses WordPress's real kses when a WordPress tree is available
 * (MOBO_TEST_WP_ROOT, default the local staging copy); otherwise only the
 * pure checks run.
 *
 * Run: php tests-dev/title-entity-compare-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;
function check( $label, $ok ) {
	if ( $ok ) { $GLOBALS['__pass']++; echo "  ok   - $label\n"; } else { $GLOBALS['__fail']++; echo "  FAIL - $label\n"; }
}

require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-product-sync.php';
$S = 'Mobo_Core_Product_Sync';

echo "[1] pure\n";
check( 'identical titles match', $S::stored_title_matches( 'قاب گل آلاله (کدC2380)', 'قاب گل آلاله (کدC2380)' ) );
check( '&amp; stored for & matches', $S::stored_title_matches( 'آویز M&amp;M’s (کدa0167)', 'آویز M&M’s (کدa0167)' ) );
check( 'numeric references match their characters', $S::stored_title_matches( 'Rock &#038; Roll &#8217;s', 'Rock & Roll ’s' ) );
check( 'hex references match', $S::stored_title_matches( 'A &#x26; B', 'A & B' ) );
check( 'a different title still differs', ! $S::stored_title_matches( 'آویز M&amp;M’s (کدa0168)', 'آویز M&M’s (کدa0167)' ) );
check( 'an empty stored title differs from a real one', ! $S::stored_title_matches( '', 'قاب' ) );
check( 'non-string stored value is handled', ! $S::stored_title_matches( null, 'قاب' ) && $S::stored_title_matches( 123, '123' ) );
check( 'backslashes dropped by WordPress match', $S::stored_title_matches( 'Path AB', 'Path A\\B' ) );
check( 'an HTML5-only name that kses rejects matches', $S::stored_title_matches( 'x &amp;period; y', 'x &period; y' ) );
check( 'Persian ی/ي are NOT folded (a real change stays a change)', ! $S::stored_title_matches( 'کاور ايرپاد', 'کاور ایرپاد' ) );

echo "[2] against WordPress kses\n";
$root = getenv( 'MOBO_TEST_WP_ROOT' ) ?: 'C:/MOBO-WORK/staging/sites/griffinstore/';
$root = rtrim( str_replace( '\\', '/', $root ), '/' ) . '/';
if ( is_file( $root . 'wp-includes/kses.php' ) && is_file( $root . 'wp-includes/formatting.php' ) ) {
	if ( ! defined( 'WPINC' ) ) { define( 'WPINC', 'wp-includes' ); }
	if ( ! function_exists( 'str_starts_with' ) ) { function str_starts_with( $h, $n ) { return '' === $n || 0 === strpos( $h, $n ); } }
	if ( ! function_exists( 'str_contains' ) ) { function str_contains( $h, $n ) { return '' === $n || false !== strpos( $h, $n ); } }
	require_once $root . 'wp-includes/plugin.php';
	require_once $root . 'wp-includes/formatting.php';
	require_once $root . 'wp-includes/kses.php';
	if ( ! function_exists( 'wp_allowed_protocols' ) ) { function wp_allowed_protocols() { return array( 'http', 'https' ); } }
	$titles = array(
		'آویز M&M’s (کدa0167)',
		'قاب Holo butterfly با آویز (کدC2142) - iPhone 14Promax',
		'Tom & Jerry & Co (کدX1)',
		'کاور ایرپاد دونات هلوکیتی (کدa0250)',
		'Rock &amp; Roll',
		'x &period; y',
		'A > B',
		'R&D; team',
		'Path A\\B (کد9)',
		'nb&nbsp;sp',
		'"quoted" \'single\'',
	);
	foreach ( $titles as $t ) {
		$source = $t;
		/* title_save_pre: wp_filter_kses = addslashes( wp_kses( stripslashes( x ) ) ), then trim; wp_insert_post unslashes. */
		$stored = trim( stripslashes( addslashes( wp_kses( stripslashes( $source ), 'strip' ) ) ) );
		check( 'kses-stored form matches its source: ' . $t . ( $stored !== $source ? '  [stored: ' . $stored . ']' : '' ), $S::stored_title_matches( $stored, $source ) );
	}
	$source = 'آویز M&M’s (کدa0167)';
	check( 'the live case differed under the old raw compare', trim( wp_kses( $source, 'strip' ) ) !== $source );
} elseif ( getenv( 'MOBO_TEST_WP_ROOT' ) ) {
	check( 'MOBO_TEST_WP_ROOT is set but holds no WordPress tree: ' . $root, false );
} else {
	echo "  skip - no WordPress tree at $root (set MOBO_TEST_WP_ROOT)\n";
}

echo "[3] wiring\n";
$src = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-product-sync.php' );
check( 'no raw get_name() compare against the source title remains', 0 === preg_match( '/get_name\([^)]*\)\s*!==\s*\$title/', $src ) );
check( 'the four source-title compare sites use the helper (10.34.84: the variation no-op check compares with the WooCommerce title)', 4 === preg_match_all( "/'' !== \\\$title && ! self::stored_title_matches\\( \\$(product|variation)->get_name\\(/", $src ) );

echo "\n" . $GLOBALS['__pass'] . ' passed, ' . $GLOBALS['__fail'] . " failed\n";
exit( $GLOBALS['__fail'] > 0 ? 1 : 0 );
