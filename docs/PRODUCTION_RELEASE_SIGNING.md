# Production release signing

This procedure is the production policy for VPN Cabinet update artifacts and Git release tags. It does not convert the synthetic `rc-0.4.0-local-evidence` key into a production key. Test and RC keys are permanently excluded from production updater trust.

## Trust model

There are three disjoint publisher trust classes: `test`, `rc`, and `production`. Every signed envelope and every external keyring entry carries exactly one class. `UPDATE_TRUST_LEVEL=production` is the application default; it rejects `test` and `rc` envelopes even when their Ed25519 signatures are cryptographically valid.

The production public keyring is provisioned out-of-band at `UPDATE_KEYRING_PATH`, outside `BASE_PATH` and all update staging paths. It is not supplied by the package being verified. A production entry has this shape:

```json
{
  "product": "vpn-cabinet",
  "keys": [
    {
      "key_id": "prod-2026-q3-01",
      "trust_level": "production",
      "public_key": "base64:PUBLIC_ED25519_KEY",
      "active_from": "2026-08-31T00:00:00Z",
      "retired_at": null,
      "revoked_at": null
    }
  ]
}
```

Distribute the same reviewed public-key bytes to application hosts and the independent verifier through configuration management. Record the key ID and `sha256:<SHA-256 of raw 32-byte public key>` fingerprint in the change ticket. Require two-person comparison of the fingerprint over an independent channel before activation.

## Key generation and storage

Preferred order is an HSM/hardware-backed Ed25519 signer, an offline signing workstation, then a protected CI environment with mandatory manual approval. A file-backed fallback is allowed only on an encrypted, access-controlled signing host. It must never be created in a Git checkout, copied to an application host, mounted into a Docker image, included in a release package, placed in an artifact cache, or written to logs.

For the file-backed fallback, generate 32 random seed bytes without printing them:

```bash
umask 077
php -r '$path=$argv[1]; $seed=random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES); if(file_put_contents($path,"base64:".base64_encode($seed),LOCK_EX)===false){exit(1);} sodium_memzero($seed); chmod($path,0600);' /secure/offline/vpn-cabinet-prod-2026-q3-01.seed
```

The signing operator verifies that the file is regular, not a symlink, owned by the signing account, and mode `0600`. Only the release-signing role may read it. The protected CI environment is named `production-signing`; it requires manual approval and exposes the private seed only to the signing job. Job output, shell tracing, debug archives, and cache uploads are prohibited.

Keep two encrypted offline backups in separate physical custody. Each backup is inventoried by key ID and public fingerprint, never by private material in a ticket. Perform a quarterly restore drill on an isolated host by deriving the public key and comparing the fingerprint; never sign a releasable version during a drill.

## Key ID, rotation, and revocation

Production key IDs use `prod-YYYY-qN-NN` and are never reused. Rotation is overlap-first:

1. generate the successor and independently verify its fingerprint;
2. distribute the successor public key with `active_from` while the old key remains valid;
3. confirm all production hosts have the new external keyring;
4. sign the next release only with the successor;
5. set `retired_at` on the old key after the rollout window.

`retired_at` closes normal verification after the overlap. `revoked_at` is an immediate deny for all packages signed by that key, including previously issued packages.

On suspected compromise: stop publication, revoke the key in the external keyring, deploy the revoked keyring before any replacement package, disable the CI secret/environment, preserve audit logs without copying secret values, generate a successor under a new key ID, assess every artifact signed since the last known-good custody event, and publish a signed incident notice through a separate trusted channel. Never backdate `issued_at` or reuse the compromised ID.

## Git tag policy

Git tags use a separate protected OpenPGP release identity. Tags must be annotated, signed, point to `HEAD`, and pass `git verify-tag`. The existing `v0.4.0` tag is unsigned and is not rewritten or deleted. Production 0.4.0 therefore uses `v0.4.0-prod`; later normal releases use `v<VERSION>` unless that name is already published.

The OpenPGP public key is provisioned to CI as `VPN_CABINET_GIT_SIGNING_PUBLIC_KEY`; its full uppercase fingerprint is pinned separately as `VPN_CABINET_GIT_SIGNING_FINGERPRINT`. CI imports the public key, requires a `VALIDSIG` from that exact fingerprint, and does so before starting the full mandatory gate. The private tag-signing key remains outside the repository and CI artifact set.

```bash
git status --porcelain
git diff --check
git fsck --full --strict
git tag -s v0.4.0-prod -m "VPN Cabinet 0.4.0 production release"
git verify-tag v0.4.0-prod
test "$(git rev-parse HEAD)" = "$(git rev-parse v0.4.0-prod^{commit})"
```

Never delete/recreate a publicly visible release tag. If an unpublished unsigned tag must be replaced, the approval, old object ID, new object ID, and remote deletion/recreation must be recorded before the operation; this exception is not used for 0.4.0.

## Authorized release sequence

No artifact is signed before a strict green gate. The operator performs:

1. clean checkout and pre-tag mandatory PHP/DB matrix;
2. annotated signed production tag creation and `git verify-tag`;
3. fresh checkout of that tag and a second full mandatory matrix, including exact 0.3.42 SQLite/MySQL/MariaDB upgrades;
4. evidence-tree identity verification for tag, commit, tree and gate reports;
5. deterministic build with `SOURCE_DATE_EPOCH` from the tagged commit;
6. Ed25519 signing with `UPDATE_SIGNING_TRUST_LEVEL=production` and `RELEASE_TAG` set to the signed tag;
7. independent `bin/verify-release` using only the external production public keyring;
8. creation of `release/0.4.0/RELEASE-EVIDENCE.json` and `.md`;
9. a new acceptance audit against that exact tag and artifact.

The release manifest records app/schema versions, tag, commit SHA, tree hash, canonical source-manifest digest, ordered migration paths and hashes, exact legacy release SHA-256, mandatory gate evidence SHA-256, payload SHA-256, signing key ID/fingerprint, and `trust_level=production`.

## Independent verification

The verifier never reads a private key:

```bash
UPDATE_KEYRING_PATH=/secure/trust/vpn-cabinet-production-keyring.json \
RELEASE_GATE_EVIDENCE=build/release-gate.json \
bin/verify-release /secure/releases/vpn-cabinet-update-0.4.0.zip
```

Success is exactly `PRODUCTION_RELEASE_VERIFIED`. Any trust-class, signature, payload, manifest, migration, gate, tag, commit, tree, version, or legacy-source mismatch exits non-zero.

Only after that success, create final evidence and run the separate post-artifact audit:

```bash
php bin/create-release-evidence.php \
  /secure/releases/vpn-cabinet-update-0.4.0.zip \
  build/release-gate.json \
  /secure/trust/vpn-cabinet-production-keyring.json \
  build/collected \
  release/0.4.0

php bin/audit-production-release.php \
  /secure/releases/vpn-cabinet-update-0.4.0.zip \
  /secure/trust/vpn-cabinet-production-keyring.json \
  build/release-gate.json \
  release/0.4.0/RELEASE-EVIDENCE.json \
  release/0.4.0/production-release-acceptance.md \
  /secure/checkouts/v0.4.0-prod
```

The audit emits only `PRODUCTION RELEASE APPROVED` or `PRODUCTION RELEASE BLOCKED`. An approved report preserves the accepted known limitations; a blocked report lists release blockers only.
