# Mobo Core 10.34.82

Small follow-up release on top of 10.34.81. No storage, schema, sync or checkout change.

## Stale migration-quarantine problem rows

Seen on the test store after 10.34.81 released all of its ~8000 marks: 9 of the 50
per-object `migration_object_quarantined` problem rows stayed open, although the
objects (published products, connection 1) were no longer marked. Every release path
resolves its row, but `Mobo_Core_Problem_Report::resolve()` swallows a failed write,
and the storage backfill's stale-row heal runs only once. The exact cause of the
missed writes is not known; the rows only report, they do not affect sale or sync.

`Mobo_Core_Problem_Wiring::sweep()` (throttled, every 10 minutes from the health
report) has a new step, `sweep_stale_quarantine_items()`:

- It reads the open `migration_object_quarantined` rows first, then the marks fresh
  from the database (`Mobo_Core_Migration_Quarantine::marked_ids_fresh()`, request and
  per-option caches dropped). `mark()` saves a mark before it records its row, so a
  row seen first belongs to a mark the later read still sees.
- A row whose object is not marked becomes a candidate (option
  `mobo_core_problem_stale_quarantine_rows`, row id => first seen). It is resolved only
  when a sweep at least 10 minutes later still finds it stale; one sweep where the
  object is marked drops the candidate. So a mark hidden for a moment (a re-mark
  racing the sweep, or a list page read halfway through a rewrite) never resolves a
  row.
- Rows are resolved by their row id (new `Mobo_Core_Problem_Report::resolve_ids()`,
  any connection). A row recorded with connection 0 (no connection at that time) was
  never reached by `resolve()` once a default connection existed.
- `marked_ids_fresh()` returns null, and nothing is resolved, on a database error or
  when a list page exists but does not decode (later pages would look unmarked).
  `all()` and its other callers behave as before.

## Upgrade

- From 10.34.81 or 10.34.80: the database version is re-stamped to 10.34.82 by the
  normal migration slice. Stale rows are resolved about 20 minutes later (two sweeps).
- From 10.33.68: the same path as 10.34.81.

## Tests

- New `tests-dev/stale-quarantine-items-test.php` (18): stale selection, two-sweep
  confirmation, a re-marked object, a failed marks read, no candidates written when
  there is nothing to do.
- New `tests-dev/quarantine-fresh-read-test.php` (9): the real class reads every
  page past the caches, returns null on a DB error or an undecodable page.
- `tests-dev/problem-report-test.php`: `resolve_ids()` on real SQL (SQLite), including
  a connection-0 row.
- Full suite on PHP 7.4 and 8.3.
