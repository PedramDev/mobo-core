# Database-backed tests (tests-dev)

Two suites run against a real MySQL/MariaDB server and **skip (exit 0)** when
no test database is configured:

- `ownership-conflict-db-test.php`: Connection ownership migration (1062 probe, keep/drop rule, 100k-row table, 140/180-char prefix keys).
- `storage-backfill-blocked-db-test.php`: custom-storage backfill, simple model: bounded retry, blocked object for an administrator decision (retry now / exclude), an excluded product off sale until its retry succeeds, and the one-time cleanup of the earlier quarantine builds.

Each suite creates its own scratch database (`mobo_ownership_conflict_test_<pid>` /
`mobo_backfill_blocked_test_<pid>`) and drops it on exit. It never touches
other databases. The user needs CREATE DATABASE and DROP rights.

## Environment

| Variable | Meaning |
|---|---|
| `MOBO_TEST_MYSQL_HOST` | server host, e.g. `127.0.0.1` |
| `MOBO_TEST_MYSQL_PORT` | server port (the local staging MariaDB listens on `3310`) |
| `MOBO_TEST_MYSQL_USER` | a user with CREATE/DROP DATABASE rights (e.g. `root`) |
| `MOBO_TEST_MYSQL_PASS` | that user's password (never committed; take it from the local staging secrets) |

The local staging root account uses a password; an empty password fails with
`auth_gssapi`. Use only a disposable test server; never a production or
shared customer database.

## Machine-local settings file (no secrets in git)

Instead of exporting variables, create `tests-dev/.db-test.env`. The file is
git-ignored, and the suites read it through `tests-dev/db-test-env.php` when
the variables are not set:

```
MOBO_TEST_MYSQL_HOST=127.0.0.1
MOBO_TEST_MYSQL_PORT=3310
MOBO_TEST_MYSQL_USER=root
MOBO_TEST_MYSQL_PASS_FROM=<path to the local secrets .env>:<VARIABLE_NAME>
```

`MOBO_TEST_MYSQL_PASS_FROM` points at an existing local secrets file and the
variable inside it, so the password itself is never copied. A literal
`MOBO_TEST_MYSQL_PASS=` line also works.

## Run

```bash
export MOBO_TEST_MYSQL_HOST=127.0.0.1 MOBO_TEST_MYSQL_PORT=3310 MOBO_TEST_MYSQL_USER=root MOBO_TEST_MYSQL_PASS='<password>'
php tests-dev/ownership-conflict-db-test.php
php tests-dev/storage-backfill-blocked-db-test.php
```

Both run on PHP 7.4 and 8.x.
