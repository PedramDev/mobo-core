# Mobo Core 10.34.101

Owner request 2026-12-10: a read-only «دفتر سود» for the store administrator, plus the
shipping-list fix 417a797 that was waiting for the next release.

## Change

- New admin tab «دفتر سود» (`Mobo_Core_Revenue_Admin::render_tab`): per Connection, the
  recorded profit of completed Manbayar orders with sales and profit totals and a paged
  order list (keyset paging, posts and HPOS).
- Owner decisions:
  - scope is the Connection;
  - only data recorded since the revenue ledger exists, no backfill;
  - only completed orders count;
  - an order refunded or cancelled after completion stays in the list with its status
    but is subtracted from the totals.
- A `woocommerce_order_status_changed` hook drops the cached totals when a ledger order
  moves into or out of refunded/cancelled. The cache options are renamed `_v2`, so
  totals built by earlier versions (without the exclusion) are not read.
- A record copied from another order (duplication plugin) and records on refund orders
  are not counted.
- Read-only: `list_records` writes no option and runs no writing SQL; no order and no
  ledger record is changed.
- Shipping methods (417a797): `countries`, `states`, `cities` or `rules` = JSON null is
  accepted like an absent key (the Source's «no restriction»), instead of rejecting the
  whole Mobo shipping list. A present non-list value, a bad location id and non-decimal
  numbers are still rejected.

## Tests

- `tests-dev/profit-ledger-db-test.php`: 54 checks, on MariaDB 11.5 (WAMP) and SQLite.
- `tests-dev/profit-ledger-admin-test.php`: 41 checks.
- `tests-dev/remote-shipping-null-lists-test.php`.

## Upgrade

No schema change, no data change. Cached totals built by earlier versions are ignored and
built again under the new `_v2` option names.
