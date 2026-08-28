# BCAST-01 broadcast delivery leases

Migration `0.3.62_broadcast_delivery_leases.sql` adds the authoritative
delivery state machine:

- `PENDING` — never claimed;
- `PROCESSING` — owned by `lease_token` until `lease_until`;
- `SENT` — Telegram returned a message and the lease owner finalized it;
- `RETRYABLE_FAILED` — a transient or ambiguous attempt may be claimed again;
- `FINAL_FAILED` — a permanent Telegram response or the attempt limit ended it.

`BroadcastService` claims candidates in a short database transaction. Every
claim uses a conditional `UPDATE`, increments `attempt_count`, and writes
`processing_started_at`. No Telegram request runs inside the transaction. Just
before the request, the worker verifies that the row is still `PROCESSING`, its
token still matches, and the lease is still active. Success and failure updates
also require the same token, so a stale worker cannot finalize a newer attempt.

An expired `PROCESSING` row can be reclaimed. The default 90-second lease is
longer than the Telegram request timeout and reduces takeover while a normal
request is in flight. `BROADCAST_DELIVERY_LEASE_SECONDS` is clamped to at least
30 seconds; `BROADCAST_DELIVERY_MAX_ATTEMPTS` defaults to four.

## Telegram idempotency boundary

This application uses the HTTP Telegram Bot API. Its `sendMessage`,
`sendPhoto`, and `sendVideo` methods return the created `Message`, but their
published parameter lists contain no caller-supplied idempotency key. Telegram's
lower-level MTProto `messages.sendMessage` has a `random_id` deduplication
mechanism, but that parameter is not exposed by the HTTP Bot API methods used by
`TelegramApi`:

- https://core.telegram.org/bots/api#sendmessage
- https://core.telegram.org/method/messages.sendMessage
- https://core.telegram.org/api/updates

Therefore the local claim prevents two live workers from concurrently owning
one delivery, but it cannot provide exactly-once delivery across this boundary:

1. Telegram accepts the message;
2. the HTTP response is lost, or the worker crashes;
3. local state remains ambiguous `PROCESSING`/`RETRYABLE_FAILED`;
4. after the lease expires, a retry can create a duplicate message.

This is an explicit at-least-once boundary. The worker minimizes its window by
claiming before the call, checking the active lease immediately before the
call, using a lease longer than the HTTP timeout, finalizing immediately after
the response, and fencing every finalizer by token. Do not manually convert an
uncertain attempt to `SENT`; inspect `attempt_count`, `processing_started_at`,
`last_error`, logs, and Telegram chat evidence first.

The old `status`, `attempts`, and `error_message` columns remain as a terminal
and retry outcome projection for an additive upgrade. New worker decisions use
only `delivery_state`, `attempt_count`, and lease ownership. Stop all queue
workers before deploying the migration and code, then restart only the new
workers: a pre-BCAST worker does not understand leases and must never overlap a
leased worker during rollout.
