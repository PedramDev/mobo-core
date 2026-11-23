<?php
/**
 * Audit-2 round 3 (fix-audit2-boot-1122): #82, #92, #97, #77, #85, H4, M7, M4, L1, L2.
 * Pure decisions are executed; call-site wiring is checked against the sources.
 * Run: php tests-dev/audit2-round3-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0;
function ok( $c, $l ) { if ( $c ) { $GLOBALS['t_pass']++; echo "  ok   - $l\n"; } else { $GLOBALS['t_fail']++; echo "  FAIL - $l\n"; } }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function sanitize_key( $v ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $v ) ); }
$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
$src = function ( $f ) use ( $inc ) { return (string) file_get_contents( $inc . $f ); };

require $inc . 'class-mobo-core-remote-updater.php';
require $inc . 'class-mobo-core-problem-wiring.php';
require $inc . 'class-mobo-core-problem-report.php';
require $inc . 'class-mobo-core-post-upgrade-catchup.php';
require $inc . 'class-mobo-core-request-deadline.php';
require $inc . 'class-mobo-core-revision-recovery.php';
$U = 'Mobo_Core_Remote_Updater';

echo "[#82] upgradeAllowed in the health migration section\n";
ok( array( 'upgradeAllowed' => true, 'reason' => '' ) === $U::readiness_decision( true, true, false, false ), 'migration done + verified build -> allowed' );
ok( 'migration_in_progress' === $U::readiness_decision( false, true, true, false )['reason'], 'migration running -> blocked: migration_in_progress' );
ok( 'integrity_unverified' === $U::readiness_decision( true, false, false, false )['reason'], 'no verified build and no verified rollback -> blocked: integrity_unverified' );
ok( true === $U::readiness_decision( true, false, true, false )['upgradeAllowed'], 'verified rollback snapshot is enough (fix-forward)' );
ok( 'manual_recovery_hold' === $U::readiness_decision( true, true, true, true )['reason'], 'recovery hold wins' );
$q = $src( 'class-mobo-core-migration-quarantine.php' );
ok( false !== strpos( $q, ") + ( is_array( \$readiness ) ? \$readiness : self::upgrade_gate_fields() );" ) && false !== strpos( $q, 'Mobo_Core_Remote_Updater::upgrade_readiness()' ), 'health databaseMigration (Quarantine::health_payload) carries upgradeAllowed + upgradeBlockReason' );
$hr = $src( 'class-mobo-core-health-reporter.php' );
ok( false !== strpos( $hr, "'databaseMigration'     => class_exists( 'Mobo_Core_Migration_Quarantine' ) ? Mobo_Core_Migration_Quarantine::health_payload()" ), '  ... which is the Health databaseMigration section' );

echo "\n[#92] stuck variable products\n";
$m = $src( 'class-mobo-core-migration.php' );
ok( false !== strpos( $m, "self::apply_103357_failed_variant_checkpoint_recovery( '' );" ), 'ungated 10.34 run of the failed-variant checkpoint recovery' );
ok( false !== strpos( $m, 'Mobo_Core_Stuck_Variable_Detector::auto_requeue_once();' ) && false !== strpos( $m, "&& Mobo_Core_Stuck_Variable_Detector::auto_requeue_due() )\n\t\t\t|| ( class_exists( 'Mobo_Core_Revision_Intake' )" ), 'one automatic re-queue in the deferred (post-stamp) runner step' );
$sv = $src( 'class-mobo-core-stuck-variable-detector.php' );
ok( false !== strpos( $sv, "Mobo_Core_Revision_Recovery::request_full_snapshot( sanitize_text_field( \$guid ), \$id, 'stuck_variable_simple' )" ) && false !== strpos( $sv, 'self::report( $ids, null, array(), $repairs_pending );' ), 're-queue = Revision Recovery full snapshot (non-destructive) + problem report' );
ok( false !== strpos( $sv, "MOBO_CORE_VERSION === trim( (string) get_option( 'mobo_core_db_version', '' ) )" ) && false !== strpos( $sv, 'MOBO_CORE_VERSION !== (string) get_option( self::AUTO_REQUEUE_OPTION' ), '  after the stamp, once per build' );

echo "\n[#97] give-up points reported\n";
$rr = $src( 'class-mobo-core-revision-recovery.php' );
ok( false !== strpos( $rr, 'Mobo_Core_Problem_Wiring::event_failed( (string) $row[\'event_type\']' ), '(a) terminal failure of other event types -> webhook_event_failed' );
$wq = $src( 'class-mobo-core-webhook-queue.php' );
ok( false !== strpos( $wq, 'Mobo_Core_Problem_Wiring::payload_undecodable( $event_id' ), '(b) undecodable payload -> webhook_payload_undecodable' );
$se = $src( 'class-mobo-core-sync-event-store.php' );
ok( false !== strpos( $se, 'Mobo_Core_Problem_Wiring::equal_version_conflict( $product_guid' ), '(c) equal-version conflict -> webhook_equal_version_conflict' );
ok( false !== strpos( $wq, "Mobo_Core_Problem_Wiring::file_event_expired( (string) ( \$item['event'] ?? '' )" ), '(d) file-fallback expiry -> recovery + webhook_file_expired' );
$R = 'Mobo_Core_Revision_Recovery';
ok( 'g-1' === $R::payload_product_guid( array( 'event' => 'ProductUpdated', 'data' => array( 'data' => array( array( 'productId' => 'g-1' ) ) ) ) ), '  product GUID from a ProductUpdated page' );
ok( 'g-2' === $R::payload_product_guid( array( 'event' => 'UpdateVariant', 'data' => array( 'productId' => 'g-2' ) ) ), '  ... from an UpdateVariant page' );
ok( '' === $R::payload_product_guid( array( 'event' => 'CategoryUpdated', 'data' => array() ) ) && '' === $R::payload_product_guid( 'x' ), '  ... unknown -> ""' );
$W = 'Mobo_Core_Problem_Wiring';
ok( 6 === $W::stuck_hours( true, 6 * 3600, 0, 0 ) && 0 === $W::stuck_hours( true, 5 * 3600, 0, 0 ), 'migration_blocked: unstamped and no progress >= 6 h' );
ok( 24 === $W::stuck_hours( false, 0, 1000, 1000 + 24 * 3600 ) && 0 === $W::stuck_hours( false, 0, 1000, 1000 + 23 * 3600 ) && 0 === $W::stuck_hours( false, 0, 0, 99999 ), '  post-stamp retirement/repairs unfinished >= 24 h' );

echo "\n[#77] stale updater siblings\n";
$now = 1800000000;
ok( true === $U::is_stale_sibling( '.mobo-core-previous-20261120101010-0a1b2c3d', $now - 2 * 86400, $now ), '.mobo-core-previous-* older than a day -> removed' );
ok( false === $U::is_stale_sibling( '.mobo-core-previous-20261120101010-0a1b2c3d', $now - 3600, $now ), '  younger than a day -> kept (a swap may be running)' );
ok( false === $U::is_stale_sibling( 'mobo-core', $now - 9 * 86400, $now ) && false === $U::is_stale_sibling( 'mobo-core.broken-20261120', $now - 9 * 86400, $now ) && false === $U::is_stale_sibling( '.mobo-core-previous-x', $now - 9 * 86400, $now ), '  never the live dir, a manual broken copy or an unknown name' );
$ru = $src( 'class-mobo-core-remote-updater.php' );
ok( false !== strpos( $ru, 'if ( empty( $integrity[\'ready\'] ) ) {' ) && false !== strpos( $ru, 'if ( $path === $live ||' ), '  only on a stamped boot with a manifest-verified live tree; live dir skipped' );
ok( false !== strpos( $src( 'class-mobo-core-problem-wiring.php' ), "'sweep_updater_siblings' ) as \$step )" ), '  runs from the periodic (health) sweep, not only while repairs are pending' );
$rb = (string) file_get_contents( 'C:/MOBO-WORK/reports/RUNBOOK-INCIDENTS-FA.md' );
ok( false !== strpos( $rb, '۳-ب. updater جدید' ) && false !== strpos( $rb, '.mobo-core-previous-' ), 'RUNBOOK §3 documents restoring .mobo-core-previous-*' );

echo "\n[#85] re-proof by modified time, operational mismatch skip\n";
foreach ( array( 'identity', 'operational' ) as $w ) {
	$s = $src( 'class-mobo-core-storage-' . $w . '-meta-retirement.php' );
	ok( false !== strpos( $s, 'reprobe_modified_since_proof( $mod_state )' ) && strpos( $s, 'reprobe_modified_since_proof( $mod_state )' ) < strpos( $s, '$final_proof = self::advance_exact_proof( self::load_state() );' ), $w . ': modified objects re-checked before the final proof and the fence' );
	ok( false !== strpos( $s, "post_modified_gmt > %s OR ( post_modified_gmt = %s AND ID > %d )" ) && false !== strpos( $s, "proofStartedAt" ), '  ' . $w . ': (modified, ID) cursor from the proof start' );
}
$op = $src( 'class-mobo-core-storage-operational-meta-retirement.php' );
ok( false !== strpos( $op, '$skip=self::cleanup_mismatched_posts($rows);if(null===$skip){return false;}' ) && false !== strpos( $op, "'cleanup_operational_mismatch'" ), 'operational cleanup keeps (and marks) objects whose Custom row does not match' );
/* Same lesson as the 8082 identity incident (a1e3ba7): cleanup deletes legacy rows in
 * meta_id batches, so a later batch sees this object's other rows already gone. */
