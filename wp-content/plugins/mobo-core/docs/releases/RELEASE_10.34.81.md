# Mobo Core 10.34.81

Small follow-up release on top of 10.34.80. No storage, schema or sync contract change.

## Faster release of migration-marked objects

Seen on the test store after its 10.34.79/10.34.80 migration: about 8000 marked objects,
roughly 7300 of them variations marked `parent_quarantined` (their parent product is
marked too). The post-stamp re-probe took 25 objects every 30 minutes, oldest probe
first. A variation is kept while its parent is marked, so most slots went to objects
that could not be released yet; a full round took about a week, and the variations
needed a second round after their parents.

`Mobo_Core_Migration_Quarantine::run_reprobe_batch()` now:

- picks ready objects first (products, and variations whose parent is not marked),
  oldest probe first, with no reordering by type;
- gives variations still waiting for a marked parent a reserved share of about 10 %,
  interleaved so a pass cut by its deadline still reaches some;
- checks up to 100 objects per pass and stops starting new ones at about half of the
  background slice's remaining work time;
- schedules the next pass in 5 minutes only while a ready object was never probed
  (`probeAt` 0: newly marked, or a variation whose parent was released in this pass,
  which is reset to 0). Otherwise the next pass is in 30 minutes, so a site with many
  objects that stay marked is probed at the normal pace.

Also:

- The pass merges its results onto a fresh read of the marks (request and per-option
  cache dropped first), so a release made by the sale guard or Repair during the pass
  is not undone. If that read fails, nothing is saved and the next pass comes in
  5 minutes; released objects simply stay marked until then (the safe side).
- A probe that throws counts as an error for that object only.
- A released object gets `clear_failure()` and its `migration_object_quarantined`
  problem row resolved, like `unmark_many()`.

The release decision (`combine_reprobe_outcomes()` and the per-worker probes) is
unchanged.

## Admin

- The External Validation settings (POST the cart to a third-party URL) are shown only
  when the integration is in use (toggle on or a URL saved) or a developer returns
  true from the `mobo_core_show_external_checkout_validation` filter. Normal sites use
  the live Mobo check, which talks to the Source directly. The save path skips absent
  fields, so hiding never changes a stored value.
- The migration notice separates variations marked only because their parent is
  marked (`parent_quarantined`, parent still marked) from objects with their own
  problem. It no longer makes claims about sales.
- `migration_objects_quarantined_many` no longer says that sale and sync are stopped
  (whether a marked item sells or is bought automatically depends on its reason).
- `data_health_unrepaired` is recorded once per detector; its title now names the
  detector and its counts, so the rows no longer look like one problem repeated.

## Upgrade

- From 10.34.80: the database version is re-stamped to 10.34.81 by the normal
  migration slice; the re-probe runs again only after that stamp.
- From 10.33.68: the same path as 10.34.80 (proven on a real store with 0 marks).

## Tests

- New `tests-dev/reprobe-pacing-test.php` (24): parent release frees its variations,
  problem rows and failure counters are cleared, objects that never release keep the
  normal interval, deadline cut, a throwing probe, a concurrent release, a failed
  re-read.
- `tests-dev/migration-hardening-test.php` sections [8b] and [8c].
- New `tests-dev/data-health-title-test.php` (8).
- Full suite on PHP 7.4 and 8.3.
