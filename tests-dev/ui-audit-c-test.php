<?php
/**
 * 10.34.85 UI audit, group C (pricing, currency, queues, images):
 *  [8]  pricing-tab precedence texts follow the legacy-precedence flag,
 *  [9]  currency-change notice matches the case, real menu path and labels,
 *  [10] image-refresh status reads scan state where the service writes it,
 *  [11] Reprice counts products skipped without the new price,
 *  [27] storage-migration notice: product title + Persian reason,
 *  [28] money-mode notice: تومان/ریال, neutral info, no push to conversion,
 *  [29] product-pricing policy messages shown in Persian,
 *  [30] fixed-profit summary has a unit,
 *  [31] Reprice/Recategorize texts and counts.
 * Review follow-ups: M4 one-time image-refresh pause, L4 Array.isArray,
 * L8 currency event stays open while a Reprice skipped products.
 *
 * Run: php tests-dev/ui-audit-c-test.php
 * PHP 7.4 compatible.
 */

require __DIR__ . '/pricing-test-stubs.php';

function get_the_title( $id ) { return isset( $GLOBALS['t_titles'][ $id ] ) ? $GLOBALS['t_titles'][ $id ] : ''; }
$GLOBALS['t_titles'] = array( 501 => 'گوشی &#8211; مدل <b>A</b>' );

require_once $t_inc . 'class-mobo-core-admin.php';
require_once $t_inc . 'class-mobo-core-image-refresh-queue.php';
require_once $t_inc . 'class-mobo-core-reprice-queue.php';
require_once $t_inc . 'class-mobo-core-recategorize-queue.php';
require_once $t_inc . 'class-mobo-core-storage-backfill.php';
require_once $t_inc . 'class-mobo-core-money-legacy-mode.php';
require_once $t_inc . 'class-mobo-core-source-brand.php';
require_once $t_inc . 'class-mobo-core-image-refresh-automation.php';

$A     = 'Mobo_Core_Admin';
$G     = 'Mobo_Core_Store_Currency_Guard';
$admin = (string) file_get_contents( $t_inc . 'class-mobo-core-admin.php' );
$fa    = function ( $s ) { return 1 === preg_match( '/[\x{0600}-\x{06FF}]/u', (string) $s ); };

echo "[8] pricing-tab precedence texts\n";
$new    = $A::pricing_precedence_texts( false );
$legacy = $A::pricing_precedence_texts( true );
t_check( false !== strpos( $new['head'], 'سود اختصاصی هر واریانت' ) && false !== strpos( $new['head'], 'بالاترین اولویت' ), 'default: variation add-on has the highest priority' );
t_check( 0 === strpos( $new['order'], 'ترتیب اعمال قیمت: سود اختصاصی واریانت ←' ), 'default order starts with the variation add-on' );
t_check( false !== strpos( $legacy['head'], 'سود اختصاصی درصدی محصول/والد بالاترین اولویت' ) && false === strpos( $legacy['head'], 'همیشه' ), 'legacy: parent percentage has the highest priority (no "always")' );
t_check( false !== strpos( $legacy['order'], 'سود اختصاصی درصدی محصول/والد ← سود اختصاصی واریانت ←' ), 'legacy order: parent percentage, then variation add-on' );
t_check( false !== strpos( $legacy['guide_variation'], 'نادیده گرفته می‌شود' ) && false !== strpos( $legacy['guide_product'], 'حتی واریانتی' ), 'legacy guide says the variation add-on is ignored under a parent percentage' );
$all = implode( ' ', array_merge( $new, $legacy ) );
t_check( false === strpos( $all, 'mobo_additional_price' ), 'no raw meta key in the texts' );
t_check( false !== strpos( $admin, "\$legacy_precedence = class_exists( 'Mobo_Core_Pricing_Legacy_Semantics' ) && Mobo_Core_Pricing_Legacy_Semantics::legacy_markup_precedence();\n\t\t\$precedence_texts  = self::pricing_precedence_texts( \$legacy_precedence );" ), 'pricing tab reads the same flag as the modal' );
t_check( false !== strpos( $admin, "<?php echo esc_html( \$precedence_texts['head'] ); ?>" ) && false !== strpos( $admin, "<?php echo esc_html( \$precedence_texts['order'] ); ?>" ) && false !== strpos( $admin, "'text' => \$precedence_texts['guide_variation']" ), 'head, order note and guide use the texts' );
t_check( false === strpos( $admin, 'همیشه بالاترین اولویت را دارد.</p>' ), 'hard-coded "always highest" head removed' );

