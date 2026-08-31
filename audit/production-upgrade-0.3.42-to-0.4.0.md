# Production upgrade 0.3.42 -> 0.4.0

Date: 2026-08-31

Scope: RB-FINAL-01, RB-FINAL-02, REG-FINAL-01, High UPD-01 / FUB-03 / FUB-04.

## Verdict

The implementation and runtime regression paths are fixed:

- exact-fixture SQLite signed updater: PASS;
- historical MySQL 5.7.44 state -> MySQL 8.4.11: PASS;
- historical MySQL 5.7.44 state -> MariaDB 11.4.12: PASS;
- fresh-latest vs upgraded semantic schema: 0 differences on all three targets;
- all injected database-phase faults produce truthful `manual_recovery_required`, never a false `rolled_back` claim.

The complete RB-FINAL-01/RB-FINAL-02 release-evidence verdict is **FIXED**. The source ZIP was materialized after the earlier iCloud failure, read independently, and matched the pinned archive SHA-256/size. All four release entries matched their fixtures byte-for-byte. The exact SQLite signed-updater path and both server-engine upgrade paths were then rerun with zero failures or skips.

## SQLite locking root cause

The old `synchronizeCanonicalIndexes()` interleaved metadata reads and schema DDL on the same PDO connection:

1. prepare/execute a `sqlite_master` SELECT;
2. fetch one row without explicitly closing the statement cursor;
3. execute `DROP INDEX` / `CREATE INDEX` while the SELECT remained active.

