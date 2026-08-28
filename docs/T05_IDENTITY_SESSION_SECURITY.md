# T05: identity linking, recovery and session security

## Data flow after T05

- Telegram receipt input writes only `users.receipt_email`. It is not a login
  identity and registration never merges a new email account into a user by
  matching this field.
- Email registration creates a new user and `email_accounts` row only after the
  registration OTP is verified. Email-to-Telegram linking remains an explicit
  two-sided flow: an authenticated email session issues an epoch-bound deep
  link, and the target Telegram account must consume it in Telegram.
- Login and OTP issuance consume persistent identifier, source/IP and global
  buckets in `auth_rate_limits`. The three buckets are updated in one DB
  transaction. Registration, password-reset and email-change OTPs have a
  one-minute identifier cooldown; failed delivery conditionally restores the
  previous code instead of destroying it.
- User and admin sessions contain issue time, last activity, recent-auth time
  and the current `auth_epoch`. Password reset, password change, recovery-email
  change and account blocking increment the epoch; old sessions then fail
  closed on their next authenticated request.
- Password reset and other credential changes increment `auth_epoch` and remove
  login tokens, Telegram-link tokens and user-bound OTP capabilities in the
  same transaction.
- `GET /auth/tg/{token}` is a no-store confirmation page. `HEAD` returns without
  rendering or mutating authentication state. Only `POST /auth/tg/{token}` with
  a valid CSRF token can consume the token and rotate into an authenticated
  session.

## Migration and compatibility

Migration `database/migrations/0.3.46_identity_session_security.sql` is
additive and works with the existing SQLite/MySQL-compatible migration runner.
It adds `receipt_email`, auth epochs, capability epochs, user-bound OTP codes
and the persistent limiter table. Existing `users.email` values are copied to
`receipt_email`; only unverified login values are cleared. Existing magic and
linking tokens are revoked during deployment because they were issued without
an epoch binding.

The migration intentionally has no destructive down migration. If code
deployment fails after schema application, keep the additive schema, retain
maintenance mode, restore the code backup or redeploy T05 code, and rerun the
cumulative migration through `UpdateService`. Its duplicate-column/index
filter makes this forward recovery repeat-safe. Do not manually delete the new
columns or limiter table while T05 code is active.

## Session defaults

- User idle timeout: 12 hours; absolute timeout: 7 days.
- Admin idle timeout: 30 minutes; absolute timeout: 12 hours.
- Recent authentication window: 10 minutes.

The values can be overridden with the documented `*_SESSION_*` and
`RECENT_AUTH_SECONDS` environment variables. Sessions created by pre-T05 code
do not have epoch/timing metadata and are intentionally rejected after deploy.

## Validation boundary

Regression tests use disposable SQLite databases, fake mail, fake Telegram and
loopback child processes. No production Telegram, payment, 3X-UI or SMTP calls
are part of the T05 test flow. MySQL/MariaDB migration and UPSERT behavior must
also be run in the project's MySQL test environment before release.
