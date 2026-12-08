<?php
/**
 * wpDebugDisplay in the health report is the EFFECTIVE value: WordPress defines WP_DEBUG_DISPLAY = true itself when
 * wp-config.php does not set it, but applies it only while WP_DEBUG is on. Reporting the raw constant made every
 * site with WP_DEBUG off look like it shows PHP errors to visitors (−15 on the Backend health score).
 */
define( 'ABSPATH', __DIR__ . '/' );
$root = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/';
$pass = 0;
$fail = 0;
function dd_check( $ok, $label ) {
	global $pass, $fail;
	if ( $ok ) { $pass++; echo "  ok   - $label\n"; } else { $fail++; echo "  FAIL - $label\n"; }
}

$src = (string) file_get_contents( $root . 'includes/class-mobo-core-health-reporter.php' );
dd_check( false !== strpos( $src, "'wpDebugDisplay'        => self::debug_display_effective()," ), 'report uses the effective value' );
dd_check( false === strpos( $src, "defined( 'WP_DEBUG_DISPLAY' ) ? (bool) WP_DEBUG_DISPLAY : false," ), 'raw constant is no longer reported' );

require $root . 'includes/class-mobo-core-health-reporter.php';
dd_check( false === Mobo_Core_Health_Reporter::debug_display_effective( false, true ), 'WordPress default (WP_DEBUG off, display defined true) -> not shown' );
dd_check( true === Mobo_Core_Health_Reporter::debug_display_effective( true, true ), 'WP_DEBUG on + display on -> shown' );
dd_check( false === Mobo_Core_Health_Reporter::debug_display_effective( true, false ), 'WP_DEBUG on + display off -> not shown' );
dd_check( false === Mobo_Core_Health_Reporter::debug_display_effective( false, false ), 'both off -> not shown' );
// No constants defined in this process: reads them as off.
dd_check( false === Mobo_Core_Health_Reporter::debug_display_effective(), 'constants undefined -> not shown' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', true );
dd_check( true === Mobo_Core_Health_Reporter::debug_display_effective(), 'constants WP_DEBUG + WP_DEBUG_DISPLAY true -> shown' );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
