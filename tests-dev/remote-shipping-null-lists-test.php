<?php
/**
 * The Source sends JSON null for "no restriction" in countries / states / cities / rules, and the Backend passed it on.
 * The shape validator (10.33.44.1+) rejected the WHOLE shipping list for that, so no site stored a new list. null is
 * accepted like an absent key (normalize_methods() already reads it as an empty list); a present non-list value and a
 * bad location id are still malformed.
 */
define( 'ABSPATH', __DIR__ . '/' );
$root = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/';
$pass = 0;
$fail = 0;
function rs_check( $ok, $label ) {
	global $pass, $fail;
	if ( $ok ) { $pass++; echo "  ok   - $label\n"; } else { $fail++; echo "  FAIL - $label\n"; }
}
function add_action( ...$a ) {}
function add_filter( ...$a ) {}
function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $s ) ); }
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function sanitize_textarea_field( $s ) { return trim( (string) $s ); }

require $root . 'includes/class-mobo-core-remote-shipping-methods.php';
$rc    = new ReflectionClass( 'Mobo_Core_Remote_Shipping_Methods' );
$obj   = $rc->newInstanceWithoutConstructor();
$shape = $rc->getMethod( 'remote_shipping_method_shape_is_safe' );
$shape->setAccessible( true );
$norm  = $rc->getMethod( 'normalize_methods' );
$norm->setAccessible( true );
$safe  = function ( $m ) use ( $shape, $obj ) { return true === $shape->invoke( $obj, $m ); };

// Real Source rows as the Backend serves them (decoded like the plugin's json_decode( ..., true )).
$tipax_free = json_decode( '{"id":148395513,"type":"free","status":["approved"],"title":"ارسال رایگان","description":null,"minimum_weight":null,"maximum_weight":null,"minimum_subtotal":15000000,"maximum_subtotal":null,"minimum_cost":null,"maximum_cost":null,"round_cost":null,"cost":null,"position":14,"countries":[{"id":100000103,"name":"ایران","latitude":32.4279099,"longitude":53.6880455}],"states":null,"cities":null,"rules":null}', true );
$post_rules = json_decode( '{"id":148395514,"type":"rules","status":["approved"],"title":"پست پیشتاز","cost":35000,"position":3,"countries":[{"id":100000103,"name":"ایران"}],"states":null,"cities":null,"rules":[{"minimum_weight":null,"maximum_weight":null,"minimum_subtotal":0,"maximum_subtotal":2500000,"cost":158000},{"minimum_subtotal":2500001,"maximum_subtotal":5500000,"cost":188000}]}', true );
$pickup     = json_decode( '{"id":148395515,"type":"free","status":["approved"],"title":"تحویل حضوری","cost":null,"position":1,"countries":null,"states":null,"cities":null,"rules":null}', true );

rs_check( $safe( $tipax_free ), 'country list + null states/cities/rules is accepted' );
rs_check( $safe( $post_rules ), 'rules list + null states/cities is accepted' );
rs_check( $safe( $pickup ), 'all four lists null is accepted' );
rs_check( $safe( array( 'id' => 9, 'cost' => 1 ) ), 'lists absent is accepted (unchanged)' );

// Still malformed.
rs_check( ! $safe( array_merge( $pickup, array( 'states' => 'x' ) ) ), 'states as a string is rejected' );
rs_check( ! $safe( array_merge( $pickup, array( 'rules' => 5 ) ) ), 'rules as a number is rejected' );
rs_check( ! $safe( array_merge( $pickup, array( 'cities' => array( 'x' ) ) ) ), 'a non-object city row is rejected' );
rs_check( ! $safe( array_merge( $pickup, array( 'countries' => array( array( 'id' => 0, 'name' => 'x' ) ) ) ) ), 'country id 0 is rejected' );
rs_check( ! $safe( array_merge( $pickup, array( 'rules' => array( array( 'cost' => '1e3' ) ) ) ) ), 'rule cost in scientific notation is rejected' );

// null means "no restriction" after normalization, and the tariff data survives.
$out = $norm->invoke( $obj, array( $tipax_free, $post_rules, $pickup ) );
rs_check( 3 === count( $out ), 'all three methods are normalized' );
$by  = array();
foreach ( $out as $m ) { $by[ $m['id'] ] = $m; }
rs_check( array() === $by[148395515]['states'] && array() === $by[148395515]['cities'] && array() === $by[148395515]['countries'] && array() === $by[148395515]['rules'], 'null lists normalize to empty (no restriction)' );
rs_check( 1 === count( $by[148395513]['countries'] ), 'the country restriction is kept' );
rs_check( 2 === count( $by[148395514]['rules'] ), 'the tariff rules are kept' );

echo "\n$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
