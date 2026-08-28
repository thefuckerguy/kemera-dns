ALTER TABLE plans ADD COLUMN device_addon_enabled INTEGER NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN device_price_rub DECIMAL(12,2) NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN device_price_crypto DECIMAL(20,8) NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN traffic_addon_enabled INTEGER NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN traffic_package_gb INTEGER NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN traffic_price_rub DECIMAL(12,2) NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN traffic_price_crypto DECIMAL(20,8) NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN traffic_reset_enabled INTEGER NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN traffic_reset_price_rub DECIMAL(12,2) NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN traffic_reset_price_crypto DECIMAL(20,8) NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN auto_traffic_reset INTEGER NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN traffic_reset_interval_days INTEGER NOT NULL DEFAULT 30;
ALTER TABLE plans ADD COLUMN auto_demo_enabled INTEGER NOT NULL DEFAULT 0;
ALTER TABLE plans ADD COLUMN demo_duration_days INTEGER NOT NULL DEFAULT 1;

CREATE TABLE IF NOT EXISTS traffic_addon_orders (
    public_id VARCHAR(36) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL,
    plan_id BIGINT UNSIGNED NOT NULL,
    addon_type VARCHAR(24) NOT NULL,
    provider VARCHAR(24) NOT NULL,
    quantity INTEGER NOT NULL DEFAULT 1,
    unit_gb INTEGER NOT NULL DEFAULT 0,
    target_traffic_gb INTEGER NULL,
    amount DECIMAL(20,8) NOT NULL,
    currency VARCHAR(16) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'creating',
    external_id VARCHAR(190) NULL,
    payment_url TEXT NULL,
    idempotency_key VARCHAR(36) NOT NULL,
    provider_payload TEXT NULL,
    error_message TEXT NULL,
    paid_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(provider, external_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE RESTRICT,
    FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS subscription_traffic_reset_state (
    subscription_id BIGINT UNSIGNED PRIMARY KEY,
    next_reset_at DATETIME NOT NULL,
    last_reset_at DATETIME NULL,
    last_attempt_at DATETIME NULL,
    error_message TEXT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE
);
