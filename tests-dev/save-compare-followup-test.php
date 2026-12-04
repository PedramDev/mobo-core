<?php
/**
 * 10.34.85: staging findings on 10.34.84 (F1-F4) plus durable meta slashing (F5).
 *
 * Run: php tests-dev/save-compare-followup-test.php
 */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;
function check( $label, $ok ) {
	if ( $ok ) { $GLOBALS['__pass']++; echo "  ok   - $label\n"; } else { $GLOBALS['__fail']++; echo "  FAIL - $label\n"; }
}

/* Minimal WordPress meta API with WordPress's slashing rules. */
$GLOBALS['t_meta'] = array();
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function maybe_serialize( $v ) { return is_array( $v ) || is_object( $v ) ? serialize( $v ) : $v; }
function get_post_meta( $id, $k, $single = false ) { return $GLOBALS['t_meta'][ $id ][ $k ] ?? ''; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['t_meta'][ $id ][ $k ] = wp_unslash( $v ); return true; }
function get_term_meta( $id, $k, $single = false ) { return $GLOBALS['t_term'][ $id ][ $k ] ?? ''; }
function update_term_meta( $id, $k, $v ) { $GLOBALS['t_term'][ $id ][ $k ] = wp_unslash( $v ); return true; }
function wp_cache_delete( $id, $g = '' ) { return true; }
function wc_format_decimal( $v ) { return '' === (string) $v ? '' : rtrim( rtrim( number_format( (float) $v, 4, '.', '' ), '0' ), '.' ); }

$inc = dirname( __DIR__ ) . '/wp-content/plugins/mobo-core/includes/';
require $inc . 'class-mobo-core-durable-state-policy.php';
require $inc . 'class-mobo-core-ordering-policy.php';
require $inc . 'class-mobo-core-product-sync.php';
$D = 'Mobo_Core_Durable_State_Policy';
$S = 'Mobo_Core_Product_Sync';
$src = file_get_contents( $inc . 'class-mobo-core-product-sync.php' );

echo "[F5] verified meta writes keep backslashes\n";
$json = '{"title":"قاب \"ویژه\"","url":"a\\\\b"}';
check( 'JSON with \\" and \\\\ is stored and verified', true === $D::update_post_meta_verified( 7, 'mobo_product_category_refs_json', $json ) && $json === get_post_meta( 7, 'mobo_product_category_refs_json' ) );
check( 'batch write keeps backslashes and verifies', true === $D::update_post_meta_verified_batch( 7, array( 'k1' => 'x\\y', 'k2' => '12' ) ) && 'x\\y' === get_post_meta( 7, 'k1' ) );
check( 'term meta keeps backslashes and verifies', true === $D::update_term_meta_verified( 3, 'mobo_category_url', 'https://s.ir/%D9%85\\x' ) && 'https://s.ir/%D9%85\\x' === get_term_meta( 3, 'mobo_category_url' ) );
check( 'arrays are slashed deep', true === $D::update_post_meta_verified( 7, 'arr', array( 'a' => 'p\\q' ) ) && array( 'a' => 'p\\q' ) === get_post_meta( 7, 'arr' ) );
check( 'plain values unchanged', true === $D::update_post_meta_verified( 7, 'plain', 'abc' ) && 'abc' === get_post_meta( 7, 'plain' ) );
$rq = file_get_contents( $inc . 'class-mobo-core-recategorize-queue.php' );
check( 'Recategorize stores refs JSON slashed', false !== strpos( $rq, "update_post_meta( \$post_id, 'mobo_product_category_refs_json', wp_slash( \$json ) );" ) );