echo "\n[9] currency-change notice\n";
$irt_irr = $G::evaluate_change( 'IRT', 'IRR', null, 1000 );
$irr_irt = $G::evaluate_change( 'IRR', 'IRT', null, 1000 );
$bad     = $G::evaluate_change( 'IRT', 'USD', null, 1000 );
t_check( empty( $bad['supported'] ), 'IRT -> USD is unsupported' );
$m_ok  = $G::message_fa( $irt_irr );
$m_bad = $G::message_fa( $bad );
t_check( false !== strpos( $m_ok, '«همگام‌سازی منبع ← قیمت‌گذاری»' ) && false !== strpos( $m_ok, '«اعمال قیمت روی همه کاندیداها از ابتدا»' ) && false !== strpos( $m_ok, '«اعمال قیمت جدید روی محصولات موجود»' ), 'supported: real menu path, section and button label' );
t_check( false !== strpos( $m_ok, '«بروزرسانی قیمت از منبع»' ) && false !== strpos( $m_ok, '«اعمال قیمت تخفیف منبع»' ) && false !== strpos( $m_ok, '«همگام‌سازی منبع ← تنظیمات محصول»' ), 'supported: mentions the price-update switches with their real labels' );
t_check( false === strpos( $m_ok . $m_bad, 'تنظیمات MoboCore' ), 'old menu path gone' );
t_check( false !== strpos( $m_bad, 'به «تومان» برگردانید' ) && false === strpos( $m_bad, 'اعمال قیمت روی همه کاندیداها' ) && false === strpos( $m_bad, 'همین حالا از' ), 'unsupported: tells the owner to switch the currency back, not to run Reprice' );
t_check( false === strpos( $m_ok . $m_bad, 'fail-closed' ), 'no internal jargon' );
t_check( false !== strpos( $G::headline_fa( $irt_irr ), '۱۰ برابر ارزان‌تر' ) && false !== strpos( $G::headline_fa( $irr_irt ), '۱۰ برابر گران‌تر' ), 'headline matches the x10 / x0.1 case' );
t_check( false !== strpos( $G::headline_fa( $bad ), 'برگردانید' ) && false === strpos( $G::headline_fa( $bad ), 'قیمت‌ها اشتباه‌اند' ), 'headline for an unsupported pair asks to revert' );
$guard_src = (string) file_get_contents( $t_inc . 'class-mobo-core-store-currency-guard.php' );
t_check( false !== strpos( $guard_src, 'esc_html( self::headline_fa( $event ) )' ) && false !== strpos( $guard_src, "admin.php?page=wc-settings&tab=general" ), 'notice uses the case headline and links WooCommerce settings when unsupported' );
t_check( false !== strpos( $admin, "add_menu_page(\n\t\t\t'همگام‌سازی منبع'," ) && false !== strpos( $admin, "'pricing'     => 'قیمت‌گذاری'," ) && false !== strpos( $admin, "'product'     => 'تنظیمات محصول'," ), 'menu «همگام‌سازی منبع» and tabs «قیمت‌گذاری» / «تنظیمات محصول» are real' );
t_check( false !== strpos( $admin, "'بروزرسانی قیمت از منبع', 'global_product_auto_price'" ) && false !== strpos( $admin, "'اعمال قیمت تخفیف منبع', 'global_product_auto_compare_price'" ) && false !== strpos( $admin, '>اعمال قیمت روی همه کاندیداها از ابتدا</button>' ), 'quoted switch and button labels are the real ones' );

