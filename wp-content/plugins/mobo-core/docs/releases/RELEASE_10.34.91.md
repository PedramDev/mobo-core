# Mobo Core 10.34.91

Owner decision (2026-12-06): a Source stock null means **unlimited**, as in the
Backend. The plugin follows the Backend. There is no schema change.

## Why

- Portal contract D3 (Portal.WebApp `PortalDataModels/GetVariantsRoot.cs` and
  `Helpers/SourceVariantMapping.cs`):
  - an explicit `"stock": null` from the Source is a value, unlimited;
  - only a missing stock field is unknown, and then the Backend keeps the
    stored number;
  - `portal."Variant"."Stock" IS NULL` therefore means unlimited.
- Since 10.34.75 (e555085, B16) the plugin treated a null stock as unknown:
  - a new object was created out of stock;
  - an existing object kept its last state.
- So a Source-unlimited item could be blocked from sale. An item saved as
  unlimited by the even older rule (`api-empty-stock`) also kept that state
  after the Source went to 0, which is the griffin 0235 case. 10.34.90 resends
  those.
- On griffin after 10.34.90, the objects still tagged and unlimited were:

  | Group | Count |
  |---|---|
  | variable parents (harmless) | 322 |
  | variations `api-empty-stock` | 19 |
  | variations `api-unknown-stock-kept` | 2334 |
  | simple products `api-unknown-stock-kept` | 4 |

  Product 5170: 12 variations Stock 0 (correct), 2 variations Stock NULL in the
  Portal and unlimited on the site (correct under D3).

## Changes

- **Stock policy** (`Mobo_Core_Stock_Policy::natural_state`): new 4th
  argument `$unlimited`. When it is set and no quantity is given, the state is
  manage off, no quantity, in stock, with source `api-unlimited-stock`, on new
  and existing objects. Otherwise:
  - a number always wins (0 = out of stock, backorders no);
  - an absent field keeps the old rule (new: out of stock, existing: last
    state);
  - a Source-hidden object is still persisted out of stock.
- **Product sync:**
  - `apply_api_stock( $product, $stock, $present = true )`. A present null or
    `''` is unlimited.
  - The three paths that call it for a new object without a stock field now
    pass `present=false`, so that case stays unknown.
  - Read-side convergence (`product_stock_matches_value`) uses the same rule,
    so an existing object that does not match the unlimited state goes through
    the full write path.
- **Variable parents:** an old `_mobo_stock_update_source` tag on a variable
  parent is removed when the parent's stock is applied. Its stock follows the
  variations.
- **One-time repair, policy 2** (`Mobo_Core_Legacy_Stock_Repair`):
  - Candidates are objects tagged `api-empty-stock`, `api-unknown-stock-new`
    or `api-unknown-stock-kept`, mapped to their parent product. Full snapshot
    requests and backpressure are as in 10.34.90 (50 per tick, window 50, site
    cap 800). It never writes stock.
  - **Armed** on upgrade from a version below 10.34.91:
    - a 10.34.90 pass still running is switched to policy 2 (cursor back to
      the start; open requests and counters kept);
    - a finished 10.34.90 pass is run once more, and its report is resolved;
    - a finished policy-2 pass never runs again.
  - **Final report** counts products and variations, never variable parents,
    that still carry one of those tags, i.e. no snapshot refreshed them. It is
    reported as problem `legacy_stock_unknown`. Report only: nothing is
    blocked.

## Tests

- `legacy-stock-repair-test.php` (71 assertions, was 54) covers:
  - policy-2 scheduling: switching a running 10.34.90 pass, re-running a
    finished one and resolving its report, never re-running a policy-2 pass;
  - `unknown-new` and `unknown-kept` objects as candidates;
  - a report that excludes variable parents and unlimited objects;
  - the stock policy: null is unlimited on new and existing objects, a number
    wins, an absent field stays unknown, a hidden object stays out of stock;
  - the product-sync wiring: the three absent-field paths, the unlimited flag,
    the read side, and the variable parent tag cleanup.
- Full suite: 127/127 test files on PHP 7.4.33 and 8.3.14.

## Not verified

- Not run in a real WordPress or MySQL yet. The SQL ran only against the test
  double.
- To check on griffin after install:
  - variations of 5170 with Portal Stock NULL show tag `api-unlimited-stock`;
  - `api-unknown-stock-new`/`-kept` counts fall as the snapshots arrive;
  - variable parents lose the `api-empty-stock` tag.
- Why the Backend did not resend stock 0 for products like 0235 is still open.