echo "[F1] category URL keeps %XX on every path\n";
$cs = file_get_contents( $inc . 'class-mobo-core-category-sync.php' );
check( 'get_category_url uses sanitize_source_url', false !== strpos( $cs, "\$value = Mobo_Core_Product_Exclusions::sanitize_source_url( \$this->get_value( \$category_data, \$key, '' ) );" ) );
check( 'product category refs keep the URL', false !== strpos( $src, "'url'      => Mobo_Core_Product_Exclusions::sanitize_source_url( \$this->get_value( \$ref, 'url', '' ) )," ) );
check( 'Recategorize refs keep the URL', false !== strpos( $rq, "'url'      => Mobo_Core_Product_Exclusions::sanitize_source_url( \$this->get_value( \$ref, 'url', '' ) )," ) );
$all = $cs . $rq . file_get_contents( $inc . 'class-mobo-core-category-map.php' ) . $src;
check( 'no category/ref URL read through sanitize_text_field', 0 === preg_match( "/'url'\\s*=>\\s*sanitize_text_field/", $all ) );

echo "[F2] variable parent price uses Mobo bookkeeping\n";
class Mobo_Core_Reprice_Queue { const META_PRICE_UNAVAILABLE = '_mobo_price_unavailable'; }
class Fake_Product { public $id; public $type; function __construct( $id, $type ) { $this->id = $id; $this->type = $type; } function get_id() { return $this->id; } function is_type( $t ) { return $t === $this->type; } }
$sync = ( new ReflectionClass( $S ) )->newInstanceWithoutConstructor();
$vm = new ReflectionMethod( $S, 'variable_parent_price_matches' );
$vm->setAccessible( true );
$GLOBALS['t_meta'][50] = array( 'mobo_calculated_regular_price' => '120000', 'mobo_calculated_sale_price' => '' );
$parent = new Fake_Product( 50, 'variable' );
check( 'same calculated prices: no change (no save on every sync)', true === $vm->invoke( $sync, $parent, array( 'regular_price' => '120000', 'sale_price' => '' ) ) );
check( 'a new regular price is a change', false === $vm->invoke( $sync, $parent, array( 'regular_price' => '130000', 'sale_price' => '' ) ) );
check( 'a new sale price is a change', false === $vm->invoke( $sync, $parent, array( 'regular_price' => '120000', 'sale_price' => '99000' ) ) );
check( 'unavailable pair needs the unavailable marker', false === $vm->invoke( $sync, $parent, array( 'unavailable' => true, 'regular_price' => null ) ) );
$GLOBALS['t_meta'][51] = array( 'mobo_calculated_regular_price' => '', 'mobo_calculated_sale_price' => '', '_mobo_price_unavailable' => 'source-price-missing' );
check( 'unavailable parent with marker matches', true === $vm->invoke( $sync, new Fake_Product( 51, 'variable' ), array( 'unavailable' => true, 'regular_price' => null ) ) );
check( 'priced pair on an unavailable parent is a change', false === $vm->invoke( $sync, new Fake_Product( 51, 'variable' ), array( 'regular_price' => '1000' ) ) );
check( 'price_pair_matches_object routes variable parents to the bookkeeping check', false !== strpos( $src, "if ( \$object->is_type( 'variable' ) ) {\n\t\t\treturn \$this->variable_parent_price_matches( \$object, \$pair );" ) );
check( 'write path does not set WooCommerce prices on a variable parent (3 unavailable + regular + sale)', 5 === substr_count( $src, '! $variable_parent && ' ) && false !== strpos( $src, "\$variable_parent = \$product->is_type( 'variable' );" ) );

echo "[F3] UpdateVariant simple fast path uses the marker from before the event\n";
check( 'UpdateVariant passes $completion_marker_before', false !== strpos( $src, '$this->apply_simple_variant_to_product( $product_id, $variants[0], $product_guid, $completion_marker_before );' ) );
check( 'fast path reads the passed marker', false !== strpos( $src, '$old_incomplete = null !== $marker_before ? sanitize_text_field( (string) $marker_before )' ) );

