<?php
/** Shared variation identity/signature policy. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Mobo_Core_Variation_Identity_Policy {
	/**
	 * Build the deterministic Woo variation selection signature used by both
	 * ordinary Product Sync and Repair duplicate/identity detection.
	 *
	 * @param mixed $attributes Attribute map.
	 * @return string
	 */
	public static function attribute_signature( $attributes ) {
		if ( ! is_array( $attributes ) || empty( $attributes ) ) {
			return '';
		}
		$normalized = array();
		foreach ( $attributes as $key => $value ) {
			$key   = preg_replace( '/^attribute_/', '', sanitize_title( (string) $key ) );
			$value = sanitize_title( (string) $value );
			if ( '' !== $key && '' !== $value ) {
				$normalized[ $key ] = $value;
			}
		}
		ksort( $normalized );
		return empty( $normalized ) ? '' : md5( wp_json_encode( $normalized ) );
	}

	/**
	 * Mapping audit #1/#3 (pure): exact canonical form of an attribute value —
	 * entities decoded, Unicode NFC, NBSP -> space, whitespace collapsed. ZWNJ,
	 * case, punctuation and x vs multiplication sign are KEPT (sanitize_title
	 * drops them).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function canonical_value( $value ) {
		$value = html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( class_exists( 'Normalizer' ) ) {
			$nfc = Normalizer::normalize( $value, Normalizer::FORM_C );
			if ( is_string( $nfc ) ) {
				$value = $nfc;
			}
		}
		$value = str_replace( "\xC2\xA0", ' ', $value );
		$value = preg_replace( '/[ \t\r\n]+/u', ' ', $value );
		return trim( null === $value ? '' : $value );
	}

	/** Pure: canonical attribute map (key = sanitize_title key, value = canonical_value). @return array */
	public static function canonical_map( $attributes ) {
		$out = array();
		foreach ( is_array( $attributes ) ? $attributes : array() as $key => $value ) {
			$key = preg_replace( '/^attribute_/', '', sanitize_title( (string) $key ) );
			$value = self::canonical_value( $value );
			if ( '' !== $key && '' !== $value ) {
				$out[ $key ] = $value;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Mapping audit #1/#3 (pure): problems of one product's attribute values.
	 * - collision: two distinct canonical values with the same sanitize_title
	 *   slug (WooCommerce cannot tell them apart: they would merge into one
	 *   variation / one storefront option);
	 * - delimiter: a value containing "|" (WooCommerce splits it);
	 * - supplementary: a 4-byte character on a site whose postmeta cannot store
	 *   it (stored as an entity on the variation, decoded on the parent).
	 *
	 * @param array $values_by_attribute name => list of values.
	 * @param bool  $supplementary_ok    postmeta stores 4-byte characters.
	 * @return array<int,array{reason:string,attribute:string,values:array}>
	 */
	public static function value_problems( $values_by_attribute, $supplementary_ok = true ) {
		$problems = array();
		foreach ( (array) $values_by_attribute as $name => $values ) {
			$by_slug = array();
			foreach ( (array) $values as $value ) {
				$canonical = self::canonical_value( $value );
				if ( '' === $canonical ) {
					continue;
				}
				if ( false !== strpos( $canonical, '|' ) ) {
					$problems[] = array( 'reason' => 'delimiter', 'attribute' => (string) $name, 'values' => array( $canonical ) );
				}
				if ( ! $supplementary_ok && preg_match( '/[\xF0-\xF4][\x80-\xBF]{3}/', $canonical ) ) {
					$problems[] = array( 'reason' => 'supplementary', 'attribute' => (string) $name, 'values' => array( $canonical ) );
				}
				$slug = sanitize_title( $canonical );
				if ( '' === $slug ) {
					continue;
				}
				if ( isset( $by_slug[ $slug ] ) && ! in_array( $canonical, $by_slug[ $slug ], true )
					&& ! in_array( mb_strtolower( $canonical, 'UTF-8' ), array_map( function ( $v ) { return mb_strtolower( $v, 'UTF-8' ); }, $by_slug[ $slug ] ), true ) ) {
					$by_slug[ $slug ][] = $canonical;
				} elseif ( ! isset( $by_slug[ $slug ] ) ) {
					$by_slug[ $slug ] = array( $canonical );
				}
			}
			foreach ( $by_slug as $slug => $group ) {
				if ( count( $group ) > 1 ) {
					$problems[] = array( 'reason' => 'collision', 'attribute' => (string) $name, 'values' => array_values( $group ) );
				}
			}
		}
		return $problems;
	}
}
