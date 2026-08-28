# T16 Observability foundation

T16 adds one bounded operations layer. It does not send production requests,
probe payment providers or 3X-UI from the scrape path, and it does not store a
time series. Prometheus (and, optionally, Alertmanager/Loki) remains external.

## Data flow

`public/index.php` accepts `X-Correlation-ID` only when it matches the bounded
safe format; otherwise it generates a UUID. The response returns the effective
ID. The same value is persisted on payable orders and then adopted by payment
webhook events. Durable `jobs`, economic-action outbox rows and ticket
notification outbox rows store it as well. Workers restore the value only after
claiming their lease, so concurrent work cannot borrow another job's context.
Provisioning reconciliation resolves the correlation through the subscription's
source order before a remote effect or ready notification.

Historical rows keep `correlation_id=NULL`. Fabricating a trace for old work
would be misleading.

Application logs are JSON Lines in `storage/logs/app.log`. Every record contains
only `timestamp`, `level`, `event`, `correlation_id` and a bounded `context`.
Keys and values that can contain bearer tokens, credentials, APP_KEY, raw HWID,
subscription URLs/keys, VPN URIs, email or other unnecessary PII are redacted.
Do not add secrets to event names: event names are searchable operational
constants, not provider payloads.

## Heartbeats

The existing `operational_heartbeats` table is reused with idempotent upserts:

- `cron` — complete CLI cron cycle;
- `worker` — a `JobWorker` pass;
- `queue_processing` — proof that the durable jobs queue was inspected.

`last_succeeded_at` advances only for a run with zero handled errors. A failed
retry updates status/duration/error_count without overwriting the last known
success. An empty worker pass is a successful queue inspection.

## Prometheus endpoint

`GET` and `HEAD /metrics` are read-only. The endpoint is disabled as 404 until
`OBSERVABILITY_METRICS_TOKEN_HASH` contains a lowercase SHA-256 hash. The
plaintext bearer is kept only by Prometheus and sent in the `Authorization`
header; query-string tokens are never supported.

Example one-time setup (do not paste the resulting bearer into tickets/logs):

```sh
METRICS_BEARER="$(openssl rand -hex 32)"
printf '%s' "$METRICS_BEARER" | sha256sum
```

Put the hash in VPN Cabinet `.env`. Put the plaintext bearer in a root-readable
Prometheus `credentials_file`, then configure the scrape with an authorization
header. Limit access to the operations network at Nginx/firewall level as an
additional control. The aaPanel Nginx site must pass the header to PHP-FPM
(`fastcgi_param HTTP_AUTHORIZATION $http_authorization;`); otherwise the
endpoint correctly remains `403`.

The exporter has fixed metric names and fixed label value sets. It never uses
user/order/node names, URLs, provider IDs, tokens or HWID as labels. The response
is capped by `OBSERVABILITY_METRICS_MAX_BYTES` (default 64 KiB).

Exported gauges include:

- heartbeat presence, lag, last success and last-run errors;
- queue depth/state and oldest age for jobs, economic actions and ticket notifications;
- failed jobs and payment webhook failures;
- subscription/access provisioning failures, provisioning backlog and revoke backlog;
- recorded node health (`healthy`, `failed`, `stale`, `unknown`);
- ticket/broadcast/Telegram notification failures;
- disk free bytes, bounded log usage and scrape read errors;
- `vpn_cabinet_alert_active{condition="..."}`.

## Alert conditions

The application evaluates a fixed, configurable condition set and exports
0/1 gauges. Prometheus rules should alert on an active gauge; notification,
silencing, grouping and incident links belong to external Alertmanager.

| Condition | Setting | Default |
|---|---|---:|
| `cron_stale` | `OBS_ALERT_CRON_STALE_SECONDS` | 300 s |
| `queue_age` | `OBS_ALERT_QUEUE_AGE_SECONDS` | 600 s |
| `failed_webhook` | `OBS_ALERT_WEBHOOK_FAILURES` | 1 |
| `provisioning_backlog` | `OBS_ALERT_PROVISIONING_BACKLOG` | 1 |
| `revoke_backlog` | `OBS_ALERT_REVOKE_BACKLOG` | 1 |
| `disk_reserve` | `OBS_ALERT_DISK_RESERVE_BYTES` | 1 GiB |

Example external rule expression:

```promql
vpn_cabinet_alert_active{condition="cron_stale"} == 1
```

## Rotation and disk budget

Application JSONL rotation is protected by a separate inter-process lock. A
write first rotates at `OBSERVABILITY_LOG_MAX_FILE_BYTES`, retains at most
`OBSERVABILITY_LOG_MAX_FILES`, prunes oldest rotations to
`OBSERVABILITY_LOG_DISK_BUDGET_BYTES`, and refuses a write when the filesystem
would cross `OBSERVABILITY_DISK_RESERVE_BYTES`. Telemetry failure is fail-soft:
it must not break HTTP, cron, payment or provisioning.

`php-error.log`, Nginx and PHP-FPM logs are outside this application budget and
must keep aaPanel/system log rotation enabled. Do not configure an external
rotator for `app.log` at the same time as the built-in rotation.

## Migration and recovery

Migration `0.3.56_observability_foundation.sql` is additive and compatible with
SQLite and MySQL/MariaDB. It adds nullable correlation columns and bounded
indexes; it does not rewrite business rows.

After a partial deployment, keep the new columns, redeploy all T16 files, rerun
the updater's repeat-safe migration preparation, then run `bin/cron.php`. New
work becomes correlated and the three heartbeat rows converge automatically.
Dropping the columns is not a safe rollback because it destroys incident trace
evidence; forward recovery is the documented rollback strategy.
