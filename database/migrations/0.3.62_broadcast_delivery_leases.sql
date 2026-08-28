-- BCAST-01: atomically leased Telegram broadcast deliveries.
--
-- This migration is additive and repeat-safe through UpdateService. The old
-- status/attempts/error_message columns remain as a compatibility projection;
-- delivery_state and the lease fields are authoritative for the new worker.
-- Existing sent/failed rows are mapped to terminal states and are never
-- selected again. Existing pending rows become PENDING.
--
-- A stale PROCESSING lease is reclaimable. Because Telegram's HTTP Bot API
-- sendMessage/sendPhoto/sendVideo methods expose no application idempotency
-- key, a crash after remote acceptance but before SENT remains an unavoidable
-- at-least-once boundary. Keep the evidence and redeploy the matching worker;
-- do not manually mark an uncertain delivery SENT.
--
-- Forward recovery after a partial deploy: stop all old queue workers, keep
-- the added columns/index, redeploy the BCAST-01 application files and run the
-- normal worker. Never run pre-BCAST and leased workers concurrently because
-- old code does not honor delivery_state. Destructive rollback is intentionally
-- omitted because it would discard lease and attempt evidence.

ALTER TABLE broadcast_deliveries ADD COLUMN delivery_state VARCHAR(24) NOT NULL DEFAULT 'PENDING';
ALTER TABLE broadcast_deliveries ADD COLUMN attempt_count INTEGER NOT NULL DEFAULT 0;
ALTER TABLE broadcast_deliveries ADD COLUMN lease_token VARCHAR(96) NULL;
ALTER TABLE broadcast_deliveries ADD COLUMN lease_until DATETIME NULL;
ALTER TABLE broadcast_deliveries ADD COLUMN processing_started_at DATETIME NULL;
ALTER TABLE broadcast_deliveries ADD COLUMN last_error TEXT NULL;

UPDATE broadcast_deliveries
SET delivery_state=CASE status WHEN 'sent' THEN 'SENT' ELSE 'FINAL_FAILED' END
WHERE delivery_state='PENDING' AND status IN ('sent','failed');

UPDATE broadcast_deliveries
SET attempt_count=attempts
WHERE attempt_count<attempts;

UPDATE broadcast_deliveries
SET last_error=error_message
WHERE last_error IS NULL AND error_message IS NOT NULL;

CREATE INDEX idx_broadcast_delivery_claim
ON broadcast_deliveries (broadcast_id,delivery_state,lease_until,id);
