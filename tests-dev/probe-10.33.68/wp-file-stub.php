<?php
/**
 * Stand-in for wp-admin/includes/file.php in the probe harness.
 * PHP 7.4 compatible.
 */

if ( ! function_exists( 'get_filesystem_method' ) ) {
	function get_filesystem_method( $args = array(), $context = '', $allow_relaxed_file_ownership = false ) {
		return isset( $GLOBALS['mobo_test_fs_method'] ) ? $GLOBALS['mobo_test_fs_method'] : 'direct';
	}
}

if ( ! class_exists( 'Mobo_Test_Filesystem' ) ) {
	class Mobo_Test_Filesystem {
		public function is_writable( $path ) { return is_writable( $path ); }
		public function exists( $path ) { return file_exists( $path ); }
		public function is_dir( $path ) { return is_dir( $path ); }
		public function delete( $path, $recursive = false ) {
			mobo_test_rmtree( $path );
			return ! file_exists( $path );
		}
		public function move( $from, $to, $overwrite = false ) { return @rename( $from, $to ); }
	}
}

if ( ! function_exists( 'WP_Filesystem' ) ) {
	function WP_Filesystem( $args = false, $context = false, $allow_relaxed_file_ownership = false ) {
		$GLOBALS['wp_filesystem'] = new Mobo_Test_Filesystem();
		return true;
	}
}

if ( ! function_exists( 'unzip_file' ) ) {
	/* Same library WordPress uses first (_unzip_file_ziparchive). */
	function unzip_file( $file, $to ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $file ) ) {
			return new WP_Error( 'incompatible_archive', 'Incompatible Archive.' );
		}
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( false !== strpos( $name, '../' ) || 0 === strpos( $name, '/' ) ) {
				$zip->close();
				return new WP_Error( 'invalid_file_ziparchive', 'Could not extract file from archive.' );
			}
		}
		$ok = $zip->extractTo( $to );
		$zip->close();
		return $ok ? true : new WP_Error( 'copy_failed_ziparchive', 'Could not copy file.' );
	}
}
