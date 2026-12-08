# Mobo Core 10.34.97

Owner decision 2026-12-08: the store must not see which supplier is behind a
connection. 10.34.95 hid the provider; the source's technical ID (its slug, e.g.
the supplier's name) and the source website were still shown.

## Changes (text only)

- Connection selector («انتخاب اتصال»): the option label is
  "<display name> — <state> — پیش‌فرض (#id)"; the technical source key is gone.
- Connection info card: the rows «منبع» (source key with copy button) and
  «سایت منبع» (source website with copy button) are removed.
- Purchase page status «منبع»: shows the connection display name; without one,
  «تعیین شده». An incomplete setup says «آماده‌سازی ناقص» without the key.

## Not changed here

- The display name itself (e.g. "MoboMobo") comes from the Backend at
  provisioning (`Conf:Provisioning:SourceDisplayName`, default "MoboMobo" for the
  mobomobo source). It changes in the Backend configuration, not in the plugin.
- Stored source key, source URL and all functional uses (API, images, wallet,
  checkout) are unchanged.

## Automatic Source category refresh (runner)

Found on NICEGARD.IR (2026-12-08): «دسته‌های فعال منبع: هنوز دریافت نشده». The
refresh logic (`Mobo_Core_Product_Sync::ensure_categories_synced_if_due`: every
`mobo_core_categories_refresh_interval_hours` (12) with automatic categories, or
an early refresh at most every 5 min when a product could not resolve its Source
category; with automatic categories off only the mapping list) ran only from the
REST route `categories/ensure-sync`. Nothing called that route (the Portal never
had a caller), so the list came only from a manual Sync/Repair with automatic
categories on, or from the admin button.

- `Mobo_Core_Cron_Runner` now calls it once per invocation (round 1) per
  Connection, never during a Sync/Repair, only after the database version is
  stamped, with at least 6 s of runner time left. It is cheap when not due.
- A real attempt (a Source request) is recorded per Connection
  (`mobo_core_category_refresh_attempt_at_<id>`); a failure is retried after
  15 min, not on every tick.
- Hosts without cron get it through the Backend recovery heartbeat, which runs the
  same runner.
- First run after the update: a store with automatic categories on and no refresh
  for 12 h fetches the list once (the same category step a manual Sync runs).

## Tests

- New `tests-dev/source-key-hidden-test.php`.
- New `tests-dev/category-refresh-runner-test.php` (16 checks).
- `coverage-money-test.php`: its source window around the runner's pricing
  self-healing grew from 4000 to 6000 characters (the new step sits inside it).
