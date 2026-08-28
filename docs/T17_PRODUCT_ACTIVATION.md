# T17 product events and guided activation

`product_events` uses taxonomy version `v1`. Every event has a deterministic
SHA-256 idempotency key derived only from the taxonomy version, event name,
user ID and a numeric business subject (`user`, `order`, `subscription` or an
allowlisted `subscription:client` pair).

Minimum events:

- `REGISTERED`, `EMAIL_VERIFIED`, `CHECKOUT_STARTED`, `PAYMENT_CREATED`;
- `PAID`, `PROVISIONING_STARTED`, `PROVISIONED`;
- `SUBSCRIPTION_PAGE_OPENED`, `CONFIG_IMPORTED`, `FIRST_CONNECTION`.

The recorder rejects non-allowlisted context. Raw subscription tokens, VPN
credentials, links/URLs, HWID/fingerprints and IP addresses are not accepted.
`CONFIG_IMPORTED` means that a client successfully requested the active raw
subscription; `FIRST_CONNECTION` requires server-side connection telemetry.

## Runtime flow

The user opens `/cabinet/onboarding/{subscriptionId}`, selects a supported
client, follows its instructions and imports the subscription. The page only
reads the last server-confirmed connection state. Cron runs connection sync,
reconciles missing idempotent events after partial failures, and then scans for
paid subscriptions without `FIRST_CONNECTION` after the grace period.

Those follow-ups are internal operational queue rows (`channel=internal`,
`is_marketing=0`). T17 sends no Telegram, email or broadcast message. Creation
is limited by `ACTIVATION_FOLLOWUP_MAX_PER_RUN` and
`ACTIVATION_FOLLOWUP_MAX_PER_USER`; an admin can suppress a user for the
configured period from `/admin/product-funnel`.

## Migration and recovery

Apply `database/migrations/0.3.57_product_activation_funnel.sql`. It is
additive and repeat-safe through updater preparation on SQLite and
MySQL/MariaDB. If deployment stops after DB migration, keep the new tables,
redeploy the T17 code and run `php bin/cron.php`. The reconciler reconstructs
missing events from current business state without copying secrets. A
destructive down migration is intentionally not provided because it would
delete funnel history and suppression decisions; older code ignores the new
tables.
