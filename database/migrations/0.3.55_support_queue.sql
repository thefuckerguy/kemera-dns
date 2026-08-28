-- T15: bounded support queue, optimistic ticket transitions, quotas and outbox.
--
-- The migration is additive. Legacy tickets keep assignee/SLA nullable and
-- version=0; their SLA starts only when an operator explicitly saves queue
-- metadata. Old code ignores the new columns and tables.
--
-- Forward recovery after a partial deploy: keep all columns/outbox rows,
-- redeploy the T15 application files and run bin/cron.php. Pending or expired
-- processing leases are retryable. Destructive rollback is intentionally not
-- provided because it could discard queued notifications and conflict history.

ALTER TABLE tickets ADD COLUMN assignee_admin_id BIGINT UNSIGNED NULL;
ALTER TABLE tickets ADD COLUMN version BIGINT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE tickets ADD COLUMN sla_due_at DATETIME NULL;
ALTER TABLE tickets ADD COLUMN first_response_at DATETIME NULL;

CREATE INDEX idx_tickets_queue ON tickets (status, priority, assignee_admin_id, sla_due_at, last_message_at);

CREATE TABLE IF NOT EXISTS support_rate_limits (
    scope_key VARCHAR(32) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    window_expires_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (scope_key, user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX idx_support_rate_limits_expiry ON support_rate_limits (window_expires_at);

CREATE TABLE IF NOT EXISTS ticket_notification_outbox (
    id VARCHAR(36) PRIMARY KEY,
    ticket_id BIGINT UNSIGNED NOT NULL,
    message_id BIGINT UNSIGNED NULL,
    effect_key VARCHAR(190) NOT NULL UNIQUE,
    effect_type VARCHAR(40) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    last_error TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    FOREIGN KEY (message_id) REFERENCES ticket_messages(id) ON DELETE CASCADE
);
CREATE INDEX idx_ticket_outbox_pick ON ticket_notification_outbox (status, available_at, lease_until, created_at);
CREATE INDEX idx_ticket_outbox_ticket ON ticket_notification_outbox (ticket_id, id);
