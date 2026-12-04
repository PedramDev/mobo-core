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
  variant is not applied. The Backend takes product and variant revisions from one
  global sequence (`ProductSyncChange.Revision`), so within one revision epoch they
  are comparable. The rules:
  - **First attempt of an unflagged delivery:** yields to a higher variant revision.
    The exception is a variant watermark that predates a flagged/reset delivery which
    found it ahead, with no variant applied since. That watermark may belong to an
    older epoch after a Backend reset.
  - **First attempt of a Backend-flagged (`authoritative`) or admin delivery, or a
    detected Backend reset:** applies as before, because it may legitimately sit
    below a variant watermark from an older epoch. It stores its baseline: the
    variant revision seen at that moment, in `_mobo_pu_variant_baseline`.
  - **Later attempt of the same revision** (retry during probe backoff,
    redelivery): yields only when the variant revision changed from the baseline and
    is above the event. A watermark that moved down because a new-epoch variant was
    applied still counts. An older UpdateVariant retried meanwhile never wins.

  How the baseline is stored:
  - It is kept per revision, for the last 8 revisions, so events waiting together do
    not overwrite each other.
  - It is written before the upsert for an existing product, so a save followed by
    an exception still leaves it.
  - For a product created by the event, it is written right after the upsert in a
    `finally`.
  - A lost baseline means the behaviour before 10.34.85.

  Not used for variable or unmapped products, or when a revision is missing.

  The first staging run and the review found, all fixed before release:
  - the first draft skipped the check for every flagged delivery and every answer to
    an open request, which is where the retries happen;
  - a product created by the event got no baseline;
  - the single-slot, revision-only baseline had gaps (throw after save, reset epochs,
    two waiting revisions).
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
  hash may take the no-op path. The stamp is bound to the delivery's `syncId`, so a
  later delivery or a marker set by another writer never inherits it. That path keeps the marker and the map incomplete
  until the terminal checkpoint, and does not run its identity repair; the probe's
  own snapshot apply does that. The stamp is cleared:
  - when a full upsert starts;
  - when an UpdateVariant starts;
  - at the terminal checkpoint.

  A lost stamp only means a full save, as before. When F4 removed the event's
  price/stock, the payload has no source hash; its retries are then identified by
  the hash of the delivery as received, tagged so it never equals a normal hash and
  never stored as the product's source hash (staging N4).

## Displayed numbers and texts (owner-requested audit)

An audit of everything the plugin shows found 11 High and 21 Medium issues. All are
fixed. Most are text or display only. These change behaviour:

- **Refused orders cannot be bought again.** An order the owner refused
  (`dismissed_stale`) showed «آماده ارسال» with the «ارسال به موبو» button. It now
  has its own label and no button, and the manual send handler refuses it
  server-side (double-purchase risk).
- **Identity-incomplete orders.** The failure e-mail now says when the plugin will
  retry automatically, with the real remaining window, using the same rules as the
  recovery sweep. Otherwise the old e-mail is sent.
- **Owner-cancelled Mobo orders.** An order cancelled in Mobo stays listed in its
  own warning notice until it is bought, cancelled or refunded.
- **Address-attention notice.** It is cleared when the address is resolved, and
  when the order is refused, cancelled, refunded or bought.
- **Cache warm-up breaker.** It is held closed while warm-up is disabled. Sales
  lanes are unchanged.
- **New telemetry option.** `mobo_core_last_product_update_at` is written at most
  once per 5 minutes, after a batch that fully applied an event.
- **Owner-pending problem sweep.** It queries open orders only, and resolves the
  problem for cancelled or refunded orders.
- **Image refresh.** The automation read its scan state from the wrong store, so it
  re-scanned forever. It now reads Settings, falling back to the State Store. On
  upgrade, a workflow that was enabled is paused once, through the existing Stop
  switch, with a notice. The owner decides whether to resume, because resuming
  re-downloads and converts every image and uses extra disk temporarily.
- **Reprice.** Products skipped without the new price are counted and shown, and
  the run reads «کامل شده با محصولات ردشده». The stored status stays `done`.
- **Store-currency event.** It stays open while a Reprice run skipped products. A
  later clean run closes it.

The display fixes:
- Order labels: unproven purchase, wallet shortfall (no unverified balance shown),
  owner-cancelled, identity-incomplete.
- Persian notes with the real button names and Jalali times.
- The circuit summary counts sales lanes only.
- «آخرین Sync کامل موفق» and «آخرین تغییر موبو که کامل اعمال شد».
- The shipping diagnostics report shows again.
- Webhook tile, wallet card (with units), image and webhook failure counts, cron
  tab, health totals, data-health «بررسی نشده», and the problems table (Jalali,
  «دفعات تکرار»).
- Pricing precedence text in legacy mode.
- Currency-change notice: headline per case, real menu path, no Reprice advice
  when Reprice cannot help.
- Storage-migration notice with the product title.
- A neutral money-passthrough notice.
- Persian pricing-modal errors, and units on fixed profit.
- Reprice and Recategorize texts and counts.

Tests: `ui-audit-a` (61), `ui-audit-b` (67) and `ui-audit-c` (87), plus small
updates to existing source-string tests. An independent review found no High; its
five Mediums were fixed.

## Upgrade

From 10.34.84: the database version is re-stamped by the normal migration slice. No
data is rewritten on upgrade. A product's category refs keep `%XX` from its next
ProductUpdated. The category map and term URL of an existing category are corrected
by the next category snapshot from the Portal. Existing category slugs never change.

## Review and tests

- Independent reviews: one High was found and fixed before release, and after
  staging four Mediums in the F4 baseline (fixed as described above). In the first
  draft of F4 the older event still wrote the Source price meta, which a later
  reprice could have put on sale. The stripping above fixes it. One Medium (revision
  recovery) and the Lows (event versions, delta path, docblock) are fixed too.
- New `tests-dev/save-compare-followup-test.php` (77).
- Test updates: `attribute-guard3` (wider code window) and `attribute-hold-model`
  (the ProductUpdated upsert now receives `$upsert_data`).
- Full suite on PHP 7.4 and 8.3: 119/119.
