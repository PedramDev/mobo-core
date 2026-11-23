<?php
/**
 * Review (Backend, HIGH): the reported migration progressFingerprint hashed the
 * COMPACT worker snapshot, which drops every cursor and counter. Long
 * single-status phases (proof-running, physical-cleanup, reconciling,
 * normalizing, release repairs, seed) kept the fingerprint and progressAt frozen
 * for > 90 min while really progressing, so the Backend gate could fail the
 * site as migration_stalled and auto-stop the rollout.
 *
 *  [1] a long phase with an advancing cursor -> the fingerprint (and
 *      progressAt) changes on every step; no step -> no change;
 *  [2] every cursor and counter of the full progress fingerprint moves it;
 *  [3] the kick response carries backfill + progressFingerprint (compact_pass
 *      and state()).
 *
 * Run: php tests-dev/progress-fingerprint-test.php   (PHP 7.4 and 8.x)
 */

require __DIR__ . '/pricing-test-stubs.php';
if ( ! defined( 'MOBO_CORE_VERSION' ) ) { define( 'MOBO_CORE_VERSION', '10.34.99' ); }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $v ) { return json_encode( $v ); } }

/** Retirement worker stand-ins: one long single-status phase whose cursors advance. */
abstract class T_Worker {
	public static $state = array();
	public static function get_status() { return static::$state; }
}
final class Mobo_Core_Storage_Operational_Meta_Retirement extends T_Worker { public static $state = array(); }
final class Mobo_Core_Storage_Identity_Meta_Retirement extends T_Worker { public static $state = array(); }
final class Mobo_Core_Storage_Entity_Meta_Retirement extends T_Worker { public static $state = array(); }

require_once $t_inc . 'class-mobo-core-migration-quarantine.php';
require_once $t_inc . 'class-mobo-core-migration.php';
$save = new ReflectionMethod( 'Mobo_Core_Migration', 'save_migration_status_snapshot' ); $save->setAccessible( true );
$MQ   = 'Mobo_Core_Migration_Quarantine';
$step = static function () use ( $save ) {
	$workers = array(
		'operational' => Mobo_Core_Storage_Operational_Meta_Retirement::$state,
		'identity'    => Mobo_Core_Storage_Identity_Meta_Retirement::$state,
		'entity'      => Mobo_Core_Storage_Entity_Meta_Retirement::$state,
	);
	$save->invoke( null, $workers );
	return Mobo_Core_Migration_Quarantine::status_snapshot();
};
$backdate = static function () use ( $MQ ) { $s = $MQ::status_snapshot(); $s['progressAt'] = 1000; $s['updatedAt'] = 1000; update_option( $MQ::STATUS_OPTION, $s ); };

echo "[1] a long single-status phase with an advancing cursor\n";
t_reset();
update_option( 'mobo_core_db_version', '10.33.67' );
Mobo_Core_Storage_Operational_Meta_Retirement::$state = array( 'status' => 'proof-running', 'proofCursor' => 0, 'cleanedRows' => 0, 'complete' => false );
Mobo_Core_Storage_Identity_Meta_Retirement::$state    = array( 'status' => 'pending' );
Mobo_Core_Storage_Entity_Meta_Retirement::$state      = array( 'status' => 'pending' );
$prints = array(); $moved = 0;
$snap = $step();
for ( $i = 1; $i <= 6; $i++ ) {
	$backdate();
	Mobo_Core_Storage_Operational_Meta_Retirement::$state['proofCursor'] += 100; // 100 rows per step, same status
	$snap = $step();
	$prints[] = $snap['progressFingerprint'];
	if ( $snap['progressAt'] > 1000 ) { $moved++; }
}
t_check( 6 === count( array_unique( $prints ) ), 'proof-running at 100 rows/step: the fingerprint changes on every step (6 distinct over 6 steps)' );
t_same( 6, $moved, '...and progressAt moves on every step (the Backend never sees a false stall)' );
t_same( 'proof-running', $snap['workers']['operational']['status'], '...while the status itself never changed' );
t_check( true === $snap['progressFingerprintCoversCursors'], 'capability flag progressFingerprintCoversCursors=true in the snapshot (health: databaseMigration.snapshot)' );
$backdate();
$same = $step();
t_check( 1000 === $same['progressAt'] && $same['progressFingerprint'] === end( $prints ), 'a step with no advance keeps the fingerprint and progressAt (a real stall stays visible)' );

