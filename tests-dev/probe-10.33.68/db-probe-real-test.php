<?php
/**
 * The preflight's SQL against a real MySQL/MariaDB server: scratch-table
 * CREATE/ALTER/DROP, GET_LOCK, the bounded Mobo postmeta COUNT and the charset
 * clause. Own scratch database (mobo_preflight_probe_test_<pid>), dropped on
 * exit. Skips (exit 0) when no server is configured (see db-real-helper.php).
 *
 * Run: MOBO_TEST_DB_ENV_FILE=... php tests-dev/probe-10.33.68/db-probe-real-test.php
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/db-real-helper.php';
mobo_test_load( 'class-mobo-core-upgrade-preflight.php' );

$scratch = 'mobo_preflight_probe_test_' . getmypid();
$link    = mobo_real_db_connect_or_skip( $scratch );

try {
	$db = new Mobo_Test_Mysqli_Wpdb( $link );

	/* Minimal WordPress-shaped posts/postmeta with the core meta_key index. */
	$link->query( 'CREATE TABLE wp_posts (ID bigint(20) unsigned NOT NULL AUTO_INCREMENT, post_type varchar(20) NOT NULL DEFAULT \'post\', PRIMARY KEY (ID)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' );
	$link->query( 'CREATE TABLE wp_postmeta (meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, post_id bigint(20) unsigned NOT NULL DEFAULT 0, meta_key varchar(255) DEFAULT NULL, meta_value longtext, PRIMARY KEY (meta_id), KEY post_id (post_id), KEY meta_key (meta_key(191))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' );
	$link->query( "INSERT INTO wp_posts (ID, post_type) VALUES (1,'product'),(2,'product_variation'),(3,'attachment'),(4,'post'),(5,'product')" );
	$rows = array(
		array( 1, 'product_guid' ), array( 1, '_mobo_product_source_hash' ), array( 1, 'mobo_sync_incomplete' ), array( 1, 'PortalProductId' ), array( 1, '_price' ),
		array( 2, 'variant_guid' ), array( 2, '_mobo_variant_seen_revision' ), array( 2, 'mobo_portal_variant_id' ), array( 2, 'attribute_pa_color' ),
		array( 3, '_mobo_image_guid' ), array( 4, 'product_guid' ), array( 5, 'xmobo_not_ours' ), array( 5, 'mobo_additional_price' ),
	);
	foreach ( $rows as $r ) {
		$link->query( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES ({$r[0]}, '" . $link->real_escape_string( $r[1] ) . "', 'x')" );
	}

	echo "scratch table probe\n";
	$probe = Mobo_Core_Upgrade_Preflight::probe_db_privileges( $db );
	mobo_assert( true === $probe['ok'], 'CREATE / ALTER ADD INDEX / ALTER DROP INDEX / DROP succeed' . ( $probe['ok'] ? '' : ' (' . $probe['step'] . ': ' . $probe['error'] . ')' ) );
	mobo_assert_same( false, $probe['leftover'], 'no leftover reported' );
	mobo_assert_same( null, $db->get_var( "SHOW TABLES LIKE 'wp\\_mobo\\_preflight\\_probe'" ), 'scratch table really gone' );
	mobo_assert( false !== strpos( Mobo_Core_Upgrade_Preflight::probe_charset_collate( $db ), 'utf8mb4' ), 'charset clause is utf8mb4' );
	$link->query( 'CREATE TABLE wp_mobo_preflight_probe (id int) ENGINE=InnoDB' );
	$probe = Mobo_Core_Upgrade_Preflight::probe_db_privileges( $db );
	mobo_assert( true === $probe['ok'] && null === $db->get_var( "SHOW TABLES LIKE 'wp\\_mobo\\_preflight\\_probe'" ), 'a leftover scratch table from a killed run is replaced and removed' );

	echo "GET_LOCK\n";
	mobo_assert_same( true, Mobo_Core_Upgrade_Preflight::probe_db_lock( $db ), 'GET_LOCK works and is released' );

	echo "bounded Mobo postmeta COUNT\n";
	$mariadb = Mobo_Core_Upgrade_Preflight::is_mariadb( $db );
	mobo_assert_same( false !== stripos( $link->server_info, 'mariadb' ), $mariadb, 'server family detected' );
	mobo_assert_same( 8, Mobo_Core_Upgrade_Preflight::count_mobo_postmeta_rows( $db ), 'counts _mobo_/mobo_/identity keys on products and variations only (not attachments, posts, _price, xmobo_)' );
	mobo_assert_same( '', $db->last_error, 'the bounded COUNT is valid SQL here' );
	$last = end( $db->queries );
	mobo_assert( $mariadb ? 0 === strpos( ltrim( $last ), 'SET STATEMENT max_statement_time=20 FOR SELECT' ) : false !== strpos( $last, 'MAX_EXECUTION_TIME(20000)' ), 'COUNT bounded the way this server honours' );
	$timeout_sql = $mariadb
		? 'SET STATEMENT max_statement_time=0.05 FOR SELECT SLEEP(2)'
		: "SELECT /*+ MAX_EXECUTION_TIME(50) */ BENCHMARK(500000000, MD5('mobo'))";
	@$db->get_var( $timeout_sql ); // PHP 7.4 mysqlnd warns on an interrupted statement.
	mobo_assert( 1 === preg_match( '/max_statement_time|maximum statement execution time|execution was interrupted/i', $db->last_error ), 'the server timeout error is the one the check recognises (' . $db->last_error . ')' );
} finally {
	mobo_real_db_drop( $link, $scratch );
	$link->close();
}

mobo_test_finish();
