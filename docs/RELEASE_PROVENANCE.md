# Release identity and provenance

## Canonical versions

- `VERSION` is the only source of truth for `app_version`. UI asset keys and
  version labels, outbound User-Agent values, updater anti-rollback, health,
  diagnostics, backup names and release manifests read it through
  `ReleaseIdentity`.
- `SCHEMA_VERSION` is the separate bundled schema ceiling. It identifies the
  fresh schema and the newest migration contract required by the release. It is
  never used as a substitute for application anti-rollback.

The current release is `app_version=0.4.0` with
`schema_version=0.3.62`. Their numbers intentionally do not need to match.

## Provenance boundary

The supplied T01-T20 source tree was found in a Git repository with no commits,
and the package directory was untracked. No historical commit SHA can therefore
be attributed to those changes. `RELEASE-METADATA.json` records this first
snapshot with `commit_sha=null`, `git_state=unavailable` and
`provenance=history_unavailable`. This is an explicit boundary, not reconstructed
or synthetic history.

Starting with this baseline, releases must be made only from a real tagged Git
commit. The first maintainer-created baseline commit may contain the complete
modernized tree, but its commit message and tag annotation must state that
pre-baseline history is unavailable.

## Build metadata

`bin/make-update.php` reads both canonical version files itself; the CLI no
longer accepts a duplicate target-version argument. It generates and signs:

- application and schema versions;
- UTC build timestamp (`SOURCE_DATE_EPOCH` is honored when set);
- commit SHA when `git rev-parse HEAD` succeeds;
- `clean`, `dirty` or `unavailable` Git state;
- explicit `clean_tree` boolean;
- `git` or `history_unavailable` provenance;
- production tag, SHA-256 canonical source-manifest digest and ordered migration hashes;
- exact legacy source release and mandatory gate evidence SHA-256;
- payload SHA-256, signing key ID/fingerprint, and publisher trust class.

The manifest digest is SHA-256 over canonical JSON containing product,
`app_version`, `schema_version` and every packaged file specification except the
generated `RELEASE-METADATA.json` entry. Excluding that one generated entry
removes the otherwise circular self-hash. The metadata file itself is still
hashed by the signed manifest.

`release.json`, its embedded manifest and the payload metadata file must contain
the same identity. The updater rejects any mismatch before claiming an install
or mutating files/DB.

## Current 0.4.0 release-candidate boundary

The historical T01-T20 limitation above remains unchanged: no commits were
backfilled for work performed before the release candidate. The recoverable
checkout history could not provide a complete local Git object graph, so the
portable 0.4.0 RC repository begins with one honest root snapshot commit rather
than inventing intermediate history. That commit contains the reviewed tree,
current database evidence and reproducible builder contract and is identified
by the annotated `v0.4.0` tag.

The package is signed independently with Ed25519. The offline test release key
used to validate this local candidate is synthetic, remains outside the
repository and is not a production publishing key.

## Baseline commit and tag workflow

Create the honest baseline commit once to establish real history from this
boundary forward. Creating this commit does not make it a release and does not
authorize a tag or artifact:

```bash
cd vpn-cabinet-aaPanel-v0.3.42
git init --initial-branch=main  # only when this package has no own repository
git add .
git commit -m "Establish VPN Cabinet 0.4.0 modernization baseline (prior history unavailable)"
```

Only after the release gate is green, create the signed tag. The existing
`v0.4.0` tag is unsigned and is retained as RC evidence; production 0.4.0 uses
the non-reused `v0.4.0-prod` tag:

```bash
git tag -s v0.4.0-prod -m "VPN Cabinet 0.4.0 production release; pre-baseline history unavailable"
git verify-tag v0.4.0-prod
git push origin HEAD
git push origin v0.4.0-prod
```

Do not create backdated commits or tags for T01-T20. Subsequent releases use one
normal commit range and one signed/annotated `v<contents of VERSION>` tag. The
GitHub release workflow rejects a tag/version mismatch, schema ceiling drift or
dirty checkout before packaging.

The complete production key custody, rotation, revocation and signed-tag policy
is defined in `docs/PRODUCTION_RELEASE_SIGNING.md`. The offline Ed25519 release
key remains outside the repository and application server. Absence of that key
is a build/deployment boundary, not permission to publish an unsigned package.
