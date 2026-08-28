-- T09 recoverable payment webhook state machine and catalog fulfilment identity.
--
-- The migration is additive and keeps processed_at for compatibility with old
-- code and reports. Existing completed events become FINALIZED; old incomplete
-- one-shot claims become RETRYABLE and can be reclaimed by the lease-based
-- worker. Existing orders with a durable ticket_id pointer are backfilled
-- safely; pre-T09 orphan tickets from the old crash window are not guessed.
-- New or retried fulfilments receive the unique source_catalog_order_id.
--
-- Forward recovery after a partial deploy is to keep these columns/tables,
-- redeploy T09 code and resend/reconcile the non-terminal webhook. Destructive
-- rollback is intentionally avoided because it would discard recovery state.

ALTER TABLE webhook_events ADD COLUMN state VARCHAR(24) NOT NULL DEFAULT 'RECEIVED';
ALTER TABLE webhook_events ADD COLUMN lease_token VARCHAR(96) NULL;
ALTER TABLE webhook_events ADD COLUMN lease_until DATETIME NULL;
ALTER TABLE webhook_events ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0;
ALTER TABLE webhook_events ADD COLUMN last_error TEXT NULL;
ALTER TABLE webhook_events ADD COLUMN provider_state VARCHAR(64) NULL;
ALTER TABLE webhook_events ADD COLUMN provider_revision VARCHAR(190) NULL;
ALTER TABLE webhook_events ADD COLUMN provider_payload JSON NULL;
ALTER TABLE webhook_events ADD COLUMN received_at DATETIME NULL;
ALTER TABLE webhook_events ADD COLUMN finalized_at DATETIME NULL;
ALTER TABLE webhook_events ADD COLUMN updated_at DATETIME NULL;

UPDATE webhook_events
SET state=CASE WHEN processed_at IS NULL THEN 'RETRYABLE' ELSE 'FINALIZED' END,
    received_at=COALESCE(received_at,created_at),
    finalized_at=CASE WHEN processed_at IS NULL THEN finalized_at ELSE COALESCE(finalized_at,processed_at) END,
    updated_at=COALESCE(updated_at,processed_at,created_at)
WHERE received_at IS NULL;

CREATE INDEX idx_webhook_events_recovery ON webhook_events (state, lease_until, received_at);
CREATE INDEX idx_webhook_events_provider_revision ON webhook_events (provider, provider_revision);

CREATE TABLE IF NOT EXISTS webhook_rate_limits (
    provider VARCHAR(32) NOT NULL,
    bucket_key VARCHAR(96) NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    window_expires_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (provider, bucket_key)
);

CREATE INDEX idx_webhook_rate_limits_expiry ON webhook_rate_limits (window_expires_at);

ALTER TABLE tickets ADD COLUMN source_catalog_order_id VARCHAR(64) NULL;

UPDATE tickets
SET source_catalog_order_id=(
    SELECT catalog_orders.public_id
    FROM catalog_orders
    WHERE catalog_orders.ticket_id=tickets.id
    LIMIT 1
)
WHERE source_catalog_order_id IS NULL
  AND EXISTS (
    SELECT 1
    FROM catalog_orders
    WHERE catalog_orders.ticket_id=tickets.id
  );

CREATE UNIQUE INDEX uq_tickets_source_catalog_order ON tickets (source_catalog_order_id);