SQLite returns `SQLITE_LOCKED` when `DROP TABLE` or `DROP INDEX` runs on a connection that still has an actively executing SELECT. This is a same-connection cursor lifecycle conflict, not external lock contention; increasing `busy_timeout` cannot fix it. See the SQLite [unlock-notify documentation](https://www.sqlite.org/unlock_notify.html) and [prepared statement lifecycle](https://www.sqlite.org/c3ref/stmt.html).

The repair now has explicit phases:

- **Read:** capture tables, columns, FKs, indexes, triggers, sequences and row counts into PHP arrays; consume and close every cursor;
- **Plan:** calculate immutable table/index transformations without DDL;
- **Execute:** perform rebuild and index DDL with no schema metadata reads in the index loop.

`BEGIN IMMEDIATE` is tracked with an explicit transaction flag because PDO SQLite did not reliably expose the transaction opened by raw `exec()` through `inTransaction()` in the tested PHP 8.3 runtime. Every fault after begin now executes an explicit rollback and leaves no `__reg02_new_*` table or half-replaced index.

## Historical MySQL/MariaDB findings

The exact released `schema.sql` contains unquoted `row_number` and `column_number`. It loads on MySQL 5.7.44 and creates 62 tables. It fails at line 45 on both target engines:

- MySQL 8.4.11: `ERROR 1064 ... near 'row_number INT UNSIGNED ...'`;
- MariaDB 11.4.12: `ERROR 1064 ... near 'row_number INT UNSIGNED ...'`.

This is a historical release compatibility defect, not permission to edit the release fixture. `ROW_NUMBER` is absent from the MySQL 5.7 keyword list, is reserved in [MySQL 8.4](https://dev.mysql.com/doc/refman/8.4/en/keywords.html), and is reserved after MariaDB 10.7 in the [MariaDB reserved-word reference](https://mariadb.com/docs/server/reference/sql-structure/sql-language-structure/reserved-words).

Variant A was implemented:

1. run exact 0.3.42 `schema.sql` and `seed.sql` on `mysql:5.7.44` (`linux/amd64`), pinned image digest `sha256:4bc6bc963e6d8443453676cae56536f4b8156d78bae03c0145cbe47c2aad73bb`;
2. add synthetic user/order/subscription data;
3. generate the logical dump twice and require byte-identical output;
4. import that existing database state into MySQL 8.4.11 and MariaDB 11.4.12;
5. run migrations 0.3.43 through 0.3.62 twice, seed twice, and compare against fresh latest.

Two historical metadata quirks required compatibility handling after structure detection:

- MySQL 5.7 exposes omitted FK actions as `NO ACTION`, while the fresh target exposes the same immediate behavior as `RESTRICT`; the semantic comparator normalizes this equivalent action label;
- MySQL 5.7 materializes a supporting `fk_access_node(node_id)` index. After 0.3.50, `uq_vpn_access_remote_idempotency(node_id, remote_idempotency_key)` covers the FK, but the old index survives. The repair drops the single-column legacy index only when a covering index is confirmed.

## Legacy fixture provenance

Source archive manifest: `vpn-cabinet-aaPanel-v0.3.42.zip`, SHA-256 `8bfb0ad5b9f7c9a148662083988c9acd8695767b5e648eb673b03d044f732f0f`, size 1,356,618 bytes, release 0.3.42.

| Fixture | Archive entry | Size | SHA-256 | Current check |
|---|---|---:|---|---|
| `schema.sql` | `database/schema.sql` | 46,384 | `5de3ce1d2d3f2fa337d9efac6f1bfa91c9a8384657a8e0fadec377684ba33034` | fixture vs manifest PASS |
| `schema.sqlite.sql` | `database/schema.sqlite.sql` | 35,688 | `b77e043102ebc707bd762adb0c5b233985116e4b6b6ffdd00194d0dd24459cba` | fixture vs manifest PASS |
| `seed.sql` | `database/seed.sql` | 3,255 | `cf65fe72cf2abd9a696c47291926ae73f9685c415ca207179d36037a63481258` | fixture vs manifest PASS |
| `seed.sqlite.sql` | `database/seed.sqlite.sql` | 3,204 | `ad9ad6cb170a92b4b88b6e94efa722396d57dff5708e7f1f9c21093182d63c95` | fixture vs manifest PASS |

The automatic archive comparison verifies archive SHA/size, extracts the four named entries with `ZipArchive`, verifies entry SHA/size, and compares each entry to its fixture. Any difference throws and fails the suite. It is activated with:

```bash
TEST_LEGACY_RELEASE_ARCHIVE=/path/to/vpn-cabinet-aaPanel-v0.3.42.zip \
php tests/run-suite.php --suite=db_sqlite
```

Current live archive comparison: **PASS**. The materialized source ZIP at `tests/Fixtures/releases/0.3.42/vpn-cabinet-aaPanel-v0.3.42.zip` has SHA-256 `8bfb0ad5b9f7c9a148662083988c9acd8695767b5e648eb673b03d044f732f0f`, size 1,356,618 bytes, passes `unzip -t`, and its four pinned database entries match the release fixtures byte-for-byte. No normalized fixture was used as an upgrade input or provenance substitute.

Historical server baseline:

| Artifact | Engine | Tables | Size | SHA-256 |
|---|---|---:|---:|---|
| `mysql-5.7.44-logical.sql` | MySQL 5.7.44 | 62 | 77,775 | `df33d226c86594db40bcc3bba2b7b6c5122cbf63a16c9716b99334fd69ad8fc8` |

## Before/after schema differences

| Target | Before | Repair/upgrade | After |
|---|---|---|---|
| SQLite | 62 release tables; after 0.3.43-0.3.60, 51 tables differed from fresh latest: columns on 51, indexes on 8, FKs on 6 | 0.3.61 Read/Plan/Execute parity repair, then 0.3.62 broadcast lease migration | 92 application tables; FK check 0; integrity `ok`; semantic differences 0 |
| MySQL 8.4.11 | exact DDL cannot bootstrap; historical MySQL 5.7.44 dump has 62 real tables and synthetic business rows | import dump; 20 migrations; FK action-label normalization; covered legacy index removal | schema version 0.3.62; 92 tables; semantic differences 0; data preserved |
| MariaDB 11.4.12 | exact DDL cannot bootstrap; same historical 62-table dump | import dump; 20 migrations; same compatibility repair | schema version 0.3.62; 92 tables; semantic differences 0; data preserved |

Economic-action FKs/columns, provisioning/revoke reconciliation columns, and broadcast delivery lease columns/index are asserted explicitly in both server tests.

## Recovery proof

The signed production updater test injects faults at:

- before `0.3.43_rbac_deny_default.sql`;
- after `0.3.48_economic_actions.sql`;
- before `0.3.61_schema_parity_repair.sql`;
- after dropping the differing `idx_bot_menu_order` during index repair;
- after all migrations and before smoke/version finalization.

For every cut point: status is `failed`, recovery state is `manual_recovery_required`, phase is never `rolled_back`, the recovery artifact and install claim remain, maintenance remains enabled, and legacy business data remains. The index-repair fault additionally proves transactional restoration of the original unquoted index.

## Exact test results

Runtime: PHP 8.3.33 in a local synthetic test container; no production provider calls or production credentials.

| Suite/gate | Result |
|---|---:|
| `db_sqlite` | 23/23 PASS |
| `UPGRADE-REAL-0.3.42-SQLITE` (signed production updater path) | PASS |
| `UPGRADE-REAL-0.3.42-RECOVERY` | PASS |
| `zip` | 49/49 PASS |
| `UPGRADE-REAL-0.3.42-MYSQL` on MySQL 8.4.11 | PASS |
| full `db_mysql` on MySQL 8.4.11 | 26/26 PASS |
| `UPGRADE-REAL-0.3.42-MARIADB` on MariaDB 11.4.12 | PASS |
| full `db_mysql` on MariaDB 11.4.12 | 26/26 PASS |
| fixture SHA/size vs manifest | PASS |
| live source ZIP extraction vs fixtures | PASS |

No test listed above uses `tests/Fixtures/normalized/0.3.42/` as an upgrade input.
