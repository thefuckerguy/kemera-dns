# Database runtime proof for the mandatory release gate

## Source of truth

Current release evidence is `build/release-gate.json`, generated for one exact
commit/tree by the mandatory matrix. Counts and runtime patch versions are read
from that file and are intentionally not copied into this document.

The JSON files under `docs/evidence/0.4.0/` predate mandatory tree identity.
They may document earlier diagnostic runs, but cannot authorize a release and
must not be combined with reports from another commit.

## Disposable database profiles

`compose.test-databases.yml` exposes independent profiles with clean-environment
defaults validated against `tests/mandatory-suites.json`:

```bash
docker compose -f compose.test-databases.yml --profile mysql config
docker compose -f compose.test-databases.yml --profile mariadb config

bash tests/ci/run-database-compose.sh mysql
bash tests/ci/run-database-compose.sh mariadb
```

Selecting one engine never requires image, port or credential variables for the
other engine. The launcher exports only the selected profile's synthetic test
configuration, checks the actual server family/version, and tears down its
volume after the run. Missing Docker, a failed health check, an unavailable PDO
driver or a version mismatch is `FAIL`.

## Mandatory upgrade dimensions

The matrix separately proves:

- the exact released 0.3.42 SQLite schema/data through the signed updater path;
- an existing MySQL 5.7.44-era 0.3.42 logical database upgraded on MySQL 8.4;
- the same existing historical database upgraded on MariaDB 11.4;
- fresh/repeated current initialization and normalized fresh/upgrade parity;
- independent-process InnoDB concurrency, deadlock and retry-exhaustion
  contracts.

The release archive and historical logical dump are pinned by SHA-256 in the
mandatory manifest. Extracted or normalized fixtures do not replace a missing
archive. Providers and credentials remain synthetic; no production service or
user data is contacted.

## Evidence acceptance

Each database cell report includes the actual engine/version and exact fixture
identity. The canonical collector accepts it only when its commit, tree,
manifest hash and fixture hash match every other matrix cell and the expected
tag/build SHA. Any failure or mandatory skip prevents artifact build, signing
and publishing.
