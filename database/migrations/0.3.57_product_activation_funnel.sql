-- T17: idempotent product events, guided activation and internal follow-up.
--
-- The migration is additive and works on SQLite and MySQL/MariaDB. Historical
-- business state is projected by ProductEventReconciler after deployment;
-- invented raw tokens, credentials, HWID values and IP addresses are never
-- copied into this analytics layer.
--
-- Forward recovery after a partial deploy: keep these tables, redeploy T17
-- code and run bin/cron.php. Deterministic event/follow-up keys make every
-- projection and scan repeat-safe. Destructive rollback is intentionally not
-- provided because dropping the tables would erase activation evidence and
-- internal suppression decisions; old application code ignores all tables.

CREATE TABLE IF NOT EXISTS product_events (
    id VARCHAR(36) PRIMARY KEY,
    taxonomy_version VARCHAR(16) NOT NULL,
    event_name VARCHAR(64) NOT NULL,
    idempotency_key VARCHAR(64) NOT NULL UNIQUE,
    user_id BIGINT UNSIGNED NOT NULL,
    subject_type VARCHAR(40) NOT NULL,
    subject_id VARCHAR(96) NOT NULL,
    origin VARCHAR(32) NOT NULL,
    context_json TEXT NULL,
    occurred_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX idx_product_events_funnel ON product_events (event_name, occurred_at, user_id);
CREATE INDEX idx_product_events_subject ON product_events (subject_type, subject_id, event_name);

CREATE TABLE IF NOT EXISTS activation_followups (
    id VARCHAR(36) PRIMARY KEY,
    idempotency_key VARCHAR(64) NOT NULL UNIQUE,
    user_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL UNIQUE,
    order_id BIGINT UNSIGNED NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'open',
    reason VARCHAR(64) NOT NULL,
    channel VARCHAR(24) NOT NULL DEFAULT 'internal',
    is_marketing INTEGER NOT NULL DEFAULT 0,
    attempt_count INTEGER NOT NULL DEFAULT 0,
    due_at DATETIME NOT NULL,
    suppressed_until DATETIME NULL,
    resolved_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL
);
CREATE INDEX idx_activation_followups_queue ON activation_followups (status, due_at, created_at);
CREATE INDEX idx_activation_followups_user ON activation_followups (user_id, status, created_at);

CREATE TABLE IF NOT EXISTS activation_followup_suppressions (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    suppress_until DATETIME NOT NULL,
    reason VARCHAR(64) NOT NULL,
    updated_by_admin_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
);
CREATE INDEX idx_activation_suppressions_until ON activation_followup_suppressions (suppress_until);
