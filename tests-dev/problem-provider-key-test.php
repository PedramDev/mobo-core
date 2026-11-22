<?php
/**
 * merge-1122: the problems health section must carry the Provider key exactly as
 * the Backend stores it. sanitize_key() turned "portal.ir" into "portalir", and
 * the Backend's ownership filter (SiteProblemIngest.Owns: item key == the site's
 * provider key) then dropped every item: the «مشکلات حل‌نشده» page stayed empty
 * although the 8082 canary reported 65 open problems.
 *
 * Run: php tests-dev/problem-provider-key-test.php   (PHP 7.4 and 8.x)
 */

define( 'ABSPATH', __DIR__ . '/' );

require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-provider-registry.php';
require __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-problem-report.php';

$failures = 0;
function check( $cond, $label ) {
	global $failures;
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $cond ) {
		$failures++;
	}
}

check( 'portal.ir' === Mobo_Core_Problem_Report::provider_key( 'portal.ir' ), 'portal.ir keeps its dot' );
check( 'portal.ir' === Mobo_Core_Problem_Report::provider_key( ' Portal.IR ' ), 'lowercased and trimmed like Provider_Registry::normalize_key' );
check( 'portal' === Mobo_Core_Problem_Report::provider_key( 'portal' ), 'plain key unchanged' );
check( 'ab-c_d.escript' === Mobo_Core_Problem_Report::provider_key( 'ab-c_d.e<script>' ), 'only [a-z0-9._-] survive' );
check( '' === Mobo_Core_Problem_Report::provider_key( '' ), 'empty stays empty (Backend treats it as site level)' );

$src = file_get_contents( __DIR__ . '/../wp-content/plugins/mobo-core/includes/class-mobo-core-problem-report.php' );
check( false !== strpos( $src, "'providerKey' => is_array( \$row ) ? self::provider_key( (string) ( \$row['provider_key'] ?? '' ) ) : ''," ), 'connection_meta() uses provider_key()' );
check( false === strpos( $src, "sanitize_key( (string) ( \$row['provider_key']" ), 'no sanitize_key() on the provider key' );

echo PHP_EOL . ( $failures ? "FAILED: {$failures}" : 'ALL PASS' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