echo "\n[10] image-refresh scan state store\n";
$Q = 'Mobo_Core_Image_Refresh_Queue';
t_reset();
$scan = array( 'checkedAt' => 1700000000, 'cycleComplete' => true, 'cycleId' => 'c-1' );
Mobo_Core_Settings::update( 'mobo_core_image_refresh_last_scan', $scan, false );
t_same( $scan, $Q::read_service_state( 'mobo_core_image_refresh_last_scan', array() ), 'reads the scan where the service writes it (Mobo_Core_Settings)' );
Mobo_Core_State_Store::set( 'mobo_core_image_refresh_last_scan', array( 'checkedAt' => 1, 'cycleComplete' => false ) );
t_same( $scan, $Q::read_service_state( 'mobo_core_image_refresh_last_scan', array() ), 'Settings wins over a State Store value' );
$enq = array( 'checkedAt' => 1700000100, 'cycleComplete' => true, 'sourceScanCycleId' => 'c-1' );
Mobo_Core_State_Store::set( 'mobo_core_image_refresh_last_enqueue', $enq );
t_same( $enq, $Q::read_service_state( 'mobo_core_image_refresh_last_enqueue', array() ), 'falls back to the State Store when Settings has nothing' );
t_same( array(), $Q::read_service_state( 'mobo_core_image_refresh_last_result', array() ), 'nothing anywhere: default' );
Mobo_Core_Settings::update( 'mobo_core_image_refresh_scan_cursor', 345, false );
t_same( 345, absint( $Q::read_service_state( 'mobo_core_image_refresh_scan_cursor', 0 ) ), 'cursor read from Settings' );
$status = ( new Mobo_Core_Image_Refresh_Queue() )->get_status();
t_check( ! empty( $status['lastScan']['cycleComplete'] ) && 'c-1' === $status['lastEnqueue']['sourceScanCycleId'] && 345 === $status['scanCursor'], 'get_status() exposes the finished scan (automation read_state() can leave step 1)' );
$q_src = (string) file_get_contents( $t_inc . 'class-mobo-core-image-refresh-queue.php' );
t_check( false === strpos( $q_src, "Mobo_Core_State_Store::get( 'mobo_core_image_refresh_last_scan'" ), 'no direct State Store read of last_scan left' );
$auto_src = (string) file_get_contents( $t_inc . 'class-mobo-core-image-refresh-automation.php' );
t_check( false !== strpos( $auto_src, "\$limit     = Mobo_Core_Settings::get_int( 'mobo_core_image_refresh_per_run', 2, 1, 20 );" ) && false !== strpos( $auto_src, "\$operation = \$service->enqueue_legacy_images( \$scan_limit );" ), 'automation keeps its throttles: enqueue per scan_limit, downloads per per_run (<= 20)' );

