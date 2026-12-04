# Mobo Core 10.34.85

Follow-ups from the 10.34.84 staging run (findings F1-F4) plus one related fix (F5).
No schema change. No change to price calculation, order or checkout logic.

## Changes

- **F4: an older ProductUpdated no longer restores old stock/price (Medium, existed
  before).** For a simple product with a mapped variant, ProductUpdated applied the
  product before the Portal variant probe. While the probe was in network backoff
  the event was retried every 60 s, and each retry put back its old stock (staging:
  ProductUpdated rev 100 set stock 4 again after UpdateVariant rev 205 had set 5).
  Now, when the variant data already applied has a higher source revision than the
  ProductUpdated (`simple_variant_stream_newer()`), the event's price, compare price
  and stock (every alias) are removed before the upsert
  (`without_price_stock_fields()`). So neither the WooCommerce props nor the Source
  price meta used by reprice and the price-jump guard are touched, and the embedded
  variant is not applied. Only the numeric source revision decides. The Backend
  takes it from one global sequence (`ProductSyncChange.Revision`) for product and
  variant changes. A Backend-flagged (`authoritative`) or admin delivery and a
  detected Backend revision reset may carry a lower revision than variant data from
  an older revision epoch, so their first attempt applies as before and stamps the
  variant revision seen at that moment (`_mobo_pu_variant_baseline`, written once the
  upsert committed, also when that first attempt created the product or found it
  not yet mapped). A later attempt
  of the same revision (retry during probe backoff, redelivery) yields only to
  variant data applied after that first attempt. An unflagged answer to an open
  full-snapshot request never moves a watermark down, so it yields to any newer
  variant revision. Not used for variable or unmapped products, for new products,
  or when a revision is missing. In those cases the event applies as before.
  (The first staging run of 10.34.85 showed the first draft skipped the check for
  every flagged delivery and every answer to an open request, which is exactly
  where the retries happen, and the rebuild did not stamp a product created by the
  event. Both fixed before release.)
- **F1: category URLs (completes 10.34.84 ISSUE-6).** `get_category_url()` and the
  category refs stored by Product Sync and Recategorize used `sanitize_text_field()`,
  which removed `%XX` octets before the fixed slug code saw the URL. They now use
  `Mobo_Core_Product_Exclusions::sanitize_source_url()`. Existing category slugs are
  not changed. The stored refs and URLs are corrected once.
- **F2: variable parent no-op.** WooCommerce always reads a variable parent's own
  regular/sale price as '' and recalculates `_price` from the variations, so the
  price check never matched (one extra save per ProductUpdated). The parent is now
  compared through its Mobo price bookkeeping (`mobo_calculated_regular_price`,
  `mobo_calculated_sale_price`, the price-unavailable marker), and WooCommerce price
  props are no longer set on it. Nothing sellable changes.
- **F3: simple UpdateVariant no-op.** UpdateVariant writes its crash marker before
  the simple-variant apply, whose fast path required the marker not to be set. The
  marker from before the event is now passed in. A crash in an earlier attempt still
  leaves the marker set and forces the full path.
- **F5: verified metadata with backslashes.**
  `Mobo_Core_Durable_State_Policy::update_post_meta_verified()`, `_batch()` and
  `update_term_meta_verified()` now `wp_slash()` the value (WordPress unslashes it).
  A value with a backslash, such as category refs JSON whose title contains a quote,
  was stored without it, and the read-back check failed every time. Recategorize
  stores the refs JSON slashed.
- **N2: no save on every retry while waiting for the Portal probe (Low).** A simple
  ProductUpdated commits its product, then waits for the Portal Variant probe; while
  the probe is in backoff it is retried every 60 s. The crash marker stays set during
  the wait, and that marker disabled the no-op path, so every retry saved the product
  again with no change. Now the committed upsert stamps its source hash
  (`_mobo_pu_upsert_done_hash`) when it defers on the probe. A retry with the same
  hash may take the no-op path. That path keeps the marker and the map incomplete
  until the terminal checkpoint, and does not run its identity repair; the probe's
  own snapshot apply does that. The stamp is cleared:
  - when a full upsert starts;
  - when an UpdateVariant starts;
  - at the terminal checkpoint.

  A lost stamp only means a full save, as before.

## Upgrade

From 10.34.84: the database version is re-stamped by the normal migration slice. No
data is rewritten on upgrade. A product's category refs keep `%XX` from its next
ProductUpdated. The category map and term URL of an existing category are corrected
by the next category snapshot from the Portal. Existing category slugs never change.

## Review and tests

- Independent review: one High was found and fixed before release. In the first
  draft of F4 the older event still wrote the Source price meta, which a later
  reprice could have put on sale. The stripping above fixes it. One Medium (revision
  recovery) and the Lows (event versions, delta path, docblock) are fixed too.
- New `tests-dev/save-compare-followup-test.php` (64).
- Test updates: `attribute-guard3` (wider code window) and `attribute-hold-model`
  (the ProductUpdated upsert now receives `$upsert_data`).
- Full suite on PHP 7.4 and 8.3: 116/116.