require $inc . 'class-mobo-core-storage-operational-meta-retirement.php';
$O = 'Mobo_Core_Storage_Operational_Meta_Retirement';
$custom_p = array( 'product_guid' => 'g', 'product_seen_revision' => 7, 'product_seen_revision_present' => 1, 'product_applied_revision' => 7, 'product_applied_revision_present' => 1, 'variant_seen_revision' => 0, 'variant_seen_revision_present' => 0, 'variant_applied_revision' => 0, 'variant_applied_revision_present' => 0, 'product_source_hash' => 'h1', 'product_source_hash_present' => 1, 'sync_incomplete_meta' => 0, 'sync_incomplete_meta_present' => 1 );
$partial  = array( 'product_guid' => 'g', 'product_seen_revision' => 0, 'product_seen_revision_present' => false, 'product_applied_revision' => 7, 'product_applied_revision_present' => true, 'product_source_hash' => '', 'product_source_hash_present' => false, 'sync_incomplete_meta' => 0, 'sync_incomplete_meta_present' => false );
ok( false === $O::snapshot_conflicts_custom( $partial, $custom_p, 'product' ), 'operational cleanup: rows already deleted by earlier batches are NOT a conflict (no mass quarantine)' );
ok( true === $O::snapshot_conflicts_custom( array_merge( $partial, array( 'product_applied_revision' => 6 ) ), $custom_p, 'product' ), '  a present legacy value that differs from Custom IS a conflict' );
ok( true === $O::snapshot_conflicts_custom( $partial, null, 'product' ), '  no Custom row IS a conflict' );
ok( true === $O::snapshot_conflicts_custom( array_merge( $partial, array( 'variant_seen_revision' => 3, 'variant_seen_revision_present' => true ) ), $custom_p, 'product' ), '  legacy present but absent in Custom IS a conflict (would be lost)' );
ok( true === $O::snapshot_conflicts_custom( array_merge( $partial, array( 'product_guid' => 'other' ) ), $custom_p, 'product' ), '  different product GUID IS a conflict' );
ok( false !== strpos( $op, "\$match = self::operational_object_matches( \$post_id, 'cleanup' );" ) && false !== strpos( $op, 'if ( ! Mobo_Core_Storage_Bridge::mirror_product_legacy_state( $guid, $post_id, $incomplete ) ) { return false; }' ), '  cleanup uses the tolerant mode; the pre-fence re-scan mirrors before it marks' );
$id = $src( 'class-mobo-core-storage-identity-meta-retirement.php' );
ok( false !== strpos( $id, 'Mobo_Core_Product_Identity_Policy::is_mobo_object_id( $post_id ) ) { continue; }' ) && false !== strpos( $id, "foreign_exclusion_sql( 'ID' )" ), '  identity re-scan ignores store-owned and foreign-Connection objects' );

