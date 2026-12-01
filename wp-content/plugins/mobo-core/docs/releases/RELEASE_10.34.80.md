# Mobo Core 10.34.80

Focused fix release on top of 10.34.79.

## Same-revision hash change refused by the new-storage mirror

Found on the first production site that ran the 10.34.79 migration (a test store,
2026-12-01): 978 products differed between Legacy postmeta and `wp_mobo_products`,
977 of them only in `product_source_hash`, with every revision equal. The operational
proof marked them `mirror_failed` / `product_proof_failed_<map id>` one after another,
and checkout sent their orders to manual review (no automatic Source purchase).

Cause:

- The no-op sync path (`Mobo_Core_Product_Sync`, "frontend dirty classification")
  rewrites `_mobo_product_source_hash` when only the pricing/update policy or the hash
  composition changed. That is by design and does not bump a revision. A Backend
  release that changes the delivered hash produces many such writes at once.
- `mirror_legacy_state()` (product and variant repositories) updated the hash only
  when a revision increased, the stored hash was empty, or the hashes were equal. At
  equal revisions a different hash was treated as drift: the row kept the old hash and
  the post-write check returned false.
- The operational proof therefore failed three times on the same object and marked it.

No data was lost. The current hash stayed in Legacy postmeta, and marked objects keep
their Legacy rows. Price and stock updates kept applying to marked live objects.

## Fix

- `Mobo_Core_Storage_Bridge::legacy_is_authoritative()` is true only before the
  operational cutover: Custom is written as a mirror but not read first, and the
  operational terminal fence is not active. It is the request's view only; the
  statement re-checks the durable marker (below).
- Both repositories take `$legacy_authoritative` (default false). When it is true, a
  same-revision Legacy hash (and presence bits / incomplete marker) replaces the
  mirrored values. Revisions are still never lowered, and a Custom row with a higher
  revision is still never overwritten. When it is false, the previous rule is
  unchanged. After the cutover the mode is Custom-only, so the flag is always false.
- The statement itself re-checks the durable fence marker
  (`mobo_core_operational_meta_terminal_fence_v2`, published before the cutover switches
  authority): `... OR NOT EXISTS (SELECT 1 FROM wp_options WHERE option_name = ...)`.
  A request whose PHP view still says "pre-fence" (5 s negative fence cache, or a
  check-then-write gap) can therefore never overwrite a post-fence Custom write.
- Before an authoritative mirror, the bridge drops the object's request meta cache, so
  the snapshot it writes is the committed Legacy state, never a value this request
  cached before another request changed it. The exact proof still verifies against
  its own snapshot, so a Legacy change between its read and the mirror is a transient
  failure that is retried. It is never counted as proven.
- One-time re-prove pass (`reprove_marked_mirror_failures`), after the exact proof
  completes and before the fence, holding the migration lock:
  - Only marks written by the operational proof itself are eligible: worker
    `operational`, reason `mirror_failed`, detail `product_proof_failed_<n>` or
    `variant_proof_failed_<n>`.
  - Each one is proven through the strict path again (Legacy snapshot, mirror, fresh
    verification). It is released only if its Product Map row still exists in the
    Connection, it is not a leftover child of a Simple product, and the Custom row now
    matches exactly.
  - Everything else stays marked for the post-fence re-probe, including any
    per-object read error.
  - Releases in one quarantine-list write per batch
    (`Mobo_Core_Migration_Quarantine::unmark_many`). If that write fails, nothing is
    released and the cursor does not move. Released marks are subtracted from
    `markedObjects`.
  - Batches of 50, with cursor and counters persisted (`markReproveCursor`,
    `markReproveReleased`, `markReproveKept`, `markReproveDone`). The pass is
    idempotent.

A site that had already passed the fence on 10.34.79 is not changed by this pass. Its
marks are released by the existing post-fence re-probe.

## Tests

- New `tests-dev/hash-mirror-authority-db-test.php`: real MySQL with the plugin DDL,
  real repositories, bridge, storage mode, quarantine and operational retirement.
  88 checks:
  - the repository rule in both directions, the incomplete marker at equal revisions,
    and a newer Custom row;
  - the fence marker checked inside the SQL;
  - the authority signal;
  - the exact proof;
  - a stale request cache in the proof and in the live bridge;
  - the re-prove pass with 67 marks of every kind across two batches;
  - batch release;
  - the post-fence rule.

  Mutation-checked: removing the fresh read or the in-SQL fence check fails the
  matching checks.
- Independent review: no Critical or High findings. Both Mediums (stale snapshot,
  pre-fence decision used after the fence) and Lows L1, L2, L3 and L4 are fixed.
  L5 (sites already past the fence on 10.34.79 rely on the post-fence re-probe) is
  accepted and documented above.
- Full suite on PHP 7.4 and 8.3.
