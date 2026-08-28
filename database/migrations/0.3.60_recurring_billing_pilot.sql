-- T20 recurring billing and dunning pilot for YooKassa saved payment methods.
--
-- The migration is additive and repeat-safe through UpdateService: all tables
-- use CREATE TABLE IF NOT EXISTS and named indexes are skipped when present.
-- Existing one-time orders are not altered or backfilled. Historical users
-- have no mandate and therefore remain opted out by default.
--
-- Forward recovery after a partial deploy: keep all created tables, redeploy
-- the T20 code and rerun this migration. IDs, provider idempotency keys and
-- unique cycle/effect keys make resuming safe. Destructive rollback is omitted
-- because dropping these tables could lose consent, charge and refund evidence;
-- old application code ignores the additive tables.

CREATE TABLE IF NOT EXISTS recurring_mandates (
    id VARCHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    provider VARCHAR(24) NOT NULL,
    provider_payment_method_ref VARCHAR(190) NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
    consent_version VARCHAR(64) NOT NULL,
    consented_at DATETIME NOT NULL,
    setup_idempotency_key VARCHAR(36) NOT NULL UNIQUE,
    provider_state VARCHAR(32) NULL,
    display_label VARCHAR(96) NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE(provider, provider_payment_method_ref),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
);
CREATE INDEX idx_recurring_mandates_user_status ON recurring_mandates (user_id,status,created_at);

CREATE TABLE IF NOT EXISTS subscription_renewal_policies (
    id VARCHAR(36) PRIMARY KEY,
    subscription_id BIGINT UNSIGNED NOT NULL UNIQUE,
    mandate_id VARCHAR(36) NOT NULL,
    enabled INTEGER NOT NULL DEFAULT 1,
    next_attempt_at DATETIME NOT NULL,
    renewal_period_days INTEGER NOT NULL,
    grace_period_days INTEGER NOT NULL,
    grace_until DATETIME NOT NULL,
    amount NUMERIC(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    revision INTEGER NOT NULL DEFAULT 1,
    disabled_at DATETIME NULL,
    disabled_reason VARCHAR(64) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    FOREIGN KEY (mandate_id) REFERENCES recurring_mandates(id) ON DELETE RESTRICT,
    CHECK (renewal_period_days > 0),
    CHECK (grace_period_days >= 0),
    CHECK (amount > 0)
);
CREATE INDEX idx_renewal_policies_due ON subscription_renewal_policies (enabled,next_attempt_at,subscription_id);
CREATE INDEX idx_renewal_policies_mandate ON subscription_renewal_policies (mandate_id,enabled);

CREATE TABLE IF NOT EXISTS renewal_attempts (
    id VARCHAR(36) PRIMARY KEY,
    renewal_cycle_key VARCHAR(96) NOT NULL,
    policy_id VARCHAR(36) NOT NULL,
    mandate_id VARCHAR(36) NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL,
    expected_amount NUMERIC(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    provider VARCHAR(24) NOT NULL,
    provider_payment_id VARCHAR(190) NULL,
    state VARCHAR(24) NOT NULL DEFAULT 'SCHEDULED',
    attempt_number INTEGER NOT NULL,
    idempotency_key VARCHAR(36) NOT NULL UNIQUE,
    scheduled_at DATETIME NOT NULL,
    available_at DATETIME NOT NULL,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    execution_count INTEGER NOT NULL DEFAULT 0,
    provider_state VARCHAR(32) NULL,
    provider_revision VARCHAR(190) NULL,
    failure_classification VARCHAR(32) NULL,
    failure_code VARCHAR(96) NULL,
    financial_state VARCHAR(24) NOT NULL DEFAULT 'PENDING',
    correlation_id VARCHAR(64) NULL,
    finalized_at DATETIME NULL,
    succeeded_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE(policy_id, renewal_cycle_key, attempt_number),
    UNIQUE(provider, provider_payment_id),
    FOREIGN KEY (policy_id) REFERENCES subscription_renewal_policies(id) ON DELETE CASCADE,
    FOREIGN KEY (mandate_id) REFERENCES recurring_mandates(id) ON DELETE RESTRICT,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE,
    CHECK (expected_amount > 0),
    CHECK (attempt_number > 0)
);
CREATE INDEX idx_renewal_attempts_pick ON renewal_attempts (state,available_at,lease_until,created_at);
CREATE INDEX idx_renewal_attempts_cycle ON renewal_attempts (policy_id,renewal_cycle_key,attempt_number);
CREATE INDEX idx_renewal_attempts_subscription ON renewal_attempts (subscription_id,created_at);
CREATE INDEX idx_renewal_attempts_correlation ON renewal_attempts (correlation_id);

CREATE TABLE IF NOT EXISTS renewal_notification_outbox (
    id VARCHAR(36) PRIMARY KEY,
    attempt_id VARCHAR(36) NULL,
    policy_id VARCHAR(36) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    effect_key VARCHAR(190) NOT NULL UNIQUE,
    notification_type VARCHAR(32) NOT NULL,
    message_text TEXT NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL,
    lease_token VARCHAR(96) NULL,
    lease_until DATETIME NULL,
    last_error TEXT NULL,
    telegram_message_id BIGINT NULL,
    created_at DATETIME NOT NULL,
    completed_at DATETIME NULL,
    FOREIGN KEY (attempt_id) REFERENCES renewal_attempts(id) ON DELETE SET NULL,
    FOREIGN KEY (policy_id) REFERENCES subscription_renewal_policies(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX idx_renewal_notifications_pick ON renewal_notification_outbox (status,available_at,created_at);

CREATE TABLE IF NOT EXISTS recurring_financial_events (
    id VARCHAR(36) PRIMARY KEY,
    attempt_id VARCHAR(36) NOT NULL,
    provider VARCHAR(24) NOT NULL,
    provider_event_id VARCHAR(190) NOT NULL,
    event_type VARCHAR(24) NOT NULL,
    amount NUMERIC(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    occurred_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE(provider, provider_event_id),
    FOREIGN KEY (attempt_id) REFERENCES renewal_attempts(id) ON DELETE CASCADE,
    CHECK (amount > 0)
);
CREATE INDEX idx_recurring_financial_attempt ON recurring_financial_events (attempt_id,occurred_at);
