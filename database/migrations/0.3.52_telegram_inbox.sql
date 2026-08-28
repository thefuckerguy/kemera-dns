-- T12: durable Telegram inbox, callback idempotency and atomic throttling.
--
-- Only normalized metadata is stored. Raw updates, callback payloads, bot
-- secrets, subscription capabilities and payment credentials are deliberately
-- excluded. The migration is additive; old code ignores these tables.
--
-- Forward recovery after a partial deployment is to keep the tables, redeploy
-- the T12 code and let Telegram retry rows in received/failed state. Terminal
-- rows are retention-pruned by cron. Destructive rollback is intentionally
-- avoided because it would discard deduplication and recovery evidence.

CREATE TABLE IF NOT EXISTS telegram_inbox (
    update_id BIGINT PRIMARY KEY,
    received_at DATETIME NOT NULL,
    processing_state VARCHAR(24) NOT NULL DEFAULT 'received',
    attempts INTEGER NOT NULL DEFAULT 0,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    action_key VARCHAR(80) NULL,
    actor_type VARCHAR(24) NOT NULL,
    actor_id VARCHAR(32) NOT NULL,
    action_type VARCHAR(64) NOT NULL,
    target_type VARCHAR(32) NOT NULL,
    target_id VARCHAR(64) NOT NULL,
    quota_checked_at DATETIME NULL,
    last_error_code VARCHAR(120) NULL,
    processed_at DATETIME NULL,
    updated_at DATETIME NOT NULL
);

CREATE INDEX idx_telegram_inbox_recovery ON telegram_inbox (processing_state, lease_until, received_at);
CREATE INDEX idx_telegram_inbox_action ON telegram_inbox (action_key, processing_state);

CREATE TABLE IF NOT EXISTS telegram_callback_actions (
    action_key VARCHAR(80) PRIMARY KEY,
    first_update_id BIGINT NOT NULL,
    processing_state VARCHAR(24) NOT NULL DEFAULT 'received',
    attempts INTEGER NOT NULL DEFAULT 0,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    quota_checked_at DATETIME NULL,
    last_error_code VARCHAR(120) NULL,
    completed_at DATETIME NULL,
    updated_at DATETIME NOT NULL
);

CREATE INDEX idx_telegram_callback_recovery ON telegram_callback_actions (processing_state, lease_until, updated_at);

CREATE TABLE IF NOT EXISTS telegram_rate_limits (
    scope_key VARCHAR(96) NOT NULL,
    bucket_key VARCHAR(96) NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    window_expires_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (scope_key, bucket_key)
);

CREATE INDEX idx_telegram_rate_limits_expiry ON telegram_rate_limits (window_expires_at);
