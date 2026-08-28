# Database runtime release proof for 0.4.0

Date: 2026-08-28

This is current runtime evidence for the release-candidate tree. All databases
were disposable local Docker services; all credentials and external provider
transports were synthetic. No production service, credential or user data was
used.

## Exact runtimes and results

| PHP | Database runtime | Mandatory result | Evidence |
| --- | --- | --- | --- |
| 8.2.32 | SQLite (`pdo_sqlite`) | 198 PASS / 0 FAIL / 0 SKIP | `docs/evidence/0.4.0/php82-sqlite.json` |
| 8.3.31 | SQLite (`pdo_sqlite`) | 198 PASS / 0 FAIL / 0 SKIP | `docs/evidence/0.4.0/php83-sqlite.json` |
| 8.2.32 | MySQL 8.4.11 | 25 PASS / 0 FAIL / 0 SKIP | `docs/evidence/0.4.0/php82-mysql-8.4.11.json` |
| 8.3.31 | MySQL 8.4.11 | 25 PASS / 0 FAIL / 0 SKIP | `docs/evidence/0.4.0/php83-mysql-8.4.11.json` |
| 8.2.32 | MariaDB 11.4.12 | 25 PASS / 0 FAIL / 0 SKIP | `docs/evidence/0.4.0/php82-mariadb-11.4.12.json` |
| 8.3.31 | MariaDB 11.4.12 | 25 PASS / 0 FAIL / 0 SKIP | `docs/evidence/0.4.0/php83-mariadb-11.4.12.json` |

The exact Docker images were:

- `mysql:8.4.11@sha256:b3b90af2a6552ae30c266fdb7d5dd55f3afb72404bb78d37fe8a23eb857fd3fb`;
- `mariadb:11.4.12@sha256:4f1d8d202fcf7bcb3902f63af09f9c1a050c2922a89652f22abaec0d4f015e83`.

Missing DB configuration or a mismatched runtime identity fails the mandatory
preflight. It is not represented as a skipped test.

## Fresh and upgrade contracts

On both MySQL 8.4.11 and MariaDB 11.4.12 the suite:

1. creates an isolated physical database;
2. loads the canonical current schema and seed;
3. repeats current initialization;
4. verifies InnoDB tables, foreign keys, indexes, defaults, nullability,
   charset/collation and transaction isolation;
5. creates a separate database from the packaged 0.3.42 schema and seed;
6. applies the complete ordered migration chain twice;
7. compares the upgraded database with a fresh current database by normalized
   business schema semantics.

The first real MySQL 8.4.11 run exposed unquoted reserved identifiers in
`0.3.23_referral_balance.sql`. The migration now quotes `row_number` and
`column_number`; the full chain and repeated initialization subsequently pass
on both engines and both PHP versions.

## Critical process concurrency

Every server-engine run uses independent PHP processes and independent PDO
connections. It covers duplicate webhook, parallel device add-ons, parallel
traffic add-ons, two renewals, renewal plus promo, parallel provisioning,
parallel revoke, webhook stale lease, duplicate Telegram update, broadcast
worker claim, ticket close/reply, duplicate recurring-billing cron and import
claim. The SQLite mandatory gate retains the corresponding fake/lock contract
coverage but is not used as a substitute for InnoDB concurrency.

## Deadlock and retry exhaustion

The InnoDB contract deliberately takes row locks in inverse order from two
processes and observes a real retryable deadlock. A second deterministic
lock-wait scenario holds a row longer than `innodb_lock_wait_timeout` and
verifies:

- recognition of the retryable concurrency error;
- rollback of every failed attempt;
- exactly three attempts (initial plus two retries);
- no duplicate business increment;
- durable `retry_exhausted` state with SQLSTATE and driver code 1205.

## SQL business parity

The contract compares SQLite, MySQL and MariaDB by normalized invariants rather
than raw SQL text: transaction and isolation behavior, UNIQUE and foreign-key
enforcement, decimal/money representation, nullability, defaults, datetime
precision, affected-row CAS and case/collation behavior. Engine-specific money
representation remains explicit: server databases use native DECIMAL strings,
while SQLite uses dynamic NUMERIC storage.

## Reproduction

The canonical service wrapper reads exact versions from
`tests/mandatory-suites.json`:

```bash
bash tests/ci/run-database-compose.sh mysql
bash tests/ci/run-database-compose.sh mariadb
```

The machine reports above are the retained evidence. Generated test databases,
credentials and Docker state are not part of the release artifact.