echo "\n[M4] one-time image-refresh pause on 10.34.85\n";
$IA = 'Mobo_Core_Image_Refresh_Automation';
t_reset();
Mobo_Core_Connection_Repository::$rows[2] = t_connection_row( 2, 'IRT' );
t_setting( $IA::OPTION_ENABLED, '1', 2 ); // Connection 2 left the workflow on; Connection 1 never enabled it.
$tick = Mobo_Core_Connection_Context::run( 2, function () { return ( new Mobo_Core_Image_Refresh_Automation() )->run_tick( 'test' ); } );
$c2 = function ( $key, $fallback = '' ) { return Mobo_Core_Connection_Context::run( 2, function () use ( $key, $fallback ) { return Mobo_Core_Settings::get( $key, $fallback ); } ); };
t_check( 'paused' === $tick['status'] && empty( $tick['progressed'] ), 'first tick on 10.34.85 pauses before doing any work' );
t_check( '0' === (string) $c2( $IA::OPTION_ENABLED, '' ) && '1' === (string) $c2( $IA::OPTION_PAUSED, '' ), 'uses the normal Stop switch (enabled off, paused on)' );
t_check( absint( $c2( $IA::OPTION_103485_PAUSED_AT, 0 ) ) > 0 && '' !== (string) $c2( $IA::OPTION_103485_PAUSE_DONE, '' ), 'pause recorded once, notice flag set' );
$names = $IA::connections_paused_by_103485();
t_same( array( 2 => 'اتصال #2' ), $names, 'notice lists only the Connection that was paused' );
t_check( '' !== (string) Mobo_Core_Connection_Context::run( 1, function () { return Mobo_Core_Settings::get( 'mobo_core_image_refresh_103485_pause_done', '' ); } ) && '1' !== (string) Mobo_Core_Connection_Context::run( 1, function () { return Mobo_Core_Settings::get( 'mobo_core_image_refresh_automation_paused', '' ); } ), 'a Connection that never enabled it is only marked, not paused' );
$text = $IA::notice_103485_text( $names );
t_check( false !== strpos( $text, 'نوسازی خودکار تصاویر متوقف شد' ) && false !== strpos( $text, 'از ابتدا دوباره از منبع دانلود و به WebP تبدیل می‌شوند' ) && false !== strpos( $text, 'فضای دیسک' ) && false !== strpos( $text, '«ادامه نوسازی تصاویر»' ), 'notice explains the re-download, disk use and the real resume button' );
t_check( false !== strpos( $admin, "( \$automation_paused ? 'ادامه نوسازی تصاویر' :" ) && false !== strpos( $admin, "'image-refresh' => 'نوسازی تصاویر'," ), 'quoted button and tab labels are real' );
/* Owner resumes: start() marks the decision before anything else. */
Mobo_Core_Connection_Context::run( 2, function () { return ( new Mobo_Core_Image_Refresh_Automation() )->start(); } );
t_same( 0, absint( $c2( $IA::OPTION_103485_PAUSED_AT, 0 ) ), 'Start/Resume hides the notice' );
t_setting( $IA::OPTION_ENABLED, '1', 2 );
t_setting( $IA::OPTION_PAUSED, '0', 2 );
t_same( false, Mobo_Core_Connection_Context::run( 2, function () { return Mobo_Core_Image_Refresh_Automation::maybe_apply_103485_pause(); } ), 'after the owner re-enabled it, it is never paused again' );
t_check( '1' === (string) $c2( $IA::OPTION_ENABLED, '' ) && '0' === (string) $c2( $IA::OPTION_PAUSED, '' ), '... and stays enabled' );
t_same( array(), $IA::connections_paused_by_103485(), 'no notice afterwards' );
/* Fresh 10.34.85 site: the owner starts it before any tick; the first tick must not pause it. */
t_reset();
Mobo_Core_Connection_Context::run( 1, function () { return ( new Mobo_Core_Image_Refresh_Automation() )->start(); } );
t_setting( $IA::OPTION_ENABLED, '1', 1 );
t_same( false, $IA::maybe_apply_103485_pause(), 'a workflow started on 10.34.85 is not paused by the upgrade step' );
$ia_src = (string) file_get_contents( $t_inc . 'class-mobo-core-image-refresh-automation.php' );
t_check( false !== strpos( $ia_src, "/* 10.34.85: before any work, the one-time pause of a workflow left on. */\n\t\tself::maybe_apply_103485_pause();" ) && false !== strpos( $admin, 'Mobo_Core_Image_Refresh_Automation::register_hooks();' ), 'pause runs at the top of run_tick(); notice hooks registered' );

