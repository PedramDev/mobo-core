<?php
/**
 * 10.34.81: data_health_unrepaired rows (one per detector) carry the detector
 * name and counts in their title, so they no longer look like duplicates.
 *
 * Run: php tests-dev/data-health-title-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;
function check( $label, $ok ) {
	if ( $ok ) { $GLOBALS['__pass']++; echo "  ok   - $label\n"; } else { $GLOBALS['__fail']++; echo "  FAIL - $label\n"; }
}
function absint( $v ) { return abs( (int) $v ); }
require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-data-health-detectors.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-source-brand.php';
require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-problem-wiring.php';
$W = 'Mobo_Core_Problem_Wiring';

$a = $W::data_health_title( 'dup_product_guid', 3, 0 );
$b = $W::data_health_title( 'attachment_file_missing', 0, 12 );
$c = $W::data_health_title( 'stock_meta_invalid', 2, 5 );
check( 'titles of different detectors differ', $a !== $b && $b !== $c && $a !== $c );
check( 'title names the detector (Persian label)', false !== strpos( $a, 'محصول تکراری با شناسه ' . Mobo_Core_Source_Brand::name() . ' یکسان' ) && false === strpos( $a, 'موبو' ) );
check( 'admin-confirm count shown', false !== strpos( $a, '(3 نیاز به تأیید)' ) && false === strpos( $a, 'فقط گزارش' ) );
check( 'report-only count shown', false !== strpos( $b, '(12 فقط گزارش)' ) && false === strpos( $b, 'تأیید' ) );
check( 'both counts shown', false !== strpos( $c, '(2 نیاز به تأیید، 5 فقط گزارش)' ) );
check( 'unknown detector falls back to its id', false !== strpos( $W::data_health_title( 'future_detector_x', 1, 0 ), 'future_detector_x' ) );
$longest = 0;
foreach ( Mobo_Core_Data_Health_Detectors::definitions() as $id => $def ) { $longest = max( $longest, strlen( $W::data_health_title( $id, 999, 999 ) ) ); }
check( 'every detector title fits the 190-byte stored title (realistic counts)', $longest <= 190 );
check( 'counts come before the label (a cut can only shorten the label)', 0 === strpos( $c, 'سلامت داده (2' ) );

echo "\n" . $GLOBALS['__pass'] . ' passed, ' . $GLOBALS['__fail'] . " failed\n";
exit( $GLOBALS['__fail'] > 0 ? 1 : 0 );
