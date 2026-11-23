<?php
/**
 * Database test environment loader for the DB-backed suites in tests-dev.
 *
 * Environment variables win: MOBO_TEST_MYSQL_HOST / _PORT / _USER / _PASS.
 * Otherwise tests-dev/.db-test.env (git-ignored, machine-local) is read:
 *
 *   MOBO_TEST_MYSQL_HOST=127.0.0.1
 *   MOBO_TEST_MYSQL_PORT=3310
 *   MOBO_TEST_MYSQL_USER=root
 *   MOBO_TEST_MYSQL_PASS_FROM=C:\path\to\secrets.env:VARIABLE_NAME
 *
 * MOBO_TEST_MYSQL_PASS_FROM points at an existing local secrets file and the
 * variable inside it, so the password is never copied into the repository or
 * into this file. A literal MOBO_TEST_MYSQL_PASS=... line also works.
 */

if ( ! function_exists( 'mobo_db_test_env' ) ) {
	/**
	 * Populate the MOBO_TEST_MYSQL_* variables (putenv) from .db-test.env when
	 * they are not already set.
	 *
	 * @return void
	 */
	function mobo_db_test_env() {
		if ( false !== getenv( 'MOBO_TEST_MYSQL_HOST' ) && false !== getenv( 'MOBO_TEST_MYSQL_PASS' ) ) {
			return;
		}
		$file = __DIR__ . '/.db-test.env';
		if ( ! is_readable( $file ) ) {
			return;
		}
		$values = mobo_db_test_parse_env( (string) file_get_contents( $file ) );
		if ( ! isset( $values['MOBO_TEST_MYSQL_PASS'] ) && isset( $values['MOBO_TEST_MYSQL_PASS_FROM'] ) ) {
			$from = (string) $values['MOBO_TEST_MYSQL_PASS_FROM'];
			$cut  = strrpos( $from, ':' );
			if ( false !== $cut && $cut > 1 ) {
				$path = substr( $from, 0, $cut );
				$var  = substr( $from, $cut + 1 );
				if ( is_readable( $path ) ) {
					$secrets = mobo_db_test_parse_env( (string) file_get_contents( $path ) );
					if ( isset( $secrets[ $var ] ) ) {
						$values['MOBO_TEST_MYSQL_PASS'] = $secrets[ $var ];
					}
				}
			}
		}
		foreach ( array( 'MOBO_TEST_MYSQL_HOST', 'MOBO_TEST_MYSQL_PORT', 'MOBO_TEST_MYSQL_USER', 'MOBO_TEST_MYSQL_PASS' ) as $key ) {
			if ( false === getenv( $key ) && isset( $values[ $key ] ) ) {
				putenv( $key . '=' . $values[ $key ] );
			}
		}
	}

	/** @return array<string,string> KEY=VALUE lines (quotes stripped, # comments ignored). */
	function mobo_db_test_parse_env( $text ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] || false === strpos( $line, '=' ) ) {
				continue;
			}
			list( $key, $value ) = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( 0 === strpos( $key, 'export ' ) ) {
				$key = trim( substr( $key, 7 ) );
			}
			$value = trim( $value );
			if ( strlen( $value ) >= 2 && ( ( '"' === $value[0] && '"' === substr( $value, -1 ) ) || ( "'" === $value[0] && "'" === substr( $value, -1 ) ) ) ) {
				$value = substr( $value, 1, -1 );
			}
			$out[ $key ] = $value;
		}
		return $out;
	}
}
mobo_db_test_env();