echo "[F4] an older ProductUpdated does not overwrite newer variant stock/price\n";
class WC_Product_Simple {}
class WC_Product_Variable {}
$GLOBALS['t_products'] = array();
function wc_get_product( $id ) { return $GLOBALS['t_products'][ $id ] ?? false; }
$nm = new ReflectionMethod( $S, 'simple_variant_stream_newer' );
$nm->setAccessible( true );
$GLOBALS['t_products'][60] = new WC_Product_Simple();
$GLOBALS['t_meta'][60] = array( '_mobo_simple_variant_mapped' => '1', '_mobo_variant_applied_revision' => '205' );
check( 'variant rev 205 applied, ProductUpdated rev 100: newer variant (skip stock/price)', true === $nm->invoke( $sync, 60, 100 ) );
check( 'ProductUpdated rev 300 is newer: applied as before', false === $nm->invoke( $sync, 60, 300 ) );
check( 'no revision on the event: applied as before', false === $nm->invoke( $sync, 60, 0 ) );
check( 'equal revision is not "newer"', false === $nm->invoke( $sync, 60, 205 ) );
$GLOBALS['t_meta'][60]['_mobo_variant_applied_event_version'] = '2026-12-04T10:00:00Z';
check( 'event versions are ignored (only the shared revision counter decides)', true === $nm->invoke( $sync, 60, 100 ) );
$rp = new ReflectionProperty( $S, 'revision_recovery' );
$rp->setAccessible( true );
if ( ! class_exists( 'Mobo_Core_Revision_Recovery' ) ) { class Mobo_Core_Revision_Recovery { public static $admin = false; public static function in_admin_scope() { return self::$admin; } } }
$B = '_mobo_pu_variant_baseline';
$cb = new ReflectionMethod( $S, 'commit_variant_baseline' );
$cb->setAccessible( true );
$set_v = function ( $id, $v ) { $GLOBALS['t_meta'][ $id ]['_mobo_variant_applied_revision'] = (string) $v; };
$simple = function ( $id, $v, $mapped = true ) { $GLOBALS['t_products'][ $id ] = new WC_Product_Simple(); $GLOBALS['t_meta'][ $id ] = array( '_mobo_variant_applied_revision' => (string) $v ); if ( $mapped ) { $GLOBALS['t_meta'][ $id ]['_mobo_simple_variant_mapped'] = '1'; } };
$FLAG  = array( 'authoritative' => true, 'flagged' => true );
$RESET = array( 'authoritative' => true, 'reset' => true );
$ANSW  = array( 'authoritative' => true ); /* unflagged answer to an open request */
$NONE  = array( 'authoritative' => false );
/* Backend reset: first attempt applies over an old-epoch watermark and is stamped BEFORE the upsert. */
$simple( 63, 10589 );
$rp->setValue( $sync, $RESET );
check( 'Backend reset, first attempt: applied (old-epoch watermark not trusted)', false === $nm->invoke( $sync, 63, 50 ) );
check( 'existing product: baseline written before the upsert (M1: survives a throw after the save)', '50:10589' === get_post_meta( 63, $B ) );
$rp->setValue( $sync, $NONE );
check( 'reset retry, no variant applied since: still applied', false === $nm->invoke( $sync, 63, 50 ) );
$set_v( 63, 60 );
check( 'reset retry after a NEW-epoch UpdateVariant rev 60 lowered the watermark: yields (M2)', true === $nm->invoke( $sync, 63, 50 ) );
$set_v( 63, 40 );
check( 'reset retry after an older UpdateVariant rev 40: applied (older variant never wins)', false === $nm->invoke( $sync, 63, 50 ) );
/* M4: an unflagged ProductUpdated of the new epoch while the variant watermark is still old-epoch. */
$simple( 74, 10589 );
$rp->setValue( $sync, $RESET );
$nm->invoke( $sync, 74, 50 );
$rp->setValue( $sync, $ANSW );
check( 'unflagged rev 70 after the reset, watermark still old-epoch: applied (M4)', false === $nm->invoke( $sync, 74, 70 ) );
$set_v( 74, 65 );
check( 'once a new-epoch variant (65) applied, a lower unflagged rev 60 yields again', true === $nm->invoke( $sync, 74, 60 ) );
/* N1 (a): Backend-flagged delivery, then a newer UpdateVariant, then the retry. */
$simple( 64, 90 );
$rp->setValue( $sync, $FLAG );
check( 'flagged rev 100, first attempt: applied and stamped', false === $nm->invoke( $sync, 64, 100 ) && '100:90' === get_post_meta( 64, $B ) );
$set_v( 64, 206 );
check( 'flagged rev 100 retried after UpdateVariant rev 206: yields (staging N1)', true === $nm->invoke( $sync, 64, 100 ) );
check( 'the retry does not move the baseline', '100:90' === get_post_meta( 64, $B ) );
/* M3: a second flagged revision waiting at the same time keeps its own baseline. */
check( 'flagged rev 120, first attempt: applied, both baselines kept', false === $nm->invoke( $sync, 64, 120 ) && '100:90,120:206' === get_post_meta( 64, $B ) );
$set_v( 64, 230 );
check( 'both retries yield to UpdateVariant rev 230 (M3: no flip-flop)', true === $nm->invoke( $sync, 64, 100 ) && true === $nm->invoke( $sync, 64, 120 ) );
check( 'flagged rev 300 (newer than the variant): applied', false === $nm->invoke( $sync, 64, 300 ) );
for ( $r = 301; $r <= 310; $r++ ) { $nm->invoke( $sync, 64, $r ); }
check( 'baselines are bounded to the last 8 revisions', 8 === count( $S::parse_variant_baselines( get_post_meta( 64, $B ) ) ) && ! isset( $S::parse_variant_baselines( get_post_meta( 64, $B ) )[100] ) );
/* Flagged delivery that first arrives with the variant already ahead. */
$simple( 65, 500 );
check( 'flagged delivery with the variant already ahead, first attempt: applied', false === $nm->invoke( $sync, 65, 100 ) );
check( 'same delivery again, nothing newer since: applied', false === $nm->invoke( $sync, 65, 100 ) );
/* N1 (b): unflagged answer to an open snapshot request. */
$simple( 66, 1990 );
$rp->setValue( $sync, $ANSW );
check( 'unflagged answer rev 2000, first attempt: applied, not stamped', false === $nm->invoke( $sync, 66, 2000 ) && '' === get_post_meta( 66, $B ) );
$set_v( 66, 2001 );
check( 'unflagged answer rev 2000 retried after UpdateVariant rev 2001: yields (staging N1)', true === $nm->invoke( $sync, 66, 2000 ) );
/* Admin scope (no delivery context) is treated like a flagged delivery. */
$rp->setValue( $sync, null );
Mobo_Core_Revision_Recovery::$admin = true;
$simple( 67, 205 );
check( 'admin scope, first attempt: applied and stamped', false === $nm->invoke( $sync, 67, 100 ) && '100:205' === get_post_meta( 67, $B ) );
Mobo_Core_Revision_Recovery::$admin = false;
/* N3: a flagged ProductUpdated that creates the product (or finds it unmapped). */
$rp->setValue( $sync, $FLAG );
check( 'flagged rev 100 for a new product: applied, baseline pending', false === $nm->invoke( $sync, 0, 100 ) );
$GLOBALS['t_products'][68] = new WC_Product_Simple();
$cb->invoke( $sync, 68 );
check( 'pending baseline committed for the created product', '100:0' === get_post_meta( 68, $B ) );
$GLOBALS['t_meta'][68]['_mobo_simple_variant_mapped'] = '1';
$set_v( 68, 206 );
check( 'its retry after UpdateVariant rev 206: yields (staging N3)', true === $nm->invoke( $sync, 68, 100 ) );
$simple( 69, 0, false );
check( 'flagged rev 100 on an existing unmapped product: stamped', false === $nm->invoke( $sync, 69, 100 ) && '100:0' === get_post_meta( 69, $B ) );
$GLOBALS['t_meta'][69]['_mobo_simple_variant_mapped'] = '1';
$set_v( 69, 206 );
check( 'its retry after the mapping UpdateVariant rev 206: yields', true === $nm->invoke( $sync, 69, 100 ) );
$GLOBALS['t_products'][72] = new WC_Product_Variable();
check( 'no baseline is written on a variable product', false === $nm->invoke( $sync, 72, 100 ) && '' === get_post_meta( 72, $B ) );
$nm->invoke( $sync, 0, 100 );
$cb->invoke( $sync, 0 );
$pv = new ReflectionProperty( $S, 'pending_variant_baseline' );
$pv->setAccessible( true );
check( 'an upsert that created nothing writes nothing and drops the pending stamp', '' === (string) $pv->getValue( $sync ) );
$rp->setValue( $sync, null );
check( 'baseline parser keeps valid pairs only', array( 7 => 9, 8 => 1 ) === $S::parse_variant_baselines( '7:9,junk,8:1,1:2:3' ) && array() === $S::parse_variant_baselines( '' ) );
check( 'a created product gets its baseline in finally (also when the upsert threw)', false !== strpos( $src, '$this->commit_variant_baseline( $upserted_id > 0 ? $upserted_id : $this->find_product_id_by_guid( $product_guid ) );' ) );
check( 'recovery context records whether the delivery was flagged', false !== strpos( $src, "'flagged'       => Mobo_Core_Revision_Recovery::in_admin_scope() || Mobo_Core_Revision_Recovery::payload_flagged_authoritative( \$payload )," ) );
check( 'back to normal: newer variant detected again', true === $nm->invoke( $sync, 60, 100 ) );
$GLOBALS['t_meta'][61] = array( '_mobo_variant_applied_revision' => '205' );
$GLOBALS['t_products'][61] = new WC_Product_Simple();
check( 'unmapped simple product: applied as before', false === $nm->invoke( $sync, 61, 100 ) );
$GLOBALS['t_meta'][62] = array( '_mobo_simple_variant_mapped' => '1', '_mobo_variant_applied_revision' => '205' );
$GLOBALS['t_products'][62] = new WC_Product_Variable();
check( 'variable product: applied as before', false === $nm->invoke( $sync, 62, 100 ) );
require_once $inc . 'class-mobo-core-payload-field-policy.php';
$stripped = $S::without_price_stock_fields( array( 'title' => 't', 'price' => 100, 'Price' => 1, 'comparePrice' => 120, 'compare_price' => 1, 'stock' => 4, 'stockQuantity' => 4, 'Inventory' => 4, 'attributes' => array() ) );
check( 'an older event loses every price/compare/stock alias, keeps the rest', array( 'title' => 't', 'attributes' => array() ) === $stripped );
check( 'the stripped payload is what the upsert sees (no Source price meta written from it)', false !== strpos( $src, '$upsert_data = $this->variant_stream_newer ? self::without_price_stock_fields( $product_data ) : $product_data;' ) && false !== strpos( $src, '$product_id = $this->upsert_parent_product( $upsert_data, true );' ) );
check( 'ProductUpdated sets and always resets the flag around the upsert', false !== strpos( $src, '$this->variant_stream_newer     = $this->simple_variant_stream_newer( $was_existing ? $existing_product_id : 0, $source_revision );' ) && false !== strpos( $src, "\t\t\t\$this->variant_stream_newer    = false;\n\t\t\t\$this->stripped_noop_hash      = '';\n\t\t\tif ( '' !== \$this->pending_variant_baseline ) {" ) );
check( 'parent price and stock writes are skipped when the variant is newer', false !== strpos( $src, '( ! $this->variant_stream_newer && ( $this->rules->should_update_price()' ) && false !== strpos( $src, '( ! $this->variant_stream_newer && $this->rules->should_update_stock() )' ) );
check( 'embedded variant from an older ProductUpdated is not applied', false !== strpos( $src, 'if ( ! empty( $embedded_variant ) && ! $this->variant_stream_newer ) {' ) );
check( 'no-op check ignores stock/price the older event does not own', false !== strpos( $src, 'if ( ! $this->variant_stream_newer && $this->rules->should_update_stock() ) {' ) );

