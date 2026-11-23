<?php
/**
 * In-process stand-in for the Backend during the attribute-hold integration suite / live
 * check: no request ever leaves this PHP process.
 *  - the self-runner loopback kick (it would wake a web worker running another PHP) is
 *    answered locally, so every event runs in this process;
 *  - the Portal API (staging base 127.0.0.1:5080/5081) is never contacted: the only call
 *    the flows make (ProductUpdated's Simple-topology probe, get-variants-count) is answered
 *    with the snapshot size the test sends; anything else is refused locally.
 *
 * Include from a WP-CLI eval-file script after WordPress has loaded.
 */

$GLOBALS['ahf_backend_variant_count'] = 6;
$GLOBALS['ahf_backend_refused']       = array();

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$headers = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();
		if ( isset( $headers['X-Mobo-Self-Runner'] ) ) {
			return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 202, 'message' => 'Accepted' ), 'cookies' => array() );
		}
		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		$port = (int) wp_parse_url( (string) $url, PHP_URL_PORT );
		if ( in_array( $host, array( '127.0.0.1', 'localhost' ), true ) && in_array( $port, array( 5080, 5081 ), true ) ) {
			if ( false !== strpos( (string) $url, '/get-variants-count' ) ) {
				return array( 'headers' => array( 'content-type' => 'application/json' ), 'body' => (string) absint( $GLOBALS['ahf_backend_variant_count'] ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
			}
			$GLOBALS['ahf_backend_refused'][] = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
			return new WP_Error( 'ahf_backend_not_contacted', 'The test never contacts the local Backend.' );
		}
		return $pre;
	},
	1,
	3
);

/* A circuit opened by earlier staging runs would make the probe fail fast (and the
 * ProductUpdated wait): close it for this connection. */
if ( class_exists( 'Mobo_Core_Network_Resilience' ) && class_exists( 'Mobo_Core_Connection_Repository' ) ) {
	$ahf_default = Mobo_Core_Connection_Repository::get_default();
	Mobo_Core_Network_Resilience::record_success( 'portal_api', absint( $ahf_default['id'] ?? 0 ) );
}
