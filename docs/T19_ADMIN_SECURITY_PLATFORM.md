# T19: Admin security platform

T19 extends the existing T05 `Auth`/`auth_epoch` model. It does not replace PHP
sessions, the admin controller or section RBAC.

## Session registry

`admin_sessions` stores a SHA-256 session ID hash, timestamps, idle and absolute
deadlines, revocation state, a network prefix (`/24` for IPv4, `/48` for IPv6),
a coarse User-Agent label and its SHA-256 hash. Raw PHP session IDs and full IP
addresses are not persisted. A request may update activity only while the row
is unrevoked and both deadlines are in the future. Existing valid T05 sessions
are adopted once after deployment; new login, logout, password/MFA/staff
security changes and step-up rotations update the registry directly.

Defaults:

- `ADMIN_SESSION_IDLE_SECONDS=1800`;
- `ADMIN_SESSION_ABSOLUTE_SECONDS=43200`;
- `ADMIN_STEP_UP_SECONDS=300`.
- `ADMIN_SESSION_RETENTION_DAYS=90` for already expired/revoked registry rows.

The personal `/admin/security` page identifies the current session, lists up to
100 recent sessions and supports idempotent revoke-one and step-up protected
revoke-all-others.

## MFA, recovery and step-up

`admin_mfa_methods` is method-oriented: TOTP uses an APP_KEY-encrypted secret
and a monotonically consumed 30-second counter; the same table has
`public_data`/`credential_id_hash` fields for a future WebAuthn method. No
WebAuthn ceremony is claimed in T19.

The password stage of an MFA-enabled login creates a five-minute pending login,
then `/admin/login/2fa` accepts TOTP or a recovery code. Recovery codes are
shown once, normalized before verification, stored only with `password_hash`,
and consumed by conditional update. Regeneration revokes all unused prior
codes. Enabling/disabling MFA and password/staff authority changes advance
`auth_epoch` and revoke other registered sessions.

Initial high-risk step-up enforcement covers:

- TOTP setup/replacement, recovery regeneration and MFA disable;
- revoke all other sessions;
- password changes;
- staff/RBAC changes;
- integration settings, system update install and expired-subscription cleanup.

Failure, replay, duplicate and concurrent recovery attempts fail closed. A
failed password proof is checked before a recovery code and therefore cannot
consume it.

## Audit read model

T19 adds `result` (`success`, `denied`, `failure`) and `correlation_id` to the
existing `audit_log`. Historical rows default to `success` and retain unknown
correlation as `NULL`. `/admin/audit` is read-only and filters date, actor,
action prefix, target type, result and exact correlation ID.

`audit` and `audit_export` are separate grants. CSV export is capped at 50,000
rows, guards spreadsheet formula prefixes, excludes `context`, and writes its
own audit event with row count, output SHA-256 and a filter hash. A denied export
is audited without producing a file. Owners retain known-section access through
the existing owner policy; operators are deny-by-default until explicitly
granted.

## Management API contract only

T19 registers no `/api` route and automatically issues no key. The `v1`
contract currently allowlists read scopes only:

- `users:read`;
- `subscriptions:read`;
- `finance:read`;
- `support:read`;
- `audit:read`.

`management_api_keys` models API version, mandatory expiry (maximum 90 days),
HMAC-SHA-256 key hashing with `APP_KEY`, public prefix, scopes, per-minute rate
limit, rotation predecessor, revocation and last use. Separate tables model
atomic idempotency claims/leases and rate-limit windows. A future task must
approve consumers and operation-level contracts before adding endpoints;
internal admin actions must not be exposed by reflection or generic dispatch.

## Migration and recovery

Deploy `database/migrations/0.3.59_admin_security_platform.sql` before T19 code.
The updater makes additive columns/indexes repeat-safe; deterministic table
names and `CREATE TABLE IF NOT EXISTS` make table creation repeat-safe on SQLite
and MySQL/MariaDB.

Rollback is forward recovery: keep session/MFA/API/audit evidence, redeploy T19
and rerun the migration. If credential state is uncertain, revoke affected
rows. Do not drop the tables or audit columns, because that removes revocation
and incident evidence. Disposable MySQL/MariaDB migration and multi-worker
verification remain mandatory before a production release.
