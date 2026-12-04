<?php
/**
 * Standalone test: Mobo_Core_Source_Brand (10.34.86 provisioned Source brand name).
 *
 * Run: php tests-dev/source-brand-test.php
 */

require __DIR__ . '/stubs.php';

class Mobo_Core_Connection_Context {
	public static $id = 0;
	public static function get_effective_connection_id() { return self::$id; }
}
class Mobo_Core_Connection_Repository {
	public static $rows = array();
	public static $reads = 0;
	public static function get_by_id( $id ) { self::$reads++; return isset( self::$rows[ $id ] ) ? self::$rows[ $id ] : null; }
}

require dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/class-mobo-core-source-brand.php';

echo "Mobo_Core_Source_Brand
";
Mobo_Core_Connection_Repository::$rows = array(
	1 => array( 'id' => 1, 'display_name' => 'گریفین' ),
	2 => array( 'id' => 2, 'display_name' => 'Default Connection' ),
	3 => array( 'id' => 3, 'display_name' => '  ' ),
	4 => array( 'id' => 4, 'display_name' => 'Pending Connection' ),
	5 => array( 'id' => 5, 'display_name' => '<b>Shop</b>' ),
);
mobo_assert_same( 'گریفین', Mobo_Core_Source_Brand::name( 1 ), 'provisioned name is used' );
mobo_assert_same( 'منبع', Mobo_Core_Source_Brand::name( 2 ), 'Default Connection placeholder falls back' );
mobo_assert_same( 'منبع', Mobo_Core_Source_Brand::name( 3 ), 'blank name falls back' );
mobo_assert_same( 'منبع', Mobo_Core_Source_Brand::name( 4 ), 'Pending Connection placeholder falls back' );
mobo_assert_same( 'Shop', Mobo_Core_Source_Brand::name( 5 ), 'markup is stripped' );
mobo_assert_same( 'منبع', Mobo_Core_Source_Brand::name( 99 ), 'unknown connection falls back' );

Mobo_Core_Connection_Context::$id = 1;
mobo_assert_same( 'گریفین', Mobo_Core_Source_Brand::name(), 'id 0 uses the effective Connection' );
Mobo_Core_Connection_Context::$id = 0;
Mobo_Core_Source_Brand::reset_cache();
mobo_assert_same( 'منبع', Mobo_Core_Source_Brand::name(), 'no effective Connection falls back' );

Mobo_Core_Source_Brand::reset_cache();
Mobo_Core_Connection_Repository::$reads = 0;
Mobo_Core_Source_Brand::name( 1 );
Mobo_Core_Source_Brand::name( 1 );
mobo_assert_same( 1, Mobo_Core_Connection_Repository::$reads, 'one read per Connection per request' );
mobo_assert_same( 'منبع', Mobo_Core_Source_Brand::from_row( null ), 'from_row(null) falls back' );

mobo_finish();
