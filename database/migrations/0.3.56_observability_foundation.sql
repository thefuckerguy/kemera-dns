-- T16: bounded observability and durable correlation propagation.
--
-- The migration is additive. Existing rows intentionally keep correlation_id
-- NULL because inventing a historical trace would be misleading. Old code
-- ignores every new column and the existing operational_heartbeats table is
-- reused instead of creating a metrics history/TSDB.
--
-- Forward recovery after a partial deploy: keep the nullable columns, redeploy
-- T16 code, rerun this migration through the updater and run bin/cron.php. New
-- work receives correlation IDs automatically. Destructive rollback is not
-- provided because dropping columns would erase incident traceability.

ALTER TABLE orders ADD COLUMN correlation_id VARCHAR(64) NULL;
ALTER TABLE device_upgrade_orders ADD COLUMN correlation_id VARCHAR(64) NULL;
ALTER TABLE traffic_addon_orders ADD COLUMN correlation_id VARCHAR(64) NULL;
ALTER TABLE subscription_renewal_orders ADD COLUMN correlation_id VARCHAR(64) NULL;
ALTER TABLE catalog_orders ADD COLUMN correlation_id VARCHAR(64) NULL;
ALTER TABLE jobs ADD COLUMN correlation_id VARCHAR(64) NULL;
ALTER TABLE webhook_events ADD COLUMN correlation_id VARCHAR(64) NULL;
ALTER TABLE economic_actions ADD COLUMN correlation_id VARCHAR(64) NULL;
ALTER TABLE economic_action_outbox ADD COLUMN correlation_id VARCHAR(64) NULL;
ALTER TABLE ticket_notification_outbox ADD COLUMN correlation_id VARCHAR(64) NULL;

CREATE INDEX idx_orders_correlation ON orders (correlation_id);
CREATE INDEX idx_jobs_correlation ON jobs (correlation_id);
CREATE INDEX idx_webhook_events_correlation ON webhook_events (correlation_id);
CREATE INDEX idx_economic_outbox_correlation ON economic_action_outbox (correlation_id);
CREATE INDEX idx_ticket_outbox_correlation ON ticket_notification_outbox (correlation_id);