echo "\n[H4] catch-up limited to the gap\n";
$C = 'Mobo_Core_Post_Upgrade_Catchup';
$gap = $now - 7200;
ok( 'skip' === $C::classify( $now - 3600, $now, true, false, 0 ), 'no recorded gap -> nothing' );
ok( 'skip' === $C::classify( $gap - 3 * 3600, $now, true, false, $gap ), 'order from before the update (10.33.67/merchant) -> untouched, never auto-bought' );
ok( 'review' === $C::classify( $gap - 120, $now, true, false, $gap ), 'inside the margin before the gap -> review only, never auto-buy' );
ok( 'queue' === $C::classify( $gap + 60, $now, true, false, $gap ), 'placed in the gap, < 24 h -> queued' );
ok( 'skip' === $C::classify( $gap + 60, $now, true, true, $gap ), 'already decided by the validator (status / review / legacy hold) -> one decision per order' );
$cu = $src( 'class-mobo-core-post-upgrade-catchup.php' );
ok( false !== strpos( $cu, "Mobo_Core_Order_Submission_Policy::is_enabled_for_any_connection()" ) && false !== strpos( $cu, "'auto-order-off'" ), 'auto-order off -> whole catch-up skipped (no notes)' );
ok( false !== strpos( $cu, "'date_created' => '>' . ( \$now - self::REVIEW_WINDOW )," ) && false !== strpos( $cu, '$class = self::classify( self::order_age_reference( $order ), $now, self::order_has_mobo_items( $order ), $decided, $gap_started );' ), '  gap applied by classify() on the payment-time reference (money G1 age rule)' );
ok( false !== strpos( $cu, "'yes' === (string) \$order->get_meta( '_mobo_order_requires_review', true )" ), '  orders held/for review are never re-decided' );

