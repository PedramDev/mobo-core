<?php
/**
 * 10.34.97 owner decision: the store never sees which supplier is behind a connection.
 * The admin never prints the technical source key or the source website (connection
 * selector, connection info card, purchase page status).
 */
$root = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/';
$pass = 0;
$fail = 0;
function sk_check( $ok, $label ) {
	global $pass, $fail;
	if ( $ok ) { $pass++; echo "  ok   - $label\n"; } else { $fail++; echo "  FAIL - $label\n"; }
}
$admin = (string) file_get_contents( $root . 'includes/class-mobo-core-admin.php' );
sk_check( '' !== $admin, 'admin class read' );
sk_check( 1 === preg_match( '/[$]label = [$]name [.] \' — \' [.] [$]status [.] [$]default_badge [.]/u', $admin ), 'selector label is name — state — default (no source key)' );
sk_check( false === strpos( $admin, '$source_name' ), 'selector no longer builds a source-key label' );
sk_check( false === strpos( $admin, 'mobo-admin-meta-row__label">منبع</span>' ), 'connection card has no «منبع» (source key) row' );
sk_check( false === strpos( $admin, 'mobo-admin-meta-row__label">سایت منبع</span>' ), 'connection card has no «سایت منبع» row' );
sk_check( false === strpos( $admin, '$source_site_url' ), 'source website is not read for display' );
sk_check( 1 === preg_match( "/[$]source_label\s+= [$]source_ready\s+[?] [(] '' !== [$]display_name [?] [$]display_name : 'تعیین شده' [)]\s+: [(] '' !== [$]source_key [?] 'آماده‌سازی ناقص' : 'هنوز تعیین نشده' [)];/u", $admin ), 'purchase status never falls back to the source key' );
/* No admin output prints the raw key. */
sk_check( 0 === preg_match( '/esc_(?:html|attr)[(] [^;]*[$]source_key[^;]*[)]/u', $admin ), 'no esc_html/esc_attr of $source_key' );
echo "$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
