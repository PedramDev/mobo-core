# Mobo Core 10.34.90

Fix for an old stock bug found on griffin (product 0235). The owner approved
the design: the plugin finds the products by itself, asks for full snapshots
a few at a time, and never changes stock itself. Objects still unknown at the
end are reported only. There is no schema change.

## The bug

- Before e555085 (2026-11-21), an empty Source stock (null or '') was saved
  as `manage_stock=no` + `instock`, with `_mobo_stock_update_source` =
  `api-empty-stock`.
- The current rule (B16) keeps the last known state of an existing object
  while the Source stock is unknown. So these objects stayed purchasable
  without limit, even when the Source stock was 0.
- On griffin, 344 objects were tagged and 343 were still unlimited. The
  Backend had `Stock=0` for them.
- A manual test on griffin (`resync_product(13532)`) fixed variation 13538:
  manage yes, stock 0, out of stock.

## Changes

- New `Mobo_Core_Legacy_Stock_Repair`, one time per site.
  - **Armed** on upgrade from a build older than 10.34.90. It is not armed
    on a fresh install, and never again after it completed.
  - **Runs** from the real cron runner, at most once every 5 minutes. It
    starts only after the version stamp and after the release repairs. It is
    not a deferred release repair, so waiting for Backend answers never keeps
    the migration "in progress".
  - **Finds** objects tagged `api-empty-stock` in `wp_mobo_entity_meta`, and
    also in postmeta for sites not moved yet. Variations map to their parent
    product. The parents are walked in id order with a durable cursor.
  - **Requests** one full snapshot per parent:
    `Mobo_Core_Revision_Recovery::request_full_snapshot( guid, id,
    'legacy_empty_stock' )`. Backpressure:
    - at most 50 new requests per tick;
    - at most 50 of its own requests unanswered;
    - nothing new while the site has 800 or more open requests (the report
      limit is 1000).
  - **Never writes stock.** The snapshot goes through the normal sync. Source
    stock 0 does not match the stored unlimited state, so the variation's
    no-op path is skipped and the number is written (manage yes, out of
    stock).
  - **Skips** trashed parents. Parents without a GUID are counted, with up to
    20 ids as samples.
  - **Finishes** when every request is answered, or 3 days after the last
    request. It then counts the objects with unknown Source stock that are
    still sellable without limit (`manage_stock` not yes, `instock`, tag
    `api-empty-stock` or `api-unknown-stock-kept`).
- **Report only.** When some are left, it records one site problem
  `legacy_stock_unknown` (warn, origin preexisting) with the count and up to
  20 sample ids. Otherwise it resolves that problem. Nothing is blocked.
- **Progress.**
  - The result is stored in `mobo_core_103490_legacy_stock_repair_result`.
  - Progress shows in migration diagnostics (`releaseRepair.legacyStock`)
    and in the cron runner result (`legacyStockRepair`).
  - A log line is written at the end.

## Tests

- New test: `legacy-stock-repair-test.php`, 54 assertions. It covers:
  - the schedule rules;
  - backpressure (own window and global cap);
  - the open-window refresh;
  - the end of the wait;
  - an end-to-end run over 120 products with variations, a postmeta-only
    product, a trashed parent, a parent without a GUID and a healed product;
  - one request per parent;
  - no stock or meta write;
  - the report and resolve;
  - a read error keeping the cursor;
  - the source wiring.
- Full suite: 127/127 test files on PHP 7.4.33 and 8.3.14.

## Not verified

- Not run in a real WordPress yet. The SQL ran only against the test double,
  not a real MySQL. First check on griffin after install, with
  `releaseRepair.legacyStock` in diagnostics and the tagged count going down.
- Why the Backend never resent stock 0 to these products is still open (a
  Backend delivery question).
