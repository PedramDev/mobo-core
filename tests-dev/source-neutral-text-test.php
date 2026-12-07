<?php
/**
 * 10.34.96 owner decision: the plugin serves several Sources, so merchant-visible texts never
 * name one Source (no "mobomobo.ir" in the plugin header or readme, no «موبو» for the Source in
 * the checkout compare errors), and the mixed-order matcher still finds its own message.
 */
$root = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/';
$pass = 0;
$fail = 0;
function sn_check( $ok, $label ) {
	global $pass, $fail;
	if ( $ok ) { $pass++; echo "  ok   - $label\n"; } else { $fail++; echo "  FAIL - $label\n"; }
}
$main   = (string) file_get_contents( $root . 'mobo-core.php' );
$readme = (string) file_get_contents( $root . 'readme.txt' );
$cv     = (string) file_get_contents( $root . 'includes/class-mobo-core-checkout-validator.php' );
preg_match( '/^ \* Description: (.*)$/m', $main, $m );
sn_check( isset( $m[1] ) && false === stripos( $m[1], 'mobomobo' ) && false !== strpos( $m[1], 'منبع‌یار' ), 'plugin Description names no Source (got: ' . ( $m[1] ?? '' ) . ')' );
sn_check( false === stripos( $readme, 'mobomobo' ), 'readme names no Source domain' );
sn_check( 1 === preg_match( '/strpos[(] [(]string[)] [$]error_text, ' . "'" . '([^' . "'" . ']+)' . "'" . ' [)]/u', $cv, $n ), 'mixed-order matcher found' );
$needle = $n[1] ?? '__none__';
sn_check( 1 === substr_count( $cv, "'سفارش ترکیبی است؛ آیتم «%s» " . $needle ), 'matcher text is part of the mixed-order error message' );
$probe = sprintf( 'سفارش ترکیبی است؛ آیتم «%s» محصول خود فروشگاه است و اجازه ارسال جزئی سفارش به منبع را نمی‌دهد.', 'کالا' );
sn_check( false !== strpos( $probe, $needle ), 'a formatted mixed-order error is classified as non_mobo_items_in_order' );
sn_check( false === strpos( $cv, 'سبد موبو' ) && false === strpos( $cv, '» در موبو' ) && false === strpos( $cv, 'غیرموبو' ), 'compare errors say «منبع», not «موبو»' );
echo "$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