echo "[N2] a ProductUpdated waiting on the Portal probe does not save on every retry\n";
function delete_post_meta( $id, $k ) { unset( $GLOBALS['t_meta'][ $id ][ $k ] ); return true; }
check( 'stamp key needs both the delivery syncId and the hash', 'sync-1|abc' === $S::upsert_done_key( 'sync-1', 'abc' ) && '' === $S::upsert_done_key( '', 'abc' ) && '' === $S::upsert_done_key( 'sync-1', '' ) );
check( 'stamp matches only the same non-empty source hash', true === $S::upsert_done_stamp_matches( 'abc', 'abc' ) && false === $S::upsert_done_stamp_matches( 'abc', 'abd' ) && false === $S::upsert_done_stamp_matches( '', '' ) && false === $S::upsert_done_stamp_matches( 'abc', '' ) );
$GLOBALS['t_meta'][70] = array( '_mobo_pu_upsert_done_hash' => 'h1' );
$cm = new ReflectionMethod( $S, 'clear_upsert_done_stamp' );
$cm->setAccessible( true );
$cm->invoke( null, 70 );
check( 'clear removes the stamp', '' === get_post_meta( 70, '_mobo_pu_upsert_done_hash' ) );
$sm = new ReflectionMethod( $S, 'stamp_upsert_done_awaiting_probe' );
$sm->setAccessible( true );
$sm->invoke( $sync, 70, 'h2' );
$sm->invoke( $sync, 71, '' );
check( 'stamp is written for a committed upsert, never for an empty hash', 'h2' === get_post_meta( 70, '_mobo_pu_upsert_done_hash' ) && '' === get_post_meta( 71, '_mobo_pu_upsert_done_hash' ) );
check( 'no-op path is allowed for a matching stamp while the marker is 1 (stripped payloads only while awaiting)', false !== strpos( $src, "if ( ( ( '1' !== \$old_incomplete && ! \$stripped_only ) || \$awaiting_probe ) && \$this->product_frontend_state_matches_payload( \$product, \$data ) ) {" ) );
check( 'awaiting no-op keeps the map incomplete and never runs the marker-clearing repair', false !== strpos( $src, '$this->upsert_product_map( $product_guid, $product_id, $awaiting_probe )' ) && false !== strpos( $src, 'if ( ! $awaiting_probe && ! $this->product_payload_can_have_variants( $data, $product_id ) ) {' ) );
check( 'all three probe deferrals stamp the committed upsert', 3 === substr_count( $src, '$this->stamp_upsert_done_awaiting_probe( $product_id, $upsert_hash );' ) );
check( 'the full path, UpdateVariant and the terminal checkpoint clear the stamp', 3 === substr_count( $src, 'self::clear_upsert_done_stamp( $product_id );' ) );
check( 'stamp and check are both bound to the delivery syncId', false !== strpos( $src, '$upsert_hash = self::upsert_done_key( $this->attribute_gate_delivery, $this->last_parent_core_hash );' ) && false !== strpos( $src, 'self::upsert_done_key( $this->attribute_gate_delivery, $noop_hash ) );' ) );
check( 'hash is recorded only at the two committed returns', 2 === substr_count( $src, '$this->last_parent_core_hash = (string) $noop_hash;' ) );

