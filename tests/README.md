# VPN Cabinet mandatory release gate

`tests/mandatory-suites.json` is the only authoritative suite, critical-domain,
PHP and database release matrix. README, shell wrappers and CI do not keep a
second suite list. Inspect the validated manifest with:

```bash
php tests/release-gate.php --list-suites
php tests/release-gate.php --print-matrix=php
php tests/release-gate.php --print-matrix=database
```

The supported release matrix is PHP 8.2 and PHP 8.3, SQLite, MariaDB 11.4.12
and MySQL 8.4.11. The one-command local equivalent of the complete CI matrix is:

```bash
./bin/release-gate
```

The runner discovers both local PHP CLIs. If none is available, it builds the
manifest-selected PHP runtimes with Docker. It uses the exact same
`run-sqlite.sh`, `run-database-compose.sh`, `run-mysql.sh` and
`tests/release-gate.php` entrypoints as CI. For one already-provisioned target:

```bash
TEST_PHP_BINARY=/path/to/php82 bash tests/ci/run-sqlite.sh
TEST_PHP_BINARY=/path/to/php82 bash tests/ci/run-mysql.sh
```

The gate is strict: lint errors, missing required PHP extensions/PDO drivers,
missing or wrong database services, suite `FAIL`, mandatory `SKIP`, `XFAIL`,
`XPASS`, zero-test suites, missing exact fixtures and schema parity failures all
exit non-zero. Provider tests use local fakes only.

Every target writes JUnit XML under `build/junit/`, per-suite JSON plus an
aggregate machine-readable report under `build/reports/`, and a final text
report. Every report carries the commit and Git tree, app/schema versions,
mandatory-manifest and fixture digests, PHP and DB identity, timestamps and
uppercase status. The collector alone writes `build/release-gate.json`; only
`PASS` with zero failed and skipped tests authorizes a production artifact.

The mandatory MySQL/MariaDB suite creates and drops isolated physical databases.
It requires a disposable server and these variables when run without the
compose launcher:

```text
TEST_MYSQL_HOST
TEST_MYSQL_PORT
TEST_MYSQL_DATABASE
TEST_MYSQL_USERNAME
TEST_MYSQL_PASSWORD
TEST_MYSQL_ADMIN_USERNAME
TEST_MYSQL_ADMIN_PASSWORD
TEST_MYSQL_EXPECTED_FAMILY
TEST_MYSQL_EXPECTED_VERSION
```

Run either pinned local container with synthetic credentials and no manual
engine variables:

```bash
bash tests/ci/run-database-compose.sh mariadb
bash tests/ci/run-database-compose.sh mysql
```

The runner refuses missing DB/runtime identity variables and verifies the live
service family/version before executing tests. An unavailable service therefore
fails instead of silently skipping mandatory coverage. GitHub Actions derives
both PHP versions and both pinned database engines from the manifest.

Provider tests use only in-process fakes. GitHub Actions installs runtimes first,
then `tests/ci/offline-firewall.sh` blocks IPv4/IPv6 egress while suites execute.
No test may use a production credential or contact Telegram, 3X-UI, YooKassa,
Crypto Pay, SMTP, or another external endpoint.

T08 coverage lives in `payments`, `concurrency`, `db_sqlite`, and `db_mysql`:
source completion/idempotency and ownership, two-process device/traffic/renewal/
promo deltas, crash-after-commit retry, paid-without-entitlement reconciliation,
ordered outbox constraints, and SQLite/MySQL/MariaDB parity.

T11 coverage lives in `zip`, `db_sqlite`, and `db_mysql`: Ed25519 trusted,
wrong-key, revoked/retired, tampered and replayed packages; traversal, absolute,
duplicate, symlink and ZIP-budget corpus; builder symlink rejection; OS+DB
install serialization; maintenance gating; staged smoke checks; and injected
faults after every install checkpoint. DB-phase faults retain
`manual_recovery_required`; only a verified pre-DB restore may report
`rolled_back`.

REG-03 coverage lives in `zip`: canonical runtime identity, builder metadata and
manifest digest, normal upgrade, same-version replay, downgrade, malformed
version, schema-newer/app-older anti-rollback and signed package metadata
mismatch. `VERSION` and `SCHEMA_VERSION` are asserted independently.

RB-02 / REG-01 coverage also lives in `zip`: the canonical migration tail is
contiguous from 0.3.42, the real builder signs the complete 0.4.0 source, and
that exact package is installed against the 0.3.42 SQLite fixture through
signature validation, updater migrations and post-install smoke checks.

T12 coverage lives in `telegram`, `db_sqlite`, and `db_mysql`: durable
`update_id` inbox claims, callback action identity, failed-to-retry transitions,
parallel replay and limiter boundaries, per-user/action/ticket/magic-link/payment
quotas, attributed allow/deny audit, and raw-update/secret redaction.

T14 coverage lives in `finance`, `http`, `db_sqlite`, and `db_mysql`: all five
payable kinds in one DTO, filters, pagination, single-currency totals, stable
operation/source identities, truthful cancellation/refund timestamps, CSV
formula-injection protection, audited downloads, the separate finance grant and
repeat-safe SQLite/MySQL-compatible permission migration. Provider refunds are
not called by this suite or by T14 production code.

T15 coverage lives in `support`, `concurrency`, `db_sqlite`, and `db_mysql`:
optimistic ticket transitions and 409 conflicts, concurrent close/reply,
creation/message quotas, cursor history limits, queue filters and pagination,
assignee grants, SLA state, redacted customer context, retryable notification
outbox and additive SQLite/MySQL-compatible schema migration.

T16 coverage lives in `observability`, `http`, `db_sqlite`, and `db_mysql`:
fail-closed metrics bearer auth and HEAD behavior, fixed/secret-free Prometheus
labels, response bounds, heartbeat partial failure/retry, alert thresholds,
durable correlation through orders/webhooks/jobs/outboxes/provisioning,
structured log redaction/rotation/disk budget, and additive schema parity.

REG-02 schema parity coverage lives in `db_sqlite` and `db_mysql`. The SQLite
suite uses the exact 0.3.42 schema/seed extracted from the release archive and
checks fresh, full upgrade, repeated, partial and synthetic-row rebuild paths
with a metadata comparator. The MySQL suite verifies fresh schema and seed
initialization, exact 0.3.42 upgrade parity, MySQL-aware targeted ALTERs,
money/type/collation semantics, InnoDB locking/deadlock retries and critical
finance, provisioning, support, webhook, recurring and worker races. Missing
`TEST_MYSQL_*` configuration is a failure, never a `SKIP`.

T17 coverage lives in `product`, `concurrency`, `db_sqlite`, and `db_mysql`:
deterministic product-event idempotency and privacy rejection, ordered funnel,
guided activation ownership, server-side first-connection signal, internal
follow-up limits/suppression/resolution, reconciliation, and concurrent replay.

T19 coverage lives in `security`, `http`, `db_sqlite`, and `db_mysql`: hashed
session inventory with idle/absolute TTL and revocation, TOTP counter replay,
one-time/concurrent recovery-code use, step-up, audit filters/CSV permission and
denied audit, plus a route-closed management API contract/key schema.

T20 coverage lives in `recurring`, `payments`, `finance`, `db_sqlite`, and
`db_mysql`: explicit versioned consent, hosted zero-amount payment-method
binding without card storage, revoked mandates and user disable, sequential and
two-process duplicate cron, duplicate callbacks, timeout-after-charge and
post-provider local crash recovery, insufficient-funds backoff, retry and grace,
durable notifications, pending/settled reconciliation, plus refund and
chargeback financial-state interaction. Provider fixtures are in-process only.