echo "\n[11] Reprice: skipped without new price\n";
$R = 'Mobo_Core_Reprice_Queue';
$st = array( 'status' => 'running' );
$R::note_skipped_without_price( $st, 11 );
$R::note_skipped_without_price( $st, 11 );
for ( $i = 20; $i < 35; $i++ ) { $R::note_skipped_without_price( $st, $i ); }
t_same( 17, $st['skippedNoPrice'], 'every skip is counted' );
t_same( $R::SKIPPED_IDS_LIMIT, count( $st['skippedNoPriceIds'] ), 'only a few IDs are kept' );
t_same( 11, $st['skippedNoPriceIds'][0], 'IDs are unique and in order' );
t_same( 'اعمال مجدد سیاست قیمت‌گذاری کامل شد.', $R::done_message( array() ), 'no skips: plain "complete" message' );
t_check( false !== strpos( $R::done_message( $st ), '17 محصول بدون اعمال قیمت جدید رد شد' ), 'skips: final message says how many were skipped' );
$r_src = (string) file_get_contents( $t_inc . 'class-mobo-core-reprice-queue.php' );
t_same( 3, substr_count( $r_src, 'self::note_skipped_without_price( $state, ' ), 'busy skip, exhausted retries and skip_item_in_state (watchdog + admin skip) record the product' );
t_check( false !== strpos( $r_src, "'skippedNoPrice'    => \$skipped_no_price," ) && false !== strpos( $r_src, "'completedWithSkips' => \$completed_with_skips," ), 'status exposes the count and the completed-with-skips flag' );
t_check( false !== strpos( $admin, "sprintf( 'محصولات ردشده بدون اعمال قیمت: %d', \$skipped_no_price )" ), 'card shows «محصولات ردشده بدون اعمال قیمت: N»' );
t_check( false !== strpos( $admin, 'Mobo_Core_Reprice_Queue::COMPLETED_WITH_SKIPS_LABEL' ) && false !== strpos( $admin, "\$this->reprice_status_label( \$state, \$skipped_no_price )" ) && false !== strpos( $admin, "isset( \$status['skippedNoPrice'] ) ? absint( \$status['skippedNoPrice'] ) : 0 );" ), 'status label (page and AJAX) says completed with skipped products' );
t_check( false === strpos( $admin, 'لزوماً خطای حل‌نشده نیست' ), 'misleading failed-count note replaced' );
t_check( false === strpos( $admin, '$.isArray(' ) && false !== strpos( $admin, 'Array.isArray(status.skippedNoPriceIds)' ), 'L4: polling uses Array.isArray (jQuery 4 has no $.isArray)' );

echo "\n[L8] currency event stays open while a Reprice skipped products\n";
t_reset();
$GLOBALS['t_currency'] = 'IRR';
update_option( $G::OPTION_EVENT, $G::evaluate_change( 'IRT', 'IRR', null, 1000 ) );
$G::note_reprice_completed( 1, 2000, 3 );
$ev = $G::current_event();
t_check( is_array( $ev ) && 3 === $ev['repriceSkipped']['1'] && empty( $ev['repricedConnections']['1'] ), 'a run that skipped 3 products keeps the event open' );
t_check( false !== strpos( $G::skipped_note_fa( $ev ), '3 محصول بدون اعمال قیمت جدید رد شد' ), 'notice names the skipped count' );
t_check( $G::implicit_follow_store_allowed(), 'open event keeps pricing following the store currency (nothing blocked)' );
$G::note_reprice_completed( 1, 2500, 0 );
t_same( null, $G::current_event(), 'a later clean run closes it' );
t_check( false !== strpos( $r_src, "absint( isset( \$state['skippedNoPrice'] ) ? \$state['skippedNoPrice'] : 0 )" ), 'Reprice passes its skipped count to the guard' );
t_check( false !== strpos( $guard_src = (string) file_get_contents( $t_inc . 'class-mobo-core-store-currency-guard.php' ), '$skipped_note = self::skipped_note_fa( $event );' ), 'notice renders the follow-up line' );

