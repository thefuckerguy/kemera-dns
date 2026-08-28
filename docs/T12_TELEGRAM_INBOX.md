# T12 Telegram inbox recovery

`telegram_inbox` stores one normalized row per Telegram `update_id`.
`telegram_callback_actions` stores the HMAC-SHA-256 identity of a callback ID,
so a callback replayed under another update still has one action identity. Raw
updates, callback data, bot secrets, subscription tokens and payment secrets are
not stored in these tables or in T12 audit context.

States:

- `received` — persisted, not yet claimed;
- `processing` — an active lease owns the attempt;
- `failed` — retryable immediately; a stale `processing` lease is also reclaimable;
- `processed`, `denied`, `duplicate` — terminal for the retention period.

The webhook returns `503` for an active lease or an unhandled processing error,
so Telegram may retry. A quota denial is terminal and returns `200`. Admission
is counted once per inbox/action identity; processing retries do not repeatedly
spend the same quota.

## Forward recovery

The migration is additive. Do not drop the three T12 tables during recovery.
If code was activated before migration or a deploy stopped part-way through:

1. keep the incoming Telegram webhook enabled so Telegram can retry;
2. apply `database/migrations/0.3.52_telegram_inbox.sql` through the updater;
3. redeploy the T12 code;
4. inspect only normalized columns in `telegram_inbox` and retry delivery of
   rows in `failed`, or wait for Telegram to redeliver them;
5. do not manually convert `processing` to `processed`; wait for the lease to
   expire so one worker can reclaim it.

Cron removes terminal inbox/callback rows after
`TELEGRAM_INBOX_RETENTION_DAYS` and expired rate-limit buckets after one day.