echo "\n[2] every cursor and counter moves it\n";
$probe = static function ( $mutate, $label ) use ( $step, $backdate ) {
	$before = $step()['progressFingerprint'];
	$backdate();
	$mutate();
	$after = $step();
	t_check( $after['progressFingerprint'] !== $before && $after['progressAt'] > 1000, $label );
};
$probe( static function () { Mobo_Core_Storage_Operational_Meta_Retirement::$state['status'] = 'physical-cleanup'; }, 'phase change' );
$probe( static function () { Mobo_Core_Storage_Operational_Meta_Retirement::$state['cleanedRows'] += 2000; }, 'physical-cleanup: cleanedRows +2000' );
$probe( static function () { Mobo_Core_Storage_Operational_Meta_Retirement::$state['cleanupCursor'] = 5000; }, 'cleanupCursor' );
$probe( static function () { Mobo_Core_Storage_Identity_Meta_Retirement::$state['reconcileCursor'] = 77; }, 'reconciling: reconcileCursor' );
$probe( static function () { Mobo_Core_Storage_Entity_Meta_Retirement::$state['copyCursor'] = 9; }, 'copyCursor' );
$probe( static function () { Mobo_Core_Storage_Operational_Meta_Retirement::$state['backfillCursor'] = 674512; }, 'backfillCursor' );
$probe( static function () { update_option( 'mobo_core_103353_convergence_residue_selfheal_cursor', 4242 ); }, 'release repair: convergence cursor' );
$probe( static function () { update_option( 'mobo_core_103454_singleton_meta_dedupe_cursor', 99 ); }, 'release repair: singleton dedupe cursor' );
$probe( static function () { update_option( 'mobo_core_product_map_product_cursor', 1234 ); }, 'seed: product cursor' );
$probe( static function () { update_option( 'mobo_core_product_map_variation_cursor', 4321 ); }, 'seed: variation cursor' );
$before = $step()['progressFingerprint'];
$backdate();
Mobo_Core_Storage_Operational_Meta_Retirement::$state['stateRevision'] = 999; // a pure revision bump is not progress
t_same( $before, $step()['progressFingerprint'], 'a pure stateRevision bump is not progress' );

echo "\n[3] the kick response carries backfill and progressFingerprint\n";
$src = file_get_contents( $t_inc . 'class-mobo-core-migration-kick.php' );
$cp  = substr( $src, strpos( $src, 'private static function compact_pass(' ), 1600 );
t_check( false !== strpos( $cp, "'backfill'            => self::compact_backfill(" ) && false !== strpos( $cp, "'progressFingerprint' => \$progress['progressFingerprint']," ) && false !== strpos( $cp, "'progressAt'          => \$progress['progressAt']," ), 'compact_pass(): backfill, progressFingerprint, progressAt' );
$cb  = substr( $src, strpos( $src, 'private static function compact_backfill(' ), 1600 );
foreach ( array( 'status', 'systemic', 'blocked', 'quarantined', 'gaps', 'nextRetryAt' ) as $key ) {
	t_check( false !== strpos( $cb, "'{$key}'" ), '...backfill.' . $key );
}
$st = substr( $src, strpos( $src, 'public static function state()' ), 1400 );
t_check( false !== strpos( $st, "'backfill'          => self::compact_backfill()," ) && false !== strpos( $st, 'array_merge( $state, self::progress_view() )' ), 'state() (also in 423 runner-busy answers): backfill, progressFingerprint, progressAt' );
$mg  = file_get_contents( $t_inc . 'class-mobo-core-migration.php' );
t_check( false !== strpos( $mg, "'progressSource'     => md5( self::migration_progress_fingerprint( false ) )," ), 'the snapshot fingerprint is fed by the full progress fingerprint (all cursors, no state revision)' );

