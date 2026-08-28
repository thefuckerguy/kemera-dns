# T15 Support queue v1

## Scope

T15 extends the existing ticket flow. It does not add attachments, a CRM,
categories, internal notes, reopen or CSAT.

The admin queue supports search, status/priority/assignee/SLA filters and
bounded page-number pagination. A ticket card shows only whitelisted customer
context: current subscription, expiry, plan, aggregate provisioning state,
payment state and recent operational events. Subscription tokens, VPN links,
provider payloads, credentials and raw error payloads are not selected.

Ticket history uses numeric message cursors. Initial and `before` requests read
the newest bounded page; polling uses `after`. `SUPPORT_HISTORY_PAGE_LIMIT` is
clamped to the application hard limit of 100 rows, even when a larger request
parameter or environment value is supplied.

## Concurrency contract

Every ticket mutation includes the last observed `tickets.version`:

- user reply: non-closed state -> `waiting_support`;
- operator reply: non-closed state -> `waiting_user`;
- close: non-closed state -> `closed`;
- priority/assignee update: same state, new queue metadata.

The mutation is a conditional update (`WHERE id=? AND version=?`) inside the
same transaction as messages and outbox rows. Exactly one operation can advance
the version. A stale operation receives HTTP `409 Conflict`; it does not add a
message, change queue metadata or enqueue a notification.

For concurrent admin close and user reply, the first committed conditional
update wins. If close wins, the reply is rejected with 409 and the ticket stays
closed. If reply wins, close is rejected with 409; after refreshing the admin
may explicitly close the new version. There is no silent overwrite or implicit
reopen.

## SLA and assignment

New tickets receive the normal-priority deadline. Changing priority recomputes
the deadline from `created_at`, so reassignment cannot reset an overdue SLA.
Legacy tickets keep a null deadline until an operator saves queue metadata.
Assignees must be active owners or active operators with the `support` grant.

SLA states are derived, not persisted:

- `on_track` / `at_risk` for open work before the deadline;
- `breached` after the deadline, including late closure;
- `met` for closure on or before the deadline;
- `none` for legacy tickets without a deadline.

## Quotas

User ticket creation and user messages consume atomic fixed-window database
buckets. Ticket creation also checks the open-ticket cap. Catalog fulfilment
tickets use their existing business idempotency key and do not consume a user
support quota. Quota denial returns 429 for HTTP requests and has no ticket or
message side effect.

## Notification outbox and recovery

Telegram/forum effects are inserted into `ticket_notification_outbox` in the
same transaction as the local state change. A best-effort post-commit dispatch
preserves the existing responsive behaviour; `bin/cron.php` retries pending and
expired leased rows with bounded exponential backoff.

Message delivery records Telegram/forum message IDs and skips an already
recorded effect. Telegram does not provide an application idempotency key for
all forum operations, so a process crash after the remote API accepts a request
but before the local completion update may still produce a duplicate external
message/topic operation. The local ticket/message/state transition remains
exactly once. Operators should reconcile a rare duplicate forum artefact rather
than deleting pending outbox evidence.

Migration `0.3.55_support_queue.sql` is additive. Forward recovery after a
partial deployment is to retain the new schema/outbox rows, redeploy T15 and run
the CLI cron. Destructive rollback is intentionally omitted because it can lose
notifications that have not yet been delivered.
