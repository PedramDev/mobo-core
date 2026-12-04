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
  variant changes. Not used during revision recovery (authoritative resend, Backend
  revision reset), for variable or unmapped products, for new products, or when a
  revision is missing. In all those cases the event applies as before.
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

## Upgrade

From 10.34.84: the database version is re-stamped by the normal migration slice.
Expect a one-time rewrite of the category refs and category map URLs.

## Review and tests

- Independent review: one High was found and fixed before release. In the first
  draft of F4 the older event still wrote the Source price meta, which a later
  reprice could have put on sale. The stripping above fixes it. One Medium (revision
  recovery) and the Lows (event versions, delta path, docblock) are fixed too.
- New `tests-dev/save-compare-followup-test.php` (36).
- Test updates: `attribute-guard3` (wider code window) and `attribute-hold-model`
  (the ProductUpdated upsert now receives `$upsert_data`).
- Full suite on PHP 7.4 and 8.3: 116/116.