echo "\n[27] storage-migration notice\n";
$B = 'Mobo_Core_Storage_Backfill';
t_same( 'انتقال به ذخیره‌سازی جدید انجام نشد', $B::reason_fa( 'mirror_failed' ), 'mirror_failed in Persian' );
t_check( $fa( $B::reason_fa( 'repository_write_failed' ) ) && $fa( $B::reason_fa( 'some_unknown_code' ) ), 'known and unknown codes get Persian text' );
t_same( 'گوشی – مدل A', $B::object_title( 501, 'guid-x' ), 'product title, tags stripped and entities decoded' );
t_same( 'guid-x', $B::object_title( 999, 'guid-x' ), 'no title: supplier identifier' );
$b_src = (string) file_get_contents( $t_inc . 'class-mobo-core-storage-backfill.php' );
t_check( false !== strpos( $b_src, 'self::object_html( $blocked )' ) && false !== strpos( $b_src, 'self::object_html( $entry )' ) && false !== strpos( $b_src, "get_edit_post_link( \$edit_id, 'raw' )" ), 'notice links the product title to its edit screen' );
t_check( false !== strpos( $b_src, '<small style="color:#646970">' ) && false === strpos( $b_src, "منتقل نمی‌شود (علت: %s). فروشگاه، سفارش‌ها" ), 'raw code only in a muted spot' );

echo "\n[28] money-mode notice\n";
$L = 'Mobo_Core_Money_Legacy_Mode';
t_same( 'تومان', $L::unit_label( 'IRT' ), 'IRT -> تومان' );
t_same( 'ریال', $L::unit_label( 'irr' ), 'IRR -> ریال' );
$l_src = (string) file_get_contents( $t_inc . 'class-mobo-core-money-legacy-mode.php' );
preg_match( "/legacyPassthrough'\\] \\) \\) \\{(.*?)continue;/s", $l_src, $pt );
$pt = isset( $pt[1] ) ? $pt[1] : '';
t_check( '' !== $pt && false !== strpos( $pt, "'type' => 'info'" ), 'M5: passthrough notice is neutral info again' );
t_check( false !== strpos( $pt, 'پنل %4$s' ) && false !== strpos( $pt, 'پشتیبانی پلاگین' ) && false !== strpos( $pt, 'self::unit_label(' ), 'M5: compare with the Mobo panel, contact support if unsure, Persian unit names' );
t_check( false === strpos( $pt, 'تبدیل ارز' ) && false === strpos( $pt, 'اشتباه' ) && ! method_exists( $L, 'expected_price_hint' ), 'M5: does not tell the owner to enable conversion or call prices wrong' );

echo "\n[29] product-pricing messages in Persian\n";
$m = $A::pricing_policy_message_fa( 'Pricing override request could not be persisted durably.' );
t_check( $fa( $m['text'] ) && false === strpos( $m['text'], 'persisted' ) && 'Pricing override request could not be persisted durably.' === $m['technical'], 'known modal error -> Persian, English kept as technical' );
$m = $A::pricing_policy_message_fa( 'Product pricing override metadata is malformed. Pending product pricing request is malformed.' );
t_check( $fa( $m['text'] ) && 0 === preg_match( '/[A-Za-z]{4,}/', $m['text'] ), 'joined badge errors are fully translated' );
$m = $A::pricing_policy_message_fa( 'Some new internal error.' );
t_check( $fa( $m['text'] ) && 'Some new internal error.' === $m['technical'], 'unknown English -> generic Persian + technical' );
$m = $A::pricing_policy_message_fa( 'اعمال سود اختصاصی پس از 3 تلاش متوقف شد.' );
t_check( 'اعمال سود اختصاصی پس از 3 تلاش متوقف شد.' === $m['text'] && '' === $m['technical'], 'Persian stays as is' );
$m = $A::pricing_policy_message_fa( 'Stored Mobo source price is invalid for object 99: Source price missing.' );
t_check( false !== strpos( $m['text'], 'قیمت منبع ذخیره‌شده برای مورد 99' ) && 0 === preg_match( '/[A-Za-z]{4,}/', $m['text'] ) && '' !== $m['technical'], 'reprice "source price is invalid" -> Persian, details as technical' );
$pol_src = (string) file_get_contents( $t_inc . 'class-mobo-core-product-pricing-policy.php' );
preg_match_all( "/new WP_Error\\( '[a-z_]+', '([^']+)' \\)/", $pol_src, $mm );
$untranslated = array();
foreach ( $mm[1] as $msg ) { $r = $A::pricing_policy_message_fa( $msg ); if ( '' === $r['technical'] || false !== strpos( $r['text'], 'خطای داخلی' ) ) { $untranslated[] = $msg; } }
t_check( count( $mm[1] ) >= 15 && empty( $untranslated ), 'every WP_Error message of the policy has a Persian text' . ( empty( $untranslated ) ? '' : ' (missing: ' . implode( ' | ', $untranslated ) . ')' ) );
t_check( false !== strpos( $admin, "\$error_fa    = self::pricing_policy_message_fa( (string) \$pricing['error'] );" ) && false !== strpos( $admin, "\$fa = self::pricing_policy_message_fa( \$result->get_error_message() );" ), 'badge title and modal AJAX use the Persian mapping' );
t_check( false !== strpos( $admin, "fc.textContent='کد پشتیبانی: '+err.code;" ), 'modal shows the code muted' );

