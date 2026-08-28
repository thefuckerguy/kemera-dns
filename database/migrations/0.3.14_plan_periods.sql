CREATE TABLE IF NOT EXISTS plan_periods (
    period_key VARCHAR(36) NOT NULL PRIMARY KEY,
    plan_id BIGINT NOT NULL,
    period_type VARCHAR(16) NOT NULL,
    duration_days INTEGER NOT NULL,
    price_rub DECIMAL(20,8) NOT NULL DEFAULT 0,
    price_crypto DECIMAL(20,8) NOT NULL DEFAULT 0,
    crypto_asset VARCHAR(16) NOT NULL DEFAULT 'USDT',
    sort_order INTEGER NOT NULL DEFAULT 100,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (plan_id, period_type, duration_days)
);

CREATE TABLE IF NOT EXISTS order_plan_periods (
    order_id BIGINT NOT NULL PRIMARY KEY,
    period_key VARCHAR(36) NULL,
    duration_days INTEGER NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