echo "[N4] a stripped (F4) ProductUpdated waiting on the probe does not save on every retry\n";
check( 'stripped payload uses the tagged hash of the delivery as received', false !== strpos( $src, "\$received_hash            = \$this->variant_stream_newer ? (string) \$this->build_product_source_hash( \$product_data, \$product_guid ) : '';" ) && false !== strpos( $src, "\$this->stripped_noop_hash = '' !== \$received_hash ? \$received_hash . ':f4' : '';" ) );
check( 'tagged hash is reset after the upsert', false !== strpos( $src, "\t\t\t\$this->stripped_noop_hash      = '';" ) );
check( 'tagged hash is used only for a stripped payload', false !== strpos( $src, "\$stripped_only = '' === \$incoming_hash && \$this->variant_stream_newer && '' !== (string) \$this->stripped_noop_hash;" ) );
check( 'tagged hash is never stored as the source hash', false !== strpos( $src, "if ( ! \$stripped_only && ! \$this->persist_post_meta_verified( \$product_id, '_mobo_product_source_hash', \$incoming_hash ) ) {" ) && false !== strpos( $src, "if ( ! \$stripped_only && \$old_hash !== \$incoming_hash ) {" ) );

echo "\n" . $GLOBALS['__pass'] . ' passed, ' . $GLOBALS['__fail'] . " failed\n";
exit( $GLOBALS['__fail'] > 0 ? 1 : 0 );