echo "\n[30] fixed-profit summary unit\n";
t_check( false !== strpos( $admin, "'سیاست عمومی این اتصال: سود مبلغ ثابت +' . (string) Mobo_Core_Settings::get( 'global_additional_price', '0' ) . ' ' . \$unit_label;" ) && false !== strpos( $admin, "\$unit_label = \$this->store_currency_label();" ), 'summary appends the same store-currency label as the settings field' );
t_check( false !== strpos( $admin, 'مبلغ سود ثابت (<?php echo esc_html( $currency_label ); ?>)' ) && false !== strpos( $admin, "\$currency_label = \$this->store_currency_label();" ), 'settings field uses store_currency_label()' );

echo "\n[31] Reprice / Recategorize texts and counts\n";
t_check( false === strpos( $r_src, 'The Reprice policy changed during this batch' ) && false === strpos( $r_src, "'Reprice item '" ) && false === strpos( $r_src, "'Parent ' . \$parent_id" ) && false === strpos( $r_src, "\$state['lastError'] = 'Queue checkpoint" ), 'Reprice state messages are Persian' );
preg_match_all( "/\\\$state\\['last(?:Error|Message)'\\]\\s*=\\s*'([^']*)'/", $r_src, $rm );
$english = array_filter( $rm[1], function ( $s ) use ( $fa ) { return '' !== $s && ! $fa( $s ); } );
t_check( empty( $english ), 'no English literal lastError/lastMessage left in Reprice' . ( empty( $english ) ? '' : ': ' . implode( ' | ', $english ) ) );
$C = 'Mobo_Core_Recategorize_Queue';
t_same( 'اعمال مجدد دسته‌بندی‌ها کامل شد.', $C::done_message( array( 'failedProducts' => 0 ) ), 'Recategorize clean run message' );
t_check( false !== strpos( $C::done_message( array( 'failedProducts' => 2 ) ), '2 محصول' ), 'Recategorize run with failed products says so' );
$c_src = (string) file_get_contents( $t_inc . 'class-mobo-core-recategorize-queue.php' );
t_check( false !== strpos( $c_src, "\$state['failedProducts'] = absint( \$state['failedProducts'] ) + 1;" ) && false !== strpos( $c_src, "'failed'         => absint( \$state['failedProducts'] )," ) && false !== strpos( $c_src, "'failedAttempts' => absint( \$state['failed'] )," ), '«ناموفق» counts products; attempts stay as failedAttempts' );
t_same( 2, substr_count( $c_src, "\$state['lastError'] = ''; // A clean run must not keep showing an old error." ) + substr_count( $c_src, "if ( absint( \$state['failedProducts'] ) <= 0 ) {\n\t\t\t\t\$state['lastError'] = '';\n\t\t\t}" ), 'lastError cleared on both successful-completion paths' );
t_check( false !== strpos( $c_src, '%d محصول بدون تغییر ماند.' ) && false === strpos( $c_src, '%d محصول رد شد.' ), '"skipped" relabelled as unchanged' );
t_check( false === strpos( $c_src, "'Recategorize internal exception (" ) && false === strpos( $c_src, "\$state['lastError'] = 'Queue checkpoint" ), 'Recategorize lastError messages are Persian' );

t_done();
