<?php
/**
 * Standalone test (batch E item 4): rounding after markup can never produce a
 * zero WooCommerce price (WooCommerce would sell for free). A non-positive sale
 * is dropped; a non-positive regular price makes the object unavailable.
 *
 * Run: php tests-dev/price-zero-guard-test.php   (PHP 7.4 and 8.x)
 */

require __DIR__ . '/pricing-test-stubs.php';

$calc   = new Mobo_Core_Price_Calculator( new Mobo_Core_Legacy_Rules() );
$format = new ReflectionMethod( $calc, 'format_pair' );
$format->setAccessible( true );
$pair = function ( $regular, $sale ) use ( $calc, $format ) {
	return $format->invoke( $calc, $regular, $sale, $regular, '', array(), 'static-price', 'product' );
};

echo "E4 zero-price guard\n";
t_setting( 'mobo_core_price_rounding_step', 1000 );
t_setting( 'mobo_core_price_rounding_mode', 'down' );

$p = $pair( 400, '' );
t_check( ! empty( $p['unavailable'] ), 'regular 400 rounded down to 0 => unavailable, not a free product' );
t_same( '', $p['regular_price'], 'unavailable pair clears the regular price (not "0")' );
t_same( 'calculated-price-not-positive', isset( $p['unavailable_reason'] ) ? $p['unavailable_reason'] : '', 'reason recorded' );

$p = $pair( 5400, 300 );
t_check( empty( $p['unavailable'] ) && '' === $p['error'], 'regular stays sellable' );
t_same( '5000', (string) $p['regular_price'], 'regular rounded down to 5000' );
t_same( '', $p['sale_price'], 'sale 300 rounded down to 0 is dropped (no free sale)' );

$p = $pair( 5400, 2600 );
t_same( '2000', (string) $p['sale_price'], 'positive rounded sale is kept' );

t_setting( 'mobo_core_price_rounding_step', 0 );
$p = $pair( 0, '' );
t_check( ! empty( $p['unavailable'] ), 'a computed zero regular price is unavailable even without rounding' );
$p = $pair( 1200, 0 );
t_same( '', $p['sale_price'], 'a computed zero sale is dropped even without rounding' );
t_same( '1200', (string) $p['regular_price'], 'regular untouched' );

$src = (string) file_get_contents( $t_inc . 'class-mobo-core-price-calculator.php' );
t_check( substr_count( $src, "unavailable_price_pair( 'calculated-price-not-positive' )" ) >= 2, 'guard also applied after the compatibility filter' );

t_done();
