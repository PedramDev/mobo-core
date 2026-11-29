<?php
/**
 * Release ZIP gate: run the 10.33.67 updater's own validate_package() (the code
 * live on customer sites that will install 10.33.68) against the built ZIP, plus
 * the 10.33.68 copy, and check the ZIP layout rules.
 *
 * Run: php tests-dev/probe-10.33.68/validate-zip-test.php [zip] [base-commit]
 * Skips (exit 0) when the ZIP does not exist yet.
 */

require __DIR__ . '/bootstrap.php';

$zip_file = isset( $argv[1] ) ? $argv[1] : 'C:/MOBO-WORK/release/mobo-core-10.33.68.zip';
$base     = isset( $argv[2] ) ? $argv[2] : '7b3ba8f';
if ( ! is_file( $zip_file ) ) {
	echo "SKIP: {$zip_file} not found\n";
	exit( 0 );
}
$repo = dirname( __DIR__, 2 );

/* The exact 10.33.67 updater, under another class name. */
$old_src = shell_exec( 'git -C ' . escapeshellarg( $repo ) . ' show ' . escapeshellarg( $base . ':wp-content/plugins/mobo-core/includes/class-mobo-core-remote-updater.php' ) );
mobo_assert( is_string( $old_src ) && false !== strpos( $old_src, 'class Mobo_Core_Remote_Updater' ), "10.33.67 updater read from {$base}" );
$old_file = $GLOBALS['mobo_test_root'] . '/updater-10.33.67.php';
file_put_contents( $old_file, str_replace( 'class Mobo_Core_Remote_Updater {', 'class Mobo_Core_Remote_Updater_10_33_67 {', $old_src ) );
require $old_file;
mobo_test_load( 'class-mobo-core-upgrade-preflight.php' );
mobo_test_load( 'class-mobo-core-remote-updater.php' );

/* Layout rules. */
$zip = new ZipArchive();
mobo_assert( true === $zip->open( $zip_file ), 'ZIP opens' );
$names = array();
$layout_ok = true;
$no_links = true;
for ( $i = 0; $i < $zip->numFiles; $i++ ) {
	$name = $zip->getNameIndex( $i );
	$names[] = $name;
	$layout_ok = $layout_ok && 0 === strpos( $name, 'mobo-core/' ) && false === strpos( $name, '\\' ) && false === strpos( $name, '../' );
	$opsys = 0;
	$attr  = 0;
	if ( $zip->getExternalAttributesIndex( $i, $opsys, $attr ) && ZipArchive::OPSYS_UNIX === $opsys ) {
		$no_links = $no_links && 0120000 !== ( ( $attr >> 16 ) & 0170000 );
	}
}
$main = $zip->getFromName( 'mobo-core/mobo-core.php' );
$manifest = json_decode( (string) $zip->getFromName( 'mobo-core/mobo-core-manifest.json' ), true );
$zip->close();
mobo_assert( $layout_ok, 'every entry is under mobo-core/ with forward slashes, no ..' );
mobo_assert( $no_links, 'no symlink entries' );
mobo_assert( 1 === preg_match( '/^\s*\*\s*Version:\s*10\.33\.68\s*$/m', (string) $main ), 'plugin header Version: 10.33.68' );
mobo_assert( false !== strpos( (string) $main, "define( 'MOBO_CORE_VERSION', '10.33.68' );" ), 'MOBO_CORE_VERSION 10.33.68' );
mobo_assert_same( '10.33.68', is_array( $manifest ) ? $manifest['version'] : '', 'manifest version 10.33.68' );
mobo_assert( isset( $manifest['files']['includes/class-mobo-core-upgrade-preflight.php'] ), 'manifest lists the new preflight class' );
mobo_assert( in_array( 'mobo-core/includes/class-mobo-core-upgrade-preflight.php', $names, true ), 'ZIP contains the new preflight class' );
mobo_assert_same( count( $manifest['files'] ) + 1, count( $names ), 'ZIP = manifest files + manifest (no untracked file)' );

/* The live 10.33.67 validate_package() and the 10.33.68 copy. */
foreach ( array( 'Mobo_Core_Remote_Updater_10_33_67' => '10.33.67 validate_package', 'Mobo_Core_Remote_Updater' => '10.33.68 validate_package' ) as $class => $label ) {
	$m = new ReflectionMethod( $class, 'validate_package' );
	$m->setAccessible( true );
	$copy = $GLOBALS['mobo_test_root'] . '/pkg-' . md5( $class ) . '.zip';
	copy( $zip_file, $copy );
	$result = $m->invoke( null, $copy, '10.33.68', 'probe-' . md5( $class ), '' );
	mobo_assert( is_array( $result ) && ! empty( $result['buildFingerprint'] ), "{$label} accepts the ZIP" . ( is_wp_error( $result ) ? ' (' . $result->get_error_code() . ': ' . $result->get_error_message() . ')' : '' ) );
	if ( is_array( $result ) ) {
		$fp = new ReflectionMethod( $class, 'build_fingerprint_from_files' );
		$fp->setAccessible( true );
		mobo_assert_same( $fp->invoke( null, $manifest['files'] ), $result['buildFingerprint'], "{$label}: fingerprint = manifest fingerprint" );
		$m2 = new ReflectionMethod( $class, 'validate_package' );
		$m2->setAccessible( true );
		$wrong = $m2->invoke( null, $copy, '10.33.69', 'probe2-' . md5( $class ), '' );
		mobo_assert( is_wp_error( $wrong ) && 'mobo_core_upgrade_version_invalid' === $wrong->get_error_code(), "{$label}: wrong targetVersion rejected" );
		mobo_test_rmtree( $result['stagingDir'] );
	}
}

mobo_test_finish();
