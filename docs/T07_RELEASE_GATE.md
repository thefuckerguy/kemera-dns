# T07 mandatory release gate

Date: 2026-08-28

## Contract

`tests/mandatory-suites.json` is the only authoritative definition of:

- supported PHP versions;
- SQLite/MySQL release targets and required extensions;
- pinned MySQL/MariaDB service matrix;
- mandatory suites, their registration files and covered critical domains.

`tests/run-suite.php`, `tests/release-gate.php`, the local shell wrappers, the
full local `bin/release-check.php` command and GitHub Actions all load that
manifest. Manifest validation fails on a missing/extra suite registration file,
duplicate suite, uncovered critical domain, empty target or incomplete database
matrix.

The final GitHub `release-gate` job is green only after every PHP 8.2/8.3
SQLite cell and every PHP × MariaDB/MySQL database cell succeeds.

## Strict failures

The gate exits non-zero for:

- unsupported PHP or a missing mandatory extension/PDO driver;
- PHP lint failure;
- missing, unreachable or wrong-family/version database service;
- suite `FAIL`, `SKIP`, `XFAIL` or `XPASS`;
- a suite that reports zero tests or produces no valid JSON summary;
- SQLite/MySQL fresh/upgrade schema parity failure;
- any missing matrix cell.

Reports are written as JUnit XML, per-suite JSON, aggregate JSON and a final
human-readable text report. Aggregate suite rows contain `suite`, `tests`,
`passed`, `failed`, `skipped` and `duration`.

## Local proof in this checkout

The SQLite mandatory target passed with `0 failed`, `0 skipped` and no omitted
suites on both locally available supported runtimes:

| PHP | Suites | Tests | Result |
| --- | ---: | ---: | --- |
| 8.2.32 | 14 | 179 | PASS |
| 8.3.31 | 14 | 179 | PASS |

The ZIP/updater/backup suite is included in both runs and passed `38/38` on each
runtime. The REG-02 SQLite fresh/upgrade schema suite passed `21/21` on each
runtime.

The current environment has no Docker/MySQL/MariaDB service, so the new live DB
matrix was not re-executed here. The negative preflight probe returned exit 1
and `db_mysql: NOT_RUN` when the required DB configuration/service was absent.
Release approval still requires the final CI `release-gate` job, including all
four PHP × database cells, to be green.