echo "\n[M7] pre-stamp legacy owner\n";
$cv = $src( 'class-mobo-core-checkout-validator.php' );
preg_match( '/public static function pre_stamp_fallback_allowed\([^)]*\) \{\s*return ([^;]+);/', $cv, $mm );
ok( isset( $mm[1] ) && '$unstamped && $adoption && ! $excluded && $has_identity' === trim( $mm[1] ), 'fallback only when unstamped AND 10.33.x adoption AND not excluded AND identity still present' );
ok( false !== strpos( $cv, 'Mobo_Core_Connection_Repository::is_legacy_adoption_context()' ) && false !== strpos( $cv, 'Mobo_Core_Product_Exclusions::is_local_product_excluded( absint( $product_id ), false )' ), '  adoption window + local exclusions honoured' );
ok( false !== strpos( $cv, 'self::$pre_stamp_owner_cache[ $cache_key ]' ) && false !== strpos( $cv, 'self::$pre_stamp_table_facts' ), '  per-request cache (owner + table facts)' );

echo "\n[M4] problem registry DDL\n";
$P = 'Mobo_Core_Problem_Report';
ok( $P::code_object_index_bytes( 48, 100 ) <= 767, 'code_object index fits old InnoDB (767 B) and MyISAM (1000 B): ' . $P::code_object_index_bytes( 48, 100 ) . ' B' );
ok( $P::code_object_index_bytes( 64, 191 ) > 1000, '  (the old index was ' . $P::code_object_index_bytes( 64, 191 ) . ' B)' );
$pr = $src( 'class-mobo-core-problem-report.php' );
ok( false !== strpos( $pr, 'KEY code_object (code(48), connection_id, object_key(100))' ), '  prefix index in the DDL' );
ok( true === $P::create_retry_allowed( 0, $now ) && false === $P::create_retry_allowed( $now - 3600, $now ) && true === $P::create_retry_allowed( $now - 7 * 3600, $now ), 'failed CREATE retried only after 6 h (and once per request)' );

echo "\n[L1] foundation routes\n";
$D = 'Mobo_Core_Request_Deadline';
ok( true === $D::is_backend_foundation_route( '/wp-json/mobo-core/v1/health', '' ) && true === $D::is_backend_foundation_route( '/?rest_route=/mobo-core/v1/webhook', '/mobo-core/v1/webhook' ), 'plugin (Backend) routes build the foundation' );
ok( false === $D::is_backend_foundation_route( '/wp-json/wc/store/v1/checkout', '' ) && false === $D::is_backend_foundation_route( '/wp-json/wc/store/v1/cart/add-item', '' ) && false === $D::is_backend_foundation_route( '/wp-json/wp/v2/posts', '' ), '  shopper Store API / other REST do not' );
ok( true === $D::is_backend_foundation_route( '/wp-json/wc/store/v1/cart', '', true ), '  a request carrying X-SEC does' );
$main = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/mobo-core.php' );
ok( false !== strpos( $main, "\$mobo_admin_page = is_admin() && ! ( defined( 'DOING_AJAX' ) && DOING_AJAX );" ), '  admin-ajax (shopper AJAX) excluded; wp-admin pages kept' );

echo "\n[L2] canonicalize with deadline + cursor\n";
ok( false !== strpos( $id, "pm.meta_value>%s AND p.post_type='product'" ) && false !== strpos( $id, 'ORDER BY pm.meta_value ASC LIMIT %d' ) && false !== strpos( $id, 'self::CANONICAL_CURSOR_OPTION' ), 'GUID cursor, bounded page' );
ok( false !== strpos( $id, '( microtime( true ) - $started ) > self::CANONICAL_BUDGET' ) && false !== strpos( $id, "if ( empty( \$canon['complete'] ) ) {" ), '  wall-clock budget; canonicalized only after the last page' );

echo "\n" . $GLOBALS['t_pass'] . ' assertions passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