echo "\n[4] waiting rounds are not progress (review of 1e28af7)\n";
require_once $t_inc . 'class-mobo-core-storage-backfill.php';
$fp = new ReflectionMethod( 'Mobo_Core_Migration', 'migration_progress_fingerprint' ); $fp->setAccessible( true );
Mobo_Core_Storage_Operational_Meta_Retirement::$state = array( 'status' => 'waiting-backfill', 'backfillStatus' => 'retry', 'backfillCursor' => 674484 );
$a = $fp->invoke( null, false );
$seen = array( $a );
foreach ( array( 'retry-wait', 'retry-deadline', 'paused-systemic', 'retry' ) as $st ) {
	Mobo_Core_Storage_Operational_Meta_Retirement::$state['backfillStatus'] = $st;
	$seen[] = $fp->invoke( null, false );
}
t_same( 1, count( array_unique( $seen ) ), 'MED: retry / retry-wait / retry-deadline / paused-systemic per-call results map to one value: the internal fingerprint does not move' );
Mobo_Core_Storage_Operational_Meta_Retirement::$state['backfillCursor'] = 674566;
t_check( $fp->invoke( null, false ) !== $a, '...a moved backfill cursor still does' );
$MQ = 'Mobo_Core_Migration_Quarantine';
$p1 = $MQ::progress_fingerprint( array( 'backfill' => array( 'status' => 'retry', 'systemic' => 0, 'blocked' => 1, 'quarantined' => 2, 'gaps' => 0, 'cursor' => 9, 'attempts' => 1, 'nextRetryAt' => 100 ) ) );
$p2 = $MQ::progress_fingerprint( array( 'backfill' => array( 'status' => 'paused-systemic', 'systemic' => 1, 'blocked' => 1, 'quarantined' => 2, 'gaps' => 0, 'cursor' => 9, 'attempts' => 7, 'nextRetryAt' => 900 ) ) );
$p3 = $MQ::progress_fingerprint( array( 'backfill' => array( 'status' => 'paused-systemic', 'systemic' => 1, 'blocked' => 1, 'quarantined' => 3, 'gaps' => 0, 'cursor' => 9, 'attempts' => 7, 'nextRetryAt' => 900 ) ) );
t_check( $p1 === $p2 && $p2 !== $p3, 'snapshot fingerprint: paused rounds (systemic/blocked/attempts/next retry, retry vs paused) do not move it; a new quarantined family does' );

echo "\n[5] after completion the health snapshot reports the LIVE backfill state\n";
$MQ = 'Mobo_Core_Migration_Quarantine';
update_option( 'mobo_core_db_version', MOBO_CORE_VERSION ); // the migration is complete: no more slices
$frozen = $MQ::status_snapshot();
$frozen['backfill'] = array( 'status' => 'blocked', 'blocked' => 1, 'blockedObject' => array( 'postId' => 28498, 'guid' => 'x', 'kind' => 'product', 'reason' => 'repository_write_failed', 'attempts' => 9, 'since' => 1 ) );
unset( $frozen['targetVersion'] );
update_option( $MQ::STATUS_OPTION, $frozen );
$live = $MQ::live_backfill_block();
$h2 = $MQ::health_payload();
t_check( $live === $h2['snapshot']['backfill'] && 'blocked' !== $h2['snapshot']['backfill']['status'] && 0 === $h2['snapshot']['backfill']['blocked'], 'a saved snapshot still saying "blocked" is replaced by the LIVE backfill block in health (the row mirrored or was excluded meanwhile)' );
t_check( array_key_exists( 'blockedObject', $live ) && array_key_exists( 'excluded', $live ), '...the live block carries blockedObject and excluded' );
t_same( MOBO_CORE_VERSION, $h2['snapshot']['targetVersion'], '...and the snapshot carries targetVersion' );
$MQ::refresh_backfill_snapshot();
$saved = $MQ::status_snapshot();
t_check( 'blocked' !== $saved['backfill']['status'] && MOBO_CORE_VERSION === $saved['targetVersion'], 'refresh_backfill_snapshot(): the SAVED snapshot is updated too' );
$a5 = $MQ::progress_fingerprint( array( 'backfill' => array( 'status' => 'blocked', 'blocked' => 1, 'cursor' => 9, 'blockedObject' => array( 'attempts' => 5 ), 'attempts' => 5, 'nextRetryAt' => 10 ) ) );
$b5 = $MQ::progress_fingerprint( array( 'backfill' => array( 'status' => 'retry', 'blocked' => 0, 'cursor' => 9, 'blockedObject' => array( 'attempts' => 9 ), 'attempts' => 9, 'nextRetryAt' => 900 ) ) );
t_same( $a5, $b5, 'blocked retry rounds (attempts, next retry, blockedObject) are not progress' );

t_done();
