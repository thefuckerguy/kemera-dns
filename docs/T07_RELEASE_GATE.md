# T07 mandatory release gate

## Authoritative contract

`tests/mandatory-suites.json` is the single machine-readable definition of the
supported PHP versions, mandatory suites/domains, database images and defaults,
exact legacy fixtures, and named upgrade contracts. `tests/run-suite.php`, the
per-target runner, local matrix runner, compose launcher, CI and tagged release
workflow either load this manifest or call the same runner.

Manifest validation fails if a suite registration drifts, a critical domain is
uncovered, a database profile/default differs from the manifest, an upgrade
contract is missing, or the PHP/database matrix is incomplete.

## Strict result rules

A mandatory cell is successful only when every registered suite has at least
one test and reports `PASS`. `FAIL`, `SKIP`, `XFAIL`, `XPASS`, `NOT_RUN`, a
missing/invalid report, missing PHP extension, missing Docker/DB service, wrong
database family/version, missing exact fixture/archive, or dirty Git tree makes
the gate fail. No runtime dimension is implicitly not applicable.

Every JSON and JUnit report records the commit SHA, Git tree hash, `VERSION`,
`SCHEMA_VERSION`, mandatory-manifest SHA-256, PHP version, database
engine/version, exact 0.3.42 fixture SHA-256, UTC start/completion timestamps,
and status. A report without commit/tree identity is retained history at most;
it is not release evidence. The collector hashes every original JSON report and
records that SHA-256 in the matching matrix cell, so final evidence resolves
the precise report bytes rather than trusting copied aggregate counts.

## Canonical evidence and build authorization

`tests/ci/collect-release-gate.php` rejects missing, duplicate, stale, skipped,
dirty, wrong-tree or wrong-commit cells and writes `build/release-gate.json`.
The file contains the complete matrix and calculated totals; documentation does
not duplicate test counts. Only all of the following authorizes a production
build:

- `gate_status` is `PASS`;
- `total_fail` and `total_skip` are zero;
- every expected PHP 8.2/8.3 × SQLite/MySQL 8.4/MariaDB 11.4 cell is present;
- the exact SQLite, MySQL and MariaDB 0.3.42 upgrade contracts are `PASS`;
- tested, tagged, build and signed release-manifest commit SHAs are identical;
- the tested tree and build tree are clean and identical.

Production build authorization additionally resolves the policy tag
`v<APP_VERSION>` or the one-time non-reused `v<APP_VERSION>-prod`, requires an
annotated cryptographic signature, runs `git verify-tag`, and requires that tag
to point to the tested/build commit. A clean but untagged
commit can pass the developer gate, but cannot be assembled as a production
artifact.

`bin/make-update.php` rejects production use without matching canonical gate
evidence. The tagged workflow is one hard dependency chain:

```text
verify signed tag -> full release-gate -> build authorization -> sign -> independent verify/evidence/audit -> publish
```

No downstream job runs when a mandatory database cell or evidence collection
fails.

## Local reproduction

Run the same fail-closed matrix locally from a clean checkout:

```bash
./bin/release-gate
```

The command discovers local PHP 8.2 and 8.3 CLIs. When no local PHP CLI exists,
it builds manifest-selected disposable PHP Docker runtimes instead. It launches
the database profiles from manifest defaults, writes per-cell reports, and
assembles `build/release-gate.json`. Success is printed exactly as
`RELEASE_GATE_PASS`. No hidden PHP or database variables are needed. Missing
Docker, an unavailable image/runtime, or a failed build is a failure, not a
skip.

Read current counts and matrix results only from `build/release-gate.json`.
