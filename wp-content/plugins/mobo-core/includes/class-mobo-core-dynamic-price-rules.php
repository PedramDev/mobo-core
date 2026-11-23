<?php
/**
 * Dynamic pricing rule coverage: validation, admin warnings and the runtime
 * fallback used when no active range matches a Source price.
 *
 * Rows use the stored shape:
 *   { "is_active": "true"|"false", "low": 0, "high": 1000000 (0 = no cap),
 *     "benefit_type": "static"|"percentage", "benefit": 50000 }
 *
 * Range matching uses the integer part of the price (rows are contiguous
 * integers: next.low = previous.high + 1), identical to the historical calculator.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Mobo_Core_Dynamic_Price_Rules {

	/** @return array<int,array> Clean list of array rows. */
	public static function rows( $rows ) {
		if ( is_string( $rows ) ) {
			$rows = json_decode( $rows, true );
		}
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$out = array();
		foreach ( array_values( $rows ) as $row ) {
			if ( is_array( $row ) ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	public static function is_active_row( $row ) {
		return is_array( $row ) && isset( $row['is_active'] ) && 'true' === strtolower( trim( (string) $row['is_active'] ) );
	}

	private static function bound( $row, $key ) {
		return isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) ? max( 0, (int) floor( (float) $row[ $key ] ) ) : 0;
	}

	/**
	 * Coverage problems for a rule set. Used both as save-time validation errors
	 * (when dynamic pricing is selected) and as runtime admin warnings.
	 *
	 * @param mixed $rows Rows or JSON.
	 * @return array<int,string> Persian messages; empty when coverage is complete.
	 */
	public static function coverage_problems( $rows ) {
		$rows = self::rows( $rows );
		$problems = array();
		if ( empty( $rows ) ) {
			$problems[] = 'هیچ قانون داینامیکی تعریف نشده است؛ حداقل یک ردیف با سود مشخص اضافه کنید.';
			return $problems;
		}
		$has_active = false;
		$count = count( $rows );
		foreach ( $rows as $index => $row ) {
			$number = $index + 1;
			$low = self::bound( $row, 'low' );
			$high = self::bound( $row, 'high' );
			if ( self::is_active_row( $row ) ) {
				$has_active = true;
			} else {
				$range = $high > 0
					? sprintf( '%s تا %s', number_format( $low ), number_format( $high ) )
					: sprintf( 'از %s به بالا', number_format( $low ) );
				$problems[] = sprintf( 'ردیف %d غیرفعال است ولی بازه %s را اشغال می‌کند؛ کالاهای این بازه هیچ قانون فعالی ندارند. این ردیف را حذف یا فعال کنید.', $number, $range );
			}
			if ( $index === $count - 1 && $high > 0 ) {
				$problems[] = sprintf( 'آخرین ردیف سقف %s دارد؛ کالاهای گران‌تر از این مبلغ هیچ قانونی ندارند. سقف آخرین ردیف را خالی یا ۰ بگذارید (یعنی بدون سقف).', number_format( $high ) );
			}
		}
		if ( ! $has_active ) {
			$problems[] = 'هیچ ردیف فعالی وجود ندارد؛ حداقل یک ردیف را فعال کنید.';
		}
		return $problems;
	}

	/**
	 * First active row matching the integer price, or null.
	 *
	 * @param mixed $rows Rows.
	 * @param int   $price Integer Source/store price used for range selection.
	 * @return array|null
	 */
	public static function match( $rows, $price ) {
		$price = (int) $price;
		foreach ( self::rows( $rows ) as $row ) {
			if ( ! self::is_active_row( $row ) ) {
				continue;
			}
			$low = isset( $row['low'] ) ? intval( $row['low'] ) : 0;
			$high = isset( $row['high'] ) ? intval( $row['high'] ) : 0;
			if ( $price < $low || ( $high > 0 && $price > $high ) ) {
				continue;
			}
			return $row;
		}
		return null;
	}

	/**
	 * Base markup when no active rule matches: the nearest active rule. A price
	 * inside a disabled/missing range uses the closest active range below it (the
	 * one that ends nearest to the price); a price below every active range uses
	 * the first active range above it. Returns null only when no active row exists.
	 *
	 * @param mixed $rows Rows.
	 * @param int   $price Integer price.
	 * @return array|null
	 */
	public static function fallback( $rows, $price ) {
		$price = (int) $price;
		$below = null;
		$below_distance = PHP_INT_MAX;
		$above = null;
		$above_distance = PHP_INT_MAX;
		foreach ( self::rows( $rows ) as $row ) {
			if ( ! self::is_active_row( $row ) ) {
				continue;
			}
			$low = isset( $row['low'] ) ? intval( $row['low'] ) : 0;
			$high = isset( $row['high'] ) ? intval( $row['high'] ) : 0;
			if ( $high > 0 && $high < $price ) {
				$distance = $price - $high;
				if ( $distance < $below_distance ) {
					$below = $row;
					$below_distance = $distance;
				}
			} elseif ( $low > $price ) {
				$distance = $low - $price;
				if ( $distance < $above_distance ) {
					$above = $row;
					$above_distance = $distance;
				}
			}
		}
		return null !== $below ? $below : $above;
	}

	/**
	 * Owner decision Q23: a benefit applies exactly as written ("12.5" = 12.5 %).
	 * Robust parsing for static and percentage benefits:
	 *  - Persian (U+06F0-06F9) and Arabic (U+0660-0669) digits -> Latin;
	 *  - a leading/trailing "%" / "٪", currency word (تومان, ریال, toman, rial,
	 *    IRT, IRR) and spaces are ignored;
	 *  - thousands separators removed: "," "٬" (U+066C) "،" (U+060C) and spaces;
	 *  - decimal point: "." or "٫" (U+066B); for a PERCENTAGE also "/" (the
	 *    Persian decimal slash: "12/5" = 12.5);
	 *  - a STATIC amount with exactly three digits after a single "." and no other
	 *    separator ("50.000") is read as thousands (50000) and flagged ambiguous;
	 *  - a negative value means 0 (never negative), flagged 'negative'; every
	 *    dash form counts (U+2010-2015, U+2212, U+FE63, U+FF0D);
	 *  - a PERCENTAGE with a separator followed by one or two digits ("12,5")
	 *    keeps the 10.33.67 reading (125) and is flagged 'percent_separator' -
	 *    the merchant probably meant 12.5;
	 *  - a unit that does not match the row ("5%" in a static row, "12 تومان" in
	 *    a percentage row) is flagged 'unit_mismatch' (the number is applied);
	 *  - any other leftover character: the digits-only value (the 10.33.67
	 *    reading, with Persian digits understood), flagged 'unrecognized' - never
	 *    a silent 0.
	 *
	 * @param mixed  $raw  Stored benefit.
	 * @param string $type static|percentage.
	 * @return array{value:float,ambiguous:bool,problem:string} problem: '' |
	 *         negative | unrecognized | percent_separator | unit_mismatch.
	 */
	public static function parse_benefit( $raw, $type = 'static' ) {
		$result = static function ( $value, $ambiguous = false, $problem = '' ) {
			return array( 'value' => max( 0.0, (float) $value ), 'ambiguous' => (bool) $ambiguous, 'problem' => (string) $problem );
		};
		if ( is_int( $raw ) || is_float( $raw ) ) {
			return $raw < 0 ? $result( 0.0, false, 'negative' ) : $result( $raw );
		}
		$text = trim( (string) $raw );
		$text = strtr(
			$text,
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
				'٫' => '.', "\u{2212}" => '-', "\u{2010}" => '-', "\u{2011}" => '-', "\u{2012}" => '-',
				"\u{2013}" => '-', "\u{2014}" => '-', "\u{2015}" => '-', "\u{FE63}" => '-', "\u{FF0D}" => '-',
			)
		);
		$has_percent  = 1 === preg_match( '/[%٪]/u', $text );
		$has_currency = 1 === preg_match( '/تومان|تومن|ریال|tomans?|rials?|irt|irr/iu', $text );
		$mismatch     = ( 'percentage' === $type && $has_currency ) || ( 'percentage' !== $type && $has_percent );
		/* "12%", "50000 تومان", "IRT 50,000": unit marks at either end. */
		$unit = '(?:[\s\x{00A0}\x{200C}%٪]|تومان|تومن|ریال|tomans?|rials?|irt|irr)+';
		$text = (string) preg_replace( '/^' . $unit . '|' . $unit . '$/iu', '', $text );
		if ( '' === $text ) {
			return $result( 0.0 );
		}
		if ( '-' === substr( $text, 0, 1 ) ) {
			return $result( 0.0, false, 'negative' );
		}
		if ( 'percentage' === $type ) {
			$text = str_replace( '/', '.', $text );
			if ( 1 === preg_match( '/[,٬،]\d{1,2}(?!\d)/u', $text ) ) {
				/* "12,5": 12.5 or 125? Keep the 10.33.67 reading, never guess silently. */
				$digits = (string) preg_replace( '/[^0-9]/', '', $text );
				return $result( '' === $digits ? 0.0 : (float) $digits, false, 'percent_separator' );
			}
		}
		$had_separator = 1 === preg_match( '/[,٬،\s\x{00A0}\x{200C}]/u', $text );
		$text          = (string) preg_replace( '/[,٬،\s\x{00A0}\x{200C}]/u', '', $text );
		$ambiguous     = false;
		if ( 'percentage' !== $type && ! $had_separator && 1 === preg_match( '/^\d+\.\d{3}$/', $text ) ) {
			$text      = str_replace( '.', '', $text );
			$ambiguous = true;
		} elseif ( 'percentage' !== $type && 1 === preg_match( '/^\d{1,3}(\.\d{3}){2,}$/', $text ) ) {
			/* "1.250.000": several dot groups of three can only be thousands. */
			$text = str_replace( '.', '', $text );
		}
		if ( '' !== $text && is_numeric( $text ) && 1 === preg_match( '/^\d*\.?\d*$/', $text ) ) {
			return $result( (float) $text, $ambiguous, $mismatch ? 'unit_mismatch' : '' );
		}
		$digits = (string) preg_replace( '/[^0-9]/', '', $text );
		return $result( '' === $digits ? 0.0 : (float) $digits, false, 'unrecognized' );
	}
}
