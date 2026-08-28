# T09: recoverable payment webhooks and catalog fulfilment

## State contract

Payment events are stored in `webhook_events` and move through:

`RECEIVED → VERIFIED → PROCESSING → FINALIZED`

`RETRYABLE` is a non-terminal state. A new delivery may claim it immediately.
`FAILED` is terminal and is used only after a permanent provider/schema mismatch.
`processed_at` remains populated on successful finalization for compatibility
with existing reports; `finalized_at` is the state-machine terminal timestamp.

Each attempt owns `lease_token` until `lease_until`. A duplicate delivery does
not enter the handler while that lease is active and receives retryable HTTP 503.
After expiry it may conditionally take over.
If the old worker reached `VERIFIED` or `PROCESSING`, the verified provider
payload is reused and the takeover does not spend another provider GET.

## Request boundary

- Crypto Pay HMAC is still calculated over the unchanged raw body.
- Both payment endpoints read at most `WEBHOOK_MAX_BODY_BYTES` (256 KiB by
  default); the nginx example contains the matching edge limit.
- Per-source and global DB-backed request buckets run before provider calls.
- YooKassa notification schema and the local `(provider, external_id)` order are
  checked before its single allowed provider GET.
- `WEBHOOK_PROVIDER_CALL_BUDGET` defaults to `1` per request attempt.
- Permanent rejections return HTTP 400; non-terminal provider observations and
  retryable processing failures return HTTP 503; request limits return 413/429.

## Catalog identity and recovery

`tickets.source_catalog_order_id` is nullable and unique. A paid catalog order
creates its local ticket and root message under that business key. If the process
stops after ticket commit but before `catalog_orders.status='paid'`, a retry finds
the same ticket and only completes the order pointer. Old tickets are not guessed
from message text. Existing tickets that already have a durable
`catalog_orders.ticket_id` pointer are backfilled by the migration.

## Migration and forward recovery

Apply `database/migrations/0.3.49_recoverable_webhooks.sql`. It is additive and
repeat-safe through `UpdateService`. Existing `processed_at` rows become
`FINALIZED`; old unprocessed claims become `RETRYABLE`. Do not roll back by
dropping columns: keep the recovery history, redeploy the T09 code, and resend or
locally reconcile non-terminal events. No production provider request is needed
to validate the migration itself.
