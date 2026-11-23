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
	 * Attribute-guard (pure): name key that treats visually equivalent Persian
	 * spellings as one name: Arabic yeh/alef maksura -> Persian yeh, Arabic kaf ->
	 * Persian keheh, ZWNJ -> space (a separator), ZWJ / soft hyphen / tatweel
	 * removed, Persian/Arabic digits -> Latin, whitespace collapsed, case folded.
	 *
	 * @param mixed $name Raw attribute name.
	 * @return string
	 */
	public static function name_fold_key( $name ) {
		$v = self::canonical_value( $name );
		$v = strtr(
			$v,
			array(
				"\xD9\x8A" => "\xDB\x8C", // ي -> ی
				"\xD9\x89" => "\xDB\x8C", // ى -> ی
				"\xD9\x83" => "\xDA\xA9", // ك -> ک
				"\xE2\x80\x8C" => ' ',    // ZWNJ -> separator
				"\xE2\x80\x8D" => '',     // ZWJ
				"\xC2\xAD" => '',         // soft hyphen
				"\xD9\x80" => '',         // tatweel
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			)
		);
		$v = preg_replace( '/\s+/u', ' ', $v );
		$v = trim( null === $v ? '' : $v );
		$v = function_exists( 'mb_strtolower' ) ? mb_strtolower( $v, 'UTF-8' ) : strtolower( $v );
		return sanitize_title( $v );
	}

	/**
	 * Attribute-guard (pure): problems of one product's attribute NAMES.
	 * - empty_name: a non-empty name whose WooCommerce key (sanitize_title) is
	 *   empty: it would become a nameless attribute / taxonomy;
	 * - name_collision: names that are the same name spelled differently and get
	 *   DIFFERENT WooCommerce keys (same name_fold_key: ZWNJ vs space, Arabic vs
	 *   Persian yeh/kaf) — WooCommerce would show two look-alike attributes; with
	 *   $rows_unique also two rows with the same key (WooCommerce would merge them).
	 *   Without $rows_unique the same key is simply the same attribute.
	 * The same name repeated across variants is not a problem; with $rows_unique
	 * (product attribute rows, or the rows of ONE variant) a repeated name is a
	 * duplicate row that WooCommerce would merge, reported as name_collision.
	 *
	 * @param array $names Raw names.
	 * @param bool  $rows_unique Each name must appear once.
	 * @return array<int,array{reason:string,attribute:string,values:array}>
	 */
	public static function name_problems( $names, $rows_unique = false ) {
		$problems = array();
		$by_slug  = array();
		$by_fold  = array();
		$seen     = array();
		foreach ( (array) $names as $raw ) {
			$canonical = self::canonical_value( $raw );
			if ( '' === $canonical ) {
				continue;
			}
			if ( isset( $seen[ $canonical ] ) ) {
				if ( $rows_unique ) {
					$problems[] = array( 'reason' => 'name_collision', 'attribute' => $canonical, 'values' => array( $canonical, (string) $raw ) );
				}
				continue;
			}
			$seen[ $canonical ] = true;
			$slug = sanitize_title( $canonical );
			if ( '' === $slug ) {
				$problems[] = array( 'reason' => 'empty_name', 'attribute' => $canonical, 'values' => array( $canonical ) );
				continue;
			}
			$fold = self::name_fold_key( $canonical );
			if ( isset( $by_slug[ $slug ] ) ) {
				/* Same WooCommerce key = the same attribute ("Color" / "color", "Size:" /
				 * "Size") across variants: not a problem. Only two ROWS of one product (or
				 * one variant) with the same key would be merged by WooCommerce. */
				if ( $rows_unique ) {
					$problems[] = array( 'reason' => 'name_collision', 'attribute' => $by_slug[ $slug ], 'values' => array( $by_slug[ $slug ], $canonical ) );
				}
				continue;
			}
			if ( '' !== $fold && isset( $by_fold[ $fold ] ) ) {
				$problems[] = array( 'reason' => 'name_collision', 'attribute' => $by_fold[ $fold ], 'values' => array( $by_fold[ $fold ], $canonical ) );
				continue;
			}
			$by_slug[ $slug ] = $canonical;
			if ( '' !== $fold ) {
				$by_fold[ $fold ] = $canonical;
			}
		}
		return $problems;
	}

	/**
	 * Attribute-guard (pure): two Source variants of one page with the same
	 * selection (identical WooCommerce attribute signature) would resolve to one
	 * WooCommerce variation; the second save then fails identity verification.
	 *
	 * @param array $selections variant guid => normalized attribute map.
	 * @return array<int,array{reason:string,attribute:string,values:array}>
	 */
	public static function duplicate_selection_problems( $selections ) {
		$problems = array();
		$by_signature = array();
		foreach ( (array) $selections as $guid => $attributes ) {
			$signature = self::attribute_signature( $attributes );
			if ( '' === $signature ) {
				continue;
			}
			if ( isset( $by_signature[ $signature ] ) ) {
				$problems[] = array( 'reason' => 'duplicate_selection', 'attribute' => '', 'values' => array( (string) $by_signature[ $signature ], (string) $guid ) );
				continue;
			}
			$by_signature[ $signature ] = $guid;
		}
		return $problems;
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
