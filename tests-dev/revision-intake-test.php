<?php
/**
 * Audit-3: desired revision at intake + convergence exclusions.
 * Run: php tests-dev/revision-intake-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
$GLOBALS['t_pass'] = 0; $GLOBALS['t_fail'] = 0;
function ok( $c, $l ) { if ( $c ) { $GLOBALS['t_pass']++; echo "  ok   - $l\n"; } else { $GLOBALS['t_fail']++; echo "  FAIL - $l\n"; } }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }

final class Mobo_Core_Storage_Schema { public static function is_ready() { return true; } }
final class Mobo_Core_Product_State_Repository { public static function table_name() { return 'wp_mobo_products'; } }
final class Mobo_Core_Variant_State_Repository { public static function table_name() { return 'wp_mobo_variants'; } }
final class Mobo_Core_Connection_Repository { public static function list_enabled() { return array( array( 'id' => 1 ) ); } }
final class Mobo_Core_Migration_Quarantine { public static function is_marked( $id ) { return 77 === (int) $id; } }
final class Mobo_Core_Revision_Recovery { public static function records() { return array( 'products' => array( 'g-term' => array( 'state' => 'failed' ), 'g-ok' => array( 'state' => 'recovered' ) ) ); } }
final class T_WPDB {
	public $last_error = ''; public $agg = array(); public $behind = array();
	public function prepare( $q, ...$a ) { return str_replace( '%d', (string) (int) $a[0], $q ); }
	public function get_row( $q, $o = null ) { foreach ( $this->agg as $t => $r ) { if ( false !== strpos( $q, "FROM {$t}" ) ) { return $r; } } return null; }
	public function get_results( $q, $o = null ) { foreach ( $this->behind as $t => $r ) { if ( false !== strpos( $q, "FROM {$t} " ) ) { return $r; } } return array(); }
}
$GLOBALS['wpdb'] = new T_WPDB();

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-ordering-policy.php';
require $inc . 'class-mobo-core-revision-intake.php';
require $inc . 'class-mobo-core-migration-kick.php';
$I = 'Mobo_Core_Revision_Intake';
$K = 'Mobo_Core_Migration_Kick';

echo "[intake targets]\n";
$pu = array( 'event' => 'ProductUpdated', 'sourceRevision' => 1005, 'data' => array( 'data' => array( array( 'productId' => 'g-1', 'title' => 'A' ), array( 'productId' => 'g-2' ), array( 'title' => 'no id' ) ) ) );
$t = $I::targets( $pu );
ok( 1005 === $t['revision'] && array( 'g-1', 'g-2' ) === array_keys( $t['targets'] ), 'ProductUpdated page -> every productId with the event revision (product sync rule)' );
$uv = array( 'event' => 'UpdateVariant', 'sourceRevision' => 1006, 'data' => array( 'productId' => 'g-1', 'data' => array( array( 'variantId' => 'v-1' ) ) ) );
$t = $I::targets( $uv );
ok( 1006 === $t['revision'] && array( 'g-1' ) === array_keys( $t['targets'] ), 'UpdateVariant -> its parent product (product desired covers variant revisions)' );
ok( array() === $I::targets( array( 'event' => 'CategoryUpdated', 'sourceRevision' => 5, 'data' => array() ) )['targets'], 'other events -> nothing' );
ok( array() === $I::targets( array( 'event' => 'ProductUpdated', 'data' => array( 'data' => array( array( 'productId' => 'g-1' ) ) ) ) )['targets'], 'no revision -> nothing (never a desired 0)' );
$many = array( 'event' => 'ProductUpdated', 'sourceRevision' => 9, 'data' => array( 'data' => array() ) );
for ( $i = 0; $i < 300; $i++ ) { $many['data']['data'][] = array( 'productId' => 'g-' . $i ); }
ok( 200 === count( $I::targets( $many )['targets'] ), 'bounded: at most 200 upserts per event' );

echo "\n[exclusions]\n";
$ctx = array( 'enabled' => array( 1 => true ), 'quarantined' => array( 'Mobo_Core_Migration_Quarantine', 'is_marked' ), 'terminal' => array( 'g-term' => true ), 'now' => 1800000000 );
$fresh = gmdate( 'Y-m-d H:i:s', 1800000000 - 3600 ); $old = gmdate( 'Y-m-d H:i:s', 1800000000 - 3 * 86400 );
ok( '' === $K::exclusion_reason( array( 'connection_id' => 1, 'product_guid' => 'g-1', 'woo_id' => 10, 'last_received_at' => $fresh ), $ctx ), 'accepted, not yet applied -> counts (converged false)' );
ok( 'connection_disabled' === $K::exclusion_reason( array( 'connection_id' => 2, 'product_guid' => 'g-1', 'woo_id' => 10 ), $ctx ), 'row of a disabled/removed Connection -> excluded' );
ok( 'quarantined' === $K::exclusion_reason( array( 'connection_id' => 1, 'product_guid' => 'g-1', 'woo_id' => 77 ), $ctx ), 'quarantined object -> excluded' );
ok( 'terminal_failure' === $K::exclusion_reason( array( 'connection_id' => 1, 'product_guid' => 'g-term', 'woo_id' => 10 ), $ctx ), 'terminally failed product (reported problem) -> excluded' );
ok( '' === $K::exclusion_reason( array( 'connection_id' => 1, 'product_guid' => 'g-new', 'woo_id' => 0, 'last_received_at' => $fresh ), $ctx ), 'new product accepted 1 h ago, not created yet -> counts' );
ok( 'not_created_24h' === $K::exclusion_reason( array( 'connection_id' => 1, 'product_guid' => 'g-new', 'woo_id' => 0, 'last_received_at' => $old ), $ctx ), '  never created after 24 h -> excluded' );

echo "\n[convergence]\n";
$GLOBALS['wpdb']->agg = array( 'wp_mobo_products' => array( 'behind' => 4, 'max_desired' => 1006, 'max_applied' => 1001 ), 'wp_mobo_variants' => array( 'behind' => 0, 'max_desired' => 1001, 'max_applied' => 1001 ) );
$GLOBALS['wpdb']->behind = array( 'wp_mobo_products' => array(
	array( 'connection_id' => 1, 'product_guid' => 'g-1', 'woo_id' => 10, 'last_received_at' => gmdate( 'Y-m-d H:i:s' ) ),
	array( 'connection_id' => 2, 'product_guid' => 'g-2', 'woo_id' => 11, 'last_received_at' => gmdate( 'Y-m-d H:i:s' ) ),
	array( 'connection_id' => 1, 'product_guid' => 'g-3', 'woo_id' => 77, 'last_received_at' => gmdate( 'Y-m-d H:i:s' ) ),
	array( 'connection_id' => 1, 'product_guid' => 'g-term', 'woo_id' => 12, 'last_received_at' => gmdate( 'Y-m-d H:i:s' ) ),
) );
$c = $K::revision_convergence();
ok( 1 === $c['behind'] && false === $c['converged'], 'one received-but-unapplied product keeps converged false' );
ok( 3 === $c['excludedCount'] && array( 'connection_disabled' => 1, 'quarantined' => 1, 'terminal_failure' => 1 ) == (array) $c['excludedReasons'] && '{}' === json_encode( (object) array() ), 'the other three are excluded and counted by reason' );
ok( 1001 === $c['maxAppliedRevision'] && 1006 === $c['maxDesiredRevision'], 'max applied / desired revisions reported' );
$GLOBALS['wpdb']->agg['wp_mobo_products']['behind'] = 3; array_shift( $GLOBALS['wpdb']->behind['wp_mobo_products'] );
$c = $K::revision_convergence();
ok( true === $c['converged'] && 0 === $c['behind'] && 3 === $c['excludedCount'], 'only excluded rows left -> converged (they are reported, not blocking)' );

echo "\n[wiring]\n";
$wq = (string) file_get_contents( $inc . 'class-mobo-core-webhook-queue.php' );
$p1 = strpos( $wq, '$event_id    = $event_store->enqueue( $payload, $connection_id );' ); $p2 = strpos( $wq, 'Mobo_Core_Revision_Intake::mark( $payload, $connection_id );', $p1 );
ok( false !== $p1 && false !== $p2 && $p2 - $p1 < 400, 'desired marked right after the durable queue insert succeeded' );
$hr = (string) file_get_contents( $inc . 'class-mobo-core-health-reporter.php' );
$lv = substr( $hr, strpos( $hr, 'public static function live_recovery_fields()' ), 1200 );
ok( false !== strpos( $lv, 'Mobo_Core_Migration_Kick::live_queue_counts()' ), 'health live overlay: fresh pendingWebhookJobs / failedWebhookJobs (+ revisionConvergence)' );
$kk = (string) file_get_contents( $inc . 'class-mobo-core-migration-kick.php' );
ok( false !== strpos( $kk, "\$state['pendingWebhookJobs'] = absint( \$state['pendingEvents'] ) + absint( \$state['pendingFiles'] );" ), 'kick queue block carries pendingWebhookJobs' );
$ri = (string) file_get_contents( $inc . 'class-mobo-core-revision-intake.php' );
ok( false !== strpos( $ri, 'catch ( Throwable $e )' ) && false !== strpos( $ri, 'runtime_foundation_ready()' ) && false !== strpos( $ri, 'is_product_guid_excluded( $guid )' ), 'intake marking never blocks, waits for the foundation, skips excluded products' );

echo "\n" . $GLOBALS['t_pass'] . ' assertions passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
