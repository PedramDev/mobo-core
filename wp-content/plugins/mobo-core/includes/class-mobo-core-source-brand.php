<?php
/**
 * Source brand name for admin-facing texts.
 *
 * The Backend provisions each Connection with its Source's display name
 * (`source_display_name`, stored as `display_name`). Admin texts use it instead of
 * a hard-coded shop name. Customer-facing texts are out of scope (10.34.86).
 *
 * @package MoboCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mobo_Core_Source_Brand {

	/** Neutral word used when no provisioned brand name is known. */
	const FALLBACK = 'منبع';

	/** Placeholder names the plugin itself writes before provisioning. */
	const PLACEHOLDER_NAMES = array( 'Default Connection', 'Pending Connection' );

	/** @var array<int,string> Per-request cache keyed by Connection id. */
	private static $cache = array();

	/**
	 * Brand name of a Connection's Source, plain text (escape at output).
	 *
	 * @param int $connection_id Connection id; 0 means the effective Connection.
	 * @return string
	 */
	public static function name( $connection_id = 0 ) {
		$connection_id = absint( $connection_id );
		if ( $connection_id <= 0 && class_exists( 'Mobo_Core_Connection_Context' ) ) {
			$connection_id = absint( Mobo_Core_Connection_Context::get_effective_connection_id() );
		}
		if ( isset( self::$cache[ $connection_id ] ) ) {
			return self::$cache[ $connection_id ];
		}
		$row = ( $connection_id > 0 && class_exists( 'Mobo_Core_Connection_Repository' ) )
			? Mobo_Core_Connection_Repository::get_by_id( $connection_id )
			: null;
		$name = self::from_row( $row );
		self::$cache[ $connection_id ] = $name;
		return $name;
	}

	/**
	 * Brand name from a Connection row, or the neutral fallback.
	 *
	 * @param array|null $row Connection row.
	 * @return string
	 */
	public static function from_row( $row ) {
		$name = is_array( $row ) ? trim( sanitize_text_field( (string) ( $row['display_name'] ?? '' ) ) ) : '';
		if ( '' === $name || in_array( $name, self::PLACEHOLDER_NAMES, true ) ) {
			return self::FALLBACK;
		}
		return $name;
	}

	/** Drop the per-request cache (after provisioning or in tests). */
	public static function reset_cache() {
		self::$cache = array();
	}
}
