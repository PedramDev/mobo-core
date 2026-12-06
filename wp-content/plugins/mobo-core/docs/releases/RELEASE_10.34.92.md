# Mobo Core 10.34.92

The owner chose "Fix tags + re-run". There is no schema change.

## Why

- On griffin, the 10.34.91 repair finished with 535 snapshot requests, all
  answered. Its report still showed 2357 items: 2334 + 4 tagged
  `api-unknown-stock-kept` and 19 tagged `api-empty-stock`.
- The cause: when a snapshot finds an item's stock already equal to the
  payload, the sync takes its no-op path. That path writes no stock, and it
  did not rewrite `_mobo_stock_update_source` either, so the old tag stayed.
  Example: variation 5177 has Portal Stock NULL and is unlimited and in stock
  on the site, but kept its tag `api-unknown-stock-kept`.
- Checked with data: 5 sampled variations from the report (5245, 5246, 5247,
  5289, 5302) all have Portal Stock NULL, so they are correct on the
  storefront. The report was a false alarm. Nothing was blocked.

## Changes

- New `refresh_stock_source_tag_fast()`, called on the three no-op paths:
  - **Variation**: always (its stock was verified when stock updates are on).
  - **Product**: only when the variant stream is not newer, since only then
    was its stock verified. A variable parent's tag is removed instead.
  - **Simple product** (from its variant).
- It writes the tag that `apply_api_stock()` would write for that payload:
  - a number gives `api-stock`;
  - a present null or `''` gives `api-unlimited-stock`;
  - an absent or invalid stock, or stock updates turned off, leave the tag as
    it is.
- It writes only the tag, never stock, and only when the tag differs.
- **One-time repair, policy 3:**
  - It is armed again on upgrade from a version below 10.34.92:
    - a finished policy-1 or policy-2 pass runs once more, and its report is
      resolved;
    - a pass still running is switched to policy 3 (cursor back to the start;
      open requests and counters kept);
    - a finished policy-3 pass never runs again.
  - Candidates, backpressure (50 per tick, window 50, site cap 800) and the
    report are as in 10.34.91. The tags are now refreshed by the snapshots, so
    the report counts only items no snapshot reached.

## Tests

- `legacy-stock-repair-test.php`: 80 assertions (was 71). New checks cover:
  - policy-3 scheduling, including the griffin case (a finished policy-2 pass
    with 2357);
  - the three no-op paths calling the tag refresh;
  - the product path only when its stock was verified, with the variable
    parent's tag removed;
  - null giving unlimited and a number giving `api-stock`;
  - an absent field or stock updates off leaving the tag as it is;
  - no stock write.
- Full suite: 127/127 test files on PHP 7.4.33 and 8.3.14.

## Not verified

- Not run in a real WordPress or MySQL yet.
- To check on griffin after install, once the repair finishes:
  - the `api-unknown-stock-kept` and `api-empty-stock` counts drop close to 0;
  - `api-unlimited-stock` rises by about the same number;
  - the report's `stillUnknown` is small;
  - 5177/5180 show `api-unlimited-stock` and parent 5170 has no tag.
