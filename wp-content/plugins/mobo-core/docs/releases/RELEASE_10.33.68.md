# Mobo Core 10.33.68 — Upgrade readiness probe and safe installer

10.33.68 is 10.33.67 plus three additions. Every site receives it before 10.34.x. It migrates nothing and does not change store behaviour.

## 1. Upgrade readiness self-check

New class `Mobo_Core_Upgrade_Preflight` answers "will the 10.34 upgrade and migration succeed on this site?". Check ids, statuses and the verdict rule follow `PROBE-10.33.68-CONTRACT.md`:

- `php_64bit`, `php_version`, `wp_version`, `wc_version`;
- `fs_direct`, `fs_owner_match`, `fs_plugin_dir_writable`, `fs_rename_probe`, `disk_free`;
- `db_privileges`, `db_utf8mb4`, `db_lock`;
- `memory_limit`, `time_limit`, `disabled_functions`, `cron_progress`, `plugin_integrity`, `mobo_data_size`.

Verdict: `blocked` when any check fails, `warning` when any check is `warn` or `unknown`, otherwise `ready`.

Write probes:

- a scratch directory `WP_PLUGIN_DIR/.mobo-core-probe-<YmdHis>-<8 hex>` (same name shape as the updater's hidden siblings, so the stale-sibling cleanup removes any leftover);
- a scratch table `{prefix}mobo_preflight_probe`.

Both are always removed in a `finally` path. Real data and tables are never touched. A run:

- runs only in web PHP, the environment that later runs `/upgrade/apply`. From a CLI cron it only sends a non-blocking loopback `POST` to its own `/upgrade/preflight`, authenticated with the stored X-SEC code. The result records `sapi` and `runContext` (`rest`, `cron-web` or `loopback`);
- holds the runtime lock `upgrade_preflight` (30 s lease, renewed before every check);
- never starts while an upgrade barrier is active, and stops at the next check boundary once one becomes active;
- backs off for 30 minutes after a run that started but never finished;
- wraps every check in `try/catch (Throwable)`, so a check that throws reports `unknown`.

When it runs:

- about 2 minutes after activation or upgrade (a durable due marker plus one single WP-Cron event);
- daily, from the Mobo real-cron runner's leftover budget;
- on demand through `POST /wp-json/mobo-core/v1/upgrade/preflight` (X-SEC, same as `/health`), at most once per 10 minutes; inside that window the cached result returns with `throttled: true`.

The result is cached in the option `mobo_core_upgrade_readiness` (autoload no).

## 2. Reporting

`/health` (and every cached health snapshot) carries, at top level and inside `data`:

- `phpIntSize`;
- `capabilities { upgradePreflightV1, safeSwapInstallV1 }`;
- `upgradeReadiness` (the cached object, or `null` when it has never run).

`/health` only reads the cache. When the cache is missing or older than 26 hours, it requests a background run.

`/upgrade/status` adds `filesystem { method, direct, fileOwnerMatch, pluginDirWritable }`, the same shape as 10.34.78.

## 3. Safe installer

`/upgrade/apply` keeps its request fields, HMAC/signature, version checks, lock, drain and response shapes. Changes:

- **Before any change:** refuse when `scandir()` is disabled (409, `scandir_disabled`). After package validation and before draining, check:
  - that the plugin directory is writable;
  - a create/rename probe next to the live folder;
  - free disk ≥ max(3 × plugin tree, 20 MB).
- **Install:**
  1. The validated package is copied next to the live folder (`.mobo-core-incoming-*`) and verified against its manifest.
  2. The live folder is renamed aside (`.mobo-core-previous-*`) and the new folder is renamed into place.
  3. The previous folder is removed only after the installed version and fingerprint are verified.
- `/upgrade/status` `filesystem.fileOwnerMatch` is `null` when `posix_geteuid()` is unavailable or disabled.
- **Rollback:** any failure renames the previous folder back. The copy-based backup is only a fallback, and it is also restored by rename instead of delete-then-copy.

## Upgrade notes

- The version bump runs the existing `Mobo_Core_Migration::maybe_run()` (dbDelta and idempotent defaults) once. Every gated migration step targets ≤ 10.33.58, so none runs when upgrading from 10.33.67.
- No schema migration, Repair, reset, or manual SQL is required.
