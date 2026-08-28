# T20 recurring billing pilot

T20 is a fail-closed YooKassa pilot. Existing one-time `orders` and manual
`subscription_renewal_orders` keep their current flow and schema. The pilot is
disabled by default and becomes visible only when both
`RECURRING_BILLING_ENABLED=true` and
`YOOKASSA_ZERO_AMOUNT_BINDING_ENABLED=true` are set.

## Provider and consent boundary

The Cabinet sends the user to YooKassa's hosted zero-amount binding page and
stores only the returned payment-method identifier and YooKassa's masked title.
Card credentials and structured card fields are stripped before durable
storage. The consent version and
timestamp are written before the external binding request; a stale or missing
consent version fails before any database or provider effect.

Before enabling production, the owner must obtain YooKassa confirmation that
zero-amount payment-method binding and off-session saved-method payments are
enabled for the exact shop, approve the consent text/version, receipt settings,
retry schedule, grace period, refund handling and the operational chargeback
source. Subscribe the existing YooKassa webhook URL to
`payment.succeeded`, `payment.canceled`, `payment_method.active`, and
`refund.succeeded`.

## State and idempotency model

- `recurring_mandates` owns consent and the provider payment-method reference.
- `subscription_renewal_policies` owns enablement, amount/currency, next attempt,
  renewal duration and grace window.
- `renewal_attempts` transitions through `SCHEDULED -> PROCESSING -> SUCCEEDED`,
  `RETRYABLE_FAILED -> RETRY -> PROCESSING`, or `FINAL_FAILED`.
- Every attempt has a unique provider idempotency key. A timeout with an unknown
  provider result remains `PROCESSING`; the same key is reused after the lease
  expires. Known provider IDs are reconciled with GET instead of another POST.
- Unique policy/cycle/attempt, provider/payment and economic-action identities
  prevent duplicate scheduling, charge application and entitlement deltas.
- `renewal_notification_outbox` delivers success, retry, terminal failure,
  refund and chargeback messages with leases and unique effect keys.

Cron runs recurring billing before entitlement reconciliation and expiry. While
an enabled policy remains inside its grace window, normal expiry does not revoke
the subscription. Successful payment extends the locked current entitlement via
the T08 economic-action ledger. Refund and chargeback evidence disables future
charges but never silently shortens already granted access; a chargeback also
revokes the local mandate. YooKassa exposes a refund webhook but no generic
chargeback webhook in the selected payment API, so production chargeback
evidence must come from an owner-approved reconciliation/import process before
that path is treated as operationally complete.

## Migration and recovery

`database/migrations/0.3.60_recurring_billing_pilot.sql` is additive and
repeat-safe through `UpdateService`. It does not backfill old users or alter
one-time orders; every existing installation remains opted out.

There is intentionally no destructive down migration: dropping these tables
could erase consent and financial evidence. If deployment stops after a partial
schema phase, preserve the tables, redeploy the matching code, and rerun the
migration. The unique attempt, cycle, provider and effect identities make this
forward recovery repeat-safe. To disable the pilot without deleting evidence,
set `RECURRING_BILLING_ENABLED=false` and keep cron running for the remaining
non-recurring tasks.

## Local verification

Run without production credentials or network access:

```bash
php tests/run-suite.php --suite=recurring
php tests/run-suite.php --suite=payments
php tests/run-suite.php --suite=finance
php tests/run-suite.php --suite=db_sqlite
php tests/run-suite.php --suite=db_mysql
```

The MySQL suite requires the disposable `TEST_MYSQL_*` database documented in
`tests/README.md`. Production enablement additionally requires a sandbox/test
shop contract check; local fake-provider success is not evidence that shop
features are enabled.
