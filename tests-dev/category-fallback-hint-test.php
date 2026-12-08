<?php
/**
 * 10.34.98: with «الزام نگاشت دستی» on, the fallback category never replaces a
 * missing mapping (the product goes to WooCommerce Uncategorized), but it is still
 * used for a new product the Source sends with no category at all. The field stays
 * editable; a red ✕ badge and exact texts say this, and JS keeps them in step
 * with the toggle.
 */
$root = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/';
$pass = 0;
$fail = 0;
function fh_check( $ok, $label ) {
	global $pass, $fail;
	if ( $ok ) { $pass++; echo "  ok   - $label\n"; } else { $fail++; echo "  FAIL - $label\n"; }
}
$admin  = (string) file_get_contents( $root . 'includes/class-mobo-core-admin.php' );
$js     = (string) file_get_contents( $root . 'assets/admin/js/pages/remaining.js' );
$css    = (string) file_get_contents( $root . 'assets/admin/css/mobo-admin-components.css' );
$policy = (string) file_get_contents( $root . 'includes/class-mobo-core-category-assignment-policy.php' );
$help   = 'محصول جدیدی که دسته منبعش نگاشت نشده به این دسته نمی‌رود؛ در دسته پیش‌فرض ووکامرس («دسته‌بندی نشده») قرار می‌گیرد تا نگاشتش را انجام دهید. این دسته فقط برای محصول جدیدی استفاده می‌شود که منبع هیچ دسته‌ای برایش نفرستاده.';
$note   = 'نگاشت دستی اجباری است: محصول جدیدی که دسته منبعش نگاشت نشده در «دسته‌بندی نشده» ووکامرس قرار می‌گیرد و هشدار «دسته نگاشت‌نشده» ثبت می‌شود. محصولاتی که از قبل دسته دارند، دسته فعلی‌شان را نگه می‌دارند.';
$badge  = '✕ برای دسته نگاشت‌نشده استفاده نمی‌شود';

fh_check( '' !== $admin && '' !== $js && '' !== $css, 'files read' );
fh_check( false === strpos( $admin . $js, 'جای نگاشت گمشده را نمی‌گیرد' ), 'old vague text is gone (PHP + JS)' );
fh_check( 1 === substr_count( $admin, $help ) && 1 === substr_count( $js, $help ), 'required-mode help text in PHP and JS' );
fh_check( 1 === substr_count( $admin, $note ) && 1 === substr_count( $js, $note ), 'required-mode note in PHP and JS' );
fh_check( 1 === substr_count( $admin, $badge ), 'badge text rendered once' );
fh_check( false !== strpos( $admin, "if ( 'mobo_default_category_id' === \$key ) : ?> <span class=\"mobo-fallback-limited-badge\" data-mobo-category-fallback-badge<?php echo \$mapping_required ? '' : ' hidden'; ?>>" ), 'badge only on the fallback field, hidden unless mapping is required' );
fh_check( false === strpos( $admin, "name=\"<?php echo esc_attr( \$key ); ?>\" class=\"mobo-category-select2 mobo-search-select\" disabled" ), 'fallback select is not disabled' );
fh_check( false !== strpos( $js, "var fallbackBadge = root.querySelector('[data-mobo-category-fallback-badge]');" ), 'JS finds the badge' );
fh_check( false !== strpos( $js, 'if (fallbackBadge) fallbackBadge.hidden = !required;' ), 'JS toggles the badge with the required switch' );
fh_check( false !== strpos( $css, '.mobo-fallback-limited-badge[hidden]' ) && false !== strpos( $css, 'color: #b32d2e;' ), 'badge is styled red and hides' );
/* The texts must match the policy: required -> Uncategorized, never the fallback. */
fh_check( 1 === preg_match( '/if \( ! [$]mapping_required && [$]default_id > 0 \) \{/', $policy ), 'policy: fallback used only when mapping is not required' );
fh_check( false !== strpos( $policy, "'existing-product-keeps-current'" ), 'policy: existing product with categories keeps them' );
echo "$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
